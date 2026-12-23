<?php
/**
 * WordPress personal-data exporter / eraser for affiliates + suggested privacy policy text.
 * Commission and payout rows are kept (anonymised) as financial records.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Affiliates;

defined( 'ABSPATH' ) || exit;

final class Privacy {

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
		$exporters['pagapress-affiliates'] = array(
			'exporter_friendly_name' => __( 'Paga affiliate account', 'paga' ),
			'callback'               => array( $this, 'export' ),
		);
		return $exporters;
	}

	public function register_eraser( array $erasers ): array {
		$erasers['pagapress-affiliates'] = array(
			'eraser_friendly_name' => __( 'Paga affiliate account', 'paga' ),
			'callback'             => array( $this, 'erase' ),
		);
		return $erasers;
	}

	private function affiliate_for_email( string $email ): ?array {
		$user = get_user_by( 'email', $email );
		return $user ? $this->s->repo()->affiliate_by_user( (int) $user->ID ) : null;
	}

	public function export( $email, $page = 1 ): array {
		$aff = $this->affiliate_for_email( (string) $email );
		if ( ! $aff ) {
			return array( 'data' => array(), 'done' => true );
		}
		$data   = array();
		$data[] = array(
			'group_id'    => 'pagapress-affiliate',
			'group_label' => __( 'Affiliate account', 'paga' ),
			'item_id'     => 'pagapress-affiliate-' . (int) $aff['id'],
			'data'        => array(
				array( 'name' => __( 'Referral slug', 'paga' ), 'value' => (string) $aff['slug'] ),
				array( 'name' => __( 'Status', 'paga' ), 'value' => (string) $aff['status'] ),
				array( 'name' => __( 'Payout email', 'paga' ), 'value' => (string) $aff['payout_email'] ),
				array( 'name' => __( 'How to pay you', 'paga' ), 'value' => $this->s->payment_details( (int) $aff['user_id'] )['text'] ),
				array( 'name' => __( 'Website', 'paga' ), 'value' => (string) $aff['website'] ),
				array( 'name' => __( 'Promotion', 'paga' ), 'value' => (string) $aff['promotion'] ),
				array( 'name' => __( 'Terms accepted', 'paga' ), 'value' => trim( (string) $aff['terms_version'] . ' ' . (string) $aff['terms_accepted_at'] ) ),
				array( 'name' => __( 'Joined', 'paga' ), 'value' => (string) $aff['created_at'] . ' UTC' ),
			),
		);
		foreach ( $this->s->repo()->list_referrals( array( 'affiliate_id' => (int) $aff['id'] ), 500 ) as $r ) {
			$data[] = array(
				'group_id'    => 'pagapress-affiliate-commissions',
				'group_label' => __( 'Affiliate commissions', 'paga' ),
				'item_id'     => 'pagapress-aff-ref-' . (int) $r['id'],
				'data'        => array(
					array( 'name' => __( 'Date', 'paga' ), 'value' => (string) $r['created_at'] . ' UTC' ),
					array( 'name' => __( 'Commission', 'paga' ), 'value' => (string) $r['amount'] . ' ' . (string) $r['currency'] ),
					array( 'name' => __( 'Status', 'paga' ), 'value' => (string) $r['status'] ),
				),
			);
		}
		foreach ( $this->s->repo()->payouts_for_affiliate( (int) $aff['id'], 500 ) as $p ) {
			$data[] = array(
				'group_id'    => 'pagapress-affiliate-payouts',
				'group_label' => __( 'Affiliate payouts', 'paga' ),
				'item_id'     => 'pagapress-aff-payout-' . (int) $p['id'],
				'data'        => array(
					array( 'name' => __( 'Date', 'paga' ), 'value' => (string) $p['created_at'] . ' UTC' ),
					array( 'name' => __( 'Amount', 'paga' ), 'value' => (string) $p['amount'] . ' ' . (string) $p['currency'] ),
					array( 'name' => __( 'Method', 'paga' ), 'value' => (string) $p['method'] ),
					array( 'name' => __( 'Sent to', 'paga' ), 'value' => (string) $p['email'] ),
				),
			);
		}
		return array( 'data' => $data, 'done' => true );
	}

	public function erase( $email, $page = 1 ): array {
		$aff = $this->affiliate_for_email( (string) $email );
		if ( ! $aff ) {
			return array( 'items_removed' => false, 'items_retained' => false, 'messages' => array(), 'done' => true );
		}
		$id = (int) $aff['id'];
		foreach ( $this->s->coupons_for( $id ) as $c ) {
			$this->s->unlink_coupon( (int) $c['id'] );
		}
		$this->s->repo()->delete_affiliate_data( $id );
		delete_user_meta( (int) $aff['user_id'], Services::DETAILS_META );
		$this->s->repo()->update_affiliate(
			$id,
			array(
				'slug'         => 'erased-' . $id,
				'status'       => 'suspended',
				'payout_email' => '',
				'website'      => '',
				'promotion'    => '',
				'notes'        => '',
			)
		);
		global $wpdb;
		$wpdb->update( $this->s->repo()->t( 'payouts' ), array( 'email' => '' ), array( 'affiliate_id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		do_action( 'pagapress_affiliates_erased', $id );
		return array(
			'items_removed'  => true,
			'items_retained' => true,
			'messages'       => array( __( 'Affiliate commission and payout records were kept (anonymised) as financial records.', 'paga' ) ),
			'done'           => true,
		);
	}

	public function policy_text(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		wp_add_privacy_policy_content(
			__( 'Paga – Affiliates', 'paga' ),
			'<p>' . esc_html__( 'When you arrive through an affiliate link we store a first-party cookie (pagapress_aff) for the configured number of days to credit the affiliate who referred you. We record the visit with a keyed hash of your IP address and browser (never the raw values); raw visits are deleted after the retention period and only daily totals are kept. Affiliates never see your name, email or address, only the order number, date and amount. An order also keeps which affiliate it was credited to, or why it was credited to none. What affiliates type about how to pay them is shown only to shop staff.', 'paga' ) . '</p>'
		);
	}
}
