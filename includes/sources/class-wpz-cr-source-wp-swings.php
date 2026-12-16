<?php
/**
 * Import source: Points and Rewards for WooCommerce by WP Swings (wp.org slug
 * points-and-rewards-for-woocommerce). Read only.
 *
 * Each customer's points are the user meta wps_wpr_points (a whole number).
 * Its redemption rate is in the option wps_wpr_settings_gallery:
 * wps_wpr_cart_points_rate points are worth wps_wpr_cart_price_rate in the
 * store currency, each read as a whole number and 0 meaning 1, as the plugin
 * does. A rewarded order carries order meta whose key holds the order id:
 * "<id>#item_conversion_id" = set (points per amount spent),
 * "<id>#points_assignedon_order_total" = yes (order total range),
 * "<id>#<item meta id>#set" = set (product points), and
 * wps_wpr_assign_points_to_old_orders = done (points given for old orders).
 * Points per amount spent are also logged in the customer's points_details
 * user meta under pro_conversion_points with refered_order_id, which gives
 * the amount. Checked against WP Swings 2.10.5 data on 2026-12-11.
 */

defined( 'ABSPATH' ) || exit;

// Read-only queries over WordPress's own user meta table.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key

class Wpz_Cr_Source_Wp_Swings extends Wpz_Cr_Import_Source {

	public function slug(): string {
		return 'wp-swings';
	}

	public function label(): string {
		return 'Points and Rewards for WooCommerce (WP Swings)';
	}

	public function unit(): string {
		return self::POINTS;
	}

	public function detect(): bool {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM %i WHERE meta_key = %s AND meta_value <> '' AND meta_value <> '0' LIMIT 1", $wpdb->usermeta, 'wps_wpr_points' ) );
	}

	public function is_active(): bool {
		return function_exists( 'wps_wpr_hpos_get_meta_data' );
	}

	public function default_rate( array $options ): ?array {
		$settings = get_option( 'wps_wpr_settings_gallery' );
		$settings = is_array( $settings ) ? $settings : array();
		$points   = (int) ( $settings['wps_wpr_cart_points_rate'] ?? 0 );
		$money    = (int) ( $settings['wps_wpr_cart_price_rate'] ?? 0 );
		return array(
			'points' => (string) ( $points > 0 ? $points : 1 ),
			'money'  => (string) ( $money > 0 ? $money : 1 ),
		);
	}

	public function balances( array $options, int $after, int $limit ): array {
		global $wpdb;
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT user_id, meta_value FROM %i
				WHERE meta_key = 'wps_wpr_points' AND meta_value <> '' AND meta_value <> '0' AND user_id > %d
				ORDER BY user_id LIMIT %d",
				$wpdb->usermeta,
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
		$found = Wpz_Cr_Import::orders_with_meta( array( '%#item_conversion_id', '%#points_assignedon_order_total', '%#%#set', 'wps_wpr_assign_points_to_old_orders' ), array(), $after, $limit );
		$out   = array();
		$logs  = array();
		foreach ( $found as $order_id => $meta ) {
			$per_spend = 'set' === ( $meta[ $order_id . '#item_conversion_id' ] ?? '' );
			$other     = 'done' === ( $meta['wps_wpr_assign_points_to_old_orders'] ?? '' )
				|| 'yes' === ( $meta[ $order_id . '#points_assignedon_order_total' ] ?? '' );
			foreach ( $meta as $key => $value ) {
				if ( 'set' === $value && preg_match( '/^' . $order_id . '#\d+#set$/', $key ) ) {
					$other = true;
				}
			}
			$rewarded = $per_spend || $other;
			$amount   = null;
			// Only points per amount spent are logged against the order. When that is the
			// only kind it earned, its amount is known; otherwise the order is only marked.
			if ( $per_spend && ! $other ) {
				$order = wc_get_order( $order_id );
				$uid   = $order ? (int) $order->get_customer_id() : 0;
				if ( $uid ) {
					$logs[ $uid ] = $logs[ $uid ] ?? get_user_meta( $uid, 'points_details', true );
					$points       = 0;
					foreach ( (array) ( $logs[ $uid ]['pro_conversion_points'] ?? array() ) as $entry ) {
						if ( is_array( $entry ) && (int) ( $entry['refered_order_id'] ?? 0 ) === (int) $order_id ) {
							$points += (int) ( $entry['pro_conversion_points'] ?? 0 );
						}
					}
					// Points WP Swings already took back for partial refunds of this order:
					// the order keeps the rest, and later refunds take their own share of that.
					foreach ( (array) ( $logs[ $uid ]['partial_refund_points_deducted'] ?? array() ) as $entry ) {
						if ( is_array( $entry ) && (int) ( $entry['order_id'] ?? 0 ) === (int) $order_id ) {
							$points -= (int) ( $entry['partial_refund_points_deducted'] ?? 0 );
						}
					}
					$amount = $points > 0 ? (string) $points : null;
				}
			}
			$out[] = array(
				'cursor'   => (int) $order_id,
				'order_id' => $rewarded ? (int) $order_id : 0,
				'amount'   => $amount,
			);
		}
		return $out;
	}
}
// phpcs:enable
