<?php
/**
 * Builds the one JSON-LD @graph of a page. Every node and every list comes from here:
 * global nodes (WebSite, entity, logo, persons), page nodes (WebPage, BreadcrumbList, primary image,
 * Article, author), the additional schema nodes of the site, the page's own JSON-LD (_geode_schema_json)
 * and the extension filters.
 *
 * Rules: the WebPage @id is the canonical URL without fragment; global nodes have fixed @ids
 * ({home}#website, #organization or #person, #logo); page nodes refer to them by @id only;
 * dates and language are computed at runtime; one @id is defined once.
 *
 * Placeholder {home} (1.2.0): in the URLs of persons, in additional nodes and in the page's own JSON-LD it stands for
 * the home URL and is replaced on output ({home}#organization, {home}/about/); stored values keep it, so moving the
 * site from a test address breaks nothing. "#fragment" @ids of the page's own JSON-LD point to the home URL if the
 * fragment belongs to a node of the whole site (built by GEODE, or an additional node on all pages), otherwise to
 * the page URL. Author persons: {author archive URL without fragment}#person.
 *
 * Filters (extension points for add-ons such as GEODE Pro):
 * - geode/schema/node  ( array $node, string $key, array $context ) – one generated node.
 *   Return an empty array to drop it. $key is GEODE's node key, independent of @type:
 *   website, entity, logo, entity_image, person, webpage, breadcrumb, primaryimage, author, article.
 * - geode/schema/graph ( array $nodes, array $context ) – all generated nodes. The additional schema
 *   nodes of the site and then the page's own JSON-LD are merged afterwards, so the page has the last word.
 * - geode/schema/base_url, geode/schema/breadcrumb_home, geode/schema/primary_term.
 * - geode/schema/webpage_name ( string $name, array $context ) – WebPage name (default: the SEO title of a post).
 *
 * @package Geode
 */

namespace Geode\Modules\Schema;

use Geode\Core\Plugin;

defined( 'ABSPATH' ) || exit;

final class Graph {

	/** Allowed @type values for pages with the role "article". */
	const ARTICLE_TYPES = array( 'BlogPosting', 'Article', 'NewsArticle', 'SocialMediaPosting', 'AdvertiserContentArticle', 'SatiricalArticle', 'ScholarlyArticle', 'TechArticle', 'Report' );

	/** WebPage types selectable per page (as in Yoast SEO). */
	const PAGE_TYPES = array( 'WebPage', 'ItemPage', 'AboutPage', 'FAQPage', 'QAPage', 'ProfilePage', 'ContactPage', 'MedicalWebPage', 'CollectionPage', 'CheckoutPage', 'RealEstateListing', 'SearchResultsPage' );

	/** Output order of the generated nodes. */
	const ORDER = array( 'webpage', 'article', 'author', 'primaryimage', 'breadcrumb', 'website', 'entity', 'logo', 'entity_image' );

	/** @var array<string,array> Graph per context key: built once per request. */
	private static $cache = array();

	/** @var array<int,array> Attachment data per request. */
	private static $attachments = array();

	public static function flush(): void {
		self::$cache = array();
	}

	/** Base for global @ids: the home URL with trailing slash, the same for every language. */
	public static function base(): string {
		return (string) apply_filters( 'geode/schema/base_url', trailingslashit( (string) get_option( 'home' ) ) );
	}

	/** Global @id, e.g. id( 'website' ) => https://example.com/#website */
	public static function id( string $fragment ): string {
		return self::base() . '#' . $fragment;
	}

	/** Placeholder for the home URL (see the class comment). */
	const HOME = '{home}';

	/** {home} => home URL: "{home}#organization" => https://example.com/#organization, "{home}/about/" => https://example.com/about/. */
	public static function expand_home( string $value ): string {
		if ( false === strpos( $value, self::HOME ) ) {
			return $value;
		}
		$base = self::base();
		return str_replace( array( self::HOME . '/', self::HOME ), array( $base, $base ), $value );
	}

