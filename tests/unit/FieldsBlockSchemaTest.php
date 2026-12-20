<?php
/**
 * Display rules translated for the Checkout block.
 */

use PagaPress\Modules\Fields\BlockSchema;

class FieldsBlockSchemaTest extends PagaPress_TestCase {

	private function ctx(): array {
		return BlockSchema::context(
			array(
				'pagapress_gift'        => array( 'section' => 'order', 'type' => 'checkbox' ),
				'billing_pagapress_vat' => array( 'section' => 'billing', 'type' => 'text' ),
				'shipping_pagapress_fl' => array( 'section' => 'shipping', 'type' => 'text' ),
			),
			2,
			'pagapress'
		);
	}

	/** A tiny evaluator for the schema subset BlockSchema emits, so the tests check behaviour, not shape. */
	private function matches( array $schema, $data ): bool {
		foreach ( $schema as $word => $arg ) {
			switch ( $word ) {
				case 'type':
					if ( 'object' === $arg && ! is_array( $data ) ) {
						return false;
					}
					if ( 'array' === $arg && ! is_array( $data ) ) {
						return false;
					}
					break;
				case 'not':
					if ( $this->matches( $arg, $data ) ) {
						return false;
					}
					break;
				case 'allOf':
					foreach ( $arg as $sub ) {
						if ( ! $this->matches( $sub, $data ) ) {
							return false;
						}
					}
					break;
				case 'anyOf':
					$hit = false;
					foreach ( $arg as $sub ) {
						$hit = $hit || $this->matches( $sub, $data );
					}
					if ( ! $hit ) {
						return false;
					}
					break;
				case 'required':
					foreach ( $arg as $key ) {
						if ( ! is_array( $data ) || ! array_key_exists( $key, $data ) ) {
							return false;
						}
					}
					break;
				case 'properties':
					foreach ( $arg as $key => $sub ) {
						if ( is_array( $data ) && array_key_exists( $key, $data ) && ! $this->matches( $sub, $data[ $key ] ) ) {
							return false;
						}
					}
					break;
				case 'enum':
					if ( ! in_array( $data, $arg, true ) ) {
						return false;
					}
					break;
				case 'contains':
					$hit = false;
					foreach ( (array) $data as $item ) {
						$hit = $hit || $this->matches( $arg, $item );
					}
					if ( ! $hit ) {
						return false;
					}
					break;
				case 'minimum':
					if ( $data < $arg ) {
						return false;
					}
					break;
				case 'exclusiveMaximum':
					if ( $data >= $arg ) {
						return false;
					}
					break;
			}
		}
		return true;
	}

	private function doc( array $over = array() ): array {
		return array_replace_recursive(
			array(
				'cart'     => array( 'items' => array( 12, 12, 30 ), 'totals' => array( 'total_price' => 4990 ) ),
				'checkout' => array( 'payment_method' => 'cod', 'customer_note' => '', 'additional_fields' => array() ),
				'customer' => array(
					'billing_address'   => array( 'country' => 'IT', 'company' => '' ),
					'shipping_address'  => array( 'country' => 'DE' ),
					'additional_fields' => array(),
				),
			),
			$over
		);
	}

	private function rules( array $rules, string $match = 'all' ): array {
		return array( 'match' => $match, 'rules' => $rules );
	}

	public function test_country_rules_follow_billing_or_shipping(): void {
		$in = BlockSchema::visible( $this->rules( array( array( 'type' => 'country', 'field' => 'billing_country', 'operator' => 'in', 'value' => array( 'it', 'FR' ) ) ) ), $this->ctx() );
		$this->assertTrue( $this->matches( $in, $this->doc() ) );
		$this->assertFalse( $this->matches( $in, $this->doc( array( 'customer' => array( 'billing_address' => array( 'country' => 'DE' ) ) ) ) ) );
		$out = BlockSchema::visible( $this->rules( array( array( 'type' => 'country', 'field' => 'shipping_country', 'operator' => 'not_in', 'value' => array( 'DE' ) ) ) ), $this->ctx() );
		$this->assertFalse( $this->matches( $out, $this->doc() ), 'shipping to DE: hidden' );
		$this->assertTrue( $this->matches( $out, $this->doc( array( 'customer' => array( 'shipping_address' => array( 'country' => 'AT' ) ) ) ) ) );
		$none = BlockSchema::visible( $this->rules( array( array( 'type' => 'country', 'operator' => 'in', 'value' => array() ) ) ), $this->ctx() );
		$this->assertFalse( $this->matches( $none, $this->doc() ), 'an empty list never matches, as on classic' );
	}

