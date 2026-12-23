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
use PagaPress\Gift;
use PagaPress\Modules\AbstractModule;
use PagaPress\Modules\Checkout\Skins;
use PagaPress\Settings;
use PagaPress\Templates;

defined( 'ABSPATH' ) || exit;

class Module extends AbstractModule {

	/** @var Rewards|null */
	private $rewards = null;

	/** @var bool|null */
	private $active_here = null;

	/** @var FastCheckout|null */
	private $fast = null;

	/** @var bool The side cart runs in this request (it is on, and not in safe mode). */
	private $booted = false;

	public function id(): string {
		return 'sidecart';
	}

	public function title(): string {
		return __( 'Side cart', 'paga' );
	}

	public function description(): string {
		return __( 'A cart that slides out on every shop page, with a rewards bar, product suggestions, a cart icon for your header and a "Buy now" button.', 'paga' );
	}

	public function block_support(): string {
		return 'full';
	}

	public function texts(): array {
		$keys = array( 'title', 'recs_title', 'buy_now_label' );
		for ( $i = 1; $i <= RewardsCalculator::MAX; $i++ ) {
			$keys[] = 'tier' . $i . '_label';
		}
		return $keys;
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
			'hide_pages'               => array(),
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

	/** "Free shipping applies to": every method, and each zone's own rates by name, so two flat rates can be told apart. */
	private function shipping_method_options(): array {
		$out = array();
		if ( ! function_exists( 'WC' ) || ! did_action( 'woocommerce_init' ) || ! WC()->shipping() ) {
			return $out;
		}
		foreach ( WC()->shipping()->get_shipping_methods() as $id => $method ) {
			/* translators: %s: shipping method, e.g. Flat rate */
			$out[ $id ] = sprintf( __( '%s (all zones)', 'paga' ), $method->get_method_title() );
		}
		foreach ( $this->zones() as $zone ) {
			foreach ( $zone['methods'] as $m ) {
				if ( in_array( $m->id, array( 'local_pickup', 'pickup_location' ), true ) ) {
					continue;
				}
				$label = $zone['name'] . ': ' . $m->get_title();
				$name  = $label;
				for ( $n = 2; in_array( $label, $out, true ); $n++ ) {
					$label = $name . ' (' . $n . ')';
				}
				$out[ $m->id . ':' . $m->instance_id ] = $label;
			}
		}
		return $out;
	}

	/** @return array[] [ 'name' => string, 'methods' => \WC_Shipping_Method[] (switched on) ] */
	private function zones(): array {
		if ( ! class_exists( '\WC_Shipping_Zones' ) || ! did_action( 'woocommerce_init' ) ) {
			return array();
		}
		$ids = array_merge( array_keys( \WC_Shipping_Zones::get_zones() ), array( 0 ) );
		$out = array();
		foreach ( $ids as $id ) {
			$zone  = new \WC_Shipping_Zone( $id );
			$out[] = array(
				'name'    => $zone->get_zone_name(),
				'methods' => $zone->get_shipping_methods( true ),
			);
		}
		return $out;
	}

	/** The first zone whose "Free shipping" starts at an amount: [ zone name, amount ]. */
	private function zone_offer(): ?array {
		foreach ( $this->zones() as $zone ) {
			foreach ( $zone['methods'] as $m ) {
				if ( 'free_shipping' === $m->id && in_array( $m->requires, array( 'min_amount', 'either' ), true ) && (float) $m->min_amount > 0 ) {
					return array( $zone['name'], (float) $m->min_amount );
				}
			}
		}
		return null;
	}

	private function reward_types(): array {
		return array(
			''                 => __( 'Choose a reward', 'paga' ),
			Rules::ZONE_TYPE   => __( 'Free shipping, as in my shipping zones', 'paga' ),
			'free_shipping'    => __( 'Free shipping', 'paga' ),
			'percent_discount' => __( 'Percentage discount', 'paga' ),
			'fixed_discount'   => __( 'Money off', 'paga' ),
			'free_gift'        => __( 'Free gift', 'paga' ),
		);
	}

	/**
	 * The five goals. Plain rows, so they work without JavaScript; assets/js/sidecart/admin.js draws them as one table.
	 */
	private function goal_fields(): array {
		$fields = array();
		for ( $i = 1; $i <= RewardsCalculator::MAX; $i++ ) {
			/* translators: %d: goal number */
			$goal     = sprintf( __( 'Goal %d', 'paga' ), $i );
			$gift     = 'free_gift' === $this->opt( 'tier' . $i . '_type' ) ? (int) $this->opt( 'tier' . $i . '_value' ) : 0;
			$fields[] = array( 'key' => 'tier' . $i . '_amount', 'type' => 'number', 'min' => 0, 'step' => '0.01', 'label' => $goal . ': ' . __( 'when the cart reaches', 'paga' ) );
			$fields[] = array( 'key' => 'tier' . $i . '_type', 'type' => 'select', 'options' => $this->reward_types(), 'label' => $goal . ': ' . __( 'reward', 'paga' ) );
			$fields[] = array( 'key' => 'tier' . $i . '_value', 'type' => 'number', 'min' => 0, 'step' => '0.01', 'label' => $goal . ': ' . __( 'percent or amount off', 'paga' ) );
			$fields[] = array( 'key' => 'tier' . $i . '_gift', 'type' => 'product', 'variations' => true, 'default' => $gift, 'label' => $goal . ': ' . __( 'gift', 'paga' ) );
			$fields[] = array( 'key' => 'tier' . $i . '_label', 'type' => 'text', 'label' => $goal . ': ' . __( 'text (optional)', 'paga' ) );
		}
		return $fields;
	}

	public function fields(): array {
		$rewards = array( 'key' => 'rewards_enabled' );
		$buy_now = array( 'key' => 'buy_now' );
		$recs    = array( 'key' => 'recs_enabled' );
		$icon    = '<code>[paga_cart]</code> <button type="button" class="button button-small hide-if-no-js pagapress-copy" data-copy="[paga_cart]" data-done="' . esc_attr__( 'Copied', 'paga' ) . '">' . esc_html__( 'Copy', 'paga' ) . '</button>';
		return array_merge(
			array(
				array( 'key' => 'h_general', 'type' => 'heading', 'label' => __( 'Drawer', 'paga' ) ),
				array( 'key' => 'title', 'type' => 'text', 'label' => __( 'Drawer title', 'paga' ) ),
				array( 'key' => 'auto_open', 'type' => 'checkbox', 'label' => __( 'Open after add to cart', 'paga' ) ),
				array(
					'key'   => 'floating_button',
					'type'  => 'checkbox',
					'label' => __( 'Floating cart button', 'paga' ),
					/* translators: %s: the shortcode and a Copy button */
					'help'  => sprintf( __( 'For a cart icon in your header, add %s there.', 'paga' ), $icon ),
				),
				array(
					'key'     => 'button_position',
					'type'    => 'select',
					'label'   => __( 'Button side', 'paga' ),
					'when'    => array( 'key' => 'floating_button' ),
					'options' => array(
						'right' => __( 'Bottom right', 'paga' ),
						'left'  => __( 'Bottom left', 'paga' ),
					),
				),
				array( 'key' => 'coupon_form', 'type' => 'checkbox', 'label' => __( 'Coupon box', 'paga' ) ),

				array( 'key' => 'h_where', 'type' => 'heading', 'label' => __( 'Where it shows', 'paga' ), 'fold' => true ),
				array( 'key' => 'enable_mobile', 'type' => 'checkbox', 'label' => __( 'On phones', 'paga' ) ),
				array( 'key' => 'show_on_cart', 'type' => 'checkbox', 'label' => __( 'On the cart page', 'paga' ) ),
				array( 'key' => 'show_on_checkout', 'type' => 'checkbox', 'label' => __( 'On the checkout page', 'paga' ) ),
				array( 'key' => 'show_bumps', 'type' => 'checkbox', 'label' => __( 'Order bumps in the cart', 'paga' ), 'help' => __( 'Shows the bumps you placed in the side cart.', 'paga' ) ),
				array( 'key' => 'hide_pages', 'type' => 'pages', 'label' => __( 'Hide the side cart on these pages', 'paga' ) ),

				array( 'key' => 'h_rewards', 'type' => 'heading', 'label' => __( 'Rewards bar', 'paga' ), 'help' => __( 'Shows shoppers how close they are to a reward. Of two discounts, only the better one applies.', 'paga' ) ),
				array( 'key' => 'rewards_enabled', 'type' => 'checkbox', 'label' => __( 'Rewards bar', 'paga' ) ),
			),
			$this->goal_fields(),
			array(
				array( 'key' => 'h_rewards_more', 'type' => 'heading', 'label' => __( 'More reward settings', 'paga' ), 'fold' => true ),
				array(
					'key'     => 'rewards_basis',
					'type'    => 'select',
					'label'   => __( 'Goals count', 'paga' ),
					'when'    => $rewards,
					'options' => array(
						'before_discounts' => __( 'The cart before coupons', 'paga' ),
						'after_discounts'  => __( 'The cart after coupons', 'paga' ),
					),
				),
				array( 'key' => 'rewards_on_pages', 'type' => 'checkbox', 'label' => __( 'Also on the cart and checkout pages', 'paga' ), 'when' => $rewards ),
				array(
					'key'     => 'rewards_shipping_methods',
					'type'    => 'multiselect',
					'label'   => __( 'Free shipping applies to', 'paga' ),
					'when'    => $rewards,
					'options' => $this->shipping_method_options(),
					'help'    => __( 'Nothing ticked: every method except local pickup.', 'paga' ),
				),

				array( 'key' => 'h_fast', 'type' => 'heading', 'label' => __( 'Fast checkout', 'paga' ) ),
				array(
					'key'     => 'checkout_mode',
					'type'    => 'select',
					'label'   => __( 'Checkout button', 'paga' ),
					'options' => array(
						'page'   => __( 'Goes to the checkout page', 'paga' ),
						'drawer' => __( 'Opens the checkout inside the side cart', 'paga' ),
					),
				),
				array( 'key' => 'buy_now', 'type' => 'checkbox', 'label' => __( '"Buy now" button on product pages', 'paga' ), 'help' => __( 'Takes the shopper straight to the checkout with that product.', 'paga' ) ),
				array( 'key' => 'buy_now_label', 'type' => 'text', 'label' => __( '"Buy now" button text', 'paga' ), 'when' => $buy_now ),
				array( 'key' => 'buy_now_empty_cart', 'type' => 'checkbox', 'label' => __( '"Buy now" buys only that product', 'paga' ), 'help' => __( 'Empties the cart first, coupons included.', 'paga' ), 'when' => $buy_now ),
				array( 'key' => 'skip_cart', 'type' => 'checkbox', 'label' => __( 'Skip the cart page', 'paga' ), 'help' => __( 'Shoppers who open the cart page go to the checkout.', 'paga' ) ),

				array( 'key' => 'h_recs', 'type' => 'heading', 'label' => __( 'Suggestions', 'paga' ) ),
				array( 'key' => 'recs_enabled', 'type' => 'checkbox', 'label' => __( 'Suggest products in the cart', 'paga' ), 'help' => __( 'The cross-sells of what is in the cart come first.', 'paga' ) ),
				array( 'key' => 'recs_title', 'type' => 'text', 'label' => __( 'Heading', 'paga' ), 'when' => $recs ),
				array(
					'key'     => 'recs_fallback',
					'type'    => 'select',
					'label'   => __( 'When there are not enough cross-sells', 'paga' ),
					'when'    => $recs,
					'options' => array(
						'upsells_then_products' => __( 'Show upsells, then my products', 'paga' ),
						'upsells'               => __( 'Show upsells', 'paga' ),
						'products'              => __( 'Show my products', 'paga' ),
						'none'                  => __( 'Show nothing more', 'paga' ),
					),
				),
				array( 'key' => 'recs_products', 'type' => 'products', 'label' => __( 'My products', 'paga' ), 'when' => array( 'key' => 'recs_fallback', 'value' => array( 'upsells_then_products', 'products' ) ) ),
				array( 'key' => 'recs_max', 'type' => 'number', 'min' => 1, 'max' => 8, 'label' => __( 'Show at most', 'paga' ), 'after' => __( 'products', 'paga' ), 'when' => $recs ),
			)
		);
	}

	/* ------------------------------------------------------------------ */
	/* Settings screen                                                     */
	/* ------------------------------------------------------------------ */

	public function admin_boot(): void {
		add_filter( 'pagapress_sanitize_settings_sidecart', array( Rules::class, 'store_gifts' ) );
		add_action( 'pagapress_admin_enqueue', array( $this, 'admin_assets' ) );
	}

	public function admin_assets(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- which screen is open.
		if ( 'pagapress-checkout' !== ( $_GET['page'] ?? '' ) || 'sidecart' !== ( $_GET['tab'] ?? '' ) ) {
			return;
		}
		// phpcs:enable
		wp_enqueue_style( 'pagapress-sidecart-admin', Assets::url( 'css/sidecart/admin.css' ), array(), Assets::version( 'css/sidecart/admin.css' ) );
		wp_enqueue_script( 'pagapress-sidecart-admin', Assets::url( 'js/sidecart/admin.js' ), array( 'pagapress-admin' ), Assets::version( 'js/sidecart/admin.js' ), true );

		$offer = null;
		$used  = false;
		for ( $i = 1; $i <= RewardsCalculator::MAX; $i++ ) {
			$used = $used || '' !== (string) $this->opt( 'tier' . $i . '_type' );
		}
		$zone = $used ? null : $this->zone_offer();
		if ( $zone ) {
			/* translators: 1: shipping zone name, 2: amount */
			$offer = sprintf( __( 'Your zone “%1$s” gives free shipping from %2$s.', 'paga' ), $zone[0], html_entity_decode( wp_strip_all_tags( wc_price( $zone[1] ) ), ENT_QUOTES, 'UTF-8' ) );
		}
		wp_localize_script(
			'pagapress-sidecart-admin',
			'pagapressSidecartAdmin',
			array(
				'zoneType' => Rules::ZONE_TYPE,
				'offer'    => (string) $offer,
				'currency' => html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ),
				'i18n'     => array(
					'show'     => __( 'Show it in the bar', 'paga' ),
					'reaches'  => __( 'When the cart reaches', 'paga' ),
					'reward'   => __( 'Reward', 'paga' ),
					'value'    => __( 'Value or gift', 'paga' ),
					'text'     => __( 'Text (optional)', 'paga' ),
					'add'      => __( 'Add a goal', 'paga' ),
					'remove'   => __( 'Remove', 'paga' ),
					/* translators: %d: goal number */
					'goal'     => __( 'Goal %d', 'paga' ),
					'zoneNote' => __( 'The amount of your shipping zone', 'paga' ),
					'none'     => __( 'Nothing to enter', 'paga' ),
				),
			)
		);
	}

