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

use PagaPress\Admin\Status;
use PagaPress\Decimal;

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
		add_action( 'wp_ajax_pagapress_aff_test', array( $this, 'ajax_test' ) );
		add_action( 'pagapress_admin_enqueue', array( $this, 'enqueue' ) );
		add_action( 'add_meta_boxes', array( $this, 'order_box' ), 30 );
		add_action( 'woocommerce_process_shop_order_meta', array( $this, 'save_order_box' ), 60 );
	}

	public function enqueue( string $hook ): void {
		if ( false !== strpos( $hook, self::SLUG ) ) {
			wp_enqueue_style( 'pagapress-aff-admin', \PagaPress\Assets::url( 'css/affiliates/admin.css' ), array(), \PagaPress\Assets::version( 'css/affiliates/admin.css' ) );
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only chooses which script to load.
			$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'affiliates';
			if ( 'affiliates' === $tab || 'settings' === $tab ) {
				$this->enqueue_test();
			} elseif ( 'rules' === $tab ) {
				\PagaPress\Admin\Fields::enqueue_pickers();
			}
		}
	}

	/** "Test my link" of the status line: the script that reports on return whether the visit was counted. */
	private function enqueue_test(): void {
		$aff = $this->s->repo()->first_active( get_current_user_id() );
		if ( ! $aff ) {
			return;
		}
		$rel = 'js/affiliates/test-link.js';
		wp_enqueue_script( 'pagapress-aff-test', \PagaPress\Assets::url( $rel ), array(), \PagaPress\Assets::version( $rel ), array( 'in_footer' => true ) );
		wp_localize_script(
			'pagapress-aff-test',
			'pagapressAffTest',
			array(
				'url'       => $this->s->link_for( $aff ),
				'affiliate' => (int) $aff['id'],
				'ajax'      => admin_url( 'admin-ajax.php' ),
				'nonce'     => wp_create_nonce( self::NONCE ),
				'checking'  => __( 'Checking…', 'paga' ),
				'failed'    => __( 'Could not check. Reload this page and try again.', 'paga' ),
			)
		);
	}

	/** Was the visit from this computer through the link just opened counted? Reads what a visit always stores. */
	public function ajax_test(): void {
		check_ajax_referer( self::NONCE );
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( null, 403 );
		}
		$aff = $this->s->repo()->affiliate( isset( $_POST['affiliate'] ) ? absint( $_POST['affiliate'] ) : 0 );
		if ( ! $aff ) {
			wp_send_json_error( null, 404 );
		}
		$last    = $this->s->repo()->last_visit( (int) $aff['id'], Fraud::ip_hash( Services::client_ip(), $this->s->secret() ) );
		$age     = '' !== $last ? max( 0, time() - (int) strtotime( $last . ' UTC' ) ) : null;
		$result  = Explain::test_result( $age, isset( $_POST['elapsed'] ) ? absint( $_POST['elapsed'] ) : 0 );
		if ( 'new' === $result ) {
			/* translators: %s: affiliate name */
			$message = sprintf( __( 'It works: the visit was counted for %s. This test is one of their visits, and your own browser now remembers the link.', 'paga' ), $this->s->affiliate_name( $aff ) );
		} elseif ( 'earlier' === $result ) {
			$message = __( 'Your visit from a few minutes ago is counted. A second one is not added so soon.', 'paga' );
		} elseif ( get_current_user_id() === (int) $aff['user_id'] ) {
			$message = __( 'This is your own affiliate link, and your own visits are not counted. Open the link in a private window instead.', 'paga' );
		} elseif ( 'require' === $this->s->opt( 'consent_mode' ) ) {
			$message = __( 'No visit was counted. Accept cookies in your shop first, then test again.', 'paga' );
		} else {
			$message = __( 'No visit was counted. A caching or script delay plugin may be holding back Paga\'s script.', 'paga' );
		}
		wp_send_json_success( array( 'result' => $result, 'message' => $message ) );
	}

	private function url( array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), admin_url( 'admin.php' ) );
	}

	private function tab(): string {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'affiliates'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return in_array( $tab, array( 'affiliates', 'commissions', 'rules', 'payouts', 'reports' ), true ) ? $tab : 'affiliates';
	}

	private static function money( $amount, string $currency = '' ): string {
		return wp_kses_post( wc_price( (float) $amount, $currency ? array( 'currency' => $currency ) : array() ) );
	}

	/** Amounts in several currencies, one after the other. @param array<string,float> $sums Currency => amount. */
	private static function sums( array $sums ): string {
		$some = array_filter( $sums );
		$out  = array();
		foreach ( $some ? $some : array_slice( $sums, 0, 1, true ) as $currency => $amount ) {
			$out[] = self::money( $amount, (string) $currency );
		}
		return implode( ' + ', $out );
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
		$tab = $this->tab();
		// Header and tabs come from the shared admin shell; its Settings tab renders the module settings.
		echo '<div class="pagapress-aff-admin">';
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display-only notices after redirect.
		if ( isset( $_GET['pagapress_msg'] ) ) {
			$err = ! empty( $_GET['pagapress_err'] );
			echo '<div class="notice ' . ( $err ? 'notice-error' : 'notice-success' ) . ' is-dismissible"><p>' . esc_html( sanitize_text_field( wp_unslash( $_GET['pagapress_msg'] ) ) ) . '</p></div>';
		}
		// phpcs:enable
		$flagged = $this->s->repo()->count_referrals( array( 'flagged' => true, 'status' => ReferralStatus::FLAGGED ) );
		if ( $flagged && 'commissions' !== $tab ) {
			/* translators: %d: number of flagged commissions */
			echo '<div class="notice notice-warning inline"><p>' . esc_html( sprintf( _n( '%d commission waits for your check.', '%d commissions wait for your check.', $flagged, 'paga' ), $flagged ) ) . ' <a href="' . esc_url( $this->url( array( 'tab' => 'commissions', 'status' => 'flagged' ) ) ) . '">' . esc_html__( 'Review', 'paga' ) . '</a></p></div>';
		}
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
			''          => __( 'All', 'paga' ),
			'pending'   => __( 'Pending', 'paga' ),
			'active'    => __( 'Active', 'paga' ),
			'suspended' => __( 'Suspended', 'paga' ),
			'rejected'  => __( 'Rejected', 'paga' ),
		);
		Status::render( Status::of( $this->s->module ) );
		echo '<ul class="subsubsub">';
		$i = 0;
		foreach ( $labels as $k => $l ) {
			echo '<li><a href="' . esc_url( $this->url( array( 'tab' => 'affiliates', 'status' => $k ) ) ) . '"' . ( $status === $k ? ' class="current" aria-current="page"' : '' ) . '>' . esc_html( $l ) . ' <span class="count">(' . (int) $counts[ $k ] . ')</span></a>' . ( ++$i < count( $labels ) ? ' |' : '' ) . '</li> '; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo '</ul>';
		echo '<form method="get" class="search-box"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '" /><input type="hidden" name="tab" value="affiliates" /><label class="screen-reader-text" for="pagapress-aff-search">' . esc_html__( 'Search affiliates', 'paga' ) . '</label><input type="search" id="pagapress-aff-search" name="s" value="' . esc_attr( $search ) . '" /> <button class="button">' . esc_html__( 'Search', 'paga' ) . '</button></form>';

		$rows = $repo->list_affiliates( $status, $search, self::PER, ( $paged - 1 ) * self::PER );
		echo '<div class="pagapress-aff-scroll"><table class="widefat striped pagapress-aff-table"><caption class="screen-reader-text">' . esc_html__( 'Affiliates', 'paga' ) . '</caption><thead><tr>';
		foreach ( array( __( 'Affiliate', 'paga' ), __( 'Name in the link', 'paga' ), __( 'Status', 'paga' ), __( 'Rate', 'paga' ), __( 'Coupons', 'paga' ), __( 'Balance', 'paga' ), __( 'Joined', 'paga' ), __( 'Actions', 'paga' ) ) as $h ) {
			echo '<th scope="col">' . esc_html( $h ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		if ( ! $rows ) {
			echo '<tr><td colspan="8">' . esc_html__( 'No affiliates yet. Share your registration page (My Account → Affiliate or the [pagapress_affiliate_register] shortcode), or add one below.', 'paga' ) . '</td></tr>';
		}
		foreach ( $rows as $a ) {
			$coupons = wp_list_pluck( $this->s->coupons_for( (int) $a['id'] ), 'code' );
			$rate    = '' !== (string) $a['rate_type'] && null !== $a['rate'] ? ( 'percent' === $a['rate_type'] ? wc_format_localized_decimal( (float) $a['rate'] ) . '%' : wp_strip_all_tags( wc_price( (float) $a['rate'] ) ) ) : __( 'default', 'paga' );
			echo '<tr><td><a href="' . esc_url( $this->url( array( 'tab' => 'affiliates', 'edit' => (int) $a['id'] ) ) ) . '"><strong>' . esc_html( '' !== (string) $a['display_name'] ? (string) $a['display_name'] : $this->s->affiliate_name( $a ) ) . '</strong></a><br /><span class="description">' . esc_html( '' !== (string) $a['user_email'] ? (string) $a['user_email'] : (string) $a['payout_email'] ) . '</span></td>';
			echo '<td><code>' . esc_html( $a['slug'] ) . '</code></td>';
			echo '<td><span class="pagapress-badge pagapress-aff-badge--' . esc_attr( $a['status'] ) . '">' . esc_html( $labels[ $a['status'] ] ?? $a['status'] ) . '</span></td>';
			echo '<td>' . esc_html( $rate ) . '</td>';
			echo '<td>' . esc_html( $coupons ? strtoupper( implode( ', ', $coupons ) ) : '—' ) . '</td>';
			echo '<td>' . self::sums( $this->s->payouts()->balance( (int) $a['id'] ) ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<td>' . self::date( $a['created_at'] ) . '</td><td class="pagapress-aff-actions">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			if ( 'active' !== $a['status'] ) {
				echo $this->button( 'aff_status', array( 'id' => $a['id'], 'status' => 'active' ), 'pending' === $a['status'] ? __( 'Approve', 'paga' ) : __( 'Activate', 'paga' ), 'button button-small button-primary' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
			if ( 'pending' === $a['status'] ) {
				echo $this->button( 'aff_status', array( 'id' => $a['id'], 'status' => 'rejected' ), __( 'Reject', 'paga' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			} elseif ( 'active' === $a['status'] ) {
				echo $this->button( 'aff_status', array( 'id' => $a['id'], 'status' => 'suspended' ), __( 'Suspend', 'paga' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
			echo ' <a class="button button-small" href="' . esc_url( $this->url( array( 'tab' => 'affiliates', 'edit' => (int) $a['id'] ) ) ) . '">' . esc_html__( 'Edit', 'paga' ) . '</a></td></tr>';
		}
		echo '</tbody></table></div>';
		$this->pager( $counts[ $status ] ?? 0, $paged, array( 'tab' => 'affiliates', 'status' => $status, 's' => $search ) );

		echo '<h2>' . esc_html__( 'Add an affiliate', 'paga' ) . '</h2>';
		$this->form_open( 'aff_create' );
		echo '<table class="form-table" role="presentation"><tr><th scope="row"><label for="pagapress-aff-new-user">' . esc_html__( 'Customer or user', 'paga' ) . '</label></th><td><input type="text" class="regular-text" id="pagapress-aff-new-user" name="user" required /><p class="description">' . esc_html__( 'The email address or username of their account in your shop.', 'paga' ) . '</p></td></tr>';
		echo '<tr><th scope="row"><label for="pagapress-aff-new-coupon">' . esc_html__( 'Coupon code (optional)', 'paga' ) . '</label></th><td><input type="text" class="regular-text" id="pagapress-aff-new-coupon" name="coupon" /><p class="description">' . esc_html(
			sprintf(
				/* translators: %s: discount, for example 10% or $5.00 */
				__( 'An existing coupon is linked to them. A new code is made and takes off %s.', 'paga' ),
				'fixed_cart' === $this->s->opt( 'coupon_type' ) ? wp_strip_all_tags( wc_price( (float) $this->s->opt( 'coupon_amount', 10 ) ) ) : wc_format_localized_decimal( (float) $this->s->opt( 'coupon_amount', 10 ) ) . '%'
			)
		) . '</p></td></tr></table>';
		submit_button( __( 'Add active affiliate', 'paga' ), 'secondary' );
		echo '</form>';
	}

	private function edit_affiliate( int $id ): void {
		$a = $this->s->repo()->affiliate( $id );
		if ( ! $a ) {
			echo '<p>' . esc_html__( 'Affiliate not found.', 'paga' ) . '</p>';
			return;
		}
		$user    = get_userdata( (int) $a['user_id'] );
		$groups  = $this->s->repo()->groups();
		$coupons = $this->s->coupons_for( $id );
		echo '<h2>' . esc_html( $this->s->affiliate_name( $a ) ) . ' <small>(' . esc_html( $user ? $user->user_email : '' ) . ')</small></h2>';
		echo '<p><a href="' . esc_url( $this->url( array( 'tab' => 'affiliates' ) ) ) . '">' . \PagaPress\Admin\Shell::arrow( true ) . ' ' . esc_html__( 'All affiliates', 'paga' ) . '</a> · <a href="' . esc_url( $this->url( array( 'tab' => 'commissions', 'affiliate_id' => $id ) ) ) . '">' . esc_html__( 'Commissions', 'paga' ) . '</a></p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A fixed entity.
		echo '<p>' . esc_html__( 'Referral link:', 'paga' ) . ' <code>' . esc_html( $this->s->link_for( $a ) ) . '</code> · <code>' . esc_html( $this->s->pretty_link( $a ) ) . '</code></p>';
		if ( $a['website'] || $a['promotion'] ) {
			echo '<p><strong>' . esc_html__( 'Application:', 'paga' ) . '</strong> ' . ( $a['website'] ? '<a href="' . esc_url( $a['website'] ) . '" rel="noopener noreferrer" target="_blank">' . esc_html( $a['website'] ) . '</a> — ' : '' ) . esc_html( (string) $a['promotion'] ) . '</p>';
		}
		$this->form_open( 'aff_save', array( 'id' => $id ), 'pagapress-settings-form' );
		echo '<table class="form-table" role="presentation">';
		echo '<tr><th scope="row"><label for="pagapress-aff-slug">' . esc_html__( 'Name in the link', 'paga' ) . '</label></th><td><input type="text" class="regular-text" id="pagapress-aff-slug" name="slug" value="' . esc_attr( $a['slug'] ) . '" pattern="[a-z0-9_-]+" /></td></tr>';
		echo '<tr><th scope="row"><label for="pagapress-aff-rate-type">' . esc_html__( 'Commission is', 'paga' ) . '</label></th><td><select id="pagapress-aff-rate-type" name="rate_type"><option value="">' . esc_html__( 'As the rules and settings say', 'paga' ) . '</option><option value="percent" ' . selected( $a['rate_type'], 'percent', false ) . '>' . esc_html__( 'A percentage of the price', 'paga' ) . '</option><option value="flat" ' . selected( $a['rate_type'], 'flat', false ) . '>' . esc_html__( 'A fixed amount for each item', 'paga' ) . '</option></select> ';
		echo '<span class="pagapress-when' . ( in_array( $a['rate_type'], array( 'percent', 'flat' ), true ) ? '' : ' hide-if-js' ) . '" data-pagapress-when="rate_type" data-pagapress-value="' . esc_attr( (string) wp_json_encode( array( 'percent', 'flat' ) ) ) . '"><label class="screen-reader-text" for="pagapress-aff-rate">' . esc_html__( 'Rate', 'paga' ) . '</label>' . Decimal::box( 'pagapress-aff-rate', 'rate', null === $a['rate'] ? '' : (float) $a['rate'] ) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in box().
		echo '<p class="description">' . esc_html__( 'A rule for this affiliate on one product or category still counts first.', 'paga' ) . '</p></td></tr>';
		echo '<tr><th scope="row"><label for="pagapress-aff-group">' . esc_html__( 'Group', 'paga' ) . '</label></th><td><select id="pagapress-aff-group" name="group_id"><option value="0">—</option>';
		foreach ( $groups as $g ) {
			echo '<option value="' . (int) $g['id'] . '" ' . selected( (int) $a['group_id'], (int) $g['id'], false ) . '>' . esc_html( $g['name'] ) . '</option>';
		}
		echo '</select></td></tr>';
		echo '<tr><th scope="row"><label for="pagapress-aff-payout">' . esc_html__( 'Payout email', 'paga' ) . '</label></th><td><input type="email" class="regular-text" id="pagapress-aff-payout" name="payout_email" value="' . esc_attr( $a['payout_email'] ) . '" /></td></tr>';
		$details = $this->s->payment_details( (int) $a['user_id'] );
		echo '<tr><th scope="row">' . esc_html__( 'How to pay them', 'paga' ) . '</th><td>';
		if ( '' !== $details['text'] ) {
			echo '<p class="pagapress-aff-details" dir="auto">' . nl2br( esc_html( $details['text'] ) ) . '</p>';
		} else {
			echo '<p>' . esc_html__( 'Nothing filled in. They write this on their own affiliate page.', 'paga' ) . '</p>';
		}
		if ( $details['changed'] ) {
			/* translators: %s: date and time */
			echo '<p class="description">' . esc_html( sprintf( __( 'Last changed on %s.', 'paga' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $details['changed'] ) ) ) . '</p>';
		}
		echo '</td></tr>';
		echo '<tr><th scope="row"><label for="pagapress-aff-coupon">' . esc_html__( 'Link a coupon', 'paga' ) . '</label></th><td><input type="text" class="regular-text" id="pagapress-aff-coupon" name="coupon" value="" /> <label><input type="checkbox" name="auto_apply" value="1" checked /> ' . esc_html__( 'Add it by itself for visitors who come through their link', 'paga' ) . '</label>';
		if ( $coupons ) {
			echo '<ul>';
			foreach ( $coupons as $c ) {
				echo '<li><code>' . esc_html( strtoupper( $c['code'] ) ) . '</code> ' . ( $c['auto_apply'] ? esc_html__( '(added by itself)', 'paga' ) : '' ) . ' <label><input type="checkbox" name="unlink[]" value="' . (int) $c['id'] . '" /> ' . esc_html__( 'unlink', 'paga' ) . '</label></li>';
			}
			echo '</ul>';
		}
		echo '</td></tr>';
		echo '<tr><th scope="row"><label for="pagapress-aff-notes">' . esc_html__( 'Private notes', 'paga' ) . '</label></th><td><textarea class="large-text" rows="3" id="pagapress-aff-notes" name="notes">' . esc_textarea( (string) $a['notes'] ) . '</textarea></td></tr>';
		echo '</table>';
		submit_button( __( 'Save affiliate', 'paga' ) );
		echo '</form>';

		echo '<h3>' . esc_html__( 'Correct the balance', 'paga' ) . '</h3>';
		echo '<p>' . esc_html__( 'Balance now:', 'paga' ) . ' ' . self::sums( $this->s->payouts()->balance( $id ) ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		$this->form_open( 'adjust', array( 'affiliate_id' => $id ) );
		echo '<p><label for="pagapress-aff-adj">' . esc_html__( 'Amount (with a minus to take off)', 'paga' ) . '</label> ' . Decimal::box( 'pagapress-aff-adj', 'amount', '', 'required', true ) . ' <label for="pagapress-aff-adj-note">' . esc_html__( 'Note', 'paga' ) . '</label> <input type="text" id="pagapress-aff-adj-note" name="note" class="regular-text" /> <button class="button">' . esc_html__( 'Save correction', 'paga' ) . '</button></p></form>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in box().
		$adj = $this->s->repo()->adjustments_for_affiliate( $id, 20 );
		if ( $adj ) {
			echo '<div class="pagapress-aff-scroll"><table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Date', 'paga' ) . '</th><th scope="col">' . esc_html__( 'Type', 'paga' ) . '</th><th scope="col">' . esc_html__( 'Amount', 'paga' ) . '</th><th scope="col">' . esc_html__( 'Note', 'paga' ) . '</th><th scope="col">' . esc_html__( 'Payout', 'paga' ) . '</th></tr></thead><tbody>';
			foreach ( $adj as $x ) {
				echo '<tr><td>' . self::date( $x['created_at'] ) . '</td><td>' . esc_html( Explain::adjustment_label( (string) $x['type'], (float) $x['amount'] ) ) . '</td><td>' . self::money( $x['amount'], (string) $x['currency'] ) . '</td><td>' . esc_html( $x['note'] ) . '</td><td>' . ( (int) $x['payout_id'] ? '#' . (int) $x['payout_id'] : '—' ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
			echo '</tbody></table></div>';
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
			'affiliate_id' => isset( $_GET['affiliate_id'] ) ? absint( $_GET['affiliate_id'] ) : 0, // From links; people type a name.
			'from'         => isset( $_GET['from'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', sanitize_text_field( wp_unslash( $_GET['from'] ) ) ) ? sanitize_text_field( wp_unslash( $_GET['from'] ) ) : '',
			'to'           => isset( $_GET['to'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', sanitize_text_field( wp_unslash( $_GET['to'] ) ) ) ? sanitize_text_field( wp_unslash( $_GET['to'] ) ) : '',
			'order_id'     => isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0,
		);
		$who   = isset( $_GET['affiliate'] ) ? sanitize_text_field( wp_unslash( $_GET['affiliate'] ) ) : '';
		$paged = max( 1, isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1 );
		// phpcs:enable
		$chosen = '' !== $who ? $this->find_affiliate( $who ) : ( $f['affiliate_id'] ? $this->s->repo()->affiliate( $f['affiliate_id'] ) : null );
		if ( '' !== $who ) {
			$f['affiliate_id'] = $chosen ? (int) $chosen['id'] : -1; // Nobody by that name: no commissions, instead of all.
		}
		$labels = ReferralStatus::labels();
		echo '<form method="get" class="pagapress-aff-filters"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '" /><input type="hidden" name="tab" value="commissions" />';
		echo '<label for="pagapress-aff-f-status">' . esc_html__( 'Status', 'paga' ) . '</label> <select id="pagapress-aff-f-status" name="status"><option value="">' . esc_html__( 'All', 'paga' ) . '</option>';
		foreach ( $labels as $k => $l ) {
			echo '<option value="' . esc_attr( $k ) . '" ' . selected( $f['status'], $k, false ) . '>' . esc_html( $l ) . '</option>';
		}
		echo '</select> <label for="pagapress-aff-f-aff">' . esc_html__( 'Affiliate', 'paga' ) . '</label> ';
		$this->affiliate_box( 'pagapress-aff-f-aff', 'affiliate', $chosen ? (string) $chosen['slug'] : $who, '' );
		echo ' <label for="pagapress-aff-f-order">' . esc_html__( 'Order', 'paga' ) . '</label> <input type="number" class="small-text" id="pagapress-aff-f-order" name="order_id" value="' . esc_attr( $f['order_id'] ? (string) $f['order_id'] : '' ) . '" />';
		echo ' <label for="pagapress-aff-f-from">' . esc_html__( 'From', 'paga' ) . '</label> <input type="date" id="pagapress-aff-f-from" name="from" value="' . esc_attr( $f['from'] ) . '" /> <label for="pagapress-aff-f-to">' . esc_html__( 'To', 'paga' ) . '</label> <input type="date" id="pagapress-aff-f-to" name="to" value="' . esc_attr( $f['to'] ) . '" /> <button class="button">' . esc_html__( 'Filter', 'paga' ) . '</button>';
		echo ' <a class="button" href="' . esc_url( $this->url( array( 'tab' => 'commissions', 'status' => 'flagged' ) ) ) . '">' . esc_html__( 'Show those to check', 'paga' ) . '</a></form>';

		$total = $this->s->repo()->count_referrals( $f );
		$rows  = $this->s->repo()->list_referrals( $f, self::PER, ( $paged - 1 ) * self::PER );
		$this->form_open( 'ref_bulk' );
		echo '<p><label class="screen-reader-text" for="pagapress-aff-bulk">' . esc_html__( 'Bulk action', 'paga' ) . '</label><select id="pagapress-aff-bulk" name="to"><option value="approved">' . esc_html__( 'Approve', 'paga' ) . '</option><option value="flagged">' . esc_html__( 'Hold for checking', 'paga' ) . '</option><option value="pending">' . esc_html__( 'Back to pending', 'paga' ) . '</option><option value="rejected">' . esc_html__( 'Reject', 'paga' ) . '</option></select> <button class="button">' . esc_html__( 'Apply to selected', 'paga' ) . '</button></p>';
		echo '<div class="pagapress-aff-scroll"><table class="widefat striped pagapress-aff-table"><caption class="screen-reader-text">' . esc_html__( 'Commissions', 'paga' ) . '</caption><thead><tr><td class="check-column"><span class="screen-reader-text">' . esc_html__( 'Select', 'paga' ) . '</span></td>';
		foreach ( array( __( 'Date', 'paga' ), __( 'Order', 'paga' ), __( 'Affiliate', 'paga' ), __( 'Came through', 'paga' ), __( 'Order total', 'paga' ), __( 'Commission', 'paga' ), __( 'Status', 'paga' ), __( 'Payable from', 'paga' ), __( 'Please check', 'paga' ) ) as $h ) {
			echo '<th scope="col">' . esc_html( $h ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		if ( ! $rows ) {
			echo '<tr><td colspan="10">' . esc_html__( 'No commissions match.', 'paga' ) . '</td></tr>';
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
			echo '<tr><th scope="row" class="check-column"><label class="screen-reader-text" for="pagapress-ref-' . (int) $r['id'] . '">' . esc_html__( 'Select', 'paga' ) . '</label><input type="checkbox" id="pagapress-ref-' . (int) $r['id'] . '" name="ids[]" value="' . (int) $r['id'] . '" /></th>';
			echo '<td>' . self::date( $r['created_at'] ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<td>' . ( $order ? '<a href="' . esc_url( $order->get_edit_order_url() ) . '">#' . esc_html( $order->get_order_number() ) . '</a> <span class="description">' . esc_html( wc_get_order_status_name( $order->get_status() ) ) . '</span>' : '#' . (int) $r['order_id'] ) . '</td>';
			echo '<td>' . ( $aff ? '<a href="' . esc_url( $this->url( array( 'tab' => 'affiliates', 'edit' => $aid ) ) ) . '">' . esc_html( $this->s->affiliate_name( $aff ) ) . '</a>' : '#' . (int) $aid ) . '</td>';
			echo '<td>' . esc_html( Explain::medium_label( (string) $r['medium'], (string) $r['coupon_code'] ) ) . '</td>';
			echo '<td>' . self::money( $r['order_total'], (string) $r['currency'] ) . '</td><td>' . $amt . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<td><span class="pagapress-badge pagapress-aff-badge--' . esc_attr( $r['status'] ) . '">' . esc_html( $labels[ $r['status'] ] ?? $r['status'] ) . '</span>' . ( (int) $r['payout_id'] ? ' <span class="description">' . esc_html( sprintf( /* translators: %d: number of a payout */ __( 'payout %d', 'paga' ), (int) $r['payout_id'] ) ) . '</span>' : '' ) . '</td>';
			echo '<td>' . self::date( $r['hold_until'] ) . '</td><td>' . esc_html( $r['flags'] ? implode( ', ', array_map( array( Explain::class, 'flag_text' ), Fraud::flags( $r['flags'] ) ) ) : '—' ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo '</tbody></table></div></form>';
		$this->pager( $total, $paged, array_merge( array( 'tab' => 'commissions' ), array_filter( $f ) ) );
		echo '<p class="description">' . esc_html__( 'A pending commission is approved by itself once the order is paid and the days of "Payable after" are over (checked every hour). One to check always waits for you. A paid one never changes: after a refund, the amount is taken off the next payout.', 'paga' ) . '</p>';
		echo $this->button( 'run_approve', array(), __( 'Approve what is due now', 'paga' ), 'button' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	// ---- Rules tab ------------------------------------------------------------------------------------------

	/** "10%", or an amount "for each item". */
	private static function rate_text( string $type, float $rate ): string {
		if ( 'percent' === $type ) {
			return wc_format_localized_decimal( $rate ) . '%';
		}
		/* translators: %s: amount of money */
		return sprintf( __( '%s for each item', 'paga' ), wp_strip_all_tags( wc_price( $rate ) ) );
	}

	/** Opens a table row that only shows while a select of the same form has one of these values (admin.js). */
	private static function row_when( string $select, array $values, bool $now = false ): void {
		echo '<tr class="pagapress-when' . ( $now ? '' : ' hide-if-js' ) . '" data-pagapress-when="' . esc_attr( $select ) . '" data-pagapress-value="' . esc_attr( wp_json_encode( $values ) ) . '">';
	}

	/** A text box for one affiliate. It suggests the newest ones by name while typing. */
	private function affiliate_box( string $id, string $name, string $value = '', string $css = 'regular-text' ): void {
		echo '<input type="text" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" class="' . esc_attr( $css ) . '" value="' . esc_attr( $value ) . '" list="' . esc_attr( $id ) . '-list" autocomplete="off" placeholder="' . esc_attr__( 'Name in the link, or email address', 'paga' ) . '" />';
		echo '<datalist id="' . esc_attr( $id ) . '-list">';
		foreach ( $this->s->repo()->list_affiliates( '', '', 200 ) as $a ) {
			echo '<option value="' . esc_attr( $a['slug'] ) . '">' . esc_html( '' !== (string) $a['display_name'] ? (string) $a['display_name'] : $this->s->affiliate_name( $a ) ) . '</option>';
		}
		echo '</datalist>';
	}

	/** An affiliate by the name in their link, their number, or the email address or login of their account. */
	private function find_affiliate( string $text ): ?array {
		$text = trim( $text );
		if ( '' === $text ) {
			return null;
		}
		$repo = $this->s->repo();
		$aff  = $repo->affiliate_by_slug( strtolower( $text ) );
		if ( ! $aff && ctype_digit( $text ) ) {
			$aff = $repo->affiliate( (int) $text );
		}
		if ( ! $aff ) {
			$user = get_user_by( is_email( $text ) ? 'email' : 'login', $text );
			$aff  = $user ? $repo->affiliate_by_user( (int) $user->ID ) : null;
		}
		return $aff;
	}

	private function tab_rules(): void {
		$repo = $this->s->repo();
		echo '<p>' . wp_kses(
			sprintf(
				/* translators: 1: commission, for example 10%; 2: opening link tag; 3: closing link tag */
				__( 'Every affiliate earns %1$s (see %2$sSettings%3$s). Add a rule where it should be different.', 'paga' ),
				'<strong>' . esc_html( self::rate_text( (string) $this->s->opt( 'rate_type' ), (float) $this->s->opt( 'rate' ) ) ) . '</strong>',
				'<a href="' . esc_url( $this->url( array( 'tab' => 'settings' ) ) ) . '">',
				'</a>'
			),
			array(
				'strong' => array(),
				'a'      => array( 'href' => array() ),
			)
		) . '</p>';
		$orders = array(
			'all'         => __( 'All orders', 'paga' ),
			'first_order' => __( 'The first order of a customer', 'paga' ),
			'renewal'     => __( 'Subscription renewals', 'paga' ),
		);
		$rules  = $repo->all_rules();
		echo '<div class="pagapress-aff-scroll"><table class="widefat striped pagapress-aff-table"><caption class="screen-reader-text">' . esc_html__( 'Commission rules', 'paga' ) . '</caption><thead><tr>';
		foreach ( array( __( 'For', 'paga' ), __( 'On', 'paga' ), __( 'Commission', 'paga' ), __( 'Orders', 'paga' ), __( 'Priority', 'paga' ), __( 'Actions', 'paga' ) ) as $h ) {
			echo '<th scope="col">' . esc_html( $h ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		if ( ! $rules ) {
			echo '<tr><td colspan="6">' . esc_html__( 'No rules yet.', 'paga' ) . '</td></tr>';
		}
		foreach ( $rules as $r ) {
			$who = __( 'Every affiliate', 'paga' );
			$on  = __( 'Everything', 'paga' );
			/* translators: %d: number of something that no longer exists */
			$gone = __( 'Deleted (#%d)', 'paga' );
			if ( 0 === strpos( (string) $r['scope'], 'affiliate' ) ) {
				$aff = $repo->affiliate( (int) $r['affiliate_id'] );
				$who = $aff ? $this->s->affiliate_name( $aff ) : sprintf( $gone, (int) $r['affiliate_id'] );
			} elseif ( 'group' === $r['scope'] ) {
				$group = $repo->group( (int) $r['group_id'] );
				/* translators: %s: name of a group of affiliates */
				$who = $group ? sprintf( __( 'Group %s', 'paga' ), $group['name'] ) : sprintf( $gone, (int) $r['group_id'] );
			}
			if ( in_array( $r['scope'], array( 'product', 'affiliate_product' ), true ) ) {
				$product = wc_get_product( (int) $r['object_id'] );
				$on      = $product ? $product->get_formatted_name() : sprintf( $gone, (int) $r['object_id'] );
			} elseif ( in_array( $r['scope'], array( 'category', 'affiliate_category' ), true ) ) {
				$term = get_term( (int) $r['object_id'], 'product_cat' );
				/* translators: %s: name of a product category */
				$on = $term instanceof \WP_Term ? sprintf( __( 'Category %s', 'paga' ), $term->name ) : sprintf( $gone, (int) $r['object_id'] );
			}
			$none = (int) $r['exclude'] || (float) $r['rate'] <= 0;
			echo '<tr><td>' . esc_html( $who ) . ( (int) $r['active'] ? '' : ' <span class="description">' . esc_html__( '(off)', 'paga' ) . '</span>' ) . '</td><td>' . esc_html( wp_strip_all_tags( $on ) ) . '</td>';
			echo '<td>' . esc_html( $none ? __( 'No commission', 'paga' ) : self::rate_text( (string) $r['rate_type'], (float) $r['rate'] ) ) . '</td>';
			echo '<td>' . esc_html( $orders[ $r['applies_to'] ] ?? $r['applies_to'] ) . '</td><td>' . (int) $r['priority'] . '</td><td>';
			echo $this->button( 'rule_delete', array( 'id' => $r['id'] ), __( 'Delete', 'paga' ), 'button button-small button-link-delete', __( 'Delete this rule?', 'paga' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '</td></tr>';
		}
		echo '</tbody></table></div>';

		echo '<details class="pagapress-fold"><summary><span class="pagapress-fold__title">' . esc_html__( 'Which one counts when several fit', 'paga' ) . '</span></summary>';
		echo '<p>' . esc_html__( 'The first that fits, in this order:', 'paga' ) . '</p><ol>';
		foreach (
			array(
				__( 'A product or category without commission: nobody earns on it.', 'paga' ),
				__( 'One affiliate, on one product.', 'paga' ),
				__( 'One affiliate, on one category.', 'paga' ),
				__( 'One affiliate.', 'paga' ),
				__( 'A group of affiliates.', 'paga' ),
				__( 'Every affiliate, on one product.', 'paga' ),
				__( 'Every affiliate, on one category.', 'paga' ),
				__( 'The commission from the settings.', 'paga' ),
			) as $line
		) {
			echo '<li>' . esc_html( $line ) . '</li>';
		}
		echo '</ol><p>' . esc_html__( 'A subcategory goes before its parent. After that, the higher priority goes first. A product (tab "Affiliates") and a category can also have a commission of their own.', 'paga' ) . '</p></details>';

		echo '<h2>' . esc_html__( 'Add a rule', 'paga' ) . '</h2>';
		$this->form_open( 'rule_save', array(), 'pagapress-settings-form' );
		echo '<table class="form-table" role="presentation">';
		echo '<tr><th scope="row"><label for="pagapress-rule-scope">' . esc_html__( 'For', 'paga' ) . '</label></th><td><select id="pagapress-rule-scope" name="scope">';
		foreach (
			array(
				'affiliate'          => __( 'One affiliate', 'paga' ),
				'affiliate_product'  => __( 'One affiliate, on one product', 'paga' ),
				'affiliate_category' => __( 'One affiliate, on one category', 'paga' ),
				'group'              => __( 'A group of affiliates', 'paga' ),
				'product'            => __( 'Every affiliate, on one product', 'paga' ),
				'category'           => __( 'Every affiliate, on one category', 'paga' ),
			) as $k => $l
		) {
			echo '<option value="' . esc_attr( $k ) . '">' . esc_html( $l ) . '</option>';
		}
		echo '</select></td></tr>';
		self::row_when( 'scope', array( 'affiliate', 'affiliate_product', 'affiliate_category' ), true );
		echo '<th scope="row"><label for="pagapress-rule-aff">' . esc_html__( 'Affiliate', 'paga' ) . '</label></th><td>';
		$this->affiliate_box( 'pagapress-rule-aff', 'affiliate' );
		echo '</td></tr>';
		self::row_when( 'scope', array( 'group' ) );
		echo '<th scope="row"><label for="pagapress-rule-group">' . esc_html__( 'Group', 'paga' ) . '</label></th><td><select id="pagapress-rule-group" name="group_id"><option value="0">' . esc_html__( 'Choose a group', 'paga' ) . '</option>';
		foreach ( $repo->groups() as $g ) {
			echo '<option value="' . (int) $g['id'] . '">' . esc_html( $g['name'] ) . '</option>';
		}
		echo '</select></td></tr>';
		self::row_when( 'scope', array( 'affiliate_product', 'product' ) );
		echo '<th scope="row"><label for="pagapress-rule-product">' . esc_html__( 'Product', 'paga' ) . '</label></th><td>';
		\PagaPress\Admin\Fields::render_picker( 'product', 'pagapress-rule-product', 'product_id', 0, array( 'variations' => true ) );
		echo '</td></tr>';
		self::row_when( 'scope', array( 'affiliate_category', 'category' ) );
		echo '<th scope="row"><label for="pagapress-rule-category">' . esc_html__( 'Category', 'paga' ) . '</label></th><td>';
		\PagaPress\Admin\Fields::render_picker( 'categories', 'pagapress-rule-category', 'category_id', 0, array( 'single' => true ) );
		echo '</td></tr>';
		echo '<tr><th scope="row"><label for="pagapress-rule-type">' . esc_html__( 'Commission is', 'paga' ) . '</label></th><td><select id="pagapress-rule-type" name="rate_type"><option value="percent">' . esc_html__( 'A percentage of the price', 'paga' ) . '</option><option value="flat">' . esc_html__( 'A fixed amount for each item', 'paga' ) . '</option><option value="none">' . esc_html__( 'No commission', 'paga' ) . '</option></select></td></tr>';
		self::row_when( 'rate_type', array( 'percent', 'flat' ), true );
		echo '<th scope="row"><label for="pagapress-rule-rate">' . esc_html__( 'Rate', 'paga' ) . '</label></th><td>' . Decimal::box( 'pagapress-rule-rate', 'rate', '' ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in box().
		echo '<tr><th scope="row"><label for="pagapress-rule-applies">' . esc_html__( 'Orders', 'paga' ) . '</label></th><td><select id="pagapress-rule-applies" name="applies_to">';
		foreach ( $orders as $k => $l ) {
			echo '<option value="' . esc_attr( $k ) . '">' . esc_html( $l ) . '</option>';
		}
		echo '</select></td></tr>';
		echo '<tr><th scope="row"><label for="pagapress-rule-prio">' . esc_html__( 'Priority', 'paga' ) . '</label></th><td><input type="number" id="pagapress-rule-prio" name="priority" value="0" class="small-text" /><p class="description">' . esc_html__( 'Only for two rules of the same kind that both fit: the higher number counts.', 'paga' ) . '</p></td></tr>';
		echo '</table>';
		submit_button( __( 'Add rule', 'paga' ), 'secondary' );
		echo '</form>';

		echo '<h2>' . esc_html__( 'Groups', 'paga' ) . '</h2>';
		echo '<p>' . esc_html__( 'Affiliates in a group share a commission. You choose the group on the page of the affiliate.', 'paga' ) . '</p>';
		echo '<div class="pagapress-aff-scroll"><table class="widefat striped pagapress-aff-table"><caption class="screen-reader-text">' . esc_html__( 'Groups', 'paga' ) . '</caption><thead><tr>';
		foreach ( array( __( 'Name', 'paga' ), __( 'Commission', 'paga' ), __( 'Payable after', 'paga' ), __( 'Actions', 'paga' ) ) as $h ) {
			echo '<th scope="col">' . esc_html( $h ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		$groups = $repo->groups();
		if ( ! $groups ) {
			echo '<tr><td colspan="4">' . esc_html__( 'No groups yet.', 'paga' ) . '</td></tr>';
		}
		$as_set = __( 'as in the settings', 'paga' );
		foreach ( $groups as $g ) {
			$rate = null === $g['rate'] ? $as_set : self::rate_text( (string) $g['rate_type'], (float) $g['rate'] );
			/* translators: %d: number of days */
			$hold = null === $g['hold_days'] ? $as_set : sprintf( _n( '%d day', '%d days', (int) $g['hold_days'], 'paga' ), (int) $g['hold_days'] );
			echo '<tr><td>' . esc_html( $g['name'] ) . '</td><td>' . esc_html( $rate ) . '</td><td>' . esc_html( $hold ) . '</td><td>' . $this->button( 'group_delete', array( 'id' => $g['id'] ), __( 'Delete', 'paga' ), 'button button-small button-link-delete', __( 'Delete this group?', 'paga' ) ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo '</tbody></table></div>';
		echo '<h3>' . esc_html__( 'Add a group', 'paga' ) . '</h3>';
		$this->form_open( 'group_save' );
		echo '<table class="form-table" role="presentation">';
		echo '<tr><th scope="row"><label for="pagapress-g-name">' . esc_html__( 'Name', 'paga' ) . '</label></th><td><input type="text" id="pagapress-g-name" name="name" class="regular-text" required /></td></tr>';
		echo '<tr><th scope="row"><label for="pagapress-g-type">' . esc_html__( 'Commission is', 'paga' ) . '</label></th><td><select id="pagapress-g-type" name="rate_type"><option value="percent">' . esc_html__( 'A percentage of the price', 'paga' ) . '</option><option value="flat">' . esc_html__( 'A fixed amount for each item', 'paga' ) . '</option></select></td></tr>';
		echo '<tr><th scope="row"><label for="pagapress-g-rate">' . esc_html__( 'Rate', 'paga' ) . '</label></th><td>' . Decimal::box( 'pagapress-g-rate', 'rate', '' ) . '<p class="description">' . esc_html__( 'Leave empty to use the one from the settings.', 'paga' ) . '</p></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in box().
		echo '<tr><th scope="row"><label for="pagapress-g-hold">' . esc_html__( 'Payable after', 'paga' ) . '</label></th><td><input type="number" min="0" id="pagapress-g-hold" name="hold_days" class="small-text" /> ' . esc_html__( 'days', 'paga' ) . '<p class="description">' . esc_html__( 'Leave empty to use the one from the settings.', 'paga' ) . '</p></td></tr>';
		echo '</table>';
		submit_button( __( 'Add group', 'paga' ), 'secondary' );
		echo '</form>';
	}

	// ---- Payouts tab ----------------------------------------------------------------------------------------

	private function tab_payouts(): void {
		$repo     = $this->s->repo();
		$min      = (float) $this->s->opt( 'min_payout', 50 );
		$inactive = $repo->not_active();
		$ready    = array();
		$held     = array();
		$people   = array();
		$stopped  = array();
		$small    = array();
		foreach ( PayoutMath::by_currency( $repo->balance_rows(), $this->s->currency() ) as $currency => $rows ) {
			$balances  = PayoutMath::balances( $rows, $this->s->decimals() );
			$eligible  = PayoutMath::eligible( $balances, $min );
			$left_out  = array_intersect_key( $eligible, $inactive );
			$eligible  = array_diff_key( $eligible, $inactive );
			$people   += $eligible;
			$stopped  += $left_out;
			$small    += array_filter( $balances, static function ( $b ) use ( $min ) { return $b > 0 && $b + 0.000001 < $min; } );
			$ready[ $currency ] = array_sum( $eligible );
			$held[ $currency ]  = array_sum( $left_out );
		}
		$waiting = count( array_diff_key( $small, $people, $stopped ) );
		echo '<div class="pagapress-cards"><div class="pagapress-card"><div class="pagapress-card__label">' . esc_html__( 'Ready to pay', 'paga' ) . '</div><div class="pagapress-card__value">' . self::sums( $ready ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		/* translators: 1: number of affiliates; 2: amount of money */
		echo '<p class="description">' . wp_kses_post( sprintf( _n( 'To %1$d affiliate with at least %2$s', 'To %1$d affiliates with at least %2$s', count( $people ), 'paga' ), count( $people ), count( $ready ) > 1 ? wc_format_localized_decimal( (string) $min ) : self::money( $min ) ) ) . '</p>';
		if ( $waiting > 0 ) {
			/* translators: %d: number of affiliates */
			echo '<p class="description">' . esc_html( sprintf( _n( '%d more has a smaller balance', '%d more have a smaller balance', $waiting, 'paga' ), $waiting ) ) . '</p>';
		}
		echo '</div></div>';

		echo '<h2>' . esc_html__( 'Make a payout list', 'paga' ) . '</h2>';
		$this->form_open( 'batch_create' );
		echo '<p><label for="pagapress-b-method">' . esc_html__( 'Pay by', 'paga' ) . '</label> <select id="pagapress-b-method" name="method">';
		foreach ( Payouts::METHODS as $m ) {
			echo '<option value="' . esc_attr( $m ) . '">' . esc_html( Explain::method_label( $m, true ) ) . '</option>';
		}
		echo '</select> <label for="pagapress-b-min">' . esc_html__( 'to everybody with at least', 'paga' ) . '</label> ' . Decimal::box( 'pagapress-b-min', 'threshold', $min ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in box().
		if ( count( $ready ) > 1 ) {
			echo ' <label class="screen-reader-text" for="pagapress-b-currency">' . esc_html__( 'Currency', 'paga' ) . '</label><select id="pagapress-b-currency" name="currency">';
			foreach ( array_keys( $ready ) as $currency ) {
				echo '<option value="' . esc_attr( $currency ) . '">' . esc_html( $currency ) . '</option>';
			}
			echo '</select>';
		}
		echo ' <button class="button button-primary">' . esc_html__( 'Make the list', 'paga' ) . '</button></p>';
		if ( $stopped ) {
			/* translators: 1: number of affiliates; 2: amount of money */
			echo '<p><label><input type="checkbox" name="not_active" value="1" /> ' . wp_kses_post( sprintf( _n( 'Also pay %1$d affiliate who is suspended or not approved (%2$s)', 'Also pay %1$d affiliates who are suspended or not approved (%2$s)', count( $stopped ), 'paga' ), count( $stopped ), self::sums( $held ) ) ) . '</label></p>';
		}
		if ( count( $ready ) > 1 ) {
			echo '<p class="description">' . esc_html__( 'Some orders were paid in another currency. Each currency gets its own list. Store credit is only possible in the currency of your shop.', 'paga' ) . '</p>';
		}
		echo '<p class="description">' . esc_html__( 'It has every approved commission that is not paid yet, minus what was taken back after refunds. What is on a list cannot get on another one, so nothing is paid twice.', 'paga' ) . '</p></form>';

		echo '<h2>' . esc_html__( 'Payout lists', 'paga' ) . '</h2>';
		$batches    = $repo->batches();
		$selectable = 0;
		echo '<div class="pagapress-aff-scroll"><table class="widefat striped pagapress-aff-table"><caption class="screen-reader-text">' . esc_html__( 'Payout lists', 'paga' ) . '</caption><thead><tr>';
		foreach ( array( __( 'List', 'paga' ), __( 'Made on', 'paga' ), __( 'Pay by', 'paga' ), __( 'Affiliates', 'paga' ), __( 'Total', 'paga' ), __( 'Status', 'paga' ), __( 'Actions', 'paga' ) ) as $h ) {
			echo '<th scope="col">' . esc_html( $h ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		if ( ! $batches ) {
			echo '<tr><td colspan="7">' . esc_html__( 'No payout lists yet.', 'paga' ) . '</td></tr>';
		}
		foreach ( $batches as $b ) {
			echo '<tr><td>#' . (int) $b['id'] . '</td><td>' . self::date( $b['created_at'] ) . '</td><td>' . esc_html( Explain::method_label( (string) $b['method'] ) ) . '</td><td>' . (int) $b['payouts'] . '</td><td>' . self::money( $b['total'], (string) $b['currency'] ) . '</td><td>' . esc_html( Explain::batch_label( (string) $b['status'] ) ) . '</td><td class="pagapress-aff-actions">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			if ( 'store_credit' !== $b['method'] ) {
				echo '<a class="button button-small" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=pagapress_aff&do=batch_csv&id=' . (int) $b['id'] ), self::NONCE ) ) . '">' . esc_html__( 'Download the file', 'paga' ) . '</a> ';
			}
			if ( PayoutMath::can_mark_paid( (string) $b['status'] ) ) {
				echo $this->button( 'batch_paid', array( 'id' => $b['id'] ), __( 'Mark as paid', 'paga' ), 'button button-small button-primary', __( 'Mark everything on this list as paid?', 'paga' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
			echo '</td></tr>';
			foreach ( $repo->payouts_for_batch( (int) $b['id'] ) as $p ) {
				$aff  = $repo->affiliate( (int) $p['affiliate_id'] );
				$name = $aff ? $this->s->affiliate_name( $aff ) : '#' . (int) $p['affiliate_id'];
				$open = in_array( $p['status'], array( 'queued', 'sent' ), true );
				echo '<tr class="pagapress-aff-subrow"><td>';
				if ( $open && 'store_credit' !== $p['method'] ) {
					++$selectable;
					/* translators: %s: affiliate */
					echo '<input type="checkbox" form="pagapress-aff-selected" name="ids[]" value="' . (int) $p['id'] . '" aria-label="' . esc_attr( sprintf( __( 'Select the payout to %s', 'paga' ), $name ) ) . '" />';
				}
				echo '</td><td colspan="2">' . esc_html( $name ) . ( $p['email'] ? ' · ' . esc_html( $p['email'] ) : '' );
				if ( $open && $aff ) {
					$this->payout_details( (int) $aff['user_id'] );
				}
				echo '</td><td>' . esc_html( $p['provider_ref'] ) . '</td><td>' . self::money( $p['amount'], (string) $p['currency'] ) . '</td><td>' . esc_html( Explain::payout_label( (string) $p['status'] ) . ( $p['error'] ? ' (' . $p['error'] . ')' : '' ) ) . '</td><td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				if ( $open ) {
					echo $this->button( 'payout_failed', array( 'id' => $p['id'] ), __( 'Did not go through', 'paga' ), 'button button-small', __( 'Take this payout off the list? Its commissions can go on the next one.', 'paga' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				}
				echo '</td></tr>';
			}
		}
		echo '</tbody></table></div>';
		if ( $selectable ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="pagapress-aff-selected">';
			wp_nonce_field( self::NONCE );
			echo '<input type="hidden" name="action" value="pagapress_aff" /><input type="hidden" name="do" value="payouts_paid" />';
			echo '<p><button type="submit" class="button" onclick="return confirm(' . esc_attr( wp_json_encode( __( 'Mark the selected payouts as paid?', 'paga' ) ) ) . ');">' . esc_html__( 'Mark selected as paid', 'paga' ) . '</button></p></form>';
		}
		echo '<p class="description">' . esc_html__( 'The file has a line for each affiliate: email address, amount, currency, a number that is never used twice, and a note. PayPal Payouts takes it as it is.', 'paga' ) . '</p>';
	}

	/** What the affiliate wrote about being paid, and how old it is: a changed account can mean a stolen login. */
	private function payout_details( int $user_id ): void {
		$details = $this->s->payment_details( $user_id );
		if ( ! $details['changed'] ) {
			return;
		}
		if ( '' !== $details['text'] ) {
			echo '<div class="pagapress-aff-details" dir="auto">' . nl2br( esc_html( $details['text'] ) ) . '</div>';
		}
		$recent = time() - $details['changed'] < 2 * WEEK_IN_SECONDS;
		/* translators: %s: time span, for example "2 days" */
		echo '<div class="pagapress-aff-changed' . ( $recent ? ' is-recent' : '' ) . '">' . esc_html( sprintf( __( 'How to pay them was changed %s ago', 'paga' ), human_time_diff( $details['changed'] ) ) ) . '</div>';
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
		echo '<form method="get" class="pagapress-aff-filters"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '" /><input type="hidden" name="tab" value="reports" /><label for="pagapress-r-from">' . esc_html__( 'From', 'paga' ) . '</label> <input type="date" id="pagapress-r-from" name="from" value="' . esc_attr( $from ) . '" /> <label for="pagapress-r-to">' . esc_html__( 'To', 'paga' ) . '</label> <input type="date" id="pagapress-r-to" name="to" value="' . esc_attr( $to ) . '" /> <button class="button">' . esc_html__( 'Show', 'paga' ) . '</button></form>';
		$rate = $sum['visits'] > 0 ? round( 100 * $sum['conversions'] / $sum['visits'], 2 ) : 0;
		echo '<div class="pagapress-cards">';
		foreach (
			array(
				array( __( 'Clicks', 'paga' ), esc_html( number_format_i18n( $sum['visits'] ) ) ),
				array( __( 'Orders', 'paga' ), esc_html( number_format_i18n( $sum['conversions'] ) . ' (' . $rate . '%)' ) ),
				array( __( 'Referred revenue', 'paga' ), self::money( $sum['revenue'] ) ),
				array( __( 'Commissions', 'paga' ), self::money( $sum['commission'] ) ),
			) as $card
		) {
			echo '<div class="pagapress-card"><div class="pagapress-card__label">' . esc_html( $card[0] ) . '</div><div class="pagapress-card__value">' . $card[1] . '</div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo '</div>';
		$last = (string) get_option( Ledger::ROLLED_OPT, '' );
		echo '<p class="description">' . esc_html( sprintf( /* translators: %s: date */ __( 'Counted once a day, last on %s. Cancelled and rejected commissions are left out.', 'paga' ), '' !== $last ? $last : __( 'never', 'paga' ) ) ) . '</p>';
		echo $this->button( 'rollup', array(), __( 'Count again now', 'paga' ), 'button' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

		echo '<h2>' . esc_html__( 'Top affiliates', 'paga' ) . '</h2><div class="pagapress-aff-scroll pagapress-aff-scroll--few"><table class="widefat striped pagapress-aff-table"><thead><tr>';
		foreach ( array( __( 'Affiliate', 'paga' ), __( 'Clicks', 'paga' ), __( 'Orders', 'paga' ), __( 'Revenue', 'paga' ), __( 'Commission', 'paga' ) ) as $h ) {
			echo '<th scope="col">' . esc_html( $h ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		$top = $repo->top_affiliates( $from, $to );
		if ( ! $top ) {
			echo '<tr><td colspan="5">' . esc_html__( 'No data for this period.', 'paga' ) . '</td></tr>';
		}
		foreach ( $top as $t ) {
			$a = $repo->affiliate( (int) $t['affiliate_id'] );
			echo '<tr><td>' . esc_html( $a ? $this->s->affiliate_name( $a ) : '#' . (int) $t['affiliate_id'] ) . '</td><td>' . (int) $t['visits'] . '</td><td>' . (int) $t['conversions'] . '</td><td>' . self::money( $t['revenue'] ) . '</td><td>' . self::money( $t['commission'] ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo '</tbody></table></div>';

		echo '<h2>' . esc_html__( 'By day', 'paga' ) . '</h2><div class="pagapress-aff-scroll pagapress-aff-scroll--few"><table class="widefat striped pagapress-aff-table"><thead><tr>';
		foreach ( array( __( 'Day', 'paga' ), __( 'Clicks', 'paga' ), __( 'Orders', 'paga' ), __( 'Revenue', 'paga' ), __( 'Commission', 'paga' ) ) as $h ) {
			echo '<th scope="col">' . esc_html( $h ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( array_reverse( $days ) as $d ) {
			echo '<tr><td>' . esc_html( $d['day'] ) . '</td><td>' . (int) $d['visits'] . '</td><td>' . (int) $d['conversions'] . '</td><td>' . self::money( $d['revenue'] ) . '</td><td>' . self::money( $d['commission'] ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo '</tbody></table></div>';
	}

	// ---- Actions --------------------------------------------------------------------------------------------

	private function back( string $tab, string $msg, bool $error = false, array $extra = array() ): void {
		wp_safe_redirect( $this->url( array_merge( array( 'tab' => $tab, 'pagapress_msg' => rawurlencode( $msg ), 'pagapress_err' => $error ? 1 : 0 ), $extra ) ) );
		exit;
	}

	/** A number from the form, or null. */
	private static function number( string $key ): ?float {
		return Decimal::parse( isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in handle().
	}

	/** The filters of the commissions list a button was used on, so that the same list comes back. */
	private static function list_filters(): array {
		$query = array();
		wp_parse_str( (string) wp_parse_url( (string) wp_get_referer(), PHP_URL_QUERY ), $query );
		$out = array();
		foreach ( array( 'status', 'affiliate', 'affiliate_id', 'order_id', 'from', 'to', 'paged' ) as $key ) {
			if ( isset( $query[ $key ] ) && is_string( $query[ $key ] ) && '' !== $query[ $key ] ) {
				$out[ $key ] = rawurlencode( sanitize_text_field( $query[ $key ] ) );
			}
		}
		return $out;
	}

	public function handle(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Not allowed.', 'paga' ), 403 );
		}
		check_admin_referer( self::NONCE );
		$do   = isset( $_REQUEST['do'] ) ? sanitize_key( wp_unslash( $_REQUEST['do'] ) ) : '';
		$id   = isset( $_REQUEST['id'] ) ? absint( $_REQUEST['id'] ) : 0;
		$repo = $this->s->repo();

		switch ( $do ) {
			case 'aff_status':
				$status = isset( $_POST['status'] ) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : '';
				$ok     = $this->s->portal()->change_status( $id, $status );
				$this->back( 'affiliates', $ok ? __( 'Affiliate updated.', 'paga' ) : __( 'Nothing changed.', 'paga' ), ! $ok );
				break;

			case 'aff_create':
				$raw  = isset( $_POST['user'] ) ? sanitize_text_field( wp_unslash( $_POST['user'] ) ) : '';
				$user = ctype_digit( $raw ) ? get_user_by( 'id', (int) $raw ) : ( is_email( $raw ) ? get_user_by( 'email', $raw ) : get_user_by( 'login', $raw ) );
				if ( ! $user ) {
					$this->back( 'affiliates', __( 'User not found.', 'paga' ), true );
				}
				if ( $repo->affiliate_by_user( (int) $user->ID ) ) {
					$this->back( 'affiliates', __( 'This user is already an affiliate.', 'paga' ), true );
				}
				$new = $repo->insert_affiliate(
					array(
						'user_id' => (int) $user->ID,
						'slug'    => $repo->unique_slug( (string) $user->user_nicename ),
						'status'  => 'pending',
					)
				);
				$coupon = isset( $_POST['coupon'] ) ? sanitize_text_field( wp_unslash( $_POST['coupon'] ) ) : '';
				if ( ! $new ) {
					$this->back( 'affiliates', __( 'Could not add the affiliate.', 'paga' ), true );
				}
				$linked = '' === $coupon || $this->s->link_coupon( $new, $coupon, true );
				$this->s->portal()->change_status( $new, 'active' );
				$this->back( 'affiliates', $linked ? __( 'Affiliate added.', 'paga' ) : __( 'Affiliate added, but the coupon belongs to another affiliate.', 'paga' ), ! $linked, array( 'edit' => $new ) );
				break;

			case 'aff_save':
				$a = $repo->affiliate( $id );
				if ( ! $a ) {
					$this->back( 'affiliates', __( 'Affiliate not found.', 'paga' ), true );
				}
				$type  = isset( $_POST['rate_type'] ) ? sanitize_key( wp_unslash( $_POST['rate_type'] ) ) : '';
				$own   = in_array( $type, array( 'percent', 'flat' ), true );
				$rate  = $own ? self::number( 'rate' ) : null;
				$slug  = isset( $_POST['slug'] ) ? sanitize_key( wp_unslash( $_POST['slug'] ) ) : $a['slug'];
				$email = isset( $_POST['payout_email'] ) ? sanitize_email( wp_unslash( $_POST['payout_email'] ) ) : '';
				$data  = array(
					'rate_type'    => null !== $rate ? $type : '',
					'rate'         => null !== $rate ? max( 0, $rate ) : null,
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
				$err    = $own && null === $rate;
				$msg    = $err ? __( 'Saved, but without a commission of their own: the rate was empty.', 'paga' ) : __( 'Affiliate saved.', 'paga' );
				if ( '' !== $coupon && ! $this->s->link_coupon( $id, $coupon, ! empty( $_POST['auto_apply'] ) ) ) {
					$msg = __( 'Saved, but the coupon belongs to another affiliate.', 'paga' );
					$err = true;
				}
				$this->back( 'affiliates', $msg, $err, array( 'edit' => $id ) );
				break;

			case 'adjust':
				$aid    = isset( $_POST['affiliate_id'] ) ? absint( $_POST['affiliate_id'] ) : 0;
				$amount = (float) self::number( 'amount' );
				$note   = isset( $_POST['note'] ) ? sanitize_text_field( wp_unslash( $_POST['note'] ) ) : '';
				$ok     = $aid && 0.0 !== $amount && $this->s->ledger()->manual_adjustment( $aid, $amount, $note );
				$this->back( 'affiliates', $ok ? __( 'Adjustment added.', 'paga' ) : __( 'Enter a non-zero amount.', 'paga' ), ! $ok, array( 'edit' => $aid ) );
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
				$this->back( 'commissions', $ids ? sprintf( __( '%1$d of %2$d commissions updated.', 'paga' ), $n, count( $ids ) ) : __( 'Select at least one commission.', 'paga' ), ! $n, self::list_filters() );
				break;

			case 'run_approve':
				$n = $this->s->ledger()->approve_due();
				/* translators: %d: count */
				$this->back( 'commissions', sprintf( _n( '%d commission approved.', '%d commissions approved.', $n, 'paga' ), $n ), false, self::list_filters() );
				break;

			case 'rule_save':
				$scope = isset( $_POST['scope'] ) ? sanitize_key( wp_unslash( $_POST['scope'] ) ) : '';
				if ( ! in_array( $scope, CommissionResolver::SCOPES, true ) || 'global' === $scope ) {
					$this->back( 'rules', __( 'Choose who the rule is for.', 'paga' ), true );
				}
				$aff      = $this->find_affiliate( isset( $_POST['affiliate'] ) ? sanitize_text_field( wp_unslash( $_POST['affiliate'] ) ) : '' );
				$group    = isset( $_POST['group_id'] ) ? absint( $_POST['group_id'] ) : 0;
				$product  = isset( $_POST['product_id'] ) ? absint( $_POST['product_id'] ) : 0;
				$category = isset( $_POST['category_id'] ) ? absint( $_POST['category_id'] ) : 0;
				$needs    = array(
					'aff'      => in_array( $scope, array( 'affiliate_product', 'affiliate_category', 'affiliate' ), true ),
					'group'    => 'group' === $scope,
					'product'  => in_array( $scope, array( 'affiliate_product', 'product' ), true ),
					'category' => in_array( $scope, array( 'affiliate_category', 'category' ), true ),
				);
				$obj      = $needs['product'] ? $product : ( $needs['category'] ? $category : 0 );
				$kind     = isset( $_POST['rate_type'] ) ? sanitize_key( wp_unslash( $_POST['rate_type'] ) ) : '';
				$type     = 'flat' === $kind ? 'flat' : 'percent';
				$rate     = 'none' === $kind ? 0 : max( 0, (float) self::number( 'rate' ) );
				// For everybody a hard stop, before every other rule. For one affiliate or group simply nothing.
				$exclude = 'none' === $kind && in_array( $scope, array( 'product', 'category' ), true );
				$problem = '';
				if ( $needs['aff'] && ! $aff ) {
					$problem = __( 'No affiliate was found. Type the name in their link or their email address.', 'paga' );
				} elseif ( $needs['group'] && ! $group ) {
					$problem = __( 'Choose a group. You can add one at the end of this page.', 'paga' );
				} elseif ( $needs['product'] && ! $product ) {
					$problem = __( 'Choose a product.', 'paga' );
				} elseif ( $needs['category'] && ! $category ) {
					$problem = __( 'Choose a category.', 'paga' );
				} elseif ( 'none' !== $kind && $rate <= 0 ) {
					$problem = __( 'Fill in the rate, or choose "No commission".', 'paga' );
				}
				if ( '' !== $problem ) {
					$this->back( 'rules', __( 'The rule was not added.', 'paga' ) . ' ' . $problem, true );
				}
				$applies = isset( $_POST['applies_to'] ) ? sanitize_key( wp_unslash( $_POST['applies_to'] ) ) : 'all';
				$repo->save_rule(
					array(
						'scope'        => $scope,
						'affiliate_id' => $needs['aff'] && $aff ? (int) $aff['id'] : 0,
						'group_id'     => $needs['group'] ? $group : 0,
						'object_id'    => $obj,
						'rate_type'    => $type,
						'rate'         => $rate,
						'exclude'      => $exclude ? 1 : 0, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- 'exclude' is a commission-rule flag in a plain array, not a WP_Query/get_posts() argument.
						'applies_to'   => in_array( $applies, array( 'all', 'first_order', 'renewal' ), true ) ? $applies : 'all',
						'priority'     => isset( $_POST['priority'] ) ? (int) $_POST['priority'] : 0,
						'active'       => 1,
					)
				);
				do_action( 'pagapress_affiliates_rules_changed' );
				$this->back( 'rules', __( 'Rule added.', 'paga' ) );
				break;

			case 'rule_delete':
				$repo->delete_rule( $id );
				do_action( 'pagapress_affiliates_rules_changed' );
				$this->back( 'rules', __( 'Rule deleted.', 'paga' ) );
				break;

			case 'group_save':
				$name = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';
				if ( '' === $name ) {
					$this->back( 'rules', __( 'Enter a group name.', 'paga' ), true );
				}
				$rate = self::number( 'rate' );
				$hold = isset( $_POST['hold_days'] ) ? sanitize_text_field( wp_unslash( $_POST['hold_days'] ) ) : '';
				$repo->save_group(
					array(
						'name'      => $name,
						'rate_type' => isset( $_POST['rate_type'] ) && 'flat' === $_POST['rate_type'] ? 'flat' : 'percent',
						'rate'      => null === $rate ? null : max( 0, $rate ),
						'hold_days' => is_numeric( $hold ) ? max( 0, (int) $hold ) : null,
					)
				);
				$this->back( 'rules', __( 'Group added.', 'paga' ) );
				break;

			case 'group_delete':
				$repo->delete_group( $id );
				$this->back( 'rules', __( 'Group deleted.', 'paga' ) );
				break;

			case 'batch_create':
				$method = isset( $_POST['method'] ) ? sanitize_key( wp_unslash( $_POST['method'] ) ) : 'paypal';
				try {
					$res = $this->s->payouts()->create_batch( $method, self::number( 'threshold' ), isset( $_POST['currency'] ) ? sanitize_text_field( wp_unslash( $_POST['currency'] ) ) : '', ! empty( $_POST['not_active'] ) );
				} catch ( \Throwable $e ) {
					Services::log( 'Batch failed: ' . $e->getMessage(), 'error' );
					$this->back( 'payouts', __( 'The payout list could not be made. Nothing was changed.', 'paga' ), true );
				}
				if ( 'currency' === ( $res['error'] ?? '' ) ) {
					$this->back( 'payouts', __( 'Store credit is only possible in the currency of your shop. Choose another way to pay.', 'paga' ), true );
				}
				$this->back(
					'payouts',
					$res['batch_id'] ? sprintf( /* translators: 1: number of the list; 2: number of affiliates */ _n( 'Payout list #%1$d has %2$d affiliate.', 'Payout list #%1$d has %2$d affiliates.', (int) $res['payouts'], 'paga' ), $res['batch_id'], $res['payouts'] ) : __( 'No affiliate has a balance that large.', 'paga' ),
					! $res['batch_id']
				);
				break;

			case 'batch_csv':
				$batch = $repo->batch( $id );
				if ( ! $batch ) {
					$this->back( 'payouts', __( 'This payout list was not found.', 'paga' ), true );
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
				/* translators: %d: number of payouts */
				$this->back( 'payouts', sprintf( _n( '%d payout marked as paid.', '%d payouts marked as paid.', $n, 'paga' ), $n ) );
				break;

			case 'payouts_paid':
				$n = $this->s->payouts()->mark_selected_paid( isset( $_POST['ids'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['ids'] ) ) : array() );
				/* translators: %d: number of payouts */
				$this->back( 'payouts', $n ? sprintf( _n( '%d payout marked as paid.', '%d payouts marked as paid.', $n, 'paga' ), $n ) : __( 'Select at least one payout.', 'paga' ), ! $n );
				break;

			case 'payout_failed':
				$ok = $this->s->payouts()->mark_failed( $id, __( 'marked by the shop', 'paga' ) );
				$this->back( 'payouts', $ok ? __( 'Taken off the list. The amount is back in the balance.', 'paga' ) : __( 'Nothing changed.', 'paga' ), ! $ok );
				break;

			case 'rollup':
				$this->s->ledger()->daily();
				$this->back( 'reports', __( 'Counted again.', 'paga' ) );
				break;
		}
		$this->back( 'affiliates', __( 'Unknown action.', 'paga' ), true );
	}

	// ---- Order screen ---------------------------------------------------------------------------------------

	public function order_box(): void {
		$screen = function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';
		foreach ( array_unique( array( $screen, 'shop_order' ) ) as $sc ) {
			add_meta_box( 'pagapress-affiliate', __( 'Affiliate', 'paga' ), array( $this, 'render_order_box' ), $sc, 'side', 'default' );
		}
	}

	public function render_order_box( $post_or_order ): void {
		$order = $post_or_order instanceof \WC_Order ? $post_or_order : wc_get_order( $post_or_order instanceof \WP_Post ? $post_or_order->ID : 0 );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$meta = $order->get_meta( Services::ORDER_META );
		$ref  = $this->s->repo()->referral_of_order( (int) $order->get_id() );
		wp_nonce_field( 'pagapress_aff_order', 'pagapress_aff_order_nonce' );
		if ( is_array( $meta ) && ! empty( $meta['affiliate_id'] ) ) {
			$aff = $this->s->repo()->affiliate( (int) $meta['affiliate_id'] );
			echo '<p><strong>' . esc_html( $aff ? $this->s->affiliate_name( $aff ) . ' (' . $aff['slug'] . ')' : '#' . (int) $meta['affiliate_id'] ) . '</strong></p><ul>';
			$how = array(
				'link'    => __( 'Credited through the affiliate link.', 'paga' ),
				/* translators: %s: coupon code */
				'coupon'  => sprintf( __( 'Credited through the coupon %s.', 'paga' ), strtoupper( (string) ( $meta['coupon'] ?? '' ) ) ),
				'manual'  => __( 'Credited by hand.', 'paga' ),
				'renewal' => __( 'Renewal of a subscription that was credited to them.', 'paga' ),
			);
			echo '<li>' . esc_html( $how[ (string) $meta['medium'] ] ?? (string) $meta['medium'] ) . '</li>';
			if ( ! empty( $meta['flags'] ) ) {
				echo '<li>' . esc_html__( 'Please check:', 'paga' ) . ' ' . esc_html( implode( ', ', array_map( array( Explain::class, 'flag_text' ), (array) $meta['flags'] ) ) ) . '</li>';
			}
			if ( $ref ) {
				$labels = ReferralStatus::labels();
				echo '<li>' . esc_html__( 'Commission:', 'paga' ) . ' ' . self::money( $ref['amount'], (string) $ref['currency'] ) . ' · ' . esc_html( $labels[ $ref['status'] ] ?? $ref['status'] ) . '</li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo '<li><a href="' . esc_url( $this->url( array( 'tab' => 'commissions', 'order_id' => (int) $order->get_id() ) ) ) . '">' . esc_html__( 'View commission', 'paga' ) . '</a></li>';
			}
			echo '</ul>';
		} else {
			// Orders from before the reason was kept only know about a refused own purchase.
			$reason = is_array( $order->get_meta( '_pagapress_affiliate_rejected' ) ) ? 'own' : (string) $order->get_meta( Services::REASON_META );
			echo '<p><strong>' . esc_html__( 'No affiliate.', 'paga' ) . '</strong></p>';
			if ( '' !== Explain::reason_text( $reason ) ) {
				echo '<p>' . esc_html( Explain::reason_text( $reason ) ) . '</p>';
			}
		}
		$locked = $ref && ( ReferralStatus::PAID === $ref['status'] || (int) $ref['payout_id'] > 0 );
		if ( ! $locked ) {
			echo '<p><label for="pagapress-aff-assign">' . esc_html__( 'Credit this order to', 'paga' ) . '</label>';
			$this->affiliate_box( 'pagapress-aff-assign', 'pagapress_aff_assign', '', 'widefat' );
			echo '</p>';
		}
	}

	public function save_order_box( $order_id ): void {
		if ( ! isset( $_POST['pagapress_aff_order_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['pagapress_aff_order_nonce'] ) ), 'pagapress_aff_order' ) || ! current_user_can( 'edit_shop_orders' ) ) {
			return;
		}
		$raw = isset( $_POST['pagapress_aff_assign'] ) ? sanitize_text_field( wp_unslash( $_POST['pagapress_aff_assign'] ) ) : '';
		if ( '' === $raw ) {
			return;
		}
		$aff   = $this->find_affiliate( $raw );
		$order = wc_get_order( (int) $order_id );
		if ( ! $aff && class_exists( '\\WC_Admin_Meta_Boxes' ) ) {
			/* translators: %s: what was typed */
			\WC_Admin_Meta_Boxes::add_error( sprintf( __( 'No affiliate was found for "%s", so the order was not credited to anybody new.', 'paga' ), $raw ) );
		}
		if ( ! $aff || ! $order instanceof \WC_Order ) {
			return;
		}
		$this->s->attribution()->attribute( $order, 'manual', array( 'affiliate_id' => (int) $aff['id'], 'medium' => 'manual' ) );
		/* translators: %s: affiliate slug */
		$order->add_order_note( sprintf( __( 'Order assigned to affiliate %s by an administrator.', 'paga' ), $aff['slug'] ), 0, true );
	}
}
