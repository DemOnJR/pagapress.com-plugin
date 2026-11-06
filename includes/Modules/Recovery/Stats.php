<?php
/**
 * Honest recovery statistics, measured from real orders stored on the cart rows.
 *
 * - Abandoned: carts that reached "abandoned" in the period (anonymous + blocked never count).
 * - Recovered: orders placed after a recovery-link click within the attribution window.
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
	 * @param string $from Y-m-d (inclusive, UTC).
	 * @param string $to   Y-m-d (inclusive, UTC).
	 */
	public function summary( string $from, string $to ): array {
		global $wpdb;
		$carts = $this->s->repo()->carts_table();
		$msgs  = $this->s->repo()->messages_table();
		$a     = $from . ' 00:00:00';
		$b     = $to . ' 23:59:59';

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table pagapress_carts; admin report, must be live.
			$wpdb->prepare(
				"SELECT
					COUNT(*) AS abandoned,
					SUM(status = 'recovered') AS recovered,
					SUM(CASE WHEN status = 'recovered' THEN order_total ELSE 0 END) AS revenue,
					SUM(CASE WHEN status = 'recovered' THEN discount_cost ELSE 0 END) AS discount,
					SUM(holdout = 0 AND status IN ('recovered','converted')) AS t_bought,
					SUM(holdout = 0) AS t_total,
					SUM(holdout = 1 AND status IN ('recovered','converted')) AS h_bought,
					SUM(holdout = 1) AS h_total,
					SUM(status = 'lost') AS lost
				FROM %i
				WHERE abandoned_at_gmt BETWEEN %s AND %s AND status NOT IN ('anonymous','blocked')",
				$carts,
				$a,
				$b
			),
			ARRAY_A
		);
		$sent = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE channel = 'email' AND status IN ('sent','clicked','opened') AND sent_gmt BETWEEN %s AND %s", $msgs, $a, $b ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table pagapress_cart_messages; admin report, must be live.
		$clicks = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE clicked_gmt BETWEEN %s AND %s', $msgs, $a, $b ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table pagapress_cart_messages; admin report, must be live.

		$abandoned = (int) ( $row['abandoned'] ?? 0 );
		$recovered = (int) ( $row['recovered'] ?? 0 );
		$revenue   = (float) ( $row['revenue'] ?? 0 );
		$t_total   = (int) ( $row['t_total'] ?? 0 );
		$h_total   = (int) ( $row['h_total'] ?? 0 );
		$t_rate    = $t_total ? (int) $row['t_bought'] / $t_total : 0.0;
		$h_rate    = $h_total ? (int) $row['h_bought'] / $h_total : 0.0;

		return array(
			'abandoned'        => $abandoned,
			'recovered'        => $recovered,
			'lost'             => (int) ( $row['lost'] ?? 0 ),
			// Holdout carts cannot be recovered by design, so the rate is measured on the mailed group.
			'rate'             => $t_total ? $recovered / $t_total : 0.0,
			'revenue'          => $revenue,
			'emails_sent'      => $sent,
			'clicks'           => $clicks,
			'revenue_per_email' => $sent ? $revenue / $sent : 0.0,
			'discount_cost'    => (float) ( $row['discount'] ?? 0 ),
			'treatment_rate'   => $t_rate,
			'holdout_rate'     => $h_rate,
			'holdout_size'     => $h_total,
			'uplift'           => $h_total >= 10 ? $t_rate - $h_rate : null,
		);
	}
}
