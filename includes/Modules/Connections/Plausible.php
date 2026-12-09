<?php
/**
 * Plausible Analytics in the connections module (1.2.0).
 *
 * The admin pastes the snippet Plausible shows, or only the script address or the domain. GEODE reads it into
 * settings (script address, script version, domain, endpoint; the text itself is not stored) and adds the script in
 * the frontend with wp_enqueue_script() (strategy defer) and an inline script placed before it (wp_add_inline_script()).
 *
 * Two versions of the Plausible script (https://plausible.io/docs/script-update-guide, October 2025):
 * - "init": one script per site (https://plausible.io/js/pa-XXXX.js), options through plausible.init({ ... }) such as
 *   endpoint, outboundLinks and fileDownloads (https://plausible.io/docs/script-extensions). These options win over the
 *   switches in the Plausible site settings, so GEODE only sends the switches that are on.
 * - "legacy": script.js with data-domain (and data-api for a proxy); optional measurements are extensions in the file
 *   name (script.outbound-links.file-downloads.js). Other extensions (hash, tagged-events ...) stay as entered.
 * 404 pages: event "404" with the path as property "path" (document.location.pathname, never the query string), as the
 * official WordPress plugin of Plausible sends it.
 *
 * Never printed in the admin area, in feeds, previews and embeds, for logged-in users who can edit posts (setting
 * plausible_exclude_editors, default on) and while the official plugin "Plausible Analytics" is active: all its
 * versions define PLAUSIBLE_ANALYTICS_PLUGIN_FILE (1.x in config/constants.php, 2.x in plausible-analytics.php).
 * Filters: geode/plausible/enabled, geode/plausible/init_options, geode/plausible/script_attributes.
 *
 * @package Geode
 */

namespace Geode\Modules\Connections;

use Geode\Admin\Admin;
use Geode\Core\Installer;
use Geode\Core\Settings;
use Geode\Core\Store;

defined( 'ABSPATH' ) || exit;

final class Plausible {

	const HANDLE = 'geode-plausible';

	/** Script of plausible.io for the older version, used when only a domain is entered. */
	const LEGACY_SCRIPT = 'https://plausible.io/js/script.js';

	/** File names of the older script: script.js, plausible.js, each with optional extensions. */
	const LEGACY_NAME = '/^(script|plausible)((?:\.[a-z0-9-]+)*)\.js$/i';

	/** Host names (also IPv4 addresses and punycode), lower case. */
	const HOST = '/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*$/';

	/** Extensions of the older script that GEODE switches itself. */
	const EXT_OUTBOUND  = 'outbound-links';
	const EXT_DOWNLOADS = 'file-downloads';

	/** Switches of the section (checkboxes). */
	const SWITCHES = array( 'plausible_enabled', 'plausible_outbound', 'plausible_downloads', 'plausible_404', 'plausible_exclude_editors' );

	/** Options of plausible.init() that a pasted snippet may contain but GEODE does not take over. */
	const OTHER_OPTIONS = array( 'hashBasedRouting', 'formSubmissions', 'customProperties', 'captureOnLocalhost', 'autoCapturePageviews', 'logging', 'transformRequest' );

	/** Tags and attributes kept while a pasted snippet is read (wp_kses()). Nothing of the text is stored or printed. */
	const SNIPPET_TAGS = array(
		'script' => array(
			'src'         => true,
			'async'       => true,
			'defer'       => true,
			'id'          => true,
			'data-domain' => true,
			'data-api'    => true,
		),
	);

	const MAX_INPUT = 5000;

	/** @var array<string,mixed> Extra attributes of GEODE's script tag on this request (filter wp_script_attributes). */
	private static $attributes = array();

	/* ------------------------------------------------------------------
	 * Settings
	 * ------------------------------------------------------------------ */

