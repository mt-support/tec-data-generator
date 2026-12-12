<?php
/**
 * Runs a `scenario` (usual/edge) generation entirely in the background via Action Scheduler,
 * so the admin page never has to keep a browser tab open or chunk requests through it — it
 * only has to poll status. State for the single active job lives in one WP option (not a
 * transient, so a long-running "edge" job can never expire mid-run).
 */

namespace TEC\DataGenerator;

class Scenario_Job {

	const OPTION_KEY = 'tec_data_generator_scenario_job';
	const AS_HOOK     = 'tec_data_generator_process_scenario_chunk';
	const AS_GROUP    = 'tec-data-generator';
	const CHUNK_SIZE  = 25;

	/**
	 * Seconds before a chunk that found the chunk lock taken tries again.
	 */
	const RETRY_DELAY = 10;

	/**
	 * Prefix of the MySQL named lock a chunk holds while it runs (see lock_name()). The database
	 * releases it when the chunk's connection closes, so it also goes away when PHP is killed.
	 */
	const LOCK_PREFIX = 'tec_dg_scenario_';

	public function hook(): void {
		add_action( self::AS_HOOK, [ $this, 'process_chunk' ] );
	}

	/**
	 * Whether Action Scheduler (bundled by Event Tickets/The Events Calendar) is loaded.
	 */
	public static function is_available(): bool {
		return function_exists( 'as_enqueue_async_action' );
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public static function get(): ?array {
		$job = get_option( self::OPTION_KEY, null );

		return is_array( $job ) ? $job : null;
	}

	public static function is_running(): bool {
		$job = self::get();

		return is_array( $job ) && 'running' === $job['status'];
	}

	/**
	 * Whether a running job has stopped for good: no chunk queued, and no chunk holding the chunk
	 * lock. That happens when a chunk is killed before it queues the next one (out of memory, or the
	 * PHP process killed; an exception marks the job failed instead). A chunk that is still working
	 * holds the lock however long one unit takes. Its records keep their run ID, so cleanup still
	 * finds them.
	 */
	public static function is_stalled(): bool {
		global $wpdb;

		$job = self::get();

		if ( ! is_array( $job ) || 'running' !== $job['status'] || ! self::is_available() ) {
			return false;
		}

		if ( as_has_scheduled_action( self::AS_HOOK, [], self::AS_GROUP ) ) {
			return false;
		}

		// '1' free, '0' held by a running chunk, null when the database can't tell: then don't replace it.
		return '1' === $wpdb->get_var( $wpdb->prepare( 'SELECT IS_FREE_LOCK( %s )', self::lock_name() ) );
	}

	/**
	 * The chunk lock's name: one per site, so sites sharing a database server don't block each other.
	 * MySQL caps lock names at 64 characters.
	 */
	private static function lock_name(): string {
		global $wpdb;

		return self::LOCK_PREFIX . md5( DB_NAME . '|' . $wpdb->prefix );
	}

	/**
	 * Takes the chunk lock without waiting.
	 *
	 * @return bool|null True when taken, false when another chunk holds it, null when the database
	 *                   can't take named locks.
	 */
	private static function lock(): ?bool {
		global $wpdb;

		$result = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 0 )', self::lock_name() ) );

		return null === $result ? null : '1' === $result;
	}

	private static function unlock(): void {
		global $wpdb;

		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', self::lock_name() ) );
	}

