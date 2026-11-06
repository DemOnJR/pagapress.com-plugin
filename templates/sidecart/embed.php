<?php
/**
 * Minimal shell for the checkout inside the side-cart drawer (`?pagapress_embed=1`).
 * No theme header/footer, no side cart, no floating button. Still calls wp_head(), wp_body_open() and
 * wp_footer(), and renders the page through the_content(), so the shortcode or Checkout block and every
 * gateway script load exactly as on the normal checkout page.
 *
 * Override: yourtheme/pagapress/sidecart/embed.php
 *
 * @package PagaPress
 */

defined( 'ABSPATH' ) || exit;
?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>" />
	<meta name="viewport" content="width=device-width, initial-scale=1" />
	<meta name="robots" content="noindex, nofollow" />
	<?php wp_head(); ?>
</head>
<body <?php body_class(); ?>>
<?php wp_body_open(); ?>
<main id="pagapress-embed-main" class="pagapress-embed-main">
	<?php
	/**
	 * Before the embedded checkout content.
	 */
	do_action( 'pagapress_sidecart_embed_before_content' );

	while ( have_posts() ) :
		the_post();
		?>
		<h1 class="pagapress-sr-only"><?php the_title(); ?></h1>
		<div class="pagapress-embed-content entry-content">
			<?php the_content(); ?>
		</div>
		<?php
	endwhile;

	/**
	 * After the embedded checkout content.
	 */
	do_action( 'pagapress_sidecart_embed_after_content' );
	?>
</main>
<?php wp_footer(); ?>
</body>
</html>
