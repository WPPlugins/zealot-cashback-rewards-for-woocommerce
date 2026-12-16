<?php
/**
 * Import balances from a CSV file, for stores switching from another
 * cashback, store credit or points program (or another store).
 *
 * One row per customer: an email (or a username or user id), the amount to
 * add as available cashback, and optionally an amount to add as pending with
 * the date it becomes available, and a note the customer sees. Nothing is
 * written until a preview has been checked, every amount goes through the
 * ledger as a "migration" movement, and a file can never be imported twice:
 * each movement's key is built from the file's checksum and the customer.
 *
 * The same engine imports from other plugins' data (Wpz_Cr_Import_Source):
 * a source lists balances and rewarded orders, this class converts, checks,
 * previews and writes them. A plugin source is imported once (keys
 * import:<slug>:<user>:a|p), its rewarded orders are marked so they never
 * earn twice, and its job reads the source by cursor instead of keeping
 * every row, so there is no row limit.
 *
 * The parsing half (read_rows, map_columns, amount, scaled, convert) needs no
 * WordPress and is unit tested; the rest reads users and writes through
 * Wpz_Cr_Ledger.
 */

defined( 'ABSPATH' ) || exit;

class Wpz_Cr_Import {

	const OPTION_JOB = 'wpz_cr_import_job';
	const HOOK_STEP  = 'wpz_cr_import_step';
	const KEY_PREFIX = 'import:csv:';
	const RULE_ID    = 'csv';
	const BATCH      = 100;
	const MAX_ROWS   = 20000;

	/** Points are read with this many decimals before converting. */
	const SCALE = 6;
	/** Customers shown in a plugin source's preview; the rest are only counted. */
	const SAMPLE = 100;
	/** Skipped customers listed in a plugin source's preview; the rest are only counted. */
	const MAX_PROBLEMS = 500;
	/** Which source marked an order as already rewarded (so an undo can unmark it). */
	const META_ORDER_SOURCE = '_wpz_cr_imported_from';

	/** Our column => the header names accepted for it (lower case). */
	const COLUMNS = array(
		'email'        => array( 'email', 'e-mail', 'user_email', 'customer_email', 'email address', 'billing_email' ),
		'login'        => array( 'user_login', 'username', 'login' ),
		'user_id'      => array( 'user_id', 'customer_id', 'user id', 'customer id' ),
		'available'    => array( 'available', 'balance', 'amount', 'cashback', 'store_credit', 'store credit', 'credit', 'wallet_balance' ),
		'pending'      => array( 'pending', 'pending_amount' ),
		'available_on' => array( 'available_on', 'available_date', 'release_date', 'pending_until', 'available on' ),
		'note'         => array( 'note', 'reason', 'comment', 'description' ),
	);

	public static function init(): void {
		add_action( self::HOOK_STEP, array( __CLASS__, 'background_step' ) );
	}

	/* ------------------------------------------------------------ parsing */

	/**
	 * UTF-16 files (Excel's "Unicode text" and "CSV UTF-16") start with a
	 * byte order mark: turn them into UTF-8 before anything else reads them.
	 */
	public static function to_utf8( string $text ): string {
		$boms = array(
			"\xFF\xFE" => 'UTF-16LE',
			"\xFE\xFF" => 'UTF-16BE',
		);
		foreach ( $boms as $bom => $enc ) {
			if ( 0 === strpos( $text, $bom ) && function_exists( 'mb_convert_encoding' ) ) {
				return (string) mb_convert_encoding( substr( $text, 2 ), 'UTF-8', $enc );
			}
		}
		return $text;
	}

