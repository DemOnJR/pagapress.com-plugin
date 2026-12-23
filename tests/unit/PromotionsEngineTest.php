<?php

use PagaPress\Modules\Promotions\CartContext;
use PagaPress\Modules\Promotions\Engine;
use PagaPress\Modules\Promotions\Reasons;
use PagaPress\Modules\Promotions\RuleSchema;

class PromotionsEngineTest extends PagaPress_TestCase {

	/** Compile raw rules (ids auto-assigned in order when missing). */
	private function rules( array $raw ): array {
		$n = 0;
		foreach ( $raw as &$r ) {
			$n++;
			$r['id']   = $r['id'] ?? $n;
			$r['name'] = $r['name'] ?? 'Rule ' . $r['id'];
		}
		unset( $r );
		return RuleSchema::compile( $raw )['rules'];
	}

	private function ctx( array $lines, array $extra = array() ): CartContext {
		$out = array();
		foreach ( $lines as $key => $l ) {
			$out[ $key ] = array_merge( array( 'product_id' => crc32( $key ) % 1000 + 1, 'qty' => 1 ), $l );
		}
		return CartContext::from_array( array_merge( array( 'lines' => $out, 'now' => 1767225600, 'timezone' => 'UTC' ), $extra ) );
	}

	private function run_engine( CartContext $ctx, array $rules, array $opts = array() ): array {
		return ( new Engine( $opts ) )->run( $ctx, $this->rules( $rules ) );
	}

	private function trace_for( array $res, int $id ): array {
		foreach ( $res['trace'] as $t ) {
			if ( $t['id'] === $id ) {
				return $t;
			}
		}
		return array();
	}

	/* ---------------------------------------------------------------- item price */

	public function test_product_percent_sets_line_price() {
		$res = $this->run_engine(
			$this->ctx( array( 'a' => array( 'product_id' => 10, 'price' => 20, 'qty' => 2 ) ) ),
			array( array( 'type' => 'product', 'discount' => array( 'type' => 'percent', 'value' => 25 ), 'targets' => array( 'products' => array( 10 ) ) ) )
		);
		$this->assertEquals( 15.0, $res['lines']['a']['price'] );
		$this->assertEquals( 10.0, $res['savings'] );
		$this->assertEquals( 10.0, $res['applied'][1]['amount'] );
	}

	public function test_fixed_price_never_raises_price() {
		$res = $this->run_engine(
			$this->ctx( array( 'a' => array( 'price' => 8 ) ) ),
			array( array( 'type' => 'product', 'discount' => array( 'type' => 'price', 'value' => 9 ) ) )
		);
		$this->assertEquals( 8.0, $res['lines']['a']['price'] );
		$this->assertSame( 'skipped', $this->trace_for( $res, 1 )['status'] );
	}

	public function test_best_price_wins_per_line() {
		$res = $this->run_engine(
			$this->ctx(
				array(
					'cheap' => array( 'product_id' => 1, 'price' => 10 ),
					'dear'  => array( 'product_id' => 2, 'price' => 100 ),
				)
			),
			array(
				array( 'type' => 'product', 'priority' => 1, 'discount' => array( 'type' => 'fixed', 'value' => 4 ) ), // better on cheap (40%).
				array( 'type' => 'product', 'priority' => 2, 'discount' => array( 'type' => 'percent', 'value' => 10 ) ), // better on dear (10).
			)
		);
		$this->assertEquals( 6.0, $res['lines']['cheap']['price'] );
		$this->assertEquals( 90.0, $res['lines']['dear']['price'] );
		$this->assertEquals( array( 1 ), array_keys( $res['lines']['cheap']['rules'] ) );
		$this->assertEquals( array( 2 ), array_keys( $res['lines']['dear']['rules'] ) );
	}

	public function test_best_price_does_not_stack_in_phase() {
		$res = $this->run_engine(
			$this->ctx( array( 'a' => array( 'price' => 100 ) ) ),
			array(
				array( 'type' => 'product', 'discount' => array( 'type' => 'percent', 'value' => 10 ) ),
				array( 'type' => 'product', 'discount' => array( 'type' => 'percent', 'value' => 20 ) ),
			)
		);
		$this->assertEquals( 80.0, $res['lines']['a']['price'] );
		$this->assertSame( 'not_best_price', $this->trace_for( $res, 1 )['reason'] );
	}

	public function test_sum_strategy_compounds_in_priority_order() {
		$res = $this->run_engine(
			$this->ctx( array( 'a' => array( 'price' => 100 ) ) ),
			array(
				array( 'type' => 'product', 'discount' => array( 'type' => 'percent', 'value' => 10 ) ),
				array( 'type' => 'product', 'discount' => array( 'type' => 'percent', 'value' => 20 ) ),
			),
			array( 'line_strategy' => 'sum' )
		);
		$this->assertEquals( 72.0, $res['lines']['a']['price'] );
	}

