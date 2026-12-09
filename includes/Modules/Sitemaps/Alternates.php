<?php
/**
 * Language versions for xhtml:link rel="alternate" hreflang in the sitemaps.
 *
 * Uses only documented APIs:
 * - WPML: filters wpml_element_trid, wpml_get_element_translations (element types post_{type} and
 *   tax_{taxonomy}; for terms the element id is the term_taxonomy_id) and wpml_default_language.
 * - Polylang: pll_get_post_translations(), pll_get_term_translations(), pll_default_language(),
 *   pll_languages_list( array( 'fields' => 'slug'|'locale' ) ).
 * Other translation plugins can supply versions through the filter geode/sitemaps/alternates.
 *
 * Only indexable versions are listed (noindex works everywhere), and only if there are at least two.
 *
 * @package Geode
 */

namespace Geode\Modules\Sitemaps;

defined( 'ABSPATH' ) || exit;

final class Alternates {

	/** 'wpml', 'polylang' or ''. */
	public static function plugin(): string {
		if ( defined( 'ICL_SITEPRESS_VERSION' ) && has_filter( 'wpml_element_trid' ) ) {
			return 'wpml';
		}
		if ( function_exists( 'pll_get_post_translations' ) && function_exists( 'pll_get_term_translations' ) ) {
			return 'polylang';
		}
		return '';
	}

