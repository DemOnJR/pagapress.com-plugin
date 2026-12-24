<?php

use PagaPress\ClientIp;
use PagaPress\Modules\Affiliates\PayoutMath;
use PagaPress\Modules\Recovery\Dispatcher;
use PagaPress\Modules\Recovery\Progress;
use PagaPress\Modules\Recovery\Rules;

/** Payouts per currency, reminders that are too late, the visitor's address behind a proxy (1.7.2). */
class ListEightTest extends PagaPress_TestCase {

	const EDGE = '162.158.10.20'; // Cloudflare.

	private function ip( string $remote, string $forwarded = '', array $more = array(), array $trusted = array() ): string {
		return ClientIp::behind_proxy( array( 'REMOTE_ADDR' => $remote, 'HTTP_X_FORWARDED_FOR' => $forwarded ) + $more, $trusted );
	}

	public function test_a_made_up_address_does_not_help_behind_cloudflare() {
		$this->assertSame( '203.0.113.9', $this->ip( self::EDGE, '1.2.3.4, 203.0.113.9' ) );
		$this->assertSame( '203.0.113.9', $this->ip( self::EDGE, '1.2.3.4, 203.0.113.9', array( 'HTTP_CF_CONNECTING_IP' => '203.0.113.9' ) ) );
		$this->assertSame( '203.0.113.9', $this->ip( '10.0.0.5', '1.2.3.4, 203.0.113.9, ' . self::EDGE ), 'a web server of the shop in between' );
		$this->assertSame( '104.28.1.1', $this->ip( self::EDGE, '1.2.3.4, 104.28.1.1' ), 'a visitor with the VPN of Cloudflare' );
	}

	public function test_only_cloudflare_may_name_the_visitor() {
		$fake = array( 'HTTP_CF_CONNECTING_IP' => '1.2.3.4' );
		$this->assertSame( '203.0.113.9', $this->ip( '10.0.0.5', '203.0.113.9', $fake ) );
		$this->assertSame( '104.28.1.1', $this->ip( '10.0.0.5', '104.28.1.1', $fake ) );
		$this->assertSame( '203.0.113.9', $this->ip( '198.51.100.7', '5.6.7.8, 203.0.113.9', $fake ), 'another CDN' );
	}

	public function test_other_ways_to_tell_the_address() {
		$this->assertSame( '2001:4860::9', $this->ip( '2606:4700::1', '1.2.3.4, 2001:4860::9' ) );
		$this->assertSame( '203.0.113.9', $this->ip( '10.0.0.5', '1.2.3.4, 203.0.113.9:4431' ) );
		$this->assertSame( '203.0.113.9', $this->ip( '10.0.0.5', '', array( 'HTTP_X_REAL_IP' => '203.0.113.9' ) ) );
		$this->assertSame( '203.0.113.9', $this->ip( '203.0.113.9' ), 'no proxy after all' );
		$this->assertSame( '203.0.113.9', $this->ip( '10.0.0.5', '203.0.113.9, 198.51.100.7', array(), array( '198.51.100.0/24' ) ) );
		$this->assertSame( '192.168.1.4', $this->ip( '10.0.0.5', '192.168.1.4' ), 'a shop on a local network' );
		$this->assertSame( '', $this->ip( '', 'nonsense' ) );
	}

	public function test_ranges() {
		$this->assertFalse( ClientIp::in_range( '104.31.255.255', '104.24.0.0/14' ) );
		$this->assertTrue( ClientIp::in_range( '104.27.255.255', '104.24.0.0/14' ) );
		$this->assertTrue( ClientIp::in_range( '2a06:98c7::1', '2a06:98c0::/29' ) );
		$this->assertFalse( ClientIp::in_range( '2a06:98c8::1', '2a06:98c0::/29' ) );
		$this->assertFalse( ClientIp::in_range( '2a06:98c0::1', '10.0.0.0/8' ) );
		$this->assertTrue( ClientIp::in_range( '10.1.2.3', '10.1.2.3' ) );
	}

	public function test_currencies_are_never_added_up() {
		$rows = array(
			array( 'affiliate_id' => 1, 'amount' => 30, 'currency' => 'USD', 'status' => 'pending' ),
			array( 'affiliate_id' => 1, 'amount' => 40, 'currency' => 'EUR', 'status' => 'pending' ),
			array( 'affiliate_id' => 1, 'amount' => 5, 'currency' => '', 'status' => 'approved' ),
		);
		$by = PayoutMath::by_currency( $rows, 'EUR' );
		$this->assertSame( array( 'EUR', 'USD' ), array_keys( $by ), 'the currency of the shop comes first' );
		$this->assertSame( array( 1 => 45.0 ), PayoutMath::balances( $by['EUR'] ) );
		$this->assertSame( array( 1 => 30.0 ), PayoutMath::balances( $by['USD'] ) );
		$this->assertSame( array( 'EUR' => 40.0, 'USD' => 30.0 ), PayoutMath::sums( $rows, array( 'pending' ), 'EUR' ) );
		$this->assertSame( array( 'EUR' => 0.0 ), PayoutMath::sums( array(), array( 'paid' ), 'EUR' ) );
	}

	public function test_a_reminder_can_be_too_late() {
		$now = 1767225600;
		$this->assertFalse( Dispatcher::too_late( $now - 86400, $now ), 'a day late: a quiet shop' );
		$this->assertTrue( Dispatcher::too_late( $now - 3 * 86400, $now ) );
		$this->assertFalse( Dispatcher::too_late( 0, $now ), 'no time known' );
		$line = static function ( $stopped ) { return Progress::cart_line( array( 'status' => 'abandoned', 'sent' => 1, 'total' => 3, 'has_email' => true, 'stopped' => $stopped ) ); };
		$this->assertContains( 'too late', $line( 'too_late' ) );
		$this->assertContains( 'newer cart', $line( 'newer_cart' ) );
		$this->assertTrue( 'too_late' !== Rules::label( 'too_late' ) );
	}
}
