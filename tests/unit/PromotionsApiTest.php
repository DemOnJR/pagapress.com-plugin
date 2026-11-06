<?php

use PagaPress\Modules\Promotions\Api;
use PagaPress\Modules\SideCart\Rewards;

/** Minimal cart double for the fee fallback. */
class PagaPress_Test_Fee_Cart {
	public $fees = array();
	public function add_fee( $name, $amount, $taxable = false ) {
		$this->fees[] = array( $name, $amount, $taxable );
	}
}

class PromotionsApiTest extends PagaPress_TestCase {

	public function setUp() {
		Api::enable( false );
		Api::open_pass();
	}

	public function test_disabled_returns_false() {
		$this->assertFalse( Api::virtual_discount( 'sidecart-reward', 'Reward', 5.0 ) );
		$this->assertCount( 0, Api::registered() );
	}

	public function test_registers_for_the_pass() {
		Api::enable( true );
		$this->assertTrue( Api::virtual_discount( 'SideCart Reward!', 'Reward: 10% off', 12.345, 'fixed' ) );
		$this->assertTrue( Api::virtual_discount( 'pct', 'Ten', 150, 'percent' ) );
		$reg = Api::close_pass();
		$this->assertSame( array( 'sidecartreward', 'pct' ), array_keys( $reg ) );
		$this->assertEquals( 12.345, $reg['sidecartreward']['amount'] );
		$this->assertEquals( 100.0, $reg['pct']['amount'], 'percent capped' );
		Api::open_pass();
		$this->assertCount( 0, Api::registered(), 'each pass starts empty' );
		Api::enable( false );
	}

	public function test_zero_amount_handled_without_coupon() {
		Api::enable( true );
		$this->assertTrue( Api::virtual_discount( 'x', 'X', 0.0 ) );
		$this->assertCount( 0, Api::registered() );
		Api::enable( false );
	}

	public function test_codes() {
		$this->assertSame( 'pagapress-sidecart-reward', Api::code( 'sidecart-reward' ) );
		$this->assertSame( 'pagapress-promo-12', Api::rule_code( 12 ) );
		$this->assertTrue( Api::is_pagapress_code( 'PAGAPRESS-promo-1' ) );
		$this->assertFalse( Api::is_pagapress_code( 'summer' ) );
	}

	public function test_sidecart_reward_uses_virtual_coupon_when_promotions_active() {
		Api::enable( true );
		$cart = new PagaPress_Test_Fee_Cart();
		$this->assertSame( 'coupon', Rewards::apply_discount( $cart, 10.0, 'Reward: 10% off' ) );
		$this->assertCount( 0, $cart->fees, 'never a negative fee' );
		$reg = Api::registered();
		$this->assertSame( 'Reward: 10% off', $reg['sidecart-reward']['label'] );
		$this->assertSame( 'fixed', $reg['sidecart-reward']['type'] );
		Api::enable( false );
	}

	public function test_sidecart_reward_falls_back_to_fee_when_promotions_disabled() {
		$cart = new PagaPress_Test_Fee_Cart();
		$this->assertSame( 'fee', Rewards::apply_discount( $cart, 10.0, 'Reward: 10% off' ) );
		$this->assertSame( array( array( 'Reward: 10% off', -10.0, false ) ), $cart->fees );
	}
}
