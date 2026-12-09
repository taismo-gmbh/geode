<?php
/**
 * Page context for the graph: what is shown, which post, its page role, its canonical URL
 * (without fragment) and its language. Built from the current query in the front end, or for
 * a given post or the home page (abilities, admin preview, meta box check).
 *
 * Keys: type, key, post, role, url, name, description, language, term, author, post_type, paged.
 * type: home (latest posts on the front page) | singular | posts_page | term | author |
 *       post_type_archive | date | search | 404 | other
 *
 * Filters:
 * - geode/schema/page_url    ( string $url, array $context ) – canonical URL, used as WebPage @id.
 * - geode/schema/language    ( string $language, array $context ) – language of non-post contexts.
 * - geode/schema/description ( string $text, array $context ) – page description.
 * Posts use the shared filter geode/post_language.
 *
 * @package Geode
 */

namespace Geode\Modules\Schema;

use Geode\Core\PageRole;

defined( 'ABSPATH' ) || exit;

final class Context {

	/** Context of the current front-end request. */
	public static function from_query(): array {
		$paged = max( 1, (int) get_query_var( 'paged' ) );

		if ( is_front_page() && is_home() ) {
			return self::blog_home( $paged );
		}
		if ( is_home() ) {
			$posts_page_id = (int) get_option( 'page_for_posts' );
			$posts_page    = $posts_page_id > 0 ? get_post( $posts_page_id ) : null;
			return $posts_page instanceof \WP_Post ? self::for_post( $posts_page, $paged ) : self::blog_home( $paged );
		}
		if ( is_singular() ) {
			$post = get_queried_object();
			if ( $post instanceof \WP_Post ) {
				return self::for_post( $post );
			}
		}
		if ( is_category() || is_tag() || is_tax() ) {
			$term = get_queried_object();
			if ( $term instanceof \WP_Term ) {
				return self::for_term( $term, $paged );
			}
		}
		if ( is_author() ) {
			$user = get_queried_object();
			if ( $user instanceof \WP_User ) {
				return self::for_author( $user, $paged );
			}
		}
		if ( is_post_type_archive() ) {
			$post_type = get_queried_object();
			if ( $post_type instanceof \WP_Post_Type ) {
				return self::for_post_type( $post_type, $paged );
			}
		}
		if ( is_date() ) {
			return self::for_date( $paged );
		}
		if ( is_search() ) {
			return self::finish( self::base( 'search' ), '' );
		}
		if ( is_404() ) {
			return self::finish( self::base( '404' ), '' );
		}
		return self::finish( self::base( 'other' ), '' );
	}

	/** Context of the home page: the static front page, or the latest posts. */
	public static function for_home(): array {
		if ( 'page' === get_option( 'show_on_front' ) ) {
			$front_id = (int) get_option( 'page_on_front' );
			$front    = $front_id > 0 ? get_post( $front_id ) : null;
			if ( $front instanceof \WP_Post ) {
				return self::for_post( $front );
			}
		}
		return self::blog_home( 1 );
	}

	/** Context for the home page URL or the URL of a post. Null if the URL cannot be resolved. */
	public static function from_url( string $url ): ?array {
		$url = trim( $url );
		if ( '' === $url ) {
			return null;
		}
		$wanted = self::compare_form( $url );
		if ( self::compare_form( home_url( '/' ) ) === $wanted || self::compare_form( (string) get_option( 'home' ) ) === $wanted ) {
			return self::for_home();
		}
		$post_id = url_to_postid( $url );
		$post    = $post_id > 0 ? get_post( $post_id ) : null;
		return $post instanceof \WP_Post ? self::for_post( $post ) : null;
	}

	/** Context of one post or page (any status). */
	public static function for_post( \WP_Post $post, int $paged = 1 ): array {
		$is_posts_page = 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_for_posts' ) === (int) $post->ID;

		$ctx                = self::base( $is_posts_page ? 'posts_page' : 'singular' );
		$ctx['post']        = $post;
		$ctx['post_type']   = $post->post_type;
		$ctx['role']        = PageRole::of( $post );
		$ctx['paged']       = $paged;
		$ctx['key']         = 'post:' . $post->ID . ':' . $paged;
		$ctx['name']        = self::text( $post->post_title );
		$ctx['description'] = self::post_description( $post );
		$ctx['language']    = self::language( apply_filters( 'geode/post_language', get_bloginfo( 'language' ), $post ) );

		$url = self::post_url( $post );
		if ( $paged > 1 ) {
			$url = self::paged_url( $url, $paged );
		}
		return self::finish( $ctx, $url );
	}

	public static function for_term( \WP_Term $term, int $paged = 1 ): array {
		$ctx                = self::base( 'term' );
		$ctx['term']        = $term;
		$ctx['paged']       = $paged;
		$ctx['key']         = 'term:' . $term->term_id . ':' . $paged;
		$ctx['name']        = self::text( $term->name );
		$ctx['description'] = self::text( $term->description );
		$link               = get_term_link( $term );
		return self::finish( $ctx, is_wp_error( $link ) ? '' : self::paged_url( (string) $link, $paged ) );
	}

	public static function for_author( \WP_User $user, int $paged = 1 ): array {
		$ctx                = self::base( 'author' );
		$ctx['author']      = $user;
		$ctx['paged']       = $paged;
		$ctx['key']         = 'author:' . $user->ID . ':' . $paged;
		$ctx['name']        = self::text( $user->display_name );
		$ctx['description'] = self::text( get_the_author_meta( 'description', $user->ID ) );
		return self::finish( $ctx, self::paged_url( (string) get_author_posts_url( $user->ID ), $paged ) );
	}