	public function test_first_strategy_uses_priority() {
		$res = $this->run_engine(
			$this->ctx( array( 'a' => array( 'price' => 100 ) ) ),
			array(
				array( 'type' => 'product', 'priority' => 5, 'discount' => array( 'type' => 'percent', 'value' => 10 ) ),
				array( 'type' => 'product', 'priority' => 1, 'discount' => array( 'type' => 'percent', 'value' => 5 ) ),
			),
			array( 'line_strategy' => 'first' )
		);
		$this->assertEquals( 95.0, $res['lines']['a']['price'] );
	}

	public function test_exclusions_sale_subscription_and_gifts() {
		$res = $this->run_engine(
			$this->ctx(
				array(
					'sale' => array( 'price' => 10, 'on_sale' => true ),
					'sub'  => array( 'price' => 10, 'subscription' => true ),
					'gift' => array( 'price' => 0, 'gift' => true ),
					'ok'   => array( 'price' => 10 ),
				)
			),
			array( array( 'type' => 'product', 'targets' => array( 'exclude_sale' => true ), 'discount' => array( 'type' => 'percent', 'value' => 50 ) ) )
		);
		$this->assertEquals( 10.0, $res['lines']['sale']['price'] );
		$this->assertEquals( 10.0, $res['lines']['sub']['price'], 'subscriptions excluded by default' );
		$this->assertEquals( 5.0, $res['lines']['ok']['price'] );
	}

	public function test_category_targeting_and_exclude_product() {
		$res = $this->run_engine(
			$this->ctx(
				array(
					'a' => array( 'product_id' => 1, 'price' => 10, 'categories' => array( 7 ) ),
					'b' => array( 'product_id' => 2, 'price' => 10, 'categories' => array( 7 ) ),
					'c' => array( 'product_id' => 3, 'price' => 10, 'categories' => array( 8 ) ),
				)
			),
			array( array( 'type' => 'product', 'targets' => array( 'categories' => array( 7 ), 'exclude_products' => array( 2 ) ), 'discount' => array( 'type' => 'percent', 'value' => 10 ) ) )
		);
		$this->assertEquals( 9.0, $res['lines']['a']['price'] );
		$this->assertEquals( 10.0, $res['lines']['b']['price'] );
		$this->assertEquals( 10.0, $res['lines']['c']['price'] );
	}

	/* ---------------------------------------------------------------- tiers */

	public function test_bulk_tiers_highest_reached() {
		$rule = array(
			'type'  => 'tiers',
			'tiers' => array(
				'mode'  => 'bulk',
				'tiers' => array(
					array( 'min' => 3, 'type' => 'percent', 'value' => 10 ),
					array( 'min' => 5, 'type' => 'percent', 'value' => 20 ),
				),
			),
		);
		$this->assertEquals( 10.0, $this->run_engine( $this->ctx( array( 'a' => array( 'price' => 10, 'qty' => 2 ) ) ), array( $rule ) )['lines']['a']['price'] );
		$this->assertEquals( 9.0, $this->run_engine( $this->ctx( array( 'a' => array( 'price' => 10, 'qty' => 4 ) ) ), array( $rule ) )['lines']['a']['price'] );
		$this->assertEquals( 8.0, $this->run_engine( $this->ctx( array( 'a' => array( 'price' => 10, 'qty' => 6 ) ) ), array( $rule ) )['lines']['a']['price'] );
	}

	public function test_tiered_mode_bands_average_price() {
		$rule = array(
			'type'  => 'tiers',
			'tiers' => array(
				'mode'  => 'tiered',
				'tiers' => array(
					array( 'min' => 3, 'type' => 'price', 'value' => 8 ),
					array( 'min' => 5, 'type' => 'price', 'value' => 6 ),
				),
			),
		);
		// Units: 10, 10, 8, 8, 6 = 42 → 8.40 each.
		$res = $this->run_engine( $this->ctx( array( 'a' => array( 'price' => 10, 'qty' => 5 ) ) ), array( $rule ) );
		$this->assertEquals( 8.4, $res['lines']['a']['price'] );
		$this->assertEquals( 8.0, $res['savings'] );
	}

	/** The line must cost what the tiers promise, not a rounded average times the quantity. */
	public function test_tiered_mode_adds_up_to_the_cent() {
		$rule = array(
			'type'  => 'tiers',
			'tiers' => array(
				'mode'  => 'tiered',
				'tiers' => array(
					array( 'min' => 2, 'type' => 'percent', 'value' => 10 ),
					array( 'min' => 4, 'type' => 'percent', 'value' => 25 ),
				),
			),
		);
		foreach ( array( 1 => 10.0, 2 => 19.0, 3 => 28.0, 7 => 58.0 ) as $qty => $total ) {
			$res = $this->run_engine( $this->ctx( array( 'a' => array( 'price' => 10, 'qty' => $qty ) ) ), array( $rule ) );
			$this->assertSame( $total, round( $res['lines']['a']['price'] * $qty, 2 ), $qty . ' items' );
			$this->assertEquals( 10.0 * $qty - $total, $res['savings'], $qty . ' items' );
		}
	}

