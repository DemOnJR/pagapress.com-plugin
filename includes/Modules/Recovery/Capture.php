<?php
/**
 * Cart + contact capture.
 *
 * - Server-side: any cart change (woocommerce_cart_updated) marks the request dirty; ONE snapshot is written on
 *   shutdown, and only when the cart hash or the known contact changed (so custom/AJAX/builder add-to-cart
 *   buttons are always tracked, without front-end JS and without redundant writes).
 * - Classic checkout: one debounced, change-detected JS save to wc-ajax=pagapress_rc_capture.
 * - Block checkout: woocommerce_store_api_cart_update_customer_from_request + the same JS reading the block email input.
 * - Logged-in customers: their account email is used automatically (option).
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Recovery;

use PagaPress\Ajax;
use PagaPress\Assets;
use PagaPress\Context;
use PagaPress\Events;
use PagaPress\Templates;

defined( 'ABSPATH' ) || exit;

final class Capture {

	const SESSION_CART    = 'pagapress_rc_cart_id';
	const SESSION_CONSENT = 'pagapress_rc_consent';
	const SESSION_UTM     = 'pagapress_rc_utm';
	const LAST_CAPTURE    = 'pagapress_rc_last_capture';
	/** "Don't save my cart": a session value, and a cookie the checkout script reads on cached and fresh pages alike. */
	const SESSION_OPTOUT = 'pagapress_rc_optout';
	const OPTOUT_COOKIE  = 'pagapress_rc_optout';

	/** Standard cart item keys that are never copied into stored cart item data. */
	const CORE_ITEM_KEYS = array( 'key', 'product_id', 'variation_id', 'variation', 'quantity', 'data', 'data_hash', 'line_tax_data', 'line_subtotal', 'line_subtotal_tax', 'line_total', 'line_tax' );

	/** @var Services */
	private $s;

	/** @var bool */
	private $dirty = false;

	/** @var array Contact details learned during this request (applied on flush). */
	private $pending = array();

	/** @var string Signature of the last snapshot written in this request. */
	private $last_signature = '';

	/** @var bool Suspend capture (e.g. while restoring a cart). */
	public static $suspended = false;

	public function __construct( Services $s ) {
		$this->s = $s;
	}

	public function hooks(): void {
		add_action( 'woocommerce_cart_updated', array( $this, 'mark_dirty' ) );
		add_action( 'woocommerce_cart_emptied', array( $this, 'mark_dirty' ) );
		add_action( 'woocommerce_applied_coupon', array( $this, 'mark_dirty' ) );
		add_action( 'woocommerce_removed_coupon', array( $this, 'mark_dirty' ) );
		add_action( 'shutdown', array( $this, 'flush' ), 5 ); // Before WC_Session_Handler::save_data (shutdown, 20).

		add_action( 'woocommerce_checkout_update_order_review', array( $this, 'from_order_review' ) );
		add_action( 'woocommerce_store_api_cart_update_customer_from_request', array( $this, 'from_store_api' ), 10, 2 );
		Ajax::front( 'rc_capture', array( $this, 'ajax_capture' ) );
		Ajax::front( 'rc_optout', array( $this, 'ajax_optout' ) );

		add_action( 'template_redirect', array( $this, 'remember_utm' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ), 20 );
		add_action( 'wp_footer', array( $this, 'render_popup' ), 20 );
	}

	public function mark_dirty(): void {
		$this->dirty = true;
	}

	/** Shutdown: write at most one snapshot per request. */
	public function flush(): void {
		if ( ! $this->dirty || self::$suspended ) {
			return;
		}
		$this->dirty = false;
		if ( ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) || ( is_admin() && ! wp_doing_ajax() ) || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return;
		}
		try {
			$this->snapshot( $this->pending );
		} catch ( \Throwable $e ) {
			Services::log( 'Capture failed: ' . $e->getMessage(), 'error' );
		}
	}

	// ------------------------------------------------------------ Entry points.

	/** Classic checkout `update_order_review` posts all fields: learn the email server-side too. */
	public function from_order_review( $post_data ): void {
		$fields = array();
		parse_str( is_string( $post_data ) ? $post_data : '', $fields );
		$contact = $this->contact_from_fields(
			array(
				'email'      => $fields['billing_email'] ?? '',
				'phone'      => $fields['billing_phone'] ?? '',
				'first_name' => $fields['billing_first_name'] ?? '',
				'last_name'  => $fields['billing_last_name'] ?? '',
			)
		);
		if ( $contact && $this->shield_email_ok( $contact['email'] ?? '' ) ) {
			$this->pending = array_merge( $this->pending, $contact );
			$this->dirty   = true;
		}
	}

	/**
	 * Block checkout: Store API customer update.
	 *
	 * @param \WC_Customer     $customer Customer.
	 * @param \WP_REST_Request $request  Request.
	 */
	public function from_store_api( $customer, $request ): void {
		$billing = $request && is_callable( array( $request, 'get_param' ) ) ? (array) $request->get_param( 'billing_address' ) : array();
		$contact = $this->contact_from_fields(
			array(
				'email'      => $billing['email'] ?? ( is_object( $customer ) ? $customer->get_billing_email() : '' ),
				'phone'      => $billing['phone'] ?? '',
				'first_name' => $billing['first_name'] ?? '',
				'last_name'  => $billing['last_name'] ?? '',
			)
		);
		if ( $contact && $this->shield_email_ok( $contact['email'] ?? '' ) ) {
			$this->pending = array_merge( $this->pending, $contact, array( 'source' => 'block' ) );
			$this->dirty   = true;
		}
	}

	/** wc-ajax=pagapress_rc_capture (classic + block JS, popup). */
	public function ajax_capture(): void {
		Ajax::verify();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified above.
		$raw_email = isset( $_POST['email'] ) ? strtolower( trim( sanitize_text_field( wp_unslash( $_POST['email'] ) ) ) ) : '';
		$source    = isset( $_POST['source'] ) ? sanitize_key( wp_unslash( $_POST['source'] ) ) : 'checkout';
		$source    = in_array( $source, array( 'checkout', 'block', 'popup' ), true ) ? $source : 'checkout';
		$fields    = array(
			'email'      => $raw_email,
			'phone'      => isset( $_POST['phone'] ) ? sanitize_text_field( wp_unslash( $_POST['phone'] ) ) : '',
			'first_name' => isset( $_POST['first_name'] ) ? sanitize_text_field( wp_unslash( $_POST['first_name'] ) ) : '',
			'last_name'  => isset( $_POST['last_name'] ) ? sanitize_text_field( wp_unslash( $_POST['last_name'] ) ) : '',
		);
		$consent     = ! empty( $_POST['consent'] ) && '0' !== $_POST['consent'];
		$sms_consent = self::sms_choice( isset( $_POST['sms_consent'] ) ? sanitize_text_field( wp_unslash( $_POST['sms_consent'] ) ) : null );
		$honeypot    = isset( $_POST['hp'] ) ? sanitize_text_field( wp_unslash( $_POST['hp'] ) ) : '';
		$elapsed     = isset( $_POST['t'] ) ? max( 0, (float) $_POST['t'] ) / 1000 : 0.0;
		// phpcs:enable

		if ( ! function_exists( 'WC' ) || ! WC()->cart || $this->opted_out() ) {
			wp_send_json_success( array( 'stored' => false ) );
		}

		if ( false === $sms_consent ) {
			$this->withdraw_sms_consent(); // Before any check below: a withdrawal always counts.
		}
		$mode = (string) $this->s->opt( 'consent_mode', 'notice' );
		if ( ! self::may_keep_contact( $mode, $consent ) ) {
			$this->withdraw_consent();
		}

		$verdict = $this->s->shield()->check(
			array(
				'email'      => $raw_email,
				'user_agent' => Services::user_agent(),
				'honeypot'   => $honeypot,
				'elapsed'    => $elapsed,
				'country'    => $this->country(),
				'ip_count'   => $this->bump_rate(),
			)
		);
		$suggestion = (string) ( $verdict['suggestion'] ?? '' );

		if ( ! $verdict['ok'] ) {
			$reason = $verdict['reason'];
			if ( in_array( $reason, array( BotShield::REASON_INVALID_EMAIL, BotShield::REASON_TOO_FAST, BotShield::REASON_NO_MX ), true ) ) {
				wp_send_json_success(
					array(
						'stored'     => false,
						'retry'      => BotShield::REASON_TOO_FAST === $reason,
						'suggestion' => $suggestion,
					)
				);
			}
			// Bots learn nothing: same response shape as success. Over the rate limit only this save is dropped: shoppers
			// behind one office or mobile address share it, so their carts must not be blocked for good.
			if ( BotShield::REASON_RATE_LIMITED === $reason ) {
				wp_send_json_success( array( 'stored' => false ) );
			}
			// The bot verdict still applies without consent, but the typed address is not kept.
			$this->block_current( $reason, self::may_keep_contact( $mode, $consent ) ? $raw_email : '' );
			wp_send_json_success( array( 'stored' => false ) );
		}

		if ( ! self::may_keep_contact( $mode, $consent ) ) {
			wp_send_json_success( array( 'stored' => false, 'suggestion' => $suggestion ) );
		}
		if ( WC()->session ) {
			WC()->session->set_customer_session_cookie( true );
			if ( 'checkbox' === $mode ) {
				WC()->session->set( self::SESSION_CONSENT, 1 );
			}
		}

		$contact                = $this->contact_from_fields( $fields );
		$contact['source']      = $source;
		$contact['consent']     = true;
		$contact['sms_consent'] = $sms_consent;
		$row                    = $this->snapshot( $contact );

		wp_send_json_success(
			array(
				'stored'     => (bool) $row,
				'suggestion' => $suggestion,
			)
		);
	}

	// ------------------------------------------------------- "Don't save".

	public function opted_out(): bool {
		return self::said_no(
			isset( $_COOKIE[ self::OPTOUT_COOKIE ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ self::OPTOUT_COOKIE ] ) ) : '',
			function_exists( 'WC' ) && WC()->session ? WC()->session->get( self::SESSION_OPTOUT ) : null
		);
	}

	/** Whether this visitor asked for the cart not to be saved: either record counts. Pure. */
	public static function said_no( string $cookie, $session ): bool {
		return '1' === $cookie || ! empty( $session );
	}

	/** wc-ajax=pagapress_rc_optout: forget what was saved for this visitor, or (undo=1) start saving again. */
	public function ajax_optout(): void {
		Ajax::verify();
		if ( ! function_exists( 'WC' ) || ! WC()->session || ! WC()->cart ) {
			wp_send_json_error( array( 'message' => __( 'Something went wrong. Please try again.', 'paga' ) ), 400 );
		}
		$undo = ! empty( $_POST['undo'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
		WC()->session->set_customer_session_cookie( true );
		WC()->session->set( self::SESSION_OPTOUT, $undo ? null : 1 );
		$this->optout_cookie( ! $undo );

		if ( $undo ) {
			$this->dirty = true; // Saved again at the end of this request, if a contact is known.
		} else {
			$this->forget_visitor();
		}
		wp_send_json_success();
	}

	private function forget_visitor(): void {
		$repo = $this->s->repo();
		foreach ( $repo->ids_of_visitor( Context::session_key(), get_current_user_id(), (int) WC()->session->get( self::SESSION_CART ) ) as $id ) {
			$repo->delete( $id );
		}
		WC()->session->set( self::SESSION_CART, null );
		WC()->session->set( self::SESSION_CONSENT, 0 );
		$this->pending = array();
		$this->dirty   = false;
	}

	/** Lives as long as WooCommerce's cart cookie. */
	private function optout_cookie( bool $on ): void {
		$_COOKIE[ self::OPTOUT_COOKIE ] = $on ? '1' : '';
		if ( headers_sent() ) {
			return;
		}
		$life = (int) apply_filters( 'wc_session_expiration', is_user_logged_in() ? WEEK_IN_SECONDS : 2 * DAY_IN_SECONDS ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own filter.
		$path = defined( 'COOKIEPATH' ) && COOKIEPATH ? COOKIEPATH : '/';
		setcookie( self::OPTOUT_COOKIE, $on ? '1' : '', $on ? time() + $life : time() - 3600, $path, defined( 'COOKIE_DOMAIN' ) ? (string) COOKIE_DOMAIN : '', is_ssl(), false );
	}

	public function remember_utm(): void {
		if ( ! function_exists( 'WC' ) || ! WC()->session || empty( $_GET['utm_source'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		$utm = array();
		foreach ( array( 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content' ) as $k ) {
			if ( ! empty( $_GET[ $k ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$utm[ substr( $k, 4 ) ] = substr( sanitize_text_field( wp_unslash( $_GET[ $k ] ) ), 0, 100 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			}
		}
		if ( 'pagapress' !== ( $utm['source'] ?? '' ) && ! WC()->session->get( self::SESSION_UTM ) ) {
			$utm['landing'] = gmdate( 'c' );
			WC()->session->set( self::SESSION_UTM, $utm );
		}
	}

	// --------------------------------------------------------------- Snapshot.

	/**
	 * Create/update the cart row of the current session.
	 *
	 * @param array $contact email, phone, first_name, last_name, source, consent, sms_consent.
	 * @return array|null Stored row or null when nothing is tracked.
	 */
	public function snapshot( array $contact = array() ): ?array {
		if ( self::$suspended || ! function_exists( 'WC' ) || ! WC()->cart || ! WC()->session || $this->opted_out() ) {
			return null;
		}
		if ( (bool) apply_filters( 'pagapress_recovery_is_bot', BotShield::is_bot_ua( Services::user_agent() ) ) ) {
			return null;
		}
		$session_key = Context::session_key();
		if ( '' === $session_key ) {
			return null;
		}
		$repo = $this->s->repo();
		$row  = $this->current_row( $session_key );
		$cart = WC()->cart;
		if ( $row && Status::BLOCKED === $row['status'] ) {
			return null; // Never touch / re-create carts the shield blocked.
		}

		if ( $cart->is_empty() ) {
			if ( $row && in_array( $row['status'], array( Status::ACTIVE, Status::ANONYMOUS ), true ) && ! $repo->messages_for( (int) $row['id'] ) ) {
				$repo->delete( (int) $row['id'] );
				WC()->session->set( self::SESSION_CART, null );
			}
			return null;
		}

		$known = $this->known_contact();
		if ( $row && ! empty( $row['sms_consent_gmt'] ) && '' !== $row['phone'] ) {
			unset( $known['phone'] ); // The shopper agreed to texts on the number they typed: keep it over the account's number.
		}
		$contact = array_merge( $known, array_filter( $contact, static function ( $v ) { return '' !== $v && null !== $v; } ) );
		$email   = (string) ( $contact['email'] ?? ( $row['email'] ?? '' ) );
		$phone   = $this->s->opt( 'capture_phone', true ) ? (string) ( $contact['phone'] ?? ( $row['phone'] ?? '' ) ) : '';
		$mode    = (string) $this->s->opt( 'consent_mode', 'notice' );

		if ( 'checkbox' === $mode && ! WC()->session->get( self::SESSION_CONSENT ) && empty( $row['consent_gmt'] ) ) {
			return null; // Strict opt-in: nothing is stored without consent.
		}
		$has_contact = '' !== $email || '' !== $phone;
		if ( ! $has_contact && ! $this->s->opt( 'anonymous_carts', false ) && ! $row ) {
			return null;
		}

		$sms       = self::sms_change( $contact['sms_consent'] ?? null, $phone, (string) ( $row['phone'] ?? '' ), ! empty( $row['sms_consent_gmt'] ) );
		$hash      = $this->cart_signature( $cart );
		$signature = md5( $hash . '|' . $email . '|' . $phone . '|' . ( $contact['first_name'] ?? '' ) . '|' . $sms );
		if ( $signature === $this->last_signature ) {
			return $row;
		}
		$this->last_signature = $signature;

		$changed_cart    = ! $row || $row['cart_hash'] !== $hash;
		$changed_contact = $row && ( $email !== $row['email'] || $phone !== $row['phone'] || ( ! empty( $contact['first_name'] ) && $contact['first_name'] !== $row['first_name'] ) || '' !== $sms );

		$needs_consent = ( ! $row || empty( $row['consent_gmt'] ) ) && ( $has_contact || ! empty( $contact['consent'] ) );
		if ( $row && ! $changed_cart && ! $changed_contact && ! $needs_consent ) {
			// Same cart: keep activity fresh at most every 5 minutes (active carts only).
			if ( Status::ACTIVE === $row['status'] && Services::ts( $row['last_activity_gmt'] ) < Services::now() - 300 ) {
				$repo->update( (int) $row['id'], array( 'last_activity_gmt' => Services::gmt() ) );
			}
			return $row;
		}

		$data = $changed_cart ? $this->cart_data( $cart ) : array();
		$data = array_merge(
			$data,
			array(
				'session_key'       => $session_key,
				'user_id'           => get_current_user_id(),
				'email'             => $email,
				'phone'             => $phone,
				'first_name'        => substr( (string) ( $contact['first_name'] ?? ( $row['first_name'] ?? '' ) ), 0, 100 ),
				'last_name'         => substr( (string) ( $contact['last_name'] ?? ( $row['last_name'] ?? '' ) ), 0, 100 ),
				'cart_hash'         => $hash,
				'last_activity_gmt' => Services::gmt(),
				'user_agent'        => Services::user_agent(),
				'ip_hash'           => Token::ip_hash( Services::client_ip(), $this->s->secret() ),
				'locale'            => $this->locale(),
				'country'           => $this->country(),
			)
		);
		if ( $needs_consent ) {
			$text                   = 'checkbox' === $mode ? $this->s->text( 'checkbox_text' ) : ( 'notice' === $mode ? $this->s->text( 'consent_text' ) : '' );
			$data['consent_source'] = $mode . ( ! empty( $contact['source'] ) ? ':' . sanitize_key( $contact['source'] ) : '' );
			$data['consent_gmt']    = Services::gmt();
			$data['consent_hash']   = substr( md5( $text ), 0, 12 );
		}
		if ( '' !== $sms ) {
			$data['sms_consent_gmt'] = 'give' === $sms ? Services::gmt() : null;
		}
		$utm = WC()->session->get( self::SESSION_UTM );
		if ( $utm && ( ! $row || empty( $row['utm'] ) ) ) {
			$data['utm'] = (array) $utm;
		}

		// Bot shield (server-side capture: syntax / blocklists / disposable / crawler addresses).
		if ( '' !== $email ) {
			$verdict = $this->s->shield()->check_email( $email );
			if ( ! $verdict['ok'] && BotShield::REASON_NO_MX !== $verdict['reason'] ) {
				// Reject only this address (invalid, disposable, blocklisted, crawler/test domain): keep the
				// previously stored contact. Blocking the whole session row here would permanently kill
				// recovery for a real shopper who typed a test/typo address once (session rows that are
				// blocked are never touched again).
				$data['email'] = ( $row && $row['email'] !== $email ) ? (string) $row['email'] : '';
				$email         = $data['email'];
				if ( '' === $email && '' === $phone && ! $row && ! $this->s->opt( 'anonymous_carts', false ) ) {
					return null;
				}
			}
		}
		$country = (string) $data['country'];
		if ( '' !== $country && in_array( strtolower( $country ), BotShield::list( (string) $this->s->opt( 'block_countries', '' ) ), true ) ) {
			$data['status'] = Status::BLOCKED;
		}

		$data = (array) apply_filters( 'pagapress_recovery_capture_data', $data, $row, $contact );

		$is_new_email = '' !== $email && ( ! $row || $row['email'] !== $email );
		if ( $row && Status::LOST === $row['status'] ) {
			// Its emails are over, and each is sent once per cart. New shopping starts a new cart, with what is known
			// about the shopper; the old one stays in the reports.
			foreach ( array( 'consent_source', 'consent_gmt', 'consent_hash', 'sms_consent_gmt' ) as $keep ) {
				if ( ! array_key_exists( $keep, $data ) && ! empty( $row[ $keep ] ) ) {
					$data[ $keep ] = $row[ $keep ];
				}
			}
			$row = null;
		}
		if ( $row ) {
			$target = $data['status'] ?? null;
			unset( $data['status'] );
			if ( ! $target ) {
				$has = '' !== $data['email'] || '' !== $data['phone'];
				if ( Status::ANONYMOUS === $row['status'] && $has ) {
					$target = Status::ACTIVE;
				} elseif ( Status::ABANDONED === $row['status'] ) {
					$target = Status::ACTIVE; // Shopper is back: stop the clock, resume the sequence later.
					$data['next_send_gmt'] = null;
				}
			}
			if ( $target && $this->is_suppressed( $email, $phone ) ) {
				$target = Status::UNSUBSCRIBED;
			}
			if ( $target ) {
				$repo->transition( $row, $target, $data );
			} else {
				$repo->update( (int) $row['id'], $data );
			}
			$id = (int) $row['id'];
		} else {
			if ( empty( $data['status'] ) ) {
				$data['status'] = $has_contact ? Status::ACTIVE : Status::ANONYMOUS;
				if ( $has_contact && $this->is_suppressed( $email, $phone ) ) {
					$data['status'] = Status::UNSUBSCRIBED;
				}
			}
			if ( empty( $data['cart_contents'] ) ) {
				$data = array_merge( $this->cart_data( $cart ), $data );
			}
			$data['next_step'] = 1;
			$id                = $repo->insert( $data );
		}
		if ( ! $id ) {
			return null;
		}
		WC()->session->set( self::SESSION_CART, $id );
		WC()->session->set( 'pagapress_rc_seen', 1 );
		$this->touch_last_capture();

		$stored = $repo->find( $id );
		if ( $is_new_email && $stored && Status::BLOCKED !== $stored['status'] ) {
			Events::track(
				'email_captured',
				array(
					'object_id' => $id,
					'value'     => (float) $stored['total'],
					'source'    => (string) ( $contact['source'] ?? 'cart' ),
				)
			);
			do_action( 'pagapress_recovery_email_captured', $stored );
		}
		return $stored;
	}

	/** Whether what the visitor typed may be stored: in checkbox mode only with the box ticked. Pure. */
	public static function may_keep_contact( string $mode, bool $consent ): bool {
		return 'checkbox' !== $mode || $consent;
	}

	/** What the SMS checkbox says: true, false, or null when the page has no such checkbox (nothing changes). Pure. */
	public static function sms_choice( ?string $posted ): ?bool {
		return null === $posted || '' === $posted ? null : '0' !== $posted;
	}

	/**
	 * What happens to the stored SMS consent. It belongs to one number: a new number needs the box ticked again
	 * (a box that is still ticked next to the new number counts). Pure.
	 *
	 * @param bool|null $choice    See sms_choice().
	 * @param string    $phone     Number now.
	 * @param string    $old_phone Stored number.
	 * @param bool      $has       Consent is stored.
	 * @return string 'give', 'withdraw' or '' (no change).
	 */
	public static function sms_change( ?bool $choice, string $phone, string $old_phone, bool $has ): string {
		if ( $choice && '' !== $phone ) {
			return $has && $phone === $old_phone ? '' : 'give';
		}
		return $has && ( false === $choice || $phone !== $old_phone ) ? 'withdraw' : '';
	}

	/** Row for the current session (session pointer first; follows a restored cart into a new browser). */
	public function current_row( string $session_key ): ?array {
		$row = $this->find_current_row( $session_key );
		if ( $row && Status::BLOCKED === $row['status'] && BotShield::REASON_RATE_LIMITED === ( $row['meta']['blocked_reason'] ?? '' ) ) {
			// Blocked by the rate limit of version 1.3.0 or older: let the shopper start over with a new row.
			WC()->session->set( self::SESSION_CART, null );
			return null;
		}
		return $row;
	}

	private function find_current_row( string $session_key ): ?array {
		$repo = $this->s->repo();
		$id   = (int) WC()->session->get( self::SESSION_CART );
		if ( $id ) {
			$row = $repo->find( $id );
			if ( $row && ( Status::is_open( $row['status'] ) || in_array( $row['status'], array( Status::UNSUBSCRIBED, Status::BLOCKED ), true ) ) ) {
				if ( $row['session_key'] !== $session_key ) {
					$repo->update( $id, array( 'session_key' => $session_key ) );
					$row['session_key'] = $session_key;
				}
				return $row;
			}
			WC()->session->set( self::SESSION_CART, null );
			return null;
		}
		// Rows are only ever created with a session pointer, so no pointer means no row: skip the lookup
		// (keeps page views with a cart at zero extra queries). Fallback lookup only for legacy sessions.
		return WC()->session->get( 'pagapress_rc_seen' ) ? $repo->find_open_by_session( $session_key ) : null;
	}

	/** Cart hash incl. coupons (WC's hash covers items + totals). */
	private function cart_signature( \WC_Cart $cart ): string {
		return md5( $cart->get_cart_hash() . '|' . implode( ',', $cart->get_applied_coupons() ) );
	}

	/** Snapshot of items, coupons, totals. */
	public function cart_data( \WC_Cart $cart ): array {
		$items = array();
		foreach ( $cart->get_cart() as $item ) {
			$product = $item['data'] ?? null;
			if ( ! $product instanceof \WC_Product ) {
				continue;
			}
			$parent_id = (int) $item['product_id'];
			$cats      = function_exists( 'wc_get_product_cat_ids' ) ? wc_get_product_cat_ids( $parent_id ) : array();
			$image_id  = $product->get_image_id();
			$items[]   = array(
				'product_id'        => $parent_id,
				'variation_id'      => (int) ( $item['variation_id'] ?? 0 ),
				'quantity'          => (float) $item['quantity'],
				'variation'         => array_map( 'strval', (array) ( $item['variation'] ?? array() ) ),
				'data'              => $this->safe_item_data( $item ),
				'name'              => wp_strip_all_tags( $product->get_name() ),
				'sku'               => (string) $product->get_sku(),
				'image'             => $image_id ? (string) wp_get_attachment_image_url( $image_id, 'woocommerce_thumbnail' ) : '',
				'meta'              => function_exists( 'wc_get_formatted_cart_item_data' ) ? trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( wc_get_formatted_cart_item_data( $item, true ) ) ) ) : '',
				'categories'        => array_map( 'intval', (array) $cats ),
				'line_subtotal'     => (float) ( $item['line_subtotal'] ?? 0 ),
				'line_subtotal_tax' => (float) ( $item['line_subtotal_tax'] ?? 0 ),
				'line_total'        => (float) ( $item['line_total'] ?? 0 ),
				'line_tax'          => (float) ( $item['line_tax'] ?? 0 ),
			);
		}
		$total = (float) $cart->get_total( 'edit' );
		if ( $total <= 0 ) {
			$total = (float) $cart->get_subtotal() + (float) $cart->get_subtotal_tax();
		}
		return array(
			'cart_contents' => $items,
			'coupons'       => Coupons::own_codes( (array) $cart->get_applied_coupons() ),
			'totals'        => array(
				'subtotal'     => (float) $cart->get_subtotal(),
				'subtotal_tax' => (float) $cart->get_subtotal_tax(),
				'discount'     => (float) $cart->get_discount_total(),
				'shipping'     => (float) $cart->get_shipping_total(),
				'tax'          => (float) $cart->get_total_tax(),
				'total'        => $total,
			),
			'total'         => $total,
			'currency'      => get_woocommerce_currency(),
		);
	}

	/** Extra cart item data (add-ons, custom meta) that survives a JSON round trip. */
	private function safe_item_data( array $item ): array {
		$out = array();
		foreach ( $item as $key => $value ) {
			if ( in_array( $key, self::CORE_ITEM_KEYS, true ) || is_object( $value ) || is_resource( $value ) ) {
				continue;
			}
			$json = wp_json_encode( $value );
			if ( false === $json || strlen( $json ) > 10000 ) {
				continue;
			}
			if ( json_decode( $json, true ) === $value ) {
				$out[ $key ] = $value;
			}
		}
		return (array) apply_filters( 'pagapress_recovery_cart_item_data', $out, $item );
	}

	// ---------------------------------------------------------------- Helpers.

	private function known_contact(): array {
		$c = array();
		if ( is_user_logged_in() && $this->s->opt( 'capture_logged_in', true ) ) {
			$user = wp_get_current_user();
			$c    = array(
				'email'      => $user->user_email,
				'first_name' => $user->first_name,
				'last_name'  => $user->last_name,
			);
		}
		if ( WC()->customer ) {
			$billing_email = (string) WC()->customer->get_billing_email();
			if ( '' !== $billing_email && is_email( $billing_email ) && ( is_user_logged_in() ? $this->s->opt( 'capture_logged_in', true ) : true ) ) {
				$c['email'] = $billing_email;
			}
			foreach ( array( 'first_name', 'last_name', 'phone' ) as $f ) {
				$v = (string) call_user_func( array( WC()->customer, 'get_billing_' . $f ) );
				if ( '' !== $v ) {
					$c[ $f ] = $v;
				}
			}
		}
		return array_filter( $this->contact_from_fields( $c ), 'strlen' );
	}

	private function contact_from_fields( array $f ): array {
		$out   = array();
		$email = strtolower( trim( (string) ( $f['email'] ?? '' ) ) );
		if ( '' !== $email && BotShield::is_valid_syntax( $email ) ) {
			$out['email'] = substr( $email, 0, 191 );
		}
		$phone = function_exists( 'wc_sanitize_phone_number' ) ? wc_sanitize_phone_number( (string) ( $f['phone'] ?? '' ) ) : preg_replace( '/[^0-9+]/', '', (string) ( $f['phone'] ?? '' ) );
		if ( strlen( preg_replace( '/[^0-9]/', '', $phone ) ) >= 6 ) {
			$out['phone'] = substr( $phone, 0, 32 );
		}
		foreach ( array( 'first_name', 'last_name' ) as $k ) {
			$v = trim( sanitize_text_field( (string) ( $f[ $k ] ?? '' ) ) );
			if ( '' !== $v ) {
				$out[ $k ] = substr( $v, 0, 100 );
			}
		}
		return $out;
	}

	private function shield_email_ok( string $email ): bool {
		if ( '' === $email ) {
			return true;
		}
		$v = $this->s->shield()->check_email( $email );
		return $v['ok'] || BotShield::REASON_NO_MX === $v['reason'];
	}

	private function is_suppressed( string $email, string $phone ): bool {
		$repo = $this->s->repo();
		return ( '' !== $email && $repo->is_suppressed( $email, 'email' ) ) || ( '' !== $phone && '' === $email && $repo->is_suppressed( $phone, 'phone' ) );
	}

	/** Mark the current open cart blocked (bot verdict). Creates a blocked row for blocklisted emails so admins can see it. */
	private function block_current( string $reason, string $email ): void {
		if ( ! WC()->session ) {
			return;
		}
		$email_reasons = array( BotShield::REASON_BLOCKED_EMAIL, BotShield::REASON_BLOCKED_DOMAIN, BotShield::REASON_DISPOSABLE, BotShield::REASON_CRAWLER_EMAIL, BotShield::REASON_BLOCKED_COUNTRY );
		$email_based   = in_array( $reason, $email_reasons, true );
		$row           = $this->current_row( Context::session_key() );

		// Session-level verdicts (honeypot, bot UA, rate limit, timing) block the whole session's cart.
		if ( ! $email_based ) {
			if ( $row ) {
				$this->s->repo()->transition( $row, Status::BLOCKED, array( 'meta' => array_merge( $row['meta'], array( 'blocked_reason' => $reason ) ) ) );
			}
			return;
		}

		// Email-based verdicts only reject THAT address: a real shopper who mistypes or tries a test
		// address must not lose recovery for the cart (or for the corrected email typed a moment later).
		// We keep an audit row for admins, but never point the session at it and never touch $row.
		if ( '' !== $email && ! WC()->cart->is_empty() && ! $this->s->repo()->find_blocked_audit( $email, Context::session_key() ) ) {
			$blocked_id = $this->s->repo()->insert(
				array_merge(
					$this->cart_data( WC()->cart ),
					array(
						'session_key' => '', // Audit only: never linked to the live session.
						'email'       => substr( strtolower( $email ), 0, 191 ),
						'status'      => Status::BLOCKED,
						'ip_hash'     => Token::ip_hash( Services::client_ip(), $this->s->secret() ),
						'user_agent'  => Services::user_agent(),
						'meta'        => array( 'blocked_reason' => $reason ),
					)
				)
			);
			unset( $blocked_id );
		}
	}

	/** SMS box unticked: no more texts for this cart, whatever its status. */
	private function withdraw_sms_consent(): void {
		$row = WC()->session ? $this->current_row( Context::session_key() ) : null;
		if ( $row && ! empty( $row['sms_consent_gmt'] ) ) {
			$this->s->repo()->update( (int) $row['id'], array( 'sms_consent_gmt' => null ) );
		}
	}

	/** Checkbox unticked: forget consent and stop tracking this cart. */
	private function withdraw_consent(): void {
		if ( ! WC()->session ) {
			return;
		}
		$given = (bool) WC()->session->get( self::SESSION_CONSENT );
		WC()->session->set( self::SESSION_CONSENT, 0 );
		$row = $this->current_row( Context::session_key() );
		// A cart that already gets reminders is only dropped when the box was ticked in this browser before: on a cart
		// opened from a recovery link in another browser the box starts empty, which is not a withdrawal.
		$statuses = $given ? array( Status::ACTIVE, Status::ANONYMOUS, Status::ABANDONED, Status::LOST ) : array( Status::ACTIVE, Status::ANONYMOUS );
		if ( $row && in_array( $row['status'], $statuses, true ) ) {
			$this->s->repo()->delete( (int) $row['id'] );
			WC()->session->set( self::SESSION_CART, null );
		}
	}

	/** Per-IP rate counter (10 minute window). Returns the count including this request. */
	private function bump_rate(): int {
		$hash = Token::ip_hash( Services::client_ip(), $this->s->secret() );
		if ( '' === $hash ) {
			return 0;
		}
		$key    = 'pagapress_rc_rw_' . substr( $hash, 0, 24 );
		$window = self::rate_window( get_transient( $key ), Services::now() );
		set_transient( $key, $window, max( 1, $window[1] - Services::now() ) );
		return $window[0];
	}

	/**
	 * Count a request in a fixed 10-minute window. Saving again does not extend the window. Pure.
	 *
	 * @param mixed $stored array{0:int,1:int} count, end of the window.
	 * @return array{0:int,1:int}
	 */
	public static function rate_window( $stored, int $now ): array {
		if ( ! is_array( $stored ) || (int) ( $stored[1] ?? 0 ) <= $now ) {
			return array( 1, $now + 600 );
		}
		return array( (int) $stored[0] + 1, (int) $stored[1] );
	}

	private function country(): string {
		$country = WC()->customer ? (string) WC()->customer->get_billing_country() : '';
		if ( '' === $country && '' !== (string) $this->s->opt( 'block_countries', '' ) && class_exists( '\WC_Geolocation' ) ) {
			$geo     = \WC_Geolocation::geolocate_ip( Services::client_ip(), false, false );
			$country = (string) ( $geo['country'] ?? '' );
		}
		return strtoupper( substr( $country, 0, 2 ) );
	}

	private function locale(): string {
		$locale = function_exists( 'determine_locale' ) ? determine_locale() : get_locale();
		if ( function_exists( 'pll_current_language' ) ) {
			$pll    = pll_current_language( 'locale' );
			$locale = $pll ? $pll : $locale;
		}
		return substr( (string) apply_filters( 'pagapress_recovery_capture_locale', $locale ), 0, 20 );
	}

	private function touch_last_capture(): void {
		$last = (int) get_option( self::LAST_CAPTURE, 0 );
		if ( $last < Services::now() - 60 ) {
			update_option( self::LAST_CAPTURE, Services::now(), false );
		}
	}

	// ------------------------------------------------------------------ Front.

	public function enqueue(): void {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return;
		}
		$page = Context::page_type();
		if ( 'checkout' === $page ) {
			$this->enqueue_checkout();
		} elseif ( $this->popup_wanted( $page ) ) {
			Assets::style( 'pagapress-recovery', 'css/recovery/recovery.css' );
			Assets::script( 'pagapress-recovery-popup', 'js/recovery/popup.js' );
			Assets::add_front_data( 'recovery', $this->front_data() );
		}
	}

	private function enqueue_checkout(): void {
		Assets::style( 'pagapress-recovery', 'css/recovery/recovery.css' );
		Assets::script( 'pagapress-recovery-capture', 'js/recovery/capture.js' );
		Assets::add_front_data( 'recovery', $this->front_data() );
	}

	private function front_data(): array {
		$mode = (string) $this->s->opt( 'consent_mode', 'notice' );
		$row  = WC()->session ? $this->current_row( Context::session_key() ) : null;
		return array(
			'debounce'   => 900,
			'minFill'    => (int) $this->s->opt( 'min_fill_seconds', 2 ),
			'phone'      => (bool) $this->s->opt( 'capture_phone', true ),
			'known'      => $row && '' !== $row['email'],
			'loggedIn'   => is_user_logged_in(),
			'optedOut'   => $this->opted_out(),
			'cookie'     => array(
				'name' => self::OPTOUT_COOKIE,
				'path' => defined( 'COOKIEPATH' ) && COOKIEPATH ? COOKIEPATH : '/',
			),
			'cartCount'  => (int) WC()->cart->get_cart_contents_count(),
			'consent'    => array(
				'mode'     => $mode,
				'text'     => $this->s->text( 'consent_text' ),
				'checkbox' => $this->s->text( 'checkbox_text' ),
				'given'    => $row && ! empty( $row['consent_gmt'] ) && ( 'checkbox' !== $mode || WC()->session->get( self::SESSION_CONSENT ) ),
			),
			'sms'        => array(
				'enabled' => (bool) $this->s->opt( 'sms_enabled', false ) && null !== $this->s->sms_provider(),
				'text'    => $this->s->text( 'sms_consent_text' ),
				'given'   => $row && ! empty( $row['sms_consent_gmt'] ),
			),
			'popup'      => array(
				'trigger'   => (string) $this->s->opt( 'popup_trigger', 'exit' ),
				'frequency' => (int) $this->s->opt( 'popup_frequency_days', 7 ),
			),
			'i18n'       => array(
				/* translators: %s: suggested e-mail address */
				'didYouMean' => __( 'Did you mean %s?', 'paga' ),
				'useIt'      => __( 'Use suggested address', 'paga' ),
				'saved'      => __( 'Your cart is saved.', 'paga' ),
				'notSaved'   => __( 'We could not save your cart.', 'paga' ),
				'tickBox'    => __( 'Please tick the box so we can save your cart.', 'paga' ),
				'invalid'    => __( 'Please enter a valid email address.', 'paga' ),
				'optOut'     => __( 'Don\'t save my cart', 'paga' ),
				'optedOut'   => __( 'OK, your cart is not saved.', 'paga' ),
				'undo'       => __( 'Undo', 'paga' ),
			),
		);
	}

	private function popup_wanted( string $page ): bool {
		if ( ! $this->s->opt( 'popup_enabled', false ) || is_user_logged_in() || ! in_array( $page, array( 'cart', 'product', 'shop', 'other' ), true ) ) {
			return false;
		}
		$trigger = (string) $this->s->opt( 'popup_trigger', 'exit' );
		if ( 'add_to_cart' !== $trigger && WC()->cart->is_empty() && 'both' !== $trigger ) {
			return false;
		}
		$row = WC()->session ? $this->current_row( Context::session_key() ) : null;
		return ! ( $row && '' !== $row['email'] );
	}

	public function render_popup(): void {
		if ( ! wp_script_is( 'pagapress-recovery-popup', 'enqueued' ) ) {
			return;
		}
		$mode = (string) $this->s->opt( 'consent_mode', 'notice' );
		Templates::render(
			'recovery/popup',
			array(
				'title'         => $this->s->text( 'popup_title' ),
				'text'          => $this->s->text( 'popup_text' ),
				'button'        => $this->s->text( 'popup_button' ),
				'consent_mode'  => $mode,
				'consent_text'  => 'checkbox' === $mode ? $this->s->text( 'checkbox_text' ) : $this->s->text( 'consent_text' ),
			)
		);
	}
}
