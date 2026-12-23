<?php
/**
 * Data access for every affiliate table (prepared queries only; table names come from $wpdb->prefix).
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Affiliates;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- custom tables, names built from $wpdb->prefix.

final class Repository {

	/** Adjustment types that move the affiliate balance directly (the others are already netted into referrals.amount). */
	/** Rows read at a time by jobs that go through everything. */
	const PAGE = 200;

	const BALANCE_TYPES = array( 'clawback', 'manual', 'bonus' );

	public function t( string $name ): string {
		global $wpdb;
		return Schema::table( $wpdb->prefix, $name );
	}

	public static function now(): string {
		return gmdate( 'Y-m-d H:i:s' );
	}

	private function db(): \wpdb {
		global $wpdb;
		return $wpdb;
	}

	// ---- Affiliates ------------------------------------------------------------------------------------------

	public function affiliate( int $id ): ?array {
		$row = $this->db()->get_row( $this->db()->prepare( "SELECT * FROM {$this->t('affiliates')} WHERE id = %d", $id ), ARRAY_A );
		return $row ? $row : null;
	}

	public function affiliate_by_user( int $user_id ): ?array {
		if ( $user_id <= 0 ) {
			return null;
		}
		$row = $this->db()->get_row( $this->db()->prepare( "SELECT * FROM {$this->t('affiliates')} WHERE user_id = %d", $user_id ), ARRAY_A );
		return $row ? $row : null;
	}

	/** An affiliate whose account was deleted, by the address their payouts go to. */
	public function orphan_by_email( string $email ): ?array {
		if ( '' === $email ) {
			return null;
		}
		$row = $this->db()->get_row( $this->db()->prepare( "SELECT a.* FROM {$this->t('affiliates')} a LEFT JOIN {$this->db()->users} u ON u.ID = a.user_id WHERE a.payout_email = %s AND u.ID IS NULL ORDER BY a.id DESC LIMIT 1", $email ), ARRAY_A );
		return $row ? $row : null;
	}

	public function affiliate_by_slug( string $slug ): ?array {
		$row = $this->db()->get_row( $this->db()->prepare( "SELECT * FROM {$this->t('affiliates')} WHERE slug = %s", $slug ), ARRAY_A );
		return $row ? $row : null;
	}

	public function insert_affiliate( array $data ): int {
		$data = array_merge(
			array(
				'status'     => 'pending',
				'created_at' => self::now(),
				'updated_at' => self::now(),
			),
			$data
		);
		$ok = $this->db()->insert( $this->t( 'affiliates' ), $data );
		return $ok ? (int) $this->db()->insert_id : 0;
	}

	public function update_affiliate( int $id, array $data ): bool {
		$data['updated_at'] = self::now();
		return false !== $this->db()->update( $this->t( 'affiliates' ), $data, array( 'id' => $id ) );
	}

	public function delete_affiliate( int $id ): void {
		$this->db()->delete( $this->t( 'affiliates' ), array( 'id' => $id ) );
	}

	public function list_affiliates( string $status = '', string $search = '', int $limit = 50, int $offset = 0 ): array {
		global $wpdb;
		// Empty filters are neutralised in SQL ( '' = '' ), so the statement is fully static.
		$like = '' !== $search ? '%' . $wpdb->esc_like( $search ) . '%' : '';
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT a.*, u.user_email, u.display_name FROM %i a LEFT JOIN %i u ON u.ID = a.user_id
				WHERE ( %s = '' OR a.status = %s )
				AND ( %s = '' OR a.slug LIKE %s OR u.user_email LIKE %s OR u.display_name LIKE %s OR a.payout_email LIKE %s )
				ORDER BY a.id DESC LIMIT %d OFFSET %d",
				$this->t( 'affiliates' ),
				$wpdb->users,
				$status,
				$status,
				$like,
				$like,
				$like,
				$like,
				$like,
				$limit,
				$offset
			),
			ARRAY_A
		);
	}

	public function count_affiliates( string $status = '' ): int {
		if ( '' === $status ) {
			return (int) $this->db()->get_var( "SELECT COUNT(*) FROM {$this->t('affiliates')}" );
		}
		return (int) $this->db()->get_var( $this->db()->prepare( "SELECT COUNT(*) FROM {$this->t('affiliates')} WHERE status = %s", $status ) );
	}

	/** When the longest waiting application arrived (UTC), '' when none waits. */
	public function oldest_pending(): string {
		return (string) $this->db()->get_var( "SELECT MIN(created_at) FROM {$this->t('affiliates')} WHERE status = 'pending'" );
	}

	/** The longest standing active affiliate, preferably not the user's own account. */
	public function first_active( int $not_user = 0 ): ?array {
		$row = $this->db()->get_row( $this->db()->prepare( "SELECT * FROM {$this->t('affiliates')} WHERE status = 'active' ORDER BY ( user_id = %d ) ASC, id ASC LIMIT 1", $not_user ), ARRAY_A );
		return $row ? $row : null;
	}

	/** Unique URL-safe slug derived from $base. */
	public function unique_slug( string $base, int $exclude_id = 0 ): string {
		$base = strtolower( preg_replace( '/[^A-Za-z0-9_-]+/', '-', remove_accents( $base ) ) );
		$base = trim( substr( $base, 0, 48 ), '-' );
		if ( '' === $base || ctype_digit( $base ) ) {
			$base = 'aff-' . $base;
		}
		$slug = $base;
		$n    = 2;
		while ( true ) {
			$row = $this->affiliate_by_slug( $slug );
			if ( ! $row || (int) $row['id'] === $exclude_id ) {
				return $slug;
			}
			$slug = $base . '-' . $n++;
		}
	}

	// ---- Groups & rules --------------------------------------------------------------------------------------

	public function groups(): array {
		return (array) $this->db()->get_results( "SELECT * FROM {$this->t('groups')} ORDER BY name ASC", ARRAY_A );
	}

	public function group( int $id ): ?array {
		if ( $id <= 0 ) {
			return null;
		}
		$row = $this->db()->get_row( $this->db()->prepare( "SELECT * FROM {$this->t('groups')} WHERE id = %d", $id ), ARRAY_A );
		return $row ? $row : null;
	}

	public function save_group( array $data, int $id = 0 ): int {
		if ( $id > 0 ) {
			$this->db()->update( $this->t( 'groups' ), $data, array( 'id' => $id ) );
			return $id;
		}
		$this->db()->insert( $this->t( 'groups' ), $data );
		return (int) $this->db()->insert_id;
	}

	public function delete_group( int $id ): void {
		$this->db()->delete( $this->t( 'groups' ), array( 'id' => $id ) );
		$this->db()->update( $this->t( 'affiliates' ), array( 'group_id' => 0 ), array( 'group_id' => $id ) );
		$this->db()->delete( $this->t( 'rules' ), array( 'scope' => 'group', 'group_id' => $id ) );
	}

	public function all_rules(): array {
		return (array) $this->db()->get_results( "SELECT * FROM {$this->t('rules')} ORDER BY scope ASC, priority DESC, id ASC", ARRAY_A );
	}

	/** Active table rules relevant for one affiliate (store-wide + theirs + their group's). */
	public function rules_for( int $affiliate_id, int $group_id ): array {
		$rows = $this->db()->get_results(
			$this->db()->prepare(
				"SELECT * FROM {$this->t('rules')} WHERE active = 1 AND ( scope IN ('global','product','category') OR ( affiliate_id = %d AND affiliate_id > 0 AND scope IN ('affiliate','affiliate_product','affiliate_category') ) OR ( scope = 'group' AND group_id = %d AND group_id > 0 ) )",
				$affiliate_id,
				$group_id
			),
			ARRAY_A
		);
		return (array) $rows;
	}

	public function save_rule( array $data, int $id = 0 ): int {
		if ( $id > 0 ) {
			$this->db()->update( $this->t( 'rules' ), $data, array( 'id' => $id ) );
			return $id;
		}
		$data['created_at'] = self::now();
		$this->db()->insert( $this->t( 'rules' ), $data );
		return (int) $this->db()->insert_id;
	}

	public function delete_rule( int $id ): void {
		$this->db()->delete( $this->t( 'rules' ), array( 'id' => $id ) );
	}

	// ---- Visits ----------------------------------------------------------------------------------------------

	public function insert_visit( array $data ): int {
		$data['created_at'] = self::now();
		$ok                 = $this->db()->insert( $this->t( 'visits' ), $data );
		return $ok ? (int) $this->db()->insert_id : 0;
	}

	public function visit( int $id ): ?array {
		$row = $this->db()->get_row( $this->db()->prepare( "SELECT * FROM {$this->t('visits')} WHERE id = %d", $id ), ARRAY_A );
		return $row ? $row : null;
	}

	public function mark_visit_converted( int $visit_id, int $order_id ): void {
		if ( $visit_id > 0 ) {
			$this->db()->query( $this->db()->prepare( "UPDATE {$this->t('visits')} SET converted_order_id = %d WHERE id = %d AND converted_order_id = 0", $order_id, $visit_id ) );
		}
	}

	public function prune_visits( string $before, int $limit = 5000 ): int {
		return (int) $this->db()->query( $this->db()->prepare( "DELETE FROM {$this->t('visits')} WHERE created_at < %s LIMIT %d", $before, $limit ) );
	}

	/** Time (UTC) of the last visit of one computer through an affiliate's link, '' when none. */
	public function last_visit( int $affiliate_id, string $ip_hash ): string {
		return (string) $this->db()->get_var( $this->db()->prepare( "SELECT MAX(created_at) FROM {$this->t('visits')} WHERE affiliate_id = %d AND ip_hash = %s", $affiliate_id, $ip_hash ) );
	}

	public function visits_since( int $affiliate_id, string $since ): int {
		return (int) $this->db()->get_var( $this->db()->prepare( "SELECT COUNT(*) FROM {$this->t('visits')} WHERE affiliate_id = %d AND created_at >= %s", $affiliate_id, $since ) );
	}

	// ---- Referrals -------------------------------------------------------------------------------------------

	public function referral( int $id ): ?array {
		$row = $this->db()->get_row( $this->db()->prepare( "SELECT * FROM {$this->t('referrals')} WHERE id = %d", $id ), ARRAY_A );
		return $row ? $row : null;
	}

	/** The commission of an order that counts, or else the most recent one that was cancelled or rejected. */
	public function referral_of_order( int $order_id ): ?array {
		return $this->referral_by_order( $order_id, true ) ?? $this->referral_by_order( $order_id );
	}

	/** Most recent referral for an order (any status). */
	public function referral_by_order( int $order_id, bool $open_only = false ): ?array {
		$extra = $open_only ? " AND status NOT IN ('void','rejected')" : '';
		$row   = $this->db()->get_row( $this->db()->prepare( "SELECT * FROM {$this->t('referrals')} WHERE order_id = %d$extra ORDER BY id DESC LIMIT 1", $order_id ), ARRAY_A );
		return $row ? $row : null;
	}

	public function referral_for( int $order_id, int $affiliate_id ): ?array {
		$row = $this->db()->get_row( $this->db()->prepare( "SELECT * FROM {$this->t('referrals')} WHERE order_id = %d AND affiliate_id = %d", $order_id, $affiliate_id ), ARRAY_A );
		return $row ? $row : null;
	}

	public function insert_referral( array $data ): int {
		$data['created_at'] = self::now();
		$data['updated_at'] = self::now();
		$ok                 = $this->db()->insert( $this->t( 'referrals' ), $data );
		return $ok ? (int) $this->db()->insert_id : 0;
	}

	public function update_referral( int $id, array $data ): bool {
		$data['updated_at'] = self::now();
		return false !== $this->db()->update( $this->t( 'referrals' ), $data, array( 'id' => $id ) );
	}

	/** Compare-and-set status change; returns false when the row was not in $from anymore. */
	public function cas_status( int $id, string $from, string $to, array $extra = array() ): bool {
		$sets = array( 'status = %s', 'updated_at = %s' );
		$args = array( $to, self::now() );
		foreach ( $extra as $col => $val ) {
			$col = preg_replace( '/[^a-z_]/', '', (string) $col );
			if ( null === $val ) {
				$sets[] = "$col = NULL";
			} else {
				$sets[] = "$col = %s";
				$args[] = (string) $val;
			}
		}
		$args[] = $id;
		$args[] = $from;
		return 1 === (int) $this->db()->query( $this->db()->prepare( "UPDATE {$this->t('referrals')} SET " . implode( ', ', $sets ) . ' WHERE id = %d AND status = %s', $args ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
	}

	public function lines( int $referral_id ): array {
		return (array) $this->db()->get_results( $this->db()->prepare( "SELECT * FROM {$this->t('referral_lines')} WHERE referral_id = %d ORDER BY id ASC", $referral_id ), ARRAY_A );
	}

	public function replace_lines( int $referral_id, array $lines ): void {
		$this->db()->delete( $this->t( 'referral_lines' ), array( 'referral_id' => $referral_id ) );
		foreach ( $lines as $l ) {
			$this->db()->insert(
				$this->t( 'referral_lines' ),
				array(
					'referral_id'       => $referral_id,
					'order_item_id'     => (int) $l['item_id'],
					'product_id'        => (int) $l['product_id'],
					'qty'               => (float) $l['qty'],
					'base_amount'       => (float) $l['base'],
					'scope'             => substr( (string) $l['scope'], 0, 20 ),
					'rule_id'           => substr( (string) $l['rule_id'], 0, 32 ),
					'rate_type'         => (string) $l['rate_type'],
					'rate'              => (float) $l['rate'],
					'commission_amount' => (float) $l['commission'],
					'reversed_amount'   => 0,
				)
			);
		}
	}

	public function set_line_reversal( int $line_id, float $amount ): void {
		$this->db()->update( $this->t( 'referral_lines' ), array( 'reversed_amount' => $amount ), array( 'id' => $line_id ) );
	}

	/** Void commissions of an order, newest first. */
	public function void_referrals( int $order_id ): array {
		return (array) $this->db()->get_results( $this->db()->prepare( "SELECT * FROM {$this->t('referrals')} WHERE order_id = %d AND status = 'void' ORDER BY id DESC", $order_id ), ARRAY_A );
	}

	public function add_line_reversal( int $line_id, float $amount ): void {
		$this->db()->query( $this->db()->prepare( "UPDATE {$this->t('referral_lines')} SET reversed_amount = reversed_amount + %f WHERE id = %d", $amount, $line_id ) );
	}

	/**
	 * @param array $f status, affiliate_id, flagged (bool), from, to, order_id
	 */
	public function list_referrals( array $f, int $limit = 50, int $offset = 0 ): array {
		list( $where, $args ) = $this->referral_where( $f );
		$args[]               = $limit;
		$args[]               = $offset;
		return (array) $this->db()->get_results( $this->db()->prepare( "SELECT r.* FROM {$this->t('referrals')} r WHERE $where ORDER BY r.id DESC LIMIT %d OFFSET %d", $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
	}

	public function count_referrals( array $f ): int {
		list( $where, $args ) = $this->referral_where( $f );
		$sql                  = "SELECT COUNT(*) FROM {$this->t('referrals')} r WHERE $where";
		return (int) $this->db()->get_var( $args ? $this->db()->prepare( $sql, $args ) : $sql ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
	}

	private function referral_where( array $f ): array {
		$where = '1=1';
		$args  = array();
		if ( ! empty( $f['status'] ) ) {
			$where .= ' AND r.status = %s';
			$args[] = (string) $f['status'];
		}
		if ( ! empty( $f['affiliate_id'] ) ) {
			$where .= ' AND r.affiliate_id = %d';
			$args[] = (int) $f['affiliate_id'];
		}
		if ( ! empty( $f['order_id'] ) ) {
			$where .= ' AND r.order_id = %d';
			$args[] = (int) $f['order_id'];
		}
		if ( ! empty( $f['flagged'] ) ) {
			$where .= " AND ( r.status = 'flagged' OR r.flags <> '' )";
		}
		if ( ! empty( $f['from'] ) ) {
			$where .= ' AND r.created_at >= %s';
			$args[] = (string) $f['from'] . ' 00:00:00';
		}
		if ( ! empty( $f['to'] ) ) {
			$where .= ' AND r.created_at <= %s';
			$args[] = (string) $f['to'] . ' 23:59:59';
		}
		return array( $where, $args );
	}

	/** Pending referrals whose hold is over. */
	public function due_for_approval( string $now, int $after = 0, int $limit = self::PAGE ): array {
		return (array) $this->db()->get_results( $this->db()->prepare( "SELECT * FROM {$this->t('referrals')} WHERE status = 'pending' AND hold_until IS NOT NULL AND hold_until <= %s AND id > %d ORDER BY id ASC LIMIT %d", $now, $after, $limit ), ARRAY_A );
	}

	/** @return int[] Orders of approved commissions that are on no payout list yet, by order id. */
	public function unpaid_orders( int $after = 0, int $limit = self::PAGE ): array {
		return array_map( 'intval', (array) $this->db()->get_col( $this->db()->prepare( "SELECT DISTINCT order_id FROM {$this->t('referrals')} WHERE status = 'approved' AND payout_id = 0 AND order_id > %d ORDER BY order_id ASC LIMIT %d", $after, $limit ) ) );
	}

	/** @return array<int,string> Affiliates who are not active: id => status. */
	public function not_active(): array {
		$out = array();
		foreach ( (array) $this->db()->get_results( "SELECT id, status FROM {$this->t('affiliates')} WHERE status <> 'active'", ARRAY_A ) as $r ) {
			$out[ (int) $r['id'] ] = (string) $r['status'];
		}
		return $out;
	}

	/** Totals for one affiliate. @return array[] Rows with status, currency, n and amount. */
	public function totals_by_status( int $affiliate_id ): array {
		return (array) $this->db()->get_results( $this->db()->prepare( "SELECT status, currency, COUNT(*) n, SUM(amount) amount FROM {$this->t('referrals')} WHERE affiliate_id = %d GROUP BY status, currency", $affiliate_id ), ARRAY_A );
	}

	// ---- Adjustments ----------------------------------------------------------------------------------------

	/** Insert an adjustment; returns 0 when it already exists (unique refund id + referral). */
	public function insert_adjustment( array $data ): int {
		$data = array_merge( array( 'created_at' => self::now(), 'created_by' => function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0 ), $data );
		$cols = array_keys( $data );
		$ph   = array();
		$vals = array();
		foreach ( $data as $v ) {
			if ( null === $v ) {
				$ph[] = 'NULL';
				continue;
			}
			$ph[]   = is_float( $v ) ? '%f' : ( is_int( $v ) ? '%d' : '%s' );
			$vals[] = $v;
		}
		$sql = "INSERT IGNORE INTO {$this->t('adjustments')} (" . implode( ',', array_map( 'sanitize_key', $cols ) ) . ') VALUES (' . implode( ',', $ph ) . ')';
		$n   = $this->db()->query( $vals ? $this->db()->prepare( $sql, $vals ) : $sql ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		return 1 === (int) $n ? (int) $this->db()->insert_id : 0;
	}

	public function adjustments_for( int $referral_id ): array {
		return (array) $this->db()->get_results( $this->db()->prepare( "SELECT * FROM {$this->t('adjustments')} WHERE referral_id = %d ORDER BY id ASC", $referral_id ), ARRAY_A );
	}

	public function update_adjustment( int $id, array $data ): void {
		$this->db()->update( $this->t( 'adjustments' ), $data, array( 'id' => $id ) );
	}

	public function has_refund_adjustment( int $refund_id, int $referral_id ): bool {
		return (bool) $this->db()->get_var( $this->db()->prepare( "SELECT id FROM {$this->t('adjustments')} WHERE wc_refund_id = %d AND referral_id = %d", $refund_id, $referral_id ) );
	}

	public function adjustments_for_affiliate( int $affiliate_id, int $limit = 50, int $offset = 0 ): array {
		return (array) $this->db()->get_results( $this->db()->prepare( "SELECT * FROM {$this->t('adjustments')} WHERE affiliate_id = %d ORDER BY id DESC LIMIT %d OFFSET %d", $affiliate_id, $limit, $offset ), ARRAY_A );
	}

	// ---- Balances & payouts ---------------------------------------------------------------------------------

	/** Ledger rows not yet in a payout: approved referrals (+) and balance adjustments (clawbacks −). */
	public function balance_rows( int $affiliate_id = 0, bool $for_update = false ): array {
		$aff  = $affiliate_id > 0 ? $this->db()->prepare( ' AND affiliate_id = %d', $affiliate_id ) : '';
		$lock = $for_update ? ' FOR UPDATE' : '';
		$types = "'" . implode( "','", self::BALANCE_TYPES ) . "'";
		$a    = (array) $this->db()->get_results( "SELECT 'r' kind, id, affiliate_id, amount, currency FROM {$this->t('referrals')} WHERE status = 'approved' AND payout_id = 0$aff$lock", ARRAY_A );
		$b    = (array) $this->db()->get_results( "SELECT 'a' kind, id, affiliate_id, amount, currency FROM {$this->t('adjustments')} WHERE type IN ($types) AND payout_id = 0$aff$lock", ARRAY_A );
		return array_merge( $a, $b );
	}

	/**
	 * Create a batch for every affiliate with a net balance ≥ threshold, locking the included rows atomically. A batch
	 * has one currency: what was earned in another one goes on a list of its own.
	 *
	 * @param int[]  $skip Affiliates to leave out.
	 * @param string $home The shop's currency: rows without a currency are in it.
	 * @return array{batch_id:int, payouts:int, total:float}
	 */
	public function create_batch( string $method, float $threshold, string $currency, callable $email_for, int $decimals = 2, array $skip = array(), string $home = '' ): array {
		$db = $this->db();
		$db->query( 'START TRANSACTION' );
		try {
			$rows     = $this->balance_rows( 0, true );
			$rows     = PayoutMath::by_currency( $rows, '' !== $home ? $home : $currency )[ $currency ] ?? array();
			$balances = array_diff_key( PayoutMath::balances( $rows, $decimals ), array_flip( $skip ) );
			$eligible = PayoutMath::eligible( $balances, $threshold );
			if ( ! $eligible ) {
				$db->query( 'ROLLBACK' );
				return array( 'batch_id' => 0, 'payouts' => 0, 'total' => 0.0 );
			}
			$db->insert(
				$this->t( 'payout_batches' ),
				array(
					'method'     => $method,
					'status'     => 'draft',
					'total'      => array_sum( $eligible ),
					'currency'   => $currency,
					'payouts'    => count( $eligible ),
					'created_by' => get_current_user_id(),
					'created_at' => self::now(),
				)
			);
			$batch_id = (int) $db->insert_id;
			if ( $batch_id <= 0 ) {
				throw new \RuntimeException( 'batch insert failed' );
			}
			foreach ( $eligible as $aff_id => $amount ) {
				$db->insert(
					$this->t( 'payouts' ),
					array(
						'batch_id'     => $batch_id,
						'affiliate_id' => $aff_id,
						'amount'       => $amount,
						'currency'     => $currency,
						'method'       => $method,
						'email'        => (string) $email_for( (int) $aff_id ),
						'status'       => 'queued',
						'created_at'   => self::now(),
					)
				);
				$payout_id = (int) $db->insert_id;
				if ( $payout_id <= 0 ) {
					throw new \RuntimeException( 'payout insert failed' );
				}
				$ref_ids = array();
				$adj_ids = array();
				foreach ( $rows as $r ) {
					if ( (int) $r['affiliate_id'] !== (int) $aff_id ) {
						continue;
					}
					if ( 'r' === $r['kind'] ) {
						$ref_ids[] = (int) $r['id'];
					} else {
						$adj_ids[] = (int) $r['id'];
					}
				}
				if ( $ref_ids ) {
					$db->query( $db->prepare( "UPDATE {$this->t('referrals')} SET payout_id = %d, updated_at = %s WHERE payout_id = 0 AND status = 'approved' AND id IN (" . implode( ',', array_map( 'intval', $ref_ids ) ) . ')', $payout_id, self::now() ) );
				}
				if ( $adj_ids ) {
					$db->query( $db->prepare( "UPDATE {$this->t('adjustments')} SET payout_id = %d WHERE payout_id = 0 AND id IN (" . implode( ',', array_map( 'intval', $adj_ids ) ) . ')', $payout_id ) );
				}
			}
			$db->query( 'COMMIT' );
			return array( 'batch_id' => $batch_id, 'payouts' => count( $eligible ), 'total' => (float) array_sum( $eligible ) );
		} catch ( \Throwable $e ) {
			$db->query( 'ROLLBACK' );
			throw $e;
		}
	}

	public function batch( int $id ): ?array {
		$row = $this->db()->get_row( $this->db()->prepare( "SELECT * FROM {$this->t('payout_batches')} WHERE id = %d", $id ), ARRAY_A );
		return $row ? $row : null;
	}

	public function batches( int $limit = 50, int $offset = 0 ): array {
		return (array) $this->db()->get_results( $this->db()->prepare( "SELECT * FROM {$this->t('payout_batches')} ORDER BY id DESC LIMIT %d OFFSET %d", $limit, $offset ), ARRAY_A );
	}

	public function update_batch( int $id, array $data ): void {
		$this->db()->update( $this->t( 'payout_batches' ), $data, array( 'id' => $id ) );
	}

	public function payouts_for_batch( int $batch_id ): array {
		return (array) $this->db()->get_results( $this->db()->prepare( "SELECT * FROM {$this->t('payouts')} WHERE batch_id = %d ORDER BY id ASC", $batch_id ), ARRAY_A );
	}

	public function payouts_for_affiliate( int $affiliate_id, int $limit = 50, int $offset = 0 ): array {
		return (array) $this->db()->get_results( $this->db()->prepare( "SELECT * FROM {$this->t('payouts')} WHERE affiliate_id = %d ORDER BY id DESC LIMIT %d OFFSET %d", $affiliate_id, $limit, $offset ), ARRAY_A );
	}

	/** Payouts of one affiliate. @return array[] Rows with status, currency and amount. */
	public function payout_totals( int $affiliate_id ): array {
		return (array) $this->db()->get_results( $this->db()->prepare( "SELECT status, currency, SUM(amount) amount FROM {$this->t('payouts')} WHERE affiliate_id = %d GROUP BY status, currency", $affiliate_id ), ARRAY_A );
	}

	public function payout( int $id ): ?array {
		$row = $this->db()->get_row( $this->db()->prepare( "SELECT * FROM {$this->t('payouts')} WHERE id = %d", $id ), ARRAY_A );
		return $row ? $row : null;
	}

	public function update_payout( int $id, array $data ): void {
		$this->db()->update( $this->t( 'payouts' ), $data, array( 'id' => $id ) );
	}

	/** Referrals locked into a payout become paid. */
	public function settle_payout( int $payout_id ): int {
		return (int) $this->db()->query( $this->db()->prepare( "UPDATE {$this->t('referrals')} SET status = 'paid', paid_at = %s, updated_at = %s WHERE payout_id = %d AND status = 'approved'", self::now(), self::now(), $payout_id ) );
	}

	/** Failed / returned payout: unlock its rows so they go into the next batch. */
	public function unlock_payout( int $payout_id ): void {
		$this->db()->query( $this->db()->prepare( "UPDATE {$this->t('referrals')} SET payout_id = 0, updated_at = %s WHERE payout_id = %d AND status = 'approved'", self::now(), $payout_id ) );
		$this->db()->query( $this->db()->prepare( "UPDATE {$this->t('adjustments')} SET payout_id = 0 WHERE payout_id = %d", $payout_id ) );
	}

	public function referrals_for_payout( int $payout_id ): array {
		return (array) $this->db()->get_results( $this->db()->prepare( "SELECT * FROM {$this->t('referrals')} WHERE payout_id = %d", $payout_id ), ARRAY_A );
	}

	// ---- Daily stats ----------------------------------------------------------------------------------------

	/**
	 * Recompute stats_daily for [from, to] (Y-m-d, inclusive). Visit counts are only rebuilt for days whose raw
	 * visits still exist ($visits_from), so pruned history is never zeroed.
	 */
	public function rollup( string $from, string $to, string $visits_from ): void {
		$db    = $this->db();
		$s     = $this->t( 'stats_daily' );
		$start = $from . ' 00:00:00';
		$end   = $to . ' 23:59:59';
		$db->query( $db->prepare( "UPDATE $s SET conversions = 0, revenue = 0, commission = 0 WHERE day BETWEEN %s AND %s", $from, $to ) );
		$db->query(
			$db->prepare(
				"INSERT INTO $s (affiliate_id, day, conversions, revenue, commission)
				SELECT affiliate_id, DATE(created_at), COUNT(*), SUM(order_total), SUM(amount) FROM {$this->t('referrals')}
				WHERE created_at BETWEEN %s AND %s AND status NOT IN ('void','rejected') GROUP BY affiliate_id, DATE(created_at)
				ON DUPLICATE KEY UPDATE conversions = VALUES(conversions), revenue = VALUES(revenue), commission = VALUES(commission)",
				$start,
				$end
			)
		);
		$vfrom = max( $from, $visits_from );
		if ( $vfrom <= $to ) {
			$db->query( $db->prepare( "UPDATE $s SET visits = 0 WHERE day BETWEEN %s AND %s", $vfrom, $to ) );
			$db->query(
				$db->prepare(
					"INSERT INTO $s (affiliate_id, day, visits)
					SELECT affiliate_id, DATE(created_at), COUNT(*) FROM {$this->t('visits')}
					WHERE created_at BETWEEN %s AND %s GROUP BY affiliate_id, DATE(created_at)
					ON DUPLICATE KEY UPDATE visits = VALUES(visits)",
					$vfrom . ' 00:00:00',
					$end
				)
			);
		}
	}

	/** Stats rows grouped by day (affiliate 0 = all). */
	public function stats_by_day( string $from, string $to, int $affiliate_id = 0 ): array {
		$aff = $affiliate_id > 0 ? $this->db()->prepare( ' AND affiliate_id = %d', $affiliate_id ) : '';
		return (array) $this->db()->get_results( $this->db()->prepare( "SELECT day, SUM(visits) visits, SUM(conversions) conversions, SUM(revenue) revenue, SUM(commission) commission FROM {$this->t('stats_daily')} WHERE day BETWEEN %s AND %s$aff GROUP BY day ORDER BY day ASC", $from, $to ), ARRAY_A );
	}

	public function top_affiliates( string $from, string $to, int $limit = 10 ): array {
		return (array) $this->db()->get_results( $this->db()->prepare( "SELECT affiliate_id, SUM(visits) visits, SUM(conversions) conversions, SUM(revenue) revenue, SUM(commission) commission FROM {$this->t('stats_daily')} WHERE day BETWEEN %s AND %s GROUP BY affiliate_id ORDER BY commission DESC, revenue DESC LIMIT %d", $from, $to, $limit ), ARRAY_A );
	}

	/** Clicks for one affiliate: rolled-up days before today + live raw visits from today. */
	public function clicks( int $affiliate_id ): int {
		$today = gmdate( 'Y-m-d' );
		$past  = (int) $this->db()->get_var( $this->db()->prepare( "SELECT SUM(visits) FROM {$this->t('stats_daily')} WHERE affiliate_id = %d AND day < %s", $affiliate_id, $today ) );
		return $past + $this->visits_since( $affiliate_id, $today . ' 00:00:00' );
	}

	// ---- Privacy --------------------------------------------------------------------------------------------

	public function delete_affiliate_data( int $affiliate_id ): void {
		$db = $this->db();
		$db->delete( $this->t( 'visits' ), array( 'affiliate_id' => $affiliate_id ) );
		$db->delete( $this->t( 'rules' ), array( 'affiliate_id' => $affiliate_id ) );
	}
}
