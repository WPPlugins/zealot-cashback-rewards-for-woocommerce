<?php
/**
 * Refunds and cancellations after cashback was earned or spent.
 *
 * Everything here is target-based rather than event-based: from the order's
 * CURRENT state (total paid, total refunded, status) work out what the order
 * should have earned and spent, compare with the ledger, and write only the
 * difference. Running it twice changes nothing, the order of refund events
 * does not matter, and partial refunds add up exactly to a full one.
 *
 * Proportions use money refunded over money paid. Refunding 30% of what the
 * customer paid reverses 30% of the cashback the order earned and gives back
 * 30% of the cashback they spent on it.
 */

defined( 'ABSPATH' ) || exit;

class Wpz_Cr_Refunds {

	/**
	 * Orders a previous rewards program already rewarded (set by the 0.4-0.6
	 * MyRewards import). Their cashback is part of the carried-over balance, so
	 * the ledger has no earn row for them; refunds still reverse their share.
	 */
	const META_IMPORTED = '_wpz_cr_migrated';
	/** Imported orders the previous program had already refunded or cancelled: left alone. */
	const META_IMPORTED_FROZEN = '_wpz_cr_migrated_frozen';
	/** Money already refunded when the order was imported (the old program settled that part). */
	const META_IMPORT_REFUNDED = '_wpz_cr_import_refunded';


	/** Statuses where the order earns nothing at all. */
	const NO_EARN_STATUSES = array( 'cancelled', 'refunded', 'failed' );

	public static function init(): void {
		// The partially/fully refunded actions fire BEFORE woocommerce_order_refunded
		// and are what WooCommerce sends the "Refunded order" email from (at
		// priority 10). Settling cashback at priority 5 there means that email
		// already shows the reduced amount. woocommerce_order_refunded stays
		// as a safety net; sync() is idempotent.
		add_action( 'woocommerce_order_partially_refunded', array( __CLASS__, 'on_refund' ), 5, 2 );
		add_action( 'woocommerce_order_fully_refunded', array( __CLASS__, 'on_refund' ), 5, 2 );
		add_action( 'woocommerce_order_refunded', array( __CLASS__, 'on_refund' ), 20, 2 );
		// "Delete refund" on the order screen: the order is whole again.
		add_action( 'woocommerce_refund_deleted', array( __CLASS__, 'on_refund_deleted' ), 10, 2 );
		foreach ( self::NO_EARN_STATUSES as $status ) {
			add_action( 'woocommerce_order_status_' . $status, array( __CLASS__, 'sync' ), 20 );
		}
	}

	/** @return array{0:int,1:int} [refunded, paid] in minor units. */
	public static function refund_ratio( WC_Order $order ): array {
		$d = wc_get_price_decimals();
		return array(
			Wpz_Cr_Money::from_float( $order->get_total_refunded(), $d ),
			Wpz_Cr_Money::from_float( $order->get_total(), $d ),
		);
	}

	/** What's left of $amount after the refunds so far (rounded in the customer's favour). */
	public static function after_refunds( WC_Order $order, int $amount ): int {
		list( $refunded, $paid ) = self::refund_ratio( $order );
		if ( $amount <= 0 || $refunded <= 0 ) {
			return max( 0, $amount );
		}
		if ( $paid <= 0 || $refunded >= $paid ) {
			return 0;
		}
		return $amount - Wpz_Cr_Money::share( $amount, $refunded, $paid, Wpz_Cr_Money::ROUND_DOWN );
	}

	/**
	 * @param int $order_id  Order.
	 * @param int $refund_id Refund just created.
	 */
	public static function on_refund( $order_id, $refund_id = 0 ): void {
		self::sync( $order_id );
	}

	/**
	 * @param int $refund_id Refund that was deleted.
	 * @param int $order_id  Its order.
	 */
	public static function on_refund_deleted( $refund_id, $order_id = 0 ): void {
		if ( $order_id ) {
			self::sync_all( $order_id, true );
		}
	}

	/** Bring both earn and spend in line with the order as it is now. */
	public static function sync( $order_id ): void {
		self::sync_all( (int) $order_id, false );
	}

