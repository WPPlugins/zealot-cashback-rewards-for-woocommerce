<?php
/**
 * Import source: WPLoyalty (wp.org slug wployalty). Read only.
 *
 * Customers are rows of {prefix}wlr_users keyed by EMAIL (points,
 * is_banned_user), so a row may belong to an email with no account. The
 * money value of points is a "points conversion" reward in {prefix}wlr_rewards
 * (require_point points = discount_value in the store currency); a percent
 * conversion is not a money rate. A rewarded order carries order meta
 * _wlr_points_earned_status, and {prefix}wlr_earn_campaign_transaction holds
 * its points (credits minus debits for that order id). Checked against
 * WPLoyalty 1.4.9 data on 2026-12-11.
 */

defined( 'ABSPATH' ) || exit;

// Read-only queries over another plugin's own tables, whose names are the prefix plus a literal.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

class Wpz_Cr_Source_Wployalty extends Wpz_Cr_Import_Source {

	public function slug(): string {
		return 'wployalty';
	}

	public function label(): string {
		return 'WPLoyalty';
	}

	public function unit(): string {
		return self::POINTS;
	}

	private function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . $name;
	}

	private function has_table( string $name ): bool {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $this->table( $name ) ) ) ) === $this->table( $name );
	}

	public function detect(): bool {
		global $wpdb;
		return $this->has_table( 'wlr_users' ) && (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE points <> 0 LIMIT 1', $this->table( 'wlr_users' ) ) );
	}

	public function is_active(): bool {
		return defined( 'WLR_PLUGIN_VERSION' );
	}

	/** Active money conversion rewards, first in WPLoyalty's own order. */
	private function conversions(): array {
		global $wpdb;
		if ( ! $this->has_table( 'wlr_rewards' ) ) {
			return array();
		}
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT require_point, discount_value FROM %i WHERE discount_type = %s AND active = 1 AND coupon_type <> %s AND require_point > 0 AND discount_value > 0 ORDER BY ordering, id", $this->table( 'wlr_rewards' ), 'points_conversion', 'percent' ), ARRAY_A );
	}

	public function default_rate( array $options ): ?array {
		$first = $this->conversions()[0] ?? null;
		return $first ? array(
			'points' => (string) (int) $first['require_point'],
			'money'  => (string) $first['discount_value'],
		) : null;
	}

	public function notes( array $options ): array {
		$rates = array_unique(
			array_map(
				static function ( $r ) {
					return (int) $r['require_point'] . ':' . $r['discount_value'];
				},
				$this->conversions()
			)
		);
		return count( $rates ) > 1 ? array( __( 'WPLoyalty has more than one points conversion reward with different values. The first one is filled in; check it is the one your customers use.', 'zealot-cashback-rewards-for-woocommerce' ) ) : array();
	}

	public function balances( array $options, int $after, int $limit ): array {
		global $wpdb;
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, user_email, points, is_banned_user FROM %i
				WHERE points <> 0 AND id > %d ORDER BY id LIMIT %d",
				$this->table( 'wlr_users' ),
				$after,
				$limit
			),
			ARRAY_A
		);
		$out = array();
		foreach ( $rows as $r ) {
			$row = array(
				'cursor'  => (int) $r['id'],
				'user_id' => 0,
				'email'   => (string) $r['user_email'],
				'amount'  => (string) $r['points'],
			);
			if ( (int) $r['is_banned_user'] ) {
				$row['skip'] = __( 'Banned in WPLoyalty.', 'zealot-cashback-rewards-for-woocommerce' );
			}
			$out[] = $row;
		}
		return $out;
	}

	public function rewarded_orders( array $options, int $after, int $limit ): array {
		global $wpdb;
		$found = Wpz_Cr_Import::orders_with_meta( array( '_wlr_points_earned_status' ), array(), $after, $limit );
		$trans = $this->has_table( 'wlr_earn_campaign_transaction' );
		$out   = array();
		foreach ( $found as $order_id => $meta ) {
			$rewarded = ! in_array( (string) ( $meta['_wlr_points_earned_status'] ?? '' ), array( '', '0' ), true );
			$amount   = null;
			if ( $rewarded && $trans ) {
				$points = $wpdb->get_var( $wpdb->prepare( "SELECT SUM( CASE transaction_type WHEN 'credit' THEN points WHEN 'debit' THEN -points ELSE 0 END ) FROM %i WHERE order_id = %s", $this->table( 'wlr_earn_campaign_transaction' ), (string) $order_id ) );
				$amount = null !== $points && (int) $points > 0 ? (string) (int) $points : null;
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
