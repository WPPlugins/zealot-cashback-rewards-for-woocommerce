<?php
/**
 * Works out how much cashback an order earns.
 *
 * Split in two on purpose. compute() is pure: it takes plain numbers in minor
 * units plus the settings and returns the result, so every earning option can
 * be unit-tested without WordPress. from_order() is the thin adapter that reads
 * a WC_Order into that shape.
 */

defined( 'ABSPATH' ) || exit;

class Wpz_Cr_Calculator {

	/**
	 * @param array $input {
	 *   @type array $lines            Each: total, subtotal, tax, subtotal_tax (minor), eligible (bool),
	 *                                 percent (optional, times PERCENT_SCALE; default: the store rate).
	 *   @type int   $shipping         Shipping total, minor.
	 *   @type int   $shipping_tax     Shipping tax, minor.
	 *   @type int   $fees             Fee totals (can be negative), minor.
	 *   @type int   $fees_tax         Fee tax, minor.
	 *   @type int   $cashback_used    Cashback redeemed on this order, before tax, minor.
	 *   @type int   $cashback_used_tax Tax on that discount, minor.
	 *   @type int   $gift_card_paid   Amount paid with gift cards, minor.
	 * }
	 * @param array $s Settings (see Wpz_Cr_Settings::defaults()).
	 * @return array { base: int, amount: int, reason: string, percent: int } percent is the effective rate used (times PERCENT_SCALE).
	 */
	public static function compute( array $input, array $s ): array {
		$after_discount = 'before_discount' !== ( $s['base'] ?? 'after_discount' );
		$include_tax    = 'yes' === ( $s['include_tax'] ?? 'no' );

		$store_pct = max( 0, (int) Wpz_Cr_Money::parse_percent( $s['percent'] ?? '0' ) );

		// Each line may carry its own rate (wpz_cr_line_percent). Sum line base
		// times rate exactly, so mixed rates are rounded once, never per line.
		$base     = 0;
		$weighted = 0;
		foreach ( (array) ( $input['lines'] ?? array() ) as $line ) {
			if ( empty( $line['eligible'] ) ) {
				continue;
			}
			$line_base = (int) ( $after_discount ? ( $line['total'] ?? 0 ) : ( $line['subtotal'] ?? 0 ) );
			if ( $include_tax ) {
				$line_base += (int) ( $after_discount ? ( $line['tax'] ?? 0 ) : ( $line['subtotal_tax'] ?? 0 ) );
			}
			$line_pct  = isset( $line['percent'] ) ? min( 100 * Wpz_Cr_Money::PERCENT_SCALE, max( 0, (int) $line['percent'] ) ) : $store_pct;
			$base     += $line_base;
			$weighted += $line_base * $line_pct;
		}
		$lines_base = $base;
		if ( $base <= 0 ) {
			return array( 'base' => 0, 'amount' => 0, 'reason' => 'no_eligible_items', 'percent' => $store_pct );
		}

		// "Before discounts" adds the discounts back, but cashback spent on this
		// order must still come off: otherwise spending cashback earns cashback.
		// cashback_used is the discount before tax; its tax comes off only
		// when tax is part of the base, so the base is what was really paid.
		if ( ! $after_discount ) {
			$base -= (int) ( $input['cashback_used'] ?? 0 );
			if ( $include_tax ) {
				$base -= (int) ( $input['cashback_used_tax'] ?? 0 );
			}
		}

		$extra = 0; // Shipping and fees, earned at the store rate.
		if ( 'yes' === ( $s['include_shipping'] ?? 'no' ) ) {
			$extra += (int) ( $input['shipping'] ?? 0 );
			if ( $include_tax ) {
				$extra += (int) ( $input['shipping_tax'] ?? 0 );
			}
		}
		if ( 'yes' === ( $s['include_fees'] ?? 'no' ) ) {
			$extra += (int) ( $input['fees'] ?? 0 );
			if ( $include_tax ) {
				$extra += (int) ( $input['fees_tax'] ?? 0 );
			}
		}
		$base += $extra;
		if ( 'yes' !== ( $s['earn_on_gift_card_paid'] ?? 'yes' ) ) {
			$base -= (int) ( $input['gift_card_paid'] ?? 0 );
		}

		$base = max( 0, $base );

		$min = (int) ( $s['min_order_minor'] ?? 0 );
		$percent = self::effective_percent( $weighted, $lines_base, $extra, $store_pct );
		if ( $base <= 0 || ( $min > 0 && $base < $min ) ) {
			return array( 'base' => $base, 'amount' => 0, 'reason' => 'below_minimum', 'percent' => $percent );
		}

		$amount = Wpz_Cr_Money::percent_of( $base, $percent, (string) ( $s['rounding'] ?? Wpz_Cr_Money::ROUND_NEAREST ) );

		$cap = (int) ( $s['max_per_order_minor'] ?? 0 );
		if ( $cap > 0 && $amount > $cap ) {
			return array( 'base' => $base, 'amount' => $cap, 'reason' => 'capped', 'percent' => $percent );
		}
		return array( 'base' => $base, 'amount' => $amount, 'reason' => $amount > 0 ? 'ok' : 'zero', 'percent' => $percent );
	}

