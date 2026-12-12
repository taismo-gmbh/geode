<?php
/**
 * Analytics and tracking in the connections module (1.3.0): Matomo, Google Analytics 4, Google Tag Manager and
 * Google Ads, each off by default, with consent through the WP Consent API and Google Consent Mode v2.
 *
 * Settings hold structured values only (IDs, addresses, switches); a pasted snippet is read by Snippets and not stored.
 * In the frontend GEODE enqueues one small loader (assets/tracking.js, handle geode-tracking, defer, in the head); its
 * configuration is an inline script placed before it (window.geodeTracking). The loader adds the scripts of the
 * services in the visitor's browser, each only when allowed. The consent decision is made in the browser, never on the
 * server, so cached pages stay correct. Consent per service ("consent" in the configuration):
 * - "api": the WP Consent API is active (https://wordpress.org/plugins/wp-consent-api/). The loader asks
 *   wp_has_consent( category ), waits for the event wp_consent_type_defined while a consent plugin sets the consent type
 *   in JavaScript (waitfor_consent_hook), loads later on wp_listen_for_consent_change and never loads a service the
 *   visitor denied on its own (wp_is_service_denied(), WP Consent API 2.0). Without a consent type (API active, no
 *   consent plugin) wp_has_consent() answers true for everything; the loader then treats the API as missing and uses
 *   the fallback ("block" for services that need consent while "Load only after consent" is on).
 * - "load": the service needs no consent, or "Load only after consent" (consent_required) is off and there is no API.
 * - Not printed at all ("block"): the service needs consent, there is no WP Consent API and consent_required is on.
 *   The page and the ability geode/get-connections say why.
 * Categories (WP Consent API): GA4 statistics, Google Ads marketing, GTM setting gtm_category (default marketing),
 * Matomo statistics with cookies and statistics-anonymous without cookies. Matomo without cookies needs no consent;
 * only an explicit refusal of its category (cookie value "deny") stops it.
 * Google Consent Mode v2 (setting consent_mode, default on; https://developers.google.com/tag-platform/security/guides/consent):
 * default "denied" for ad_storage, ad_user_data, ad_personalization and analytics_storage in the EEA, the UK and
 * Switzerland, wait_for_update 500, ads_data_redaction with Google Ads or GTM; updates from the WP Consent API with the
 * category map of Site Kit by Google (statistics: analytics_storage; marketing: ad_storage, ad_user_data,
 * ad_personalization; functional: functionality_storage, security_storage; preferences: personalization_storage).
 * GA4 and Google Ads share one gtag.js. GTM: noscript iframe on wp_body_open (fallback wp_footer, when the theme does
 * not call wp_body_open()) only when the container loads without consent, because without JavaScript nobody can agree.
 * Never in the admin area, feeds, previews, embeds, AJAX or REST (Plausible::frontend_request()); not for logged-in users
 * who can edit posts (tracking_exclude_editors, default on); not while another plugin adds the same service (Site Kit
 * by Google per module, GTM4WP, Matomo Analytics, Connect Matomo).
 * Filters: geode/{matomo|ga4|gtm|google_ads}/enabled, geode/matomo/commands, geode/ga4/config, geode/google_ads/config,
 * geode/gtm/noscript, geode/analytics/consent (shared consent decision), geode/analytics/consent_mode,
 * geode/analytics/other_plugin.
 *
 * @package Geode
 */

namespace Geode\Modules\Connections;

use Geode\Admin\Admin;
use Geode\Core\Installer;
use Geode\Core\Settings;
use Geode\Core\Store;

defined( 'ABSPATH' ) || exit;

final class Tracking {

	const HANDLE = 'geode-tracking';

	/** Services in the order of the page. */
	const SERVICES = array( 'matomo', 'ga4', 'gtm', 'google_ads' );

	/** Names of the services (brands, not translated). */
	const LABELS = array(
		'matomo'     => 'Matomo',
		'ga4'        => 'Google Analytics 4',
		'gtm'        => 'Google Tag Manager',
		'google_ads' => 'Google Ads',
	);

	/** Service names for service-level consent of the WP Consent API (wp_is_service_denied()). */
	const CONSENT_SERVICES = array(
		'matomo'     => 'matomo',
		'ga4'        => 'google-analytics',
		'gtm'        => 'google-tag-manager',
		'google_ads' => 'google-ads',
	);

	/** Switches of the section (checkboxes). */
	const SWITCHES = array( 'consent_required', 'consent_mode', 'tracking_exclude_editors', 'matomo_enabled', 'matomo_no_cookies', 'ga4_enabled', 'gtm_enabled', 'google_ads_enabled' );

	/** All settings of the section. */
	const KEYS = array( 'consent_required', 'consent_mode', 'tracking_exclude_editors', 'matomo_enabled', 'matomo_url', 'matomo_site_id', 'matomo_script', 'matomo_no_cookies', 'ga4_enabled', 'ga4_id', 'gtm_enabled', 'gtm_id', 'gtm_category', 'google_ads_enabled', 'google_ads_id' );

	/** ID fields of the Google services (they accept a pasted snippet). */
	const ID_KEYS = array(
		'ga4'        => 'ga4_id',
		'gtm'        => 'gtm_id',
		'google_ads' => 'google_ads_id',
	);

	/** Consent categories the container of Google Tag Manager may wait for. */
	const GTM_CATEGORIES = array( 'marketing', 'statistics' );

	const GTAG         = 'https://www.googletagmanager.com/gtag/js';
	const GTM_SCRIPT   = 'https://www.googletagmanager.com/gtm.js';
	const GTM_NOSCRIPT = 'https://www.googletagmanager.com/ns.html';

	/**
	 * Regions with "denied" as default of Google Consent Mode: EEA, the UK and Switzerland (Google's EU user consent policy,
	 * the same list as Site Kit by Google).
	 */
	const REGIONS = array( 'AT', 'BE', 'BG', 'CH', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FR', 'GB', 'GR', 'HR', 'HU', 'IE', 'IS', 'IT', 'LI', 'LT', 'LU', 'LV', 'MT', 'NL', 'NO', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK' );

	/** Consent categories of the WP Consent API => consent types of Google Consent Mode (map of Site Kit by Google). */
	const CONSENT_MAP = array(
		'statistics'  => array( 'analytics_storage' ),
		'marketing'   => array( 'ad_storage', 'ad_user_data', 'ad_personalization' ),
		'functional'  => array( 'functionality_storage', 'security_storage' ),
		'preferences' => array( 'personalization_storage' ),
	);

