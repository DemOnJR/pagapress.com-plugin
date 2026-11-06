<?php

use PagaPress\Modules\Bumps\RulesEngine;
use PagaPress\Modules\Bumps\Pricing;
use PagaPress\Modules\Bumps\BumpConfig;
use PagaPress\Modules\Bumps\Selector;

class BumpsRulesEngineTest extends PagaPress_TestCase {

	private function ctx( array $over = array() ): array {
		return array_merge(
			array(
				'product_ids'  => array( 10, 11 ),
				'category_ids' => array( 5, 6 ),
				'subtotal'     => 49.99,
				'item_count'   => 3,
				'logged_in'    => true,
				'roles'        => array( 'customer' ),
				'country'      => 'de',
				'coupons'      => array( 'SAVE10' ),
			),
			$over
		);
	}

	private function g( array ...$conds ): array {
		return array( 'conditions' => $conds );
	}

	private function c( string $type, $value ): array {
		return array( 'type' => $type, 'value' => $value );
	}

	public function test_no_rules_matches() {
		$e = new RulesEngine();
		$this->assertTrue( $e->matches( array(), $this->ctx() ) );
		$this->assertTrue( $e->matches( array( array( 'conditions' => array() ) ), $this->ctx() ), 'empty groups are ignored' );
	}

	public function test_and_inside_group() {
		$e = new RulesEngine();
		$rules = array( $this->g( $this->c( 'subtotal_gte', 40 ), $this->c( 'item_count_gte', 3 ) ) );
		$this->assertTrue( $e->matches( $rules, $this->ctx() ) );
		$rules = array( $this->g( $this->c( 'subtotal_gte', 40 ), $this->c( 'item_count_gte', 4 ) ) );
		$this->assertFalse( $e->matches( $rules, $this->ctx() ) );
	}

	public function test_or_between_groups() {
		$e = new RulesEngine();
		$rules = array(
			$this->g( $this->c( 'subtotal_gte', 100 ) ),
			$this->g( $this->c( 'billing_country_in', array( 'DE', 'AT' ) ) ),
		);
		$this->assertTrue( $e->matches( $rules, $this->ctx() ) );
		$this->assertFalse( $e->matches( $rules, $this->ctx( array( 'country' => 'FR' ) ) ) );
	}

	public function test_products_and_categories() {
		$e = new RulesEngine();
		$ctx = RulesEngine::normalize_context( $this->ctx() );
		$this->assertTrue( $e->condition_matches( $this->c( 'product_in_cart', array( 10, 11 ) ), $ctx ) );
		$this->assertFalse( $e->condition_matches( $this->c( 'product_in_cart', array( 10, 12 ) ), $ctx ), 'all required' );
		$this->assertFalse( $e->condition_matches( $this->c( 'product_in_cart', array() ), $ctx ), 'empty list never matches' );
		$this->assertTrue( $e->condition_matches( $this->c( 'any_product_in_cart', array( 99, 11 ) ), $ctx ) );
		$this->assertFalse( $e->condition_matches( $this->c( 'any_product_in_cart', array( 99 ) ), $ctx ) );
		$this->assertTrue( $e->condition_matches( $this->c( 'category_in_cart', '7,6' ), $ctx ), 'csv accepted' );
		$this->assertFalse( $e->condition_matches( $this->c( 'category_in_cart', array( 7 ) ), $ctx ) );
	}

	public function test_subtotal_equal_boundary_with_float_noise() {
		$e   = new RulesEngine();
		$ctx = RulesEngine::normalize_context( $this->ctx( array( 'subtotal' => 0.1 + 0.2 ) ) ); // 0.30000000000000004
		$this->assertTrue( $e->condition_matches( $this->c( 'subtotal_gte', 0.3 ), $ctx ) );
		$this->assertTrue( $e->condition_matches( $this->c( 'subtotal_lte', 0.3 ), $ctx ) );
		$ctx = RulesEngine::normalize_context( $this->ctx( array( 'subtotal' => 49.999999 ) ) );
		$this->assertTrue( $e->condition_matches( $this->c( 'subtotal_gte', '50' ), $ctx ), 'equal to threshold counts' );
		$ctx = RulesEngine::normalize_context( $this->ctx( array( 'subtotal' => 49.9 ) ) );
		$this->assertFalse( $e->condition_matches( $this->c( 'subtotal_gte', 50 ), $ctx ) );
		$this->assertFalse( $e->condition_matches( $this->c( 'subtotal_gte', 'abc' ), $ctx ), 'non numeric fails' );
	}

