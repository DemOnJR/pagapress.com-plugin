<?php
/**
 * Fields module: checkout field editor (reorder, label, placeholder, required, width, hide, custom fields),
 * conditional display, order meta + admin/email/thank-you display.
 *
 * Classic checkout. On the Checkout block, custom fields are registered through WooCommerce's
 * additional checkout fields API (woocommerce_register_additional_checkout_field, WC >= 8.9) when available.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Fields;

use PagaPress\Admin\Admin;
use PagaPress\Assets;
use PagaPress\Context;
use PagaPress\Modules\AbstractModule;
use PagaPress\Templates;

defined( 'ABSPATH' ) || exit;

class Module extends AbstractModule {

	const ID         = 'fields';
	const OPTION     = 'pagapress_fields_config';
	const META_SNAP  = '_pagapress_fields';
	const BLOCK_NS   = 'pagapress';

	/** @var array|null */
	private $config = null;

	/** @var bool Skip our filters while collecting the raw field list in admin. */
	private $raw = false;

	/** @var array Locale overrides, per address form being edited. */
	private $overrides = array();

	/** @var string[] Keys hidden by conditions in the current checkout request. */
	private $hidden_now = array();

	public function id(): string {
		return self::ID;
	}

	public function title(): string {
		return __( 'Checkout fields', 'paga' );
	}

	public function description(): string {
		return __( 'Edit, reorder, hide and add checkout fields with conditional logic. Fields from other plugins are kept unless you hide them.', 'paga' );
	}

	public function block_support(): string {
		// Custom fields and their rules work on the Checkout block; edits to core fields and widths are classic-only.
		return 'partial';
	}

	public function defaults(): array {
		return array(
			'show_admin'     => true,
			'show_email'     => true,
			'show_thankyou'  => true,
			'apply_account'  => true,
			'block_register' => true,
			'express_mode'   => Express::MODE_COLLECT,
		);
	}

	public function fields(): array {
		return array(
			array( 'type' => 'heading', 'label' => __( 'Field editor', 'paga' ), 'help' => sprintf( /* translators: %s: link */ __( 'Add, hide, rename and reorder fields in the <a href="%s">Field editor</a>.', 'paga' ), esc_url( admin_url( 'admin.php?page=pagapress-fields' ) ) ) ),
			array( 'key' => 'show_admin', 'type' => 'checkbox', 'label' => __( 'Show custom field values on the admin order screen', 'paga' ) ),
			array( 'key' => 'show_email', 'type' => 'checkbox', 'label' => __( 'Show custom field values in order emails', 'paga' ) ),
			array( 'key' => 'show_thankyou', 'type' => 'checkbox', 'label' => __( 'Show custom field values on the thank-you / order details page', 'paga' ) ),
			array( 'key' => 'apply_account', 'type' => 'checkbox', 'label' => __( 'Also apply billing/shipping changes to My Account address forms', 'paga' ) ),
			array( 'key' => 'block_register', 'type' => 'checkbox', 'label' => __( 'Register custom fields on the Checkout block', 'paga' ), 'help' => __( 'Uses WooCommerce\'s additional checkout fields API (WooCommerce 8.9+). Display rules follow there from WooCommerce 9.9, except rules on cart categories. Width is not supported, and values are stored and shown by WooCommerce itself.', 'paga' ) ),
			array(
				'key'     => 'express_mode',
				'type'    => 'select',
				'label'   => __( 'Express pay (Apple Pay, Google Pay) and required custom fields', 'paga' ),
				'options' => array(
					Express::MODE_COLLECT => __( 'Let the order through and ask for the answers after payment', 'paga' ),
					Express::MODE_STRICT  => __( 'Keep the fields required (express payments fail when they are empty)', 'paga' ),
				),
				'help'    => __( 'Express buttons pay from the wallet\'s own sheet and cannot show your custom fields. With the first choice the customer is asked on the order confirmation page, and the order is flagged until they answer. This covers the buttons of Stripe and WooPayments.', 'paga' ),
			),
		);
	}

	public function admin_pages(): array {
		return array(
			array(
				'slug'   => 'pagapress-fields',
				'title'  => __( 'Checkout fields', 'paga' ),
				'render' => array( $this, 'render_admin_page' ),
			),
		);
	}

	/* ------------------------------------------------------------------
	 * Config
	 * ---------------------------------------------------------------- */

	public function config(): array {
		if ( null === $this->config ) {
			$raw          = get_option( self::OPTION, '' );
			$decoded      = is_string( $raw ) ? json_decode( $raw, true ) : $raw;
			$this->config = is_array( $decoded ) ? $decoded : array();
			foreach ( FieldConfig::SECTIONS as $section ) {
				$this->config[ $section ] = isset( $this->config[ $section ] ) && is_array( $this->config[ $section ] ) ? $this->config[ $section ] : array();
			}
			/**
			 * Filter the field editor configuration at runtime.
			 *
			 * @param array $config Sanitized config (see FieldConfig).
			 */
			$this->config = FieldConfig::drop_protected_rules( (array) apply_filters( 'pagapress_fields_config', $this->config ) );
		}
		return $this->config;
	}

	public function save_config( array $config ): void {
		$clean = FieldConfig::sanitize( $config );
		update_option( self::OPTION, wp_json_encode( $clean ), false );
		$this->config    = null;
		$this->overrides = array();
		/**
		 * Fired after the field editor configuration was saved.
		 *
		 * @param array $clean Sanitized config.
		 */
		do_action( 'pagapress_fields_saved', $clean );
	}

	/** Custom entries keyed by field key. */
	private function custom_entries(): array {
		return array_filter(
			FieldConfig::index( $this->config() ),
			static function ( $e ) {
				return ! empty( $e['custom'] ) && empty( $e['hidden'] );
			}
		);
	}

	/* ------------------------------------------------------------------
	 * Boot
	 * ---------------------------------------------------------------- */

	public function boot(): void {
		add_filter( 'woocommerce_checkout_fields', array( $this, 'filter_checkout_fields' ), 9999 );
		// Also with "apply to My Account" off: the checkout needs to know which fields the country hides.
		add_filter( 'woocommerce_billing_fields', array( $this, 'filter_billing_fields' ), 9999, 2 );
		add_filter( 'woocommerce_shipping_fields', array( $this, 'filter_shipping_fields' ), 9999, 2 );
		add_filter( 'woocommerce_get_country_locale', array( $this, 'filter_locale' ), 9999 );
		add_filter( 'woocommerce_get_country_locale_default', array( $this, 'filter_locale_default' ), 9999 );

		add_filter( 'woocommerce_checkout_posted_data', array( $this, 'blank_hidden_values' ), 20 );
		add_action( 'woocommerce_after_checkout_validation', array( $this, 'validate' ), 20, 2 );
		add_action( 'woocommerce_checkout_create_order', array( $this, 'save_order_meta' ), 20, 2 );

		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ), 20 );
		add_action( 'woocommerce_checkout_before_customer_details', array( $this, 'print_facts' ) );
		add_filter( 'woocommerce_update_order_review_fragments', array( $this, 'facts_fragment' ) );

		add_action( 'woocommerce_order_details_after_customer_details', array( $this, 'render_thankyou' ) );
		add_filter( 'woocommerce_email_order_meta_fields', array( $this, 'email_fields' ), 10, 3 );

		// Express pay: ask for skipped required fields after payment.
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'block_express_order' ) );
		add_action( 'woocommerce_order_details_before_order_table', array( $this, 'render_complete_form' ) );
		add_action( 'admin_post_pagapress_fields_complete', array( $this, 'handle_complete' ) );
		add_action( 'admin_post_nopriv_pagapress_fields_complete', array( $this, 'handle_complete' ) );

		if ( $this->opt( 'block_register' ) ) {
			if ( did_action( 'woocommerce_init' ) ) {
				$this->register_block_fields();
			} else {
				add_action( 'woocommerce_init', array( $this, 'register_block_fields' ) );
			}
		}
	}

	public function admin_boot(): void {
		add_action( 'admin_post_pagapress_save_fields', array( $this, 'handle_save' ) );
		add_action( 'pagapress_admin_enqueue', array( $this, 'admin_enqueue' ) );
		add_action( 'woocommerce_admin_order_data_after_order_details', array( $this, 'render_admin_missing' ), 5 );
		if ( $this->opt( 'show_admin' ) ) {
			add_action( 'woocommerce_admin_order_data_after_billing_address', array( $this, 'render_admin_billing' ) );
			add_action( 'woocommerce_admin_order_data_after_shipping_address', array( $this, 'render_admin_shipping' ) );
			add_action( 'woocommerce_admin_order_data_after_order_details', array( $this, 'render_admin_order' ) );
		}
	}

	/* ------------------------------------------------------------------
	 * Field filters (late priority, merge — never drop unknown fields)
	 * ---------------------------------------------------------------- */

	public function filter_checkout_fields( $fields ) {
		if ( $this->raw || ! is_array( $fields ) ) {
			return $fields;
		}
		$config = $this->config();
		foreach ( FieldConfig::SECTIONS as $section ) {
			if ( empty( $config[ $section ] ) ) {
				continue;
			}
			$current            = isset( $fields[ $section ] ) && is_array( $fields[ $section ] ) ? $fields[ $section ] : array();
			$fields[ $section ] = FieldConfig::apply( $current, $config[ $section ] );
			if ( $this->express_collect() ) {
				// A wallet cannot fill these in: let the order through and ask after payment.
				$fields[ $section ] = Express::relax( $fields[ $section ], array_keys( $this->custom_entries() ) );
			}
		}
		return $fields;
	}

	public function filter_billing_fields( $fields, $country = '' ) {
		return $this->filter_address( $fields, 'billing', (string) $country );
	}

	public function filter_shipping_fields( $fields, $country = '' ) {
		return $this->filter_address( $fields, 'shipping', (string) $country );
	}

	private function filter_address( $fields, string $section, string $country ) {
		if ( $this->raw || ! is_array( $fields ) ) {
			return $fields;
		}
		if ( '' !== $country && function_exists( 'WC' ) && WC()->countries ) {
			$locale = WC()->countries->get_country_locale();
			$fields = FieldConfig::mark_country_hidden( $fields, (array) ( $locale[ $country ] ?? array() ), $section . '_' );
		}
		$entries = $this->config()[ $section ] ?? array();
		if ( ! $entries || ! $this->opt( 'apply_account' ) ) {
			// The checkout applies the changes itself, in filter_checkout_fields().
			return $fields;
		}
		$fields = FieldConfig::apply( $fields, $entries );
		// Display rules do not run on My Account, so a field that may be meant to be hidden cannot be required.
		return $section === $this->address_form() ? FieldConfig::relax_conditional( $fields, $entries ) : $fields;
	}

	/** The My Account address form of this request ('billing' or 'shipping'), else ''. */
	private function address_form(): string {
		if ( ! function_exists( 'is_wc_endpoint_url' ) || ! is_wc_endpoint_url( 'edit-address' ) ) {
			return '';
		}
		$slug = sanitize_title( (string) ( $GLOBALS['wp']->query_vars['edit-address'] ?? '' ) );
		if ( function_exists( 'wc_edit_address_i18n' ) ) {
			$slug = wc_edit_address_i18n( $slug, true );
		}
		return 'shipping' === $slug ? 'shipping' : 'billing';
	}

	/**
	 * Woo's address-i18n JS re-applies per-country labels/required flags when the country changes.
	 * Mirror our overrides for core address keys there so they survive a country switch.
	 *
	 * @param array $locale country => [ field => args ].
	 */
	public function filter_locale( $locale ) {
		if ( $this->raw || ! is_array( $locale ) ) {
			return $locale;
		}
		$overrides = $this->locale_overrides();
		if ( ! $overrides ) {
			return $locale;
		}
		foreach ( $locale as $country => $fields ) {
			if ( ! is_array( $fields ) ) {
				continue;
			}
			foreach ( $overrides as $key => $args ) {
				$current = isset( $fields[ $key ] ) && is_array( $fields[ $key ] ) ? $fields[ $key ] : array();
				if ( ! empty( $current['hidden'] ) && ! empty( $args['required'] ) ) {
					$args['required'] = false;
				}
				$locale[ $country ][ $key ] = array_merge( $current, $args );
			}
		}
		return $locale;
	}

	public function filter_locale_default( $fields ) {
		if ( $this->raw || ! is_array( $fields ) ) {
			return $fields;
		}
		foreach ( $this->locale_overrides() as $key => $args ) {
			$fields[ $key ] = array_merge( isset( $fields[ $key ] ) && is_array( $fields[ $key ] ) ? $fields[ $key ] : array(), $args );
		}
		return $fields;
	}

	/**
	 * Unprefixed address keys => label/required overrides (billing wins, shipping as fallback).
	 * On a My Account address form only that form's section counts.
	 */
	private function locale_overrides(): array {
		$form = $this->address_form();
		if ( isset( $this->overrides[ $form ] ) ) {
			return $this->overrides[ $form ];
		}
		$keys   = array( 'address_1', 'address_2', 'city', 'state', 'postcode', 'company', 'country' );
		$cache  = array();
		$config = $this->config();
		foreach ( '' !== $form ? array( $form ) : array( 'shipping', 'billing' ) as $section ) {
			foreach ( $config[ $section ] as $e ) {
				$base = substr( (string) $e['key'], strlen( $section ) + 1 );
				if ( ! in_array( $base, $keys, true ) || ! empty( $e['custom'] ) ) {
					continue;
				}
				$args = array();
				if ( isset( $e['label'] ) && '' !== $e['label'] ) {
					$args['label'] = $e['label'];
				}
				if ( isset( $e['required'] ) && 'country' !== $base ) {
					$args['required'] = (bool) $e['required'];
				}
				if ( isset( $e['placeholder'] ) && '' !== $e['placeholder'] ) {
					$args['placeholder'] = $e['placeholder'];
				}
				if ( '' !== $form && ! empty( $e['conditions'] ) ) {
					// Rules do not run here: optional, or WooCommerce's own setting when our changes stay off this form.
					if ( $this->opt( 'apply_account' ) ) {
						$args['required'] = false;
					} else {
						unset( $args['required'] );
					}
				}
				if ( $args ) {
					$cache[ $base ] = $args;
				}
			}
		}
		$this->overrides[ $form ] = $cache;
		return $cache;
	}

	/* ------------------------------------------------------------------
	 * Conditions (server side)
	 * ---------------------------------------------------------------- */

	/** Cart facts for rule evaluation. */
	public function cart_facts(): array {
		$facts = array(
			'products'   => array(),
			'categories' => array(),
			'subtotal'   => 0.0,
		);
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return $facts;
		}
		foreach ( WC()->cart->get_cart() as $item ) {
			$pid                   = (int) ( $item['product_id'] ?? 0 );
			$facts['products'][]   = $pid;
			if ( ! empty( $item['variation_id'] ) ) {
				$facts['products'][] = (int) $item['variation_id'];
			}
			$terms = function_exists( 'wc_get_product_term_ids' ) ? wc_get_product_term_ids( $pid, 'product_cat' ) : array();
			foreach ( $terms as $term_id ) {
				$facts['categories'][] = (int) $term_id;
				foreach ( get_ancestors( (int) $term_id, 'product_cat', 'taxonomy' ) as $parent ) {
					$facts['categories'][] = (int) $parent;
				}
			}
		}
		$facts['products']   = array_values( array_unique( $facts['products'] ) );
		$facts['categories'] = array_values( array_unique( $facts['categories'] ) );
		$facts['subtotal']   = (float) WC()->cart->get_displayed_subtotal();
		/**
		 * Filter cart facts used by conditional field rules.
		 *
		 * @param array $facts products, categories, subtotal.
		 */
		return (array) apply_filters( 'pagapress_fields_cart_facts', $facts );
	}

	/**
	 * Blank values of fields hidden by conditions so they are not saved.
	 *
	 * @param array $data Posted checkout data.
	 * @return array
	 */
	public function blank_hidden_values( $data ) {
		if ( ! is_array( $data ) ) {
			return $data;
		}
		$ctx              = array_merge( $this->cart_facts(), array( 'values' => $data ) );
		$this->hidden_now = FieldConfig::hidden_by_conditions( $this->config(), $ctx );
		foreach ( $this->hidden_now as $key ) {
			if ( array_key_exists( $key, $data ) ) {
				$data[ $key ] = '';
			}
		}
		return $data;
	}

	/**
	 * Hidden-by-condition fields are not required; validate custom field formats.
	 *
	 * @param array     $data   Posted data.
	 * @param \WP_Error $errors Errors.
	 */
	public function validate( $data, $errors ): void {
		if ( ! is_object( $errors ) || ! method_exists( $errors, 'remove' ) ) {
			return;
		}
		foreach ( $this->hidden_now as $key ) {
			$errors->remove( $key . '_required' );
			$errors->remove( $key . '_validation' );
		}
		$fields = function_exists( 'WC' ) ? WC()->checkout()->get_checkout_fields() : array();
		foreach ( $this->custom_entries() as $key => $e ) {
			if ( in_array( $key, $this->hidden_now, true ) || ! isset( $data[ $key ] ) || '' === (string) $data[ $key ] ) {
				continue;
			}
			// Skip shipping fields when shipping to the billing address.
			if ( 'shipping' === $e['section'] && empty( $data['ship_to_different_address'] ) ) {
				continue;
			}
			if ( ! isset( $fields[ $e['section'] ][ $key ] ) ) {
				continue;
			}
			$value = (string) $data[ $key ];
			$label = '<strong>' . esc_html( $e['label'] ?? $key ) . '</strong>';
			$bad   = false;
			switch ( $e['type'] ?? 'text' ) {
				case 'select':
				case 'radio':
					$bad = ! in_array( $value, wp_list_pluck( (array) ( $e['options'] ?? array() ), 'value' ), true );
					break;
				case 'number':
					$bad = ! is_numeric( $value );
					break;
				case 'date':
					$bad = ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value );
					break;
			}
			if ( $bad ) {
				/* translators: %s: field label. */
				$errors->add( $key . '_validation', sprintf( __( '%s is not valid.', 'paga' ), $label ), array( 'id' => $key ) );
			}
		}
	}

	/**
	 * Save custom values (HPOS-safe) + a label snapshot for display.
	 *
	 * @param \WC_Order $order Order.
	 * @param array     $data  Posted data.
	 */
	public function save_order_meta( $order, $data ): void {
		if ( ! is_object( $order ) || ! is_array( $data ) ) {
			return;
		}
		$snapshot = array();
		foreach ( $this->custom_entries() as $key => $e ) {
			if ( 'shipping' === $e['section'] && empty( $data['ship_to_different_address'] ) && ! array_key_exists( $key, $data ) ) {
				continue;
			}
			if ( ! array_key_exists( $key, $data ) ) {
				continue;
			}
			$value = $this->sanitize_value( $e, $data[ $key ] );
			if ( '' === $value ) {
				continue;
			}
			$order->update_meta_data( '_' . $key, $value );
			$snapshot[ $key ] = $this->snapshot_row( $e, $value );
		}
		if ( $snapshot ) {
			$order->update_meta_data( self::META_SNAP, $snapshot );
		}
		if ( $this->express_collect() ) {
			$this->mark_missing( $order, Express::missing( $this->custom_entries(), $data, $this->hidden_now, ! empty( $data['ship_to_different_address'] ) ) );
		}
		/**
		 * After custom checkout field values were added to the order (before it is saved).
		 *
		 * @param \WC_Order $order    Order.
		 * @param array     $snapshot key => [label, value, display, ...].
		 */
		do_action( 'pagapress_fields_order_saved', $order, $snapshot );
	}

	/** One stored answer with the label and display flags of the field at that moment. */
	private function snapshot_row( array $e, string $value ): array {
		return array(
			'label'         => (string) ( $e['label'] ?? ( $e['key'] ?? '' ) ),
			'value'         => $value,
			'display'       => FieldConfig::display_value( $e, $value, __( 'Yes', 'paga' ), __( 'No', 'paga' ) ),
			'type'          => (string) ( $e['type'] ?? 'text' ),
			'section'       => $e['section'],
			'show_admin'    => ! empty( $e['show_admin'] ),
			'show_email'    => ! empty( $e['show_email'] ),
			'show_thankyou' => ! empty( $e['show_thankyou'] ),
		);
	}

	/* ------------------------------------------------------------------
	 * Express pay (Apple Pay, Google Pay…): required custom fields are asked for after payment
	 * ---------------------------------------------------------------- */

	/** @var string|null Wallet type of this request ('' = normal checkout), worked out once. */
	private $express = null;

	/** The wallet type when this request is an express-pay order, else ''. */
	public function express_type(): string {
		if ( null === $this->express ) {
			$this->express = Express::current();
		}
		return $this->express;
	}

	private function express_collect(): bool {
		return Express::MODE_STRICT !== $this->opt( 'express_mode', Express::MODE_COLLECT ) && '' !== $this->express_type();
	}

	/**
	 * @param \WC_Order $order   Order (the caller saves it).
	 * @param string[]  $missing Keys of required fields without an answer.
	 */
	private function mark_missing( $order, array $missing ): void {
		$order->update_meta_data( Express::META_TYPE, $this->express_type() );
		if ( $missing ) {
			$order->update_meta_data( Express::META_MISSING, array_values( $missing ) );
		}
	}

	/** What WooCommerce stored for one of our fields on a Checkout block order. */
	private function block_value( $order, string $key ): string {
		foreach ( array( '_wc_other/', '_wc_billing/', '_wc_shipping/' ) as $prefix ) {
			$value = $order->get_meta( $prefix . self::BLOCK_NS . '/' . $key );
			if ( is_scalar( $value ) && '' !== (string) $value ) {
				return (string) $value;
			}
		}
		return '';
	}

	/**
	 * Checkout block / Store API: note which required fields an express order skipped.
	 *
	 * @param \WC_Order $order Order.
	 */
	public function block_express_order( $order ): void {
		if ( ! is_object( $order ) || ! $this->express_collect() || ! $this->opt( 'block_register' ) ) {
			return;
		}
		$entries = array();
		$values  = array();
		foreach ( $this->custom_entries() as $key => $e ) {
			// Fields kept off the block or shown by a condition are optional there, so they are never "missing".
			if ( ( isset( $e['block'] ) && ! $e['block'] ) || ! empty( $e['conditions'] ) ) {
				continue;
			}
			$entries[ $key ] = $e;
			$values[ $key ]  = $this->block_value( $order, $key );
		}
		$this->mark_missing( $order, Express::missing( $entries, $values, array(), true ) );
		$order->save();
	}

	/** Missing fields of an order that still exist in the editor: key => entry. */
	private function missing_entries( $order ): array {
		$missing = is_object( $order ) && method_exists( $order, 'get_meta' ) ? $order->get_meta( Express::META_MISSING ) : array();
		return array_intersect_key( $this->custom_entries(), array_flip( array_map( 'strval', is_array( $missing ) ? $missing : array() ) ) );
	}

	/**
	 * Order confirmation and My Account order view: ask for what the wallet skipped.
	 *
	 * @param \WC_Order $order Order.
	 */
	public function render_complete_form( $order ): void {
		static $done = false;
		if ( $done || ! is_object( $order ) || ! method_exists( $order, 'get_meta' ) ) {
			return;
		}
		$done   = true;
		$status = isset( $_GET['pagapress_details'] ) ? sanitize_key( wp_unslash( $_GET['pagapress_details'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.
		$todo   = $this->missing_entries( $order );
		if ( ! $todo ) {
			if ( 'saved' === $status ) {
				echo '<p class="woocommerce-message" role="status">' . esc_html__( 'Thank you. Your details are saved with your order.', 'paga' ) . '</p>';
			}
			return;
		}
		if ( $order->has_status( array( 'failed', 'cancelled', 'refunded' ) ) ) {
			return;
		}
		$fields = array();
		foreach ( $todo as $key => $e ) {
			$args             = FieldConfig::build_custom( $e );
			$args['required'] = true;
			$fields[ $key ]   = $args;
		}
		Templates::render(
			'fields/complete-form',
			array(
				'order'  => $order,
				'fields' => $fields,
				'action' => admin_url( 'admin-post.php' ),
				'status' => $status,
			)
		);
	}

	/** Saves the answers from the form above. The order key proves the visitor may touch this order. */
	public function handle_complete(): void {
		$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		$key      = isset( $_POST['order_key'] ) ? sanitize_text_field( wp_unslash( $_POST['order_key'] ) ) : '';
		$nonce    = isset( $_POST['pagapress_fields_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['pagapress_fields_nonce'] ) ) : '';
		$order    = $order_id && function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
		if ( ! $order || '' === $key || ! hash_equals( (string) $order->get_order_key(), $key ) || ! wp_verify_nonce( $nonce, 'pagapress_fields_complete_' . $order_id ) ) {
			wp_die( esc_html__( 'This form has expired. Please open your order confirmation again.', 'paga' ), '', array( 'response' => 403 ) );
		}
		$snap  = $order->get_meta( self::META_SNAP );
		$snap  = is_array( $snap ) ? $snap : array();
		$left  = array();
		$added = array();
		foreach ( $this->missing_entries( $order ) as $field => $e ) {
			$value = isset( $_POST[ $field ] ) ? $this->sanitize_value( $e, wp_unslash( $_POST[ $field ] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitize_value() sanitizes by field type.
			if ( '' === $value ) {
				$left[] = $field;
				continue;
			}
			$order->update_meta_data( '_' . $field, $value );
			$snap[ $field ] = $this->snapshot_row( $e, $value );
			$added[]        = $snap[ $field ]['label'] . ': ' . $snap[ $field ]['display'];
		}
		if ( $added ) {
			$order->update_meta_data( self::META_SNAP, $snap );
		}
		if ( $left ) {
			$order->update_meta_data( Express::META_MISSING, $left );
		} else {
			$order->delete_meta_data( Express::META_MISSING );
		}
		$order->save();
		if ( $added ) {
			/* translators: %s: list of "label: value" */
			$order->add_order_note( sprintf( __( 'The customer added details after paying with an express button. %s', 'paga' ), implode( '; ', $added ) ) );
			/**
			 * The customer answered checkout fields after an express payment.
			 *
			 * @param \WC_Order $order Order.
			 * @param string[]  $left  Keys still missing.
			 */
			do_action( 'pagapress_fields_completed', $order, $left );
		}
		$url = add_query_arg( 'pagapress_details', $left ? 'missing' : 'saved', $order->get_checkout_order_received_url() );
		wp_safe_redirect( $url . '#pagapress-complete-fields' );
		exit;
	}

	/**
	 * Admin order screen: flag answers the customer still owes.
	 *
	 * @param \WC_Order $order Order.
	 */
	public function render_admin_missing( $order ): void {
		$todo = $this->missing_entries( $order );
		if ( ! $todo ) {
			return;
		}
		$labels = Express::required_labels( array_map( static function ( $e ) { return array_merge( $e, array( 'required' => true ) ); }, $todo ) );
		echo '<div class="form-field form-field-wide pagapress-order-fields pagapress-order-fields--missing"><p><strong>' . esc_html__( 'Missing checkout details', 'paga' ) . '</strong><br />';
		/* translators: %s: list of field labels */
		echo esc_html( sprintf( __( 'Paid with an express button, which skips custom fields. Not answered yet: %s. The customer is asked on the order confirmation page.', 'paga' ), implode( ', ', $labels ) ) );
		echo '</p></div>';
	}

	private function sanitize_value( array $e, $value ): string {
		if ( is_array( $value ) ) {
			$value = implode( ', ', array_map( 'strval', $value ) );
		}
		$value = (string) $value;
		switch ( $e['type'] ?? 'text' ) {
			case 'checkbox':
				return '' !== $value && '0' !== $value ? '1' : '';
			case 'email':
				return sanitize_email( $value );
			case 'number':
				return is_numeric( $value ) ? (string) ( $value + 0 ) : '';
			case 'textarea':
				return sanitize_textarea_field( $value );
			case 'select':
			case 'radio':
				return in_array( $value, wp_list_pluck( (array) ( $e['options'] ?? array() ), 'value' ), true ) ? $value : '';
			default:
				return sanitize_text_field( $value );
		}
	}

	/* ------------------------------------------------------------------
	 * Display
	 * ---------------------------------------------------------------- */

	/**
	 * @param \WC_Order $order   Order.
	 * @param string    $where   show_admin | show_email | show_thankyou.
	 * @param string    $section billing | shipping | order | '' (all).
	 * @return array key => [label, display]
	 */
	public function order_values( $order, string $where, string $section = '' ): array {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_meta' ) ) {
			return array();
		}
		$snap = $order->get_meta( self::META_SNAP );
		if ( ! is_array( $snap ) ) {
			return array();
		}
		$out = array();
		foreach ( $snap as $key => $row ) {
			if ( ! is_array( $row ) || empty( $row[ $where ] ) || ( $section && ( $row['section'] ?? '' ) !== $section ) ) {
				continue;
			}
			$display = (string) ( $row['display'] ?? $row['value'] ?? '' );
			if ( 'date' === ( $row['type'] ?? '' ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $display ) ) {
				$display = date_i18n( get_option( 'date_format' ), strtotime( $display ) );
			}
			$out[ $key ] = array(
				'label' => (string) ( $row['label'] ?? $key ),
				'value' => $display,
			);
		}
		/**
		 * Filter custom field values displayed for an order.
		 *
		 * @param array     $out   key => [label, value].
		 * @param \WC_Order $order Order.
		 * @param string    $where show_admin | show_email | show_thankyou.
		 */
		return (array) apply_filters( 'pagapress_fields_display_values', $out, $order, $where );
	}

	public function render_admin_billing( $order ): void {
		$this->render_admin_list( $order, 'billing' );
	}

	public function render_admin_shipping( $order ): void {
		$this->render_admin_list( $order, 'shipping' );
	}

	public function render_admin_order( $order ): void {
		$values = $this->order_values( $order, 'show_admin', 'order' );
		if ( ! $values ) {
			return;
		}
		echo '<div class="form-field form-field-wide pagapress-order-fields"><h3>' . esc_html__( 'Additional checkout fields', 'paga' ) . '</h3>';
		$this->print_dl( $values );
		echo '</div>';
	}

	private function render_admin_list( $order, string $section ): void {
		$values = $this->order_values( $order, 'show_admin', $section );
		if ( $values ) {
			echo '<div class="pagapress-order-fields">';
			$this->print_dl( $values );
			echo '</div>';
		}
	}

	private function print_dl( array $values ): void {
		foreach ( $values as $row ) {
			echo '<p><strong>' . esc_html( $row['label'] ) . ':</strong> ' . esc_html( $row['value'] ) . '</p>';
		}
	}

	/** Thank-you + My Account order view. */
	public function render_thankyou( $order ): void {
		if ( ! $this->opt( 'show_thankyou' ) ) {
			return;
		}
		$values = $this->order_values( $order, 'show_thankyou' );
		if ( $values ) {
			Templates::render(
				'fields/order-fields',
				array(
					'values' => $values,
					'order'  => $order,
				)
			);
		}
	}

	/**
	 * @param array     $fields        Email meta fields.
	 * @param bool      $sent_to_admin Admin email.
	 * @param \WC_Order $order         Order.
	 */
	public function email_fields( $fields, $sent_to_admin = false, $order = null ) {
		if ( ! $this->opt( 'show_email' ) || ! is_array( $fields ) ) {
			return $fields;
		}
		foreach ( $this->order_values( $order, 'show_email' ) as $key => $row ) {
			$fields[ 'pagapress_' . $key ] = $row;
		}
		return $fields;
	}

	/* ------------------------------------------------------------------
	 * Front assets (classic checkout only)
	 * ---------------------------------------------------------------- */

	private function conditional_map(): array {
		$map = array();
		foreach ( FieldConfig::index( $this->config() ) as $key => $e ) {
			if ( ! empty( $e['conditions'] ) && empty( $e['hidden'] ) ) {
				$map[ $key ] = $e['conditions'];
			}
		}
		return $map;
	}

	public function enqueue(): void {
		if ( 'checkout' !== Context::page_type() || Context::is_block_checkout() ) {
			return;
		}
		$map = $this->conditional_map();
		if ( ! $map ) {
			return;
		}
		Assets::style( 'pagapress-fields', 'css/fields/fields.css' );
		Assets::script( 'pagapress-fields', 'js/fields/fields.js', array( 'jquery' ) );
		Assets::add_front_data(
			self::ID,
			array(
				'conditions' => $map,
				'facts'      => $this->cart_facts(),
			)
		);
	}

	private function facts_html(): string {
		return '<div class="pagapress-fields-facts" hidden data-facts="' . esc_attr( (string) wp_json_encode( $this->cart_facts() ) ) . '"></div>';
	}

	public function print_facts(): void {
		if ( $this->conditional_map() ) {
			echo $this->facts_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in facts_html().
		}
	}

	/**
	 * Keep cart facts fresh after update_order_review (cart changes on the checkout page).
	 *
	 * @param array $fragments Fragments.
	 */
	public function facts_fragment( $fragments ) {
		if ( is_array( $fragments ) && $this->conditional_map() ) {
			$fragments['.pagapress-fields-facts'] = $this->facts_html();
		}
		return $fragments;
	}

	/* ------------------------------------------------------------------
	 * Checkout block: Woo additional checkout fields API (feature-detected)
	 * ---------------------------------------------------------------- */

	public function register_block_fields(): void {
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}
		$has_date = class_exists( '\Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFieldTypes\DateFieldType' );
		$entries  = $this->custom_entries();
		// WooCommerce shows fields of a location in the order they are registered: follow the editor's order.
		uasort(
			$entries,
			static function ( $a, $b ) {
				return (int) ( $a['priority'] ?? 0 ) <=> (int) ( $b['priority'] ?? 0 );
			}
		);
		$ctx = $this->block_schema_context();
		foreach ( $entries as $key => $e ) {
			if ( isset( $e['block'] ) && ! $e['block'] ) {
				continue;
			}
			$type  = $e['type'] ?? 'text';
			$btype = 'text';
			if ( in_array( $type, array( 'select', 'radio' ), true ) ) {
				$btype = 'select';
			} elseif ( 'checkbox' === $type ) {
				$btype = 'checkbox';
			} elseif ( 'date' === $type && $has_date ) {
				$btype = 'date';
			}
			$location = array(
				'billing'  => 'contact',
				'shipping' => 'address',
				'order'    => 'order',
			)[ $e['section'] ];

			$args = array(
				'id'       => self::BLOCK_NS . '/' . $key,
				'label'    => (string) ( $e['label'] ?? $key ),
				'location' => $location,
				'type'     => $btype,
				// An express button cannot fill fields in: the answer is asked for after payment.
				'required' => ! empty( $e['required'] ) && empty( $e['conditions'] ) && ! $this->express_collect(),
			);
			// Display rules: WooCommerce hides the field, and requires it only while shown, from a schema it checks
			// in the browser and on the server. Rules it cannot express leave the field visible and optional.
			$rules = ! empty( $e['conditions'] ) && $ctx ? BlockSchema::options( $e['conditions'], ! empty( $e['required'] ), $ctx ) : null;
			if ( $rules ) {
				$args['hidden'] = $rules['hidden'];
				if ( ! $this->express_collect() ) {
					$args['required'] = $rules['required'];
				}
			}
			if ( 'select' === $btype ) {
				$args['options'] = array_values( (array) ( $e['options'] ?? array() ) );
				if ( ! $args['options'] ) {
					continue;
				}
				if ( '' !== (string) ( $e['placeholder'] ?? '' ) ) {
					$args['placeholder'] = (string) $e['placeholder'];
				}
			}
			if ( 'text' === $btype ) {
				$attrs = array();
				if ( 'email' === $type ) {
					$attrs['autocomplete'] = 'email';
				} elseif ( 'tel' === $type ) {
					$attrs['autocomplete'] = 'tel';
					$attrs['pattern']      = '[0-9+()\-\s\.\/#]*';
				} elseif ( 'number' === $type ) {
					$attrs['pattern'] = '-?[0-9]*[.,]?[0-9]*';
				}
				if ( $attrs ) {
					$args['attributes'] = $attrs;
				}
				if ( in_array( $type, array( 'email', 'number', 'tel' ), true ) ) {
					$args['validate_callback'] = static function ( $value ) use ( $type, $e ) {
						if ( '' === (string) $value ) {
							return true;
						}
						$ok = 'email' === $type ? is_email( $value ) : ( 'number' === $type ? is_numeric( str_replace( ',', '.', (string) $value ) ) : (bool) preg_match( '/^[0-9+()\-\s\.\/#]+$/', (string) $value ) );
						/* translators: %s: field label. */
						return $ok ? true : new \WP_Error( 'pagapress_invalid_' . $type, sprintf( __( '%s is not valid.', 'paga' ), $e['label'] ?? '' ) );
					};
				}
			}
			/**
			 * Filter the args passed to woocommerce_register_additional_checkout_field().
			 *
			 * @param array $args  Block field args.
			 * @param array $entry PagaPress field entry.
			 */
			$args = (array) apply_filters( 'pagapress_fields_block_field_args', $args, $e );
			if ( isset( $e['default'] ) && '' !== (string) $e['default'] && isset( $args['id'] ) ) {
				$default = 'checkbox' === $btype ? in_array( strtolower( (string) $e['default'] ), array( '1', 'yes', 'on', 'true' ), true ) : (string) $e['default'];
				add_filter(
					'woocommerce_get_default_value_for_' . $args['id'],
					static function ( $value ) use ( $default ) {
						return null === $value || '' === $value ? $default : $value;
					}
				);
			}
			try {
				woocommerce_register_additional_checkout_field( $args );
			} catch ( \Throwable $ex ) {
				if ( function_exists( 'wc_get_logger' ) ) {
					wc_get_logger()->warning( 'Paga: could not register block field ' . $key . ': ' . $ex->getMessage(), array( 'source' => 'pagapress' ) );
				}
			}
		}
	}

	/**
	 * What the rule translator needs, or an empty array when this WooCommerce cannot take rule schemas
	 * (conditional `hidden` / `required` arrived in WooCommerce 9.9).
	 */
	private function block_schema_context(): array {
		if ( ! defined( 'WC_VERSION' ) || version_compare( WC_VERSION, '9.9', '<' ) ) {
			return array();
		}
		return BlockSchema::context( $this->custom_entries(), function_exists( 'wc_get_price_decimals' ) ? (int) wc_get_price_decimals() : 2, self::BLOCK_NS );
	}

	/** Labels of custom fields whose display rules do not run on the Checkout block. */
	public function block_unsupported_rules(): array {
		$ctx     = $this->block_schema_context();
		$entries = array_filter(
			$this->custom_entries(),
			static function ( $e ) {
				return ! isset( $e['block'] ) || $e['block'];
			}
		);
		if ( ! $ctx ) {
			// Old WooCommerce: no rule runs on the block.
			$out = array();
			foreach ( $entries as $key => $e ) {
				if ( ! empty( $e['conditions'] ) ) {
					$out[] = '' !== (string) ( $e['label'] ?? '' ) ? (string) $e['label'] : (string) $key;
				}
			}
			return $out;
		}
		return BlockSchema::unsupported( $entries, $ctx );
	}

	/* ------------------------------------------------------------------
	 * Admin editor
	 * ---------------------------------------------------------------- */

	/** Fields as Woo + other plugins define them (without our changes), per section. */
	public function base_fields(): array {
		$out = array(
			'billing'  => array(),
			'shipping' => array(),
			'order'    => array(),
		);
		if ( ! function_exists( 'WC' ) || ! WC()->countries ) {
			return $out;
		}
		$this->raw = true;
		try {
			// WooCommerce keeps the first country settings it builds, which may already carry our labels. With those as the
			// "original", a changed label looks unchanged and is dropped by the next save. A new object builds them again.
			$countries = new \WC_Countries();
			$country   = $countries->get_base_country();
			$all     = array(
				'billing'  => $countries->get_address_fields( $country, 'billing_' ),
				'shipping' => $countries->get_address_fields( $country, 'shipping_' ),
				'account'  => array(),
				'order'    => array(
					'order_comments' => array(
						'type'        => 'textarea',
						'class'       => array( 'notes' ),
						'label'       => __( 'Order notes', 'paga' ),
						'placeholder' => esc_attr__( 'Notes about your order, e.g. special notes for delivery.', 'paga' ),
						'priority'    => 10,
					),
				),
			);
			$all = apply_filters( 'woocommerce_checkout_fields', $all ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook, applied for compatibility.
		} catch ( \Throwable $e ) {
			$all = isset( $all ) && is_array( $all ) ? $all : array();
		}
		$this->raw = false;

		$core = array( 'first_name', 'last_name', 'company', 'country', 'address_1', 'address_2', 'city', 'state', 'postcode', 'phone', 'email' );
		foreach ( FieldConfig::SECTIONS as $section ) {
			$fields = isset( $all[ $section ] ) && is_array( $all[ $section ] ) ? $all[ $section ] : array();
			foreach ( FieldConfig::sorted_keys( $fields ) as $key ) {
				$f = $fields[ $key ];
				if ( ! is_array( $f ) || ! empty( $f['pagapress_custom'] ) ) {
					continue;
				}
				$classes = (array) ( $f['class'] ?? array() );
				$base    = 'order' === $section ? $key : substr( $key, strlen( $section ) + 1 );
				$out[ $section ][] = array(
					'key'         => $key,
					'label'       => wp_strip_all_tags( (string) ( $f['label'] ?? '' ) ),
					'placeholder' => (string) ( $f['placeholder'] ?? '' ),
					'required'    => ! empty( $f['required'] ),
					'width'       => array_intersect( $classes, array( 'form-row-first', 'form-row-last' ) ) ? 'half' : 'full',
					'type'        => (string) ( $f['type'] ?? 'text' ),
					'priority'    => (int) ( $f['priority'] ?? 0 ),
					'source'      => ( 'order_comments' === $key || in_array( $base, $core, true ) ) ? 'core' : 'plugin',
					'protected'   => in_array( $key, FieldConfig::PROTECTED_KEYS, true ),
				);
			}
		}
		return $out;
	}

	public function admin_enqueue( string $hook ): void {
		if ( false === strpos( $hook, 'pagapress-fields' ) ) {
			return;
		}
		wp_enqueue_style( 'pagapress-fields-admin', PAGAPRESS_URL . 'assets/css/fields/admin.css', array(), Assets::version( 'css/fields/admin.css' ) );
		wp_enqueue_script( 'pagapress-fields-admin', PAGAPRESS_URL . 'assets/js/fields/admin.js', array(), Assets::version( 'js/fields/admin.js' ), true );
		$countries = function_exists( 'WC' ) && WC()->countries ? WC()->countries->get_allowed_countries() : array();
		wp_localize_script(
			'pagapress-fields-admin',
			'pagapressFieldsAdmin',
			array(
				'base'      => $this->base_fields(),
				'config'    => $this->config(),
				'types'     => FieldConfig::TYPES,
				'prefixes'  => array(
					'billing'  => FieldConfig::prefix( 'billing' ),
					'shipping' => FieldConfig::prefix( 'shipping' ),
					'order'    => FieldConfig::prefix( 'order' ),
				),
				'countries' => $countries,
				'blockApi'  => function_exists( 'woocommerce_register_additional_checkout_field' ),
				'i18n'      => array(
					'billing'        => __( 'Billing', 'paga' ),
					'shipping'       => __( 'Shipping', 'paga' ),
					'order'          => __( 'Additional / order', 'paga' ),
					'label'          => __( 'Label', 'paga' ),
					'placeholder'    => __( 'Placeholder', 'paga' ),
					'required'       => __( 'Required', 'paga' ),
					'width'          => __( 'Width', 'paga' ),
					'full'           => __( 'Full', 'paga' ),
					'half'           => __( 'Half', 'paga' ),
					'hide'           => __( 'Hide', 'paga' ),
					'type'           => __( 'Type', 'paga' ),
					'options'        => __( 'Options (one per line, value|Label)', 'paga' ),
					'default'        => __( 'Default value', 'paga' ),
					'moveUp'         => __( 'Move up', 'paga' ),
					'moveDown'       => __( 'Move down', 'paga' ),
					'drag'           => __( 'Drag to reorder', 'paga' ),
					'settings'       => __( 'Settings', 'paga' ),
					'remove'         => __( 'Delete field', 'paga' ),
					'confirmRemove'  => __( 'Delete this custom field? Values already saved on orders are kept.', 'paga' ),
					'addField'       => __( 'Add custom field', 'paga' ),
					'newLabel'       => __( 'New field label', 'paga' ),
					'add'            => __( 'Add field', 'paga' ),
					/* translators: 1: field label, 2: position, 3: total. */
					'moved'          => __( '%1$s moved to position %2$s of %3$s', 'paga' ),
					/* translators: %s: field label. */
					'added'          => __( '%s added at the end of the list.', 'paga' ),
					'conditions'     => __( 'Conditional display', 'paga' ),
					'alwaysShown'    => __( 'This field is always shown.', 'paga' ),
					'condHelp'       => __( 'Show this field only when the rules match. Hidden fields are never required.', 'paga' ),
					'matchAll'       => __( 'All rules match', 'paga' ),
					'matchAny'       => __( 'Any rule matches', 'paga' ),
					'addRule'        => __( 'Add rule', 'paga' ),
					'removeRule'     => __( 'Remove rule', 'paga' ),
					'ruleType'       => __( 'Rule type', 'paga' ),
					'ruleField'      => __( 'Field', 'paga' ),
					'ruleOperator'   => __( 'Operator', 'paga' ),
					'ruleValue'      => __( 'Value', 'paga' ),
					'tField'         => __( 'Another field', 'paga' ),
					'tCountry'       => __( 'Country', 'paga' ),
					'tProduct'       => __( 'Cart contains product', 'paga' ),
					'tCategory'      => __( 'Cart contains category', 'paga' ),
					'tSubtotal'      => __( 'Cart subtotal', 'paga' ),
					'equals'         => __( 'equals', 'paga' ),
					'not_equals'     => __( 'does not equal', 'paga' ),
					'empty'          => __( 'is empty', 'paga' ),
					'not_empty'      => __( 'is not empty', 'paga' ),
					'in'             => __( 'is one of', 'paga' ),
					'not_in'         => __( 'is not one of', 'paga' ),
					'contains'       => __( 'contains', 'paga' ),
					'not_contains'   => __( 'does not contain', 'paga' ),
					'gte'            => __( 'is at least', 'paga' ),
					'lt'             => __( 'is less than', 'paga' ),
					'countryHint'    => __( 'Country codes, comma separated (e.g. DE, AT)', 'paga' ),
					'idsHint'        => __( 'IDs, comma separated', 'paga' ),
					'showAdmin'      => __( 'Show on admin order screen', 'paga' ),
					'showEmail'      => __( 'Show in emails', 'paga' ),
					'showThankyou'   => __( 'Show on thank-you page', 'paga' ),
					'blockField'     => __( 'Also add to the Checkout block', 'paga' ),
					'core'           => __( 'WooCommerce', 'paga' ),
					'plugin'         => __( 'Other plugin', 'paga' ),
					'custom'         => __( 'Custom', 'paga' ),
					'protected'      => __( 'Required by WooCommerce, cannot be hidden', 'paga' ),
					'hiddenBadge'    => __( 'hidden', 'paga' ),
					'conditionalBadge' => __( 'conditional', 'paga' ),
					'fieldsList'     => __( 'Fields', 'paga' ),
				),
			)
		);
	}

	public function render_admin_page(): void {
		if ( ! current_user_can( Admin::CAP ) ) {
			return;
		}
		Templates::render(
			'fields/admin-page',
			array(
				'saved'   => isset( $_GET['saved'] ), // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				'block_unsupported' => $this->block_unsupported_rules(),
				'express' => array(
					'labels' => Express::required_labels( $this->custom_entries() ),
					'mode'   => (string) $this->opt( 'express_mode', Express::MODE_COLLECT ),
				),
			)
		);
	}

	public function handle_save(): void {
		if ( ! current_user_can( Admin::CAP ) ) {
			wp_die( esc_html__( 'Not allowed.', 'paga' ) );
		}
		check_admin_referer( 'pagapress_save_fields' );
		if ( ! empty( $_POST['pagapress_fields_reset'] ) ) {
			delete_option( self::OPTION );
			do_action( 'pagapress_fields_saved', array() );
		} else {
			$json    = isset( $_POST['pagapress_fields_json'] ) ? wp_unslash( $_POST['pagapress_fields_json'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON, sanitized by FieldConfig::sanitize().
			$decoded = json_decode( (string) $json, true );
			if ( is_array( $decoded ) ) {
				$this->save_config( $decoded );
			}
		}
		wp_safe_redirect( add_query_arg( array( 'page' => 'pagapress-fields', 'saved' => 1 ), admin_url( 'admin.php' ) ) );
		exit;
	}
}
