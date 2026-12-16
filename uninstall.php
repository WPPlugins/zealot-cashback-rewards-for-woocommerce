<?php
/**
 * Uninstall. Runs only on delete, never on deactivate.
 *
 * Cashback balances are money the store owes its customers, so they are NOT
 * deleted by default: deleting the plugin by accident must not wipe them. Data
 * is removed only when the site defines WPZ_CR_DELETE_DATA as true.
 *
 * On a network the plugin's files go for every site at once, so every site is
 * cleaned: each has its own tables, options, orders and scheduled actions.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$wpz_cr_uninstall_site = static function () {
	global $wpdb;

	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		as_unschedule_all_actions( 'wpz_cr_release_sweep' );
	}

	if ( ! defined( 'WPZ_CR_DELETE_DATA' ) || true !== WPZ_CR_DELETE_DATA ) {
		return;
	}

	foreach ( array( $wpdb->prefix . 'wpz_cr_ledger', $wpdb->prefix . 'wpz_cr_balances' ) as $table ) {
		// No core API drops a custom table; the name is the prefix plus a literal.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
	}

	// Order meta (_wpz_cr_earned, _wpz_cr_spent, import marks ...) in both order stores.
	$like       = $wpdb->esc_like( '_wpz_cr_' ) . '%';
	$meta_store = array( $wpdb->postmeta );
	$hpos_meta  = $wpdb->prefix . 'wc_orders_meta';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $hpos_meta ) ) ) === $hpos_meta ) {
		$meta_store[] = $hpos_meta;
	}
	foreach ( $meta_store as $table ) {
		// One query instead of a delete per order; the table name is core's or the prefix plus a literal.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE meta_key LIKE %s", $table, $like ) );
	}

	foreach (
		array(
			'wpz_cr_settings',
			'wpz_cr_db_version',
			'wpz_cr_flush_rewrite',
			'wpz_cr_migration_state',
			'wpz_cr_import_job',
			// The two emails' settings, saved by WooCommerce under its own prefix.
			'woocommerce_wpz_cr_cashback_available_settings',
			'woocommerce_wpz_cr_balance_adjusted_settings',
		) as $option
	) {
		delete_option( $option );
	}

	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		// Hook only (no args, no group): these actions carry args, and with a group
		// Action Scheduler would cancel only the ones whose args are empty.
		as_unschedule_all_actions( 'wpz_cr_release_entry' );
		as_unschedule_all_actions( 'wpz_cr_migrate_step' );
		as_unschedule_all_actions( 'wpz_cr_import_step' );
	}
};

if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $wpz_cr_site ) {
		switch_to_blog( (int) $wpz_cr_site );
		$wpz_cr_uninstall_site();
		restore_current_blog();
	}
} else {
	$wpz_cr_uninstall_site();
}
