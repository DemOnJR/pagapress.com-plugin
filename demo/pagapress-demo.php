<?php
/**
 * Plugin Name: PagaPress Demo
 * Description: Seeds and tidies the public WordPress Playground demo of PagaPress (demo.pagapress.com). Must-use plugin; not part of the PagaPress release.
 * Version:     1.0.0
 * Author:      PagaPress
 * License:     GPL-2.0-or-later
 *
 * Seeding: the Playground blueprint runs `pagapress_demo_seed()` once, after WooCommerce and PagaPress are active.
 * Runtime: a dismissible admin notice, a front-end corner badge, no outgoing HTTP/mail, fewer distracting menus.
 *
 * @package PagaPress\Demo
 */

defined( 'ABSPATH' ) || exit;

define( 'PAGAPRESS_DEMO_SEEDED_OPTION', 'pagapress_demo_seeded' );
define( 'PAGAPRESS_DEMO_SITE', 'https://pagapress.com' );

/* =========================================================================
 * Seeding
 * ====================================================================== */

/**
 * Set up the demo shop and turn every PagaPress feature on. Idempotent.
 *
 * @return bool True when the seed ran (or had already run).
 */
function pagapress_demo_seed() {
	if ( get_option( PAGAPRESS_DEMO_SEEDED_OPTION ) ) {
		return true;
	}
	if ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'WC' ) ) {
		return false;
	}

	// Act as the site admin: capabilities for WooCommerce/PagaPress code paths, and no kses on our own block markup.
	$admins = get_users(
		array(
			'role'   => 'administrator',
			'number' => 1,
			'fields' => 'ID',
		)
	);
	if ( $admins ) {
		wp_set_current_user( (int) $admins[0] );
	}
	if ( function_exists( 'kses_remove_filters' ) ) {
		kses_remove_filters();
	}

	pagapress_demo_seed_site();
	pagapress_demo_seed_woocommerce();
	$pages    = pagapress_demo_seed_pages();
	$products = pagapress_demo_seed_products();
	pagapress_demo_seed_shipping();
	pagapress_demo_seed_payments();

	if ( class_exists( 'PagaPress\\Settings' ) ) {
		pagapress_demo_seed_pagapress( $products );
	}

	pagapress_demo_seed_home( $pages );

	update_option( 'permalink_structure', '/%postname%/' );
	flush_rewrite_rules( false );

	update_option( PAGAPRESS_DEMO_SEEDED_OPTION, gmdate( 'c' ), false );
	return true;
}

/** WordPress basics. */
function pagapress_demo_seed_site() {
	update_option( 'blogname', 'Aurora Coffee Roasters' );
	update_option( 'blogdescription', 'Specialty coffee, roasted every week in Milan' );
	update_option( 'timezone_string', 'Europe/Rome' );
	update_option( 'date_format', 'j F Y' );
	update_option( 'time_format', 'H:i' );
	update_option( 'start_of_week', 1 );
	update_option( 'users_can_register', 0 );
	update_option( 'blog_public', 0 );

	// Remove the default "Hello world!" post and "Sample Page".
	$hello = get_page_by_path( 'hello-world', OBJECT, 'post' );
	if ( $hello ) {
		wp_delete_post( $hello->ID, true );
	}
	$sample = get_page_by_path( 'sample-page', OBJECT, 'page' );
	if ( $sample ) {
		wp_delete_post( $sample->ID, true );
	}
}

/** Store settings + silence WooCommerce onboarding, task lists, marketing and tracking. */
function pagapress_demo_seed_woocommerce() {
	$countries = pagapress_demo_countries();
	$options   = array(
		// Store.
		'woocommerce_store_address'            => 'Via Tortona 27',
		'woocommerce_store_address_2'          => '',
		'woocommerce_store_city'               => 'Milano',
		'woocommerce_store_postcode'           => '20144',
		'woocommerce_default_country'          => 'IT:MI',
		'woocommerce_allowed_countries'        => 'specific',
		'woocommerce_specific_allowed_countries' => $countries,
		'woocommerce_ship_to_countries'        => '',
		'woocommerce_default_customer_address' => 'base',
		'woocommerce_currency'                 => 'EUR',
		'woocommerce_currency_pos'             => 'right_space',
		'woocommerce_price_thousand_sep'       => '.',
		'woocommerce_price_decimal_sep'        => ',',
		'woocommerce_price_num_decimals'       => 2,
		'woocommerce_weight_unit'              => 'kg',
		'woocommerce_dimension_unit'           => 'cm',
		'woocommerce_calc_taxes'               => 'no',
		'woocommerce_enable_coupons'           => 'yes',
		'woocommerce_enable_guest_checkout'    => 'yes',
		'woocommerce_enable_checkout_login_reminder' => 'no',
		'woocommerce_enable_ajax_add_to_cart'  => 'yes',
		'woocommerce_cart_redirect_after_add'  => 'no',
		'woocommerce_manage_stock'             => 'no',
		'woocommerce_enable_reviews'           => 'no',
		'woocommerce_coming_soon'              => 'no',
		'woocommerce_store_pages_only'         => 'no',

		// Onboarding / setup wizard / task lists.
		'woocommerce_onboarding_profile'       => array(
			'skipped'   => true,
			'completed' => true,
		),
		'woocommerce_onboarding_opt_in'        => 'no',
		'woocommerce_task_list_hidden'         => 'yes',
		'woocommerce_extended_task_list_hidden' => 'yes',
		'woocommerce_task_list_complete'       => 'yes',
		'woocommerce_task_list_hidden_lists'   => array( 'setup', 'extended', 'setup_experiment_1', 'setup_experiment_2' ),
		'woocommerce_task_list_welcome_modal_dismissed' => 'yes',
		'woocommerce_task_list_prompt_shown'   => 1,
		'woocommerce_admin_customize_store_completed' => 'yes',
		'woocommerce_admin_created_default_shipping_zones' => 'yes',
		'woocommerce_admin_reviewed_default_shipping_zones' => 'yes',
		'woocommerce_admin_reviewed_store_location_settings' => 'yes',

		// Marketing, suggestions, tracking.
		'woocommerce_show_marketplace_suggestions' => 'no',
		'woocommerce_allow_tracking'           => 'no',
		'woocommerce_marketing_overview_welcome_hidden' => 'yes',
		'woocommerce_merchant_email_notifications' => 'no',
		'woocommerce_feature_remote_logging_enabled' => 'no',
	);
	foreach ( $options as $name => $value ) {
		update_option( $name, $value );
	}
	delete_transient( '_wc_activation_redirect' );
	if ( class_exists( 'WC_Admin_Notices' ) ) {
		WC_Admin_Notices::remove_all_notices();
	}
}

/** Countries the demo store sells to. */
function pagapress_demo_countries() {
	return array( 'IT', 'AT', 'BE', 'DE', 'ES', 'FR', 'NL', 'PT', 'RO' );
}

