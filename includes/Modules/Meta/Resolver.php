<?php
/**
 * Computes titles, descriptions, robots, canonical URLs and social data at runtime.
 * Nothing is copied into the database: URLs and dates always come from WordPress.
 *
 * @package Geode
 */

namespace Geode\Modules\Meta;

use Geode\Core\PostFields;

defined( 'ABSPATH' ) || exit;

final class Resolver {

	/** Maximum length of generated descriptions (characters). */
	const DESCRIPTION_LENGTH = 155;

	/** Fallback title template for single entries. */
	const DEFAULT_TITLE = '%title% %page% %sep% %sitename%';

	/** @var array|null Data of the current request, computed once. */
	private static $current = null;

	/** @var array|null Site wide variables, computed once. */
	private static $globals = null;

	/** Forget memoized data (tests, unusual loops). */
	public static function reset(): void {
		self::$current = null;
		self::$globals = null;
	}

	/* ------------------------------------------------------------------
	 * Variables and text helpers
	 * ------------------------------------------------------------------ */

	public static function separator(): string {
		$sep = trim( (string) Meta::option( 'separator' ) );
		return '' !== $sep ? $sep : "\u{2013}";
	}

	/** Variables that are the same everywhere on the site. */
	public static function global_vars(): array {
		if ( null === self::$globals ) {
			self::$globals = array(
				'sitename' => self::plain( get_bloginfo( 'name' ) ),
				'tagline'  => self::plain( get_bloginfo( 'description' ) ),
				'sep'      => self::separator(),
				'year'     => (string) wp_date( 'Y' ),
				'search'   => ( ! is_admin() && is_search() ) ? self::plain( get_search_query( false ) ) : '',
			);
		}
		return self::$globals;
	}

	/** Value of %page%: empty on page 1, "– Page 2" from page 2 on. */
	public static function page_var( int $page ): string {
		if ( $page < 2 ) {
			return '';
		}
		/* translators: %d: page number */
		return self::separator() . ' ' . sprintf( __( 'Page %d', 'geode' ), $page );
	}

	public static function current_page(): int {
		return max( 1, (int) get_query_var( 'paged' ), (int) get_query_var( 'page' ) );
	}

	/**
	 * Replace %variables% in a template and tidy the result.
	 *
	 * @param string $template Template with variables.
	 * @param array  $vars     name => value (without percent signs).
	 */
	public static function replace( string $template, array $vars ): string {
		$defaults = array(
			'title'     => '',
			'excerpt'   => '',
			'category'  => '',
			'term'      => '',
			'page'      => '',
			'author'    => '',
			'date'      => '',
			'post_type' => '',
		);
		$vars = array_merge( self::global_vars(), $defaults, $vars );

		/**
		 * Filter the variables before they are replaced. Add-ons can add their own (name => value).
		 *
		 * @param array  $vars
		 * @param string $template
		 */
		$vars  = (array) apply_filters( 'geode/meta/vars', $vars, $template );
		$pairs = array();
		foreach ( $vars as $name => $value ) {
			$pairs[ '%' . $name . '%' ] = is_scalar( $value ) ? (string) $value : '';
		}
		// %customfield(name)% without a value (archives, blocked field, invalid name) is removed, not printed. Only
		// tokens of the template itself: a value that contains such text (e.g. a post title) stays as it is.
		if ( false !== strpos( $template, '%customfield(' ) && preg_match_all( CustomField::ANY_TOKEN_PATTERN, $template, $matches ) ) {
			foreach ( $matches[0] as $token ) {
				if ( ! isset( $pairs[ $token ] ) ) {
					$pairs[ $token ] = '';
				}
			}
		}
		return self::tidy( strtr( $template, $pairs ) );
	}

	/** Collapse white space, double separators and separators at the start or end. */
	public static function tidy( string $text ): string {
		$clean = preg_replace( '/\s+/u', ' ', $text );
		$text  = trim( null === $clean ? $text : $clean );
		$sep   = self::separator();
		if ( '' === $sep || '' === $text ) {
			return $text;
		}
		$quoted = preg_quote( $sep, '/' );
		$clean  = preg_replace( '/(?:\s*' . $quoted . '\s*){2,}/u', ' ' . $sep . ' ', $text );
		$text   = null === $clean ? $text : $clean;
		$clean  = preg_replace( '/^\s*' . $quoted . '\s*|\s*' . $quoted . '\s*$/u', '', $text );
		$text   = null === $clean ? $text : $clean;
		return trim( $text );
	}

