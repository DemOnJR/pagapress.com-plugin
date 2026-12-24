<?php
/**
 * Fast checkout: the real checkout page inside the drawer (iframe, `?pagapress_embed=1` minimal shell),
 * a Buy now button on product pages, and "skip the cart page".
 *
 * Every gateway keeps working because the drawer shows the REAL checkout page (same URL, same hooks,
 * same wc-ajax=checkout / Store API submit). Only the page chrome is replaced in embed mode.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\SideCart;

use PagaPress\Assets;
use PagaPress\Context;
use PagaPress\Templates;

defined( 'ABSPATH' ) || exit;

final class FastCheckout {

	/** @var Module */
	private $module;

	/** @var bool|null */
	private $embed = null;

	public function __construct( Module $module ) {
		$this->module = $module;
	}

	public function mode(): string {
		/**
		 * Checkout mode of the side cart's Checkout button: 'page' or 'drawer'.
		 *
		 * @param string $mode Option value.
		 */
		return FastCheckoutRules::mode( apply_filters( 'pagapress_sidecart_checkout_mode', (string) $this->module->option( 'checkout_mode' ) ) );
	}

	private function get(): array {
		return wp_unslash( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display switches.
	}

	/** Raw request flag: available before the query is parsed (admin bar, early hooks). */
	private function embed_requested(): bool {
		return 'drawer' === $this->mode() && FastCheckoutRules::flag( $this->get(), FastCheckoutRules::EMBED_ARG );
	}

	/** This request renders the checkout as a drawer embed (valid after the main query). */
	public function is_embed(): bool {
		if ( null !== $this->embed ) {
			return $this->embed;
		}
		if ( ! did_action( 'wp' ) ) {
			return $this->embed_requested();
		}
		$this->embed = FastCheckoutRules::is_embed( $this->get(), Context::page_type(), $this->mode() );
		return $this->embed;
	}

	public function hooks(): void {
		if ( 'drawer' === $this->mode() ) {
			if ( $this->embed_requested() ) {
				add_filter( 'show_admin_bar', '__return_false', 99 );
				// An empty cart must not bounce the iframe to the full cart page.
				add_filter( 'woocommerce_checkout_redirect_empty_cart', array( $this, 'no_empty_cart_redirect' ), 99 );
			}
			add_filter( 'template_include', array( $this, 'template_include' ), 100 ); // After the checkout module's focus shell (99).
			add_filter( 'body_class', array( $this, 'body_class' ), 99 );
			add_action( 'template_redirect', array( $this, 'maybe_break_out' ), 1 );
			add_action( 'wp_head', array( $this, 'print_frame_guard' ), 0 );
			add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_embed' ), 30 );
		}

		if ( $this->module->option( 'buy_now' ) ) {
			add_action( 'woocommerce_after_add_to_cart_button', array( $this, 'render_buy_now' ), 20 );
		}
		// Handlers stay on so a cached product page with a Buy now button keeps working after the option changes.
		add_filter( 'woocommerce_add_to_cart_redirect', array( $this, 'buy_now_redirect' ), 99, 2 );
		add_filter( 'woocommerce_add_to_cart_validation', array( $this, 'buy_now_empty_cart' ), 9999, 4 );

		if ( $this->module->option( 'skip_cart' ) ) {
			add_action( 'template_redirect', array( $this, 'maybe_skip_cart' ), 20 );
		}
	}

	/* ------------------------------------------------------------------ embed */

	public function no_empty_cart_redirect( $redirect ) {
		return $this->is_embed() ? false : $redirect;
	}

	/**
	 * Minimal shell for the drawer iframe.
	 *
	 * @param string $template Template.
	 */
	public function template_include( $template ) {
		if ( ! $this->is_embed() ) {
			return $template;
		}
		$embed = Templates::locate( 'sidecart/embed' );
		if ( ! is_readable( $embed ) ) {
			return $template;
		}
		if ( ! headers_sent() ) {
			nocache_headers();
			/**
			 * Who may frame the embedded checkout (CSP frame-ancestors). Default 'self'. Return '' to send nothing.
			 *
			 * @param string $ancestors Directive value.
			 */
			$ancestors = (string) apply_filters( 'pagapress_sidecart_embed_frame_ancestors', "'self'" );
			if ( '' !== $ancestors ) {
				header( 'Content-Security-Policy: frame-ancestors ' . preg_replace( '/[\r\n;]/', '', $ancestors ) );
			}
		}
		return $embed;
	}

	public function body_class( array $classes ): array {
		if ( ! $this->is_embed() ) {
			return $classes;
		}
		$classes[] = 'pagapress-embed';
		// The embed replaces the focus shell, so its layout class would only mislead theme/skin CSS.
		return array_values( array_diff( $classes, array( 'pagapress-shell' ) ) );
	}

	public function enqueue_embed(): void {
		if ( ! $this->is_embed() ) {
			return;
		}
		Assets::style( 'pagapress-sidecart-embed', 'css/sidecart/embed.css' );
		Assets::script( 'pagapress-sidecart-embed', 'js/sidecart/embed.js' );
		Assets::add_front_data(
			'sidecartEmbed',
			array(
				'checkoutUrl' => wc_get_checkout_url(),
				'endpoints'   => array(
					(string) get_option( 'woocommerce_checkout_order_received_endpoint', 'order-received' ),
					(string) get_option( 'woocommerce_checkout_pay_endpoint', 'order-pay' ),
				),
			)
		);
	}

	/** Thank-you / order-pay requested inside the drawer iframe: move the top window there instead. */
	public function maybe_break_out(): void {
		$dest    = isset( $_SERVER['HTTP_SEC_FETCH_DEST'] ) ? sanitize_key( wp_unslash( $_SERVER['HTTP_SEC_FETCH_DEST'] ) ) : '';
		$referer = isset( $_SERVER['HTTP_REFERER'] ) ? esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : '';
		if ( ! FastCheckoutRules::should_break_out( Context::page_type(), $dest, $referer ) ) {
			return;
		}
		nocache_headers();
		header( 'Content-Type: text/html; charset=' . get_bloginfo( 'charset' ) );
		Templates::render( 'sidecart/break-out', array() );
		exit;
	}

	/**
	 * Client-side guard for browsers without Sec-Fetch-Dest and for redirect chains (3-D Secure return URLs):
	 * any thank-you / order-pay page loaded inside our named frame moves the top window.
	 */
	public function print_frame_guard(): void {
		if ( ! in_array( Context::page_type(), array( 'thankyou', 'order-pay' ), true ) ) {
			return;
		}
		wp_print_inline_script_tag( "(function(w){try{if(w.top!==w.self&&w.name==='pagapress-frame'){w.top.location.replace(w.location.href);}}catch(e){}})(window);" );
	}

	/* ------------------------------------------------------------------ buy now */

	public function render_buy_now(): void {
		global $product;
		if ( ! $product instanceof \WC_Product || ! function_exists( 'is_product' ) || ! is_product() ) {
			return;
		}
		/**
		 * Product types with a Buy now button.
		 *
		 * @param string[]    $types   Default simple, variable.
		 * @param \WC_Product $product Product.
		 */
		$types = (array) apply_filters( 'pagapress_sidecart_buy_now_types', array( 'simple', 'variable' ), $product );
		if ( ! FastCheckoutRules::buy_now_supported( $product->get_type(), $types ) || ! $product->is_purchasable() || ! $product->is_in_stock() ) {
			return;
		}
		/**
		 * Show the Buy now button for this product.
		 *
		 * @param bool        $show    Default true.
		 * @param \WC_Product $product Product.
		 */
		if ( ! apply_filters( 'pagapress_sidecart_show_buy_now', true, $product ) ) {
			return;
		}
		Templates::render(
			'sidecart/buy-now',
			array(
				'product' => $product,
				'label'   => \PagaPress\Settings::text( 'sidecart', 'buy_now_label' ),
				'action'  => FastCheckoutRules::buy_now_url( (string) $product->get_permalink() ),
				'drawer'  => 'drawer' === $this->mode(),
			)
		);
	}

	private function is_buy_now_request(): bool {
		return FastCheckoutRules::is_buy_now( wp_unslash( $_REQUEST ) ) && ! wp_doing_ajax(); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- same as Woo's own add-to-cart form handler.
	}

	/**
	 * Empty the cart before a Buy now add (option), once validation by everyone else passed.
	 *
	 * @param bool $passed     Validation result so far.
	 * @param int  $product_id Product id.
	 * @param mixed $quantity  Quantity.
	 * @param int  $variation_id Variation id.
	 */
	public function buy_now_empty_cart( $passed, $product_id = 0, $quantity = 1, $variation_id = 0 ) {
		static $done = false;
		if ( ! $passed || $done || ! $this->module->option( 'buy_now_empty_cart' ) || ! $this->is_buy_now_request() || ! WC()->cart || WC()->cart->is_empty() ) {
			return $passed;
		}
		// WooCommerce looks at the stock only after this: a page from a cache may still offer what is sold out.
		$product = wc_get_product( $variation_id ? $variation_id : $product_id );
		if ( ! $product || ! $product->is_purchasable() || ! $product->is_in_stock() || ! $product->has_enough_stock( (float) $quantity ) ) {
			return $passed;
		}
		$done = true;
		/**
		 * Whether Buy now empties the cart first.
		 *
		 * @param bool $empty      Default: the option.
		 * @param int  $product_id Product being bought.
		 */
		if ( apply_filters( 'pagapress_sidecart_buy_now_empty_cart', true, (int) $product_id ) ) {
			WC()->cart->empty_cart( false );
		}
		return $passed;
	}

	/**
	 * Buy now: go straight to checkout after the standard add-to-cart form handler added the product.
	 *
	 * @param string           $url     Redirect URL.
	 * @param \WC_Product|null $product Product.
	 */
	public function buy_now_redirect( $url, $product = null ) {
		if ( ! $this->is_buy_now_request() ) {
			return $url;
		}
		wc_clear_notices(); // The "added to your cart" notice is noise on the checkout.
		/**
		 * Where Buy now goes after adding the product. Default: the checkout page.
		 *
		 * @param string           $checkout Checkout URL.
		 * @param \WC_Product|null $product  Product.
		 */
		return (string) apply_filters( 'pagapress_sidecart_buy_now_redirect', wc_get_checkout_url(), $product );
	}

	/* ------------------------------------------------------------------ skip cart */

	public function maybe_skip_cart(): void {
		if ( ! function_exists( 'is_cart' ) || ! WC()->cart ) {
			return;
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		$skip   = FastCheckoutRules::skip_cart(
			true,
			is_cart(),
			(int) WC()->cart->get_cart_contents_count(),
			function_exists( 'wc_notice_count' ) ? (int) wc_notice_count( 'error' ) : 0,
			'POST' === $method
		);
		/**
		 * Redirect the cart page to checkout.
		 *
		 * @param bool $skip Default decision.
		 */
		if ( ! apply_filters( 'pagapress_sidecart_skip_cart', $skip ) ) {
			return;
		}
		wp_safe_redirect( wc_get_checkout_url() );
		exit;
	}
}
