<?php
/**
 * Abilities of the connections module (1.3.0, part of PLUGIN-11): read and change verification codes, Plausible
 * Analytics and the services of "Analytics & tracking" (Matomo, Google Analytics 4, Google Tag Manager, Google Ads,
 * consent settings).
 *
 * - geode/get-connections (read): stored settings, the state of each service as the page shows it, the consent setup.
 * - geode/update-connections (write, dry run by default): known settings and pasted snippets, cleaned exactly like the
 *   form of GEODE > Connections (verification codes: Connections::sanitize_code(), Plausible: Plausible::prepare(),
 *   tracking: Tracking::prepare()). Nothing is written while one value cannot be read. Every change goes through Store
 *   (source "ability"), so it is logged and geode/revert-change restores it; the result lists the change ids.
 * Ability descriptions and messages to agents are English and not translated (like the other abilities).
 *
 * @package Geode
 */

namespace Geode\Modules\Connections;

use Geode\Core\Changelog;
use Geode\Core\Installer;
use Geode\Core\Settings;
use Geode\Core\Store;

defined( 'ABSPATH' ) || exit;

final class Api {

	/** Plausible settings (keys of Plausible::settings_fields()). */
	const PLAUSIBLE_KEYS = array( 'plausible_enabled', 'plausible_script', 'plausible_generation', 'plausible_domain', 'plausible_api', 'plausible_outbound', 'plausible_downloads', 'plausible_404', 'plausible_exclude_editors' );

	/** Snippet inputs of geode/update-connections. */
	const SNIPPETS = array( 'plausible', 'matomo', 'ga4', 'gtm', 'google_ads' );

	/**
	 * Definitions for Connections::abilities().
	 *
	 * @param array<int,array> $fields Settings fields of the connections module.
	 */
	public static function definitions( array $fields ): array {
		$properties = array();
		foreach ( $fields as $field ) {
			$properties[ $field['key'] ] = self::schema_for( $field );
		}
		$snippets = array();
		foreach ( self::SNIPPETS as $name ) {
			$snippets[ $name ] = array(
				'type'      => 'string',
				'maxLength' => Snippets::MAX_INPUT,
			);
		}
		$snippets['plausible']['description']  = 'Plausible snippet (Site settings > Site installation), script address or domain.';
		$snippets['matomo']['description']     = 'Matomo JavaScript tracking code or the Matomo URL.';
		$snippets['ga4']['description']        = 'Google tag (gtag.js) or the measurement ID G-....';
		$snippets['gtm']['description']        = 'Google Tag Manager installation code or the container ID GTM-....';
		$snippets['google_ads']['description'] = 'Google tag of Google Ads, an event snippet or the ID AW-....';

		return array(
			'geode/get-connections'    => array(
				'label'       => __( 'Get connections and analytics', 'geode' ),
				'description' => 'Verification codes, Plausible Analytics and the analytics services Matomo, Google Analytics 4 (ga4), Google Tag Manager (gtm) and Google Ads (google_ads): all stored settings, the state of every service as GEODE > Connections shows it (off, incomplete, blocked = needs consent but no WP Consent API is active, no_consent_plugin = WP Consent API without a consent plugin, consent = loads after consent through the WP Consent API, active = loads for every visitor, other_plugin = another plugin adds it, GEODE adds nothing), its consent category and the consent setup (WP Consent API, consent plugin found, borlabs_cookie = Borlabs Cookie is active, which does not report to the WP Consent API: services that need consent belong into Borlabs there, consent_required, Google Consent Mode, editors left out).',
				'readonly'    => true,
				'capability'  => Installer::CAP_MANAGE,
				'execute'     => array( __CLASS__, 'get' ),
			),
			'geode/update-connections' => array(
				'label'       => __( 'Update connections and analytics', 'geode' ),
				'description' => 'Change verification codes, Plausible Analytics and the analytics services Matomo, Google Analytics 4, Google Tag Manager and Google Ads, and the consent settings (consent_required: services that need consent load only after consent through the WP Consent API, without it not at all; consent_mode: Google Consent Mode v2; tracking_exclude_editors). "settings": known keys only, checked like the form (verification codes may be the whole meta tag; ga4_id, gtm_id, google_ads_id may be the whole snippet). "snippets": paste what a service shows; GEODE reads the structured values (IDs, addresses, switches) and never stores the text. Snippets are read after settings and win for the same key. Nothing is saved if a value cannot be read. Returns before and after per changed key, warnings (e.g. a service that needs consent while no WP Consent API is active) and, after saving, change_ids for geode/revert-change and the state of every service.',
				'capability'  => Installer::CAP_MANAGE,
				'idempotent'  => true,
				'input'       => array(
					'settings' => array(
						'type'                 => 'object',
						'properties'           => $properties,
						'additionalProperties' => false,
					),
					'snippets' => array(
						'type'                 => 'object',
						'properties'           => $snippets,
						'additionalProperties' => false,
					),
				),
				'execute'     => array( __CLASS__, 'update' ),
			),
		);
	}

