<?php
/**
 * Email: cashback balance changed by the store (HTML).
 *
 * Override by copying to yourtheme/zealot-cashback-rewards/emails/cashback-adjusted.php.
 *
 * @var string   $email_heading
 * @var string   $additional_content
 * @var string   $amount      Plain price added or removed.
 * @var bool     $added       True when added.
 * @var string   $balance     Plain price available now.
 * @var string   $note        Reason, when the store chose to show it.
 * @var string   $account_url
 * @var WC_Email $email
 */

defined( 'ABSPATH' ) || exit;

do_action( 'woocommerce_email_header', $email_heading, $email ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own email template hook.
?>
<p>
	<?php
	echo esc_html(
		$added
			/* translators: %s: amount */
			? sprintf( __( 'We added %s to your cashback.', 'zealot-cashback-rewards-for-woocommerce' ), $amount )
			/* translators: %s: amount */
			: sprintf( __( 'We removed %s from your cashback.', 'zealot-cashback-rewards-for-woocommerce' ), $amount )
	);
	?>
</p>
<?php if ( $note ) : ?>
	<p>
		<?php
		/* translators: %s: reason */
		echo esc_html( sprintf( __( 'Reason: %s', 'zealot-cashback-rewards-for-woocommerce' ), $note ) );
		?>
	</p>
<?php endif; ?>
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
