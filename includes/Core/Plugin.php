<?php
/**
 * Bootstrap: loads settings, modules, head output, abilities, the MCP server and admin.
 *
 * @package Geode
 */

namespace Geode\Core;

defined( 'ABSPATH' ) || exit;

final class Plugin {

	/** @var Plugin|null */
	private static $instance = null;

	/** @var Module[] All known modules, keyed by id. */
	private $modules = array();

	/** @var Module[] Enabled modules, keyed by id. */
	private $active = array();

	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public static function boot(): void {
		self::instance()->setup();
	}

	private function setup(): void {
		// No load_plugin_textdomain(): WordPress loads the translations of plugins from wordpress.org by itself.
		$this->load_modules();

		// After the modules: pending setup (tables, rewrite rules) must reach every active module.
		Installer::maybe_upgrade();

		Head::init();
		PostFields::init();
		Abilities::init();
		\Geode\Mcp\Server::init();
		Conflicts::init();

		if ( is_admin() ) {
			\Geode\Admin\Admin::init();
			\Geode\Admin\Metabox::init();
		}

		/**
		 * Fires after GEODE has loaded all modules. Add-ons (e.g. GEODE Pro) hook in here.
		 *
		 * @param Plugin $plugin
		 */
		do_action( 'geode/loaded', $this );
	}

	private function load_modules(): void {
		/**
		 * Module classes, keyed by module id. Add-ons may add their own.
		 *
		 * @param array<string,string> $classes
		 */
		$classes = apply_filters(
			'geode/modules',
			array(
				'meta'        => \Geode\Modules\Meta\Meta::class,
				'schema'      => \Geode\Modules\Schema\Schema::class,
				'sitemaps'    => \Geode\Modules\Sitemaps\Sitemaps::class,
				'files'       => \Geode\Modules\Files\Files::class,
				'redirects'   => \Geode\Modules\Redirects\Redirects::class,
				'maintenance' => \Geode\Modules\Maintenance\Maintenance::class,
				'indexnow'    => \Geode\Modules\IndexNow\IndexNow::class,
				'connections' => \Geode\Modules\Connections\Connections::class,
				'breadcrumbs' => \Geode\Modules\Breadcrumbs\Breadcrumbs::class,
				'crawl'       => \Geode\Modules\Crawl\Crawl::class,
				'analysis'    => \Geode\Modules\Analysis\Analysis::class,
				'tools'       => \Geode\Modules\Tools\Tools::class,
				'yoast'       => \Geode\Modules\Yoast\Yoast::class,
				'rankmath'    => \Geode\Modules\RankMath\RankMath::class,
			)
		);

		foreach ( $classes as $id => $class ) {
			if ( ! class_exists( $class ) ) {
				continue;
			}
			$module = new $class();
			if ( ! $module instanceof Module ) {
				continue;
			}
			$this->modules[ $id ] = $module;
			if ( $module->hidden() || Settings::module_enabled( $id, $module->default_enabled() ) ) {
				$this->active[ $id ] = $module;
				$module->register();
			}
		}
	}

	/** @return Module[] */
	public function modules(): array {
		return $this->modules;
	}

	/** @return Module[] */
	public function active_modules(): array {
		return $this->active;
	}

	public function module( string $id ): ?Module {
		return $this->modules[ $id ] ?? null;
	}

	public function is_active( string $id ): bool {
		return isset( $this->active[ $id ] );
	}
}
