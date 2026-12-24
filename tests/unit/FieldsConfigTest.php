<?php

use PagaPress\Modules\Fields\FieldConfig as FC;

class FieldsConfigTest extends PagaPress_TestCase {

	private function billing(): array {
		return array(
			'billing_first_name' => array( 'label' => 'First name', 'required' => true, 'class' => array( 'form-row-first' ), 'priority' => 10 ),
			'billing_last_name'  => array( 'label' => 'Last name', 'required' => true, 'class' => array( 'form-row-last' ), 'priority' => 20 ),
			'billing_company'    => array( 'label' => 'Company', 'required' => false, 'class' => array( 'form-row-wide' ), 'priority' => 30 ),
			'billing_email'      => array( 'label' => 'Email', 'required' => true, 'class' => array( 'form-row-wide' ), 'priority' => 110 ),
			'billing_vat_other'  => array( 'label' => 'VAT (other plugin)', 'required' => false, 'class' => array( 'form-row-wide' ), 'priority' => 120 ),
		);
	}

	public function test_sanitize_rejects_garbage_and_prefixes_custom_keys() {
		$out = FC::sanitize(
			array(
				'billing' => array(
					array( 'key' => 'Billing_Company', 'label' => '<b>Firm</b>', 'required' => '1', 'width' => 'weird' ),
					array( 'key' => 'gift_note', 'custom' => true, 'type' => 'evil', 'label' => 'Gift' ),
					array( 'key' => '' ),
					'nope',
					array( 'key' => 'billing_email', 'hidden' => true ),
				),
				'evil'    => array( array( 'key' => 'x' ) ),
			)
		);
		$this->assertCount( 3, $out['billing'] );
		$this->assertSame( 'billing_company', $out['billing'][0]['key'] );
		$this->assertSame( 'Firm', $out['billing'][0]['label'] );
		$this->assertTrue( $out['billing'][0]['required'] );
		$this->assertFalse( isset( $out['billing'][0]['width'] ) );
		$this->assertSame( 'billing_pagapress_gift_note', $out['billing'][1]['key'] );
		$this->assertSame( 'text', $out['billing'][1]['type'] );
		$this->assertFalse( $out['billing'][2]['hidden'], 'billing_email is protected' );
		$this->assertFalse( isset( $out['evil'] ) );
		$this->assertSame( array(), $out['order'] );
	}

	public function test_sanitize_options_from_text_and_conditions() {
		$out = FC::sanitize(
			array(
				'order' => array(
					array(
						'key'        => 'pagapress_slot',
						'custom'     => true,
						'type'       => 'select',
						'options'    => "am|Morning\npm|Afternoon\npm|Dupe\n\n",
						'conditions' => array(
							'match' => 'any',
							'rules' => array(
								array( 'type' => 'country', 'operator' => 'in', 'value' => 'de, AT, xyz' ),
								array( 'type' => 'subtotal', 'operator' => 'bogus', 'value' => '25.5' ),
								array( 'type' => 'field', 'operator' => 'equals', 'field' => '', 'value' => 'x' ),
								array( 'type' => 'unknown' ),
							),
						),
					),
				),
			)
		);
		$e = $out['order'][0];
		$this->assertSame( array( array( 'value' => 'am', 'label' => 'Morning' ), array( 'value' => 'pm', 'label' => 'Afternoon' ) ), $e['options'] );
		$this->assertSame( 'any', $e['conditions']['match'] );
		$this->assertCount( 2, $e['conditions']['rules'] );
		$this->assertSame( array( 'DE', 'AT' ), $e['conditions']['rules'][0]['value'] );
		$this->assertSame( 'gte', $e['conditions']['rules'][1]['operator'] );
		$this->assertSame( 25.5, $e['conditions']['rules'][1]['value'] );
	}

	public function test_apply_never_drops_unknown_fields() {
		$fields = FC::apply( $this->billing(), array( array( 'key' => 'billing_company', 'label' => 'Firm', 'priority' => 5 ) ) );
		$this->assertTrue( isset( $fields['billing_vat_other'] ), 'other plugin field kept' );
		$this->assertCount( 5, $fields );
		$this->assertSame( 'Firm', $fields['billing_company']['label'] );
		$this->assertSame( 5, $fields['billing_company']['priority'] );
		$this->assertSame( 'Last name', $fields['billing_last_name']['label'] );
	}

	public function test_apply_hides_only_explicitly_and_adds_custom() {
		$entries = FC::sanitize(
			array(
				'billing' => array(
					array( 'key' => 'billing_vat_other', 'hidden' => true ),
					array( 'key' => 'billing_pagapress_po', 'custom' => true, 'type' => 'email', 'label' => 'PO email', 'required' => true ),
					array( 'key' => 'billing_ghost', 'label' => 'Removed plugin field' ),
				),
			)
		)['billing'];
		$fields = FC::apply( $this->billing(), $entries );
		$this->assertFalse( isset( $fields['billing_vat_other'] ) );
		$this->assertFalse( isset( $fields['billing_ghost'] ), 'never resurrect missing non-custom fields' );
		$this->assertTrue( isset( $fields['billing_pagapress_po'] ) );
		$this->assertSame( 'email', $fields['billing_pagapress_po']['type'] );
		$this->assertSame( array( 'email' ), $fields['billing_pagapress_po']['validate'] );
		$this->assertTrue( $fields['billing_pagapress_po']['required'] );
	}

