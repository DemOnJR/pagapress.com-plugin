<?php

use PagaPress\Modules\Bumps\Visibility;

class BumpsVisibilityTest extends PagaPress_TestCase {

	private function facts( array $over = array() ) {
		return array_merge(
			array(
				'active'         => true,
				'safe_mode'      => false,
				'product'        => '',
				'start'          => 0,
				'end'            => 0,
				'now'            => 1000,
				'slot'           => 'before_payment',
				'sidecart_on'    => true,
				'sidecart_bumps' => true,
				'ahead'          => 0,
				'limit'          => 2,
			),
			$over
		);
	}

	private function reason( array $over = array() ) {
		return Visibility::reason( $this->facts( $over ) );
	}

	public function test_nothing_in_the_way() {
		$this->assertSame( '', $this->reason() );
		$this->assertSame( '', $this->reason( array( 'start' => 900, 'end' => 1100, 'ahead' => 1 ) ) );
	}

	public function test_the_first_reason_wins() {
		$this->assertSame( 'off', $this->reason( array( 'active' => false, 'product' => 'deleted' ) ) );
		$this->assertSame( 'safe_mode', $this->reason( array( 'safe_mode' => true, 'product' => 'stock' ) ) );
		$this->assertSame( 'stock', $this->reason( array( 'product' => 'stock', 'start' => 2000 ) ) );
		$this->assertSame( 'not_started', $this->reason( array( 'start' => 2000 ) ) );
		$this->assertSame( 'ended', $this->reason( array( 'end' => 999 ) ) );
	}

	public function test_place() {
		$side = array( 'slot' => 'side_cart' );
		$this->assertSame( 'sidecart_off', $this->reason( $side + array( 'sidecart_on' => false ) ) );
		$this->assertSame( 'sidecart_no_bumps', $this->reason( $side + array( 'sidecart_bumps' => false ) ) );
		$this->assertSame( '', $this->reason( array( 'sidecart_on' => false ) ) );
		$this->assertSame( 'crowded', $this->reason( array( 'ahead' => 2 ) ) );
		$this->assertSame( '', $this->reason( array( 'ahead' => 5, 'limit' => 0 ) ) );
	}

	public function test_state() {
		$this->assertSame( 'on', Visibility::state( '' ) );
		$this->assertSame( 'off', Visibility::state( 'ended' ) );
		$this->assertSame( 'warning', Visibility::state( 'deleted' ) );
	}

	private function rules( array ...$conditions ) {
		return array( array( 'conditions' => $conditions ) );
	}

	public function test_trigger_needs_one_thing_to_add() {
		$this->assertSame( null, Visibility::trigger( array() ) );
		$this->assertSame( array( 'product', 7 ), Visibility::trigger( $this->rules( array( 'type' => 'product_in_cart', 'value' => array( 7 ) ) ) ) );
		$this->assertSame( null, Visibility::trigger( $this->rules( array( 'type' => 'product_in_cart', 'value' => array( 7, 8 ) ) ) ) );
		$this->assertSame( array( 'product', 7 ), Visibility::trigger( $this->rules( array( 'type' => 'any_product_in_cart', 'value' => array( 7, 8 ) ) ) ) );
		$this->assertSame( array( 'category', 3 ), Visibility::trigger( $this->rules( array( 'type' => 'category_in_cart', 'value' => array( 3 ) ) ) ) );
		$this->assertSame( null, Visibility::trigger( $this->rules( array( 'type' => 'subtotal_gte', 'value' => 50 ) ) ) );
		$either = array(
			array( 'conditions' => array( array( 'type' => 'subtotal_gte', 'value' => 50 ) ) ),
			array( 'conditions' => array( array( 'type' => 'category_in_cart', 'value' => array( 4 ) ) ) ),
		);
		$this->assertSame( array( 'category', 4 ), Visibility::trigger( $either ) );
	}

