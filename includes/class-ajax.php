<?php
/**
 * Chunked AJAX handlers backing the admin page's Generate/Cleanup buttons.
 *
 * Both actions do a small amount of work per request (default chunk size 75) so a
 * single request never risks hitting `max_execution_time`; the client-side loop in
 * assets/admin.js keeps calling until the response reports `finished: true`.
 */

namespace TEC\DataGenerator;

class Ajax {

	const NONCE_ACTION = 'tec_data_generator_ajax';

	const ACTION_GENERATE = 'tec_data_generator_generate_batch';
	const ACTION_GENERATE_EVENTS = 'tec_data_generator_generate_events_batch';
	const ACTION_GENERATE_TICKETS = 'tec_data_generator_generate_tickets_batch';
	const ACTION_GENERATE_SERIES = 'tec_data_generator_generate_series_batch';
	const ACTION_CLEANUP  = 'tec_data_generator_cleanup_batch';
	const ACTION_STATUS   = 'tec_data_generator_status';

	const ACTION_SCHEDULE_SCENARIO = 'tec_data_generator_schedule_scenario';
	const ACTION_SCENARIO_STATUS   = 'tec_data_generator_scenario_status';
	const ACTION_CANCEL_SCENARIO   = 'tec_data_generator_cancel_scenario';

	const ACTION_RUN_MIGRATION      = 'tec_data_generator_run_migration';
	const ACTION_REVERT_MIGRATION   = 'tec_data_generator_revert_migration';
	const ACTION_MIGRATION_STATUS   = 'tec_data_generator_migration_status';

	const ACTION_ADD_RSVP      = 'tec_data_generator_add_rsvp_batch';
	const ACTION_ADD_TICKETS   = 'tec_data_generator_add_tickets_batch';
	const ACTION_ADD_ATTENDEES = 'tec_data_generator_add_attendees_batch';

	const TRANSIENT_PREFIX = 'tec_data_generator_run_';
	const MAX_CHUNK_SIZE   = 100;

	/**
	 * Seconds of generation per chunked request. A unit's cost depends on its tickets and attendees
	 * (a V2 RSVP attendee is a real RSVP order, about 0.25 s), so a fixed number of units per request
	 * could run past PHP's or the web server's request timeout. Each request stops after the unit that
	 * crosses this budget and the browser sends the next one.
	 *
	 * Scenario_Job's chunks use the same budget, so the first chunk, which start() runs in the admin's
	 * request, returns within a normal request time, and a cancel takes effect quickly.
	 */
	const TIME_BUDGET = 20;

	public function hook(): void {
		add_action( 'wp_ajax_' . self::ACTION_GENERATE, [ $this, 'handle_generate' ] );
		add_action( 'wp_ajax_' . self::ACTION_GENERATE_EVENTS, [ $this, 'handle_generate_events' ] );
		add_action( 'wp_ajax_' . self::ACTION_GENERATE_TICKETS, [ $this, 'handle_generate_tickets' ] );
		add_action( 'wp_ajax_' . self::ACTION_GENERATE_SERIES, [ $this, 'handle_generate_series' ] );
		add_action( 'wp_ajax_' . self::ACTION_SCHEDULE_SCENARIO, [ $this, 'handle_schedule_scenario' ] );
		add_action( 'wp_ajax_' . self::ACTION_SCENARIO_STATUS, [ $this, 'handle_scenario_status' ] );
		add_action( 'wp_ajax_' . self::ACTION_CANCEL_SCENARIO, [ $this, 'handle_cancel_scenario' ] );
		add_action( 'wp_ajax_' . self::ACTION_CLEANUP, [ $this, 'handle_cleanup' ] );
		add_action( 'wp_ajax_' . self::ACTION_STATUS, [ $this, 'handle_status' ] );
		add_action( 'wp_ajax_' . self::ACTION_RUN_MIGRATION, [ $this, 'handle_run_migration' ] );
		add_action( 'wp_ajax_' . self::ACTION_REVERT_MIGRATION, [ $this, 'handle_revert_migration' ] );
		add_action( 'wp_ajax_' . self::ACTION_MIGRATION_STATUS, [ $this, 'handle_migration_status' ] );
		add_action( 'wp_ajax_' . self::ACTION_ADD_RSVP, [ $this, 'handle_add_rsvp' ] );
		add_action( 'wp_ajax_' . self::ACTION_ADD_TICKETS, [ $this, 'handle_add_tickets' ] );
		add_action( 'wp_ajax_' . self::ACTION_ADD_ATTENDEES, [ $this, 'handle_add_attendees' ] );
	}

