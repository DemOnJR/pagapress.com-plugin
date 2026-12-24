<?php
/**
 * Applies rewards-bar tiers to the WooCommerce cart: free shipping, discount (a promotions virtual coupon
 * when that module is active, else a negative fee), free gift lines.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\SideCart;

use PagaPress\Gift;
use PagaPress\Settings;

defined( 'ABSPATH' ) || exit;

final class Rewards {

	const GIFT_KEY = 'pagapress_gift';

	/** @var Module */
	private $module;

	/** @var array<string,RewardsCalculator> exchange rate => calculator */
	private $calc = array();

	/** @var array|null */
	private $configured = null;

	/** @var bool */
	private $matching = false;

	/** @var bool */
	private $syncing = false;

	public function __construct( Module $module ) {
		$this->module = $module;
	}

	/** The goals as typed, in the shop's own currency. */
	private function configured(): array {
		if ( null === $this->configured ) {
			$this->configured = (array) apply_filters( 'pagapress_sidecart_reward_tiers', RewardsCalculator::from_settings( Settings::module( 'sidecart' ) ) );
		}
		return $this->configured;
	}

	/** The first goal that follows the shipping zones, if any. */
	private function zone_tier(): ?array {
		foreach ( $this->configured() as $tier ) {
			if ( is_array( $tier ) && Rules::ZONE_TYPE === ( $tier['type'] ?? '' ) ) {
				return $tier;
			}
		}
		return null;
	}

	private function rate(): float {
		/** The same exchange rate the Promotions tool uses. */
		$currency = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '';
		$rate     = (float) apply_filters( 'pagapress_promotions_currency_rate', 1.0, $currency );
		return $rate > 0 ? $rate : 1.0;
	}

	/**
	 * The goals with an own amount: what Paga itself gives (free shipping, discounts, gifts). A goal that follows the
	 * shipping zones is not among them, because WooCommerce gives that free shipping.
	 */
	public function calculator(): RewardsCalculator {
		$rate = $this->rate();
		$key  = (string) $rate;
		if ( ! isset( $this->calc[ $key ] ) ) {
			$this->calc[ $key ] = new RewardsCalculator( Rules::convert( $this->configured(), $rate ) );
		}
		return $this->calc[ $key ];
	}

	/** The goals the bar shows this shopper now: only what the checkout will really give. */
	public function shown(): RewardsCalculator {
		$cart  = function_exists( 'WC' ) ? WC()->cart : null;
		$ships = ! $cart || $cart->needs_shipping();
		$tiers = array();
		$off   = $cart && 'after_discounts' === $this->module->option( 'rewards_basis' ) ? self::percent_off( $cart ) : 0.0;
		$have  = $off > 0 ? $this->amount( $cart ) : 0.0;
		foreach ( $this->calculator()->tiers() as $tier ) {
			if ( ( 'free_shipping' === $tier['type'] && ! $ships ) || ( 'free_gift' === $tier['type'] && ! self::gift( (int) $tier['value'], (int) $tier['index'], $cart ) ) ) {
				continue;
			}
			if ( $off > 0 && $have + RewardsCalculator::EPSILON < $tier['amount'] ) {
				$tier['have'] = Rules::have( $have, (float) $tier['amount'], $off, wc_get_price_decimals() );
			}
			$tiers[] = $tier;
		}
		$zone = $this->zone_tier();
		$goal = $zone && $cart && $ships ? $this->zone_goal( $cart ) : null;
		if ( $goal ) {
			$tiers[] = array(
				'index'  => (int) ( $zone['index'] ?? 1 ),
				'amount' => $goal['amount'],
				'type'   => 'free_shipping',
				'value'  => 0,
				'label'  => (string) ( $zone['label'] ?? '' ),
				'have'   => $goal['have'],
			);
		}
		return new RewardsCalculator( $tiers );
	}

	/**
	 * Free shipping of the shopper's zone, from WooCommerce's own method. Null when nothing can be promised: several
	 * packages, an unknown country, no such method, or a coupon it needs is missing.
	 *
	 * @param \WC_Cart $cart Cart.
	 */
	private function zone_goal( $cart ): ?array {
		if ( $this->matching || ! class_exists( '\WC_Shipping_Zones' ) ) {
			return null;
		}
		$this->matching = true; // get_shipping_packages() runs filters that may ask for the bar again.
		$packages       = (array) $cart->get_shipping_packages();
		$this->matching = false;
		if ( 1 !== count( $packages ) ) {
			return null;
		}
		$package = reset( $packages );
		$country = (string) ( $package['destination']['country'] ?? '' );
		if ( '' === $country || ! array_key_exists( $country, (array) WC()->countries->get_shipping_countries() ) ) {
			return null;
		}
		$coupon = false;
		foreach ( (array) $cart->get_coupons() as $applied ) {
			$coupon = $coupon || ( $applied->get_free_shipping() && $applied->is_valid() );
		}
		$numbers = array(
			'subtotal'     => (float) $cart->get_displayed_subtotal(),
			'discount'     => (float) $cart->get_discount_total(),
			'discount_tax' => (float) $cart->get_discount_tax(),
			'incl_tax'     => $cart->display_prices_including_tax(),
			'coupon'       => $coupon,
			'percent'      => self::percent_off( $cart ),
			'decimals'     => wc_get_price_decimals(),
		);
		$goals   = array();
		foreach ( \WC_Shipping_Zones::get_zone_matching_package( $package )->get_shipping_methods( true ) as $method ) {
			if ( 'free_shipping' !== $method->id ) {
				continue;
			}
			$goal = Rules::zone_goal(
				array(
					/** For currency plugins that convert the zone's minimum in a way Paga cannot see. */
					'min_amount'       => apply_filters( 'pagapress_sidecart_zone_minimum', $method->min_amount, $method ),
					'requires'         => $method->requires,
					'ignore_discounts' => $method->ignore_discounts,
				),
				$numbers
			);
			if ( ! $goal ) {
				continue;
			}
			// WooCommerce has the last word (other plugins filter it).
			if ( $method->is_available( $package ) ) {
				$goal['met']  = true;
				$goal['have'] = $goal['amount'];
			} elseif ( $goal['met'] ) {
				continue;
			}
			$goals[] = $goal;
		}
		return Rules::closest_goal( $goals );
	}

	/**
	 * Percentage that goes off everything, also off what the shopper still adds.
	 *
	 * @param \WC_Cart $cart Cart.
	 */
	private static function percent_off( $cart ): float {
		$percents = array();
		foreach ( (array) $cart->get_coupons() as $applied ) {
			if ( self::on_everything( $applied ) && $applied->is_valid() ) {
				$percents[] = (float) $applied->get_amount();
			}
		}
		/** Percentages off everything from automatic discounts (Paga's promotions add theirs). */
		$percents = array_filter( array_map( 'floatval', (array) apply_filters( 'pagapress_sidecart_percents_off', $percents, $cart ) ) );
		return Rules::percent_off( $percents, 'yes' === get_option( 'woocommerce_calc_discounts_sequentially', 'no' ) );
	}

	/** A percentage off that whatever the shopper adds will get as well. */
	private static function on_everything( \WC_Coupon $coupon ): bool {
		return $coupon->is_type( 'percent' ) && ! $coupon->get_exclude_sale_items() && ! $coupon->get_limit_usage_to_x_items()
			&& ! $coupon->get_product_ids() && ! $coupon->get_excluded_product_ids() && ! $coupon->get_product_categories() && ! $coupon->get_excluded_product_categories();
	}

	public function enabled(): bool {
		return (bool) $this->module->option( 'rewards_enabled' ) && ( $this->zone_tier() || ( new RewardsCalculator( $this->configured() ) )->has_tiers() );
	}

	/**
	 * The product a goal can really put in this cart, or null (gone, sold out, its options are not chosen, or the shopper is
	 * buying the last one).
	 *
	 * @param int           $product_id Product.
	 * @param int           $index      Which goal.
	 * @param \WC_Cart|null $cart       Cart.
	 */
	private static function gift( int $product_id, int $index, $cart ): ?\WC_Product {
		return Gift::for_cart(
			$product_id,
			1,
			$cart,
			static function ( $item ) use ( $index ) {
				return self::is_gift( $item ) && (int) $item[ self::GIFT_KEY ] === $index;
			}
		);
	}

	public function hooks(): void {
		if ( ! $this->enabled() ) {
			return;
		}
		add_filter( 'woocommerce_cart_shipping_packages', array( $this, 'shipping_packages' ) );
		add_filter( 'woocommerce_package_rates', array( $this, 'package_rates' ), 100, 2 );
		add_action( 'woocommerce_cart_calculate_fees', array( $this, 'fees' ), 20 );

		// Free gifts.
		add_action( 'woocommerce_before_calculate_totals', array( $this, 'gift_prices' ), 20 );
		add_action( 'woocommerce_cart_loaded_from_session', array( $this, 'gift_prices' ), 20 );
		add_action( 'woocommerce_after_calculate_totals', array( $this, 'sync_gifts' ), 20 );
		add_action( 'woocommerce_check_cart_items', array( Gift::class, 'refresh' ), 0 );
		add_filter( 'woocommerce_get_item_data', array( $this, 'gift_item_data' ), 10, 2 );
		add_filter( 'woocommerce_cart_item_quantity', array( $this, 'gift_quantity' ), 20, 3 );
		add_filter( 'woocommerce_cart_item_remove_link', array( $this, 'gift_remove_link' ), 20, 2 );
		add_filter( 'woocommerce_store_api_product_quantity_editable', array( $this, 'store_api_qty_editable' ), 10, 3 );
		add_filter( 'pagapress_sidecart_item_qty_locked', array( $this, 'is_gift_filter' ), 10, 2 );
		add_filter( 'pagapress_sidecart_item_removable', array( $this, 'gift_removable' ), 10, 2 );
	}

	/**
	 * Qualifying amount: displayed subtotal, optionally after coupon discounts.
	 *
	 * @param \WC_Cart|null $cart Cart.
	 */
	public function amount( $cart = null ): float {
		$cart = $cart ? $cart : ( function_exists( 'WC' ) ? WC()->cart : null );
		if ( ! $cart ) {
			return 0.0;
		}
		$amount = (float) $cart->get_displayed_subtotal();
		if ( 'after_discounts' === $this->module->option( 'rewards_basis' ) ) {
			$amount -= (float) $cart->get_discount_total();
			if ( $cart->display_prices_including_tax() ) {
				$amount -= (float) $cart->get_discount_tax();
			}
		}
		return max( 0.0, (float) apply_filters( 'pagapress_sidecart_rewards_amount', $amount, $cart ) );
	}

	/** Tier labels (merchant label or a sensible default). */
	public function label( array $tier ): string {
		if ( '' !== $tier['label'] ) {
			$key = 'tier' . $tier['index'] . '_label';
			// A label that comes from code (pagapress_sidecart_reward_tiers) is shown as it is.
			return trim( (string) Settings::own_text( 'sidecart', $key ) ) === $tier['label'] ? Settings::text( 'sidecart', $key ) : $tier['label'];
		}
		switch ( $tier['type'] ) {
			case 'free_shipping':
				return __( 'Free shipping', 'paga' );
			case 'percent_discount':
				/* translators: %s: percentage */
				return sprintf( __( '%s%% off', 'paga' ), wc_format_localized_decimal( (string) (float) $tier['value'] ) );
			case 'fixed_discount':
				/* translators: %s: amount */
				return sprintf( __( '%s off', 'paga' ), wp_strip_all_tags( wc_price( $tier['value'] ) ) );
			case 'free_gift':
				$product = wc_get_product( (int) $tier['value'] );
				/* translators: %s: product name */
				return $product ? sprintf( __( 'Free %s', 'paga' ), $product->get_name() ) : __( 'Free gift', 'paga' );
		}
		return '';
	}

	/** View model for templates/sidecart/rewards-bar.php. */
	public function view( string $context ): array {
		$state = $this->shown()->evaluate( $this->amount() );
		foreach ( $state['tiers'] as &$tier ) {
			$tier['title'] = $this->label( $tier );
		}
		unset( $tier );
		if ( $state['next'] ) {
			$state['next']['title'] = $this->label( $state['next'] );
		}
		$state['context'] = $context;
		return (array) apply_filters( 'pagapress_sidecart_rewards_view', $state, $context );
	}

	/* ---------- Free shipping ---------- */

	/**
	 * Add the unlock state to the package so Woo's rate cache is invalidated when it changes.
	 *
	 * @param array $packages Packages.
	 */
	public function shipping_packages( $packages ) {
		$free = $this->calculator()->free_shipping( $this->amount() );
		foreach ( (array) $packages as $i => $package ) {
			$packages[ $i ]['pagapress_free_shipping'] = $free;
		}
		return $packages;
	}

	/**
	 * @param \WC_Shipping_Rate[] $rates   Rates.
	 * @param array               $package Package.
	 */
	public function package_rates( $rates, $package = array() ) {
		$free = isset( $package['pagapress_free_shipping'] ) ? (bool) $package['pagapress_free_shipping'] : $this->calculator()->free_shipping( $this->amount() );
		if ( ! $free || ! is_array( $rates ) ) {
			return $rates;
		}
		// Method ids ("flat_rate") or one rate of a zone ("flat_rate:3").
		$allowed = array_filter( (array) $this->module->option( 'rewards_shipping_methods' ) );
		$skip    = (array) apply_filters( 'pagapress_sidecart_free_shipping_excluded_methods', array( 'local_pickup', 'pickup_location' ) );
		foreach ( $rates as $rate ) {
			if ( ! is_object( $rate ) || ! method_exists( $rate, 'get_method_id' ) ) {
				continue;
			}
			$method = (string) $rate->get_method_id();
			$one    = method_exists( $rate, 'get_id' ) ? (string) $rate->get_id() : '';
			if ( in_array( $method, $skip, true ) || ( $allowed && ! in_array( $method, $allowed, true ) && ! in_array( $one, $allowed, true ) ) ) {
				continue;
			}
			$rate->set_cost( 0 );
			$rate->set_taxes( array() );
		}
		return $rates;
	}

	/* ---------- Discount fee ---------- */

	/**
	 * The qualifying amount (as displayed) in the tax mode prices are entered in (pure).
	 *
	 * @param float $amount    Qualifying amount.
	 * @param float $displayed Subtotal as displayed.
	 * @param float $entered   Subtotal in the price-entry tax mode.
	 */
	public static function entry_base( float $amount, float $displayed, float $entered ): float {
		return $displayed > 0 ? $amount * $entered / $displayed : $amount;
	}

	/** @param \WC_Cart $cart Cart. */
	public function fees( $cart ): void {
		if ( ! $cart || ( is_admin() && ! wp_doing_ajax() ) ) {
			return;
		}
		$amount = $this->amount( $cart );
		// A discount is taken off prices as entered in the shop, so the percentage must be of that amount too.
		$net      = (float) $cart->get_subtotal();
		$entered  = $net + ( wc_prices_include_tax() ? (float) $cart->get_subtotal_tax() : 0.0 );
		$discount = $this->calculator()->discount( $amount, self::entry_base( $amount, (float) $cart->get_displayed_subtotal(), $entered ) );
		if ( $discount['amount'] <= 0 || ! $discount['tier'] ) {
			return;
		}
		$value = round( (float) apply_filters( 'pagapress_sidecart_reward_discount', $discount['amount'], $discount['tier'], $cart ), wc_get_price_decimals() );
		if ( $value <= 0 ) {
			return;
		}
		/* translators: %s: reward name */
		$label = sprintf( __( 'Reward: %s', 'paga' ), $this->label( $discount['tier'] ) );
		self::apply_discount( $cart, $value, $label, $entered > 0 ? $net / $entered : 1.0 );
	}

	/**
	 * Apply the reward discount. With the promotions module active it becomes a PagaPress virtual coupon
	 * (`pagapress-sidecart-reward`, a real discount line, VAT spread over the lines by WooCommerce); otherwise the
	 * negative fee is used. WooCommerce takes tax off on top of a negative fee, so that amount goes in without tax.
	 *
	 * @param object $cart  Cart (needs add_fee() for the fallback).
	 * @param float  $value Discount in the store's price-entry tax mode.
	 * @param string $label Customer-facing label.
	 * @param float  $net   Share of the value that is not tax (1 when prices are entered without tax).
	 * @return string 'coupon' | 'fee'
	 */
	public static function apply_discount( $cart, float $value, string $label, float $net = 1.0 ): string {
		if ( class_exists( '\PagaPress\Modules\Promotions\Api' ) && \PagaPress\Modules\Promotions\Api::virtual_discount( 'sidecart-reward', $label, $value, 'fixed' ) ) {
			return 'coupon';
		}
		$cart->add_fee( $label, -$value * $net, false );
		return 'fee';
	}

	/* ---------- Free gifts ---------- */

	public static function is_gift( $item ): bool {
		return is_array( $item ) && ! empty( $item[ self::GIFT_KEY ] );
	}

	/**
	 * Carts keep the gifts of goals. Without the side cart, or without goals, nothing makes them free: take them out before the
	 * shopper pays for one.
	 *
	 * @param mixed $cart Cart.
	 */
	public static function clear( $cart ): void {
		if ( ! $cart instanceof \WC_Cart ) {
			return;
		}
		$gifts = array_filter( $cart->cart_contents, array( self::class, 'is_gift' ) );
		if ( $gifts ) {
			$cart->cart_contents = array_diff_key( $cart->cart_contents, $gifts );
			$cart->calculate_totals();
		}
	}

	/** @param \WC_Cart $cart Cart. */
	public function gift_prices( $cart ): void {
		if ( ! $cart ) {
			return;
		}
		foreach ( $cart->get_cart() as $key => $item ) {
			if ( self::is_gift( $item ) && ! empty( $item['data'] ) && is_object( $item['data'] ) ) {
				$item['data']->set_price( 0 );
				if ( 1 !== (int) $item['quantity'] ) {
					$cart->cart_contents[ $key ]['quantity'] = 1;
				}
			}
		}
	}

	/**
	 * Add/remove gift lines to match unlocked tiers. Guarded: add/remove re-runs calculate_totals.
	 *
	 * @param \WC_Cart $cart Cart.
	 */
	public function sync_gifts( $cart ): void {
		if ( $this->syncing || ! $cart || ( is_admin() && ! wp_doing_ajax() ) ) {
			return;
		}
		$this->syncing = true;
		if ( function_exists( 'WC' ) && WC()->cart && WC()->cart !== $cart ) {
			// A copy of the cart, such as the renewals WooCommerce Subscriptions works out: a gift is given once.
			foreach ( $cart->get_cart() as $key => $item ) {
				if ( self::is_gift( $item ) ) {
					unset( $cart->cart_contents[ $key ] );
				}
			}
			$this->syncing = false;
			return;
		}

		$has_real = false;
		$current  = array(); // tier index => cart key.
		foreach ( $cart->get_cart() as $key => $item ) {
			if ( self::is_gift( $item ) ) {
				$current[ (int) $item[ self::GIFT_KEY ] ][] = array(
					'key'     => $key,
					'product' => (int) ( $item['variation_id'] ? $item['variation_id'] : $item['product_id'] ),
				);
			} elseif ( empty( $item['pagapress_bump_id'] ) ) {
				$has_real = true;
			}
		}
		$eligible = $has_real ? $this->calculator()->gifts( $this->amount( $cart ) ) : array();
		$eligible = (array) apply_filters( 'pagapress_sidecart_eligible_gifts', $eligible, $cart );

		// A gift that sold out, or whose last piece the shopper is buying, would make WooCommerce refuse the whole order.
		foreach ( $eligible as $index => $product_id ) {
			if ( self::gift( (int) $product_id, (int) $index, $cart ) ) {
				continue;
			}
			unset( $eligible[ $index ] );
			foreach ( $current[ $index ] ?? array() as $line ) {
				$cart->remove_cart_item( $line['key'] ); // Now, so that a second goal with the same gift can have the last one.
			}
			unset( $current[ $index ] );
		}
		// Remove gifts that are no longer eligible (or duplicates).
		foreach ( $current as $index => $lines ) {
			foreach ( $lines as $n => $line ) {
				if ( ! isset( $eligible[ $index ] ) || (int) $eligible[ $index ] !== $line['product'] || $n > 0 ) {
					$cart->remove_cart_item( $line['key'] );
					unset( $current[ $index ][ $n ] );
				}
			}
		}
		// Add newly unlocked gifts.
		foreach ( $eligible as $index => $product_id ) {
			if ( ! empty( $current[ $index ] ) ) {
				continue;
			}
			$product = self::gift( (int) $product_id, (int) $index, $cart ); // Again: the goal before this one may have taken the last one.
			if ( ! $product ) {
				continue;
			}
			$parent    = $product->get_parent_id() ? $product->get_parent_id() : $product->get_id();
			$variation = $product->is_type( 'variation' ) ? wc_get_product_variation_attributes( $product->get_id() ) : array();
			$added     = $cart->add_to_cart( $parent, 1, $product->is_type( 'variation' ) ? $product->get_id() : 0, $variation, array( self::GIFT_KEY => (int) $index ) );
			if ( $added ) {
				do_action( 'pagapress_sidecart_gift_added', $added, (int) $product_id, (int) $index );
			}
		}
		$this->syncing = false;
	}

	/**
	 * @param array $data Item data.
	 * @param array $item Cart item.
	 */
	public function gift_item_data( $data, $item ) {
		if ( self::is_gift( $item ) ) {
			$data   = is_array( $data ) ? $data : array();
			$data[] = array(
				'key'     => __( 'Reward', 'paga' ),
				'value'   => __( 'Free gift', 'paga' ),
				'display' => '',
			);
		}
		return $data;
	}

	public function gift_quantity( $html, $key, $item = array() ) {
		return self::is_gift( $item ) ? sprintf( '1 <input type="hidden" name="cart[%s][qty]" value="1" />', esc_attr( $key ) ) : $html;
	}

	public function gift_remove_link( $link, $key ) {
		$cart = function_exists( 'WC' ) ? WC()->cart : null;
		$item = $cart ? $cart->get_cart_item( $key ) : array();
		return self::is_gift( $item ) ? '' : $link;
	}

	public function store_api_qty_editable( $editable, $product = null, $item = array() ) {
		return self::is_gift( $item ) ? false : $editable;
	}

	public function is_gift_filter( $locked, $item ) {
		return self::is_gift( $item ) ? true : $locked;
	}

	public function gift_removable( $removable, $item ) {
		return self::is_gift( $item ) ? false : $removable;
	}
}
