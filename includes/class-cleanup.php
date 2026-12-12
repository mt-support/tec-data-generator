<?php
/**
 * Finds and removes everything the load generator created, based solely on the
 * `_tec_data_generator_generated` marker meta — never touches untagged (real) content.
 */

namespace TEC\DataGenerator;

class Cleanup {

	/**
	 * Post types deleted by cleanup, in deletion order (children before parents). The Tickets
	 * Commerce types cover V2 RSVPs and paid tickets alike: attendees, then the orders that
	 * wrap them, then tickets.
	 *
	 * @var string[]
	 */
	const POST_TYPES_IN_DELETE_ORDER = [
		'tribe_rsvp_attendees',
		'tec_tc_attendee',
		'tec_tc_order',
		'tribe_rsvp_tickets',
		'tec_tc_ticket',
		'tribe_events',
		'page',
		'post',
		'tribe_venue',
		'tribe_organizer',
	];

	/**
	 * WooCommerce's order post types, left to `delete_wc_orders()`.
	 *
	 * @var string[]
	 */
	const WC_ORDER_POST_TYPES = [ 'shop_order', 'shop_order_placehold', 'shop_order_refund' ];

	/**
	 * Admin stats labels, keyed by the post kind Generator::tag_generated() records.
	 *
	 * @var array<string,string>
	 */
	const COUNTED_KINDS = [
		'event'          => 'event',
		'page'           => 'page',
		'post'           => 'post',
		'series'         => 'series',
		'ticket'         => 'ticket',
		'paid_ticket'    => 'paid ticket',
		'attendee'       => 'attendee',
		'venue'          => 'venue',
		'organizer'      => 'organizer',
		'featured_image' => 'image',
	];

	/**
	 * Deletes up to $limit generated records this call, processing post types in
	 * order (attendees, then tickets, then container posts) so a repeated
	 * "keep calling" loop naturally goes leaf-to-root.
	 *
	 * @return int Number of posts actually deleted this call.
	 */
	public function cleanup_batch( int $limit, ?string $run_id = null ): int {
		$this->suppress_rsvp_stock_adjustment_on_delete();

		$removed = 0;

		foreach ( self::POST_TYPES_IN_DELETE_ORDER as $post_type ) {
			if ( $removed >= $limit ) {
				break;
			}

			$ids = $this->query_ids( $post_type, $limit - $removed, $run_id );

			foreach ( $ids as $id ) {
				if ( wp_delete_post( $id, true ) ) {
					$removed++;
					$this->delete_orphan_post_meta( $id );
				}
			}
		}

		if ( $removed < $limit ) {
			// WP_Query's post_type => 'any' silently excludes post types registered with
			// exclude_from_search = true (e.g. ticket CPTs like tec_tc_ticket) — enumerate every
			// registered post type explicitly instead, so paid tickets of any provider are found.
			$ids = $this->query_ids( $this->catch_all_post_types(), $limit - $removed, $run_id );

			foreach ( $ids as $id ) {
				if ( wp_delete_post( $id, true ) ) {
					$removed++;
					$this->delete_orphan_post_meta( $id );
				}
			}
		}

		if ( $removed < $limit ) {
			$removed += $this->delete_wc_orders( $limit - $removed, $run_id );
		}

		$this->restore_rsvp_stock_adjustment_on_delete();

		return $removed;
	}

	/**
	 * Event Tickets always hooks `Tribe__Tickets__RSVP::update_stock_from_attendees_page()` onto
	 * `before_delete_post`, even when Tickets Commerce/RSVP v2 is active and its ticket repository
	 * (`TEC\Tickets\RSVP\V2\Repositories\Ticket_Repository`) doesn't implement the `adjust_sales()`
	 * method that call chain needs — producing a `call_user_func_array()` PHP warning on every
	 * attendee deletion. Irrelevant here: we're force-deleting whole tagged test-data runs, not
	 * adjusting stock for a live ticket, so unhook it for the duration of the delete loop.
	 */
	private function suppress_rsvp_stock_adjustment_on_delete(): void {
		if ( ! function_exists( 'tribe' ) || ! class_exists( 'Tribe__Tickets__RSVP' ) ) {
			return;
		}

		remove_action( 'before_delete_post', [ tribe( 'tickets.rsvp' ), 'update_stock_from_attendees_page' ] );
	}

	private function restore_rsvp_stock_adjustment_on_delete(): void {
		if ( ! function_exists( 'tribe' ) || ! class_exists( 'Tribe__Tickets__RSVP' ) ) {
			return;
		}

		add_action( 'before_delete_post', [ tribe( 'tickets.rsvp' ), 'update_stock_from_attendees_page' ] );
	}

