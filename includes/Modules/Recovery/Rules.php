<?php
/**
 * Sequence eligibility rules (pure, no WordPress calls).
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Recovery;

defined( 'ABSPATH' ) || exit;

final class Rules {

	/**
	 * Decide whether an abandoned cart may enter the sequence.
	 *
	 * @param array $cart {
	 *   @type float $total
	 *   @type int[] $product_ids  Product + variation + parent ids in the cart.
	 *   @type int[] $category_ids Category ids of the cart's products.
	 *   @type string[] $roles     Roles of the cart's user (empty for guests).
	 *   @type bool  $has_contact  Email or phone known.
	 * }
	 * @param array $cfg min_total, exclude_roles, exclude_products, exclude_categories, include_categories.
	 * @return string '' when eligible, otherwise a machine reason.
	 */
	public static function evaluate( array $cart, array $cfg ): string {
		$cart = array_merge(
			array(
				'total'        => 0.0,
				'product_ids'  => array(),
				'category_ids' => array(),
				'roles'        => array(),
				'has_contact'  => true,
			),
			$cart
		);
		$ints = static function ( $v ) {
			return array_values( array_filter( array_map( 'intval', (array) $v ) ) );
		};

		if ( ! $cart['has_contact'] ) {
			return 'no_contact';
		}
		if ( empty( $cart['product_ids'] ) ) {
			return 'empty_cart';
		}
		$min = (float) ( $cfg['min_total'] ?? 0 );
		if ( $min > 0 && (float) $cart['total'] < $min ) {
			return 'below_min_total';
		}
		$ex_roles = array_map( 'strval', (array) ( $cfg['exclude_roles'] ?? array() ) );
		if ( $ex_roles && array_intersect( array_map( 'strval', (array) $cart['roles'] ), $ex_roles ) ) {
			return 'excluded_role';
		}
		$products = $ints( $cart['product_ids'] );
		if ( array_intersect( $products, $ints( $cfg['exclude_products'] ?? array() ) ) ) {
			return 'excluded_product';
		}
		$cats = $ints( $cart['category_ids'] );
		if ( array_intersect( $cats, $ints( $cfg['exclude_categories'] ?? array() ) ) ) {
			return 'excluded_category';
		}
		$include = $ints( $cfg['include_categories'] ?? array() );
		if ( $include && ! array_intersect( $cats, $include ) ) {
			return 'not_in_included_categories';
		}
		return '';
	}

	/** Human-readable reason. */
	public static function label( string $reason ): string {
		$labels = array(
			'no_contact'                 => __( 'No email or phone', 'pagapress' ),
			'empty_cart'                 => __( 'Empty cart', 'pagapress' ),
			'below_min_total'            => __( 'Below minimum cart total', 'pagapress' ),
			'excluded_role'              => __( 'Excluded customer role', 'pagapress' ),
			'excluded_product'           => __( 'Contains an excluded product', 'pagapress' ),
			'excluded_category'          => __( 'Contains an excluded category', 'pagapress' ),
			'not_in_included_categories' => __( 'No product from the included categories', 'pagapress' ),
		);
		return $labels[ $reason ] ?? $reason;
	}
}
