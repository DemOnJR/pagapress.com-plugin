<?php
/**
 * WordPress personal-data exporter / eraser + suggested privacy policy text.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Recovery;

defined( 'ABSPATH' ) || exit;

final class Privacy {

	const PAGE = 50;

	/** @var Services */
	private $s;

	public function __construct( Services $s ) {
		$this->s = $s;
	}

	public function hooks(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'register_eraser' ) );
	}

	public function admin_hooks(): void {
		add_action( 'admin_init', array( $this, 'policy_text' ) );
	}

	public function register_exporter( array $exporters ): array {
		$exporters['pagapress-recovery'] = array(
			'exporter_friendly_name' => __( 'Paga saved carts', 'paga' ),
			'callback'               => array( $this, 'export' ),
		);
		return $exporters;
	}

	public function register_eraser( array $erasers ): array {
		$erasers['pagapress-recovery'] = array(
			'eraser_friendly_name' => __( 'Paga saved carts', 'paga' ),
			'callback'             => array( $this, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * @param string $email Email.
	 * @param int    $page  1-based page.
	 */
	public function export( $email, $page = 1 ): array {
		$email = strtolower( trim( (string) $email ) );
		$page  = max( 1, (int) $page );
		$repo  = $this->s->repo();
		$data  = array();
		$carts = is_email( $email ) ? $repo->find_by_email( $email, self::PAGE, ( $page - 1 ) * self::PAGE ) : array();
		$labels = Status::labels();
		foreach ( $carts as $cart ) {
			$items = array();
			foreach ( (array) $cart['cart_contents'] as $item ) {
				$items[] = (float) ( $item['quantity'] ?? 1 ) . ' × ' . (string) ( $item['name'] ?? '' );
			}
			$fields = array(
				array( 'name' => __( 'Email', 'paga' ), 'value' => (string) $cart['email'] ),
				array( 'name' => __( 'Phone', 'paga' ), 'value' => (string) $cart['phone'] ),
				array( 'name' => __( 'Name', 'paga' ), 'value' => trim( $cart['first_name'] . ' ' . $cart['last_name'] ) ),
				array( 'name' => __( 'Items', 'paga' ), 'value' => implode( ', ', $items ) ),
				array( 'name' => __( 'Total', 'paga' ), 'value' => (string) $cart['total'] . ' ' . (string) $cart['currency'] ),
				array( 'name' => __( 'Status', 'paga' ), 'value' => (string) ( $labels[ $cart['status'] ] ?? $cart['status'] ) ),
				array( 'name' => __( 'Consent', 'paga' ), 'value' => trim( (string) $cart['consent_source'] . ' ' . (string) $cart['consent_gmt'] ) ),
				array( 'name' => __( 'SMS consent', 'paga' ), 'value' => (string) $cart['sms_consent_gmt'] ),
				array( 'name' => __( 'Language', 'paga' ), 'value' => (string) $cart['locale'] ),
				array( 'name' => __( 'Browser', 'paga' ), 'value' => (string) $cart['user_agent'] ),
				array( 'name' => __( 'Created', 'paga' ), 'value' => (string) $cart['created_gmt'] . ' UTC' ),
			);
			$data[] = array(
				'group_id'    => 'pagapress-carts',
				'group_label' => __( 'Saved carts', 'paga' ),
				'item_id'     => 'pagapress-cart-' . (int) $cart['id'],
				'data'        => $fields,
			);
			foreach ( $repo->messages_for( (int) $cart['id'] ) as $m ) {
				$data[] = array(
					'group_id'    => 'pagapress-cart-messages',
					'group_label' => __( 'Cart reminder messages', 'paga' ),
					'item_id'     => 'pagapress-message-' . (int) $m['id'],
					'data'        => array(
						array( 'name' => __( 'Cart', 'paga' ), 'value' => '#' . (int) $cart['id'] ),
						array( 'name' => __( 'Step', 'paga' ), 'value' => (string) $m['step'] ),
						array( 'name' => __( 'Channel', 'paga' ), 'value' => (string) $m['channel'] ),
						array( 'name' => __( 'Status', 'paga' ), 'value' => (string) $m['status'] ),
						array( 'name' => __( 'Sent', 'paga' ), 'value' => (string) $m['sent_gmt'] ),
						array( 'name' => __( 'Clicked', 'paga' ), 'value' => (string) $m['clicked_gmt'] ),
						array( 'name' => __( 'Coupon', 'paga' ), 'value' => (string) $m['coupon_code'] ),
					),
				);
			}
		}
		if ( 1 === $page && is_email( $email ) ) {
			$outs = $repo->suppressions_for( $email, 'email' );
			foreach ( $this->phones( $carts ) as $phone ) {
				$outs = array_merge( $outs, $repo->suppressions_for( $phone, SmsReplies::TYPE ) );
			}
			foreach ( $outs as $sup ) {
				$data[] = array(
					'group_id'    => 'pagapress-suppressions',
					'group_label' => __( 'Email and text message opt-outs', 'paga' ),
					'item_id'     => 'pagapress-suppression-' . (int) $sup['id'],
					'data'        => array(
						array( 'name' => __( 'Opted out', 'paga' ), 'value' => (string) $sup['created_gmt'] . ' UTC' ),
						array( 'name' => __( 'Reason', 'paga' ), 'value' => (string) $sup['reason'] ),
					),
				);
			}
		}
		return array(
			'data' => $data,
			'done' => count( $carts ) < self::PAGE,
		);
	}

	/**
	 * Erase carts + messages; keep only a keyed hash of the address in the suppression list so an opt-out is still honoured.
	 *
	 * @param string $email Email.
	 * @param int    $page  Page.
	 */
	public function erase( $email, $page = 1 ): array {
		$email   = strtolower( trim( (string) $email ) );
		$repo    = $this->s->repo();
		$removed = false;
		$carts   = is_email( $email ) ? $repo->find_by_email( $email, self::PAGE, 0 ) : array();
		$phones  = array();
		$texted  = $this->phones( $carts );
		foreach ( $carts as $cart ) {
			if ( '' !== (string) $cart['phone'] ) {
				$phones[] = (string) $cart['phone'];
			}
			$repo->delete( (int) $cart['id'] );
			$removed = true;
		}
		if ( is_email( $email ) && $repo->anonymize_suppression( $email, 'email' ) ) {
			$removed = true;
		}
		foreach ( array_unique( $phones ) as $phone ) {
			$repo->anonymize_suppression( $phone, 'phone' );
		}
		foreach ( $texted as $phone ) {
			$repo->anonymize_suppression( $phone, SmsReplies::TYPE );
		}
		$messages = array();
		if ( $repo->suppressions_for( $email, 'email' ) ) {
			$messages[] = __( 'A one-way hash of the email address is kept on the cart reminder opt-out list so the person is never emailed again.', 'paga' );
		}
		return array(
			'items_removed'  => $removed,
			'items_retained' => (bool) $messages,
			'messages'       => $messages,
			'done'           => count( $carts ) < self::PAGE,
		);
	}

	/** The numbers in these carts as they are texted. @return string[] */
	private function phones( array $carts ): array {
		$out = array();
		foreach ( $carts as $cart ) {
			if ( '' !== (string) $cart['phone'] ) {
				$out[] = Channels\SmsChannel::e164( (string) $cart['phone'], (string) $cart['country'] );
			}
		}
		return array_values( array_unique( $out ) );
	}

	public function policy_text(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$days    = (int) $this->s->opt( 'retention_days', 90 );
		$content = '<p class="privacy-policy-tutorial">' . esc_html__( 'Suggested text for your privacy policy (Paga cart recovery). Adjust it to the consent mode and channels you use.', 'paga' ) . '</p>'
			. '<p><strong class="privacy-policy-tutorial">' . esc_html__( 'Suggested text:', 'paga' ) . '</strong> '
			. esc_html__( 'When you add products to your cart and enter your email address (or phone number) at checkout, we save your cart, your contact details, your language and the date of your last activity, so that we can remind you about an unfinished order and restore your cart from a link. We store your IP address only as a non-reversible salted hash, to protect our store against spam.', 'paga' ) . ' '
			/* translators: %d: days */
			. esc_html( sprintf( /* translators: %d: days */ __( 'If you do not complete your order, we may send you up to five reminder emails (and, only if you explicitly agreed, one text message). Every reminder contains a one-click unsubscribe link. Saved carts are deleted automatically after %d days.', 'paga' ), $days ) ) . ' '
			. ( $this->s->opt( 'pay_enabled', false ) ? esc_html__( 'If the payment for an order does not go through, we may send you one email with a link to pay for it.', 'paga' ) . ' ' : '' )
			. esc_html__( 'A link next to the email field lets you tell us not to save your cart. We then delete it and remember your choice in a cookie (pagapress_rc_optout).', 'paga' ) . ' '
			. esc_html__( 'Emails are sent from our own website; no third-party marketing service receives your data unless we configured a webhook integration, which we list below.', 'paga' ) . '</p>';
		wp_add_privacy_policy_content( __( 'Paga — cart recovery', 'paga' ), wp_kses_post( $content ) );
	}
}
