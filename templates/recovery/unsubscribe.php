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
	'confirm' => __( 'Unsubscribe from cart reminders?', 'pagapress' ),
	'done'    => __( 'You are unsubscribed', 'pagapress' ),
	'invalid' => __( 'This link is not valid', 'pagapress' ),
	'test'    => __( 'Test unsubscribe link', 'pagapress' ),
);
$title  = $titles[ $state ] ?? $titles['invalid'];
?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>" />
	<meta name="viewport" content="width=device-width, initial-scale=1" />
	<meta name="robots" content="noindex, nofollow" />
	<title><?php echo esc_html( $title . ' – ' . $store_name ); ?></title>
	<style>
		body{margin:0;font:16px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;background:#f6f8fa;color:#1b1f24}
		main{max-width:480px;margin:10vh auto;padding:32px;background:#fff;border:1px solid #d0d7de;border-radius:10px}
		h1{font-size:1.4rem;margin:0 0 12px}
		.btn{display:inline-flex;align-items:center;justify-content:center;min-height:44px;padding:10px 20px;border-radius:8px;border:1px solid transparent;background:#1f6feb;color:#fff;font:inherit;font-weight:600;cursor:pointer;text-decoration:none}
		.btn--ghost{background:transparent;color:#1b1f24;border-color:#d0d7de;margin-left:8px}
		.btn:focus-visible,a:focus-visible{outline:2px solid #1f6feb;outline-offset:2px}
		@media (prefers-color-scheme:dark){body{background:#0d1117;color:#e6edf3}main{background:#161b22;border-color:#30363d}.btn--ghost{color:#e6edf3;border-color:#30363d}}
	</style>
</head>
<body>
<main>
	<h1><?php echo esc_html( $title ); ?></h1>
	<?php if ( 'confirm' === $state ) : ?>
		<p>
			<?php
			/* translators: 1: masked email, 2: store name */
			echo esc_html( sprintf( __( '%1$s will no longer receive cart reminders from %2$s. Order emails are not affected.', 'pagapress' ), $email, $store_name ) );
			?>
		</p>
		<form method="post" action="<?php echo esc_url( $action_url ); ?>">
			<input type="hidden" name="pagapress_unsub_confirm" value="1" />
			<button type="submit" class="btn"><?php esc_html_e( 'Unsubscribe', 'pagapress' ); ?></button>
			<a class="btn btn--ghost" href="<?php echo esc_url( $home_url ); ?>"><?php esc_html_e( 'Cancel', 'pagapress' ); ?></a>
		</form>
	<?php elseif ( 'done' === $state ) : ?>
		<p role="status"><?php echo esc_html( sprintf( /* translators: %s: masked email */ __( '%s will not receive any more cart reminders (email or SMS).', 'pagapress' ), $email ) ); ?></p>
		<p><a class="btn" href="<?php echo esc_url( $home_url ); ?>"><?php esc_html_e( 'Back to the shop', 'pagapress' ); ?></a></p>
	<?php elseif ( 'test' === $state ) : ?>
		<p><?php esc_html_e( 'This is the unsubscribe page shoppers see from a real reminder email.', 'pagapress' ); ?></p>
	<?php else : ?>
		<p><?php esc_html_e( 'The link is incomplete or has been changed. Please use the link from your latest email, or reply to the email to be removed.', 'pagapress' ); ?></p>
		<p><a class="btn" href="<?php echo esc_url( $home_url ); ?>"><?php esc_html_e( 'Back to the shop', 'pagapress' ); ?></a></p>
	<?php endif; ?>
</main>
</body>
</html>
