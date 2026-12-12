<?php
/**
 * Creates RSVP tickets (with attendees) on freshly created Event/Page/Post content, in
 * whichever shape the site's RSVP feature runs — legacy V1 or V2 Tickets Commerce —
 * using the same production code paths real user-created data goes through.
 */

namespace TEC\DataGenerator;

use TEC\Tickets\Commerce\Module as Tickets_Commerce;
use TEC\Tickets\Commerce\Ticket as Tickets_Commerce_Ticket;
use TEC\Tickets\RSVP\V2\Constants as RSVP_V2;
use Tribe__Tickets__RSVP;

class Generator {

	/**
	 * Post kinds that get a featured image. Tickets/attendees are excluded: a thumbnail on an
	 * RSVP ticket post is meaningless, and it used to double the (by far most expensive) part
	 * of a run.
	 */
	const IMAGE_POOL_SIZE = 8;

	const FEATURED_IMAGE_KINDS = [ 'event', 'page', 'post', 'venue', 'organizer', 'series' ];

	/**
	 * Meta key Event Tickets Plus links a WooCommerce attendee to its order with
	 * (`Tribe__Tickets_Plus__Commerce__WooCommerce__Main::ATTENDEE_ORDER_KEY`).
	 */
	const WC_ATTENDEE_ORDER_META_KEY = '_tribe_wooticket_order';

	const PAID_TICKET_TYPES = [ 'Standard', 'General', 'Basic', 'Student', 'Early Bird', 'VIP', 'Platinum' ];

	/**
	 * Virtual meeting platforms cycled randomly across generated virtual events.
	 *
	 * @var array<string,array{label:string,url:string}>
	 */
	const VIRTUAL_PLATFORMS = [
		'zoom'        => [ 'label' => 'Zoom', 'url' => 'https://zoom.us/j/%s' ],
		'google_meet' => [ 'label' => 'Google Meet', 'url' => 'https://meet.google.com/%s' ],
		'teams'       => [ 'label' => 'Microsoft Teams', 'url' => 'https://teams.microsoft.com/l/meetup-join/%s' ],
	];

	/**
	 * @var string
	 */
	private $run_id;

	/**
	 * @var array
	 */
	private $options = [];

	/**
	 * @var int[]
	 */
	private $venue_pool = [];

	/**
	 * @var int[]
	 */
	private $organizer_pool = [];

	/**
	 * @var int[]
	 */
	private $image_pool = [];

	/**
	 * Whether the performance guards are on (see run_with_performance_guards()).
	 *
	 * @var bool
	 */
	private $guarded = false;

	public function __construct( string $run_id ) {
		$this->run_id = $run_id;
	}

	/**
	 * Makes sure generated records have an author, as records made in wp-admin always do.
	 *
	 * Without a logged-in user (WP-CLI without `--user`, Action Scheduler, cron) WordPress saves
	 * `post_author` 0, which no UI-made record has. In that case the first administrator becomes
	 * the current user. Callers without a user call this before generating: the CLI for the rest of
	 * its command, the scenario job for one chunk only (it switches back afterwards).
	 *
	 * @return int The administrator's ID when it switched to one, 0 when a user was already set
	 *             (or the site has no administrator).
	 */
	public static function ensure_author(): int {
		if ( get_current_user_id() ) {
			return 0;
		}

		$admins = get_users( [
			'role'    => 'administrator',
			'orderby' => 'ID',
			'order'   => 'ASC',
			'number'  => 1,
			'fields'  => 'ID',
		] );

		if ( empty( $admins ) ) {
			return 0;
		}

		wp_set_current_user( (int) $admins[0] );

		return (int) $admins[0];
	}

	/**
	 * Generates $count post+ticket+attendees units, starting at global sequence $offset.
	 *
	 * @param int   $count   How many units to generate in this call.
	 * @param int   $offset  Global sequence offset (keeps the post-type round robin and
	 *                       name/email uniqueness stable across multiple chunked calls).
	 * @param array $options {
	 *     @type int $min_attendees      Minimum attendees per ticket. Default 1.
	 *     @type int $max_attendees      Maximum attendees per ticket. Default 20.
	 *     @type int $min_rsvps_per_unit Minimum RSVP tickets per post. Default 1.
	 *     @type int $max_rsvps_per_unit Maximum RSVP tickets per post. Default 1.
	 *     @type bool $with_venues        Attach a random generated Venue to each Event unit. Default false.
	 *     @type bool $with_organizers    Attach a random generated Organizer to each Event unit. Default false.
	 *     @type string[] $event_types    Event subtypes for tribe_events units: single, recurring, virtual.
	 *                                    Default [ 'single' ] (pre-existing behavior).
	 *     @type string $ticket_type      Ticket attachment mode: rsvp, paid, or none. Default 'rsvp'.
	 *     @type string $container        Container filter: mixed (even Event/Page/Post split, default),
	 *                                    event (tribe_events only), or page (pages only).
	 *     @type string $editor           Container editor: classic (plain post_content, default) or
	 *                                    block (Gutenberg paragraph/heading markup). Tickets always use
	 *                                    the production ticket_add() path regardless of editor.
	 * }
	 *
	 * @throws \Exception When a requested event/ticket type needs a plugin that isn't active.
	 *
	 * @return array{created:int,post_ids:int[],ticket_ids:int[],attendee_ids:int[]}
	 */
	public function generate_batch( int $count, int $offset, array $options = [] ): array {
		$this->options = $options;

		// Fail fast with a clear message before creating anything, so a bad flag
		// combination never leaves half a run behind.
		$this->options['event_types'] = $this->normalize_event_types( $this->options['event_types'] ?? [ 'single' ] );
		$this->options['ticket_type'] = $this->options['ticket_type'] ?? 'rsvp';
		$this->options['container'] = $this->normalize_container( $this->options['container'] ?? 'mixed' );
		$this->options['editor'] = $this->normalize_editor( $this->options['editor'] ?? '' );
		$this->normalize_date_range();
		$this->validate_options();

		return $this->run_with_performance_guards( function () use ( $count, $offset ) {
			$post_ids     = [];
			$ticket_ids   = [];
			$attendee_ids = [];

			for ( $i = 0; $i < $count; $i++ ) {
				$seq       = $offset + $i;
				$post_type = $this->post_type_for_sequence( $seq );

				try {
					$post_id = 'tribe_events' === $post_type
						? $this->create_event_by_type( $seq, $this->event_type_for_sequence( $seq, $this->options['event_types'] ) )
						: $this->create_page_or_post( $post_type, $seq );
				} catch ( \Exception $e ) {
					// A dependency may have been deactivated mid-run (chunked AJAX/background
					// jobs span many requests) — skip this unit with a warning instead of
					// aborting the whole run.
					error_log( sprintf( '[tec-data-generator] Skipping unit %d: %s', $seq, $e->getMessage() ) );
					continue;
				}

				if ( ! $post_id ) {
					continue;
				}
				$post_ids[] = $post_id;

				$result = $this->attach_tickets( $post_id, $seq );

				$ticket_ids   = array_merge( $ticket_ids, $result['ticket_ids'] );
				$attendee_ids = array_merge( $attendee_ids, $result['attendee_ids'] );
			}

			return [
				'created'      => count( $post_ids ),
				'post_ids'     => $post_ids,
				'ticket_ids'   => $ticket_ids,
				'attendee_ids' => $attendee_ids,
			];
		} );
	}

	/**
	 * Adds RSVP tickets to an existing event, outside the normal generate_batch() unit flow —
	 * backs the standalone `add-rsvp` CLI/AJAX command.
	 *
	 * @param array{capacity?:int,stock?:int,unlimited_capacity?:bool} $options
	 *
	 * @return int[] Created ticket IDs.
	 */
	public function add_rsvp_tickets( int $event_id, int $quantity, array $options = [] ): array {
		$ticket_ids = [];

		for ( $i = 0; $i < $quantity; $i++ ) {
			$ticket_id = $this->create_adhoc_rsvp_ticket( $event_id, $options );

			if ( $ticket_id ) {
				$ticket_ids[] = $ticket_id;
			}
		}

		return $ticket_ids;
	}

	private function create_adhoc_rsvp_ticket( int $event_id, array $options ): int {
		$unlimited = ! empty( $options['unlimited_capacity'] );
		$capacity  = $unlimited ? null : (int) ( $options['capacity'] ?? wp_rand( 20, 200 ) );

		$ticket_id = $this->add_rsvp_ticket( $event_id, [
			'name'           => 'RSVP ' . uniqid(),
			'description'    => 'Generated RSVP ticket added to existing event.',
			'capacity'       => $capacity,
			'stock'          => $unlimited ? null : (int) ( $options['stock'] ?? $capacity ),
			'show_not_going' => $this->random_show_not_going(),
		] );

		if ( ! $ticket_id ) {
			return 0;
		}

		$this->tag_generated( $ticket_id, 'ticket' );

		return $ticket_id;
	}

	/**
	 * Adds paid tickets (via whatever provider the event already uses — Tickets Commerce, PayPal,
	 * etc.) to an existing event. Backs `add-tickets`, plus the `paid` ticket type of
	 * `generate`/`generate-tickets`/`generate-series`.
	 *
	 * @param array{capacity?:int,stock?:int,unlimited_capacity?:bool,shared_capacity?:bool} $options
	 *
	 * @return int[] Created ticket IDs. Empty if the event's ticket provider is RSVP.
	 */
	public function add_paid_tickets( int $event_id, int $quantity, array $options = [] ): array {
		$provider = \Tribe__Tickets__Tickets::get_event_ticket_provider( $event_id );

		if ( is_string( $provider ) ) {
			$provider = new $provider();
		}

		if ( ! $provider || \Tribe__Tickets__RSVP::class === get_class( $provider ) ) {
			return [];
		}

		$ticket_ids = [];

		for ( $i = 0; $i < $quantity; $i++ ) {
			$ticket_id = $this->create_paid_ticket( $provider, $event_id, $options );

			if ( $ticket_id ) {
				$ticket_ids[] = $ticket_id;
			}
		}

		return $ticket_ids;
	}

