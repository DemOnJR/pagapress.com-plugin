<?php

use PagaPress\Modules\Recovery\Progress;

class RecoveryProgressTest extends PagaPress_TestCase {

	private function line( array $cart ) {
		return Progress::cart_line( array_merge( array( 'status' => 'abandoned', 'total' => 3, 'sent' => 0, 'now' => 1000000, 'next_ts' => 0, 'has_email' => true ), $cart ) );
	}

	public function test_lengths_of_time_in_words() {
		$this->assertSame( '1 hour 15 minutes', Progress::duration( 75 ) );
		$this->assertSame( '1 day', Progress::duration( 1440 ) );
		$this->assertSame( '3 days 2 hours', Progress::duration( 3 * 1440 + 121 ) );
		$this->assertSame( '1 minute', Progress::duration( 1 ) );
		$this->assertSame( '0 minutes', Progress::duration( -5 ) );
	}

	public function test_status_line_says_the_first_thing_that_is_wrong() {
		$state = array( 'enabled' => 3, 'stale' => false, 'failed' => false, 'first_minutes' => 75 );
		$urls  = array( 'health' => 'H', 'sequence' => 'S' );
		$on    = Progress::status_items( $state, $urls )[0];
		$this->assertSame( 'on', $on[0] );
		$this->assertContains( '1 hour 15 minutes', $on[1] );
		$none = Progress::status_items( array_merge( $state, array( 'enabled' => 0, 'stale' => true ) ), $urls )[0];
		$this->assertSame( array( 'warning', 'S' ), array( $none[0], $none[2] ) );
		$late = Progress::status_items( array_merge( $state, array( 'stale' => true ) ), $urls )[0];
		$this->assertSame( array( 'warning', 'H' ), array( $late[0], $late[2] ) );
		$failed = Progress::status_items( array_merge( $state, array( 'failed' => true ) ), $urls )[0];
		$this->assertSame( array( 'warning', 'H' ), array( $failed[0], $failed[2] ) );
	}

	public function test_a_cart_says_how_far_its_emails_are() {
		$this->assertSame( '2 of 3 emails sent, next in 5 hours', $this->line( array( 'sent' => 2, 'next_ts' => 1000000 + 5 * 3600 - 700 ) ) );
		$this->assertSame( '0 of 1 email sent, next within minutes', $this->line( array( 'total' => 1, 'next_ts' => 999000 ) ) );
		$this->assertSame( '1 of 3 emails sent, paused', $this->line( array( 'sent' => 1, 'paused' => 1, 'next_ts' => 1000100 ) ) );
		$this->assertContains( 'could not be sent', $this->line( array( 'stopped' => 'delivery_failed' ) ) );
		$this->assertContains( 'Could not send', $this->line( array( 'failed' => true, 'next_ts' => 1000900 ) ) );
		$this->assertContains( 'Control group', $this->line( array( 'holdout' => 1 ) ) );
		$this->assertContains( 'Too small', $this->line( array( 'skipped' => 'Too small' ) ) );
		$this->assertContains( 'switched off', $this->line( array( 'total' => 0 ) ) );
		// More emails than are switched on now: never "3 of 1".
		$this->assertSame( '3 of 3 emails sent', $this->line( array( 'status' => 'lost', 'sent' => 3, 'total' => 1 ) ) );
		$this->assertSame( '', $this->line( array( 'status' => 'converted' ) ) );
		$this->assertContains( 'if the cart is left', $this->line( array( 'status' => 'active' ) ) );
	}
}
