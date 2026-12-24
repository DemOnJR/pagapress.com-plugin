<?php
/**
 * Showing savings everywhere:
 *
 * - "You saved $X": classic cart + checkout (rows after the order total), side cart (injected into its
 *   contents fragment), Cart/Checkout blocks (Store API extension data `pagapress-promotions` rendered by
 *   assets/js/promotions/blocks.js in the order-meta slot), thank-you page, My Account and emails
 *   (`woocommerce_get_order_item_totals`).
 * - Strikethrough line prices: blocks do it natively (price < regular price); classic templates and the
 *   side cart via `woocommerce_cart_item_price`; orders via `woocommerce_order_formatted_line_subtotal`.
 * - Product pages: volume table for quantity-tier rules, promo badge and countdown for scheduled rules
 *   (product-scope rules only: never evaluates cart or customer conditions on catalog pages).
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Promotions;

use PagaPress\Assets;
use PagaPress\Context;
use PagaPress\Multilingual;
use PagaPress\Settings;
use PagaPress\Templates;

defined( 'ABSPATH' ) || exit;

final class Display {

	const STORE_NS = 'pagapress-promotions';

	/** @var Module */
	private $module;

	/** @var array<int,array> product id => rules for badges (per request) */
	private $product_rules = array();


	public function __construct( Module $module ) {
		$this->module = $module;
	}

	public function hooks(): void {
		if ( $this->module->get( 'show_savings' ) ) {
			add_action( 'woocommerce_cart_totals_after_order_total', array( $this, 'classic_row' ) );
			add_action( 'woocommerce_review_order_after_order_total', array( $this, 'classic_row' ) );
			add_filter( 'woocommerce_add_to_cart_fragments', array( $this, 'sidecart_fragment' ), 30 );
			add_filter( 'woocommerce_get_order_item_totals', array( $this, 'order_rows' ), 30, 3 );
		}
		if ( $this->module->get( 'strikethrough' ) ) {
			add_filter( 'woocommerce_cart_item_price', array( $this, 'cart_item_price' ), 30, 3 );
			add_filter( 'woocommerce_order_formatted_line_subtotal', array( $this, 'order_line_subtotal' ), 30, 3 );
		}
		add_action( 'woocommerce_after_add_to_cart_form', array( $this, 'volume_table' ) );
		add_action( 'woocommerce_single_product_summary', array( $this, 'single_badge' ), 6 );
		add_action( 'woocommerce_before_shop_loop_item_title', array( $this, 'loop_badge' ), 20 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ), 30 );

		if ( did_action( 'woocommerce_blocks_loaded' ) ) {
			$this->register_store_api();
		} else {
			add_action( 'woocommerce_blocks_loaded', array( $this, 'register_store_api' ) );
		}
	}

	/**
	 * What a promotion is called, in the language of the page. Carts and orders keep the shop's own words.
	 *
	 * @param int    $rule_id 0 for a discount that is not a promotion, such as a reward of the side cart.
	 * @param string $label   The label as saved on the cart or order.
	 */
	public static function label( int $rule_id, string $label ): string {
		return $rule_id > 0 ? Multilingual::translate( RuleSchema::text_name( $rule_id, 'label' ), $label ) : $label;
	}

	/** Savings state from the session (written after every totals pass). */
	public function state(): array {
		$s = function_exists( 'WC' ) && WC()->session ? WC()->session->get( CartBridge::S_STATE ) : null;
		return is_array( $s ) ? $s : array();
	}

	public function saved_total(): float {
		$s = $this->state();
		return (float) ( $s['total'] ?? 0 );
	}

	/* ------------------------------------------------------------------ classic cart / checkout */

	public function classic_row(): void {
		$total = $this->saved_total();
		if ( $total > 0 ) {
			Templates::render(
				'promotions/savings-row',
				array(
					'label'  => Settings::text( 'promotions', 'savings_label' ),
					'amount' => wc_price( $total ),
					'state'  => $this->state(),
				)
			);
		}
		if ( $this->module->get( 'admin_trace' ) && current_user_can( 'manage_woocommerce' ) ) {
			Templates::render( 'promotions/trace', array( 'trace' => (array) ( $this->state()['trace'] ?? array() ) ) );
		}
	}

	/**
	 * Side cart contents fragment: add the savings row.
	 *
	 * @param array $fragments Fragments.
	 */
	public function sidecart_fragment( $fragments ) {
		if ( ! is_array( $fragments ) || empty( $fragments['div.pagapress-sc__contents'] ) || ! is_string( $fragments['div.pagapress-sc__contents'] ) ) {
			return $fragments;
		}
		$html  = $fragments['div.pagapress-sc__contents'];
		$state = $this->state();
		$total = (float) ( $state['total'] ?? 0 );
		if ( $total > 0 ) {
			$row   = Templates::render(
				'promotions/savings-sidecart',
				array(
					'label'  => Settings::text( 'promotions', 'savings_label' ),
					'amount' => wc_price( $total ),
				),
				false
			);
			$start = strpos( $html, 'pagapress-sc__totals' );
			$end   = false !== $start ? strpos( $html, '</dl>', $start ) : false;
			if ( false !== $end ) {
				$html = substr( $html, 0, $end ) . $row . substr( $html, $end );
			}
		}
		$fragments['div.pagapress-sc__contents'] = $html;
		return $fragments;
	}

	/* ------------------------------------------------------------------ blocks */

	public function register_store_api(): void {
		if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) || ! class_exists( '\Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema' ) ) {
			return;
		}
		woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'        => \Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema::IDENTIFIER,
				'namespace'       => self::STORE_NS,
				'data_callback'   => array( $this, 'store_api_data' ),
				'schema_callback' => array( $this, 'store_api_schema' ),
				'schema_type'     => ARRAY_A,
			)
		);
	}

	public function store_api_data(): array {
		try {
			$s      = $this->state();
			$total  = (float) ( $s['total'] ?? 0 );
			$labels = array();
			foreach ( (array) ( $s['codes'] ?? array() ) as $code => $c ) {
				$labels[ (string) $code ] = self::label( (int) ( $c['rule'] ?? 0 ), (string) $c['label'] );
			}
			return array(
				'saved'           => $total,
				'saved_formatted' => $total > 0 ? html_entity_decode( wp_strip_all_tags( wc_price( $total ) ), ENT_QUOTES ) : '',
				'label'           => Settings::text( 'promotions', 'savings_label' ),
				'show'            => (bool) $this->module->get( 'show_savings' ),
				'coupon_labels'   => (object) $labels,
				'free_shipping'   => ! empty( $s['free_ship'] ),
				'applied'         => array_values(
					array_map(
						static function ( $id, $a ) {
							return array(
								'id'     => (int) $id,
								'label'  => Display::label( (int) $id, (string) $a['label'] ),
								'amount' => (float) $a['amount'],
							);
						},
						array_keys( (array) ( $s['applied'] ?? array() ) ),
						(array) ( $s['applied'] ?? array() )
					)
				),
			);
		} catch ( \Throwable $e ) {
			Module::log( 'Store API data failed: ' . $e->getMessage(), 'error' );
			return array();
		}
	}

	public function store_api_schema(): array {
		return array(
			'saved'           => array( 'description' => 'Total saved by promotions (display tax mode).', 'type' => 'number', 'readonly' => true, 'context' => array( 'view', 'edit' ) ),
			'saved_formatted' => array( 'description' => 'Formatted saved amount.', 'type' => 'string', 'readonly' => true, 'context' => array( 'view', 'edit' ) ),
			'label'           => array( 'description' => 'Row label.', 'type' => 'string', 'readonly' => true, 'context' => array( 'view', 'edit' ) ),
			'show'            => array( 'description' => 'Show the row.', 'type' => 'boolean', 'readonly' => true, 'context' => array( 'view', 'edit' ) ),
			'coupon_labels'   => array( 'description' => 'Readable labels for Paga virtual coupon codes.', 'type' => 'object', 'readonly' => true, 'context' => array( 'view', 'edit' ) ),
			'free_shipping'   => array( 'description' => 'A free-shipping promotion applies.', 'type' => 'boolean', 'readonly' => true, 'context' => array( 'view', 'edit' ) ),
			'applied'         => array( 'description' => 'Applied promotions.', 'type' => 'array', 'readonly' => true, 'context' => array( 'view', 'edit' ), 'items' => array( 'type' => 'object' ) ),
		);
	}

	/**
	 * Small front script + styles on every front-end page: promo-link notices must show on landing pages
	 * served from a page cache (the WooCommerce notice is only printed on uncached pages), and countdowns.
	 */
	public function enqueue(): void {
		$page = Context::page_type();
		Assets::style( 'pagapress-promotions', 'css/promotions/promotions.css' );
		Assets::script( 'pagapress-promotions', 'js/promotions/front.js' );
		Assets::add_front_data(
			'promotions',
			array(
				'noticeCookie' => PromoLinks::NOTICE_COOKIE,
				'askEmail'     => 'checkout' === $page && ! is_user_logged_in() && CartBridge::needs_email(),
				'i18n'         => array(
					/* translators: 1: days, 2: hours, 3: minutes, 4: seconds */
					'left'    => __( 'Ends in %1$sd %2$sh %3$sm %4$ss', 'paga' ),
					/* translators: 1: hours, 2: minutes, 3: seconds */
					'short'   => __( 'Ends in %1$sh %2$sm %3$ss', 'paga' ),
					'ended'   => __( 'Offer ended', 'paga' ),
					'dismiss' => __( 'Dismiss', 'paga' ),
				),
			)
		);
		if ( in_array( $page, array( 'cart', 'checkout' ), true ) ) {
			$block = ( 'checkout' === $page && Context::is_block_checkout_request() ) || ( 'cart' === $page && Context::is_block_cart() );
			if ( $block && wp_script_is( 'wc-blocks-checkout', 'registered' ) ) {
				wp_enqueue_script(
					'pagapress-promotions-blocks',
					Assets::url( 'js/promotions/blocks.js' ),
					array( 'wc-blocks-checkout', 'wp-plugins', 'wp-element', 'wp-data' ),
					Assets::version( 'js/promotions/blocks.js' ),
					true
				);
			}
		}
	}

	/* ------------------------------------------------------------------ strikethrough */

	public function cart_item_price( $html, $item = array(), $key = '' ) {
		if ( ! is_array( $item ) || empty( $item[ CartBridge::RULES_KEY ] ) || ! isset( $item[ CartBridge::ORIG_KEY ], $item['data'] ) || ! $item['data'] instanceof \WC_Product ) {
			return $html;
		}
		$product = $item['data'];
		$now     = (float) $product->get_price( 'edit' );
		$was     = max( (float) $item[ CartBridge::ORIG_KEY ], (float) $product->get_regular_price( 'edit' ) );
		if ( $was <= $now + 0.0000001 ) {
			return $html;
		}
		$args = array( 'display_context' => 'cart' );
		return wc_format_sale_price( wc_get_price_to_display( $product, $args + array( 'price' => $was ) ), wc_get_price_to_display( $product, $args + array( 'price' => $now ) ) );
	}

	public function order_line_subtotal( $subtotal, $item = null, $order = null ) {
		if ( ! $item instanceof \WC_Order_Item_Product || ! $order instanceof \WC_Order ) {
			return $subtotal;
		}
		$saving = (float) $item->get_meta( '_pagapress_line_saving' );
		if ( $saving <= 0 ) {
			return $subtotal;
		}
		$incl = 'incl' === get_option( 'woocommerce_tax_display_cart' );
		$now  = (float) $item->get_subtotal() + ( $incl ? (float) $item->get_subtotal_tax() : 0 );
		return '<del aria-hidden="true">' . wc_price( $now + $saving, array( 'currency' => $order->get_currency() ) ) . '</del> <span class="screen-reader-text">' . esc_html__( 'Discounted price:', 'paga' ) . '</span>' . $subtotal;
	}

	/* ------------------------------------------------------------------ orders */

	public function order_rows( $rows, $order = null, $tax_display = '' ) {
		if ( ! is_array( $rows ) || ! $order instanceof \WC_Order ) {
			return $rows;
		}
		$meta  = $order->get_meta( Orders::META );
		$saved = is_array( $meta ) ? (float) ( $meta['saved'] ?? 0 ) : 0.0;
		if ( $saved <= 0 ) {
			return $rows;
		}
		$row = array(
			'pagapress_saved' => array(
				'label' => Settings::text( 'promotions', 'savings_label' ) . ':',
				'value' => wc_price( $saved, array( 'currency' => $order->get_currency() ) ),
			),
		);
		// Which promotions did it: names only, so that the table does not look like it discounts twice.
		$names = self::applied_names( $meta );
		if ( $names ) {
			$row['pagapress_promotions'] = array(
				'label' => _n( 'Promotion:', 'Promotions:', count( $names ), 'paga' ),
				// WooCommerce drops a straight apostrophe from its plain-text emails: print the one WordPress uses in titles.
				'value' => htmlspecialchars( str_replace( "'", '’', implode( ', ', $names ) ), ENT_NOQUOTES, 'UTF-8' ),
			);
		}
		$out = array();
		foreach ( $rows as $k => $v ) {
			$out[ $k ] = $v;
			if ( 'order_total' === $k ) {
				$out += $row;
			}
		}
		return isset( $out['pagapress_saved'] ) ? $out : $rows + $row;
	}

	/**
	 * The names shoppers see of the promotions that took something off, from what is saved on the order.
	 *
	 * @param mixed $meta Order meta `_pagapress_promotions`.
	 * @return string[]
	 */
	public static function applied_names( $meta ): array {
		if ( ! is_array( $meta ) ) {
			return array();
		}
		$out = array();
		foreach ( array( 'rules', 'virtual' ) as $kind ) {
			foreach ( (array) ( $meta[ $kind ] ?? array() ) as $id => $a ) {
				if ( ! is_array( $a ) || (float) ( $a['amount'] ?? 0 ) <= 0 ) {
					continue;
				}
				$name = trim( (string) ( $a['label'] ?? '' ) );
				$name = '' !== $name ? $name : trim( (string) ( $a['name'] ?? '' ) );
				if ( '' !== $name ) {
					$out[ $name ] = self::label( 'rules' === $kind ? (int) $id : 0, $name );
				}
			}
		}
		return array_values( $out );
	}

	/* ------------------------------------------------------------------ product pages */

	/** Product-scope rules for a product (schedule active or upcoming countdown; no cart/customer checks). */
	public function rules_for_product( \WC_Product $product ): array {
		$id = $product->get_id();
		if ( isset( $this->product_rules[ $id ] ) ) {
			return $this->product_rules[ $id ];
		}
		$out  = array();
		$tz   = wp_timezone_string();
		$cats = array_fill_keys( CartBridge::categories( $product ), true );
		$ids  = array( $id, (int) $product->get_parent_id() );
		$user = wp_get_current_user();
		$who  = CartContext::from_array( array( 'lines' => array(), 'customer' => array( 'logged_in' => $user->ID > 0, 'user_id' => (int) $user->ID, 'roles' => array_values( (array) $user->roles ), 'email' => '' ) ) );
		foreach ( (array) ( Repository::compiled()['rules'] ?? array() ) as $rule ) {
			if ( ! in_array( $rule['phase'], array( 'item', 'tiers', 'bogo' ), true ) ) {
				continue;
			}
			// A price for wholesale customers is not everybody's business.
			if ( ! Schedule::is_active( $rule['schedule'], time(), $tz ) || Limits::used_up( $rule ) || ! Conditions::for_shopper( $rule['conditions'], $who ) ) {
				continue;
			}
			$m   = $rule['match'];
			$hit = ( ! $m['products'] && ! $m['categories'] ) || isset( $m['products'][ $ids[0] ] ) || ( $ids[1] && isset( $m['products'][ $ids[1] ] ) ) || array_intersect_key( $cats, $m['categories'] );
			$out_ = isset( $m['exclude_products'][ $ids[0] ] ) || ( $ids[1] && isset( $m['exclude_products'][ $ids[1] ] ) ) || array_intersect_key( $cats, $m['exclude_categories'] );
			if ( ! $hit || $out_ || ( $rule['targets']['exclude_sale'] && $product->is_on_sale() ) || ( $rule['targets']['exclude_subscriptions'] && CartBridge::is_subscription( $product ) ) ) {
				continue;
			}
			$out[] = $rule;
		}
		$this->product_rules[ $id ] = $out;
		return $out;
	}

	public function volume_table(): void {
		global $product;
		if ( ! $product instanceof \WC_Product || $product->is_type( array( 'grouped', 'external' ) ) ) {
			return;
		}
		foreach ( $this->rules_for_product( $product ) as $rule ) {
			if ( 'tiers' !== $rule['type'] || ! $rule['display']['table'] || ! $rule['tiers']['tiers'] ) {
				continue;
			}
			// Quantity tiers start from the price after item promotions, as in the cart.
			$item  = $this->module->get( 'catalog_prices' ) && ! $product->is_type( 'variable' ) ? $this->module->catalog()->unit_price( $product ) : null;
			$price = null === $item ? (float) $product->get_price() : $item;
			$rows  = array();
			foreach ( $rule['tiers']['tiers'] as $t ) {
				$v = (float) $t['value'];
				switch ( $t['type'] ) {
					case 'percent':
						$unit = $price * ( 1 - $v / 100 );
						/* translators: %s: percentage */
						$save = sprintf( __( '%s%% off', 'paga' ), wc_format_localized_decimal( (string) $v ) );
						break;
					case 'fixed':
						$unit = max( 0, $price - $v );
						/* translators: %s: amount */
						$save = sprintf( __( '%s off each', 'paga' ), wp_strip_all_tags( wc_price( wc_get_price_to_display( $product, array( 'price' => $v ) ) ) ) );
						break;
					default:
						$unit = min( $price, $v );
						$save = '';
				}
				$rows[] = array(
					'min'  => (int) $t['min'],
					'unit' => $product->is_type( 'variable' ) ? '' : wc_price( wc_get_price_to_display( $product, array( 'price' => $unit ) ) ),
					'save' => $save,
				);
			}
			Templates::render(
				'promotions/volume-table',
				array(
					'rule'   => $rule,
					'rows'   => $rows,
					'mode'   => $rule['tiers']['mode'],
					'title'  => '' !== $rule['label'] ? self::label( (int) $rule['id'], $rule['label'] ) : __( 'Buy more, save more', 'paga' ),
				)
			);
			return; // One table per product.
		}
	}

	public function single_badge(): void {
		global $product;
		if ( $product instanceof \WC_Product ) {
			$this->badge( $product, 'single' );
		}
	}

	public function loop_badge(): void {
		global $product;
		if ( $product instanceof \WC_Product ) {
			$this->badge( $product, 'loop' );
		}
	}

	private function badge( \WC_Product $product, string $context ): void {
		foreach ( $this->rules_for_product( $product ) as $rule ) {
			if ( '' === $rule['display']['badge'] && ! $rule['display']['countdown'] ) {
				continue;
			}
			$end = $rule['display']['countdown'] ? Schedule::end_ts( $rule['schedule'], wp_timezone_string() ) : 0;
			Templates::render(
				'promotions/badge',
				array(
					'text'    => Multilingual::translate( RuleSchema::text_name( (int) $rule['id'], 'badge' ), $rule['display']['badge'] ),
					'end'     => $end,
					'context' => $context,
					'end_txt' => $end ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $end ) : '',
				)
			);
			return;
		}
	}
}
