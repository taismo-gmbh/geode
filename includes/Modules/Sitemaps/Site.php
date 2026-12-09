<?php
/**
 * Small facts about the installation that the file modules need: where the web root is,
 * whether a physical file shadows a virtual one, whether pretty permalinks are on,
 * and whether the GEODE credit may be printed.
 *
 * Shared by the sitemaps, files and indexnow modules. Candidate for the core.
 *
 * @package Geode
 */

namespace Geode\Modules\Sitemaps;

use Geode\Core\Settings;

defined( 'ABSPATH' ) || exit;

final class Site {

	const CREDIT_NAME   = 'GEODE – SEO & GEO by taismo';
	const CREDIT_URL    = 'https://taismo.de/en/geode/';
	const CREDIT_URL_DE = 'https://taismo.de/geode/';

	/** Plugin page in the language of the site: German sites get the German page, all others the English one. */
	public static function credit_url(): string {
		return 0 === strpos( (string) get_locale(), 'de' ) ? self::CREDIT_URL_DE : self::CREDIT_URL;
	}

	/** Absolute path of the directory that serves the home URL, with trailing slash. */
	public static function home_path(): string {
		if ( ! function_exists( 'get_home_path' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$path = (string) get_home_path();
		if ( '' === trim( $path, '/\\' ) ) {
			$path = ABSPATH;
		}
		return trailingslashit( $path );
	}

	/** True if a real file with this name exists in the web root (the server then never asks WordPress). */
	public static function physical_file( string $name ): bool {
		return file_exists( self::home_path() . ltrim( $name, '/' ) );
	}

	/** robots.txt and llms.txt only work at the domain root. */
	public static function is_root_install(): bool {
		$path = (string) wp_parse_url( home_url(), PHP_URL_PATH );
		return '' === trim( $path, '/' );
	}

	public static function pretty_permalinks(): bool {
		return '' !== (string) get_option( 'permalink_structure' );
	}

	/** Same switch as the head comment (filter geode/credit). */
	public static function credit(): bool {
		return \Geode\Core\Head::credit();
	}
}
