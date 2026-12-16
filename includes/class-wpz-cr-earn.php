<?php
/**
 * Earning: award cashback when an order reaches a configured status, hold it
 * as pending through the return window, then release it.
 */

defined( 'ABSPATH' ) || exit;

class Wpz_Cr_Earn {

	const META_EARNED       = '_wpz_cr_earned';
	/** What the order earns before any refund: refunds are always applied to this, once. */
	const META_EARN_BASE    = '_wpz_cr_earn_base';
	const META_EARN_ENTRY   = '_wpz_cr_earn_entry';
	const META_SPENT        = '_wpz_cr_spent';
	const HOOK_RELEASE      = 'wpz_cr_release_entry';
	const HOOK_SWEEP        = 'wpz_cr_release_sweep';
	const AS_GROUP          = 'wpz-cr';

	public static function init(): void {
		$s = Wpz_Cr_Settings::get();
		foreach ( (array) $s['award_statuses'] as $status ) {
			// Priority 5: before WooCommerce sends the status email (priority
			// 10), so the "order complete" email can say what was earned.
			add_action( 'woocommerce_order_status_' . sanitize_key( $status ), array( __CLASS__, 'maybe_award' ), 5, 2 );
		}

		add_action( self::HOOK_RELEASE, array( __CLASS__, 'release' ) );
		add_action( self::HOOK_SWEEP, array( __CLASS__, 'sweep' ) );
		add_action( 'action_scheduler_init', array( __CLASS__, 'schedule_sweep' ) );
	}

	/**
	 * Award cashback for an order. Safe to call any number of times: the
	 * ledger's idempotency key allows one earn row per order.
	 *
	 * @param int           $order_id Order id.
	 * @param WC_Order|null $order    The instance WooCommerce is processing. Writing
	 *                                to this same object matters: the status email
	 *                                that follows is rendered from it, not reloaded.
	 * @return int Ledger entry id, or 0 when nothing was awarded.
	 */
	public static function maybe_award( $order_id, $order = null ): int {
		if ( ! Wpz_Cr_Settings::is_enabled() ) {
			return 0;
		}
		$order = $order instanceof WC_Order ? $order : wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || $order instanceof WC_Order_Refund ) {
			return 0;
		}
		// Already awarded, here or by a migrated rewards plugin. If the order
		// was cancelled or refunded since and is now back at an earning
		// status, bring its cashback back in line instead.
		if ( '' !== (string) $order->get_meta( self::META_EARNED ) ) {
			Wpz_Cr_Refunds::sync_earn( $order, true );
			return 0;
		}
		$user_id = (int) $order->get_customer_id();
		if ( ! $user_id ) {
			return 0; // Guests have no balance to hold cashback in.
		}

		$s = Wpz_Cr_Settings::get();
		if ( self::user_is_excluded( $user_id, $s ) ) {
			return 0;
		}

		$result = Wpz_Cr_Calculator::compute( Wpz_Cr_Calculator::from_order( $order, $s ), $s );
		$full   = max( 0, (int) apply_filters( 'wpz_cr_order_cashback', $result['amount'], $order, $result, $s ) );
		// Refunded in part before it was completed: earn on what was kept.
		$amount = Wpz_Cr_Refunds::after_refunds( $order, $full );
		if ( $amount <= 0 ) {
			return 0;
		}

		$days      = (int) $s['window_days'];
		$pending   = $days > 0;
		$available = gmdate( 'Y-m-d H:i:s', time() + $days * DAY_IN_SECONDS );

		$entry = Wpz_Cr_Ledger::record(
			array(
				'user_id'         => $user_id,
				'amount'          => $amount,
				'type'            => 'earn',
				'status'          => $pending ? Wpz_Cr_Ledger::STATUS_PENDING : Wpz_Cr_Ledger::STATUS_AVAILABLE,
				'available_at'    => $pending ? $available : null,
				'order_id'        => $order->get_id(),
				'idempotency_key' => 'earn:order:' . $order->get_id(),
			)
		);
		if ( is_wp_error( $entry ) ) {
			$order->add_order_note( sprintf( /* translators: %s: error message */ __( 'Cashback could not be awarded: %s', 'zealot-cashback-rewards-for-woocommerce' ), $entry->get_error_message() ) );
			return 0;
		}

		$order->update_meta_data( self::META_EARNED, $amount );
		$order->update_meta_data( self::META_EARN_BASE, $full );
		$order->update_meta_data( self::META_EARN_ENTRY, $entry );
		$order->save();

		$price = Wpz_Cr_Redeem::plain_price( $amount );
		if ( $pending ) {
			if ( function_exists( 'as_schedule_single_action' ) ) {
				as_schedule_single_action( time() + $days * DAY_IN_SECONDS, self::HOOK_RELEASE, array( 'entry_id' => $entry ), self::AS_GROUP );
			}
			$order->add_order_note(
				sprintf(
					/* translators: 1: amount, 2: date */
					__( 'Cashback of %1$s earned. It becomes available to the customer on %2$s.', 'zealot-cashback-rewards-for-woocommerce' ),
					$price,
					Wpz_Cr_Plugin::date( $available )
				)
			);
		} else {
			$order->add_order_note( sprintf( /* translators: %s: amount */ __( 'Cashback of %s earned and available to the customer.', 'zealot-cashback-rewards-for-woocommerce' ), $price ) );
		}

		do_action( 'wpz_cr_cashback_awarded', $entry, $order, $amount, $pending );
		return $entry;
	}

	public static function user_is_excluded( int $user_id, array $s ): bool {
		$excluded = (array) $s['exclude_roles'];
		if ( ! $excluded ) {
			return false;
		}
		$user = get_userdata( $user_id );
		return $user && array_intersect( $excluded, (array) $user->roles );
	}

	/** Action Scheduler callback for one pending entry. */
	public static function release( $entry_id ): void {
		$entry = Wpz_Cr_Ledger::get_entry( (int) $entry_id );
		if ( ! $entry || Wpz_Cr_Ledger::STATUS_PENDING !== $entry->status ) {
			return;
		}
		// Rescheduled or moved? Only release once its date has arrived.
		if ( $entry->available_at && strtotime( $entry->available_at . ' UTC' ) > time() + 60 ) {
			return;
		}
		Wpz_Cr_Ledger::release( (int) $entry_id );
	}

	/** Hourly safety net in case a single action was lost or failed. */
	public static function sweep(): void {
		foreach ( Wpz_Cr_Ledger::due_pending_ids() as $id ) {
			Wpz_Cr_Ledger::release( $id );
		}
	}

	public static function schedule_sweep(): void {
		if ( function_exists( 'as_has_scheduled_action' ) && ! as_has_scheduled_action( self::HOOK_SWEEP, array(), self::AS_GROUP ) ) {
			as_schedule_recurring_action( time() + HOUR_IN_SECONDS, HOUR_IN_SECONDS, self::HOOK_SWEEP, array(), self::AS_GROUP );
		}
	}
}
