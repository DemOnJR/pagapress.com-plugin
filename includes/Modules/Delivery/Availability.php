<?php
/**
 * Pure delivery / pickup availability engine.
 *
 * No WordPress calls. Everything is injected: the rules (see Config::delivery_rules()), the store timezone,
 * "now" and the booked counts. All calendar maths happens in the store timezone with DateTimeImmutable, so
 * DST change days and month ends behave (no "+86400 seconds" anywhere).
 *
 * Booked counts: [ 'Y-m-d|slot_id' => int ]. Date-only bookings use an empty slot id ('Y-m-d|').
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Delivery;

defined( 'ABSPATH' ) || exit;

final class Availability {

	/** @var array */
	private $rules;

	/** @var \DateTimeZone */
	private $tz;

	/** @var callable|null fn( int $capacity, string $date, array $slot ): int */
	private $capacity_cb;

	/**
	 * @param array         $rules       Normalized rules (Config::normalize_rules()).
	 * @param \DateTimeZone $tz          Store timezone.
	 * @param callable|null $capacity_cb Optional capacity override per slot and date.
	 */
	public function __construct( array $rules, \DateTimeZone $tz, ?callable $capacity_cb = null ) {
		$this->rules       = Config::normalize_rules( $rules );
		$this->tz          = $tz;
		$this->capacity_cb = $capacity_cb;
	}

	public function rules(): array {
		return $this->rules;
	}

	/* ------------------------------------------------------------------
	 * Public API
	 * ---------------------------------------------------------------- */

	/**
	 * Available dates in order, each with its available slots.
	 *
	 * @param \DateTimeImmutable $now    Current moment (any timezone; converted to the store timezone).
	 * @param array              $booked Booked counts.
	 * @param int                $limit  Max dates returned (0 = all within the window).
	 * @return array[] [ ['date','weekday','slots'=>[...],'booked'=>int,'capacity'=>int,'remaining'=>?int], ... ]
	 */
	public function dates( \DateTimeImmutable $now, array $booked, int $limit = 0 ): array {
		$now   = $now->setTimezone( $this->tz );
		$out   = array();
		$day   = $now->setTime( 0, 0 );
		$last  = $this->last_date( $now );
		while ( $day->format( 'Y-m-d' ) <= $last ) {
			$date = $day->format( 'Y-m-d' );
			$info = $this->date_info( $date, $now, $booked );
			if ( $info['available'] ) {
				unset( $info['available'], $info['reason'] );
				$info['slots'] = array_values(
					array_filter(
						$info['slots'],
						static function ( $s ) {
							return $s['available'];
						}
					)
				);
				$out[] = $info;
				if ( $limit > 0 && count( $out ) >= $limit ) {
					break;
				}
			}
			$day = $day->modify( '+1 day' );
		}
		return $out;
	}

	/**
	 * Slots of one date with availability flags.
	 *
	 * @param string             $date              Y-m-d.
	 * @param \DateTimeImmutable $now               Now.
	 * @param array              $booked            Booked counts.
	 * @param bool               $include_unavailable Also return full / closed slots (flag 'available' false + 'reason').
	 * @return array[]
	 */
	public function slots( string $date, \DateTimeImmutable $now, array $booked, bool $include_unavailable = false ): array {
		if ( ! Config::is_date( $date ) ) {
			return array();
		}
		$info  = $this->date_info( $date, $now->setTimezone( $this->tz ), $booked );
		$slots = $info['slots'];
		if ( ! $info['available'] ) {
			foreach ( $slots as &$s ) {
				if ( $s['available'] ) {
					$s['available'] = false;
					$s['reason']    = $info['reason'];
				}
			}
			unset( $s );
		}
		if ( ! $include_unavailable ) {
			$slots = array_values(
				array_filter(
					$slots,
					static function ( $s ) {
						return $s['available'];
					}
				)
			);
		}
		return $slots;
	}

	/**
	 * Validate a choice. Returns '' when valid, otherwise an error code:
	 * invalid_date, date_unavailable, day_full, slot_required, invalid_slot, slot_unavailable, slot_full.
	 *
	 * @param string             $date    Y-m-d ('' is never valid here; "required" is the caller's call).
	 * @param string             $slot_id Slot id ('' = no slot chosen).
	 * @param \DateTimeImmutable $now     Now.
	 * @param array              $booked  Booked counts.
	 * @param bool               $slot_required Whether a slot must be chosen when the date has slots.
	 */
	public function check( string $date, string $slot_id, \DateTimeImmutable $now, array $booked, bool $slot_required = false ): string {
		if ( ! Config::is_date( $date ) ) {
			return 'invalid_date';
		}
		$info = $this->date_info( $date, $now->setTimezone( $this->tz ), $booked );
		if ( ! $info['available'] && 'slots_unavailable' !== $info['reason'] ) {
			return 'day_full' === $info['reason'] ? 'day_full' : 'date_unavailable';
		}
		if ( ! $this->uses_slots() ) {
			return '';
		}
		if ( '' === $slot_id && ! $info['available'] ) {
			return 'date_unavailable';
		}
		if ( '' === $slot_id ) {
			return $slot_required ? 'slot_required' : '';
		}
		foreach ( $info['slots'] as $slot ) {
			if ( $slot['id'] === $slot_id ) {
				if ( $slot['available'] ) {
					return '';
				}
				return 'full' === $slot['reason'] ? 'slot_full' : 'slot_unavailable';
			}
		}
		return 'invalid_slot';
	}

	/** Whether time slots are in use (enabled and at least one defined). */
	public function uses_slots(): bool {
		return $this->rules['use_slots'] && ! empty( $this->rules['slots'] );
	}

	/**
	 * Earliest allowed moment for a delivery / pickup, in the store timezone.
	 * Applies the same-day cutoff, then the lead time (hours = elapsed hours; days = calendar or business days),
	 * then the extra preparation days of the products in the cart.
	 */
	public function earliest( \DateTimeImmutable $now ): \DateTimeImmutable {
		$at    = $this->after_lead( $now );
		$extra = $this->rules['extra_days'];
		if ( $extra <= 0 ) {
			return $at;
		}
		// Whole days: only an hours lead keeps its time of day.
		if ( $this->rules['business_days'] || 'days' === $this->rules['lead_unit'] ) {
			$at = $at->setTime( 0, 0 );
		}
		if ( ! $this->rules['business_days'] ) {
			return $at->modify( '+' . $extra . ' days' );
		}
		$guard = 0;
		while ( $extra > 0 && $guard++ < 1830 ) {
			$at = $at->modify( '+1 day' );
			if ( $this->is_working_day( $at->format( 'Y-m-d' ) ) ) {
				--$extra;
			}
		}
		return $at;
	}

	/**
	 * The last date that can be chosen. Extra preparation days push the window along with the first date, so a
	 * slow product never leaves the shopper without a date to choose.
	 */
	public function last_date( \DateTimeImmutable $now ): string {
		$now  = $now->setTimezone( $this->tz );
		$last = $now->setTime( 12, 0 )->modify( '+' . $this->rules['max_days'] . ' days' );
		if ( $this->rules['extra_days'] > 0 ) {
			$from  = $this->after_lead( $now )->setTime( 12, 0 );
			$to    = $this->earliest( $now )->setTime( 12, 0 );
			$shift = (int) round( ( $to->getTimestamp() - $from->getTimestamp() ) / 86400 );
			$last  = $last->modify( '+' . max( 0, $shift ) . ' days' );
		}
		return $last->format( 'Y-m-d' );
	}

	/**
	 * Why dates() is empty.
	 *
	 * @return string 'weekdays' | 'full' | 'times' | 'closed' | 'lead' | ''.
	 */
	public function blocked_reason( \DateTimeImmutable $now, array $booked ): string {
		if ( ! $this->rules['weekdays'] ) {
			return 'weekdays';
		}
		$now  = $now->setTimezone( $this->tz );
		$last = $this->last_date( $now );
		$seen = array();
		for ( $day = $now->setTime( 12, 0 ); $day->format( 'Y-m-d' ) <= $last; $day = $day->modify( '+1 day' ) ) {
			$info                    = $this->date_info( $day->format( 'Y-m-d' ), $now, $booked );
			$seen[ $info['reason'] ] = true;
			foreach ( $info['slots'] as $slot ) {
				if ( 'full' === $slot['reason'] ) {
					$seen['day_full'] = true;
				}
			}
		}
		if ( isset( $seen['day_full'] ) ) {
			return 'full';
		}
		if ( isset( $seen['no_slots'] ) ) {
			return 'times';
		}
		// Closed days and holidays are only reported for days after the lead time: the lead time is not the problem then.
		if ( isset( $seen['weekday'] ) || isset( $seen['holiday'] ) ) {
			return 'closed';
		}
		return isset( $seen['lead_time'] ) || isset( $seen['slots_unavailable'] ) ? 'lead' : '';
	}

	/**
	 * Which of the two things that delay the first date is worth telling the shopper.
	 *
	 * @param string $first  First date offered.
	 * @param string $normal First date without the cutoff and without extra days.
	 * @param string $cutoff First date with the cutoff only.
	 * @param string $extra  First date with the extra days only.
	 * @return string '' | 'extra' | 'cutoff'.
	 */
	public static function delay_reason( string $first, string $normal, string $cutoff, string $extra ): string {
		if ( '' === $first || '' === $normal || $first <= $normal ) {
			return '';
		}
		if ( $extra > $normal && $extra >= $cutoff ) {
			return 'extra';
		}
		return $cutoff > $normal ? 'cutoff' : '';
	}

	/** Cutoff and lead time, without the extra days. */
	private function after_lead( \DateTimeImmutable $now ): \DateTimeImmutable {
		$now  = $now->setTimezone( $this->tz );
		$base = $now;
		$r    = $this->rules;

		// Same-day cutoff: once passed, the order counts as placed at the start of the next day.
		if ( '' !== $r['cutoff'] && $now->format( 'H:i' ) >= $r['cutoff'] ) {
			$base = $now->setTime( 0, 0 )->modify( '+1 day' );
		}

		$n = $r['lead_value'];
		if ( 'hours' === $r['lead_unit'] ) {
			if ( $n <= 0 ) {
				return $base;
			}
			// Elapsed time via the timestamp, so a DST jump inside the window is counted correctly.
			return ( new \DateTimeImmutable( '@' . ( $base->getTimestamp() + $n * 3600 ) ) )->setTimezone( $this->tz );
		}

		if ( $r['business_days'] ) {
			// Orders placed on a non-working day are processed from the start of the next working day.
			$guard = 0;
			while ( ! $this->is_working_day( $base->format( 'Y-m-d' ) ) && $guard++ < 366 ) {
				$base = $base->setTime( 0, 0 )->modify( '+1 day' );
			}
			$day   = $base;
			$count = $n;
			$guard = 0;
			while ( $count > 0 && $guard++ < 732 ) {
				$day = $day->setTime( 0, 0 )->modify( '+1 day' );
				if ( $this->is_working_day( $day->format( 'Y-m-d' ) ) ) {
					$count--;
				}
			}
			return $day;
		}

		return $n > 0 ? $base->setTime( 0, 0 )->modify( '+' . $n . ' days' ) : $base;
	}

	/**
	 * Holiday check (single dates and ranges, optionally recurring every year).
	 *
	 * @param string  $date     Y-m-d.
	 * @param array[] $holidays [ ['from'=>'Y-m-d','to'=>'Y-m-d','recurring'=>bool], ... ] (normalized).
	 */
	public static function is_holiday( string $date, array $holidays ): bool {
		$md = substr( $date, 5 );
		foreach ( $holidays as $h ) {
			$from = (string) ( $h['from'] ?? '' );
			$to   = (string) ( $h['to'] ?? $from );
			if ( '' === $from ) {
				continue;
			}
			if ( '' === $to || $to < $from ) {
				$to = $from;
			}
			if ( ! empty( $h['recurring'] ) ) {
				$f = substr( $from, 5 );
				$t = substr( $to, 5 );
				// A range that spans the year end (e.g. 12-24 → 01-02) wraps around.
				$wraps = substr( $to, 0, 4 ) > substr( $from, 0, 4 ) && $t < $f;
				if ( $wraps ? ( $md >= $f || $md <= $t ) : ( $md >= $f && $md <= $t ) ) {
					return true;
				}
				continue;
			}
			if ( $date >= $from && $date <= $to ) {
				return true;
			}
		}
		return false;
	}

	/* ------------------------------------------------------------------
	 * Internals
	 * ---------------------------------------------------------------- */

	/** A day counts as "working" (for business-day lead time) when its weekday is enabled and it is no holiday. */
	private function is_working_day( string $date ): bool {
		$weekday = (int) ( new \DateTimeImmutable( $date . ' 12:00', $this->tz ) )->format( 'N' );
		return in_array( $weekday, $this->rules['weekdays'], true )
			&& $this->open_hours( $weekday ) !== null
			&& ! self::is_holiday( $date, $this->rules['holidays'] );
	}

	/**
	 * Opening hours for a weekday: [open, close] ('HH:MM'), [] when no hours are configured (= all day),
	 * or null when closed that day.
	 */
	private function open_hours( int $weekday ): ?array {
		$hours = $this->rules['hours'];
		if ( empty( $hours ) ) {
			return array();
		}
		$h = $hours[ $weekday ] ?? null;
		return is_array( $h ) && 2 === count( $h ) ? $h : null;
	}

	/**
	 * Full evaluation of one date.
	 *
	 * @return array ['date','weekday','available'=>bool,'reason'=>string,'slots'=>[...],'booked','capacity','remaining']
	 */
	private function date_info( string $date, \DateTimeImmutable $now, array $booked ): array {
		$r       = $this->rules;
		$noon    = new \DateTimeImmutable( $date . ' 12:00', $this->tz );
		$weekday = (int) $noon->format( 'N' );
		$today   = $now->format( 'Y-m-d' );
		$last    = $this->last_date( $now );

		$day_booked = 0;
		$prefix     = $date . '|';
		foreach ( $booked as $key => $count ) {
			if ( 0 === strpos( (string) $key, $prefix ) ) {
				$day_booked += (int) $count;
			}
		}
		$day_cap = (int) $r['day_capacity'];

		$info = array(
			'date'      => $date,
			'weekday'   => $weekday,
			'available' => false,
			'reason'    => '',
			'slots'     => array(),
			'booked'    => $day_booked,
			'capacity'  => $day_cap,
			'remaining' => $day_cap > 0 ? max( 0, $day_cap - $day_booked ) : null,
		);

		$earliest = $this->earliest( $now );
		$hours    = $this->open_hours( $weekday );

		if ( $date < $today || $date > $last ) {
			$info['reason'] = 'out_of_window';
		} elseif ( $date < $earliest->format( 'Y-m-d' ) ) {
			$info['reason'] = 'lead_time';
		} elseif ( ! in_array( $weekday, $r['weekdays'], true ) || null === $hours ) {
			$info['reason'] = 'weekday';
		} elseif ( self::is_holiday( $date, $r['holidays'] ) ) {
			$info['reason'] = 'holiday';
		} elseif ( $day_cap > 0 && $day_booked >= $day_cap ) {
			$info['reason'] = 'day_full';
		}

		if ( ! $this->uses_slots() ) {
			if ( '' === $info['reason'] && 'hours' === $r['lead_unit'] && $date === $earliest->format( 'Y-m-d' ) && is_array( $hours ) && $hours ) {
				// Same-day pickup with hours lead time: the location must still be open after the earliest moment.
				$close = new \DateTimeImmutable( $date . ' ' . $hours[1], $this->tz );
				if ( $close <= $earliest ) {
					$info['reason'] = 'lead_time';
				}
			}
			$info['available'] = '' === $info['reason'];
			return $info;
		}

		$earliest_ts = $earliest->getTimestamp();
		$buffer      = (int) $r['slot_buffer'] * 60;
		$any         = false;
		foreach ( $r['slots'] as $slot ) {
			if ( ! empty( $slot['weekdays'] ) && ! in_array( $weekday, $slot['weekdays'], true ) ) {
				continue; // Slot does not exist on this weekday at all.
			}
			if ( is_array( $hours ) && $hours && ( $slot['start'] < $hours[0] || $slot['end'] > $hours[1] ) ) {
				continue; // Outside the location's opening hours.
			}
			$capacity = (int) $slot['capacity'];
			if ( $this->capacity_cb ) {
				$capacity = max( 0, (int) call_user_func( $this->capacity_cb, $capacity, $date, $slot ) );
			}
			$count = (int) ( $booked[ $date . '|' . $slot['id'] ] ?? 0 );
			$start = new \DateTimeImmutable( $date . ' ' . $slot['start'], $this->tz );
			$end   = new \DateTimeImmutable( $date . ' ' . $slot['end'], $this->tz );

			$reason = $info['reason'];
			if ( '' === $reason && $start->getTimestamp() - $buffer < $earliest_ts ) {
				$reason = $start->getTimestamp() <= $now->getTimestamp() ? 'started' : 'lead_time';
			}
			if ( '' === $reason && $capacity > 0 && $count >= $capacity ) {
				$reason = 'full';
			}
			$available = '' === $reason;
			$any       = $any || $available;

			$info['slots'][] = array(
				'id'        => $slot['id'],
				'start'     => $slot['start'],
				'end'       => $slot['end'],
				'label'     => $slot['label'],
				'fee'       => (float) $slot['fee'],
				'capacity'  => $capacity,
				'booked'    => $count,
				'remaining' => $capacity > 0 ? max( 0, $capacity - $count ) : null,
				'starts_at' => $start->format( 'c' ),
				'ends_at'   => $end->format( 'c' ),
				'available' => $available,
				'reason'    => $reason,
			);
		}

		if ( '' === $info['reason'] && ! $any ) {
			$info['reason'] = $info['slots'] ? 'slots_unavailable' : 'no_slots';
		}
		$info['available'] = '' === $info['reason'];
		return $info;
	}
}