	/**
	 * The order's rate when lines have their own rates: the average of the line
	 * rates weighted by each line's base, with shipping and fees at the store
	 * rate. Deductions (cashback spent, gift cards) then scale every part
	 * alike. With one rate everywhere it is exactly that rate, so a store
	 * without per-line rates gets the same amount to the cent as before.
	 *
	 * @param int $weighted   Sum of line base times line rate.
	 * @param int $lines_base Sum of line bases.
	 * @param int $extra      Shipping and fees in the base (may be negative).
	 * @param int $store_pct  Store rate, times PERCENT_SCALE.
	 */
	public static function effective_percent( int $weighted, int $lines_base, int $extra, int $store_pct ): int {
		$den = $lines_base + $extra;
		$num = $weighted + $extra * $store_pct;
		if ( $den <= 0 ) {
			return $store_pct;
		}
		if ( $num <= 0 ) {
			return 0;
		}
		return Wpz_Cr_Money::div_round( $num, $den );
	}

	/**
	 * Cashback rate for one product line, times PERCENT_SCALE. The store rate,
	 * unless something hooked to wpz_cr_line_percent changes it (an add-on's
	 * campaign, tier or role rate). Clamped to 0..100%.
	 *
	 * @param WC_Product|null $product Product, or null for a deleted one.
	 * @param array           $s       Settings.
	 * @param array           $context {
	 *   @type string $where   product | cart | order.
	 *   @type int    $user_id Customer (0 for a guest).
	 *   @type mixed  $source  WC_Cart, WC_Order or null; $item the cart item or order item.
	 * }
	 */
	public static function line_percent( $product, array $s, array $context ): int {
		$store = max( 0, (int) Wpz_Cr_Money::parse_percent( $s['percent'] ?? '0' ) );
		$pct   = (int) apply_filters( 'wpz_cr_line_percent', $store, $product, $context, $s );
		return min( 100 * Wpz_Cr_Money::PERCENT_SCALE, max( 0, $pct ) );
	}

