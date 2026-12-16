<?php
/**
 * "Earn $X cashback" messages: product page, cart and checkout (classic; the
 * blocks get theirs through the Store API panel), thank-you page and the
 * customer's order emails.
 */

defined( 'ABSPATH' ) || exit;

class Wpz_Cr_Display {

	public static function init(): void {
		add_action( 'woocommerce_single_product_summary', array( __CLASS__, 'product_message' ), 31 );
		add_filter( 'woocommerce_available_variation', array( __CLASS__, 'variation_data' ), 10, 3 );
		add_action( 'woocommerce_thankyou', array( __CLASS__, 'thankyou_message' ), 5 );
		add_action( 'woocommerce_email_after_order_table', array( __CLASS__, 'email_message' ), 5, 4 );
	}

	private static function on( string $key ): bool {
		$s = Wpz_Cr_Settings::get();
		return 'yes' === $s['enabled'] && 'yes' === ( $s[ $key ] ?? 'no' );
	}

	/** Cashback one unit of a product earns at its current price. */
	public static function product_earn( WC_Product $product ): int {
		$s = Wpz_Cr_Settings::get();
		if ( ! Wpz_Cr_Calculator::is_eligible_product( $product, $s ) ) {
			return 0;
		}
		if ( is_user_logged_in() && Wpz_Cr_Earn::user_is_excluded( get_current_user_id(), $s ) ) {
			return 0;
		}
		$price = 'yes' === $s['include_tax'] ? wc_get_price_including_tax( $product ) : wc_get_price_excluding_tax( $product );
		$base  = Wpz_Cr_Money::from_float( $price, wc_get_price_decimals() );
		$pct   = Wpz_Cr_Calculator::line_percent( $product, $s, array( 'where' => 'product', 'user_id' => get_current_user_id(), 'source' => null, 'item' => null ) );
		$earn  = Wpz_Cr_Money::percent_of( $base, $pct, (string) $s['rounding'] );
		$cap   = (int) $s['max_per_order_minor'];
		return $cap > 0 ? min( $earn, $cap ) : $earn;
	}

	public static function earn_text( int $amount, ?WC_Product $product = null ): string {
		/* translators: %s: amount */
		$text = sprintf( __( 'Earn %s cashback', 'zealot-cashback-rewards-for-woocommerce' ), Wpz_Cr_Redeem::plain_price( $amount ) );
		return self::filter_message( $text, $amount, 'product', $product );
	}

	/**
	 * Every "earn" sentence passes through wpz_cr_earn_message, so an add-on can
	 * name a campaign ("Earn $4.00 cashback, double this weekend"). Plain text.
	 *
	 * @param string $text   The sentence.
	 * @param int    $amount Amount in it, minor units (0 when it shows a rate).
	 * @param string $where  product | cart | order.
	 * @param mixed  $object WC_Product, WC_Cart or WC_Order.
	 */
	public static function filter_message( string $text, int $amount, string $where, $object ): string {
		return (string) apply_filters( 'wpz_cr_earn_message', $text, $amount, $where, $object );
	}

	/** A rate times PERCENT_SCALE as people write it: 10, 12.5. */
	public static function percent_text( int $scaled ): string {
		$text = Wpz_Cr_Money::to_decimal( $scaled, 4 );
		return false !== strpos( $text, '.' ) ? rtrim( rtrim( $text, '0' ), '.' ) : $text;
	}