	public function handle_generate(): void {
		$this->verify_request();

		$total         = max( 1, (int) ( $_POST['total'] ?? 0 ) );
		$min_attendees = max( 1, (int) ( $_POST['min_attendees'] ?? 1 ) );
		$max_attendees = max( $min_attendees, (int) ( $_POST['max_attendees'] ?? 20 ) );

		$this->chunked_request_handler(
			function ( $run_id ) use ( $total, $min_attendees, $max_attendees ) {
				$raw_event_types = isset( $_POST['event_types'] ) ? sanitize_text_field( wp_unslash( $_POST['event_types'] ) ) : 'single';
				$raw_ticket_type = isset( $_POST['ticket_type'] ) ? sanitize_text_field( wp_unslash( $_POST['ticket_type'] ) ) : 'rsvp';

				return [
					'total'           => $total,
					'done'            => 0,
					'min_attendees'   => $min_attendees,
					'max_attendees'   => $max_attendees,
					'with_venues'     => ! empty( $_POST['with_venues'] ),
					'with_organizers' => ! empty( $_POST['with_organizers'] ),
					'event_types'     => $raw_event_types,
					'ticket_type'     => $raw_ticket_type,
					'date_start'      => $this->post_date( 'date_start' ),
					'date_end'        => $this->post_date( 'date_end' ),
				];
			},
			function ( $generator, $run_id, &$state, $this_run ) {
				$generator->generate_batch( $this_run, $state['done'], [
					'min_attendees'   => $state['min_attendees'],
					'max_attendees'   => $state['max_attendees'],
					'with_venues'     => $state['with_venues'] ?? false,
					'with_organizers' => $state['with_organizers'] ?? false,
					'event_types'     => $state['event_types'] ?? 'single',
					'ticket_type'     => $state['ticket_type'] ?? 'rsvp',
					'date_start'      => $state['date_start'] ?? '',
					'date_end'        => $state['date_end'] ?? '',
				] );
			}
		);
	}

	/**
	 * Chunked "Generate Events" handler: containers only, no tickets.
	 */
	public function handle_generate_events(): void {
		$this->verify_request();

		$total = max( 1, (int) ( $_POST['total'] ?? 0 ) );

		$this->chunked_request_handler(
			function ( $run_id ) use ( $total ) {
				$raw_event_types = isset( $_POST['event_types'] ) ? sanitize_text_field( wp_unslash( $_POST['event_types'] ) ) : 'single';
				$container       = isset( $_POST['container'] ) ? sanitize_text_field( wp_unslash( $_POST['container'] ) ) : 'event';
				$editor          = isset( $_POST['editor'] ) ? sanitize_text_field( wp_unslash( $_POST['editor'] ) ) : '';

				return [
					'total'           => $total,
					'done'            => 0,
					'with_venues'     => ! empty( $_POST['with_venues'] ),
					'with_organizers' => ! empty( $_POST['with_organizers'] ),
					'event_types'     => $raw_event_types,
					'container'       => 'event',
					'editor'          => in_array( $editor, [ 'classic', 'block' ], true ) ? $editor : '',
					'date_start'      => $this->post_date( 'date_start' ),
					'date_end'        => $this->post_date( 'date_end' ),
				];
			},
			function ( $generator, $run_id, &$state, $this_run ) {
				$generator->generate_batch( $this_run, $state['done'], [
					'ticket_type'     => 'none',
					'with_venues'     => $state['with_venues'] ?? false,
					'with_organizers' => $state['with_organizers'] ?? false,
					'event_types'     => $state['event_types'] ?? 'single',
					'container'       => $state['container'] ?? 'event',
					'editor'          => $state['editor'] ?? '',
					'date_start'      => $state['date_start'] ?? '',
					'date_end'        => $state['date_end'] ?? '',
				] );
			}
		);
	}