/**
 * WooCommerce pages. Cart and checkout use the classic shortcodes: the PagaPress multi-step layout, field editor and
 * delivery picker are classic-checkout features (the Checkout block only gets the skin, bumps and recovery).
 *
 * @return array{cart:int,checkout:int,shop:int}
 */
function pagapress_demo_seed_pages() {
	if ( class_exists( 'WC_Install' ) ) {
		WC_Install::create_pages();
	}
	$cart     = (int) wc_get_page_id( 'cart' );
	$checkout = (int) wc_get_page_id( 'checkout' );
	if ( $cart > 0 ) {
		wp_update_post(
			array(
				'ID'           => $cart,
				'post_content' => "<!-- wp:shortcode -->\n[woocommerce_cart]\n<!-- /wp:shortcode -->",
			)
		);
	}
	if ( $checkout > 0 ) {
		wp_update_post(
			array(
				'ID'           => $checkout,
				'post_content' => "<!-- wp:shortcode -->\n[woocommerce_checkout]\n<!-- /wp:shortcode -->",
			)
		);
	}
	return array(
		'cart'     => $cart,
		'checkout' => $checkout,
		'shop'     => (int) wc_get_page_id( 'shop' ),
	);
}

/**
 * Categories and products.
 *
 * @return array<string,int> product key => product id
 */
function pagapress_demo_seed_products() {
	$cats = array(
		'coffee' => pagapress_demo_term( 'Coffee', 'coffee', 'Small-batch roasts, rested and shipped within 48 hours of roasting.' ),
		'gear'   => pagapress_demo_term( 'Brewing gear', 'brewing-gear', 'Everything you need for a better cup at home.' ),
		'merch'  => pagapress_demo_term( 'Merch', 'merch', 'Things with our logo on them.' ),
	);

	$catalog = array(
		'espresso'  => array(
			'name'     => 'Aurora Espresso Blend',
			'sku'      => 'AUR-ESP',
			'cat'      => 'coffee',
			'short'    => 'Our house blend: dark chocolate, hazelnut and a long caramel finish. Built for espresso, lovely in a moka pot.',
			'desc'     => 'Brazil and Guatemala with a touch of washed Ethiopia, roasted medium-dark. Whole beans, roasted every Monday.',
			'colors'   => array( array( 92, 52, 30 ), array( 32, 18, 12 ) ),
			'variable' => array(
				'250 g' => '12.50',
				'500 g' => '22.00',
				'1 kg'  => '39.00',
			),
		),
		'ethiopia'  => array(
			'name'   => 'Ethiopia Yirgacheffe',
			'sku'    => 'AUR-ETH',
			'cat'    => 'coffee',
			'price'  => '14.90',
			'short'  => 'Washed single origin with jasmine, bergamot and lemon tea notes. Light roast for filter. 250 g.',
			'desc'   => 'Grown at 1,900-2,100 m by smallholders around Gedeb and processed at the Worka washing station.',
			'colors' => array( array( 196, 120, 64 ), array( 120, 58, 30 ) ),
		),
		'decaf'     => array(
			'name'   => 'Colombia Huila Decaf',
			'sku'    => 'AUR-DEC',
			'cat'    => 'coffee',
			'price'  => '13.50',
			'short'  => 'Sugarcane-process decaf that still tastes like coffee: red apple, panela and cocoa. 250 g.',
			'desc'   => 'Decaffeinated with ethyl acetate made from local sugarcane, which keeps the sweetness of the bean.',
			'colors' => array( array( 104, 120, 84 ), array( 44, 58, 38 ) ),
		),
		'brazil'    => array(
			'name'   => 'Brazil Cerrado',
			'sku'    => 'AUR-BRA',
			'cat'    => 'coffee',
			'price'  => '11.90',
			'short'  => 'Natural process, low acidity, roasted peanuts and milk chocolate. The everyday crowd pleaser. 250 g.',
			'desc'   => 'From the Cerrado Mineiro plateau. Great with milk and forgiving in any brewer.',
			'colors' => array( array( 170, 96, 48 ), array( 86, 40, 22 ) ),
		),
		'v60'       => array(
			'name'   => 'Ceramic V60 Dripper',
			'sku'    => 'GEAR-V60',
			'cat'    => 'gear',
			'price'  => '24.00',
			'short'  => 'The classic cone dripper in white porcelain. Holds heat well and brews one or two cups.',
			'desc'   => 'Size 02. Use with our paper filters.',
			'colors' => array( array( 214, 220, 226 ), array( 140, 152, 166 ) ),
		),
		'kettle'    => array(
			'name'   => 'Gooseneck Kettle',
			'sku'    => 'GEAR-KET',
			'cat'    => 'gear',
			'price'  => '59.00',
			'short'  => 'A 0.9 l stainless steel pour-over kettle with a precise gooseneck spout and built-in thermometer.',
			'desc'   => 'Works on gas, electric and induction hobs.',
			'colors' => array( array( 70, 84, 104 ), array( 24, 30, 42 ) ),
		),
		'filters'   => array(
			'name'   => 'Paper Filters (100)',
			'sku'    => 'GEAR-FIL',
			'cat'    => 'gear',
			'price'  => '5.90',
			'short'  => 'Unbleached size 02 paper filters. Rinse once and brew.',
			'desc'   => 'Pack of 100, fits most cone drippers.',
			'colors' => array( array( 232, 214, 180 ), array( 176, 150, 110 ) ),
		),
		'mug'       => array(
			'name'   => 'Aurora Enamel Mug',
			'sku'    => 'MERCH-MUG',
			'cat'    => 'merch',
			'price'  => '14.00',
			'short'  => 'A 350 ml enamel camping mug with our sunrise logo. Survives drops, dishwashers and road trips.',
			'desc'   => 'Steel with a cream enamel finish and a rolled rim.',
			'colors' => array( array( 222, 120, 92 ), array( 150, 52, 56 ) ),
		),
	);

	$ids   = array();
	$order = 0;
	foreach ( $catalog as $key => $p ) {
		++$order;
		$existing = wc_get_product_id_by_sku( $p['sku'] );
		if ( $existing ) {
			$ids[ $key ] = (int) $existing;
			continue;
		}
		$product = isset( $p['variable'] ) ? new WC_Product_Variable() : new WC_Product_Simple();
		$product->set_name( $p['name'] );
		$product->set_slug( sanitize_title( $p['name'] ) );
		$product->set_sku( $p['sku'] );
		$product->set_status( 'publish' );
		$product->set_catalog_visibility( 'visible' );
		$product->set_short_description( $p['short'] );
		$product->set_description( $p['desc'] );
		$product->set_menu_order( $order );
		$product->set_category_ids( array_filter( array( $cats[ $p['cat'] ] ) ) );
		$product->set_manage_stock( false );
		$product->set_stock_status( 'instock' );
		if ( isset( $p['price'] ) ) {
			$product->set_regular_price( $p['price'] );
		}
		if ( isset( $p['variable'] ) ) {
			$attribute = new WC_Product_Attribute();
			$attribute->set_id( 0 );
			$attribute->set_name( 'Size' );
			$attribute->set_options( array_keys( $p['variable'] ) );
			$attribute->set_position( 0 );
			$attribute->set_visible( true );
			$attribute->set_variation( true );
			$product->set_attributes( array( $attribute ) );
			$sizes = array_keys( $p['variable'] );
			$product->set_default_attributes( array( 'size' => $sizes[0] ) );
		}
		$image_id = pagapress_demo_make_image( $p['name'], 'Aurora Coffee Roasters', $p['colors'][0], $p['colors'][1], sanitize_title( $p['name'] ) );
		if ( $image_id ) {
			$product->set_image_id( $image_id );
		}
		$id = (int) $product->save();

		if ( isset( $p['variable'] ) ) {
			foreach ( $p['variable'] as $size => $price ) {
				$variation = new WC_Product_Variation();
				$variation->set_parent_id( $id );
				$variation->set_attributes( array( 'size' => $size ) );
				$variation->set_regular_price( $price );
				$variation->set_sku( $p['sku'] . '-' . strtoupper( sanitize_title( $size ) ) );
				$variation->set_manage_stock( false );
				$variation->set_stock_status( 'instock' );
				$variation->set_status( 'publish' );
				$variation->save();
			}
			WC_Product_Variable::sync( $id );
		}
		if ( $image_id ) {
			wp_update_post(
				array(
					'ID'          => $image_id,
					'post_parent' => $id,
				)
			);
		}
		$ids[ $key ] = $id;
	}

	// Cross-sells feed the side cart recommendations.
	$links = array(
		'espresso' => array( 'mug', 'brazil' ),
		'ethiopia' => array( 'v60', 'filters' ),
		'decaf'    => array( 'mug', 'espresso' ),
		'brazil'   => array( 'espresso', 'mug' ),
		'v60'      => array( 'filters', 'kettle', 'ethiopia' ),
		'kettle'   => array( 'v60', 'ethiopia' ),
		'filters'  => array( 'v60', 'ethiopia' ),
		'mug'      => array( 'espresso', 'brazil' ),
	);
	foreach ( $links as $key => $targets ) {
		$product = isset( $ids[ $key ] ) ? wc_get_product( $ids[ $key ] ) : null;
		if ( ! $product ) {
			continue;
		}
		$cross = array();
		foreach ( $targets as $t ) {
			if ( isset( $ids[ $t ] ) ) {
				$cross[] = $ids[ $t ];
			}
		}
		$product->set_cross_sell_ids( $cross );
		$product->save();
	}

	return $ids;
}

