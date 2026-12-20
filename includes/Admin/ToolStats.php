<?php
/**
 * Per-tool statistics for admin pages, with one rule for every tool:
 *
 * - Date range: the last 7, 30 or 90 local calendar days (today included), chosen with `?days=`, compared with the
 *   period of the same length just before it.
 * - Source: the `pagapress_events` table that Reports (the Analytics module) writes. Each figure counts the events
 *   recorded in the range; revenue is what that event recorded (bump line totals, paid after-purchase orders,
 *   recovered orders). Without Reports there are no dated events, so pages show all-time counters instead.
 *
 * Pure helpers (range, rate, delta, revenue_by_tool) carry the maths and are unit-tested; the query helpers are thin.
 *
 * @package PagaPress
 */

namespace PagaPress\Admin;

use PagaPress\Settings;

defined( 'ABSPATH' ) || exit;

final class ToolStats {

	const RANGES = array( 7, 30, 90 );
	const DAY    = 86400;

	/** Range length from the query, default 30. */
	public static function days( array $get ): int {
		$days = isset( $get['days'] ) ? (int) $get['days'] : 30;
		return in_array( $days, self::RANGES, true ) ? $days : 30;
	}

	/**
	 * GMT bounds of the last $days local days (today included) and the period before.
	 *
	 * @param int $days   Days.
	 * @param int $now    Unix time.
	 * @param int $offset Site offset from UTC in seconds.
	 * @return array{from:string,to:string,prev_from:string,prev_to:string,days:int}
	 */
	public static function range( int $days, int $now, int $offset = 0 ): array {
		$days        = max( 1, $days );
		$local_now   = $now + $offset;
		$local_today = $local_now - ( ( $local_now % self::DAY ) + self::DAY ) % self::DAY;
		$from        = $local_today - ( $days - 1 ) * self::DAY - $offset;
		$to          = $from + $days * self::DAY - 1;
		return array(
			'from'      => gmdate( 'Y-m-d H:i:s', $from ),
			'to'        => gmdate( 'Y-m-d H:i:s', $to ),
			'prev_from' => gmdate( 'Y-m-d H:i:s', $from - $days * self::DAY ),
			'prev_to'   => gmdate( 'Y-m-d H:i:s', $from - 1 ),
			'days'      => $days,
		);
	}

	/**
	 * The same range as local calendar dates (Y-m-d, inclusive), for tools that filter by site day.
	 *
	 * @return array{from:string,to:string,prev_from:string,prev_to:string}
	 */
	public static function local_dates( int $days, int $now, int $offset = 0 ): array {
		$days  = max( 1, $days );
		$local = $now + $offset;
		$today = $local - ( ( $local % self::DAY ) + self::DAY ) % self::DAY;
		return array(
			'from'      => gmdate( 'Y-m-d', $today - ( $days - 1 ) * self::DAY ),
			'to'        => gmdate( 'Y-m-d', $today ),
			'prev_from' => gmdate( 'Y-m-d', $today - ( 2 * $days - 1 ) * self::DAY ),
			'prev_to'   => gmdate( 'Y-m-d', $today - $days * self::DAY ),
		);
	}

	/** Percentage, null when there is nothing to divide by. */
	public static function rate( float $num, float $den ): ?float {
		return $den > 0 ? round( $num / $den * 100, 1 ) : null;
	}

	/** Change against the previous period in %, null when it cannot be computed (no previous value). */
	public static function delta( float $current, float $previous ): ?float {
		if ( 0.0 === $previous ) {
			return 0.0 === $current ? 0.0 : null;
		}
		return round( ( $current - $previous ) / abs( $previous ) * 100, 1 );
	}

	/** Count or sum of one event in a totals map. */
	public static function get( array $totals, string $event, string $field = 'count' ): float {
		return (float) ( $totals[ $event ][ $field ] ?? 0 );
	}

	/**
	 * What each tool added (or cost) in a period, for the tools that are on.
	 *
	 * @param array    $totals  [event => [count, sum]].
	 * @param string[] $enabled Enabled module ids.
	 * @return array<int,array{key:string,label:string,orders:int,value:float,kind:string,page:string,args:array}>
	 */
	public static function revenue_by_tool( array $totals, array $enabled ): array {
		$defs = array(
			array( 'bumps', 'bumps', __( 'Order bumps', 'paga' ), 'bump_revenue', 'added', 'pagapress-bumps', array( 'tab' => 'bumps' ) ),
			array( 'upsells', 'upsells', __( 'After-purchase offers', 'paga' ), 'upsell_revenue', 'added', 'pagapress-upsells', array() ),
			array( 'recovery', 'recovery', __( 'Recovered carts', 'paga' ), 'cart_recovered', 'added', 'pagapress-recovery', array() ),
			array( 'next_coupon', 'upsells', __( 'Next-order coupons (orders that used one)', 'paga' ), 'next_coupon_redeemed', 'influenced', 'pagapress-bumps', array( 'tab' => 'settings' ) ),
			array( 'affiliates', 'affiliates', __( 'Affiliate referrals', 'paga' ), 'affiliate_conversion', 'influenced', 'pagapress-affiliates', array() ),
			array( 'promotions', 'promotions', __( 'Discounts given', 'paga' ), 'promo_applied', 'cost', 'pagapress-promotions', array() ),
		);
		$out = array();
		foreach ( $defs as $d ) {
			if ( ! in_array( $d[1], $enabled, true ) ) {
				continue;
			}
			$out[] = array(
				'key'    => $d[0],
				'label'  => $d[2],
				'orders' => (int) ( $totals[ $d[3] ]['orders'] ?? self::get( $totals, $d[3] ) ),
				'value'  => round( self::get( $totals, $d[3], 'sum' ), 2 ),
				'kind'   => $d[4],
				'page'   => $d[5],
				'args'   => $d[6],
			);
		}
		return $out;
	}