	/** @var bool The noscript iframe of GTM was handled on this request (wp_body_open or the wp_footer fallback). */
	private static $noscript_done = false;

	/* ------------------------------------------------------------------
	 * Settings
	 * ------------------------------------------------------------------ */

	/** Fields of the section, part of Connections::settings_fields() (export, import, undo, uninstall). */
	public static function settings_fields(): array {
		return array(
			array(
				'key'         => 'matomo_enabled',
				'label'       => 'Matomo',
				'type'        => 'checkbox',
				'default'     => false,
				'description' => __( 'Add the Matomo tracking code to the pages of this site.', 'geode' ),
			),
			array(
				'key'         => 'matomo_url',
				'label'       => __( 'Matomo URL', 'geode' ),
				'type'        => 'url',
				'default'     => '',
				'placeholder' => 'https://example.matomo.cloud/',
				'description' => __( 'The address of your Matomo (Matomo Cloud or your own server), as in the tracking code after var u=. Behind a proxy also the address of the tracker (ending in .php).', 'geode' ),
			),
			array(
				'key'         => 'matomo_site_id',
				'label'       => __( 'Site ID', 'geode' ),
				'type'        => 'text',
				'default'     => '',
				'placeholder' => '1',
				'description' => __( 'The ID of this website in Matomo (setSiteId in the tracking code).', 'geode' ),
			),
			array(
				'key'         => 'matomo_script',
				'label'       => __( 'Script address', 'geode' ),
				'type'        => 'url',
				'default'     => '',
				'placeholder' => 'https://cdn.matomo.cloud/example.matomo.cloud/matomo.js',
				'description' => __( 'Only if matomo.js does not come from the Matomo URL, as with Matomo Cloud. Empty: Matomo URL plus matomo.js.', 'geode' ),
			),
			array(
				'key'         => 'matomo_no_cookies',
				'label'       => __( 'Without cookies', 'geode' ),
				'type'        => 'checkbox',
				'default'     => true,
				'description' => __( 'Count without cookies (disableCookies). Matomo then needs no consent, but recognizes returning visitors less reliably. Off: Matomo sets cookies and loads only after consent (category "statistics").', 'geode' ),
			),
			array(
				'key'         => 'ga4_enabled',
				'label'       => 'Google Analytics 4',
				'type'        => 'checkbox',
				'default'     => false,
				'description' => __( 'Add the Google tag (gtag.js) for Google Analytics 4.', 'geode' ),
			),
			array(
				'key'         => 'ga4_id',
				'label'       => __( 'Measurement ID', 'geode' ),
				'type'        => 'text',
				'default'     => '',
				'placeholder' => Snippets::EXAMPLES['ga4'],
				'description' => __( 'The measurement ID of your web stream (Admin > Data streams), or paste the whole Google tag: GEODE keeps only the ID.', 'geode' ),
			),
			array(
				'key'         => 'gtm_enabled',
				'label'       => 'Google Tag Manager',
				'type'        => 'checkbox',
				'default'     => false,
				'description' => __( 'Add the Google Tag Manager container.', 'geode' ),
			),
			array(
				'key'         => 'gtm_id',
				'label'       => __( 'Container ID', 'geode' ),
				'type'        => 'text',
				'default'     => '',
				'placeholder' => Snippets::EXAMPLES['gtm'],
				'description' => __( 'The ID of your container (shown at the top of the Tag Manager workspace), or paste the code Tag Manager shows for installing it: GEODE keeps only the ID.', 'geode' ),
			),
			array(
				'key'         => 'gtm_category',
				'label'       => __( 'Consent category', 'geode' ),
				'type'        => 'select',
				'default'     => 'marketing',
				'options'     => array(
					'marketing'  => __( 'Marketing', 'geode' ),
					'statistics' => __( 'Statistics', 'geode' ),
				),
				'description' => __( 'The container loads after consent to this category. Marketing fits most containers, because they often hold advertising tags. Statistics only if the container holds nothing but analytics.', 'geode' ),
			),
			array(
				'key'         => 'google_ads_enabled',
				'label'       => 'Google Ads',
				'type'        => 'checkbox',
				'default'     => false,
				'description' => __( 'Add the Google tag for Google Ads (conversion tracking and remarketing).', 'geode' ),
			),
			array(
				'key'         => 'google_ads_id',
				'label'       => __( 'Conversion ID', 'geode' ),
				'type'        => 'text',
				'default'     => '',
				'placeholder' => Snippets::EXAMPLES['google_ads'],
				'description' => __( 'The ID of your Google tag in Google Ads (AW- followed by digits), or paste the Google tag or an event snippet: GEODE keeps only the ID. Conversions themselves are set up in Google Ads or Tag Manager.', 'geode' ),
			),
			array(
				'key'         => 'consent_required',
				'label'       => __( 'Load only after consent', 'geode' ),
				'type'        => 'checkbox',
				'default'     => true,
				'description' => __( 'Google Analytics 4, Google Tag Manager, Google Ads and Matomo with cookies load only after the visitor agreed in a consent plugin that supports the WP Consent API. Without such a plugin they do not load at all. Switch this off only if you obtain consent in another way or your visitors need to give none.', 'geode' ),
			),
			array(
				'key'         => 'consent_mode',
				'label'       => __( 'Google Consent Mode v2', 'geode' ),
				'type'        => 'checkbox',
				'default'     => true,
				'description' => __( 'Tell the Google tags what the visitor agreed to: "denied" by default for visitors from the EEA, the UK and Switzerland, then the choice from the consent plugin. Without a consent plugin these visitors stay at "denied" and Google measures without cookies. Switch this off if your consent plugin already sends these signals itself.', 'geode' ),
			),
			array(
				'key'         => 'tracking_exclude_editors',
				'label'       => __( 'Leave out editors', 'geode' ),
				'type'        => 'checkbox',
				'default'     => true,
				'description' => __( 'Do not count logged-in users who can edit posts (administrators, editors, authors, contributors).', 'geode' ),
			),
		);
	}

	private static function setting( string $key ) {
		return Settings::get( Connections::ID, $key );
	}

	/* ------------------------------------------------------------------
	 * Services: configuration, consent, other plugins
	 * ------------------------------------------------------------------ */

	public static function label( string $service ): string {
		return self::LABELS[ $service ] ?? $service;
	}

