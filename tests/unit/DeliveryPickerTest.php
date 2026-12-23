<?php
/**
 * Classic checkout where the theme never drew the date picker.
 */

use PagaPress\Modules\Delivery\Schedule;
use PagaPress\Modules\Delivery\Service;

class DeliveryPickerTest extends PagaPress_TestCase {

	public function test_picker_is_missing_only_without_any_trace_of_it(): void {
		$this->assertTrue( Schedule::picker_missing( array( 'billing_email' => 'a@example.com' ) ) );
		$this->assertFalse( Schedule::picker_missing( array( 'pagapress_delivery_hook' => '1' ) ), 'the hook ran, even with nothing to choose yet' );
		$this->assertFalse( Schedule::picker_missing( array( 'pagapress_delivery_present' => '1' ) ), 'picker printed by custom code' );
		$this->assertFalse( Schedule::picker_missing( array( 'pagapress_delivery_date' => '2027-01-04' ) ), 'a posted date is checked as usual' );
	}

	public function test_warning_lasts_14_days(): void {
		$day = 24 * HOUR_IN_SECONDS;
		$now = 100 * $day;
		$this->assertFalse( Schedule::no_picker_recent( 0, $now ), 'never happened' );
		$this->assertTrue( Schedule::no_picker_recent( $now, $now ) );
		$this->assertTrue( Schedule::no_picker_recent( $now - 14 * $day + 1, $now ) );
		$this->assertFalse( Schedule::no_picker_recent( $now - 14 * $day, $now ) );
	}

	/** Asking for a date nobody can choose would only confuse the shopper. */
	public function test_message_when_no_date_can_be_chosen(): void {
		$nowhere = array( 'type' => 'pickup', 'zone' => '', 'location_id' => '' ); // No place chosen: no dates.
		$this->assertSame( 'There are no pickup dates available at the moment. Please contact us.', Service::error_message( 'date_required', $nowhere ) );
		$this->assertSame( 'There are no pickup dates available at the moment. Please contact us.', Service::error_message( 'date_unavailable', $nowhere ) );
		$this->assertSame( 'Please choose a pickup location.', Service::error_message( 'location_required', $nowhere ) );
	}
}
