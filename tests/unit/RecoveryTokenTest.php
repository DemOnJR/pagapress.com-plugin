<?php

use PagaPress\Modules\Recovery\Token;

class RecoveryTokenTest extends PagaPress_TestCase {

	public function test_generate_is_random_and_url_safe() {
		$a = Token::generate();
		$b = Token::generate();
		$this->assertTrue( $a !== $b );
		$this->assertSame( 32, strlen( $a ) );
		$this->assertTrue( Token::is_well_formed( $a ) );
		$this->assertFalse( (bool) preg_match( '/[+\/=]/', $a ) );
	}

	public function test_hash_and_verify() {
		$t    = Token::generate();
		$hash = Token::hash( $t, 'secret' );
		$this->assertSame( 64, strlen( $hash ) );
		$this->assertTrue( $hash !== $t );
		$this->assertTrue( Token::verify( $t, $hash, 'secret' ) );
		$this->assertFalse( Token::verify( $t, $hash, 'other-secret' ) );
		$this->assertFalse( Token::verify( $t . 'x', $hash, 'secret' ) );
		$this->assertFalse( Token::verify( '', $hash, 'secret' ) );
		$this->assertFalse( Token::verify( 'bad token!', $hash, 'secret' ) );
	}

	public function test_expiry() {
		$this->assertFalse( Token::is_expired( 1000, 999 ) );
		$this->assertTrue( Token::is_expired( 1000, 1000 ) );
		$this->assertTrue( Token::is_expired( 0, 1 ) );
	}

	public function test_signatures() {
		$p = Token::unsubscribe_payload( 42, ' Jane@Example.com ' );
		$this->assertSame( 'unsub|42|jane@example.com', $p );
		$sig = Token::sign( $p, 's3cret' );
		$this->assertSame( 32, strlen( $sig ) );
		$this->assertTrue( Token::verify_signature( $p, $sig, 's3cret' ) );
		$this->assertFalse( Token::verify_signature( Token::unsubscribe_payload( 43, 'jane@example.com' ), $sig, 's3cret' ) );
		$this->assertFalse( Token::verify_signature( $p, substr( $sig, 0, 8 ), 's3cret' ) );
		$this->assertFalse( Token::verify_signature( $p, '', 's3cret' ) );
	}

	public function test_contact_and_ip_hash() {
		$this->assertSame( Token::contact_hash( 'A@B.com ', 'email', 'k' ), Token::contact_hash( 'a@b.com', 'email', 'k' ) );
		$this->assertSame( Token::contact_hash( '+1 (555) 010-999', 'phone', 'k' ), Token::contact_hash( '1555010999', 'phone', 'k' ) );
		$this->assertTrue( Token::contact_hash( 'a@b.com', 'email', 'k' ) !== Token::contact_hash( 'a@b.com', 'phone', 'k' ) );
		$this->assertSame( '', Token::ip_hash( '', 'k' ) );
		$this->assertSame( 64, strlen( Token::ip_hash( '203.0.113.9', 'k' ) ) );
		$this->assertNotContains( '203.0.113.9', Token::ip_hash( '203.0.113.9', 'k' ) );
	}
}
