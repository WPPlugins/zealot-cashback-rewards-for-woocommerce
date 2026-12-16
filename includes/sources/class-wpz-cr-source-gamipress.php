<?php
/**
 * Import source: GamiPress (wp.org slug gamipress). Read only. One points type per import.
 *
 * Points types are published posts of type points-type (post_name is the key,
 * post meta _gamipress_plural_name the name). A customer's balance is the
 * user meta _gamipress_<key>_points, a whole number. On multisite GamiPress
 * keeps it as a user OPTION: the blog prefix comes first unless it is
 * network-wide active. GamiPress has no money value for points and its core
 * plugin rewards no orders, so the store enters the rate and there is no
 * orders step. Checked against GamiPress 8.2.4 data on 2026-12-11.
 */

defined( 'ABSPATH' ) || exit;

// Read-only queries over WordPress's own posts and user meta tables.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key

class Wpz_Cr_Source_Gamipress extends Wpz_Cr_Import_Source {

	public function slug(): string {
		return 'gamipress';
	}

	public function label(): string {
		return 'GamiPress';
	}

	public function unit(): string {
		return self::POINTS;
	}

	public function is_active(): bool {
		return function_exists( 'GamiPress' );
	}

	private function meta_key( string $type ): string {
		global $wpdb;
		$key = '_gamipress_' . $type . '_points';
		if ( is_multisite() ) {
			$network = (array) get_site_option( 'active_sitewide_plugins', array() );
			if ( ! isset( $network['gamipress/gamipress.php'] ) ) {
				$key = $wpdb->get_blog_prefix() . $key;
			}
		}
		return $key;
	}

	public function point_types(): array {
		global $wpdb;
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_name, post_title FROM %i WHERE post_type = %s AND post_status = %s ORDER BY menu_order, ID", $wpdb->posts, 'points-type', 'publish' ), ARRAY_A );
		$out  = array();
		foreach ( $rows as $r ) {
			$key = sanitize_key( (string) $r['post_name'] );
			if ( '' === $key ) {
				continue;
			}
			$plural      = (string) get_post_meta( (int) $r['ID'], '_gamipress_plural_name', true );
			$out[ $key ] = '' !== $plural ? $plural : (string) $r['post_title'];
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

	public function notes( array $options ): array {
		global $wpdb;
		$type  = $this->type( $options );
		$types = $this->point_types();
		if ( '' === $type ) {
			return array();
		}
		/* translators: %s: name of a points type */
		$notes = array( sprintf( __( 'Points type: %s. Only one points type can be imported.', 'zealot-cashback-rewards-for-woocommerce' ), $types[ $type ] ) );
		foreach ( $types as $key => $name ) {
			if ( $key === $type ) {
				continue;
			}
			$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE meta_key = %s AND meta_value <> '' AND meta_value <> '0'", $wpdb->usermeta, $this->meta_key( $key ) ) );
			if ( $count ) {
				/* translators: 1: name of a points type, 2: number of customers */
				$notes[] = sprintf( _n( 'Not imported: %1$s, held by %2$s customer.', 'Not imported: %1$s, held by %2$s customers.', $count, 'zealot-cashback-rewards-for-woocommerce' ), $name, number_format_i18n( $count ) );
			}
		}
		return $notes;
	}

	public function balances( array $options, int $after, int $limit ): array {
		global $wpdb;
		$type = $this->type( $options );
		if ( '' === $type ) {
			return array();
		}
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT user_id, meta_value FROM %i
				WHERE meta_key = %s AND meta_value <> '' AND meta_value <> '0' AND user_id > %d
				ORDER BY user_id LIMIT %d",
				$wpdb->usermeta,
				$this->meta_key( $type ),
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
}
// phpcs:enable
