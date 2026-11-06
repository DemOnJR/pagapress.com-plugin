<?php

use PagaPress\Modules\Affiliates\CommissionResolver as R;

class AffiliatesCommissionResolverTest extends PagaPress_TestCase {

	private function rules() {
		return array(
			array( 'id' => 1, 'scope' => 'global', 'rate_type' => 'percent', 'rate' => 10 ),
			array( 'id' => 2, 'scope' => 'category', 'object_id' => 50, 'rate' => 12 ), // top-level cat.
			array( 'id' => 3, 'scope' => 'category', 'object_id' => 51, 'rate' => 8 ),  // child cat (depth 1).
			array( 'id' => 4, 'scope' => 'product', 'object_id' => 100, 'rate' => 15 ),
			array( 'id' => 5, 'scope' => 'group', 'group_id' => 3, 'rate' => 20 ),
			array( 'id' => 6, 'scope' => 'affiliate', 'affiliate_id' => 7, 'rate' => 25 ),
			array( 'id' => 7, 'scope' => 'affiliate_category', 'affiliate_id' => 7, 'object_id' => 50, 'rate' => 30 ),
			array( 'id' => 8, 'scope' => 'affiliate_product', 'affiliate_id' => 7, 'object_id' => 100, 'rate' => 40 ),
			array( 'id' => 9, 'scope' => 'affiliate_product', 'affiliate_id' => 7, 'object_id' => 101, 'rate_type' => 'flat', 'rate' => 3 ),
		);
	}

	private function line( $extra = array() ) {
		return array_merge( array( 'item_id' => 1, 'product_id' => 100, 'variation_id' => 0, 'qty' => 2, 'base' => 100.0, 'categories' => array( 50 => 0, 51 => 1 ) ), $extra );
	}

	public function test_full_order_walk() {
		$rules = $this->rules();
		$ctx   = array( 'affiliate_id' => 7, 'group_id' => 3 );

		// 1. affiliate + parent product.
		$r = ( new R( $rules, $ctx ) )->resolve( $this->line() );
		$this->assertSame( 'affiliate_product', $r['scope'] );
		$this->assertSame( 8, $r['rule']['id'] );

		// 1. variation beats parent.
		$r = ( new R( $rules, $ctx ) )->resolve( $this->line( array( 'variation_id' => 101 ) ) );
		$this->assertSame( 9, $r['rule']['id'], 'variation rule first' );

		// 2. affiliate + category when no affiliate+product.
		unset( $rules[7], $rules[8] );
		$r = ( new R( $rules, $ctx ) )->resolve( $this->line() );
		$this->assertSame( 'affiliate_category', $r['scope'] );

		// 3. affiliate.
		unset( $rules[6] );
		$r = ( new R( $rules, $ctx ) )->resolve( $this->line() );
		$this->assertSame( 'affiliate', $r['scope'] );

		// 4. group.
		unset( $rules[5] );
		$r = ( new R( $rules, $ctx ) )->resolve( $this->line() );
		$this->assertSame( 'group', $r['scope'] );

		// 5. product.
		unset( $rules[4] );
		$r = ( new R( $rules, $ctx ) )->resolve( $this->line() );
		$this->assertSame( 'product', $r['scope'] );

		// 6. category: deepest term (51, depth 1) beats the higher rate on the top-level term.
		unset( $rules[3] );
		$r = ( new R( $rules, $ctx ) )->resolve( $this->line() );
		$this->assertSame( 'category', $r['scope'] );
		$this->assertSame( 3, $r['rule']['id'], 'deepest category wins' );

		// 7. global.
		$r = ( new R( $rules, $ctx ) )->resolve( $this->line( array( 'categories' => array() ) ) );
		$this->assertSame( 'global', $r['scope'] );
	}

	public function test_other_affiliate_does_not_match_affiliate_rules() {
		$r = ( new R( $this->rules(), array( 'affiliate_id' => 99, 'group_id' => 0 ) ) )->resolve( $this->line() );
		$this->assertSame( 'product', $r['scope'] );
		$this->assertSame( 4, $r['rule']['id'] );
	}

