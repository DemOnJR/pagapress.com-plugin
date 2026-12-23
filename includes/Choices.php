<?php
/**
 * The options of a product (size, colour) as one list to choose from, for offers: "Large, Red", "Large, Blue".
 *
 * One list with what can really be bought, so that a shopper never puts together a combination that does not exist.
 *
 * @package PagaPress
 */

namespace PagaPress;

defined( 'ABSPATH' ) || exit;

final class Choices {

	/** A longer list helps nobody: such a product belongs on its own page. */
	const MAX = 100;

	/** @var array<int,array> */
	private static $memo = array();

	/**
	 * Whether the shopper has to choose before this product can be added.
	 *
	 * @param \WC_Product|false|null $product Product.
	 */
	public static function needed( $product ): bool {
		if ( ! $product ) {
			return false;
		}
		return $product->is_type( 'variable' ) || ( $product->is_type( 'variation' ) && in_array( '', array_map( 'strval', (array) $product->get_variation_attributes() ), true ) );
	}

	/**
	 * What can be bought now.
	 *
	 * @param \WC_Product $product A product with options, or one option that leaves something open ("any colour").
	 * @return array<string,array{product:\WC_Product,attributes:array,label:string}> By key.
	 */
	public static function all( $product ): array {
		$id = (int) $product->get_id();
		if ( isset( self::$memo[ $id ] ) ) {
			return self::$memo[ $id ];
		}
		$single = $product->is_type( 'variation' );
		$parent = $single ? wc_get_product( $product->get_parent_id() ) : $product;
		$out    = array();
		if ( $parent && self::needed( $product ) ) {
			$names   = array(); // attribute_pa_color => pa_color.
			$options = array();
			foreach ( (array) $parent->get_variation_attributes() as $name => $values ) {
				$key             = 'attribute_' . sanitize_title( $name );
				$names[ $key ]   = (string) $name;
				$options[ $key ] = array_map( 'strval', array_values( (array) $values ) );
			}
			$ids = $single ? array( $id ) : array_map( 'intval', (array) $parent->get_children() );
			if ( count( $ids ) > 1 && function_exists( '_prime_post_caches' ) ) {
				_prime_post_caches( $ids );
			}
			$seen = array();
			foreach ( $ids as $child_id ) {
				$child = $single ? $product : wc_get_product( $child_id );
				if ( ! $child || ! $child->is_purchasable() || ! $child->is_in_stock() ) {
					continue;
				}
				$own = array_map( 'strval', (array) $child->get_variation_attributes() );
				foreach ( self::combine( $own, $options, self::MAX ) as $attributes ) {
					$same = self::key( 0, $attributes );
					if ( isset( $seen[ $same ] ) ) {
						continue; // WooCommerce sells the first option that fits.
					}
					$seen[ $same ] = true;
					$words         = array();
					foreach ( $attributes as $key => $value ) {
						if ( ! $single || '' === $own[ $key ] ) {
							$words[] = self::word( $names[ $key ] ?? substr( $key, 10 ), $value, $parent );
						}
					}
					$out[ self::key( $child->get_id(), $attributes ) ] = array(
						'product'    => $child,
						'attributes' => $attributes,
						'label'      => implode( ', ', $words ),
					);
					if ( count( $out ) >= self::MAX ) {
						break 2;
					}
				}
			}
		}
		self::$memo[ $id ] = $out;
		return $out;
	}

	/**
	 * Every full set of attributes that a variation stands for. Pure.
	 *
	 * @param array $attributes Attribute => value, '' for any.
	 * @param array $options    Attribute => values it can have.
	 * @param int   $max        Longest list.
	 */
	public static function combine( array $attributes, array $options, int $max ): array {
		$sets = array( array() );
		foreach ( $attributes as $key => $value ) {
			$values = '' === (string) $value ? (array) ( $options[ $key ] ?? array() ) : array( (string) $value );
			$next   = array();
			foreach ( $sets as $set ) {
				foreach ( $values as $one ) {
					$next[] = $set + array( $key => (string) $one );
					if ( count( $next ) >= $max ) {
						break 2;
					}
				}
			}
			$sets = $next;
		}
		return $attributes ? $sets : array();
	}

	/** A short name for one choice: the variation and what was chosen where it leaves something open. */
	public static function key( int $variation_id, array $attributes ): string {
		$attributes = array_map( 'strval', $attributes );
		ksort( $attributes );
		return $variation_id . '-' . substr( md5( (string) wp_json_encode( $attributes ) ), 0, 8 );
	}

	/**
	 * The choice a shopper sent, or null when it is none of what can be bought.
	 *
	 * @param \WC_Product $product Offered product.
	 * @param string      $key     Key from the list.
	 */
	public static function pick( $product, string $key ): ?array {
		return self::all( $product )[ $key ] ?? null;
	}

	/**
	 * Everything the list in an offer needs.
	 *
	 * @param \WC_Product $product  Offered product.
	 * @param string      $chosen   Key of the choice in the cart, '' when nothing is chosen yet.
	 * @param callable    $price    fn( \WC_Product $option ): float, the offer price to display.
	 * @param string      $input_id Id of the list.
	 * @return array|null {id, label, options: key => text, chosen, low: the cheapest option, varies: prices differ}; null when there is nothing to choose.
	 */
	public static function field( $product, string $chosen, callable $price, string $input_id ): ?array {
		$all = self::needed( $product ) ? self::all( $product ) : array();
		if ( ! $all ) {
			return null;
		}
		$prices = array();
		foreach ( $all as $key => $choice ) {
			$prices[ $key ] = (float) $price( $choice['product'] );
		}
		$low    = (string) array_search( min( $prices ), $prices, true );
		$varies = round( max( $prices ) - min( $prices ), 4 ) > 0;
		$texts  = array();
		foreach ( $all as $key => $choice ) {
			$texts[ $key ] = $varies ? $choice['label'] . ' – ' . html_entity_decode( wp_strip_all_tags( wc_price( $prices[ $key ] ) ), ENT_QUOTES, 'UTF-8' ) : $choice['label'];
		}
		if ( '' === $chosen && 1 === count( $all ) ) {
			$chosen = (string) key( $all );
		}
		return array(
			'id'      => $input_id,
			'label'   => self::question( $product ),
			'options' => $texts,
			'chosen'  => isset( $all[ $chosen ] ) ? $chosen : '',
			'low'     => $all[ $low ]['product'],
			'varies'  => $varies,
		);
	}

	/** What there is to choose: "Size, Colour". */
	private static function question( $product ): string {
		$single = $product->is_type( 'variation' );
		$parent = $single ? wc_get_product( $product->get_parent_id() ) : $product;
		$own    = $single ? (array) $product->get_variation_attributes() : array();
		$labels = array();
		foreach ( $parent ? array_keys( (array) $parent->get_variation_attributes() ) : array() as $name ) {
			if ( ! $single || '' === (string) ( $own[ 'attribute_' . sanitize_title( $name ) ] ?? '' ) ) {
				$labels[] = wc_attribute_label( $name, $parent );
			}
		}
		return implode( ', ', $labels );
	}

	/** A value as the shop writes it: "Dark red", not "dark-red". */
	private static function word( string $name, string $value, $parent ): string {
		$term = taxonomy_exists( $name ) ? get_term_by( 'slug', $value, $name ) : null;
		$text = $term instanceof \WP_Term ? $term->name : $value;
		return wp_strip_all_tags( (string) apply_filters( 'woocommerce_variation_option_name', $text, $term instanceof \WP_Term ? $term : null, $name, $parent ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook, applied for compatibility.
	}
}
