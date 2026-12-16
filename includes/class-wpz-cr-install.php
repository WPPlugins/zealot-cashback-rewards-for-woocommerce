<?php
/**
 * Database tables and upgrades.
 */

defined( 'ABSPATH' ) || exit;

class Wpz_Cr_Install {

	const DB_VERSION     = '1';
	const OPT_DB_VERSION = 'wpz_cr_db_version';
	const OPT_FLUSH      = 'wpz_cr_flush_rewrite';

	public static function ledger_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'wpz_cr_ledger';
	}

	public static function balances_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'wpz_cr_balances';
	}

	public static function activate(): void {
		self::create_tables();
		// The My Account endpoint needs a rewrite flush, which is only safe
		// once WooCommerce has registered its own endpoints on init.
		update_option( self::OPT_FLUSH, 'yes', false );
	}

	/** Runs on every load; cheap unless the schema version changed. */
	public static function maybe_upgrade(): void {
		if ( get_option( self::OPT_DB_VERSION ) !== self::DB_VERSION ) {
			self::create_tables();
		}
	}

	public static function create_tables(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$ledger  = self::ledger_table();
		$bal     = self::balances_table();

		// Amounts are BIGINT minor units (cents). Never floats.
		dbDelta(
			"CREATE TABLE {$ledger} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				user_id BIGINT UNSIGNED NOT NULL,
				amount BIGINT NOT NULL,
				balance_after BIGINT NULL,
				type VARCHAR(32) NOT NULL,
				status VARCHAR(16) NOT NULL DEFAULT 'available',
				order_id BIGINT UNSIGNED NULL,
				refund_id BIGINT UNSIGNED NULL,
				rule_id VARCHAR(64) NULL,
				note TEXT NULL,
				customer_visible TINYINT(1) NOT NULL DEFAULT 1,
				actor_id BIGINT UNSIGNED NULL,
				idempotency_key VARCHAR(100) NULL,
				available_at DATETIME NULL,
				created_at DATETIME NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY idempotency_key (idempotency_key),
				KEY user_id (user_id),
				KEY order_id (order_id),
				KEY status_available (status, available_at)
			) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$bal} (
				user_id BIGINT UNSIGNED NOT NULL,
				available BIGINT NOT NULL DEFAULT 0,
				pending BIGINT NOT NULL DEFAULT 0,
				lifetime_earned BIGINT NOT NULL DEFAULT 0,
				lifetime_spent BIGINT NOT NULL DEFAULT 0,
				last_activity_at DATETIME NULL,
				PRIMARY KEY  (user_id),
				KEY available (available)
			) {$charset};"
		);

		update_option( self::OPT_DB_VERSION, self::DB_VERSION, false );
	}

	/** Flush once after activation, after WooCommerce has added its endpoints. */
	public static function maybe_flush_rewrites(): void {
		if ( 'yes' === get_option( self::OPT_FLUSH ) ) {
			delete_option( self::OPT_FLUSH );
			flush_rewrite_rules( false );
		}
	}
}
