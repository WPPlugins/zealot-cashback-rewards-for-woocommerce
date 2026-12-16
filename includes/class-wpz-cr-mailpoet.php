<?php
/**
 * MailPoet tags: [custom:cashback_balance] and friends.
 *
 * Loaded only when MailPoet is active. Runs only while MailPoet renders an
 * email (in the background), never on a page view.
 *
 * Per-order tags need to know which order started the email. MailPoet does not
 * pass the order to custom tags, so when an automation queues an email we save
 * the order id in the queue's meta, and read it back when the tag is filled in.
 */

defined( 'ABSPATH' ) || exit;

class Wpz_Cr_Mailpoet {

	const META_ORDER = 'wpz_cr_order_id';

	/** Sample amounts for previews and test sends, which have no real order. */
	const SAMPLE_EARNED = 350;

	public static function init(): void {
		add_filter( 'mailpoet_newsletter_shortcode', array( __CLASS__, 'shortcode' ), 10, 7 );
		add_filter( 'mailpoet_automation_send_email_action_meta', array( __CLASS__, 'queue_meta' ), 10, 2 );
	}

	/** Tag => what it shows, for the Settings page. */
	public static function tags(): array {
		return array(
			'[custom:cashback_balance]'        => __( 'Cashback the customer can spend now', 'zealot-cashback-rewards-for-woocommerce' ),
			'[custom:cashback_pending]'        => __( 'Cashback still in the return window', 'zealot-cashback-rewards-for-woocommerce' ),
			'[custom:cashback_earned]'         => __( 'Cashback earned on the order that started the email (order automations only)', 'zealot-cashback-rewards-for-woocommerce' ),
			'[custom:cashback_available_date]' => __( 'Date that order\'s cashback can be spent (order automations only)', 'zealot-cashback-rewards-for-woocommerce' ),
		);
	}

	/**
	 * Remember which order started an automation email.
	 *
	 * @param array $meta Queue meta MailPoet is about to save.
	 * @param mixed $args MailPoet StepRunArgs.
	 */
	public static function queue_meta( $meta, $args ) {
		$class = '\MailPoet\Automation\Integrations\WooCommerce\Payloads\OrderPayload';
		if ( ! is_array( $meta ) || ! is_object( $args ) || ! method_exists( $args, 'getSinglePayloadByClass' ) || ! class_exists( $class ) ) {
			return $meta;
		}
		try {
			$payload = $args->getSinglePayloadByClass( $class );
			$id      = (int) $payload->getId();
			if ( $id > 0 ) {
				$meta[ self::META_ORDER ] = $id;
			}
		} catch ( \Throwable $e ) {
			// Not an order automation: per-order tags stay empty.
			unset( $e );
		}
		return $meta;
	}

	/**
	 * Fill in our tags. Anything else is returned unchanged so MailPoet and
	 * other plugins handle it.
	 *
	 * @param string $shortcode  The full tag, e.g. "[custom:cashback_balance]".
	 * @param mixed  $newsletter MailPoet NewsletterEntity.
	 * @param mixed  $subscriber MailPoet SubscriberEntity, or null.
	 * @param mixed  $queue      MailPoet SendingQueueEntity, or null (preview).
	 * @param string $content    Email content.
	 * @param array  $arguments  Tag arguments.
	 * @param bool   $preview    True when previewing as the current user.
	 */
	public static function shortcode( $shortcode, $newsletter = null, $subscriber = null, $queue = null, $content = '', $arguments = array(), $preview = false ) {
		if ( ! is_string( $shortcode ) || ! preg_match( '/^\[custom:(cashback_[a-z_]+)\s*(?:\||\])/', $shortcode, $m ) ) {
			return $shortcode;
		}
		$tag = $m[1];
		if ( ! array_key_exists( '[custom:' . $tag . ']', self::tags() ) ) {
			return $shortcode;
		}

		$order = self::queue_order( $queue );

		switch ( $tag ) {
			case 'cashback_balance':
			case 'cashback_pending':
				$user_id = $order ? (int) $order->get_customer_id() : self::subscriber_user_id( $subscriber );
				$balance = $user_id ? Wpz_Cr_Ledger::get_balance( $user_id ) : array( 'available' => 0, 'pending' => 0 );
				return Wpz_Cr_Redeem::plain_price( (int) ( 'cashback_balance' === $tag ? $balance['available'] : $balance['pending'] ) );

			case 'cashback_earned':
				if ( ! $order ) {
					return self::is_sample( $queue, $preview ) ? Wpz_Cr_Redeem::plain_price( self::SAMPLE_EARNED ) : '';
				}
				return Wpz_Cr_Redeem::plain_price( max( 0, (int) Wpz_Cr_Refunds::earn_state( $order )['effective'] ) );

			case 'cashback_available_date':
				if ( ! $order ) {
					return self::is_sample( $queue, $preview ) ? self::sample_date() : '';
				}
				return self::available_date( $order );
		}
		return $shortcode;
	}

	/** The order an automation email was queued for, if any. */
	private static function queue_order( $queue ): ?WC_Order {
		if ( ! is_object( $queue ) || ! method_exists( $queue, 'getMeta' ) ) {
			return null;
		}
		$meta = $queue->getMeta();
		$id   = is_array( $meta ) && ! empty( $meta[ self::META_ORDER ] ) ? (int) $meta[ self::META_ORDER ] : 0;
		if ( ! $id ) {
			return null;
		}
		$order = wc_get_order( $id );
		return ( $order instanceof WC_Order && ! $order instanceof WC_Order_Refund ) ? $order : null;
	}

	/** The WordPress user behind a MailPoet subscriber: linked id, else email. */
	private static function subscriber_user_id( $subscriber ): int {
		if ( ! is_object( $subscriber ) ) {
			return 0;
		}
		if ( method_exists( $subscriber, 'getWpUserId' ) && (int) $subscriber->getWpUserId() > 0 ) {
			return (int) $subscriber->getWpUserId();
		}
		if ( method_exists( $subscriber, 'getEmail' ) ) {
			$user = get_user_by( 'email', (string) $subscriber->getEmail() );
			return $user ? (int) $user->ID : 0;
		}
		return 0;
	}

	/**
	 * A preview or test send: no queue, a preview flag, or a queue that no
	 * automation run created.
	 */
	private static function is_sample( $queue, $preview ): bool {
		if ( $preview || ! is_object( $queue ) || ! method_exists( $queue, 'getMeta' ) ) {
			return true;
		}
		$meta = $queue->getMeta();
		return ! is_array( $meta ) || empty( $meta['automation']['run_id'] );
	}

	/** When the order's cashback can be (or could be) spent. */
	private static function available_date( WC_Order $order ): string {
		$entry_id = (int) $order->get_meta( Wpz_Cr_Earn::META_EARN_ENTRY );
		$entry    = $entry_id ? Wpz_Cr_Ledger::get_entry( $entry_id ) : null;
		if ( ! $entry || 'void' === $entry->status ) {
			$state = Wpz_Cr_Ledger::order_earn( $order->get_id() );
			return $state['pending_at'] ? Wpz_Cr_Plugin::date( $state['pending_at'] ) : '';
		}
		return $entry->available_at ? Wpz_Cr_Plugin::date( $entry->available_at ) : Wpz_Cr_Plugin::date( $entry->created_at );
	}

	private static function sample_date(): string {
		$days = (int) Wpz_Cr_Settings::get()['window_days'];
		return wp_date( get_option( 'date_format' ), time() + max( 0, $days ) * DAY_IN_SECONDS );
	}
}