	public function test_tiers_count_across_set_mix_and_match() {
		$rule = array(
			'type'  => 'tiers',
			'tiers' => array(
				'mode'  => 'bulk',
				'count' => 'set',
				'tiers' => array( array( 'min' => 4, 'type' => 'fixed', 'value' => 1 ) ),
			),
		);
		$lines = array(
			'a' => array( 'product_id' => 1, 'price' => 5, 'qty' => 2 ),
			'b' => array( 'product_id' => 2, 'price' => 7, 'qty' => 2 ),
		);
		$res = $this->run_engine( $this->ctx( $lines ), array( $rule ) );
		$this->assertEquals( 4.0, $res['lines']['a']['price'] );
		$this->assertEquals( 6.0, $res['lines']['b']['price'] );
		$rule['tiers']['count'] = 'line';
		$res                    = $this->run_engine( $this->ctx( $lines ), array( $rule ) );
		$this->assertEquals( 5.0, $res['lines']['a']['price'], 'per line: 2 < 4' );
	}

	public function test_tiers_see_item_phase_output() {
		$res = $this->run_engine(
			$this->ctx( array( 'a' => array( 'price' => 100, 'qty' => 3 ) ) ),
			array(
				array( 'type' => 'product', 'discount' => array( 'type' => 'percent', 'value' => 10 ) ),
				array( 'type' => 'tiers', 'tiers' => array( 'tiers' => array( array( 'min' => 3, 'type' => 'percent', 'value' => 10 ) ) ) ),
			)
		);
		$this->assertEquals( 81.0, $res['lines']['a']['price'] );
	}

	/* ---------------------------------------------------------------- BOGO */

	private function bogo( array $b, array $extra = array() ): array {
		return array_merge( array( 'type' => 'bogo', 'bogo' => $b ), $extra );
	}

	public function test_bogo_same_product_cheapest_free() {
		$res = $this->run_engine(
			$this->ctx(
				array(
					'a' => array( 'product_id' => 1, 'price' => 10, 'qty' => 2 ),
					'c' => array( 'product_id' => 2, 'price' => 5, 'qty' => 2 ),
				)
			),
			array( $this->bogo( array( 'buy_qty' => 1, 'get_qty' => 1 ) ) )
		);
		// 4 units: the two cheapest (5 + 5) are free.
		$this->assertEquals( 10.0, $res['coupons'][1]['total'] );
		$this->assertEquals( array( 'c' => 10.0 ), $res['coupons'][1]['lines'] );
		$this->assertEquals( 10.0, $res['lines']['a']['price'], 'BOGO never changes the item price' );
	}

	public function test_bogo_odd_quantity_and_buy_two_get_one() {
		$res = $this->run_engine( $this->ctx( array( 'a' => array( 'price' => 10, 'qty' => 3 ) ) ), array( $this->bogo( array( 'buy_qty' => 1, 'get_qty' => 1 ) ) ) );
		$this->assertEquals( 10.0, $res['coupons'][1]['total'], '3 units → 1 free' );
		$res = $this->run_engine( $this->ctx( array( 'a' => array( 'price' => 10, 'qty' => 7 ) ) ), array( $this->bogo( array( 'buy_qty' => 2, 'get_qty' => 1 ) ) ) );
		$this->assertEquals( 20.0, $res['coupons'][1]['total'], '7 units of B2G1 → 2 free' );
		$res = $this->run_engine( $this->ctx( array( 'a' => array( 'price' => 10, 'qty' => 1 ) ) ), array( $this->bogo( array( 'buy_qty' => 1, 'get_qty' => 1 ) ) ) );
		$this->assertCount( 0, $res['coupons'] );
		$this->assertSame( 'quantity_not_reached', $this->trace_for( $res, 1 )['reason'] );
	}

	public function test_bogo_max_applications() {
		$res = $this->run_engine( $this->ctx( array( 'a' => array( 'price' => 10, 'qty' => 10 ) ) ), array( $this->bogo( array( 'buy_qty' => 1, 'get_qty' => 1, 'max_apps' => 2 ) ) ) );
		$this->assertEquals( 20.0, $res['coupons'][1]['total'] );
	}

	public function test_bogo_different_product_percent() {
		$res = $this->run_engine(
			$this->ctx(
				array(
					'shirt' => array( 'product_id' => 1, 'price' => 30, 'qty' => 2 ),
					'sock'  => array( 'product_id' => 2, 'price' => 8, 'qty' => 3 ),
				)
			),
			array(
				$this->bogo(
					array( 'buy_qty' => 1, 'get_qty' => 1, 'get' => 'products', 'get_products' => array( 2 ), 'discount_type' => 'percent', 'value' => 50 ),
					array( 'targets' => array( 'products' => array( 1 ) ) )
				),
			)
		);
		// 2 shirts → 2 socks at 50%.
		$this->assertEquals( array( 'sock' => 8.0 ), $res['coupons'][1]['lines'] );
	}

