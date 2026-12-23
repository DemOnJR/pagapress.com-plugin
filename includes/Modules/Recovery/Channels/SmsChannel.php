<?php
/**
 * SMS channel: explicit SMS consent required, max one SMS per cart, quiet hours honoured by the dispatcher.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Recovery\Channels;

use PagaPress\Modules\Recovery\MergeTags;
use PagaPress\Modules\Recovery\Services;
use PagaPress\Modules\Recovery\SmsReplies;

defined( 'ABSPATH' ) || exit;

final class SmsChannel implements ChannelInterface {

	const MAX_PER_CART = 1;

	/** @var Services */
	private $s;

	/** @var SmsProviderInterface|null */
	private $provider;

	public function __construct( Services $s, ?SmsProviderInterface $provider ) {
		$this->s        = $s;
		$this->provider = $provider;
	}

	public function id(): string {
		return 'sms';
	}

	public function label(): string {
		return __( 'SMS', 'paga' );
	}

	public function is_enabled(): bool {
		return (bool) $this->s->opt( 'sms_enabled', false ) && null !== $this->provider;
	}

	public function skip_reason( array $cart, array $step ): string {
		if ( empty( $step['sms'] ) ) {
			return 'step_without_sms';
		}
		if ( '' === (string) $cart['phone'] ) {
			return 'no_phone';
		}
		if ( empty( $cart['sms_consent_gmt'] ) ) {
			return 'no_sms_consent';
		}
		$repo = $this->s->repo();
		if ( $repo->is_suppressed( self::e164( (string) $cart['phone'], (string) $cart['country'] ), SmsReplies::TYPE ) ) {
			return 'sms_stopped';
		}
		if ( $repo->is_suppressed( (string) $cart['phone'], 'phone' ) || ( '' !== (string) $cart['email'] && $repo->is_suppressed( (string) $cart['email'], 'email' ) ) ) {
			return 'suppressed';
		}
		if ( $repo->count_sent( (int) $cart['id'], 'sms' ) >= (int) apply_filters( 'pagapress_recovery_sms_max_per_cart', self::MAX_PER_CART ) ) {
			return 'sms_cap_reached';
		}
		return '';
	}

	public function send( array $cart, array $step, array $context ): array {
		if ( ! $this->provider ) {
			return array(
				'ok'    => false,
				'error' => 'No SMS provider configured',
			);
		}
		$step     = $this->s->emails()->translate_step( $step, (string) $cart['locale'] );
		$template = '' !== trim( (string) $step['sms_body'] ) ? (string) $step['sms_body'] : __( '{store_name}: your cart is saved. Finish your order: {recovery_link} Reply STOP to opt out.', 'paga' );
		$body     = MergeTags::render_text( $template, $context['vars'] );
		$body     = (string) apply_filters( 'pagapress_recovery_sms_body', $body, $cart, $step );
		$phone    = self::e164( (string) $cart['phone'], (string) $cart['country'] );
		$result   = $this->provider->send( $phone, $body );
		if ( SmsReplies::REFUSED === (int) ( $result['code'] ?? 0 ) ) {
			$this->s->sms_replies()->stop( $phone ); // They answered STOP before.
		}
		return array(
			'ok'    => ! empty( $result['ok'] ),
			'error' => (string) ( $result['error'] ?? '' ),
		);
	}

	/** Best-effort E.164 using WooCommerce calling codes. */
	public static function e164( string $phone, string $country ): string {
		$phone = trim( $phone );
		if ( 0 === strpos( $phone, '+' ) ) {
			return '+' . preg_replace( '/[^0-9]/', '', $phone );
		}
		$digits = (string) preg_replace( '/[^0-9]/', '', $phone );
		if ( 0 === strpos( $digits, '00' ) ) {
			return '+' . substr( $digits, 2 );
		}
		$code = '';
		if ( $country && function_exists( 'WC' ) && WC()->countries && method_exists( WC()->countries, 'get_country_calling_code' ) ) {
			$raw  = WC()->countries->get_country_calling_code( $country );
			$code = is_array( $raw ) ? (string) reset( $raw ) : (string) $raw;
		}
		return '' !== $code ? $code . ltrim( $digits, '0' ) : '+' . $digits;
	}
}
