<?php

use PagaPress\Modules\Delivery\Availability;
use PagaPress\Modules\Delivery\Config;

class DeliveryAvailabilityTest extends PagaPress_TestCase {

	/** @var DateTimeZone */
	private $tz;

	public function setUp() {
		$this->tz = new DateTimeZone( 'Europe/Amsterdam' );
	}

	private function now( string $local ): DateTimeImmutable {
		return new DateTimeImmutable( $local, $this->tz );
	}

	private function slots(): array {
		return array(
			array( 'id' => 'am', 'start' => '09:00', 'end' => '12:00', 'capacity' => 2 ),
			array( 'id' => 'mid', 'start' => '12:00', 'end' => '15:00', 'capacity' => 0, 'fee' => '2,50' ),
			array( 'id' => 'pm', 'start' => '15:00', 'end' => '18:00', 'capacity' => 3 ),
		);
	}

	private function engine( array $rules = array(), ?callable $cap = null ): Availability {
		return new Availability( array_merge( array( 'slots' => $this->slots(), 'max_days' => 7 ), $rules ), $this->tz, $cap );
	}

	private function date_list( array $dates ): array {
		return array_column( $dates, 'date' );
	}

	private function slot_ids( array $slots ): array {
		return array_column( $slots, 'id' );
	}

	/* --- basics ------------------------------------------------------ */

	public function test_window_and_started_slot_today_excluded() {
		$e     = $this->engine( array( 'max_days' => 3 ) );
		$now   = $this->now( '2026-11-04 10:00' ); // Wednesday.
		$dates = $e->dates( $now, array() );
		$this->assertSame( array( '2026-11-04', '2026-11-05', '2026-11-06', '2026-11-07' ), $this->date_list( $dates ) );
		// 09:00 slot already started → excluded today, available tomorrow.
		$this->assertSame( array( 'mid', 'pm' ), $this->slot_ids( $dates[0]['slots'] ) );
		$this->assertSame( array( 'am', 'mid', 'pm' ), $this->slot_ids( $dates[1]['slots'] ) );
		$this->assertSame( 'slot_unavailable', $e->check( '2026-11-04', 'am', $now, array() ) );
		$all = $e->slots( '2026-11-04', $now, array(), true );
		$this->assertSame( 'started', $all[0]['reason'] );
	}

	public function test_slot_buffer_closes_slot_before_start() {
		$e = $this->engine( array( 'slot_buffer' => 30 ) );
		$this->assertSame( array( 'mid', 'pm' ), $this->slot_ids( $e->slots( '2026-11-04', $this->now( '2026-11-04 08:31' ), array() ) ) );
		$this->assertSame( array( 'am', 'mid', 'pm' ), $this->slot_ids( $e->slots( '2026-11-04', $this->now( '2026-11-04 08:30' ), array() ) ) );
	}

	public function test_now_in_other_timezone_is_converted() {
		$e   = $this->engine();
		$utc = new DateTimeImmutable( '2026-11-04 23:30', new DateTimeZone( 'UTC' ) ); // = 00:30 on the 5th in Amsterdam.
		$this->assertSame( '2026-11-05', $e->dates( $utc, array() )[0]['date'] );
	}

	public function test_max_days_zero_only_today_and_limit() {
		$e = $this->engine( array( 'max_days' => 0 ) );
		$this->assertSame( array( '2026-11-04' ), $this->date_list( $e->dates( $this->now( '2026-11-04 08:00' ), array() ) ) );
		$e = $this->engine( array( 'max_days' => 30 ) );
		$this->assertCount( 5, $e->dates( $this->now( '2026-11-04 08:00' ), array(), 5 ) );
		$this->assertSame( 'date_unavailable', $e->check( '2026-12-31', 'am', $this->now( '2026-11-04 08:00' ), array() ) );
		$this->assertSame( 'date_unavailable', $e->check( '2026-11-03', 'am', $this->now( '2026-11-04 08:00' ), array() ) );
	}

	/* --- cutoff -------------------------------------------------------- */

	public function test_same_day_cutoff() {
		$e = $this->engine( array( 'cutoff' => '11:00' ) );
		$this->assertSame( '2026-11-04', $e->dates( $this->now( '2026-11-04 10:59' ), array() )[0]['date'] );
		$this->assertSame( '2026-11-05', $e->dates( $this->now( '2026-11-04 11:00' ), array() )[0]['date'] );
		$this->assertSame( 'date_unavailable', $e->check( '2026-11-04', 'pm', $this->now( '2026-11-04 11:00' ), array() ) );
		// After the cutoff the next day is fully available (slots measured from the next day's start).
		$this->assertSame( array( 'am', 'mid', 'pm' ), $this->slot_ids( $e->dates( $this->now( '2026-11-04 11:00' ), array() )[0]['slots'] ) );
	}