	public function test_customer_conditions() {
		$e   = new RulesEngine();
		$ctx = RulesEngine::normalize_context( $this->ctx() );
		$this->assertTrue( $e->condition_matches( $this->c( 'logged_in', true ), $ctx ) );
		$this->assertFalse( $e->condition_matches( $this->c( 'logged_in', false ), $ctx ) );
		$guest = RulesEngine::normalize_context( $this->ctx( array( 'logged_in' => false, 'roles' => array() ) ) );
		$this->assertTrue( $e->condition_matches( $this->c( 'logged_in', 'no' ), $guest ) );
		$this->assertTrue( $e->condition_matches( $this->c( 'user_role', array( 'wholesale', 'customer' ) ), $ctx ) );
		$this->assertFalse( $e->condition_matches( $this->c( 'user_role', array( 'customer' ) ), $guest ) );
	}

	public function test_country_conditions() {
		$e   = new RulesEngine();
		$ctx = RulesEngine::normalize_context( $this->ctx() );
		$this->assertTrue( $e->condition_matches( $this->c( 'billing_country_in', array( 'de' ) ), $ctx ), 'case-insensitive' );
		$this->assertFalse( $e->condition_matches( $this->c( 'billing_country_not_in', array( 'DE' ) ), $ctx ) );
		$this->assertTrue( $e->condition_matches( $this->c( 'billing_country_not_in', array( 'US' ) ), $ctx ) );
		$none = RulesEngine::normalize_context( $this->ctx( array( 'country' => '' ) ) );
		$this->assertFalse( $e->condition_matches( $this->c( 'billing_country_in', array( 'DE' ) ), $none ), 'unknown country is not "in"' );
		$this->assertTrue( $e->condition_matches( $this->c( 'billing_country_not_in', array( 'DE' ) ), $none ) );
	}

	public function test_coupon_condition() {
		$e   = new RulesEngine();
		$ctx = RulesEngine::normalize_context( $this->ctx() );
		$this->assertTrue( $e->condition_matches( $this->c( 'coupon_applied', array( 'save10' ) ), $ctx ) );
		$this->assertFalse( $e->condition_matches( $this->c( 'coupon_applied', array( 'other' ) ), $ctx ) );
		$this->assertTrue( $e->condition_matches( $this->c( 'coupon_applied', array() ), $ctx ), 'empty = any coupon' );
		$none = RulesEngine::normalize_context( $this->ctx( array( 'coupons' => array() ) ) );
		$this->assertFalse( $e->condition_matches( $this->c( 'coupon_applied', array() ), $none ) );
	}

	public function test_unknown_type_fails_closed() {
		$e = new RulesEngine();
		$this->assertFalse( $e->matches( array( $this->g( $this->c( 'weather_is', 'sunny' ) ) ), $this->ctx() ) );
	}

	public function test_offer_not_in_cart() {
		$e = new RulesEngine();
		$this->assertFalse( $e->offer_not_in_cart( array( 11, 0 ), $this->ctx() ) );
		$this->assertTrue( $e->offer_not_in_cart( array( 30, 3 ), $this->ctx() ) );
	}

	public function test_sanitize_rules() {
		$raw = array(
			array(
				'conditions' => array(
					array( 'type' => 'subtotal_gte', 'value' => '25.5' ),
					array( 'type' => 'evil', 'value' => 1 ),
					array( 'type' => 'billing_country_in', 'value' => 'de, xx1, at' ),
					array( 'type' => 'product_in_cart', 'value' => 'a,b' ),
					array( 'type' => 'logged_in', 'value' => 'yes' ),
					array( 'type' => 'coupon_applied', 'value' => ' SUMMER , ' ),
				),
			),
			array( 'conditions' => array() ),
			'garbage',
		);
		$out = RulesEngine::sanitize( $raw );
		$this->assertCount( 1, $out );
		$conds = $out[0]['conditions'];
		$this->assertCount( 4, $conds );
		$this->assertSame( array( 'type' => 'subtotal_gte', 'value' => 25.5 ), $conds[0] );
		$this->assertSame( array( 'DE', 'AT' ), $conds[1]['value'] );
		$this->assertSame( true, $conds[2]['value'] );
		$this->assertSame( array( 'summer' ), $conds[3]['value'] );
		$this->assertSame( array(), RulesEngine::sanitize( 'nope' ) );
	}

	public function test_pricing() {
		$this->assertEquals( 18.0, Pricing::price( 20, 'percent', 10 ) );
		$this->assertEquals( 15.0, Pricing::price( 20, 'fixed', 5 ) );
		$this->assertEquals( 0.0, Pricing::price( 20, 'fixed', 50 ), 'never negative' );
		$this->assertEquals( 9.99, Pricing::price( 20, 'fixed_price', 9.99 ) );
		$this->assertEquals( 20.0, Pricing::price( 20, 'fixed_price', 30 ), 'never above base' );
		$this->assertEquals( 0.0, Pricing::price( 20, 'percent', 150 ) );
		$this->assertEquals( 20.0, Pricing::price( 20, 'none', 5 ) );
		$this->assertEquals( 20.0, Pricing::price( 20, 'bogus', 5 ) );
		$this->assertEquals( 2.0, Pricing::saving( 20, 'percent', 10 ) );
		$this->assertSame( 'none', Pricing::sanitize_type( 'x' ) );
	}

