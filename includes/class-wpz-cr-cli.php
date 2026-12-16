<?php
/**
 * WP-CLI: wp zealot-cashback <command>
 */

defined( 'ABSPATH' ) || exit;

// Admin tooling over the plugin's own tables; see class-wpz-cr-ledger.php.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * Manage Zealot Cashback Rewards balances and imports.
 */
class Wpz_Cr_Cli {

	/**
	 * Show store-wide totals.
	 *
	 * ## EXAMPLES
	 *
	 *     wp zealot-cashback totals
	 */
	public function totals( $args, $assoc ) {
		$t = Wpz_Cr_Ledger::totals();
		WP_CLI::log( sprintf( 'Owed (available): %s', Wpz_Cr_Redeem::plain_price( $t['available'] ) ) );
		WP_CLI::log( sprintf( 'Pending:          %s', Wpz_Cr_Redeem::plain_price( $t['pending'] ) ) );
		WP_CLI::log( sprintf( 'Customers with a balance: %d', $t['customers'] ) );
	}

	/**
	 * Show one customer's balance and recent history.
	 *
	 * ## OPTIONS
	 *
	 * <user>
	 * : User ID, email or login.
	 *
	 * [--limit=<n>]
	 * : History rows to show. Default 10.
	 */
	public function balance( $args, $assoc ) {
		$user = $this->user( $args[0] );
		$b    = Wpz_Cr_Ledger::get_balance( $user->ID );
		WP_CLI::log( sprintf( '%s <%s>: available %s, pending %s', $user->display_name, $user->user_email, Wpz_Cr_Redeem::plain_price( $b['available'] ), Wpz_Cr_Redeem::plain_price( $b['pending'] ) ) );
		$rows = array();
		foreach ( Wpz_Cr_Ledger::get_entries( $user->ID, (int) ( $assoc['limit'] ?? 10 ) ) as $r ) {
			$rows[] = array(
				'date'     => $r->created_at,
				'activity' => Wpz_Cr_Plugin::describe( $r, false ),
				'amount'   => Wpz_Cr_Plugin::decimal( (int) $r->amount ),
				'status'   => $r->status,
			);
		}
		if ( $rows ) {
			WP_CLI\Utils\format_items( 'table', $rows, array( 'date', 'activity', 'amount', 'status' ) );
		}
	}

	/**
	 * Add or remove cashback for a customer.
	 *
	 * ## OPTIONS
	 *
	 * <user>
	 * : User ID, email or login.
	 *
	 * <amount>
	 * : Amount in the store currency, e.g. 5.00 to add or -2.50 to remove.
	 *
	 * --reason=<text>
	 * : Why. Shown to the customer unless --hide-reason.
	 *
	 * [--hide-reason]
	 * : Keep the reason internal.
	 *
	 * [--notify]
	 * : Email the customer.
	 */
	public function adjust( $args, $assoc ) {
		$user  = $this->user( $args[0] );
		$raw   = trim( (string) $args[1] );
		$sign  = 0 === strpos( $raw, '-' ) ? -1 : 1;
		$minor = Wpz_Cr_Plugin::parse( ltrim( $raw, '-+' ) );
		if ( ! $minor ) {
			WP_CLI::error( 'Give an amount above zero, e.g. 5.00 or -2.50.' );
		}
		$id = Wpz_Cr_Ledger::record(
			array(
				'user_id'          => $user->ID,
				'amount'           => $sign * $minor,
				'type'             => 'adjust',
				'note'             => (string) $assoc['reason'],
				'customer_visible' => empty( $assoc['hide-reason'] ),
				'actor_id'         => get_current_user_id(),
			)
		);
		if ( is_wp_error( $id ) ) {
			WP_CLI::error( $id->get_error_message() );
		}
		if ( ! empty( $assoc['notify'] ) ) {
			do_action( 'wpz_cr_notify_adjustment', $id, $user->ID, $sign * $minor );
		}
		WP_CLI::success( sprintf( 'New balance: %s', Wpz_Cr_Redeem::plain_price( Wpz_Cr_Ledger::get_balance( $user->ID )['available'] ) ) );
	}

