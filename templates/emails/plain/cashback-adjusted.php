<?php
/**
 * Email: cashback balance changed by the store (plain text).
 *
 * @var string $email_heading
 * @var string $additional_content
 * @var string $amount
 * @var bool   $added
 * @var string $balance
 * @var string $note
 * @var string $account_url
 */

defined( 'ABSPATH' ) || exit;

echo esc_html( wp_strip_all_tags( $email_heading ) ) . "\n\n";
echo esc_html(
	$added
		/* translators: %s: amount */
		? sprintf( __( 'We added %s to your cashback.', 'zealot-cashback-rewards-for-woocommerce' ), $amount )
		/* translators: %s: amount */
		: sprintf( __( 'We removed %s from your cashback.', 'zealot-cashback-rewards-for-woocommerce' ), $amount )
) . "\n\n";
if ( $note ) {
	/* translators: %s: reason */
	echo esc_html( sprintf( __( 'Reason: %s', 'zealot-cashback-rewards-for-woocommerce' ), $note ) ) . "\n\n";
}
/* translators: %s: balance */
echo esc_html( sprintf( __( 'Cashback available: %s', 'zealot-cashback-rewards-for-woocommerce' ), $balance ) ) . "\n\n";
echo esc_url_raw( $account_url ) . "\n\n";
if ( $additional_content ) {
	echo esc_html( wp_strip_all_tags( wptexturize( $additional_content ) ) ) . "\n\n";
}
echo wp_kses_post( preg_replace( '#<br\s*/?>#i', "\n", (string) apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own email footer filter.
