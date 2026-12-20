<?php
/**
 * Served instead of the thank-you / order-pay page when it is requested inside the drawer iframe:
 * moves the top window to the same URL, so the page renders once, full size.
 *
 * Override: yourtheme/pagapress/sidecart/break-out.php
 *
 * @package PagaPress
 */

defined( 'ABSPATH' ) || exit;
?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>" />
	<meta name="robots" content="noindex, nofollow" />
	<title><?php esc_html_e( 'Redirecting…', 'paga' ); ?></title>
	<?php wp_print_inline_script_tag( '(function(w){try{w.top.location.replace(w.location.href);}catch(e){w.location.replace(w.location.href);}})(window);' ); ?>
</head>
<body>
	<p><a href="" target="_top"><?php esc_html_e( 'Continue to your order', 'paga' ); ?></a></p>
</body>
</html>
