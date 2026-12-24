<?php
/**
 * Delivery dates, time slots with capacity, slot fees and local pickup scheduling.
 *
 * Classic checkout: own fieldset (chips or native date input) re-rendered through update_order_review fragments.
 * Checkout block: WooCommerce additional checkout fields (select), validated server-side on the Store API.
 * Capacity: bookings table with a MySQL named lock around "count + reserve", released on cancel/refund/fail/trash.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Delivery;

use PagaPress\Admin\Status;
use PagaPress\Ajax;
use PagaPress\Assets;
use PagaPress\Context;
use PagaPress\Modules\AbstractModule;
use PagaPress\Modules\Fields\Express;
use PagaPress\Settings;
use PagaPress\Templates;

defined( 'ABSPATH' ) || exit;

final class Module extends AbstractModule {

	const BLOCK_DATES = 'pagapress_delivery_block_dates';
	const FEE_ID      = 'pagapress-delivery-fee';
	const BLOCK_NS    = 'pagapress';

	/** Option: when an order last came in without the date picker having been shown. */
	const NO_PICKER_OPTION = 'pagapress_delivery_no_picker';

	/** Block additional field ids. */
	const F_DATE     = 'pagapress/delivery-date';
	const F_SLOT     = 'pagapress/delivery-slot';
	const F_LOCATION = 'pagapress/delivery-location';

	/** @var bool */
	private static $shared = false;

	/** @var array|null Booking waiting for the order id / final step: ['order_id'=>int,'meta'=>array]. */
	private $pending = null;

	/** @var bool The Checkout block really has a date field to answer (or there is no date to offer at all). */
	private $block_fields = false;

	/** @var string|null Wallet type of this request ('' = normal checkout), worked out once. */
	private $express = null;

	/** @var bool The posted classic checkout never had the date picker. */
	private $picker_missing = false;

	/** @var bool This order was let through without a required date / time. */
	private $date_missing = false;

	public function id(): string {
		return 'delivery';
	}

	public function title(): string {
		return __( 'Delivery & pickup scheduling', 'paga' );
	}

	public function description(): string {
		return __( 'Customers choose a delivery or pickup date and time at checkout.', 'paga' );
	}

	public function enabled_by_default(): bool {
		return false;
	}

	public function block_support(): string {
		// Block: native select fields + server validation; slot filtering per date is a progressive enhancement.
		return 'partial';
	}

	public function texts(): array {
		return array( 'fee_label', 'reminder_subject', 'reminder_body' );
	}

	public function defaults(): array {
		return array(
			'dates_enabled'   => true,
			'date_required'   => true,
			'slots_enabled'   => true,
			'slot_required'   => true,
			'lead_value'      => 1,
			'lead_unit'       => 'days',
			'business_days'   => false,
			'cutoff'          => '',
			'max_days'        => 14,
			'weekdays'        => array( '1', '2', '3', '4', '5', '6' ),
			'day_capacity'    => 0,
			'slot_buffer'     => 0,
			'methods_mode'    => 'all',
			'methods'         => array(),
			'pickup_enabled'  => true,
			'picker'          => 'chips',
			'position'        => 'before_payment',
			'show_remaining'  => true,
			'remaining_below' => 0,
			'fee_label'       => '',
			'fee_taxable'     => true,
			'block_fields'    => true,
			'admin_column'    => true,
			'change_enabled'  => false,
			'change_hours'    => 24,
			'reminder_enabled' => false,
			'reminder_days'   => 1,
			'reminder_subject' => __( 'Your order {order_number} is planned for {delivery_date}', 'paga' ),
			'reminder_body'   => __( "Hi {first_name},\n\nA short reminder of your order {order_number}:\n\n{delivery_details}\n\n{change_button}\n\nQuestions? Just reply to this email.", 'paga' ),
		);
	}

	public function fields(): array {
		$weekdays = array(
			'1' => __( 'Monday', 'paga' ),
			'2' => __( 'Tuesday', 'paga' ),
			'3' => __( 'Wednesday', 'paga' ),
			'4' => __( 'Thursday', 'paga' ),
			'5' => __( 'Friday', 'paga' ),
			'6' => __( 'Saturday', 'paga' ),
			'7' => __( 'Sunday', 'paga' ),
		);
		$editor = esc_url( admin_url( 'admin.php?page=' . AdminPage::SLUG . '&tab=editor' ) );
		$dates  = array( 'key' => 'dates_enabled' );
		$times  = array( 'key' => 'slots_enabled' );
		return array(
			array(
				'type'  => 'heading',
				'label' => __( 'Dates', 'paga' ),
				/* translators: %s: URL of the editor of time slots, places and holidays. */
				'help'  => sprintf( __( 'Add holidays on the <a href="%s">Slots, locations & holidays</a> tab.', 'paga' ), $editor ),
			),
			array( 'key' => 'dates_enabled', 'type' => 'checkbox', 'label' => __( 'Ask for a delivery date', 'paga' ) ),
			array( 'key' => 'date_required', 'type' => 'checkbox', 'label' => __( 'A date is required', 'paga' ), 'help' => __( 'For delivery and pickup.', 'paga' ) ),
			array( 'key' => 'weekdays', 'type' => 'multiselect', 'label' => __( 'Delivery days', 'paga' ), 'options' => $weekdays ),
			array( 'key' => 'lead_value', 'type' => 'number', 'min' => 0, 'max' => 720, 'label' => __( 'How soon', 'paga' ), 'help' => __( 'The time you need between the order and the delivery.', 'paga' ), 'when' => $dates ),
			array(
				'key'     => 'lead_unit',
				'type'    => 'select',
				'label'   => __( 'Counted in', 'paga' ),
				'options' => array(
					'days'  => __( 'days', 'paga' ),
					'hours' => __( 'hours', 'paga' ),
				),
				'when'    => $dates,
			),
			array( 'key' => 'business_days', 'type' => 'checkbox', 'label' => __( 'Count working days only', 'paga' ), 'help' => __( 'Days you do not deliver, and holidays, are skipped when counting.', 'paga' ) ),
			array( 'key' => 'cutoff', 'type' => 'text', 'label' => __( 'Order before', 'paga' ), 'placeholder' => '14:00', 'help' => __( 'Later orders count from the next day. Leave empty for no limit.', 'paga' ) ),
			array( 'key' => 'max_days', 'type' => 'number', 'min' => 0, 'max' => 365, 'label' => __( 'How far ahead', 'paga' ), 'after' => __( 'days', 'paga' ), 'help' => __( 'The furthest date a customer can choose.', 'paga' ) ),
			array(
				'key'     => 'methods_mode',
				'type'    => 'select',
				'label'   => __( 'Ask for a date with', 'paga' ),
				'options' => array(
					'all'      => __( 'Every shipping method except pickup', 'paga' ),
					'selected' => __( 'Only the methods I choose', 'paga' ),
				),
				'when'    => $dates,
			),
			array( 'key' => 'methods', 'type' => 'multiselect', 'label' => __( 'Shipping methods', 'paga' ), 'options' => self::method_options(), 'when' => array( 'key' => 'methods_mode', 'value' => 'selected' ) ),
			array( 'type' => 'heading', 'label' => __( 'Times', 'paga' ) ),
			array( 'key' => 'slots_enabled', 'type' => 'checkbox', 'label' => __( 'Offer a time', 'paga' ), 'help' => sprintf( /* translators: %s: URL of the editor of time slots, places and holidays. */ __( 'Add your times on the <a href="%s">Slots, locations & holidays</a> tab. Without them only a date is asked.', 'paga' ), $editor ) ),
			array( 'key' => 'slot_required', 'type' => 'checkbox', 'label' => __( 'A time is required', 'paga' ), 'when' => $times ),
			array( 'key' => 'slot_buffer', 'type' => 'number', 'min' => 0, 'max' => 1440, 'label' => __( 'Stop offering a time', 'paga' ), 'after' => __( 'minutes before it starts', 'paga' ), 'when' => $times ),
			array( 'type' => 'heading', 'label' => __( 'Local pickup', 'paga' ) ),
			array( 'key' => 'pickup_enabled', 'type' => 'checkbox', 'label' => __( 'Let pickup customers choose a date', 'paga' ), 'help' => sprintf( /* translators: %s: URL of the editor of time slots, places and holidays. */ __( 'Add your pickup places on the <a href="%s">Slots, locations & holidays</a> tab.', 'paga' ), $editor ) ),
			array( 'type' => 'heading', 'label' => __( 'After the order', 'paga' ) ),
			array( 'key' => 'change_enabled', 'type' => 'checkbox', 'label' => __( 'Let customers change their date', 'paga' ), 'help' => __( 'In My Account and through a link in their emails. They see the dates and times that are free, at the same fee. You get an email about every change.', 'paga' ) ),
			array( 'key' => 'change_hours', 'type' => 'number', 'min' => 0, 'max' => 336, 'label' => __( 'Until', 'paga' ), 'after' => __( 'hours before', 'paga' ), 'help' => __( 'Counted from the start of the chosen time, or of the day when there is no time.', 'paga' ), 'when' => array( 'key' => 'change_enabled' ) ),
			array( 'key' => 'reminder_enabled', 'type' => 'checkbox', 'label' => __( 'Send a reminder by email', 'paga' ), 'help' => __( 'Sent from 10:00 on, for orders that are being processed.', 'paga' ) ),
			array( 'key' => 'reminder_days', 'type' => 'number', 'min' => 1, 'max' => 7, 'label' => __( 'Send it', 'paga' ), 'after' => __( 'days before', 'paga' ), 'when' => array( 'key' => 'reminder_enabled' ) ),
			array( 'key' => 'reminder_subject', 'type' => 'text', 'label' => __( 'Subject', 'paga' ), 'when' => array( 'key' => 'reminder_enabled' ) ),
			array( 'key' => 'reminder_body', 'type' => 'textarea', 'label' => __( 'Text', 'paga' ), 'help' => __( 'You can use {first_name}, {order_number}, {delivery_date}, {delivery_details}, {change_button} and {store_name}. The button only appears while the date can still be changed.', 'paga' ), 'when' => array( 'key' => 'reminder_enabled' ) ),
			array( 'type' => 'heading', 'label' => __( 'How it looks', 'paga' ) ),
			array(
				'key'     => 'picker',
				'type'    => 'select',
				'label'   => __( 'Date picker', 'paga' ),
				'options' => array(
					'chips'  => __( 'Buttons with the dates, by week', 'paga' ),
					'native' => __( 'A date field', 'paga' ),
				),
				'classic' => true,
			),
			array(
				'key'     => 'position',
				'type'    => 'select',
				'label'   => __( 'Place', 'paga' ),
				'options' => array(
					'before_payment'         => __( 'Before payment', 'paga' ),
					'after_customer_details' => __( 'After the address fields', 'paga' ),
				),
				'classic' => true,
			),
			array( 'key' => 'show_remaining', 'type' => 'checkbox', 'label' => __( 'Show places left', 'paga' ), 'help' => __( 'For example "3 left" next to a time.', 'paga' ) ),
			array( 'key' => 'remaining_below', 'type' => 'number', 'min' => 0, 'max' => 1000, 'label' => __( 'Only when this many or fewer are left', 'paga' ), 'help' => __( '0 shows it always.', 'paga' ), 'when' => array( 'key' => 'show_remaining' ) ),
			array( 'key' => 'admin_column', 'type' => 'checkbox', 'label' => __( 'Show the date in the orders list', 'paga' ) ),
			array( 'type' => 'heading', 'label' => __( 'Fee for a time', 'paga' ), 'fold' => true, 'help' => __( 'The fee itself is set on each time.', 'paga' ) ),
			array( 'key' => 'fee_label', 'type' => 'text', 'label' => __( 'Name of the fee', 'paga' ), 'placeholder' => __( 'Delivery time fee', 'paga' ) ),
			array( 'key' => 'fee_taxable', 'type' => 'checkbox', 'label' => __( 'The fee is taxable', 'paga' ) ),
			array( 'type' => 'heading', 'label' => __( 'Limits', 'paga' ), 'fold' => true ),
			array( 'key' => 'day_capacity', 'type' => 'number', 'min' => 0, 'max' => 100000, 'label' => __( 'Deliveries a day', 'paga' ), 'help' => __( 'A full day cannot be chosen. 0 means no limit.', 'paga' ) ),
			array( 'key' => 'block_fields', 'type' => 'checkbox', 'label' => __( 'Ask on the Checkout block too', 'paga' ), 'help' => __( 'Needs WooCommerce 8.9 or newer.', 'paga' ) ),
		);
	}

	public function status(): array {
		$s         = Service::settings();
		$editor    = admin_url( 'admin.php?page=' . AdminPage::SLUG . '&tab=editor' );
		$locations = Service::locations();
		$pickup    = ! empty( $s['pickup_enabled'] );
		$delivery  = ! empty( $s['dates_enabled'] );

		if ( Schedule::no_picker_recent( (int) get_option( self::NO_PICKER_OPTION, 0 ), time() ) ) {
			return array( array( 'warning', __( 'An order came in without the date picker being shown. Your theme or page builder may leave out part of the checkout.', 'paga' ), admin_url( 'admin.php?page=' . AdminPage::SLUG . '&view=missing' ), __( 'See orders without a date', 'paga' ) ) );
		}
		if ( ! $delivery && ( ! $pickup || ! $locations ) ) {
			return $pickup
				? array( array( 'warning', __( 'Local pickup is on, but no pickup place is set up yet.', 'paga' ), $editor, __( 'Add a place', 'paga' ) ) )
				: array( array( 'off', __( 'Delivery dates and local pickup are both switched off.', 'paga' ) ) );
		}
		if ( $delivery && 'selected' === $s['methods_mode'] && ! $s['methods'] ) {
			return array( array( 'warning', __( 'No shipping method is chosen, so no delivery date is asked.', 'paga' ) ) );
		}
		if ( Context::is_block_checkout() && ( empty( $s['block_fields'] ) || ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) ) {
			return array( array( 'warning', __( 'Your checkout page uses the Checkout block and the date fields are not on it, so nobody is asked for a date. See "Ask on the Checkout block too" under Limits.', 'paga' ) ) );
		}

		$ctx   = $delivery ? Service::ctx( 'delivery' ) : Service::ctx( 'pickup', '', $locations[0]['id'] );
		$dates = Service::available_dates( $ctx );
		if ( $dates ) {
			$date = Service::format_date( (string) $dates[0]['date'], 'earliest' );
			return array(
				array(
					'on',
					sprintf( $delivery ? /* translators: %s: date, e.g. "Monday, 28 December". */ __( 'The next date a customer can choose now is %s.', 'paga' ) : /* translators: %s: date, e.g. "Monday, 28 December". */ __( 'The next pickup date a customer can choose now is %s.', 'paga' ), $date ),
					Status::checkout_url(),
					__( 'See it on my store', 'paga' ),
				),
			);
		}
		$why  = Service::engine( $ctx )->blocked_reason( Service::now(), Service::booked( $ctx ) );
		$text = array(
			'weekdays' => __( 'No date can be chosen: no delivery day is ticked.', 'paga' ),
			'closed'   => __( 'No date can be chosen: every day within "How far ahead" is closed or a holiday.', 'paga' ),
			'full'     => __( 'No date can be chosen: the days are fully booked.', 'paga' ),
			'times'    => __( 'No date can be chosen: none of your times is offered on a delivery day.', 'paga' ),
			'lead'     => __( 'No date can be chosen: "How soon" reaches past "How far ahead".', 'paga' ),
		)[ $why ] ?? __( 'No date can be chosen right now.', 'paga' );
		return array( array( 'warning', $text, $editor, __( 'Check times and holidays', 'paga' ) ) );
	}

	/** Shipping method types and zone instances for the mapping multiselect. */
	private static function method_options(): array {
		$out = array();
		if ( ! function_exists( 'WC' ) || ! did_action( 'woocommerce_init' ) ) {
			return $out;
		}
		try {
			foreach ( WC()->shipping()->get_shipping_methods() as $id => $method ) {
				if ( in_array( $id, Config::PICKUP_METHODS, true ) ) {
					continue;
				}
				/* translators: %s: shipping method, e.g. Flat rate */
				$out[ $id ] = sprintf( __( '%s (all zones)', 'paga' ), $method->get_method_title() );
			}
			if ( class_exists( '\WC_Shipping_Zones' ) ) {
				$zones   = \WC_Shipping_Zones::get_zones();
				$zones[] = array(
					'zone_name'        => __( 'Rest of the world', 'paga' ),
					'shipping_methods' => ( new \WC_Shipping_Zone( 0 ) )->get_shipping_methods(),
				);
				foreach ( $zones as $zone ) {
					foreach ( (array) $zone['shipping_methods'] as $m ) {
						if ( in_array( $m->id, Config::PICKUP_METHODS, true ) ) {
							continue;
						}
						$out[ $m->id . ':' . $m->instance_id ] = $zone['zone_name'] . ' — ' . $m->get_title();
					}
				}
			}
		} catch ( \Throwable $e ) {
			return $out;
		}
		return $out;
	}

	public function tables( string $prefix, string $collate ): array {
		return array( Bookings::schema( $prefix, $collate ) );
	}

	public function admin_pages(): array {
		$page = new AdminPage();
		return array(
			array(
				'slug'       => AdminPage::SLUG,
				'title'      => __( 'Delivery schedule', 'paga' ),
				'menu_title' => __( 'Delivery', 'paga' ),
				'render'     => array( $page, 'render' ),
			),
		);
	}

	/* ------------------------------------------------------------------
	 * Boot
	 * ---------------------------------------------------------------- */

	/** Hooks needed in every context (front, admin, REST, cron), registered once. */
	private function shared(): void {
		if ( self::$shared ) {
			return;
		}
		self::$shared = true;

		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
			add_action( $hook, array( PrepDays::class, 'forget' ), 10, 3 );
		}

		// Capacity lifecycle.
		add_action( 'woocommerce_order_status_changed', array( $this, 'on_status_changed' ), 10, 4 );
		add_action( 'woocommerce_trash_order', array( $this, 'on_trash' ) );
		add_action( 'wp_trash_post', array( $this, 'on_trash_post' ) );
		add_action( 'woocommerce_untrash_order', array( $this, 'on_untrash' ) );
		add_action( 'untrashed_post', array( $this, 'on_untrash_post' ) );
		add_action( 'woocommerce_before_delete_order', array( $this, 'on_delete' ) );
		add_action( 'before_delete_post', array( $this, 'on_delete_post' ) );
		add_action( 'shutdown', array( Bookings::class, 'unlock_all' ) );

		( new Display() )->hooks();
		( new Customer() )->hooks();
		( new Reminders() )->hooks();
		( new AdminPage() )->rest_hooks();
	}

	public function admin_boot(): void {
		$this->shared();
		( new AdminPage() )->hooks();
		( new OrderEditor() )->hooks();
		PrepDays::admin_hooks();
		add_filter( 'pagapress_overview_alerts', array( $this, 'overview_alerts' ) );
		add_filter( 'pagapress_translatable_texts', array( Service::class, 'translatable_texts' ) );
		if ( $this->opt( 'admin_column' ) ) {
			( new Display() )->admin_column_hooks();
		}
	}

	public function boot(): void {
		$this->shared();

		// Classic checkout.
		$hook = 'woocommerce_review_order_before_payment';
		if ( 'after_customer_details' === $this->opt( 'position' ) ) {
			// With steps, the picker is part of the shipping step, above its buttons.
			$steps = Settings::module_enabled( 'checkout' ) && 'multi-step' === Settings::get( 'checkout', 'layout' );
			$hook  = $steps ? 'woocommerce_checkout_shipping' : 'woocommerce_checkout_after_customer_details';
		}
		$hook = (string) apply_filters( 'pagapress_delivery_classic_hook', $hook );
		add_action( $hook, array( $this, 'render_classic' ), 'woocommerce_checkout_shipping' === $hook ? 20 : 10 );
		add_filter( 'woocommerce_update_order_review_fragments', array( $this, 'fragment' ) );
		add_action( 'woocommerce_checkout_update_order_review', array( $this, 'capture_review_post' ) );
		add_action( 'woocommerce_checkout_process', array( $this, 'capture_checkout_post' ) );
		add_action( 'woocommerce_after_checkout_validation', array( $this, 'validate_classic' ), 20, 2 );
		add_action( 'woocommerce_checkout_create_order', array( $this, 'create_order_classic' ), 20, 2 );
		add_action( 'woocommerce_checkout_order_created', array( $this, 'order_created_classic' ) );
		add_action( 'woocommerce_checkout_order_exception', array( Bookings::class, 'unlock_all' ) );

		// Fees (classic + block).
		add_action( 'woocommerce_cart_calculate_fees', array( $this, 'add_fee' ) );
		add_action( 'woocommerce_checkout_create_order_fee_item', array( $this, 'tag_fee_item' ), 10, 3 );

		// Checkout block.
		if ( $this->opt( 'block_fields' ) ) {
			if ( did_action( 'woocommerce_init' ) ) {
				$this->register_block_fields();
			} else {
				add_action( 'woocommerce_init', array( $this, 'register_block_fields' ) );
			}
		}
		add_action( 'woocommerce_store_api_checkout_update_customer_from_request', array( $this, 'block_capture_request' ), 10, 2 );
		add_action( 'woocommerce_store_api_checkout_update_draft', array( $this, 'block_capture_draft' ) );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( $this, 'block_validate_order' ), 20, 2 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'block_order_processed' ), 5 );
		add_action( 'pagapress_store_api_update', array( $this, 'store_api_update' ), 10, 2 );

		Ajax::front( 'delivery_slots', array( $this, 'ajax_slots' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ), 20 );
	}

	/* ------------------------------------------------------------------
	 * Classic checkout UI
	 * ---------------------------------------------------------------- */

	public function render_classic(): void {
		// Outside the refreshed fragment: proves the theme runs this hook, also while there is nothing to choose yet.
		echo '<input type="hidden" name="pagapress_delivery_hook" value="1" />';
		echo $this->picker_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- template escapes.
	}

	/** @param mixed $fragments */
	public function fragment( $fragments ) {
		if ( is_array( $fragments ) ) {
			$fragments['.pagapress-delivery'] = $this->picker_html();
		}
		return $fragments;
	}

	/** Build the picker view model and render the template. */
	public function picker_html(): string {
		$ctx = Service::current_context();
		if ( 'none' === $ctx['type'] ) {
			return '<div class="pagapress-delivery" hidden></div>';
		}
		$s         = Service::settings();
		$choice    = Service::session_choice();
		$pickup    = 'pickup' === $ctx['type'];
		$locations = array();
		if ( $pickup ) {
			foreach ( Service::locations() as $l ) {
				$locations[] = array(
					'id'      => $l['id'],
					'name'    => Service::in_page_language( 'place', $l['id'], $l['name'] ),
					'address' => Service::in_page_language( 'address', $l['id'], $l['address'] ),
					'checked' => $l['id'] === $ctx['location_id'],
				);
			}
		}
		$dates      = Service::available_dates( $ctx, $this->resumed_order_id() );
		$uses_slots = Service::uses_slots( $ctx );
		$values     = array_column( $dates, 'date' );
		$sel_date   = in_array( $choice['date'], $values, true ) ? $choice['date'] : '';
		$picker     = 'native' === $s['picker'] ? 'native' : 'chips';

		$view_dates = array();
		foreach ( $dates as $d ) {
			$slots = array();
			foreach ( $d['slots'] as $slot ) {
				$slots[] = $this->slot_view( $slot, $d['date'] === $sel_date && $slot['id'] === $choice['slot'] );
			}
			$view_dates[] = array(
				'date'    => $d['date'],
				'weekday' => Service::format_date( $d['date'], 'weekday' ),
				'day'     => Service::format_date( $d['date'], 'day' ),
				'long'    => Service::format_date( $d['date'] ),
				'checked' => $d['date'] === $sel_date,
				'slots'   => $slots,
			);
		}
		$groups = array();
		foreach ( Config::group_by_week( $view_dates, Service::today() ) as $g ) {
			if ( 0 === $g['offset'] ) {
				$label = __( 'This week', 'paga' );
			} elseif ( 1 === $g['offset'] ) {
				$label = __( 'Next week', 'paga' );
			} else {
				/* translators: %s: date of the Monday, e.g. "16 Nov". */
				$label = sprintf( __( 'Week of %s', 'paga' ), Service::format_date( $g['monday'], 'day' ) );
			}
			$groups[] = array(
				'label' => $label,
				'dates' => $g['dates'],
			);
		}

		$vars = array(
			'type'          => $ctx['type'],
			'pickup'        => $pickup,
			'locations'     => $locations,
			'location_id'   => $ctx['location_id'],
			'needs_location' => $pickup && '' === $ctx['location_id'],
			'groups'        => $groups,
			'dates'         => $view_dates,
			'why'           => Service::why( $ctx, $dates ),
			'selected_date' => $sel_date,
			'uses_slots'    => $uses_slots,
			'date_required' => ! empty( $s['date_required'] ),
			'slot_required' => ! empty( $s['slot_required'] ),
			'picker'        => $picker,
			'min'           => $values ? $values[0] : '',
			'max'           => $values ? end( $values ) : '',
			'title'         => $pickup ? __( 'Pickup', 'paga' ) : __( 'Delivery', 'paga' ),
		);
		return Templates::render( 'delivery/picker', (array) apply_filters( 'pagapress_delivery_picker_vars', $vars, $ctx ), false );
	}

	/** Slot view model (label, fee, remaining text). */
	public function slot_view( array $slot, bool $checked = false ): array {
		$s         = Service::settings();
		$remaining = null;
		if ( ! empty( $s['show_remaining'] ) && null !== $slot['remaining'] ) {
			$below = (int) $s['remaining_below'];
			if ( $below <= 0 || $slot['remaining'] <= $below ) {
				/* translators: %d: remaining capacity of a time slot. */
				$remaining = sprintf( _n( '%d left', '%d left', (int) $slot['remaining'], 'paga' ), (int) $slot['remaining'] );
			}
		}
		$fee = (float) $slot['fee'];
		return array(
			'id'        => $slot['id'],
			'label'     => Service::slot_text( $slot ),
			'fee'       => $fee,
			'fee_text'  => $fee > 0 ? '+' . wp_strip_all_tags( html_entity_decode( wc_price( $fee ), ENT_QUOTES, 'UTF-8' ) ) : '',
			'remaining' => $remaining,
			'checked'   => $checked,
		);
	}

	/**
	 * Keep the session choice in sync on every update_order_review (Woo serializes the whole form in post_data,
	 * so the re-rendered fragment shows what the shopper picked).
	 *
	 * @param string $post_data Serialized form.
	 */
	public function capture_review_post( $post_data ): void {
		$data = array();
		parse_str( is_string( $post_data ) ? $post_data : '', $data );
		if ( empty( $data['pagapress_delivery_present'] ) ) {
			return;
		}
		$this->store_posted_choice( $data );
	}

	public function capture_checkout_post(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Woo verified the checkout nonce before this hook.
		$post = (array) wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized in sanitize_choice().
		// Wallet requests have their own rule (express_skip()).
		$this->picker_missing = Schedule::picker_missing( $post ) && '' === $this->express_type();
		if ( $this->picker_missing ) {
			$this->drop_stale_choice( $this->resumed_order_id() );
		}
		if ( empty( $post['pagapress_delivery_present'] ) ) {
			return;
		}
		$this->store_posted_choice( $post );
	}

	/** Without a picker the shopper cannot change an old choice that is full or closed, so forget it (and its fee). */
	private function drop_stale_choice( int $order_id ): void {
		$choice = Service::session_choice();
		$code   = Service::validate( Service::current_context( $choice ), $choice, $order_id );
		if ( '' !== $code && ! Schedule::express_skippable( $code ) ) {
			Service::set_session_choice( array() );
		}
	}

	private function store_posted_choice( array $data ): void {
		$prev   = Service::session_choice();
		$choice = Service::sanitize_choice(
			array(
				'date'     => $data['pagapress_delivery_date'] ?? '',
				'slot'     => $data['pagapress_delivery_slot'] ?? '',
				'location' => $data['pagapress_delivery_location'] ?? $prev['location'],
			)
		);
		Service::set_session_choice( $choice );
	}

	/**
	 * @param array     $data   Posted data.
	 * @param \WP_Error $errors Errors.
	 */
	public function validate_classic( $data, $errors ): void {
		if ( ! $errors instanceof \WP_Error ) {
			return;
		}
		$choice = Service::session_choice();
		$ctx    = Service::current_context( $choice );
		$code   = Service::validate( $ctx, $choice, $this->resumed_order_id() );
		if ( '' !== $code && ! $this->can_skip( $code ) ) {
			$errors->add( 'pagapress_delivery_' . $code, Service::error_message( $code, $ctx, $choice['date'] ), array( 'id' => 'pagapress-delivery' ) );
		}
	}

	private function resumed_order_id(): int {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return 0;
		}
		$id = absint( WC()->session->get( 'order_awaiting_payment' ) );
		return $id ? $id : absint( WC()->session->get( 'store_api_draft_order' ) ); // The Checkout block keeps its own.
	}

	/**
	 * Race-safe step: lock the date, re-check live capacity, write meta. Throwing aborts Woo's checkout with the
	 * message (WC_Checkout::create_order() turns exceptions into a checkout error).
	 *
	 * @param \WC_Order $order Order (not saved yet).
	 * @param array     $data  Posted data.
	 * @throws \Exception When the slot filled meanwhile.
	 */
	public function create_order_classic( $order, $data ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$choice = Service::session_choice();
		$ctx    = Service::current_context( $choice );
		$meta   = $this->lock_and_check( $ctx, $choice, (int) $order->get_id() );
		$this->mark_missing( $order );
		Service::sync_plain_meta( $order, (array) $meta );
		if ( null === $meta ) {
			$order->delete_meta_data( Service::META_KEY );
			$this->pending = array(
				'order_id' => (int) $order->get_id(),
				'meta'     => null,
			);
			return;
		}
		$order->update_meta_data( Service::META_KEY, $meta );
		$this->pending = array(
			'order_id' => (int) $order->get_id(),
			'meta'     => $meta,
		);
	}

	/** @param \WC_Order $order Saved order. */
	public function order_created_classic( $order ): void {
		if ( $order instanceof \WC_Order ) {
			$this->commit( $order );
		}
	}

	/**
	 * Lock + live re-check. Returns the meta to store, null when nothing is scheduled.
	 *
	 * @throws \Exception With a shopper-facing message when the choice is no longer possible.
	 */
	private function lock_and_check( array $ctx, array $choice, int $order_id ): ?array {
		if ( 'none' === $ctx['type'] || '' === $choice['date'] ) {
			$code = Service::validate( $ctx, $choice, $order_id );
			if ( '' !== $code && ! $this->can_skip( $code ) ) {
				throw new \Exception( esc_html( Service::error_message( $code, $ctx, $choice['date'] ) ), (int) self::http_status( $code ) );
			}
			$this->date_missing = '' !== $code;
			return null;
		}
		$type = 'pickup' === $ctx['type'] ? 'pickup' : 'delivery';
		if ( ! Bookings::lock( $type, (string) $ctx['location_id'], $choice['date'] ) ) {
			throw new \Exception( esc_html( Service::error_message( 'busy', $ctx ) ), 503 );
		}
		Service::flush_memo();
		$code = Service::validate( $ctx, $choice, $order_id );
		if ( '' !== $code && $this->can_skip( $code ) ) {
			// An order with a date but no time (or no pickup location): keep what was chosen, ask for the rest later.
			$this->date_missing = true;
			if ( 'slot_required' === $code ) {
				return Service::build_meta( $ctx, $choice );
			}
			Bookings::unlock_all();
			return null;
		}
		if ( '' !== $code ) {
			Bookings::unlock_all();
			if ( function_exists( 'WC' ) && WC()->session ) {
				WC()->session->set( 'refresh_totals', true ); // The classic checkout then draws the dates again.
			}
			throw new \Exception( esc_html( Service::error_message( $code, $ctx, $choice['date'] ) ), (int) self::http_status( $code ) );
		}
		return Service::build_meta( $ctx, $choice );
	}

	/**
	 * The wallet type when this request is an express-pay order (Apple Pay, Google Pay…), else ''. The wallet sheet
	 * never shows the date picker, so a required date cannot be answered there.
	 */
	private function express_type(): string {
		if ( null === $this->express ) {
			$this->express = Express::current();
		}
		return $this->express;
	}

	/** Whether an error is waived because the shopper had no way to answer it. */
	private function can_skip( string $code ): bool {
		return ( $this->picker_missing && Schedule::express_skippable( $code ) ) || $this->express_skip( $code );
	}

	/** Whether a "nothing chosen" error is waived because the order comes from a wallet button. */
	private function express_skip( string $code ): bool {
		if ( ! Schedule::express_skippable( $code ) || '' === $this->express_type() ) {
			return false;
		}
		/**
		 * Whether an express-pay order may be placed without a required delivery / pickup date or time.
		 * Return false to refuse such orders instead (the wallet payment then fails).
		 *
		 * @param bool   $allow Default true.
		 * @param string $code  date_required | slot_required | location_required.
		 * @param string $type  Wallet type.
		 */
		return (bool) apply_filters( 'pagapress_delivery_express_allow', true, $code, $this->express_type() );
	}

	/** Flag the order so the shop sets the date afterwards (the caller saves the order). */
	private function mark_missing( \WC_Order $order ): void {
		if ( $this->date_missing ) {
			$order->update_meta_data( OrderEditor::META_MISSING, $this->picker_missing ? OrderEditor::NO_PICKER : ( $this->express_type() ?: 'express' ) );
		} else {
			$order->delete_meta_data( OrderEditor::META_MISSING );
		}
	}

	/** @param array $alerts Overview alerts. */
	public function overview_alerts( $alerts ) {
		$alerts = is_array( $alerts ) ? $alerts : array();
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return $alerts;
		}
		$ids = wc_get_orders(
			OrderEditor::missing_args() + array(
				'limit'  => 20,
				'return' => 'ids',
				'status' => array( 'wc-processing', 'wc-on-hold' ),
			)
		);
		$n = is_array( $ids ) ? count( $ids ) : 0;
		if ( $n ) {
			$alerts[] = array(
				'warning',
				/* translators: %s: number of orders (20+ when there are more). */
				sprintf( _n( '%s open order came in without a delivery date. Set one on the order screen.', '%s open orders came in without a delivery date. Set one on each order screen.', $n, 'paga' ), $n >= 20 ? '20+' : (string) $n ),
				admin_url( 'admin.php?page=' . AdminPage::SLUG . '&view=missing' ),
			);
		}
		return $alerts;
	}

	/** 409 when capacity ran out meanwhile, 400 for a missing / invalid choice. */
	private static function http_status( string $code ): int {
		return in_array( $code, array( 'slot_full', 'day_full' ), true ) ? 409 : 400;
	}

	/** Write (or remove) the booking for the order and release the lock. */
	private function commit( \WC_Order $order ): void {
		if ( null === $this->pending ) {
			return;
		}
		$meta          = $this->pending['meta'];
		$this->pending = null;
		$order_id      = (int) $order->get_id();
		if ( $this->date_missing ) {
			$this->date_missing = false;
			if ( $this->picker_missing ) {
				update_option( self::NO_PICKER_OPTION, time(), false );
				$order->add_order_note( __( 'The date picker was not shown at checkout, so no delivery / pickup date or time was chosen. Agree one with the customer and set it on this order screen.', 'paga' ) );
			} else {
				$order->add_order_note( __( 'Paid with express pay before a delivery / pickup date or time was chosen. Set it on this order screen.', 'paga' ) );
			}
		}
		if ( null === $meta ) {
			Bookings::delete( $order_id );
			Bookings::unlock_all();
			return;
		}
		Bookings::reserve( $order_id, Service::booking_from_meta( $meta ) );
		Bookings::unlock_all();
		Service::flush_memo();
		/**
		 * A delivery / pickup booking was reserved for an order.
		 *
		 * @param int       $order_id Order id.
		 * @param array     $meta     _pagapress_delivery meta (date, slot_id, slot_label, location_id, location_label, type…).
		 * @param \WC_Order $order    Order.
		 */
		do_action( 'pagapress_delivery_booked', $order_id, $meta, $order );
	}

	/* ------------------------------------------------------------------
	 * Fees
	 * ---------------------------------------------------------------- */

	/** @param \WC_Cart $cart Cart. */
	public function add_fee( $cart ): void {
		if ( ! $cart instanceof \WC_Cart ) {
			return;
		}
		$choice = Service::session_choice();
		if ( '' === $choice['date'] || '' === $choice['slot'] ) {
			return;
		}
		$ctx = Service::current_context( $choice );
		// A date that has become too early (another product in the cart, the day went by) is not charged for.
		if ( 'none' !== $ctx['type'] && $choice['date'] < Service::engine( $ctx )->earliest( Service::now() )->format( 'Y-m-d' ) ) {
			return;
		}
		$fee = Service::fee_for( $ctx, $choice );
		if ( $fee <= 0 ) {
			return;
		}
		$slot  = Service::slot_def( $ctx, $choice['slot'] );
		$label = trim( $this->text( 'fee_label' ) );
		if ( '' === $label ) {
			$label = 'pickup' === $ctx['type'] ? __( 'Pickup time fee', 'paga' ) : __( 'Delivery time fee', 'paga' );
		}
		if ( $slot ) {
			$label .= ' (' . Service::slot_text( $slot ) . ')';
		}
		$cart->fees_api()->add_fee(
			array(
				'id'      => self::FEE_ID,
				'name'    => $label,
				'amount'  => $fee,
				'taxable' => (bool) $this->opt( 'fee_taxable' ),
			)
		);
	}

	/**
	 * @param \WC_Order_Item_Fee $item    Item.
	 * @param string             $fee_key Key.
	 * @param object             $fee     Cart fee.
	 */
	public function tag_fee_item( $item, $fee_key, $fee ): void {
		if ( is_object( $fee ) && isset( $fee->id ) && self::FEE_ID === $fee->id && $item instanceof \WC_Order_Item_Fee ) {
			$item->add_meta_data( '_pagapress_delivery_fee', 1, true );
		}
	}

	/* ------------------------------------------------------------------
	 * Checkout block
	 * ---------------------------------------------------------------- */

	public function register_block_fields(): void {
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}
		$s         = Service::settings();
		$locations = ! empty( $s['pickup_enabled'] ) ? Service::locations() : array();
		$contexts  = array();
		if ( ! empty( $s['dates_enabled'] ) ) {
			$contexts[] = Service::ctx( 'delivery' );
		}
		foreach ( $locations as $l ) {
			$contexts[] = Service::ctx( 'pickup', '', $l['id'] );
		}
		if ( ! $contexts ) {
			return;
		}

		$slowest = PrepDays::max_in_shop();
		$dates   = $this->block_dates( $contexts, $slowest );

		// Options = union of rule-based dates / slots of every context (capacity is enforced per request).
		$slots = array();
		foreach ( $contexts as $ctx ) {
			if ( Service::uses_slots( $ctx ) ) {
				$prefix = 'pickup' === $ctx['type'] && count( $locations ) > 1 ? Service::in_page_language( 'place', $ctx['location_id'], Service::location( $ctx['location_id'] )['name'] ) . ' · ' : '';
				foreach ( Service::rules( $ctx )['slots'] as $slot ) {
					$view                 = $this->slot_view( $slot + array( 'remaining' => null ) );
					$slots[ $slot['id'] ] = array(
						'value' => $slot['id'],
						'label' => $prefix . $view['label'] . ( $view['fee_text'] ? ' (' . $view['fee_text'] . ')' : '' ),
					);
				}
			}
		}
		$date_options = array();
		foreach ( $dates as $date ) {
			$date_options[] = array(
				'value' => $date,
				'label' => Service::format_date( $date, 'weekday' ) . ' ' . Service::format_date( $date, 'day' ),
			);
		}

		$rules_ok = class_exists( '\Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFieldsSchema\Validation' );
		$label    = $locations && ! empty( $s['dates_enabled'] ) ? __( 'Delivery or pickup date', 'paga' ) : ( $locations ? __( 'Pickup date', 'paga' ) : __( 'Delivery date', 'paga' ) );
		$fields   = array();
		if ( count( $locations ) > 1 ) {
			$opts = array();
			foreach ( $locations as $l ) {
				$opts[] = array(
					'value' => $l['id'],
					'label' => Service::in_page_language( 'place', $l['id'], $l['name'] ),
				);
			}
			$fields[] = array(
				'id'       => self::F_LOCATION,
				'label'    => __( 'Pickup location', 'paga' ),
				'options'  => $opts,
				'hidden'   => $rules_ok ? array( 'cart' => array( 'properties' => array( 'prefers_collection' => array( 'const' => false ) ) ) ) : false,
			);
		}
		if ( ! $date_options ) {
			$this->block_fields = true; // Nothing to choose from: a required date is refused with that message, as on the classic checkout.
		} else {
			$fields[] = array(
				'id'      => self::F_DATE,
				'label'   => $label,
				'needed'  => ! empty( $s['date_required'] ), // Who needs none reads so under the list (no_dates_text()).
				'options' => $date_options,
				'hidden'  => $rules_ok ? array( 'cart' => array( 'properties' => array( 'needs_shipping' => array( 'const' => false ) ) ) ) : false,
			);
		}
		if ( $slots && $date_options ) {
			$fields[] = array(
				'id'      => self::F_SLOT,
				'label'   => __( 'Time slot', 'paga' ),
				'needed'  => ! empty( $s['slot_required'] ),
				'options' => array_values( $slots ),
				'hidden'  => $rules_ok ? array( 'cart' => array( 'properties' => array( 'needs_shipping' => array( 'const' => false ) ) ) ) : false,
			);
		}
		foreach ( $fields as $f ) {
			$args = array(
				'id'                         => $f['id'],
				'label'                      => $f['label'],
				'location'                   => 'order',
				'type'                       => 'select',
				'options'                    => $f['options'],
				// Required-ness depends on the chosen shipping method, so it is enforced server-side.
				'required'                   => false,
				'show_in_order_confirmation' => false,
			);
			if ( ! empty( $f['hidden'] ) ) {
				$args['hidden'] = $f['hidden'];
			}
			/**
			 * Filter the args passed to woocommerce_register_additional_checkout_field() for a delivery field.
			 *
			 * @param array $args Field args.
			 */
			$args = (array) apply_filters( 'pagapress_delivery_block_field_args', $args );
			// Else WooCommerce calls it "(optional)", yet the order is refused without it. After the filter: it may rename the field.
			if ( ! empty( $f['needed'] ) && ! isset( $args['optionalLabel'] ) && isset( $args['label'] ) ) {
				$args['optionalLabel'] = $args['label'];
			}
			try {
				woocommerce_register_additional_checkout_field( $args );
				$this->block_fields = $this->block_fields || self::F_DATE === $f['id'];
			} catch ( \Throwable $e ) {
				if ( function_exists( 'wc_get_logger' ) ) {
					wc_get_logger()->warning( 'Paga delivery: could not register block field ' . $f['id'] . ': ' . $e->getMessage(), array( 'source' => 'pagapress' ) );
				}
			}
		}
	}

	/**
	 * Every date of the Checkout block's list. WooCommerce wants its fields on every page, and this takes a while in a
	 * shop with many places and slots, so it is kept for five minutes. What is really free is checked per request.
	 *
	 * @param array[] $contexts Contexts to join.
	 * @param int     $slowest  Most extra preparation days of any product.
	 * @return string[] Y-m-d.
	 */
	private function block_dates( array $contexts, int $slowest ): array {
		// Somebody else's rules can depend on the visitor: never keep those.
		$keep = ! has_filter( 'pagapress_delivery_slots_for_date' ) && ! has_filter( 'pagapress_delivery_available_dates' );
		$key  = md5( (string) wp_json_encode( array( PAGAPRESS_VERSION, Service::today(), Service::settings(), Service::config(), $contexts, $slowest ) ) );
		$kept = $keep ? get_transient( self::BLOCK_DATES ) : false;
		if ( is_array( $kept ) && ( $kept['key'] ?? '' ) === $key && is_array( $kept['dates'] ?? null ) ) {
			return $kept['dates'];
		}
		// The list is made before the cart is known: it reaches as far as the slowest product could push it.
		$dates = array();
		foreach ( $contexts as $ctx ) {
			if ( $slowest > 0 ) {
				$last          = Service::engine( array_merge( $ctx, array( 'extra_days' => $slowest ) ) )->last_date( Service::now() );
				$ctx['window'] = (int) round( ( strtotime( $last . ' 12:00 UTC' ) - strtotime( Service::today() . ' 12:00 UTC' ) ) / DAY_IN_SECONDS );
			}
			foreach ( Service::available_dates( $ctx, 0, false ) as $d ) {
				$dates[ $d['date'] ] = true;
			}
		}
		ksort( $dates );
		$dates = array_map( 'strval', array_keys( $dates ) );
		if ( $keep ) {
			set_transient( self::BLOCK_DATES, array( 'key' => $key, 'dates' => $dates ), 5 * MINUTE_IN_SECONDS );
		}
		return $dates;
	}

	/**
	 * Choice from a Store API request's additional_fields (null when the request carries none of ours).
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	private function request_choice( $request ): ?array {
		if ( ! $request instanceof \WP_REST_Request ) {
			return null;
		}
		$fields = $request['additional_fields'];
		if ( ! is_array( $fields ) || ! array_intersect_key( $fields, array_flip( array( self::F_DATE, self::F_SLOT, self::F_LOCATION ) ) ) ) {
			return null;
		}
		$prev = Service::session_choice();
		return Service::sanitize_choice(
			array(
				'date'     => $fields[ self::F_DATE ] ?? '',
				'slot'     => $fields[ self::F_SLOT ] ?? '',
				'location' => $fields[ self::F_LOCATION ] ?? $prev['location'],
			)
		);
	}

	/**
	 * Before totals are calculated on place-order: sync the session so the slot fee matches the posted slot.
	 *
	 * @param \WC_Customer     $customer Customer.
	 * @param \WP_REST_Request $request  Request.
	 */
	public function block_capture_request( $customer, $request ): void {
		$choice = $this->request_choice( $request );
		if ( null !== $choice ) {
			Service::set_session_choice( $choice );
		} elseif ( ! $this->block_fields && '' === $this->express_type() ) {
			// No block field: an old choice from the classic picker must not add its fee once it cannot be booked.
			$this->drop_stale_choice( function_exists( 'WC' ) && WC()->session ? absint( WC()->session->get( 'store_api_draft_order' ) ) : 0 );
		}
	}

	/** @param \WP_REST_Request $request PATCH request (WooCommerce 10.8+). */
	public function block_capture_draft( $request ): void {
		$this->block_capture_request( null, $request );
	}

	/**
	 * Authoritative block validation + race-safe lock (POST only; PATCH just syncs the session).
	 *
	 * @param \WC_Order        $order   Order.
	 * @param \WP_REST_Request $request Request.
	 * @throws \Exception RouteException with a shopper-facing message.
	 */
	public function block_validate_order( $order, $request ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$choice = $this->request_choice( $request );
		if ( null !== $choice ) {
			Service::set_session_choice( $choice );
		} else {
			$choice = Service::session_choice();
		}
		if ( ! $request instanceof \WP_REST_Request || 'POST' !== $request->get_method() ) {
			return;
		}
		$ctx = Service::order_context( $order, $choice );
		// No block fields (setting off, WooCommerce before 8.9): the buyer cannot answer here, so never
		// refuse. A date from the classic picker that is still good is kept; wallet orders are handled as usual.
		if ( ! $this->block_fields && '' === $this->express_type() && ( '' === $choice['date'] || '' !== Service::validate( $ctx, $choice, (int) $order->get_id() ) ) ) {
			return;
		}
		try {
			$meta = $this->lock_and_check( $ctx, $choice, (int) $order->get_id() );
		} catch ( \Exception $e ) {
			$code = 'pagapress_delivery_unavailable';
			if ( class_exists( '\Automattic\WooCommerce\StoreApi\Exceptions\RouteException' ) ) {
				throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( esc_html( $code ), esc_html( wp_specialchars_decode( $e->getMessage(), ENT_QUOTES ) ), $e->getCode() ? (int) $e->getCode() : 400 );
			}
			throw $e;
		}
		$this->mark_missing( $order );
		Service::sync_plain_meta( $order, (array) $meta );
		if ( null === $meta ) {
			$order->delete_meta_data( Service::META_KEY );
		} else {
			$order->update_meta_data( Service::META_KEY, $meta );
		}
		$this->pending = array(
			'order_id' => (int) $order->get_id(),
			'meta'     => $meta,
		);
	}

	/** @param \WC_Order $order Order (status pending, before payment). */
	public function block_order_processed( $order ): void {
		if ( $order instanceof \WC_Order && null !== $this->pending && (int) $this->pending['order_id'] === (int) $order->get_id() ) {
			$this->commit( $order );
		}
	}

	/**
	 * PagaPress.refreshCheckout({action:'delivery_select', date, slot, location}) from the block JS.
	 *
	 * @param string $action Action.
	 * @param array  $data   Data.
	 */
	public function store_api_update( $action, $data ): void {
		if ( 'delivery_select' !== $action || ! is_array( $data ) ) {
			return;
		}
		$prev = Service::session_choice();
		Service::set_session_choice(
			array(
				'date'     => $data['date'] ?? $prev['date'],
				'slot'     => $data['slot'] ?? $prev['slot'],
				'location' => $data['location'] ?? $prev['location'],
			)
		);
	}

	/* ------------------------------------------------------------------
	 * Front endpoint: wc-ajax=pagapress_delivery_slots
	 * ---------------------------------------------------------------- */

	public function ajax_slots(): void {
		Ajax::verify();
		nocache_headers();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified above.
		$choice = Service::sanitize_choice(
			array(
				'date'     => isset( $_POST['date'] ) ? wp_unslash( $_POST['date'] ) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
				'slot'     => isset( $_POST['slot'] ) ? wp_unslash( $_POST['slot'] ) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
				'location' => isset( $_POST['location'] ) ? wp_unslash( $_POST['location'] ) : Service::session_choice()['location'], // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			)
		);
		// phpcs:enable
		$ctx   = Service::current_context( $choice );
		$dates = Service::available_dates( $ctx, $this->resumed_order_id() );
		$out   = array(
			'type'     => $ctx['type'],
			'location' => $ctx['location_id'],
			'usesSlots' => Service::uses_slots( $ctx ),
			'dates'    => array(),
			'slots'    => array(),
			'date'     => $choice['date'],
			'valid'    => false,
			'why'      => $dates ? Service::why( $ctx, $dates ) : self::no_dates_text( $ctx ),
		);
		foreach ( $dates as $d ) {
			$out['dates'][] = array(
				'date'  => $d['date'],
				'label' => Service::format_date( $d['date'] ),
			);
			if ( $d['date'] === $choice['date'] ) {
				$out['valid'] = true;
				foreach ( $d['slots'] as $slot ) {
					$out['slots'][] = $this->slot_view( $slot, $slot['id'] === $choice['slot'] );
				}
			}
		}
		if ( $choice['date'] && ! $out['valid'] ) {
			$out['message'] = Service::error_message( 'date_unavailable', $ctx, $choice['date'] );
		}
		wp_send_json_success( $out );
	}

	/** Why there is nothing to choose, in the words of the classic picker. */
	private static function no_dates_text( array $ctx ): string {
		if ( 'none' === $ctx['type'] ) {
			return '' === $ctx['rate'] && WC()->cart && WC()->cart->needs_shipping()
				? __( 'Dates appear once a shipping method is chosen.', 'paga' )
				: __( 'No date is needed for this order.', 'paga' );
		}
		if ( 'pickup' !== $ctx['type'] ) {
			return __( 'There are no delivery dates available at the moment.', 'paga' );
		}
		return '' === $ctx['location_id']
			? __( 'Choose a pickup location to see the available dates and times.', 'paga' )
			: __( 'There are no pickup dates available at the moment.', 'paga' );
	}

	/* ------------------------------------------------------------------
	 * Assets
	 * ---------------------------------------------------------------- */

	public function enqueue(): void {
		if ( 'checkout' !== Context::page_type() ) {
			return;
		}
		$block = Context::is_block_checkout() && has_block( 'woocommerce/checkout', (int) get_queried_object_id() );
		if ( $block && ! $this->opt( 'block_fields' ) ) {
			return;
		}
		Assets::style( 'pagapress-delivery', 'css/delivery/delivery.css' );
		Assets::script( 'pagapress-delivery', 'js/delivery/delivery.js', $block ? array() : array( 'jquery' ) );
		Assets::add_front_data(
			'delivery',
			array(
				'mode'         => $block ? 'block' : 'classic',
				'slotRequired' => ! empty( Service::settings()['slot_required'] ),
				'fields'       => array(
					'date'     => self::F_DATE,
					'slot'     => self::F_SLOT,
					'location' => self::F_LOCATION,
				),
				'i18n'         => array(
					/* translators: %1$d: number of time slots, %2$s: date. */
					'slotsFor'   => __( '%1$d time slots available on %2$s.', 'paga' ),
					/* translators: %s: date. */
					'noSlots'    => __( 'No time slots are left on %s. Please choose another date.', 'paga' ),
					'full'       => __( 'Full', 'paga' ),
					'unavailable' => __( 'Not available', 'paga' ),
					'loading'    => __( 'Loading available times…', 'paga' ),
					'chooseSlot' => __( 'Choose a time slot', 'paga' ),
					'noDate'     => __( 'Please choose a date.', 'paga' ),
					'noTime'     => __( 'Please choose a time.', 'paga' ),
					'noLocation' => __( 'Please choose a pickup location.', 'paga' ),
					'required'   => __( 'required', 'paga' ),
				),
			)
		);
	}

	/* ------------------------------------------------------------------
	 * Capacity lifecycle
	 * ---------------------------------------------------------------- */

	public static function release_statuses(): array {
		/**
		 * Order statuses that free the booked capacity.
		 *
		 * @param string[] $statuses Without the wc- prefix.
		 */
		return array_map( 'strval', (array) apply_filters( 'pagapress_delivery_release_statuses', array( 'cancelled', 'refunded', 'failed', 'trash' ) ) );
	}

	/**
	 * @param int       $order_id Order id.
	 * @param string    $from     Old status.
	 * @param string    $to       New status.
	 * @param \WC_Order $order    Order.
	 */
	public function on_status_changed( $order_id, $from, $to, $order = null ): void {
		$order_id = (int) $order_id;
		$release  = self::release_statuses();
		if ( in_array( $to, $release, true ) ) {
			if ( Bookings::set_status( $order_id, Bookings::RELEASED ) && $order instanceof \WC_Order ) {
				$order->add_order_note( __( 'Delivery / pickup slot released.', 'paga' ) );
			}
			return;
		}
		if ( in_array( $from, $release, true ) && 'checkout-draft' !== $to ) {
			$this->rereserve( $order_id, $order instanceof \WC_Order ? $order : wc_get_order( $order_id ) );
		}
	}

	/** Re-reserve a restored order (no capacity block: the merchant restored it on purpose; we add a note when overbooked). */
	private function rereserve( int $order_id, $order ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$meta = Service::order_meta( $order );
		if ( empty( $meta['date'] ) ) {
			return;
		}
		$booking  = Service::booking_from_meta( $meta );
		$existing = Bookings::get( $order_id );
		if ( $existing && Bookings::RESERVED === $existing['status'] && $existing['date'] === $booking['date'] && $existing['slot_id'] === $booking['slot_id'] ) {
			return; // Already counted (e.g. HPOS + legacy untrash hooks both fired).
		}
		$ctx = Service::ctx( $booking['type'], '', $booking['location_id'] );
		$code    = 'none' === $ctx['type'] ? '' : Service::engine( $ctx )->check( $booking['date'], $booking['slot_id'], Service::now(), Service::booked( $ctx, $order_id ) );
		Bookings::reserve( $order_id, $booking );
		Service::flush_memo();
		$order->add_order_note(
			in_array( $code, array( 'slot_full', 'day_full' ), true )
				? __( 'Delivery / pickup slot reserved again. Note: the slot is now over capacity.', 'paga' )
				: __( 'Delivery / pickup slot reserved again.', 'paga' )
		);
	}

	/** @param int $order_id Order id (HPOS). */
	public function on_trash( $order_id ): void {
		Bookings::set_status( (int) $order_id, Bookings::RELEASED );
	}

	/** @param int $post_id Post id (legacy order storage). */
	public function on_trash_post( $post_id ): void {
		if ( self::is_order_post( (int) $post_id ) ) {
			Bookings::set_status( (int) $post_id, Bookings::RELEASED );
		}
	}

	/** @param int $order_id Order id. */
	public function on_untrash( $order_id ): void {
		$order = wc_get_order( (int) $order_id );
		if ( $order instanceof \WC_Order && ! in_array( $order->get_status(), self::release_statuses(), true ) ) {
			$this->rereserve( (int) $order_id, $order );
		}
	}

	/** @param int $post_id Post id. */
	public function on_untrash_post( $post_id ): void {
		if ( self::is_order_post( (int) $post_id ) ) {
			$this->on_untrash( (int) $post_id );
		}
	}

	/** @param int $order_id Order id. */
	public function on_delete( $order_id ): void {
		Bookings::delete( (int) $order_id );
	}

	/** @param int $post_id Post id. */
	public function on_delete_post( $post_id ): void {
		if ( self::is_order_post( (int) $post_id ) ) {
			Bookings::delete( (int) $post_id );
		}
	}

	private static function is_order_post( int $post_id ): bool {
		$type = get_post_type( $post_id );
		return in_array( $type, array( 'shop_order', 'shop_order_placehold' ), true );
	}
}
