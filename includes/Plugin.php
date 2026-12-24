<?php
/**
 * Main plugin container.
 *
 * @package PagaPress
 */

namespace PagaPress;

use PagaPress\Modules\ModuleInterface;

defined( 'ABSPATH' ) || exit;

final class Plugin {

	/** @var Plugin|null */
	private static $instance = null;

	/** @var ModuleInterface[] keyed by id */
	private $modules = array();

	/** @var bool */
	private $booted = false;

	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Module class list. Third parties can add modules via the `pagapress_modules` filter.
	 *
	 * @return string[]
	 */
	public static function module_classes(): array {
		$classes = array(
			Modules\Checkout\Module::class,
			Modules\Fields\Module::class,
			Modules\Address\Module::class,
			Modules\Bumps\Module::class,
			Modules\SideCart\Module::class,
			Modules\Upsells\Module::class,
			Modules\Delivery\Module::class,
			Modules\Withdrawal\Module::class,
			Modules\Promotions\Module::class,
			Modules\Affiliates\Module::class,
			Modules\Recovery\Module::class,
			Modules\Guard\Module::class,
			Modules\Analytics\Module::class,
			Modules\Diagnostics\Module::class,
		);
		return function_exists( 'apply_filters' ) ? (array) apply_filters( 'pagapress_modules', $classes ) : $classes;
	}

	/**
	 * Instantiate all modules (without booting them).
	 *
	 * @return ModuleInterface[]
	 */
	public function modules(): array {
		if ( empty( $this->modules ) ) {
			foreach ( self::module_classes() as $class ) {
				if ( class_exists( $class ) ) {
					$module = new $class();
					if ( $module instanceof ModuleInterface ) {
						$this->modules[ $module->id() ] = $module;
					}
				}
			}
		}
		return $this->modules;
	}

	public function module( string $id ): ?ModuleInterface {
		$modules = $this->modules();
		return $modules[ $id ] ?? null;
	}

	public function boot(): void {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		// Translations: WordPress (4.6+) loads the `paga` text domain automatically from
		// wp-content/languages/plugins (translate.wordpress.org); languages/paga.pot is the template.

		Install::maybe_upgrade();
		Assets::init();
		Ajax::init();
		Events::init();
		OrderStats::init();
		Jobs::init();
		Texts::init();

		$bypassed = Context::is_bypassed();

		foreach ( $this->modules() as $id => $module ) {
			// Also for tools that are off, and in safe mode: what they recorded must stay right when an order fails later.
			if ( method_exists( $module, 'boot_stats' ) ) {
				$module->boot_stats();
			}
			if ( ! Settings::module_enabled( $id ) ) {
				continue;
			}
			if ( is_admin() ) {
				$module->admin_boot();
			}
			// Front-end features are skipped in bypass mode, except diagnostics (which renders the bypass banner).
			if ( ! $bypassed || 'diagnostics' === $id ) {
				$module->boot();
			}
		}

		if ( is_admin() ) {
			Admin\Admin::init( $this );
			Multilingual::init();
		}

		do_action( 'pagapress_loaded', $this );
	}
}
