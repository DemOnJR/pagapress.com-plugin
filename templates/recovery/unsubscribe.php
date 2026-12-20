<?php
/**
 * Unsubscribe page (standalone, no theme dependency).
 *
 * Override: yourtheme/pagapress/recovery/unsubscribe.php
 *
 * @var string $state      confirm|done|invalid|test
 * @var string $action_url Form target (signed URL).
 * @var string $email      Masked email.
 * @var string $store_name
 * @var string $home_url
 *
 * @package PagaPress
 */

defined( 'ABSPATH' ) || exit;
/* phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template scope: included inside PagaPress\Templates::render(), not global. */

$titles = array(
	'confirm' => __( 'Unsubscribe from cart reminders?', 'paga' ),
	'done'    => __( 'You are unsubscribed', 'paga' ),
	'invalid' => __( 'This link is not valid', 'paga' ),
	'test'    => __( 'Test unsubscribe link', 'paga' ),
);
$page_title = $titles[ $state ] ?? $titles['invalid'];
?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>" />
	<meta name="viewport" content="width=device-width, initial-scale=1" />
	<meta name="robots" content="noindex, nofollow" />
	<title><?php echo esc_html( $page_title . ' – ' . $store_name ); ?></title>
	<?php
	wp_register_style( 'pagapress-unsubscribe', \PagaPress\Assets::url( 'css/recovery/unsubscribe.css' ), array(), \PagaPress\Assets::version( 'css/recovery/unsubscribe.css' ) );
	wp_print_styles( 'pagapress-unsubscribe' );
	?>
</head>
<body>
<main>
	<h1><?php echo esc_html( $page_title ); ?></h1>
	<?php if ( 'confirm' === $state ) : ?>
		<p>
			<?php
			/* translators: 1: masked email, 2: store name */
			echo esc_html( sprintf( __( '%1$s will no longer receive cart reminders from %2$s. Order emails are not affected.', 'paga' ), $email, $store_name ) );
			?>
		</p>
		<form method="post" action="<?php echo esc_url( $action_url ); ?>">
			<input type="hidden" name="pagapress_unsub_confirm" value="1" />
			<button type="submit" class="btn"><?php esc_html_e( 'Unsubscribe', 'paga' ); ?></button>
			<a class="btn btn--ghost" href="<?php echo esc_url( $home_url ); ?>"><?php esc_html_e( 'Cancel', 'paga' ); ?></a>
		</form>
	<?php elseif ( 'done' === $state ) : ?>
		<p role="status"><?php echo esc_html( sprintf( /* translators: %s: masked email */ __( '%s will not receive any more cart reminders (email or SMS).', 'paga' ), $email ) ); ?></p>
		<p><a class="btn" href="<?php echo esc_url( $home_url ); ?>"><?php esc_html_e( 'Back to the shop', 'paga' ); ?></a></p>
	<?php elseif ( 'test' === $state ) : ?>
		<p><?php esc_html_e( 'This is the unsubscribe page shoppers see from a real reminder email.', 'paga' ); ?></p>
	<?php else : ?>
		<p><?php esc_html_e( 'The link is incomplete or has been changed. Please use the link from your latest email, or reply to the email to be removed.', 'paga' ); ?></p>
		<p><a class="btn" href="<?php echo esc_url( $home_url ); ?>"><?php esc_html_e( 'Back to the shop', 'paga' ); ?></a></p>
	<?php endif; ?>
</main>
</body>
</html>
