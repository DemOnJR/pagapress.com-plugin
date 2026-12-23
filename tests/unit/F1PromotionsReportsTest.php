<?php
/**
 * Part F1 of 1.6.0: which promotion it was, currency switchers, what is running, and whose visits are counted.
 *
 * @package PagaPress
 */

use PagaPress\Modules\Analytics\EventSanitizer;
use PagaPress\Modules\Promotions\CurrencySwitchers;
use PagaPress\Modules\Promotions\Display;
use PagaPress\Modules\Promotions\RuleSchema;

class F1PromotionsReportsTest extends PagaPress_TestCase {

	public function test_names_of_promotions_that_took_something_off() {
		$meta = array(
			'rules'   => array(
				3 => array( 'name' => 'Internal', 'label' => 'Summer sale', 'amount' => 2.0 ),
				4 => array( 'name' => 'Only a name', 'label' => '', 'amount' => 1.0 ),
				5 => array( 'name' => 'Not used', 'label' => 'Free shipping', 'amount' => 0.0 ),
				6 => array( 'name' => 'Twin', 'label' => 'Summer sale', 'amount' => 1.0 ),
			),
			'virtual' => array( 'pagapress-x' => array( 'label' => 'Reward: 5 off', 'amount' => 5.0 ) ),
		);
		$this->assertSame( array( 'Summer sale', 'Only a name', 'Reward: 5 off' ), Display::applied_names( $meta ) );
	}

	public function test_old_orders_have_no_names() {
		$this->assertSame( array(), Display::applied_names( '' ) );
		$this->assertSame( array(), Display::applied_names( array( 'saved' => 4.0 ) ) );
	}

	private function switchers( array $classes, array $constants, array $options ): array {
		return CurrencySwitchers::found(
			static function ( $n ) use ( $classes ) {
				return in_array( $n, $classes, true );
			},
			static function ( $n ) use ( $constants ) {
				return in_array( $n, $constants, true );
			},
			static function ( $n ) use ( $options ) {
				return $options[ $n ] ?? false;
			}
		);
	}

	public function test_no_switcher_on_a_plain_shop() {
		$this->assertSame( array(), $this->switchers( array(), array(), array() ) );
	}

	public function test_switchers_are_recognised() {
		$this->assertSame( array( 'FOX (WOOCS)', 'CURCY' ), $this->switchers( array( 'WOOCS' ), array( 'WOOMULTI_CURRENCY_F_VERSION' ), array() ) );
	}

	public function test_multilingual_plugin_counts_only_with_currencies_on() {
		$this->assertSame( array(), $this->switchers( array(), array( 'WCML_VERSION' ), array( '_wcml_settings' => array( 'enable_multi_currency' => 0 ) ) ) );
		$this->assertSame( array( 'WooCommerce Multilingual' ), $this->switchers( array(), array( 'WCML_VERSION' ), array( '_wcml_settings' => array( 'enable_multi_currency' => 2 ) ) ) );
	}

	public function test_woopayments_counts_only_with_a_second_currency() {
		$this->assertSame( array(), $this->switchers( array(), array( 'WCPAY_PLUGIN_FILE' ), array( 'wcpay_multi_currency_enabled_currencies' => array( 'EUR' ) ) ) );
		$this->assertSame( array( 'WooPayments' ), $this->switchers( array(), array( 'WCPAY_PLUGIN_FILE' ), array( 'wcpay_multi_currency_enabled_currencies' => array( 'EUR', 'USD' ) ) ) );
	}

	public function test_only_typed_amounts_are_a_problem_in_another_currency() {
		$percent = $this->rule( array() );
		$zone    = array( 'type' => 'zone_free_shipping', 'amount' => 0 );
		$bump    = array( 'discount_type' => 'percent', 'rules' => array( array( 'conditions' => array( array( 'type' => 'item_count_gte', 'value' => 2 ) ) ) ) );
		$offer   = array( 'discount_type' => 'percent', 'conditions' => array( 'min_total' => null ) );
		$this->assertSame( array(), CurrencySwitchers::with_amounts( array( $percent ), array( $zone ), array( $bump ), array( $offer ), array( array( 'fee' => 0.0 ) ) ), 'percentages are right everywhere' );

		$bump['rules'][0]['conditions'][0] = array( 'type' => 'subtotal_gte', 'value' => 50 );
		$offer['conditions']['min_total']  = 20.0;
		$this->assertSame(
			array( 'promotions', 'goals', 'bumps', 'offers', 'times' ),
			CurrencySwitchers::with_amounts( array( $percent, $this->rule( array( 'max_discount' => 20 ) ) ), array( array( 'type' => 'free_gift', 'amount' => 40 ) ), array( $bump ), array( $offer ), array( array( 'fee' => 3.5 ) ) )
		);
	}

