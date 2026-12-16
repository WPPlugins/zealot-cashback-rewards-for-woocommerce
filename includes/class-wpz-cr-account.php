<?php
/**
 * Customer side: My Account "Cashback" tab and the balance shortcode.
 */

defined( 'ABSPATH' ) || exit;

class Wpz_Cr_Account {

	const ENDPOINT = 'cashback';
	const PER_PAGE = 20;

	public static function init(): void {
		add_shortcode( 'zealot_cashback_balance', array( __CLASS__, 'shortcode_balance' ) );

		$s = Wpz_Cr_Settings::get();

		// Nothing customer-facing while cashback is off, so the plugin can be
		// installed ahead of a switch from another program with no visible change.
		if ( 'yes' !== $s['myaccount_enabled'] || 'yes' !== $s['enabled'] ) {
			return;
		}
		add_filter( 'woocommerce_get_query_vars', array( __CLASS__, 'query_vars' ) );
		add_filter( 'woocommerce_account_menu_items', array( __CLASS__, 'menu_items' ) );
		add_action( 'woocommerce_account_' . self::endpoint() . '_endpoint', array( __CLASS__, 'render_tab' ) );
		add_filter( 'woocommerce_endpoint_' . self::endpoint() . '_title', array( __CLASS__, 'tab_title' ) );
	}

	public static function endpoint(): string {
		return (string) apply_filters( 'wpz_cr_myaccount_endpoint', self::ENDPOINT );
	}

	public static function query_vars( array $vars ): array {
		$vars[ self::endpoint() ] = self::endpoint();
		return $vars;
	}

	public static function menu_items( array $items ): array {
		$label = Wpz_Cr_Settings::myaccount_title();
		$out   = array();
		foreach ( $items as $key => $name ) {
			if ( 'customer-logout' === $key ) {
				$out[ self::endpoint() ] = $label;
			}
			$out[ $key ] = $name;
		}
		if ( ! isset( $out[ self::endpoint() ] ) ) {
			$out[ self::endpoint() ] = $label;
		}
		return $out;
	}

	public static function tab_title(): string {
		return Wpz_Cr_Settings::myaccount_title();
	}

	public static function render_tab( $value = '' ): void {
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return;
		}
		$page   = max( 1, absint( $value ) );
		$total  = Wpz_Cr_Ledger::count_entries( $user_id, true );
		$pages  = max( 1, (int) ceil( $total / self::PER_PAGE ) );
		$page   = min( $page, $pages );

		wc_get_template(
			'myaccount/cashback.php',
			array(
				'balance'  => Wpz_Cr_Ledger::get_balance( $user_id ),
				'entries'  => Wpz_Cr_Ledger::get_entries( $user_id, self::PER_PAGE, ( $page - 1 ) * self::PER_PAGE, true ),
				'page'     => $page,
				'pages'    => $pages,
				'endpoint' => self::endpoint(),
			),
			'zealot-cashback-rewards/',
			WPZ_CR_PLUGIN_DIR . 'templates/'
		);
	}

	/**
	 * [zealot_cashback_balance show="both|available|pending"]
	 *
	 * @param array|string $atts Shortcode attributes.
	 */
	public static function shortcode_balance( $atts = array() ): string {
		$atts = shortcode_atts( array( 'show' => 'both' ), $atts, 'zealot_cashback_balance' );
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return '<div class="wpz-cr-balance wpz-cr-balance--guest">' . esc_html__( 'Log in to see your cashback balance.', 'zealot-cashback-rewards-for-woocommerce' ) . '</div>';
		}
		$b    = Wpz_Cr_Ledger::get_balance( $user_id );
		$html = '<div class="wpz-cr-balance">';
		if ( 'pending' !== $atts['show'] ) {
			$html .= '<p class="wpz-cr-balance__available"><span>' . esc_html__( 'Cashback available:', 'zealot-cashback-rewards-for-woocommerce' ) . '</span> <strong>' . wp_kses_post( Wpz_Cr_Plugin::price( $b['available'] ) ) . '</strong></p>';
		}
		if ( 'available' !== $atts['show'] && ( $b['pending'] > 0 || 'pending' === $atts['show'] ) ) {
			$html .= '<p class="wpz-cr-balance__pending"><span>' . esc_html__( 'Pending:', 'zealot-cashback-rewards-for-woocommerce' ) . '</span> <strong>' . wp_kses_post( Wpz_Cr_Plugin::price( $b['pending'] ) ) . '</strong></p>';
		}
		return $html . '</div>';
	}
}
