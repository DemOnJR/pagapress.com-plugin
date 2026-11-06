<?php
/**
 * Affiliate dashboard shell (My Account → Affiliate). Data is loaded client-side from the uncached
 * REST endpoint pagapress/v1/affiliate/me by assets/js/affiliates/portal.js, so page caches can never show
 * stale or someone else's numbers.
 *
 * Override: yourtheme/pagapress/affiliates/dashboard.php
 *
 * @var array $affiliate Affiliate row.
 *
 * @package PagaPress
 */

defined( 'ABSPATH' ) || exit;
?>
<section class="pagapress-aff-portal" id="pagapress-aff-portal" aria-labelledby="pagapress-aff-portal-title" aria-busy="true">
	<h2 id="pagapress-aff-portal-title"><?php esc_html_e( 'Affiliate dashboard', 'pagapress' ); ?></h2>
	<p class="pagapress-aff-portal__loading" role="status"><?php esc_html_e( 'Loading your affiliate dashboard…', 'pagapress' ); ?></p>
	<noscript><p><?php esc_html_e( 'Please enable JavaScript to see your affiliate dashboard.', 'pagapress' ); ?></p></noscript>
	<div class="pagapress-aff-portal__body" hidden></div>
	<div class="pagapress-aff-sr" aria-live="polite" id="pagapress-aff-live"></div>
</section>
