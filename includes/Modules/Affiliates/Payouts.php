<?php
/**
 * Payout batches: create (rows locked in a transaction), PayPal mass-pay CSV export, mark paid / failed,
 * and store credit (an email-restricted fixed_cart coupon per payout; idempotent).
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Affiliates;

defined( 'ABSPATH' ) || exit;

final class Payouts {

	const METHODS = array( 'paypal', 'manual', 'store_credit' );

	/** @var Services */
	private $s;

	public function __construct( Services $s ) {
		$this->s = $s;
	}

	/**
	 * @param string $currency   Currency of the list, '' for the shop's own.
	 * @param bool   $not_active Also pay affiliates who are suspended, or not (or no longer) approved.
	 * @return array{batch_id:int, payouts:int, total:float, error?:string}
	 */
	public function create_batch( string $method, ?float $threshold = null, string $currency = '', bool $not_active = false ): array {
		$method    = in_array( $method, self::METHODS, true ) ? $method : 'paypal';
		$threshold = null === $threshold ? (float) $this->s->opt( 'min_payout', 50 ) : max( 0.0, $threshold );
		$s         = $this->s;
		$currency  = '' !== $currency ? strtoupper( $currency ) : $s->currency();
		if ( 'store_credit' === $method && $currency !== $s->currency() ) {
			// A coupon is always in the shop's own currency.
			return array( 'batch_id' => 0, 'payouts' => 0, 'total' => 0.0, 'error' => 'currency' );
		}
		$s->ledger()->catch_up_unpaid();
		$result    = $this->s->repo()->create_batch(
			$method,
			$threshold,
			$currency,
			static function ( int $aff_id ) use ( $s ) {
				$aff = $s->repo()->affiliate( $aff_id );
				return $aff ? $s->payout_email( $aff ) : '';
			},
			$this->s->decimals(),
			$not_active ? array() : array_keys( $s->repo()->not_active() ),
			$s->currency()
		);
		if ( $result['batch_id'] > 0 ) {
			do_action( 'pagapress_affiliates_payout_batch_created', $result['batch_id'], $method, $result );
			if ( 'store_credit' === $method ) {
				$this->issue_store_credit( $result['batch_id'] );
			}
		}
		return $result;
	}

	/** PayPal Payouts / Mass Pay compatible CSV (no header): email, amount, currency, unique id, note. */
	public function csv( int $batch_id ): string {
		$rows = array();
		foreach ( $this->s->repo()->payouts_for_batch( $batch_id ) as $p ) {
			if ( in_array( $p['status'], array( 'failed', 'returned' ), true ) ) {
				continue;
			}
			$rows[] = array(
				'id'       => (int) $p['id'],
				'email'    => (string) $p['email'],
				'amount'   => (float) $p['amount'],
				'currency' => (string) $p['currency'],
				/* translators: %s: site name */
				'note'     => sprintf( __( 'Affiliate commission from %s', 'paga' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ),
			);
		}
		$out = PayoutMath::paypal_rows( $rows, $this->s->decimals() );
		$out = (array) apply_filters( 'pagapress_affiliates_payout_csv_rows', $out, $batch_id );
		return PayoutMath::to_csv( $out );
	}

	public function mark_paid( int $batch_id ): int {
		$repo  = $this->s->repo();
		$batch = $repo->batch( $batch_id );
		if ( ! $batch ) {
			return 0;
		}
		$n = 0;
		foreach ( $repo->payouts_for_batch( $batch_id ) as $p ) {
			if ( $this->settle( $p ) ) {
				++$n;
			}
		}
		$repo->update_batch( $batch_id, array( 'status' => 'completed', 'completed_at' => Repository::now() ) );
		return $n;
	}

	/**
	 * Mark single payouts as paid, from any batch. Store credit is left out: it is paid by making its coupon.
	 *
	 * @param int[] $ids Payout ids.
	 * @return int How many became paid.
	 */
	public function mark_selected_paid( array $ids ): int {
		$repo    = $this->s->repo();
		$batches = array();
		$n       = 0;
		foreach ( array_unique( array_filter( array_map( 'intval', $ids ) ) ) as $id ) {
			$p = $repo->payout( $id );
			if ( $p && 'store_credit' !== $p['method'] && $this->settle( $p ) ) {
				++$n;
				$batches[ (int) $p['batch_id'] ] = true;
			}
		}
		foreach ( array_keys( $batches ) as $batch_id ) {
			$this->refresh_batch( $batch_id );
		}
		return $n;
	}

	/** What a list is called follows from its payouts. */
	private function refresh_batch( int $batch_id ): void {
		$repo  = $this->s->repo();
		$batch = $repo->batch( $batch_id );
		if ( ! $batch ) {
			return;
		}
		$data = array( 'status' => Explain::batch_status( array_column( $repo->payouts_for_batch( $batch_id ), 'status' ), (string) $batch['status'] ) );
		if ( 'completed' === $data['status'] && 'completed' !== $batch['status'] ) {
			$data['completed_at'] = Repository::now();
		}
		$repo->update_batch( $batch_id, $data );
	}

	/** One payout → paid (referrals → paid, email). Idempotent. */
	private function settle( array $p, string $provider_ref = '' ): bool {
		if ( 'queued' !== $p['status'] && 'sent' !== $p['status'] ) {
			return false;
		}
		$repo = $this->s->repo();
		$data = array( 'status' => 'paid', 'paid_at' => Repository::now() );
		if ( '' !== $provider_ref ) {
			$data['provider_ref'] = $provider_ref;
		}
		$repo->update_payout( (int) $p['id'], $data );
		foreach ( $repo->referrals_for_payout( (int) $p['id'] ) as $ref ) {
			if ( ReferralStatus::APPROVED === $ref['status'] ) {
				do_action( 'pagapress_affiliates_referral_status_changed', (int) $ref['id'], ReferralStatus::APPROVED, ReferralStatus::PAID, ReferralStatus::ACTOR_SYSTEM );
			}
		}
		$repo->settle_payout( (int) $p['id'] );
		$p = array_merge( $p, $data );
		do_action( 'pagapress_affiliates_payout_paid', (int) $p['id'], $p );
		$this->s->emails()->payout_sent( $p );
		return true;
	}

	/** Failed / returned payout: unlock its commissions for the next batch. */
	public function mark_failed( int $payout_id, string $error = '' ): bool {
		$repo = $this->s->repo();
		$p    = $repo->payout( $payout_id );
		if ( ! $p || ! in_array( $p['status'], array( 'queued', 'sent' ), true ) ) {
			return false;
		}
		$repo->update_payout( $payout_id, array( 'status' => 'failed', 'error' => substr( $error, 0, 255 ) ) );
		$this->s->ledger()->release_payout( $payout_id );
		$this->refresh_batch( (int) $p['batch_id'] );
		do_action( 'pagapress_affiliates_payout_failed', $payout_id, $p );
		return true;
	}

	/** Store credit: one coupon per payout, deterministic code (re-running never creates a second coupon). */
	public function issue_store_credit( int $batch_id ): int {
		$repo = $this->s->repo();
		$n    = 0;
		foreach ( $repo->payouts_for_batch( $batch_id ) as $p ) {
			if ( 'queued' !== $p['status'] ) {
				continue;
			}
			$aff  = $repo->affiliate( (int) $p['affiliate_id'] );
			$user = $aff ? get_userdata( (int) $aff['user_id'] ) : null;
			if ( ! $user ) {
				$this->mark_failed( (int) $p['id'], 'no user' );
				continue;
			}
			$code = PayoutMath::store_credit_code( (int) $p['id'], (string) $this->s->opt( 'credit_prefix', 'AFFCREDIT' ), $this->s->secret() );
			$id   = (int) wc_get_coupon_id_by_code( $code );
			if ( ! $id ) {
				$coupon = new \WC_Coupon();
				$coupon->set_code( $code );
				$coupon->set_discount_type( 'fixed_cart' );
				$coupon->set_amount( (float) $p['amount'] );
				$coupon->set_individual_use( false );
				$coupon->set_usage_limit( 1 );
				$coupon->set_usage_limit_per_user( 1 );
				$emails = array_values( array_unique( array_filter( array( strtolower( (string) $user->user_email ), strtolower( (string) get_user_meta( $user->ID, 'billing_email', true ) ) ) ) ) );
				$coupon->set_email_restrictions( $emails );
				$days = (int) $this->s->opt( 'credit_expiry_days', 365 );
				if ( $days > 0 ) {
					$coupon->set_date_expires( time() + $days * DAY_IN_SECONDS );
				}
				/* translators: %d: payout id */
				$coupon->set_description( sprintf( __( 'Affiliate store credit (payout #%d)', 'paga' ), (int) $p['id'] ) );
				$coupon->update_meta_data( '_pagapress_aff_payout_id', (int) $p['id'] );
				$coupon = apply_filters( 'pagapress_affiliates_store_credit_coupon', $coupon, $p, $aff );
				$id     = (int) $coupon->save();
			}
			if ( $id > 0 && $this->settle( $p, $code ) ) {
				++$n;
			}
		}
		$left = array_filter(
			$repo->payouts_for_batch( $batch_id ),
			static function ( $x ) {
				return 'queued' === $x['status'];
			}
		);
		if ( ! $left ) {
			$repo->update_batch( $batch_id, array( 'status' => 'completed', 'completed_at' => Repository::now() ) );
		}
		return $n;
	}

	/** Current (unpaid, unlocked) net balance of one affiliate. @return array<string,float> Currency => amount. */
	public function balance( int $affiliate_id ): array {
		$out = array();
		foreach ( PayoutMath::by_currency( $this->s->repo()->balance_rows( $affiliate_id ), $this->s->currency() ) as $currency => $rows ) {
			$out[ $currency ] = (float) ( PayoutMath::balances( $rows, $this->s->decimals() )[ $affiliate_id ] ?? 0.0 );
		}
		return $out;
	}
}