	/** @id of the person node of a WordPress user: the author archive URL without fragment, plus "#person". */
	public static function author_id( string $author_url ): string {
		$pos = strpos( $author_url, '#' );
		return ( false === $pos ? $author_url : substr( $author_url, 0, $pos ) ) . '#person';
	}

	/**
	 * Fragments ("#organization" => true) of the nodes that belong to the whole site: built by GEODE (website, entity,
	 * logo, person image, persons) and additional nodes shown on all pages.
	 */
	public static function global_fragments( array $s ): array {
		$base = self::base();
		$out  = array();
		foreach ( array_merge( Extra::built_ids( $s ), Extra::ids( $s, 'all' ) ) as $id ) {
			$id = (string) $id;
			if ( 0 === strpos( $id, $base . '#' ) && strlen( $id ) > strlen( $base ) + 1 ) {
				$out[ substr( $id, strlen( $base ) ) ] = true;
			}
		}
		return $out;
	}

	/** Complete JSON-LD document: @context and @graph. */
	public static function document( array $context ): array {
		return array(
			'@context' => 'https://schema.org',
			'@graph'   => self::nodes( $context ),
		);
	}

	/** The nodes of a context, computed once per request and context. */
	public static function nodes( array $context ): array {
		$key = (string) ( $context['key'] ?? '' );
		if ( '' !== $key && isset( self::$cache[ $key ] ) ) {
			return self::$cache[ $key ];
		}
		$nodes = self::build( $context );
		if ( '' !== $key ) {
			self::$cache[ $key ] = $nodes;
		}
		return $nodes;
	}

	/** Global nodes (logo, entity, website) for given settings. Used for before/after previews. */
	public static function global_nodes( array $settings, array $context ): array {
		return self::finalize( array_values( self::global_parts( $settings, $context ) ) );
	}

	/**
	 * The page's own JSON-LD as a list of nodes. Accepts {"@graph": [...]}, a list of nodes or
	 * a single node. {home} is replaced at any depth; @ids starting with "#" are resolved against the home URL if the
	 * fragment is in $global (global_fragments()), otherwise against the page URL.
	 *
	 * @param array<string,bool> $global Fragments of the nodes of the whole site.
	 * @return array|null Nodes, or null if the value is not a JSON object or array.
	 */
	public static function parse_custom( string $raw, string $page_url, array $global = array() ): ?array {
		$data = json_decode( $raw, true );
		if ( ! is_array( $data ) ) {
			return null;
		}
		if ( isset( $data['@graph'] ) && is_array( $data['@graph'] ) ) {
			$list = $data['@graph'];
		} elseif ( self::is_list( $data ) ) {
			$list = $data;
		} else {
			$list = array( $data );
		}
		$out = array();
		foreach ( $list as $node ) {
			if ( ! is_array( $node ) || self::is_list( $node ) ) {
				continue;
			}
			unset( $node['@context'] );
			$out[] = self::resolve_ids( $node, $page_url, $global );
		}
		return $out;
	}

	/**
	 * Merge extra nodes into a graph. A node with the @id of an existing node replaces that
	 * node's properties one by one (the extra value wins, lists are replaced, null removes the
	 * property). Nodes with a new or no @id are appended.
	 */
	public static function merge( array $nodes, array $extra ): array {
		$nodes = array_values( $nodes );
		$index = array();
		foreach ( $nodes as $i => $node ) {
			$id = self::id_of( $node );
			if ( '' !== $id ) {
				$index[ $id ] = $i;
			}
		}
		foreach ( $extra as $node ) {
			if ( ! is_array( $node ) ) {
				continue;
			}
			$id = self::id_of( $node );
			if ( '' !== $id && isset( $index[ $id ] ) ) {
				$i = $index[ $id ];
				foreach ( $node as $property => $value ) {
					if ( null === $value ) {
						unset( $nodes[ $i ][ $property ] );
					} else {
						$nodes[ $i ][ $property ] = $value;
					}
				}
				continue;
			}
			$nodes[] = $node;
			if ( '' !== $id ) {
				$index[ $id ] = count( $nodes ) - 1;
			}
		}
		return $nodes;
	}

