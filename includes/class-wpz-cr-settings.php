<?php
/**
 * Settings: one option array, defaults, and sanitising.
 *
 * Money settings are stored as the decimal string the admin typed ("5.00") and
 * converted to minor units on read, so changing the store's currency decimals
 * later does not silently rescale them.
 */

defined( 'ABSPATH' ) || exit;

class Wpz_Cr_Settings {

	const OPTION = 'wpz_cr_settings';

	public static function defaults(): array {
		return array(
			// Off until the admin has reviewed the settings, so installing the
			// plugin never starts paying out on its own (and so a store moving
			// from another rewards plugin can install, migrate, then switch on).
			'enabled'                  => 'no',
			'percent'                  => '10',
			'base'                     => 'after_discount',
			'include_shipping'         => 'no',
			'include_tax'              => 'no',
			'include_fees'             => 'no',
			'rounding'                 => Wpz_Cr_Money::ROUND_NEAREST,
			'min_order'                => '',
			'max_per_order'            => '',
			'award_statuses'           => array( 'completed' ),
			'exclude_categories'       => array(),
			'exclude_products'         => array(),
			'exclude_roles'            => array(),
			'gift_card_purchases_earn' => 'no',
			'earn_on_gift_card_paid'   => 'yes',
			'window_days'              => 14,
			'redeem_min'               => '',
			'redeem_max'               => '',
			'redeem_max_percent'       => '100',
			'redeem_min_subtotal'      => '',
			'myaccount_enabled'        => 'yes',
			'myaccount_title'          => '',
			'show_product_message'     => 'yes',
			'show_cart_message'        => 'yes',
			'show_order_message'       => 'yes',
		);
	}

	/** Settings with money values also available in minor units. */
	public static function get(): array {
		$saved = get_option( self::OPTION, array() );
		$s     = wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );

