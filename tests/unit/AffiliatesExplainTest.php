<?php

use PagaPress\Admin\Fields;
use PagaPress\Modules\Affiliates\Explain;
use PagaPress\Modules\Affiliates\Module;
use PagaPress\Settings;

class AffiliatesExplainTest extends PagaPress_TestCase {

	public function test_the_most_concrete_reason_for_no_affiliate_wins() {
		$this->assertSame( 'none', Explain::reason( array() ) );
		$this->assertSame( 'coupon', Explain::reason( array( 'coupon_used' => true ) ) );
		$this->assertSame( 'consent', Explain::reason( array( 'consent_missing' => true, 'coupon_used' => true ) ) );
		$this->assertSame( 'expired', Explain::reason( array( 'cookie' => 'expired', 'consent_missing' => true ) ) );
		$this->assertSame( 'inactive', Explain::reason( array( 'cookie' => 'ok', 'cookie_inactive' => true ) ) );
		$this->assertSame( 'inactive', Explain::reason( array( 'cookie' => 'expired', 'coupon_inactive' => true ) ) );
		$this->assertSame( 'own', Explain::reason( array( 'own' => true, 'coupon_inactive' => true ) ) );
		// A visit that was remembered cannot be blamed on consent.
		$this->assertSame( 'none', Explain::reason( array( 'cookie' => 'ok', 'consent_missing' => true ) ) );
		foreach ( array( 'own', 'inactive', 'expired', 'consent', 'coupon', 'none' ) as $code ) {
			$this->assertTrue( '' !== Explain::reason_text( $code ), $code );
		}
		$this->assertSame( '', Explain::reason_text( '' ) );
	}

	private function row( string $type, float $amount, array $more = array() ): array {
		return array_merge( array( 'type' => $type, 'amount' => $amount, 'payout_id' => 0, 'wc_refund_id' => null ), $more );
	}

	public function test_taken_back_from_a_commission() {
		$none = Explain::taken_back( array( $this->row( 'bonus', 5.0 ) ), 'completed' );
		$this->assertSame( 0.0, $none['amount'] );

		$part = Explain::taken_back( array( $this->row( 'partial_refund', -4.0, array( 'wc_refund_id' => 9 ) ) ), 'completed' );
		$this->assertSame( 4.0, $part['amount'] );
		$this->assertContains( 'part of the order', $part['why'] );
		$this->assertSame( 0.0, $part['next'] );

		$paid = Explain::taken_back( array( $this->row( 'clawback', -10.0 ) ), 'refunded' );
		$this->assertSame( 10.0, $paid['next'], 'not yet deducted from a payout' );
		$this->assertSame( 0.0, Explain::taken_back( array( $this->row( 'clawback', -10.0, array( 'payout_id' => 3 ) ) ), 'refunded' )['next'] );
		// Reduced before it was paid, and again afterwards: only the second part is still to come out.
		$both = Explain::taken_back( array( $this->row( 'partial_refund', -1.0, array( 'wc_refund_id' => 1 ) ), $this->row( 'clawback', -0.5, array( 'wc_refund_id' => 2 ) ) ), 'processing' );
		$this->assertSame( 1.5, $both['amount'] );
		$this->assertSame( 0.5, $both['next'] );

		// Given back after the order was paid after all.
		$back = Explain::taken_back( array( $this->row( 'void', -8.0 ), $this->row( 'restore', 8.0 ) ), 'processing' );
		$this->assertSame( 0.0, $back['amount'] );
		$this->assertContains( 'cancelled', Explain::taken_back( array( $this->row( 'void', -8.0 ) ), 'cancelled' )['why'] );
	}

	public function test_the_affiliate_reads_plain_states() {
		$this->assertSame( 'Waiting', Explain::state_text( 'flagged' ) );
		$this->assertSame( 'Ready to be paid', Explain::state_text( 'approved' ) );
		$this->assertSame( 'Being paid', Explain::state_text( 'approved', 4 ) );
		$this->assertSame( 'Cancelled', Explain::state_text( 'void' ) );
	}

