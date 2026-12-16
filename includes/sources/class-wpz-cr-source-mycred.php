<?php
/**
 * Import source: myCred (wp.org slug mycred). Read only. One point type per import.
 *
 * Point types are the option mycred_types (key => label; mycred_default is the
 * first) and each type's name is in mycred_pref_core (or mycred_pref_core_<key>).
 * A customer's balance is the user meta named after the type key (it may hold
 * decimals); on a multisite subsite without a central log the key ends in
 * _<blog id>. The only money value myCred keeps is its WooCommerce gateway's
 * exchange rate (option woocommerce_mycred_settings: 1 point of point_type =
 * exchange_rate in the store currency). Rewarded orders are rows of its log
 * table ({prefix}myCRED_log) with ref "reward" (product rewards) or
 * "woocommerce_each_order" and ref_id = the order id; a cancellation is a row
 * with ref "order_cancelation" whose ref_id is the LOG ROW id it reverses.
 * Checked against myCred 4.0.5 data on 2026-12-11.
 */

defined( 'ABSPATH' ) || exit;

// Read-only queries over WordPress's user meta and myCred's own log table (prefix plus a literal).
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key

class Wpz_Cr_Source_Mycred extends Wpz_Cr_Import_Source {

	const DEFAULT_TYPE = 'mycred_default';

	public function slug(): string {
		return 'mycred';
	}

	public function label(): string {
		return 'myCred';
	}

	public function unit(): string {
		return self::POINTS;
	}

	public function is_active(): bool {
		return defined( 'myCRED_VERSION' );
	}

	private function central(): bool {
		$network = get_site_option( 'mycred_network' );
		return ! is_multisite() || ! empty( $network['central'] );
	}

	/** The user meta key holding a type's balance on this site. */
	private function meta_key( string $type ): string {
		return ( is_multisite() && get_current_blog_id() > 1 && ! $this->central() ) ? $type . '_' . get_current_blog_id() : $type;
	}

	private function log_table(): string {
		global $wpdb;
		return ( is_multisite() && $this->central() ? $wpdb->base_prefix : $wpdb->prefix ) . 'myCRED_log';
	}

	public function point_types(): array {
		$types = get_option( 'mycred_types' );
		$types = is_array( $types ) && $types ? $types : array( self::DEFAULT_TYPE => 'Points' );
		$out   = array();
		foreach ( $types as $key => $label ) {
			$key = sanitize_key( (string) $key );
			if ( '' === $key ) {
				continue;
			}
			$core        = get_option( self::DEFAULT_TYPE === $key ? 'mycred_pref_core' : 'mycred_pref_core_' . $key );
			$name        = is_array( $core ) && ! empty( $core['name']['plural'] ) ? $core['name']['plural'] : ( is_string( $label ) && '' !== $label ? $label : $key );
			$out[ $key ] = (string) $name;
		}
		return $out;
	}

	private function type( array $options ): string {
		$types = $this->point_types();
		$type  = (string) ( $options['type'] ?? '' );
		return isset( $types[ $type ] ) ? $type : (string) array_key_first( $types );
	}

	public function detect(): bool {
		global $wpdb;
		foreach ( array_keys( $this->point_types() ) as $type ) {
			if ( $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM %i WHERE meta_key = %s AND meta_value <> '' AND meta_value <> '0' LIMIT 1", $wpdb->usermeta, $this->meta_key( $type ) ) ) ) {
				return true;
			}
		}
		return false;
	}

	public function default_rate( array $options ): ?array {
		$gateway = get_option( 'woocommerce_mycred_settings' );
		if ( ! is_array( $gateway ) || ! isset( $gateway['exchange_rate'] ) || ! is_numeric( $gateway['exchange_rate'] ) || (float) $gateway['exchange_rate'] <= 0 ) {
			return null;
		}
		$gateway_type = (string) ( $gateway['point_type'] ?? self::DEFAULT_TYPE );
		if ( $gateway_type !== $this->type( $options ) ) {
			return null;
		}
		// One point's value; a value such as 0.005 becomes 10 points = 0.05.
		return Wpz_Cr_Import::rate_for_point_value( (string) $gateway['exchange_rate'] );
	}

	public function notes( array $options ): array {
		global $wpdb;
		$type  = $this->type( $options );
		$types = $this->point_types();
		/* translators: %s: name of a point type */
		$notes = array( sprintf( __( 'Point type: %s. Only one point type can be imported.', 'zealot-cashback-rewards-for-woocommerce' ), $types[ $type ] ) );
		foreach ( $types as $key => $name ) {
			if ( $key === $type ) {
				continue;
			}
			$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE meta_key = %s AND meta_value <> '' AND meta_value <> '0'", $wpdb->usermeta, $this->meta_key( $key ) ) );
			if ( $count ) {
				/* translators: 1: name of a point type, 2: number of customers */
				$notes[] = sprintf( _n( 'Not imported: %1$s, held by %2$s customer.', 'Not imported: %1$s, held by %2$s customers.', $count, 'zealot-cashback-rewards-for-woocommerce' ), $name, number_format_i18n( $count ) );
			}
		}
		return $notes;
	}

	public function balances( array $options, int $after, int $limit ): array {
		global $wpdb;
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT user_id, meta_value FROM %i
				WHERE meta_key = %s AND meta_value <> '' AND meta_value <> '0' AND user_id > %d
				ORDER BY user_id LIMIT %d",
				$wpdb->usermeta,
				$this->meta_key( $this->type( $options ) ),
				$after,
				$limit
			),
			ARRAY_A
		);
		$out = array();
		foreach ( $rows as $r ) {
			$out[] = array(
				'cursor'  => (int) $r['user_id'],
				'user_id' => (int) $r['user_id'],
				'email'   => '',
				'amount'  => trim( (string) $r['meta_value'] ),
			);
		}
		return $out;
	}

	public function rewarded_orders( array $options, int $after, int $limit ): array {
		global $wpdb;
		$table = $this->log_table();
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) {
			return array();
		}
		$type = $this->type( $options );
		$ids  = array_map(
			'intval',
			(array) $wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT ref_id FROM %i WHERE ref IN ('reward','woocommerce_each_order') AND ctype = %s AND ref_id > %d ORDER BY ref_id LIMIT %d",
					$table,
					$type,
					$after,
					$limit
				)
			)
		);
		$out = array();
		foreach ( $ids as $order_id ) {
			// What the order earned, less any cancellation that points at those log rows.
			$net = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT SUM( l.creds ) + IFNULL( ( SELECT SUM( c.creds ) FROM %i c WHERE c.ref = 'order_cancelation' AND c.ctype = %s AND c.ref_id IN ( SELECT r.id FROM %i r WHERE r.ref IN ('reward','woocommerce_each_order') AND r.ctype = %s AND r.ref_id = %d ) ), 0 )
					FROM %i l WHERE l.ref IN ('reward','woocommerce_each_order') AND l.ctype = %s AND l.ref_id = %d",
					$table,
					$type,
					$table,
					$type,
					$order_id,
					$table,
					$type,
					$order_id
				)
			);
			$net   = null === $net ? '0' : (string) $net;
			$out[] = array(
				'cursor'   => $order_id,
				'order_id' => (float) $net > 0 ? $order_id : 0, // Fully cancelled in myCred: earned nothing, leave it free.
				'amount'   => (float) $net > 0 ? $net : null,
			);
		}
		return $out;
	}
}
// phpcs:enable
