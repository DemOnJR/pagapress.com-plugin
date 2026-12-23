<?php

use PagaPress\Modules\Recovery\Admin\Page;
use PagaPress\Modules\Recovery\MergeTags;
use PagaPress\Modules\Recovery\Sequence;

class RecoveryFixesTest extends PagaPress_TestCase {

	public function test_the_link_button_of_the_editor_does_not_break_link_tags() {
		$this->assertSame(
			'<a href="{recovery_link}">Back</a> <a href="{unsubscribe_link}">Stop</a> {recovery_link}',
			MergeTags::bare_links( '<a href="http://{recovery_link}">Back</a> <a href="https://{unsubscribe_link}">Stop</a> http://{recovery_link}' )
		);
		$this->assertSame( 'http://example.test/{store_name} http://{first_name}', MergeTags::bare_links( 'http://example.test/{store_name} http://{first_name}' ) );
		$out = MergeTags::render( '<a href="http://{recovery_link}">go</a>', array( 'recovery_link' => 'https://shop.test/?pagapress_rc=abc' ) );
		$this->assertSame( '<a href="https://shop.test/?pagapress_rc=abc">go</a>', $out );
	}

	public function test_default_words_are_told_apart_step_by_step() {
		$defaults = Sequence::defaults();
		$stored   = array_merge( $defaults[0], array( 'delay' => 5, 'coupon' => true, 'body' => $defaults[0]['body'] . "\r\n" ) );
		$this->assertTrue( Sequence::is_default_text( $stored, $defaults[0] ), 'Other settings and line endings do not count.' );
		$this->assertFalse( Sequence::is_default_text( $stored, $defaults[1] ) );
		foreach ( array( 'subject', 'preheader', 'heading', 'body' ) as $field ) {
			$this->assertFalse( Sequence::is_default_text( array_merge( $stored, array( $field => 'Mine' ) ), $defaults[0] ), $field );
		}
	}

	public function test_reminders_line_says_what_the_status_means() {
		$cart = array( 'status' => 'abandoned', 'holdout' => 0, 'meta' => array() );
		$this->assertSame( 'Allowed', Page::reminders_text( $cart ) );
		$this->assertSame( 'None: in the control group', Page::reminders_text( array_merge( $cart, array( 'holdout' => 1 ) ) ) );
		$this->assertSame( 'None: the shopper unsubscribed', Page::reminders_text( array_merge( $cart, array( 'status' => 'unsubscribed' ) ) ) );
		$this->assertSame( 'None: the cart was blocked', Page::reminders_text( array_merge( $cart, array( 'status' => 'blocked' ) ) ) );
		$this->assertSame( 'None: no email address yet', Page::reminders_text( array_merge( $cart, array( 'status' => 'anonymous' ) ) ) );
		$this->assertSame( 'None: you cancelled them', Page::reminders_text( array_merge( $cart, array( 'meta' => array( 'stopped' => 'cancelled_by_admin' ) ) ) ) );
		$this->assertSame( 'None: an email could not be sent', Page::reminders_text( array_merge( $cart, array( 'meta' => array( 'stopped' => 'delivery_failed' ) ) ) ) );
	}

	public function test_send_now_warns_when_nothing_or_only_some_was_sent() {
		$this->assertSame( array( 'The next email was sent for 2 carts.', 'success' ), Page::send_notice( 2, array() ) );
		$this->assertSame( array( 'No email was sent. Reason: Already ordered', 'warning' ), Page::send_notice( 0, array( 'Already ordered' ) ) );
		$this->assertSame(
			array( 'The next email was sent for 1 of 4 carts. Most common reason: Unsubscribed', 'warning' ),
			Page::send_notice( 1, array( 'Ordered', 'Unsubscribed', 'Unsubscribed' ) )
		);
	}
}