	/**
	 * Chunked "Generate Tickets" handler. Without an event_id it creates fresh containers
	 * (event or page, classic or block) with tickets attached; with an event_id it attaches
	 * tickets to that existing post (single-shot, capped at MAX_CHUNK_SIZE per request).
	 */
	public function handle_generate_tickets(): void {
		$this->verify_request();

		$event_id = (int) ( $_POST['event_id'] ?? 0 );

		if ( $event_id ) {
			if ( ! get_post( $event_id ) ) {
				wp_send_json_error( [ 'message' => __( 'Invalid Event ID.', 'tec-data-generator' ) ] );
			}

			$quantity      = min( self::MAX_CHUNK_SIZE, max( 1, (int) ( $_POST['quantity'] ?? 1 ) ) );
			$ticket_type   = isset( $_POST['ticket_type'] ) ? sanitize_text_field( wp_unslash( $_POST['ticket_type'] ) ) : 'rsvp';
			$ticket_type   = in_array( $ticket_type, [ 'rsvp', 'paid' ], true ) ? $ticket_type : 'rsvp';
			$min_attendees = max( 1, (int) ( $_POST['min_attendees'] ?? 1 ) );
			$max_attendees = max( $min_attendees, (int) ( $_POST['max_attendees'] ?? 20 ) );

			$run_id    = Data::new_run_id();
			$generator = new Generator( $run_id );

			if ( 'paid' === $ticket_type ) {
				$ticket_ids = $generator->add_paid_tickets( $event_id, $quantity );
			} else {
				$ticket_ids = $generator->add_rsvp_tickets( $event_id, $quantity );
			}

			if ( ! $ticket_ids ) {
				wp_send_json_error( [ 'message' => __( "0 tickets added — either this event's ticket provider doesn't apply here, or ticket creation failed.", 'tec-data-generator' ) ] );
			}

			$attendee_total = 0;

			foreach ( $ticket_ids as $ticket_id ) {
				$attendee_total += count( $generator->add_attendees( $ticket_id, wp_rand( $min_attendees, $max_attendees ) ) );
			}

			wp_send_json_success( [
				'run_id'         => $run_id,
				'done'           => $quantity,
				'total'          => $quantity,
				'finished'       => true,
				'tickets'        => count( $ticket_ids ),
				'attendees'      => $attendee_total,
				'existing_event' => true,
			] );
		}

		$total = max( 1, (int) ( $_POST['total'] ?? 0 ) );

		$this->chunked_request_handler(
			function ( $run_id ) use ( $total ) {
				$raw_event_types = isset( $_POST['event_types'] ) ? sanitize_text_field( wp_unslash( $_POST['event_types'] ) ) : 'single';
				$container       = isset( $_POST['container'] ) ? sanitize_text_field( wp_unslash( $_POST['container'] ) ) : 'event';
				$editor          = isset( $_POST['editor'] ) ? sanitize_text_field( wp_unslash( $_POST['editor'] ) ) : '';
				$ticket_type     = isset( $_POST['ticket_type'] ) ? sanitize_text_field( wp_unslash( $_POST['ticket_type'] ) ) : 'rsvp';
				$min_tickets     = max( 1, (int) ( $_POST['min_tickets'] ?? 1 ) );
				$max_tickets     = max( $min_tickets, (int) ( $_POST['max_tickets'] ?? 1 ) );
				$min_attendees   = max( 1, (int) ( $_POST['min_attendees'] ?? 1 ) );
				$max_attendees   = max( $min_attendees, (int) ( $_POST['max_attendees'] ?? 20 ) );

				return [
					'total'           => $total,
					'done'            => 0,
					'min_attendees'   => $min_attendees,
					'max_attendees'   => $max_attendees,
					'min_tickets'     => $min_tickets,
					'max_tickets'     => $max_tickets,
					'event_types'     => $raw_event_types,
					'container'       => in_array( $container, [ 'event', 'page' ], true ) ? $container : 'event',
					'editor'          => in_array( $editor, [ 'classic', 'block' ], true ) ? $editor : '',
					'ticket_type'     => in_array( $ticket_type, [ 'rsvp', 'paid' ], true ) ? $ticket_type : 'rsvp',
					'with_venues'     => ! empty( $_POST['with_venues'] ),
					'with_organizers' => ! empty( $_POST['with_organizers'] ),
					'date_start'      => $this->post_date( 'date_start' ),
					'date_end'        => $this->post_date( 'date_end' ),
				];
			},
			function ( $generator, $run_id, &$state, $this_run ) {
				$generator->generate_batch( $this_run, $state['done'], [
					'min_attendees'      => $state['min_attendees'],
					'max_attendees'      => $state['max_attendees'],
					'min_rsvps_per_unit' => $state['min_tickets'],
					'max_rsvps_per_unit' => $state['max_tickets'],
					'event_types'        => $state['event_types'] ?? 'single',
					'container'          => $state['container'] ?? 'event',
					'editor'             => $state['editor'] ?? '',
					'ticket_type'        => $state['ticket_type'] ?? 'rsvp',
					'with_venues'        => $state['with_venues'] ?? false,
					'with_organizers'    => $state['with_organizers'] ?? false,
					'date_start'         => $state['date_start'] ?? '',
					'date_end'           => $state['date_end'] ?? '',
				] );
			}
		);
	}

