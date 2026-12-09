<?php
/**
 * Pure helpers for redirect rules: status codes, cleaning of sources and targets,
 * lookup keys, hashes and regular expressions. No database access.
 *
 * Conventions:
 * - Plain sources are stored as paths relative to the site's home URL ("/old-page/?a=1").
 * - Relative targets are stored relative to the home URL and resolved at redirect time,
 *   so a domain move keeps all rules working.
 * - Lookups compare a "key": decoded path, single slashes, no trailing slash, lower case.
 *
 * @package Geode
 */

namespace Geode\Modules\Redirects;

defined( 'ABSPATH' ) || exit;

final class Rules {

	/** Allowed status codes. */
	const STATUSES = array( 301, 302, 307, 308, 410, 451 );

	/** Status codes answered without a target (theme's 404 template with this status). */
	const WITHOUT_TARGET = array( 410, 451 );

	/** Maximum length of sources and targets. */
	const MAX_LENGTH = 2000;

	/** @return array<int,string> status => label */
	public static function status_labels(): array {
		return array(
			301 => __( '301 Moved permanently', 'geode' ),
			302 => __( '302 Found (temporary)', 'geode' ),
			307 => __( '307 Temporary redirect', 'geode' ),
			308 => __( '308 Permanent redirect', 'geode' ),
			410 => __( '410 Gone (deleted)', 'geode' ),
			451 => __( '451 Unavailable for legal reasons', 'geode' ),
		);
	}

	public static function needs_target( int $status ): bool {
		return ! in_array( $status, self::WITHOUT_TARGET, true );
	}

	/**
	 * Home URL from the option, not from home_url(): language plugins filter home_url()
	 * per request, redirects must not depend on the language of the current page.
	 */
	public static function home(): string {
		return rtrim( (string) get_option( 'home' ), '/' );
	}

	/** Path of the home URL without trailing slash: "" for root installs, "/blog" for sub directories. */
	public static function home_path(): string {
		return rtrim( (string) wp_parse_url( self::home(), PHP_URL_PATH ), '/' );
	}

	public static function home_host(): string {
		return strtolower( (string) wp_parse_url( self::home(), PHP_URL_HOST ) );
	}

	/** Same host as the site, "www." ignored. */
	public static function is_own_host( string $host ): bool {
		$host = strtolower( $host );
		$home = self::home_host();
		if ( '' === $host || '' === $home ) {
			return false;
		}
		return preg_replace( '/^www\./', '', $host ) === preg_replace( '/^www\./', '', $home );
	}

	/** Remove the home path ("/blog") from the start of a path, if present. */
	public static function strip_home_path( string $path ): string {
		$home = self::home_path();
		if ( '' === $home ) {
			return $path;
		}
		$lower_path = strtolower( $path );
		$lower_home = strtolower( $home );
		if ( $lower_path === $lower_home ) {
			return '/';
		}
		if ( 0 === strpos( $lower_path, $lower_home . '/' ) ) {
			return substr( $path, strlen( $home ) );
		}
		return $path;
	}

	/**
	 * Split a path or URL into array( path, query ). The fragment is removed.
	 *
	 * @return array{0:string,1:string}
	 */
	public static function split( string $url ): array {
		$hash = strpos( $url, '#' );
		if ( false !== $hash ) {
			$url = substr( $url, 0, $hash );
		}
		$parts = explode( '?', $url, 2 );
		return array( $parts[0], isset( $parts[1] ) ? $parts[1] : '' );
	}

	/**
	 * Path and query of a URL on this site, relative to the home URL ("/page/?a=1").
	 * Relative input is taken as relative to the home URL. Returns null for other hosts
	 * and for addresses outside the WordPress installation.
	 */
	public static function internal_path( string $url ): ?string {
		$url = trim( $url );
		if ( 0 === strpos( $url, '//' ) ) {
			return null;
		}
		$hash = strpos( $url, '#' );
		if ( false !== $hash ) {
			$url = substr( $url, 0, $hash );
		}
		if ( preg_match( '#^[a-z][a-z0-9+.\-]*://#i', $url ) ) {
			$parts = wp_parse_url( $url );
			if ( ! is_array( $parts ) || empty( $parts['host'] ) || ! self::is_own_host( (string) $parts['host'] ) ) {
				return null;
			}
			$path  = isset( $parts['path'] ) && '' !== $parts['path'] ? (string) $parts['path'] : '/';
			$query = isset( $parts['query'] ) ? (string) $parts['query'] : '';
			$home  = self::home_path();
			if ( '' !== $home ) {
				$lower = strtolower( $path );
				if ( strtolower( $home ) !== $lower && 0 !== strpos( $lower, strtolower( $home ) . '/' ) ) {
					return null;
				}
			}
		} else {
			list( $path, $query ) = self::split( $url );
		}
		if ( '' === $path || '/' !== $path[0] ) {
			$path = '/' . $path;
		}
		$path = self::strip_home_path( $path );
		return '' !== $query ? $path . '?' . $query : $path;
	}

