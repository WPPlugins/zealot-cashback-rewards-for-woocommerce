<?php
/**
 * "Log in or create an account to earn $X cashback": the links, and bringing
 * the customer back to the cart or checkout afterwards.
 *
 * The links go through admin-post.php (never page-cached), which remembers the
 * destination in a short-lived cookie and forwards to the site's own login or
 * sign-up page. The first front-end page the customer loads while logged in
 * then sends them back. Working from "logged in on the next page" rather than
 * from any one login form means it also works for social login buttons and
 * for WordPress sign-up, where the customer first sets a password from an
 * email and only then logs in.
 *
 * Only "cart" and "checkout" are accepted as destinations, so the link cannot
 * be used to send anyone to another address.
 */

defined( 'ABSPATH' ) || exit;

class Wpz_Cr_Return {

	const COOKIE  = 'wpz_cr_return';
	const ACTION  = 'wpz_cr_go';
	const TARGETS = array( 'cart', 'checkout' );

	public static function init(): void {
		add_action( 'admin_post_nopriv_' . self::ACTION, array( __CLASS__, 'go' ) );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'go' ) );
		add_action( 'template_redirect', array( __CLASS__, 'maybe_return' ), 1 );
	}

	/** Can a visitor create an account somewhere on this site? */
	public static function can_register(): bool {
		return 'yes' === get_option( 'woocommerce_enable_myaccount_registration' ) || (bool) get_option( 'users_can_register' );
	}

	/** The link the message uses: "login" or "register", back to "cart" or "checkout". */
	public static function link( string $to, string $return ): string {
		return add_query_arg(
			array(
				'action' => self::ACTION,
				'to'     => 'register' === $to ? 'register' : 'login',
				'return' => in_array( $return, self::TARGETS, true ) ? $return : 'cart',
			),
			admin_url( 'admin-post.php' )
		);
	}

	/** Base for the block panel, which adds &to= and &return= itself. */
	public static function base(): string {
		return add_query_arg( 'action', self::ACTION, admin_url( 'admin-post.php' ) );
	}

	private static function target_url( string $return ): string {
		return 'checkout' === $return ? wc_get_checkout_url() : wc_get_cart_url();
	}

	/** admin-post handler: remember where to come back to, forward to login or sign-up. */
	public static function go(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- a navigation link: it only sets where to return to, from a fixed list.
		$return = isset( $_GET['return'] ) ? sanitize_key( wp_unslash( $_GET['return'] ) ) : 'cart';
		$to     = isset( $_GET['to'] ) ? sanitize_key( wp_unslash( $_GET['to'] ) ) : 'login';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$return = in_array( $return, self::TARGETS, true ) ? $return : 'cart';
		$target = self::target_url( $return );

		if ( is_user_logged_in() ) {
			wp_safe_redirect( $target );
			exit;
		}

		setcookie(
			self::COOKIE,
			$return,
			array(
				'expires'  => time() + HOUR_IN_SECONDS,
				'path'     => COOKIEPATH ? COOKIEPATH : '/',
				'domain'   => COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);

		if ( 'register' === $to && self::can_register() ) {
			if ( 'yes' === get_option( 'woocommerce_enable_myaccount_registration' ) ) {
				$url = wc_get_page_permalink( 'myaccount' );
			} else {
				// WordPress sign-up emails a set-password link; after that the
				// customer logs in, and maybe_return() brings them back. The
				// redirect_to keeps the "check your email" screen pointing there too.
				$url = add_query_arg(
					'redirect_to',
					rawurlencode( add_query_arg( array( 'checkemail' => 'registered', 'redirect_to' => rawurlencode( $target ) ), wp_login_url() ) ),
					wp_registration_url()
				);
			}
		} else {
			$url = wp_login_url( $target );
		}

		nocache_headers();
		wp_safe_redirect( (string) apply_filters( 'wpz_cr_return_link_destination', $url, $to, $return ) );
		exit;
	}

	/** First page loaded while logged in, with a remembered destination: go there once. */
	public static function maybe_return(): void {
		if ( empty( $_COOKIE[ self::COOKIE ] ) || ! is_user_logged_in() ) {
			return;
		}
		$return = sanitize_key( wp_unslash( $_COOKIE[ self::COOKIE ] ) );
		setcookie( self::COOKIE, '', time() - HOUR_IN_SECONDS, COOKIEPATH ? COOKIEPATH : '/', COOKIE_DOMAIN ? COOKIE_DOMAIN : '', is_ssl(), true );
		if ( ! in_array( $return, self::TARGETS, true ) ) {
			return;
		}
		if ( ( 'cart' === $return && is_cart() ) || ( 'checkout' === $return && is_checkout() ) ) {
			return; // Already there.
		}
		wp_safe_redirect( self::target_url( $return ) );
		exit;
	}
}