	private function create_paid_ticket( $provider, int $event_id, array $options ): int {
		$type  = self::PAID_TICKET_TYPES[ array_rand( self::PAID_TICKET_TYPES ) ];
		$price = wp_rand( 10, 150 );

		$data = [
			'ticket_name'             => "{$type} Ticket",
			'ticket_price'            => $price,
			'ticket_description'      => "Generated {$type} ticket added to existing event.",
			'ticket_show_description' => 1,
			'tribe-ticket'            => $this->paid_ticket_stock_data( $event_id, $options ),
		];

		$ticket_id = $provider->ticket_add( $event_id, $data );

		if ( ! $ticket_id ) {
			return 0;
		}

		$this->tag_generated( (int) $ticket_id, 'paid_ticket' );

		return (int) $ticket_id;
	}

	/**
	 * The ticket form's capacity fields (`tribe-ticket[...]`) for a paid ticket, as the form sends them for
	 * each capacity choice. Tickets Commerce and WooCommerce read them the same way.
	 *
	 * - Unlimited: an empty mode, so no stock is kept at all. Without it the provider saved an "own"
	 *   ticket with stock 0, out of stock.
	 * - Shared: the event's shared capacity (`event_capacity`) and no capacity of the ticket's own, so the
	 *   ticket uses the shared pool. Without `event_capacity` the event had no pool and the ticket had
	 *   stock 0. A given capacity sets the pool only when the event has none yet; once it has one, the form
	 *   shows it and sends it back unchanged. Sending a different pool there only moves the event's stock
	 *   level, not its capacity, which leaves the event in a state the editor doesn't make.
	 * - Own: the ticket's capacity, and stock only when one is given (the provider derives it otherwise).
	 *
	 * @param array{capacity?:int,stock?:int,unlimited_capacity?:bool,shared_capacity?:bool} $options
	 *
	 * @return array<string,int|string>
	 */
	private function paid_ticket_stock_data( int $event_id, array $options ): array {
		if ( ! empty( $options['unlimited_capacity'] ) ) {
			return [
				'mode'     => '',
				'capacity' => '',
			];
		}

		if ( ! empty( $options['shared_capacity'] ) ) {
			$event_stock = new \Tribe__Tickets__Global_Stock( $event_id );
			$pool        = $event_stock->is_enabled()
				? (int) tribe_tickets_get_capacity( $event_id )
				: (int) ( $options['capacity'] ?? wp_rand( 20, 200 ) );

			return [
				'mode'           => \Tribe__Tickets__Global_Stock::GLOBAL_STOCK_MODE,
				'event_capacity' => $pool,
				'capacity'       => '',
			];
		}

		$stock_data = [
			'mode'     => \Tribe__Tickets__Global_Stock::OWN_STOCK_MODE,
			'capacity' => (int) ( $options['capacity'] ?? wp_rand( 20, 200 ) ),
		];

		if ( isset( $options['stock'] ) ) {
			$stock_data['stock'] = (int) $options['stock'];
		}

		return $stock_data;
	}

	/**
	 * Adds attendees to an existing ticket (V1 RSVP, V2 RSVP or paid) — backs the standalone
	 * `add-attendees` CLI/AJAX command. V1 RSVP attendees are built directly via the same
	 * `wp_insert_post()` writer `generate_batch()` uses (`create_single_attendee()`) rather than
	 * `tribe( 'tickets.rsvp' )->create_attendee_for_ticket()`: that method forwards its `$ticket`
	 * argument into Event Tickets 5.30's `Tribe__Tickets__Attendees::create_attendee()`, which only
	 * accepts a `Tribe__Tickets__Ticket_Object|int` — a `WP_Post` fails its `is_numeric()` check and
	 * falls through to `$ticket->get_provider()`, a fatal `\Error`. V2 RSVP attendees RSVP the way a
	 * visitor does (`create_rsvp_v2_attendee()`), paid ones are added the way the admin's Add Attendee
	 * does (`create_provider_attendee()`).
	 *
	 * @param int $offset Index of the first attendee, when a chunked caller adds them over several calls:
	 *                    it's part of each attendee's email, which would repeat otherwise.
	 *
	 * @return int[] Created attendee IDs.
	 */
	public function add_attendees( int $ticket_id, int $quantity, int $offset = 0 ): array {
		$attendee_ids = [];
		$ticket_post  = get_post( $ticket_id );

		if ( ! $ticket_post ) {
			return [];
		}

		$is_v1_rsvp = 'tribe_rsvp_tickets' === $ticket_post->post_type;
		$is_v2_rsvp = ! $is_v1_rsvp && $this->is_v2_rsvp_ticket( $ticket_id );
		$event_id   = $this->event_for_ticket( $ticket_id, $is_v1_rsvp );

		if ( $is_v1_rsvp && ! $event_id ) {
			return [];
		}

		for ( $i = $offset; $i < $offset + $quantity; $i++ ) {
			try {
				$attendee_id = $is_v1_rsvp
					? $this->create_single_attendee( $ticket_id, $event_id, md5( uniqid( "adhoc-{$ticket_id}-{$i}", true ) ), $this->random_rsvp_status( $ticket_id ), $i )
					: ( $is_v2_rsvp
						? $this->create_rsvp_v2_attendee( $ticket_id, $i, $this->random_rsvp_status( $ticket_id ) )
						: $this->create_provider_attendee( $ticket_id, $i ) );
			} catch ( \Throwable $e ) {
				continue;
			}

			if ( $attendee_id ) {
				$attendee_ids[] = $attendee_id;
			}
		}

		$this->clear_attendee_cache( $event_id );

		return $attendee_ids;
	}

	/**
	 * Generates series with events. Each series contains N events (default 5) with different
	 * venues/organizers, optionally with tickets.
	 *
	 * @param int   $count              Number of series to create.
	 * @param int   $offset             Global sequence offset for name uniqueness.
	 * @param int   $events_per_series  Events per series (default 5).
	 * @param array $options            {
	 *     @type int $min_attendees      Minimum attendees per ticket. Default 1.
	 *     @type int $max_attendees      Maximum attendees per ticket. Default 20.
	 *     @type bool $with_venues       Attach different venue to each event. Default false.
	 *     @type bool $with_organizers   Attach different organizer to each event. Default false.
	 *     @type string $ticket_type     Ticket mode: rsvp, paid, or none. Default 'rsvp'.
	 *     @type string $editor          Container editor: classic or block. Default: the editor events open in.
	 * }
	 *
	 * @return array{created:int,series_ids:int[],post_ids:int[],ticket_ids:int[],attendee_ids:int[]}
	 */
	public function generate_series( int $count, int $offset, int $events_per_series = 5, array $options = [] ): array {
		$this->options = $options;
		$this->options['ticket_type'] = $this->options['ticket_type'] ?? 'rsvp';
		$this->options['editor'] = $this->normalize_editor( $this->options['editor'] ?? '' );
		$this->options['event_types'] = [ 'single' ];
		$this->normalize_date_range();

		return $this->run_with_performance_guards( function () use ( $count, $offset, $events_per_series ) {
			$series_ids   = [];
			$post_ids     = [];
			$ticket_ids   = [];
			$attendee_ids = [];

			for ( $s = 0; $s < $count; $s++ ) {
				$series_seq  = $offset + $s;
				$series_id   = $this->create_series( $series_seq );

				if ( ! $series_id ) {
					continue;
				}

				$series_ids[] = $series_id;

				for ( $e = 0; $e < $events_per_series; $e++ ) {
					$event_seq = ( $series_seq * 1000 ) + $e;
					$venue_id  = ! empty( $this->options['with_venues'] ) ? $this->pick_venue() : 0;
					$org_id    = ! empty( $this->options['with_organizers'] ) ? $this->pick_organizer() : 0;

					try {
						$event_id = $this->create_single_event( $event_seq, $venue_id, $org_id );

						if ( $event_id ) {
							$post_ids[] = $event_id;
							$this->link_event_to_series( $event_id, $series_id );

							$attached = $this->attach_tickets( $event_id, $event_seq );
							$ticket_ids   = array_merge( $ticket_ids, $attached['ticket_ids'] );
							$attendee_ids = array_merge( $attendee_ids, $attached['attendee_ids'] );
						}
					} catch ( \Exception $e ) {
						continue;
					}
				}
			}

			return [
				'created'      => count( $series_ids ),
				'series_ids'   => $series_ids,
				'post_ids'     => $post_ids,
				'ticket_ids'   => $ticket_ids,
				'attendee_ids' => $attendee_ids,
			];
		} );
	}

	/**
	 * Creates a `tribe_event_series` post the way Events > Series > Add New does: a plain post save,
	 * with Events Calendar Pro's own `save_post` handlers running on it. (Its `tec_series()`
	 * repository can only query: it has no create arguments, and `create()` fatals.)
	 *
	 * `Series::vinsert()`, used before, is how Events Calendar Pro makes the automatic Series of a
	 * recurring event: it flags the Series as auto-generated, so Events Calendar Pro could later
	 * delete or retitle it along with its events.
	 */
	private function create_series( int $seq ): int {
		$series_post_type = '\TEC\Events_Pro\Custom_Tables\V1\Series\Post_Type';

		if ( ! class_exists( $series_post_type ) ) {
			return 0;
		}

		$series_id = wp_insert_post( [
			'post_type'   => $series_post_type::POSTTYPE,
			'post_title'  => Data::random_event_title() . " Series (#{$seq})",
			'post_status' => 'publish',
		], true );

		if ( is_wp_error( $series_id ) || ! $series_id ) {
			return 0;
		}

		$series_id = (int) $series_id;

		// The Series editor's "Show Series title" box is ticked on a new Series. Its save handler runs
		// on `save_post` and reads the box from the request, so it saved "off" during create().
		update_post_meta( $series_id, '_tec-series-show-title', '1' );

		// Series have no block editor, so their ticket settings are always the classic editor's.
		$this->save_ticket_settings( $series_id, 'classic' );
		$this->tag_generated( $series_id, 'series' );

		return $series_id;
	}

	/**
	 * Adds an event to a Series through Events Calendar Pro's Series relationship API, the call the
	 * Series editor's event list ends in. It also drops any Series the event was in before, since an
	 * event can only be in one.
	 */
	private function link_event_to_series( int $post_id, int $series_id ): bool {
		$relationship_class = '\TEC\Events_Pro\Custom_Tables\V1\Series\Relationship';
		$series             = get_post( $series_id );

		if ( ! class_exists( $relationship_class ) || ! $series instanceof \WP_Post ) {
			return false;
		}

		try {
			tribe( $relationship_class )->with_series( $series, [ $post_id ], false );

			return true;
		} catch ( \Exception $e ) {
			return false;
		}
	}

