<?php
/**
 * Page role: what a URL is FOR, independent of its post type.
 * Real sites keep blogs as pages, service pages as posts, glossaries as categories.
 * The role drives schema templates, sitemap groups and check thresholds.
 *
 * @package Geode
 */

namespace Geode\Core;

defined( 'ABSPATH' ) || exit;

final class PageRole {

	const META_KEY = '_geode_role';

	/**
	 * Slug beginnings of legal pages (imprint, privacy policy, terms, withdrawal, cookie policy), German and
	 * English. Pages only; matched against the start of the slug ("datenschutzerklaerung", "privacy-policy").
	 */
	const LEGAL_SLUGS = array(
		'impressum', 'imprint', 'legal-notice', 'datenschutz', 'privacy', 'agb', 'terms', 'nutzungsbedingungen',
		'widerruf', 'cookie-richtlinie', 'cookie-policy', 'cookies-policy', 'disclaimer', 'haftungsausschluss',
	);

	/** @return array<string,string> role => label */
	public static function roles(): array {
		return apply_filters(
			'geode/page_roles',
			array(
				'auto'     => __( 'Automatic', 'geode' ),
				'home'     => __( 'Home page', 'geode' ),
				'service'  => __( 'Service / product page', 'geode' ),
				'article'  => __( 'Article / blog post', 'geode' ),
				'glossary' => __( 'Glossary entry', 'geode' ),
				'about'    => __( 'About page', 'geode' ),
				'contact'  => __( 'Contact page', 'geode' ),
				'job'      => __( 'Job posting', 'geode' ),
				'location' => __( 'Location / local landing page', 'geode' ),
				'hub'      => __( 'Overview / hub page', 'geode' ),
				'legal'    => __( 'Legal page (imprint, privacy)', 'geode' ),
				'utility'  => __( 'Utility page (thank you, login)', 'geode' ),
				'page'     => __( 'Other page', 'geode' ),
			)
		);
	}

	/** Effective role of a post: explicit choice, else derived. Never returns "auto". */
	public static function of( $post ): string {
		$post = get_post( $post );
		if ( ! $post ) {
			return 'page';
		}
		$role = (string) get_post_meta( $post->ID, self::META_KEY, true );
		if ( '' !== $role && 'auto' !== $role && array_key_exists( $role, self::roles() ) ) {
			return $role;
		}
		if ( (int) get_option( 'page_on_front' ) === (int) $post->ID ) {
			$role = 'home';
		} elseif ( (int) get_option( 'wp_page_for_privacy_policy' ) === (int) $post->ID || ( 'page' === $post->post_type && self::legal_slug( (string) $post->post_name ) ) ) {
			$role = 'legal';
		} elseif ( 'post' === $post->post_type ) {
			$role = 'article';
		} else {
			$role = 'page';
		}
		return apply_filters( 'geode/page_role', $role, $post );
	}

	private static function legal_slug( string $slug ): bool {
		$slug = strtolower( rawurldecode( $slug ) );
		foreach ( self::LEGAL_SLUGS as $prefix ) {
			if ( 0 === strpos( $slug, $prefix ) ) {
				return true;
			}
		}
		return false;
	}
}
