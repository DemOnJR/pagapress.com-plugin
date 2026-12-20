<?php
/**
 * Admin screen "PagaPress → Delivery": month calendar, day view with the orders and a pick list, slot capacity
 * for 14 days, CSV export, and the editor for time slots, pickup locations and holidays (vanilla JS repeater → REST, JSON).
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Delivery;

use PagaPress\Assets;

defined( 'ABSPATH' ) || exit;

final class AdminPage {

	const SLUG = 'pagapress-delivery';
	const CAP  = 'manage_woocommerce';
	const DAYS = 14;

	public function hooks(): void {
		add_action( 'pagapress_admin_enqueue', array( $this, 'enqueue' ) );
		add_action( 'admin_post_pagapress_delivery_export', array( $this, 'export' ) );
	}

	public function rest_hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes(): void {
		register_rest_route(
			'pagapress/v1',
			'/delivery/config',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'rest_get' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'rest_save' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
			)
		);
	}

	public function can_manage(): bool {
		return current_user_can( self::CAP );
	}

	public function rest_get(): \WP_REST_Response {
		return new \WP_REST_Response( array( 'config' => Service::config() ) );
	}

	/** @param \WP_REST_Request $request JSON body {slots, locations, holidays}. */
	public function rest_save( $request ): \WP_REST_Response {
		$body = $request->get_json_params();
		if ( ! is_array( $body ) ) {
			return new \WP_REST_Response( array( 'message' => __( 'Invalid data.', 'pagapress' ) ), 400 );
		}
		$clean = Service::save_config( $body );
		/**
		 * The slots / locations / holidays config was saved.
		 *
		 * @param array $config Sanitized config.
		 */
		do_action( 'pagapress_delivery_config_saved', $clean );
		return new \WP_REST_Response(
			array(
				'config'  => $clean,
				'message' => __( 'Saved.', 'pagapress' ),
			)
		);
	}

	public function enqueue( $hook ): void {
		if ( false === strpos( (string) $hook, self::SLUG ) ) {
			return;
		}
		wp_enqueue_style( 'pagapress-delivery-admin', PAGAPRESS_URL . 'assets/css/delivery/admin.css', array(), Assets::version( 'css/delivery/admin.css' ) );
		wp_enqueue_script( 'pagapress-delivery-admin', PAGAPRESS_URL . 'assets/js/delivery/admin.js', array(), Assets::version( 'js/delivery/admin.js' ), true );
		wp_localize_script(
			'pagapress-delivery-admin',
			'pagapressDeliveryAdmin',
			array(
				'rest'     => esc_url_raw( rest_url( 'pagapress/v1/delivery/config' ) ),
				'nonce'    => wp_create_nonce( 'wp_rest' ),
				'config'   => Service::config(),
				'currency' => html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ),
				'weekdays' => self::weekday_names(),
				'i18n'     => array(
					'slots'         => __( 'Delivery time slots', 'pagapress' ),
					'slotsHelp'     => __( 'Capacity = orders per slot per day (0 = unlimited). Leave weekdays empty to offer the slot on every delivery day.', 'pagapress' ),
					'locations'     => __( 'Pickup locations', 'pagapress' ),
					'locationsHelp' => __( 'Each location has its own opening hours, preparation time, slots and capacity.', 'pagapress' ),
					'holidays'      => __( 'Holidays and blocked dates', 'pagapress' ),
					'holidaysHelp'  => __( 'No deliveries or pickups on these dates. "Every year" repeats the date (or range) annually.', 'pagapress' ),
					'start'         => __( 'Start', 'pagapress' ),
					'end'           => __( 'End', 'pagapress' ),
					'capacity'      => __( 'Capacity', 'pagapress' ),
					'fee'           => __( 'Fee', 'pagapress' ),
					'label'         => __( 'Label (optional)', 'pagapress' ),
					'weekdays'      => __( 'Weekdays', 'pagapress' ),
					'addSlot'       => __( 'Add time slot', 'pagapress' ),
					'addLocation'   => __( 'Add pickup location', 'pagapress' ),
					'addHoliday'    => __( 'Add holiday', 'pagapress' ),
					'remove'        => __( 'Remove', 'pagapress' ),
					'name'          => __( 'Name', 'pagapress' ),
					'address'       => __( 'Address', 'pagapress' ),
					'hours'         => __( 'Opening hours', 'pagapress' ),
					'open'          => __( 'Opens', 'pagapress' ),
					'close'         => __( 'Closes', 'pagapress' ),
					'closed'        => __( 'Closed', 'pagapress' ),
					'leadHours'     => __( 'Preparation time (hours)', 'pagapress' ),
					'cutoff'        => __( 'Same-day cutoff (optional)', 'pagapress' ),
					'dayCapacity'   => __( 'Max pickups per day (0 = unlimited)', 'pagapress' ),
					'enabled'       => __( 'Enabled', 'pagapress' ),
					'from'          => __( 'From', 'pagapress' ),
					'to'            => __( 'To (optional)', 'pagapress' ),
					'recurring'     => __( 'Every year', 'pagapress' ),
					'save'          => __( 'Save changes', 'pagapress' ),
					'saving'        => __( 'Saving…', 'pagapress' ),
					'saved'         => __( 'Changes saved.', 'pagapress' ),
					'error'         => __( 'Could not save. Please check the values and try again.', 'pagapress' ),
					/* translators: %d: row number. */
					'slotN'         => __( 'Time slot %d', 'pagapress' ),
					/* translators: %d: row number. */
					'locationN'     => __( 'Pickup location %d', 'pagapress' ),
					/* translators: %d: row number. */
					'holidayN'      => __( 'Holiday %d', 'pagapress' ),
					'none'          => __( 'Nothing added yet.', 'pagapress' ),
					'removed'       => __( 'Row removed.', 'pagapress' ),
					'added'         => __( 'Row added.', 'pagapress' ),
				),
			)
		);
	}

	public static function weekday_names(): array {
		return array(
			1 => __( 'Mon', 'pagapress' ),
			2 => __( 'Tue', 'pagapress' ),
			3 => __( 'Wed', 'pagapress' ),
			4 => __( 'Thu', 'pagapress' ),
			5 => __( 'Fri', 'pagapress' ),
			6 => __( 'Sat', 'pagapress' ),
			7 => __( 'Sun', 'pagapress' ),
		);
	}

	public function render(): void {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$tab  = isset( $_GET['tab'] ) && 'editor' === sanitize_key( wp_unslash( $_GET['tab'] ) ) ? 'editor' : 'schedule'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		// Header and tabs come from the shared admin shell.
		echo '<div class="pagapress-delivery-admin-page">';

		if ( 'editor' === $tab ) {
			echo '<div id="pagapress-delivery-editor" class="pagapress-delivery-editor"><p>' . esc_html__( 'Loading editor…', 'pagapress' ) . '</p></div>';
			echo '<noscript><p>' . esc_html__( 'The editor needs JavaScript.', 'pagapress' ) . '</p></noscript>';
		} else {
			// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only view parameters.
			$view = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : 'month';
			$day  = isset( $_GET['day'] ) ? sanitize_text_field( wp_unslash( $_GET['day'] ) ) : '';
			$from = isset( $_GET['from'] ) ? sanitize_text_field( wp_unslash( $_GET['from'] ) ) : '';
			$raw  = isset( $_GET['month'] ) ? sanitize_text_field( wp_unslash( $_GET['month'] ) ) : '';
			// phpcs:enable WordPress.Security.NonceVerification.Recommended
			$month = Schedule::month( $raw, substr( Service::today(), 0, 7 ) );
			$this->render_views( Config::is_date( $day ) ? ( Service::today() === $day ? 'day' : 'other-day' ) : $view, $month );
			if ( Config::is_date( $day ) ) {
				$this->render_day( $day );
			} elseif ( 'slots' === $view ) {
				$this->render_schedule( Config::is_date( $from ) ? $from : Service::today() );
			} elseif ( 'missing' === $view ) {
				$this->render_missing();
			} else {
				$this->render_month( $month );
			}
		}
		echo '</div>';
	}

	private static function url( array $args = array() ): string {
		return add_query_arg( $args, admin_url( 'admin.php?page=' . self::SLUG ) );
	}

	private static function order_url( int $id ): string {
		return class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && method_exists( '\Automattic\WooCommerce\Utilities\OrderUtil', 'get_order_admin_edit_url' )
			? \Automattic\WooCommerce\Utilities\OrderUtil::get_order_admin_edit_url( $id )
			: admin_url( 'post.php?post=' . $id . '&action=edit' );
	}

	private function render_views( string $current, string $month ): void {
		$views = array(
			'month' => array( __( 'Calendar', 'pagapress' ), self::url( array( 'month' => $month ) ) ),
			'day'   => array( __( 'Today', 'pagapress' ), self::url( array( 'day' => Service::today() ) ) ),
			'slots' => array( __( 'Slot capacity', 'pagapress' ), self::url( array( 'view' => 'slots' ) ) ),
		);
		echo '<ul class="subsubsub pagapress-delivery-views">';
		$i = 0;
		foreach ( $views as $key => $v ) {
			echo '<li><a href="' . esc_url( $v[1] ) . '"' . ( $key === $current || ( 'month' === $key && ! isset( $views[ $current ] ) && ! in_array( $current, array( 'missing', 'other-day' ), true ) ) ? ' class="current" aria-current="page"' : '' ) . '>' . esc_html( $v[0] ) . '</a>' . ( ++$i < count( $views ) ? ' |' : '' ) . '</li> ';
		}
		echo '</ul><div class="clear"></div>';
	}

	private static function export_link( string $from, string $to, string $label ): string {
		$url = wp_nonce_url(
			add_query_arg(
				array(
					'action' => 'pagapress_delivery_export',
					'from'   => $from,
					'to'     => $to,
				),
				admin_url( 'admin-post.php' )
			),
			'pagapress_delivery_export'
		);
		return '<a class="button" href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>';
	}

	/** Why nothing is delivered on a date ('' = a working day), for delivery only. */
	private static function closed_reason( string $date, int $weekday, array $rules ): string {
		if ( ! in_array( $weekday, $rules['weekdays'], true ) || ( $rules['hours'] && ! isset( $rules['hours'][ $weekday ] ) ) ) {
			return __( 'Closed', 'pagapress' );
		}
		return Availability::is_holiday( $date, $rules['holidays'] ) ? __( 'Holiday', 'pagapress' ) : '';
	}

	private function render_month( string $month ): void {
		list( $first, $last ) = Schedule::bounds( $month );
		$weeks  = Schedule::grid( $month, (int) get_option( 'start_of_week', 1 ) );
		$from   = $weeks[0][0]['date'];
		$to     = $weeks[ count( $weeks ) - 1 ][6]['date'];
		$totals = Schedule::day_totals( Bookings::in_range( $from, $to ) );
		$rules  = Service::rules( Service::ctx( 'delivery' ) );
		$today  = Service::today();
		$names  = self::weekday_names();
		$title  = wp_date( 'F Y', ( new \DateTimeImmutable( $first . ' 12:00', Service::tz() ) )->getTimestamp(), Service::tz() );

		echo '<div class="pagapress-delivery-nav">';
		echo '<a class="button" href="' . esc_url( self::url( array( 'month' => Schedule::shift( $month, -1 ) ) ) ) . '">&larr; ' . esc_html__( 'Previous month', 'pagapress' ) . '</a> ';
		echo '<h2 class="pagapress-delivery-nav__title">' . esc_html( $title ) . '</h2> ';
		echo '<a class="button" href="' . esc_url( self::url( array( 'month' => Schedule::shift( $month, 1 ) ) ) ) . '">' . esc_html__( 'Next month', 'pagapress' ) . ' &rarr;</a> ';
		echo self::export_link( $first, $last, __( 'Export month (CSV)', 'pagapress' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in export_link().
		echo '</div>';

		/* translators: %s: month and year. */
		echo '<table class="widefat pagapress-delivery-calendar"><caption class="screen-reader-text">' . esc_html( sprintf( __( 'Bookings in %s', 'pagapress' ), $title ) ) . '</caption><thead><tr>';
		foreach ( $weeks[0] as $cell ) {
			echo '<th scope="col">' . esc_html( $names[ $cell['weekday'] ] ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $weeks as $week ) {
			echo '<tr>';
			foreach ( $week as $cell ) {
				$t       = $totals[ $cell['date'] ] ?? array(
					'delivery' => 0,
					'pickup'   => 0,
				);
				$closed  = self::closed_reason( $cell['date'], $cell['weekday'], $rules );
				$day_cap = (int) $rules['day_capacity'];
				$classes = array_filter(
					array(
						$cell['in_month'] ? '' : 'is-other',
						$cell['date'] === $today ? 'is-today' : '',
						$closed ? 'is-closed' : '',
						$day_cap > 0 && $t['delivery'] >= $day_cap ? 'is-full' : '',
					)
				);
				echo '<td class="' . esc_attr( implode( ' ', $classes ) ) . '">';
				echo '<a class="pagapress-delivery-calendar__day" href="' . esc_url( self::url( array( 'day' => $cell['date'] ) ) ) . '">';
				echo '<span class="pagapress-delivery-calendar__num">' . esc_html( (string) (int) substr( $cell['date'], 8, 2 ) ) . '</span>';
				echo '<span class="screen-reader-text"> ' . esc_html( Service::format_date( $cell['date'] ) ) . '</span>';
				if ( $t['delivery'] ) {
					/* translators: %d: number of deliveries. */
					echo '<span class="pagapress-delivery-calendar__count is-delivery">' . esc_html( sprintf( _n( '%d delivery', '%d deliveries', $t['delivery'], 'pagapress' ), $t['delivery'] ) ) . '</span>';
				}
				if ( $t['pickup'] ) {
					/* translators: %d: number of pickups. */
					echo '<span class="pagapress-delivery-calendar__count is-pickup">' . esc_html( sprintf( _n( '%d pickup', '%d pickups', $t['pickup'], 'pagapress' ), $t['pickup'] ) ) . '</span>';
				}
				if ( $closed ) {
					echo '<span class="pagapress-delivery-calendar__closed">' . esc_html( $closed ) . '</span>';
				}
				echo '</a></td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table>';
		echo '<p class="description">' . esc_html( sprintf( /* translators: %s: timezone name. */ __( 'Reserved bookings by day (store timezone: %s). "Closed" and "Holiday" refer to delivery. Choose a day for its orders and pick list.', 'pagapress' ), wp_timezone_string() ) ) . '</p>';
	}

	/**
	 * Reserved bookings of a range with their orders, in schedule order.
	 *
	 * @return array[] [ ['booking' => row, 'order' => WC_Order, 'meta' => array], … ]
	 */
	private static function entries( string $from, string $to, int $limit = 2000 ): array {
		$out = array();
		foreach ( array_slice( Bookings::in_range( $from, $to ), 0, $limit ) as $row ) {
			$order = wc_get_order( (int) $row['order_id'] );
			if ( $order instanceof \WC_Order ) {
				$out[] = array(
					'booking' => $row,
					'order'   => $order,
					'meta'    => Service::order_meta( $order ),
				);
			}
		}
		usort(
			$out,
			static function ( $a, $b ) {
				return strcmp(
					$a['booking']['date'] . ( $a['meta']['slot_start'] ?? '' ) . $a['booking']['type'],
					$b['booking']['date'] . ( $b['meta']['slot_start'] ?? '' ) . $b['booking']['type']
				);
			}
		);
		return $out;
	}

	private static function method_label( array $meta ): string {
		/* translators: %s: location name. */
		return 'pickup' === ( $meta['type'] ?? '' ) ? sprintf( __( 'Pickup: %s', 'pagapress' ), (string) ( $meta['location_label'] ?? '' ) ) : __( 'Delivery', 'pagapress' );
	}

	private static function time_label( array $meta ): string {
		if ( empty( $meta['slot_id'] ) || empty( $meta['slot_start'] ) ) {
			return '';
		}
		return Config::slot_label(
			array(
				'start' => $meta['slot_start'],
				'end'   => $meta['slot_end'] ?? '',
			),
			array( Service::class, 'format_time' )
		);
	}

	/** One line per product: "2 × Name". */
	private static function items_text( \WC_Order $order ): string {
		$parts = array();
		foreach ( $order->get_items() as $item ) {
			$parts[] = $item->get_quantity() . ' × ' . $item->get_name();
		}
		return implode( ', ', $parts );
	}

	private static function address_text( \WC_Order $order ): string {
		$a = $order->has_shipping_address() ? $order->get_address( 'shipping' ) : $order->get_address( 'billing' );
		return implode( ', ', array_filter( array( trim( ( $a['address_1'] ?? '' ) . ' ' . ( $a['address_2'] ?? '' ) ), trim( ( $a['postcode'] ?? '' ) . ' ' . ( $a['city'] ?? '' ) ) ) ) );
	}

	private function render_day( string $date ): void {
		$tz      = Service::tz();
		$day     = new \DateTimeImmutable( $date . ' 12:00', $tz );
		$entries = self::entries( $date, $date, 500 );

		echo '<div class="pagapress-delivery-nav">';
		echo '<a class="button" href="' . esc_url( self::url( array( 'day' => $day->modify( '-1 day' )->format( 'Y-m-d' ) ) ) ) . '">&larr; ' . esc_html__( 'Previous day', 'pagapress' ) . '</a> ';
		echo '<h2 class="pagapress-delivery-nav__title">' . esc_html( Service::format_date( $date ) ) . '</h2> ';
		echo '<a class="button" href="' . esc_url( self::url( array( 'day' => $day->modify( '+1 day' )->format( 'Y-m-d' ) ) ) ) . '">' . esc_html__( 'Next day', 'pagapress' ) . ' &rarr;</a> ';
		echo '<a class="button" href="' . esc_url( self::url( array( 'month' => substr( $date, 0, 7 ) ) ) ) . '">' . esc_html__( 'Back to the calendar', 'pagapress' ) . '</a> ';
		if ( $entries ) {
			echo self::export_link( $date, $date, __( 'Export day (CSV)', 'pagapress' ) ) . ' '; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in export_link().
			echo '<button type="button" class="button" onclick="window.print()">' . esc_html__( 'Print', 'pagapress' ) . '</button>';
		}
		echo '</div>';

		if ( ! $entries ) {
			echo '<p>' . esc_html__( 'No deliveries or pickups are booked for this day.', 'pagapress' ) . '</p>';
			return;
		}

		echo '<table class="widefat striped pagapress-delivery-day"><thead><tr>';
		foreach ( array( __( 'Time', 'pagapress' ), __( 'Method', 'pagapress' ), __( 'Order', 'pagapress' ), __( 'Customer', 'pagapress' ), __( 'Address', 'pagapress' ), __( 'Items', 'pagapress' ), __( 'Status', 'pagapress' ), __( 'Total', 'pagapress' ) ) as $h ) {
			echo '<th scope="col">' . esc_html( $h ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		$lines = array();
		foreach ( $entries as $e ) {
			$order = $e['order'];
			$meta  = $e['meta'];
			$name  = trim( $order->get_formatted_shipping_full_name() ) ?: trim( $order->get_formatted_billing_full_name() );
			$phone = method_exists( $order, 'get_shipping_phone' ) && $order->get_shipping_phone() ? $order->get_shipping_phone() : $order->get_billing_phone();
			$time  = self::time_label( $meta );
			echo '<tr><td>' . ( '' !== $time ? esc_html( $time ) : '<span aria-hidden="true">–</span><span class="screen-reader-text">' . esc_html__( 'No time slot', 'pagapress' ) . '</span>' ) . '</td>';
			echo '<td>' . esc_html( self::method_label( $meta ) ) . '</td>';
			echo '<td><a href="' . esc_url( self::order_url( (int) $order->get_id() ) ) . '">#' . esc_html( $order->get_order_number() ) . '</a></td>';
			echo '<td>' . esc_html( $name ) . ( $phone ? '<br /><span class="description">' . esc_html( $phone ) . '</span>' : '' ) . '</td>';
			echo '<td>' . esc_html( 'pickup' === ( $meta['type'] ?? '' ) ? '' : self::address_text( $order ) ) . '</td>';
			echo '<td>' . esc_html( self::items_text( $order ) ) . '</td>';
			echo '<td>' . esc_html( wc_get_order_status_name( $order->get_status() ) ) . '</td>';
			echo '<td>' . wp_kses_post( $order->get_formatted_order_total() ) . '</td></tr>';
			foreach ( $order->get_items() as $item ) {
				$product = $item->get_product();
				$lines[] = array(
					'id'   => $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id(),
					'name' => $item->get_name(),
					'sku'  => $product ? $product->get_sku() : '',
					'qty'  => (float) $item->get_quantity(),
				);
			}
		}
		echo '</tbody></table>';

		$pick = Schedule::pick_list( $lines );
		if ( $pick ) {
			echo '<h2>' . esc_html__( 'Pick list', 'pagapress' ) . '</h2>';
			echo '<p class="description">' . esc_html__( 'Everything to prepare for this day, added up across its orders.', 'pagapress' ) . '</p>';
			echo '<table class="widefat striped pagapress-delivery-pick"><thead><tr><th scope="col">' . esc_html__( 'Product', 'pagapress' ) . '</th><th scope="col">' . esc_html__( 'SKU', 'pagapress' ) . '</th><th scope="col">' . esc_html__( 'Quantity', 'pagapress' ) . '</th></tr></thead><tbody>';
			foreach ( $pick as $p ) {
				echo '<tr><td>' . esc_html( $p['name'] ) . '</td><td>' . esc_html( $p['sku'] ) . '</td><td>' . esc_html( (string) ( $p['qty'] + 0 ) ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}
	}

	/** Open orders paid with express pay before a required date / time was chosen. */
	private function render_missing(): void {
		$orders = wc_get_orders(
			OrderEditor::missing_args() + array(
				'limit'   => 100,
				'status'  => array( 'wc-processing', 'wc-on-hold', 'wc-pending' ),
				'orderby' => 'date',
				'order'   => 'DESC',
			)
		);
		echo '<h2>' . esc_html__( 'Orders without a delivery date', 'pagapress' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'These open orders were paid with Apple Pay, Google Pay or a similar button, which cannot show the date picker. Open an order to set its date and time.', 'pagapress' ) . '</p>';
		if ( ! $orders ) {
			echo '<p>' . esc_html__( 'Nothing to do: every open order has its date.', 'pagapress' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Order', 'pagapress' ) . '</th><th scope="col">' . esc_html__( 'Placed', 'pagapress' ) . '</th><th scope="col">' . esc_html__( 'Customer', 'pagapress' ) . '</th><th scope="col">' . esc_html__( 'Status', 'pagapress' ) . '</th></tr></thead><tbody>';
		foreach ( $orders as $order ) {
			$created = $order->get_date_created();
			echo '<tr><td><a href="' . esc_url( self::order_url( (int) $order->get_id() ) ) . '">#' . esc_html( $order->get_order_number() ) . '</a></td>';
			echo '<td>' . esc_html( $created ? wc_format_datetime( $created ) : '' ) . '</td>';
			echo '<td>' . esc_html( trim( $order->get_formatted_billing_full_name() ) ) . '</td>';
			echo '<td>' . esc_html( wc_get_order_status_name( $order->get_status() ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/** admin-post.php?action=pagapress_delivery_export&from=Y-m-d&to=Y-m-d */
	public function export(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'pagapress' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'pagapress_delivery_export' );
		$from = isset( $_GET['from'] ) ? sanitize_text_field( wp_unslash( $_GET['from'] ) ) : '';
		$to   = isset( $_GET['to'] ) ? sanitize_text_field( wp_unslash( $_GET['to'] ) ) : '';
		if ( ! Config::is_date( $from ) || ! Config::is_date( $to ) || $to < $from ) {
			wp_die( esc_html__( 'Invalid date range.', 'pagapress' ), '', array( 'response' => 400 ) );
		}
		$rows = array( array( __( 'Date', 'pagapress' ), __( 'Time', 'pagapress' ), __( 'Method', 'pagapress' ), __( 'Order', 'pagapress' ), __( 'Status', 'pagapress' ), __( 'Customer', 'pagapress' ), __( 'Phone', 'pagapress' ), __( 'Email', 'pagapress' ), __( 'Address', 'pagapress' ), __( 'Items', 'pagapress' ), __( 'Total', 'pagapress' ), __( 'Customer note', 'pagapress' ) ) );
		foreach ( self::entries( $from, $to ) as $e ) {
			$order  = $e['order'];
			$meta   = $e['meta'];
			$rows[] = array(
				$e['booking']['date'],
				self::time_label( $meta ),
				self::method_label( $meta ),
				$order->get_order_number(),
				wc_get_order_status_name( $order->get_status() ),
				trim( $order->get_formatted_shipping_full_name() ) ?: trim( $order->get_formatted_billing_full_name() ),
				$order->get_billing_phone(),
				$order->get_billing_email(),
				'pickup' === ( $meta['type'] ?? '' ) ? '' : self::address_text( $order ),
				self::items_text( $order ),
				$order->get_total() . ' ' . $order->get_currency(),
				$order->get_customer_note(),
			);
		}
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="pagapress-delivery-' . $from . ( $to !== $from ? '-to-' . $to : '' ) . '.csv"' );
		echo "\xEF\xBB\xBF" . Schedule::csv( $rows ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV download, cells are quoted in Schedule::csv().
		exit;
	}

	private function render_schedule( string $today ): void {
		$tz    = Service::tz();
		$start = new \DateTimeImmutable( $today . ' 12:00', $tz );
		$to    = $start->modify( '+' . ( self::DAYS - 1 ) . ' days' )->format( 'Y-m-d' );
		$rows  = Bookings::in_range( $today, $to );

		echo '<div class="pagapress-delivery-nav">';
		echo '<a class="button" href="' . esc_url( self::url( array( 'view' => 'slots', 'from' => $start->modify( '-' . self::DAYS . ' days' )->format( 'Y-m-d' ) ) ) ) . '">&larr; ' . esc_html__( 'Earlier', 'pagapress' ) . '</a> ';
		echo '<h2 class="pagapress-delivery-nav__title">' . esc_html( Service::format_date( $today, 'site' ) . ' – ' . Service::format_date( $to, 'site' ) ) . '</h2> ';
		echo '<a class="button" href="' . esc_url( self::url( array( 'view' => 'slots', 'from' => $start->modify( '+' . self::DAYS . ' days' )->format( 'Y-m-d' ) ) ) ) . '">' . esc_html__( 'Later', 'pagapress' ) . ' &rarr;</a>';
		echo '</div>';
		/* translators: %s: timezone name. */
		echo '<p class="description">' . esc_html( sprintf( __( 'Reserved bookings for 14 days (store timezone: %s). Cancelled, refunded, failed and trashed orders do not count.', 'pagapress' ), wp_timezone_string() ) ) . '</p>';

		$orders = array();
		foreach ( $rows as $r ) {
			$orders[ $r['type'] . '|' . $r['location_id'] ][ $r['date'] . '|' . $r['slot_id'] ][] = (int) $r['order_id'];
		}

		$contexts = array( Service::ctx( 'delivery' ) );
		foreach ( Service::locations() as $l ) {
			$contexts[] = Service::ctx( 'pickup', '', $l['id'] );
		}

		foreach ( $contexts as $ctx ) {
			$key    = $ctx['type'] . '|' . $ctx['location_id'];
			$engine = Service::engine( $ctx );
			$rules  = $engine->rules();
			$booked = Bookings::counts( $ctx['type'], $ctx['location_id'], $today, $to );
			$loc    = 'pickup' === $ctx['type'] ? Service::location( $ctx['location_id'] ) : null;
			$title  = $loc
				/* translators: %s: location name. */
				? sprintf( __( 'Pickup: %s', 'pagapress' ), $loc['name'] )
				: __( 'Delivery', 'pagapress' );
			$slots  = $engine->uses_slots() ? $rules['slots'] : array( array( 'id' => '', 'start' => '', 'end' => '', 'label' => __( 'Orders', 'pagapress' ), 'capacity' => 0, 'weekdays' => array() ) );

			echo '<h2>' . esc_html( $title ) . '</h2>';
			echo '<div class="pagapress-delivery-schedule-wrap"><table class="widefat striped pagapress-delivery-schedule"><caption class="screen-reader-text">' . esc_html( $title ) . '</caption><thead><tr><th scope="col">' . esc_html__( 'Date', 'pagapress' ) . '</th>';
			foreach ( $slots as $slot ) {
				echo '<th scope="col">' . esc_html( '' !== $slot['id'] ? Service::slot_label( $slot ) : $slot['label'] ) . '</th>';
			}
			echo '<th scope="col">' . esc_html__( 'Day total', 'pagapress' ) . '</th></tr></thead><tbody>';

			$day = new \DateTimeImmutable( $today . ' 12:00', $tz );
			for ( $i = 0; $i < self::DAYS; $i++ ) {
				$date    = $day->format( 'Y-m-d' );
				$weekday = (int) $day->format( 'N' );
				$closed  = '';
				if ( ! in_array( $weekday, $rules['weekdays'], true ) || ( $rules['hours'] && ! isset( $rules['hours'][ $weekday ] ) ) ) {
					$closed = __( 'Closed', 'pagapress' );
				} elseif ( Availability::is_holiday( $date, $rules['holidays'] ) ) {
					$closed = __( 'Holiday', 'pagapress' );
				}
				$total = 0;
				echo '<tr><th scope="row"><a href="' . esc_url( self::url( array( 'day' => $date ) ) ) . '">' . esc_html( Service::format_date( $date, 'weekday' ) . ' ' . Service::format_date( $date, 'site' ) ) . '</a>' . ( $closed ? ' <span class="pagapress-delivery-closed">(' . esc_html( $closed ) . ')</span>' : '' ) . '</th>';
				foreach ( $slots as $slot ) {
					$applies = empty( $slot['weekdays'] ) || in_array( $weekday, $slot['weekdays'], true );
					$count   = (int) ( $booked[ $date . '|' . $slot['id'] ] ?? 0 );
					$total  += $count;
					$cap     = (int) apply_filters( 'pagapress_delivery_capacity', (int) $slot['capacity'], $date, $slot, $ctx );
					$ids     = $orders[ $key ][ $date . '|' . $slot['id'] ] ?? array();
					$class   = $cap > 0 && $count >= $cap ? ' class="pagapress-delivery-full"' : '';
					echo '<td' . $class . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static.
					if ( ! $applies && ! $count ) {
						echo '<span aria-hidden="true">–</span><span class="screen-reader-text">' . esc_html__( 'Not offered', 'pagapress' ) . '</span>';
					} else {
						echo '<strong>' . esc_html( $cap > 0 ? sprintf( '%d / %d', $count, $cap ) : sprintf( '%d / ∞', $count ) ) . '</strong>';
						if ( $ids ) {
							echo '<br />' . $this->order_links( $ids ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in order_links().
						}
					}
					echo '</td>';
				}
				// Bookings on slots that no longer exist.
				foreach ( $booked as $k => $n ) {
					if ( 0 === strpos( $k, $date . '|' ) && ! Config::find_by_id( $slots, substr( $k, 11 ) ) ) {
						$total += (int) $n;
					}
				}
				$day_cap = (int) $rules['day_capacity'];
				echo '<td>' . esc_html( $day_cap > 0 ? sprintf( '%d / %d', $total, $day_cap ) : (string) $total ) . '</td></tr>';
				$day = $day->modify( '+1 day' );
			}
			echo '</tbody></table></div>';
		}
	}

	/** @param int[] $ids Order ids. */
	private function order_links( array $ids ): string {
		$links = array();
		foreach ( array_slice( $ids, 0, 30 ) as $id ) {
			$url     = self::order_url( (int) $id );
			$links[] = '<a href="' . esc_url( $url ) . '">#' . (int) $id . '</a>';
		}
		if ( count( $ids ) > 30 ) {
			/* translators: %d: number of further orders. */
			$links[] = esc_html( sprintf( __( '+%d more', 'pagapress' ), count( $ids ) - 30 ) );
		}
		return implode( ', ', $links );
	}
}
