<?php
/**
 * Admin screen PagaPress → Cart recovery: carts list + detail/timeline, sequence editor, health panel.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Recovery\Admin;

use PagaPress\Admin\Shell;
use PagaPress\Admin\Status as StatusLine;
use PagaPress\Admin\ToolStats;
use PagaPress\Modules\Recovery\Dispatcher;
use PagaPress\Modules\Recovery\Link;
use PagaPress\Modules\Recovery\MergeTags;
use PagaPress\Modules\Recovery\Problem;
use PagaPress\Modules\Recovery\Progress;
use PagaPress\Modules\Recovery\Rules;
use PagaPress\Modules\Recovery\Sequence;
use PagaPress\Modules\Recovery\Services;
use PagaPress\Modules\Recovery\Stats;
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
		add_action( 'wp_ajax_pagapress_rc_preview', array( $this, 'preview' ) );
		add_action( 'wp_ajax_pagapress_rc_copy_link', array( $this, 'copy_link' ) );
		add_action( 'admin_init', array( $this, 'handle_bulk' ) );
		add_filter( 'pagapress_translatable_texts', array( $this->s->emails(), 'translatable_texts' ) );
		add_action( 'pagapress_admin_enqueue', array( $this, 'enqueue' ) );
	}

	public function enqueue( string $hook ): void {
		if ( false === strpos( $hook, self::SLUG ) ) {
			return;
		}
		wp_enqueue_style( 'pagapress-recovery-admin', PAGAPRESS_URL . 'assets/css/recovery/admin.css', array( 'pagapress-admin' ), PAGAPRESS_VERSION );
		wp_enqueue_script( 'pagapress-recovery-admin', PAGAPRESS_URL . 'assets/js/recovery/admin.js', array( 'jquery', 'wp-a11y' ), PAGAPRESS_VERSION, true );
		wp_localize_script(
			'pagapress-recovery-admin',
			'pagapressRecoveryAdmin',
			array(
				'confirmDelete' => __( 'Delete the selected cart data permanently?', 'paga' ),
				'inserted'      => __( 'Merge tag inserted.', 'paga' ),
				'ajax'          => admin_url( 'admin-ajax.php' ),
				'previewNonce'  => wp_create_nonce( 'pagapress_rc_preview' ),
				'templates'     => Sequence::templates(),
				'replace'       => __( 'Replace this email\'s subject, heading and text with the template?', 'paga' ),
				'previewFailed' => __( 'The preview could not be loaded.', 'paga' ),
				'previewLoading' => __( 'Updating preview…', 'paga' ),
				'noSubject'     => __( '(no subject)', 'paga' ),
				'copied'        => __( 'Link copied.', 'paga' ),
				'copyManually'  => __( 'Select the link and copy it.', 'paga' ),
				'linkFailed'    => __( 'The link could not be made. Reload the page and try again.', 'paga' ),
			)
		);
	}

	private function url( array $args = array() ): string {
		return add_query_arg( $args, admin_url( 'admin.php?page=' . self::SLUG ) );
	}

	private function tab(): string {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'overview'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return in_array( $tab, array( 'overview', 'carts', 'sequence', 'health' ), true ) ? $tab : 'overview';
	}

	// --------------------------------------------------------------- Render.

	public function render(): void {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		// Header and tabs come from the shared admin shell (PagaPress\Admin\Shell).
		echo '<div class="pagapress-rc">';
		$this->notices();

		$cart_id = isset( $_GET['cart'] ) ? absint( $_GET['cart'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $cart_id ) {
			$this->render_detail( $cart_id );
			echo '</div>';
			return;
		}

		$tab = $this->tab();
		if ( 'sequence' === $tab ) {
			$this->render_sequence();
		} elseif ( 'health' === $tab ) {
			$this->render_health();
		} elseif ( 'carts' === $tab ) {
			$this->render_list();
		} else {
			$this->render_overview();
		}
		echo '</div>';
	}

	private function notices(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( empty( $_GET['pagapress_msg'] ) ) {
			return;
		}
		$msg  = sanitize_text_field( wp_unslash( $_GET['pagapress_msg'] ) );
		$type = isset( $_GET['pagapress_type'] ) ? sanitize_key( wp_unslash( $_GET['pagapress_type'] ) ) : '';
		$type = in_array( $type, array( 'error', 'warning' ), true ) ? $type : 'success';
		// phpcs:enable
		echo '<div class="notice notice-' . esc_attr( $type ) . ' is-dismissible"><p>' . esc_html( $msg ) . '</p></div>';
	}

	/** Local dates of the chosen range and the period before (`?days=7|30|90`, the same switch as every tool). */
	private function range(): array {
		$days = ToolStats::days( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display filter.
		return array( $days, ToolStats::local_dates( $days, Services::now(), wp_timezone() ) );
	}

	/** Overview tab: range switch, cards with the change against the previous period, then the detail tables. */
	private function render_overview(): void {
		StatusLine::render( StatusLine::of( $this->s->module ) );
		list( $days, $d ) = $this->range();
		$stats = $this->s->stats();
		$st    = $stats->summary( $d['from'], $d['to'] );
		$pv    = $stats->summary( $d['prev_from'], $d['prev_to'] );
		$pct   = static function ( $v ) {
			return number_format_i18n( 100 * (float) $v, 1 ) . '%';
		};
		Shell::range_picker( $days, array( 'page' => self::SLUG ) );
		\PagaPress\Admin\ToolStats::currency_note();
		Shell::cards(
			array(
				ToolStats::card( __( 'Abandoned carts', 'paga' ), number_format_i18n( $st['abandoned'] ), $st['abandoned'], $pv['abandoned'] ),
				ToolStats::card( __( 'Recovered orders', 'paga' ), number_format_i18n( $st['recovered'] ), $st['recovered'], $pv['recovered'] ),
				ToolStats::card( __( 'Recovery rate', 'paga' ), $pct( $st['rate'] ), $st['rate'], $pv['rate'], sprintf( /* translators: %s: count */ _n( 'Recovered ÷ %s cart that was emailed', 'Recovered ÷ %s carts that were emailed', (int) $st['emailed'], 'paga' ), number_format_i18n( $st['emailed'] ) ) ),
				ToolStats::card( __( 'Recovered revenue', 'paga' ), ToolStats::money( $st['revenue'] ), $st['revenue'], $pv['revenue'], __( 'Paid orders after a recovery-link click, minus refunds', 'paga' ) ),
				/* translators: %s: count */
				ToolStats::card( __( 'Revenue per email', 'paga' ), ToolStats::money( $st['revenue_per_email'] ), $st['revenue_per_email'], $pv['revenue_per_email'], sprintf( /* translators: %s: count */ _n( '%s email sent', '%s emails sent', (int) $st['emails_sent'], 'paga' ), number_format_i18n( $st['emails_sent'] ) ) ),
				ToolStats::card( __( 'Discount cost', 'paga' ), ToolStats::money( $st['discount_cost'] ), $st['discount_cost'], $pv['discount_cost'], __( 'Recovery coupons used in orders from these carts', 'paga' ) ),
				array(
					__( 'Extra sales from reminders', 'paga' ),
					null === $st['uplift'] ? '—' : ( $st['uplift'] >= 0 ? '+' : '' ) . number_format_i18n( 100 * $st['uplift'], 1 ) . ' ' . __( 'pts', 'paga' ),
					null === $st['uplift']
						? __( 'Set a control group (Settings, "Who gets no reminders") to measure this.', 'paga' )
						: sprintf( /* translators: 1: share of reminded carts that bought, 2: share of the control group that bought */ __( '%1$s of reminded carts bought, %2$s of the control group', 'paga' ), $pct( $st['treatment_rate'] ), $pct( $st['holdout_rate'] ) ),
				),
			),
			__( 'Recovery statistics', 'paga' ),
			$days
		);
		echo '<p class="description">' . esc_html__( 'Every figure belongs to the carts abandoned in the range (site time), so rates and revenue per email compare like with like.', 'paga' ) . '</p>';

		// Per email.
		list( $msg_rows, $rec_rows ) = $stats->step_rows( $d['from'], $d['to'] );
		$rows = Stats::steps_table( $msg_rows, $rec_rows, $this->s->steps() );
		echo '<h2>' . esc_html__( 'Each email', 'paga' ) . '</h2>';
		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'No emails are switched on.', 'paga' ) . ' <a href="' . esc_url( $this->url( array( 'tab' => 'sequence' ) ) ) . '">' . esc_html__( 'Set up the emails', 'paga' ) . '</a></p>';
		} else {
			$cols = array( __( 'Email', 'paga' ), __( 'Sent', 'paga' ), __( 'Clicked', 'paga' ), __( 'Click rate', 'paga' ), __( 'Recovered', 'paga' ), __( 'Recovered ÷ sent', 'paga' ), __( 'Revenue', 'paga' ), __( 'Failed', 'paga' ) );
			echo '<div class="pagapress-scroll" tabindex="0" role="region" aria-label="' . esc_attr__( 'Each email', 'paga' ) . '"><table class="widefat striped pagapress-rc-steps"><thead><tr>';
			foreach ( $cols as $c ) {
				echo '<th scope="col">' . esc_html( $c ) . '</th>';
			}
			echo '</tr></thead><tbody>';
			foreach ( $rows as $r ) {
				/* translators: %d: email number */
				$name = sprintf( __( 'Email %d', 'paga' ), $r['step'] );
				echo '<tr><th scope="row"><a href="' . esc_url( $this->url( array( 'tab' => 'sequence' ) ) . '#pagapress-rc-step-' . $r['step'] ) . '">' . esc_html( $name ) . '</a>' . ( $r['enabled'] ? '' : ' <span class="pagapress-badge">' . esc_html__( 'off', 'paga' ) . '</span>' ) . ( '' !== $r['subject'] ? '<br /><span class="description">' . esc_html( $r['subject'] ) . '</span>' : '' ) . '</th>';
				echo '<td>' . esc_html( number_format_i18n( $r['sent'] ) ) . '</td><td>' . esc_html( number_format_i18n( $r['clicks'] ) ) . '</td><td>' . esc_html( ToolStats::pct( $r['click_rate'] ) ) . '</td>';
				echo '<td>' . esc_html( number_format_i18n( $r['recovered'] ) ) . '</td><td>' . esc_html( ToolStats::pct( $r['recovery_rate'] ) ) . '</td><td>' . esc_html( ToolStats::money( $r['revenue'] ) ) . '</td><td>' . esc_html( number_format_i18n( $r['failed'] ) ) . '</td></tr>';
			}
			echo '</tbody></table></div>';
			echo '<p class="description">' . esc_html__( 'A recovered order counts for the last email whose link the shopper clicked.', 'paga' ) . '</p>';
		}

		$pay = $this->s->payments()->stats( $d['from'], $d['to'] );
		if ( $pay['sent'] || $this->s->opt( 'pay_enabled', false ) ) {
			echo '<h2>' . esc_html__( 'Orders that were not paid', 'paga' ) . '</h2>';
			echo '<p>' . esc_html(
				sprintf(
					/* translators: 1: emails sent, 2: orders paid after the email, 3: amount */
					__( 'Emails sent: %1$s. Paid afterwards: %2$s, worth %3$s.', 'paga' ),
					number_format_i18n( $pay['sent'] ),
					number_format_i18n( $pay['paid'] ),
					ToolStats::money( $pay['revenue'] )
				)
			) . '</p>';
		}

		$carts = $stats->cart_rows( $d['from'], $d['to'] );

		// Products.
		$products = Stats::top_products( $carts, 5 );
		echo '<h2>' . esc_html__( 'Most abandoned products', 'paga' ) . '</h2>';
		if ( ! $products ) {
			echo '<p>' . esc_html__( 'No abandoned carts in this range.', 'paga' ) . '</p>';
		} else {
			echo '<div class="pagapress-scroll" tabindex="0" role="region" aria-label="' . esc_attr__( 'Most abandoned products', 'paga' ) . '"><table class="widefat striped pagapress-rc-products"><thead><tr><th scope="col">' . esc_html__( 'Product', 'paga' ) . '</th><th scope="col">' . esc_html__( 'Carts', 'paga' ) . '</th><th scope="col">' . esc_html__( 'Quantity', 'paga' ) . '</th><th scope="col">' . esc_html__( 'Value left in carts', 'paga' ) . '</th><th scope="col">' . esc_html__( 'Recovered', 'paga' ) . '</th></tr></thead><tbody>';
			foreach ( $products as $p ) {
				$link = get_edit_post_link( $p['product_id'] );
				echo '<tr><th scope="row">' . ( $link ? '<a href="' . esc_url( $link ) . '">' . esc_html( $p['name'] ) . '</a>' : esc_html( $p['name'] ) ) . '</th><td>' . esc_html( number_format_i18n( $p['carts'] ) ) . '</td><td>' . esc_html( wc_stock_amount( $p['quantity'] ) ) . '</td><td>' . esc_html( ToolStats::money( $p['value'] ) ) . '</td><td>' . esc_html( number_format_i18n( $p['recovered'] ) ) . '</td></tr>';
			}
			echo '</tbody></table></div>';
		}

		// Reasons.
		$ineligible = array_values( array_filter( array_column( $carts, 'ineligible' ), 'strlen' ) );
		$holdout    = count( array_filter( array_column( $carts, 'holdout' ) ) );
		$reasons    = Stats::reasons( $ineligible, $holdout, $stats->skipped_rows( $d['from'], $d['to'] ) );
		echo '<h2>' . esc_html__( 'Why carts were not emailed', 'paga' ) . '</h2>';
		if ( ! $reasons ) {
			echo '<p>' . esc_html__( 'Every abandoned cart in this range was eligible for its emails.', 'paga' ) . '</p>';
		} else {
			$kinds = array(
				'cart'  => __( 'Whole cart', 'paga' ),
				'email' => __( 'One email', 'paga' ),
			);
			echo '<div class="pagapress-scroll" tabindex="0" role="region" aria-label="' . esc_attr__( 'Why carts were not emailed', 'paga' ) . '"><table class="widefat striped pagapress-rc-reasons"><thead><tr><th scope="col">' . esc_html__( 'Reason', 'paga' ) . '</th><th scope="col">' . esc_html__( 'Skipped', 'paga' ) . '</th><th scope="col">' . esc_html__( 'Count', 'paga' ) . '</th></tr></thead><tbody>';
			foreach ( $reasons as $r ) {
				echo '<tr><th scope="row">' . esc_html( $r['label'] ) . '</th><td>' . esc_html( $kinds[ $r['kind'] ] ) . '</td><td>' . esc_html( number_format_i18n( $r['count'] ) ) . '</td></tr>';
			}
			echo '</tbody></table></div>';
			echo '<p class="description">' . esc_html__( 'Rules for who gets reminders are on the Settings tab.', 'paga' ) . '</p>';
		}
	}

	private function render_list(): void {
		if ( ! empty( $_GET['failed'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display filter.
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'Showing carts with a message that could not be sent.', 'paga' ) . ' <a href="' . esc_url( $this->url( array( 'tab' => 'carts' ) ) ) . '">' . esc_html__( 'Show all carts', 'paga' ) . '</a></p></div>';
		}
		$table = new CartsTable( $this->s );
		$table->prepare_items();
		$table->views();
		echo '<form method="get">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '" /><input type="hidden" name="tab" value="carts" />';
		foreach ( array( 'status', 'from', 'to', 'failed' ) as $keep ) {
			if ( ! empty( $_GET[ $keep ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				echo '<input type="hidden" name="' . esc_attr( $keep ) . '" value="' . esc_attr( sanitize_text_field( wp_unslash( $_GET[ $keep ] ) ) ) . '" />'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			}
		}
		$table->search_box( __( 'Search email or phone', 'paga' ), 'pagapress-rc-search' );
		echo '</form>';
		echo '<form method="post" action="' . esc_url( $this->url( array( 'tab' => 'carts' ) ) ) . '">';
		echo '<input type="hidden" name="pagapress_rc_bulk" value="1" />';
		$table->display();
		echo '</form>';
	}

	private function render_detail( int $id ): void {
		$cart = $this->s->repo()->find( $id );
		echo '<p><a href="' . esc_url( $this->url( array( 'tab' => 'carts' ) ) ) . '">' . \PagaPress\Admin\Shell::arrow( true ) . ' ' . esc_html__( 'All carts', 'paga' ) . '</a></p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A fixed entity.
		if ( ! $cart ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Cart not found.', 'paga' ) . '</p></div>';
			return;
		}
		$labels = Status::labels();
		$action = function ( $do, $label, $primary = false ) use ( $id ) {
			$url = wp_nonce_url( admin_url( 'admin-post.php?action=pagapress_rc_action&do=' . $do . '&cart=' . $id . '&back=detail' ), 'pagapress_rc_action_' . $id );
			return '<a class="button' . ( $primary ? ' button-primary' : '' ) . ( 'delete' === $do ? ' pagapress-confirm button-link-delete' : '' ) . '" href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a> ';
		};
		/* translators: %d: cart id */
		echo '<h2>' . esc_html( sprintf( __( 'Cart #%d', 'paga' ), $id ) ) . ' <span class="pagapress-rc-status pagapress-rc-status--' . esc_attr( $cart['status'] ) . '">' . esc_html( $labels[ $cart['status'] ] ?? $cart['status'] ) . '</span></h2>';

		echo '<p class="pagapress-rc-actions">';
		if ( in_array( $cart['status'], array( Status::ACTIVE, Status::ABANDONED ), true ) && '' !== $cart['email'] && $cart['next_step'] > 0 ) {
			echo $action( 'send_now', __( 'Send next message now', 'paga' ), true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		if ( Status::ABANDONED === $cart['status'] ) {
			echo $cart['paused'] ? $action( 'resume', __( 'Resume', 'paga' ) ) : $action( 'pause', __( 'Pause', 'paga' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo $action( 'cancel', __( 'Cancel remaining messages', 'paga' ) ) . $action( 'mark_lost', __( 'Give up on this cart', 'paga' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo $action( 'export', __( 'Export CSV', 'paga' ) ) . $action( 'delete', __( 'Delete', 'paga' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '</p>';
		if ( Link::recoverable( $cart ) ) {
			$this->render_copy_link( $id );
		}

		$order_html = '—';
		if ( $cart['order_id'] && ( $order = wc_get_order( (int) $cart['order_id'] ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.Found, Squiz.PHP.DisallowMultipleAssignments.FoundInControlStructure
			$order_html = '<a href="' . esc_url( $order->get_edit_order_url() ) . '">#' . esc_html( $order->get_order_number() ) . '</a> · ' . wp_kses_post( wc_price( (float) $cart['order_total'], array( 'currency' => $order->get_currency() ) ) );
		}
		$next = Status::ABANDONED === $cart['status'] && $cart['next_send_gmt']
			/* translators: 1: step, 2: time */
			? sprintf( /* translators: 1: step, 2: time */ __( 'Email %1$d at %2$s', 'paga' ), (int) $cart['next_step'], self::human_time( (string) $cart['next_send_gmt'] ) )
			: '—';
		$utm = array();
		foreach ( (array) $cart['utm'] as $k => $v ) {
			$utm[] = $k . '=' . $v;
		}
		$rows = array(
			__( 'Email', 'paga' )          => esc_html( $cart['email'] ?: '—' ),
			__( 'Phone', 'paga' )          => esc_html( $cart['phone'] ?: '—' ),
			__( 'Name', 'paga' )           => esc_html( trim( $cart['first_name'] . ' ' . $cart['last_name'] ) ?: '—' ),
			__( 'Customer', 'paga' )       => $cart['user_id'] ? '<a href="' . esc_url( get_edit_user_link( (int) $cart['user_id'] ) ) . '">#' . (int) $cart['user_id'] . '</a>' : esc_html__( 'Guest', 'paga' ),
			__( 'Cart total', 'paga' )     => wp_kses_post( wc_price( (float) $cart['total'], array( 'currency' => (string) $cart['currency'] ) ) ),
			__( 'Language', 'paga' )       => esc_html( $cart['locale'] ?: '—' ),
			__( 'Country', 'paga' )        => esc_html( $cart['country'] ?: '—' ),
			__( 'Created', 'paga' )        => esc_html( self::human_time( (string) $cart['created_gmt'] ) ),
			__( 'Last activity', 'paga' )  => esc_html( self::human_time( (string) $cart['last_activity_gmt'] ) ),
			__( 'Abandoned', 'paga' )      => esc_html( self::human_time( (string) $cart['abandoned_at_gmt'] ) ),
			__( 'Next message', 'paga' )   => esc_html( $next ) . ( $cart['paused'] ? ' <em>' . esc_html__( '(paused)', 'paga' ) . '</em>' : '' ),
			__( 'Reminders', 'paga' )      => esc_html( self::reminders_text( $cart ) ),
			__( 'Order', 'paga' )          => $order_html,
			__( 'Consent', 'paga' )        => esc_html( $cart['consent_source'] ? $cart['consent_source'] . ' · ' . self::human_time( (string) $cart['consent_gmt'] ) . ' · ' . __( 'text version', 'paga' ) . ' ' . $cart['consent_hash'] : '—' ),
			__( 'SMS consent', 'paga' )    => esc_html( $cart['sms_consent_gmt'] ? self::human_time( (string) $cart['sms_consent_gmt'] ) : '—' ),
			__( 'UTM', 'paga' )            => esc_html( $utm ? implode( ' · ', $utm ) : '—' ),
			__( 'Browser', 'paga' )        => esc_html( $cart['user_agent'] ?: '—' ),
		);
		if ( ! empty( $cart['meta']['blocked_reason'] ) ) {
			$rows[ __( 'Blocked because', 'paga' ) ] = esc_html( Progress::blocked_label( (string) $cart['meta']['blocked_reason'] ) );
		}
		echo '<div class="pagapress-rc-detail"><div class="pagapress-rc-detail__main">';
		echo '<table class="widefat striped pagapress-rc-kv"><tbody>';
		foreach ( $rows as $k => $v ) {
			echo '<tr><th scope="row">' . esc_html( $k ) . '</th><td>' . $v . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		}
		echo '</tbody></table></div><div class="pagapress-rc-detail__side">';

		echo '<h3>' . esc_html__( 'Items', 'paga' ) . '</h3>';
		echo wp_kses_post( $this->s->emails()->items_html( $cart ) );
		if ( $cart['coupons'] ) {
			echo '<p>' . esc_html__( 'Coupons in cart:', 'paga' ) . ' <code>' . esc_html( implode( ', ', (array) $cart['coupons'] ) ) . '</code></p>';
		}

		echo '<h3>' . esc_html__( 'Timeline', 'paga' ) . '</h3>';
		$messages = $this->s->repo()->messages_for( $id );
		if ( ! $messages ) {
			echo '<p class="description">' . esc_html__( 'No messages yet.', 'paga' ) . '</p>';
		} else {
			echo '<ol class="pagapress-rc-timeline">';
			foreach ( $messages as $m ) {
				$bits = array();
				if ( $m['sent_gmt'] ) {
					/* translators: %s: time */
					$bits[] = sprintf( __( 'sent %s', 'paga' ), self::human_time( (string) $m['sent_gmt'] ) );
				} elseif ( 'scheduled' === $m['status'] && $m['scheduled_gmt'] ) {
					/* translators: %s: time */
					$bits[] = sprintf( __( 'scheduled for %s', 'paga' ), self::human_time( (string) $m['scheduled_gmt'] ) );
				}
				if ( $m['clicked_gmt'] ) {
					/* translators: %s: time */
					$bits[] = sprintf( __( 'clicked %s', 'paga' ), self::human_time( (string) $m['clicked_gmt'] ) );
				}
				if ( (int) $m['attempts'] > 1 ) {
					/* translators: %d: attempts */
					$bits[] = sprintf( _n( '%d attempt', '%d attempts', (int) $m['attempts'], 'paga' ), (int) $m['attempts'] );
				}
				if ( $m['coupon_code'] ) {
					$bits[] = __( 'coupon', 'paga' ) . ' ' . $m['coupon_code'];
				}
				if ( $m['error'] ) {
					$reasons = Stats::reason_labels();
					if ( 'failed' === $m['status'] ) {
						$bits[] = Problem::describe( (string) $m['error'], (string) $m['channel'] );
					} elseif ( 0 === strpos( (string) $m['error'], 'no_coupon:' ) ) {
						$bits[] = __( 'sent without a coupon', 'paga' );
					} else {
						$bits[] = $reasons[ $m['error'] ] ?? Problem::clean( (string) $m['error'] );
					}
				}
				if ( 0 === (int) $m['step'] ) {
					$title = __( 'Cart link (sent to another tool)', 'paga' );
				} elseif ( 'sms' === $m['channel'] ) {
					/* translators: %d: number of the text message */
					$title = sprintf( __( 'Text message %d', 'paga' ), (int) $m['step'] );
				} else {
					/* translators: %d: email number */
					$title = sprintf( __( 'Email %d', 'paga' ), (int) $m['step'] );
				}
				echo '<li class="pagapress-rc-timeline__item pagapress-rc-timeline__item--' . esc_attr( $m['status'] ) . '"><strong>' . esc_html( $title ) . '</strong> <span class="pagapress-rc-badge">' . esc_html( Progress::message_label( (string) $m['status'] ) ) . '</span><br /><span class="description">' . esc_html( implode( ' · ', $bits ) ) . '</span></li>';
			}
			echo '</ol>';
		}
		echo '</div></div>';
	}

	/** Whether this cart can get reminders, and if not why. The status comes first: it overrules the rest. */
	public static function reminders_text( array $cart ): string {
		switch ( $cart['status'] ?? '' ) {
			case Status::ANONYMOUS:
				return __( 'None: no email address yet', 'paga' );
			case Status::UNSUBSCRIBED:
				return __( 'None: the shopper unsubscribed', 'paga' );
			case Status::BLOCKED:
				return __( 'None: the cart was blocked', 'paga' );
			case Status::CONVERTED:
			case Status::RECOVERED:
				return __( 'None: the order is placed', 'paga' );
			case Status::LOST:
				return __( 'None: the cart was not recovered', 'paga' );
		}
		if ( ! empty( $cart['meta']['ineligible'] ) ) {
			return Rules::label( (string) $cart['meta']['ineligible'] );
		}
		if ( ! empty( $cart['meta']['stopped'] ) ) {
			$why = array(
				'cancelled_by_admin' => __( 'None: you cancelled them', 'paga' ),
				'newer_cart'         => __( 'None: this shopper has a newer cart', 'paga' ),
				'too_late'           => __( 'None: it was too late for the next one', 'paga' ),
			);
			return $why[ $cart['meta']['stopped'] ] ?? __( 'None: an email could not be sent', 'paga' );
		}
		return ! empty( $cart['holdout'] ) ? __( 'None: in the control group', 'paga' ) : __( 'Allowed', 'paga' );
	}

	/** The button that makes a fresh link for the owner to paste into a chat or an email of their own. */
	private function render_copy_link( int $id ): void {
		echo '<div class="pagapress-rc-copy" data-cart="' . (int) $id . '" data-nonce="' . esc_attr( wp_create_nonce( 'pagapress_rc_link_' . $id ) ) . '">';
		echo '<p><button type="button" class="button pagapress-rc-copy__button">' . esc_html__( 'Copy recovery link', 'paga' ) . '</button> <span class="pagapress-rc-copy__said" role="status"></span></p>';
		echo '<div class="pagapress-rc-copy__box" hidden>';
		echo '<label class="screen-reader-text" for="pagapress-rc-link">' . esc_html__( 'Recovery link', 'paga' ) . '</label>';
		echo '<input type="text" readonly class="large-text code" id="pagapress-rc-link" dir="ltr" />';
		echo '<p class="description pagapress-rc-copy__note"></p>';
		echo '</div></div>';
	}

	public function copy_link(): void {
		$id = isset( $_POST['cart'] ) ? absint( $_POST['cart'] ) : 0;
		if ( ! current_user_can( self::CAP ) || ! check_ajax_referer( 'pagapress_rc_link_' . $id, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed.', 'paga' ) ), 403 );
		}
		$cart = $this->s->repo()->find( $id );
		if ( ! $cart || ! Link::recoverable( $cart ) ) {
			wp_send_json_error( array( 'message' => __( 'This cart can no longer be recovered.', 'paga' ) ), 409 );
		}
		$link = $this->s->link()->manual_link( $cart );
		wp_send_json_success(
			array(
				'url'  => $link['url'],
				/* translators: %s: date and time */
				'note' => sprintf( __( 'Works until %s. It reopens this cart at checkout; it never signs anybody in and does not count as an email click. Share it only with this shopper.', 'paga' ), self::human_time( Services::gmt( $link['expires'] ) ) ),
			)
		);
	}

	private function render_sequence(): void {
		$steps   = $this->s->steps();
		$sms_on  = (bool) $this->s->opt( 'sms_enabled', false );
		$units   = array(
			'minutes' => __( 'minutes', 'paga' ),
			'hours'   => __( 'hours', 'paga' ),
			'days'    => __( 'days', 'paga' ),
		);
		echo '<p>' . esc_html__( 'Up to five emails, timed from the moment a cart is left. Nothing is sent to someone who has ordered or unsubscribed.', 'paga' ) . '</p>';
		echo '<details class="pagapress-rc-tags"><summary>' . esc_html__( 'What the words in {brackets} stand for', 'paga' ) . '</summary><ul>';
		foreach ( MergeTags::descriptions() as $tag => $desc ) {
			echo '<li><code>{' . esc_html( $tag ) . '}</code> ' . esc_html( $desc ) . '</li>';
		}
		echo '<li><code>{if_coupon}…{/if_coupon}</code> ' . esc_html__( 'Shown only when a coupon was issued (and {if_no_coupon}…{/if_no_coupon} otherwise).', 'paga' ) . '</li>';
		echo '</ul></details>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="pagapress-rc-sequence">';
		wp_nonce_field( 'pagapress_rc_save_sequence' );
		echo '<input type="hidden" name="action" value="pagapress_rc_save_sequence" />';
		foreach ( $steps as $n => $step ) {
			$p    = 'steps[' . $n . ']';
			$id   = 'pagapress-rc-step-' . $n;
			$open = $step['enabled'] || 1 === $n ? ' open' : '';
			echo '<details class="pagapress-rc-step" id="' . esc_attr( $id ) . '"' . esc_attr( $open ) . '><summary>';
			/* translators: %d: email number */
			echo '<strong>' . esc_html( sprintf( __( 'Email %d', 'paga' ), $n ) ) . '</strong> ';
			/* translators: %s: length of time */
			echo '<span class="pagapress-rc-step__meta">' . ( $step['enabled'] ? esc_html( sprintf( __( 'after %s', 'paga' ), Progress::duration( (int) $step['delay_minutes'] ) ) ) . ( $step['coupon'] ? ' · ' . esc_html__( 'coupon', 'paga' ) : '' ) : esc_html__( 'off', 'paga' ) ) . '</span></summary>';
			echo '<div class="pagapress-rc-editor"><div class="pagapress-rc-editor__form">';
			echo '<table class="form-table" role="presentation"><tbody>';
			echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '-enabled">' . esc_html__( 'Send this email', 'paga' ) . '</label></th><td><input type="hidden" name="' . esc_attr( $p ) . '[enabled]" value="0" /><input type="checkbox" id="' . esc_attr( $id ) . '-enabled" name="' . esc_attr( $p ) . '[enabled]" value="1"' . checked( $step['enabled'], true, false ) . ' /></td></tr>';
			echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '-tpl">' . esc_html__( 'Start from a template', 'paga' ) . '</label></th><td><select id="' . esc_attr( $id ) . '-tpl" class="pagapress-rc-template" data-step="' . esc_attr( $id ) . '"><option value="">' . esc_html__( 'Choose…', 'paga' ) . '</option>';
			foreach ( Sequence::templates() as $key => $tpl ) {
				echo '<option value="' . esc_attr( $key ) . '">' . esc_html( $tpl['label'] ) . '</option>';
			}
			echo '</select> <span class="description">' . esc_html__( 'Fills the subject, heading and text. Nothing is saved until you save.', 'paga' ) . '</span></td></tr>';
			echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '-delay">' . esc_html__( 'Send after', 'paga' ) . '</label></th><td><input type="number" min="0" max="999" class="small-text" id="' . esc_attr( $id ) . '-delay" name="' . esc_attr( $p ) . '[delay]" value="' . esc_attr( (string) $step['delay'] ) . '" /> ';
			echo '<label class="screen-reader-text" for="' . esc_attr( $id ) . '-unit">' . esc_html__( 'Unit', 'paga' ) . '</label><select id="' . esc_attr( $id ) . '-unit" name="' . esc_attr( $p ) . '[unit]">';
			foreach ( $units as $u => $label ) {
				echo '<option value="' . esc_attr( $u ) . '"' . selected( $step['unit'], $u, false ) . '>' . esc_html( $label ) . '</option>';
			}
			echo '</select> <span class="description">' . esc_html__( 'after the cart was left', 'paga' ) . '</span></td></tr>';
			foreach ( array(
				'subject'   => __( 'Subject', 'paga' ),
				'preheader' => __( 'Preview text in the inbox', 'paga' ),
				'heading'   => __( 'Heading', 'paga' ),
			) as $field => $label ) {
				echo '<tr><th scope="row"><label for="' . esc_attr( $id . '-' . $field ) . '">' . esc_html( $label ) . '</label></th><td><input type="text" class="large-text pagapress-rc-tag-target" id="' . esc_attr( $id . '-' . $field ) . '" name="' . esc_attr( $p . '[' . $field . ']' ) . '" value="' . esc_attr( $step[ $field ] ) . '" /></td></tr>';
			}
			// WordPress's editor wants an id of small letters and underscores only.
			$editor = 'pagapress_rc_body_' . (int) $n;
			echo '<tr><th scope="row"><label for="' . esc_attr( $editor ) . '">' . esc_html__( 'Email text', 'paga' ) . '</label></th><td class="pagapress-rc-body">';
			$this->tag_buttons( $editor );
			wp_editor(
				(string) $step['body'],
				$editor,
				array(
					'textarea_name' => $p . '[body]',
					'textarea_rows' => 12,
					'media_buttons' => false,
					'wpautop'       => false, // Keep the stored HTML as it is.
					'editor_class'  => 'pagapress-rc-tag-target pagapress-rc-editor-body',
					'tinymce'       => array(
						'toolbar1' => 'formatselect,bold,italic,bullist,numlist,alignleft,aligncenter,alignright,link,unlink,undo,redo,removeformat',
						'toolbar2' => '',
					),
				)
			);
			echo '</td></tr>';
			echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '-coupon">' . esc_html__( 'Include a coupon', 'paga' ) . '</label></th><td><input type="hidden" name="' . esc_attr( $p ) . '[coupon]" value="0" /><input type="checkbox" id="' . esc_attr( $id ) . '-coupon" name="' . esc_attr( $p ) . '[coupon]" value="1"' . checked( $step['coupon'], true, false ) . ' aria-describedby="' . esc_attr( $id ) . '-coupon-help" /><p class="description" id="' . esc_attr( $id ) . '-coupon-help">' . esc_html__( 'Set up in Settings, "Coupon in the reminders". Put {coupon_code} and {coupon_expiry} in the text.', 'paga' ) . '</p></td></tr>';
			echo '<tr' . ( $sms_on ? '' : ' class="pagapress-rc-muted"' ) . '><th scope="row"><label for="' . esc_attr( $id ) . '-sms">' . esc_html__( 'Also send a text message', 'paga' ) . '</label></th><td><input type="hidden" name="' . esc_attr( $p ) . '[sms]" value="0" /><input type="checkbox" id="' . esc_attr( $id ) . '-sms" name="' . esc_attr( $p ) . '[sms]" value="1"' . checked( $step['sms'], true, false ) . ' />';
			if ( ! $sms_on ) {
				echo ' <span class="description">' . esc_html__( 'Text messages are switched off in Settings.', 'paga' ) . '</span>';
			}
			echo '<br /><label for="' . esc_attr( $id ) . '-smsbody" class="screen-reader-text">' . esc_html__( 'Text message', 'paga' ) . '</label><textarea class="large-text" rows="2" id="' . esc_attr( $id ) . '-smsbody" name="' . esc_attr( $p ) . '[sms_body]" placeholder="' . esc_attr__( '{store_name}: your cart is saved. Finish your order: {recovery_link} Reply STOP to opt out.', 'paga' ) . '">' . esc_textarea( $step['sms_body'] ) . '</textarea></td></tr>';
			echo '</tbody></table>';
			echo '<p><button type="submit" class="button" name="test_step" value="' . (int) $n . '">' . esc_html__( 'Save and send me a test of this email', 'paga' ) . '</button></p>';
			echo '</div>';
			/* translators: %d: step number */
			$ptitle = sprintf( __( 'Preview of email %d', 'paga' ), $n );
			echo '<div class="pagapress-rc-preview" data-step="' . esc_attr( $id ) . '" data-prefix="' . esc_attr( $p ) . '" hidden>';
			echo '<div class="pagapress-rc-preview__bar"><strong>' . esc_html__( 'Preview', 'paga' ) . '</strong> <span class="description">' . esc_html__( 'with sample data', 'paga' ) . '</span>';
			echo '<span class="pagapress-rc-preview__sizes" role="group" aria-label="' . esc_attr__( 'Preview size', 'paga' ) . '"><button type="button" class="button button-small" data-size="desktop" aria-pressed="true">' . esc_html__( 'Desktop', 'paga' ) . '</button><button type="button" class="button button-small" data-size="phone" aria-pressed="false">' . esc_html__( 'Phone', 'paga' ) . '</button></span></div>';
			echo '<div class="pagapress-rc-preview__inbox"><span class="pagapress-rc-preview__subject"></span><span class="pagapress-rc-preview__preheader"></span></div>';
			echo '<div class="pagapress-rc-preview__frame"><iframe title="' . esc_attr( $ptitle ) . '" sandbox="" loading="lazy"></iframe></div>';
			echo '<p class="pagapress-rc-preview__status description" role="status"></p>';
			echo '</div></div>';
			echo '</details>';
		}
		submit_button( __( 'Save emails', 'paga' ) );
		echo '</form>';
	}

	private function tag_buttons( string $target ): void {
		echo '<div class="pagapress-rc-tagbar" role="group" aria-label="' . esc_attr__( 'Insert at the cursor', 'paga' ) . '"><span class="description">' . esc_html__( 'Insert:', 'paga' ) . '</span> ';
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
			return $ts ? sprintf( __( '%s ago', 'paga' ), human_time_diff( $ts, Services::now() ) ) : __( 'never', 'paga' );
		};
		$ok   = '<span class="pagapress-rc-ok">' . esc_html__( 'OK', 'paga' ) . '</span> ';
		$warn = '<span class="pagapress-rc-warn">' . esc_html__( 'Check', 'paga' ) . '</span> ';

		$failed = (int) ( $msg['failed'] ?? 0 );
		$rows   = array(
			__( 'Last problem', 'paga' )         => $this->last_problem(),
			__( 'Last cart saved', 'paga' )      => esc_html( $ago( $last_cap ) ),
			__( 'Last look for due emails', 'paga' ) => ( $disp->is_stale() ? $warn : $ok ) . esc_html( $ago( $last_run ) ) . ( $next_run ? ' · ' . esc_html( sprintf( /* translators: %s: time */ __( 'next in %s', 'paga' ), human_time_diff( Services::now(), (int) $next_run ) ) ) : '' ),
			__( 'Last message sent', 'paga' )    => esc_html( $ago( $last_snd ) ),
			__( 'Timed sending', 'paga' )        => ( function_exists( 'as_schedule_recurring_action' ) ? $ok . esc_html__( 'Looks for due emails every 5 minutes', 'paga' ) : $warn . esc_html__( 'Not available. Update WooCommerce.', 'paga' ) ) . ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ? ' · ' . esc_html__( 'WordPress\'s own timer is switched off (DISABLE_WP_CRON). Ask your host to open wp-cron.php every 5 minutes.', 'paga' ) : '' ),
			__( 'Carts waiting for an email', 'paga' ) => esc_html( number_format_i18n( $queued ) ),
			__( 'Messages sent', 'paga' )        => esc_html( number_format_i18n( (int) ( $msg['sent'] ?? 0 ) + (int) ( $msg['clicked'] ?? 0 ) ) ),
			__( 'Could not be sent', 'paga' )    => $failed ? $warn . '<a href="' . esc_url( $this->url( array( 'tab' => 'carts', 'failed' => 1 ) ) ) . '">' . esc_html( number_format_i18n( $failed ) ) . '</a>' : $ok . '0',
			__( 'Not sent on purpose', 'paga' )  => esc_html( number_format_i18n( (int) ( $msg['skipped'] ?? 0 ) ) ) . ' <span class="description">' . esc_html__( '(already ordered, unsubscribed, no consent…)', 'paga' ) . '</span>',
			__( 'On the do-not-email list', 'paga' ) => esc_html( number_format_i18n( $repo->suppression_count() ) ),
		);
		echo '<h2>' . esc_html__( 'Health', 'paga' ) . '</h2>';
		echo '<table class="widefat striped pagapress-rc-kv"><tbody>';
		foreach ( $rows as $k => $v ) {
			echo '<tr><th scope="row">' . esc_html( $k ) . '</th><td>' . $v . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		}
		echo '</tbody></table>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="pagapress-rc-inline">';
		wp_nonce_field( 'pagapress_rc_run_now' );
		echo '<input type="hidden" name="action" value="pagapress_rc_run_now" />';
		submit_button( __( 'Send what is due now', 'paga' ), 'secondary', 'submit', false );
		echo '</form>';

		// Test email.
		$user = wp_get_current_user();
		echo '<h2>' . esc_html__( 'Send a test email', 'paga' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="pagapress-rc-inline">';
		wp_nonce_field( 'pagapress_rc_test_email' );
		echo '<input type="hidden" name="action" value="pagapress_rc_test_email" />';
		echo '<label for="pagapress-rc-test-to">' . esc_html__( 'Recipient', 'paga' ) . '</label> <input type="email" required id="pagapress-rc-test-to" name="to" class="regular-text" value="' . esc_attr( $user->user_email ) . '" /> ';
		echo '<label for="pagapress-rc-test-step">' . esc_html__( 'Email', 'paga' ) . '</label> <select id="pagapress-rc-test-step" name="step">';
		for ( $i = 1; $i <= Sequence::MAX_STEPS; $i++ ) {
			echo '<option value="' . (int) $i . '">' . (int) $i . '</option>';
		}
		echo '<option value="pay">' . esc_html__( 'Order not paid', 'paga' ) . '</option>';
		echo '</select> ';
		submit_button( __( 'Send test', 'paga' ), 'secondary', 'submit', false );
		echo '<p class="description">' . esc_html__( 'Uses your WooCommerce email template and From address. If it does not arrive, install an SMTP plugin and check the spam folder.', 'paga' ) . '</p>';
		echo '</form>';

		// DNS.
		$from   = (string) get_option( 'woocommerce_email_from_address', get_option( 'admin_email' ) );
		$domain = strtolower( (string) substr( strrchr( $from, '@' ), 1 ) );
		echo '<h2>' . esc_html__( 'Sender domain (deliverability)', 'paga' ) . '</h2>';
		if ( '' === $domain ) {
			echo '<p>' . esc_html__( 'No From address configured (WooCommerce → Settings → Emails).', 'paga' ) . '</p>';
		} else {
			$dns = $this->dns( $domain );
			echo '<p>' . esc_html( sprintf( /* translators: 1: address, 2: domain */ __( 'From address %1$s → domain %2$s. For your information only; checked again every 12 hours.', 'paga' ), $from, $domain ) ) . '</p>';
			echo '<table class="widefat striped pagapress-rc-kv"><tbody>';
			echo '<tr><th scope="row">SPF</th><td>' . ( $dns['spf'] ? $ok . '<code>' . esc_html( $dns['spf'] ) . '</code>' : $warn . esc_html__( 'No SPF record found. Ask your host for the SPF record of your mail server.', 'paga' ) ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<tr><th scope="row">DMARC</th><td>' . ( $dns['dmarc'] ? $ok . '<code>' . esc_html( $dns['dmarc'] ) . '</code>' : $warn . esc_html__( 'No DMARC record found (_dmarc TXT). Gmail and Yahoo require DMARC for bulk senders.', 'paga' ) ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<tr><th scope="row">DKIM</th><td>' . esc_html__( 'Cannot be checked without knowing your provider\'s selector; make sure your SMTP service signs mail with DKIM.', 'paga' ) . '</td></tr>';
			echo '</tbody></table>';
		}

		echo '<h2>' . esc_html__( 'Webhooks', 'paga' ) . '</h2>';
		$urls = $this->s->webhooks()->urls();
		echo '<p>' . esc_html( sprintf( /* translators: %d: count */ _n( '%d webhook URL configured.', '%d webhook URLs configured.', count( $urls ), 'paga' ), count( $urls ) ) ) . '</p>';
		echo '<p><label for="pagapress-rc-secret">' . esc_html__( 'Signing secret', 'paga' ) . '</label><br /><input type="text" readonly class="large-text code" id="pagapress-rc-secret" value="' . esc_attr( $this->s->webhook_secret() ) . '" /></p>';
		echo '<p class="description">' . esc_html__( 'Verify: hex(HMAC-SHA256(secret, X-PagaPress-Timestamp + "." + raw body)) equals the X-PagaPress-Signature header after "sha256=". Reject timestamps older than 5 minutes.', 'paga' ) . '</p>';
	}

	/** When a message last could not be sent (30 days), why, and which cart. Escaped HTML. */
	private function last_problem(): string {
		$last = $this->s->repo()->latest_failure( Services::gmt( Services::now() - 30 * DAY_IN_SECONDS ) );
		if ( ! $last ) {
			return esc_html__( 'None', 'paga' );
		}
		$when = self::human_time( (string) ( $last['scheduled_gmt'] ? $last['scheduled_gmt'] : $last['created_gmt'] ) );
		return '<strong>' . esc_html( $when ) . '</strong>: ' . esc_html( Problem::describe( (string) $last['error'], (string) $last['channel'] ) )
			/* translators: %d: cart number */
			. ' <a href="' . esc_url( $this->url( array( 'tab' => 'carts', 'cart' => (int) $last['cart_id'] ) ) ) . '">' . esc_html( sprintf( __( 'Cart #%d', 'paga' ), (int) $last['cart_id'] ) ) . '</a>';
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
						'tab'            => 'carts',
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
		foreach ( array( 'tab', 'status', 's', 'from', 'to', 'failed', 'orderby', 'order', 'paged' ) as $k ) {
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
			wp_die( esc_html__( 'Not allowed.', 'paga' ), 403 );
		}
		check_admin_referer( 'pagapress_rc_action_' . $id );
		$do   = isset( $_GET['do'] ) ? sanitize_key( wp_unslash( $_GET['do'] ) ) : '';
		$back = isset( $_GET['back'] ) && 'detail' === $_GET['back'] && 'delete' !== $do ? array( 'cart' => $id ) : self::list_state_from_url( (string) wp_get_referer() );
		if ( 'export' === $do ) {
			$this->export( array( $id ) );
		}
		list( $msg, $type ) = $this->apply( $do, array( $id ) );
		$this->back( $msg, $type, $back );
	}

	public function handle_bulk(): void {
		if ( empty( $_POST['pagapress_rc_bulk'] ) || ! isset( $_GET['page'] ) || self::SLUG !== $_GET['page'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended
			return;
		}
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Not allowed.', 'paga' ), 403 );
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
		list( $msg, $type ) = $this->apply( $do, $ids );
		$this->back( $msg, $type, self::list_state_from_url( (string) wp_get_referer() ) );
	}

	/** Apply an action to carts; returns the notice and its type. */
	private function apply( string $do, array $ids ): array {
		$repo   = $this->s->repo();
		$done   = 0;
		$unsent = array(); // Why an email did not go out, one reason per cart.
		$steps  = $this->s->steps();
		foreach ( $ids as $id ) {
			$cart = $repo->find( (int) $id );
			if ( ! $cart ) {
				continue;
			}
			switch ( $do ) {
				case 'send_now':
					$r = $this->s->dispatcher()->send_now( (int) $id );
					if ( 'sent' === $r ) {
						$done++;
					} else {
						$unsent[] = $this->unsent_reason( $r, (int) $id );
					}
					break;
				case 'pause':
					$repo->update( (int) $id, array( 'paused' => 1 ) );
					$done++;
					break;
				case 'resume':
					$data = array( 'paused' => 0 );
					if ( Status::ABANDONED === $cart['status'] && Services::ts( $cart['next_send_gmt'] ) < Services::now() && $cart['next_step'] > 0 && ! $cart['holdout'] ) {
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
		if ( 'send_now' === $do ) {
			return self::send_notice( $done, $unsent );
		}
		return array( self::done_message( $do, $done ), 'success' );
	}

	/** Why "send now" sent nothing for a cart. $result is what Dispatcher::send_now() answered. */
	private function unsent_reason( string $result, int $id ): string {
		$repo   = $this->s->repo();
		$labels = Stats::reason_labels();
		if ( 'failed' === $result || 'retry' === $result ) {
			$error = '';
			foreach ( $repo->messages_for( $id ) as $message ) {
				if ( 'email' === $message['channel'] && 'failed' === $message['status'] && $message['error'] ) {
					$error = (string) $message['error'];
				}
			}
			return Problem::describe( $error );
		}
		if ( 0 === strpos( $result, 'skipped:' ) ) {
			$code = substr( $result, 8 );
			return $labels[ $code ] ?? $code;
		}
		if ( 'duplicate' === $result ) {
			return __( 'That email was already sent.', 'paga' );
		}
		if ( 'locked' === $result ) {
			return __( 'Paga is busy with this cart. Try again in a minute.', 'paga' );
		}
		$cart = $repo->find( $id );
		if ( $cart && Status::ABANDONED !== $cart['status'] ) {
			return Status::labels()[ $cart['status'] ] ?? $labels['status'];
		}
		if ( $cart && ! empty( $cart['meta']['stopped'] ) ) {
			$why = array(
				'cancelled_by_admin' => __( 'You cancelled the emails of this cart.', 'paga' ),
				'newer_cart'         => __( 'The emails go to a newer cart of this shopper.', 'paga' ),
				'too_late'           => __( 'The emails stopped, because it was too late for the next one.', 'paga' ),
			);
			return $why[ $cart['meta']['stopped'] ] ?? __( 'The emails stopped, because one could not be sent.', 'paga' );
		}
		return __( 'There is no email left to send.', 'paga' );
	}

	/**
	 * The notice after "send now".
	 *
	 * @param int      $sent   Carts that got an email.
	 * @param string[] $unsent One reason for each cart that did not.
	 * @return array{0: string, 1: string} Message and notice type.
	 */
	public static function send_notice( int $sent, array $unsent ): array {
		if ( ! $unsent && $sent ) {
			return array( self::done_message( 'send_now', $sent ), 'success' );
		}
		$total = $sent + count( $unsent );
		/* translators: 1: number of carts that got an email, 2: number of carts chosen */
		$text = $sent ? sprintf( _n( 'The next email was sent for %1$d of %2$d cart.', 'The next email was sent for %1$d of %2$d carts.', $total, 'paga' ), $sent, $total ) : __( 'No email was sent.', 'paga' );
		if ( $unsent ) {
			$counts = array_count_values( $unsent );
			arsort( $counts );
			$why   = count( $counts ) > 1 ? /* translators: %s: why an email was not sent */ __( 'Most common reason: %s', 'paga' ) : /* translators: %s: why an email was not sent */ __( 'Reason: %s', 'paga' );
			$text .= ' ' . sprintf( $why, (string) key( $counts ) );
		}
		return array( $text, 'warning' );
	}

	/** What a row or bulk action did, in words. */
	public static function done_message( string $do, int $n ): string {
		$messages = array(
			/* translators: %d: number of carts */
			'send_now'  => _n( 'The next email was sent for %d cart.', 'The next email was sent for %d carts.', $n, 'paga' ),
			/* translators: %d: number of carts */
			'pause'     => _n( 'Emails paused for %d cart.', 'Emails paused for %d carts.', $n, 'paga' ),
			/* translators: %d: number of carts */
			'resume'    => _n( 'Emails resumed for %d cart.', 'Emails resumed for %d carts.', $n, 'paga' ),
			/* translators: %d: number of carts */
			'cancel'    => _n( 'No more emails for %d cart.', 'No more emails for %d carts.', $n, 'paga' ),
			/* translators: %d: number of carts */
			'mark_lost' => _n( '%d cart marked as not recovered.', '%d carts marked as not recovered.', $n, 'paga' ),
			/* translators: %d: number of carts */
			'delete'    => _n( '%d cart deleted.', '%d carts deleted.', $n, 'paga' ),
		);
		/* translators: %d: number of carts */
		return sprintf( $messages[ $do ] ?? _n( '%d cart updated.', '%d carts updated.', $n, 'paga' ), $n );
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

	/** One posted step, sanitized (saving and the live preview use the same rules). */
	public static function clean_step( array $in ): array {
		return array(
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

	/** Live preview of an unsaved email (admin-ajax): the same sanitizing and build as a real send, sample data. */
	public function preview(): void {
		if ( ! current_user_can( self::CAP ) || ! check_ajax_referer( 'pagapress_rc_preview', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed.', 'paga' ) ), 403 );
		}
		$in = isset( $_POST['step'] ) && is_array( $_POST['step'] ) ? wp_unslash( $_POST['step'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized in clean_step().
		wp_send_json_success( $this->s->emails()->preview( self::clean_step( $in ) ) );
	}

	public function save_sequence(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Not allowed.', 'paga' ), 403 );
		}
		check_admin_referer( 'pagapress_rc_save_sequence' );
		$raw   = isset( $_POST['steps'] ) && is_array( $_POST['steps'] ) ? wp_unslash( $_POST['steps'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized per field below.
		$steps = array();
		$saved = Sequence::normalize( $this->s->opt( 'sequence', Sequence::defaults() ) );
		for ( $n = 1; $n <= Sequence::MAX_STEPS; $n++ ) {
			$posted = isset( $raw[ $n ] ) && is_array( $raw[ $n ] ) ? $raw[ $n ] : array();
			$step   = self::clean_step( $posted );
			// An email that was only opened is stored as it was, tables and links untouched.
			if ( isset( $posted['body'] ) && Sequence::same_text( (string) $posted['body'], (string) $saved[ $n ]['body'] ) ) {
				$step['body'] = $saved[ $n ]['body'];
			}
			$step['body']     = MergeTags::bare_links( $step['body'] );
			$step['sms_body'] = MergeTags::bare_links( $step['sms_body'] );
			$steps[]          = $step;
		}
		// Steps keep their slot (carts mid-sequence point at a slot number); broken steps are switched off, not sent.
		$checked = Sequence::check( $steps );
		$steps   = $checked['steps'];
		$errors  = array();
		foreach ( $checked['issues'] as $issue ) {
			if ( 'no_subject' === $issue['code'] ) {
				/* translators: %d: step */
				$errors[] = sprintf( __( 'Email %d has no subject, so it was switched off.', 'paga' ), $issue['step'] );
			} elseif ( 'no_link' === $issue['code'] ) {
				/* translators: %d: step */
				$errors[] = sprintf( __( 'Email %d has no {recovery_link} or {checkout_button}, so it was switched off.', 'paga' ), $issue['step'] );
			} elseif ( 'earlier_than_previous' === $issue['code'] ) {
				/* translators: 1: step, 2: previous step */
				$errors[] = sprintf( __( 'Email %1$d is set to go out earlier than email %2$d. Emails always go out in order, so it will be sent after email %2$d.', 'paga' ), $issue['step'], $issue['previous'] );
			}
		}
		Settings::update_module( 'recovery', array( 'sequence' => $steps ) );
		do_action( 'pagapress_recovery_sequence_saved', $steps );

		$test = isset( $_POST['test_step'] ) ? absint( $_POST['test_step'] ) : 0;
		if ( $test ) {
			$res = $this->s->emails()->send_test( wp_get_current_user()->user_email, $test );
			$this->back( $res['ok'] ? __( 'Emails saved. Test email sent to you.', 'paga' ) : __( 'Emails saved, but the test email failed: ', 'paga' ) . $res['error'], $res['ok'] ? 'success' : 'error', array( 'tab' => 'sequence' ) );
		}
		$this->back( $errors ? __( 'Emails saved with warnings: ', 'paga' ) . implode( ' ', $errors ) : __( 'Emails saved.', 'paga' ), $errors ? 'error' : 'success', array( 'tab' => 'sequence' ) );
	}

	public function test_email(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Not allowed.', 'paga' ), 403 );
		}
		check_admin_referer( 'pagapress_rc_test_email' );
		$to   = isset( $_POST['to'] ) ? sanitize_email( wp_unslash( $_POST['to'] ) ) : '';
		$pay  = isset( $_POST['step'] ) && 'pay' === $_POST['step'];
		$step = isset( $_POST['step'] ) ? absint( $_POST['step'] ) : 1;
		if ( ! is_email( $to ) ) {
			$this->back( __( 'Please enter a valid recipient.', 'paga' ), 'error', array( 'tab' => 'health' ) );
		}
		$res = $pay ? $this->s->payments()->send_test( $to ) : $this->s->emails()->send_test( $to, $step );
		/* translators: %s: email */
		$this->back( $res['ok'] ? sprintf( __( 'Test email handed to the mail server for %s.', 'paga' ), $to ) : __( 'Test email failed: ', 'paga' ) . $res['error'], $res['ok'] ? 'success' : 'error', array( 'tab' => 'health' ) );
	}

	public function run_now(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Not allowed.', 'paga' ), 403 );
		}
		check_admin_referer( 'pagapress_rc_run_now' );
		$this->s->dispatcher()->run();
		$this->back( __( 'Done: everything that was due has been handled.', 'paga' ), 'success', array( 'tab' => 'health' ) );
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