	public function test_cart_and_total_rules(): void {
		$has = BlockSchema::visible( $this->rules( array( array( 'type' => 'cart_product', 'operator' => 'contains', 'value' => array( 30, 99 ) ) ) ), $this->ctx() );
		$this->assertTrue( $this->matches( $has, $this->doc() ) );
		$without       = $this->doc();
		$without['cart']['items'] = array( 12, 12 );
		$this->assertFalse( $this->matches( $has, $without ) );
		$not = BlockSchema::visible( $this->rules( array( array( 'type' => 'cart_product', 'operator' => 'not_contains', 'value' => '30' ) ) ), $this->ctx() );
		$this->assertFalse( $this->matches( $not, $this->doc() ) );
		$gte = BlockSchema::visible( $this->rules( array( array( 'type' => 'subtotal', 'operator' => 'gte', 'value' => 49.9 ) ) ), $this->ctx() );
		$this->assertTrue( $this->matches( $gte, $this->doc() ), '49.90 in cents is 4990' );
		$this->assertFalse( $this->matches( $gte, $this->doc( array( 'cart' => array( 'totals' => array( 'total_price' => 4989 ) ) ) ) ) );
		$lt = BlockSchema::visible( $this->rules( array( array( 'type' => 'subtotal', 'operator' => 'lt', 'value' => 49.9 ) ) ), $this->ctx() );
		$this->assertFalse( $this->matches( $lt, $this->doc() ) );
		$yen = BlockSchema::rule( array( 'type' => 'subtotal', 'operator' => 'gte', 'value' => 5000 ), array( 'decimals' => 0 ) );
		$this->assertSame( 5000, $yen['properties']['cart']['properties']['totals']['properties']['total_price']['minimum'], 'no decimals, no multiplying' );
	}

	public function test_field_rules_find_the_value_in_the_document(): void {
		$ctx = $this->ctx();
		$this->assertSame( array( 'checkout', 'additional_fields', 'pagapress/pagapress_gift' ), BlockSchema::field_path( 'pagapress_gift', $ctx ) );
		$this->assertSame( array( 'customer', 'additional_fields', 'pagapress/billing_pagapress_vat' ), BlockSchema::field_path( 'billing_pagapress_vat', $ctx ) );
		$this->assertSame( array( 'customer', 'shipping_address', 'pagapress/shipping_pagapress_fl' ), BlockSchema::field_path( 'shipping_pagapress_fl', $ctx ) );
		$this->assertSame( array( 'customer', 'billing_address', 'company' ), BlockSchema::field_path( 'billing_company', $ctx ) );
		$this->assertSame( array( 'checkout', 'payment_method' ), BlockSchema::field_path( 'payment_method', $ctx ) );
		$this->assertTrue( null === BlockSchema::field_path( 'some_plugin_field', $ctx ) );

		$gift = BlockSchema::visible( $this->rules( array( array( 'type' => 'field', 'field' => 'pagapress_gift', 'operator' => 'equals', 'value' => '1' ) ) ), $ctx );
		$this->assertFalse( $this->matches( $gift, $this->doc() ), 'not ticked yet: the value is not there' );
		$this->assertTrue( $this->matches( $gift, $this->doc( array( 'checkout' => array( 'additional_fields' => array( 'pagapress/pagapress_gift' => true ) ) ) ) ) );
		$this->assertTrue( $this->matches( $gift, $this->doc( array( 'checkout' => array( 'additional_fields' => array( 'pagapress/pagapress_gift' => '1' ) ) ) ) ) );

		$company = BlockSchema::visible( $this->rules( array( array( 'type' => 'field', 'field' => 'billing_company', 'operator' => 'not_empty' ) ) ), $ctx );
		$this->assertFalse( $this->matches( $company, $this->doc() ) );
		$this->assertTrue( $this->matches( $company, $this->doc( array( 'customer' => array( 'billing_address' => array( 'company' => 'ACME' ) ) ) ) ) );

		$pay = BlockSchema::visible( $this->rules( array( array( 'type' => 'field', 'field' => 'payment_method', 'operator' => 'not_equals', 'value' => 'COD' ) ) ), $ctx );
		$this->assertFalse( $this->matches( $pay, $this->doc() ), 'case differences still match, as on classic' );
		$this->assertTrue( $this->matches( $pay, $this->doc( array( 'checkout' => array( 'payment_method' => 'stripe' ) ) ) ) );
	}