	/** Plain text: no tags, entities decoded, white space collapsed. */
	public static function plain( $text ): string {
		return \Geode\Core\Text::plain( $text );
	}

	/** Shorten to $max characters at a word boundary, with an ellipsis. */
	public static function truncate( string $text, int $max = self::DESCRIPTION_LENGTH ): string {
		if ( mb_strlen( $text ) <= $max ) {
			return $text;
		}
		$cut   = mb_substr( $text, 0, $max - 1 );
		$words = preg_replace( '/\s+\S*$/u', '', $cut );
		if ( is_string( $words ) && mb_strlen( $words ) > (int) ( $max * 0.6 ) ) {
			$cut = $words;
		}
		$clean = preg_replace( '/[\s,;:.\-\x{2013}\x{2014}]+$/u', '', $cut );
		return ( null === $clean ? $cut : $clean ) . "\u{2026}";
	}

	/** Excerpt of a post: manual excerpt, else the beginning of the content. Never for protected posts. */
	public static function post_excerpt( \WP_Post $post ): string {
		if ( '' !== (string) $post->post_password ) {
			return '';
		}
		$text = '' !== trim( (string) $post->post_excerpt ) ? (string) $post->post_excerpt : (string) $post->post_content;
		if ( '' === $text ) {
			return '';
		}
		$text  = strip_shortcodes( $text );
		$clean = preg_replace( '/\[\/?[A-Za-z][A-Za-z0-9_\-]*(?:\s[^\]]*)?\]/', ' ', $text );
		$text  = null === $clean ? $text : $clean;
		return self::truncate( self::plain( $text ) );
	}

	/**
	 * Variables of a post. Expensive ones (excerpt, category) are only computed if the template uses them,
	 * custom fields (%customfield(name)%, see CustomField) only those the template names.
	 */
	public static function post_vars( \WP_Post $post, bool $is_current = false, string $template = '%excerpt% %category%' ): array {
		$category = '';
		if ( false !== strpos( $template, '%category%' ) && is_object_in_taxonomy( $post->post_type, 'category' ) ) {
			$categories = get_the_category( $post->ID );
			if ( ! empty( $categories ) ) {
				$category = self::plain( $categories[0]->name );
			}
		}
		$type = get_post_type_object( $post->post_type );
		$vars = array(
			'title'     => self::plain( $post->post_title ),
			'excerpt'   => false !== strpos( $template, '%excerpt%' ) ? self::post_excerpt( $post ) : '',
			'category'  => $category,
			'author'    => self::plain( get_the_author_meta( 'display_name', (int) $post->post_author ) ),
			'date'      => self::plain( get_the_date( '', $post ) ),
			'post_type' => $type ? self::plain( $type->labels->singular_name ) : '',
			'page'      => $is_current ? self::page_var( self::current_page() ) : '',
		);
		return $vars + CustomField::vars( $post, $template );
	}

	/* ------------------------------------------------------------------
	 * Posts
	 * ------------------------------------------------------------------ */

	public static function is_static_front( \WP_Post $post ): bool {
		return 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_on_front' ) === (int) $post->ID;
	}

	/** Is this post the main object of the current frontend request? */
	public static function is_current_post( \WP_Post $post ): bool {
		if ( is_admin() || ! did_action( 'wp' ) ) {
			return false;
		}
		return ( is_singular() || is_home() ) && (int) get_queried_object_id() === (int) $post->ID;
	}

	/**
	 * SEO title of a post.
	 *
	 * @param bool      $use_meta   False ignores the per-post title (automatic value for previews).
	 * @param bool|null $is_current Null: detect.
	 */
	public static function post_title( \WP_Post $post, bool $use_meta = true, ?bool $is_current = null ): string {
		$is_current = null === $is_current ? self::is_current_post( $post ) : $is_current;
		$template   = $use_meta ? trim( (string) get_post_meta( $post->ID, '_geode_title', true ) ) : '';
		if ( '' === $template ) {
			$key      = self::is_static_front( $post ) ? 'title_home' : 'title_pt_' . $post->post_type;
			$template = trim( (string) Meta::option( $key ) );
		}
		if ( '' === $template ) {
			$template = self::DEFAULT_TITLE;
		}
		$title = self::replace( $template, self::post_vars( $post, $is_current, $template ) );
		if ( '' === $title ) {
			$title = self::plain( $post->post_title );
		}
		return (string) apply_filters( 'geode/meta/post_title', $title, $post, $use_meta );
	}