	public function test_cutoff_with_lead_days() {
		$e = $this->engine( array( 'cutoff' => '14:00', 'lead_value' => 1 ) );
		$this->assertSame( '2026-11-05', $e->dates( $this->now( '2026-11-04 13:00' ), array() )[0]['date'] );
		$this->assertSame( '2026-11-06', $e->dates( $this->now( '2026-11-04 14:30' ), array() )[0]['date'] );
	}

	public function test_cutoff_with_lead_hours() {
		$e = $this->engine( array( 'cutoff' => '20:00', 'lead_value' => 10, 'lead_unit' => 'hours' ) );
		// Before cutoff: 19:00 + 10h = 05:00 next day → all slots tomorrow.
		$this->assertSame( '2026-11-05 05:00', $e->earliest( $this->now( '2026-11-04 19:00' ) )->format( 'Y-m-d H:i' ) );
		// After cutoff: counted from tomorrow 00:00 → 10:00 → morning slot gone.
		$this->assertSame( '2026-11-05 10:00', $e->earliest( $this->now( '2026-11-04 21:00' ) )->format( 'Y-m-d H:i' ) );
		$this->assertSame( array( 'mid', 'pm' ), $this->slot_ids( $e->slots( '2026-11-05', $this->now( '2026-11-04 21:00' ), array() ) ) );
	}

	/* --- lead time ----------------------------------------------------- */

	public function test_lead_hours_excludes_slots_starting_too_early() {
		$e = $this->engine( array( 'lead_value' => 4, 'lead_unit' => 'hours' ) );
		$this->assertSame( array( 'pm' ), $this->slot_ids( $e->slots( '2026-11-04', $this->now( '2026-11-04 10:00' ), array() ) ) );
		$all = $e->slots( '2026-11-04', $this->now( '2026-11-04 10:00' ), array(), true );
		$this->assertSame( 'lead_time', $all[1]['reason'] );
	}

	public function test_lead_hours_across_month_end() {
		$e = $this->engine( array( 'lead_value' => 10, 'lead_unit' => 'hours' ) );
		$this->assertSame( '2026-02-01 06:00', $e->earliest( $this->now( '2026-01-31 20:00' ) )->format( 'Y-m-d H:i' ) );
		$this->assertSame( '2026-02-01', $e->dates( $this->now( '2026-01-31 20:00' ), array() )[0]['date'] );
	}

	public function test_lead_calendar_days_crossing_weekend() {
		$e = $this->engine( array( 'weekdays' => array( 1, 2, 3, 4, 5 ), 'lead_value' => 1 ) );
		// Friday + 1 calendar day = Saturday, not deliverable → Monday.
		$this->assertSame( '2026-11-09', $e->dates( $this->now( '2026-11-06 10:00' ), array() )[0]['date'] );
		// Thursday + 3 calendar days = Sunday → Monday.
		$e = $this->engine( array( 'weekdays' => array( 1, 2, 3, 4, 5 ), 'lead_value' => 3 ) );
		$this->assertSame( '2026-11-09', $e->dates( $this->now( '2026-11-05 10:00' ), array() )[0]['date'] );
	}

	public function test_lead_business_days_crossing_weekend() {
		$rules = array( 'weekdays' => array( 1, 2, 3, 4, 5 ), 'lead_value' => 2, 'business_days' => true );
		$e     = $this->engine( $rules );
		// Friday + 2 business days = Tuesday.
		$this->assertSame( '2026-11-10', $e->dates( $this->now( '2026-11-06 10:00' ), array() )[0]['date'] );
		// Order on Saturday: processing starts Monday, + 2 = Wednesday.
		$this->assertSame( '2026-11-11', $e->dates( $this->now( '2026-11-07 10:00' ), array() )[0]['date'] );
		// Holiday on Monday is skipped too.
		$e = $this->engine( array_merge( $rules, array( 'holidays' => array( array( 'from' => '2026-11-09' ) ) ) ) );
		$this->assertSame( '2026-11-11', $e->dates( $this->now( '2026-11-06 10:00' ), array() )[0]['date'] );
		// Cutoff on Friday afternoon pushes to Saturday → Monday start → Wednesday.
		$e = $this->engine( array_merge( $rules, array( 'cutoff' => '14:00' ) ) );
		$this->assertSame( '2026-11-11', $e->dates( $this->now( '2026-11-06 15:00' ), array() )[0]['date'] );
	}