	/**
	 * Round-robins post types by global sequence, guaranteeing an even 3-way split
	 * regardless of how many chunked calls it takes to reach the total count.
	 * The `container` option restricts this: 'event' always returns tribe_events,
	 * 'page' always returns page, 'mixed' keeps the legacy 3-way split.
	 */
	private function post_type_for_sequence( int $seq ): string {
		$container = $this->options['container'] ?? 'mixed';

		if ( 'event' === $container ) {
			return 'tribe_events';
		}

		if ( 'page' === $container ) {
			return 'page';
		}

		static $types = [ 'tribe_events', 'page', 'post' ];

		return $types[ $seq % 3 ];
	}

	/**
	 * Normalizes the container filter to a known value.
	 *
	 * @throws \Exception On unknown container names.
	 */
	private function normalize_container( $container ): string {
		$container = is_string( $container ) ? strtolower( trim( $container ) ) : 'mixed';

		if ( ! in_array( $container, [ 'mixed', 'event', 'page' ], true ) ) {
			throw new \Exception(
				sprintf(
					'Invalid container "%s". Use one of: mixed, event, page.',
					$container
				)
			);
		}

		return $container;
	}

	/**
	 * Normalizes the editor choice to a known value; an empty choice resolves to the editor
	 * events open in on this site (Plugin_Availability::default_editor()).
	 *
	 * @throws \Exception On unknown editor names.
	 */
	private function normalize_editor( $editor ): string {
		$editor = is_string( $editor ) ? strtolower( trim( $editor ) ) : '';

		if ( '' === $editor ) {
			return Plugin_Availability::default_editor();
		}

		if ( ! in_array( $editor, [ 'classic', 'block' ], true ) ) {
			throw new \Exception(
				sprintf(
					'Invalid editor "%s". Use one of: classic, block.',
					$editor
				)
			);
		}

		return $editor;
	}

	/**
	 * Builds container post_content for the requested editor. Classic is the legacy plain
	 * text; block wraps the same words in real Gutenberg markup so the container opens in
	 * the block editor. Ticket creation is unaffected (always the production ticket_add()
	 * path) — this is presentation only.
	 */
	private function container_content( string $plain, string $title, bool $is_event = false, int $venue_id = 0, int $organizer_id = 0 ): string {
		if ( ( $this->options['editor'] ?? 'classic' ) !== 'block' ) {
			return $plain;
		}

		if ( $is_event ) {
			return $this->event_block_content( $plain, $venue_id, $organizer_id );
		}

		return sprintf(
			"<!-- wp:heading --><h2>%s</h2><!-- /wp:heading -->\n<!-- wp:paragraph --><p>%s</p><!-- /wp:paragraph -->",
			esc_html( $title ),
			esc_html( $plain )
		);
	}

	/**
	 * Matches the block template a real event gets when created via the tribe_events block
	 * editor — the same order TEC/Events Pro/Event Tickets build it via the
	 * `tribe_events_editor_default_template` filter chain (event-price/organizer/venue/
	 * website/links from TEC core, related-events from Events Pro, tickets/rsvp from Event
	 * Tickets). All of these are dynamic blocks that render live from post meta, so this is
	 * just the markup shape — it doesn't create tickets itself.
	 *
	 * The organizer/venue blocks are the one exception to "renders live from post meta": their
	 * block-editor preview (Redux store, populated by REST fetch) reads only the `organizer`/
	 * `venue` ID from the block's own JSON attributes, never falling back to
	 * `_EventOrganizerID`/`_EventVenueID` post meta — so a self-closing block with no attributes
	 * shows an empty "no organizer/venue set" placeholder in the editor even though the meta
	 * link (and therefore the front end, which the render template reads meta for at display
	 * time) is correct. Embedding the linked ID here is what makes the editor preview match.
	 */
	private function event_block_content( string $plain, int $venue_id = 0, int $organizer_id = 0 ): string {
		$organizer_block = $organizer_id
			? sprintf( '<!-- wp:tribe/event-organizer {"organizer":%d} /-->', $organizer_id )
			: '<!-- wp:tribe/event-organizer /-->';

		$venue_block = $venue_id
			? sprintf( '<!-- wp:tribe/event-venue {"venue":%d} /-->', $venue_id )
			: '<!-- wp:tribe/event-venue /-->';

		$blocks = [
			'<!-- wp:tribe/event-datetime /-->',
			sprintf( "<!-- wp:paragraph {\"placeholder\":\"Add Description...\"} -->\n<p>%s</p>\n<!-- /wp:paragraph -->", esc_html( wp_strip_all_tags( $plain ) ) ),
			'<!-- wp:tribe/event-price /-->',
			$organizer_block,
			$venue_block,
			'<!-- wp:tribe/event-website /-->',
			'<!-- wp:tribe/event-links /-->',
			'<!-- wp:tribe/related-events /-->',
			"<!-- wp:tribe/tickets -->\n<div class=\"wp-block-tribe-tickets\"></div>\n<!-- /wp:tribe/tickets -->",
			'<!-- wp:tribe/rsvp /-->',
		];

		return implode( "\n\n", $blocks );
	}

	/**
	 * Normalizes the date_start/date_end options into DateTimeImmutable bounds events are
	 * randomly placed within. Defaults to "now" through two weeks out when unset.
	 *
	 * @throws \Exception On an unparsable date or a range where start is after end.
	 */
	private function normalize_date_range(): void {
		$tz    = wp_timezone();
		$start = $this->options['date_start'] ?? '';
		$end   = $this->options['date_end'] ?? '';

		$this->options['date_start'] = $start
			? new \DateTimeImmutable( $start, $tz )
			: new \DateTimeImmutable( 'now', $tz );

		$this->options['date_end'] = $end
			? new \DateTimeImmutable( $end, $tz )
			: $this->options['date_start']->modify( '+2 weeks' );

		if ( $this->options['date_start'] > $this->options['date_end'] ) {
			throw new \Exception( 'date_start must be before date_end.' );
		}
	}

	/**
	 * Picks a random minute within the configured date_start/date_end range.
	 *
	 * Whole minutes only: the event editor's time fields have no seconds, so a start time with
	 * seconds changes (and Events Calendar Pro rebuilds a recurring event's occurrences) the first
	 * time the event is saved in the editor.
	 */
	private function random_event_start(): \DateTimeImmutable {
		/** @var \DateTimeImmutable $start */
		$start = $this->options['date_start'];
		/** @var \DateTimeImmutable $end */
		$end = $this->options['date_end'];

		$first_minute = (int) ceil( $start->getTimestamp() / 60 );
		$last_minute  = max( $first_minute, (int) floor( $end->getTimestamp() / 60 ) );

		return $start->setTimestamp( 60 * wp_rand( $first_minute, $last_minute ) );
	}

	/**
	 * Normalizes the event_types option to a non-empty list of known types.
	 *
	 * @param string|string[] $types
	 *
	 * @throws \Exception On unknown type names.
	 *
	 * @return string[]
	 */
	private function normalize_event_types( $types ): array {
		if ( is_string( $types ) ) {
			$types = explode( ',', $types );
		}

		$types = array_values( array_filter( array_map( 'trim', (array) $types ) ) );

		if ( ! $types ) {
			$types = [ 'single' ];
		}

		foreach ( $types as $type ) {
			if ( ! in_array( $type, Plugin_Availability::ALLOWED_EVENT_TYPES, true ) ) {
				throw new \Exception(
					sprintf(
						'Invalid event type "%s". Use one or more of: %s.',
						$type,
						implode( ', ', Plugin_Availability::ALLOWED_EVENT_TYPES )
					)
				);
			}
		}

		return $types;
	}

	/**
	 * Validates requested event/ticket types against active plugins. Runs before any
	 * creation so misconfiguration never leaves partial data behind.
	 *
	 * @throws \Exception With a message naming the missing plugin.
	 */
	private function validate_options(): void {
		foreach ( $this->options['event_types'] as $type ) {
			if ( 'recurring' === $type && ! Plugin_Availability::has_events_pro_or_ecp() ) {
				throw new \Exception( 'Recurring events require Events Pro or ECP plugin to be active.' );
			}

			if ( 'virtual' === $type && ! Plugin_Availability::has_ecp() ) {
				throw new \Exception( 'Virtual events require ECP (Events Calendar Pro) plugin to be active.' );
			}
		}

		$ticket_type = $this->options['ticket_type'];

		if ( ! in_array( $ticket_type, Plugin_Availability::ALLOWED_TICKET_TYPES, true ) ) {
			throw new \Exception(
				sprintf(
					'Invalid ticket type "%s". Use one of: %s.',
					$ticket_type,
					implode( ', ', Plugin_Availability::ALLOWED_TICKET_TYPES )
				)
			);
		}

		if ( in_array( $ticket_type, [ 'rsvp', 'paid' ], true ) && ! Plugin_Availability::has_event_tickets() ) {
			throw new \Exception(
				'rsvp' === $ticket_type
					? 'RSVP tickets require Event Tickets plugin to be active.'
					: 'Paid tickets require Event Tickets plugin to be active.'
			);
		}
	}

	/**
	 * Deterministically maps a global sequence offset to one of the requested event types,
	 * cycling through the list — so chunked runs keep a stable, reproducible distribution
	 * regardless of chunk size.
	 *
	 * @param string[] $types
	 */
	public function event_type_for_sequence( int $seq, array $types ): string {
		if ( ! $types ) {
			return 'single';
		}

		return $types[ $seq % count( $types ) ];
	}

	/**
	 * Dispatches to the matching create_*_event() method. Re-checks plugin availability
	 * per unit so a deactivation mid-run fails that unit (caught by the caller) rather
	 * than silently producing the wrong shape.
	 *
	 * @throws \Exception When the type's plugin is no longer active.
	 */
	private function create_event_by_type( int $seq, string $event_type ): int {
		$venue_id     = $this->pick_venue();
		$organizer_id = $this->pick_organizer();

		switch ( $event_type ) {
			case 'recurring':
				if ( ! Plugin_Availability::has_events_pro_or_ecp() ) {
					throw new \Exception( 'Recurring events require Events Pro or ECP plugin to be active.' );
				}

				return $this->create_recurring_event( $seq, $venue_id, $organizer_id );
			case 'virtual':
				if ( ! Plugin_Availability::has_ecp() ) {
					throw new \Exception( 'Virtual events require ECP (Events Calendar Pro) plugin to be active.' );
				}

				return $this->create_virtual_event( $seq, $venue_id, $organizer_id );
			default:
				return $this->create_single_event( $seq, $venue_id, $organizer_id );
		}
	}

