<?php
/**
 * Convenience base class for modules.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules;

use PagaPress\Settings;

defined( 'ABSPATH' ) || exit;

abstract class AbstractModule implements ModuleInterface {

	public function description(): string {
		return '';
	}

	public function defaults(): array {
		return array();
	}

	public function fields(): array {
		return array();
	}

	public function tables( string $prefix, string $collate ): array {
		return array();
	}

	public function boot(): void {}

	public function admin_boot(): void {}

	/** Listen to `pagapress_order_stats`. Runs even when the module is off or the front end is bypassed. */
	public function boot_stats(): void {}

	public function admin_pages(): array {
		return array();
	}

	public function block_support(): string {
		return 'full';
	}

	public function enabled_by_default(): bool {
		return true;
	}

	/**
	 * Read one of this module's options (merged with defaults).
	 *
	 * @param string $key     Option key.
	 * @param mixed  $default Fallback when neither saved nor defaulted.
	 * @return mixed
	 */
	protected function opt( string $key, $default = null ) {
		return Settings::get( $this->id(), $key, $default );
	}

	/** Keys of the settings that shoppers read as text: read them with text(), so that they can be translated. */
	public function texts(): array {
		return array();
	}

	/** One of texts() in the shopper's language. */
	protected function text( string $key ): string {
		return Settings::text( $this->id(), $key );
	}

	/**
	 * The status line above this module's settings: is it showing in the shop, and if not, why.
	 *
	 * @return array[] See PagaPress\Admin\Status::render().
	 */
	public function status(): array {
		return array();
	}

	/** Absolute path inside this plugin. */
	protected function path( string $rel = '' ): string {
		return PAGAPRESS_DIR . ltrim( $rel, '/' );
	}
}