	/** Meta description of a post: own value, template, excerpt, (front page) tagline. */
	public static function post_description( \WP_Post $post, bool $use_meta = true, ?bool $is_current = null ): string {
		$is_current = null === $is_current ? self::is_current_post( $post ) : $is_current;
		$front      = self::is_static_front( $post );
		$candidates = array();
		if ( $use_meta ) {
			$candidates[] = (string) get_post_meta( $post->ID, '_geode_description', true );
		}
		$candidates[] = (string) Meta::option( $front ? 'desc_home' : 'desc_pt_' . $post->post_type );

		$description = '';
		foreach ( $candidates as $template ) {
			if ( '' === trim( $template ) ) {
				continue;
			}
			$description = self::replace( $template, self::post_vars( $post, $is_current, $template ) );
			if ( '' !== $description ) {
				break;
			}
		}
		if ( '' === $description ) {
			$description = self::post_excerpt( $post );
		}
		if ( '' === $description && $front ) {
			$globals     = self::global_vars();
			$description = $globals['tagline'];
		}
		return (string) apply_filters( 'geode/meta/post_description', $description, $post, $use_meta );
	}

	public static function post_noindex( \WP_Post $post ): bool {
		$noindex = (bool) get_post_meta( $post->ID, '_geode_noindex', true );
		if ( ! $noindex ) {
			$key     = 'attachment' === $post->post_type ? 'noindex_attachment' : 'noindex_pt_' . $post->post_type;
			$noindex = (bool) Meta::option( $key );
		}
		/**
		 * Filter whether a post is hidden from search engines. Sitemaps and llms.txt follow this value.
		 *
		 * @param bool     $noindex
		 * @param \WP_Post $post
		 */
		return (bool) apply_filters( 'geode/meta/is_noindex', $noindex, $post );
	}

	public static function post_nofollow( \WP_Post $post ): bool {
		return (bool) get_post_meta( $post->ID, '_geode_nofollow', true );
	}

	/* ------------------------------------------------------------------
	 * Terms
	 * ------------------------------------------------------------------ */

	public static function term_vars( \WP_Term $term, bool $is_current, string $template ): array {
		$name     = self::plain( $term->name );
		$taxonomy = get_taxonomy( $term->taxonomy );
		return array(
			'title'     => $name,
			'term'      => $name,
			'category'  => $name,
			'excerpt'   => false !== strpos( $template, '%excerpt%' ) ? self::truncate( self::plain( $term->description ) ) : '',
			'post_type' => $taxonomy ? self::plain( $taxonomy->labels->singular_name ) : '',
			'page'      => $is_current ? self::page_var( self::current_page() ) : '',
		);
	}

	public static function term_title( \WP_Term $term, bool $use_meta = true, bool $is_current = false ): string {
		$template = $use_meta ? trim( (string) get_term_meta( $term->term_id, '_geode_title', true ) ) : '';
		if ( '' === $template ) {
			$template = trim( (string) Meta::option( 'title_tax_' . $term->taxonomy ) );
		}
		if ( '' === $template ) {
			$template = '%term% %page% %sep% %sitename%';
		}
		$title = self::replace( $template, self::term_vars( $term, $is_current, $template ) );
		return '' !== $title ? $title : self::plain( $term->name );
	}

	public static function term_description( \WP_Term $term, bool $use_meta = true, bool $is_current = false ): string {
		$candidates = array();
		if ( $use_meta ) {
			$candidates[] = (string) get_term_meta( $term->term_id, '_geode_description', true );
		}
		$candidates[] = (string) Meta::option( 'desc_tax_' . $term->taxonomy );
		foreach ( $candidates as $template ) {
			if ( '' === trim( $template ) ) {
				continue;
			}
			$description = self::replace( $template, self::term_vars( $term, $is_current, $template ) );
			if ( '' !== $description ) {
				return $description;
			}
		}
		return self::truncate( self::plain( $term->description ) );
	}