	/**
	 * How much cashback may be spent on a cart. Pure, for tests.
	 *
	 * @param int   $available Customer's available balance, minor.
	 * @param int   $subtotal  Cart items subtotal the discount can come off, minor.
	 * @param array $s         Settings.
	 * @return array { max: int, reason: string } reason is ok | no_balance | below_min_balance | below_min_subtotal
	 */
	public static function redeem_limit( int $available, int $subtotal, array $s ): array {
		if ( $available <= 0 ) {
			return array( 'max' => 0, 'reason' => 'no_balance' );
		}
		$min_sub = (int) ( $s['redeem_min_subtotal_minor'] ?? 0 );
		if ( $subtotal <= 0 || ( $min_sub > 0 && $subtotal < $min_sub ) ) {
			return array( 'max' => 0, 'reason' => 'below_min_subtotal' );
		}
		$pct = Wpz_Cr_Money::parse_percent( $s['redeem_max_percent'] ?? '100' );
		$pct = ( null === $pct || $pct <= 0 ) ? 100 * Wpz_Cr_Money::PERCENT_SCALE : $pct;
		$max = min( $available, Wpz_Cr_Money::percent_of( $subtotal, $pct, Wpz_Cr_Money::ROUND_DOWN ) );

		$cap = (int) ( $s['redeem_max_minor'] ?? 0 );
		if ( $cap > 0 ) {
			$max = min( $max, $cap );
		}
		$min = (int) ( $s['redeem_min_minor'] ?? 0 );
		if ( $min > 0 && $max < $min ) {
			return array( 'max' => 0, 'reason' => $available < $min ? 'below_min_balance' : 'below_min_subtotal' );
		}
		return array( 'max' => $max, 'reason' => 'ok' );
	}

	/** Read the current cart (after totals are calculated) into compute()'s input shape. */
	public static function from_cart( WC_Cart $cart, array $s ): array {
		$d     = wc_get_price_decimals();
		$lines = array();
		foreach ( $cart->get_cart() as $line ) {
			$lines[] = array(
				'total'        => Wpz_Cr_Money::from_float( $line['line_total'] ?? 0, $d ),
				'subtotal'     => Wpz_Cr_Money::from_float( $line['line_subtotal'] ?? 0, $d ),
				'tax'          => Wpz_Cr_Money::from_float( $line['line_tax'] ?? 0, $d ),
				'subtotal_tax' => Wpz_Cr_Money::from_float( $line['line_subtotal_tax'] ?? 0, $d ),
				'eligible'     => self::is_eligible_product( $line['data'] ?? null, $s ),
				'percent'      => self::line_percent( $line['data'] ?? null, $s, array( 'where' => 'cart', 'user_id' => get_current_user_id(), 'source' => $cart, 'item' => $line ) ),
			);
		}
		return array(
			'lines'          => $lines,
			'shipping'       => Wpz_Cr_Money::from_float( $cart->get_shipping_total(), $d ),
			'shipping_tax'   => Wpz_Cr_Money::from_float( $cart->get_shipping_tax(), $d ),
			'fees'           => Wpz_Cr_Money::from_float( $cart->get_fee_total(), $d ),
			'fees_tax'       => Wpz_Cr_Money::from_float( $cart->get_fee_tax(), $d ),
			'cashback_used'     => $cart->has_discount( Wpz_Cr_Redeem::code() ) ? Wpz_Cr_Money::from_float( $cart->get_coupon_discount_amount( Wpz_Cr_Redeem::code(), true ), $d ) : 0,
			'cashback_used_tax' => $cart->has_discount( Wpz_Cr_Redeem::code() ) ? Wpz_Cr_Money::from_float( $cart->get_coupon_discount_tax_amount( Wpz_Cr_Redeem::code() ), $d ) : 0,
			'gift_card_paid' => 0, // Estimate only; the order-time calculation is exact.
		);
	}

