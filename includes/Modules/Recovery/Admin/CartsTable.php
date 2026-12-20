<?php
/**
 * Carts list (WP_List_Table): status views with counts, email search, date filter, row + bulk actions.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Recovery\Admin;

use PagaPress\Modules\Recovery\Services;
use PagaPress\Modules\Recovery\Status;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

final class CartsTable extends \WP_List_Table {

	/** @var Services */
	private $s;

	/** @var array */
	private $counts = array();

	public function __construct( Services $s ) {
		$this->s = $s;
		parent::__construct(
			array(
				'singular' => 'cart',
				'plural'   => 'carts',
				'ajax'     => false,
			)
		);
	}

	public function get_columns(): array {
		return array(
			'cb'           => '<input type="checkbox" />',
			'email'        => __( 'Shopper', 'pagapress' ),
			'status'       => __( 'Status', 'pagapress' ),
			'total'        => __( 'Cart total', 'pagapress' ),
			'items'        => __( 'Items', 'pagapress' ),
			'next'         => __( 'Next message', 'pagapress' ),
			'last_activity_gmt' => __( 'Last activity', 'pagapress' ),
		);
	}

	protected function get_sortable_columns(): array {
		return array(
			'email'             => array( 'email', false ),
			'status'            => array( 'status', false ),
			'total'             => array( 'total', false ),
			'next'              => array( 'next_send_gmt', false ),
			'last_activity_gmt' => array( 'last_activity_gmt', true ),
		);
	}

	protected function get_bulk_actions(): array {
		return array(
			'send_now'  => __( 'Send next message now', 'pagapress' ),
			'pause'     => __( 'Pause', 'pagapress' ),
			'resume'    => __( 'Resume', 'pagapress' ),
			'cancel'    => __( 'Cancel sequence', 'pagapress' ),
			'mark_lost' => __( 'Mark lost', 'pagapress' ),
			'export'    => __( 'Export CSV', 'pagapress' ),
			'delete'    => __( 'Delete', 'pagapress' ),
		);
	}

	public function current_status(): string {
		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return Status::is_valid( $status ) ? $status : '';
	}

	protected function get_views(): array {
		$base   = admin_url( 'admin.php?page=pagapress-recovery' );
		$cur    = $this->current_status();
		$labels = Status::labels();
		$all    = array_sum( $this->counts );
		$views  = array(
			'all' => sprintf( '<a href="%s"%s>%s <span class="count">(%s)</span></a>', esc_url( $base ), '' === $cur ? ' class="current" aria-current="page"' : '', esc_html__( 'All', 'pagapress' ), number_format_i18n( $all ) ),
		);
		foreach ( $labels as $status => $label ) {
			if ( empty( $this->counts[ $status ] ) && $status !== $cur ) {
				continue;
			}
			$views[ $status ] = sprintf( '<a href="%s"%s>%s <span class="count">(%s)</span></a>', esc_url( add_query_arg( 'status', $status, $base ) ), $status === $cur ? ' class="current" aria-current="page"' : '', esc_html( $label ), number_format_i18n( (int) ( $this->counts[ $status ] ?? 0 ) ) );
		}
		return $views;
	}

	public function prepare_items(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only list filters.
		$per_page    = 20;
		$this->counts = $this->s->repo()->status_counts();
		$result      = $this->s->repo()->query(
			array(
				'status'   => $this->current_status(),
				'search'   => isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '',
				'from'     => isset( $_GET['from'] ) ? sanitize_text_field( wp_unslash( $_GET['from'] ) ) : '',
				'to'       => isset( $_GET['to'] ) ? sanitize_text_field( wp_unslash( $_GET['to'] ) ) : '',
				'orderby'  => isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'last_activity_gmt',
				'order'    => isset( $_GET['order'] ) ? sanitize_key( wp_unslash( $_GET['order'] ) ) : 'desc',
				'per_page' => $per_page,
				'page'     => $this->get_pagenum(),
			)
		);
		// phpcs:enable
		$this->items           = $result['items'];
		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns(), 'email' );
		$this->set_pagination_args(
			array(
				'total_items' => $result['total'],
				'per_page'    => $per_page,
			)
		);
	}

	public function no_items(): void {
		esc_html_e( 'No carts yet. Carts appear here as soon as a shopper with a known email adds something to the cart.', 'pagapress' );
	}

	protected function column_cb( $item ): string {
		return '<label class="screen-reader-text" for="pagapress-cart-' . (int) $item['id'] . '">' . esc_html( sprintf( /* translators: %d: cart id */ __( 'Select cart #%d', 'pagapress' ), (int) $item['id'] ) ) . '</label><input type="checkbox" id="pagapress-cart-' . (int) $item['id'] . '" name="carts[]" value="' . (int) $item['id'] . '" />';
	}

	protected function column_email( $item ): string {
		$detail = admin_url( 'admin.php?page=pagapress-recovery&tab=carts&cart=' . (int) $item['id'] );
		$who    = '' !== $item['email'] ? $item['email'] : ( '' !== $item['phone'] ? $item['phone'] : __( '(anonymous)', 'pagapress' ) );
		$name   = trim( $item['first_name'] . ' ' . $item['last_name'] );
		$out    = '<strong><a class="row-title" href="' . esc_url( $detail ) . '">' . esc_html( $who ) . '</a></strong>';
		if ( '' !== $name ) {
			$out .= '<br /><span class="description">' . esc_html( $name ) . '</span>';
		}
		return $out . $this->row_actions( $this->actions_for( $item ) );
	}

	/** Row action links (nonce per cart). */
	private function actions_for( array $item ): array {
		$id   = (int) $item['id'];
		$link = static function ( $do, $label, $class = '' ) use ( $id ) {
			$url = wp_nonce_url( admin_url( 'admin-post.php?action=pagapress_rc_action&do=' . $do . '&cart=' . $id ), 'pagapress_rc_action_' . $id );
			return '<a href="' . esc_url( $url ) . '"' . ( $class ? ' class="' . esc_attr( $class ) . '"' : '' ) . '>' . esc_html( $label ) . '</a>';
		};
		$a = array(
			'view' => '<a href="' . esc_url( admin_url( 'admin.php?page=pagapress-recovery&tab=carts&cart=' . $id ) ) . '">' . esc_html__( 'View', 'pagapress' ) . '</a>',
		);
		if ( in_array( $item['status'], array( Status::ACTIVE, Status::ABANDONED ), true ) && '' !== $item['email'] ) {
			$a['send_now'] = $link( 'send_now', __( 'Send next now', 'pagapress' ) );
		}
		if ( Status::ABANDONED === $item['status'] ) {
			$a[ $item['paused'] ? 'resume' : 'pause' ] = $item['paused'] ? $link( 'resume', __( 'Resume', 'pagapress' ) ) : $link( 'pause', __( 'Pause', 'pagapress' ) );
			if ( $item['next_send_gmt'] ) {
				$a['cancel'] = $link( 'cancel', __( 'Cancel', 'pagapress' ) );
			}
			$a['mark_lost'] = $link( 'mark_lost', __( 'Mark lost', 'pagapress' ) );
		}
		$a['delete'] = $link( 'delete', __( 'Delete', 'pagapress' ), 'submitdelete pagapress-confirm' );
		return $a;
	}

	protected function column_status( $item ): string {
		$labels = Status::labels();
		$out    = '<span class="pagapress-rc-status pagapress-rc-status--' . esc_attr( $item['status'] ) . '">' . esc_html( $labels[ $item['status'] ] ?? $item['status'] ) . '</span>';
		if ( $item['paused'] ) {
			$out .= ' <span class="description">' . esc_html__( '(paused)', 'pagapress' ) . '</span>';
		}
		if ( $item['holdout'] ) {
			$out .= ' <span class="description" title="' . esc_attr__( 'Control group: receives no messages', 'pagapress' ) . '">' . esc_html__( '(holdout)', 'pagapress' ) . '</span>';
		}
		if ( $item['order_id'] ) {
			$order = wc_get_order( (int) $item['order_id'] );
			if ( $order ) {
				$out .= '<br /><a href="' . esc_url( $order->get_edit_order_url() ) . '">' . esc_html( sprintf( /* translators: %s: order number */ __( 'Order #%s', 'pagapress' ), $order->get_order_number() ) ) . '</a>';
			}
		}
		return $out;
	}

	protected function column_total( $item ): string {
		return wp_kses_post( wc_price( (float) $item['total'], array( 'currency' => (string) $item['currency'] ) ) );
	}

	protected function column_items( $item ): string {
		$names = array();
		foreach ( (array) $item['cart_contents'] as $line ) {
			$names[] = (float) ( $line['quantity'] ?? 1 ) . ' × ' . (string) ( $line['name'] ?? '' );
		}
		$more = count( $names ) > 3 ? ' …' : '';
		return esc_html( implode( ', ', array_slice( $names, 0, 3 ) ) . $more );
	}

	protected function column_next( $item ): string {
		if ( Status::ABANDONED !== $item['status'] || ! $item['next_send_gmt'] ) {
			if ( ! empty( $item['meta']['ineligible'] ) ) {
				return '<span class="description">' . esc_html( \PagaPress\Modules\Recovery\Rules::label( (string) $item['meta']['ineligible'] ) ) . '</span>';
			}
			return '<span aria-hidden="true">—</span><span class="screen-reader-text">' . esc_html__( 'None', 'pagapress' ) . '</span>';
		}
		/* translators: 1: step number, 2: time */
		return esc_html( sprintf( __( 'Step %1$d · %2$s', 'pagapress' ), (int) $item['next_step'], Page::human_time( (string) $item['next_send_gmt'] ) ) );
	}

	protected function column_last_activity_gmt( $item ): string {
		return esc_html( Page::human_time( (string) $item['last_activity_gmt'] ) );
	}

	protected function column_default( $item, $column_name ): string {
		return isset( $item[ $column_name ] ) && is_scalar( $item[ $column_name ] ) ? esc_html( (string) $item[ $column_name ] ) : '';
	}
}
