<?php
/**
 * Base class for all GEODE modules.
 *
 * A module declares hooks in register(), and may declare:
 * - settings_fields(): fields for its settings page (rendered and saved by core),
 * - post_fields():     fields for the GEODE meta box on posts and pages (rendered and saved by core),
 * - abilities():       AI/REST abilities (registered by core, see Abilities).
 * - render_admin_page(): a custom admin page instead of the generic settings form.
 *
 * @package Geode
 */

namespace Geode\Core;

defined( 'ABSPATH' ) || exit;

abstract class Module {

	/** Unique id, e.g. "meta". Also the settings key. */
	abstract public function id(): string;

	/** Human readable name (translatable). */
	abstract public function label(): string;

	/** One sentence for the module overview (translatable). */
	public function description(): string {
		return '';
	}

	public function default_enabled(): bool {
		return true;
	}

	/** Internal modules (e.g. the Yoast takeover) are always on and appear neither in the module list nor in the menu. */
	public function hidden(): bool {
		return false;
	}

	/** Add all hooks. Only called when the module is enabled. */
	abstract public function register(): void;

	/**
	 * Settings fields. Each field:
	 * array( 'key' => 'string', 'label' => '', 'type' => 'text|textarea|checkbox|select|number|url|email|list',
	 *        'default' => mixed, 'options' => array( value => label ), 'description' => '' )
	 * Type "list" is a textarea with one entry per line, stored as array of strings.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function settings_fields(): array {
		return array();
	}

	/**
	 * Meta box fields on posts/pages. Each field:
	 * array( 'key' => '_geode_xyz', 'label' => '', 'type' => 'text|textarea|checkbox|select|url|number|json',
	 *        'section' => 'search|social|schema|advanced', 'options' => array(), 'description' => '',
	 *        'placeholder' => '' )
	 * Core registers each key with register_post_meta (show_in_rest) and saves it through Store.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function post_fields(): array {
		return array();
	}

	/**
	 * Abilities for AI agents and REST. Keyed by ability name ("geode/..."). Each entry:
	 * array(
	 *   'label' => '', 'description' => '',
	 *   'readonly' => bool, 'destructive' => bool, 'idempotent' => bool,
	 *   'open_world' => bool,                            // contacts an external service (MCP annotation openWorldHint)
	 *   'capability' => string,                          // default geode_edit_seo
	 *   'input'  => array( property => JSON schema ),   // properties only; object wrapper is added by core
	 *   'required' => array( property names ),
	 *   'output' => array( JSON schema ),                // optional
	 *   'execute' => callable( array $input, bool $dry_run ): array|\WP_Error
	 * )
	 * Write abilities automatically get a "dry_run" input that defaults to TRUE.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public function abilities(): array {
		return array();
	}

	/**
	 * Optional custom admin page. Return false to use the generic settings form.
	 * Echo the page body (core prints the wrapper and title).
	 */
	public function render_admin_page(): bool {
		return false;
	}

	/**
	 * Capability to SEE the module page. Saving settings always needs geode_manage;
	 * pages with editorial tools (e.g. bulk edit) may return geode_edit_seo.
	 */
	public function admin_capability(): string {
		return Installer::CAP_MANAGE;
	}

	/** Shortcut: read a setting of this module. */
	protected function setting( string $key, $default = null ) {
		return Settings::get( $this->id(), $key, $default );
	}
}