	public function test_which_promotions_hold_an_amount() {
		$spend = array( array( array( 'type' => 'subtotal', 'op' => 'gte', 'value' => 50 ) ) );
		foreach ( array(
			array( 'type' => 'product', 'discount' => array( 'type' => 'price', 'value' => 9 ) ),
			array( 'type' => 'cart', 'discount' => array( 'type' => 'fixed', 'value' => 5 ) ),
			array( 'type' => 'shipping', 'conditions' => $spend ),
			array( 'type' => 'tiers', 'tiers' => array( 'tiers' => array( array( 'min' => 3, 'type' => 'percent', 'value' => 5 ), array( 'min' => 5, 'type' => 'fixed', 'value' => 2 ) ) ) ),
			array( 'type' => 'bogo', 'bogo' => array( 'discount_type' => 'fixed', 'value' => 3 ) ),
		) as $i => $rule ) {
			$this->assertTrue( RuleSchema::has_amount( $this->rule( $rule ) ), 'amount ' . $i );
		}
		foreach ( array(
			array( 'type' => 'shipping' ),
			array( 'type' => 'gift', 'gift' => array( 'product_id' => 3 ), 'discount' => array( 'type' => 'fixed', 'value' => 5 ) ),
			array( 'type' => 'tiers', 'tiers' => array( 'tiers' => array( array( 'min' => 3, 'type' => 'percent', 'value' => 5 ) ) ) ),
			array( 'type' => 'bogo' ),
		) as $i => $rule ) {
			$this->assertFalse( RuleSchema::has_amount( $this->rule( $rule ) ), 'no amount ' . $i );
		}
	}

	public function test_warning_goes_away_when_the_rate_is_provided() {
		add_filter(
			'pagapress_currency_switchers',
			static function () {
				return array( 'FOX (WOOCS)' );
			}
		);
		foreach ( array( 'sidecart', 'bumps', 'upsells', 'delivery' ) as $other ) {
			\PagaPress\Settings::set_module_enabled( $other, false );
		}
		\PagaPress\Settings::set_module_enabled( 'promotions', true );
		update_option( 'pagapress_promotions_rules', array( $this->rule( array() ) ) );
		$this->assertSame( '', CurrencySwitchers::problem(), 'a percentage is right in every currency' );
		update_option( 'pagapress_promotions_rules', array( $this->rule( array( 'discount' => array( 'type' => 'fixed', 'value' => 5 ) ) ) ) );
		$this->assertTrue( false !== strpos( CurrencySwitchers::problem( 'promotions' ), 'FOX (WOOCS)' ) );
		$this->assertSame( '', CurrencySwitchers::problem( 'bumps' ) );
		add_filter(
			'pagapress_promotions_currency_rate',
			static function ( $rate ) {
				return $rate;
			}
		);
		$this->assertSame( '', CurrencySwitchers::problem() );
	}

	private function rule( array $over ): array {
		return RuleSchema::normalize( $over + array( 'id' => 1, 'name' => 'n', 'type' => 'cart', 'discount' => array( 'type' => 'percent', 'value' => 5 ) ) );
	}

	public function test_running_are_those_switched_on_and_due() {
		$now   = gmmktime( 12, 0, 0, 6, 15, 2026 );
		$rules = array(
			$this->rule( array() ),
			$this->rule( array( 'status' => 'paused' ) ),
			$this->rule( array( 'schedule' => array( 'start' => '2026-07-01 00:00' ) ) ),
			$this->rule( array( 'schedule' => array( 'end' => '2026-06-15 11:00' ) ) ),
			$this->rule( array( 'schedule' => array( 'end' => '2026-06-15 13:00' ) ) ),
		);
		$this->assertSame( array( 0, 4 ), array_keys( RuleSchema::running( $rules, $now, 'UTC' ) ) );
	}

	public function test_every_product_and_category_of_a_rule_is_listed() {
		$rule = $this->rule(
			array(
				'targets'    => array( 'products' => array( 2 ), 'exclude_categories' => array( 7 ) ),
				'gift'       => array( 'product_id' => 3 ),
				'conditions' => array( array( array( 'type' => 'products', 'op' => 'any', 'value' => array( 2, 4 ) ), array( 'type' => 'categories', 'op' => 'any', 'value' => array( 8 ) ) ) ),
			)
		);
		$ids  = RuleSchema::referenced( $rule );
		sort( $ids['products'] );
		$this->assertSame( array( 2, 3, 4 ), $ids['products'] );
		$this->assertSame( array( 7, 8 ), $ids['categories'] );
	}

	public function test_long_names_are_not_cut_inside_a_letter() {
		$rule = $this->rule( array( 'display' => array( 'badge' => str_repeat( 'é', 60 ) ) ) );
		$this->assertSame( str_repeat( 'é', 40 ), $rule['display']['badge'] );
	}

	public function test_visits_and_clicks_are_told_apart_from_orders() {
		foreach ( array( 'checkout_view', 'step_view', 'bump_view', 'bump_accept', 'sidecart_open', 'affiliate_visit' ) as $event ) {
			$this->assertTrue( EventSanitizer::is_browsing_event( $event ), $event );
		}
		foreach ( array( 'order_placed', 'bump_revenue', 'upsell_revenue', 'cart_recovered', 'promo_applied', 'cart_abandoned', 'recovery_email_sent' ) as $event ) {
			$this->assertFalse( EventSanitizer::is_browsing_event( $event ), $event );
		}
	}
}
