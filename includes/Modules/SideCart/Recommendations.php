<?php
/**
 * Pure recommendation picker: cross-sells of cart items, then a fallback source.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\SideCart;

defined( 'ABSPATH' ) || exit;

final class Recommendations {

	const FALLBACKS = array( 'upsells_then_products', 'upsells', 'products', 'none' );

	/**
	 * @param int[]         $cart_ids    Product + variation + parent ids in the cart (excluded from results).
	 * @param int[]         $cross_sells Cross-sell ids of cart items (in cart order).
	 * @param int[]         $upsells     Upsell ids of cart items.
	 * @param int[]         $chosen      Merchant-chosen product list.
	 * @param string        $fallback    One of FALLBACKS.
	 * @param int           $max         Max results.
	 * @param callable|null $is_valid    fn(int $id): bool (purchasable/visible/in stock), injected by the module.
	 * @return int[]
	 */
	public static function pick( array $cart_ids, array $cross_sells, array $upsells, array $chosen, string $fallback, int $max, ?callable $is_valid = null ): array {
		if ( $max <= 0 ) {
			return array();
		}
		$sources = array( $cross_sells );
		switch ( $fallback ) {
			case 'upsells':
				$sources[] = $upsells;
				break;
			case 'products':
				$sources[] = $chosen;
				break;
			case 'none':
				break;
			default:
				$sources[] = $upsells;
				$sources[] = $chosen;
		}
		$exclude = array_flip( array_map( 'intval', $cart_ids ) );
		$out     = array();
		foreach ( $sources as $list ) {
			foreach ( (array) $list as $id ) {
				$id = (int) $id;
				if ( $id <= 0 || isset( $exclude[ $id ] ) || in_array( $id, $out, true ) ) {
					continue;
				}
				if ( $is_valid && ! $is_valid( $id ) ) {
					$exclude[ $id ] = true;
					continue;
				}
				$out[] = $id;
				if ( count( $out ) >= $max ) {
					return $out;
				}
			}
		}
		return $out;
	}
}
