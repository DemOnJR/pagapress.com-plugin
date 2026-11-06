<?php
/**
 * DEV ONLY: route all WordPress mail to the Mailpit container (http://127.0.0.1:8026).
 * Not part of the plugin; mounted only by dev/docker-compose.yml.
 */
add_action(
	'phpmailer_init',
	static function ( $phpmailer ) {
		$phpmailer->isSMTP();
		$phpmailer->Host     = 'mailpit';
		$phpmailer->Port     = 1025;
		$phpmailer->SMTPAuth = false;
		$phpmailer->SMTPAutoTLS = false;
	}
);