/**
 * Get or create a product category.
 *
 * @param string $name        Name.
 * @param string $slug        Slug.
 * @param string $description Description.
 * @return int Term id (0 on failure).
 */
function pagapress_demo_term( $name, $slug, $description ) {
	$term = get_term_by( 'slug', $slug, 'product_cat' );
	if ( $term ) {
		return (int) $term->term_id;
	}
	$res = wp_insert_term(
		$name,
		'product_cat',
		array(
			'slug'        => $slug,
			'description' => $description,
		)
	);
	return is_wp_error( $res ) ? 0 : (int) $res['term_id'];
}

/**
 * Draw an 800x800 JPEG product image with GD (gradient, a soft circle, the product name) and attach it.
 *
 * @param string $title    Product name.
 * @param string $subtitle Small caption.
 * @param int[]  $from     RGB top colour.
 * @param int[]  $to       RGB bottom colour.
 * @param string $slug     File name base.
 * @return int Attachment id, 0 when GD is missing or anything fails.
 */
function pagapress_demo_make_image( $title, $subtitle, array $from, array $to, $slug ) {
	if ( ! function_exists( 'imagecreatetruecolor' ) || ! function_exists( 'imagejpeg' ) || ! function_exists( 'imagecopyresampled' ) ) {
		return 0;
	}
	$size = 800;
	$im   = imagecreatetruecolor( $size, $size );
	if ( ! $im ) {
		return 0;
	}
	imagealphablending( $im, true );

	for ( $y = 0; $y < $size; $y++ ) {
		$t     = $y / ( $size - 1 );
		$color = imagecolorallocate(
			$im,
			(int) round( $from[0] + ( $to[0] - $from[0] ) * $t ),
			(int) round( $from[1] + ( $to[1] - $from[1] ) * $t ),
			(int) round( $from[2] + ( $to[2] - $from[2] ) * $t )
		);
		imageline( $im, 0, $y, $size - 1, $y, $color );
	}

	// Pick dark or light text from the average background brightness.
	$lum   = ( 0.299 * ( $from[0] + $to[0] ) + 0.587 * ( $from[1] + $to[1] ) + 0.114 * ( $from[2] + $to[2] ) ) / 2;
	$light = $lum < 150;
	$ink   = $light ? array( 255, 250, 240 ) : array( 34, 24, 18 );

	$halo = imagecolorallocatealpha( $im, $light ? 255 : 0, $light ? 255 : 0, $light ? 255 : 0, 105 );
	imagefilledellipse( $im, 400, 330, 420, 420, $halo );
	$ring = imagecolorallocatealpha( $im, $ink[0], $ink[1], $ink[2], 80 );
	imagesetthickness( $im, 6 );
	imageellipse( $im, 400, 330, 300, 300, $ring );

	// Monogram in the circle, name and caption below.
	pagapress_demo_draw_text( $im, strtoupper( substr( $title, 0, 1 ) ), 400, 330, 16, $ink );
	$lines = explode( "\n", wordwrap( $title, 16, "\n", true ) );
	$y     = 600 - ( count( $lines ) - 1 ) * 34;
	foreach ( $lines as $line ) {
		pagapress_demo_draw_text( $im, $line, 400, $y, 4, $ink );
		$y += 68;
	}
	pagapress_demo_draw_text( $im, strtoupper( $subtitle ), 400, 740, 2, $ink );

	ob_start();
	imagejpeg( $im, null, 88 );
	$data = ob_get_clean();
	imagedestroy( $im );
	if ( ! $data ) {
		return 0;
	}

	$upload = wp_upload_bits( $slug . '.jpg', null, $data );
	if ( ! empty( $upload['error'] ) || empty( $upload['file'] ) ) {
		return 0;
	}
	$attachment_id = wp_insert_attachment(
		array(
			'post_mime_type' => 'image/jpeg',
			'post_title'     => $title,
			'post_content'   => '',
			'post_status'    => 'inherit',
		),
		$upload['file']
	);
	if ( ! $attachment_id || is_wp_error( $attachment_id ) ) {
		return 0;
	}
	require_once ABSPATH . 'wp-admin/includes/image.php';
	$meta = wp_generate_attachment_metadata( $attachment_id, $upload['file'] );
	if ( is_array( $meta ) ) {
		wp_update_attachment_metadata( $attachment_id, $meta );
	}
	update_post_meta( $attachment_id, '_wp_attachment_image_alt', $title );
	return (int) $attachment_id;
}