	public static function product_message(): void {
		global $product;
		if ( ! self::on( 'show_product_message' ) || ! $product instanceof WC_Product ) {
			return;
		}
		$s = Wpz_Cr_Settings::get();
		if ( $product->is_type( 'variable' ) ) {
			// Exact amount appears once a variation is chosen (variation_data + script).
			if ( ! Wpz_Cr_Calculator::is_eligible_product( $product, $s ) ) {
				return;
			}
			$pct = Wpz_Cr_Calculator::line_percent( $product, $s, array( 'where' => 'product', 'user_id' => get_current_user_id(), 'source' => null, 'item' => null ) );
			if ( $pct <= 0 ) {
				return;
			}
			/* translators: %s: percentage */
			$text = self::filter_message( sprintf( __( 'Earn %s%% cashback', 'zealot-cashback-rewards-for-woocommerce' ), self::percent_text( $pct ) ), 0, 'product', $product );
		} else {
			$amount = self::product_earn( $product );
			if ( $amount <= 0 ) {
				return;
			}
			$text = self::earn_text( $amount, $product );
		}
		printf(
			'<p class="wpz-cr-earn" data-default="%1$s"><span class="wpz-cr-earn__text">%1$s</span></p>',
			esc_html( $text )
		);
		if ( $product->is_type( 'variable' ) ) {
			wp_add_inline_script(
				'wc-add-to-cart-variation',
				'jQuery(function($){var $m=$(".wpz-cr-earn");if(!$m.length)return;$("form.variations_form").on("found_variation",function(e,v){$m.find(".wpz-cr-earn__text").text(v&&v.wpz_cr_earn?v.wpz_cr_earn:$m.data("default"));$m.toggle(!!(v&&v.wpz_cr_earn));}).on("reset_data",function(){$m.find(".wpz-cr-earn__text").text($m.data("default"));$m.show();});});'
			);
		}
	}

	/**
	 * @param array                $data      Variation data for the add-to-cart form.
	 * @param WC_Product           $parent    Parent product.
	 * @param WC_Product_Variation $variation Variation.
	 */
	public static function variation_data( $data, $parent, $variation ) {
		if ( self::on( 'show_product_message' ) && $variation instanceof WC_Product ) {
			$amount              = self::product_earn( $variation );
			$data['wpz_cr_earn'] = $amount > 0 ? self::earn_text( $amount, $variation ) : '';
		}
		return $data;
	}

	/** Cart estimate, for the classic form and the block panel. */
	public static function cart_earn(): int {
		if ( ! WC()->cart || ! Wpz_Cr_Settings::is_enabled() ) {
			return 0;
		}
		$s = Wpz_Cr_Settings::get();
		if ( is_user_logged_in() && Wpz_Cr_Earn::user_is_excluded( get_current_user_id(), $s ) ) {
			return 0;
		}
		return Wpz_Cr_Calculator::compute( Wpz_Cr_Calculator::from_cart( WC()->cart, $s ), $s )['amount'];
	}

	/** One line for cart and checkout; guests are told an account is needed. */
	public static function cart_message(): string {
		if ( ! self::on( 'show_cart_message' ) ) {
			return '';
		}
		$amount = self::cart_earn();
		if ( $amount <= 0 ) {
			return '';
		}
		if ( ! is_user_logged_in() ) {
			return wp_strip_all_tags( self::guest_template( $amount ) );
		}
		/* translators: %s: amount */
		return self::filter_message( sprintf( __( 'You will earn %s cashback with this order.', 'zealot-cashback-rewards-for-woocommerce' ), Wpz_Cr_Redeem::plain_price( $amount ) ), $amount, 'cart', WC()->cart );
	}

	/**
	 * The guest sentence with <login> and <register> markers, the shape the
	 * block panel needs for createInterpolateElement. Without sign-up on the
	 * site there is no <register> part.
	 */
	public static function guest_template( int $amount ): string {
		$price = Wpz_Cr_Redeem::plain_price( $amount );
		return Wpz_Cr_Return::can_register()
			/* translators: %s: amount. Keep the <login></login> and <register></register> markers around the words that become links. */
			? sprintf( __( '<login>Log in</login> or <register>create an account</register> to earn %s cashback on this order.', 'zealot-cashback-rewards-for-woocommerce' ), $price )
			/* translators: %s: amount. Keep the <login></login> markers around the words that become a link. */
			: sprintf( __( '<login>Log in</login> to earn %s cashback on this order.', 'zealot-cashback-rewards-for-woocommerce' ), $price );
	}