	public static function is_list( array $value ): bool {
		return array() === $value || array_keys( $value ) === range( 0, count( $value ) - 1 );
	}

	/** Image data of an attachment: url, width, height, caption. Empty array if not an image. */
	public static function attachment( int $id ): array {
		if ( isset( self::$attachments[ $id ] ) ) {
			return self::$attachments[ $id ];
		}
		$data = array();
		$src  = $id > 0 ? wp_get_attachment_image_src( $id, 'full' ) : false;
		if ( is_array( $src ) && ! empty( $src[0] ) ) {
			$data = array(
				'url'    => (string) $src[0],
				'width'  => (int) $src[1],
				'height' => (int) $src[2],
			);
		} elseif ( $id > 0 ) {
			// SVG and other images WordPress cannot resize.
			$file = wp_get_attachment_url( $id );
			if ( $file && 0 === strpos( (string) get_post_mime_type( $id ), 'image/' ) ) {
				$data = array( 'url' => (string) $file );
			}
		}
		if ( $data ) {
			$caption = wp_get_attachment_caption( $id );
			if ( ! $caption ) {
				$caption = get_post_meta( $id, '_wp_attachment_image_alt', true );
			}
			$data['caption'] = Context::text( $caption );
		}
		self::$attachments[ $id ] = $data;
		return $data;
	}

	/** ISO 8601 date with the site's time zone offset, from the GMT value (local value as fallback). */
	public static function date( string $gmt, string $local = '' ): string {
		$zero = '0000-00-00 00:00:00';
		try {
			if ( '' !== $gmt && $zero !== $gmt ) {
				$date = new \DateTimeImmutable( $gmt, new \DateTimeZone( 'UTC' ) );
			} elseif ( '' !== $local && $zero !== $local ) {
				$date = new \DateTimeImmutable( $local, wp_timezone() );
			} else {
				return '';
			}
			return $date->setTimezone( wp_timezone() )->format( 'c' );
		} catch ( \Exception $e ) {
			return '';
		}
	}

	/* ------------------------------------------------------------------ */

	private static function build( array $context ): array {
		$settings = Entity::settings();
		$globals  = self::global_parts( $settings, $context );
		$all      = array_merge( self::page_parts( $settings, $context, $globals ), $globals );

		$nodes = array();
		foreach ( self::ORDER as $key ) {
			if ( isset( $all[ $key ] ) ) {
				$nodes[] = $all[ $key ];
				unset( $all[ $key ] );
			}
		}
		// Persons (keys "person:{slug}") after the fixed nodes.
		foreach ( $all as $node ) {
			$nodes[] = $node;
		}

		/**
		 * All generated nodes of the page, before the page's own JSON-LD is merged.
		 *
		 * @param array $nodes   List of nodes.
		 * @param array $context Context (type, post, role, url, language, ...).
		 */
		$nodes = apply_filters( 'geode/schema/graph', $nodes, $context );
		$nodes = is_array( $nodes ) ? array_values( array_filter( $nodes, 'is_array' ) ) : array();

		// Additional schema of the site (all pages, or the home page only).
		$extra = Extra::for_context( $settings, $context );
		if ( $extra ) {
			$nodes = self::merge( $nodes, $extra );
		}

		$post = $context['post'] ?? null;
		if ( $post instanceof \WP_Post ) {
			$raw    = trim( (string) get_post_meta( $post->ID, Schema::META_KEY, true ) );
			$custom = '' !== $raw ? self::parse_custom( $raw, (string) $context['url'], self::global_fragments( $settings ) ) : null;
			if ( $custom ) {
				$nodes = self::merge( $nodes, $custom );
			}
		}
		return self::finalize( $nodes );
	}

