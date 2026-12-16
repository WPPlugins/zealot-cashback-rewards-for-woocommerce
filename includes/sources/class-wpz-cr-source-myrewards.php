<?php
/**
 * Import source: MyRewards (wp.org slug woorewards, and its Pro version). Read only.
 * One points pool per import.
 *
 * Pools are lws-wre-pool posts. A pool keeps its points in a "stack" (post
 * meta wre_pool_point_stack, or the pool's own name when empty); a
 * customer's balance is the user meta lws_wre_points_<stack>. Points have a
 * money value only in "points on cart" mode (wre_pool_direct_reward_mode,
 * value of one point in wre_pool_direct_reward_point_rate, 1 when unset);
 * otherwise they buy rewards and the store enters the rate.
 *
 * The balance is imported, not the sum of the history: on real stores the
 * two disagree (edits MyRewards never logged), and the customer was shown
 * the balance. The history ({base_prefix}lws_wr_historic, by stack) is
 * copied as lines customers see but that never count. Orders MyRewards
 * processed carry the order meta lws_woorewards_core_pool-<pool id>; what
 * they earned is the sum of their positive history lines that are not
 * points spent on a cart. MyRewards Pro takes points back on refunds and
 * the split between its reversal and ours cannot be rebuilt, so orders
 * already refunded or cancelled are frozen. Customers imported by the
 * MyRewards importer of 0.4 to 0.6 (keys migration:myrewards:user:...) are
 * counted as already imported; that importer copied the whole history, so
 * none is copied again on such a store, and the orders it marked are left
 * as they are. Checked against MyRewards 5.7.12 data on 2026-12-11, and the
 * same reads moved a live store (MyRewards Pro) in 2026-11.
 */

defined( 'ABSPATH' ) || exit;

// MyRewards' own history table and WordPress's posts and user meta; no core API reads these.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key

class Wpz_Cr_Source_Myrewards extends Wpz_Cr_Import_Source {

	/** Key prefix of the importer in 0.4 to 0.6, still on stores that used it. */
	const OLD_PREFIX = 'migration:myrewards:';

	/** @var bool|null Read once per instance (one import). */
	private $has_history = null;

	/** @var array<int, bool> moved_before() answers, by user id (0: the store). */
	private $moved = array();

	public function slug(): string {
		return 'myrewards';
	}

	public function label(): string {
		return 'MyRewards';
	}

	public function unit(): string {
		return self::POINTS;
	}

	public function is_active(): bool {
		return defined( 'LWS_WOOREWARDS_VERSION' );
	}

	private function history_table(): string {
		global $wpdb;
		return $wpdb->base_prefix . 'lws_wr_historic';
	}

