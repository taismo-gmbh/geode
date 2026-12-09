<?php
/**
 * "Fill from website": candidates for EMPTY entity fields, in this order of sources:
 * 1. existing JSON-LD on the home page (read through the importer's raw mode),
 * 2. Yoast SEO options (wpseo_titles, wpseo_social),
 * 3. WordPress itself (site title, tagline, home URL, custom logo, site icon).
 * Nothing is saved here; the admin page and geode/update-entity apply what the user confirms.
 *
 * @package Geode
 */

namespace Geode\Modules\Schema;

defined( 'ABSPATH' ) || exit;

final class Detector {

	/**
	 * Candidates per field.
	 *
	 * @param bool $homepage Also read the JSON-LD of the home page (one request to the own site).
	 * @return array rows (key, label, current, detected, source, fill), notes
	 */
	public static function candidates( bool $homepage = true ): array {
		$sources = array();
		$notes   = array();
		if ( $homepage ) {
			$plan = Importer::plan_site();
			if ( is_wp_error( $plan ) ) {
				$notes[] = $plan->get_error_message();
			} else {
				$sources['json-ld'] = $plan['fields'];
			}
		}
		$titles = get_option( 'wpseo_titles' );
		if ( is_array( $titles ) ) {
			$social            = get_option( 'wpseo_social' );
			$type              = isset( $titles['company_or_person'] ) && 'person' === $titles['company_or_person'] ? 'person' : 'organization';
			$sources['yoast']  = self::from_yoast( $titles, is_array( $social ) ? $social : array(), $type );
		}
		$sources['wordpress'] = self::from_wordpress();

		$labels   = self::labels();
		$current  = Entity::settings();
		$defaults = Entity::defaults();
		$rows     = array();
		foreach ( Entity::KEYS as $key ) {
			foreach ( $sources as $source => $values ) {
				if ( ! array_key_exists( $key, $values ) ) {
					continue;
				}
				$clean = Schema::clean_entity_value( $key, $values[ $key ] );
				if ( is_wp_error( $clean ) || self::blank( $clean ) ) {
					continue;
				}
				if ( in_array( $key, array( 'logo', 'image' ), true ) ) {
					$clean = Entity::image_url( $clean );
				}
				$now = $current[ $key ] ?? '';
				if ( $clean === $now || ( in_array( $key, array( 'logo', 'image' ), true ) && Entity::image_url( $now ) === $clean ) ) {
					break; // Already set to this value: nothing to show.
				}
				$empty  = self::blank( $now ) || $now === ( $defaults[ $key ] ?? '' );
				$rows[] = array(
					'key'      => $key,
					'label'    => $labels[ $key ] ?? $key,
					'current'  => $now,
					'detected' => $clean,
					'source'   => $source,
					'fill'     => $empty && $clean !== $now,
				);
				break;
			}
		}
		return array(
			'rows'  => $rows,
			'notes' => $notes,
		);
	}

	/** Human readable source names. */
	public static function source_label( string $source ): string {
		$labels = array(
			'json-ld'   => __( 'Structured data on the home page', 'geode' ),
			'yoast'     => __( 'Yoast SEO settings', 'geode' ),
			'wordpress' => __( 'WordPress settings', 'geode' ),
		);
		return $labels[ $source ] ?? $source;
	}

	/** Field labels from the settings definition. */
	public static function labels(): array {
		$out = array();
		foreach ( Schema::fields() as $field ) {
			$out[ $field['key'] ] = $field['label'];
		}
		return $out;
	}

	/** Site title, tagline, home URL, custom logo of the theme, else the site icon. */
	private static function from_wordpress(): array {
		$out     = array(
			'name' => (string) get_bloginfo( 'name' ),
			'url'  => home_url( '/' ),
		);
		$tagline = (string) get_bloginfo( 'description' );
		// WordPress' old default tagline (English or in the site language) is no description of the entity.
		$core_default = 'Just another WordPress site';
		if ( '' !== $tagline && ! in_array( $tagline, array( $core_default, get_translations_for_domain( 'default' )->translate( $core_default ) ), true ) ) {
			$out['description'] = $tagline;
		}
		$logo_id = (int) get_theme_mod( 'custom_logo' );
		$logo    = $logo_id > 0 ? (string) wp_get_attachment_image_url( $logo_id, 'full' ) : '';
		if ( '' === $logo ) {
			$logo = (string) get_site_icon_url( 512 );
		}
		if ( '' !== $logo ) {
			$out['logo'] = $logo;
		}
		return $out;
	}