	/**
	 * Force-deletes exactly the given container posts (Events/Pages/Posts), leaving any RSVP
	 * tickets/attendees generated under them in place — they're already tagged, so they remain
	 * reachable by a later `cleanup_batch()`, but now point at a post ID that no longer exists.
	 * Simulates the "event deleted, RSVP data left behind" edge case.
	 *
	 * Only ever deletes IDs that still carry the generated-marker meta, as a safety net against
	 * being handed the wrong list — this never queries for posts to delete, only acts on the
	 * exact IDs passed in.
	 *
	 * @param int[] $post_ids
	 *
	 * @return int Number of posts actually deleted.
	 */
	public function orphan_posts( array $post_ids ): int {
		$removed = 0;

		foreach ( $post_ids as $post_id ) {
			if ( ! get_post_meta( $post_id, Data::GENERATED_META_KEY, true ) ) {
				continue;
			}

			if ( wp_delete_post( $post_id, true ) ) {
				$removed++;
				$this->delete_orphan_post_meta( (int) $post_id );
			}
		}

		return $removed;
	}

	/**
	 * Total number of generated records left to clean up, across all types.
	 */
	public function count_all( ?string $run_id = null ): int {
		$total = 0;

		foreach ( self::POST_TYPES_IN_DELETE_ORDER as $post_type ) {
			$total += $this->count_type( $post_type, $run_id );
		}

		// WP_Query's post_type => 'any' silently excludes post types registered with
		// exclude_from_search = true (e.g. ticket CPTs like tec_tc_ticket) — enumerate every
		// registered post type explicitly instead, so paid tickets of any provider are counted.
		$total += $this->count_type( $this->catch_all_post_types(), $run_id );
		$total += count( $this->query_wc_order_ids( -1, $run_id ) );

		return $total;
	}

	/**
	 * Every registered post type not already deleted in order, minus WooCommerce's order types:
	 * orders are deleted through WooCommerce (`delete_wc_orders()`), which works whether orders
	 * live in posts or in the HPOS tables. A `shop_order_placehold` post is only a stub for an
	 * HPOS order and goes away with it.
	 *
	 * @return string[]
	 */
	private function catch_all_post_types(): array {
		return array_values( array_diff(
			get_post_types( [], 'names' ),
			self::POST_TYPES_IN_DELETE_ORDER,
			self::WC_ORDER_POST_TYPES
		) );
	}

	/**
	 * Deletes up to $limit generated WooCommerce orders (the orders behind generated WooCommerce
	 * attendees, tagged by `Generator::tag_wc_order()`).
	 *
	 * @return int Number of orders deleted.
	 */
	private function delete_wc_orders( int $limit, ?string $run_id ): int {
		$removed = 0;

		foreach ( $this->query_wc_order_ids( $limit, $run_id ) as $order_id ) {
			$order = wc_get_order( $order_id );

			if ( ! $order || ! $this->is_generated_wc_order( $order, $run_id ) ) {
				continue;
			}

			if ( $order->delete( true ) ) {
				$removed++;
				$this->delete_orphan_post_meta( $order_id );
			}
		}

		return $removed;
	}

	/**
	 * Whether an order carries the generated marker (and the run ID, when cleaning up one run). Checked on
	 * each order right before it's deleted, so a query that returns the wrong orders can't delete real ones.
	 *
	 * @param \WC_Abstract_Order $order
	 */
	private function is_generated_wc_order( $order, ?string $run_id ): bool {
		if ( '1' !== (string) $order->get_meta( Data::GENERATED_META_KEY ) ) {
			return false;
		}

		return ! $run_id || $run_id === (string) $order->get_meta( Data::RUN_ID_META_KEY );
	}

	/**
	 * Removes post meta still stored on a deleted post's ID, only once no post row is left, so
	 * nothing still in use is touched. Two cases leave such rows behind, both also for records made
	 * in wp-admin:
	 *
	 * - With HPOS on, deleting an order removes its `shop_order_placehold` post but leaves the
	 *   `_billing_*` / `_shipping_*` post meta on that ID (WooCommerce 11.3).
	 * - Events Calendar Pro writes `_tribe_blocks_recurrence_rules` / `_exclusions` back onto a
	 *   recurring event's ID while it is being deleted (Events Calendar Pro 7.8).
	 */
	private function delete_orphan_post_meta( int $post_id ): void {
		global $wpdb;

		if ( get_post( $post_id ) ) {
			return;
		}

		$wpdb->delete( $wpdb->postmeta, [ 'post_id' => $post_id ], [ '%d' ] );
	}