	/* --- DST ----------------------------------------------------------- */

	public function test_dst_spring_forward_lead_hours() {
		// 2026-03-29: Amsterdam clocks jump 02:00 → 03:00.
		$e        = $this->engine(
			array(
				'lead_value' => 6,
				'lead_unit'  => 'hours',
				'slots'      => array(
					array( 'id' => 'early', 'start' => '04:00', 'end' => '05:00' ),
					array( 'id' => 'five', 'start' => '05:00', 'end' => '06:00' ),
				),
			)
		);
		$now      = $this->now( '2026-03-28 22:00' );
		$earliest = $e->earliest( $now );
		$this->assertSame( '2026-03-29 05:00', $earliest->format( 'Y-m-d H:i' ), '6 elapsed hours across the jump' );
		$this->assertSame( array( 'five' ), $this->slot_ids( $e->slots( '2026-03-29', $now, array() ) ) );
	}

	public function test_dst_days_are_listed_once_in_order() {
		$e = $this->engine( array( 'max_days' => 4 ) );
		$this->assertSame(
			array( '2026-03-28', '2026-03-29', '2026-03-30', '2026-03-31', '2026-04-01' ),
			$this->date_list( $e->dates( $this->now( '2026-03-28 00:30' ), array() ) )
		);
		$this->assertSame(
			array( '2026-10-24', '2026-10-25', '2026-10-26', '2026-10-27', '2026-10-28' ),
			$this->date_list( $e->dates( $this->now( '2026-10-24 00:30' ), array() ) )
		);
	}

	public function test_dst_fall_back_lead_hours() {
		// 2026-10-25: clocks go back 03:00 → 02:00, the night has 25 hours.
		$e = $this->engine( array( 'lead_value' => 4, 'lead_unit' => 'hours' ) );
		$this->assertSame( '2026-10-25 02:00', $e->earliest( $this->now( '2026-10-24 23:00' ) )->format( 'Y-m-d H:i' ) );
		// Slot times on the DST day are local wall-clock times.
		$slots = $e->slots( '2026-10-25', $this->now( '2026-10-24 23:00' ), array() );
		$this->assertSame( '2026-10-25T09:00:00+01:00', $slots[0]['starts_at'] );
	}

	public function test_dst_day_with_lead_days_has_all_slots() {
		$e = $this->engine( array( 'lead_value' => 1 ) );
		$this->assertSame( array( 'am', 'mid', 'pm' ), $this->slot_ids( $e->slots( '2026-03-29', $this->now( '2026-03-28 23:59' ), array() ) ) );
	}

	/* --- holidays ------------------------------------------------------ */

	public function test_single_and_range_holidays() {
		$e = $this->engine(
			array(
				'max_days' => 10,
				'holidays' => array(
					array( 'from' => '2026-12-24', 'to' => '2026-12-26' ),
					array( 'from' => '2026-12-28' ),
					'2026-12-30',
				),
			)
		);
		$dates = $this->date_list( $e->dates( $this->now( '2026-12-23 07:00' ), array() ) );
		$this->assertSame( array( '2026-12-23', '2026-12-27', '2026-12-29', '2026-12-31', '2027-01-01', '2027-01-02' ), $dates );
		$this->assertSame( 'date_unavailable', $e->check( '2026-12-25', 'am', $this->now( '2026-12-23 07:00' ), array() ) );
	}

	public function test_recurring_holidays() {
		$h = array(
			array( 'from' => '2020-01-01', 'recurring' => true ),
			array( 'from' => '2019-12-31', 'to' => '2020-01-02', 'recurring' => true ), // Wraps the year end.
			array( 'from' => '2020-05-01', 'to' => '2020-05-03', 'recurring' => true ),
		);
		$this->assertTrue( Availability::is_holiday( '2027-01-01', $h ) );
		$this->assertTrue( Availability::is_holiday( '2026-12-31', $h ) );
		$this->assertTrue( Availability::is_holiday( '2027-01-02', $h ) );
		$this->assertFalse( Availability::is_holiday( '2027-01-03', $h ) );
		$this->assertTrue( Availability::is_holiday( '2031-05-02', $h ) );
		$this->assertFalse( Availability::is_holiday( '2031-05-04', $h ) );
		$this->assertFalse( Availability::is_holiday( '2026-12-30', $h ) );
		// Non-recurring does not repeat.
		$this->assertFalse( Availability::is_holiday( '2027-12-25', array( array( 'from' => '2026-12-25' ) ) ) );
	}

