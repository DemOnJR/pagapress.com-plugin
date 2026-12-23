<?php
/**
 * Shows the chosen date / slot / location on the thank-you page, My Account, emails, the admin order screen
 * and the orders list (HPOS + legacy).
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Delivery;

use PagaPress\Assets;
use PagaPress\Templates;

defined( 'ABSPATH' ) || exit;

final class Display {

	const COLUMN = 'pagapress_delivery';

	/** @var int[] Orders already printed on this page (thank-you prints through two hooks). */
	private static $printed = array();

	public function hooks(): void {
		add_action( 'woocommerce_order_details_after_order_table', array( $this, 'render_order_details' ) );
		add_action( 'woocommerce_thankyou', array( $this, 'render_thankyou' ), 20 );
		add_action( 'woocommerce_email_order_meta', array( $this, 'render_email' ), 15, 4 );
		add_action( 'woocommerce_admin_order_data_after_shipping_address', array( $this, 'render_admin' ) );
		add_filter( 'woocommerce_admin_shipping_fields', array( $this, 'hide_block_fields' ), 20 );
		// The "PDF Invoices & Packing Slips" plugin, when it is there.
		add_action( 'wpo_wcpdf_after_order_data', array( $this, 'render_pdf' ), 10, 2 );
	}

	public function admin_column_hooks(): void {
		add_filter( 'manage_edit-shop_order_columns', array( $this, 'add_column' ), 20 );
		add_action( 'manage_shop_order_posts_custom_column', array( $this, 'render_column_legacy' ), 10, 2 );
		add_filter( 'manage_woocommerce_page_wc-orders_columns', array( $this, 'add_column' ), 20 );
		add_action( 'manage_woocommerce_page_wc-orders_custom_column', array( $this, 'render_column_hpos' ), 10, 2 );
	}

	/** @param \WC_Order $order Order. */
	public function render_order_details( $order ): void {
		if ( ! $order instanceof \WC_Order || isset( self::$printed[ $order->get_id() ] ) ) {
			return;
		}
		$rows = Service::display_rows( Service::order_meta( $order ) );
		if ( ! $rows ) {
			return;
		}
		self::$printed[ $order->get_id() ] = true;
		$change = Customer::form( $order );
		if ( '' !== $change ) {
			Assets::style( 'pagapress-delivery', 'css/delivery/delivery.css' );
		}
		Templates::render(
			'delivery/order-summary',
			array(
				'rows'    => $rows,
				'order'   => $order,
				'context' => 'details',
				'change'  => $change,
				'heading' => self::heading( Service::order_meta( $order ) ),
			)
		);
	}

	/** Fallback for block-theme order confirmation pages, which do not run the order details template. */
	public function render_thankyou( $order_id ): void {
		$order = wc_get_order( (int) $order_id );
		if ( $order instanceof \WC_Order ) {
			$this->render_order_details( $order );
		}
	}

	/**
	 * @param \WC_Order $order         Order.
	 * @param bool      $sent_to_admin Admin email.
	 * @param bool      $plain_text    Plain text.
	 * @param mixed     $email         WC_Email.
	 */
	public function render_email( $order, $sent_to_admin = false, $plain_text = false, $email = null ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$meta = Service::order_meta( $order );
		$rows = Service::display_rows( $meta );
		if ( ! $rows ) {
			return;
		}
		$change = ! $sent_to_admin && Customer::open_until( $order ) ? Customer::url( $order ) : '';
		if ( $plain_text ) {
			echo "\n" . esc_html( wc_strtoupper( self::heading( $meta ) ) ) . "\n";
			foreach ( $rows as $row ) {
				echo esc_html( $row[0] ) . ': ' . esc_html( str_replace( "\n", ', ', $row[1] ) ) . "\n";
			}
			if ( '' !== $change ) {
				echo esc_html__( 'Change the date', 'paga' ) . ': ' . esc_url_raw( $change ) . "\n";
			}
			echo "\n";
			return;
		}
		Templates::render(
			'delivery/order-summary',
			array(
				'rows'    => $rows,
				'order'   => $order,
				'context' => 'email',
				'change'  => $change,
				'heading' => self::heading( $meta ),
			)
		);
	}

	/**
	 * The order screen would print the Checkout block's own date fields next to our section: the same date twice.
	 *
	 * @param mixed $fields Admin shipping fields.
	 */
	public function hide_block_fields( $fields ) {
		if ( is_array( $fields ) ) {
			foreach ( array_keys( $fields ) as $key ) {
				if ( false !== strpos( (string) $key, 'pagapress/delivery-' ) ) {
					unset( $fields[ $key ] );
				}
			}
		}
		return $fields;
	}

	/**
	 * Rows of the invoice / packing slip's order data table.
	 *
	 * @param string $type  Document type.
	 * @param mixed  $order Order.
	 */
	public function render_pdf( $type, $order ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		foreach ( Service::display_rows( Service::order_meta( $order ) ) as $row ) {
			echo '<tr class="pagapress-delivery"><th>' . esc_html( $row[0] ) . ':</th><td>' . nl2br( esc_html( $row[1] ) ) . '</td></tr>';
		}
	}

	/** @param \WC_Order $order Order. */
	public function render_admin( $order ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$meta = Service::order_meta( $order );
		$rows = Service::display_rows( $meta );
		if ( ! $rows ) {
			return;
		}
		$booking = Bookings::get( (int) $order->get_id() );
		if ( $booking ) {
			$rows[] = array(
				__( 'Capacity', 'paga' ),
				Bookings::RESERVED === $booking['status'] ? __( 'Reserved', 'paga' ) : __( 'Released', 'paga' ),
			);
		}
		Templates::render(
			'delivery/order-summary',
			array(
				'rows'    => $rows,
				'order'   => $order,
				'context' => 'admin',
				'heading' => self::heading( $meta ),
			)
		);
	}

	private static function heading( array $meta ): string {
		return 'pickup' === ( $meta['type'] ?? '' ) ? __( 'Pickup', 'paga' ) : __( 'Delivery', 'paga' );
	}

	/* ------------------------------------------------------------------
	 * Orders list column
	 * ---------------------------------------------------------------- */

	/** @param array $columns Columns. */
	public function add_column( $columns ) {
		if ( ! is_array( $columns ) ) {
			return $columns;
		}
		$out = array();
		foreach ( $columns as $key => $label ) {
			$out[ $key ] = $label;
			if ( 'order_status' === $key ) {
				$out[ self::COLUMN ] = __( 'Delivery / pickup', 'paga' );
			}
		}
		if ( ! isset( $out[ self::COLUMN ] ) ) {
			$out[ self::COLUMN ] = __( 'Delivery / pickup', 'paga' );
		}
		return $out;
	}

	public function render_column_legacy( $column, $post_id ): void {
		if ( self::COLUMN === $column ) {
			$this->column_cell( wc_get_order( (int) $post_id ) );
		}
	}

	public function render_column_hpos( $column, $order ): void {
		if ( self::COLUMN === $column ) {
			$this->column_cell( $order instanceof \WC_Order ? $order : wc_get_order( $order ) );
		}
	}

	private function column_cell( $order ): void {
		$meta = Service::order_meta( $order );
		if ( empty( $meta['date'] ) ) {
			echo '<span aria-hidden="true">–</span>';
			return;
		}
		$parts = array( Service::format_date( (string) $meta['date'], 'weekday' ) . ' ' . Service::format_date( (string) $meta['date'], 'site' ) );
		if ( ! empty( $meta['slot_start'] ) ) {
			$parts[] = Config::slot_label(
				array(
					'start' => $meta['slot_start'],
					'end'   => $meta['slot_end'] ?? '',
				),
				array( Service::class, 'format_time' )
			);
		}
		if ( 'pickup' === ( $meta['type'] ?? '' ) ) {
			/* translators: %s: location name. */
			$parts[] = sprintf( __( 'Pickup: %s', 'paga' ), (string) ( $meta['location_label'] ?? '' ) );
		}
		echo esc_html( implode( ' · ', array_filter( $parts ) ) );
	}
}
