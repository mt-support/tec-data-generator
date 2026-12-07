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
	 * Seconds without saved progress, and with no chunk queued or running, after which a "running"
	 * job counts as stalled (its chunk was killed by a timeout or out of memory) and start() may
	 * replace it. Well over a chunk's time budget (Ajax::TIME_BUDGET), so a chunk still running in
	 * another request isn't taken for a stalled one.
	 */
	const STALL_AFTER = 120;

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
	 * Whether a running job has stopped for good: no chunk queued or running, and no progress saved
	 * for STALL_AFTER seconds. That happens when a chunk is killed before it queues the next one (a
	 * web server timeout or running out of memory; an exception marks the job failed instead). Its
	 * records keep their run ID, so cleanup still finds them.
	 */
	public static function is_stalled(): bool {
		$job = self::get();

		if ( ! is_array( $job ) || 'running' !== $job['status'] || ! self::is_available() ) {
			return false;
		}

		if ( as_has_scheduled_action( self::AS_HOOK, [], self::AS_GROUP ) ) {
			return false;
		}

		return time() - (int) ( $job['updated_at'] ?? 0 ) > self::STALL_AFTER;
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
		$job = self::get();

		if ( ! is_array( $job ) || 'running' !== $job['status'] ) {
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

				// One unit at a time, stopping once the time budget is used (see Ajax::TIME_BUDGET).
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
			}

			// A cancel request (or a new scenario) may have replaced the option while this chunk's
			// generate_batch() call was running. Re-check the live state before persisting or
			// rescheduling, so an in-flight chunk can't resurrect a cancelled job or stomp a newer one.
			$current = self::get();
			if ( ! is_array( $current ) || 'running' !== $current['status'] || $current['run_id'] !== $job['run_id'] ) {
				return;
			}

			if ( $job['done'] < $job['total'] ) {
				self::save( $job );
				as_enqueue_async_action( self::AS_HOOK, [], self::AS_GROUP );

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
			$current = self::get();
			if ( is_array( $current ) && 'running' === $current['status'] && $current['run_id'] === $job['run_id'] ) {
				$job['status'] = 'failed';
				$job['error']  = $e->getMessage();
				self::save( $job );
			}
		} finally {
			if ( get_current_user_id() !== $previous_user ) {
				wp_set_current_user( $previous_user );
			}
		}
	}

	private static function save( array $job ): void {
		$job['updated_at'] = time();

		update_option( self::OPTION_KEY, $job, false );
	}
}
