<?php

use PagaPress\Modules\Affiliates\ReferralStatus as S;
use PagaPress\Modules\Affiliates\RefundMath;
use PagaPress\Modules\Affiliates\CookieToken;
use PagaPress\Modules\Affiliates\Fraud;
use PagaPress\Modules\Affiliates\PayoutMath;

class AffiliatesLedgerTest extends PagaPress_TestCase {

	// ---- State machine -------------------------------------------------------------------------------------

	public function test_transitions() {
		$this->assertTrue( S::can( S::PENDING, S::APPROVED ) );
		$this->assertTrue( S::can( S::PENDING, S::FLAGGED ) );
		$this->assertTrue( S::can( S::APPROVED, S::PAID ) );
		$this->assertTrue( S::can( S::APPROVED, S::VOID ) );
		$this->assertFalse( S::can( S::FLAGGED, S::APPROVED ), 'system can never approve a flagged commission' );
		$this->assertTrue( S::can( S::FLAGGED, S::APPROVED, S::ACTOR_ADMIN ) );
		$this->assertFalse( S::can( S::PENDING, S::REJECTED ), 'reject is admin-only' );
		$this->assertTrue( S::can( S::PENDING, S::REJECTED, S::ACTOR_ADMIN ) );
		foreach ( S::all() as $to ) {
			$this->assertFalse( S::can( S::PAID, $to, S::ACTOR_ADMIN ), 'paid is final: ' . $to );
		}
		$this->assertFalse( S::can( S::VOID, S::APPROVED, S::ACTOR_ADMIN ) );
		$this->assertTrue( S::can( S::VOID, S::PENDING, S::ACTOR_ADMIN ) );
		$this->assertFalse( S::can( 'bogus', S::PENDING, S::ACTOR_ADMIN ) );
		$this->assertCount( 6, S::all() );
	}

	public function test_hold_and_auto_approval() {
		$paid = 1700000000;
		$this->assertSame( $paid + 30 * 86400, S::hold_until( $paid, 30 ) );
		$this->assertSame( $paid, S::hold_until( $paid, -4 ) );
		$until = S::hold_until( $paid, 30 );
		$ref   = array( 'status' => S::PENDING, 'hold_until_ts' => $until, 'flags' => '' );

		$this->assertFalse( S::auto_approvable( $ref, $until - 1, true ), 'hold not over' );
		$this->assertTrue( S::auto_approvable( $ref, $until, true ) );
		$this->assertFalse( S::auto_approvable( $ref, $until + 10, false ), 'order no longer paid' );
		$this->assertFalse( S::auto_approvable( array_merge( $ref, array( 'flags' => 'self_email' ) ), $until + 10, true ), 'flags block' );
		$this->assertFalse( S::auto_approvable( array_merge( $ref, array( 'flags' => array( 'x' ) ) ), $until + 10, true ) );
		$this->assertFalse( S::auto_approvable( array_merge( $ref, array( 'status' => S::FLAGGED ) ), $until + 10, true ) );
		$this->assertFalse( S::auto_approvable( array_merge( $ref, array( 'hold_until_ts' => 0 ) ), $until + 10, true ), 'unpaid order has no hold end' );
	}

	public function test_order_status_mapping() {
		$this->assertSame( S::VOID, S::on_order_status( S::PENDING, 'cancelled' ) );
		$this->assertSame( S::VOID, S::on_order_status( S::APPROVED, 'refunded' ) );
		$this->assertSame( S::VOID, S::on_order_status( S::FLAGGED, 'failed' ) );
		$this->assertSame( 'clawback', S::on_order_status( S::PAID, 'refunded' ) );
		$this->assertSame( null, S::on_order_status( S::VOID, 'cancelled' ) );
		$this->assertSame( null, S::on_order_status( S::PENDING, 'completed' ) );
	}

	// ---- Refund proration ----------------------------------------------------------------------------------

	private function lines() {
		return array(
			array( 'item_id' => 11, 'qty' => 4, 'base' => 80, 'commission' => 16.0, 'reversed' => 0 ),
			array( 'item_id' => 12, 'qty' => 1, 'base' => 20, 'commission' => 2.0, 'reversed' => 0 ),
		);
	}

	public function test_partial_refund_by_quantity() {
		$r = RefundMath::reversal( $this->lines(), array( 'items' => array( 11 => array( 'qty' => -1, 'total' => -20 ) ), 'amount' => 20, 'order_total' => 100, 'remaining' => 80 ) );
		$this->assertSame( array( 11 => 4.0 ), $r['lines'] );
		$this->assertSame( 4.0, $r['total'] );
		$this->assertFalse( $r['full'] );
	}

	public function test_partial_refund_by_amount_when_qty_zero() {
		$r = RefundMath::reversal( $this->lines(), array( 'items' => array( 12 => array( 'qty' => 0, 'total' => 5 ) ), 'amount' => 5, 'order_total' => 100, 'remaining' => 95 ) );
		$this->assertSame( 0.5, $r['total'] );
	}

