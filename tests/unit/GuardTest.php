<?php
/**
 * Checkout protection: attempt limit, failed-payment lock, page token and the block log.
 */

use PagaPress\Modules\Guard\AdminPage;
use PagaPress\Modules\Guard\Limiter;
use PagaPress\Modules\Guard\Log;
use PagaPress\Modules\Guard\Module;
use PagaPress\Modules\Guard\Token;

class GuardTest extends PagaPress_TestCase {

	private function cfg( array $over = array() ): array {
		return Limiter::config( array_merge( array( 'attempts_limit' => 3, 'attempts_minutes' => 10, 'fail_limit' => 2, 'fail_minutes' => 30, 'lock_minutes' => 60 ), $over ) );
	}

	public function test_attempts_are_allowed_up_to_the_limit_then_refused_until_the_window_moves(): void {
		$cfg   = $this->cfg();
		$now   = 1000000;
		$state = Limiter::blank();
		foreach ( array( 0, 10, 20 ) as $offset ) {
			$this->assertTrue( Limiter::check( $state, $cfg, $now + $offset )['allow'] );
			list( $state ) = Limiter::hit( $state, Limiter::ATTEMPT, $cfg, $now + $offset );
		}
		$d = Limiter::check( $state, $cfg, $now + 30 );
		$this->assertFalse( $d['allow'] );
		$this->assertSame( Limiter::REASON_RATE, $d['reason'] );
		$this->assertSame( 570, $d['retry'], 'free again when the first attempt is 10 minutes old' );
		$later = Limiter::prune( $state, $cfg, $now + 601 );
		$this->assertCount( 2, $later[ Limiter::ATTEMPT ] );
		$this->assertTrue( Limiter::check( $later, $cfg, $now + 601 )['allow'] );
	}

	public function test_failed_payments_start_a_lock_that_ends_by_itself(): void {
		$cfg   = $this->cfg();
		$now   = 2000000;
		$state = Limiter::blank();
		list( $state, $locked ) = Limiter::hit( $state, Limiter::FAILURE, $cfg, $now );
		$this->assertFalse( $locked );
		$this->assertTrue( Limiter::check( $state, $cfg, $now )['allow'], 'one failure is a normal customer' );
		list( $state, $locked ) = Limiter::hit( $state, Limiter::FAILURE, $cfg, $now + 60 );
		$this->assertTrue( $locked );
		$d = Limiter::check( $state, $cfg, $now + 61 );
		$this->assertSame( array( false, Limiter::REASON_LOCKED, 3599 ), array( $d['allow'], $d['reason'], $d['retry'] ) );
		$after = Limiter::prune( $state, $cfg, $now + 60 + 3600 );
		$this->assertSame( 0, $after['locked_until'] );
		$this->assertTrue( Limiter::check( $after, $cfg, $now + 60 + 3600 )['allow'] );
	}

	public function test_old_failures_do_not_count_and_zero_limits_switch_checks_off(): void {
		$cfg   = $this->cfg();
		$state = Limiter::prune( array( 'failures' => array( 100, 5000000 - 10 ), 'attempts' => 'broken', 'locked_until' => 'x' ), $cfg, 5000000 );
		$this->assertSame( array( 5000000 - 10 ), $state[ Limiter::FAILURE ], 'the failure from long ago is dropped' );
		$this->assertSame( array(), $state[ Limiter::ATTEMPT ], 'damaged state is tolerated' );
		$off   = $this->cfg( array( 'attempts_limit' => 0, 'fail_limit' => 0 ) );
		$state = Limiter::blank();
		for ( $i = 0; $i < 50; $i++ ) {
			list( $state )         = Limiter::hit( $state, Limiter::ATTEMPT, $off, 100 + $i );
			list( $state, $locked ) = Limiter::hit( $state, Limiter::FAILURE, $off, 100 + $i );
			$this->assertFalse( $locked );
		}
		$this->assertTrue( Limiter::check( $state, $off, 200 )['allow'] );
		$this->assertTrue( Limiter::ttl( $cfg ) >= 3600 );
	}

	public function test_visitors_are_bucketed_masked_and_allow_listed(): void {
		$this->assertSame( '203.0.113.7', Limiter::bucket( ' 203.0.113.7 ' ) );
		$this->assertSame( Limiter::bucket( '2001:db8:1:2:aaaa::1' ), Limiter::bucket( '2001:db8:1:2:bbbb::9' ), 'same /64 = same visitor' );
		$this->assertTrue( Limiter::bucket( '2001:db8:1:2::1' ) !== Limiter::bucket( '2001:db8:1:3::1' ) );
		$this->assertSame( '203.0.113.x', Limiter::mask( '203.0.113.7' ) );
		$this->assertSame( '2001:0db8:0001::x', Limiter::mask( '2001:db8:1:2::1' ) );
		$this->assertSame( '', Limiter::mask( 'nonsense' ) );
		$list = "198.51.100.4\n203.0.113.";
		$this->assertTrue( Limiter::allowed( '198.51.100.4', $list ) );
		$this->assertTrue( Limiter::allowed( '203.0.113.99', $list ) );
		$this->assertFalse( Limiter::allowed( '198.51.100.40', $list ), 'no accidental prefix match' );
		$this->assertFalse( Limiter::allowed( '', $list ) );
	}