	/**
	 * @param array<int,\WP_Post> $posts keyed by post id
	 * @return array<int,array<string,string>> post id => hreflang => URL
	 */
	public static function for_posts( array $posts ): array {
		$plugin  = self::plugin();
		$map     = array();
		$default = '';

		if ( 'wpml' === $plugin ) {
			$default = (string) apply_filters( 'wpml_default_language', null ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API filter.
			foreach ( $posts as $id => $post ) {
				$type = 'post_' . $post->post_type;
				$trid = apply_filters( 'wpml_element_trid', null, (int) $id, $type ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API filter.
				if ( empty( $trid ) ) {
					continue;
				}
				$translations = apply_filters( 'wpml_get_element_translations', null, $trid, $type ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API filter.
				if ( ! is_array( $translations ) || count( $translations ) < 2 ) {
					continue;
				}
				foreach ( $translations as $translation ) {
					if ( ! is_object( $translation ) || empty( $translation->element_id ) || empty( $translation->language_code ) ) {
						continue;
					}
					if ( isset( $translation->post_status ) && 'publish' !== $translation->post_status ) {
						continue;
					}
					$code                = (string) $translation->language_code;
					$map[ $id ][ $code ] = array( (int) $translation->element_id, $code );
				}
			}
		} elseif ( 'polylang' === $plugin ) {
			$default = function_exists( 'pll_default_language' ) ? (string) pll_default_language( 'slug' ) : '';
			$locales = self::polylang_locales();
			foreach ( $posts as $id => $post ) {
				$translations = pll_get_post_translations( (int) $id );
				if ( ! is_array( $translations ) || count( $translations ) < 2 ) {
					continue;
				}
				foreach ( $translations as $slug => $translation_id ) {
					$slug                = (string) $slug;
					$map[ $id ][ $slug ] = array( (int) $translation_id, $locales[ $slug ] ?? $slug );
				}
			}
		}

		$result = array();
		if ( $map ) {
			$missing = array();
			foreach ( $map as $versions ) {
				foreach ( $versions as $version ) {
					if ( ! isset( $posts[ $version[0] ] ) ) {
						$missing[] = $version[0];
					}
				}
			}
			$loaded = $posts + Builder::load_posts( $missing );
			foreach ( $map as $id => $versions ) {
				$list = array();
				foreach ( $versions as $key => $version ) {
					$alt = $loaded[ $version[0] ] ?? null;
					if ( $alt instanceof \WP_Post && Indexability::post_is_indexable( $alt ) ) {
						$list[ $key ] = array( $version[1], (string) get_permalink( $alt ) );
					}
				}
				$result[ $id ] = self::finish( $list, $default );
			}
		}

		foreach ( $posts as $id => $post ) {
			/**
			 * Language versions of a post in the sitemap: hreflang => absolute URL.
			 * Return an empty array to print none. Use it for translation plugins other than WPML and Polylang.
			 *
			 * @param array<string,string> $alternates
			 * @param \WP_Post             $post
			 */
			$filtered = apply_filters( 'geode/sitemaps/alternates', $result[ $id ] ?? array(), $post );
			$result[ $id ] = is_array( $filtered ) ? $filtered : array();
		}
		return $result;
	}

	/**
	 * @param array<int,\WP_Term> $terms keyed by term id
	 * @return array<int,array<string,string>> term id => hreflang => URL
	 */
	public static function for_terms( array $terms ): array {
		$plugin  = self::plugin();
		$map     = array();
		$default = '';
		$by      = 'term_id';

		if ( 'wpml' === $plugin ) {
			$by      = 'term_taxonomy_id';
			$default = (string) apply_filters( 'wpml_default_language', null ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API filter.
			foreach ( $terms as $id => $term ) {
				$type = 'tax_' . $term->taxonomy;
				$trid = apply_filters( 'wpml_element_trid', null, (int) $term->term_taxonomy_id, $type ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API filter.
				if ( empty( $trid ) ) {
					continue;
				}
				$translations = apply_filters( 'wpml_get_element_translations', null, $trid, $type ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API filter.
				if ( ! is_array( $translations ) || count( $translations ) < 2 ) {
					continue;
				}
				foreach ( $translations as $translation ) {
					if ( ! is_object( $translation ) || empty( $translation->element_id ) || empty( $translation->language_code ) ) {
						continue;
					}
					$code                = (string) $translation->language_code;
					$map[ $id ][ $code ] = array( (int) $translation->element_id, $code );
				}
			}
		} elseif ( 'polylang' === $plugin ) {
			$default = function_exists( 'pll_default_language' ) ? (string) pll_default_language( 'slug' ) : '';
			$locales = self::polylang_locales();
			foreach ( $terms as $id => $term ) {
				$translations = pll_get_term_translations( (int) $id );
				if ( ! is_array( $translations ) || count( $translations ) < 2 ) {
					continue;
				}
				foreach ( $translations as $slug => $translation_id ) {
					$slug                = (string) $slug;
					$map[ $id ][ $slug ] = array( (int) $translation_id, $locales[ $slug ] ?? $slug );
				}
			}
		}

		$result = array();
		if ( $map ) {
			$ids = array();
			foreach ( $map as $versions ) {
				foreach ( $versions as $version ) {
					$ids[] = $version[0];
				}
			}
			// Loaded straight from the term tables: get_term() may be redirected to the current language.
			$first  = reset( $terms );
			$loaded = Builder::load_terms( $ids, $by, $first instanceof \WP_Term ? (string) $first->taxonomy : '' );
			foreach ( $map as $id => $versions ) {
				$list = array();
				foreach ( $versions as $key => $version ) {
					$alt = $loaded[ $version[0] ] ?? null;
					if ( ! $alt instanceof \WP_Term || (int) $alt->count < 1 || ! Indexability::term_is_indexable( $alt ) ) {
						continue;
					}
					$link = get_term_link( $alt );
					if ( ! is_wp_error( $link ) ) {
						$list[ $key ] = array( $version[1], (string) $link );
					}
				}
				$result[ $id ] = self::finish( $list, $default );
			}
		}

		foreach ( $terms as $id => $term ) {
			/** This filter is documented in Alternates::for_posts(). The second argument is a WP_Term here. */
			$filtered      = apply_filters( 'geode/sitemaps/alternates', $result[ $id ] ?? array(), $term );
			$result[ $id ] = is_array( $filtered ) ? $filtered : array();
		}
		return $result;
	}

	/**
	 * @param array<string,array{0:string,1:string}> $list language key => array( code, URL )
	 * @return array<string,string> hreflang => URL, with x-default, or empty if fewer than two versions
	 */
	private static function finish( array $list, string $default ): array {
		if ( count( $list ) < 2 ) {
			return array();
		}
		$out = array();
		foreach ( $list as $item ) {
			$code = self::hreflang( $item[0] );
			if ( '' !== $code && '' !== $item[1] ) {
				$out[ $code ] = $item[1];
			}
		}
		if ( count( $out ) < 2 ) {
			return array();
		}
		if ( '' !== $default && isset( $list[ $default ] ) ) {
			$out['x-default'] = $list[ $default ][1];
		}
		return $out;
	}

	/** "de_DE_formal" → "de-de", "pt-br" → "pt-br", "zh-hans" → "zh-hans". */
	public static function hreflang( string $code ): string {
		$parts = explode( '-', strtolower( str_replace( '_', '-', trim( $code ) ) ) );
		if ( ! isset( $parts[0] ) || ! preg_match( '/^[a-z]{2,3}$/', $parts[0] ) ) {
			return '';
		}
		$out  = array( $parts[0] );
		$rest = array_slice( $parts, 1 );
		if ( isset( $rest[0] ) && preg_match( '/^[a-z]{4}$/', $rest[0] ) ) {
			$out[] = array_shift( $rest );
		}
		if ( isset( $rest[0] ) && preg_match( '/^([a-z]{2}|[0-9]{3})$/', $rest[0] ) ) {
			$out[] = $rest[0];
		}
		/**
		 * hreflang value for a language code of the translation plugin.
		 *
		 * @param string $hreflang
		 * @param string $code
		 */
		return (string) apply_filters( 'geode/sitemaps/hreflang', implode( '-', $out ), $code );
	}

	/** @return array<string,string> Polylang language slug => locale */
	private static function polylang_locales(): array {
		if ( ! function_exists( 'pll_languages_list' ) ) {
			return array();
		}
		$slugs   = (array) pll_languages_list( array( 'fields' => 'slug' ) );
		$locales = (array) pll_languages_list( array( 'fields' => 'locale' ) );
		if ( count( $slugs ) !== count( $locales ) || ! $slugs ) {
			return array();
		}
		return array_combine( array_map( 'strval', $slugs ), array_map( 'strval', $locales ) );
	}
}
