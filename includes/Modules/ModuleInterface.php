<?php
/**
 * Contract every PagaPress module implements.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules;

defined( 'ABSPATH' ) || exit;

interface ModuleInterface {

	/** Unique id, e.g. 'bumps'. Used as settings key and asset folder name. */
	public function id(): string;

	public function title(): string;

	public function description(): string;

	/** Default option values: key => value. */
	public function defaults(): array;

	/**
	 * Settings schema for the admin screen.
	 * Each item: ['key','type','label','help'?,'options'?,'min'?,'max'?,'placeholder'?,'section'?].
	 */
	public function fields(): array;

	/**
	 * CREATE TABLE statements for dbDelta.
	 *
	 * @param string $prefix  $wpdb->prefix.
	 * @param string $collate $wpdb->get_charset_collate().
	 * @return string[]
	 */
	public function tables( string $prefix, string $collate ): array;

	/** Front + shared hooks. Called on plugins_loaded when the module is enabled and not bypassed. */
	public function boot(): void;

	/** Admin-only hooks. Called in wp-admin when the module is enabled. */
	public function admin_boot(): void;

	/** Extra admin screens: [['slug'=>'pagapress-bumps','title'=>'Order bumps','render'=>callable]]. */
	public function admin_pages(): array;

	/** 'full' | 'partial' | 'none' — how well the module works on the Woo Checkout Block. */
	public function block_support(): string;

	/** Whether the module is enabled on fresh installs. */
	public function enabled_by_default(): bool;
}