/**
 * Draw centred text with GD's built-in font, scaled up (no TTF font is available in Playground).
 *
 * @param resource|\GdImage $im    Target image.
 * @param string            $text  ASCII text.
 * @param int               $cx    Centre x.
 * @param int               $cy    Centre y.
 * @param int               $scale Integer scale factor.
 * @param int[]             $rgb   Colour.
 */
function pagapress_demo_draw_text( $im, $text, $cx, $cy, $scale, array $rgb ) {
	$font = 5;
	$w    = imagefontwidth( $font ) * strlen( $text );
	$h    = imagefontheight( $font );
	if ( $w < 1 ) {
		return;
	}
	$scale = max( 1, min( (int) $scale, (int) floor( 740 / $w ) ) );
	$tmp   = imagecreatetruecolor( $w, $h );
	imagealphablending( $tmp, false );
	imagesavealpha( $tmp, true );
	imagefilledrectangle( $tmp, 0, 0, $w, $h, imagecolorallocatealpha( $tmp, 0, 0, 0, 127 ) );
	imagestring( $tmp, $font, 0, 0, $text, imagecolorallocate( $tmp, $rgb[0], $rgb[1], $rgb[2] ) );
	$dw = $w * $scale;
	$dh = $h * $scale;
	imagecopyresampled( $im, $tmp, (int) ( $cx - $dw / 2 ), (int) ( $cy - $dh / 2 ), 0, 0, $dw, $dh, $w, $h );
	imagedestroy( $tmp );
}

/** One shipping zone: flat rate, free shipping over 40 EUR and pickup at the roastery. */
function pagapress_demo_seed_shipping() {
	if ( ! class_exists( 'WC_Shipping_Zone' ) || ! class_exists( 'WC_Shipping_Zones' ) ) {
		return;
	}
	foreach ( WC_Shipping_Zones::get_zones() as $z ) {
		if ( isset( $z['zone_name'] ) && 'Italy & Europe' === $z['zone_name'] ) {
			return;
		}
	}
	$zone = new WC_Shipping_Zone();
	$zone->set_zone_name( 'Italy & Europe' );
	$zone->set_zone_order( 1 );
	foreach ( pagapress_demo_countries() as $country ) {
		$zone->add_location( $country, 'country' );
	}
	$zone->save();

	$methods = array(
		'flat_rate'     => array(
			'title'      => 'Standard delivery',
			'tax_status' => 'none',
			'cost'       => '4.90',
		),
		'free_shipping' => array(
			'title'            => 'Free shipping',
			'requires'         => 'min_amount',
			'min_amount'       => '40',
			'ignore_discounts' => 'no',
		),
		'local_pickup'  => array(
			'title'      => 'Pick up at the roastery',
			'tax_status' => 'none',
			'cost'       => '0',
		),
	);
	foreach ( $methods as $method => $settings ) {
		$instance_id = (int) $zone->add_shipping_method( $method );
		if ( $instance_id ) {
			update_option( 'woocommerce_' . $method . '_' . $instance_id . '_settings', $settings, 'yes' );
		}
	}
	WC_Cache_Helper::get_transient_version( 'shipping', true );
}

/** Cash on delivery and direct bank transfer: both work offline. */
function pagapress_demo_seed_payments() {
	update_option(
		'woocommerce_cod_settings',
		array(
			'enabled'            => 'yes',
			'title'              => 'Cash on delivery',
			'description'        => 'Pay the courier in cash or by card when your coffee arrives.',
			'instructions'       => 'Please have the exact amount ready.',
			'enable_for_methods' => array(),
			'enable_for_virtual' => 'yes',
		)
	);
	update_option(
		'woocommerce_bacs_settings',
		array(
			'enabled'      => 'yes',
			'title'        => 'Direct bank transfer',
			'description'  => 'Pay by bank transfer. Use your order number as the payment reference; we ship once the money arrives.',
			'instructions' => 'This is a demo store: no payment is needed and nothing will be shipped.',
		)
	);
	update_option( 'woocommerce_gateway_order', array( 'cod' => 0, 'bacs' => 1 ) );
}

/**
 * PagaPress: enable modules, configure them, create bumps, promotions, an upsell offer, delivery slots and sample
 * recovery carts, all through the plugin's own storage classes.
 *
 * @param array<string,int> $p Product ids by key.
 */
