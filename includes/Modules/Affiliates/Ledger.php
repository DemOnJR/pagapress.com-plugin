<?php
/**
 * Commission ledger: referral creation, hold period + hourly approval, refunds (line-level, idempotent per refund),
 * voids, clawbacks, admin status changes and the daily rollup/retention job.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Affiliates;

use PagaPress\Events;

defined( 'ABSPATH' ) || exit;

final class Ledger {

	const APPROVE_HOOK = 'pagapress_affiliates_approve';
	const DAILY_HOOK   = 'pagapress_affiliates_daily';
	const ROLLED_OPT   = 'pagapress_aff_rolled_day';

	/** @var Services */
	private $s;

	public function __construct( Services $s ) {
		$this->s = $s;
	}

	/** What happens to an order changes its commission. These run even while the tool is off (see Module::boot_stats). */
	public function order_hooks(): void {
		add_action( 'woocommerce_payment_complete', array( $this, 'on_paid' ), 20 );
		add_action( 'woocommerce_order_status_processing', array( $this, 'on_paid' ), 20 );
		add_action( 'woocommerce_order_status_completed', array( $this, 'on_paid' ), 20 );
		add_action( 'woocommerce_order_status_changed', array( $this, 'on_status_changed' ), 20, 3 );
		add_action( 'woocommerce_create_refund', array( $this, 'on_create_refund' ), 20, 2 );
		add_action( 'woocommerce_refund_created', array( $this, 'on_refund_created' ), 20, 2 );
		add_action( 'woocommerce_order_refunded', array( $this, 'on_refund' ), 20, 2 );
	}

	public function hooks(): void {
		add_action( self::APPROVE_HOOK, array( $this, 'approve_due' ) );
		add_action( self::DAILY_HOOK, array( $this, 'daily' ) );
		add_action( 'admin_init', array( $this, 'ensure_scheduled' ) );
		add_action( 'action_scheduler_run_queue', array( $this, 'ensure_scheduled' ), 5 );
		add_action( 'pagapress_activated', array( $this, 'ensure_scheduled' ) );
	}

	// ---- Scheduling -----------------------------------------------------------------------------------------

	public function ensure_scheduled(): void {
		if ( ! function_exists( 'as_schedule_recurring_action' ) || PAGAPRESS_VERSION === get_transient( 'pagapress_aff_sched_ok' ) ) {
			return;
		}
		if ( ! as_has_scheduled_action( self::APPROVE_HOOK, array(), Services::GROUP ) ) {
			as_schedule_recurring_action( time() + 300, HOUR_IN_SECONDS, self::APPROVE_HOOK, array(), Services::GROUP, true );
		}
		if ( ! as_has_scheduled_action( self::DAILY_HOOK, array(), Services::GROUP ) ) {
			$first = strtotime( 'tomorrow 03:45 UTC' );
			as_schedule_recurring_action( $first ? $first : time() + DAY_IN_SECONDS, DAY_IN_SECONDS, self::DAILY_HOOK, array(), Services::GROUP, true );
		}
		set_transient( 'pagapress_aff_sched_ok', PAGAPRESS_VERSION, HOUR_IN_SECONDS );
	}

	// ---- Referral creation ----------------------------------------------------------------------------------

	/**
	 * Create (or, while still unpaid and untouched, recompute) the commission for an attributed order. Idempotent.
	 *
	 * @return int Referral id (0 when nothing was recorded).
	 */
	public function ensure_referral( \WC_Order $order, array $meta ): int {
		$aff_id = (int) ( $meta['affiliate_id'] ?? 0 );
		$aff    = $aff_id > 0 ? $this->s->repo()->affiliate( $aff_id ) : null;
		if ( ! $aff ) {
			return 0;
		}
		$repo     = $this->s->repo();
		$order_id = (int) $order->get_id();

		// Reassignment: retire an open commission of another affiliate on the same order.
		$other = $repo->referral_by_order( $order_id, true );
		if ( $other && (int) $other['affiliate_id'] !== $aff_id ) {
			if ( ReferralStatus::is_open( $other['status'] ) && 0 === (int) $other['payout_id'] ) {
				$this->void_referral( $other, __( 'Order reassigned to another affiliate', 'paga' ), ReferralStatus::ACTOR_ADMIN );
			} else {
				return (int) $other['id']; // Paid/locked commissions are never moved.
			}
		}

		$by_hand  = 'manual' === ( $meta['source'] ?? '' );
		$existing = $repo->referral_for( $order_id, $aff_id );
		if ( $existing && $by_hand && in_array( $existing['status'], array( ReferralStatus::VOID, ReferralStatus::REJECTED ), true ) ) {
			$this->bring_back( $order, $existing, Fraud::flags( $meta['flags'] ?? array() ) );
			return (int) $existing['id'];
		}
		if ( $existing ) {
			$untouched = in_array( $existing['status'], array( ReferralStatus::PENDING, ReferralStatus::FLAGGED ), true ) && empty( $existing['hold_until'] ) && 0 === (int) $existing['payout_id'] && ! $repo->adjustments_for( (int) $existing['id'] );
			if ( $untouched && ! $order->is_paid() ) {
				$calc = $this->calculate( $order, $aff, 'renewal' === ( $meta['medium'] ?? '' ) );
				$repo->update_referral(
					(int) $existing['id'],
					array(
						'base_amount'     => $calc['base'],
						'original_amount' => $calc['amount'],
						'amount'          => $calc['amount'],
						'order_total'     => (float) $order->get_total(),
						'rule_snapshot'   => wp_json_encode( $calc['lines'] ),
					)
				);
				$repo->replace_lines( (int) $existing['id'], $calc['lines'] );
			}
			return (int) $existing['id'];
		}

		$is_renewal = 'renewal' === ( $meta['medium'] ?? '' );
		$calc       = $this->calculate( $order, $aff, $is_renewal );
		$flags      = Fraud::flags( $meta['flags'] ?? array() );
		$status     = $flags ? ReferralStatus::FLAGGED : ReferralStatus::PENDING;
		$id         = $repo->insert_referral(
			array(
				'affiliate_id'    => $aff_id,
				'order_id'        => $order_id,
				'parent_order_id' => (int) ( $meta['parent_order_id'] ?? 0 ),
				'visit_id'        => (int) ( $meta['visit_id'] ?? 0 ),
				'medium'          => substr( (string) ( $meta['medium'] ?? 'link' ), 0, 20 ),
				'coupon_code'     => substr( (string) ( $meta['coupon'] ?? '' ), 0, 100 ),
				'base_amount'     => $calc['base'],
				'original_amount' => $calc['amount'],
				'amount'          => $calc['amount'],
				'order_total'     => (float) $order->get_total(),
				'currency'        => (string) $order->get_currency(),
				'status'          => $status,
				'flags'           => implode( ',', $flags ),
				'rule_snapshot'   => wp_json_encode( $calc['lines'] ),
			)
		);
		if ( $id <= 0 ) {
			// Lost a race against a parallel hook (unique order+affiliate): return the winner.
			$existing = $repo->referral_for( $order_id, $aff_id );
			return $existing ? (int) $existing['id'] : 0;
		}
		$repo->replace_lines( $id, $calc['lines'] );
		$repo->mark_visit_converted( (int) ( $meta['visit_id'] ?? 0 ), $order_id );

		$order->add_order_note(
			sprintf(
				/* translators: 1: commission, 2: affiliate, 3: status */
				__( 'Affiliate commission %1$s for %2$s recorded (%3$s).', 'paga' ),
				wp_strip_all_tags( wc_price( $calc['amount'], array( 'currency' => $order->get_currency() ) ) ),
				$this->s->affiliate_name( $aff ) . ' / ' . $aff['slug'],
				ReferralStatus::labels()[ $status ]
			)
		);
		Events::track(
			'affiliate_conversion',
			array(
				'value'     => (float) $order->get_total(),
				'order_id'  => $order_id,
				'object_id' => $aff_id,
				'medium'    => (string) ( $meta['medium'] ?? '' ),
				'session'   => '',
			)
		);
		do_action( 'pagapress_affiliates_referral_created', $id, $order, $aff, $calc );

		if ( $by_hand ) {
			$this->apply_refunds( $order );
		}
		if ( $order->is_paid() ) {
			$this->on_paid( $order_id );
		}
		return $id;
	}

	/**
	 * The shop credits an order to an affiliate whose commission on it was cancelled or rejected: it counts again.
	 *
	 * @param string[] $flags What to check about it.
	 */
	private function bring_back( \WC_Order $order, array $ref, array $flags ): void {
		$id = (int) $ref['id'];
		if ( ! $this->set_status( $id, ReferralStatus::PENDING ) ) {
			return;
		}
		if ( $flags ) {
			$this->s->repo()->update_referral( $id, array( 'flags' => implode( ',', $flags ) ) );
			$this->set_status( $id, ReferralStatus::FLAGGED );
		}
		$this->apply_refunds( $order );
		if ( $order->is_paid() ) {
			$this->on_paid( $order->get_id() );
		}
	}

	/** An order credited after a refund: what was refunded earns nothing. Each refund counts once for a commission. */
	private function apply_refunds( \WC_Order $order ): void {
		foreach ( $order->get_refunds() as $refund ) {
			$this->handle_refund( (int) $order->get_id(), (int) $refund->get_id() );
		}
	}

	/**
	 * Commission for an order: one resolver line per product line (+ shipping lines when enabled).
	 */
	public function calculate( \WC_Order $order, array $aff, bool $is_renewal = false ): array {
		$include_tax = (bool) $this->s->opt( 'include_tax', false );
		$lines       = array();
		$pids        = array();
		$terms       = array();
		foreach ( $order->get_items( 'line_item' ) as $item_id => $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$parent = (int) $item->get_product_id();
			$var    = (int) $item->get_variation_id();
			$base   = (float) $item->get_total() + ( $include_tax ? (float) $item->get_total_tax() : 0.0 );
			$cats   = array();
			foreach ( (array) wc_get_product_cat_ids( $parent ) as $tid ) {
				$cats[ (int) $tid ] = count( get_ancestors( (int) $tid, 'product_cat', 'taxonomy' ) );
				$terms[]            = (int) $tid;
			}
			$pids[]  = $parent;
			$pids[]  = $var;
			$lines[] = array(
				'item_id'      => (int) $item_id,
				'product_id'   => $parent,
				'variation_id' => $var,
				'qty'          => (float) $item->get_quantity(),
				'base'         => (float) apply_filters( 'pagapress_affiliates_line_base', $base, $item, $order ),
				'categories'   => $cats,
			);
		}
		if ( $this->s->opt( 'include_shipping', false ) ) {
			foreach ( $order->get_items( 'shipping' ) as $item_id => $item ) {
				$lines[] = array(
					'item_id'    => (int) $item_id,
					'product_id' => 0,
					'qty'        => 1,
					'base'       => (float) $item->get_total() + ( $include_tax ? (float) $item->get_total_tax() : 0.0 ),
				);
			}
		}

		$rules = $this->rules_for( $aff, $pids, $terms );
		$rules = (array) apply_filters( 'pagapress_affiliates_commission_rules', $rules, $order, $aff );
		$group = $this->s->repo()->group( (int) $aff['group_id'] );

		$renewal_rule = null;
		if ( $is_renewal && '' !== trim( (string) $this->s->opt( 'renewal_rate', '' ) ) && is_numeric( $this->s->opt( 'renewal_rate' ) ) ) {
			$renewal_rule = array( 'rate_type' => (string) $this->s->opt( 'renewal_rate_type', 'percent' ), 'rate' => (float) $this->s->opt( 'renewal_rate' ) );
		}
		$resolver = new CommissionResolver(
			$rules,
			array(
				'affiliate_id' => (int) $aff['id'],
				'group_id'     => $group ? (int) $group['id'] : 0,
				'is_renewal'   => $is_renewal,
				'first_order'  => in_array( 'first_order', array_column( $rules, 'applies_to' ), true ) && $this->is_first_order( $order ),
				'renewal_rule' => $renewal_rule,
				'tie_break'    => (string) $this->s->opt( 'category_tie_break', 'highest' ),
				'decimals'     => $this->s->decimals(),
			)
		);
		return (array) apply_filters( 'pagapress_affiliates_commission', $resolver->calculate( $lines ), $order, $aff );
	}

	/** All rules relevant for an affiliate: table rules + affiliate/group row rates + meta + global. */
	public function rules_for( array $aff, array $product_ids, array $term_ids ): array {
		$rules = $this->s->repo()->rules_for( (int) $aff['id'], (int) $aff['group_id'] );
		if ( '' !== (string) $aff['rate_type'] && null !== $aff['rate'] && '' !== (string) $aff['rate'] ) {
			$rules[] = array( 'id' => 'a:' . (int) $aff['id'], 'scope' => 'affiliate', 'affiliate_id' => (int) $aff['id'], 'rate_type' => (string) $aff['rate_type'], 'rate' => (float) $aff['rate'] );
		}
		$group = $this->s->repo()->group( (int) $aff['group_id'] );
		if ( $group && null !== $group['rate'] && '' !== (string) $group['rate'] ) {
			$rules[] = array( 'id' => 'g:' . (int) $group['id'], 'scope' => 'group', 'group_id' => (int) $group['id'], 'rate_type' => (string) $group['rate_type'], 'rate' => (float) $group['rate'] );
		}
		$rules   = array_merge( $rules, ProductFields::meta_rules( $product_ids, $term_ids ) );
		$rules[] = array( 'id' => 'global', 'scope' => 'global', 'rate_type' => (string) $this->s->opt( 'rate_type', 'percent' ), 'rate' => (float) $this->s->opt( 'rate', 10 ), 'priority' => -1000 );
		return $rules;
	}

	/** Did this customer buy nothing before? Without an account they are known by their email address. */
	private function is_first_order( \WC_Order $order ): bool {
		$who = array_values( array_filter( array( (int) $order->get_customer_id(), (string) $order->get_billing_email() ) ) );
		if ( ! $who ) {
			return false;
		}
		$created = $order->get_date_created();
		return ! wc_get_orders(
			array(
				'type'         => 'shop_order',
				'customer'     => $who,
				'status'       => array_merge( wc_get_is_paid_statuses(), array( 'refunded' ) ),
				'exclude'      => array( (int) $order->get_id() ), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- One id.
				'date_created' => '<' . ( $created ? $created->getTimestamp() : time() ),
				'limit'        => 1,
				'return'       => 'ids',
			)
		);
	}

	// ---- Hold period ----------------------------------------------------------------------------------------

	/** Order paid: start the hold clock (once). */
	public function on_paid( $order_id ): void {
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof \WC_Order || $order instanceof \WC_Order_Refund ) {
			return;
		}
		$ref = $this->s->repo()->referral_by_order( (int) $order->get_id(), true );
		if ( ! $ref ) {
			$ref = $this->revive( $order );
		} elseif ( ReferralStatus::needs_clawback( $ref['status'] ) || (int) $ref['payout_id'] > 0 ) {
			$this->give_back( $order, $ref );
			return;
		}
		if ( ! $ref || ! empty( $ref['hold_until'] ) || ! in_array( $ref['status'], array( ReferralStatus::PENDING, ReferralStatus::FLAGGED ), true ) ) {
			return;
		}
		$paid  = $order->get_date_paid() ? $order->get_date_paid()->getTimestamp() : time();
		$days  = (int) $this->s->opt( 'hold_days', 30 );
		$aff   = $this->s->repo()->affiliate( (int) $ref['affiliate_id'] );
		$group = $aff ? $this->s->repo()->group( (int) $aff['group_id'] ) : null;
		if ( $group && null !== $group['hold_days'] && '' !== (string) $group['hold_days'] ) {
			$days = (int) $group['hold_days'];
		}
		$days  = (int) apply_filters( 'pagapress_affiliates_hold_days', $days, $ref, $order );
		$until = ReferralStatus::hold_until( $paid, $days );
		$this->s->repo()->update_referral( (int) $ref['id'], array( 'hold_until' => gmdate( 'Y-m-d H:i:s', $until ) ) );
	}

	/**
	 * A failed or cancelled order that is paid after all gets its commission back (pending, or flagged when it had
	 * flags), with a new hold period. Commissions voided by a refund, a reassignment or an admin stay void.
	 */
	private function revive( \WC_Order $order ): ?array {
		$repo = $this->s->repo();
		if ( ! $order->is_paid() ) {
			return null;
		}
		foreach ( $repo->void_referrals( (int) $order->get_id() ) as $ref ) {
			$adjustments = $repo->adjustments_for( (int) $ref['id'] );
			if ( ! RefundMath::voided_by_order( $adjustments ) ) {
				continue;
			}
			$refunded = RefundMath::refunded( $adjustments );
			$lines    = $this->math_lines( (int) $ref['id'] );
			$extra    = array( 'hold_until' => null );
			if ( $refunded <= 0 && ! $this->lines_match( $order, $lines ) ) {
				// The checkout rebuilt the order when the customer tried again: work it out from the new items.
				$aff = $repo->affiliate( (int) $ref['affiliate_id'] );
				if ( ! $aff ) {
					continue;
				}
				$calc   = $this->calculate( $order, $aff, 'renewal' === $ref['medium'] );
				$amount = (float) $calc['amount'];
				$extra += array(
					'base_amount'     => $calc['base'],
					'original_amount' => $amount,
					'order_total'     => (float) $order->get_total(),
					'rule_snapshot'   => wp_json_encode( $calc['lines'] ),
				);
			} else {
				$calc   = null;
				$back   = RefundMath::restore( $lines, $refunded, $this->s->decimals() );
				$amount = $back['amount'];
			}
			if ( $amount <= 0 ) {
				continue;
			}
			$to = '' !== trim( (string) $ref['flags'] ) ? ReferralStatus::FLAGGED : ReferralStatus::PENDING;
			if ( ! $repo->cas_status( (int) $ref['id'], ReferralStatus::VOID, $to, $extra + array( 'amount' => $amount ) ) ) {
				return null; // A parallel hook did it.
			}
			if ( $calc ) {
				$repo->replace_lines( (int) $ref['id'], $calc['lines'] );
			} else {
				$this->set_reversals( $back['reversed'] );
			}
			$this->log_restore( $ref, $amount, __( 'Order paid after all', 'paga' ) );
			$order->add_order_note( __( 'The order was paid after all: its affiliate commission is active again.', 'paga' ) );
			do_action( 'pagapress_affiliates_referral_status_changed', (int) $ref['id'], ReferralStatus::VOID, $to, ReferralStatus::ACTOR_SYSTEM );
			return $repo->referral( (int) $ref['id'] );
		}
		return null;
	}

	/**
	 * The commission was already paid out (or is on its way) when the order was cancelled, so it was taken off the
	 * affiliate's balance. The order counts again: put it back on the balance, less what was refunded.
	 */
	private function give_back( \WC_Order $order, array $ref ): void {
		$repo  = $this->s->repo();
		$id    = (int) $ref['id'];
		$taken = RefundMath::taken_by_order( $repo->adjustments_for( $id ), $this->s->decimals() );
		if ( $taken <= 0 || ! $order->is_paid() || (float) $order->get_remaining_refund_amount() <= 0 ) {
			return;
		}
		$adj = $repo->insert_adjustment(
			array(
				'referral_id'  => $id,
				'affiliate_id' => (int) $ref['affiliate_id'],
				'type'         => 'clawback', // The type that counts for the balance; the amount says which way.
				'amount'       => $taken,
				'currency'     => (string) $ref['currency'],
				'wc_refund_id' => null,
				'note'         => __( 'Order paid after all', 'paga' ),
			)
		);
		if ( $adj <= 0 ) {
			return;
		}
		$this->set_reversals( RefundMath::restore( $this->math_lines( $id ), RefundMath::refunded( $repo->adjustments_for( $id ) ), $this->s->decimals() )['reversed'] );
		$order->add_order_note( __( 'The order was paid after all: its affiliate commission is active again.', 'paga' ) );
		do_action( 'pagapress_affiliates_adjustment_created', $adj, $ref, 'clawback', $taken );
		$this->apply_refunds( $order ); // Refunds made while there was nothing left to take back.
	}

	/** Do the stored commission lines still point at product or shipping lines of the order? */
	private function lines_match( \WC_Order $order, array $lines ): bool {
		$items = $order->get_items( array( 'line_item', 'shipping' ) );
		foreach ( $lines as $l ) {
			if ( ! isset( $items[ $l['item_id'] ] ) ) {
				return false;
			}
		}
		return (bool) $lines;
	}

	/** @param array<int,float> $reversed Line id => reversed amount. */
	private function set_reversals( array $reversed ): void {
		foreach ( $reversed as $line_id => $amount ) {
			$this->s->repo()->set_line_reversal( (int) $line_id, (float) $amount );
		}
	}

	private function log_restore( array $ref, float $amount, string $note ): void {
		$this->s->repo()->insert_adjustment(
			array(
				'referral_id'  => (int) $ref['id'],
				'affiliate_id' => (int) $ref['affiliate_id'],
				'type'         => 'restore',
				'amount'       => $amount,
				'currency'     => (string) $ref['currency'],
				'wc_refund_id' => null,
				'note'         => substr( $note, 0, 255 ),
			)
		);
	}

	/** Paid order statuses (an order that went back to on-hold/pending is not approved). */
	private function paid_statuses(): array {
		return (array) apply_filters( 'pagapress_affiliates_paid_statuses', wc_get_is_paid_statuses() );
	}

	/** Catch up with an order: refunds and cancellations made while nothing was listening (the plugin was off). */
	private function catch_up( $order ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$this->apply_refunds( $order );
		$ref = $this->s->repo()->referral_by_order( (int) $order->get_id(), true );
		// A commission the shop gave back by hand stays, whatever became of the order.
		if ( $ref && ! in_array( 'restore', array_column( $this->s->repo()->adjustments_for( (int) $ref['id'] ), 'type' ), true ) ) {
			$this->on_status_changed( $order->get_id(), '', $order->get_status() );
		}
	}

	/** Before a payout list is made: look at the order of every commission that would go on it. */
	public function catch_up_unpaid(): void {
		$after = 0;
		do {
			$rows = $this->s->repo()->unpaid_orders( $after );
			foreach ( $rows as $order_id ) {
				$after = $order_id;
				$this->catch_up( wc_get_order( $order_id ) );
			}
		} while ( count( $rows ) >= Repository::PAGE );
	}

	/** Hourly job: approve pending commissions whose hold is over. */
	public function approve_due( $now = null ): int {
		$now     = is_numeric( $now ) ? (int) $now : time();
		$started = time();
		$count   = 0;
		$after   = 0;
		do {
			// Page by page: commissions that have to wait (an order on hold) must not keep the ones behind them waiting.
			$rows = $this->s->repo()->due_for_approval( gmdate( 'Y-m-d H:i:s', $now ), $after );
			foreach ( $rows as $ref ) {
				$after  = (int) $ref['id'];
				$count += $this->approve_one( $ref, $now ) ? 1 : 0;
			}
		} while ( count( $rows ) >= Repository::PAGE && time() - $started < 45 );
		return $count;
	}

	private function approve_one( array $ref, int $now ): bool {
		$order = wc_get_order( (int) $ref['order_id'] );
		$this->catch_up( $order );
		$ref = $this->s->repo()->referral( (int) $ref['id'] );
		if ( ! $ref ) {
			return false;
		}
		$paid  = $order instanceof \WC_Order && in_array( $order->get_status(), $this->paid_statuses(), true );
		$check = array(
			'status'        => $ref['status'],
			'flags'         => $ref['flags'],
			'hold_until_ts' => strtotime( $ref['hold_until'] . ' UTC' ),
		);
		if ( ! ReferralStatus::auto_approvable( $check, $now, $paid ) ) {
			return false;
		}
		if ( ! $this->s->repo()->cas_status( (int) $ref['id'], ReferralStatus::PENDING, ReferralStatus::APPROVED, array( 'approved_at' => gmdate( 'Y-m-d H:i:s', $now ) ) ) ) {
			return false;
		}
		do_action( 'pagapress_affiliates_referral_status_changed', (int) $ref['id'], ReferralStatus::PENDING, ReferralStatus::APPROVED, ReferralStatus::ACTOR_SYSTEM );
		$this->s->emails()->commission_approved( $this->s->repo()->referral( (int) $ref['id'] ) );
		return true;
	}

	/**
	 * Admin (or system) status change through the state machine.
	 */
	public function set_status( int $referral_id, string $to, string $actor = ReferralStatus::ACTOR_ADMIN ): bool {
		$ref = $this->s->repo()->referral( $referral_id );
		if ( ! $ref || ! ReferralStatus::can( $ref['status'], $to, $actor ) ) {
			return false;
		}
		if ( in_array( $to, array( ReferralStatus::VOID, ReferralStatus::REJECTED ), true ) && (int) $ref['payout_id'] > 0 ) {
			return false; // Locked in a payout batch: mark that payout failed first.
		}
		$extra = array();
		if ( ReferralStatus::APPROVED === $to ) {
			$extra['approved_at'] = gmdate( 'Y-m-d H:i:s' );
		}
		if ( ReferralStatus::FLAGGED === $to && '' === (string) $ref['flags'] ) {
			$extra['flags'] = 'manual';
		}
		if ( ReferralStatus::PENDING === $to ) {
			$extra['flags'] = ''; // Set back by the shop = reviewed; the hold period still applies.
		}
		$back = null;
		if ( ReferralStatus::PENDING === $to && ReferralStatus::VOID === $ref['status'] && (float) $ref['amount'] <= 0 ) {
			// Voiding set the commission to 0: give back what real refunds did not take.
			$back            = RefundMath::restore( $this->math_lines( $referral_id ), RefundMath::refunded( $this->s->repo()->adjustments_for( $referral_id ) ), $this->s->decimals() );
			$extra['amount'] = $back['amount'];
			if ( $back['amount'] <= 0 ) {
				return false; // The whole order was refunded: there is nothing to give back.
			}
		}
		if ( ! $this->s->repo()->cas_status( $referral_id, $ref['status'], $to, $extra ) ) {
			return false;
		}
		if ( $back ) {
			$this->set_reversals( $back['reversed'] );
			$this->log_restore( $ref, $back['amount'], __( 'Restored by an admin', 'paga' ) );
		}
		do_action( 'pagapress_affiliates_referral_status_changed', $referral_id, $ref['status'], $to, $actor );
		if ( ReferralStatus::APPROVED === $to ) {
			$this->s->emails()->commission_approved( $this->s->repo()->referral( $referral_id ) );
		}
		return true;
	}

	// ---- Refunds / cancellations ----------------------------------------------------------------------------

	public function on_create_refund( $refund, $args = array() ): void {
		if ( $refund instanceof \WC_Order_Refund && $refund->get_id() > 0 ) {
			$this->handle_refund( (int) $refund->get_parent_id(), (int) $refund->get_id() );
		}
	}

	public function on_refund_created( $refund_id, $args = array() ): void {
		$refund = wc_get_order( (int) $refund_id );
		if ( $refund instanceof \WC_Order_Refund ) {
			$this->handle_refund( (int) $refund->get_parent_id(), (int) $refund_id );
		}
	}

	public function on_refund( $order_id, $refund_id ): void {
		$this->handle_refund( (int) $order_id, (int) $refund_id );
	}

	/**
	 * Proportional reversal for one WooCommerce refund (idempotent: unique refund id + referral id).
	 */
	public function handle_refund( int $order_id, int $refund_id ): void {
		$repo  = $this->s->repo();
		$ref   = $repo->referral_by_order( $order_id, true );
		$order = wc_get_order( $order_id );
		$refund = wc_get_order( $refund_id );
		if ( ! $ref || ! $order instanceof \WC_Order || ! $refund instanceof \WC_Order_Refund || $repo->has_refund_adjustment( $refund_id, (int) $ref['id'] ) ) {
			return;
		}
		$items = array();
		foreach ( $refund->get_items( array( 'line_item', 'shipping', 'fee' ) ) as $item ) {
			$orig = (int) $item->get_meta( '_refunded_item_id' );
			if ( $orig > 0 ) {
				$items[ $orig ] = array(
					'qty'   => abs( (float) ( is_callable( array( $item, 'get_quantity' ) ) ? $item->get_quantity() : 0 ) ),
					'total' => abs( (float) $item->get_total() ),
				);
			}
		}
		$lines = $this->math_lines( (int) $ref['id'] );
		$math  = RefundMath::reversal(
			$lines,
			array(
				'items'       => $items,
				'amount'      => abs( (float) $refund->get_amount() ),
				'order_total' => (float) $order->get_total(),
				'remaining'   => (float) $order->get_remaining_refund_amount(),
			),
			$this->s->decimals()
		);
		$math = (array) apply_filters( 'pagapress_affiliates_refund_reversal', $math, $ref, $order, $refund );
		if ( $math['total'] <= 0 && ! $math['full'] ) {
			return;
		}
		$clawback = ReferralStatus::needs_clawback( $ref['status'] ) || (int) $ref['payout_id'] > 0;
		$type     = $clawback ? 'clawback' : ( $math['full'] ? 'refund' : 'partial_refund' );
		$adj_id   = $repo->insert_adjustment(
			array(
				'referral_id'  => (int) $ref['id'],
				'affiliate_id' => (int) $ref['affiliate_id'],
				'type'         => $type,
				'amount'       => -1 * (float) $math['total'],
				'currency'     => (string) $ref['currency'],
				'wc_refund_id' => $refund_id,
				/* translators: %d: refund id */
				'note'         => sprintf( __( 'Refund #%d', 'paga' ), $refund_id ),
			)
		);
		if ( $adj_id <= 0 ) {
			return; // Already handled by a parallel hook.
		}
		$this->apply_line_reversals( (int) $ref['id'], $lines, $math['lines'] );
		if ( ! $clawback ) {
			$repo->update_referral( (int) $ref['id'], array( 'amount' => RefundMath::net( (float) $ref['amount'], array( -1 * (float) $math['total'] ), $this->s->decimals() ) ) );
			if ( $math['full'] ) {
				$repo->cas_status( (int) $ref['id'], $ref['status'], ReferralStatus::VOID );
				do_action( 'pagapress_affiliates_referral_status_changed', (int) $ref['id'], $ref['status'], ReferralStatus::VOID, ReferralStatus::ACTOR_SYSTEM );
			}
		}
		$order->add_order_note(
			sprintf(
				/* translators: 1: amount, 2: type */
				__( 'Affiliate commission reduced by %1$s (%2$s).', 'paga' ),
				wp_strip_all_tags( wc_price( $math['total'], array( 'currency' => $order->get_currency() ) ) ),
				Explain::adjustment_label( $type )
			)
		);
		do_action( 'pagapress_affiliates_adjustment_created', $adj_id, $ref, $type, -1 * (float) $math['total'] );
	}

	/** Cancelled / failed / refunded orders void open commissions; paid ones get a clawback of what is left. */
	public function on_status_changed( $order_id, $from, $to ): void {
		$ref = $this->s->repo()->referral_by_order( (int) $order_id, true );
		if ( ! $ref ) {
			return;
		}
		$target = ReferralStatus::on_order_status( $ref['status'], (string) $to );
		if ( null === $target ) {
			return;
		}
		if ( 'clawback' === $target || (int) $ref['payout_id'] > 0 ) {
			$this->claw_back_remaining( $ref, sprintf( /* translators: %s: status */ __( 'Order %s', 'paga' ), (string) $to ) );
			return;
		}
		$this->void_referral( $ref, sprintf( /* translators: %s: status */ __( 'Order %s', 'paga' ), (string) $to ), ReferralStatus::ACTOR_SYSTEM, 'refunded' === $to ? 'refund' : 'void' );
	}

	/** @param string $type Adjustment type: 'void' (order failed or cancelled: can come back) or 'refund'. */
	private function void_referral( array $ref, string $note, string $actor, string $type = 'refund' ): void {
		$repo  = $this->s->repo();
		$lines = $this->math_lines( (int) $ref['id'] );
		$left  = RefundMath::reversal( $lines, array( 'remaining' => 0 ), $this->s->decimals() );
		if ( ! $repo->cas_status( (int) $ref['id'], $ref['status'], ReferralStatus::VOID, array( 'amount' => '0' ) ) ) {
			return;
		}
		if ( $left['total'] > 0 ) {
			$repo->insert_adjustment(
				array(
					'referral_id'  => (int) $ref['id'],
					'affiliate_id' => (int) $ref['affiliate_id'],
					'type'         => $type,
					'amount'       => -1 * (float) $left['total'],
					'currency'     => (string) $ref['currency'],
					'wc_refund_id' => null,
					'note'         => substr( $note, 0, 255 ),
				)
			);
			$this->apply_line_reversals( (int) $ref['id'], $lines, $left['lines'] );
		}
		do_action( 'pagapress_affiliates_referral_status_changed', (int) $ref['id'], $ref['status'], ReferralStatus::VOID, $actor );
	}

	/** A payout did not go through: its commissions can go on the next list, less what was refunded in the meantime. */
	public function release_payout( int $payout_id ): void {
		$repo = $this->s->repo();
		foreach ( $repo->referrals_for_payout( $payout_id ) as $ref ) {
			if ( ReferralStatus::APPROVED !== $ref['status'] ) {
				continue;
			}
			$left = RefundMath::fold( (float) $ref['amount'], $repo->adjustments_for( (int) $ref['id'] ), $payout_id, $this->s->decimals() );
			if ( ! $left['types'] ) {
				continue;
			}
			foreach ( $left['types'] as $adjustment_id => $type ) {
				$repo->update_adjustment( $adjustment_id, array( 'type' => $type, 'payout_id' => 0 ) );
			}
			if ( $left['amount'] > 0 ) {
				$repo->update_referral( (int) $ref['id'], array( 'amount' => $left['amount'] ) );
			} elseif ( $repo->cas_status( (int) $ref['id'], ReferralStatus::APPROVED, ReferralStatus::VOID, array( 'amount' => '0', 'payout_id' => '0' ) ) ) {
				do_action( 'pagapress_affiliates_referral_status_changed', (int) $ref['id'], ReferralStatus::APPROVED, ReferralStatus::VOID, ReferralStatus::ACTOR_SYSTEM );
			}
		}
		$repo->unlock_payout( $payout_id );
	}

	private function claw_back_remaining( array $ref, string $note ): void {
		$lines = $this->math_lines( (int) $ref['id'] );
		$left  = RefundMath::reversal( $lines, array( 'remaining' => 0 ), $this->s->decimals() );
		if ( $left['total'] <= 0 ) {
			return;
		}
		$adj = $this->s->repo()->insert_adjustment(
			array(
				'referral_id'  => (int) $ref['id'],
				'affiliate_id' => (int) $ref['affiliate_id'],
				'type'         => 'clawback',
				'amount'       => -1 * (float) $left['total'],
				'currency'     => (string) $ref['currency'],
				'wc_refund_id' => null,
				'note'         => substr( $note, 0, 255 ),
			)
		);
		if ( $adj > 0 ) {
			$this->apply_line_reversals( (int) $ref['id'], $lines, $left['lines'] );
			do_action( 'pagapress_affiliates_adjustment_created', $adj, $ref, 'clawback', -1 * (float) $left['total'] );
		}
	}

	/** Referral lines in RefundMath shape, keyed by position; keeps the DB id. */
	private function math_lines( int $referral_id ): array {
		$out = array();
		foreach ( $this->s->repo()->lines( $referral_id ) as $l ) {
			$out[] = array(
				'id'         => (int) $l['id'],
				'item_id'    => (int) $l['order_item_id'],
				'qty'        => (float) $l['qty'],
				'base'       => (float) $l['base_amount'],
				'commission' => (float) $l['commission_amount'],
				'reversed'   => (float) $l['reversed_amount'],
			);
		}
		return $out;
	}

	private function apply_line_reversals( int $referral_id, array $lines, array $by_item ): void {
		foreach ( $lines as $l ) {
			if ( isset( $by_item[ $l['item_id'] ] ) && $by_item[ $l['item_id'] ] > 0 ) {
				$this->s->repo()->add_line_reversal( (int) $l['id'], (float) $by_item[ $l['item_id'] ] );
			}
		}
	}

	/** Manual adjustment (bonus / correction) from the admin. */
	public function manual_adjustment( int $affiliate_id, float $amount, string $note ): int {
		return $this->s->repo()->insert_adjustment(
			array(
				'referral_id'  => 0,
				'affiliate_id' => $affiliate_id,
				'type'         => $amount >= 0 ? 'bonus' : 'manual',
				'amount'       => $amount,
				'currency'     => $this->s->currency(),
				'wc_refund_id' => null,
				'note'         => substr( $note, 0, 255 ),
			)
		);
	}

	// ---- Daily rollup + retention ---------------------------------------------------------------------------

	public function daily(): void {
		$retention = max( 7, (int) $this->s->opt( 'retention_days', 90 ) );
		$today     = gmdate( 'Y-m-d' );
		$cutoff    = gmdate( 'Y-m-d', time() - $retention * DAY_IN_SECONDS );
		$last      = (string) get_option( self::ROLLED_OPT, '' );
		$from      = '' !== $last ? min( $last, gmdate( 'Y-m-d', time() - 2 * DAY_IN_SECONDS ) ) : $cutoff;
		// Refunds can change older commissions: refresh commission totals for the last 120 days as well (cheap aggregate).
		$from = min( $from, gmdate( 'Y-m-d', time() - 120 * DAY_IN_SECONDS ) );
		$this->s->repo()->rollup( $from, $today, max( $cutoff, '' !== $last ? min( $last, gmdate( 'Y-m-d', time() - 2 * DAY_IN_SECONDS ) ) : $cutoff ) );
		update_option( self::ROLLED_OPT, $today, false );
		// Raw visits older than the retention window are now in stats_daily: delete them.
		$started = time();
		do {
			$gone = $this->s->repo()->prune_visits( $cutoff . ' 00:00:00', 5000 );
		} while ( $gone >= 5000 && time() - $started < 20 );
		do_action( 'pagapress_affiliates_daily_done' );
	}
}