	/**
	 * Comparable key of a path: decoded, leading slash, no duplicate or trailing slashes, lower case.
	 * With a query string, the parameters are sorted and appended.
	 */
	public static function key( string $path, string $query = '' ): string {
		$path = rawurldecode( $path );
		$path = '/' . ltrim( $path, '/' );
		$path = (string) preg_replace( '#/{2,}#', '/', $path );
		if ( '/' !== $path ) {
			$path = rtrim( $path, '/' );
		}
		$key = self::lower( $path );
		if ( '' !== $query ) {
			$params = array_filter( array_map( 'trim', explode( '&', $query ) ), 'strlen' );
			sort( $params );
			if ( $params ) {
				$key .= '?' . self::lower( rawurldecode( implode( '&', $params ) ) );
			}
		}
		return $key;
	}

	public static function lower( string $text ): string {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
	}

	/** Short hash of a key for the cached index (48 bits, collisions are verified on lookup). */
	public static function fingerprint( string $key ): string {
		return substr( md5( $key ), 0, 12 );
	}

	/** Unique hash of a rule source (column source_hash). Plain sources hash their key incl. query. */
	public static function source_hash( string $source, bool $is_regex ): string {
		if ( $is_regex ) {
			return md5( 'regex|' . $source );
		}
		list( $path, $query ) = self::split( $source );
		return md5( 'path|' . self::key( $path, $query ) );
	}

	/** Lookup key (path only) of a plain source. */
	public static function source_key( string $source ): string {
		list( $path ) = self::split( $source );
		return self::key( $path );
	}

	/**
	 * Lookup key (path only) of an internal target. Empty for external targets, empty targets
	 * and regex targets with placeholders ($1).
	 */
	public static function target_key( string $target, bool $is_regex ): string {
		if ( '' === $target || ( $is_regex && preg_match( '/\$\d/', $target ) ) ) {
			return '';
		}
		$internal = self::internal_path( $target );
		if ( null === $internal ) {
			return '';
		}
		list( $path ) = self::split( $internal );
		return self::key( $path );
	}

	/** Hash for the target_hash column (finds X -> A when A is redirected). */
	public static function target_hash( string $target, bool $is_regex ): string {
		$key = self::target_key( $target, $is_regex );
		return '' === $key ? '' : md5( $key );
	}

	/**
	 * Clean a source as entered.
	 *
	 * @return string|\WP_Error Plain: path relative to the site. Regex: the pattern.
	 */
	public static function clean_source( string $source, bool $is_regex ) {
		$source = trim( self::strip_controls( $source ) );
		if ( '' === $source ) {
			return new \WP_Error( 'geode_redirect_source', __( 'The source is empty.', 'geode' ) );
		}
		if ( strlen( $source ) > self::MAX_LENGTH ) {
			return new \WP_Error( 'geode_redirect_source', __( 'The source is too long.', 'geode' ) );
		}
		if ( $is_regex ) {
			if ( ! self::regex_valid( $source ) ) {
				return new \WP_Error( 'geode_redirect_regex', __( 'The regular expression is invalid.', 'geode' ) );
			}
			return $source;
		}
		$path = self::internal_path( $source );
		if ( null === $path ) {
			return new \WP_Error( 'geode_redirect_source', __( 'The source must be an address on this website.', 'geode' ) );
		}
		list( $p, $query ) = self::split( $path );
		$p = (string) preg_replace( '#/{2,}#', '/', $p );
		return '' !== $query ? $p . '?' . $query : $p;
	}

