<?php
/**
 * Visit tracking that survives full-page caching:
 *  - ?ref=SLUG  → tiny footer script → POST wc-ajax=pagapress_aff_visit (uncached) → signed first-party cookie.
 *  - /ref/SLUG/ → server-side 302 that sets the cookie (no JavaScript needed; good for email, social, QR).
 * Also auto-applies the affiliate's coupon for referred visitors once the cart has items.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Affiliates;

use PagaPress\Ajax;
use PagaPress\Events;

defined( 'ABSPATH' ) || exit;

final class Tracking {

	const QUERY_VAR      = 'pagapress_aff_ref';
	const REWRITE_OPTION = 'pagapress_aff_rewrite';
	const DEDUPE_SECONDS = 1800;

	/** @var Services */
	private $s;

	/** @var array|null|false Cached verified cookie for this request (false = not read yet). */
	private $current = false;

	/** @var bool */
	private $applying = false;

	public function __construct( Services $s ) {
		$this->s = $s;
	}

	public function hooks(): void {
		add_action( 'init', array( $this, 'rewrite' ), 5 );
		add_action( 'init', array( $this, 'maybe_flush' ), 99 );
		add_filter( 'query_vars', array( $this, 'query_vars' ) );
		add_action( 'parse_request', array( $this, 'pretty_link' ), 1 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ), 20 );
		add_filter( 'script_loader_tag', array( $this, 'script_tag' ), 10, 2 );
		Ajax::front( 'aff_visit', array( $this, 'ajax_visit' ) );
		add_action( 'woocommerce_cart_loaded_from_session', array( $this, 'maybe_auto_apply' ), 20 );
	}

	// ---- Rewrite (/ref/SLUG/) ------------------------------------------------------------------------------

	private function regex(): string {
		return '^' . preg_quote( $this->s->param(), '#' ) . '/([^/]+)/?$';
	}

	public function rewrite(): void {
		add_rewrite_rule( $this->regex(), 'index.php?' . self::QUERY_VAR . '=$matches[1]', 'top' );
	}

	/** Flush once when our rule (or the My Account endpoint) is missing: on enable, after a settings save, etc. */
	public function maybe_flush(): void {
		$rules = get_option( 'rewrite_rules' );
		$want  = md5( $this->regex() . '|' . Portal::ENDPOINT );
		if ( ! is_array( $rules ) || ! isset( $rules[ $this->regex() ] ) || get_option( self::REWRITE_OPTION ) !== $want ) {
			if ( get_transient( 'pagapress_aff_flushing' ) ) {
				return;
			}
			set_transient( 'pagapress_aff_flushing', 1, 60 );
			flush_rewrite_rules( false );
			update_option( self::REWRITE_OPTION, $want, false );
			delete_transient( 'pagapress_aff_flushing' );
		}
	}

	public function query_vars( array $vars ): array {
		$vars[] = self::QUERY_VAR;
		return $vars;
	}

	/** Uncached 302: record visit, set cookie server-side, redirect to the target (same site only). */
	public function pretty_link( \WP $wp ): void {
		if ( empty( $wp->query_vars[ self::QUERY_VAR ] ) ) {
			return;
		}
		$ref = sanitize_key( rawurldecode( (string) $wp->query_vars[ self::QUERY_VAR ] ) );
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- public redirect link.
		$to   = isset( $_GET['to'] ) ? esc_url_raw( wp_unslash( $_GET['to'] ) ) : '';
		$args = array();
		foreach ( $_GET as $k => $v ) {
			$k = sanitize_key( $k );
			if ( 'to' !== $k && is_scalar( $v ) && preg_match( '/^(utm_[a-z]+|sub|sub_id|campaign)$/', $k ) ) {
				$args[ $k ] = sanitize_text_field( wp_unslash( (string) $v ) );
			}
		}
		// phpcs:enable
		$target = '' !== $to ? wp_validate_redirect( 0 === strpos( $to, '/' ) ? home_url( $to ) : $to, home_url( '/' ) ) : home_url( '/' );
		$target = (string) apply_filters( 'pagapress_affiliates_redirect_url', $target, $ref );

		$this->record(
			$ref,
			array(
				'landing'  => $target,
				'referrer' => wp_get_raw_referer() ? (string) wp_get_raw_referer() : '',
				'campaign' => $args['utm_campaign'] ?? ( $args['campaign'] ?? '' ),
				'sub_id'   => $args['sub'] ?? ( $args['sub_id'] ?? '' ),
				'medium'   => 'pretty',
			)
		);
		nocache_headers();
		header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' );
		wp_safe_redirect( $args ? add_query_arg( array_map( 'rawurlencode', $args ), $target ) : $target, 302, 'Paga' );
		exit;
	}

	// ---- Script + endpoint ---------------------------------------------------------------------------------

	public function enqueue(): void {
		if ( is_admin() || ! function_exists( 'WC' ) ) {
			return;
		}
		$rel = 'js/affiliates/track.js';
		wp_enqueue_script( 'pagapress-aff-track', \PagaPress\Assets::url( $rel ), array(), \PagaPress\Assets::version( $rel ), array( 'in_footer' => true ) );
		$cfg = array(
			'u' => Ajax::url( 'aff_visit' ),
			'p' => $this->s->param(),
			'c' => 'require' === $this->s->opt( 'consent_mode' ) ? 1 : 0,
			'k' => (string) $this->s->opt( 'consent_category', 'marketing' ),
		);
		wp_add_inline_script( 'pagapress-aff-track', 'window.pagapressAff=' . wp_json_encode( $cfg ) . ';', 'before' );
	}

	/** Keep JS optimizers (combine / defer / delay) away from the tracking script. */
	public function script_tag( string $tag, string $handle ): string {
		if ( 'pagapress-aff-track' === $handle && false === strpos( $tag, 'data-no-optimize' ) ) {
			$tag = str_replace( '<script ', '<script data-no-optimize="1" data-no-defer="1" data-cfasync="false" data-pagespeed-no-defer nowprocket ', $tag );
		}
		return $tag;
	}

	/**
	 * wc-ajax=pagapress_aff_visit. No nonce on purpose: it is called from page-cached HTML (nonces would be stale),
	 * it only records a visit for the visitor's own browser, and it is protected by a same-origin check, bot filter
	 * and per-IP rate limit.
	 */
	public function ajax_visit(): void {
		nocache_headers();
		header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' );
		if ( 'POST' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '' ) ) {
			wp_send_json_error( array( 'reason' => 'method' ), 405 );
		}
		$origin = isset( $_SERVER['HTTP_ORIGIN'] ) ? (string) wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['HTTP_ORIGIN'] ) ), PHP_URL_HOST ) : '';
		if ( '' !== $origin && strtolower( $origin ) !== strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) ) {
			wp_send_json_error( array( 'reason' => 'origin' ), 403 );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- see method doc.
		$ref  = isset( $_POST['ref'] ) ? sanitize_key( wp_unslash( $_POST['ref'] ) ) : '';
		$data = array(
			'landing'  => isset( $_POST['landing'] ) ? esc_url_raw( wp_unslash( $_POST['landing'] ) ) : '',
			'referrer' => isset( $_POST['referrer'] ) ? esc_url_raw( wp_unslash( $_POST['referrer'] ) ) : '',
			'campaign' => isset( $_POST['campaign'] ) ? sanitize_text_field( wp_unslash( $_POST['campaign'] ) ) : '',
			'sub_id'   => isset( $_POST['sub'] ) ? sanitize_text_field( wp_unslash( $_POST['sub'] ) ) : '',
			'medium'   => 'js',
		);
		// phpcs:enable
		wp_send_json_success( $this->record( $ref, $data ) );
	}

	/**
	 * Validate a referral visit, record it and set the cookie.
	 *
	 * @return array{recorded: bool, cookie: bool, reason: string}
	 */
	public function record( string $ref, array $data ): array {
		$result = array( 'recorded' => false, 'cookie' => false, 'reason' => '' );
		$aff    = $this->s->resolve_ref( $ref );
		if ( ! $aff ) {
			$result['reason'] = 'unknown';
			return $result;
		}
		$ua = Services::user_agent();
		if ( $this->s->is_bot( $ua ) ) {
			$result['reason'] = 'bot';
			return $result;
		}
		if ( is_user_logged_in() && get_current_user_id() === (int) $aff['user_id'] ) {
			$result['reason'] = 'self';
			return $result;
		}
		if ( ! $this->has_consent() ) {
			$result['reason'] = 'consent';
			return $result;
		}
		$ip_hash = Fraud::ip_hash( Services::client_ip(), $this->s->secret() );
		$limit   = (int) $this->s->opt( 'visit_rate_limit', 30 );
		if ( $limit > 0 && '' !== $ip_hash ) {
			$key  = 'pagapress_aff_rl_' . substr( $ip_hash, 0, 24 ) . '_' . (int) floor( time() / 60 );
			$hits = (int) get_transient( $key ) + 1;
			set_transient( $key, $hits, 120 );
			if ( ! Fraud::within_limit( $hits, $limit ) ) {
				$result['reason'] = 'rate_limited';
				return $result;
			}
		}
		if ( ! apply_filters( 'pagapress_affiliates_visit_allowed', true, $aff, $data ) ) {
			$result['reason'] = 'filtered';
			return $result;
		}

		$existing = $this->current();
		$aff_id   = (int) $aff['id'];
		// Same affiliate, recent visit already recorded: don't double count refreshes.
		if ( $existing && $existing['affiliate_id'] === $aff_id && time() - $existing['ts'] < self::DEDUPE_SECONDS ) {
			$result['reason'] = 'duplicate';
			$result['cookie'] = true;
			return $result;
		}

		$referrer_host = '' !== (string) $data['referrer'] ? (string) wp_parse_url( (string) $data['referrer'], PHP_URL_HOST ) : '';
		$visit_id      = $this->s->repo()->insert_visit(
			array(
				'affiliate_id'  => $aff_id,
				'landing_url'   => substr( (string) $data['landing'], 0, 2048 ),
				'referrer_host' => substr( strtolower( $referrer_host ), 0, 190 ),
				'campaign'      => substr( (string) $data['campaign'], 0, 100 ),
				'sub_id'        => substr( (string) $data['sub_id'], 0, 100 ),
				'medium'        => substr( (string) $data['medium'], 0, 10 ),
				'ip_hash'       => $ip_hash,
				'ua_hash'       => '' !== $ua ? hash_hmac( 'sha256', 'ua|' . $ua, $this->s->secret() ) : '',
			)
		);
		$result['recorded'] = $visit_id > 0;

		$keep = $existing && $existing['affiliate_id'] !== $aff_id && 'first' === $this->s->opt( 'credit', 'first' );
		if ( ! $keep ) {
			$this->set_cookie( $aff_id, $visit_id );
			$result['cookie'] = true;
		} else {
			$result['reason'] = 'first_click_kept';
		}

		Events::track( 'affiliate_visit', array( 'object_id' => $aff_id, 'value' => 0, 'visit_id' => $visit_id ) );
		do_action( 'pagapress_affiliates_visit_recorded', $visit_id, $aff, $data );
		return $result;
	}

	/** Consent mode: WP Consent API (wp_has_consent) or the `wp_has_consent` filter used by consent plugins. */
	public function has_consent(): bool {
		if ( 'require' !== $this->s->opt( 'consent_mode' ) ) {
			return (bool) apply_filters( 'pagapress_affiliates_has_consent', true );
		}
		$cat = (string) $this->s->opt( 'consent_category', 'marketing' );
		$ok  = function_exists( 'wp_has_consent' ) ? (bool) wp_has_consent( $cat ) : (bool) apply_filters( 'wp_has_consent', false, $cat ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WP Consent API's own filter, read for compatibility with consent plugins.
		return (bool) apply_filters( 'pagapress_affiliates_has_consent', $ok );
	}

	private function set_cookie( int $affiliate_id, int $visit_id ): void {
		$now   = time();
		$value = CookieToken::sign( $affiliate_id, $visit_id, $now, $this->s->secret() );
		$name  = $this->s->cookie_name();
		if ( ! headers_sent() ) {
			setcookie(
				$name,
				$value,
				array(
					'expires'  => $now + $this->s->ttl(),
					'path'     => defined( 'COOKIEPATH' ) && COOKIEPATH ? COOKIEPATH : '/',
					'domain'   => defined( 'COOKIE_DOMAIN' ) && COOKIE_DOMAIN ? (string) COOKIE_DOMAIN : '',
					'secure'   => is_ssl(),
					'httponly' => true,
					'samesite' => 'Lax',
				)
			);
		}
		$_COOKIE[ $name ] = $value;
		$this->current    = array( 'affiliate_id' => $affiliate_id, 'visit_id' => $visit_id, 'ts' => $now );
	}

	/**
	 * The cookie of this request, telling an outdated one from none: ['ok'|'expired'|'none', affiliate id].
	 */
	public function cookie_state(): array {
		$current = $this->current();
		if ( $current ) {
			return array( 'ok', (int) $current['affiliate_id'] );
		}
		$name = $this->s->cookie_name();
		$raw  = isset( $_COOKIE[ $name ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) ) : '';
		// Without a lifetime, only a forged or broken value fails.
		$old = '' !== $raw ? CookieToken::verify( $raw, $this->s->secret(), time(), 0 ) : null;
		return $old ? array( 'expired', (int) $old['affiliate_id'] ) : array( 'none', 0 );
	}

	/** Consent is asked for, but nothing on this site can give it: visits through links are not counted. */
	public function consent_plugin_missing(): bool {
		return 'require' === $this->s->opt( 'consent_mode' ) && ! function_exists( 'wp_has_consent' ) && ! has_filter( 'wp_has_consent' ) && ! has_filter( 'pagapress_affiliates_has_consent' );
	}

	/** Known for certain: a consent tool answers, and this visitor has not accepted. */
	public function consent_refused(): bool {
		return 'require' === $this->s->opt( 'consent_mode' ) && ! $this->consent_plugin_missing() && ! $this->has_consent();
	}

	/** Verified attribution cookie of this request, or null. */
	public function current(): ?array {
		if ( false === $this->current ) {
			$name          = $this->s->cookie_name();
			$raw           = isset( $_COOKIE[ $name ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) ) : '';
			$this->current = '' !== $raw ? CookieToken::verify( $raw, $this->s->secret(), time(), $this->s->ttl() ) : null;
		}
		return $this->current;
	}

	// ---- Coupon auto-apply ----------------------------------------------------------------------------------

	public function maybe_auto_apply( $cart = null ): void {
		if ( $this->applying || ! $this->s->opt( 'auto_apply_coupon', true ) || ! function_exists( 'WC' ) || ! WC()->cart || ! WC()->session ) {
			return;
		}
		if ( is_admin() && ! wp_doing_ajax() ) {
			return;
		}
		$att = $this->current();
		if ( ! $att || WC()->cart->is_empty() || ! wc_coupons_enabled() ) {
			return;
		}
		$flag = 'pagapress_aff_auto_' . $att['affiliate_id'];
		if ( WC()->session->get( $flag ) ) {
			return;
		}
		$aff = $this->s->active_affiliate( $att['affiliate_id'] );
		if ( ! $aff ) {
			return;
		}
		$code = '';
		foreach ( $this->s->coupons_for( (int) $aff['id'] ) as $c ) {
			if ( $c['auto_apply'] ) {
				$code = (string) $c['code'];
				break;
			}
		}
		$code = (string) apply_filters( 'pagapress_affiliates_auto_apply_coupon', $code, $aff );
		WC()->session->set( $flag, 1 );
		if ( '' === $code || WC()->cart->has_discount( $code ) ) {
			return;
		}
		$this->applying = true;
		WC()->cart->apply_coupon( $code );
		$this->applying = false;
	}
}
