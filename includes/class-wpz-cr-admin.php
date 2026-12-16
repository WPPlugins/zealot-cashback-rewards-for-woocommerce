<?php
/**
 * Admin: one page under the WPZealot menu with Customers and Settings tabs,
 * a per-customer ledger view, and manual balance adjustments.
 */

defined( 'ABSPATH' ) || exit;

class Wpz_Cr_Admin {

	const SLUG       = 'zealot-cashback-rewards-for-woocommerce';
	const CAPABILITY = 'manage_woocommerce';
	const GROUP      = 'wpz_cr_settings_group';
	/** Pro add-on page. Empty until it exists: the Add-ons tab is hidden while empty (no dead links). */
	const ADDONS_URL = '';

	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_filter( 'wpzealot_registered_apps', array( __CLASS__, 'register_app' ) );
		add_action( 'admin_post_wpz_cr_adjust', array( __CLASS__, 'handle_adjust' ) );
		Wpz_Cr_Import_Admin::init();
		add_filter( 'option_page_capability_' . self::GROUP, array( __CLASS__, 'settings_capability' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( WPZ_CR_PLUGIN_FILE ), array( __CLASS__, 'action_links' ) );
		add_filter( 'user_row_actions', array( __CLASS__, 'user_row_action' ), 10, 2 );
		add_action( 'add_meta_boxes', array( __CLASS__, 'add_order_box' ), 30 );
	}

	/** "Cashback" box on the order edit screen (HPOS and legacy). */
	public static function add_order_box(): void {
		$screens = array( 'shop_order' );
		if ( function_exists( 'wc_get_page_screen_id' ) ) {
			$screens[] = wc_get_page_screen_id( 'shop-order' );
		}
		foreach ( array_unique( $screens ) as $screen ) {
			add_meta_box( 'wpz-cr-order', __( 'Cashback', 'zealot-cashback-rewards-for-woocommerce' ), array( __CLASS__, 'render_order_box' ), $screen, 'side', 'default' );
		}
	}

	/**
	 * @param WP_Post|WC_Order $post_or_order Legacy screens pass a post, HPOS an order.
	 */
	public static function render_order_box( $post_or_order ): void {
		$order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order( $post_or_order->ID ?? 0 );
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$id    = $order->get_id();
		$earn  = Wpz_Cr_Refunds::earn_state( $order );
		$spent = Wpz_Cr_Ledger::order_spend( $id )['net'];
		$orig  = (string) $order->get_meta( Wpz_Cr_Earn::META_EARNED );
		$lost  = (int) $order->get_meta( '_wpz_cr_unrecovered' );
		$rows  = array();

		if ( '' !== $orig ) {
			$rows[] = array( __( 'Earned', 'zealot-cashback-rewards-for-woocommerce' ), Wpz_Cr_Plugin::price( (int) $orig ) );
			if ( $earn['effective'] !== (int) $orig ) {
				$rows[] = array( __( 'After refunds', 'zealot-cashback-rewards-for-woocommerce' ), Wpz_Cr_Plugin::price( $earn['effective'] ) );
			}
			if ( $earn['pending_id'] ) {
				/* translators: %s: date */
				$rows[] = array( __( 'Status', 'zealot-cashback-rewards-for-woocommerce' ), esc_html( sprintf( __( 'Pending until %s', 'zealot-cashback-rewards-for-woocommerce' ), Wpz_Cr_Plugin::date( $earn['pending_at'] ) ) ) );
			} elseif ( $earn['effective'] > 0 ) {
				$rows[] = array( __( 'Status', 'zealot-cashback-rewards-for-woocommerce' ), esc_html__( 'Available to the customer', 'zealot-cashback-rewards-for-woocommerce' ) );
			}
			if ( $lost > 0 ) {
				$rows[] = array( __( 'Not recovered', 'zealot-cashback-rewards-for-woocommerce' ), Wpz_Cr_Plugin::price( $lost ) );
			}
		} elseif ( Wpz_Cr_Settings::is_enabled() && $order->get_customer_id() && ! in_array( $order->get_status(), Wpz_Cr_Refunds::NO_EARN_STATUSES, true ) ) {
			$s   = Wpz_Cr_Settings::get();
			$est = Wpz_Cr_Calculator::compute( Wpz_Cr_Calculator::from_order( $order, $s ), $s )['amount'];
			$est = Wpz_Cr_Refunds::after_refunds( $order, $est );
			if ( $est > 0 ) {
				/* translators: %s: comma-separated order statuses */
				$rows[] = array( __( 'Will earn', 'zealot-cashback-rewards-for-woocommerce' ), Wpz_Cr_Plugin::price( $est ) . '<br><span class="description">' . esc_html( sprintf( __( 'when the order is %s', 'zealot-cashback-rewards-for-woocommerce' ), implode( ', ', array_map( 'wc_get_order_status_name', (array) $s['award_statuses'] ) ) ) ) . '</span>' );
			}
		}

		$coupon = Wpz_Cr_Redeem::order_coupon_amount( $order );
		if ( $coupon > 0 || $spent > 0 ) {
			$rows[] = array( __( 'Used on this order', 'zealot-cashback-rewards-for-woocommerce' ), Wpz_Cr_Plugin::price( $spent ) );
			if ( $coupon > $spent ) {
				$rows[] = array( __( 'Returned to the customer', 'zealot-cashback-rewards-for-woocommerce' ), Wpz_Cr_Plugin::price( $coupon - $spent ) );
			}
		}

		if ( ! $rows ) {
			echo '<p class="description">' . esc_html__( 'No cashback on this order.', 'zealot-cashback-rewards-for-woocommerce' ) . '</p>';
		} else {
			echo '<table class="widefat striped" style="border:0"><tbody>';
			foreach ( $rows as $r ) {
				printf( '<tr><td>%s</td><td style="text-align:right">%s</td></tr>', esc_html( $r[0] ), wp_kses_post( $r[1] ) );
			}
			echo '</tbody></table>';
		}
		if ( $order->get_customer_id() ) {
			printf( '<p><a href="%s">%s</a></p>', esc_url( self::customer_url( (int) $order->get_customer_id() ) ), esc_html__( 'Customer\'s cashback history', 'zealot-cashback-rewards-for-woocommerce' ) );
		}
	}