	public static function term_noindex( \WP_Term $term ): bool {
		$noindex = (bool) get_term_meta( $term->term_id, '_geode_noindex', true ) || (bool) Meta::option( 'noindex_tax_' . $term->taxonomy );
		return (bool) apply_filters( 'geode/meta/term_noindex', $noindex, $term );
	}

	/* ------------------------------------------------------------------
	 * URLs and images
	 * ------------------------------------------------------------------ */

	/** Add the page number to an archive URL (pretty permalinks or ?paged=). */
	public static function paged_url( string $base, int $page ): string {
		global $wp_rewrite;
		if ( '' === $base || $page < 2 ) {
			return $base;
		}
		if ( $wp_rewrite instanceof \WP_Rewrite && $wp_rewrite->using_permalinks() && false === strpos( $base, '?' ) ) {
			return user_trailingslashit( trailingslashit( $base ) . $wp_rewrite->pagination_base . '/' . $page, 'paged' );
		}
		return add_query_arg( 'paged', $page, $base );
	}

	/** Open Graph image of a post: own image, featured image, default image. */
	/**
	 * @param \WP_Post|null $post      Post (own social image, featured image).
	 * @param string        $preferred Image of an archive setting, checked before the default image.
	 */
	public static function image_for( $post, string $preferred = '' ): ?array {
		$candidates = array();
		if ( '' !== $preferred ) {
			$candidates[] = $preferred;
		}
		if ( $post instanceof \WP_Post ) {
			$candidates[] = (string) get_post_meta( $post->ID, '_geode_og_image', true );
			$thumbnail    = (int) get_post_thumbnail_id( $post );
			if ( $thumbnail > 0 ) {
				$candidates[] = (string) $thumbnail;
			}
		}
		$candidates[] = (string) Meta::option( 'og_default_image' );
		foreach ( $candidates as $candidate ) {
			$image = self::resolve_image( $candidate );
			if ( $image ) {
				return $image;
			}
		}
		return null;
	}

	/**
	 * Attachment id or URL to array( url, width, height, type, alt ).
	 */
	public static function resolve_image( string $value ): ?array {
		$value = trim( $value );
		if ( '' === $value ) {
			return null;
		}
		$numeric = 1 === preg_match( '/^[0-9]+$/', $value );
		$id      = $numeric ? (int) $value : self::attachment_id_from_url( $value );
		if ( $id > 0 ) {
			$src = wp_get_attachment_image_src( $id, 'full' );
			if ( $src ) {
				return array(
					'url'    => (string) $src[0],
					'width'  => (int) $src[1],
					'height' => (int) $src[2],
					'type'   => (string) get_post_mime_type( $id ),
					'alt'    => self::plain( get_post_meta( $id, '_wp_attachment_image_alt', true ) ),
				);
			}
		}
		if ( $numeric || ! preg_match( '#^https?://#i', $value ) ) {
			return null;
		}
		return array(
			'url'    => $value,
			'width'  => 0,
			'height' => 0,
			'type'   => '',
			'alt'    => '',
		);
	}

	/** URL to attachment id, cached for a day (attachment_url_to_postid runs a query). */
	private static function attachment_id_from_url( string $url ): int {
		$key    = 'geode_img_' . md5( $url );
		$cached = get_transient( $key );
		if ( false !== $cached ) {
			return (int) $cached;
		}
		$id = (int) attachment_url_to_postid( $url );
		set_transient( $key, $id, DAY_IN_SECONDS );
		return $id;
	}

	/* ------------------------------------------------------------------
	 * Current request
	 * ------------------------------------------------------------------ */

