<?php
/**
 * Affiliate side: registration ([pagapress_affiliate_register] + My Account → Affiliate), and the dashboard rendered
 * client-side from the uncached REST endpoint pagapress/v1/affiliate/me (scoped to the current user, no customer PII).
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Affiliates;

use PagaPress\Templates;

defined( 'ABSPATH' ) || exit;

final class Portal {

	const ENDPOINT = 'affiliate';

	/** @var Services */
	private $s;

	/** @var string[] Registration errors of this request. */
	private $errors = array();

	/** @var bool */
	private $submitted = false;

	public function __construct( Services $s ) {
		$this->s = $s;
	}

	public function hooks(): void {
		add_shortcode( 'pagapress_affiliate_register', array( $this, 'shortcode' ) );
		add_filter( 'woocommerce_get_query_vars', array( $this, 'query_vars' ) );
		add_filter( 'woocommerce_account_menu_items', array( $this, 'menu_item' ), 20 );
		add_action( 'woocommerce_account_' . self::ENDPOINT . '_endpoint', array( $this, 'render_account' ) );
		add_filter( 'woocommerce_endpoint_' . self::ENDPOINT . '_title', array( $this, 'title' ) );
		add_action( 'template_redirect', array( $this, 'handle_register' ), 5 );
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	public function query_vars( array $vars ): array {
		$vars[ self::ENDPOINT ] = self::ENDPOINT;
		return $vars;
	}

	public function menu_item( array $items ): array {
		$out = array();
		foreach ( $items as $key => $label ) {
			if ( 'customer-logout' === $key ) {
				$out[ self::ENDPOINT ] = __( 'Affiliate', 'paga' );
			}
			$out[ $key ] = $label;
		}
		if ( ! isset( $out[ self::ENDPOINT ] ) ) {
			$out[ self::ENDPOINT ] = __( 'Affiliate', 'paga' );
		}
		return $out;
	}

	public function title(): string {
		return __( 'Affiliate', 'paga' );
	}

	private static function no_cache(): void {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Shared page-cache convention honoured by WP Super Cache, W3TC, WP Rocket, LiteSpeed; the name must stay as is.
		}
		if ( ! headers_sent() ) {
			nocache_headers();
		}
	}

	// ---- Rendering ------------------------------------------------------------------------------------------

	public function shortcode(): string {
		self::no_cache();
		$aff = $this->s->repo()->affiliate_by_user( get_current_user_id() );
		if ( $aff ) {
			return $this->status_html( $aff );
		}
		return $this->form_html();
	}

	public function render_account(): void {
		self::no_cache();
		$aff = $this->s->repo()->affiliate_by_user( get_current_user_id() );
		if ( ! $aff ) {
			echo $this->form_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- template escapes.
			return;
		}
		if ( 'active' !== $aff['status'] ) {
			echo $this->status_html( $aff ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			return;
		}
		$this->enqueue_portal();
		Templates::render( 'affiliates/dashboard', array( 'affiliate' => $aff ) );
	}

	private function status_html( array $aff ): string {
		$messages = array(
			'pending'   => __( 'Thanks for applying! Your affiliate application is being reviewed. We will email you once it is approved.', 'paga' ),
			'active'    => __( 'You are an affiliate. Your links, coupons and earnings are in My Account → Affiliate.', 'paga' ),
			'rejected'  => __( 'Your affiliate application was not approved.', 'paga' ),
			'suspended' => __( 'Your affiliate account is suspended. Please contact us.', 'paga' ),
		);
		$html = '<div class="pagapress-aff-status woocommerce-info" role="status">' . esc_html( $messages[ $aff['status'] ] ?? '' ) . '</div>';
		if ( 'active' === $aff['status'] && function_exists( 'wc_get_account_endpoint_url' ) && ! is_account_page() ) {
			$html .= '<p><a class="button" href="' . esc_url( wc_get_account_endpoint_url( self::ENDPOINT ) ) . '">' . esc_html__( 'Open affiliate dashboard', 'paga' ) . '</a></p>';
		}
		return $html;
	}

	private function form_html(): string {
		wp_enqueue_style( 'pagapress-aff-portal', \PagaPress\Assets::url( 'css/affiliates/portal.css' ), array(), \PagaPress\Assets::version( 'css/affiliates/portal.css' ) );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- values re-displayed after a failed, nonce-checked submit.
		$values = array(
			'email'        => isset( $_POST['pagapress_aff_email'] ) ? sanitize_email( wp_unslash( $_POST['pagapress_aff_email'] ) ) : '',
			'first_name'   => isset( $_POST['pagapress_aff_first_name'] ) ? sanitize_text_field( wp_unslash( $_POST['pagapress_aff_first_name'] ) ) : '',
			'payout_email' => isset( $_POST['pagapress_aff_payout_email'] ) ? sanitize_email( wp_unslash( $_POST['pagapress_aff_payout_email'] ) ) : '',
			'website'      => isset( $_POST['pagapress_aff_website'] ) ? esc_url_raw( wp_unslash( $_POST['pagapress_aff_website'] ) ) : '',
			'promotion'    => isset( $_POST['pagapress_aff_promotion'] ) ? sanitize_textarea_field( wp_unslash( $_POST['pagapress_aff_promotion'] ) ) : '',
		);
		// phpcs:enable
		return Templates::render(
			'affiliates/register',
			array(
				'logged_in'   => is_user_logged_in(),
				'allow_guest' => (bool) $this->s->opt( 'allow_guest_signup', true ),
				'login_url'   => function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'myaccount' ) : wp_login_url(),
				'terms_text'  => \PagaPress\Settings::text( 'affiliates', 'terms_text' ),
				'terms_url'   => (string) $this->s->opt( 'terms_url', '' ),
				'errors'      => $this->errors,
				'values'      => $values,
			),
			false
		);
	}

	private function enqueue_portal(): void {
		wp_enqueue_style( 'pagapress-aff-portal', \PagaPress\Assets::url( 'css/affiliates/portal.css' ), array(), \PagaPress\Assets::version( 'css/affiliates/portal.css' ) );
		wp_enqueue_script( 'pagapress-aff-portal', \PagaPress\Assets::url( 'js/affiliates/portal.js' ), array(), \PagaPress\Assets::version( 'js/affiliates/portal.js' ), array( 'in_footer' => true ) );
		wp_localize_script(
			'pagapress-aff-portal',
			'pagapressAffPortal',
			array(
				'rest'  => esc_url_raw( rest_url( 'pagapress/v1/affiliate/me' ) ),
				'nonce' => wp_create_nonce( 'wp_rest' ),
				'i18n'  => array(
					'error'          => __( 'Could not load your affiliate data. Please refresh the page.', 'paga' ),
					'failed'         => __( 'That did not work. Please try again.', 'paga' ),
					'yourLinks'      => __( 'Your links', 'paga' ),
					'gettingPaid'    => __( 'Getting paid', 'paga' ),
					'yourLink'       => __( 'Your referral link', 'paga' ),
					'shortLink'      => __( 'Short link (good for emails, social posts and QR codes)', 'paga' ),
					'copy'           => __( 'Copy', 'paga' ),
					'copied'         => __( 'Link copied.', 'paga' ),
					'generator'      => __( 'Link to another page', 'paga' ),
					'pageUrl'        => __( 'Address of any page on this store', 'paga' ),
					'campaign'       => __( 'Campaign name (optional)', 'paga' ),
					'subId'          => __( 'Your own tag (optional)', 'paga' ),
					'generate'       => __( 'Create link', 'paga' ),
					'generated'      => __( 'Your new link', 'paga' ),
					'badUrl'         => __( 'Please enter the address of a page on this store.', 'paga' ),
					'coupons'        => __( 'Your coupon codes', 'paga' ),
					'noCoupons'      => __( 'No coupon codes yet.', 'paga' ),
					'stats'          => __( 'How you are doing', 'paga' ),
					'clicks'         => __( 'Visits', 'paga' ),
					'conversions'    => __( 'Orders', 'paga' ),
					'pending'        => __( 'Waiting', 'paga' ),
					'approved'       => __( 'Ready to be paid', 'paga' ),
					'beingPaid'      => __( 'On its way', 'paga' ),
					'paid'           => __( 'Paid', 'paga' ),
					'commissions'    => __( 'Your commissions', 'paga' ),
					'noCommission'   => __( 'No commissions yet.', 'paga' ),
					'order'          => __( 'Order', 'paga' ),
					'date'           => __( 'Date', 'paga' ),
					'orderAmount'    => __( 'Order total', 'paga' ),
					'commission'     => __( 'Commission', 'paga' ),
					'status'         => __( 'Status', 'paga' ),
					'payouts'        => __( 'Payments to you', 'paga' ),
					'noPayouts'      => __( 'No payments yet.', 'paga' ),
					'amount'         => __( 'Amount', 'paga' ),
					'method'         => __( 'Method', 'paga' ),
					'reference'      => __( 'Coupon code', 'paga' ),
					'what'           => __( 'What', 'paga' ),
					'changes'        => __( 'Other changes to your balance', 'paga' ),
					'howToPay'       => __( 'How should we pay you?', 'paga' ),
					'howToPayHelp'   => __( 'For example your bank account or PayPal address. Only the shop sees it.', 'paga' ),
					'payoutEmail'    => __( 'PayPal email', 'paga' ),
					'save'           => __( 'Save', 'paga' ),
					'saved'          => __( 'Saved.', 'paga' ),
					'minPayout'      => __( 'We pay once you have at least:', 'paga' ),
				),
			)
		);
	}

	// ---- Registration ---------------------------------------------------------------------------------------

	public function handle_register(): void {
		if ( empty( $_POST['pagapress_aff_register'] ) || $this->submitted ) {
			return;
		}
		$this->submitted = true;
		self::no_cache();
		$nonce = isset( $_POST['pagapress_aff_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['pagapress_aff_nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'pagapress_aff_register' ) ) {
			$this->errors[] = __( 'Your session expired. Please submit the form again.', 'paga' );
			return;
		}
		if ( ! empty( $_POST['pagapress_aff_hp'] ) ) {
			return; // Honeypot: silently ignore bots.
		}
		if ( empty( $_POST['pagapress_aff_terms'] ) ) {
			$this->errors[] = __( 'Please accept the affiliate terms.', 'paga' );
		}
		$payout = isset( $_POST['pagapress_aff_payout_email'] ) ? sanitize_email( wp_unslash( $_POST['pagapress_aff_payout_email'] ) ) : '';
		if ( isset( $_POST['pagapress_aff_payout_email'] ) && '' !== trim( (string) wp_unslash( $_POST['pagapress_aff_payout_email'] ) ) && ! is_email( $payout ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$this->errors[] = __( 'Please enter a valid PayPal email address.', 'paga' );
		}
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			if ( ! $this->s->opt( 'allow_guest_signup', true ) ) {
				$this->errors[] = __( 'Please log in to apply.', 'paga' );
				return;
			}
			$email = isset( $_POST['pagapress_aff_email'] ) ? sanitize_email( wp_unslash( $_POST['pagapress_aff_email'] ) ) : '';
			if ( ! is_email( $email ) ) {
				$this->errors[] = __( 'Please enter a valid email address.', 'paga' );
			} elseif ( email_exists( $email ) ) {
				$this->errors[] = __( 'An account with this email already exists. Please log in first, then apply.', 'paga' );
			}
			if ( $this->errors ) {
				return;
			}
			$first   = isset( $_POST['pagapress_aff_first_name'] ) ? sanitize_text_field( wp_unslash( $_POST['pagapress_aff_first_name'] ) ) : '';
			$created = wc_create_new_customer( $email, '', '', array( 'first_name' => $first ) );
			if ( is_wp_error( $created ) ) {
				$this->errors[] = $created->get_error_message();
				return;
			}
			$user_id = (int) $created;
			wc_set_customer_auth_cookie( $user_id );
		}
		if ( $this->errors ) {
			return;
		}
		if ( $this->s->repo()->affiliate_by_user( $user_id ) ) {
			$this->errors[] = __( 'You already applied.', 'paga' );
			return;
		}
		$user = get_userdata( $user_id );
		$id   = $this->s->repo()->insert_affiliate(
			array(
				'user_id'           => $user_id,
				'slug'              => $this->s->repo()->unique_slug( $user ? (string) $user->user_nicename : 'aff' ),
				'status'            => 'pending',
				'payout_email'      => $payout,
				'website'           => isset( $_POST['pagapress_aff_website'] ) ? substr( esc_url_raw( wp_unslash( $_POST['pagapress_aff_website'] ) ), 0, 255 ) : '',
				'promotion'         => isset( $_POST['pagapress_aff_promotion'] ) ? substr( sanitize_textarea_field( wp_unslash( $_POST['pagapress_aff_promotion'] ) ), 0, 2000 ) : '',
				'terms_version'     => substr( (string) $this->s->opt( 'terms_version', '1' ), 0, 20 ),
				'terms_accepted_at' => Repository::now(),
			)
		);
		if ( ! $id ) {
			$this->errors[] = __( 'Something went wrong. Please try again.', 'paga' );
			return;
		}
		$aff = $this->s->repo()->affiliate( $id );
		do_action( 'pagapress_affiliates_affiliate_registered', $id, $aff );
		if ( $this->s->opt( 'auto_approve', false ) ) {
			$this->change_status( $id, 'active' );
		} else {
			$this->s->emails()->application_received( $aff );
		}
		$target = function_exists( 'wc_get_account_endpoint_url' ) ? wc_get_account_endpoint_url( self::ENDPOINT ) : home_url( '/' );
		wp_safe_redirect( $target );
		exit;
	}

	/**
	 * Affiliate lifecycle change (admin approve/reject/suspend, auto-approval). Sends the matching email.
	 */
	public function change_status( int $affiliate_id, string $status ): bool {
		$aff = $this->s->repo()->affiliate( $affiliate_id );
		if ( ! $aff || ! in_array( $status, array( 'pending', 'active', 'suspended', 'rejected' ), true ) || $aff['status'] === $status ) {
			return false;
		}
		$this->s->repo()->update_affiliate( $affiliate_id, array( 'status' => $status ) );
		$aff['status'] = $status;
		if ( 'active' === $status ) {
			if ( $this->s->opt( 'auto_coupon', false ) && ! $this->s->coupons_for( $affiliate_id ) ) {
				$this->s->create_auto_coupon( $affiliate_id, (string) $aff['slug'] );
			}
			$this->s->emails()->approved( $aff );
		} elseif ( 'rejected' === $status ) {
			$this->s->emails()->rejected( $aff );
		}
		do_action( 'pagapress_affiliates_affiliate_status_changed', $affiliate_id, $status, $aff );
		return true;
	}

	// ---- REST -----------------------------------------------------------------------------------------------

	public function routes(): void {
		register_rest_route(
			'pagapress/v1',
			'/affiliate/me',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'rest_me' ),
					'permission_callback' => 'is_user_logged_in',
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'rest_update' ),
					'permission_callback' => 'is_user_logged_in',
					'args'                => array(
						'payout_email'    => array(
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_email',
						),
						'payment_details' => array( 'type' => 'string' ),
					),
				),
			)
		);
	}

	private function no_store( \WP_REST_Response $r ): \WP_REST_Response {
		$r->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0, private' );
		return $r;
	}

	/** Dashboard data for the current user only. Never includes customer PII (no name, email or address). */
	public function rest_me( \WP_REST_Request $request ) {
		$aff = $this->s->repo()->affiliate_by_user( get_current_user_id() );
		if ( ! $aff ) {
			return $this->no_store( new \WP_REST_Response( array( 'status' => 'none' ), 404 ) );
		}
		if ( 'active' !== $aff['status'] ) {
			return $this->no_store( new \WP_REST_Response( array( 'status' => $aff['status'] ), 200 ) );
		}
		$repo   = $this->s->repo();
		$totals = $repo->totals_by_status( (int) $aff['id'] );
		$home   = $this->s->currency();
		$conv   = 0;
		foreach ( $totals as $t ) {
			if ( ! in_array( $t['status'], array( ReferralStatus::VOID, ReferralStatus::REJECTED ), true ) ) {
				$conv += (int) $t['n'];
			}
		}
		$commissions = array();
		foreach ( $repo->list_referrals( array( 'affiliate_id' => (int) $aff['id'] ), 50 ) as $r ) {
			$commissions[] = $this->commission_row( $r );
		}
		$changes = array();
		foreach ( $repo->adjustments_for_affiliate( (int) $aff['id'], 100 ) as $a ) {
			// The shop's note can be private, so only the kind, date and amount are shown.
			if ( in_array( $a['type'], array( 'bonus', 'manual' ), true ) ) {
				$changes[] = array(
					'date'        => self::local_date( $a['created_at'] ),
					'what'        => Explain::adjustment_label( (string) $a['type'] ),
					'amount_text' => self::price( (float) $a['amount'], (string) $a['currency'] ),
				);
			}
		}
		$payouts = array();
		foreach ( $repo->payouts_for_affiliate( (int) $aff['id'], 50 ) as $p ) {
			$states    = array(
				'queued' => __( 'On its way', 'paga' ),
				'sent'   => __( 'On its way', 'paga' ),
				'paid'   => __( 'Paid', 'paga' ),
				'failed' => __( 'Did not go through', 'paga' ),
			);
			$payouts[] = array(
				'date'        => self::local_date( $p['paid_at'] ? $p['paid_at'] : $p['created_at'] ),
				'amount'      => (float) $p['amount'],
				'amount_text' => self::price( (float) $p['amount'], (string) $p['currency'] ),
				'currency'    => (string) $p['currency'],
				'method'      => 'store_credit' === $p['method'] ? __( 'Store credit', 'paga' ) : ( 'paypal' === $p['method'] ? 'PayPal' : __( 'Sent by the shop', 'paga' ) ),
				'status'      => (string) $p['status'],
				'state'       => $states[ $p['status'] ] ?? (string) $p['status'],
				'reference'   => 'store_credit' === $p['method'] && 'paid' === $p['status'] ? (string) $p['provider_ref'] : '',
			);
		}
		$coupons = array();
		foreach ( $this->s->coupons_for( (int) $aff['id'] ) as $c ) {
			$coupons[] = array(
				'code'     => strtoupper( (string) $c['code'] ),
				'discount' => 'percent' === $c['type'] ? wc_format_localized_decimal( $c['amount'] ) . '%' : wp_strip_all_tags( wc_price( $c['amount'] ) ),
			);
		}
		// The same sums as the shop's payout page: after refunds, corrections and what is already on its way.
		$balance = $this->s->payouts()->balance( (int) $aff['id'] );
		$sent    = $repo->payout_totals( (int) $aff['id'] );
		$money   = array(
			'pending'    => PayoutMath::sums( $totals, array( ReferralStatus::PENDING, ReferralStatus::FLAGGED ), $home ),
			'approved'   => array_map( static function ( $b ) { return max( 0.0, $b ); }, $balance ),
			'being_paid' => PayoutMath::sums( $sent, array( 'queued', 'sent' ), $home ),
			'paid'       => PayoutMath::sums( $sent, array( 'paid' ), $home ),
		);
		$texts   = array_map( array( __CLASS__, 'prices' ), $money );
		$money   = array_map( static function ( $sums ) use ( $home ) { return $sums[ $home ]; }, $money );
		$owed    = array_filter( $balance, static function ( $b ) { return $b < 0; } );
		/* translators: %s: amount of money */
		$texts['owed'] = $owed ? sprintf( __( '%s was taken back after you were paid. It comes off your next commissions.', 'paga' ), self::prices( array_map( 'abs', $owed ) ) ) : '';

		$data = array(
			'status'       => 'active',
			'slug'         => (string) $aff['slug'],
			'param'        => $this->s->param(),
			'home'         => home_url( '/' ),
			'link'         => $this->s->link_for( $aff ),
			'pretty'       => $this->s->pretty_link( $aff ),
			'coupons'      => $coupons,
			'stats'        => array(
				'clicks'      => $repo->clicks( (int) $aff['id'] ),
				'conversions' => $conv,
			) + $money,
			'currency'     => array(
				'code'     => $this->s->currency(),
				'symbol'   => html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES ),
				'decimals' => $this->s->decimals(),
				'format'   => get_woocommerce_price_format(),
			),
			'commissions'  => $commissions,
			'payouts'      => $payouts,
			'changes'      => $changes,
			'payout_email' => $this->s->payout_email( $aff ),
			'payment_details' => $this->s->payment_details( (int) $aff['user_id'] )['text'],
			'min_payout'   => (float) $this->s->opt( 'min_payout', 50 ),
			'min_payout_text' => self::price( (float) $this->s->opt( 'min_payout', 50 ) ),
			'stats_text'   => $texts,
		);
		return $this->no_store( new \WP_REST_Response( apply_filters( 'pagapress_affiliates_portal_data', $data, $aff ), 200 ) );
	}

	public function rest_update( \WP_REST_Request $request ) {
		$aff = $this->s->repo()->affiliate_by_user( get_current_user_id() );
		if ( ! $aff ) {
			return new \WP_Error( 'pagapress_aff_none', __( 'You are not an affiliate.', 'paga' ), array( 'status' => 404 ) );
		}
		$out = array();
		if ( $request->has_param( 'payout_email' ) ) {
			$email = (string) $request->get_param( 'payout_email' );
			if ( ! is_email( $email ) ) {
				return new \WP_Error( 'pagapress_aff_email', __( 'Please enter a valid email address.', 'paga' ), array( 'status' => 400 ) );
			}
			$this->s->repo()->update_affiliate( (int) $aff['id'], array( 'payout_email' => $email ) );
			do_action( 'pagapress_affiliates_payout_email_updated', (int) $aff['id'], $email );
			$out['payout_email'] = $email;
		}
		if ( $request->has_param( 'payment_details' ) ) {
			if ( $this->s->save_payment_details( (int) $aff['user_id'], $request->get_param( 'payment_details' ) ) ) {
				// Without the text: it must not travel into logs or emails.
				do_action( 'pagapress_affiliates_payment_details_updated', (int) $aff['id'] );
			}
			$out['payment_details'] = $this->s->payment_details( (int) $aff['user_id'] )['text'];
		}
		return $this->no_store( new \WP_REST_Response( $out, 200 ) );
	}

	/** One commission as its affiliate sees it: the same figures as the shop, and nothing about the customer. */
	private function commission_row( array $r ): array {
		$order    = wc_get_order( (int) $r['order_id'] );
		$currency = (string) $r['currency'];
		$back     = Explain::taken_back( $this->s->repo()->adjustments_for( (int) $r['id'] ), $order ? $order->get_status() : '' );
		$note     = '';
		if ( $back['amount'] > 0 ) {
			/* translators: 1: amount of money, 2: why, for example "part of the order was refunded" */
			$note = sprintf( __( '%1$s taken back: %2$s.', 'paga' ), self::price( $back['amount'], $currency ), $back['why'] );
			if ( $back['next'] >= $back['amount'] ) {
				$note .= ' ' . __( 'It comes out of your next payment.', 'paga' );
			} elseif ( $back['next'] > 0 ) {
				/* translators: %s: amount of money */
				$note .= ' ' . sprintf( __( '%s of it comes out of your next payment.', 'paga' ), self::price( $back['next'], $currency ) );
			}
		}
		$status = ReferralStatus::FLAGGED === $r['status'] ? ReferralStatus::PENDING : (string) $r['status'];
		$state  = Explain::state_text( $status, (int) $r['payout_id'] );
		return array(
			'order'             => $order ? (string) $order->get_order_number() : (string) (int) $r['order_id'],
			'date'              => self::local_date( $r['created_at'] ),
			'order_amount'      => (float) $r['order_total'],
			'amount'            => (float) $r['amount'],
			'currency'          => $currency,
			'order_amount_text' => self::price( (float) $r['order_total'], $currency ),
			'amount_text'       => self::price( (float) $r['amount'], $currency ),
			'status'            => $status,
			'status_label'      => $state,
			'taken_back'        => $back['amount'],
			'note'              => $note,
		);
	}

	private static function local_date( string $gmt ): string {
		return wc_format_datetime( wc_string_to_datetime( $gmt . '+00:00' ) );
	}

	/** Money as the shop writes it, as plain text for the dashboard script. */
	/** Amounts in several currencies, one after the other. @param array<string,float> $sums Currency => amount. */
	private static function prices( array $sums ): string {
		$some = array_filter( $sums );
		$out  = array();
		foreach ( $some ? $some : array_slice( $sums, 0, 1, true ) as $currency => $amount ) {
			$out[] = self::price( (float) $amount, (string) $currency );
		}
		return implode( ' + ', $out );
	}

	private static function price( float $amount, string $currency = '' ): string {
		return html_entity_decode( wp_strip_all_tags( wc_price( $amount, $currency ? array( 'currency' => $currency ) : array() ) ), ENT_QUOTES, 'UTF-8' );
	}
}
