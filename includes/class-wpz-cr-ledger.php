<?php
/**
 * The ledger: the ONLY code that changes a customer's cashback balance.
 *
 * Every movement is a row in wpz_cr_ledger. The balances table is a cache of
 * the ledger, updated in the same database transaction as the row it comes
 * from, and can be rebuilt from the ledger at any time (rebuild_balance()).
 *
 * Two guarantees matter for real money:
 *  - Idempotency: a row with an idempotency key is written at most once, so an
 *    order that flips to "completed" twice cannot pay twice.
 *  - No overspending: a debit is a single conditional UPDATE
 *    (available >= amount), so two tabs or a double click cannot take a
 *    balance below zero.
 *
 * Rows are never deleted. The only field that changes after insert is a
 * pending row's status (pending -> available, or pending -> void).
 */

defined( 'ABSPATH' ) || exit;

// Custom tables with no core API: direct queries are the only option, the
// table names are $wpdb->prefix plus a literal (never input), and caching a
// money balance would be wrong. Values always go through prepare().
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

class Wpz_Cr_Ledger {

	const STATUS_AVAILABLE = 'available';
	const STATUS_PENDING   = 'pending';
	const STATUS_VOID      = 'void';
	/** Imported from a previous program: shown in history, never counted. */
	const STATUS_HISTORY   = 'history';

	/** Types that count towards lifetime earned when positive. */
	const EARNING_TYPES = array( 'earn', 'bonus', 'adjust', 'migration' );

