<?php
/**
 * Upsells module: thank-you page enhancements + post-purchase offers (linked order → order-pay).
 *
 * Only ADDS output through `woocommerce_before_thankyou` / `woocommerce_thankyou`; the thank-you template
 * and every standard hook stay untouched (classic template and block Order Confirmation alike).
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Upsells;

use PagaPress\Ajax;
use PagaPress\Assets;
use PagaPress\Choices;
use PagaPress\Context;
use PagaPress\Events;
use PagaPress\Modules\AbstractModule;
use PagaPress\Templates;

defined( 'ABSPATH' ) || exit;

final class Module extends AbstractModule {

	/** User meta: the email whose earlier guest orders may be linked once its owner proves they can read it. */
	const UNPROVEN_EMAIL_META = '_pagapress_link_orders_email';

	const META_STATE   = '_pagapress_upsell_offer';
	const META_SESSION = '_pagapress_upsell_session';

	/** @var NextOrderCoupon|null */
	private $next_coupon = null;

	public function id(): string {
		return 'upsells';
	}

	public function title(): string {
		return __( 'Thank-you page & after-purchase offer', 'paga' );
	}

	public function description(): string {
		return __( 'A more useful thank-you page: order progress, what happens next, buy again, an account for guests, your own content, one offer after the purchase and a coupon for the next order.', 'paga' );
	}

	/** Public read access for helper classes. */
	public function option( string $key ) {
		return $this->opt( $key );
	}

	public function next_coupon(): NextOrderCoupon {
		if ( ! $this->next_coupon ) {
			$this->next_coupon = new NextOrderCoupon( $this );
		}
		return $this->next_coupon;
	}

	/** Statuses that may issue the next-order coupon (never cancelled/failed/refunded/pending). */
	private function coupon_status_options(): array {
		$out = array(
			'processing' => __( 'Processing', 'paga' ),
			'completed'  => __( 'Completed', 'paga' ),
			'on-hold'    => __( 'On hold (not yet paid)', 'paga' ),
		);
		if ( function_exists( 'wc_get_order_statuses' ) && did_action( 'init' ) ) {
			foreach ( wc_get_order_statuses() as $key => $label ) {
				$key = NextOrderRules::status( (string) $key );
				if ( ! isset( $out[ $key ] ) && ! in_array( $key, NextOrderRules::NEVER_ISSUE, true ) ) {
					$out[ $key ] = $label;
				}
			}
		}
		return $out;
	}

	public function texts(): array {
		return array( 'next_steps_html' );
	}

	public function defaults(): array {
		return array(
			'timeline'            => true,
			'next_steps'          => true,
			'next_steps_html'     => __( 'Keep your order number handy: you will need it if you contact us about this order.', 'paga' ),
			'customer_note'       => true,
			'buy_again'           => true,
			'account_prompt'      => true,
			'offers'              => true,
			'offer_minutes'       => 15,
			'shipping_mode'       => 'free',
			'shipping_flat'       => 0,
			'cancel_unpaid_hours' => 24,
			'nc_enabled'          => false,
			'nc_type'             => 'percent',
			'nc_amount'           => 10,
			'nc_expiry_days'      => 30,
			'nc_min_spend'        => 0,
			'nc_min_order_total'  => 0,
			'nc_exclude_sale'     => false,
			'nc_individual_use'   => true,
			'nc_statuses'         => array( 'processing', 'completed' ),
			'nc_skip_redeemed'    => true,
			'nc_thankyou'         => true,
			'nc_email'            => true,
			'nc_prefix'           => 'THANKS',
		);
	}

	public function fields(): array {
		$coupon = array( 'key' => 'nc_enabled' );
		$offers = array( 'key' => 'offers' );
		return array(
			array(
				'type'  => 'heading',
				'key'   => 'h_ty',
				'label' => __( 'Thank-you page', 'paga' ),
				'help'  => sprintf(
					/* translators: %s: link */
					__( 'For text shown only after some orders, such as care instructions, use <a href="%s">Thank-you content</a>.', 'paga' ),
					esc_url( admin_url( 'admin.php?page=pagapress-upsells&tab=content' ) )
				),
			),
			array(
				'key'   => 'timeline',
				'type'  => 'checkbox',
				'label' => __( 'Order progress', 'paga' ),
				'help'  => __( 'Shows placed, processing, shipped and delivered.', 'paga' ),
			),
			array(
				'key'   => 'next_steps',
				'type'  => 'checkbox',
				'label' => __( '"What happens next"', 'paga' ),
			),
			array(
				'key'   => 'next_steps_html',
				'type'  => 'html',
				'label' => __( 'Its text', 'paga' ),
				'when'  => array( 'key' => 'next_steps' ),
			),
			array(
				'key'   => 'customer_note',
				'type'  => 'checkbox',
				'label' => __( 'The note the customer wrote', 'paga' ),
			),
			array(
				'key'   => 'buy_again',
				'type'  => 'checkbox',
				'label' => __( '"Buy again" button', 'paga' ),
			),
			array(
				'key'   => 'account_prompt',
				'type'  => 'checkbox',
				'label' => __( 'Let guests create an account', 'paga' ),
				'help'  => __( 'Shown to guests who have no account yet.', 'paga' ),
			),
			array(
				'type'  => 'heading',
				'key'   => 'h_offers',
				'label' => __( 'After-purchase offer', 'paga' ),
				'help'  => sprintf(
					/* translators: %s: link to offers page */
					__( 'One offer on the thank-you page. Accepting it makes a second order that the customer pays. <a href="%s">Manage offers</a>.', 'paga' ),
					esc_url( admin_url( 'admin.php?page=pagapress-upsells' ) )
				),
			),
			array(
				'key'   => 'offers',
				'type'  => 'checkbox',
				'label' => __( 'Show after-purchase offers', 'paga' ),
			),
			array(
				'key'   => 'offer_minutes',
				'type'  => 'number',
				'label' => __( 'The offer lasts', 'paga' ),
				'after' => __( 'minutes', 'paga' ),
				'min'   => 1,
				'max'   => 1440,
				'when'  => $offers,
			),
			array(
				'key'     => 'shipping_mode',
				'type'    => 'select',
				'label'   => __( 'Shipping for the added item', 'paga' ),
				'options' => array(
					'free' => __( 'Free (ships with the first order)', 'paga' ),
					'flat' => __( 'A fixed amount', 'paga' ),
					'none' => __( 'No shipping line', 'paga' ),
				),
				'when'    => $offers,
			),
			array(
				'key'   => 'shipping_flat',
				'type'  => 'number',
				'label' => __( 'Shipping amount', 'paga' ),
				'min'   => 0,
				'step'  => 'any',
				'when'  => array( 'key' => 'shipping_mode', 'value' => 'flat' ),
			),
			array(
				'key'   => 'cancel_unpaid_hours',
				'type'  => 'number',
				'label' => __( 'Cancel it if unpaid after', 'paga' ),
				'after' => __( 'hours', 'paga' ),
				'min'   => 0,
				'max'   => 720,
				'help'  => __( '0 keeps it forever.', 'paga' ),
				'when'  => $offers,
			),
			array(
				'type'  => 'heading',
				'key'   => 'h_nc',
				'label' => __( 'Coupon for the next order', 'paga' ),
				'help'  => __( 'Each customer gets their own single-use code after buying, on the thank-you page and by email.', 'paga' ),
			),
			array(
				'key'   => 'nc_enabled',
				'type'  => 'checkbox',
				'label' => __( 'Give a coupon after each order', 'paga' ),
			),
			array(
				'key'     => 'nc_type',
				'type'    => 'select',
				'label'   => __( 'Discount', 'paga' ),
				'options' => array(
					'percent'       => __( 'Percentage off', 'paga' ),
					'fixed_cart'    => __( 'Amount off', 'paga' ),
					'free_shipping' => __( 'Free shipping', 'paga' ),
				),
				'help'    => __( 'Free shipping needs a shipping method set to "A valid free shipping coupon".', 'paga' ),
				'when'    => $coupon,
			),
			array(
				'key'   => 'nc_amount',
				'type'  => 'number',
				'label' => __( 'How much off', 'paga' ),
				'min'   => 0,
				'step'  => 'any',
				'when'  => array( 'key' => 'nc_type', 'value' => array( 'percent', 'fixed_cart' ) ),
			),
			array(
				'type'  => 'heading',
				'key'   => 'h_nc_more',
				'label' => __( 'More coupon options', 'paga' ),
				'fold'  => true,
			),
			array(
				'key'   => 'nc_expiry_days',
				'type'  => 'number',
				'label' => __( 'Valid for', 'paga' ),
				'after' => __( 'days', 'paga' ),
				'min'   => 0,
				'max'   => 3650,
				'help'  => __( '0 means it never expires.', 'paga' ),
			),
			array(
				'key'   => 'nc_min_spend',
				'type'  => 'number',
				'label' => __( 'The next order must be at least', 'paga' ),
				'min'   => 0,
				'step'  => 'any',
			),
			array(
				'key'   => 'nc_min_order_total',
				'type'  => 'number',
				'label' => __( 'Only after orders of at least', 'paga' ),
				'min'   => 0,
				'step'  => 'any',
				'help'  => __( '0 means after every order.', 'paga' ),
			),
			array(
				'key'   => 'nc_exclude_sale',
				'type'  => 'checkbox',
				'label' => __( 'Not on sale items', 'paga' ),
			),
			array(
				'key'   => 'nc_individual_use',
				'type'  => 'checkbox',
				'label' => __( 'Cannot be combined with other coupons', 'paga' ),
			),
			array(
				'key'     => 'nc_statuses',
				'type'    => 'multiselect',
				'label'   => __( 'Give it when the order becomes', 'paga' ),
				'options' => $this->coupon_status_options(),
			),
			array(
				'key'   => 'nc_skip_redeemed',
				'type'  => 'checkbox',
				'label' => __( 'No new coupon for an order paid with one', 'paga' ),
			),
			array(
				'key'   => 'nc_thankyou',
				'type'  => 'checkbox',
				'label' => __( 'Show it on the thank-you page', 'paga' ),
			),
			array(
				'key'   => 'nc_email',
				'type'  => 'checkbox',
				'label' => __( 'Put it in the order emails', 'paga' ),
				'help'  => __( 'The "Processing order" and "Completed order" emails.', 'paga' ),
			),
			array(
				'key'   => 'nc_prefix',
				'type'  => 'text',
				'label' => __( 'Codes start with', 'paga' ),
				'help'  => __( 'Letters and digits. THANKS gives codes like THANKS-7KQ2M9XP.', 'paga' ),
			),
		);
	}

	public function status(): array {
		$manage = admin_url( 'admin.php?page=pagapress-upsells' );
		$items  = array();
		if ( ! $this->opt( 'offers' ) ) {
			$items[] = array( 'off', __( 'After-purchase offers are switched off.', 'paga' ) );
		} else {
			$offers = Offers::published();
			$usable = count( array_filter( $offers, array( __CLASS__, 'shoppers_can_get' ) ) );
			if ( ! $offers ) {
				$items[] = array( 'off', __( 'No after-purchase offer is published yet.', 'paga' ), $manage, __( 'Open offers', 'paga' ) );
			} elseif ( ! $usable ) {
				$items[] = array( 'warning', __( 'No after-purchase offer can show: its product cannot be offered.', 'paga' ), $manage, __( 'Open offers', 'paga' ) );
			} else {
				/* translators: %d: number of offers */
				$items[] = array( 'on', sprintf( _n( '%d after-purchase offer is ready for the thank-you page of paid orders.', '%d after-purchase offers are ready; each paid order sees the best one that fits.', $usable, 'paga' ), $usable ), $manage, __( 'Open offers', 'paga' ) );
			}
		}
		$coupon = $this->next_coupon()->settings();
		if ( $coupon['enabled'] ) {
			if ( 'free_shipping' !== $coupon['type'] && $coupon['amount'] <= 0 ) {
				$items[] = array( 'warning', __( 'The next-order coupon has no amount, so none is given.', 'paga' ) );
			} elseif ( ! $coupon['statuses'] ) {
				$items[] = array( 'warning', __( 'No order status is chosen for the next-order coupon, so none is given.', 'paga' ) );
			} else {
				$items[] = array( 'on', __( 'A coupon for the next order is given after buying.', 'paga' ) );
			}
		}
		return $items;
	}

	/** A published offer whose product a shopper can buy (staff can also buy drafts, shoppers cannot). */
	public static function shoppers_can_get( array $offer ): bool {
		$product = Offers::product( $offer );
		return $product && 'publish' === $product->get_status();
	}

	public function block_support(): string {
		return 'full';
	}

	public function boot(): void {
		add_action( 'init', array( Offers::class, 'register' ) );

		add_action( 'woocommerce_before_thankyou', array( $this, 'render_offer' ), 20 );
		add_action( 'woocommerce_thankyou', array( $this, 'render_offer_unpaid' ), 20 );
		add_action( 'woocommerce_thankyou', array( $this, 'render_top' ), 5 );
		add_action( 'woocommerce_thankyou', array( $this, 'render_next_coupon' ), 6 );
		add_action( 'woocommerce_thankyou', array( $this, 'render_content_before' ), 7 );
		add_action( 'woocommerce_thankyou', array( $this, 'render_content_after' ), 25 );
		add_action( 'woocommerce_thankyou', array( $this, 'render_bottom' ), 30 );
		$this->next_coupon()->hooks();
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ), 20 );

		add_action( 'woocommerce_checkout_order_processed', array( $this, 'remember_session' ), 20, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'remember_session' ), 20, 1 );

		add_action( 'woocommerce_payment_complete', array( $this, 'on_paid' ) );
		add_action( 'woocommerce_order_status_processing', array( $this, 'on_paid' ) );
		add_action( 'woocommerce_order_status_completed', array( $this, 'on_paid' ) );
		add_action( LinkedOrder::CANCEL_HOOK, array( LinkedOrder::class, 'cancel_unpaid' ) );

		Ajax::front( 'upsell_accept', array( $this, 'ajax_accept' ) );
		Ajax::front( 'upsell_dismiss', array( $this, 'ajax_dismiss' ) );
		Ajax::front( 'upsell_reorder', array( $this, 'ajax_reorder' ) );
		Ajax::front( 'upsell_account', array( $this, 'ajax_account' ) );
		add_action( 'password_reset', array( $this, 'link_past_orders' ) );
	}

	public function admin_boot(): void {
		add_action( 'init', array( Offers::class, 'register' ) );
		OfferAdmin::init();
		ThankYouContent::admin_init();
		add_filter( 'pagapress_overview_alerts', array( $this, 'overview_alerts' ) );
		add_filter( 'pagapress_translatable_texts', array( $this, 'translatable_texts' ) );
	}

	/** The words of the offers and the thank-you content, for WPML and Polylang. */
	public function translatable_texts( $texts ): array {
		return array_merge( (array) $texts, Offers::texts(), ThankYouContent::texts() );
	}

	/** Published offers whose product cannot be offered: they are skipped. */
	public function overview_alerts( $alerts ): array {
		$alerts = (array) $alerts;
		$broken = 0;
		foreach ( Offers::published() as $offer ) {
			if ( ! Offers::product( $offer ) ) {
				++$broken;
			}
		}
		if ( $broken ) {
			/* translators: %d: number of offers */
			$alerts[] = array( 'warning', sprintf( _n( '%d published after-purchase offer has a product that cannot be offered, so it is skipped.', '%d published after-purchase offers have a product that cannot be offered, so they are skipped.', $broken, 'paga' ), $broken ), admin_url( 'admin.php?page=pagapress-upsells' ) );
		}
		return $alerts;
	}

	public function admin_pages(): array {
		return array(
			array(
				'slug'   => 'pagapress-upsells',
				'title'  => __( 'After-purchase offers', 'paga' ),
				'menu_title' => __( 'After-purchase offers', 'paga' ),
				'render' => array( OfferAdmin::class, 'render_list' ),
			),
		);
	}

	/* ------------------------------------------------------------------ access */

	/** Order shown on this thank-you request (key in the URL must match). */
	private function thankyou_order( $order_id ): ?\WC_Order {
		$order = wc_get_order( absint( $order_id ) );
		if ( ! $order instanceof \WC_Order ) {
			return null;
		}
		$key = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only; the order key itself is the access token, checked with hash_equals() below.
		if ( $key && hash_equals( $order->get_order_key(), (string) $key ) ) {
			return $order;
		}
		$uid = get_current_user_id();
		return $uid && $uid === (int) $order->get_customer_id() ? $order : null;
	}

	private function session_hash(): string {
		$session = Context::session_key();
		return '' === $session ? '' : wp_hash( 'pagapress_upsell|' . $session );
	}

	/** Same customer (logged in owner) or same Woo session as the one that placed the order. */
	private function is_same_customer( \WC_Order $order ): bool {
		$customer = (int) $order->get_customer_id();
		if ( $customer ) {
			return get_current_user_id() === $customer;
		}
		$stored = (string) $order->get_meta( self::META_SESSION );
		$hash   = $this->session_hash();
		return '' !== $stored && '' !== $hash && hash_equals( $stored, $hash );
	}

	private function order_eligible( \WC_Order $order ): bool {
		$ok = ( $order->is_paid() || $order->has_status( array( 'processing', 'on-hold' ) ) ) && ! $order->get_meta( '_pagapress_upsell_parent' );
		return (bool) apply_filters( 'pagapress_upsells_order_eligible', $ok, $order );
	}

	/**
	 * @param int            $order_id Order id.
	 * @param array          $posted   Posted data (classic).
	 * @param \WC_Order|null $order    Order.
	 */
	public function remember_session( $order_id, $posted = array(), $order = null ): void {
		$order = $order_id instanceof \WC_Order ? $order_id : ( $order instanceof \WC_Order ? $order : wc_get_order( $order_id ) );
		$hash  = $this->session_hash();
		if ( ! $order instanceof \WC_Order || '' === $hash || $order->get_meta( self::META_SESSION ) ) {
			return;
		}
		$order->update_meta_data( self::META_SESSION, $hash );
		$order->save_meta_data();
	}

	private function form_fields( \WC_Order $order, array $extra = array() ): array {
		return array_merge(
			array(
				'nonce'    => wp_create_nonce( Ajax::NONCE_ACTION ),
				'order_id' => $order->get_id(),
				'key'      => $order->get_order_key(),
			),
			$extra
		);
	}

	/* ------------------------------------------------------------------ front rendering */

	public function enqueue(): void {
		if ( 'thankyou' !== Context::page_type() ) {
			return;
		}
		Assets::style( 'pagapress-upsells', 'css/upsells/upsells.css' );
		Assets::script( 'pagapress-upsells', 'js/upsells/upsells.js' );
		Assets::add_front_data(
			'upsells',
			array(
				'i18n' => array(
					'expired'   => __( 'This offer has expired.', 'paga' ),
					'dismissed' => __( 'Offer dismissed.', 'paga' ),
					'redirect'  => __( 'Taking you to the payment page…', 'paga' ),
					'minute'    => __( 'One minute left on this offer.', 'paga' ),
					'copied'    => __( 'Copied', 'paga' ),
					'copyFailed' => __( 'Could not copy automatically. The code is selected; press Ctrl+C or Cmd+C to copy it.', 'paga' ),
				),
			)
		);
	}

	/**
	 * On top of the page for a paid order. An order still waiting for money (bank transfer, cheque) gets it below
	 * WooCommerce's order details, so the payment instructions are read first.
	 */
	public function render_offer( $order_id ): void {
		$this->offer_for( $order_id, false );
	}

	public function render_offer_unpaid( $order_id ): void {
		$this->offer_for( $order_id, true );
	}

	private function offer_for( $order_id, bool $unpaid ): void {
		$order = $this->thankyou_order( $order_id );
		// A failed or cancelled order shows WooCommerce's "please try again": nothing is offered next to it.
		if ( ! $order || $unpaid !== $order->has_status( 'on-hold' ) || $order->has_status( array( 'failed', 'cancelled', 'refunded' ) ) || ! $this->order_eligible( $order ) || ! $this->is_same_customer( $order ) ) {
			return;
		}
		// An accepted offer that is not paid yet takes the offer's place, also when offers were switched off since.
		$child = $this->unpaid_child( $order );
		if ( $child ) {
			$names = array();
			foreach ( $child->get_items() as $item ) {
				$names[] = $item->get_name();
			}
			Templates::render(
				'upsells/offer-unpaid',
				array(
					'names'      => $names,
					'total_html' => $child->get_formatted_order_total(),
					'pay_url'    => $child->get_checkout_payment_url(),
					'order'      => $order,
					'child'      => $child,
				)
			);
			return;
		}
		if ( ! $this->opt( 'offers' ) ) {
			return;
		}
		$now   = time();
		$state = $order->get_meta( self::META_STATE );
		$st    = Rules::offer_state( $state, $now );
		if ( 'none' === $st ) {
			$offers = array_values(
				array_filter(
					(array) apply_filters( 'pagapress_upsells_offers', Offers::published(), $order ),
					static function ( $o ) {
						return is_array( $o ) && null !== Offers::product( $o );
					}
				)
			);
			$ctx    = (array) apply_filters( 'pagapress_upsells_order_context', Offers::context( $order ), $order );
			$offer  = apply_filters( 'pagapress_upsells_selected_offer', Rules::select( $offers, $ctx ), $order, $ctx );
			if ( ! is_array( $offer ) || empty( $offer['id'] ) ) {
				return;
			}
			$state = Rules::new_state( (int) $offer['id'], $now, (int) $this->opt( 'offer_minutes', 15 ) );
			$order->update_meta_data( self::META_STATE, $state );
			$order->save_meta_data();
			Events::track(
				'upsell_view',
				array(
					'order_id'  => $order->get_id(),
					'object_id' => (int) $offer['id'],
				)
			);
		} elseif ( 'active' === $st ) {
			$offer = Offers::get( (int) $state['id'] );
		} else {
			return;
		}
		if ( ! $offer || 'publish' !== ( $offer['status'] ?? 'publish' ) ) {
			return;
		}
		$product = Offers::product( $offer );
		if ( ! $product ) {
			return;
		}
		$show    = static function ( $option ) use ( $offer ) {
			return (float) wc_get_price_to_display( $option, array( 'price' => Offers::price( $offer, $option ) ) );
		};
		$choice  = Choices::field( $product, '', $show, 'pagapress-upsell-choice' );
		$priced  = $choice ? $choice['low'] : $product;
		$display = $show( $priced );
		$regular = wc_get_price_to_display( $priced );

		$note = '';
		if ( $product->needs_shipping() ) {
			$mode = (string) $this->opt( 'shipping_mode' );
			if ( 'free' === $mode ) {
				$note = __( 'Free shipping: it ships together with your order.', 'paga' );
			} elseif ( 'flat' === $mode && (float) $this->opt( 'shipping_flat' ) > 0 ) {
				/* translators: %s: shipping amount */
				$note = sprintf( __( 'Plus %s shipping.', 'paga' ), wp_strip_all_tags( wc_price( self::shipping_to_display( (float) $this->opt( 'shipping_flat' ) ) ) ) );
			}
		}

		Templates::render(
			'upsells/offer',
			array(
				'offer'         => Offers::translated( $offer ),
				'product'       => $product,
				'choice'        => $choice,
				'price_html'    => $choice && $choice['varies'] ? esc_html_x( 'From', 'before the lowest price', 'paga' ) . ' ' . wc_price( $display ) : wc_price( $display ),
				'regular_html'  => $display < $regular ? wc_price( $regular ) : '',
				'shipping_note' => $note,
				'seconds'       => max( 0, (int) $state['expires'] - $now ),
				'accept_url'    => Ajax::url( 'upsell_accept' ),
				'dismiss_url'   => Ajax::url( 'upsell_dismiss' ),
				'fields'        => $this->form_fields( $order, array( 'offer_id' => (int) $offer['id'] ) ),
				'order'         => $order,
			)
		);
	}

	/** The amount with its tax, in a shop that shows prices with tax: the customer pays that. */
	private static function shipping_to_display( float $amount ): float {
		return wc_tax_enabled() && 'incl' === get_option( 'woocommerce_tax_display_shop' ) ? $amount + (float) array_sum( \WC_Tax::calc_shipping_tax( $amount, \WC_Tax::get_shipping_tax_rates() ) ) : $amount;
	}

	/** The order of an accepted offer that still waits for its payment (pending or failed), if any. */
	private function unpaid_child( \WC_Order $order ): ?\WC_Order {
		$id    = absint( $order->get_meta( '_pagapress_upsell_child' ) );
		$child = $id ? wc_get_order( $id ) : null;
		if ( ! $child instanceof \WC_Order || (int) $child->get_meta( '_pagapress_upsell_parent' ) !== (int) $order->get_id() ) {
			return null;
		}
		return $child->needs_payment() ? $child : null;
	}

	public function render_top( $order_id ): void {
		$order = $this->thankyou_order( $order_id );
		if ( ! $order ) {
			return;
		}
		if ( $this->opt( 'timeline' ) ) {
			$map    = (array) apply_filters( 'pagapress_upsells_timeline_status_map', Rules::default_status_map(), $order );
			$stages = Rules::timeline( $order->get_status(), $order->needs_shipping_address() || $this->order_needs_shipping( $order ), $map );
			if ( $stages ) {
				$labels = (array) apply_filters(
					'pagapress_upsells_timeline_labels',
					array(
						'placed'     => __( 'Order placed', 'paga' ),
						'processing' => __( 'Processing', 'paga' ),
						'shipped'    => __( 'Shipped', 'paga' ),
						'delivered'  => __( 'Delivered', 'paga' ),
						'completed'  => __( 'Completed', 'paga' ),
					),
					$order
				);
				foreach ( $stages as $i => $stage ) {
					$stages[ $i ]['label'] = $labels[ $stage['key'] ] ?? $stage['key'];
				}
				Templates::render(
					'upsells/timeline',
					array(
						'stages' => $stages,
						'order'  => $order,
					)
				);
			}
		}
		if ( $this->opt( 'next_steps' ) && ! $order->has_status( array( 'failed', 'cancelled', 'refunded' ) ) ) {
			$html = (string) apply_filters( 'pagapress_upsells_next_steps_html', $this->text( 'next_steps_html' ), $order );
			if ( '' !== trim( wp_strip_all_tags( $html ) ) ) {
				Templates::render(
					'upsells/next-steps',
					array(
						'html'  => wp_kses_post( $html ),
						'order' => $order,
					)
				);
			}
		}
		if ( $this->opt( 'customer_note' ) && '' !== trim( (string) $order->get_customer_note() ) ) {
			Templates::render(
				'upsells/customer-note',
				array(
					'note'  => (string) $order->get_customer_note(),
					'order' => $order,
				)
			);
		}
	}

	public function render_next_coupon( $order_id ): void {
		if ( ! $this->opt( 'nc_thankyou' ) ) {
			return;
		}
		$order = $this->thankyou_order( $order_id );
		if ( $order ) {
			$this->next_coupon()->render_thankyou( $order );
		}
	}

	public function render_content_before( $order_id ): void {
		$order = $this->thankyou_order( $order_id );
		if ( $order ) {
			ThankYouContent::render( $order, 'before' );
		}
	}

	public function render_content_after( $order_id ): void {
		$order = $this->thankyou_order( $order_id );
		if ( $order ) {
			ThankYouContent::render( $order, 'after' );
		}
	}

	private function order_needs_shipping( \WC_Order $order ): bool {
		foreach ( $order->get_items() as $item ) {
			$product = $item->get_product();
			if ( $product && $product->needs_shipping() ) {
				return true;
			}
		}
		return false;
	}

	public function render_bottom( $order_id ): void {
		$order = $this->thankyou_order( $order_id );
		if ( ! $order || $order->has_status( array( 'failed', 'cancelled' ) ) ) {
			return;
		}
		if ( $this->opt( 'buy_again' ) && $order->get_item_count() > 0 ) {
			Templates::render(
				'upsells/buy-again',
				array(
					'action' => Ajax::url( 'upsell_reorder' ),
					'fields' => $this->form_fields( $order ),
					'order'  => $order,
				)
			);
		}
		if ( $this->can_offer_account( $order ) ) {
			Templates::render(
				'upsells/account-prompt',
				array(
					'action'        => Ajax::url( 'upsell_account' ),
					'fields'        => $this->form_fields( $order ),
					'email'         => $order->get_billing_email(),
					'need_password' => 'yes' !== get_option( 'woocommerce_registration_generate_password', 'yes' ),
					'order'         => $order,
				)
			);
		}
	}

	private function can_offer_account( \WC_Order $order ): bool {
		$email = $order->get_billing_email();
		$ok    = $this->opt( 'account_prompt' )
			&& ! is_user_logged_in()
			&& 0 === (int) $order->get_customer_id()
			&& 'yes' === get_option( 'woocommerce_enable_guest_checkout', 'yes' )
			&& is_email( $email )
			&& ! email_exists( $email )
			&& $this->is_same_customer( $order );
		return (bool) apply_filters( 'pagapress_upsells_show_account_prompt', $ok, $order );
	}

	/* ------------------------------------------------------------------ endpoints */

	private function is_js(): bool {
		return ! empty( $_POST['pagapress_js'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified by caller.
	}

	/** @return \WC_Order|null */
	private function request_order() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Ajax::verify() is called first by every handler.
		$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		$key      = isset( $_POST['key'] ) ? sanitize_text_field( wp_unslash( $_POST['key'] ) ) : '';
		// phpcs:enable
		$order = $order_id ? wc_get_order( $order_id ) : false;
		if ( ! $order instanceof \WC_Order || ! $key || ! hash_equals( $order->get_order_key(), (string) $key ) ) {
			return null;
		}
		return $order;
	}

	/** @param \WC_Order|null $order Order to return to. */
	private function fail( string $message, $order = null, int $status = 400 ): void {
		if ( $this->is_js() ) {
			wp_send_json_error( array( 'message' => $message ), $status );
		}
		wc_add_notice( $message, 'error' );
		wp_safe_redirect( $order instanceof \WC_Order ? $order->get_checkout_order_received_url() : wc_get_page_permalink( 'shop' ) );
		exit;
	}

	private function succeed( array $data, string $redirect ): void {
		if ( $this->is_js() ) {
			$data['redirect'] = $redirect;
			wp_send_json_success( $data );
		}
		if ( ! empty( $data['message'] ) ) {
			wc_add_notice( $data['message'], 'success' );
		}
		wp_safe_redirect( $redirect );
		exit;
	}

	public function ajax_accept(): void {
		Ajax::verify();
		$order    = $this->request_order();
		$offer_id = isset( $_POST['offer_id'] ) ? absint( $_POST['offer_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! $order || ! $this->is_same_customer( $order ) ) {
			$this->fail( __( 'Sorry, we could not verify this order. Please contact us to add the item.', 'paga' ), $order, 403 );
			return;
		}
		// Accepted before (a page kept in a cache, the back button): back to the payment, not "expired".
		$child = $this->order_eligible( $order ) ? $this->unpaid_child( $order ) : null;
		if ( $child ) {
			$this->succeed( array( 'order_id' => $child->get_id() ), $child->get_checkout_payment_url() );
			return;
		}
		$state = $order->get_meta( self::META_STATE );
		if ( ! $this->order_eligible( $order ) || 'active' !== Rules::offer_state( $state, time(), 60 ) || (int) $state['id'] !== $offer_id ) {
			$this->fail( __( 'Sorry, this offer has expired.', 'paga' ), $order );
			return;
		}
		$offer = Offers::get( $offer_id );
		if ( ! $offer || 'publish' !== $offer['status'] ) {
			$this->fail( __( 'Sorry, this offer is no longer available.', 'paga' ), $order );
			return;
		}
		$offer['choice'] = isset( $_POST['choice'] ) ? sanitize_text_field( wp_unslash( $_POST['choice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified above.

		$lock = 'pagapress_upsell_lock_' . $order->get_id();
		if ( get_transient( $lock ) ) {
			$this->fail( __( 'Your order is already being processed.', 'paga' ), $order, 409 );
			return;
		}
		set_transient( $lock, 1, 60 );

		$state['status'] = 'accepted';
		$order->update_meta_data( self::META_STATE, $state );
		$order->save_meta_data();

		/**
		 * Accept handler. Default: LinkedOrder (new linked order → order-pay page, any gateway).
		 * Return a callable( WC_Order $parent, array $offer ): array{order_id:int,redirect:string}|WP_Error.
		 * Gateway-specific handlers may charge a saved token directly; they must set order meta
		 * `_pagapress_upsell_parent` on the new order so revenue is attributed when it is paid.
		 */
		$handler = apply_filters( 'pagapress_upsells_accept_handler', new LinkedOrder(), $order, $offer );
		$result  = is_callable( $handler ) ? call_user_func( $handler, $order, $offer ) : new \WP_Error( 'pagapress_upsell_handler', __( 'Sorry, this offer could not be added.', 'paga' ) );

		if ( is_wp_error( $result ) || empty( $result['redirect'] ) ) {
			$state['status'] = 'shown';
			$order->update_meta_data( self::META_STATE, $state );
			$order->save_meta_data();
			delete_transient( $lock );
			$this->fail( is_wp_error( $result ) ? $result->get_error_message() : __( 'Sorry, this offer could not be added.', 'paga' ), $order );
			return;
		}

		$child = ! empty( $result['order_id'] ) ? wc_get_order( (int) $result['order_id'] ) : null;
		Events::track(
			'upsell_accept',
			array(
				'order_id'     => $child ? $child->get_id() : 0,
				'object_id'    => $offer_id,
				'value'        => $child ? (float) $child->get_total() : 0,
				'parent_order' => $order->get_id(),
			)
		);
		do_action( 'pagapress_upsells_accepted', $result, $order, $offer );
		delete_transient( $lock );
		$this->succeed( array( 'order_id' => (int) ( $result['order_id'] ?? 0 ) ), (string) $result['redirect'] );
	}

	public function ajax_dismiss(): void {
		Ajax::verify();
		$order = $this->request_order();
		if ( ! $order || ! $this->is_same_customer( $order ) ) {
			$this->fail( __( 'Sorry, we could not verify this order.', 'paga' ), $order, 403 );
			return;
		}
		$state = $order->get_meta( self::META_STATE );
		if ( is_array( $state ) && 'active' === Rules::offer_state( $state, time() ) ) {
			$state['status'] = 'dismissed';
			$order->update_meta_data( self::META_STATE, $state );
			$order->save_meta_data();
			do_action( 'pagapress_upsells_dismissed', (int) $state['id'], $order );
		}
		$this->succeed( array(), $order->get_checkout_order_received_url() );
	}

	/** A free gift of a promotion or a cart goal. Older orders have no mark on the goal's gift, only its price of 0. */
	private static function was_gift( \WC_Order_Item_Product $item, $product ): bool {
		return $item->get_meta( '_pagapress_promo_gift' ) || $item->get_meta( '_pagapress_cart_gift' )
			|| ( $product && (float) $product->get_price() > 0 && 0.0 === (float) $item->get_subtotal() );
	}

	public function ajax_reorder(): void {
		Ajax::verify();
		$order = $this->request_order();
		if ( ! $order || ! function_exists( 'WC' ) || ! WC()->cart ) {
			$this->fail( __( 'Sorry, we could not verify this order.', 'paga' ), $order, 403 );
			return;
		}
		$added   = 0;
		$skipped = array();
		foreach ( $order->get_items() as $item ) {
			/** @var \WC_Order_Item_Product $item */
			$product = $item->get_product();
			if ( self::was_gift( $item, $product ) ) {
				continue; // It was free. Whoever still qualifies gets it again by itself.
			}
			if ( ! $product || ! $product->is_purchasable() || ! $product->is_in_stock() || ! apply_filters( 'pagapress_upsells_reorder_item', true, $item, $order ) ) {
				$skipped[] = $item->get_name();
				continue;
			}
			$variation_id = (int) $item->get_variation_id();
			$variations   = array();
			if ( $variation_id ) {
				foreach ( wc_get_product_variation_attributes( $variation_id ) as $attr => $value ) {
					if ( '' === $value ) {
						$value = (string) $item->get_meta( substr( $attr, 10 ) ); // Strip "attribute_".
					}
					$variations[ $attr ] = $value;
				}
			}
			// Woo's own filter, so plugins that restore custom cart item data on "order again" keep working.
			$cart_item_data = (array) apply_filters( 'woocommerce_order_again_cart_item_data', array(), $item, $order ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook, applied for compatibility.
			$key            = WC()->cart->add_to_cart( (int) $item->get_product_id(), max( 1, (int) $item->get_quantity() ), $variation_id, $variations, $cart_item_data );
			if ( $key ) {
				++$added;
			} else {
				$skipped[] = $item->get_name();
			}
		}
		if ( ! $added ) {
			$this->fail( __( 'Sorry, none of these items can be bought again right now.', 'paga' ), $order );
			return;
		}
		if ( $skipped && ! $this->is_js() ) {
			/* translators: %s: product names */
			wc_add_notice( sprintf( __( 'Some items are no longer available: %s', 'paga' ), implode( ', ', $skipped ) ), 'notice' );
		}
		do_action( 'pagapress_upsells_reordered', $order, $added, $skipped );
		$this->succeed(
			array(
				'added'   => $added,
				'skipped' => $skipped,
				'message' => __( 'The items were added to your cart.', 'paga' ),
			),
			(string) apply_filters( 'pagapress_upsells_reorder_redirect', wc_get_cart_url(), $order )
		);
	}

	public function ajax_account(): void {
		Ajax::verify();
		$order = $this->request_order();
		if ( ! $order || ! $this->can_offer_account( $order ) ) {
			$this->fail( __( 'An account cannot be created for this order.', 'paga' ), $order, 403 );
			return;
		}
		$generate = 'yes' === get_option( 'woocommerce_registration_generate_password', 'yes' );
		$password = '';
		if ( ! $generate ) {
			$password = isset( $_POST['password'] ) ? (string) wp_unslash( $_POST['password'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- passwords are not sanitized (WooCommerce does the same).
			if ( strlen( $password ) < 8 ) {
				$this->fail( __( 'Please choose a password of at least 8 characters.', 'paga' ), $order );
				return;
			}
		}
		$email = $order->get_billing_email();
		$args  = array(
			'first_name' => $order->get_billing_first_name(),
			'last_name'  => $order->get_billing_last_name(),
			'source'     => 'pagapress-thankyou',
		);
		$username = 'yes' === get_option( 'woocommerce_registration_generate_username', 'yes' ) ? '' : wc_create_new_customer_username( $email, $args );
		$user_id  = wc_create_new_customer( $email, $username, $password, $args );
		if ( is_wp_error( $user_id ) ) {
			$this->fail( wp_strip_all_tags( $user_id->get_error_message() ), $order );
			return;
		}

		// Only this order is linked now. Anyone can type someone else's email at checkout, so earlier guest orders
		// with it stay hidden until the owner sets a password through the emailed link (see link_past_orders()).
		$order->set_customer_id( $user_id );
		$order->save();
		update_user_meta( $user_id, self::UNPROVEN_EMAIL_META, strtolower( $email ) );

		$customer = new \WC_Customer( $user_id );
		foreach ( array( 'billing', 'shipping' ) as $type ) {
			foreach ( $order->get_address( $type ) as $field => $value ) {
				$setter = 'set_' . $type . '_' . $field;
				if ( is_callable( array( $customer, $setter ) ) && '' !== (string) $value ) {
					$customer->{$setter}( $value );
				}
			}
		}
		$customer->save();
		wc_set_customer_auth_cookie( $user_id );
		/* translators: %s: order number */
		$order->add_order_note( sprintf( __( 'Customer created an account from the thank-you page (order #%s linked).', 'paga' ), $order->get_order_number() ) );
		do_action( 'pagapress_upsells_account_created', $user_id, $order );

		$this->succeed(
			array(
				'message' => $generate ? __( 'Your account is ready. We emailed you a link to set your password.', 'paga' ) : __( 'Your account is ready and you are now logged in.', 'paga' ),
				'account' => wc_get_page_permalink( 'myaccount' ),
			),
			$order->get_checkout_order_received_url()
		);
	}

	/**
	 * A password set through an emailed reset link proves the customer owns the address: link its earlier guest orders.
	 *
	 * @param \WP_User $user User.
	 */
	public function link_past_orders( $user ): void {
		if ( ! is_object( $user ) || empty( $user->ID ) ) {
			return;
		}
		$email = (string) get_user_meta( $user->ID, self::UNPROVEN_EMAIL_META, true );
		if ( '' === $email ) {
			return;
		}
		delete_user_meta( $user->ID, self::UNPROVEN_EMAIL_META );
		if ( strtolower( (string) $user->user_email ) === $email && function_exists( 'wc_update_new_customer_past_orders' ) ) {
			wc_update_new_customer_past_orders( $user->ID );
		}
	}

	/* ------------------------------------------------------------------ revenue attribution */

	/** Record upsell revenue once when a linked order is paid. */
	public function on_paid( $order_id ): void {
		$order = wc_get_order( absint( $order_id ) );
		if ( ! $order instanceof \WC_Order || ! $order->get_meta( '_pagapress_upsell_parent' ) || $order->get_meta( '_pagapress_upsell_revenue_tracked' ) ) {
			return;
		}
		if ( ! $order->is_paid() ) {
			return;
		}
		$order->update_meta_data( '_pagapress_upsell_revenue_tracked', time() );
		$order->save_meta_data();
		Events::track(
			'upsell_revenue',
			array(
				'order_id'     => $order->get_id(),
				'object_id'    => (int) $order->get_meta( '_pagapress_upsell_offer_id' ),
				'value'        => \PagaPress\OrderStats::offer_net( $order ),
				'parent_order' => (int) $order->get_meta( '_pagapress_upsell_parent' ),
			)
		);
		$parent = wc_get_order( (int) $order->get_meta( '_pagapress_upsell_parent' ) );
		if ( $parent ) {
			/* translators: %s: linked order number */
			$parent->add_order_note( sprintf( __( 'The after-purchase offer order #%s was paid.', 'paga' ), $order->get_order_number() ) );
		}
		do_action( 'pagapress_upsells_revenue', $order );
	}
}
