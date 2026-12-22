<?php
/**
 * Wrong prices and lost settings: catalogue prices, rounding, reward base, faked wallets, recovery coupons, bumps.
 */

use PagaPress\Modules\Bumps\BumpConfig;
use PagaPress\Modules\Bumps\RulesEngine;
use PagaPress\Modules\Bumps\Selector;
use PagaPress\Modules\Fields\Express;
use PagaPress\Modules\Promotions\CartContext;
use PagaPress\Modules\Promotions\CatalogPrices;
use PagaPress\Modules\Promotions\Engine;
use PagaPress\Modules\Promotions\RuleSchema;
use PagaPress\Modules\Recovery\Coupons;
use PagaPress\Modules\SideCart\Rewards;

class ListThreeTest extends PagaPress_TestCase {

	private function rules(): array {
		return RuleSchema::compile(
			array(
				array( 'id' => 1, 'name' => 'Sale', 'type' => 'product', 'discount' => array( 'type' => 'percent', 'value' => 15 ), 'targets' => array( 'exclude_sale' => true ) ),
				array( 'id' => 2, 'name' => 'Members', 'type' => 'product', 'discount' => array( 'type' => 'percent', 'value' => 50 ), 'conditions' => array( array( array( 'type' => 'logged_in', 'op' => 'is', 'value' => true ) ) ) ),
				array( 'id' => 3, 'name' => 'Cart', 'type' => 'cart', 'discount' => array( 'type' => 'percent', 'value' => 10 ) ),
			)
		)['rules'];
	}

	public function test_only_unconditional_item_rules_show_in_the_catalogue(): void {
		$this->assertSame( array( 1 ), array_map( 'intval', array_column( CatalogPrices::public_rules( $this->rules() ), 'id' ) ) );
	}

	public function test_catalogue_price_is_the_cart_price(): void {
		$rules = CatalogPrices::public_rules( $this->rules() );
		$line  = array( 'product_id' => 5, 'price' => 19.99, 'regular' => 19.99, 'on_sale' => false, 'categories' => array(), 'subscription' => false, 'gift' => false, 'bump' => false );
		$ctx   = array( 'now' => 1767225600, 'timezone' => 'UTC', 'decimals' => 2 );
		$this->assertEquals( 16.99, CatalogPrices::price_for( $line, $rules, array(), $ctx ) );
		$this->assertEquals( 19.99, CatalogPrices::price_for( array( 'on_sale' => true ) + $line, $rules, array(), $ctx ), 'products already on sale are skipped' );
		$this->assertEquals( 17.99, CatalogPrices::price_for( $line, $rules, array( 'floor_percent' => 90 ), $ctx ), 'the margin floor counts here too' );
	}

	public function test_search_engine_price_follows_the_page(): void {
		$offer = array( '@type' => 'Offer', 'priceSpecification' => array( array( 'price' => '20.00', 'priceCurrency' => 'EUR' ) ) );
		$out   = CatalogPrices::reprice_offer( $offer, '17.00', '17.00' )['priceSpecification'];
		$this->assertSame( '17.00', $out[0]['price'] );
		$this->assertFalse( isset( $out[0]['priceType'] ) );
		$this->assertSame( '20.00', $out[1]['price'] );
		$this->assertSame( 'https://schema.org/ListPrice', $out[1]['priceType'] );
		$range = CatalogPrices::reprice_offer( array( 'lowPrice' => '10.00', 'highPrice' => '20.00' ), '8.50', '17.00' );
		$this->assertSame( array( 'lowPrice' => '8.50', 'highPrice' => '17.00' ), $range );
		$this->assertSame( $offer, CatalogPrices::reprice_offer( $offer, '8.50', '17.00' ) );
	}

	public function test_prices_without_a_discount_are_not_rounded(): void {
		$ctx = CartContext::from_array( array( 'lines' => array( 'a' => array( 'product_id' => 5, 'qty' => 100, 'price' => 1.2345 ) ), 'now' => 1767225600, 'timezone' => 'UTC', 'decimals' => 2 ) );
		$res = ( new Engine( array() ) )->run( $ctx, array() );
		$this->assertSame( 1.2345, $res['lines']['a']['price'] );
		$this->assertEquals( 0.0, $res['savings'] );
	}

