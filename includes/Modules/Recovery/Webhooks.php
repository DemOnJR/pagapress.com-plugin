<?php
/**
 * Signed outbound webhooks (cart.abandoned, cart.recovered, cart.lost, message.sent).
 *
 * Headers: X-PagaPress-Event, X-PagaPress-Timestamp, X-PagaPress-Signature: sha256=<hex HMAC-SHA256(secret, timestamp + "." + body)>.
 * Sent non-blocking with a short timeout so a slow receiver never delays checkout or the dispatcher.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Recovery;

defined( 'ABSPATH' ) || exit;

final class Webhooks {

	const EVENTS = array( 'cart.abandoned', 'cart.recovered', 'cart.lost', 'message.sent' );

	/** @var Services */
	private $s;

	public function __construct( Services $s ) {
		$this->s = $s;
	}

	/** @return string[] */
	public function urls(): array {
		$lines = preg_split( '/[\r\n]+/', (string) $this->s->opt( 'webhook_urls', '' ) );
		$urls  = array();
		foreach ( (array) $lines as $line ) {
			$url = esc_url_raw( trim( $line ), array( 'https', 'http' ) );
			if ( $url && wp_http_validate_url( $url ) ) {
				$urls[] = $url;
			}
		}
		return (array) apply_filters( 'pagapress_recovery_webhook_urls', array_values( array_unique( $urls ) ) );
	}

	/** Compute the signature header value (exposed for receivers' docs/tests). */
	public static function signature( string $body, int $timestamp, string $secret ): string {
		return 'sha256=' . hash_hmac( 'sha256', $timestamp . '.' . $body, $secret );
	}

	public function send( string $event, array $data ): void {
		if ( ! in_array( $event, self::EVENTS, true ) ) {
			return;
		}
		$urls = $this->urls();
		if ( ! $urls ) {
			return;
		}
		$payload = (array) apply_filters(
			'pagapress_recovery_webhook_payload',
			array(
				'event'     => $event,
				'id'        => wp_generate_uuid4(),
				'timestamp' => gmdate( 'c' ),
				'site'      => home_url( '/' ),
				'data'      => $data,
			),
			$event
		);
		$body = (string) wp_json_encode( $payload );
		$ts   = Services::now();
		$sig  = self::signature( $body, $ts, $this->s->webhook_secret() );
		foreach ( $urls as $url ) {
			wp_remote_post(
				$url,
				array(
					'blocking'    => false,
					'timeout'     => 3,
					'redirection' => 0,
					'headers'     => array(
						'Content-Type'      => 'application/json',
						'User-Agent'        => 'PagaPress-Checkout/' . ( defined( 'PAGAPRESS_VERSION' ) ? PAGAPRESS_VERSION : '1' ) . '; ' . home_url( '/' ),
						'X-PagaPress-Event'     => $event,
						'X-PagaPress-Timestamp' => (string) $ts,
						'X-PagaPress-Signature' => $sig,
					),
					'body'        => $body,
				)
			);
		}
		do_action( 'pagapress_recovery_webhook_sent', $event, $payload, $urls );
	}

	/** Public cart payload (no hashes, tokens or IP data). */
	public function cart_payload( array $cart, array $extra = array() ): array {
		$items = array();
		foreach ( (array) $cart['cart_contents'] as $item ) {
			$items[] = array(
				'product_id'   => (int) ( $item['product_id'] ?? 0 ),
				'variation_id' => (int) ( $item['variation_id'] ?? 0 ),
				'name'         => (string) ( $item['name'] ?? '' ),
				'sku'          => (string) ( $item['sku'] ?? '' ),
				'quantity'     => (float) ( $item['quantity'] ?? 0 ),
				'line_total'   => (float) ( $item['line_total'] ?? 0 ) + (float) ( $item['line_tax'] ?? 0 ),
				'image'        => (string) ( $item['image'] ?? '' ),
			);
		}
		return array_merge(
			array(
				'cart_id'      => (int) $cart['id'],
				'status'       => (string) $cart['status'],
				'email'        => (string) $cart['email'],
				'phone'        => (string) $cart['phone'],
				'first_name'   => (string) $cart['first_name'],
				'last_name'    => (string) $cart['last_name'],
				'user_id'      => (int) $cart['user_id'],
				'total'        => (float) $cart['total'],
				'currency'     => (string) $cart['currency'],
				'locale'       => (string) $cart['locale'],
				'coupons'      => (array) $cart['coupons'],
				'items'        => $items,
				'sms_consent'  => ! empty( $cart['sms_consent_gmt'] ),
				'abandoned_at' => (string) $cart['abandoned_at_gmt'],
				'admin_url'    => admin_url( 'admin.php?page=pagapress-recovery&tab=carts&cart=' . (int) $cart['id'] ),
			),
			$extra
		);
	}
}
