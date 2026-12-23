<?php
/**
 * Known-conflict hints (data only). Extend with the `pagapress_diagnostics_conflict_rules` filter.
 *
 * Rule: ['id','severity'=>'warning'|'info','title','advice','when'=>[groups]] — see ConflictDetector.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Diagnostics;

defined( 'ABSPATH' ) || exit;

final class ConflictRules {

	const CHECKOUT_REPLACERS = array(
		'checkout-for-woocommerce'      => 'CheckoutWC',
		'cartflows'                     => 'CartFlows',
		'cartflows-pro'                 => 'CartFlows Pro',
		'funnel-builder'                => 'FunnelKit Funnel Builder',
		'funnel-builder-pro'            => 'FunnelKit Funnel Builder Pro',
		'woofunnels-aero-checkout'      => 'FunnelKit Checkout (Aero)',
		'fluid-checkout'                => 'Fluid Checkout',
		'fluid-checkout-pro'            => 'Fluid Checkout Pro',
		'flux-checkout'                 => 'Flux Checkout',
		'flux-checkout-for-woocommerce' => 'Flux Checkout',
		'iconic-flux-checkout'          => 'Flux Checkout',
	);

	const PAGE_CACHES = array( 'w3-total-cache', 'wp-super-cache', 'wp-fastest-cache', 'cache-enabler', 'breeze', 'comet-cache', 'hummingbird-performance', 'wp-optimize', 'swift-performance-lite', 'nitropack', 'flying-press', 'powered-cache' );

	public static function all(): array {
		$exclude = sprintf(
			/* translators: 1: this plugin's scripts folder, 2: WooCommerce's plugin folder (both site-relative paths). */
			__( 'Exclude the cart, checkout and my-account pages and the scripts in %1$s and %2$s from this optimisation.', 'paga' ),
			wp_make_link_relative( plugins_url( 'assets/', PAGAPRESS_FILE ) ),
			wp_make_link_relative( plugins_url( '/', 'woocommerce/woocommerce.php' ) )
		);
		$rules   = array(
			array(
				'id'       => 'litespeed-esi',
				'severity' => 'warning',
				'title'    => __( 'LiteSpeed Cache: ESI is enabled', 'paga' ),
				'advice'   => __( 'With ESI on, parts of the checkout can be out of date, which causes "session expired" errors and an empty order summary. Disable ESI, or make sure the cart and checkout pages are in "Do Not Cache URIs".', 'paga' ),
				'when'     => array(
					array(
						'plugins' => array( 'litespeed-cache' ),
						'options' => array( array( 'name' => 'litespeed.conf.esi' ) ),
					),
				),
			),
			array(
				'id'       => 'litespeed-js',
				'severity' => 'warning',
				'title'    => __( 'LiteSpeed Cache: JavaScript is deferred, delayed or combined', 'paga' ),
				'advice'   => $exclude . ' ' . __( 'In LiteSpeed: Page Optimization → Tuning → JS Excludes / JS Deferred Excludes.', 'paga' ),
				'when'     => array(
					array(
						'plugins' => array( 'litespeed-cache' ),
						'options' => array(
							array( 'name' => 'litespeed.conf.optm-js_defer' ),
							array( 'name' => 'litespeed.conf.optm-js_comb' ),
						),
					),
				),
			),
			array(
				'id'       => 'wp-rocket-js',
				'severity' => 'warning',
				'title'    => __( 'WP Rocket: delay / defer / combine JavaScript is on', 'paga' ),
				'advice'   => $exclude . ' ' . __( 'In WP Rocket: File Optimization → "Excluded JavaScript Files" and "Delay JavaScript execution → Excluded JavaScript Files". WP Rocket never page-caches the WooCommerce checkout, but delayed scripts break payment fields and step navigation.', 'paga' ),
				'when'     => array(
					array(
						'plugins' => array( 'wp-rocket' ),
						'options' => array(
							array( 'name' => 'wp_rocket_settings', 'path' => 'delay_js' ),
							array( 'name' => 'wp_rocket_settings', 'path' => 'defer_all_js' ),
							array( 'name' => 'wp_rocket_settings', 'path' => 'minify_concatenate_js' ),
						),
					),
				),
			),
			array(
				'id'       => 'sg-optimizer-js',
				'severity' => 'warning',
				'title'    => __( 'SiteGround Speed Optimizer: JavaScript is combined or deferred', 'paga' ),
				'advice'   => $exclude . ' ' . __( 'In Speed Optimizer: Frontend → JavaScript → exclude from combination / deferral.', 'paga' ),
				'when'     => array(
					array(
						'plugins' => array( 'sg-cachepress' ),
						'options' => array(
							array( 'name' => 'siteground_optimizer_combine_javascript' ),
							array( 'name' => 'siteground_optimizer_optimize_javascript_async' ),
						),
					),
				),
			),
			array(
				'id'       => 'autoptimize-js',
				'severity' => 'warning',
				'title'    => __( 'Autoptimize: JavaScript optimisation is on', 'paga' ),
				'advice'   => $exclude,
				'when'     => array(
					array(
						'plugins' => array( 'autoptimize' ),
						'options' => array( array( 'name' => 'autoptimize_js' ) ),
					),
				),
			),
			array(
				'id'       => 'perfmatters-delay',
				'severity' => 'warning',
				'title'    => __( 'Perfmatters: delay JavaScript is on', 'paga' ),
				'advice'   => $exclude,
				'when'     => array(
					array(
						'plugins' => array( 'perfmatters' ),
						'options' => array( array( 'name' => 'perfmatters_options', 'path' => 'assets.delay_js' ) ),
					),
				),
			),
			array(
				'id'       => 'cloudflare-rocket-loader',
				'severity' => 'info',
				'title'    => __( 'Cloudflare detected: check Rocket Loader', 'paga' ),
				'advice'   => __( 'Rocket Loader rewrites script loading and is a common cause of broken payment fields and checkout buttons. Rocket Loader cannot be detected from WordPress: in the Cloudflare dashboard (Speed → Optimization) turn it off, or add a Configuration Rule that disables it for /checkout/* and /cart/*.', 'paga' ),
				'when'     => array(
					array( 'plugins' => array( 'cloudflare' ) ),
					array( 'server' => array( 'HTTP_CF_RAY', 'HTTP_CF_CONNECTING_IP' ) ),
				),
			),
			array(
				'id'       => 'page-cache',
				'severity' => 'info',
				'title'    => __( 'Page caching is active', 'paga' ),
				'advice'   => __( 'The cart, checkout and my-account pages must never be page-cached (WooCommerce asks caches to skip them, but a server or CDN cache may not listen). Use "Test checkout caching" below, and add those pages to your cache exclusions.', 'paga' ),
				'when'     => array(
					array( 'plugins' => self::PAGE_CACHES ),
					array( 'constants' => array( 'WP_CACHE' ) ),
				),
			),
			array(
				'id'       => 'checkout-replacer',
				'severity' => 'warning',
				'title'    => __( 'Another checkout-replacement plugin is active', 'paga' ),
				'advice'   => __( 'Running two checkout replacements at once leads to duplicated fields, broken layouts and payment errors. Deactivate the other plugin, or turn off the overlapping tools in Paga → Modules (Checkout design & layout, Checkout fields, Order bumps, Thank-you page & after-purchase offer).', 'paga' ),
				'when'     => array(
					array( 'plugins' => array_keys( self::CHECKOUT_REPLACERS ) ),
				),
			),
		);
		return (array) apply_filters( 'pagapress_diagnostics_conflict_rules', $rules );
	}
}
