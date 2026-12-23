<?php
/**
 * Extra preparation days, the reason for a late first date, and the plain order metas.
 */

use PagaPress\Modules\Delivery\Availability;
use PagaPress\Modules\Delivery\PrepDays;
use PagaPress\Modules\Delivery\Service;

class DeliveryPrepDaysTest extends PagaPress_TestCase {

	/** Tuesday 22 December 2026, 10:00 in the shop. */
	private function now(): DateTimeImmutable {
		return new DateTimeImmutable( '2026-12-22 10:00', new DateTimeZone( 'Europe/London' ) );
	}

	private function engine( array $rules ): Availability {
		return new Availability( $rules + array( 'lead_value' => 1, 'max_days' => 7 ), new DateTimeZone( 'Europe/London' ) );
	}

	private function first( array $rules ): string {
		$dates = $this->engine( $rules )->dates( $this->now(), array() );
		return $dates ? $dates[0]['date'] : '';
	}

	public function test_extra_days_are_added_to_the_lead_time(): void {
		$this->assertSame( '2026-12-23', $this->first( array() ) );
		$this->assertSame( '2026-12-28', $this->first( array( 'extra_days' => 5 ) ) );
		// No lead time at all: whole days from today.
		$this->assertSame( '2026-12-24', $this->first( array( 'lead_value' => 0, 'extra_days' => 2 ) ) );
		// A lead time in hours keeps its hours.
		$this->assertSame( '2026-12-24 12:00', $this->engine( array( 'lead_unit' => 'hours', 'lead_value' => 2, 'extra_days' => 2 ) )->earliest( $this->now() )->format( 'Y-m-d H:i' ) );
	}

	public function test_extra_days_skip_closed_days_when_working_days_are_counted(): void {
		$rules = array(
			'business_days' => true,
			'weekdays'      => array( 1, 2, 3, 4, 5 ),
			'holidays'      => array( array( 'from' => '2026-12-25' ) ),
			'extra_days'    => 3,
		);
		// Lead 1 = Wed 23; then Thu 24, Mon 28, Tue 29.
		$this->assertSame( '2026-12-29', $this->first( $rules ) );
	}

	public function test_the_window_moves_with_a_slow_product(): void {
		$engine = $this->engine( array( 'extra_days' => 30 ) );
		$this->assertSame( '2027-01-28', $engine->last_date( $this->now() ) );
		$this->assertSame( 7, count( $engine->dates( $this->now(), array() ) ), 'as many dates to choose as without the product' );
		$this->assertSame( 'date_unavailable', $engine->check( '2026-12-24', '', $this->now(), array() ), 'too early is refused' );
		$this->assertSame( '', $engine->check( '2027-01-22', '', $this->now(), array() ) );
		$this->assertSame( '2026-12-29', $this->engine( array() )->last_date( $this->now() ) );
	}

	public function test_only_a_later_first_date_is_explained(): void {
		$this->assertSame( '', Availability::delay_reason( '2026-12-23', '2026-12-23', '2026-12-23', '2026-12-23' ) );
		$this->assertSame( 'cutoff', Availability::delay_reason( '2026-12-24', '2026-12-23', '2026-12-24', '2026-12-23' ) );
		$this->assertSame( 'extra', Availability::delay_reason( '2026-12-29', '2026-12-23', '2026-12-24', '2026-12-28' ), 'the stronger reason' );
		$this->assertSame( '', Availability::delay_reason( '2026-12-24', '2026-12-23', '2026-12-23', '2026-12-23' ), 'something else moved it' );
		$this->assertSame( '', Availability::delay_reason( '', '2026-12-23', '', '' ) );
	}

	public function test_why_no_date_is_left(): void {
		$why = function ( array $rules, array $booked = array() ) {
			return $this->engine( $rules )->blocked_reason( $this->now(), $booked );
		};
		$this->assertSame( 'weekdays', $why( array( 'weekdays' => array() ) ) );
		$this->assertSame( 'closed', $why( array( 'holidays' => array( array( 'from' => '2026-12-22', 'to' => '2027-01-31' ) ) ) ) );
		$this->assertSame( 'lead', $why( array( 'lead_value' => 20 ) ) );
		$booked = array();
		for ( $d = 22; $d <= 29; $d++ ) {
			$booked[ '2026-12-' . $d . '|' ] = 1;
		}
		$this->assertSame( 'full', $why( array( 'day_capacity' => 1, 'lead_value' => 0 ), $booked ) );
	}

	public function test_the_slowest_product_counts(): void {
		$this->assertSame( 0, PrepDays::clean( '' ) );
		$this->assertSame( 0, PrepDays::clean( '-3' ) );
		$this->assertSame( 0, PrepDays::clean( 'soon' ) );
		$this->assertSame( 365, PrepDays::clean( '9000' ) );
		$this->assertSame(
			array( 'days' => 5, 'name' => 'Oak table' ),
			PrepDays::largest( array( array( 'name' => 'Cup', 'days' => '2' ), array( 'name' => 'Oak table', 'days' => '5' ), array( 'name' => 'Spoon', 'days' => '' ) ) )
		);
		$this->assertSame( array( 'days' => 0, 'name' => '' ), PrepDays::largest( array() ) );
	}

	public function test_plain_metas_say_only_what_applies(): void {
		$this->assertSame(
			array( '_paga_delivery_date' => '2026-12-28', '_paga_delivery_time' => '', '_paga_delivery_type' => 'delivery', '_paga_delivery_location' => '' ),
			Service::plain_meta( array( 'type' => 'delivery', 'date' => '2026-12-28', 'location_label' => 'Old shop' ) )
		);
		$pickup = Service::plain_meta( array( 'type' => 'pickup', 'date' => '2026-12-28', 'location_label' => 'High Street' ) );
		$this->assertSame( 'High Street', $pickup['_paga_delivery_location'] );
		$this->assertSame( 'pickup', $pickup['_paga_delivery_type'] );
		$this->assertSame( array( '', '', '', '' ), array_values( Service::plain_meta( array() ) ), 'a removed date removes all four' );
	}
}