	/** "Cashback" link under each user in Users. */
	public static function user_row_action( array $actions, $user ): array {
		if ( current_user_can( self::CAPABILITY ) && $user instanceof WP_User ) {
			$actions['wpz_cr'] = '<a href="' . esc_url( self::customer_url( $user->ID ) ) . '">' . esc_html__( 'Cashback', 'zealot-cashback-rewards-for-woocommerce' ) . '</a>';
		}
		return $actions;
	}

	public static function page_url( array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), admin_url( 'admin.php' ) );
	}

	public static function customer_url( int $user_id ): string {
		return self::page_url( array( 'customer' => $user_id ) );
	}

	public static function register_menu(): void {
		add_submenu_page(
			'wpzealot',
			__( 'Cashback Rewards', 'zealot-cashback-rewards-for-woocommerce' ),
			__( 'Cashback Rewards', 'zealot-cashback-rewards-for-woocommerce' ),
			self::CAPABILITY,
			self::SLUG,
			array( __CLASS__, 'render_page' )
		);
	}

	public static function register_app( array $apps ): array {
		$apps[] = array(
			'label'       => __( 'Cashback Rewards', 'zealot-cashback-rewards-for-woocommerce' ),
			'url'         => self::page_url(),
			'description' => __( 'Cashback in real money that customers spend at checkout', 'zealot-cashback-rewards-for-woocommerce' ),
			'slug'        => self::SLUG,
		);
		return $apps;
	}

	public static function action_links( array $links ): array {
		array_unshift( $links, '<a href="' . esc_url( self::page_url( array( 'tab' => 'settings' ) ) ) . '">' . esc_html__( 'Settings', 'zealot-cashback-rewards-for-woocommerce' ) . '</a>' );
		return $links;
	}

	public static function settings_capability(): string {
		return self::CAPABILITY;
	}

	public static function register_settings(): void {
		register_setting(
			self::GROUP,
			Wpz_Cr_Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( 'Wpz_Cr_Settings', 'sanitize' ),
				'default'           => Wpz_Cr_Settings::defaults(),
			)
		);
	}

	public static function render_page(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- navigation only.
		$customer = isset( $_GET['customer'] ) ? absint( $_GET['customer'] ) : 0;
		$tab      = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'customers';
		$extra    = self::extra_tabs();
		$tab      = ( in_array( $tab, array( 'settings', 'import' ), true ) || isset( $extra[ $tab ] ) ) ? $tab : 'customers';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		echo '<div class="wrap wpz-cr-admin">';
		echo '<h1>' . esc_html__( 'Cashback Rewards', 'zealot-cashback-rewards-for-woocommerce' ) . '</h1>';

		if ( ! Wpz_Cr_Settings::is_enabled() ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Cashback is switched off: no customer earns anything until you turn it on under Settings. Balances and history are still shown.', 'zealot-cashback-rewards-for-woocommerce' ) . '</p></div>';
		}
		self::render_flash();

		echo '<nav class="nav-tab-wrapper">';
		printf( '<a href="%s" class="nav-tab %s">%s</a>', esc_url( self::page_url() ), 'customers' === $tab ? 'nav-tab-active' : '', esc_html__( 'Customers', 'zealot-cashback-rewards-for-woocommerce' ) );
		printf( '<a href="%s" class="nav-tab %s">%s</a>', esc_url( self::page_url( array( 'tab' => 'settings' ) ) ), 'settings' === $tab ? 'nav-tab-active' : '', esc_html__( 'Settings', 'zealot-cashback-rewards-for-woocommerce' ) );
		printf( '<a href="%s" class="nav-tab %s">%s</a>', esc_url( self::page_url( array( 'tab' => 'import' ) ) ), 'import' === $tab ? 'nav-tab-active' : '', esc_html__( 'Import', 'zealot-cashback-rewards-for-woocommerce' ) );
		foreach ( $extra as $slug => $label ) {
			printf( '<a href="%s" class="nav-tab %s">%s</a>', esc_url( self::page_url( array( 'tab' => $slug ) ) ), $slug === $tab ? 'nav-tab-active' : '', esc_html( $label ) );
		}
		echo '</nav>';

		if ( isset( $extra[ $tab ] ) ) {
			if ( 'addons' === $tab ) {
				self::render_addons();
			}
			/**
			 * Content of a tab added with wpz_cr_admin_tabs.
			 */
			do_action( 'wpz_cr_admin_tab_' . $tab );
		} elseif ( 'import' === $tab ) {
			Wpz_Cr_Import_Admin::render();
		} elseif ( 'settings' === $tab ) {
			self::render_settings();
		} elseif ( $customer ) {
			self::render_customer( $customer );
		} else {
			self::render_customers();
		}
		echo '</div>';
	}

	/**
	 * Tabs after the built-in ones: slug => label. Add-ons add theirs with
	 * wpz_cr_admin_tabs and fill them on wpz_cr_admin_tab_<slug>. The Add-ons
	 * tab describes paid add-ons; an add-on that is installed can remove it.
	 */
	private static function extra_tabs(): array {
		$tabs = array();
		if ( '' !== self::ADDONS_URL ) {
			$tabs['addons'] = __( 'Add-ons', 'zealot-cashback-rewards-for-woocommerce' );
		}
		$out = array();
		foreach ( (array) apply_filters( 'wpz_cr_admin_tabs', $tabs ) as $slug => $label ) {
			$slug = sanitize_key( (string) $slug );
			if ( '' !== $slug && ! in_array( $slug, array( 'customers', 'settings', 'import' ), true ) ) {
				$out[ $slug ] = (string) $label;
			}
		}
		return $out;
	}

	/** What the paid add-on adds, with one link to wpzealot.com. */
	private static function render_addons(): void {
		echo '<h2>' . esc_html__( 'Zealot Cashback Rewards Pro', 'zealot-cashback-rewards-for-woocommerce' ) . '</h2>';
		echo '<p>' . esc_html__( 'Everything on the other tabs is free and stays free. The Pro add-on is a separate plugin with extra ways to bring customers back:', 'zealot-cashback-rewards-for-woocommerce' ) . '</p><ul class="ul-disc">';
		foreach ( array(
			__( 'Boost campaigns: double cashback for a weekend, or a higher rate on chosen categories.', 'zealot-cashback-rewards-for-woocommerce' ),
			__( 'Bonuses for signing up, a first order, birthdays and product reviews.', 'zealot-cashback-rewards-for-woocommerce' ),
			__( 'VIP tiers with higher rates for your best customers.', 'zealot-cashback-rewards-for-woocommerce' ),
			__( 'Reminder emails when customers have cashback waiting.', 'zealot-cashback-rewards-for-woocommerce' ),
		) as $line ) {
			echo '<li>' . esc_html( $line ) . '</li>';
		}
		echo '</ul>';
		printf( '<p><a class="button button-primary" href="%s" target="_blank" rel="noopener">%s</a></p>', esc_url( self::ADDONS_URL ), esc_html__( 'Learn about Pro', 'zealot-cashback-rewards-for-woocommerce' ) );
	}

	private static function render_flash(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display-only flag set by our own redirect.
		if ( ! isset( $_GET['wpz_cr_msg'] ) ) {
			return;
		}
		$msg = sanitize_key( wp_unslash( $_GET['wpz_cr_msg'] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$map = array(
			'adjusted'     => array( 'success', __( 'Balance updated.', 'zealot-cashback-rewards-for-woocommerce' ) ),
			'insufficient' => array( 'error', __( 'Not changed: the customer does not have that much available.', 'zealot-cashback-rewards-for-woocommerce' ) ),
			'invalid'      => array( 'error', __( 'Not changed: enter an amount above zero and a reason.', 'zealot-cashback-rewards-for-woocommerce' ) ),
		);
		if ( isset( $map[ $msg ] ) ) {
			printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $map[ $msg ][0] ), esc_html( $map[ $msg ][1] ) );
		}
	}

	private static function render_customers(): void {
		$t = Wpz_Cr_Ledger::totals();
		echo '<div class="wpz-cr-totals" style="display:flex;gap:2em;margin:1.5em 0 .5em;flex-wrap:wrap">';
		printf( '<div><span class="description">%s</span><br><strong style="font-size:1.6em">%s</strong></div>', esc_html__( 'Owed to customers (available)', 'zealot-cashback-rewards-for-woocommerce' ), wp_kses_post( Wpz_Cr_Plugin::price( $t['available'] ) ) );
		printf( '<div><span class="description">%s</span><br><strong style="font-size:1.6em">%s</strong></div>', esc_html__( 'Pending (in return window)', 'zealot-cashback-rewards-for-woocommerce' ), wp_kses_post( Wpz_Cr_Plugin::price( $t['pending'] ) ) );
		printf( '<div><span class="description">%s</span><br><strong style="font-size:1.6em">%s</strong></div>', esc_html__( 'Customers with a balance', 'zealot-cashback-rewards-for-woocommerce' ), esc_html( number_format_i18n( $t['customers'] ) ) );
		echo '</div>';

		$table = new Wpz_Cr_Customers_Table();
		$table->prepare_items();
		echo '<form method="get">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '">';
		$table->search_box( __( 'Search customers', 'zealot-cashback-rewards-for-woocommerce' ), 'wpz-cr-search' );
		$table->display();
		echo '</form>';
		echo '<p class="description">' . esc_html__( 'To give cashback to someone who is not listed yet, use the Cashback link under their name in Users.', 'zealot-cashback-rewards-for-woocommerce' ) . '</p>';
	}

	private static function render_customer( int $user_id ): void {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			echo '<p>' . esc_html__( 'Customer not found.', 'zealot-cashback-rewards-for-woocommerce' ) . '</p>';
			return;
		}
		$b = Wpz_Cr_Ledger::get_balance( $user_id );

		printf( '<p><a href="%s">&larr; %s</a></p>', esc_url( self::page_url() ), esc_html__( 'All customers', 'zealot-cashback-rewards-for-woocommerce' ) );
		printf(
			'<h2>%1$s <span class="description" style="font-weight:normal">%2$s</span> <a class="page-title-action" href="%3$s">%4$s</a></h2>',
			esc_html( $user->display_name ),
			esc_html( $user->user_email ),
			esc_url( get_edit_user_link( $user_id ) ),
			esc_html__( 'Edit user', 'zealot-cashback-rewards-for-woocommerce' )
		);

		echo '<div class="wpz-cr-totals" style="display:flex;gap:2em;margin:1em 0;flex-wrap:wrap">';
		foreach ( array(
			'available'       => __( 'Available', 'zealot-cashback-rewards-for-woocommerce' ),
			'pending'         => __( 'Pending', 'zealot-cashback-rewards-for-woocommerce' ),
			'lifetime_earned' => __( 'Earned (lifetime)', 'zealot-cashback-rewards-for-woocommerce' ),
			'lifetime_spent'  => __( 'Spent (lifetime)', 'zealot-cashback-rewards-for-woocommerce' ),
		) as $k => $label ) {
			printf( '<div><span class="description">%s</span><br><strong style="font-size:1.4em">%s</strong></div>', esc_html( $label ), wp_kses_post( Wpz_Cr_Plugin::price( $b[ $k ] ) ) );
		}
		echo '</div>';

		// Adjust form.
		echo '<h3>' . esc_html__( 'Adjust balance', 'zealot-cashback-rewards-for-woocommerce' ) . '</h3>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'wpz_cr_adjust_' . $user_id );
		echo '<input type="hidden" name="action" value="wpz_cr_adjust">';
		echo '<input type="hidden" name="user_id" value="' . esc_attr( (string) $user_id ) . '">';
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row"><label for="wpz-cr-amount">' . esc_html__( 'Amount', 'zealot-cashback-rewards-for-woocommerce' ) . '</label></th><td>';
		echo '<select name="direction"><option value="add">' . esc_html__( 'Add', 'zealot-cashback-rewards-for-woocommerce' ) . '</option><option value="remove">' . esc_html__( 'Remove', 'zealot-cashback-rewards-for-woocommerce' ) . '</option></select> ';
		echo esc_html( get_woocommerce_currency_symbol() ) . ' <input id="wpz-cr-amount" name="amount" type="text" inputmode="decimal" class="small-text" placeholder="0' . esc_attr( wc_get_price_decimal_separator() ) . '00" required>';
		echo '</td></tr>';
		echo '<tr><th scope="row"><label for="wpz-cr-note">' . esc_html__( 'Reason', 'zealot-cashback-rewards-for-woocommerce' ) . '</label></th><td>';
		echo '<input id="wpz-cr-note" name="note" type="text" class="regular-text" required> ';
		echo '<label><input type="checkbox" name="note_visible" value="1" checked> ' . esc_html__( 'Show the reason to the customer', 'zealot-cashback-rewards-for-woocommerce' ) . '</label><br>';
		echo '<label><input type="checkbox" name="notify" value="1"> ' . esc_html__( 'Email the customer about this change', 'zealot-cashback-rewards-for-woocommerce' ) . '</label>';
		echo '</td></tr></tbody></table>';
		submit_button( __( 'Save adjustment', 'zealot-cashback-rewards-for-woocommerce' ), 'secondary' );
		echo '</form>';

		// Ledger.
		echo '<h3>' . esc_html__( 'History', 'zealot-cashback-rewards-for-woocommerce' ) . '</h3>';
		$entries = Wpz_Cr_Ledger::get_entries( $user_id, 200, 0, false );
		if ( ! $entries ) {
			echo '<p>' . esc_html__( 'No activity yet.', 'zealot-cashback-rewards-for-woocommerce' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr>';
		foreach ( array( __( 'Date', 'zealot-cashback-rewards-for-woocommerce' ), __( 'Activity', 'zealot-cashback-rewards-for-woocommerce' ), __( 'Amount', 'zealot-cashback-rewards-for-woocommerce' ), __( 'Status', 'zealot-cashback-rewards-for-woocommerce' ), __( 'Balance after', 'zealot-cashback-rewards-for-woocommerce' ), __( 'By', 'zealot-cashback-rewards-for-woocommerce' ) ) as $h ) {
			echo '<th>' . esc_html( $h ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $entries as $row ) {
			$amount = (int) $row->amount;
			$desc   = esc_html( Wpz_Cr_Plugin::describe( $row, false ) );
			if ( $row->order_id ) {
				$order = wc_get_order( (int) $row->order_id );
				if ( $order ) {
					$desc = sprintf( '<a href="%s">%s</a>', esc_url( $order->get_edit_order_url() ), $desc );
				}
			}
			if ( ! empty( $row->note ) && ! (int) $row->customer_visible ) {
				$desc .= ' <span class="description">(' . esc_html__( 'note hidden from customer', 'zealot-cashback-rewards-for-woocommerce' ) . ')</span>';
			}
			$status = 'pending' === $row->status
				/* translators: %s: date */
				? sprintf( __( 'Pending until %s', 'zealot-cashback-rewards-for-woocommerce' ), Wpz_Cr_Plugin::date( $row->available_at ) )
				: ( 'void' === $row->status ? __( 'Void', 'zealot-cashback-rewards-for-woocommerce' ) : ( 'history' === $row->status ? __( 'Imported history', 'zealot-cashback-rewards-for-woocommerce' ) : __( 'Available', 'zealot-cashback-rewards-for-woocommerce' ) ) );
			$actor = $row->actor_id ? get_userdata( (int) $row->actor_id ) : null;
			printf(
				'<tr><td>%1$s</td><td>%2$s</td><td>%3$s%4$s</td><td>%5$s</td><td>%6$s</td><td>%7$s</td></tr>',
				esc_html( Wpz_Cr_Plugin::date( $row->created_at ) ),
				wp_kses_post( $desc ),
				$amount < 0 ? '&minus;' : '+',
				wp_kses_post( Wpz_Cr_Plugin::price( abs( $amount ) ) ),
				esc_html( $status ),
				( 'pending' === $row->status || null === $row->balance_after ) ? '' : wp_kses_post( Wpz_Cr_Plugin::price( (int) $row->balance_after ) ),
				esc_html( $actor ? $actor->display_name : '' )
			);
		}
		echo '</tbody></table>';
	}

	public static function handle_adjust(): void {
		$user_id = isset( $_POST['user_id'] ) ? absint( $_POST['user_id'] ) : 0;
		check_admin_referer( 'wpz_cr_adjust_' . $user_id );
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'zealot-cashback-rewards-for-woocommerce' ), '', array( 'response' => 403 ) );
		}

		$amount    = Wpz_Cr_Plugin::parse( isset( $_POST['amount'] ) ? sanitize_text_field( wp_unslash( $_POST['amount'] ) ) : '' );
		$note      = isset( $_POST['note'] ) ? sanitize_text_field( wp_unslash( $_POST['note'] ) ) : '';
		$direction = isset( $_POST['direction'] ) && 'remove' === sanitize_key( wp_unslash( $_POST['direction'] ) ) ? -1 : 1;
		$back      = self::customer_url( $user_id );

		if ( ! $user_id || ! get_userdata( $user_id ) || ! $amount || '' === $note ) {
			wp_safe_redirect( add_query_arg( 'wpz_cr_msg', 'invalid', $back ) );
			exit;
		}

		$result = Wpz_Cr_Ledger::record(
			array(
				'user_id'          => $user_id,
				'amount'           => $direction * $amount,
				'type'             => 'adjust',
				'note'             => $note,
				'customer_visible' => ! empty( $_POST['note_visible'] ),
				'actor_id'         => get_current_user_id(),
			)
		);

		if ( ! is_wp_error( $result ) && ! empty( $_POST['notify'] ) ) {
			do_action( 'wpz_cr_notify_adjustment', (int) $result, $user_id, $direction * $amount );
		}

		$msg = is_wp_error( $result ) ? ( 'wpz_cr_insufficient' === $result->get_error_code() ? 'insufficient' : 'invalid' ) : 'adjusted';
		wp_safe_redirect( add_query_arg( 'wpz_cr_msg', $msg, $back ) );
		exit;
	}

	private static function render_settings(): void {
		$s    = Wpz_Cr_Settings::get();
		$name = Wpz_Cr_Settings::OPTION;
		$sym  = get_woocommerce_currency_symbol();

		settings_errors( $name );
		echo '<form method="post" action="options.php">';
		settings_fields( self::GROUP );
		echo '<table class="form-table" role="presentation"><tbody>';

		self::row_checkbox( __( 'Cashback', 'zealot-cashback-rewards-for-woocommerce' ), 'enabled', $s, __( 'Customers earn cashback on their orders', 'zealot-cashback-rewards-for-woocommerce' ) );

		echo '<tr><th colspan="2"><h2 style="margin:0">' . esc_html__( 'Earning', 'zealot-cashback-rewards-for-woocommerce' ) . '</h2></th></tr>';

		echo '<tr><th scope="row"><label for="wpz-cr-percent">' . esc_html__( 'Cashback rate', 'zealot-cashback-rewards-for-woocommerce' ) . '</label></th><td>';
		printf( '<input id="wpz-cr-percent" name="%s[percent]" type="text" inputmode="decimal" class="small-text" value="%s"> %%', esc_attr( $name ), esc_attr( $s['percent'] ) );
		echo '<p class="description">' . esc_html__( 'Percentage of the order paid back as cashback. Decimals are fine, for example 2.5.', 'zealot-cashback-rewards-for-woocommerce' ) . '</p></td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Calculate on', 'zealot-cashback-rewards-for-woocommerce' ) . '</th><td>';
		self::radio( 'base', $s, array(
			'after_discount'  => __( 'Order subtotal after coupons and discounts', 'zealot-cashback-rewards-for-woocommerce' ),
			'before_discount' => __( 'Order subtotal before coupons and discounts', 'zealot-cashback-rewards-for-woocommerce' ),
		) );
		echo '<p class="description">' . esc_html__( 'Cashback the customer spends on the order never earns cashback, with either choice.', 'zealot-cashback-rewards-for-woocommerce' ) . '</p></td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Also include', 'zealot-cashback-rewards-for-woocommerce' ) . '</th><td>';
		self::checkbox( 'include_shipping', $s, __( 'Shipping', 'zealot-cashback-rewards-for-woocommerce' ) );
		echo '<br>';
		self::checkbox( 'include_tax', $s, __( 'Tax', 'zealot-cashback-rewards-for-woocommerce' ) );
		echo '<br>';
		self::checkbox( 'include_fees', $s, __( 'Fees', 'zealot-cashback-rewards-for-woocommerce' ) );
		echo '</td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Rounding', 'zealot-cashback-rewards-for-woocommerce' ) . '</th><td>';
		self::radio( 'rounding', $s, array(
			'nearest' => __( 'To the nearest cent', 'zealot-cashback-rewards-for-woocommerce' ),
			'down'    => __( 'Always down', 'zealot-cashback-rewards-for-woocommerce' ),
			'up'      => __( 'Always up', 'zealot-cashback-rewards-for-woocommerce' ),
		) );
		echo '</td></tr>';

		echo '<tr><th scope="row"><label for="wpz-cr-min">' . esc_html__( 'Minimum order', 'zealot-cashback-rewards-for-woocommerce' ) . '</label></th><td>';
		printf( '%s <input id="wpz-cr-min" name="%s[min_order]" type="text" inputmode="decimal" class="small-text" value="%s">', esc_html( $sym ), esc_attr( $name ), esc_attr( $s['min_order'] ) );
		echo '<p class="description">' . esc_html__( 'Orders below this amount (as calculated above) earn nothing. Leave empty for no minimum.', 'zealot-cashback-rewards-for-woocommerce' ) . '</p></td></tr>';

		echo '<tr><th scope="row"><label for="wpz-cr-max">' . esc_html__( 'Maximum per order', 'zealot-cashback-rewards-for-woocommerce' ) . '</label></th><td>';
		printf( '%s <input id="wpz-cr-max" name="%s[max_per_order]" type="text" inputmode="decimal" class="small-text" value="%s">', esc_html( $sym ), esc_attr( $name ), esc_attr( $s['max_per_order'] ) );
		echo '<p class="description">' . esc_html__( 'Leave empty for no cap.', 'zealot-cashback-rewards-for-woocommerce' ) . '</p></td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Award when the order is', 'zealot-cashback-rewards-for-woocommerce' ) . '</th><td>';
		foreach ( wc_get_order_statuses() as $key => $label ) {
			$st = substr( $key, 3 );
			if ( in_array( $st, array( 'cancelled', 'refunded', 'failed', 'pending', 'checkout-draft' ), true ) ) {
				continue;
			}
			printf(
				'<label style="margin-right:1em"><input type="checkbox" name="%1$s[award_statuses][]" value="%2$s" %3$s> %4$s</label>',
				esc_attr( $name ),
				esc_attr( $st ),
				checked( in_array( $st, (array) $s['award_statuses'], true ), true, false ),
				esc_html( $label )
			);
		}
		echo '</td></tr>';

		echo '<tr><th scope="row"><label for="wpz-cr-window">' . esc_html__( 'Return window', 'zealot-cashback-rewards-for-woocommerce' ) . '</label></th><td>';
		printf( '<input id="wpz-cr-window" name="%s[window_days]" type="number" min="0" max="365" class="small-text" value="%d"> %s', esc_attr( $name ), (int) $s['window_days'], esc_html__( 'days', 'zealot-cashback-rewards-for-woocommerce' ) );
		echo '<p class="description">' . esc_html__( 'New cashback stays pending this long before the customer can spend it. Match it to your return policy. 0 makes it available straight away.', 'zealot-cashback-rewards-for-woocommerce' ) . '</p></td></tr>';

		echo '<tr><th colspan="2"><h2 style="margin:0">' . esc_html__( 'Spending', 'zealot-cashback-rewards-for-woocommerce' ) . '</h2></th></tr>';

		echo '<tr><th scope="row"><label for="wpz-cr-rmin">' . esc_html__( 'Minimum to use', 'zealot-cashback-rewards-for-woocommerce' ) . '</label></th><td>';
		printf( '%s <input id="wpz-cr-rmin" name="%s[redeem_min]" type="text" inputmode="decimal" class="small-text" value="%s">', esc_html( $sym ), esc_attr( $name ), esc_attr( $s['redeem_min'] ) );
		echo '<p class="description">' . esc_html__( 'The smallest amount a customer can use at once. Leave empty to allow any amount.', 'zealot-cashback-rewards-for-woocommerce' ) . '</p></td></tr>';

		echo '<tr><th scope="row"><label for="wpz-cr-rmax">' . esc_html__( 'Maximum per order', 'zealot-cashback-rewards-for-woocommerce' ) . '</label></th><td>';
		printf( '%s <input id="wpz-cr-rmax" name="%s[redeem_max]" type="text" inputmode="decimal" class="small-text" value="%s"> ', esc_html( $sym ), esc_attr( $name ), esc_attr( $s['redeem_max'] ) );
		echo wp_kses(
			sprintf(
				/* translators: %s: a number box for the percentage, followed by a % sign */
				esc_html__( 'and at most %s of the items subtotal', 'zealot-cashback-rewards-for-woocommerce' ),
				sprintf( '<input name="%s[redeem_max_percent]" type="text" inputmode="decimal" class="small-text" value="%s"> %%', esc_attr( $name ), esc_attr( $s['redeem_max_percent'] ) )
			),
			array(
				'input' => array(
					'name'      => true,
					'type'      => true,
					'inputmode' => true,
					'class'     => true,
					'value'     => true,
				),
			)
		);
		echo '<p class="description">' . esc_html__( 'Leave the amount empty for no fixed cap. 100% lets cashback pay for all the items. Cashback never pays for shipping.', 'zealot-cashback-rewards-for-woocommerce' ) . '</p></td></tr>';

		echo '<tr><th scope="row"><label for="wpz-cr-rsub">' . esc_html__( 'Minimum order to use it', 'zealot-cashback-rewards-for-woocommerce' ) . '</label></th><td>';
		printf( '%s <input id="wpz-cr-rsub" name="%s[redeem_min_subtotal]" type="text" inputmode="decimal" class="small-text" value="%s">', esc_html( $sym ), esc_attr( $name ), esc_attr( $s['redeem_min_subtotal'] ) );
		echo '<p class="description">' . esc_html__( 'Cashback can only be used when the items subtotal is at least this much. Leave empty for no minimum.', 'zealot-cashback-rewards-for-woocommerce' ) . '</p></td></tr>';

		echo '<tr><th colspan="2"><h2 style="margin:0">' . esc_html__( 'Exclusions', 'zealot-cashback-rewards-for-woocommerce' ) . '</h2></th></tr>';

		echo '<tr><th scope="row"><label for="wpz-cr-cats">' . esc_html__( 'Product categories', 'zealot-cashback-rewards-for-woocommerce' ) . '</label></th><td>';
		$terms = get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => false ) );
		printf( '<select id="wpz-cr-cats" name="%s[exclude_categories][]" multiple size="6" style="min-width:20em">', esc_attr( $name ) );
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			printf( '<option value="%d" %s>%s</option>', (int) $term->term_id, selected( in_array( (int) $term->term_id, (array) $s['exclude_categories'], true ), true, false ), esc_html( $term->name ) );
		}
		echo '</select><p class="description">' . esc_html__( 'Products in these categories earn no cashback. Hold Ctrl or Cmd to pick several.', 'zealot-cashback-rewards-for-woocommerce' ) . '</p></td></tr>';

		echo '<tr><th scope="row"><label for="wpz-cr-products">' . esc_html__( 'Product IDs', 'zealot-cashback-rewards-for-woocommerce' ) . '</label></th><td>';
		printf( '<input id="wpz-cr-products" name="%s[exclude_products]" type="text" class="regular-text" value="%s">', esc_attr( $name ), esc_attr( implode( ', ', (array) $s['exclude_products'] ) ) );
		echo '<p class="description">' . esc_html__( 'Comma separated. A variable product excludes all its variations.', 'zealot-cashback-rewards-for-woocommerce' ) . '</p></td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Customer roles', 'zealot-cashback-rewards-for-woocommerce' ) . '</th><td>';
		foreach ( wp_roles()->get_names() as $role => $label ) {
			printf(
				'<label style="margin-right:1em;display:inline-block"><input type="checkbox" name="%1$s[exclude_roles][]" value="%2$s" %3$s> %4$s</label>',
				esc_attr( $name ),
				esc_attr( $role ),
				checked( in_array( $role, (array) $s['exclude_roles'], true ), true, false ),
				esc_html( translate_user_role( $label ) )
			);
		}
		echo '<p class="description">' . esc_html__( 'Customers with a ticked role earn no cashback, for example wholesale accounts.', 'zealot-cashback-rewards-for-woocommerce' ) . '</p></td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Gift cards', 'zealot-cashback-rewards-for-woocommerce' ) . '</th><td>';
		self::checkbox( 'gift_card_purchases_earn', $s, __( 'Buying a gift card earns cashback', 'zealot-cashback-rewards-for-woocommerce' ) );
		echo '<br>';
		self::checkbox( 'earn_on_gift_card_paid', $s, __( 'The part of an order paid with a gift card earns cashback', 'zealot-cashback-rewards-for-woocommerce' ) );
		echo '<p class="description">' . esc_html__( 'Works with WooCommerce Gift Cards, PW Gift Cards and YITH Gift Cards.', 'zealot-cashback-rewards-for-woocommerce' ) . '</p></td></tr>';

		echo '<tr><th colspan="2"><h2 style="margin:0">' . esc_html__( 'Customer account', 'zealot-cashback-rewards-for-woocommerce' ) . '</h2></th></tr>';

		self::row_checkbox( __( 'My Account tab', 'zealot-cashback-rewards-for-woocommerce' ), 'myaccount_enabled', $s, __( 'Show a tab with the balance and history', 'zealot-cashback-rewards-for-woocommerce' ) );

		echo '<tr><th scope="row"><label for="wpz-cr-title">' . esc_html__( 'Tab name', 'zealot-cashback-rewards-for-woocommerce' ) . '</label></th><td>';
		printf( '<input id="wpz-cr-title" name="%s[myaccount_title]" type="text" class="regular-text" value="%s" placeholder="%s">', esc_attr( $name ), esc_attr( $s['myaccount_title'] ), esc_attr__( 'Cashback', 'zealot-cashback-rewards-for-woocommerce' ) );
		echo '</td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Show "Earn ... cashback"', 'zealot-cashback-rewards-for-woocommerce' ) . '</th><td>';
		self::checkbox( 'show_product_message', $s, __( 'On product pages', 'zealot-cashback-rewards-for-woocommerce' ) );
		echo '<br>';
		self::checkbox( 'show_cart_message', $s, __( 'In the cart and checkout', 'zealot-cashback-rewards-for-woocommerce' ) );
		echo '<br>';
		self::checkbox( 'show_order_message', $s, __( 'On the order received page and in order emails', 'zealot-cashback-rewards-for-woocommerce' ) );
		echo '<p class="description">' . esc_html__( 'Customer emails for cashback are under WooCommerce, Settings, Emails.', 'zealot-cashback-rewards-for-woocommerce' ) . '</p></td></tr>';

		echo '</tbody></table>';
		echo '<p class="description">' . esc_html__( 'Show the balance anywhere with the shortcode [zealot_cashback_balance].', 'zealot-cashback-rewards-for-woocommerce' ) . '</p>';
		if ( class_exists( 'Wpz_Cr_Mailpoet' ) ) {
			echo '<h2>' . esc_html__( 'MailPoet tags', 'zealot-cashback-rewards-for-woocommerce' ) . '</h2>';
			echo '<p class="description">' . esc_html__( 'Type these into the text of any MailPoet email (MailPoet\'s tag picker does not list them). Previews and test sends show sample values for the order tags.', 'zealot-cashback-rewards-for-woocommerce' ) . '</p>';
			echo '<table class="widefat striped" style="max-width:780px"><tbody>';
			foreach ( Wpz_Cr_Mailpoet::tags() as $tag => $what ) {
				echo '<tr><td style="width:40%"><code>' . esc_html( $tag ) . '</code></td><td>' . esc_html( $what ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}
		submit_button();
		echo '</form>';
	}

	private static function row_checkbox( string $title, string $key, array $s, string $label ): void {
		echo '<tr><th scope="row">' . esc_html( $title ) . '</th><td>';
		self::checkbox( $key, $s, $label );
		echo '</td></tr>';
	}

	private static function checkbox( string $key, array $s, string $label ): void {
		printf(
			'<label><input type="checkbox" name="%1$s[%2$s]" value="yes" %3$s> %4$s</label>',
			esc_attr( Wpz_Cr_Settings::OPTION ),
			esc_attr( $key ),
			checked( 'yes', $s[ $key ], false ),
			esc_html( $label )
		);
	}

	private static function radio( string $key, array $s, array $choices ): void {
		foreach ( $choices as $value => $label ) {
			printf(
				'<label style="display:block;margin-bottom:.3em"><input type="radio" name="%1$s[%2$s]" value="%3$s" %4$s> %5$s</label>',
				esc_attr( Wpz_Cr_Settings::OPTION ),
				esc_attr( $key ),
				esc_attr( $value ),
				checked( $value, $s[ $key ], false ),
				esc_html( $label )
			);
		}
	}
}