	/**
	 * Split CSV text into a header and rows. Handles a UTF-8 byte order mark,
	 * Windows line endings and comma, semicolon or tab separators (whichever
	 * the header line uses most). Blank lines are dropped; line numbers are
	 * kept so problems can point at the right row of the file.
	 *
	 * @return array{header: string[], rows: array<int, string[]>} rows keyed by file line number.
	 */
	public static function read_rows( string $text ): array {
		$text = self::to_utf8( $text );
		if ( 0 === strpos( $text, "\xEF\xBB\xBF" ) ) {
			$text = substr( $text, 3 );
		}
		$text  = str_replace( array( "\r\n", "\r" ), "\n", $text );
		$first = (string) strtok( $text, "\n" );
		$delim = ',';
		$best  = substr_count( $first, ',' );
		foreach ( array( ';', "\t" ) as $d ) {
			if ( substr_count( $first, $d ) > $best ) {
				$delim = $d;
				$best  = substr_count( $first, $d );
			}
		}

		$fh = fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- in-memory stream for fgetcsv, nothing touches the disk.
		fwrite( $fh, $text ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		rewind( $fh );
		$header = null;
		$rows   = array();
		$line   = 0;
		while ( false !== ( $cells = fgetcsv( $fh, 0, $delim, '"', '\\' ) ) ) {
			++$line;
			if ( array( null ) === $cells || '' === trim( implode( '', $cells ) ) ) {
				continue;
			}
			$cells = array_map( 'trim', array_map( 'strval', $cells ) );
			if ( null === $header ) {
				$header = $cells;
				continue;
			}
			$rows[ $line ] = $cells;
		}
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return array(
			'header' => $header ?? array(),
			'rows'   => $rows,
		);
	}

	/**
	 * Which cell index holds which of our columns.
	 *
	 * @return array<string, int>|string Column => index, or a message saying what is missing.
	 */
	public static function map_columns( array $header ) {
		$map = array();
		foreach ( $header as $i => $name ) {
			$name = strtolower( trim( (string) $name, " \t\"'" ) );
			foreach ( self::COLUMNS as $col => $aliases ) {
				if ( ! isset( $map[ $col ] ) && in_array( $name, $aliases, true ) ) {
					$map[ $col ] = (int) $i;
				}
			}
		}
		if ( ! isset( $map['email'] ) && ! isset( $map['login'] ) && ! isset( $map['user_id'] ) ) {
			return 'no_customer_column';
		}
		if ( ! isset( $map['available'] ) && ! isset( $map['pending'] ) ) {
			return 'no_amount_column';
		}
		return $map;
	}

	/**
	 * An amount cell in minor units: 0 for an empty cell, null when it is
	 * not a positive amount.
	 */
	public static function amount( string $cell, int $decimals, string $dec_sep, string $thou_sep ): ?int {
		$cell = trim( $cell );
		if ( '' === $cell ) {
			return 0;
		}
		return Wpz_Cr_Money::parse( $cell, $decimals, $dec_sep, $thou_sep );
	}

	/* --------------------------------------------------------- preview */

	/**
	 * Read and check a file without writing anything.
	 *
	 * @return array|WP_Error {
	 *   @type string $id       First 12 characters of the file's SHA-256.
	 *   @type array  $rows     Ready rows: line, user_id, email, available, pending, available_at (GMT), note.
	 *   @type array  $problems line => message, for rows that will be skipped.
	 *   @type array  $totals   customers, available, pending.
	 * }
	 */
	public static function prepare( string $text, string $file_name = '' ) {
		$id   = substr( hash( 'sha256', $text ), 0, 12 );
		$text = self::to_utf8( $text );
		// Spreadsheet programs on Windows often save CSV as Windows-1252.
		if ( function_exists( 'mb_check_encoding' ) && ! mb_check_encoding( $text, 'UTF-8' ) ) {
			$text = (string) mb_convert_encoding( $text, 'UTF-8', 'Windows-1252' );
		}
		$parsed = self::read_rows( $text );
		if ( ! $parsed['header'] ) {
			return new WP_Error( 'wpz_cr_import_empty', __( 'The file is empty.', 'zealot-cashback-rewards-for-woocommerce' ) );
		}
		$map = self::map_columns( $parsed['header'] );
		if ( 'no_customer_column' === $map ) {
			return new WP_Error( 'wpz_cr_import_columns', __( 'The first row needs a column called email (or user_login or user_id) to find each customer.', 'zealot-cashback-rewards-for-woocommerce' ) );
		}
		if ( 'no_amount_column' === $map ) {
			return new WP_Error( 'wpz_cr_import_columns', __( 'The first row needs a column called balance (or available) with the amount to add.', 'zealot-cashback-rewards-for-woocommerce' ) );
		}
		if ( count( $parsed['rows'] ) > self::MAX_ROWS ) {
			/* translators: %s: maximum number of rows */
			return new WP_Error( 'wpz_cr_import_big', sprintf( __( 'The file has more than %s rows. Split it into smaller files.', 'zealot-cashback-rewards-for-woocommerce' ), number_format_i18n( self::MAX_ROWS ) ) );
		}

		$decimals = wc_get_price_decimals();
		$dec      = wc_get_price_decimal_separator();
		$thou     = wc_get_price_thousand_separator();
		$window   = (int) Wpz_Cr_Settings::get()['window_days'];
		$now      = time();
		$cell     = static function ( array $cells, string $col ) use ( $map ): string {
			return isset( $map[ $col ], $cells[ $map[ $col ] ] ) ? (string) $cells[ $map[ $col ] ] : '';
		};

		$rows     = array();
		$problems = array();
		$seen     = array();
		$totals   = array( 'customers' => 0, 'available' => 0, 'pending' => 0, 'already' => 0 );
		foreach ( $parsed['rows'] as $line => $cells ) {
			$user = self::find_user( $cell( $cells, 'email' ), $cell( $cells, 'login' ), $cell( $cells, 'user_id' ) );
			if ( ! $user ) {
				$who               = $cell( $cells, 'email' ) . $cell( $cells, 'login' ) . $cell( $cells, 'user_id' );
				$problems[ $line ] = '' === $who
					? __( 'No customer given.', 'zealot-cashback-rewards-for-woocommerce' )
					/* translators: %s: email, username or id from the file */
					: sprintf( __( 'No customer found for %s.', 'zealot-cashback-rewards-for-woocommerce' ), $who );
				continue;
			}
			if ( isset( $seen[ $user->ID ] ) ) {
				/* translators: %d: line number */
				$problems[ $line ] = sprintf( __( 'This customer is already on line %d. Put their whole amount on one line.', 'zealot-cashback-rewards-for-woocommerce' ), $seen[ $user->ID ] );
				continue;
			}
			$available = self::amount( $cell( $cells, 'available' ), $decimals, $dec, $thou );
			$pending   = self::amount( $cell( $cells, 'pending' ), $decimals, $dec, $thou );
			if ( null === $available || null === $pending ) {
				$problems[ $line ] = __( 'The amount is not a number of zero or more.', 'zealot-cashback-rewards-for-woocommerce' );
				continue;
			}
			if ( 0 === $available && 0 === $pending ) {
				$problems[ $line ] = __( 'Nothing to add (the amount is zero).', 'zealot-cashback-rewards-for-woocommerce' );
				continue;
			}

			// A pending amount becomes available on the given date, or after the
			// store's return window from today. A date already past means now.
			$available_at = '';
			if ( $pending ) {
				$date = $cell( $cells, 'available_on' );
				if ( '' !== $date ) {
					try {
						$ts = ( new DateTimeImmutable( $date, wp_timezone() ) )->getTimestamp();
					} catch ( Exception $e ) {
						$problems[ $line ] = __( 'The available_on date is not a date (use YYYY-MM-DD).', 'zealot-cashback-rewards-for-woocommerce' );
						continue;
					}
				} else {
					$ts = $now + $window * DAY_IN_SECONDS;
				}
				if ( $ts <= $now ) {
					$available += $pending;
					$pending    = 0;
				} else {
					$available_at = gmdate( 'Y-m-d H:i:s', $ts );
				}
			}

			$key = self::KEY_PREFIX . $id . ':' . $user->ID;
			if ( Wpz_Cr_Ledger::find_id_by_key( $key . ':a' ) || Wpz_Cr_Ledger::find_id_by_key( $key . ':p' ) ) {
				$problems[ $line ] = __( 'Already imported from this file.', 'zealot-cashback-rewards-for-woocommerce' );
				$seen[ $user->ID ] = $line;
				++$totals['already'];
				continue;
			}

			$seen[ $user->ID ] = $line;
			$rows[]            = array(
				'line'         => (int) $line,
				'user_id'      => (int) $user->ID,
				'email'        => (string) $user->user_email,
				'available'    => $available,
				'pending'      => $pending,
				'available_at' => $available_at,
				'note'         => sanitize_text_field( $cell( $cells, 'note' ) ),
			);
			++$totals['customers'];
			$totals['available'] += $available;
			$totals['pending']   += $pending;
		}

		return array(
			'id'       => $id,
			'file'     => sanitize_file_name( $file_name ),
			'rows'     => $rows,
			'problems' => $problems,
			'totals'   => $totals,
		);
	}

	/** Email first (user ids differ between sites), then username, then id. */
	private static function find_user( string $email, string $login, string $id ) {
		// Our own export puts an apostrophe before a cell a spreadsheet would run as a formula.
		$email = ltrim( $email, "'" );
		if ( '' !== $email ) {
			return is_email( $email ) ? get_user_by( 'email', $email ) : false;
		}
		if ( '' !== $login ) {
			return get_user_by( 'login', $login );
		}
		return ctype_digit( $id ) ? get_userdata( (int) $id ) : false;
	}

	/* ------------------------------------------------------------- writing */

	/**
	 * Write one checked row. Safe to repeat: both movements carry keys.
	 *
	 * @return int Minor units written for this row (0 when nothing new).
	 */
	public static function write_row( string $id, array $row ): int {
		return self::write_entries( self::KEY_PREFIX . $id, $row, self::RULE_ID );
	}

	/** Write a checked row under keys <key_base>:<user>:a|p. */
	private static function write_entries( string $key_base, array $row, string $rule_id ): int {
		$key     = $key_base . ':' . (int) $row['user_id'];
		$written = 0;
		foreach ( array( 'a' => 'available', 'p' => 'pending' ) as $suffix => $part ) {
			$amount = (int) ( $row[ $part ] ?? 0 );
			if ( $amount <= 0 || Wpz_Cr_Ledger::find_id_by_key( $key . ':' . $suffix ) ) {
				continue;
			}
			$args = array(
				'user_id'         => (int) $row['user_id'],
				'amount'          => $amount,
				'type'            => 'migration',
				'rule_id'         => $rule_id,
				'note'            => (string) $row['note'],
				'idempotency_key' => $key . ':' . $suffix,
				'actor_id'        => get_current_user_id() ? get_current_user_id() : null,
			);
			if ( 'p' === $suffix ) {
				$args['status']       = Wpz_Cr_Ledger::STATUS_PENDING;
				$args['available_at'] = (string) $row['available_at'];
			}
			$entry = Wpz_Cr_Ledger::record( $args );
			if ( is_wp_error( $entry ) ) {
				continue;
			}
			if ( 'p' === $suffix && function_exists( 'as_schedule_single_action' ) ) {
				as_schedule_single_action( max( time(), (int) strtotime( $args['available_at'] . ' UTC' ) ), Wpz_Cr_Earn::HOOK_RELEASE, array( 'entry_id' => (int) $entry ), Wpz_Cr_Earn::AS_GROUP );
			}
			$written += $amount;
		}
		return $written;
	}

	/** The job the admin screen works on (a preview, a running or a finished import), or null. */
	public static function job(): ?array {
		$job = get_option( self::OPTION_JOB );
		return is_array( $job ) && isset( $job['id'], $job['rows'] ) ? $job : null;
	}

	/** Keep a preview as the job to confirm. */
	public static function save_preview( array $prepared ): void {
		$prepared += array(
			'status'  => 'preview',
			'done'    => 0,
			'written' => 0,
			'created' => time(),
			'by'      => get_current_user_id(),
		);
		update_option( self::OPTION_JOB, $prepared, false );
	}

	public static function discard(): void {
		delete_option( self::OPTION_JOB );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK_STEP, array(), Wpz_Cr_Earn::AS_GROUP );
		}
	}

	/**
	 * Save the job. A finished one (done or failed) keeps only what its screen
	 * shows: the rows' emails and notes and the problem lines (which quote the
	 * file) are personal data nothing reads any more.
	 */
	private static function save_job( array $job ): array {
		if ( in_array( $job['status'] ?? '', array( 'done', 'failed' ), true ) ) {
			$job['rows'] = self::is_source_job( $job )
				? array()
				: array_map(
					static function ( $row ) {
						return array( 'user_id' => (int) ( $row['user_id'] ?? 0 ) );
					},
					(array) $job['rows']
				);
			$job['problems'] = array();
		}
		update_option( self::OPTION_JOB, $job, false );
		return $job;
	}

	/** Write the next batch of the job. Returns the job as it stands after. */
	public static function step( array $job ): array {
		if ( self::is_source_job( $job ) ) {
			return self::step_source( $job );
		}
		$rows  = $job['rows'];
		$total = count( $rows );
		$end   = min( $total, (int) $job['done'] + self::BATCH );
		for ( $i = (int) $job['done']; $i < $end; $i++ ) {
			$job['written'] += self::write_row( $job['id'], $rows[ $i ] );
		}
		$job['done']   = $end;
		$job['status'] = $end >= $total ? 'done' : 'running';
		if ( 'done' === $job['status'] ) {
			$job['finished'] = time();
			// What this import id holds in the ledger: a batch that died after
			// writing part of its rows is counted too (its rerun skips them).
			$job['written'] = self::written_by( self::KEY_PREFIX . $job['id'] . ':' );
		}
		$job = self::save_job( $job );
		if ( function_exists( 'wp_cache_flush_runtime' ) ) {
			wp_cache_flush_runtime();
		}
		return $job;
	}

	/** Sum of the counted ledger rows whose key starts with $prefix. */
	private static function written_by( string $prefix ): int {
		global $wpdb;
		$ledger = Wpz_Cr_Install::ledger_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own ledger table.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(amount),0) FROM %i WHERE idempotency_key LIKE %s AND status <> %s", $ledger, $wpdb->esc_like( $prefix ) . '%', Wpz_Cr_Ledger::STATUS_HISTORY ) );
	}

	/** Queue the next background batch (once). */
	private static function queue_step(): void {
		if ( ! function_exists( 'as_enqueue_async_action' ) || ! function_exists( 'as_get_scheduled_actions' ) ) {
			return;
		}
		// Pending only: the step running now is "scheduled" too, and must not stop the next one.
		$pending = as_get_scheduled_actions(
			array(
				'hook'     => self::HOOK_STEP,
				'group'    => Wpz_Cr_Earn::AS_GROUP,
				'status'   => ActionScheduler_Store::STATUS_PENDING,
				'per_page' => 1,
			),
			'ids'
		);
		if ( ! $pending ) {
			as_enqueue_async_action( self::HOOK_STEP, array(), Wpz_Cr_Earn::AS_GROUP );
		}
	}

	/** Start a confirmed preview: the first batch now, the rest in the background. */
	public static function start(): ?array {
		$job = self::job();
		if ( ! $job || 'preview' !== $job['status'] ) {
			return $job;
		}
		$job['status'] = 'running';
		update_option( self::OPTION_JOB, $job, false );
		// Queued before the first batch runs: if this request dies half way,
		// the background picks the import up where it stopped.
		self::queue_step();
		$job = self::step( $job );
		return $job;
	}

	public static function background_step(): void {
		$job = self::job();
		if ( ! $job || 'running' !== $job['status'] ) {
			return;
		}
		// A batch that dies (fatal, timeout, kill) leaves the job running with
		// no step queued. Queue the next one first, so it carries on; if the
		// same batch fails three times in a row, stop and say so.
		$at = (int) $job['done'] . ':' . ( $job['phase'] ?? '' );
		if ( ( $job['retry_at'] ?? '' ) === $at ) {
			$job['retries'] = (int) ( $job['retries'] ?? 0 ) + 1;
		} else {
			$job['retry_at'] = $at;
			$job['retries']  = 0;
		}
		if ( $job['retries'] >= 3 ) {
			$job['status'] = 'failed';
			self::save_job( $job );
			return;
		}
		update_option( self::OPTION_JOB, $job, false );
		self::queue_step();
		$job = self::step( $job );
		if ( 'running' !== $job['status'] && function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK_STEP, array(), Wpz_Cr_Earn::AS_GROUP );
		}
	}

	/**
	 * Take back everything one file added, for a rehearsal or a mistake.
	 * Refused when a customer has spent cashback since, because their
	 * balance could then go below zero.
	 *
	 * @return array|WP_Error rows, users.
	 */
	public static function undo( string $id ) {
		$id = preg_replace( '/[^a-f0-9]/', '', strtolower( $id ) );
		if ( 12 !== strlen( $id ) ) {
			return new WP_Error( 'wpz_cr_import_id', __( 'Give the 12-character import id.', 'zealot-cashback-rewards-for-woocommerce' ) );
		}
		$r = self::undo_keys( self::KEY_PREFIX . $id . ':' );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		if ( ! $r['rows'] ) {
			return new WP_Error( 'wpz_cr_import_none', __( 'Nothing was imported with that id.', 'zealot-cashback-rewards-for-woocommerce' ) );
		}
		$job = self::job();
		if ( $job && $job['id'] === $id ) {
			delete_option( self::OPTION_JOB );
		}
		return $r;
	}

	/**
	 * Delete every ledger row whose key starts with $prefix and rebuild those
	 * customers' balances. Refused when one of them has spent since.
	 *
	 * @return array|WP_Error rows, users.
	 */
	private static function undo_keys( string $prefix ) {
		global $wpdb;
		$job = self::job();
		if ( $job && 'running' === $job['status'] ) {
			return new WP_Error( 'wpz_cr_import_busy', __( 'An import is still running. Wait for it to finish, or cancel it, then undo.', 'zealot-cashback-rewards-for-woocommerce' ) );
		}
		$ledger = Wpz_Cr_Install::ledger_table();
		$like   = $wpdb->esc_like( $prefix ) . '%';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own ledger table.
		$users = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT user_id FROM %i WHERE idempotency_key LIKE %s", $ledger, $like ) ) );
		if ( ! $users ) {
			return array(
				'rows'  => 0,
				'users' => 0,
			);
		}
		// Copied history lines keep their old dates: only rows that count decide "spent since".
		$first = $wpdb->get_var( $wpdb->prepare( "SELECT MIN(created_at) FROM %i WHERE idempotency_key LIKE %s AND status <> %s", $ledger, $like, Wpz_Cr_Ledger::STATUS_HISTORY ) );
		$placeholders = implode( ', ', array_fill( 0, count( $users ), '%d' ) );
		$spent        = $first ? (int) $wpdb->get_var(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the values are passed as one array.
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $placeholders is only placeholders, one per value.
				"SELECT COUNT(*) FROM %i WHERE user_id IN ( $placeholders ) AND type = 'spend' AND status <> %s AND created_at >= %s",
				array_merge( array( $ledger ), $users, array( Wpz_Cr_Ledger::STATUS_HISTORY, $first ) )
			)
		) : 0;
		if ( $spent ) {
			return new WP_Error( 'wpz_cr_import_spent', __( 'Customers have spent cashback since this import, so it cannot be taken back. Adjust their balances one by one instead.', 'zealot-cashback-rewards-for-woocommerce' ) );
		}
		// Delete exactly the rows read here, and rebuild exactly their owners:
		// a row written meanwhile is left for a later undo, never orphaned.
		$found = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, user_id FROM %i WHERE idempotency_key LIKE %s", $ledger, $like ) );
		$ids   = array_map( 'intval', wp_list_pluck( $found, 'id' ) );
		$users = array_values( array_unique( array_map( 'intval', wp_list_pluck( $found, 'user_id' ) ) ) );
		$rows  = 0;
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$placeholders = implode( ', ', array_fill( 0, count( $chunk ), '%d' ) );
			$rows        += (int) $wpdb->query(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the values are passed as one array.
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $placeholders is only placeholders, one per value.
					"DELETE FROM %i WHERE id IN ( $placeholders )",
					array_merge( array( $ledger ), $chunk )
				)
			);
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( function_exists( 'as_unschedule_action' ) ) {
			foreach ( $ids as $entry ) {
				as_unschedule_action( Wpz_Cr_Earn::HOOK_RELEASE, array( 'entry_id' => $entry ), Wpz_Cr_Earn::AS_GROUP );
			}
		}
		foreach ( $users as $uid ) {
			Wpz_Cr_Ledger::rebuild_balance( $uid );
		}
		return array(
			'rows'  => $rows,
			'users' => count( $users ),
		);
	}

	/* ------------------------------------------------- converting numbers */

	/**
	 * A plain decimal string ("12.5", "-3", "0.000125") as an integer scaled by
	 * 10^$scale, rounded half up. Null when it is not a plain number.
	 */
	public static function scaled( string $num, int $scale = self::SCALE ): ?int {
		$num = trim( $num );
		if ( ! preg_match( '/^(-?)(\d*)(?:\.(\d*))?$/', $num, $m ) ) {
			return null;
		}
		$int  = $m[2];
		$frac = $m[3] ?? '';
		if ( '' === $int && '' === $frac ) {
			return null;
		}
		$int = ltrim( $int, '0' );
		if ( strlen( $int ) + $scale > 18 ) {
			return null; // Too large to hold exactly.
		}
		$value = (int) ( ( '' === $int ? '0' : $int ) . str_pad( substr( $frac, 0, $scale ), $scale, '0' ) );
		$next  = substr( $frac, $scale, 1 );
		if ( '' !== $next && (int) $next >= 5 ) {
			++$value;
		}
		return '-' === $m[1] ? -$value : $value;
	}

	/**
	 * A source amount in minor units of the store currency.
	 *
	 * Money is read at the store's decimals. Points use the rate in $options
	 * (rate_points scaled by 10^SCALE, rate_money in minor units) and are
	 * rounded once, to the nearest minor unit. Null when the amount is not a
	 * number or too large; negative amounts stay negative for the caller.
	 */
	public static function convert( string $amount, string $unit, array $options, int $decimals ): ?int {
		if ( Wpz_Cr_Import_Source::POINTS !== $unit ) {
			return self::scaled( '' === trim( $amount ) ? '0' : $amount, $decimals );
		}
		$points = self::scaled( '' === trim( $amount ) ? '0' : $amount );
		$per    = (int) ( $options['rate_points'] ?? 0 );
		$money  = (int) ( $options['rate_money'] ?? 0 );
		if ( null === $points || $per <= 0 || $money <= 0 ) {
			return null;
		}
		$abs = abs( $points );
		if ( $abs > intdiv( PHP_INT_MAX, $money ) ) {
			return null;
		}
		$minor = Wpz_Cr_Money::div_round( $abs * $money, $per );
		return $points < 0 ? -$minor : $minor;
	}

	/* --------------------------------------------------- plugin sources */

	/**
	 * Every registered source, by slug.
	 *
	 * @return array<string, Wpz_Cr_Import_Source>
	 */
	public static function sources(): array {
		$out = array();
		$built_in = array( new Wpz_Cr_Source_Terawallet(), new Wpz_Cr_Source_Advanced_Coupons(), new Wpz_Cr_Source_Wp_Swings(), new Wpz_Cr_Source_Wployalty(), new Wpz_Cr_Source_Mycred(), new Wpz_Cr_Source_Gamipress(), new Wpz_Cr_Source_Yith(), new Wpz_Cr_Source_Myrewards() );
		foreach ( (array) apply_filters( 'wpz_cr_import_sources', $built_in ) as $source ) {
			if ( $source instanceof Wpz_Cr_Import_Source ) {
				$slug = sanitize_key( $source->slug() );
				if ( '' !== $slug && self::RULE_ID !== $slug && ! isset( $out[ $slug ] ) ) {
					$out[ $slug ] = $source;
				}
			}
		}
		return $out;
	}

	/**
	 * Orders that have any of the $find meta keys set, after order id $after,
	 * with the values of $find and $also: for sources that recognise
	 * rewarded orders by order meta. A key containing % is a LIKE pattern
	 * (for plugins that put the order id in the key name); every matching
	 * key is returned. Works with and without HPOS.
	 *
	 * @return array<int, array<string, string>> order id => meta key => value.
	 */
	public static function orders_with_meta( array $find, array $also, int $after, int $limit ): array {
		global $wpdb;
		$hpos  = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		$table = $hpos ? $wpdb->prefix . 'wc_orders_meta' : $wpdb->postmeta;
		$col   = $hpos ? 'order_id' : 'post_id';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- WooCommerce's order meta table, read once per import batch.
		$ids   = array();
		// One fixed query per key, so nothing but placeholders goes into the SQL.
		foreach ( array_unique( $find ) as $key ) {
			if ( false !== strpos( $key, '%' ) ) {
				$found = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT %i FROM %i WHERE meta_key LIKE %s AND meta_value <> '' AND %i > %d ORDER BY %i LIMIT %d", $col, $table, $key, $col, $after, $col, $limit ) );
			} else {
				$found = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT %i FROM %i WHERE meta_key = %s AND meta_value <> '' AND %i > %d ORDER BY %i LIMIT %d", $col, $table, $key, $col, $after, $col, $limit ) );
			}
			$ids = array_merge( $ids, array_map( 'intval', (array) $found ) );
		}
		$ids = array_values( array_unique( $ids ) );
		sort( $ids );
		$ids = array_slice( $ids, 0, $limit );
		if ( ! $ids ) {
			return array();
		}
		// The values, read for the id range of this batch and kept only for its orders.
		$first = $ids[0];
		$last  = $ids[ count( $ids ) - 1 ];
		$out   = array_fill_keys( $ids, array() );
		foreach ( array_unique( array_merge( $find, $also ) ) as $key ) {
			if ( false !== strpos( $key, '%' ) ) {
				$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT %i AS id, meta_key, meta_value FROM %i WHERE meta_key LIKE %s AND %i BETWEEN %d AND %d', $col, $table, $key, $col, $first, $last ), ARRAY_A );
			} else {
				$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT %i AS id, meta_key, meta_value FROM %i WHERE meta_key = %s AND %i BETWEEN %d AND %d', $col, $table, $key, $col, $first, $last ), ARRAY_A );
			}
			foreach ( (array) $rows as $r ) {
				if ( isset( $out[ (int) $r['id'] ] ) ) {
					$out[ (int) $r['id'] ][ $r['meta_key'] ] = (string) $r['meta_value'];
				}
			}
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return $out;
	}

	public static function source( string $slug ): ?Wpz_Cr_Import_Source {
		return self::sources()[ $slug ] ?? null;
	}

	/**
	 * Sources whose data is on this site.
	 *
	 * @return array<string, Wpz_Cr_Import_Source>
	 */
	public static function detected_sources(): array {
		return array_filter(
			self::sources(),
			static function ( Wpz_Cr_Import_Source $s ): bool {
				return $s->detect();
			}
		);
	}

	public static function is_source_job( array $job ): bool {
		return ! empty( $job['source'] ) && self::RULE_ID !== $job['source'];
	}

	/** Has a preview anything to write? */
	public static function has_work( array $job ): bool {
		if ( self::is_source_job( $job ) ) {
			return ( (int) $job['totals']['customers'] + (int) $job['totals']['orders'] ) > 0;
		}
		return (bool) $job['rows'];
	}

	/** Customers an import covers (the whole job, not only the rows kept for the preview). */
	public static function job_customers( array $job ): int {
		return self::is_source_job( $job ) ? (int) $job['totals']['customers'] : count( $job['rows'] );
	}

	/**
	 * Check the options a store chose (point type, rate) against the source.
	 *
	 * @param array $raw type, rate_points ("100"), rate_money ("1.00"); empty means the source's own.
	 * @return array|WP_Error type, rate_points (scaled), rate_money (minor units).
	 */
	public static function source_options( Wpz_Cr_Import_Source $source, array $raw ) {
		$options = array();
		$types   = $source->point_types();
		if ( $types ) {
			$type            = sanitize_key( (string) ( $raw['type'] ?? '' ) );
			$options['type'] = isset( $types[ $type ] ) ? $type : (string) array_key_first( $types );
		}
		if ( Wpz_Cr_Import_Source::POINTS === $source->unit() ) {
			$default = $source->default_rate( $options );
			$points  = trim( (string) ( $raw['rate_points'] ?? '' ) );
			$money   = trim( (string) ( $raw['rate_money'] ?? '' ) );
			$points  = '' !== $points ? $points : (string) ( $default['points'] ?? '' );
			$money   = '' !== $money ? $money : (string) ( $default['money'] ?? '' );
			$per     = self::scaled( str_replace( ',', '.', $points ) );
			$minor   = Wpz_Cr_Money::parse( $money, wc_get_price_decimals(), wc_get_price_decimal_separator(), wc_get_price_thousand_separator() );
			if ( null === $per || $per <= 0 || null === $minor || $minor <= 0 ) {
				return new WP_Error( 'wpz_cr_import_rate', __( 'Enter what the points are worth, for example 100 points = 1.00.', 'zealot-cashback-rewards-for-woocommerce' ) );
			}
			$options['rate_points'] = $per;
			$options['rate_money']  = $minor;
		}
		return $options;
	}

	/** "100 points = $1.00", for previews and the command line. */
	public static function rate_text( array $options ): string {
		if ( empty( $options['rate_points'] ) ) {
			return '';
		}
		$points = rtrim( rtrim( number_format( $options['rate_points'] / ( 10 ** self::SCALE ), self::SCALE, '.', '' ), '0' ), '.' );
		/* translators: 1: number of points, 2: amount of money */
		return sprintf( _n( '%1$s point = %2$s', '%1$s points = %2$s', '1' === $points ? 1 : 2, 'zealot-cashback-rewards-for-woocommerce' ), $points, Wpz_Cr_Redeem::plain_price( (int) $options['rate_money'] ) );
	}

	/**
	 * Read a source without writing anything: the same checks the import makes.
	 *
	 * @return array|WP_Error A preview job; rows holds the first SAMPLE customers only.
	 */
	public static function prepare_source( string $slug, array $raw = array() ) {
		$source = self::source( $slug );
		if ( ! $source ) {
			return new WP_Error( 'wpz_cr_import_source', __( 'That import source is not available.', 'zealot-cashback-rewards-for-woocommerce' ) );
		}
		if ( ! $source->detect() ) {
			/* translators: %s: plugin name */
			return new WP_Error( 'wpz_cr_import_source', sprintf( __( 'No data from %s was found on this site.', 'zealot-cashback-rewards-for-woocommerce' ), $source->label() ) );
		}
		$options = self::source_options( $source, $raw );
		if ( is_wp_error( $options ) ) {
			return $options;
		}

		$sample   = array();
		$problems = array();
		$seen     = array();
		$totals   = array( 'customers' => 0, 'available' => 0, 'pending' => 0, 'already' => 0, 'skipped' => 0, 'orders' => 0 );
		$after    = 0;
		do {
			$batch = $source->balances( $options, $after, 500 );
			$moved = false;
			foreach ( $batch as $r ) {
				if ( (int) $r['cursor'] > $after ) {
					$after = (int) $r['cursor'];
					$moved = true;
				}
				$res = self::source_row( $source, $options, $r, $seen );
				if ( isset( $res['already'] ) ) {
					++$totals['already'];
				} elseif ( isset( $res['problem'] ) ) {
					++$totals['skipped'];
					if ( count( $problems ) < self::MAX_PROBLEMS ) {
						$problems[] = $res['problem'];
					}
				} else {
					++$totals['customers'];
					$totals['available'] += $res['row']['available'];
					$totals['pending']   += $res['row']['pending'];
					if ( count( $sample ) < self::SAMPLE ) {
						$sample[] = $res['row'];
					}
				}
			}
			if ( function_exists( 'wp_cache_flush_runtime' ) ) {
				wp_cache_flush_runtime();
			}
		} while ( 500 === count( $batch ) && $moved );

		$after = 0;
		do {
			$batch = $source->rewarded_orders( $options, $after, 500 );
			$moved = false;
			foreach ( $batch as $o ) {
				if ( (int) $o['cursor'] > $after ) {
					$after = (int) $o['cursor'];
					$moved = true;
				}
				if ( self::can_mark( (int) $o['order_id'] ) ) {
					++$totals['orders'];
				}
			}
			if ( function_exists( 'wp_cache_flush_runtime' ) ) {
				wp_cache_flush_runtime();
			}
		} while ( 500 === count( $batch ) && $moved );

		return array(
			'id'       => $slug,
			'source'   => $slug,
			'file'     => $source->label(),
			'options'  => $options,
			'notes'    => array_map( 'sanitize_text_field', $source->notes( $options ) ),
			'rows'     => $sample,
			'problems' => $problems,
			'totals'   => $totals,
			'phase'    => 'balances',
			'cursor'   => 0,
			'marked'   => 0,
			'history'  => 0,
		);
	}

	/**
	 * Check one source row.
	 *
	 * @return array row (ready to write), problem (string: who and why) or already.
	 */
	private static function source_row( Wpz_Cr_Import_Source $source, array $options, array $r, array &$seen ): array {
		$email = (string) ( $r['email'] ?? '' );
		$uid   = (int) ( $r['user_id'] ?? 0 );
		/* translators: %d: user id */
		$who  = '' !== $email ? $email : sprintf( __( 'User %d', 'zealot-cashback-rewards-for-woocommerce' ), $uid );
		$fail = static function ( string $why ) use ( &$who ): array {
			/* translators: 1: customer email or id, 2: reason */
			return array( 'problem' => sprintf( __( '%1$s: %2$s', 'zealot-cashback-rewards-for-woocommerce' ), $who, $why ) );
		};
		$user = $uid ? get_userdata( $uid ) : false;
		if ( ! $user && is_email( $email ) ) {
			$user = get_user_by( 'email', $email );
		}
		if ( $user ) {
			$who = (string) $user->user_email;
		}
		if ( ! empty( $r['already'] ) ) {
			return array( 'already' => true );
		}
		if ( ! empty( $r['skip'] ) ) {
			return $fail( (string) $r['skip'] );
		}
		if ( ! $user ) {
			return $fail( __( 'No customer account found.', 'zealot-cashback-rewards-for-woocommerce' ) );
		}
		if ( isset( $seen[ $user->ID ] ) ) {
			return $fail( __( 'Listed twice; only the first balance is imported.', 'zealot-cashback-rewards-for-woocommerce' ) );
		}
		$seen[ $user->ID ] = true;

		$decimals  = wc_get_price_decimals();
		$available = self::convert( (string) ( $r['amount'] ?? '0' ), $source->unit(), $options, $decimals );
		$pending   = self::convert( (string) ( $r['pending'] ?? '0' ), $source->unit(), $options, $decimals );
		if ( null === $available || null === $pending ) {
			return $fail( __( 'The balance is not a number we can read.', 'zealot-cashback-rewards-for-woocommerce' ) );
		}
		if ( $available < 0 || $pending < 0 ) {
			return $fail( __( 'The balance is below zero.', 'zealot-cashback-rewards-for-woocommerce' ) );
		}
		if ( 0 === $available && 0 === $pending ) {
			return $fail( __( 'Nothing to add (the balance is zero, or worth less than the smallest coin).', 'zealot-cashback-rewards-for-woocommerce' ) );
		}

		$available_at = '';
		if ( $pending ) {
			$at = (string) ( $r['available_at'] ?? '' );
			$ts = '' !== $at ? (int) strtotime( $at . ' UTC' ) : time() + (int) Wpz_Cr_Settings::get()['window_days'] * DAY_IN_SECONDS;
			if ( $ts <= time() ) {
				$available += $pending;
				$pending    = 0;
			} else {
				$available_at = gmdate( 'Y-m-d H:i:s', $ts );
			}
		}

		$key = self::source_key_base( $source, $options ) . ':' . $user->ID;
		if ( Wpz_Cr_Ledger::find_id_by_key( $key . ':a' ) || Wpz_Cr_Ledger::find_id_by_key( $key . ':p' ) ) {
			return array( 'already' => true );
		}
		return array(
			'row' => array(
				'line'         => 0,
				'user_id'      => (int) $user->ID,
				'email'        => (string) $user->user_email,
				'available'    => $available,
				'pending'      => $pending,
				'available_at' => $available_at,
				/* translators: %s: plugin name */
				'note'         => sprintf( __( 'Carried over from %s', 'zealot-cashback-rewards-for-woocommerce' ), $source->label() ),
			),
		);
	}

	/**
	 * Start of a source's balance keys. A source with several point types
	 * (myCred, GamiPress) imports one type at a time, so every type but the
	 * first carries its own key: a customer who holds two types gets both.
	 * The first type keeps the plain key, as earlier imports wrote it.
	 */
	private static function source_key_base( Wpz_Cr_Import_Source $source, array $options ): string {
		$base  = 'import:' . $source->slug();
		$types = $source->point_types();
		$type  = sanitize_key( (string) ( $options['type'] ?? '' ) );
		if ( count( $types ) > 1 && '' !== $type && (string) array_key_first( $types ) !== $type ) {
			$base .= ':t-' . substr( $type, 0, 40 );
		}
		return $base;
	}

	/** One batch of a plugin source's import: balances first, then rewarded orders. */
	private static function step_source( array $job ): array {
		$source = self::source( (string) $job['source'] );
		if ( ! $source ) {
			$job['status'] = 'failed';
			return self::save_job( $job );
		}
		$options = (array) $job['options'];
		if ( 'balances' === $job['phase'] ) {
			$batch = $source->balances( $options, (int) $job['cursor'], self::BATCH );
			$seen  = array();
			$moved = false;
			foreach ( $batch as $r ) {
				if ( (int) $r['cursor'] > (int) $job['cursor'] ) {
					$job['cursor'] = (int) $r['cursor'];
					$moved         = true;
				}
				$res = self::source_row( $source, $options, $r, $seen );
				if ( isset( $res['row'] ) ) {
					$written = self::write_entries( self::source_key_base( $source, $options ), $res['row'], $source->slug() );
					if ( $written ) {
						$job['written'] += $written;
						++$job['done'];
					}
				}
			}
			if ( count( $batch ) < self::BATCH || ! $moved ) {
				$job['phase']  = 'history';
				$job['cursor'] = 0;
			}
		} elseif ( 'history' === $job['phase'] ) {
			$batch = $source->history( $options, (int) $job['cursor'], self::BATCH );
			$moved = false;
			foreach ( $batch as $h ) {
				if ( (int) $h['cursor'] > (int) $job['cursor'] ) {
					$job['cursor'] = (int) $h['cursor'];
					$moved         = true;
				}
				if ( self::write_history( $source, $options, $h ) ) {
					$job['history'] = (int) ( $job['history'] ?? 0 ) + 1;
				}
			}
			if ( count( $batch ) < self::BATCH || ! $moved ) {
				$job['phase']  = 'orders';
				$job['cursor'] = 0;
			}
		} else {
			$batch = $source->rewarded_orders( $options, (int) $job['cursor'], self::BATCH );
			$moved = false;
			foreach ( $batch as $o ) {
				if ( (int) $o['cursor'] > (int) $job['cursor'] ) {
					$job['cursor'] = (int) $o['cursor'];
					$moved         = true;
				}
				$minor = null === ( $o['amount'] ?? null ) ? 0 : (int) self::convert( (string) $o['amount'], $source->unit(), $options, wc_get_price_decimals() );
				if ( self::mark_order( $source->slug(), (int) $o['order_id'], max( 0, $minor ), ! empty( $o['frozen'] ) ) ) {
					++$job['marked'];
				}
			}
			if ( count( $batch ) < self::BATCH || ! $moved ) {
				$job['status']   = 'done';
				$job['finished'] = time();
			}
		}
		if ( 'done' !== $job['status'] ) {
			$job['status'] = 'running';
		}
		$job = self::save_job( $job );
		if ( function_exists( 'wp_cache_flush_runtime' ) ) {
			wp_cache_flush_runtime();
		}
		return $job;
	}

	/** Copy one past movement as a line customers see but that never counts. True when written now. */
	private static function write_history( Wpz_Cr_Import_Source $source, array $options, array $h ): bool {
		$uid = (int) ( $h['user_id'] ?? 0 );
		if ( ! $uid || ! get_userdata( $uid ) ) {
			return false;
		}
		$key = 'import:' . $source->slug() . ':h:' . (int) $h['cursor'];
		if ( Wpz_Cr_Ledger::find_id_by_key( $key ) ) {
			return false;
		}
		$decimals = wc_get_price_decimals();
		$amount   = self::convert( (string) ( $h['amount'] ?? '0' ), $source->unit(), $options, $decimals );
		if ( ! $amount ) {
			return false;
		}
		$after = isset( $h['balance_after'] ) ? self::convert( (string) $h['balance_after'], $source->unit(), $options, $decimals ) : null;
		$at    = (string) ( $h['created_at'] ?? '' );
		return (bool) Wpz_Cr_Ledger::insert_history(
			array(
				'user_id'         => $uid,
				'amount'          => $amount,
				'balance_after'   => $after,
				'type'            => (string) ( $h['type'] ?? 'adjust' ),
				'order_id'        => (int) ( $h['order_id'] ?? 0 ),
				'rule_id'         => $source->slug(),
				'note'            => (string) ( $h['note'] ?? '' ),
				'created_at'      => preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $at ) ? $at : current_time( 'mysql', true ),
				'idempotency_key' => $key,
			)
		);
	}

	/**
	 * A rate for default_rate() from what ONE point is worth ("0.005"), in
	 * the smallest whole number of points (1, 10, 100...) whose value the
	 * store currency can show exactly: 0.005 becomes 10 points = 0.05. The
	 * money part uses the store's decimal separator. Null when not above zero.
	 *
	 * @return array{points: string, money: string}|null
	 */
	public static function rate_for_point_value( string $value ): ?array {
		$micro    = self::scaled( str_replace( ',', '.', trim( $value ) ) );
		$decimals = min( self::SCALE, wc_get_price_decimals() );
		if ( null === $micro || $micro <= 0 ) {
			return null;
		}
		$unit = 10 ** ( self::SCALE - $decimals );
		for ( $k = 0; $k < self::SCALE; $k++ ) {
			if ( 0 === ( $micro * ( 10 ** $k ) ) % $unit ) {
				break;
			}
		}
		$minor = Wpz_Cr_Money::div_round( $micro * ( 10 ** $k ), $unit );
		if ( $minor <= 0 ) {
			return null;
		}
		return array(
			'points' => (string) ( 10 ** $k ),
			'money'  => str_replace( '.', wc_get_price_decimal_separator(), Wpz_Cr_Money::to_decimal( $minor, $decimals ) ),
		);
	}

	/**
	 * Mark an order the previous program already rewarded, so it never earns
	 * here too, with what it earned there (minor units, 0 when unknown) so a
	 * later refund takes back the right share. Orders that already earned
	 * here are left alone. $frozen: the previous program already settled
	 * refunds on it, so later refunds leave its cashback alone.
	 */
	public static function mark_order( string $slug, int $order_id, int $minor, bool $frozen = false ): bool {
		$order = self::can_mark( $order_id );
		if ( ! $order ) {
			return false;
		}
		$order->update_meta_data( Wpz_Cr_Refunds::META_IMPORTED, $slug );
		$order->update_meta_data( Wpz_Cr_Earn::META_EARNED, (string) $minor );
		$order->update_meta_data( self::META_ORDER_SOURCE, $slug );
		// What the old program earned is what it left after the refunds made so
		// far (it took its share back itself). Later refunds take back only
		// their own share; a cancelled or fully refunded order is settled.
		list( $refunded, $paid ) = Wpz_Cr_Refunds::refund_ratio( $order );
		if ( $order->has_status( Wpz_Cr_Refunds::NO_EARN_STATUSES ) || ( $paid > 0 && $refunded >= $paid ) ) {
			$frozen = true;
		} elseif ( $refunded > 0 ) {
			$order->update_meta_data( Wpz_Cr_Refunds::META_IMPORT_REFUNDED, $refunded );
		}
		if ( $frozen ) {
			$order->update_meta_data( Wpz_Cr_Refunds::META_IMPORTED_FROZEN, 1 );
		}
		$order->save_meta_data();
		return true;
	}

	/** The order, when it exists and has earned nothing here yet (so it can be marked); else null. */
	private static function can_mark( int $order_id ): ?WC_Order {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || $order instanceof WC_Order_Refund ) {
			return null;
		}
		return '' === (string) $order->get_meta( Wpz_Cr_Earn::META_EARNED ) ? $order : null;
	}

	/**
	 * Take back a plugin source's import: its ledger rows and its order marks.
	 *
	 * @return array|WP_Error rows, users, orders.
	 */
	public static function undo_source( string $slug ) {
		$slug = sanitize_key( $slug );
		if ( '' === $slug || self::RULE_ID === $slug ) {
			return new WP_Error( 'wpz_cr_import_source', __( 'That import source is not available.', 'zealot-cashback-rewards-for-woocommerce' ) );
		}
		$r = self::undo_keys( 'import:' . $slug . ':' );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$r['orders'] = 0;
		$rebuild     = array();
		// Read the marks straight from the order meta table (HPOS or posts):
		// wc_get_orders() ignores meta_query on the posts store and would
		// return every order. A rising id cursor means it always ends.
		$after = 0;
		do {
			$found = self::orders_with_meta( array( self::META_ORDER_SOURCE ), array(), $after, 200 );
			foreach ( $found as $id => $meta ) {
				$after = max( $after, (int) $id );
				if ( ( $meta[ self::META_ORDER_SOURCE ] ?? '' ) !== $slug ) {
					continue;
				}
				$order = wc_get_order( $id );
				if ( ! $order ) {
					continue;
				}
				// A marked order earned nothing here itself, so any reversal on it
				// (a refund since the import) came from the import: take it back too.
				$rebuild = array_merge( $rebuild, self::delete_reversals( (int) $id ) );
				$order->delete_meta_data( '_wpz_cr_unrecovered' );
				$order->delete_meta_data( self::META_ORDER_SOURCE );
				$order->delete_meta_data( Wpz_Cr_Refunds::META_IMPORTED );
				$order->delete_meta_data( Wpz_Cr_Refunds::META_IMPORTED_FROZEN );
				$order->delete_meta_data( Wpz_Cr_Earn::META_EARNED );
				$order->delete_meta_data( Wpz_Cr_Earn::META_EARN_BASE );
				$order->delete_meta_data( Wpz_Cr_Refunds::META_IMPORT_REFUNDED );
				$order->save_meta_data();
				++$r['orders'];
			}
		} while ( count( $found ) === 200 );
		foreach ( array_unique( $rebuild ) as $uid ) {
			Wpz_Cr_Ledger::rebuild_balance( (int) $uid );
		}
		if ( ! $r['rows'] && ! $r['orders'] ) {
			return new WP_Error( 'wpz_cr_import_none', __( 'Nothing was imported from that source.', 'zealot-cashback-rewards-for-woocommerce' ) );
		}
		$job = self::job();
		if ( $job && $job['id'] === $slug ) {
			delete_option( self::OPTION_JOB );
		}
		return $r;
	}

	/**
	 * Delete the refund reversals written on an order (not copied history).
	 *
	 * @return int[] The customers whose balance must be rebuilt.
	 */
	private static function delete_reversals( int $order_id ): array {
		global $wpdb;
		$ledger = Wpz_Cr_Install::ledger_table();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own ledger table.
		$users = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT user_id FROM %i WHERE order_id = %d AND type = 'earn_reversal' AND status <> %s", $ledger, $order_id, Wpz_Cr_Ledger::STATUS_HISTORY ) ) );
		if ( $users ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE order_id = %d AND type = 'earn_reversal' AND status <> %s", $ledger, $order_id, Wpz_Cr_Ledger::STATUS_HISTORY ) );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return $users;
	}

	/** A small example file in the format the importer reads. */
	public static function sample(): string {
		$d = static function ( int $minor ): string {
			return Wpz_Cr_Money::to_decimal( $minor, wc_get_price_decimals() );
		};
		return "email,balance,pending,available_on,note\n"
			. 'customer@example.com,' . $d( 1250 ) . ",,,Carried over from our old rewards program\n"
			. 'another@example.com,' . $d( 500 ) . ',' . $d( 300 ) . ',' . gmdate( 'Y-m-d', time() + 14 * DAY_IN_SECONDS ) . ",\n";
	}
}
