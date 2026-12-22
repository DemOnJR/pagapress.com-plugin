<?php
/**
 * Pure configuration helpers for the delivery module: sanitizing the slot / location / holiday editor JSON,
 * building engine rules from settings, and mapping shipping methods to a delivery context.
 *
 * Only WP functions stubbed in tests/bootstrap.php are used (sanitize_text_field, sanitize_key, ...).
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Delivery;

defined( 'ABSPATH' ) || exit;

final class Config {

	/** Shipping method ids that are "collect in store". Extendable via the pagapress_delivery_pickup_methods filter. */
	const PICKUP_METHODS = array( 'local_pickup', 'pickup_location' );

	const MAX_SLOTS     = 48;
	const MAX_LOCATIONS = 50;
	const MAX_HOLIDAYS  = 200;

	/* ------------------------------------------------------------------
	 * Scalars
	 * ---------------------------------------------------------------- */

	/** Strict Y-m-d check (also rejects 2026-02-30). */
	public static function is_date( $value ): bool {
		if ( ! is_string( $value ) || ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m ) ) {
			return false;
		}
		return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
	}

	/** Normalize a time to 'HH:MM' (24h), '' when invalid. Accepts 'H:MM', 'HH:MM', 'HH:MM:SS'. */
	public static function time( $value ): string {
		if ( ! is_string( $value ) || ! preg_match( '/^\s*(\d{1,2}):(\d{2})(?::\d{2})?\s*$/', $value, $m ) ) {
			return '';
		}
		$h = (int) $m[1];
		$i = (int) $m[2];
		if ( $h > 23 || $i > 59 ) {
			return '24' === $m[1] && 0 === $i ? '24:00' : '';
		}
		return sprintf( '%02d:%02d', $h, $i );
	}

	/**
	 * ISO weekdays (1 = Monday … 7 = Sunday) from any list of scalars.
	 *
	 * @param mixed $value Value.
	 * @return int[]
	 */
	public static function weekdays( $value ): array {
		$out = array();
		foreach ( (array) $value as $d ) {
			$d = (int) $d;
			if ( $d >= 1 && $d <= 7 ) {
				$out[ $d ] = $d;
			}
		}
		ksort( $out );
		return array_values( $out );
	}

	/* ------------------------------------------------------------------
	 * Rules
	 * ---------------------------------------------------------------- */

	/** Defaults for engine rules. */
	public static function rule_defaults(): array {
		return array(
			'lead_value'    => 0,
			'lead_unit'     => 'days',
			'business_days' => false,
			'cutoff'        => '',
			'max_days'      => 14,
			'weekdays'      => array( 1, 2, 3, 4, 5, 6, 7 ),
			'holidays'      => array(),
			'use_slots'     => true,
			'slots'         => array(),
			'day_capacity'  => 0,
			'slot_buffer'   => 0,
			'hours'         => array(),
			'extra_days'    => 0,
		);
	}

	/**
	 * Normalize engine rules (idempotent).
	 *
	 * @param array $r Raw rules.
	 */
	public static function normalize_rules( array $r ): array {
		$r   = array_merge( self::rule_defaults(), $r );
		$out = array(
			'lead_value'    => max( 0, (int) $r['lead_value'] ),
			'lead_unit'     => 'hours' === $r['lead_unit'] ? 'hours' : 'days',
			'business_days' => (bool) $r['business_days'],
			'cutoff'        => self::time( (string) $r['cutoff'] ),
			'max_days'      => min( 730, max( 0, (int) $r['max_days'] ) ),
			'weekdays'      => self::weekdays( $r['weekdays'] ),
			'holidays'      => self::sanitize_holidays( (array) $r['holidays'] ),
			'use_slots'     => (bool) $r['use_slots'],
			'slots'         => array(),
			'day_capacity'  => max( 0, (int) $r['day_capacity'] ),
			'slot_buffer'   => max( 0, (int) $r['slot_buffer'] ),
			'hours'         => self::sanitize_hours( (array) $r['hours'] ),
			'extra_days'    => min( 365, max( 0, (int) $r['extra_days'] ) ),
		);
		if ( '24:00' === $out['cutoff'] ) {
			$out['cutoff'] = '';
		}
		$seen = array();
		$out['slots'] = self::sanitize_slots( (array) $r['slots'], $seen );
		return $out;
	}

	/**
	 * Engine rules for home delivery.
	 *
	 * @param array $settings Module settings (Settings::module('delivery')).
	 * @param array $config   Sanitized editor config (slots, locations, holidays).
	 */
	public static function delivery_rules( array $settings, array $config ): array {
		return self::normalize_rules(
			array(
				'lead_value'    => $settings['lead_value'] ?? 0,
				'lead_unit'     => $settings['lead_unit'] ?? 'days',
				'business_days' => ! empty( $settings['business_days'] ),
				'cutoff'        => $settings['cutoff'] ?? '',
				'max_days'      => $settings['max_days'] ?? 14,
				'weekdays'      => $settings['weekdays'] ?? array(),
				'holidays'      => $config['holidays'] ?? array(),
				'use_slots'     => ! empty( $settings['slots_enabled'] ),
				'slots'         => $config['slots'] ?? array(),
				'day_capacity'  => $settings['day_capacity'] ?? 0,
				'slot_buffer'   => $settings['slot_buffer'] ?? 0,
			)
		);
	}

	/**
	 * Engine rules for collecting at a pickup location: the location's opening hours, preparation lead time
	 * (hours), slots and daily capacity; global holidays, window and (unless overridden) same-day cutoff.
	 *
	 * @param array $settings Module settings.
	 * @param array $config   Editor config.
	 * @param array $location One sanitized location.
	 */
	public static function pickup_rules( array $settings, array $config, array $location ): array {
		$hours = self::sanitize_hours( (array) ( $location['hours'] ?? array() ) );
		return self::normalize_rules(
			array(
				'lead_value'   => $location['lead_hours'] ?? 0,
				'lead_unit'    => 'hours',
				// Only matters for extra preparation days: a lead time in hours counts every hour.
				'business_days' => ! empty( $settings['business_days'] ),
				'cutoff'       => '' !== (string) ( $location['cutoff'] ?? '' ) ? $location['cutoff'] : ( $settings['cutoff'] ?? '' ),
				'max_days'     => $settings['max_days'] ?? 14,
				'weekdays'     => $hours ? array_keys( $hours ) : ( $settings['weekdays'] ?? array() ),
				'holidays'     => array_merge( $config['holidays'] ?? array(), (array) ( $location['holidays'] ?? array() ) ),
				'use_slots'    => ! empty( $settings['slots_enabled'] ),
				'slots'        => $location['slots'] ?? array(),
				'day_capacity' => $location['day_capacity'] ?? 0,
				'slot_buffer'  => $settings['slot_buffer'] ?? 0,
				'hours'        => $hours,
			)
		);
	}

	/**
	 * Which kind of scheduling a chosen shipping rate needs.
	 *
	 * @param string   $rate_id        Chosen rate id, e.g. 'flat_rate:3', 'local_pickup:2', 'pickup_location:0'.
	 * @param array    $settings       Module settings.
	 * @param bool     $has_locations  Whether at least one pickup location exists.
	 * @param string[] $pickup_methods Method ids treated as pickup.
	 * @return string 'delivery' | 'pickup' | 'none'
	 */
	public static function context_for_rate( string $rate_id, array $settings, bool $has_locations, array $pickup_methods = self::PICKUP_METHODS ): string {
		if ( '' === $rate_id ) {
			return 'none';
		}
		$method = strtok( $rate_id, ':' );
		if ( in_array( $method, $pickup_methods, true ) ) {
			return ( ! empty( $settings['pickup_enabled'] ) && $has_locations ) ? 'pickup' : 'none';
		}
		if ( empty( $settings['dates_enabled'] ) ) {
			return 'none';
		}
		if ( 'selected' !== ( $settings['methods_mode'] ?? 'all' ) ) {
			return 'delivery';
		}
		$list     = array_map( 'strval', (array) ( $settings['methods'] ?? array() ) );
		$instance = self::rate_instance( $rate_id );
		return ( in_array( $method, $list, true ) || ( '' !== $instance && in_array( $instance, $list, true ) ) ) ? 'delivery' : 'none';
	}

	/** 'flat_rate:3' → 'flat_rate:3'; 'flat_rate:3:extra' → 'flat_rate:3'; 'flat_rate' → ''. */
	private static function rate_instance( string $rate_id ): string {
		$parts = explode( ':', $rate_id );
		return count( $parts ) >= 2 ? $parts[0] . ':' . $parts[1] : '';
	}

	/* ------------------------------------------------------------------
	 * Editor JSON sanitizing
	 * ---------------------------------------------------------------- */

	/**
	 * Sanitize the whole editor payload. Slot ids are unique across delivery slots and all location slots.
	 *
	 * @param array $raw ['slots'=>[], 'locations'=>[], 'holidays'=>[]].
	 */
	public static function sanitize( array $raw ): array {
		$seen = array();
		return array(
			'slots'     => self::sanitize_slots( (array) ( $raw['slots'] ?? array() ), $seen ),
			'locations' => self::sanitize_locations( (array) ( $raw['locations'] ?? array() ), $seen ),
			'holidays'  => self::sanitize_holidays( (array) ( $raw['holidays'] ?? array() ) ),
		);
	}

	/**
	 * @param array $raw  Slot rows.
	 * @param array $seen Slot ids used so far (by reference, for global uniqueness).
	 * @param string $prefix Prefix for generated ids.
	 */
	public static function sanitize_slots( array $raw, array &$seen, string $prefix = 's' ): array {
		$out = array();
		foreach ( array_slice( array_values( $raw ), 0, self::MAX_SLOTS ) as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$start = self::time( (string) ( $row['start'] ?? '' ) );
			$end   = self::time( (string) ( $row['end'] ?? '' ) );
			if ( '' === $start || '' === $end || $end <= $start || '24:00' === $start ) {
				continue;
			}
			$id = substr( sanitize_key( (string) ( $row['id'] ?? '' ) ), 0, 40 );
			if ( '' === $id || isset( $seen[ $id ] ) ) {
				$n = count( $seen ) + 1;
				do {
					$id = $prefix . $n++;
				} while ( isset( $seen[ $id ] ) );
			}
			$seen[ $id ] = true;
			$fee         = isset( $row['fee'] ) && is_numeric( str_replace( ',', '.', (string) $row['fee'] ) ) ? (float) str_replace( ',', '.', (string) $row['fee'] ) : 0.0;
			$out[]       = array(
				'id'       => $id,
				'start'    => $start,
				'end'      => '24:00' === $end ? '23:59' : $end,
				'capacity' => max( 0, (int) ( $row['capacity'] ?? 0 ) ),
				'fee'      => round( max( 0.0, $fee ), 4 ),
				'weekdays' => self::weekdays( $row['weekdays'] ?? array() ),
				'label'    => substr( sanitize_text_field( (string) ( $row['label'] ?? '' ) ), 0, 80 ),
			);
		}
		usort(
			$out,
			static function ( $a, $b ) {
				return strcmp( $a['start'] . $a['end'], $b['start'] . $b['end'] );
			}
		);
		return $out;
	}

	/** Holidays: [['from','to','recurring','label']]. */
	public static function sanitize_holidays( array $raw ): array {
		$out = array();
		foreach ( array_slice( array_values( $raw ), 0, self::MAX_HOLIDAYS ) as $row ) {
			if ( is_string( $row ) ) {
				$row = array( 'from' => $row );
			}
			if ( ! is_array( $row ) ) {
				continue;
			}
			$from = trim( (string) ( $row['from'] ?? ( $row['date'] ?? '' ) ) );
			$to   = trim( (string) ( $row['to'] ?? '' ) );
			if ( ! self::is_date( $from ) ) {
				continue;
			}
			if ( ! self::is_date( $to ) || $to < $from ) {
				$to = $from;
			}
			$out[] = array(
				'from'      => $from,
				'to'        => $to,
				'recurring' => ! empty( $row['recurring'] ) && 'false' !== $row['recurring'],
				'label'     => substr( sanitize_text_field( (string) ( $row['label'] ?? '' ) ), 0, 80 ),
			);
		}
		return $out;
	}

	/**
	 * Opening hours: [ weekday => ['HH:MM','HH:MM'] ] for open days only.
	 *
	 * @param array $raw Raw hours; values may be ['open'=>..,'close'=>..], [open, close] or ''/false/'closed'.
	 */
	public static function sanitize_hours( array $raw ): array {
		$out = array();
		foreach ( $raw as $day => $h ) {
			$day = (int) $day;
			if ( $day < 1 || $day > 7 || ! is_array( $h ) ) {
				continue;
			}
			if ( ! empty( $h['closed'] ) ) {
				continue;
			}
			$open  = self::time( (string) ( $h['open'] ?? ( $h[0] ?? '' ) ) );
			$close = self::time( (string) ( $h['close'] ?? ( $h[1] ?? '' ) ) );
			if ( '' !== $open && '' !== $close && $close > $open ) {
				$out[ $day ] = array( $open, '24:00' === $close ? '23:59' : $close );
			}
		}
		ksort( $out );
		return $out;
	}

	/**
	 * @param array $raw  Location rows.
	 * @param array $seen Slot ids used so far (by reference).
	 */
	public static function sanitize_locations( array $raw, array &$seen ): array {
		$out = array();
		$ids = array();
		foreach ( array_slice( array_values( $raw ), 0, self::MAX_LOCATIONS ) as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$name = substr( sanitize_text_field( (string) ( $row['name'] ?? '' ) ), 0, 120 );
			if ( '' === $name ) {
				continue;
			}
			$id = substr( sanitize_key( (string) ( $row['id'] ?? '' ) ), 0, 40 );
			if ( '' === $id || isset( $ids[ $id ] ) ) {
				$n = count( $ids ) + 1;
				do {
					$id = 'loc' . $n++;
				} while ( isset( $ids[ $id ] ) );
			}
			$ids[ $id ] = true;
			$out[]      = array(
				'id'           => $id,
				'name'         => $name,
				'address'      => substr( sanitize_textarea_field( (string) ( $row['address'] ?? '' ) ), 0, 500 ),
				'hours'        => self::sanitize_hours( (array) ( $row['hours'] ?? array() ) ),
				'lead_hours'   => min( 24 * 60, max( 0, (int) ( $row['lead_hours'] ?? 0 ) ) ),
				'cutoff'       => self::time( (string) ( $row['cutoff'] ?? '' ) ),
				'day_capacity' => max( 0, (int) ( $row['day_capacity'] ?? 0 ) ),
				'slots'        => self::sanitize_slots( (array) ( $row['slots'] ?? array() ), $seen, $id . '-s' ),
				'enabled'      => ! isset( $row['enabled'] ) || ( ! empty( $row['enabled'] ) && 'false' !== $row['enabled'] ),
			);
		}
		return $out;
	}

	/* ------------------------------------------------------------------
	 * Lookups / formatting
	 * ---------------------------------------------------------------- */

	public static function find_by_id( array $rows, string $id ): ?array {
		foreach ( $rows as $row ) {
			if ( isset( $row['id'] ) && (string) $row['id'] === $id ) {
				return $row;
			}
		}
		return null;
	}

	/** Slot label: custom label, else "09:00–12:00" (times can be reformatted by the caller). */
	public static function slot_label( array $slot, ?callable $format_time = null ): string {
		if ( ! empty( $slot['label'] ) ) {
			return (string) $slot['label'];
		}
		$start = (string) ( $slot['start'] ?? '' );
		$end   = (string) ( $slot['end'] ?? '' );
		if ( $format_time ) {
			$start = (string) $format_time( $start );
			$end   = (string) $format_time( $end );
		}
		return $start . "\u{2013}" . $end;
	}

	/**
	 * Group dates by ISO week for the chips picker.
	 *
	 * @param array  $dates Engine dates (each with 'date').
	 * @param string $today Y-m-d in the store timezone.
	 * @return array[] [ ['monday'=>'Y-m-d','offset'=>int weeks from this week,'dates'=>[...]] ]
	 */
	public static function group_by_week( array $dates, string $today ): array {
		$groups = array();
		$base   = self::monday_of( $today );
		foreach ( $dates as $d ) {
			$monday = self::monday_of( (string) $d['date'] );
			if ( ! isset( $groups[ $monday ] ) ) {
				$diff              = (int) round( ( self::day_number( $monday ) - self::day_number( $base ) ) / 7 );
				$groups[ $monday ] = array(
					'monday' => $monday,
					'offset' => $diff,
					'dates'  => array(),
				);
			}
			$groups[ $monday ]['dates'][] = $d;
		}
		return array_values( $groups );
	}

	private static function monday_of( string $date ): string {
		$d = new \DateTimeImmutable( $date . ' 12:00', new \DateTimeZone( 'UTC' ) );
		return $d->modify( '-' . ( (int) $d->format( 'N' ) - 1 ) . ' days' )->format( 'Y-m-d' );
	}

	private static function day_number( string $date ): int {
		return (int) floor( ( new \DateTimeImmutable( $date . ' 12:00', new \DateTimeZone( 'UTC' ) ) )->getTimestamp() / 86400 );
	}
}
