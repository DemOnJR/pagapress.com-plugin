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
			'exporter_friendly_name' => __( 'PagaPress saved carts', 'pagapress' ),
			'callback'               => array( $this, 'export' ),
		);
		return $exporters;
	}

	public function register_eraser( array $erasers ): array {
		$erasers['pagapress-recovery'] = array(
			'eraser_friendly_name' => __( 'PagaPress saved carts', 'pagapress' ),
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
				array( 'name' => __( 'Email', 'pagapress' ), 'value' => (string) $cart['email'] ),
				array( 'name' => __( 'Phone', 'pagapress' ), 'value' => (string) $cart['phone'] ),
				array( 'name' => __( 'Name', 'pagapress' ), 'value' => trim( $cart['first_name'] . ' ' . $cart['last_name'] ) ),
				array( 'name' => __( 'Items', 'pagapress' ), 'value' => implode( ', ', $items ) ),
				array( 'name' => __( 'Total', 'pagapress' ), 'value' => (string) $cart['total'] . ' ' . (string) $cart['currency'] ),
				array( 'name' => __( 'Status', 'pagapress' ), 'value' => (string) ( $labels[ $cart['status'] ] ?? $cart['status'] ) ),
				array( 'name' => __( 'Consent', 'pagapress' ), 'value' => trim( (string) $cart['consent_source'] . ' ' . (string) $cart['consent_gmt'] ) ),
				array( 'name' => __( 'SMS consent', 'pagapress' ), 'value' => (string) $cart['sms_consent_gmt'] ),
				array( 'name' => __( 'Language', 'pagapress' ), 'value' => (string) $cart['locale'] ),
				array( 'name' => __( 'Browser', 'pagapress' ), 'value' => (string) $cart['user_agent'] ),
				array( 'name' => __( 'Created', 'pagapress' ), 'value' => (string) $cart['created_gmt'] . ' UTC' ),
			);
			$data[] = array(
				'group_id'    => 'pagapress-carts',
				'group_label' => __( 'Saved carts', 'pagapress' ),
				'item_id'     => 'pagapress-cart-' . (int) $cart['id'],
				'data'        => $fields,
			);
			foreach ( $repo->messages_for( (int) $cart['id'] ) as $m ) {
				$data[] = array(
					'group_id'    => 'pagapress-cart-messages',
					'group_label' => __( 'Cart reminder messages', 'pagapress' ),
					'item_id'     => 'pagapress-message-' . (int) $m['id'],
					'data'        => array(
						array( 'name' => __( 'Cart', 'pagapress' ), 'value' => '#' . (int) $cart['id'] ),
						array( 'name' => __( 'Step', 'pagapress' ), 'value' => (string) $m['step'] ),
						array( 'name' => __( 'Channel', 'pagapress' ), 'value' => (string) $m['channel'] ),
						array( 'name' => __( 'Status', 'pagapress' ), 'value' => (string) $m['status'] ),
						array( 'name' => __( 'Sent', 'pagapress' ), 'value' => (string) $m['sent_gmt'] ),
						array( 'name' => __( 'Clicked', 'pagapress' ), 'value' => (string) $m['clicked_gmt'] ),
						array( 'name' => __( 'Coupon', 'pagapress' ), 'value' => (string) $m['coupon_code'] ),
					),
				);
			}
		}
		if ( 1 === $page && is_email( $email ) ) {
			foreach ( $repo->suppressions_for( $email, 'email' ) as $sup ) {
				$data[] = array(
					'group_id'    => 'pagapress-suppressions',
					'group_label' => __( 'Email opt-outs', 'pagapress' ),
					'item_id'     => 'pagapress-suppression-' . (int) $sup['id'],
					'data'        => array(
						array( 'name' => __( 'Opted out', 'pagapress' ), 'value' => (string) $sup['created_gmt'] . ' UTC' ),
						array( 'name' => __( 'Reason', 'pagapress' ), 'value' => (string) $sup['reason'] ),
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
		$messages = array();
		if ( $repo->suppressions_for( $email, 'email' ) ) {
			$messages[] = __( 'A one-way hash of the email address is kept on the cart reminder opt-out list so the person is never emailed again.', 'pagapress' );
		}
		return array(
			'items_removed'  => $removed,
			'items_retained' => (bool) $messages,
			'messages'       => $messages,
			'done'           => count( $carts ) < self::PAGE,
		);
	}

	public function policy_text(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$days    = (int) $this->s->opt( 'retention_days', 90 );
		$content = '<p class="privacy-policy-tutorial">' . esc_html__( 'Suggested text for your privacy policy (PagaPress cart recovery). Adjust it to the consent mode and channels you use.', 'pagapress' ) . '</p>'
			. '<p><strong class="privacy-policy-tutorial">' . esc_html__( 'Suggested text:', 'pagapress' ) . '</strong> '
			. esc_html__( 'When you add products to your cart and enter your email address (or phone number) at checkout, we save your cart, your contact details, your language and the date of your last activity, so that we can remind you about an unfinished order and restore your cart from a link. We store your IP address only as a non-reversible salted hash, to protect our store against spam.', 'pagapress' ) . ' '
			/* translators: %d: days */
			. esc_html( sprintf( __( 'If you do not complete your order, we may send you up to five reminder emails (and, only if you explicitly agreed, one text message). Every reminder contains a one-click unsubscribe link. Saved carts are deleted automatically after %d days.', 'pagapress' ), $days ) ) . ' '
			. esc_html__( 'Emails are sent from our own website; no third-party marketing service receives your data unless we configured a webhook integration, which we list below.', 'pagapress' ) . '</p>';
		wp_add_privacy_policy_content( __( 'PagaPress — cart recovery', 'pagapress' ), wp_kses_post( $content ) );
	}
}
