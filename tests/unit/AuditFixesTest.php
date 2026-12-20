<?php
/**
 * Regression tests for the bugs found in the December 2026 audit (checkoutwc-research/audit/00-PLAN.md, B1–B12).
 */

use PagaPress\Admin\Admin;
use PagaPress\Modules\Recovery\Admin\Page;
use PagaPress\Modules\Recovery\Link;
use PagaPress\Modules\Recovery\Sequence;
use PagaPress\Modules\Recovery\Stats;
use PagaPress\Settings;

class AuditFixesTest extends PagaPress_TestCase {

	private function step( $enabled, $delay, $unit = 'hours', $subject = 'Hi', $body = 'Back to {recovery_link}' ) {
		return array( 'enabled' => $enabled, 'delay' => $delay, 'unit' => $unit, 'subject' => $subject, 'body' => $body );
	}

	// B1: saving the sequence must not move steps between slots.
	public function test_b1_steps_keep_their_slot_when_one_is_switched_off() {
		$in  = array( $this->step( true, 1 ), $this->step( false, 24 ), $this->step( true, 72, 'hours', 'Last chance' ) );
		$out = Sequence::check( $in );
		$this->assertSame( 'Last chance', $out['steps'][2]['subject'], 'step 3 stays in slot 3' );
		$this->assertFalse( $out['steps'][1]['enabled'] );
		$this->assertCount( 0, $out['issues'] );
	}

	public function test_b1_out_of_order_delays_are_reported_not_reordered() {
		$in  = array( $this->step( true, 2, 'days', 'First' ), $this->step( true, 1, 'hours', 'Second' ) );
		$out = Sequence::check( $in );
		$this->assertSame( 'First', $out['steps'][0]['subject'] );
		$this->assertSame( 'Second', $out['steps'][1]['subject'] );
		$this->assertTrue( $out['steps'][1]['enabled'] );
		$this->assertSame( array( array( 'code' => 'earlier_than_previous', 'step' => 2, 'previous' => 1 ) ), $out['issues'] );
	}

	public function test_b1_broken_steps_are_switched_off_and_their_text_kept() {
		$in  = array( $this->step( true, 1, 'hours', '' ), $this->step( true, 24, 'hours', 'No link', 'Come back soon' ) );
		$out = Sequence::check( $in );
		$this->assertFalse( $out['steps'][0]['enabled'] );
		$this->assertFalse( $out['steps'][1]['enabled'] );
		$this->assertSame( 'Come back soon', $out['steps'][1]['body'] );
		$codes = array_column( $out['issues'], 'code' );
		$this->assertSame( array( 'no_subject', 'no_link' ), $codes );
	}

	public function test_b1_a_cart_waiting_for_step_3_still_gets_step_3_after_a_save() {
		$saved = Sequence::normalize( Sequence::check( array( $this->step( true, 1 ), $this->step( false, 24 ), $this->step( true, 72, 'hours', 'Third' ) ) )['steps'] );
		$next  = Sequence::next_send( $saved, 3, 1700000000, 1700003600 );
		$this->assertSame( 3, $next['step'] );
		$this->assertSame( 'Third', $saved[3]['subject'] );
	}

	// B2: uplift compares eligible mailed carts with the holdout; the rate is measured on emailed carts.
	public function test_b2_uplift_and_rate_use_the_right_groups() {
		$st = Stats::derive(
			array(
				'abandoned' => 200, 'recovered' => 10, 'revenue' => 500, 'emailed' => 50, 'emails_sent' => 100,
				't_bought' => 20, 't_total' => 100, 'h_bought' => 2, 'h_total' => 20,
			)
		);
		$this->assertEquals( 0.2, $st['rate'], 'recovered / emailed carts' );
		$this->assertEquals( 0.2, $st['treatment_rate'] );
		$this->assertEquals( 0.1, $st['holdout_rate'] );
		$this->assertEquals( 0.1, round( $st['uplift'], 6 ) );
		$this->assertEquals( 5.0, $st['revenue_per_email'] );
	}

	public function test_b2_no_uplift_without_enough_holdout_carts() {
		$this->assertSame( null, Stats::derive( array( 'h_total' => 9, 't_total' => 50 ) )['uplift'] );
		$this->assertSame( null, Stats::derive( array( 'h_total' => 20, 't_total' => 0 ) )['uplift'] );
		$this->assertEquals( 0.0, Stats::derive( array() )['rate'] );
	}

