<?php
/** The withdrawal button: when it shows, and what counts as the same withdrawal (1.8.0). */

use PagaPress\Modules\Withdrawal\Rules;

require_once dirname( __DIR__, 2 ) . '/includes/Modules/Withdrawal/Rules.php';

class WithdrawalTest extends PagaPress_TestCase {

	public function test_the_button_stays_for_the_days_after_completion_and_never_shows_on_undone_orders(): void {
		$now = 1800000000;
		$this->assertSame( 'open', Rules::state( 'processing', 0, 30, $now ) );
		$this->assertSame( 'open', Rules::state( 'my-own-status', 0, 30, $now ) );
		$this->assertSame( 'open', Rules::state( 'completed', $now - 30 * 86400, 30, $now ) );
		$this->assertSame( 'late', Rules::state( 'completed', $now - 30 * 86400 - 1, 30, $now ) );
		foreach ( array( 'pending', 'failed', 'cancelled', 'refunded', 'checkout-draft' ) as $status ) {
			$this->assertSame( 'closed', Rules::state( $status, 0, 30, $now ), $status );
		}
	}

	public function test_countries(): void {
		$this->assertTrue( Rules::in_eu( array( 'US', 'de' ) ) );
		$this->assertTrue( Rules::in_eu( array( 'NO' ) ) );
		$this->assertFalse( Rules::in_eu( array( 'GB', 'CH', '' ) ) );
	}

	public function test_text_carries_no_web_addresses(): void {
		$this->assertSame( 'Buy at cheap.example now', Rules::plain( 'Buy at https://www.cheap.example  now', 100 ) );
		$this->assertSame( "one\ntwo", Rules::plain( " one\ntwo ", 100 ) );
		$this->assertSame( 'abc', Rules::plain( 'abcdef', 3 ) );
	}

	public function test_the_same_statement_twice_is_one(): void {
		$a = Rules::key( 5, 'a@example.com', '5', array( 9 => '1 × Cup' ), '' );
		$this->assertSame( $a, Rules::key( 5, 'other@example.com', '#5', array( 9 => '1 × Cup' ), ' ' ) );
		$this->assertFalse( $a === Rules::key( 5, 'a@example.com', '5', array( 10 => '1 × Tee' ), '' ) );
		$this->assertSame( Rules::key( 0, 'A@example.com ', ' x1', array(), '' ), Rules::key( 0, 'a@example.com', 'X1', array(), '' ) );
		$this->assertFalse( Rules::key( 0, 'a@example.com', 'x1', array(), '' ) === Rules::key( 0, 'b@example.com', 'x1', array(), '' ) );
	}

	public function test_number_of_a_signed_value(): void {
		$this->assertSame( 31, Rules::number_of( '31.5e7c0e0d5e7e70c44bf0920811398e14' ), 'not 31.5 times ten to the 7th' );
		$this->assertSame( 0, Rules::number_of( '31' ) );
		$this->assertSame( 0, Rules::number_of( 'x31.5e7c0e0d5e7e70c44bf0920811398e14' ) );
	}
}
