<?php

use PagaPress\Modules\Recovery\Status;

class RecoveryStatusTest extends PagaPress_TestCase {

	public function test_happy_paths() {
		$this->assertTrue( Status::can( Status::ANONYMOUS, Status::ACTIVE ) );
		$this->assertTrue( Status::can( Status::ACTIVE, Status::ABANDONED ) );
		$this->assertTrue( Status::can( Status::ABANDONED, Status::RECOVERED ) );
		$this->assertTrue( Status::can( Status::ABANDONED, Status::LOST ) );
		$this->assertTrue( Status::can( Status::ABANDONED, Status::ACTIVE ) );
		$this->assertTrue( Status::can( Status::LOST, Status::RECOVERED ) );
		$this->assertTrue( Status::can( Status::ACTIVE, Status::CONVERTED ) );
	}

	public function test_terminal_states_are_final() {
		foreach ( array( Status::CONVERTED, Status::RECOVERED, Status::BLOCKED ) as $from ) {
			$this->assertTrue( Status::is_terminal( $from ) );
			foreach ( Status::all() as $to ) {
				$this->assertFalse( Status::can( $from, $to ), $from . ' -> ' . $to );
			}
		}
		$this->assertFalse( Status::can( Status::UNSUBSCRIBED, Status::ABANDONED ) );
		$this->assertFalse( Status::can( Status::ANONYMOUS, Status::ABANDONED ), 'email-less carts never abandon' );
		$this->assertFalse( Status::can( 'bogus', Status::ACTIVE ) );
	}

	public function test_sendable_and_kpi() {
		$this->assertTrue( Status::is_sendable( Status::ABANDONED ) );
		foreach ( array( Status::ACTIVE, Status::LOST, Status::UNSUBSCRIBED, Status::ANONYMOUS, Status::BLOCKED, Status::CONVERTED ) as $s ) {
			$this->assertFalse( Status::is_sendable( $s ), $s );
		}
		$this->assertFalse( Status::counts_in_kpi( Status::ANONYMOUS ) );
		$this->assertFalse( Status::counts_in_kpi( Status::BLOCKED ) );
		$this->assertTrue( Status::counts_in_kpi( Status::RECOVERED ) );
		$this->assertCount( 8, Status::all() );
	}

	public function test_conversion_target() {
		$this->assertSame( Status::RECOVERED, Status::conversion_target( Status::ABANDONED, true ) );
		$this->assertSame( Status::CONVERTED, Status::conversion_target( Status::ABANDONED, false ) );
		$this->assertSame( Status::RECOVERED, Status::conversion_target( Status::ACTIVE, true ), 're-activated by a link click' );
		$this->assertSame( Status::CONVERTED, Status::conversion_target( Status::ACTIVE, false ) );
		$this->assertSame( Status::CONVERTED, Status::conversion_target( Status::UNSUBSCRIBED, true ) );
		$this->assertSame( Status::CONVERTED, Status::conversion_target( Status::ANONYMOUS, false ) );
		$this->assertSame( null, Status::conversion_target( Status::RECOVERED, true ) );
		$this->assertSame( null, Status::conversion_target( Status::BLOCKED, false ) );
	}
}
