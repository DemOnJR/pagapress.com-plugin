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

	public function test_the_same_form_twice_is_one_and_a_new_form_is_new(): void {
		$v = array( 'items' => array( 9 ), 'qty' => array( 9 => '1' ), 'note' => '' );
		$this->assertSame( Rules::key( 'aa', '5.x', $v ), Rules::key( 'aa', '5.x', $v ) );
		$this->assertFalse( Rules::key( 'aa', '5.x', $v ) === Rules::key( 'bb', '5.x', $v ), 'the second of two cups' );
		$this->assertFalse( Rules::key( 'aa', '5.x', $v ) === Rules::key( 'aa', '5.x', array( 'items' => array( 10 ) ) + $v ), 'back button, other item with the same name' );
	}

	public function test_part_of_a_quantity(): void {
		$this->assertSame( 3.0, Rules::left( 3, 0, array() ) );
		$this->assertSame( 2.0, Rules::left( 3, 0, array( 1.0 ) ) );
		$this->assertSame( 2.0, Rules::left( 3, 1, array( 1.0 ) ), 'withdrawn, then refunded: the same one' );
		$this->assertSame( 0.0, Rules::left( 3, 0, array( 1.0, 2.0 ) ) );
		$this->assertSame( 0.0, Rules::left( 3, 0, array( null ) ), 'sent before 1.8.1: all of it' );
		$this->assertSame( 3.0, Rules::quantity( '', 3.0 ) );
		$this->assertSame( 1.0, Rules::quantity( '1', 3.0 ) );
		$this->assertSame( 0.5, Rules::quantity( '0,5', 3.0 ) );
		$this->assertSame( 3.0, Rules::quantity( '9', 3.0 ) );
		$this->assertSame( 0.0, Rules::quantity( '-1', 3.0 ) );
	}

	public function test_number_of_a_signed_value(): void {
		$this->assertSame( 31, Rules::number_of( '31.5e7c0e0d5e7e70c44bf0920811398e14' ), 'not 31.5 times ten to the 7th' );
		$this->assertSame( 0, Rules::number_of( '31' ) );
		$this->assertSame( 0, Rules::number_of( 'x31.5e7c0e0d5e7e70c44bf0920811398e14' ) );
	}
}
