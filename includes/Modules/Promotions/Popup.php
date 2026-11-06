<?php
/**
 * Exit-intent / first-visit coupon popup (off by default).
 *
 * Email capture → a unique, single-use, email-locked coupon created by the recovery module's coupon service
 * (`Recovery\Coupons::create()`, shaped through its public `pagapress_recovery_coupon` filter, so its daily
 * cleanup also removes expired unused popup codes) → auto-applied to the cart (or as soon as it has items).
 *
 * Honours the recovery consent mode (notice / required checkbox / none) and its BotShield (honeypot, bot UA,
 * fill time, disposable/blocked domains, rate limit). Never on the checkout by default; frequency-capped in the
 * browser; one code per email.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Promotions;

use PagaPress\Ajax;
use PagaPress\Assets;
use PagaPress\Context;
use PagaPress\Events;
use PagaPress\Settings;
use PagaPress\Templates;

defined( 'ABSPATH' ) || exit;

final class Popup {

	const META_FLAG  = '_pagapress_promo_popup';
	const META_EMAIL = '_pagapress_promo_popup_email';
	const S_CLAIMED  = 'pagapress_promo_popup_code';

	/** @var Module */
	private $module;

	/** @var string|null Email being issued (for the recovery filter). */
	private $issuing = null;

	public function __construct( Module $module ) {
		$this->module = $module;
	}

	public function hooks(): void {
		Ajax::front( 'promo_popup', array( $this, 'ajax_claim' ) );
		if ( ! $this->module->get( 'popup_enabled' ) ) {
			return;
		}
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ), 30 );
		add_action( 'wp_footer', array( $this, 'render' ), 20 );
	}

	private function wanted(): bool {
		if ( ! $this->module->get( 'popup_enabled' ) || ( $this->module->get( 'popup_guests_only' ) && is_user_logged_in() ) ) {
			return false;
		}
		$page = Context::page_type();
		if ( in_array( $page, array( 'thankyou', 'order-pay' ), true ) ) {
			return false;
		}
		if ( 'checkout' === $page && ! $this->module->get( 'popup_on_checkout' ) ) {
			return false;
		}
		return (bool) apply_filters( 'pagapress_promotions_popup_wanted', true, $page );
	}

	public function enqueue(): void {
		if ( ! $this->wanted() ) {
			return;
		}
		Assets::style( 'pagapress-promotions', 'css/promotions/promotions.css' );
		Assets::script( 'pagapress-promotions-popup', 'js/promotions/popup.js' );
		Assets::add_front_data(
			'promotions',
			array(
				'popup' => array(
					'trigger'   => (string) $this->module->get( 'popup_trigger' ),
					'delay'     => max( 0, (int) $this->module->get( 'popup_delay' ) ),
					'frequency' => max( 0, (int) $this->module->get( 'popup_frequency_days' ) ),
					'minFill'   => (int) Settings::get( 'recovery', 'min_fill_seconds', 2 ),
					'i18n'      => array(
						'invalid' => __( 'Please enter a valid email address.', 'pagapress' ),
						'consent' => __( 'Please tick the box to receive your code.', 'pagapress' ),
						'copied'  => __( 'Code copied.', 'pagapress' ),
					),
				),
			)
		);
	}

	public function render(): void {
		if ( ! wp_script_is( 'pagapress-promotions-popup', 'enqueued' ) ) {
			return;
		}
		$mode = $this->consent_mode();
		Templates::render(
			'promotions/popup',
			array(
				'title'        => (string) $this->module->get( 'popup_title' ),
				'text'         => (string) $this->module->get( 'popup_text' ),
				'button'       => (string) $this->module->get( 'popup_button' ),
				'consent_mode' => $mode,
				'consent_text' => 'checkbox' === $mode ? (string) Settings::get( 'recovery', 'checkbox_text' ) : (string) Settings::get( 'recovery', 'consent_text' ),
			)
		);
	}

	private function consent_mode(): string {
		$mode = (string) Settings::get( 'recovery', 'consent_mode', 'notice' );
		return in_array( $mode, array( 'notice', 'checkbox', 'none' ), true ) ? $mode : 'notice';
	}

	/** @return \PagaPress\Modules\Recovery\Module|null */
	private function recovery() {
		$m = \PagaPress\Plugin::instance()->module( 'recovery' );
		return $m instanceof \PagaPress\Modules\Recovery\Module ? $m : null;
	}

	/** wc-ajax=pagapress_promo_popup */
	public function ajax_claim(): void {
		Ajax::verify();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified above.
		$email    = isset( $_POST['email'] ) ? strtolower( trim( sanitize_text_field( wp_unslash( $_POST['email'] ) ) ) ) : '';
		$honeypot = isset( $_POST['hp'] ) ? sanitize_text_field( wp_unslash( $_POST['hp'] ) ) : '';
		$elapsed  = isset( $_POST['t'] ) ? max( 0, (float) $_POST['t'] ) / 1000 : 0.0;
		$consent  = ! empty( $_POST['consent'] ) && '0' !== $_POST['consent'];
		// phpcs:enable
		if ( ! $this->module->get( 'popup_enabled' ) || ! function_exists( 'WC' ) || ! WC()->session ) {
			wp_send_json_error( array( 'message' => __( 'This offer is not available.', 'pagapress' ) ), 400 );
		}
		$fake_ok = array( 'message' => (string) $this->module->get( 'popup_success' ), 'code' => '' );

		$recovery = $this->recovery();
		$shield   = $recovery && Settings::module_enabled( 'recovery' ) ? $recovery->services()->shield() : new \PagaPress\Modules\Recovery\BotShield( array( 'rate_limit' => 20 ) );
		$verdict  = $shield->check(
			array(
				'email'      => $email,
				'user_agent' => \PagaPress\Modules\Recovery\Services::user_agent(),
				'honeypot'   => $honeypot,
				'elapsed'    => $elapsed,
				'country'    => WC()->customer ? (string) WC()->customer->get_billing_country() : '',
				'ip_count'   => $this->bump_rate(),
			)
		);
		if ( ! $verdict['ok'] ) {
			$email_reasons = array( 'invalid_email', 'no_mx', 'disposable_domain', 'blocked_email', 'blocked_domain', 'crawler_email' );
			if ( in_array( (string) $verdict['reason'], $email_reasons, true ) || '' === $email ) {
				wp_send_json_error(
					array(
						'message'    => __( 'Please use a valid email address you can receive mail at.', 'pagapress' ),
						'suggestion' => (string) ( $verdict['suggestion'] ?? '' ),
					),
					400
				);
			}
			wp_send_json_success( $fake_ok ); // Bots learn nothing.
		}
		if ( 'checkbox' === $this->consent_mode() && ! $consent ) {
			wp_send_json_error( array( 'message' => __( 'Please tick the box to receive your code.', 'pagapress' ) ), 400 );
		}

		$code = $this->code_for( $email );
		if ( '' === $code ) {
			wp_send_json_error( array( 'message' => __( 'Sorry, we could not create a code for this address. It may have been used already.', 'pagapress' ) ), 400 );
		}

		WC()->session->set_customer_session_cookie( true );
		WC()->session->set( self::S_CLAIMED, $code );
		if ( WC()->customer && '' === (string) WC()->customer->get_billing_email() ) {
			WC()->customer->set_billing_email( $email );
			WC()->customer->save();
		}
		$applied = false;
		if ( WC()->cart && ! WC()->cart->is_empty() ) {
			$applied = WC()->cart->has_discount( $code ) || WC()->cart->apply_coupon( $code );
			wc_clear_notices();
		} else {
			$pending   = (array) WC()->session->get( PromoLinks::S_PENDING, array() );
			$pending[] = $code;
			WC()->session->set( PromoLinks::S_PENDING, array_values( array_unique( $pending ) ) );
		}

		// Hand the email to cart recovery (it applies its own consent and rules).
		if ( $recovery && Settings::module_enabled( 'recovery' ) && ( 'checkbox' !== $this->consent_mode() || $consent ) ) {
			try {
				$recovery->services()->capture()->snapshot(
					array(
						'email'   => $email,
						'source'  => 'popup',
						'consent' => true,
					)
				);
			} catch ( \Throwable $e ) {
				Module::log( 'Popup capture failed: ' . $e->getMessage(), 'warning' );
			}
		}
		Events::track( 'email_captured', array( 'source' => 'promo_popup' ) );
		do_action( 'pagapress_promotions_popup_claimed', $code, $email );

		wp_send_json_success(
			array(
				'code'    => wc_strtoupper( $code ),
				'applied' => $applied,
				'message' => $applied ? (string) $this->module->get( 'popup_success' ) : __( 'Your code will be applied as soon as you add something to your cart.', 'pagapress' ),
			)
		);
	}

	/** Existing unused code for this email, or a new one. '' when not possible / already used. */
	private function code_for( string $email ): string {
		$hash     = md5( $email );
		$existing = get_posts(
			array(
				'post_type'      => 'shop_coupon',
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Single-row lookup (posts_per_page 1, no_found_rows), only on popup sign-up.
					array(
						'key'   => self::META_EMAIL,
						'value' => $hash,
					),
				),
			)
		);
		if ( $existing ) {
			$coupon  = new \WC_Coupon( (int) $existing[0] );
			$expires = $coupon->get_date_expires();
			if ( $coupon->get_usage_count() > 0 || ( $expires && $expires->getTimestamp() < time() ) ) {
				return '';
			}
			return $coupon->get_code();
		}

		$recovery = $this->recovery();
		$this->issuing = $email;
		add_filter( 'pagapress_recovery_coupon', array( $this, 'shape_coupon' ), 99, 3 );
		try {
			if ( $recovery ) {
				$made = $recovery->services()->coupons()->create(
					array(
						'id'    => 0,
						'email' => $email,
					),
					0
				);
				$code = $made ? (string) $made['code'] : '';
			} else {
				$code = $this->create_own( $email );
			}
		} catch ( \Throwable $e ) {
			Module::log( 'Popup coupon failed: ' . $e->getMessage(), 'error' );
			$code = '';
		} finally {
			remove_filter( 'pagapress_recovery_coupon', array( $this, 'shape_coupon' ), 99 );
			$this->issuing = null;
		}
		return wc_format_coupon_code( $code );
	}

	/**
	 * Shape a recovery-created coupon into a popup coupon (only while this class is issuing one).
	 *
	 * @param \WC_Coupon $coupon Coupon.
	 */
	public function shape_coupon( $coupon, $cart = array(), $step = 0 ) {
		if ( null === $this->issuing || ! $coupon instanceof \WC_Coupon ) {
			return $coupon;
		}
		$type   = (string) $this->module->get( 'popup_coupon_type' );
		$amount = (float) $this->module->get( 'popup_coupon_amount' );
		if ( 'free_shipping' === $type ) {
			$coupon->set_discount_type( 'fixed_cart' );
			$coupon->set_amount( 0 );
			$coupon->set_free_shipping( true );
		} else {
			$coupon->set_discount_type( 'fixed_cart' === $type ? 'fixed_cart' : 'percent' );
			$coupon->set_amount( 'percent' === $type ? min( 100, max( 0, $amount ) ) : max( 0, $amount ) );
			$coupon->set_free_shipping( false );
		}
		$coupon->set_individual_use( (bool) $this->module->get( 'popup_individual_use' ) );
		$coupon->set_minimum_amount( max( 0, (float) $this->module->get( 'popup_coupon_min_spend' ) ) );
		$coupon->set_date_expires( time() + max( 1, (int) $this->module->get( 'popup_coupon_expiry_days' ) ) * DAY_IN_SECONDS );
		$coupon->set_description( __( 'PagaPress welcome popup (single use, locked to the email)', 'pagapress' ) );
		$coupon->update_meta_data( self::META_FLAG, 1 );
		$coupon->update_meta_data( self::META_EMAIL, md5( (string) $this->issuing ) );
		return apply_filters( 'pagapress_promotions_popup_coupon', $coupon, $this->issuing );
	}

	/** Fallback when the recovery module class is unavailable. */
	private function create_own( string $email ): string {
		$code = '';
		for ( $i = 0; $i < 5 && '' === $code; $i++ ) {
			$candidate = 'HELLO-' . strtoupper( substr( bin2hex( random_bytes( 6 ) ), 0, 8 ) );
			if ( ! wc_get_coupon_id_by_code( $candidate ) ) {
				$code = $candidate;
			}
		}
		if ( '' === $code ) {
			return '';
		}
		$coupon = new \WC_Coupon();
		$coupon->set_code( $code );
		$coupon->set_usage_limit( 1 );
		$coupon->set_usage_limit_per_user( 1 );
		$coupon->set_email_restrictions( array( $email ) );
		$coupon = $this->shape_coupon( $coupon );
		$coupon->save();
		return $code;
	}

	private function bump_rate(): int {
		$ip = \PagaPress\Modules\Recovery\Services::client_ip();
		if ( '' === $ip ) {
			return 0;
		}
		$key   = 'pagapress_promo_rl_' . substr( wp_hash( $ip ), 0, 24 );
		$count = (int) get_transient( $key ) + 1;
		set_transient( $key, $count, 10 * MINUTE_IN_SECONDS );
		return $count;
	}
}