	/** Consent category of the WP Consent API for a service. */
	public static function category( string $service ): string {
		switch ( $service ) {
			case 'matomo':
				return self::needs_consent( 'matomo' ) ? 'statistics' : 'statistics-anonymous';
			case 'gtm':
				$category = (string) self::setting( 'gtm_category' );
				return in_array( $category, self::GTM_CATEGORIES, true ) ? $category : 'marketing';
			case 'google_ads':
				return 'marketing';
			default:
				return 'statistics';
		}
	}

	/** Whether a service needs the visitor's consent: all Google services, Matomo only with cookies. */
	public static function needs_consent( string $service ): bool {
		return 'matomo' === $service ? ! (bool) self::setting( 'matomo_no_cookies' ) : true;
	}

	/**
	 * What GEODE prints for a service, or null while it is incomplete. Stored values are checked again here, because an
	 * import stores them through the generic field sanitizers.
	 *
	 * @return array<string,mixed>|null ga4/google_ads: tag; gtm: tag, src; matomo: tracker, site, src, cookies.
	 */
	public static function service_config( string $service ): ?array {
		if ( isset( self::ID_KEYS[ $service ] ) ) {
			$id = Snippets::id( $service, (string) self::setting( self::ID_KEYS[ $service ] ) );
			if ( '' === $id ) {
				return null;
			}
			$config = array( 'tag' => $id );
			if ( 'gtm' === $service ) {
				$config['src'] = self::GTM_SCRIPT . '?id=' . rawurlencode( $id );
			}
			return $config;
		}
		if ( 'matomo' !== $service ) {
			return null;
		}
		$url  = Plausible::clean_url( (string) self::setting( 'matomo_url' ) );
		$site = Snippets::site_id( self::setting( 'matomo_site_id' ) );
		if ( '' === $url || '' === $site ) {
			return null;
		}
		$script = Plausible::clean_url( (string) self::setting( 'matomo_script' ) );
		return array(
			'tracker' => Plausible::absolute( Snippets::tracker( $url ) ),
			'site'    => $site,
			'src'     => Plausible::absolute( '' !== $script ? $script : Snippets::default_script( $url ) ),
			'cookies' => self::needs_consent( 'matomo' ),
		);
	}

	/**
	 * Name of another plugin that adds the same service, or ''. Site Kit by Google counts per module (active module with
	 * an ID and its snippet switched on); GTM4WP, Matomo Analytics (plugin matomo) and Connect Matomo (wp-piwik) count as
	 * soon as they are active, like the official Plausible plugin in 1.2.0.
	 */
	public static function other_plugin( string $service ): string {
		$name = '';
		switch ( $service ) {
			case 'matomo':
				if ( defined( 'MATOMO_ANALYTICS_FILE' ) ) {
					$name = 'Matomo Analytics';
				} elseif ( defined( 'WP_PIWIK_FILE' ) ) {
					$name = 'Connect Matomo';
				}
				break;
			case 'gtm':
				if ( defined( 'GTM4WP_VERSION' ) ) {
					$name = 'GTM4WP';
				} elseif ( self::site_kit_adds( 'gtm' ) ) {
					$name = 'Site Kit by Google';
				}
				break;
			default:
				if ( self::site_kit_adds( $service ) ) {
					$name = 'Site Kit by Google';
				}
		}
		/**
		 * Filters the name of another plugin that adds an analytics service already. Not empty: GEODE adds nothing for
		 * this service and says so on GEODE > Connections.
		 *
		 * @param string $name    Plugin name GEODE found, or ''.
		 * @param string $service matomo, ga4, gtm or google_ads.
		 */
		$filtered = apply_filters( 'geode/analytics/other_plugin', $name, $service );
		return is_string( $filtered ) ? $filtered : $name;
	}

	/** Site Kit by Google prints this service: module active, ID set, snippet on (options of Site Kit 1.193). */
	private static function site_kit_adds( string $service ): bool {
		if ( ! defined( 'GOOGLESITEKIT_VERSION' ) ) {
			return false;
		}
		$modules = get_option( 'googlesitekit_active_modules' );
		$modules = is_array( $modules ) ? $modules : array();
		$ga4     = get_option( 'googlesitekit_analytics-4_settings' );
		$ga4     = is_array( $ga4 ) ? $ga4 : array();
		$ga4_on  = in_array( 'analytics-4', $modules, true ) && ! empty( $ga4['measurementID'] ) && ( $ga4['useSnippet'] ?? true );
		switch ( $service ) {
			case 'ga4':
				return $ga4_on;
			case 'gtm':
				$gtm = get_option( 'googlesitekit_tagmanager_settings' );
				return in_array( 'tagmanager', $modules, true ) && is_array( $gtm ) && ! empty( $gtm['containerID'] ) && ( $gtm['useSnippet'] ?? true );
			case 'google_ads':
				$ads = get_option( 'googlesitekit_ads_settings' );
				return ( in_array( 'ads', $modules, true ) && is_array( $ads ) && ! empty( $ads['conversionID'] ) ) || ( $ga4_on && ! empty( $ga4['adsConversionID'] ) );
		}
		return false;
	}

	/** Logged-in users who can edit posts are left out (setting tracking_exclude_editors, default on). */
	public static function user_excluded(): bool {
		return (bool) self::setting( 'tracking_exclude_editors' ) && is_user_logged_in() && current_user_can( 'edit_posts' );
	}

	/**
	 * GEODE's decision for a service on this request: setting on, user not left out, no other plugin adds it. The filter
	 * geode/<service>/enabled gets it and wins. Consent is decided afterwards (consent()), the filter does not bypass it.
	 */
	public static function enabled( string $service ): bool {
		$enabled = (bool) self::setting( $service . '_enabled' ) && ! self::user_excluded() && '' === self::other_plugin( $service );
		/**
		 * Filters whether GEODE adds an analytics service on this request (frontend only). The hook name contains the
		 * service: geode/matomo/enabled, geode/ga4/enabled, geode/gtm/enabled, geode/google_ads/enabled.
		 *
		 * @param bool $enabled GEODE's decision: setting on, user not left out, no other plugin adds the service.
		 */
		return (bool) apply_filters( 'geode/' . $service . '/enabled', $enabled );
	}

	/** The plugin WP Consent API (or WordPress itself, once it has the API) provides wp_has_consent(). */
	public static function consent_api_active(): bool {
		return function_exists( 'wp_has_consent' );
	}

