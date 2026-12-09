<?php
/**
 * Activation, database tables, capabilities and the "AI access" role.
 *
 * @package Geode
 */

namespace Geode\Core;

defined( 'ABSPATH' ) || exit;

final class Installer {

	const DB_VERSION        = '1';
	const DB_VERSION_OPTION = 'geode_db_version';

	/** Capability to change plugin settings. */
	const CAP_MANAGE = 'geode_manage';

	/** Capability to edit SEO data of posts, terms and redirects (no content editing needed). */
	const CAP_EDIT = 'geode_edit_seo';

	/** Role for AI agents: SEO data only, no content, no plugins, no users. */
	const AI_ROLE = 'geode_ai';

	/** Option flag: run module setup (tables, rewrite rules) on the next request, after all modules are loaded. */
	const SETUP_FLAG = 'geode_needs_setup';

	/**
	 * Activation hook. Runs before the plugin has booted, so modules are not loaded yet:
	 * only core work here, module setup follows on the next request (see run_pending_setup()).
	 */
	public static function activate(): void {
		self::create_tables();
		self::add_caps();
		update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
		self::request_setup();
	}

	public static function deactivate(): void {
		do_action( 'geode/deactivate' );
		// Our rules are still registered during this request; deleting forces WordPress to rebuild without them.
		delete_option( 'rewrite_rules' );
	}

	/** Called after modules are loaded. */
	public static function maybe_upgrade(): void {
		if ( get_option( self::DB_VERSION_OPTION ) !== self::DB_VERSION ) {
			self::activate();
		}
		if ( get_option( self::SETUP_FLAG ) ) {
			add_action( 'init', array( __CLASS__, 'run_pending_setup' ), 99 );
		}
	}

	/** Ask for module setup and a rewrite flush on the next request (activation, module switched on/off). */
	public static function request_setup(): void {
		update_option( self::SETUP_FLAG, 1, false );
	}

	public static function run_pending_setup(): void {
		delete_option( self::SETUP_FLAG );
		/** Modules create their own tables here. Their rewrite rules are registered by now (init < 99). */
		do_action( 'geode/activate' );
		flush_rewrite_rules( false );
	}

	private static function create_tables(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		$table   = Changelog::table();
		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				created_at datetime NOT NULL,
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				source varchar(20) NOT NULL DEFAULT '',
				object_type varchar(20) NOT NULL DEFAULT '',
				object_id bigint(20) unsigned NOT NULL DEFAULT 0,
				field varchar(191) NOT NULL DEFAULT '',
				value_before longtext NULL,
				value_after longtext NULL,
				reverted_at datetime NULL,
				PRIMARY KEY  (id),
				KEY object (object_type,object_id),
				KEY created_at (created_at)
			) {$charset};"
		);
	}

	private static function add_caps(): void {
		$admin = get_role( 'administrator' );
		if ( $admin ) {
			$admin->add_cap( self::CAP_MANAGE );
			$admin->add_cap( self::CAP_EDIT );
		}
		$editor = get_role( 'editor' );
		if ( $editor ) {
			$editor->add_cap( self::CAP_EDIT );
		}
		self::ensure_ai_role();
	}

	/** The role for AI agents (created on activation; again here if it was removed). */
	public static function ensure_ai_role(): void {
		if ( ! get_role( self::AI_ROLE ) ) {
			add_role(
				self::AI_ROLE,
				__( 'GEODE AI access', 'geode' ),
				array(
					'read'         => true,
					self::CAP_EDIT => true,
				)
			);
		}
	}

	/** Called from uninstall.php. */
	public static function remove_caps(): void {
		foreach ( array( 'administrator', 'editor' ) as $role_name ) {
			$role = get_role( $role_name );
			if ( $role ) {
				$role->remove_cap( self::CAP_MANAGE );
				$role->remove_cap( self::CAP_EDIT );
			}
		}
		remove_role( self::AI_ROLE );
	}
}
