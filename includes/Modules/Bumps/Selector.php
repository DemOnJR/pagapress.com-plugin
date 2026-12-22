<?php
/**
 * Pure selection of the bumps to show in a slot, and validity checks for bumps already in the cart.
 *
 * Bump records (prepared by the module from posts + products):
 *   id int, config array (BumpConfig), offer_ids int[] (offer + parent), available bool (purchasable, in stock),
 *   in_cart bool (already accepted).
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Bumps;

defined( 'ABSPATH' ) || exit;

final class Selector {

	/** @var RulesEngine */
	private $engine;

	public function __construct( RulesEngine $engine ) {
		$this->engine = $engine;
	}

	/**
	 * Is the bump eligible right now (ignores slot)?
	 *
	 * @param array $bump    Bump record.
	 * @param array $context Rules context (bump/gift lines excluded).
	 * @param int   $now     Unix time.
	 */
	public function eligible( array $bump, array $context, int $now ): bool {
		$config = BumpConfig::from_meta( $bump['config'] ?? array() );
		if ( empty( $config['active'] ) || empty( $bump['available'] ) || empty( $config['offer_id'] ) ) {
			return false;
		}
		if ( ! BumpConfig::in_schedule( $config, $now ) ) {
			return false;
		}
		if ( ! empty( $config['exclude_in_cart'] ) && ! $this->engine->offer_not_in_cart( (array) ( $bump['offer_ids'] ?? array( $config['offer_id'] ) ), $context ) ) {
			return false;
		}
		if ( ! empty( $config['require_in_cart'] ) && $this->engine->offer_not_in_cart( (array) ( $bump['offer_ids'] ?? array( $config['offer_id'] ) ), $context ) ) {
			return false;
		}
		return $this->engine->matches( (array) $config['rules'], $context );
	}

	/**
	 * Bumps for a slot, sorted (accepted first, then priority ascending, then id), limited.
	 *
	 * @param array  $bumps   Bump records.
	 * @param string $slot    Slot id or BumpConfig::BLOCK (= every checkout slot).
	 * @param array  $context Rules context.
	 * @param int    $now     Unix time.
	 * @param int    $limit   Max bumps (0 = unlimited).
	 * @return array
	 */
	public function select( array $bumps, string $slot, array $context, int $now, int $limit ): array {
		$picked = array();
		foreach ( $bumps as $bump ) {
			$config = BumpConfig::from_meta( $bump['config'] ?? array() );
			if ( ! self::slot_matches( (string) $config['slot'], $slot ) ) {
				continue;
			}
			if ( $this->eligible( $bump, $context, $now ) ) {
				$bump['config'] = $config;
				$picked[]       = $bump;
			}
		}
		usort(
			$picked,
			static function ( $a, $b ) {
				$ia = empty( $a['in_cart'] ) ? 1 : 0;
				$ib = empty( $b['in_cart'] ) ? 1 : 0;
				if ( $ia !== $ib ) {
					return $ia <=> $ib;
				}
				$pa = (int) $a['config']['priority'];
				$pb = (int) $b['config']['priority'];
				return $pa === $pb ? ( (int) $a['id'] <=> (int) $b['id'] ) : ( $pa <=> $pb );
			}
		);
		return $limit > 0 ? array_slice( $picked, 0, $limit ) : $picked;
	}

	public static function slot_matches( string $bump_slot, string $slot ): bool {
		if ( BumpConfig::BLOCK === $slot ) {
			return BumpConfig::SIDE_CART !== $bump_slot;
		}
		return $bump_slot === $slot;
	}
}
