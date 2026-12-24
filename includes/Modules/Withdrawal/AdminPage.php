<?php
/**
 * Admin screen "Paga → Withdrawals": what came in, and what is still to do.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Withdrawal;

use PagaPress\Admin\Shell;
use PagaPress\Admin\Status;
use PagaPress\Plugin;

defined( 'ABSPATH' ) || exit;

final class AdminPage {

	const ACTION = 'pagapress_withdrawal';

	public static function url( string $do, int $id = 0 ): string {
		return wp_nonce_url( add_query_arg( array( 'action' => self::ACTION, 'do' => $do, 'id' => $id ), admin_url( 'admin-post.php' ) ), self::ACTION . $do . $id );
	}

	/** A button was pressed. */
	public static function act(): void {
		$do = isset( $_GET['do'] ) ? sanitize_key( wp_unslash( $_GET['do'] ) ) : '';
		$id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'paga' ) );
		}
		check_admin_referer( self::ACTION . $do . $id );
		$row = $id ? Requests::get( $id ) : null;
		if ( 'page' === $do && ! Page::id() ) {
			Page::make( true );
		} elseif ( $row && ( 'done' === $do || 'new' === $do ) ) {
			Requests::update( $id, array( 'status' => $do ) );
		} elseif ( $row && 'mail' === $do ) {
			$away = '' !== $row['locale'] && $row['locale'] !== determine_locale() && switch_to_locale( $row['locale'] );
			$do   = Mail::confirm( $row ) ? 'mail' : 'failed';
			if ( $away ) {
				restore_previous_locale();
			}
		} elseif ( $row && 'delete' === $do && 'done' === $row['status'] ) {
			Requests::delete( $id );
		}
		wp_safe_redirect( add_query_arg( array( 'page' => Module::SLUG, 'did' => $do ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Display only.
		$did  = isset( $_GET['did'] ) ? sanitize_key( wp_unslash( $_GET['did'] ) ) : '';
		$page = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		// phpcs:enable
		$said = array(
			'page'   => __( 'The page is there again.', 'paga' ),
			'done'   => __( 'Marked as done.', 'paga' ),
			'new'    => __( 'Back on the list of things to do.', 'paga' ),
			'mail'   => __( 'The confirmation was sent again.', 'paga' ),
			'failed' => __( 'The confirmation could not be sent. Check how your site sends email.', 'paga' ),
			'delete' => __( 'Deleted.', 'paga' ),
		);
		echo '<div class="pagapress-withdrawal-admin">';
		if ( isset( $said[ $did ] ) ) {
			echo '<div class="notice notice-' . ( 'failed' === $did ? 'error' : 'success' ) . ' inline"><p>' . esc_html( $said[ $did ] ) . '</p></div>';
		}
		Status::render( Status::of( Plugin::instance()->module( Module::ID ) ) );
		$total = Requests::count();
		if ( ! $total ) {
			Shell::empty_state( __( 'No withdrawals yet', 'paga' ), __( 'When a customer withdraws from an order, it is listed here. You get an email, and the customer gets the confirmation the law asks for.', 'paga' ) );
			echo '</div>';
			return;
		}
		echo '<p class="description">' . esc_html__( 'Paga changes neither the order nor the payment. Take the goods back, refund in the order, then mark it as done.', 'paga' ) . '</p>';
		$cols = array( __( 'Received', 'paga' ), __( 'Order', 'paga' ), __( 'Customer', 'paga' ), __( 'Withdrawn from', 'paga' ), __( 'Confirmation', 'paga' ), __( 'Action', 'paga' ) );
		echo '<table class="widefat striped pagapress-withdrawal-table"><thead><tr>';
		foreach ( $cols as $col ) {
			echo '<th scope="col">' . esc_html( $col ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( Requests::page( $page ) as $r ) {
			self::row( $r, $cols );
		}
		echo '</tbody></table>';
		$links = paginate_links( array( 'base' => add_query_arg( 'paged', '%#%', admin_url( 'admin.php?page=' . Module::SLUG ) ), 'format' => '', 'current' => $page, 'total' => (int) ceil( $total / Requests::PER_PAGE ) ) );
		if ( $links ) {
			echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post( $links ) . '</div></div>';
		}
		echo '</div>';
	}

	private static function row( array $r, array $cols ): void {
		$new   = 'new' === $r['status'];
		$order = $r['order_id'] ? wc_get_order( (int) $r['order_id'] ) : null;
		$what  = array_column( Mail::rows( $r ), 1 );
		$cell  = static function ( int $i, string $html ) use ( $cols ) {
			echo '<td data-label="' . esc_attr( $cols[ $i ] ) . '"><div>' . $html . '</div></td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the caller.
		};
		$link  = static function ( string $do, string $text, string $class = 'button' ) use ( $r ): string {
			return '<a class="' . esc_attr( $class ) . '" href="' . esc_url( self::url( $do, $r['id'] ) ) . '">' . esc_html( $text ) . '<span class="screen-reader-text"> ' . esc_html( $r['order_text'] ) . '</span></a> ';
		};
		echo '<tr' . ( $new ? ' class="is-new"' : '' ) . '>';
		$cell( 0, esc_html( Mail::when( $r ) ) );
		if ( $order instanceof \WC_Order ) {
			$done = $order->get_date_completed();
			/* translators: %s: date */
			$cell( 1, '<a href="' . esc_url( $order->get_edit_order_url() ) . '">#' . esc_html( $order->get_order_number() ) . '</a><br /><span class="description">' . esc_html( $done ? sprintf( __( 'Completed on %s', 'paga' ), wc_format_datetime( $done ) ) : wc_get_order_status_name( $order->get_status() ) ) . '</span>' );
		} else {
			$cell( 1, esc_html( $r['order_text'] ) . '<br /><strong>' . esc_html__( 'No order found with this number and email address', 'paga' ) . '</strong>' );
		}
		$cell( 2, esc_html( $r['name'] ) . '<br /><a href="mailto:' . esc_attr( $r['email'] ) . '">' . esc_html( $r['email'] ) . '</a>' );
		$cell( 3, nl2br( esc_html( $what[4] . ( isset( $what[5] ) ? "\n" . $what[5] : '' ) ) ) );
		$cell( 4, $r['mailed'] ? esc_html__( 'Sent', 'paga' ) : '<strong>' . esc_html__( 'Not sent', 'paga' ) . '</strong> ' . $link( 'mail', __( 'Send it', 'paga' ) ) );
		$cell( 5, $new ? $link( 'done', __( 'Mark as done', 'paga' ) ) : esc_html__( 'Done', 'paga' ) . '<br />' . $link( 'new', __( 'Undo', 'paga' ), '' ) . '· ' . $link( 'delete', __( 'Delete', 'paga' ), 'pagapress-delete' ) );
		echo '</tr>';
	}
}