	/** The guest sentence as HTML with real links, for classic cart and checkout. */
	public static function guest_html( int $amount, string $return ): string {
		$html = esc_html( self::guest_template( $amount ) );
		$html = str_replace( array( '&lt;login&gt;', '&lt;/login&gt;' ), array( '<a href="' . esc_url( Wpz_Cr_Return::link( 'login', $return ) ) . '">', '</a>' ), $html );
		$html = str_replace( array( '&lt;register&gt;', '&lt;/register&gt;' ), array( '<a href="' . esc_url( Wpz_Cr_Return::link( 'register', $return ) ) . '">', '</a>' ), $html );
		return $html;
	}

	/** What the order earned, or will earn, in words. Empty when nothing. */
	public static function order_message( WC_Order $order ): string {
		if ( ! $order->get_customer_id() || in_array( $order->get_status(), Wpz_Cr_Refunds::NO_EARN_STATUSES, true ) ) {
			return '';
		}
		$earned = (string) $order->get_meta( Wpz_Cr_Earn::META_EARNED );
		if ( '' !== $earned ) {
			$state = Wpz_Cr_Refunds::earn_state( $order );
			if ( $state['effective'] <= 0 ) {
				return '';
			}
			if ( $state['pending_id'] ) {
				/* translators: 1: amount, 2: date */
				return sprintf( __( 'You earned %1$s cashback with this order. You can spend it from %2$s.', 'zealot-cashback-rewards-for-woocommerce' ), Wpz_Cr_Redeem::plain_price( $state['effective'] ), Wpz_Cr_Plugin::date( $state['pending_at'] ) );
			}
			/* translators: %s: amount */
			return sprintf( __( 'You earned %s cashback with this order. It is ready to spend.', 'zealot-cashback-rewards-for-woocommerce' ), Wpz_Cr_Redeem::plain_price( $state['effective'] ) );
		}
		if ( ! Wpz_Cr_Settings::is_enabled() ) {
			return '';
		}
		$s = Wpz_Cr_Settings::get();
		if ( Wpz_Cr_Earn::user_is_excluded( (int) $order->get_customer_id(), $s ) ) {
			return '';
		}
		$amount = Wpz_Cr_Refunds::after_refunds( $order, Wpz_Cr_Calculator::compute( Wpz_Cr_Calculator::from_order( $order, $s ), $s )['amount'] );
		if ( $amount <= 0 ) {
			return '';
		}
		/* translators: %s: amount */
		return self::filter_message( sprintf( __( 'You will earn %s cashback when your order is complete.', 'zealot-cashback-rewards-for-woocommerce' ), Wpz_Cr_Redeem::plain_price( $amount ) ), $amount, 'order', $order );
	}

	public static function thankyou_message( $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! self::on( 'show_order_message' ) || ! $order instanceof WC_Order ) {
			return;
		}
		$msg = self::order_message( $order );
		if ( '' !== $msg ) {
			echo '<p class="wpz-cr-order-message woocommerce-info" style="display:block">' . esc_html( $msg ) . '</p>';
		}
	}

	/**
	 * @param WC_Order $order         Order.
	 * @param bool     $sent_to_admin Admin copy.
	 * @param bool     $plain_text    Plain-text email.
	 * @param WC_Email $email         Email object.
	 */
	public static function email_message( $order, $sent_to_admin = false, $plain_text = false, $email = null ): void {
		if ( $sent_to_admin || ! $order instanceof WC_Order || ! self::on( 'show_order_message' ) ) {
			return;
		}
		$msg = self::order_message( $order );
		if ( '' === $msg ) {
			return;
		}
		if ( $plain_text ) {
			echo "\n" . esc_html( $msg ) . "\n\n";
		} else {
			echo '<p style="margin:0 0 16px">' . esc_html( $msg ) . '</p>';
		}
	}
}
