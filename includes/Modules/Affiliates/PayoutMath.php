<?php
/**
 * Payout maths + export formats (pure, no WordPress calls).
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Affiliates;

defined( 'ABSPATH' ) || exit;

final class PayoutMath {

	/**
	 * Net balance per affiliate from ledger rows (approved unpaid referrals are positive, unsettled clawbacks negative).
	 *
	 * @param array[] $rows [ ['affiliate_id' => int, 'amount' => float], ... ]
	 * @return array<int,float>
	 */
	public static function balances( array $rows, int $decimals = 2 ): array {
		$out = array();
		foreach ( $rows as $r ) {
			$id         = (int) ( $r['affiliate_id'] ?? 0 );
			$out[ $id ] = ( $out[ $id ] ?? 0.0 ) + (float) ( $r['amount'] ?? 0 );
		}
		foreach ( $out as $id => $v ) {
			$out[ $id ] = round( $v, $decimals );
		}
		return $out;
	}

	/**
	 * Rows per currency, the shop's own first. Money of two currencies is never added up.
	 *
	 * @param array[] $rows Rows with a 'currency'; an empty one means the shop's.
	 * @return array<string,array[]>
	 */
	public static function by_currency( array $rows, string $home ): array {
		$out = array( $home => array() );
		foreach ( $rows as $r ) {
			$currency           = strtoupper( trim( (string) ( $r['currency'] ?? '' ) ) );
			$out[ '' !== $currency ? $currency : $home ][] = $r;
		}
		return $out;
	}

	/**
	 * Amounts per currency of the rows in one of the given states.
	 *
	 * @param array[]  $rows     Rows with status, currency and amount.
	 * @param string[] $statuses Statuses to count.
	 * @return array<string,float> The shop's own currency is always there, and first.
	 */
	public static function sums( array $rows, array $statuses, string $home ): array {
		$out = array();
		foreach ( self::by_currency( $rows, $home ) as $currency => $list ) {
			$out[ $currency ] = 0.0;
			foreach ( $list as $r ) {
				$out[ $currency ] += in_array( $r['status'] ?? '', $statuses, true ) ? (float) $r['amount'] : 0.0;
			}
		}
		return $out;
	}

	/**
	 * Affiliates to include in a batch: positive net balance ≥ threshold. A negative balance carries forward.
	 *
	 * @param array<int,float> $balances
	 * @return array<int,float>
	 */
	public static function eligible( array $balances, float $threshold ): array {
		$out = array();
		foreach ( $balances as $id => $amount ) {
			if ( $id > 0 && $amount > 0 && $amount + 0.000001 >= $threshold ) {
				$out[ $id ] = $amount;
			}
		}
		arsort( $out );
		return $out;
	}

	/**
	 * PayPal Payouts / Mass Pay upload rows (no header row):
	 *   recipient email, amount, currency, unique id (customer id), note.
	 *
	 * @param array[] $payouts [ ['id','email','amount','currency','note'], ... ]
	 * @return array[]
	 */
	public static function paypal_rows( array $payouts, int $decimals = 2 ): array {
		$rows = array();
		foreach ( $payouts as $p ) {
			$rows[] = array(
				(string) ( $p['email'] ?? '' ),
				number_format( (float) ( $p['amount'] ?? 0 ), $decimals, '.', '' ),
				strtoupper( (string) ( $p['currency'] ?? '' ) ),
				'pagapress-aff-' . (int) ( $p['id'] ?? 0 ),
				substr( (string) ( $p['note'] ?? '' ), 0, 4000 ),
			);
		}
		return $rows;
	}

	/** RFC 4180 CSV with spreadsheet formula-injection protection. */
	public static function to_csv( array $rows ): string {
		$out = '';
		foreach ( $rows as $row ) {
			$cells = array();
			foreach ( $row as $cell ) {
				$cell = (string) $cell;
				if ( '' !== $cell && in_array( $cell[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) && ! is_numeric( $cell ) ) {
					$cell = "'" . $cell;
				}
				$cells[] = preg_match( '/[",\r\n]/', $cell ) ? '"' . str_replace( '"', '""', $cell ) . '"' : $cell;
			}
			$out .= implode( ',', $cells ) . "\r\n";
		}
		return $out;
	}

	/** Can a batch in this status still be marked paid? "processing" = its CSV was downloaded. */
	public static function can_mark_paid( string $batch_status ): bool {
		return in_array( $batch_status, array( 'draft', 'processing', 'partial' ), true );
	}

	/** Deterministic store-credit coupon code for a payout (idempotency: same payout → same code). */
	public static function store_credit_code( int $payout_id, string $prefix, string $secret ): string {
		$prefix = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', $prefix ) );
		$hash   = strtoupper( substr( hash_hmac( 'sha256', 'credit|' . $payout_id, $secret ), 0, 6 ) );
		return ( '' !== $prefix ? $prefix : 'AFF' ) . '-' . $payout_id . '-' . $hash;
	}
}
