<?php
/**
 * One place balances can be imported from: another loyalty, store credit or
 * wallet plugin whose data is still in this site's database.
 *
 * A source only READS. It lists each customer's balance in its own unit
 * (money in the store currency, or points) and, when it records them, the
 * orders it already rewarded. Wpz_Cr_Import converts, checks, previews and
 * writes; nothing here touches our ledger.
 *
 * Sources are registered with the `wpz_cr_import_sources` filter:
 *
 *     add_filter( 'wpz_cr_import_sources', function ( $sources ) {
 *         $sources[] = new My_Source();
 *         return $sources;
 *     } );
 */

defined( 'ABSPATH' ) || exit;

abstract class Wpz_Cr_Import_Source {

	const MONEY  = 'money';
	const POINTS = 'points';

	/** Lower-case key, used in ledger keys and order notes. Never "csv". */
	abstract public function slug(): string;

	/** The other plugin's name, to describe compatibility only. */
	abstract public function label(): string;

	/** self::MONEY (store currency) or self::POINTS (needs a rate). */
	public function unit(): string {
		return self::MONEY;
	}

	/** Is this plugin's data on the site? True even after it was deactivated or deleted. */
	abstract public function detect(): bool;

	/** Is the plugin still running? It would keep awarding and spending during the import. */
	public function is_active(): bool {
		return false;
	}

	/** Point types to choose from (key => name), when the plugin has several. */
	public function point_types(): array {
		return array();
	}

	/**
	 * The plugin's own points-to-money rate, when it stores one.
	 *
	 * @return array{points: string, money: string}|null "100" points = "1.00" in the store currency.
	 */
	public function default_rate( array $options ): ?array {
		return null;
	}

	/** Things the store should know before importing (plain text, one per line). */
	public function notes( array $options ): array {
		return array();
	}

	/**
	 * Customers' balances, in cursor order: rows whose cursor is above $after.
	 * A batch shorter than $limit means the end, so never drop rows after
	 * reading them: return them with a skip reason instead.
	 *
	 * Each row: cursor (int, rising), user_id (int, 0 when unknown), email,
	 * amount (decimal string in the source's unit; what can be spent now),
	 * and optionally pending (decimal string), available_at (GMT
	 * "Y-m-d H:i:s" for the pending part), skip (a reason to list the
	 * customer as skipped instead) and already (true when this customer was
	 * carried over some other way before, so it is counted as imported).
	 */
	abstract public function balances( array $options, int $after, int $limit ): array;

	/**
	 * Orders the plugin already rewarded, in cursor order, so they never earn
	 * twice. Each row: cursor (int, rising), order_id, amount (decimal string
	 * in the source's unit, or null when the plugin does not record it) and
	 * optionally frozen (true when the plugin already settled refunds on the
	 * order, so later refunds here leave its cashback alone).
	 * Return a row with order_id 0 for anything read but not rewarded, so the
	 * cursor moves past it: a batch shorter than $limit means the end.
	 */
	public function rewarded_orders( array $options, int $after, int $limit ): array {
		return array();
	}

	/**
	 * The plugin's past movements, copied as lines customers see but that
	 * never count toward a balance (most sources keep none: one "carried
	 * over" line is enough). Each row: cursor (int, rising), user_id (0 to
	 * leave the line out), amount (signed decimal string in the source's
	 * unit), balance_after (or null), type (a ledger movement type, for the
	 * wording), order_id, note and created_at (GMT "Y-m-d H:i:s").
	 */
	public function history( array $options, int $after, int $limit ): array {
		return array();
	}
}