	/** Logo, person image, entity, website and persons, keyed by node key (persons: "person:{slug}"). */
	private static function global_parts( array $s, array $context ): array {
		$lang  = (string) ( $context['language'] ?? '' );
		$name  = Entity::name( $s );
		$parts = array();

		if ( Entity::is_person( $s ) ) {
			$image = Entity::image_data( $s['image'] ?? '' );
			if ( $image ) {
				$parts = self::put( $parts, 'entity_image', self::image_node( self::id( 'personimage' ), $image, $lang, $name ), $context );
			} else {
				$logo = Entity::image_data( $s['logo'] ?? '' );
				if ( $logo ) {
					$parts = self::put( $parts, 'logo', self::image_node( self::id( 'logo' ), $logo, $lang, $name ), $context );
				}
			}
		} else {
			$logo = Entity::image_data( $s['logo'] ?? '' );
			if ( $logo ) {
				$parts = self::put( $parts, 'logo', self::image_node( self::id( 'logo' ), $logo, $lang, $name ), $context );
			}
		}

		$parts = self::put( $parts, 'entity', Entity::node( $s, self::node_id( $parts, 'logo' ), self::node_id( $parts, 'entity_image' ) ), $context );

		$website = array(
			'@type'       => 'WebSite',
			'@id'         => self::id( 'website' ),
			'url'         => self::base(),
			'name'        => Context::text( get_bloginfo( 'name' ) ),
			'description' => Context::text( get_bloginfo( 'description' ) ),
			'publisher'   => self::ref( $parts, 'entity' ),
			'inLanguage'  => $lang,
		);
		if ( ! empty( $s['search_action'] ) ) {
			$target                     = home_url( '/' );
			$target                    .= ( false === strpos( $target, '?' ) ? '?' : '&' ) . 's={search_term_string}';
			$website['potentialAction'] = array(
				array(
					'@type'       => 'SearchAction',
					'target'      => array(
						'@type'       => 'EntryPoint',
						'urlTemplate' => $target,
					),
					'query-input' => array(
						'@type'         => 'PropertyValueSpecification',
						'valueRequired' => true,
						'valueName'     => 'search_term_string',
					),
				),
			);
		}
		$parts = self::put( $parts, 'website', $website, $context );

		foreach ( Persons::all( $s ) as $person ) {
			$parts = self::put( $parts, 'person', Persons::node( $person, $s ), $context, 'person:' . $person['slug'] );
		}
		return $parts;
	}

