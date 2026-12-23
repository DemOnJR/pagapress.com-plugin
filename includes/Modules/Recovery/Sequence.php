<?php
/**
 * Email sequence model and scheduling math (pure, no WordPress calls).
 *
 * Steps are numbered 1..MAX_STEPS. A cart's `next_step` is the step number to send next (0 = done).
 * All timestamps are UTC unix seconds.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Recovery;

defined( 'ABSPATH' ) || exit;

final class Sequence {

	const MAX_STEPS = 5;

	/** Minimum gap between two messages of the same cart (prevents bursts after a scheduler outage). */
	const MIN_GAP = 3600;

	/** Retry back-off in seconds for attempt 1, 2 (attempt 3 = final failure). */
	const RETRY_DELAYS = array( 900, 3600 );

	const MAX_ATTEMPTS = 3;

	/** The texts of an email that Paga has its own translations of. */
	const WORDS = array( 'subject', 'preheader', 'heading', 'body' );

	/** Default step definition. */
	public static function blank_step(): array {
		return array(
			'enabled'   => false,
			'delay'     => 60,
			'unit'      => 'minutes',
			'subject'   => '',
			'preheader' => '',
			'heading'   => '',
			'body'      => '',
			'coupon'    => false,
			'sms'       => false,
			'sms_body'  => '',
		);
	}

	/**
	 * Normalize a raw steps array (from settings/editor) to exactly MAX_STEPS well-typed steps.
	 * Delay is converted to minutes in `delay_minutes`.
	 *
	 * @param mixed $raw Steps (list) from storage.
	 * @return array<int, array> keyed 1..MAX_STEPS
	 */
	public static function normalize( $raw ): array {
		$raw   = is_array( $raw ) ? array_values( $raw ) : array();
		$steps = array();
		for ( $i = 0; $i < self::MAX_STEPS; $i++ ) {
			$in   = isset( $raw[ $i ] ) && is_array( $raw[ $i ] ) ? $raw[ $i ] : array();
			$step = array_merge( self::blank_step(), array_intersect_key( $in, self::blank_step() ) );

			$step['enabled'] = self::bool( $step['enabled'] );
			$step['coupon']  = self::bool( $step['coupon'] );
			$step['sms']     = self::bool( $step['sms'] );
			$step['unit']    = in_array( $step['unit'], array( 'minutes', 'hours', 'days' ), true ) ? $step['unit'] : 'minutes';
			$step['delay']   = max( 0, (int) $step['delay'] );
			foreach ( array( 'subject', 'preheader', 'heading', 'body', 'sms_body' ) as $k ) {
				$step[ $k ] = is_scalar( $step[ $k ] ) ? (string) $step[ $k ] : '';
			}
			$step['delay_minutes'] = self::to_minutes( $step['delay'], $step['unit'] );
			$step['number']        = $i + 1;
			$steps[ $i + 1 ]       = $step;
		}
		return $steps;
	}

	public static function to_minutes( int $delay, string $unit ): int {
		$mult = array(
			'minutes' => 1,
			'hours'   => 60,
			'days'    => 1440,
		);
		return max( 0, $delay ) * ( $mult[ $unit ] ?? 1 );
	}

	/**
	 * First enabled step number >= $from (0 when none).
	 *
	 * @param array $steps Normalized steps.
	 * @param int   $from  Step number to start from.
	 */
	public static function next_enabled( array $steps, int $from ): int {
		for ( $n = max( 1, $from ); $n <= self::MAX_STEPS; $n++ ) {
			if ( ! empty( $steps[ $n ]['enabled'] ) ) {
				return $n;
			}
		}
		return 0;
	}

	public static function enabled_count( array $steps ): int {
		return count( array_filter( $steps, static function ( $s ) { return ! empty( $s['enabled'] ); } ) );
	}

	/**
	 * Compute when the next message of a cart is due.
	 *
	 * @param array $steps        Normalized steps.
	 * @param int   $from_step    Step number to look from (inclusive).
	 * @param int   $abandoned_ts When the cart was (last) abandoned.
	 * @param int   $last_sent_ts When the previous message was sent (0 = none). Enforces MIN_GAP.
	 * @param bool  $holdout      Cart is in the holdout control group: never schedule.
	 * @param int   $min_gap      Minimum seconds since the last message.
	 * @return array|null ['step' => int, 'ts' => int] or null when nothing is left to send.
	 */
	public static function next_send( array $steps, int $from_step, int $abandoned_ts, int $last_sent_ts = 0, bool $holdout = false, int $min_gap = self::MIN_GAP ): ?array {
		if ( $holdout ) {
			return null;
		}
		$step = self::next_enabled( $steps, $from_step );
		if ( 0 === $step ) {
			return null;
		}
		$ts = $abandoned_ts + 60 * (int) $steps[ $step ]['delay_minutes'];
		if ( $last_sent_ts > 0 ) {
			$ts = max( $ts, $last_sent_ts + max( 0, $min_gap ) );
		}
		return array(
			'step' => $step,
			'ts'   => $ts,
		);
	}

	/**
	 * Retry time after a failed attempt, or null when the attempt budget is spent.
	 *
	 * @param int $attempts Attempts made so far (including the failed one).
	 * @param int $now      Current time.
	 */
	public static function retry_at( int $attempts, int $now ): ?int {
		if ( $attempts >= self::MAX_ATTEMPTS || $attempts < 1 ) {
			return null;
		}
		return $now + self::RETRY_DELAYS[ min( $attempts, count( self::RETRY_DELAYS ) ) - 1 ];
	}

	/**
	 * Deterministic holdout assignment (same cart always lands in the same group).
	 *
	 * @param string $seed    Stable seed, e.g. cart id + site secret.
	 * @param int    $percent 0..100 share of carts kept as control group.
	 */
	public static function is_holdout( string $seed, int $percent ): bool {
		$percent = max( 0, min( 100, $percent ) );
		if ( 0 === $percent ) {
			return false;
		}
		if ( 100 === $percent ) {
			return true;
		}
		$bucket = hexdec( substr( hash( 'sha256', $seed ), 0, 8 ) ) % 100;
		return $bucket < $percent;
	}

	/**
	 * Push a timestamp out of quiet hours (local time). Window may wrap midnight (e.g. 21 → 9).
	 *
	 * @param int $ts             UTC timestamp.
	 * @param int $start_hour     Quiet hours start (0-23, local).
	 * @param int $end_hour       Quiet hours end (0-23, local), exclusive.
	 * @param int $offset_seconds Local timezone offset from UTC in seconds.
	 * @return int UTC timestamp at or after $ts outside quiet hours.
	 */
	public static function apply_quiet_hours( int $ts, int $start_hour, int $end_hour, int $offset_seconds ): int {
		$start_hour = max( 0, min( 23, $start_hour ) );
		$end_hour   = max( 0, min( 23, $end_hour ) );
		if ( $start_hour === $end_hour ) {
			return $ts; // No quiet window.
		}
		$local = $ts + $offset_seconds;
		$hour  = (int) gmdate( 'G', $local );
		$wraps = $start_hour > $end_hour;
		$quiet = $wraps ? ( $hour >= $start_hour || $hour < $end_hour ) : ( $hour >= $start_hour && $hour < $end_hour );
		if ( ! $quiet ) {
			return $ts;
		}
		$day_start = $local - ( $local % 86400 );
		$end_local = $day_start + $end_hour * 3600;
		if ( $end_local <= $local ) {
			$end_local += 86400;
		}
		return $end_local - $offset_seconds;
	}

	/**
	 * Check a sequence before it is saved. Steps keep their slot: a cart's `next_step` points at a slot,
	 * so re-sorting or compacting slots on save would make carts mid-sequence skip or repeat an email.
	 * An enabled step that could not work (no subject, or no recovery link) is switched off, its text kept.
	 *
	 * @param array $steps List of raw steps in slot order (index 0 = step 1).
	 * @return array{steps: array, issues: array<int, array{code: string, step: int}>}
	 */
	public static function check( array $steps ): array {
		$steps  = array_values( $steps );
		$issues = array();
		$prev   = -1;
		$prev_n = 0;
		foreach ( $steps as $i => $s ) {
			if ( empty( $s['enabled'] ) ) {
				continue;
			}
			$n = $i + 1;
			if ( '' === trim( (string) ( $s['subject'] ?? '' ) ) ) {
				$issues[]                 = array( 'code' => 'no_subject', 'step' => $n );
				$steps[ $i ]['enabled'] = false;
			}
			$body = (string) ( $s['body'] ?? '' );
			if ( false === strpos( $body, '{recovery_link}' ) && false === strpos( $body, '{checkout_button}' ) ) {
				$issues[]                 = array( 'code' => 'no_link', 'step' => $n );
				$steps[ $i ]['enabled'] = false;
			}
			if ( empty( $steps[ $i ]['enabled'] ) ) {
				continue;
			}
			$minutes = self::to_minutes( (int) ( $s['delay'] ?? 0 ), (string) ( $s['unit'] ?? 'minutes' ) );
			if ( $minutes < $prev ) {
				$issues[] = array( 'code' => 'earlier_than_previous', 'step' => $n, 'previous' => $prev_n );
			}
			$prev   = max( $prev, $minutes );
			$prev_n = $n;
		}
		return array(
			'steps'  => $steps,
			'issues' => $issues,
		);
	}

	/**
	 * The stored text when the posted one is the same apart from line endings, so that opening an email and saving it
	 * never rewrites it (the HTML filter would otherwise touch tables or links).
	 */
	public static function same_text( string $posted, string $stored ): bool {
		$plain = static function ( string $s ): string {
			return trim( str_replace( array( "\r\n", "\r" ), "\n", $s ) );
		};
		return $plain( $posted ) === $plain( $stored );
	}

	/** Whether the words of a step are still the ones Paga came with, so that they can be shown in another language. */
	public static function is_default_text( array $step, array $default ): bool {
		foreach ( self::WORDS as $field ) {
			if ( ! self::same_text( (string) ( $step[ $field ] ?? '' ), (string) ( $default[ $field ] ?? '' ) ) ) {
				return false;
			}
		}
		return true;
	}

	/** Lost after the sequence is over: last scheduled point + $lost_days. */
	public static function lost_at( array $steps, int $abandoned_ts, int $lost_days ): int {
		$last = 0;
		foreach ( $steps as $s ) {
			if ( ! empty( $s['enabled'] ) ) {
				$last = max( $last, (int) $s['delay_minutes'] * 60 );
			}
		}
		return $abandoned_ts + $last + max( 1, $lost_days ) * 86400;
	}

	/**
	 * Starter emails for the editor: the three defaults plus a last-chance and a plain personal note.
	 *
	 * @return array<string,array{label:string,subject:string,preheader:string,heading:string,body:string,coupon:bool}>
	 */
	public static function templates(): array {
		$d    = self::defaults();
		$pick = static function ( array $s, string $label ): array {
			return array(
				'label'     => $label,
				'subject'   => $s['subject'],
				'preheader' => $s['preheader'],
				'heading'   => $s['heading'],
				'body'      => $s['body'],
				'coupon'    => (bool) $s['coupon'],
			);
		};
		return array(
			'reminder'    => $pick( $d[0], __( 'Friendly reminder', 'paga' ) ),
			'waiting'     => $pick( $d[1], __( 'Cart is waiting', 'paga' ) ),
			'discount'    => $pick( $d[2], __( 'Discount to decide', 'paga' ) ),
			'last_chance' => array(
				'label'     => __( 'Last chance', 'paga' ),
				'subject'   => __( 'Last chance: your cart is about to expire', 'paga' ),
				'preheader' => __( 'We can only hold your items a little longer.', 'paga' ),
				'heading'   => __( 'Your cart expires soon', 'paga' ),
				'body'      => __( '<p>Hi {first_name},</p><p>We are still holding your cart, but not for much longer.</p>{if_coupon}<p>Your code <strong>{coupon_code}</strong> is valid until {coupon_expiry}.</p>{/if_coupon}{cart_items}<p>{checkout_button}</p><p>After that the items go back on the shelf.</p>', 'paga' ),
				'coupon'    => false,
			),
			'personal'    => array(
				'label'     => __( 'Personal note (plain)', 'paga' ),
				'subject'   => __( 'Can I help with your order?', 'paga' ),
				'preheader' => __( 'A quick note from {store_name}.', 'paga' ),
				'heading'   => __( 'Can I help?', 'paga' ),
				'body'      => __( '<p>Hi {first_name},</p><p>I saw you started an order at {store_name} and did not finish. Did something go wrong, or do you have a question I can answer? Just reply to this email.</p><p>Your cart is saved here: {recovery_link}</p><p>Thanks,<br />{store_name}</p>', 'paga' ),
				'coupon'    => false,
			),
		);
	}

	/** Default 3-step sequence (1 h, 24 h, 72 h, coupon on the last). */
	public static function defaults(): array {
		$base = array(
			array(
				'enabled'   => true,
				'delay'     => 1,
				'unit'      => 'hours',
				'subject'   => __( 'You left something in your cart', 'paga' ),
				'preheader' => __( 'Your items are saved. Pick up right where you left off.', 'paga' ),
				'heading'   => __( 'Still thinking it over?', 'paga' ),
				'body'      => __( '<p>Hi {first_name},</p><p>You left these items in your cart at {store_name}. We saved them for you:</p>{cart_items}<p>{checkout_button}</p><p>Questions? Just reply to this email.</p>', 'paga' ),
				'coupon'    => false,
			),
			array(
				'enabled'   => true,
				'delay'     => 24,
				'unit'      => 'hours',
				'subject'   => __( 'Your cart is waiting for you', 'paga' ),
				'preheader' => __( 'Complete your order in a minute.', 'paga' ),
				'heading'   => __( 'Your cart is still here', 'paga' ),
				'body'      => __( '<p>Hi {first_name},</p><p>Just a friendly reminder: your cart total is {cart_total}.</p>{cart_items}<p>{checkout_button}</p>', 'paga' ),
				'coupon'    => false,
			),
			array(
				'enabled'   => true,
				'delay'     => 72,
				'unit'      => 'hours',
				'subject'   => __( 'A little something to help you decide', 'paga' ),
				'preheader' => __( 'A personal discount for your cart, valid for a short time.', 'paga' ),
				'heading'   => __( 'Here is a discount for you', 'paga' ),
				'body'      => __( '<p>Hi {first_name},</p>{if_coupon}<p>Use the code <strong>{coupon_code}</strong> before {coupon_expiry}. It is already applied when you use the button below.</p>{/if_coupon}{cart_items}<p>{checkout_button}</p>', 'paga' ),
				'coupon'    => true,
			),
		);
		return array_map(
			static function ( $s ) {
				return array_merge( self::blank_step(), $s );
			},
			$base
		);
	}

	private static function bool( $v ): bool {
		return ! empty( $v ) && 'no' !== $v && '0' !== $v && 'false' !== $v;
	}
}
