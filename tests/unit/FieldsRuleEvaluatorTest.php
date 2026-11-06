<?php

use PagaPress\Modules\Fields\RuleEvaluator as R;

class FieldsRuleEvaluatorTest extends PagaPress_TestCase {

	private function ctx( array $values = array(), array $extra = array() ): array {
		return array_merge(
			array(
				'values'     => $values,
				'products'   => array( 10, 11 ),
				'categories' => array( 5 ),
				'subtotal'   => 49.99,
			),
			$extra
		);
	}

	public function test_no_rules_is_visible() {
		$this->assertTrue( R::visible( array(), $this->ctx() ) );
		$this->assertTrue( R::visible( null, $this->ctx() ) );
		$this->assertTrue( R::visible( array( 'match' => 'all', 'rules' => array() ), $this->ctx() ) );
	}

	public function test_field_operators() {
		$c = array( 'rules' => array( array( 'type' => 'field', 'field' => 'billing_company', 'operator' => 'equals', 'value' => 'ACME ' ) ) );
		$this->assertTrue( R::visible( $c, $this->ctx( array( 'billing_company' => 'acme' ) ) ) );
		$this->assertFalse( R::visible( $c, $this->ctx( array( 'billing_company' => 'Other' ) ) ) );

		$c['rules'][0]['operator'] = 'not_equals';
		$this->assertTrue( R::visible( $c, $this->ctx( array( 'billing_company' => 'Other' ) ) ) );

		$c['rules'][0]['operator'] = 'empty';
		$this->assertTrue( R::visible( $c, $this->ctx( array() ) ) );
		$this->assertFalse( R::visible( $c, $this->ctx( array( 'billing_company' => 'x' ) ) ) );

		$c['rules'][0]['operator'] = 'not_empty';
		$this->assertTrue( R::visible( $c, $this->ctx( array( 'billing_company' => 'x' ) ) ) );
	}

	public function test_checkbox_truthy_equals() {
		$c = array( 'rules' => array( array( 'type' => 'field', 'field' => 'pagapress_gift', 'operator' => 'equals', 'value' => 'yes' ) ) );
		$this->assertTrue( R::visible( $c, $this->ctx( array( 'pagapress_gift' => 1 ) ) ) );
		$this->assertFalse( R::visible( $c, $this->ctx( array( 'pagapress_gift' => '' ) ) ) );
	}

	public function test_country_in_list() {
		$c = array( 'rules' => array( array( 'type' => 'country', 'field' => 'billing_country', 'operator' => 'in', 'value' => 'de, at' ) ) );
		$this->assertTrue( R::visible( $c, $this->ctx( array( 'billing_country' => 'DE' ) ) ) );
		$this->assertFalse( R::visible( $c, $this->ctx( array( 'billing_country' => 'FR' ) ) ) );
		$this->assertFalse( R::visible( $c, $this->ctx( array() ) ), 'empty country is not in list' );
		$c['rules'][0]['operator'] = 'not_in';
		$this->assertTrue( R::visible( $c, $this->ctx( array( 'billing_country' => 'FR' ) ) ) );
	}

	public function test_cart_rules() {
		$p = array( 'rules' => array( array( 'type' => 'cart_product', 'operator' => 'contains', 'value' => array( 11, 99 ) ) ) );
		$this->assertTrue( R::visible( $p, $this->ctx() ) );
		$p['rules'][0]['value'] = '98,99';
		$this->assertFalse( R::visible( $p, $this->ctx() ) );
		$p['rules'][0]['operator'] = 'not_contains';
		$this->assertTrue( R::visible( $p, $this->ctx() ) );

		$cat = array( 'rules' => array( array( 'type' => 'cart_category', 'operator' => 'contains', 'value' => array( 5 ) ) ) );
		$this->assertTrue( R::visible( $cat, $this->ctx() ) );
	}

	public function test_subtotal() {
		$c = array( 'rules' => array( array( 'type' => 'subtotal', 'operator' => 'gte', 'value' => 50 ) ) );
		$this->assertFalse( R::visible( $c, $this->ctx() ) );
		$this->assertTrue( R::visible( $c, $this->ctx( array(), array( 'subtotal' => 50.0 ) ) ) );
		$c['rules'][0]['operator'] = 'lt';
		$this->assertTrue( R::visible( $c, $this->ctx() ) );
	}

	public function test_match_all_vs_any() {
		$rules = array(
			array( 'type' => 'country', 'field' => 'billing_country', 'operator' => 'in', 'value' => array( 'DE' ) ),
			array( 'type' => 'subtotal', 'operator' => 'gte', 'value' => 100 ),
		);
		$ctx = $this->ctx( array( 'billing_country' => 'DE' ) );
		$this->assertFalse( R::visible( array( 'match' => 'all', 'rules' => $rules ), $ctx ) );
		$this->assertTrue( R::visible( array( 'match' => 'any', 'rules' => $rules ), $ctx ) );
	}

	public function test_unknown_rule_types_are_ignored() {
		$c = array( 'rules' => array( array( 'type' => 'moon_phase', 'operator' => 'full' ) ) );
		$this->assertTrue( R::visible( $c, $this->ctx() ) );
		$this->assertTrue( R::cart_only( array( 'rules' => array( array( 'type' => 'subtotal' ) ) ) ) );
		$this->assertFalse( R::cart_only( array( 'rules' => array( array( 'type' => 'field' ) ) ) ) );
	}
}