	/**
	 * Where the side cart shows, and what keeps a goal from showing.
	 */
	public function status(): array {
		$except = array();
		if ( ! $this->opt( 'show_on_checkout' ) ) {
			$except[] = __( 'the checkout', 'paga' );
		}
		if ( ! $this->opt( 'show_on_cart' ) ) {
			$except[] = __( 'the cart page', 'paga' );
		}
		$hidden = array_filter( (array) $this->opt( 'hide_pages' ) );
		if ( $hidden ) {
			/* translators: %d: number of pages */
			$except[] = sprintf( _n( '%d page you chose', '%d pages you chose', count( $hidden ), 'paga' ), count( $hidden ) );
		}
		/* translators: %s: list of pages, e.g. "the checkout, the cart page" */
		$text  = $except ? sprintf( __( 'on every shop page except: %s.', 'paga' ), implode( ', ', $except ) ) : __( 'on every shop page.', 'paga' );
		$state = 'on';
		$all   = $hidden ? get_posts( array( 'post_type' => 'page', 'post_status' => 'publish', 'numberposts' => 1, 'fields' => 'ids', 'post__not_in' => array_map( 'intval', $hidden ) ) ) : array( 1 ); // phpcs:ignore -- one row, admin only.
		if ( ! $all ) {
			$state = 'warning';
			$text  = __( 'on product and category pages only: every page of your site is hidden.', 'paga' );
		} elseif ( ! $this->opt( 'floating_button' ) && ! $this->opt( 'auto_open' ) ) {
			$state = 'warning';
			$text  = __( 'only when a shopper clicks your own cart icon or link: the floating button and opening after add to cart are off.', 'paga' );
		}
		if ( ! $this->opt( 'enable_mobile' ) ) {
			$text .= ' ' . __( 'Not on phones.', 'paga' );
		}
		$url   = function_exists( 'wc_get_page_permalink' ) ? (string) wc_get_page_permalink( 'shop' ) : '';
		$items = array( array( $state, $text, $url, __( 'See it on my store', 'paga' ) ) );
		$goal  = $this->goal_problem();
		if ( '' !== $goal ) {
			$items[] = array( 'warning', $goal );
		}
		return $items;
	}

