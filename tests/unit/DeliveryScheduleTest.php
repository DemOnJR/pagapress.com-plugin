<?php

use PagaPress\Modules\Delivery\Schedule;

class DeliveryScheduleTest extends PagaPress_TestCase {

	public function test_month_accepts_only_real_months() {
		$this->assertSame( '2027-01', Schedule::month( '2027-01', '2026-12' ) );
		$this->assertSame( '2026-12', Schedule::month( '2027-13', '2026-12' ) );
		$this->assertSame( '2026-12', Schedule::month( '2027-1', '2026-12' ) );
		$this->assertSame( '2026-12', Schedule::month( array( 'x' ), '2026-12' ) );
		$this->assertSame( '2026-12', Schedule::month( "2027-01' OR 1=1", '2026-12' ) );
	}

	public function test_shift_crosses_year_ends() {
		$this->assertSame( '2027-01', Schedule::shift( '2026-12', 1 ) );
		$this->assertSame( '2026-12', Schedule::shift( '2027-01', -1 ) );
		$this->assertSame( '2025-11', Schedule::shift( '2026-12', -13 ) );
		$this->assertSame( '2026-12', Schedule::shift( '2026-12', 0 ) );
	}

	public function test_bounds_handle_leap_february() {
		$this->assertSame( array( '2028-02-01', '2028-02-29' ), Schedule::bounds( '2028-02' ) );
		$this->assertSame( array( '2027-02-01', '2027-02-28' ), Schedule::bounds( '2027-02' ) );
	}

	public function test_grid_monday_start() {
		// December 2026 starts on a Tuesday and ends on a Thursday.
		$weeks = Schedule::grid( '2026-12', 1 );
		$this->assertSame( 5, count( $weeks ) );
		$this->assertSame( '2026-11-30', $weeks[0][0]['date'] );
		$this->assertSame( false, $weeks[0][0]['in_month'] );
		$this->assertSame( 1, $weeks[0][0]['weekday'] );
		$this->assertSame( '2026-12-01', $weeks[0][1]['date'] );
		$this->assertSame( true, $weeks[0][1]['in_month'] );
		$this->assertSame( '2027-01-03', $weeks[4][6]['date'] );
		foreach ( $weeks as $week ) {
			$this->assertSame( 7, count( $week ) );
		}
	}

	public function test_grid_sunday_start_and_exact_fit() {
		$weeks = Schedule::grid( '2026-12', 0 );
		$this->assertSame( '2026-11-29', $weeks[0][0]['date'] );
		$this->assertSame( 7, $weeks[0][0]['weekday'] );
		// February 2027 is exactly four Monday-to-Sunday weeks.
		$feb = Schedule::grid( '2027-02', 1 );
		$this->assertSame( 4, count( $feb ) );
		$this->assertSame( '2027-02-01', $feb[0][0]['date'] );
		$this->assertSame( '2027-02-28', $feb[3][6]['date'] );
	}

	public function test_grid_has_every_day_once() {
		$dates = array();
		foreach ( Schedule::grid( '2027-03', 1 ) as $week ) {
			foreach ( $week as $cell ) {
				if ( $cell['in_month'] ) {
					$dates[] = $cell['date'];
				}
			}
		}
		$this->assertSame( 31, count( $dates ) );
		$this->assertSame( 31, count( array_unique( $dates ) ) );
	}

	public function test_day_totals_split_by_type() {
		$totals = Schedule::day_totals(
			array(
				array( 'date' => '2026-12-21', 'type' => 'delivery' ),
				array( 'date' => '2026-12-21', 'type' => 'pickup' ),
				array( 'date' => '2026-12-21', 'type' => 'delivery' ),
				array( 'date' => '2026-12-22', 'type' => 'pickup' ),
				array( 'type' => 'pickup' ),
			)
		);
		$this->assertSame( array( 'delivery' => 2, 'pickup' => 1 ), $totals['2026-12-21'] );
		$this->assertSame( array( 'delivery' => 0, 'pickup' => 1 ), $totals['2026-12-22'] );
		$this->assertSame( 2, count( $totals ) );
	}

