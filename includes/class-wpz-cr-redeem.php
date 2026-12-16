<?php
/**
 * Spending cashback.
 *
 * The discount is a virtual fixed-cart coupon generated in memory
 * (woocommerce_get_shop_coupon_data), never a post in the coupons list. That
 * is how WooCommerce itself models store credit, so tax, payment gateways'
 * line items and order totals all behave exactly as they do for any coupon.
 *
 * The amount the customer asked for lives in the WooCommerce session. The
 * coupon's value is recomputed on every cart calculation as
 * min(requested, available balance, store limits), so it can never exceed what
 * the customer has.
 *
 * The balance is taken when the order is CREATED (before payment), not when it
 * is paid. Taking it later would let the same dollars be used on two orders
 * placed in quick succession. If the order then fails or is cancelled, the
 * money goes back; if a failed order is later paid, it is taken again. All of
 * that runs through sync_order(), which moves the ledger to match whatever the
 * order's coupon line says.
 */

defined( 'ABSPATH' ) || exit;

class Wpz_Cr_Redeem {

	const SESSION_KEY = 'wpz_cr_redeem';

	/** Order statuses where the cashback on the order is returned. */
	const RESTORE_STATUSES = array( 'cancelled', 'failed', 'refunded' );

	/**
	 * Order statuses where the cashback on the order must be taken. Not
	 * "pending": an order only becomes pending on its way to payment, and the
	 * checkout hooks below take it then, with the ability to stop the checkout.
	 */
	const TAKE_STATUSES = array( 'on-hold', 'processing', 'completed' );