	public function test_config_sanitize() {
		$c = BumpConfig::sanitize(
			array(
				'offer_id'       => '42',
				'discount_type'  => 'percent',
				'discount_value' => '250',
				'headline'       => '<b>Add</b> gift wrap',
				'slot'           => 'nowhere',
				'active'         => '1',
				'start'          => 200,
				'end'            => 100,
				'rules'          => array( array( 'conditions' => array( array( 'type' => 'item_count_gte', 'value' => 2 ) ) ) ),
			)
		);
		$this->assertSame( 42, $c['offer_id'] );
		$this->assertEquals( 100.0, $c['discount_value'], 'percent capped' );
		$this->assertSame( 'Add gift wrap', $c['headline'] );
		$this->assertSame( 'before_payment', $c['slot'] );
		$this->assertTrue( $c['active'] );
		$this->assertFalse( $c['exclude_in_cart'] );
		$this->assertSame( 200, $c['end'], 'end not before start' );
		$this->assertCount( 1, $c['rules'] );
	}

	public function test_schedule() {
		$c = array_merge( BumpConfig::defaults(), array( 'start' => 100, 'end' => 200 ) );
		$this->assertFalse( BumpConfig::in_schedule( $c, 99 ) );
		$this->assertTrue( BumpConfig::in_schedule( $c, 150 ) );
		$this->assertFalse( BumpConfig::in_schedule( $c, 201 ) );
		$this->assertTrue( BumpConfig::in_schedule( BumpConfig::defaults(), 5 ) );
	}

	private function bump( int $id, array $config, array $extra = array() ): array {
		return array_merge(
			array(
				'id'        => $id,
				'config'    => array_merge( BumpConfig::defaults(), array( 'offer_id' => 100 + $id ), $config ),
				'offer_ids' => array( 100 + $id ),
				'available' => true,
				'in_cart'   => false,
			),
			$extra
		);
	}

	public function test_selector_filters_sorts_and_limits() {
		$s     = new Selector( new RulesEngine() );
		$bumps = array(
			$this->bump( 1, array( 'priority' => 20 ) ),
			$this->bump( 2, array( 'priority' => 5 ) ),
			$this->bump( 3, array( 'priority' => 5, 'slot' => 'side_cart' ) ),
			$this->bump( 4, array( 'active' => false ) ),
			$this->bump( 5, array(), array( 'available' => false ) ),
			$this->bump( 6, array( 'start' => time() + 3600 ) ),
			$this->bump( 7, array( 'rules' => array( array( 'conditions' => array( array( 'type' => 'subtotal_gte', 'value' => 1000 ) ) ) ) ) ),
			$this->bump( 8, array( 'priority' => 30 ), array( 'in_cart' => true ) ),
		);
		$ids = array_column( $s->select( $bumps, 'before_payment', $this->ctx(), time(), 0 ), 'id' );
		$this->assertSame( array( 8, 2, 1 ), $ids, 'accepted first, then priority' );
		$ids = array_column( $s->select( $bumps, 'before_payment', $this->ctx(), time(), 2 ), 'id' );
		$this->assertSame( array( 8, 2 ), $ids );
		$ids = array_column( $s->select( $bumps, 'side_cart', $this->ctx(), time(), 0 ), 'id' );
		$this->assertSame( array( 3 ), $ids );
		$ids = array_column( $s->select( $bumps, 'block', $this->ctx(), time(), 0 ), 'id' );
		$this->assertSame( array( 8, 2, 1 ), $ids, 'block = all checkout slots, no side cart' );
	}

	public function test_selector_excludes_offer_already_in_cart() {
		$s    = new Selector( new RulesEngine() );
		$bump = $this->bump( 1, array( 'offer_id' => 11 ), array( 'offer_ids' => array( 11 ) ) );
		$this->assertFalse( $s->eligible( $bump, $this->ctx(), time() ) );
		$bump['config']['exclude_in_cart'] = false;
		$this->assertTrue( $s->eligible( $bump, $this->ctx(), time() ) );
		// Variation offer whose parent is in the cart.
		$bump = $this->bump( 2, array( 'offer_id' => 55 ), array( 'offer_ids' => array( 55, 10 ) ) );
		$this->assertFalse( $s->eligible( $bump, $this->ctx(), time() ) );
	}
}
