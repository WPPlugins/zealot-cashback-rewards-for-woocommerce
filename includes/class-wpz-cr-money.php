<?php
/**
 * Money arithmetic in integer minor units (cents for USD).
 *
 * Every stored amount in this plugin is an integer count of the currency's
 * smallest unit. Floats are only ever touched at the edges: reading a
 * WooCommerce order total, and handing a decimal string to wc_price(). This
 * class has no WordPress dependency so it can be unit-tested on its own; the
 * caller passes the store's decimals and separators in.
 */

defined( 'ABSPATH' ) || exit;

class Wpz_Cr_Money {

	const ROUND_NEAREST = 'nearest';
	const ROUND_DOWN    = 'down';
	const ROUND_UP      = 'up';

	/** Percentages are kept to this many decimal places (12.3456%). */
	const PERCENT_SCALE = 10000;

	/**
	 * Parse what a person typed ("2.70", "$2.70", "1,234.5", "2,70") into minor units.
	 *
	 * Returns null for anything that is not a non-negative amount. Extra
	 * decimal places beyond the currency's are rounded half up, so "2.705"
	 * becomes 271 cents rather than being rejected.
	 *
	 * @param mixed  $input        Raw input.
	 * @param int    $decimals     Currency decimals (2 for USD, 0 for JPY).
	 * @param string $decimal_sep  Store decimal separator.
	 * @param string $thousand_sep Store thousand separator.
	 */
	public static function parse( $input, int $decimals = 2, string $decimal_sep = '.', string $thousand_sep = ',' ): ?int {
		if ( is_int( $input ) ) {
			return $input >= 0 ? $input * ( 10 ** $decimals ) : null;
		}
		if ( is_float( $input ) ) {
			return $input >= 0 ? self::from_float( $input, $decimals ) : null;
		}
		$s = trim( (string) $input );
		if ( '' === $s ) {
			return null;
		}
		if ( '-' === $s[0] ) {
			return null;
		}

		// Only a plain number, with at most a currency symbol or a short
		// currency code around it. Everything else is dropped below, which
		// would read "1e3" as 13.00, a date as millions and the accounting
		// negative "(5.00)" as 5.00.
		$plain = (string) preg_replace( '/[\s\x{00A0}\x{202F}]+/u', '', $s );
		$plain = (string) preg_replace( '/\p{Sc}/u', '', $plain );
		$plain = (string) preg_replace( '/^\p{L}{1,4}\.?(?=[\d.,])|(?<=\d)\p{L}{1,4}\.?$/u', '', $plain );
		if ( ! preg_match( '/^[\d.,\'\x{2019}]+$/u', $plain ) ) {
			return null;
		}

		// Drop currency symbols, letters and spaces (including non-breaking).
		$s = preg_replace( '/[^\d.,\'\x{2019}]/u', '', $s );
		if ( null === $s || '' === $s ) {
			return null;
		}

		// Work out which character is the decimal point. The store setting
		// wins, but "2.70" typed into a comma-decimal store (or the reverse)
		// is still understood when it can only mean one thing.
		$dec       = $decimal_sep;
		$last_dot  = strrpos( $s, '.' );
		$last_coma = strrpos( $s, ',' );
		$has_store_dec = '' !== $dec && false !== strpos( $s, $dec );
		if ( false !== $last_dot && false !== $last_coma ) {
			// Both present ("1.234,56" or "1,234.56"): the last one is the decimal point.
			$dec = $last_dot > $last_coma ? '.' : ',';
		} elseif ( ! $has_store_dec ) {
			$other = ( ',' === $decimal_sep ) ? '.' : ',';
			$pos   = strrpos( $s, $other );
			// A single separator followed by 1 or 2 digits reads as a decimal point.
			if ( false !== $pos && 1 === substr_count( $s, $other ) && strlen( $s ) - $pos - 1 <= 2 && strlen( $s ) - $pos - 1 >= 1 ) {
				$dec = $other;
			}
		}

		// A decimal point can only appear once ("2.7.0" is a typo, not $27).
		if ( '' !== $dec && substr_count( $s, $dec ) > 1 ) {
			return null;
		}

		$int_part  = $s;
		$frac_part = '';
		if ( '' !== $dec && false !== ( $p = strrpos( $s, $dec ) ) ) {
			$int_part  = substr( $s, 0, $p );
			$frac_part = substr( $s, $p + 1 );
		}
		// Whatever is left in the integer part that is not a digit is grouping.
		$int_part = preg_replace( '/\D/', '', $int_part );
		if ( preg_match( '/\D/', $frac_part ) ) {
			return null;
		}
		if ( '' === $int_part && '' === $frac_part ) {
			return null;
		}
		if ( strlen( $int_part ) > 12 ) {
			return null; // Absurd amount; also keeps us far from integer overflow.
		}

		$int_part = '' === $int_part ? '0' : $int_part;
		$minor    = (int) $int_part * ( 10 ** $decimals );

		if ( $decimals > 0 ) {
			$frac   = str_pad( substr( $frac_part, 0, $decimals ), $decimals, '0' );
			$minor += (int) $frac;
		}
		// Half-up on the first dropped digit.
		$dropped = substr( $frac_part, $decimals, 1 );
		if ( '' !== $dropped && (int) $dropped >= 5 ) {
			++$minor;
		}
		return $minor;
	}

