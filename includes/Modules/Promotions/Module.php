<?php
/**
 * Promotions module: rule-based automatic discounts (item price / role pricing, quantity tiers, BOGO, cart
 * discounts, free shipping, free gifts), promo links, savings display everywhere and a welcome coupon popup.
 *
 * Applies discounts with core WooCommerce mechanisms only: cart item prices, PagaPress-managed virtual coupons,
 * shipping rates and zero-price gift lines. Never negative fees.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Promotions;

use PagaPress\Modules\AbstractModule;

defined( 'ABSPATH' ) || exit;

final class Module extends AbstractModule {

	const ID = 'promotions';

	/** @var array */
	private $parts = array();

	public function id(): string {
		return self::ID;
	}

	public function title(): string {
		return __( 'Promotions', 'paga' );
	}

	public function description(): string {
		return __( 'Automatic discounts without codes: sales and role pricing, quantity tiers, buy X get Y, cart discounts, free shipping and free gifts, with schedules, customer conditions, promo links and "You saved" everywhere. Uses real prices and coupon lines, never negative fees, so tax stays correct.', 'paga' );
	}

	public function block_support(): string {
		return 'full';
	}

	public function defaults(): array {
		return array(
			'line_strategy'            => 'best',
			'floor_percent'            => 0,
			'max_order_percent'        => 0,
			'show_savings'             => true,
			'savings_label'            => __( 'You saved', 'paga' ),
			'savings_include_sale'     => true,
			'strikethrough'            => true,
			'catalog_prices'           => true,
			'admin_trace'              => false,
			'pretty_links'             => false,
			'pretty_base'              => 'go',
			'link_notice'              => __( 'Your promotion is active. Discounts are applied automatically in your cart.', 'paga' ),
			'popup_enabled'            => false,
			'popup_trigger'            => 'exit',
			'popup_delay'              => 10,
			'popup_frequency_days'     => 7,
			'popup_guests_only'        => true,
			'popup_on_checkout'        => false,
			'popup_title'              => __( 'Get 10% off your first order', 'paga' ),
			'popup_text'               => __( 'Enter your email and we will apply a personal one-time code to your cart.', 'paga' ),
			'popup_button'             => __( 'Get my code', 'paga' ),
			'popup_success'            => __( 'Your code is applied to your cart.', 'paga' ),
			'popup_coupon_type'        => 'percent',
			'popup_coupon_amount'      => 10,
			'popup_coupon_expiry_days' => 7,
			'popup_coupon_min_spend'   => 0,
			'popup_individual_use'     => false,
		);
	}

	public function fields(): array {
		$d = $this->defaults();
		return array(
			array(
				'type'  => 'heading',
				'label' => __( 'Engine', 'paga' ),
				'help'  => sprintf( /* translators: %s: link */ __( 'Create and edit rules on the <a href="%s">Promotions</a> tab.', 'paga' ), esc_url( admin_url( 'admin.php?page=' . AdminPage::SLUG ) ) ),
			),
			array(
				'key'     => 'line_strategy',
				'type'    => 'select',
				'label'   => __( 'When several item rules match one line', 'paga' ),
				'options' => array(
					'best'  => __( 'Best price for the customer wins (recommended)', 'paga' ),
					'first' => __( 'First rule by priority wins', 'paga' ),
					'sum'   => __( 'Combine them (compound in priority order)', 'paga' ),
				),
				'default' => $d['line_strategy'],
			),
			array( 'key' => 'floor_percent', 'type' => 'number', 'label' => __( 'Margin floor (minimum % of the original price per line)', 'paga' ), 'help' => __( '0 = only never below zero. Applied after all rules and caps.', 'paga' ), 'min' => 0, 'max' => 100, 'default' => 0 ),
			array( 'key' => 'max_order_percent', 'type' => 'number', 'label' => __( 'Maximum promotion discount per order (% of subtotal)', 'paga' ), 'help' => __( '0 = no limit.', 'paga' ), 'min' => 0, 'max' => 100, 'default' => 0 ),

			array( 'type' => 'heading', 'label' => __( 'Display', 'paga' ) ),
			array( 'key' => 'show_savings', 'type' => 'checkbox', 'label' => __( 'Show "You saved" in the side cart, cart, checkout, thank-you page and emails', 'paga' ), 'default' => true ),
			array( 'key' => 'savings_label', 'type' => 'text', 'label' => __( 'Savings label', 'paga' ), 'default' => $d['savings_label'] ),
			array( 'key' => 'savings_include_sale', 'type' => 'checkbox', 'label' => __( 'Include regular sale prices in the savings', 'paga' ), 'default' => true ),
			array( 'key' => 'strikethrough', 'type' => 'checkbox', 'label' => __( 'Strike through the original price of discounted lines (classic cart, side cart, orders)', 'paga' ), 'help' => __( 'The Cart and Checkout blocks always show it.', 'paga' ), 'default' => true ),
			array( 'key' => 'catalog_prices', 'type' => 'checkbox', 'label' => __( 'Show item price promotions on shop and product pages', 'paga' ), 'help' => __( 'Only promotions without conditions, such as a store-wide sale. If you use a page cache, clear it when a promotion starts or ends.', 'paga' ), 'default' => true ),
			array( 'key' => 'admin_trace', 'type' => 'checkbox', 'label' => __( 'Show a "Why this price?" panel to shop managers in the classic cart and checkout', 'paga' ), 'default' => false ),

			array( 'type' => 'heading', 'label' => __( 'Promo links', 'paga' ), 'help' => __( 'Share any page URL with <code>?pagapress_promo=CODE</code>. CODE is a promotion code (a rule with the "Arrived via promo link" condition) or a normal coupon code. The visitor is redirected to the clean URL and the code stays in their session. Works on cached pages: page caches do not cache URLs with a query string (WP Super Cache default) and the redirect itself is never cached.', 'paga' ) ),
			array( 'key' => 'pretty_links', 'type' => 'checkbox', 'label' => __( 'Also accept short links like /go/CODE/', 'paga' ), 'help' => __( 'Add ?to=/some-page/ to land elsewhere than the home page.', 'paga' ), 'default' => false ),
			array( 'key' => 'pretty_base', 'type' => 'text', 'label' => __( 'Short link prefix', 'paga' ), 'default' => 'go' ),
			array( 'key' => 'link_notice', 'type' => 'text', 'label' => __( 'Notice after a promotion link', 'paga' ), 'default' => $d['link_notice'] ),

			array( 'type' => 'heading', 'label' => __( 'Welcome coupon popup', 'paga' ), 'help' => __( 'Accessible dialog that trades an email for a unique, single-use coupon locked to that email, applied to the cart automatically. Uses the cart recovery consent mode and bot shield.', 'paga' ) ),
			array( 'key' => 'popup_enabled', 'type' => 'checkbox', 'label' => __( 'Enable the popup', 'paga' ), 'default' => false ),
			array(
				'key'     => 'popup_trigger',
				'type'    => 'select',
				'label'   => __( 'Show', 'paga' ),
				'options' => array(
					'exit'        => __( 'On exit intent (desktop); after the delay on touch devices', 'paga' ),
					'first_visit' => __( 'After the delay on the first visit', 'paga' ),
					'both'        => __( 'Whichever comes first', 'paga' ),
				),
				'default' => $d['popup_trigger'],
			),
			array( 'key' => 'popup_delay', 'type' => 'number', 'label' => __( 'Delay (seconds)', 'paga' ), 'min' => 0, 'max' => 600, 'default' => 10 ),
			array( 'key' => 'popup_frequency_days', 'type' => 'number', 'label' => __( 'Show at most once every (days)', 'paga' ), 'min' => 0, 'max' => 365, 'default' => 7 ),
			array( 'key' => 'popup_guests_only', 'type' => 'checkbox', 'label' => __( 'Only for visitors who are not logged in', 'paga' ), 'default' => true ),
			array( 'key' => 'popup_on_checkout', 'type' => 'checkbox', 'label' => __( 'Also on the checkout page', 'paga' ), 'default' => false ),
			array( 'key' => 'popup_title', 'type' => 'text', 'label' => __( 'Title', 'paga' ), 'default' => $d['popup_title'] ),
			array( 'key' => 'popup_text', 'type' => 'textarea', 'label' => __( 'Text', 'paga' ), 'default' => $d['popup_text'] ),
			array( 'key' => 'popup_button', 'type' => 'text', 'label' => __( 'Button', 'paga' ), 'default' => $d['popup_button'] ),
			array( 'key' => 'popup_success', 'type' => 'text', 'label' => __( 'Success message', 'paga' ), 'default' => $d['popup_success'] ),
			array(
				'key'     => 'popup_coupon_type',
				'type'    => 'select',
				'label'   => __( 'Coupon type', 'paga' ),
				'options' => array(
					'percent'       => __( 'Percentage', 'paga' ),
					'fixed_cart'    => __( 'Fixed cart amount', 'paga' ),
					'free_shipping' => __( 'Free shipping', 'paga' ),
				),
				'default' => $d['popup_coupon_type'],
			),
			array( 'key' => 'popup_coupon_amount', 'type' => 'number', 'label' => __( 'Coupon amount', 'paga' ), 'min' => 0, 'step' => '0.01', 'default' => 10 ),
			array( 'key' => 'popup_coupon_expiry_days', 'type' => 'number', 'label' => __( 'Valid for (days)', 'paga' ), 'min' => 1, 'max' => 365, 'default' => 7 ),
			array( 'key' => 'popup_coupon_min_spend', 'type' => 'number', 'label' => __( 'Minimum spend', 'paga' ), 'min' => 0, 'step' => '0.01', 'default' => 0 ),
			array( 'key' => 'popup_individual_use', 'type' => 'checkbox', 'label' => __( 'Individual use only', 'paga' ), 'default' => false ),
		);
	}

	public function tables( string $prefix, string $collate ): array {
		return Repository::schema( $prefix, $collate );
	}

	/** Option accessor for collaborators. */
	public function get( string $key, $default = null ) {
		return $this->opt( $key, $default );
	}

	private function part( string $name ) {
		if ( ! isset( $this->parts[ $name ] ) ) {
			switch ( $name ) {
				case 'coupons':
					$this->parts[ $name ] = new VirtualCoupons();
					break;
				case 'bridge':
					$this->parts[ $name ] = new CartBridge( $this, $this->part( 'coupons' ) );
					break;
				case 'links':
					$this->parts[ $name ] = new PromoLinks( $this );
					break;
				case 'catalog':
					$this->parts[ $name ] = new CatalogPrices( $this );
					break;
				case 'display':
					$this->parts[ $name ] = new Display( $this );
					break;
				case 'orders':
					$this->parts[ $name ] = new Orders( $this );
					break;
				case 'popup':
					$this->parts[ $name ] = new Popup( $this );
					break;
				case 'rest':
					$this->parts[ $name ] = new Rest();
					break;
				case 'admin':
					$this->parts[ $name ] = new AdminPage();
					break;
			}
		}
		return $this->parts[ $name ];
	}

	public function bridge(): CartBridge {
		return $this->part( 'bridge' );
	}

	public function catalog(): CatalogPrices {
		return $this->part( 'catalog' );
	}

	public function boot(): void {
		Api::enable( true );
		CustomerHistory::hooks();
		$this->part( 'coupons' )->hooks();
		$this->part( 'bridge' )->hooks();
		$this->part( 'links' )->hooks();
		$this->part( 'catalog' )->hooks();
		$this->part( 'display' )->hooks();
		$this->part( 'orders' )->hooks();
		$this->part( 'popup' )->hooks();
		$this->rest_hooks();
		do_action( 'pagapress_promotions_booted', $this );
	}

	public function boot_stats(): void {
		add_action( 'pagapress_order_stats', array( Orders::class, 'sync_usage' ), 10, 3 );
	}

	public function admin_boot(): void {
		Repository::maybe_install();
		$this->rest_hooks();
		$this->part( 'admin' )->hooks();
		$this->part( 'orders' )->admin_hooks();
		add_action( 'admin_notices', array( $this, 'error_notice' ) );
	}

	/** @var bool */
	private $rest_hooked = false;

	/** REST routes are needed on REST requests (not is_admin) and in the admin. */
	private function rest_hooks(): void {
		if ( ! $this->rest_hooked ) {
			$this->rest_hooked = true;
			$this->part( 'rest' )->hooks();
		}
	}

	public function admin_pages(): array {
		return array(
			array(
				'slug'   => AdminPage::SLUG,
				'title'  => __( 'Promotions', 'paga' ),
				'render' => array( $this->part( 'admin' ), 'render' ),
			),
		);
	}

	/** Safety-valve notice (only on PagaPress screens, for a day). */
	public function error_notice(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$error  = get_option( 'pagapress_promotions_last_error' );
		if ( ! $screen || false === strpos( (string) $screen->id, 'pagapress' ) || ! is_array( $error ) || time() - (int) $error['time'] > DAY_IN_SECONDS || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'Paga promotions', 'paga' ) . ':</strong> ' . esc_html( (string) $error['message'] ) . ' ' . esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $error['time'] ) ) . '</p></div>';
	}

	/** Log through Diagnostics when available (it only writes when its debug log is on), else WC logger for errors. */
	public static function log( string $message, string $level = 'info' ): void {
		if ( class_exists( '\PagaPress\Modules\Diagnostics\Logger' ) && \PagaPress\Modules\Diagnostics\Logger::enabled() ) {
			\PagaPress\Modules\Diagnostics\Logger::log( '[promotions] ' . $message, $level );
		} elseif ( in_array( $level, array( 'error', 'critical' ), true ) && function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->log( $level, '[promotions] ' . $message, array( 'source' => 'pagapress' ) );
		}
	}
}
