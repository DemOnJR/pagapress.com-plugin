<?php
/**
 * Checkout protection: blocked customers, letting a visitor in, the proxy hint and the daily email.
 */

use PagaPress\Modules\Guard\AdminPage;
use PagaPress\Modules\Guard\Alert;
use PagaPress\Modules\Guard\Blocklist;
use PagaPress\Modules\Guard\Limiter;
use PagaPress\Modules\Guard\Log;
use PagaPress\Modules\Guard\Privacy;

class GuardBlockTest extends PagaPress_TestCase {

	public function test_gmail_variants_are_one_address_and_other_domains_keep_their_dots(): void {
		$this->assertSame( Blocklist::email_key( 'johnsmith@gmail.com' ), Blocklist::email_key( ' John.Smith+shop@GoogleMail.com ' ) );
		$this->assertSame( 'a.b+c@example.com', Blocklist::email_key( 'A.B+c@Example.com' ) );
		$this->assertSame( '', Blocklist::email_key( '' ) );
		$this->assertSame( '', Blocklist::email_key( '@example.com' ) );
		$this->assertSame( '', Blocklist::email_key( '+x@gmail.com' ) );
	}

	public function test_phone_numbers_match_with_and_without_the_country_code(): void {
		$this->assertTrue( Blocklist::same_phone( '+40 722 123 456', '0722-123-456' ) );
		$this->assertTrue( Blocklist::same_phone( '0040722123456', '0722 123 456' ) );
		$this->assertTrue( Blocklist::same_phone( '40722123456', '0722123456' ) );
		$this->assertTrue( Blocklist::same_phone( '+44 (0)20 7946 0958', '020 7946 0958' ) );
		$this->assertFalse( Blocklist::same_phone( '+40722123456', '+41722123456' ), 'two country codes are two people' );
		$this->assertFalse( Blocklist::same_phone( '0722123456', '0722123457' ) );
		$this->assertFalse( Blocklist::same_phone( '4920517', '4920517' ), 'too short to tell people apart' );
		$this->assertFalse( Blocklist::same_phone( '', '' ) );
		$this->assertFalse( Blocklist::same_phone( '+4915140817263', '40817263' ), 'more than a country code apart' );
		$this->assertTrue( Blocklist::same_phone( '+40 0722 123 456', '+40 722 123 456' ), 'the zero after the country code' );
		$this->assertTrue( Blocklist::same_phone( '+40 0722 123 456', '0722 123 456' ) );
		$this->assertTrue( Blocklist::same_phone( '+39 06 1234 5678', '06 1234 5678' ) );
		$this->assertTrue( Blocklist::same_phone( '+1 202 555 0143', '(202) 555-0143' ) );
		$this->assertTrue( Blocklist::same_phone( '+47 22 12 34 56', '22 12 34 56' ), 'eight digits after the country code' );
		$this->assertFalse( Blocklist::same_phone( '+40 722 123 456', '22 12 34 56' ), 'only the last digits are the same' );
		$this->assertFalse( Blocklist::same_phone( '0722 123 456', '22 12 34 56' ) );
		foreach ( array( '11111111', '0123456789', '1234567890', '98765432' ) as $typed ) {
			$this->assertFalse( Blocklist::same_phone( $typed, $typed ), $typed . ' is what many shoppers type' );
		}
	}

	public function test_blocking_twice_adds_once_and_unblocking_removes_every_match(): void {
		$this->assertTrue( Blocklist::add( 'bad@example.com', '0722 123 456', 10, 100 ) );
		$this->assertFalse( Blocklist::add( 'BAD@example.com', '', 11, 200 ) );
		$this->assertFalse( Blocklist::add( '', '123', 12, 300 ), 'nothing to block by' );
		$this->assertSame( 10, Blocklist::find( Blocklist::all(), 'other@example.com', '+40722123456' )['order'] );
		$this->assertSame( null, Blocklist::find( Blocklist::all(), 'other@example.com', '0799 999 999' ) );
		$this->assertSame( null, Blocklist::find( Blocklist::all(), '', '' ) );
		$this->assertCount( 1, Blocklist::unblock( 'bad@example.com', '' ) );
		$this->assertCount( 0, Blocklist::all() );
		$this->assertCount( 0, Blocklist::remove( '' ) );
		update_option( Blocklist::OPTION, 'damaged' );
		$this->assertSame( array(), Blocklist::all() );
	}

	public function test_the_eraser_keeps_the_entry_and_says_why(): void {
		Blocklist::add( 'bad@example.com', '', 10, 100 );
		$privacy = new Privacy();
		$result  = $privacy->erase( 'Bad@Example.com' );
		$this->assertTrue( $result['items_retained'] );
		$this->assertFalse( $result['items_removed'] );
		$this->assertCount( 1, $result['messages'] );
		$this->assertCount( 1, Blocklist::all() );
		$this->assertFalse( $privacy->erase( 'someone@example.com' )['items_retained'] );
	}

	public function test_only_counted_refusals_can_be_let_in(): void {
		$who = str_repeat( 'a', 32 );
		$log = Log::add( array(), '2026-12-22', 'rate', 1, 'checkout', '203.0.113.x', $who );
		$this->assertSame( $who, $log['recent'][0][4] );
		$this->assertTrue( AdminPage::can_let_in( $log['recent'][0] ) );
		$this->assertTrue( AdminPage::can_let_in( array( 1, 'lock', 'checkout', '', $who ) ) );
		$this->assertFalse( AdminPage::can_let_in( array( 1, 'rate', 'checkout', '203.0.113.x' ) ), 'rows from before have no key' );
		$this->assertFalse( AdminPage::can_let_in( array( 1, 'token', 'store_api', '', $who ) ) );
		$this->assertFalse( AdminPage::can_let_in( array( 1, 'customer', 'checkout', '', $who ) ) );
		$log = Log::add( $log, '2026-12-22', 'customer', 2, 'checkout', '' );
		$this->assertSame( 2, Log::totals( $log, '2026-12-22', '2026-12-22' )['blocked'] );
	}

	public function test_a_proxy_is_suspected_only_when_it_forwards_another_address(): void {
		$this->assertTrue( Limiter::looks_proxied( array( 'REMOTE_ADDR' => '172.16.0.1', 'HTTP_CF_CONNECTING_IP' => '203.0.113.7' ) ) );
		$this->assertTrue( Limiter::looks_proxied( array( 'REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '203.0.113.7, 10.0.0.1' ) ) );
		$this->assertFalse( Limiter::looks_proxied( array( 'REMOTE_ADDR' => '203.0.113.7', 'HTTP_CF_CONNECTING_IP' => '203.0.113.7' ) ), 'the server already restores the address' );
		$this->assertFalse( Limiter::looks_proxied( array( 'REMOTE_ADDR' => '203.0.113.7' ) ) );
		$this->assertFalse( Limiter::looks_proxied( array( 'REMOTE_ADDR' => '203.0.113.7', 'HTTP_X_FORWARDED_FOR' => 'unknown' ) ) );
	}

	public function test_one_email_a_day_from_twenty_refusals(): void {
		$this->assertFalse( Alert::due( 19, '2026-12-22', '' ) );
		$this->assertTrue( Alert::due( 20, '2026-12-22', '2026-12-21' ) );
		$this->assertFalse( Alert::due( 500, '2026-12-22', '2026-12-22' ) );
		$this->assertCount( 4, Alert::lines( 20, false ) );
		$this->assertTrue( Alert::lines( 20, true )[3] !== Alert::lines( 20, false )[3] );
	}
}
