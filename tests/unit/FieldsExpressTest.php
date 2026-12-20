<?php
/**
 * Express pay and required custom checkout fields.
 */

use PagaPress\Modules\Fields\Express;

class FieldsExpressTest extends PagaPress_TestCase {

	public function test_wallet_requests_are_recognised(): void {
		$this->assertSame( 'apple_pay', Express::detect( array( 'express_payment_type' => 'apple_pay' ) ) );
		$this->assertSame( 'google_pay', Express::detect( array( 'payment_request_type' => 'Google_Pay' ) ) );
		$this->assertSame( 'payment_request', Express::detect( array( 'wc-ajax' => 'wc_stripe_create_order' ) ) );
		$this->assertSame( 'apple_pay', Express::detect( array( 'payment_data' => array( array( 'key' => 'payment_method', 'value' => 'stripe' ), array( 'key' => 'express_payment_type', 'value' => 'apple_pay' ) ) ) ), 'Store API list form' );
		$this->assertSame( 'link', Express::detect( array( 'payment_data' => array( 'express_payment_type' => 'link' ) ) ), 'Store API map form' );
		$this->assertSame( 'express', Express::detect( array( 'express_payment_type' => '<>' ) ), 'a junk value still means express' );
	}

	public function test_a_normal_checkout_is_not_express(): void {
		$this->assertSame( '', Express::detect( array() ) );
		$this->assertSame( '', Express::detect( array( 'wc-ajax' => 'checkout', 'payment_method' => 'stripe', 'express_payment_type' => '' ) ) );
		$this->assertSame( '', Express::detect( array( 'payment_data' => array( array( 'key' => 'wc-stripe-new-payment-method', 'value' => true ) ) ) ) );
		$this->assertSame( '', Express::detect( array( 'express_payment_type' => array( 'x' ) ) ) );
	}

	public function test_relax_only_touches_the_named_fields(): void {
		$fields = array(
			'billing_email' => array( 'required' => true ),
			'billing_vat'   => array( 'required' => true, 'label' => 'VAT' ),
		);
		$out = Express::relax( $fields, array( 'billing_vat', 'not_there' ) );
		$this->assertTrue( $out['billing_email']['required'], 'core fields stay required' );
		$this->assertFalse( $out['billing_vat']['required'] );
		$this->assertSame( 'VAT', $out['billing_vat']['label'] );
		$this->assertFalse( isset( $out['not_there'] ) );
	}

	public function test_missing_lists_required_answers_only(): void {
		$entries = array(
			'billing_vat'    => array( 'required' => true, 'section' => 'billing', 'type' => 'text', 'label' => 'VAT number' ),
			'billing_note'   => array( 'required' => false, 'section' => 'billing', 'type' => 'text' ),
			'shipping_floor' => array( 'required' => true, 'section' => 'shipping', 'type' => 'text' ),
			'order_gift'     => array( 'required' => true, 'section' => 'order', 'type' => 'select', 'label' => '' ),
			'order_terms'    => array( 'required' => true, 'section' => 'order', 'type' => 'checkbox' ),
			'order_hidden'   => array( 'required' => true, 'section' => 'order', 'type' => 'text' ),
		);
		$values  = array( 'billing_vat' => '  ', 'order_gift' => 'yes', 'order_terms' => '0' );
		$this->assertSame( array( 'billing_vat', 'order_terms' ), Express::missing( $entries, $values, array( 'order_hidden' ), false ) );
		$this->assertSame( array( 'billing_vat', 'shipping_floor', 'order_terms' ), Express::missing( $entries, $values, array( 'order_hidden' ), true ), 'shipping fields count only with a separate shipping address' );
		$this->assertSame( array(), Express::missing( $entries, array( 'billing_vat' => 'IT123', 'order_gift' => 'no', 'order_terms' => '1', 'order_hidden' => 'x' ), array(), false ) );
		$this->assertSame( array( 'VAT number', 'shipping_floor', 'order_gift', 'order_terms', 'order_hidden' ), Express::required_labels( $entries ), 'label, or the key when there is none' );
	}
}