	public function test_apply_is_idempotent() {
		$entries = FC::sanitize(
			array(
				'billing' => array(
					array( 'key' => 'billing_company', 'width' => 'half', 'priority' => 25 ),
					array( 'key' => 'billing_pagapress_ref', 'custom' => true, 'label' => 'Ref', 'width' => 'half', 'priority' => 26 ),
				),
			)
		)['billing'];
		$once  = FC::apply( $this->billing(), $entries );
		$twice = FC::apply( $once, $entries );
		$this->assertSame( $once, $twice );
	}

	public function test_widths_pair_up() {
		$entries = array(
			array( 'key' => 'billing_company', 'width' => 'half', 'priority' => 30 ),
			array( 'key' => 'billing_email', 'width' => 'half', 'priority' => 40 ),
			array( 'key' => 'billing_first_name', 'width' => 'full', 'priority' => 10 ),
		);
		$fields = FC::apply( $this->billing(), $entries );
		$this->assertContains( 'form-row-wide', $fields['billing_first_name']['class'] );
		// last_name keeps its half width but now starts a new pair after a full-width field.
		$this->assertContains( 'form-row-first', $fields['billing_last_name']['class'] );
		$this->assertContains( 'form-row-last', $fields['billing_company']['class'] );
		$this->assertContains( 'form-row-first', $fields['billing_email']['class'] );
		$this->assertNotContains( 'form-row-wide', $fields['billing_email']['class'] );
		$this->assertFalse( isset( $fields['billing_email']['pagapress_width'] ) );
	}

	public function test_custom_select_and_radio_options() {
		$f = FC::build_custom( array( 'type' => 'select', 'label' => 'Slot', 'placeholder' => 'Pick', 'options' => array( array( 'value' => 'am', 'label' => 'AM' ) ) ) );
		$this->assertSame( array( '' => 'Pick', 'am' => 'AM' ), $f['options'] );
		$r = FC::build_custom( array( 'type' => 'radio', 'options' => array( array( 'value' => 'a', 'label' => 'A' ) ) ) );
		$this->assertSame( array( 'a' => 'A' ), $r['options'] );
	}

	public function test_hidden_by_conditions_and_display_value() {
		$config = FC::sanitize(
			array(
				'billing' => array(
					array(
						'key'        => 'billing_pagapress_vat',
						'custom'     => true,
						'label'      => 'VAT',
						'required'   => true,
						'conditions' => array( 'rules' => array( array( 'type' => 'field', 'field' => 'billing_company', 'operator' => 'not_empty' ) ) ),
					),
				),
			)
		);
		$this->assertSame( array( 'billing_pagapress_vat' ), FC::hidden_by_conditions( $config, array( 'values' => array( 'billing_company' => '' ) ) ) );
		$this->assertSame( array(), FC::hidden_by_conditions( $config, array( 'values' => array( 'billing_company' => 'ACME' ) ) ) );

		$entry = array( 'type' => 'radio', 'options' => array( array( 'value' => 'a', 'label' => 'Alpha' ) ) );
		$this->assertSame( 'Alpha', FC::display_value( $entry, 'a' ) );
		$this->assertSame( 'Yes', FC::display_value( array( 'type' => 'checkbox' ), '1' ) );
		$this->assertSame( 'No', FC::display_value( array( 'type' => 'checkbox' ), '' ) );
	}

	public function test_protected_fields_take_no_display_rules() {
		$rules = array( 'rules' => array( array( 'type' => 'cart_product', 'operator' => 'contains', 'value' => array( 1 ) ) ) );
		$out   = FC::sanitize(
			array(
				'billing'  => array(
					array( 'key' => 'billing_email', 'conditions' => $rules ),
					array( 'key' => 'billing_country', 'conditions' => $rules ),
					array( 'key' => 'billing_company', 'conditions' => $rules ),
				),
				'shipping' => array( array( 'key' => 'shipping_country', 'conditions' => $rules ) ),
			)
		);
		$this->assertFalse( isset( $out['billing'][0]['conditions'] ) );
		$this->assertFalse( isset( $out['billing'][1]['conditions'] ) );
		$this->assertTrue( isset( $out['billing'][2]['conditions'] ) );
		$this->assertFalse( isset( $out['shipping'][0]['conditions'] ) );
	}