	/**
	 * Attaches tickets to a freshly created container post according to the ticket_type
	 * option: 'rsvp' (V1 or V2, matching the site), 'paid' (existing provider path), 'none' (skip).
	 *
	 * @return array{ticket_ids:int[],attendee_ids:int[]}
	 */
	private function attach_tickets( int $post_id, int $seq ): array {
		$ticket_type = $this->options['ticket_type'] ?? 'rsvp';

		if ( 'none' === $ticket_type ) {
			return [ 'ticket_ids' => [], 'attendee_ids' => [] ];
		}

		$min_rsvps  = max( 1, (int) ( $this->options['min_rsvps_per_unit'] ?? 1 ) );
		$max_rsvps  = max( $min_rsvps, (int) ( $this->options['max_rsvps_per_unit'] ?? 1 ) );
		$ticket_count = wp_rand( $min_rsvps, $max_rsvps );

		$ticket_ids   = [];
		$attendee_ids = [];

		for ( $r = 0; $r < $ticket_count; $r++ ) {
			if ( 'paid' === $ticket_type ) {
				$created = $this->add_paid_tickets( $post_id, 1 );

				if ( ! $created ) {
					// Fresh events default to the RSVP provider, which can't sell paid
					// tickets — warn once per unit instead of failing the run.
					error_log( sprintf( '[tec-data-generator] Skipping paid ticket for post %d: event provider does not support paid tickets.', $post_id ) );
					continue;
				}

				foreach ( $created as $paid_ticket_id ) {
					$ticket_ids[] = $paid_ticket_id;
					$attendee_ids = array_merge(
						$attendee_ids,
						$this->add_attendees( $paid_ticket_id, $this->random_attendee_count() )
					);
				}

				continue;
			}

			$ticket_id = $this->create_rsvp_ticket( $post_id, $seq, $r );

			if ( ! $ticket_id ) {
				continue;
			}
			$ticket_ids[] = $ticket_id;

			$attendee_ids = array_merge(
				$attendee_ids,
				$this->create_attendees_for_ticket( $ticket_id, $post_id )
			);
		}

		return [ 'ticket_ids' => $ticket_ids, 'attendee_ids' => $attendee_ids ];
	}

	/**
	 * Random attendee count within the configured min/max range (shared by the paid-ticket
	 * path; the RSVP path additionally caps at ticket capacity — see create_attendees_for_ticket()).
	 */
	private function random_attendee_count(): int {
		$min = max( 1, (int) ( $this->options['min_attendees'] ?? 1 ) );
		$max = max( $min, (int) ( $this->options['max_attendees'] ?? 20 ) );

		return wp_rand( $min, $max );
	}

	/**
	 * Creates a plain single (non-recurring, non-virtual) `tribe_events` post via
	 * The Events Calendar's own repository ORM, so it has valid start/end dates and
	 * behaves like a real event on the front end.
	 *
	 * The extra arguments and the steps after `create()` fill in what the event editor saves
	 * and the repository doesn't: an empty event website, the map settings of the chosen
	 * editor, the ticket settings and, on sites set to a UTC offset, the site's time zone.
	 */
	private function create_single_event( int $seq, int $venue_id = 0, int $organizer_id = 0, array $extra_args = [], ?\DateTimeImmutable $start = null ): int {
		if ( ! function_exists( 'tribe_events' ) ) {
			return 0;
		}

		$start = $start ?: $this->random_event_start();
		$end   = $start->modify( '+2 hours' );

		$organizer_name = $organizer_id ? get_the_title( $organizer_id ) : '';
		$venue_name     = $venue_id ? get_the_title( $venue_id ) : '';
		$venue_city     = $venue_id ? (string) get_post_meta( $venue_id, '_VenueCity', true ) : '';

		$title   = Data::random_event_title() . " (#{$seq})";
		$plain   = Data::random_event_description( $organizer_name, $venue_name, $venue_city );
		$args = [
			'title'      => $title,
			'status'     => 'publish',
			'start_date' => $start->format( 'Y-m-d H:i:s' ),
			'end_date'   => $end->format( 'Y-m-d H:i:s' ),
			'content'    => $this->container_content( $plain, $title, true, $venue_id, $organizer_id ),
			// Both editors save the (empty) Event Website field.
			'url'        => '',
		];

		if ( 'block' === $this->current_editor() ) {
			// The block editor never turns these on: the Venue block's own attributes control the map.
			$args['show_map']      = false;
			$args['show_map_link'] = false;
		}

		if ( $venue_id ) {
			$args['venue'] = $venue_id;
		}

		if ( $organizer_id ) {
			$args['organizer'] = $organizer_id;
		}

		$args = array_merge( $args, $extra_args );

		$event = $this->as_editor(
			static function () use ( $args ) {
				return tribe_events()->set_args( $args )->create();
			}
		);

		$post_id = $event instanceof \WP_Post ? $event->ID : 0;

		if ( $post_id ) {
			$this->match_site_utc_offset( $post_id );
			$this->save_ticket_settings( $post_id );
			$this->tag_generated( $post_id, 'event' );
			update_post_meta( $post_id, Data::EVENT_TYPE_META_KEY, 'single' );
			update_post_meta( $post_id, Data::EDITOR_META_KEY, $this->options['editor'] ?? 'classic' );
		}

		return $post_id;
	}

	/**
	 * The editor this run generates for (`classic` or `block`).
	 */
	private function current_editor(): string {
		return 'block' === ( $this->options['editor'] ?? 'classic' ) ? 'block' : 'classic';
	}

	/**
	 * Runs $callback as if the run's editor were the one the site loads for events.
	 *
	 * Event Tickets saves some event settings differently per editor (on `save_post` and in
	 * `save_form_settings()`), based on `Tribe__Editor::should_load_blocks()`. Without this, a
	 * block run on a site set to the classic editor (or the other way round) would get the other
	 * editor's settings. The priority beats The Events Calendar's own filter (100).
	 *
	 * @return mixed What $callback returns.
	 */
	private function as_editor( callable $callback, string $editor = '' ) {
		$editor = $editor ?: $this->current_editor();
		$force  = 'block' === $editor ? '__return_true' : '__return_false';

		add_filter( 'tribe_editor_should_load_blocks', $force, PHP_INT_MAX );

		try {
			return $callback();
		} finally {
			remove_filter( 'tribe_editor_should_load_blocks', $force, PHP_INT_MAX );
		}
	}

	/**
	 * On a site whose time zone is a UTC offset (Settings > General > "UTC+2"), both event editors
	 * store that offset as the event's time zone. TEC's repository stores a guessed region instead
	 * ("UTC+2" becomes "Europe/Helsinki", "UTC+0" becomes "UTC"). The UTC dates are the same either
	 * way, since the editor's save converts through the same guess, so only the time zone name and
	 * abbreviation are put back, then the event's custom tables row is refreshed.
	 */
	private function match_site_utc_offset( int $post_id ): void {
		if ( ! class_exists( 'Tribe__Events__Timezones' ) ) {
			return;
		}

		$site_timezone = \Tribe__Events__Timezones::wp_timezone_string();

		if ( ! \Tribe__Events__Timezones::is_utc_offset( $site_timezone ) ) {
			return;
		}

		if ( get_post_meta( $post_id, '_EventTimezone', true ) === $site_timezone ) {
			return;
		}

		update_post_meta( $post_id, '_EventTimezone', $site_timezone );
		update_post_meta( $post_id, '_EventTimezoneAbbr', $site_timezone );

		if ( class_exists( '\TEC\Events\Custom_Tables\V1\Updates\Events' ) ) {
			tribe( \TEC\Events\Custom_Tables\V1\Updates\Events::class )->update( $post_id );
		}
	}

	/**
	 * Saves the event's ticket settings the way the event editor does when it's saved: the default
	 * ticket provider (the one the editor preselects) and, in the classic editor with Event Tickets
	 * Plus, the "Show attendees list" setting, unticked. In the block editor, Event Tickets sets the
	 * latter on `save_post` instead, from the content's blocks.
	 */
	private function save_ticket_settings( int $post_id, string $editor = '' ): void {
		if ( ! function_exists( 'tribe' ) || ! class_exists( 'Tribe__Tickets__Tickets' ) ) {
			return;
		}

		$provider = \Tribe__Tickets__Tickets::get_default_module();

		if ( ! $provider ) {
			return;
		}

		$editor   = $editor ?: $this->current_editor();
		$settings = [ 'default_provider' => $provider ];

		if ( 'block' !== $editor ) {
			$settings['show_attendees'] = '';
		}

		$this->as_editor(
			static function () use ( $post_id, $settings ) {
				return tribe( 'tickets.handler' )->save_form_settings( $post_id, $settings );
			},
			$editor
		);
	}