	/**
	 * IDs of generated WooCommerce orders. With HPOS on, through `wc_get_orders()`, since `get_posts()`
	 * can't see orders in the HPOS tables. With HPOS off, orders are posts and `get_posts()` finds them:
	 * there, `wc_get_orders()` ignores `meta_query` and returns every order on the site.
	 *
	 * @param int $limit -1 for all.
	 *
	 * @return int[]
	 */
	private function query_wc_order_ids( int $limit, ?string $run_id ): array {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return [];
		}

		if ( ! $this->wc_orders_use_hpos() ) {
			return array_map( 'intval', $this->query_ids( 'shop_order', $limit, $run_id ) );
		}

		return array_map( 'intval', wc_get_orders( [
			'limit'      => $limit,
			'status'     => 'any',
			'type'       => 'shop_order',
			'return'     => 'ids',
			'meta_query' => $this->meta_query( $run_id ),
		] ) );
	}

	/**
	 * Whether WooCommerce keeps its orders in the HPOS tables rather than in posts.
	 */
	private function wc_orders_use_hpos(): bool {
		$order_util = '\Automattic\WooCommerce\Utilities\OrderUtil';

		return class_exists( $order_util ) && $order_util::custom_orders_table_usage_is_enabled();
	}

	/**
	 * Counts of generated records by human-readable kind, for the admin stats block. Counted by
	 * the recorded kind rather than post type, so RSVP tickets/attendees are counted whether
	 * they're V1 posts or V2 Tickets Commerce posts (and still after the migration converts them).
	 *
	 * @return array<string,int>
	 */
	public function count_by_type( ?string $run_id = null ): array {
		$post_types = array_values( get_post_types( [], 'names' ) );
		$out        = [];

		foreach ( self::COUNTED_KINDS as $kind => $label ) {
			$out[ $label ] = $this->count_type( $post_types, $run_id, $kind );
		}

		return $out;
	}

	/**
	 * @param string|string[] $post_type
	 *
	 * @return int[] Post IDs.
	 */
	private function query_ids( $post_type, int $limit, ?string $run_id ): array {
		return get_posts( [
			'post_type'        => $post_type,
			// 'any' skips trashed posts. Events Calendar Pro trashes a recurring event's automatic
			// series when the event is deleted, and a QA tester may trash generated posts by hand.
			'post_status'      => [ 'any', 'trash' ],
			'posts_per_page'   => $limit,
			'fields'           => 'ids',
			'meta_query'       => $this->meta_query( $run_id ),
			'orderby'          => 'ID',
			'order'            => 'ASC',
			'no_found_rows'    => true,
			'suppress_filters' => true,
			// Keep TEC Custom Tables from swapping tribe_events results for provisional
			// occurrence IDs (no wp_posts row, so wp_delete_post() fails on them forever).
			'tec_events_ignore' => true,
			// Keep TEC from hiding past events. Outside wp-admin (WP-CLI, Action Scheduler),
			// `Tribe__Events__Query::parse_query()` adds `_EventEndDate >= now` to every
			// tribe_events query; `suppress_filters` doesn't stop it, this flag does. Without
			// it, cleanup missed every past generated event and still reported success.
			'tribe_suppress_query_filters' => true,
		] );
	}

	/**
	 * @param string|string[] $post_type
	 * @param string|null     $kind      Only count posts tagged with this post kind.
	 */
	private function count_type( $post_type, ?string $run_id, ?string $kind = null ): int {
		$meta_query = $this->meta_query( $run_id );

		if ( $kind ) {
			$meta_query[] = [
				'key'   => Data::POST_KIND_META_KEY,
				'value' => $kind,
			];
		}

		$query = new \WP_Query( [
			'post_type'        => $post_type,
			'post_status'      => [ 'any', 'trash' ],
			'posts_per_page'   => 1,
			'fields'           => 'ids',
			'meta_query'       => $meta_query,
			'suppress_filters' => true,
			// Same as query_ids(): count real rows, not provisional occurrence IDs, past events included.
			'tec_events_ignore' => true,
			'tribe_suppress_query_filters' => true,
		] );

		return (int) $query->found_posts;
	}

	private function meta_query( ?string $run_id ): array {
		$meta_query = [
			[
				'key'   => Data::GENERATED_META_KEY,
				'value' => '1',
			],
		];

		if ( $run_id ) {
			$meta_query[] = [
				'key'   => Data::RUN_ID_META_KEY,
				'value' => $run_id,
			];
		}

		return $meta_query;
	}
}
