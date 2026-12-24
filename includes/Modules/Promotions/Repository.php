<?php
/**
 * Rule storage + compiled cache + usage table.
 *
 * - Source rules: option `pagapress_promotions_rules` (not autoloaded), edited on PagaPress → Promotions.
 * - Compiled set: option `pagapress_promotions_compiled` (not autoloaded) + object cache + static memo, rebuilt on
 *   every save, so evaluating a cart needs no query once warm.
 * - Usage: table `{prefix}pagapress_promo_usage` (one row per order × rule) for the admin list (orders, discount, revenue).
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Promotions;

defined( 'ABSPATH' ) || exit;

final class Repository {

	const RULES    = 'pagapress_promotions_rules';
	const COMPILED = 'pagapress_promotions_compiled';
	const NEXT_ID  = 'pagapress_promotions_next_id';
	const DB_OPT   = 'pagapress_promotions_db';
	const DB_VER   = '2';
	const CACHE    = 'pagapress_promotions';

	/** @var array|null */
	private static $compiled = null;

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'pagapress_promo_usage';
	}

	public static function schema( string $prefix, string $collate ): array {
		return array(
			"CREATE TABLE {$prefix}pagapress_promo_usage (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				rule_id bigint(20) unsigned NOT NULL,
				order_id bigint(20) unsigned NOT NULL,
				discount decimal(19,4) NOT NULL DEFAULT 0,
				order_total decimal(19,4) NOT NULL DEFAULT 0,
				currency varchar(3) NOT NULL DEFAULT '',
				created_gmt datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY order_rule (order_id,rule_id),
				KEY rule_created (rule_id,created_gmt)
			) {$collate};",
			Limits::schema( $prefix, $collate ),
		);
	}

	/** Create the table when the module was enabled after the DB version was recorded. */
	public static function maybe_install(): void {
		if ( self::DB_VER === get_option( self::DB_OPT ) ) {
			return;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		foreach ( self::schema( $wpdb->prefix, $wpdb->get_charset_collate() ) as $sql ) {
			dbDelta( $sql );
		}
		update_option( self::DB_OPT, self::DB_VER, false );
	}

	/* ------------------------------------------------------------------ rules */

	/** @return array<int,array> id => normalized rule */
	public static function all(): array {
		$raw = get_option( self::RULES, array() );
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $rule ) {
			$rule = RuleSchema::normalize( $rule );
			if ( $rule['id'] ) {
				$out[ $rule['id'] ] = $rule;
			}
		}
		ksort( $out );
		return $out;
	}

	public static function get( int $id ): ?array {
		$all = self::all();
		return $all[ $id ] ?? null;
	}

	/**
	 * What keeps a promotion from doing anything although it is switched on, in a sentence; '' when nothing does.
	 *
	 * @param array $rule Normalized rule.
	 */
	public static function problem( array $rule ): string {
		$errors = RuleSchema::errors( $rule );
		if ( $errors ) {
			return implode( ' ', $errors );
		}
		if ( 'gift' === $rule['type'] ) {
			return \PagaPress\Gift::problem( $rule['gift']['product_id'] );
		}
		if ( 'shipping' === $rule['type'] ) {
			return '';
		}
		if ( self::gone( $rule['targets']['products'], $rule['targets']['categories'] ) ) {
			return __( 'The products or categories it is for were deleted or are not published.', 'paga' );
		}
		return 'bogo' === $rule['type'] && 'products' === $rule['bogo']['get'] && self::gone( $rule['bogo']['get_products'], $rule['bogo']['get_categories'] )
			? __( 'The products or categories shoppers would get were deleted or are not published.', 'paga' ) : '';
	}

	/** Were products or categories chosen, and can shoppers buy none of them any more? */
	private static function gone( array $products, array $categories ): bool {
		foreach ( $products as $id ) {
			if ( \PagaPress\Gift::published( $id ) ) {
				return false;
			}
		}
		foreach ( $categories as $id ) {
			if ( term_exists( $id, 'product_cat' ) ) {
				return false;
			}
		}
		return $products || $categories;
	}

	/** Save (insert when id is 0). Returns the saved rule. */
	public static function save( array $rule ): array {
		$rule = RuleSchema::normalize( $rule );
		$all  = self::all();
		if ( ! $rule['id'] || ! isset( $all[ $rule['id'] ] ) ) {
			$next       = max( (int) get_option( self::NEXT_ID, 1 ), $all ? max( array_keys( $all ) ) + 1 : 1 );
			$rule['id'] = $next;
			update_option( self::NEXT_ID, $next + 1, false );
		}
		if ( ! Limits::has( $rule ) && isset( $all[ $rule['id'] ] ) && Limits::has( $all[ $rule['id'] ] ) ) {
			Limits::forget( array( 'rule_id' => $rule['id'] ) ); // A limit set again later counts from then on.
		}
		$had                     = $all[ $rule['id'] ] ?? null;
		$rule['limits']['since'] = Limits::has( $rule ) ? ( $had && Limits::has( $had ) ? $had['limits']['since'] : time() ) : 0;
		$all[ $rule['id'] ]      = $rule;
		self::store( $all );
		return $rule;
	}

	public static function delete( int $id ): bool {
		$all = self::all();
		if ( ! isset( $all[ $id ] ) ) {
			return false;
		}
		unset( $all[ $id ] );
		Limits::forget( array( 'rule_id' => $id ) );
		self::store( $all );
		return true;
	}

	private static function store( array $all ): void {
		update_option( self::RULES, array_values( $all ), false );
		self::recompile( $all );
		do_action( 'pagapress_promotions_rules_saved', $all );
	}

	/** Rebuild the compiled set (also callable from the outside after importing rules). */
	public static function recompile( ?array $all = null ): array {
		$all      = null === $all ? self::all() : $all;
		$compiled = RuleSchema::compile( (array) apply_filters( 'pagapress_promotions_rules', array_values( $all ) ) );
		update_option( self::COMPILED, $compiled, false );
		wp_cache_set( 'compiled', $compiled, self::CACHE );
		self::$compiled = $compiled;
		return $compiled;
	}

	/** Compiled active rules: static → object cache → option (one read per request at most). */
	public static function compiled(): array {
		if ( null !== self::$compiled ) {
			return self::$compiled;
		}
		$c = wp_cache_get( 'compiled', self::CACHE );
		if ( ! is_array( $c ) ) {
			$c = get_option( self::COMPILED, null );
			if ( ! is_array( $c ) || ! isset( $c['rules'] ) ) {
				$c = self::recompile();
			}
			wp_cache_set( 'compiled', $c, self::CACHE );
		}
		self::$compiled = $c;
		return $c;
	}

	public static function flush_memo(): void {
		self::$compiled = null;
	}

	/* ------------------------------------------------------------------ usage */

	/**
	 * Record one order's promotions (idempotent: UNIQUE order_id + rule_id).
	 *
	 * @param array<int,float> $amounts rule id => discount.
	 */
	public static function record_usage( int $order_id, array $amounts, float $order_total, string $currency, int $created ): void {
		global $wpdb;
		$table = self::table();
		foreach ( $amounts as $rule_id => $amount ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table pagapress_promo_usage; idempotent insert, stats cache flushed below.
			$wpdb->query(
				$wpdb->prepare(
					'INSERT INTO %i (rule_id, order_id, discount, order_total, currency, created_gmt) VALUES (%d, %d, %f, %f, %s, %s) ON DUPLICATE KEY UPDATE discount = VALUES(discount), order_total = VALUES(order_total)',
					$table,
					(int) $rule_id,
					$order_id,
					(float) $amount,
					$order_total,
					substr( $currency, 0, 3 ),
					gmdate( 'Y-m-d H:i:s', $created )
				)
			);
		}
		wp_cache_delete( 'stats', self::CACHE );
	}

	public static function forget_order( int $order_id ): void {
		global $wpdb;
		$wpdb->delete( self::table(), array( 'order_id' => $order_id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		wp_cache_delete( 'stats', self::CACHE );
	}

	/** @return array<int,array{orders:int, discount:float, revenue:float}> */
	/** Amounts in another currency are not added to those of the shop's own. */
	private static function main_currency(): string {
		return substr( \PagaPress\Admin\ToolStats::main_currency(), 0, 3 );
	}

	/**
	 * Usage per rule, all time or between two GMT datetimes.
	 *
	 * @param string $from GMT 'Y-m-d H:i:s' or '' for all time.
	 * @param string $to   GMT 'Y-m-d H:i:s' or ''.
	 */
	public static function stats( string $from = '', string $to = '' ): array {
		$key    = 'stats' . ( $from ? '_' . md5( $from . $to ) : '' );
		$cached = wp_cache_get( $key, self::CACHE );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		global $wpdb;
		$table = self::table();
		$main  = self::main_currency();
		if ( $from ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT rule_id, COUNT(*) AS orders, SUM(IF(currency IN ('', %s), discount, 0)) AS discount, SUM(IF(currency IN ('', %s), order_total, 0)) AS revenue FROM %i WHERE created_gmt BETWEEN %s AND %s GROUP BY rule_id", $main, $main, $table, $from, $to ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table pagapress_promo_usage; result cached below.
		} else {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT rule_id, COUNT(*) AS orders, SUM(IF(currency IN ('', %s), discount, 0)) AS discount, SUM(IF(currency IN ('', %s), order_total, 0)) AS revenue FROM %i GROUP BY rule_id", $main, $main, $table ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table pagapress_promo_usage; result cached with wp_cache_set() below.
		}
		$out   = array();
		foreach ( (array) $rows as $r ) {
			$out[ (int) $r['rule_id'] ] = array(
				'orders'   => (int) $r['orders'],
				'discount' => (float) $r['discount'],
				'revenue'  => (float) $r['revenue'],
			);
		}
		wp_cache_set( $key, $out, self::CACHE, 300 );
		return $out;
	}

	/**
	 * All promotions together between two GMT datetimes: distinct orders, discount given, order totals (each order
	 * counted once even when several promotions applied to it).
	 *
	 * @return array{orders:int,discount:float,order_totals:float}
	 */
	public static function totals( string $from, string $to ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table pagapress_promo_usage; admin cards, short range.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS orders, COALESCE(SUM(d),0) AS discount, COALESCE(SUM(t),0) AS order_totals FROM (SELECT order_id, SUM(IF(currency IN ('', %s), discount, 0)) AS d, MAX(IF(currency IN ('', %s), order_total, 0)) AS t FROM %i WHERE created_gmt BETWEEN %s AND %s GROUP BY order_id) x", self::main_currency(), self::main_currency(), self::table(), $from, $to ), ARRAY_A );
		return array(
			'orders'       => (int) ( $row['orders'] ?? 0 ),
			'discount'     => (float) ( $row['discount'] ?? 0 ),
			'order_totals' => (float) ( $row['order_totals'] ?? 0 ),
		);
	}
}