	/** JSON schema of one settings field. */
	private static function schema_for( array $field ): array {
		$description = wp_strip_all_tags( (string) ( $field['label'] ?? '' ) );
		switch ( $field['type'] ?? 'text' ) {
			case 'checkbox':
				return array(
					'type'        => 'boolean',
					'description' => $description,
				);
			case 'select':
				return array(
					'type'        => 'string',
					'enum'        => array_map( 'strval', array_keys( (array) ( $field['options'] ?? array() ) ) ),
					'description' => $description,
				);
			default:
				return array(
					'type'        => 'string',
					'maxLength'   => Snippets::MAX_INPUT,
					'description' => $description,
				);
		}
	}

	/** All settings of the module by key. */
	private static function current(): array {
		$values = array();
		foreach ( Connections::field_keys() as $key ) {
			$values[ $key ] = Settings::get( Connections::ID, $key );
		}
		return $values;
	}

	public static function get( array $input = array(), bool $dry_run = false ): array {
		list( $state, $status ) = Plausible::status();
		$services               = array(
			'plausible' => array(
				'state'         => $state,
				'status'        => $status,
				'needs_consent' => false,
			),
		);
		foreach ( Tracking::SERVICES as $service ) {
			list( $state, $status ) = Tracking::status( $service );
			$services[ $service ]   = array(
				'state'            => $state,
				'status'           => $status,
				'needs_consent'    => Tracking::needs_consent( $service ),
				'consent_category' => Tracking::category( $service ),
				'other_plugin'     => Tracking::other_plugin( $service ),
			);
		}
		list( $state ) = Tracking::consent_status();
		return array(
			'settings'   => self::current(),
			'services'   => $services,
			'consent'    => array(
				'wp_consent_api'           => Tracking::consent_api_active(),
				'consent_plugin_found'     => Tracking::consent_plugin_found(),
				'borlabs_cookie'           => Tracking::borlabs_active(),
				'state'                    => $state,
				'consent_required'         => (bool) Settings::get( Connections::ID, 'consent_required' ),
				'google_consent_mode'      => (bool) Settings::get( Connections::ID, 'consent_mode' ),
				'tracking_exclude_editors' => (bool) Settings::get( Connections::ID, 'tracking_exclude_editors' ),
			),
			'admin_page' => admin_url( 'admin.php?page=geode-connections' ),
		);
	}

