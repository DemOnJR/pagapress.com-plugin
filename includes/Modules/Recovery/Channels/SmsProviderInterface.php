<?php
/**
 * SMS gateway adapter (Twilio built in; plug Vonage, MessageBird, WhatsApp Cloud API... via the
 * `pagapress_recovery_sms_provider` filter).
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Recovery\Channels;

defined( 'ABSPATH' ) || exit;

interface SmsProviderInterface {

	public function id(): string;

	/**
	 * Send a text message.
	 *
	 * @param string $to   E.164 phone number.
	 * @param string $body Plain text.
	 * @return array{ok: bool, error: string, id: string}
	 */
	public function send( string $to, string $body ): array;
}