	// B8: date ranges are site-timezone days.
	public function test_b8_day_bounds_follow_the_site_timezone() {
		$tz = new DateTimeZone( 'Europe/Bucharest' );
		$this->assertSame( array( '2026-12-18 22:00:00', '2026-12-19 21:59:59' ), Stats::day_bounds_gmt( '2026-12-19', '2026-12-19', $tz ) );
		// Summer time (UTC+3).
		$this->assertSame( array( '2026-07-14 21:00:00', '2026-07-15 20:59:59' ), Stats::day_bounds_gmt( '2026-07-15', '2026-07-15', $tz ) );
		$this->assertSame( array( '2026-12-01 00:00:00', '2026-12-31 23:59:59' ), Stats::day_bounds_gmt( '2026-12-01', '2026-12-31', new DateTimeZone( 'UTC' ) ) );
	}

	// B9: restoring merges into the current cart and never doubles a line.
	public function test_b9_restore_never_doubles_a_line() {
		$this->assertEquals( 2.0, Link::merged_quantity( null, 2.0 ) );
		$this->assertEquals( 2.0, Link::merged_quantity( 2.0, 2.0 ), 'second click on the same link' );
		$this->assertEquals( 3.0, Link::merged_quantity( 3.0, 2.0 ), 'shopper already has more' );
		$this->assertEquals( 2.0, Link::merged_quantity( 1.0, 2.0 ) );
	}

	// B12: actions return to the same filtered list.
	public function test_b12_list_state_is_kept_from_the_referer() {
		$url   = 'http://example.test/wp-admin/admin.php?page=pagapress-recovery&status=abandoned&s=ana%40x.com&from=2026-12-01&to=2026-12-19&paged=3&orderby=total&order=asc&pagapress_msg=old';
		$state = Page::list_state_from_url( $url );
		$this->assertSame( 'abandoned', $state['status'] );
		$this->assertSame( 'ana@x.com', $state['s'] );
		$this->assertSame( '3', $state['paged'] );
		$this->assertSame( '2026-12-01', $state['from'] );
		$this->assertFalse( isset( $state['pagapress_msg'] ), 'old notice is not carried over' );
		$this->assertSame( array(), Page::list_state_from_url( 'http://example.test/wp-admin/admin.php?page=other&status=x' ) );
		$this->assertSame( array(), Page::list_state_from_url( '' ) );
	}

	// B4: saving settings from a module page returns to that page.
	public function test_b4_settings_save_returns_to_the_module_page() {
		$url = Admin::return_url( 'http://example.test/wp-admin/admin.php?page=pagapress-affiliates&tab=settings', 'affiliates' );
		$this->assertContains( 'page=pagapress-affiliates', $url );
		$this->assertContains( 'tab=settings', $url );
		$this->assertContains( 'saved=1', $url );
		$fallback = Admin::return_url( 'http://evil.test/?page=pagapress-x', 'recovery' );
		$this->assertContains( 'page=pagapress-recovery', $fallback, 'falls back to the page holding the settings' );
		$this->assertContains( 'tab=settings', $fallback );
		$this->assertContains( 'saved=1', $fallback );
		$this->assertContains( 'page=pagapress-checkout', Admin::return_url( 'http://example.test/wp-admin/admin.php?page=pagapress-settings&tab=checkout', 'checkout' ) );
		$this->assertContains( 'page=pagapress-modules', Admin::return_url( '', 'modules' ) );
	}

	// B5: empty numbers and unknown selects fall back to the module default.
	public function test_b5_defaults_instead_of_zero_or_first_option() {
		$schema = array(
			array( 'key' => 'n', 'type' => 'number', 'min' => 0 ),
			array( 'key' => 's', 'type' => 'select', 'options' => array( 'a' => 'A', 'b' => 'B' ) ),
		);
		$out = Settings::sanitize( $schema, array( 'n' => '', 's' => 'zzz' ), array( 'n' => 15, 's' => 'b' ) );
		$this->assertSame( 15, $out['n'] );
		$this->assertSame( 'b', $out['s'] );
		$out = Settings::sanitize( $schema, array( 'n' => '0', 's' => 'a' ), array( 'n' => 15, 's' => 'b' ) );
		$this->assertSame( 0, $out['n'], 'a typed 0 is kept' );
		$this->assertSame( 'a', $out['s'] );
	}

	// B11: secrets are write-only; blank keeps the saved value.
	public function test_b11_secret_blank_keeps_saved_value() {
		$schema = array( array( 'key' => 'token', 'type' => 'secret' ) );
		$this->assertSame( 'abc123', Settings::sanitize( $schema, array( 'token' => '' ), array(), array( 'token' => 'abc123' ) )['token'] );
		$this->assertSame( 'abc123', Settings::sanitize( $schema, array(), array(), array( 'token' => 'abc123' ) )['token'] );
		$this->assertSame( 'new', Settings::sanitize( $schema, array( 'token' => ' new ' ), array(), array( 'token' => 'abc123' ) )['token'] );
	}
}