	/** The first goal that cannot show as typed, in a sentence; '' when all can. */
	private function goal_problem(): string {
		if ( ! $this->opt( 'rewards_enabled' ) ) {
			return '';
		}
		for ( $i = 1; $i <= RewardsCalculator::MAX; $i++ ) {
			$type = (string) $this->opt( 'tier' . $i . '_type' );
			if ( '' === $type ) {
				continue;
			}
			if ( Rules::ZONE_TYPE === $type ) {
				if ( ! $this->zone_offer() ) {
					/* translators: %d: goal number */
					return sprintf( __( 'Goal %d: no shipping zone of yours has free shipping from an amount, so there is nothing to show.', 'paga' ), $i );
				}
				continue;
			}
			if ( (float) $this->opt( 'tier' . $i . '_amount' ) <= 0 ) {
				/* translators: %d: goal number */
				return sprintf( __( 'Goal %d has no amount, so it does not show.', 'paga' ), $i );
			}
			$value   = (float) $this->opt( 'tier' . $i . '_value' );
			$problem = 'free_gift' === $type && function_exists( 'wc_get_product' ) ? Gift::problem( (int) $value ) : '';
			if ( '' !== $problem ) {
				/* translators: 1: goal number, 2: what is wrong with the gift, a whole sentence */
				return sprintf( __( 'Goal %1$d: %2$s', 'paga' ), $i, $problem );
			}
			if ( in_array( $type, array( 'percent_discount', 'fixed_discount' ), true ) && $value <= 0 ) {
				/* translators: %d: goal number */
				return sprintf( __( 'Goal %d has no value, so it does not show.', 'paga' ), $i );
			}
		}
		return '';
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

	/** Runs even when the tool is off or in safe mode: a header must not show "[paga_cart]" as text then. */
	public function boot_stats(): void {
		add_shortcode( 'paga_cart', '__return_empty_string' );
		add_action( 'woocommerce_cart_loaded_from_session', array( $this, 'clear_gifts' ), 99 );
		add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'mark_gift' ), 10, 3 );
	}

	/**
	 * Mark the gift of a goal on the order, so that "Buy these items again" does not sell it.
	 *
	 * @param \WC_Order_Item_Product $item   Item.
	 * @param string                 $key    Cart item key.
	 * @param array                  $values Cart item.
	 */
	public function mark_gift( $item, $key, $values = array() ): void {
		if ( $item instanceof \WC_Order_Item_Product && Rewards::is_gift( $values ) ) {
			$item->add_meta_data( '_pagapress_cart_gift', 1, true );
		}
	}

	/**
	 * Gifts of goals that are no longer given.
	 *
	 * @param mixed $cart Cart.
	 */
	public function clear_gifts( $cart ): void {
		if ( ! $this->booted || ! $this->rewards()->enabled() ) {
			Rewards::clear( $cart );
		}
	}

	public function boot(): void {
		$this->booted = true;
		$this->rewards()->hooks();
		$this->fast()->hooks();

		add_filter( 'woocommerce_add_to_cart_fragments', array( $this, 'fragments' ) );
		add_filter( 'woocommerce_update_order_review_fragments', array( $this, 'checkout_fragments' ) );
		add_action( 'woocommerce_add_to_cart', array( $this, 'flag_open_after_redirect' ), 20, 6 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ), 20 );
		add_action( 'wp_footer', array( $this, 'render_shell' ), 5 );
		add_shortcode( 'paga_cart', array( $this, 'cart_icon' ) );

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
		if ( $this->hidden_here() ) {
			$on = false;
		}
		$this->active_here = (bool) apply_filters( 'pagapress_sidecart_active', $on, $page );
		if ( $this->fast()->is_embed() ) {
			$this->active_here = false; // Never a drawer inside the drawer.
		}
		return $this->active_here;
	}

	/** The owner chose to keep the side cart off this page. */
	private function hidden_here(): bool {
		$hidden = $this->opt( 'hide_pages' );
		if ( ! $hidden || ! function_exists( 'is_page' ) ) {
			return false;
		}
		$id = 0;
		if ( function_exists( 'is_shop' ) && is_shop() ) {
			$id = (int) wc_get_page_id( 'shop' );
		} elseif ( is_page() ) {
			$id = (int) get_queried_object_id();
		} elseif ( is_home() && ! is_front_page() ) {
			$id = (int) get_option( 'page_for_posts' );
		}
		return Rules::page_hidden( $id, $hidden );
	}

	private function page_bar_here(): bool {
		return $this->opt( 'rewards_on_pages' ) && $this->rewards()->enabled() && in_array( Context::page_type(), array( 'cart', 'checkout' ), true ) && ! $this->hidden_here();
	}

	public function enqueue(): void {
		if ( is_admin() ) {
			return;
		}
		if ( $this->fast()->is_embed() ) {
			// The checkout inside the side cart: the rewards bar above it, and nothing else of the side cart.
			if ( $this->page_bar_here() ) {
				Assets::style( 'pagapress-sidecart', 'css/sidecart/sidecart.css' );
				$this->add_look( 'pagapress-sidecart' );
			}
			return;
		}
		if ( ! $this->active_here() && ! $this->page_bar_here() ) {
			// Added to the cart on a page without the side cart: it must not spring open on a later one.
			if ( function_exists( 'WC' ) && WC()->session && WC()->session->get( 'pagapress_sc_open' ) ) {
				WC()->session->set( 'pagapress_sc_open', null );
			}
			return;
		}
		Assets::style( 'pagapress-sidecart', 'css/sidecart/sidecart.css' );
		$this->add_look( 'pagapress-sidecart' );
		$this->enqueue_script();
	}

	private function enqueue_script(): void {
		static $done = false;
		if ( $done ) {
			return;
		}
		$done = true;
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
				'cartTitle'    => $this->text( 'title' ),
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

	/** Colour, corners and font chosen in Checkout design, for the side cart's own elements. */
	private function add_look( string $handle ): void {
		if ( ! Settings::module_enabled( 'checkout' ) ) {
			return;
		}
		$skin    = (string) Settings::get( 'checkout', 'skin', 'clean' );
		$primary = (string) Settings::get( 'checkout', 'primary_color', '' );
		$radius  = (string) Settings::get( 'checkout', 'radius', '' );
		$font    = (string) Settings::get( 'checkout', 'font', 'inherit' );
		$vars    = Skins::vars( $skin, array( 'primary' => $primary, 'radius' => $radius, 'font' => $font ) );
		$vars    = (array) apply_filters( 'pagapress_checkout_skin_vars', $vars, $skin );
		$look    = Rules::look( $skin, $primary, $radius, $font, $vars );
		if ( ! $look['vars'] ) {
			return;
		}
		$css = Skins::css( '.pagapress-sc,.pagapress-sc-toggle,.pagapress-rewards--page,.paga-cart,.pagapress-buy-now', $look['vars'] );
		$buy = '';
		if ( $look['color'] ) {
			$buy .= 'background:var(--pagapress-primary);border-color:var(--pagapress-primary);color:var(--pagapress-primary-contrast);';
		}
		if ( $look['radius'] ) {
			$buy .= 'border-radius:var(--pagapress-radius);';
			$css .= '.pagapress-sc-toggle.pagapress-sc-toggle{border-radius:var(--pagapress-radius);}';
		}
		if ( $look['font'] ) {
			$buy .= 'font-family:var(--pagapress-font);';
		}
		if ( $buy ) {
			$css .= '.pagapress-buy-now.pagapress-buy-now.button.alt{' . $buy . '}';
		}
		wp_add_inline_style( $handle, $css );
	}

	/**
	 * [paga_cart]: a cart icon with the number of items, for a header or menu. Opens the side cart, or goes to the cart
	 * page where there is none.
	 *
	 * @param array|string $atts text, total="yes".
	 */
	public function cart_icon( $atts = array() ): string {
		if ( ! function_exists( 'wc_get_cart_url' ) ) {
			return '';
		}
		$atts   = shortcode_atts(
			array(
				'text'  => '',
				'total' => '',
			),
			(array) $atts,
			'paga_cart'
		);
		$front  = ! is_admin() && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST );
		$drawer = $front && $this->active_here();
		if ( $front && ! $this->fast()->is_embed() ) {
			Assets::style( 'pagapress-cart-icon', 'css/sidecart/icon.css' );
			$this->add_look( 'pagapress-cart-icon' );
			$this->enqueue_script();
		}
		$text = (string) $atts['text'];
		$html = '<a class="paga-cart pagapress-open-cart" href="' . esc_url( wc_get_cart_url() ) . '"' . ( $drawer ? ' aria-haspopup="dialog"' : '' ) . '>'
			. '<span class="paga-cart__icon"><svg aria-hidden="true" focusable="false" width="24" height="24" viewBox="0 0 24 24"><path d="M3 4h2l2.4 10.2a2 2 0 0 0 2 1.6h7.2a2 2 0 0 0 2-1.5L20 8H6.2" stroke="currentColor" stroke-width="2" fill="none" stroke-linecap="round" stroke-linejoin="round"/><circle cx="10" cy="20" r="1.5" fill="currentColor"/><circle cx="17" cy="20" r="1.5" fill="currentColor"/></svg>'
			. $this->render_count() . '</span>'
			. ( '' !== $text ? '<span class="paga-cart__text">' . esc_html( $text ) . '</span>' : '<span class="pagapress-sr-only">' . esc_html__( 'Cart', 'paga' ) . '</span>' );
		if ( 'yes' === strtolower( (string) $atts['total'] ) ) {
			$html .= $this->render_total();
		}
		return $html . '</a>';
	}

	private function render_total(): string {
		$cart = function_exists( 'WC' ) ? WC()->cart : null;
		return '<span class="paga-cart-total">' . ( $cart && ! $cart->is_empty() ? wp_kses_post( $cart->get_cart_subtotal() ) : '' ) . '</span>';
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
		if ( ! empty( $cart_item_data[ Rewards::GIFT_KEY ] ) || ! empty( $cart_item_data['pagapress_promo_gift'] ) || ! empty( $cart_item_data['pagapress_bump_id'] ) ) {
			return; // The shopper did not add these.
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
				'title'    => $this->text( 'title' ),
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
		$state = $this->rewards()->view( $context );
		if ( empty( $state['tiers'] ) ) {
			return '<div class="pagapress-rewards pagapress-rewards--' . esc_attr( $context ) . '" hidden></div>';
		}
		return Templates::render( 'sidecart/rewards-bar', array( 'state' => $state ), false );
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
			'unlocked'        => $items && $this->rewards()->enabled() ? $this->rewards()->shown()->evaluate( $this->rewards()->amount() )['unlocked'] : array(),
			'bumps'           => $bumps,
			'recommendations' => $items ? $this->recommendations() : array(),
			'recs_title'      => $this->text( 'recs_title' ),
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
		$fragments['span.paga-cart-total']    = $this->render_total();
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
		if ( $done || $this->hidden_here() ) {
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
		return $this->hidden_here() ? $content : $this->render_rewards( 'page' ) . $content;
	}

	/* ------------------------------------------------------------------ */
	/* Endpoints                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * Common JSON reply: fragments + cart hash (+ message).
	 *
	 * @param string $message Message.
	 * @param bool   $ok      Success.
	 * @param bool   $show    A success the shopper must read: the cart does not show it.
	 */
	private function reply( string $message = '', bool $ok = true, bool $show = false ): void {
		WC()->cart->calculate_totals();
		$this->set_cart_cookies();
		ob_start();
		woocommerce_mini_cart();
		$mini      = (string) ob_get_clean();
		$fragments = apply_filters( 'woocommerce_add_to_cart_fragments', array( 'div.widget_shopping_cart_content' => '<div class="widget_shopping_cart_content">' . $mini . '</div>' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook, applied for compatibility.
		$payload   = array(
			'fragments' => $fragments,
			'cart_hash' => WC()->cart->get_cart_hash(),
			'count'     => (int) WC()->cart->get_cart_contents_count(),
			'message'   => $message,
			'show'      => $show,
		);
		if ( $ok ) {
			wp_send_json_success( $payload );
		}
		wp_send_json_error( $payload, 400 );
	}

	/**
	 * WooCommerce writes the cart's cookies on page loads and when a product is added or removed, not when a quantity or a
	 * coupon changes by Ajax. The other tabs, and a page brought back with the back button, learn of the change from them.
	 */
	private function set_cart_cookies(): void {
		if ( headers_sent() ) {
			return;
		}
		if ( WC()->cart->is_empty() ) {
			wc_setcookie( 'woocommerce_items_in_cart', 0, time() - HOUR_IN_SECONDS );
			wc_setcookie( 'woocommerce_cart_hash', '', time() - HOUR_IN_SECONDS );
			return;
		}
		wc_setcookie( 'woocommerce_items_in_cart', 1 );
		wc_setcookie( 'woocommerce_cart_hash', WC()->cart->get_cart_hash() );
	}

	/** Collect and clear Woo notices of a type as plain text. */
	private function take_notices( string $type ): string {
		$messages = array();
		foreach ( wc_get_notices( $type ) as $notice ) {
			$messages[] = html_entity_decode( wp_strip_all_tags( is_array( $notice ) ? $notice['notice'] : (string) $notice ), ENT_QUOTES, 'UTF-8' ); // The script shows it as text.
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
		$this->reply( $note ?? __( 'Cart updated.', 'paga' ), true, isset( $note ) );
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