	/* --- weekdays ------------------------------------------------------ */

	public function test_weekdays_and_weekday_specific_slots() {
		$e     = $this->engine(
			array(
				'weekdays' => array( 2, 6 ), // Tue + Sat.
				'slots'    => array(
					array( 'id' => 'all', 'start' => '09:00', 'end' => '12:00' ),
					array( 'id' => 'sat', 'start' => '13:00', 'end' => '16:00', 'weekdays' => array( 6 ) ),
				),
			)
		);
		$dates = $e->dates( $this->now( '2026-11-02 07:00' ), array() ); // Monday.
		$this->assertSame( array( '2026-11-03', '2026-11-07' ), $this->date_list( $dates ) );
		$this->assertSame( array( 'all' ), $this->slot_ids( $dates[0]['slots'] ) );
		$this->assertSame( array( 'all', 'sat' ), $this->slot_ids( $dates[1]['slots'] ) );
		$this->assertSame( 'invalid_slot', $e->check( '2026-11-03', 'sat', $this->now( '2026-11-02 07:00' ), array() ) );
	}

	/* --- capacity ------------------------------------------------------ */

	public function test_full_slot_and_remaining() {
		$e      = $this->engine();
		$now    = $this->now( '2026-11-04 07:00' );
		$booked = array( '2026-11-05|am' => 2, '2026-11-05|pm' => 1, '2026-11-05|mid' => 40 );
		$slots  = $e->slots( '2026-11-05', $now, $booked );
		$this->assertSame( array( 'mid', 'pm' ), $this->slot_ids( $slots ) );
		$this->assertSame( null, $slots[0]['remaining'], 'unlimited' );
		$this->assertSame( 2, $slots[1]['remaining'] );
		$this->assertSame( 2.5, $slots[0]['fee'] );
		$this->assertSame( 'slot_full', $e->check( '2026-11-05', 'am', $now, $booked ) );
		$this->assertSame( '', $e->check( '2026-11-05', 'pm', $now, $booked ) );
		$all = $e->slots( '2026-11-05', $now, $booked, true );
		$this->assertSame( 'full', $all[0]['reason'] );
	}

	public function test_all_slots_full_removes_date_but_check_reports_slot_full() {
		$e = $this->engine(
			array(
				'slots' => array(
					array( 'id' => 'a', 'start' => '09:00', 'end' => '12:00', 'capacity' => 1 ),
					array( 'id' => 'b', 'start' => '12:00', 'end' => '15:00', 'capacity' => 1 ),
				),
			)
		);
		$now    = $this->now( '2026-11-04 07:00' );
		$booked = array( '2026-11-05|a' => 1, '2026-11-05|b' => 1 );
		$this->assertNotContains( '2026-11-05', $this->date_list( $e->dates( $now, $booked ) ) );
		$this->assertSame( 'slot_full', $e->check( '2026-11-05', 'a', $now, $booked ) );
		$this->assertSame( 'date_unavailable', $e->check( '2026-11-05', '', $now, $booked ) );
	}

	public function test_day_capacity() {
		$e      = $this->engine( array( 'day_capacity' => 3 ) );
		$now    = $this->now( '2026-11-04 07:00' );
		$booked = array( '2026-11-05|am' => 1, '2026-11-05|pm' => 2 );
		$this->assertNotContains( '2026-11-05', $this->date_list( $e->dates( $now, $booked ) ) );
		$this->assertSame( 'day_full', $e->check( '2026-11-05', 'mid', $now, $booked ) );
		// Date-only mode (slots off) uses the day capacity as well.
		$e = $this->engine( array( 'use_slots' => false, 'day_capacity' => 2 ) );
		$this->assertSame( 'day_full', $e->check( '2026-11-05', '', $now, array( '2026-11-05|' => 2 ) ) );
		$dates = $e->dates( $now, array( '2026-11-05|' => 1 ) );
		$this->assertSame( 1, $dates[1]['remaining'] );
		$this->assertSame( array(), $dates[1]['slots'] );
	}

