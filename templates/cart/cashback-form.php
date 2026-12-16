<?php
/**
 * Classic cart and checkout: "Use my cashback" box.
 * The block cart and checkout use their own panel instead.
 *
 * Override by copying to yourtheme/zealot-cashback-rewards/cart/cashback-form.php.
 *
 * @var int    $available Available balance, minor units.
 * @var int    $max       Most that can be used on this cart, minor units.
 * @var int    $applied   Cashback currently on the cart, minor units.
 * @var string $reason    Why nothing can be used, when $max is 0.
 * @var string $earn      "You will earn ..." line, may be empty.
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="wpz-cr-redeem woocommerce-info" style="display:block">
	<form method="post" class="wpz-cr-redeem__form">
		<?php wp_nonce_field( 'wpz_cr_redeem', '_wpz_cr_nonce' ); ?>
		<?php if ( $applied > 0 ) : ?>
			<p>
				<?php
				/* translators: 1: amount used, 2: balance */
				echo wp_kses_post( sprintf( __( 'Using %1$s of your cashback (%2$s available).', 'zealot-cashback-rewards-for-woocommerce' ), Wpz_Cr_Plugin::price( $applied ), Wpz_Cr_Plugin::price( $available ) ) );
				?>
				<button type="submit" name="wpz_cr_action" value="remove" class="button-link"><?php esc_html_e( 'Remove', 'zealot-cashback-rewards-for-woocommerce' ); ?></button>
			</p>
		<?php else : ?>
			<p>
				<?php
				/* translators: %s: balance */
				echo wp_kses_post( sprintf( __( 'You have %s of cashback.', 'zealot-cashback-rewards-for-woocommerce' ), Wpz_Cr_Plugin::price( $available ) ) );
				?>
			</p>
			<?php if ( $max > 0 ) : ?>
				<p>
					<label for="wpz-cr-amount" class="screen-reader-text"><?php esc_html_e( 'Cashback to use', 'zealot-cashback-rewards-for-woocommerce' ); ?></label>
					<input id="wpz-cr-amount" name="wpz_cr_amount" type="text" inputmode="decimal" class="input-text" style="max-width:8em" placeholder="<?php echo esc_attr( Wpz_Cr_Plugin::decimal( $max ) ); ?>">
					<button type="submit" name="wpz_cr_action" value="set" class="button"><?php esc_html_e( 'Use', 'zealot-cashback-rewards-for-woocommerce' ); ?></button>
					<button type="submit" name="wpz_cr_action" value="all" class="button-link">
						<?php
						/* translators: %s: amount */
						echo wp_kses_post( sprintf( __( 'Use %s', 'zealot-cashback-rewards-for-woocommerce' ), Wpz_Cr_Plugin::price( $max ) ) );
						?>
					</button>
				</p>
			<?php elseif ( $reason ) : ?>
				<p><?php echo esc_html( $reason ); ?></p>
			<?php endif; ?>
		<?php endif; ?>
		<?php if ( ! empty( $earn ) ) : ?>
			<p class="wpz-cr-redeem__earn"><small><?php echo esc_html( $earn ); ?></small></p>
		<?php endif; ?>
	</form>
</div>