	/**
	 * Borlabs Cookie is active (1.4.0, PLUGIN-21). Borlabs does not report consent to the WP Consent API (checked
	 * 12.12.2026: neither the Borlabs changelog up to 3.5.2 nor the readme of the WP Consent API 2.1.0 mention it), so
	 * GEODE cannot ask it for consent. Borlabs brings its own services for Google Analytics, Google Ads and Google Tag
	 * Manager and sends Google Consent Mode v2 itself (borlabs.io/kb/google-consent-mode-v2/). Detected by its PHP API
	 * borlabsCookieApi() (Borlabs Cookie 3.2+, borlabs.io/kb/php-api-v3/) or an active plugin in the folder borlabs-cookie.
	 * Only used for hints; what loads does not change.
	 */
	public static function borlabs_active(): bool {
		$active = function_exists( 'borlabsCookieApi' );
		if ( ! $active ) {
			$plugins = (array) get_option( 'active_plugins', array() );
			if ( is_multisite() ) {
				$plugins = array_merge( $plugins, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
			}
			foreach ( $plugins as $plugin ) {
				if ( 0 === strpos( (string) $plugin, 'borlabs-cookie/' ) ) {
					$active = true;
					break;
				}
			}
		}
		/**
		 * Filters whether GEODE treats Borlabs Cookie as the consent plugin of the site (hints on GEODE > Connections).
		 *
		 * @param bool $active Detected.
		 */
		return (bool) apply_filters( 'geode/analytics/borlabs', $active );
	}

	/**
	 * A consent plugin reports to the WP Consent API: it sets the consent type (filter wp_get_consent_type) or says it
	 * sets it in JavaScript (filter wp_consent_api_waitfor_consent_hook). Some consent plugins register these filters
	 * for visitors only, so in the admin area this is a hint, not proof.
	 */
	public static function consent_plugin_found(): bool {
		if ( ! self::consent_api_active() ) {
			return false;
		}
		if ( has_filter( 'wp_get_consent_type' ) || has_filter( 'wp_consent_api_waitfor_consent_hook' ) ) {
			return true;
		}
		return function_exists( 'wp_get_consent_type' ) && '' !== (string) wp_get_consent_type();
	}

	/**
	 * How the browser handles consent for a service: "api" (ask the WP Consent API), "load" (load without asking) or
	 * "block" (do not print the service). The filter geode/analytics/consent gets this decision and wins.
	 */
	public static function consent( string $service ): string {
		$required = self::needs_consent( $service );
		if ( self::consent_api_active() ) {
			$mode = 'api';
		} elseif ( ! $required || ! self::setting( 'consent_required' ) ) {
			$mode = 'load';
		} else {
			$mode = 'block';
		}
		/**
		 * Filters how GEODE handles consent for an analytics service (all services of "Analytics & tracking" except
		 * Plausible, which needs no consent). For example "load" if a consent plugin without WP Consent API blocks and
		 * releases the scripts itself, or "block" to keep a service off for some requests.
		 *
		 * @param string $mode     "api": the visitor's browser asks the WP Consent API; "load": load without asking;
		 *                         "block": do not add the service.
		 * @param string $service  matomo, ga4, gtm or google_ads.
		 * @param string $category Consent category of the service: statistics, statistics-anonymous or marketing.
		 * @param bool   $required Whether the service needs consent (Matomo without cookies does not).
		 */
		$filtered = apply_filters( 'geode/analytics/consent', $mode, $service, self::category( $service ), $required );
		return in_array( $filtered, array( 'api', 'load', 'block' ), true ) ? $filtered : $mode;
	}

	/** In the browser without a usable WP Consent API: load services that need no consent, or all if consent_required is off. */
	private static function fallback( string $service ): string {
		return ! self::needs_consent( $service ) || ! self::setting( 'consent_required' ) ? 'load' : 'block';
	}

	/* ------------------------------------------------------------------
	 * Frontend
	 * ------------------------------------------------------------------ */

	public static function register_frontend(): void {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'wp_body_open', array( __CLASS__, 'body_open' ), 1 );
		add_action( 'wp_footer', array( __CLASS__, 'footer_noscript' ), 1 );
	}