	public function test_old_saved_rules_on_protected_fields_are_ignored() {
		$rules = array( 'rules' => array( array( 'type' => 'cart_product', 'operator' => 'contains', 'value' => array( 1 ) ) ) );
		update_option( 'pagapress_fields_config', json_encode( array( 'billing' => array( array( 'key' => 'billing_email', 'conditions' => $rules ) ) ) ) );
		$config = ( new \PagaPress\Modules\Fields\Module() )->config();
		$this->assertSame( array(), FC::hidden_by_conditions( $config, array( 'values' => array(), 'products' => array() ) ) );
		$this->assertFalse( isset( $config['billing'][0]['conditions'] ) );
	}

	public function test_required_is_not_forced_where_the_country_hides_the_field() {
		$fields  = array(
			'billing_postcode' => array( 'required' => false ),
			'billing_state'    => array( 'required' => false, 'hidden' => true ),
			'billing_city'     => array( 'required' => false ),
		);
		$fields  = FC::mark_country_hidden( $fields, array( 'postcode' => array( 'hidden' => true ), 'city' => array( 'hidden' => false ) ), 'billing_' );
		$entries = array(
			array( 'key' => 'billing_postcode', 'required' => true ),
			array( 'key' => 'billing_state', 'required' => true ),
			array( 'key' => 'billing_city', 'required' => true ),
		);
		// Twice, as on the checkout: the address filter first, then the checkout fields filter.
		$out = FC::apply( FC::apply( $fields, $entries ), $entries );
		$this->assertFalse( $out['billing_postcode']['required'] );
		$this->assertFalse( $out['billing_state']['required'] );
		$this->assertTrue( $out['billing_city']['required'] );
	}

	public function test_country_locale_never_requires_a_hidden_field() {
		update_option( 'pagapress_fields_config', json_encode( array( 'billing' => array( array( 'key' => 'billing_postcode', 'required' => true ) ), 'shipping' => array( array( 'key' => 'shipping_postcode', 'required' => true ), array( 'key' => 'shipping_city', 'label' => 'Town' ) ) ) ) );
		$locale = ( new \PagaPress\Modules\Fields\Module() )->filter_locale(
			array(
				'AE' => array( 'postcode' => array( 'required' => false, 'hidden' => true ) ),
				'IT' => array(),
			)
		);
		$this->assertFalse( $locale['AE']['postcode']['required'] );
		$this->assertTrue( $locale['IT']['postcode']['required'] );
		$this->assertFalse( isset( $locale['IT']['city'] ), 'set for one address only: fields.js does it, or the other address would get it too' );
	}

	public function test_the_answer_of_a_hidden_field_counts_as_empty() {
		$rule   = static function ( $field, $value ) {
			return array( 'rules' => array( array( 'type' => 'field', 'operator' => 'equals', 'field' => $field, 'value' => $value ) ) );
		};
		$config = FC::sanitize( array( 'billing' => array( array( 'key' => 'billing_pagapress_c', 'custom' => true, 'conditions' => $rule( 'billing_pagapress_b', 'yes' ) ), array( 'key' => 'billing_pagapress_b', 'custom' => true, 'conditions' => $rule( 'billing_pagapress_a', 'yes' ) ), array( 'key' => 'billing_pagapress_a', 'custom' => true ) ) ) );
		$this->assertSame( array(), FC::hidden_by_conditions( $config, array( 'values' => array( 'billing_pagapress_a' => 'yes', 'billing_pagapress_b' => 'yes' ) ) ) );
		$hidden = FC::hidden_by_conditions( $config, array( 'values' => array( 'billing_pagapress_a' => 'no', 'billing_pagapress_b' => 'yes' ) ) );
		sort( $hidden );
		$this->assertSame( array( 'billing_pagapress_b', 'billing_pagapress_c' ), $hidden );
	}

	public function test_fields_with_rules_become_optional_where_rules_do_not_run() {
		$fields  = array(
			'billing_company' => array( 'required' => true ),
			'billing_city'    => array( 'required' => true ),
		);
		$entries = array(
			array( 'key' => 'billing_company', 'required' => true, 'conditions' => array( 'rules' => array( array( 'type' => 'subtotal' ) ) ) ),
			array( 'key' => 'billing_city', 'required' => true ),
			array( 'key' => 'billing_gone', 'conditions' => array( 'rules' => array( array( 'type' => 'subtotal' ) ) ) ),
		);
		$out = FC::relax_conditional( $fields, $entries );
		$this->assertFalse( $out['billing_company']['required'] );
		$this->assertTrue( $out['billing_city']['required'] );
		$this->assertFalse( isset( $out['billing_gone'] ) );
	}

	public function test_every_type_has_a_name() {
		foreach ( array( false, true ) as $block ) {
			$names = \PagaPress\Modules\Fields\FieldConfig::type_labels( $block );
			$this->assertSame( \PagaPress\Modules\Fields\FieldConfig::TYPES, array_keys( $names ) );
			$this->assertNotContains( '', array_values( $names ) );
		}
	}
}
