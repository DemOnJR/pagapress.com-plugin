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
		$main          = \PagaPress\Admin\ToolStats::main_currency(); // Amounts in another currency are not added.

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table pagapress_carts; admin report, must be live.
			$wpdb->prepare(
				"SELECT
					COUNT(*) AS abandoned,
					SUM(c.status = 'recovered' AND c.order_counts = 1) AS recovered,
					SUM(CASE WHEN c.status = 'recovered' AND c.order_counts = 1 AND c.currency IN ('', %s) THEN c.order_total ELSE 0 END) AS revenue,
					SUM(CASE WHEN c.status IN ('recovered','converted') AND c.order_counts = 1 AND c.currency IN ('', %s) THEN c.discount_cost ELSE 0 END) AS discount,
					SUM(c.holdout = 0 AND (c.meta IS NULL OR c.meta NOT LIKE %s) AND c.status IN ('recovered','converted') AND c.order_counts = 1) AS t_bought,
					SUM(c.holdout = 0 AND (c.meta IS NULL OR c.meta NOT LIKE %s)) AS t_total,
					SUM(c.holdout = 1 AND c.status IN ('recovered','converted') AND c.order_counts = 1) AS h_bought,
					SUM(c.holdout = 1) AS h_total,
					SUM(c.status = 'lost') AS lost,
					SUM(EXISTS (SELECT 1 FROM %i m WHERE m.cart_id = c.id AND m.channel = 'email' AND m.status IN ('sent','clicked','opened'))) AS emailed
				FROM %i c
				WHERE c.abandoned_at_gmt BETWEEN %s AND %s AND c.status NOT IN ('anonymous','blocked')",
				$main,
				$main,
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

	// ---- Overview tab ------------------------------------------------------------------------------------------

	/**
	 * Results per email step (pure).
	 *
	 * @param array $msg_rows Rows of [step, sent, clicks, failed].
	 * @param array $rec_rows Rows of [step, recovered, revenue]: recovered carts credited to the last email clicked.
	 * @param array $steps    Normalized sequence steps (for subjects and on/off).
	 * @return array<int,array{step:int,subject:string,enabled:bool,sent:int,clicks:int,failed:int,click_rate:?float,recovered:int,revenue:float,recovery_rate:?float}>
	 */
	public static function steps_table( array $msg_rows, array $rec_rows, array $steps ): array {
		$by = array();
		foreach ( $msg_rows as $r ) {
			$by[ (int) $r['step'] ] = $r;
		}
		$rec = array();
		foreach ( $rec_rows as $r ) {
			$rec[ (int) $r['step'] ] = $r;
		}
		$out = array();
		foreach ( array_values( $steps ) as $i => $step ) {
			$n    = $i + 1;
			$sent = (int) ( $by[ $n ]['sent'] ?? 0 );
			if ( empty( $step['enabled'] ) && 0 === $sent && ! isset( $rec[ $n ] ) ) {
				continue;
			}
			$clicks    = (int) ( $by[ $n ]['clicks'] ?? 0 );
			$recovered = (int) ( $rec[ $n ]['recovered'] ?? 0 );
			$out[]     = array(
				'step'          => $n,
				'subject'       => (string) ( $step['subject'] ?? '' ),
				'enabled'       => ! empty( $step['enabled'] ),
				'sent'          => $sent,
				'clicks'        => $clicks,
				'failed'        => (int) ( $by[ $n ]['failed'] ?? 0 ),
				'click_rate'    => $sent ? round( $clicks / $sent * 100, 1 ) : null,
				'recovered'     => $recovered,
				'revenue'       => round( (float) ( $rec[ $n ]['revenue'] ?? 0 ), 2 ),
				'recovery_rate' => $sent ? round( $recovered / $sent * 100, 1 ) : null,
			);
		}
		return $out;
	}

	/**
	 * Most abandoned products (pure).
	 *
	 * @param array $carts Rows of ['items' => stored cart_contents, 'status' => cart status].
	 * @param int   $limit Rows to keep.
	 * @return array<int,array{product_id:int,name:string,carts:int,quantity:float,value:float,recovered:int}>
	 */
	public static function top_products( array $carts, int $limit = 5 ): array {
		$out = array();
		foreach ( $carts as $cart ) {
			$seen = array();
			foreach ( (array) ( $cart['items'] ?? array() ) as $item ) {
				$id = (int) ( $item['product_id'] ?? 0 );
				if ( $id <= 0 ) {
					continue;
				}
				if ( ! isset( $out[ $id ] ) ) {
					$out[ $id ] = array(
						'product_id' => $id,
						'name'       => (string) ( $item['name'] ?? '#' . $id ),
						'carts'      => 0,
						'quantity'   => 0.0,
						'value'      => 0.0,
						'recovered'  => 0,
					);
				}
				$out[ $id ]['quantity'] += (float) ( $item['quantity'] ?? 0 );
				$out[ $id ]['value']    += (float) ( $item['line_total'] ?? 0 ) + (float) ( $item['line_tax'] ?? 0 );
				if ( ! isset( $seen[ $id ] ) ) {
					$seen[ $id ] = true;
					++$out[ $id ]['carts'];
					if ( 'recovered' === ( $cart['status'] ?? '' ) ) {
						++$out[ $id ]['recovered'];
					}
				}
			}
		}
		usort(
			$out,
			static function ( $a, $b ) {
				return array( $b['carts'], $b['value'] ) <=> array( $a['carts'], $a['value'] );
			}
		);
		foreach ( $out as &$row ) {
			$row['value'] = round( $row['value'], 2 );
		}
		unset( $row );
		return array_slice( $out, 0, max( 1, $limit ) );
	}

	/** Labels for the reasons a cart got no email, or an email was not sent. */
	public static function reason_labels(): array {
		return array(
			'no_contact'                 => __( 'No email address or phone captured', 'paga' ),
			'empty_cart'                 => __( 'Cart was empty', 'paga' ),
			'below_min_total'            => __( 'Cart total below your minimum', 'paga' ),
			'excluded_role'              => __( 'Customer role excluded', 'paga' ),
			'excluded_product'           => __( 'Contains an excluded product', 'paga' ),
			'excluded_category'          => __( 'Contains an excluded category', 'paga' ),
			'not_in_included_categories' => __( 'No product from the included categories', 'paga' ),
			'holdout'                    => __( 'In the control group (on purpose, to measure what reminders bring)', 'paga' ),
			'converted'                  => __( 'Bought before the email was due', 'paga' ),
			'unsubscribed'               => __( 'Unsubscribed', 'paga' ),
			'not_eligible'               => __( 'No longer eligible when the email was due', 'paga' ),
			'suppressed'                 => __( 'Address is on the do-not-email list', 'paga' ),
			'sms_stopped'                => __( 'Answered STOP to a text message', 'paga' ),
			'no_consent'                 => __( 'No marketing consent', 'paga' ),
			'no_email'                   => __( 'No email address', 'paga' ),
			'ordered'                    => __( 'Already ordered', 'paga' ),
			'recent_order'               => __( 'Ordered recently', 'paga' ),
			'status'                     => __( 'Cart no longer abandoned', 'paga' ),
			'too_late'                   => __( 'Reminders were off or late for more than two days', 'paga' ),
			'filtered'                   => __( 'Stopped by a custom filter', 'paga' ),
		);
	}

	/**
	 * Why carts got no email (pure): ineligible carts, holdout carts and skipped messages, most common first.
	 *
	 * @param array $ineligible Reason codes of ineligible carts (one per cart).
	 * @param int   $holdout    Carts in the holdout group.
	 * @param array $skipped    [error code => count] of skipped messages.
	 * @return array<int,array{code:string,label:string,count:int,kind:string}>
	 */
	public static function reasons( array $ineligible, int $holdout, array $skipped ): array {
		$labels = self::reason_labels();
		$rows   = array();
		foreach ( array_count_values( array_map( 'strval', $ineligible ) ) as $code => $n ) {
			$rows[] = array( 'code' => $code, 'label' => $labels[ $code ] ?? $code, 'count' => (int) $n, 'kind' => 'cart' );
		}
		if ( $holdout > 0 ) {
			$rows[] = array( 'code' => 'holdout', 'label' => $labels['holdout'], 'count' => $holdout, 'kind' => 'cart' );
		}
		foreach ( $skipped as $code => $n ) {
			$code   = '' === (string) $code ? 'not_eligible' : (string) $code;
			$rows[] = array( 'code' => $code, 'label' => $labels[ $code ] ?? $code, 'count' => (int) $n, 'kind' => 'email' );
		}
		usort(
			$rows,
			static function ( $a, $b ) {
				return $b['count'] <=> $a['count'];
			}
		);
		return $rows;
	}

	/** Raw per-step rows for carts abandoned between two local days. */
	public function step_rows( string $from, string $to ): array {
		global $wpdb;
		$carts         = $this->s->repo()->carts_table();
		$msgs          = $this->s->repo()->messages_table();
		list( $a, $b ) = self::day_bounds_gmt( $from, $to, self::site_tz() );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom tables; admin report, must be live.
		$sent = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT m.step,
					SUM(m.status IN ('sent','clicked','opened')) AS sent,
					SUM(m.clicked_gmt IS NOT NULL) AS clicks,
					SUM(m.status = 'failed') AS failed
				FROM %i m INNER JOIN %i c ON c.id = m.cart_id
				WHERE m.channel = 'email' AND c.abandoned_at_gmt BETWEEN %s AND %s AND c.status NOT IN ('anonymous','blocked')
				GROUP BY m.step",
				$msgs,
				$carts,
				$a,
				$b
			),
			ARRAY_A
		);
		$rec = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT x.step, COUNT(*) AS recovered, SUM(IF(c.currency IN ('', %s), c.order_total, 0)) AS revenue
				FROM %i c INNER JOIN (SELECT cart_id, MAX(step) AS step FROM %i WHERE clicked_gmt IS NOT NULL GROUP BY cart_id) x ON x.cart_id = c.id
				WHERE c.status = 'recovered' AND c.order_counts = 1 AND c.abandoned_at_gmt BETWEEN %s AND %s
				GROUP BY x.step",
				\PagaPress\Admin\ToolStats::main_currency(),
				$carts,
				$msgs,
				$a,
				$b
			),
			ARRAY_A
		);
		// phpcs:enable
		return array( (array) $sent, (array) $rec );
	}

	/** Carts abandoned between two local days: items, status, ineligible reason, holdout. Read in parts, and only what the reports use. */
	public function cart_rows( string $from, string $to ): array {
		global $wpdb;
		list( $a, $b ) = self::day_bounds_gmt( $from, $to, self::site_tz() );
		$out  = array();
		$last = PHP_INT_MAX;
		$keep = array_flip( array( 'product_id', 'name', 'quantity', 'line_total', 'line_tax' ) );
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table pagapress_carts; admin report.
			$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, cart_contents, CASE WHEN status = 'recovered' AND order_counts = 0 THEN 'unpaid' ELSE status END AS status, meta, holdout FROM %i WHERE abandoned_at_gmt BETWEEN %s AND %s AND status NOT IN ('anonymous','blocked') AND id < %d ORDER BY id DESC LIMIT 1000", $this->s->repo()->carts_table(), $a, $b, $last ), ARRAY_A );
			foreach ( $rows as $r ) {
				$last  = (int) $r['id'];
				$items = json_decode( (string) $r['cart_contents'], true );
				$meta  = json_decode( (string) $r['meta'], true );
				$out[] = array(
					'items'      => array_map( static function ( $item ) use ( $keep ) { return array_intersect_key( (array) $item, $keep ); }, is_array( $items ) ? $items : array() ),
					'status'     => (string) $r['status'],
					'ineligible' => is_array( $meta ) && ! empty( $meta['ineligible'] ) ? (string) $meta['ineligible'] : '',
					'holdout'    => (int) $r['holdout'],
				);
			}
		} while ( count( $rows ) >= 1000 );
		return $out;
	}

	/** Skipped emails by reason, for carts abandoned between two local days. */
	public function skipped_rows( string $from, string $to ): array {
		global $wpdb;
		list( $a, $b ) = self::day_bounds_gmt( $from, $to, self::site_tz() );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom tables; admin report.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT COALESCE(m.error,'') AS reason, COUNT(*) AS n FROM %i m INNER JOIN %i c ON c.id = m.cart_id WHERE m.status = 'skipped' AND m.channel = 'email' AND c.abandoned_at_gmt BETWEEN %s AND %s GROUP BY reason", $this->s->repo()->messages_table(), $this->s->repo()->carts_table(), $a, $b ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[ (string) $r['reason'] ] = (int) $r['n'];
		}
		return $out;
	}
}
