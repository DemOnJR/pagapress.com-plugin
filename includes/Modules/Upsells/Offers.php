<?php
/**
 * `pagapress_upsell` post type: registration, loading as arrays, order context, product validation.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Upsells;

use PagaPress\Multilingual;

defined( 'ABSPATH' ) || exit;

final class Offers {

	/** What shoppers read of an offer. */
	const TEXTS = array( 'headline', 'copy' );

	const CPT       = 'pagapress_upsell';
	const CACHE_KEY = 'pagapress_upsell_offers';

	/** @var bool */
	private static $registered = false;

	public static function register(): void {
		if ( self::$registered || post_type_exists( self::CPT ) ) {
			return;
		}
		self::$registered = true;
		$cap              = 'manage_woocommerce';
		register_post_type(
			self::CPT,
			array(
				'labels'          => array(
					'name'          => __( 'After-purchase offers', 'paga' ),
					'singular_name' => __( 'After-purchase offer', 'paga' ),
					'add_new_item'  => __( 'Add after-purchase offer', 'paga' ),
					'edit_item'     => __( 'Edit after-purchase offer', 'paga' ),
					'new_item'      => __( 'New after-purchase offer', 'paga' ),
					'search_items'  => __( 'Search offers', 'paga' ),
					'not_found'     => __( 'No offers found.', 'paga' ),
				),
				'public'          => false,
				'show_ui'         => true,
				'show_in_menu'    => false,
				'show_in_rest'    => false,
				'supports'        => array( 'title' ),
				'map_meta_cap'    => false,
				'capabilities'    => array_fill_keys(
					array( 'edit_post', 'read_post', 'delete_post', 'edit_posts', 'edit_others_posts', 'publish_posts', 'read_private_posts', 'delete_posts', 'delete_others_posts', 'delete_private_posts', 'delete_published_posts', 'edit_private_posts', 'edit_published_posts', 'create_posts' ),
					$cap
				),
				'rewrite'         => false,
				'query_var'       => false,
			)
		);
	}

	/** Offer as a plain array (or null). */
	public static function get( int $id ): ?array {
		$post = get_post( $id );
		if ( ! $post || self::CPT !== $post->post_type ) {
			return null;
		}
		$conditions = get_post_meta( $id, '_pagapress_conditions', true );
		$type       = (string) get_post_meta( $id, '_pagapress_discount_type', true );
		return array(
			'id'            => (int) $post->ID,
			'status'        => $post->post_status,
			'title'         => $post->post_title,
			'product_id'    => (int) get_post_meta( $id, '_pagapress_product_id', true ),
			'discount_type' => in_array( $type, Rules::DISCOUNT_TYPES, true ) ? $type : 'percent',
			'discount'      => (float) get_post_meta( $id, '_pagapress_discount_value', true ),
			'headline'      => (string) get_post_meta( $id, '_pagapress_headline', true ),
			'copy'          => (string) get_post_meta( $id, '_pagapress_copy', true ),
			'conditions'    => Rules::normalize_conditions( is_array( $conditions ) ? $conditions : array() ),
			'priority'      => (int) get_post_meta( $id, '_pagapress_priority', true ),
			'skip_in_order' => '0' !== (string) get_post_meta( $id, '_pagapress_skip_in_order', true ),
		);
	}

	/** All published offers. */
	public static function published(): array {
		$cached = wp_cache_get( self::CACHE_KEY, 'pagapress' );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$ids    = get_posts(
			array(
				'post_type'        => self::CPT,
				'post_status'      => 'publish',
				'numberposts'      => 100,
				'fields'           => 'ids',
				'no_found_rows'    => true,
			)
		);
		$offers = array();
		foreach ( $ids as $id ) {
			$offer = self::get( (int) $id );
			if ( $offer ) {
				$offers[] = $offer;
			}
		}
		wp_cache_set( self::CACHE_KEY, $offers, 'pagapress', HOUR_IN_SECONDS );
		return $offers;
	}

	/** The name a text of an offer has in WPML and Polylang. Translations hang on it: never change it. */
	private static function text_name( int $id, string $key ): string {
		return 'offer_' . $id . '_' . $key;
	}

	/** The words of every published offer: name => text. */
	public static function texts(): array {
		$texts = array();
		foreach ( self::published() as $offer ) {
			foreach ( self::TEXTS as $key ) {
				$texts[ self::text_name( (int) $offer['id'], $key ) ] = (string) $offer[ $key ];
			}
		}
		return $texts;
	}

	/** The offer with its words in the language of the page. */
	public static function translated( array $offer ): array {
		foreach ( self::TEXTS as $key ) {
			$offer[ $key ] = Multilingual::translate( self::text_name( (int) ( $offer['id'] ?? 0 ), $key ), (string) ( $offer[ $key ] ?? '' ) );
		}
		return $offer;
	}

	public static function flush(): void {
		wp_cache_delete( self::CACHE_KEY, 'pagapress' );
	}

	/** Order context for Rules. */
	public static function context( \WC_Order $order ): array {
		$products   = array();
		$categories = array();
		foreach ( $order->get_items() as $item ) {
			/** @var \WC_Order_Item_Product $item */
			$pid = (int) $item->get_product_id();
			$vid = (int) $item->get_variation_id();
			if ( $pid ) {
				$products[] = $pid;
				$terms      = wc_get_product_term_ids( $pid, 'product_cat' );
				foreach ( $terms as $term_id ) {
					$categories[] = (int) $term_id;
					foreach ( get_ancestors( (int) $term_id, 'product_cat' ) as $ancestor ) {
						$categories[] = (int) $ancestor;
					}
				}
			}
			if ( $vid ) {
				$products[] = $vid;
			}
		}
		$shipping = array();
		foreach ( $order->get_shipping_methods() as $rate ) {
			/** @var \WC_Order_Item_Shipping $rate */
			$method = (string) $rate->get_method_id();
			if ( '' === $method ) {
				continue;
			}
			$shipping[] = $method;
			if ( (int) $rate->get_instance_id() > 0 ) {
				$shipping[] = $method . ':' . (int) $rate->get_instance_id();
			}
		}
		return array(
			'product_ids'      => array_values( array_unique( $products ) ),
			'category_ids'     => array_values( array_unique( $categories ) ),
			'total'            => (float) $order->get_total(),
			'payment_method'   => (string) $order->get_payment_method(),
			'shipping_methods' => array_values( array_unique( $shipping ) ),
		);
	}

	/** Product usable as an offer (simple-like or a specific variation, purchasable, in stock). */
	public static function product( array $offer ): ?\WC_Product {
		$product = wc_get_product( (int) $offer['product_id'] );
		if ( ! $product || ! $product->is_purchasable() || ! $product->is_in_stock() ) {
			return null;
		}
		if ( $product->is_type( array( 'variable', 'grouped', 'external' ) ) ) {
			return null;
		}
		if ( $product->is_type( 'variation' ) ) {
			// Variations with "any" attributes cannot be added without a customer choice.
			foreach ( $product->get_variation_attributes() as $value ) {
				if ( '' === $value ) {
					return null;
				}
			}
		}
		return (bool) apply_filters( 'pagapress_upsells_product_is_valid', true, $product, $offer ) ? $product : null;
	}

	/** Discounted unit price of an offer, in the store's price-entry mode (incl./excl. tax as configured). */
	public static function price( array $offer, \WC_Product $product ): float {
		$price = Rules::price( (float) $product->get_price(), $offer['discount_type'], (float) $offer['discount'], wc_get_price_decimals() );
		return (float) apply_filters( 'pagapress_upsells_offer_price', $price, $offer, $product );
	}
}