	/**
	 * Creates a recurring event with a randomized daily/weekly/monthly pattern that ends after
	 * 2-30 occurrences (never infinite, so generated data stays manageable).
	 *
	 * The rule is built with Events Calendar Pro's own `Recurrence` builder and passed to
	 * `tribe_events()->create()` as `recurrence`, the way Events Calendar Pro's own code creates
	 * recurring events. Events Calendar Pro then saves the rule in the editor's format, creates
	 * the occurrences and the event's automatic Series, as it does when the event editor saves.
	 * (Writing `_EventRecurrence` after the event exists, as this used to, left an invalid rule
	 * with no occurrences and no Series.)
	 */
	private function create_recurring_event( int $seq, int $venue_id = 0, int $organizer_id = 0 ): int {
		$recurrence_class = '\TEC\Events_Pro\Custom_Tables\V1\Events\Recurrence';

		if ( ! class_exists( $recurrence_class ) ) {
			return 0;
		}

		$patterns = [ 'daily', 'weekly', 'monthly' ];
		$pattern  = $patterns[ array_rand( $patterns ) ];

		$occurrences = [
			'daily'   => wp_rand( 10, 30 ),
			'weekly'  => wp_rand( 4, 12 ),
			'monthly' => wp_rand( 2, 6 ),
		][ $pattern ];

		$start      = $this->random_event_start();
		$recurrence = new $recurrence_class();

		if ( 'monthly' === $pattern ) {
			// The rule the event editor preselects for a monthly event: "on the Nth <weekday>" of the
			// start date (e.g. "on the third Wednesday"). The editor has no "same day of the month"
			// choice, so the builder's default (`month: []`) would be reread as a weekday rule and
			// move the dates the first time the event is saved in the editor.
			$positions = [ 'First', 'Second', 'Third', 'Fourth', 'Fifth' ];
			$recurrence->with_monthly_recurrence(
				1,
				false,
				$positions[ intdiv( (int) $start->format( 'j' ) - 1, 7 ) ],
				(int) $start->format( 'N' )
			);
		} else {
			// Daily, or weekly on the start date's weekday: what the editor preselects.
			$recurrence->{"with_{$pattern}_recurrence"}();
		}

		$recurrence->with_end_after( $occurrences );

		$post_id = $this->create_single_event(
			$seq,
			$venue_id,
			$organizer_id,
			[ 'recurrence' => $recurrence->to_repository_recurrence_callback() ],
			$start
		);

		if ( ! $post_id ) {
			return 0;
		}

		// Events Calendar Pro creates the automatic Series inside create(), before the event's ticket
		// settings are saved, so the Series gets none, and Event Tickets then gives the event the
		// Series' (empty) ticket provider. In the editor the event's settings come first and the
		// Series takes them over. Saving them on the Series too ends in the same state: Event Tickets
		// copies the Series' provider back to its events.
		if ( function_exists( 'tec_series' ) ) {
			foreach ( tec_series()->where( 'event_post_id', $post_id )->get_ids() as $series_id ) {
				$this->save_ticket_settings( (int) $series_id, 'classic' );
				// Tagged so cleanup removes it: Events Calendar Pro only trashes an automatic Series
				// when its last event is deleted. No featured image, like the one ECP makes in the editor.
				$this->tag_generated( (int) $series_id, 'series', false );
			}
		}

		update_post_meta( $post_id, Data::EVENT_TYPE_META_KEY, 'recurring' );

		return $post_id;
	}

	/**
	 * Creates a virtual event: a normal event through create_single_event(), then the virtual
	 * settings saved through Events Calendar Pro's virtual event metabox (`Metabox::update_fields()`,
	 * the same call its CSV importer makes), with the values the event editor's "Configure Virtual
	 * Event" form posts by default and a meeting link on a random platform.
	 *
	 * The keys this used to write (`_tec_virtual*`) aren't read by Events Calendar Pro, so the
	 * events weren't virtual anywhere on the site.
	 */
	private function create_virtual_event( int $seq, int $venue_id = 0, int $organizer_id = 0 ): int {
		$metabox_class = '\Tribe\Events\Virtual\Metabox';

		if ( ! class_exists( $metabox_class ) ) {
			return 0;
		}

		$post_id = $this->create_single_event( $seq, $venue_id, $organizer_id );

		if ( ! $post_id ) {
			return 0;
		}

		$platforms  = array_keys( self::VIRTUAL_PLATFORMS );
		$platform   = $platforms[ array_rand( $platforms ) ];
		$meeting_id = strtolower( wp_generate_password( 12, false, false ) );

		tribe( $metabox_class )->update_fields( $post_id, [
			'virtual'             => 'yes',
			'event-type'          => 'virtual',
			'video-source'        => 'video',
			'virtual-url'         => sprintf( self::VIRTUAL_PLATFORMS[ $platform ]['url'], $meeting_id ),
			'embed-video'         => 'yes',
			'linked-button'       => 'yes',
			'virtual-button-text' => __( 'Watch', 'tribe-events-calendar-pro' ),
			'show-embed-at'       => 'immediately',
			'show-embed-to'       => [ 'all' ],
			'rsvp-email-link'     => 'yes',
			'ticket-email-link'   => 'yes',
			'show-on-event'       => 'yes',
			'show-on-views'       => 'yes',
		] );

		update_post_meta( $post_id, Data::EVENT_TYPE_META_KEY, 'virtual' );

		return $post_id;
	}

	/**
	 * Creates a plain `page` or `post` container post.
	 */
	private function create_page_or_post( string $post_type, int $seq ): int {
		$title   = sprintf( 'Loadgen %s %d', ucfirst( $post_type ), $seq );
		$plain   = 'Generated by TEC Data Generator for migration stress testing.';
		$post_id = wp_insert_post( [
			'post_type'    => $post_type,
			'post_title'   => $title,
			'post_status'  => 'publish',
			'post_content' => $this->container_content( $plain, $title ),
		], true );

		if ( is_wp_error( $post_id ) ) {
			return 0;
		}

		$this->tag_generated( $post_id, $post_type );
		update_post_meta( $post_id, Data::EDITOR_META_KEY, $this->options['editor'] ?? 'classic' );

		return (int) $post_id;
	}

	/**
	 * Creates a `tribe_venue` post through The Events Calendar's venue API.
	 */
	private function create_venue( int $seq ): int {
		if ( ! class_exists( 'Tribe__Events__API' ) ) {
			return 0;
		}

		$venue = Data::random_venue();

		// The same call the venue editor's save ends in (`Tribe__Events__Main::save_venue_data()`
		// → `Tribe__Events__API::createVenue()` → `Tribe__Events__Venue::create()`), with the
		// same fields the form posts. Unlike the `tribe_venues()` repository, it turns the map
		// and map link on by default, derives `_VenueStateProvince`, writes the empty Province
		// and every other field the form sends, and fires `tribe_events_venue_created` (which
		// Events Calendar Pro's Geo_Loc uses to store the geo address).
		$post_id = \Tribe__Events__API::createVenue( [
			'Venue'       => $venue['name'],
			'Address'     => $venue['address'],
			'City'        => $venue['city'],
			'Country'     => $venue['country'],
			'State'       => $venue['state'],
			'Province'    => '',
			'Zip'         => $venue['zip'],
			'Phone'       => $venue['phone'],
			'URL'         => $venue['website'],
			'ShowMap'     => 'true',
			'ShowMapLink' => 'true',
		] );

		$post_id = is_numeric( $post_id ) ? (int) $post_id : 0;

		if ( $post_id ) {
			// The venue editor saves the description as the post content only. Passed to
			// createVenue() as `Description`, it would also be saved as `_VenueDescription` meta.
			wp_update_post( [
				'ID'           => $post_id,
				'post_content' => $venue['description'],
			] );

			$this->tag_generated( $post_id, 'venue' );
		}

		return $post_id;
	}

	/**
	 * Creates a `tribe_organizer` post via The Events Calendar's own repository ORM.
	 */
	private function create_organizer( int $seq ): int {
		if ( ! function_exists( 'tribe_organizers' ) ) {
			return 0;
		}

		$organizer = Data::random_organizer();

		$post = tribe_organizers()->set_args( [
			'organizer'    => $organizer['name'],
			'phone'        => $organizer['phone'],
			'website'      => $organizer['website'],
			'email'        => $organizer['email'],
			'post_content' => $organizer['bio'],
			'post_status'  => 'publish',
		] )->create();

		$post_id = $post instanceof \WP_Post ? $post->ID : 0;

		if ( $post_id ) {
			$this->tag_generated( $post_id, 'organizer' );
		}

		return $post_id;
	}

	/**
	 * Lazily creates a small pool of Venues (once per run — reusing any this run already created
	 * on an earlier chunk, since the caller may construct a fresh Generator instance per chunk) and
	 * returns a random one from it, or 0 if `with_venues` wasn't requested for this run.
	 */
	private function pick_venue(): int {
		if ( empty( $this->options['with_venues'] ) ) {
			return 0;
		}

		if ( empty( $this->venue_pool ) ) {
			$this->venue_pool = $this->find_run_posts( 'tribe_venue' );
		}

		if ( empty( $this->venue_pool ) ) {
			for ( $i = 0; $i < 5; $i++ ) {
				$id = $this->create_venue( $i );

				if ( $id ) {
					$this->venue_pool[] = $id;
				}
			}
		}

		return $this->venue_pool ? $this->venue_pool[ array_rand( $this->venue_pool ) ] : 0;
	}

	/**
	 * Lazily creates a small pool of Organizers (once per run — reusing any this run already
	 * created on an earlier chunk) and returns a random one from it, or 0 if `with_organizers`
	 * wasn't requested for this run.
	 */
	private function pick_organizer(): int {
		if ( empty( $this->options['with_organizers'] ) ) {
			return 0;
		}

		if ( empty( $this->organizer_pool ) ) {
			$this->organizer_pool = $this->find_run_posts( 'tribe_organizer' );
		}

		if ( empty( $this->organizer_pool ) ) {
			for ( $i = 0; $i < 5; $i++ ) {
				$id = $this->create_organizer( $i );

				if ( $id ) {
					$this->organizer_pool[] = $id;
				}
			}
		}

		return $this->organizer_pool ? $this->organizer_pool[ array_rand( $this->organizer_pool ) ] : 0;
	}

	/**
	 * Finds posts of the given type already tagged with this Generator instance's run ID —
	 * used to let a pool (venues/organizers) persist across multiple Generator instances that
	 * share the same run, e.g. one per chunked AJAX/background-job request.
	 *
	 * @return int[]
	 */
	private function find_run_posts( string $post_type ): array {
		return get_posts( [
			'post_type'        => $post_type,
			'post_status'      => 'any',
			'posts_per_page'   => -1,
			'fields'           => 'ids',
			'meta_query'       => [
				[
					'key'   => Data::RUN_ID_META_KEY,
					'value' => $this->run_id,
				],
			],
			'no_found_rows'    => true,
			'suppress_filters' => true,
		] );
	}

	/**
	 * Creates an RSVP ticket via the real production `ticket_add()` path (see add_rsvp_ticket()),
	 * so generated tickets are indistinguishable from real user-created ones.
	 *
	 * @param int $index RSVP index within this unit (0 for the first/only ticket on the post),
	 *                    so multiple tickets on one event get distinguishable titles.
	 */
	private function create_rsvp_ticket( int $post_id, int $seq, int $index = 0 ): int {
		$ticket_id = $this->add_rsvp_ticket( $post_id, [
			'name'           => 0 === $index ? "Loadgen RSVP {$seq}" : "Loadgen RSVP {$seq}-{$index}",
			'description'    => 'Generated RSVP ticket for migration load testing.',
			'capacity'       => wp_rand( 20, 200 ),
			'show_not_going' => $this->random_show_not_going(),
		] );

		if ( ! $ticket_id ) {
			return 0;
		}

		$this->tag_generated( $ticket_id, 'ticket' );

		return $ticket_id;
	}

