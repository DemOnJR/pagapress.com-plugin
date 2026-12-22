<?php
/**
 * Pure helpers for the admin schedule: month grid, day totals, pick list, CSV and the "method and time" value of
 * the order-screen editor. No WordPress calls.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Delivery;

defined( 'ABSPATH' ) || exit;

final class Schedule {

	/** A valid 'Y-m' month, or the fallback when the value is not one. */
	public static function month( $value, string $fallback ): string {
		if ( is_string( $value ) && preg_match( '/^(\d{4})-(\d{2})$/', $value, $m ) && (int) $m[2] >= 1 && (int) $m[2] <= 12 && (int) $m[1] >= 2000 && (int) $m[1] <= 2100 ) {
			return $value;
		}
		return $fallback;
	}

	/** The month N months before or after. */
	public static function shift( string $month, int $delta ): string {
		$y = (int) substr( $month, 0, 4 );
		$m = (int) substr( $month, 5, 2 ) - 1 + $delta;
		$y += (int) floor( $m / 12 );
		$m  = ( ( $m % 12 ) + 12 ) % 12;
		return sprintf( '%04d-%02d', $y, $m + 1 );
	}

	/** First and last day of a month: ['Y-m-d', 'Y-m-d']. */
	public static function bounds( string $month ): array {
		$y = (int) substr( $month, 0, 4 );
		$m = (int) substr( $month, 5, 2 );
		return array( sprintf( '%04d-%02d-01', $y, $m ), sprintf( '%04d-%02d-%02d', $y, $m, (int) gmdate( 't', gmmktime( 0, 0, 0, $m, 1, $y ) ) ) );
	}

	/**
	 * Weeks of a month as rows of seven cells, padded with the neighbouring months' days.
	 *
	 * @param string $month      'Y-m'.
	 * @param int    $week_start 0 (Sunday) – 6 (Saturday), as in WordPress' start_of_week.
	 * @return array[] [ [ ['date' => 'Y-m-d', 'in_month' => bool, 'weekday' => 1-7], … ×7 ], … ]
	 */
	public static function grid( string $month, int $week_start = 1 ): array {
		list( $first, $last ) = self::bounds( $month );
		$week_start           = ( ( $week_start % 7 ) + 7 ) % 7;
		$ts                   = strtotime( $first . ' 12:00:00 UTC' );
		$end                  = strtotime( $last . ' 12:00:00 UTC' );
		$ts                  -= ( ( (int) gmdate( 'w', $ts ) - $week_start + 7 ) % 7 ) * 86400;
		$weeks                = array();
		while ( $ts <= $end ) {
			$week = array();
			for ( $i = 0; $i < 7; $i++ ) {
				$date   = gmdate( 'Y-m-d', $ts );
				$week[] = array(
					'date'     => $date,
					'in_month' => substr( $date, 0, 7 ) === $month,
					'weekday'  => (int) gmdate( 'N', $ts ),
				);
				$ts    += 86400;
			}
			$weeks[] = $week;
		}
		return $weeks;
	}

	/**
	 * Bookings per day and type.
	 *
	 * @param array[] $rows Booking rows with `date` and `type`.
	 * @return array [ 'Y-m-d' => ['delivery' => n, 'pickup' => n] ]
	 */
	public static function day_totals( array $rows ): array {
		$out = array();
		foreach ( $rows as $r ) {
			$date = (string) ( $r['date'] ?? '' );
			if ( '' === $date ) {
				continue;
			}
			if ( ! isset( $out[ $date ] ) ) {
				$out[ $date ] = array(
					'delivery' => 0,
					'pickup'   => 0,
				);
			}
			++$out[ $date ][ 'pickup' === ( $r['type'] ?? '' ) ? 'pickup' : 'delivery' ];
		}
		return $out;
	}

	/**
	 * Products to prepare: the same product (by id, else by name) is added up, sorted by name.
	 *
	 * @param array[] $lines [ ['id' => int|string, 'name' => string, 'sku' => string, 'qty' => float], … ]
	 * @return array[] [ ['name', 'sku', 'qty'], … ]
	 */
	public static function pick_list( array $lines ): array {
		$out = array();
		foreach ( $lines as $l ) {
			$name = trim( (string) ( $l['name'] ?? '' ) );
			$qty  = (float) ( $l['qty'] ?? 0 );
			if ( '' === $name || $qty <= 0 ) {
				continue;
			}
			$key = ! empty( $l['id'] ) ? 'id:' . $l['id'] : 'n:' . strtolower( $name );
			if ( ! isset( $out[ $key ] ) ) {
				$out[ $key ] = array(
					'name' => $name,
					'sku'  => (string) ( $l['sku'] ?? '' ),
					'qty'  => 0.0,
				);
			}
			$out[ $key ]['qty'] += $qty;
		}
		$out = array_values( $out );
		usort(
			$out,
			static function ( $a, $b ) {
				return strcasecmp( $a['name'], $b['name'] );
			}
		);
		return $out;
	}

	/**
	 * CSV text. Cells that a spreadsheet would run as a formula get a leading apostrophe.
	 *
	 * @param array[] $rows Rows of scalar cells (the first row is the header).
	 */
	public static function csv( array $rows ): string {
		$out = '';
		foreach ( $rows as $row ) {
			$cells = array();
			foreach ( (array) $row as $cell ) {
				$cell = str_replace( array( "\r\n", "\r", "\n" ), ' ', (string) $cell );
				if ( '' !== $cell && false !== strpos( "=+-@\t", $cell[0] ) && ! is_numeric( $cell ) ) {
					$cell = "'" . $cell;
				}
				$cells[] = '"' . str_replace( '"', '""', $cell ) . '"';
			}
			$out .= implode( ',', $cells ) . "\r\n";
		}
		return $out;
	}

	/** Value of one "method and time" option on the order screen: 'delivery|am', 'pickup:shop-1|', … */
	public static function target_value( string $type, string $location_id, string $slot_id ): string {
		return ( 'pickup' === $type ? 'pickup:' . $location_id : 'delivery' ) . '|' . $slot_id;
	}

	/**
	 * Read a "method and time" value back.
	 *
	 * @return array|null ['type' => delivery|pickup, 'location_id' => string, 'slot_id' => string], null when malformed.
	 */
	public static function target( $value ): ?array {
		if ( ! is_string( $value ) || ! preg_match( '/^(delivery|pickup:([A-Za-z0-9_\-]{1,40}))\|([A-Za-z0-9_\-]{0,40})$/', $value, $m ) ) {
			return null;
		}
		$pickup = 'delivery' !== $m[1];
		return array(
			'type'        => $pickup ? 'pickup' : 'delivery',
			'location_id' => $pickup ? $m[2] : '',
			'slot_id'     => $m[3],
		);
	}

	/**
	 * Whether a posted classic checkout never had the date picker: the theme or page builder did not run the hook
	 * that draws it. A posted date is checked as usual, wherever it came from.
	 */
	public static function picker_missing( array $post ): bool {
		return empty( $post['pagapress_delivery_hook'] ) && empty( $post['pagapress_delivery_present'] ) && empty( $post['pagapress_delivery_date'] );
	}

	/** Whether the "picker not shown" warning is still due: 14 days from the last such order. */
	public static function no_picker_recent( int $last, int $now ): bool {
		return $last > 0 && $now - $last < 14 * 24 * HOUR_IN_SECONDS;
	}

	/**
	 * Whether a checkout error may be skipped for an express-pay order: only the "nothing chosen yet" errors,
	 * never capacity or validity errors.
	 */
	public static function express_skippable( string $code ): bool {
		return in_array( $code, array( 'date_required', 'slot_required', 'location_required' ), true );
	}
}