	public static function for_post_type( \WP_Post_Type $post_type, int $paged = 1 ): array {
		$ctx              = self::base( 'post_type_archive' );
		$ctx['post_type'] = $post_type->name;
		$ctx['paged']     = $paged;
		$ctx['key']       = 'archive:' . $post_type->name . ':' . $paged;
		$ctx['name']      = self::text( $post_type->labels->name ?? $post_type->label );
		$link             = get_post_type_archive_link( $post_type->name );
		return self::finish( $ctx, $link ? self::paged_url( (string) $link, $paged ) : '' );
	}

	/** Date archive of the current query. */
	public static function for_date( int $paged = 1 ): array {
		$year  = (int) get_query_var( 'year' );
		$month = (int) get_query_var( 'monthnum' );
		$day   = (int) get_query_var( 'day' );
		$url   = '';
		if ( $year > 0 ) {
			if ( is_day() && $month > 0 && $day > 0 ) {
				$url = get_day_link( $year, $month, $day );
			} elseif ( is_month() && $month > 0 ) {
				$url = get_month_link( $year, $month );
			} else {
				$url = get_year_link( $year );
			}
		}
		$ctx          = self::base( 'date' );
		$ctx['paged'] = $paged;
		$ctx['key']   = 'date:' . $year . '-' . $month . '-' . $day . ':' . $paged;
		$ctx['name']  = self::text( get_the_archive_title() );
		return self::finish( $ctx, '' !== $url ? self::paged_url( (string) $url, $paged ) : '' );
	}

	/** Latest posts on the front page. */
	public static function blog_home( int $paged = 1 ): array {
		$ctx                = self::base( 'home' );
		$ctx['role']        = 'home';
		$ctx['paged']       = $paged;
		$ctx['key']         = 'home:' . $paged;
		$ctx['name']        = self::text( get_bloginfo( 'name' ) );
		$ctx['description'] = self::text( get_bloginfo( 'description' ) );
		return self::finish( $ctx, self::paged_url( home_url( '/' ), $paged ) );
	}

	/** Plain text: no tags, entities decoded, whitespace collapsed. */
	public static function text( $value ): string {
		return \Geode\Core\Text::plain( $value );
	}

	private static function base( string $type ): array {
		return array(
			'type'        => $type,
			'key'         => $type,
			'post'        => null,
			'role'        => '',
			'url'         => '',
			'name'        => '',
			'description' => '',
			'language'    => '',
			'term'        => null,
			'author'      => null,
			'post_type'   => '',
			'paged'       => 1,
		);
	}

	private static function finish( array $ctx, string $url ): array {
		$ctx['url'] = self::clean_url( (string) apply_filters( 'geode/schema/page_url', $url, $ctx ) );
		if ( '' === $ctx['language'] ) {
			$ctx['language'] = self::language( apply_filters( 'geode/schema/language', get_bloginfo( 'language' ), $ctx ) );
		}
		$ctx['description'] = self::text( apply_filters( 'geode/schema/description', $ctx['description'], $ctx ) );
		return $ctx;
	}

	/**
	 * Canonical URL of a post: the shared field _geode_canonical if it holds an absolute URL,
	 * else the WordPress canonical (includes the page number of paginated posts), else the permalink.
	 */
	private static function post_url( \WP_Post $post ): string {
		$custom = trim( (string) get_post_meta( $post->ID, '_geode_canonical', true ) );
		if ( '' !== $custom && preg_match( '#^https?://#i', $custom ) ) {
			return $custom;
		}
		$url = wp_get_canonical_url( $post );
		if ( ! $url ) {
			$url = get_permalink( $post );
		}
		return (string) $url;
	}

	/**
	 * The page's own description: the shared field _geode_description unless it still contains
	 * template variables, else the hand-written excerpt. Never generated from the content.
	 */
	private static function post_description( \WP_Post $post ): string {
		$description = (string) get_post_meta( $post->ID, '_geode_description', true );
		if ( '' !== trim( $description ) && false === strpos( $description, '%%' ) && false === strpos( $description, '{{' ) ) {
			return self::text( $description );
		}
		// The excerpt of a password-protected post is protected too.
		$excerpt = '' === (string) $post->post_password ? (string) $post->post_excerpt : '';
		if ( '' !== trim( $excerpt ) ) {
			return self::text( strip_shortcodes( $excerpt ) );
		}
		return '';
	}

	private static function paged_url( string $base, int $paged ): string {
		global $wp_rewrite;
		if ( '' === $base || $paged < 2 ) {
			return $base;
		}
		if ( $wp_rewrite instanceof \WP_Rewrite && $wp_rewrite->using_permalinks() && false === strpos( $base, '?' ) ) {
			return user_trailingslashit( trailingslashit( $base ) . $wp_rewrite->pagination_base . '/' . $paged, 'paged' );
		}
		return add_query_arg( 'paged', $paged, $base );
	}

	/** URL without fragment. */
	private static function clean_url( string $url ): string {
		$url  = trim( $url );
		$hash = strpos( $url, '#' );
		if ( false !== $hash ) {
			$url = substr( $url, 0, $hash );
		}
		return '' === $url ? '' : esc_url_raw( $url );
	}

	/** Language as one string (never a list), e.g. "de-DE". */
	private static function language( $value ): string {
		if ( is_array( $value ) ) {
			$value = reset( $value );
		}
		if ( ! is_string( $value ) ) {
			return '';
		}
		return (string) preg_replace( '/[^A-Za-z0-9-]/', '', str_replace( '_', '-', $value ) );
	}

	private static function compare_form( string $url ): string {
		$url = strtolower( trim( $url ) );
		$url = (string) preg_replace( '#^https?://#', '', $url );
		$url = (string) preg_replace( '/#.*$/', '', $url );
		return untrailingslashit( $url );
	}
}