	public function test_exclude_is_hard_stop() {
		$rules   = $this->rules();
		$rules[] = array( 'id' => 20, 'scope' => 'product', 'object_id' => 100, 'exclude' => true );
		$calc    = ( new R( $rules, array( 'affiliate_id' => 7 ) ) )->calculate( array( $this->line() ) );
		$this->assertTrue( $calc['lines'][0]['excluded'] );
		$this->assertSame( 0.0, $calc['amount'] );

		// Category exclusion also beats affiliate-specific product rules.
		$rules   = $this->rules();
		$rules[] = array( 'id' => 21, 'scope' => 'category', 'object_id' => 51, 'exclude' => true );
		$res     = ( new R( $rules, array( 'affiliate_id' => 7 ) ) )->resolve( $this->line() );
		$this->assertTrue( $res['excluded'] );

		// Exclusion of the parent applies to its variations.
		$rules   = $this->rules();
		$rules[] = array( 'id' => 22, 'scope' => 'product', 'object_id' => 100, 'exclude' => true );
		$res     = ( new R( $rules, array( 'affiliate_id' => 7 ) ) )->resolve( $this->line( array( 'variation_id' => 101 ) ) );
		$this->assertTrue( $res['excluded'] );
	}

	public function test_category_tie_breaks() {
		$line = $this->line( array( 'categories' => array( 60 => 1, 61 => 1, 62 => 0 ) ) );
		$base = array(
			array( 'id' => 1, 'scope' => 'category', 'object_id' => 60, 'rate' => 5 ),
			array( 'id' => 2, 'scope' => 'category', 'object_id' => 61, 'rate' => 9 ),
			array( 'id' => 3, 'scope' => 'category', 'object_id' => 62, 'rate' => 50 ),
		);
		// Same depth → highest commission.
		$this->assertSame( 2, ( new R( $base ) )->resolve( $line )['rule']['id'] );
		// Configurable "lowest".
		$this->assertSame( 1, ( new R( $base, array( 'tie_break' => 'lowest' ) ) )->resolve( $line )['rule']['id'] );
		// Priority beats rate at the same depth.
		$base[0]['priority'] = 5;
		$this->assertSame( 1, ( new R( $base ) )->resolve( $line )['rule']['id'] );
		// Equal everything → lowest id (deterministic, not alphabetical).
		$eq = array(
			array( 'id' => 9, 'scope' => 'category', 'object_id' => 60, 'rate' => 5 ),
			array( 'id' => 4, 'scope' => 'category', 'object_id' => 61, 'rate' => 5 ),
		);
		$this->assertSame( 4, ( new R( $eq ) )->resolve( $line )['rule']['id'] );
	}

	public function test_amounts_percent_flat_and_rounding() {
		$r = new R( array() );
		$this->assertSame( 12.35, $r->amount( array( 'base' => 123.456, 'qty' => 1 ), array( 'rate_type' => 'percent', 'rate' => 10 ) ) );
		$this->assertSame( 6.0, $r->amount( array( 'base' => 100, 'qty' => 3 ), array( 'rate_type' => 'flat', 'rate' => 2 ) ), 'flat × qty' );
		$this->assertSame( 5.0, $r->amount( array( 'base' => 5, 'qty' => 3 ), array( 'rate_type' => 'flat', 'rate' => 2 ) ), 'flat capped at base' );
		$this->assertSame( 0.0, $r->amount( array( 'base' => 0, 'qty' => 1 ), array( 'rate_type' => 'percent', 'rate' => 10 ) ) );
		$this->assertSame( 0.0, $r->amount( array( 'base' => -5, 'qty' => 1 ), array( 'rate_type' => 'flat', 'rate' => 1 ) ) );
		$this->assertSame( 0.0, $r->amount( array( 'base' => 50 ), null ) );
	}

	public function test_calculate_sums_lines_and_handles_shipping_line() {
		$rules = array(
			array( 'id' => 1, 'scope' => 'global', 'rate' => 10 ),
			array( 'id' => 2, 'scope' => 'product', 'object_id' => 100, 'rate' => 20 ),
		);
		$calc = ( new R( $rules, array( 'affiliate_id' => 7 ) ) )->calculate(
			array(
				$this->line( array( 'item_id' => 1, 'base' => 50 ) ),
				$this->line( array( 'item_id' => 2, 'product_id' => 200, 'base' => 30, 'categories' => array() ) ),
				array( 'item_id' => 3, 'product_id' => 0, 'base' => 10 ), // shipping pseudo-line → global only.
			)
		);
		$this->assertSame( 10.0, $calc['lines'][0]['commission'] );
		$this->assertSame( 3.0, $calc['lines'][1]['commission'] );
		$this->assertSame( 1.0, $calc['lines'][2]['commission'] );
		$this->assertSame( 'global', $calc['lines'][2]['scope'] );
		$this->assertSame( 14.0, $calc['amount'] );
		$this->assertSame( 90.0, $calc['base'] );
		$this->assertSame( '2', $calc['lines'][0]['rule_id'] );
	}

