<?php
/**
 * WordPress-aware glue around the pure engine: settings + editor config, store timezone, live booked counts,
 * public filters, shopper context (delivery / pickup / none), choice validation and labels.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Delivery;

use PagaPress\Multilingual;
use PagaPress\Settings;

defined( 'ABSPATH' ) || exit;

final class Service {

	const CONFIG_OPTION = 'pagapress_delivery_config';
	const SESSION_KEY   = 'pagapress_delivery_choice';
	const META_KEY      = '_pagapress_delivery';

	/** @var array|null */
	private static $config = null;

	/** @var array */
	private static $memo = array();

	/* ------------------------------------------------------------------
	 * Config
	 * ---------------------------------------------------------------- */

	public static function settings(): array {
		return Settings::module( 'delivery' );
	}

	public static function config(): array {
		if ( null === self::$config ) {
			$raw          = get_option( self::CONFIG_OPTION, array() );
			self::$config = Config::sanitize( is_array( $raw ) ? $raw : array() );
		}
		return self::$config;
	}

	public static function save_config( array $raw ): array {
		$clean = Config::sanitize( $raw );
		update_option( self::CONFIG_OPTION, $clean, false );
		self::$config = $clean;
		self::$memo   = array();
		return $clean;
	}

	/** Enabled pickup locations. */
	public static function locations(): array {
		return array_values(
			array_filter(
				self::config()['locations'],
				static function ( $l ) {
					return ! empty( $l['enabled'] );
				}
			)
		);
	}

	public static function location( string $id ): ?array {
		return Config::find_by_id( self::locations(), $id );
	}

	/** @return string[] */
	public static function pickup_methods(): array {
		return array_values( array_map( 'strval', (array) apply_filters( 'pagapress_delivery_pickup_methods', Config::PICKUP_METHODS ) ) );
	}

	public static function tz(): \DateTimeZone {
		return wp_timezone();
	}

	public static function now(): \DateTimeImmutable {
		return new \DateTimeImmutable( 'now', self::tz() );
	}

	public static function today(): string {
		return self::now()->format( 'Y-m-d' );
	}

	/* ------------------------------------------------------------------
	 * Context
	 * ---------------------------------------------------------------- */

	/**
	 * Build a context array.
	 *
	 * @param string $type        delivery|pickup|none.
	 * @param string $rate        Shipping rate id.
	 * @param string $location_id Pickup location.
	 */
	public static function ctx( string $type, string $rate = '', string $location_id = '' ): array {
		return array(
			'type'        => $type,
			'rate'        => $rate,
			'location_id' => 'pickup' === $type ? $location_id : '',
			// Extra preparation days of the products concerned, and which product asks for them.
			'extra_days'  => 0,
			'extra_name'  => '',
		);
	}

	private static function with_extra( array $ctx, array $extra ): array {
		$ctx['extra_days'] = $extra['days'];
		$ctx['extra_name'] = $extra['name'];
		return $ctx;
	}

	public static function context_for_rate( string $rate ): string {
		return Config::context_for_rate( $rate, self::settings(), (bool) self::locations(), self::pickup_methods() );
	}

	/**
	 * Context of the current cart / session. The pickup location comes from the shopper's choice, from WooCommerce's
	 * block pickup location (matched by name) or is the only location.
	 *
	 * @param array|null $choice Choice to use instead of the session choice.
	 */
	public static function current_context( ?array $choice = null ): array {
		if ( ! function_exists( 'WC' ) || ! WC()->cart || ! WC()->session ) {
			return self::ctx( 'none' );
		}
		if ( ! WC()->cart->needs_shipping() ) {
			return self::ctx( 'none' );
		}
		$chosen = (array) WC()->session->get( 'chosen_shipping_methods', array() );
		$rate   = (string) ( reset( $chosen ) ?: '' );
		$ctx    = self::context_from_rate( $rate, $choice ?? self::session_choice() );
		return 'none' === $ctx['type'] ? $ctx : self::with_extra( $ctx, PrepDays::in_cart() );
	}

	/** Context of an existing order (its first shipping line). */
	public static function order_context( \WC_Order $order, array $choice ): array {
		$rate = '';
		foreach ( $order->get_shipping_methods() as $item ) {
			$rate = $item->get_method_id() . ':' . $item->get_instance_id();
			if ( 'pickup_location' === $item->get_method_id() ) {
				// The Checkout block's own pickup places are numbered in the cart, but the order only has the name.
				$rate = 'pickup_location:';
				if ( ! self::location( (string) ( $choice['location'] ?? '' ) ) ) {
					$choice['location'] = self::location_by_name( (string) $item->get_meta( 'pickup_location' ) );
				}
			}
			break;
		}
		$ctx = self::context_from_rate( $rate, $choice );
		return 'none' === $ctx['type'] ? $ctx : self::with_extra( $ctx, PrepDays::in_order( $order ) );
	}

	public static function context_from_rate( string $rate, array $choice ): array {
		$type = self::context_for_rate( $rate );
		if ( 'pickup' !== $type ) {
			return self::ctx( $type, $rate );
		}
		$locations = self::locations();
		$loc       = (string) ( $choice['location'] ?? '' );
		if ( '' === $loc || ! self::location( $loc ) ) {
			$loc = self::location_for_wc_pickup( $rate );
		}
		if ( '' === $loc && 1 === count( $locations ) ) {
			$loc = $locations[0]['id'];
		}
		return self::ctx( 'pickup', $rate, $loc );
	}

	/** Map WooCommerce's block "pickup_location:N" rate to one of our locations by name. */
	public static function location_for_wc_pickup( string $rate ): string {
		if ( 0 !== strpos( $rate, 'pickup_location:' ) ) {
			return '';
		}
		$index = substr( $rate, strlen( 'pickup_location:' ) );
		$wc    = get_option( 'pickup_location_pickup_locations', array() );
		return '' !== $index && is_array( $wc ) && isset( $wc[ (int) $index ]['name'] ) ? self::location_by_name( (string) $wc[ (int) $index ]['name'] ) : '';
	}

	/** Id of our pickup location with this name, '' when there is none. */
	private static function location_by_name( string $name ): string {
		$name = strtolower( trim( $name ) );
		if ( '' === $name ) {
			return '';
		}
		foreach ( self::locations() as $l ) {
			if ( strtolower( trim( $l['name'] ) ) === $name ) {
				return $l['id'];
			}
		}
		return '';
	}

	/* ------------------------------------------------------------------
	 * Engine access (filters applied here)
	 * ---------------------------------------------------------------- */

	public static function rules( array $ctx ): array {
		$settings = self::settings();
		if ( 'pickup' === $ctx['type'] ) {
			$loc   = self::location( (string) $ctx['location_id'] );
			$rules = $loc ? Config::pickup_rules( $settings, self::config(), $loc ) : array();
		} else {
			$rules = Config::delivery_rules( $settings, self::config() );
		}
		if ( $rules ) {
			$rules['extra_days'] = (int) ( $ctx['extra_days'] ?? 0 );
			if ( isset( $ctx['window'] ) ) {
				$rules['max_days'] = (int) $ctx['window'];
			}
		}
		/**
		 * Filter the engine rules for a context (lead time, cutoff, weekdays, holidays, slots, capacity…).
		 *
		 * @param array $rules Rules (see Config::normalize_rules()).
		 * @param array $ctx   ['type','rate','location_id'].
		 */
		return Config::normalize_rules( (array) apply_filters( 'pagapress_delivery_rules', $rules, $ctx ) );
	}

	public static function engine( array $ctx ): Availability {
		return new Availability(
			self::rules( $ctx ),
			self::tz(),
			static function ( int $capacity, string $date, array $slot ) use ( $ctx ) {
				/**
				 * Filter the capacity (orders per slot per day, 0 = unlimited) of a slot on a date.
				 *
				 * @param int    $capacity Capacity.
				 * @param string $date     Y-m-d.
				 * @param array  $slot     Slot definition.
				 * @param array  $ctx      Context.
				 */
				return (int) apply_filters( 'pagapress_delivery_capacity', $capacity, $date, $slot, $ctx );
			}
		);
	}

	/** Live booked counts for the whole window of a context. */
	public static function booked( array $ctx, int $exclude_order = 0 ): array {
		$from = self::today();
		$to   = self::engine( $ctx )->last_date( self::now() );
		return Bookings::counts( 'pickup' === $ctx['type'] ? 'pickup' : 'delivery', (string) $ctx['location_id'], $from, $to, $exclude_order );
	}

	/**
	 * Available dates (each with available slots) for a context, filtered.
	 *
	 * @param array $ctx           Context.
	 * @param int   $exclude_order Order id to ignore in counts.
	 * @param bool  $with_capacity False = rules only (no DB query).
	 */
	public static function available_dates( array $ctx, int $exclude_order = 0, bool $with_capacity = true ): array {
		if ( 'none' === $ctx['type'] || ( 'pickup' === $ctx['type'] && '' === $ctx['location_id'] ) ) {
			return array();
		}
		$key = md5( wp_json_encode( array( $ctx, $exclude_order, $with_capacity ) ) );
		if ( isset( self::$memo[ $key ] ) ) {
			return self::$memo[ $key ];
		}
		$booked = $with_capacity ? self::booked( $ctx, $exclude_order ) : array();
		$dates  = self::engine( $ctx )->dates( self::now(), $booked );
		foreach ( $dates as $i => $d ) {
			/**
			 * Filter the available slots of one date.
			 *
			 * @param array  $slots Slots (id, start, end, label, fee, capacity, booked, remaining).
			 * @param string $date  Y-m-d.
			 * @param array  $ctx   Context.
			 */
			$dates[ $i ]['slots'] = array_values( (array) apply_filters( 'pagapress_delivery_slots_for_date', $d['slots'], $d['date'], $ctx ) );
		}
		/**
		 * Filter the list of available dates.
		 *
		 * @param array $dates Dates: [ ['date'=>'Y-m-d','weekday'=>1-7,'slots'=>[...],'remaining'=>?int], ... ].
		 * @param array $ctx   Context.
		 */
		$dates               = array_values( (array) apply_filters( 'pagapress_delivery_available_dates', $dates, $ctx ) );
		self::$memo[ $key ] = $dates;
		return $dates;
	}

	public static function flush_memo(): void {
		self::$memo = array();
	}

	/**
	 * One line saying why the first date is later than usual, '' when it is not.
	 *
	 * @param array $ctx   Context with extra_days.
	 * @param array $dates available_dates( $ctx ).
	 */
	public static function why( array $ctx, array $dates ): string {
		if ( ! $dates ) {
			return '';
		}
		$rules = self::rules( $ctx );
		$extra = $rules['extra_days'];
		if ( $extra <= 0 && '' === $rules['cutoff'] ) {
			return '';
		}
		$booked = self::booked( $ctx );
		$first  = static function ( array $change ) use ( $rules, $booked ) {
			$found = ( new Availability( array_merge( $rules, $change ), Service::tz() ) )->dates( Service::now(), $booked, 1 );
			return $found ? $found[0]['date'] : '';
		};
		$normal = $first(
			array(
				'cutoff'     => '',
				'extra_days' => 0,
			)
		);
		$reason = Availability::delay_reason( (string) $dates[0]['date'], $normal, $first( array( 'extra_days' => 0 ) ), $first( array( 'cutoff' => '' ) ) );
		if ( 'extra' === $reason ) {
			return sprintf(
				/* translators: 1: date, 2: product name, 3: number of days. */
				_n( 'Earliest date: %1$s. “%2$s” needs %3$d extra day.', 'Earliest date: %1$s. “%2$s” needs %3$d extra days.', $extra, 'paga' ),
				self::format_date( (string) $dates[0]['date'], 'earliest' ),
				wp_strip_all_tags( (string) ( $ctx['extra_name'] ?? '' ) ),
				$extra
			);
		}
		if ( 'cutoff' === $reason ) {
			$time = self::format_time( $rules['cutoff'] );
			return $rules['business_days']
				? sprintf( /* translators: %s: time of day. */ __( 'Orders after %s are prepared the next working day.', 'paga' ), $time )
				: sprintf( /* translators: %s: time of day. */ __( 'Orders after %s are prepared the next day.', 'paga' ), $time );
		}
		return '';
	}

	/** Available slots for one date (filtered), [] when the date is not available. */
	public static function slots_for_date( array $ctx, string $date, int $exclude_order = 0 ): array {
		foreach ( self::available_dates( $ctx, $exclude_order ) as $d ) {
			if ( $d['date'] === $date ) {
				return $d['slots'];
			}
		}
		return array();
	}

	public static function uses_slots( array $ctx ): bool {
		return 'none' !== $ctx['type'] && self::engine( $ctx )->uses_slots();
	}

	/**
	 * Validate a choice against live capacity.
	 *
	 * @param array $ctx           Context.
	 * @param array $choice        ['date','slot','location'].
	 * @param int   $exclude_order Order id to ignore in counts.
	 * @return string '' when valid, else an error code.
	 */
	public static function validate( array $ctx, array $choice, int $exclude_order = 0 ): string {
		if ( 'none' === $ctx['type'] ) {
			return '';
		}
		$s    = self::settings();
		$date = (string) ( $choice['date'] ?? '' );
		$slot = (string) ( $choice['slot'] ?? '' );
		if ( 'pickup' === $ctx['type'] && '' === $ctx['location_id'] ) {
			return 'location_required';
		}
		if ( '' === $date ) {
			if ( ! empty( $s['date_required'] ) ) {
				return 'date_required';
			}
			return '' === $slot ? '' : 'date_required';
		}
		$engine = self::engine( $ctx );
		$code   = $engine->check( $date, $slot, self::now(), self::booked( $ctx, $exclude_order ), ! empty( $s['slot_required'] ) );
		if ( '' !== $code ) {
			return $code;
		}
		// Respect the public filters: the choice must still be offered.
		$offered = null;
		foreach ( self::available_dates( $ctx, $exclude_order ) as $d ) {
			if ( $d['date'] === $date ) {
				$offered = $d;
				break;
			}
		}
		if ( null === $offered ) {
			return 'date_unavailable';
		}
		if ( '' !== $slot && $engine->uses_slots() && ! in_array( $slot, array_column( $offered['slots'], 'id' ), true ) ) {
			return 'slot_unavailable';
		}
		return '';
	}

	public static function error_message( string $code, array $ctx, string $date = '' ): string {
		$pickup = 'pickup' === $ctx['type'];
		if ( 'date_unavailable' === $code && ! empty( $ctx['extra_days'] ) && '' !== $date ) {
			$dates = self::available_dates( $ctx );
			if ( $dates && $date < $dates[0]['date'] ) {
				/* translators: 1: product name, 2: number of days, 3: date. */
				$text = $pickup ? _n( '“%1$s” needs %2$d extra day, so the earliest pickup date is %3$s. Please choose a date again.', '“%1$s” needs %2$d extra days, so the earliest pickup date is %3$s. Please choose a date again.', (int) $ctx['extra_days'], 'paga' )
					: /* translators: 1: product name, 2: number of days, 3: date. */ _n( '“%1$s” needs %2$d extra day, so the earliest delivery date is %3$s. Please choose a date again.', '“%1$s” needs %2$d extra days, so the earliest delivery date is %3$s. Please choose a date again.', (int) $ctx['extra_days'], 'paga' );
				return sprintf( $text, wp_strip_all_tags( (string) $ctx['extra_name'] ), (int) $ctx['extra_days'], self::format_date( (string) $dates[0]['date'], 'earliest' ) );
			}
		}
		if ( in_array( $code, array( 'date_required', 'date_unavailable', 'day_full' ), true ) && ! self::available_dates( $ctx ) ) {
			return $pickup ? __( 'There are no pickup dates available at the moment. Please contact us.', 'paga' ) : __( 'There are no delivery dates available at the moment. Please contact us.', 'paga' );
		}
		switch ( $code ) {
			case 'location_required':
				return __( 'Please choose a pickup location.', 'paga' );
			case 'date_required':
				return $pickup ? __( 'Please choose a pickup date.', 'paga' ) : __( 'Please choose a delivery date.', 'paga' );
			case 'slot_required':
				return $pickup ? __( 'Please choose a pickup time.', 'paga' ) : __( 'Please choose a delivery time slot.', 'paga' );
			case 'slot_full':
				return __( 'Sorry, the time slot you chose has just been fully booked. Please choose another time.', 'paga' );
			case 'day_full':
				return __( 'Sorry, the date you chose has just been fully booked. Please choose another date.', 'paga' );
			case 'invalid_slot':
			case 'slot_unavailable':
				return __( 'The time slot you chose is no longer available. Please choose another time.', 'paga' );
			case 'busy':
				return __( 'Many orders are being placed right now. Please try again in a moment.', 'paga' );
			default:
				return $pickup ? __( 'The pickup date you chose is not available. Please choose another date.', 'paga' ) : __( 'The delivery date you chose is not available. Please choose another date.', 'paga' );
		}
	}

	/* ------------------------------------------------------------------
	 * Session choice
	 * ---------------------------------------------------------------- */

	public static function sanitize_choice( array $raw ): array {
		$date = isset( $raw['date'] ) ? sanitize_text_field( (string) $raw['date'] ) : '';
		return array(
			'date'     => Config::is_date( $date ) ? $date : '',
			'slot'     => isset( $raw['slot'] ) ? substr( sanitize_key( (string) $raw['slot'] ), 0, 40 ) : '',
			'location' => isset( $raw['location'] ) ? substr( sanitize_key( (string) $raw['location'] ), 0, 40 ) : '',
		);
	}

	public static function session_choice(): array {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return self::sanitize_choice( array() );
		}
		$c = WC()->session->get( self::SESSION_KEY, array() );
		return self::sanitize_choice( is_array( $c ) ? $c : array() );
	}

	public static function set_session_choice( array $choice ): void {
		if ( function_exists( 'WC' ) && WC()->session ) {
			WC()->session->set( self::SESSION_KEY, self::sanitize_choice( $choice ) );
		}
	}

	/* ------------------------------------------------------------------
	 * Slots, fees, labels
	 * ---------------------------------------------------------------- */

	/** Slot definition from the context's rules. */
	public static function slot_def( array $ctx, string $slot_id ): ?array {
		if ( '' === $slot_id || 'none' === $ctx['type'] ) {
			return null;
		}
		return Config::find_by_id( self::rules( $ctx )['slots'], $slot_id );
	}

	public static function fee_for( array $ctx, array $choice ): float {
		if ( ! self::uses_slots( $ctx ) || '' === $choice['date'] ) {
			return 0.0;
		}
		$slot = self::slot_def( $ctx, (string) $choice['slot'] );
		/**
		 * Filter the fee of the chosen slot.
		 *
		 * @param float      $fee    Fee (excl. tax when taxable).
		 * @param array|null $slot   Slot.
		 * @param array      $choice Choice.
		 * @param array      $ctx    Context.
		 */
		return max( 0.0, (float) apply_filters( 'pagapress_delivery_slot_fee', $slot ? (float) $slot['fee'] : 0.0, $slot, $choice, $ctx ) );
	}

	public static function format_time( string $hm ): string {
		$fmt = (string) get_option( 'time_format', 'H:i' );
		$dt  = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i', '2000-01-01 ' . $hm, self::tz() );
		return $dt ? wp_date( $fmt, $dt->getTimestamp(), self::tz() ) : $hm;
	}

	public static function slot_label( array $slot ): string {
		return Config::slot_label( $slot, array( __CLASS__, 'format_time' ) );
	}

	/** The same in the shopper's language. */
	public static function slot_text( array $slot ): string {
		$slot['label'] = self::in_page_language( 'time', (string) ( $slot['id'] ?? '' ), (string) ( $slot['label'] ?? '' ) );
		return self::slot_label( $slot );
	}

	/**
	 * What the owner wrote about a time or a pickup place, in the language of the page. Orders keep the owner's own words.
	 *
	 * @param string $what 'time', 'place' or 'address'.
	 * @param string $id   Id of the time or the place.
	 * @param string $text The owner's words.
	 */
	public static function in_page_language( string $what, string $id, string $text ): string {
		return '' === $id ? $text : Multilingual::translate( 'delivery_' . $what . '_' . $id, $text );
	}

	/** Names of times and pickup places for WPML and Polylang. */
	public static function translatable_texts( $texts ): array {
		$texts  = (array) $texts;
		$config = self::config();
		$slots  = $config['slots'];
		foreach ( $config['locations'] as $l ) {
			$texts[ 'delivery_place_' . $l['id'] ]   = $l['name'];
			$texts[ 'delivery_address_' . $l['id'] ] = $l['address'];
			$slots                                   = array_merge( $slots, $l['slots'] );
		}
		foreach ( $slots as $slot ) {
			$texts[ 'delivery_time_' . $slot['id'] ] = $slot['label'];
		}
		return $texts;
	}

	/**
	 * Localized date label.
	 *
	 * @param string $date  Y-m-d.
	 * @param string $style 'long' (site date format with weekday), 'weekday', 'day' (e.g. "6 Nov"), 'site'.
	 */
	public static function format_date( string $date, string $style = 'long' ): string {
		if ( ! Config::is_date( $date ) ) {
			return '';
		}
		$ts = ( new \DateTimeImmutable( $date . ' 12:00', self::tz() ) )->getTimestamp();
		switch ( $style ) {
			case 'weekday':
				$fmt = 'D';
				break;
			case 'day':
				/* translators: short date format for the date chips (PHP date format), e.g. "j M". */
				$fmt = _x( 'j M', 'delivery chip date format', 'paga' );
				break;
			case 'earliest':
				/* translators: date with weekday, without the year (PHP date format). */
				$fmt = _x( 'l, j F', 'delivery earliest date format', 'paga' );
				break;
			case 'site':
				$fmt = (string) get_option( 'date_format', 'Y-m-d' );
				break;
			default:
				/* translators: long date format with weekday (PHP date format). */
				$fmt = _x( 'l, F j, Y', 'delivery long date format', 'paga' );
		}
		return wp_date( $fmt, $ts, self::tz() );
	}

	/**
	 * Order meta payload.
	 *
	 * @param array $ctx    Context.
	 * @param array $choice Choice.
	 */
	public static function build_meta( array $ctx, array $choice ): array {
		$slot = self::slot_def( $ctx, (string) $choice['slot'] );
		$loc  = 'pickup' === $ctx['type'] ? self::location( (string) $ctx['location_id'] ) : null;
		return array(
			'type'             => 'pickup' === $ctx['type'] ? 'pickup' : 'delivery',
			'date'             => (string) $choice['date'],
			'slot_id'          => $slot ? $slot['id'] : '',
			'slot_label'       => $slot ? self::slot_label( $slot ) : '',
			'slot_start'       => $slot ? $slot['start'] : '',
			'slot_end'         => $slot ? $slot['end'] : '',
			'location_id'      => $loc ? $loc['id'] : '',
			'location_label'   => $loc ? $loc['name'] : '',
			'location_address' => $loc ? $loc['address'] : '',
			'fee'              => self::fee_for( $ctx, $choice ),
			'timezone'         => wp_timezone_string(),
		);
	}

	/** Booking row data from order meta. */
	public static function booking_from_meta( array $meta ): array {
		return array(
			'type'        => 'pickup' === ( $meta['type'] ?? '' ) ? 'pickup' : 'delivery',
			'location_id' => (string) ( $meta['location_id'] ?? '' ),
			'date'        => (string) ( $meta['date'] ?? '' ),
			'slot_id'     => (string) ( $meta['slot_id'] ?? '' ),
		);
	}

	/**
	 * Display rows for an order: [ [label, value], ... ] (escaped later by the caller).
	 *
	 * @param array $meta _pagapress_delivery meta.
	 */
	public static function display_rows( array $meta ): array {
		if ( empty( $meta['date'] ) && empty( $meta['location_id'] ) ) {
			return array();
		}
		$pickup = 'pickup' === ( $meta['type'] ?? '' );
		$rows   = array();
		if ( $pickup && ! empty( $meta['location_label'] ) ) {
			$place = (string) ( $meta['location_id'] ?? '' );
			$value = self::in_page_language( 'place', $place, (string) $meta['location_label'] );
			if ( ! empty( $meta['location_address'] ) ) {
				$value .= "\n" . self::in_page_language( 'address', $place, (string) $meta['location_address'] );
			}
			$rows[] = array( __( 'Pickup location', 'paga' ), $value );
		}
		if ( ! empty( $meta['date'] ) ) {
			$rows[] = array( $pickup ? __( 'Pickup date', 'paga' ) : __( 'Delivery date', 'paga' ), self::format_date( (string) $meta['date'] ) );
		}
		$time = self::time_text( array( 'slot_label' => self::in_page_language( 'time', (string) ( $meta['slot_id'] ?? '' ), (string) ( $meta['slot_label'] ?? '' ) ) ) + $meta );
		if ( '' !== $time ) {
			$rows[] = array( $pickup ? __( 'Pickup time', 'paga' ) : __( 'Delivery time', 'paga' ), $time );
		}
		return (array) apply_filters( 'pagapress_delivery_display_rows', $rows, $meta );
	}

	/** The time as shown to people; '' when no slot was chosen (never "00:00"). */
	public static function time_text( array $meta ): string {
		if ( empty( $meta['slot_id'] ) || empty( $meta['slot_start'] ) ) {
			return '';
		}
		$label  = Config::slot_label(
			array(
				'start' => $meta['slot_start'],
				'end'   => $meta['slot_end'] ?? '',
			),
			array( __CLASS__, 'format_time' )
		);
		$custom = (string) ( $meta['slot_label'] ?? '' );
		return ( '' !== $custom && $custom !== $label && false === strpos( $custom, $label ) ) ? $custom . ' (' . $label . ')' : $label;
	}

	/**
	 * Plain order metas for export and document plugins, '' for what does not apply.
	 *
	 * @param array $meta _pagapress_delivery meta, [] when removed.
	 */
	public static function plain_meta( array $meta ): array {
		$type = empty( $meta['date'] ) ? '' : ( 'pickup' === ( $meta['type'] ?? '' ) ? 'pickup' : 'delivery' );
		return array(
			'_paga_delivery_date'     => (string) ( $meta['date'] ?? '' ),
			'_paga_delivery_time'     => '' === $type ? '' : self::time_text( $meta ),
			'_paga_delivery_type'     => $type,
			'_paga_delivery_location' => 'pickup' === $type ? (string) ( $meta['location_label'] ?? '' ) : '',
		);
	}

	/** Keep the plain metas in step (the caller saves the order). */
	public static function sync_plain_meta( \WC_Order $order, array $meta ): void {
		foreach ( self::plain_meta( $meta ) as $key => $value ) {
			if ( '' === $value ) {
				$order->delete_meta_data( $key );
			} else {
				$order->update_meta_data( $key, $value );
			}
		}
	}

	public static function order_meta( $order ): array {
		if ( ! $order instanceof \WC_Order ) {
			return array();
		}
		$meta = $order->get_meta( self::META_KEY );
		return is_array( $meta ) ? $meta : array();
	}
}