	/**
	 * Chunked "Generate Series" handler. Creates series with events grouped together.
	 */
	public function handle_generate_series(): void {
		$this->verify_request();

		$total              = max( 1, (int) ( $_POST['total'] ?? 0 ) );
		$events_per_series  = max( 1, (int) ( $_POST['events_per_series'] ?? 5 ) );
		$min_attendees      = max( 1, (int) ( $_POST['min_attendees'] ?? 1 ) );
		$max_attendees      = max( $min_attendees, (int) ( $_POST['max_attendees'] ?? 20 ) );
		$ticket_type        = isset( $_POST['ticket_type'] ) ? sanitize_text_field( wp_unslash( $_POST['ticket_type'] ) ) : 'rsvp';
		$editor             = isset( $_POST['editor'] ) ? sanitize_text_field( wp_unslash( $_POST['editor'] ) ) : '';

		$this->chunked_request_handler(
			function ( $run_id ) use ( $total, $min_attendees, $max_attendees, $ticket_type, $events_per_series, $editor ) {
				return [
					'total'              => $total,
					'done'               => 0,
					'events_per_series'  => $events_per_series,
					'min_attendees'      => $min_attendees,
					'max_attendees'      => $max_attendees,
					'with_venues'        => ! empty( $_POST['with_venues'] ),
					'with_organizers'    => ! empty( $_POST['with_organizers'] ),
					'ticket_type'        => in_array( $ticket_type, [ 'rsvp', 'paid', 'none' ], true ) ? $ticket_type : 'rsvp',
					'date_start'         => $this->post_date( 'date_start' ),
					'date_end'           => $this->post_date( 'date_end' ),
					'editor'             => in_array( $editor, [ 'classic', 'block' ], true ) ? $editor : '',
				];
			},
			function ( $generator, $run_id, &$state, $this_run ) {
				$generator->generate_series( $this_run, $state['done'], $state['events_per_series'], [
					'min_attendees'    => $state['min_attendees'],
					'max_attendees'    => $state['max_attendees'],
					'with_venues'      => $state['with_venues'],
					'with_organizers'  => $state['with_organizers'],
					'ticket_type'      => $state['ticket_type'],
					'date_start'       => $state['date_start'] ?? '',
					'date_end'         => $state['date_end'] ?? '',
					'editor'           => $state['editor'] ?? '',
				] );
			}
		);
	}