	public function test_capacity_callback() {
		$e = $this->engine(
			array(),
			static function ( $cap, $date, $slot ) {
				return 'am' === $slot['id'] && '2026-11-05' === $date ? 5 : $cap;
			}
		);
		$slots = $e->slots( '2026-11-05', $this->now( '2026-11-04 07:00' ), array( '2026-11-05|am' => 2 ) );
		$this->assertSame( 3, $slots[0]['remaining'] );
	}

	public function test_slot_required() {
		$e   = $this->engine();
		$now = $this->now( '2026-11-04 07:00' );
		$this->assertSame( 'slot_required', $e->check( '2026-11-05', '', $now, array(), true ) );
		$this->assertSame( '', $e->check( '2026-11-05', '', $now, array(), false ) );
		$this->assertSame( 'invalid_date', $e->check( '2026-02-30', 'am', $now, array() ) );
		$this->assertSame( 'invalid_slot', $e->check( '2026-11-05', 'nope', $now, array() ) );
	}

	public function test_slots_disabled_means_date_only() {
		$e = $this->engine( array( 'use_slots' => false ) );
		$this->assertFalse( $e->uses_slots() );
		$this->assertSame( '', $e->check( '2026-11-05', 'whatever', $this->now( '2026-11-04 07:00' ), array() ) );
	}

	/* --- pickup -------------------------------------------------------- */

	public function test_pickup_location_hours_lead_and_slots() {
		$settings = array( 'max_days' => 6, 'slots_enabled' => true, 'cutoff' => '' );
		$config   = Config::sanitize(
			array(
				'holidays'  => array( array( 'from' => '2026-11-07' ) ),
				'locations' => array(
					array(
						'name'       => 'Shop',
						'lead_hours' => 2,
						'hours'      => array(
							1 => array( 'open' => '09:00', 'close' => '17:00' ),
							2 => array( 'open' => '09:00', 'close' => '17:00' ),
							3 => array( 'open' => '09:00', 'close' => '17:00' ),
							4 => array( 'open' => '09:00', 'close' => '17:00' ),
							5 => array( 'open' => '09:00', 'close' => '13:00' ),
							6 => array( 'open' => '10:00', 'close' => '14:00' ),
							7 => array( 'closed' => true ),
						),
						'slots'      => array(
							array( 'start' => '09:00', 'end' => '11:00', 'capacity' => 4 ),
							array( 'start' => '11:00', 'end' => '13:00', 'capacity' => 4 ),
							array( 'start' => '15:00', 'end' => '17:00', 'capacity' => 4 ),
						),
					),
				),
			)
		);
		$loc   = $config['locations'][0];
		$e     = new Availability( Config::pickup_rules( $settings, $config, $loc ), $this->tz );
		$now   = $this->now( '2026-11-04 09:30' ); // Wednesday.
		$dates = $e->dates( $now, array() );
		// Wed, Thu, Fri; Sat is a holiday, Sun closed, Mon, Tue.
		$this->assertSame( array( '2026-11-04', '2026-11-05', '2026-11-06', '2026-11-09', '2026-11-10' ), $this->date_list( $dates ) );
		// Today: 09:30 + 2h preparation = 11:30 → only the 15:00 slot.
		$this->assertCount( 1, $dates[0]['slots'] );
		$this->assertSame( '15:00', $dates[0]['slots'][0]['start'] );
		// Friday closes at 13:00, so the 15:00 slot does not exist then.
		$this->assertCount( 2, $dates[2]['slots'] );
		$this->assertSame( 'loc1-s', substr( $dates[2]['slots'][0]['id'], 0, 6 ) );
	}

	public function test_pickup_date_only_same_day_after_closing() {
		$loc = array( 'lead_hours' => 3, 'hours' => array( 3 => array( '09:00', '17:00' ), 4 => array( '09:00', '17:00' ) ) );
		$e   = new Availability( Config::pickup_rules( array( 'slots_enabled' => false ), array(), $loc ), $this->tz );
		$this->assertSame( '2026-11-04', $e->dates( $this->now( '2026-11-04 13:00' ), array() )[0]['date'] );
		$this->assertSame( '2026-11-05', $e->dates( $this->now( '2026-11-04 14:30' ), array() )[0]['date'] );
	}

	/* --- config -------------------------------------------------------- */

