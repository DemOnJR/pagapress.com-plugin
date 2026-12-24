<?php
/**
 * Analytics module: persists `pagapress_track` events, server-side order/checkout events, dashboard, GA4 dataLayer.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Analytics;

use PagaPress\Assets;
use PagaPress\Context;
use PagaPress\Events;
use PagaPress\Modules\AbstractModule;
use PagaPress\Admin\ToolStats;
use PagaPress\OrderStats;

defined( 'ABSPATH' ) || exit;

final class Module extends AbstractModule {

	const PURGE_HOOK = 'pagapress_analytics_purge';
	const GROUP      = 'pagapress';

	/** @var Repository|null */
	private $repo;

	public function id(): string {
		return 'analytics';
	}

	public function title(): string {
		return __( 'Reports', 'paga' );
	}

	public function description(): string {
		return __( 'What your checkout sells, from real orders: visits, orders, average order value and what each tool added. Can also send events to Google Tag Manager.', 'paga' );
	}

	public function defaults(): array {
		return array(
			'track_client_events' => true,
			'ga4_datalayer'       => false,
			'retention_days'      => 365,
		);
	}

	public function fields(): array {
		return array(
			array(
				'key'   => 'track_client_events',
				'type'  => 'checkbox',
				'label' => __( 'Count views of checkout steps, offers and the side cart', 'paga' ),
				'help'  => __( 'Kept on your site, without names or addresses.', 'paga' ),
			),
			array(
				'key'   => 'ga4_datalayer',
				'type'  => 'checkbox',
				'label' => __( 'Send checkout and purchase events to Google Tag Manager (GA4)', 'paga' ),
				'help'  => __( 'Leave off if another plugin already sends them, or each sale is counted twice.', 'paga' ),
			),
			array(
				'key'   => 'retention_days',
				'type'  => 'number',
				'label' => __( 'Keep the figures for', 'paga' ),
				'after' => __( 'days', 'paga' ),
				'min'   => 30,
				'max'   => 3650,
				'help'  => __( 'Older ones are deleted every day.', 'paga' ),
			),
		);
	}

	public function tables( string $prefix, string $collate ): array {
		return array( Repository::schema( $prefix, $collate ) );
	}

	public function block_support(): string {
		return 'full';
	}

	private function repo(): Repository {
		if ( null === $this->repo ) {
			$this->repo = new Repository();
		}
		return $this->repo;
	}

	public function boot(): void {
		add_action( 'pagapress_track', array( $this, 'persist' ), 10, 2 );
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'on_classic_order' ), 20, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'on_block_order' ), 20, 1 );
		add_action( 'template_redirect', array( $this, 'track_checkout_view' ), 99 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ), 20 );
		add_action( self::PURGE_HOOK, array( $this, 'purge' ) );
		add_action( 'rest_api_init', array( $this, 'register_rest' ) );
	}

	/** Nightly clean-up while this tool is off (see Jobs). */
	public function clean_up(): void {
		$this->purge();
	}

	public function boot_stats(): void {
		add_action( 'pagapress_order_stats', array( $this, 'sync_order' ), 10, 3 );
	}

	/**
	 * Bring an order's rows in line with the order: paid, failed, refunded, or changed on a second payment attempt.
	 *
	 * @param \WC_Order $order  Order.
	 * @param bool      $counts Whether it counts.
	 * @param float     $net    Value after refunds.
	 */
	public function sync_order( $order, $counts, $net ): void {
		$rows = $this->repo()->order_rows( $order->get_id() );
		if ( ! $rows ) {
			return;
		}
		$plan = Repository::plan( $rows, (bool) $counts, (float) $net, $this->order_bumps( $order ), OrderStats::offer_net( $order ) );
		$other = ToolStats::other_currency( $order ); // Counted, but its amounts are not added to the others.
		foreach ( $plan['update'] as $id => $change ) {
			$this->repo()->update_row( $id, $change[0], $other ? 0.0 : $change[1] );
		}
		foreach ( $plan['insert'] as $row ) {
			$row['value'] = $other ? 0.0 : $row['value'];
			$this->repo()->insert( $row['event'], array_merge( $row, array( 'order_id' => $order->get_id(), 'meta' => array() ) ), $row['created_at'] );
		}
	}

	public function admin_boot(): void {
		add_action( 'pagapress_admin_dashboard', array( $this, 'render_dashboard' ) );
		add_filter( 'pagapress_overview_cards', array( $this, 'overview_cards' ) );
		add_action( 'pagapress_admin_enqueue', array( $this, 'admin_enqueue' ) );
		add_action( 'admin_init', array( $this, 'schedule_purge' ) );
	}

	/* ------------------------------------------------------------------ persistence */

	/**
	 * Persist an event (listener of `pagapress_track`).
	 *
	 * @param string $event Event name.
	 * @param array  $props Props.
	 */
	public function persist( $event, $props = array() ): void {
		$event = (string) $event;
		if ( ! EventSanitizer::is_valid_event( $event ) ) {
			return;
		}
		// The owner and staff looking at their own shop would spoil the figures. Their orders still count.
		if ( EventSanitizer::is_browsing_event( $event ) && current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$props = is_array( $props ) ? $props : array();
		/**
		 * Filter event props before they are normalised and stored. Return false to skip storing.
		 *
		 * @param array|false $props Props.
		 * @param string      $event Event name.
		 */
		$props = apply_filters( 'pagapress_analytics_event_props', $props, $event );
		if ( false === $props ) {
			return;
		}
		$row = EventSanitizer::normalize( (array) $props );
		if ( $row['value'] && ToolStats::other_currency( $row['order_id'] ? wc_get_order( $row['order_id'] ) : null ) ) {
			$row['value'] = 0.0; // Dollars are not euros: the event counts, its amount does not.
		}
		if ( '' !== $row['session'] ) {
			// Privacy: never store the raw Woo session/customer id.
			$row['session'] = substr( wp_hash( 'pagapress_session|' . $row['session'] ), 0, 32 );
		}

		$repo = $this->repo();
		if ( EventSanitizer::is_view_event( $event ) ) {
			if ( '' === $row['session'] ) {
				return; // Views without a session are bots / cookie-less requests.
			}
			$since = \PagaPress\Admin\ToolStats::range( 1, time(), wp_timezone() )['from'];
			if ( $repo->view_exists( $event, $row['session'], $row['object_id'], EventSanitizer::view_discriminator( $row['meta'] ), $since ) ) {
				return;
			}
		}
		$unique = (array) apply_filters( 'pagapress_analytics_order_unique_events', Repository::ORDER_UNIQUE );
		if ( $row['order_id'] > 0 && in_array( $event, $unique, true ) && $repo->order_event_exists( $event, $row['order_id'], $row['object_id'] ) ) {
			return;
		}
		if ( $repo->insert( $event, $row, current_time( 'mysql', true ) ) ) {
			if ( $row['order_id'] > 0 && in_array( $event, Repository::ORDER_MONEY, true ) ) {
				$order = wc_get_order( $row['order_id'] );
				if ( $order instanceof \WC_Order ) {
					$this->sync_order( $order, OrderStats::order_counts( $order ), OrderStats::order_net( $order ) );
				}
			}
			do_action( 'pagapress_analytics_event_stored', $event, $row );
		}
	}

	/** Server-side checkout_view (once per session per day, de-duplicated in persist()). */
	public function track_checkout_view(): void {
		if ( is_admin() || wp_doing_ajax() || 'checkout' !== Context::page_type() ) {
			return;
		}
		$method  = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : 'get';
		$purpose = isset( $_SERVER['HTTP_SEC_PURPOSE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_SEC_PURPOSE'] ) ) : ( isset( $_SERVER['HTTP_PURPOSE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_PURPOSE'] ) ) : '' );
		if ( 'get' !== $method || false !== stripos( $purpose, 'prefetch' ) ) {
			return;
		}
		if ( ! function_exists( 'WC' ) || ! WC()->cart || WC()->cart->is_empty() ) {
			return;
		}
		Events::track(
			'checkout_view',
			array(
				'block' => Context::is_block_checkout() ? 1 : 0,
				'value' => (float) WC()->cart->get_total( 'edit' ),
			)
		);
	}

	/**
	 * @param int            $order_id Order id.
	 * @param array          $posted   Posted data.
	 * @param \WC_Order|null $order    Order.
	 */
	public function on_classic_order( $order_id, $posted = array(), $order = null ): void {
		$this->record_order( $order instanceof \WC_Order ? $order : wc_get_order( $order_id ) );
	}

	/** @param \WC_Order $order Order. */
	public function on_block_order( $order ): void {
		$this->record_order( $order instanceof \WC_Order ? $order : null );
	}

	/** @param \WC_Order|false|null $order Order. */
	private function record_order( $order ): void {
		if ( ! $order instanceof \WC_Order || $order->get_meta( '_pagapress_analytics_tracked' ) ) {
			return;
		}
		$order->update_meta_data( '_pagapress_analytics_tracked', 1 );
		$order->save_meta_data();

		Events::track(
			'order_placed',
			array(
				'order_id'       => $order->get_id(),
				'value'          => (float) $order->get_total(),
				'payment_method' => $order->get_payment_method(),
				'layout'         => (string) $order->get_meta( '_pagapress_checkout_layout' ),
				'via'            => $order->get_created_via(),
				'recovered'      => $order->get_meta( '_pagapress_recovered_cart' ) ? 1 : 0,
			)
		);

		foreach ( $this->order_bumps( $order ) as $bump_id => $value ) {
			Events::track(
				'bump_revenue',
				array(
					'order_id'  => $order->get_id(),
					'object_id' => (int) $bump_id,
					'value'     => (float) $value,
				)
			);
		}
	}

	/**
	 * Revenue per bump id for an order, from order attribution meta.
	 *
	 * Reads line item meta `_pagapress_bump_id` (preferred: exact line total excl. tax, minus refunds), else the order meta
	 * `_pagapress_bumps` (Bumps shape ['items'=>[[bump_id, revenue]]], a list of ids, or arrays with id/value).
	 *
	 * @param \WC_Order $order Order.
	 * @return array<int,float> bump id => revenue.
	 */
	private function order_bumps( \WC_Order $order ): array {
		$bumps  = OrderStats::order_bumps( $order ); // Excluding tax, the same figures as the Bumps module.
		$marked = false;
		foreach ( $order->get_items() as $item ) {
			$marked = $marked || $item->get_meta( '_pagapress_bump_id' );
		}
		if ( ! $marked ) {
			$meta = $order->get_meta( '_pagapress_bumps' );
			if ( is_array( $meta ) && isset( $meta['items'] ) && is_array( $meta['items'] ) ) {
				$meta = $meta['items']; // Bumps module shape: ['ids'=>[], 'items'=>[[bump_id, product_id, qty, revenue]], 'revenue'].
			}
			foreach ( is_array( $meta ) ? $meta : array() as $key => $entry ) {
				$value = 0.0;
				if ( is_array( $entry ) ) {
					$id    = absint( $entry['bump_id'] ?? ( $entry['id'] ?? $key ) );
					$value = (float) ( $entry['revenue'] ?? ( $entry['value'] ?? ( $entry['total'] ?? 0 ) ) );
				} else {
					$id = absint( $entry );
				}
				if ( $id > 0 ) {
					$bumps[ $id ] = ( $bumps[ $id ] ?? 0.0 ) + $value;
				}
			}
		}
		return (array) apply_filters( 'pagapress_analytics_order_bumps', $bumps, $order );
	}

	/* ------------------------------------------------------------------ front assets / GA4 */

	public function enqueue(): void {
		Assets::add_front_data( 'analytics', array( 'enabled' => (bool) $this->opt( 'track_client_events' ) ) );

		if ( ! $this->opt( 'ga4_datalayer' ) ) {
			return;
		}
		$page = Context::page_type();
		$data = array( 'ga4' => true );
		if ( 'checkout' === $page ) {
			$data['checkout'] = $this->ga4_checkout();
		} elseif ( 'thankyou' === $page ) {
			$purchase = $this->ga4_purchase();
			if ( ! $purchase ) {
				return;
			}
			$data['purchase'] = $purchase;
		} else {
			return;
		}
		Assets::add_front_data( 'analytics', $data );
		Assets::script( 'pagapress-analytics', 'js/analytics/analytics.js' );
	}

	private function product_line( \WC_Product $product, float $unit_price, int $qty ): array {
		$parent_id = $product->get_parent_id() ? $product->get_parent_id() : $product->get_id();
		$terms     = get_the_terms( $parent_id, 'product_cat' );
		return array(
			'id'       => $product->get_id(),
			'sku'      => $product->get_sku(),
			'name'     => $product->get_name(),
			'price'    => $unit_price,
			'qty'      => $qty,
			'category' => is_array( $terms ) && $terms ? $terms[0]->name : '',
			'variant'  => $product->is_type( 'variation' ) ? wc_get_formatted_variation( $product, true, false, false ) : '',
		);
	}

	private function ga4_checkout(): array {
		$lines = array();
		if ( function_exists( 'WC' ) && WC()->cart ) {
			foreach ( WC()->cart->get_cart() as $item ) {
				if ( empty( $item['data'] ) || ! $item['data'] instanceof \WC_Product ) {
					continue;
				}
				$qty     = max( 1, (int) $item['quantity'] );
				$lines[] = $this->product_line( $item['data'], (float) $item['line_subtotal'] / $qty, $qty );
			}
		}
		$coupons = function_exists( 'WC' ) && WC()->cart ? implode( ',', WC()->cart->get_applied_coupons() ) : '';
		$payload = Ga4::event( 'begin_checkout', get_woocommerce_currency(), $lines, array( 'coupon' => $coupons ) );
		return (array) apply_filters( 'pagapress_analytics_ga4_checkout', $payload );
	}

	/** Purchase payload, once per order (guarded by order meta `_pagapress_ga4_purchase`). */
	private function ga4_purchase(): ?array {
		$order_id = absint( get_query_var( 'order-received' ) );
		$key      = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only; the order key itself is the access token, checked with hash_equals() below.
		$order    = $order_id ? wc_get_order( $order_id ) : false;
		if ( ! $order instanceof \WC_Order || ! $key || ! hash_equals( $order->get_order_key(), (string) $key ) ) {
			return null;
		}
		if ( $order->has_status( array( 'failed', 'cancelled', 'refunded' ) ) || $order->get_meta( '_pagapress_ga4_purchase' ) ) {
			return null;
		}
		$lines = array();
		foreach ( $order->get_items() as $item ) {
			/** @var \WC_Order_Item_Product $item */
			$product = $item->get_product();
			if ( ! $product ) {
				continue;
			}
			$qty     = max( 1, (int) $item->get_quantity() );
			$lines[] = $this->product_line( $product, (float) $item->get_subtotal() / $qty, $qty );
		}
		$payload = Ga4::purchase(
			array(
				'id'       => $order->get_order_number(),
				'currency' => $order->get_currency(),
				'total'    => (float) $order->get_total(),
				'tax'      => (float) $order->get_total_tax(),
				'shipping' => (float) $order->get_shipping_total(),
				'coupon'   => implode( ',', $order->get_coupon_codes() ),
				'lines'    => $lines,
			)
		);
		$order->update_meta_data( '_pagapress_ga4_purchase', time() );
		$order->save_meta_data();
		return (array) apply_filters( 'pagapress_analytics_ga4_purchase', $payload, $order );
	}

	/* ------------------------------------------------------------------ admin */

	/**
	 * Overview figures for the last 30 days: what PagaPress added, then conversion.
	 *
	 * @param array $cards Cards so far.
	 */
	public function overview_cards( $cards ): array {
		$kpis  = ( new Report( $this->repo() ) )->summary( 30 )['kpis'] ?? array();
		$value = static function ( string $key ) use ( $kpis ) {
			return $kpis[ $key ]['value'] ?? null;
		};
		$money = static function ( $v ): string {
			return null === $v ? '—' : wp_strip_all_tags( wc_price( (float) $v ) );
		};
		$added = ToolStats::added_last_days( 30 );
		$conv  = $value( 'conversion_rate' );
		$cards = is_array( $cards ) ? $cards : array();
		$cards[] = array( __( 'Added by Paga', 'paga' ), $money( $added ), __( 'Order bumps, after-purchase offers and recovered carts', 'paga' ) );
		$cards[] = array( __( 'Recovered carts', 'paga' ), $money( $value( 'recovered_revenue' ) ), __( 'Paid orders that came back from cart recovery', 'paga' ) );
		$cards[] = array( __( 'Checkout conversion', 'paga' ), null === $conv ? '—' : number_format_i18n( (float) $conv, 2 ) . '%', __( 'Paid orders for every 100 checkout views', 'paga' ) );
		$cards[] = array( __( 'Average order value', 'paga' ), $money( $value( 'aov' ) ), __( 'What a paid order is worth on average', 'paga' ) );
		return $cards;
	}

	public function render_dashboard(): void {
		( new Dashboard( new Report( $this->repo() ) ) )->render();
	}

	public function admin_enqueue( $hook ): void {
		if ( false !== strpos( (string) $hook, 'pagapress-reports' ) ) {
			wp_enqueue_style( 'pagapress-analytics-admin', Assets::url( 'css/analytics/dashboard.css' ), array( 'pagapress-admin' ), Assets::version( 'css/analytics/dashboard.css' ) );
		}
	}

	public function register_rest(): void {
		register_rest_route(
			'pagapress/v1',
			'/analytics/summary',
			array(
				'methods'             => 'GET',
				'permission_callback' => static function () {
					return current_user_can( 'manage_woocommerce' );
				},
				'args'                => array(
					'days' => array(
						'type'              => 'integer',
						'default'           => 30,
						'enum'              => Metrics::RANGES,
						'sanitize_callback' => 'absint',
					),
				),
				'callback'            => function ( \WP_REST_Request $request ) {
					return rest_ensure_response( ( new Report( $this->repo() ) )->summary( (int) $request->get_param( 'days' ) ) );
				},
			)
		);
	}

	/* ------------------------------------------------------------------ retention */

	public function schedule_purge(): void {
		if ( ! function_exists( 'as_has_scheduled_action' ) || PAGAPRESS_VERSION === get_transient( 'pagapress_analytics_purge_checked' ) ) {
			return;
		}
		set_transient( 'pagapress_analytics_purge_checked', PAGAPRESS_VERSION, DAY_IN_SECONDS );
		if ( ! as_has_scheduled_action( self::PURGE_HOOK, array(), self::GROUP ) ) {
			as_schedule_recurring_action( time() + HOUR_IN_SECONDS, DAY_IN_SECONDS, self::PURGE_HOOK, array(), self::GROUP );
		}
	}

	public function purge(): void {
		$days   = max( 30, (int) $this->opt( 'retention_days', 365 ) );
		$before = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		$this->repo()->purge( $before );
	}
}
