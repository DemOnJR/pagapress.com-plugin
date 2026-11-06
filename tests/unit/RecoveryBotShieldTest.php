<?php

use PagaPress\Modules\Recovery\BotShield;

class RecoveryBotShieldTest extends PagaPress_TestCase {

	public function test_valid_email_passes() {
		$r = ( new BotShield() )->check( array( 'email' => 'Jane.Doe@gmail.com', 'user_agent' => 'Mozilla/5.0 (Windows NT 10.0) Chrome/130.0 Safari/537.36' ) );
		$this->assertTrue( $r['ok'] );
		$this->assertSame( '', $r['suggestion'] );
	}

	public function test_honeypot_and_timing() {
		$s  = new BotShield( array( 'min_fill_seconds' => 3 ) );
		$ua = 'Mozilla/5.0 Firefox/131.0';
		$this->assertSame( 'honeypot', $s->check( array( 'email' => 'a@gmail.com', 'user_agent' => $ua, 'honeypot' => 'x' ) )['reason'] );
		$this->assertSame( 'too_fast', $s->check( array( 'email' => 'a@gmail.com', 'user_agent' => $ua, 'honeypot' => '', 'elapsed' => 0.4 ) )['reason'] );
		$this->assertTrue( $s->check( array( 'email' => 'a@gmail.com', 'user_agent' => $ua, 'honeypot' => '', 'elapsed' => 5 ) )['ok'] );
		// Server-side capture: honeypot / timing not applicable.
		$this->assertTrue( $s->check( array( 'email' => 'a@gmail.com', 'user_agent' => $ua ) )['ok'] );
	}

	public function test_bot_user_agents() {
		$this->assertTrue( BotShield::is_bot_ua( 'Mozilla/5.0 (compatible; Storebot-Google/1.0; +http://www.google.com/storebot.html)' ) );
		$this->assertTrue( BotShield::is_bot_ua( 'Mozilla/5.0 (compatible; Googlebot/2.1)' ) );
		$this->assertTrue( BotShield::is_bot_ua( 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 HeadlessChrome/120.0' ) );
		$this->assertTrue( BotShield::is_bot_ua( 'python-requests/2.31' ) );
		$this->assertTrue( BotShield::is_bot_ua( 'curl/8.1.2' ) );
		$this->assertTrue( BotShield::is_bot_ua( '' ) );
		$this->assertFalse( BotShield::is_bot_ua( 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 Mobile/15E148 Safari/604.1' ) );
		$this->assertFalse( BotShield::is_bot_ua( 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:131.0) Gecko/20100101 Firefox/131.0' ) );
	}

	public function test_syntax() {
		$this->assertTrue( BotShield::is_valid_syntax( 'a.b+tag@sub.example.co.uk' ) );
		$this->assertFalse( BotShield::is_valid_syntax( 'a..b@example.com' ) );
		$this->assertFalse( BotShield::is_valid_syntax( 'ab@example' ) );
		$this->assertFalse( BotShield::is_valid_syntax( 'a@b@example.com' ) );
		$this->assertFalse( BotShield::is_valid_syntax( '.a@example.com' ) );
		$this->assertFalse( BotShield::is_valid_syntax( 'a b@example.com' ) );
	}

	public function test_disposable_crawler_and_blocklists() {
		$s = new BotShield(
			array(
				'block_emails'    => "bad@shop.de\nworse@shop.de",
				'block_domains'   => '*.evil.com, spam.net',
				'block_countries' => 'ru,cn',
				'disposable'      => array( 'my-temp.io' ),
			)
		);
		$this->assertSame( 'disposable_domain', $s->check_email( 'x@mailinator.com' )['reason'] );
		$this->assertSame( 'disposable_domain', $s->check_email( 'x@my-temp.io' )['reason'] );
		$this->assertSame( 'crawler_email', $s->check_email( 'johnsmith002@storebotmail.joonix.net' )['reason'] );
		$this->assertSame( 'blocked_email', $s->check_email( 'BAD@shop.de' )['reason'] );
		$this->assertSame( 'blocked_domain', $s->check_email( 'a@mx.evil.com' )['reason'] );
		$this->assertSame( 'blocked_domain', $s->check_email( 'a@spam.net' )['reason'] );
		$this->assertTrue( $s->check_email( 'a@notspam.net' )['ok'] );
		$this->assertSame( 'blocked_country', $s->check( array( 'email' => 'a@gmail.com', 'user_agent' => 'Mozilla/5.0 Firefox', 'country' => 'RU' ) )['reason'] );
		$this->assertTrue( $s->is_disposable( 'yopmail.com' ) );
	}

	public function test_rate_limit() {
		$s = new BotShield( array( 'rate_limit' => 5 ) );
		$this->assertTrue( $s->check( array( 'email' => 'a@gmail.com', 'user_agent' => 'Mozilla/5.0 Firefox', 'ip_count' => 5 ) )['ok'] );
		$this->assertSame( 'rate_limited', $s->check( array( 'email' => 'a@gmail.com', 'user_agent' => 'Mozilla/5.0 Firefox', 'ip_count' => 6 ) )['reason'] );
	}

	public function test_mx_checker_injected() {
		$s = new BotShield(
			array(
				'mx_checker' => static function ( $d ) {
					return 'gmail.com' === $d;
				},
			)
		);
		$this->assertTrue( $s->check_email( 'a@gmail.com' )['ok'] );
		$this->assertSame( 'no_mx', $s->check_email( 'a@nowhere-xyz.org' )['reason'] );
	}

	public function test_typo_suggestions() {
		$this->assertSame( 'jane@gmail.com', BotShield::suggest( 'jane@gmial.com' ) );
		$this->assertSame( 'jane@gmail.com', BotShield::suggest( 'jane@gmail.co' ) );
		$this->assertSame( 'jane@gmail.com', BotShield::suggest( 'jane@gmail.con' ) );
		$this->assertSame( 'jane@gmail.com', BotShield::suggest( 'jane@gmailcom' ) );
		$this->assertSame( 'jane@hotmail.com', BotShield::suggest( 'jane@hotmial.com' ) );
		$this->assertSame( 'jane@yahoo.com', BotShield::suggest( 'jane@yaho.com' ) );
		$this->assertSame( 'jane@outlook.com', BotShield::suggest( 'jane@outlok.com' ) );
		// No false positives on legit / unknown domains.
		$this->assertSame( '', BotShield::suggest( 'jane@gmail.com' ) );
		$this->assertSame( '', BotShield::suggest( 'jane@gmx.at' ) );
		$this->assertSame( '', BotShield::suggest( 'jane@gmx.fr' ) );
		$this->assertSame( '', BotShield::suggest( 'jane@email.com' ) );
		$this->assertSame( '', BotShield::suggest( 'jane@max.com' ) );
		$this->assertSame( '', BotShield::suggest( 'jane@mycompany.com' ) );
		// Valid address with a typo still passes but carries the suggestion.
		$r = ( new BotShield() )->check_email( 'jane@gmial.com' );
		$this->assertTrue( $r['ok'] );
		$this->assertSame( 'jane@gmail.com', $r['suggestion'] );
	}

	public function test_list_normalization() {
		$this->assertSame( array( 'a.com', 'b.com' ), BotShield::list( " A.com,\nb.com;; a.com " ) );
	}
}
