<?php
/**
 * Removes the category base ("/category/") from category URLs, like Yoast's "stripcategorybase":
 * filtered links, own rewrite rules per category (with parents, feeds, pagination) and a 301 from the old
 * URLs with base to the new ones. Rewrite rules are rebuilt when the setting or a category changes.
 *
 * @package Geode
 */

namespace Geode\Modules\Crawl;

defined( 'ABSPATH' ) || exit;

final class CategoryBase {

	const QUERY_VAR = 'geode_category_redirect';
	const FLUSH_OPT = 'geode_flush_rewrite';

	/** Hooks while the setting is on. */
	public static function register(): void {
		add_filter( 'category_link', array( __CLASS__, 'link' ) );
		add_filter( 'category_rewrite_rules', array( __CLASS__, 'rules' ) );
		add_filter( 'query_vars', array( __CLASS__, 'query_vars' ) );
		add_filter( 'request', array( __CLASS__, 'request' ) );
		foreach ( array( 'created_category', 'edited_category', 'delete_category' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'schedule_flush' ) );
		}
	}

	/** Rebuild the rewrite rules on the next request (after the setting is stored). */
	public static function schedule_flush(): void {
		update_option( self::FLUSH_OPT, 1, false );
	}

	/** On init (late): rebuild the rules once if a change asked for it. */
	public static function maybe_flush(): void {
		if ( get_option( self::FLUSH_OPT ) ) {
			delete_option( self::FLUSH_OPT );
			flush_rewrite_rules( false );
		}
	}

	private static function base(): string {
		$base = trim( (string) get_option( 'category_base' ), '/' );
		return '' !== $base ? $base : 'category';
	}

	/** Permalink front ("blog/" in /blog/%postname%/), without the leading slash. */
	private static function front(): string {
		global $wp_rewrite;
		return $wp_rewrite instanceof \WP_Rewrite ? ltrim( (string) $wp_rewrite->front, '/' ) : '';
	}

	/** @param string $link Category link with base. */
	public static function link( $link ) {
		$link   = (string) $link;
		$needle = '/' . self::front() . self::base() . '/';
		$pos    = strpos( $link, $needle );
		if ( false === $pos ) {
			return $link;
		}
		return substr_replace( $link, '/' . self::front(), $pos, strlen( $needle ) );
	}

	/**
	 * Rewrite rules for every category path, replacing core's category rules.
	 *
	 * @param array $rules Core rules (ignored).
	 */
	public static function rules( $rules ) {
		global $wp_rewrite;
		$front      = self::front();
		$pagination = $wp_rewrite instanceof \WP_Rewrite ? (string) $wp_rewrite->pagination_base : 'page';
		$out        = array();
		$categories = get_categories( array( 'hide_empty' => false ) );
		foreach ( is_array( $categories ) ? $categories : array() as $category ) {
			$path = $category->slug;
			if ( $category->parent && (int) $category->parent !== (int) $category->term_id ) {
				$parents = get_category_parents( (int) $category->parent, false, '/', true );
				if ( is_string( $parents ) ) {
					$path = $parents . $path;
				}
			}
			$path = preg_quote( trim( $path, '/' ), '#' );
			$out[ $front . '(' . $path . ')/(?:feed/)?(feed|rdf|rss|rss2|atom)/?$' ] = 'index.php?category_name=$matches[1]&feed=$matches[2]';
			$out[ $front . '(' . $path . ')/' . $pagination . '/?([0-9]{1,})/?$' ]   = 'index.php?category_name=$matches[1]&paged=$matches[2]';
			$out[ $front . '(' . $path . ')/?$' ]                                     = 'index.php?category_name=$matches[1]';
		}
		// Old URLs with the base: 301 to the new ones.
		$out[ $front . preg_quote( self::base(), '#' ) . '/(.+)$' ] = 'index.php?' . self::QUERY_VAR . '=$matches[1]';
		return $out;
	}

	/** @param array $vars Public query vars. */
	public static function query_vars( $vars ) {
		$vars   = is_array( $vars ) ? $vars : array();
		$vars[] = self::QUERY_VAR;
		return $vars;
	}

	/** @param array $vars Parsed request. */
	public static function request( $vars ) {
		if ( ! is_array( $vars ) || empty( $vars[ self::QUERY_VAR ] ) ) {
			return $vars;
		}
		$path = trim( (string) $vars[ self::QUERY_VAR ], '/' );
		wp_safe_redirect( home_url( '/' . self::front() . user_trailingslashit( $path, 'category' ) ), 301, 'GEODE' );
		exit;
	}
}
