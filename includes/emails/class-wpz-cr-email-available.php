<?php
/**
 * "Your cashback is ready to spend": sent when a pending amount clears the
 * return window. Not sent when the window is 0, because the order email
 * already says the cashback is ready.
 */

defined( 'ABSPATH' ) || exit;

class Wpz_Cr_Email_Available extends WC_Email {

	/** @var object|null Ledger row. */
	public $entry = null;

	public function __construct() {
		$this->id             = 'wpz_cr_cashback_available';
		$this->customer_email = true;
		$this->title          = __( 'Cashback ready to spend', 'zealot-cashback-rewards-for-woocommerce' );
		$this->description    = __( 'Sent to the customer when cashback from an order has passed the return window and can be spent.', 'zealot-cashback-rewards-for-woocommerce' );
		$this->template_base  = WPZ_CR_PLUGIN_DIR . 'templates/';
		$this->template_html  = 'emails/cashback-available.php';
		$this->template_plain = 'emails/plain/cashback-available.php';
		$this->placeholders   = array( '{amount}' => '' );

		add_action( 'wpz_cr_entry_released_notification', array( $this, 'trigger' ), 10, 3 );
		parent::__construct();
		// esc_html() writes ' as &#039;, which WooCommerce's plain-text cleanup does not
		// turn back: its last rule deletes any entity it does not know. So first.
		array_unshift( $this->plain_search, '/&#0*39;/' );
		array_unshift( $this->plain_replace, "'" );
	}

	public function get_default_subject() {
		return __( 'Your {amount} cashback is ready to spend', 'zealot-cashback-rewards-for-woocommerce' );
	}

	public function get_default_heading() {
		return __( 'Your cashback is ready', 'zealot-cashback-rewards-for-woocommerce' );
	}

	public function get_default_additional_content() {
		return __( 'It comes off at checkout: just choose how much to use.', 'zealot-cashback-rewards-for-woocommerce' );
	}

	/**
	 * @param int $entry_id Ledger row released.
	 * @param int $user_id  Customer.
	 * @param int $amount   Minor units.
	 */
	public function trigger( $entry_id, $user_id = 0, $amount = 0 ) {
		$this->setup_locale();
		$entry = Wpz_Cr_Ledger::get_entry( (int) $entry_id );
		$user  = $entry ? get_userdata( (int) $entry->user_id ) : false;
		if ( $entry && 'earn' === $entry->type && $user && $this->is_enabled() ) {
			$this->entry                      = $entry;
			$this->object                     = $user;
			$this->recipient                  = $user->user_email;
			$this->placeholders['{amount}']   = Wpz_Cr_Redeem::plain_price( (int) $entry->amount );
			$this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
		}
		$this->restore_locale();
	}

	private function args( bool $plain ): array {
		return array_merge(
			Wpz_Cr_Emails::args_for_entry( $this->entry ),
			array(
				'email_heading'      => $this->get_heading(),
				'additional_content' => $this->get_additional_content(),
				'sent_to_admin'      => false,
				'plain_text'         => $plain,
				'email'              => $this,
			)
		);
	}

	public function get_content_html() {
		return wc_get_template_html( $this->template_html, $this->args( false ), 'zealot-cashback-rewards/', $this->template_base );
	}

	public function get_content_plain() {
		return wc_get_template_html( $this->template_plain, $this->args( true ), 'zealot-cashback-rewards/', $this->template_base );
	}
}