	/** Fields of the section, part of Connections::settings_fields() (export, import, undo, uninstall). */
	public static function settings_fields(): array {
		return array(
			array(
				'key'         => 'plausible_enabled',
				'label'       => __( 'Plausible Analytics', 'geode' ),
				'type'        => 'checkbox',
				'default'     => false,
				'description' => __( 'Add the Plausible script to the pages of this site.', 'geode' ),
			),
			array(
				'key'         => 'plausible_script',
				'label'       => __( 'Script address', 'geode' ),
				'type'        => 'url',
				'default'     => '',
				'placeholder' => 'https://plausible.io/js/pa-XXXXXXXX.js',
				'description' => __( 'The address of the script in your snippet. Self-hosted or behind a proxy: your own address.', 'geode' ),
			),
			array(
				'key'         => 'plausible_generation',
				'label'       => __( 'Script version', 'geode' ),
				'type'        => 'select',
				'default'     => 'init',
				'options'     => array(
					'init'   => __( 'Current script with plausible.init() (since October 2025)', 'geode' ),
					'legacy' => __( 'Older script with data-domain (script.js)', 'geode' ),
				),
				'description' => __( 'GEODE recognizes the version in a pasted snippet. Scripts named pa-….js are always the current version.', 'geode' ),
			),
			array(
				'key'         => 'plausible_domain',
				'label'       => __( 'Domain', 'geode' ),
				'type'        => 'text',
				'default'     => '',
				'placeholder' => 'example.com',
				'description' => __( 'The domain of the site as added in Plausible (data-domain). For several dashboards separate them with commas. Empty: the domain of this site.', 'geode' ),
			),
			array(
				'key'         => 'plausible_api',
				'label'       => __( 'Endpoint', 'geode' ),
				'type'        => 'url',
				'default'     => '',
				'placeholder' => '/api/event',
				'description' => __( 'Only for a proxy or a self-hosted instance with its own address for events. Empty: the server the script comes from.', 'geode' ),
			),
			array(
				'key'         => 'plausible_outbound',
				'label'       => __( 'Outbound links', 'geode' ),
				'type'        => 'checkbox',
				'default'     => false,
				'description' => __( 'Count clicks on links to other sites (goal "Outbound Link: Click"). Off: with the current script the setting in your Plausible account applies.', 'geode' ),
			),
			array(
				'key'         => 'plausible_downloads',
				'label'       => __( 'File downloads', 'geode' ),
				'type'        => 'checkbox',
				'default'     => false,
				'description' => __( 'Count clicks on links to files such as PDF or ZIP (goal "File Download"). Off: with the current script the setting in your Plausible account applies.', 'geode' ),
			),
			array(
				'key'         => 'plausible_404',
				'label'       => __( '404 pages', 'geode' ),
				'type'        => 'checkbox',
				'default'     => false,
				'description' => __( 'Send the event "404" with the path as property "path" when a page is not found. Create the goal "404" (custom event) in Plausible.', 'geode' ),
			),
			array(
				'key'         => 'plausible_exclude_editors',
				'label'       => __( 'Leave out editors', 'geode' ),
				'type'        => 'checkbox',
				'default'     => true,
				'description' => __( 'Do not count logged-in users who can edit posts (administrators, editors, authors, contributors).', 'geode' ),
			),
		);
	}

	/* ------------------------------------------------------------------
	 * Frontend
	 * ------------------------------------------------------------------ */

	public static function register_frontend(): void {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	/**
	 * Script address, version, domain, endpoint and switches as GEODE prints them, or null without a valid script
	 * address. Values are checked again here, because an import stores them through the generic field sanitizers.
	 *
	 * @return array{script:string,src:string,generation:string,domain:string,api:string,outbound:bool,downloads:bool,not_found:bool}|null
	 */
	public static function config(): ?array {
		$id     = Connections::ID;
		$script = self::clean_url( (string) Settings::get( $id, 'plausible_script', '' ) );
		if ( '' === $script ) {
			return null;
		}
		$legacy = 'legacy' === Settings::get( $id, 'plausible_generation', 'init' ) && 0 !== strpos( self::file_name( $script ), 'pa-' );
		$config = array(
			'script'     => $script,
			'src'        => $script,
			'generation' => $legacy ? 'legacy' : 'init',
			'domain'     => '',
			'api'        => self::clean_url( (string) Settings::get( $id, 'plausible_api', '' ) ),
			'outbound'   => (bool) Settings::get( $id, 'plausible_outbound', false ),
			'downloads'  => (bool) Settings::get( $id, 'plausible_downloads', false ),
			'not_found'  => (bool) Settings::get( $id, 'plausible_404', false ),
		);
		if ( $legacy ) {
			$domain           = self::clean_domain( (string) Settings::get( $id, 'plausible_domain', '' ) );
			$config['domain'] = '' !== $domain ? $domain : self::site_domain();
			$config['src']    = self::legacy_src( $script, $config['outbound'], $config['downloads'] );
		}
		$config['src'] = self::absolute( $config['src'] );
		return $config;
	}

	/**
	 * GEODE's decision for this request: setting on, the user is not left out, the official plugin is not active.
	 * The filter geode/plausible/enabled gets it and wins. Admin area, feeds, previews and embeds never get the script.
	 */
	public static function enabled(): bool {
		$enabled = (bool) Settings::get( Connections::ID, 'plausible_enabled', false ) && ! self::user_excluded() && ! self::official_plugin_active();
		/**
		 * Filters whether GEODE prints the Plausible script on this request (frontend only).
		 *
		 * @param bool $enabled GEODE's decision: setting on, user not left out, official plugin not active.
		 */
		return (bool) apply_filters( 'geode/plausible/enabled', $enabled );
	}

	/** The official plugin "Plausible Analytics" (wordpress.org slug plausible-analytics) is loaded. */
	public static function official_plugin_active(): bool {
		return defined( 'PLAUSIBLE_ANALYTICS_PLUGIN_FILE' ) || class_exists( '\Plausible\Analytics\WP\Plugin', false );
	}

	/** Logged-in users who can edit posts are left out (setting, default on). */
	public static function user_excluded(): bool {
		return (bool) Settings::get( Connections::ID, 'plausible_exclude_editors', true ) && is_user_logged_in() && current_user_can( 'edit_posts' );
	}

	/**
	 * Requests that may get the script: the public frontend, no feeds, previews, embeds, robots.txt, AJAX or REST.
	 * Shared with the other analytics services (Tracking, 1.3.0).
	 */
	public static function frontend_request(): bool {
		return ! is_admin() && ! is_feed() && ! is_preview() && ! is_customize_preview() && ! is_embed() && ! is_robots()
			&& ! wp_doing_ajax() && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST );
	}

