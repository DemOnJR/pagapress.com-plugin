<?php

use PagaPress\Modules\Address\AddressFormatter as F;

class AddressFormatterTest extends PagaPress_TestCase {

	private function f(): F {
		return new F(
			array(
				'US' => array( 'CA' => 'California', 'NY' => 'New York', 'DC' => 'District of Columbia' ),
				'CA' => array( 'ON' => 'Ontario', 'QC' => 'Quebec' ),
				'AU' => array( 'NSW' => 'New South Wales', 'VIC' => 'Victoria' ),
				'IT' => array( 'RM' => 'Roma', 'MI' => 'Milano' ),
				'DE' => array(),
			)
		);
	}

	public function test_photon_german_street_first() {
		$place = F::from_photon( array( 'properties' => array( 'type' => 'house', 'housenumber' => '5', 'street' => 'Hauptstraße', 'district' => 'Wilhelmsruh', 'city' => 'Berlin', 'postcode' => '13158', 'countrycode' => 'DE', 'state' => 'Berlin' ) ) );
		$out   = $this->f()->format( $place, 'Hauptstraße 5' );
		$this->assertSame( 'Hauptstraße 5', $out['address_1'] );
		$this->assertSame( 'Berlin', $out['city'] );
		$this->assertSame( '13158', $out['postcode'] );
		$this->assertSame( 'DE', $out['country'] );
		$this->assertSame( 'Berlin', $out['state'], 'no Woo states list → keep name' );
	}

	public function test_us_housenumber_first_and_state_code() {
		$place = F::from_photon( array( 'housenumber' => '1600', 'street' => 'Pennsylvania Avenue Northwest', 'city' => 'Washington', 'state' => 'District of Columbia', 'postcode' => '20500', 'countrycode' => 'US', 'type' => 'house' ) );
		$out   = $this->f()->format( $place );
		$this->assertSame( '1600 Pennsylvania Avenue Northwest', $out['address_1'] );
		$this->assertSame( 'DC', $out['state'] );
	}

	public function test_uk_keeps_typed_house_and_flat_number_when_provider_drops_it() {
		// Provider matched only the street.
		$place = F::from_photon( array( 'type' => 'street', 'name' => 'Baker Street', 'city' => 'London', 'postcode' => 'nw1 6xe', 'countrycode' => 'GB' ) );
		$out   = $this->f()->format( $place, 'Flat 3, 221B Baker Street' );
		$this->assertSame( '221B Baker Street', $out['address_1'] );
		$this->assertSame( 'Flat 3', $out['address_2'] );
		$this->assertSame( 'NW1 6XE', $out['postcode'] );
		$this->assertSame( 'GB', $out['country'] );
	}

	public function test_provider_housenumber_wins_over_typed() {
		$place = F::from_photon( array( 'type' => 'house', 'housenumber' => '221B', 'street' => 'Baker Street', 'name' => 'Sherlock Holmes Museum', 'osm_key' => 'tourism', 'city' => 'London', 'postcode' => 'NW1 6XE', 'countrycode' => 'GB' ) );
		$out   = $this->f()->format( $place, '221 baker' );
		$this->assertSame( '221B Baker Street', $out['address_1'], 'POI name is not put into the address' );
		$this->assertSame( '', $out['address_2'] );
	}

	public function test_uk_house_name() {
		$place = F::from_photon( array( 'type' => 'house', 'name' => 'Rose Cottage', 'osm_key' => 'building', 'street' => 'High Street', 'city' => 'Bibury', 'countrycode' => 'GB' ) );
		$this->assertSame( 'Rose Cottage, High Street', $this->f()->format( $place, 'rose cottage' )['address_1'] );
	}

	public function test_street_first_countries_and_comma_style() {
		$f = $this->f();
		$this->assertSame( 'Kerkstraat 12-3', $f->street_line( 'NL', 'Kerkstraat', '12-3' ) );
		$this->assertSame( 'Calle Mayor, 5', $f->street_line( 'ES', 'Calle Mayor', '5' ) );
		$this->assertSame( 'Via Roma, 10', $f->street_line( 'IT', 'Via Roma', '10' ) );
		$this->assertSame( '12 Rue de la Paix', $f->street_line( 'FR', 'Rue de la Paix', '12' ) );
		$this->assertSame( '10 Downing Street', $f->street_line( 'GB', 'Downing Street', '10' ) );
		foreach ( array( 'DE', 'NL', 'AT', 'CH', 'PL', 'IT', 'ES', 'BE', 'SE', 'NO', 'DK', 'FI' ) as $cc ) {
			$this->assertFalse( $f->housenumber_first( $cc ), $cc );
		}
		foreach ( array( 'US', 'GB', 'AU', 'CA', 'FR' ) as $cc ) {
			$this->assertTrue( $f->housenumber_first( $cc ), $cc );
		}
	}

