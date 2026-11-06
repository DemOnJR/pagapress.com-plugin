<?php
/**
 * Checkout module: skins, focus shell, one-page / multi-step layouts, trust badges, inline validation.
 *
 * Compatibility (P1): our form-checkout.php keeps every WooCommerce hook in the original order, the form
 * still posts to wc-ajax=checkout, and nothing of Woo or other plugins is unhooked. Multi-step is pure
 * JS show/hide on the same form.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Checkout;

use PagaPress\Assets;
use PagaPress\Context;
use PagaPress\Modules\AbstractModule;
use PagaPress\Settings;
use PagaPress\Templates;

defined( 'ABSPATH' ) || exit;

class Module extends AbstractModule {

	const ID = 'checkout';

	public function id(): string {
		return self::ID;
	}

	public function title(): string {
		return __( 'Checkout design & layout', 'pagapress' );
	}

	public function description(): string {
		return __( 'Accessible skins, a distraction-free focus shell, one-page or multi-step layouts, trust badges and inline validation. Keeps every WooCommerce hook so gateways and shipping plugins keep working.', 'pagapress' );
	}

	public function block_support(): string {
		return 'partial';
	}

	public function defaults(): array {
		return array(
			'skin'              => 'clean',
			'logo'              => '',
			'primary_color'     => '',
			'font'              => 'inherit',
			'radius'            => '',
			'custom_css'        => '',
			'focus_shell'       => false,
			'shell_pages'       => array( 'checkout', 'thankyou', 'order-pay' ),
			'secure_text'       => __( 'Secure checkout', 'pagapress' ),
			'back_to_cart'      => true,
			'footer_text'       => '',
			'layout'            => 'one-page',
			'sticky_summary'    => true,
			'mobile_summary'    => true,
			'coupon'            => 'default',
			'inline_validation' => true,
			'express_heading'   => __( 'Express checkout', 'pagapress' ),
			'trust_badges'      => array( 'secure', 'returns' ),
			'guarantee_html'    => '',
		);
	}

	public function fields(): array {
		$block_note = ' ' . __( '(Classic checkout only.)', 'pagapress' );
		return array(
			array( 'type' => 'heading', 'label' => __( 'Appearance', 'pagapress' ), 'help' => __( 'Skins are colour/spacing themes built on CSS variables. All five pass WCAG AA contrast. They apply to the classic and the block checkout.', 'pagapress' ) ),
			array( 'key' => 'skin', 'type' => 'select', 'label' => __( 'Skin', 'pagapress' ), 'options' => Skins::options() ),
			array( 'key' => 'logo', 'type' => 'url', 'label' => __( 'Logo URL', 'pagapress' ), 'help' => __( 'Shown in the focus shell header. Leave empty to use the theme custom logo or the site name.', 'pagapress' ) ),
			array( 'key' => 'primary_color', 'type' => 'color', 'label' => __( 'Primary colour', 'pagapress' ), 'help' => __( 'Optional. Button text colour is chosen automatically for contrast, and link colour is adjusted to stay readable.', 'pagapress' ) ),
			array(
				'key'     => 'font',
				'type'    => 'select',
				'label'   => __( 'Font', 'pagapress' ),
				'options' => array(
					'inherit' => __( 'Inherit from theme', 'pagapress' ),
					'system'  => __( 'System UI (fast, no download)', 'pagapress' ),
					'serif'   => __( 'Serif', 'pagapress' ),
				),
			),
			array(
				'key'     => 'radius',
				'type'    => 'select',
				'label'   => __( 'Corner radius', 'pagapress' ),
				'options' => array(
					''   => __( 'Skin default', 'pagapress' ),
					'0'  => '0 px',
					'4'  => '4 px',
					'8'  => '8 px',
					'12' => '12 px',
					'20' => '20 px',
				),
			),
			array( 'key' => 'custom_css', 'type' => 'code', 'label' => __( 'Custom CSS', 'pagapress' ), 'help' => __( 'Loaded only on checkout, thank-you and order-pay pages.', 'pagapress' ) ),

			array( 'type' => 'heading', 'label' => __( 'Focus shell', 'pagapress' ), 'help' => __( 'A distraction-free page: your logo, a secure badge and a back-to-cart link instead of the theme header and footer. wp_head() and wp_footer() still run, so tracking, chat and gateway scripts keep working.', 'pagapress' ) ),
			array( 'key' => 'focus_shell', 'type' => 'checkbox', 'label' => __( 'Enable focus shell', 'pagapress' ) ),
			array(
				'key'     => 'shell_pages',
				'type'    => 'multiselect',
				'label'   => __( 'Use the shell on', 'pagapress' ),
				'options' => array(
					'checkout'  => __( 'Checkout', 'pagapress' ),
					'thankyou'  => __( 'Thank-you page', 'pagapress' ),
					'order-pay' => __( 'Order pay page', 'pagapress' ),
				),
			),
			array( 'key' => 'secure_text', 'type' => 'text', 'label' => __( 'Secure badge text', 'pagapress' ) ),
			array( 'key' => 'back_to_cart', 'type' => 'checkbox', 'label' => __( 'Show "Back to cart" link', 'pagapress' ) ),
			array( 'key' => 'footer_text', 'type' => 'html', 'label' => __( 'Footer text', 'pagapress' ), 'help' => __( 'Optional. Links to your privacy policy and terms are added automatically when those pages are set.', 'pagapress' ) ),

			array( 'type' => 'heading', 'label' => __( 'Layout', 'pagapress' ), 'help' => __( 'Layouts apply to the classic [woocommerce_checkout] checkout. The Checkout block keeps its own layout and only receives the skin and focus shell.', 'pagapress' ) ),
			array(
				'key'     => 'layout',
				'type'    => 'select',
				'label'   => __( 'Checkout layout', 'pagapress' ),
				'options' => array(
					'one-page'   => __( 'One page, two columns', 'pagapress' ),
					'multi-step' => __( 'Multi-step (Information, Shipping, Payment)', 'pagapress' ),
					'standard'   => __( 'Keep the WooCommerce/theme layout (skin only)', 'pagapress' ),
				),
				'help'    => __( 'One page and multi-step use the PagaPress form-checkout.php template, which keeps every WooCommerce hook in the original order.', 'pagapress' ) . $block_note,
			),
			array( 'key' => 'sticky_summary', 'type' => 'checkbox', 'label' => __( 'Sticky order summary on desktop', 'pagapress' ), 'help' => __( 'Only sticks when the summary fits the screen.', 'pagapress' ) . $block_note ),
			array( 'key' => 'mobile_summary', 'type' => 'checkbox', 'label' => __( 'Collapsible order summary on mobile', 'pagapress' ), 'help' => $block_note ),
			array(
				'key'     => 'coupon',
				'type'    => 'select',
				'label'   => __( 'Coupon field', 'pagapress' ),
				'options' => array(
					'default'     => __( 'WooCommerce default (notice above the form)', 'pagapress' ),
					'collapsible' => __( '"Have a coupon?" collapsible in the order summary', 'pagapress' ),
				),
				'help'    => $block_note,
			),
			array( 'key' => 'inline_validation', 'type' => 'checkbox', 'label' => __( 'Inline validation styling', 'pagapress' ), 'help' => __( 'Highlights invalid and valid fields as customers type and shows the error next to the field.', 'pagapress' ) . $block_note ),

			array( 'type' => 'heading', 'label' => __( 'Trust & express pay', 'pagapress' ) ),
			array( 'key' => 'express_heading', 'type' => 'text', 'label' => __( 'Express checkout heading', 'pagapress' ), 'help' => __( 'Shown above the express area when something is hooked into pagapress_checkout_express. Gateway buttons themselves stay where the gateway renders them.', 'pagapress' ) . $block_note ),
			array(
				'key'     => 'trust_badges',
				'type'    => 'multiselect',
				'label'   => __( 'Trust badges', 'pagapress' ),
				'options' => self::badge_labels(),
				'help'    => __( 'Shown below the place-order button.', 'pagapress' ),
			),
			array( 'key' => 'guarantee_html', 'type' => 'html', 'label' => __( 'Guarantee text', 'pagapress' ), 'help' => __( 'e.g. "30-day money-back guarantee". Shown below the place-order button.', 'pagapress' ) ),
		);
	}

	/** @return array<string,string> */
	public static function badge_labels(): array {
		return array(
			'secure'   => __( 'Secure SSL encrypted payment', 'pagapress' ),
			'returns'  => __( 'Free returns', 'pagapress' ),
			'shipping' => __( 'Fast shipping', 'pagapress' ),
			'support'  => __( 'Customer support', 'pagapress' ),
			'privacy'  => __( 'Your data stays private', 'pagapress' ),
		);
	}

	public function boot(): void {
		add_filter( 'woocommerce_locate_template', array( $this, 'locate_template' ), 20, 3 );
		add_filter( 'template_include', array( $this, 'template_include' ), 99 );
		add_filter( 'body_class', array( $this, 'body_class' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ), 20 );

		// Express slot when the WooCommerce/theme layout is kept (our own template prints it itself).
		add_action( 'woocommerce_before_checkout_form', array( $this, 'maybe_express_standard' ), 5 );

		add_action( 'woocommerce_review_order_after_submit', array( $this, 'render_trust' ) );
		add_action( 'woocommerce_review_order_before_payment', array( $this, 'render_coupon' ) );
		add_filter( 'render_block_woocommerce/checkout', array( $this, 'append_block_trust' ), 10, 1 );

		add_action( 'woocommerce_checkout_create_order', array( $this, 'store_layout_meta' ), 10, 1 );
		add_action( 'woocommerce_store_api_checkout_update_order_meta', array( $this, 'store_block_layout_meta' ), 10, 1 );
	}

	/* ---------------------------------------------------------------------
	 * Context
	 * ------------------------------------------------------------------- */

	/** Layout actually in use for the classic form: one-page | multi-step | standard. */
	public static function layout(): string {
		$layout = (string) Settings::get( self::ID, 'layout', 'one-page' );
		$layout = in_array( $layout, array( 'one-page', 'multi-step', 'standard' ), true ) ? $layout : 'one-page';
		/**
		 * Filter the checkout layout for the current request.
		 *
		 * @param string $layout one-page | multi-step | standard.
		 */
		return (string) apply_filters( 'pagapress_checkout_layout', $layout );
	}

	private function is_pagapress_page(): bool {
		return in_array( Context::page_type(), array( 'checkout', 'thankyou', 'order-pay' ), true );
	}

	private function shell_applies(): bool {
		if ( ! $this->opt( 'focus_shell' ) || ! $this->is_pagapress_page() ) {
			return false;
		}
		$pages   = (array) $this->opt( 'shell_pages', array() );
		$applies = in_array( Context::page_type(), $pages, true );
		/**
		 * Whether the focus shell replaces the theme template on this request.
		 *
		 * @param bool   $applies   Default decision.
		 * @param string $page_type checkout | thankyou | order-pay.
		 */
		return (bool) apply_filters( 'pagapress_checkout_use_shell', $applies, Context::page_type() );
	}

	/* ---------------------------------------------------------------------
	 * Templates
	 * ------------------------------------------------------------------- */

	/**
	 * Swap Woo's checkout/form-checkout.php for ours (one-page / multi-step).
	 *
	 * @param string $template      Located path.
	 * @param string $template_name Template name relative to Woo templates.
	 * @param string $template_path Theme template path.
	 * @return string
	 */
	public function locate_template( $template, $template_name, $template_path ) {
		if ( 'checkout/form-checkout.php' !== $template_name || 'standard' === self::layout() ) {
			return $template;
		}
		$ours = Templates::locate( 'checkout/form-checkout' );
		/**
		 * Whether to use the PagaPress form-checkout template. Return false to keep the theme/Woo template.
		 *
		 * @param bool   $use      Default true.
		 * @param string $template The template Woo/theme would use.
		 */
		if ( ! apply_filters( 'pagapress_checkout_override_template', true, $template ) || ! is_readable( $ours ) ) {
			return $template;
		}
		return $ours;
	}

	/**
	 * Distraction-free shell.
	 *
	 * @param string $template Theme template.
	 * @return string
	 */
	public function template_include( $template ) {
		if ( ! $this->shell_applies() ) {
			return $template;
		}
		$shell = Templates::locate( 'checkout/shell' );
		return is_readable( $shell ) ? $shell : $template;
	}

	/**
	 * Vars for templates/checkout/form-checkout.php.
	 */
	public static function form_vars(): array {
		$layout = self::layout();
		if ( 'standard' === $layout ) {
			$layout = 'one-page'; // Template was forced by a theme override of ours; render as one-page.
		}
		$needs_shipping = function_exists( 'WC' ) && WC()->cart && WC()->cart->needs_shipping_address();
		$steps          = array(
			'information' => __( 'Information', 'pagapress' ),
			'shipping'    => $needs_shipping ? __( 'Shipping', 'pagapress' ) : __( 'Details', 'pagapress' ),
			'payment'     => __( 'Payment', 'pagapress' ),
		);
		/**
		 * Filter multi-step labels. Keys (information, shipping, payment) must stay.
		 *
		 * @param array $steps key => label.
		 */
		$steps = (array) apply_filters( 'pagapress_checkout_steps', $steps );
		return array(
			'layout'         => $layout,
			'steps'          => $steps,
			'sticky'         => (bool) Settings::get( self::ID, 'sticky_summary', true ),
			'mobile_toggle'  => (bool) Settings::get( self::ID, 'mobile_summary', true ),
			'express_title'  => (string) Settings::get( self::ID, 'express_heading', '' ),
			'needs_shipping' => $needs_shipping,
		);
	}

	public function body_class( array $classes ): array {
		if ( ! $this->is_pagapress_page() ) {
			return $classes;
		}
		$classes[] = 'pagapress-page';
		$classes[] = 'pagapress-skin-' . sanitize_key( (string) $this->opt( 'skin' ) );
		if ( 'checkout' === Context::page_type() && ! Context::is_block_checkout() ) {
			$classes[] = 'pagapress-layout-' . sanitize_key( self::layout() );
			if ( 'collapsible' === $this->opt( 'coupon' ) ) {
				$classes[] = 'pagapress-coupon-inline';
			}
			if ( $this->opt( 'inline_validation' ) ) {
				$classes[] = 'pagapress-inline-validation';
			}
		}
		if ( $this->shell_applies() ) {
			$classes[] = 'pagapress-shell';
		}
		return $classes;
	}

	public function maybe_express_standard( $checkout = null ): void {
		if ( 'standard' !== self::layout() || ! has_action( 'pagapress_checkout_express' ) ) {
			return;
		}
		self::render_express( $checkout );
	}

	/** Prints the express area (only when something is hooked into pagapress_checkout_express). */
	public static function render_express( $checkout = null ): void {
		if ( ! has_action( 'pagapress_checkout_express' ) ) {
			return;
		}
		Templates::render(
			'checkout/express',
			array(
				'title'    => (string) Settings::get( self::ID, 'express_heading', '' ),
				'checkout' => $checkout,
			)
		);
	}

	public function render_trust(): void {
		$badges = array_intersect_key( self::badge_labels(), array_flip( (array) $this->opt( 'trust_badges', array() ) ) );
		$html   = (string) $this->opt( 'guarantee_html', '' );
		/**
		 * Filter trust badges shown below the place-order button.
		 *
		 * @param array $badges id => label.
		 */
		$badges = (array) apply_filters( 'pagapress_checkout_trust_badges', $badges );
		if ( ! $badges && '' === trim( $html ) ) {
			return;
		}
		Templates::render(
			'checkout/trust',
			array(
				'badges'    => $badges,
				'guarantee' => $html,
			)
		);
	}

	/**
	 * Trust badges after the Checkout block (inner blocks are React-rendered, so we append after it).
	 *
	 * @param string $content Block HTML.
	 * @return string
	 */
	public function append_block_trust( $content ) {
		if ( ! is_string( $content ) || is_admin() || ! Context::is_checkout_form() ) {
			return $content;
		}
		ob_start();
		$this->render_trust();
		$trust = (string) ob_get_clean();
		return $content . ( $trust ? '<div class="pagapress-block-trust">' . $trust . '</div>' : '' );
	}

	public function render_coupon(): void {
		if ( 'collapsible' !== $this->opt( 'coupon' ) || ! function_exists( 'wc_coupons_enabled' ) || ! wc_coupons_enabled() ) {
			return;
		}
		if ( wp_doing_ajax() ) {
			return; // Rendered once on page load; Woo only replaces the #payment fragment.
		}
		Templates::render( 'checkout/coupon', array() );
	}

	/* ---------------------------------------------------------------------
	 * Assets
	 * ------------------------------------------------------------------- */

	public function enqueue(): void {
		if ( ! $this->is_pagapress_page() ) {
			return;
		}
		Assets::style( 'pagapress', 'css/checkout/checkout.css' );
		wp_add_inline_style( 'pagapress', $this->inline_css() );

		$page    = Context::page_type();
		$is_form = 'checkout' === $page && ! Context::is_block_checkout();
		Assets::script( 'pagapress', 'js/checkout/checkout.js', $is_form ? array( 'jquery' ) : array() );
		Assets::add_front_data(
			self::ID,
			array(
				'page'             => $page,
				'layout'           => $is_form ? self::layout() : ( Context::is_block_checkout() ? 'block' : 'standard' ),
				'sticky'           => (bool) $this->opt( 'sticky_summary' ),
				'mobileToggle'     => (bool) $this->opt( 'mobile_summary' ),
				'inlineValidation' => (bool) $this->opt( 'inline_validation' ),
				'i18n'             => array(
					/* translators: 1: step number, 2: number of steps, 3: step name. */
					'stepAnnounce' => __( 'Step %1$s of %2$s: %3$s', 'pagapress' ),
					'required'     => __( 'This field is required.', 'pagapress' ),
					'invalid'      => __( 'Please check this field.', 'pagapress' ),
					'email'        => __( 'Please enter a valid email address.', 'pagapress' ),
					'phone'        => __( 'Please enter a valid phone number.', 'pagapress' ),
					/* translators: %d: number of fields. */
					'fixErrors'    => __( 'Please fix %d field(s) before continuing.', 'pagapress' ),
					'showSummary'  => __( 'Show order summary', 'pagapress' ),
					'hideSummary'  => __( 'Hide order summary', 'pagapress' ),
					'contact'      => __( 'Contact', 'pagapress' ),
					'shipTo'       => __( 'Ship to', 'pagapress' ),
					'billTo'       => __( 'Billing address', 'pagapress' ),
					'method'       => __( 'Shipping method', 'pagapress' ),
					'change'       => __( 'Change', 'pagapress' ),
					'couponApplied' => __( 'Coupon applied.', 'pagapress' ),
					'couponEmpty'  => __( 'Please enter a coupon code.', 'pagapress' ),
					'completed'    => __( 'completed', 'pagapress' ),
				),
			)
		);
	}

	private function inline_css(): string {
		$vars = Skins::vars(
			(string) $this->opt( 'skin' ),
			array(
				'primary' => (string) $this->opt( 'primary_color' ),
				'radius'  => (string) $this->opt( 'radius' ),
				'font'    => (string) $this->opt( 'font' ),
			)
		);
		/**
		 * Filter the skin CSS variables.
		 *
		 * @param array  $vars --pagapress-* => value.
		 * @param string $skin Skin id.
		 */
		$vars = (array) apply_filters( 'pagapress_checkout_skin_vars', $vars, (string) $this->opt( 'skin' ) );
		$css  = Skins::css( 'body.pagapress-page', $vars );
		$user = (string) $this->opt( 'custom_css', '' );
		if ( '' !== trim( $user ) ) {
			$css .= "\n" . str_ireplace( array( '</style', '<script' ), '', wp_strip_all_tags( $user ) );
		}
		return $css;
	}

	/* ---------------------------------------------------------------------
	 * Attribution
	 * ------------------------------------------------------------------- */

	/**
	 * @param \WC_Order $order Order being created (classic checkout).
	 */
	public function store_layout_meta( $order ): void {
		if ( is_object( $order ) && method_exists( $order, 'update_meta_data' ) ) {
			$order->update_meta_data( '_pagapress_checkout_layout', self::layout() );
		}
	}

	/**
	 * @param \WC_Order $order Order (block checkout). Saved by the Store API afterwards.
	 */
	public function store_block_layout_meta( $order ): void {
		if ( is_object( $order ) && method_exists( $order, 'update_meta_data' ) ) {
			$order->update_meta_data( '_pagapress_checkout_layout', 'block' );
		}
	}

	/* ---------------------------------------------------------------------
	 * Shell helpers (used by templates/checkout/shell*.php)
	 * ------------------------------------------------------------------- */

	public static function shell_vars(): array {
		$page = Context::page_type();
		$logo = (string) Settings::get( self::ID, 'logo', '' );
		if ( '' === $logo && function_exists( 'get_theme_mod' ) && get_theme_mod( 'custom_logo' ) ) {
			$src  = wp_get_attachment_image_src( (int) get_theme_mod( 'custom_logo' ), 'medium' );
			$logo = $src ? (string) $src[0] : '';
		}
		$back_url   = '';
		$back_label = '';
		if ( Settings::get( self::ID, 'back_to_cart', true ) ) {
			if ( 'checkout' === $page ) {
				$back_url   = wc_get_cart_url();
				$back_label = __( 'Back to cart', 'pagapress' );
			} else {
				$back_url   = wc_get_page_permalink( 'shop' );
				$back_label = __( 'Continue shopping', 'pagapress' );
			}
		}
		$links = array();
		if ( function_exists( 'get_privacy_policy_url' ) && get_privacy_policy_url() ) {
			$links[ get_privacy_policy_url() ] = __( 'Privacy policy', 'pagapress' );
		}
		$terms = function_exists( 'wc_terms_and_conditions_page_id' ) ? wc_terms_and_conditions_page_id() : 0;
		if ( $terms ) {
			$links[ get_permalink( $terms ) ] = __( 'Terms and conditions', 'pagapress' );
		}
		/**
		 * Filter the focus shell variables (logo, links…).
		 *
		 * @param array $vars Vars.
		 */
		return (array) apply_filters(
			'pagapress_checkout_shell_vars',
			array(
				'page'        => $page,
				'site_name'   => get_bloginfo( 'name' ),
				'home_url'    => home_url( '/' ),
				'logo'        => $logo,
				'secure_text' => (string) Settings::get( self::ID, 'secure_text', '' ),
				'back_url'    => $back_url,
				'back_label'  => $back_label,
				'footer_html' => (string) Settings::get( self::ID, 'footer_text', '' ),
				'links'       => $links,
			)
		);
	}
}