	/**
	 * Starts a new scenario job: resolves concrete unit count + orphan rate via `wp_rand()`
	 * within the preset's range, persists the job, and enqueues the first chunk. Returns
	 * immediately — the actual generation happens across many background Action Scheduler runs.
	 *
	 * @return array{success:bool,message?:string,job?:array<string,mixed>}
	 */
	public function start( string $type, int $min_attendees, int $max_attendees, bool $with_venues = false, bool $with_organizers = false, string $date_start = '', string $date_end = '' ): array {
		if ( ! self::is_available() ) {
			return [
				'success' => false,
				'message' => __( 'Action Scheduler is not available on this site. Run this via WP-CLI instead: wp tec-data-generator scenario --type=...', 'tec-data-generator' ),
			];
		}

		if ( ! isset( Data::SCENARIOS[ $type ] ) ) {
			return [
				'success' => false,
				'message' => __( 'Invalid scenario type.', 'tec-data-generator' ),
			];
		}

		if ( self::is_running() && ! self::is_stalled() ) {
			$job = self::get();

			return [
				'success' => false,
				/* translators: %s: run ID of the scenario already in progress */
				'message' => sprintf( __( 'A scenario is already running (run: %s). Wait for it to finish first.', 'tec-data-generator' ), $job['run_id'] ?? '?' ),
			];
		}

		$preset = Data::SCENARIOS[ $type ];

		$job = [
			'run_id'         => Data::new_run_id(),
			'type'           => $type,
			'status'         => 'running',
			'total'          => wp_rand( $preset['units_min'], $preset['units_max'] ),
			'orphan_rate'    => wp_rand( $preset['orphan_min'], $preset['orphan_max'] ),
			'min_rsvps'      => $preset['rsvps_min'],
			'max_rsvps'      => $preset['rsvps_max'],
			'min_attendees'  => $min_attendees,
			'max_attendees'  => $max_attendees,
			'with_venues'    => $with_venues,
			'with_organizers'=> $with_organizers,
			'date_start'     => $date_start,
			'date_end'       => $date_end,
			// Later chunks run in Action Scheduler with no logged-in user; they author records as this user.
			'user_id'        => get_current_user_id(),
			'done'           => 0,
			'post_ids'       => [],
			'ticket_total'   => 0,
			'attendee_total' => 0,
			'orphaned'       => null,
			'error'          => null,
		];

		self::save( $job );

		// Kick off the first chunk synchronously to ensure progress is visible
		// immediately. Action Scheduler will continue with remaining chunks
		// asynchronously. Without this, sites with loopback-request issues see
		// a stalled "0/X units" message forever.
		//
		// The chunk queues the next one itself, so nothing is queued here: queuing one before it as well
		// made two chains of actions, and when two queue runners were active at once (a WP-CLI or system
		// cron runner beside the site's own) both chains generated the same units. One chain means one
		// pending action at a time, which Action Scheduler hands to a single runner.
		$this->process_chunk();

		return [ 'success' => true, 'job' => self::get() ?? $job ];
	}