	public function test_inactive_rules_and_priority() {
		$rules = array(
			array( 'id' => 1, 'scope' => 'global', 'rate' => 10 ),
			array( 'id' => 2, 'scope' => 'product', 'object_id' => 100, 'rate' => 20, 'active' => false ),
			array( 'id' => 3, 'scope' => 'affiliate', 'affiliate_id' => 7, 'rate' => 11 ),
			array( 'id' => 4, 'scope' => 'affiliate', 'affiliate_id' => 7, 'rate' => 12, 'priority' => 2 ),
		);
		$this->assertSame( 4, ( new R( $rules, array( 'affiliate_id' => 7 ) ) )->resolve( $this->line() )['rule']['id'] );
		$this->assertSame( 'global', ( new R( $rules, array( 'affiliate_id' => 1 ) ) )->resolve( $this->line() )['scope'], 'inactive product rule skipped' );
		$this->assertSame( 'none', ( new R( array() ) )->resolve( $this->line() )['scope'] );
	}

	public function test_renewal_rules() {
		$rules = array(
			array( 'id' => 1, 'scope' => 'global', 'rate' => 10 ),
			array( 'id' => 2, 'scope' => 'global', 'rate' => 5, 'applies_to' => 'renewal', 'priority' => 1 ),
			array( 'id' => 3, 'scope' => 'product', 'object_id' => 100, 'exclude' => true ),
		);
		$line = $this->line( array( 'product_id' => 300, 'categories' => array() ) );
		$this->assertSame( 1, ( new R( $rules ) )->resolve( $line )['rule']['id'], 'renewal-only rule ignored on normal orders' );
		$this->assertSame( 2, ( new R( $rules, array( 'is_renewal' => true ) ) )->resolve( $line )['rule']['id'] );

		// Dedicated renewal rate overrides everything but exclusions.
		$ctx  = array( 'is_renewal' => true, 'renewal_rule' => array( 'rate_type' => 'percent', 'rate' => 3 ) );
		$calc = ( new R( $rules, $ctx ) )->calculate( array( $line, $this->line( array( 'item_id' => 2 ) ) ) );
		$this->assertSame( 'renewal', $calc['lines'][0]['scope'] );
		$this->assertSame( 3.0, $calc['lines'][0]['commission'] );
		$this->assertTrue( $calc['lines'][1]['excluded'] );
	}

	public function test_first_order_rules() {
		$rules = array(
			array( 'id' => 1, 'scope' => 'global', 'rate' => 10 ),
			array( 'id' => 2, 'scope' => 'global', 'rate' => 30, 'applies_to' => 'first_order', 'priority' => 1 ),
		);
		$this->assertSame( 2, ( new R( $rules, array( 'first_order' => true ) ) )->resolve( $this->line() )['rule']['id'] );
		$this->assertSame( 1, ( new R( $rules, array( 'first_order' => false ) ) )->resolve( $this->line() )['rule']['id'] );
	}

	public function test_meta_rule_ids_sort_after_numeric() {
		$rules = array(
			array( 'id' => 'p:100', 'scope' => 'product', 'object_id' => 100, 'rate' => 7 ),
			array( 'id' => 12, 'scope' => 'product', 'object_id' => 100, 'rate' => 9 ),
		);
		$this->assertSame( 12, ( new R( $rules ) )->resolve( $this->line() )['rule']['id'] );
	}

	public function test_normalize_rule_sanitizes() {
		$r = R::normalize_rule( array( 'scope' => 'bogus', 'rate_type' => 'weird', 'rate' => -5, 'applies_to' => 'x' ) );
		$this->assertSame( 'global', $r['scope'] );
		$this->assertSame( 'percent', $r['rate_type'] );
		$this->assertSame( 0.0, $r['rate'] );
		$this->assertSame( 'all', $r['applies_to'] );
	}
}
