<?php
/**
 * All SQL for the `{prefix}pagapress_events` table.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Analytics;

defined( 'ABSPATH' ) || exit;

final class Repository {

	/** Event names whose rows are unique per order (+ object). */
	const ORDER_UNIQUE = array( 'order_placed', 'bump_revenue', 'upsell_revenue', 'cart_recovered' );

	/** Events whose value depends on an order. When the order does not count, the row is parked under OFF . event. */
	const ORDER_MONEY = array( 'order_placed', 'bump_revenue', 'upsell_revenue', 'cart_recovered', 'next_coupon_redeemed', 'affiliate_conversion', 'promo_applied' );
	const OFF         = 'off_';

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'pagapress_events';
	}

	/** CREATE TABLE for dbDelta (two spaces after PRIMARY KEY are required by dbDelta). */
	public static function schema( string $prefix, string $collate ): string {
		return "CREATE TABLE {$prefix}pagapress_events (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
event varchar(40) NOT NULL DEFAULT '',
session varchar(64) NOT NULL DEFAULT '',
order_id bigint(20) unsigned NOT NULL DEFAULT 0,
object_id bigint(20) unsigned NOT NULL DEFAULT 0,
value decimal(19,4) NOT NULL DEFAULT 0,
meta longtext NULL,
created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
PRIMARY KEY  (id),
KEY event_created (event,created_at),
KEY order_id (order_id),
KEY session (session)
) {$collate};";
	}

	/**
	 * Insert a normalised row.
	 *
	 * @param string $event Event name.
	 * @param array  $row   Output of EventSanitizer::normalize().
	 * @param string $now   GMT datetime.
	 */
	public function insert( string $event, array $row, string $now ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table pagapress_events; write path, nothing cached.
		$ok = $wpdb->insert(
			self::table(),
			array(
				'event'      => $event,
				'session'    => $row['session'],
				'order_id'   => $row['order_id'],
				'object_id'  => $row['object_id'],
				'value'      => $row['value'],
				'meta'       => $row['meta'] ? wp_json_encode( $row['meta'] ) : null,
				'created_at' => $now,
			),
			array( '%s', '%s', '%d', '%d', '%f', '%s', '%s' )
		);
		return false !== $ok;
	}

	/**
	 * Whether a view event was already recorded for this session/object (and step) since $since.
	 */
	public function view_exists( string $event, string $session, int $object_id, string $discriminator, string $since ): bool {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table pagapress_events; de-duplication check must see rows written moments ago.
		$metas = $wpdb->get_col( $wpdb->prepare( 'SELECT meta FROM %i WHERE session = %s AND event = %s AND object_id = %d AND created_at >= %s LIMIT 50', $table, $session, $event, $object_id, $since ) );
		if ( ! $metas ) {
			return false;
		}
		if ( '' === $discriminator ) {
			return true;
		}
		foreach ( $metas as $meta ) {
			$decoded = $meta ? json_decode( $meta, true ) : array();
			if ( EventSanitizer::view_discriminator( is_array( $decoded ) ? $decoded : array() ) === $discriminator ) {
				return true;
			}
		}
		return false;
	}

	public function order_event_exists( string $event, int $order_id, int $object_id ): bool {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table pagapress_events; de-duplication check must see rows written moments ago.
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE order_id = %d AND event IN (%s, %s) AND object_id = %d LIMIT 1', $table, $order_id, $event, self::OFF . $event, $object_id ) );
	}

	/** Order-bound rows of one order, counted or parked. */
	public function order_rows( int $order_id ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table pagapress_events; must see rows written moments ago.
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, event, session, object_id, value, created_at FROM %i WHERE order_id = %d', self::table(), $order_id ), ARRAY_A );
	}

	public function update_row( int $id, string $event, float $value ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table pagapress_events; write path.
		$wpdb->update( self::table(), array( 'event' => $event, 'value' => $value ), array( 'id' => $id ), array( '%s', '%f' ), array( '%d' ) );
	}

	/**
	 * What must change so an order's rows match the order (pure).
	 *
	 * @param array            $rows   Output of order_rows().
	 * @param bool             $counts The order counts.
	 * @param float            $net    Order value after refunds.
	 * @param array<int,float> $bumps  Revenue per bump after refunds.
	 * @param float|null       $offer  Value of an accepted after-purchase offer; null = the same as $net.
	 * @return array{update:array<int,array{0:string,1:float}>,insert:array<int,array{object_id:int,value:float,session:string,created_at:string,event:string}>}
	 */
	public static function plan( array $rows, bool $counts, float $net, array $bumps, ?float $offer = null ): array {
		$update = array();
		$insert = array();
		$placed = null;
		$seen   = array();
		foreach ( $rows as $row ) {
			$event = (string) $row['event'];
			$base  = 0 === strpos( $event, self::OFF ) ? substr( $event, strlen( self::OFF ) ) : $event;
			if ( ! in_array( $base, self::ORDER_MONEY, true ) ) {
				continue;
			}
			$on    = $counts;
			$value = $net;
			if ( 'promo_applied' === $base ) {
				$value = (float) $row['value'];
			} elseif ( 'bump_revenue' === $base ) {
				$id          = (int) $row['object_id'];
				$seen[ $id ] = true;
				$on          = $on && isset( $bumps[ $id ] );
				$value       = $bumps[ $id ] ?? 0.0;
			} elseif ( 'upsell_revenue' === $base ) {
				$value = $offer ?? $net;
			} elseif ( 'order_placed' === $base ) {
				$placed = $row;
			}
			$name = $on ? $base : self::OFF . $base;
			if ( $name !== $event || abs( $value - (float) $row['value'] ) >= 0.00005 ) {
				$update[ (int) $row['id'] ] = array( $name, (float) $value );
			}
		}
		if ( $placed ) {
			foreach ( array_diff_key( $bumps, $seen ) as $id => $value ) {
				$insert[] = array(
					'event'      => $counts ? 'bump_revenue' : self::OFF . 'bump_revenue',
					'object_id'  => (int) $id,
					'value'      => (float) $value,
					'session'    => (string) $placed['session'],
					'created_at' => (string) $placed['created_at'],
				);
			}
		}
		return array(
			'update' => $update,
			'insert' => $insert,
		);
	}

	/**
	 * Per-event counts and sums.
	 *
	 * @return array [event => ['count'=>int,'sum'=>float]]
	 */
	public function totals( string $from, string $to ): array {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table pagapress_events; admin report aggregate.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT event, COUNT(*) AS c, COALESCE(SUM(value),0) AS s FROM %i WHERE created_at BETWEEN %s AND %s GROUP BY event', $table, $from, $to ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$out[ $row['event'] ] = array(
				'count' => (int) $row['c'],
				'sum'   => (float) $row['s'],
			);
		}
		return $out;
	}

	/**
	 * Funnel counts as distinct sessions per stage.
	 *
	 * @return array ['checkout_view'=>int,'shipping'=>int,'payment'=>int,'order_placed'=>int]
	 */
	public function funnel( string $from, string $to ): array {
		global $wpdb;
		$table = self::table();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table pagapress_events; admin report aggregate.
		$views    = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT session) FROM %i WHERE event = 'checkout_view' AND session <> '' AND created_at BETWEEN %s AND %s", $table, $from, $to ) );
		$shipping = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT session) FROM %i WHERE event = 'step_view' AND session <> '' AND meta LIKE %s AND created_at BETWEEN %s AND %s", $table, '%' . $wpdb->esc_like( '"step":"shipping"' ) . '%', $from, $to ) );
		$payment  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT session) FROM %i WHERE event = 'step_view' AND session <> '' AND meta LIKE %s AND created_at BETWEEN %s AND %s", $table, '%' . $wpdb->esc_like( '"step":"payment"' ) . '%', $from, $to ) );
		$orders   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT session) FROM %i WHERE event = 'order_placed' AND session <> '' AND created_at BETWEEN %s AND %s", $table, $from, $to ) );
		// phpcs:enable
		return array(
			'checkout_view' => $views,
			'shipping'      => $shipping,
			'payment'       => $payment,
			'order_placed'  => $orders,
		);
	}

	/**
	 * Daily counts for the chart, grouped by local day.
	 *
	 * @param \DateTimeZone $tz The shop's time zone.
	 * @return array Rows ['day','event','count','sum']; a day on which the clocks change can have two rows for one event.
	 */
	public function daily( string $from, string $to, \DateTimeZone $tz ): array {
		global $wpdb;
		$table = self::table();
		$out   = array();
		foreach ( self::parts( $from, $to, $tz ) as list( $start, $end, $offset ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table pagapress_events; admin report aggregate.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT DATE(DATE_ADD(created_at, INTERVAL %d SECOND)) AS day, event, COUNT(*) AS c, COALESCE(SUM(value),0) AS s FROM %i WHERE event IN ('checkout_view','order_placed') AND created_at BETWEEN %s AND %s GROUP BY day, event", $offset, $table, $start, $end ), ARRAY_A );
			foreach ( (array) $rows as $row ) {
				$out[] = array(
					'day'   => (string) $row['day'],
					'event' => (string) $row['event'],
					'count' => (int) $row['c'],
					'sum'   => (float) $row['s'],
				);
			}
		}
		return $out;
	}

	/**
	 * A period, cut where the clocks change (pure). MySQL often knows no time zones, so it gets the distance from UTC.
	 *
	 * @param string        $from GMT 'Y-m-d H:i:s'.
	 * @param string        $to   GMT 'Y-m-d H:i:s'.
	 * @param \DateTimeZone $tz   Time zone.
	 * @return array<int,array{0:string,1:string,2:int}> From, to and seconds ahead of UTC.
	 */
	public static function parts( string $from, string $to, \DateTimeZone $tz ): array {
		$start = (int) strtotime( $from . ' UTC' );
		$end   = (int) strtotime( $to . ' UTC' );
		$cuts  = array( $start );
		foreach ( (array) $tz->getTransitions( $start, $end ) as $change ) { // False for a plain "+02:00".
			if ( is_array( $change ) && $change['ts'] > $start && $change['ts'] <= $end ) {
				$cuts[] = (int) $change['ts'];
			}
		}
		$out = array();
		foreach ( $cuts as $i => $cut ) {
			$out[] = array(
				gmdate( 'Y-m-d H:i:s', $cut ),
				gmdate( 'Y-m-d H:i:s', isset( $cuts[ $i + 1 ] ) ? $cuts[ $i + 1 ] - 1 : $end ),
				$tz->getOffset( new \DateTimeImmutable( '@' . $cut ) ),
			);
		}
		return $out;
	}

	/**
	 * Per-object totals for bump/upsell events.
	 *
	 * @return array Rows ['event','object_id','count','sum'].
	 */
	public function objects( string $from, string $to ): array {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table pagapress_events; admin report aggregate.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT event, object_id, COUNT(*) AS c, COALESCE(SUM(value),0) AS s FROM %i WHERE event IN ('bump_view','bump_accept','bump_revenue','upsell_view','upsell_accept','upsell_revenue') AND object_id > 0 AND created_at BETWEEN %s AND %s GROUP BY event, object_id", $table, $from, $to ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$out[] = array(
				'event'     => (string) $row['event'],
				'object_id' => (int) $row['object_id'],
				'count'     => (int) $row['c'],
				'sum'       => (float) $row['s'],
			);
		}
		return $out;
	}

	/**
	 * Delete rows older than $before in batches.
	 *
	 * @return int Rows deleted.
	 */
	public function purge( string $before, int $batch = 5000, int $max_batches = 20 ): int {
		global $wpdb;
		$table   = self::table();
		$deleted = 0;
		for ( $i = 0; $i < $max_batches; $i++ ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table pagapress_events; batched retention purge.
			$n = (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_at < %s LIMIT %d', $table, $before, $batch ) );
			$deleted += $n;
			if ( $n < $batch ) {
				break;
			}
		}
		return $deleted;
	}
}
