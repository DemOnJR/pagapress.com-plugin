<?php
/**
 * Order persistence + analytics (HPOS-safe, CRUD only).
 *
 * - Line items: `_pagapress_orig_price`, `_pagapress_rule_ids`, `_pagapress_line_saving` (display tax mode), gifts `_pagapress_promo_gift`.
 * - Order meta `_pagapress_promotions`: savings summary + applied rules + compact trace.
 * - Once per order (server-side): `promo_applied` events (one per rule, value = discount). Usage rows follow once the order is paid.
 * - Admin order screen: "Promotions" meta box.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Promotions;

use PagaPress\Events;

defined( 'ABSPATH' ) || exit;

final class Orders {

	const META    = '_pagapress_promotions';
	const TRACKED = '_pagapress_promotions_tracked';

	/** @var Module */
	private $module;

	public function __construct( Module $module ) {
		$this->module = $module;
	}

	public function hooks(): void {
		add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'line_item' ), 30, 4 );
		add_action( 'woocommerce_checkout_create_order', array( $this, 'order_meta' ), 30, 1 );
		add_action( 'woocommerce_store_api_checkout_update_order_meta', array( $this, 'order_meta' ), 30, 1 );
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'processed' ), 30, 1 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'processed' ), 30, 1 );
	}

	/**
	 * Usage rows exist only while the order counts (Module::boot_stats()).
	 *
	 * @param \WC_Order $order  Order.
	 * @param bool      $counts Whether it counts.
	 * @param float     $net    Value after refunds.
	 */
	public static function sync_usage( $order, $counts, $net ): void {
		$meta = $order->get_meta( self::META );
		if ( ! is_array( $meta ) || empty( $meta['rules'] ) || ! $order->get_meta( self::TRACKED ) ) {
			return;
		}
		if ( ! $counts ) {
			Repository::forget_order( $order->get_id() );
			return;
		}
		$amounts = array();
		foreach ( (array) $meta['rules'] as $id => $r ) {
			$amounts[ (int) $id ] = (float) $r['amount'];
		}
		$created = $order->get_date_created();
		Repository::record_usage( $order->get_id(), $amounts, (float) $net, $order->get_currency(), $created ? $created->getTimestamp() : time() );
	}

	public function admin_hooks(): void {
		add_action( 'add_meta_boxes', array( $this, 'meta_box' ), 30 );
	}

	private function state(): array {
		$s = function_exists( 'WC' ) && WC()->session ? WC()->session->get( CartBridge::S_STATE ) : null;
		return is_array( $s ) ? $s : array();
	}

	/**
	 * @param \WC_Order_Item_Product $item   Item.
	 * @param string                 $key    Cart item key.
	 * @param array                  $values Cart item.
	 * @param \WC_Order              $order  Order.
	 */
	public function line_item( $item, $key, $values = array(), $order = null ): void {
		if ( ! $item instanceof \WC_Order_Item_Product || ! is_array( $values ) ) {
			return;
		}
		try {
			$line = $this->state()['lines'][ $key ] ?? null;
			if ( ! empty( $values[ CartBridge::GIFT_KEY ] ) ) {
				$item->add_meta_data( '_pagapress_promo_gift', (int) $values[ CartBridge::GIFT_KEY ], true );
			}
			if ( $line && (float) $line['saving'] > 0 ) {
				$item->add_meta_data( '_pagapress_orig_price', (float) ( $values[ CartBridge::ORIG_KEY ] ?? 0 ), true );
				$item->add_meta_data( '_pagapress_rule_ids', array_map( 'intval', (array) $line['rules'] ), true );
				$item->add_meta_data( '_pagapress_line_saving', (float) $line['saving'], true );
			}
		} catch ( \Throwable $e ) {
			Module::log( 'Line item meta failed: ' . $e->getMessage(), 'error' );
		}
	}

	/** @param \WC_Order $order Order (not saved yet on classic; saved by Store API after this). */
	public function order_meta( $order ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		try {
			$s = $this->state();
			if ( empty( $s['applied'] ) && empty( $s['codes'] ) && (float) ( $s['total'] ?? 0 ) <= 0 ) {
				if ( $order->get_meta( self::META ) ) {
					// A second try at paying, now without the promotion.
					$order->delete_meta_data( self::META );
					if ( $order->get_id() && doing_action( 'woocommerce_store_api_checkout_update_order_meta' ) ) {
						$order->save_meta_data();
					}
				}
				return;
			}
			$rules = array();
			foreach ( (array) $s['applied'] as $id => $a ) {
				$rules[ (int) $id ] = array(
					'name'   => (string) $a['name'],
					'label'  => (string) $a['label'],
					'phase'  => (string) $a['phase'],
					'type'   => (string) $a['type'],
					'amount' => (float) $a['amount'],
				);
			}
			// Coupon-phase rules: the real coupon discount (display tax mode) beats the engine estimate.
			$virtual = array();
			foreach ( (array) ( $s['codes'] ?? array() ) as $code => $c ) {
				if ( (int) $c['rule'] && isset( $rules[ (int) $c['rule'] ] ) ) {
					$rules[ (int) $c['rule'] ]['amount'] = (float) $c['amount'];
				} elseif ( ! (int) $c['rule'] ) {
					$virtual[ (string) $code ] = array(
						'label'  => (string) $c['label'],
						'amount' => (float) $c['amount'],
					);
				}
			}
			$meta = array(
				'v'        => 1,
				'saved'    => (float) ( $s['total'] ?? 0 ),
				'items'    => (float) ( $s['items'] ?? 0 ),
				'coupons'  => (float) ( $s['coupons'] ?? 0 ),
				'shipping' => (float) ( $s['shipping'] ?? 0 ),
				'sale'     => (float) ( $s['sale'] ?? 0 ),
				'rules'    => $rules,
				'virtual'  => $virtual,
				'links'    => WC()->session ? array_values( (array) WC()->session->get( CartBridge::S_CODES, array() ) ) : array(),
				'trace'    => array_slice( (array) ( $s['trace'] ?? array() ), 0, 50 ),
				'currency' => $order->get_currency(),
			);
			$order->update_meta_data( self::META, (array) apply_filters( 'pagapress_promotions_order_meta', $meta, $order ) );
			if ( $order->get_id() && doing_action( 'woocommerce_store_api_checkout_update_order_meta' ) ) {
				$order->save_meta_data();
			}
		} catch ( \Throwable $e ) {
			Module::log( 'Order meta failed: ' . $e->getMessage(), 'error' );
		}
	}

	/** @param int|\WC_Order $order Order or id. */
	public function processed( $order ): void {
		$order = $order instanceof \WC_Order ? $order : wc_get_order( $order );
		if ( ! $order || $order->get_meta( self::TRACKED ) ) {
			return;
		}
		$meta = $order->get_meta( self::META );
		if ( ! is_array( $meta ) || ( empty( $meta['rules'] ) && empty( $meta['virtual'] ) ) ) {
			return;
		}
		try {
			$order->update_meta_data( self::TRACKED, time() );
			$order->save_meta_data();
			foreach ( (array) $meta['rules'] as $id => $r ) {
				Events::track(
					'promo_applied',
					array(
						'order_id'  => $order->get_id(),
						'object_id' => (int) $id,
						'value'     => (float) $r['amount'],
						'rule_type' => (string) $r['type'],
						'phase'     => (string) $r['phase'],
					)
				);
			}
			foreach ( (array) ( $meta['virtual'] ?? array() ) as $code => $v ) {
				Events::track(
					'promo_applied',
					array(
						'order_id'  => $order->get_id(),
						'object_id' => 0,
						'value'     => (float) $v['amount'],
						'rule_type' => 'virtual',
						'code'      => (string) $code,
					)
				);
			}
			do_action( 'pagapress_promotions_order_processed', $order, $meta );
		} catch ( \Throwable $e ) {
			Module::log( 'Promotion tracking failed: ' . $e->getMessage(), 'error' );
		}
	}

	/* ------------------------------------------------------------------ admin */

	public function meta_box(): void {
		$screens = array( 'shop_order' );
		if ( function_exists( 'wc_get_page_screen_id' ) ) {
			$screens[] = wc_get_page_screen_id( 'shop-order' );
		}
		foreach ( array_unique( $screens ) as $screen ) {
			add_meta_box( 'pagapress-promotions', __( 'Promotions', 'paga' ), array( $this, 'render_meta_box' ), $screen, 'side', 'default' );
		}
	}

	/** @param \WP_Post|\WC_Order $object Post or order. */
	public function render_meta_box( $object ): void {
		$order = $object instanceof \WC_Order ? $object : wc_get_order( $object->ID ?? 0 );
		$meta  = $order ? $order->get_meta( self::META ) : null;
		if ( ! is_array( $meta ) ) {
			echo '<p>' . esc_html__( 'No Paga promotions on this order.', 'paga' ) . '</p>';
			return;
		}
		$currency = array( 'currency' => $order->get_currency() );
		echo '<p><strong>' . esc_html__( 'Customer saved', 'paga' ) . ':</strong> ' . wp_kses_post( wc_price( (float) $meta['saved'], $currency ) ) . '</p><ul>';
		foreach ( (array) $meta['rules'] as $r ) {
			// The name the shopper saw first; the shop's own name behind it when it differs.
			$label = '' !== (string) ( $r['label'] ?? '' ) ? (string) $r['label'] : (string) $r['name'];
			echo '<li><strong>' . esc_html( $label ) . '</strong>';
			if ( $label !== (string) $r['name'] && '' !== (string) $r['name'] ) {
				echo ' <span class="description">(' . esc_html( (string) $r['name'] ) . ')</span>';
			}
			echo ' &minus;' . wp_kses_post( wc_price( (float) $r['amount'], $currency ) ) . '</li>';
		}
		foreach ( (array) ( $meta['virtual'] ?? array() ) as $v ) {
			echo '<li>' . esc_html( (string) $v['label'] ) . ' &minus;' . wp_kses_post( wc_price( (float) $v['amount'], $currency ) ) . '</li>';
		}
		echo '</ul>';
		if ( ! empty( $meta['links'] ) ) {
			echo '<p>' . esc_html__( 'Promo links:', 'paga' ) . ' <code>' . esc_html( implode( ', ', (array) $meta['links'] ) ) . '</code></p>';
		}
		$skipped = array_filter(
			(array) $meta['trace'],
			static function ( $t ) {
				return 'skipped' === $t['status'];
			}
		);
		if ( $skipped ) {
			echo '<details><summary>' . esc_html__( 'Why other promotions did not apply', 'paga' ) . '</summary><ul>';
			foreach ( $skipped as $t ) {
				echo '<li><strong>' . esc_html( (string) $t['name'] ) . '</strong>: ' . esc_html( Reasons::text( (string) $t['reason'], (array) $meta['trace'] ) ) . '</li>';
			}
			echo '</ul></details>';
		}
	}
}
