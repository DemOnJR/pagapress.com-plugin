<?php
/**
 * PagaPress-managed virtual coupons: one per promotion (`pagapress-promo-{id}`) plus API discounts (`pagapress-{id}`,
 * e.g. the side cart rewards bar). No coupon posts are created (`woocommerce_get_shop_coupon_data`).
 *
 * - Applied / removed silently through `WC_Cart::set_applied_coupons()` inside the totals pass (no nested
 *   recalculation, no "coupon applied" notices).
 * - Rule coupons use the custom type `pagapress_promo`, whose per-line amounts come from the engine through
 *   `woocommerce_coupon_get_discount_amount`; WooCommerce caps each line at its remaining price and computes
 *   tax on the discounted line totals (correct for prices entered with or without tax).
 * - Codes cannot be typed by customers: the data filter only answers for codes the engine applies right now.
 * - Classic cart/checkout hide the remove link; a code the customer removes anyway (block "×", side cart)
 *   stays removed for the rest of the session.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Promotions;

defined( 'ABSPATH' ) || exit;

final class VirtualCoupons {

	const TYPE          = 'pagapress_promo';
	const S_VIRTUAL     = 'pagapress_promo_virtual';
	const S_DISMISSED   = 'pagapress_promo_dismissed';
	const S_ENTRIES     = 'pagapress_promo_entries';
	const ORDER_ITEM_KEY = '_pagapress_promo_coupons';

	/** @var array<string,array> code => entry for this request */
	private $entries = array();

	/** @var array<string,array> rule coupons from the last engine run (code => entry) */
	private $rule_entries = array();

	/** @var bool */
	private $recalculating = false;

	/** @var bool */
	private $loaded_session = false;

	public function hooks(): void {
		add_filter( 'woocommerce_coupon_discount_types', array( $this, 'types' ) );
		add_filter( 'woocommerce_get_shop_coupon_data', array( $this, 'coupon_data' ), 10, 3 );
		add_filter( 'woocommerce_coupon_is_valid_for_product', array( $this, 'valid_for_product' ), 10, 4 );
		add_filter( 'woocommerce_coupon_get_discount_amount', array( $this, 'discount_amount' ), 10, 5 );
		add_filter( 'woocommerce_cart_totals_coupon_label', array( $this, 'label' ), 10, 2 );
		add_filter( 'woocommerce_cart_totals_coupon_html', array( $this, 'coupon_html' ), 10, 3 );
		add_filter( 'woocommerce_apply_individual_use_coupon', array( $this, 'keep_ours' ), 10, 3 );
		add_action( 'woocommerce_removed_coupon', array( $this, 'removed' ) );
		add_action( 'woocommerce_before_calculate_totals', array( $this, 'open_pass' ), 1 );
		add_action( 'woocommerce_after_calculate_totals', array( $this, 'close_pass' ), 5 );
		add_filter( 'pagapress_sidecart_rewards_amount', array( $this, 'sidecart_amount' ), 10, 2 );
		add_filter( 'pagapress_sidecart_percents_off', array( $this, 'sidecart_percents' ), 10, 2 );
		add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'line_item_meta' ), 20, 4 );
	}

	/* ------------------------------------------------------------------ type + data */

	public function types( $types ) {
		$types = is_array( $types ) ? $types : array();
		// Not offered when editing a real coupon.
		if ( is_admin() && ! wp_doing_ajax() && function_exists( 'get_current_screen' ) ) {
			$screen = get_current_screen();
			if ( $screen && 'shop_coupon' === $screen->post_type ) {
				return $types;
			}
		}
		$types[ self::TYPE ] = __( 'Paga promotion (automatic)', 'paga' );
		return $types;
	}

	/**
	 * @param mixed      $data   False or data from another filter.
	 * @param mixed      $code   Code.
	 * @param \WC_Coupon $coupon Coupon being read.
	 */
	public function coupon_data( $data, $code = '', $coupon = null ) {
		if ( false !== $data && null !== $data ) {
			return $data;
		}
		if ( ! is_string( $code ) || ! Api::is_pagapress_code( $code ) ) {
			return $data;
		}
		$entry = $this->entry( wc_format_coupon_code( $code ) );
		if ( ! $entry ) {
			return $data;
		}
		return array(
			'code'                 => $entry['code'],
			'discount_type'        => $entry['discount_type'],
			'amount'               => (float) $entry['amount'],
			'individual_use'       => false,
			'usage_limit'          => 0,
			'usage_limit_per_user' => 0,
			'free_shipping'        => false,
			'exclude_sale_items'   => false,
			'description'          => $entry['label'],
			'virtual'              => true,
		);
	}

	/** Entry for an applied code: this request, else the last pass stored in the session. */
	public function entry( string $code ): ?array {
		if ( isset( $this->entries[ $code ] ) ) {
			return $this->entries[ $code ];
		}
		if ( ! $this->loaded_session && function_exists( 'WC' ) && WC()->session ) {
			$this->loaded_session = true;
			$stored               = WC()->session->get( self::S_ENTRIES );
			if ( is_array( $stored ) ) {
				$this->entries = array_merge( $stored, $this->entries );
			}
		}
		return $this->entries[ $code ] ?? null;
	}

	public function valid_for_product( $valid, $product = null, $coupon = null, $values = array() ) {
		if ( $coupon instanceof \WC_Coupon && $coupon->is_type( self::TYPE ) ) {
			return true;
		}
		return $valid;
	}

	/**
	 * Promotions are worked out in the shop's own currency. A currency switcher that changes prices only when they are read
	 * makes the product cost more or less in the cart: the discount has to change with it.
	 *
	 * @param mixed $product Product of the cart line.
	 */
	public static function converted( $product ): float {
		if ( ! $product instanceof \WC_Product || get_woocommerce_currency() === \PagaPress\Admin\ToolStats::main_currency() ) {
			return 1.0;
		}
		$stored = (float) $product->get_price( 'edit' );
		$shown  = (float) $product->get_price();
		return $stored > 0 && $shown > 0 ? $shown / $stored : 1.0;
	}

	/**
	 * Per-line amount for rule coupons. In the cart `$item` is the cart item array; when an order is
	 * recalculated in the admin it is a WC_Order_Item_Product carrying the amounts saved at checkout.
	 */
	public function discount_amount( $discount, $discounting_amount = 0, $item = null, $single = false, $coupon = null ) {
		if ( ! $coupon instanceof \WC_Coupon || ! $coupon->is_type( self::TYPE ) ) {
			return $discount;
		}
		$code = $coupon->get_code();
		$line = 0.0;
		$qty  = 1;
		if ( is_array( $item ) ) {
			$entry = $this->entry( $code );
			$key   = (string) ( $item['key'] ?? '' );
			$line  = $entry ? (float) ( $entry['lines'][ $key ] ?? 0 ) : 0.0;
			$line *= self::converted( $item['data'] ?? null );
			$qty   = max( 1, (int) ( $item['quantity'] ?? 1 ) );
		} elseif ( $item instanceof \WC_Order_Item_Product ) {
			$saved = (array) $item->get_meta( self::ORDER_ITEM_KEY );
			$line  = (float) ( $saved[ $code ] ?? 0 );
			$qty   = max( 1, (int) $item->get_quantity() );
		}
		$amount = $single ? $line / $qty : $line;
		return max( 0.0, min( (float) $discounting_amount > 0 ? (float) $discounting_amount : $amount, $amount ) );
	}

	public function label( $label, $coupon = null ) {
		if ( $coupon instanceof \WC_Coupon && Api::is_pagapress_code( $coupon->get_code() ) ) {
			$entry = $this->entry( $coupon->get_code() );
			if ( $entry ) {
				return esc_html( (string) apply_filters( 'pagapress_promotions_coupon_label', Display::label( (int) ( $entry['rule'] ?? 0 ), (string) $entry['label'] ), $entry ) );
			}
		}
		return $label;
	}

	public function coupon_html( $html, $coupon = null, $discount_html = '' ) {
		if ( $coupon instanceof \WC_Coupon && Api::is_pagapress_code( $coupon->get_code() ) && '' !== (string) $discount_html ) {
			return $discount_html; // No remove link.
		}
		return $html;
	}

	/** An individual-use manual coupon must not remove ours (the engine decides per rule). */
	public function keep_ours( $keep, $the_coupon = null, $applied = array() ) {
		$keep = is_array( $keep ) ? $keep : array();
		foreach ( (array) $applied as $code ) {
			if ( Api::is_pagapress_code( (string) $code ) ) {
				$keep[] = $code;
			}
		}
		return $keep;
	}

	/** Customer removed one of our codes (block ×, side cart, ?remove_coupon=): keep it removed this session. */
	public function removed( $code ): void {
		$code = wc_format_coupon_code( (string) $code );
		if ( ! Api::is_pagapress_code( $code ) || doing_action( 'woocommerce_check_cart_items' ) || ! WC()->session ) {
			return;
		}
		$dismissed = (array) WC()->session->get( self::S_DISMISSED, array() );
		if ( ! in_array( $code, $dismissed, true ) ) {
			$dismissed[] = $code;
			WC()->session->set( self::S_DISMISSED, $dismissed );
			do_action( 'pagapress_promotions_coupon_dismissed', $code );
		}
		unset( $this->entries[ $code ] );
	}

	public function dismissed(): array {
		return function_exists( 'WC' ) && WC()->session ? (array) WC()->session->get( self::S_DISMISSED, array() ) : array();
	}

	/* ------------------------------------------------------------------ pass */

	public function open_pass(): void {
		Api::open_pass();
	}

	/**
	 * Rule coupons from the engine (CartBridge calls this right before sync()).
	 *
	 * @param array $coupons Engine result 'coupons'.
	 */
	public function set_rule_coupons( array $coupons ): void {
		$this->rule_entries = array();
		foreach ( $coupons as $id => $c ) {
			$code                        = Api::rule_code( (int) $id );
			$this->rule_entries[ $code ] = array(
				'code'          => $code,
				'source'        => 'rule',
				'rule'          => (int) $id,
				'label'         => (string) $c['label'],
				'discount_type' => self::TYPE,
				'amount'        => (float) $c['total'],
				'lines'         => (array) $c['lines'],
				'off'           => (float) ( $c['off'] ?? 0 ),
			);
		}
	}

	/**
	 * Make the cart's applied PagaPress codes match the wanted set (silently).
	 *
	 * @param \WC_Cart $cart Cart.
	 */
	public function sync( $cart ): void {
		$wanted = $this->rule_entries;
		$api    = WC()->session ? (array) WC()->session->get( self::S_VIRTUAL, array() ) : array();
		foreach ( $api as $id => $v ) {
			$code            = Api::code( (string) $id );
			$wanted[ $code ] = array(
				'code'          => $code,
				'source'        => 'api',
				'rule'          => 0,
				'id'            => (string) $id,
				'label'         => (string) $v['label'],
				'discount_type' => 'percent' === $v['type'] ? 'percent' : 'fixed_cart',
				'amount'        => (float) $v['amount'],
				'lines'         => array(),
			);
		}
		$wanted = (array) apply_filters( 'pagapress_promotions_virtual_coupons', $wanted, $cart );
		foreach ( $this->dismissed() as $code ) {
			unset( $wanted[ $code ] );
		}
		$this->entries        = $wanted;
		$this->loaded_session = true;

		$applied = array_map( 'strval', (array) $cart->get_applied_coupons() );
		$next    = array();
		foreach ( $applied as $code ) {
			if ( ! Api::is_pagapress_code( $code ) || isset( $wanted[ $code ] ) ) {
				$next[] = $code;
			}
		}
		foreach ( array_keys( $wanted ) as $code ) {
			if ( ! in_array( $code, $next, true ) ) {
				$next[] = $code;
			}
		}
		if ( $next !== $applied ) {
			$cart->set_applied_coupons( $next );
		}
	}

	/** Remove every rule coupon (safety valve), keeping API discounts. */
	public function drop_rule_coupons( $cart ): void {
		$this->rule_entries = array();
		$this->sync( $cart );
	}

	/**
	 * End of a totals pass: if the API registrations changed, store them and run ONE more pass so the
	 * coupon is part of this response.
	 *
	 * @param \WC_Cart $cart Cart.
	 */
	public function close_pass( $cart ): void {
		$registered = Api::close_pass();
		if ( ! $cart || ! function_exists( 'WC' ) || ! WC()->session ) {
			return;
		}
		$stored = (array) WC()->session->get( self::S_VIRTUAL, array() );
		if ( self::same( $stored, $registered ) ) {
			return;
		}
		WC()->session->set( self::S_VIRTUAL, $registered );
		if ( $this->recalculating ) {
			return; // Max one extra pass; the next request converges.
		}
		$this->recalculating = true;
		try {
			$cart->calculate_totals();
		} finally {
			$this->recalculating = false;
		}
	}

	private static function same( array $a, array $b ): bool {
		ksort( $a );
		ksort( $b );
		return wp_json_encode( $a ) === wp_json_encode( $b );
	}

	/** Entries currently applied (code => entry). */
	public function current(): array {
		return $this->entries;
	}

	/** Side cart "after discounts" basis must not count its own reward coupon. */
	public function sidecart_amount( $amount, $cart = null ) {
		if ( ! $cart || 'after_discounts' !== \PagaPress\Settings::get( 'sidecart', 'rewards_basis' ) ) {
			return $amount;
		}
		$ex_tax = ! $cart->display_prices_including_tax();
		foreach ( $this->entries as $code => $entry ) {
			if ( 'api' === $entry['source'] && $cart->has_discount( $code ) ) {
				$amount += (float) $cart->get_coupon_discount_amount( $code, $ex_tax );
			}
		}
		return $amount;
	}

	/**
	 * Percentages that promotions also take off what the shopper still adds. They come off one after another.
	 *
	 * @param float[]  $percents Percentages.
	 * @param \WC_Cart $cart     Cart.
	 */
	public function sidecart_percents( $percents, $cart = null ): array {
		$left = 1.0;
		foreach ( $this->entries as $code => $entry ) {
			if ( $cart && ! empty( $entry['off'] ) && $cart->has_discount( $code ) ) {
				$left *= 1 - min( 100.0, (float) $entry['off'] ) / 100;
			}
		}
		$percents = (array) $percents;
		if ( $left < 1 ) {
			$percents[] = 100 * ( 1 - $left );
		}
		return $percents;
	}

	/** Persist per-line rule coupon amounts on order items (admin recalculation keeps them). */
	public function line_item_meta( $item, $cart_item_key, $values = array(), $order = null ): void {
		$saved = array();
		foreach ( $this->entries as $code => $entry ) {
			if ( 'rule' === $entry['source'] && ! empty( $entry['lines'][ $cart_item_key ] ) ) {
				$saved[ $code ] = (float) $entry['lines'][ $cart_item_key ] * self::converted( $values['data'] ?? null );
			}
		}
		if ( $saved && $item instanceof \WC_Order_Item_Product ) {
			$item->add_meta_data( self::ORDER_ITEM_KEY, $saved, true );
		}
	}

	/** Store entries in the session (CartBridge, after the pass). */
	public function persist(): void {
		if ( function_exists( 'WC' ) && WC()->session ) {
			WC()->session->set( self::S_ENTRIES, $this->entries ? $this->entries : null );
		}
	}
}
