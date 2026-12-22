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
}
