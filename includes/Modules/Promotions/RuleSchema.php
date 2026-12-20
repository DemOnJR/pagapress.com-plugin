<?php
/**
 * Pure rule schema: normalizes raw (admin / REST / filter) rules and compiles the active set into the
 * array the Engine evaluates (sorted by phase → priority → id, ID lists turned into hash maps).
 *
 * No WordPress calls except functions stubbed in tests/bootstrap.php (sanitize_text_field, sanitize_key, absint).
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Promotions;

defined( 'ABSPATH' ) || exit;

final class RuleSchema {

	/** Phases in evaluation order. */
	const PHASES = array( 'item', 'tiers', 'bogo', 'cart', 'shipping', 'gift' );

	/** Rule type => phase. */
	const TYPES = array(
		'product'  => 'item',
		'tiers'    => 'tiers',
		'bogo'     => 'bogo',
		'cart'     => 'cart',
		'shipping' => 'shipping',
		'gift'     => 'gift',
	);

	const STACK_MODES = array( 'stackable', 'exclusive_phase', 'exclusive_all' );

	/** Condition type => allowed ops. */
	const CONDITIONS = array(
		'subtotal'     => array( 'gte', 'gt', 'lte', 'lt', 'eq' ),
		'item_count'   => array( 'gte', 'gt', 'lte', 'lt', 'eq' ),
		'products'     => array( 'any', 'all', 'none' ),
		'categories'   => array( 'any', 'none' ),
		'role'         => array( 'any', 'none' ),
		'logged_in'    => array( 'is' ),
		'first_order'  => array( 'is' ),
		'order_count'  => array( 'gte', 'gt', 'lte', 'lt', 'eq' ),
		'total_spent'  => array( 'gte', 'gt', 'lte', 'lt', 'eq' ),
		'country'      => array( 'any', 'none' ),
		'coupon'       => array( 'present', 'absent' ),
		'promo_link'   => array( 'present', 'absent' ),
	);

	/** Evaluation cost (cheap first). */
	const COST = array(
		'logged_in'   => 1,
		'role'        => 1,
		'country'     => 1,
		'promo_link'  => 1,
		'coupon'      => 1,
		'subtotal'    => 2,
		'item_count'  => 2,
		'products'    => 3,
		'categories'  => 3,
		'first_order' => 9,
		'order_count' => 9,
		'total_spent' => 9,
	);

	public static function phase_of( string $type ): string {
		return self::TYPES[ $type ] ?? 'cart';
	}

	/** Default rule (all keys present). */
	public static function defaults(): array {
		return array(
			'id'                    => 0,
			'name'                  => '',
			'label'                 => '',
			'status'                => 'active',
			'type'                  => 'cart',
			'priority'              => 10,
			'stack'                 => 'stackable',
			'with_individual_use'   => false,
			'max_discount'          => 0.0,
			'targets'               => array(
				'products'              => array(),
				'categories'            => array(),
				'exclude_products'      => array(),
				'exclude_categories'    => array(),
				'exclude_sale'          => false,
				'exclude_subscriptions' => true,
			),
			'conditions'            => array(),
			'schedule'              => array(
				'start' => '',
				'end'   => '',
				'days'  => array(),
				'from'  => '',
				'to'    => '',
			),
			'discount'              => array(
				'type'  => 'percent',
				'value' => 0.0,
			),
			'tiers'                 => array(
				'mode'  => 'bulk',
				'count' => 'line',
				'tiers' => array(),
			),
			'bogo'                  => array(
				'buy_qty'        => 1,
				'get_qty'        => 1,
				'get'            => 'same',
				'get_products'   => array(),
				'get_categories' => array(),
				'discount_type'  => 'free',
				'value'          => 100.0,
				'max_apps'       => 0,
			),
			'shipping'              => array(
				'type'    => 'free',
				'value'   => 100.0,
				'methods' => array(),
			),
			'gift'                  => array(
				'product_id' => 0,
				'qty'        => 1,
			),
			'display'               => array(
				'badge'     => '',
				'countdown' => false,
				'table'     => false,
			),
		);
	}

	/**
	 * Normalize one raw rule (untrusted input).
	 *
	 * @param mixed $raw Raw rule.
	 */
	public static function normalize( $raw ): array {
		$raw = is_array( $raw ) ? $raw : array();
		$d   = self::defaults();
		$r   = $d;

		$r['id']       = absint( $raw['id'] ?? 0 );
		$r['name']     = self::text( $raw['name'] ?? '', 120 );
		$r['label']    = self::text( $raw['label'] ?? '', 120 );
		$r['status']   = in_array( $raw['status'] ?? '', array( 'active', 'paused' ), true ) ? $raw['status'] : 'active';
		$r['type']     = isset( self::TYPES[ $raw['type'] ?? '' ] ) ? $raw['type'] : 'cart';
		$r['priority'] = max( -9999, min( 9999, (int) ( $raw['priority'] ?? 10 ) ) );
		$r['stack']    = in_array( $raw['stack'] ?? '', self::STACK_MODES, true ) ? $raw['stack'] : 'stackable';

		$r['with_individual_use'] = self::bool( $raw['with_individual_use'] ?? false );
		$r['max_discount']        = self::money( $raw['max_discount'] ?? 0 );

		$t                = is_array( $raw['targets'] ?? null ) ? $raw['targets'] : array();
		$r['targets']     = array(
			'products'              => self::ids( $t['products'] ?? array() ),
			'categories'            => self::ids( $t['categories'] ?? array() ),
			'exclude_products'      => self::ids( $t['exclude_products'] ?? array() ),
			'exclude_categories'    => self::ids( $t['exclude_categories'] ?? array() ),
			'exclude_sale'          => self::bool( $t['exclude_sale'] ?? false ),
			'exclude_subscriptions' => array_key_exists( 'exclude_subscriptions', $t ) ? self::bool( $t['exclude_subscriptions'] ) : true,
		);
		$r['conditions']  = self::conditions( $raw['conditions'] ?? array() );

		$s               = is_array( $raw['schedule'] ?? null ) ? $raw['schedule'] : array();
		$r['schedule']   = array(
			'start' => self::datetime( $s['start'] ?? '' ),
			'end'   => self::datetime( $s['end'] ?? '' ),
			'days'  => array_values( array_unique( array_filter( array_map( 'intval', (array) ( $s['days'] ?? array() ) ), static function ( $n ) { return $n >= 1 && $n <= 7; } ) ) ),
			'from'  => self::hhmm( $s['from'] ?? '' ),
			'to'    => self::hhmm( $s['to'] ?? '' ),
		);
		sort( $r['schedule']['days'] );

		$disc          = is_array( $raw['discount'] ?? null ) ? $raw['discount'] : array();
		$dtype         = in_array( $disc['type'] ?? '', array( 'percent', 'fixed', 'price' ), true ) ? $disc['type'] : 'percent';
		if ( 'cart' === $r['type'] && 'price' === $dtype ) {
			$dtype = 'fixed';
		}
		$r['discount'] = array(
			'type'  => $dtype,
			'value' => 'percent' === $dtype ? self::percent( $disc['value'] ?? 0 ) : self::money( $disc['value'] ?? 0 ),
		);

		$tr         = is_array( $raw['tiers'] ?? null ) ? $raw['tiers'] : array();
		$r['tiers'] = array(
			'mode'  => in_array( $tr['mode'] ?? '', array( 'bulk', 'tiered' ), true ) ? $tr['mode'] : 'bulk',
			'count' => in_array( $tr['count'] ?? '', array( 'line', 'product', 'set' ), true ) ? $tr['count'] : 'line',
			'tiers' => self::tier_list( $tr['tiers'] ?? array() ),
		);

		$b         = is_array( $raw['bogo'] ?? null ) ? $raw['bogo'] : array();
		$btype     = in_array( $b['discount_type'] ?? '', array( 'free', 'percent', 'fixed' ), true ) ? $b['discount_type'] : 'free';
		$r['bogo'] = array(
			'buy_qty'        => max( 1, min( 999, (int) ( $b['buy_qty'] ?? 1 ) ) ),
			'get_qty'        => max( 1, min( 999, (int) ( $b['get_qty'] ?? 1 ) ) ),
			'get'            => in_array( $b['get'] ?? '', array( 'same', 'products' ), true ) ? $b['get'] : 'same',
			'get_products'   => self::ids( $b['get_products'] ?? array() ),
			'get_categories' => self::ids( $b['get_categories'] ?? array() ),
			'discount_type'  => $btype,
			'value'          => 'free' === $btype ? 100.0 : ( 'percent' === $btype ? self::percent( $b['value'] ?? 0 ) : self::money( $b['value'] ?? 0 ) ),
			'max_apps'       => max( 0, min( 9999, (int) ( $b['max_apps'] ?? 0 ) ) ),
		);

		$sh            = is_array( $raw['shipping'] ?? null ) ? $raw['shipping'] : array();
		$shtype        = in_array( $sh['type'] ?? '', array( 'free', 'percent' ), true ) ? $sh['type'] : 'free';
		$r['shipping'] = array(
			'type'    => $shtype,
			'value'   => 'free' === $shtype ? 100.0 : self::percent( $sh['value'] ?? 0 ),
			'methods' => array_values( array_filter( array_map( 'sanitize_key', array_map( 'strval', (array) ( $sh['methods'] ?? array() ) ) ) ) ),
		);

		$g         = is_array( $raw['gift'] ?? null ) ? $raw['gift'] : array();
		$r['gift'] = array(
			'product_id' => absint( $g['product_id'] ?? 0 ),
			'qty'        => max( 1, min( 99, (int) ( $g['qty'] ?? 1 ) ) ),
		);

		$dp           = is_array( $raw['display'] ?? null ) ? $raw['display'] : array();
		$r['display'] = array(
			'badge'     => self::text( $dp['badge'] ?? '', 40 ),
			'countdown' => self::bool( $dp['countdown'] ?? false ),
			'table'     => self::bool( $dp['table'] ?? false ),
		);
		return $r;
	}

	/**
	 * Ready-made promotions for the admin's "Start from a template". Every rule is complete (normalized)
	 * and can be saved as it is; amounts are examples in the shop currency for the merchant to adjust.
	 *
	 * @return array<string,array{label:string,hint:string,rule:array}>
	 */
	public static function templates(): array {
		$spend = array( array( array( 'type' => 'subtotal', 'op' => 'gte', 'value' => 50 ) ) );
		$raw   = array(
			'spend_save'    => array(
				'label' => 'Spend 50, save 10%',
				'hint'  => 'A cart discount once the subtotal reaches an amount. Raises the average order.',
				'rule'  => array( 'name' => 'Spend 50, save 10%', 'label' => '10% off orders over 50', 'type' => 'cart', 'discount' => array( 'type' => 'percent', 'value' => 10 ), 'conditions' => $spend ),
			),
			'free_shipping' => array(
				'label' => 'Free shipping over 50',
				'hint'  => 'Free shipping once the subtotal reaches an amount.',
				'rule'  => array( 'name' => 'Free shipping over 50', 'label' => 'Free shipping', 'type' => 'shipping', 'shipping' => array( 'type' => 'free' ), 'conditions' => $spend ),
			),
			'first_order'   => array(
				'label' => '10% off the first order',
				'hint'  => 'A welcome discount for customers who have not ordered before.',
				'rule'  => array( 'name' => 'First order: 10% off', 'label' => 'Welcome discount', 'type' => 'cart', 'discount' => array( 'type' => 'percent', 'value' => 10 ), 'conditions' => array( array( array( 'type' => 'first_order', 'op' => 'is', 'value' => true ) ) ) ),
			),
			'bulk'          => array(
				'label' => 'Buy more, save more',
				'hint'  => 'Quantity tiers on each product: 5% from 3, 10% from 5, 15% from 10. Shows the price table on the product page.',
				'rule'  => array(
					'name'    => 'Buy more, save more',
					'label'   => 'Quantity discount',
					'type'    => 'tiers',
					'tiers'   => array(
						'mode'  => 'bulk',
						'count' => 'line',
						'tiers' => array(
							array( 'min' => 3, 'type' => 'percent', 'value' => 5 ),
							array( 'min' => 5, 'type' => 'percent', 'value' => 10 ),
							array( 'min' => 10, 'type' => 'percent', 'value' => 15 ),
						),
					),
					'display' => array( 'table' => true ),
				),
			),
			'bogo'          => array(
				'label' => 'Buy 2, get 1 free',
				'hint'  => 'The cheapest of every three matching items is free.',
				'rule'  => array( 'name' => 'Buy 2, get 1 free', 'label' => 'Buy 2, get 1 free', 'type' => 'bogo', 'bogo' => array( 'buy_qty' => 2, 'get_qty' => 1, 'get' => 'same', 'discount_type' => 'free' ) ),
			),
			'sale'          => array(
				'label' => 'Store-wide sale: 15% off',
				'hint'  => 'Lowers item prices across the shop, skipping products already on sale. Add a schedule to end it automatically.',
				'rule'  => array( 'name' => 'Store-wide sale', 'label' => 'Sale', 'type' => 'product', 'discount' => array( 'type' => 'percent', 'value' => 15 ), 'targets' => array( 'exclude_sale' => true ), 'display' => array( 'badge' => 'Sale', 'countdown' => true ) ),
			),
			'loyal'         => array(
				'label' => '5% for returning customers',
				'hint'  => 'A standing discount for customers with three or more past orders.',
				'rule'  => array( 'name' => 'Returning customers: 5% off', 'label' => 'Loyalty discount', 'type' => 'cart', 'discount' => array( 'type' => 'percent', 'value' => 5 ), 'conditions' => array( array( array( 'type' => 'order_count', 'op' => 'gte', 'value' => 3 ) ) ) ),
			),
		);
		foreach ( $raw as $key => $tpl ) {
			$raw[ $key ]['rule'] = self::normalize( $tpl['rule'] );
		}
		return $raw;
	}

	/** Validation errors for the admin ('' keys = OK). */
	public static function errors( array $rule ): array {
		$e = array();
		if ( '' === $rule['name'] ) {
			$e['name'] = 'Name is required.';
		}
		switch ( $rule['type'] ) {
			case 'product':
			case 'cart':
				if ( $rule['discount']['value'] <= 0 && 'price' !== $rule['discount']['type'] ) {
					$e['discount'] = 'Discount value must be greater than 0.';
				}
				break;
			case 'tiers':
				if ( ! $rule['tiers']['tiers'] ) {
					$e['tiers'] = 'Add at least one quantity tier.';
				}
				break;
			case 'bogo':
				if ( 'products' === $rule['bogo']['get'] && ! $rule['bogo']['get_products'] && ! $rule['bogo']['get_categories'] ) {
					$e['bogo'] = 'Choose the products or categories the customer gets.';
				}
				if ( 'free' !== $rule['bogo']['discount_type'] && $rule['bogo']['value'] <= 0 ) {
					$e['bogo'] = 'Discount value must be greater than 0.';
				}
				break;
			case 'gift':
				if ( ! $rule['gift']['product_id'] ) {
					$e['gift'] = 'Choose the gift product.';
				}
				break;
		}
		if ( '' !== $rule['schedule']['start'] && '' !== $rule['schedule']['end'] && $rule['schedule']['end'] <= $rule['schedule']['start'] ) {
			$e['schedule'] = 'The end must be after the start.';
		}
		return $e;
	}

	/**
	 * Compile active rules into the evaluation set.
	 *
	 * @param array $rules Normalized rules.
	 * @return array{rules: array, hash: string}
	 */
	public static function compile( array $rules ): array {
		$out = array();
		foreach ( $rules as $rule ) {
			$rule = self::normalize( $rule );
			if ( 'active' !== $rule['status'] || ! $rule['id'] || self::errors( $rule ) ) {
				continue;
			}
			$rule['phase'] = self::phase_of( $rule['type'] );
			$t             = $rule['targets'];
			$rule['match'] = array(
				'products'           => array_fill_keys( $t['products'], true ),
				'categories'         => array_fill_keys( $t['categories'], true ),
				'exclude_products'   => array_fill_keys( $t['exclude_products'], true ),
				'exclude_categories' => array_fill_keys( $t['exclude_categories'], true ),
				'get_products'       => array_fill_keys( $rule['bogo']['get_products'], true ),
				'get_categories'     => array_fill_keys( $rule['bogo']['get_categories'], true ),
			);
			// Cheap-first conditions inside every group.
			foreach ( $rule['conditions'] as &$group ) {
				usort(
					$group,
					static function ( $a, $b ) {
						return ( self::COST[ $a['type'] ] ?? 5 ) <=> ( self::COST[ $b['type'] ] ?? 5 );
					}
				);
			}
			unset( $group );
			$out[] = $rule;
		}
		$order = array_flip( self::PHASES );
		usort(
			$out,
			static function ( $a, $b ) use ( $order ) {
				return array( $order[ $a['phase'] ], $a['priority'], $a['id'] ) <=> array( $order[ $b['phase'] ], $b['priority'], $b['id'] );
			}
		);
		return array(
			'rules' => $out,
			'hash'  => md5( (string) wp_json_encode( $out ) ),
		);
	}

	/** True when a rule needs customer order history (lazy, cached lookup). */
	public static function needs_history( array $rule ): bool {
		foreach ( $rule['conditions'] as $group ) {
			foreach ( $group as $c ) {
				if ( in_array( $c['type'], array( 'first_order', 'order_count', 'total_spent' ), true ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/** Promo-link codes referenced by rules (upper case). */
	public static function promo_codes( array $rules ): array {
		$codes = array();
		foreach ( $rules as $rule ) {
			foreach ( (array) ( $rule['conditions'] ?? array() ) as $group ) {
				foreach ( $group as $c ) {
					if ( 'promo_link' === $c['type'] && 'present' === $c['op'] ) {
						foreach ( (array) $c['value'] as $code ) {
							$codes[ $code ] = true;
						}
					}
				}
			}
		}
		return array_keys( $codes );
	}

	/* ------------------------------------------------------------------ helpers */

	/**
	 * Groups are OR'ed, conditions inside a group are AND'ed. Accepts a flat list (one group).
	 *
	 * @param mixed $raw Raw.
	 */
	public static function conditions( $raw ): array {
		$raw = is_array( $raw ) ? $raw : array();
		if ( $raw && isset( $raw[0]['type'] ) ) {
			$raw = array( $raw );
		}
		$groups = array();
		foreach ( array_slice( $raw, 0, 10 ) as $group ) {
			$clean = array();
			foreach ( array_slice( is_array( $group ) ? $group : array(), 0, 20 ) as $c ) {
				$c = self::condition( $c );
				if ( $c ) {
					$clean[] = $c;
				}
			}
			if ( $clean ) {
				$groups[] = $clean;
			}
		}
		return $groups;
	}

	/** @param mixed $c Raw condition. */
	private static function condition( $c ): ?array {
		if ( ! is_array( $c ) || ! isset( self::CONDITIONS[ $c['type'] ?? '' ] ) ) {
			return null;
		}
		$type = $c['type'];
		$ops  = self::CONDITIONS[ $type ];
		$op   = in_array( $c['op'] ?? '', $ops, true ) ? $c['op'] : $ops[0];
		$v    = $c['value'] ?? null;
		switch ( $type ) {
			case 'subtotal':
			case 'total_spent':
				$value = self::money( $v );
				break;
			case 'item_count':
			case 'order_count':
				$value = max( 0, (int) $v );
				break;
			case 'products':
			case 'categories':
				$value = self::ids( $v );
				if ( ! $value ) {
					return null;
				}
				break;
			case 'role':
				$value = array_values( array_filter( array_map( 'sanitize_key', self::list( $v ) ) ) );
				if ( ! $value ) {
					return null;
				}
				break;
			case 'country':
				$value = array_values( array_filter( array_map( static function ( $s ) { return strtoupper( substr( preg_replace( '/[^A-Za-z]/', '', $s ), 0, 2 ) ); }, self::list( $v ) ), static function ( $s ) { return 2 === strlen( $s ); } ) );
				if ( ! $value ) {
					return null;
				}
				break;
			case 'coupon':
				$value = array_values( array_filter( array_map( static function ( $s ) { return strtolower( trim( sanitize_text_field( $s ) ) ); }, self::list( $v ) ) ) );
				break;
			case 'promo_link':
				$value = array_values( array_filter( array_map( array( __CLASS__, 'code' ), self::list( $v ) ) ) );
				break;
			case 'logged_in':
			case 'first_order':
			default:
				$value = self::bool( $v );
		}
		return array(
			'type'  => $type,
			'op'    => $op,
			'value' => $value,
		);
	}

	/** Promo code format: A-Z 0-9 _ -, upper case, max 40. */
	public static function code( $s ): string {
		return substr( strtoupper( preg_replace( '/[^A-Za-z0-9_\-]/', '', (string) $s ) ), 0, 40 );
	}

	private static function tier_list( $raw ): array {
		$out = array();
		foreach ( array_slice( is_array( $raw ) ? $raw : array(), 0, 20 ) as $t ) {
			if ( ! is_array( $t ) ) {
				continue;
			}
			$min  = max( 1, (int) ( $t['min'] ?? 0 ) );
			$type = in_array( $t['type'] ?? '', array( 'percent', 'fixed', 'price' ), true ) ? $t['type'] : 'percent';
			$val  = 'percent' === $type ? self::percent( $t['value'] ?? 0 ) : self::money( $t['value'] ?? 0 );
			if ( $val <= 0 && 'price' !== $type ) {
				continue;
			}
			$out[ $min ] = array(
				'min'   => $min,
				'type'  => $type,
				'value' => $val,
			);
		}
		ksort( $out );
		return array_values( $out );
	}

	private static function list( $v ): array {
		if ( is_string( $v ) ) {
			$v = preg_split( '/[\s,;]+/', $v );
		}
		return array_values( array_filter( array_map( 'strval', is_array( $v ) ? $v : array() ), 'strlen' ) );
	}

	private static function ids( $v ): array {
		if ( is_string( $v ) || is_int( $v ) ) {
			$v = preg_split( '/[\s,;]+/', (string) $v );
		}
		return array_values( array_unique( array_filter( array_map( 'absint', is_array( $v ) ? $v : array() ) ) ) );
	}

	private static function text( $v, int $max ): string {
		return is_scalar( $v ) ? substr( sanitize_text_field( (string) $v ), 0, $max ) : '';
	}

	private static function bool( $v ): bool {
		return true === $v || 1 === $v || '1' === $v || 'yes' === $v || 'true' === $v || 'on' === $v;
	}

	private static function money( $v ): float {
		$v = is_string( $v ) ? str_replace( ',', '.', $v ) : $v;
		return is_numeric( $v ) ? max( 0.0, round( (float) $v, 4 ) ) : 0.0;
	}

	private static function percent( $v ): float {
		return min( 100.0, self::money( $v ) );
	}

	/** 'Y-m-d H:i' in store time, or ''. */
	private static function datetime( $v ): string {
		$v = is_string( $v ) ? trim( str_replace( 'T', ' ', $v ) ) : '';
		if ( preg_match( '/^(\d{4}-\d{2}-\d{2})(?:\s+(\d{1,2}):(\d{2}))?/', $v, $m ) ) {
			$h = isset( $m[2] ) ? min( 23, (int) $m[2] ) : 0;
			$i = isset( $m[3] ) ? min( 59, (int) $m[3] ) : 0;
			return sprintf( '%s %02d:%02d', $m[1], $h, $i );
		}
		return '';
	}

	private static function hhmm( $v ): string {
		if ( is_string( $v ) && preg_match( '/^(\d{1,2}):(\d{2})$/', trim( $v ), $m ) && (int) $m[1] <= 24 && (int) $m[2] < 60 ) {
			return sprintf( '%02d:%02d', min( 24, (int) $m[1] ), (int) $m[2] );
		}
		return '';
	}
}
