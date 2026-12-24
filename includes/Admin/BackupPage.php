<?php
/**
 * Paga → Diagnostics → Save & load settings: all settings as one file, and back.
 *
 * Loading takes two steps: the file is read and shown first, and nothing changes until "Load" is pressed.
 *
 * @package PagaPress
 */

namespace PagaPress\Admin;

use PagaPress\Backup;

defined( 'ABSPATH' ) || exit;

final class BackupPage {

	const ACTION = 'pagapress_backup';
	/** Largest file that is read. */
	const MAX = 4194304;

	public static function init(): void {
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'act' ) );
	}

	private static function url( array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => 'pagapress-diagnostics', 'tab' => 'backup' ), $args ), admin_url( 'admin.php' ) );
	}

	/** Where the file of this person waits between the two steps. */
	private static function waiting(): string {
		return 'pagapress_backup_' . get_current_user_id();
	}

	/** One of the buttons was pressed. */
	public static function act(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'paga' ) );
		}
		check_admin_referer( self::ACTION );
		$do = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		if ( 'save' === $do ) {
			self::download();
		}
		$say = 'failed';
		if ( 'read' === $do ) {
			$say = self::upload();
		} elseif ( 'load' === $do ) {
			$file = get_transient( self::waiting() );
			$want = isset( $_POST['parts'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['parts'] ) ) : array();
			if ( is_array( $file ) && $want ) {
				$done = Backup::replace( $file, $want );
				delete_transient( self::waiting() );
				set_transient( self::waiting() . '_off', $done['off'], HOUR_IN_SECONDS );
				$say = 'loaded';
			} elseif ( is_array( $file ) ) {
				$say = 'none';
			} else {
				$say = 'gone';
			}
		} elseif ( 'cancel' === $do ) {
			delete_transient( self::waiting() );
			$say = '';
		} elseif ( 'undo' === $do ) {
			$say = Backup::undo() ? 'undone' : 'failed';
		}
		wp_safe_redirect( self::url( '' === $say ? array() : array( 'did' => $say ) ) );
		exit;
	}

	private static function download(): void {
		$host = preg_replace( '/[^a-z0-9.-]/', '', strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) );
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="paga-settings-' . $host . '-' . wp_date( 'Y-m-d' ) . '.json"' );
		echo wp_json_encode( Backup::export(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		exit;
	}

	/** Read the chosen file and keep it for the second step. Nothing of it is stored as a file. */
	private static function upload(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Checked in act(); a temporary path from PHP, tested by is_uploaded_file().
		$path = isset( $_FILES['file']['tmp_name'] ) && is_string( $_FILES['file']['tmp_name'] ) ? $_FILES['file']['tmp_name'] : '';
		if ( '' === $path || ! is_uploaded_file( $path ) ) {
			return 'choose';
		}
		if ( filesize( $path ) > self::MAX ) {
			return 'file';
		}
		$file = Backup::read( (string) file_get_contents( $path ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local upload, not a web address.
		if ( ! is_array( $file ) ) {
			return $file;
		}
		set_transient( self::waiting(), $file, HOUR_IN_SECONDS );
		return '';
	}

	private static function start_form( string $do, bool $file = false ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"' . ( $file ? ' enctype="multipart/form-data"' : '' ) . '>';
		wp_nonce_field( self::ACTION );
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" /><input type="hidden" name="do" value="' . esc_attr( $do ) . '" />';
	}

	private static function when( int $time ): string {
		return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time );
	}

	public static function render(): void {
		self::notice();
		$file = get_transient( self::waiting() );
		if ( is_array( $file ) ) {
			self::preview( $file );
			return;
		}
		echo '<h2>' . esc_html__( 'Save', 'paga' ) . '</h2>';
		echo '<p>' . esc_html__( 'One file with everything you set up in Paga: settings, texts, fields, delivery times, promotions and offers. Keep it safe, or load it into another shop.', 'paga' ) . '</p>';
		self::start_form( 'save' );
		echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Download the file', 'paga' ) . '</button></p></form>';
		echo '<p class="description">' . esc_html__( 'Not in the file: orders, carts, figures, affiliates, blocked customers, and passwords and keys (Google, Twilio, webhooks).', 'paga' ) . '</p>';

		echo '<h2>' . esc_html__( 'Load', 'paga' ) . '</h2>';
		self::start_form( 'read', true );
		echo '<p><label for="pagapress-backup-file">' . esc_html__( 'A file you saved here or in another shop', 'paga' ) . '</label></p>';
		echo '<p><input type="file" id="pagapress-backup-file" name="file" accept=".json,application/json" required /></p>';
		echo '<p><button type="submit" class="button">' . esc_html__( 'See what is in it', 'paga' ) . '</button></p></form>';
		echo '<p class="description">' . esc_html__( 'Nothing changes yet: you choose what to load on the next screen.', 'paga' ) . '</p>';

		$before = Backup::before();
		if ( $before ) {
			echo '<h2>' . esc_html__( 'Undo', 'paga' ) . '</h2>';
			/* translators: %s: date and time */
			echo '<p>' . esc_html( sprintf( __( 'You loaded a file on %s. You can put back what was here before. What you changed since then is lost.', 'paga' ), self::when( $before ) ) ) . '</p>';
			self::start_form( 'undo' );
			echo '<p><button type="submit" class="button">' . esc_html__( 'Put back what was here before', 'paga' ) . '</button></p></form>';
		}
	}

	/** Step two: what is in the file, what is not found here, and what to load. */
	private static function preview( array $file ): void {
		$labels  = Backup::labels();
		$counts  = Backup::counts( $file );
		$missing = Backup::missing( $file );
		$time    = strtotime( (string) ( $file['date'] ?? '' ) );
		echo '<h2>' . esc_html__( 'What to load', 'paga' ) . '</h2>';
		/* translators: 1: web address of the shop, 2: date and time, 3: version of Paga */
		echo '<p>' . esc_html( sprintf( __( 'From %1$s, saved on %2$s with Paga %3$s.', 'paga' ), (string) ( $file['shop'] ?? '?' ), $time ? self::when( $time ) : '?', (string) ( $file['version'] ?? '?' ) ) ) . '</p>';
		if ( version_compare( (string) ( $file['version'] ?? '0' ), PAGAPRESS_VERSION, '>' ) ) {
			Status::line( 'warning', __( 'The file is from a newer version of Paga. Update Paga here first, or some settings are left out.', 'paga' ) );
		}
		if ( $missing ) {
			/* translators: %s: names */
			Status::line( 'warning', sprintf( __( 'Not found in this shop: %s. They are left out, and promotions and offers that need them are loaded switched off.', 'paga' ), implode( ', ', array_slice( $missing, 0, 15 ) ) . ( count( $missing ) > 15 ? '…' : '' ) ) );
		}
		if ( home_url() !== (string) ( $file['shop'] ?? '' ) ) {
			echo '<p>' . esc_html__( 'Shipping methods cannot be matched between two shops: check the delivery and side cart settings afterwards.', 'paga' ) . '</p>';
		}
		self::start_form( 'load' );
		echo '<fieldset><legend class="screen-reader-text">' . esc_html__( 'What to load', 'paga' ) . '</legend>';
		foreach ( $labels as $key => $label ) {
			if ( ! array_key_exists( $key, $counts ) || 0 === $counts[ $key ] ) {
				continue;
			}
			echo '<p><label><input type="checkbox" name="parts[]" value="' . esc_attr( $key ) . '" checked /> ' . esc_html( $label . ( null === $counts[ $key ] ? '' : ' (' . number_format_i18n( $counts[ $key ] ) . ')' ) ) . '</label></p>';
		}
		echo '</fieldset>';
		echo '<p class="description">' . esc_html__( 'Settings, fields, delivery times and thank-you content here are replaced. Promotions and offers with the same name are changed, new ones are added, and none is deleted. You can undo it afterwards.', 'paga' ) . '</p>';
		echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Load it into this shop', 'paga' ) . '</button> <button type="submit" class="button" name="do" value="cancel">' . esc_html__( 'Cancel', 'paga' ) . '</button></p></form>';
	}

	private static function notice(): void {
		$did  = isset( $_GET['did'] ) ? sanitize_key( wp_unslash( $_GET['did'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.
		$good = array(
			'loaded' => __( 'Loaded. Have a look at your shop. If something is not right, you can undo it below.', 'paga' ),
			'undone' => __( 'Everything is as it was before you loaded the file.', 'paga' ),
		);
		$bad  = array(
			'choose' => __( 'Please choose a file first.', 'paga' ),
			'file'   => __( 'This is not a file with Paga settings.', 'paga' ),
			'newer'  => __( 'This file was made by a newer version of Paga. Update Paga here first.', 'paga' ),
			'none'   => __( 'Nothing was ticked, so nothing was loaded.', 'paga' ),
			'gone'   => __( 'That took more than an hour. Please choose the file again.', 'paga' ),
			'failed' => __( 'That did not work. Please try again.', 'paga' ),
		);
		if ( isset( $good[ $did ] ) || isset( $bad[ $did ] ) ) {
			echo '<div class="notice notice-' . ( isset( $good[ $did ] ) ? 'success' : 'error' ) . ' inline"><p>' . esc_html( $good[ $did ] ?? $bad[ $did ] ) . '</p></div>';
		}
		$off = 'loaded' === $did ? get_transient( self::waiting() . '_off' ) : array();
		if ( is_array( $off ) && $off ) {
			/* translators: %s: names of promotions and offers */
			Status::line( 'warning', sprintf( __( 'Switched off, because a product or category is missing here: %s.', 'paga' ), implode( ', ', array_map( 'strval', $off ) ) ) );
		}
	}
}
