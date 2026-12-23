<?php
/**
 * A limited promotion can run out between looking at the total and placing the order. The order is then stopped once, with
 * the reason and the new total, like WooCommerce does for a coupon: nobody pays more than they last saw.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Promotions;

defined( 'ABSPATH' ) || exit;

final class RanOut {

	/** Session: limited promotions in the total the shopper last saw. */
	const SEEN = 'pagapress_promo_seen';

	/** @var CartBridge */
	private $bridge;

	public function __construct( CartBridge $bridge ) {
		$this->bridge = $bridge;
	}

	public function hooks(): void {
		add_action( 'woocommerce_after_calculate_totals', array( $this, 'remember' ), 70 );
		add_action( 'woocommerce_after_checkout_validation', array( $this, 'classic' ), 30, 2 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( $this, 'block' ), 30, 2 );
	}

	/**
	 * Limited promotions the shopper saw that are used up now. Pure.
	 *
	 * @param int[] $seen  Rule ids.
	 * @param array $trace The engine's trace.
	 * @return int[]
	 */
	public static function gone( array $seen, array $trace ): array {
		$out = array();
		foreach ( $trace as $entry ) {
			if ( in_array( (int) $entry['id'], $seen, true ) && in_array( $entry['reason'] ?? '', array( 'limit_total', 'limit_customer' ), true ) ) {
				$out[] = (int) $entry['id'];
			}
		}
		return $out;
	}

	/** While the order is being placed the total is worked out again, but the shopper has not seen that one. */
	private static function placing(): bool {
		// phpcs:disable WordPress.Security.NonceVerification -- Only looks at which request this is.
		if ( isset( $_POST['woocommerce-process-checkout-nonce'] ) || ( isset( $_GET['wc-ajax'] ) && 'checkout' === $_GET['wc-ajax'] ) ) {
			return true;
		}
		// phpcs:enable WordPress.Security.NonceVerification
		$path = isset( $_SERVER['REQUEST_URI'] ) ? rawurldecode( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) ) : '';
		return isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD'] && 1 === preg_match( '#/wc/store(/v\d+)?/checkout/?(\?|&|$)#', $path );
	}

	/** Remember what is in the total that is shown now. */
	public function remember(): void {
		if ( WC()->session && ! self::placing() ) {
			$this->store();
		}
	}

	private function store(): void {
		$rules = (array) ( Repository::compiled()['rules'] ?? array() );
		$ids   = array();
		foreach ( $rules as $rule ) {
			if ( Limits::has( $rule ) ) {
				$ids[] = (int) $rule['id'];
			}
		}
		$seen = array();
		foreach ( $ids ? $this->trace() : array() as $entry ) {
			if ( 'applied' === $entry['status'] && in_array( (int) $entry['id'], $ids, true ) ) {
				$seen[] = (int) $entry['id'];
			}
		}
		if ( $seen || WC()->session->get( self::SEEN ) ) {
			WC()->session->set( self::SEEN, $seen );
		}
	}

	private function trace(): array {
		$result = $this->bridge->result();
		return $result ? (array) ( $result['trace'] ?? array() ) : array();
	}

	/** The words for the shopper; '' when nothing ran out. From now on they know. */
	private function message(): string {
		$seen = WC()->session ? array_map( 'intval', (array) WC()->session->get( self::SEEN, array() ) ) : array();
		$gone = $seen ? self::gone( $seen, $this->trace() ) : array();
		if ( ! $gone ) {
			return '';
		}
		$this->store();
		return __( 'A discount in your order can no longer be used. Please check the new total and place your order again.', 'paga' );
	}

	/**
	 * @param array     $data   Posted data.
	 * @param \WP_Error $errors Errors.
	 */
	public function classic( $data, $errors ): void {
		$message = $errors instanceof \WP_Error ? $this->message() : '';
		if ( '' !== $message ) {
			$errors->add( 'pagapress_promotion_used_up', $message );
			WC()->session->set( 'refresh_totals', true );
		}
	}

	/**
	 * @param \WC_Order        $order   Order.
	 * @param \WP_REST_Request $request Request.
	 * @throws \Automattic\WooCommerce\StoreApi\Exceptions\RouteException Once, with the new cart (409).
	 */
	public function block( $order, $request ): void {
		if ( ! $request instanceof \WP_REST_Request || 'POST' !== $request->get_method() ) {
			return;
		}
		if ( '' !== (string) $request['expected_total'] ) {
			$this->store();
			return; // Newer WooCommerce compares the total with the one on the screen itself.
		}
		$message = $this->message();
		if ( '' !== $message ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'pagapress_promotion_used_up', esc_html( $message ), 409 );
		}
	}
}