	/**
	 * Write one movement.
	 *
	 * @param array $args {
	 *   @type int    $user_id          Required.
	 *   @type int    $amount           Minor units, signed. Required, non-zero.
	 *   @type string $type             earn | spend | earn_reversal | spend_restore | adjust | expire | bonus | migration.
	 *   @type string $status           available (default) | pending. Pending must be positive.
	 *   @type string $available_at     GMT 'Y-m-d H:i:s' when a pending row matures.
	 *   @type int    $order_id
	 *   @type int    $refund_id
	 *   @type string $rule_id
	 *   @type string $note
	 *   @type bool   $customer_visible Whether the customer sees the NOTE; the movement itself is always shown. Default true.
	 *   @type int    $actor_id         Admin who made a manual change.
	 *   @type string $idempotency_key  Unique; a repeat returns the first row's id.
	 * }
	 * @return int|WP_Error Ledger row id.
	 */
	public static function record( array $args ) {
		global $wpdb;

		$user_id = absint( $args['user_id'] ?? 0 );
		$amount  = (int) ( $args['amount'] ?? 0 );
		$type    = sanitize_key( $args['type'] ?? '' );
		$status  = ( $args['status'] ?? self::STATUS_AVAILABLE ) === self::STATUS_PENDING ? self::STATUS_PENDING : self::STATUS_AVAILABLE;
		$key     = isset( $args['idempotency_key'] ) ? substr( (string) $args['idempotency_key'], 0, 100 ) : null;

		if ( ! $user_id || 0 === $amount || '' === $type ) {
			return new WP_Error( 'wpz_cr_invalid', 'Ledger write needs a user, a non-zero amount and a type.' );
		}
		if ( self::STATUS_PENDING === $status && $amount < 0 ) {
			return new WP_Error( 'wpz_cr_invalid', 'A pending movement must be positive.' );
		}

		if ( null !== $key ) {
			$existing = self::find_id_by_key( $key );
			if ( $existing ) {
				return $existing;
			}
		}

		$ledger = Wpz_Cr_Install::ledger_table();
		$bal    = Wpz_Cr_Install::balances_table();
		$now    = current_time( 'mysql', true );

		$wpdb->query( 'START TRANSACTION' );

		self::ensure_balance_row( $user_id );

		if ( $amount < 0 ) {
			// Guarded debit: succeeds only if the money is there.
			$spent    = ( 'spend' === $type ) ? -$amount : 0;
			$reversed = ( 'earn_reversal' === $type ) ? -$amount : 0;
			$changed  = $wpdb->query(
				$wpdb->prepare(
					"UPDATE %i SET available = available + %d, lifetime_spent = lifetime_spent + %d, lifetime_earned = GREATEST(0, lifetime_earned - %d), last_activity_at = %s WHERE user_id = %d AND available >= %d",
					$bal,
					$amount,
					$spent,
					$reversed,
					$now,
					$user_id,
					-$amount
				)
			);
			if ( 1 !== (int) $changed ) {
				$wpdb->query( 'ROLLBACK' );
				return new WP_Error( 'wpz_cr_insufficient', __( 'Not enough cashback available.', 'zealot-cashback-rewards-for-woocommerce' ) );
			}
		} elseif ( self::STATUS_PENDING === $status ) {
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE %i SET pending = pending + %d, last_activity_at = %s WHERE user_id = %d",
					$bal,
					$amount,
					$now,
					$user_id
				)
			);
		} else {
			$earned   = in_array( $type, self::EARNING_TYPES, true ) ? $amount : 0;
			$restored = ( 'spend_restore' === $type ) ? $amount : 0;
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE %i SET available = available + %d, lifetime_earned = lifetime_earned + %d, lifetime_spent = GREATEST(0, lifetime_spent - %d), last_activity_at = %s WHERE user_id = %d",
					$bal,
					$amount,
					$earned,
					$restored,
					$now,
					$user_id
				)
			);
		}

		$balance_after = (int) $wpdb->get_var( $wpdb->prepare( "SELECT available FROM %i WHERE user_id = %d", $bal, $user_id ) );

		$inserted = $wpdb->insert(
			$ledger,
			array(
				'user_id'          => $user_id,
				'amount'           => $amount,
				'balance_after'    => $balance_after,
				'type'             => $type,
				'status'           => $status,
				'order_id'         => isset( $args['order_id'] ) ? absint( $args['order_id'] ) : null,
				'refund_id'        => isset( $args['refund_id'] ) ? absint( $args['refund_id'] ) : null,
				'rule_id'          => isset( $args['rule_id'] ) ? substr( sanitize_key( $args['rule_id'] ), 0, 64 ) : null,
				'note'             => isset( $args['note'] ) ? sanitize_textarea_field( (string) $args['note'] ) : null,
				'customer_visible' => ( $args['customer_visible'] ?? true ) ? 1 : 0,
				'actor_id'         => isset( $args['actor_id'] ) ? absint( $args['actor_id'] ) : null,
				'idempotency_key'  => $key,
				'available_at'     => self::STATUS_PENDING === $status ? ( $args['available_at'] ?? $now ) : null,
				'created_at'       => $now,
			),
			array( '%d', '%d', '%d', '%s', '%s', '%d', '%d', '%s', '%s', '%d', '%d', '%s', '%s', '%s' )
		);

		if ( ! $inserted ) {
			// Most likely a concurrent write with the same idempotency key won.
			$wpdb->query( 'ROLLBACK' );
			if ( null !== $key ) {
				$existing = self::find_id_by_key( $key );
				if ( $existing ) {
					return $existing;
				}
			}
			return new WP_Error( 'wpz_cr_db', 'Could not write the ledger row.' );
		}

		$id = (int) $wpdb->insert_id;
		$wpdb->query( 'COMMIT' );

		do_action( 'wpz_cr_ledger_written', $id, $user_id, $amount, $type, $status );
		return $id;
	}

	/**
	 * Mature a pending row: pending -> available. Safe to call twice.
	 *
	 * @return bool True if this call released it.
	 */
	public static function release( int $entry_id ): bool {
		global $wpdb;
		$ledger = Wpz_Cr_Install::ledger_table();
		$bal    = Wpz_Cr_Install::balances_table();

		$wpdb->query( 'START TRANSACTION' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE id = %d FOR UPDATE", $ledger, $entry_id ) );
		if ( ! $row || self::STATUS_PENDING !== $row->status ) {
			$wpdb->query( 'ROLLBACK' );
			return false;
		}
		$amount = (int) $row->amount;
		$earned = in_array( $row->type, self::EARNING_TYPES, true ) ? $amount : 0;
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET pending = GREATEST(0, pending - %d), available = available + %d, lifetime_earned = lifetime_earned + %d, last_activity_at = %s WHERE user_id = %d",
				$bal,
				$amount,
				$amount,
				$earned,
				current_time( 'mysql', true ),
				(int) $row->user_id
			)
		);
		$after = (int) $wpdb->get_var( $wpdb->prepare( "SELECT available FROM %i WHERE user_id = %d", $bal, (int) $row->user_id ) );
		$wpdb->update(
			$ledger,
			array(
				'status'        => self::STATUS_AVAILABLE,
				'balance_after' => $after,
			),
			array( 'id' => $entry_id ),
			array( '%s', '%d' ),
			array( '%d' )
		);
		$wpdb->query( 'COMMIT' );

		do_action( 'wpz_cr_entry_released', $entry_id, (int) $row->user_id, $amount );
		return true;
	}

	/** Pending rows whose time has come (for the safety sweep). */
	public static function due_pending_ids( int $limit = 200 ): array {
		global $wpdb;
		$ledger = Wpz_Cr_Install::ledger_table();
		return array_map(
			'intval',
			(array) $wpdb->get_col(
				$wpdb->prepare(
					"SELECT id FROM %i WHERE status = %s AND available_at <= %s ORDER BY available_at ASC LIMIT %d",
					$ledger,
					self::STATUS_PENDING,
					current_time( 'mysql', true ),
					$limit
				)
			)
		);
	}

	/**
	 * Net cashback spent on one order (spends minus restores), as a positive number.
	 *
	 * @return array{net:int,rows:int}
	 */
	public static function order_spend( int $order_id ): array {
		global $wpdb;
		$ledger = Wpz_Cr_Install::ledger_table();
		$r      = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COALESCE(-SUM(amount),0) AS net, COUNT(*) AS n FROM %i WHERE order_id = %d AND type IN ('spend','spend_restore') AND status <> 'history'",
				$ledger,
				$order_id
			),
			ARRAY_A
		);
		return array(
			'net'  => (int) ( $r['net'] ?? 0 ),
			'rows' => (int) ( $r['n'] ?? 0 ),
		);
	}

	/**
	 * Cashback an order currently earns: its earn rows minus reversals,
	 * ignoring voided rows. Pending rows count (they are still owed).
	 *
	 * @return array{effective:int,rows:int,pending_id:int,pending_amount:int,pending_at:?string,release_at:?string}
	 */
	public static function order_earn( int $order_id ): array {
		global $wpdb;
		$ledger = Wpz_Cr_Install::ledger_table();
		$rows   = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, amount, type, status, available_at FROM %i WHERE order_id = %d AND type IN ('earn','earn_reversal') AND status <> 'history' ORDER BY id ASC",
				$ledger,
				$order_id
			)
		);
		$out = array(
			'effective'      => 0,
			'rows'           => count( $rows ),
			'pending_id'     => 0,
			'pending_amount' => 0,
			'pending_at'     => null,
			'release_at'     => null,
		);
		foreach ( $rows as $r ) {
			if ( 'earn' === $r->type && $r->available_at ) {
				$out['release_at'] = $r->available_at; // The date the customer was told, voided rows included.
			}
			if ( self::STATUS_VOID === $r->status ) {
				continue;
			}
			$out['effective'] += (int) $r->amount;
			if ( self::STATUS_PENDING === $r->status ) {
				$out['pending_id']     = (int) $r->id;
				$out['pending_amount'] = (int) $r->amount;
				$out['pending_at']     = $r->available_at;
			}
		}
		return $out;
	}

	/**
	 * The customer whose balance an order's movements of these types went to
	 * (0 when there are none). An admin can move an order to another customer
	 * afterwards; refunds and cancels must still settle with the first one.
	 *
	 * @param string[] $types Ledger types.
	 */
	public static function order_user( int $order_id, array $types ): int {
		global $wpdb;
		$ledger = Wpz_Cr_Install::ledger_table();
		if ( ! $types ) {
			return 0;
		}
		// One %s placeholder per type; every value goes through prepare().
		$placeholders = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
		return (int) $wpdb->get_var(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the values are passed as one array.
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $placeholders is only placeholders, one per value.
				"SELECT user_id FROM %i WHERE order_id = %d AND type IN ( $placeholders ) AND status <> 'history' ORDER BY id ASC LIMIT 1",
				array_merge( array( $ledger, $order_id ), array_values( $types ) )
			)
		);
	}

	/**
	 * Cancel a pending row (pending -> void) and take it off the pending balance.
	 *
	 * @return bool True if this call voided it.
	 */
	public static function void_pending( int $entry_id ): bool {
		global $wpdb;
		$ledger = Wpz_Cr_Install::ledger_table();
		$bal    = Wpz_Cr_Install::balances_table();

		$wpdb->query( 'START TRANSACTION' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE id = %d FOR UPDATE", $ledger, $entry_id ) );
		if ( ! $row || self::STATUS_PENDING !== $row->status ) {
			$wpdb->query( 'ROLLBACK' );
			return false;
		}
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET pending = GREATEST(0, pending - %d), last_activity_at = %s WHERE user_id = %d",
				$bal,
				(int) $row->amount,
				current_time( 'mysql', true ),
				(int) $row->user_id
			)
		);
		$wpdb->update( $ledger, array( 'status' => self::STATUS_VOID ), array( 'id' => $entry_id ), array( '%s' ), array( '%d' ) );
		$wpdb->query( 'COMMIT' );

		// Its scheduled release would be a no-op now; remove it so the queue stays honest.
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( Wpz_Cr_Earn::HOOK_RELEASE, array( 'entry_id' => $entry_id ), Wpz_Cr_Earn::AS_GROUP );
		}

		do_action( 'wpz_cr_entry_voided', $entry_id, (int) $row->user_id, (int) $row->amount );
		return true;
	}

	/**
	 * Write a display-only history row (imported from another program). It
	 * never touches a balance; the carried-over balance is its own row.
	 *
	 * @return int Row id (existing id when the key was already imported), 0 on failure.
	 */
	public static function insert_history( array $args ): int {
		global $wpdb;
		$key = substr( (string) ( $args['idempotency_key'] ?? '' ), 0, 100 );
		if ( '' === $key ) {
			return 0;
		}
		$existing = self::find_id_by_key( $key );
		if ( $existing ) {
			return $existing;
		}
		$ok = $wpdb->insert(
			Wpz_Cr_Install::ledger_table(),
			array(
				'user_id'          => absint( $args['user_id'] ?? 0 ),
				'amount'           => (int) ( $args['amount'] ?? 0 ),
				'balance_after'    => isset( $args['balance_after'] ) ? (int) $args['balance_after'] : null,
				'type'             => sanitize_key( $args['type'] ?? 'adjust' ),
				'status'           => self::STATUS_HISTORY,
				'order_id'         => ! empty( $args['order_id'] ) ? absint( $args['order_id'] ) : null,
				'rule_id'          => isset( $args['rule_id'] ) ? substr( sanitize_key( $args['rule_id'] ), 0, 64 ) : null,
				'note'             => isset( $args['note'] ) ? sanitize_textarea_field( (string) $args['note'] ) : null,
				'customer_visible' => 1,
				'idempotency_key'  => $key,
				'created_at'       => (string) ( $args['created_at'] ?? current_time( 'mysql', true ) ),
			),
			array( '%d', '%d', '%d', '%s', '%s', '%d', '%s', '%s', '%d', '%s', '%s' )
		);
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	public static function find_id_by_key( string $key ): int {
		global $wpdb;
		$ledger = Wpz_Cr_Install::ledger_table();
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE idempotency_key = %s", $ledger, $key ) );
	}

	public static function get_entry( int $id ) {
		global $wpdb;
		$ledger = Wpz_Cr_Install::ledger_table();
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE id = %d", $ledger, $id ) );
	}

	/** @return array{available:int,pending:int,lifetime_earned:int,lifetime_spent:int} */
	public static function get_balance( int $user_id ): array {
		global $wpdb;
		$bal = Wpz_Cr_Install::balances_table();
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT available, pending, lifetime_earned, lifetime_spent FROM %i WHERE user_id = %d", $bal, $user_id ), ARRAY_A );
		$row = is_array( $row ) ? $row : array();
		return array(
			'available'       => (int) ( $row['available'] ?? 0 ),
			'pending'         => (int) ( $row['pending'] ?? 0 ),
			'lifetime_earned' => (int) ( $row['lifetime_earned'] ?? 0 ),
			'lifetime_spent'  => (int) ( $row['lifetime_spent'] ?? 0 ),
		);
	}

	/** Newest first. */
	public static function get_entries( int $user_id, int $limit = 50, int $offset = 0, bool $customer_view = false ): array {
		global $wpdb;
		$ledger  = Wpz_Cr_Install::ledger_table();
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE user_id = %d AND ( %d = 0 OR status <> 'void' ) ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d",
				$ledger,
				$user_id,
				$customer_view ? 1 : 0,
				$limit,
				$offset
			)
		);
	}

	public static function count_entries( int $user_id, bool $customer_view = false ): int {
		global $wpdb;
		$ledger  = Wpz_Cr_Install::ledger_table();
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE user_id = %d AND ( %d = 0 OR status <> 'void' )", $ledger, $user_id, $customer_view ? 1 : 0 ) );
	}

	/** Store-wide totals for the liability summary. */
	public static function totals(): array {
		global $wpdb;
		$bal = Wpz_Cr_Install::balances_table();
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT COALESCE(SUM(available),0) AS available, COALESCE(SUM(pending),0) AS pending, SUM(available > 0) AS customers FROM %i', $bal ), ARRAY_A );
		return array(
			'available' => (int) ( $row['available'] ?? 0 ),
			'pending'   => (int) ( $row['pending'] ?? 0 ),
			'customers' => (int) ( $row['customers'] ?? 0 ),
		);
	}

	/**
	 * Recompute one customer's cached balance from the ledger.
	 *
	 * @return array The rebuilt balance.
	 */
	public static function rebuild_balance( int $user_id ): array {
		global $wpdb;
		$ledger = Wpz_Cr_Install::ledger_table();
		$bal    = Wpz_Cr_Install::balances_table();
		// One %s placeholder per earning type; the types go through prepare().
		$placeholders = implode( ', ', array_fill( 0, count( self::EARNING_TYPES ), '%s' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders is only placeholders, one per value, passed as one array.
		$r = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT
					COALESCE(SUM(CASE WHEN status = 'available' THEN amount ELSE 0 END),0) AS available,
					COALESCE(SUM(CASE WHEN status = 'pending' THEN amount ELSE 0 END),0) AS pending,
					COALESCE(SUM(CASE WHEN status = 'available' AND ((amount > 0 AND type IN ( $placeholders )) OR type = 'earn_reversal') THEN amount ELSE 0 END),0) AS earned,
					COALESCE(SUM(CASE WHEN status = 'available' AND type IN ('spend','spend_restore') THEN -amount ELSE 0 END),0) AS spent,
					MAX(created_at) AS last_at
				FROM %i WHERE user_id = %d",
				array_merge( self::EARNING_TYPES, array( $ledger, $user_id ) )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$wpdb->replace(
			$bal,
			array(
				'user_id'          => $user_id,
				'available'        => (int) $r['available'],
				'pending'          => (int) $r['pending'],
				'lifetime_earned'  => (int) $r['earned'],
				'lifetime_spent'   => (int) $r['spent'],
				'last_activity_at' => $r['last_at'],
			),
			array( '%d', '%d', '%d', '%d', '%d', '%s' )
		);
		return self::get_balance( $user_id );
	}

	private static function ensure_balance_row( int $user_id ): void {
		global $wpdb;
		$bal = Wpz_Cr_Install::balances_table();
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO %i (user_id) VALUES (%d)", $bal, $user_id ) );
	}
}
// phpcs:enable