	private function has_history(): bool {
		global $wpdb;
		if ( null === $this->has_history ) {
			$this->has_history = (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $this->history_table() ) ) );
		}
		return $this->has_history;
	}

	/**
	 * This site's id in the history table, 0 on a single site (a network
	 * keeps every site's history in one table). Queries use it as
	 * ( %d = 0 OR blog_id = %d ).
	 */
	private function blog(): int {
		return is_multisite() ? get_current_blog_id() : 0;
	}

	/** @return array<int, array{title: string, stack: string}> Published pools by id. */
	private function pools(): array {
		global $wpdb;
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_name, post_title FROM %i WHERE post_type = %s AND post_status = %s ORDER BY menu_order, ID", $wpdb->posts, 'lws-wre-pool', 'publish' ), ARRAY_A );
		$out  = array();
		foreach ( $rows as $r ) {
			$stack = (string) get_post_meta( (int) $r['ID'], 'wre_pool_point_stack', true );
			$stack = '' !== $stack ? $stack : substr( (string) $r['post_name'], 0, 230 );
			if ( '' === $stack ) {
				continue;
			}
			$out[ (int) $r['ID'] ] = array(
				'title' => '' !== (string) $r['post_title'] ? (string) $r['post_title'] : (string) $r['post_name'],
				'stack' => $stack,
			);
		}
		return $out;
	}

	private function holders( string $stack ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE meta_key = %s AND meta_value <> '' AND meta_value <> '0'", $wpdb->usermeta, 'lws_wre_points_' . $stack ) );
	}

	/** Pools whose points someone holds (all of them when nobody holds any). */
	public function point_types(): array {
		$all  = array();
		$held = array();
		foreach ( $this->pools() as $id => $pool ) {
			$all[ (string) $id ] = $pool['title'];
			if ( $this->holders( $pool['stack'] ) ) {
				$held[ (string) $id ] = $pool['title'];
			}
		}
		return $held ? $held : $all;
	}

	/** @return array{id: int, title: string, stack: string}|null The chosen pool. */
	private function pool( array $options ): ?array {
		$pools = $this->pools();
		$types = $this->point_types();
		$id    = (int) ( $options['type'] ?? 0 );
		if ( ! isset( $types[ (string) $id ] ) ) {
			$id = (int) array_key_first( $types );
		}
		return isset( $pools[ $id ] ) ? array( 'id' => $id ) + $pools[ $id ] : null;
	}

	public function detect(): bool {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM %i WHERE meta_key LIKE %s AND meta_value <> '' AND meta_value <> '0' LIMIT 1", $wpdb->usermeta, $wpdb->esc_like( 'lws_wre_points_' ) . '%' ) );
	}

	public function default_rate( array $options ): ?array {
		$pool = $this->pool( $options );
		if ( ! $pool || ! get_post_meta( $pool['id'], 'wre_pool_direct_reward_mode', true ) ) {
			return null;
		}
		$rate = (string) get_post_meta( $pool['id'], 'wre_pool_direct_reward_point_rate', true );
		return Wpz_Cr_Import::rate_for_point_value( '' !== $rate ? $rate : '1' );
	}

	public function notes( array $options ): array {
		global $wpdb;
		$pool = $this->pool( $options );
		if ( ! $pool ) {
			return array();
		}
		/* translators: %s: name of a MyRewards points pool */
		$notes = array( sprintf( __( 'Points pool: %s. Only one points pool can be imported.', 'zealot-cashback-rewards-for-woocommerce' ), $pool['title'] ) );
		$done  = array( $pool['stack'] => true );
		foreach ( $this->pools() as $other ) {
			if ( isset( $done[ $other['stack'] ] ) ) {
				continue;
			}
			$done[ $other['stack'] ] = true;
			$count                   = $this->holders( $other['stack'] );
			if ( $count ) {
				/* translators: 1: name of a points pool, 2: number of customers */
				$notes[] = sprintf( _n( 'Not imported: %1$s, held by %2$s customer.', 'Not imported: %1$s, held by %2$s customers.', $count, 'zealot-cashback-rewards-for-woocommerce' ), $other['title'], number_format_i18n( $count ) );
			}
		}
		if ( $this->has_history() ) {
			$hist  = $this->history_table();
			$lines = $this->moved_before() ? 0 : (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE stack = %s AND points_moved <> 0 AND ( %d = 0 OR blog_id = %d )", $hist, $pool['stack'], $this->blog(), $this->blog() ) );
			if ( $this->moved_before() ) {
				$notes[] = __( 'An earlier version of this plugin already moved MyRewards over on this site, with its history. The customers it moved are left as they are and the history is not copied again.', 'zealot-cashback-rewards-for-woocommerce' );
			}
			if ( $lines ) {
				/* translators: %s: number of history lines */
				$notes[] = sprintf( _n( '%s history line is copied too. Customers see it in their history; it does not change any balance.', '%s history lines are copied too. Customers see them in their history; they do not change any balance.', $lines, 'zealot-cashback-rewards-for-woocommerce' ), number_format_i18n( $lines ) );
			}
			$ledger = Wpz_Cr_Install::ledger_table();
			$differ = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM %i m LEFT JOIN (SELECT user_id, SUM(points_moved) AS s FROM %i WHERE stack = %s AND ( %d = 0 OR blog_id = %d ) GROUP BY user_id) h ON h.user_id = m.user_id WHERE m.meta_key = %s AND m.meta_value <> '' AND CAST(m.meta_value AS SIGNED) <> COALESCE(h.s, 0) AND m.user_id NOT IN (SELECT l.user_id FROM %i l WHERE l.idempotency_key LIKE %s)",
					$wpdb->usermeta,
					$hist,
					$pool['stack'],
					$this->blog(),
					$this->blog(),
					'lws_wre_points_' . $pool['stack'],
					$ledger,
					// Customers the 0.4-0.6 importer moved are not imported again: do not count them.
					$wpdb->esc_like( self::OLD_PREFIX . 'user:' ) . '%'
				)
			);
			if ( $differ ) {
				/* translators: %s: number of customers */
				$notes[] = sprintf( _n( '%s customer has a MyRewards balance that differs from their history (edited outside MyRewards). The balance is what gets imported.', '%s customers have a MyRewards balance that differs from their history (edited outside MyRewards). The balance is what gets imported.', $differ, 'zealot-cashback-rewards-for-woocommerce' ), number_format_i18n( $differ ) );
			}
		}
		return $notes;
	}

	public function balances( array $options, int $after, int $limit ): array {
		global $wpdb;
		$pool = $this->pool( $options );
		if ( ! $pool ) {
			return array();
		}
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT user_id, meta_value FROM %i
				WHERE meta_key = %s AND meta_value <> '' AND meta_value <> '0' AND user_id > %d
				ORDER BY user_id LIMIT %d",
				$wpdb->usermeta,
				'lws_wre_points_' . $pool['stack'],
				$after,
				$limit
			),
			ARRAY_A
		);
		$out = array();
		foreach ( $rows as $r ) {
			$uid   = (int) $r['user_id'];
			$out[] = array(
				'cursor'  => $uid,
				'user_id' => $uid,
				'email'   => '',
				'amount'  => trim( (string) $r['meta_value'] ),
				'already' => $this->moved_before( $uid ),
			);
		}
		return $out;
	}

	/**
	 * Did the importer of 0.4 to 0.6 run here? It copied the whole history,
	 * so none is copied again. With a user id: was that customer's balance
	 * carried over by it?
	 */
	private function moved_before( int $user_id = 0 ): bool {
		global $wpdb;
		$ledger = Wpz_Cr_Install::ledger_table();
		if ( ! isset( $this->moved[ $user_id ] ) ) {
			$this->moved[ $user_id ] = $user_id
				? (bool) Wpz_Cr_Ledger::find_id_by_key( self::OLD_PREFIX . 'user:' . $user_id )
				: (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM %i WHERE idempotency_key LIKE %s LIMIT 1", $ledger, $wpdb->esc_like( self::OLD_PREFIX ) . '%' ) );
		}
		return $this->moved[ $user_id ];
	}

	public function history( array $options, int $after, int $limit ): array {
		global $wpdb;
		$pool = $this->pool( $options );
		if ( ! $pool || ! $this->has_history() ) {
			return array();
		}
		$moved = $this->moved_before();
		$hist  = $this->history_table();
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, user_id, mvt_date, points_moved, new_total, commentar, origin, order_id FROM %i
				WHERE stack = %s AND id > %d AND ( %d = 0 OR blog_id = %d ) ORDER BY id LIMIT %d",
				$hist,
				$pool['stack'],
				$after,
				$this->blog(),
				$this->blog(),
				$limit
			)
		);
		$out = array();
		foreach ( $rows as $r ) {
			$skip  = $moved || ! (int) $r->points_moved;
			$out[] = array(
				'cursor'        => (int) $r->id,
				'user_id'       => $skip ? 0 : (int) $r->user_id,
				'amount'        => (string) (int) $r->points_moved,
				'balance_after' => null === $r->new_total ? null : (string) (int) $r->new_total,
				'type'          => self::history_type( $r ),
				'order_id'      => (int) $r->order_id,
				'note'          => self::history_note( $r ),
				'created_at'    => (string) $r->mvt_date,
			);
		}
		return $out;
	}

	/** A MyRewards history line as one of our movement types (for the wording only). */
	public static function history_type( $r ): string {
		$points = (int) $r->points_moved;
		$cart   = 0 === strpos( (string) $r->origin, 'wr_points_on_cart' );
		$refund = false !== stripos( (string) $r->commentar, 'Refund' );
		if ( $cart ) {
			return $points < 0 ? 'spend' : 'spend_restore';
		}
		if ( $refund && $points < 0 ) {
			return 'earn_reversal';
		}
		if ( is_numeric( $r->origin ) && $points > 0 && $r->order_id ) {
			return 'earn';
		}
		return 'adjust';
	}

	/** Manual MyRewards edits keep their reason text when there is one. */
	public static function history_note( $r ): string {
		if ( 'adjust' !== self::history_type( $r ) ) {
			return '';
		}
		$c = (string) $r->commentar;
		if ( is_serialized( $c ) ) {
			// Another plugin's stored data: never create objects from it.
			$c = @unserialize( trim( $c ), array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged -- maybe_unserialize() has no allowed_classes option; a damaged row just yields false.
		}
		if ( is_array( $c ) && isset( $c[0] ) && is_string( $c[0] ) ) {
			$args = array_values( array_filter( array_slice( $c, 1, -1 ), 'is_scalar' ) );
			$text = $c[0];
			// Fill MyRewards' stored format only when it has no more placeholders than values.
			if ( $args && preg_match_all( '/%(?:\d+\$)?[-+ 0\'#]*\d*(?:\.\d+)?[bcdeEfFgGosuxX]/', str_replace( '%%', '', $c[0] ) ) <= count( $args ) ) {
				try {
					// PHP 7.4 warns and returns false where PHP 8 throws.
					$filled = @vsprintf( $c[0], $args ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- another plugin's stored format; a bad one keeps the raw text.
					$text   = is_string( $filled ) ? $filled : $c[0];
				} catch ( \Throwable $e ) {
					$text = $c[0];
				}
			}
			return wp_strip_all_tags( html_entity_decode( (string) $text ) );
		}
		return is_string( $c ) ? wp_strip_all_tags( $c ) : '';
	}

	public function rewarded_orders( array $options, int $after, int $limit ): array {
		global $wpdb;
		$pool = $this->pool( $options );
		if ( ! $pool ) {
			return array();
		}
		$found = Wpz_Cr_Import::orders_with_meta( array( 'lws_woorewards_core_pool-' . $pool['id'] ), array(), $after, $limit );
		if ( ! $found ) {
			return array();
		}
		$earned = array();
		if ( $this->has_history() ) {
			$hist = $this->history_table();
			$order_ids    = array_map( 'intval', array_keys( $found ) );
			$placeholders = implode( ', ', array_fill( 0, count( $order_ids ), '%d' ) );
			$rows         = (array) $wpdb->get_results(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the values are passed as one array.
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $placeholders is only placeholders, one per value.
					"SELECT order_id, SUM(points_moved) AS p FROM %i WHERE stack = %s AND points_moved > 0 AND origin NOT LIKE %s AND order_id IN ( $placeholders ) AND ( %d = 0 OR blog_id = %d ) GROUP BY order_id",
					array_merge(
						array( $hist, $pool['stack'], $wpdb->esc_like( 'wr_points_on_cart' ) . '%' ),
						$order_ids,
						array( $this->blog(), $this->blog() )
					)
				)
			);
			foreach ( $rows as $e ) {
				$earned[ (int) $e->order_id ] = (int) $e->p;
			}
		}
		$out = array();
		foreach ( array_keys( $found ) as $id ) {
			$order = wc_get_order( $id );
			$out[] = array(
				'cursor'   => (int) $id,
				'order_id' => (int) $id,
				'amount'   => (string) ( $earned[ $id ] ?? 0 ),
				'frozen'   => $order instanceof WC_Order && ( (float) $order->get_total_refunded() > 0 || in_array( $order->get_status(), Wpz_Cr_Refunds::NO_EARN_STATUSES, true ) ),
			);
		}
		return $out;
	}
}
// phpcs:enable
