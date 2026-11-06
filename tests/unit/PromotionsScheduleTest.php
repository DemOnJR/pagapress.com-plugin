<?php

use PagaPress\Modules\Promotions\CartContext;
use PagaPress\Modules\Promotions\Engine;
use PagaPress\Modules\Promotions\RuleSchema;
use PagaPress\Modules\Promotions\Schedule;

class PromotionsScheduleTest extends PagaPress_TestCase {

	private function at( string $utc ): int {
		return ( new DateTimeImmutable( $utc, new DateTimeZone( 'UTC' ) ) )->getTimestamp();
	}

	public function test_window_uses_store_timezone() {
		$s = RuleSchema::normalize( array( 'schedule' => array( 'start' => '2026-11-27 00:00', 'end' => '2026-11-30 23:59' ) ) )['schedule'];
		// 23:30 UTC on the 26th is already 00:30 on the 27th in Berlin (UTC+1), but not yet in New York.
		$now = $this->at( '2026-11-26 23:30' );
		$this->assertSame( 'active', Schedule::status( $s, $now, 'Europe/Berlin' ) );
		$this->assertSame( 'scheduled', Schedule::status( $s, $now, 'America/New_York' ) );
		$this->assertSame( 'scheduled', Schedule::status( $s, $now, 'UTC' ) );
		$this->assertSame( 'expired', Schedule::status( $s, $this->at( '2026-12-01 00:00' ), 'Europe/Berlin' ) );
		$this->assertSame( 'active', Schedule::status( $s, $this->at( '2026-12-01 00:00' ), 'America/New_York' ) );
	}

	public function test_offset_timezone_strings() {
		$s = array( 'start' => '2026-06-01 09:00', 'end' => '', 'days' => array(), 'from' => '', 'to' => '' );
		$this->assertSame( 'active', Schedule::status( $s, $this->at( '2026-06-01 07:30' ), '+02:00' ) );
		$this->assertSame( 'scheduled', Schedule::status( $s, $this->at( '2026-06-01 06:30' ), '+02:00' ) );
		$this->assertSame( 'active', Schedule::status( $s, $this->at( '2026-06-01 09:00' ), 'Not/AZone' ), 'invalid tz falls back to UTC' );
	}

	public function test_weekdays_and_hours() {
		// Fridays 17:00–20:00 in Paris. 2026-11-06 is a Friday.
		$s = RuleSchema::normalize( array( 'schedule' => array( 'days' => array( 5 ), 'from' => '17:00', 'to' => '20:00' ) ) )['schedule'];
		$this->assertSame( 'active', Schedule::status( $s, $this->at( '2026-11-06 16:30' ), 'Europe/Paris' ) ); // 17:30 local.
		$this->assertSame( 'off_hours', Schedule::status( $s, $this->at( '2026-11-06 19:30' ), 'Europe/Paris' ) ); // 20:30 local.
		$this->assertSame( 'off_day', Schedule::status( $s, $this->at( '2026-11-07 16:30' ), 'Europe/Paris' ) ); // Saturday.
	}

	public function test_overnight_window_belongs_to_start_day() {
		// Saturday 22:00 → Sunday 02:00 (store UTC).
		$s = RuleSchema::normalize( array( 'schedule' => array( 'days' => array( 6 ), 'from' => '22:00', 'to' => '02:00' ) ) )['schedule'];
		$this->assertSame( 'active', Schedule::status( $s, $this->at( '2026-11-07 23:00' ), 'UTC' ) );
		$this->assertSame( 'active', Schedule::status( $s, $this->at( '2026-11-08 01:30' ), 'UTC' ), 'Sunday 01:30 is still Saturday night' );
		$this->assertSame( 'off_day', Schedule::status( $s, $this->at( '2026-11-08 23:00' ), 'UTC' ) );
		$this->assertSame( 'off_hours', Schedule::status( $s, $this->at( '2026-11-07 12:00' ), 'UTC' ) );
	}

	public function test_engine_skips_scheduled_rule_with_reason() {
		$rules = RuleSchema::compile(
			array(
				array(
					'id'       => 1,
					'name'     => 'BF',
					'type'     => 'cart',
					'discount' => array( 'type' => 'percent', 'value' => 20 ),
					'schedule' => array( 'start' => '2026-11-27 00:00' ),
				),
			)
		)['rules'];
		$ctx = CartContext::from_array(
			array(
				'lines'    => array( 'a' => array( 'product_id' => 1, 'price' => 10, 'qty' => 1 ) ),
				'now'      => $this->at( '2026-11-26 22:00' ),
				'timezone' => 'Asia/Tokyo',
			)
		);
		$res = ( new Engine() )->run( $ctx, $rules );
		$this->assertEquals( 2.0, $res['coupons'][1]['total'], 'already the 27th in Tokyo' );
		$ctx->timezone = 'UTC';
		$res           = ( new Engine() )->run( $ctx, $rules );
		$this->assertSame( 'schedule:scheduled', $res['trace'][0]['reason'] );
	}

	public function test_end_timestamp_for_countdown() {
		$s = RuleSchema::normalize( array( 'schedule' => array( 'end' => '2026-12-01 00:00' ) ) )['schedule'];
		$this->assertSame( $this->at( '2026-11-30 23:00' ), Schedule::end_ts( $s, 'Europe/Berlin' ) );
		$this->assertSame( 0, Schedule::end_ts( array( 'end' => '' ), 'UTC' ) );
	}
}
