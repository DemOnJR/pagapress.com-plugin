<?php
/**
 * Translates PagaPress display rules into the JSON Schema that WooCommerce's Checkout block evaluates
 * for additional checkout fields (`hidden` and `required`), so a field's rules work there too. Pure.
 *
 * WooCommerce checks the schema against a document with `cart`, `checkout` and `customer` data, in the browser
 * while the shopper types and again on the server. What the document cannot express is reported as unsupported
 * (null), and the caller keeps the field always visible and optional, as before.
 *
 * Differences from the classic checkout, by WooCommerce's design:
 * - `subtotal` rules compare the order total (after discounts, with shipping and tax), the only amount in the document.
 * - `cart_category` rules are unsupported: the document lists product ids, not categories.
 * - `field` "equals" matches the value as typed, in lower case, in upper case or capitalised (the classic check ignores case).
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Fields;

defined( 'ABSPATH' ) || exit;

final class BlockSchema {

	/** Core address parts that exist in the document under customer.billing_address / shipping_address. */
	const ADDRESS_PARTS = array( 'first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country', 'phone' );

	/** Section => location of a custom field on the block. */
	const LOCATIONS = array(
		'billing'  => 'contact',
		'shipping' => 'address',
		'order'    => 'order',
	);

	/** Values WooCommerce may hold for a ticked checkbox. */
	const TRUTHY = array( true, 1, '1', 'true', 'yes', 'on' );

	/** A schema that never matches the document. */
	public static function never(): array {
		return array( 'not' => array( 'type' => 'object' ) );
	}

	/**
	 * Schema that matches when the field should be SHOWN, or null when a rule cannot be expressed.
	 *
	 * @param mixed $conditions [match, rules] as stored by FieldConfig.
	 * @param array $ctx        decimals (int, currency decimals), custom (key => [section, type]), ns (field id namespace).
	 */
	public static function visible( $conditions, array $ctx ): ?array {
		if ( ! RuleEvaluator::has_rules( $conditions ) ) {
			return null;
		}
		$parts = array();
		foreach ( $conditions['rules'] as $rule ) {
			if ( ! is_array( $rule ) || ! in_array( $rule['type'] ?? '', RuleEvaluator::TYPES, true ) ) {
				continue; // Unknown rules pass, as in RuleEvaluator.
			}
			$schema = self::rule( $rule, $ctx );
			if ( null === $schema ) {
				return null;
			}
			$parts[] = $schema;
		}
		if ( ! $parts ) {
			return null;
		}
		if ( 1 === count( $parts ) ) {
			return $parts[0];
		}
		return array( ( 'any' === ( $conditions['match'] ?? 'all' ) ? 'anyOf' : 'allOf' ) => $parts );
	}

	/**
	 * The `hidden` and `required` options for a field with rules, or null when the rules are unsupported.
	 *
	 * @return array{hidden:array,required:array|bool}|null
	 */
	public static function options( $conditions, bool $required, array $ctx ): ?array {
		$visible = self::visible( $conditions, $ctx );
		if ( null === $visible ) {
			return null;
		}
		return array(
			'hidden'   => array( 'type' => 'object', 'not' => $visible ),
			// Required only while it is shown.
			'required' => $required ? array_merge( array( 'type' => 'object' ), self::wrap( $visible ) ) : false,
		);
	}

	/** A schema usable next to a `type` key (allOf/anyOf/not/properties stay as they are). */
	private static function wrap( array $schema ): array {
		return isset( $schema['type'] ) ? array( 'allOf' => array( $schema ) ) : $schema;
	}

	/** One rule as a schema that matches when the rule passes, or null when unsupported. */
	public static function rule( array $rule, array $ctx ): ?array {
		$op    = (string) ( $rule['operator'] ?? '' );
		$value = $rule['value'] ?? '';
		switch ( $rule['type'] ?? '' ) {
			case 'country':
				$address = 'shipping_country' === ( $rule['field'] ?? '' ) ? 'shipping_address' : 'billing_address';
				$list    = array_values( array_unique( array_map( 'strtoupper', RuleEvaluator::to_list( $value ) ) ) );
				$in      = $list ? self::nest( array( 'customer', $address, 'country' ), array( 'enum' => $list ), true ) : self::never();
				return 'not_in' === $op ? array( 'not' => $in ) : $in;

			case 'cart_product':
				$ids = array_values( array_unique( array_filter( array_map( 'intval', RuleEvaluator::to_list( $value ) ) ) ) );
				$has = $ids ? self::nest( array( 'cart', 'items' ), array( 'type' => 'array', 'contains' => array( 'enum' => $ids ) ), true ) : self::never();
				return 'not_contains' === $op ? array( 'not' => $has ) : $has;

			case 'subtotal':
				$minor = (int) round( (float) ( is_numeric( $value ) ? $value : 0 ) * pow( 10, max( 0, (int) ( $ctx['decimals'] ?? 2 ) ) ) );
				$leaf  = 'lt' === $op ? array( 'exclusiveMaximum' => $minor ) : array( 'minimum' => $minor );
				return self::nest( array( 'cart', 'totals', 'total_price' ), $leaf, true );

			case 'field':
				$path = self::field_path( (string) ( $rule['field'] ?? '' ), $ctx );
				if ( null === $path ) {
					return null;
				}
				if ( 'empty' === $op || 'not_empty' === $op ) {
					// A value that is not there at all is empty too, so the path is not required.
					$empty = self::nest( $path, array( 'enum' => array( '', null, false ) ), false );
					return 'empty' === $op ? $empty : array( 'not' => $empty );
				}
				$expected = is_scalar( $value ) ? trim( (string) $value ) : '';
				$type     = (string) ( $ctx['custom'][ (string) $rule['field'] ]['type'] ?? '' );
				if ( 'checkbox' === $type && in_array( strtolower( $expected ), array( '1', 'yes', 'on', 'true' ), true ) ) {
					$enum = self::TRUTHY;
				} else {
					$lower = strtolower( $expected );
					$enum  = array_values( array_unique( array( $expected, $lower, strtoupper( $expected ), ucfirst( $lower ) ) ) );
				}
				$equals = self::nest( $path, array( 'enum' => $enum ), true );
				return 'not_equals' === $op ? array( 'not' => $equals ) : $equals;
		}
		return null; // cart_category and anything new.
	}

	/**
	 * Where a checkout field's value lives in the document, or null when it is not there.
	 *
	 * @return string[]|null
	 */
	public static function field_path( string $field, array $ctx ): ?array {
		if ( isset( $ctx['custom'][ $field ] ) ) {
			$id       = ( $ctx['ns'] ?? 'pagapress' ) . '/' . $field;
			$location = self::LOCATIONS[ $ctx['custom'][ $field ]['section'] ?? '' ] ?? '';
			if ( 'order' === $location ) {
				return array( 'checkout', 'additional_fields', $id );
			}
			if ( 'contact' === $location ) {
				return array( 'customer', 'additional_fields', $id );
			}
			return 'address' === $location ? array( 'customer', 'shipping_address', $id ) : null;
		}
		if ( 'billing_email' === $field ) {
			return array( 'customer', 'billing_address', 'email' );
		}
		if ( 'payment_method' === $field ) {
			return array( 'checkout', 'payment_method' );
		}
		if ( 'order_comments' === $field ) {
			return array( 'checkout', 'customer_note' );
		}
		if ( preg_match( '/^(billing|shipping)_(.+)$/', $field, $m ) && in_array( $m[2], self::ADDRESS_PARTS, true ) ) {
			return array( 'customer', $m[1] . '_address', $m[2] );
		}
		return null;
	}

	/**
	 * Nested object schema for a path in the document.
	 *
	 * @param string[] $path   Keys from the document root to the value.
	 * @param array    $leaf   Schema for the value.
	 * @param bool     $strict The value must be present (a missing value does not match).
	 */
	public static function nest( array $path, array $leaf, bool $strict ): array {
		$schema = $leaf;
		foreach ( array_reverse( $path ) as $key ) {
			$level = array(
				'type'       => 'object',
				'properties' => array( $key => $schema ),
			);
			if ( $strict ) {
				$level['required'] = array( $key );
			}
			$schema = $level;
		}
		return $schema;
	}

	/**
	 * Labels of the fields whose rules cannot run on the Checkout block (they stay visible and optional there).
	 *
	 * @param array $entries Custom entries by key.
	 * @return string[]
	 */
	public static function unsupported( array $entries, array $ctx ): array {
		$out = array();
		foreach ( $entries as $key => $e ) {
			if ( RuleEvaluator::has_rules( $e['conditions'] ?? null ) && null === self::visible( $e['conditions'], $ctx ) ) {
				$out[] = '' !== (string) ( $e['label'] ?? '' ) ? (string) $e['label'] : (string) $key;
			}
		}
		return $out;
	}

	/** Context for the translator from the custom entries. */
	public static function context( array $entries, int $decimals, string $ns ): array {
		$custom = array();
		foreach ( $entries as $key => $e ) {
			$custom[ (string) $key ] = array(
				'section' => (string) ( $e['section'] ?? '' ),
				'type'    => (string) ( $e['type'] ?? 'text' ),
			);
		}
		return array(
			'decimals' => $decimals,
			'custom'   => $custom,
			'ns'       => $ns,
		);
	}
}
