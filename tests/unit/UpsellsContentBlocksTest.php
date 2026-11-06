<?php

use PagaPress\Modules\Upsells\ContentBlocks;
use PagaPress\Modules\Upsells\Rules;

class UpsellsContentBlocksTest extends PagaPress_TestCase {

	private function ctx( array $over = array() ) {
		return array_merge(
			array(
				'product_ids'      => array( 10, 11 ),
				'category_ids'     => array( 5 ),
				'total'            => 80.0,
				'payment_method'   => 'cod',
				'shipping_methods' => array( 'flat_rate', 'flat_rate:3' ),
			),
			$over
		);
	}

	public function test_shipping_condition() {
		$c = Rules::normalize_conditions( array( 'shipping_methods' => array( 'Flat_Rate:3', 'b@d', '', 'flat_rate:3' ) ) );
		$this->assertSame( array( 'flat_rate:3', 'bd' ), $c['shipping_methods'] );
		$this->assertTrue( Rules::matches( array( 'shipping_methods' => array( 'flat_rate' ) ), $this->ctx() ) );
		$this->assertTrue( Rules::matches( array( 'shipping_methods' => array( 'flat_rate:3' ) ), $this->ctx() ) );
		$this->assertFalse( Rules::matches( array( 'shipping_methods' => array( 'flat_rate:4' ) ), $this->ctx() ) );
		$this->assertFalse( Rules::matches( array( 'shipping_methods' => array( 'local_pickup' ) ), $this->ctx( array( 'shipping_methods' => array() ) ) ) );
		$this->assertTrue( Rules::matches( array(), $this->ctx( array( 'shipping_methods' => array() ) ) ) );
	}

	public function test_normalize() {
		$blocks = ContentBlocks::normalize(
			array(
				array( 'id' => 'A1', 'title' => ' Ebook <b>notes</b> ', 'html' => '<p>Download</p>', 'position' => 'before', 'priority' => '5', 'conditions' => array( 'categories' => '5' ) ),
				array( 'html' => '   ' ),
				array( 'id' => 'a1', 'html' => 'dup id', 'position' => 'nowhere', 'enabled' => '' ),
				array( 'id' => 'x', 'html' => 'deleted', 'delete' => '1' ),
				'garbage',
			),
			static function ( $i ) {
				return 'gen' . $i;
			}
		);
		$this->assertCount( 2, $blocks );
		$this->assertSame( 'a1', $blocks[0]['id'] );
		$this->assertSame( 'Ebook notes', $blocks[0]['title'] );
		$this->assertSame( 'before', $blocks[0]['position'] );
		$this->assertSame( 5, $blocks[0]['priority'] );
		$this->assertTrue( $blocks[0]['enabled'] );
		$this->assertSame( array( 5 ), $blocks[0]['conditions']['categories'] );
		$this->assertSame( 'gen2', $blocks[1]['id'], 'duplicate id regenerated' );
		$this->assertSame( 'after', $blocks[1]['position'] );
		$this->assertFalse( $blocks[1]['enabled'] );
		$this->assertSame( 10, $blocks[1]['priority'] );
	}

	public function test_select_all_matching_by_priority() {
		$blocks = ContentBlocks::normalize(
			array(
				array( 'id' => 'low', 'html' => 'low', 'position' => 'after', 'priority' => 1 ),
				array( 'id' => 'ebook', 'html' => 'ebook', 'position' => 'after', 'priority' => 20, 'conditions' => array( 'products' => array( 11 ) ) ),
				array( 'id' => 'tie', 'html' => 'tie', 'position' => 'after', 'priority' => 1 ),
				array( 'id' => 'care', 'html' => 'care', 'position' => 'after', 'priority' => 50, 'conditions' => array( 'categories' => array( 9 ) ) ),
				array( 'id' => 'before', 'html' => 'before', 'position' => 'before' ),
				array( 'id' => 'off', 'html' => 'off', 'position' => 'after', 'priority' => 99, 'enabled' => false ),
				array( 'id' => 'big', 'html' => 'big', 'position' => 'after', 'priority' => 30, 'conditions' => array( 'min_total' => 100 ) ),
				array( 'id' => 'paypal', 'html' => 'pp', 'position' => 'after', 'priority' => 30, 'conditions' => array( 'payment_methods' => array( 'ppcp-gateway' ) ) ),
				array( 'id' => 'ship', 'html' => 'ship', 'position' => 'after', 'priority' => 40, 'conditions' => array( 'shipping_methods' => array( 'flat_rate' ) ) ),
			)
		);
		$ids = array_map(
			static function ( $b ) {
				return $b['id'];
			},
			ContentBlocks::select( $blocks, $this->ctx(), 'after' )
		);
		$this->assertSame( array( 'ship', 'ebook', 'low', 'tie' ), $ids );
		$this->assertCount( 1, ContentBlocks::select( $blocks, $this->ctx(), 'before' ) );
		$this->assertCount( 0, ContentBlocks::select( array(), $this->ctx(), 'after' ) );
	}

	public function test_merge() {
		$this->assertSame( 'Hi Jo, order 12 {unknown}', ContentBlocks::merge( 'Hi {first_name}, order {order_number} {unknown}', array( 'first_name' => 'Jo', 'order_number' => '12' ) ) );
	}
}