	/** Fill title and description of an archive from its two settings. */
	/**
	 * Social title, description and image of author and date archives (Yoast: social-*-author/archive-wpseo).
	 *
	 * @param array  $data    Data of the request (changed in place).
	 * @param string $archive "author" or "date".
	 * @param array  $vars    Template variables of the archive.
	 */
	private static function archive_social( array &$data, string $archive, array $vars ): void {
		$title = trim( (string) Meta::option( 'og_title_' . $archive ) );
		$desc  = trim( (string) Meta::option( 'og_desc_' . $archive ) );
		if ( '' !== $title ) {
			$data['og_title'] = self::replace( $title, $vars );
		}
		if ( '' !== $desc ) {
			$data['og_description'] = self::replace( $desc, $vars );
		}
		$data['archive_image'] = trim( (string) Meta::option( 'og_image_' . $archive ) );
	}

	private static function archive( array &$data, string $title_key, string $desc_key, array $vars, string $title_fallback, string $desc_fallback ): void {
		$template      = trim( (string) Meta::option( $title_key ) );
		$data['title'] = self::replace( '' !== $template ? $template : $title_fallback, $vars );
		$template      = trim( (string) Meta::option( $desc_key ) );
		$description   = '' !== $template ? self::replace( $template, $vars ) : '';
		$data['description'] = '' !== $description ? $description : self::truncate( self::plain( $desc_fallback ) );
	}

