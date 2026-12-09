<?php
/**
 * The breadcrumb trail of a page, shared by the BreadcrumbList in the schema graph and the visible
 * breadcrumbs (module "breadcrumbs"), so both always show the same path.
 *
 * Per post:
 * - _geode_breadcrumb_title: shorter name of the page in breadcrumbs (Yoast: bctitle).
 * - _geode_primary_category: term id of the primary category (Yoast: primary_category). Used for the trail
 *   and, by the meta module, for %category% in permalinks.
 *
 * Filters: geode/schema/breadcrumb_home, geode/schema/primary_term, geode/breadcrumbs/show_blog_page.
 *
 * @package Geode
 */

namespace Geode\Modules\Schema;

defined( 'ABSPATH' ) || exit;

final class Trail {

	const TITLE_META   = '_geode_breadcrumb_title';
	const PRIMARY_META = '_geode_primary_category';

	/**
	 * Items ( name, url ): home, hierarchy or category, current page.
	 * Empty on the home page and where no trail makes sense.
	 *
	 * @param array $context Page context from Context.
	 * @return array<int,array{name:string,url:string}>
	 */
	public static function items( array $context ): array {
		$type = (string) ( $context['type'] ?? '' );
		$url  = (string) ( $context['url'] ?? '' );
		if ( 'home' === $type || '' === $url ) {
			return array();
		}
		$name  = (string) ( $context['name'] ?? '' );
		$trail = array();
		switch ( $type ) {
			case 'singular':
			case 'posts_page':
				$post = $context['post'] ?? null;
				if ( ! $post instanceof \WP_Post ) {
					return array();
				}
				$front_id = 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_on_front' ) : 0;
				if ( $front_id > 0 && (int) $post->ID === $front_id ) {
					return array();
				}
				$trail = self::post_trail( $post, $front_id );
				$name  = self::post_name( $post, $name );
				break;
			case 'term':
				if ( isset( $context['term'] ) && $context['term'] instanceof \WP_Term ) {
					$trail = self::term_trail( $context['term'], false );
				}
				break;
			case 'author':
			case 'post_type_archive':
			case 'date':
				break;
			default:
				return array();
		}

		$home  = array(
			'name' => Context::text( apply_filters( 'geode/schema/breadcrumb_home', __( 'Home', 'geode' ) ) ),
			'url'  => home_url( '/' ),
		);
		$items = array_merge(
			array( $home ),
			$trail,
			array(
				array(
					'name' => $name,
					'url'  => $url,
				),
			)
		);

		// Drop an entry that repeats the URL of the entry before it (the later one wins).
		$out = array();
		foreach ( $items as $item ) {
			$count = count( $out );
			if ( $count > 0 && untrailingslashit( $out[ $count - 1 ]['url'] ) === untrailingslashit( $item['url'] ) ) {
				array_pop( $out );
			}
			$out[] = $item;
		}
		return array_values( $out );
	}

	/** Name of a post in breadcrumbs: its breadcrumb title if set, else the given name or the post title. */
	public static function post_name( \WP_Post $post, string $fallback = '' ): string {
		$title = get_post_meta( $post->ID, self::TITLE_META, true );
		if ( is_string( $title ) && '' !== trim( $title ) ) {
			return Context::text( $title );
		}
		return '' !== $fallback ? $fallback : Context::text( $post->post_title );
	}

	/** Trail between home and a post: blog page, post type archive, parent pages or category chain. */
	private static function post_trail( \WP_Post $post, int $front_id ): array {
		if ( 'post' === $post->post_type ) {
			$trail = array();
			$blog  = (int) get_option( 'page_for_posts' );
			/**
			 * Show the posts page ("Blog") between home and the category of a post. Default false;
			 * the breadcrumbs module sets it from its settings (Yoast: breadcrumbs-display-blog-page).
			 *
			 * @param bool     $show
			 * @param \WP_Post $post
			 */
			if ( $blog > 0 && 'page' === get_option( 'show_on_front' ) && apply_filters( 'geode/breadcrumbs/show_blog_page', false, $post ) ) {
				$page = get_post( $blog );
				if ( $page instanceof \WP_Post && 'publish' === $page->post_status ) {
					$trail[] = array(
						'name' => self::post_name( $page ),
						'url'  => (string) get_permalink( $page ),
					);
				}
			}
			$category = self::primary_category( $post );
			return $category ? array_merge( $trail, self::term_trail( $category, true ) ) : $trail;
		}
		$trail = array();
		if ( 'page' !== $post->post_type ) {
			$type = get_post_type_object( $post->post_type );
			if ( $type && $type->has_archive ) {
				$link = get_post_type_archive_link( $post->post_type );
				if ( $link ) {
					$trail[] = array(
						'name' => Context::text( $type->labels->name ?? $type->label ),
						'url'  => (string) $link,
					);
				}
			}
		}
		if ( is_post_type_hierarchical( $post->post_type ) ) {
			foreach ( array_reverse( get_post_ancestors( $post ) ) as $ancestor_id ) {
				$ancestor_id = (int) $ancestor_id;
				if ( $ancestor_id === $front_id ) {
					continue;
				}
				$ancestor = get_post( $ancestor_id );
				if ( $ancestor instanceof \WP_Post && 'publish' === $ancestor->post_status ) {
					$trail[] = array(
						'name' => self::post_name( $ancestor ),
						'url'  => (string) get_permalink( $ancestor ),
					);
				}
			}
		}
		return $trail;
	}

	/** Ancestors of a term (and the term itself if asked), from the top down. */
	private static function term_trail( \WP_Term $term, bool $include_self ): array {
		$ids = array_reverse( get_ancestors( $term->term_id, $term->taxonomy, 'taxonomy' ) );
		if ( $include_self ) {
			$ids[] = $term->term_id;
		}
		$trail = array();
		foreach ( $ids as $id ) {
			$item = get_term( (int) $id, $term->taxonomy );
			if ( ! $item instanceof \WP_Term ) {
				continue;
			}
			$link = get_term_link( $item );
			if ( is_wp_error( $link ) ) {
				continue;
			}
			$trail[] = array(
				'name' => Context::text( $item->name ),
				'url'  => (string) $link,
			);
		}
		return $trail;
	}

	/**
	 * Primary category of a post: the one chosen in GEODE (or imported from Yoast) if the post still has it,
	 * else the first one that is not the default category.
	 */
	public static function primary_category( \WP_Post $post ): ?\WP_Term {
		$terms   = get_the_terms( $post, 'category' );
		$terms   = is_array( $terms ) ? array_values( $terms ) : array();
		$chosen  = (int) get_post_meta( $post->ID, self::PRIMARY_META, true );
		$default = (int) get_option( 'default_category' );
		$pick    = null;
		if ( $chosen > 0 ) {
			foreach ( $terms as $term ) {
				if ( (int) $term->term_id === $chosen ) {
					$pick = $term;
					break;
				}
			}
		}
		if ( ! $pick ) {
			foreach ( $terms as $term ) {
				if ( (int) $term->term_id !== $default ) {
					$pick = $term;
					break;
				}
			}
		}
		if ( ! $pick && $terms ) {
			$pick = $terms[0];
		}
		/**
		 * Primary category of a post (breadcrumb). Adapters can return the term chosen in another plugin.
		 *
		 * @param \WP_Term|null $pick
		 * @param \WP_Post      $post
		 */
		$pick = apply_filters( 'geode/schema/primary_term', $pick, $post );
		return $pick instanceof \WP_Term ? $pick : null;
	}
}