	public function test_conditions_use_names() {
		$name = static function ( $kind, $value ) {
			return $kind . ':' . $value;
		};
		$this->assertSame( '', Visibility::conditions( array(), false, $name ) );
		$text = Visibility::conditions(
			$this->rules( array( 'type' => 'subtotal_gte', 'value' => 50 ), array( 'type' => 'category_in_cart', 'value' => array( 1, 2, 3, 4, 5 ) ) ),
			false,
			$name
		);
		$this->assertTrue( false !== strpos( $text, 'money:50' ) );
		$this->assertTrue( false !== strpos( $text, 'category:3' ) );
		$this->assertTrue( false === strpos( $text, 'category:4' ) );
		$this->assertTrue( false !== strpos( $text, '2 more' ) );
		$this->assertTrue( '' !== Visibility::conditions( array(), true, $name ) );
	}

	public function test_rules_that_need_the_offered_product() {
		// 11 and 12 are variations of 10; 7 is a simple product.
		$parent = static function ( int $id ): int {
			return in_array( $id, array( 11, 12 ), true ) ? 10 : 0;
		};
		$has    = static function ( ...$ids ) {
			return array( 'type' => 'product_in_cart', 'value' => $ids );
		};
		$any    = static function ( ...$ids ) {
			return array( 'type' => 'any_product_in_cart', 'value' => $ids );
		};
		$needs  = function ( array $offer, array ...$groups ) use ( $parent ) {
			$rules = array();
			foreach ( $groups as $conditions ) {
				$rules[] = array( 'conditions' => $conditions );
			}
			return Visibility::needs_offer( $rules, $offer, $parent );
		};
		$this->assertFalse( $needs( array( 7, 0 ) ) );
		$this->assertTrue( $needs( array( 7, 0 ), array( $has( 7 ) ) ) );
		$this->assertTrue( $needs( array( 7, 0 ), array( $has( 8, 7 ) ) ) );
		$this->assertFalse( $needs( array( 7, 0 ), array( $any( 7, 8 ) ) ) );
		$this->assertTrue( $needs( array( 7, 0 ), array( $any( 7 ) ) ) );
		$this->assertTrue( $needs( array( 11, 10 ), array( $has( 10 ) ) ) );
		$this->assertTrue( $needs( array( 11, 10 ), array( $any( 11, 12 ) ) ) );
		$this->assertFalse( $needs( array( 7, 0 ), array( $has( 7 ) ), array( array( 'type' => 'subtotal_gte', 'value' => 50 ) ) ) );
		$this->assertTrue( $needs( array( 7, 0 ), array( $has( 7 ) ), array( $has( 7 ), $has( 8 ) ) ) );
		$this->assertSame( 'excluded', $this->reason( array( 'excluded' => true ) ) );
		$this->assertSame( 'warning', Visibility::state( 'excluded' ) );
	}

	public function test_what_a_link_meets() {
		$context = array( 'product_ids' => array( 7 ), 'subtotal' => 20, 'item_count' => 1 );
		$this->assertTrue( Visibility::link_meets( array(), $context ) );
		$this->assertTrue( Visibility::link_meets( $this->rules( array( 'type' => 'product_in_cart', 'value' => array( 7 ) ) ), $context ) );
		$this->assertTrue( Visibility::link_meets( $this->rules( array( 'type' => 'subtotal_gte', 'value' => 10 ) ), $context ) );
		$this->assertFalse( Visibility::link_meets( $this->rules( array( 'type' => 'subtotal_gte', 'value' => 50 ) ), $context ) );
		$this->assertFalse( Visibility::link_meets( $this->rules( array( 'type' => 'item_count_gte', 'value' => 3 ) ), $context ) );
		$this->assertFalse( Visibility::link_meets( $this->rules( array( 'type' => 'user_role', 'value' => array( 'wholesale' ) ) ), $context ) );
		$this->assertFalse( Visibility::link_meets( $this->rules( array( 'type' => 'billing_country_not_in', 'value' => array( 'RO' ) ) ), $context ) );
	}
}
