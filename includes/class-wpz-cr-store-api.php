<?php
/**
 * Store API: cashback data on the cart response, and the update callback the
 * block panel calls (via extensionCartUpdate) to use or remove cashback.
 */

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema;

class Wpz_Cr_Store_Api {

	const NS = 'zealot-cashback';

	public static function init(): void {
		// WooCommerce fires woocommerce_blocks_loaded early on plugins_loaded,
		// before this plugin boots, so register straight away when it has run.
		if ( did_action( 'woocommerce_blocks_loaded' ) ) {
			self::register();
		} else {
			add_action( 'woocommerce_blocks_loaded', array( __CLASS__, 'register' ) );
		}
		add_action( 'woocommerce_blocks_cart_block_registration', array( __CLASS__, 'register_integration' ) );
		add_action( 'woocommerce_blocks_checkout_block_registration', array( __CLASS__, 'register_integration' ) );
	}

	public static function register(): void {
		if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
			return;
		}
		woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'        => CartSchema::IDENTIFIER,
				'namespace'       => self::NS,
				'data_callback'   => array( __CLASS__, 'cart_data' ),
				'schema_callback' => array( __CLASS__, 'cart_schema' ),
				'schema_type'     => ARRAY_A,
			)
		);
		woocommerce_store_api_register_update_callback(
			array(
				'namespace' => self::NS,
				'callback'  => array( __CLASS__, 'update' ),
			)
		);
	}

	public static function register_integration( $registry ): void {
		require_once WPZ_CR_PLUGIN_DIR . 'includes/class-wpz-cr-blocks-integration.php';
		if ( is_object( $registry ) && method_exists( $registry, 'is_registered' ) && ! $registry->is_registered( Wpz_Cr_Blocks_Integration::NAME ) ) {
			$registry->register( new Wpz_Cr_Blocks_Integration() );
		}
	}

	public static function cart_data(): array {
		$logged_in = is_user_logged_in();
		$enabled   = Wpz_Cr_Settings::is_enabled();
		$limit     = ( $logged_in && $enabled ) ? Wpz_Cr_Redeem::limit_for_current_cart() : array( 'max' => 0, 'reason' => 'unavailable', 'available' => 0 );
		$applied   = ( $logged_in && $enabled ) ? Wpz_Cr_Redeem::applied_amount() : 0;

		return array(
			'enabled'             => $enabled,
			'logged_in'           => $logged_in,
			'available'           => (int) $limit['available'],
			'available_formatted' => Wpz_Cr_Redeem::plain_price( (int) $limit['available'] ),
			'max'                 => (int) $limit['max'],
			'max_formatted'       => Wpz_Cr_Redeem::plain_price( (int) $limit['max'] ),
			'max_decimal'         => Wpz_Cr_Plugin::decimal( (int) $limit['max'] ),
			'applied'             => $applied,
			'applied_formatted'   => Wpz_Cr_Redeem::plain_price( $applied ),
			'message'             => $limit['max'] > 0 ? '' : Wpz_Cr_Redeem::reason_message( (string) $limit['reason'], Wpz_Cr_Settings::get() ),
			'earn_message'        => $enabled ? Wpz_Cr_Display::cart_message() : '',
			// Guests: the same sentence with <login>/<register> markers, and the
			// link base the panel completes with &to= and &return=.
			'guest_template'      => ( $enabled && ! $logged_in && '' !== Wpz_Cr_Display::cart_message() ) ? Wpz_Cr_Display::guest_template( Wpz_Cr_Display::cart_earn() ) : '',
			'link_base'           => ( $enabled && ! $logged_in ) ? Wpz_Cr_Return::base() : '',
		);
	}

	public static function cart_schema(): array {
		$int  = array( 'type' => 'integer', 'context' => array( 'view', 'edit' ), 'readonly' => true );
		$str  = array( 'type' => 'string', 'context' => array( 'view', 'edit' ), 'readonly' => true );
		$bool = array( 'type' => 'boolean', 'context' => array( 'view', 'edit' ), 'readonly' => true );
		return array(
			'enabled'             => $bool + array( 'description' => 'Whether cashback is switched on.' ),
			'logged_in'           => $bool + array( 'description' => 'Whether the customer is logged in.' ),
			'available'           => $int + array( 'description' => 'Available balance in minor units.' ),
			'available_formatted' => $str,
			'max'                 => $int + array( 'description' => 'Most that can be used on this cart, minor units.' ),
			'max_formatted'       => $str,
			'max_decimal'         => $str,
			'applied'             => $int + array( 'description' => 'Cashback on the cart, minor units.' ),
			'applied_formatted'   => $str,
			'message'             => $str,
			'earn_message'        => $str,
			'guest_template'      => $str,
			'link_base'           => $str,
		);
	}

	/**
	 * extensionCartUpdate({ namespace: 'zealot-cashback', data: { action, amount } })
	 *
	 * @param array $data Request data.
	 * @throws RouteException With a customer-facing message.
	 */
	public static function update( $data ): void {
		$data   = is_array( $data ) ? $data : array();
		$action = isset( $data['action'] ) ? sanitize_key( $data['action'] ) : '';

		if ( 'remove' === $action ) {
			Wpz_Cr_Redeem::remove_request();
			return;
		}
		if ( 'set' !== $action && 'all' !== $action ) {
			throw new RouteException( 'wpz_cr_action', esc_html__( 'Unknown cashback action.', 'zealot-cashback-rewards-for-woocommerce' ), 400 );
		}

		$input  = 'all' === $action ? 'all' : sanitize_text_field( (string) ( $data['amount'] ?? '' ) );
		$result = Wpz_Cr_Redeem::set_request( $input );
		if ( is_wp_error( $result ) ) {
			throw new RouteException( esc_html( $result->get_error_code() ), esc_html( $result->get_error_message() ), 400 );
		}
	}
}
