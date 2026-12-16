<?php
/**
 * Import source: TeraWallet (wp.org slug woo-wallet). Read only.
 *
 * TeraWallet keeps every wallet movement in {base_prefix}woo_wallet_transactions
 * (type credit|debit, amount DECIMAL(16,8), deleted = soft delete). The real
 * balance is the sum of the rows that are not deleted; the user meta
 * _current_woo_wallet_balance is only a cache and can be stale (a deleted
 * credit stays in it), so it is never read. Orders it paid cashback on carry
 * the transaction ids in _general_cashback_transaction_id and
 * _coupon_cashback_transaction_id (arrays since 1.6, a single id before),
 * less what it clawed back (_cashback_clawed_back_amount). Checked against
 * TeraWallet 1.7.5 data on 2026-12-11.
 */

defined( 'ABSPATH' ) || exit;

// Read-only queries over another plugin's own table, whose name is the prefix plus a literal.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

class Wpz_Cr_Source_Terawallet extends Wpz_Cr_Import_Source {

	public function slug(): string {
		return 'terawallet';
	}

	public function label(): string {
		return 'TeraWallet';
	}

	private function table(): string {
		global $wpdb;
		return $wpdb->base_prefix . 'woo_wallet_transactions';
	}

	public function detect(): bool {
		global $wpdb;
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $this->table() ) ) ) !== $this->table() ) {
			return false;
		}
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE deleted = 0 LIMIT 1', $this->table() ) );
	}

	public function is_active(): bool {
		return function_exists( 'woo_wallet' );
	}

	/** Per-currency wallets (behind a TeraWallet filter): only rows in the store currency then count. */
	private function per_currency(): bool {
		$general = get_option( '_wallet_settings_general' );
		return is_array( $general ) && 'per_currency' === ( $general['wallet_currency_mode'] ?? '' );
	}

	/** SQL limiting rows to the store currency in per-currency mode. */
	public function notes( array $options ): array {
		global $wpdb;
		$notes = array();
		if ( $this->per_currency() ) {
			$other = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT user_id) FROM %i WHERE deleted = 0 AND currency <> %s AND currency <> ''", $this->table(), get_woocommerce_currency() ) );
			if ( $other ) {
				/* translators: 1: number of customers, 2: currency code */
				$notes[] = sprintf( __( 'TeraWallet keeps a wallet per currency. Only %2$s balances are imported; %1$s customers also hold balances in other currencies, which are left out.', 'zealot-cashback-rewards-for-woocommerce' ), number_format_i18n( $other ), get_woocommerce_currency() );
			}
		}
		if ( is_multisite() ) {
			$notes[] = __( 'TeraWallet balances are shared across the whole network, so each customer\'s full wallet is imported into this site.', 'zealot-cashback-rewards-for-woocommerce' );
		}
		return $notes;
	}

	public function balances( array $options, int $after, int $limit ): array {
		global $wpdb;
		// With wallets per currency, only the store currency (or none) is read.
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT user_id, SUM( CASE WHEN type = 'credit' THEN amount ELSE -amount END ) AS balance
				FROM %i
				WHERE deleted = 0 AND user_id > %d AND ( %d = 0 OR currency = %s OR currency = '' )
				GROUP BY user_id
				HAVING balance <> 0
				ORDER BY user_id
				LIMIT %d",
				$this->table(),
				$after,
				$this->per_currency() ? 1 : 0,
				get_woocommerce_currency(),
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
				'amount'  => (string) $r['balance'],
			);
		}
		return $out;
	}

	public function rewarded_orders( array $options, int $after, int $limit ): array {
		global $wpdb;
		$found = Wpz_Cr_Import::orders_with_meta( array( '_general_cashback_transaction_id', '_coupon_cashback_transaction_id' ), array( '_cashback_clawed_back_amount' ), $after, $limit );
		$out   = array();
		foreach ( $found as $order_id => $meta ) {
			$ids = array();
			foreach ( array( '_general_cashback_transaction_id', '_coupon_cashback_transaction_id' ) as $key ) {
				foreach ( (array) maybe_unserialize( $meta[ $key ] ?? '' ) as $id ) {
					if ( absint( $id ) ) {
						$ids[] = absint( $id );
					}
				}
			}
			if ( ! $ids ) {
				// TeraWallet deletes the markers when it takes cashback back, so an empty one
				// means nothing paid. Order id 0 still moves the cursor past it.
				$out[] = array(
					'cursor'   => (int) $order_id,
					'order_id' => 0,
					'amount'   => null,
				);
				continue;
			}
			$ids          = array_values( array_unique( $ids ) );
			$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
			$paid         = (int) Wpz_Cr_Import::scaled(
				(string) $wpdb->get_var(
					// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the values are passed as one array.
					$wpdb->prepare(
						// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $placeholders is only placeholders, one per value.
						"SELECT COALESCE( SUM( amount ), 0 ) FROM %i WHERE transaction_id IN ( $placeholders ) AND type = 'credit' AND deleted = 0",
						array_merge( array( $this->table() ), $ids )
					)
				),
				8
			);
			$back = (int) Wpz_Cr_Import::scaled( '' === (string) ( $meta['_cashback_clawed_back_amount'] ?? '' ) ? '0' : (string) $meta['_cashback_clawed_back_amount'], 8 );
			$net  = max( 0, $paid - $back );
			$out[] = array(
				'cursor'   => (int) $order_id,
				'order_id' => (int) $order_id,
				'amount'   => sprintf( '%d.%08d', intdiv( $net, 100000000 ), $net % 100000000 ),
			);
		}
		return $out;
	}
}
// phpcs:enable
