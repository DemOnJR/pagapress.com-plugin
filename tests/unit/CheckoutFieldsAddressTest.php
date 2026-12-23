<?php
/**
 * Checkout design, fields and address: less to fill in for downloads, the missing house number, the settings screens.
 */

use PagaPress\Modules\Address\AddressFormatter;
use PagaPress\Modules\Fields\Digital;

class CheckoutFieldsAddressTest extends PagaPress_TestCase {

	public function test_downloads_ask_for_name_email_and_country_only(): void {
		$this->assertSame( array( 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'phone' ), Digital::strip( array(), array() ) );
	}

	public function test_what_tax_and_the_owner_need_stays(): void {
		$this->assertSame( array( 'company', 'address_1', 'address_2', 'city', 'phone' ), Digital::strip( array(), array( 'state', 'postcode' ) ) );
		$this->assertSame( array( 'address_1', 'address_2', 'city', 'state', 'postcode' ), Digital::strip( array( 'phone' ), array(), true ) );
	}

	public function test_only_a_change_the_owner_saved_counts_as_required_by_him(): void {
		$config = array(
			'billing'  => array(
				array( 'key' => 'billing_phone', 'required' => true ),
				array( 'key' => 'billing_address_1', 'label' => 'Street' ),
				array( 'key' => 'billing_city', 'required' => true, 'hidden' => true ),
				array( 'key' => 'billing_pagapress_vat', 'required' => true, 'custom' => true ),
				array( 'key' => 'billing_first_name', 'required' => true ),
			),
			'shipping' => array( array( 'key' => 'shipping_postcode', 'required' => true ) ),
		);
		$this->assertSame( array( 'phone', 'postcode' ), Digital::required_by_owner( $config ) );
		$this->assertSame( array(), Digital::required_by_owner( array() ) );
	}

	public function test_tax_needs_follow_the_rates_of_the_country(): void {
		$rates = array(
			array( 'country' => 'US', 'has_state' => 1, 'location' => null ),
			array( 'country' => 'GB', 'has_state' => 0, 'location' => 'postcode' ),
			array( 'country' => 'DE', 'has_state' => 0, 'location' => null ),
		);
		$this->assertSame( array( 'state' ), Digital::tax_needs( $rates, 'US' ) );
		$this->assertSame( array( 'postcode' ), Digital::tax_needs( $rates, 'GB' ) );
		$this->assertSame( array(), Digital::tax_needs( $rates, 'DE' ) );
		$this->assertSame( array( 'state', 'postcode' ), Digital::tax_needs( $rates, '' ) );
		// A rate for every country with a city applies to all of them.
		$this->assertSame( array( 'city' ), Digital::tax_needs( array( array( 'country' => '', 'has_state' => 0, 'location' => 'city' ) ), 'IT' ) );
		// Taxes on, no rates: a tax service needs the address.
		$this->assertSame( array( 'state', 'postcode' ), Digital::tax_needs( array(), 'US', true ) );
	}

	private function f(): AddressFormatter {
		return new AddressFormatter( array() );
	}

	public function test_asks_for_a_house_number_nobody_gave(): void {
		$street = array( 'name' => 'Hauptstraße', 'type' => 'street', 'country_code' => 'DE', 'osm_key' => 'highway' );
		$this->assertSame( 'after', $this->f()->missing_number( $street, 'haupts' ) );
		$this->assertSame( '', $this->f()->missing_number( $street, 'Hauptstraße 5' ), 'typed' );
		$this->assertSame( 'before', $this->f()->missing_number( array( 'street' => 'Downing Street', 'country_code' => 'GB' ), 'downing' ) );
		$this->assertSame( '', $this->f()->missing_number( array( 'street' => 'Downing Street', 'housenumber' => '10', 'country_code' => 'GB' ), 'downing' ) );
		$this->assertSame( 'before', $this->f()->missing_number( array( 'street' => '9th Avenue' ), '9th av', 'US' ), 'a digit in the street name is not a house number' );
	}

	public function test_named_houses_and_places_are_not_asked_for_a_number(): void {
		$this->assertSame( '', $this->f()->missing_number( array( 'name' => 'Rose Cottage', 'street' => 'High Street', 'osm_key' => 'building', 'country_code' => 'GB' ), 'rose' ) );
		$this->assertSame( '', $this->f()->missing_number( array( 'name' => 'City Hall', 'country_code' => 'DE' ), 'city hall' ) );
		$this->assertSame( '', $this->f()->missing_number( array() ) );
	}
}