	public function test_reward_percentage_is_of_the_entered_price(): void {
		$this->assertEquals( 100.0, round( Rewards::entry_base( 120, 120, 100 ), 6 ), 'entered without tax, shown with 20% VAT' );
		$this->assertEquals( 120.0, round( Rewards::entry_base( 100, 100, 120 ), 6 ), 'entered with tax, shown without' );
		$this->assertEquals( 80.0, round( Rewards::entry_base( 96, 120, 100 ), 6 ), 'after a discount' );
		$this->assertEquals( 0.0, Rewards::entry_base( 0, 0, 0 ) );
	}

	public function test_a_wallet_marker_needs_a_wallet_payment_method(): void {
		$mark = array( 'express_payment_type' => 'apple_pay' );
		$this->assertSame( 'apple_pay', Express::from_request( array(), $mark + array( 'payment_method' => 'stripe' ), array() ) );
		$this->assertSame( 'apple_pay', Express::from_request( array(), $mark + array( 'payment_method' => 'stripe_applepay' ), array() ) );
		$this->assertSame( 'google_pay', Express::from_request( array(), array(), array( 'payment_method' => 'woocommerce_payments', 'payment_data' => array( array( 'key' => 'express_payment_type', 'value' => 'google_pay' ) ) ) ) );
		foreach ( array( 'cod', 'bacs', '', 'stripey', array( 'stripe' ) ) as $method ) {
			$this->assertSame( '', Express::from_request( array(), $mark + array( 'payment_method' => $method ), array() ) );
		}
		$this->assertSame( '', Express::from_request( $mark + array( 'payment_method' => 'stripe' ), array( 'payment_method' => 'cod' ), array() ), 'the query cannot name another method' );
		$this->assertSame( '', Express::from_request( array( 'payment_method' => 'stripe' ), array(), $mark + array( 'payment_method' => 'cod' ) ) );
		$this->assertSame( '', Express::from_request( array( 'wc-ajax' => 'checkout' ), array( 'wc-ajax' => 'wc_stripe_create_order', 'payment_method' => 'stripe' ), array() ), 'the endpoint is the one in the query' );
		$this->assertSame( '', Express::from_request( array(), array(), $mark + array( 'payment_method' => 'stripe', 'requests' => array( array( 'body' => array( 'payment_method' => 'cod' ) ) ) ) ), 'batch' );
		$this->assertSame( 'apple_pay', Express::from_request( array(), $mark + array( 'payment_method' => 'mollie_wc_gateway_applepay' ), array(), array( 'mollie_wc_gateway' ) ), 'shops can add a gateway' );
	}

	public function test_automatic_discounts_do_not_block_the_recovery_coupon(): void {
		$this->assertSame( array(), Coupons::own_codes( array( 'pagapress-promo-4', 'pagapress-sidecart-reward', '' ) ) );
		$this->assertSame( array( 'save10' ), Coupons::own_codes( array( 'pagapress-promo-4', 'save10' ) ) );
	}

	public function test_one_more_at_half_price_shows_for_the_product_in_the_cart(): void {
		$c = BumpConfig::from_template( 'second' );
		$c = BumpConfig::sanitize( array( 'offer_id' => 9, 'active' => true ) + $c );
		$this->assertTrue( $c['require_in_cart'] );
		$this->assertFalse( $c['exclude_in_cart'] );
		$bump     = array( 'config' => $c, 'available' => true, 'offer_ids' => array( 9 ) );
		$selector = new Selector( new RulesEngine() );
		$this->assertTrue( $selector->eligible( $bump, array( 'product_ids' => array( 9, 3 ) ), 1767225600 ) );
		$this->assertFalse( $selector->eligible( $bump, array( 'product_ids' => array( 3 ) ), 1767225600 ), 'nothing to have one more of' );
		$this->assertTrue( BumpConfig::from_template( 'addon' )['exclude_in_cart'], 'other templates keep hiding it' );
		$this->assertFalse( BumpConfig::from_meta( array( 'offer_id' => 1 ) )['require_in_cart'], 'bumps saved before' );
	}
}
