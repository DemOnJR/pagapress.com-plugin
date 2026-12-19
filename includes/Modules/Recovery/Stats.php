<?php
/**
 * Honest recovery statistics, measured from real orders stored on the cart rows.
 *
 * - Abandoned: carts that reached "abandoned" in the period (anonymous + blocked never count).
 * - Recovered: orders placed after a recovery-link click within the attribution window.
 * - Dates are site-timezone days; every figure belongs to the carts abandoned in the range.
 * - Holdout uplift: purchase rate of mailed carts minus purchase rate of the control group.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Recovery;

defined( 'ABSPATH' ) || exit;

final class Stats {

	/** @var Services */
	private $s;

	public function __construct( Services $s ) {
		$this->s = $s;
	}

	/**
	 * GMT bounds for a range of local (site timezone) days, so admin stats match the dates the merchant sees.
	 *
	 * @param string        $from Y-m-d, inclusive, site timezone.
	 * @param string        $to   Y-m-d, inclusive, site timezone.
	 * @param \DateTimeZone $tz   Site timezone.
	 * @return string[] [from_gmt, to_gmt] as Y-m-d H:i:s.
	 */
	public static function day_bounds_gmt( string $from, string $to, \DateTimeZone $tz ): array {
		$utc = new \DateTimeZone( 'UTC' );
		$a   = new \DateTimeImmutable( $from . ' 00:00:00', $tz );
		$b   = new \DateTimeImmutable( $to . ' 23:59:59', $tz );
		return array( $a->setTimezone( $utc )->format( 'Y-m-d H:i:s' ), $b->setTimezone( $utc )->format( 'Y-m-d H:i:s' ) );
	}

	/** Site timezone, or UTC outside WordPress. */
	public static function site_tz(): \DateTimeZone {
		return function_exists( 'wp_timezone' ) ? wp_timezone() : new \DateTimeZone( 'UTC' );
	}

	/**
	 * Derive the report figures from raw counts (pure, unit-tested).
	 *
	 * Treatment group = eligible carts outside the holdout (intent to treat: they would be emailed whether or not
	 * an email went out before they bought). Ineligible carts are never in either group, so the uplift compares like
	 * with like. The recovery rate is measured on carts that were actually emailed.
	 *
	 * @param array $row Raw counts.
	 */
	public static function derive( array $row ): array {
		$i = static function ( $k ) use ( $row ) {
			return (int) ( $row[ $k ] ?? 0 );
		};
		$recovered = $i( 'recovered' );
		$revenue   = (float) ( $row['revenue'] ?? 0 );
		$emailed   = $i( 'emailed' );
		$sent      = $i( 'emails_sent' );
		$t_total   = $i( 't_total' );
		$h_total   = $i( 'h_total' );
		$t_rate    = $t_total ? $i( 't_bought' ) / $t_total : 0.0;
		$h_rate    = $h_total ? $i( 'h_bought' ) / $h_total : 0.0;
		return array(
			'abandoned'         => $i( 'abandoned' ),
			'recovered'         => $recovered,
			'lost'              => $i( 'lost' ),
			'emailed'           => $emailed,
			'rate'              => $emailed ? $recovered / $emailed : 0.0,
			'revenue'           => $revenue,
			'emails_sent'       => $sent,
			'clicks'            => $i( 'clicks' ),
			'revenue_per_email' => $sent ? $revenue / $sent : 0.0,
			'discount_cost'     => (float) ( $row['discount'] ?? 0 ),
			'treatment_rate'    => $t_rate,
			'holdout_rate'      => $h_rate,
			'holdout_size'      => $h_total,
			'uplift'            => ( $h_total >= 10 && $t_total > 0 ) ? $t_rate - $h_rate : null,
		);
	}

	/**
	 * Figures for carts abandoned between two local days. Every number (emails, clicks, revenue) belongs to
	 * that same group of carts, so revenue per email and the rates are consistent.
	 *
	 * @param string $from Y-m-d (inclusive, site timezone).
	 * @param string $to   Y-m-d (inclusive, site timezone).
	 */
	public function summary( string $from, string $to ): array {
		global $wpdb;
		$carts         = $this->s->repo()->carts_table();
		$msgs          = $this->s->repo()->messages_table();
		list( $a, $b ) = self::day_bounds_gmt( $from, $to, self::site_tz() );
		$inel          = '%"ineligible"%';

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table pagapress_carts; admin report, must be live.
			$wpdb->prepare(
				"SELECT
					COUNT(*) AS abandoned,
					SUM(c.status = 'recovered') AS recovered,
					SUM(CASE WHEN c.status = 'recovered' THEN c.order_total ELSE 0 END) AS revenue,
					SUM(CASE WHEN c.status IN ('recovered','converted') THEN c.discount_cost ELSE 0 END) AS discount,
					SUM(c.holdout = 0 AND (c.meta IS NULL OR c.meta NOT LIKE %s) AND c.status IN ('recovered','converted')) AS t_bought,
					SUM(c.holdout = 0 AND (c.meta IS NULL OR c.meta NOT LIKE %s)) AS t_total,
					SUM(c.holdout = 1 AND c.status IN ('recovered','converted')) AS h_bought,
					SUM(c.holdout = 1) AS h_total,
					SUM(c.status = 'lost') AS lost,
					SUM(EXISTS (SELECT 1 FROM %i m WHERE m.cart_id = c.id AND m.channel = 'email' AND m.status IN ('sent','clicked','opened'))) AS emailed
				FROM %i c
				WHERE c.abandoned_at_gmt BETWEEN %s AND %s AND c.status NOT IN ('anonymous','blocked')",
				$inel,
				$inel,
				$msgs,
				$carts,
				$a,
				$b
			),
			ARRAY_A
		);
		$row = is_array( $row ) ? $row : array();
		$m   = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom tables; admin report, must be live.
			$wpdb->prepare(
				"SELECT
					SUM(m.channel = 'email' AND m.status IN ('sent','clicked','opened')) AS emails_sent,
					SUM(m.clicked_gmt IS NOT NULL) AS clicks
				FROM %i m INNER JOIN %i c ON c.id = m.cart_id
				WHERE c.abandoned_at_gmt BETWEEN %s AND %s AND c.status NOT IN ('anonymous','blocked')",
				$msgs,
				$carts,
				$a,
				$b
			),
			ARRAY_A
		);
		return self::derive( array_merge( $row, is_array( $m ) ? $m : array() ) );
	}
}
