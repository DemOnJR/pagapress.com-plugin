<?php
/**
 * Conditional display rules for checkout fields. Pure PHP (no WordPress calls).
 *
 * Conditions: [ 'match' => 'all'|'any', 'rules' => [ rule, ... ] ]
 * Rule types:
 *   field         [ field, operator: equals|not_equals|empty|not_empty, value ]
 *   country       [ field (billing_country|shipping_country), operator: in|not_in, value: ['DE','AT'] ]
 *   cart_product  [ operator: contains|not_contains, value: [product/variation ids] ]
 *   cart_category [ operator: contains|not_contains, value: [term ids] ]
 *   subtotal      [ operator: gte|lt, value: float ]
 *
 * Context: [ 'values' => [field => value], 'products' => int[], 'categories' => int[], 'subtotal' => float ]
 * The same logic is mirrored client-side in assets/js/fields/fields.js.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Fields;

defined( 'ABSPATH' ) || exit;

final class RuleEvaluator {

	const TYPES = array( 'field', 'country', 'cart_product', 'cart_category', 'subtotal' );

	const OPERATORS = array(
		'field'         => array( 'equals', 'not_equals', 'empty', 'not_empty' ),
		'country'       => array( 'in', 'not_in' ),
		'cart_product'  => array( 'contains', 'not_contains' ),
		'cart_category' => array( 'contains', 'not_contains' ),
		'subtotal'      => array( 'gte', 'lt' ),
	);

	/** True when there is at least one rule. */
	public static function has_rules( $conditions ): bool {
		return is_array( $conditions ) && ! empty( $conditions['rules'] ) && is_array( $conditions['rules'] );
	}

	/** Whether rules depend only on the cart (not on other form values). */
	public static function cart_only( $conditions ): bool {
		if ( ! self::has_rules( $conditions ) ) {
			return false;
		}
		foreach ( $conditions['rules'] as $rule ) {
			if ( in_array( $rule['type'] ?? '', array( 'field', 'country' ), true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Should the field be shown? No rules = always visible. Unknown rule types are ignored (treated as pass).
	 *
	 * @param array|mixed $conditions Conditions.
	 * @param array       $ctx        Context.
	 */
	public static function visible( $conditions, array $ctx ): bool {
		if ( ! self::has_rules( $conditions ) ) {
			return true;
		}
		$any     = 'any' === ( $conditions['match'] ?? 'all' );
		$results = array();
		foreach ( $conditions['rules'] as $rule ) {
			if ( ! is_array( $rule ) || ! in_array( $rule['type'] ?? '', self::TYPES, true ) ) {
				continue;
			}
			$results[] = self::rule( $rule, $ctx );
		}
		if ( ! $results ) {
			return true;
		}
		return $any ? in_array( true, $results, true ) : ! in_array( false, $results, true );
	}

	public static function rule( array $rule, array $ctx ): bool {
		$values = isset( $ctx['values'] ) && is_array( $ctx['values'] ) ? $ctx['values'] : array();
		$op     = (string) ( $rule['operator'] ?? '' );
		$value  = $rule['value'] ?? '';

		switch ( $rule['type'] ) {
			case 'field':
				$actual = self::scalar( $values[ (string) ( $rule['field'] ?? '' ) ] ?? '' );
				switch ( $op ) {
					case 'empty':
						return '' === $actual;
					case 'not_empty':
						return '' !== $actual;
					case 'not_equals':
						return ! self::equals( $actual, $value );
					case 'equals':
					default:
						return self::equals( $actual, $value );
				}

			case 'country':
				$field   = (string) ( $rule['field'] ?? 'billing_country' );
				$country = strtoupper( self::scalar( $values[ $field ] ?? '' ) );
				$list    = array_map( 'strtoupper', array_map( 'strval', self::to_list( $value ) ) );
				$in      = '' !== $country && in_array( $country, $list, true );
				return 'not_in' === $op ? ! $in : $in;

			case 'cart_product':
			case 'cart_category':
				$have = array_map( 'intval', (array) ( $ctx['cart_product' === $rule['type'] ? 'products' : 'categories'] ?? array() ) );
				$want = array_map( 'intval', self::to_list( $value ) );
				$hit  = (bool) array_intersect( $have, $want );
				return 'not_contains' === $op ? ! $hit : $hit;

			case 'subtotal':
				$subtotal = (float) ( $ctx['subtotal'] ?? 0 );
				$limit    = (float) ( is_numeric( $value ) ? $value : 0 );
				return 'lt' === $op ? $subtotal < $limit : $subtotal >= $limit;
		}
		return true;
	}

	/** Case-insensitive, trimmed comparison. Checkbox "1"/"yes"/"on" all equal "1". */
	private static function equals( string $actual, $expected ): bool {
		$expected = self::scalar( $expected );
		$truthy   = array( '1', 'yes', 'on', 'true' );
		if ( in_array( strtolower( $expected ), $truthy, true ) && in_array( strtolower( $actual ), $truthy, true ) ) {
			return true;
		}
		return strtolower( trim( $actual ) ) === strtolower( trim( $expected ) );
	}

	private static function scalar( $v ): string {
		if ( is_array( $v ) ) {
			$v = implode( ',', array_map( 'strval', $v ) );
		}
		return is_scalar( $v ) ? trim( (string) $v ) : '';
	}

	/** "1, 2 ,3" | [1,2,3] → ['1','2','3'] */
	public static function to_list( $value ): array {
		if ( is_string( $value ) ) {
			$value = explode( ',', $value );
		}
		$out = array();
		foreach ( (array) $value as $v ) {
			if ( is_scalar( $v ) && '' !== trim( (string) $v ) ) {
				$out[] = trim( (string) $v );
			}
		}
		return $out;
	}
}