	/**
	 * The Action Scheduler callback: generates one chunk, reschedules itself if unfinished,
	 * or orphans the resolved percentage and marks the job complete once generation is done.
	 * Any exception marks the job failed instead of endlessly rescheduling.
	 */
	public function process_chunk(): void {
		$job = self::get_live();

		if ( ! is_array( $job ) || 'running' !== $job['status'] ) {
			return;
		}

		// Held for the whole chunk, so is_stalled() can tell a live chunk from a killed one.
		$locked = self::lock();

		if ( false === $locked ) {
			// Another chunk holds it. That chunk queues the next one only for its own job: when a scenario is
			// cancelled and a new one started while a chunk runs, nothing else would pick the new job up.
			self::queue_chunk( self::RETRY_DELAY );

			return;
		}

		// Read again now that no other chunk can change it: one may have saved the job while this one was
		// getting the lock.
		$job = self::get_live();

		if ( ! is_array( $job ) || 'running' !== $job['status'] ) {
			if ( $locked ) {
				self::unlock();
			}

			return;
		}

		set_time_limit( 0 );

		// Action Scheduler runs other plugins' actions in the same request after this one, so the user
		// set for this chunk is switched back when it ends.
		$previous_user = get_current_user_id();

		try {
			$remaining = max( 0, $job['total'] - $job['done'] );
			$chunk     = min( self::CHUNK_SIZE, $remaining );

			if ( $chunk > 0 ) {
				// Records are authored by the user who started the job, whoever's request runs the chunk: Action
				// Scheduler's async runner carries the cookies of the visitor whose page load started it.
				if ( ! empty( $job['user_id'] ) && get_userdata( (int) $job['user_id'] ) ) {
					wp_set_current_user( (int) $job['user_id'] );
				} else {
					// The user who started the job is gone: author as the first administrator, as the CLI does.
					Generator::ensure_author();
				}

				$generator = new Generator( $job['run_id'] );
				$deadline  = microtime( true ) + Ajax::TIME_BUDGET;

				// One unit at a time, stopping once the time budget is used (see Ajax::TIME_BUDGET). The
				// performance guards wrap the whole loop, so the object cache is flushed once per chunk.
				$generator->run_with_performance_guards( static function () use ( $generator, $chunk, $deadline, &$job ) {
					for ( $i = 0; $i < $chunk; $i++ ) {
						$result = $generator->generate_batch( 1, $job['done'], [
							'min_attendees'      => $job['min_attendees'],
							'max_attendees'      => $job['max_attendees'],
							'min_rsvps_per_unit' => $job['min_rsvps'],
							'max_rsvps_per_unit' => $job['max_rsvps'],
							'with_venues'        => $job['with_venues'] ?? false,
							'with_organizers'    => $job['with_organizers'] ?? false,
							'date_start'         => $job['date_start'] ?? '',
							'date_end'           => $job['date_end'] ?? '',
						] );

						$job['post_ids']        = array_merge( $job['post_ids'], $result['post_ids'] );
						$job['ticket_total']   += count( $result['ticket_ids'] );
						$job['attendee_total'] += count( $result['attendee_ids'] );
						++$job['done'];

						if ( microtime( true ) >= $deadline ) {
							break;
						}
					}
				} );
			}

			// A cancel request (or a new scenario) may have replaced the option while this chunk's
			// generate_batch() call was running. Re-check the live state before persisting or
			// rescheduling, so an in-flight chunk can't resurrect a cancelled job or stomp a newer one.
			$current = self::get_live();
			if ( ! is_array( $current ) || 'running' !== $current['status'] || $current['run_id'] !== $job['run_id'] ) {
				return;
			}

			if ( $job['done'] < $job['total'] ) {
				self::save( $job );
				self::queue_chunk();

				return;
			}

			$orphan_count = (int) round( $job['total'] * $job['orphan_rate'] / 100 );

			if ( $orphan_count > 0 ) {
				$to_orphan = $job['post_ids'];
				shuffle( $to_orphan );
				$to_orphan = array_slice( $to_orphan, 0, $orphan_count );

				$job['orphaned'] = ( new Cleanup() )->orphan_posts( $to_orphan );
			} else {
				$job['orphaned'] = 0;
			}

			$job['status'] = 'completed';
			self::save( $job );
		} catch ( \Throwable $e ) {
			// Same cancel/replace race as above: don't resurrect a cancelled (or superseded) job as "failed".
			$current = self::get_live();
			if ( is_array( $current ) && 'running' === $current['status'] && $current['run_id'] === $job['run_id'] ) {
				$job['status'] = 'failed';
				$job['error']  = $e->getMessage();
				self::save( $job );
			}
		} finally {
			if ( get_current_user_id() !== $previous_user ) {
				wp_set_current_user( $previous_user );
			}

			if ( $locked ) {
				self::unlock();
			}
		}
	}

	/**
	 * The job as it is in the database now. An Action Scheduler runner is one long process, and another
	 * request may have changed the job since this one last read it.
	 *
	 * @return array<string,mixed>|null
	 */
	private static function get_live(): ?array {
		wp_cache_delete( self::OPTION_KEY, 'options' );

		return self::get();
	}

	/**
	 * Queues the next chunk, unless one is already waiting: a job has one pending action at a time (see
	 * start()). `as_has_scheduled_action()` can't tell, since it also counts the action running right now.
	 *
	 * @param int $delay Seconds to wait before it can run.
	 */
	private static function queue_chunk( int $delay = 0 ): void {
		$pending = as_get_scheduled_actions(
			[
				'hook'     => self::AS_HOOK,
				'group'    => self::AS_GROUP,
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => 1,
			],
			'ids'
		);

		if ( $pending ) {
			return;
		}

		if ( $delay ) {
			as_schedule_single_action( time() + $delay, self::AS_HOOK, [], self::AS_GROUP );

			return;
		}

		as_enqueue_async_action( self::AS_HOOK, [], self::AS_GROUP );
	}

	private static function save( array $job ): void {
		update_option( self::OPTION_KEY, $job, false );
	}
}