	/**
	 * Creates an RSVP ticket in whichever shape the site's RSVP feature currently reads: a legacy
	 * V1 `tribe_rsvp_tickets` post, or a V2 Tickets Commerce `tec_tc_ticket` of type `tc-rsvp`.
	 * Writing V1 on a V2 site produced data Event Tickets never displays.
	 *
	 * Both shapes get the sale window an organizer sets in the editor (see rsvp_sale_window())
	 * and, on some tickets, "Can't go" responses turned on.
	 *
	 * @param int                 $post_id The event, page or post.
	 * @param array<string,mixed> $ticket  {
	 *     @type string   $name           Ticket name (V1 only: the V2 RSVP editor has no name field).
	 *     @type string   $description    Ticket description (V1 only, likewise).
	 *     @type int|null $capacity       Capacity, null for unlimited.
	 *     @type int|null $stock          V1 only: stock, when it should differ from the capacity.
	 *     @type bool     $show_not_going Whether attendees can answer "Can't go".
	 * }
	 */
	private function add_rsvp_ticket( int $post_id, array $ticket ): int {
		$is_v2    = Plugin_Availability::has_rsvp_v2();
		$provider = $is_v2 ? Tickets_Commerce::class : Tribe__Tickets__RSVP::class;
		$capacity = $ticket['capacity'] ?? null;

		[ $start, $end ] = $this->rsvp_sale_window( $post_id );

		// The event's provider decides which tickets metabox/block the editor shows.
		update_post_meta( $post_id, tribe( 'tickets.handler' )->key_provider_field, $provider );

		if ( ! $is_v2 ) {
			$stock_data = [
				'mode'      => null === $capacity ? '' : \Tribe__Tickets__Global_Stock::OWN_STOCK_MODE,
				'capacity'  => null === $capacity ? '' : $capacity,
				'stock'     => null === $capacity ? '' : ( $ticket['stock'] ?? $capacity ),
				'not_going' => empty( $ticket['show_not_going'] ) ? 'no' : 'yes',
			];

			$ticket_id = (int) tribe( 'tickets.rsvp' )->ticket_add( $post_id, [
				'ticket_name'             => $ticket['name'] ?? 'RSVP',
				'ticket_description'      => $ticket['description'] ?? '',
				'ticket_show_description' => 1,
				'ticket_price'            => 0,
				'ticket_start_date'       => $start->format( 'Y-m-d' ),
				'ticket_start_time'       => $start->format( 'H:i:s' ),
				'ticket_end_date'         => $end->format( 'Y-m-d' ),
				'ticket_end_time'         => $end->format( 'H:i:s' ),
				'tribe-ticket'            => $stock_data,
			] );

			// V1 "Can't go" is set by the RSVP block, which saves `_tribe_ticket_show_not_going`
			// as registered post meta through the REST API. That's the key the RSVP form and the
			// rsvp-to-tc migration read; ticket_add() only writes `_tribe_rsvp_show_not_going`.
			if ( $ticket_id && ! empty( $ticket['show_not_going'] ) ) {
				update_post_meta( $ticket_id, tribe( 'tickets.rsvp' )->show_not_going, 1 );
			}

			return $ticket_id;
		}

		// The fields the classic editor's RSVP metabox posts. Event Tickets turns them into
		// ticket_add() data with its own `Classic_Editor_Post_Data`, and Event Tickets Plus adds
		// its fields (the waitlist settings) through the filter, exactly as on a post save.
		$post_data = [
			'tec_tickets_rsvp_enable'          => 1,
			'tec_tickets_rsvp_ticket_type'     => RSVP_V2::TC_RSVP_TYPE,
			'tec_tickets_rsvp_ticket_provider' => Tickets_Commerce::class,
			'rsvp_id'                          => '',
			'rsvp_limit'                       => null === $capacity ? '' : (string) $capacity,
			'rsvp_start_date'                  => $start->format( 'Y-m-d' ),
			'rsvp_start_time'                  => $start->format( 'H:i:s' ),
			'rsvp_end_date'                    => $end->format( 'Y-m-d' ),
			'rsvp_end_time'                    => $end->format( 'H:i:s' ),
		];

		if ( ! empty( $ticket['show_not_going'] ) ) {
			$post_data['show_not_going'] = 1;
		}

		$dto_class = '\TEC\Tickets\RSVP\V2\Data_Transfer_Objects\Classic_Editor_Post_Data';
		$data      = $dto_class::from_post_data( $post_data )->to_ticket_add_data();
		$data      = apply_filters( 'tec_tickets_rsvp_v2_classic_save_data', $data, $post_id, $post_data );

		unset( $data['ticket_provider'] );

		return (int) Tickets_Commerce::get_instance()->ticket_add( $post_id, $data );
	}

	/**
	 * The RSVP sale window, as an organizer leaves it in the editor: open from today, and closing
	 * when the event starts. (The V2 RSVP form proposes "closes tomorrow"; a generated RSVP that
	 * closed a day after the run would be useless for testing.) Pages and posts have no start
	 * date, so their RSVPs stay open for six months. An event that has already started gets a
	 * window that closed when it started, so its RSVP shows as closed, like on a real site.
	 *
	 * @return \DateTimeImmutable[] Start and end, in the site's time zone.
	 */
	private function rsvp_sale_window( int $post_id ): array {
		$today       = new \DateTimeImmutable( 'today', wp_timezone() );
		$event_start = 'tribe_events' === get_post_type( $post_id ) ? (string) get_post_meta( $post_id, '_EventStartDate', true ) : '';

		if ( '' === $event_start ) {
			return [ $today, $today->modify( '+6 months' ) ];
		}

		$end = new \DateTimeImmutable( $event_start, wp_timezone() );

		return [ $end > $today ? $today : $end->modify( '-1 month' ), $end ];
	}

	/**
	 * "Can't go" responses are off by default in the RSVP editor; turned on for half the
	 * generated RSVPs, so both kinds exist.
	 */
	private function random_show_not_going(): bool {
		return 1 === wp_rand( 0, 1 );
	}

	/**
	 * Creates one V2 RSVP attendee the way a visitor does: the RSVP form's own request
	 * (`POST /tribe/tickets/v1/rsvp/v2/order`, step `success`), sent as a guest unless the site
	 * requires a login to RSVP. That gives what a real RSVP has and an admin-made attendee
	 * doesn't: the `free` gateway, the order hash, currency and subtotal, the RSVP answer in the
	 * order items, and the "hide me from the attendee list" choice the form leaves ticked.
	 *
	 * When the RSVP isn't open (its sale window is over or hasn't started) or visitors can't see its
	 * event (a draft, scheduled, private or password-protected one), they can't RSVP, so the attendee is
	 * added the way the admin's Add Attendee does instead (create_provider_attendee()). When it's sold out, no attendee is made: more attendees
	 * than the RSVP's capacity are asked for, fewer come back.
	 *
	 * @param string $status 'yes' or 'no'.
	 *
	 * @return int Attendee post ID, 0 on failure.
	 */
	private function create_rsvp_v2_attendee( int $ticket_id, int $sub_seq, string $status ): int {
		$post_id = $this->event_for_ticket( $ticket_id, false );
		$ticket  = $post_id ? Tickets_Commerce::get_instance()->get_ticket( $post_id, $ticket_id ) : null;

		if ( ! $ticket || ! $ticket->date_in_range() || ! $this->visitors_can_see( $post_id ) ) {
			return $this->create_provider_attendee( $ticket_id, $sub_seq, $status );
		}

		// A sold-out RSVP shows visitors no form, so nobody can RSVP to it. Sending the request anyway
		// makes Event Tickets create the order, find no stock and trash it, with no attendee: an order
		// the generator never gets back to tag, so cleanup can't find it.
		if ( ! $ticket->is_in_stock() ) {
			return 0;
		}

		[ $full_name, $email ] = Data::random_person( $ticket_id, $sub_seq );

		$result  = null;
		$capture = static function ( $args ) use ( &$result ) {
			$result = $args['process_result'] ?? null;

			return $args;
		};

		$user_id    = get_current_user_id();
		$must_login = tribe( \TEC\Tickets\Commerce\Order::class )->must_login( RSVP_V2::TC_RSVP_TYPE );

		add_filter( 'tec_tickets_rsvp_v2_render_step_template_args', $capture );

		if ( ! $must_login ) {
			wp_set_current_user( 0 );
		}

		$headers = headers_sent() ? [] : headers_list();
		$error   = null;

		// The newest post before the request: an attendee found by the fallback below must be newer.
		global $wpdb;
		$last_post_id = (int) $wpdb->get_var( "SELECT MAX(ID) FROM {$wpdb->posts}" );

		try {
			$request = new \WP_REST_Request( 'POST', '/tribe/tickets/v1/rsvp/v2/order' );
			$request->set_body_params( [
				'ticket_id'     => $ticket_id,
				'step'          => 'success',
				'tribe_tickets' => [
					$ticket_id => [
						'ticket_id' => $ticket_id,
						'quantity'  => 1,
						'attendees' => [
							[
								'order_status' => 'yes' === $status ? 'going' : 'not-going',
								'optout'       => 1,
								'full_name'    => $full_name,
								'email'        => $email,
							],
						],
					],
				],
			] );

			rest_do_request( $request );
		} catch ( \Throwable $e ) {
			// Thrown part way through, the RSVP may already have saved its order: tag what was made below,
			// then let the caller see the failure. An error thrown during the order's status change leaves
			// Event Tickets' database transaction open, and everything written after it in this request
			// (the tags too) would be rolled back when the request ends. Roll it back now instead: that
			// only undoes the failed status change. Through Common's DB class when it's there, which
			// counts open transactions and would otherwise roll back to a savepoint that no longer exists.
			$error = $e;

			if ( class_exists( \TEC\Common\StellarWP\DB\DB::class ) ) {
				\TEC\Common\StellarWP\DB\DB::rollback();
			} else {
				$wpdb->query( 'ROLLBACK' );
			}
		} finally {
			wp_set_current_user( $user_id );
			remove_filter( 'tec_tickets_rsvp_v2_render_step_template_args', $capture );
			$this->restore_cookie_headers( $headers );
		}

		$attendee_id = (int) ( $result['attendees'][0] ?? 0 );
		$order_id    = (int) ( $result['id'] ?? 0 );

		if ( ! $attendee_id ) {
			// The result comes from an Event Tickets template filter. If that ever changes, the RSVP is
			// still made but nothing comes back, and untagged records can't be cleaned up. Find them
			// instead. The order is looked up on its own too: an RSVP that fails part way (a database
			// error, or an error thrown while saving the attendee) can leave an order with no attendee.
			$attendee_id = $this->find_new_post(
				\TEC\Tickets\Commerce\Attendee::POSTTYPE,
				[
					\TEC\Tickets\Commerce\Attendee::$ticket_relation_meta_key => $ticket_id,
					\TEC\Tickets\Commerce\Attendee::$email_meta_key           => $email,
				],
				$last_post_id
			);
			$order_id    = $attendee_id
				? (int) wp_get_post_parent_id( $attendee_id )
				: ( $order_id ?: $this->find_new_post( \TEC\Tickets\Commerce\Order::POSTTYPE, [ \TEC\Tickets\Commerce\Order::$purchaser_email_meta_key => $email ], $last_post_id ) );
		}

		if ( $order_id ) {
			$this->tag_generated( $order_id, 'order' );
		}

		if ( $attendee_id ) {
			$this->tag_generated( $attendee_id, 'attendee' );
		}

		if ( $error ) {
			throw $error;
		}

		return $attendee_id;
	}

