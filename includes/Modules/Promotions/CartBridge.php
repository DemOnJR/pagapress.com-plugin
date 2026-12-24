<?php
/**
 * WooCommerce side of the engine: builds the CartContext, runs the engine once per totals pass and applies the
 * result with core APIs only.
 *
 * - Item prices: `set_price()` on `woocommerce_before_calculate_totals` @30, always from the original price
 *   kept in cart item data (`pagapress_promo_orig`), never from the current price, so discounts never compound.
 * - Coupon-phase rules (BOGO, cart): VirtualCoupons.
 * - Free shipping: `woocommerce_package_rates`.
 * - Free gifts: zero-price lines (`pagapress_promo_gift` = rule id), added/removed after the pass.
 * - Safety valve: an exception applies no promotions for that pass (logged), and nothing
 *   here may fatal the Store API.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Promotions;

use PagaPress\Gift;

defined( 'ABSPATH' ) || exit;

final class CartBridge {

	const GIFT_KEY   = 'pagapress_promo_gift';
	const ORIG_KEY   = 'pagapress_promo_orig';
	const SET_KEY    = 'pagapress_promo_set';
	const RULES_KEY  = 'pagapress_promo_rules';
	const S_CODES    = 'pagapress_promo_codes';
	const S_STATE    = 'pagapress_promo_state';
	const S_GIFTS_NO = 'pagapress_promo_gifts_dismissed';
	const SLOW_MS    = 50.0;

	/** @var Module */
	private $module;

	/** @var VirtualCoupons */
	private $coupons;

	/** @var array|null Last engine result in this request. */
	private $result = null;

	/** @var array<string,array> memo signature => result */
	private $memo = array();

	/** @var bool A slow evaluation was logged in this request. */
	private $slow_logged = false;

	/** @var bool */
	private $running = false;

	/** @var bool */
	private $syncing_gifts = false;

	/** @var array<string,float> rate id => shipping saved (display tax mode) */
	private $ship_saved = array();

	public function __construct( Module $module, VirtualCoupons $coupons ) {
		$this->module  = $module;
		$this->coupons = $coupons;
	}

	public function hooks(): void {
		add_action( 'woocommerce_before_calculate_totals', array( $this, 'before_totals' ), 30 );
		add_action( 'woocommerce_after_calculate_totals', array( $this, 'after_totals' ), 30 );
		add_action( 'woocommerce_after_calculate_totals', array( $this, 'save_state' ), 60 );
		add_action( 'woocommerce_cart_loaded_from_session', array( $this, 'loaded_from_session' ), 30 );
		add_action( 'woocommerce_check_cart_items', array( Gift::class, 'refresh' ), 0 );
		add_action( 'woocommerce_checkout_update_order_review', array( $this, 'guest_email' ), 5 );
		add_filter( 'woocommerce_cart_shipping_packages', array( $this, 'shipping_packages' ), 30 );
		add_filter( 'woocommerce_package_rates', array( $this, 'package_rates' ), 110, 2 );

		// Gift lines: quantity locked, not removable in classic, tracked when removed anyway.
		add_filter( 'woocommerce_cart_item_quantity', array( $this, 'gift_quantity' ), 30, 3 );
		add_filter( 'woocommerce_cart_item_remove_link', array( $this, 'gift_remove_link' ), 30, 2 );
		add_filter( 'woocommerce_store_api_product_quantity_editable', array( $this, 'gift_qty_editable' ), 10, 3 );
		add_filter( 'woocommerce_get_item_data', array( $this, 'gift_item_data' ), 10, 2 );
		add_filter( 'pagapress_sidecart_item_qty_locked', array( $this, 'gift_locked' ), 10, 2 );
		add_filter( 'pagapress_sidecart_item_removable', array( $this, 'gift_removable' ), 10, 2 );
		add_action( 'woocommerce_remove_cart_item', array( $this, 'gift_removed' ), 10, 2 );
	}

	public function result(): ?array {
		return $this->result;
	}

	/* ------------------------------------------------------------------ main pass */

	/** @param \WC_Cart $cart Cart. */
	public function before_totals( $cart ): void {
		if ( $this->running || ! $cart instanceof \WC_Cart || ( is_admin() && ! wp_doing_ajax() && ! defined( 'REST_REQUEST' ) ) ) {
			return;
		}
		$this->running = true;
		try {
			$this->ship_saved = array();
			$ctx              = $this->context( $cart );
			$sig              = $ctx->signature() . '|' . ( Repository::compiled()['hash'] ?? '' );
			if ( isset( $this->memo[ $sig ] ) ) {
				$result = $this->memo[ $sig ];
			} else {
				$t0     = microtime( true );
				$result = ( new Engine( $this->engine_options() ) )->run( $ctx, (array) ( Repository::compiled()['rules'] ?? array() ) );
				$ms     = ( microtime( true ) - $t0 ) * 1000;
				if ( ! $this->slow_logged && $ms > (float) apply_filters( 'pagapress_promotions_budget_ms', self::SLOW_MS ) ) {
					$this->slow_logged = true; // The customer still gets the discount: a busy server must not change prices.
					Module::log( sprintf( 'Promotions took %.1f ms to work out.', $ms ), 'warning' );
				}
				$result               = (array) apply_filters( 'pagapress_promotions_result', $result, $ctx, $cart );
				$this->memo[ $sig ] = $result;
			}
			$this->apply_prices( $cart, $result );
			$this->coupons->set_rule_coupons( (array) $result['coupons'] );
			$this->coupons->sync( $cart );
			$this->result = $result;
			do_action( 'pagapress_promotions_evaluated', $result, $ctx, $cart );
		} catch ( \Throwable $e ) {
			$this->fail( $cart, $e );
		} finally {
			$this->running = false;
		}
	}

	public function engine_options(): array {
		return (array) apply_filters(
			'pagapress_promotions_engine_options',
			array(
				'line_strategy'     => (string) $this->module->get( 'line_strategy' ),
				'floor_percent'     => (float) $this->module->get( 'floor_percent' ),
				'max_order_percent' => (float) $this->module->get( 'max_order_percent' ),
			)
		);
	}

	/** Safety valve: original prices, no rule coupons, no shipping/gift changes; log + admin notice. */
	private function fail( $cart, \Throwable $e ): void {
		$this->result = null;
		try {
			foreach ( $cart->get_cart() as $key => $item ) {
				if ( isset( $item[ self::ORIG_KEY ], $item['data'] ) && is_object( $item['data'] ) && empty( $item[ self::GIFT_KEY ] ) ) {
					$item['data']->set_price( (float) $item[ self::ORIG_KEY ] );
					unset( $cart->cart_contents[ $key ][ self::SET_KEY ], $cart->cart_contents[ $key ][ self::RULES_KEY ] );
				}
			}
			$this->coupons->drop_rule_coupons( $cart );
		} catch ( \Throwable $ignored ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement
		}
		Module::log( 'Promotions skipped for this pass: ' . $e->getMessage(), 'error' );
		update_option(
			'pagapress_promotions_last_error',
			array(
				'time'    => time(),
				'message' => substr( $e->getMessage(), 0, 300 ),
			),
			false
		);
		do_action( 'pagapress_promotions_failed', $e );
	}

	/** Build the engine input from the cart. */
	public function context( \WC_Cart $cart ): CartContext {
		$lines    = array();
		$subtotal = 0.0;
		$switched = false; // Does a currency switcher convert prices by itself, after us?
		foreach ( $cart->get_cart() as $key => $item ) {
			$product = $item['data'] ?? null;
			if ( ! $product instanceof \WC_Product ) {
				continue;
			}
			$gift = ! empty( $item[ self::GIFT_KEY ] ) || ! empty( $item['pagapress_gift'] );
			$bump = ! empty( $item['pagapress_bump_id'] );
			$orig = $gift || $bump ? (float) $product->get_price( 'edit' ) : $this->capture_original( $cart, (string) $key, $item );
			if ( $gift && ! empty( $item[ self::GIFT_KEY ] ) ) {
				$orig = (float) ( $item[ self::ORIG_KEY ] ?? $orig );
			}
			$switched = $switched || abs( VirtualCoupons::converted( $product ) - 1 ) > 0.001;
			$qty     = (int) $item['quantity'];
			$regular = (float) $product->get_regular_price( 'edit' );
			$lines[ (string) $key ] = array(
				'product_id'   => (int) $item['product_id'],
				'variation_id' => (int) ( $item['variation_id'] ?? 0 ),
				'qty'          => $qty,
				'price'        => $gift ? 0.0 : $orig,
				'regular'      => $regular > 0 ? $regular : $orig,
				'on_sale'      => $product->is_on_sale( 'edit' ),
				'categories'   => self::categories( $product ),
				'subscription' => self::is_subscription( $product ),
				'gift'         => $gift,
				'bump'         => $bump,
			);
			if ( ! $gift ) {
				$subtotal += (float) wc_get_price_to_display(
					$product,
					array(
						'price'           => $orig,
						'qty'             => $qty,
						'display_context' => 'cart',
					)
				);
			}
		}

		$user     = function_exists( 'wp_get_current_user' ) ? wp_get_current_user() : null;
		$user_id  = $user ? (int) $user->ID : 0;
		$customer = WC()->customer;
		$email    = $customer ? (string) $customer->get_billing_email() : '';
		if ( '' === $email && $user_id ) {
			$email = (string) $user->user_email;
		}

		$manual = array();
		$indiv  = false;
		foreach ( (array) $cart->get_applied_coupons() as $code ) {
			if ( Api::is_pagapress_code( (string) $code ) ) {
				continue;
			}
			$manual[] = (string) $code;
			$coupon   = new \WC_Coupon( (string) $code );
			if ( $coupon->get_individual_use() ) {
				$indiv = true;
			}
		}

		$currency = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '';
		$data     = array(
			'lines'          => $lines,
			'subtotal'       => $subtotal,
			'customer'       => array(
				'logged_in' => $user_id > 0,
				'user_id'   => $user_id,
				'roles'     => $user ? array_values( (array) $user->roles ) : array(),
				'email'     => $email,
			),
			'history'        => static function () use ( $user_id, $email ) {
				return CustomerHistory::get( $user_id, $email );
			},
			'uses'           => static function ( int $rule_id ) use ( $user_id, $email ) {
				return Limits::used( $rule_id, $user_id, $email, Limits::own_open_orders() );
			},
			'country'        => $customer ? (string) $customer->get_billing_country() : '',
			'coupons'        => $manual,
			'individual_use' => $indiv,
			'promo_codes'    => WC()->session ? (array) WC()->session->get( self::S_CODES, array() ) : array(),
			'now'            => time(),
			'timezone'       => function_exists( 'wp_timezone_string' ) ? wp_timezone_string() : 'UTC',
			'rate'           => $switched ? 1.0 : (float) apply_filters( 'pagapress_promotions_currency_rate', 1.0, $currency ), // Twice would be wrong.
			'decimals'       => wc_get_price_decimals(),
			'currency'       => $currency,
		);
		return CartContext::from_array( (array) apply_filters( 'pagapress_promotions_context', $data, $cart ) );
	}

	/**
	 * Every category a product is in, also those around them. A variation has the categories of its product.
	 *
	 * @return int[]
	 */
	public static function categories( \WC_Product $product ): array {
		$parent = (int) $product->get_parent_id();
		return array_map( 'intval', wc_get_product_cat_ids( $parent ? $parent : (int) $product->get_id() ) );
	}

	/** Does a running promotion ask who the shopper is and what they ordered before? For a guest only the email address tells. */
	public static function needs_email(): bool {
		foreach ( (array) ( Repository::compiled()['rules'] ?? array() ) as $rule ) {
			if ( RuleSchema::needs_history( $rule ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The address a guest just typed at the classic checkout: a discount for first orders must not show there and be gone when
	 * the order is placed. WooCommerce saves the customer right after this.
	 *
	 * @param mixed $posted The checkout form as a query string.
	 */
	public function guest_email( $posted ): void {
		if ( is_user_logged_in() || ! WC()->customer || ! self::needs_email() ) {
			return;
		}
		wp_parse_str( (string) $posted, $form );
		$email = isset( $form['billing_email'] ) && is_string( $form['billing_email'] ) ? sanitize_email( $form['billing_email'] ) : '';
		if ( is_email( $email ) ) {
			WC()->customer->set_billing_email( $email );
		}
	}

	/**
	 * Carts keep what promotions put in them. While promotions are off nothing makes a gift free, and nobody knows the codes:
	 * take both out before the shopper pays for the gift or reads that a coupon does not exist.
	 *
	 * @param mixed $cart Cart.
	 */
	public static function clear( $cart ): void {
		if ( ! $cart instanceof \WC_Cart ) {
			return;
		}
		$changed = false;
		foreach ( $cart->cart_contents as $key => $item ) {
			if ( self::is_gift( $item ) ) {
				unset( $cart->cart_contents[ $key ] );
				$changed = true;
			}
		}
		$codes = (array) $cart->get_applied_coupons();
		$other = array_values(
			array_filter(
				$codes,
				static function ( $code ) {
					return ! Api::is_pagapress_code( (string) $code );
				}
			)
		);
		if ( count( $other ) < count( $codes ) ) {
			$cart->set_applied_coupons( $other );
			$changed = true;
		}
		if ( $changed ) {
			$cart->calculate_totals();
		}
	}

	/**
	 * The price before PagaPress: if the product still carries the price we set in an earlier pass of this
	 * request, reuse the stored original; otherwise (fresh object from the session, a multi-currency or
	 * add-on plugin changed it) capture the current price.
	 */
	private function capture_original( \WC_Cart $cart, string $key, array $item ): float {
		$product = $item['data'];
		$current = (float) $product->get_price( 'edit' );
		if ( isset( $item[ self::SET_KEY ], $item[ self::ORIG_KEY ] ) && abs( $current - (float) $item[ self::SET_KEY ] ) < 0.0000001 ) {
			return (float) $item[ self::ORIG_KEY ];
		}
		$cart->cart_contents[ $key ][ self::ORIG_KEY ] = $current;
		unset( $cart->cart_contents[ $key ][ self::SET_KEY ] );
		return $current;
	}

	private function apply_prices( \WC_Cart $cart, array $result ): void {
		foreach ( $cart->get_cart() as $key => $item ) {
			$product = $item['data'] ?? null;
			if ( ! $product instanceof \WC_Product || ! empty( $item['pagapress_bump_id'] ) || ! empty( $item['pagapress_gift'] ) ) {
				continue;
			}
			if ( ! empty( $item[ self::GIFT_KEY ] ) ) {
				if ( ! isset( $item[ self::ORIG_KEY ] ) ) {
					$cart->cart_contents[ $key ][ self::ORIG_KEY ] = (float) $product->get_price( 'edit' );
				}
				$product->set_price( 0 );
				// WooCommerce refuses an order with two of a product that is sold one per order.
				$qty = $product->is_sold_individually() ? 1 : (int) ( $item[ self::GIFT_KEY . '_qty' ] ?? 0 );
				if ( $qty && (int) $item['quantity'] !== $qty ) {
					$cart->cart_contents[ $key ]['quantity'] = $qty;
				}
				continue;
			}
			$line = $result['lines'][ $key ] ?? null;
			if ( ! $line ) {
				continue;
			}
			$price = (float) $line['price'];
			if ( abs( (float) $product->get_price( 'edit' ) - $price ) > 0.0000001 ) {
				$product->set_price( $price );
			}
			if ( $price < (float) $line['orig'] - 0.0000001 ) {
				$cart->cart_contents[ $key ][ self::SET_KEY ]   = $price;
				$cart->cart_contents[ $key ][ self::RULES_KEY ] = array_keys( (array) $line['rules'] );
			} else {
				$cart->cart_contents[ $key ][ self::SET_KEY ] = $price;
				unset( $cart->cart_contents[ $key ][ self::RULES_KEY ] );
			}
		}
	}

	/**
	 * Mini cart / fragments rendered from the session without a totals pass: show the last computed prices
	 * when the original price is unchanged.
	 *
	 * @param \WC_Cart $cart Cart.
	 */
	public function loaded_from_session( $cart ): void {
		if ( ! $cart instanceof \WC_Cart ) {
			return;
		}
		foreach ( $cart->get_cart() as $item ) {
			$product = $item['data'] ?? null;
			if ( ! $product instanceof \WC_Product ) {
				continue;
			}
			if ( ! empty( $item[ self::GIFT_KEY ] ) ) {
				$product->set_price( 0 );
			} elseif ( isset( $item[ self::SET_KEY ], $item[ self::ORIG_KEY ] ) && abs( (float) $product->get_price( 'edit' ) - (float) $item[ self::ORIG_KEY ] ) < 0.0000001 ) {
				$product->set_price( (float) $item[ self::SET_KEY ] );
			}
		}
	}

	/* ------------------------------------------------------------------ shipping */

	public function shipping_packages( $packages ) {
		$ship = $this->result['shipping'] ?? null;
		foreach ( (array) $packages as $i => $p ) {
			$packages[ $i ]['pagapress_promo_ship'] = $ship ? $ship['rule'] . ':' . $ship['value'] . ':' . implode( ',', $ship['methods'] ) : '';
		}
		return $packages;
	}

	/**
	 * @param \WC_Shipping_Rate[] $rates   Rates.
	 * @param array               $package Package.
	 */
	public function package_rates( $rates, $package = array() ) {
		$ship = $this->result['shipping'] ?? null;
		if ( ! $ship || ! is_array( $rates ) ) {
			return $rates;
		}
		try {
			$skip = (array) apply_filters( 'pagapress_promotions_free_shipping_excluded_methods', array( 'local_pickup', 'pickup_location' ) );
			$pct  = min( 100.0, (float) $ship['value'] ) / 100;
			$incl = WC()->cart && WC()->cart->display_prices_including_tax();
			foreach ( $rates as $rate_id => $rate ) {
				if ( ! $rate instanceof \WC_Shipping_Rate ) {
					continue;
				}
				$method = (string) $rate->get_method_id();
				if ( $ship['methods'] ? ! in_array( $method, $ship['methods'], true ) && ! in_array( (string) $rate_id, $ship['methods'], true ) : in_array( $method, $skip, true ) ) {
					continue;
				}
				$cost  = (float) $rate->get_cost();
				$taxes = (array) $rate->get_taxes();
				if ( $cost <= 0 ) {
					continue;
				}
				$saved = $cost * $pct + ( $incl ? array_sum( $taxes ) * $pct : 0 );
				$rate->set_cost( $pct >= 1 ? 0 : wc_format_decimal( $cost * ( 1 - $pct ), wc_get_price_decimals() ) );
				$rate->set_taxes(
					$pct >= 1 ? array() : array_map(
						static function ( $t ) use ( $pct ) {
							return (float) $t * ( 1 - $pct );
						},
						$taxes
					)
				);
				$this->ship_saved[ (string) $rate_id ] = round( $saved, wc_get_price_decimals() );
			}
			// Woo caches package rates in the session; keep what we saved for later passes.
			if ( WC()->session ) {
				WC()->session->set( 'pagapress_promo_ship_saved', $this->ship_saved );
			}
		} catch ( \Throwable $e ) {
			Module::log( 'Shipping promotion failed: ' . $e->getMessage(), 'error' );
		}
		return $rates;
	}

	/* ------------------------------------------------------------------ gifts */

	/** @param \WC_Cart $cart Cart. */
	public function after_totals( $cart ): void {
		if ( $this->syncing_gifts || ! $cart instanceof \WC_Cart || null === $this->result || ( is_admin() && ! wp_doing_ajax() && ! defined( 'REST_REQUEST' ) ) ) {
			return;
		}
		$this->syncing_gifts = true;
		try {
			$wanted    = (array) $this->result['gifts'];
			$dismissed = WC()->session ? (array) WC()->session->get( self::S_GIFTS_NO, array() ) : array();
			foreach ( $dismissed as $rule_id ) {
				unset( $wanted[ (int) $rule_id ] );
			}
			$current = array();
			foreach ( $cart->get_cart() as $key => $item ) {
				if ( ! empty( $item[ self::GIFT_KEY ] ) ) {
					$current[ (int) $item[ self::GIFT_KEY ] ][] = $key;
				}
			}
			foreach ( $current as $rule_id => $keys ) {
				$gift = $this->gift( $wanted[ $rule_id ] ?? null, (int) $rule_id, $cart );
				foreach ( $keys as $n => $key ) {
					$item = $cart->get_cart_item( $key );
					if ( ! $gift || $gift->get_id() !== (int) ( $item['variation_id'] ? $item['variation_id'] : $item['product_id'] ) || $n > 0 ) {
						$cart->remove_cart_item( $key );
						unset( $current[ $rule_id ][ $n ] );
					}
				}
			}
			foreach ( $wanted as $rule_id => $gift ) {
				$product = empty( $current[ $rule_id ] ) ? $this->gift( $gift, (int) $rule_id, $cart ) : null;
				if ( ! $product ) {
					continue;
				}
				$variation = $product->is_type( 'variation' ) ? wc_get_product_variation_attributes( $product->get_id() ) : array();
				$parent    = $product->get_parent_id() ? $product->get_parent_id() : $product->get_id();
				$added     = $cart->add_to_cart(
					$parent,
					(int) $gift['qty'],
					$product->is_type( 'variation' ) ? $product->get_id() : 0,
					$variation,
					array(
						self::GIFT_KEY          => (int) $rule_id,
						self::GIFT_KEY . '_qty' => (int) $gift['qty'],
					)
				);
				if ( $added ) {
					do_action( 'pagapress_promotions_gift_added', $added, (int) $gift['product_id'], (int) $rule_id );
				}
			}
		} catch ( \Throwable $e ) {
			Module::log( 'Gift sync failed: ' . $e->getMessage(), 'error' );
		} finally {
			$this->syncing_gifts = false;
		}
	}

	/** The gift of a promotion, when this cart can have it. */
	private function gift( ?array $gift, int $rule_id, \WC_Cart $cart ): ?\WC_Product {
		return $gift ? Gift::for_cart(
			(int) $gift['product_id'],
			(int) $gift['qty'],
			$cart,
			static function ( $item ) use ( $rule_id ) {
				return (int) ( $item[ self::GIFT_KEY ] ?? 0 ) === $rule_id;
			}
		) : null;
	}

	public static function is_gift( $item ): bool {
		return is_array( $item ) && ! empty( $item[ self::GIFT_KEY ] );
	}

	public function gift_quantity( $html, $key = '', $item = array() ) {
		return self::is_gift( $item ) ? sprintf( '%d <input type="hidden" name="cart[%s][qty]" value="%d" />', (int) $item['quantity'], esc_attr( $key ), (int) $item['quantity'] ) : $html;
	}

	public function gift_remove_link( $link, $key = '' ) {
		$item = WC()->cart ? WC()->cart->get_cart_item( $key ) : array();
		return self::is_gift( $item ) ? '' : $link;
	}

	public function gift_qty_editable( $editable, $product = null, $item = array() ) {
		return self::is_gift( $item ) ? false : $editable;
	}

	public function gift_item_data( $data, $item = array() ) {
		if ( self::is_gift( $item ) ) {
			$data   = is_array( $data ) ? $data : array();
			$data[] = array(
				'key'     => __( 'Promotion', 'paga' ),
				'value'   => __( 'Free gift', 'paga' ),
				'display' => '',
			);
		}
		return $data;
	}

	public function gift_locked( $locked, $item = array() ) {
		return self::is_gift( $item ) ? true : $locked;
	}

	public function gift_removable( $removable, $item = array() ) {
		return self::is_gift( $item ) ? false : $removable;
	}

	/** The customer removed a gift anyway (e.g. block cart): do not re-add it this session. */
	public function gift_removed( $key, $cart = null ): void {
		if ( $this->syncing_gifts || ! $cart instanceof \WC_Cart || ! WC()->session ) {
			return;
		}
		$item = $cart->get_cart_item( $key );
		if ( self::is_gift( $item ) ) {
			$no   = (array) WC()->session->get( self::S_GIFTS_NO, array() );
			$no[] = (int) $item[ self::GIFT_KEY ];
			WC()->session->set( self::S_GIFTS_NO, array_values( array_unique( $no ) ) );
		}
	}

	/* ------------------------------------------------------------------ state for display */

	/**
	 * Savings summary in the display tax mode, stored in the session so pages and fragments rendered
	 * without a totals pass (and the order) can show it.
	 *
	 * @param \WC_Cart $cart Cart.
	 */
	public function save_state( $cart ): void {
		if ( ! $cart instanceof \WC_Cart || $this->running || $this->syncing_gifts || ! WC()->session ) {
			return;
		}
		try {
			WC()->session->set( self::S_STATE, $this->compute_state( $cart ) );
			$this->coupons->persist();
		} catch ( \Throwable $e ) {
			Module::log( 'Promotions state failed: ' . $e->getMessage(), 'error' );
		}
	}

	public function compute_state( \WC_Cart $cart ): array {
		$incl      = $cart->display_prices_including_tax();
		$items     = 0.0;
		$sale      = 0.0;
		$lines     = array();
		$with_sale = (bool) $this->module->get( 'savings_include_sale' );
		foreach ( $cart->get_cart() as $key => $item ) {
			$product = $item['data'] ?? null;
			if ( ! $product instanceof \WC_Product ) {
				continue;
			}
			$qty  = (int) $item['quantity'];
			$orig = (float) ( $item[ self::ORIG_KEY ] ?? $product->get_price( 'edit' ) );
			$now  = (float) $product->get_price( 'edit' );
			$args = array(
				'qty'             => $qty,
				'display_context' => 'cart',
			);
			if ( $orig > $now + 0.0000001 && ( isset( $item[ self::RULES_KEY ] ) || self::is_gift( $item ) ) ) {
				$saving = (float) wc_get_price_to_display( $product, $args + array( 'price' => $orig ) ) - (float) wc_get_price_to_display( $product, $args + array( 'price' => $now ) );
				$items += $saving;
				$lines[ $key ] = array(
					'orig'   => (float) wc_get_price_to_display( $product, array( 'price' => $orig, 'display_context' => 'cart' ) ),
					'saving' => round( $saving, wc_get_price_decimals() ),
					'rules'  => array_map( 'intval', (array) ( $item[ self::RULES_KEY ] ?? array() ) ),
					'gift'   => self::is_gift( $item ),
				);
			}
			$regular = (float) $product->get_regular_price( 'edit' );
			if ( $with_sale && $regular > $orig + 0.0000001 && ! self::is_gift( $item ) && empty( $item['pagapress_bump_id'] ) ) {
				$sale += (float) wc_get_price_to_display( $product, $args + array( 'price' => $regular ) ) - (float) wc_get_price_to_display( $product, $args + array( 'price' => $orig ) );
			}
		}
		$coupons = 0.0;
		$codes   = array();
		foreach ( $this->coupons->current() as $code => $entry ) {
			if ( $cart->has_discount( $code ) ) {
				$amount         = (float) $cart->get_coupon_discount_amount( $code, ! $incl );
				$coupons       += $amount;
				$codes[ $code ] = array(
					'label'  => (string) $entry['label'],
					'amount' => round( $amount, wc_get_price_decimals() ),
					'rule'   => (int) $entry['rule'],
				);
			}
		}
		$ship    = 0.0;
		$applied = $this->result ? (array) $this->result['applied'] : array();
		if ( $this->result && ! empty( $this->result['shipping'] ) ) {
			$saved_map = $this->ship_saved ? $this->ship_saved : ( WC()->session ? (array) WC()->session->get( 'pagapress_promo_ship_saved', array() ) : array() );
			$chosen    = WC()->session ? (array) WC()->session->get( 'chosen_shipping_methods', array() ) : array();
			foreach ( $chosen as $rate_id ) {
				$ship += (float) ( $saved_map[ (string) $rate_id ] ?? 0 );
			}
			$rule = (int) $this->result['shipping']['rule'];
			if ( isset( $applied[ $rule ] ) ) {
				$applied[ $rule ]['amount'] = round( $ship, wc_get_price_decimals() );
			}
		}
		foreach ( $cart->get_cart() as $key => $item ) {
			$rule = (int) ( $item[ self::GIFT_KEY ] ?? 0 );
			if ( $rule && isset( $applied[ $rule ], $lines[ $key ] ) ) {
				$applied[ $rule ]['amount'] = round( (float) $applied[ $rule ]['amount'] + (float) $lines[ $key ]['saving'], wc_get_price_decimals() );
			}
		}
		$d     = wc_get_price_decimals();
		$total = round( $items + $coupons + $ship + $sale, $d );
		$state = array(
			'total'     => $total,
			'items'     => round( $items, $d ),
			'sale'      => round( $sale, $d ),
			'coupons'   => round( $coupons, $d ),
			'shipping'  => round( $ship, $d ),
			'codes'     => $codes,
			'lines'     => $lines,
			'applied'   => $applied,
			'trace'     => $this->result ? self::compact_trace( (array) $this->result['trace'] ) : array(),
			'free_ship' => $this->result && ! empty( $this->result['shipping'] ),
			'currency'  => get_woocommerce_currency(),
		);
		return (array) apply_filters( 'pagapress_promotions_savings', $state, $cart );
	}

	public static function compact_trace( array $trace ): array {
		return array_map(
			static function ( $t ) {
				return array(
					'id'     => (int) $t['id'],
					'name'   => (string) $t['name'],
					'phase'  => (string) $t['phase'],
					'status' => (string) $t['status'],
					'reason' => (string) $t['reason'],
					'amount' => (float) $t['amount'],
				);
			},
			array_slice( $trace, 0, 100 )
		);
	}

	public static function is_subscription( \WC_Product $product ): bool {
		if ( class_exists( '\WC_Subscriptions_Product' ) && \WC_Subscriptions_Product::is_subscription( $product ) ) {
			return true;
		}
		return $product->is_type( array( 'subscription', 'variable-subscription', 'subscription_variation' ) );
	}
}
