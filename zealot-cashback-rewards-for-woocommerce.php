<?php
/**
 * Plugin Name: Zealot Cashback Rewards for WooCommerce
 * Plugin URI:  https://wpzealot.com/
 * Description: Cashback in real money, not points. Customers earn a percentage of every order to the cent, see it in their account, and spend any amount of it at checkout.
 * Version:     0.12.1
 * Author:      WPZealot
 * Author URI:  https://wpzealot.com
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: zealot-cashback-rewards-for-woocommerce
 * Requires at least: 6.5
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WC requires at least: 10.4
 * WC tested up to: 11.3
 */

defined( 'ABSPATH' ) || exit;

define( 'WPZ_CR_VERSION', '0.12.1' );
define( 'WPZ_CR_PLUGIN_FILE', __FILE__ );
define( 'WPZ_CR_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'WPZ_CR_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

// Shared WPZealot hub menu. The loader boots the newest copy present on the
// site, so a stale sibling can never shadow this one.
require_once WPZ_CR_PLUGIN_DIR . 'includes/wpzealot-hub-loader.php';
\WPZealot\Hub\Loader::register( '2.0.2', WPZ_CR_PLUGIN_DIR . 'includes/wpzealot-hub.php' );

require_once WPZ_CR_PLUGIN_DIR . 'includes/class-wpz-cr-money.php';
require_once WPZ_CR_PLUGIN_DIR . 'includes/class-wpz-cr-settings.php';
require_once WPZ_CR_PLUGIN_DIR . 'includes/class-wpz-cr-install.php';
require_once WPZ_CR_PLUGIN_DIR . 'includes/class-wpz-cr-ledger.php';
require_once WPZ_CR_PLUGIN_DIR . 'includes/class-wpz-cr-calculator.php';
require_once WPZ_CR_PLUGIN_DIR . 'includes/class-wpz-cr-earn.php';
require_once WPZ_CR_PLUGIN_DIR . 'includes/class-wpz-cr-account.php';
require_once WPZ_CR_PLUGIN_DIR . 'includes/class-wpz-cr-redeem.php';
require_once WPZ_CR_PLUGIN_DIR . 'includes/class-wpz-cr-refunds.php';
require_once WPZ_CR_PLUGIN_DIR . 'includes/class-wpz-cr-display.php';
require_once WPZ_CR_PLUGIN_DIR . 'includes/class-wpz-cr-return.php';
require_once WPZ_CR_PLUGIN_DIR . 'includes/class-wpz-cr-emails.php';
require_once WPZ_CR_PLUGIN_DIR . 'includes/class-wpz-cr-import-source.php';
require_once WPZ_CR_PLUGIN_DIR . 'includes/sources/class-wpz-cr-source-terawallet.php';
require_once WPZ_CR_PLUGIN_DIR . 'includes/sources/class-wpz-cr-source-advanced-coupons.php';
require_once WPZ_CR_PLUGIN_DIR . 'includes/sources/class-wpz-cr-source-wp-swings.php';
require_once WPZ_CR_PLUGIN_DIR . 'includes/sources/class-wpz-cr-source-wployalty.php';
require_once WPZ_CR_PLUGIN_DIR . 'includes/sources/class-wpz-cr-source-mycred.php';
require_once WPZ_CR_PLUGIN_DIR . 'includes/sources/class-wpz-cr-source-gamipress.php';
require_once WPZ_CR_PLUGIN_DIR . 'includes/sources/class-wpz-cr-source-yith.php';
require_once WPZ_CR_PLUGIN_DIR . 'includes/sources/class-wpz-cr-source-myrewards.php';
require_once WPZ_CR_PLUGIN_DIR . 'includes/class-wpz-cr-import.php';
require_once WPZ_CR_PLUGIN_DIR . 'includes/class-wpz-cr-store-api.php';
require_once WPZ_CR_PLUGIN_DIR . 'includes/class-wpz-cr-plugin.php';
if ( is_admin() ) {
	require_once WPZ_CR_PLUGIN_DIR . 'includes/class-wpz-cr-customers-table.php';
	require_once WPZ_CR_PLUGIN_DIR . 'includes/class-wpz-cr-admin.php';
	require_once WPZ_CR_PLUGIN_DIR . 'includes/class-wpz-cr-import-admin.php';
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once WPZ_CR_PLUGIN_DIR . 'includes/class-wpz-cr-cli.php';
	WP_CLI::add_command( 'zealot-cashback', 'Wpz_Cr_Cli' );
}

register_activation_hook( __FILE__, array( 'Wpz_Cr_Install', 'activate' ) );

// HPOS and the block cart/checkout.
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

add_action( 'plugins_loaded', array( 'Wpz_Cr_Plugin', 'boot' ), 20 );
