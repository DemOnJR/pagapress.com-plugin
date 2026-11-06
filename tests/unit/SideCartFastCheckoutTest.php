<?php

use PagaPress\Modules\SideCart\FastCheckoutRules as R;

class SideCartFastCheckoutTest extends PagaPress_TestCase {

	public function test_embed_url() {
		$this->assertSame( 'https://s.test/checkout/?pagapress_embed=1', R::embed_url( 'https://s.test/checkout/' ) );
		$this->assertSame( 'https://s.test/?page_id=7&pagapress_embed=1', R::embed_url( 'https://s.test/?page_id=7' ) );
		$this->assertSame( 'https://s.test/checkout/?a=1&pagapress_embed=1#x', R::embed_url( 'https://s.test/checkout/?pagapress_embed=0&a=1#x' ) );
		$this->assertSame( 'https://s.test/p/?pagapress_buy_now=1', R::buy_now_url( 'https://s.test/p/' ) );
	}

	public function test_strip_embed() {
		$this->assertSame( 'https://s.test/checkout/', R::strip_embed( 'https://s.test/checkout/?pagapress_embed=1' ) );
		$this->assertSame( 'https://s.test/?page_id=7', R::strip_embed( 'https://s.test/?page_id=7&pagapress_embed=1' ) );
		$this->assertSame( 'https://s.test/c/?a=2#f', R::strip_embed( 'https://s.test/c/?pagapress_embed=1&a=2#f' ) );
	}

	public function test_mode_and_flags() {
		$this->assertSame( 'page', R::mode( 'bogus' ) );
		$this->assertSame( 'drawer', R::mode( 'drawer' ) );
		$this->assertTrue( R::is_embed( array( 'pagapress_embed' => '1' ), 'checkout', 'drawer' ) );
		$this->assertFalse( R::is_embed( array( 'pagapress_embed' => '1' ), 'checkout', 'page' ), 'page mode never embeds' );
		$this->assertFalse( R::is_embed( array( 'pagapress_embed' => '1' ), 'thankyou', 'drawer' ) );
		$this->assertFalse( R::is_embed( array( 'pagapress_embed' => '0' ), 'checkout', 'drawer' ) );
		$this->assertFalse( R::is_embed( array( 'pagapress_embed' => array( 1 ) ), 'checkout', 'drawer' ) );
		$this->assertTrue( R::is_buy_now( array( 'pagapress_buy_now' => 'yes' ) ) );
		$this->assertFalse( R::is_buy_now( array() ) );
	}

	public function test_break_out() {
		$ref = 'https://s.test/checkout/?pagapress_embed=1';
		$this->assertTrue( R::should_break_out( 'thankyou', 'iframe', $ref ) );
		$this->assertTrue( R::should_break_out( 'order-pay', 'IFRAME', 'https://s.test/?page_id=7&pagapress_embed=1' ) );
		$this->assertFalse( R::should_break_out( 'thankyou', 'document', $ref ), 'top-level navigation renders normally' );
		$this->assertFalse( R::should_break_out( 'thankyou', '', $ref ), 'no header: the client-side guard handles it' );
		$this->assertFalse( R::should_break_out( 'thankyou', 'iframe', 'https://s.test/checkout/' ), 'other iframes (customizer, site editor) untouched' );
		$this->assertFalse( R::should_break_out( 'checkout', 'iframe', $ref ) );
		$this->assertFalse( R::should_break_out( 'thankyou', 'iframe', 'https://s.test/checkout/?pagapress_embed=10' ) );
	}

	public function test_skip_cart() {
		$this->assertTrue( R::skip_cart( true, true, 2, 0, false ) );
		$this->assertFalse( R::skip_cart( false, true, 2, 0, false ) );
		$this->assertFalse( R::skip_cart( true, false, 2, 0, false ) );
		$this->assertFalse( R::skip_cart( true, true, 0, 0, false ), 'empty cart stays (no checkout ↔ cart loop)' );
		$this->assertFalse( R::skip_cart( true, true, 2, 1, false ), 'cart errors stay visible' );
		$this->assertFalse( R::skip_cart( true, true, 2, 0, true ) );
	}

	public function test_buy_now_types() {
		$this->assertTrue( R::buy_now_supported( 'simple' ) );
		$this->assertTrue( R::buy_now_supported( 'variable' ) );
		$this->assertFalse( R::buy_now_supported( 'grouped' ) );
		$this->assertTrue( R::buy_now_supported( 'grouped', array( 'grouped' ) ) );
	}
}
