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