	/** Primary image, breadcrumb, author, web page and article, keyed by node key. */
	private static function page_parts( array $s, array $context, array $globals ): array {
		$url  = (string) ( $context['url'] ?? '' );
		$type = (string) ( $context['type'] ?? '' );
		if ( '' === $url || in_array( $type, array( 'search', '404', 'other' ), true ) ) {
			return array();
		}
		$lang       = (string) ( $context['language'] ?? '' );
		$post       = isset( $context['post'] ) && $context['post'] instanceof \WP_Post ? $context['post'] : null;
		$is_article = $post && 'article' === ( $context['role'] ?? '' );
		// Article type per page (Yoast: schema_article_type): "none" switches the article off, a type switches it on.
		$article_override = $post ? (string) get_post_meta( $post->ID, '_geode_article_type', true ) : '';
		if ( 'none' === $article_override ) {
			$is_article = false;
		} elseif ( in_array( $article_override, self::ARTICLE_TYPES, true ) ) {
			$is_article = true;
		}
		$entity     = self::ref( $globals, 'entity' );
		$parts      = array();

		// Primary image from the featured image.
		if ( $post ) {
			$thumb = (int) get_post_thumbnail_id( $post );
			$image = $thumb > 0 ? self::attachment( $thumb ) : array();
			if ( $image ) {
				$parts = self::put( $parts, 'primaryimage', self::image_node( $url . '#primaryimage', $image, $lang, '' ), $context );
			}
		}

		// Breadcrumb: the only place where its list is created.
		$items = self::breadcrumb_items( $context );
		if ( count( $items ) > 1 ) {
			$list = array();
			foreach ( $items as $i => $item ) {
				$list[] = array(
					'@type'    => 'ListItem',
					'position' => $i + 1,
					'name'     => '' !== $item['name'] ? $item['name'] : $item['url'],
					'item'     => $item['url'],
				);
			}
			$parts = self::put(
				$parts,
				'breadcrumb',
				array(
					'@type'           => 'BreadcrumbList',
					'@id'             => $url . '#breadcrumb',
					'itemListElement' => $list,
				),
				$context
			);
		}

		// Author: of an article, or the subject of an author archive.
		$user = null;
		if ( 'author' === $type && isset( $context['author'] ) && $context['author'] instanceof \WP_User ) {
			$user = $context['author'];
		} elseif ( $is_article ) {
			$found = get_userdata( (int) $post->post_author );
			$user  = $found instanceof \WP_User ? $found : null;
		}
		// A person of the site linked to this user replaces the author node.
		$author_ref = null;
		if ( $user ) {
			$linked = Persons::for_user( $s, (int) $user->ID );
			if ( $linked ) {
				$author_ref = array( '@id' => Persons::id( $linked ) );
			} else {
				$parts      = self::put( $parts, 'author', self::author_node( $user ), $context );
				$author_ref = self::ref( $parts, 'author' );
			}
		}

		// Web page.
		$front_id = 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_on_front' ) : 0;
		$is_front = 'home' === $type || ( $post && $front_id > 0 && (int) $post->ID === $front_id );
		$role     = (string) ( $context['role'] ?? '' );
		$webpage  = array(
			'@type'       => self::webpage_type( $context ),
			'@id'         => $url,
			'url'         => $url,
			'name'        => self::webpage_name( $context ),
			'description' => (string) ( $context['description'] ?? '' ),
			'isPartOf'    => self::ref( $globals, 'website' ),
			'inLanguage'  => $lang,
		);
		if ( $post ) {
			$webpage['datePublished'] = self::date( (string) $post->post_date_gmt, (string) $post->post_date );
			$webpage['dateModified']  = self::date( (string) $post->post_modified_gmt, (string) $post->post_modified );
		}
		if ( isset( $parts['primaryimage'] ) ) {
			$webpage['primaryImageOfPage'] = self::ref( $parts, 'primaryimage' );
			$webpage['image']              = self::ref( $parts, 'primaryimage' );
			$webpage['thumbnailUrl']       = self::image_url( $parts );
		}
		$webpage['breadcrumb'] = self::ref( $parts, 'breadcrumb' );
		// The front page is about the entity only if the site represents it: a person with a website elsewhere
		// publishes this site but is not its topic ("about" stays on the About and Contact pages).
		if ( $entity && ( ( $is_front && Entity::represents_site( $s ) ) || in_array( $role, array( 'about', 'contact' ), true ) ) ) {
			$webpage['about'] = $entity;
		}
		if ( $entity && 'about' === $role ) {
			$webpage['mainEntity'] = $entity;
		}
		if ( 'author' === $type && null !== $author_ref ) {
			$webpage['mainEntity'] = $author_ref;
		}
		$parts = self::put( $parts, 'webpage', $webpage, $context );

		// Article.
		if ( $is_article ) {
			$article_type = in_array( $article_override, self::ARTICLE_TYPES, true ) ? $article_override : (string) ( $s['article_type'] ?? '' );
			$page_ref     = self::ref( $parts, 'webpage' );
			$article      = array(
				'@type'            => in_array( $article_type, self::ARTICLE_TYPES, true ) ? $article_type : 'BlogPosting',
				'@id'              => $url . '#article',
				'headline'         => (string) ( $context['name'] ?? '' ),
				'isPartOf'         => $page_ref,
				'mainEntityOfPage' => $page_ref,
				'author'           => null !== $author_ref ? $author_ref : $entity,
				'publisher'        => $entity,
				'datePublished'    => self::date( (string) $post->post_date_gmt, (string) $post->post_date ),
				'dateModified'     => self::date( (string) $post->post_modified_gmt, (string) $post->post_modified ),
				'image'            => self::ref( $parts, 'primaryimage' ),
				'thumbnailUrl'     => self::image_url( $parts ),
				'articleSection'   => self::term_names( $post, 'category' ),
				'keywords'         => self::term_names( $post, 'post_tag' ),
				'inLanguage'       => $lang,
			);
			$parts = self::put( $parts, 'article', $article, $context );
		}
		return $parts;
	}