	public function test_result_of_the_test_link() {
		$this->assertSame( 'none', Explain::test_result( null, 10 ) );
		$this->assertSame( 'new', Explain::test_result( 3, 10 ) );
		$this->assertSame( 'earlier', Explain::test_result( 600, 10 ) );
		$this->assertSame( 'none', Explain::test_result( 4000, 10 ) );
	}

	public function test_payment_details_are_plain_text_of_500_characters_at_most() {
		$this->assertSame( "IBAN RO49\nJane", Explain::clean_details( "  IBAN RO49\r\nJane <b></b>  " ) );
		$this->assertSame( 500, mb_strlen( Explain::clean_details( str_repeat( 'é', 900 ) ) ) );
		$this->assertSame( '', Explain::clean_details( array( 'x' ) ) );
	}

	public function test_payouts_and_orders_are_named_in_words() {
		$this->assertSame( 'Coupon NADIA10', Explain::medium_label( 'coupon', 'nadia10' ) );
		$this->assertSame( 'Link', Explain::medium_label( 'link' ) );
		foreach ( \PagaPress\Modules\Affiliates\Payouts::METHODS as $method ) {
			$this->assertTrue( $method !== Explain::method_label( $method ) );
			$this->assertTrue( Explain::method_label( $method ) !== Explain::method_label( $method, true ) );
		}
		foreach ( array( 'draft', 'processing', 'partial', 'completed', 'failed' ) as $status ) {
			$this->assertTrue( $status !== Explain::batch_label( $status ) );
		}
		foreach ( array( 'queued', 'sent', 'paid', 'failed', 'returned' ) as $status ) {
			$this->assertTrue( $status !== Explain::payout_label( $status ) );
		}
		$this->assertSame( 'something new', Explain::payout_label( 'something new' ) );
	}

	public function test_batch_status_after_marking_some_payouts_paid() {
		$this->assertSame( 'partial', Explain::batch_status( array( 'paid', 'queued' ) ) );
		$this->assertSame( 'completed', Explain::batch_status( array( 'paid', 'failed' ) ) );
		$this->assertSame( 'failed', Explain::batch_status( array( 'failed' ) ) );
		$this->assertSame( 'processing', Explain::batch_status( array( 'failed', 'queued' ), 'processing' ), 'nobody is paid yet' );
		$this->assertSame( 'draft', Explain::batch_status( array( 'failed', 'sent' ) ) );
		$this->assertSame( 'partial', Explain::batch_status( array( 'failed', 'queued', 'paid' ), 'processing' ) );
	}

	public function test_status_lines() {
		$facts = array( 'active' => 3, 'waiting' => 1, 'late' => false, 'guests' => true, 'blocked' => false, 'test' => '', 'name' => '' );
		$items = Module::status_items( $facts );
		$this->assertCount( 1, $items );
		$this->assertSame( 'on', $items[0][0] );
		$this->assertContains( '3 are active. 1 application is waiting.', $items[0][1] );
		$this->assertContains( 'status=pending', $items[0][2] );

		$items = Module::status_items( array_merge( $facts, array( 'late' => true, 'blocked' => true, 'test' => 'http://example.test/?ref=jane', 'name' => 'Jane' ) ) );
		$this->assertCount( 3, $items );
		$this->assertSame( 'warning', $items[0][0] );
		$this->assertSame( 'warning', $items[1][0] );
		$this->assertSame( 'http://example.test/?ref=jane', $items[2][2] );
	}

	public function test_settings_keep_every_key_and_renewals_survive_without_subscriptions() {
		$module = new Module();
		$keys   = array();
		foreach ( $module->fields() as $field ) {
			if ( ! empty( $field['key'] ) ) {
				$keys[] = $field['key'];
			}
		}
		$renewal = array( 'renewals', 'renewal_rate_type', 'renewal_rate' );
		$missing = array_values( array_diff( array_keys( $module->defaults() ), $keys ) );
		$this->assertSame( $renewal, $missing, 'only the renewal settings leave the form' );
		// Saving the form must not touch them.
		$saved = Settings::sanitize( $module->fields(), array(), $module->defaults() );
		foreach ( $renewal as $key ) {
			$this->assertFalse( array_key_exists( $key, $saved ) );
		}
		$this->assertSame( 'ref', $module->defaults()['param'] );
		$this->assertTrue( count( Fields::sections( $module->fields() ) ) >= 10 );
	}
}