	// ---- Queries ---------------------------------------------------------------------------------------------

	/** Dated stats exist only while Reports records events. */
	public static function available(): bool {
		return Settings::module_enabled( 'analytics' );
	}

	private static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'pagapress_events';
	}

	/** Site offset from UTC in seconds. */
	public static function offset(): int {
		return (int) round( (float) get_option( 'gmt_offset', 0 ) * 3600 );
	}

	/**
	 * Counts and sums per event for the current and the previous period (cached 5 minutes).
	 *
	 * @param string[] $events Event names.
	 * @return array{range:array,cur:array,prev:array}
	 */
	public static function period( array $events, int $days ): array {
		$range = self::range( $days, time(), self::offset() );
		$key   = 'pagapress_toolstats_' . md5( implode( ',', $events ) . '|' . $range['from'] );
		$hit   = wp_cache_get( $key, 'pagapress' );
		if ( is_array( $hit ) ) {
			return $hit;
		}
		$out = array(
			'range' => $range,
			'cur'   => self::totals( $events, $range['from'], $range['to'] ),
			'prev'  => self::totals( $events, $range['prev_from'], $range['prev_to'] ),
		);
		wp_cache_set( $key, $out, 'pagapress', 5 * MINUTE_IN_SECONDS );
		return $out;
	}

	/** @return array [event => ['count' => int, 'sum' => float, 'orders' => int]] */
	public static function totals( array $events, string $from, string $to ): array {
		global $wpdb;
		if ( ! $events ) {
			return array();
		}
		$in = implode( ',', array_fill( 0, count( $events ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Custom table pagapress_events; one placeholder per event built above, values passed spread; cached by period().
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT event, COUNT(*) AS c, COALESCE(SUM(value),0) AS s, COUNT(DISTINCT NULLIF(order_id,0)) AS o FROM %i WHERE event IN ($in) AND created_at BETWEEN %s AND %s GROUP BY event", ...array_merge( array( self::table() ), $events, array( $from, $to ) ) ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[ $r['event'] ] = array(
				'count'  => (int) $r['c'],
				'sum'    => (float) $r['s'],
				'orders' => (int) $r['o'],
			);
		}
		return $out;
	}

	/** @return array [event => [object_id => ['count' => int, 'sum' => float]]] */
	public static function by_object( array $events, string $from, string $to ): array {
		global $wpdb;
		if ( ! $events ) {
			return array();
		}
		$in = implode( ',', array_fill( 0, count( $events ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Custom table pagapress_events; one placeholder per event built above, values passed spread; admin list.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT event, object_id, COUNT(*) AS c, COALESCE(SUM(value),0) AS s FROM %i WHERE event IN ($in) AND object_id > 0 AND created_at BETWEEN %s AND %s GROUP BY event, object_id", ...array_merge( array( self::table() ), $events, array( $from, $to ) ) ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[ $r['event'] ][ (int) $r['object_id'] ] = array(
				'count' => (int) $r['c'],
				'sum'   => (float) $r['s'],
			);
		}
		return $out;
	}

	// ---- Rendering helpers -------------------------------------------------------------------------------------

	public static function money( float $v ): string {
		return function_exists( 'wc_price' ) ? wp_strip_all_tags( wc_price( $v ) ) : number_format_i18n( $v, 2 );
	}

	public static function pct( ?float $v ): string {
		return null === $v ? '—' : number_format_i18n( $v, 1 ) . '%';
	}

	/**
	 * A card with the comparison to the previous period.
	 *
	 * @param string $label Label.
	 * @param string $value Formatted value.
	 * @param float  $cur   Current raw value.
	 * @param float  $prev  Previous raw value.
	 * @param string $note  Optional note.
	 */
	public static function card( string $label, string $value, float $cur, float $prev, string $note = '' ): array {
		return array( $label, $value, $note, self::delta( $cur, $prev ) );
	}

	/** Note shown where dated stats are missing. */
	public static function unavailable_note(): void {
		echo '<div class="notice notice-info inline"><p>' . esc_html__( 'These are all-time totals. Turn on Reports to see each tool\'s results for the last 7, 30 or 90 days, compared with the period before.', 'paga' ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=pagapress-modules' ) ) . '">' . esc_html__( 'Open Modules', 'paga' ) . '</a></p></div>';
	}
}
