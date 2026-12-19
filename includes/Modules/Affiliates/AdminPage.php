<?php
/**
 * PagaPress → Affiliates admin screen (tabs: Affiliates, Commissions, Rules, Payouts, Reports, Settings)
 * plus the affiliate box on the order edit screen (classic + HPOS).
 *
 * All writes go through admin-post.php?action=pagapress_aff with a nonce and the manage_woocommerce capability.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Affiliates;

use PagaPress\Admin\Fields;
use PagaPress\Settings;

defined( 'ABSPATH' ) || exit;

final class AdminPage {

	const CAP   = 'manage_woocommerce';
	const SLUG  = 'pagapress-affiliates';
	const NONCE = 'pagapress_aff_admin';
	const PER   = 50;

	/** @var Services */
	private $s;

	public function __construct( Services $s ) {
		$this->s = $s;
	}

	public function hooks(): void {
		add_action( 'admin_post_pagapress_aff', array( $this, 'handle' ) );
		add_action( 'pagapress_admin_enqueue', array( $this, 'enqueue' ) );
		add_action( 'add_meta_boxes', array( $this, 'order_box' ), 30 );
		add_action( 'woocommerce_process_shop_order_meta', array( $this, 'save_order_box' ), 60 );
	}

	public function enqueue( string $hook ): void {
		if ( false !== strpos( $hook, self::SLUG ) ) {
			wp_enqueue_style( 'pagapress-aff-admin', \PagaPress\Assets::url( 'css/affiliates/admin.css' ), array(), \PagaPress\Assets::version( 'css/affiliates/admin.css' ) );
		}
	}

	private function url( array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), admin_url( 'admin.php' ) );
	}

	private function tab(): string {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'affiliates'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return in_array( $tab, array( 'affiliates', 'commissions', 'rules', 'payouts', 'reports', 'settings' ), true ) ? $tab : 'affiliates';
	}

	private static function money( $amount, string $currency = '' ): string {
		return wp_kses_post( wc_price( (float) $amount, $currency ? array( 'currency' => $currency ) : array() ) );
	}

	private static function date( ?string $gmt ): string {
		if ( empty( $gmt ) ) {
			return '—';
		}
		return esc_html( wc_format_datetime( wc_string_to_datetime( $gmt . '+00:00' ), get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) );
	}

	private function form_open( string $do, array $hidden = array(), string $class = '' ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="' . esc_attr( $class ) . '">';
		wp_nonce_field( self::NONCE );
		echo '<input type="hidden" name="action" value="pagapress_aff" /><input type="hidden" name="do" value="' . esc_attr( $do ) . '" />';
		foreach ( $hidden as $k => $v ) {
			echo '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( (string) $v ) . '" />';
		}
	}

	/** Small one-button form. */
	private function button( string $do, array $hidden, string $label, string $class = 'button button-small', string $confirm = '' ): string {
		ob_start();
		$this->form_open( $do, $hidden, 'pagapress-aff-inline' );
		echo '<button type="submit" class="' . esc_attr( $class ) . '"' . ( $confirm ? ' onclick="return confirm(' . esc_attr( wp_json_encode( $confirm ) ) . ');"' : '' ) . '>' . esc_html( $label ) . '</button></form>';
		return (string) ob_get_clean();
	}

	// ---- Page ----------------------------------------------------------------------------------------------

	public function render(): void {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$tab  = $this->tab();
		$tabs = array(
			'affiliates'  => __( 'Affiliates', 'pagapress' ),
			'commissions' => __( 'Commissions', 'pagapress' ),
			'rules'       => __( 'Rules', 'pagapress' ),
			'payouts'     => __( 'Payouts', 'pagapress' ),
			'reports'     => __( 'Reports', 'pagapress' ),
			'settings'    => __( 'Settings', 'pagapress' ),
		);
		echo '<div class="wrap pagapress-admin pagapress-aff-admin"><h1>' . esc_html__( 'Affiliates', 'pagapress' ) . '</h1>';
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display-only notices after redirect.
		if ( isset( $_GET['pagapress_msg'] ) ) {
			$err = ! empty( $_GET['pagapress_err'] );
			echo '<div class="notice ' . ( $err ? 'notice-error' : 'notice-success' ) . ' is-dismissible"><p>' . esc_html( sanitize_text_field( wp_unslash( $_GET['pagapress_msg'] ) ) ) . '</p></div>';
		}
		// phpcs:enable
		$flagged = $this->s->repo()->count_referrals( array( 'flagged' => true, 'status' => ReferralStatus::FLAGGED ) );
		echo '<nav class="nav-tab-wrapper" aria-label="' . esc_attr__( 'Affiliate sections', 'pagapress' ) . '">';
		foreach ( $tabs as $id => $label ) {
			$badge = ( 'commissions' === $id && $flagged ) ? ' <span class="awaiting-mod">' . (int) $flagged . '</span>' : '';
			echo '<a class="nav-tab ' . ( $tab === $id ? 'nav-tab-active' : '' ) . '" href="' . esc_url( $this->url( array( 'tab' => $id ) ) ) . '"' . ( $tab === $id ? ' aria-current="page"' : '' ) . '>' . esc_html( $label ) . $badge . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo '</nav>';
		switch ( $tab ) {
			case 'commissions':
				$this->tab_commissions();
				break;
			case 'rules':
				$this->tab_rules();
				break;
			case 'payouts':
				$this->tab_payouts();
				break;
			case 'reports':
				$this->tab_reports();
				break;
			case 'settings':
				$this->tab_settings();
				break;
			default:
				$this->tab_affiliates();
		}
		echo '</div>';
	}

	// ---- Affiliates tab -------------------------------------------------------------------------------------

	private function tab_affiliates(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$edit = isset( $_GET['edit'] ) ? absint( $_GET['edit'] ) : 0;
		if ( $edit ) {
			$this->edit_affiliate( $edit );
			return;
		}
		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$paged  = max( 1, isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1 );
		// phpcs:enable
		$repo   = $this->s->repo();
		$counts = array(
			''          => $repo->count_affiliates(),
			'pending'   => $repo->count_affiliates( 'pending' ),
			'active'    => $repo->count_affiliates( 'active' ),
			'suspended' => $repo->count_affiliates( 'suspended' ),
			'rejected'  => $repo->count_affiliates( 'rejected' ),
		);
		$labels = array(
			''          => __( 'All', 'pagapress' ),
			'pending'   => __( 'Pending', 'pagapress' ),
			'active'    => __( 'Active', 'pagapress' ),
			'suspended' => __( 'Suspended', 'pagapress' ),
			'rejected'  => __( 'Rejected', 'pagapress' ),
		);
		echo '<ul class="subsubsub">';
		$i = 0;
		foreach ( $labels as $k => $l ) {
			echo ( $i++ ? ' | ' : '' ) . '<li><a href="' . esc_url( $this->url( array( 'tab' => 'affiliates', 'status' => $k ) ) ) . '"' . ( $status === $k ? ' class="current" aria-current="page"' : '' ) . '>' . esc_html( $l ) . ' <span class="count">(' . (int) $counts[ $k ] . ')</span></a></li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo '</ul>';
		echo '<form method="get" class="search-box"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '" /><input type="hidden" name="tab" value="affiliates" /><label class="screen-reader-text" for="pagapress-aff-search">' . esc_html__( 'Search affiliates', 'pagapress' ) . '</label><input type="search" id="pagapress-aff-search" name="s" value="' . esc_attr( $search ) . '" /> <button class="button">' . esc_html__( 'Search', 'pagapress' ) . '</button></form>';

		$rows = $repo->list_affiliates( $status, $search, self::PER, ( $paged - 1 ) * self::PER );
		echo '<table class="widefat striped pagapress-aff-table"><caption class="screen-reader-text">' . esc_html__( 'Affiliates', 'pagapress' ) . '</caption><thead><tr>';
		foreach ( array( __( 'Affiliate', 'pagapress' ), __( 'Slug', 'pagapress' ), __( 'Status', 'pagapress' ), __( 'Rate', 'pagapress' ), __( 'Coupons', 'pagapress' ), __( 'Balance', 'pagapress' ), __( 'Joined', 'pagapress' ), __( 'Actions', 'pagapress' ) ) as $h ) {
			echo '<th scope="col">' . esc_html( $h ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		if ( ! $rows ) {
			echo '<tr><td colspan="8">' . esc_html__( 'No affiliates yet. Share your registration page (My Account → Affiliate or the [pagapress_affiliate_register] shortcode), or add one below.', 'pagapress' ) . '</td></tr>';
		}
		foreach ( $rows as $a ) {
			$coupons = wp_list_pluck( $this->s->coupons_for( (int) $a['id'] ), 'code' );
			$rate    = '' !== (string) $a['rate_type'] && null !== $a['rate'] ? ( 'percent' === $a['rate_type'] ? wc_format_localized_decimal( (float) $a['rate'] ) . '%' : wp_strip_all_tags( wc_price( (float) $a['rate'] ) ) ) : __( 'default', 'pagapress' );
			echo '<tr><td><a href="' . esc_url( $this->url( array( 'tab' => 'affiliates', 'edit' => (int) $a['id'] ) ) ) . '"><strong>' . esc_html( (string) $a['display_name'] ) . '</strong></a><br /><span class="description">' . esc_html( (string) $a['user_email'] ) . '</span></td>';
			echo '<td><code>' . esc_html( $a['slug'] ) . '</code></td>';
			echo '<td><span class="pagapress-badge pagapress-aff-badge--' . esc_attr( $a['status'] ) . '">' . esc_html( $labels[ $a['status'] ] ?? $a['status'] ) . '</span></td>';
			echo '<td>' . esc_html( $rate ) . '</td>';
			echo '<td>' . esc_html( $coupons ? strtoupper( implode( ', ', $coupons ) ) : '—' ) . '</td>';
			echo '<td>' . self::money( $this->s->payouts()->balance( (int) $a['id'] ) ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<td>' . self::date( $a['created_at'] ) . '</td><td class="pagapress-aff-actions">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			if ( 'active' !== $a['status'] ) {
				echo $this->button( 'aff_status', array( 'id' => $a['id'], 'status' => 'active' ), 'pending' === $a['status'] ? __( 'Approve', 'pagapress' ) : __( 'Activate', 'pagapress' ), 'button button-small button-primary' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
			if ( 'pending' === $a['status'] ) {
				echo $this->button( 'aff_status', array( 'id' => $a['id'], 'status' => 'rejected' ), __( 'Reject', 'pagapress' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			} elseif ( 'active' === $a['status'] ) {
				echo $this->button( 'aff_status', array( 'id' => $a['id'], 'status' => 'suspended' ), __( 'Suspend', 'pagapress' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
			echo ' <a class="button button-small" href="' . esc_url( $this->url( array( 'tab' => 'affiliates', 'edit' => (int) $a['id'] ) ) ) . '">' . esc_html__( 'Edit', 'pagapress' ) . '</a></td></tr>';
		}
		echo '</tbody></table>';
		$this->pager( $counts[ $status ] ?? 0, $paged, array( 'tab' => 'affiliates', 'status' => $status, 's' => $search ) );

		echo '<h2>' . esc_html__( 'Add an affiliate', 'pagapress' ) . '</h2>';
		$this->form_open( 'aff_create' );
		echo '<table class="form-table" role="presentation"><tr><th scope="row"><label for="pagapress-aff-new-user">' . esc_html__( 'User (email, username or ID)', 'pagapress' ) . '</label></th><td><input type="text" class="regular-text" id="pagapress-aff-new-user" name="user" required /></td></tr>';
		echo '<tr><th scope="row"><label for="pagapress-aff-new-coupon">' . esc_html__( 'Coupon code (optional)', 'pagapress' ) . '</label></th><td><input type="text" class="regular-text" id="pagapress-aff-new-coupon" name="coupon" /><p class="description">' . esc_html__( 'An existing coupon is linked; a new code is created with the default affiliate discount.', 'pagapress' ) . '</p></td></tr></table>';
		submit_button( __( 'Add active affiliate', 'pagapress' ), 'secondary' );
		echo '</form>';
	}

	private function edit_affiliate( int $id ): void {
		$a = $this->s->repo()->affiliate( $id );
		if ( ! $a ) {
			echo '<p>' . esc_html__( 'Affiliate not found.', 'pagapress' ) . '</p>';
			return;
		}
		$user    = get_userdata( (int) $a['user_id'] );
		$groups  = $this->s->repo()->groups();
		$coupons = $this->s->coupons_for( $id );
		echo '<h2>' . esc_html( $this->s->affiliate_name( $a ) ) . ' <small>(' . esc_html( $user ? $user->user_email : '' ) . ')</small></h2>';
		echo '<p><a href="' . esc_url( $this->url( array( 'tab' => 'affiliates' ) ) ) . '">&larr; ' . esc_html__( 'All affiliates', 'pagapress' ) . '</a> · <a href="' . esc_url( $this->url( array( 'tab' => 'commissions', 'affiliate_id' => $id ) ) ) . '">' . esc_html__( 'Commissions', 'pagapress' ) . '</a></p>';
		echo '<p>' . esc_html__( 'Referral link:', 'pagapress' ) . ' <code>' . esc_html( $this->s->link_for( $a ) ) . '</code> · <code>' . esc_html( $this->s->pretty_link( $a ) ) . '</code></p>';
		if ( $a['website'] || $a['promotion'] ) {
			echo '<p><strong>' . esc_html__( 'Application:', 'pagapress' ) . '</strong> ' . ( $a['website'] ? '<a href="' . esc_url( $a['website'] ) . '" rel="noopener noreferrer" target="_blank">' . esc_html( $a['website'] ) . '</a> — ' : '' ) . esc_html( (string) $a['promotion'] ) . '</p>';
		}
		$this->form_open( 'aff_save', array( 'id' => $id ) );
		echo '<table class="form-table" role="presentation">';
		echo '<tr><th scope="row"><label for="pagapress-aff-slug">' . esc_html__( 'Slug', 'pagapress' ) . '</label></th><td><input type="text" class="regular-text" id="pagapress-aff-slug" name="slug" value="' . esc_attr( $a['slug'] ) . '" pattern="[a-z0-9_-]+" /></td></tr>';
		echo '<tr><th scope="row"><label for="pagapress-aff-rate-type">' . esc_html__( 'Commission override', 'pagapress' ) . '</label></th><td><select id="pagapress-aff-rate-type" name="rate_type"><option value="">' . esc_html__( 'Inherit (group / product / default)', 'pagapress' ) . '</option><option value="percent" ' . selected( $a['rate_type'], 'percent', false ) . '>' . esc_html__( 'Percentage', 'pagapress' ) . '</option><option value="flat" ' . selected( $a['rate_type'], 'flat', false ) . '>' . esc_html__( 'Flat per item', 'pagapress' ) . '</option></select> ';
		echo '<label class="screen-reader-text" for="pagapress-aff-rate">' . esc_html__( 'Rate', 'pagapress' ) . '</label><input type="number" step="0.01" min="0" class="small-text" id="pagapress-aff-rate" name="rate" value="' . esc_attr( null === $a['rate'] ? '' : (string) (float) $a['rate'] ) . '" /><p class="description">' . esc_html__( 'Affiliate + product / category rules on the Rules tab still win over this.', 'pagapress' ) . '</p></td></tr>';
		echo '<tr><th scope="row"><label for="pagapress-aff-group">' . esc_html__( 'Group', 'pagapress' ) . '</label></th><td><select id="pagapress-aff-group" name="group_id"><option value="0">—</option>';
		foreach ( $groups as $g ) {
			echo '<option value="' . (int) $g['id'] . '" ' . selected( (int) $a['group_id'], (int) $g['id'], false ) . '>' . esc_html( $g['name'] ) . '</option>';
		}
		echo '</select></td></tr>';
		echo '<tr><th scope="row"><label for="pagapress-aff-payout">' . esc_html__( 'Payout email', 'pagapress' ) . '</label></th><td><input type="email" class="regular-text" id="pagapress-aff-payout" name="payout_email" value="' . esc_attr( $a['payout_email'] ) . '" /></td></tr>';
		echo '<tr><th scope="row"><label for="pagapress-aff-coupon">' . esc_html__( 'Link a coupon', 'pagapress' ) . '</label></th><td><input type="text" class="regular-text" id="pagapress-aff-coupon" name="coupon" value="" /> <label><input type="checkbox" name="auto_apply" value="1" checked /> ' . esc_html__( 'Auto-apply for visitors from their link', 'pagapress' ) . '</label>';
		if ( $coupons ) {
			echo '<ul>';
			foreach ( $coupons as $c ) {
				echo '<li><code>' . esc_html( strtoupper( $c['code'] ) ) . '</code> ' . ( $c['auto_apply'] ? esc_html__( '(auto-apply)', 'pagapress' ) : '' ) . ' <label><input type="checkbox" name="unlink[]" value="' . (int) $c['id'] . '" /> ' . esc_html__( 'unlink', 'pagapress' ) . '</label></li>';
			}
			echo '</ul>';
		}
		echo '</td></tr>';
		echo '<tr><th scope="row"><label for="pagapress-aff-notes">' . esc_html__( 'Private notes', 'pagapress' ) . '</label></th><td><textarea class="large-text" rows="3" id="pagapress-aff-notes" name="notes">' . esc_textarea( (string) $a['notes'] ) . '</textarea></td></tr>';
		echo '</table>';
		submit_button( __( 'Save affiliate', 'pagapress' ) );
		echo '</form>';

		echo '<h3>' . esc_html__( 'Balance adjustment', 'pagapress' ) . '</h3>';
		echo '<p>' . esc_html__( 'Current payable balance:', 'pagapress' ) . ' ' . self::money( $this->s->payouts()->balance( $id ) ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		$this->form_open( 'adjust', array( 'affiliate_id' => $id ) );
		echo '<p><label for="pagapress-aff-adj">' . esc_html__( 'Amount (negative to deduct)', 'pagapress' ) . '</label> <input type="number" step="0.01" id="pagapress-aff-adj" name="amount" class="small-text" required /> <label for="pagapress-aff-adj-note">' . esc_html__( 'Note', 'pagapress' ) . '</label> <input type="text" id="pagapress-aff-adj-note" name="note" class="regular-text" /> <button class="button">' . esc_html__( 'Add adjustment', 'pagapress' ) . '</button></p></form>';
		$adj = $this->s->repo()->adjustments_for_affiliate( $id, 20 );
		if ( $adj ) {
			echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Date', 'pagapress' ) . '</th><th scope="col">' . esc_html__( 'Type', 'pagapress' ) . '</th><th scope="col">' . esc_html__( 'Amount', 'pagapress' ) . '</th><th scope="col">' . esc_html__( 'Note', 'pagapress' ) . '</th><th scope="col">' . esc_html__( 'Payout', 'pagapress' ) . '</th></tr></thead><tbody>';
			foreach ( $adj as $x ) {
				echo '<tr><td>' . self::date( $x['created_at'] ) . '</td><td>' . esc_html( $x['type'] ) . '</td><td>' . self::money( $x['amount'], (string) $x['currency'] ) . '</td><td>' . esc_html( $x['note'] ) . '</td><td>' . ( (int) $x['payout_id'] ? '#' . (int) $x['payout_id'] : '—' ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
			echo '</tbody></table>';
		}
	}

	private function pager( int $total, int $paged, array $args ): void {
		$pages = (int) ceil( $total / self::PER );
		if ( $pages <= 1 ) {
			return;
		}
		echo '<p class="pagapress-aff-pager">';
		for ( $p = 1; $p <= $pages; $p++ ) {
			echo $p === $paged ? '<span class="button button-small disabled" aria-current="page">' . (int) $p . '</span> ' : '<a class="button button-small" href="' . esc_url( $this->url( array_merge( $args, array( 'paged' => $p ) ) ) ) . '">' . (int) $p . '</a> ';
		}
		echo '</p>';
	}

	// ---- Commissions tab ------------------------------------------------------------------------------------

	private function tab_commissions(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$f     = array(
			'status'       => isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '',
			'affiliate_id' => isset( $_GET['affiliate_id'] ) ? absint( $_GET['affiliate_id'] ) : 0,
			'from'         => isset( $_GET['from'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', sanitize_text_field( wp_unslash( $_GET['from'] ) ) ) ? sanitize_text_field( wp_unslash( $_GET['from'] ) ) : '',
			'to'           => isset( $_GET['to'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', sanitize_text_field( wp_unslash( $_GET['to'] ) ) ) ? sanitize_text_field( wp_unslash( $_GET['to'] ) ) : '',
			'order_id'     => isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0,
		);
		$paged = max( 1, isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1 );
		// phpcs:enable
		$labels = ReferralStatus::labels();
		echo '<form method="get" class="pagapress-aff-filters"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '" /><input type="hidden" name="tab" value="commissions" />';
		echo '<label for="pagapress-aff-f-status">' . esc_html__( 'Status', 'pagapress' ) . '</label> <select id="pagapress-aff-f-status" name="status"><option value="">' . esc_html__( 'All', 'pagapress' ) . '</option>';
		foreach ( $labels as $k => $l ) {
			echo '<option value="' . esc_attr( $k ) . '" ' . selected( $f['status'], $k, false ) . '>' . esc_html( $l ) . '</option>';
		}
		echo '</select> <label for="pagapress-aff-f-aff">' . esc_html__( 'Affiliate ID', 'pagapress' ) . '</label> <input type="number" class="small-text" id="pagapress-aff-f-aff" name="affiliate_id" value="' . esc_attr( $f['affiliate_id'] ? (string) $f['affiliate_id'] : '' ) . '" />';
		echo ' <label for="pagapress-aff-f-order">' . esc_html__( 'Order', 'pagapress' ) . '</label> <input type="number" class="small-text" id="pagapress-aff-f-order" name="order_id" value="' . esc_attr( $f['order_id'] ? (string) $f['order_id'] : '' ) . '" />';
		echo ' <label for="pagapress-aff-f-from">' . esc_html__( 'From', 'pagapress' ) . '</label> <input type="date" id="pagapress-aff-f-from" name="from" value="' . esc_attr( $f['from'] ) . '" /> <label for="pagapress-aff-f-to">' . esc_html__( 'To', 'pagapress' ) . '</label> <input type="date" id="pagapress-aff-f-to" name="to" value="' . esc_attr( $f['to'] ) . '" /> <button class="button">' . esc_html__( 'Filter', 'pagapress' ) . '</button>';
		echo ' <a class="button" href="' . esc_url( $this->url( array( 'tab' => 'commissions', 'status' => 'flagged' ) ) ) . '">' . esc_html__( 'Flagged queue', 'pagapress' ) . '</a></form>';

		$total = $this->s->repo()->count_referrals( $f );
		$rows  = $this->s->repo()->list_referrals( $f, self::PER, ( $paged - 1 ) * self::PER );
		$this->form_open( 'ref_bulk' );
		echo '<p><label class="screen-reader-text" for="pagapress-aff-bulk">' . esc_html__( 'Bulk action', 'pagapress' ) . '</label><select id="pagapress-aff-bulk" name="to"><option value="approved">' . esc_html__( 'Approve', 'pagapress' ) . '</option><option value="flagged">' . esc_html__( 'Flag', 'pagapress' ) . '</option><option value="pending">' . esc_html__( 'Back to pending', 'pagapress' ) . '</option><option value="rejected">' . esc_html__( 'Reject', 'pagapress' ) . '</option></select> <button class="button">' . esc_html__( 'Apply to selected', 'pagapress' ) . '</button></p>';
		echo '<table class="widefat striped pagapress-aff-table"><caption class="screen-reader-text">' . esc_html__( 'Commissions', 'pagapress' ) . '</caption><thead><tr><td class="check-column"><span class="screen-reader-text">' . esc_html__( 'Select', 'pagapress' ) . '</span></td>';
		foreach ( array( __( 'Date', 'pagapress' ), __( 'Order', 'pagapress' ), __( 'Affiliate', 'pagapress' ), __( 'Medium', 'pagapress' ), __( 'Order total', 'pagapress' ), __( 'Commission', 'pagapress' ), __( 'Status', 'pagapress' ), __( 'Hold until', 'pagapress' ), __( 'Flags', 'pagapress' ) ) as $h ) {
			echo '<th scope="col">' . esc_html( $h ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		if ( ! $rows ) {
			echo '<tr><td colspan="10">' . esc_html__( 'No commissions match.', 'pagapress' ) . '</td></tr>';
		}
		$aff_cache = array();
		foreach ( $rows as $r ) {
			$aid = (int) $r['affiliate_id'];
			if ( ! isset( $aff_cache[ $aid ] ) ) {
				$aff_cache[ $aid ] = $this->s->repo()->affiliate( $aid );
			}
			$aff   = $aff_cache[ $aid ];
			$order = wc_get_order( (int) $r['order_id'] );
			$amt   = self::money( $r['amount'], (string) $r['currency'] );
			if ( (float) $r['amount'] !== (float) $r['original_amount'] ) {
				$amt .= ' <del>' . self::money( $r['original_amount'], (string) $r['currency'] ) . '</del>';
			}
			echo '<tr><th scope="row" class="check-column"><label class="screen-reader-text" for="pagapress-ref-' . (int) $r['id'] . '">' . esc_html__( 'Select', 'pagapress' ) . '</label><input type="checkbox" id="pagapress-ref-' . (int) $r['id'] . '" name="ids[]" value="' . (int) $r['id'] . '" /></th>';
			echo '<td>' . self::date( $r['created_at'] ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<td>' . ( $order ? '<a href="' . esc_url( $order->get_edit_order_url() ) . '">#' . esc_html( $order->get_order_number() ) . '</a> <span class="description">' . esc_html( wc_get_order_status_name( $order->get_status() ) ) . '</span>' : '#' . (int) $r['order_id'] ) . '</td>';
			echo '<td>' . ( $aff ? '<a href="' . esc_url( $this->url( array( 'tab' => 'affiliates', 'edit' => $aid ) ) ) . '">' . esc_html( $aff['slug'] ) . '</a>' : '#' . (int) $aid ) . '</td>';
			echo '<td>' . esc_html( $r['medium'] . ( $r['coupon_code'] ? ' (' . strtoupper( $r['coupon_code'] ) . ')' : '' ) ) . '</td>';
			echo '<td>' . self::money( $r['order_total'], (string) $r['currency'] ) . '</td><td>' . $amt . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<td><span class="pagapress-badge pagapress-aff-badge--' . esc_attr( $r['status'] ) . '">' . esc_html( $labels[ $r['status'] ] ?? $r['status'] ) . '</span>' . ( (int) $r['payout_id'] ? ' <span class="description">' . esc_html( sprintf( /* translators: %d: payout id */ __( 'payout #%d', 'pagapress' ), (int) $r['payout_id'] ) ) . '</span>' : '' ) . '</td>';
			echo '<td>' . self::date( $r['hold_until'] ) . '</td><td>' . esc_html( $r['flags'] ? str_replace( ',', ', ', $r['flags'] ) : '—' ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo '</tbody></table></form>';
		$this->pager( $total, $paged, array_merge( array( 'tab' => 'commissions' ), array_filter( $f ) ) );
		echo '<p class="description">' . esc_html__( 'Pending commissions become approved automatically once the order is paid and the hold period is over (hourly check). Flagged commissions always wait for you. Paid commissions are never changed: refunds create a clawback that is deducted from the next payout.', 'pagapress' ) . '</p>';
		echo $this->button( 'run_approve', array(), __( 'Run the approval check now', 'pagapress' ), 'button' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	// ---- Rules tab ------------------------------------------------------------------------------------------

	private function tab_rules(): void {
		$repo   = $this->s->repo();
		$scopes = array(
			'affiliate_product'  => __( '1. Affiliate + product / variation', 'pagapress' ),
			'affiliate_category' => __( '2. Affiliate + category', 'pagapress' ),
			'affiliate'          => __( '3. Affiliate', 'pagapress' ),
			'group'              => __( '4. Group', 'pagapress' ),
			'product'            => __( '5. Product / variation (store-wide)', 'pagapress' ),
			'category'           => __( '6. Category (store-wide)', 'pagapress' ),
			'global'             => __( '7. Global', 'pagapress' ),
		);
		echo '<p>' . esc_html__( 'Per order line the first matching level wins, top to bottom. A product or category marked "exclude" is a hard stop (no commission). Within a category level the deepest category wins, then the priority, then the highest (or lowest, see Settings) commission. Product and category rates can also be set on the product edit screen (Affiliates tab) and on the category screen.', 'pagapress' ) . '</p>';
		printf(
			'<p>%s <strong>%s</strong></p>',
			esc_html__( 'Store-wide default (Settings):', 'pagapress' ),
			esc_html( 'percent' === $this->s->opt( 'rate_type' ) ? wc_format_localized_decimal( (float) $this->s->opt( 'rate' ) ) . '%' : wp_strip_all_tags( wc_price( (float) $this->s->opt( 'rate' ) ) ) . ' ' . __( 'per item', 'pagapress' ) )
		);
		$rules = $repo->all_rules();
		echo '<table class="widefat striped pagapress-aff-table"><caption class="screen-reader-text">' . esc_html__( 'Commission rules', 'pagapress' ) . '</caption><thead><tr>';
		foreach ( array( __( 'Level', 'pagapress' ), __( 'Affiliate', 'pagapress' ), __( 'Group', 'pagapress' ), __( 'Product / category', 'pagapress' ), __( 'Rate', 'pagapress' ), __( 'Applies to', 'pagapress' ), __( 'Priority', 'pagapress' ), __( 'Active', 'pagapress' ), '' ) as $h ) {
			echo '<th scope="col">' . esc_html( $h ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		if ( ! $rules ) {
			echo '<tr><td colspan="9">' . esc_html__( 'No rules yet.', 'pagapress' ) . '</td></tr>';
		}
		foreach ( $rules as $r ) {
			$obj = '—';
			if ( (int) $r['object_id'] ) {
				if ( in_array( $r['scope'], array( 'product', 'affiliate_product' ), true ) ) {
					$p   = wc_get_product( (int) $r['object_id'] );
					$obj = $p ? $p->get_formatted_name() : '#' . (int) $r['object_id'];
				} else {
					$t   = get_term( (int) $r['object_id'], 'product_cat' );
					$obj = $t && ! is_wp_error( $t ) ? $t->name : '#' . (int) $r['object_id'];
				}
			}
			$aff  = (int) $r['affiliate_id'] ? $repo->affiliate( (int) $r['affiliate_id'] ) : null;
			$grp  = (int) $r['group_id'] ? $repo->group( (int) $r['group_id'] ) : null;
			$rate = (int) $r['exclude'] ? __( 'Excluded', 'pagapress' ) : ( 'percent' === $r['rate_type'] ? wc_format_localized_decimal( (float) $r['rate'] ) . '%' : wp_strip_all_tags( wc_price( (float) $r['rate'] ) ) . ' ' . __( 'per item', 'pagapress' ) );
			echo '<tr><td>' . esc_html( $scopes[ $r['scope'] ] ?? $r['scope'] ) . '</td><td>' . esc_html( $aff ? $aff['slug'] : '—' ) . '</td><td>' . esc_html( $grp ? $grp['name'] : '—' ) . '</td><td>' . esc_html( wp_strip_all_tags( $obj ) ) . '</td><td>' . esc_html( $rate ) . '</td><td>' . esc_html( $r['applies_to'] ) . '</td><td>' . (int) $r['priority'] . '</td><td>' . ( (int) $r['active'] ? '✓' : '—' ) . '</td><td>';
			echo $this->button( 'rule_delete', array( 'id' => $r['id'] ), __( 'Delete', 'pagapress' ), 'button button-small button-link-delete', __( 'Delete this rule?', 'pagapress' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '</td></tr>';
		}
		echo '</tbody></table>';

		echo '<h2>' . esc_html__( 'Add a rule', 'pagapress' ) . '</h2>';
		$this->form_open( 'rule_save' );
		echo '<table class="form-table" role="presentation">';
		echo '<tr><th scope="row"><label for="pagapress-rule-scope">' . esc_html__( 'Level', 'pagapress' ) . '</label></th><td><select id="pagapress-rule-scope" name="scope">';
		foreach ( $scopes as $k => $l ) {
			if ( 'global' !== $k ) {
				echo '<option value="' . esc_attr( $k ) . '">' . esc_html( $l ) . '</option>';
			}
		}
		echo '</select></td></tr>';
		echo '<tr><th scope="row"><label for="pagapress-rule-aff">' . esc_html__( 'Affiliate (slug or ID)', 'pagapress' ) . '</label></th><td><input type="text" id="pagapress-rule-aff" name="affiliate" class="regular-text" /><p class="description">' . esc_html__( 'For the affiliate levels.', 'pagapress' ) . '</p></td></tr>';
		echo '<tr><th scope="row"><label for="pagapress-rule-group">' . esc_html__( 'Group', 'pagapress' ) . '</label></th><td><select id="pagapress-rule-group" name="group_id"><option value="0">—</option>';
		foreach ( $repo->groups() as $g ) {
			echo '<option value="' . (int) $g['id'] . '">' . esc_html( $g['name'] ) . '</option>';
		}
		echo '</select></td></tr>';
		echo '<tr><th scope="row"><label for="pagapress-rule-obj">' . esc_html__( 'Product, variation or category ID', 'pagapress' ) . '</label></th><td><input type="number" min="0" id="pagapress-rule-obj" name="object_id" class="small-text" /></td></tr>';
		echo '<tr><th scope="row"><label for="pagapress-rule-type">' . esc_html__( 'Rate', 'pagapress' ) . '</label></th><td><select id="pagapress-rule-type" name="rate_type"><option value="percent">' . esc_html__( 'Percentage', 'pagapress' ) . '</option><option value="flat">' . esc_html__( 'Flat per item', 'pagapress' ) . '</option></select> <label class="screen-reader-text" for="pagapress-rule-rate">' . esc_html__( 'Rate value', 'pagapress' ) . '</label><input type="number" step="0.01" min="0" id="pagapress-rule-rate" name="rate" class="small-text" /> <label><input type="checkbox" name="exclude" value="1" /> ' . esc_html__( 'Exclude (no commission; product/category levels only)', 'pagapress' ) . '</label></td></tr>';
		echo '<tr><th scope="row"><label for="pagapress-rule-applies">' . esc_html__( 'Applies to', 'pagapress' ) . '</label></th><td><select id="pagapress-rule-applies" name="applies_to"><option value="all">' . esc_html__( 'All orders', 'pagapress' ) . '</option><option value="first_order">' . esc_html__( 'Customer\'s first order', 'pagapress' ) . '</option><option value="renewal">' . esc_html__( 'Subscription renewals', 'pagapress' ) . '</option></select></td></tr>';
		echo '<tr><th scope="row"><label for="pagapress-rule-prio">' . esc_html__( 'Priority', 'pagapress' ) . '</label></th><td><input type="number" id="pagapress-rule-prio" name="priority" value="0" class="small-text" /></td></tr>';
		echo '</table>';
		submit_button( __( 'Add rule', 'pagapress' ), 'secondary' );
		echo '</form>';

		echo '<h2>' . esc_html__( 'Groups', 'pagapress' ) . '</h2>';
		echo '<table class="widefat striped pagapress-aff-table"><thead><tr><th scope="col">' . esc_html__( 'Name', 'pagapress' ) . '</th><th scope="col">' . esc_html__( 'Rate', 'pagapress' ) . '</th><th scope="col">' . esc_html__( 'Hold days', 'pagapress' ) . '</th><th scope="col"></th></tr></thead><tbody>';
		foreach ( $repo->groups() as $g ) {
			$rate = null === $g['rate'] ? '—' : ( 'percent' === $g['rate_type'] ? wc_format_localized_decimal( (float) $g['rate'] ) . '%' : wp_strip_all_tags( wc_price( (float) $g['rate'] ) ) );
			echo '<tr><td>' . esc_html( $g['name'] ) . ' <span class="description">#' . (int) $g['id'] . '</span></td><td>' . esc_html( $rate ) . '</td><td>' . esc_html( null === $g['hold_days'] ? '—' : (string) (int) $g['hold_days'] ) . '</td><td>' . $this->button( 'group_delete', array( 'id' => $g['id'] ), __( 'Delete', 'pagapress' ), 'button button-small button-link-delete', __( 'Delete this group?', 'pagapress' ) ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo '</tbody></table>';
		$this->form_open( 'group_save' );
		echo '<p><label for="pagapress-g-name">' . esc_html__( 'Name', 'pagapress' ) . '</label> <input type="text" id="pagapress-g-name" name="name" required /> <label for="pagapress-g-type">' . esc_html__( 'Type', 'pagapress' ) . '</label> <select id="pagapress-g-type" name="rate_type"><option value="percent">%</option><option value="flat">' . esc_html__( 'flat', 'pagapress' ) . '</option></select> <label for="pagapress-g-rate">' . esc_html__( 'Rate', 'pagapress' ) . '</label> <input type="number" step="0.01" min="0" id="pagapress-g-rate" name="rate" class="small-text" /> <label for="pagapress-g-hold">' . esc_html__( 'Hold days', 'pagapress' ) . '</label> <input type="number" min="0" id="pagapress-g-hold" name="hold_days" class="small-text" /> <button class="button">' . esc_html__( 'Add group', 'pagapress' ) . '</button></p></form>';
	}

	// ---- Payouts tab ----------------------------------------------------------------------------------------

	private function tab_payouts(): void {
		$repo     = $this->s->repo();
		$balances = PayoutMath::balances( $repo->balance_rows(), $this->s->decimals() );
		$min      = (float) $this->s->opt( 'min_payout', 50 );
		$eligible = PayoutMath::eligible( $balances, $min );
		echo '<div class="pagapress-cards"><div class="pagapress-card"><div class="pagapress-card__label">' . esc_html__( 'Ready to pay', 'pagapress' ) . '</div><div class="pagapress-card__value">' . self::money( array_sum( $eligible ) ) . '</div><p class="description">' . esc_html( sprintf( /* translators: %d: number */ _n( '%d affiliate at or above the minimum', '%d affiliates at or above the minimum', count( $eligible ), 'pagapress' ), count( $eligible ) ) ) . '</p></div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

		echo '<h2>' . esc_html__( 'Create a payout batch', 'pagapress' ) . '</h2>';
		$this->form_open( 'batch_create' );
		echo '<p><label for="pagapress-b-method">' . esc_html__( 'Method', 'pagapress' ) . '</label> <select id="pagapress-b-method" name="method"><option value="paypal">' . esc_html__( 'PayPal Payouts / Mass Pay (CSV)', 'pagapress' ) . '</option><option value="manual">' . esc_html__( 'Manual / bank (CSV)', 'pagapress' ) . '</option><option value="store_credit">' . esc_html__( 'Store credit (coupon, paid immediately)', 'pagapress' ) . '</option></select> ';
		echo '<label for="pagapress-b-min">' . esc_html__( 'Minimum', 'pagapress' ) . '</label> <input type="number" step="0.01" min="0" id="pagapress-b-min" name="threshold" value="' . esc_attr( (string) $min ) . '" class="small-text" /> <button class="button button-primary">' . esc_html__( 'Create batch', 'pagapress' ) . '</button></p>';
		echo '<p class="description">' . esc_html__( 'Includes every approved, unpaid commission plus open clawbacks per affiliate; affiliates below the minimum (or with a negative balance) roll over. Included commissions are locked so they can never be paid twice.', 'pagapress' ) . '</p></form>';

		echo '<h2>' . esc_html__( 'Batches', 'pagapress' ) . '</h2>';
		$batches = $repo->batches();
		echo '<table class="widefat striped pagapress-aff-table"><thead><tr>';
		foreach ( array( '#', __( 'Created', 'pagapress' ), __( 'Method', 'pagapress' ), __( 'Payouts', 'pagapress' ), __( 'Total', 'pagapress' ), __( 'Status', 'pagapress' ), __( 'Actions', 'pagapress' ) ) as $h ) {
			echo '<th scope="col">' . esc_html( $h ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		if ( ! $batches ) {
			echo '<tr><td colspan="7">' . esc_html__( 'No payout batches yet.', 'pagapress' ) . '</td></tr>';
		}
		foreach ( $batches as $b ) {
			echo '<tr><td>' . (int) $b['id'] . '</td><td>' . self::date( $b['created_at'] ) . '</td><td>' . esc_html( $b['method'] ) . '</td><td>' . (int) $b['payouts'] . '</td><td>' . self::money( $b['total'], (string) $b['currency'] ) . '</td><td>' . esc_html( $b['status'] ) . '</td><td class="pagapress-aff-actions">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			if ( 'store_credit' !== $b['method'] ) {
				echo '<a class="button button-small" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=pagapress_aff&do=batch_csv&id=' . (int) $b['id'] ), self::NONCE ) ) . '">' . esc_html__( 'Download CSV', 'pagapress' ) . '</a> ';
			}
			if ( in_array( $b['status'], array( 'draft', 'partial' ), true ) ) {
				echo $this->button( 'batch_paid', array( 'id' => $b['id'] ), __( 'Mark paid', 'pagapress' ), 'button button-small button-primary', __( 'Mark every payout in this batch as paid?', 'pagapress' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
			echo '</td></tr>';
			foreach ( $repo->payouts_for_batch( (int) $b['id'] ) as $p ) {
				$aff = $repo->affiliate( (int) $p['affiliate_id'] );
				echo '<tr class="pagapress-aff-subrow"><td></td><td colspan="2">↳ ' . esc_html( $aff ? $aff['slug'] : '#' . (int) $p['affiliate_id'] ) . ' · ' . esc_html( $p['email'] ) . '</td><td>' . esc_html( $p['provider_ref'] ) . '</td><td>' . self::money( $p['amount'], (string) $p['currency'] ) . '</td><td>' . esc_html( $p['status'] . ( $p['error'] ? ' (' . $p['error'] . ')' : '' ) ) . '</td><td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				if ( in_array( $p['status'], array( 'queued', 'sent' ), true ) ) {
					echo $this->button( 'payout_failed', array( 'id' => $p['id'] ), __( 'Mark failed', 'pagapress' ), 'button button-small', __( 'Unlock these commissions for the next batch?', 'pagapress' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				}
				echo '</td></tr>';
			}
		}
		echo '</tbody></table>';
		echo '<p class="description">' . esc_html__( 'CSV columns (no header row, PayPal Payouts / Mass Pay format): recipient email, amount, currency, unique ID, note.', 'pagapress' ) . '</p>';
	}

	// ---- Reports tab ----------------------------------------------------------------------------------------

	private function tab_reports(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$to   = isset( $_GET['to'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', sanitize_text_field( wp_unslash( $_GET['to'] ) ) ) ? sanitize_text_field( wp_unslash( $_GET['to'] ) ) : gmdate( 'Y-m-d' );
		$from = isset( $_GET['from'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', sanitize_text_field( wp_unslash( $_GET['from'] ) ) ) ? sanitize_text_field( wp_unslash( $_GET['from'] ) ) : gmdate( 'Y-m-d', strtotime( $to . ' -29 days' ) );
		// phpcs:enable
		$repo = $this->s->repo();
		$days = $repo->stats_by_day( $from, $to );
		$sum  = array( 'visits' => 0, 'conversions' => 0, 'revenue' => 0.0, 'commission' => 0.0 );
		foreach ( $days as $d ) {
			foreach ( $sum as $k => $v ) {
				$sum[ $k ] += 'visits' === $k || 'conversions' === $k ? (int) $d[ $k ] : (float) $d[ $k ];
			}
		}
		echo '<form method="get" class="pagapress-aff-filters"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '" /><input type="hidden" name="tab" value="reports" /><label for="pagapress-r-from">' . esc_html__( 'From', 'pagapress' ) . '</label> <input type="date" id="pagapress-r-from" name="from" value="' . esc_attr( $from ) . '" /> <label for="pagapress-r-to">' . esc_html__( 'To', 'pagapress' ) . '</label> <input type="date" id="pagapress-r-to" name="to" value="' . esc_attr( $to ) . '" /> <button class="button">' . esc_html__( 'Show', 'pagapress' ) . '</button></form>';
		$rate = $sum['visits'] > 0 ? round( 100 * $sum['conversions'] / $sum['visits'], 2 ) : 0;
		echo '<div class="pagapress-cards">';
		foreach (
			array(
				array( __( 'Clicks', 'pagapress' ), esc_html( number_format_i18n( $sum['visits'] ) ) ),
				array( __( 'Conversions', 'pagapress' ), esc_html( number_format_i18n( $sum['conversions'] ) . ' (' . $rate . '%)' ) ),
				array( __( 'Referred revenue', 'pagapress' ), self::money( $sum['revenue'] ) ),
				array( __( 'Commissions', 'pagapress' ), self::money( $sum['commission'] ) ),
			) as $card
		) {
			echo '<div class="pagapress-card"><div class="pagapress-card__label">' . esc_html( $card[0] ) . '</div><div class="pagapress-card__value">' . $card[1] . '</div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo '</div>';
		$last = (string) get_option( Ledger::ROLLED_OPT, '' );
		echo '<p class="description">' . esc_html( sprintf( /* translators: %s: date */ __( 'From the daily summary table (last refreshed: %s). Conversions and commissions exclude void/rejected commissions.', 'pagapress' ), '' !== $last ? $last : __( 'never', 'pagapress' ) ) ) . '</p>';
		echo $this->button( 'rollup', array(), __( 'Refresh statistics now', 'pagapress' ), 'button' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

		echo '<h2>' . esc_html__( 'Top affiliates', 'pagapress' ) . '</h2><table class="widefat striped pagapress-aff-table"><thead><tr>';
		foreach ( array( __( 'Affiliate', 'pagapress' ), __( 'Clicks', 'pagapress' ), __( 'Conversions', 'pagapress' ), __( 'Revenue', 'pagapress' ), __( 'Commission', 'pagapress' ) ) as $h ) {
			echo '<th scope="col">' . esc_html( $h ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		$top = $repo->top_affiliates( $from, $to );
		if ( ! $top ) {
			echo '<tr><td colspan="5">' . esc_html__( 'No data for this period.', 'pagapress' ) . '</td></tr>';
		}
		foreach ( $top as $t ) {
			$a = $repo->affiliate( (int) $t['affiliate_id'] );
			echo '<tr><td>' . esc_html( $a ? $a['slug'] : '#' . (int) $t['affiliate_id'] ) . '</td><td>' . (int) $t['visits'] . '</td><td>' . (int) $t['conversions'] . '</td><td>' . self::money( $t['revenue'] ) . '</td><td>' . self::money( $t['commission'] ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo '</tbody></table>';

		echo '<h2>' . esc_html__( 'By day', 'pagapress' ) . '</h2><table class="widefat striped pagapress-aff-table"><thead><tr>';
		foreach ( array( __( 'Day', 'pagapress' ), __( 'Clicks', 'pagapress' ), __( 'Conversions', 'pagapress' ), __( 'Revenue', 'pagapress' ), __( 'Commission', 'pagapress' ) ) as $h ) {
			echo '<th scope="col">' . esc_html( $h ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( array_reverse( $days ) as $d ) {
			echo '<tr><td>' . esc_html( $d['day'] ) . '</td><td>' . (int) $d['visits'] . '</td><td>' . (int) $d['conversions'] . '</td><td>' . self::money( $d['revenue'] ) . '</td><td>' . self::money( $d['commission'] ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo '</tbody></table>';
	}

	// ---- Settings tab ---------------------------------------------------------------------------------------

	private function tab_settings(): void {
		$module = $this->s->module;
		if ( isset( $_GET['saved'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Settings saved.', 'pagapress' ) . '</p></div>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="pagapress-settings-form">';
		wp_nonce_field( 'pagapress_save_settings' );
		echo '<input type="hidden" name="action" value="pagapress_save_settings" /><input type="hidden" name="tab" value="' . esc_attr( Module::ID ) . '" />';
		Fields::render_table( Module::ID, $module->fields(), Settings::module( Module::ID ) );
		submit_button();
		echo '</form>';
	}

	// ---- Actions --------------------------------------------------------------------------------------------

	private function back( string $tab, string $msg, bool $error = false, array $extra = array() ): void {
		wp_safe_redirect( $this->url( array_merge( array( 'tab' => $tab, 'pagapress_msg' => rawurlencode( $msg ), 'pagapress_err' => $error ? 1 : 0 ), $extra ) ) );
		exit;
	}

	public function handle(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Not allowed.', 'pagapress' ), 403 );
		}
		check_admin_referer( self::NONCE );
		$do   = isset( $_REQUEST['do'] ) ? sanitize_key( wp_unslash( $_REQUEST['do'] ) ) : '';
		$id   = isset( $_REQUEST['id'] ) ? absint( $_REQUEST['id'] ) : 0;
		$repo = $this->s->repo();

		switch ( $do ) {
			case 'aff_status':
				$status = isset( $_POST['status'] ) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : '';
				$ok     = $this->s->portal()->change_status( $id, $status );
				$this->back( 'affiliates', $ok ? __( 'Affiliate updated.', 'pagapress' ) : __( 'Nothing changed.', 'pagapress' ), ! $ok );
				break;

			case 'aff_create':
				$raw  = isset( $_POST['user'] ) ? sanitize_text_field( wp_unslash( $_POST['user'] ) ) : '';
				$user = ctype_digit( $raw ) ? get_user_by( 'id', (int) $raw ) : ( is_email( $raw ) ? get_user_by( 'email', $raw ) : get_user_by( 'login', $raw ) );
				if ( ! $user ) {
					$this->back( 'affiliates', __( 'User not found.', 'pagapress' ), true );
				}
				if ( $repo->affiliate_by_user( (int) $user->ID ) ) {
					$this->back( 'affiliates', __( 'This user is already an affiliate.', 'pagapress' ), true );
				}
				$new = $repo->insert_affiliate(
					array(
						'user_id' => (int) $user->ID,
						'slug'    => $repo->unique_slug( (string) $user->user_nicename ),
						'status'  => 'pending',
					)
				);
				$coupon = isset( $_POST['coupon'] ) ? sanitize_text_field( wp_unslash( $_POST['coupon'] ) ) : '';
				if ( $new && '' !== $coupon ) {
					$this->s->link_coupon( $new, $coupon, true );
				}
				if ( $new ) {
					$this->s->portal()->change_status( $new, 'active' );
				}
				$this->back( 'affiliates', $new ? __( 'Affiliate added.', 'pagapress' ) : __( 'Could not add the affiliate.', 'pagapress' ), ! $new, $new ? array( 'edit' => $new ) : array() );
				break;

			case 'aff_save':
				$a = $repo->affiliate( $id );
				if ( ! $a ) {
					$this->back( 'affiliates', __( 'Affiliate not found.', 'pagapress' ), true );
				}
				$type  = isset( $_POST['rate_type'] ) ? sanitize_key( wp_unslash( $_POST['rate_type'] ) ) : '';
				$rate  = isset( $_POST['rate'] ) ? sanitize_text_field( wp_unslash( $_POST['rate'] ) ) : '';
				$slug  = isset( $_POST['slug'] ) ? sanitize_key( wp_unslash( $_POST['slug'] ) ) : $a['slug'];
				$email = isset( $_POST['payout_email'] ) ? sanitize_email( wp_unslash( $_POST['payout_email'] ) ) : '';
				$data  = array(
					'rate_type'    => in_array( $type, array( 'percent', 'flat' ), true ) && is_numeric( $rate ) ? $type : '',
					'rate'         => in_array( $type, array( 'percent', 'flat' ), true ) && is_numeric( $rate ) ? max( 0, (float) $rate ) : null,
					'group_id'     => isset( $_POST['group_id'] ) ? absint( $_POST['group_id'] ) : 0,
					'payout_email' => $email,
					'notes'        => isset( $_POST['notes'] ) ? sanitize_textarea_field( wp_unslash( $_POST['notes'] ) ) : '',
					'slug'         => '' !== $slug ? $repo->unique_slug( $slug, $id ) : $a['slug'],
				);
				$repo->update_affiliate( $id, $data );
				foreach ( isset( $_POST['unlink'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['unlink'] ) ) : array() as $cid ) {
					$this->s->unlink_coupon( $cid );
				}
				$coupon = isset( $_POST['coupon'] ) ? sanitize_text_field( wp_unslash( $_POST['coupon'] ) ) : '';
				$msg    = __( 'Affiliate saved.', 'pagapress' );
				$err    = false;
				if ( '' !== $coupon && ! $this->s->link_coupon( $id, $coupon, ! empty( $_POST['auto_apply'] ) ) ) {
					$msg = __( 'Saved, but the coupon belongs to another affiliate.', 'pagapress' );
					$err = true;
				}
				$this->back( 'affiliates', $msg, $err, array( 'edit' => $id ) );
				break;

			case 'adjust':
				$aid    = isset( $_POST['affiliate_id'] ) ? absint( $_POST['affiliate_id'] ) : 0;
				$amount = isset( $_POST['amount'] ) ? (float) wc_format_decimal( sanitize_text_field( wp_unslash( $_POST['amount'] ) ) ) : 0.0;
				$note   = isset( $_POST['note'] ) ? sanitize_text_field( wp_unslash( $_POST['note'] ) ) : '';
				$ok     = $aid && 0.0 !== $amount && $this->s->ledger()->manual_adjustment( $aid, $amount, $note );
				$this->back( 'affiliates', $ok ? __( 'Adjustment added.', 'pagapress' ) : __( 'Enter a non-zero amount.', 'pagapress' ), ! $ok, array( 'edit' => $aid ) );
				break;

			case 'ref_bulk':
				$to  = isset( $_POST['to'] ) ? sanitize_key( wp_unslash( $_POST['to'] ) ) : '';
				$ids = isset( $_POST['ids'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['ids'] ) ) : array();
				$n   = 0;
				foreach ( $ids as $rid ) {
					if ( $this->s->ledger()->set_status( $rid, $to, ReferralStatus::ACTOR_ADMIN ) ) {
						++$n;
					}
				}
				/* translators: 1: changed, 2: selected */
				$this->back( 'commissions', sprintf( __( '%1$d of %2$d commissions updated.', 'pagapress' ), $n, count( $ids ) ), 0 === $n && $ids );
				break;

			case 'run_approve':
				$n = $this->s->ledger()->approve_due();
				/* translators: %d: count */
				$this->back( 'commissions', sprintf( __( '%d commissions approved.', 'pagapress' ), $n ) );
				break;

			case 'rule_save':
				$scope = isset( $_POST['scope'] ) ? sanitize_key( wp_unslash( $_POST['scope'] ) ) : '';
				if ( ! in_array( $scope, CommissionResolver::SCOPES, true ) || 'global' === $scope ) {
					$this->back( 'rules', __( 'Choose a level.', 'pagapress' ), true );
				}
				$aff_raw = isset( $_POST['affiliate'] ) ? sanitize_key( wp_unslash( $_POST['affiliate'] ) ) : '';
				$aff     = '' !== $aff_raw ? ( $repo->affiliate_by_slug( $aff_raw ) ?: ( ctype_digit( $aff_raw ) ? $repo->affiliate( (int) $aff_raw ) : null ) ) : null;
				$needs   = array(
					'aff'   => in_array( $scope, array( 'affiliate_product', 'affiliate_category', 'affiliate' ), true ),
					'obj'   => in_array( $scope, array( 'affiliate_product', 'affiliate_category', 'product', 'category' ), true ),
					'group' => 'group' === $scope,
				);
				$obj     = isset( $_POST['object_id'] ) ? absint( $_POST['object_id'] ) : 0;
				$group   = isset( $_POST['group_id'] ) ? absint( $_POST['group_id'] ) : 0;
				$exclude = ! empty( $_POST['exclude'] ) && in_array( $scope, array( 'product', 'category' ), true );
				if ( ( $needs['aff'] && ! $aff ) || ( $needs['obj'] && ! $obj ) || ( $needs['group'] && ! $group ) ) {
					$this->back( 'rules', __( 'This level needs an affiliate, a product/category ID or a group.', 'pagapress' ), true );
				}
				$type    = isset( $_POST['rate_type'] ) && 'flat' === $_POST['rate_type'] ? 'flat' : 'percent';
				$applies = isset( $_POST['applies_to'] ) ? sanitize_key( wp_unslash( $_POST['applies_to'] ) ) : 'all';
				$repo->save_rule(
					array(
						'scope'        => $scope,
						'affiliate_id' => $needs['aff'] && $aff ? (int) $aff['id'] : 0,
						'group_id'     => $needs['group'] ? $group : 0,
						'object_id'    => $needs['obj'] ? $obj : 0,
						'rate_type'    => $type,
						'rate'         => isset( $_POST['rate'] ) ? max( 0, (float) wc_format_decimal( sanitize_text_field( wp_unslash( $_POST['rate'] ) ) ) ) : 0,
						'exclude'      => $exclude ? 1 : 0, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- 'exclude' is a commission-rule flag in a plain array, not a WP_Query/get_posts() argument.
						'applies_to'   => in_array( $applies, array( 'all', 'first_order', 'renewal' ), true ) ? $applies : 'all',
						'priority'     => isset( $_POST['priority'] ) ? (int) $_POST['priority'] : 0,
						'active'       => 1,
					)
				);
				do_action( 'pagapress_affiliates_rules_changed' );
				$this->back( 'rules', __( 'Rule added.', 'pagapress' ) );
				break;

			case 'rule_delete':
				$repo->delete_rule( $id );
				do_action( 'pagapress_affiliates_rules_changed' );
				$this->back( 'rules', __( 'Rule deleted.', 'pagapress' ) );
				break;

			case 'group_save':
				$name = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';
				if ( '' === $name ) {
					$this->back( 'rules', __( 'Enter a group name.', 'pagapress' ), true );
				}
				$rate = isset( $_POST['rate'] ) ? sanitize_text_field( wp_unslash( $_POST['rate'] ) ) : '';
				$hold = isset( $_POST['hold_days'] ) ? sanitize_text_field( wp_unslash( $_POST['hold_days'] ) ) : '';
				$repo->save_group(
					array(
						'name'      => $name,
						'rate_type' => isset( $_POST['rate_type'] ) && 'flat' === $_POST['rate_type'] ? 'flat' : 'percent',
						'rate'      => is_numeric( $rate ) ? max( 0, (float) $rate ) : null,
						'hold_days' => is_numeric( $hold ) ? max( 0, (int) $hold ) : null,
					)
				);
				$this->back( 'rules', __( 'Group added.', 'pagapress' ) );
				break;

			case 'group_delete':
				$repo->delete_group( $id );
				$this->back( 'rules', __( 'Group deleted.', 'pagapress' ) );
				break;

			case 'batch_create':
				$method    = isset( $_POST['method'] ) ? sanitize_key( wp_unslash( $_POST['method'] ) ) : 'paypal';
				$threshold = isset( $_POST['threshold'] ) ? (float) wc_format_decimal( sanitize_text_field( wp_unslash( $_POST['threshold'] ) ) ) : null;
				try {
					$res = $this->s->payouts()->create_batch( $method, $threshold );
				} catch ( \Throwable $e ) {
					Services::log( 'Batch failed: ' . $e->getMessage(), 'error' );
					$this->back( 'payouts', __( 'The batch could not be created. Nothing was locked.', 'pagapress' ), true );
				}
				$this->back(
					'payouts',
					$res['batch_id'] ? sprintf( /* translators: 1: batch, 2: count */ __( 'Batch #%1$d created with %2$d payouts.', 'pagapress' ), $res['batch_id'], $res['payouts'] ) : __( 'No affiliate has a balance at or above the minimum.', 'pagapress' ),
					! $res['batch_id']
				);
				break;

			case 'batch_csv':
				$batch = $repo->batch( $id );
				if ( ! $batch ) {
					$this->back( 'payouts', __( 'Batch not found.', 'pagapress' ), true );
				}
				$csv = $this->s->payouts()->csv( $id );
				if ( 'draft' === $batch['status'] ) {
					$repo->update_batch( $id, array( 'status' => 'processing' ) );
				}
				nocache_headers();
				header( 'Content-Type: text/csv; charset=utf-8' );
				header( 'Content-Disposition: attachment; filename="pagapress-affiliate-payouts-' . (int) $id . '.csv"' );
				echo $csv; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV download, cells escaped by PayoutMath::to_csv().
				exit;

			case 'batch_paid':
				$n = $this->s->payouts()->mark_paid( $id );
				/* translators: %d: count */
				$this->back( 'payouts', sprintf( __( '%d payouts marked paid.', 'pagapress' ), $n ) );
				break;

			case 'payout_failed':
				$ok = $this->s->payouts()->mark_failed( $id, __( 'Marked failed by admin', 'pagapress' ) );
				$this->back( 'payouts', $ok ? __( 'Payout marked failed; its commissions are back in the balance.', 'pagapress' ) : __( 'Nothing changed.', 'pagapress' ), ! $ok );
				break;

			case 'rollup':
				$this->s->ledger()->daily();
				$this->back( 'reports', __( 'Statistics refreshed.', 'pagapress' ) );
				break;
		}
		$this->back( 'affiliates', __( 'Unknown action.', 'pagapress' ), true );
	}

	// ---- Order screen ---------------------------------------------------------------------------------------

	public function order_box(): void {
		$screen = function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';
		foreach ( array_unique( array( $screen, 'shop_order' ) ) as $sc ) {
			add_meta_box( 'pagapress-affiliate', __( 'Affiliate', 'pagapress' ), array( $this, 'render_order_box' ), $sc, 'side', 'default' );
		}
	}

	public function render_order_box( $post_or_order ): void {
		$order = $post_or_order instanceof \WC_Order ? $post_or_order : wc_get_order( $post_or_order instanceof \WP_Post ? $post_or_order->ID : 0 );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$meta = $order->get_meta( Services::ORDER_META );
		$ref  = $this->s->repo()->referral_by_order( (int) $order->get_id() );
		wp_nonce_field( 'pagapress_aff_order', 'pagapress_aff_order_nonce' );
		if ( is_array( $meta ) && ! empty( $meta['affiliate_id'] ) ) {
			$aff = $this->s->repo()->affiliate( (int) $meta['affiliate_id'] );
			echo '<p><strong>' . esc_html( $aff ? $this->s->affiliate_name( $aff ) . ' (' . $aff['slug'] . ')' : '#' . (int) $meta['affiliate_id'] ) . '</strong></p><ul>';
			echo '<li>' . esc_html__( 'Medium:', 'pagapress' ) . ' ' . esc_html( (string) $meta['medium'] . ( ! empty( $meta['coupon'] ) ? ' (' . strtoupper( (string) $meta['coupon'] ) . ')' : '' ) ) . '</li>';
			echo '<li>' . esc_html__( 'Visit:', 'pagapress' ) . ' ' . esc_html( ! empty( $meta['visit_id'] ) ? '#' . (int) $meta['visit_id'] : '—' ) . '</li>';
			if ( ! empty( $meta['flags'] ) ) {
				echo '<li>' . esc_html__( 'Flags:', 'pagapress' ) . ' ' . esc_html( implode( ', ', (array) $meta['flags'] ) ) . '</li>';
			}
			if ( $ref ) {
				$labels = ReferralStatus::labels();
				echo '<li>' . esc_html__( 'Commission:', 'pagapress' ) . ' ' . self::money( $ref['amount'], (string) $ref['currency'] ) . ' · ' . esc_html( $labels[ $ref['status'] ] ?? $ref['status'] ) . '</li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo '<li><a href="' . esc_url( $this->url( array( 'tab' => 'commissions', 'order_id' => (int) $order->get_id() ) ) ) . '">' . esc_html__( 'View commission', 'pagapress' ) . '</a></li>';
			}
			echo '</ul>';
		} else {
			$rej = $order->get_meta( '_pagapress_affiliate_rejected' );
			echo '<p>' . esc_html( is_array( $rej ) ? __( 'Self-referral rejected.', 'pagapress' ) : __( 'No affiliate.', 'pagapress' ) ) . '</p>';
		}
		$locked = $ref && ( ReferralStatus::PAID === $ref['status'] || (int) $ref['payout_id'] > 0 );
		if ( ! $locked ) {
			echo '<p><label for="pagapress-aff-assign">' . esc_html__( 'Assign / reassign to affiliate (slug or ID)', 'pagapress' ) . '</label><input type="text" id="pagapress-aff-assign" name="pagapress_aff_assign" class="widefat" value="" /></p>';
		}
	}

	public function save_order_box( $order_id ): void {
		if ( ! isset( $_POST['pagapress_aff_order_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['pagapress_aff_order_nonce'] ) ), 'pagapress_aff_order' ) || ! current_user_can( 'edit_shop_orders' ) ) {
			return;
		}
		$raw = isset( $_POST['pagapress_aff_assign'] ) ? sanitize_key( wp_unslash( $_POST['pagapress_aff_assign'] ) ) : '';
		if ( '' === $raw ) {
			return;
		}
		$aff = $this->s->repo()->affiliate_by_slug( $raw );
		if ( ! $aff && ctype_digit( $raw ) ) {
			$aff = $this->s->repo()->affiliate( (int) $raw );
		}
		$order = wc_get_order( (int) $order_id );
		if ( ! $aff || ! $order instanceof \WC_Order ) {
			return;
		}
		$this->s->attribution()->attribute( $order, 'manual', array( 'affiliate_id' => (int) $aff['id'], 'medium' => 'manual' ) );
		/* translators: %s: affiliate slug */
		$order->add_order_note( sprintf( __( 'Order assigned to affiliate %s by an administrator.', 'pagapress' ), $aff['slug'] ), 0, true );
	}
}
