<?php
/**
 * Answers to text messages: "STOP" ends them, "START" allows them again.
 *
 * Twilio stops texts to a number that answered STOP by itself. Here the shop learns of it too: from Twilio's call to
 * POST pagapress/v1/sms/incoming when the owner has entered that address there, else from the error Twilio gives on the
 * next text.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Recovery;

defined( 'ABSPATH' ) || exit;

final class SmsReplies {

	const TYPE  = 'sms';
	const ROUTE = '/sms/incoming';
	const STOP  = array( 'STOP', 'STOPALL', 'UNSUBSCRIBE', 'CANCEL', 'END', 'QUIT', 'REVOKE', 'OPTOUT' );
	const START = array( 'START', 'YES', 'UNSTOP' );

	/** Twilio: "Attempt to send to unsubscribed recipient". */
	const REFUSED = 21610;

	/** @var Services */
	private $s;

	public function __construct( Services $s ) {
		$this->s = $s;
	}

	public function hooks(): void {
		add_action(
			'rest_api_init',
			function () {
				register_rest_route(
					Rest::NS,
					self::ROUTE,
					array(
						'methods'             => 'POST',
						'callback'            => array( $this, 'receive' ),
						'permission_callback' => array( $this, 'is_twilio' ),
					)
				);
			}
		);
	}

	/** The address to enter in Twilio. */
	public static function url(): string {
		return rest_url( Rest::NS . self::ROUTE );
	}

	/**
	 * 'stop', 'start' or '' for anything else. Only the word alone counts, like at Twilio: "please stop by" is no STOP. Pure.
	 *
	 * @param string $text   The message.
	 * @param string $twilio Twilio's own verdict (OptOutType), when it sends one: it knows the words of other languages.
	 */
	public static function word( string $text, string $twilio = '' ): string {
		$twilio = strtoupper( trim( $twilio ) );
		if ( 'STOP' === $twilio || 'START' === $twilio ) {
			return strtolower( $twilio );
		}
		$text = strtoupper( trim( $text, " \t\r\n.!\"'" ) );
		if ( in_array( $text, self::STOP, true ) ) {
			return 'stop';
		}
		return in_array( $text, self::START, true ) ? 'start' : '';
	}

	/** Twilio's signature: the address and all fields in order of their names, signed with the auth token. Pure. */
	public static function signature( string $url, array $fields, string $token ): string {
		ksort( $fields );
		foreach ( $fields as $name => $value ) {
			$url .= $name . ( is_scalar( $value ) ? $value : '' );
		}
		return base64_encode( hash_hmac( 'sha1', $url, $token, true ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- The form Twilio signs in.
	}

	public function is_twilio( \WP_REST_Request $request ): bool {
		$token = trim( (string) $this->s->opt( 'twilio_token', '' ) );
		$given = (string) $request->get_header( 'x_twilio_signature' );
		if ( '' === $token || '' === $given ) {
			return false;
		}
		$fields = (array) $request->get_body_params();
		if ( trim( (string) $this->s->opt( 'twilio_sid', '' ) ) !== (string) ( $fields['AccountSid'] ?? '' ) ) {
			return false;
		}
		return hash_equals( self::signature( self::url(), $fields, $token ), $given );
	}

	public function receive( \WP_REST_Request $request ): \WP_REST_Response {
		$fields = (array) $request->get_body_params();
		$phone  = (string) ( $fields['From'] ?? '' );
		$word   = preg_match( '/^\+\d{6,15}$/', $phone ) ? self::word( (string) ( $fields['Body'] ?? '' ), (string) ( $fields['OptOutType'] ?? '' ) ) : '';
		if ( 'stop' === $word ) {
			$this->stop( $phone );
		} elseif ( 'start' === $word ) {
			$this->s->repo()->unsuppress( $phone, self::TYPE );
			do_action( 'pagapress_recovery_sms_started', $phone );
		}
		return new \WP_REST_Response( null, 204 ); // Twilio answers the shopper itself.
	}

	/** No more texts to this number ("+" and digits). Emails go on: they have their own unsubscribe link. */
	public function stop( string $phone ): void {
		$this->s->repo()->suppress( $phone, self::TYPE, 'sms_stop' );
		do_action( 'pagapress_recovery_sms_stopped', $phone );
	}
}
