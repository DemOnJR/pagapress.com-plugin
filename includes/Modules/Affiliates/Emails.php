<?php
/**
 * Affiliate notifications through WooCommerce's mailer (WC email template, From name/address, wp_mail).
 *
 * Types: application_received, approved, rejected, commission_approved, payout_sent, admin_application.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Affiliates;

defined( 'ABSPATH' ) || exit;

final class Emails {

	/** @var Services */
	private $s;

	public function __construct( Services $s ) {
		$this->s = $s;
	}

	public function application_received( array $aff ): void {
		$this->to_affiliate(
			'application_received',
			$aff,
			__( 'We received your affiliate application', 'pagapress' ),
			'<p>' . esc_html__( 'Thanks for applying to our affiliate program. We will review your application and email you as soon as it has been approved.', 'pagapress' ) . '</p>'
		);
		if ( $this->s->opt( 'notify_admin', true ) ) {
			$url  = admin_url( 'admin.php?page=pagapress-affiliates&tab=affiliates&status=pending' );
			$body = '<p>' . esc_html(
				sprintf(
					/* translators: 1: name, 2: slug */
					__( 'New affiliate application from %1$s (%2$s).', 'pagapress' ),
					$this->s->affiliate_name( $aff ),
					$aff['slug']
				)
			) . '</p><p><a href="' . esc_url( $url ) . '">' . esc_html__( 'Review applications', 'pagapress' ) . '</a></p>';
			$this->send( 'admin_application', (string) get_option( 'admin_email' ), __( 'New affiliate application', 'pagapress' ), $body, $aff );
		}
	}

	public function approved( array $aff ): void {
		$link    = $this->s->pretty_link( $aff );
		$account = function_exists( 'wc_get_account_endpoint_url' ) ? wc_get_account_endpoint_url( Portal::ENDPOINT ) : home_url( '/' );
		$body    = '<p>' . esc_html__( 'Good news: your affiliate account has been approved.', 'pagapress' ) . '</p>'
			. '<p>' . esc_html__( 'Your referral link:', 'pagapress' ) . ' <a href="' . esc_url( $link ) . '">' . esc_html( $link ) . '</a></p>';
		$coupons = $this->s->coupons_for( (int) $aff['id'] );
		if ( $coupons ) {
			$body .= '<p>' . esc_html__( 'Your coupon code:', 'pagapress' ) . ' <strong>' . esc_html( strtoupper( (string) $coupons[0]['code'] ) ) . '</strong></p>';
		}
		$body .= '<p><a href="' . esc_url( $account ) . '">' . esc_html__( 'Open your affiliate dashboard', 'pagapress' ) . '</a></p>';
		$this->to_affiliate( 'approved', $aff, __( 'Your affiliate account is approved', 'pagapress' ), $body );
	}

	public function rejected( array $aff ): void {
		$this->to_affiliate( 'rejected', $aff, __( 'Your affiliate application', 'pagapress' ), '<p>' . esc_html__( 'Thank you for your interest in our affiliate program. Unfortunately we cannot approve your application at this time.', 'pagapress' ) . '</p>' );
	}

	public function commission_approved( ?array $ref ): void {
		if ( ! $ref ) {
			return;
		}
		$aff = $this->s->repo()->affiliate( (int) $ref['affiliate_id'] );
		if ( ! $aff ) {
			return;
		}
		$body = '<p>' . esc_html(
			sprintf(
				/* translators: %s: amount */
				__( 'A commission of %s has been approved and will be included in your next payout.', 'pagapress' ),
				wp_strip_all_tags( wc_price( (float) $ref['amount'], array( 'currency' => $ref['currency'] ) ) )
			)
		) . '</p>';
		$this->to_affiliate( 'commission_approved', $aff, __( 'Commission approved', 'pagapress' ), $body );
	}

	public function payout_sent( array $payout ): void {
		$aff = $this->s->repo()->affiliate( (int) $payout['affiliate_id'] );
		if ( ! $aff ) {
			return;
		}
		$amount = wp_strip_all_tags( wc_price( (float) $payout['amount'], array( 'currency' => $payout['currency'] ) ) );
		if ( 'store_credit' === $payout['method'] ) {
			$body = '<p>' . esc_html( sprintf( /* translators: %s: amount */ __( 'Your affiliate earnings of %s have been issued as store credit.', 'pagapress' ), $amount ) ) . '</p>'
				. '<p>' . esc_html__( 'Use this coupon code at checkout (signed in with this email address):', 'pagapress' ) . ' <strong>' . esc_html( (string) $payout['provider_ref'] ) . '</strong></p>';
		} else {
			$body = '<p>' . esc_html( sprintf( /* translators: 1: amount, 2: email */ __( 'We have sent your affiliate payout of %1$s to %2$s.', 'pagapress' ), $amount, (string) $payout['email'] ) ) . '</p>';
		}
		$this->to_affiliate( 'payout_sent', $aff, __( 'Your affiliate payout', 'pagapress' ), $body );
	}

	private function to_affiliate( string $type, array $aff, string $subject, string $body ): void {
		$user = get_userdata( (int) $aff['user_id'] );
		if ( $user ) {
			$this->send( $type, (string) $user->user_email, $subject, $body, $aff );
		}
	}

	private function send( string $type, string $to, string $subject, string $body, array $aff ): bool {
		$email = (array) apply_filters(
			'pagapress_affiliates_email',
			array(
				'to'      => $to,
				'subject' => $subject,
				'heading' => $subject,
				'body'    => $body,
				'enabled' => true,
			),
			$type,
			$aff
		);
		if ( empty( $email['enabled'] ) || ! is_email( (string) $email['to'] ) || ! function_exists( 'WC' ) ) {
			return false;
		}
		$mailer = WC()->mailer();
		$html   = $mailer->wrap_message( (string) $email['heading'], (string) $email['body'] );
		return (bool) $mailer->send( (string) $email['to'], wp_strip_all_tags( (string) $email['subject'] ), $html );
	}
}