	/**
	 * Everything Meta prints for the current request. Computed once, after the main query ran.
	 *
	 * @return array title, description, noindex, nofollow, canonical, url, og_type, og_title, og_description,
	 *               image, published, modified, object
	 */
	public static function current(): array {
		if ( null !== self::$current ) {
			return self::$current;
		}
		$data = array(
			'title'          => '',
			'description'    => '',
			'noindex'        => false,
			'nofollow'       => false,
			'canonical'      => '',
			'url'            => '',
			'og_type'        => 'website',
			'og_title'       => '',
			'og_description' => '',
			'image'          => null,
			'published'      => '',
			'modified'       => '',
			'object'         => null,
		);
		$page    = self::current_page();
		$pagevar = self::page_var( $page );
		$globals = self::global_vars();

		if ( is_404() ) {
			self::archive( $data, 'title_404', '', array(), __( 'Page not found', 'geode' ) . ' %sep% %sitename%', '' );
			$data['noindex'] = true;
		} elseif ( is_search() ) {
			self::archive( $data, 'title_search', '', array( 'page' => $pagevar ), '%search% %page% %sep% %sitename%', '' );
			$data['noindex'] = true;
			$data['url']     = (string) get_search_link();
		} elseif ( is_front_page() && is_home() ) {
			$vars = array(
				'title' => $globals['sitename'],
				'page'  => $pagevar,
			);
			self::archive( $data, 'title_home', 'desc_home', $vars, '%sitename% %page% %sep% %tagline%', $globals['tagline'] );
			$data['url'] = self::paged_url( home_url( '/' ), $page );
		} elseif ( is_home() || is_singular() ) {
			$post = is_home() ? get_post( (int) get_option( 'page_for_posts' ) ) : get_queried_object();
			if ( $post instanceof \WP_Post ) {
				$data['object']      = $post;
				$data['title']       = self::post_title( $post, true, true );
				$data['description'] = self::post_description( $post, true, true );
				$data['noindex']     = self::post_noindex( $post );
				$data['nofollow']    = self::post_nofollow( $post );
				if ( is_home() ) {
					$data['url'] = self::paged_url( (string) get_permalink( $post ), $page );
				} else {
					$canonical   = wp_get_canonical_url( $post );
					$data['url'] = $canonical ? (string) $canonical : (string) get_permalink( $post );
				}
				$custom            = trim( (string) get_post_meta( $post->ID, '_geode_canonical', true ) );
				$data['canonical'] = '' !== $custom ? $custom : $data['url'];
				if ( is_singular() && ! is_front_page() ) {
					$data['og_type']   = 'article';
					$data['published'] = (string) get_post_time( 'c', true, $post );
					$data['modified']  = (string) get_post_modified_time( 'c', true, $post );
				}
				// Social values may contain variables, too (e.g. after a Yoast import).
				$og_title               = trim( (string) get_post_meta( $post->ID, '_geode_og_title', true ) );
				$og_description         = trim( (string) get_post_meta( $post->ID, '_geode_og_description', true ) );
				$data['og_title']       = '' !== $og_title ? self::replace( $og_title, self::post_vars( $post, true, $og_title ) ) : '';
				$data['og_description'] = '' !== $og_description ? self::replace( $og_description, self::post_vars( $post, true, $og_description ) ) : '';
			}
		} elseif ( is_category() || is_tag() || is_tax() ) {
			$term = get_queried_object();
			if ( $term instanceof \WP_Term ) {
				$data['title']       = self::term_title( $term, true, true );
				$data['description'] = self::term_description( $term, true, true );
				$data['noindex']     = self::term_noindex( $term );
				$link                = get_term_link( $term );
				$data['url']         = is_wp_error( $link ) ? '' : self::paged_url( (string) $link, $page );
			}
		} elseif ( is_post_type_archive() ) {
			$type   = get_query_var( 'post_type' );
			$type   = is_array( $type ) ? (string) reset( $type ) : (string) $type;
			$object = get_post_type_object( $type );
			if ( $object ) {
				$label = self::plain( post_type_archive_title( '', false ) );
				$vars  = array(
					'title'     => $label,
					'post_type' => $label,
					'excerpt'   => self::truncate( self::plain( $object->description ) ),
					'page'      => $pagevar,
				);
				self::archive( $data, 'title_ptarchive_' . $type, 'desc_ptarchive_' . $type, $vars, self::DEFAULT_TITLE, (string) $object->description );
				$link        = get_post_type_archive_link( $type );
				$data['url'] = $link ? self::paged_url( (string) $link, $page ) : '';
			}
		} elseif ( is_author() ) {
			$author = get_queried_object();
			if ( $author instanceof \WP_User ) {
				$name = self::plain( $author->display_name );
				$bio  = (string) get_the_author_meta( 'description', $author->ID );
				$vars = array(
					'title'   => $name,
					'author'  => $name,
					'excerpt' => self::truncate( self::plain( $bio ) ),
					'page'    => $pagevar,
				);
				self::archive( $data, 'title_author', 'desc_author', $vars, '%author% %page% %sep% %sitename%', $bio );
				self::archive_social( $data, 'author', $vars );
				$data['noindex'] = (bool) Meta::option( 'noindex_author' ) || 0 === (int) count_user_posts( $author->ID, PostFields::post_types(), true );
				$data['url']     = self::paged_url( (string) get_author_posts_url( $author->ID ), $page );
				$data['og_type'] = 'profile';
			}
		} elseif ( is_date() ) {
			$year  = (int) get_query_var( 'year' );
			$month = (int) get_query_var( 'monthnum' );
			$day   = (int) get_query_var( 'day' );
			$m     = (string) get_query_var( 'm' );
			if ( ! $year && strlen( $m ) >= 4 ) {
				$year  = (int) substr( $m, 0, 4 );
				$month = (int) substr( $m, 4, 2 );
				$day   = (int) substr( $m, 6, 2 );
			}
			if ( is_day() ) {
				$label = get_the_date();
				$link  = get_day_link( $year, $month, $day );
			} elseif ( is_month() ) {
				$label = get_the_date( 'F Y' );
				$link  = get_month_link( $year, $month );
			} else {
				$label = get_the_date( 'Y' );
				$link  = get_year_link( $year );
			}
			$label = self::plain( $label ? $label : (string) $year );
			$vars  = array(
				'title' => $label,
				'date'  => $label,
				'page'  => $pagevar,
			);
			self::archive( $data, 'title_date', 'desc_date', $vars, '%date% %page% %sep% %sitename%', '' );
			self::archive_social( $data, 'date', $vars );
			$data['noindex'] = (bool) Meta::option( 'noindex_date' );
			$data['url']     = self::paged_url( (string) $link, $page );
		}

		if ( '' === $data['canonical'] && ! $data['noindex'] ) {
			$data['canonical'] = $data['url'];
		}
		if ( '' === $data['og_title'] ) {
			$data['og_title'] = $data['title'];
		}
		if ( '' === $data['og_description'] ) {
			$data['og_description'] = $data['description'];
		}
		$data['image'] = self::image_for( $data['object'], (string) ( $data['archive_image'] ?? '' ) );
		unset( $data['archive_image'] );

		/**
		 * Filter everything the Meta module prints for the current request.
		 *
		 * @param array $data
		 */
		self::$current = (array) apply_filters( 'geode/meta/current', $data );
		return self::$current;
	}
}
