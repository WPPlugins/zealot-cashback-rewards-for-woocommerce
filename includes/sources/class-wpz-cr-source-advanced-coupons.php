<?php
/**
 * Import source: store credit in Advanced Coupons for WooCommerce (wp.org slug
 * advanced-coupons-for-woocommerce-free). Read only.
 *
 * Store credit is a ledger in {prefix}acfw_store_credits: entry_type
 * increase|decrease, entry_amount stored as text. The plugin's balance is the
 * increases minus the decreases, each entry rounded to the store's decimals
 * first, floored at zero; the user meta acfw_store_credit_balance is only a
 * cache. When its inactivity expiry is on (option acfw_store_credit_expiry,
 * unit acfw_store_credit_expiry_unit), a customer with no entry for that long
 * has a balance of zero, even before the plugin writes the expiry entry.
 * The free plugin pays no store credit per order, so there are no orders to
 * mark. Checked against Advanced Coupons 4.7.7 data on 2026-12-11.
 */

defined( 'ABSPATH' ) || exit;

// Read-only queries over another plugin's own table, whose name is the prefix plus a literal.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

class Wpz_Cr_Source_Advanced_Coupons extends Wpz_Cr_Import_Source {

	public function slug(): string {
		return 'advanced-coupons';
	}

	public function label(): string {
		return 'Advanced Coupons';
	}

	private function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'acfw_store_credits';
	}

	public function detect(): bool {
		global $wpdb;
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $this->table() ) ) ) !== $this->table() ) {
			return false;
		}
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i LIMIT 1', $this->table() ) );
	}

	public function is_active(): bool {
		return function_exists( 'ACFWF' );
	}

	/** The inactivity period after which the plugin expires a balance, as "2 years", or '' when off. */
	private function expiry(): string {
		$qty = get_option( 'acfw_store_credit_expiry', 'noexpiry' );
		if ( 'noexpiry' === $qty || absint( $qty ) <= 0 ) {
			return '';
		}
		$unit = (string) get_option( 'acfw_store_credit_expiry_unit', 'years' );
		$unit = in_array( $unit, array( 'days', 'months', 'years' ), true ) ? $unit : 'years';
		return absint( $qty ) . ' ' . $unit;
	}

	/** The expiry period in words: "1 year", "6 months". */
	private function expiry_text(): string {
		list( $qty, $unit ) = explode( ' ', $this->expiry() );
		$qty                = (int) $qty;
		switch ( $unit ) {
			case 'days':
				/* translators: %s: number of days */
				return sprintf( _n( '%s day', '%s days', $qty, 'zealot-cashback-rewards-for-woocommerce' ), number_format_i18n( $qty ) );
			case 'months':
				/* translators: %s: number of months */
				return sprintf( _n( '%s month', '%s months', $qty, 'zealot-cashback-rewards-for-woocommerce' ), number_format_i18n( $qty ) );
			default:
				/* translators: %s: number of years */
				return sprintf( _n( '%s year', '%s years', $qty, 'zealot-cashback-rewards-for-woocommerce' ), number_format_i18n( $qty ) );
		}
	}

	public function notes( array $options ): array {
		$notes = array( __( 'Advanced Coupons store credit has no pending period, so every balance is imported as cashback customers can spend now.', 'zealot-cashback-rewards-for-woocommerce' ) );
		if ( '' !== $this->expiry() ) {
			/* translators: %s: a period such as "1 year" */
			$notes[] = sprintf( __( 'Advanced Coupons expires store credit after %s without activity. Customers whose credit had expired there are listed as skipped.', 'zealot-cashback-rewards-for-woocommerce' ), $this->expiry_text() );
		}
		return $notes;
	}

	public function balances( array $options, int $after, int $limit ): array {
		global $wpdb;
		$decimals = wc_get_price_decimals();
		$rows     = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT user_id,
					SUM( CASE entry_type WHEN 'increase' THEN CONVERT( entry_amount, DECIMAL( 19, %d ) ) WHEN 'decrease' THEN -CONVERT( entry_amount, DECIMAL( 19, %d ) ) ELSE 0 END ) AS balance,
					MAX( entry_date ) AS last_entry
				FROM %i
				WHERE user_id > %d
				GROUP BY user_id
				HAVING balance > 0
				ORDER BY user_id
				LIMIT %d",
				$decimals,
				$decimals,
				$this->table(),
				$after,
				$limit
			),
			ARRAY_A
		);
		$expiry = $this->expiry();
		$out    = array();
		foreach ( $rows as $r ) {
			$row = array(
				'cursor'  => (int) $r['user_id'],
				'user_id' => (int) $r['user_id'],
				'email'   => '',
				'amount'  => (string) $r['balance'],
			);
			if ( '' !== $expiry && $r['last_entry'] ) {
				$ends = date_create_immutable( $r['last_entry'], new DateTimeZone( 'UTC' ) );
				$ends = $ends ? $ends->modify( '+' . $expiry ) : false;
				if ( $ends && $ends->getTimestamp() <= time() ) {
					/* translators: %s: date of the customer's last store credit activity */
					$row['skip'] = sprintf( __( 'Expired in Advanced Coupons (no store credit activity since %s).', 'zealot-cashback-rewards-for-woocommerce' ), Wpz_Cr_Plugin::date( (string) $r['last_entry'] ) );
				}
			}
			$out[] = $row;
		}
		return $out;
	}
}
// phpcs:enable
