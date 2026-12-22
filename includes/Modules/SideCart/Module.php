<?php
/**
 * Side cart module: accessible slide-out drawer, rewards bar, recommendations, floating button.
 *
 * The drawer shell is printed in wp_footer; its content is a Woo cart fragment (`div.pagapress-sc__contents`) delivered
 * through `woocommerce_add_to_cart_fragments`, so it stays in sync with themes' mini-carts and is lazy-filled.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\SideCart;

use PagaPress\Ajax;
use PagaPress\Assets;
use PagaPress\Context;
use PagaPress\Modules\AbstractModule;
use PagaPress\Templates;

defined( 'ABSPATH' ) || exit;

class Module extends AbstractModule {

	/** @var Rewards|null */
	private $rewards = null;

	/** @var bool|null */
	private $active_here = null;

	/** @var FastCheckout|null */
	private $fast = null;

	public function id(): string {
		return 'sidecart';
	}

	public function title(): string {
		return __( 'Side cart', 'paga' );
	}

	public function description(): string {
		return __( 'Accessible slide-out cart with quantity controls, coupons, a multi-tier rewards bar, recommendations, order bumps, an optional checkout inside the drawer and a Buy now button.', 'paga' );
	}

	public function block_support(): string {
		return 'full';
	}

	/** Public read access for helper classes. */
	public function option( string $key ) {
		return $this->opt( $key );
	}

	public function defaults(): array {
		$d = array(
			'enable_mobile'            => true,
			'auto_open'                => true,
			'floating_button'          => true,
			'button_position'          => 'right',
			'show_on_cart'             => true,
			'show_on_checkout'         => false,
			'coupon_form'              => true,
			'show_bumps'               => true,
			'title'                    => __( 'Your cart', 'paga' ),
			'rewards_enabled'          => true,
			'rewards_basis'            => 'before_discounts',
			'rewards_on_pages'         => false,
			'rewards_shipping_methods' => array(),
			'recs_enabled'             => true,
			'recs_title'               => __( 'You may also like', 'paga' ),
			'recs_fallback'            => 'upsells_then_products',
			'recs_products'            => array(),
			'recs_max'                 => 3,
			'checkout_mode'            => 'page',
			'buy_now'                  => false,
			'buy_now_label'            => __( 'Buy now', 'paga' ),
			'buy_now_empty_cart'       => false,
			'skip_cart'                => false,
		);
		for ( $i = 1; $i <= RewardsCalculator::MAX; $i++ ) {
			$d[ 'tier' . $i . '_amount' ] = 0;
			$d[ 'tier' . $i . '_type' ]   = '';
			$d[ 'tier' . $i . '_value' ]  = 0;
			$d[ 'tier' . $i . '_label' ]  = '';
		}
		return $d;
	}

	private function shipping_method_options(): array {
		$out = array();
		if ( function_exists( 'WC' ) && did_action( 'woocommerce_init' ) && WC()->shipping() ) {
			foreach ( WC()->shipping()->get_shipping_methods() as $id => $method ) {
				$out[ $id ] = $method->get_method_title();
			}
		}
		return $out;
	}

	public function fields(): array {
		$fields = array(
			array( 'key' => 'h_general', 'type' => 'heading', 'label' => __( 'Drawer', 'paga' ) ),
			array( 'key' => 'title', 'type' => 'text', 'label' => __( 'Drawer title', 'paga' ) ),
			array( 'key' => 'auto_open', 'type' => 'checkbox', 'label' => __( 'Open automatically after add to cart', 'paga' ) ),
			array( 'key' => 'enable_mobile', 'type' => 'checkbox', 'label' => __( 'Enable on mobile', 'paga' ), 'help' => __( 'When off, phones (under 768px) use your normal cart page.', 'paga' ) ),
			array( 'key' => 'floating_button', 'type' => 'checkbox', 'label' => __( 'Show floating cart button', 'paga' ), 'help' => __( 'Any element with the class pagapress-open-cart, or a link to #pagapress-cart, also opens the drawer.', 'paga' ) ),
			array(
				'key'     => 'button_position',
				'type'    => 'select',
				'label'   => __( 'Button position', 'paga' ),
				'options' => array(
					'right' => __( 'Bottom right', 'paga' ),
					'left'  => __( 'Bottom left', 'paga' ),
				),
			),
			array( 'key' => 'show_on_cart', 'type' => 'checkbox', 'label' => __( 'Use on the cart page', 'paga' ) ),
			array( 'key' => 'show_on_checkout', 'type' => 'checkbox', 'label' => __( 'Use on the checkout page', 'paga' ), 'help' => __( 'Off by default: the checkout already shows the order.', 'paga' ) ),
			array( 'key' => 'coupon_form', 'type' => 'checkbox', 'label' => __( 'Show coupon form', 'paga' ) ),
			array( 'key' => 'show_bumps', 'type' => 'checkbox', 'label' => __( 'Show order bumps placed in the "Side cart" position', 'paga' ), 'help' => __( 'Requires the Order bumps module.', 'paga' ) ),

			array( 'key' => 'h_fast', 'type' => 'heading', 'label' => __( 'Fast checkout', 'paga' ), 'help' => __( 'Drawer mode shows your real checkout page inside the drawer, so every payment gateway, shipping and field plugin keeps working. It falls back to the normal checkout page when the page cannot be shown in a frame.', 'paga' ) ),
			array(
				'key'     => 'checkout_mode',
				'type'    => 'select',
				'label'   => __( 'Checkout button', 'paga' ),
				'options' => array(
					'page'   => __( 'Go to the checkout page', 'paga' ),
					'drawer' => __( 'Open the checkout inside the drawer', 'paga' ),
				),
			),
			array( 'key' => 'buy_now', 'type' => 'checkbox', 'label' => __( 'Show a "Buy now" button on product pages', 'paga' ), 'help' => __( 'Simple and variable products. Adds the product (with the chosen variation and quantity) and goes straight to checkout, or opens the drawer checkout in drawer mode. Works without JavaScript.', 'paga' ) ),
			array( 'key' => 'buy_now_label', 'type' => 'text', 'label' => __( 'Buy now button label', 'paga' ) ),
			array( 'key' => 'buy_now_empty_cart', 'type' => 'checkbox', 'label' => __( 'Buy now empties the cart first', 'paga' ), 'help' => __( 'Only the product bought with Buy now is checked out. Applied coupons are removed too.', 'paga' ) ),
			array( 'key' => 'skip_cart', 'type' => 'checkbox', 'label' => __( 'Skip the cart page', 'paga' ), 'help' => __( 'Visits to the cart page go to checkout when the cart is not empty (unless there are cart errors to fix). The drawer hides its "View cart" button.', 'paga' ) ),

			array( 'key' => 'h_rewards', 'type' => 'heading', 'label' => __( 'Rewards bar', 'paga' ), 'help' => __( 'Up to 5 tiers. Leave a tier\'s threshold at 0 to disable it. Discounts do not stack: the best unlocked one applies.', 'paga' ) ),
			array( 'key' => 'rewards_enabled', 'type' => 'checkbox', 'label' => __( 'Enable rewards', 'paga' ) ),
			array(
				'key'     => 'rewards_basis',
				'type'    => 'select',
				'label'   => __( 'Qualifying amount', 'paga' ),
				'options' => array(
					'before_discounts' => __( 'Subtotal before coupon discounts', 'paga' ),
					'after_discounts'  => __( 'Subtotal after coupon discounts', 'paga' ),
				),
			),
			array( 'key' => 'rewards_on_pages', 'type' => 'checkbox', 'label' => __( 'Also show the bar on the cart and checkout pages', 'paga' ) ),
			array(
				'key'     => 'rewards_shipping_methods',
				'type'    => 'multiselect',
				'label'   => __( 'Free shipping applies to', 'paga' ),
				'options' => $this->shipping_method_options(),
				'help'    => __( 'None selected = every method except local pickup.', 'paga' ),
			),
		);
		$types = array(
			''                 => __( '— Disabled —', 'paga' ),
			'free_shipping'    => __( 'Free shipping', 'paga' ),
			'percent_discount' => __( 'Percentage discount', 'paga' ),
			'fixed_discount'   => __( 'Fixed discount', 'paga' ),
			'free_gift'        => __( 'Free gift (product)', 'paga' ),
		);
		for ( $i = 1; $i <= RewardsCalculator::MAX; $i++ ) {
			/* translators: %d: tier number */
			$t        = sprintf( __( 'Tier %d', 'paga' ), $i );
			$fields[] = array( 'key' => 'tier' . $i . '_amount', 'type' => 'number', 'min' => 0, 'step' => '0.01', 'label' => $t . ' — ' . __( 'threshold', 'paga' ) );
			$fields[] = array( 'key' => 'tier' . $i . '_type', 'type' => 'select', 'options' => $types, 'label' => $t . ' — ' . __( 'reward', 'paga' ) );
			$fields[] = array( 'key' => 'tier' . $i . '_value', 'type' => 'number', 'min' => 0, 'step' => '0.01', 'label' => $t . ' — ' . __( 'value', 'paga' ), 'help' => __( 'Percent, amount, or gift product ID. Not used for free shipping.', 'paga' ) );
			$fields[] = array( 'key' => 'tier' . $i . '_label', 'type' => 'text', 'label' => $t . ' — ' . __( 'label (optional)', 'paga' ) );
		}
		$fields = array_merge(
			$fields,
			array(
				array( 'key' => 'h_recs', 'type' => 'heading', 'label' => __( 'Recommendations', 'paga' ) ),
				array( 'key' => 'recs_enabled', 'type' => 'checkbox', 'label' => __( 'Show recommendations', 'paga' ), 'help' => __( 'Cross-sells of the cart items first.', 'paga' ) ),
				array( 'key' => 'recs_title', 'type' => 'text', 'label' => __( 'Heading', 'paga' ) ),
				array(
					'key'     => 'recs_fallback',
					'type'    => 'select',
					'label'   => __( 'When there are not enough cross-sells', 'paga' ),
					'options' => array(
						'upsells_then_products' => __( 'Use upsells, then the products below', 'paga' ),
						'upsells'               => __( 'Use upsells', 'paga' ),
						'products'              => __( 'Use the products below', 'paga' ),
						'none'                  => __( 'Show nothing more', 'paga' ),
					),
				),
				array( 'key' => 'recs_products', 'type' => 'products', 'label' => __( 'Fallback products', 'paga' ) ),
				array( 'key' => 'recs_max', 'type' => 'number', 'min' => 1, 'max' => 8, 'label' => __( 'Max recommendations', 'paga' ) ),
			)
		);
		return $fields;
	}

	public function rewards(): Rewards {
		if ( ! $this->rewards ) {
			$this->rewards = new Rewards( $this );
		}
		return $this->rewards;
	}

	public function fast(): FastCheckout {
		if ( ! $this->fast ) {
			$this->fast = new FastCheckout( $this );
		}
		return $this->fast;
	}

	public function boot(): void {
		$this->rewards()->hooks();
		$this->fast()->hooks();

		add_filter( 'woocommerce_add_to_cart_fragments', array( $this, 'fragments' ) );
		add_filter( 'woocommerce_update_order_review_fragments', array( $this, 'checkout_fragments' ) );
		add_action( 'woocommerce_add_to_cart', array( $this, 'flag_open_after_redirect' ), 20, 6 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ), 20 );
		add_action( 'wp_footer', array( $this, 'render_shell' ), 5 );

		if ( $this->opt( 'rewards_on_pages' ) && $this->rewards()->enabled() ) {
			add_action( 'woocommerce_before_cart', array( $this, 'print_page_bar' ), 5 );
			add_action( 'woocommerce_before_checkout_form', array( $this, 'print_page_bar' ), 5 );
			add_filter( 'render_block_woocommerce/cart', array( $this, 'prepend_page_bar' ), 10, 2 );
			add_filter( 'render_block_woocommerce/checkout', array( $this, 'prepend_page_bar' ), 10, 2 );
		}

		Ajax::front( 'sc_update_qty', array( $this, 'ajax_update_qty' ) );
		Ajax::front( 'sc_remove', array( $this, 'ajax_remove' ) );
		Ajax::front( 'sc_apply_coupon', array( $this, 'ajax_apply_coupon' ) );
		Ajax::front( 'sc_remove_coupon', array( $this, 'ajax_remove_coupon' ) );
	}

	/* ------------------------------------------------------------------ */
	/* Where the drawer is active                                          */
	/* ------------------------------------------------------------------ */

	public function active_here(): bool {
		if ( null !== $this->active_here ) {
			return $this->active_here;
		}
		$page = Context::page_type();
		$on   = ! in_array( $page, array( 'thankyou', 'order-pay' ), true );
		if ( 'cart' === $page && ! $this->opt( 'show_on_cart' ) ) {
			$on = false;
		}
		if ( 'checkout' === $page && ! $this->opt( 'show_on_checkout' ) ) {
			$on = false;
		}
		$this->active_here = (bool) apply_filters( 'pagapress_sidecart_active', $on, $page );
		if ( $this->fast()->is_embed() ) {
			$this->active_here = false; // Never a drawer inside the drawer.
		}
		return $this->active_here;
	}

	private function page_bar_here(): bool {
		return $this->opt( 'rewards_on_pages' ) && $this->rewards()->enabled() && in_array( Context::page_type(), array( 'cart', 'checkout' ), true );
	}

	public function enqueue(): void {
		if ( is_admin() || $this->fast()->is_embed() || ( ! $this->active_here() && ! $this->page_bar_here() ) ) {
			return;
		}
		Assets::style( 'pagapress-sidecart', 'css/sidecart/sidecart.css' );
		Assets::script( 'pagapress-sidecart', 'js/sidecart/sidecart.js' );

		$open_on_load = false;
		if ( function_exists( 'WC' ) && WC()->session && WC()->session->get( 'pagapress_sc_open' ) ) {
			$open_on_load = true;
			WC()->session->set( 'pagapress_sc_open', null );
		}
		$page = Context::page_type();
		Assets::add_front_data(
			'sidecart',
			array(
				'drawer'     => $this->active_here(),
				'autoOpen'   => (bool) $this->opt( 'auto_open' ),
				'mobile'     => (bool) $this->opt( 'enable_mobile' ),
				'openOnLoad' => $open_on_load && $this->opt( 'auto_open' ),
				'onCheckout' => 'checkout' === $page,
				'onCart'     => 'cart' === $page,
				'checkoutMode' => $this->fast()->mode(),
				'checkoutUrl'  => wc_get_checkout_url(),
				'embedUrl'     => FastCheckoutRules::embed_url( wc_get_checkout_url() ),
				'cartTitle'    => (string) $this->opt( 'title' ),
				'i18n'       => array(
					'checkout'      => __( 'Checkout', 'paga' ),
					'frameTitle'    => __( 'Secure checkout', 'paga' ),
					'checkoutReady' => __( 'Checkout loaded.', 'paga' ),
					'backToCart'    => __( 'Back to your cart.', 'paga' ),
					'closeCart'     => __( 'Close cart', 'paga' ),
					'closeCheckout' => __( 'Close checkout', 'paga' ),
					'chooseOptions' => __( 'Please choose product options before buying.', 'paga' ),
					'updated'  => __( 'Cart updated.', 'paga' ),
					'removed'  => __( 'Item removed from cart.', 'paga' ),
					'added'    => __( 'Added to cart.', 'paga' ),
					'opened'   => __( 'Cart opened.', 'paga' ),
					/* translators: %s: reward name, e.g. Free shipping */
					'unlocked' => __( 'Reward unlocked: %s', 'paga' ),
					'error'    => __( 'Sorry, the cart could not be updated.', 'paga' ),
				),
			)
		);
	}

	/**
	 * After a non-AJAX add to cart (form post + redirect) open the drawer on the next page.
	 *
	 * @param string $key            Cart item key.
	 * @param int    $product_id     Product id.
	 * @param int    $quantity       Quantity.
	 * @param int    $variation_id   Variation id.
	 * @param array  $variation      Attributes.
	 * @param array  $cart_item_data Item data.
	 */
	public function flag_open_after_redirect( $key, $product_id = 0, $quantity = 1, $variation_id = 0, $variation = array(), $cart_item_data = array() ): void {
		if ( ! empty( $cart_item_data[ Rewards::GIFT_KEY ] ) || ! empty( $cart_item_data['pagapress_bump_id'] ) ) {
			return;
		}
		if ( FastCheckoutRules::is_buy_now( wp_unslash( $_REQUEST ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only flag.
			return; // Buy now goes to checkout; do not pop the drawer open on a later page.
		}
		if ( wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || is_admin() ) {
			return;
		}
		if ( $this->opt( 'auto_open' ) && WC()->session ) {
			WC()->session->set( 'pagapress_sc_open', 1 );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Rendering                                                            */
	/* ------------------------------------------------------------------ */

	public function render_shell(): void {
		if ( ! $this->active_here() || is_admin() ) {
			return;
		}
		$count = function_exists( 'WC' ) && WC()->cart ? (int) WC()->cart->get_cart_contents_count() : 0;
		Templates::render(
			'sidecart/drawer',
			array(
				'title'    => (string) $this->opt( 'title' ),
				'count'    => $count,
				'button'   => (bool) $this->opt( 'floating_button' ),
				'position' => 'left' === $this->opt( 'button_position' ) ? 'left' : 'right',
				'mobile'   => (bool) $this->opt( 'enable_mobile' ),
				'mode'     => $this->fast()->mode(),
			)
		);
	}

	public function render_count(): string {
		$count = function_exists( 'WC' ) && WC()->cart ? (int) WC()->cart->get_cart_contents_count() : 0;
		return '<span class="pagapress-sc-count" data-count="' . esc_attr( (string) $count ) . '"' . ( $count ? '' : ' hidden' ) . '>' . esc_html( number_format_i18n( $count ) ) . '</span>';
	}

	public function render_rewards( string $context ): string {
		if ( ! $this->rewards()->enabled() ) {
			return '<div class="pagapress-rewards pagapress-rewards--' . esc_attr( $context ) . '" hidden></div>';
		}
		return Templates::render( 'sidecart/rewards-bar', array( 'state' => $this->rewards()->view( $context ) ), false );
	}

	public function render_contents(): string {
		$cart  = WC()->cart;
		$items = array();
		if ( $cart ) {
			foreach ( $cart->get_cart() as $key => $item ) {
				$product = $item['data'] ?? null;
				if ( ! $product || ! $product->exists() || $item['quantity'] <= 0 || ! apply_filters( 'woocommerce_cart_item_visible', true, $item, $key ) ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook, applied for compatibility.
					continue;
				}
				$max = $product->get_max_purchase_quantity();
				$items[] = array(
					'key'       => $key,
					'item'      => $item,
					'product'   => $product,
					'name'      => apply_filters( 'woocommerce_cart_item_name', $product->get_name(), $item, $key ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook, applied for compatibility.
					'permalink' => apply_filters( 'woocommerce_cart_item_permalink', $product->is_visible() ? $product->get_permalink( $item ) : '', $item, $key ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook, applied for compatibility.
					'thumbnail' => apply_filters( 'woocommerce_cart_item_thumbnail', $product->get_image( 'woocommerce_gallery_thumbnail', array( 'alt' => '' ) ), $item, $key ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook, applied for compatibility.
					'meta'      => wc_get_formatted_cart_item_data( $item ),
					'price'     => apply_filters( 'woocommerce_cart_item_price', $cart->get_product_price( $product ), $item, $key ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook, applied for compatibility.
					'subtotal'  => apply_filters( 'woocommerce_cart_item_subtotal', $cart->get_product_subtotal( $product, $item['quantity'] ), $item, $key ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook, applied for compatibility.
					'qty'       => (int) $item['quantity'],
					'max'       => $product->is_sold_individually() ? 1 : ( $max > 0 ? (int) $max : 0 ),
					'locked'    => (bool) apply_filters( 'pagapress_sidecart_item_qty_locked', $product->is_sold_individually(), $item ),
					'removable' => (bool) apply_filters( 'pagapress_sidecart_item_removable', true, $item ),
				);
			}
		}
		$bumps = '';
		if ( $items && $this->opt( 'show_bumps' ) && has_filter( 'pagapress_bumps_for_slot' ) ) {
			$bumps = (string) apply_filters( 'pagapress_bumps_for_slot', '', 'side_cart', array( 'context' => 'sidecart' ) );
		}
		$vars = array(
			'items'           => $items,
			'cart'            => $cart,
			'rewards'         => $items ? $this->render_rewards( 'drawer' ) : '',
			'unlocked'        => $items && $this->rewards()->enabled() ? $this->rewards()->calculator()->evaluate( $this->rewards()->amount() )['unlocked'] : array(),
			'bumps'           => $bumps,
			'recommendations' => $items ? $this->recommendations() : array(),
			'recs_title'      => (string) $this->opt( 'recs_title' ),
			'coupon_form'     => (bool) $this->opt( 'coupon_form' ) && wc_coupons_enabled(),
			'shop_url'        => (string) apply_filters( 'woocommerce_return_to_shop_redirect', wc_get_page_permalink( 'shop' ) ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook, applied for compatibility.
			'cart_url'        => wc_get_cart_url(),
			'checkout_url'    => wc_get_checkout_url(),
			'checkout_mode'   => $this->fast()->mode(),
			'skip_cart'       => (bool) $this->opt( 'skip_cart' ),
			'count'           => $cart ? (int) $cart->get_cart_contents_count() : 0,
		);
		return Templates::render( 'sidecart/contents', (array) apply_filters( 'pagapress_sidecart_contents_vars', $vars ), false );
	}

	/** @return \WC_Product[] */
	public function recommendations(): array {
		if ( ! $this->opt( 'recs_enabled' ) || ! WC()->cart ) {
			return array();
		}
		$cart_ids = array();
		$cross    = array();
		$ups      = array();
		foreach ( WC()->cart->get_cart() as $item ) {
			$cart_ids[] = (int) $item['product_id'];
			$cart_ids[] = (int) $item['variation_id'];
			$parent     = wc_get_product( (int) $item['product_id'] );
			if ( $parent ) {
				$cross = array_merge( $cross, $parent->get_cross_sell_ids() );
				$ups   = array_merge( $ups, $parent->get_upsell_ids() );
			}
		}
		$ids = Recommendations::pick(
			$cart_ids,
			$cross,
			$ups,
			(array) $this->opt( 'recs_products' ),
			(string) $this->opt( 'recs_fallback' ),
			(int) $this->opt( 'recs_max' ),
			static function ( $id ) {
				$p = wc_get_product( $id );
				return $p && $p->is_visible() && $p->is_purchasable() && $p->is_in_stock();
			}
		);
		$ids = (array) apply_filters( 'pagapress_sidecart_recommendation_ids', $ids, $cart_ids );
		return array_values( array_filter( array_map( 'wc_get_product', $ids ) ) );
	}

	/**
	 * Our fragments, delivered with every Woo fragment refresh.
	 *
	 * @param array $fragments Fragments.
	 */
	public function fragments( $fragments ) {
		$fragments = is_array( $fragments ) ? $fragments : array();
		$fragments['span.pagapress-sc-count'] = $this->render_count();
		if ( $this->rewards()->enabled() ) {
			$fragments['div.pagapress-rewards--page'] = $this->render_rewards( 'page' );
		}
		$fragments['div.pagapress-sc__contents'] = $this->render_contents();
		return $fragments;
	}

	/**
	 * Classic checkout: refresh the page rewards bar with update_checkout.
	 *
	 * @param array $fragments Fragments.
	 */
	public function checkout_fragments( $fragments ) {
		if ( $this->page_bar_here() || ( $this->opt( 'rewards_on_pages' ) && $this->rewards()->enabled() ) ) {
			$fragments['div.pagapress-rewards--page'] = $this->render_rewards( 'page' );
		}
		return $fragments;
	}

	public function print_page_bar(): void {
		static $done = false;
		if ( $done ) {
			return;
		}
		$done = true;
		echo $this->render_rewards( 'page' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- template escapes.
	}

	/**
	 * Blocks: render the bar before (outside) the React-managed cart/checkout block.
	 *
	 * @param string $content Block HTML.
	 * @param array  $block   Block.
	 */
	public function prepend_page_bar( $content, $block = array() ) {
		return $this->render_rewards( 'page' ) . $content;
	}

	/* ------------------------------------------------------------------ */
	/* Endpoints                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * Common JSON reply: fragments + cart hash (+ message).
	 *
	 * @param string $message Message.
	 * @param bool   $ok      Success.
	 */
	private function reply( string $message = '', bool $ok = true ): void {
		WC()->cart->calculate_totals();
		ob_start();
		woocommerce_mini_cart();
		$mini      = (string) ob_get_clean();
		$fragments = apply_filters( 'woocommerce_add_to_cart_fragments', array( 'div.widget_shopping_cart_content' => '<div class="widget_shopping_cart_content">' . $mini . '</div>' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook, applied for compatibility.
		$payload   = array(
			'fragments' => $fragments,
			'cart_hash' => WC()->cart->get_cart_hash(),
			'count'     => (int) WC()->cart->get_cart_contents_count(),
			'message'   => $message,
		);
		if ( $ok ) {
			wp_send_json_success( $payload );
		}
		wp_send_json_error( $payload, 400 );
	}

	/** Collect and clear Woo notices of a type as plain text. */
	private function take_notices( string $type ): string {
		$messages = array();
		foreach ( wc_get_notices( $type ) as $notice ) {
			$messages[] = wp_strip_all_tags( is_array( $notice ) ? $notice['notice'] : (string) $notice );
		}
		return implode( ' ', $messages );
	}

	private function cart_key_from_request(): string {
		$key = isset( $_POST['cart_key'] ) ? sanitize_text_field( wp_unslash( $_POST['cart_key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by Ajax::verify().
		return preg_match( '/^[a-f0-9]{32}$/', $key ) ? $key : '';
	}

	public function ajax_update_qty(): void {
		Ajax::verify();
		$key  = $this->cart_key_from_request();
		$qty  = isset( $_POST['qty'] ) ? (int) wc_stock_amount( sanitize_text_field( wp_unslash( $_POST['qty'] ) ) ) : -1; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in ajax_update_qty() via Ajax::verify().
		$item = $key ? WC()->cart->get_cart_item( $key ) : array();
		if ( ! $item || $qty < 0 ) {
			$this->reply( __( 'This item is no longer in your cart.', 'paga' ), false );
		}
		if ( 0 === $qty ) {
			$this->remove_item( $key, $item );
			return;
		}
		/** @var \WC_Product $product */
		$product = $item['data'];
		if ( apply_filters( 'pagapress_sidecart_item_qty_locked', $product->is_sold_individually(), $item ) && $qty !== (int) $item['quantity'] ) {
			$this->reply( __( 'The quantity of this item cannot be changed.', 'paga' ), false );
		}
		$max = $product->get_max_purchase_quantity();
		if ( $max > 0 && $qty > $max ) {
			$qty = (int) $max;
			/* translators: %d: max quantity */
			$note = sprintf( __( 'Only %d available.', 'paga' ), $qty );
		}
		// Respect other plugins' cart validation, exactly like Woo's cart form (P1).
		$valid = apply_filters( 'woocommerce_update_cart_validation', true, $key, $item, $qty ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook, applied for compatibility.
		if ( ! $valid ) {
			$this->reply( $this->take_notices( 'error' ) ? $this->take_notices( 'error' ) : __( 'Sorry, the cart could not be updated.', 'paga' ), false );
		}
		WC()->cart->set_quantity( $key, $qty, true );
		wc_clear_notices();
		$this->reply( $note ?? __( 'Cart updated.', 'paga' ) );
	}

	public function ajax_remove(): void {
		Ajax::verify();
		$key  = $this->cart_key_from_request();
		$item = $key ? WC()->cart->get_cart_item( $key ) : array();
		if ( ! $item ) {
			$this->reply( __( 'This item is no longer in your cart.', 'paga' ) );
		}
		$this->remove_item( $key, $item );
	}

	private function remove_item( string $key, array $item ): void {
		if ( ! apply_filters( 'pagapress_sidecart_item_removable', true, $item ) ) {
			$this->reply( __( 'This item cannot be removed while you qualify for it.', 'paga' ), false );
		}
		$name = ! empty( $item['data'] ) ? $item['data']->get_name() : '';
		WC()->cart->remove_cart_item( $key );
		/* translators: %s: product name */
		$this->reply( sprintf( __( '%s removed from your cart.', 'paga' ), $name ) );
	}

	public function ajax_apply_coupon(): void {
		Ajax::verify();
		$code = isset( $_POST['coupon'] ) ? wc_format_coupon_code( sanitize_text_field( wp_unslash( $_POST['coupon'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( '' === $code ) {
			$this->reply( __( 'Please enter a coupon code.', 'paga' ), false );
		}
		$ok    = WC()->cart->apply_coupon( $code );
		$error = $this->take_notices( 'error' );
		$msg   = $ok ? $this->take_notices( 'success' ) : $error;
		wc_clear_notices();
		$this->reply( $msg ? $msg : ( $ok ? __( 'Coupon applied.', 'paga' ) : __( 'This coupon could not be applied.', 'paga' ) ), (bool) $ok );
	}

	public function ajax_remove_coupon(): void {
		Ajax::verify();
		$code = isset( $_POST['coupon'] ) ? wc_format_coupon_code( sanitize_text_field( wp_unslash( $_POST['coupon'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		// Automatic discounts are not the customer's to remove: removing one would keep it off for the whole session.
		$ok   = '' !== $code && ! \PagaPress\Modules\Promotions\Api::is_pagapress_code( $code ) && WC()->cart->remove_coupon( $code );
		wc_clear_notices();
		$this->reply( $ok ? __( 'Coupon removed.', 'paga' ) : __( 'This coupon is not applied.', 'paga' ), (bool) $ok );
	}
}