	/**
	 * WebPage name: the SEO title of a post, as search engines show it (like Yoast SEO), so a front page
	 * titled "Home" in WordPress is not called "Home". Without the Meta module: the post title.
	 */
	private static function webpage_name( array $context ): string {
		$name = (string) ( $context['name'] ?? '' );
		$post = $context['post'] ?? null;
		if ( $post instanceof \WP_Post && Plugin::instance()->is_active( 'meta' ) ) {
			$title = Context::text( \Geode\Modules\Meta\Meta::title_for( $post ) );
			if ( '' !== $title ) {
				$name = $title;
			}
		}
		return (string) apply_filters( 'geode/schema/webpage_name', $name, $context );
	}

	/** WebPage @type from the context and page role. */
	private static function webpage_type( array $context ): string {
		$post = $context['post'] ?? null;
		if ( $post instanceof \WP_Post ) {
			$chosen = (string) get_post_meta( $post->ID, '_geode_page_type', true );
			if ( in_array( $chosen, self::PAGE_TYPES, true ) ) {
				return $chosen;
			}
		}
		switch ( (string) ( $context['type'] ?? '' ) ) {
			case 'author':
				return 'ProfilePage';
			case 'home':
			case 'posts_page':
			case 'term':
			case 'post_type_archive':
			case 'date':
				return 'CollectionPage';
		}
		$map  = array(
			'about'   => 'AboutPage',
			'contact' => 'ContactPage',
			'hub'     => 'CollectionPage',
		);
		$role = (string) ( $context['role'] ?? '' );
		return $map[ $role ] ?? 'WebPage';
	}

	/**
	 * Breadcrumb trail as list of array( name, url ): home, hierarchy or category, current page.
	 * Empty on the home page and where no trail makes sense.
	 */
	private static function breadcrumb_items( array $context ): array {
		return Trail::items( $context );
	}

	/** Person node of a WordPress user with a stable @id: {author archive URL}#person. */
	private static function author_node( \WP_User $user ): array {
		$url  = (string) get_author_posts_url( $user->ID );
		$node = array(
			'@type'       => 'Person',
			'@id'         => self::author_id( $url ),
			'name'        => Context::text( $user->display_name ),
			'url'         => $url,
			'description' => Context::text( get_the_author_meta( 'description', $user->ID ) ),
		);
		$website = Entity::clean_url( (string) $user->user_url );
		if ( '' !== $website && untrailingslashit( $website ) !== untrailingslashit( self::base() ) ) {
			$node['sameAs'] = array( $website );
		}
		return $node;
	}

	private static function image_node( string $id, array $data, string $lang, string $caption ): array {
		$own = isset( $data['caption'] ) ? (string) $data['caption'] : '';
		return array(
			'@type'      => 'ImageObject',
			'@id'        => $id,
			'url'        => $data['url'],
			'contentUrl' => $data['url'],
			'width'      => ! empty( $data['width'] ) ? (int) $data['width'] : null,
			'height'     => ! empty( $data['height'] ) ? (int) $data['height'] : null,
			'caption'    => '' !== $own ? $own : $caption,
			'inLanguage' => $lang,
		);
	}

