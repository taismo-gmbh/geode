<?php
/**
 * Plugin Name:       GEODE – SEO & GEO by taismo
 * Description:       SEO and AI visibility in one clean graph: meta data, structured data, sitemaps, robots.txt, llms.txt and redirects. Built to be used by humans and by AI agents alike.
 * Version:           1.3.0
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Author:            taismo
 * Author URI:        https://taismo.de/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       geode
 */

defined( 'ABSPATH' ) || exit;

define( 'GEODE_VERSION', '1.3.0' );
define( 'GEODE_FILE', __FILE__ );
define( 'GEODE_DIR', plugin_dir_path( __FILE__ ) );
define( 'GEODE_URL', plugin_dir_url( __FILE__ ) );

spl_autoload_register(
	static function ( $class ) {
		if ( 0 !== strpos( $class, 'Geode\\' ) ) {
			return;
		}
		$relative = str_replace( '\\', '/', substr( $class, 6 ) );
		$file     = GEODE_DIR . 'includes/' . $relative . '.php';
		if ( is_readable( $file ) ) {
			require $file;
		}
	}
);

register_activation_hook( __FILE__, array( 'Geode\\Core\\Installer', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Geode\\Core\\Installer', 'deactivate' ) );

add_action( 'plugins_loaded', array( 'Geode\\Core\\Plugin', 'boot' ) );
