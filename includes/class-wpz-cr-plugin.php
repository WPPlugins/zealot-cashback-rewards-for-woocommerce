<?php
/**
 * Wiring and small shared helpers.
 */

defined( 'ABSPATH' ) || exit;

class Wpz_Cr_Plugin {

	public static function boot(): void {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		Wpz_Cr_Install::maybe_upgrade();
		Wpz_Cr_Earn::init();
		Wpz_Cr_Account::init();
		Wpz_Cr_Redeem::init();
		Wpz_Cr_Refunds::init();
		Wpz_Cr_Display::init();
		Wpz_Cr_Return::init();
		Wpz_Cr_Emails::init();
		Wpz_Cr_Import::init();
		Wpz_Cr_Store_Api::init();
		// MailPoet tags: only when MailPoet is active, so nothing loads otherwise.
		if ( defined( 'MAILPOET_VERSION' ) ) {
			require_once WPZ_CR_PLUGIN_DIR . 'includes/class-wpz-cr-mailpoet.php';
			Wpz_Cr_Mailpoet::init();
		}
		if ( is_admin() ) {
			Wpz_Cr_Admin::init();
		}
		add_action( 'init', array( 'Wpz_Cr_Install', 'maybe_flush_rewrites' ), 99 );
		add_action( 'update_option_' . Wpz_Cr_Settings::OPTION, array( 'Wpz_Cr_Settings', 'on_update' ), 10, 2 );
		add_action( 'add_option_' . Wpz_Cr_Settings::OPTION, static function ( $name, $value ) {
			Wpz_Cr_Settings::on_update( array(), $value );
		}, 10, 2 );
	}

	/** Minor units as a formatted store price (HTML from wc_price()). */
	public static function price( int $minor ): string {
		return wc_price( (float) Wpz_Cr_Money::to_decimal( $minor, wc_get_price_decimals() ) );
	}

	/** Minor units as a plain decimal for an input's value attribute. */
	public static function decimal( int $minor ): string {
		return Wpz_Cr_Money::to_decimal( $minor, wc_get_price_decimals() );
	}

	/** Parse what an admin or customer typed into minor units. */
	public static function parse( $input ): ?int {
		return Wpz_Cr_Money::parse( $input, wc_get_price_decimals(), wc_get_price_decimal_separator(), wc_get_price_thousand_separator() );
	}

	/** A GMT 'Y-m-d H:i:s' as a site-local date. */
	public static function date( ?string $gmt ): string {
		if ( ! $gmt ) {
			return '';
		}
		$ts = strtotime( $gmt . ' UTC' );
		return $ts ? wp_date( get_option( 'date_format' ), $ts ) : '';
	}

	/**
	 * Plain-language line for a ledger row, shared by My Account and admin.
	 *
	 * @param object $row      Ledger row.
	 * @param bool   $customer Customer-facing wording (no internal notes).
	 */
	public static function describe( $row, bool $customer = true ): string {
		$order = $row->order_id ? '#' . (int) $row->order_id : '';
		switch ( $row->type ) {
			case 'earn':
				/* translators: %s: order number */
				$text = sprintf( __( 'Cashback from order %s', 'zealot-cashback-rewards-for-woocommerce' ), $order );
				break;
			case 'spend':
				/* translators: %s: order number */
				$text = sprintf( __( 'Used on order %s', 'zealot-cashback-rewards-for-woocommerce' ), $order );
				break;
			case 'earn_reversal':
				/* translators: %s: order number */
				$text = sprintf( __( 'Reversed after a refund on order %s', 'zealot-cashback-rewards-for-woocommerce' ), $order );
				break;
			case 'spend_restore':
				/* translators: %s: order number */
				$text = sprintf( __( 'Returned from order %s', 'zealot-cashback-rewards-for-woocommerce' ), $order );
				break;
			case 'expire':
				$text = __( 'Expired', 'zealot-cashback-rewards-for-woocommerce' );
				break;
			case 'migration':
				$text = __( 'Balance carried over from the previous rewards program', 'zealot-cashback-rewards-for-woocommerce' );
				break;
			case 'adjust':
				$text = (int) $row->amount >= 0 ? __( 'Added by the store', 'zealot-cashback-rewards-for-woocommerce' ) : __( 'Removed by the store', 'zealot-cashback-rewards-for-woocommerce' );
				break;
			default:
				$text = __( 'Bonus', 'zealot-cashback-rewards-for-woocommerce' );
		}
		if ( ! empty( $row->note ) && ( ! $customer || (int) $row->customer_visible ) ) {
			$text .= ': ' . $row->note;
		}
		return (string) apply_filters( 'wpz_cr_describe_entry', $text, $row, $customer );
	}
}
