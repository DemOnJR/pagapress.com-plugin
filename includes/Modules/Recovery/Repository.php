<?php
/**
 * Data access for carts, message log and suppressions (custom indexed tables, prepared queries only).
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Recovery;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Repository for the plugin-owned custom tables pagapress_carts, pagapress_cart_messages and pagapress_suppressions only; reads must be live (locks, dedup, dispatch state) and every query is prepared with %i table identifiers.

final class Repository {

	/** @var Services */
	private $s;

	public function __construct( Services $s ) {
		$this->s = $s;
	}

	public static function schema( string $prefix, string $collate ): array {
		$carts = "CREATE TABLE {$prefix}pagapress_carts (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  session_key varchar(64) NOT NULL DEFAULT '',
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  email varchar(191) NOT NULL DEFAULT '',
  phone varchar(32) NOT NULL DEFAULT '',
  first_name varchar(100) NOT NULL DEFAULT '',
  last_name varchar(100) NOT NULL DEFAULT '',
  cart_contents longtext NULL,
  cart_hash varchar(64) NOT NULL DEFAULT '',
  coupons text NULL,
  totals text NULL,
  total decimal(19,4) NOT NULL DEFAULT 0,
  currency varchar(8) NOT NULL DEFAULT '',
  locale varchar(20) NOT NULL DEFAULT '',
  country varchar(2) NOT NULL DEFAULT '',
  status varchar(20) NOT NULL DEFAULT 'active',
  consent_source varchar(20) NOT NULL DEFAULT '',
  consent_gmt datetime NULL DEFAULT NULL,
  consent_hash varchar(32) NOT NULL DEFAULT '',
  sms_consent_gmt datetime NULL DEFAULT NULL,
  token_hash varchar(64) NOT NULL DEFAULT '',
  token_expires_gmt datetime NULL DEFAULT NULL,
  ip_hash varchar(64) NOT NULL DEFAULT '',
  user_agent varchar(255) NOT NULL DEFAULT '',
  utm text NULL,
  meta longtext NULL,
  last_activity_gmt datetime NULL DEFAULT NULL,
  abandoned_at_gmt datetime NULL DEFAULT NULL,
  next_step tinyint(3) unsigned NOT NULL DEFAULT 1,
  next_send_gmt datetime NULL DEFAULT NULL,
  locked_until_gmt datetime NULL DEFAULT NULL,
  paused tinyint(1) NOT NULL DEFAULT 0,
  holdout tinyint(1) NOT NULL DEFAULT 0,
  order_id bigint(20) unsigned NOT NULL DEFAULT 0,
  order_total decimal(19,4) NOT NULL DEFAULT 0,
  order_counts tinyint(1) NOT NULL DEFAULT 1,
  discount_cost decimal(19,4) NOT NULL DEFAULT 0,
  created_gmt datetime NULL DEFAULT NULL,
  updated_gmt datetime NULL DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY session_key (session_key),
  KEY user_id (user_id),
  KEY email (email),
  KEY phone (phone),
  KEY status_activity (status,last_activity_gmt),
  KEY status_send (status,paused,holdout,next_send_gmt),
  KEY token_hash (token_hash),
  KEY abandoned_at (abandoned_at_gmt),
  KEY updated_gmt (updated_gmt),
  KEY order_id (order_id)
) {$collate};";

		$messages = "CREATE TABLE {$prefix}pagapress_cart_messages (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  cart_id bigint(20) unsigned NOT NULL,
  step tinyint(3) unsigned NOT NULL DEFAULT 0,
  channel varchar(20) NOT NULL DEFAULT 'email',
  status varchar(20) NOT NULL DEFAULT 'scheduled',
  attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
  coupon_code varchar(64) NOT NULL DEFAULT '',
  token_hash varchar(64) NOT NULL DEFAULT '',
  error text NULL,
  scheduled_gmt datetime NULL DEFAULT NULL,
  sent_gmt datetime NULL DEFAULT NULL,
  clicked_gmt datetime NULL DEFAULT NULL,
  opened_gmt datetime NULL DEFAULT NULL,
  created_gmt datetime NULL DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY cart_step_channel (cart_id,step,channel),
  KEY status_scheduled (status,scheduled_gmt),
  KEY token_hash (token_hash),
  KEY sent_gmt (sent_gmt)
) {$collate};";

		$suppressions = "CREATE TABLE {$prefix}pagapress_suppressions (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  value_hash varchar(64) NOT NULL,
  value varchar(191) NOT NULL DEFAULT '',
  type varchar(10) NOT NULL DEFAULT 'email',
  reason varchar(30) NOT NULL DEFAULT '',
  created_gmt datetime NULL DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY value_hash (value_hash),
  KEY value (value)
) {$collate};";

		return array( $carts, $messages, $suppressions );
	}

	public function carts_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'pagapress_carts';
	}

	public function messages_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'pagapress_cart_messages';
	}

	public function suppressions_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'pagapress_suppressions';
	}

	// ------------------------------------------------------------------ Carts.

	public function find( int $id ): ?array {
		global $wpdb;
		if ( $id <= 0 ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $this->carts_table(), $id ), ARRAY_A );
		return $row ? self::hydrate( $row ) : null;
	}

	/** Most recent open cart of a session. */
	public function find_open_by_session( string $session_key ): ?array {
		global $wpdb;
		if ( '' === $session_key ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE session_key = %s AND status IN ('anonymous','active','abandoned','lost','unsubscribed','blocked') AND updated_gmt >= %s ORDER BY id DESC LIMIT 1", $this->carts_table(), $session_key, Services::gmt( Services::now() - 30 * DAY_IN_SECONDS ) ), ARRAY_A );
		return $row ? self::hydrate( $row ) : null;
	}

	/**
	 * A recent blocked audit row (session_key '') for this email — avoids one audit row per keystroke.
	 * Audit rows never carry the session key, so they can never become a session's "current" cart.
	 */
	public function find_blocked_audit( string $email, string $session_key = '' ): ?array {
		global $wpdb;
		if ( '' === $email ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE email = %s AND session_key = '' AND status = 'blocked' AND created_gmt >= %s ORDER BY id DESC LIMIT 1", $this->carts_table(), strtolower( $email ), Services::gmt( Services::now() - DAY_IN_SECONDS ) ), ARRAY_A );
		return $row ? self::hydrate( $row ) : null;
	}

	public function find_by_token_hash( string $hash ): ?array {
		global $wpdb;
		if ( '' === $hash ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE token_hash = %s LIMIT 1', $this->carts_table(), $hash ), ARRAY_A );
		return $row ? self::hydrate( $row ) : null;
	}

	/**
	 * Open carts matching any of session / user / email (for conversion).
	 *
	 * @return array[]
	 */
	public function find_convertible( string $session_key, int $user_id, string $email, int $days = 60 ): array {
		global $wpdb;
		$where = array();
		$args  = array();
		if ( '' !== $session_key ) {
			$where[] = 'session_key = %s';
			$args[]  = $session_key;
		}
		if ( $user_id > 0 ) {
			$where[] = 'user_id = %d';
			$args[]  = $user_id;
		}
		if ( '' !== $email ) {
			$where[] = 'email = %s';
			$args[]  = strtolower( $email );
		}
		if ( ! $where ) {
			return array();
		}
		$statuses = array_values( Status::convertible() );
		$args     = array_merge( array( $this->carts_table() ), $args, $statuses );
		$args[]   = Services::gmt( Services::now() - $days * DAY_IN_SECONDS );
		// $where holds only the fixed column = placeholder fragments built above.
		$sql  = 'SELECT * FROM %i WHERE (' . implode( ' OR ', $where ) . ') AND status IN (' . implode( ',', array_fill( 0, count( $statuses ), '%s' ) ) . ') AND created_gmt >= %s ORDER BY id DESC LIMIT 20';
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql is built only from literal column/placeholder fragments; every value (table via %i) is bound by prepare().
		return array_map( array( __CLASS__, 'hydrate' ), (array) $rows );
	}

	public function insert( array $data ): int {
		global $wpdb;
		$now  = Services::gmt();
		$data = array_merge(
			array(
				'created_gmt'       => $now,
				'updated_gmt'       => $now,
				'last_activity_gmt' => $now,
			),
			self::dehydrate( $data )
		);
		$ok = $wpdb->insert( $this->carts_table(), $data );
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	public function update( int $id, array $data ): bool {
		global $wpdb;
		$data                = self::dehydrate( $data );
		$data['updated_gmt'] = Services::gmt();
		return false !== $wpdb->update( $this->carts_table(), $data, array( 'id' => $id ) );
	}

	/**
	 * Guarded status change: only applied when the state machine allows it (and the row still has $from).
	 */
	public function transition( array $cart, string $to, array $extra = array() ): bool {
		global $wpdb;
		$from = (string) $cart['status'];
		if ( $from === $to ) {
			return $extra ? $this->update( (int) $cart['id'], $extra ) : true;
		}
		if ( ! Status::can( $from, $to ) ) {
			return false;
		}
		$data                = self::dehydrate( $extra );
		$data['status']      = $to;
		$data['updated_gmt'] = Services::gmt();
		$updated             = $wpdb->update( $this->carts_table(), $data, array( 'id' => (int) $cart['id'], 'status' => $from ) );
		if ( $updated ) {
			do_action( 'pagapress_recovery_status_changed', (int) $cart['id'], $from, $to, $cart );
		}
		return (bool) $updated;
	}

	/** Whether a cart was already closed by this order. */
	public function has_order( int $order_id ): bool {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE order_id = %d LIMIT 1', $this->carts_table(), $order_id ) );
	}

	/** Value of the order that closed a cart, and whether it counts (paid, not refunded). */
	public function sync_order( int $order_id, bool $counts, float $net ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET order_counts = %d, order_total = %f WHERE order_id = %d', $this->carts_table(), $counts ? 1 : 0, $net, $order_id ) );
	}

	/**
	 * Carts saved for one visitor: this session's, the one it points at, and those of the signed-in account. Ordered
	 * carts stay: they belong to the order.
	 *
	 * @return int[]
	 */
	public function ids_of_visitor( string $session_key, int $user_id, int $pointer ): array {
		global $wpdb;
		return array_map(
			'intval',
			(array) $wpdb->get_col(
				$wpdb->prepare(
					"SELECT id FROM %i WHERE ( ( %s <> '' AND session_key = %s ) OR ( %d > 0 AND user_id = %d ) OR id = %d ) AND status NOT IN ('converted','recovered') LIMIT 200",
					$this->carts_table(),
					$session_key,
					$session_key,
					$user_id,
					$user_id,
					$pointer
				)
			)
		);
	}

	/**
	 * The latest reminder that was tried since a time: did it go out? Null when none.
	 */
	public function latest_message( string $since_gmt ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE step > 0 AND status IN ('sent','clicked','opened','failed') AND COALESCE(sent_gmt, scheduled_gmt, created_gmt) >= %s ORDER BY COALESCE(sent_gmt, scheduled_gmt, created_gmt) DESC, id DESC LIMIT 1", $this->messages_table(), $since_gmt ), ARRAY_A );
		return $row ? $row : null;
	}

	/** The latest reminder that failed since a time, null when none. */
	public function latest_failure( string $since_gmt ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE step > 0 AND status = 'failed' AND COALESCE(scheduled_gmt, created_gmt) >= %s ORDER BY COALESCE(scheduled_gmt, created_gmt) DESC, id DESC LIMIT 1", $this->messages_table(), $since_gmt ), ARRAY_A );
		return $row ? $row : null;
	}

	/**
	 * How many emails each of these carts got, and whether one failed.
	 *
	 * @param int[] $ids Cart ids.
	 * @return array<int,array{sent:int,failed:bool}>
	 */
	public function email_summary( array $ids ): array {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( ! $ids ) {
			return array();
		}
		$marks = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$sql   = "SELECT cart_id, SUM(status IN ('sent','clicked','opened')) AS sent, SUM(status = 'failed') AS failed FROM %i WHERE channel = 'email' AND step > 0 AND cart_id IN (" . $marks . ') GROUP BY cart_id';
		$rows  = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( array( $this->messages_table() ), $ids ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Only %d placeholders are built into $sql; every value is bound by prepare().
		$out   = array();
		foreach ( (array) $rows as $r ) {
			$out[ (int) $r['cart_id'] ] = array(
				'sent'   => (int) $r['sent'],
				'failed' => (int) $r['failed'] > 0,
			);
		}
		return $out;
	}

	public function delete( int $id ): void {
		global $wpdb;
		$wpdb->delete( $this->messages_table(), array( 'cart_id' => $id ), array( '%d' ) );
		$wpdb->delete( $this->carts_table(), array( 'id' => $id ), array( '%d' ) );
	}

	/** Atomic per-cart lock (row-level compare-and-set, expires on its own). */
	public function lock( int $id, int $seconds = 300 ): bool {
		global $wpdb;
		$now = Services::gmt();
		$res = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET locked_until_gmt = %s WHERE id = %d AND (locked_until_gmt IS NULL OR locked_until_gmt < %s)',
				$this->carts_table(),
				Services::gmt( Services::now() + $seconds ),
				$id,
				$now
			)
		);
		return 1 === (int) $res;
	}

	public function unlock( int $id ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET locked_until_gmt = NULL WHERE id = %d', $this->carts_table(), $id ) );
	}

	/** Active carts with a contact idle since $before. */
	public function ids_to_abandon( string $before, int $limit = 200 ): array {
		global $wpdb;
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE status = 'active' AND last_activity_gmt < %s AND (email <> '' OR phone <> '') ORDER BY last_activity_gmt ASC LIMIT %d", $this->carts_table(), $before, $limit ) ) );
	}

	/** Other carts of this shopper that still have emails to come. @return array[] */
	public function in_sequence( string $email, int $not ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE email = %s AND id <> %d AND status = 'abandoned' AND holdout = 0 AND paused = 0 AND next_step > 0 AND next_send_gmt IS NOT NULL", $this->carts_table(), strtolower( $email ), $not ), ARRAY_A );
		return array_map( array( __CLASS__, 'hydrate' ), (array) $rows );
	}

	public function ids_due( string $now, int $limit = 50 ): array {
		global $wpdb;
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE status = 'abandoned' AND paused = 0 AND holdout = 0 AND next_send_gmt IS NOT NULL AND next_send_gmt <= %s ORDER BY next_send_gmt ASC LIMIT %d", $this->carts_table(), $now, $limit ) ) );
	}

	/** Abandoned carts whose sequence is over (no next send) and abandoned before $before. */
	public function ids_to_lose( string $before, int $limit = 200 ): array {
		global $wpdb;
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE status = 'abandoned' AND paused = 0 AND next_send_gmt IS NULL AND abandoned_at_gmt < %s LIMIT %d", $this->carts_table(), $before, $limit ) ) );
	}

	public function purge_anonymous( string $before, int $limit = 500 ): int {
		global $wpdb;
		return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE status = 'anonymous' AND last_activity_gmt < %s LIMIT %d", $this->carts_table(), $before, $limit ) );
	}

	/** Retention purge in batches; returns rows deleted. */
	public function purge_older_than( string $before, int $batch = 500, int $max_batches = 20 ): int {
		global $wpdb;
		$total = 0;
		for ( $i = 0; $i < $max_batches; $i++ ) {
			$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE updated_gmt < %s LIMIT %d', $this->carts_table(), $before, $batch ) ) );
			if ( ! $ids ) {
				break;
			}
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE cart_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( $this->messages_table() ), $ids ) ) );
			$total += (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( $this->carts_table() ), $ids ) ) );
			if ( count( $ids ) < $batch ) {
				break;
			}
		}
		return $total;
	}

	/**
	 * List carts for admin / REST.
	 *
	 * @param array $q status, search, from (Y-m-d), to (Y-m-d), orderby, order, per_page, page.
	 * @return array{items: array[], total: int}
	 */
	public function query( array $q ): array {
		global $wpdb;
		$q     = array_merge(
			array(
				'status'   => '',
				'search'   => '',
				'from'     => '',
				'to'       => '',
				'failed'   => false,
				'orderby'  => 'last_activity_gmt',
				'order'    => 'DESC',
				'per_page' => 20,
				'page'     => 1,
			),
			$q
		);
		$where = array( '1=1' );
		$args  = array();
		if ( '' !== $q['status'] && Status::is_valid( $q['status'] ) ) {
			$where[] = 'status = %s';
			$args[]  = $q['status'];
		}
		if ( ! empty( $q['failed'] ) ) {
			$where[] = "id IN (SELECT cart_id FROM %i WHERE status = 'failed')";
			$args[]  = $this->messages_table();
		}
		if ( '' !== $q['search'] ) {
			$where[] = '(email LIKE %s OR phone LIKE %s)';
			$like    = $wpdb->esc_like( $q['search'] ) . '%';
			$args[]  = $like;
			$args[]  = $like;
		}
		// Dates are site-timezone days, converted to GMT bounds the same way as the stats.
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $q['from'] ) ) {
			$where[] = 'created_gmt >= %s';
			$args[]  = Stats::day_bounds_gmt( (string) $q['from'], (string) $q['from'], Stats::site_tz() )[0];
		}
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $q['to'] ) ) {
			$where[] = 'created_gmt <= %s';
			$args[]  = Stats::day_bounds_gmt( (string) $q['to'], (string) $q['to'], Stats::site_tz() )[1];
		}
		$orderby = in_array( $q['orderby'], array( 'id', 'email', 'total', 'status', 'last_activity_gmt', 'created_gmt', 'next_send_gmt', 'abandoned_at_gmt' ), true ) ? $q['orderby'] : 'last_activity_gmt';
		$order   = 'ASC' === strtoupper( (string) $q['order'] ) ? 'ASC' : 'DESC';
		$limit   = max( 1, min( 500, (int) $q['per_page'] ) );
		$offset  = ( max( 1, (int) $q['page'] ) - 1 ) * $limit;
		// $where holds only fixed "column op placeholder" fragments; every value is bound by prepare().
		$w       = implode( ' AND ', $where );
		$table   = array( $this->carts_table() );

		$count_sql = 'SELECT COUNT(*) FROM %i WHERE ' . $w;
		$total     = (int) $wpdb->get_var( $wpdb->prepare( $count_sql, array_merge( $table, $args ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL built only from literal column/placeholder fragments; table, ORDER BY column (%i, whitelisted) and all values bound by prepare().
		// ORDER BY column is whitelisted above and bound as an identifier; direction is the literal ASC or DESC.
		$sql  = 'SELECT * FROM %i WHERE ' . $w . ' ORDER BY %i ' . ( 'ASC' === $order ? 'ASC' : 'DESC' ) . ', id DESC LIMIT %d OFFSET %d';
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $table, $args, array( $orderby, $limit, $offset ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL built only from literal column/placeholder fragments; table, ORDER BY column (%i, whitelisted) and all values bound by prepare().
		return array(
			'items' => array_map( array( __CLASS__, 'hydrate' ), (array) $rows ),
			'total' => $total,
		);
	}

	/** status => count. */
	public function status_counts(): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT status, COUNT(*) AS n FROM %i GROUP BY status', $this->carts_table() ), ARRAY_A );
		$out  = array_fill_keys( Status::all(), 0 );
		foreach ( (array) $rows as $r ) {
			$out[ $r['status'] ] = (int) $r['n'];
		}
		return $out;
	}

	/**
	 * Carts of a person (privacy tools): saved with their email address, with their account, or (without an address)
	 * with the phone number of their account.
	 */
	public function find_by_email( string $email, int $limit = 100, int $offset = 0 ): array {
		global $wpdb;
		$user  = get_user_by( 'email', $email );
		$id    = $user ? (int) $user->ID : 0;
		$phone = $user ? (string) get_user_meta( $id, 'billing_phone', true ) : '';
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE email = %s OR ( %d > 0 AND user_id = %d ) OR ( %s <> '' AND email = '' AND phone = %s ) ORDER BY id ASC LIMIT %d OFFSET %d", $this->carts_table(), strtolower( $email ), $id, $id, $phone, $phone, $limit, $offset ), ARRAY_A );
		return array_map( array( __CLASS__, 'hydrate' ), (array) $rows );
	}

	/** Stop all open carts of an email/phone from receiving anything. */
	public function unsubscribe_contact( string $email, string $phone = '' ): int {
		global $wpdb;
		$n = 0;
		foreach ( array_filter( array( 'email' => strtolower( $email ), 'phone' => $phone ) ) as $col => $val ) {
			$n += (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'unsubscribed', next_send_gmt = NULL, updated_gmt = %s WHERE %i = %s AND status IN ('active','abandoned','lost')", $this->carts_table(), Services::gmt(), $col, $val ) );
		}
		return $n;
	}

	// --------------------------------------------------------------- Messages.

	/**
	 * Reserve the (cart, step, channel) slot. Returns the row (existing or new); the unique key makes this idempotent.
	 */
	public function reserve_message( int $cart_id, int $step, string $channel, string $scheduled_gmt ): ?array {
		global $wpdb;
		$wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO %i (cart_id, step, channel, status, attempts, scheduled_gmt, created_gmt) VALUES (%d, %d, %s, 'scheduled', 0, %s, %s)",
				$this->messages_table(),
				$cart_id,
				$step,
				$channel,
				$scheduled_gmt,
				Services::gmt()
			)
		);
		return $this->message( $cart_id, $step, $channel );
	}

	public function message( int $cart_id, int $step, string $channel ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE cart_id = %d AND step = %d AND channel = %s', $this->messages_table(), $cart_id, $step, $channel ), ARRAY_A );
		return $row ?: null;
	}

	public function update_message( int $id, array $data ): void {
		global $wpdb;
		$wpdb->update( $this->messages_table(), $data, array( 'id' => $id ) );
	}

	/** Log a non-send outcome (skipped) for a slot without overwriting a sent row. */
	public function log_skip( int $cart_id, int $step, string $channel, string $reason ): void {
		$row = $this->reserve_message( $cart_id, $step, $channel, Services::gmt() );
		if ( $row && ! in_array( $row['status'], array( 'sent', 'clicked', 'opened' ), true ) ) {
			$this->update_message( (int) $row['id'], array( 'status' => 'skipped', 'error' => $reason ) );
		}
	}

	public function messages_for( int $cart_id ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE cart_id = %d ORDER BY step ASC, channel ASC', $this->messages_table(), $cart_id ), ARRAY_A );
	}

	public function find_message_by_token_hash( string $hash ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE token_hash = %s LIMIT 1', $this->messages_table(), $hash ), ARRAY_A );
		return $row ?: null;
	}

	/** Due scheduled SMS (deferred by quiet hours). */
	public function due_scheduled_messages( string $channel, string $now, int $limit = 50 ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE channel = %s AND status = 'scheduled' AND scheduled_gmt <= %s ORDER BY scheduled_gmt ASC LIMIT %d", $this->messages_table(), $channel, $now, $limit ), ARRAY_A );
	}

	public function count_sent( int $cart_id, string $channel ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE cart_id = %d AND channel = %s AND status IN ('sent','clicked','opened')", $this->messages_table(), $cart_id, $channel ) );
	}

	/** Any recovery coupon issued to this email since $since. */
	public function coupon_issued_to( string $email, string $since ): bool {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT m.id FROM %i m INNER JOIN %i c ON c.id = m.cart_id WHERE c.email = %s AND m.coupon_code <> '' AND m.sent_gmt >= %s LIMIT 1", $this->messages_table(), $this->carts_table(), strtolower( $email ), $since ) );
	}

	/** Last click time for the cart (0 = never). */
	public function last_click_ts( int $cart_id ): int {
		global $wpdb;
		return Services::ts( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(clicked_gmt) FROM %i WHERE cart_id = %d', $this->messages_table(), $cart_id ) ) );
	}

	public function last_sent_ts( int $cart_id ): int {
		global $wpdb;
		return Services::ts( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(sent_gmt) FROM %i WHERE cart_id = %d', $this->messages_table(), $cart_id ) ) );
	}

	/** Messages that failed since a GMT time. */
	public function failed_since( string $since_gmt ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table pagapress_cart_messages; admin overview, must be live.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE status = 'failed' AND COALESCE(scheduled_gmt, created_gmt) >= %s", $this->messages_table(), $since_gmt ) );
	}

	public function message_status_counts(): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT status, COUNT(*) AS n FROM %i GROUP BY status', $this->messages_table() ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[ $r['status'] ] = (int) $r['n'];
		}
		return $out;
	}

	// ----------------------------------------------------------- Suppressions.

	public function suppress( string $value, string $type, string $reason ): void {
		global $wpdb;
		$value = 'email' === $type ? strtolower( trim( $value ) ) : trim( $value );
		if ( '' === $value ) {
			return;
		}
		$wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO %i (value_hash, value, type, reason, created_gmt) VALUES (%s, %s, %s, %s, %s)',
				$this->suppressions_table(),
				Token::contact_hash( $value, $type, $this->s->secret() ),
				substr( $value, 0, 191 ),
				$type,
				substr( sanitize_key( $reason ), 0, 30 ),
				Services::gmt()
			)
		);
	}

	/** The person asked to get messages again. */
	public function unsuppress( string $value, string $type ): void {
		global $wpdb;
		$wpdb->delete( $this->suppressions_table(), array( 'value_hash' => Token::contact_hash( $value, $type, $this->s->secret() ) ), array( '%s' ) );
	}

	public function is_suppressed( string $value, string $type ): bool {
		global $wpdb;
		if ( '' === trim( $value ) ) {
			return false;
		}
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE value_hash = %s LIMIT 1', $this->suppressions_table(), Token::contact_hash( $value, $type, $this->s->secret() ) ) );
	}

	public function suppression_count(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $this->suppressions_table() ) );
	}

	public function suppressions_for( string $value, string $type ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE value_hash = %s', $this->suppressions_table(), Token::contact_hash( $value, $type, $this->s->secret() ) ), ARRAY_A );
	}

	/** Erase the readable value but keep the hash so the opt-out keeps being honoured. */
	public function anonymize_suppression( string $value, string $type ): int {
		global $wpdb;
		return (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET value = '' WHERE value_hash = %s", $this->suppressions_table(), Token::contact_hash( $value, $type, $this->s->secret() ) ) );
	}

	// ---------------------------------------------------------------- Helpers.

	/** Decode JSON columns. */
	public static function hydrate( array $row ): array {
		foreach ( array( 'cart_contents', 'coupons', 'totals', 'utm', 'meta' ) as $col ) {
			$decoded     = isset( $row[ $col ] ) && '' !== $row[ $col ] ? json_decode( (string) $row[ $col ], true ) : array();
			$row[ $col ] = is_array( $decoded ) ? $decoded : array();
		}
		foreach ( array( 'id', 'user_id', 'next_step', 'paused', 'holdout', 'order_id' ) as $col ) {
			$row[ $col ] = isset( $row[ $col ] ) ? (int) $row[ $col ] : 0;
		}
		$row['total'] = isset( $row['total'] ) ? (float) $row['total'] : 0.0;
		return $row;
	}

	/** Encode JSON columns and drop unknown keys. */
	public static function dehydrate( array $data ): array {
		foreach ( array( 'cart_contents', 'coupons', 'totals', 'utm', 'meta' ) as $col ) {
			if ( array_key_exists( $col, $data ) && is_array( $data[ $col ] ) ) {
				$data[ $col ] = wp_json_encode( $data[ $col ] );
			}
		}
		if ( isset( $data['email'] ) ) {
			$data['email'] = strtolower( trim( (string) $data['email'] ) );
		}
		$allowed = array( 'session_key', 'user_id', 'email', 'phone', 'first_name', 'last_name', 'cart_contents', 'cart_hash', 'coupons', 'totals', 'total', 'currency', 'locale', 'country', 'status', 'consent_source', 'consent_gmt', 'consent_hash', 'sms_consent_gmt', 'token_hash', 'token_expires_gmt', 'ip_hash', 'user_agent', 'utm', 'meta', 'last_activity_gmt', 'abandoned_at_gmt', 'next_step', 'next_send_gmt', 'locked_until_gmt', 'paused', 'holdout', 'order_id', 'order_total', 'order_counts', 'discount_cost', 'created_gmt', 'updated_gmt' );
		return array_intersect_key( $data, array_flip( $allowed ) );
	}
}

// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
