<?php
/**
 * Commission rule resolution + line commission maths (pure, no WordPress calls).
 *
 * Resolution order per order line (first active match wins):
 *   0. product / category "exclude" rule  → hard stop, commission 0
 *   (renewal orders: the dedicated renewal rule, when configured)
 *   1. affiliate_product   (variation first, then parent product)
 *   2. affiliate_category  (deepest term → priority → highest/lowest commission → lowest id)
 *   3. affiliate           (per-affiliate override)
 *   4. group               (the affiliate's group)
 *   5. product             (store-wide, variation first, then parent)
 *   6. category            (store-wide, same tie-break as 2)
 *   7. global              (default)
 *
 * A rule is an array:
 *   id (int|string), scope, affiliate_id, group_id, object_id, rate_type ('percent'|'flat'), rate (float),
 *   exclude (bool), applies_to ('all'|'renewal'|'first_order'), priority (int), active (bool).
 *
 * A line is an array:
 *   item_id, product_id (parent), variation_id (0 when simple), qty, base (commissionable amount),
 *   categories ([term_id => depth], depth 0 = top level). product_id 0 = non-product line (shipping/fees).
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Affiliates;

defined( 'ABSPATH' ) || exit;

final class CommissionResolver {

	const SCOPES = array( 'affiliate_product', 'affiliate_category', 'affiliate', 'group', 'product', 'category', 'global' );

	const PERCENT = 'percent';
	const FLAT    = 'flat';

	/** @var array[] */
	private $rules;

	/** @var array */
	private $ctx;

	/**
	 * @param array[] $rules All candidate rules (any scope; inactive ones are ignored).
	 * @param array   $ctx {
	 *   @type int    $affiliate_id
	 *   @type int    $group_id
	 *   @type bool   $is_renewal
	 *   @type bool   $first_order    Customer's first order (rules with applies_to=first_order).
	 *   @type array|null $renewal_rule ['rate_type','rate'] used for renewal lines (after exclusions).
	 *   @type string $tie_break      'highest' (default) | 'lowest' for category ties.
	 *   @type int    $decimals       Rounding (default 2).
	 * }
	 */
	public function __construct( array $rules, array $ctx = array() ) {
		$this->ctx   = array_merge(
			array(
				'affiliate_id' => 0,
				'group_id'     => 0,
				'is_renewal'   => false,
				'first_order'  => false,
				'renewal_rule' => null,
				'tie_break'    => 'highest',
				'decimals'     => 2,
			),
			$ctx
		);
		$this->rules = array();
		foreach ( $rules as $rule ) {
			$rule = self::normalize_rule( (array) $rule );
			if ( $rule['active'] && $this->applies( $rule ) ) {
				$this->rules[] = $rule;
			}
		}
	}

	public static function normalize_rule( array $r ): array {
		$r = array_merge(
			array(
				'id'           => 0,
				'scope'        => 'global',
				'affiliate_id' => 0,
				'group_id'     => 0,
				'object_id'    => 0,
				'rate_type'    => self::PERCENT,
				'rate'         => 0.0,
				'exclude'      => false, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- 'exclude' is a commission-rule flag in a plain array, not a WP_Query/get_posts() argument.
				'applies_to'   => 'all',
				'priority'     => 0,
				'active'       => true,
			),
			$r
		);
		$r['scope']        = in_array( $r['scope'], self::SCOPES, true ) ? $r['scope'] : 'global';
		$r['affiliate_id'] = (int) $r['affiliate_id'];
		$r['group_id']     = (int) $r['group_id'];
		$r['object_id']    = (int) $r['object_id'];
		$r['rate_type']    = self::FLAT === $r['rate_type'] ? self::FLAT : self::PERCENT;
		$r['rate']         = max( 0.0, (float) $r['rate'] );
		$r['exclude']      = (bool) $r['exclude']; // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- 'exclude' is a commission-rule flag in a plain array, not a WP_Query/get_posts() argument.
		$r['priority']     = (int) $r['priority'];
		$r['active']       = (bool) $r['active'];
		$r['applies_to']   = in_array( $r['applies_to'], array( 'all', 'renewal', 'first_order' ), true ) ? $r['applies_to'] : 'all';
		return $r;
	}

	private function applies( array $rule ): bool {
		if ( 'renewal' === $rule['applies_to'] ) {
			return (bool) $this->ctx['is_renewal'];
		}
		if ( 'first_order' === $rule['applies_to'] ) {
			return (bool) $this->ctx['first_order'] && ! $this->ctx['is_renewal'];
		}
		return true;
	}

	/**
	 * Resolve the rule for one line.
	 *
	 * @return array{rule: array|null, scope: string, excluded: bool}
	 */
	public function resolve( array $line ): array {
		$line = self::normalize_line( $line );
		$aff  = (int) $this->ctx['affiliate_id'];
		$grp  = (int) $this->ctx['group_id'];
		$ids  = $this->product_ids( $line );
		$cats = $line['categories'];

		// 0. Hard-stop exclusions (store-wide product/category flags).
		if ( $line['product_id'] > 0 ) {
			foreach ( $this->rules as $r ) {
				if ( ! $r['exclude'] ) {
					continue;
				}
				if ( ( 'product' === $r['scope'] && in_array( $r['object_id'], $ids, true ) )
					|| ( 'category' === $r['scope'] && isset( $cats[ $r['object_id'] ] ) ) ) {
					return array( 'rule' => $r, 'scope' => $r['scope'], 'excluded' => true );
				}
			}
		}

		// Renewal-specific rate replaces every rate (exclusions still apply).
		if ( $this->ctx['is_renewal'] && is_array( $this->ctx['renewal_rule'] ) ) {
			$r = self::normalize_rule( array_merge( array( 'id' => 'renewal', 'scope' => 'global' ), $this->ctx['renewal_rule'] ) );
			return array( 'rule' => $r, 'scope' => 'renewal', 'excluded' => false );
		}

		if ( $aff > 0 && $line['product_id'] > 0 ) {
			// 1. affiliate + product: exact variation first, then parent.
			foreach ( $ids as $pid ) {
				$r = $this->best(
					function ( $r ) use ( $aff, $pid ) {
						return 'affiliate_product' === $r['scope'] && $r['affiliate_id'] === $aff && $r['object_id'] === $pid;
					}
				);
				if ( $r ) {
					return array( 'rule' => $r, 'scope' => 'affiliate_product', 'excluded' => false );
				}
			}
			// 2. affiliate + category.
			$r = $this->best_category( 'affiliate_category', $cats, $line, $aff );
			if ( $r ) {
				return array( 'rule' => $r, 'scope' => 'affiliate_category', 'excluded' => false );
			}
		}

		// 3. affiliate override.
		if ( $aff > 0 ) {
			$r = $this->best(
				function ( $r ) use ( $aff ) {
					return 'affiliate' === $r['scope'] && $r['affiliate_id'] === $aff;
				}
			);
			if ( $r ) {
				return array( 'rule' => $r, 'scope' => 'affiliate', 'excluded' => false );
			}
		}

		// 4. group.
		if ( $grp > 0 ) {
			$r = $this->best(
				function ( $r ) use ( $grp ) {
					return 'group' === $r['scope'] && $r['group_id'] === $grp;
				}
			);
			if ( $r ) {
				return array( 'rule' => $r, 'scope' => 'group', 'excluded' => false );
			}
		}

		if ( $line['product_id'] > 0 ) {
			// 5. store-wide product.
			foreach ( $ids as $pid ) {
				$r = $this->best(
					function ( $r ) use ( $pid ) {
						return 'product' === $r['scope'] && $r['object_id'] === $pid;
					}
				);
				if ( $r ) {
					return array( 'rule' => $r, 'scope' => 'product', 'excluded' => false );
				}
			}
			// 6. store-wide category.
			$r = $this->best_category( 'category', $cats, $line, 0 );
			if ( $r ) {
				return array( 'rule' => $r, 'scope' => 'category', 'excluded' => false );
			}
		}

		// 7. global.
		$r = $this->best(
			function ( $r ) {
				return 'global' === $r['scope'];
			}
		);
		return array( 'rule' => $r, 'scope' => $r ? 'global' : 'none', 'excluded' => false );
	}

	/** Commission for one line under a rule (unrounded inputs, rounded output). */
	public function amount( array $line, ?array $rule ): float {
		$line = self::normalize_line( $line );
		if ( ! $rule || ! empty( $rule['exclude'] ) || $line['base'] <= 0 ) {
			return 0.0;
		}
		if ( self::FLAT === $rule['rate_type'] ) {
			$qty    = $line['qty'] > 0 ? $line['qty'] : 1;
			$amount = (float) $rule['rate'] * $qty;
			// A flat commission never exceeds the commissionable amount of the line.
			$amount = min( $amount, $line['base'] );
		} else {
			$amount = $line['base'] * (float) $rule['rate'] / 100;
		}
		return round( max( 0.0, $amount ), (int) $this->ctx['decimals'] );
	}

	/**
	 * Resolve + compute every line.
	 *
	 * @param array[] $lines
	 * @return array{lines: array[], base: float, amount: float}
	 */
	public function calculate( array $lines ): array {
		$out    = array();
		$base   = 0.0;
		$amount = 0.0;
		foreach ( $lines as $line ) {
			$line       = self::normalize_line( $line );
			$res        = $this->resolve( $line );
			$commission = $this->amount( $line, $res['excluded'] ? null : $res['rule'] );
			$out[]      = array(
				'item_id'    => $line['item_id'],
				'product_id' => $line['variation_id'] ? $line['variation_id'] : $line['product_id'],
				'qty'        => $line['qty'],
				'base'       => round( $line['base'], (int) $this->ctx['decimals'] ),
				'scope'      => $res['scope'],
				'rule_id'    => $res['rule'] ? (string) $res['rule']['id'] : '',
				'rate_type'  => $res['rule'] ? $res['rule']['rate_type'] : '',
				'rate'       => $res['rule'] && ! $res['excluded'] ? (float) $res['rule']['rate'] : 0.0,
				'excluded'   => $res['excluded'],
				'commission' => $commission,
			);
			$base   += $line['base'];
			$amount += $commission;
		}
		return array(
			'lines'  => $out,
			'base'   => round( $base, (int) $this->ctx['decimals'] ),
			'amount' => round( $amount, (int) $this->ctx['decimals'] ),
		);
	}

	public static function normalize_line( array $l ): array {
		$l = array_merge(
			array(
				'item_id'      => 0,
				'product_id'   => 0,
				'variation_id' => 0,
				'qty'          => 1,
				'base'         => 0.0,
				'categories'   => array(),
			),
			$l
		);
		$cats = array();
		foreach ( (array) $l['categories'] as $term => $depth ) {
			$cats[ (int) $term ] = max( 0, (int) $depth );
		}
		$l['item_id']      = (int) $l['item_id'];
		$l['product_id']   = (int) $l['product_id'];
		$l['variation_id'] = (int) $l['variation_id'];
		$l['qty']          = max( 0, (float) $l['qty'] );
		$l['base']         = (float) $l['base'];
		$l['categories']   = $cats;
		return $l;
	}

	/** [variation_id, parent_id] or [product_id]. */
	private function product_ids( array $line ): array {
		$ids = array();
		if ( $line['variation_id'] > 0 ) {
			$ids[] = $line['variation_id'];
		}
		if ( $line['product_id'] > 0 && ! in_array( $line['product_id'], $ids, true ) ) {
			$ids[] = $line['product_id'];
		}
		return $ids;
	}

	/** Highest priority, then lowest id, among matching rules. */
	private function best( callable $match ): ?array {
		$best = null;
		foreach ( $this->rules as $r ) {
			if ( $r['exclude'] || ! $match( $r ) ) {
				continue;
			}
			if ( null === $best || $r['priority'] > $best['priority'] || ( $r['priority'] === $best['priority'] && self::id_cmp( $r['id'], $best['id'] ) < 0 ) ) {
				$best = $r;
			}
		}
		return $best;
	}

	/** Category tie-break: deepest term, then priority, then highest (or lowest) commission, then lowest id. Never alphabetical. */
	private function best_category( string $scope, array $cats, array $line, int $aff ): ?array {
		$best = null;
		$bkey = null;
		$sign = 'lowest' === $this->ctx['tie_break'] ? -1 : 1;
		foreach ( $this->rules as $r ) {
			if ( $r['exclude'] || $scope !== $r['scope'] || ! isset( $cats[ $r['object_id'] ] ) ) {
				continue;
			}
			if ( 'affiliate_category' === $scope && $r['affiliate_id'] !== $aff ) {
				continue;
			}
			$key = array( $cats[ $r['object_id'] ], $r['priority'], $sign * $this->amount( $line, $r ) );
			if ( null === $best || self::key_cmp( $key, $bkey ) > 0 || ( 0 === self::key_cmp( $key, $bkey ) && self::id_cmp( $r['id'], $best['id'] ) < 0 ) ) {
				$best = $r;
				$bkey = $key;
			}
		}
		return $best;
	}

	private static function key_cmp( array $a, array $b ): int {
		foreach ( $a as $i => $v ) {
			if ( $v > $b[ $i ] ) {
				return 1;
			}
			if ( $v < $b[ $i ] ) {
				return -1;
			}
		}
		return 0;
	}

	/** Numeric ids sort numerically and before string ids (meta-derived ids like "p:12"). */
	private static function id_cmp( $a, $b ): int {
		$an = is_numeric( $a );
		$bn = is_numeric( $b );
		if ( $an && $bn ) {
			return (int) $a <=> (int) $b;
		}
		if ( $an !== $bn ) {
			return $an ? -1 : 1;
		}
		return strcmp( (string) $a, (string) $b );
	}
}
