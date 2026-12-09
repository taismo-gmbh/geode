<?php
/**
 * One answer to "may this URL appear in search engines and AI briefings?" for sitemaps,
 * llms.txt, Markdown versions and IndexNow: published, no password, viewable type,
 * not noindex, canonical not pointing elsewhere.
 *
 * Uses the meta module when it is active (Meta::is_noindex(), Meta::description_for(),
 * Resolver::term_noindex()), otherwise the shared meta keys directly.
 * Shared by the sitemaps, files and indexnow modules. Candidate for the core.
 *
 * @package Geode
 */

namespace Geode\Modules\Sitemaps;

use Geode\Core\Plugin;
use Geode\Core\PostFields;

defined( 'ABSPATH' ) || exit;

final class Indexability {

	const META_CLASS     = 'Geode\\Modules\\Meta\\Meta';
	const RESOLVER_CLASS = 'Geode\\Modules\\Meta\\Resolver';

	/** @var string[]|null */
	private static $post_types = null;

	/** @var string[]|null */
	private static $taxonomies = null;

	/** Public, viewable post types (attachments excluded), same base list as the core. */
	public static function post_types(): array {
		if ( null !== self::$post_types ) {
			return self::$post_types;
		}
		$types = array();
		foreach ( PostFields::post_types() as $type ) {
			if ( is_post_type_viewable( $type ) ) {
				$types[] = (string) $type;
			}
		}
		if ( did_action( 'wp_loaded' ) ) {
			self::$post_types = $types;
		}
		return $types;
	}

	/** Public, viewable taxonomies without post formats. */
	public static function taxonomies(): array {
		if ( null !== self::$taxonomies ) {
			return self::$taxonomies;
		}
		$list = array();
		foreach ( get_taxonomies( array( 'public' => true ), 'names' ) as $taxonomy ) {
			if ( 'post_format' !== $taxonomy && is_taxonomy_viewable( $taxonomy ) ) {
				$list[] = (string) $taxonomy;
			}
		}
		/**
		 * Taxonomies GEODE may list in sitemaps.
		 *
		 * @param string[] $list
		 */
		$list = array_values( (array) apply_filters( 'geode/taxonomies', $list ) );
		if ( did_action( 'wp_loaded' ) ) {
			self::$taxonomies = $list;
		}
		return $list;
	}

	/** @param \WP_Post|int $post */
	public static function post_is_indexable( $post ): bool {
		$post = $post instanceof \WP_Post ? $post : get_post( $post );
		if ( ! $post instanceof \WP_Post ) {
			return false;
		}
		$ok = 'publish' === $post->post_status
			&& '' === (string) $post->post_password
			&& in_array( $post->post_type, self::post_types(), true )
			&& ! self::post_is_noindex( $post );
		if ( $ok ) {
			$canonical = trim( (string) get_post_meta( $post->ID, '_geode_canonical', true ) );
			if ( '' !== $canonical ) {
				$ok = ! self::is_other_url( $canonical, (string) get_permalink( $post ) );
			}
		}
		/**
		 * Whether a post may appear in sitemaps, llms.txt, Markdown versions and IndexNow pings.
		 *
		 * @param bool     $ok
		 * @param \WP_Post $post
		 */
		return (bool) apply_filters( 'geode/indexable_post', $ok, $post );
	}

	public static function post_is_noindex( \WP_Post $post ): bool {
		if ( self::meta_active() && is_callable( array( self::META_CLASS, 'is_noindex' ) ) ) {
			return (bool) call_user_func( array( self::META_CLASS, 'is_noindex' ), $post );
		}
		return (bool) get_post_meta( $post->ID, '_geode_noindex', true );
	}

	public static function term_is_indexable( \WP_Term $term ): bool {
		if ( self::meta_active() && is_callable( array( self::RESOLVER_CLASS, 'term_noindex' ) ) ) {
			$noindex = (bool) call_user_func( array( self::RESOLVER_CLASS, 'term_noindex' ), $term );
		} else {
			$noindex = (bool) get_term_meta( $term->term_id, '_geode_noindex', true );
		}
		$ok = ! $noindex;
		if ( $ok ) {
			$canonical = trim( (string) get_term_meta( $term->term_id, '_geode_canonical', true ) );
			if ( '' !== $canonical ) {
				$link = get_term_link( $term );
				$ok   = is_wp_error( $link ) || ! self::is_other_url( $canonical, (string) $link );
			}
		}
		/**
		 * Whether a term archive may appear in sitemaps.
		 *
		 * @param bool     $ok
		 * @param \WP_Term $term
		 */
		return (bool) apply_filters( 'geode/indexable_term', $ok, $term );
	}

	/** Author archives: off as a whole when the meta module hides them. */
	public static function authors_are_noindex(): bool {
		if ( self::meta_active() && is_callable( array( self::META_CLASS, 'option' ) ) ) {
			return (bool) call_user_func( array( self::META_CLASS, 'option' ), 'noindex_author' );
		}
		return false;
	}

	/** One-line description of a post for llms.txt: meta module, own field, excerpt. Plain text. */
	public static function description_for( \WP_Post $post ): string {
		$text = '';
		if ( self::meta_active() && is_callable( array( self::META_CLASS, 'description_for' ) ) ) {
			$value = call_user_func( array( self::META_CLASS, 'description_for' ), $post );
			$text  = is_scalar( $value ) ? (string) $value : '';
		}
		if ( '' === trim( $text ) ) {
			$text = (string) get_post_meta( $post->ID, '_geode_description', true );
		}
		if ( '' === trim( $text ) ) {
			$text = (string) $post->post_excerpt;
		}
		return self::plain( $text );
	}

	/** True if $target points to another page than $own (scheme, trailing slash and fragment ignored). */
	public static function is_other_url( string $target, string $own ): bool {
		return self::normalize_url( $target ) !== self::normalize_url( $own );
	}

	public static function normalize_url( string $url ): string {
		$url = trim( $url );
		if ( '' !== $url && '/' === $url[0] && ( ! isset( $url[1] ) || '/' !== $url[1] ) ) {
			$url = home_url( $url );
		}
		$url = (string) preg_replace( '#^(https?:)?//#i', '', $url );
		$url = (string) preg_replace( '/#.*$/', '', $url );
		return strtolower( untrailingslashit( $url ) );
	}

	/** Plain text: no tags, entities decoded, white space collapsed. */
	public static function plain( $text ): string {
		return \Geode\Core\Text::plain( $text );
	}

	private static function meta_active(): bool {
		return Plugin::instance()->is_active( 'meta' );
	}
}
