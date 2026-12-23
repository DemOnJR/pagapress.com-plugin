<?php

use PagaPress\Modules\Recovery\Problem;

class RecoveryProblemTest extends PagaPress_TestCase {

	public function test_known_reasons_are_said_plainly() {
		$this->assertContains( 'password', Problem::reason( 'SMTP Error: Could not authenticate.' ) );
		$this->assertContains( 'could not be reached', Problem::reason( 'SMTP connect() failed. https://example.com/troubleshooting' ) );
		$this->assertContains( 'SMTP plugin', Problem::reason( 'Could not instantiate mail function.' ) );
		$this->assertContains( 'sender address', Problem::reason( 'Invalid address:  (From): wordpress@localhost' ) );
		$this->assertContains( 'shopper', Problem::reason( 'SMTP Error: The following recipients failed: a@b.co' ) );
		$this->assertContains( 'sending limit', Problem::reason( '429 rate limit' ) );
		$this->assertContains( 'account details', Problem::reason( 'Authentication Error - invalid username (20003)', 'sms' ) );
		$this->assertSame( '', Problem::reason( 'Something new' ) );
	}

	public function test_own_words_carry_no_addresses_links_keys_or_numbers() {
		$text = Problem::clean( 'Rejected for jane.doe+x@example.com at https://api.mail.test/v1?key=abc123 api_key=SG.9x8y7z token sk_live_51HxAbCdEf123456 from 203.0.113.9 phone +1 555 010 2030' );
		foreach ( array( 'jane', 'example.com', 'https', 'abc123', 'SG.9x8y7z', 'sk_live', '203.0.113.9', '555 010' ) as $secret ) {
			$this->assertNotContains( $secret, $text );
		}
		$this->assertContains( 'Rejected for', $text );
	}

	public function test_ordinary_words_survive_and_long_text_is_cut() {
		$this->assertSame( 'The password was not accepted', Problem::clean( 'The password was not accepted' ) );
		$this->assertTrue( strlen( Problem::clean( str_repeat( 'mail refused ', 60 ) ) ) < 210 );
		$this->assertSame( 'Strange failure', Problem::describe( '<b>Strange failure</b>' ) );
		$this->assertContains( 'No reason', Problem::describe( '' ) );
	}
}
