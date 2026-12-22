<?php
/**
 * Pure, deterministic promotions engine. No WordPress calls.
 *
 * Phases (fixed order): item price → quantity tiers → BOGO → cart → shipping → gifts. Each phase sees the
 * output of the previous one. Inside a phase rules run by priority (lower first, tie → id).
 *
 * Stack modes: `stackable` (default), `exclusive_phase` (when it applies, lower-priority rules of the same
 * phase are skipped) and `exclusive_all` (when it applies, every other rule except shipping and gifts is
 * skipped). Line-price phases pick ONE adjustment per line per phase with the line strategy
 * (`best` for the customer by default, `first`, or `sum` = compound in priority order).
 *
 * Guards run last: per-rule max discount, optional per-order max (% of subtotal), margin floor per line
 * (minimum % of the original price; never below 0). Everything is recorded in a trace.
 *
 * Output (all money in the cart currency, price-entry tax mode):
 *   lines[key]     = ['orig' => float, 'price' => float (new unit price), 'rules' => [rule_id => per-unit discount]]
 *   coupons[id]    = ['rule' => id, 'label' => string, 'type' => 'bogo'|'cart', 'lines' => [key => amount], 'total' => float]
 *   shipping       = null | ['rule' => id, 'type' => 'free'|'percent', 'value' => float, 'methods' => string[], 'label' => string]
 *   gifts[id]      = ['rule' => id, 'product_id' => int, 'qty' => int, 'label' => string]
 *   applied[id]    = ['name', 'label', 'phase', 'type', 'amount']
 *   trace[]        = ['id', 'name', 'phase', 'status' => 'applied'|'skipped', 'reason', 'amount']
 *   savings        = float (item + coupon discounts)
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Promotions;

defined( 'ABSPATH' ) || exit;

final class Engine {

	const EPS = 0.0000001;

	/** @var array */
	private $opts;

	/** @var CartContext */
	private $ctx;

	/** @var array<string,float> */
	private $orig = array();

	/** @var array<string,float> */
	private $price = array();

	/** @var array<string,array<int,float>> key => rule => per-unit discount */
	private $item = array();

	/** @var array<int,array<string,float>> rule => key => line amount */
	private $coupon = array();

	/** @var array<string,int> units consumed by BOGO rules */
	private $consumed = array();

	/** @var array|null */
	private $ship = null;

	/** @var array */
	private $gifts = array();

	/** @var array<int,array> */
	private $trace = array();

	/** @var array<int,array> */
	private $rules_by_id = array();

	/**
	 * @param array $opts line_strategy (best|first|sum), floor_percent (0–100), max_order_percent (0–100, 0 = off).
	 */
	public function __construct( array $opts = array() ) {
		$this->opts = array_merge(
			array(
				'line_strategy'     => 'best',
				'floor_percent'     => 0.0,
				'max_order_percent' => 0.0,
			),
			$opts
		);
		if ( ! in_array( $this->opts['line_strategy'], array( 'best', 'first', 'sum' ), true ) ) {
			$this->opts['line_strategy'] = 'best';
		}
	}

	/**
	 * Evaluate compiled rules (RuleSchema::compile()['rules']) against a cart.
	 */
	public function run( CartContext $ctx, array $rules ): array {
		$this->ctx         = $ctx;
		$this->trace       = array();
		$this->rules_by_id = array();

		$has_real = false;
		foreach ( $ctx->lines as $l ) {
			if ( ! $l['gift'] && ! $l['bump'] && $l['qty'] > 0 ) {
				$has_real = true;
			}
		}

		// 1. Prefilter: schedule, individual-use coupons, conditions, matching lines.
		$eligible = array();
		$matches  = array();
		foreach ( $rules as $rule ) {
			$id                       = (int) $rule['id'];
			$this->rules_by_id[ $id ] = $rule;
			$status                   = Schedule::status( $rule['schedule'], $ctx->now, $ctx->timezone );
			if ( 'active' !== $status ) {
				$this->skip( $rule, 'schedule:' . $status );
				continue;
			}
			if ( ! $has_real ) {
				$this->skip( $rule, 'empty_cart' );
				continue;
			}
			if ( in_array( $rule['phase'], array( 'bogo', 'cart' ), true ) && $ctx->individual_use && empty( $rule['with_individual_use'] ) ) {
				$this->skip( $rule, 'individual_use_coupon' );
				continue;
			}
			list( $ok, $fail ) = Conditions::evaluate( $rule['conditions'], $ctx );
			if ( ! $ok ) {
				$this->skip( $rule, 'condition:' . $fail );
				continue;
			}
			if ( in_array( $rule['phase'], array( 'item', 'tiers', 'bogo', 'cart' ), true ) ) {
				$keys = $this->matching( $rule, false );
				if ( ! $keys ) {
					$this->skip( $rule, 'no_matching_items' );
					continue;
				}
				$matches[ $id ] = $keys;
			}
			$eligible[] = $rule;
		}

		// 2. exclusive_all: the first candidate (phase/priority order) that actually gives a discount wins alone.
		$final = $eligible;
		foreach ( $eligible as $rule ) {
			if ( 'exclusive_all' !== $rule['stack'] || in_array( $rule['phase'], array( 'shipping', 'gift' ), true ) ) {
				continue;
			}
			$probe = $this->pipeline( array( $rule ), $matches, false );
			if ( $probe > self::EPS ) {
				$final = array( $rule );
				foreach ( $eligible as $other ) {
					if ( (int) $other['id'] === (int) $rule['id'] ) {
						continue;
					}
					if ( in_array( $other['phase'], array( 'shipping', 'gift' ), true ) ) {
						$final[] = $other;
					} else {
						$this->skip( $other, 'exclusive_all:' . (int) $rule['id'] );
					}
				}
				break;
			}
		}

		// 3. Real run.
		$this->pipeline( $final, $matches, true );
		$this->guards();
		return $this->result();
	}

	/**
	 * Run the phases. Returns the total discount (for exclusive_all probing).
	 *
	 * @param array $rules   Eligible rules in phase/priority order.
	 * @param array $matches rule id => matching line keys.
	 * @param bool  $record  Write the trace.
	 */
	private function pipeline( array $rules, array $matches, bool $record ): float {
		$this->orig     = array();
		$this->price    = array();
		$this->item     = array();
		$this->coupon   = array();
		$this->consumed = array();
		$this->ship     = null;
		$this->gifts    = array();
		foreach ( $this->ctx->lines as $key => $l ) {
			$this->orig[ $key ]  = $l['price'];
			$this->price[ $key ] = $l['price'];
			$this->item[ $key ]  = array();
		}

		$by_phase = array_fill_keys( RuleSchema::PHASES, array() );
		foreach ( $rules as $rule ) {
			$by_phase[ $rule['phase'] ][] = $rule;
		}

		foreach ( RuleSchema::PHASES as $phase ) {
			if ( ! $by_phase[ $phase ] ) {
				continue;
			}
			switch ( $phase ) {
				case 'item':
				case 'tiers':
					$this->line_phase( $by_phase[ $phase ], $matches, $record );
					break;
				case 'bogo':
					$this->coupon_phase( $by_phase[ $phase ], $matches, $record, 'bogo' );
					break;
				case 'cart':
					$this->coupon_phase( $by_phase[ $phase ], $matches, $record, 'cart' );
					break;
				case 'shipping':
					$this->shipping_phase( $by_phase[ $phase ], $record );
					break;
				case 'gift':
					$this->gift_phase( $by_phase[ $phase ], $record );
					break;
			}
		}
		return $this->total_discount();
	}

	/* ------------------------------------------------------------------ phases */

	private function line_phase( array $rules, array $matches, bool $record ): void {
		$strategy = $this->opts['line_strategy'];
		$cands    = array();
		$blocked  = 0;
		foreach ( $rules as $rule ) {
			$id = (int) $rule['id'];
			if ( $blocked ) {
				$record && $this->skip( $rule, 'exclusive_phase:' . $blocked );
				continue;
			}
			$new = 'tiers' === $rule['type'] ? $this->tier_prices( $rule, $matches[ $id ] ) : $this->product_prices( $rule, $matches[ $id ] );
			$new = array_filter(
				$new,
				function ( $p, $key ) {
					return $p < $this->price[ $key ] - self::EPS;
				},
				ARRAY_FILTER_USE_BOTH
			);
			if ( ! $new ) {
				$record && $this->skip( $rule, $this->no_effect_reason( $rule, $matches[ $id ] ) );
				continue;
			}
			if ( 'sum' === $strategy ) {
				// Compound: apply now so the next rule sees the reduced price.
				foreach ( $new as $key => $p ) {
					$this->item[ $key ][ $id ] = ( $this->item[ $key ][ $id ] ?? 0 ) + ( $this->price[ $key ] - $p );
					$this->price[ $key ]       = $p;
				}
				$record && $this->apply( $rule, 'applied' );
			} else {
				$cands[] = array( $rule, $new );
			}
			if ( 'exclusive_phase' === $rule['stack'] ) {
				$blocked = $id;
			}
		}
		if ( 'sum' === $strategy || ! $cands ) {
			return;
		}

		$won    = array();
		$before = $this->price;
		foreach ( array_keys( $this->price ) as $key ) {
			$best = null;
			foreach ( $cands as $c ) {
				if ( ! isset( $c[1][ $key ] ) ) {
					continue;
				}
				if ( null === $best || ( 'best' === $strategy && $c[1][ $key ] < $best[1] - self::EPS ) ) {
					$best = array( (int) $c[0]['id'], $c[1][ $key ] );
					if ( 'first' === $strategy ) {
						break;
					}
				}
			}
			if ( $best ) {
				$this->item[ $key ][ $best[0] ] = ( $this->item[ $key ][ $best[0] ] ?? 0 ) + ( $before[ $key ] - $best[1] );
				$this->price[ $key ]            = $best[1];
				$won[ $best[0] ]                = true;
			}
		}
		if ( $record ) {
			foreach ( $cands as $c ) {
				if ( isset( $won[ (int) $c[0]['id'] ] ) ) {
					$this->apply( $c[0], 'applied' );
				} else {
					$this->skip( $c[0], 'first' === $strategy ? 'not_first_match' : 'not_best_price' );
				}
			}
		}
	}

	private function coupon_phase( array $rules, array $matches, bool $record, string $type ): void {
		$blocked = 0;
		foreach ( $rules as $rule ) {
			$id = (int) $rule['id'];
			if ( $blocked ) {
				$record && $this->skip( $rule, 'exclusive_phase:' . $blocked );
				continue;
			}
			$amounts = 'bogo' === $type ? $this->bogo_amounts( $rule, $matches[ $id ] ) : $this->cart_amounts( $rule, $matches[ $id ] );
			$amounts = array_filter(
				$amounts,
				static function ( $a ) {
					return $a > self::EPS;
				}
			);
			if ( ! $amounts ) {
				$record && $this->skip( $rule, $this->no_effect_reason( $rule, $matches[ $id ] ) );
				continue;
			}
			$this->coupon[ $id ] = $amounts;
			$record && $this->apply( $rule, 'applied' );
			if ( 'exclusive_phase' === $rule['stack'] ) {
				$blocked = $id;
			}
		}
	}

	private function shipping_phase( array $rules, bool $record ): void {
		$best    = null;
		$blocked = 0;
		foreach ( $rules as $rule ) {
			if ( $blocked ) {
				$record && $this->skip( $rule, 'exclusive_phase:' . $blocked );
				continue;
			}
			$s     = $rule['shipping'];
			$value = 'free' === $s['type'] ? 100.0 : (float) $s['value'];
			if ( $value <= 0 ) {
				$record && $this->skip( $rule, 'no_effect' );
				continue;
			}
			if ( null === $best || $value > $best['value'] + self::EPS ) {
				if ( $best && $record ) {
					$this->skip( $this->rules_by_id[ $best['rule'] ], 'not_best_price' );
				}
				$best = array(
					'rule'    => (int) $rule['id'],
					'type'    => $value >= 100 ? 'free' : 'percent',
					'value'   => $value,
					'methods' => $s['methods'],
					'label'   => $this->label( $rule ),
				);
				$record && $this->apply( $rule, 'applied' );
			} else {
				$record && $this->skip( $rule, 'not_best_price' );
			}
			if ( 'exclusive_phase' === $rule['stack'] ) {
				$blocked = (int) $rule['id'];
			}
		}
		$this->ship = $best;
	}

	private function gift_phase( array $rules, bool $record ): void {
		$blocked = 0;
		foreach ( $rules as $rule ) {
			if ( $blocked ) {
				$record && $this->skip( $rule, 'exclusive_phase:' . $blocked );
				continue;
			}
			$this->gifts[ (int) $rule['id'] ] = array(
				'rule'       => (int) $rule['id'],
				'product_id' => (int) $rule['gift']['product_id'],
				'qty'        => (int) $rule['gift']['qty'],
				'label'      => $this->label( $rule ),
			);
			$record && $this->apply( $rule, 'applied' );
			if ( 'exclusive_phase' === $rule['stack'] ) {
				$blocked = (int) $rule['id'];
			}
		}
	}

	/* ------------------------------------------------------------------ rule math */

	/** @return array<string,float> key => new unit price */
	private function product_prices( array $rule, array $keys ): array {
		$out = array();
		foreach ( $keys as $key ) {
			$out[ $key ] = $this->adjust( $this->price[ $key ], $rule['discount']['type'], (float) $rule['discount']['value'] );
		}
		return $out;
	}

	/** @return array<string,float> key => new unit price */
	private function tier_prices( array $rule, array $keys ): array {
		$cfg   = $rule['tiers'];
		$tiers = $cfg['tiers'];
		if ( ! $tiers ) {
			return array();
		}
		// Group lines by counting scope.
		$groups = array();
		foreach ( $keys as $key ) {
			$l = $this->ctx->lines[ $key ];
			switch ( $cfg['count'] ) {
				case 'product':
					$g = 'p' . $l['product_id'];
					break;
				case 'set':
					$g = 'set';
					break;
				default:
					$g = 'l' . $key;
			}
			$groups[ $g ][] = $key;
		}
		$out = array();
		foreach ( $groups as $group_keys ) {
			$count = 0;
			foreach ( $group_keys as $key ) {
				$count += $this->ctx->lines[ $key ]['qty'];
			}
			if ( 'bulk' === $cfg['mode'] ) {
				$tier = self::tier_for( $tiers, $count );
				if ( ! $tier ) {
					continue;
				}
				foreach ( $group_keys as $key ) {
					$out[ $key ] = $this->adjust( $this->price[ $key ], $tier['type'], (float) $tier['value'] );
				}
				continue;
			}
			// Tiered: every unit position gets the band it falls in; the line price is the average.
			$pos = 0;
			foreach ( $group_keys as $key ) {
				$qty = $this->ctx->lines[ $key ]['qty'];
				if ( $qty <= 0 ) {
					continue;
				}
				$total = 0.0;
				for ( $n = 1; $n <= $qty; $n++ ) {
					$tier   = self::tier_for( $tiers, $pos + $n );
					$total += $tier ? $this->adjust( $this->price[ $key ], $tier['type'], (float) $tier['value'] ) : $this->price[ $key ];
				}
				$pos        += $qty;
				$out[ $key ] = $total / $qty;
			}
		}
		return $out;
	}

	private static function tier_for( array $tiers, int $count ): ?array {
		$found = null;
		foreach ( $tiers as $t ) {
			if ( $count >= (int) $t['min'] ) {
				$found = $t;
			}
		}
		return $found;
	}

	/** New unit price for an adjustment (never above the current price, never below 0). */
	private function adjust( float $price, string $type, float $value ): float {
		switch ( $type ) {
			case 'percent':
				$new = $price * ( 1 - min( 100.0, $value ) / 100 );
				break;
			case 'fixed':
				$new = $price - $value * $this->ctx->rate;
				break;
			case 'price':
				$new = min( $price, $value * $this->ctx->rate );
				break;
			default:
				$new = $price;
		}
		return max( 0.0, min( $price, $new ) );
	}

	/**
	 * Buy X get Y: rewards are the cheapest available units of the "get" set, triggers the most expensive
	 * remaining units of the "buy" set. A unit is used once across all BOGO rules.
	 *
	 * @return array<string,float> key => discount for the line
	 */
	private function bogo_amounts( array $rule, array $buy_keys ): array {
		$b        = $rule['bogo'];
		$get_keys = 'same' === $b['get'] ? $buy_keys : $this->matching( $rule, true );
		if ( ! $get_keys ) {
			return array();
		}
		$avail = array();
		foreach ( array_unique( array_merge( $buy_keys, $get_keys ) ) as $key ) {
			$avail[ $key ] = max( 0, $this->ctx->lines[ $key ]['qty'] - ( $this->consumed[ $key ] ?? 0 ) );
		}
		$by_price_asc = function ( $a, $b ) {
			return array( $this->price[ $a ], $a ) <=> array( $this->price[ $b ], $b );
		};
		usort( $get_keys, $by_price_asc );
		usort( $buy_keys, $by_price_asc );
		$buy_desc = array_reverse( $buy_keys );

		$rewards = array(); // key => units.
		$used    = array(); // key => units (rewards + triggers).
		$apps    = 0;
		while ( ! $b['max_apps'] || $apps < $b['max_apps'] ) {
			$trial  = $avail;
			$r_take = array();
			$need   = (int) $b['get_qty'];
			foreach ( $get_keys as $key ) {
				while ( $need > 0 && $trial[ $key ] > 0 ) {
					$trial[ $key ]--;
					$r_take[ $key ] = ( $r_take[ $key ] ?? 0 ) + 1;
					$need--;
				}
			}
			if ( $need > 0 ) {
				break;
			}
			$need   = (int) $b['buy_qty'];
			$t_take = array();
			foreach ( $buy_desc as $key ) {
				while ( $need > 0 && $trial[ $key ] > 0 ) {
					$trial[ $key ]--;
					$t_take[ $key ] = ( $t_take[ $key ] ?? 0 ) + 1;
					$need--;
				}
			}
			if ( $need > 0 ) {
				break;
			}
			$avail = $trial;
			foreach ( $r_take as $key => $n ) {
				$rewards[ $key ] = ( $rewards[ $key ] ?? 0 ) + $n;
				$used[ $key ]    = ( $used[ $key ] ?? 0 ) + $n;
			}
			foreach ( $t_take as $key => $n ) {
				$used[ $key ] = ( $used[ $key ] ?? 0 ) + $n;
			}
			$apps++;
		}
		if ( ! $rewards ) {
			return array();
		}
		foreach ( $used as $key => $n ) {
			$this->consumed[ $key ] = ( $this->consumed[ $key ] ?? 0 ) + $n;
		}
		$out = array();
		$d   = $this->ctx->decimals;
		foreach ( $rewards as $key => $n ) {
			$unit = $this->price[ $key ];
			switch ( $b['discount_type'] ) {
				case 'percent':
					$per = $unit * min( 100.0, (float) $b['value'] ) / 100;
					break;
				case 'fixed':
					$per = min( $unit, (float) $b['value'] * $this->ctx->rate );
					break;
				default:
					$per = $unit;
			}
			$out[ $key ] = min( $this->line_base( $key ), round( $per * $n, $d ) );
		}
		return $out;
	}

	/** @return array<string,float> key => discount for the line */
	private function cart_amounts( array $rule, array $keys ): array {
		$bases = array();
		foreach ( $keys as $key ) {
			$base = $this->line_base( $key );
			if ( $base > self::EPS ) {
				$bases[ $key ] = $base;
			}
		}
		$sum = array_sum( $bases );
		if ( $sum <= self::EPS ) {
			return array();
		}
		$d = $this->ctx->decimals;
		if ( 'percent' === $rule['discount']['type'] ) {
			$total = round( $sum * min( 100.0, (float) $rule['discount']['value'] ) / 100, $d );
		} else {
			$total = round( min( $sum, (float) $rule['discount']['value'] * $this->ctx->rate ), $d );
		}
		return self::allocate( $total, $bases, $d, $bases );
	}

	/** What is still discountable on a line: price × qty minus coupon amounts already allocated. */
	private function line_base( string $key ): float {
		$base = $this->price[ $key ] * $this->ctx->lines[ $key ]['qty'];
		foreach ( $this->coupon as $lines ) {
			$base -= $lines[ $key ] ?? 0;
		}
		return max( 0.0, $base );
	}

	/**
	 * Proportional allocation rounded per line; the remainder goes to the largest line.
	 *
	 * @param float $total   Amount to allocate.
	 * @param array $weights key => weight.
	 * @param int   $d       Decimals.
	 * @param array $caps    key => max per line.
	 * @return array<string,float>
	 */
	public static function allocate( float $total, array $weights, int $d, array $caps = array() ): array {
		$sum = array_sum( $weights );
		if ( $total <= 0 || $sum <= 0 ) {
			return array();
		}
		$out = array();
		foreach ( $weights as $key => $w ) {
			$cap         = $caps[ $key ] ?? INF;
			$out[ $key ] = round( min( $cap, $total * $w / $sum ), $d );
		}
		$diff = round( $total - array_sum( $out ), $d );
		if ( abs( $diff ) > self::EPS ) {
			arsort( $weights );
			foreach ( array_keys( $weights ) as $key ) {
				$cap  = $caps[ $key ] ?? INF;
				$next = round( max( 0.0, min( $cap, $out[ $key ] + $diff ) ), $d );
				$diff = round( $diff - ( $next - $out[ $key ] ), $d );
				$out[ $key ] = $next;
				if ( abs( $diff ) <= self::EPS ) {
					break;
				}
			}
		}
		return $out;
	}

	/* ------------------------------------------------------------------ guards */

	private function guards(): void {
		$d = $this->ctx->decimals;

		// Per-rule max discount.
		foreach ( $this->rule_totals() as $id => $total ) {
			$cap = (float) ( $this->rules_by_id[ $id ]['max_discount'] ?? 0 ) * $this->ctx->rate;
			if ( $cap > 0 && $total > $cap + self::EPS ) {
				$this->scale_rule( $id, $cap / $total );
				$this->note( $id, 'capped' );
			}
		}

		// Per-order max (% of the original subtotal).
		$pct = (float) $this->opts['max_order_percent'];
		if ( $pct > 0 ) {
			$orig_total = 0.0;
			foreach ( $this->ctx->lines as $key => $l ) {
				$orig_total += $l['gift'] ? 0 : $this->orig[ $key ] * $l['qty'];
			}
			$limit = $orig_total * min( 100.0, $pct ) / 100;
			$all   = $this->total_discount();
			if ( $all > $limit + self::EPS && $all > 0 ) {
				foreach ( array_keys( $this->rule_totals() ) as $id ) {
					$this->scale_rule( $id, $limit / $all );
					$this->note( $id, 'order_cap' );
				}
			}
		}

		// Margin floor per line.
		$floor = max( 0.0, min( 100.0, (float) $this->opts['floor_percent'] ) );
		foreach ( $this->ctx->lines as $key => $l ) {
			if ( $l['qty'] <= 0 ) {
				continue;
			}
			$max_line = ( $this->orig[ $key ] - $this->orig[ $key ] * $floor / 100 ) * $l['qty'];
			$actual   = $this->line_discount( $key );
			$excess   = $actual - $max_line;
			if ( $excess <= 0.000001 ) {
				continue;
			}
			// Take back from coupon amounts (latest first), then from item adjustments (latest first).
			foreach ( array_reverse( array_keys( $this->coupon ), true ) as $id ) {
				if ( $excess <= 0 || empty( $this->coupon[ $id ][ $key ] ) ) {
					continue;
				}
				$take                        = min( $this->coupon[ $id ][ $key ], $excess );
				$this->coupon[ $id ][ $key ] = round( $this->coupon[ $id ][ $key ] - $take, $d );
				$excess                     -= $take;
				$this->note( $id, 'floor' );
			}
			foreach ( array_reverse( array_keys( $this->item[ $key ] ), true ) as $id ) {
				if ( $excess <= 0 ) {
					break;
				}
				$take                      = min( $this->item[ $key ][ $id ], $excess / $l['qty'] );
				$this->item[ $key ][ $id ] -= $take;
				$excess                   -= $take * $l['qty'];
				$this->note( $id, 'floor' );
			}
		}
	}

	/** @return array<int,float> rule id => total discount */
	private function rule_totals(): array {
		$tot = array();
		foreach ( $this->item as $key => $rules ) {
			foreach ( $rules as $id => $per ) {
				$tot[ $id ] = ( $tot[ $id ] ?? 0 ) + $per * $this->ctx->lines[ $key ]['qty'];
			}
		}
		foreach ( $this->coupon as $id => $lines ) {
			$tot[ $id ] = ( $tot[ $id ] ?? 0 ) + array_sum( $lines );
		}
		return $tot;
	}

	private function scale_rule( int $id, float $f ): void {
		$f = max( 0.0, min( 1.0, $f ) );
		foreach ( $this->item as $key => $rules ) {
			if ( isset( $rules[ $id ] ) ) {
				$this->item[ $key ][ $id ] = $rules[ $id ] * $f;
			}
		}
		if ( isset( $this->coupon[ $id ] ) ) {
			$d                   = $this->ctx->decimals;
			$current             = $this->coupon[ $id ];
			$this->coupon[ $id ] = self::allocate( round( array_sum( $current ) * $f, $d ), $current, $d, $current );
		}
	}

	private function line_discount( string $key ): float {
		$qty   = $this->ctx->lines[ $key ]['qty'];
		$total = array_sum( $this->item[ $key ] ) * $qty;
		foreach ( $this->coupon as $lines ) {
			$total += $lines[ $key ] ?? 0;
		}
		return $total;
	}

	private function total_discount(): float {
		return array_sum( $this->rule_totals() ) + ( $this->ship ? 0.000001 : 0 ) + ( $this->gifts ? 0.000001 : 0 );
	}

	/* ------------------------------------------------------------------ matching + trace */

	/**
	 * Line keys a rule targets (gifts and order bumps never match).
	 *
	 * @param bool $get_set BOGO "get" set instead of the targets.
	 * @return string[]
	 */
	private function matching( array $rule, bool $get_set ): array {
		$m    = $rule['match'];
		$t    = $rule['targets'];
		$inc  = $get_set ? $m['get_products'] : $m['products'];
		$cats = $get_set ? $m['get_categories'] : $m['categories'];
		$out  = array();
		foreach ( $this->ctx->lines as $key => $l ) {
			if ( $l['gift'] || $l['bump'] || $l['qty'] <= 0 ) {
				continue;
			}
			if ( ( $inc || $cats ) && ! ( isset( $inc[ $l['product_id'] ] ) || ( $l['variation_id'] && isset( $inc[ $l['variation_id'] ] ) ) || self::cat_hit( $l['categories'], $cats ) ) ) {
				continue;
			}
			if ( isset( $m['exclude_products'][ $l['product_id'] ] ) || ( $l['variation_id'] && isset( $m['exclude_products'][ $l['variation_id'] ] ) ) || self::cat_hit( $l['categories'], $m['exclude_categories'] ) ) {
				continue;
			}
			if ( ( $t['exclude_sale'] && $l['on_sale'] ) || ( $t['exclude_subscriptions'] && $l['subscription'] ) ) {
				continue;
			}
			$out[] = (string) $key;
		}
		return $out;
	}

	private static function cat_hit( array $cats, array $map ): bool {
		if ( ! $map ) {
			return false;
		}
		foreach ( $cats as $c ) {
			if ( isset( $map[ $c ] ) ) {
				return true;
			}
		}
		return false;
	}

	private function no_effect_reason( array $rule, array $keys ): string {
		if ( 'bogo' === $rule['type'] ) {
			return 'quantity_not_reached';
		}
		if ( 'tiers' === $rule['type'] ) {
			return 'quantity_not_reached';
		}
		return 'no_effect';
	}

	private function label( array $rule ): string {
		return '' !== (string) ( $rule['label'] ?? '' ) ? (string) $rule['label'] : (string) $rule['name'];
	}

	private function skip( array $rule, string $reason ): void {
		$this->trace[ (int) $rule['id'] ] = array(
			'id'     => (int) $rule['id'],
			'name'   => (string) $rule['name'],
			'phase'  => (string) ( $rule['phase'] ?? RuleSchema::phase_of( (string) $rule['type'] ) ),
			'status' => 'skipped',
			'reason' => $reason,
			'amount' => 0.0,
		);
	}

	private function apply( array $rule, string $reason ): void {
		$this->trace[ (int) $rule['id'] ] = array(
			'id'     => (int) $rule['id'],
			'name'   => (string) $rule['name'],
			'phase'  => (string) $rule['phase'],
			'status' => 'applied',
			'reason' => $reason,
			'amount' => 0.0,
		);
	}

	private function note( int $id, string $reason ): void {
		if ( isset( $this->trace[ $id ] ) && false === strpos( $this->trace[ $id ]['reason'], $reason ) ) {
			$this->trace[ $id ]['reason'] .= ',' . $reason;
		}
	}

	private function result(): array {
		$d       = $this->ctx->decimals;
		$lines   = array();
		$savings = 0.0;
		$amounts = array();
		foreach ( $this->ctx->lines as $key => $l ) {
			$per          = array_sum( $this->item[ $key ] );
			// Round only what a rule changed: shops may enter prices with more decimals than they show.
			$price        = $per > self::EPS ? round( max( 0.0, $this->orig[ $key ] - $per ), $d ) : $this->orig[ $key ];
			$lines[ $key ] = array(
				'orig'  => $this->orig[ $key ],
				'price' => min( $this->orig[ $key ], $price ),
				'rules' => array_filter(
					$this->item[ $key ],
					static function ( $v ) {
						return $v > self::EPS;
					}
				),
			);
			$line_saving = ( $this->orig[ $key ] - $lines[ $key ]['price'] ) * $l['qty'];
			$savings    += $line_saving;
			// Attribute the rounded line saving to the rules in proportion to their share.
			if ( $per > self::EPS ) {
				foreach ( $lines[ $key ]['rules'] as $id => $v ) {
					$amounts[ $id ] = ( $amounts[ $id ] ?? 0 ) + $line_saving * $v / $per;
				}
			}
		}
		$coupons = array();
		foreach ( $this->coupon as $id => $l ) {
			$l = array_filter(
				array_map(
					static function ( $v ) use ( $d ) {
						return round( $v, $d );
					},
					$l
				),
				static function ( $v ) {
					return $v > self::EPS;
				}
			);
			if ( ! $l ) {
				$this->note( $id, 'zeroed' );
				continue;
			}
			$rule           = $this->rules_by_id[ $id ];
			$total          = round( array_sum( $l ), $d );
			$coupons[ $id ] = array(
				'rule'  => $id,
				'label' => $this->label( $rule ),
				'type'  => (string) $rule['type'],
				'lines' => $l,
				'total' => $total,
			);
			$savings       += $total;
			$amounts[ $id ] = ( $amounts[ $id ] ?? 0 ) + $total;
		}
		$applied = array();
		foreach ( $this->trace as $id => &$entry ) {
			if ( 'applied' !== $entry['status'] ) {
				continue;
			}
			$entry['amount'] = round( $amounts[ $id ] ?? 0, $d );
			$rule            = $this->rules_by_id[ $id ];
			$is_effect       = $entry['amount'] > 0 || in_array( $rule['phase'], array( 'shipping', 'gift' ), true );
			if ( ! $is_effect ) {
				$entry['status'] = 'skipped';
				continue;
			}
			$applied[ $id ] = array(
				'name'   => (string) $rule['name'],
				'label'  => $this->label( $rule ),
				'phase'  => (string) $rule['phase'],
				'type'   => (string) $rule['type'],
				'amount' => $entry['amount'],
			);
		}
		unset( $entry );
		return array(
			'lines'    => $lines,
			'coupons'  => $coupons,
			'shipping' => $this->ship,
			'gifts'    => $this->gifts,
			'applied'  => $applied,
			'trace'    => array_values( $this->trace ),
			'savings'  => round( $savings, $d ),
		);
	}
}
