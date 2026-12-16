<?php
/**
 * Registers the cashback panel script with the Cart and Checkout blocks.
 * Loaded only from the blocks registration hooks, where the interface exists.
 */

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Blocks\Integrations\IntegrationInterface;

class Wpz_Cr_Blocks_Integration implements IntegrationInterface {

	const NAME   = 'zealot-cashback';
	const HANDLE = 'wpz-cr-blocks-redeem';

	public function get_name() {
		return self::NAME;
	}

	public function initialize() {
		$file = WPZ_CR_PLUGIN_DIR . 'assets/js/blocks-redeem.js';
		wp_register_script(
			self::HANDLE,
			WPZ_CR_PLUGIN_URL . 'assets/js/blocks-redeem.js',
			array( 'wc-blocks-checkout', 'wc-settings', 'wp-element', 'wp-plugins', 'wp-data', 'wp-i18n' ),
			file_exists( $file ) ? (string) filemtime( $file ) : WPZ_CR_VERSION,
			true
		);
		wp_set_script_translations( self::HANDLE, 'zealot-cashback-rewards-for-woocommerce' );

		$css = WPZ_CR_PLUGIN_DIR . 'assets/css/blocks-redeem.css';
		wp_register_style( self::HANDLE, WPZ_CR_PLUGIN_URL . 'assets/css/blocks-redeem.css', array(), file_exists( $css ) ? (string) filemtime( $css ) : WPZ_CR_VERSION );
		wp_enqueue_style( self::HANDLE );
	}

	public function get_script_handles() {
		return array( self::HANDLE );
	}

	public function get_editor_script_handles() {
		return array();
	}

	public function get_script_data() {
		return array(
			'code'  => Wpz_Cr_Redeem::code(),
			'label' => Wpz_Cr_Redeem::label(),
		);
	}
}