	/** Read a WC_Order into compute()'s input shape. */
	public static function from_order( WC_Order $order, array $s ): array {
		$d     = wc_get_price_decimals();
		$lines = array();

		foreach ( $order->get_items( 'line_item' ) as $item ) {
			/** @var WC_Order_Item_Product $item */
			$product  = $item->get_product();
			$lines[] = array(
				'total'        => Wpz_Cr_Money::from_float( $item->get_total(), $d ),
				'subtotal'     => Wpz_Cr_Money::from_float( $item->get_subtotal(), $d ),
				'tax'          => Wpz_Cr_Money::from_float( $item->get_total_tax(), $d ),
				'subtotal_tax' => Wpz_Cr_Money::from_float( $item->get_subtotal_tax(), $d ),
				'eligible'     => self::is_eligible_product( $product, $s ),
				'percent'      => self::line_percent( $product instanceof WC_Product ? $product : null, $s, array( 'where' => 'order', 'user_id' => (int) $order->get_customer_id(), 'source' => $order, 'item' => $item ) ),
			);
		}

		$fees = 0;
		$fees_tax = 0;
		foreach ( $order->get_items( 'fee' ) as $fee ) {
			$fees     += Wpz_Cr_Money::from_float( $fee->get_total(), $d );
			$fees_tax += Wpz_Cr_Money::from_float( $fee->get_total_tax(), $d );
		}

		// The cashback line's discount, split into before tax and tax, like the lines.
		$cb_used = 0;
		$cb_tax  = 0;
		foreach ( $order->get_items( 'coupon' ) as $item ) {
			if ( wc_format_coupon_code( $item->get_code() ) === Wpz_Cr_Redeem::code() ) {
				$cb_used = Wpz_Cr_Money::from_float( $item->get_discount(), $d );
				$cb_tax  = Wpz_Cr_Money::from_float( $item->get_discount_tax(), $d );
			}
		}

		$gift = 0;
		foreach ( $order->get_items( 'gift_card' ) as $gc ) {
			if ( is_callable( array( $gc, 'get_amount' ) ) ) {
				$gift += Wpz_Cr_Money::from_float( $gc->get_amount(), $d );
			}
		}

		return array(
			'lines'          => $lines,
			'shipping'       => Wpz_Cr_Money::from_float( $order->get_shipping_total(), $d ),
			'shipping_tax'   => Wpz_Cr_Money::from_float( $order->get_shipping_tax(), $d ),
			'fees'           => $fees,
			'fees_tax'       => $fees_tax,
			'cashback_used'     => $cb_used,
			'cashback_used_tax' => $cb_tax,
			'gift_card_paid' => $gift,
		);
	}

	/** Category, product and gift-card exclusions. */
	public static function is_eligible_product( $product, array $s ): bool {
		if ( ! $product instanceof WC_Product ) {
			return true; // Deleted product: the line was still paid for.
		}
		$id        = $product->get_id();
		$parent_id = $product->get_parent_id();

		$excluded_products = array_map( 'intval', (array) ( $s['exclude_products'] ?? array() ) );
		if ( in_array( $id, $excluded_products, true ) || ( $parent_id && in_array( $parent_id, $excluded_products, true ) ) ) {
			return false;
		}

		$excluded_cats = array_map( 'intval', (array) ( $s['exclude_categories'] ?? array() ) );
		if ( $excluded_cats ) {
			$cats = wc_get_product_cat_ids( $parent_id ? $parent_id : $id );
			if ( array_intersect( $excluded_cats, array_map( 'intval', $cats ) ) ) {
				return false;
			}
		}

		if ( 'yes' !== ( $s['gift_card_purchases_earn'] ?? 'no' ) && self::is_gift_card( $product ) ) {
			return false;
		}

		return (bool) apply_filters( 'wpz_cr_product_is_eligible', true, $product, $s );
	}

	/** Gift card products from the common gift card plugins. */
	public static function is_gift_card( WC_Product $product ): bool {
		if ( class_exists( 'WC_GC_Gift_Card_Product' ) && is_callable( array( 'WC_GC_Gift_Card_Product', 'is_gift_card' ) ) ) {
			if ( WC_GC_Gift_Card_Product::is_gift_card( $product ) ) {
				return true;
			}
		}
		$check = $product->get_parent_id() ? wc_get_product( $product->get_parent_id() ) : $product;
		$type  = $check ? $check->get_type() : '';
		$is    = in_array( $type, array( 'pw-gift-card', 'gift-card' ), true );
		return (bool) apply_filters( 'wpz_cr_is_gift_card', $is, $product );
	}
}