	public function test_token_is_accepted_for_this_week_and_last_week_only(): void {
		$now   = 1800000000;
		$token = Token::make( 'secret', Token::period( $now ) );
		$this->assertSame( 24, strlen( $token ) );
		$this->assertTrue( Token::valid( $token, 'secret', $now ) );
		$this->assertTrue( Token::valid( $token, 'secret', $now + Token::PERIOD ), 'a page cached last week still works' );
		$this->assertFalse( Token::valid( $token, 'secret', $now + 2 * Token::PERIOD ) );
		$this->assertFalse( Token::valid( $token, 'other-secret', $now ) );
		$this->assertFalse( Token::valid( '', 'secret', $now ) );
		$this->assertFalse( Token::valid( str_repeat( 'a', 24 ), 'secret', $now ) );
	}

	public function test_only_store_api_order_posts_are_counted(): void {
		$this->assertTrue( Module::is_order_request( 'POST', '/wc/store/v1/checkout' ) );
		$this->assertTrue( Module::is_order_request( 'post', '/wc/store/checkout' ) );
		$this->assertTrue( Module::is_order_request( 'POST', '/wc/store/v1/checkout/123' ), 'pay for an existing order' );
		$this->assertFalse( Module::is_order_request( 'GET', '/wc/store/v1/checkout' ), 'loading the checkout is not an attempt' );
		$this->assertFalse( Module::is_order_request( 'PUT', '/wc/store/v1/checkout' ) );
		$this->assertFalse( Module::is_order_request( 'POST', '/wc/store/v1/cart/add-item' ) );
		$this->assertFalse( Module::is_order_request( 'POST', '/wc/v3/orders' ) );
	}

	public function test_log_counts_by_day_and_keeps_the_latest_events(): void {
		$log = array();
		$log = Log::add( $log, '2026-12-19', 'rate', 100, 'checkout', '203.0.113.x' );
		$log = Log::add( $log, '2026-12-20', 'rate', 200, 'store_api', '203.0.113.x' );
		$log = Log::add( $log, '2026-12-20', 'locked', 300, 'store_api', '' );
		$log = Log::add( $log, '2026-12-20', 'lock', 400, 'checkout', '' );
		$log = Log::add( $log, '2026-12-20', 'made-up', 500, 'checkout', '' );
		$today = Log::totals( $log, '2026-12-20', '2026-12-20' );
		$this->assertSame( 2, $today['blocked'], 'a lock starting is not a refused request' );
		$this->assertSame( 1, $today['lock'] );
		$this->assertSame( 3, Log::totals( $log, '2026-12-01', '2026-12-31' )['blocked'] );
		$this->assertSame( 400, $log['recent'][0][0], 'newest first' );
		$this->assertCount( 4, $log['recent'], 'unknown reasons are not logged' );
		for ( $i = 0; $i < 120; $i++ ) {
			$log = Log::add( $log, gmdate( 'Y-m-d', 86400 * ( 20000 + $i ) ), 'token', $i, 'store_api', '' );
		}
		$this->assertCount( Log::KEEP_DAYS, $log['days'] );
		$this->assertCount( Log::RECENT, $log['recent'] );
		$this->assertSame( array( 'days' => array(), 'recent' => array() ), Log::clean( 'broken' ) );
	}

	public function test_summary_says_what_is_on(): void {
		$on  = AdminPage::summary( array( 'attempts_limit' => 12, 'attempts_minutes' => 10, 'fail_limit' => 5, 'fail_minutes' => 30, 'lock_minutes' => 60, 'store_api_limit' => true, 'token' => true, 'behind_proxy' => true ) );
		$off = AdminPage::summary( array( 'attempts_limit' => 0, 'fail_limit' => 0 ) );
		$this->assertCount( 5, $on );
		$this->assertTrue( false !== strpos( $on[0], '12 orders in 10 minutes' ) );
		$this->assertTrue( false !== strpos( $on[1], 'locked out for 60 minutes' ) );
		$this->assertTrue( false !== strpos( $off[0], 'is off' ) && false !== strpos( $off[1], 'is off' ) );
		$this->assertSame( 'Too many attempts. Please wait 2 minutes and try again, or contact us if you need help with your order.', Module::message( 61 ) );
	}
}
