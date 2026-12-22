<?php
/**
 * Regression tests for the 1.3.1 fixes.
 */

use PagaPress\Modules\Affiliates\PayoutMath;
use PagaPress\Modules\Affiliates\RefundMath;
use PagaPress\Modules\Affiliates\Services as AffServices;
use PagaPress\Modules\Checkout\Module as Checkout;
use PagaPress\Modules\Guard\Module as Guard;
use PagaPress\Modules\Recovery\Capture;

class FixFirstTest extends PagaPress_TestCase {

	public function test_store_api_order_routes_match_in_any_letter_case(): void {
		$this->assertTrue( Guard::is_order_request( 'POST', '/wc/store/v1/CHECKOUT' ) );
		$this->assertTrue( Guard::is_order_request( 'POST', '/WC/Store/V1/checkout/12' ) );
		$this->assertFalse( Guard::is_order_request( 'POST', '/wc/store/v1/checkouts' ) );
		$this->assertSame( 12, Guard::paid_order_id( '/wc/store/v1/Checkout/12' ) );
		$this->assertSame( 0, Guard::paid_order_id( '/wc/store/v1/checkout' ) );
	}

	public function test_batch_can_be_marked_paid_after_the_csv_download(): void {
		foreach ( array( 'draft', 'processing', 'partial' ) as $status ) {
			$this->assertTrue( PayoutMath::can_mark_paid( $status ), $status );
		}
		$this->assertFalse( PayoutMath::can_mark_paid( 'completed' ) );
		$this->assertFalse( PayoutMath::can_mark_paid( 'failed' ) );
	}

	public function test_auto_coupon_codes_have_fallbacks_with_the_affiliate_number(): void {
		$this->assertSame( array( 'SALE', 'SALE-7', 'SALE-AFF7' ), AffServices::auto_coupon_codes( 'sale', 7 ) );
	}

	public function test_restoring_a_void_commission_keeps_real_refunds(): void {
		$lines = array(
			array( 'id' => 1, 'commission' => 6.0, 'reversed' => 6.0 ),
			array( 'id' => 2, 'commission' => 4.0, 'reversed' => 4.0 ),
		);
		$this->assertSame( array( 'amount' => 10.0, 'reversed' => array( 1 => 0.0, 2 => 0.0 ) ), RefundMath::restore( $lines, 0.0 ) );
		$part = RefundMath::restore( $lines, 2.5 );
		$this->assertSame( 7.5, $part['amount'] );
		$this->assertSame( 2.5, round( array_sum( $part['reversed'] ), 2 ), 'the lines add up to the refund' );
		$this->assertSame( 0.0, RefundMath::restore( $lines, 99.0 )['amount'] );
		$this->assertSame( array( 'amount' => 0.0, 'reversed' => array() ), RefundMath::restore( array(), 1.0 ) );
	}

	public function test_only_commissions_voided_by_the_order_status_come_back(): void {
		$void    = array( 'type' => 'void', 'amount' => '-10', 'wc_refund_id' => null );
		$restore = array( 'type' => 'restore', 'amount' => '10', 'wc_refund_id' => null );
		$refund  = array( 'type' => 'partial_refund', 'amount' => '-2.5', 'wc_refund_id' => 5 );
		$this->assertTrue( RefundMath::voided_by_order( array( $refund, $void ) ) );
		$this->assertFalse( RefundMath::voided_by_order( array( $void, $restore ) ), 'restored, then voided by an admin' );
		$this->assertTrue( RefundMath::voided_by_order( array( $void, $restore, $void ) ), 'failed a second time' );
		$this->assertFalse( RefundMath::voided_by_order( array( array( 'type' => 'refund', 'amount' => '-10' ) ) ) );
		$this->assertSame( 2.5, RefundMath::refunded( array( $refund, $void, $restore ) ) );
	}

	public function test_sms_consent_follows_the_box_and_the_number(): void {
		$this->assertSame( null, Capture::sms_choice( null ) );
		$this->assertSame( null, Capture::sms_choice( '' ), 'no checkbox on the page' );
		$this->assertSame( false, Capture::sms_choice( '0' ) );
		$this->assertSame( true, Capture::sms_choice( '1' ) );

		$this->assertSame( 'give', Capture::sms_change( true, '123456', '', false ) );
		$this->assertSame( '', Capture::sms_change( true, '123456', '123456', true ), 'already given: the time stays' );
		$this->assertSame( 'give', Capture::sms_change( true, '999999', '123456', true ), 'still ticked next to the new number' );
		$this->assertSame( '', Capture::sms_change( true, '', '', false ), 'no number, nothing to agree to' );
		$this->assertSame( 'withdraw', Capture::sms_change( false, '123456', '123456', true ) );
		$this->assertSame( 'withdraw', Capture::sms_change( null, '999999', '123456', true ), 'new number, box unknown' );
		$this->assertSame( '', Capture::sms_change( null, '123456', '123456', true ), 'other pages change nothing' );
		$this->assertSame( '', Capture::sms_change( false, '123456', '123456', false ) );
	}

	public function test_capture_rate_window_ends_even_when_requests_go_on(): void {
		$w = Capture::rate_window( false, 1000 );
		$this->assertSame( array( 1, 1600 ), $w );
		$w = Capture::rate_window( $w, 1599 );
		$this->assertSame( array( 2, 1600 ), $w, 'the end does not move' );
		$this->assertSame( array( 1, 2200 ), Capture::rate_window( $w, 1600 ) );
		$this->assertSame( array( 1, 1600 ), Capture::rate_window( 25, 1000 ), 'count stored by an older version' );
	}

	public function test_new_shops_do_not_promise_free_returns(): void {
		$this->assertSame( array( 'secure' ), ( new Checkout() )->defaults()['trust_badges'] );
	}
}
