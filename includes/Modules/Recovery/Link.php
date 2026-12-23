<?php
/**
 * Recovery link (restore exact cart → checkout) and one-click unsubscribe endpoint.
 *
 *   Recovery:    /?pagapress_rc={token}&s={step}   token random, only its HMAC hash is stored, expires.
 *   Unsubscribe: /?pagapress_unsub={cart_id}.{sig} GET shows a confirm page, POST (RFC 8058 one-click) unsubscribes.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Recovery;

use PagaPress\Context;
use PagaPress\Events;
use PagaPress\Templates;

defined( 'ABSPATH' ) || exit;

final class Link {

	/** @var Services */
	private $s;

	public function __construct( Services $s ) {
		$this->s = $s;
	}

	public function hooks(): void {
		add_action( 'wp_loaded', array( $this, 'maybe_recover' ), 30 );
	}

	/** Unsubscribing works even while the tool is off, and in safe mode (see Module::boot_stats). */
	public function unsubscribe_hooks(): void {
		add_action( 'init', array( $this, 'maybe_unsubscribe' ), 20 );
	}

	public function recovery_url( string $token, int $step ): string {
		$url = add_query_arg(
			array(
				'pagapress_rc' => rawurlencode( $token ),
				's'        => $step,
			),
			home_url( '/' )
		);
		return (string) apply_filters( 'pagapress_recovery_link', $url, $token, $step );
	}

	/** Carts a link can bring back: something in them, not ordered, not blocked. */
	public static function recoverable( array $cart ): bool {
		return ! empty( $cart['cart_contents'] ) && in_array( $cart['status'] ?? '', array( Status::ACTIVE, Status::ABANDONED, Status::LOST, Status::UNSUBSCRIBED ), true );
	}

	/** A fresh link for the owner to copy. It works as long as emailed links do. @return array{url:string,expires:int} */
	public function manual_link( array $cart ): array {
		$expires = Services::now() + max( 1, (int) $this->s->opt( 'token_days', 14 ) ) * DAY_IN_SECONDS;
		return array(
			'url'     => $this->recovery_url( Token::manual( (int) $cart['id'], $expires, (string) $cart['created_gmt'], $this->s->secret() ), 0 ),
			'expires' => $expires,
		);
	}

	public function unsubscribe_url( array $cart ): string {
		$id  = (int) $cart['id'];
		$sig = Token::sign( Token::unsubscribe_payload( $id, (string) $cart['created_gmt'] ), $this->s->secret() );
		return add_query_arg( 'pagapress_unsub', $id . '.' . $sig, home_url( '/' ) );
	}

	// ---------------------------------------------------------------- Recover.

	public function maybe_recover(): void {
		if ( empty( $_GET['pagapress_rc'] ) || is_admin() || wp_doing_ajax() ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		$token = sanitize_text_field( wp_unslash( $_GET['pagapress_rc'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		nocache_headers();
		if ( ! function_exists( 'WC' ) ) {
			return;
		}
		if ( null === WC()->cart && function_exists( 'wc_load_cart' ) ) {
			wc_load_cart();
		}
		if ( ! WC()->cart || ! WC()->session ) {
			return;
		}
		if ( 'test' === $token ) {
			wc_add_notice( __( 'This is a test recovery link: a real email restores the shopper\'s exact cart here.', 'paga' ), 'notice' );
			$this->redirect( wc_get_checkout_url() );
		}
		if ( BotShield::is_bot_ua( Services::user_agent() ) ) {
			// Link scanners / prefetchers (Safe Links, crawlers): no restore, no click recorded.
			$this->redirect( wc_get_cart_url() );
		}
		if ( ! Token::is_well_formed( $token ) ) {
			$this->fail( __( 'This cart link is not valid.', 'paga' ) );
		}

		$repo    = $this->s->repo();
		$manual  = Token::parse_manual( $token );
		$hash    = Token::hash( $token, $this->s->secret() );
		$message = $manual ? null : $repo->find_message_by_token_hash( $hash );
		$cart    = null;
		$expires = 0;
		if ( $manual ) {
			$found = $repo->find( $manual['cart_id'] );
			if ( $found && Token::verify_manual( $token, (string) $found['created_gmt'], $this->s->secret() ) ) {
				$cart    = $found;
				$expires = $manual['expires'];
			}
		} elseif ( $message ) {
			$cart    = $repo->find( (int) $message['cart_id'] );
			$expires = Services::ts( $message['sent_gmt'] ?: $message['created_gmt'] ) + max( 1, (int) $this->s->opt( 'token_days', 14 ) ) * DAY_IN_SECONDS;
		} else {
			$cart    = $repo->find_by_token_hash( $hash );
			$expires = $cart ? Services::ts( $cart['token_expires_gmt'] ) : 0;
		}
		if ( ! $cart || Status::BLOCKED === $cart['status'] ) {
			$this->fail( __( 'This cart link is not valid.', 'paga' ) );
		}
		if ( in_array( $cart['status'], array( Status::CONVERTED, Status::RECOVERED ), true ) ) {
			wc_add_notice( __( 'Good news: you already completed this order. Thank you!', 'paga' ), 'success' );
			$this->redirect( wc_get_page_permalink( 'shop' ) );
		}
		if ( Token::is_expired( $expires, Services::now() ) ) {
			$this->fail( __( 'This cart link has expired. Your items may still be available in the shop.', 'paga' ) );
		}

		$step = $message ? (int) $message['step'] : 0;
		if ( $manual ) {
			// Staff trying the link must not take over the shopper's saved cart, or receive their details.
			$staff = current_user_can( 'manage_woocommerce' );
			$this->restore( $cart, null, ! $staff );
			if ( $staff ) {
				wc_add_notice( __( 'This is the shopper\'s link. You are signed in as shop staff, so the items went into your own cart and nothing changed for the shopper.', 'paga' ), 'notice' );
			}
			// A link copied by hand is not an email: no click is recorded.
			$this->redirect( $this->checkout_target( $cart, 0, 'link' ) );
		}
		$this->restore( $cart, $message );

		// Click tracking.
		if ( ! $message ) {
			$message = $repo->reserve_message( (int) $cart['id'], 0, 'link', Services::gmt() );
			if ( $message ) {
				$repo->update_message( (int) $message['id'], array( 'status' => 'sent', 'sent_gmt' => $message['sent_gmt'] ?: Services::gmt() ) );
			}
		}
		if ( $message && empty( $message['clicked_gmt'] ) ) {
			$repo->update_message(
				(int) $message['id'],
				array(
					'clicked_gmt' => Services::gmt(),
					'status'      => 'clicked',
				)
			);
		}
		Events::track(
			'recovery_click',
			array(
				'object_id' => (int) $cart['id'],
				'step'      => $step,
				'value'     => (float) $cart['total'],
			)
		);
		do_action( 'pagapress_recovery_link_clicked', $cart, $step );

		$this->redirect( $this->checkout_target( $cart, $step, $message && 'sms' === $message['channel'] ? 'sms' : ( $step > 0 ? 'email' : 'link' ) ) );
	}

	private function checkout_target( array $cart, int $step, string $medium ): string {
		$url = add_query_arg(
			array(
				'utm_source'   => 'pagapress',
				'utm_medium'   => $medium,
				'utm_campaign' => 'recovery',
				'utm_content'  => 'step' . $step,
			),
			wc_get_checkout_url()
		);
		return (string) apply_filters( 'pagapress_recovery_redirect_url', $url, $cart, $step );
	}

	/**
	 * Quantity for a restored line. A line already in the cart (a second click on the same link, or the shopper
	 * re-added it) is raised to the saved quantity, never doubled.
	 *
	 * @param float|null $existing Quantity of the same line in the current cart, null when not there.
	 * @param float      $saved    Quantity in the abandoned cart.
	 */
	public static function merged_quantity( ?float $existing, float $saved ): float {
		return null === $existing ? $saved : max( $existing, $saved );
	}

	/**
	 * Restore the exact cart into the current session. Returns names of items that could not be restored.
	 *
	 * @param array      $cart    Hydrated cart.
	 * @param array|null $message Message row clicked (for the coupon + login).
	 * @param bool       $attach  False: only fill this visitor's cart, leave the saved cart and its shopper alone.
	 */
	public function restore( array $cart, ?array $message = null, bool $attach = true ): array {
		$wc_cart = WC()->cart;
		WC()->session->set_customer_session_cookie( true );
		Capture::$suspended = true;
		$skipped            = array();

		try {
			// Merge into the shopper's current cart instead of emptying it: items added since stay.
			foreach ( (array) $cart['cart_contents'] as $item ) {
				$product_id   = (int) ( $item['product_id'] ?? 0 );
				$variation_id = (int) ( $item['variation_id'] ?? 0 );
				$product      = wc_get_product( $variation_id ? $variation_id : $product_id );
				$name         = (string) ( $item['name'] ?? '' );
				if ( ! $product || ! $product->is_purchasable() || ! $product->is_in_stock() || 'publish' !== get_post_status( $product_id ) ) {
					$skipped[] = $name ? $name : '#' . $product_id;
					continue;
				}
				$qty = (float) ( $item['quantity'] ?? 1 );
				if ( $product->managing_stock() && ! $product->backorders_allowed() ) {
					$qty = min( $qty, max( 1, (float) $product->get_stock_quantity() ) );
				}
				$data      = (array) apply_filters( 'pagapress_recovery_restore_item_data', (array) ( $item['data'] ?? array() ), $item, $cart );
				$variation = (array) ( $item['variation'] ?? array() );
				$line      = $wc_cart->find_product_in_cart( $wc_cart->generate_cart_id( $product_id, $variation_id, $variation, $data ) );
				$existing  = $line ? (float) ( $wc_cart->get_cart_item( $line )['quantity'] ?? 0 ) : null;
				$target    = self::merged_quantity( $existing, $qty );
				try {
					if ( null === $existing ) {
						$key = $wc_cart->add_to_cart( $product_id, $qty, $variation_id, $variation, $data );
					} else {
						$key = $line;
						if ( $target !== $existing ) {
							$wc_cart->set_quantity( $line, $target, false );
						}
					}
				} catch ( \Throwable $e ) {
					$key = false;
				}
				if ( ! $key ) {
					$skipped[] = $name ? $name : $product->get_name();
				}
			}

			// Prefill checkout FIRST (session customer only; never touches the saved account):
			// email-restricted recovery coupons are validated against this billing email.
			if ( $attach && WC()->customer ) {
				$c = WC()->customer;
				if ( '' === (string) $c->get_billing_email() && '' !== (string) $cart['email'] ) {
					$c->set_billing_email( (string) $cart['email'] );
				}
				if ( '' === (string) $c->get_billing_first_name() && '' !== (string) $cart['first_name'] ) {
					$c->set_billing_first_name( (string) $cart['first_name'] );
				}
				if ( '' === (string) $c->get_billing_last_name() && '' !== (string) $cart['last_name'] ) {
					$c->set_billing_last_name( (string) $cart['last_name'] );
				}
				if ( '' === (string) $c->get_billing_phone() && '' !== (string) $cart['phone'] ) {
					$c->set_billing_phone( (string) $cart['phone'] );
				}
				$c->save();
			}

			// Coupons: the cart's own, then the recovery coupon of the clicked message (or latest issued).
			$codes = Coupons::own_codes( (array) $cart['coupons'] );
			$rc    = $message && ! empty( $message['coupon_code'] ) ? (string) $message['coupon_code'] : $this->latest_coupon( (int) $cart['id'] );
			if ( '' !== $rc ) {
				$codes[] = $rc;
			}
			foreach ( array_unique( array_filter( $codes ) ) as $code ) {
				if ( ! $wc_cart->has_discount( $code ) && ! $wc_cart->apply_coupon( $code ) && class_exists( '\PagaPress\Modules\Diagnostics\Logger' ) ) {
					\PagaPress\Modules\Diagnostics\Logger::log( 'Recovery link: coupon ' . $code . ' could not be applied for cart #' . (int) $cart['id'], 'warning' );
				}
			}
			$wc_cart->calculate_totals();
		} finally {
			Capture::$suspended = false;
		}

		if ( $skipped ) {
			/* translators: %s: product names */
			wc_add_notice( sprintf( __( 'Some items are no longer available and were not restored: %s', 'paga' ), implode( ', ', array_map( 'wp_strip_all_tags', $skipped ) ) ), 'notice' );
		}

		if ( ! $attach ) {
			Capture::$suspended = true; // Nothing of this request is saved as a cart.
			return $skipped;
		}

		// Point the session at this cart row and pause the clock while the shopper is back.
		$repo = $this->s->repo();
		WC()->session->set( Capture::SESSION_CART, (int) $cart['id'] );
		WC()->session->set( 'pagapress_rc_seen', 1 );
		$update = array(
			'session_key'       => Context::session_key(),
			'last_activity_gmt' => Services::gmt(),
			'next_send_gmt'     => null,
		);
		if ( Status::ABANDONED === $cart['status'] ) {
			$repo->transition( $cart, Status::ACTIVE, $update );
		} else {
			$repo->update( (int) $cart['id'], $update );
		}

		$this->maybe_login( $cart, $message );
		do_action( 'pagapress_recovery_cart_restored', $cart, $skipped );
		return $skipped;
	}

	/** Optional passwordless login: only the cart's own customer account, never staff, first click of a message only. */
	private function maybe_login( array $cart, ?array $message ): void {
		if ( ! $this->s->opt( 'passwordless_login', false ) || is_user_logged_in() || ! $message || (int) $cart['user_id'] <= 0 ) {
			return;
		}
		$used = (array) ( $cart['meta']['login_used'] ?? array() );
		if ( in_array( (int) $message['id'], array_map( 'intval', $used ), true ) || ! empty( $message['clicked_gmt'] ) ) {
			return;
		}
		$user = get_userdata( (int) $cart['user_id'] );
		if ( ! $user || user_can( $user, 'edit_posts' ) || user_can( $user, 'manage_woocommerce' ) || strtolower( $user->user_email ) !== strtolower( (string) $cart['email'] ) ) {
			return;
		}
		if ( ! apply_filters( 'pagapress_recovery_allow_login', true, $user, $cart ) ) {
			return;
		}
		$used[] = (int) $message['id'];
		$this->s->repo()->update( (int) $cart['id'], array( 'meta' => array_merge( (array) $cart['meta'], array( 'login_used' => $used ) ) ) );
		wp_set_current_user( $user->ID );
		wp_set_auth_cookie( $user->ID, false, is_ssl() );
		do_action( 'wp_login', $user->user_login, $user ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.
	}

	private function latest_coupon( int $cart_id ): string {
		foreach ( array_reverse( $this->s->repo()->messages_for( $cart_id ) ) as $m ) {
			if ( ! empty( $m['coupon_code'] ) ) {
				return (string) $m['coupon_code'];
			}
		}
		return '';
	}

	private function fail( string $message ): void {
		wc_add_notice( $message, 'notice' );
		$this->redirect( wc_get_cart_url() );
	}

	private function redirect( string $url ): void {
		wp_safe_redirect( $url ? $url : home_url( '/' ) );
		exit;
	}

	// ------------------------------------------------------------ Unsubscribe.

	public function maybe_unsubscribe(): void {
		if ( empty( $_REQUEST['pagapress_unsub'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		$raw     = sanitize_text_field( wp_unslash( $_REQUEST['pagapress_unsub'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$is_post = isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) );
		$one_click = $is_post && isset( $_POST['List-Unsubscribe'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- RFC 8058, authenticated by the signed URL.
		nocache_headers();

		$cart  = null;
		$valid = false;
		if ( 'test' !== $raw && preg_match( '/^(\d+)\.([a-f0-9]{16,64})$/', $raw, $m ) ) {
			$cart  = $this->s->repo()->find( (int) $m[1] );
			$valid = $cart && Token::verify_signature( Token::unsubscribe_payload( (int) $cart['id'], (string) $cart['created_gmt'] ), $m[2], $this->s->secret() );
		}

		if ( $is_post && $valid ) {
			$this->unsubscribe( $cart, $one_click ? 'one_click' : 'link' );
		}
		if ( $one_click ) {
			status_header( $valid ? 200 : 400 );
			header( 'Content-Type: text/plain; charset=utf-8' );
			echo $valid ? 'unsubscribed' : 'invalid'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			exit;
		}

		$state = 'test' === $raw ? 'test' : ( ! $valid ? 'invalid' : ( $is_post ? 'done' : 'confirm' ) );
		status_header( 'invalid' === $state ? 400 : 200 );
		Templates::render(
			'recovery/unsubscribe',
			array(
				'state'      => $state,
				'action_url' => add_query_arg( 'pagapress_unsub', rawurlencode( $raw ), home_url( '/' ) ),
				'email'      => $cart ? self::mask( (string) $cart['email'] ) : '',
				'store_name' => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
				'home_url'   => home_url( '/' ),
			)
		);
		exit;
	}

	/** Suppress the contact on all channels and stop every open cart of it. */
	public function unsubscribe( array $cart, string $reason ): void {
		$repo = $this->s->repo();
		if ( '' !== (string) $cart['email'] ) {
			$repo->suppress( (string) $cart['email'], 'email', $reason );
		}
		if ( '' !== (string) $cart['phone'] ) {
			$repo->suppress( (string) $cart['phone'], 'phone', $reason );
		}
		$repo->unsubscribe_contact( (string) $cart['email'], (string) $cart['phone'] );
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'skipped', error = 'unsubscribed' WHERE cart_id = %d AND status = 'scheduled'", $repo->messages_table(), (int) $cart['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table pagapress_cart_messages; write path.
		do_action( 'pagapress_recovery_unsubscribed', $cart, $reason );
	}

	public static function mask( string $email ): string {
		$at = strpos( $email, '@' );
		if ( false === $at ) {
			return '';
		}
		return substr( $email, 0, 1 ) . str_repeat( '*', max( 2, $at - 1 ) ) . substr( $email, $at );
	}
}