	public function test_amount_only_refund_prorates_all_lines() {
		$r = RefundMath::reversal( $this->lines(), array( 'amount' => 25, 'order_total' => 100, 'remaining' => 75 ) );
		$this->assertSame( array( 11 => 4.0, 12 => 0.5 ), $r['lines'] );
		$this->assertSame( 4.5, $r['total'] );
	}

	public function test_full_refund_reverses_remaining_only() {
		$lines             = $this->lines();
		$lines[0]['reversed'] = 4.0;
		$r                 = RefundMath::reversal( $lines, array( 'amount' => 80, 'order_total' => 100, 'remaining' => 0 ) );
		$this->assertTrue( $r['full'] );
		$this->assertSame( array( 11 => 12.0, 12 => 2.0 ), $r['lines'] );
	}

	public function test_reversal_is_capped() {
		$lines                = $this->lines();
		$lines[0]['reversed'] = 15.0;
		$r                    = RefundMath::reversal( $lines, array( 'items' => array( 11 => array( 'qty' => 4, 'total' => 80 ) ), 'amount' => 80, 'order_total' => 100, 'remaining' => 20 ) );
		$this->assertSame( 1.0, $r['total'], 'never more than what is left' );
		$r = RefundMath::reversal( $this->lines(), array( 'items' => array( 11 => array( 'qty' => 9 ) ), 'amount' => 999, 'order_total' => 100, 'remaining' => 1 ) );
		$this->assertSame( 16.0, $r['total'] );
		$r = RefundMath::reversal( $this->lines(), array( 'items' => array( 99 => array( 'qty' => 1 ) ), 'amount' => 5, 'order_total' => 100, 'remaining' => 95 ) );
		$this->assertSame( 0.0, $r['total'], 'refunded item without commission' );
	}

	public function test_net() {
		$this->assertSame( 13.5, RefundMath::net( 18.0, array( -4.0, -0.5 ) ) );
		$this->assertSame( 0.0, RefundMath::net( 2.0, array( -5.0 ) ) );
	}

	public function test_a_failed_payout_takes_what_was_refunded_meanwhile_off_the_commission_once() {
		$refund = array( 'id' => 7, 'type' => 'clawback', 'amount' => '-4.0000', 'payout_id' => 0, 'wc_refund_id' => 91 );
		$this->assertSame( array( 'amount' => 6.0, 'types' => array( 7 => 'partial_refund' ) ), RefundMath::fold( 10.0, array( $refund ), 3 ) );
		$this->assertSame( array( 'amount' => 6.0, 'types' => array( 7 => 'partial_refund' ) ), RefundMath::fold( 10.0, array( array( 'payout_id' => 3 ) + $refund ), 3 ), 'it was on the same list' );
		$this->assertSame( array( 'amount' => 10.0, 'types' => array() ), RefundMath::fold( 10.0, array( array( 'payout_id' => 2 ) + $refund ), 3 ), 'another payout settled it' );
		$this->assertSame( array( 'amount' => 0.0, 'types' => array( 7 => 'refund' ) ), RefundMath::fold( 10.0, array( array( 'amount' => '-10' ) + $refund ), 3 ) );
		$this->assertSame( array( 'amount' => 0.0, 'types' => array( 7 => 'void' ) ), RefundMath::fold( 10.0, array( array( 'amount' => '-10', 'wc_refund_id' => 0 ) + $refund ), 3 ), 'the order was cancelled' );
		$this->assertSame( array( 'amount' => 10.0, 'types' => array() ), RefundMath::fold( 10.0, array( array( 'type' => 'partial_refund' ) + $refund ), 3 ), 'already part of the amount' );
	}

	// ---- Cookie ------------------------------------------------------------------------------------------------

	public function test_cookie_sign_verify() {
		$now = 1700000000;
		$v   = CookieToken::sign( 7, 42, $now, 'secret' );
		$ok  = CookieToken::verify( $v, 'secret', $now + 10, 86400 );
		$this->assertSame( array( 'affiliate_id' => 7, 'visit_id' => 42, 'ts' => $now ), $ok );
		$this->assertSame( null, CookieToken::verify( $v, 'other', $now, 86400 ), 'wrong secret' );
		$this->assertSame( null, CookieToken::verify( str_replace( '7.42', '8.42', $v ), 'secret', $now, 86400 ), 'forged affiliate' );
		$this->assertSame( null, CookieToken::verify( $v, 'secret', $now + 86401, 86400 ), 'expired' );
		$this->assertSame( null, CookieToken::verify( 'garbage', 'secret', $now, 86400 ) );
		$this->assertSame( null, CookieToken::verify( $v, '', $now, 86400 ) );
		$this->assertSame( null, CookieToken::verify( CookieToken::sign( 7, 1, $now + 9999, 'secret' ), 'secret', $now, 86400 ), 'future' );
	}