function pagapress_demo_seed_pagapress( array $p ) {
	$id = static function ( $key ) use ( $p ) {
		return isset( $p[ $key ] ) ? (int) $p[ $key ] : 0;
	};

	// Modules. Address autocomplete is off: its OpenStreetMap lookups are proxied by the server, and Playground has
	// no outgoing network. Affiliates is not part of this demo.
	$modules = array(
		'checkout'    => true,
		'fields'      => true,
		'address'     => false,
		'bumps'       => true,
		'sidecart'    => true,
		'upsells'     => true,
		'delivery'    => true,
		'promotions'  => true,
		'affiliates'  => false,
		'recovery'    => true,
		'analytics'   => true,
		'diagnostics' => true,
	);
	foreach ( $modules as $module => $on ) {
		\PagaPress\Settings::set_module_enabled( $module, $on );
	}
	if ( class_exists( 'PagaPress\\Install' ) ) {
		\PagaPress\Install::create_tables();
	}
	if ( class_exists( 'PagaPress\\Modules\\Promotions\\Repository' ) ) {
		\PagaPress\Modules\Promotions\Repository::maybe_install();
	}

	// Checkout: multi-step layout in the focus shell.
	\PagaPress\Settings::update_module(
		'checkout',
		array(
			'skin'              => 'clean',
			'primary_color'     => '#7a4520',
			'font'              => 'system',
			'radius'            => '8',
			'focus_shell'       => true,
			'shell_pages'       => array( 'checkout', 'thankyou', 'order-pay' ),
			'secure_text'       => 'Secure checkout',
			'back_to_cart'      => true,
			'footer_text'       => 'Aurora Coffee Roasters, Via Tortona 27, Milano. A PagaPress demo store.',
			'layout'            => 'multi-step',
			'sticky_summary'    => true,
			'mobile_summary'    => true,
			'coupon'            => 'collapsible',
			'inline_validation' => true,
			'trust_badges'      => array( 'secure', 'returns', 'shipping', 'support' ),
			'guarantee_html'    => '<strong>Freshness guarantee:</strong> roasted within 7 days of shipping, or we replace it.',
		)
	);

	// Side cart: rewards bar (free shipping, 5% off, free mug), recommendations, Buy now.
	\PagaPress\Settings::update_module(
		'sidecart',
		array(
			'title'            => 'Your cart',
			'auto_open'        => true,
			'enable_mobile'    => true,
			'floating_button'  => true,
			'button_position'  => 'right',
			'show_on_cart'     => true,
			'coupon_form'      => true,
			'show_bumps'       => true,
			'rewards_enabled'  => true,
			'rewards_basis'    => 'before_discounts',
			'rewards_on_pages' => true,
			'tier1_amount'     => 40,
			'tier1_type'       => 'free_shipping',
			'tier1_value'      => 0,
			'tier1_label'      => 'Free shipping',
			'tier2_amount'     => 70,
			'tier2_type'       => 'percent_discount',
			'tier2_value'      => 5,
			'tier2_label'      => '5% off your order',
			'tier3_amount'     => 100,
			'tier3_type'       => $id( 'mug' ) ? 'free_gift' : '',
			'tier3_value'      => $id( 'mug' ),
			'tier3_label'      => 'Free enamel mug',
			'recs_enabled'     => true,
			'recs_title'       => 'Goes well with',
			'recs_fallback'    => 'upsells_then_products',
			'recs_products'    => array_values( array_filter( array( $id( 'filters' ), $id( 'v60' ), $id( 'mug' ) ) ) ),
			'recs_max'         => 3,
			'checkout_mode'    => 'page',
			'buy_now'          => true,
			'buy_now_label'    => 'Buy now',
		)
	);

	\PagaPress\Settings::update_module(
		'bumps',
		array(
			'max_per_slot'  => 2,
			'offer_label'   => 'Special offer',
			'lock_quantity' => true,
			'auto_remove'   => true,
		)
	);

	// Order bumps (CPT pagapress_bump via the plugin repository).
	if ( class_exists( 'PagaPress\\Modules\\Bumps\\Repository' ) && class_exists( 'PagaPress\\Modules\\Bumps\\BumpConfig' ) ) {
		$bumps = array(
			array(
				'title'  => 'Filters at checkout',
				'config' => array(
					'offer_id'        => $id( 'filters' ),
					'discount_type'   => 'percent',
					'discount_value'  => 30,
					'headline'        => 'Running low on filters?',
					'description'     => 'Add a pack of 100 unbleached V60 filters at 30% off. One click, no extra shipping.',
					'image_id'        => (int) get_post_thumbnail_id( $id( 'filters' ) ),
					'checkbox_label'  => 'Yes, add the filters',
					'slot'            => 'before_payment',
					'priority'        => 10,
					'active'          => true,
					'exclude_in_cart' => true,
					'rules'           => array(),
				),
			),
			array(
				'title'  => 'Single origin in the side cart',
				'config' => array(
					'offer_id'        => $id( 'ethiopia' ),
					'discount_type'   => 'percent',
					'discount_value'  => 15,
					'headline'        => 'Try a single origin',
					'description'     => 'Ethiopia Yirgacheffe: jasmine, bergamot and lemon tea. 15% off when you add it now.',
					'image_id'        => (int) get_post_thumbnail_id( $id( 'ethiopia' ) ),
					'checkbox_label'  => 'Add Ethiopia Yirgacheffe',
					'slot'            => 'side_cart',
					'priority'        => 10,
					'active'          => true,
					'exclude_in_cart' => true,
					'rules'           => array(),
				),
			),
		);
		foreach ( $bumps as $bump ) {
			if ( $bump['config']['offer_id'] ) {
				\PagaPress\Modules\Bumps\Repository::save( 0, $bump['title'], \PagaPress\Modules\Bumps\BumpConfig::sanitize( $bump['config'] ) );
			}
		}
	}

	// Promotions: a quantity-tier rule on all coffee and a weekly deal with a countdown.
	\PagaPress\Settings::update_module(
		'promotions',
		array(
			'show_savings'  => true,
			'savings_label' => 'You saved',
			'strikethrough' => true,
			'admin_trace'   => true,
		)
	);
	if ( class_exists( 'PagaPress\\Modules\\Promotions\\Repository' ) ) {
		$coffee = get_term_by( 'slug', 'coffee', 'product_cat' );
		if ( $coffee ) {
			\PagaPress\Modules\Promotions\Repository::save(
				array(
					'name'     => 'Mix & save on coffee',
					'label'    => 'Coffee bundle discount',
					'status'   => 'active',
					'type'     => 'tiers',
					'priority' => 10,
					'targets'  => array( 'categories' => array( (int) $coffee->term_id ) ),
					'tiers'    => array(
						'mode'  => 'bulk',
						'count' => 'set',
						'tiers' => array(
							array(
								'min'   => 2,
								'type'  => 'percent',
								'value' => 10,
							),
							array(
								'min'   => 4,
								'type'  => 'percent',
								'value' => 15,
							),
						),
					),
					'display'  => array(
						'badge' => 'Mix & save',
						'table' => true,
					),
				)
			);
		}
		if ( $id( 'brazil' ) ) {
			\PagaPress\Modules\Promotions\Repository::save(
				array(
					'name'     => 'Weekly deal: Brazil Cerrado',
					'label'    => 'Weekly deal',
					'status'   => 'active',
					'type'     => 'product',
					'priority' => 5,
					'targets'  => array( 'products' => array( $id( 'brazil' ) ) ),
					'discount' => array(
						'type'  => 'percent',
						'value' => 20,
					),
					'schedule' => array(
						'start' => '',
						'end'   => wp_date( 'Y-m-d H:i', time() + 6 * DAY_IN_SECONDS ),
					),
					'display'  => array(
						'badge'     => '20% off this week',
						'countdown' => true,
					),
				)
			);
		}
	}

	// Delivery: home delivery slots and pickup at the roastery.
	\PagaPress\Settings::update_module(
		'delivery',
		array(
			'dates_enabled'  => true,
			'date_required'  => true,
			'slots_enabled'  => true,
			'slot_required'  => true,
			'lead_value'     => 1,
			'lead_unit'      => 'days',
			'business_days'  => false,
			'cutoff'         => '14:00',
			'max_days'       => 14,
			'weekdays'       => array( '1', '2', '3', '4', '5', '6' ),
			'methods_mode'   => 'all',
			'pickup_enabled' => true,
			'picker'         => 'chips',
			'position'       => 'before_payment',
			'show_remaining' => true,
			'fee_label'      => 'Delivery time slot',
		)
	);
	if ( class_exists( 'PagaPress\\Modules\\Delivery\\Service' ) ) {
		$weekday_hours = array(
			'open'  => '08:00',
			'close' => '18:00',
		);
		\PagaPress\Modules\Delivery\Service::save_config(
			array(
				'slots'     => array(
					array(
						'id'       => 'morning',
						'start'    => '09:00',
						'end'      => '12:00',
						'capacity' => 8,
						'fee'      => 0,
						'label'    => 'Morning',
					),
					array(
						'id'       => 'afternoon',
						'start'    => '14:00',
						'end'      => '17:00',
						'capacity' => 8,
						'fee'      => 0,
						'label'    => 'Afternoon',
					),
					array(
						'id'       => 'evening',
						'start'    => '18:00',
						'end'      => '21:00',
						'capacity' => 4,
						'fee'      => 2.5,
						'weekdays' => array( 1, 2, 3, 4, 5 ),
						'label'    => 'Evening (after work)',
					),
				),
				'locations' => array(
					array(
						'id'           => 'roastery',
						'name'         => 'Aurora Roastery Bar',
						'address'      => "Via Tortona 27\n20144 Milano",
						'hours'        => array(
							1 => $weekday_hours,
							2 => $weekday_hours,
							3 => $weekday_hours,
							4 => $weekday_hours,
							5 => $weekday_hours,
							6 => array(
								'open'  => '09:00',
								'close' => '13:00',
							),
							7 => array( 'closed' => true ),
						),
						'lead_hours'   => 2,
						'day_capacity' => 30,
						'slots'        => array(),
						'enabled'      => true,
					),
				),
				'holidays'  => array(
					array(
						'from'      => gmdate( 'Y' ) . '-12-25',
						'to'        => gmdate( 'Y' ) . '-12-26',
						'recurring' => true,
						'label'     => 'Christmas',
					),
					array(
						'from'      => gmdate( 'Y' ) . '-08-15',
						'recurring' => true,
						'label'     => 'Ferragosto',
					),
				),
			)
		);
	}

	// Thank-you page: timeline, next steps, buy again, a post-purchase offer and a next-order coupon.
	\PagaPress\Settings::update_module(
		'upsells',
		array(
			'timeline'        => true,
			'next_steps'      => true,
			'next_steps_html' => 'We roast on Mondays and ship within 48 hours. You will get an email with tracking as soon as your parcel leaves the roastery. (This is a demo: nothing is emailed or shipped.)',
			'customer_note'   => true,
			'buy_again'       => true,
			'account_prompt'  => true,
			'offers'          => true,
			'offer_minutes'   => 15,
			'shipping_mode'   => 'free',
			'nc_enabled'      => true,
			'nc_type'         => 'percent',
			'nc_amount'       => 10,
			'nc_expiry_days'  => 30,
			'nc_statuses'     => array( 'processing', 'completed', 'on-hold' ),
			'nc_thankyou'     => true,
			'nc_email'        => true,
			'nc_prefix'       => 'THANKS',
		)
	);
	if ( class_exists( 'PagaPress\\Modules\\Upsells\\Offers' ) && $id( 'kettle' ) ) {
		$offer_id = wp_insert_post(
			array(
				'post_type'   => \PagaPress\Modules\Upsells\Offers::CPT,
				'post_status' => 'publish',
				'post_title'  => 'Gooseneck kettle after purchase',
			),
			true
		);
		if ( $offer_id && ! is_wp_error( $offer_id ) ) {
			$meta = array(
				'_pagapress_product_id'     => $id( 'kettle' ),
				'_pagapress_discount_type'  => 'percent',
				'_pagapress_discount_value' => 20,
				'_pagapress_headline'       => 'Pour like a barista: 20% off our gooseneck kettle',
				'_pagapress_copy'           => 'One-time offer for this order only. Add it now and we ship it in the same parcel, free.',
				'_pagapress_priority'       => 10,
				'_pagapress_skip_in_order'  => '1',
				'_pagapress_conditions'     => \PagaPress\Modules\Upsells\Rules::normalize_conditions( array() ),
			);
			foreach ( $meta as $key => $value ) {
				update_post_meta( (int) $offer_id, $key, $value );
			}
			\PagaPress\Modules\Upsells\Offers::flush();
		}
	}

	// Cart recovery: on, default 3-step sequence. Mail is short-circuited at runtime (see pagapress_demo_block_mail).
	\PagaPress\Settings::update_module(
		'recovery',
		array(
			'capture_logged_in' => true,
			'abandon_minutes'   => 15,
			'consent_mode'      => 'notice',
			'sms_enabled'       => false,
			'owner_alert'       => false,
			'webhook_urls'      => '',
			'coupon_type'       => 'percent',
			'coupon_amount'     => 10,
			'coupon_prefix'     => 'BACK',
		)
	);
	pagapress_demo_seed_recovery_carts( $p );
}