	/**
	 * Whether visitors can see a post. The RSVP request renders nothing, and makes no attendee, when they
	 * can't.
	 */
	private function visitors_can_see( int $post_id ): bool {
		return 'publish' === get_post_status( $post_id ) && ! post_password_required( $post_id );
	}

	/**
	 * The newest post of a type with all the given meta values, created after `$after_post_id`.
	 *
	 * @param array<string,string|int> $meta Meta key => value.
	 *
	 * @return int Post ID, 0 when there is none.
	 */
	private function find_new_post( string $post_type, array $meta, int $after_post_id ): int {
		$meta_query = [];

		foreach ( $meta as $key => $value ) {
			$meta_query[] = [
				'key'   => $key,
				'value' => $value,
			];
		}

		$ids = get_posts( [
			'post_type'      => $post_type,
			'post_status'    => 'any',
			'posts_per_page' => 1,
			'orderby'        => 'ID',
			'order'          => 'DESC',
			'fields'         => 'ids',
			'no_found_rows'  => true,
			'meta_query'     => $meta_query,
		] );

		$id = (int) ( $ids[0] ?? 0 );

		return $id > $after_post_id ? $id : 0;
	}

	/**
	 * Drops the cookies an RSVP request set on this response, keeping the ones set before it. Event
	 * Tickets sets and clears its cart cookie on every RSVP, so an admin request that made dozens of
	 * RSVPs sent hundreds of `Set-Cookie` headers, which nginx rejects ("upstream sent too big header",
	 * a 502). Those cookies belong to the visitor who RSVPs, not to the person running the generator.
	 *
	 * @param string[] $before `headers_list()` from before the request.
	 */
	private function restore_cookie_headers( array $before ): void {
		if ( headers_sent() ) {
			return;
		}

		header_remove( 'Set-Cookie' );

		foreach ( $before as $header ) {
			if ( 0 === stripos( $header, 'Set-Cookie:' ) ) {
				header( $header, false );
			}
		}
	}

	/**
	 * Creates one attendee the way the admin's Tickets > Attendees > Add Attendee does: the ticket
	 * provider's `create_attendee()` with the same arguments the dialog sends (source "admin", the
	 * current user as "added by", the ticket email sent). For Tickets Commerce that's a manual
	 * order; for WooCommerce, an admin order at $0. V2 RSVP attendees also get the going/not-going
	 * answer the dialog asks for.
	 *
	 * It runs as if on the admin's Attendees screen (see as_admin_screen()), because some price
	 * filters only stand back in wp-admin: outside it, WooCommerce attendees made from WP-CLI got
	 * a full-price order.
	 *
	 * @param string|null $rsvp_status 'yes'/'no' for V2 RSVP tickets, null for paid tickets.
	 *
	 * @return int Attendee post ID, 0 on failure.
	 */
	private function create_provider_attendee( int $ticket_id, int $sub_seq, ?string $rsvp_status = null ): int {
		[ $full_name, $email ] = Data::random_person( $ticket_id, $sub_seq );

		$attendee_data = [
			'full_name'         => $full_name,
			'email'             => $email,
			'attendee_meta'     => [],
			'attendee_source'   => 'admin',
			'attendee_added_by' => get_current_user_id(),
			'send_ticket_email' => true,
		];

		if ( null !== $rsvp_status ) {
			$attendee_data['attendee_status'] = $rsvp_status;
		}

		$attendee = $this->as_admin_screen(
			static function () use ( $ticket_id, $attendee_data ) {
				return tribe( 'tickets.attendees' )->create_attendee( $ticket_id, $attendee_data );
			}
		);

		$attendee_id = $attendee instanceof \WP_Post ? $attendee->ID : 0;

		if ( ! $attendee_id ) {
			return 0;
		}

		if ( null !== $rsvp_status ) {
			update_post_meta( $attendee_id, RSVP_V2::RSVP_STATUS_META_KEY, $rsvp_status );
		}

		$this->tag_generated( $attendee_id, 'attendee' );

		// The order wrapping the attendee is ours too; untagged, cleanup would leave it behind.
		// Tickets Commerce orders are the attendee's parent post; WooCommerce orders are linked
		// by meta and may live in the HPOS tables, so they're tagged through WooCommerce.
		$order_id = wp_get_post_parent_id( $attendee_id );

		if ( $order_id && 'tec_tc_order' === get_post_type( $order_id ) ) {
			$this->tag_generated( $order_id, 'order' );
		}

		$wc_order_id = (int) get_post_meta( $attendee_id, self::WC_ATTENDEE_ORDER_META_KEY, true );

		if ( $wc_order_id ) {
			$this->tag_wc_order( $wc_order_id );
		}

		return $attendee_id;
	}