	public function test_bogo_units_used_once_across_rules() {
		$res = $this->run_engine(
			$this->ctx( array( 'a' => array( 'price' => 10, 'qty' => 2 ) ) ),
			array(
				$this->bogo( array( 'buy_qty' => 1, 'get_qty' => 1 ), array( 'priority' => 1 ) ),
				$this->bogo( array( 'buy_qty' => 1, 'get_qty' => 1 ), array( 'priority' => 2 ) ),
			)
		);
		$this->assertEquals( 10.0, $res['savings'] );
		$this->assertSame( 'skipped', $this->trace_for( $res, 2 )['status'] );
	}

	public function test_bogo_fixed_off_capped_at_unit_price() {
		$res = $this->run_engine( $this->ctx( array( 'a' => array( 'price' => 4, 'qty' => 2 ) ) ), array( $this->bogo( array( 'discount_type' => 'fixed', 'value' => 6 ) ) ) );
		$this->assertEquals( 4.0, $res['coupons'][1]['total'] );
	}

	/* ---------------------------------------------------------------- cart */

	public function test_cart_percent_on_post_bogo_subtotal() {
		$res = $this->run_engine(
			$this->ctx( array( 'a' => array( 'price' => 10, 'qty' => 2 ), 'b' => array( 'price' => 30, 'qty' => 1 ) ) ),
			array(
				$this->bogo( array(), array( 'targets' => array( 'products' => array() ), 'priority' => 1 ) ),
				array( 'type' => 'cart', 'discount' => array( 'type' => 'percent', 'value' => 10 ) ),
			)
		);
		// BOGO: 3 units (10, 10, 30): cheapest 10 free → remaining 40 → 10% = 4.
		$this->assertEquals( 10.0, $res['coupons'][1]['total'] );
		$this->assertEquals( 4.0, $res['coupons'][2]['total'] );
		$this->assertEquals( 14.0, $res['savings'] );
	}

	public function test_cart_fixed_allocation_rounds_to_total() {
		$res = $this->run_engine(
			$this->ctx( array( 'a' => array( 'price' => 10 ), 'b' => array( 'price' => 10 ), 'c' => array( 'price' => 10 ) ) ),
			array( array( 'type' => 'cart', 'discount' => array( 'type' => 'fixed', 'value' => 10 ) ) )
		);
		$lines = $res['coupons'][1]['lines'];
		$this->assertEquals( 10.0, round( array_sum( $lines ), 2 ) );
		$this->assertCount( 3, $lines );
	}

	public function test_cart_fixed_never_exceeds_subtotal() {
		$res = $this->run_engine( $this->ctx( array( 'a' => array( 'price' => 6 ) ) ), array( array( 'type' => 'cart', 'discount' => array( 'type' => 'fixed', 'value' => 50 ) ) ) );
		$this->assertEquals( 6.0, $res['coupons'][1]['total'] );
	}

	public function test_individual_use_coupon_blocks_coupon_rules_unless_opted_in() {
		$ctx = $this->ctx( array( 'a' => array( 'price' => 100 ) ), array( 'individual_use' => true, 'coupons' => array( 'vip' ) ) );
		$res = $this->run_engine(
			$ctx,
			array(
				array( 'type' => 'cart', 'discount' => array( 'type' => 'percent', 'value' => 10 ) ),
				array( 'type' => 'cart', 'with_individual_use' => true, 'discount' => array( 'type' => 'fixed', 'value' => 5 ) ),
				array( 'type' => 'product', 'discount' => array( 'type' => 'percent', 'value' => 5 ) ),
			)
		);
		$this->assertSame( 'individual_use_coupon', $this->trace_for( $res, 1 )['reason'] );
		$this->assertEquals( 5.0, $res['coupons'][2]['total'] );
		$this->assertEquals( 95.0, $res['lines']['a']['price'], 'item prices still apply' );
	}

	/* ---------------------------------------------------------------- stacking */

	public function test_exclusive_in_phase_skips_lower_priority_only() {
		$res = $this->run_engine(
			$this->ctx( array( 'a' => array( 'price' => 100 ) ) ),
			array(
				array( 'id' => 1, 'type' => 'cart', 'priority' => 1, 'discount' => array( 'type' => 'fixed', 'value' => 5 ) ),
				array( 'id' => 2, 'type' => 'cart', 'priority' => 2, 'stack' => 'exclusive_phase', 'discount' => array( 'type' => 'fixed', 'value' => 10 ) ),
				array( 'id' => 3, 'type' => 'cart', 'priority' => 3, 'discount' => array( 'type' => 'fixed', 'value' => 20 ) ),
				array( 'id' => 4, 'type' => 'product', 'discount' => array( 'type' => 'percent', 'value' => 10 ) ),
			)
		);
		$this->assertTrue( isset( $res['coupons'][1] ) );
		$this->assertTrue( isset( $res['coupons'][2] ) );
		$this->assertFalse( isset( $res['coupons'][3] ) );
		$this->assertSame( 'exclusive_phase:2', $this->trace_for( $res, 3 )['reason'] );
		$this->assertEquals( 90.0, $res['lines']['a']['price'], 'other phases unaffected' );
	}

