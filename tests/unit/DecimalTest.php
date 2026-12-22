<?php
/**
 * Amounts and percentages typed with a comma or a point.
 */

use PagaPress\Decimal;
use PagaPress\Settings;

class DecimalTest extends PagaPress_TestCase {

	/** What is typed; the number in a shop with a decimal comma; in one with a decimal point. */
	const TYPED = array(
		array( '2,5', 2.5, 2.5 ),
		array( '2.5', 2.5, 2.5 ),
		array( '1.234,50', 1234.5, 1234.5 ),
		array( '1,234.50', 1234.5, 1234.5 ),
		array( '1.234', 1234.0, 1.234 ),
		array( '1,234', 1.234, 1234.0 ),
		array( '0,125', 0.125, 0.125 ),
		array( '0.125', 0.125, 0.125 ),
		array( '1.234.567', 1234567.0, 1234567.0 ),
		array( '12,34,567', 1234567.0, 1234567.0 ),
		array( "1\u{202F}234,5", 1234.5, 1234.5 ),
		array( "1'000", 1000.0, 1000.0 ),
		array( ' 10 % ', 10.0, 10.0 ),
		array( '-12,50', -12.5, -12.5 ),
		array( "\u{2212}5", -5.0, -5.0 ),
		array( '-.5', -0.5, -0.5 ),
		array( '12.', 12.0, 12.0 ),
		array( '0', 0.0, 0.0 ),
		array( '', null, null ),
		array( ' ', null, null ),
		array( '-', null, null ),
		array( ',', null, null ),
		array( '%', null, null ),
		array( 'abc', null, null ),
		array( '12a', null, null ),
		array( '1e5', null, null ),
		array( '1.2.3', null, null ),
		array( '1,2.3,4', null, null ),
		array( '1.23,4,5', null, null ),
	);

	public function test_what_is_typed_is_read_in_every_shop(): void {
		foreach ( self::TYPED as $row ) {
			$this->assertSame( $row[1], Decimal::parse( $row[0], ',' ), 'decimal comma: "' . $row[0] . '"' );
			$this->assertSame( $row[2], Decimal::parse( $row[0], '.' ), 'decimal point: "' . $row[0] . '"' );
		}
		$this->assertSame( 3.0, Decimal::parse( 3 ) );
		$this->assertSame( 12.125, Decimal::parse( 12.125, ',' ), 'a number stays as it is' );
		$this->assertSame( null, Decimal::parse( array( '1' ) ) );
		$this->assertSame( null, Decimal::parse( null ) );
	}

	public function test_a_box_shows_the_sign_of_the_shop_and_reads_it_back(): void {
		foreach ( array( ',', '.' ) as $sign ) {
			update_option( 'woocommerce_price_decimal_sep', $sign );
			foreach ( array( 2.5, 0.125, 1250, -3.75, 1234.567 ) as $number ) {
				$this->assertSame( (float) $number, Decimal::parse( Decimal::show( $number ) ) );
			}
			$this->assertContains( 'value="2' . $sign . '5"', Decimal::box( 'a', 'b', 2.5 ) );
		}
		$this->assertSame( '', Decimal::show( null ) );
		$this->assertSame( '', Decimal::show( '' ) );
		$this->assertContains( ' required />', Decimal::box( 'a', 'b', '', 'required' ) );
		$this->assertContains( 'inputmode="decimal"', Decimal::box( 'a', 'b', '' ) );
		$this->assertContains( 'inputmode="text"', Decimal::box( 'a', 'b', '', '', true ), 'the number keys of a phone have no minus' );
	}

	public function test_settings_read_both_signs_and_may_stay_empty(): void {
		$rate = array( 'key' => 'rate', 'type' => 'number', 'min' => 0, 'step' => '0.01', 'default' => 10 );
		update_option( 'woocommerce_price_decimal_sep', ',' );
		$this->assertSame( 2.5, Settings::sanitize_field( $rate, '2,5' ) );
		$this->assertSame( 2.5, Settings::sanitize_field( $rate, '2.5' ) );
		$this->assertSame( 1250, Settings::sanitize_field( $rate, '1.250' ) );
		$this->assertSame( 12.125, Settings::sanitize_field( $rate, 12.125 ), 'a stored number is not read again' );
		$this->assertSame( 0, Settings::sanitize_field( $rate, '-3' ) );
		$this->assertSame( 10, Settings::sanitize_field( $rate, '' ), 'the default' );
		$optional = array( 'default' => '' ) + $rate;
		$this->assertSame( '', Settings::sanitize_field( $optional, ' ' ) );
		$this->assertSame( 0, Settings::sanitize_field( $optional, '0' ) );
		$this->assertSame( 12.5, Settings::sanitize_field( $optional, '12,5' ) );
	}

	public function test_only_amounts_get_the_box(): void {
		$this->assertTrue( Decimal::field( array( 'step' => '0.01' ) ) );
		$this->assertTrue( Decimal::field( array( 'step' => 'any' ) ) );
		$this->assertFalse( Decimal::field( array( 'step' => '1' ) ) );
		$this->assertFalse( Decimal::field( array() ), 'days, hours and counts' );
	}
}
