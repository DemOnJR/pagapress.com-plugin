<?php

use PagaPress\Modules\Upsells\Rules;

class UpsellsRulesTest extends PagaPress_TestCase {

	private function ctx( array $over = array() ) {
		return array_merge(
			array(
				'product_ids'    => array( 10, 11 ),
				'category_ids'   => array( 5 ),
				'total'          => 80.0,
				'payment_method' => 'stripe',
			),
			$over
		);
	}

	public function test_normalize_conditions() {
		$c = Rules::normalize_conditions( array( 'products' => '3, 4,x,3', 'categories' => array( '0', '7' ), 'min_total' => '', 'payment_methods' => array( 'Stripe', 'b@d' ) ) );
		$this->assertSame( array( 3, 4 ), $c['products'] );
		$this->assertSame( array( 7 ), $c['categories'] );
		$this->assertSame( null, $c['min_total'] );
		$this->assertSame( array( 'stripe', 'bd' ), $c['payment_methods'] );
		$this->assertSame( 0.0, Rules::normalize_conditions( array( 'min_total' => '-5' ) )['min_total'] );
	}

	public function test_matches() {
		$this->assertTrue( Rules::matches( array(), $this->ctx() ) );
		$this->assertTrue( Rules::matches( array( 'products' => array( 99, 11 ) ), $this->ctx() ) );
		$this->assertFalse( Rules::matches( array( 'products' => array( 99 ) ), $this->ctx() ) );
		$this->assertTrue( Rules::matches( array( 'categories' => array( 5 ) ), $this->ctx() ) );
		$this->assertFalse( Rules::matches( array( 'categories' => array( 6 ) ), $this->ctx() ) );
		$this->assertTrue( Rules::matches( array( 'min_total' => 80 ), $this->ctx() ) );
		$this->assertFalse( Rules::matches( array( 'min_total' => 80.01 ), $this->ctx() ) );
		$this->assertTrue( Rules::matches( array( 'payment_methods' => array( 'bacs', 'stripe' ) ), $this->ctx() ) );
		$this->assertFalse( Rules::matches( array( 'payment_methods' => array( 'bacs' ) ), $this->ctx() ) );
		// AND across condition types.
		$this->assertFalse( Rules::matches( array( 'products' => array( 10 ), 'min_total' => 100 ), $this->ctx() ) );
	}

	public function test_select_priority_and_skip() {
		$offers = array(
			array( 'id' => 1, 'priority' => 5, 'product_id' => 50, 'skip_in_order' => true, 'conditions' => array() ),
			array( 'id' => 2, 'priority' => 20, 'product_id' => 10, 'skip_in_order' => true, 'conditions' => array() ),
			array( 'id' => 3, 'priority' => 10, 'product_id' => 51, 'skip_in_order' => true, 'conditions' => array( 'min_total' => 500 ) ),
			array( 'id' => 4, 'priority' => 10, 'product_id' => 52, 'skip_in_order' => true, 'conditions' => array() ),
			array( 'id' => 5, 'priority' => 10, 'product_id' => 53, 'skip_in_order' => true, 'conditions' => array() ),
		);
		// #2 is highest but its product is already in the order; #3 fails min total; #4 wins the tie over #5 (lower id).
		$this->assertSame( 4, Rules::select( $offers, $this->ctx() )['id'] );
		$offers[1]['skip_in_order'] = false;
		$this->assertSame( 2, Rules::select( $offers, $this->ctx() )['id'] );
		$this->assertSame( null, Rules::select( array(), $this->ctx() ) );
		$this->assertSame( null, Rules::select( array( array( 'id' => 9, 'priority' => 1, 'product_id' => 0 ) ), $this->ctx() ) );
	}

	public function test_price() {
		$this->assertSame( 80.0, Rules::price( 100, 'percent', 20 ) );
		$this->assertSame( 0.0, Rules::price( 100, 'percent', 150 ) );
		$this->assertSame( 85.5, Rules::price( 100, 'fixed', 14.5 ) );
		$this->assertSame( 0.0, Rules::price( 10, 'fixed', 15 ) );
		$this->assertSame( 9.99, Rules::price( 100, 'price', 9.99 ) );
		$this->assertSame( 100.0, Rules::price( 100, 'bogus', 5 ) );
		$this->assertSame( 33.0, Rules::price( 99, 'percent', 66.6667, 0 ) );
	}

	public function test_timeline() {
		$map = Rules::default_status_map();
		$t   = Rules::timeline( 'wc-processing', true, $map );
		$this->assertCount( 4, $t );
		$this->assertSame( 'done', $t[0]['state'] );
		$this->assertSame( 'current', $t[1]['state'] );
		$this->assertSame( 'upcoming', $t[3]['state'] );
		$this->assertSame( 'shipped', Rules::timeline( 'completed', true, $map )[2]['key'] );
		$this->assertSame( 'current', Rules::timeline( 'completed', true, $map )[2]['state'] );
		$digital = Rules::timeline( 'completed', false, $map );
		$this->assertCount( 3, $digital );
		$this->assertSame( 'current', $digital[2]['state'] );
		$this->assertSame( 'current', Rules::timeline( 'delivered', false, $map )[2]['state'] );
		$this->assertSame( null, Rules::timeline( 'failed', true, $map ) );
		$custom = Rules::timeline( 'in-transit', true, array_merge( $map, array( 'in-transit' => 2 ) ) );
		$this->assertSame( 'current', $custom[2]['state'] );
	}

	public function test_offer_state() {
		$now = 1000000;
		$s   = Rules::new_state( 7, $now, 15 );
		$this->assertSame( $now + 900, $s['expires'] );
		$this->assertSame( 'active', Rules::offer_state( $s, $now + 900 ) );
		$this->assertSame( 'expired', Rules::offer_state( $s, $now + 901 ) );
		$this->assertSame( 'active', Rules::offer_state( $s, $now + 950, 60 ) );
		$s['status'] = 'dismissed';
		$this->assertSame( 'dismissed', Rules::offer_state( $s, $now ) );
		$s['status'] = 'accepted';
		$this->assertSame( 'accepted', Rules::offer_state( $s, $now ) );
		$this->assertSame( 'none', Rules::offer_state( '', $now ) );
		$this->assertSame( 'none', Rules::offer_state( array( 'id' => 0 ), $now ) );
	}
}
