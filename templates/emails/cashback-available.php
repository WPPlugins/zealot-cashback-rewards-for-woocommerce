<?php
/**
 * Email: cashback ready to spend (HTML).
 *
 * Override by copying to yourtheme/zealot-cashback-rewards/emails/cashback-available.php.
 *
 * @var string        $email_heading
 * @var string        $additional_content
 * @var string        $amount      Plain price released.
 * @var string        $balance     Plain price available now.
 * @var WC_Order|bool $order       Order it came from.
 * @var string        $account_url My Account cashback tab.
 * @var WC_Email      $email
 */

defined( 'ABSPATH' ) || exit;

do_action( 'woocommerce_email_header', $email_heading, $email ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own email template hook.
?>
<p>
	<?php
	if ( $order ) {
		/* translators: 1: amount, 2: order number */
		echo esc_html( sprintf( __( 'The %1$s cashback from order #%2$s is now in your balance and ready to spend.', 'zealot-cashback-rewards-for-woocommerce' ), $amount, $order->get_order_number() ) );
	} else {
		/* translators: %s: amount */
		echo esc_html( sprintf( __( 'Your %s cashback is now in your balance and ready to spend.', 'zealot-cashback-rewards-for-woocommerce' ), $amount ) );
	}
	?>
</p>
<p>
	<?php
	/* translators: %s: balance */
	echo esc_html( sprintf( __( 'Cashback available: %s', 'zealot-cashback-rewards-for-woocommerce' ), $balance ) );
	?>
</p>
<p><a href="<?php echo esc_url( $account_url ); ?>"><?php esc_html_e( 'See your cashback', 'zealot-cashback-rewards-for-woocommerce' ); ?></a></p>
<?php
if ( $additional_content ) {
	echo wp_kses_post( wpautop( wptexturize( $additional_content ) ) );
}
do_action( 'woocommerce_email_footer', $email ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own email template hook.
