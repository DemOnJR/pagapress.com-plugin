<?php
/**
 * "Why is my offer not showing?": what the settings, the offered product and the shop say about one bump.
 *
 * reason(), trigger() and conditions() take plain facts (unit-tested); facts() and the texts around them read the shop.
 * It tells what Paga knows, not what a theme or page builder draws.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Bumps;

use PagaPress\Choices;
use PagaPress\Settings;

defined( 'ABSPATH' ) || exit;

final class Visibility {

	/** Reasons that are the owner's own choice, not something that went wrong. */
	const CHOSEN = array( 'off', 'not_started', 'ended' );

	/** Reasons that mean the offered product itself cannot be offered. */
	const PRODUCT = array( 'no_product', 'deleted', 'unpublished', 'not_single', 'no_price', 'stock', 'no_choice', 'blocked' );

	/** Condition types that name what to put in the cart. */
	const TRIGGERS = array(
		'product_in_cart'     => 'product',
		'any_product_in_cart' => 'product',
		'category_in_cart'    => 'category',
	);

	/**
	 * The first reason why shoppers do not see a bump; '' when nothing stands in the way.
	 *
	 * @param array $f active, safe_mode, product ('' or a product reason), excluded (the rules need the offered product,
	 *                 which hides the offer), start, end, now, slot, sidecart_on, sidecart_bumps, ahead (offers that
	 *                 always come first in the same place), limit.
	 */
	public static function reason( array $f ): string {
		if ( empty( $f['active'] ) ) {
			return 'off';
		}
		if ( ! empty( $f['safe_mode'] ) ) {
			return 'safe_mode';
		}
		if ( ! empty( $f['product'] ) ) {
			return (string) $f['product'];
		}
		if ( ! empty( $f['excluded'] ) ) {
			return 'excluded';
		}
		$now = (int) ( $f['now'] ?? 0 );
		if ( ! empty( $f['start'] ) && $now < (int) $f['start'] ) {
			return 'not_started';
		}
		if ( ! empty( $f['end'] ) && $now > (int) $f['end'] ) {
			return 'ended';
		}
		if ( BumpConfig::SIDE_CART === ( $f['slot'] ?? '' ) ) {
			if ( empty( $f['sidecart_on'] ) ) {
				return 'sidecart_off';
			}
			if ( empty( $f['sidecart_bumps'] ) ) {
				return 'sidecart_no_bumps';
			}
		}
		$limit = (int) ( $f['limit'] ?? 0 );
		if ( $limit > 0 && (int) ( $f['ahead'] ?? 0 ) >= $limit ) {
			return 'crowded';
		}
		return '';
	}

	/** 'on', 'off' or 'warning' for a reason. */
	public static function state( string $reason ): string {
		if ( '' === $reason ) {
			return 'on';
		}
		return in_array( $reason, self::CHOSEN, true ) ? 'off' : 'warning';
	}

	/**
	 * Of the rules, one thing that is enough to put in the cart to see the offer.
	 *
	 * @return array{0:string,1:int}|null ['product'|'category', id]
	 */
	public static function trigger( array $rules ): ?array {
		foreach ( $rules as $group ) {
			$conditions = array_values( (array) ( $group['conditions'] ?? array() ) );
			$type       = (string) ( $conditions[0]['type'] ?? '' );
			$ids        = array_values( (array) ( $conditions[0]['value'] ?? array() ) );
			// "All of these products" with several of them needs more than one link can add.
			if ( 1 !== count( $conditions ) || ! isset( self::TRIGGERS[ $type ] ) || ! $ids || ( 'product_in_cart' === $type && count( $ids ) > 1 ) ) {
				continue;
			}
			return array( self::TRIGGERS[ $type ], (int) $ids[0] );
		}
		return null;
	}

	/**
	 * Whether every group of rules can only be met with the offered product in the cart. Such an offer can never show
	 * when it also hides itself then. Rules groups are alternatives: one that works without the product is enough.
	 *
	 * @param array    $rules     Rule groups.
	 * @param int[]    $offer_ids Offered product id (+ parent id for a variation).
	 * @param callable $parent    fn( int $id ): int, the parent of a variation, else 0.
	 */
	public static function needs_offer( array $rules, array $offer_ids, callable $parent ): bool {
		$offer_ids = array_filter( array_map( 'intval', $offer_ids ) );
		// A cart line counts as the variation and its product: either one being the offer hides it.
		$hides = static function ( $id ) use ( $offer_ids, $parent ): bool {
			return (bool) array_intersect( array_filter( array( (int) $id, (int) $parent( (int) $id ) ) ), $offer_ids );
		};
		$groups = 0;
		foreach ( $rules as $group ) {
			$conditions = (array) ( $group['conditions'] ?? array() );
			if ( ! $conditions ) {
				continue;
			}
			++$groups;
			$needs = false;
			foreach ( $conditions as $condition ) {
				$type = (string) ( $condition['type'] ?? '' );
				$ids  = (array) ( $condition['value'] ?? array() );
				if ( 'product_in_cart' === $type ) {
					$needs = $needs || (bool) array_filter( $ids, $hides );
				} elseif ( 'any_product_in_cart' === $type && $ids ) {
					$needs = $needs || count( array_filter( $ids, $hides ) ) === count( $ids );
				}
			}
			if ( ! $needs ) {
				return false;
			}
		}
		return $groups > 0;
	}

	/**
	 * Whether a cart with only what a link adds meets the rules. A country is never counted: the link cannot set it.
	 *
	 * @param array $rules   Rule groups.
	 * @param array $context Rules context of that cart.
	 */
	public static function link_meets( array $rules, array $context ): bool {
		$rules = array_filter(
			$rules,
			static function ( $group ) {
				return ! empty( $group['conditions'] );
			}
		);
		if ( ! $rules ) {
			return true;
		}
		$sure = array_filter(
			$rules,
			static function ( $group ) {
				return ! array_intersect( array_column( (array) $group['conditions'], 'type' ), array( 'billing_country_in', 'billing_country_not_in' ) );
			}
		);
		return $sure && ( new RulesEngine() )->matches( $sure, $context );
	}

	/**
	 * The rules as a sentence part ("the cart subtotal is at least $50"); '' when every shopper qualifies.
	 *
	 * @param array    $rules   Rule groups.
	 * @param bool     $in_cart Only shown when the offered product is in the cart already.
	 * @param callable $name    fn( string $kind, mixed $value ): string for products, categories, roles, countries and money.
	 */
	public static function conditions( array $rules, bool $in_cart, callable $name ): string {
		$list   = static function ( $values, string $kind, string $glue ) use ( $name ): string {
			$values = array_values( (array) $values );
			$shown  = array();
			foreach ( array_slice( $values, 0, 3 ) as $value ) {
				$shown[] = $name( $kind, $value );
			}
			if ( count( $values ) > 3 ) {
				/* translators: %d: number of further products, categories or countries */
				$shown[] = sprintf( __( '%d more', 'paga' ), count( $values ) - 3 );
			}
			return implode( ' ' . $glue . ' ', $shown );
		};
		$and    = __( 'and', 'paga' );
		$or     = __( 'or', 'paga' );
		$groups = array();
		foreach ( $rules as $group ) {
			$parts = array();
			foreach ( (array) ( $group['conditions'] ?? array() ) as $condition ) {
				$value = $condition['value'] ?? null;
				switch ( (string) ( $condition['type'] ?? '' ) ) {
					case 'product_in_cart':
						/* translators: %s: product names */
						$parts[] = sprintf( __( 'the cart has %s', 'paga' ), $list( $value, 'product', $and ) );
						break;
					case 'any_product_in_cart':
						/* translators: %s: product names */
						$parts[] = sprintf( __( 'the cart has %s', 'paga' ), $list( $value, 'product', $or ) );
						break;
					case 'category_in_cart':
						/* translators: %s: category names */
						$parts[] = sprintf( __( 'the cart has something from %s', 'paga' ), $list( $value, 'category', $or ) );
						break;
					case 'subtotal_gte':
						/* translators: %s: amount */
						$parts[] = sprintf( __( 'the cart subtotal is at least %s', 'paga' ), $name( 'money', $value ) );
						break;
					case 'subtotal_lte':
						/* translators: %s: amount */
						$parts[] = sprintf( __( 'the cart subtotal is at most %s', 'paga' ), $name( 'money', $value ) );
						break;
					case 'item_count_gte':
						/* translators: %d: number of items */
						$parts[] = sprintf( _n( 'the cart has at least %d item', 'the cart has at least %d items', (int) $value, 'paga' ), (int) $value );
						break;
					case 'logged_in':
						$parts[] = $value ? __( 'the shopper is logged in', 'paga' ) : __( 'the shopper is not logged in', 'paga' );
						break;
					case 'user_role':
						/* translators: %s: user roles */
						$parts[] = sprintf( __( 'the shopper is a %s', 'paga' ), $list( $value, 'role', $or ) );
						break;
					case 'billing_country_in':
						/* translators: %s: countries */
						$parts[] = sprintf( __( 'the billing country is %s', 'paga' ), $list( $value, 'country', $or ) );
						break;
					case 'billing_country_not_in':
						/* translators: %s: countries */
						$parts[] = sprintf( __( 'the billing country is not %s', 'paga' ), $list( $value, 'country', $or ) );
						break;
					case 'coupon_applied':
						$codes   = array_filter( (array) $value );
						/* translators: %s: coupon codes */
						$parts[] = $codes ? sprintf( __( 'the coupon %s is used', 'paga' ), $list( $codes, 'code', $or ) ) : __( 'a coupon is used', 'paga' );
						break;
				}
			}
			if ( $parts ) {
				$groups[] = implode( ' ' . $and . ' ', $parts );
			}
		}
		$text = implode( '; ' . $or . ' ', $groups );
		if ( $in_cart ) {
			$own  = __( 'the offered product is already in the cart', 'paga' );
			$text = '' === $text ? $own : $own . ' ' . $and . ' ' . ( count( $groups ) > 1 ? '(' . $text . ')' : $text );
		}
		return $text;
	}

	/* ------------------------------------------------------------------ the shop */

	/** '' when the product can be offered to shoppers, else why not. */
	public static function product_reason( int $id ): string {
		if ( ! $id ) {
			return 'no_product';
		}
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $id ) : null;
		if ( ! $product ) {
			return 'deleted';
		}
		// Asked here because WooCommerce lets staff buy drafts, so is_purchasable() says yes to the person looking.
		$parent = $product->get_parent_id() ? wc_get_product( $product->get_parent_id() ) : null;
		if ( 'publish' !== $product->get_status() || ( $product->get_parent_id() && ( ! $parent || 'publish' !== $parent->get_status() ) ) ) {
			return 'unpublished';
		}
		if ( $product->is_type( array( 'grouped', 'external' ) ) ) {
			return 'not_single';
		}
		if ( '' === (string) $product->get_price() ) {
			return 'no_price';
		}
		if ( ! $product->is_in_stock() ) {
			return 'stock';
		}
		if ( Choices::needed( $product ) && ! Choices::all( $product ) ) {
			return 'no_choice';
		}
		return Module::offer_available( $product ) ? '' : 'blocked';
	}

	/** The parent of a variation, 0 for any other product. */
	private static function parent_id( int $id ): int {
		$product = wc_get_product( $id );
		return $product ? (int) $product->get_parent_id() : 0;
	}

	/** Whether the offer hides itself in every cart that its rules allow. */
	private static function excluded( array $config ): bool {
		if ( empty( $config['exclude_in_cart'] ) || empty( $config['rules'] ) ) {
			return false;
		}
		$offer = (int) $config['offer_id'];
		return self::needs_offer(
			(array) $config['rules'],
			array( $offer, self::parent_id( $offer ) ),
			static function ( int $id ): int {
				return self::parent_id( $id );
			}
		);
	}

	/**
	 * The reason of every bump in a list, each knowing which others come before it in the same place.
	 *
	 * @param array[] $bumps Repository::all().
	 * @return string[] Bump id => reason.
	 */
	public static function all( array $bumps ): array {
		$limit   = (int) Settings::get( 'bumps', 'max_per_slot', 2 );
		$block   = \PagaPress\Context::is_block_checkout();
		$base    = array(
			'safe_mode'      => (bool) Settings::get( 'diagnostics', 'safe_mode', false ),
			'sidecart_on'    => Settings::module_enabled( 'sidecart' ),
			'sidecart_bumps' => (bool) Settings::get( 'sidecart', 'show_bumps', true ),
			'now'            => time(),
		);
		$reasons = array();
		usort(
			$bumps,
			static function ( $a, $b ) {
				return array( (int) $a['config']['priority'], (int) $a['id'] ) <=> array( (int) $b['config']['priority'], (int) $b['id'] );
			}
		);
		$ahead = array(); // Place => offers so far that show to everybody.
		foreach ( $bumps as $bump ) {
			$c     = $bump['config'];
			$place = BumpConfig::SIDE_CART === $c['slot'] ? $c['slot'] : ( $block ? BumpConfig::BLOCK : $c['slot'] );
			$slots = (int) apply_filters( 'pagapress_bumps_max_per_slot', $limit, $place );

			$product = $c['active'] ? self::product_reason( (int) $c['offer_id'] ) : '';

			$reasons[ (int) $bump['id'] ] = self::reason(
				$base + array(
					'active'   => $c['active'],
					'product'  => $product,
					'excluded' => $c['active'] && '' === $product && self::excluded( $c ),
					'start'    => $c['start'],
					'end'      => $c['end'],
					'slot'     => $c['slot'],
					'limit'    => $slots,
					'ahead'    => $ahead[ $place ] ?? 0,
				)
			);
			if ( '' === $reasons[ (int) $bump['id'] ] && ! $c['rules'] && ! $c['require_in_cart'] ) {
				$ahead[ $place ] = ( $ahead[ $place ] ?? 0 ) + 1;
			}
		}
		return $reasons;
	}

	/** A reason in plain words, to follow "Not showing". */
	public static function text( string $reason, array $config ): string {
		$date = static function ( $ts ) {
			return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $ts );
		};
		switch ( $reason ) {
			case 'off':
				return __( 'it is turned off.', 'paga' );
			case 'safe_mode':
				return __( 'Paga safe mode is on.', 'paga' );
			case 'no_product':
				return __( 'no product is chosen.', 'paga' );
			case 'deleted':
				return __( 'its product was deleted.', 'paga' );
			case 'unpublished':
				return __( 'its product is not published.', 'paga' );
			case 'not_single':
				return __( 'its product is a group of products or is sold on another site, so it cannot be added here.', 'paga' );
			case 'no_choice':
				return __( 'none of its options (size, colour) can be bought now.', 'paga' );
			case 'no_price':
				return __( 'its product has no price.', 'paga' );
			case 'stock':
				return __( 'its product is out of stock.', 'paga' );
			case 'blocked':
				return __( 'your site does not allow this product to be offered.', 'paga' );
			case 'excluded':
				return __( 'its rules need the offered product in the cart, where this offer hides itself: change the rules, or "Product already in the cart" under More options.', 'paga' );
			case 'not_started':
				/* translators: %s: date and time */
				return sprintf( __( 'it starts on %s.', 'paga' ), $date( $config['start'] ) );
			case 'ended':
				/* translators: %s: date and time */
				return sprintf( __( 'it ended on %s.', 'paga' ), $date( $config['end'] ) );
			case 'sidecart_off':
				return __( 'it is placed in the side cart, and the side cart is off.', 'paga' );
			case 'sidecart_no_bumps':
				return __( 'it is placed in the side cart, and order bumps are switched off in the side cart settings.', 'paga' );
			case 'crowded':
				return __( 'other offers come first in the same place. Give it a lower number under More options, or show more offers in one place in the settings.', 'paga' );
		}
		return '';
	}

	/** What the rules ask for, with the names the shop uses. */
	public static function when( array $config ): string {
		return self::conditions(
			(array) $config['rules'],
			! empty( $config['require_in_cart'] ),
			static function ( $kind, $value ) {
				switch ( $kind ) {
					case 'money':
						return html_entity_decode( wp_strip_all_tags( wc_price( (float) $value ) ), ENT_QUOTES, 'UTF-8' );
					case 'product':
						$product = wc_get_product( (int) $value );
						return $product ? wp_strip_all_tags( $product->get_name() ) : __( 'a deleted product', 'paga' );
					case 'category':
						$term = get_term( (int) $value, 'product_cat' );
						return $term instanceof \WP_Term ? html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ) : __( 'a deleted category', 'paga' );
					case 'role':
						$names = wp_roles()->get_names();
						return isset( $names[ $value ] ) ? translate_user_role( $names[ $value ] ) : (string) $value;
					case 'country':
						$countries = WC()->countries->get_countries();
						return html_entity_decode( (string) ( $countries[ $value ] ?? $value ), ENT_QUOTES, 'UTF-8' );
				}
				return strtoupper( (string) $value );
			}
		);
	}

	/**
	 * A page of the shop with something in the cart that lets the offer show: the checkout, or the shop page for the side
	 * cart. '' when the shop has nothing to put in the cart.
	 */
	public static function url( array $config ): string {
		return self::target( $config )[0];
	}

	/** The words of that link: they say so when opening it is not enough to see the offer. */
	public static function link_label( array $config ): string {
		list( , $id ) = self::target( $config );
		$product      = $id ? wc_get_product( $id ) : null;
		if ( $product ) {
			$ids    = array_filter( array( $id, (int) $product->get_parent_id() ) );
			$cats   = array();
			$parent = $product->get_parent_id() ? (int) $product->get_parent_id() : $id;
			foreach ( wc_get_product_cat_ids( $parent ) as $cat_id ) {
				$cats = array_merge( $cats, array( (int) $cat_id ), get_ancestors( (int) $cat_id, 'product_cat', 'taxonomy' ) );
			}
			$user    = wp_get_current_user();
			$context = array(
				'product_ids'  => $ids,
				'category_ids' => $cats,
				'subtotal'     => (float) wc_get_price_to_display( $product ),
				'item_count'   => 1,
				'logged_in'    => is_user_logged_in(),
				'roles'        => (array) $user->roles,
			);
			if ( self::link_meets( (array) $config['rules'], $context ) ) {
				return __( 'See it on my store', 'paga' );
			}
		}
		return __( 'See it on my store (meet the condition to see it)', 'paga' );
	}

	/**
	 * The rules a link can follow when the offer hides itself: no group that needs the offered product, and that product
	 * left out of the lists where any one product will do.
	 */
	private static function without_offer( array $rules, int $offer ): array {
		$offer_ids = array( $offer, self::parent_id( $offer ) );
		$parent    = static function ( int $id ): int {
			return self::parent_id( $id );
		};
		$out       = array();
		foreach ( $rules as $group ) {
			if ( self::needs_offer( array( $group ), $offer_ids, $parent ) ) {
				continue;
			}
			foreach ( (array) ( $group['conditions'] ?? array() ) as $i => $condition ) {
				if ( 'any_product_in_cart' === ( $condition['type'] ?? '' ) ) {
					// Another option of the offered product hides the offer as well.
					$group['conditions'][ $i ]['value'] = array_values(
						array_filter(
							array_map( 'intval', (array) $condition['value'] ),
							static function ( $id ) use ( $offer_ids, $parent ) {
								return ! array_intersect( array_filter( array( $id, $parent( $id ) ) ), $offer_ids );
							}
						)
					);
				}
			}
			$out[] = $group;
		}
		return $out;
	}

	/**
	 * Where the link goes, and the product it puts in the cart (0 when the shopper still has to add one).
	 *
	 * @return array{0:string,1:int}
	 */
	private static function target( array $config ): array {
		$offer = (int) $config['offer_id'];
		$id    = 0;
		if ( ! empty( $config['require_in_cart'] ) ) {
			$id      = $offer;
			$product = wc_get_product( $offer );
			if ( Choices::needed( $product ) ) {
				return array( (string) $product->get_permalink(), 0 ); // The shopper has to choose an option first.
			}
		} else {
			$rules = (array) $config['rules'];
			if ( ! empty( $config['exclude_in_cart'] ) ) {
				$rules = self::without_offer( $rules, $offer );
			}
			$trigger = self::trigger( $rules );
			if ( $trigger && 'product' === $trigger[0] ) {
				$product = wc_get_product( $trigger[1] );
				if ( $product && $product->is_type( 'variable' ) ) {
					return array( (string) $product->get_permalink(), 0 ); // The shopper has to choose an option first.
				}
				$id = $product && $product->is_purchasable() && $product->is_in_stock() ? $trigger[1] : 0;
			} elseif ( $trigger && 'category' === $trigger[0] ) {
				$term = get_term( $trigger[1], 'product_cat' );
				$id   = $term instanceof \WP_Term ? self::simple_product( $offer, $term->slug ) : 0;
			}
		}
		$id = $id ? $id : self::simple_product( $offer );
		if ( ! $id ) {
			return array( '', 0 );
		}
		if ( BumpConfig::SIDE_CART === $config['slot'] ) {
			return array( add_query_arg( 'add-to-cart', $id, wc_get_page_permalink( 'shop' ) ), $id );
		}
		return array( \PagaPress\Admin\Status::checkout_url( $id ), $id );
	}

	/** A simple product that can be bought and is not the offered one. */
	private static function simple_product( int $not, string $category = '' ): int {
		static $found = array();
		$key = $not . '|' . $category;
		if ( isset( $found[ $key ] ) ) {
			return $found[ $key ];
		}
		$args = array(
			'status'       => 'publish',
			'type'         => 'simple',
			'stock_status' => 'instock',
			'limit'        => 10,
			'orderby'      => 'date',
			'order'        => 'DESC',
		);
		if ( '' !== $category ) {
			$args['category'] = array( $category );
		}
		$found[ $key ] = 0;
		foreach ( (array) wc_get_products( $args ) as $product ) {
			if ( $product->get_id() !== $not && $product->is_purchasable() ) {
				$found[ $key ] = $product->get_id();
				break;
			}
		}
		return $found[ $key ];
	}
}
