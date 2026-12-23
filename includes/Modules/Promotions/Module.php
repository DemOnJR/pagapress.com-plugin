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
		return __( 'Automatic discounts without codes: sales, quantity discounts, buy X get Y, cart discounts, free shipping and free gifts. Shoppers see what they saved, and tax stays correct.', 'paga' );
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
		$d       = $this->defaults();
		$savings = array( 'key' => 'show_savings' );
		$popup   = array( 'key' => 'popup_enabled' );
		return array(
			array(
				'type'  => 'heading',
				'label' => __( 'More than one promotion', 'paga' ),
				'help'  => sprintf( /* translators: %s: link */ __( 'Create and change promotions on the <a href="%s">Promotions</a> tab.', 'paga' ), esc_url( admin_url( 'admin.php?page=' . AdminPage::SLUG ) ) ),
			),
			array(
				'key'     => 'line_strategy',
				'type'    => 'select',
				'label'   => __( 'When two promotions fit one product', 'paga' ),
				'options' => array(
					'best'  => __( 'The shopper gets the better price (recommended)', 'paga' ),
					'first' => __( 'Only the one with the higher place in the order counts', 'paga' ),
					'sum'   => __( 'Both count, one after the other', 'paga' ),
				),
				'default' => $d['line_strategy'],
			),

			array( 'type' => 'heading', 'label' => __( 'What shoppers see', 'paga' ) ),
			array( 'key' => 'show_savings', 'type' => 'checkbox', 'label' => __( 'Show how much they saved', 'paga' ), 'help' => __( 'In the side cart, cart, checkout, order confirmation and emails.', 'paga' ), 'default' => true ),
			array( 'key' => 'savings_label', 'type' => 'text', 'label' => __( 'Text before the amount', 'paga' ), 'default' => $d['savings_label'], 'when' => $savings ),
			array( 'key' => 'savings_include_sale', 'type' => 'checkbox', 'label' => __( 'Count sale prices too', 'paga' ), 'default' => true, 'when' => $savings ),
			array( 'key' => 'strikethrough', 'type' => 'checkbox', 'label' => __( 'Cross out the old price of discounted items', 'paga' ), 'help' => __( 'In the cart, side cart and orders. The Cart and Checkout blocks always do.', 'paga' ), 'default' => true ),
			array( 'key' => 'catalog_prices', 'type' => 'checkbox', 'label' => __( 'Show lower prices on shop and product pages', 'paga' ), 'help' => __( 'For promotions that are for everybody, such as a store-wide sale. With a page cache, clear it when a promotion starts or ends.', 'paga' ), 'default' => true ),

			array( 'type' => 'heading', 'label' => __( 'Limits', 'paga' ), 'fold' => true ),
			array( 'key' => 'floor_percent', 'type' => 'number', 'label' => __( 'Never sell an item for less than', 'paga' ), 'after' => __( '% of its price', 'paga' ), 'help' => __( '0 = no limit.', 'paga' ), 'min' => 0, 'max' => 100, 'default' => 0 ),
			array( 'key' => 'max_order_percent', 'type' => 'number', 'label' => __( 'Never take more off an order than', 'paga' ), 'after' => __( '% of the items', 'paga' ), 'help' => __( '0 = no limit.', 'paga' ), 'min' => 0, 'max' => 100, 'default' => 0 ),

			array( 'type' => 'heading', 'label' => __( 'Promotion links', 'paga' ), 'fold' => true, 'help' => __( 'Add <code>?pagapress_promo=CODE</code> to any address of your shop and share it: the promotion or coupon with that code is applied for the visitor.', 'paga' ) ),
			array( 'key' => 'pretty_links', 'type' => 'checkbox', 'label' => __( 'Also accept short links such as /go/CODE/', 'paga' ), 'help' => __( 'Add ?to=/some-page/ to send visitors to another page than the home page.', 'paga' ), 'default' => false ),
			array( 'key' => 'pretty_base', 'type' => 'text', 'label' => __( 'Word in short links', 'paga' ), 'default' => 'go', 'when' => array( 'key' => 'pretty_links' ) ),
			array( 'key' => 'link_notice', 'type' => 'text', 'label' => __( 'Message after somebody follows a link', 'paga' ), 'default' => $d['link_notice'] ),

			array( 'type' => 'heading', 'label' => __( 'Welcome popup', 'paga' ), 'fold' => true, 'help' => __( 'Asks for an email address and gives a coupon for it in return. It follows the email consent settings of cart recovery.', 'paga' ) ),
			array( 'key' => 'popup_enabled', 'type' => 'checkbox', 'label' => __( 'Show the welcome popup', 'paga' ), 'default' => false ),
			array(
				'key'     => 'popup_trigger',
				'type'    => 'select',
				'label'   => __( 'When it opens', 'paga' ),
				'help'    => __( 'On phones, "about to leave" means after the wait below.', 'paga' ),
				'options' => array(
					'exit'        => __( 'When the visitor is about to leave', 'paga' ),
					'first_visit' => __( 'After a while on the first visit', 'paga' ),
					'both'        => __( 'Whichever comes first', 'paga' ),
				),
				'default' => $d['popup_trigger'],
				'when'    => $popup,
			),
			array( 'key' => 'popup_delay', 'type' => 'number', 'label' => __( 'Wait', 'paga' ), 'after' => __( 'seconds', 'paga' ), 'min' => 0, 'max' => 600, 'default' => 10, 'when' => $popup ),
			array( 'key' => 'popup_frequency_days', 'type' => 'number', 'label' => __( 'Do not show again for', 'paga' ), 'after' => __( 'days', 'paga' ), 'min' => 0, 'max' => 365, 'default' => 7, 'when' => $popup ),
			array( 'key' => 'popup_guests_only', 'type' => 'checkbox', 'label' => __( 'Only for visitors who are not logged in', 'paga' ), 'default' => true, 'when' => $popup ),
			array( 'key' => 'popup_on_checkout', 'type' => 'checkbox', 'label' => __( 'Also on the checkout page', 'paga' ), 'default' => false, 'when' => $popup ),
			array( 'key' => 'popup_title', 'type' => 'text', 'label' => __( 'Heading', 'paga' ), 'default' => $d['popup_title'], 'when' => $popup ),
			array( 'key' => 'popup_text', 'type' => 'textarea', 'label' => __( 'Text', 'paga' ), 'default' => $d['popup_text'], 'when' => $popup ),
			array( 'key' => 'popup_button', 'type' => 'text', 'label' => __( 'Button text', 'paga' ), 'default' => $d['popup_button'], 'when' => $popup ),
			array( 'key' => 'popup_success', 'type' => 'text', 'label' => __( 'Message once the code is applied', 'paga' ), 'default' => $d['popup_success'], 'when' => $popup ),
			array(
				'key'     => 'popup_coupon_type',
				'type'    => 'select',
				'label'   => __( 'The coupon gives', 'paga' ),
				'options' => array(
					'percent'       => __( 'A percentage off', 'paga' ),
					'fixed_cart'    => __( 'An amount off the cart', 'paga' ),
					'free_shipping' => __( 'Free shipping', 'paga' ),
				),
				'default' => $d['popup_coupon_type'],
				'when'    => $popup,
			),
			array( 'key' => 'popup_coupon_amount', 'type' => 'number', 'label' => __( 'How much off', 'paga' ), 'help' => __( 'Not used for free shipping.', 'paga' ), 'min' => 0, 'step' => '0.01', 'default' => 10, 'when' => $popup ),
			array( 'key' => 'popup_coupon_expiry_days', 'type' => 'number', 'label' => __( 'The code works for', 'paga' ), 'after' => __( 'days', 'paga' ), 'min' => 1, 'max' => 365, 'default' => 7, 'when' => $popup ),
			array( 'key' => 'popup_coupon_min_spend', 'type' => 'number', 'label' => __( 'Only for carts of at least', 'paga' ), 'help' => __( '0 = any cart.', 'paga' ), 'min' => 0, 'step' => '0.01', 'default' => 0, 'when' => $popup ),
			array( 'key' => 'popup_individual_use', 'type' => 'checkbox', 'label' => __( 'Cannot be used with other coupons', 'paga' ), 'default' => false, 'when' => $popup ),

			array( 'type' => 'heading', 'label' => __( 'For testing', 'paga' ), 'fold' => true ),
			array( 'key' => 'admin_trace', 'type' => 'checkbox', 'label' => __( 'Show shop managers why each price is what it is', 'paga' ), 'help' => __( 'A list in the classic cart and checkout, which shoppers never see.', 'paga' ), 'default' => false ),
		);
	}

	public function texts(): array {
		return array( 'savings_label', 'link_notice', 'popup_title', 'popup_text', 'popup_button', 'popup_success' );
	}

	/** @param array $texts Texts for WPML and Polylang: name => text. */
	public function translatable_texts( $texts ): array {
		$texts = (array) $texts;
		foreach ( Repository::all() as $rule ) {
			if ( 'active' === $rule['status'] ) {
				$texts = array_merge( $texts, RuleSchema::texts( $rule ) );
			}
		}
		return $texts;
	}

	/** Are promotions working, and what keeps one from working. */
	public function status(): array {
		$page    = admin_url( 'admin.php?page=' . AdminPage::SLUG );
		$rules   = Repository::all();
		$running = array_filter(
			RuleSchema::running( $rules, time(), wp_timezone_string() ),
			static function ( $rule ) {
				return ! Limits::used_up( $rule );
			}
		);
		$broken  = count( array_filter( array_map( array( Repository::class, 'problem' ), $running ) ) );
		$running = count( $running ) - $broken;
		if ( $running ) {
			/* translators: %d: number of promotions */
			$items = array( array( 'on', sprintf( _n( '%d promotion is running.', '%d promotions are running.', $running, 'paga' ), $running ), $page, __( 'See the promotions', 'paga' ), __( 'On', 'paga' ) ) );
		} else {
			$items = array( array( 'off', __( 'No promotion is running.', 'paga' ), $page . '#new', __( 'Add a promotion', 'paga' ), __( 'Off', 'paga' ) ) );
		}
		if ( $broken ) {
			/* translators: %d: number of promotions */
			$items[] = array( 'warning', sprintf( _n( '%d promotion is switched on but cannot work. The list says why.', '%d promotions are switched on but cannot work. The list says why.', $broken, 'paga' ), $broken ), $page, __( 'See the promotions', 'paga' ) );
		}
		if ( function_exists( 'wc_coupons_enabled' ) && ! wc_coupons_enabled() && array_intersect( array( 'cart', 'bogo' ), wp_list_pluck( wp_list_filter( $rules, array( 'status' => 'active' ) ), 'type' ) ) ) {
			$items[] = array( 'warning', __( 'Coupons are switched off in WooCommerce, so cart discounts and buy X get Y do not apply.', 'paga' ), admin_url( 'admin.php?page=wc-settings' ), __( 'WooCommerce settings', 'paga' ) );
		}
		$currency = CurrencySwitchers::problem( 'promotions' );
		if ( '' !== $currency ) {
			$items[] = array( 'warning', $currency );
		}
		return $items;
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

	/** @var bool Promotions work in this request. */
	private $booted = false;

	public function boot(): void {
		$this->booted = true;
		Api::enable( true );
		CustomerHistory::hooks();
		$this->part( 'coupons' )->hooks();
		$this->part( 'bridge' )->hooks();
		( new RanOut( $this->bridge() ) )->hooks();
		$this->part( 'links' )->hooks();
		$this->part( 'catalog' )->hooks();
		$this->part( 'display' )->hooks();
		$this->part( 'orders' )->hooks();
		$this->part( 'popup' )->hooks();
		$this->rest_hooks();
		do_action( 'pagapress_promotions_booted', $this );
	}

	/** Runs even when the tool is off or in safe mode. */
	public function boot_stats(): void {
		add_action( 'pagapress_order_stats', array( Orders::class, 'sync_usage' ), 10, 3 );
		add_action( 'pagapress_order_stats', array( Limits::class, 'sync' ), 10, 1 );
		add_action( 'woocommerce_before_delete_order', array( Limits::class, 'on_delete' ), 10, 1 );
		add_action( 'woocommerce_delete_order', array( Limits::class, 'on_delete' ), 10, 1 );
		add_action( 'woocommerce_privacy_remove_order_personal_data', array( Limits::class, 'anonymize' ), 10, 1 );
		add_action( 'woocommerce_cart_loaded_from_session', array( $this, 'clear_cart' ), 99 );
	}

	/** @param \WC_Cart $cart Cart. */
	public function clear_cart( $cart ): void {
		if ( ! $this->booted ) {
			CartBridge::clear( $cart );
		}
	}

	public function admin_boot(): void {
		Repository::maybe_install();
		$this->rest_hooks();
		$this->part( 'admin' )->hooks();
		$this->part( 'orders' )->admin_hooks();
		add_action( 'admin_notices', array( $this, 'error_notice' ) );
		add_filter( 'pagapress_translatable_texts', array( $this, 'translatable_texts' ) );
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
