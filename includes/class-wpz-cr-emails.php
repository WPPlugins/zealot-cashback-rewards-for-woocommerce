<?php
/**
 * Registers the plugin's WooCommerce emails. They appear under WooCommerce,
 * Settings, Emails, where the store turns them on or off and edits subject,
 * heading and extra text like any core email.
 */

defined( 'ABSPATH' ) || exit;

class Wpz_Cr_Emails {

	public static function init(): void {
		add_filter( 'woocommerce_email_classes', array( __CLASS__, 'register' ) );
		// Let WooCommerce route these actions to the emails (and defer them
		// when "background emails" is on), firing {action}_notification.
		add_filter( 'woocommerce_email_actions', array( __CLASS__, 'actions' ) );
		add_filter( 'woocommerce_email_preview_placeholders', array( __CLASS__, 'preview_placeholders' ), 10, 2 );
	}

	public static function register( array $emails ): array {
		require_once WPZ_CR_PLUGIN_DIR . 'includes/emails/class-wpz-cr-email-available.php';
		require_once WPZ_CR_PLUGIN_DIR . 'includes/emails/class-wpz-cr-email-adjusted.php';
		$emails['Wpz_Cr_Email_Available'] = new Wpz_Cr_Email_Available();
		$emails['Wpz_Cr_Email_Adjusted']  = new Wpz_Cr_Email_Adjusted();
		return $emails;
	}

	/** Sample {amount} for WooCommerce's email preview, which never runs trigger(). */
	public static function preview_placeholders( $placeholders, $email_type = '' ) {
		if ( is_array( $placeholders ) && in_array( $email_type, array( 'Wpz_Cr_Email_Available', 'Wpz_Cr_Email_Adjusted' ), true ) ) {
			$placeholders['{amount}'] = Wpz_Cr_Redeem::plain_price( 500 );
		}
		return $placeholders;
	}

	public static function actions( array $actions ): array {
		$actions[] = 'wpz_cr_entry_released';
		$actions[] = 'wpz_cr_notify_adjustment';
		return $actions;
	}

	/** Shared template args for a ledger row. */
	public static function args_for_entry( $entry ): array {
		// WooCommerce's email preview (Settings, Emails) renders the email with
		// no ledger row behind it. Show a sample instead of warnings.
		if ( ! is_object( $entry ) ) {
			$entry = (object) array(
				'user_id'          => get_current_user_id(),
				'amount'           => 500,
				'order_id'         => 0,
				'note'             => '',
				'customer_visible' => 0,
			);
		}
		$balance = Wpz_Cr_Ledger::get_balance( (int) $entry->user_id );
		return array(
			'amount'      => Wpz_Cr_Redeem::plain_price( abs( (int) $entry->amount ) ),
			'added'       => (int) $entry->amount > 0,
			'balance'     => Wpz_Cr_Redeem::plain_price( $balance['available'] ),
			'pending'     => $balance['pending'] > 0 ? Wpz_Cr_Redeem::plain_price( $balance['pending'] ) : '',
			'order'       => $entry->order_id ? wc_get_order( (int) $entry->order_id ) : false,
			'note'        => ( ! empty( $entry->note ) && (int) $entry->customer_visible ) ? (string) $entry->note : '',
			'account_url' => wc_get_endpoint_url( Wpz_Cr_Account::endpoint(), '', wc_get_page_permalink( 'myaccount' ) ),
		);
	}
}
