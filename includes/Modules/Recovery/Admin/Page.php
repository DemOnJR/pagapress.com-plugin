<?php
/**
 * Admin screen PagaPress → Cart recovery: carts list + detail/timeline, sequence editor, health panel.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Recovery\Admin;

use PagaPress\Modules\Recovery\Dispatcher;
use PagaPress\Modules\Recovery\MergeTags;
use PagaPress\Modules\Recovery\Rules;
use PagaPress\Modules\Recovery\Sequence;
use PagaPress\Modules\Recovery\Services;
use PagaPress\Modules\Recovery\Status;
use PagaPress\Settings;

defined( 'ABSPATH' ) || exit;

final class Page {

	const SLUG = 'pagapress-recovery';
	const CAP  = 'manage_woocommerce';

	/** @var Services */
	private $s;

	public function __construct( Services $s ) {
		$this->s = $s;
	}

	public function hooks(): void {
		add_action( 'admin_post_pagapress_rc_action', array( $this, 'handle_action' ) );
		add_action( 'admin_post_pagapress_rc_save_sequence', array( $this, 'save_sequence' ) );
		add_action( 'admin_post_pagapress_rc_test_email', array( $this, 'test_email' ) );
		add_action( 'admin_post_pagapress_rc_run_now', array( $this, 'run_now' ) );
		add_action( 'admin_init', array( $this, 'handle_bulk' ) );
		add_action( 'admin_init', array( $this->s->emails(), 'register_strings' ), 30 );
		add_action( 'pagapress_admin_enqueue', array( $this, 'enqueue' ) );
	}

	public function enqueue( string $hook ): void {
		if ( false === strpos( $hook, self::SLUG ) ) {
			return;
		}
		wp_enqueue_style( 'pagapress-recovery-admin', PAGAPRESS_URL . 'assets/css/recovery/admin.css', array( 'pagapress-admin' ), PAGAPRESS_VERSION );
		wp_enqueue_script( 'pagapress-recovery-admin', PAGAPRESS_URL . 'assets/js/recovery/admin.js', array( 'wp-a11y' ), PAGAPRESS_VERSION, true );
		wp_localize_script(
			'pagapress-recovery-admin',
			'pagapressRecoveryAdmin',
			array(
				'confirmDelete' => __( 'Delete the selected cart data permanently?', 'pagapress' ),
				'inserted'      => __( 'Merge tag inserted.', 'pagapress' ),
			)
		);
	}

	private function url( array $args = array() ): string {
		return add_query_arg( $args, admin_url( 'admin.php?page=' . self::SLUG ) );
	}

	private function tab(): string {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'carts'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return in_array( $tab, array( 'carts', 'sequence', 'health' ), true ) ? $tab : 'carts';
	}

	// --------------------------------------------------------------- Render.

	public function render(): void {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		echo '<div class="wrap pagapress-admin pagapress-rc">';
		echo '<h1 class="wp-heading-inline">' . esc_html__( 'Cart recovery', 'pagapress' ) . '</h1> ';
		echo '<a class="page-title-action" href="' . esc_url( admin_url( 'admin.php?page=pagapress-settings&tab=recovery' ) ) . '">' . esc_html__( 'Settings', 'pagapress' ) . '</a>';
		echo '<hr class="wp-header-end" />';
		$this->notices();

		$cart_id = isset( $_GET['cart'] ) ? absint( $_GET['cart'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $cart_id ) {
			$this->render_detail( $cart_id );
			echo '</div>';
			return;
		}

		$tab  = $this->tab();
		$tabs = array(
			'carts'    => __( 'Carts', 'pagapress' ),
			'sequence' => __( 'Sequence', 'pagapress' ),
			'health'   => __( 'Health', 'pagapress' ),
		);
		echo '<nav class="nav-tab-wrapper" aria-label="' . esc_attr__( 'Cart recovery sections', 'pagapress' ) . '">';
		foreach ( $tabs as $id => $label ) {
			printf( '<a href="%s" class="nav-tab %s"%s>%s</a>', esc_url( $this->url( array( 'tab' => $id ) ) ), $tab === $id ? 'nav-tab-active' : '', $tab === $id ? ' aria-current="page"' : '', esc_html( $label ) );
		}
		echo '</nav>';

		if ( 'sequence' === $tab ) {
			$this->render_sequence();
		} elseif ( 'health' === $tab ) {
			$this->render_health();
		} else {
			$this->render_stats();
			$this->render_list();
		}
		echo '</div>';
	}

	private function notices(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( empty( $_GET['pagapress_msg'] ) ) {
			return;
		}
		$msg  = sanitize_text_field( wp_unslash( $_GET['pagapress_msg'] ) );
		$type = isset( $_GET['pagapress_type'] ) && 'error' === $_GET['pagapress_type'] ? 'error' : 'success';
		// phpcs:enable
		echo '<div class="notice notice-' . esc_attr( $type ) . ' is-dismissible"><p>' . esc_html( $msg ) . '</p></div>';
	}

	private function range(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$from = isset( $_GET['from'] ) ? sanitize_text_field( wp_unslash( $_GET['from'] ) ) : '';
		$to   = isset( $_GET['to'] ) ? sanitize_text_field( wp_unslash( $_GET['to'] ) ) : '';
		// phpcs:enable
		// Site-timezone days, the same days the merchant sees on orders and in Analytics.
		$from = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from ) ? $from : wp_date( 'Y-m-d', Services::now() - 29 * DAY_IN_SECONDS );
		$to   = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $to ) ? $to : wp_date( 'Y-m-d' );
		return array( $from, $to );
	}

	private function render_stats(): void {
		list( $from, $to ) = $this->range();
		$st  = $this->s->stats()->summary( $from, $to );
		$pct = static function ( $v ) {
			return number_format_i18n( 100 * (float) $v, 1 ) . '%';
		};
		$cards = array(
			array( __( 'Abandoned carts', 'pagapress' ), number_format_i18n( $st['abandoned'] ), '' ),
			array( __( 'Recovered orders', 'pagapress' ), number_format_i18n( $st['recovered'] ), '' ),
			array( __( 'Recovery rate', 'pagapress' ), $pct( $st['rate'] ), sprintf( /* translators: %s: count */ __( 'Recovered ÷ %s carts that were emailed', 'pagapress' ), number_format_i18n( $st['emailed'] ) ) ),
			array( __( 'Recovered revenue', 'pagapress' ), wp_strip_all_tags( wc_price( $st['revenue'] ) ), __( 'Orders placed after a recovery-link click', 'pagapress' ) ),
			array( __( 'Revenue per email', 'pagapress' ), wp_strip_all_tags( wc_price( $st['revenue_per_email'] ) ), sprintf( /* translators: %s: count */ __( '%s emails sent', 'pagapress' ), number_format_i18n( $st['emails_sent'] ) ) ),
			array( __( 'Discount cost', 'pagapress' ), wp_strip_all_tags( wc_price( $st['discount_cost'] ) ), __( 'Recovery coupons used in orders from these carts', 'pagapress' ) ),
			array(
				__( 'Incremental uplift', 'pagapress' ),
				null === $st['uplift'] ? '—' : ( $st['uplift'] >= 0 ? '+' : '' ) . number_format_i18n( 100 * $st['uplift'], 1 ) . ' ' . __( 'pts', 'pagapress' ),
				null === $st['uplift']
					? __( 'Set a holdout group (Settings → Who gets reminders) to measure true uplift.', 'pagapress' )
					/* translators: 1: mailed purchase rate, 2: holdout purchase rate */
					: sprintf( __( 'Mailed %1$s vs holdout %2$s bought', 'pagapress' ), $pct( $st['treatment_rate'] ), $pct( $st['holdout_rate'] ) ),
			),
		);
		echo '<form method="get" class="pagapress-rc-range"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '" />';
		echo '<label for="pagapress-rc-from">' . esc_html__( 'From', 'pagapress' ) . '</label> <input type="date" id="pagapress-rc-from" name="from" value="' . esc_attr( $from ) . '" /> ';
		echo '<label for="pagapress-rc-to">' . esc_html__( 'To', 'pagapress' ) . '</label> <input type="date" id="pagapress-rc-to" name="to" value="' . esc_attr( $to ) . '" /> ';
		if ( '' !== ( $status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended, Generic.CodeAnalysis.AssignmentInCondition.Found, Squiz.PHP.DisallowMultipleAssignments.FoundInControlStructure
			echo '<input type="hidden" name="status" value="' . esc_attr( $status ) . '" />';
		}
		submit_button( __( 'Apply', 'pagapress' ), 'secondary', '', false );
		echo ' <span class="description">' . esc_html__( 'Site time. Stats count carts by the day they were abandoned; the list shows carts created in this range.', 'pagapress' ) . '</span></form>';

		echo '<ul class="pagapress-rc-cards" aria-label="' . esc_attr__( 'Recovery statistics', 'pagapress' ) . '">';
		foreach ( $cards as $c ) {
			echo '<li class="pagapress-rc-card"><span class="pagapress-rc-card__label">' . esc_html( $c[0] ) . '</span><strong class="pagapress-rc-card__value">' . esc_html( $c[1] ) . '</strong>' . ( $c[2] ? '<span class="pagapress-rc-card__help">' . esc_html( $c[2] ) . '</span>' : '' ) . '</li>';
		}
		echo '</ul>';
	}

	private function render_list(): void {
		$table = new CartsTable( $this->s );
		$table->prepare_items();
		$table->views();
		echo '<form method="get">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '" />';
		foreach ( array( 'status', 'from', 'to' ) as $keep ) {
			if ( ! empty( $_GET[ $keep ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				echo '<input type="hidden" name="' . esc_attr( $keep ) . '" value="' . esc_attr( sanitize_text_field( wp_unslash( $_GET[ $keep ] ) ) ) . '" />'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			}
		}
		$table->search_box( __( 'Search email or phone', 'pagapress' ), 'pagapress-rc-search' );
		echo '</form>';
		echo '<form method="post" action="' . esc_url( $this->url() ) . '">';
		echo '<input type="hidden" name="pagapress_rc_bulk" value="1" />';
		$table->display();
		echo '</form>';
	}

	private function render_detail( int $id ): void {
		$cart = $this->s->repo()->find( $id );
		echo '<p><a href="' . esc_url( $this->url() ) . '">&larr; ' . esc_html__( 'All carts', 'pagapress' ) . '</a></p>';
		if ( ! $cart ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Cart not found.', 'pagapress' ) . '</p></div>';
			return;
		}
		$labels = Status::labels();
		$action = function ( $do, $label, $primary = false ) use ( $id ) {
			$url = wp_nonce_url( admin_url( 'admin-post.php?action=pagapress_rc_action&do=' . $do . '&cart=' . $id . '&back=detail' ), 'pagapress_rc_action_' . $id );
			return '<a class="button' . ( $primary ? ' button-primary' : '' ) . ( 'delete' === $do ? ' pagapress-confirm button-link-delete' : '' ) . '" href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a> ';
		};
		/* translators: %d: cart id */
		echo '<h2>' . esc_html( sprintf( __( 'Cart #%d', 'pagapress' ), $id ) ) . ' <span class="pagapress-rc-status pagapress-rc-status--' . esc_attr( $cart['status'] ) . '">' . esc_html( $labels[ $cart['status'] ] ?? $cart['status'] ) . '</span></h2>';

		echo '<p class="pagapress-rc-actions">';
		if ( in_array( $cart['status'], array( Status::ACTIVE, Status::ABANDONED ), true ) && '' !== $cart['email'] ) {
			echo $action( 'send_now', __( 'Send next message now', 'pagapress' ), true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		if ( Status::ABANDONED === $cart['status'] ) {
			echo $cart['paused'] ? $action( 'resume', __( 'Resume', 'pagapress' ) ) : $action( 'pause', __( 'Pause', 'pagapress' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo $action( 'cancel', __( 'Cancel remaining messages', 'pagapress' ) ) . $action( 'mark_lost', __( 'Mark lost', 'pagapress' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo $action( 'export', __( 'Export CSV', 'pagapress' ) ) . $action( 'delete', __( 'Delete', 'pagapress' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '</p>';

		$order_html = '—';
		if ( $cart['order_id'] && ( $order = wc_get_order( (int) $cart['order_id'] ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.Found, Squiz.PHP.DisallowMultipleAssignments.FoundInControlStructure
			$order_html = '<a href="' . esc_url( $order->get_edit_order_url() ) . '">#' . esc_html( $order->get_order_number() ) . '</a> · ' . wp_kses_post( wc_price( (float) $cart['order_total'], array( 'currency' => $order->get_currency() ) ) );
		}
		$next = Status::ABANDONED === $cart['status'] && $cart['next_send_gmt']
			/* translators: 1: step, 2: time */
			? sprintf( __( 'Step %1$d at %2$s', 'pagapress' ), (int) $cart['next_step'], self::human_time( (string) $cart['next_send_gmt'] ) )
			: '—';
		$utm = array();
		foreach ( (array) $cart['utm'] as $k => $v ) {
			$utm[] = $k . '=' . $v;
		}
		$rows = array(
			__( 'Email', 'pagapress' )          => esc_html( $cart['email'] ?: '—' ),
			__( 'Phone', 'pagapress' )          => esc_html( $cart['phone'] ?: '—' ),
			__( 'Name', 'pagapress' )           => esc_html( trim( $cart['first_name'] . ' ' . $cart['last_name'] ) ?: '—' ),
			__( 'Customer', 'pagapress' )       => $cart['user_id'] ? '<a href="' . esc_url( get_edit_user_link( (int) $cart['user_id'] ) ) . '">#' . (int) $cart['user_id'] . '</a>' : esc_html__( 'Guest', 'pagapress' ),
			__( 'Cart total', 'pagapress' )     => wp_kses_post( wc_price( (float) $cart['total'], array( 'currency' => (string) $cart['currency'] ) ) ),
			__( 'Language', 'pagapress' )       => esc_html( $cart['locale'] ?: '—' ),
			__( 'Country', 'pagapress' )        => esc_html( $cart['country'] ?: '—' ),
			__( 'Created', 'pagapress' )        => esc_html( self::human_time( (string) $cart['created_gmt'] ) ),
			__( 'Last activity', 'pagapress' )  => esc_html( self::human_time( (string) $cart['last_activity_gmt'] ) ),
			__( 'Abandoned', 'pagapress' )      => esc_html( self::human_time( (string) $cart['abandoned_at_gmt'] ) ),
			__( 'Next message', 'pagapress' )   => esc_html( $next ) . ( $cart['paused'] ? ' <em>' . esc_html__( '(paused)', 'pagapress' ) . '</em>' : '' ),
			__( 'Group', 'pagapress' )          => $cart['holdout'] ? esc_html__( 'Holdout (control group, no messages)', 'pagapress' ) : esc_html__( 'Treatment', 'pagapress' ),
			__( 'Eligibility', 'pagapress' )    => ! empty( $cart['meta']['ineligible'] ) ? esc_html( Rules::label( (string) $cart['meta']['ineligible'] ) ) : esc_html__( 'Eligible', 'pagapress' ),
			__( 'Order', 'pagapress' )          => $order_html,
			__( 'Consent', 'pagapress' )        => esc_html( $cart['consent_source'] ? $cart['consent_source'] . ' · ' . self::human_time( (string) $cart['consent_gmt'] ) . ' · ' . __( 'text version', 'pagapress' ) . ' ' . $cart['consent_hash'] : '—' ),
			__( 'SMS consent', 'pagapress' )    => esc_html( $cart['sms_consent_gmt'] ? self::human_time( (string) $cart['sms_consent_gmt'] ) : '—' ),
			__( 'UTM', 'pagapress' )            => esc_html( $utm ? implode( ' · ', $utm ) : '—' ),
			__( 'Browser', 'pagapress' )        => esc_html( $cart['user_agent'] ?: '—' ),
		);
		if ( ! empty( $cart['meta']['blocked_reason'] ) ) {
			$rows[ __( 'Blocked because', 'pagapress' ) ] = esc_html( (string) $cart['meta']['blocked_reason'] );
		}
		if ( ! empty( $cart['meta']['stopped'] ) ) {
			$rows[ __( 'Sequence stopped', 'pagapress' ) ] = esc_html( (string) $cart['meta']['stopped'] );
		}
		echo '<div class="pagapress-rc-detail"><div class="pagapress-rc-detail__main">';
		echo '<table class="widefat striped pagapress-rc-kv"><tbody>';
		foreach ( $rows as $k => $v ) {
			echo '<tr><th scope="row">' . esc_html( $k ) . '</th><td>' . $v . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		}
		echo '</tbody></table></div><div class="pagapress-rc-detail__side">';

		echo '<h3>' . esc_html__( 'Items', 'pagapress' ) . '</h3>';
		echo wp_kses_post( $this->s->emails()->items_html( $cart ) );
		if ( $cart['coupons'] ) {
			echo '<p>' . esc_html__( 'Coupons in cart:', 'pagapress' ) . ' <code>' . esc_html( implode( ', ', (array) $cart['coupons'] ) ) . '</code></p>';
		}

		echo '<h3>' . esc_html__( 'Timeline', 'pagapress' ) . '</h3>';
		$messages = $this->s->repo()->messages_for( $id );
		if ( ! $messages ) {
			echo '<p class="description">' . esc_html__( 'No messages yet.', 'pagapress' ) . '</p>';
		} else {
			echo '<ol class="pagapress-rc-timeline">';
			foreach ( $messages as $m ) {
				$bits = array();
				if ( $m['sent_gmt'] ) {
					/* translators: %s: time */
					$bits[] = sprintf( __( 'sent %s', 'pagapress' ), self::human_time( (string) $m['sent_gmt'] ) );
				} elseif ( 'scheduled' === $m['status'] && $m['scheduled_gmt'] ) {
					/* translators: %s: time */
					$bits[] = sprintf( __( 'scheduled for %s', 'pagapress' ), self::human_time( (string) $m['scheduled_gmt'] ) );
				}
				if ( $m['clicked_gmt'] ) {
					/* translators: %s: time */
					$bits[] = sprintf( __( 'clicked %s', 'pagapress' ), self::human_time( (string) $m['clicked_gmt'] ) );
				}
				if ( (int) $m['attempts'] > 1 ) {
					/* translators: %d: attempts */
					$bits[] = sprintf( __( '%d attempts', 'pagapress' ), (int) $m['attempts'] );
				}
				if ( $m['coupon_code'] ) {
					$bits[] = __( 'coupon', 'pagapress' ) . ' ' . $m['coupon_code'];
				}
				if ( $m['error'] ) {
					$bits[] = $m['error'];
				}
				$title = 0 === (int) $m['step'] ? __( 'Recovery link (webhook / integration)', 'pagapress' ) : sprintf( /* translators: 1: step, 2: channel */ __( 'Step %1$d · %2$s', 'pagapress' ), (int) $m['step'], strtoupper( $m['channel'] ) );
				echo '<li class="pagapress-rc-timeline__item pagapress-rc-timeline__item--' . esc_attr( $m['status'] ) . '"><strong>' . esc_html( $title ) . '</strong> <span class="pagapress-rc-badge">' . esc_html( $m['status'] ) . '</span><br /><span class="description">' . esc_html( implode( ' · ', $bits ) ) . '</span></li>';
			}
			echo '</ol>';
		}
		echo '</div></div>';
	}

	private function render_sequence(): void {
		$steps   = $this->s->steps();
		$sms_on  = (bool) $this->s->opt( 'sms_enabled', false );
		$units   = array(
			'minutes' => __( 'minutes', 'pagapress' ),
			'hours'   => __( 'hours', 'pagapress' ),
			'days'    => __( 'days', 'pagapress' ),
		);
		echo '<p>' . esc_html__( 'Up to five messages, timed from the moment a cart is abandoned. Every message is re-checked against live orders, unsubscribes and consent right before it is sent. Coupons are created only when a step with "coupon" is actually sent.', 'pagapress' ) . '</p>';
		echo '<details class="pagapress-rc-tags"><summary>' . esc_html__( 'Merge tags', 'pagapress' ) . '</summary><ul>';
		foreach ( MergeTags::descriptions() as $tag => $desc ) {
			echo '<li><code>{' . esc_html( $tag ) . '}</code> ' . esc_html( $desc ) . '</li>';
		}
		echo '<li><code>{if_coupon}…{/if_coupon}</code> ' . esc_html__( 'Shown only when a coupon was issued (and {if_no_coupon}…{/if_no_coupon} otherwise).', 'pagapress' ) . '</li>';
		echo '</ul></details>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="pagapress-rc-sequence">';
		wp_nonce_field( 'pagapress_rc_save_sequence' );
		echo '<input type="hidden" name="action" value="pagapress_rc_save_sequence" />';
		foreach ( $steps as $n => $step ) {
			$p    = 'steps[' . $n . ']';
			$id   = 'pagapress-rc-step-' . $n;
			$open = $step['enabled'] || 1 === $n ? ' open' : '';
			echo '<details class="pagapress-rc-step"' . esc_attr( $open ) . '><summary>';
			/* translators: %d: step number */
			echo '<strong>' . esc_html( sprintf( __( 'Step %d', 'pagapress' ), $n ) ) . '</strong> ';
			echo '<span class="pagapress-rc-step__meta">' . ( $step['enabled'] ? esc_html( sprintf( /* translators: 1: delay, 2: unit */ __( 'after %1$d %2$s', 'pagapress' ), $step['delay'], $units[ $step['unit'] ] ) ) . ( $step['coupon'] ? ' · ' . esc_html__( 'coupon', 'pagapress' ) : '' ) : esc_html__( 'off', 'pagapress' ) ) . '</span></summary>';
			echo '<table class="form-table" role="presentation"><tbody>';
			echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '-enabled">' . esc_html__( 'Enabled', 'pagapress' ) . '</label></th><td><input type="hidden" name="' . esc_attr( $p ) . '[enabled]" value="0" /><input type="checkbox" id="' . esc_attr( $id ) . '-enabled" name="' . esc_attr( $p ) . '[enabled]" value="1"' . checked( $step['enabled'], true, false ) . ' /></td></tr>';
			echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '-delay">' . esc_html__( 'Send after', 'pagapress' ) . '</label></th><td><input type="number" min="0" max="999" class="small-text" id="' . esc_attr( $id ) . '-delay" name="' . esc_attr( $p ) . '[delay]" value="' . esc_attr( (string) $step['delay'] ) . '" /> ';
			echo '<label class="screen-reader-text" for="' . esc_attr( $id ) . '-unit">' . esc_html__( 'Unit', 'pagapress' ) . '</label><select id="' . esc_attr( $id ) . '-unit" name="' . esc_attr( $p ) . '[unit]">';
			foreach ( $units as $u => $label ) {
				echo '<option value="' . esc_attr( $u ) . '"' . selected( $step['unit'], $u, false ) . '>' . esc_html( $label ) . '</option>';
			}
			echo '</select> <span class="description">' . esc_html__( 'after the cart was abandoned', 'pagapress' ) . '</span></td></tr>';
			foreach ( array(
				'subject'   => __( 'Subject', 'pagapress' ),
				'preheader' => __( 'Preheader (inbox preview text)', 'pagapress' ),
				'heading'   => __( 'Heading', 'pagapress' ),
			) as $field => $label ) {
				echo '<tr><th scope="row"><label for="' . esc_attr( $id . '-' . $field ) . '">' . esc_html( $label ) . '</label></th><td><input type="text" class="large-text pagapress-rc-tag-target" id="' . esc_attr( $id . '-' . $field ) . '" name="' . esc_attr( $p . '[' . $field . ']' ) . '" value="' . esc_attr( $step[ $field ] ) . '" /></td></tr>';
			}
			echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '-body">' . esc_html__( 'Body (HTML)', 'pagapress' ) . '</label></th><td>';
			$this->tag_buttons( $id . '-body' );
			echo '<textarea class="large-text code pagapress-rc-tag-target" rows="9" id="' . esc_attr( $id ) . '-body" name="' . esc_attr( $p ) . '[body]">' . esc_textarea( $step['body'] ) . '</textarea></td></tr>';
			echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '-coupon">' . esc_html__( 'Include a unique coupon', 'pagapress' ) . '</label></th><td><input type="hidden" name="' . esc_attr( $p ) . '[coupon]" value="0" /><input type="checkbox" id="' . esc_attr( $id ) . '-coupon" name="' . esc_attr( $p ) . '[coupon]" value="1"' . checked( $step['coupon'], true, false ) . ' aria-describedby="' . esc_attr( $id ) . '-coupon-help" /><p class="description" id="' . esc_attr( $id ) . '-coupon-help">' . esc_html__( 'Configured under Settings → Coupons. Use {coupon_code} and {coupon_expiry} in the body.', 'pagapress' ) . '</p></td></tr>';
			echo '<tr' . ( $sms_on ? '' : ' class="pagapress-rc-muted"' ) . '><th scope="row"><label for="' . esc_attr( $id ) . '-sms">' . esc_html__( 'Also send an SMS', 'pagapress' ) . '</label></th><td><input type="hidden" name="' . esc_attr( $p ) . '[sms]" value="0" /><input type="checkbox" id="' . esc_attr( $id ) . '-sms" name="' . esc_attr( $p ) . '[sms]" value="1"' . checked( $step['sms'], true, false ) . ' />';
			if ( ! $sms_on ) {
				echo ' <span class="description">' . esc_html__( 'SMS is switched off in Settings.', 'pagapress' ) . '</span>';
			}
			echo '<br /><label for="' . esc_attr( $id ) . '-smsbody" class="screen-reader-text">' . esc_html__( 'SMS text', 'pagapress' ) . '</label><textarea class="large-text" rows="2" id="' . esc_attr( $id ) . '-smsbody" name="' . esc_attr( $p ) . '[sms_body]" placeholder="' . esc_attr__( '{store_name}: your cart is saved. Finish your order: {recovery_link} Reply STOP to opt out.', 'pagapress' ) . '">' . esc_textarea( $step['sms_body'] ) . '</textarea></td></tr>';
			echo '</tbody></table>';
			echo '<p><button type="submit" class="button" name="test_step" value="' . (int) $n . '">' . esc_html__( 'Save and send me a test of this step', 'pagapress' ) . '</button></p>';
			echo '</details>';
		}
		submit_button( __( 'Save sequence', 'pagapress' ) );
		echo '</form>';
	}

	private function tag_buttons( string $target ): void {
		echo '<div class="pagapress-rc-tagbar" role="group" aria-label="' . esc_attr__( 'Insert merge tag', 'pagapress' ) . '">';
		foreach ( array_merge( MergeTags::TAGS, array( 'if_coupon' ) ) as $tag ) {
			$insert = 'if_coupon' === $tag ? '{if_coupon}{/if_coupon}' : '{' . $tag . '}';
			echo '<button type="button" class="button button-small pagapress-rc-tag" data-target="' . esc_attr( $target ) . '" data-insert="' . esc_attr( $insert ) . '">' . esc_html( $insert ) . '</button> ';
		}
		echo '</div>';
	}

	private function render_health(): void {
		$repo     = $this->s->repo();
		$disp     = $this->s->dispatcher();
		$last_run = (int) get_option( Dispatcher::LAST_RUN, 0 );
		$last_cap = (int) get_option( \PagaPress\Modules\Recovery\Capture::LAST_CAPTURE, 0 );
		$last_snd = (int) get_option( Dispatcher::LAST_SEND, 0 );
		$next_run = function_exists( 'as_next_scheduled_action' ) ? as_next_scheduled_action( Dispatcher::HOOK, array(), Dispatcher::GROUP ) : false;
		$msg      = $repo->message_status_counts();
		global $wpdb;
		$queued = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE status = 'abandoned' AND next_send_gmt IS NOT NULL AND paused = 0 AND holdout = 0", $repo->carts_table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table pagapress_carts; admin health panel, must be live.
		$ago    = static function ( int $ts ): string {
			/* translators: %s: human time diff */
			return $ts ? sprintf( __( '%s ago', 'pagapress' ), human_time_diff( $ts, Services::now() ) ) : __( 'never', 'pagapress' );
		};
		$ok   = '<span class="pagapress-rc-ok">' . esc_html__( 'OK', 'pagapress' ) . '</span> ';
		$warn = '<span class="pagapress-rc-warn">' . esc_html__( 'Check', 'pagapress' ) . '</span> ';

		$rows = array(
			__( 'Last cart captured', 'pagapress' )   => esc_html( $ago( $last_cap ) ),
			__( 'Last dispatcher run', 'pagapress' )  => ( $disp->is_stale() ? $warn : $ok ) . esc_html( $ago( $last_run ) ) . ( $next_run ? ' · ' . esc_html( sprintf( /* translators: %s: time */ __( 'next in %s', 'pagapress' ), human_time_diff( Services::now(), (int) $next_run ) ) ) : '' ),
			__( 'Last message sent', 'pagapress' )    => esc_html( $ago( $last_snd ) ),
			__( 'Scheduler', 'pagapress' )            => ( function_exists( 'as_schedule_recurring_action' ) ? $ok . esc_html__( 'Action Scheduler (one recurring job every 5 minutes, group "pagapress")', 'pagapress' ) : $warn . esc_html__( 'Action Scheduler not available', 'pagapress' ) ) . ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ? ' · ' . esc_html__( 'DISABLE_WP_CRON is set: make sure a server cron calls wp-cron.php every 5 minutes.', 'pagapress' ) : '' ),
			__( 'Queued carts', 'pagapress' )         => esc_html( number_format_i18n( $queued ) ),
			__( 'Messages sent', 'pagapress' )        => esc_html( number_format_i18n( (int) ( $msg['sent'] ?? 0 ) + (int) ( $msg['clicked'] ?? 0 ) ) ),
			__( 'Failed messages', 'pagapress' )      => ( ! empty( $msg['failed'] ) ? $warn : $ok ) . esc_html( number_format_i18n( (int) ( $msg['failed'] ?? 0 ) ) ),
			__( 'Skipped messages', 'pagapress' )     => esc_html( number_format_i18n( (int) ( $msg['skipped'] ?? 0 ) ) ) . ' <span class="description">' . esc_html__( '(already ordered, unsubscribed, no consent…)', 'pagapress' ) . '</span>',
			__( 'Suppressed contacts', 'pagapress' )  => esc_html( number_format_i18n( $repo->suppression_count() ) ),
		);
		echo '<h2>' . esc_html__( 'Health', 'pagapress' ) . '</h2>';
		echo '<table class="widefat striped pagapress-rc-kv"><tbody>';
		foreach ( $rows as $k => $v ) {
			echo '<tr><th scope="row">' . esc_html( $k ) . '</th><td>' . $v . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		}
		echo '</tbody></table>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="pagapress-rc-inline">';
		wp_nonce_field( 'pagapress_rc_run_now' );
		echo '<input type="hidden" name="action" value="pagapress_rc_run_now" />';
		submit_button( __( 'Run the dispatcher now', 'pagapress' ), 'secondary', 'submit', false );
		echo '</form>';

		// Test email.
		$user = wp_get_current_user();
		echo '<h2>' . esc_html__( 'Send a test email', 'pagapress' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="pagapress-rc-inline">';
		wp_nonce_field( 'pagapress_rc_test_email' );
		echo '<input type="hidden" name="action" value="pagapress_rc_test_email" />';
		echo '<label for="pagapress-rc-test-to">' . esc_html__( 'Recipient', 'pagapress' ) . '</label> <input type="email" required id="pagapress-rc-test-to" name="to" class="regular-text" value="' . esc_attr( $user->user_email ) . '" /> ';
		echo '<label for="pagapress-rc-test-step">' . esc_html__( 'Step', 'pagapress' ) . '</label> <select id="pagapress-rc-test-step" name="step">';
		for ( $i = 1; $i <= Sequence::MAX_STEPS; $i++ ) {
			echo '<option value="' . (int) $i . '">' . (int) $i . '</option>';
		}
		echo '</select> ';
		submit_button( __( 'Send test', 'pagapress' ), 'secondary', 'submit', false );
		echo '<p class="description">' . esc_html__( 'Uses your WooCommerce email template and From address. If it does not arrive, install an SMTP plugin and check the spam folder.', 'pagapress' ) . '</p>';
		echo '</form>';

		// DNS.
		$from   = (string) get_option( 'woocommerce_email_from_address', get_option( 'admin_email' ) );
		$domain = strtolower( (string) substr( strrchr( $from, '@' ), 1 ) );
		echo '<h2>' . esc_html__( 'Sender domain (deliverability)', 'pagapress' ) . '</h2>';
		if ( '' === $domain ) {
			echo '<p>' . esc_html__( 'No From address configured (WooCommerce → Settings → Emails).', 'pagapress' ) . '</p>';
		} else {
			$dns = $this->dns( $domain );
			echo '<p>' . esc_html( sprintf( /* translators: 1: address, 2: domain */ __( 'From address %1$s → domain %2$s. Informational only, cached for 12 hours.', 'pagapress' ), $from, $domain ) ) . '</p>';
			echo '<table class="widefat striped pagapress-rc-kv"><tbody>';
			echo '<tr><th scope="row">SPF</th><td>' . ( $dns['spf'] ? $ok . '<code>' . esc_html( $dns['spf'] ) . '</code>' : $warn . esc_html__( 'No SPF record found. Ask your host for the SPF record of your mail server.', 'pagapress' ) ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<tr><th scope="row">DMARC</th><td>' . ( $dns['dmarc'] ? $ok . '<code>' . esc_html( $dns['dmarc'] ) . '</code>' : $warn . esc_html__( 'No DMARC record found (_dmarc TXT). Gmail and Yahoo require DMARC for bulk senders.', 'pagapress' ) ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<tr><th scope="row">DKIM</th><td>' . esc_html__( 'Cannot be checked without knowing your provider\'s selector; make sure your SMTP service signs mail with DKIM.', 'pagapress' ) . '</td></tr>';
			echo '</tbody></table>';
		}

		echo '<h2>' . esc_html__( 'Webhooks', 'pagapress' ) . '</h2>';
		$urls = $this->s->webhooks()->urls();
		echo '<p>' . esc_html( sprintf( /* translators: %d: count */ _n( '%d webhook URL configured.', '%d webhook URLs configured.', count( $urls ), 'pagapress' ), count( $urls ) ) ) . '</p>';
		echo '<p><label for="pagapress-rc-secret">' . esc_html__( 'Signing secret', 'pagapress' ) . '</label><br /><input type="text" readonly class="large-text code" id="pagapress-rc-secret" value="' . esc_attr( $this->s->webhook_secret() ) . '" /></p>';
		echo '<p class="description">' . esc_html__( 'Verify: hex(HMAC-SHA256(secret, X-PagaPress-Timestamp + "." + raw body)) equals the X-PagaPress-Signature header after "sha256=". Reject timestamps older than 5 minutes.', 'pagapress' ) . '</p>';
	}

	/** SPF + DMARC TXT lookup, cached. */
	private function dns( string $domain ): array {
		$key    = 'pagapress_rc_dns_' . md5( $domain );
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$out = array(
			'spf'   => '',
			'dmarc' => '',
		);
		if ( function_exists( 'dns_get_record' ) ) {
			$txt = @dns_get_record( $domain, DNS_TXT ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- DNS failures are informational.
			foreach ( (array) $txt as $r ) {
				$v = isset( $r['txt'] ) ? (string) $r['txt'] : implode( '', (array) ( $r['entries'] ?? array() ) );
				if ( 0 === stripos( $v, 'v=spf1' ) ) {
					$out['spf'] = $v;
				}
			}
			$dm = @dns_get_record( '_dmarc.' . $domain, DNS_TXT ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			foreach ( (array) $dm as $r ) {
				$v = isset( $r['txt'] ) ? (string) $r['txt'] : implode( '', (array) ( $r['entries'] ?? array() ) );
				if ( 0 === stripos( $v, 'v=DMARC1' ) ) {
					$out['dmarc'] = $v;
				}
			}
		}
		set_transient( $key, $out, 12 * HOUR_IN_SECONDS );
		return $out;
	}

	// -------------------------------------------------------------- Actions.

	private function back( string $msg, string $type = 'success', array $args = array() ): void {
		wp_safe_redirect(
			add_query_arg(
				array_merge(
					array(
						'pagapress_msg'  => rawurlencode( $msg ),
						'pagapress_type' => $type,
					),
					$args
				),
				admin_url( 'admin.php?page=' . self::SLUG )
			)
		);
		exit;
	}

	/**
	 * The list view a shopper-cart action came from (status view, search, dates, sorting, page), read from the
	 * referring URL, so that after an action the merchant lands on the same filtered page.
	 *
	 * @param string $url Referring URL.
	 * @return array<string, string>
	 */
	public static function list_state_from_url( string $url ): array {
		$query = (string) wp_parse_url( $url, PHP_URL_QUERY );
		if ( '' === $query ) {
			return array();
		}
		parse_str( $query, $q );
		if ( ( $q['page'] ?? '' ) !== self::SLUG ) {
			return array();
		}
		$keep = array();
		foreach ( array( 'tab', 'status', 's', 'from', 'to', 'orderby', 'order', 'paged' ) as $k ) {
			if ( isset( $q[ $k ] ) && is_scalar( $q[ $k ] ) && '' !== (string) $q[ $k ] ) {
				$v          = (string) $q[ $k ];
				$keep[ $k ] = 's' === $k ? sanitize_text_field( $v ) : preg_replace( '/[^A-Za-z0-9_\-]/', '', $v );
			}
		}
		return array_filter( $keep, 'strlen' );
	}

	public function handle_action(): void {
		$id = isset( $_GET['cart'] ) ? absint( $_GET['cart'] ) : 0;
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Not allowed.', 'pagapress' ), 403 );
		}
		check_admin_referer( 'pagapress_rc_action_' . $id );
		$do   = isset( $_GET['do'] ) ? sanitize_key( wp_unslash( $_GET['do'] ) ) : '';
		$back = isset( $_GET['back'] ) && 'detail' === $_GET['back'] && 'delete' !== $do ? array( 'cart' => $id ) : self::list_state_from_url( (string) wp_get_referer() );
		if ( 'export' === $do ) {
			$this->export( array( $id ) );
		}
		$msg = $this->apply( $do, array( $id ) );
		$this->back( $msg, 'success', $back );
	}

	public function handle_bulk(): void {
		if ( empty( $_POST['pagapress_rc_bulk'] ) || ! isset( $_GET['page'] ) || self::SLUG !== $_GET['page'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended
			return;
		}
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Not allowed.', 'pagapress' ), 403 );
		}
		check_admin_referer( 'bulk-carts' );
		$do  = isset( $_POST['action'] ) && '-1' !== $_POST['action'] ? sanitize_key( wp_unslash( $_POST['action'] ) ) : ( isset( $_POST['action2'] ) ? sanitize_key( wp_unslash( $_POST['action2'] ) ) : '' );
		$ids = isset( $_POST['carts'] ) ? array_filter( array_map( 'absint', (array) wp_unslash( $_POST['carts'] ) ) ) : array();
		if ( ! $ids || '' === $do || '-1' === $do ) {
			return;
		}
		if ( 'export' === $do ) {
			$this->export( $ids );
		}
		$this->back( $this->apply( $do, $ids ), 'success', self::list_state_from_url( (string) wp_get_referer() ) );
	}

	/** Apply an action to carts; returns a notice. */
	private function apply( string $do, array $ids ): string {
		$repo  = $this->s->repo();
		$done  = 0;
		$steps = $this->s->steps();
		foreach ( $ids as $id ) {
			$cart = $repo->find( (int) $id );
			if ( ! $cart ) {
				continue;
			}
			switch ( $do ) {
				case 'send_now':
					$r = $this->s->dispatcher()->send_now( (int) $id );
					$done += 'sent' === $r ? 1 : 0;
					break;
				case 'pause':
					$repo->update( (int) $id, array( 'paused' => 1 ) );
					$done++;
					break;
				case 'resume':
					$data = array( 'paused' => 0 );
					if ( Status::ABANDONED === $cart['status'] && ! $cart['next_send_gmt'] && $cart['next_step'] > 0 && ! $cart['holdout'] ) {
						$next = Sequence::next_send( $steps, (int) $cart['next_step'], Services::ts( $cart['abandoned_at_gmt'] ), $repo->last_sent_ts( (int) $id ) );
						$data['next_send_gmt'] = $next ? Services::gmt( max( Services::now(), $next['ts'] ) ) : null;
						$data['next_step']     = $next ? $next['step'] : 0;
					}
					$repo->update( (int) $id, $data );
					$done++;
					break;
				case 'cancel':
					$meta            = (array) $cart['meta'];
					$meta['stopped'] = 'cancelled_by_admin';
					$repo->update( (int) $id, array( 'next_step' => 0, 'next_send_gmt' => null, 'meta' => $meta ) );
					global $wpdb;
					$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'skipped', error = 'cancelled' WHERE cart_id = %d AND status = 'scheduled'", $repo->messages_table(), (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table pagapress_cart_messages; write path.
					$done++;
					break;
				case 'mark_lost':
					if ( $repo->transition( $cart, Status::LOST, array( 'next_send_gmt' => null ) ) ) {
						do_action( 'pagapress_recovery_cart_lost', $cart );
						$this->s->webhooks()->send( 'cart.lost', $this->s->webhooks()->cart_payload( array_merge( $cart, array( 'status' => Status::LOST ) ) ) );
						$done++;
					}
					break;
				case 'delete':
					$repo->delete( (int) $id );
					$done++;
					break;
			}
		}
		/* translators: 1: number of carts, 2: action */
		return sprintf( __( '%1$d cart(s) updated (%2$s).', 'pagapress' ), $done, str_replace( '_', ' ', $do ) );
	}

	/** Stream CSV (with phone numbers) and exit. */
	private function export( array $ids ): void {
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=pagapress-carts-' . gmdate( 'Ymd-His' ) . '.csv' );
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- UTF-8 BOM for Excel.
		fputcsv( $out, array( 'id', 'email', 'phone', 'first_name', 'last_name', 'status', 'total', 'currency', 'items', 'coupons', 'locale', 'country', 'created_gmt', 'last_activity_gmt', 'abandoned_at_gmt', 'order_id', 'order_total', 'holdout', 'consent_source', 'consent_gmt', 'utm_source', 'utm_medium', 'utm_campaign' ) );
		$safe = static function ( $v ) {
			$v = (string) $v;
			return preg_match( '/^[=+\-@\t\r]/', $v ) ? "'" . $v : $v; // CSV-injection guard.
		};
		foreach ( $ids as $id ) {
			$c = $this->s->repo()->find( (int) $id );
			if ( ! $c ) {
				continue;
			}
			$items = array();
			foreach ( (array) $c['cart_contents'] as $i ) {
				$items[] = (float) ( $i['quantity'] ?? 1 ) . 'x ' . ( $i['name'] ?? '' ) . ( ! empty( $i['sku'] ) ? ' [' . $i['sku'] . ']' : '' );
			}
			fputcsv(
				$out,
				array_map(
					$safe,
					array( $c['id'], $c['email'], $c['phone'], $c['first_name'], $c['last_name'], $c['status'], $c['total'], $c['currency'], implode( '; ', $items ), implode( ' ', (array) $c['coupons'] ), $c['locale'], $c['country'], $c['created_gmt'], $c['last_activity_gmt'], $c['abandoned_at_gmt'], $c['order_id'], $c['order_total'], $c['holdout'], $c['consent_source'], $c['consent_gmt'], $c['utm']['source'] ?? '', $c['utm']['medium'] ?? '', $c['utm']['campaign'] ?? '' )
				)
			);
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		exit;
	}

	public function save_sequence(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Not allowed.', 'pagapress' ), 403 );
		}
		check_admin_referer( 'pagapress_rc_save_sequence' );
		$raw   = isset( $_POST['steps'] ) && is_array( $_POST['steps'] ) ? wp_unslash( $_POST['steps'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized per field below.
		$steps = array();
		for ( $n = 1; $n <= Sequence::MAX_STEPS; $n++ ) {
			$in      = isset( $raw[ $n ] ) && is_array( $raw[ $n ] ) ? $raw[ $n ] : array();
			$steps[] = array(
				'enabled'   => ! empty( $in['enabled'] ),
				'delay'     => min( 999, absint( $in['delay'] ?? 0 ) ),
				'unit'      => in_array( $in['unit'] ?? '', array( 'minutes', 'hours', 'days' ), true ) ? $in['unit'] : 'hours',
				'subject'   => sanitize_text_field( (string) ( $in['subject'] ?? '' ) ),
				'preheader' => sanitize_text_field( (string) ( $in['preheader'] ?? '' ) ),
				'heading'   => sanitize_text_field( (string) ( $in['heading'] ?? '' ) ),
				'body'      => wp_kses_post( (string) ( $in['body'] ?? '' ) ),
				'coupon'    => ! empty( $in['coupon'] ),
				'sms'       => ! empty( $in['sms'] ),
				'sms_body'  => sanitize_textarea_field( (string) ( $in['sms_body'] ?? '' ) ),
			);
		}
		// Steps keep their slot (carts mid-sequence point at a slot number); broken steps are switched off, not sent.
		$checked = Sequence::check( $steps );
		$steps   = $checked['steps'];
		$errors  = array();
		foreach ( $checked['issues'] as $issue ) {
			if ( 'no_subject' === $issue['code'] ) {
				/* translators: %d: step */
				$errors[] = sprintf( __( 'Step %d has no subject, so it was switched off.', 'pagapress' ), $issue['step'] );
			} elseif ( 'no_link' === $issue['code'] ) {
				/* translators: %d: step */
				$errors[] = sprintf( __( 'Step %d has no {recovery_link} or {checkout_button}, so it was switched off.', 'pagapress' ), $issue['step'] );
			} elseif ( 'earlier_than_previous' === $issue['code'] ) {
				/* translators: 1: step, 2: previous step */
				$errors[] = sprintf( __( 'Step %1$d is set to go out earlier than step %2$d. Emails always go out in step order, so it will be sent after step %2$d.', 'pagapress' ), $issue['step'], $issue['previous'] );
			}
		}
		Settings::update_module( 'recovery', array( 'sequence' => $steps ) );
		do_action( 'pagapress_recovery_sequence_saved', $steps );

		$test = isset( $_POST['test_step'] ) ? absint( $_POST['test_step'] ) : 0;
		if ( $test ) {
			$res = $this->s->emails()->send_test( wp_get_current_user()->user_email, $test );
			$this->back( $res['ok'] ? __( 'Sequence saved. Test email sent to you.', 'pagapress' ) : __( 'Sequence saved, but the test email failed: ', 'pagapress' ) . $res['error'], $res['ok'] ? 'success' : 'error', array( 'tab' => 'sequence' ) );
		}
		$this->back( $errors ? __( 'Sequence saved with warnings: ', 'pagapress' ) . implode( ' ', $errors ) : __( 'Sequence saved.', 'pagapress' ), $errors ? 'error' : 'success', array( 'tab' => 'sequence' ) );
	}

	public function test_email(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Not allowed.', 'pagapress' ), 403 );
		}
		check_admin_referer( 'pagapress_rc_test_email' );
		$to   = isset( $_POST['to'] ) ? sanitize_email( wp_unslash( $_POST['to'] ) ) : '';
		$step = isset( $_POST['step'] ) ? absint( $_POST['step'] ) : 1;
		if ( ! is_email( $to ) ) {
			$this->back( __( 'Please enter a valid recipient.', 'pagapress' ), 'error', array( 'tab' => 'health' ) );
		}
		$res = $this->s->emails()->send_test( $to, $step );
		/* translators: %s: email */
		$this->back( $res['ok'] ? sprintf( __( 'Test email handed to the mail server for %s.', 'pagapress' ), $to ) : __( 'Test email failed: ', 'pagapress' ) . $res['error'], $res['ok'] ? 'success' : 'error', array( 'tab' => 'health' ) );
	}

	public function run_now(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Not allowed.', 'pagapress' ), 403 );
		}
		check_admin_referer( 'pagapress_rc_run_now' );
		$this->s->dispatcher()->run();
		$this->back( __( 'Dispatcher ran.', 'pagapress' ), 'success', array( 'tab' => 'health' ) );
	}

	/** Localized "Y-m-d H:i" (site timezone) from a GMT string. */
	public static function human_time( string $gmt ): string {
		$ts = Services::ts( $gmt );
		if ( ! $ts ) {
			return '—';
		}
		return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $ts );
	}
}
