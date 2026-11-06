<?php

use PagaPress\Modules\Recovery\Sequence;
use PagaPress\Modules\Recovery\Rules;

class RecoverySequenceTest extends PagaPress_TestCase {

	private function steps() {
		return Sequence::normalize( Sequence::defaults() );
	}

	public function test_normalize() {
		$steps = Sequence::normalize( array( array( 'enabled' => '1', 'delay' => '2', 'unit' => 'days', 'coupon' => 'no' ), 'junk' ) );
		$this->assertCount( 5, $steps );
		$this->assertTrue( $steps[1]['enabled'] );
		$this->assertFalse( $steps[1]['coupon'] );
		$this->assertSame( 2880, $steps[1]['delay_minutes'] );
		$this->assertFalse( $steps[2]['enabled'] );
		$this->assertSame( 'minutes', Sequence::normalize( array( array( 'unit' => 'weeks' ) ) )[1]['unit'] );
		$this->assertSame( 3, Sequence::enabled_count( $this->steps() ) );
	}

	public function test_defaults_are_1h_24h_72h() {
		$s = $this->steps();
		$this->assertSame( 60, $s[1]['delay_minutes'] );
		$this->assertSame( 1440, $s[2]['delay_minutes'] );
		$this->assertSame( 4320, $s[3]['delay_minutes'] );
		$this->assertTrue( $s[3]['coupon'] );
		$this->assertFalse( $s[4]['enabled'] );
	}

	public function test_next_send_from_abandonment() {
		$s   = $this->steps();
		$abd = 1700000000;
		$this->assertSame( array( 'step' => 1, 'ts' => $abd + 3600 ), Sequence::next_send( $s, 1, $abd ) );
		$this->assertSame( array( 'step' => 2, 'ts' => $abd + 86400 ), Sequence::next_send( $s, 2, $abd, $abd + 3600 ) );
		$this->assertSame( null, Sequence::next_send( $s, 4, $abd ) );
	}

	public function test_next_send_skips_disabled_steps() {
		$s               = $this->steps();
		$s[2]['enabled'] = false;
		$this->assertSame( 3, Sequence::next_send( $s, 2, 1000 )['step'] );
		$this->assertSame( 0, Sequence::next_enabled( $s, 4 ) );
	}

	public function test_next_send_enforces_min_gap_after_outage() {
		$s   = $this->steps();
		$abd = 1700000000;
		// Scheduler was down for 3 days: step 1 went out at abd+3d, step 2 must not follow immediately.
		$sent = $abd + 3 * 86400;
		$next = Sequence::next_send( $s, 2, $abd, $sent );
		$this->assertSame( $sent + Sequence::MIN_GAP, $next['ts'] );
	}

	public function test_holdout_never_schedules() {
		$this->assertSame( null, Sequence::next_send( $this->steps(), 1, 1000, 0, true ) );
	}

	public function test_holdout_assignment() {
		$this->assertFalse( Sequence::is_holdout( 'cart-1', 0 ) );
		$this->assertTrue( Sequence::is_holdout( 'cart-1', 100 ) );
		$this->assertSame( Sequence::is_holdout( 'cart-77|s', 30 ), Sequence::is_holdout( 'cart-77|s', 30 ), 'deterministic' );
		$hits = 0;
		for ( $i = 0; $i < 2000; $i++ ) {
			$hits += Sequence::is_holdout( 'cart-' . $i . '|salt', 20 ) ? 1 : 0;
		}
		$this->assertTrue( $hits > 300 && $hits < 500, 'about 20% in holdout, got ' . $hits );
	}

	public function test_quiet_hours() {
		$day = 1700006400 - ( 1700006400 % 86400 ); // 00:00 UTC.
		// Window 21 -> 9 local, UTC.
		$this->assertSame( $day + 9 * 3600, Sequence::apply_quiet_hours( $day + 3 * 3600, 21, 9, 0 ), '03:00 to 09:00' );
		$this->assertSame( $day + 86400 + 9 * 3600, Sequence::apply_quiet_hours( $day + 22 * 3600, 21, 9, 0 ), '22:00 to next day 09:00' );
		$this->assertSame( $day + 12 * 3600, Sequence::apply_quiet_hours( $day + 12 * 3600, 21, 9, 0 ), 'noon untouched' );
		// Local timezone UTC+2: 07:00 UTC = 09:00 local is allowed; 06:00 UTC = 08:00 local is pushed to 07:00 UTC.
		$this->assertSame( $day + 7 * 3600, Sequence::apply_quiet_hours( $day + 6 * 3600, 21, 9, 7200 ) );
		$this->assertSame( $day + 7 * 3600, Sequence::apply_quiet_hours( $day + 7 * 3600, 21, 9, 7200 ) );
		// Non-wrapping window 12 -> 14.
		$this->assertSame( $day + 14 * 3600, Sequence::apply_quiet_hours( $day + 13 * 3600, 12, 14, 0 ) );
		// Equal start/end = disabled.
		$this->assertSame( $day + 3 * 3600, Sequence::apply_quiet_hours( $day + 3 * 3600, 9, 9, 0 ) );
	}

	public function test_retry_budget() {
		$this->assertSame( 1900, Sequence::retry_at( 1, 1000 ) );
		$this->assertSame( 4600, Sequence::retry_at( 2, 1000 ) );
		$this->assertSame( null, Sequence::retry_at( 3, 1000 ) );
		$this->assertSame( null, Sequence::retry_at( 0, 1000 ) );
	}

	public function test_lost_at() {
		$this->assertSame( 1000 + 4320 * 60 + 7 * 86400, Sequence::lost_at( $this->steps(), 1000, 7 ) );
	}

	public function test_rules() {
		$cart = array( 'total' => 50, 'product_ids' => array( 10, 11 ), 'category_ids' => array( 3 ), 'roles' => array( 'customer' ) );
		$this->assertSame( '', Rules::evaluate( $cart, array() ) );
		$this->assertSame( 'below_min_total', Rules::evaluate( $cart, array( 'min_total' => 60 ) ) );
		$this->assertSame( 'excluded_role', Rules::evaluate( $cart, array( 'exclude_roles' => array( 'customer' ) ) ) );
		$this->assertSame( 'excluded_product', Rules::evaluate( $cart, array( 'exclude_products' => array( 11 ) ) ) );
		$this->assertSame( 'excluded_category', Rules::evaluate( $cart, array( 'exclude_categories' => array( 3 ) ) ) );
		$this->assertSame( 'not_in_included_categories', Rules::evaluate( $cart, array( 'include_categories' => array( 9 ) ) ) );
		$this->assertSame( '', Rules::evaluate( $cart, array( 'include_categories' => array( 9, 3 ) ) ) );
		$this->assertSame( 'empty_cart', Rules::evaluate( array( 'product_ids' => array() ), array() ) );
		$this->assertSame( 'no_contact', Rules::evaluate( array( 'has_contact' => false, 'product_ids' => array( 1 ) ), array() ) );
	}
}