	public function test_exclusive_all_skips_everything_but_shipping_and_gifts() {
		$res = $this->run_engine(
			$this->ctx( array( 'a' => array( 'price' => 100 ) ) ),
			array(
				array( 'id' => 1, 'type' => 'product', 'discount' => array( 'type' => 'percent', 'value' => 10 ) ),
				array( 'id' => 2, 'type' => 'cart', 'stack' => 'exclusive_all', 'discount' => array( 'type' => 'percent', 'value' => 30 ) ),
				array( 'id' => 3, 'type' => 'shipping' ),
				array( 'id' => 4, 'type' => 'gift', 'gift' => array( 'product_id' => 99 ) ),
			)
		);
		$this->assertEquals( 100.0, $res['lines']['a']['price'] );
		$this->assertSame( 'exclusive_all:2', $this->trace_for( $res, 1 )['reason'] );
		$this->assertEquals( 30.0, $res['coupons'][2]['total'] );
		$this->assertSame( 'free', $res['shipping']['type'] );
		$this->assertEquals( 99, $res['gifts'][4]['product_id'] );
	}

	public function test_exclusive_all_without_effect_does_not_block() {
		$res = $this->run_engine(
			$this->ctx( array( 'a' => array( 'price' => 100, 'qty' => 1 ) ) ),
			array(
				array( 'id' => 1, 'type' => 'product', 'discount' => array( 'type' => 'percent', 'value' => 10 ) ),
				array( 'id' => 2, 'type' => 'bogo', 'stack' => 'exclusive_all', 'bogo' => array( 'buy_qty' => 1, 'get_qty' => 1 ) ),
			)
		);
		$this->assertEquals( 90.0, $res['lines']['a']['price'] );
	}

	/** "No other discount" must never make a cart dearer than the prices in the shop. */
	public function test_exclusive_all_gives_way_to_a_better_price() {
		$rules = array(
			array( 'id' => 1, 'type' => 'product', 'discount' => array( 'type' => 'percent', 'value' => 30 ) ),
			array( 'id' => 2, 'type' => 'cart', 'stack' => 'exclusive_all', 'discount' => array( 'type' => 'percent', 'value' => 5 ) ),
		);
		$ctx = $this->ctx( array( 'a' => array( 'price' => 10, 'qty' => 3 ) ) );
		$res = $this->run_engine( $ctx, $rules );
		$this->assertEquals( 7.0, $res['lines']['a']['price'] );
		$this->assertSame( array(), $res['coupons'] );
		$this->assertEquals( 9.0, $res['savings'] );
		$this->assertSame( 'not_best_price', $this->trace_for( $res, 2 )['reason'] );

		$res = $this->run_engine( $ctx, $rules, array( 'line_strategy' => 'first' ) );
		$this->assertEquals( 1.5, $res['savings'], 'the owner chose that the order decides' );
	}

	public function test_exclusive_all_percentage_leaves_better_priced_products_alone() {
		$res = $this->run_engine(
			$this->ctx(
				array(
					'sale'  => array( 'product_id' => 1, 'price' => 100 ),
					'plain' => array( 'product_id' => 2, 'price' => 100 ),
				)
			),
			array(
				array( 'id' => 1, 'type' => 'product', 'targets' => array( 'products' => array( 1 ) ), 'discount' => array( 'type' => 'percent', 'value' => 30 ) ),
				array( 'id' => 2, 'type' => 'cart', 'stack' => 'exclusive_all', 'discount' => array( 'type' => 'percent', 'value' => 15 ) ),
			)
		);
		$this->assertEquals( 70.0, $res['lines']['sale']['price'] );
		$this->assertEquals( 100.0, $res['lines']['plain']['price'] );
		$this->assertEquals( array( 'plain' => 15.0 ), $res['coupons'][2]['lines'] );
		$this->assertEquals( 45.0, $res['savings'] );
	}

	public function test_exclusive_all_quantity_discount_counts_from_the_original_price() {
		$rules = array(
			array( 'id' => 1, 'type' => 'product', 'discount' => array( 'type' => 'percent', 'value' => 10 ) ),
			array( 'id' => 2, 'type' => 'tiers', 'stack' => 'exclusive_all', 'tiers' => array( 'mode' => 'bulk', 'tiers' => array( array( 'min' => 2, 'type' => 'percent', 'value' => 25 ) ) ) ),
			array( 'id' => 3, 'type' => 'cart', 'discount' => array( 'type' => 'percent', 'value' => 10 ) ),
		);
		$res = $this->run_engine( $this->ctx( array( 'a' => array( 'price' => 100, 'qty' => 2 ) ) ), $rules );
		$this->assertEquals( 75.0, $res['lines']['a']['price'], 'not on top of the 10%' );
		$this->assertSame( array(), $res['coupons'] );
		$this->assertSame( 'not_best_price', $this->trace_for( $res, 1 )['reason'] );
		$this->assertSame( 'exclusive_all:2', $this->trace_for( $res, 3 )['reason'] );

		$res = $this->run_engine( $this->ctx( array( 'a' => array( 'price' => 100, 'qty' => 1 ) ) ), $rules );
		$this->assertEquals( 90.0, $res['lines']['a']['price'], 'too few items: the others apply' );
		$this->assertEquals( 9.0, $res['coupons'][3]['total'] );
	}

