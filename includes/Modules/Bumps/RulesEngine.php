<?php
/**
 * Pure rules engine for order bumps. No WordPress / WooCommerce calls: the caller injects a context array.
 *
 * Rules = list of groups. Groups are OR-ed; conditions inside a group are AND-ed.
 *   [ [ 'conditions' => [ ['type' => 'subtotal_gte', 'value' => 50], ... ] ], ... ]
 *
 * Context (see normalize_context()):
 *   product_ids  int[]    products AND variations in the cart (bump/gift lines excluded by the caller)
 *   category_ids int[]    category ids (incl. ancestors) of those products
 *   subtotal     float    cart subtotal as displayed (bump/gift lines excluded)
 *   item_count   int      sum of quantities
 *   logged_in    bool
 *   roles        string[]
 *   country      string   billing country (ISO 3166-1 alpha-2)
 *   coupons      string[] applied coupon codes
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Bumps;

defined( 'ABSPATH' ) || exit;

final class RulesEngine {

	/** Tolerance for money comparisons (fixes "equal to" failing on float rounding). */
	const EPSILON = 0.005;

	/** Condition type => value kind. */
	const TYPES = array(
		'product_in_cart'      => 'products',   // ALL listed products are in the cart.
		'any_product_in_cart'  => 'products',   // ANY listed product is in the cart.
		'category_in_cart'     => 'categories', // ANY product of ANY listed category is in the cart.
		'subtotal_gte'         => 'number',
		'subtotal_lte'         => 'number',
		'item_count_gte'       => 'number',
		'logged_in'            => 'bool',       // value true = must be logged in, false = must be a guest.
		'user_role'            => 'roles',      // ANY role matches.
		'billing_country_in'   => 'countries',
		'billing_country_not_in' => 'countries',
		'coupon_applied'       => 'coupons',    // ANY listed coupon applied; empty list = any coupon at all.
	);

	/** Max groups / conditions kept by sanitize(). */
	const MAX_GROUPS     = 10;
	const MAX_CONDITIONS = 20;

	/**
	 * Fill missing context keys with safe defaults and normalize types.
	 *
	 * @param array $context Raw context.
	 * @return array
	 */
	public static function normalize_context( array $context ): array {
		$ints = static function ( $v ) {
			return array_values( array_unique( array_filter( array_map( 'intval', (array) $v ) ) ) );
		};
		return array(
			'product_ids'  => $ints( $context['product_ids'] ?? array() ),
			'category_ids' => $ints( $context['category_ids'] ?? array() ),
			'subtotal'     => (float) ( $context['subtotal'] ?? 0 ),
			'item_count'   => (int) ( $context['item_count'] ?? 0 ),
			'logged_in'    => ! empty( $context['logged_in'] ),
			'roles'        => array_values( array_map( 'strval', (array) ( $context['roles'] ?? array() ) ) ),
			'country'      => strtoupper( (string) ( $context['country'] ?? '' ) ),
			'coupons'      => array_values( array_map( array( __CLASS__, 'lower' ), (array) ( $context['coupons'] ?? array() ) ) ),
		);
	}

	/**
	 * Do the rule groups match the context? No groups (or only empty groups) = always matches.
	 *
	 * @param array $groups  Rule groups.
	 * @param array $context Context.
	 */
	public function matches( array $groups, array $context ): bool {
		$context  = self::normalize_context( $context );
		$has_rule = false;
		foreach ( $groups as $group ) {
			$conditions = is_array( $group ) && isset( $group['conditions'] ) && is_array( $group['conditions'] ) ? $group['conditions'] : array();
			if ( ! $conditions ) {
				continue;
			}
			$has_rule = true;
			if ( $this->group_matches( $conditions, $context ) ) {
				return true;
			}
		}
		return ! $has_rule;
	}

	/**
	 * All conditions (AND).
	 *
	 * @param array $conditions Conditions.
	 * @param array $context    Normalized context.
	 */
	public function group_matches( array $conditions, array $context ): bool {
		foreach ( $conditions as $condition ) {
			if ( ! is_array( $condition ) || ! $this->condition_matches( $condition, $context ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * One condition. Unknown types fail closed (never show a bump on a rule we do not understand).
	 *
	 * @param array $c       Condition.
	 * @param array $context Normalized context.
	 */
	public function condition_matches( array $c, array $context ): bool {
		$type  = (string) ( $c['type'] ?? '' );
		$value = $c['value'] ?? null;
		switch ( $type ) {
			case 'product_in_cart':
				$ids = self::ints( $value );
				return $ids && ! array_diff( $ids, $context['product_ids'] );
			case 'any_product_in_cart':
				return (bool) array_intersect( self::ints( $value ), $context['product_ids'] );
			case 'category_in_cart':
				return (bool) array_intersect( self::ints( $value ), $context['category_ids'] );
			case 'subtotal_gte':
				return is_numeric( $value ) && $context['subtotal'] + self::EPSILON >= (float) $value;
			case 'subtotal_lte':
				return is_numeric( $value ) && $context['subtotal'] - self::EPSILON <= (float) $value;
			case 'item_count_gte':
				return is_numeric( $value ) && $context['item_count'] >= (int) $value;
			case 'logged_in':
				return self::bool( $value ) === $context['logged_in'];
			case 'user_role':
				return (bool) array_intersect( array_map( 'strval', (array) $value ), $context['roles'] );
			case 'billing_country_in':
				return '' !== $context['country'] && in_array( $context['country'], self::countries( $value ), true );
			case 'billing_country_not_in':
				return ! in_array( $context['country'], self::countries( $value ), true );
			case 'coupon_applied':
				$codes = array_filter( array_map( array( __CLASS__, 'lower' ), (array) $value ) );
				return $codes ? (bool) array_intersect( $codes, $context['coupons'] ) : ! empty( $context['coupons'] );
		}
		return false;
	}

	/**
	 * "Product not already in cart" check.
	 *
	 * @param int[] $offer_ids Offer product id (+ parent id for a variation).
	 * @param array $context   Context (bump lines must be excluded by the caller).
	 */
	public function offer_not_in_cart( array $offer_ids, array $context ): bool {
		$context = self::normalize_context( $context );
		return ! array_intersect( self::ints( $offer_ids ), $context['product_ids'] );
	}

	/**
	 * Sanitize rule groups coming from the admin form (JSON-decoded).
	 *
	 * @param mixed $groups Raw groups.
	 * @return array
	 */
	public static function sanitize( $groups ): array {
		$out = array();
		foreach ( array_slice( is_array( $groups ) ? $groups : array(), 0, self::MAX_GROUPS ) as $group ) {
			$conditions = is_array( $group ) && isset( $group['conditions'] ) && is_array( $group['conditions'] ) ? $group['conditions'] : array();
			$clean      = array();
			foreach ( array_slice( $conditions, 0, self::MAX_CONDITIONS ) as $c ) {
				$type = is_array( $c ) && isset( $c['type'] ) ? (string) $c['type'] : '';
				if ( ! isset( self::TYPES[ $type ] ) ) {
					continue;
				}
				$value = self::sanitize_value( self::TYPES[ $type ], $c['value'] ?? null );
				if ( null === $value ) {
					continue;
				}
				$clean[] = array(
					'type'  => $type,
					'value' => $value,
				);
			}
			if ( $clean ) {
				$out[] = array( 'conditions' => $clean );
			}
		}
		return $out;
	}

	/**
	 * @param string $kind  Value kind.
	 * @param mixed  $value Raw.
	 * @return mixed|null null = drop condition.
	 */
	private static function sanitize_value( string $kind, $value ) {
		switch ( $kind ) {
			case 'products':
			case 'categories':
				$ids = self::ints( is_string( $value ) ? explode( ',', $value ) : $value );
				return $ids ? $ids : null;
			case 'number':
				return is_numeric( $value ) && (float) $value >= 0 ? (float) $value : null;
			case 'bool':
				return self::bool( $value );
			case 'roles':
				$roles = array_values( array_filter( array_map( 'sanitize_key', (array) ( is_string( $value ) ? explode( ',', $value ) : $value ) ) ) );
				return $roles ? $roles : null;
			case 'countries':
				$list = self::countries( $value );
				return $list ? $list : null;
			case 'coupons':
				return array_values( array_filter( array_map( array( __CLASS__, 'lower' ), (array) ( is_string( $value ) ? explode( ',', $value ) : $value ) ) ) );
		}
		return null;
	}

	/** @param mixed $v */
	private static function ints( $v ): array {
		if ( is_string( $v ) ) {
			$v = explode( ',', $v );
		}
		return array_values( array_unique( array_filter( array_map( 'intval', (array) $v ), static function ( $n ) {
			return $n > 0;
		} ) ) );
	}

	/** @param mixed $v */
	private static function countries( $v ): array {
		if ( is_string( $v ) ) {
			$v = explode( ',', $v );
		}
		$out = array();
		foreach ( (array) $v as $code ) {
			$code = strtoupper( trim( (string) $code ) );
			if ( preg_match( '/^[A-Z]{2}$/', $code ) ) {
				$out[] = $code;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/** @param mixed $v */
	private static function bool( $v ): bool {
		if ( is_string( $v ) ) {
			return in_array( strtolower( trim( $v ) ), array( '1', 'true', 'yes', 'on' ), true );
		}
		return (bool) $v;
	}

	/** @param mixed $s */
	private static function lower( $s ): string {
		return strtolower( trim( (string) $s ) );
	}
}
