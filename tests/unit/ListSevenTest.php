<?php

use PagaPress\Modules\Affiliates\Explain;
use PagaPress\Modules\Affiliates\RefundMath;
use PagaPress\Modules\Analytics\Repository as Events;
use PagaPress\Modules\Fields\Privacy;
use PagaPress\Modules\Promotions\CartContext;
use PagaPress\Modules\Promotions\Engine;
use PagaPress\Modules\Promotions\RuleSchema;
use PagaPress\Modules\SideCart\RewardsCalculator;
use PagaPress\Modules\SideCart\Rules;

/** Right amounts, personal data of own fields (1.7.1). */
class ListSevenTest extends PagaPress_TestCase {

	private function coupon( array $rule, float $price = 100 ): array {
		$rules = RuleSchema::compile( array( array_replace( array( 'id' => 7, 'name' => 'Ten off', 'type' => 'cart', 'discount' => array( 'type' => 'percent', 'value' => 10 ) ), $rule ) ) )['rules'];
		$res   = ( new Engine() )->run( CartContext::from_array( array( 'lines' => array( 'a' => array( 'product_id' => 1, 'price' => $price, 'qty' => 1 ) ), 'now' => 1767225600 ) ), $rules );
		return $res['coupons'][7];
	}

	public function test_a_promotion_says_what_also_goes_off_what_is_added() {
		$this->assertEquals( 10.0, $this->coupon( array() )['off'] );
		$this->assertEquals( 0.0, $this->coupon( array( 'discount' => array( 'type' => 'fixed', 'value' => 10 ) ) )['off'] );
		$this->assertEquals( 0.0, $this->coupon( array( 'targets' => array( 'products' => array( 1 ) ) ) )['off'], 'only some products' );
		$this->assertEquals( 0.0, $this->coupon( array( 'max_discount' => 5 ) )['off'], 'the most it takes off is reached' );
		$this->assertEquals( 10.0, $this->coupon( array( 'max_discount' => 50 ) )['off'] );
	}

	public function test_an_own_goal_asks_for_enough_when_a_percentage_goes_off() {
		// 40.00 less 10% = 36.00 of 50.00: adding 14.00 would only make 48.60.
		$have = Rules::have( 36.0, 50.0, 10.0, 2 );
		$this->assertEquals( 15.56, round( 50 - $have, 2 ) );
		$this->assertTrue( ( 40 + 15.56 ) * 0.9 >= 50 );
		$this->assertEquals( 14.0, 50 - Rules::have( 36.0, 50.0, 0.0, 2 ) );
		$state = ( new RewardsCalculator( array( array( 'index' => 1, 'amount' => 50, 'type' => 'free_shipping', 'have' => $have ) ) ) )->evaluate( 36.0 );
		$this->assertEquals( 15.56, round( $state['remaining'], 2 ) );
		$this->assertFalse( $state['complete'] );
	}

	public function test_a_paid_commission_comes_back_once() {
		$taken = array( 'type' => 'clawback', 'amount' => -8, 'wc_refund_id' => null, 'payout_id' => 0, 'id' => 1 );
		$part  = array( 'type' => 'clawback', 'amount' => -2, 'wc_refund_id' => 55, 'payout_id' => 0, 'id' => 2 );
		$back  = array( 'type' => 'clawback', 'amount' => 8, 'wc_refund_id' => null, 'payout_id' => 0, 'id' => 3 );
		$this->assertEquals( 8.0, RefundMath::taken_by_order( array( $part, $taken ) ), 'a real refund stays taken back' );
		$this->assertEquals( 0.0, RefundMath::taken_by_order( array( $part, $taken, $back ) ) );
		$this->assertEquals( 8.0, RefundMath::taken_by_order( array( $taken, $back, $taken ) ), 'cancelled again' );
		$this->assertEquals( 2.0, Explain::taken_back( array( $part, $taken, $back ), 'completed' )['amount'] );
		$this->assertSame( 'Given back', Explain::adjustment_label( 'clawback', 8 ) );
		$this->assertSame( 'Taken back after payout', Explain::adjustment_label( 'clawback', -8 ) );
		$fold = RefundMath::fold( 10.0, array( $part, $taken, $back ), 4 );
		$this->assertEquals( 8.0, $fold['amount'] );
		$this->assertSame( array( 2 => 'refund', 1 => 'void', 3 => 'restore' ), array_map( static function ( $t ) { return 'partial_refund' === $t ? 'refund' : $t; }, $fold['types'] ) );
	}

	public function test_an_accepted_offer_counts_without_tax_and_shipping() {
		$row  = static function ( $event, $value ) { return array( 'id' => 1, 'event' => $event, 'value' => $value, 'object_id' => 3, 'session' => 's', 'created_at' => '2026-12-01 10:00:00' ); };
		$plan = Events::plan( array( $row( 'upsell_revenue', 29.4 ) ), true, 29.4, array(), 20.0 );
		$this->assertEquals( array( 1 => array( 'upsell_revenue', 20.0 ) ), $plan['update'] );
		$this->assertSame( array(), Events::plan( array( $row( 'upsell_revenue', 20.0 ) ), true, 29.4, array(), 20.0 )['update'] );
		$this->assertSame( array(), Events::plan( array( $row( 'order_placed', 29.4 ) ), true, 29.4, array(), 20.0 )['update'], 'orders keep their total' );
	}

	public function test_answers_of_own_fields_are_found_and_nothing_else() {
		$fields = array( 'billing_vat' => array( 'label' => 'VAT number', 'type' => 'text' ), 'order_gift' => array( 'label' => 'A gift?', 'type' => 'checkbox' ) );
		$snap   = array( 'old_field' => array( 'label' => 'Gone since', 'value' => 'x1', 'display' => 'x1' ), 'billing_vat' => array( 'label' => 'VAT', 'value' => 'GB1', 'display' => 'GB1' ) );
		$meta   = array( '_billing_vat' => 'GB1', '_old_field' => 'x1', '_billing_email' => 'a@example.com', '_wc_other/pagapress/order_gift' => '1', '_wc_other/other-plugin/x' => 'no', '_paid_date' => '2026' );
		$this->assertSame(
			array(
				'_old_field'                      => array( 'name' => 'Gone since', 'value' => 'x1' ),
				'_billing_vat'                    => array( 'name' => 'VAT', 'value' => 'GB1' ),
				'_wc_other/pagapress/order_gift' => array( 'name' => 'A gift?', 'value' => 'Yes' ),
			),
			Privacy::answers( $meta, $fields, $snap, '_' )
		);
		$this->assertSame( array( 'billing_vat' => array( 'name' => 'VAT number', 'value' => 'GB2' ) ), Privacy::answers( array( 'billing_vat' => 'GB2', 'nickname' => 'Ada' ), $fields, array(), '' ) );
	}
}
