<?php

use PagaPress\Modules\Promotions\RuleSchema;

class PromotionsRuleSchemaTest extends PagaPress_TestCase {

	public function test_normalize_sanitizes_untrusted_input() {
		$r = RuleSchema::normalize(
			array(
				'id'       => '7',
				'name'     => '<script>x</script>Spring sale',
				'type'     => 'teleport',
				'stack'    => 'nope',
				'priority' => '99999',
				'discount' => array( 'type' => 'percent', 'value' => '150' ),
				'targets'  => array( 'products' => '3, 4,x', 'exclude_sale' => '1' ),
				'schedule' => array( 'start' => '2026-11-27T08:05', 'days' => array( 0, 1, 9, '5' ), 'from' => '25:00', 'to' => '18:30' ),
				'conditions' => array(
					array( 'type' => 'subtotal', 'op' => 'bad', 'value' => '50,5' ),
					array( 'type' => 'hack', 'value' => 1 ),
					array( 'type' => 'country', 'value' => 'de, xyz, A' ),
					array( 'type' => 'promo_link', 'op' => 'present', 'value' => 'vip-10!' ),
				),
			)
		);
		$this->assertSame( 7, $r['id'] );
		$this->assertSame( 'xSpring sale', $r['name'] );
		$this->assertSame( 'cart', $r['type'] );
		$this->assertSame( 'stackable', $r['stack'] );
		$this->assertSame( 9999, $r['priority'] );
		$this->assertEquals( 100.0, $r['discount']['value'] );
		$this->assertSame( array( 3, 4 ), $r['targets']['products'] );
		$this->assertTrue( $r['targets']['exclude_sale'] );
		$this->assertTrue( $r['targets']['exclude_subscriptions'], 'subscriptions excluded by default' );
		$this->assertSame( '2026-11-27 08:05', $r['schedule']['start'] );
		$this->assertSame( array( 1, 5 ), $r['schedule']['days'] );
		$this->assertSame( '', $r['schedule']['from'] );
		$this->assertSame( '18:30', $r['schedule']['to'] );
		$this->assertCount( 1, $r['conditions'], 'flat list becomes one group' );
		$group = $r['conditions'][0];
		$this->assertCount( 3, $group );
		$this->assertSame( 'gte', $group[0]['op'] );
		$this->assertEquals( 50.5, $group[0]['value'] );
		$this->assertSame( array( 'DE', 'XY' ), $group[1]['value'] );
		$this->assertSame( array( 'VIP-10' ), $group[2]['value'] );
	}

	public function test_errors() {
		$this->assertTrue( isset( RuleSchema::errors( RuleSchema::normalize( array( 'type' => 'cart' ) ) )['name'] ) );
		$this->assertTrue( isset( RuleSchema::errors( RuleSchema::normalize( array( 'name' => 'x', 'type' => 'tiers' ) ) )['tiers'] ) );
		$this->assertTrue( isset( RuleSchema::errors( RuleSchema::normalize( array( 'name' => 'x', 'type' => 'gift' ) ) )['gift'] ) );
		$this->assertCount( 0, RuleSchema::errors( RuleSchema::normalize( array( 'name' => 'x', 'type' => 'bogo' ) ) ) );
		$this->assertTrue( isset( RuleSchema::errors( RuleSchema::normalize( array( 'name' => 'x', 'type' => 'shipping', 'schedule' => array( 'start' => '2026-02-01', 'end' => '2026-01-01' ) ) ) )['schedule'] ) );
	}

	public function test_compile_sorts_filters_and_builds_maps() {
		$c = RuleSchema::compile(
			array(
				array( 'id' => 5, 'name' => 'gift', 'type' => 'gift', 'gift' => array( 'product_id' => 3 ) ),
				array( 'id' => 4, 'name' => 'cart b', 'type' => 'cart', 'priority' => 5, 'discount' => array( 'value' => 5 ) ),
				array( 'id' => 3, 'name' => 'cart a', 'type' => 'cart', 'priority' => 5, 'discount' => array( 'value' => 5 ) ),
				array( 'id' => 2, 'name' => 'paused', 'type' => 'product', 'status' => 'paused', 'discount' => array( 'value' => 5 ) ),
				array( 'id' => 1, 'name' => 'item', 'type' => 'product', 'priority' => 50, 'discount' => array( 'value' => 5 ), 'targets' => array( 'categories' => array( 9 ) ) ),
				array( 'id' => 6, 'name' => '', 'type' => 'product', 'discount' => array( 'value' => 5 ) ), // invalid.
			)
		);
		$ids = array_map(
			static function ( $r ) {
				return $r['id'];
			},
			$c['rules']
		);
		$this->assertSame( array( 1, 3, 4, 5 ), $ids );
		$this->assertSame( array( 9 => true ), $c['rules'][0]['match']['categories'] );
		$this->assertSame( 32, strlen( $c['hash'] ) );
	}

	public function test_cheap_conditions_first_and_promo_codes() {
		$c = RuleSchema::compile(
			array(
				array(
					'id'         => 1,
					'name'       => 'x',
					'type'       => 'cart',
					'discount'   => array( 'value' => 5 ),
					'conditions' => array(
						array( 'type' => 'total_spent', 'value' => 100 ),
						array( 'type' => 'products', 'value' => array( 1 ) ),
						array( 'type' => 'logged_in', 'value' => true ),
						array( 'type' => 'promo_link', 'op' => 'present', 'value' => 'BF' ),
					),
				),
			)
		);
		$types = array_column( $c['rules'][0]['conditions'][0], 'type' );
		$this->assertSame( 'total_spent', end( $types ) );
		$this->assertTrue( in_array( $types[0], array( 'logged_in', 'promo_link' ), true ) );
		$this->assertTrue( RuleSchema::needs_history( $c['rules'][0] ) );
		$this->assertSame( array( 'BF' ), RuleSchema::promo_codes( $c['rules'] ) );
	}
}