	/** Two for one on one product may not take the discount off another product. */
	public function test_exclusive_all_bogo_keeps_only_its_own_products() {
		$res = $this->run_engine(
			$this->ctx(
				array(
					'cup' => array( 'product_id' => 1, 'price' => 10, 'qty' => 2 ),
					'tea' => array( 'product_id' => 2, 'price' => 50 ),
				)
			),
			array(
				array( 'id' => 1, 'type' => 'product', 'discount' => array( 'type' => 'percent', 'value' => 10 ) ),
				array( 'id' => 2, 'type' => 'bogo', 'stack' => 'exclusive_all', 'targets' => array( 'products' => array( 1 ) ), 'bogo' => array( 'buy_qty' => 1, 'get_qty' => 1 ) ),
			)
		);
		$this->assertEquals( 10.0, $res['lines']['cup']['price'] );
		$this->assertEquals( 10.0, $res['coupons'][2]['total'] );
		$this->assertEquals( 45.0, $res['lines']['tea']['price'] );
	}

	/** With "both count", a promotion for one product that wants no other of its kind left all other products dearer. */
	public function test_exclusive_in_phase_leaves_other_products_alone() {
		$res = $this->run_engine(
			$this->ctx(
				array(
					'a' => array( 'product_id' => 1, 'price' => 100 ),
					'b' => array( 'product_id' => 2, 'price' => 100 ),
				)
			),
			array(
				array( 'id' => 1, 'type' => 'product', 'discount' => array( 'type' => 'percent', 'value' => 10 ) ),
				array( 'id' => 2, 'type' => 'product', 'stack' => 'exclusive_phase', 'targets' => array( 'products' => array( 1 ) ), 'discount' => array( 'type' => 'fixed', 'value' => 1 ) ),
				array( 'id' => 3, 'type' => 'product', 'discount' => array( 'type' => 'percent', 'value' => 20 ) ),
			),
			array( 'line_strategy' => 'sum' )
		);
		$this->assertEquals( 72.0, $res['lines']['b']['price'] );
		$this->assertEquals( 72.0, $res['lines']['a']['price'], 'the better of the two' );
	}

	public function test_reasons_are_sentences() {
		$res = $this->run_engine(
			$this->ctx( array( 'a' => array( 'price' => 100 ) ) ),
			array(
				array( 'id' => 1, 'name' => 'Ten off', 'type' => 'product', 'discount' => array( 'type' => 'percent', 'value' => 10 ) ),
				array( 'id' => 2, 'name' => 'Club', 'type' => 'cart', 'stack' => 'exclusive_all', 'discount' => array( 'type' => 'percent', 'value' => 30 ) ),
				array( 'id' => 3, 'type' => 'cart', 'conditions' => array( array( array( 'type' => 'subtotal', 'op' => 'gte', 'value' => 500 ) ) ), 'discount' => array( 'type' => 'percent', 'value' => 50 ) ),
				array( 'id' => 4, 'type' => 'bogo', 'bogo' => array( 'buy_qty' => 5, 'get_qty' => 1 ) ),
			)
		);
		$this->assertSame( '"Club" allows no other discount.', Reasons::text( $this->trace_for( $res, 1 )['reason'], $res['trace'] ) );
		$this->assertSame( '', Reasons::text( $this->trace_for( $res, 2 )['reason'], $res['trace'] ) );
		$this->assertSame( 'Its condition was not met: The cart is worth.', Reasons::text( $this->trace_for( $res, 3 )['reason'], $res['trace'] ) );
		$this->assertSame( '"Club" allows no other discount.', Reasons::text( $this->trace_for( $res, 4 )['reason'], $res['trace'] ) );
		$this->assertSame( 'It reached the most it can take off one order. The limit for one order was reached.', Reasons::text( 'applied,capped,order_cap' ) );
		$this->assertSame( '"#7" allows no other promotion of the same kind.', Reasons::text( 'exclusive_phase:7' ) );
	}

	/* ---------------------------------------------------------------- guards */

	public function test_max_discount_cap_per_rule() {
		$res = $this->run_engine(
			$this->ctx( array( 'a' => array( 'price' => 100, 'qty' => 2 ) ) ),
			array(
				array( 'type' => 'product', 'max_discount' => 15, 'discount' => array( 'type' => 'percent', 'value' => 50 ) ),
				array( 'type' => 'cart', 'max_discount' => 10, 'discount' => array( 'type' => 'percent', 'value' => 50 ) ),
			)
		);
		$this->assertEquals( 92.5, $res['lines']['a']['price'] );
		$this->assertEquals( 10.0, $res['coupons'][2]['total'] );
		$this->assertContains( 'capped', $this->trace_for( $res, 1 )['reason'] );
	}

