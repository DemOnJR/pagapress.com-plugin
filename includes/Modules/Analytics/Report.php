<?php
/**
 * Assembles the dashboard / REST summary from the Repository (SQL) and Metrics (math).
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Analytics;

use PagaPress\Admin\ToolStats;

defined( 'ABSPATH' ) || exit;

final class Report {

	/** @var Repository */
	private $repo;

	public function __construct( Repository $repo ) {
		$this->repo = $repo;
	}

	/**
	 * Full summary for a range.
	 *
	 * @param int $days 7|30|90.
	 */
	public function summary( int $days ): array {
		$days   = Metrics::sanitize_days( $days );
		$cache  = 'pagapress_analytics_summary_' . $days;
		$cached = wp_cache_get( $cache, 'pagapress' );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$range = ToolStats::range( $days, time(), wp_timezone() );

		$current  = $this->repo->totals( $range['from'], $range['to'] );
		$previous = $this->repo->totals( $range['prev_from'], $range['prev_to'] );
		$funnel   = Metrics::funnel( $this->repo->funnel( $range['from'], $range['to'] ) );
		$daily    = Metrics::daily_series( $this->repo->daily( $range['from'], $range['to'], wp_timezone() ), $range['start_date'], $days );
		$top      = Metrics::top_objects( $this->repo->objects( $range['from'], $range['to'] ), (int) apply_filters( 'pagapress_analytics_top_limit', 10 ) );

		foreach ( $top as $i => $row ) {
			$title = get_the_title( $row['id'] );
			/* translators: %d: number of something that no longer exists */
			$top[ $i ]['name'] = $title ? $title : sprintf( __( 'Deleted (#%d)', 'paga' ), $row['id'] );
		}

		$summary = array(
			'days'     => $days,
			'range'    => $range,
			'currency' => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '',
			'kpis'     => Metrics::kpis( $current, $previous ),
			'funnel'   => $funnel,
			'daily'    => $daily,
			'top'      => $top,
		);
		$summary = (array) apply_filters( 'pagapress_analytics_summary', $summary, $days );
		wp_cache_set( $cache, $summary, 'pagapress', 5 * MINUTE_IN_SECONDS );
		return $summary;
	}
}
