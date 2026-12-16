<?php
/**
 * Admin list of customers with a cashback balance.
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

// Custom table joined to users; see the note in class-wpz-cr-ledger.php.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

class Wpz_Cr_Customers_Table extends WP_List_Table {

	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'customer',
				'plural'   => 'customers',
				'ajax'     => false,
			)
		);
	}

	public function get_columns() {
		return array(
			'customer'        => __( 'Customer', 'zealot-cashback-rewards-for-woocommerce' ),
			'available'       => __( 'Available', 'zealot-cashback-rewards-for-woocommerce' ),
			'pending'         => __( 'Pending', 'zealot-cashback-rewards-for-woocommerce' ),
			'lifetime_earned' => __( 'Earned (lifetime)', 'zealot-cashback-rewards-for-woocommerce' ),
			'lifetime_spent'  => __( 'Spent (lifetime)', 'zealot-cashback-rewards-for-woocommerce' ),
			'last_activity'   => __( 'Last activity', 'zealot-cashback-rewards-for-woocommerce' ),
		);
	}

	protected function get_sortable_columns() {
		return array(
			'available'       => array( 'available', true ),
			'pending'         => array( 'pending', true ),
			'lifetime_earned' => array( 'lifetime_earned', true ),
			'lifetime_spent'  => array( 'lifetime_spent', true ),
			'last_activity'   => array( 'last_activity_at', true ),
		);
	}

	public function prepare_items() {
		global $wpdb;
		$bal      = Wpz_Cr_Install::balances_table();
		$per_page = 25;
		$paged    = $this->get_pagenum();

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only list filters.
		$allowed = array( 'available', 'pending', 'lifetime_earned', 'lifetime_spent', 'last_activity_at' );
		$orderby = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'available';
		$orderby = in_array( $orderby, $allowed, true ) ? $orderby : 'available';
		$order   = ( isset( $_GET['order'] ) && 'asc' === strtolower( sanitize_key( wp_unslash( $_GET['order'] ) ) ) ) ? 'ASC' : 'DESC';
		$search  = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$offset = ( $paged - 1 ) * $per_page;
		$like   = '%' . $wpdb->esc_like( $search ) . '%';

		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i b INNER JOIN %i u ON u.ID = b.user_id WHERE ( %s = '' OR u.user_email LIKE %s OR u.display_name LIKE %s OR u.user_login LIKE %s )",
				$bal,
				$wpdb->users,
				$search,
				$like,
				$like,
				$like
			)
		);
		// The direction is one of two fixed strings; the column was checked against $allowed.
		if ( 'ASC' === $order ) {
			$this->items = (array) $wpdb->get_results(
				$wpdb->prepare(
					"SELECT b.*, u.display_name, u.user_email FROM %i b INNER JOIN %i u ON u.ID = b.user_id WHERE ( %s = '' OR u.user_email LIKE %s OR u.display_name LIKE %s OR u.user_login LIKE %s ) ORDER BY %i ASC, b.user_id ASC LIMIT %d OFFSET %d",
					$bal,
					$wpdb->users,
					$search,
					$like,
					$like,
					$like,
					$orderby,
					$per_page,
					$offset
				)
			);
		} else {
			$this->items = (array) $wpdb->get_results(
				$wpdb->prepare(
					"SELECT b.*, u.display_name, u.user_email FROM %i b INNER JOIN %i u ON u.ID = b.user_id WHERE ( %s = '' OR u.user_email LIKE %s OR u.display_name LIKE %s OR u.user_login LIKE %s ) ORDER BY %i DESC, b.user_id ASC LIMIT %d OFFSET %d",
					$bal,
					$wpdb->users,
					$search,
					$like,
					$like,
					$like,
					$orderby,
					$per_page,
					$offset
				)
			);
		}

		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns() );
		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => $per_page,
				'total_pages' => (int) ceil( $total / $per_page ),
			)
		);
	}

	protected function column_customer( $item ) {
		$url = Wpz_Cr_Admin::customer_url( (int) $item->user_id );
		return sprintf(
			'<strong><a href="%1$s">%2$s</a></strong><br><span class="description">%3$s</span>',
			esc_url( $url ),
			esc_html( $item->display_name ),
			esc_html( $item->user_email )
		);
	}

	protected function column_default( $item, $column_name ) {
		switch ( $column_name ) {
			case 'available':
			case 'pending':
			case 'lifetime_earned':
			case 'lifetime_spent':
				return wp_kses_post( Wpz_Cr_Plugin::price( (int) $item->$column_name ) );
			case 'last_activity':
				return esc_html( Wpz_Cr_Plugin::date( $item->last_activity_at ) );
		}
		return '';
	}

	public function no_items() {
		esc_html_e( 'No customers have cashback yet.', 'zealot-cashback-rewards-for-woocommerce' );
	}
}
// phpcs:enable