	/**
	 * Clean a target as entered. Own absolute URLs become relative.
	 *
	 * @return string|\WP_Error Empty string for 410/451.
	 */
	public static function clean_target( string $target, int $status, bool $is_regex ) {
		if ( ! self::needs_target( $status ) ) {
			return '';
		}
		$target = trim( self::strip_controls( $target ) );
		if ( '' === $target ) {
			return new \WP_Error( 'geode_redirect_target', __( 'A target is required for this status code.', 'geode' ) );
		}
		if ( strlen( $target ) > self::MAX_LENGTH ) {
			return new \WP_Error( 'geode_redirect_target', __( 'The target is too long.', 'geode' ) );
		}
		if ( 0 === strpos( $target, '//' ) ) {
			return new \WP_Error( 'geode_redirect_target', __( 'Enter the target as a path ("/new-page/") or as a full URL starting with https://.', 'geode' ) );
		}
		// Keep a fragment ("#section"): browsers carry it through the redirect.
		$fragment = '';
		$hash     = strpos( $target, '#' );
		if ( false !== $hash ) {
			$fragment = esc_url_raw( substr( $target, $hash ) );
			$target   = substr( $target, 0, $hash );
		}
		if ( '' === $target ) {
			return new \WP_Error( 'geode_redirect_target', __( 'A target is required for this status code.', 'geode' ) );
		}
		if ( preg_match( '#^([a-z][a-z0-9+.\-]*):#i', $target, $m ) ) {
			if ( ! in_array( strtolower( $m[1] ), array( 'http', 'https' ), true ) ) {
				return new \WP_Error( 'geode_redirect_target', __( 'Only http and https targets are allowed.', 'geode' ) );
			}
			$clean = esc_url_raw( $target, array( 'http', 'https' ) );
			if ( '' === $clean || ! wp_parse_url( $clean, PHP_URL_HOST ) ) {
				return new \WP_Error( 'geode_redirect_target', __( 'The target URL is invalid.', 'geode' ) );
			}
			$internal = self::internal_path( $clean );
			return ( null !== $internal ? $internal : $clean ) . $fragment;
		}
		$clean = esc_url_raw( (string) self::internal_path( $target ) );
		if ( '' === $clean ) {
			return new \WP_Error( 'geode_redirect_target', __( 'The target is invalid.', 'geode' ) );
		}
		return $clean . $fragment;
	}

	/**
	 * Absolute URL of a stored target. Relative targets are resolved against the home URL,
	 * so they can never point to another host (leading slashes are collapsed).
	 */
	public static function absolute( string $target ): string {
		if ( '' === $target ) {
			return '';
		}
		if ( preg_match( '#^https?://#i', $target ) ) {
			return $target;
		}
		$target = str_replace( '\\', '/', $target );
		return self::home() . '/' . ltrim( $target, '/' );
	}

	/**
	 * Compile a stored pattern. The delimiter is the control character \x01, which cannot occur
	 * in a cleaned pattern, so slashes and other characters in the pattern need no escaping.
	 * Matching is case-insensitive like the plain rules.
	 */
	public static function compile( string $pattern ): string {
		return "\x01" . $pattern . "\x01i";
	}

	public static function regex_valid( string $pattern ): bool {
		return false !== @preg_match( self::compile( $pattern ), '' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	}

	/** Test a pattern against a subject. Returns the matches or null. */
	public static function regex_match( string $pattern, string $subject ): ?array {
		$matches = array();
		$result  = @preg_match( self::compile( $pattern ), $subject, $matches ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		return 1 === $result ? $matches : null;
	}

	/** Replace $1 ... $99 in a target with the groups of a regex match. */
	public static function substitute( string $target, array $matches ): string {
		return (string) preg_replace_callback(
			'/\$(\d{1,2})/',
			static function ( $m ) use ( $matches ) {
				$i = (int) $m[1];
				return isset( $matches[ $i ] ) ? (string) $matches[ $i ] : '';
			},
			$target
		);
	}

	/** Add a query string to a URL that has none (keeps a fragment at the end). */
	public static function append_query( string $url, string $query ): string {
		if ( '' === $query || false !== strpos( $url, '?' ) ) {
			return $url;
		}
		$fragment = '';
		$hash     = strpos( $url, '#' );
		if ( false !== $hash ) {
			$fragment = substr( $url, $hash );
			$url      = substr( $url, 0, $hash );
		}
		return $url . '?' . $query . $fragment;
	}

	/** Remove control characters and invalid UTF-8. */
	public static function strip_controls( string $text ): string {
		return (string) preg_replace( '/[\x00-\x1F\x7F]/', '', wp_check_invalid_utf8( $text, true ) );
	}

	public static function truncate( string $text, int $length ): string {
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $text, 0, $length, 'UTF-8' );
		}
		return substr( $text, 0, $length );
	}

	/** Interpret CSV and form values like "1", "yes", "true", "regex". */
	public static function truthy( $value ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}
		return in_array( strtolower( trim( (string) $value ) ), array( '1', 'true', 'yes', 'y', 'x', 'on', 'regex', 'ja' ), true );
	}
}