	public function test_margin_floor_takes_back_coupons_first() {
		$res = $this->run_engine(
			$this->ctx( array( 'a' => array( 'price' => 100 ) ) ),
			array(
				array( 'type' => 'product', 'discount' => array( 'type' => 'percent', 'value' => 30 ) ),
				array( 'type' => 'cart', 'discount' => array( 'type' => 'fixed', 'value' => 30 ) ),
			),
			array( 'floor_percent' => 50 )
		);
		$this->assertEquals( 70.0, $res['lines']['a']['price'] );
		$this->assertEquals( 20.0, $res['coupons'][2]['total'] );
		$this->assertEquals( 50.0, $res['savings'] );
	}

	public function test_order_cap_percent() {
		$res = $this->run_engine(
			$this->ctx( array( 'a' => array( 'price' => 100 ) ) ),
			array( array( 'type' => 'cart', 'discount' => array( 'type' => 'percent', 'value' => 60 ) ) ),
			array( 'max_order_percent' => 25 )
		);
		$this->assertEquals( 25.0, $res['coupons'][1]['total'] );
	}

	public function test_never_negative() {
		$res = $this->run_engine(
			$this->ctx( array( 'a' => array( 'price' => 5 ) ) ),
			array(
				array( 'type' => 'product', 'discount' => array( 'type' => 'fixed', 'value' => 50 ) ),
				array( 'type' => 'cart', 'discount' => array( 'type' => 'fixed', 'value' => 50 ) ),
			)
		);
		$this->assertEquals( 0.0, $res['lines']['a']['price'] );
		$this->assertCount( 0, $res['coupons'] );
	}

	/* ---------------------------------------------------------------- conditions, shipping, gifts, currency */

	public function test_conditions_and_or_groups_and_trace() {
		$rule = array(
			'type'       => 'cart',
			'discount'   => array( 'type' => 'percent', 'value' => 10 ),
			'conditions' => array(
				array( array( 'type' => 'subtotal', 'op' => 'gte', 'value' => 100 ), array( 'type' => 'logged_in', 'op' => 'is', 'value' => true ) ),
				array( array( 'type' => 'promo_link', 'op' => 'present', 'value' => 'VIP' ) ),
			),
		);
		$res = $this->run_engine( $this->ctx( array( 'a' => array( 'price' => 50 ) ) ), array( $rule ) );
		$this->assertSame( 'condition:logged_in', $this->trace_for( $res, 1 )['reason'], 'cheap check first' );
		$res = $this->run_engine( $this->ctx( array( 'a' => array( 'price' => 50 ) ), array( 'promo_codes' => array( 'vip' ) ) ), array( $rule ) );
		$this->assertEquals( 5.0, $res['coupons'][1]['total'] );
		$res = $this->run_engine( $this->ctx( array( 'a' => array( 'price' => 150 ) ), array( 'customer' => array( 'logged_in' => true ) ) ), array( $rule ) );
		$this->assertEquals( 15.0, $res['coupons'][1]['total'] );
	}

	public function test_history_is_lazy_and_loaded_once() {
		$calls = 0;
		$ctx   = $this->ctx(
			array( 'a' => array( 'price' => 50 ) ),
			array(
				'history' => function () use ( &$calls ) {
					$calls++;
					return array( 'order_count' => 0, 'total_spent' => 0 );
				},
			)
		);
		$rules = array(
			array( 'type' => 'cart', 'discount' => array( 'type' => 'percent', 'value' => 10 ), 'conditions' => array( array( 'type' => 'first_order', 'value' => true ) ) ),
			array( 'type' => 'product', 'discount' => array( 'type' => 'percent', 'value' => 10 ), 'conditions' => array( array( 'type' => 'order_count', 'op' => 'lt', 'value' => 1 ) ) ),
			array( 'type' => 'shipping', 'conditions' => array( array( 'type' => 'subtotal', 'op' => 'gte', 'value' => 999 ), array( 'type' => 'total_spent', 'op' => 'gte', 'value' => 1 ) ) ),
		);
		$res = $this->run_engine( $ctx, $rules );
		$this->assertSame( 1, $calls );
		$this->assertTrue( isset( $res['coupons'][1] ) );
		$this->assertSame( null, $res['shipping'] );

		$calls = 0;
		$ctx2  = $this->ctx( array( 'a' => array( 'price' => 50 ) ), array( 'history' => function () use ( &$calls ) { $calls++; return array(); } ) );
		$this->run_engine( $ctx2, array( $rules[2] ) );
		$this->assertSame( 0, $calls, 'cheap failing condition short-circuits before history' );
	}