	public static function enqueue(): void {
		if ( ! self::frontend_request() ) {
			return;
		}
		$config = self::config();
		if ( null === $config || ! self::enabled() ) {
			return;
		}
		// External script of the analytics service: no version parameter, it would change the address Plausible serves
		// (and that proxies match). Loaded with defer in the head, as Plausible recommends.
		wp_enqueue_script(
			self::HANDLE,
			$config['src'],
			array(),
			null, // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- external service script, see above.
			array(
				'in_footer' => false,
				'strategy'  => 'defer',
			)
		);
		wp_add_inline_script( self::HANDLE, self::inline_script( $config ), 'before' );

		$extra = array();
		if ( 'legacy' === $config['generation'] ) {
			$extra['data-domain'] = $config['domain'];
			if ( '' !== $config['api'] ) {
				$extra['data-api'] = $config['api'];
			}
			// Compatibility extension of the older script: it finds itself by id="plausible".
			$parts = self::legacy_parts( $config['src'] );
			if ( $parts && in_array( 'compat', $parts[2], true ) ) {
				$extra['id'] = 'plausible';
			}
		}
		/**
		 * Filters the extra attributes of GEODE's Plausible script tag. WordPress sets src, id and defer; GEODE adds
		 * data-domain and data-api for the older script. Values are escaped by WordPress.
		 *
		 * @param array<string,string|bool> $extra  Attributes, e.g. array( 'data-domain' => 'example.com' ).
		 * @param array                     $config Script address, version, domain, endpoint and switches.
		 */
		$filtered         = apply_filters( 'geode/plausible/script_attributes', $extra, $config );
		self::$attributes = is_array( $filtered ) ? $filtered : $extra;
		if ( self::$attributes ) {
			add_filter( 'wp_script_attributes', array( __CLASS__, 'script_tag_attributes' ) );
		}
	}

	/**
	 * Adds the extra attributes to GEODE's script tag only (filter wp_script_attributes, WordPress 6.4+ uses it for
	 * enqueued scripts).
	 *
	 * @param mixed $attributes Attributes of a script tag WordPress prints.
	 * @return mixed
	 */
	public static function script_tag_attributes( $attributes ) {
		if ( ! is_array( $attributes ) || self::HANDLE . '-js' !== ( $attributes['id'] ?? '' ) ) {
			return $attributes;
		}
		return array_merge( $attributes, self::$attributes );
	}

	/**
	 * Inline script before the Plausible script: the queue Plausible documents (calls before the script has loaded are
	 * replayed by it), plausible.init() with the options for the current script, and the 404 event.
	 */
	private static function inline_script( array $config ): string {
		$lines = array();
		if ( 'init' === $config['generation'] ) {
			$lines[] = 'window.plausible=window.plausible||function(){(plausible.q=plausible.q||[]).push(arguments)},plausible.init=plausible.init||function(i){plausible.o=i||{}};';
			$lines[] = 'plausible.init(' . self::json( self::init_options( $config ) ) . ');';
		} else {
			$lines[] = 'window.plausible=window.plausible||function(){(window.plausible.q=window.plausible.q||[]).push(arguments)};';
		}
		if ( $config['not_found'] && is_404() ) {
			// Event and property as documented by Plausible and sent by its WordPress plugin; the path is read in the browser.
			$lines[] = 'plausible("404",{props:{path:document.location.pathname}});';
		}
		return implode( "\n", $lines );
	}