	/** @return array|\WP_Error */
	public static function update( array $input, bool $dry_run ) {
		$settings = isset( $input['settings'] ) && is_array( $input['settings'] ) ? $input['settings'] : array();
		$snippets = array();
		foreach ( isset( $input['snippets'] ) && is_array( $input['snippets'] ) ? $input['snippets'] : array() as $name => $text ) {
			if ( is_string( $text ) && '' !== trim( $text ) ) {
				$snippets[ (string) $name ] = $text;
			}
		}
		if ( ! $settings && ! $snippets ) {
			return new \WP_Error( 'geode_no_settings', 'Nothing to change: give settings or snippets.', array( 'status' => 400 ) );
		}
		$unknown = array_diff( array_keys( $settings ), Connections::field_keys() );
		if ( $unknown ) {
			return new \WP_Error( 'geode_unknown_setting', 'Unknown setting(s): ' . implode( ', ', $unknown ) . '.', array( 'status' => 400 ) );
		}

		$new      = array();
		$errors   = array();
		$warnings = array();

		// Verification codes: the code or the whole meta tag, as in the form.
		foreach ( array_keys( Connections::SERVICES ) as $key ) {
			if ( array_key_exists( $key, $settings ) ) {
				$new[ $key ] = Connections::sanitize_code( (string) $settings[ $key ] );
			}
		}

		// Plausible: stored values, the given keys cleaned, then the snippet and normalize() as in the form.
		$given = array_intersect_key( $settings, array_flip( self::PLAUSIBLE_KEYS ) );
		if ( $given || isset( $snippets['plausible'] ) ) {
			$values = array();
			foreach ( self::PLAUSIBLE_KEYS as $key ) {
				$values[ $key ] = Settings::get( Connections::ID, $key );
			}
			foreach ( $given as $key => $value ) {
				$text = is_scalar( $value ) ? trim( (string) $value ) : '';
				switch ( $key ) {
					case 'plausible_script':
					case 'plausible_api':
						$clean = Plausible::clean_url( $text );
						if ( '' !== $text && '' === $clean ) {
							$errors[] = $key . ': not a valid address (https://, http:// or a path starting with /).';
						}
						$values[ $key ] = $clean;
						break;
					case 'plausible_domain':
						$clean = Plausible::clean_domain( $text );
						if ( '' !== $text && '' === $clean ) {
							$errors[] = $key . ': no valid domain.';
						}
						$values[ $key ] = $clean;
						break;
					case 'plausible_generation':
						$values[ $key ] = 'legacy' === $text ? 'legacy' : 'init';
						break;
					default:
						$values[ $key ] = (bool) $value;
				}
			}
			$snippet  = isset( $snippets['plausible'] ) ? wp_kses( $snippets['plausible'], Plausible::SNIPPET_TAGS ) : '';
			$prepared = Plausible::prepare( $values, $snippet );
			if ( '' !== $prepared['error'] ) {
				$errors[] = 'plausible: ' . $prepared['error'];
			}
			if ( $prepared['ignored'] ) {
				$warnings[] = 'plausible: not taken over from the snippet: ' . implode( ', ', $prepared['ignored'] ) . '. Pass them with the filter geode/plausible/init_options.';
			}
			$new += $prepared['values'];
		}

		// Analytics & tracking: given keys and snippets, cleaned like the form (Tracking::prepare()).
		$given = array_intersect_key( $settings, array_flip( Tracking::KEYS ) );
		foreach ( Tracking::ID_KEYS as $service => $key ) {
			if ( isset( $snippets[ $service ] ) ) {
				$given[ $key ] = wp_kses( $snippets[ $service ], Snippets::TAGS );
			} elseif ( isset( $given[ $key ] ) ) {
				$given[ $key ] = wp_kses( (string) $given[ $key ], Snippets::TAGS );
			}
		}
		$matomo = isset( $snippets['matomo'] ) ? wp_kses( $snippets['matomo'], Snippets::TAGS ) : '';
		if ( $given || '' !== $matomo ) {
			$prepared = Tracking::prepare( $given, $matomo );
			$errors   = array_merge( $errors, $prepared['errors'] );
			$new     += $prepared['values'];
			$warnings = array_merge( $warnings, Tracking::warnings( $prepared['values'] ) );
		}

		if ( $errors ) {
			return new \WP_Error( 'geode_invalid_connection', implode( ' ', $errors ), array( 'status' => 400 ) );
		}

		$changes = array();
		foreach ( $new as $key => $value ) {
			$before = Settings::get( Connections::ID, $key );
			if ( ! self::same( $before, $value ) ) {
				$changes[ $key ] = array(
					'before' => $before,
					'after'  => $value,
				);
			}
		}
		$result = array( 'changes' => $changes );
		if ( $warnings ) {
			$result['warnings'] = array_values( array_unique( $warnings ) );
		}
		if ( $dry_run ) {
			return $result;
		}
		$ids = array();
		foreach ( $changes as $key => $change ) {
			if ( Store::set_setting( Connections::ID, $key, $change['after'], 'ability' ) ) {
				$rows = Changelog::query(
					array(
						'object_type' => 'setting',
						'field'       => Connections::ID . '.' . $key,
						'limit'       => 1,
					)
				);
				if ( $rows ) {
					$ids[ $key ] = (int) $rows[0]['id'];
				}
			}
		}
		$result['change_ids'] = (object) $ids;
		$result['services']   = self::get()['services'];
		return $result;
	}

	/** Same comparison as Store: empty values are equal, everything else by JSON. */
	private static function same( $a, $b ): bool {
		$empty = static function ( $value ) {
			return null === $value || '' === $value || array() === $value;
		};
		if ( $empty( $a ) && $empty( $b ) ) {
			return true;
		}
		return wp_json_encode( $a ) === wp_json_encode( $b );
	}
}