	public function test_coupon_role_country_conditions() {
		$base = array( 'type' => 'cart', 'discount' => array( 'type' => 'fixed', 'value' => 1 ) );
		$ctx  = $this->ctx( array( 'a' => array( 'price' => 50 ) ), array( 'coupons' => array( 'SUMMER' ), 'country' => 'de', 'customer' => array( 'logged_in' => true, 'roles' => array( 'wholesale' ) ) ) );
		$ok   = function ( array $conds ) use ( $base, $ctx ) {
			return isset( $this->run_engine( $ctx, array( array_merge( $base, array( 'conditions' => $conds ) ) ) )['coupons'][1] );
		};
		$this->assertTrue( $ok( array( array( 'type' => 'coupon', 'op' => 'present', 'value' => 'summer' ) ) ) );
		$this->assertFalse( $ok( array( array( 'type' => 'coupon', 'op' => 'absent' ) ) ) );
		$this->assertTrue( $ok( array( array( 'type' => 'country', 'op' => 'any', 'value' => 'DE, AT' ) ) ) );
		$this->assertFalse( $ok( array( array( 'type' => 'country', 'op' => 'none', 'value' => array( 'DE' ) ) ) ) );
		$this->assertTrue( $ok( array( array( 'type' => 'role', 'op' => 'any', 'value' => array( 'wholesale' ) ) ) ) );
		$this->assertTrue( $ok( array( array( 'type' => 'item_count', 'op' => 'eq', 'value' => 1 ) ) ) );
	}

	public function test_best_shipping_wins_and_gifts() {
		$res = $this->run_engine(
			$this->ctx( array( 'a' => array( 'price' => 50 ) ) ),
			array(
				array( 'id' => 1, 'type' => 'shipping', 'shipping' => array( 'type' => 'percent', 'value' => 50 ) ),
				array( 'id' => 2, 'type' => 'shipping', 'shipping' => array( 'type' => 'free', 'methods' => array( 'flat_rate' ) ) ),
				array( 'id' => 3, 'type' => 'gift', 'stack' => 'exclusive_phase', 'gift' => array( 'product_id' => 5 ) ),
				array( 'id' => 4, 'type' => 'gift', 'gift' => array( 'product_id' => 6 ) ),
			)
		);
		$this->assertSame( 2, $res['shipping']['rule'] );
		$this->assertEquals( array( 'flat_rate' ), $res['shipping']['methods'] );
		$this->assertEquals( array( 3 ), array_keys( $res['gifts'] ) );
	}

	public function test_currency_rate_converts_fixed_amounts_and_thresholds() {
		$res = $this->run_engine(
			$this->ctx( array( 'a' => array( 'price' => 150 ) ), array( 'rate' => 1.5 ) ),
			array( array( 'type' => 'cart', 'discount' => array( 'type' => 'fixed', 'value' => 10 ), 'conditions' => array( array( 'type' => 'subtotal', 'op' => 'gte', 'value' => 100 ) ) ) )
		);
		$this->assertEquals( 15.0, $res['coupons'][1]['total'] );
		$res = $this->run_engine(
			$this->ctx( array( 'a' => array( 'price' => 140 ) ), array( 'rate' => 1.5 ) ),
			array( array( 'type' => 'cart', 'discount' => array( 'type' => 'fixed', 'value' => 10 ), 'conditions' => array( array( 'type' => 'subtotal', 'op' => 'gte', 'value' => 100 ) ) ) )
		);
		$this->assertCount( 0, $res['coupons'] );
	}

	public function test_empty_cart_and_gift_only_cart_get_nothing() {
		$res = $this->run_engine( $this->ctx( array( 'g' => array( 'price' => 0, 'gift' => true ) ) ), array( array( 'type' => 'gift', 'gift' => array( 'product_id' => 5 ) ) ) );
		$this->assertCount( 0, $res['gifts'] );
		$this->assertSame( 'empty_cart', $this->trace_for( $res, 1 )['reason'] );
	}

	public function test_deterministic_and_fast() {
		$lines = array();
		for ( $i = 1; $i <= 20; $i++ ) {
			$lines[ 'k' . $i ] = array( 'product_id' => $i, 'price' => 3 + $i, 'qty' => 1 + $i % 4, 'categories' => array( $i % 5 ) );
		}
		$rules = array();
		for ( $i = 1; $i <= 30; $i++ ) {
			$types   = array( 'product', 'tiers', 'bogo', 'cart', 'shipping', 'gift' );
			$rules[] = array(
				'type'       => $types[ $i % 6 ],
				'priority'   => $i % 3,
				'discount'   => array( 'type' => 'percent', 'value' => 5 ),
				'tiers'      => array( 'tiers' => array( array( 'min' => 2, 'type' => 'percent', 'value' => 5 ) ) ),
				'gift'       => array( 'product_id' => 500 + $i ),
				'targets'    => array( 'categories' => array( $i % 5 ) ),
				'conditions' => array( array( 'type' => 'subtotal', 'op' => 'gte', 'value' => 10 ) ),
			);
		}
		$compiled = $this->rules( $rules );
		$ctx      = CartContext::from_array( array( 'lines' => $lines, 'now' => 1767225600 ) );
		$t        = microtime( true );
		$a        = ( new Engine() )->run( $ctx, $compiled );
		$ms       = ( microtime( true ) - $t ) * 1000;
		$b        = ( new Engine() )->run( $ctx, $compiled );
		$this->assertSame( json_encode( $a ), json_encode( $b ) );
		$this->assertTrue( $ms < 50, 'evaluation took ' . round( $ms, 2 ) . ' ms' );
	}
}