	/** Yoast options (keys as in WPSEO_Option_Titles / WPSEO_Option_Social) => entity fields. */
	public static function from_yoast( array $titles, array $social, string $type ): array {
		$get = static function ( array $from, string $key ): string {
			return isset( $from[ $key ] ) && is_scalar( $from[ $key ] ) ? trim( (string) $from[ $key ] ) : '';
		};
		$out = array( 'entity_type' => $type );

		if ( 'person' === $type ) {
			$user_id      = (int) $get( $titles, 'company_or_person_user_id' );
			$user         = $user_id > 0 ? get_userdata( $user_id ) : false;
			$out['name']  = $user instanceof \WP_User ? (string) $user->display_name : $get( $titles, 'person_name' );
			$logo_id      = (int) $get( $titles, 'person_logo_id' );
			$out['image'] = $logo_id > 0 ? (string) $logo_id : $get( $titles, 'person_logo' );
			return $out;
		}

		$logo_id               = (int) $get( $titles, 'company_logo_id' );
		$out['name']           = $get( $titles, 'company_name' );
		$out['alternate_name'] = $get( $titles, 'company_alternate_name' );
		$out['legal_name']     = $get( $titles, 'org-legal-name' );
		$out['logo']           = $logo_id > 0 ? (string) $logo_id : $get( $titles, 'company_logo' );
		$out['description']    = $get( $titles, 'org-description' );
		$out['email']          = $get( $titles, 'org-email' );
		$out['telephone']      = $get( $titles, 'org-phone' );
		$out['founding_date']  = $get( $titles, 'org-founding-date' );
		$out['vat_id']         = $get( $titles, 'org-vat-id' );
		$out['tax_id']         = $get( $titles, 'org-tax-id' );
		$out['duns']           = $get( $titles, 'org-duns' );
		$out['lei_code']       = $get( $titles, 'org-leicode' );
		$out['naics']          = $get( $titles, 'org-naics' );
		$out['iso6523']        = $get( $titles, 'org-iso' );
		$out['employees']      = $get( $titles, 'org-number-employees' );
		// Yoast stores the policy pages as page IDs.
		$policies = array(
			'publishing_principles' => 'publishing_principles_id',
			'ethics_policy'         => 'ethics_policy_id',
			'corrections_policy'    => 'corrections_policy_id',
			'ownership_funding'     => 'ownership_funding_info_id',
			'actionable_feedback'   => 'actionable_feedback_policy_id',
			'diversity_policy'      => 'diversity_policy_id',
			'diversity_staffing'    => 'diversity_staffing_report_id',
		);
		foreach ( $policies as $key => $yoast_key ) {
			$page_id     = (int) $get( $titles, $yoast_key );
			$link        = $page_id > 0 && 'publish' === get_post_status( $page_id ) ? get_permalink( $page_id ) : '';
			$out[ $key ] = is_string( $link ) ? $link : '';
		}

		$profiles = array();
		foreach ( array( 'facebook_site', 'instagram_url', 'linkedin_url', 'myspace_url', 'pinterest_url', 'youtube_url', 'wikipedia_url', 'mastodon_url' ) as $key ) {
			$profiles[] = $get( $social, $key );
		}
		$twitter = ltrim( $get( $social, 'twitter_site' ), '@' );
		if ( '' !== $twitter ) {
			$profiles[] = preg_match( '#^https?://#i', $twitter ) ? $twitter : 'https://x.com/' . $twitter;
		}
		if ( isset( $social['other_social_urls'] ) && is_array( $social['other_social_urls'] ) ) {
			foreach ( $social['other_social_urls'] as $url ) {
				$profiles[] = is_string( $url ) ? $url : '';
			}
		}
		$out['same_as'] = Entity::url_list( $profiles );
		return $out;
	}

	private static function blank( $value ): bool {
		return null === $value || '' === $value || array() === $value;
	}
}
