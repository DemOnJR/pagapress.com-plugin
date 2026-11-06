<?php

use PagaPress\Modules\SideCart\RewardsCalculator;
use PagaPress\Modules\SideCart\Recommendations;

class SideCartRewardsTest extends PagaPress_TestCase {

	private function calc(): RewardsCalculator {
		return new RewardsCalculator(
			array(
				array( 'index' => 1, 'amount' => 100, 'type' => 'percent_discount', 'value' => 10 ),
				array( 'index' => 2, 'amount' => 50, 'type' => 'free_shipping', 'value' => 0, 'label' => 'Free shipping' ),
				array( 'index' => 3, 'amount' => 75, 'type' => 'free_gift', 'value' => 321 ),
				array( 'index' => 4, 'amount' => 150, 'type' => 'fixed_discount', 'value' => 12 ),
			)
		);
	}

	public function test_normalize_sorts_and_drops_invalid() {
		$tiers = RewardsCalculator::normalize(
			array(
				array( 'amount' => 80, 'type' => 'fixed_discount', 'value' => 5 ),
				array( 'amount' => 0, 'type' => 'free_shipping' ),            // no threshold.
				array( 'amount' => 30, 'type' => 'teleport' ),               // bad type.
				array( 'amount' => 40, 'type' => 'percent_discount', 'value' => 0 ), // no value.
				array( 'amount' => 20, 'type' => 'free_shipping' ),
				array( 'amount' => 90, 'type' => 'percent_discount', 'value' => 400 ),
				'junk',
			)
		);
		$this->assertCount( 3, $tiers );
		$this->assertEquals( 20.0, $tiers[0]['amount'] );
		$this->assertSame( 'free_shipping', $tiers[0]['type'] );
		$this->assertEquals( 100.0, $tiers[2]['value'], 'percent capped' );
	}

	public function test_max_five_tiers() {
		$raw = array();
		for ( $i = 1; $i <= 8; $i++ ) {
			$raw[] = array( 'amount' => $i * 10, 'type' => 'free_shipping' );
		}
		$this->assertCount( 5, RewardsCalculator::normalize( $raw ) );
	}

	public function test_from_settings() {
		$tiers = RewardsCalculator::normalize(
			RewardsCalculator::from_settings(
				array(
					'tier1_amount' => '60',
					'tier1_type'   => 'free_shipping',
					'tier2_amount' => '',
					'tier2_type'   => 'free_gift',
					'tier3_amount' => '120',
					'tier3_type'   => 'free_gift',
					'tier3_value'  => '55',
					'tier3_label'  => ' Tote bag ',
				)
			)
		);
		$this->assertCount( 2, $tiers );
		$this->assertSame( 3, $tiers[1]['index'] );
		$this->assertSame( 'Tote bag', $tiers[1]['label'] );
	}

	public function test_evaluate_progress_and_next() {
		$r = $this->calc()->evaluate( 60 );
		$this->assertSame( array( 2 ), $r['unlocked'] );
		$this->assertSame( 3, $r['next']['index'] );
		$this->assertEquals( 15.0, $r['remaining'] );
		$this->assertEquals( 40.0, $r['progress'] );
		$this->assertFalse( $r['complete'] );
		$this->assertEquals( 150.0, $r['max'] );
		$this->assertEquals( 50.0, $r['tiers'][1]['position'] );
	}

	public function test_evaluate_boundaries() {
		$c = $this->calc();
		$r = $c->evaluate( 49.999 );
		$this->assertSame( array( 2 ), $r['unlocked'], 'half-cent tolerance' );
		$r = $c->evaluate( 0 );
		$this->assertSame( array(), $r['unlocked'] );
		$this->assertEquals( 50.0, $r['remaining'] );
		$r = $c->evaluate( 500 );
		$this->assertTrue( $r['complete'] );
		$this->assertEquals( 100.0, $r['progress'], 'progress capped' );
		$this->assertSame( null, $r['next'] );
		$this->assertEquals( 0.0, $r['remaining'] );
		$r = $c->evaluate( -5 );
		$this->assertEquals( 0.0, $r['amount'] );
	}

	public function test_no_tiers() {
		$c = new RewardsCalculator( array() );
		$this->assertFalse( $c->has_tiers() );
		$r = $c->evaluate( 10 );
		$this->assertFalse( $r['complete'] );
		$this->assertEquals( 0.0, $r['progress'] );
		$this->assertFalse( $c->free_shipping( 10 ) );
	}

	public function test_free_shipping_and_gifts() {
		$c = $this->calc();
		$this->assertFalse( $c->free_shipping( 49 ) );
		$this->assertTrue( $c->free_shipping( 50 ) );
		$this->assertSame( array(), $c->gifts( 74 ) );
		$this->assertSame( array( 3 => 321 ), $c->gifts( 75 ) );
	}

	public function test_discount_best_not_stacked_and_capped() {
		$c = $this->calc();
		$this->assertEquals( 0.0, $c->discount( 99, 99 )['amount'] );
		$d = $c->discount( 100, 100 );
		$this->assertEquals( 10.0, $d['amount'] );
		$this->assertSame( 1, $d['tier']['index'] );
		// 150: 10% of 150 = 15 beats fixed 12.
		$d = $c->discount( 150, 150 );
		$this->assertEquals( 15.0, $d['amount'] );
		$fixed = new RewardsCalculator( array( array( 'amount' => 10, 'type' => 'fixed_discount', 'value' => 50 ) ) );
		$this->assertEquals( 20.0, $fixed->discount( 20, 20 )['amount'], 'capped at base' );
	}

	public function test_recommendations_pick() {
		$valid = function ( $id ) {
			return 13 !== $id;
		};
		$ids = Recommendations::pick( array( 1, 2 ), array( 2, 3, 3, 13, 4 ), array( 5, 4 ), array( 6, 7 ), 'upsells_then_products', 4, $valid );
		$this->assertSame( array( 3, 4, 5, 6 ), $ids );
		$this->assertSame( array( 3, 4 ), Recommendations::pick( array(), array( 3, 4 ), array( 5 ), array( 6 ), 'none', 5 ) );
		$this->assertSame( array( 3, 6 ), Recommendations::pick( array(), array( 3 ), array( 5 ), array( 6 ), 'products', 5 ) );
		$this->assertSame( array( 3, 5 ), Recommendations::pick( array(), array( 3 ), array( 5 ), array( 6 ), 'upsells', 5 ) );
		$this->assertSame( array(), Recommendations::pick( array(), array( 3 ), array(), array(), 'none', 0 ) );
	}
}
