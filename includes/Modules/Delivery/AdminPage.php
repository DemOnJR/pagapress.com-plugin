<?php
/**
 * Admin screen "PagaPress → Delivery": schedule of the next 14 days (bookings per date / slot with order links)
 * and the editor for time slots, pickup locations and holidays (vanilla JS repeater → REST, JSON).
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
		$base = admin_url( 'admin.php?page=' . self::SLUG );
		echo '<div class="wrap pagapress-admin pagapress-delivery-admin-page">';
		echo '<h1>' . esc_html__( 'Delivery & pickup', 'pagapress' ) . '</h1>';
		echo '<nav class="nav-tab-wrapper" aria-label="' . esc_attr__( 'Delivery sections', 'pagapress' ) . '">';
		printf( '<a href="%s" class="nav-tab %s"%s>%s</a>', esc_url( $base ), 'schedule' === $tab ? 'nav-tab-active' : '', 'schedule' === $tab ? ' aria-current="page"' : '', esc_html__( 'Schedule', 'pagapress' ) );
		printf( '<a href="%s" class="nav-tab %s"%s>%s</a>', esc_url( add_query_arg( 'tab', 'editor', $base ) ), 'editor' === $tab ? 'nav-tab-active' : '', 'editor' === $tab ? ' aria-current="page"' : '', esc_html__( 'Slots, locations & holidays', 'pagapress' ) );
		printf( '<a href="%s" class="nav-tab">%s</a>', esc_url( admin_url( 'admin.php?page=pagapress-settings&tab=delivery' ) ), esc_html__( 'Rules', 'pagapress' ) );
		echo '</nav>';

		if ( 'editor' === $tab ) {
			echo '<div id="pagapress-delivery-editor" class="pagapress-delivery-editor"><p>' . esc_html__( 'Loading editor…', 'pagapress' ) . '</p></div>';
			echo '<noscript><p>' . esc_html__( 'The editor needs JavaScript.', 'pagapress' ) . '</p></noscript>';
		} else {
			$this->render_schedule();
		}
		echo '</div>';
	}

	private function render_schedule(): void {
		$tz    = Service::tz();
		$today = Service::today();
		$to    = Service::now()->setTime( 12, 0 )->modify( '+' . ( self::DAYS - 1 ) . ' days' )->format( 'Y-m-d' );
		$rows  = Bookings::in_range( $today, $to );

		/* translators: %s: timezone name. */
		echo '<p class="description">' . esc_html( sprintf( __( 'Reserved bookings for the next 14 days (store timezone: %s). Cancelled, refunded, failed and trashed orders do not count.', 'pagapress' ), wp_timezone_string() ) ) . '</p>';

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
				echo '<tr><th scope="row">' . esc_html( Service::format_date( $date, 'weekday' ) . ' ' . Service::format_date( $date, 'site' ) ) . ( $closed ? ' <span class="pagapress-delivery-closed">(' . esc_html( $closed ) . ')</span>' : '' ) . '</th>';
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
			$url     = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && method_exists( '\Automattic\WooCommerce\Utilities\OrderUtil', 'get_order_admin_edit_url' )
				? \Automattic\WooCommerce\Utilities\OrderUtil::get_order_admin_edit_url( $id )
				: admin_url( 'post.php?post=' . $id . '&action=edit' );
			$links[] = '<a href="' . esc_url( $url ) . '">#' . (int) $id . '</a>';
		}
		if ( count( $ids ) > 30 ) {
			/* translators: %d: number of further orders. */
			$links[] = esc_html( sprintf( __( '+%d more', 'pagapress' ), count( $ids ) - 30 ) );
		}
		return implode( ', ', $links );
	}
}
