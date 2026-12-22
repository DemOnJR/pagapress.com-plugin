<?php

use PagaPress\Modules\SideCart\Rules;
use PagaPress\Modules\SideCart\RewardsCalculator;

class SideCartRulesTest extends PagaPress_TestCase {

	private function cart( array $with = array() ): array {
		return array_merge(
			array( 'subtotal' => 30.0, 'discount' => 0, 'discount_tax' => 0, 'incl_tax' => false, 'coupon' => false, 'decimals' => 2 ),
			$with
		);
	}

	private function method( string $requires, $min = 40, string $ignore = 'no' ): array {
		return array( 'requires' => $requires, 'min_amount' => $min, 'ignore_discounts' => $ignore );
	}

	public function test_zone_goal_counts_like_woocommerce() {
		$goal = Rules::zone_goal( $this->method( 'min_amount' ), $this->cart() );
		$this->assertEquals( 40.0, $goal['amount'] );
		$this->assertEquals( 30.0, $goal['have'] );
		$this->assertFalse( $goal['met'] );

		$with = $this->cart( array( 'subtotal' => 45.0, 'discount' => 10, 'discount_tax' => 2, 'incl_tax' => true ) );
		$this->assertFalse( Rules::zone_goal( $this->method( 'min_amount' ), $with )['met'], 'coupons and their tax count' );
		$this->assertTrue( Rules::zone_goal( $this->method( 'min_amount', 40, 'yes' ), $with )['met'], 'the method ignores coupons' );
	}

	public function test_zone_goal_is_never_met_early() {
		$goal = Rules::zone_goal( $this->method( 'min_amount' ), $this->cart( array( 'subtotal' => 39.99 ) ) );
		$this->assertFalse( $goal['met'] );
		$state = ( new RewardsCalculator( array( array( 'index' => 1, 'amount' => $goal['amount'], 'type' => 'free_shipping', 'have' => $goal['have'] ) ) ) )->evaluate( 100 );
		$this->assertSame( array(), $state['unlocked'], 'its own count, not the cart amount of the other goals' );
	}

	public function test_zone_goal_needs_its_coupon() {
		$this->assertSame( null, Rules::zone_goal( $this->method( 'both' ), $this->cart( array( 'subtotal' => 90.0 ) ) ) );
		$this->assertTrue( Rules::zone_goal( $this->method( 'both' ), $this->cart( array( 'subtotal' => 90.0, 'coupon' => true ) ) )['met'] );
		$this->assertTrue( Rules::zone_goal( $this->method( 'either' ), $this->cart( array( 'coupon' => true ) ) )['met'] );
		$this->assertFalse( Rules::zone_goal( $this->method( 'either' ), $this->cart() )['met'] );
	}

	public function test_zone_goal_without_an_amount_is_nothing() {
		foreach ( array( '', 'coupon' ) as $requires ) {
			$this->assertSame( null, Rules::zone_goal( $this->method( $requires ), $this->cart() ) );
		}
		$this->assertSame( null, Rules::zone_goal( $this->method( 'min_amount', '0' ), $this->cart() ) );
	}

	public function test_closest_goal() {
		$far  = array( 'amount' => 80.0, 'have' => 30.0, 'met' => false );
		$near = array( 'amount' => 40.0, 'have' => 30.0, 'met' => false );
		$met  = array( 'amount' => 90.0, 'have' => 90.0, 'met' => true );
		$this->assertSame( $near, Rules::closest_goal( array( $far, $near ) ) );
		$this->assertSame( $met, Rules::closest_goal( array( $near, $met, $far ) ) );
		$this->assertSame( null, Rules::closest_goal( array() ) );
	}

	public function test_convert_changes_amounts_and_money_off_only() {
		$tiers = Rules::convert(
			array(
				array( 'amount' => '50', 'type' => 'fixed_discount', 'value' => '5' ),
				array( 'amount' => '100', 'type' => 'percent_discount', 'value' => '10' ),
				array( 'amount' => 80, 'type' => 'free_gift', 'value' => 321 ),
			),
			2.0
		);
		$this->assertEquals( 100.0, $tiers[0]['amount'] );
		$this->assertEquals( 10.0, $tiers[0]['value'] );
		$this->assertEquals( 10, $tiers[1]['value'] );
		$this->assertEquals( 321, $tiers[2]['value'] );
		$this->assertEquals( 160.0, $tiers[2]['amount'] );
		$same = array( array( 'amount' => '50', 'type' => 'free_shipping' ) );
		$this->assertSame( $same, Rules::convert( $same, 0.0 ) );
	}

	public function test_hidden_pages() {
		$this->assertTrue( Rules::page_hidden( 7, array( '7', 9 ) ) );
		$this->assertFalse( Rules::page_hidden( 8, array( 7 ) ) );
		$this->assertFalse( Rules::page_hidden( 0, array( 0 ) ) );
		$this->assertFalse( Rules::page_hidden( 7, '' ) );
	}

	public function test_gift_is_saved_as_the_goal_value() {
		$saved = Rules::store_gifts(
			array(
				'tier1_type'  => 'free_gift',
				'tier1_value' => 0,
				'tier1_gift'  => 55,
				'tier2_type'  => 'percent_discount',
				'tier2_value' => 10,
				'tier2_gift'  => 99,
			)
		);
		$this->assertSame( 55, $saved['tier1_value'] );
		$this->assertSame( 10, $saved['tier2_value'] );
		$this->assertFalse( array_key_exists( 'tier1_gift', $saved ) || array_key_exists( 'tier2_gift', $saved ) );
		$this->assertSame( 12, Rules::store_gifts( array( 'tier1_type' => 'free_gift', 'tier1_value' => 12 ) )['tier1_value'], 'no gift box sent: the saved gift stays' );
	}

	public function test_look_only_takes_what_was_chosen() {
		$vars = array( '--pagapress-primary' => '#111111', '--pagapress-primary-contrast' => '#ffffff', '--pagapress-bg' => '#000000', '--pagapress-radius' => '4px', '--pagapress-font' => 'serif' );
		$this->assertSame( array(), Rules::look( 'clean', '', '', 'inherit', $vars )['vars'] );
		$only = Rules::look( 'clean', '#111111', '', 'inherit', $vars );
		$this->assertSame( array( '--pagapress-primary', '--pagapress-primary-contrast' ), array_keys( $only['vars'] ) );
		$this->assertFalse( $only['radius'] );
		$this->assertSame( array( '--pagapress-radius' ), array_keys( Rules::look( 'clean', '', '0', 'inherit', $vars )['vars'] ) );
		$this->assertSame( $vars, Rules::look( 'dark', '', '', 'inherit', $vars )['vars'] );
	}
}
