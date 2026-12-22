<?php
/**
 * Checkout protection: stops card-testing bots that hammer the checkout with stolen card numbers.
 *
 * - Limits how many orders one visitor may try to place in a window (classic checkout and the Store API).
 * - Locks a visitor out for a while after repeated failed payments.
 * - Turns on WooCommerce's own Store API rate limiting.
 * - Optional strict check: order requests must carry a token that only a loaded shop page has.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Guard;

use PagaPress\Assets;
use PagaPress\Modules\AbstractModule;

defined( 'ABSPATH' ) || exit;

final class Module extends AbstractModule {

	const ID         = 'guard';
	const LOG_OPTION = 'pagapress_guard_log';
	const ORDER_META = '_pagapress_guard_who';
	const RETRY_META = '_pagapress_guard_retry';
	const HEADER     = 'x_pagapress_guard';

	/** @var bool The classic checkout attempt of this request was already counted. */
	private $counted = false;

	public function id(): string {
		return self::ID;
	}

	public function title(): string {
		return __( 'Checkout protection', 'pagapress' );
	}

	public function description(): string {
		return __( 'Stops card-testing bots: limits order attempts per visitor, locks out visitors after repeated failed payments and protects the Store API.', 'pagapress' );
	}

	public function defaults(): array {
		return array(
			'attempts_limit'   => 12,
			'attempts_minutes' => 10,
			'fail_limit'       => 5,
			'fail_minutes'     => 30,
			'lock_minutes'     => 60,
			'store_api_limit'  => true,
			'token'            => false,
			'behind_proxy'     => false,
			'allow_ips'        => '',
		);
	}

	public function fields(): array {
		return array(
			array( 'type' => 'heading', 'label' => __( 'Order attempts', 'pagapress' ), 'help' => __( 'A real customer places one order and may retry a few times. A card-testing bot tries dozens of cards in minutes.', 'pagapress' ) ),
			array( 'key' => 'attempts_limit', 'type' => 'number', 'min' => 0, 'max' => 200, 'label' => __( 'Order attempts allowed per visitor', 'pagapress' ), 'help' => __( 'Counts every press of "Place order", on the classic checkout, the Checkout block and express buttons. 0 turns this limit off.', 'pagapress' ) ),
			array( 'key' => 'attempts_minutes', 'type' => 'number', 'min' => 1, 'max' => 1440, 'label' => __( 'Within this many minutes', 'pagapress' ) ),
			array( 'type' => 'heading', 'label' => __( 'Failed payments', 'pagapress' ) ),
			array( 'key' => 'fail_limit', 'type' => 'number', 'min' => 0, 'max' => 50, 'label' => __( 'Failed payments before a visitor is locked out', 'pagapress' ), 'help' => __( 'Counts orders that end as "Failed". 0 turns the lock off.', 'pagapress' ) ),
			array( 'key' => 'fail_minutes', 'type' => 'number', 'min' => 1, 'max' => 1440, 'label' => __( 'Within this many minutes', 'pagapress' ) ),
			array( 'key' => 'lock_minutes', 'type' => 'number', 'min' => 1, 'max' => 10080, 'label' => __( 'Lock length in minutes', 'pagapress' ), 'help' => __( 'While locked, the visitor cannot place orders or add payment methods. The lock ends by itself.', 'pagapress' ) ),
			array( 'type' => 'heading', 'label' => __( 'Store API and bots', 'pagapress' ) ),
			array( 'key' => 'store_api_limit', 'type' => 'checkbox', 'label' => __( 'Turn on WooCommerce\'s Store API rate limiting', 'pagapress' ), 'help' => __( 'WooCommerce ships this switched off. It limits how fast one visitor can call the cart and checkout endpoints.', 'pagapress' ) ),
			array( 'key' => 'token', 'type' => 'checkbox', 'label' => __( 'Strict: only accept orders from a browser that loaded a shop page', 'pagapress' ), 'help' => __( 'Refuses order requests posted straight to the checkout endpoints. Leave off if a mobile app or a headless storefront places orders through the Store API.', 'pagapress' ) ),
			array( 'type' => 'heading', 'label' => __( 'Who is counted', 'pagapress' ) ),
			array( 'key' => 'behind_proxy', 'type' => 'checkbox', 'label' => __( 'My site is behind a CDN or proxy (Cloudflare, a load balancer)', 'pagapress' ), 'help' => __( 'Reads the visitor address from the forwarding headers. Tick it only if it is true: without a proxy, bots can fake those headers to look like many visitors, and with a proxy but unticked, all visitors look like one.', 'pagapress' ) ),
			array( 'key' => 'allow_ips', 'type' => 'textarea', 'label' => __( 'Addresses that are never limited', 'pagapress' ), 'help' => __( 'One IP address per line, for example your office or a point-of-sale device. An entry ending in a dot (203.0.113.) matches every address that starts with it. Shop managers who are logged in are never limited.', 'pagapress' ) ),
		);
	}

	public function admin_pages(): array {
		return array(
			array(
				'slug'   => 'pagapress-guard',
				'title'  => __( 'Checkout protection', 'pagapress' ),
				'render' => array( AdminPage::class, 'render' ),
			),
		);
	}

	public function boot(): void {
		if ( $this->opt( 'store_api_limit' ) ) {
			add_filter( 'woocommerce_store_api_rate_limit_options', array( $this, 'store_api_options' ) );
		}
		add_action( 'woocommerce_checkout_process', array( $this, 'classic_attempt' ), 1 );
		add_filter( 'rest_request_before_callbacks', array( $this, 'store_api_attempt' ), 10, 3 );
		add_action( 'woocommerce_before_pay_action', array( $this, 'pay_page_attempt' ), 1 );
		add_filter( 'woocommerce_add_payment_method_form_is_valid', array( $this, 'payment_method_allowed' ) );
		add_action( 'woocommerce_checkout_create_order', array( $this, 'tag_order' ) );
		add_action( 'woocommerce_store_api_checkout_update_order_meta', array( $this, 'tag_order' ) );
		add_action( 'woocommerce_order_status_failed', array( $this, 'payment_failed' ), 10, 2 );
		if ( $this->opt( 'token' ) ) {
			add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_token' ), 5 );
			add_action( 'woocommerce_after_checkout_billing_form', array( $this, 'print_token_field' ) );
			add_action( 'woocommerce_pay_order_before_submit', array( $this, 'print_token_field' ) );
		}
	}

	public function admin_boot(): void {
		add_filter( 'pagapress_overview_alerts', array( $this, 'overview_alerts' ) );
	}

	/* ------------------------------------------------------------------
	 * Who is asking
	 * ---------------------------------------------------------------- */

	private function ip(): string {
		if ( $this->opt( 'behind_proxy' ) && class_exists( '\WC_Geolocation' ) ) {
			return (string) \WC_Geolocation::get_ip_address();
		}
		return isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
	}

	/** Storage key for a visitor: a keyed hash, so no address is stored with the counters. */
	private function who( string $ip ): string {
		return '' === $ip ? '' : substr( hash_hmac( 'sha256', Limiter::bucket( $ip ), wp_salt( 'nonce' ) ), 0, 32 );
	}

	private function cfg(): array {
		return Limiter::config(
			array(
				'attempts_limit'   => $this->opt( 'attempts_limit' ),
				'attempts_minutes' => $this->opt( 'attempts_minutes' ),
				'fail_limit'       => $this->opt( 'fail_limit' ),
				'fail_minutes'     => $this->opt( 'fail_minutes' ),
				'lock_minutes'     => $this->opt( 'lock_minutes' ),
			)
		);
	}

	private function state( string $who ): array {
		return Limiter::prune( get_transient( 'pagapress_guard_' . $who ), $this->cfg(), time() );
	}

	private function save_state( string $who, array $state ): void {
		set_transient( 'pagapress_guard_' . $who, $state, Limiter::ttl( $this->cfg() ) );
	}

	/** Shop staff, allow-listed addresses and anything a developer exempts are never limited. */
	private function skip( string $ip, string $where ): bool {
		$skip = current_user_can( 'manage_woocommerce' ) || Limiter::allowed( $ip, (string) $this->opt( 'allow_ips', '' ) );
		/**
		 * Exempt a request from checkout protection (for example a trusted headless storefront).
		 *
		 * @param bool   $skip  Skip all checks.
		 * @param string $where checkout | store_api | pay_page | payment_method.
		 */
		return (bool) apply_filters( 'pagapress_guard_skip', $skip, $where );
	}

	/* ------------------------------------------------------------------
	 * Decisions
	 * ---------------------------------------------------------------- */

	/**
	 * Count an order attempt and decide. Returns '' when the request may go on, or the message to show.
	 *
	 * @param string      $where checkout | store_api | pay_page | payment_method.
	 * @param string|null $token Page token sent with the request ('' = none, null = this form has no token).
	 */
	private function attempt( string $where, ?string $token ): string {
		$ip = $this->ip();
		if ( $this->skip( $ip, $where ) ) {
			return '';
		}
		if ( null !== $token && $this->opt( 'token' ) && ! Token::valid( $token, wp_salt( 'nonce' ), time() ) ) {
			$this->log( 'token', $where, $ip );
			return __( 'We could not confirm this order came from our shop page. Please reload the page and try again.', 'pagapress' );
		}
		$who = $this->who( $ip );
		if ( '' === $who ) {
			return '';
		}
		$now      = time();
		$state    = $this->state( $who );
		$decision = Limiter::check( $state, $this->cfg(), $now );
		if ( ! $decision['allow'] ) {
			$this->log( $decision['reason'], $where, $ip );
			return self::message( $decision['retry'] );
		}
		list( $state ) = Limiter::hit( $state, Limiter::ATTEMPT, $this->cfg(), $now );
		$this->save_state( $who, $state );
		return '';
	}

	public static function message( int $retry ): string {
		$minutes = max( 1, (int) ceil( $retry / 60 ) );
		/* translators: %d: number of minutes */
		return sprintf( _n( 'Too many attempts. Please wait %d minute and try again, or contact us if you need help with your order.', 'Too many attempts. Please wait %d minutes and try again, or contact us if you need help with your order.', $minutes, 'pagapress' ), $minutes );
	}

	/** Classic checkout and the express buttons that go through it. */
	public function classic_attempt(): void {
		if ( $this->counted ) {
			return; // Some express plugins run the checkout validation twice in one request.
		}
		$this->counted = true;
		$message       = $this->attempt( 'checkout', $this->posted_token() );
		if ( '' !== $message ) {
			// WooCommerce catches this and shows it as the checkout error; nothing else runs.
			throw new \Exception( esc_html( $message ) );
		}
	}

	/** Page token from the request header or the form field. */
	private function posted_token(): string {
		$token = '';
		if ( isset( $_SERVER['HTTP_X_PAGAPRESS_GUARD'] ) ) {
			$token = sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_PAGAPRESS_GUARD'] ) );
		} elseif ( isset( $_POST['pagapress_guard'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verified the checkout nonce before this hook.
			$token = sanitize_text_field( wp_unslash( $_POST['pagapress_guard'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		}
		return $token;
	}

	/**
	 * The pay-for-order page (My Account → Pay, invoice links): the same card can be tried there again and again.
	 *
	 * @param \WC_Order $order Order being paid.
	 */
	public function pay_page_attempt( $order ): void {
		$message = $this->attempt( 'pay_page', $this->posted_token() );
		if ( '' !== $message ) {
			wc_add_notice( $message, 'error' );
			wp_safe_redirect( is_object( $order ) ? $order->get_checkout_payment_url() : wc_get_checkout_url() );
			exit;
		}
		if ( ! empty( $_POST['terms-field'] ) && empty( $_POST['terms'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verified the pay nonce before this hook.
			return; // WooCommerce stops here: no payment is tried.
		}
		$this->tag_and_save( $order );
	}

	/**
	 * Store API: placing an order (Checkout block, express buttons, direct posts).
	 *
	 * @param mixed            $response Current response (null = go on).
	 * @param array            $handler  Route handler.
	 * @param \WP_REST_Request $request  Request.
	 */
	public function store_api_attempt( $response, $handler, $request ) {
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		if ( ! is_object( $request ) || ! self::is_order_request( (string) $request->get_method(), (string) $request->get_route() ) ) {
			return $response;
		}
		$message = $this->attempt( 'store_api', (string) $request->get_header( self::HEADER ) );
		if ( '' === $message ) {
			$order_id = self::paid_order_id( (string) $request->get_route() );
			$order    = $order_id && function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
			if ( $order instanceof \WC_Order && hash_equals( $order->get_order_key(), (string) $request->get_param( 'key' ) ) ) {
				$this->tag_and_save( $order );
			}
			return $response;
		}
		return new \WP_Error( 'pagapress_guard_blocked', $message, array( 'status' => 429 ) );
	}

	/** Is this REST call one that places or pays an order through the Store API? WordPress matches routes in any letter case. Pure. */
	public static function is_order_request( string $method, string $route ): bool {
		return 'POST' === strtoupper( $method ) && 1 === preg_match( '#^/wc/store(/v\d+)?/checkout(/\d+)?/?$#i', $route );
	}

	/** Order id in a Store API "pay for this order" route, 0 for the normal checkout route. Pure. */
	public static function paid_order_id( string $route ): int {
		return 1 === preg_match( '#/checkout/(\d+)/?$#i', $route, $m ) ? (int) $m[1] : 0;
	}

	/**
	 * My Account → add payment method: counted and limited like an order attempt (it is the other way cards are tested).
	 *
	 * @param bool $valid Valid so far.
	 */
	public function payment_method_allowed( $valid ) {
		if ( ! $valid ) {
			return $valid;
		}
		$message = $this->attempt( 'payment_method', null );
		if ( '' === $message ) {
			return $valid;
		}
		if ( function_exists( 'wc_add_notice' ) ) {
			wc_add_notice( $message, 'error' );
		}
		return false;
	}

	/* ------------------------------------------------------------------
	 * Failed payments
	 * ---------------------------------------------------------------- */

	/**
	 * Remember which visitor placed the order, so a later "Failed" status counts against them
	 * even when it arrives from the payment provider's server.
	 *
	 * @param \WC_Order $order Order being created.
	 */
	public function tag_order( $order ): void {
		$ip = $this->ip();
		if ( ! is_object( $order ) || ! method_exists( $order, 'update_meta_data' ) || $this->skip( $ip, 'checkout' ) ) {
			return;
		}
		// An order that is already "Failed" does not change status when the next card is declined, so WooCommerce
		// reports nothing. If the last retry left it "Failed", that retry was a decline: count it now.
		if ( method_exists( $order, 'has_status' ) && $order->has_status( 'failed' ) ) {
			if ( $order->get_meta( self::RETRY_META ) ) {
				$this->count_failure( $order );
			}
			$order->update_meta_data( self::RETRY_META, '1' );
		}
		$who = $this->who( $ip );
		if ( '' !== $who ) {
			$order->update_meta_data( self::ORDER_META, $who . '|' . Limiter::mask( $ip ) );
		}
	}

	/** @param mixed $order Existing order about to be paid. */
	private function tag_and_save( $order ): void {
		$this->tag_order( $order );
		if ( is_object( $order ) && method_exists( $order, 'save_meta_data' ) ) {
			$order->save_meta_data();
		}
	}

	/**
	 * @param int            $order_id Order id.
	 * @param \WC_Order|null $order    Order.
	 */
	public function payment_failed( $order_id, $order = null ): void {
		$order = is_object( $order ) ? $order : ( function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null );
		if ( ! $order || ! method_exists( $order, 'get_meta' ) ) {
			return;
		}
		if ( $order->get_meta( self::RETRY_META ) ) {
			$order->delete_meta_data( self::RETRY_META ); // This decline is counted below, not again at the next retry.
			$order->save_meta_data();
		}
		$this->count_failure( $order );
	}

	/** Count a declined payment against the visitor who tried it. */
	private function count_failure( $order ): void {
		$parts = explode( '|', (string) $order->get_meta( self::ORDER_META ), 2 );
		$who   = preg_match( '/^[a-f0-9]{32}$/', $parts[0] ) ? $parts[0] : '';
		if ( '' === $who ) {
			return;
		}
		list( $state, $locked ) = Limiter::hit( $this->state( $who ), Limiter::FAILURE, $this->cfg(), time() );
		$this->save_state( $who, $state );
		if ( $locked ) {
			$this->log( 'lock', 'checkout', '', (string) ( $parts[1] ?? '' ) );
		}
	}

	/* ------------------------------------------------------------------
	 * Store API rate limiting (WooCommerce's own)
	 * ---------------------------------------------------------------- */

	/** @param mixed $options WooCommerce defaults: enabled, proxy_support, limit, seconds. */
	public function store_api_options( $options ) {
		$options                  = is_array( $options ) ? $options : array();
		$options['enabled']       = true;
		$options['proxy_support'] = (bool) $this->opt( 'behind_proxy' );
		return $options;
	}

	/* ------------------------------------------------------------------
	 * Strict check: page token
	 * ---------------------------------------------------------------- */

	private function token(): string {
		return Token::make( wp_salt( 'nonce' ), Token::period( time() ) );
	}

	public function enqueue_token(): void {
		if ( is_admin() ) {
			return;
		}
		// No dependencies and in the head, so it is in place before any checkout or express script sends a request.
		wp_enqueue_script( 'pagapress-guard', PAGAPRESS_URL . 'assets/js/guard/token.js', array(), Assets::version( 'js/guard/token.js' ), false );
		wp_localize_script( 'pagapress-guard', 'pagapressGuard', array( 'token' => $this->token() ) );
	}

	/** Without JavaScript the classic checkout posts the form itself, so the token also travels as a field. */
	public function print_token_field(): void {
		echo '<input type="hidden" name="pagapress_guard" value="' . esc_attr( $this->token() ) . '" />';
	}

	/* ------------------------------------------------------------------
	 * Log
	 * ---------------------------------------------------------------- */

	public static function read_log(): array {
		return Log::clean( get_option( self::LOG_OPTION, array() ) );
	}

	private function log( string $reason, string $where, string $ip, string $masked = '' ): void {
		$log = Log::add( self::read_log(), wp_date( 'Y-m-d' ), $reason, time(), $where, '' !== $masked ? $masked : Limiter::mask( $ip ) );
		update_option( self::LOG_OPTION, $log, false );
		/**
		 * Checkout protection refused a request (reason rate | locked | token) or started a lock (reason lock).
		 *
		 * @param string $reason Reason.
		 * @param string $where  checkout | store_api | pay_page | payment_method.
		 */
		do_action( 'pagapress_guard_blocked', $reason, $where );
	}

	/** Tell the merchant on the Overview when the shop is being hit today. */
	public function overview_alerts( $alerts ): array {
		$alerts = (array) $alerts;
		$today  = wp_date( 'Y-m-d' );
		$totals = Log::totals( self::read_log(), $today, $today );
		if ( $totals['blocked'] >= 20 ) {
			/* translators: %d: number of order attempts */
			$alerts[] = array( 'warning', sprintf( __( 'Checkout protection refused %d order attempts today. Your shop may be the target of card testing.', 'pagapress' ), $totals['blocked'] ), admin_url( 'admin.php?page=pagapress-guard' ) );
		}
		return $alerts;
	}
}