	public function test_parse_query() {
		$this->assertSame( array( 'housenumber' => '5a', 'unit' => '' ), F::parse_query( 'Hauptstraße 5a, 10115 Berlin', false ) );
		$this->assertSame( array( 'housenumber' => '12-3', 'unit' => '' ), F::parse_query( 'Kerkstraat 12-3', false ) );
		$this->assertSame( array( 'housenumber' => '5', 'unit' => '' ), F::parse_query( 'Calle Mayor, 5', false ) );
		$this->assertSame( '', F::parse_query( 'Via Roma, 00184 Roma', false )['housenumber'], 'postcode is not a house number' );
		$this->assertSame( array( 'housenumber' => '123', 'unit' => 'Apt 4B' ), F::parse_query( '123 Main St Apt 4B', true ) );
		$this->assertSame( array( 'housenumber' => '10', 'unit' => 'Flat 2' ), F::parse_query( 'Flat 2, 10 Downing St', true ) );
		$this->assertSame( '', F::parse_query( 'Downing Street', true )['housenumber'] );
	}

	public function test_street_first_typed_number_recovered() {
		$place = F::from_photon( array( 'type' => 'street', 'name' => 'Kerkstraat', 'city' => 'Amsterdam', 'postcode' => '1017 gb', 'countrycode' => 'NL' ) );
		$out   = $this->f()->format( $place, 'Kerkstraat 12-3' );
		$this->assertSame( 'Kerkstraat 12-3', $out['address_1'] );
		$this->assertSame( '1017 GB', $out['postcode'] );
	}

	public function test_google_components_canada_and_australia() {
		$ca = F::from_google(
			array(
				array( 'longText' => '24', 'shortText' => '24', 'types' => array( 'street_number' ) ),
				array( 'longText' => 'Sussex Drive', 'shortText' => 'Sussex Dr', 'types' => array( 'route' ) ),
				array( 'longText' => '5', 'shortText' => '5', 'types' => array( 'subpremise' ) ),
				array( 'longText' => 'Ottawa', 'shortText' => 'Ottawa', 'types' => array( 'locality', 'political' ) ),
				array( 'longText' => 'Ontario', 'shortText' => 'ON', 'types' => array( 'administrative_area_level_1', 'political' ) ),
				array( 'longText' => 'Canada', 'shortText' => 'CA', 'types' => array( 'country', 'political' ) ),
				array( 'longText' => 'k1m 1m4', 'shortText' => 'K1M 1M4', 'types' => array( 'postal_code' ) ),
			)
		);
		$out = $this->f()->format( $ca );
		$this->assertSame( '24 Sussex Drive', $out['address_1'] );
		$this->assertSame( '#5', $out['address_2'] );
		$this->assertSame( 'ON', $out['state'] );
		$this->assertSame( 'K1M 1M4', $out['postcode'] );
		$this->assertSame( 'CA', $out['country'] );

		$au  = F::from_google(
			array(
				array( 'long_name' => '1', 'short_name' => '1', 'types' => array( 'street_number' ) ),
				array( 'long_name' => 'Macquarie Street', 'short_name' => 'Macquarie St', 'types' => array( 'route' ) ),
				array( 'long_name' => 'Sydney', 'short_name' => 'Sydney', 'types' => array( 'locality' ) ),
				array( 'long_name' => 'New South Wales', 'short_name' => 'NSW', 'types' => array( 'administrative_area_level_1' ) ),
				array( 'long_name' => 'Australia', 'short_name' => 'AU', 'types' => array( 'country' ) ),
				array( 'long_name' => '2000', 'short_name' => '2000', 'types' => array( 'postal_code' ) ),
			)
		);
		$out = $this->f()->format( $au );
		$this->assertSame( '1 Macquarie Street', $out['address_1'] );
		$this->assertSame( 'NSW', $out['state'] );
		$this->assertSame( 'Sydney', $out['city'] );
	}

	public function test_google_uk_postal_town_fallback() {
		$gb  = F::from_google(
			array(
				array( 'longText' => '10', 'types' => array( 'street_number' ) ),
				array( 'longText' => 'Downing Street', 'types' => array( 'route' ) ),
				array( 'longText' => 'London', 'types' => array( 'postal_town' ) ),
				array( 'longText' => 'GB', 'shortText' => 'GB', 'types' => array( 'country' ) ),
			)
		);
		$out = $this->f()->format( $gb );
		$this->assertSame( 'London', $out['city'] );
		$this->assertSame( '10 Downing Street', $out['address_1'] );
	}

	public function test_state_mapping_by_name_accents_and_county() {
		$f = $this->f();
		$this->assertSame( 'QC', $f->state_code( 'CA', 'Québec' ) );
		$this->assertSame( 'VIC', $f->state_code( 'AU', 'victoria' ) );
		$this->assertSame( 'CA', $f->state_code( 'US', 'California', 'US-CA' ) );
		$this->assertSame( 'RM', $f->state_code( 'IT', 'Lazio', '', 'Roma Capitale' ) );
		$this->assertSame( '', $f->state_code( 'US', 'Atlantis' ) );
		$this->assertSame( 'Bayern', $f->state_code( 'DE', 'Bayern' ) );
		$this->assertSame( 'Greater London', $f->state_code( 'GB', 'England', '', 'Greater London' ) );
	}

	public function test_missing_keys_do_not_warn() {
		$out = $this->f()->format( array( 'street' => 'Main St' ), '', 'US' );
		$this->assertSame( 'Main St', $out['address_1'] );
		$this->assertSame( 'US', $out['country'] );
	}
}
