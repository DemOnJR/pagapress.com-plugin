<?php
/**
 * Pure cart/customer snapshot handed to the Engine. Built from WC()->cart by CartBridge, or by hand in tests.
 *
 * Prices are UNIT prices in the store's price-entry tax mode and the cart's current currency, captured
 * before any PagaPress adjustment (the "original" price), so evaluation never compounds.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Promotions;

defined( 'ABSPATH' ) || exit;

final class CartContext {

	/** @var array<string,array> key => line */
	public $lines = array();

	/** @var float Subtotal for conditions (display tax mode, original prices, no gifts). */
	public $subtotal = 0.0;

	/** @var int Units excluding gifts. */
	public $item_count = 0;

	/** @var array{logged_in: bool, user_id: int, roles: string[], email: string} */
	public $customer = array(
		'logged_in' => false,
		'user_id'   => 0,
		'roles'     => array(),
		'email'     => '',
	);

	/** @var callable|array|null Lazy history loader → ['order_count' => int, 'total_spent' => float]. */
	private $history = null;

	/** @var array|null */
	private $history_cache = null;

	/** @var callable|null fn( int $rule_id ): array{all:int,mine:int}, orders that used a promotion with a limit. */
	private $uses = null;

	/** @var string ISO-2 billing country. */
	public $country = '';

	/** @var string[] Manual (non-PagaPress) coupon codes, lower case. */
	public $coupons = array();

	/** @var bool A manual individual-use coupon is applied. */
	public $individual_use = false;

	/** @var string[] Promo-link codes stored in the session (upper case). */
	public $promo_codes = array();

	/** @var int */
	public $now = 0;

	/** @var string */
	public $timezone = 'UTC';

	/** @var float Multiplier for fixed amounts/thresholds (multi-currency). */
	public $rate = 1.0;

	/** @var int */
	public $decimals = 2;

	/** @var string */
	public $currency = '';

	/**
	 * @param array $a {
	 *   lines: array<string, array{product_id:int, variation_id?:int, qty:int, price:float, regular?:float, on_sale?:bool, categories?:int[], subscription?:bool, gift?:bool, bump?:bool}>,
	 *   subtotal?: float, customer?: array, history?: callable|array, country?: string, coupons?: string[],
	 *   individual_use?: bool, promo_codes?: string[], now?: int, timezone?: string, rate?: float, decimals?: int, currency?: string
	 * }
	 */
	public static function from_array( array $a ): self {
		$c = new self();
		foreach ( (array) ( $a['lines'] ?? array() ) as $key => $l ) {
			$key = (string) ( $l['key'] ?? $key );
			$c->lines[ $key ] = array(
				'key'          => $key,
				'product_id'   => (int) ( $l['product_id'] ?? 0 ),
				'variation_id' => (int) ( $l['variation_id'] ?? 0 ),
				'qty'          => max( 0, (int) ( $l['qty'] ?? 1 ) ),
				'price'        => max( 0.0, (float) ( $l['price'] ?? 0 ) ),
				'regular'      => max( 0.0, (float) ( $l['regular'] ?? ( $l['price'] ?? 0 ) ) ),
				'on_sale'      => ! empty( $l['on_sale'] ),
				'categories'   => array_map( 'intval', (array) ( $l['categories'] ?? array() ) ),
				'subscription' => ! empty( $l['subscription'] ),
				'gift'         => ! empty( $l['gift'] ),
				'bump'         => ! empty( $l['bump'] ),
			);
		}
		$sub   = 0.0;
		$count = 0;
		foreach ( $c->lines as $l ) {
			if ( $l['gift'] ) {
				continue;
			}
			$sub   += $l['price'] * $l['qty'];
			$count += $l['qty'];
		}
		$c->subtotal       = isset( $a['subtotal'] ) ? (float) $a['subtotal'] : $sub;
		$c->item_count     = $count;
		$c->customer       = array_merge( $c->customer, (array) ( $a['customer'] ?? array() ) );
		$c->history        = $a['history'] ?? null;
		$c->uses           = $a['uses'] ?? null;
		$c->country        = strtoupper( (string) ( $a['country'] ?? '' ) );
		$c->coupons        = array_values( array_map( 'strtolower', array_map( 'strval', (array) ( $a['coupons'] ?? array() ) ) ) );
		$c->individual_use = ! empty( $a['individual_use'] );
		$c->promo_codes    = array_values( array_map( 'strtoupper', array_map( 'strval', (array) ( $a['promo_codes'] ?? array() ) ) ) );
		$c->now            = (int) ( $a['now'] ?? time() );
		$c->timezone       = (string) ( $a['timezone'] ?? 'UTC' );
		$c->rate           = (float) ( $a['rate'] ?? 1.0 ) > 0 ? (float) ( $a['rate'] ?? 1.0 ) : 1.0;
		$c->decimals       = max( 0, min( 6, (int) ( $a['decimals'] ?? 2 ) ) );
		$c->currency       = (string) ( $a['currency'] ?? '' );
		return $c;
	}

	/** Customer order history, loaded at most once. */
	public function history(): array {
		if ( null === $this->history_cache ) {
			$h = is_callable( $this->history ) ? call_user_func( $this->history ) : $this->history;
			$h = is_array( $h ) ? $h : array();
			$this->history_cache = array(
				'order_count' => (int) ( $h['order_count'] ?? 0 ),
				'total_spent' => (float) ( $h['total_spent'] ?? 0 ),
			);
		}
		return $this->history_cache;
	}

	/** @return array{all:int,mine:int} */
	public function uses( int $rule_id ): array {
		$u = is_callable( $this->uses ) ? (array) call_user_func( $this->uses, $rule_id ) : array();
		return array(
			'all'  => (int) ( $u['all'] ?? 0 ),
			'mine' => (int) ( $u['mine'] ?? 0 ),
		);
	}

	public function history_loaded(): bool {
		return null !== $this->history_cache;
	}

	/** Memo key for one evaluation. */
	public function signature(): string {
		return md5(
			(string) wp_json_encode(
				array(
					$this->lines,
					$this->subtotal,
					$this->customer,
					$this->country,
					$this->coupons,
					$this->individual_use,
					$this->promo_codes,
					(int) floor( $this->now / 60 ),
					$this->rate,
					$this->currency,
				)
			)
		);
	}
}
