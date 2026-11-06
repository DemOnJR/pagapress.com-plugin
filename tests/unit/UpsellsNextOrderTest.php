<?php

use PagaPress\Modules\Upsells\NextOrderRules;

class UpsellsNextOrderTest extends PagaPress_TestCase {

	private function settings( array $over = array() ) {
		return NextOrderRules::normalize_settings(
			array_merge(
				array(
					'nc_enabled'         => true,
					'nc_type'            => 'percent',
					'nc_amount'          => 10,
					'nc_expiry_days'     => 30,
					'nc_min_spend'       => 0,
					'nc_min_order_total' => 0,
					'nc_exclude_sale'    => false,
					'nc_individual_use'  => true,
					'nc_statuses'        => array( 'processing', 'wc-completed' ),
					'nc_skip_redeemed'   => true,
					'nc_prefix'          => 'thanks!',
				),
				$over
			)
		);
	}

	private function ctx( array $over = array() ) {
		return array_merge(
			array(
				'status'           => 'processing',
				'total'            => 50.0,
				'email'            => 'jo@example.com',
				'already_issued'   => false,
				'is_upsell_child'  => false,
				'used_next_coupon' => false,
			),
			$over
		);
	}

	public function test_normalize_settings() {
		$s = $this->settings( array( 'nc_statuses' => array( 'processing', 'cancelled', 'wc-refunded', 'failed', 'on-hold', 'pending' ) ) );
		$this->assertSame( array( 'processing', 'on-hold' ), $s['statuses'], 'never-issue statuses are dropped' );
		$this->assertSame( 'THANKS', $s['prefix'] );
		$this->assertSame( 100.0, $this->settings( array( 'nc_amount' => 150 ) )['amount'] );
		$this->assertSame( 150.0, $this->settings( array( 'nc_type' => 'fixed_cart', 'nc_amount' => 150 ) )['amount'] );
		$this->assertSame( 'percent', $this->settings( array( 'nc_type' => 'bogus' ) )['type'] );
		$this->assertSame( 0.0, $this->settings( array( 'nc_amount' => '-3' ) )['amount'] );
	}

	public function test_block_reasons() {
		$s = $this->settings();
		$this->assertSame( '', NextOrderRules::block_reason( $this->ctx(), $s ) );
		$this->assertSame( '', NextOrderRules::block_reason( $this->ctx( array( 'status' => 'wc-completed' ) ), $s ) );
		$this->assertSame( 'disabled', NextOrderRules::block_reason( $this->ctx(), $this->settings( array( 'nc_enabled' => false ) ) ) );
		$this->assertSame( 'already_issued', NextOrderRules::block_reason( $this->ctx( array( 'already_issued' => true ) ), $s ) );
		foreach ( array( 'cancelled', 'failed', 'refunded', 'pending', 'on-hold' ) as $st ) {
			$this->assertSame( 'status', NextOrderRules::block_reason( $this->ctx( array( 'status' => $st ) ), $s ), $st );
		}
		// Even when misconfigured to include them, cancelled/refunded never issue.
		$bad             = $s;
		$bad['statuses'] = array( 'cancelled', 'refunded' );
		$this->assertSame( 'status', NextOrderRules::block_reason( $this->ctx( array( 'status' => 'cancelled' ) ), $bad ) );
		$this->assertSame( 'upsell_child', NextOrderRules::block_reason( $this->ctx( array( 'is_upsell_child' => true ) ), $s ) );
		$this->assertSame( 'used_next_coupon', NextOrderRules::block_reason( $this->ctx( array( 'used_next_coupon' => true ) ), $s ) );
		$this->assertSame( '', NextOrderRules::block_reason( $this->ctx( array( 'used_next_coupon' => true ) ), $this->settings( array( 'nc_skip_redeemed' => false ) ) ) );
		$this->assertSame( 'no_email', NextOrderRules::block_reason( $this->ctx( array( 'email' => '' ) ), $s ) );
		$min = $this->settings( array( 'nc_min_order_total' => 50.01 ) );
		$this->assertSame( 'min_total', NextOrderRules::block_reason( $this->ctx(), $min ) );
		$this->assertSame( '', NextOrderRules::block_reason( $this->ctx( array( 'total' => 50.01 ) ), $min ) );
		$this->assertSame( 'no_value', NextOrderRules::block_reason( $this->ctx(), $this->settings( array( 'nc_amount' => 0 ) ) ) );
		$this->assertSame( '', NextOrderRules::block_reason( $this->ctx(), $this->settings( array( 'nc_amount' => 0, 'nc_type' => 'free_shipping' ) ) ) );
	}

	public function test_coupon_props() {
		$now = 1700000000;
		$p   = NextOrderRules::coupon_props( $this->settings( array( 'nc_min_spend' => 40, 'nc_exclude_sale' => true ) ), ' Jo@Example.com ', $now );
		$this->assertSame( 'percent', $p['discount_type'] );
		$this->assertSame( 10.0, $p['amount'] );
		$this->assertFalse( $p['free_shipping'] );
		$this->assertSame( 1, $p['usage_limit'] );
		$this->assertSame( 1, $p['usage_limit_per_user'] );
		$this->assertSame( array( 'jo@example.com' ), $p['email_restrictions'] );
		$this->assertSame( 40.0, $p['minimum_amount'] );
		$this->assertTrue( $p['exclude_sale_items'] );
		$this->assertTrue( $p['individual_use'] );
		$this->assertTrue( $p['date_expires'] >= $now + 30 * 86400 && $p['date_expires'] < $now + 31 * 86400 );
		$this->assertSame( 86399, $p['date_expires'] % 86400 );

		$f = NextOrderRules::coupon_props( $this->settings( array( 'nc_type' => 'free_shipping', 'nc_expiry_days' => 0 ) ), 'a@b.co', $now );
		$this->assertSame( 'fixed_cart', $f['discount_type'] );
		$this->assertSame( 0.0, $f['amount'] );
		$this->assertTrue( $f['free_shipping'] );
		$this->assertSame( null, $f['date_expires'] );
		$this->assertSame( '', $f['minimum_amount'] );
	}

	public function test_code() {
		$a = NextOrderRules::code( 'thx', 'random-1' );
		$this->assertSame( 1, preg_match( '/^THX-[A-HJ-NP-Z2-9]{8}$/', $a ), $a );
		$this->assertSame( $a, NextOrderRules::code( 'THX', 'random-1' ), 'deterministic for the same input' );
		$this->assertFalse( $a === NextOrderRules::code( 'THX', 'random-2' ) );
		$this->assertSame( 1, preg_match( '/^[A-HJ-NP-Z2-9]{8}$/', NextOrderRules::code( '', 'x' ) ) );
	}

	public function test_should_revoke() {
		$this->assertTrue( NextOrderRules::should_revoke( 'cancelled', 0, 'issued' ) );
		$this->assertTrue( NextOrderRules::should_revoke( 'wc-refunded', 0, 'issued' ) );
		$this->assertFalse( NextOrderRules::should_revoke( 'cancelled', 1, 'issued' ), 'already used' );
		$this->assertFalse( NextOrderRules::should_revoke( 'cancelled', 0, 'revoked' ), 'already revoked' );
		$this->assertFalse( NextOrderRules::should_revoke( 'completed', 0, 'issued' ) );
	}
}