/**
 * Two example carts so the Cart recovery screen is not empty. Emails use example.com and are never sent.
 *
 * @param array<string,int> $p Product ids by key.
 */
function pagapress_demo_seed_recovery_carts( array $p ) {
	global $wpdb;
	$table = $wpdb->prefix . 'pagapress_carts';
	if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return;
	}
	if ( (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE session_key LIKE 'pagapress-demo-%'" ) > 0 ) { // phpcs:ignore WordPress.DB
		return;
	}
	$line = static function ( $key, $qty ) use ( $p ) {
		$product = isset( $p[ $key ] ) ? wc_get_product( $p[ $key ] ) : null;
		if ( ! $product ) {
			return null;
		}
		$price = (float) $product->get_price();
		if ( $price <= 0 && $product->is_type( 'variable' ) ) {
			$price = (float) $product->get_variation_price( 'min' );
		}
		$image = $product->get_image_id() ? (string) wp_get_attachment_image_url( $product->get_image_id(), 'woocommerce_thumbnail' ) : '';
		return array(
			'product_id'    => $product->get_id(),
			'variation_id'  => 0,
			'quantity'      => (float) $qty,
			'variation'     => array(),
			'data'          => array(),
			'name'          => $product->get_name(),
			'sku'           => $product->get_sku(),
			'image'         => $image,
			'meta'          => '',
			'categories'    => array_map( 'intval', wc_get_product_cat_ids( $product->get_id() ) ),
			'line_subtotal' => $price * $qty,
			'line_total'    => $price * $qty,
		);
	};
	$now   = time();
	$carts = array(
		array(
			'session_key' => 'pagapress-demo-1',
			'email'       => 'giulia.rossi@example.com',
			'first_name'  => 'Giulia',
			'last_name'   => 'Rossi',
			'country'     => 'IT',
			'status'      => 'abandoned',
			'items'       => array( $line( 'ethiopia', 2 ), $line( 'v60', 1 ) ),
			'created'     => $now - 75 * MINUTE_IN_SECONDS,
			'active'      => $now - 60 * MINUTE_IN_SECONDS,
			'abandoned'   => $now - 45 * MINUTE_IN_SECONDS,
			'next_step'   => 1,
			'next_send'   => $now + 3 * HOUR_IN_SECONDS,
		),
		array(
			'session_key' => 'pagapress-demo-2',
			'email'       => 'lukas.weber@example.com',
			'first_name'  => 'Lukas',
			'last_name'   => 'Weber',
			'country'     => 'DE',
			'status'      => 'lost',
			'items'       => array( $line( 'kettle', 1 ) ),
			'created'     => $now - 12 * DAY_IN_SECONDS,
			'active'      => $now - 12 * DAY_IN_SECONDS,
			'abandoned'   => $now - 12 * DAY_IN_SECONDS + HOUR_IN_SECONDS,
			'next_step'   => 4,
			'next_send'   => 0,
		),
	);
	foreach ( $carts as $c ) {
		$items = array_values( array_filter( $c['items'] ) );
		if ( ! $items ) {
			continue;
		}
		$total = 0.0;
		foreach ( $items as $item ) {
			$total += (float) $item['line_total'];
		}
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$table,
			array(
				'session_key'       => $c['session_key'],
				'email'             => $c['email'],
				'first_name'        => $c['first_name'],
				'last_name'         => $c['last_name'],
				'cart_contents'     => wp_json_encode( $items ),
				'cart_hash'         => md5( wp_json_encode( $items ) ),
				'coupons'           => wp_json_encode( array() ),
				'totals'            => wp_json_encode(
					array(
						'subtotal'     => $total,
						'subtotal_tax' => 0,
						'discount'     => 0,
						'shipping'     => 0,
						'tax'          => 0,
						'total'        => $total,
					)
				),
				'total'             => $total,
				'currency'          => 'EUR',
				'locale'            => get_locale(),
				'country'           => $c['country'],
				'status'            => $c['status'],
				'consent_source'    => 'notice',
				'consent_gmt'       => gmdate( 'Y-m-d H:i:s', $c['created'] ),
				'last_activity_gmt' => gmdate( 'Y-m-d H:i:s', $c['active'] ),
				'abandoned_at_gmt'  => gmdate( 'Y-m-d H:i:s', $c['abandoned'] ),
				'next_step'         => $c['next_step'],
				'next_send_gmt'     => $c['next_send'] ? gmdate( 'Y-m-d H:i:s', $c['next_send'] ) : null,
				'created_gmt'       => gmdate( 'Y-m-d H:i:s', $c['created'] ),
				'updated_gmt'       => gmdate( 'Y-m-d H:i:s', $c['active'] ),
			)
		);
	}
}