	public function test_all_and_any_and_unsupported_rules(): void {
		$ctx = $this->ctx();
		$it  = array( 'type' => 'country', 'field' => 'billing_country', 'operator' => 'in', 'value' => array( 'IT' ) );
		$big = array( 'type' => 'subtotal', 'operator' => 'gte', 'value' => 100 );
		$this->assertFalse( $this->matches( BlockSchema::visible( $this->rules( array( $it, $big ), 'all' ), $ctx ), $this->doc() ) );
		$this->assertTrue( $this->matches( BlockSchema::visible( $this->rules( array( $it, $big ), 'any' ), $ctx ), $this->doc() ) );
		$cat = array( 'type' => 'cart_category', 'operator' => 'contains', 'value' => array( 5 ) );
		$this->assertTrue( null === BlockSchema::visible( $this->rules( array( $it, $cat ) ), $ctx ), 'one rule that cannot run makes the whole set unsupported' );
		$this->assertTrue( null === BlockSchema::visible( $this->rules( array( array( 'type' => 'field', 'field' => 'other_plugin', 'operator' => 'equals', 'value' => 'x' ) ) ), $ctx ) );
		$this->assertTrue( null === BlockSchema::visible( array(), $ctx ), 'no rules: nothing to translate' );
		$this->assertTrue( null === BlockSchema::options( $this->rules( array( $cat ) ), true, $ctx ) );
		$labels = BlockSchema::unsupported(
			array(
				'a' => array( 'label' => 'VAT', 'conditions' => $this->rules( array( $it ) ) ),
				'b' => array( 'label' => 'Roast notes', 'conditions' => $this->rules( array( $cat ) ) ),
				'c' => array( 'label' => 'Plain' ),
			),
			$ctx
		);
		$this->assertSame( array( 'Roast notes' ), $labels );
	}

	public function test_hidden_is_the_opposite_of_visible_and_required_only_while_shown(): void {
		$ctx  = $this->ctx();
		$cond = $this->rules( array( array( 'type' => 'country', 'field' => 'billing_country', 'operator' => 'in', 'value' => array( 'IT' ) ) ) );
		$opts = BlockSchema::options( $cond, true, $ctx );
		$de   = $this->doc( array( 'customer' => array( 'billing_address' => array( 'country' => 'DE' ) ) ) );
		$this->assertFalse( $this->matches( $opts['hidden'], $this->doc() ), 'Italy: shown' );
		$this->assertTrue( $this->matches( $opts['required'], $this->doc() ), 'Italy: required' );
		$this->assertTrue( $this->matches( $opts['hidden'], $de ), 'Germany: hidden' );
		$this->assertFalse( $this->matches( $opts['required'], $de ), 'Germany: not required' );
		$this->assertSame( 'object', $opts['hidden']['type'] );
		$this->assertSame( 'object', $opts['required']['type'] );
		$this->assertFalse( BlockSchema::options( $cond, false, $ctx )['required'], 'an optional field stays optional' );
		$json = json_encode( $opts );
		$this->assertTrue( is_string( $json ) && false === strpos( $json, '"enum":[]' ), 'never an empty enum' );
	}
}
