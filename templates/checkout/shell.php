<?php
/**
 * Focus shell: distraction-free page for checkout / thank-you / order-pay.
 * Still calls wp_head(), wp_body_open() and wp_footer(); the page content (shortcode or Checkout block)
 * renders through the_content().
 *
 * Override: yourtheme/pagapress/checkout/shell.php (or only shell-header.php / shell-footer.php).
 *
 * @package PagaPress
 */

defined( 'ABSPATH' ) || exit;

$pagapress_shell = \PagaPress\Modules\Checkout\Module::shell_vars();
?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>" />
	<meta name="viewport" content="width=device-width, initial-scale=1" />
	<?php wp_head(); ?>
</head>
<body <?php body_class(); ?>>
<?php wp_body_open(); ?>
<a class="pagapress-skip-link" href="#pagapress-main"><?php esc_html_e( 'Skip to content', 'pagapress' ); ?></a>
<div class="pagapress-shell-page">
	<?php \PagaPress\Templates::render( 'checkout/shell-header', array( 'shell' => $pagapress_shell ) ); ?>

	<main id="pagapress-main" class="pagapress-shell-main" tabindex="-1">
		<?php
		/**
		 * Before the shell content.
		 *
		 * @param string $page checkout | thankyou | order-pay.
		 */
		do_action( 'pagapress_checkout_shell_before_content', $pagapress_shell['page'] );

		while ( have_posts() ) :
			the_post();
			?>
			<h1 class="pagapress-shell-title"><?php the_title(); ?></h1>
			<div class="pagapress-shell-content entry-content">
				<?php the_content(); ?>
			</div>
			<?php
		endwhile;

		/**
		 * After the shell content.
		 *
		 * @param string $page checkout | thankyou | order-pay.
		 */
		do_action( 'pagapress_checkout_shell_after_content', $pagapress_shell['page'] );
		?>
	</main>

	<?php \PagaPress\Templates::render( 'checkout/shell-footer', array( 'shell' => $pagapress_shell ) ); ?>
</div>
<?php wp_footer(); ?>
</body>
</html>