/**
 * Home page with a short "what to try" guide and the product grid ([products] keeps the classic loop hooks,
 * so promotion badges and AJAX add-to-cart into the side cart work in the block theme too).
 *
 * @param array $pages WooCommerce page ids.
 */
function pagapress_demo_seed_home( array $pages ) {
	$home = get_page_by_path( 'home', OBJECT, 'page' );
	if ( ! $home ) {
		$content = implode(
			"\n\n",
			array(
				'<!-- wp:heading {"textAlign":"center","level":1} -->' . "\n" . '<h1 class="wp-block-heading has-text-align-center">Freshly roasted in Milan</h1>' . "\n" . '<!-- /wp:heading -->',
				'<!-- wp:paragraph {"align":"center"} -->' . "\n" . '<p class="has-text-align-center">Aurora Coffee Roasters is a pretend shop that shows what <a href="' . esc_url( PAGAPRESS_DEMO_SITE ) . '">PagaPress</a> adds to WooCommerce. Try it:</p>' . "\n" . '<!-- /wp:paragraph -->',
				'<!-- wp:list -->' . "\n" . '<ul class="wp-block-list"><!-- wp:list-item -->' . "\n" . '<li><strong>Add a coffee</strong> and the side cart opens, with a rewards bar (free shipping at 40 &euro;, 5% off at 70 &euro;, a free mug at 100 &euro;), recommendations and an order bump.</li>' . "\n" . '<!-- /wp:list-item -->' . "\n\n" . '<!-- wp:list-item -->' . "\n" . '<li><strong>Mix two or more bags</strong> for 10% off (15% from four), and catch the weekly deal on Brazil Cerrado.</li>' . "\n" . '<!-- /wp:list-item -->' . "\n\n" . '<!-- wp:list-item -->' . "\n" . '<li><strong>Check out</strong> in the multi-step focus checkout: pick a delivery slot or a pickup time, tick the filters bump, pay with cash on delivery.</li>' . "\n" . '<!-- /wp:list-item -->' . "\n\n" . '<!-- wp:list-item -->' . "\n" . '<li><strong>On the thank-you page</strong> see the order timeline, a one-click post-purchase offer and a next-order coupon. Then open <em>PagaPress</em> in the dashboard.</li>' . "\n" . '<!-- /wp:list-item --></ul>' . "\n" . '<!-- /wp:list -->',
				'<!-- wp:shortcode -->' . "\n" . '[products limit="8" columns="4" orderby="menu_order" order="ASC"]' . "\n" . '<!-- /wp:shortcode -->',
			)
		);
		$home_id = wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => 'Home',
				'post_name'    => 'home',
				'post_content' => $content,
			),
			true
		);
		if ( is_wp_error( $home_id ) || ! $home_id ) {
			return;
		}
		// Use a title-less template when the theme has one (Twenty Twenty-Five does).
		if ( isset( wp_get_theme()->get_page_templates( null, 'page' )['page-no-title'] ) ) {
			update_post_meta( (int) $home_id, '_wp_page_template', 'page-no-title' );
		}
	} else {
		$home_id = $home->ID;
	}
	update_option( 'show_on_front', 'page' );
	update_option( 'page_on_front', (int) $home_id );
	update_option( 'page_for_posts', 0 );
}

/* =========================================================================
 * Runtime demo hygiene (always loaded)
 * ====================================================================== */

