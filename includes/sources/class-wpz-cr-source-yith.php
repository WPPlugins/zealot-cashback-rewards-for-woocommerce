<?php
/**
 * Import source: YITH WooCommerce Points and Rewards, free version (wp.org
 * slug yith-woocommerce-points-and-rewards, closed on WordPress.org in 2021
 * but still running on stores). Read only.
 *
 * A customer's points are the user meta _ywpar_user_total_points (whole
 * points). The redeem rate is per currency: option
 * ywpar_rewards_conversion_rate (older versions: the
 * rewards_conversion_rate entry of yit_ywpar_options) holds
 * currency => {points, money}, an empty part meaning 1. An order it
 * rewarded carries the order meta _ywpar_points_earned; cancelling or fully
 * refunding the order takes points back and writes a negative line to
 * {prefix}yith_ywpar_points_log (action order_cancelled / order_refunded)
 * but leaves that meta, so what an order still earned is the meta plus
 * those lines. Orders whose points were all taken back, and guest orders
 * (nobody got points), are left free. Built from the code of its last
 * version (1.6.1); YITH free cannot be installed any more, so this was
 * checked against tables made to that code's layout.
 */

defined( 'ABSPATH' ) || exit;

// YITH's own log table and WordPress's user meta; no core API reads these.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key

class Wpz_Cr_Source_Yith extends Wpz_Cr_Import_Source {

	const META = '_ywpar_user_total_points';

	public function slug(): string {
		return 'yith';
	}

	public function label(): string {
		return 'YITH WooCommerce Points and Rewards';
	}

	public function unit(): string {
		return self::POINTS;
	}

	public function is_active(): bool {
		return defined( 'YITH_YWPAR_VERSION' );
	}

	public function detect(): bool {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM %i WHERE meta_key = %s AND meta_value <> '' AND meta_value <> '0' LIMIT 1", $wpdb->usermeta, self::META ) );
	}

	/** The store currency's {points, money} entry, or null. */
	private function conversion(): ?array {
		$all = get_option( 'ywpar_rewards_conversion_rate', false );
		if ( false === $all ) {
			$legacy = get_option( 'yit_ywpar_options', array() );
			$all    = is_array( $legacy ) ? ( $legacy['rewards_conversion_rate'] ?? array() ) : array();
		}
		$entry = is_array( $all ) ? ( $all[ get_woocommerce_currency() ] ?? null ) : null;
		return is_array( $entry ) ? $entry : null;
	}

	public function default_rate( array $options ): ?array {
		if ( 'percentage' === get_option( 'ywpar_conversion_rate_method', 'fixed' ) ) {
			return null; // Premium's "percent off" redeeming: points have no fixed value.
		}
		$entry = $this->conversion();
		if ( ! $entry ) {
			return null;
		}
		$points = (string) ( $entry['points'] ?? '' );
		$money  = (string) ( $entry['money'] ?? '' );
		$points = is_numeric( $points ) && (float) $points > 0 ? $points : '1';
		$money  = is_numeric( $money ) && (float) $money > 0 ? $money : '1';
		return array(
			'points' => $points,
			'money'  => str_replace( '.', wc_get_price_decimal_separator(), $money ),
		);
	}

	public function notes( array $options ): array {
		$notes = array();
		if ( defined( 'YITH_YWPAR_PREMIUM' ) || get_option( 'yith_ywpar_premium_version' ) ) {
			$notes[] = __( 'This reads what the free version of YITH stores. Points the premium version handles differently (expiry, levels, percent-off redeeming) are not taken into account.', 'zealot-cashback-rewards-for-woocommerce' );
		}
		if ( ! $this->conversion() ) {
			/* translators: %s: currency code */
			$notes[] = sprintf( __( 'YITH has no redeem rate for %s, the store currency.', 'zealot-cashback-rewards-for-woocommerce' ), get_woocommerce_currency() );
		}
		return $notes;
	}

	public function balances( array $options, int $after, int $limit ): array {
		global $wpdb;
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT user_id, meta_value FROM %i
				WHERE meta_key = %s AND meta_value <> '' AND meta_value <> '0' AND user_id > %d
				ORDER BY user_id LIMIT %d",
				$wpdb->usermeta,
				self::META,
				$after,
				$limit
			),
			ARRAY_A
		);
		$out = array();
		foreach ( $rows as $r ) {
			$out[] = array(
				'cursor'  => (int) $r['user_id'],
				'user_id' => (int) $r['user_id'],
				'email'   => '',
				'amount'  => trim( (string) $r['meta_value'] ),
			);
		}
		return $out;
	}

	public function rewarded_orders( array $options, int $after, int $limit ): array {
		global $wpdb;
		$found = Wpz_Cr_Import::orders_with_meta( array( '_ywpar_points_earned' ), array(), $after, $limit );
		if ( ! $found ) {
			return array();
		}
		$back = array();
		$log  = $wpdb->prefix . 'yith_ywpar_points_log';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $log ) ) ) ) {
			$order_ids    = array_map( 'intval', array_keys( $found ) );
			$placeholders = implode( ', ', array_fill( 0, count( $order_ids ), '%d' ) );
			$taken_back   = (array) $wpdb->get_results(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the values are passed as one array.
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $placeholders is only placeholders, one per value.
					"SELECT order_id, SUM(amount) AS p FROM %i WHERE action IN ( 'order_cancelled', 'order_refunded' ) AND order_id IN ( $placeholders ) GROUP BY order_id",
					array_merge( array( $log ), $order_ids )
				)
			);
			foreach ( $taken_back as $b ) {
				$back[ (int) $b->order_id ] = (int) $b->p;
			}
		}
		$out = array();
		foreach ( $found as $id => $meta ) {
			$net   = (int) ( $meta['_ywpar_points_earned'] ?? 0 ) + ( $back[ $id ] ?? 0 );
			$order = wc_get_order( $id );
			$guest = ! $order instanceof WC_Order || ! $order->get_customer_id();
			$out[] = array(
				'cursor'   => (int) $id,
				'order_id' => $net > 0 && ! $guest ? (int) $id : 0,
				'amount'   => (string) max( 0, $net ),
			);
		}
		return $out;
	}
}
// phpcs:enable