	/** Options for plausible.init(): endpoint, and the switches that are on (off leaves the Plausible site settings). */
	public static function init_options( array $config ): array {
		$options = array();
		if ( '' !== $config['api'] ) {
			$options['endpoint'] = $config['api'];
		}
		if ( $config['outbound'] ) {
			$options['outboundLinks'] = true;
		}
		if ( $config['downloads'] ) {
			$options['fileDownloads'] = true;
		}
		/**
		 * Filters the options GEODE passes to plausible.init() (current script only), e.g. hashBasedRouting,
		 * formSubmissions, customProperties or fileDownloads with fileExtensions. Values must be JSON: functions such as
		 * transformRequest cannot be passed here.
		 *
		 * @param array<string,mixed> $options Options, e.g. array( 'endpoint' => '/api/event', 'outboundLinks' => true ).
		 * @param array               $config  Script address, version, domain, endpoint and switches.
		 */
		$filtered = apply_filters( 'geode/plausible/init_options', $options, $config );
		return is_array( $filtered ) ? $filtered : $options;
	}

	/** JSON for the inline script: always an object; "<", ">" and "&" encoded so the text cannot end the script tag. */
	private static function json( array $value ): string {
		return (string) wp_json_encode( (object) $value, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP );
	}

	/* ------------------------------------------------------------------
	 * Reading a snippet, a script address or a domain
	 * ------------------------------------------------------------------ */

	/**
	 * Read what the admin pasted: the snippet of the current script (script tag plus plausible.init()), the snippet of
	 * the older script (script tag with data-domain, data-api, extensions in the file name), a script address or a domain.
	 *
	 * @param string $input Text after wp_kses() with SNIPPET_TAGS.
	 * @return array{script:string,generation:string,domain:string,api:string,outbound:bool,downloads:bool,ignored:string[]}|\WP_Error
	 */
	public static function parse( string $input ) {
		$input  = trim( substr( $input, 0, self::MAX_INPUT ) );
		$result = array(
			'script'     => '',
			'generation' => 'init',
			'domain'     => '',
			'api'        => '',
			'outbound'   => false,
			'downloads'  => false,
			'ignored'    => array(),
		);
		$legacy = false;
		$tags   = preg_match_all( '/<script\b([^>]*)>/i', $input, $matches ) ? $matches[1] : array();
		foreach ( $tags as $attributes ) {
			$src = self::attribute( $attributes, 'src' );
			if ( '' === $result['script'] && '' !== $src ) {
				$result['script'] = $src;
			}
			$domain = self::attribute( $attributes, 'data-domain' );
			if ( '' !== $domain ) {
				$result['domain'] = self::clean_domain( $domain );
				$legacy           = true;
			}
			$api = self::attribute( $attributes, 'data-api' );
			if ( '' !== $api ) {
				$result['api'] = self::clean_url( $api );
			}
		}

		if ( ! $tags ) {
			// Only a script address or a domain (one word).
			$value = html_entity_decode( $input, ENT_QUOTES, 'UTF-8' );
			if ( '' === $value || preg_match( '/\s/', $value ) ) {
				return new \WP_Error( 'geode_plausible_unknown', __( 'GEODE found no Plausible script, script address or domain in the pasted text.', 'geode' ) );
			}
			if ( preg_match( '/\.js(\?.*)?$/i', $value ) ) {
				$result['script'] = $value;
			} else {
				$host             = false !== strpos( $value, '://' ) ? (string) wp_parse_url( $value, PHP_URL_HOST ) : $value;
				$result['domain'] = self::clean_domain( $host );
				$result['script'] = self::LEGACY_SCRIPT;
				$legacy           = true;
				if ( false === strpos( $result['domain'], '.' ) ) {
					return new \WP_Error( 'geode_plausible_unknown', __( 'GEODE found no Plausible script, script address or domain in the pasted text.', 'geode' ) );
				}
			}
		}

		$result['script'] = self::clean_url( $result['script'] );
		if ( '' === $result['script'] ) {
			return new \WP_Error( 'geode_plausible_no_script', __( 'No valid script address found. It must start with https://, http:// or /.', 'geode' ) );
		}

		// plausible.init( ... ): the call of the current script (the queue stub assigns plausible.init, it does not call it).
		$init = preg_match( '/plausible\.init\s*\((.*?)(?:<\/script|$)/is', $input, $call );
		$name = self::file_name( $result['script'] );
		if ( $init || 0 === strpos( $name, 'pa-' ) ) {
			$result['generation'] = 'init';
		} elseif ( $legacy || preg_match( self::LEGACY_NAME, $name ) ) {
			$result['generation'] = 'legacy';
		}

		if ( $init && 'init' === $result['generation'] ) {
			$options = (string) $call[1];
			if ( preg_match( '/\bendpoint\s*:\s*([\'"])(.*?)\1/', $options, $endpoint ) ) {
				$result['api'] = self::clean_url( $endpoint[2] );
			}
			$result['outbound'] = (bool) preg_match( '/\boutboundLinks\s*:\s*true\b/', $options );
			if ( preg_match( '/\bfileDownloads\s*:\s*(true\b|\{)/', $options, $downloads ) ) {
				$result['downloads'] = true;
				if ( '{' === $downloads[1] ) {
					$result['ignored'][] = 'fileDownloads.fileExtensions';
				}
			}
			foreach ( self::OTHER_OPTIONS as $option ) {
				if ( preg_match( '/\b' . $option . '\s*:/', $options ) ) {
					$result['ignored'][] = $option;
				}
			}
		}

		if ( 'legacy' === $result['generation'] ) {
			$parts = self::legacy_parts( $result['script'] );
			if ( $parts ) {
				$result['outbound']  = in_array( self::EXT_OUTBOUND, $parts[2], true );
				$result['downloads'] = in_array( self::EXT_DOWNLOADS, $parts[2], true );
				$result['script']    = self::legacy_url( $parts, array_diff( $parts[2], array( self::EXT_OUTBOUND, self::EXT_DOWNLOADS ) ) );
			}
			if ( '' === $result['domain'] ) {
				$result['domain'] = self::site_domain();
			}
		} else {
			$result['domain'] = '';
		}
		return $result;
	}

