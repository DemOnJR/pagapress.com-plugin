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

use PagaPress\Admin\SafeMode;
use PagaPress\Assets;
use PagaPress\ClientIp;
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

	/** @var bool A blocked customer's request was already logged. */
	private $refused = false;

	public function id(): string {
		return self::ID;
	}

	public function title(): string {
		return __( 'Checkout protection', 'paga' );
	}

	public function description(): string {
		return __( 'Limits how often one visitor can try to order, locks out visitors after repeated failed payments, and lets you block a customer from their order.', 'paga' );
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
			'alert_email'      => true,
		);
	}

	public function fields(): array {
		return array(
			array( 'type' => 'heading', 'label' => __( 'Order attempts', 'paga' ), 'help' => __( 'A real customer places one order and may try a few times. A bot testing stolen cards tries dozens in minutes.', 'paga' ) ),
			array( 'key' => 'attempts_limit', 'type' => 'number', 'min' => 0, 'max' => 200, 'label' => __( 'Order attempts per visitor', 'paga' ), 'help' => __( 'Each press of "Place order" counts. 0 switches this limit off.', 'paga' ) ),
			array( 'key' => 'attempts_minutes', 'type' => 'number', 'min' => 1, 'max' => 1440, 'label' => __( 'Counted within', 'paga' ), 'after' => __( 'minutes', 'paga' ) ),
			array( 'type' => 'heading', 'label' => __( 'Failed payments', 'paga' ) ),
			array( 'key' => 'fail_limit', 'type' => 'number', 'min' => 0, 'max' => 50, 'label' => __( 'Failed payments before a visitor is locked out', 'paga' ), 'help' => __( '0 switches the lock off.', 'paga' ) ),
			array( 'key' => 'fail_minutes', 'type' => 'number', 'min' => 1, 'max' => 1440, 'label' => __( 'Counted within', 'paga' ), 'after' => __( 'minutes', 'paga' ) ),
			array( 'key' => 'lock_minutes', 'type' => 'number', 'min' => 1, 'max' => 10080, 'label' => __( 'Locked out for', 'paga' ), 'after' => __( 'minutes', 'paga' ), 'help' => __( 'The visitor cannot order until the lock ends by itself.', 'paga' ) ),
			array( 'type' => 'heading', 'label' => __( 'Telling you', 'paga' ) ),
			array( 'key' => 'alert_email', 'type' => 'checkbox', 'label' => __( 'Email me when many orders are refused', 'paga' ), 'help' => __( 'At most one email a day, to the site\'s admin address, from 20 refused attempts.', 'paga' ) ),
			array( 'type' => 'heading', 'label' => __( 'Bots and other apps', 'paga' ), 'fold' => true ),
			array( 'key' => 'store_api_limit', 'type' => 'checkbox', 'label' => __( 'Limit how fast one visitor can use the cart and checkout', 'paga' ), 'help' => __( 'Switches on WooCommerce\'s own speed limit, which it leaves off.', 'paga' ) ),
			array( 'key' => 'token', 'type' => 'checkbox', 'label' => __( 'Only accept orders from a browser that opened a shop page', 'paga' ), 'help' => __( 'Refuses bots that order without ever opening your shop. Leave off if a phone app or another website places orders in your shop.', 'paga' ) ),
			array( 'type' => 'heading', 'label' => __( 'Visitors behind a proxy, and people who are never limited', 'paga' ), 'fold' => true ),
			array( 'key' => 'behind_proxy', 'type' => 'checkbox', 'label' => __( 'My site is behind a CDN or proxy (for example Cloudflare)', 'paga' ), 'help' => __( 'Tick it only if this is true. Otherwise bots can pretend to be many visitors.', 'paga' ) ),
			array( 'key' => 'allow_ips', 'type' => 'textarea', 'label' => __( 'Addresses that are never limited', 'paga' ), 'help' => __( 'One IP address per line, for example your office. An entry ending in a dot (203.0.113.) covers all addresses that start with it. Shop managers who are logged in are never limited.', 'paga' ) ),
		);
	}

	/** What is protected right now, as state, sentence and first word. */
	public function protection(): array {
		if ( SafeMode::is_on() ) {
			return array( 'off', __( 'Paga safe mode is on, so nothing is being protected.', 'paga' ), __( 'Off', 'paga' ) );
		}
		if ( (int) $this->opt( 'attempts_limit' ) <= 0 && (int) $this->opt( 'fail_limit' ) <= 0 ) {
			return array( 'warning', __( 'Both limits are off: a bot can try stolen cards again and again.', 'paga' ), '' );
		}
		if ( ! $this->opt( 'behind_proxy' ) && Limiter::looks_proxied( $_SERVER ) ) {
			return array( 'warning', __( 'Your site seems to be behind a CDN or proxy, so all visitors may look like one and lock each other out. Tick "My site is behind a CDN or proxy".', 'paga' ), '' );
		}
		$today = wp_date( 'Y-m-d' );
		/* translators: %d: number of order attempts refused today */
		return array( 'on', sprintf( __( 'Protecting classic checkout, Checkout block and pay-for-order. Refused today: %d.', 'paga' ), Log::totals( self::read_log(), $today, $today )['blocked'] ), __( 'On', 'paga' ) );
	}

	public function status(): array {
		list( $state, $text, $label ) = $this->protection();
		return array( array( $state, $text, admin_url( 'admin.php?page=pagapress-guard' ), __( 'See what was refused', 'paga' ), $label ) );
	}

	public function admin_pages(): array {
		return array(
			array(
				'slug'   => 'pagapress-guard',
				'title'  => __( 'Checkout protection', 'paga' ),
				'render' => array( AdminPage::class, 'render' ),
			),
		);
	}

	/** Export and erase work even while the tool is off: the list of blocked customers is still stored. */
	public function boot_stats(): void {
		( new Privacy() )->hooks();
	}

	public function boot(): void {
		add_action( 'woocommerce_after_checkout_validation', array( $this, 'classic_block' ), 20, 2 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'store_api_block' ), 1 );
		add_action( Alert::HOOK, array( $this, 'send_alert' ) );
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
		add_action( 'pagapress_admin_enqueue', array( $this, 'enqueue_admin' ) );
		( new OrderBox() )->hooks();
	}

	public function enqueue_admin( $hook ): void {
		if ( false !== strpos( (string) $hook, 'pagapress-guard' ) ) {
			wp_enqueue_style( 'pagapress-guard-admin', PAGAPRESS_URL . 'assets/css/guard/admin.css', array(), Assets::version( 'css/guard/admin.css' ) );
		}
	}

	/* ------------------------------------------------------------------
	 * Who is asking
	 * ---------------------------------------------------------------- */

	private function ip(): string {
		if ( $this->opt( 'behind_proxy' ) ) {
			/**
			 * Proxies between the CDN and this server that have a public address, so visitors are not taken for them.
			 *
			 * @param string[] $proxies Addresses or ranges ("203.0.113.0/24"). Cloudflare and private ones are known.
			 */
			$proxies = (array) apply_filters( 'pagapress_guard_trusted_proxies', array() );
			return ClientIp::behind_proxy( array_map( 'sanitize_text_field', wp_unslash( array_filter( $_SERVER, 'is_string' ) ) ), $proxies );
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
			return __( 'We could not confirm this order came from our shop page. Please reload the page and try again.', 'paga' );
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
		return sprintf( _n( 'Too many attempts. Please wait %d minute and try again, or contact us if you need help with your order.', 'Too many attempts. Please wait %d minutes and try again, or contact us if you need help with your order.', $minutes, 'paga' ), $minutes );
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
		$message = is_object( $order ) ? $this->blocked( 'pay_page', array( array( $order->get_billing_email(), $order->get_billing_phone() ) ) ) : '';
		if ( '' !== $message ) {
			wc_add_notice( $message, 'error' );
			wp_safe_redirect( $order->get_checkout_payment_url() );
			exit;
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
		if ( '' !== $message ) {
			return new \WP_Error( 'pagapress_guard_blocked', $message, array( 'status' => 429 ) );
		}
		$order_id = self::paid_order_id( (string) $request->get_route() );
		$order    = $order_id && function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
		$order    = $order instanceof \WC_Order && hash_equals( $order->get_order_key(), (string) $request->get_param( 'key' ) ) ? $order : null;

		// Refused here, before WooCommerce makes or changes an order.
		$billing = $request->get_param( 'billing_address' );
		$billing = is_array( $billing ) ? $billing : array();
		$pairs   = array( array( self::scalar( $billing['email'] ?? '' ), self::scalar( $billing['phone'] ?? '' ) ) );
		if ( $order ) {
			$pairs[] = array( $order->get_billing_email(), $order->get_billing_phone() );
		}
		$message = $this->blocked( 'store_api', $pairs );
		if ( '' !== $message ) {
			return new \WP_Error( 'pagapress_guard_blocked', $message, array( 'status' => 403 ) );
		}
		if ( $order ) {
			$this->tag_and_save( $order );
		}
		return $response;
	}

	/** @param mixed $value */
	private static function scalar( $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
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
	 * Blocked customers
	 * ---------------------------------------------------------------- */

	/** What a blocked customer reads. It does not say that anybody is blocked. */
	public static function blocked_message(): string {
		return __( 'We cannot take this order online. Please contact us.', 'paga' );
	}

	/**
	 * Refuse a blocked email or phone. Returns '' when the order may go on, else the message to show.
	 *
	 * @param string   $where checkout | store_api | pay_page.
	 * @param array[]  $pairs [ email, phone ] pairs of this request.
	 */
	private function blocked( string $where, array $pairs ): string {
		$list = Blocklist::all();
		if ( ! $list ) {
			return '';
		}
		foreach ( $pairs as $pair ) {
			if ( ! Blocklist::find( $list, (string) $pair[0], (string) $pair[1] ) ) {
				continue;
			}
			$ip = $this->ip();
			if ( $this->skip( $ip, $where ) ) {
				return '';
			}
			if ( ! $this->refused ) {
				$this->refused = true; // One refusal of one request is one line in the log.
				$this->log( 'customer', $where, $ip );
			}
			return self::blocked_message();
		}
		return '';
	}

	/**
	 * Classic checkout, before the order is made.
	 *
	 * @param array     $data   Posted checkout fields.
	 * @param \WP_Error $errors Checkout errors.
	 */
	public function classic_block( $data, $errors ): void {
		$data    = (array) $data;
		$message = $this->blocked( 'checkout', array( array( $data['billing_email'] ?? '', $data['billing_phone'] ?? '' ) ) );
		if ( '' !== $message && is_object( $errors ) ) {
			$errors->add( 'pagapress_guard_customer', $message );
		}
	}

	/**
	 * Checkout block and express buttons, after the order is filled in and before payment. A backstop for requests
	 * that carried no address of their own (it then came from the visitor's session).
	 *
	 * @param \WC_Order $order Order about to be paid.
	 * @throws \Automattic\WooCommerce\StoreApi\Exceptions\RouteException When the customer is blocked.
	 */
	public function store_api_block( $order ): void {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_billing_email' ) ) {
			return;
		}
		$message = $this->blocked( 'store_api', array( array( $order->get_billing_email(), $order->get_billing_phone() ) ) );
		if ( '' !== $message ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'pagapress_guard_blocked', esc_html( $message ), 403 );
		}
	}

	/**
	 * Let a visitor try again at once: their attempts, failed payments and lock are forgotten.
	 *
	 * @param string $who Hashed visitor key.
	 */
	public static function forget( string $who ): void {
		delete_transient( 'pagapress_guard_' . $who );
	}

	public function send_alert( $count = 0 ): void {
		if ( $this->opt( 'alert_email' ) ) {
			Alert::send( $count, (bool) $this->opt( 'token' ) );
		}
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
			$this->log( 'lock', 'checkout', '', (string) ( $parts[1] ?? '' ), $who );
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

	private function log( string $reason, string $where, string $ip, string $masked = '', string $who = '' ): void {
		$today = wp_date( 'Y-m-d' );
		$log   = Log::add( self::read_log(), $today, $reason, time(), $where, '' !== $masked ? $masked : Limiter::mask( $ip ), '' !== $who ? $who : $this->who( $ip ) );
		update_option( self::LOG_OPTION, $log, false );
		if ( 'lock' !== $reason && $this->opt( 'alert_email' ) ) {
			Alert::queue( Log::totals( $log, $today, $today )['blocked'] );
		}
		/**
		 * Checkout protection refused a request (reason rate | locked | token | customer) or started a lock (reason lock).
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
			$alerts[] = array( 'warning', sprintf( __( 'Checkout protection refused %d order attempts today. Your shop may be the target of card testing.', 'paga' ), $totals['blocked'] ), admin_url( 'admin.php?page=pagapress-guard' ) );
		}
		return $alerts;
	}
}