	private static function sync_all( int $order_id, bool $may_credit ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || $order instanceof WC_Order_Refund ) {
			return;
		}
		self::sync_earn( $order, $may_credit );

		$spent = Wpz_Cr_Ledger::order_spend( $order->get_id() )['net'];
		if ( $spent > 0 || Wpz_Cr_Redeem::order_coupon_amount( $order ) > 0 ) {
			$result = Wpz_Cr_Redeem::sync_order( $order, Wpz_Cr_Redeem::target_for( $order ) );
			if ( is_wp_error( $result ) ) {
				$order->add_order_note( sprintf( /* translators: %s: error */ __( 'Cashback could not be updated after a refund: %s', 'zealot-cashback-rewards-for-woocommerce' ), $result->get_error_message() ) );
			}
		}
	}

	/**
	 * The order's earn state from the ledger, plus what a previous program
	 * awarded for an imported order (the ledger has no earn row for that, but
	 * the carried-over balance includes it).
	 */
	public static function earn_state( WC_Order $order ): array {
		$state = Wpz_Cr_Ledger::order_earn( $order->get_id() );
		if ( $order->get_meta( self::META_IMPORTED ) ) {
			$state['effective'] += (int) $order->get_meta( Wpz_Cr_Earn::META_EARNED );
		}
		return $state;
	}

	/** Cashback this order should earn right now. */
	public static function earn_target( WC_Order $order ): int {
		if ( in_array( $order->get_status(), self::NO_EARN_STATUSES, true ) ) {
			return 0;
		}
		// Orders earned since 0.11.1 keep what they earned before any refund,
		// so a refund made before the award is never counted twice.
		$base = (string) $order->get_meta( Wpz_Cr_Earn::META_EARN_BASE );
		if ( '' !== $base ) {
			return self::after_refunds( $order, (int) $base );
		}
		$amount = (int) $order->get_meta( Wpz_Cr_Earn::META_EARNED );
		$before = (int) $order->get_meta( self::META_IMPORT_REFUNDED );
		if ( $before > 0 ) {
			// Imported after part of it was refunded: only refunds since then count,
			// against what was left to pay then.
			list( $refunded, $paid ) = self::refund_ratio( $order );
			$since = $refunded - $before;
			$left  = $paid - $before;
			if ( $since <= 0 ) {
				return max( 0, $amount );
			}
			if ( $left <= 0 || $since >= $left ) {
				return 0;
			}
			return $amount - Wpz_Cr_Money::share( $amount, $since, $left, Wpz_Cr_Money::ROUND_DOWN );
		}
		return self::after_refunds( $order, $amount );
	}

	/**
	 * @param WC_Order $order      Order.
	 * @param bool     $may_credit Whether cashback taken back earlier may be given
	 *                             again (the order is back at an earning status).
	 * @param int|null $target     What it should earn, when not from its state (0: removed).
	 */
	public static function sync_earn( WC_Order $order, bool $may_credit = false, ?int $target = null ): void {
		if ( '' === (string) $order->get_meta( Wpz_Cr_Earn::META_EARNED ) ) {
			return; // Never earned; maybe_award() accounts for refunds itself.
		}
		if ( $order->get_meta( self::META_IMPORTED_FROZEN ) ) {
			return; // The previous program already settled refunds on this order.
		}
		$order_id = $order->get_id();
		// The customer who earned it, even if the order was moved to someone else.
		$user_id  = Wpz_Cr_Ledger::order_user( $order_id, array( 'earn', 'earn_reversal' ) );
		$user_id  = $user_id ? $user_id : (int) $order->get_customer_id();
		$state    = self::earn_state( $order );
		$target   = null === $target ? self::earn_target( $order ) : max( 0, $target );
		$unrec    = (int) $order->get_meta( '_wpz_cr_unrecovered' );

		if ( ! $user_id ) {
			return;
		}

		// The order earns at least what the ledger holds for it: nothing is
		// owed any more, and what is missing is given back (a cancel or a
		// refund undone).
		if ( $target >= $state['effective'] ) {
			if ( $unrec ) {
				$order->delete_meta_data( '_wpz_cr_unrecovered' );
				$order->save_meta_data();
			}
			if ( $may_credit && $target > $state['effective'] && in_array( 'wc-' . $order->get_status(), array_map( array( __CLASS__, 'wc_status' ), (array) Wpz_Cr_Settings::get()['award_statuses'] ), true ) ) {
				self::credit_back( $order, $user_id, $target - $state['effective'], $state );
			}
			return;
		}

		// Cashback the customer had already spent when a refund came in is
		// written off once (see below), not chased on every later refund. If
		// the order now owes less than was written off, owe less.
		$owed = $state['effective'] - $target;
		if ( $unrec > $owed ) {
			$order->update_meta_data( '_wpz_cr_unrecovered', $owed );
			$order->save_meta_data();
			return;
		}
		$excess = $owed - $unrec;
		if ( $excess <= 0 ) {
			return;
		}

		// Still in the return window: shrink the pending amount. The customer
		// never had it to spend, so nothing is taken from their balance.
		if ( $state['pending_id'] ) {
			Wpz_Cr_Ledger::void_pending( $state['pending_id'] );
			$remaining = $state['pending_amount'] - $excess;
			if ( $remaining > 0 ) {
				$entry = Wpz_Cr_Ledger::record(
					array(
						'user_id'         => $user_id,
						'amount'          => $remaining,
						'type'            => 'earn',
						'status'          => Wpz_Cr_Ledger::STATUS_PENDING,
						'available_at'    => $state['pending_at'],
						'order_id'        => $order_id,
						'idempotency_key' => 'earn:order:' . $order_id . ':reissue:' . ( $state['rows'] + 1 ),
					)
				);
				if ( ! is_wp_error( $entry ) ) {
					$order->update_meta_data( Wpz_Cr_Earn::META_EARN_ENTRY, $entry );
					$order->save_meta_data();
					if ( function_exists( 'as_schedule_single_action' ) && $state['pending_at'] ) {
						as_schedule_single_action( max( time(), (int) strtotime( $state['pending_at'] . ' UTC' ) ), Wpz_Cr_Earn::HOOK_RELEASE, array( 'entry_id' => $entry ), Wpz_Cr_Earn::AS_GROUP );
					}
				}
			}
			$order->add_order_note(
				$remaining > 0
					/* translators: 1: amount removed, 2: amount still pending */
					? sprintf( __( 'Pending cashback reduced by %1$s after a refund. %2$s is still pending.', 'zealot-cashback-rewards-for-woocommerce' ), Wpz_Cr_Redeem::plain_price( $excess ), Wpz_Cr_Redeem::plain_price( $remaining ) )
					/* translators: %s: amount */
					: sprintf( __( 'Pending cashback of %s cancelled.', 'zealot-cashback-rewards-for-woocommerce' ), Wpz_Cr_Redeem::plain_price( $state['pending_amount'] ) )
			);
			return;
		}

		// Already available: take it back, but never below zero. If the
		// customer has spent it, take what is there and say so.
		$available = Wpz_Cr_Ledger::get_balance( $user_id )['available'];
		$take      = min( $excess, $available );
		if ( $take > 0 ) {
			Wpz_Cr_Ledger::record(
				array(
					'user_id'         => $user_id,
					'amount'          => -$take,
					'type'            => 'earn_reversal',
					'order_id'        => $order_id,
					'idempotency_key' => 'reverse:order:' . $order_id . ':' . ( $state['rows'] + 1 ),
				)
			);
		}
		if ( $take < $excess ) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: amount reversed, 2: amount that could not be reversed */
					__( 'Cashback reversed: %1$s. The customer had already spent %2$s of it, which was not taken back.', 'zealot-cashback-rewards-for-woocommerce' ),
					Wpz_Cr_Redeem::plain_price( $take ),
					Wpz_Cr_Redeem::plain_price( $excess - $take )
				)
			);
			$order->update_meta_data( '_wpz_cr_unrecovered', $unrec + ( $excess - $take ) );
			$order->save_meta_data();
		} else {
			/* translators: %s: amount */
			$order->add_order_note( sprintf( __( 'Cashback of %s reversed after a refund.', 'zealot-cashback-rewards-for-woocommerce' ), Wpz_Cr_Redeem::plain_price( $take ) ) );
		}
	}
	private static function wc_status( $status ): string {
		$status = (string) $status;
		return 0 === strpos( $status, 'wc-' ) ? $status : 'wc-' . $status;
	}

	/**
	 * Give back cashback an order earned again (it was cancelled or refunded
	 * and is whole again). Still before the release date the customer was
	 * told: pending until then; after it: available.
	 */
	private static function credit_back( WC_Order $order, int $user_id, int $amount, array $state ): void {
		$order_id = $order->get_id();
		$at       = $state['release_at'];
		$pending  = $at && strtotime( $at . ' UTC' ) > time();
		$entry    = Wpz_Cr_Ledger::record(
			array(
				'user_id'         => $user_id,
				'amount'          => $amount,
				'type'            => 'earn',
				'status'          => $pending ? Wpz_Cr_Ledger::STATUS_PENDING : Wpz_Cr_Ledger::STATUS_AVAILABLE,
				'available_at'    => $pending ? $at : null,
				'order_id'        => $order_id,
				'idempotency_key' => 'earn:order:' . $order_id . ':again:' . ( $state['rows'] + 1 ),
			)
		);
		if ( is_wp_error( $entry ) ) {
			return;
		}
		if ( $pending && function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( (int) strtotime( $at . ' UTC' ), Wpz_Cr_Earn::HOOK_RELEASE, array( 'entry_id' => $entry ), Wpz_Cr_Earn::AS_GROUP );
		}
		/* translators: %s: amount */
		$order->add_order_note( sprintf( __( 'Cashback of %s given back: the order earns it again.', 'zealot-cashback-rewards-for-woocommerce' ), Wpz_Cr_Redeem::plain_price( $amount ) ) );
	}

	/**
	 * Cashback that was written off because the customer had already spent it
	 * (see sync_earn()) is taken from money that comes back to the same
	 * customer when an order that spent cashback is cancelled or refunded.
	 * Otherwise cancelling both orders would leave the customer with cashback
	 * neither order paid for.
	 */
	public static function recover_written_off( int $user_id ): void {
		global $wpdb;
		$ledger = Wpz_Cr_Install::ledger_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own ledger table (prefix plus a literal); the value is prepared.
		$ids    = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT order_id FROM %i WHERE user_id = %d AND type = 'earn' AND order_id IS NOT NULL AND status <> 'history' ORDER BY order_id ASC", $ledger, $user_id ) );
		foreach ( array_map( 'intval', (array) $ids ) as $order_id ) {
			$order = wc_get_order( $order_id );
			if ( ! $order instanceof WC_Order || $order instanceof WC_Order_Refund ) {
				continue;
			}
			$unrec = (int) $order->get_meta( '_wpz_cr_unrecovered' );
			if ( $unrec <= 0 ) {
				continue;
			}
			$take = min( $unrec, Wpz_Cr_Ledger::get_balance( $user_id )['available'] );
			if ( $take <= 0 ) {
				return;
			}
			$state = Wpz_Cr_Ledger::order_earn( $order_id );
			$entry = Wpz_Cr_Ledger::record(
				array(
					'user_id'         => $user_id,
					'amount'          => -$take,
					'type'            => 'earn_reversal',
					'order_id'        => $order_id,
					'idempotency_key' => 'reverse:order:' . $order_id . ':' . ( $state['rows'] + 1 ),
				)
			);
			if ( is_wp_error( $entry ) ) {
				continue;
			}
			$left = $unrec - $take;
			if ( $left > 0 ) {
				$order->update_meta_data( '_wpz_cr_unrecovered', $left );
			} else {
				$order->delete_meta_data( '_wpz_cr_unrecovered' );
			}
			$order->save_meta_data();
			/* translators: %s: amount */
			$order->add_order_note( sprintf( __( 'Cashback of %s that the customer had already spent was taken back from cashback returned to them later.', 'zealot-cashback-rewards-for-woocommerce' ), Wpz_Cr_Redeem::plain_price( $take ) ) );
		}
	}
}