	/**
	 * Schedules a scenario as a background Action Scheduler job (see Scenario_Job) and returns
	 * immediately with the resolved unit count/orphan rate — the admin page only has to poll
	 * handle_scenario_status() afterward, it never drives the generation itself.
	 */
	public function handle_schedule_scenario(): void {
		$this->verify_request();

		$type          = isset( $_POST['type'] ) ? sanitize_text_field( wp_unslash( $_POST['type'] ) ) : '';
		$min_attendees = max( 1, (int) ( $_POST['min_attendees'] ?? 1 ) );
		$max_attendees = max( $min_attendees, (int) ( $_POST['max_attendees'] ?? 20 ) );

		$result = ( new Scenario_Job() )->start(
			$type,
			$min_attendees,
			$max_attendees,
			! empty( $_POST['with_venues'] ),
			! empty( $_POST['with_organizers'] ),
			$this->post_date( 'date_start' ),
			$this->post_date( 'date_end' )
		);

		if ( ! $result['success'] ) {
			wp_send_json_error( $result );
		}

		wp_send_json_success( $this->scenario_job_response( $result['job'] ) );
	}

	public function handle_scenario_status(): void {
		$this->verify_request();

		$job = Scenario_Job::get();

		if ( ! $job ) {
			wp_send_json_success( [ 'status' => 'idle' ] );
			return;
		}

		wp_send_json_success( $this->scenario_job_response( $job ) );
	}

	public function handle_cancel_scenario(): void {
		$this->verify_request();

		$job = Scenario_Job::get();

		if ( ! $job ) {
			wp_send_json_success( [ 'success' => true, 'message' => 'No scenario running.' ] );
			return;
		}

		// Mark job as canceled and clear it
		delete_option( Scenario_Job::OPTION_KEY );

		// Cancel all pending Action Scheduler actions for this job
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( Scenario_Job::AS_HOOK, [], Scenario_Job::AS_GROUP );
		}

