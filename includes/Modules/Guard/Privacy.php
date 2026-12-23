<?php
/**
 * The block list is personal data: WordPress's export and erase tools cover it.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Guard;

defined( 'ABSPATH' ) || exit;

final class Privacy {

	public function hooks(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'register_eraser' ) );
		add_action( 'admin_init', array( $this, 'policy_text' ) );
	}

	public function register_exporter( $exporters ): array {
		$exporters                   = (array) $exporters;
		$exporters['pagapress-guard'] = array(
			'exporter_friendly_name' => __( 'Paga blocked customers', 'paga' ),
			'callback'               => array( $this, 'export' ),
		);
		return $exporters;
	}

	public function register_eraser( $erasers ): array {
		$erasers                   = (array) $erasers;
		$erasers['pagapress-guard'] = array(
			'eraser_friendly_name' => __( 'Paga blocked customers', 'paga' ),
			'callback'             => array( $this, 'erase' ),
		);
		return $erasers;
	}

	/** @return array[] Entries of this person. */
	private static function entries( string $email ): array {
		$key = Blocklist::email_key( $email );
		return array_values(
			array_filter(
				Blocklist::all(),
				static function ( $e ) use ( $key ) {
					return '' !== $key && Blocklist::email_key( (string) ( $e['email'] ?? '' ) ) === $key;
				}
			)
		);
	}

	public function export( $email, $page = 1 ): array {
		$data = array();
		foreach ( self::entries( (string) $email ) as $e ) {
			$data[] = array(
				'group_id'    => 'pagapress-blocked',
				'group_label' => __( 'Blocked customers', 'paga' ),
				'item_id'     => 'pagapress-blocked-' . (string) ( $e['id'] ?? '' ),
				'data'        => array(
					array( 'name' => __( 'Email', 'paga' ), 'value' => (string) ( $e['email'] ?? '' ) ),
					array( 'name' => __( 'Phone', 'paga' ), 'value' => (string) ( $e['phone'] ?? '' ) ),
					array( 'name' => __( 'Order', 'paga' ), 'value' => (string) ( $e['order'] ?? '' ) ),
					array( 'name' => __( 'Blocked on', 'paga' ), 'value' => wp_date( 'Y-m-d', (int) ( $e['time'] ?? 0 ) ) ),
				),
			);
		}
		return array(
			'data' => $data,
			'done' => true,
		);
	}

	/** The entry stays, and the person handling the request is told why. */
	public function erase( $email, $page = 1 ): array {
		$kept = (bool) self::entries( (string) $email );
		return array(
			'items_removed'  => false,
			'items_retained' => $kept,
			'messages'       => $kept ? array( __( 'The email address and phone number stay on the list of blocked customers, to stop further orders from this person (fraud prevention). To erase them, remove the entry on Paga > Checkout protection.', 'paga' ) ) : array(),
			'done'           => true,
		);
	}

	public function policy_text(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		wp_add_privacy_policy_content(
			__( 'Paga — checkout protection', 'paga' ),
			wp_kses_post( '<p><strong class="privacy-policy-tutorial">' . esc_html__( 'Suggested text:', 'paga' ) . '</strong> ' . esc_html__( 'To prevent fraud and abuse, we limit how often one visitor may try to order or pay, and we may refuse further online orders from a customer by keeping their email address and phone number on a list on our own website.', 'paga' ) . '</p>' )
		);
	}
}