/** Front-end corner badge. */
function pagapress_demo_badge() {
	if ( is_admin() || wp_doing_ajax() || ( isset( $_GET['pagapress_embed'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return;
	}
	?>
	<div class="pagapress-demo-badge" id="pagapress-demo-badge" role="note">
		<p><strong>PagaPress demo</strong> &mdash; a private WordPress running in your browser. Nothing you do here is saved or seen by anyone else; close the tab to reset.
		<a href="<?php echo esc_url( PAGAPRESS_DEMO_SITE ); ?>" target="_blank" rel="noopener">pagapress.com</a></p>
		<button type="button" aria-label="Hide this message">&times;</button>
	</div>
	<style>
		.pagapress-demo-badge{position:fixed;left:16px;bottom:16px;z-index:99990;max-width:330px;display:flex;gap:8px;align-items:flex-start;padding:10px 12px;border-radius:10px;background:#1b1f24;color:#f6f8fa;font:13px/1.45 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Arial,sans-serif;box-shadow:0 6px 24px rgba(0,0,0,.25)}
		.pagapress-demo-badge p{margin:0}
		.pagapress-demo-badge a{color:#ffd28a;text-decoration:underline}
		.pagapress-demo-badge button{flex:none;margin:0;padding:0 4px;border:0;background:none;color:inherit;font-size:20px;line-height:1;cursor:pointer}
		.pagapress-demo-badge[hidden]{display:none}
		@media (max-width:600px){.pagapress-demo-badge{left:8px;right:8px;bottom:8px;max-width:none;font-size:12px}}
		@media print{.pagapress-demo-badge{display:none}}
	</style>
	<script>
		(function () {
			var el = document.getElementById('pagapress-demo-badge');
			if (!el) { return; }
			try { if (window.sessionStorage.getItem('pagapressDemoBadge') === 'hidden') { el.hidden = true; } } catch (e) {}
			el.querySelector('button').addEventListener('click', function () {
				el.hidden = true;
				try { window.sessionStorage.setItem('pagapressDemoBadge', 'hidden'); } catch (e) {}
			});
		})();
	</script>
	<?php
}
add_action( 'wp_footer', 'pagapress_demo_badge', 100 );

/** Dismissible admin notice (dismissal stored per user). */
function pagapress_demo_admin_notice() {
	if ( ! current_user_can( 'read' ) || get_user_meta( get_current_user_id(), 'pagapress_demo_notice_dismissed', true ) ) {
		return;
	}
	$nonce = wp_create_nonce( 'pagapress_demo_dismiss' );
	?>
	<div class="notice notice-info is-dismissible pagapress-demo-notice">
		<p><strong>PagaPress demo</strong> &mdash; a private WordPress running in your browser. Nothing you do here is saved or seen by anyone else; close the tab to reset.
		Everything is set up under <a href="<?php echo esc_url( admin_url( 'admin.php?page=pagapress' ) ); ?>">PagaPress</a>, or <a href="<?php echo esc_url( home_url( '/' ) ); ?>">visit the shop</a>.
		<a href="<?php echo esc_url( PAGAPRESS_DEMO_SITE ); ?>" target="_blank" rel="noopener">Get PagaPress</a></p>
	</div>
	<script>
		jQuery(document).on('click', '.pagapress-demo-notice .notice-dismiss', function () {
			jQuery.post(window.ajaxurl, { action: 'pagapress_demo_dismiss_notice', _ajax_nonce: <?php echo wp_json_encode( $nonce ); ?> });
		});
	</script>
	<?php
}
add_action( 'admin_notices', 'pagapress_demo_admin_notice' );

/** AJAX: remember the notice dismissal. */
function pagapress_demo_dismiss_notice() {
	check_ajax_referer( 'pagapress_demo_dismiss' );
	update_user_meta( get_current_user_id(), 'pagapress_demo_notice_dismissed', 1 );
	wp_send_json_success();
}
add_action( 'wp_ajax_pagapress_demo_dismiss_notice', 'pagapress_demo_dismiss_notice' );

/** Remove menus that make no sense in a throwaway demo. */
function pagapress_demo_admin_menus() {
	remove_submenu_page( 'tools.php', 'export.php' );
	remove_submenu_page( 'tools.php', 'import.php' );
	remove_submenu_page( 'plugins.php', 'plugin-install.php' );
	remove_submenu_page( 'themes.php', 'theme-install.php' );
	remove_submenu_page( 'woocommerce', 'wc-addons' );
	remove_submenu_page( 'woocommerce', 'wc-admin&path=/extensions' );
	remove_menu_page( 'woocommerce-marketing' );
}
add_action( 'admin_menu', 'pagapress_demo_admin_menus', 999 );

/** Send direct visits to the removed screens back to the dashboard. */
function pagapress_demo_block_screens() {
	wp_safe_redirect( admin_url() );
	exit;
}
add_action( 'load-export.php', 'pagapress_demo_block_screens' );
add_action( 'load-import.php', 'pagapress_demo_block_screens' );

/**
 * Hide WooCommerce marketing, marketplace and remote-suggestion features.
 *
 * @param array $features Feature flags (name => bool).
 * @return array
 */
function pagapress_demo_wc_feature_config( $features ) {
	$off = array( 'marketing', 'mobile-app-banner', 'remote-inbox-notifications', 'remote-free-extensions', 'payment-gateway-suggestions', 'shipping-label-banner', 'wc-pay-promotion', 'wc-pay-welcome-page', 'launch-your-store', 'customize-store' );
	if ( is_array( $features ) ) {
		foreach ( $off as $feature ) {
			if ( array_key_exists( $feature, $features ) ) {
				$features[ $feature ] = false;
			}
		}
	}
	return $features;
}
add_filter( 'woocommerce_admin_get_feature_config', 'pagapress_demo_wc_feature_config', 99 );

/**
 * Same, for the list form of the feature filter.
 *
 * @param array $features Enabled feature names.
 * @return array
 */
function pagapress_demo_wc_features( $features ) {
	$off = array( 'marketing', 'mobile-app-banner', 'remote-inbox-notifications', 'remote-free-extensions', 'payment-gateway-suggestions', 'shipping-label-banner', 'wc-pay-promotion', 'wc-pay-welcome-page', 'launch-your-store', 'customize-store' );
	return is_array( $features ) ? array_values( array_diff( $features, $off ) ) : $features;
}
add_filter( 'woocommerce_admin_features', 'pagapress_demo_wc_features', 99 );

add_filter( 'woocommerce_allow_marketplace_suggestions', '__return_false' );
add_filter( 'woocommerce_helper_suppress_admin_notices', '__return_true' );
add_filter( 'woocommerce_show_admin_notice', '__return_false' );
add_filter( 'woocommerce_enable_setup_wizard', '__return_false' );
add_filter( 'woocommerce_prevent_automatic_wizard_redirect', '__return_true' );
add_filter( 'woocommerce_admin_onboarding_task_list_hidden', '__return_true' );
add_filter( 'pre_option_woocommerce_task_list_hidden', 'pagapress_demo_yes' );
add_filter( 'pre_option_woocommerce_extended_task_list_hidden', 'pagapress_demo_yes' );
add_filter( 'pre_option_woocommerce_allow_tracking', 'pagapress_demo_no' );
add_filter( 'pre_option_woocommerce_coming_soon', 'pagapress_demo_no' );
add_filter( 'pre_option_woocommerce_show_marketplace_suggestions', 'pagapress_demo_no' );

/** @return string */
function pagapress_demo_yes() {
	return 'yes';
}

/** @return string */
function pagapress_demo_no() {
	return 'no';
}

/**
 * Never send mail: cart recovery, order and account emails are recorded by WooCommerce/PagaPress as sent,
 * but nothing leaves the browser.
 *
 * @param null|bool $short_circuit Short-circuit value.
 * @return bool
 */
function pagapress_demo_block_mail( $short_circuit ) {
	return true;
}
add_filter( 'pre_wp_mail', 'pagapress_demo_block_mail', 999 );

/**
 * Fail outgoing HTTP fast (Playground has no network); requests to the site itself (WP-Cron, Action Scheduler) pass.
 *
 * @param false|array|WP_Error $pre  Short-circuit value.
 * @param array                $args Request args.
 * @param string               $url  URL.
 * @return false|array|WP_Error
 */
function pagapress_demo_block_http( $pre, $args, $url ) {
	if ( false !== $pre ) {
		return $pre;
	}
	$host = wp_parse_url( (string) $url, PHP_URL_HOST );
	$own  = wp_parse_url( home_url(), PHP_URL_HOST );
	if ( ! $host || $host === $own || in_array( $host, array( 'localhost', '127.0.0.1' ), true ) ) {
		return $pre;
	}
	return new WP_Error( 'pagapress_demo_offline', 'Outgoing network requests are disabled in the PagaPress demo.' );
}
add_filter( 'pre_http_request', 'pagapress_demo_block_http', 10, 3 );