		wp_send_json_success( [
			'success' => true,
			'message' => sprintf(
				/* translators: %s: scenario type (usual/edge) */
				__( 'Scenario "%s" canceled. Pending Action Scheduler tasks cleared.', 'tec-data-generator' ),
				$job['type']
			),
		] );
	}

	/**
	 * @param array<string,mixed> $job
	 *
	 * @return array<string,mixed>
	 */
	private function scenario_job_response( array $job ): array {
		return [
			'run_id'         => $job['run_id'],
			'type'           => $job['type'],
			'status'         => $job['status'],
			'done'           => $job['done'],
			'total'          => $job['total'],
			'orphan_rate'    => $job['orphan_rate'],
			'orphaned'       => $job['orphaned'],
			'ticket_total'   => $job['ticket_total'],
			'attendee_total' => $job['attendee_total'],
			'error'          => $job['error'],
		];
	}

	public function handle_cleanup(): void {
		$this->verify_request();

		// Capped at 75 server-side (not just the JS default) so a client-supplied chunk_size can't
		// push a single request past a typical request timeout the way Scenario_Job::CHUNK_SIZE did.
		$chunk_size = min( 75, max( 1, (int) ( $_POST['chunk_size'] ?? 75 ) ) );

		// Optional run filter, like `wp tec-data-generator cleanup --run=<run_id>`.
		$run_id = isset( $_POST['run'] ) ? sanitize_text_field( wp_unslash( $_POST['run'] ) ) : '';
		$run_id = '' !== $run_id ? $run_id : null;

		$cleanup   = new Cleanup();
		$removed   = $cleanup->cleanup_batch( $chunk_size, $run_id );
		$remaining = $cleanup->count_all( $run_id );

		// Stall guard: if a batch deletes nothing yet records remain, `wp_delete_post()` is
		// failing for them (a plugin's `pre_delete_post` filter, or similar) — stop here with
		// an error instead of the client looping on an unchanging "26 remaining" forever.
		if ( 0 === $removed && $remaining > 0 ) {
			wp_send_json_error( [
				'message' => sprintf(
					/* translators: %d: number of records that could not be deleted */
					__( 'Cleanup stalled: %d generated record(s) could not be deleted (wp_delete_post() failed for all of them, likely blocked by another plugin). Check the site error log.', 'tec-data-generator' ),
					$remaining
				),
				'remaining' => $remaining,
			] );
		}

		wp_send_json_success( [
			'removed_this_batch' => $removed,
			'remaining'          => $remaining,
			'finished'           => 0 === $remaining,
			'run'                => $run_id,
		] );
	}

	public function handle_status(): void {
		$this->verify_request();

		wp_send_json_success( ( new Cleanup() )->count_by_type() );
	}

	public function handle_run_migration(): void {
		$this->verify_request();

		$this->send_migration_result( ( new Migration() )->run() );
	}

	public function handle_revert_migration(): void {
		$this->verify_request();

		$this->send_migration_result( ( new Migration() )->revert() );
	}

	private function send_migration_result( array $result ): void {
		if ( $result['success'] ) {
			wp_send_json_success( $result );
		}

		wp_send_json_error( $result );
	}

	public function handle_migration_status(): void {
		$this->verify_request();

		$migration = new Migration();

		wp_send_json_success( [
			'label'     => $migration->get_status_label(),
			'can_run'   => $migration->can_run(),
			'can_revert' => $migration->can_revert(),
		] );
	}

	public function handle_add_rsvp(): void {
		$this->verify_request();

		$event_id = (int) ( $_POST['event_id'] ?? 0 );
		$quantity = min( self::MAX_CHUNK_SIZE, max( 1, (int) ( $_POST['quantity'] ?? 1 ) ) );

		if ( ! $event_id || ! get_post( $event_id ) ) {
			wp_send_json_error( [ 'message' => __( 'Invalid Event ID.', 'tec-data-generator' ) ] );
		}

		$run_id     = Data::new_run_id();
		$generator  = new Generator( $run_id );
		$ticket_ids = $generator->add_rsvp_tickets( $event_id, $quantity, $this->post_ticket_options() );

		wp_send_json_success( [ 'created' => count( $ticket_ids ), 'run_id' => $run_id ] );
	}

	public function handle_add_tickets(): void {
		$this->verify_request();

		$event_id = (int) ( $_POST['event_id'] ?? 0 );
		$quantity = min( self::MAX_CHUNK_SIZE, max( 1, (int) ( $_POST['quantity'] ?? 1 ) ) );

		if ( ! $event_id || ! get_post( $event_id ) ) {
			wp_send_json_error( [ 'message' => __( 'Invalid Event ID.', 'tec-data-generator' ) ] );
		}

		$options                    = $this->post_ticket_options();
		$options['shared_capacity'] = ! empty( $_POST['shared_capacity'] );

		$run_id     = Data::new_run_id();
		$generator  = new Generator( $run_id );
		$ticket_ids = $generator->add_paid_tickets( $event_id, $quantity, $options );

		if ( ! $ticket_ids ) {
			wp_send_json_error( [ 'message' => __( "0 tickets added — either this event's ticket provider is RSVP (paid tickets don't apply), or ticket creation failed. Check the site error log if you expected a paid provider here.", 'tec-data-generator' ) ] );
		}

		wp_send_json_success( [ 'created' => count( $ticket_ids ), 'run_id' => $run_id ] );
	}

	public function handle_add_attendees(): void {
		$this->verify_request();

		$ticket_id = (int) ( $_POST['ticket_id'] ?? 0 );
		$quantity  = min( self::MAX_CHUNK_SIZE, max( 1, (int) ( $_POST['quantity'] ?? 1 ) ) );

		if ( ! $ticket_id || ! get_post( $ticket_id ) ) {
			wp_send_json_error( [ 'message' => __( 'Invalid Ticket ID.', 'tec-data-generator' ) ] );
		}

		$run_id       = Data::new_run_id();
		$generator    = new Generator( $run_id );
		$attendee_ids = $generator->add_attendees( $ticket_id, $quantity );

		wp_send_json_success( [ 'created' => count( $attendee_ids ), 'run_id' => $run_id ] );
	}

	/**
	 * Shared chunked-request handler: manages transient state across requests,
	 * chunks work, and sends progress responses. Eliminates duplication across
	 * handle_generate, handle_generate_events, handle_generate_tickets.
	 *
	 * @param callable $get_state Callback: (run_id) => initial state if state doesn't exist.
	 * @param callable $process_chunk Callback: (generator, run_id, state) => void (mutates state in-place).
	 *
	 * @return void Sends JSON response directly via wp_send_json_success/error.
	 */
	private function chunked_request_handler( callable $get_state, callable $process_chunk ): void {
		$total      = max( 1, (int) ( $_POST['total'] ?? 0 ) );
		$chunk_size = min( self::MAX_CHUNK_SIZE, max( 1, (int) ( $_POST['chunk_size'] ?? 75 ) ) );
		$run_id     = isset( $_POST['run_id'] ) ? sanitize_text_field( wp_unslash( $_POST['run_id'] ) ) : '';
		$state      = $run_id ? get_transient( self::TRANSIENT_PREFIX . $run_id ) : false;

		if ( ! is_array( $state ) ) {
			$run_id = Data::new_run_id();
			$state  = $get_state( $run_id );
		}

		$remaining = max( 0, $state['total'] - $state['done'] );
		$this_run  = min( $chunk_size, $remaining );

		if ( $this_run > 0 ) {
			$generator = new Generator( $run_id );
			$deadline  = microtime( true ) + self::TIME_BUDGET;

			try {
				// One unit at a time, so the request can stop once the time budget is used.
				for ( $i = 0; $i < $this_run; $i++ ) {
					$process_chunk( $generator, $run_id, $state, 1 );
					++$state['done'];

					if ( microtime( true ) >= $deadline ) {
						break;
					}
				}
			} catch ( \Exception $e ) {
				wp_send_json_error( [ 'message' => $e->getMessage() ] );
			}
		}

		set_transient( self::TRANSIENT_PREFIX . $run_id, $state, HOUR_IN_SECONDS );

		wp_send_json_success( [
			'run_id'   => $run_id,
			'done'     => $state['done'],
			'total'    => $state['total'],
			'finished' => $state['done'] >= $state['total'],
		] );
	}

	/**
	 * Capacity options for `add-rsvp` / `add-tickets`, read the way the CLI's `parse_ticket_options()` reads
	 * its flags: capacity and stock only when given, so the Generator's defaults apply otherwise.
	 *
	 * @return array{capacity?:int,stock?:int,unlimited_capacity?:bool}
	 */
	private function post_ticket_options(): array {
		if ( ! empty( $_POST['unlimited_capacity'] ) ) {
			return [ 'unlimited_capacity' => true ];
		}

		$options = [];

		foreach ( [ 'capacity', 'stock' ] as $key ) {
			if ( isset( $_POST[ $key ] ) && '' !== $_POST[ $key ] ) {
				$options[ $key ] = max( 0, (int) $_POST[ $key ] );
			}
		}

		return $options;
	}

	private function post_date( string $key ): string {
		return isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
	}

	private function verify_request(): void {
		check_ajax_referer( self::NONCE_ACTION, 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => 'Forbidden' ], 403 );
		}
	}
}