	/**
	 * Check (and optionally repair) cached balances against the ledger.
	 *
	 * ## OPTIONS
	 *
	 * [--fix]
	 * : Rewrite any cached balance that disagrees with the ledger.
	 */
	public function verify( $args, $assoc ) {
		global $wpdb;
		$ledger = Wpz_Cr_Install::ledger_table();
		$bal    = Wpz_Cr_Install::balances_table();
		// Everyone with ledger rows AND everyone with a cached balance, so a
		// balance whose rows were all removed is caught too.
		$ids    = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT user_id FROM %i UNION SELECT user_id FROM %i', $ledger, $bal ) ) );
		$bad = 0;
		foreach ( $ids as $uid ) {
			$cached = Wpz_Cr_Ledger::get_balance( $uid );
			$wpdb->query( 'START TRANSACTION' );
			$fresh = Wpz_Cr_Ledger::rebuild_balance( $uid );
			if ( $cached !== $fresh ) {
				++$bad;
				WP_CLI::warning( sprintf( 'User %d: cached %s, ledger %s', $uid, wp_json_encode( $cached ), wp_json_encode( $fresh ) ) );
			}
			if ( empty( $assoc['fix'] ) ) {
				$wpdb->query( 'ROLLBACK' );
			} else {
				$wpdb->query( 'COMMIT' );
			}
		}
		if ( $bad ) {
			if ( empty( $assoc['fix'] ) ) {
				WP_CLI::error( "$bad balance(s) disagree with the ledger. Run again with --fix to repair." );
			}
			WP_CLI::success( "$bad balance(s) repaired from the ledger." );
			return;
		}
		WP_CLI::success( sprintf( 'All %d balances match the ledger.', count( $ids ) ) );
	}

