<?php
/**
 * Email: cashback ready to spend (plain text).
 *
 * @var string        $email_heading
 * @var string        $additional_content
 * @var string        $amount
 * @var string        $balance
 * @var WC_Order|bool $order
 * @var string        $account_url
 */

defined( 'ABSPATH' ) || exit;

echo esc_html( wp_strip_all_tags( $email_heading ) ) . "\n\n";
if ( $order ) {
	/* translators: 1: amount, 2: order number */
	echo esc_html( sprintf( __( 'The %1$s cashback from order #%2$s is now in your balance and ready to spend.', 'zealot-cashback-rewards-for-woocommerce' ), $amount, $order->get_order_number() ) ) . "\n\n";
} else {
	/* translators: %s: amount */
	echo esc_html( sprintf( __( 'Your %s cashback is now in your balance and ready to spend.', 'zealot-cashback-rewards-for-woocommerce' ), $amount ) ) . "\n\n";
}
/* translators: %s: balance */
echo esc_html( sprintf( __( 'Cashback available: %s', 'zealot-cashback-rewards-for-woocommerce' ), $balance ) ) . "\n\n";
echo esc_url_raw( $account_url ) . "\n\n";
if ( $additional_content ) {
	echo esc_html( wp_strip_all_tags( wptexturize( $additional_content ) ) ) . "\n\n";
}
echo wp_kses_post( preg_replace( '#<br\s*/?>#i', "\n", (string) apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own email footer filter.
