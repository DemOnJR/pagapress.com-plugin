<?php
/**
 * Order bumps module.
 *
 * A bump is a normal cart item carrying `pagapress_bump_id` cart item data; its price is adjusted in
 * `woocommerce_before_calculate_totals` (priority 20). Classic checkout: rendered on standard checkout hooks and
 * toggled via wc-ajax=pagapress_bump_toggle. Checkout block: rendered in the order summary area and toggled via the
 * Store API update callback (`pagapress_store_api_update`, action `bump_toggle`).
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Bumps;

use PagaPress\Ajax;
use PagaPress\Assets;
use PagaPress\Choices;
use PagaPress\Context;
use PagaPress\Events;
use PagaPress\Modules\AbstractModule;
use PagaPress\Modules\Promotions\Api as PromotionsApi;
use PagaPress\Multilingual;
use PagaPress\OrderStats;
use PagaPress\Settings;
use PagaPress\Templates;

defined( 'ABSPATH' ) || exit;

class Module extends AbstractModule {

	const CART_KEY = 'pagapress_bump_id';
	/** Order meta: bump id => revenue this order currently adds to the counters. */
	const COUNTED_META = '_pagapress_bumps_counted';

	/** @var Selector|null */
	private $selector = null;

	/** @var bool Re-entrancy guard for auto-removal. */
	private $syncing = false;

	/** @var array spl_object_id => base price before our discount. */
	private $base_prices = array();

	/** @var array|null Request cache of bump records (with product availability). */
	private $records = null;

	public function id(): string {
		return 'bumps';
	}

	public function title(): string {
		return __( 'Order bumps', 'paga' );
	}

	public function description(): string {
		return __( 'Small extras shoppers add with one tick, on the checkout and in the side cart.', 'paga' );
	}

	public function texts(): array {
		return array( 'offer_label' );
	}

	public function defaults(): array {
		return array(
			'max_per_slot'  => 2,
			'offer_label'   => __( 'Special offer', 'paga' ),
			'lock_quantity' => true,
			'auto_remove'   => true,
		);
	}

	public function fields(): array {
		return array(
			array(
				'key'   => 'manage',
				'type'  => 'heading',
				'label' => __( 'Order bumps', 'paga' ),
				'help'  => sprintf(
					/* translators: %s: admin URL */
					__( 'Create and edit your offers on the <a href="%s">Order bumps</a> screen.', 'paga' ),
					function_exists( 'admin_url' ) ? esc_url( admin_url( 'admin.php?page=pagapress-bumps&tab=bumps' ) ) : '#'
				),
			),
			array(
				'key'   => 'max_per_slot',
				'type'  => 'number',
				'label' => __( 'Most offers in one place', 'paga' ),
				'min'   => 1,
				'max'   => 10,
				'help'  => __( 'On the Checkout block all checkout places are one place: the order summary.', 'paga' ),
			),
			array(
				'key'   => 'offer_label',
				'type'  => 'text',
				'label' => __( 'Label of an added offer', 'paga' ),
				'help'  => __( 'Shown under the product name in the cart and at checkout.', 'paga' ),
			),
			array(
				'type'  => 'heading',
				'key'   => 'h_more',
				'label' => __( 'More options', 'paga' ),
				'fold'  => true,
			),
			array(
				'key'   => 'lock_quantity',
				'type'  => 'checkbox',
				'label' => __( 'Only one of each offer', 'paga' ),
				'help'  => __( 'The shopper cannot change the quantity of an added offer.', 'paga' ),
			),
			array(
				'key'   => 'auto_remove',
				'type'  => 'checkbox',
				'label' => __( 'Remove offers that no longer apply', 'paga' ),
				'help'  => __( 'An added offer leaves the cart when its conditions are no longer met.', 'paga' ),
			),
		);
	}

	public function status(): array {
		$bumps   = Repository::all();
		$reasons = Visibility::all( $bumps );
		$on      = 0;
		$showing = 0;
		$broken  = 0;
		foreach ( $bumps as $bump ) {
			if ( empty( $bump['config']['active'] ) ) {
				continue;
			}
			++$on;
			$state    = Visibility::state( $reasons[ $bump['id'] ] );
			$showing += 'on' === $state ? 1 : 0;
			$broken  += 'warning' === $state ? 1 : 0;
		}
		$list = admin_url( 'admin.php?page=' . AdminPage::SLUG . '&tab=bumps' );
		if ( ! $on ) {
			return array( array( 'off', __( 'No order bump is turned on.', 'paga' ), $list, __( 'Open Order bumps', 'paga' ) ) );
		}
		$items = array();
		if ( $showing ) {
			/* translators: %d: number of offers */
			$items[] = array( 'on', sprintf( _n( '%d offer is on.', '%d offers are on.', $showing, 'paga' ), $showing ), $list, __( 'See them', 'paga' ) );
		} elseif ( ! $broken ) {
			$items[] = array( 'off', __( 'No offer is running now: each one starts later or has ended.', 'paga' ), $list, __( 'See them', 'paga' ) );
		}
		if ( $broken ) {
			/* translators: %d: number of offers */
			$items[] = array( 'warning', sprintf( _n( '%d offer is turned on but does not show as it is set up.', '%d offers are turned on but do not show as they are set up.', $broken, 'paga' ), $broken ), $list, __( 'See why', 'paga' ) );
		}
		return $items;
	}

	public function block_support(): string {
		return 'full';
	}

	public function admin_pages(): array {
		return array(
			array(
				'slug'  => 'pagapress-bumps',
				'title' => __( 'Order bumps', 'paga' ),
				'render' => array( new AdminPage(), 'render' ),
			),
		);
	}

	public function admin_boot(): void {
		add_action( 'init', array( Repository::class, 'register_post_type' ) );
		( new AdminPage() )->hooks();
		add_filter( 'pagapress_overview_alerts', array( $this, 'overview_alerts' ) );
		add_filter( 'pagapress_translatable_texts', array( $this, 'translatable_texts' ) );
	}

	/** The words of every bump that is on, for WPML and Polylang. */
	public function translatable_texts( $texts ): array {
		$texts = (array) $texts;
		foreach ( Repository::active() as $bump ) {
			foreach ( BumpConfig::TEXTS as $key ) {
				$texts[ BumpConfig::text_name( $bump['id'], $key ) ] = (string) $bump['config'][ $key ];
			}
		}
		return $texts;
	}

	/** Active bumps that shoppers never see: no product to sell, or a side cart that is off. */
	public function overview_alerts( $alerts ): array {
		$alerts  = (array) $alerts;
		$bumps   = Repository::all();
		$reasons = Visibility::all( $bumps );
		$broken  = 0;
		$no_cart = 0;
		foreach ( $reasons as $reason ) {
			$broken  += in_array( $reason, Visibility::PRODUCT, true ) ? 1 : 0;
			$no_cart += in_array( $reason, array( 'sidecart_off', 'sidecart_no_bumps' ), true ) ? 1 : 0;
		}
		$url = admin_url( 'admin.php?page=pagapress-bumps&tab=bumps' );
		if ( $broken ) {
			/* translators: %d: number of bumps */
			$alerts[] = array( 'warning', sprintf( _n( '%d active order bump offers a product that is missing or cannot be bought, so it is never shown.', '%d active order bumps offer a product that is missing or cannot be bought, so they are never shown.', $broken, 'paga' ), $broken ), $url );
		}
		if ( $no_cart ) {
			/* translators: %d: number of bumps */
			$alerts[] = array( 'warning', sprintf( _n( '%d active order bump is placed in the side cart, which does not show order bumps now.', '%d active order bumps are placed in the side cart, which does not show order bumps now.', $no_cart, 'paga' ), $no_cart ), $url );
		}
		return $alerts;
	}

	public function boot(): void {
		add_action( 'init', array( Repository::class, 'register_post_type' ) );

		// Cart behaviour (front, wc-ajax, Store API).
		add_action( 'woocommerce_before_calculate_totals', array( $this, 'before_calculate_totals' ), 20 );
		add_action( 'woocommerce_cart_loaded_from_session', array( $this, 'cart_loaded' ), 20 );
		add_filter( 'woocommerce_get_item_data', array( $this, 'item_data' ), 10, 2 );
		add_filter( 'woocommerce_cart_item_quantity', array( $this, 'cart_item_quantity' ), 20, 3 );
		add_filter( 'woocommerce_store_api_product_quantity_editable', array( $this, 'store_api_qty_editable' ), 10, 3 );
		add_filter( 'pagapress_sidecart_item_qty_locked', array( $this, 'sidecart_qty_locked' ), 10, 2 );

		// Endpoints.
		Ajax::front( 'bump_toggle', array( $this, 'ajax_toggle' ) );
		Ajax::front( 'bump_render', array( $this, 'ajax_render' ) );
		Ajax::front( 'bump_view', array( $this, 'ajax_view' ) );
		add_action( 'pagapress_store_api_update', array( $this, 'store_api_update' ), 10, 2 );

		// Rendering.
		foreach ( BumpConfig::CLASSIC_SLOTS as $slot => $hook ) {
			add_action(
				$hook,
				function () use ( $slot ) {
					echo $this->render_slot( $slot ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- template escapes.
				},
				15
			);
		}
		add_filter( 'woocommerce_update_order_review_fragments', array( $this, 'checkout_fragments' ) );
		// The block itself, not its order summary: a page made with an early version of the block has no inner blocks.
		add_filter( 'render_block_woocommerce/checkout', array( $this, 'render_block_summary' ) );
		add_filter( 'pagapress_bumps_for_slot', array( $this, 'filter_for_slot' ), 10, 3 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ), 20 );

		// Tracking + attribution.
		add_action( 'pagapress_track', array( $this, 'on_track' ), 10, 2 );
		add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'order_line_item' ), 10, 3 );
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'order_processed_classic' ), 10, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'attribute_order' ) );
	}

	/* ------------------------------------------------------------------ */
	/* Data                                                                 */
	/* ------------------------------------------------------------------ */

	private function selector(): Selector {
		if ( ! $this->selector ) {
			$this->selector = new Selector( new RulesEngine() );
		}
		return $this->selector;
	}

	/**
	 * Bump records for the Selector: config + offer ids + availability + in-cart state.
	 *
	 * @param bool $fresh Ignore request cache (after cart changes).
	 * @return array
	 */
	public function records( bool $fresh = false ): array {
		if ( null !== $this->records && ! $fresh ) {
			return $this->records;
		}
		$in_cart = $this->bumps_in_cart();
		$out     = array();
		foreach ( Repository::active() as $bump ) {
			$product = wc_get_product( (int) $bump['config']['offer_id'] );
			$out[]   = array(
				'id'        => $bump['id'],
				'title'     => $bump['title'],
				'config'    => $bump['config'],
				'product'   => $product,
				'offer_ids' => $product ? array_filter( array( $product->get_id(), $product->get_parent_id() ) ) : array(),
				'available' => self::offer_available( $product ),
				'in_cart'   => isset( $in_cart[ $bump['id'] ] ),
				'choice'    => $in_cart[ $bump['id'] ] ?? '', // Size or colour in the cart.
			);
		}
		$this->records = (array) apply_filters( 'pagapress_bumps_records', $out );
		return $this->records;
	}

	/**
	 * Anything the shopper can add from the offer itself; with options, at least one of them.
	 *
	 * @param \WC_Product|false|null $product Product.
	 */
	public static function offer_available( $product ): bool {
		if ( ! $product || ! $product->is_purchasable() || ! $product->is_in_stock() ) {
			return false;
		}
		if ( $product->is_type( 'grouped' ) || $product->is_type( 'external' ) || ( Choices::needed( $product ) && ! Choices::all( $product ) ) ) {
			return false;
		}
		return (bool) apply_filters( 'pagapress_bumps_offer_available', true, $product );
	}

	/** @return array<int,string> Bump id => key of the size or colour in the cart (see Choices). */
	private function bumps_in_cart(): array {
		$ids = array();
		if ( function_exists( 'WC' ) && WC()->cart ) {
			foreach ( WC()->cart->get_cart() as $item ) {
				if ( ! empty( $item[ self::CART_KEY ] ) ) {
					$ids[ (int) $item[ self::CART_KEY ] ] = empty( $item['variation_id'] ) ? '' : Choices::key( (int) $item['variation_id'], (array) $item['variation'] );
				}
			}
		}
		return $ids;
	}

	/**
	 * Build the rules context from the cart (bump and gift lines excluded).
	 *
	 * @param \WC_Cart|null $cart Cart.
	 */
	public function context( $cart = null ): array {
		$cart     = $cart ? $cart : ( function_exists( 'WC' ) ? WC()->cart : null );
		$products = array();
		$cats     = array();
		$subtotal = 0.0;
		$count    = 0;
		if ( $cart ) {
			foreach ( $cart->get_cart() as $item ) {
				if ( ! empty( $item[ self::CART_KEY ] ) || ! empty( $item['pagapress_gift'] ) || ! empty( $item['pagapress_promo_gift'] ) || empty( $item['data'] ) ) {
					continue;
				}
				/** @var \WC_Product $product */
				$product    = $item['data'];
				$qty        = (int) $item['quantity'];
				$products[] = (int) $item['product_id'];
				if ( ! empty( $item['variation_id'] ) ) {
					$products[] = (int) $item['variation_id'];
				}
				$parent_id = $product->get_parent_id() ? $product->get_parent_id() : $product->get_id();
				foreach ( wc_get_product_cat_ids( $parent_id ) as $cat_id ) {
					$cats[] = (int) $cat_id;
					foreach ( get_ancestors( (int) $cat_id, 'product_cat', 'taxonomy' ) as $ancestor ) {
						$cats[] = (int) $ancestor;
					}
				}
				$subtotal += (float) wc_get_price_to_display( $product, array( 'qty' => $qty ) );
				$count    += $qty;
			}
		}
		$user     = function_exists( 'wp_get_current_user' ) ? wp_get_current_user() : null;
		$customer = function_exists( 'WC' ) ? WC()->customer : null;
		$context  = array(
			'product_ids'  => $products,
			'category_ids' => $cats,
			'subtotal'     => $subtotal,
			'item_count'   => $count,
			'logged_in'    => is_user_logged_in(),
			'roles'        => $user ? (array) $user->roles : array(),
			'country'      => $customer ? (string) $customer->get_billing_country() : '',
			// Only codes the shopper has: an automatic discount is a coupon of its own in the cart.
			'coupons'      => $cart ? array_values( array_filter( (array) $cart->get_applied_coupons(), static function ( $code ) { return ! PromotionsApi::is_pagapress_code( (string) $code ); } ) ) : array(),
		);
		return RulesEngine::normalize_context( (array) apply_filters( 'pagapress_bumps_context', $context, $cart ) );
	}

	private function now(): int {
		return time();
	}

	private function find_record( int $id ): ?array {
		foreach ( $this->records() as $record ) {
			if ( $record['id'] === $id ) {
				return $record;
			}
		}
		return null;
	}

	/* ------------------------------------------------------------------ */
	/* Cart: pricing, auto-remove, labels                                   */
	/* ------------------------------------------------------------------ */

	/**
	 * Price adjustment + auto-removal. Priority 20 so plugins changing prices earlier (currency, roles) are respected.
	 *
	 * @param \WC_Cart $cart Cart.
	 */
	public function before_calculate_totals( $cart ): void {
		if ( ! $cart || ( is_admin() && ! wp_doing_ajax() ) ) {
			return;
		}
		$this->sync( $cart );
		$this->apply_prices( $cart );
	}

	/** @param \WC_Cart $cart Cart. */
	public function cart_loaded( $cart ): void {
		if ( ! $cart ) {
			return;
		}
		$this->apply_prices( $cart ); // So mini-carts show the bump price even before totals are calculated.
	}

	/**
	 * Remove bumps whose rules/schedule/stock no longer allow them. Guarded against re-entrancy: removing an item
	 * triggers calculate_totals() again, which calls us again; the nested call skips this part.
	 *
	 * @param \WC_Cart $cart Cart.
	 */
	private function sync( $cart ): void {
		if ( $this->syncing || ! $this->opt( 'auto_remove' ) ) {
			return;
		}
		$bump_items = array();
		foreach ( $cart->get_cart() as $key => $item ) {
			if ( ! empty( $item[ self::CART_KEY ] ) ) {
				$bump_items[ $key ] = (int) $item[ self::CART_KEY ];
			}
		}
		if ( ! $bump_items ) {
			return;
		}
		$this->syncing = true;
		$context       = $this->context( $cart );
		$records       = $this->records( true );
		foreach ( $bump_items as $key => $bump_id ) {
			$record = null;
			foreach ( $records as $r ) {
				if ( $r['id'] === $bump_id ) {
					$record = $r;
				}
			}
			$keep = $record && $this->selector()->eligible( $record, $context, $this->now() );
			$keep = (bool) apply_filters( 'pagapress_bumps_keep_in_cart', $keep, $bump_id, $cart->get_cart_item( $key ), $context );
			if ( ! $keep ) {
				$cart->remove_cart_item( $key );
				Events::track(
					'bump_remove',
					array(
						'bump_id'   => $bump_id,
						'object_id' => $bump_id,
						'reason'    => 'rules',
					)
				);
				do_action( 'pagapress_bumps_auto_removed', $bump_id, $key );
			}
		}
		$this->records = null;
		$this->syncing = false;
	}

	/** @param \WC_Cart $cart Cart. */
	private function apply_prices( $cart ): void {
		$lock = (bool) $this->opt( 'lock_quantity' );
		foreach ( $cart->get_cart() as $key => $item ) {
			if ( empty( $item[ self::CART_KEY ] ) || empty( $item['data'] ) || ! is_object( $item['data'] ) ) {
				continue;
			}
			$bump = Repository::get( (int) $item[ self::CART_KEY ] );
			if ( ! $bump ) {
				continue;
			}
			if ( $lock && 1 !== (int) $item['quantity'] ) {
				$cart->cart_contents[ $key ]['quantity'] = 1;
			}
			/** @var \WC_Product $product */
			$product = $item['data'];
			$oid     = spl_object_id( $product );
			if ( ! isset( $this->base_prices[ $oid ] ) ) {
				$this->base_prices[ $oid ] = (float) $product->get_price( 'edit' );
			}
			$base  = $this->base_prices[ $oid ];
			$price = Pricing::price( $base, $bump['config']['discount_type'], (float) $bump['config']['discount_value'] );
			$price = (float) apply_filters( 'pagapress_bumps_item_price', $price, $item, $bump['config'], $base );
			$product->set_price( $price );
		}
	}

	/**
	 * "Special offer" label (classic cart/checkout/mini-cart and Store API item_data).
	 *
	 * @param array $data Item data.
	 * @param array $item Cart item.
	 */
	public function item_data( $data, $item ) {
		if ( empty( $item[ self::CART_KEY ] ) ) {
			return $data;
		}
		$bump   = Repository::get( (int) $item[ self::CART_KEY ] );
		$saving = '';
		if ( $bump && ! empty( $item['data'] ) ) {
			$oid  = spl_object_id( $item['data'] );
			$base = $this->base_prices[ $oid ] ?? (float) $item['data']->get_regular_price();
			$save = Pricing::saving( (float) $base, $bump['config']['discount_type'], (float) $bump['config']['discount_value'] );
			if ( $save > 0 ) {
				/* translators: %s: amount saved */
				$saving = sprintf( __( 'You save %s', 'paga' ), wp_strip_all_tags( wc_price( wc_get_price_to_display( $item['data'], array( 'price' => $save ) ) ) ) );
			}
		}
		$data   = is_array( $data ) ? $data : array();
		$data[] = array(
			'key'     => $this->text( 'offer_label' ),
			'value'   => $saving ? $saving : __( 'Added from offer', 'paga' ),
			'display' => '',
		);
		return $data;
	}

	/**
	 * Classic cart: show a fixed quantity for bumps when locked.
	 *
	 * @param string $html Quantity html.
	 * @param string $key  Cart item key.
	 * @param array  $item Cart item.
	 */
	public function cart_item_quantity( $html, $key, $item = array() ) {
		if ( ! empty( $item[ self::CART_KEY ] ) && $this->opt( 'lock_quantity' ) ) {
			return sprintf( '1 <input type="hidden" name="cart[%s][qty]" value="1" />', esc_attr( $key ) );
		}
		return $html;
	}

	/**
	 * Store API: quantity not editable for locked bumps.
	 *
	 * @param bool        $editable Editable.
	 * @param \WC_Product $product  Product.
	 * @param array       $item     Cart item.
	 */
	public function store_api_qty_editable( $editable, $product = null, $item = array() ) {
		if ( is_array( $item ) && ! empty( $item[ self::CART_KEY ] ) && $this->opt( 'lock_quantity' ) ) {
			return false;
		}
		return $editable;
	}

	/**
	 * @param bool  $locked Locked.
	 * @param array $item   Cart item.
	 */
	public function sidecart_qty_locked( $locked, $item ) {
		return ( is_array( $item ) && ! empty( $item[ self::CART_KEY ] ) && $this->opt( 'lock_quantity' ) ) ? true : $locked;
	}

	/* ------------------------------------------------------------------ */
	/* Toggle                                                               */
	/* ------------------------------------------------------------------ */

	/**
	 * Add or remove a bump from the cart.
	 *
	 * @param int    $bump_id Bump id.
	 * @param bool   $add     Add (true) or remove.
	 * @param string $source  checkout|block|side_cart.
	 * @param string $choice  Size or colour (see Choices), for a product with options.
	 * @return array{ok:bool,in_cart:bool,message:string}
	 */
	public function toggle( int $bump_id, bool $add, string $source = 'checkout', string $choice = '' ): array {
		$cart   = WC()->cart;
		$record = $this->find_record( $bump_id );
		if ( ! $cart || ! $bump_id ) {
			return array( 'ok' => false, 'in_cart' => false, 'message' => __( 'This offer is no longer available.', 'paga' ) );
		}
		$name = $record && $record['product'] ? $record['product']->get_name() : __( 'Offer', 'paga' );

		if ( ! $add ) {
			// Removal works even if the bump was deactivated meanwhile.
			$removed = false;
			foreach ( $cart->get_cart() as $key => $item ) {
				if ( isset( $item[ self::CART_KEY ] ) && (int) $item[ self::CART_KEY ] === $bump_id ) {
					if ( ! empty( $item['data'] ) ) {
						$name = $item['data']->get_name();
					}
					$cart->remove_cart_item( $key );
					$removed = true;
				}
			}
			if ( $removed ) {
				Events::track( 'bump_remove', array( 'bump_id' => $bump_id, 'object_id' => $bump_id, 'reason' => 'customer', 'source' => $source ) );
				do_action( 'pagapress_bumps_removed', $bump_id, $source );
			}
			$this->records = null;
			/* translators: %s: product name */
			return array( 'ok' => true, 'in_cart' => false, 'message' => sprintf( __( '%s removed from your order.', 'paga' ), $name ) );
		}

		if ( ! $record ) {
			return array( 'ok' => false, 'in_cart' => false, 'message' => __( 'This offer is no longer available.', 'paga' ) );
		}
		$swap = $record['in_cart'] && '' !== $choice && $choice !== $record['choice'] && Choices::needed( $record['product'] );
		if ( $record['in_cart'] && ! $swap ) {
			/* translators: %s: product name */
			return array( 'ok' => true, 'in_cart' => true, 'message' => sprintf( __( '%s added to your order.', 'paga' ), $name ) );
		}
		if ( ! $this->selector()->eligible( $record, $this->context( $cart ), $this->now() ) ) {
			return array( 'ok' => false, 'in_cart' => false, 'message' => __( 'This offer is no longer available.', 'paga' ) );
		}

		/** @var \WC_Product $product */
		$product      = $record['product'];
		$product_id   = $product->get_parent_id() ? $product->get_parent_id() : $product->get_id();
		$variation_id = $product->is_type( 'variation' ) ? $product->get_id() : 0;
		$variation    = $variation_id ? wc_get_product_variation_attributes( $variation_id ) : array();
		if ( Choices::needed( $product ) ) {
			$picked = Choices::pick( $product, $choice );
			if ( ! $picked ) {
				return array( 'ok' => false, 'in_cart' => $record['in_cart'], 'message' => '' === $choice ? __( 'Please choose an option first.', 'paga' ) : __( 'This option is no longer available. Please choose another one.', 'paga' ) );
			}
			$product      = $picked['product'];
			$variation_id = $product->get_id();
			$variation    = $picked['attributes'];
			$name         = $record['product']->get_name() . ' (' . $picked['label'] . ')';
		}
		$item_data    = (array) apply_filters( 'pagapress_bumps_cart_item_data', array( self::CART_KEY => $bump_id ), $bump_id, $record );

		// Respect other plugins' add-to-cart validation (P1).
		$valid = apply_filters( 'woocommerce_add_to_cart_validation', true, $product_id, 1, $variation_id, $variation, $item_data ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook, applied for compatibility.
		$key   = $valid ? $cart->add_to_cart( $product_id, 1, $variation_id, $variation, $item_data ) : false;
		$this->records = null;
		if ( ! $key ) {
			$notices = function_exists( 'wc_get_notices' ) ? wc_get_notices( 'error' ) : array();
			$msg     = $notices ? wp_strip_all_tags( is_array( $notices[0] ) ? $notices[0]['notice'] : (string) $notices[0] ) : __( 'This offer could not be added.', 'paga' );
			if ( $notices && function_exists( 'wc_clear_notices' ) ) {
				wc_clear_notices();
			}
			return array( 'ok' => false, 'in_cart' => $record['in_cart'], 'message' => $msg );
		}
		if ( $swap ) {
			foreach ( $cart->get_cart() as $old => $item ) {
				if ( $old !== $key && (int) ( $item[ self::CART_KEY ] ?? 0 ) === $bump_id ) {
					$cart->remove_cart_item( $old );
				}
			}
			$this->records = null;
			/* translators: %s: product name with the chosen size or colour */
			return array( 'ok' => true, 'in_cart' => true, 'message' => sprintf( __( 'Changed to %s.', 'paga' ), $name ) );
		}

		$price = Pricing::price( (float) wc_get_price_to_display( $product ), $record['config']['discount_type'], (float) $record['config']['discount_value'] );
		Events::track( 'bump_accept', array( 'bump_id' => $bump_id, 'object_id' => $bump_id, 'value' => $price, 'source' => $source ) );
		do_action( 'pagapress_bumps_accepted', $bump_id, $key, $source );
		/* translators: %s: product name */
		return array( 'ok' => true, 'in_cart' => true, 'message' => sprintf( __( '%s added to your order.', 'paga' ), $name ) );
	}

	/** Classic: wc-ajax=pagapress_bump_toggle (bump_id, add, source, fragments). */
	public function ajax_toggle(): void {
		Ajax::verify();
		$bump_id = isset( $_POST['bump_id'] ) ? absint( wp_unslash( $_POST['bump_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in ajax_toggle() via Ajax::verify().
		$add     = isset( $_POST['add'] ) && in_array( sanitize_key( wp_unslash( $_POST['add'] ) ), array( '1', 'true', 'yes' ), true ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in ajax_toggle() via Ajax::verify().
		$source  = isset( $_POST['source'] ) ? sanitize_key( wp_unslash( $_POST['source'] ) ) : 'checkout'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in ajax_toggle() via Ajax::verify().
		$choice  = isset( $_POST['choice'] ) ? sanitize_text_field( wp_unslash( $_POST['choice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in ajax_toggle() via Ajax::verify().
		$result  = $this->toggle( $bump_id, $add, $source, $choice );
		WC()->cart->calculate_totals();
		$payload = array(
			'in_cart'   => $result['in_cart'],
			'message'   => $result['message'],
			'cart_hash' => WC()->cart->get_cart_hash(),
		);
		if ( ! empty( $_POST['fragments'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in ajax_toggle() via Ajax::verify().
			$payload['fragments'] = self::cart_fragments();
		}
		if ( $result['ok'] ) {
			wp_send_json_success( $payload );
		}
		wp_send_json_error( $payload, 409 );
	}

	/** wc-ajax=pagapress_bump_render (slot) → fresh HTML for one slot (block checkout re-hydration). */
	public function ajax_render(): void {
		Ajax::verify();
		$slot = isset( $_POST['slot'] ) ? sanitize_key( wp_unslash( $_POST['slot'] ) ) : BumpConfig::BLOCK; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in ajax_render() via Ajax::verify().
		if ( BumpConfig::BLOCK !== $slot && ! in_array( $slot, BumpConfig::slots(), true ) ) {
			wp_send_json_error( array( 'message' => 'bad slot' ), 400 );
		}
		wp_send_json_success( array( 'html' => $this->render_slot( $slot ) ) );
	}

	/** wc-ajax=pagapress_bump_view: view counting when the analytics module is not active. */
	public function ajax_view(): void {
		Ajax::verify();
		$ids = isset( $_POST['bump_ids'] ) ? array_map( 'absint', explode( ',', sanitize_text_field( wp_unslash( $_POST['bump_ids'] ) ) ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in ajax_view() via Ajax::verify().
		foreach ( array_slice( array_unique( array_filter( $ids ) ), 0, 10 ) as $id ) {
			if ( Repository::exists( $id ) ) {
				Events::track( 'bump_view', array( 'bump_id' => $id, 'object_id' => $id ) );
			}
		}
		wp_send_json_success();
	}

	/**
	 * Checkout block: PagaPress.refreshCheckout({action:'bump_toggle', bump_id, add}).
	 *
	 * @param string $action Action.
	 * @param array  $data   Data.
	 */
	public function store_api_update( $action, $data ): void {
		if ( 'bump_toggle' !== $action ) {
			return;
		}
		$data = is_array( $data ) ? $data : array();
		$add  = isset( $data['add'] ) && filter_var( $data['add'], FILTER_VALIDATE_BOOLEAN );
		$this->toggle( absint( $data['bump_id'] ?? 0 ), $add, 'block', is_string( $data['choice'] ?? null ) ? sanitize_text_field( $data['choice'] ) : '' );
	}

	/** Woo fragments (same shape as wc-ajax=get_refreshed_fragments) so mini-carts and the side cart stay in sync. */
	public static function cart_fragments(): array {
		ob_start();
		woocommerce_mini_cart();
		$mini = (string) ob_get_clean();
		return (array) apply_filters( 'woocommerce_add_to_cart_fragments', array( 'div.widget_shopping_cart_content' => '<div class="widget_shopping_cart_content">' . $mini . '</div>' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook, applied for compatibility.
	}

	/* ------------------------------------------------------------------ */
	/* Rendering                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * Render a slot (wrapper always present so fragments can replace it).
	 *
	 * @param string $slot Slot id or 'block'.
	 */
	public function render_slot( string $slot ): string {
		$limit = (int) apply_filters( 'pagapress_bumps_max_per_slot', (int) $this->opt( 'max_per_slot', 2 ), $slot );
		$bumps = $this->selector()->select( $this->records(), $slot, $this->context(), $this->now(), $limit );
		$bumps = (array) apply_filters( 'pagapress_bumps_selected', $bumps, $slot );
		$cards = array();
		foreach ( $bumps as $bump ) {
			$cards[] = self::card_vars( $bump, $slot );
		}
		return Templates::render(
			'bumps/slot',
			array(
				'slot'  => $slot,
				'cards' => $cards,
			),
			false
		);
	}

	/**
	 * @param array  $bump Bump record.
	 * @param string $slot Slot.
	 */
	public static function card_vars( array $bump, string $slot ): array {
		/** @var \WC_Product $product */
		$product  = $bump['product'];
		$config   = $bump['config'];
		foreach ( BumpConfig::TEXTS as $key ) {
			$config[ $key ] = Multilingual::translate( BumpConfig::text_name( (int) $bump['id'], $key ), (string) $config[ $key ] );
		}
		$input_id = 'pagapress-bump-' . (int) $bump['id'] . '-' . $slot;
		$choice   = Choices::field(
			$product,
			(string) ( $bump['choice'] ?? '' ),
			static function ( $option ) use ( $config ) {
				return (float) wc_get_price_to_display( $option, array( 'price' => Pricing::price( (float) $option->get_price(), $config['discount_type'], (float) $config['discount_value'] ) ) );
			},
			$input_id . '-choice'
		);
		$priced   = $product;
		if ( $choice ) {
			$picked = '' !== $choice['chosen'] ? Choices::pick( $product, $choice['chosen'] ) : null;
			$priced = $picked ? $picked['product'] : $choice['low'];
		}
		$base_raw = (float) $priced->get_price();
		$bump_raw = Pricing::price( $base_raw, $config['discount_type'], (float) $config['discount_value'] );
		$base     = (float) wc_get_price_to_display( $priced, array( 'price' => $base_raw ) );
		$price    = (float) wc_get_price_to_display( $priced, array( 'price' => $bump_raw ) );
		$image_id = $config['image_id'] ? (int) $config['image_id'] : (int) $product->get_image_id();
		if ( ! $image_id && $product->get_parent_id() ) {
			$parent   = wc_get_product( $product->get_parent_id() );
			$image_id = $parent ? (int) $parent->get_image_id() : 0;
		}
		return array(
			'id'          => (int) $bump['id'],
			'slot'        => $slot,
			'input_id'    => $input_id,
			'choice'      => $choice,
			'from'        => $choice && $choice['varies'] && '' === $choice['chosen'],
			'checked'     => ! empty( $bump['in_cart'] ),
			'headline'    => $config['headline'] ? $config['headline'] : $product->get_name(),
			'description' => $config['description'],
			'label'       => $config['checkbox_label'] ? $config['checkbox_label'] : __( 'Yes, add this to my order', 'paga' ),
			'image'       => $image_id ? wp_get_attachment_image( $image_id, 'woocommerce_gallery_thumbnail', false, array( 'alt' => '', 'class' => 'pagapress-bump__img', 'loading' => 'lazy' ) ) : '',
			'name'        => $product->get_name(),
			'price'       => $price,
			'base'        => $base,
			'price_html'  => wc_price( $price ),
			'base_html'   => $base > $price ? wc_price( $base ) : '',
			'product'     => $product,
			'config'      => $config,
		);
	}

	/**
	 * `pagapress_bumps_for_slot` filter: lets other modules (side cart) render a slot.
	 *
	 * @param string $html Existing HTML.
	 * @param string $slot Slot id.
	 * @param array  $args Unused, for future use.
	 */
	public function filter_for_slot( $html, $slot = '', $args = array() ) {
		$slot = sanitize_key( (string) $slot );
		if ( BumpConfig::BLOCK !== $slot && ! in_array( $slot, BumpConfig::slots(), true ) ) {
			return $html;
		}
		if ( ! Repository::slots_index() ) {
			return $html; // No active bumps at all: skip queries.
		}
		return (string) $html . $this->render_slot( $slot );
	}

	/**
	 * Classic checkout: refresh slots that live outside Woo's order-review fragments.
	 *
	 * @param array $fragments Fragments.
	 */
	public function checkout_fragments( $fragments ) {
		$fragments = is_array( $fragments ) ? $fragments : array();
		// WooCommerce prints the place above the payment methods only when the page loads, not when it redraws them.
		foreach ( array( 'before_customer_details', 'before_payment', 'after_order_review' ) as $slot ) {
			$fragments[ '.pagapress-bump-slot[data-slot="' . $slot . '"]' ] = $this->render_slot( $slot );
		}
		return $fragments;
	}

	/**
	 * Checkout block: render the bump slot after the block. React owns the block DOM, so the markup is also passed to
	 * JS (pagapressFront.modules.bumps.blockHtml), which mounts it into the rendered order summary.
	 *
	 * @param string $content Block HTML.
	 */
	public function render_block_summary( $content ) {
		if ( ! Context::is_checkout_form() ) {
			return $content;
		}
		$html = $this->render_slot( BumpConfig::BLOCK );
		Assets::add_front_data( 'bumps', array( 'blockHtml' => $html ) );
		return $content . '<div class="pagapress-bumps-block-source" hidden>' . $html . '</div>';
	}

	public function enqueue(): void {
		$slots     = Repository::slots_index();
		$page      = Context::page_type();
		$checkout  = 'checkout' === $page && array_diff( $slots, array( BumpConfig::SIDE_CART ) );
		$side_cart = in_array( BumpConfig::SIDE_CART, $slots, true ) && Settings::module_enabled( 'sidecart' );
		if ( ! $checkout && ! $side_cart ) {
			return;
		}
		Assets::style( 'pagapress-bumps', 'css/bumps/bumps.css' );
		Assets::script( 'pagapress-bumps', 'js/bumps/bumps.js' );
		Assets::add_front_data(
			'bumps',
			array(
				'isBlockCheckout' => 'checkout' === $page && Context::is_block_checkout(),
				'onCheckout'      => 'checkout' === $page,
				'blockTargets'    => array_values( (array) apply_filters( 'pagapress_bumps_block_targets', array( '.wp-block-woocommerce-checkout-order-summary-block', '.wc-block-components-checkout-order-summary__content', '.wc-block-checkout__sidebar' ) ) ),
				'i18n'            => array(
					'added'   => __( 'Offer added to your order.', 'paga' ),
					'removed' => __( 'Offer removed from your order.', 'paga' ),
					'error'   => __( 'Sorry, this offer could not be updated.', 'paga' ),
					'refused' => __( 'Sorry, this offer could not be added. It may be sold out.', 'paga' ),
					'choose'  => __( 'Please choose an option first.', 'paga' ),
				),
			)
		);
	}

	/* ------------------------------------------------------------------ */
	/* Tracking + attribution                                               */
	/* ------------------------------------------------------------------ */

	/**
	 * Post-meta counters (used when analytics is absent; analytics may override via `pagapress_bumps_stats`).
	 *
	 * @param string $event Event.
	 * @param array  $props Props.
	 */
	public function on_track( $event, $props ): void {
		$id = isset( $props['bump_id'] ) ? absint( $props['bump_id'] ) : 0;
		if ( ! $id || current_user_can( 'manage_woocommerce' ) ) {
			return; // Staff trying out their own shop would spoil the figures.
		}
		switch ( $event ) {
			case 'bump_view':
				// De-duplicate per visitor session.
				$session = function_exists( 'WC' ) && WC()->session ? WC()->session : null;
				$seen    = $session ? (array) $session->get( 'pagapress_bumps_viewed', array() ) : array();
				if ( in_array( $id, $seen, true ) ) {
					return;
				}
				if ( $session ) {
					$seen[] = $id;
					$session->set( 'pagapress_bumps_viewed', array_slice( $seen, -50 ) );
				}
				Repository::increment( $id, Repository::META_VIEWS );
				break;
			case 'bump_accept':
				Repository::increment( $id, Repository::META_ACCEPTS );
				break;
			case 'bump_remove':
				Repository::increment( $id, Repository::META_REMOVES );
				break;
		}
	}

	/**
	 * Mark the order line (fires for classic and Store API checkouts).
	 *
	 * @param \WC_Order_Item_Product $item   Line item.
	 * @param string                 $key    Cart item key.
	 * @param array                  $values Cart item.
	 */
	public function order_line_item( $item, $key, $values ): void {
		if ( ! empty( $values[ self::CART_KEY ] ) && is_object( $item ) ) {
			$item->add_meta_data( '_pagapress_bump_id', (int) $values[ self::CART_KEY ], true );
		}
	}

	/**
	 * @param int        $order_id Order id.
	 * @param array      $posted   Posted data.
	 * @param \WC_Order  $order    Order.
	 */
	public function order_processed_classic( $order_id, $posted = array(), $order = null ): void {
		$this->attribute_order( $order ? $order : wc_get_order( $order_id ) );
	}

	/**
	 * Store `_pagapress_bumps` = ['ids'=>[], 'items'=>[[bump_id, product_id, qty, revenue]], 'revenue'=>float]. Idempotent;
	 * a second payment attempt with another cart replaces it. The counters follow in sync_counters(), once paid.
	 *
	 * @param \WC_Order|int $order Order.
	 */
	public function attribute_order( $order ): void {
		$order = is_numeric( $order ) ? wc_get_order( (int) $order ) : $order;
		if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
			return;
		}
		$old  = $order->get_meta( '_pagapress_bumps' );
		$data = array(
			'ids'     => array(),
			'items'   => array(),
			'revenue' => 0.0,
		);
		foreach ( $order->get_items() as $item ) {
			$bump_id = (int) $item->get_meta( '_pagapress_bump_id' );
			if ( ! $bump_id ) {
				continue;
			}
			$revenue         = (float) $item->get_total();
			$data['ids'][]   = $bump_id;
			$data['items'][] = array(
				'bump_id'    => $bump_id,
				'product_id' => (int) ( $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id() ),
				'qty'        => (int) $item->get_quantity(),
				'revenue'    => $revenue,
			);
			$data['revenue'] += $revenue;
		}
		$data['ids']     = array_values( array_unique( $data['ids'] ) );
		$data['revenue'] = round( $data['revenue'], wc_get_price_decimals() );
		if ( $data === $old || ( ! $data['ids'] && ! $old ) ) {
			return;
		}
		if ( ! is_array( $order->get_meta( self::COUNTED_META ) ) ) {
			$order->update_meta_data( self::COUNTED_META, self::counted_before( $old ) );
		}
		$order->update_meta_data( '_pagapress_bumps', $data );
		$order->save_meta_data();
		if ( $data['ids'] ) {
			do_action( 'pagapress_bumps_order_attributed', $order, $data );
		}
	}

	/**
	 * What an order recorded before 1.4.2 added to the counters: everything, as soon as it was placed.
	 *
	 * @param mixed $bumps `_pagapress_bumps` meta, empty for a new order.
	 * @return array<int,float>
	 */
	public static function counted_before( $bumps ): array {
		$out = array();
		foreach ( is_array( $bumps ) ? (array) ( $bumps['items'] ?? array() ) : array() as $row ) {
			$id         = (int) ( $row['bump_id'] ?? 0 );
			$out[ $id ] = ( $out[ $id ] ?? 0.0 ) + (float) ( $row['revenue'] ?? 0 );
		}
		return $out;
	}

	public function boot_stats(): void {
		add_action( 'pagapress_order_stats', array( $this, 'sync_counters' ), 10, 2 );
	}

	/**
	 * All-time orders and revenue of each bump: add the order when it is paid, take it off when it fails or is refunded.
	 *
	 * @param \WC_Order $order  Order.
	 * @param bool      $counts Whether it counts.
	 */
	public function sync_counters( $order, $counts ): void {
		$bumps = $order->get_meta( '_pagapress_bumps' );
		if ( ! is_array( $bumps ) ) {
			return;
		}
		$before = $order->get_meta( self::COUNTED_META );
		if ( ! is_array( $before ) ) {
			$before = self::counted_before( $bumps );
		}
		$after  = $counts ? OrderStats::order_bumps( $order ) : array();
		$deltas = Repository::deltas( $before, $after );
		if ( ! $deltas ) {
			return;
		}
		$order->update_meta_data( self::COUNTED_META, $after );
		$order->save_meta_data();
		foreach ( $deltas as $id => $delta ) {
			Repository::increment( $id, Repository::META_ORDERS, (float) $delta[0] );
			Repository::increment( $id, Repository::META_REVENUE, $delta[1] );
		}
	}
}
