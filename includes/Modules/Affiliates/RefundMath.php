<?php
/**
 * Proportional commission reversal for refunds (pure, no WordPress calls).
 *
 * - Refund with line items: per line, commission × refunded_qty / qty (or × refunded_total / base when qty is 0).
 * - Amount-only refund:     every line × refund_amount / order_total.
 * - Full refund (nothing left to refund): everything not yet reversed.
 * A line can never be reversed for more than its remaining (unreversed) commission.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Affiliates;

defined( 'ABSPATH' ) || exit;

final class RefundMath {

	/**
	 * @param array[] $lines  [ ['item_id','qty','base','commission','reversed'], ... ]  (reversed: positive, already taken back)
	 * @param array   $refund {
	 *   @type array $items       [ order_item_id => ['qty' => positive, 'total' => positive ex-tax], ... ]
	 *   @type float $amount      Gross refund amount.
	 *   @type float $order_total Gross order total.
	 *   @type float $remaining   Gross amount still refundable after this refund (<= 0 means fully refunded).
	 * }
	 * @param int     $decimals
	 * @return array{lines: array<int,float>, total: float, full: bool}
	 */
	public static function reversal( array $lines, array $refund, int $decimals = 2 ): array {
		$refund = array_merge(
			array(
				'items'       => array(),
				'amount'      => 0.0,
				'order_total' => 0.0,
				'remaining'   => 1.0,
			),
			$refund
		);
		$full   = (float) $refund['remaining'] <= 0.00001;
		$items  = array();
		foreach ( (array) $refund['items'] as $id => $it ) {
			$qty   = abs( (float) ( $it['qty'] ?? 0 ) );
			$total = abs( (float) ( $it['total'] ?? 0 ) );
			if ( $qty > 0 || $total > 0 ) {
				$items[ (int) $id ] = array( 'qty' => $qty, 'total' => $total );
			}
		}
		$ratio = (float) $refund['order_total'] > 0 ? min( 1.0, abs( (float) $refund['amount'] ) / (float) $refund['order_total'] ) : 0.0;

		$out   = array();
		$total = 0.0;
		foreach ( $lines as $line ) {
			$id         = (int) ( $line['item_id'] ?? 0 );
			$commission = max( 0.0, (float) ( $line['commission'] ?? 0 ) );
			$left       = max( 0.0, $commission - max( 0.0, (float) ( $line['reversed'] ?? 0 ) ) );
			if ( $left <= 0 ) {
				continue;
			}
			if ( $full ) {
				$share = $left;
			} elseif ( $items ) {
				if ( ! isset( $items[ $id ] ) ) {
					continue;
				}
				$qty  = (float) ( $line['qty'] ?? 0 );
				$base = (float) ( $line['base'] ?? 0 );
				if ( $items[ $id ]['qty'] > 0 && $qty > 0 ) {
					$share = $commission * min( 1.0, $items[ $id ]['qty'] / $qty );
				} elseif ( $base > 0 ) {
					$share = $commission * min( 1.0, $items[ $id ]['total'] / $base );
				} else {
					$share = 0.0;
				}
			} else {
				$share = $commission * $ratio;
			}
			$share = round( min( $left, $share ), $decimals );
			if ( $share > 0 ) {
				$out[ $id ] = $share;
				$total     += $share;
			}
		}
		return array(
			'lines' => $out,
			'total' => round( $total, $decimals ),
			'full'  => $full,
		);
	}

	/**
	 * Undo a void: what the commission is worth again, keeping real refunds taken back.
	 * The refunded part is spread over the lines by commission, because a void overwrites the per-line split.
	 *
	 * @param array[] $lines    Lines as in reversal(), plus 'id'.
	 * @param float   $refunded Commission taken back by real refunds (positive).
	 * @return array{amount: float, reversed: array<int,float>} reversed: line id => new reversed amount.
	 */
	public static function restore( array $lines, float $refunded, int $decimals = 2 ): array {
		$total = 0.0;
		foreach ( $lines as $line ) {
			$total += max( 0.0, (float) $line['commission'] );
		}
		$left     = min( $total, max( 0.0, $refunded ) );
		$amount   = round( $total - $left, $decimals );
		$rest     = $total;
		$reversed = array();
		foreach ( $lines as $line ) {
			$commission                      = max( 0.0, (float) $line['commission'] );
			$share                           = $rest > 0 ? min( $commission, round( $left * $commission / $rest, $decimals ) ) : 0.0;
			$reversed[ (int) $line['id'] ] = $share;
			$left                           -= $share;
			$rest                           -= $commission;
		}
		return array(
			'amount'   => $amount,
			'reversed' => $reversed,
		);
	}

	/**
	 * Is this commission void only because its order failed or was cancelled (so a later payment brings it back)?
	 *
	 * @param array[] $adjustments Adjustments of the referral, oldest first.
	 */
	public static function voided_by_order( array $adjustments ): bool {
		$last = '';
		foreach ( $adjustments as $a ) {
			if ( in_array( $a['type'] ?? '', array( 'void', 'restore' ), true ) ) {
				$last = $a['type'];
			}
		}
		return 'void' === $last;
	}

	/**
	 * A payout did not go through, so its commissions are unpaid again: what was taken back in the meantime comes off the
	 * commission itself, as for any unpaid one. Kept apart, a later refund would take it a second time.
	 *
	 * @param float   $amount      The commission.
	 * @param array[] $adjustments Its adjustments.
	 * @param int     $payout_id   The payout. What another payout already settled stays as it is.
	 * @return array{amount: float, types: array<int,string>} What is left of it; adjustment id => its new type.
	 */
	public static function fold( float $amount, array $adjustments, int $payout_id, int $decimals = 2 ): array {
		$ids = array();
		foreach ( $adjustments as $a ) {
			if ( 'clawback' === ( $a['type'] ?? '' ) && in_array( (int) ( $a['payout_id'] ?? 0 ), array( 0, $payout_id ), true ) ) {
				$amount               += (float) $a['amount'];
				$ids[ (int) $a['id'] ] = ! empty( $a['wc_refund_id'] ) ? 'refund' : ( (float) $a['amount'] > 0 ? 'restore' : 'void' );
			}
		}
		$amount = round( max( 0.0, $amount ), $decimals );
		$types  = array();
		foreach ( $ids as $id => $type ) {
			$types[ $id ] = 'refund' === $type && $amount > 0 ? 'partial_refund' : $type;
		}
		return array(
			'amount' => $amount,
			'types'  => $types,
		);
	}

	/**
	 * What was taken back from a paid commission only because its order was cancelled or failed, and not given back yet.
	 *
	 * @param array[] $adjustments Adjustments of the referral.
	 */
	public static function taken_by_order( array $adjustments, int $decimals = 2 ): float {
		$sum = 0.0;
		foreach ( $adjustments as $a ) {
			if ( 'clawback' === ( $a['type'] ?? '' ) && empty( $a['wc_refund_id'] ) ) {
				$sum -= (float) $a['amount'];
			}
		}
		return max( 0.0, round( $sum, $decimals ) );
	}

	/** Commission taken back by real WooCommerce refunds (positive). */
	public static function refunded( array $adjustments ): float {
		$sum = 0.0;
		foreach ( $adjustments as $a ) {
			if ( ! empty( $a['wc_refund_id'] ) ) {
				$sum += abs( (float) $a['amount'] );
			}
		}
		return $sum;
	}

	/**
	 * Net commission amount: original + adjustments (adjustments are negative for reversals), never below 0
	 * for the referral itself (clawbacks of paid commissions live in the balance, not on the referral).
	 */
	public static function net( float $original, array $adjustments, int $decimals = 2 ): float {
		$sum = $original;
		foreach ( $adjustments as $a ) {
			$sum += (float) $a;
		}
		return round( max( 0.0, $sum ), $decimals );
	}
}