	/**
	 * Services for the loader on this request, with consent mode, category and fallback.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function frontend_services(): array {
		$services = array();
		foreach ( self::SERVICES as $service ) {
			if ( ! self::enabled( $service ) ) {
				continue;
			}
			$config = self::service_config( $service );
			$mode   = null === $config ? 'block' : self::consent( $service );
			if ( 'block' === $mode ) {
				continue;
			}
			$config = array(
				'id'       => $service,
				'service'  => self::CONSENT_SERVICES[ $service ],
				'category' => self::category( $service ),
				'required' => self::needs_consent( $service ),
				'consent'  => $mode,
				'fallback' => self::fallback( $service ),
			) + $config;
			if ( 'matomo' === $service ) {
				/**
				 * Filters further commands of the Matomo tracker, pushed to _paq before trackPageView, e.g.
				 * array( array( 'setCustomDimension', 1, 'value' ) ). Values must be JSON.
				 *
				 * @param array $commands Commands, each an array with the method name first.
				 */
				$commands           = apply_filters( 'geode/matomo/commands', array() );
				$config['commands'] = is_array( $commands ) ? array_map( 'array_values', array_values( array_filter( $commands, 'is_array' ) ) ) : array();
			} elseif ( 'gtm' !== $service ) {
				/**
				 * Filters the parameters of gtag('config', ID, parameters) for Google Analytics 4 (geode/ga4/config) or
				 * Google Ads (geode/google_ads/config), e.g. array( 'send_page_view' => false ). Values must be JSON.
				 *
				 * @param array  $parameters Parameters, empty by default.
				 * @param string $id         Measurement ID or conversion ID.
				 */
				$parameters       = apply_filters( 'geode/' . $service . '/config', array(), $config['tag'] );
				$config['config'] = (object) ( is_array( $parameters ) ? $parameters : array() );
			}
			$services[] = $config;
		}
		return $services;
	}

	/**
	 * Google Consent Mode for the loader, or null (setting off, no Google service, or the filter says no).
	 *
	 * @param array<int,array<string,mixed>> $services Services of frontend_services().
	 */
	public static function consent_mode( array $services ): ?array {
		$google = array_values( array_intersect( array_column( $services, 'id' ), array( 'ga4', 'gtm', 'google_ads' ) ) );
		if ( ! $google || ! self::setting( 'consent_mode' ) ) {
			return null;
		}
		$mode = array(
			'defaults'  => array(
				'ad_storage'         => 'denied',
				'ad_user_data'       => 'denied',
				'ad_personalization' => 'denied',
				'analytics_storage'  => 'denied',
				'region'             => self::REGIONS,
				'wait_for_update'    => 500,
			),
			'map'       => self::CONSENT_MAP,
			'redaction' => (bool) array_intersect( $google, array( 'gtm', 'google_ads' ) ),
		);
		/**
		 * Filters Google Consent Mode as GEODE sends it: "defaults" (gtag('consent', 'default', ...)), "map" (consent
		 * category of the WP Consent API => consent types) and "redaction" (ads_data_redaction). Return false to send no
		 * consent commands at all.
		 *
		 * @param array $mode     Defaults, map and redaction.
		 * @param array $services Services GEODE adds on this request.
		 */
		$filtered = apply_filters( 'geode/analytics/consent_mode', $mode, $services );
		if ( ! is_array( $filtered ) || ! isset( $filtered['defaults'], $filtered['map'] ) || ! is_array( $filtered['defaults'] ) || ! is_array( $filtered['map'] ) ) {
			return null;
		}
		return array(
			'defaults'  => (object) $filtered['defaults'],
			'map'       => (object) $filtered['map'],
			'redaction' => ! empty( $filtered['redaction'] ),
		);
	}

	public static function enqueue(): void {
		if ( ! Plausible::frontend_request() ) {
			return;
		}
		$services = self::frontend_services();
		if ( ! $services ) {
			return;
		}
		$config = array(
			'services'    => $services,
			'consentMode' => self::consent_mode( $services ),
		);
		if ( array_intersect( array_column( $services, 'id' ), array( 'ga4', 'google_ads' ) ) ) {
			$config['gtag'] = self::GTAG;
		}
		// Local loader, deferred: it runs after the page was parsed, so the WP Consent API and consent plugins in the footer
		// are ready. The services' own scripts are added by the loader, only when allowed.
		wp_enqueue_script(
			self::HANDLE,
			GEODE_URL . 'assets/tracking.js',
			array(),
			GEODE_VERSION,
			array(
				'in_footer' => false,
				'strategy'  => 'defer',
			)
		);
		wp_add_inline_script( self::HANDLE, 'window.geodeTracking=' . self::json( $config ) . ';', 'before' );
	}

	/** JSON for the inline script: "<", ">" and "&" encoded so the text cannot end the script tag. */
	private static function json( array $value ): string {
		return (string) wp_json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP );
	}

	/** GTM noscript iframe right after the opening body tag (themes since WordPress 5.2 call wp_body_open()). */
	public static function body_open(): void {
		self::print_noscript();
	}

	/** Fallback for themes that do not call wp_body_open(): the iframe at the start of the footer, still inside body. */
	public static function footer_noscript(): void {
		self::print_noscript();
	}

	private static function print_noscript(): void {
		if ( self::$noscript_done ) {
			return;
		}
		self::$noscript_done = true;
		$id = self::noscript_id();
		if ( '' === $id ) {
			return;
		}
		echo '<noscript><iframe src="' . esc_url( self::GTM_NOSCRIPT . '?id=' . rawurlencode( $id ) ) . '" height="0" width="0" style="display:none;visibility:hidden"></iframe></noscript>' . "\n";
	}

	/**
	 * Container ID for the noscript iframe, or ''. Only when the container loads without consent ("load"): without
	 * JavaScript no consent plugin can ask, so with consent the iframe is never printed. Filter geode/gtm/noscript.
	 */
	public static function noscript_id(): string {
		if ( ! Plausible::frontend_request() || ! self::enabled( 'gtm' ) ) {
			return '';
		}
		$config = self::service_config( 'gtm' );
		if ( null === $config ) {
			return '';
		}
		/**
		 * Filters whether GEODE prints the noscript iframe of Google Tag Manager (for visitors without JavaScript).
		 *
		 * @param bool   $show GEODE's decision: true only when the container loads without consent.
		 * @param string $id   Container ID.
		 */
		return apply_filters( 'geode/gtm/noscript', 'load' === self::consent( 'gtm' ), $config['tag'] ) ? $config['tag'] : '';
	}

	/* ------------------------------------------------------------------
	 * State for the page and the abilities
	 * ------------------------------------------------------------------ */

	/**
	 * What GEODE does with a service, in one sentence.
	 *
	 * @return array{0:string,1:string} State (other_plugin|off|incomplete|blocked|no_consent_plugin|consent|active) and text.
	 */
	public static function status( string $service ): array {
		$label = self::label( $service );
		$other = self::other_plugin( $service );
		if ( '' !== $other ) {
			/* translators: 1: plugin name, 2: service name such as Google Analytics 4 */
			return array( 'other_plugin', sprintf( __( 'The plugin "%1$s" adds %2$s already, GEODE adds nothing.', 'geode' ), $other, $label ) );
		}
		if ( ! self::setting( $service . '_enabled' ) ) {
			return array( 'off', __( 'Off.', 'geode' ) );
		}
		if ( null === self::service_config( $service ) ) {
			return array( 'incomplete', 'matomo' === $service ? __( 'On, but the Matomo URL or the site ID is missing.', 'geode' ) : __( 'On, but the ID is missing.', 'geode' ) );
		}
		$category = self::category( $service );
		$mode     = self::consent( $service );
		if ( 'block' === $mode ) {
			if ( self::borlabs_active() ) {
				return array( 'blocked', __( 'On, but not loaded: it needs consent, and Borlabs Cookie does not report consent to the WP Consent API through which GEODE asks. Add the service in Borlabs Cookie instead.', 'geode' ) );
			}
			return array( 'blocked', __( 'On, but not loaded: it needs consent and GEODE found no WP Consent API to ask for it.', 'geode' ) );
		}
		if ( 'api' === $mode && ! self::needs_consent( $service ) ) {
			/* translators: %s: consent category such as statistics-anonymous */
			$state = array( 'active', sprintf( __( 'On. Loads without consent; only visitors who refused the category "%s" in the consent plugin are left out.', 'geode' ), $category ) );
		} elseif ( 'api' === $mode && ! self::consent_plugin_found() && self::borlabs_active() ) {
			$state = array( 'no_consent_plugin', __( 'On, but it will not load: Borlabs Cookie does not report consent to the WP Consent API. Add the service in Borlabs Cookie instead.', 'geode' ) );
		} elseif ( 'api' === $mode && ! self::consent_plugin_found() ) {
			/* translators: %s: consent category such as statistics */
			$state = array( 'no_consent_plugin', sprintf( __( 'On, waits for consent to the category "%s". GEODE found no consent plugin that reports to the WP Consent API, so nothing loads until one does.', 'geode' ), $category ) );
		} elseif ( 'api' === $mode ) {
			/* translators: %s: consent category such as statistics */
			$state = array( 'consent', sprintf( __( 'On. Loads after consent to the category "%s" (WP Consent API).', 'geode' ), $category ) );
		} elseif ( self::needs_consent( $service ) ) {
			$state = array( 'active', __( 'On. Loads for every visitor without asking for consent ("Load only after consent" is off).', 'geode' ) );
		} else {
			$state = array( 'active', __( 'On. Loads for every visitor; it needs no consent.', 'geode' ) );
		}
		if ( has_filter( 'geode/' . $service . '/enabled' ) || has_filter( 'geode/analytics/consent' ) ) {
			$state[1] .= ' ' . __( 'A filter of a developer can change this on every request.', 'geode' );
		}
		return $state;
	}

	/** Services that are on but not loaded because consent cannot be asked for (state "blocked"). */
	public static function blocked(): array {
		$blocked = array();
		foreach ( self::SERVICES as $service ) {
			if ( 'blocked' === self::status( $service )[0] ) {
				$blocked[] = $service;
			}
		}
		return $blocked;
	}

	/**
	 * Warnings for a set of values (form preview, ability): services that would be on and need consent while no WP Consent
	 * API is active and consent_required is on.
	 *
	 * @param array<string,mixed> $values Settings of the section.
	 * @return string[]
	 */
	public static function warnings( array $values ): array {
		if ( self::consent_api_active() || empty( $values['consent_required'] ) ) {
			return array();
		}
		$warnings = array();
		$borlabs  = self::borlabs_active();
		foreach ( self::SERVICES as $service ) {
			$needs = 'matomo' === $service ? empty( $values['matomo_no_cookies'] ) : true;
			if ( ! empty( $values[ $service . '_enabled' ] ) && $needs ) {
				$warnings[] = $borlabs
					? $service . ' is switched on but will not load: it needs consent, and the consent plugin of this site, Borlabs Cookie, does not report to the WP Consent API. Add the service in Borlabs Cookie (it has services for Google Analytics, Google Ads and Google Tag Manager) and leave it off in GEODE.'
					: $service . ' is switched on but will not load: it needs consent and no WP Consent API is active. Install the plugin "WP Consent API" and a consent plugin that supports it, or set consent_required to false if consent is obtained another way.';
			}
		}
		return $warnings;
	}

	/* ------------------------------------------------------------------
	 * Admin: section of GEODE > Connections
	 * ------------------------------------------------------------------ */

	/**
	 * Notice at the top of "Analytics & tracking" while services are on but not loaded for lack of consent: says what is
	 * missing (WP Consent API and a consent plugin that supports it).
	 */
	public static function render_notice(): void {
		$blocked = self::blocked();
		if ( self::borlabs_active() ) {
			self::render_borlabs_notice( $blocked );
			return;
		}
		if ( ! $blocked ) {
			return;
		}
		$names = implode( ', ', array_map( array( __CLASS__, 'label' ), $blocked ) );
		/* translators: %s: names of services, separated by commas */
		$text = sprintf( __( '%s: switched on, but not loaded. These services need the consent of your visitors, and GEODE asks for it through the WP Consent API, which is not active.', 'geode' ), $names );
		echo '<div class="notice notice-error inline geode-consent-missing"><p><strong>' . esc_html( $text ) . '</strong></p><p>' . esc_html__( 'Install the plugin "WP Consent API" and a consent plugin that supports it, for example Complianz, CookieYes, Cookiebot or iubenda. Then these services load as soon as a visitor agrees. Only if you obtain consent in another way, switch off "Load only after consent" under Consent below.', 'geode' );
		if ( current_user_can( 'install_plugins' ) ) {
			echo ' <a href="' . esc_url( admin_url( 'plugin-install.php?s=wp-consent-api&tab=search&type=term' ) ) . '">' . esc_html__( 'Find the WP Consent API', 'geode' ) . '</a>';
		}
		echo '</p></div>';
	}

	/**
	 * Borlabs Cookie is active (1.4.0, PLUGIN-21): instead of "consent missing" a hint for the way Borlabs offers. Services
	 * that need consent and wait for the WP Consent API never load with Borlabs, they belong into Borlabs' own services.
	 * Without such services a short info only.
	 *
	 * @param string[] $blocked Services in state "blocked".
	 */
	private static function render_borlabs_notice( array $blocked ): void {
		foreach ( self::SERVICES as $service ) {
			if ( 'no_consent_plugin' === self::status( $service )[0] && ! in_array( $service, $blocked, true ) ) {
				$blocked[] = $service;
			}
		}
		$intro = __( 'Borlabs Cookie is active. Borlabs does not report consent to the WP Consent API, through which GEODE asks for consent, so GEODE cannot load services that need consent. Add Google Analytics, Google Ads and Google Tag Manager as services in Borlabs Cookie instead: its service library has ready-made services for them, and Borlabs sends the Google Consent Mode v2 signals itself. Plausible and Matomo without cookies need no consent and work in GEODE.', 'geode' );
		if ( ! $blocked ) {
			echo '<div class="notice notice-info inline geode-consent-borlabs"><p>' . esc_html( $intro ) . '</p></div>';
			return;
		}
		$names = implode( ', ', array_map( array( __CLASS__, 'label' ), $blocked ) );
		/* translators: %s: names of services, separated by commas */
		$text = sprintf( __( '%s: switched on in GEODE, but not loaded.', 'geode' ), $names );
		echo '<div class="notice notice-warning inline geode-consent-borlabs"><p><strong>' . esc_html( $text ) . '</strong></p><p>' . esc_html( $intro ) . ' ' . esc_html__( 'Then switch these services off here, so nothing is added twice.', 'geode' ) . '</p></div>';
	}

	/**
	 * Services and consent settings inside the form of GEODE > Connections, after Plausible.
	 *
	 * @param array<string,array> $fields Fields of the connections module by key.
	 */
	public static function render_section( array $fields ): void {
		$intros = array(
			'matomo'     => __( 'Matomo Analytics on Matomo Cloud or on your own server. Without cookies it needs no consent; with cookies it loads only after consent (category "statistics").', 'geode' ),
			'ga4'        => __( 'Google Analytics 4 with the Google tag (gtag.js). It sets cookies, so it needs consent (category "statistics").', 'geode' ),
			'gtm'        => __( 'Your Google Tag Manager container. It needs consent to the category set below; the tags in the container get the consent state through Google Consent Mode.', 'geode' ),
			'google_ads' => __( 'The Google tag for Google Ads. It needs consent (category "marketing"). With Google Analytics 4 it shares one gtag.js.', 'geode' ),
		);
		$rows   = array(
			'matomo'     => array( 'matomo_url', 'matomo_site_id', 'matomo_script', 'matomo_no_cookies' ),
			'ga4'        => array( 'ga4_id' ),
			'gtm'        => array( 'gtm_id', 'gtm_category' ),
			'google_ads' => array( 'google_ads_id' ),
		);
		foreach ( self::SERVICES as $service ) {
			echo '<h3 id="geode-' . esc_attr( str_replace( '_', '-', $service ) ) . '">' . esc_html( self::label( $service ) ) . '</h3>';
			echo '<p>' . esc_html( $intros[ $service ] ) . '</p>';
			$other = self::other_plugin( $service );
			if ( '' !== $other ) {
				/* translators: 1: plugin name, 2: service name such as Google Analytics 4 */
				$text = sprintf( __( 'The plugin "%1$s" is active and adds %2$s itself. GEODE does not add it, so nothing is counted twice. Use either that plugin or this section.', 'geode' ), $other, self::label( $service ) );
				echo '<div class="notice notice-warning inline geode-tracking-other" data-service="' . esc_attr( $service ) . '"><p>' . esc_html( $text ) . '</p></div>';
			}
			list( $state, $status ) = self::status( $service );
			echo '<p class="geode-tracking-status" data-service="' . esc_attr( $service ) . '" data-state="' . esc_attr( $state ) . '"><strong>' . esc_html__( 'Status:', 'geode' ) . '</strong> ' . esc_html( $status ) . '</p>';
			echo '<table class="form-table" role="presentation"><tbody>';
			Admin::render_field_rows( Connections::ID, array_intersect_key( $fields, array( $service . '_enabled' => 1 ) ) );
			if ( 'matomo' === $service ) {
				echo '<tr><th scope="row"><label for="geode-matomo-snippet">' . esc_html__( 'Paste tracking code', 'geode' ) . '</label></th><td>';
				echo '<textarea id="geode-matomo-snippet" name="geode_matomo_snippet" rows="5" class="large-text code" spellcheck="false" placeholder="' . esc_attr__( 'Tracking code or Matomo URL', 'geode' ) . '"></textarea>';
				echo '<p class="description">' . esc_html__( 'Paste the JavaScript tracking code as Matomo shows it under Administration > Websites > Tracking code, or only the Matomo URL. When you save, GEODE reads the Matomo URL, site ID, script address and disableCookies into the fields below; the code itself is not saved.', 'geode' ) . '</p></td></tr>';
			}
			$list = array();
			foreach ( $rows[ $service ] as $key ) {
				if ( isset( $fields[ $key ] ) ) {
					$list[ $key ] = $fields[ $key ];
				}
			}
			Admin::render_field_rows( Connections::ID, $list );
			echo '</tbody></table>';
		}

		echo '<h3 id="geode-consent">' . esc_html__( 'Consent', 'geode' ) . '</h3>';
		echo '<p>' . esc_html__( 'GEODE asks for consent through the WP Consent API, the interface for consent of the WordPress project: a consent plugin that supports it (for example Complianz, CookieYes, Cookiebot or iubenda) shows the banner, GEODE loads each service once the visitor agreed to its category. Plausible needs no consent.', 'geode' ) . '</p>';
		list( $state, $status ) = self::consent_status();
		echo '<p class="geode-consent-status" data-state="' . esc_attr( $state ) . '"><strong>' . esc_html__( 'WP Consent API:', 'geode' ) . '</strong> ' . esc_html( $status ) . '</p>';
		echo '<table class="form-table" role="presentation"><tbody>';
		Admin::render_field_rows( Connections::ID, array_intersect_key( $fields, array_flip( array( 'consent_required', 'consent_mode', 'tracking_exclude_editors' ) ) ) );
		echo '</tbody></table>';
	}

	/**
	 * State of the WP Consent API in one sentence.
	 *
	 * @return array{0:string,1:string} State (borlabs|missing|no_consent_plugin|active) and text.
	 */
	public static function consent_status(): array {
		if ( self::borlabs_active() && ! self::consent_plugin_found() ) {
			return array( 'borlabs', __( 'Borlabs Cookie is the consent plugin of this site and does not report to the WP Consent API. Services that need consent belong into Borlabs Cookie, see the hint above.', 'geode' ) );
		}
		if ( ! self::consent_api_active() ) {
			return array( 'missing', __( 'not active. Services that need consent load only if you switch off "Load only after consent".', 'geode' ) );
		}
		if ( ! self::consent_plugin_found() ) {
			return array( 'no_consent_plugin', __( 'active, but GEODE found no consent plugin that reports to it (checked in the admin area; some consent plugins only do so for visitors). Without one, services that need consent do not load.', 'geode' ) );
		}
		return array( 'active', __( 'active, a consent plugin reports to it. Services that need consent load after the visitor agreed.', 'geode' ) );
	}

	/* ------------------------------------------------------------------
	 * Admin: saving
	 * ------------------------------------------------------------------ */

	/**
	 * Save the section before the generic handler (priority 3 on admin_post_geode_save, after verification codes and
	 * Plausible). Reads every field with its own sanitizer, lets the pasted Matomo code and pasted Google snippets fill the
	 * fields, writes through Store and removes the fields from the request, so the generic handler skips them.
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
		if ( ! isset( $_POST['geode_settings']['ga4_enabled'] ) ) {
			return; // A form without this section.
		}
		$input = array();
		foreach ( self::SWITCHES as $key ) {
			$input[ $key ] = isset( $_POST['geode_settings'][ $key ] ) && '1' === sanitize_key( wp_unslash( $_POST['geode_settings'][ $key ] ) );
		}
		foreach ( self::ID_KEYS as $key ) {
			// The ID fields accept a pasted Google snippet: script tags are kept for reading (Snippets::TAGS), only the ID is stored.
			$input[ $key ] = isset( $_POST['geode_settings'][ $key ] ) && is_string( $_POST['geode_settings'][ $key ] ) ? wp_kses( wp_unslash( $_POST['geode_settings'][ $key ] ), Snippets::TAGS ) : '';
		}
		foreach ( array( 'matomo_url', 'matomo_script' ) as $key ) {
			if ( ! isset( $_POST['geode_settings'][ $key ] ) || ! is_string( $_POST['geode_settings'][ $key ] ) ) {
				$input[ $key ] = '';
				continue;
			}
			// esc_url_raw() turns an address it rejects (e.g. javascript:) into ''; then the typed text goes on, so prepare()
			// reports it and keeps the stored value instead of clearing the field.
			$url           = esc_url_raw( wp_unslash( $_POST['geode_settings'][ $key ] ) );
			$input[ $key ] = '' !== $url ? $url : sanitize_text_field( wp_unslash( $_POST['geode_settings'][ $key ] ) );
		}
		$input['matomo_site_id'] = isset( $_POST['geode_settings']['matomo_site_id'] ) ? sanitize_text_field( wp_unslash( $_POST['geode_settings']['matomo_site_id'] ) ) : '';
		$input['gtm_category']   = isset( $_POST['geode_settings']['gtm_category'] ) ? sanitize_key( wp_unslash( $_POST['geode_settings']['gtm_category'] ) ) : 'marketing';
		// The pasted Matomo code keeps only script tags (Snippets::TAGS); it is read, never stored.
		$snippet = isset( $_POST['geode_matomo_snippet'] ) && is_string( $_POST['geode_matomo_snippet'] ) ? wp_kses( wp_unslash( $_POST['geode_matomo_snippet'] ), Snippets::TAGS ) : '';

		$prepared = self::prepare( $input, $snippet );
		if ( $prepared['errors'] ) {
			Admin::flash_error( implode( ' ', $prepared['errors'] ) );
		}
		foreach ( $prepared['values'] as $key => $value ) {
			Store::set_setting( Connections::ID, $key, $value, 'ui' );
			unset( $_POST['geode_settings'][ $key ] );
		}
	}

	/**
	 * Clean values of the section from the form or the ability geode/update-connections. Keys missing in $input keep
	 * their stored value; a value that cannot be read keeps the stored value and adds an error. A pasted Matomo code
	 * fills the Matomo fields (its disableCookies switches "Without cookies" on, never off).
	 *
	 * @param array  $input          Switches (bool), ga4_id/gtm_id/google_ads_id (ID or snippet after wp_kses()),
	 *                               matomo_url/matomo_script (address), matomo_site_id, gtm_category.
	 * @param string $matomo_snippet Matomo tracking code or URL after wp_kses(), or ''.
	 * @return array{values:array<string,mixed>,errors:string[]}
	 */
	public static function prepare( array $input, string $matomo_snippet = '' ): array {
		$values = array();
		$errors = array();
		foreach ( self::KEYS as $key ) {
			$values[ $key ] = self::setting( $key );
		}
		foreach ( self::SWITCHES as $key ) {
			if ( array_key_exists( $key, $input ) ) {
				$values[ $key ] = (bool) $input[ $key ];
			}
		}
		foreach ( self::ID_KEYS as $service => $key ) {
			if ( ! array_key_exists( $key, $input ) ) {
				continue;
			}
			$text = trim( is_scalar( $input[ $key ] ) ? (string) $input[ $key ] : '' );
			$id   = Snippets::id( $service, $text );
			if ( '' === $text || '' !== $id ) {
				$values[ $key ] = $id;
			} else {
				/* translators: 1: service name such as Google Analytics 4, 2: example of an ID such as G-XXXXXXXXXX */
				$errors[] = sprintf( __( '%1$s: GEODE found no ID like %2$s in the field. The previous value stays.', 'geode' ), self::label( $service ), Snippets::EXAMPLES[ $service ] );
			}
		}
		foreach ( array( 'matomo_url', 'matomo_script' ) as $key ) {
			if ( ! array_key_exists( $key, $input ) ) {
				continue;
			}
			$text  = trim( is_scalar( $input[ $key ] ) ? (string) $input[ $key ] : '' );
			$clean = Plausible::clean_url( $text );
			if ( '' === $text || '' !== $clean ) {
				$values[ $key ] = 'matomo_url' === $key && '' !== $clean && ! Snippets::is_tracker( $clean ) ? trailingslashit( $clean ) : $clean;
			} else {
				$errors[] = 'matomo_url' === $key
					? __( 'Matomo: the Matomo URL is not valid. It must start with https://, http:// or /. The previous value stays.', 'geode' )
					: __( 'Matomo: the script address is not valid. It must start with https://, http:// or /. The previous value stays.', 'geode' );
			}
		}
		if ( array_key_exists( 'matomo_site_id', $input ) ) {
			$text = trim( is_scalar( $input['matomo_site_id'] ) ? (string) $input['matomo_site_id'] : '' );
			$site = Snippets::site_id( $text );
			if ( '' === $text || '' !== $site ) {
				$values['matomo_site_id'] = $site;
			} else {
				$errors[] = __( 'Matomo: the site ID must be a number. The previous value stays.', 'geode' );
			}
		}
		if ( array_key_exists( 'gtm_category', $input ) ) {
			$category = (string) $input['gtm_category'];
			if ( in_array( $category, self::GTM_CATEGORIES, true ) ) {
				$values['gtm_category'] = $category;
			} else {
				$errors[] = 'gtm_category: allowed values are ' . implode( ', ', self::GTM_CATEGORIES ) . '.';
			}
		}
		if ( '' !== trim( $matomo_snippet ) ) {
			$parsed = Snippets::matomo( $matomo_snippet );
			if ( is_wp_error( $parsed ) ) {
				$errors[] = $parsed->get_error_message();
			} else {
				$values['matomo_url']        = $parsed['url'];
				$values['matomo_script']     = $parsed['script'];
				$values['matomo_no_cookies'] = (bool) $values['matomo_no_cookies'] || $parsed['no_cookies'];
				if ( '' !== $parsed['site_id'] ) {
					$values['matomo_site_id'] = Snippets::site_id( $parsed['site_id'] );
				}
			}
		}
		return array(
			'values' => $values,
			'errors' => $errors,
		);
	}
}