	/** A WooCommerce float (order total, line total) to minor units. */
	public static function from_float( $value, int $decimals = 2 ): int {
		// Round to the currency's decimals first, as WooCommerce does. PHP 8.4
		// dropped round()'s pre-rounding, so 0.145 * 100 (14.499999999999998)
		// would otherwise be 14 there and 15 on older PHP.
		return (int) round( round( (float) $value, $decimals ) * ( 10 ** $decimals ) );
	}

	/** Minor units to a plain decimal string ("2.72"), for wc_price() or inputs. */
	public static function to_decimal( int $minor, int $decimals = 2 ): string {
		$neg   = $minor < 0;
		$minor = abs( $minor );
		if ( 0 === $decimals ) {
			return ( $neg ? '-' : '' ) . $minor;
		}
		$factor = 10 ** $decimals;
		$whole  = intdiv( $minor, $factor );
		$frac   = str_pad( (string) ( $minor % $factor ), $decimals, '0', STR_PAD_LEFT );
		return ( $neg ? '-' : '' ) . $whole . '.' . $frac;
	}

	/**
	 * Normalise a percentage setting ("10", "12.5", "12,5") to a scaled integer.
	 * Returns null for invalid or negative values; values above 100 are allowed
	 * by the math but clamped by the settings sanitizer.
	 */
	public static function parse_percent( $input ): ?int {
		$s = str_replace( ',', '.', trim( (string) $input ) );
		$s = rtrim( $s, '%' );
		if ( ! preg_match( '/^\d{1,3}(\.\d+)?$/', $s ) ) {
			return null;
		}
		$parts = explode( '.', $s );
		$frac  = isset( $parts[1] ) ? $parts[1] : '';
		$digits = strlen( (string) self::PERCENT_SCALE ) - 1;
		$scaled = (int) $parts[0] * self::PERCENT_SCALE + (int) str_pad( substr( $frac, 0, $digits ), $digits, '0' );
		if ( strlen( $frac ) > $digits && (int) $frac[ $digits ] >= 5 ) {
			++$scaled;
		}
		return $scaled;
	}

	/**
	 * Percentage of an amount, rounded to a whole minor unit.
	 *
	 * @param int    $minor          Base amount in minor units (>= 0).
	 * @param int    $percent_scaled Percentage times PERCENT_SCALE (10% = 100000).
	 * @param string $mode           nearest | down | up.
	 */
	public static function percent_of( int $minor, int $percent_scaled, string $mode = self::ROUND_NEAREST ): int {
		if ( $minor <= 0 || $percent_scaled <= 0 ) {
			return 0;
		}
		return self::div_round( $minor * $percent_scaled, 100 * self::PERCENT_SCALE, $mode );
	}

	/**
	 * Share of an amount: $minor * $part / $whole, rounded. Used for
	 * proportional refunds, so it must never hand back more than $minor.
	 */
	public static function share( int $minor, int $part, int $whole, string $mode = self::ROUND_NEAREST ): int {
		if ( $minor <= 0 || $part <= 0 || $whole <= 0 ) {
			return 0;
		}
		if ( $part >= $whole ) {
			return $minor;
		}
		return min( $minor, self::div_round( $minor * $part, $whole, $mode ) );
	}

	/** Integer division of non-negative numbers with an explicit rounding mode. */
	public static function div_round( int $num, int $den, string $mode = self::ROUND_NEAREST ): int {
		$q = intdiv( $num, $den );
		$r = $num % $den;
		if ( 0 === $r ) {
			return $q;
		}
		switch ( $mode ) {
			case self::ROUND_DOWN:
				return $q;
			case self::ROUND_UP:
				return $q + 1;
			default:
				return ( 2 * $r >= $den ) ? $q + 1 : $q;
		}
	}
}
