<?php
/**
 * A message channel (email built in, SMS via a pluggable provider). Add your own with the
 * `pagapress_recovery_channels` filter.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Recovery\Channels;

defined( 'ABSPATH' ) || exit;

interface ChannelInterface {

	/** Channel id stored in the message log (e.g. 'email', 'sms'). Max 20 chars. */
	public function id(): string;

	public function label(): string;

	/** Whether this channel is configured / switched on at all. */
	public function is_enabled(): bool;

	/**
	 * Why this cart cannot receive the step on this channel ('' = it can).
	 *
	 * @param array $cart Hydrated cart row.
	 * @param array $step Normalized sequence step.
	 */
	public function skip_reason( array $cart, array $step ): string;

	/**
	 * Send one message.
	 *
	 * @param array $cart    Hydrated cart row.
	 * @param array $step    Normalized step.
	 * @param array $context vars (merge-tag values), unsubscribe_url, recovery_url.
	 * @return array{ok: bool, error: string}
	 */
	public function send( array $cart, array $step, array $context ): array;
}
