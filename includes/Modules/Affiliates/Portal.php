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
				$out[ self::ENDPOINT ] = __( 'Affiliate', 'pagapress' );
			}
			$out[ $key ] = $label;
		}
		if ( ! isset( $out[ self::ENDPOINT ] ) ) {
			$out[ self::ENDPOINT ] = __( 'Affiliate', 'pagapress' );
		}
		return $out;
	}

	public function title(): string {
		return __( 'Affiliate', 'pagapress' );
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
			'pending'   => __( 'Thanks for applying! Your affiliate application is being reviewed. We will email you once it is approved.', 'pagapress' ),
			'active'    => __( 'You are an affiliate. Your links, coupons and earnings are in My Account → Affiliate.', 'pagapress' ),
			'rejected'  => __( 'Your affiliate application was not approved.', 'pagapress' ),
			'suspended' => __( 'Your affiliate account is suspended. Please contact us.', 'pagapress' ),
		);
		$html = '<div class="pagapress-aff-status woocommerce-info" role="status">' . esc_html( $messages[ $aff['status'] ] ?? '' ) . '</div>';
		if ( 'active' === $aff['status'] && function_exists( 'wc_get_account_endpoint_url' ) && ! is_account_page() ) {
			$html .= '<p><a class="button" href="' . esc_url( wc_get_account_endpoint_url( self::ENDPOINT ) ) . '">' . esc_html__( 'Open affiliate dashboard', 'pagapress' ) . '</a></p>';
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
				'terms_text'  => (string) $this->s->opt( 'terms_text', '' ),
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
					'loading'      => __( 'Loading your affiliate dashboard…', 'pagapress' ),
					'error'        => __( 'Could not load your affiliate data. Please refresh the page.', 'pagapress' ),
					'yourLink'     => __( 'Your referral link', 'pagapress' ),
					'shortLink'    => __( 'Short link (works without JavaScript, good for email and QR codes)', 'pagapress' ),
					'copy'         => __( 'Copy', 'pagapress' ),
					'copied'       => __( 'Link copied to the clipboard.', 'pagapress' ),
					'generator'    => __( 'Link generator', 'pagapress' ),
					'pageUrl'      => __( 'Any page on this store', 'pagapress' ),
					'campaign'     => __( 'Campaign (optional)', 'pagapress' ),
					'subId'        => __( 'Sub ID (optional)', 'pagapress' ),
					'generate'     => __( 'Create link', 'pagapress' ),
					'generated'    => __( 'Generated link', 'pagapress' ),
					'badUrl'       => __( 'Please enter a link to a page on this store.', 'pagapress' ),
					'coupons'      => __( 'Your coupon codes', 'pagapress' ),
					'noCoupons'    => __( 'No coupon codes yet.', 'pagapress' ),
					'stats'        => __( 'Performance', 'pagapress' ),
					'clicks'       => __( 'Clicks', 'pagapress' ),
					'conversions'  => __( 'Conversions', 'pagapress' ),
					'pending'      => __( 'Pending', 'pagapress' ),
					'approved'     => __( 'Approved (unpaid)', 'pagapress' ),
					'paid'         => __( 'Paid', 'pagapress' ),
					'commissions'  => __( 'Commissions', 'pagapress' ),
					'noCommission' => __( 'No commissions yet.', 'pagapress' ),
					'date'         => __( 'Date', 'pagapress' ),
					'orderAmount'  => __( 'Order amount', 'pagapress' ),
					'commission'   => __( 'Commission', 'pagapress' ),
					'status'       => __( 'Status', 'pagapress' ),
					'payouts'      => __( 'Payout history', 'pagapress' ),
					'noPayouts'    => __( 'No payouts yet.', 'pagapress' ),
					'amount'       => __( 'Amount', 'pagapress' ),
					'method'       => __( 'Method', 'pagapress' ),
					'reference'    => __( 'Reference', 'pagapress' ),
					'payoutEmail'  => __( 'Payout email (PayPal)', 'pagapress' ),
					'save'         => __( 'Save', 'pagapress' ),
					'saved'        => __( 'Payout email saved.', 'pagapress' ),
					'minPayout'    => __( 'Minimum payout:', 'pagapress' ),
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
			$this->errors[] = __( 'Your session expired. Please submit the form again.', 'pagapress' );
			return;
		}
		if ( ! empty( $_POST['pagapress_aff_hp'] ) ) {
			return; // Honeypot: silently ignore bots.
		}
		if ( empty( $_POST['pagapress_aff_terms'] ) ) {
			$this->errors[] = __( 'Please accept the affiliate terms.', 'pagapress' );
		}
		$payout = isset( $_POST['pagapress_aff_payout_email'] ) ? sanitize_email( wp_unslash( $_POST['pagapress_aff_payout_email'] ) ) : '';
		if ( isset( $_POST['pagapress_aff_payout_email'] ) && '' !== trim( (string) wp_unslash( $_POST['pagapress_aff_payout_email'] ) ) && ! is_email( $payout ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$this->errors[] = __( 'Please enter a valid payout email address.', 'pagapress' );
		}
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			if ( ! $this->s->opt( 'allow_guest_signup', true ) ) {
				$this->errors[] = __( 'Please log in to apply.', 'pagapress' );
				return;
			}
			$email = isset( $_POST['pagapress_aff_email'] ) ? sanitize_email( wp_unslash( $_POST['pagapress_aff_email'] ) ) : '';
			if ( ! is_email( $email ) ) {
				$this->errors[] = __( 'Please enter a valid email address.', 'pagapress' );
			} elseif ( email_exists( $email ) ) {
				$this->errors[] = __( 'An account with this email already exists. Please log in first, then apply.', 'pagapress' );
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
			$this->errors[] = __( 'You already applied.', 'pagapress' );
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
			$this->errors[] = __( 'Something went wrong. Please try again.', 'pagapress' );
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
				$this->s->link_coupon( $affiliate_id, strtoupper( (string) $aff['slug'] ), true );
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
						'payout_email' => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'sanitize_email',
						),
					),
				),
			)
		);
	}

	private function no_store( \WP_REST_Response $r ): \WP_REST_Response {
		$r->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0, private' );
		return $r;
	}

	/** Dashboard data for the current user only. Never includes customer PII (no order number, name, email, address). */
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
		$sum    = static function ( array $statuses ) use ( $totals ) {
			$v = 0.0;
			foreach ( $statuses as $st ) {
				$v += (float) ( $totals[ $st ]['amount'] ?? 0 );
			}
			return $v;
		};
		$conv = 0;
		foreach ( $totals as $st => $t ) {
			if ( ! in_array( $st, array( ReferralStatus::VOID, ReferralStatus::REJECTED ), true ) ) {
				$conv += (int) $t['count'];
			}
		}
		$labels      = ReferralStatus::labels();
		$commissions = array();
		foreach ( $repo->list_referrals( array( 'affiliate_id' => (int) $aff['id'] ), 50 ) as $r ) {
			$commissions[] = array(
				'date'         => wc_format_datetime( wc_string_to_datetime( $r['created_at'] . '+00:00' ) ),
				'order_amount' => (float) $r['order_total'],
				'amount'       => (float) $r['amount'],
				'currency'     => (string) $r['currency'],
				'status'       => ReferralStatus::FLAGGED === $r['status'] ? ReferralStatus::PENDING : (string) $r['status'],
				'status_label' => ReferralStatus::FLAGGED === $r['status'] ? $labels[ ReferralStatus::PENDING ] : ( $labels[ $r['status'] ] ?? $r['status'] ),
			);
		}
		$payouts = array();
		foreach ( $repo->payouts_for_affiliate( (int) $aff['id'], 50 ) as $p ) {
			$payouts[] = array(
				'date'      => wc_format_datetime( wc_string_to_datetime( ( $p['paid_at'] ? $p['paid_at'] : $p['created_at'] ) . '+00:00' ) ),
				'amount'    => (float) $p['amount'],
				'currency'  => (string) $p['currency'],
				'method'    => 'store_credit' === $p['method'] ? __( 'Store credit', 'pagapress' ) : ( 'paypal' === $p['method'] ? 'PayPal' : __( 'Manual', 'pagapress' ) ),
				'status'    => (string) $p['status'],
				'reference' => 'store_credit' === $p['method'] && 'paid' === $p['status'] ? (string) $p['provider_ref'] : '',
			);
		}
		$coupons = array();
		foreach ( $this->s->coupons_for( (int) $aff['id'] ) as $c ) {
			$coupons[] = array(
				'code'     => strtoupper( (string) $c['code'] ),
				'discount' => 'percent' === $c['type'] ? wc_format_localized_decimal( $c['amount'] ) . '%' : wp_strip_all_tags( wc_price( $c['amount'] ) ),
			);
		}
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
				'pending'     => $sum( array( ReferralStatus::PENDING, ReferralStatus::FLAGGED ) ),
				'approved'    => $sum( array( ReferralStatus::APPROVED ) ),
				'paid'        => $sum( array( ReferralStatus::PAID ) ),
			),
			'currency'     => array(
				'code'     => $this->s->currency(),
				'symbol'   => html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES ),
				'decimals' => $this->s->decimals(),
				'format'   => get_woocommerce_price_format(),
			),
			'commissions'  => $commissions,
			'payouts'      => $payouts,
			'payout_email' => $this->s->payout_email( $aff ),
			'min_payout'   => (float) $this->s->opt( 'min_payout', 50 ),
		);
		return $this->no_store( new \WP_REST_Response( apply_filters( 'pagapress_affiliates_portal_data', $data, $aff ), 200 ) );
	}

	public function rest_update( \WP_REST_Request $request ) {
		$aff = $this->s->repo()->affiliate_by_user( get_current_user_id() );
		if ( ! $aff ) {
			return new \WP_Error( 'pagapress_aff_none', __( 'You are not an affiliate.', 'pagapress' ), array( 'status' => 404 ) );
		}
		$email = (string) $request->get_param( 'payout_email' );
		if ( ! is_email( $email ) ) {
			return new \WP_Error( 'pagapress_aff_email', __( 'Please enter a valid email address.', 'pagapress' ), array( 'status' => 400 ) );
		}
		$this->s->repo()->update_affiliate( (int) $aff['id'], array( 'payout_email' => $email ) );
		do_action( 'pagapress_affiliates_payout_email_updated', (int) $aff['id'], $email );
		return $this->no_store( new \WP_REST_Response( array( 'payout_email' => $email ), 200 ) );
	}
}
