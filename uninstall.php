<?php
/**
 * Uninstall: remove settings, caches, queues, scheduled events, tables and capabilities.
 * Post and term meta (_geode_*) is kept on purpose, so reinstalling does not lose SEO data.
 *
 * @package Geode
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

// Application password that GEODE created for AI access (option geode_mcp_access): delete it before the option goes.
$geode_access = get_option( 'geode_mcp_access' );
if ( is_array( $geode_access ) && ! empty( $geode_access['user_id'] ) && ! empty( $geode_access['uuid'] ) && class_exists( 'WP_Application_Passwords' ) ) {
	WP_Application_Passwords::delete_application_password( (int) $geode_access['user_id'], (string) $geode_access['uuid'] );
}

// All options and transients of GEODE (geode_settings, geode_db_version, geode_cache_*, geode_indexnow_* ...).
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'geode\_%' OR option_name LIKE '\_transient\_geode\_%' OR option_name LIKE '\_transient\_timeout\_geode\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one-time cleanup on uninstall, no user input.

// Scheduled events of all modules (hooks named geode_*).
$geode_crons = _get_cron_array();
if ( is_array( $geode_crons ) ) {
	foreach ( $geode_crons as $geode_events ) {
		foreach ( array_keys( (array) $geode_events ) as $geode_hook ) {
			if ( 0 === strpos( (string) $geode_hook, 'geode_' ) ) {
				wp_clear_scheduled_hook( $geode_hook );
			}
		}
	}
}

// Per-user state (hidden notice about other SEO plugins, first steps seen).
delete_metadata( 'user', 0, 'geode_conflicts_dismissed', '', true );
delete_metadata( 'user', 0, 'geode_setup_seen', '', true );

foreach ( array( 'geode_changelog', 'geode_redirects', 'geode_404' ) as $geode_table ) {
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . $geode_table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.DirectDatabaseQuery.SchemaChange -- removes the plugin's own tables on uninstall.
}

foreach ( array( 'administrator', 'editor' ) as $geode_role_name ) {
	$geode_role = get_role( $geode_role_name );
	if ( $geode_role ) {
		$geode_role->remove_cap( 'geode_manage' );
		$geode_role->remove_cap( 'geode_edit_seo' );
	}
}
remove_role( 'geode_ai' );