	/** Value of an attribute in the attribute text of a tag, entities decoded, or ''. */
	private static function attribute( string $attributes, string $name ): string {
		if ( ! preg_match( '/(?:^|\s)' . preg_quote( $name, '/' ) . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))/i', $attributes, $match ) ) {
			return '';
		}
		$value = '' !== $match[1] ? $match[1] : ( isset( $match[2] ) && '' !== $match[2] ? $match[2] : ( $match[3] ?? '' ) );
		return trim( html_entity_decode( $value, ENT_QUOTES, 'UTF-8' ) );
	}

	/**
	 * A script or endpoint address: https:// or http:// with a host, or a path on this site (/js/script.js behind a
	 * proxy). "//host/..." becomes https, an address without scheme gets https://. Anything else becomes ''.
	 */
	public static function clean_url( string $url ): string {
		$url = trim( html_entity_decode( $url, ENT_QUOTES, 'UTF-8' ) );
		if ( '' === $url || preg_match( '/[\s"\'<>\\\\]/', $url ) ) {
			return '';
		}
		if ( 0 === strpos( $url, '//' ) ) {
			$url = 'https:' . $url;
		} elseif ( '/' === $url[0] ) {
			return esc_url_raw( $url );
		} elseif ( ! preg_match( '/^[a-z][a-z0-9+.-]*:/i', $url ) ) {
			$url = 'https://' . $url;
		}
		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		$host   = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || ! preg_match( self::HOST, $host ) ) {
			return '';
		}
		return esc_url_raw( $url, array( 'http', 'https' ) );
	}

	/** Domains as Plausible knows them (data-domain): host names only, lower case, separated by commas. */
	public static function clean_domain( string $value ): string {
		$domains = array();
		foreach ( explode( ',', strtolower( $value ) ) as $item ) {
			$item = (string) preg_replace( '~^[a-z][a-z0-9+.-]*://~', '', trim( $item ) );
			$item = (string) preg_replace( '~[/?#:].*$~', '', $item );
			if ( preg_match( self::HOST, $item ) && strlen( $item ) <= 253 ) {
				$domains[] = $item;
			}
		}
		return implode( ',', array_slice( array_values( array_unique( $domains ) ), 0, 10 ) );
	}

	/** Host of this site without "www.", the usual data-domain. */
	public static function site_domain(): string {
		$host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		return self::clean_domain( 0 === strpos( $host, 'www.' ) ? substr( $host, 4 ) : $host );
	}

	/** File name of an address, without query string. */
	private static function file_name( string $url ): string {
		$path = explode( '?', $url, 2 )[0];
		$pos  = strrpos( $path, '/' );
		return false === $pos ? $path : substr( $path, $pos + 1 );
	}

	/**
	 * Parts of an address of the older script.
	 *
	 * @return array{0:string,1:string,2:string[],3:string}|null Folder with slash, name (script|plausible), extensions, query.
	 */
	private static function legacy_parts( string $url ): ?array {
		$parts = explode( '?', $url, 2 );
		$name  = self::file_name( $parts[0] );
		if ( ! preg_match( self::LEGACY_NAME, $name, $match ) ) {
			return null;
		}
		return array(
			substr( $parts[0], 0, strlen( $parts[0] ) - strlen( $name ) ),
			$match[1],
			'' === $match[2] ? array() : explode( '.', strtolower( substr( $match[2], 1 ) ) ),
			isset( $parts[1] ) ? '?' . $parts[1] : '',
		);
	}

	private static function legacy_url( array $parts, array $extensions ): string {
		$extensions = array_values( array_unique( $extensions ) );
		return $parts[0] . $parts[1] . ( $extensions ? '.' . implode( '.', $extensions ) : '' ) . '.js' . $parts[3];
	}

	/** Older script: the switches for outbound links and file downloads decide about these two extensions. */
	public static function legacy_src( string $script, bool $outbound, bool $downloads ): string {
		$parts = self::legacy_parts( $script );
		if ( ! $parts ) {
			return $script; // Own file name (e.g. behind a proxy): extensions cannot be added.
		}
		$extensions = array_diff( $parts[2], array( self::EXT_OUTBOUND, self::EXT_DOWNLOADS ) );
		if ( $outbound ) {
			$extensions[] = self::EXT_OUTBOUND;
		}
		if ( $downloads ) {
			$extensions[] = self::EXT_DOWNLOADS;
		}
		return self::legacy_url( $parts, $extensions );
	}

	/** A path on this site (proxy) becomes an address on the host of the home URL, so WordPress does not prefix it. */
	public static function absolute( string $url ): string {
		if ( '/' !== substr( $url, 0, 1 ) ) {
			return $url;
		}
		$home = wp_parse_url( home_url() );
		$host = is_array( $home ) ? (string) ( $home['host'] ?? '' ) : '';
		if ( '' === $host ) {
			return $url;
		}
		return ( $home['scheme'] ?? 'https' ) . '://' . $host . ( isset( $home['port'] ) ? ':' . (int) $home['port'] : '' ) . $url;
	}

	/* ------------------------------------------------------------------
	 * Admin
	 * ------------------------------------------------------------------ */

	/**
	 * Save the section before the generic handler (priority 2 on admin_post_geode_save, after the verification codes).
	 * Reads every field with its own sanitizer, lets a pasted snippet fill the fields, writes through Store and removes
	 * the fields from the request, so the generic handler skips them.
	 */
	public static function save(): void {
		// Same capability and nonce as the generic handler, checked before anything of the request is read.
		if ( ! current_user_can( Installer::CAP_MANAGE ) ) {
			return;
		}
		check_admin_referer( 'geode_save' );
		if ( ! isset( $_POST['geode_page'] ) || Connections::ID !== sanitize_key( wp_unslash( $_POST['geode_page'] ) ) ) {
			return;
		}
		if ( ! isset( $_POST['geode_settings']['plausible_enabled'] ) ) {
			return; // A form without the Plausible section.
		}
		$values = array();
		foreach ( self::SWITCHES as $key ) {
			$values[ $key ] = isset( $_POST['geode_settings'][ $key ] ) && '1' === sanitize_key( wp_unslash( $_POST['geode_settings'][ $key ] ) );
		}
		$script  = isset( $_POST['geode_settings']['plausible_script'] ) && is_string( $_POST['geode_settings']['plausible_script'] ) ? esc_url_raw( wp_unslash( $_POST['geode_settings']['plausible_script'] ) ) : '';
		$api     = isset( $_POST['geode_settings']['plausible_api'] ) && is_string( $_POST['geode_settings']['plausible_api'] ) ? esc_url_raw( wp_unslash( $_POST['geode_settings']['plausible_api'] ) ) : '';
		$domain  = isset( $_POST['geode_settings']['plausible_domain'] ) ? sanitize_text_field( wp_unslash( $_POST['geode_settings']['plausible_domain'] ) ) : '';
		$version = isset( $_POST['geode_settings']['plausible_generation'] ) ? sanitize_key( wp_unslash( $_POST['geode_settings']['plausible_generation'] ) ) : '';
		// The pasted text keeps only script tags with the attributes Plausible uses (SNIPPET_TAGS); it is read, never stored.
		$snippet = isset( $_POST['geode_plausible_snippet'] ) && is_string( $_POST['geode_plausible_snippet'] ) ? wp_kses( wp_unslash( $_POST['geode_plausible_snippet'] ), self::SNIPPET_TAGS ) : '';

		$values['plausible_script']     = self::clean_url( $script );
		$values['plausible_generation'] = 'legacy' === $version ? 'legacy' : 'init';
		$values['plausible_domain']     = self::clean_domain( $domain );
		$values['plausible_api']        = self::clean_url( $api );

		$prepared = self::prepare( $values, $snippet );
		if ( '' !== $prepared['error'] ) {
			Admin::flash_error( $prepared['error'] );
		}
		foreach ( $prepared['values'] as $key => $value ) {
			Store::set_setting( Connections::ID, $key, $value, 'ui' );
			unset( $_POST['geode_settings'][ $key ] );
		}
		if ( $prepared['ignored'] ) {
			// Names from OTHER_OPTIONS (and fileDownloads.fileExtensions), case kept for the notice.
			set_transient( 'geode_plausible_ignored_' . get_current_user_id(), array_map( 'sanitize_text_field', $prepared['ignored'] ), 10 * MINUTE_IN_SECONDS );
		}
	}

	/**
	 * Values of the section after a pasted snippet (if any) and normalize(). Shared by the form (save()) and the ability
	 * geode/update-connections (1.3.0), so both treat a snippet the same way. A snippet that cannot be read changes nothing.
	 *
	 * @param array  $values  All keys of the section, already clean (switches bool, addresses clean_url(), domain
	 *                        clean_domain(), version init|legacy).
	 * @param string $snippet Text after wp_kses() with SNIPPET_TAGS, or ''.
	 * @return array{values:array,ignored:string[],error:string}
	 */
	public static function prepare( array $values, string $snippet ): array {
		$ignored = array();
		$error   = '';
		if ( '' !== trim( $snippet ) ) {
			$parsed = self::parse( $snippet );
			if ( is_wp_error( $parsed ) ) {
				$error = $parsed->get_error_message();
			} else {
				$values['plausible_script']     = $parsed['script'];
				$values['plausible_generation'] = $parsed['generation'];
				$values['plausible_domain']     = $parsed['domain'];
				$values['plausible_api']        = $parsed['api'];
				$values['plausible_outbound']   = $values['plausible_outbound'] || $parsed['outbound'];
				$values['plausible_downloads']  = $values['plausible_downloads'] || $parsed['downloads'];
				$ignored                        = $parsed['ignored'];
			}
		}
		return array(
			'values'  => self::normalize( $values ),
			'ignored' => $ignored,
			'error'   => $error,
		);
	}

	/**
	 * Consistent values: pa-….js is the current version; the older script keeps outbound links and file downloads as
	 * switches (not in the stored address) and gets the domain of this site if none is given.
	 */
	private static function normalize( array $values ): array {
		$script = (string) $values['plausible_script'];
		if ( '' === $script ) {
			return $values;
		}
		if ( 0 === strpos( self::file_name( $script ), 'pa-' ) ) {
			$values['plausible_generation'] = 'init';
		}
		if ( 'legacy' === $values['plausible_generation'] ) {
			$parts = self::legacy_parts( $script );
			if ( $parts ) {
				$values['plausible_outbound']  = $values['plausible_outbound'] || in_array( self::EXT_OUTBOUND, $parts[2], true );
				$values['plausible_downloads'] = $values['plausible_downloads'] || in_array( self::EXT_DOWNLOADS, $parts[2], true );
				$values['plausible_script']    = self::legacy_url( $parts, array_diff( $parts[2], array( self::EXT_OUTBOUND, self::EXT_DOWNLOADS ) ) );
			}
			if ( '' === $values['plausible_domain'] ) {
				$values['plausible_domain'] = self::site_domain();
			}
		}
		return $values;
	}

	/**
	 * The section on GEODE > Connections, inside the form of the page: notice while the official plugin is active,
	 * options of a pasted snippet that were not taken over, what GEODE prints, the fields.
	 *
	 * @param array<string,array> $fields Fields of the connections module by key.
	 */
	public static function render_section( array $fields ): void {
		// Since 1.3.0 one service of the section "Analytics & tracking" (heading level 3).
		echo '<h3 id="geode-plausible">' . esc_html__( 'Plausible Analytics', 'geode' ) . '</h3>';
		echo '<p>' . esc_html__( 'Visitor statistics without cookies by Plausible Analytics, on plausible.io or on your own server. Off by default: GEODE adds the script only after you switch it on here.', 'geode' ) . '</p>';
		if ( self::official_plugin_active() ) {
			echo '<div class="notice notice-warning inline geode-plausible-official"><p>' . esc_html__( 'The plugin "Plausible Analytics" is active and adds its own script. GEODE does not add the Plausible script, so no visit is counted twice. Use either that plugin or this section.', 'geode' ) . '</p></div>';
		}
		$key     = 'geode_plausible_ignored_' . get_current_user_id();
		$ignored = get_transient( $key );
		if ( is_array( $ignored ) && $ignored ) {
			delete_transient( $key );
			/* translators: %s: names of plausible.init() options, separated by commas */
			$text = sprintf( __( 'Not taken over from the snippet: %s. Developers can pass these options with the filter geode/plausible/init_options.', 'geode' ), implode( ', ', array_map( 'strval', $ignored ) ) );
			echo '<div class="notice notice-warning inline geode-plausible-ignored"><p>' . esc_html( $text ) . '</p></div>';
		}
		list( $state, $status ) = self::status();
		echo '<p class="geode-plausible-status" data-state="' . esc_attr( $state ) . '"><strong>' . esc_html__( 'Status:', 'geode' ) . '</strong> ' . esc_html( $status ) . '</p>';

		echo '<table class="form-table" role="presentation"><tbody>';
		Admin::render_field_rows( Connections::ID, array_intersect_key( $fields, array( 'plausible_enabled' => 1 ) ) );
		echo '<tr><th scope="row"><label for="geode-plausible-snippet">' . esc_html__( 'Paste snippet', 'geode' ) . '</label></th><td>';
		echo '<textarea id="geode-plausible-snippet" name="geode_plausible_snippet" rows="5" class="large-text code" spellcheck="false" placeholder="' . esc_attr__( 'Snippet, script address or domain', 'geode' ) . '"></textarea>';
		echo '<p class="description">' . esc_html__( 'Paste the snippet as Plausible shows it under Site settings > Site installation, or only the script address or the domain. When you save, GEODE reads the values into the fields below; the snippet itself is not saved. Behind a proxy, paste the whole snippet.', 'geode' ) . '</p></td></tr>';
		$rest = array();
		foreach ( array( 'plausible_script', 'plausible_generation', 'plausible_domain', 'plausible_api', 'plausible_outbound', 'plausible_downloads', 'plausible_404', 'plausible_exclude_editors' ) as $name ) {
			if ( isset( $fields[ $name ] ) ) {
				$rest[ $name ] = $fields[ $name ];
			}
		}
		Admin::render_field_rows( Connections::ID, $rest, array( 'plausible_domain' => 'legacy' ) );
		echo '</tbody></table>';
	}

	/**
	 * What GEODE prints for visitors, in one sentence.
	 *
	 * @return array{0:string,1:string} State (official|off|incomplete|active) and text.
	 */
	public static function status(): array {
		if ( self::official_plugin_active() ) {
			return array( 'official', __( 'The plugin "Plausible Analytics" is active, GEODE adds nothing.', 'geode' ) );
		}
		if ( ! Settings::get( Connections::ID, 'plausible_enabled', false ) ) {
			return array( 'off', __( 'Off. GEODE adds no Plausible script.', 'geode' ) );
		}
		$config = self::config();
		if ( null === $config ) {
			return array( 'incomplete', __( 'On, but there is no script address yet.', 'geode' ) );
		}
		if ( 'legacy' === $config['generation'] ) {
			/* translators: 1: address of the Plausible script, 2: domain(s) */
			$text = sprintf( __( 'On. Visitors get %1$s with data-domain %2$s.', 'geode' ), $config['src'], $config['domain'] );
		} else {
			/* translators: %s: address of the Plausible script */
			$text = sprintf( __( 'On. Visitors get %s with plausible.init().', 'geode' ), $config['src'] );
		}
		if ( has_filter( 'geode/plausible/enabled' ) ) {
			$text .= ' ' . __( 'The filter geode/plausible/enabled decides on every request.', 'geode' );
		}
		return array( 'active', $text );
	}
}
