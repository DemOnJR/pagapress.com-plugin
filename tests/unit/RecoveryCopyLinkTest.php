<?php

use PagaPress\Modules\Recovery\Capture;
use PagaPress\Modules\Recovery\Link;
use PagaPress\Modules\Recovery\MergeTags;
use PagaPress\Modules\Recovery\Module;
use PagaPress\Modules\Recovery\Sequence;
use PagaPress\Modules\Recovery\Token;

class RecoveryCopyLinkTest extends PagaPress_TestCase {

	const SECRET = 'secret-secret-secret-secret-secret';

	public function test_a_copied_link_names_its_cart_and_expiry_and_cannot_be_changed() {
		$token = Token::manual( 42, 1900000000, '2026-12-01 10:00:00', self::SECRET );
		$this->assertTrue( Token::is_well_formed( $token ) );
		$this->assertSame( array( 'cart_id' => 42, 'expires' => 1900000000 ), Token::parse_manual( $token ) );
		$this->assertTrue( Token::verify_manual( $token, '2026-12-01 10:00:00', self::SECRET ) );
		$this->assertFalse( Token::verify_manual( str_replace( 'm_42_', 'm_43_', $token ), '2026-12-01 10:00:00', self::SECRET ) );
		$this->assertFalse( Token::verify_manual( str_replace( '_1900000000_', '_1990000000_', $token ), '2026-12-01 10:00:00', self::SECRET ) );
		$this->assertFalse( Token::verify_manual( $token, '2026-12-02 10:00:00', self::SECRET ) );
		$this->assertSame( null, Token::parse_manual( Token::generate() ) );
	}

	public function test_only_open_carts_with_something_in_them_can_be_recovered() {
		$cart = array( 'status' => 'abandoned', 'cart_contents' => array( array( 'product_id' => 1 ) ) );
		$this->assertTrue( Link::recoverable( $cart ) );
		$this->assertFalse( Link::recoverable( array_merge( $cart, array( 'cart_contents' => array() ) ) ) );
		foreach ( array( 'converted', 'recovered', 'blocked', 'anonymous' ) as $status ) {
			$this->assertFalse( Link::recoverable( array_merge( $cart, array( 'status' => $status ) ) ) );
		}
	}

	public function test_either_the_cookie_or_the_session_keeps_the_cart_unsaved() {
		$this->assertTrue( Capture::said_no( '1', null ) );
		$this->assertTrue( Capture::said_no( '', 1 ) );
		$this->assertFalse( Capture::said_no( '', null ) );
	}

	public function test_an_email_that_was_only_opened_counts_as_unchanged() {
		$this->assertTrue( Sequence::same_text( "<table>\r\n<tr></tr>\r\n</table>\r\n", "<table>\n<tr></tr>\n</table>" ) );
		$this->assertFalse( Sequence::same_text( '<p>Hi</p>', '<p>Hello</p>' ) );
	}

	public function test_right_to_left_email_text() {
		$this->assertTrue( MergeTags::is_rtl_locale( 'he_IL' ) );
		$this->assertTrue( MergeTags::is_rtl_locale( 'ar' ) );
		$this->assertFalse( MergeTags::is_rtl_locale( 'en_US' ) );
		$this->assertFalse( MergeTags::is_rtl_locale( 'arn' ) );
		$table = MergeTags::items_table( array( array( 'name' => 'A', 'qty' => 1, 'price' => '1' ) ) );
		$html  = MergeTags::directed( '<p style="text-align:left;">x</p>' . $table, true );
		$this->assertContains( 'dir="rtl"', $html );
		$this->assertContains( '<p style="text-align:left;">', $html ); // The owner's own alignment stays.
		$this->assertContains( 'vertical-align:middle;">A', str_replace( 'text-align:right;', '', $html ) );
		$this->assertContains( 'dir="ltr"', MergeTags::directed( 'x', false ) );
	}

	public function test_a_table_tag_alone_in_a_paragraph_loses_the_paragraph() {
		$this->assertSame( '<p>Hi</p>{cart_items}<p>{checkout_button}</p>', MergeTags::unwrap_blocks( '<p>Hi</p><p> {cart_items} </p><p>{checkout_button}</p>' ) );
		$this->assertSame( '{if_coupon}<div>x</div>{/if_coupon}', MergeTags::unwrap_blocks( '<p>{if_coupon}</p><div>x</div><p>{/if_coupon}</p>' ) );
	}

	public function test_settings_keep_every_saved_key_and_only_point_at_keys_that_exist() {
		$module = new Module();
		$keys   = array_values( array_filter( array_column( $module->fields(), 'key' ) ) );
		$this->assertSame( array(), array_values( array_diff( array_keys( $module->defaults() ), $keys, array( 'sequence' ) ) ) );
		foreach ( $module->fields() as $field ) {
			if ( isset( $field['when'] ) ) {
				$this->assertContains( $field['when']['key'], $keys );
			}
		}
	}
}