	/**
	 * Runs $callback as if on the admin's Attendees screen, so `is_admin()` is true for it the
	 * way it is when the Add Attendee dialog saves (WP-CLI and Action Scheduler runs aren't in
	 * wp-admin). Does nothing extra when already in wp-admin, e.g. the admin page's AJAX calls.
	 *
	 * @return mixed What $callback returns.
	 */
	private function as_admin_screen( callable $callback ) {
		if ( is_admin() ) {
			return $callback();
		}

		if ( ! class_exists( 'WP_Screen' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
		}

		// From the second call on, WP_Screen::get() calls get_current_screen(), and so may code that runs
		// because is_admin() is now true. Neither WP-Cron nor WP-CLI loads this file.
		if ( ! function_exists( 'get_current_screen' ) ) {
			require_once ABSPATH . 'wp-admin/includes/screen.php';
		}

		$previous                  = $GLOBALS['current_screen'] ?? null;
		$GLOBALS['current_screen'] = \WP_Screen::get( 'tribe_events_page_tickets-attendees' );

		try {
			return $callback();
		} finally {
			$GLOBALS['current_screen'] = $previous;
		}
	}

	/**
	 * The event (or page/post) a ticket belongs to, for any provider: V1 RSVPs store it in their
	 * own meta, every other provider is asked through Event Tickets.
	 */
	private function event_for_ticket( int $ticket_id, bool $is_v1_rsvp ): int {
		if ( $is_v1_rsvp ) {
			return (int) get_post_meta( $ticket_id, '_tribe_rsvp_for_event', true );
		}

		$event = function_exists( 'tribe_events_get_ticket_event' ) ? tribe_events_get_ticket_event( $ticket_id ) : null;

		if ( $event instanceof \WP_Post ) {
			return $event->ID;
		}

		return (int) get_post_meta( $ticket_id, Tickets_Commerce_Ticket::$event_relation_meta_key, true );
	}

	/**
	 * Tags a WooCommerce order as generated, through WooCommerce's own meta API so the tag is
	 * stored wherever the order is (posts or HPOS tables) and `Cleanup` can find it.
	 */
	private function tag_wc_order( int $order_id ): void {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;

		if ( ! $order ) {
			return;
		}

		$order->update_meta_data( Data::GENERATED_META_KEY, 1 );
		$order->update_meta_data( Data::RUN_ID_META_KEY, $this->run_id );
		$order->update_meta_data( Data::POST_KIND_META_KEY, 'order' );
		$order->save();
	}

	/**
	 * Whether a ticket is a V2 (Tickets Commerce) RSVP rather than a paid ticket.
	 */
	private function is_v2_rsvp_ticket( int $ticket_id ): bool {
		return class_exists( RSVP_V2::class )
			&& RSVP_V2::TC_RSVP_TYPE === get_post_meta( $ticket_id, Tickets_Commerce_Ticket::$type_meta_key, true );
	}

	/**
	 * 90% "going", 10% "not going", on RSVPs whose "Can't go" responses are on. Every attendee of
	 * any other RSVP is "going": visitors can't answer anything else.
	 */
	private function random_rsvp_status( int $ticket_id ): string {
		// The V1 RSVP class holds the key both versions use. RSVP_V2 only exists from Event Tickets 5.30, and
		// V1 RSVPs go through here too.
		if ( ! tribe_is_truthy( get_post_meta( $ticket_id, tribe( 'tickets.rsvp' )->show_not_going, true ) ) ) {
			return 'yes';
		}

		return wp_rand( 1, 100 ) <= 90 ? 'yes' : 'no';
	}

	/**
	 * Creates a random number of attendees for a ticket. V1 tickets spread them across a random
	 * number of `_tribe_rsvp_order` groups, to stress the migration's order-grouping logic; V2
	 * tickets get one Tickets Commerce order per attendee.
	 *
	 * @return int[] Attendee post IDs.
	 */
	private function create_attendees_for_ticket( int $ticket_id, int $post_id ): array {
		$capacity      = (int) get_post_meta( $ticket_id, '_tribe_ticket_capacity', true );
		$min_attendees = max( 1, (int) ( $this->options['min_attendees'] ?? 1 ) );
		$max_attendees = max( $min_attendees, (int) ( $this->options['max_attendees'] ?? 20 ) );

		if ( $capacity > 0 ) {
			$max_attendees = min( $max_attendees, max( $min_attendees, $capacity ) );
		}

		$attendee_count = wp_rand( $min_attendees, $max_attendees );

		if ( $this->is_v2_rsvp_ticket( $ticket_id ) ) {
			$attendee_ids = [];

			for ( $i = 0; $i < $attendee_count; $i++ ) {
				$attendee_id = $this->create_rsvp_v2_attendee( $ticket_id, $i, $this->random_rsvp_status( $ticket_id ) );

				if ( $attendee_id ) {
					$attendee_ids[] = $attendee_id;
				}
			}

			$this->clear_attendee_cache( $post_id );

			return $attendee_ids;
		}

		$order_count = wp_rand( 1, $attendee_count );

		$order_hashes = [];
		for ( $o = 0; $o < $order_count; $o++ ) {
			$order_hashes[] = md5( uniqid( "loadgen-{$ticket_id}-{$o}", true ) );
		}

		// Guarantee every order group gets at least one attendee, then randomly
		// distribute the remainder across groups.
		$assignments = $order_hashes;
		for ( $i = count( $order_hashes ); $i < $attendee_count; $i++ ) {
			$assignments[] = $order_hashes[ array_rand( $order_hashes ) ];
		}
		shuffle( $assignments );

		$attendee_ids = [];
		$total_sales  = 0;

		foreach ( $assignments as $i => $order_hash ) {
			$status = $this->random_rsvp_status( $ticket_id );

			$attendee_id = $this->create_single_attendee( $ticket_id, $post_id, $order_hash, $status, $i );

			if ( $attendee_id ) {
				$attendee_ids[] = $attendee_id;

				if ( 'yes' === $status ) {
					$total_sales++;
				}
			}
		}

		update_post_meta( $ticket_id, 'total_sales', $total_sales );
		$this->clear_attendee_cache( $post_id );

		return $attendee_ids;
	}

	/**
	 * Creates a single `tribe_rsvp_attendees` post with the meta shape the
	 * `rsvp-to-tc` migration expects.
	 */
	private function create_single_attendee( int $ticket_id, int $post_id, string $order_hash, string $status, int $sub_seq ): int {
		// Keyed off $ticket_id (always unique) rather than the unit's $seq, since a unit can now
		// have multiple tickets sharing the same $seq — keying off $seq alone would collide emails.
		[ $full_name, $email ] = Data::random_person( $ticket_id, $sub_seq );

		$attendee_id = wp_insert_post( [
			'post_type'   => \Tribe__Tickets__RSVP::ATTENDEE_OBJECT,
			'post_title'  => "Loadgen Attendee {$full_name}",
			'post_status' => 'publish',
			'meta_input'  => [
				'_tribe_rsvp_event'               => $post_id,
				'_tribe_rsvp_product'             => $ticket_id,
				'_tribe_rsvp_security_code'       => md5( uniqid( (string) $ticket_id, true ) ),
				'_tribe_rsvp_full_name'           => $full_name,
				'_tribe_rsvp_email'               => $email,
				\Tribe__Tickets__RSVP::ATTENDEE_RSVP_KEY    => $status,
				\Tribe__Tickets__RSVP::ATTENDEE_OPTOUT_KEY  => false,
				\Tribe__Tickets__RSVP::ATTENDEE_TICKET_SENT => true,
				'_tribe_rsvp_checkedin'           => false,
				'_paid_price'                     => 0,
			],
		], true );

		if ( is_wp_error( $attendee_id ) ) {
			return 0;
		}

		// Grouping meta: multiple attendees sharing the same $order_hash become one
		// migrated Order, per RSVP_To_Tickets_Commerce::group_attendees_by_order_hash().
		update_post_meta( $attendee_id, '_tribe_rsvp_order', $order_hash );

		$this->tag_generated( (int) $attendee_id, 'attendee' );

		return (int) $attendee_id;
	}

	/**
	 * Clears Event Tickets' per-post attendee cache (Tribe__Post_Transient, 1 hour TTL / 2 minutes
	 * on admin screens).
	 *
	 * Attendees here are written with raw wp_insert_post() — there's no ET API for this shape (see
	 * CLAUDE.md) — so nothing invalidates the cache ET itself populated earlier in the same run:
	 * `ticket_add()` warms it while the ticket still has zero attendees, and that empty list then
	 * sticks. The Tickets/Attendees screens report 0 attendees for a freshly generated post until
	 * it expires, which reads as "the generator didn't create any attendees".
	 */
	private function clear_attendee_cache( int $post_id ): void {
		if ( ! $post_id || ! function_exists( 'tribe' ) ) {
			return;
		}

		try {
			$rsvp = tribe( 'tickets.rsvp' );

			if ( method_exists( $rsvp, 'clear_attendees_cache' ) ) {
				$rsvp->clear_attendees_cache( $post_id );
			}
		} catch ( \Throwable $e ) {
			// A cache that can't be cleared is not worth failing a run over.
		}
	}

	/**
	 * Tags a post as generated by this tool, so cleanup can find (only) it later.
	 */
	private function tag_generated( int $post_id, string $kind, bool $with_image = true ): void {
		update_post_meta( $post_id, Data::GENERATED_META_KEY, 1 );
		update_post_meta( $post_id, Data::RUN_ID_META_KEY, $this->run_id );
		update_post_meta( $post_id, Data::POST_KIND_META_KEY, $kind );

		if ( $with_image && in_array( $kind, self::FEATURED_IMAGE_KINDS, true ) ) {
			$this->maybe_attach_featured_image( $post_id );
		}
	}

	/**
	 * Attaches one of this run's pooled placeholder images as the post's featured image, for any
	 * generated post type that actually declares thumbnail support.
	 */
	private function maybe_attach_featured_image( int $post_id ): void {
		$post_type = get_post_type( $post_id );

		if ( ! $post_type || ! post_type_supports( $post_type, 'thumbnail' ) ) {
			return;
		}

		$attachment_id = $this->pick_image();

		if ( $attachment_id ) {
			set_post_thumbnail( $post_id, $attachment_id );
		}
	}

	/**
	 * Lazily creates a small pool of attachments (once per run — reusing any this run already
	 * created on an earlier chunk, same as the venue/organizer pools) and returns a random one.
	 *
	 * The pool exists because building an attachment per post is by far the most expensive thing
	 * in a run: a picsum HTTP round trip plus wp_generate_attachment_metadata()'s image resizing,
	 * ~0.6s per post — 70% of a run's wall clock, and the reason a 7k-event run crawled. Sharing
	 * IMAGE_POOL_SIZE images across the whole run makes it one meta write per post instead, while
	 * still giving QA visibly varied featured images.
	 */
	private function pick_image(): int {
		if ( empty( $this->image_pool ) ) {
			$this->image_pool = $this->find_run_posts( 'attachment' );
		}

		if ( empty( $this->image_pool ) ) {
			for ( $i = 0; $i < self::IMAGE_POOL_SIZE; $i++ ) {
				$id = $this->create_image( $i );

				if ( $id ) {
					$this->image_pool[] = $id;
				}
			}
		}

		return $this->image_pool ? $this->image_pool[ array_rand( $this->image_pool ) ] : 0;
	}

	/**
	 * Creates one pooled attachment. Pool images have no post_parent (they're shared), so Cleanup
	 * deletes them by their own GENERATED_META_KEY tag rather than by cascade from a parent post.
	 */
	private function create_image( int $seed ): int {
		// Name and type the file after what the bytes are, as WordPress's uploader does: picsum sends JPEGs,
		// the local fallback is a PNG. Saving a JPEG as .png with an image/png type is a state an upload
		// through WordPress never produces, and readers that trust the extension or type misread it.
		// Anything else picsum sends (an error page with a 200, an image type WordPress doesn't take)
		// is dropped for the local fallback.
		$types = [
			'image/jpeg' => 'jpg',
			'image/png'  => 'png',
			'image/gif'  => 'gif',
			'image/webp' => 'webp',
		];

		$bytes = $this->fetch_picsum_image( $seed + wp_rand( 1, 100000 ) );
		$mime  = self::image_mime( $bytes );

		if ( ! isset( $types[ $mime ] ) ) {
			$bytes = Data::placeholder_image_bytes( $seed );
			$mime  = self::image_mime( $bytes );
		}

		if ( ! isset( $types[ $mime ] ) ) {
			return 0;
		}

		$upload = wp_upload_bits( "loadgen-{$this->run_id}-{$seed}.{$types[ $mime ]}", null, $bytes );

		if ( ! empty( $upload['error'] ) ) {
			return 0;
		}

		$attachment_id = wp_insert_attachment( [
			'post_mime_type' => $mime,
			'post_title'     => 'Loadgen Featured Image',
			'post_status'    => 'inherit',
		], $upload['file'] );

		if ( ! $attachment_id || is_wp_error( $attachment_id ) ) {
			return 0;
		}

		require_once ABSPATH . 'wp-admin/includes/image.php';

		wp_update_attachment_metadata( $attachment_id, wp_generate_attachment_metadata( $attachment_id, $upload['file'] ) );

		$this->tag_generated( (int) $attachment_id, 'featured_image' );

		return (int) $attachment_id;
	}

	/**
	 * The MIME type the bytes really are, '' when they aren't an image (or are empty).
	 */
	private static function image_mime( string $bytes ): string {
		if ( '' === $bytes ) {
			return '';
		}

		$info = getimagesizefromstring( $bytes );

		return is_array( $info ) && ! empty( $info['mime'] ) ? (string) $info['mime'] : '';
	}

	/**
	 * Fetches a real placeholder photo from picsum.photos. Returns '' on any WP_Error/non-200/
	 * timeout so the caller falls back to the locally-generated placeholder — this must never
	 * block or fail a run just because picsum is unreachable.
	 */
	private function fetch_picsum_image( int $seed ): string {
		$response = wp_remote_get( "https://picsum.photos/seed/{$seed}/800/450", [ 'timeout' => 5 ] );

		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return '';
		}

		return (string) wp_remote_retrieve_body( $response );
	}

	/**
	 * Wraps a bulk-insert callback with WordPress's own bulk-import performance guards.
	 *
	 * A call inside another one adds nothing, so a caller that generates one unit at a time wraps its
	 * whole loop: the object cache is then flushed, and terms and comments recounted, once at its end.
	 *
	 * @template T
	 * @param callable():T $callback
	 * @return T
	 */
	public function run_with_performance_guards( callable $callback ) {
		if ( $this->guarded ) {
			return $callback();
		}

		$this->guarded = true;

		wp_defer_term_counting( true );
		wp_defer_comment_counting( true );
		wp_suspend_cache_invalidation( true );

		try {
			return $callback();
		} finally {
			$this->guarded = false;

			wp_suspend_cache_invalidation( false );
			wp_defer_term_counting( false );
			wp_defer_comment_counting( false );
			wp_cache_flush();
		}
	}
}
