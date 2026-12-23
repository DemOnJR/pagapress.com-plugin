<?php
/**
 * ONE recurring Action Scheduler dispatcher (every 5 minutes, group `pagapress`) + one daily cleanup job.
 *
 * Each run: mark idle carts abandoned → send due messages in batches of 50 with a per-cart lock →
 * deferred SMS → orders placed but not paid → mark lost → purge expired anonymous carts. Before EVERY send the live order table,
 * suppressions, unsubscribes and consent are re-checked. Max 2 retries per message, then it fails and the
 * sequence stops (no endless loops on bad addresses).
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Recovery;

use PagaPress\Events;
use PagaPress\OrderStats;
use PagaPress\Settings;

defined( 'ABSPATH' ) || exit;

final class Dispatcher {

	const HOOK      = 'pagapress_recovery_dispatch';
	const DAILY     = 'pagapress_recovery_daily';
	const GROUP     = 'pagapress';
	const INTERVAL  = 300;
	const BATCH     = 50;
	const LAST_RUN  = 'pagapress_rc_last_run';
	const LAST_SEND = 'pagapress_rc_last_send';
	const INSTALLED = 'pagapress_rc_installed';
	const STALE     = 1800;

	/** A reminder more than this late (seconds) is not sent any more: the tool or the scheduler was off. */
	const TOO_LATE  = 172800;

	/** @var Services */
	private $s;

	public function __construct( Services $s ) {
		$this->s = $s;
	}

	public function hooks(): void {
		add_action( self::HOOK, array( $this, 'run' ) );
		add_action( self::DAILY, array( $this, 'daily' ) );
		// Not on every front-end request: admin screens, Action Scheduler queue runs and activation.
		add_action( 'admin_init', array( $this, 'ensure_scheduled' ) );
		add_action( 'action_scheduler_run_queue', array( $this, 'ensure_scheduled' ), 5 );
		add_action( 'pagapress_activated', array( $this, 'ensure_scheduled' ) );
		add_action( 'admin_notices', array( $this, 'dead_scheduler_notice' ) );
	}

	/** Make sure exactly one recurring dispatcher + one daily job exist (checked at most hourly). */
	public function ensure_scheduled(): void {
		if ( ! function_exists( 'as_schedule_recurring_action' ) || PAGAPRESS_VERSION === get_transient( 'pagapress_rc_sched_ok' ) ) {
			return;
		}
		if ( false === get_option( self::INSTALLED, false ) ) {
			add_option( self::INSTALLED, Services::now(), '', false );
		}
		if ( ! $this->is_scheduled( self::HOOK ) ) {
			as_schedule_recurring_action( Services::now() + 60, self::INTERVAL, self::HOOK, array(), self::GROUP, true );
		}
		if ( ! $this->is_scheduled( self::DAILY ) ) {
			$first = strtotime( 'tomorrow 03:30 UTC' );
			as_schedule_recurring_action( $first ? $first : Services::now() + DAY_IN_SECONDS, DAY_IN_SECONDS, self::DAILY, array(), self::GROUP, true );
		}
		set_transient( 'pagapress_rc_sched_ok', PAGAPRESS_VERSION, HOUR_IN_SECONDS );
	}

	private function is_scheduled( string $hook ): bool {
		if ( function_exists( 'as_has_scheduled_action' ) ) {
			return as_has_scheduled_action( $hook, array(), self::GROUP );
		}
		return false !== as_next_scheduled_action( $hook, array(), self::GROUP );
	}

	/** Dispatcher entry point. */
	public function run(): void {
		update_option( self::LAST_RUN, Services::now(), false );
		$started = microtime( true );
		try {
			$this->mark_abandoned();
			$this->process_due( $started );
			$this->process_deferred( 'sms' );
			$this->s->payments()->run();
			$this->mark_lost();
			$this->s->repo()->purge_anonymous( Services::gmt( Services::now() - max( 1, (int) $this->s->opt( 'anonymous_ttl_hours', 48 ) ) * HOUR_IN_SECONDS ) );
		} catch ( \Throwable $e ) {
			Services::log( 'Dispatcher error: ' . $e->getMessage(), 'error' );
		}
		do_action( 'pagapress_recovery_dispatched' );
	}

	public function daily(): void {
		try {
			$coupons = $this->s->coupons()->cleanup();
			$purged  = $this->s->repo()->purge_older_than( Services::gmt( Services::now() - max( 7, (int) $this->s->opt( 'retention_days', 90 ) ) * DAY_IN_SECONDS ) );
			if ( $coupons || $purged ) {
				Services::log( sprintf( 'Daily cleanup: %d expired coupons deleted, %d carts purged (retention).', $coupons, $purged ) );
			}
		} catch ( \Throwable $e ) {
			Services::log( 'Daily cleanup error: ' . $e->getMessage(), 'error' );
		}
	}

	// ----------------------------------------------------------- Abandonment.

	public function mark_abandoned(): int {
		$minutes = max( 5, (int) $this->s->opt( 'abandon_minutes', 15 ) );
		$ids     = $this->s->repo()->ids_to_abandon( Services::gmt( Services::now() - $minutes * MINUTE_IN_SECONDS ) );
		$n       = 0;
		foreach ( $ids as $id ) {
			$cart = $this->s->repo()->find( $id );
			if ( $cart && $this->abandon( $cart ) ) {
				$n++;
			}
		}
		return $n;
	}

	/** Is it too late for something that was due at $due? Then a reminder would come out of the blue. */
	public static function too_late( int $due, int $now, int $limit = self::TOO_LATE ): bool {
		return $due > 0 && $now - $due > $limit;
	}

	private function limit(): int {
		/**
		 * How late a reminder may still be sent, in seconds.
		 *
		 * @param int $seconds Two days.
		 */
		return max( HOUR_IN_SECONDS, (int) apply_filters( 'pagapress_recovery_too_late', self::TOO_LATE ) );
	}

	/** active → abandoned; decide eligibility + holdout, schedule the next step. */
	public function abandon( array $cart ): bool {
		$repo  = $this->s->repo();
		$now   = Services::now();
		$steps = $this->s->steps();
		$first = empty( $cart['abandoned_at_gmt'] );

		$reason = Rules::evaluate( $this->rules_input( $cart ), $this->rules_config() );
		if ( '' === $reason && self::too_late( Services::ts( $cart['last_activity_gmt'] ), $now, $this->limit() + max( 5, (int) $this->s->opt( 'abandon_minutes', 15 ) ) * MINUTE_IN_SECONDS ) ) {
			$reason = 'too_late';
		}
		$reason = (string) apply_filters( 'pagapress_recovery_ineligible_reason', $reason, $cart );

		$holdout = (bool) $cart['holdout'];
		if ( $first && '' === $reason ) {
			$holdout = Sequence::is_holdout( $cart['id'] . '|' . $this->s->secret(), (int) $this->s->opt( 'holdout_percent', 0 ) );
		}
		$older = '' === $reason && ! $holdout && '' !== (string) $cart['email'] ? $repo->in_sequence( (string) $cart['email'], (int) $cart['id'] ) : array();
		// Someone who left carts on two devices gets one series of emails: this cart goes on where the other one was.
		$from = max( array_merge( array( 1, (int) $cart['next_step'] ), array_map( 'intval', array_column( $older, 'next_step' ) ) ) );
		$next = '' === $reason ? Sequence::next_send( $steps, $from, $now, $repo->last_sent_ts( (int) $cart['id'] ), $holdout ) : null;

		$meta = (array) $cart['meta'];
		if ( '' !== $reason ) {
			$meta['ineligible'] = $reason;
		} else {
			unset( $meta['ineligible'] );
		}
		if ( $next && in_array( $meta['stopped'] ?? '', array( 'newer_cart', 'too_late' ), true ) ) {
			unset( $meta['stopped'] ); // The shopper came back to this cart: its emails go on.
		}
		$data = array(
			'abandoned_at_gmt' => Services::gmt( $now ),
			'holdout'          => $holdout ? 1 : 0,
			'next_send_gmt'    => $next ? Services::gmt( $next['ts'] ) : null,
			'next_step'        => $next ? (int) $next['step'] : ( '' === $reason && ! $holdout ? 0 : (int) $cart['next_step'] ),
			'meta'             => $meta,
		);
		$token = '';
		if ( $first || '' === (string) $cart['token_hash'] || Services::ts( $cart['token_expires_gmt'] ) < $now ) {
			$token                     = Token::generate();
			$data['token_hash']        = Token::hash( $token, $this->s->secret() );
			$data['token_expires_gmt'] = Services::gmt( $now + max( 1, (int) $this->s->opt( 'token_days', 14 ) ) * DAY_IN_SECONDS );
		}
		if ( ! $repo->transition( $cart, Status::ABANDONED, $data ) ) {
			return false;
		}
		foreach ( $older as $other ) {
			$repo->update( (int) $other['id'], array( 'next_step' => 0, 'next_send_gmt' => null, 'meta' => array_merge( (array) $other['meta'], array( 'stopped' => 'newer_cart' ) ) ) );
		}
		if ( ! $first ) {
			return true;
		}

		$cart = array_merge( $cart, $data, array( 'status' => Status::ABANDONED ) );
		$url  = '' !== $token ? $this->s->link()->recovery_url( $token, 0 ) : '';
		Events::track(
			'cart_abandoned',
			array(
				'object_id' => (int) $cart['id'],
				'value'     => (float) $cart['total'],
				'holdout'   => $holdout ? 1 : 0,
			)
		);
		do_action( 'pagapress_recovery_cart_abandoned', $cart, $url );
		$this->s->webhooks()->send( 'cart.abandoned', $this->s->webhooks()->cart_payload( $cart, array( 'recovery_url' => $url, 'eligible' => '' === $reason, 'holdout' => $holdout ) ) );

		if ( 'too_late' !== $reason && $this->s->opt( 'owner_alert', false ) && (float) $cart['total'] >= (float) $this->s->opt( 'owner_alert_threshold', 200 ) && '' !== (string) $cart['email'] ) {
			$this->s->emails()->owner_alert( $cart );
		}
		return true;
	}

	public function mark_lost(): int {
		$steps    = $this->s->steps();
		$last     = 0;
		foreach ( $steps as $st ) {
			if ( ! empty( $st['enabled'] ) ) {
				$last = max( $last, (int) $st['delay_minutes'] * 60 );
			}
		}
		$cutoff = Services::now() - $last - max( 1, (int) $this->s->opt( 'lost_days', 7 ) ) * DAY_IN_SECONDS;
		$n      = 0;
		foreach ( $this->s->repo()->ids_to_lose( Services::gmt( $cutoff ) ) as $id ) {
			$cart = $this->s->repo()->find( $id );
			if ( $cart && $this->s->repo()->transition( $cart, Status::LOST ) ) {
				$n++;
				do_action( 'pagapress_recovery_cart_lost', $cart );
				$this->s->webhooks()->send( 'cart.lost', $this->s->webhooks()->cart_payload( $cart ) );
			}
		}
		return $n;
	}

	// ----------------------------------------------------------------- Sends.

	public function process_due( float $started = 0.0 ): int {
		$ids    = $this->s->repo()->ids_due( Services::gmt(), (int) apply_filters( 'pagapress_recovery_batch_size', self::BATCH ) );
		$budget = (int) apply_filters( 'pagapress_recovery_time_budget', 45 );
		$n      = 0;
		foreach ( $ids as $id ) {
			if ( $started && ( microtime( true ) - $started ) > $budget ) {
				break; // Leave the rest for the next run instead of hitting a timeout.
			}
			if ( ! $this->s->repo()->lock( $id ) ) {
				continue;
			}
			try {
				$this->process_cart( $id );
				$n++;
			} catch ( \Throwable $e ) {
				Services::log( sprintf( 'Cart #%d send error: %s', $id, $e->getMessage() ), 'error' );
			} finally {
				$this->s->repo()->unlock( $id );
			}
		}
		return $n;
	}

	/**
	 * Send the cart's next step on all channels and schedule the following one.
	 *
	 * @param int  $id    Cart id.
	 * @param bool $force Admin "send next now" (ignores paused + schedule time).
	 * @return string Outcome: sent | failed | retry | skipped:<reason> | none.
	 */
	public function process_cart( int $id, bool $force = false ): string {
		$repo = $this->s->repo();
		$cart = $repo->find( $id );
		if ( ! $cart || ! Status::is_sendable( $cart['status'] ) || ( $cart['paused'] && ! $force ) || ( $cart['holdout'] && ! $force ) ) {
			return 'none';
		}
		$steps = $this->s->steps();
		// 0: every email was sent, or they were cancelled or stopped. "Send now" does not start them again.
		$n = (int) $cart['next_step'] > 0 ? Sequence::next_enabled( $steps, (int) $cart['next_step'] ) : 0;
		if ( 0 === $n ) {
			$repo->update( $id, array( 'next_step' => 0, 'next_send_gmt' => null ) );
			return 'none';
		}
		$step = $steps[ $n ];
		if ( ! $force && self::too_late( Services::ts( $cart['next_send_gmt'] ), Services::now(), $this->limit() ) ) {
			$repo->log_skip( $id, $n, 'email', 'too_late' );
			$repo->update( $id, array( 'next_step' => 0, 'next_send_gmt' => null, 'meta' => array_merge( (array) $cart['meta'], array( 'stopped' => 'too_late' ) ) ) );
			return 'skipped:too_late';
		}

		$block = $this->presend_block( $cart );
		if ( '' !== $block ) {
			$repo->log_skip( $id, $n, 'email', $block );
			if ( 'ordered' === $block ) {
				return 'skipped:ordered';
			}
			if ( 'recent_order' === $block ) {
				$this->advance( $cart, $steps, $n );
			} else {
				$repo->update( $id, array( 'next_send_gmt' => null ) );
			}
			return 'skipped:' . $block;
		}

		$outcome = $this->send_channel( 'email', $cart, $step, $n );

		$sms = $this->s->channels()['sms'] ?? null;
		if ( $sms && $sms->is_enabled() && ! empty( $step['sms'] ) ) {
			$this->schedule_sms( $cart, $step, $n );
		}

		if ( 'retry' === $outcome['result'] ) {
			$repo->update( $id, array( 'next_send_gmt' => Services::gmt( (int) $outcome['retry_at'] ) ) );
			return 'retry';
		}
		if ( 'failed' === $outcome['result'] ) {
			// Hard failure after all retries: stop the sequence (likely a dead address) instead of looping.
			$meta            = (array) $cart['meta'];
			$meta['stopped'] = 'delivery_failed';
			$repo->update( $id, array( 'next_step' => 0, 'next_send_gmt' => null, 'meta' => $meta ) );
			return 'failed';
		}
		$this->advance( $cart, $steps, $n );
		return $outcome['result'];
	}

	private function advance( array $cart, array $steps, int $n ): void {
		$next = Sequence::next_send( $steps, $n + 1, Services::ts( $cart['abandoned_at_gmt'] ), $this->s->repo()->last_sent_ts( (int) $cart['id'] ), (bool) $cart['holdout'] );
		$this->s->repo()->update(
			(int) $cart['id'],
			array(
				'next_step'     => $next ? (int) $next['step'] : 0,
				'next_send_gmt' => $next ? Services::gmt( $next['ts'] ) : null,
			)
		);
	}

	/**
	 * Final eligibility re-check right before sending ('' = go).
	 */
	private function presend_block( array $cart ): string {
		if ( ! Status::is_sendable( $cart['status'] ) ) {
			return 'status';
		}
		if ( 'checkbox' === $this->s->opt( 'consent_mode', 'notice' ) && empty( $cart['consent_gmt'] ) ) {
			return 'no_consent';
		}
		$repo = $this->s->repo();
		if ( '' !== (string) $cart['email'] && $repo->is_suppressed( (string) $cart['email'], 'email' ) ) {
			$repo->transition( $cart, Status::UNSUBSCRIBED, array( 'next_send_gmt' => null ) );
			return 'suppressed';
		}
		// At least as far back as the cart: an order made while this tool was off counts too.
		$hours    = max( (int) $this->s->opt( 'recheck_hours', 72 ), (int) ceil( ( Services::now() - Services::ts( $cart['last_activity_gmt'] ) ) / HOUR_IN_SECONDS ) );
		$order_id = $this->s->conversion()->recent_order( (string) $cart['email'], (int) $cart['user_id'], $hours );
		if ( $order_id ) {
			$order = wc_get_order( $order_id );
			if ( $order && $order->get_date_created() && $order->get_date_created()->getTimestamp() >= Services::ts( $cart['created_gmt'] ) - HOUR_IN_SECONDS ) {
				$this->s->conversion()->handle( $order ); // Missed conversion hook: close the cart now.
				$fresh = $repo->find( (int) $cart['id'] );
				if ( $fresh && Status::ABANDONED === $fresh['status'] ) {
					$repo->transition( $fresh, Status::CONVERTED, array( 'order_id' => $order_id, 'order_total' => OrderStats::order_net( $order ), 'order_counts' => OrderStats::order_counts( $order ) ? 1 : 0, 'next_send_gmt' => null ) );
				}
				return 'ordered';
			}
			return 'recent_order';
		}
		return '';
	}

	/**
	 * Send one channel for one step. Idempotent via the (cart, step, channel) unique key.
	 *
	 * @return array{result: string, retry_at?: int}
	 */
	public function send_channel( string $channel_id, array $cart, array $step, int $n ): array {
		$channels = $this->s->channels();
		$channel  = $channels[ $channel_id ] ?? null;
		$repo     = $this->s->repo();
		if ( ! $channel || ! $channel->is_enabled() ) {
			return array( 'result' => 'skipped' );
		}
		$reason = $channel->skip_reason( $cart, $step );
		if ( '' !== $reason ) {
			$repo->log_skip( (int) $cart['id'], $n, $channel_id, $reason );
			return array( 'result' => 'skipped:' . $reason );
		}
		if ( ! apply_filters( 'pagapress_recovery_before_send', true, $cart, $n, $channel_id, $step ) ) {
			$repo->log_skip( (int) $cart['id'], $n, $channel_id, 'filtered' );
			return array( 'result' => 'skipped:filtered' );
		}

		$row = $repo->reserve_message( (int) $cart['id'], $n, $channel_id, Services::gmt() );
		if ( ! $row ) {
			return array( 'result' => 'failed' );
		}
		if ( in_array( $row['status'], array( 'sent', 'clicked', 'opened' ), true ) ) {
			return array( 'result' => 'duplicate' ); // Already delivered: never send twice.
		}
		if ( 'failed' === $row['status'] && (int) $row['attempts'] >= Sequence::MAX_ATTEMPTS ) {
			return array( 'result' => 'failed' );
		}
		$attempts = (int) $row['attempts'] + 1;

		// Coupon: created once per step, at send time only; reused by retries and by the SMS of the same step.
		$coupon = array();
		$code   = (string) $row['coupon_code'];
		if ( '' === $code && 'email' !== $channel_id ) {
			$email_row = $repo->message( (int) $cart['id'], $n, 'email' );
			$code      = $email_row ? (string) $email_row['coupon_code'] : '';
		}
		if ( '' !== $code ) {
			$coupon = array( 'code' => $code, 'expires' => Coupons::expiry_ts( $code ) );
		} elseif ( ! empty( $step['coupon'] ) ) {
			$why = $this->s->coupons()->block_reason( $cart );
			if ( '' === $why ) {
				$coupon = (array) $this->s->coupons()->create( $cart, $n );
			} else {
				$repo->update_message( (int) $row['id'], array( 'error' => 'no_coupon:' . $why ) );
			}
		}

		$token        = Token::generate();
		$recovery_url = $this->s->link()->recovery_url( $token, $n );
		$unsub_url    = $this->s->link()->unsubscribe_url( $cart );

		$locale   = (string) apply_filters( 'pagapress_recovery_locale', (string) $cart['locale'], $cart );
		// An email whose words nobody has changed is Paga's own. Told apart before switching to the shopper's
		// language.
		$saved    = isset( Settings::all()['recovery']['sequence'] );
		$ours     = ! $saved || $this->has_own_words( $step, $n );
		$switched = '' !== $locale && function_exists( 'switch_to_locale' ) && $locale !== determine_locale() && switch_to_locale( $locale );
		try {
			if ( $ours && '' !== $locale && determine_locale() === $locale ) {
				// It exists in the shopper's language too. A translation the owner made in WPML or Polylang wins.
				$own    = $saved ? ( Sequence::defaults()[ $n - 1 ] ?? $step ) : ( $this->s->steps()[ $n ] ?? $step );
				$theirs = $this->s->emails()->translate_step( $step, $locale );
				$before = $step['subject'] . $step['body'];
				foreach ( Sequence::WORDS as $field ) {
					if ( $theirs[ $field ] === $step[ $field ] ) {
						$step[ $field ] = $own[ $field ];
					}
				}
				$step['translated'] = $before !== $step['subject'] . $step['body'];
			}
			$reader = array( 'locale' => $locale ) + $cart;
			$vars   = $this->s->emails()->vars( $reader, $recovery_url, $unsub_url, $coupon );
			$result = $channel->send(
				$reader,
				$step,
				array(
					'vars'            => $vars,
					'unsubscribe_url' => $unsub_url,
					'recovery_url'    => $recovery_url,
				)
			);
		} catch ( \Throwable $e ) {
			$result = array( 'ok' => false, 'error' => $e->getMessage() );
		} finally {
			if ( $switched ) {
				restore_previous_locale();
			}
		}

		$update = array(
			'attempts'    => $attempts,
			'token_hash'  => Token::hash( $token, $this->s->secret() ),
			'coupon_code' => (string) ( $coupon['code'] ?? '' ),
		);
		if ( ! empty( $result['ok'] ) ) {
			$update['status']   = 'sent';
			$update['sent_gmt'] = Services::gmt();
			$update['error']    = null;
			$repo->update_message( (int) $row['id'], $update );
			update_option( self::LAST_SEND, Services::now(), false );

			Events::track(
				'recovery_email_sent',
				array(
					'object_id' => (int) $cart['id'],
					'step'      => $n,
					'channel'   => $channel_id,
					'value'     => (float) $cart['total'],
					'coupon'    => '' !== (string) ( $coupon['code'] ?? '' ) ? 1 : 0,
				)
			);
			do_action( 'pagapress_recovery_message_sent', $cart, $n, $channel_id, $recovery_url );
			$this->s->webhooks()->send(
				'message.sent',
				$this->s->webhooks()->cart_payload(
					$cart,
					array(
						'step'         => $n,
						'channel'      => $channel_id,
						'coupon_code'  => (string) ( $coupon['code'] ?? '' ),
						'recovery_url' => $recovery_url,
					)
				)
			);
			return array( 'result' => 'sent' );
		}

		$update['error'] = substr( (string) ( $result['error'] ?? 'unknown' ), 0, 500 );
		$retry           = Sequence::retry_at( $attempts, Services::now() );
		$update['status'] = null === $retry ? 'failed' : ( 'email' === $channel_id ? 'failed' : 'scheduled' );
		if ( null !== $retry && 'email' !== $channel_id ) {
			$update['scheduled_gmt'] = Services::gmt( $retry );
		}
		if ( 'failed' === $update['status'] ) {
			$update['scheduled_gmt'] = Services::gmt(); // When it failed: shown as "Last problem".
		}
		$repo->update_message( (int) $row['id'], $update );
		Services::log( sprintf( 'Cart #%d step %d %s failed (attempt %d): %s', $cart['id'], $n, $channel_id, $attempts, $update['error'] ), 'warning' );
		return null === $retry ? array( 'result' => 'failed' ) : array( 'result' => 'retry', 'retry_at' => $retry );
	}

	/**
	 * Whether a saved step still has Paga's words. They were saved in the language of the owner's screens: the site's, or
	 * English in many shops that are not.
	 */
	private function has_own_words( array $step, int $n ): bool {
		foreach ( array_unique( array( get_locale(), 'en_US' ) ) as $locale ) {
			$switched = function_exists( 'switch_to_locale' ) && $locale !== determine_locale() && switch_to_locale( $locale );
			$default  = Sequence::defaults()[ $n - 1 ] ?? null;
			if ( $switched ) {
				restore_previous_locale();
			}
			if ( $default && Sequence::is_default_text( $step, $default ) ) {
				return true;
			}
		}
		return false;
	}

	/** SMS goes out with its step, unless that falls in quiet hours (store timezone): then deferred. */
	private function schedule_sms( array $cart, array $step, int $n ): void {
		$sms = $this->s->channels()['sms'];
		if ( '' !== $sms->skip_reason( $cart, $step ) ) {
			$this->s->repo()->log_skip( (int) $cart['id'], $n, 'sms', $sms->skip_reason( $cart, $step ) );
			return;
		}
		$offset = (int) ( wp_timezone()->getOffset( new \DateTime( 'now', new \DateTimeZone( 'UTC' ) ) ) );
		$when   = Sequence::apply_quiet_hours( Services::now(), (int) $this->s->opt( 'sms_quiet_start', 21 ), (int) $this->s->opt( 'sms_quiet_end', 9 ), $offset );
		if ( $when <= Services::now() ) {
			$this->send_channel( 'sms', $cart, $step, $n );
			return;
		}
		$this->s->repo()->reserve_message( (int) $cart['id'], $n, 'sms', Services::gmt( $when ) );
	}

	/** Deferred messages (SMS after quiet hours, SMS retries). */
	public function process_deferred( string $channel ): int {
		$repo  = $this->s->repo();
		$steps = $this->s->steps();
		$n     = 0;
		foreach ( $repo->due_scheduled_messages( $channel, Services::gmt() ) as $row ) {
			$cart_id = (int) $row['cart_id'];
			if ( ! $repo->lock( $cart_id ) ) {
				continue;
			}
			try {
				$cart = $repo->find( $cart_id );
				$step = $steps[ (int) $row['step'] ] ?? null;
				if ( ! $cart || ! $step || self::too_late( Services::ts( $row['scheduled_gmt'] ), Services::now(), $this->limit() ) || '' !== $this->presend_block( $cart ) ) {
					$repo->update_message( (int) $row['id'], array( 'status' => 'skipped', 'error' => 'not_eligible' ) );
					continue;
				}
				$this->send_channel( $channel, $cart, $step, (int) $row['step'] );
				$n++;
			} finally {
				$repo->unlock( $cart_id );
			}
		}
		return $n;
	}

	/** Admin: send the next step now. */
	public function send_now( int $id ): string {
		$repo = $this->s->repo();
		$cart = $repo->find( $id );
		if ( ! $cart ) {
			return 'none';
		}
		if ( Status::ACTIVE === $cart['status'] ) {
			$this->abandon( $cart );
		}
		if ( ! $repo->lock( $id ) ) {
			return 'locked';
		}
		try {
			return $this->process_cart( $id, true );
		} finally {
			$repo->unlock( $id );
		}
	}

	// ---------------------------------------------------------------- Health.

	public function is_stale(): bool {
		$last = (int) get_option( self::LAST_RUN, 0 );
		$ref  = $last ? $last : (int) get_option( self::INSTALLED, 0 );
		return ! function_exists( 'as_schedule_recurring_action' ) || ( $ref > 0 && Services::now() - $ref > self::STALE );
	}

	public function dead_scheduler_notice(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! $this->is_stale() ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$id     = $screen ? (string) $screen->id : '';
		$tab    = isset( $_GET['tab'] ) && is_string( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Only decides whether the notice shows.
		if ( false === strpos( $id, 'pagapress-recovery' ) || 'health' !== $tab ) {
			return; // How to fix it. The other cart recovery screens and the Overview say that something is wrong and link here.
		}
		echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Reminders are waiting: the background tasks of your site have not run for more than 30 minutes.', 'paga' ) . '</strong></p>';
		echo '<p>' . esc_html__( 'WordPress runs them when somebody visits, so a quiet site can fall behind, and some hosts switch them off. To fix it, ask your web host for a timer (a "cron job") that opens this address every 5 minutes:', 'paga' ) . '<br /><code>' . esc_html( site_url( 'wp-cron.php?doing_wp_cron' ) ) . '</code></p>';
		echo '<details><summary>' . esc_html__( 'Ready-made lines for a server', 'paga' ) . '</summary>';
		echo '<p><code>*/5 * * * * wget -q -O - ' . esc_html( site_url( 'wp-cron.php?doing_wp_cron' ) ) . ' &gt;/dev/null 2&gt;&amp;1</code></p>';
		echo '<p>' . esc_html__( 'or with WP-CLI:', 'paga' ) . ' <code>*/5 * * * * cd ' . esc_html( untrailingslashit( ABSPATH ) ) . ' &amp;&amp; wp action-scheduler run --group=pagapress --quiet</code></p></details></div>';
	}

	// --------------------------------------------------------------- Helpers.

	private function rules_input( array $cart ): array {
		$products = array();
		$cats     = array();
		foreach ( (array) $cart['cart_contents'] as $item ) {
			$products[] = (int) ( $item['product_id'] ?? 0 );
			$products[] = (int) ( $item['variation_id'] ?? 0 );
			$cats       = array_merge( $cats, (array) ( $item['categories'] ?? array() ) );
		}
		$roles = array();
		if ( (int) $cart['user_id'] > 0 ) {
			$user  = get_userdata( (int) $cart['user_id'] );
			$roles = $user ? (array) $user->roles : array();
		}
		return array(
			'total'        => (float) $cart['total'],
			'product_ids'  => array_values( array_filter( $products ) ),
			'category_ids' => array_values( array_unique( array_map( 'intval', $cats ) ) ),
			'roles'        => $roles,
			'has_contact'  => '' !== (string) $cart['email'] || '' !== (string) $cart['phone'],
		);
	}

	private function rules_config(): array {
		return array(
			'min_total'          => (float) $this->s->opt( 'min_total', 0 ),
			'exclude_roles'      => (array) $this->s->opt( 'exclude_roles', array() ),
			'exclude_products'   => (array) $this->s->opt( 'exclude_products', array() ),
			'exclude_categories' => (array) $this->s->opt( 'exclude_categories', array() ),
			'include_categories' => (array) $this->s->opt( 'include_categories', array() ),
		);
	}
}
