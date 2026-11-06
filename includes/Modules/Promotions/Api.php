<?php
/**
 * Public API for other modules and third parties.
 *
 *     // During a WooCommerce totals pass (e.g. on `woocommerce_cart_calculate_fees`):
 *     if ( ! \PagaPress\Modules\Promotions\Api::virtual_discount( 'my-reward', 'Reward: 10% off', 10.0, 'fixed' ) ) {
 *         $cart->add_fee( ... ); // Promotions disabled: your own fallback.
 *     }
 *
 * A registered discount becomes a PagaPress-managed virtual coupon (`pagapress-{id}`, no coupon post) labelled `$label`.
 * Call it on EVERY totals pass while the discount should apply; when a pass no longer registers it, the coupon is
 * removed. Changes are applied with one extra totals pass, so the order, emails, REST and analytics carry a normal
 * coupon discount line (never a negative fee), and VAT is spread over the lines by WooCommerce.
 *
 * No WordPress calls here (testable); the WooCommerce side lives in VirtualCoupons.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Promotions;

defined( 'ABSPATH' ) || exit;

final class Api {

	const PREFIX = 'pagapress-';

	/** @var bool Set by the promotions module on boot. */
	private static $enabled = false;

	/** @var array<string,array{id:string,label:string,amount:float,type:string}> Registered in the current pass. */
	private static $pass = array();

	/** @var bool */
	private static $pass_open = false;

	public static function enable( bool $on ): void {
		self::$enabled = $on;
		if ( ! $on ) {
			self::$pass = array();
		}
	}

	/** True when the promotions module is active and WooCommerce coupons are enabled. */
	public static function active(): bool {
		return self::$enabled && ( ! function_exists( 'wc_coupons_enabled' ) || wc_coupons_enabled() );
	}

	/**
	 * Register a virtual discount for the current totals pass.
	 *
	 * @param string $id     Stable id, e.g. 'sidecart-reward' (a-z, 0-9, -, _).
	 * @param string $label  Customer-facing label shown instead of the code.
	 * @param float  $amount Money (type 'fixed', in the store's price-entry tax mode) or percent (type 'percent').
	 * @param string $type   'fixed' | 'percent'.
	 * @return bool False when promotions are unavailable: the caller must use its own fallback.
	 */
	public static function virtual_discount( string $id, string $label, float $amount, string $type = 'fixed' ): bool {
		if ( ! self::active() ) {
			return false;
		}
		$id = self::sanitize_id( $id );
		if ( '' === $id ) {
			return false;
		}
		$type = 'percent' === $type ? 'percent' : 'fixed';
		if ( $amount <= 0 ) {
			return true; // Nothing to apply, but handled (no fallback fee).
		}
		self::$pass[ $id ] = array(
			'id'     => $id,
			'label'  => '' !== trim( $label ) ? trim( $label ) : $id,
			'amount' => 'percent' === $type ? min( 100.0, round( $amount, 4 ) ) : round( $amount, 4 ),
			'type'   => $type,
		);
		return true;
	}

	/** Coupon code for an API id. */
	public static function code( string $id ): string {
		return self::PREFIX . self::sanitize_id( $id );
	}

	/** Coupon code for a promotion rule. */
	public static function rule_code( int $rule_id ): string {
		return self::PREFIX . 'promo-' . $rule_id;
	}

	public static function is_pagapress_code( string $code ): bool {
		return 0 === strpos( strtolower( $code ), self::PREFIX );
	}

	public static function sanitize_id( string $id ): string {
		return substr( (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $id ) ), 0, 40 );
	}

	/* ---------- pass bookkeeping (used by VirtualCoupons) ---------- */

	/** @internal Start of a totals pass. */
	public static function open_pass(): void {
		self::$pass      = array();
		self::$pass_open = true;
	}

	/** @internal End of a totals pass: what was registered. */
	public static function close_pass(): array {
		self::$pass_open = false;
		return self::$pass;
	}

	/** @internal */
	public static function registered(): array {
		return self::$pass;
	}
}