	public function test_pick_list_adds_up_and_sorts() {
		$list = Schedule::pick_list(
			array(
				array( 'id' => 7, 'name' => 'Rye loaf', 'sku' => 'RYE', 'qty' => 2 ),
				array( 'id' => 3, 'name' => 'baguette', 'sku' => 'BAG', 'qty' => 1 ),
				array( 'id' => 7, 'name' => 'Rye loaf', 'sku' => 'RYE', 'qty' => 3 ),
				array( 'id' => 0, 'name' => 'Custom Cake', 'qty' => 1 ),
				array( 'id' => 0, 'name' => 'custom cake', 'qty' => 1 ),
				array( 'id' => 9, 'name' => 'Refunded', 'qty' => 0 ),
				array( 'id' => 9, 'name' => '', 'qty' => 4 ),
			)
		);
		$this->assertSame( array( 'baguette', 'Custom Cake', 'Rye loaf' ), array_column( $list, 'name' ) );
		$this->assertSame( 5.0, $list[2]['qty'] );
		$this->assertSame( 2.0, $list[1]['qty'] );
		$this->assertSame( 'RYE', $list[2]['sku'] );
	}

	public function test_csv_quotes_and_defuses_formulas() {
		$csv = Schedule::csv(
			array(
				array( 'Name', 'Note' ),
				array( 'Ann "Annie" Lee', "two\nlines" ),
				array( '=HYPERLINK("http://x")', '+31 6 1234' ),
				array( '-12.50', '@home' ),
			)
		);
		$lines = explode( "\r\n", trim( $csv ) );
		$this->assertSame( '"Name","Note"', $lines[0] );
		$this->assertSame( '"Ann ""Annie"" Lee","two lines"', $lines[1] );
		$this->assertSame( '"\'=HYPERLINK(""http://x"")","\'+31 6 1234"', $lines[2] );
		// A plain negative number stays a number.
		$this->assertSame( '"-12.50","\'@home"', $lines[3] );
	}

	public function test_target_round_trip() {
		$this->assertSame( 'delivery|am', Schedule::target_value( 'delivery', 'ignored', 'am' ) );
		$this->assertSame( 'pickup:shop-1|', Schedule::target_value( 'pickup', 'shop-1', '' ) );
		$this->assertSame( array( 'type' => 'delivery', 'location_id' => '', 'slot_id' => 'am' ), Schedule::target( 'delivery|am' ) );
		$this->assertSame( array( 'type' => 'pickup', 'location_id' => 'shop-1', 'slot_id' => '' ), Schedule::target( 'pickup:shop-1|' ) );
		$this->assertSame( array( 'type' => 'pickup', 'location_id' => 'shop_2', 'slot_id' => 'p-9' ), Schedule::target( 'pickup:shop_2|p-9' ) );
	}

	public function test_target_rejects_malformed_values() {
		foreach ( array( '', 'delivery', 'pickup|am', 'pickup:|am', 'courier|am', 'delivery|a b', 'delivery|am|x', array( 'delivery|am' ), 'delivery|<script>' ) as $bad ) {
			$this->assertSame( null, Schedule::target( $bad ) );
		}
	}

	public function test_express_only_skips_missing_choice_errors() {
		foreach ( array( 'date_required', 'slot_required', 'location_required' ) as $code ) {
			$this->assertSame( true, Schedule::express_skippable( $code ) );
		}
		foreach ( array( '', 'slot_full', 'day_full', 'date_unavailable', 'invalid_slot', 'slot_unavailable', 'invalid_date', 'busy' ) as $code ) {
			$this->assertSame( false, Schedule::express_skippable( $code ) );
		}
	}
}
