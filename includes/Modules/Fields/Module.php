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
use PagaPress\Admin\Fields as AdminFields;
use PagaPress\Assets;
use PagaPress\Context;
use PagaPress\Modules\AbstractModule;
use PagaPress\Multilingual;
use PagaPress\Templates;

defined( 'ABSPATH' ) || exit;

class Module extends AbstractModule {

	const ID         = 'fields';
	const OPTION     = 'pagapress_fields_config';
	const META_SNAP  = '_pagapress_fields';
	const BLOCK_NS   = 'pagapress';

	/** @var array|null */
	private $config = null;

	/** @var array<string,array> Language => configuration with the texts in that language. */
	private $spoken = array();

	/** @var bool Skip our filters while collecting the raw field list in admin. */
	private $raw = false;

	/** @var array Locale overrides, per address form being edited and language. */
	private $overrides = array();

	/** @var array{id:int,values:array} Saved address of the buyer of a block order with nothing to ship. */
	private $kept = array(
		'id'     => 0,
		'values' => array(),
	);

	/** @var string[] Keys hidden by conditions in the current checkout request. */
	private $hidden_now = array();

	public function id(): string {
		return self::ID;
	}

	public function title(): string {
		return __( 'Checkout fields', 'paga' );
	}

	public function description(): string {
		return __( 'Rename, reorder, hide and add checkout fields, and show some only when needed. Fields from other plugins stay unless you hide them.', 'paga' );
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
			'digital_minimal' => false,
		);
	}

	public function fields(): array {
		return array(
			array( 'type' => 'heading', 'label' => __( 'At checkout', 'paga' ) ),
			array( 'key' => 'digital_minimal', 'type' => 'checkbox', 'label' => __( 'Ask for less when nothing needs shipping', 'paga' ), 'help' => $this->digital_help() ),

			array( 'type' => 'heading', 'label' => __( 'Answers to your own fields', 'paga' ) ),
			array( 'key' => 'show_admin', 'type' => 'checkbox', 'label' => __( 'Show them on the order screen', 'paga' ), 'classic' => true ),
			array( 'key' => 'show_email', 'type' => 'checkbox', 'label' => __( 'Show them in order emails', 'paga' ), 'classic' => true ),
			array( 'key' => 'show_thankyou', 'type' => 'checkbox', 'label' => __( 'Show them on the thank-you and order pages', 'paga' ), 'classic' => true ),

			array( 'type' => 'heading', 'label' => __( 'More', 'paga' ), 'fold' => true ),
			array( 'key' => 'apply_account', 'type' => 'checkbox', 'label' => __( 'Use your billing and shipping changes on My Account too', 'paga' ) ),
			array( 'key' => 'block_register', 'type' => 'checkbox', 'label' => __( 'Add your own fields to the Checkout block', 'paga' ), 'help' => __( 'Needs WooCommerce 8.9 or newer. There WooCommerce itself saves and shows the answers.', 'paga' ) ),
			array(
				'key'     => 'express_mode',
				'type'    => 'select',
				'label'   => __( 'Required fields and Apple Pay or Google Pay', 'paga' ),
				'options' => array(
					Express::MODE_COLLECT => __( 'Take the order, ask for the answers after payment', 'paga' ),
					Express::MODE_STRICT  => __( 'Keep them required (the payment fails when they are empty)', 'paga' ),
				),
				'help'    => __( 'These buttons cannot show your own fields (Stripe and WooPayments).', 'paga' ),
			),
		);
	}

	/** WooCommerce 8's Checkout block draws the phone by itself, outside the settings this switch changes. */
	private function digital_help(): string {
		$help = __( 'Downloads and services: name, email and country only. Postcode and state stay when your tax rates need them.', 'paga' );
		if ( defined( 'WC_VERSION' ) && version_compare( WC_VERSION, '9.0', '<' ) && Context::is_block_checkout() ) {
			$help .= ' ' . __( 'With your version of WooCommerce, the Checkout block may still show the phone.', 'paga' );
		}
		return $help;
	}

	public function status(): array {
		$changed = count( FieldConfig::index( $this->config() ) );
		$editor  = admin_url( 'admin.php?page=pagapress-fields' );
		if ( $changed ) {
			return array( array( 'on', __( 'Checkout follows what you saved in the field editor.', 'paga' ), $editor, __( 'Open the field editor', 'paga' ) ) );
		}
		return array( array( 'off', __( 'Checkout shows WooCommerce\'s own fields. Add, rename or hide them in the field editor.', 'paga' ), $editor, __( 'Open the field editor', 'paga' ), __( 'No changes yet', 'paga' ) ) );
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
		$this->spoken    = array();
		$this->overrides = array();
		/**
		 * Fired after the field editor configuration was saved.
		 *
		 * @param array $clean Sanitized config.
		 */
		do_action( 'pagapress_fields_saved', $clean );
	}

	/** The configuration as shoppers read it: names, hints and choices in the language of the page. */
	private function shopper_config(): array {
		$language = Multilingual::language();
		if ( '' === $language ) {
			return $this->config();
		}
		if ( ! isset( $this->spoken[ $language ] ) ) {
			$config = $this->config();
			foreach ( FieldConfig::SECTIONS as $section ) {
				foreach ( $config[ $section ] as $i => $e ) {
					$config[ $section ][ $i ] = FieldConfig::translated( $e, array( Multilingual::class, 'translate' ) );
				}
			}
			$this->spoken[ $language ] = $config;
		}
		return $this->spoken[ $language ];
	}

	/** Names, hints and choices for WPML and Polylang. */
	public function translatable_texts( $texts ): array {
		$texts = (array) $texts;
		foreach ( FieldConfig::index( $this->config() ) as $e ) {
			$texts += FieldConfig::texts( $e );
		}
		return $texts;
	}

	/**
	 * Custom entries keyed by field key.
	 *
	 * @param bool $for_shopper In the language of the page; else in the owner's own words, as orders keep them.
	 */
	private function custom_entries( bool $for_shopper = false ): array {
		return array_filter(
			FieldConfig::index( $for_shopper ? $this->shopper_config() : $this->config() ),
			static function ( $e ) {
				return ! empty( $e['custom'] ) && empty( $e['hidden'] );
			}
		);
	}

	/* ------------------------------------------------------------------
	 * Boot
	 * ---------------------------------------------------------------- */

	public function boot_stats(): void {
		( new Privacy(
			function () {
				return array_filter(
					FieldConfig::index( $this->config() ),
					static function ( $e ) {
						return ! empty( $e['custom'] );
					}
				);
			}
		) )->hooks();
	}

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
		if ( $this->opt( 'digital_minimal' ) ) {
			$this->boot_digital();
		}

		add_action( 'woocommerce_order_details_after_customer_details', array( $this, 'render_thankyou' ) );
		add_action( 'woocommerce_thankyou', array( $this, 'render_confirmation' ), 20 );
		add_filter( 'woocommerce_email_order_meta_fields', array( $this, 'email_fields' ), 10, 3 );
		// The "PDF Invoices & Packing Slips" plugin, when it is there.
		add_action( 'wpo_wcpdf_after_order_data', array( $this, 'render_pdf' ), 20, 2 );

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
		add_filter( 'pagapress_translatable_texts', array( $this, 'translatable_texts' ) );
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
		$config = $this->shopper_config();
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
		$entries = $this->shopper_config()[ $section ] ?? array();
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
		if ( $this->block_request() ) {
			// The block falls back to its own labels for a country without settings, so give every country one.
			foreach ( $this->sold_to() as $code ) {
				$locale[ $code ] = $locale[ $code ] ?? array();
			}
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
	 * Unprefixed address keys => label/required overrides. On a My Account address form only that form's section counts. The
	 * Checkout block has one set for both addresses: billing wins. WooCommerce's script on the classic checkout has one set too:
	 * there only what both addresses share goes in, and fields.js puts each address's own settings back (own_settings()).
	 */
	private function locale_overrides(): array {
		$form = $this->address_form();
		$both = '' === $form && ! $this->block_request();
		$at   = $form . '|' . ( $both ? 'both|' : '' ) . Multilingual::language();
		if ( isset( $this->overrides[ $at ] ) ) {
			return $this->overrides[ $at ];
		}
		if ( $both ) {
			$all   = array( $this->section_overrides( 'billing' ), $this->section_overrides( 'shipping' ) );
			$cache = array();
			foreach ( array_intersect_key( $all[0], $all[1] ) as $base => $args ) {
				$cache[ $base ] = array_uintersect_assoc(
					$args,
					$all[1][ $base ],
					static function ( $a, $b ) {
						return $a === $b ? 0 : 1;
					}
				);
			}
			$cache = array_filter( $cache );
		} else {
			$cache = array();
			foreach ( '' !== $form ? array( $form ) : array( 'shipping', 'billing' ) as $section ) {
				$cache = array_merge( $cache, $this->section_overrides( $section, $form ) );
			}
		}
		$this->overrides[ $at ] = $cache;
		return $cache;
	}

	/** What the classic checkout has to set itself after a change of country: field name => label, required, placeholder. */
	private function own_settings(): array {
		$out = array();
		$all = array( 'billing' => $this->section_overrides( 'billing' ), 'shipping' => $this->section_overrides( 'shipping' ) );
		foreach ( $all as $section => $fields ) {
			foreach ( $fields as $base => $args ) {
				if ( $args !== ( $all[ 'billing' === $section ? 'shipping' : 'billing' ][ $base ] ?? null ) ) {
					$out[ $section . '_' . $base ] = $args;
				}
			}
		}
		return $out;
	}

	/**
	 * Unprefixed address keys of one section => label/required/placeholder.
	 *
	 * @param string $section billing | shipping.
	 * @param string $form    The My Account form it is for, else ''.
	 */
	private function section_overrides( string $section, string $form = '' ): array {
		$keys   = array( 'address_1', 'address_2', 'city', 'state', 'postcode', 'company', 'country' );
		$cache  = array();
		$config = $this->shopper_config();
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
		foreach ( $this->custom_entries( true ) as $key => $e ) {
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
			$value = array_key_exists( $key, $data ) ? $this->sanitize_value( $e, $data[ $key ] ) : '';
			if ( '' === $value ) {
				$order->delete_meta_data( '_' . $key ); // After a failed payment the same order is used again.
				continue;
			}
			$order->update_meta_data( '_' . $key, $value );
			$snapshot[ $key ] = $this->snapshot_row( $e, $value );
		}
		if ( $snapshot ) {
			$order->update_meta_data( self::META_SNAP, $snapshot );
		} else {
			$order->delete_meta_data( self::META_SNAP );
		}
		$order->delete_meta_data( Express::META_TYPE );
		$order->delete_meta_data( Express::META_MISSING );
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
		} else {
			$order->delete_meta_data( Express::META_MISSING );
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
		foreach ( array_intersect_key( $this->custom_entries( true ), $todo ) as $key => $e ) {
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
				return is_numeric( $value ) ? trim( (string) $value ) : ''; // As typed: a customer number can start with zeros.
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
	 * @param bool|null $for_shopper In the language of the page, else in the owner's own words. By default everywhere but
	 *                               on the order screen.
	 * @return array key => [label, display]
	 */
	public function order_values( $order, string $where, string $section = '', ?bool $for_shopper = null ): array {
		$for_shopper = $for_shopper ?? 'show_admin' !== $where;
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
			$label = (string) ( $row['label'] ?? $key );
			if ( 'checkbox' === ( $row['type'] ?? '' ) ) {
				$display = FieldConfig::display_value( $row, $row['value'] ?? '', __( 'Yes', 'paga' ), __( 'No', 'paga' ) );
			}
			if ( $for_shopper ) {
				$label = Multilingual::translate( FieldConfig::text_name( (string) $key, 'label' ), $label );
				if ( in_array( $row['type'] ?? '', array( 'select', 'radio' ), true ) ) {
					$display = Multilingual::translate( FieldConfig::text_name( (string) $key, 'choice', (string) ( $row['value'] ?? '' ) ), $display );
				}
			}
			$out[ $key ] = array(
				'label' => $label,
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
	 * Order confirmation of a block theme: it shows the order table, but leaves out the customer details
	 * where the answers come.
	 *
	 * @param int $order_id Order id.
	 */
	public function render_confirmation( $order_id ): void {
		$order = did_action( 'woocommerce_order_details_after_customer_details' ) ? null : wc_get_order( (int) $order_id );
		if ( $order instanceof \WC_Order ) {
			$this->render_thankyou( $order );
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
		foreach ( $this->order_values( $order, 'show_email', '', ! $sent_to_admin ) as $key => $row ) {
			$fields[ 'pagapress_' . $key ] = $row;
		}
		return $fields;
	}

	/**
	 * Invoice and packing slip: the same answers as in the order emails.
	 *
	 * @param string    $type  Document type.
	 * @param \WC_Order $order Order.
	 */
	public function render_pdf( $type, $order ): void {
		foreach ( $this->email_fields( array(), false, $order ) as $row ) {
			echo '<tr class="pagapress-field"><th>' . esc_html( $row['label'] ) . ':</th><td>' . nl2br( esc_html( $row['value'] ) ) . '</td></tr>';
		}
	}

	/* ------------------------------------------------------------------
	 * Less to fill in when nothing needs shipping
	 *
	 * Classic checkout: the address rows stay in the form, so the buyer's saved address is not wiped, but are hidden
	 * and left out of the order. Checkout block: the country settings it reads say "hidden, not required".
	 * ---------------------------------------------------------------- */

	private function boot_digital(): void {
		add_filter( 'woocommerce_checkout_fields', array( $this, 'digital_checkout_fields' ), 10000 );
		add_filter( 'woocommerce_checkout_posted_data', array( $this, 'digital_posted_data' ), 30 );
		add_filter( 'woocommerce_get_country_locale', array( $this, 'digital_locale' ), 10000 );
		add_action( 'woocommerce_checkout_before_customer_details', array( $this, 'print_digital_flag' ) );
		add_filter( 'woocommerce_update_order_review_fragments', array( $this, 'digital_fragment' ) );
		// WooCommerce builds the country settings once: build them again once the cart and the page are known.
		add_action( 'woocommerce_cart_loaded_from_session', array( $this, 'reset_locale' ) );
		add_action( 'wp', array( $this, 'reset_locale' ), 1 );
		add_action( 'woocommerce_store_api_checkout_update_customer_from_request', array( $this, 'keep_saved_address' ) );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'restore_saved_address' ), 20, 0 );
		// The Store API saves the account and can still refuse the order afterwards: put the address back then too.
		add_filter(
			'rest_request_after_callbacks',
			function ( $response ) {
				$this->restore_saved_address();
				return $response;
			}
		);
		if ( did_action( 'woocommerce_blocks_loaded' ) ) {
			$this->register_digital_data();
		} else {
			add_action( 'woocommerce_blocks_loaded', array( $this, 'register_digital_data' ) );
		}
	}

	/** Tells the Checkout block's page whether the cart still has nothing to ship. */
	public function register_digital_data(): void {
		if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
			return;
		}
		woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'        => 'cart',
				'namespace'       => 'pagapress-fields',
				'data_callback'   => static function () {
					return array( 'digital' => Digital::cart_is_digital() );
				},
				'schema_callback' => static function () {
					return array(
						'digital' => array(
							'type'     => 'boolean',
							'readonly' => true,
						),
					);
				},
			)
		);
	}

	public function reset_locale(): void {
		if ( function_exists( 'WC' ) && WC()->countries ) {
			WC()->countries->locale = array();
		}
	}

	/** Codes of the countries the shop sells or ships to. */
	private function sold_to(): array {
		if ( ! function_exists( 'WC' ) || ! WC()->countries ) {
			return array();
		}
		return array_map( 'strval', array_keys( array_merge( (array) WC()->countries->get_allowed_countries(), (array) WC()->countries->get_shipping_countries() ) ) );
	}

	/** The address fields left out for one country ('' = whatever the country). */
	private function digital_strip( string $country = '' ): array {
		return Digital::strip( Digital::required_by_owner( $this->config() ), Digital::shop_tax_needs( $country ), 'required' === get_option( 'woocommerce_checkout_company_field' ) );
	}

	public function digital_checkout_fields( $fields ) {
		if ( $this->raw || ! is_array( $fields ) ) {
			return $fields;
		}
		$digital = Digital::cart_is_digital();
		foreach ( $this->digital_strip() as $base ) {
			foreach ( array( 'billing', 'shipping' ) as $section ) {
				$key = $section . '_' . $base;
				if ( ! isset( $fields[ $section ][ $key ] ) ) {
					continue;
				}
				$class                              = (array) ( $fields[ $section ][ $key ]['class'] ?? array() );
				$class[]                            = 'pagapress-digital-row';
				$class                              = $digital ? array_merge( $class, array( 'pagapress-digital-hidden' ) ) : $class;
				$fields[ $section ][ $key ]['class'] = $class;
			}
		}
		return $fields;
	}

	/** Left out of the data altogether: WooCommerce then neither checks them nor saves them anywhere. */
	public function digital_posted_data( $data ) {
		if ( ! is_array( $data ) || ! Digital::cart_is_digital() ) {
			return $data;
		}
		foreach ( $this->digital_strip() as $base ) {
			unset( $data[ 'billing_' . $base ], $data[ 'shipping_' . $base ] );
		}
		return $data;
	}

	/** A request of the Checkout block: its page, or the Store API it talks to. The classic form is handled above. */
	private function block_request(): bool {
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return isset( $GLOBALS['wp']->query_vars['rest_route'] ) && false !== strpos( (string) $GLOBALS['wp']->query_vars['rest_route'], '/wc/store' );
		}
		return did_action( 'wp' ) && function_exists( 'is_checkout' ) && is_checkout() && ! is_wc_endpoint_url() && Context::is_block_checkout_request();
	}

	public function digital_locale( $locale ) {
		if ( $this->raw || ! is_array( $locale ) || ! $this->block_request() || ! Digital::cart_is_digital() ) {
			return $locale;
		}
		// Every country the shop sells to: countries without settings of their own would ask for everything.
		foreach ( $this->sold_to() as $code ) {
			foreach ( $this->digital_strip( $code ) as $base ) {
				$locale[ $code ][ $base ] = array_merge(
					(array) ( $locale[ $code ][ $base ] ?? array() ),
					array(
						'hidden'   => true,
						'required' => false,
					)
				);
			}
		}
		return $locale;
	}

	/**
	 * The Checkout block writes the order's address over the buyer's account. An order with nothing to ship has none:
	 * note what is saved now...
	 *
	 * @param \WC_Customer $customer Customer of the request.
	 */
	public function keep_saved_address( $customer ): void {
		$this->kept = array(
			'id'     => 0,
			'values' => array(),
		);
		if ( ! is_object( $customer ) || ! $customer->get_id() || ! Digital::cart_is_digital() ) {
			return;
		}
		$stored = new \WC_Customer( $customer->get_id() );
		foreach ( array( 'billing', 'shipping' ) as $section ) {
			foreach ( Digital::OPTIONAL as $base ) {
				$getter = 'get_' . $section . '_' . $base;
				$value  = is_callable( array( $stored, $getter ) ) ? (string) $stored->$getter( 'edit' ) : '';
				if ( '' !== $value ) {
					$this->kept['values'][ $section . '_' . $base ] = $value;
				}
			}
		}
		$this->kept['id'] = (int) $customer->get_id();
	}

	/** ...and put back what the order emptied. */
	public function restore_saved_address(): void {
		if ( ! $this->kept['id'] || ! $this->kept['values'] ) {
			return;
		}
		$customer = new \WC_Customer( $this->kept['id'] );
		$changed  = false;
		foreach ( $this->kept['values'] as $key => $value ) {
			if ( '' === (string) $customer->{'get_' . $key}( 'edit' ) ) {
				$customer->{'set_' . $key}( $value );
				$changed = true;
			}
		}
		if ( $changed ) {
			$customer->save();
		}
	}

	private function digital_flag_html(): string {
		return '<div class="pagapress-digital-flag" hidden data-digital="' . ( Digital::cart_is_digital() ? '1' : '0' ) . '"></div>';
	}

	public function print_digital_flag(): void {
		echo $this->digital_flag_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup with a 1 or 0.
	}

	public function digital_fragment( $fragments ) {
		if ( is_array( $fragments ) ) {
			$fragments['.pagapress-digital-flag'] = $this->digital_flag_html();
		}
		return $fragments;
	}

	/* ------------------------------------------------------------------
	 * Front assets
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
		if ( 'checkout' !== Context::page_type() ) {
			return;
		}
		$digital = (bool) $this->opt( 'digital_minimal' );
		if ( Context::is_block_checkout() ) {
			// Only a page built without the address needs watching.
			if ( $digital && Digital::cart_is_digital() ) {
				Assets::script( 'pagapress-fields', 'js/fields/fields.js', array( 'wp-data' ) );
				Assets::add_front_data( self::ID, array( 'blockDigital' => true ) );
			}
			return;
		}
		$map = $this->conditional_map();
		$own = $this->own_settings();
		if ( ! $map && ! $digital && ! $own ) {
			return;
		}
		Assets::style( 'pagapress-fields', 'css/fields/fields.css' );
		Assets::script( 'pagapress-fields', 'js/fields/fields.js', array( 'jquery' ) );
		Assets::add_front_data(
			self::ID,
			array(
				'conditions' => (object) $map,
				'own'        => (object) $own,
				'optional'   => __( '(optional)', 'paga' ),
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
		$entries  = $this->custom_entries( true );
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
		AdminFields::enqueue_pickers();
		wp_enqueue_script( 'pagapress-fields-admin', PAGAPRESS_URL . 'assets/js/fields/admin.js', array( 'jquery', 'wc-enhanced-select', 'pagapress-admin' ), Assets::version( 'js/fields/admin.js' ), true );
		$countries = function_exists( 'WC' ) && WC()->countries ? WC()->countries->get_allowed_countries() : array();
		$types     = array();
		foreach ( FieldConfig::type_labels( Context::is_block_checkout() ) as $type => $name ) {
			$types[] = array( $type, $name );
		}
		wp_localize_script(
			'pagapress-fields-admin',
			'pagapressFieldsAdmin',
			array(
				'base'      => $this->base_fields(),
				'config'    => $this->config(),
				'types'     => $types,
				'prefixes'  => array(
					'billing'  => FieldConfig::prefix( 'billing' ),
					'shipping' => FieldConfig::prefix( 'shipping' ),
					'order'    => FieldConfig::prefix( 'order' ),
				),
				'countries' => $countries,
				'blockApi'  => function_exists( 'woocommerce_register_additional_checkout_field' ),
				// The controls the shop's checkout ignores are marked in the editor.
				'classic'   => Context::is_block_checkout(),
				'blockOwn'  => function_exists( 'woocommerce_register_additional_checkout_field' ) && $this->opt( 'block_register' ),
				'names'     => $this->rule_names(),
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
					'searchProduct'  => __( 'Search for a product…', 'paga' ),
					'searchCategory' => __( 'Search for a category…', 'paga' ),
					'classicOnly'    => __( 'Classic checkout only', 'paga' ),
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

	/** Names of the products and categories the saved rules point at, for the search boxes: type => id => name. */
	private function rule_names(): array {
		$names = array(
			'cart_product'  => array(),
			'cart_category' => array(),
		);
		foreach ( FieldConfig::index( $this->config() ) as $entry ) {
			foreach ( (array) ( $entry['conditions']['rules'] ?? array() ) as $rule ) {
				$type = (string) ( $rule['type'] ?? '' );
				if ( ! isset( $names[ $type ] ) ) {
					continue;
				}
				foreach ( RuleEvaluator::to_list( $rule['value'] ?? array() ) as $id ) {
					$id   = (int) $id;
					$name = '';
					if ( 'cart_product' === $type ) {
						$product = function_exists( 'wc_get_product' ) ? wc_get_product( $id ) : null;
						$name    = $product ? $product->get_formatted_name() : '';
					} else {
						$term = get_term( $id, 'product_cat' );
						$name = $term instanceof \WP_Term ? $term->name : '';
					}
					/* translators: %d: number of something that no longer exists */
					$names[ $type ][ $id ] = '' !== $name ? html_entity_decode( wp_strip_all_tags( $name ), ENT_QUOTES, 'UTF-8' ) : sprintf( __( 'Deleted (#%d)', 'paga' ), $id );
				}
			}
		}
		return $names;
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