	/**
	 * Export balances as CSV.
	 *
	 * ## OPTIONS
	 *
	 * [--file=<path>]
	 * : Write here instead of STDOUT.
	 */
	public function export( $args, $assoc ) {
		global $wpdb;
		$bal  = Wpz_Cr_Install::balances_table();
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT b.*, u.user_email, u.display_name FROM %i b INNER JOIN %i u ON u.ID = b.user_id ORDER BY b.available DESC', $bal, $wpdb->users ), ARRAY_A );
		$out  = empty( $assoc['file'] ) ? 'php://stdout' : (string) $assoc['file'];
		$fh   = fopen( $out, 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- CLI export target.
		// A customer chooses their own name: a cell that starts like a formula
		// gets an apostrophe so a spreadsheet shows it as text.
		$safe = static function ( $v ): string {
			$v = (string) $v;
			return ( '' !== $v && false !== strpos( "=+-@\t\r", $v[0] ) ) ? "'" . $v : $v;
		};
		fputcsv( $fh, array( 'user_id', 'email', 'name', 'available', 'pending', 'lifetime_earned', 'lifetime_spent', 'last_activity' ), ',', '"', '\\' );
		foreach ( $rows as $r ) {
			fputcsv( $fh, array( $r['user_id'], $safe( $r['user_email'] ), $safe( $r['display_name'] ), Wpz_Cr_Plugin::decimal( (int) $r['available'] ), Wpz_Cr_Plugin::decimal( (int) $r['pending'] ), Wpz_Cr_Plugin::decimal( (int) $r['lifetime_earned'] ), Wpz_Cr_Plugin::decimal( (int) $r['lifetime_spent'] ), $r['last_activity_at'] ), ',', '"', '\\' );
		}
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		if ( ! empty( $assoc['file'] ) ) {
			WP_CLI::success( sprintf( '%d rows written to %s', count( $rows ), $out ) );
		}
	}

	/**
	 * Import balances from a CSV file, or from another rewards plugin's data on this site.
	 *
	 * CSV columns: email (or user_login / user_id), balance, and optionally
	 * pending, available_on (YYYY-MM-DD) and note. Amounts are added to what
	 * customers already have; the same file or plugin is never imported twice.
	 *
	 * ## OPTIONS
	 *
	 * [<file>]
	 * : CSV file to import.
	 *
	 * [--from=<source>]
	 * : Import from another plugin's data instead (see --sources).
	 *
	 * [--rate=<rate>]
	 * : For points: what they are worth, as points:money, for example 100:1. Default: the plugin's own setting.
	 *
	 * [--type=<key>]
	 * : For plugins with several point types: which one.
	 *
	 * [--sources]
	 * : List the plugins whose data can be imported, and whether it is on this site.
	 *
	 * [--dry-run]
	 * : Only show what would be imported.
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * [--undo=<id>]
	 * : Take back everything one import added: the 12-character id a CSV import printed, or a plugin's source name.
	 *
	 * ## EXAMPLES
	 *
	 *     wp zealot-cashback import balances.csv --dry-run
	 *     wp zealot-cashback import balances.csv
	 *     wp zealot-cashback import --sources
	 *     wp zealot-cashback import --from=terawallet --dry-run
	 */
	public function import( $args, $assoc ) {
		if ( ! empty( $assoc['sources'] ) ) {
			$rows = array();
			foreach ( Wpz_Cr_Import::sources() as $slug => $source ) {
				$rows[] = array(
					'source' => $slug,
					'plugin' => $source->label(),
					'unit'   => $source->unit(),
					'found'  => $source->detect() ? 'yes' : 'no',
					'active' => $source->is_active() ? 'yes' : 'no',
				);
			}
			if ( ! $rows ) {
				WP_CLI::log( 'No plugin sources are registered.' );
				return;
			}
			WP_CLI\Utils\format_items( 'table', $rows, array( 'source', 'plugin', 'unit', 'found', 'active' ) );
			return;
		}
		if ( ! empty( $assoc['undo'] ) ) {
			$id = (string) $assoc['undo'];
			WP_CLI::confirm( 'Take back everything import ' . $id . ' added?', $assoc );
			$by_source = (bool) Wpz_Cr_Import::source( sanitize_key( $id ) );
			$r         = $by_source ? Wpz_Cr_Import::undo_source( $id ) : Wpz_Cr_Import::undo( $id );
			if ( is_wp_error( $r ) ) {
				WP_CLI::error( $r->get_error_message() );
			}
			WP_CLI::success( sprintf( 'Removed %d ledger rows for %d customers; their balances were rebuilt.', $r['rows'], $r['users'] ) . ( $by_source ? sprintf( ' Unmarked %d orders.', $r['orders'] ) : '' ) );
			return;
		}
		if ( ! empty( $assoc['from'] ) ) {
			$this->import_source( (string) $assoc['from'], $assoc );
			return;
		}
		$path = (string) ( $args[0] ?? '' );
		if ( '' === $path || ! is_readable( $path ) ) {
			WP_CLI::error( 'Give a readable CSV file, or --from=<source>.' );
		}
		$text     = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file named on the command line.
		$prepared = Wpz_Cr_Import::prepare( (string) $text, basename( $path ) );
		if ( is_wp_error( $prepared ) ) {
			WP_CLI::error( $prepared->get_error_message() );
		}
		$t = $prepared['totals'];
		WP_CLI::log( sprintf( 'Import id %s: %d customers, %s to spend now, %s pending.', $prepared['id'], $t['customers'], Wpz_Cr_Redeem::plain_price( $t['available'] ), Wpz_Cr_Redeem::plain_price( $t['pending'] ) ) );
		foreach ( $prepared['problems'] as $line => $text ) {
			WP_CLI::warning( sprintf( 'Line %d skipped: %s', $line, $text ) );
		}
		if ( ! empty( $assoc['dry-run'] ) || ! $prepared['rows'] ) {
			return;
		}
		WP_CLI::confirm( sprintf( 'Import %d customers?', $t['customers'] ), $assoc );
		// The admin screen keeps its own import in the same option: never run
		// over one that is going, and put back whatever was there.
		$before = Wpz_Cr_Import::job();
		if ( $before && 'running' === $before['status'] ) {
			WP_CLI::error( 'An import started from the admin screen is still running. Wait for it to finish, or stop it on the Import tab.' );
		}
		$job = $prepared + array( 'status' => 'running', 'done' => 0, 'written' => 0 );
		while ( 'running' === $job['status'] ) {
			$job = Wpz_Cr_Import::step( $job );
		}
		if ( $before ) {
			update_option( Wpz_Cr_Import::OPTION_JOB, $before, false );
		} else {
			delete_option( Wpz_Cr_Import::OPTION_JOB );
		}
		WP_CLI::success( sprintf( 'Imported %s for %d customers (import id %s).', Wpz_Cr_Redeem::plain_price( $job['written'] ), count( $job['rows'] ), $job['id'] ) );
	}

	private function import_source( string $slug, array $assoc ): void {
		$source = Wpz_Cr_Import::source( sanitize_key( $slug ) );
		if ( ! $source ) {
			WP_CLI::error( "No import source called '$slug'. See: wp zealot-cashback import --sources" );
		}
		$raw = array( 'type' => (string) ( $assoc['type'] ?? '' ) );
		if ( ! empty( $assoc['rate'] ) ) {
			$parts = explode( ':', (string) $assoc['rate'] );
			if ( 2 !== count( $parts ) ) {
				WP_CLI::error( 'Give the rate as points:money, for example 100:1.' );
			}
			$raw['rate_points'] = $parts[0];
			$raw['rate_money']  = $parts[1];
		}
		$prepared = Wpz_Cr_Import::prepare_source( $source->slug(), $raw );
		if ( is_wp_error( $prepared ) ) {
			WP_CLI::error( $prepared->get_error_message() );
		}
		$t = $prepared['totals'];
		WP_CLI::log( sprintf( '%s: customers %d, to spend now %s, pending %s; rewarded orders to mark %d; already imported %d; skipped %d.', $source->label(), $t['customers'], Wpz_Cr_Redeem::plain_price( $t['available'] ), Wpz_Cr_Redeem::plain_price( $t['pending'] ), $t['orders'], $t['already'], $t['skipped'] ) );
		if ( '' !== Wpz_Cr_Import::rate_text( $prepared['options'] ) ) {
			WP_CLI::log( 'Rate: ' . Wpz_Cr_Import::rate_text( $prepared['options'] ) );
		}
		foreach ( $prepared['notes'] as $note ) {
			WP_CLI::log( 'Note: ' . $note );
		}
		foreach ( $prepared['problems'] as $text ) {
			WP_CLI::warning( 'Skipped ' . $text );
		}
		if ( ! empty( $assoc['dry-run'] ) || ! Wpz_Cr_Import::has_work( $prepared ) ) {
			return;
		}
		if ( $source->is_active() ) {
			WP_CLI::error( sprintf( 'Deactivate %s first, so it stops awarding and spending during the import.', $source->label() ) );
		}
		WP_CLI::confirm( sprintf( 'Import %d customers and mark %d orders?', $t['customers'], $t['orders'] ), $assoc );
		// The admin screen keeps its own import in the same option: never run
		// over one that is going, and put back whatever was there.
		$before = Wpz_Cr_Import::job();
		if ( $before && 'running' === $before['status'] ) {
			WP_CLI::error( 'An import started from the admin screen is still running. Wait for it to finish, or stop it on the Import tab.' );
		}
		$job = $prepared + array( 'status' => 'running', 'done' => 0, 'written' => 0 );
		while ( 'running' === $job['status'] ) {
			$job = Wpz_Cr_Import::step( $job );
		}
		if ( $before ) {
			update_option( Wpz_Cr_Import::OPTION_JOB, $before, false );
		} else {
			delete_option( Wpz_Cr_Import::OPTION_JOB );
		}
		if ( 'done' !== $job['status'] ) {
			WP_CLI::error( 'The import stopped: the source is no longer available.' );
		}
		WP_CLI::success( sprintf( 'Imported %s from %s. Customers: %d. History lines: %d. Orders marked: %d. Undo: wp zealot-cashback import --undo=%s', Wpz_Cr_Redeem::plain_price( $job['written'] ), $source->label(), $job['done'], (int) ( $job['history'] ?? 0 ), $job['marked'], $source->slug() ) );
	}

	private function user( $ref ): WP_User {
		$user = is_numeric( $ref ) ? get_userdata( (int) $ref ) : ( is_email( $ref ) ? get_user_by( 'email', $ref ) : get_user_by( 'login', $ref ) );
		if ( ! $user ) {
			WP_CLI::error( "No user found for '$ref'." );
		}
		return $user;
	}
}
// phpcs:enable
