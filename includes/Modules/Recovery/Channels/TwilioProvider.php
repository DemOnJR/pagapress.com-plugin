<?php
/**
 * Twilio Programmable Messaging adapter (REST, no SDK).
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Recovery\Channels;

defined( 'ABSPATH' ) || exit;

final class TwilioProvider implements SmsProviderInterface {

	/** @var string */
	private $sid;

	/** @var string */
	private $token;

	/** @var string Phone number (E.164) or Messaging Service SID (MG...). */
	private $from;

	public function __construct( string $sid, string $token, string $from ) {
		$this->sid   = trim( $sid );
		$this->token = trim( $token );
		$this->from  = trim( $from );
	}

	public function id(): string {
		return 'twilio';
	}

	public function send( string $to, string $body ): array {
		if ( ! preg_match( '/^AC[0-9a-f]{32}$/i', $this->sid ) ) {
			return array(
				'ok'    => false,
				'error' => 'Invalid Twilio Account SID',
				'id'    => '',
			);
		}
		$params = array(
			'To'   => $to,
			'Body' => $body,
		);
		if ( 0 === strpos( $this->from, 'MG' ) ) {
			$params['MessagingServiceSid'] = $this->from;
		} else {
			$params['From'] = $this->from;
		}
		$response = wp_remote_post(
			'https://api.twilio.com/2010-04-01/Accounts/' . rawurlencode( $this->sid ) . '/Messages.json',
			array(
				'timeout' => 15,
				'headers' => array(
					'Authorization' => 'Basic ' . base64_encode( $this->sid . ':' . $this->token ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
				),
				'body'    => $params,
			)
		);
		if ( is_wp_error( $response ) ) {
			return array(
				'ok'    => false,
				'error' => $response->get_error_message(),
				'id'    => '',
			);
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( $code >= 200 && $code < 300 && ! empty( $data['sid'] ) ) {
			return array(
				'ok'    => true,
				'error' => '',
				'id'    => (string) $data['sid'],
			);
		}
		$error = is_array( $data ) && ! empty( $data['message'] ) ? (string) $data['message'] : 'HTTP ' . $code;
		return array(
			'ok'    => false,
			'error' => substr( $error, 0, 300 ),
			'id'    => '',
			'code'  => is_array( $data ) ? (int) ( $data['code'] ?? 0 ) : 0,
		);
	}
}
