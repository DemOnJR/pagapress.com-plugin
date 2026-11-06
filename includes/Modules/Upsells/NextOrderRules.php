<?php
/**
 * Pure next-order coupon logic: eligibility, coupon properties, code format, revoke decision.
 *
 * No WordPress calls. Unit-tested in tests/unit/UpsellsNextOrderTest.php.
 *
 * Order context shape (built by NextOrderCoupon::context()):
 *   ['status'=>string, 'total'=>float, 'email'=>string, 'already_issued'=>bool,
 *    'is_upsell_child'=>bool, 'used_next_coupon'=>bool]
 * Settings shape (see normalize_settings()).
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Upsells;

defined( 'ABSPATH' ) || exit;

final class NextOrderRules {

	const TYPES = array( 'percent', 'fixed_cart', 'free_shipping' );

	/** Statuses that can never issue a coupon, whatever the settings say. */
	const NEVER_ISSUE = array( 'cancelled', 'failed', 'refunded', 'pending', 'checkout-draft', 'draft', 'trash' );

	/** Statuses that revoke an unused coupon of the source order. */
	const REVOKE_ON = array( 'cancelled', 'refunded', 'failed' );

	/** Normalise raw module options (nc_* keys) into a settings array. */
	public static function normalize_settings( array $o ): array {
		$type = (string) ( $o['nc_type'] ?? 'percent' );
		$type = in_array( $type, self::TYPES, true ) ? $type : 'percent';
		$amt  = is_numeric( $o['nc_amount'] ?? null ) ? max( 0.0, (float) $o['nc_amount'] ) : 0.0;
		if ( 'percent' === $type ) {
			$amt = min( 100.0, $amt );
		}
		$statuses = array();
		foreach ( (array) ( $o['nc_statuses'] ?? array() ) as $s ) {
			$s = self::status( (string) $s );
			if ( '' !== $s && ! in_array( $s, self::NEVER_ISSUE, true ) ) {
				$statuses[] = $s;
			}
		}
		return array(
			'enabled'         => ! empty( $o['nc_enabled'] ),
			'type'            => $type,
			'amount'          => $amt,
			'expiry_days'     => max( 0, (int) ( $o['nc_expiry_days'] ?? 0 ) ),
			'min_spend'       => max( 0.0, (float) ( $o['nc_min_spend'] ?? 0 ) ),
			'min_order_total' => max( 0.0, (float) ( $o['nc_min_order_total'] ?? 0 ) ),
			'exclude_sale'    => ! empty( $o['nc_exclude_sale'] ),
			'individual_use'  => ! empty( $o['nc_individual_use'] ),
			'statuses'        => array_values( array_unique( $statuses ) ),
			'skip_redeemed'   => ! empty( $o['nc_skip_redeemed'] ),
			'prefix'          => self::prefix( (string) ( $o['nc_prefix'] ?? '' ) ),
		);
	}

	/** Status without the wc- prefix. */
	public static function status( string $status ): string {
		return (string) preg_replace( '/^wc-/', '', strtolower( trim( $status ) ) );
	}

	/**
	 * Why no coupon may be issued for this order ('' = issue it).
	 *
	 * @return string ''|disabled|already_issued|status|upsell_child|used_next_coupon|no_email|min_total|no_value
	 */
	public static function block_reason( array $ctx, array $settings ): string {
		if ( empty( $settings['enabled'] ) ) {
			return 'disabled';
		}
		if ( ! empty( $ctx['already_issued'] ) ) {
			return 'already_issued';
		}
		$status = self::status( (string) ( $ctx['status'] ?? '' ) );
		if ( in_array( $status, self::NEVER_ISSUE, true ) || ! in_array( $status, (array) ( $settings['statuses'] ?? array() ), true ) ) {
			return 'status';
		}
		if ( ! empty( $ctx['is_upsell_child'] ) ) {
			return 'upsell_child';
		}
		if ( ! empty( $settings['skip_redeemed'] ) && ! empty( $ctx['used_next_coupon'] ) ) {
			return 'used_next_coupon';
		}
		$email = trim( (string) ( $ctx['email'] ?? '' ) );
		if ( '' === $email || false === strpos( $email, '@' ) ) {
			return 'no_email';
		}
		if ( (float) ( $settings['min_order_total'] ?? 0 ) > 0 && (float) ( $ctx['total'] ?? 0 ) < (float) $settings['min_order_total'] ) {
			return 'min_total';
		}
		if ( 'free_shipping' !== ( $settings['type'] ?? '' ) && (float) ( $settings['amount'] ?? 0 ) <= 0 ) {
			return 'no_value';
		}
		return '';
	}

	/**
	 * Properties for the WC_Coupon (setter name without "set_" => value).
	 *
	 * @param array  $settings Normalised settings.
	 * @param string $email    Billing email the coupon is locked to.
	 * @param int    $now      Unix time.
	 */
	public static function coupon_props( array $settings, string $email, int $now ): array {
		$free = 'free_shipping' === $settings['type'];
		$days = (int) $settings['expiry_days'];
		return array(
			'discount_type'        => $free ? 'fixed_cart' : $settings['type'],
			'amount'               => $free ? 0.0 : (float) $settings['amount'],
			'free_shipping'        => $free,
			'date_expires'         => $days > 0 ? self::end_of_day( $now + $days * 86400 ) : null,
			'minimum_amount'       => (float) $settings['min_spend'] > 0 ? (float) $settings['min_spend'] : '',
			'exclude_sale_items'   => (bool) $settings['exclude_sale'],
			'individual_use'       => (bool) $settings['individual_use'],
			'usage_limit'          => 1,
			'usage_limit_per_user' => 1,
			'email_restrictions'   => array( strtolower( trim( $email ) ) ),
		);
	}

	/** Expire at the end of the (UTC) day so "valid for 30 days" is never cut short by hours. */
	public static function end_of_day( int $ts ): int {
		return (int) ( floor( $ts / 86400 ) * 86400 + 86399 );
	}

	/** Uppercase alphanumeric prefix, max 12 chars. */
	public static function prefix( string $prefix ): string {
		return substr( strtoupper( (string) preg_replace( '/[^A-Za-z0-9]/', '', $prefix ) ), 0, 12 );
	}

	/**
	 * Coupon code from a prefix and random material: PREFIX-XXXXXXXX (no ambiguous 0/O/1/I).
	 *
	 * @param string $prefix Prefix (normalised here).
	 * @param string $random Random string (e.g. wp_generate_password output or hex).
	 */
	public static function code( string $prefix, string $random ): string {
		$alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
		$body     = '';
		$bytes    = array_values( unpack( 'C*', hash( 'sha256', $random, true ) ) );
		for ( $i = 0; $i < 8; $i++ ) {
			$body .= $alphabet[ $bytes[ $i ] % strlen( $alphabet ) ];
		}
		$prefix = self::prefix( $prefix );
		return ( '' !== $prefix ? $prefix . '-' : '' ) . $body;
	}

	/** Revoke (trash) the coupon when the source order is cancelled/refunded/failed and the coupon is unused. */
	public static function should_revoke( string $new_status, int $usage_count, string $coupon_state ): bool {
		return 'issued' === $coupon_state && 0 === $usage_count && in_array( self::status( $new_status ), self::REVOKE_ON, true );
	}

	/**
	 * Human summary parts for display: ['kind'=>percent|fixed|free_shipping, 'amount'=>float, 'min_spend'=>float].
	 */
	public static function summary( array $settings ): array {
		$kind = 'free_shipping' === $settings['type'] ? 'free_shipping' : ( 'percent' === $settings['type'] ? 'percent' : 'fixed' );
		return array(
			'kind'      => $kind,
			'amount'    => (float) $settings['amount'],
			'min_spend' => (float) $settings['min_spend'],
		);
	}
}
