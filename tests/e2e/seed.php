<?php
/**
 * The test shop: 20% VAT on top of the prices, free shipping, cash on delivery, a coffee at 100 with 10% off, and an
 * order bump that offers filters (10) at half price. Every order in the test is 90 + 5 + VAT = 114.
 */

use PagaPress\Settings;
use PagaPress\Modules\Bumps\BumpConfig;
use PagaPress\Modules\Bumps\Repository as Bumps;
use PagaPress\Modules\Promotions\Repository as Promotions;

$options = array(
	'woocommerce_coming_soon'              => 'no',
	'woocommerce_calc_taxes'               => 'yes',
	'woocommerce_prices_include_tax'       => 'no',
	'woocommerce_tax_display_shop'         => 'excl',
	'woocommerce_tax_display_cart'         => 'excl',
	'woocommerce_default_country'          => 'GB',
	'woocommerce_currency'                 => 'GBP',
	'woocommerce_enable_guest_checkout'    => 'yes',
	'woocommerce_cod_settings'             => array( 'enabled' => 'yes', 'title' => 'Cash on delivery' ),
);
foreach ( $options as $name => $value ) {
	update_option( $name, $value );
}
WC_Install::create_pages();
update_option( 'permalink_structure', '/%postname%/' );
delete_option( 'rewrite_rules' ); // Built again by the next page visit, which knows WooCommerce's product addresses.
WC_Tax::_insert_tax_rate(
	array(
		'tax_rate_country'  => '',
		'tax_rate_state'    => '',
		'tax_rate'          => '20',
		'tax_rate_name'     => 'VAT',
		'tax_rate_priority' => 1,
		'tax_rate_compound' => 0,
		'tax_rate_shipping' => 1,
		'tax_rate_order'    => 1,
		'tax_rate_class'    => '',
	)
);
( new WC_Shipping_Zone( 0 ) )->add_shipping_method( 'free_shipping' );

$product = static function ( string $name, string $slug, string $price ): int {
	$p = new WC_Product_Simple();
	$p->set_name( $name );
	$p->set_slug( $slug );
	$p->set_regular_price( $price );
	$p->save();
	return $p->get_id();
};
$coffee  = $product( 'Coffee', 'coffee', '100' );
$filters = $product( 'Filters', 'filters', '10' );

foreach ( array( 'checkout', 'fields', 'bumps', 'sidecart', 'promotions', 'recovery', 'analytics', 'guard' ) as $module ) {
	Settings::set_module_enabled( $module, true );
}
\PagaPress\Install::create_tables();
Promotions::maybe_install();
Settings::update_module( 'checkout', array( 'layout' => 'multi-step' ) );

$bump = Bumps::save(
	0,
	'Filters',
	BumpConfig::sanitize(
		array(
			'offer_id'       => $filters,
			'discount_type'  => 'percent',
			'discount_value' => 50,
			'headline'       => 'Need filters?',
			'checkbox_label' => 'Yes, add the filters',
			'slot'           => 'before_payment',
			'active'         => true,
		)
	)
);
$rule = Promotions::save(
	array(
		'name'     => 'Coffee week',
		'label'    => 'Coffee week',
		'status'   => 'active',
		'type'     => 'product',
		'targets'  => array( 'products' => array( $coffee ) ),
		'discount' => array( 'type' => 'percent', 'value' => 10 ),
	)
);

// The shop's checkout page is the Checkout block (WooCommerce before 8.3 makes a classic one); the classic checkout gets
// a page of its own.
$block = wc_get_page_id( 'checkout' );
if ( ! has_block( 'woocommerce/checkout', $block ) ) {
	wp_update_post(
		array(
			'ID'           => $block,
			'post_content' => '<!-- wp:woocommerce/checkout --><div class="wp-block-woocommerce-checkout is-loading"></div><!-- /wp:woocommerce/checkout -->',
		)
	);
}
if ( version_compare( WC_VERSION, '8.3', '<' ) ) {
	// WooCommerce 8.2 shows its checkout template in block themes, whatever the page says: make that show the page.
	$template = wp_insert_post(
		array(
			'post_type'    => 'wp_template',
			'post_status'  => 'publish',
			'post_name'    => 'checkout',
			'post_title'   => 'Checkout',
			'post_content' => '<!-- wp:template-part {"slug":"header","tagName":"header"} /-->'
				. '<!-- wp:group {"tagName":"main","layout":{"type":"constrained"}} --><main class="wp-block-group">'
				. '<!-- wp:post-title {"level":1} /--><!-- wp:post-content {"layout":{"type":"constrained"}} /-->'
				. '</main><!-- /wp:group --><!-- wp:template-part {"slug":"footer","tagName":"footer"} /-->',
		)
	);
	wp_set_object_terms( $template, 'woocommerce/woocommerce', 'wp_theme' );
	update_option( 'has_migrated_checkout', 'success' );
}
$classic = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => 'Classic checkout',
		'post_name'    => 'classic-checkout',
		'post_content' => '[woocommerce_checkout]',
	)
);
update_option(
	'paga_e2e',
	array(
		'coffee'  => $coffee,
		'filters' => $filters,
		'bump'    => $bump,
		'rule'    => (int) ( $rule['id'] ?? 0 ),
		'block'   => $block,
		'classic' => $classic,
	)
);
