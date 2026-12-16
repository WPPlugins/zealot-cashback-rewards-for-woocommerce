<?php
/**
 * My Account > Cashback.
 *
 * Override by copying to yourtheme/zealot-cashback-rewards/myaccount/cashback.php.
 *
 * @var array  $balance  available, pending, lifetime_earned, lifetime_spent (minor units).
 * @var array  $entries  Ledger rows, newest first.
 * @var int    $page     Current page.
 * @var int    $pages    Page count.
 * @var string $endpoint Endpoint slug.
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="wpz-cr-account">
	<div class="wpz-cr-account__summary">
		<p class="wpz-cr-account__available">
			<?php esc_html_e( 'Available to spend', 'zealot-cashback-rewards-for-woocommerce' ); ?>
			<strong><?php echo wp_kses_post( Wpz_Cr_Plugin::price( $balance['available'] ) ); ?></strong>
		</p>
		<?php if ( $balance['pending'] > 0 ) : ?>
			<p class="wpz-cr-account__pending">
				<?php esc_html_e( 'Pending', 'zealot-cashback-rewards-for-woocommerce' ); ?>
				<strong><?php echo wp_kses_post( Wpz_Cr_Plugin::price( $balance['pending'] ) ); ?></strong>
				<br><small><?php esc_html_e( 'Pending cashback becomes available once the return period for its order has passed.', 'zealot-cashback-rewards-for-woocommerce' ); ?></small>
			</p>
		<?php endif; ?>
	</div>

	<?php
	/**
	 * After the balance summary, e.g. an add-on's tier and progress.
	 *
	 * @param int   $user_id Customer.
	 * @param array $balance available, pending, lifetime_earned, lifetime_spent (minor units).
	 */
	do_action( 'wpz_cr_myaccount_after_balance', get_current_user_id(), $balance );
	?>

	<?php if ( ! $entries ) : ?>
		<p><?php esc_html_e( 'You have no cashback activity yet. You earn cashback on every order.', 'zealot-cashback-rewards-for-woocommerce' ); ?></p>
	<?php else : ?>
		<table class="woocommerce-table shop_table shop_table_responsive wpz-cr-account__history">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Date', 'zealot-cashback-rewards-for-woocommerce' ); ?></th>
					<th><?php esc_html_e( 'Activity', 'zealot-cashback-rewards-for-woocommerce' ); ?></th>
					<th><?php esc_html_e( 'Amount', 'zealot-cashback-rewards-for-woocommerce' ); ?></th>
					<th><?php esc_html_e( 'Status', 'zealot-cashback-rewards-for-woocommerce' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $entries as $wpz_cr_row ) : ?>
					<?php $wpz_cr_amount = (int) $wpz_cr_row->amount; ?>
					<tr>
						<td data-title="<?php esc_attr_e( 'Date', 'zealot-cashback-rewards-for-woocommerce' ); ?>"><?php echo esc_html( Wpz_Cr_Plugin::date( $wpz_cr_row->created_at ) ); ?></td>
						<td data-title="<?php esc_attr_e( 'Activity', 'zealot-cashback-rewards-for-woocommerce' ); ?>"><?php echo esc_html( Wpz_Cr_Plugin::describe( $wpz_cr_row, true ) ); ?></td>
						<td data-title="<?php esc_attr_e( 'Amount', 'zealot-cashback-rewards-for-woocommerce' ); ?>"><?php echo ( $wpz_cr_amount < 0 ? '&minus;' : '+' ) . wp_kses_post( Wpz_Cr_Plugin::price( abs( $wpz_cr_amount ) ) ); ?></td>
						<td data-title="<?php esc_attr_e( 'Status', 'zealot-cashback-rewards-for-woocommerce' ); ?>">
							<?php
							if ( 'pending' === $wpz_cr_row->status ) {
								/* translators: %s: date */
								echo esc_html( sprintf( __( 'Pending, available on %s', 'zealot-cashback-rewards-for-woocommerce' ), Wpz_Cr_Plugin::date( $wpz_cr_row->available_at ) ) );
							} elseif ( 'history' === $wpz_cr_row->status ) {
								// Already included in the carried-over balance.
								esc_html_e( 'Previous program', 'zealot-cashback-rewards-for-woocommerce' );
							} else {
								esc_html_e( 'Done', 'zealot-cashback-rewards-for-woocommerce' );
							}
							?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>

		<?php if ( $pages > 1 ) : ?>
			<div class="woocommerce-pagination woocommerce-pagination--without-numbers woocommerce-Pagination">
				<?php if ( $page > 1 ) : ?>
					<a class="woocommerce-button woocommerce-button--previous button" href="<?php echo esc_url( wc_get_endpoint_url( $endpoint, $page - 1 ) ); ?>"><?php esc_html_e( 'Newer', 'zealot-cashback-rewards-for-woocommerce' ); ?></a>
				<?php endif; ?>
				<?php if ( $page < $pages ) : ?>
					<a class="woocommerce-button woocommerce-button--next button" href="<?php echo esc_url( wc_get_endpoint_url( $endpoint, $page + 1 ) ); ?>"><?php esc_html_e( 'Older', 'zealot-cashback-rewards-for-woocommerce' ); ?></a>
				<?php endif; ?>
			</div>
		<?php endif; ?>
	<?php endif; ?>
</div>