	/** @return string[] Term names of a post in a taxonomy. */
	private static function term_names( \WP_Post $post, string $taxonomy ): array {
		if ( ! is_object_in_taxonomy( $post->post_type, $taxonomy ) ) {
			return array();
		}
		$terms = get_the_terms( $post, $taxonomy );
		if ( ! is_array( $terms ) ) {
			return array();
		}
		$names = array();
		foreach ( $terms as $term ) {
			$name = Context::text( $term->name );
			if ( '' !== $name ) {
				$names[] = $name;
			}
		}
		return $names;
	}

	/**
	 * Run the node filter and store the node under its key (dropped if the filter empties it).
	 * $slot is the storage key when several nodes share one filter key (persons).
	 */
	private static function put( array $parts, string $key, array $node, array $context, string $slot = '' ): array {
		/**
		 * One generated node.
		 *
		 * @param array  $node    The node.
		 * @param string $key     website|entity|logo|entity_image|person|webpage|breadcrumb|primaryimage|author|article
		 * @param array  $context Context (type, post, role, url, language, ...).
		 */
		$node = apply_filters( 'geode/schema/node', self::clean( $node ), $key, $context );
		if ( is_array( $node ) && array() !== $node ) {
			$parts[ '' !== $slot ? $slot : $key ] = $node;
		}
		return $parts;
	}

	private static function node_id( array $parts, string $key ): string {
		return isset( $parts[ $key ] ) && is_array( $parts[ $key ] ) ? self::id_of( $parts[ $key ] ) : '';
	}

	/** {"@id": ...} of a stored node, or null. */
	private static function ref( array $parts, string $key ): ?array {
		$id = self::node_id( $parts, $key );
		return '' !== $id ? array( '@id' => $id ) : null;
	}

	private static function image_url( array $parts ): ?string {
		$url = $parts['primaryimage']['url'] ?? null;
		return is_string( $url ) && '' !== $url ? $url : null;
	}

	public static function id_of( array $node ): string {
		return isset( $node['@id'] ) && is_string( $node['@id'] ) ? $node['@id'] : '';
	}

	/**
	 * At any depth: {home} in every string becomes the home URL; "#fragment" @ids point to the home URL if the fragment
	 * is in $global, otherwise to $url (for additional nodes $url is the home URL itself).
	 *
	 * @param array<string,bool> $global Fragments of the nodes of the whole site.
	 */
	public static function resolve_ids( array $value, string $url, array $global = array() ): array {
		foreach ( $value as $key => $child ) {
			if ( is_string( $child ) ) {
				$child = self::expand_home( $child );
				if ( '@id' === $key && 0 === strpos( $child, '#' ) ) {
					if ( isset( $global[ $child ] ) ) {
						$child = self::base() . $child;
					} elseif ( '' !== $url ) {
						$child = $url . $child;
					}
				}
				$value[ $key ] = $child;
			} elseif ( is_array( $child ) ) {
				$value[ $key ] = self::resolve_ids( $child, $url, $global );
			}
		}
		return $value;
	}

	/** Remove empty values (null, '', []) at any depth. Keeps 0 and false. */
	private static function clean( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		$list = self::is_list( $value );
		$out  = array();
		foreach ( $value as $key => $child ) {
			$child = self::clean( $child );
			if ( null === $child || '' === $child || array() === $child ) {
				continue;
			}
			$out[ $key ] = $child;
		}
		return $list ? array_values( $out ) : $out;
	}

	/** Clean all nodes and make every @id unique: a repeated @id is merged into the first node. */
	private static function finalize( array $nodes ): array {
		$out   = array();
		$index = array();
		foreach ( $nodes as $node ) {
			if ( ! is_array( $node ) ) {
				continue;
			}
			$node = self::clean( $node );
			if ( ! is_array( $node ) || array() === $node || self::is_list( $node ) ) {
				continue;
			}
			$id = self::id_of( $node );
			if ( '' !== $id && isset( $index[ $id ] ) ) {
				$out[ $index[ $id ] ] = array_merge( $out[ $index[ $id ] ], $node );
				continue;
			}
			$out[] = $node;
			if ( '' !== $id ) {
				$index[ $id ] = count( $out ) - 1;
			}
		}
		return $out;
	}
}
