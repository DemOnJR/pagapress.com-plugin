<?php
/**
 * Email channel: WooCommerce mailer + template, RFC 8058 one-click unsubscribe headers.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Recovery\Channels;

use PagaPress\Modules\Recovery\Services;

defined( 'ABSPATH' ) || exit;

final class EmailChannel implements ChannelInterface {

	/** @var Services */
	private $s;

	public function __construct( Services $s ) {
		$this->s = $s;
	}

	public function id(): string {
		return 'email';
	}

	public function label(): string {
		return __( 'Email', 'pagapress' );
	}

	public function is_enabled(): bool {
		return true;
	}

	public function skip_reason( array $cart, array $step ): string {
		if ( '' === (string) $cart['email'] || ! is_email( (string) $cart['email'] ) ) {
			return 'no_email';
		}
		if ( $this->s->repo()->is_suppressed( (string) $cart['email'], 'email' ) ) {
			return 'suppressed';
		}
		return '';
	}

	public function send( array $cart, array $step, array $context ): array {
		$email = $this->s->emails()->build( $cart, $step, $context['vars'] );
		return $this->s->emails()->deliver( (string) $cart['email'], $email['subject'], $email['html'], (string) $context['unsubscribe_url'] );
	}
}
