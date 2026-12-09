<?php
/**
 * Reads the IDs and addresses of analytics services from what the admin pastes (1.3.0): the whole snippet a service
 * shows, or only the ID or address. Only the structured values leave this class; the pasted text is never stored.
 *
 * - Google Analytics 4: measurement ID G-… (Google tag, gtag.js).
 * - Google Tag Manager: container ID GTM-… (head snippet and noscript snippet).
 * - Google Ads: ID of the Google tag AW-… (also from an event snippet with send_to "AW-…/label").
 * - Matomo: Matomo URL (var u="…"), tracker address (setTrackerUrl, also a full address behind a proxy), site ID
 *   (setSiteId), script address (g.src, e.g. cdn.matomo.cloud for Matomo Cloud) and disableCookies.
 *   https://developer.matomo.org/guides/tracking-javascript-guide,
 *   https://matomo.org/faq/how-to-install/set-up-a-tracker-proxy-on-your-domain/
 *
 * @package Geode
 */

namespace Geode\Modules\Connections;

defined( 'ABSPATH' ) || exit;

final class Snippets {

	/** ID patterns per service (case-insensitive, stored in upper case). */
	const PATTERNS = array(
		'ga4'        => '/(?<![A-Z0-9-])G-[A-Z0-9]{4,20}(?![A-Z0-9])/i',
		'gtm'        => '/(?<![A-Z0-9-])GTM-[A-Z0-9]{4,12}(?![A-Z0-9])/i',
		'google_ads' => '/(?<![A-Z0-9-])AW-[0-9]{6,15}(?![0-9])/i',
	);

	/** Examples for messages and placeholders. */
	const EXAMPLES = array(
		'ga4'        => 'G-XXXXXXXXXX',
		'gtm'        => 'GTM-XXXXXXX',
		'google_ads' => 'AW-123456789',
	);

	/** Tags and attributes kept while a pasted snippet is read (wp_kses()). Nothing of the text is stored or printed. */
	const TAGS = array(
		'script'   => array(
			'src'   => true,
			'async' => true,
			'defer' => true,
			'id'    => true,
			'type'  => true,
		),
		'noscript' => array(),
		'iframe'   => array(
			'src'    => true,
			'height' => true,
			'width'  => true,
		),
	);

	const MAX_INPUT = 5000;

	/** Default file names of the Matomo tracker and script. */
	const MATOMO_TRACKER = 'matomo.php';
	const MATOMO_SCRIPT  = 'matomo.js';

	/**
	 * The ID of a Google service in a pasted text (snippet or ID), in upper case, or ''.
	 *
	 * @param string $service ga4, gtm or google_ads.
	 * @param string $text    Snippet after wp_kses() with TAGS, or the ID.
	 */
	public static function id( string $service, string $text ): string {
		if ( ! isset( self::PATTERNS[ $service ] ) ) {
			return '';
		}
		$text = html_entity_decode( substr( $text, 0, self::MAX_INPUT ), ENT_QUOTES, 'UTF-8' );
		return preg_match( self::PATTERNS[ $service ], $text, $match ) ? strtoupper( $match[0] ) : '';
	}