	public static function init(): void {
		add_filter( 'woocommerce_get_shop_coupon_data', array( __CLASS__, 'coupon_data' ), 10, 2 );
		add_filter( 'woocommerce_cart_totals_coupon_label', array( __CLASS__, 'coupon_label' ), 10, 2 );
		add_filter( 'woocommerce_coupon_message', array( __CLASS__, 'coupon_message' ), 10, 3 );
		add_action( 'woocommerce_removed_coupon', array( __CLASS__, 'on_coupon_removed' ) );
		add_action( 'woocommerce_before_calculate_totals', array( __CLASS__, 'reconcile_cart' ), 5 );

		// Take the balance when the order is placed. For the block checkout that
		// is checkout_order_processed: after validation, before payment, and
		// only on "Place order". NOT update_order_from_request, which since
		// WooCommerce 8.9 also runs whenever the customer edits a field and
		// saves a draft order, so it would hold cashback for abandoned checkouts.
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'on_block_checkout' ), 5 );
		add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'validate_classic_checkout' ), 20, 2 );
		add_action( 'woocommerce_checkout_order_created', array( __CLASS__, 'on_classic_checkout' ), 20 );
		// Forget the customer's "use $X" only once checkout has succeeded,
		// which is when WooCommerce empties the cart. Clearing it when the
		// order is placed (before payment) dropped the cashback from the retry
		// after a declined card, found in the staging test.
		add_action( 'woocommerce_cart_emptied', array( __CLASS__, 'clear_session' ) );

		// A deleted or trashed order gives its cashback back.
		add_action( 'woocommerce_before_delete_order', array( __CLASS__, 'on_order_removed' ) );
		add_action( 'woocommerce_before_trash_order', array( __CLASS__, 'on_order_removed' ) );
		// "Pay for order" (My Account > Orders > Pay): the cashback on an
		// unpaid order may have been returned (failed payment) or never taken
		// (a checkout that was stopped). Take it before payment, or refuse.
		add_action( 'woocommerce_before_pay_action', array( __CLASS__, 'on_pay_for_order' ), 5 );

		foreach ( array_merge( self::RESTORE_STATUSES, self::TAKE_STATUSES ) as $status ) {
			add_action( 'woocommerce_order_status_' . $status, array( __CLASS__, 'on_status' ), 15, 2 );
		}

		// Classic (shortcode) cart and checkout.
		add_action( 'woocommerce_cart_collaterals', array( __CLASS__, 'render_classic_form' ), 5 );
		add_action( 'woocommerce_before_checkout_form', array( __CLASS__, 'render_classic_form' ), 15 );
		add_action( 'wp_loaded', array( __CLASS__, 'handle_classic_form' ), 20 );
	}

	public static function code(): string {
		return wc_format_coupon_code( (string) apply_filters( 'wpz_cr_coupon_code', 'cashback' ) );
	}

	public static function label(): string {
		return (string) apply_filters( 'wpz_cr_coupon_label', __( 'Cashback', 'zealot-cashback-rewards-for-woocommerce' ) );
	}

	/* ---------------------------------------------------------------------
	 * Cart side
	 * ------------------------------------------------------------------ */

	/** Amount the current customer asked to use, in minor units. */
	public static function requested(): int {
		return ( function_exists( 'WC' ) && WC()->session ) ? (int) WC()->session->get( self::SESSION_KEY, 0 ) : 0;
	}

	/** Items subtotal the cashback can come off, in the same tax basis as coupon amounts. */
	public static function cart_subtotal(): int {
		if ( ! WC()->cart ) {
			return 0;
		}
		// Priced from the items themselves, never from the cart's stored
		// totals: this runs inside woocommerce_before_calculate_totals, when
		// those totals are still from the previous request (or zero).
		$d   = wc_get_price_decimals();
		$sub = 0;
		foreach ( WC()->cart->get_cart() as $line ) {
			$product = $line['data'] ?? null;
			if ( ! $product instanceof WC_Product ) {
				continue;
			}
			$args  = array( 'qty' => max( 1, (int) ( $line['quantity'] ?? 1 ) ) );
			$price = wc_prices_include_tax() ? wc_get_price_including_tax( $product, $args ) : wc_get_price_excluding_tax( $product, $args );
			$sub  += Wpz_Cr_Money::from_float( $price, $d );
		}
		return $sub;
	}

	/** @return array { max: int, reason: string, available: int } */
	public static function limit_for_current_cart(): array {
		$user_id = get_current_user_id();
		if ( ! $user_id || ! Wpz_Cr_Settings::is_enabled() ) {
			return array( 'max' => 0, 'reason' => 'unavailable', 'available' => 0 );
		}
		$available = Wpz_Cr_Ledger::get_balance( $user_id )['available'];
		$limit     = Wpz_Cr_Calculator::redeem_limit( $available, self::cart_subtotal(), Wpz_Cr_Settings::get() );
		$limit['available'] = $available;
		return $limit;
	}

	/** What the coupon is worth right now. */
	public static function current_amount(): int {
		$requested = self::requested();
		if ( $requested <= 0 ) {
			return 0;
		}
		return min( $requested, self::limit_for_current_cart()['max'] );
	}

	/** Amount actually discounted on the cart, in balance terms. */
	public static function applied_amount(): int {
		if ( ! WC()->cart || ! WC()->cart->has_discount( self::code() ) ) {
			return 0;
		}
		$d = wc_get_price_decimals();
		return Wpz_Cr_Money::from_float( WC()->cart->get_coupon_discount_amount( self::code(), ! wc_prices_include_tax() ), $d );
	}

	/**
	 * Build the virtual coupon.
	 *
	 * @param mixed  $data Existing data (false when no plugin claimed the code).
	 * @param string $code Coupon code being loaded.
	 */
	public static function coupon_data( $data, $code ) {
		if ( wc_format_coupon_code( (string) $code ) !== self::code() ) {
			return $data;
		}

		// Admin editing an order: keep the amount already recorded on that
		// order. Never price it from the admin's own session or balance.
		if ( is_admin() && ! wp_doing_ajax() || ( wp_doing_ajax() && self::is_admin_order_ajax() ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- read-only lookup; WooCommerce verifies the nonce for the action itself.
			$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
			$order    = $order_id ? wc_get_order( $order_id ) : false;
			$amount   = $order ? (int) $order->get_meta( Wpz_Cr_Earn::META_SPENT ) : 0;
			return self::coupon_props( $amount );
		}

		$amount = self::current_amount();
		if ( $amount <= 0 ) {
			return $data;
		}
		return self::coupon_props( $amount );
	}

	private static function coupon_props( int $amount ): array {
		return array(
			'id'                   => 0,
			'amount'               => Wpz_Cr_Plugin::decimal( $amount ),
			'discount_type'        => 'fixed_cart',
			'individual_use'       => false,
			'usage_limit'          => 0,
			'usage_limit_per_user' => 0,
			'free_shipping'        => false,
			'exclude_sale_items'   => false,
			'virtual'              => true,
		);
	}

	/**
	 * A store manager changing an order on the order screen. admin-ajax.php is
	 * "admin" for every request, the shop's own checkout and cart calls
	 * included, so the action and the capability are both checked: a customer
	 * must never get the coupon priced from an order id they send.
	 */
	private static function is_admin_order_ajax(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- only inspects which core action is running; WooCommerce verifies its nonce.
		$action = isset( $_POST['action'] ) ? sanitize_key( wp_unslash( $_POST['action'] ) ) : '';
		$order_actions = array(
			'woocommerce_add_coupon_discount',
			'woocommerce_remove_order_coupon',
			'woocommerce_calc_line_taxes',
			'woocommerce_add_order_item',
			'woocommerce_remove_order_item',
			'woocommerce_save_order_items',
			'woocommerce_load_order_items',
			'woocommerce_add_order_fee',
			'woocommerce_add_order_shipping',
			'woocommerce_add_order_tax',
			'woocommerce_remove_order_tax',
			'woocommerce_refund_line_items',
			'woocommerce_delete_refund',
		);
		return in_array( $action, $order_actions, true ) && is_admin() && current_user_can( 'edit_shop_orders' );
	}

	/** Show "Cashback" instead of "Coupon: cashback". */
	public static function coupon_label( $label, $coupon ) {
		if ( $coupon instanceof WC_Coupon && $coupon->get_code() === self::code() ) {
			return self::label();
		}
		return $label;
	}

	public static function coupon_message( $msg, $msg_code, $coupon ) {
		if ( $coupon instanceof WC_Coupon && $coupon->get_code() === self::code() ) {
			// The block panel shows its own state. A notice added during a Store
			// API request is saved to the session and would pop up on whatever
			// classic page the customer opens next, so add none there.
			if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
				return '';
			}
			if ( WC_Coupon::WC_COUPON_SUCCESS === $msg_code ) {
				return __( 'Cashback applied.', 'zealot-cashback-rewards-for-woocommerce' );
			}
			if ( WC_Coupon::WC_COUPON_REMOVED === $msg_code ) {
				return __( 'Cashback removed.', 'zealot-cashback-rewards-for-woocommerce' );
			}
		}
		return $msg;
	}

	/** Removing the coupon (from the cart chip or anywhere) cancels the request. */
	public static function on_coupon_removed( $code ): void {
		if ( wc_format_coupon_code( (string) $code ) === self::code() ) {
			self::clear_session();
		}
	}

	public static function clear_session(): void {
		if ( function_exists( 'WC' ) && WC()->session ) {
			WC()->session->set( self::SESSION_KEY, null );
		}
	}

	/**
	 * Before each cart calculation: drop the coupon quietly when it is no
	 * longer usable (logged out, balance gone, cart below the minimum), rather
	 * than letting WooCommerce report a "coupon does not exist" error.
	 *
	 * @param WC_Cart $cart Cart.
	 */
	public static function reconcile_cart( $cart ): void {
		if ( ! $cart instanceof WC_Cart || ! $cart->has_discount( self::code() ) ) {
			return;
		}
		if ( self::current_amount() <= 0 ) {
			$cart->remove_coupon( self::code() );
		}
	}

	/**
	 * Set the amount to use and apply the coupon.
	 *
	 * @param string|int $input  What the customer typed, or 'all'.
	 * @return true|WP_Error
	 */
	public static function set_request( $input ) {
		if ( ! is_user_logged_in() ) {
			return new WP_Error( 'wpz_cr_login', __( 'Log in to use your cashback.', 'zealot-cashback-rewards-for-woocommerce' ) );
		}
		$limit = self::limit_for_current_cart();
		$s     = Wpz_Cr_Settings::get();

		if ( $limit['max'] <= 0 ) {
			return new WP_Error( 'wpz_cr_limit', self::reason_message( $limit['reason'], $s ) );
		}

		if ( 'all' === $input ) {
			$amount = $limit['max'];
		} else {
			$amount = Wpz_Cr_Plugin::parse( $input );
			if ( null === $amount || $amount <= 0 ) {
				return new WP_Error( 'wpz_cr_amount', __( 'Enter the amount of cashback you want to use, for example 2.50.', 'zealot-cashback-rewards-for-woocommerce' ) );
			}
		}

		$min = (int) $s['redeem_min_minor'];
		if ( $min > 0 && $amount < $min ) {
			return new WP_Error(
				'wpz_cr_min',
				/* translators: %s: amount */
				sprintf( __( 'The minimum you can use is %s.', 'zealot-cashback-rewards-for-woocommerce' ), self::plain_price( $min ) )
			);
		}

		// Clamp rather than refuse: asking for more than allowed uses the most allowed.
		$amount = min( $amount, $limit['max'] );

		WC()->session->set( self::SESSION_KEY, $amount );
		if ( ! WC()->cart->has_discount( self::code() ) ) {
			WC()->cart->apply_coupon( self::code() );
		}
		return true;
	}

	public static function remove_request(): void {
		self::clear_session();
		if ( WC()->cart && WC()->cart->has_discount( self::code() ) ) {
			WC()->cart->remove_coupon( self::code() );
		}
	}

	public static function reason_message( string $reason, array $s ): string {
		switch ( $reason ) {
			case 'no_balance':
				return __( 'You have no cashback available yet.', 'zealot-cashback-rewards-for-woocommerce' );
			case 'below_min_balance':
				/* translators: %s: amount */
				return sprintf( __( 'You can use cashback once you have at least %s available.', 'zealot-cashback-rewards-for-woocommerce' ), self::plain_price( (int) $s['redeem_min_minor'] ) );
			case 'below_min_subtotal':
				if ( (int) $s['redeem_min_subtotal_minor'] > 0 ) {
					/* translators: %s: amount */
					return sprintf( __( 'Cashback can be used on orders of %s or more.', 'zealot-cashback-rewards-for-woocommerce' ), self::plain_price( (int) $s['redeem_min_subtotal_minor'] ) );
				}
				return __( 'Cashback cannot be used on this order.', 'zealot-cashback-rewards-for-woocommerce' );
			default:
				return __( 'Cashback is not available right now.', 'zealot-cashback-rewards-for-woocommerce' );
		}
	}

	/** A price as plain text, for messages and the block panel. */
	public static function plain_price( int $minor ): string {
		return html_entity_decode( wp_strip_all_tags( Wpz_Cr_Plugin::price( $minor ) ), ENT_QUOTES, 'UTF-8' );
	}

	/* ---------------------------------------------------------------------
	 * Order side
	 * ------------------------------------------------------------------ */

	/** Cashback the order's coupon line says was used, in balance terms. */
	public static function order_coupon_amount( WC_Order $order ): int {
		$d = wc_get_price_decimals();
		foreach ( $order->get_items( 'coupon' ) as $item ) {
			/** @var WC_Order_Item_Coupon $item */
			if ( wc_format_coupon_code( $item->get_code() ) === self::code() ) {
				$amount = (float) $item->get_discount();
				if ( $order->get_prices_include_tax() ) {
					$amount += (float) $item->get_discount_tax();
				}
				return Wpz_Cr_Money::from_float( $amount, $d );
			}
		}
		return 0;
	}

	/**
	 * Cashback this order should have taken, given its status and refunds.
	 */
	public static function target_for( WC_Order $order ): int {
		if ( in_array( $order->get_status(), self::RESTORE_STATUSES, true ) ) {
			return 0;
		}
		return Wpz_Cr_Refunds::after_refunds( $order, self::order_coupon_amount( $order ) );
	}

	/**
	 * Move the ledger so the cashback taken for this order equals $target.
	 *
	 * @param WC_Order $order  Order.
	 * @param int      $target Amount that should be taken (0 to give it all back).
	 * @return true|WP_Error
	 */
	public static function sync_order( WC_Order $order, int $target ) {
		$order_id = $order->get_id();
		// Whoever's balance paid for it, even if the order was moved to another customer since.
		$user_id  = Wpz_Cr_Ledger::order_user( $order_id, array( 'spend', 'spend_restore' ) );
		$user_id  = $user_id ? $user_id : (int) $order->get_customer_id();
		$state    = Wpz_Cr_Ledger::order_spend( $order_id );
		$diff     = $target - $state['net'];

		if ( 0 === $diff ) {
			return true;
		}
		if ( ! $user_id ) {
			return new WP_Error( 'wpz_cr_guest', __( 'Cashback can only be used by a logged-in customer.', 'zealot-cashback-rewards-for-woocommerce' ) );
		}

		// The row count makes each step's key unique, so a retry of the same
		// step (two requests racing) is written once.
		$seq = $state['rows'] + 1;
		if ( $diff > 0 ) {
			$result = Wpz_Cr_Ledger::record(
				array(
					'user_id'         => $user_id,
					'amount'          => -$diff,
					'type'            => 'spend',
					'order_id'        => $order_id,
					'idempotency_key' => 'spend:order:' . $order_id . ':' . $seq,
				)
			);
		} else {
			$result = Wpz_Cr_Ledger::record(
				array(
					'user_id'         => $user_id,
					'amount'          => -$diff,
					'type'            => 'spend_restore',
					'order_id'        => $order_id,
					'idempotency_key' => 'restore:order:' . $order_id . ':' . $seq,
				)
			);
		}
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( $diff < 0 ) {
			Wpz_Cr_Refunds::recover_written_off( $user_id );
		}

		$order->update_meta_data( Wpz_Cr_Earn::META_SPENT, $target );
		$order->save_meta_data();
		$order->add_order_note(
			$diff > 0
				/* translators: %s: amount */
				? sprintf( __( '%s of cashback taken from the customer\'s balance.', 'zealot-cashback-rewards-for-woocommerce' ), self::plain_price( $diff ) )
				/* translators: %s: amount */
				: sprintf( __( '%s of cashback returned to the customer\'s balance.', 'zealot-cashback-rewards-for-woocommerce' ), self::plain_price( -$diff ) )
		);
		return true;
	}

	/**
	 * Block checkout: runs when the order is created or updated from the
	 * checkout request, before payment. Throwing stops the checkout.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function on_block_checkout( $order ): void {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		if ( self::balance_dropped_since_shown( $order->get_id() ) ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException(
				'wpz_cr_checkout',
				esc_html__( 'Your cashback balance changed. Please review the cashback on your order.', 'zealot-cashback-rewards-for-woocommerce' ),
				409
			);
		}
		$result = self::sync_order( $order, self::order_coupon_amount( $order ) );
		if ( is_wp_error( $result ) ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException(
				'wpz_cr_checkout',
				esc_html( self::checkout_error( $result ) ),
				400
			);
		}
	}

	/** Classic checkout: refuse early if the balance no longer covers the cashback. */
	public static function validate_classic_checkout( $data, $errors ): void {
		if ( ! $errors instanceof WP_Error || ! WC()->cart ) {
			return;
		}
		if ( self::balance_dropped_since_shown() ) {
			$errors->add( 'wpz_cr_checkout', __( 'Your cashback balance changed. Please review the cashback on your order.', 'zealot-cashback-rewards-for-woocommerce' ) );
		}
	}

	/**
	 * Classic checkout: the order exists, payment has not started.
	 *
	 * @param WC_Order $order Order.
	 * @throws Exception Stops the checkout with a message.
	 */
	public static function on_classic_checkout( $order ): void {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$result = self::sync_order( $order, self::order_coupon_amount( $order ) );
		if ( is_wp_error( $result ) ) {
			throw new Exception( esc_html( self::checkout_error( $result ) ) );
		}
	}

	/**
	 * The coupon is re-priced on every calculation, so if the balance dropped
	 * after the customer saw their discount (a second order, an admin
	 * removal), checkout would silently charge more than they were shown.
	 * Stop instead, and leave the cart at what is still affordable.
	 */
	public static function balance_dropped_since_shown( int $order_id = 0 ): bool {
		$requested = self::requested();
		if ( $requested <= 0 || ! is_user_logged_in() ) {
			return false;
		}
		if ( ! $order_id && WC()->session ) {
			// Classic checkout retrying an order that already took its cashback.
			$order_id = absint( WC()->session->get( 'order_awaiting_payment' ) );
		}
		// Cashback this same order already took still counts as the customer's:
		// a retried checkout must not see its own earlier debit as a shortfall.
		$available = Wpz_Cr_Ledger::get_balance( get_current_user_id() )['available'];
		if ( $order_id ) {
			$available += Wpz_Cr_Ledger::order_spend( $order_id )['net'];
		}
		if ( $available >= $requested ) {
			return false;
		}
		WC()->session->set( self::SESSION_KEY, max( 0, $available ) );
		return true;
	}

	private static function checkout_error( WP_Error $e ): string {
		return 'wpz_cr_insufficient' === $e->get_error_code()
			? __( 'Your cashback balance changed. Please review the cashback on your order.', 'zealot-cashback-rewards-for-woocommerce' )
			: $e->get_error_message();
	}

	/**
	 * Status changes: give it back on cancelled/failed, take it again when a
	 * failed order is later paid.
	 *
	 * @param int      $order_id Order id.
	 * @param WC_Order $order    Order.
	 */
	public static function on_status( $order_id, $order = null ): void {
		$order = $order instanceof WC_Order ? $order : wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || $order instanceof WC_Order_Refund ) {
			return;
		}
		$coupon = self::order_coupon_amount( $order );
		$state  = Wpz_Cr_Ledger::order_spend( $order->get_id() );
		if ( 0 === $coupon && 0 === $state['net'] ) {
			return; // Not a cashback order.
		}

		$target = self::target_for( $order );
		$result = self::sync_order( $order, $target );
		if ( is_wp_error( $result ) ) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: amount, 2: error */
					__( 'Could not take %1$s of cashback for this order: %2$s Check the customer\'s balance before shipping.', 'zealot-cashback-rewards-for-woocommerce' ),
					self::plain_price( $target - $state['net'] ),
					$result->get_error_message()
				)
			);
		}
	}

	/**
	 * @param int $order_id Order being deleted or trashed.
	 */
	public static function on_order_removed( $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || $order instanceof WC_Order_Refund ) {
			return;
		}
		// Removed like a cancel: what it spent comes back and what it earned
		// goes. Restoring it from the trash puts its status back, which takes
		// the cashback again and earns again.
		Wpz_Cr_Refunds::sync_earn( $order, false, 0 );
		if ( Wpz_Cr_Ledger::order_spend( $order->get_id() )['net'] > 0 ) {
			self::sync_order( $order, 0 );
		}
	}

	/**
	 * @param WC_Order $order Order about to be paid from the "Pay for order" page.
	 */
	public static function on_pay_for_order( $order ): void {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		// About to be paid: whatever its status says now (failed, pending), the
		// cashback line on it must be covered.
		$target = Wpz_Cr_Refunds::after_refunds( $order, self::order_coupon_amount( $order ) );
		if ( $target <= 0 || Wpz_Cr_Ledger::order_spend( $order->get_id() )['net'] >= $target ) {
			return;
		}
		$result = self::sync_order( $order, $target );
		if ( is_wp_error( $result ) && function_exists( 'wc_add_notice' ) ) {
			wc_add_notice( __( 'Your cashback balance no longer covers the cashback on this order. Please place a new order.', 'zealot-cashback-rewards-for-woocommerce' ), 'error' );
		}
	}

	/* ---------------------------------------------------------------------
	 * Classic cart/checkout form (block cart/checkout use the Store API panel)
	 * ------------------------------------------------------------------ */

	public static function render_classic_form(): void {
		if ( ! Wpz_Cr_Settings::is_enabled() || ! WC()->cart ) {
			return;
		}
		$earn_message = Wpz_Cr_Display::cart_message();
		$limit        = is_user_logged_in() ? self::limit_for_current_cart() : array( 'max' => 0, 'reason' => '', 'available' => 0 );
		$applied      = is_user_logged_in() ? self::applied_amount() : 0;
		if ( $limit['available'] <= 0 && $applied <= 0 ) {
			if ( '' !== $earn_message ) {
				$text = is_user_logged_in()
					? esc_html( $earn_message )
					: Wpz_Cr_Display::guest_html( Wpz_Cr_Display::cart_earn(), is_checkout() ? 'checkout' : 'cart' );
				echo '<div class="wpz-cr-earn-cart woocommerce-info" style="display:block">' . wp_kses( str_replace( '<a href', '<a style="text-decoration:underline;font-weight:600" href', $text ), array( 'a' => array( 'href' => true, 'style' => true ) ) ) . '</div>';
			}
			return;
		}
		wc_get_template(
			'cart/cashback-form.php',
			array(
				'available' => $limit['available'],
				'max'       => $limit['max'],
				'applied'   => $applied,
				'reason'    => $limit['max'] > 0 ? '' : self::reason_message( $limit['reason'], Wpz_Cr_Settings::get() ),
				'earn'      => $earn_message,
			),
			'zealot-cashback-rewards/',
			WPZ_CR_PLUGIN_DIR . 'templates/'
		);
	}

	public static function handle_classic_form(): void {
		if ( ! isset( $_POST['wpz_cr_action'], $_POST['_wpz_cr_nonce'] ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpz_cr_nonce'] ) ), 'wpz_cr_redeem' ) || ! WC()->cart ) {
			return;
		}
		$action = sanitize_key( wp_unslash( $_POST['wpz_cr_action'] ) );
		if ( 'remove' === $action ) {
			self::remove_request();
		} else {
			$input  = 'all' === $action ? 'all' : ( isset( $_POST['wpz_cr_amount'] ) ? sanitize_text_field( wp_unslash( $_POST['wpz_cr_amount'] ) ) : '' );
			$result = self::set_request( $input );
			if ( is_wp_error( $result ) ) {
				wc_add_notice( $result->get_error_message(), 'error' );
			}
		}
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : wc_get_cart_url() );
		exit;
	}
}