		$d = wc_get_price_decimals();
		$s['min_order_minor']     = (int) Wpz_Cr_Money::parse( (string) $s['min_order'], $d, '.', '' );
		$s['max_per_order_minor'] = (int) Wpz_Cr_Money::parse( (string) $s['max_per_order'], $d, '.', '' );
		$s['redeem_min_minor']          = (int) Wpz_Cr_Money::parse( (string) $s['redeem_min'], $d, '.', '' );
		$s['redeem_max_minor']          = (int) Wpz_Cr_Money::parse( (string) $s['redeem_max'], $d, '.', '' );
		$s['redeem_min_subtotal_minor'] = (int) Wpz_Cr_Money::parse( (string) $s['redeem_min_subtotal'], $d, '.', '' );
		return $s;
	}

	/**
	 * Settings that change My Account endpoints need a rewrite flush on the
	 * next load. Hooked for every save, admin screen or WP-CLI alike.
	 *
	 * @param mixed $old Previous value.
	 * @param mixed $new New value.
	 */
	public static function on_update( $old, $new ): void {
		$old = is_array( $old ) ? $old : array();
		$new = is_array( $new ) ? $new : array();
		foreach ( array( 'enabled', 'myaccount_enabled' ) as $k ) {
			if ( ( $old[ $k ] ?? '' ) !== ( $new[ $k ] ?? '' ) ) {
				update_option( Wpz_Cr_Install::OPT_FLUSH, 'yes', false );
				return;
			}
		}
	}

	public static function is_enabled(): bool {
		$s = self::get();
		return 'yes' === $s['enabled'];
	}

	/** The "Cashback" label customers see; translatable default. */
	public static function myaccount_title(): string {
		$s = self::get();
		return '' !== trim( (string) $s['myaccount_title'] ) ? (string) $s['myaccount_title'] : __( 'Cashback', 'zealot-cashback-rewards-for-woocommerce' );
	}

	/**
	 * Sanitize callback for register_setting().
	 *
	 * @param mixed $in Raw POSTed array.
	 */
	public static function sanitize( $in ): array {
		$in  = is_array( $in ) ? $in : array();
		$def = self::defaults();
		$out = array();

		foreach ( array( 'enabled', 'include_shipping', 'include_tax', 'include_fees', 'gift_card_purchases_earn', 'earn_on_gift_card_paid', 'myaccount_enabled', 'show_product_message', 'show_cart_message', 'show_order_message' ) as $k ) {
			$out[ $k ] = ( isset( $in[ $k ] ) && 'yes' === $in[ $k ] ) ? 'yes' : 'no';
		}

		$pct = Wpz_Cr_Money::parse_percent( $in['percent'] ?? '' );
		if ( null === $pct || $pct > 100 * Wpz_Cr_Money::PERCENT_SCALE ) {
			add_settings_error( self::OPTION, 'percent', __( 'Cashback percentage must be a number from 0 to 100. The previous value was kept.', 'zealot-cashback-rewards-for-woocommerce' ) );
			$prev           = self::get();
			$out['percent'] = $prev['percent'];
		} else {
			$out['percent'] = rtrim( rtrim( number_format( $pct / Wpz_Cr_Money::PERCENT_SCALE, 4, '.', '' ), '0' ), '.' );
		}

		$out['base']     = ( isset( $in['base'] ) && 'before_discount' === $in['base'] ) ? 'before_discount' : 'after_discount';
		$out['rounding'] = ( isset( $in['rounding'] ) && in_array( $in['rounding'], array( 'nearest', 'down', 'up' ), true ) ) ? $in['rounding'] : 'nearest';

		$d = wc_get_price_decimals();
		foreach ( array( 'min_order', 'max_per_order', 'redeem_min', 'redeem_max', 'redeem_min_subtotal' ) as $k ) {
			$raw = isset( $in[ $k ] ) ? sanitize_text_field( (string) $in[ $k ] ) : '';
			if ( '' === trim( $raw ) ) {
				$out[ $k ] = '';
				continue;
			}
			$minor     = Wpz_Cr_Money::parse( $raw, $d, wc_get_price_decimal_separator(), wc_get_price_thousand_separator() );
			$out[ $k ] = null === $minor ? '' : Wpz_Cr_Money::to_decimal( $minor, $d );
		}

		$statuses = array_keys( wc_get_order_statuses() );
		$out['award_statuses'] = array_values(
			array_filter(
				array_map( 'sanitize_key', (array) ( $in['award_statuses'] ?? array() ) ),
				static function ( $st ) use ( $statuses ) {
					return in_array( 'wc-' . $st, $statuses, true );
				}
			)
		);
		if ( ! $out['award_statuses'] ) {
			$out['award_statuses'] = $def['award_statuses'];
		}

		$out['exclude_categories'] = array_values( array_filter( array_map( 'absint', (array) ( $in['exclude_categories'] ?? array() ) ) ) );
		$products_raw              = $in['exclude_products'] ?? array();
		if ( is_string( $products_raw ) ) {
			$products_raw = preg_split( '/[\s,]+/', $products_raw );
		}
		$out['exclude_products'] = array_values( array_unique( array_filter( array_map( 'absint', (array) $products_raw ) ) ) );

		$roles                = array_keys( wp_roles()->get_names() );
		$out['exclude_roles'] = array_values( array_intersect( array_map( 'sanitize_key', (array) ( $in['exclude_roles'] ?? array() ) ), $roles ) );

		$out['window_days'] = min( 365, absint( $in['window_days'] ?? $def['window_days'] ) );

		$rpct = Wpz_Cr_Money::parse_percent( $in['redeem_max_percent'] ?? '100' );
		$rpct = ( null === $rpct || $rpct <= 0 || $rpct > 100 * Wpz_Cr_Money::PERCENT_SCALE ) ? 100 * Wpz_Cr_Money::PERCENT_SCALE : $rpct;
		$out['redeem_max_percent'] = rtrim( rtrim( number_format( $rpct / Wpz_Cr_Money::PERCENT_SCALE, 4, '.', '' ), '0' ), '.' );

		$out['myaccount_title'] = isset( $in['myaccount_title'] ) ? sanitize_text_field( (string) $in['myaccount_title'] ) : '';

		return $out;
	}
}
