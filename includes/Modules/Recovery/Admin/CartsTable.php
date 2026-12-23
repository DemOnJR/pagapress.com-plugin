<?php
/**
 * Carts list (WP_List_Table): status views with counts, email search, date filter, row + bulk actions.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Recovery\Admin;

use PagaPress\Modules\Recovery\Progress;
use PagaPress\Modules\Recovery\Rules;
use PagaPress\Modules\Recovery\Sequence;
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

	/** @var array Cart id => emails sent and failed, for the rows shown. */
	private $emails = array();

	/** @var int Emails switched on in the sequence. */
	private $steps = 0;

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
			'email'        => __( 'Shopper', 'paga' ),
			'status'       => __( 'Status', 'paga' ),
			'total'        => __( 'Cart total', 'paga' ),
			'items'        => __( 'Items', 'paga' ),
			'last_activity_gmt' => __( 'Last activity', 'paga' ),
		);
	}

	protected function get_sortable_columns(): array {
		return array(
			'email'             => array( 'email', false ),
			'status'            => array( 'status', false ),
			'total'             => array( 'total', false ),
			'last_activity_gmt' => array( 'last_activity_gmt', true ),
		);
	}

	protected function get_bulk_actions(): array {
		return array(
			'send_now'  => __( 'Send next message now', 'paga' ),
			'pause'     => __( 'Pause', 'paga' ),
			'resume'    => __( 'Resume', 'paga' ),
			'cancel'    => __( 'Cancel remaining emails', 'paga' ),
			'mark_lost' => __( 'Give up on these carts', 'paga' ),
			'export'    => __( 'Export CSV', 'paga' ),
			'delete'    => __( 'Delete', 'paga' ),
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
			'all' => sprintf( '<a href="%s"%s>%s <span class="count">(%s)</span></a>', esc_url( $base ), '' === $cur ? ' class="current" aria-current="page"' : '', esc_html__( 'All', 'paga' ), number_format_i18n( $all ) ),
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
				'failed'   => ! empty( $_GET['failed'] ),
				'orderby'  => isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'last_activity_gmt',
				'order'    => isset( $_GET['order'] ) ? sanitize_key( wp_unslash( $_GET['order'] ) ) : 'desc',
				'per_page' => $per_page,
				'page'     => $this->get_pagenum(),
			)
		);
		// phpcs:enable
		$this->items           = $result['items'];
		$this->emails          = $this->s->repo()->email_summary( array_column( $result['items'], 'id' ) );
		$this->steps           = Sequence::enabled_count( $this->s->steps() );
		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns(), 'email' );
		$this->set_pagination_args(
			array(
				'total_items' => $result['total'],
				'per_page'    => $per_page,
			)
		);
	}

	public function no_items(): void {
		esc_html_e( 'No carts here yet. A cart appears as soon as a shopper with a known email adds something to it.', 'paga' );
	}

	protected function column_cb( $item ): string {
		return '<label class="screen-reader-text" for="pagapress-cart-' . (int) $item['id'] . '">' . esc_html( sprintf( /* translators: %d: cart id */ __( 'Select cart #%d', 'paga' ), (int) $item['id'] ) ) . '</label><input type="checkbox" id="pagapress-cart-' . (int) $item['id'] . '" name="carts[]" value="' . (int) $item['id'] . '" />';
	}

	protected function column_email( $item ): string {
		$detail = admin_url( 'admin.php?page=pagapress-recovery&tab=carts&cart=' . (int) $item['id'] );
		$who    = '' !== $item['email'] ? $item['email'] : ( '' !== $item['phone'] ? $item['phone'] : __( '(anonymous)', 'paga' ) );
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
			'view' => '<a href="' . esc_url( admin_url( 'admin.php?page=pagapress-recovery&tab=carts&cart=' . $id ) ) . '">' . esc_html__( 'View', 'paga' ) . '</a>',
		);
		if ( in_array( $item['status'], array( Status::ACTIVE, Status::ABANDONED ), true ) && '' !== $item['email'] && $item['next_step'] > 0 ) {
			$a['send_now'] = $link( 'send_now', __( 'Send next email now', 'paga' ) );
		}
		if ( Status::ABANDONED === $item['status'] ) {
			$a[ $item['paused'] ? 'resume' : 'pause' ] = $item['paused'] ? $link( 'resume', __( 'Resume', 'paga' ) ) : $link( 'pause', __( 'Pause', 'paga' ) );
			if ( $item['next_send_gmt'] ) {
				$a['cancel'] = $link( 'cancel', __( 'Cancel', 'paga' ) );
			}
			$a['mark_lost'] = $link( 'mark_lost', __( 'Give up', 'paga' ) );
		}
		$a['delete'] = $link( 'delete', __( 'Delete', 'paga' ), 'submitdelete pagapress-confirm' );
		return $a;
	}

	protected function column_status( $item ): string {
		$labels = Status::labels();
		$id     = (int) $item['id'];
		$reason = '';
		if ( Status::BLOCKED === $item['status'] ) {
			$reason = Progress::blocked_label( (string) ( $item['meta']['blocked_reason'] ?? '' ) );
		} elseif ( ! empty( $item['meta']['ineligible'] ) ) {
			$reason = Rules::label( (string) $item['meta']['ineligible'] );
		}
		$line = Progress::cart_line(
			array(
				'status'    => $item['status'],
				'sent'      => $this->emails[ $id ]['sent'] ?? 0,
				'failed'    => ! empty( $this->emails[ $id ]['failed'] ),
				'total'     => $this->steps,
				'next_ts'   => Services::ts( $item['next_send_gmt'] ),
				'now'       => Services::now(),
				'paused'    => $item['paused'],
				'holdout'   => $item['holdout'],
				'has_email' => '' !== (string) $item['email'],
				'skipped'   => $reason,
				'stopped'   => $item['meta']['stopped'] ?? '',
			)
		);
		$out = '<span class="pagapress-rc-status pagapress-rc-status--' . esc_attr( $item['status'] ) . '">' . esc_html( $labels[ $item['status'] ] ?? $item['status'] ) . '</span>';
		if ( '' !== $line ) {
			$out .= '<span class="pagapress-rc-progress">' . esc_html( $line ) . '</span>';
		}
		if ( $item['order_id'] ) {
			$order = wc_get_order( (int) $item['order_id'] );
			if ( $order ) {
				$out .= '<span class="pagapress-rc-progress"><a href="' . esc_url( $order->get_edit_order_url() ) . '">' . esc_html( sprintf( /* translators: %s: order number */ __( 'Order #%s', 'paga' ), $order->get_order_number() ) ) . '</a></span>';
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

	protected function column_last_activity_gmt( $item ): string {
		return esc_html( Page::human_time( (string) $item['last_activity_gmt'] ) );
	}

	protected function column_default( $item, $column_name ): string {
		return isset( $item[ $column_name ] ) && is_scalar( $item[ $column_name ] ) ? esc_html( (string) $item[ $column_name ] ) : '';
	}
}