	public function test_config_sanitize() {
		$c = Config::sanitize(
			array(
				'slots'     => array(
					array( 'id' => 'a', 'start' => '9:00', 'end' => '12:00', 'capacity' => '-3', 'fee' => 'x' ),
					array( 'id' => 'a', 'start' => '12:00', 'end' => '11:00' ), // end before start → dropped.
					array( 'id' => 'a', 'start' => '13:00', 'end' => '14:00', 'weekdays' => array( '1', '9', 'x', 3 ) ),
					array( 'start' => '25:00', 'end' => '26:00' ),
					'junk',
				),
				'locations' => array(
					array( 'name' => '' ),
					array( 'id' => 'Main Store!', 'name' => '<b>Main</b>', 'slots' => array( array( 'id' => 'a', 'start' => '10:00', 'end' => '11:00' ) ) ),
				),
				'holidays'  => array( array( 'from' => '2026-12-25', 'to' => '2026-12-20', 'recurring' => '1' ), array( 'from' => 'nope' ) ),
			)
		);
		$this->assertCount( 2, $c['slots'] );
		$this->assertSame( '09:00', $c['slots'][0]['start'] );
		$this->assertSame( 0, $c['slots'][0]['capacity'] );
		$this->assertSame( 0.0, $c['slots'][0]['fee'] );
		$this->assertTrue( 'a' !== $c['slots'][1]['id'], 'duplicate id renamed' );
		$this->assertSame( array( 1, 3 ), $c['slots'][1]['weekdays'] );
		$this->assertCount( 1, $c['locations'] );
		$this->assertSame( 'mainstore', $c['locations'][0]['id'] );
		$this->assertSame( 'Main', $c['locations'][0]['name'] );
		$this->assertTrue( 'a' !== $c['locations'][0]['slots'][0]['id'], 'slot ids unique across locations' );
		$this->assertSame( array( array( 'from' => '2026-12-25', 'to' => '2026-12-25', 'recurring' => true, 'label' => '' ) ), $c['holidays'] );
		$this->assertSame( $c, Config::sanitize( $c ), 'idempotent' );
	}

	public function test_time_and_date_helpers() {
		$this->assertSame( '09:05', Config::time( '9:05' ) );
		$this->assertSame( '', Config::time( '9:5' ) );
		$this->assertSame( '', Config::time( '23:60' ) );
		$this->assertTrue( Config::is_date( '2028-02-29' ) );
		$this->assertFalse( Config::is_date( '2027-02-29' ) );
		$this->assertFalse( Config::is_date( '2027-1-01' ) );
		$this->assertSame( "09:00\u{2013}12:00", Config::slot_label( array( 'start' => '09:00', 'end' => '12:00' ) ) );
		$this->assertSame( 'Morning', Config::slot_label( array( 'start' => '09:00', 'end' => '12:00', 'label' => 'Morning' ) ) );
	}

	public function test_context_for_rate() {
		$s = array( 'dates_enabled' => true, 'pickup_enabled' => true, 'methods_mode' => 'all' );
		$this->assertSame( 'delivery', Config::context_for_rate( 'flat_rate:1', $s, true ) );
		$this->assertSame( 'pickup', Config::context_for_rate( 'local_pickup:4', $s, true ) );
		$this->assertSame( 'pickup', Config::context_for_rate( 'pickup_location:0', $s, true ) );
		$this->assertSame( 'none', Config::context_for_rate( 'pickup_location:0', $s, false ), 'no locations' );
		$this->assertSame( 'none', Config::context_for_rate( '', $s, true ) );
		$s['methods_mode'] = 'selected';
		$s['methods']      = array( 'free_shipping', 'flat_rate:7' );
		$this->assertSame( 'none', Config::context_for_rate( 'flat_rate:1', $s, true ) );
		$this->assertSame( 'delivery', Config::context_for_rate( 'flat_rate:7', $s, true ) );
		$this->assertSame( 'delivery', Config::context_for_rate( 'free_shipping:2', $s, true ) );
		$s['dates_enabled'] = false;
		$this->assertSame( 'none', Config::context_for_rate( 'free_shipping:2', $s, true ) );
	}

	public function test_group_by_week() {
		$dates  = array( array( 'date' => '2026-11-05' ), array( 'date' => '2026-11-08' ), array( 'date' => '2026-11-09' ), array( 'date' => '2026-11-23' ) );
		$groups = Config::group_by_week( $dates, '2026-11-04' );
		$this->assertCount( 3, $groups );
		$this->assertSame( '2026-11-02', $groups[0]['monday'] );
		$this->assertSame( 0, $groups[0]['offset'] );
		$this->assertCount( 2, $groups[0]['dates'] );
		$this->assertSame( 1, $groups[1]['offset'] );
		$this->assertSame( 3, $groups[2]['offset'] );
	}
}
