<?php
/**
 * Applies rewards-bar tiers to the WooCommerce cart: free shipping, discount (a promotions virtual coupon
 * when that module is active, else a negative fee), free gift lines.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\SideCart;

defined( 'ABSPATH' ) || exit;

final class Rewards {

	const GIFT_KEY = 'pagapress_gift';

	/** @var Module */
	private $module;

	/** @var RewardsCalculator|null */
	private $calc = null;

	/** @var bool */
	private $syncing = false;

	public function __construct( Module $module ) {
		$this->module = $module;
	}

	public function calculator(): RewardsCalculator {
		if ( ! $this->calc ) {
			$tiers      = (array) apply_filters( 'pagapress_sidecart_reward_tiers', RewardsCalculator::from_settings( \PagaPress\Settings::module( 'sidecart' ) ) );
			$this->calc = new RewardsCalculator( $tiers );
		}
		return $this->calc;
	}

	public function enabled(): bool {
		return (bool) $this->module->option( 'rewards_enabled' ) && $this->calculator()->has_tiers();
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
			return $tier['label'];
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
		$state = $this->calculator()->evaluate( $this->amount() );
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
		$allowed = array_filter( (array) $this->module->option( 'rewards_shipping_methods' ) );
		$skip    = (array) apply_filters( 'pagapress_sidecart_free_shipping_excluded_methods', array( 'local_pickup', 'pickup_location' ) );
		foreach ( $rates as $rate ) {
			if ( ! is_object( $rate ) || ! method_exists( $rate, 'get_method_id' ) ) {
				continue;
			}
			$method = (string) $rate->get_method_id();
			if ( in_array( $method, $skip, true ) || ( $allowed && ! in_array( $method, $allowed, true ) ) ) {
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
			$product = wc_get_product( (int) $product_id );
			if ( ! $product || ! $product->is_purchasable() || ! $product->is_in_stock() || $product->is_type( array( 'variable', 'grouped', 'external' ) ) ) {
				continue;
			}
			$parent    = $product->get_parent_id() ? $product->get_parent_id() : $product->get_id();
			$variation = $product->is_type( 'variation' ) ? wc_get_product_variation_attributes( $product->get_id() ) : array();
			if ( in_array( '', array_map( 'strval', $variation ), true ) ) {
				continue;
			}
			$added = $cart->add_to_cart( $parent, 1, $product->is_type( 'variation' ) ? $product->get_id() : 0, $variation, array( self::GIFT_KEY => (int) $index ) );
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
