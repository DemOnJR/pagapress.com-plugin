<?php
/**
 * Capacity bookings table `{prefix}pagapress_delivery_bookings` (one row per order).
 *
 * Status: 'reserved' counts against capacity; 'released' does not (cancelled / refunded / failed / trashed).
 * Race safety: callers wrap "count + insert" in lock() / unlock() (MySQL GET_LOCK per date and location).
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Delivery;

defined( 'ABSPATH' ) || exit;

final class Bookings {

	const RESERVED = 'reserved';
	const RELEASED = 'released';

	/** @var string[] Lock names held by this request. */
	private static $locks = array();

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'pagapress_delivery_bookings';
	}

	public static function schema( string $prefix, string $collate ): string {
		return "CREATE TABLE {$prefix}pagapress_delivery_bookings (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  order_id bigint(20) unsigned NOT NULL,
  type varchar(10) NOT NULL DEFAULT 'delivery',
  location_id varchar(40) NOT NULL DEFAULT '',
  date date NOT NULL,
  slot_id varchar(40) NOT NULL DEFAULT '',
  status varchar(20) NOT NULL DEFAULT 'reserved',
  created datetime NOT NULL,
  updated datetime NULL DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY order_id (order_id),
  KEY capacity (type,location_id,date,status,slot_id)
) {$collate};";
	}

	/**
	 * Reserved counts in a date range: [ 'Y-m-d|slot_id' => n ].
	 *
	 * @param string $type          'delivery' | 'pickup'.
	 * @param string $location_id   Location id ('' for delivery).
	 * @param string $from          Y-m-d.
	 * @param string $to            Y-m-d.
	 * @param int    $exclude_order Order id to ignore (the order being placed / resumed).
	 */
	public static function counts( string $type, string $location_id, string $from, string $to, int $exclude_order = 0 ): array {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table pagapress_delivery_bookings; live capacity must never be cached.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT date, slot_id, COUNT(*) AS n FROM %i WHERE type = %s AND location_id = %s AND status = %s AND date BETWEEN %s AND %s AND order_id <> %d GROUP BY date, slot_id',
				$table,
				$type,
				$location_id,
				self::RESERVED,
				$from,
				$to,
				$exclude_order
			),
			ARRAY_A
		);
		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[ $row['date'] . '|' . $row['slot_id'] ] = (int) $row['n'];
		}
		return $out;
	}

	public static function get( int $order_id ): ?array {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table pagapress_delivery_bookings; booking state must be read live (capacity, status transitions).
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE order_id = %d', $table, $order_id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Insert or replace the booking of an order (status reserved).
	 *
	 * @param int   $order_id Order id.
	 * @param array $choice   ['type','location_id','date','slot_id'].
	 */
	public static function reserve( int $order_id, array $choice ): bool {
		global $wpdb;
		$table = self::table();
		$now   = gmdate( 'Y-m-d H:i:s' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table pagapress_delivery_bookings; atomic upsert, nothing is cached.
		$ok = $wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (order_id, type, location_id, date, slot_id, status, created, updated) VALUES (%d, %s, %s, %s, %s, %s, %s, %s)
				ON DUPLICATE KEY UPDATE type = VALUES(type), location_id = VALUES(location_id), date = VALUES(date), slot_id = VALUES(slot_id), status = VALUES(status), updated = VALUES(updated)',
				$table,
				$order_id,
				(string) ( $choice['type'] ?? 'delivery' ),
				(string) ( $choice['location_id'] ?? '' ),
				(string) $choice['date'],
				(string) ( $choice['slot_id'] ?? '' ),
				self::RESERVED,
				$now,
				$now
			)
		);
		return false !== $ok;
	}

	/** Set the status of an existing booking. Returns true when a row changed. */
	public static function set_status( int $order_id, string $status ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$changed = $wpdb->update(
			self::table(),
			array(
				'status'  => $status,
				'updated' => gmdate( 'Y-m-d H:i:s' ),
			),
			array( 'order_id' => $order_id ),
			array( '%s', '%s' ),
			array( '%d' )
		);
		return (bool) $changed;
	}

	public static function delete( int $order_id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( self::table(), array( 'order_id' => $order_id ), array( '%d' ) );
	}

	/**
	 * Reserved bookings in a range (for the schedule screen).
	 *
	 * @return array[] rows ordered by date, slot.
	 */
	public static function in_range( string $from, string $to ): array {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table pagapress_delivery_bookings; admin schedule screen, must reflect live bookings.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT order_id, type, location_id, date, slot_id FROM %i WHERE status = %s AND date BETWEEN %s AND %s ORDER BY date, slot_id, order_id LIMIT 5000',
				$table,
				self::RESERVED,
				$from,
				$to
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Serialize concurrent checkouts for one date + location (named MySQL lock, released at unlock() or
	 * automatically when the DB connection closes).
	 */
	public static function lock( string $type, string $location_id, string $date, int $timeout = 8 ): bool {
		global $wpdb;
		$name = 'pagapress_dl_' . md5( $wpdb->prefix . '|' . $type . '|' . $location_id . '|' . $date );
		if ( isset( self::$locks[ $name ] ) ) {
			return true;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$got = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, $timeout ) );
		if ( 1 === $got ) {
			self::$locks[ $name ] = true;
			return true;
		}
		return false;
	}

	public static function unlock_all(): void {
		global $wpdb;
		foreach ( array_keys( self::$locks ) as $name ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		}
		self::$locks = array();
	}
}
