<?php
/**
 * The Import tab: pick another plugin's data found on the site, or upload a
 * CSV; check the preview; then import.
 */

defined( 'ABSPATH' ) || exit;

class Wpz_Cr_Import_Admin {

	const MAX_BYTES = 5242880; // 5 MB is far more than 20,000 rows.
	const SHOW_ROWS = 100;

	public static function init(): void {
		add_action( 'admin_post_wpz_cr_import_upload', array( __CLASS__, 'handle_upload' ) );
		add_action( 'admin_post_wpz_cr_import_source', array( __CLASS__, 'handle_source' ) );
		add_action( 'admin_post_wpz_cr_import_run', array( __CLASS__, 'handle_run' ) );
		add_action( 'admin_post_wpz_cr_import_cancel', array( __CLASS__, 'handle_cancel' ) );
		add_action( 'admin_post_wpz_cr_import_sample', array( __CLASS__, 'handle_sample' ) );
	}

	private static function url( string $msg = '' ): string {
		$args = array( 'tab' => 'import' );
		if ( '' !== $msg ) {
			$args['wpz_cr_import_msg'] = $msg;
		}
		return Wpz_Cr_Admin::page_url( $args );
	}

	private static function guard( string $action ): void {
		check_admin_referer( $action );
		if ( ! current_user_can( Wpz_Cr_Admin::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'zealot-cashback-rewards-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
	}

	private static function done( string $msg ): void {
		wp_safe_redirect( self::url( $msg ) );
		exit;
	}

	/* ------------------------------------------------------------ handlers */

	public static function handle_upload(): void {
		self::guard( 'wpz_cr_import_upload' );
		$job = Wpz_Cr_Import::job();
		if ( $job && 'running' === $job['status'] ) {
			self::done( 'busy' );
		}
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput, WordPress.Security.NonceVerification.Missing -- nonce checked in guard(); an uploaded file, checked below and only read, never moved or kept.
		$file = isset( $_FILES['wpz_cr_csv'] ) && is_array( $_FILES['wpz_cr_csv'] ) ? $_FILES['wpz_cr_csv'] : array();
		$err  = isset( $file['error'] ) ? (int) $file['error'] : UPLOAD_ERR_NO_FILE;
		$tmp  = isset( $file['tmp_name'] ) ? (string) $file['tmp_name'] : '';
		$name = isset( $file['name'] ) ? sanitize_file_name( wp_unslash( (string) $file['name'] ) ) : '';
		$size = isset( $file['size'] ) ? (int) $file['size'] : 0;
		// phpcs:enable WordPress.Security.ValidatedSanitizedInput, WordPress.Security.NonceVerification.Missing
		if ( UPLOAD_ERR_OK !== $err || '' === $tmp || ! is_uploaded_file( $tmp ) ) {
			self::done( 'nofile' );
		}
		if ( $size > self::MAX_BYTES ) {
			self::done( 'big' );
		}
		if ( ! in_array( strtolower( pathinfo( $name, PATHINFO_EXTENSION ) ), array( 'csv', 'txt' ), true ) ) {
			self::done( 'type' );
		}
		$text = file_get_contents( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading PHP's own temporary upload, a local file.
		if ( false === $text || '' === trim( $text ) ) {
			self::done( 'nofile' );
		}
		$prepared = Wpz_Cr_Import::prepare( $text, $name );
		if ( is_wp_error( $prepared ) ) {
			set_transient( 'wpz_cr_import_error_' . get_current_user_id(), $prepared->get_error_message(), 5 * MINUTE_IN_SECONDS );
			self::done( 'error' );
		}
		Wpz_Cr_Import::save_preview( $prepared );
		self::done( '' );
	}

	public static function handle_source(): void {
		self::guard( 'wpz_cr_import_source' );
		$job = Wpz_Cr_Import::job();
		if ( $job && 'running' === $job['status'] ) {
			self::done( 'busy' );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in guard().
		$slug = isset( $_POST['source'] ) ? sanitize_key( wp_unslash( $_POST['source'] ) ) : '';
		$raw  = array(
			'type'        => isset( $_POST['type'] ) ? sanitize_key( wp_unslash( $_POST['type'] ) ) : '',
			'rate_points' => isset( $_POST['rate_points'] ) ? sanitize_text_field( wp_unslash( $_POST['rate_points'] ) ) : '',
			'rate_money'  => isset( $_POST['rate_money'] ) ? sanitize_text_field( wp_unslash( $_POST['rate_money'] ) ) : '',
		);
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$prepared = Wpz_Cr_Import::prepare_source( $slug, $raw );
		if ( is_wp_error( $prepared ) ) {
			set_transient( 'wpz_cr_import_error_' . get_current_user_id(), $prepared->get_error_message(), 5 * MINUTE_IN_SECONDS );
			self::done( 'error' );
		}
		Wpz_Cr_Import::save_preview( $prepared );
		self::done( '' );
	}

	public static function handle_run(): void {
		self::guard( 'wpz_cr_import_run' );
		$job = Wpz_Cr_Import::job();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		$id = isset( $_POST['id'] ) ? sanitize_key( wp_unslash( $_POST['id'] ) ) : '';
		if ( ! $job || 'preview' !== $job['status'] || $id !== $job['id'] ) {
			self::done( 'stale' );
		}
		if ( ! Wpz_Cr_Import::has_work( $job ) ) {
			self::done( 'nothing' );
		}
		$source = Wpz_Cr_Import::is_source_job( $job ) ? Wpz_Cr_Import::source( (string) $job['source'] ) : null;
		if ( $source && $source->is_active() ) {
			self::done( 'active' );
		}
		Wpz_Cr_Import::start();
		self::done( '' );
	}

	public static function handle_cancel(): void {
		self::guard( 'wpz_cr_import_cancel' );
		// Also stops a running or stuck import: what it wrote stays, and can be undone.
		Wpz_Cr_Import::discard();
		self::done( '' );
	}

	public static function handle_sample(): void {
		self::guard( 'wpz_cr_import_sample' );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="cashback-import-sample.csv"' );
		echo Wpz_Cr_Import::sample(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a CSV download, not HTML.
		exit;
	}

	/* -------------------------------------------------------------- screen */

	private static function render_stop_button( string $label ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'wpz_cr_import_cancel' );
		echo '<input type="hidden" name="action" value="wpz_cr_import_cancel">';
		submit_button( $label, 'secondary', 'submit', false );
		echo '</form>';
	}

	public static function render(): void {
		self::render_message();
		$job = Wpz_Cr_Import::job();
		if ( $job && 'preview' === $job['status'] ) {
			self::render_preview( $job );
			return;
		}
		if ( $job && 'running' === $job['status'] ) {
			echo '<div class="notice notice-info inline"><p>';
			/* translators: 1: rows done, 2: rows in total */
			echo esc_html( sprintf( __( 'Importing: %1$s of %2$s customers done. It carries on in the background; reload this page to see how far it has got.', 'zealot-cashback-rewards-for-woocommerce' ), number_format_i18n( (int) $job['done'] ), number_format_i18n( Wpz_Cr_Import::job_customers( $job ) ) ) );
			if ( Wpz_Cr_Import::is_source_job( $job ) && 'history' === $job['phase'] ) {
				echo ' ' . esc_html__( 'Now copying its history.', 'zealot-cashback-rewards-for-woocommerce' );
			}
			if ( Wpz_Cr_Import::is_source_job( $job ) && 'orders' === $job['phase'] ) {
				echo ' ' . esc_html__( 'Now marking the orders it already rewarded.', 'zealot-cashback-rewards-for-woocommerce' );
			}
			echo '</p></div>';
			self::render_stop_button( __( 'Stop this import', 'zealot-cashback-rewards-for-woocommerce' ) );
			return;
		}
		if ( $job && 'failed' === $job['status'] ) {
			echo '<div class="notice notice-error inline"><p>';
			/* translators: %s: number of customers done */
			echo esc_html( sprintf( __( 'The import stopped after %s customers: the same batch failed three times. What was written so far stays; you can undo it from WP-CLI, or start again: rows already written are skipped.', 'zealot-cashback-rewards-for-woocommerce' ), number_format_i18n( (int) $job['done'] ) ) );
			echo '</p></div>';
			self::render_stop_button( __( 'Start another import', 'zealot-cashback-rewards-for-woocommerce' ) );
			return;
		}
		if ( $job && 'done' === $job['status'] ) {
			echo '<div class="notice notice-success inline"><p>';
			if ( Wpz_Cr_Import::is_source_job( $job ) ) {
				/* translators: 1: amount, 2: number of customers, 3: plugin name, 4: number of orders */
				echo esc_html( sprintf( _n( 'Imported %1$s for %2$s customer from %3$s, and marked %4$s orders it had already rewarded.', 'Imported %1$s for %2$s customers from %3$s, and marked %4$s orders it had already rewarded.', (int) $job['done'], 'zealot-cashback-rewards-for-woocommerce' ), Wpz_Cr_Redeem::plain_price( (int) $job['written'] ), number_format_i18n( (int) $job['done'] ), $job['file'], number_format_i18n( (int) $job['marked'] ) ) );
			} else {
				/* translators: 1: amount, 2: number of customers, 3: file name, 4: import id */
				echo esc_html( sprintf( _n( 'Imported %1$s for %2$s customer from %3$s (import id %4$s).', 'Imported %1$s for %2$s customers from %3$s (import id %4$s).', count( $job['rows'] ), 'zealot-cashback-rewards-for-woocommerce' ), Wpz_Cr_Redeem::plain_price( (int) $job['written'] ), number_format_i18n( count( $job['rows'] ) ), $job['file'], $job['id'] ) );
			}
			echo '</p></div>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'wpz_cr_import_cancel' );
			echo '<input type="hidden" name="action" value="wpz_cr_import_cancel">';
			submit_button( __( 'Start another import', 'zealot-cashback-rewards-for-woocommerce' ), 'secondary', 'submit', false );
			echo '</form>';
			return;
		}
		self::render_upload();
	}

	private static function render_message(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display-only flag set by our own redirect.
		$msg = isset( $_GET['wpz_cr_import_msg'] ) ? sanitize_key( wp_unslash( $_GET['wpz_cr_import_msg'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$map = array(
			'nofile'  => __( 'Choose a CSV file to upload.', 'zealot-cashback-rewards-for-woocommerce' ),
			'big'     => __( 'The file is larger than 5 MB. Split it into smaller files.', 'zealot-cashback-rewards-for-woocommerce' ),
			'type'    => __( 'The file must be a .csv or .txt file.', 'zealot-cashback-rewards-for-woocommerce' ),
			'busy'    => __( 'An import is still running. Wait for it to finish.', 'zealot-cashback-rewards-for-woocommerce' ),
			'stale'   => __( 'That preview is no longer current. Check the one below.', 'zealot-cashback-rewards-for-woocommerce' ),
			'nothing' => __( 'There is nothing to import.', 'zealot-cashback-rewards-for-woocommerce' ),
			'active'  => __( 'Deactivate the other plugin first, so it stops awarding and spending while its balances move here.', 'zealot-cashback-rewards-for-woocommerce' ),
		);
		$text = $map[ $msg ] ?? '';
		if ( 'error' === $msg ) {
			$text = (string) get_transient( 'wpz_cr_import_error_' . get_current_user_id() );
			delete_transient( 'wpz_cr_import_error_' . get_current_user_id() );
		}
		if ( '' !== $text ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( $text ) . '</p></div>';
		}
	}

	private static function render_upload(): void {
		self::render_sources();
		echo '<h2>' . esc_html__( 'Import balances from a CSV file', 'zealot-cashback-rewards-for-woocommerce' ) . '</h2>';
		echo '<p>' . esc_html__( 'Switching from another cashback, store credit or points program? Export your customers\' balances from it as a CSV file and add them here. You see a preview first; nothing changes until you confirm. No emails are sent.', 'zealot-cashback-rewards-for-woocommerce' ) . '</p>';
		echo '<table class="widefat striped" style="max-width:860px"><thead><tr><th>' . esc_html__( 'Column', 'zealot-cashback-rewards-for-woocommerce' ) . '</th><th>' . esc_html__( 'What goes in it', 'zealot-cashback-rewards-for-woocommerce' ) . '</th></tr></thead><tbody>';
		$cols = array(
			'email'        => __( 'Required: the customer\'s account email. Instead, a user_login or user_id column also works. Customers must already have an account; rows that match nobody are listed and skipped.', 'zealot-cashback-rewards-for-woocommerce' ),
			'balance'      => __( 'The amount to add as cashback they can spend now, in your store currency (12.50). Points must be converted to money first.', 'zealot-cashback-rewards-for-woocommerce' ),
			'pending'      => __( 'Optional: an amount still waiting for its return period.', 'zealot-cashback-rewards-for-woocommerce' ),
			'available_on' => __( 'Optional: the date the pending amount becomes available (YYYY-MM-DD). Empty means your return window from today.', 'zealot-cashback-rewards-for-woocommerce' ),
			'note'         => __( 'Optional: a note the customer sees in their cashback history.', 'zealot-cashback-rewards-for-woocommerce' ),
		);
		foreach ( $cols as $col => $text ) {
			echo '<tr><td><code>' . esc_html( $col ) . '</code></td><td>' . esc_html( $text ) . '</td></tr>';
		}
		echo '</tbody></table>';
		echo '<p class="description">' . esc_html__( 'Amounts are added to what customers already have. The same file cannot be imported twice.', 'zealot-cashback-rewards-for-woocommerce' ) . ' ';
		$sample = wp_nonce_url( admin_url( 'admin-post.php?action=wpz_cr_import_sample' ), 'wpz_cr_import_sample' );
		echo '<a href="' . esc_url( $sample ) . '">' . esc_html__( 'Download a sample file', 'zealot-cashback-rewards-for-woocommerce' ) . '</a></p>';

		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'wpz_cr_import_upload' );
		echo '<input type="hidden" name="action" value="wpz_cr_import_upload">';
		echo '<p><input type="file" name="wpz_cr_csv" accept=".csv,.txt,text/csv,text/plain" required></p>';
		submit_button( __( 'Upload and preview', 'zealot-cashback-rewards-for-woocommerce' ), 'primary', 'submit', false );
		echo '</form>';
	}

	/** Other plugins whose data is on this site, each with its options and a Preview button. */
	private static function render_sources(): void {
		$found = Wpz_Cr_Import::detected_sources();
		if ( ! $found ) {
			return;
		}
		echo '<h2>' . esc_html__( 'Import from another rewards plugin', 'zealot-cashback-rewards-for-woocommerce' ) . '</h2>';
		echo '<p>' . esc_html__( 'Data from these plugins is on this site. Each customer\'s balance can be carried over in one step, and orders they already rewarded are marked so they never earn twice. You see a preview first; nothing changes until you confirm. No emails are sent.', 'zealot-cashback-rewards-for-woocommerce' ) . '</p>';
		foreach ( $found as $slug => $source ) {
			// One card per point type, so each shows the rate that belongs to it.
			$types = $source->point_types();
			foreach ( $types ? array_keys( $types ) : array( '' ) as $type ) {
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="card" style="max-width:860px;margin-bottom:12px">';
				wp_nonce_field( 'wpz_cr_import_source' );
				echo '<input type="hidden" name="action" value="wpz_cr_import_source"><input type="hidden" name="source" value="' . esc_attr( $slug ) . '">';
				if ( '' !== $type ) {
					echo '<input type="hidden" name="type" value="' . esc_attr( $type ) . '">';
				}
				/* translators: 1: plugin name, 2: name of a point type */
				$heading = count( $types ) > 1 ? sprintf( __( '%1$s: %2$s', 'zealot-cashback-rewards-for-woocommerce' ), $source->label(), $types[ $type ] ) : $source->label();
				echo '<h3 style="margin-top:0">' . esc_html( $heading ) . '</h3>';
				if ( $source->is_active() ) {
					echo '<p class="description">' . esc_html__( 'Still active. You can preview now; deactivate it before importing.', 'zealot-cashback-rewards-for-woocommerce' ) . '</p>';
				}
				if ( Wpz_Cr_Import_Source::POINTS === $source->unit() ) {
					$rate = $source->default_rate( '' !== $type ? array( 'type' => $type ) : array() );
					echo '<p><label>' . esc_html__( 'What the points are worth:', 'zealot-cashback-rewards-for-woocommerce' ) . ' ';
					echo '<input type="text" name="rate_points" size="6" value="' . esc_attr( $rate['points'] ?? '' ) . '"> ' . esc_html__( 'points', 'zealot-cashback-rewards-for-woocommerce' ) . ' = ';
					echo '<input type="text" name="rate_money" size="6" value="' . esc_attr( $rate['money'] ?? '' ) . '"> ' . esc_html( get_woocommerce_currency_symbol() ) . '</label></p>';
					echo '<p class="description">' . esc_html( $rate ? __( 'Filled in from the plugin\'s own settings. Change it if your customers were told a different value.', 'zealot-cashback-rewards-for-woocommerce' ) : __( 'The plugin stores no money value for these points, so enter the one your customers were told.', 'zealot-cashback-rewards-for-woocommerce' ) ) . '</p>';
				}
				submit_button( __( 'Preview', 'zealot-cashback-rewards-for-woocommerce' ), 'primary', 'submit', false );
				echo '</form>';
			}
		}
	}

	private static function render_preview( array $job ): void {
		$t = $job['totals'];
		echo '<h2>' . esc_html__( 'Check the import', 'zealot-cashback-rewards-for-woocommerce' ) . '</h2>';
		echo '<p>';
		/* translators: 1: file name, 2: number of customers, 3: amount available now, 4: amount pending */
		echo esc_html( sprintf( __( '%1$s: %2$s customers, %3$s to spend now and %4$s pending. Nothing has been saved yet.', 'zealot-cashback-rewards-for-woocommerce' ), $job['file'], number_format_i18n( (int) $t['customers'] ), Wpz_Cr_Redeem::plain_price( (int) $t['available'] ), Wpz_Cr_Redeem::plain_price( (int) $t['pending'] ) ) );
		echo '</p>';
		$is_source = Wpz_Cr_Import::is_source_job( $job );
		$source    = $is_source ? Wpz_Cr_Import::source( (string) $job['source'] ) : null;
		if ( $is_source ) {
			echo '<ul style="list-style:disc;margin-left:20px">';
			if ( '' !== Wpz_Cr_Import::rate_text( (array) $job['options'] ) ) {
				/* translators: %s: a rate such as "100 points = $1.00" */
				echo '<li>' . esc_html( sprintf( __( 'Rate: %s, rounded once per customer to the nearest cent.', 'zealot-cashback-rewards-for-woocommerce' ), Wpz_Cr_Import::rate_text( (array) $job['options'] ) ) ) . '</li>';
			}
			/* translators: %s: number of orders */
			echo '<li>' . esc_html( sprintf( __( '%s orders it already rewarded will be marked, so they never earn cashback here too.', 'zealot-cashback-rewards-for-woocommerce' ), number_format_i18n( (int) $t['orders'] ) ) ) . '</li>';
			if ( (int) $t['already'] ) {
				/* translators: %s: number of customers */
				echo '<li>' . esc_html( sprintf( __( '%s customers were already imported from it and are left as they are.', 'zealot-cashback-rewards-for-woocommerce' ), number_format_i18n( (int) $t['already'] ) ) ) . '</li>';
			}
			foreach ( (array) $job['notes'] as $note ) {
				echo '<li>' . esc_html( $note ) . '</li>';
			}
			echo '</ul>';
			if ( $source && $source->is_active() ) {
				/* translators: %s: plugin name */
				echo '<div class="notice notice-warning inline"><p>' . esc_html( sprintf( __( '%s is still active. Deactivate it before importing, so it stops awarding and spending while its balances move here.', 'zealot-cashback-rewards-for-woocommerce' ), $job['file'] ) ) . '</p></div>';
			}
		}
		if ( $job['problems'] ) {
			echo '<div class="notice notice-warning inline"><p>';
			$skipped = $is_source ? (int) $t['skipped'] : count( $job['problems'] );
			/* translators: %s: number of rows */
			echo esc_html( sprintf( _n( '%s row will be skipped:', '%s rows will be skipped:', $skipped, 'zealot-cashback-rewards-for-woocommerce' ), number_format_i18n( $skipped ) ) );
			echo '</p><ul style="list-style:disc;margin-left:20px">';
			$n = 0;
			foreach ( $job['problems'] as $line => $text ) {
				if ( ++$n > 200 ) {
					echo '<li>' . esc_html__( 'and more.', 'zealot-cashback-rewards-for-woocommerce' ) . '</li>';
					break;
				}
				if ( $is_source ) {
					echo '<li>' . esc_html( $text ) . '</li>';
					continue;
				}
				/* translators: 1: line number, 2: problem */
				echo '<li>' . esc_html( sprintf( __( 'Line %1$d: %2$s', 'zealot-cashback-rewards-for-woocommerce' ), (int) $line, $text ) ) . '</li>';
			}
			echo '</ul></div>';
		}

		if ( $job['rows'] ) {
			echo '<table class="widefat striped"><thead><tr>';
			$heads = array( __( 'Customer', 'zealot-cashback-rewards-for-woocommerce' ), __( 'Has now', 'zealot-cashback-rewards-for-woocommerce' ), __( 'Add to spend now', 'zealot-cashback-rewards-for-woocommerce' ), __( 'Add as pending', 'zealot-cashback-rewards-for-woocommerce' ), __( 'Note', 'zealot-cashback-rewards-for-woocommerce' ) );
			if ( ! $is_source ) {
				array_unshift( $heads, __( 'Line', 'zealot-cashback-rewards-for-woocommerce' ) );
			}
			foreach ( $heads as $h ) {
				echo '<th>' . esc_html( $h ) . '</th>';
			}
			echo '</tr></thead><tbody>';
			foreach ( array_slice( $job['rows'], 0, self::SHOW_ROWS ) as $r ) {
				$b       = Wpz_Cr_Ledger::get_balance( (int) $r['user_id'] );
				$pending = $r['pending'] ? Wpz_Cr_Redeem::plain_price( (int) $r['pending'] ) . ' (' . Wpz_Cr_Plugin::date( $r['available_at'] ) . ')' : '';
				echo '<tr>' . ( $is_source ? '' : '<td>' . (int) $r['line'] . '</td>' ) . '<td><a href="' . esc_url( Wpz_Cr_Admin::customer_url( (int) $r['user_id'] ) ) . '">' . esc_html( $r['email'] ) . '</a></td>';
				echo '<td>' . esc_html( Wpz_Cr_Redeem::plain_price( (int) $b['available'] ) ) . '</td>';
				echo '<td>' . esc_html( $r['available'] ? Wpz_Cr_Redeem::plain_price( (int) $r['available'] ) : '' ) . '</td>';
				echo '<td>' . esc_html( $pending ) . '</td><td>' . esc_html( $r['note'] ) . '</td></tr>';
			}
			echo '</tbody></table>';
			if ( Wpz_Cr_Import::job_customers( $job ) > self::SHOW_ROWS ) {
				/* translators: %s: number of rows */
				echo '<p class="description">' . esc_html( sprintf( __( 'Showing the first 100 of %s customers.', 'zealot-cashback-rewards-for-woocommerce' ), number_format_i18n( Wpz_Cr_Import::job_customers( $job ) ) ) ) . '</p>';
			}
		}

		echo '<div style="display:flex;gap:8px;margin-top:16px">';
		if ( Wpz_Cr_Import::has_work( $job ) && ! ( $source && $source->is_active() ) ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'wpz_cr_import_run' );
			echo '<input type="hidden" name="action" value="wpz_cr_import_run"><input type="hidden" name="id" value="' . esc_attr( $job['id'] ) . '">';
			/* translators: %s: number of customers */
			submit_button( sprintf( _n( 'Import %s customer', 'Import %s customers', Wpz_Cr_Import::job_customers( $job ), 'zealot-cashback-rewards-for-woocommerce' ), number_format_i18n( Wpz_Cr_Import::job_customers( $job ) ) ), 'primary', 'submit', false );
			echo '</form>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'wpz_cr_import_cancel' );
		echo '<input type="hidden" name="action" value="wpz_cr_import_cancel">';
		submit_button( __( 'Cancel', 'zealot-cashback-rewards-for-woocommerce' ), 'secondary', 'submit', false );
		echo '</form></div>';
	}
}
