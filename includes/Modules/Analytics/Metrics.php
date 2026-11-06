<?php
/**
 * Pure analytics math: rates, AOV, deltas vs previous period, funnel, date ranges, daily series.
 *
 * No WordPress calls. Unit-tested in tests/unit/AnalyticsMetricsTest.php.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Analytics;

defined( 'ABSPATH' ) || exit;

final class Metrics {

	const DAY = 86400;

	/** Allowed dashboard ranges in days. */
	const RANGES = array( 7, 30, 90 );

	/** Percentage $num / $den * 100 (2 decimals), null when the denominator is 0. */
	public static function rate( float $num, float $den ): ?float {
		if ( $den <= 0 ) {
			return null;
		}
		return round( $num / $den * 100, 2 );
	}

	/** Average order value, null without orders. */
	public static function aov( float $revenue, float $orders ): ?float {
		if ( $orders <= 0 ) {
			return null;
		}
		return round( $revenue / $orders, 2 );
	}

	/**
	 * Percent change vs previous period. 0 when both are 0; null when previous is 0 and current is not (no baseline).
	 */
	public static function delta( ?float $current, ?float $previous ): ?float {
		if ( null === $current || null === $previous ) {
			return null;
		}
		if ( 0.0 === (float) $previous ) {
			return 0.0 === (float) $current ? 0.0 : null;
		}
		return round( ( $current - $previous ) / abs( $previous ) * 100, 1 );
	}

	/** Clamp a requested range to an allowed value (default 30). */
	public static function sanitize_days( $days ): int {
		$days = (int) $days;
		return in_array( $days, self::RANGES, true ) ? $days : 30;
	}

	/**
	 * Date range covering the last $days local calendar days (today included) and the period before it.
	 *
	 * @param int $days   Number of days.
	 * @param int $now    Current Unix timestamp (UTC).
	 * @param int $offset Site timezone offset from UTC in seconds.
	 * @return array{from:string,to:string,prev_from:string,prev_to:string,start_date:string,days:int} GMT datetimes.
	 */
	public static function range( int $days, int $now, int $offset = 0 ): array {
		$days        = max( 1, $days );
		$local_now   = $now + $offset;
		$local_today = $local_now - ( $local_now % self::DAY ); // Local midnight, as a "local" timestamp.
		$start_local = $local_today - ( $days - 1 ) * self::DAY;
		$from        = $start_local - $offset; // Back to UTC.
		$to          = $from + $days * self::DAY - 1;
		$prev_to     = $from - 1;
		$prev_from   = $from - $days * self::DAY;
		return array(
			'from'       => gmdate( 'Y-m-d H:i:s', $from ),
			'to'         => gmdate( 'Y-m-d H:i:s', $to ),
			'prev_from'  => gmdate( 'Y-m-d H:i:s', $prev_from ),
			'prev_to'    => gmdate( 'Y-m-d H:i:s', $prev_to ),
			'start_date' => gmdate( 'Y-m-d', $start_local ),
			'days'       => $days,
		);
	}

	/**
	 * Read count/sum from a totals map: [event => ['count'=>int,'sum'=>float]].
	 */
	private static function count( array $totals, string $event ): float {
		return isset( $totals[ $event ]['count'] ) ? (float) $totals[ $event ]['count'] : 0.0;
	}

	private static function sum( array $totals, string $event ): float {
		return isset( $totals[ $event ]['sum'] ) ? (float) $totals[ $event ]['sum'] : 0.0;
	}

	/**
	 * Derive the KPI values from per-event totals.
	 *
	 * @param array $totals [event => ['count'=>int,'sum'=>float]].
	 * @return array<string,float|null>
	 */
	public static function values( array $totals ): array {
		$views   = self::count( $totals, 'checkout_view' );
		$orders  = self::count( $totals, 'order_placed' );
		$revenue = self::sum( $totals, 'order_placed' );
		return array(
			'checkout_views'    => $views,
			'orders'            => $orders,
			'conversion_rate'   => self::rate( $orders, $views ),
			'revenue'           => round( $revenue, 2 ),
			'aov'               => self::aov( $revenue, $orders ),
			'bump_revenue'      => round( self::sum( $totals, 'bump_revenue' ), 2 ),
			'upsell_revenue'    => round( self::sum( $totals, 'upsell_revenue' ), 2 ),
			'recovered_revenue' => round( self::sum( $totals, 'cart_recovered' ), 2 ),
			'abandoned_carts'   => self::count( $totals, 'cart_abandoned' ),
		);
	}

	/**
	 * KPI list with current, previous and delta.
	 *
	 * @param array $current  Totals of the current period.
	 * @param array $previous Totals of the previous period.
	 * @return array<string,array{value:float|null,previous:float|null,delta:float|null}>
	 */
	public static function kpis( array $current, array $previous ): array {
		$cur  = self::values( $current );
		$prev = self::values( $previous );
		$out  = array();
		foreach ( $cur as $key => $value ) {
			$out[ $key ] = array(
				'value'    => $value,
				'previous' => $prev[ $key ],
				'delta'    => self::delta( $value, $prev[ $key ] ),
			);
		}
		return $out;
	}

	/**
	 * Funnel steps with rates.
	 *
	 * @param array $counts Ordered [key => count].
	 * @return array<int,array{key:string,count:int,of_start:float|null,of_prev:float|null}>
	 */
	public static function funnel( array $counts ): array {
		$out   = array();
		$first = null;
		$prev  = null;
		foreach ( $counts as $key => $count ) {
			$count = (int) $count;
			if ( null === $first ) {
				$first = $count;
			}
			$out[] = array(
				'key'      => (string) $key,
				'count'    => $count,
				'of_start' => self::rate( $count, (float) $first ),
				'of_prev'  => null === $prev ? self::rate( $count, (float) $count ) : self::rate( $count, (float) $prev ),
			);
			$prev = $count;
		}
		return $out;
	}

	/**
	 * Build a continuous daily series from grouped rows, filling missing days with zeros.
	 *
	 * @param array  $rows       Rows of ['day'=>'Y-m-d','event'=>string,'count'=>int,'sum'=>float].
	 * @param string $start_date First local day (Y-m-d).
	 * @param int    $days       Number of days.
	 * @return array<int,array{date:string,views:int,orders:int,revenue:float}>
	 */
	public static function daily_series( array $rows, string $start_date, int $days ): array {
		$index = array();
		foreach ( $rows as $row ) {
			$day = (string) ( $row['day'] ?? '' );
			if ( ! isset( $index[ $day ] ) ) {
				$index[ $day ] = array(
					'views'   => 0,
					'orders'  => 0,
					'revenue' => 0.0,
				);
			}
			$event = (string) ( $row['event'] ?? '' );
			if ( 'checkout_view' === $event ) {
				$index[ $day ]['views'] += (int) ( $row['count'] ?? 0 );
			} elseif ( 'order_placed' === $event ) {
				$index[ $day ]['orders']  += (int) ( $row['count'] ?? 0 );
				$index[ $day ]['revenue'] += (float) ( $row['sum'] ?? 0 );
			}
		}
		$out   = array();
		$start = strtotime( $start_date . ' 00:00:00 UTC' );
		for ( $i = 0; $i < $days; $i++ ) {
			$date  = gmdate( 'Y-m-d', $start + $i * self::DAY );
			$out[] = array(
				'date'    => $date,
				'views'   => $index[ $date ]['views'] ?? 0,
				'orders'  => $index[ $date ]['orders'] ?? 0,
				'revenue' => round( $index[ $date ]['revenue'] ?? 0.0, 2 ),
			);
		}
		return $out;
	}

	/**
	 * Pivot per-object event totals into a "top offers" table.
	 *
	 * @param array $rows Rows of ['event'=>..,'object_id'=>int,'count'=>int,'sum'=>float].
	 * @param int   $limit Max rows per type.
	 * @return array<int,array{type:string,id:int,views:int,accepts:int,accept_rate:float|null,revenue:float}>
	 */
	public static function top_objects( array $rows, int $limit = 10 ): array {
		$map = array(
			'bump_view'      => array( 'bump', 'views' ),
			'bump_accept'    => array( 'bump', 'accepts' ),
			'bump_revenue'   => array( 'bump', 'revenue' ),
			'upsell_view'    => array( 'upsell', 'views' ),
			'upsell_accept'  => array( 'upsell', 'accepts' ),
			'upsell_revenue' => array( 'upsell', 'revenue' ),
		);
		$items = array();
		foreach ( $rows as $row ) {
			$event = (string) ( $row['event'] ?? '' );
			$id    = (int) ( $row['object_id'] ?? 0 );
			if ( ! isset( $map[ $event ] ) || $id <= 0 ) {
				continue;
			}
			list( $type, $field ) = $map[ $event ];
			$k                    = $type . ':' . $id;
			if ( ! isset( $items[ $k ] ) ) {
				$items[ $k ] = array(
					'type'        => $type,
					'id'          => $id,
					'views'       => 0,
					'accepts'     => 0,
					'accept_rate' => null,
					'revenue'     => 0.0,
				);
			}
			if ( 'revenue' === $field ) {
				$items[ $k ]['revenue'] += (float) ( $row['sum'] ?? 0 );
			} else {
				$items[ $k ][ $field ] += (int) ( $row['count'] ?? 0 );
			}
		}
		foreach ( $items as $k => $item ) {
			$items[ $k ]['accept_rate'] = self::rate( (float) $item['accepts'], (float) $item['views'] );
			$items[ $k ]['revenue']     = round( $item['revenue'], 2 );
		}
		$items = array_values( $items );
		usort(
			$items,
			static function ( $a, $b ) {
				if ( $a['revenue'] === $b['revenue'] ) {
					return $b['accepts'] <=> $a['accepts'];
				}
				return $b['revenue'] <=> $a['revenue'];
			}
		);
		return array_slice( $items, 0, max( 1, $limit ) );
	}
}