	// ---- Fraud -------------------------------------------------------------------------------------------------

	public function test_self_referral() {
		$addr = Fraud::address_hash( array( 'address_1' => '1 Main St.', 'postcode' => 'AB1 2CD', 'country' => 'gb' ), 's' );
		$this->assertSame( $addr, Fraud::address_hash( array( 'address_1' => '1 main st', 'postcode' => 'ab12cd', 'country' => 'GB' ), 's' ) );
		$this->assertSame( '', Fraud::address_hash( array( 'address_1' => '', 'postcode' => '' ), 's' ) );
		$aff = array( 'user_id' => 5, 'emails' => array( 'Jane.Doe@gmail.com' ), 'address_hashes' => array( $addr ) );

		$this->assertSame( array( Fraud::SELF_USER ), Fraud::self_referral( array( 'user_id' => 5 ), $aff ) );
		$this->assertSame( array( Fraud::SELF_EMAIL ), Fraud::self_referral( array( 'email' => 'janedoe+shop@googlemail.com' ), $aff ) );
		$this->assertSame( array( Fraud::SELF_ADDRESS ), Fraud::self_referral( array( 'address_hash' => $addr ), $aff ) );
		$this->assertSame( array(), Fraud::self_referral( array( 'user_id' => 6, 'email' => 'other@x.com', 'address_hash' => 'zz' ), $aff ) );
		$this->assertSame( array(), Fraud::self_referral( array( 'user_id' => 0, 'email' => '', 'address_hash' => '' ), array( 'user_id' => 0, 'emails' => array( '' ), 'address_hashes' => array( '' ) ) ), 'empty values never match' );
	}

	public function test_rate_limit_and_flags() {
		$this->assertTrue( Fraud::within_limit( 30, 30 ) );
		$this->assertFalse( Fraud::within_limit( 31, 30 ) );
		$this->assertTrue( Fraud::within_limit( 999, 0 ) );
		$this->assertSame( array( 'self_user', 'own_coupon' ), Fraud::flags( 'self_user, OWN_coupon,,self_user' ) );
		$this->assertSame( 'a@b.com', Fraud::normalize_email( ' A+x@B.com ' ) );
		$this->assertNotContains( '1.2.3.4', Fraud::ip_hash( '1.2.3.4', 's' ) );
		$this->assertSame( '', Fraud::ip_hash( '', 's' ) );
	}

	// ---- Payouts ----------------------------------------------------------------------------------------------

	public function test_balances_threshold_and_clawback_carry_forward() {
		$bal = PayoutMath::balances(
			array(
				array( 'affiliate_id' => 1, 'amount' => 30 ),
				array( 'affiliate_id' => 1, 'amount' => 25.555 ),
				array( 'affiliate_id' => 1, 'amount' => -10 ), // clawback
				array( 'affiliate_id' => 2, 'amount' => 20 ),
				array( 'affiliate_id' => 3, 'amount' => 5 ),
				array( 'affiliate_id' => 3, 'amount' => -40 ),
			)
		);
		$this->assertSame( array( 1 => 45.56, 2 => 20.0, 3 => -35.0 ), $bal );
		$this->assertSame( array( 1 => 45.56 ), PayoutMath::eligible( $bal, 25 ) );
		$this->assertSame( array( 1 => 45.56, 2 => 20.0 ), PayoutMath::eligible( $bal, 0 ) );
	}

	public function test_paypal_csv() {
		$rows = PayoutMath::paypal_rows( array( array( 'id' => 9, 'email' => 'a@b.com', 'amount' => 12.5, 'currency' => 'usd', 'note' => '=HYPERLINK("x")' ) ) );
		$this->assertSame( array( 'a@b.com', '12.50', 'USD', 'pagapress-aff-9', '=HYPERLINK("x")' ), $rows[0] );
		$csv = PayoutMath::to_csv( $rows );
		$this->assertSame( "a@b.com,12.50,USD,pagapress-aff-9,\"'=HYPERLINK(\"\"x\"\")\"\r\n", $csv );
		$this->assertSame( "-5\r\n", PayoutMath::to_csv( array( array( '-5' ) ) ), 'negative numbers are not formula-escaped' );
	}

	public function test_store_credit_code_is_deterministic() {
		$a = PayoutMath::store_credit_code( 15, 'aff credit', 's' );
		$this->assertSame( $a, PayoutMath::store_credit_code( 15, 'aff credit', 's' ) );
		$this->assertContains( 'AFFCREDIT-15-', $a );
		$this->assertTrue( $a !== PayoutMath::store_credit_code( 16, 'aff credit', 's' ) );
		$this->assertContains( 'AFF-1-', PayoutMath::store_credit_code( 1, '', 's' ) );
	}
}