	/**
	 * Read the Matomo tracking code (or only the Matomo URL).
	 *
	 * @param string $input Text after wp_kses() with TAGS.
	 * @return array{url:string,site_id:string,script:string,no_cookies:bool}|\WP_Error url is the Matomo URL (ends with /)
	 *         or a full tracker address (ends with .php); script is '' when it is the Matomo URL plus matomo.js.
	 */
	public static function matomo( string $input ) {
		$input = trim( html_entity_decode( substr( $input, 0, self::MAX_INPUT ), ENT_QUOTES, 'UTF-8' ) );
		if ( '' === $input ) {
			return new \WP_Error( 'geode_matomo_empty', __( 'GEODE found no Matomo tracking code and no Matomo URL in the pasted text.', 'geode' ) );
		}
		if ( preg_match( '/\b_mtm\b|container_[A-Za-z0-9]+\.js/', $input ) ) {
			return new \WP_Error( 'geode_matomo_tag_manager', __( 'This is the code of a Matomo Tag Manager container. GEODE needs the JavaScript tracking code of Matomo (with _paq).', 'geode' ) );
		}
		$result = array(
			'url'        => '',
			'site_id'    => '',
			'script'     => '',
			'no_cookies' => (bool) preg_match( '/([\'"])disableCookies\1/', $input ),
		);

		if ( ! preg_match( '/_paq|setTrackerUrl|setSiteId/', $input ) ) {
			// Only an address (one word).
			if ( preg_match( '/\s/', $input ) ) {
				return new \WP_Error( 'geode_matomo_unknown', __( 'GEODE found no Matomo tracking code and no Matomo URL in the pasted text.', 'geode' ) );
			}
			$url = Plausible::clean_url( $input );
			if ( '' === $url ) {
				return new \WP_Error( 'geode_matomo_url', __( 'No valid Matomo URL found. It must start with https://, http:// or /.', 'geode' ) );
			}
			$result['url'] = self::is_tracker( $url ) ? $url : trailingslashit( $url );
			return $result;
		}

		// var u="//stats.example.com/"; (the Matomo URL), then setTrackerUrl with u+'matomo.php' or a full address.
		$base = preg_match( '/\bvar\s+u\s*=\s*([\'"])(.*?)\1/', $input, $match ) ? Plausible::clean_url( $match[2] ) : '';
		$url  = '';
		if ( preg_match( '/([\'"])setTrackerUrl\1\s*,\s*(u\s*\+\s*)?([\'"])(.*?)\3/', $input, $match ) ) {
			if ( '' !== $match[2] ) {
				$file = $match[4];
				$url  = '' === $base ? '' : ( self::MATOMO_TRACKER === $file ? trailingslashit( $base ) : Plausible::clean_url( trailingslashit( $base ) . $file ) );
			} else {
				$url = Plausible::clean_url( $match[4] );
			}
		} elseif ( '' !== $base ) {
			$url = trailingslashit( $base );
		}
		if ( '' === $url ) {
			return new \WP_Error( 'geode_matomo_url', __( 'No valid Matomo URL found. It must start with https://, http:// or /.', 'geode' ) );
		}
		$result['url'] = $url;

		if ( preg_match( '/([\'"])setSiteId\1\s*,\s*([\'"]?)(\d{1,10})\2/', $input, $match ) ) {
			$result['site_id'] = $match[3];
		}

		// g.src='https://cdn.matomo.cloud/example.matomo.cloud/matomo.js' or g.src=u+'matomo.js'.
		$script = '';
		if ( preg_match( '/\.src\s*=\s*u\s*\+\s*([\'"])(.*?)\1/', $input, $match ) && '' !== $base ) {
			$script = Plausible::clean_url( trailingslashit( $base ) . $match[2] );
		} elseif ( preg_match( '/\.src\s*=\s*([\'"])(.*?)\1/', $input, $match ) ) {
			$script = Plausible::clean_url( $match[2] );
		}
		if ( '' !== $script && self::default_script( $url ) !== $script ) {
			$result['script'] = $script;
		}
		return $result;
	}

	/** A Matomo address that is the tracker itself (ends with .php, e.g. matomo.php or a proxy script). */
	public static function is_tracker( string $url ): bool {
		return (bool) preg_match( '/\.php(\?.*)?$/i', $url );
	}

	/** Address of the tracker: the Matomo URL plus matomo.php, or the address itself if it is the tracker. */
	public static function tracker( string $url ): string {
		return self::is_tracker( $url ) ? $url : trailingslashit( $url ) . self::MATOMO_TRACKER;
	}

	/** Address of matomo.js when no script address is set: next to the tracker. */
	public static function default_script( string $url ): string {
		if ( self::is_tracker( $url ) ) {
			$path = explode( '?', $url, 2 )[0];
			return substr( $path, 0, (int) strrpos( $path, '/' ) + 1 ) . self::MATOMO_SCRIPT;
		}
		return trailingslashit( $url ) . self::MATOMO_SCRIPT;
	}

	/** A Matomo site ID: digits only, or ''. */
	public static function site_id( $value ): string {
		$value = trim( is_scalar( $value ) ? (string) $value : '' );
		return preg_match( '/^\d{1,10}$/', $value ) ? ltrim( $value, '0' ) : '';
	}
}
