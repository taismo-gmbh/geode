<?php
/**
 * Import of existing structured data from the site's own pages.
 *
 * The site fetches its pages server side (loopback). GEODE removes the schema of Yoast SEO, Rank Math and
 * All in One SEO and prints its own graph, so the request carries a short-lived random token
 * (QUERY_ARG, transient TOKEN, 5 minutes) that switches both off for that request only.
 *
 * Home page import: every application/ld+json block is parsed (@graph, lists, nodes split over several
 * blocks with the same @id). The publisher of the website becomes the entity fields, Person nodes become
 * persons, openingHoursSpecification the opening hours. Properties GEODE does not build stay as extension
 * nodes with the @id of the GEODE node; all other nodes (Brand, Service, Book ...) become additional nodes
 * with their original @id. Nodes GEODE builds per page (WebSite, WebPage, BreadcrumbList, the page image)
 * are skipped, except for properties GEODE does not build. Old @ids (e.g. Yoast's logo) are mapped to
 * GEODE's @ids everywhere and remembered in MAP_OPTION for the page import.
 *
 * Page import: published pages in batches; nodes that are neither global nor built by GEODE go to the
 * page's _geode_schema_json (only if it is empty, unless overwrite).
 *
 * @package Geode
 */

namespace Geode\Modules\Schema;

use Geode\Core\PostFields;
use Geode\Core\Store;

defined( 'ABSPATH' ) || exit;

final class Importer {

	const QUERY_ARG = 'geode_raw_schema';

	/** Transient with the token of the raw mode. */
	const TOKEN = 'geode_schema_raw_token';

	/** Internal option: old @id => GEODE @id, written by the home page import. */
	const MAP_OPTION = 'geode_schema_import_map';

	const BATCH     = 5;
	const MAX_BATCH = 20;

	/** Properties whose values are combined into one list when two blocks define the same node. */
	const UNION = array( '@type', 'sameAs', 'award', 'knowsAbout', 'knowsLanguage', 'areaServed', 'memberOf', 'identifier', 'hasCredential', 'alumniOf', 'affiliation', 'subjectOf', 'founder', 'employee', 'brand', 'department', 'subOrganization', 'contactPoint', 'alternateName', 'jobTitle', 'about', 'mentions', 'hasPart' );

	/** Properties of the entity that become fields (or are built by GEODE from them). */
	const ENTITY_KEYS = array( '@type', '@id', '@context', 'name', 'alternateName', 'legalName', 'url', 'logo', 'image', 'description', 'sameAs', 'telephone', 'email', 'address', 'foundingDate', 'slogan', 'vatID', 'geo', 'priceRange', 'openingHoursSpecification', 'founder', 'jobTitle' );

	/** Properties of a person that become person fields. worksFor is built by GEODE. */
	const PERSON_KEYS = array( '@type', '@id', '@context', 'name', 'jobTitle', 'image', 'url', 'description', 'sameAs', 'email' );

	const WEBSITE_KEYS = array( '@type', '@id', '@context', 'url', 'name', 'description', 'publisher', 'inLanguage', 'potentialAction' );

	const WEBPAGE_KEYS = array( '@type', '@id', '@context', 'url', 'name', 'description', 'isPartOf', 'inLanguage', 'datePublished', 'dateModified', 'primaryImageOfPage', 'image', 'thumbnailUrl', 'breadcrumb', 'potentialAction' );

	const ARTICLE_KEYS = array( '@type', '@id', '@context', 'headline', 'name', 'isPartOf', 'mainEntityOfPage', 'author', 'publisher', 'datePublished', 'dateModified', 'image', 'thumbnailUrl', 'articleSection', 'keywords', 'inLanguage', 'wordCount', 'commentCount', 'potentialAction', 'copyrightYear', 'copyrightHolder' );

	/** Further organization types that are not offered in the settings. */
	const MORE_ORG_TYPES = array( 'Airline', 'Consortium', 'Cooperative', 'FundingScheme', 'LibrarySystem', 'PoliticalParty', 'Project', 'ResearchOrganization', 'SearchRescueOrganization', 'WorkersUnion' );

	/** @var bool|null */
	private static $raw = null;

	/* ------------------------------------------------------------------ */
	/* Raw mode (loopback without GEODE's graph)                          */
	/* ------------------------------------------------------------------ */

	/** True if this front-end request carries the valid import token. */
	public static function is_raw_request(): bool {
		if ( null !== self::$raw ) {
			return self::$raw;
		}
		self::$raw = false;
		// Not a form: a loopback request of the importer carries a random one-time token (5 minutes), compared
		// with hash_equals(). It only switches GEODE's own graph off for this response; nothing is changed.
		if ( is_admin() || ! isset( $_GET[ self::QUERY_ARG ] ) || ! is_string( $_GET[ self::QUERY_ARG ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- token checked below, read-only.
			return false;
		}
		$given = sanitize_text_field( wp_unslash( $_GET[ self::QUERY_ARG ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- token checked below, read-only.
		if ( ! preg_match( '/^[A-Za-z0-9]{32}$/', $given ) ) {
			return false;
		}
		$stored    = get_transient( self::TOKEN );
		self::$raw = is_string( $stored ) && 32 === strlen( $stored ) && hash_equals( $stored, $given );
		return self::$raw;
	}

	/** Raw responses must not be cached by page caches. Hooked on template_redirect. */
	public static function raw_headers(): void {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- standard constant read by page cache plugins.
		}
		nocache_headers();
	}

	private static function token( bool $fresh ): string {
		$token = get_transient( self::TOKEN );
		if ( $fresh || ! is_string( $token ) || ! preg_match( '/^[A-Za-z0-9]{32}$/', $token ) ) {
			$token = wp_generate_password( 32, false, false );
			set_transient( self::TOKEN, $token, 5 * MINUTE_IN_SECONDS );
		}
		return $token;
	}

	/**
	 * HTML of one of the site's own pages as visitors would get it without GEODE's graph.
	 *
	 * @return string|\WP_Error
	 */
	public static function fetch( string $url ) {
		$host = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
		if ( '' === $host || strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) !== $host ) {
			return new \WP_Error( 'geode_import_url', 'Only pages of this website can be read.', array( 'status' => 400 ) );
		}
		$hops = 0;
		for ( $attempt = 0; $attempt < 2; $attempt++ ) {
			// Redirects are followed by hand and only within this host, so the token never goes elsewhere.
			$response = wp_remote_get(
				add_query_arg( self::QUERY_ARG, self::token( $attempt > 0 ), $url ),
				array(
					'timeout'     => 15,
					'redirection' => 0,
					'sslverify'   => (bool) apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core filter.
					'headers'     => array( 'Cache-Control' => 'no-cache' ),
					'user-agent'  => 'GEODE structured data import; ' . home_url( '/' ),
				)
			);
			if ( is_wp_error( $response ) ) {
				/* translators: %s: error message */
				return new \WP_Error( 'geode_import_http', sprintf( __( 'The website could not read its own page: %s', 'geode' ), $response->get_error_message() ), array( 'status' => 502 ) );
			}
			$code     = (int) wp_remote_retrieve_response_code( $response );
			$location = (string) wp_remote_retrieve_header( $response, 'location' );
			if ( $code >= 300 && $code < 400 && '' !== $location && $hops < 3 ) {
				$location = remove_query_arg( self::QUERY_ARG, \WP_Http::make_absolute_url( $location, $url ) );
				if ( strtolower( (string) wp_parse_url( $location, PHP_URL_HOST ) ) === $host ) {
					++$hops;
					$url = $location;
					--$attempt;
					continue;
				}
			}
			if ( 200 !== $code ) {
				/* translators: %d: HTTP status code */
				return new \WP_Error( 'geode_import_http', sprintf( __( 'The website answered its own request with HTTP status %d.', 'geode' ), $code ), array( 'status' => 502 ) );
			}
			$body = (string) wp_remote_retrieve_body( $response );
			// GEODE's graph in the answer: the token was not accepted (expired, or a page cache answered). Retry once.
			if ( false === strpos( $body, 'class="geode-schema"' ) ) {
				return $body;
			}
		}
		return new \WP_Error( 'geode_import_raw', __( 'The page still contained the graph of GEODE, so the original structured data could not be read. A page cache may have answered; clear it and try again.', 'geode' ), array( 'status' => 502 ) );
	}

	/* ------------------------------------------------------------------ */
	/* Parsing                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * All JSON-LD blocks of an HTML document.
	 *
	 * @return array[] array( 'source' => yoast|rank-math|aioseo|geode|other, 'nodes' => array[], 'error' => string )
	 */
	public static function extract( string $html ): array {
		if ( ! preg_match_all( '#<script\b([^>]*)>(.*?)</script\s*>#is', $html, $matches, PREG_SET_ORDER ) ) {
			return array();
		}
		$blocks = array();
		foreach ( $matches as $match ) {
			if ( ! preg_match( '#\btype\s*=\s*["\']?application/ld\+json#i', $match[1] ) ) {
				continue;
			}
			$source = 'other';
			if ( preg_match( '#\bclass\s*=\s*["\']([^"\']*)#i', $match[1], $class ) ) {
				foreach ( array( 'yoast-schema-graph' => 'yoast', 'rank-math-schema' => 'rank-math', 'aioseo-schema' => 'aioseo', 'geode-schema' => 'geode' ) as $needle => $name ) {
					if ( false !== strpos( $class[1], $needle ) ) {
						$source = $name;
					}
				}
			}
			$json = trim( (string) preg_replace( '#^\s*(?:<!--|/\*\s*<!\[CDATA\[\s*\*/|<!\[CDATA\[)|(?:-->|/\*\s*\]\]>\s*\*/|\]\]>)\s*$#', '', $match[2] ) );
			$data = json_decode( $json, true );
			$ok   = is_array( $data );
			$blocks[] = array(
				'source' => $source,
				'nodes'  => $ok ? self::nodes_of( $data ) : array(),
				'error'  => $ok ? '' : json_last_error_msg(),
			);
		}
		return $blocks;
	}

	/** Blocks without GEODE's own graph (should not be there in raw mode, but never import it). */
	private static function without_geode( array $blocks ): array {
		$out = array();
		foreach ( $blocks as $block ) {
			if ( 'geode' !== $block['source'] ) {
				$out[] = $block;
			}
		}
		return $out;
	}

	/** Top-level nodes of a decoded JSON-LD value (object, list, @graph, nested @graph). */
	private static function nodes_of( array $data ): array {
		if ( isset( $data['@graph'] ) && is_array( $data['@graph'] ) ) {
			return self::nodes_of( $data['@graph'] );
		}
		if ( ! Graph::is_list( $data ) ) {
			unset( $data['@context'] );
			return array( $data );
		}
		$out = array();
		foreach ( $data as $item ) {
			if ( is_array( $item ) ) {
				$out = array_merge( $out, self::nodes_of( $item ) );
			}
		}
		return $out;
	}

	/**
	 * One index over all blocks: nodes merged by @id (nodes without @id get keys "_:n"), definitions embedded
	 * in other nodes, and per node key the @ids of images used as logo or image of organizations and persons
	 * (collected before merging, because a later block may name another logo).
	 */
	public static function index( array $blocks ): array {
		$nodes    = array();
		$embedded = array();
		$images   = array();
		$anon     = 0;
		foreach ( $blocks as $block ) {
			foreach ( (array) ( $block['nodes'] ?? array() ) as $node ) {
				if ( ! is_array( $node ) || array() === $node ) {
					continue;
				}
				unset( $node['@context'] );
				$id  = Graph::id_of( $node );
				$key = '' !== $id ? $id : '_:' . ( ++$anon );
				if ( self::is_org( $node ) || self::is_type( $node, 'Person' ) ) {
					foreach ( array( 'logo', 'image' ) as $property ) {
						foreach ( self::as_list( $node[ $property ] ?? null ) as $value ) {
							$image = is_array( $value ) ? Graph::id_of( $value ) : '';
							if ( '' !== $image ) {
								$images[ $key ][ $image ] = $image;
							}
						}
					}
				}
				$nodes[ $key ] = isset( $nodes[ $key ] ) ? self::merge_node( $nodes[ $key ], $node ) : $node;
				self::collect_embedded( $node, $embedded, true );
			}
		}
		return array(
			'nodes'    => $nodes,
			'embedded' => $embedded,
			'images'   => array_map( 'array_values', $images ),
		);
	}

	private static function collect_embedded( array $value, array &$embedded, bool $top ): void {
		$id = Graph::id_of( $value );
		if ( ! $top && '' !== $id && count( $value ) > 1 ) {
			$embedded[ $id ] = isset( $embedded[ $id ] ) ? self::merge_node( $embedded[ $id ], $value ) : $value;
		}
		foreach ( $value as $child ) {
			if ( is_array( $child ) ) {
				self::collect_embedded( $child, $embedded, false );
			}
		}
	}

	/** Merge two definitions of the same node: lists in UNION are combined, other values: the later one wins. */
	public static function merge_node( array $a, array $b ): array {
		foreach ( $b as $key => $value ) {
			$a[ $key ] = array_key_exists( $key, $a ) ? self::merge_value( (string) $key, $a[ $key ], $value ) : $value;
		}
		return $a;
	}

	private static function merge_value( string $key, $a, $b ) {
		if ( self::blank( $a ) ) {
			return $b;
		}
		if ( self::blank( $b ) || $a === $b ) {
			return $a;
		}
		if ( is_array( $a ) && is_array( $b ) && ! Graph::is_list( $a ) && ! Graph::is_list( $b ) && Graph::id_of( $a ) === Graph::id_of( $b ) ) {
			return self::merge_node( $a, $b );
		}
		if ( ! in_array( $key, self::UNION, true ) ) {
			return $b;
		}
		$out  = array();
		$seen = array();
		foreach ( array_merge( self::as_list( $a ), self::as_list( $b ) ) as $item ) {
			if ( is_string( $item ) ) {
				$sig = strtolower( untrailingslashit( trim( $item ) ) );
			} elseif ( is_array( $item ) && '' !== Graph::id_of( $item ) ) {
				$sig = '@' . Graph::id_of( $item );
			} else {
				$sig = (string) wp_json_encode( $item );
			}
			if ( ! isset( $seen[ $sig ] ) ) {
				$seen[ $sig ] = true;
				$out[]        = $item;
			}
		}
		return 1 === count( $out ) ? $out[0] : $out;
	}

	/* ------------------------------------------------------------------ */
	/* Home page import                                                   */
	/* ------------------------------------------------------------------ */

	/**
	 * Read the home page (and one other page to tell sitewide nodes from home page nodes) and plan the import.
	 *
	 * @return array|\WP_Error Plan, see plan_from_html().
	 */
	public static function plan_site() {
		$home = self::fetch( home_url( '/' ) );
		if ( is_wp_error( $home ) ) {
			return $home;
		}
		$sample      = null;
		$sample_post = self::sample_post();
		if ( $sample_post ) {
			$html   = self::fetch( (string) get_permalink( $sample_post ) );
			$sample = is_wp_error( $html ) ? null : $html;
		}
		return self::plan_from_html( $home, $sample );
	}

	/** A published page or post other than the home page and the posts page. */
	private static function sample_post(): ?\WP_Post {
		$exclude = array_filter( array( (int) get_option( 'page_on_front' ), (int) get_option( 'page_for_posts' ) ) );
		foreach ( array( 'page', 'post' ) as $type ) {
			$posts = get_posts(
				array(
					'post_type'      => $type,
					'post_status'    => 'publish',
					'posts_per_page' => 1,
					'post__not_in'   => $exclude,
					'orderby'        => 'date',
					'order'          => 'DESC',
					'has_password'   => false,
				)
			);
			if ( $posts && $posts[0] instanceof \WP_Post ) {
				return $posts[0];
			}
		}
		return null;
	}

	/**
	 * Plan of the home page import. Nothing is saved.
	 *
	 * @param string      $home_html   HTML of the home page without GEODE's graph.
	 * @param string|null $sample_html HTML of another page: nodes found there as well are sitewide.
	 * @return array fields, persons, opening_hours, extra_nodes (stored format), skipped, id_map, sources, blocks, notes
	 */
	public static function plan_from_html( string $home_html, ?string $sample_html = null ): array {
		$s      = Entity::settings();
		$blocks = self::extract( $home_html );
		$plan   = array(
			'blocks'        => array(),
			'sources'       => array(),
			'fields'        => array(),
			'persons'       => array(),
			'opening_hours' => array(),
			'extra_nodes'   => array(),
			'skipped'       => array(),
			'id_map'        => array(),
			'notes'         => array(),
		);
		foreach ( $blocks as $block ) {
			$plan['blocks'][] = array(
				'source' => $block['source'],
				'nodes'  => count( $block['nodes'] ),
				'error'  => $block['error'],
			);
			if ( 'geode' !== $block['source'] && ! in_array( $block['source'], $plan['sources'], true ) ) {
				$plan['sources'][] = $block['source'];
			}
		}
		$blocks = self::without_geode( $blocks );
		if ( ! $blocks ) {
			$plan['notes'][] = __( 'No structured data (JSON-LD) found on the home page.', 'geode' );
			return $plan;
		}

		$index    = self::index( $blocks );
		$nodes    = $index['nodes'];
		$home_url = (string) Context::for_home()['url'];
		$map      = array();
		$handled  = array();
		$ext      = array();

		// 1. The entity: publisher of the website, else the node with the @id #organization, else the first organization.
		$entity_key = self::find_entity( $index );
		$person_site = false;
		$founders    = array();
		if ( null !== $entity_key ) {
			$entity      = $nodes[ $entity_key ];
			$person_site = ! self::is_org( $entity ) && self::is_type( $entity, 'Person' );
			$new_id      = Graph::id( $person_site ? 'person' : 'organization' );
			$mapped      = self::map_entity( $entity, $index, $person_site );
			$founders    = $mapped['founders'];
			$plan['fields']        = $mapped['fields'];
			$plan['opening_hours'] = $mapped['hours'];
			$plan['notes']         = array_merge( $plan['notes'], $mapped['notes'] );
			$map[ $entity_key ]    = $new_id;
			$handled[ $entity_key ] = true;
			if ( $mapped['rest'] ) {
				$ext[] = array(
					'node'  => array( '@id' => $new_id ) + $mapped['rest'],
					'scope' => 'all',
				);
			}
		} else {
			$plan['notes'][] = __( 'No organization or person found that publishes the website.', 'geode' );
		}

		// 2. Logo and image of the entity: GEODE builds them from the logo / photo field.
		foreach ( null !== $entity_key ? (array) ( $index['images'][ $entity_key ] ?? array() ) : array() as $id ) {
			$map[ $id ]     = Graph::id( $person_site ? 'personimage' : 'logo' );
			$handled[ $id ] = true;
		}

		// 3. Persons (their images are embedded by GEODE).
		$slugs = array();
		$roots = null !== $entity_key ? array( $entity_key ) : array();
		foreach ( $nodes as $key => $node ) {
			if ( isset( $handled[ $key ] ) || ! self::is_type( $node, 'Person' ) || self::is_org( $node ) ) {
				continue;
			}
			$mapped = self::map_person( $node, $index, (string) $key, in_array( (string) $key, $founders, true ), (string) ( $entity_key ?? '' ) );
			$slug   = $mapped['person']['slug'];
			$n      = 2;
			while ( in_array( $mapped['person']['slug'], $slugs, true ) ) {
				$mapped['person']['slug'] = $slug . '-' . $n++;
			}
			$slugs[]           = $mapped['person']['slug'];
			$new_id            = Graph::id( 'person-' . $mapped['person']['slug'] );
			$plan['persons'][] = $mapped['person'];
			$map[ $key ]       = $new_id;
			$handled[ $key ]   = true;
			$roots[]           = (string) $key;
			foreach ( (array) ( $index['images'][ $key ] ?? array() ) as $id ) {
				$handled[ $id ] = true;
			}
			if ( $mapped['rest'] ) {
				$ext[] = array(
					'node'  => array( '@id' => $new_id ) + $mapped['rest'],
					'scope' => 'all',
				);
			}
		}

		// 4. Nodes GEODE builds: website, the home web page, breadcrumb, page image.
		$webpage_key = self::find_webpage( $nodes, $home_url );
		$entity_ref  = null !== $entity_key ? array( '@id' => $entity_key ) : null;
		foreach ( $nodes as $key => $node ) {
			if ( isset( $handled[ $key ] ) ) {
				continue;
			}
			if ( self::is_type( $node, 'WebSite' ) ) {
				$map[ $key ]     = Graph::id( 'website' );
				$handled[ $key ] = true;
				$rest            = self::rest( $node, self::WEBSITE_KEYS );
				if ( $rest ) {
					$ext[] = array(
						'node'  => array( '@id' => Graph::id( 'website' ) ) + $rest,
						'scope' => 'all',
					);
				}
				self::skip( $plan, $node, __( 'built by GEODE', 'geode' ) );
			} elseif ( $key === $webpage_key ) {
				$map[ $key ]     = $home_url;
				$handled[ $key ] = true;
				$rest            = self::rest( $node, self::WEBPAGE_KEYS );
				// GEODE sets "about" on the home page to the entity.
				if ( isset( $rest['about'] ) && $rest['about'] === $entity_ref ) {
					unset( $rest['about'] );
				}
				if ( $rest ) {
					$ext[] = array(
						'node'  => array( '@id' => $home_url ) + $rest,
						'scope' => 'home',
					);
				}
				self::skip( $plan, $node, __( 'built by GEODE', 'geode' ) );
			} elseif ( self::is_type( $node, 'BreadcrumbList' ) || ( self::is_type( $node, 'ImageObject' ) && self::is_page_image( (string) $key, $node, $nodes[ $webpage_key ] ?? array() ) ) ) {
				$handled[ $key ] = true;
				self::skip( $plan, $node, __( 'built by GEODE', 'geode' ) );
			}
		}
		$plan['id_map'] = $map;

		// 5. Everything else stays as an additional node: sitewide if the other page has it too.
		$sample_ids = null;
		if ( null !== $sample_html ) {
			$sample_index = self::index( self::without_geode( self::extract( $sample_html ) ) );
			$sample_ids   = $sample_index['nodes'] ? array_fill_keys( array_keys( $sample_index['nodes'] ), true ) : null;
		}
		$reachable = null === $sample_ids ? self::reachable( $index, $roots ) : array();
		$kept      = array();
		foreach ( $nodes as $key => $node ) {
			if ( isset( $handled[ $key ] ) ) {
				continue;
			}
			$sitewide = null !== $sample_ids ? isset( $sample_ids[ $key ] ) : isset( $reachable[ $key ] );
			$kept[]   = array(
				'node'  => $node,
				'scope' => $sitewide && 0 !== strpos( (string) $key, '_:' ) ? 'all' : 'home',
			);
		}

		// 6. Map old @ids everywhere, then clean like the additional schema form.
		$entries = array();
		foreach ( array_merge( $ext, $kept ) as $entry ) {
			$entries[] = array(
				'node'  => self::remap( $entry['node'], $map ),
				'scope' => $entry['scope'],
			);
		}
		$errors           = array();
		$persons          = Persons::clean_list( $plan['persons'], $errors );
		$plan['persons']  = $persons;
		$preview          = $s;
		$preview['persons'] = self::merge_persons( Persons::all( $s ), $persons, false );
		if ( $person_site ) {
			$preview['entity_type'] = 'person';
		}
		$plan['extra_nodes'] = Extra::clean_list( $entries, $preview, $errors );
		foreach ( $errors as $error ) {
			$plan['notes'][] = $error;
		}
		$plan['notes'] = array_values( array_unique( $plan['notes'] ) );
		return $plan;
	}

	/**
	 * Apply a plan: fills empty entity fields (all with $overwrite), adds or updates persons by slug, sets the
	 * opening hours if none are set, adds additional nodes whose @id is new (replaces them with $overwrite).
	 *
	 * @return array Summary: fields, persons_added, persons_updated, opening_hours, nodes_added, nodes_replaced, notes.
	 */
	public static function apply_site( array $plan, bool $overwrite ): array {
		$s        = Entity::settings();
		$defaults = Entity::defaults();
		$result   = array(
			'fields'          => array(),
			'persons_added'   => 0,
			'persons_updated' => 0,
			'opening_hours'   => false,
			'nodes_added'     => 0,
			'nodes_replaced'  => 0,
			'notes'           => array(),
		);

		foreach ( (array) ( $plan['fields'] ?? array() ) as $key => $value ) {
			$key = (string) $key;
			if ( ! in_array( $key, Entity::KEYS, true ) ) {
				continue;
			}
			$filled = ! self::blank( $s[ $key ] ?? '' ) && ( $s[ $key ] ?? '' ) !== ( $defaults[ $key ] ?? '' );
			if ( $filled && ! $overwrite ) {
				continue;
			}
			$clean = Schema::clean_entity_value( $key, $value );
			if ( is_wp_error( $clean ) || self::blank( $clean ) ) {
				continue;
			}
			if ( Store::set_setting( Schema::ID, $key, $clean, 'import' ) ) {
				$result['fields'][] = $key;
			}
		}

		$errors  = array();
		$current = Persons::all( $s );
		$incoming = Persons::clean_list( (array) ( $plan['persons'] ?? array() ), $errors );
		$merged  = self::merge_persons( $current, $incoming, $overwrite );
		foreach ( $incoming as $person ) {
			$exists = false;
			foreach ( $current as $old ) {
				$exists = $exists || $old['slug'] === $person['slug'];
			}
			$exists ? ++$result['persons_updated'] : ++$result['persons_added'];
		}
		$merged = Persons::clean_list( $merged, $errors );
		if ( ! $errors ) {
			Store::set_setting( Schema::ID, 'persons', $merged, 'import' );
		}

		$hours = Hours::clean( $plan['opening_hours'] ?? array() );
		if ( $hours && ( $overwrite || ! Hours::clean( $s['opening_hours'] ?? array() ) ) ) {
			$result['opening_hours'] = Store::set_setting( Schema::ID, 'opening_hours', $hours, 'import' );
		}

		Entity::flush();
		$s     = Entity::settings();
		$list  = (array) ( $s['extra_nodes'] ?? array() );
		$index = array();
		foreach ( Extra::entries( $s ) as $i => $entry ) {
			$index[ Graph::expand_home( (string) ( $entry['node']['@id'] ?? '' ) ) ] = $i;
		}
		foreach ( (array) ( $plan['extra_nodes'] ?? array() ) as $item ) {
			$node = is_array( $item ) && isset( $item['json'] ) ? json_decode( (string) $item['json'], true ) : null;
			$id   = is_array( $node ) ? Graph::id_of( $node ) : '';
			if ( '' === $id ) {
				continue;
			}
			if ( isset( $index[ $id ] ) ) {
				if ( $overwrite ) {
					$list[ $index[ $id ] ] = $item;
					++$result['nodes_replaced'];
				}
				continue;
			}
			$list[]       = $item;
			$index[ $id ] = count( $list ) - 1;
			++$result['nodes_added'];
		}
		$clean = Extra::clean_list( array_values( $list ), $s, $errors );
		if ( $errors ) {
			$result['notes'] = array_values( array_unique( $errors ) );
			$result['notes'][] = __( 'Persons or additional nodes were not saved because of the problems above.', 'geode' );
		} else {
			Store::set_setting( Schema::ID, 'extra_nodes', $clean, 'import' );
		}

		$old = get_option( self::MAP_OPTION, array() );
		update_option( self::MAP_OPTION, array_merge( is_array( $old ) ? $old : array(), (array) ( $plan['id_map'] ?? array() ) ), false );
		$result['notes'][] = self::source_note( (array) ( $plan['sources'] ?? array() ) );
		return $result;
	}

	/** Note on switching off the old source, depending on where the structured data came from. */
	public static function source_note( array $sources ): string {
		if ( array_diff( $sources, array( 'yoast', 'rank-math', 'aioseo' ) ) ) {
			return __( 'Switch off the old source of the structured data (custom code in the theme or a must-use plugin, or another plugin), otherwise its nodes appear twice. GEODE removes only the schema of Yoast SEO, Rank Math and All in One SEO by itself.', 'geode' );
		}
		return __( 'GEODE removes the schema output of Yoast SEO, Rank Math and All in One SEO by itself (setting "Remove other schema output"). Keep that setting switched on, otherwise nodes appear twice.', 'geode' );
	}

	/** Persons by slug: new ones are appended; existing ones get empty fields filled (all with $overwrite). */
	private static function merge_persons( array $current, array $incoming, bool $overwrite ): array {
		foreach ( $incoming as $person ) {
			$found = false;
			foreach ( $current as $i => $old ) {
				if ( $old['slug'] !== $person['slug'] ) {
					continue;
				}
				$found = true;
				foreach ( $person as $key => $value ) {
					if ( 'slug' !== $key && ( $overwrite || self::blank( $old[ $key ] ?? '' ) || false === ( $old[ $key ] ?? false ) || 0 === ( $old[ $key ] ?? 0 ) ) ) {
						$current[ $i ][ $key ] = $value;
					}
				}
			}
			if ( ! $found ) {
				$current[] = $person;
			}
		}
		return $current;
	}

	/* ------------------------------------------------------------------ */
	/* Page import                                                        */
	/* ------------------------------------------------------------------ */

	/**
	 * Import the own nodes of published pages in batches.
	 *
	 * @param array $args offset, limit, overwrite, post_ids.
	 * @return array total, offset, next_offset, done, items (post_id, url, status, nodes, dropped, types, error)
	 */
	public static function import_pages( array $args, bool $dry_run ): array {
		$offset    = max( 0, (int) ( $args['offset'] ?? 0 ) );
		$limit     = min( self::MAX_BATCH, max( 1, (int) ( $args['limit'] ?? self::BATCH ) ) );
		$overwrite = ! empty( $args['overwrite'] );
		$given     = array_values( array_filter( array_map( 'absint', (array) ( $args['post_ids'] ?? array() ) ) ) );
		if ( $given ) {
			$ids   = array_slice( $given, 0, self::MAX_BATCH );
			$total = count( $ids );
		} else {
			$query = new \WP_Query(
				array(
					'post_type'      => PostFields::post_types(),
					'post_status'    => 'publish',
					'has_password'   => false,
					'orderby'        => 'ID',
					'order'          => 'ASC',
					'fields'         => 'ids',
					'posts_per_page' => $limit,
					'offset'         => $offset,
				)
			);
			$ids   = array_map( 'intval', $query->posts );
			$total = (int) $query->found_posts;
		}
		$s     = Entity::settings();
		$known = self::known_ids( $s );
		$items = array();
		foreach ( $ids as $post_id ) {
			$post = get_post( $post_id );
			if ( ! $post instanceof \WP_Post || 'publish' !== $post->post_status || ! current_user_can( PostFields::EDIT_CAP, $post_id ) ) {
				continue;
			}
			$item = array(
				'post_id' => $post_id,
				'url'     => (string) get_permalink( $post ),
			);
			$html = self::fetch( $item['url'] );
			if ( is_wp_error( $html ) ) {
				$items[] = $item + array(
					'status' => 'error',
					'error'  => $html->get_error_message(),
				);
				continue;
			}
			$page            = self::plan_page( $html, $post, $known, $s );
			$item['nodes']   = count( $page['nodes'] );
			$item['dropped'] = $page['dropped'];
			$item['types']   = $page['types'];
			$existing        = trim( (string) get_post_meta( $post_id, Schema::META_KEY, true ) );
			if ( ! $page['nodes'] ) {
				$item['status'] = 'nothing';
			} elseif ( '' !== $existing && ! $overwrite ) {
				$item['status'] = 'kept';
			} elseif ( $dry_run ) {
				$item['status'] = 'would_store';
				$item['json']   = array( '@graph' => $page['nodes'] );
			} else {
				$json           = (string) wp_json_encode( array( '@graph' => $page['nodes'] ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
				$item['status'] = Store::set_post_meta( $post_id, Schema::META_KEY, $json, 'import' ) ? 'stored' : 'unchanged';
			}
			$items[] = $item;
		}
		$next = $given ? $total : $offset + count( $ids );
		return array(
			'total'       => $total,
			'offset'      => $given ? 0 : $offset,
			'next_offset' => $next,
			'done'        => $next >= $total,
			'items'       => $items,
		);
	}

	/** @ids that belong to the sitewide graph: built by GEODE, additional nodes, old @ids of the home page import. */
	public static function known_ids( array $s ): array {
		$map = get_option( self::MAP_OPTION, array() );
		$map = is_array( $map ) ? $map : array();
		$ids = array_merge( Extra::built_ids( $s ), Extra::ids( $s ), array_keys( $map ), array_values( $map ) );
		return array_fill_keys( array_filter( array_map( 'strval', $ids ) ), true );
	}

	/**
	 * Nodes of one page that GEODE does not have yet.
	 *
	 * @param array<string,bool> $known Sitewide @ids (see known_ids()).
	 * @return array nodes, dropped (count), types
	 */
	public static function plan_page( string $html, \WP_Post $post, array $known, array $s ): array {
		$context = Context::for_post( $post );
		$url     = (string) $context['url'];
		$role    = (string) $context['role'];
		$index   = self::index( self::without_geode( self::extract( $html ) ) );
		$nodes   = $index['nodes'];
		$global  = get_option( self::MAP_OPTION, array() );
		$map     = is_array( $global ) ? $global : array();
		$out     = array();
		$dropped = 0;

		$webpage_key = self::find_webpage( $nodes, $url );
		$article_key = null;
		if ( 'article' === $role ) {
			foreach ( $nodes as $key => $node ) {
				if ( ! isset( $known[ (string) $key ] ) && array_intersect( Validator::types_of( $node ), Validator::ARTICLE_TYPES ) && ( null === $article_key || '#article' === substr( (string) $key, -8 ) ) ) {
					$article_key = $key;
				}
			}
		}
		// Authors of the article: GEODE builds them (or uses the linked person).
		$authors = array();
		if ( null !== $article_key ) {
			$user   = (int) $post->post_author;
			$linked = Persons::for_user( $s, $user );
			$target = $linked ? Persons::id( $linked ) : ( $user > 0 ? Graph::author_id( (string) get_author_posts_url( $user ) ) : '' );
			foreach ( self::as_list( $nodes[ $article_key ]['author'] ?? null ) as $author ) {
				$id = is_array( $author ) ? Graph::id_of( $author ) : '';
				if ( '' !== $id && ! isset( $known[ $id ] ) && '' !== $target ) {
					$authors[ $id ] = true;
					$map[ $id ]     = $target;
				}
			}
		}
		$front = Extra::is_front( $context );
		foreach ( $nodes as $key => $node ) {
			$key = (string) $key;
			if ( isset( $known[ $key ] ) ) {
				++$dropped;
				continue;
			}
			if ( self::is_type( $node, 'WebSite' ) ) {
				$map[ $key ] = Graph::id( 'website' );
				++$dropped;
			} elseif ( $key === $webpage_key ) {
				$map[ $key ] = $url;
				$rest        = self::rest( $node, self::WEBPAGE_KEYS );
				$entity_ref  = array( '@id' => Entity::id( $s ) );
				if ( isset( $rest['about'] ) && ( $front || in_array( $role, array( 'about', 'contact' ), true ) ) && self::remap( $rest['about'], $map ) === $entity_ref ) {
					unset( $rest['about'] );
				}
				if ( isset( $rest['mainEntity'] ) && 'about' === $role && self::remap( $rest['mainEntity'], $map ) === $entity_ref ) {
					unset( $rest['mainEntity'] );
				}
				if ( $rest ) {
					$out[] = array( '@id' => $url ) + $rest;
				} else {
					++$dropped;
				}
			} elseif ( self::is_type( $node, 'BreadcrumbList' ) ) {
				$map[ $key ] = $url . '#breadcrumb';
				++$dropped;
			} elseif ( self::is_type( $node, 'ImageObject' ) && self::is_page_image( $key, $node, $nodes[ $webpage_key ] ?? array() ) ) {
				$map[ $key ] = $url . '#primaryimage';
				++$dropped;
			} elseif ( $key === $article_key ) {
				$map[ $key ] = $url . '#article';
				$rest        = self::rest( $node, self::ARTICLE_KEYS );
				if ( $rest ) {
					$out[] = array( '@id' => $url . '#article' ) + $rest;
				} else {
					++$dropped;
				}
			} elseif ( isset( $authors[ $key ] ) ) {
				++$dropped;
			} else {
				$out[] = $node;
			}
		}
		$types = array();
		foreach ( $out as $i => $node ) {
			$out[ $i ] = self::remap( $node, $map );
			$types     = array_merge( $types, Validator::types_of( $node ) );
		}
		return array(
			'nodes'   => $out,
			'dropped' => $dropped,
			'types'   => array_values( array_unique( $types ) ),
		);
	}

	/* ------------------------------------------------------------------ */
	/* Mapping helpers                                                    */
	/* ------------------------------------------------------------------ */

	/** Key of the entity node in the index, or null. */
	private static function find_entity( array $index ): ?string {
		$nodes = $index['nodes'];
		foreach ( $nodes as $node ) {
			if ( self::is_type( $node, 'WebSite' ) ) {
				$ref = is_array( $node['publisher'] ?? null ) ? self::as_list( $node['publisher'] )[0] : null;
				$id  = is_array( $ref ) ? Graph::id_of( $ref ) : '';
				if ( '' !== $id && isset( $nodes[ $id ] ) && ( self::is_org( $nodes[ $id ] ) || self::is_type( $nodes[ $id ], 'Person' ) ) ) {
					return $id;
				}
			}
		}
		foreach ( array( Graph::id( 'organization' ), Graph::id( 'person' ) ) as $id ) {
			if ( isset( $nodes[ $id ] ) ) {
				return $id;
			}
		}
		$host  = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
		$first = null;
		foreach ( $nodes as $key => $node ) {
			if ( ! self::is_org( $node ) ) {
				continue;
			}
			$url = self::text( $node['url'] ?? '' );
			if ( '' !== $url && strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) === $host ) {
				return (string) $key;
			}
			$first = null === $first ? (string) $key : $first;
		}
		return $first;
	}

	/** Key of the WebPage node of a page: its @id or url is the page URL, else the first web page. */
	private static function find_webpage( array $nodes, string $url ): ?string {
		$first = null;
		$want  = untrailingslashit( $url );
		foreach ( $nodes as $key => $node ) {
			if ( ! array_intersect( Validator::types_of( $node ), Validator::WEBPAGE_TYPES ) ) {
				continue;
			}
			if ( untrailingslashit( (string) $key ) === $want || untrailingslashit( self::text( $node['url'] ?? '' ) ) === $want ) {
				return (string) $key;
			}
			$first = null === $first ? (string) $key : $first;
		}
		return $first;
	}

	private static function is_page_image( string $key, array $node, array $webpage ): bool {
		if ( false !== strpos( $key, '#primaryimage' ) ) {
			return true;
		}
		foreach ( array( 'primaryImageOfPage', 'image' ) as $property ) {
			foreach ( self::as_list( $webpage[ $property ] ?? null ) as $ref ) {
				if ( is_array( $ref ) && Graph::id_of( $ref ) === $key ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Entity fields from the entity node.
	 *
	 * @return array fields, rest (properties GEODE does not build), founders (old @ids), hours, notes
	 */
	private static function map_entity( array $node, array $index, bool $person_site ): array {
		$f     = array( 'entity_type' => $person_site ? 'person' : 'organization' );
		$rest  = self::rest( $node, self::ENTITY_KEYS );
		$notes = array();
		$types = Validator::types_of( $node );
		if ( ! $person_site ) {
			$pick          = self::pick_org_type( $types );
			$f['org_type'] = $pick['type'];
			if ( ! $pick['exact'] ) {
				$rest = array( '@type' => $node['@type'] ) + $rest;
			}
		}
		$f['name'] = self::text( $node['name'] ?? '' );
		$alt       = self::strings( $node['alternateName'] ?? null );
		if ( $alt ) {
			$f['alternate_name'] = $alt[0];
			if ( count( $alt ) > 1 ) {
				$rest['alternateName'] = $alt;
			}
		}
		$f['url']         = self::text( $node['url'] ?? '' );
		$f['description'] = self::text( $node['description'] ?? '' );
		$f['same_as']     = self::strings( $node['sameAs'] ?? null );
		$phones           = self::strings( $node['telephone'] ?? null );
		$f['telephone']   = $phones ? $phones[0] : '';
		if ( count( $phones ) > 1 ) {
			$rest['telephone'] = $phones;
		}
		$f['email'] = (string) preg_replace( '/^mailto:/i', '', self::text( $node['email'] ?? '' ) );

		$logo = self::image_url( $node['logo'] ?? null, $index );
		if ( $person_site ) {
			$f['job_title'] = self::text( $node['jobTitle'] ?? '' );
			$f['image']     = self::image_url( $node['image'] ?? null, $index );
			$f['logo']      = $logo;
		} else {
			$f['legal_name'] = self::text( $node['legalName'] ?? '' );
			$f['logo']       = $logo;
			$image           = self::image_url( $node['image'] ?? null, $index );
			$image_ref       = is_array( $node['image'] ?? null ) ? Graph::id_of( $node['image'] ) : '';
			if ( '' !== $image && $image !== $logo && ( '' === $image_ref || ! in_array( $image_ref, (array) ( $index['images'][ (string) Graph::id_of( $node ) ] ?? array() ), true ) ) ) {
				$rest['image'] = $node['image'];
			}
			$f['slogan']      = self::text( $node['slogan'] ?? '' );
			$f['vat_id']      = self::text( $node['vatID'] ?? '' );
			$f['price_range'] = self::text( $node['priceRange'] ?? '' );
			if ( preg_match( '/^(\d{4}(?:-\d{2}(?:-\d{2})?)?)/', self::text( $node['foundingDate'] ?? '' ), $m ) ) {
				$f['founding_date'] = $m[1];
			}
			$geo = self::resolve( $node['geo'] ?? null, $index );
			if ( is_array( $geo ) && isset( $geo['latitude'], $geo['longitude'] ) && is_scalar( $geo['latitude'] ) && is_scalar( $geo['longitude'] ) ) {
				$f['latitude']  = (string) $geo['latitude'];
				$f['longitude'] = (string) $geo['longitude'];
			} elseif ( ! empty( $node['geo'] ) ) {
				$rest['geo'] = $node['geo'];
			}
		}

		$addresses = self::as_list( $node['address'] ?? null );
		$address   = $addresses ? self::resolve( $addresses[0], $index ) : null;
		if ( is_array( $address ) ) {
			$country             = $address['addressCountry'] ?? '';
			$f['street']         = self::text( $address['streetAddress'] ?? '' );
			$f['postal_code']    = self::text( $address['postalCode'] ?? '' );
			$f['locality']       = self::text( $address['addressLocality'] ?? '' );
			$f['region']         = self::text( $address['addressRegion'] ?? '' );
			$f['country']        = is_array( $country ) ? self::text( $country['name'] ?? ( $country['identifier'] ?? '' ) ) : self::text( $country );
		} elseif ( is_string( $address ) ) {
			$f['street'] = trim( $address );
		}
		if ( count( $addresses ) > 1 ) {
			$rest['address'] = $node['address'];
			$notes[]         = __( 'The organization has several addresses: the first one became the address fields, all of them stay in the additional schema.', 'geode' );
		}

		$hours = array();
		if ( ! $person_site && ! empty( $node['openingHoursSpecification'] ) ) {
			$from  = Hours::from_schema( $node['openingHoursSpecification'] );
			$hours = $from['hours'];
			$notes = array_merge( $notes, $from['notes'] );
			if ( $from['notes'] && ! $hours ) {
				$rest['openingHoursSpecification'] = $node['openingHoursSpecification'];
			}
		}

		$founders = array();
		if ( ! $person_site && ! empty( $node['founder'] ) ) {
			$all_known = true;
			foreach ( self::as_list( $node['founder'] ) as $ref ) {
				$id = is_array( $ref ) ? Graph::id_of( $ref ) : '';
				if ( '' !== $id && isset( $index['nodes'][ $id ] ) && self::is_type( $index['nodes'][ $id ], 'Person' ) ) {
					$founders[] = $id;
				} else {
					$all_known = false;
				}
			}
			if ( ! $all_known ) {
				$rest['founder'] = $node['founder'];
			}
		}

		$fields = array();
		foreach ( $f as $key => $value ) {
			if ( self::blank( $value ) ) {
				continue;
			}
			$clean = Schema::clean_entity_value( $key, $value );
			if ( is_wp_error( $clean ) ) {
				/* translators: 1: field, 2: error message */
				$notes[] = sprintf( __( 'Field %1$s not taken over: %2$s', 'geode' ), $key, $clean->get_error_message() );
				continue;
			}
			$fields[ $key ] = $clean;
		}
		return array(
			'fields'   => $fields,
			'rest'     => $rest,
			'founders' => $founders,
			'hours'    => $hours,
			'notes'    => $notes,
		);
	}

	/**
	 * Person record from a Person node.
	 *
	 * @return array person, rest
	 */
	private static function map_person( array $node, array $index, string $key, bool $founder, string $entity_key ): array {
		$name = self::text( $node['name'] ?? '' );
		$slug = '';
		if ( preg_match( '/^' . preg_quote( Graph::id( 'person-' ), '/' ) . '([a-z0-9]+(?:-[a-z0-9]+)*)$/', $key, $m ) ) {
			$slug = $m[1];
		}
		$rest = self::rest( $node, self::PERSON_KEYS );
		if ( isset( $rest['worksFor'] ) && is_array( $rest['worksFor'] ) && '' !== $entity_key && Graph::id_of( $rest['worksFor'] ) === $entity_key && 1 === count( $rest['worksFor'] ) ) {
			unset( $rest['worksFor'] );
		}
		$emails = self::strings( $node['email'] ?? null );
		return array(
			'person' => array(
				'slug'        => '' !== $slug ? $slug : sanitize_title( $name ),
				'name'        => $name,
				'job_title'   => self::strings( $node['jobTitle'] ?? null ),
				'image'       => self::image_url( $node['image'] ?? null, $index ),
				'url'         => self::text( $node['url'] ?? '' ),
				'description' => self::text( $node['description'] ?? '' ),
				'same_as'     => self::strings( $node['sameAs'] ?? null ),
				'email'       => $emails ? (string) preg_replace( '/^mailto:/i', '', $emails[0] ) : '',
				'founder'     => $founder,
				'user_id'     => self::match_user( $node, $key, $name ),
			),
			'rest'   => $rest,
		);
	}

	/** WordPress user of a Person node: author archive URL, Yoast's person @id, or a unique display name. */
	private static function match_user( array $node, string $key, string $name ): int {
		$users = get_users(
			array(
				'capability' => 'edit_posts',
				'number'     => 200,
				'fields'     => array( 'ID', 'user_login', 'display_name' ),
			)
		);
		$url    = untrailingslashit( self::text( $node['url'] ?? '' ) );
		$by_name = array();
		foreach ( $users as $user ) {
			$id = (int) $user->ID;
			if ( '' !== $url && untrailingslashit( (string) get_author_posts_url( $id ) ) === $url ) {
				return $id;
			}
			if ( home_url( '/' ) . '#/schema/person/' . wp_hash( $user->user_login . $id ) === $key ) {
				return $id;
			}
			if ( '' !== $name && strtolower( $name ) === strtolower( (string) $user->display_name ) ) {
				$by_name[] = $id;
			}
		}
		return 1 === count( $by_name ) ? $by_name[0] : 0;
	}

	/** The org type for the settings and whether it says everything the original @type list said. */
	private static function pick_org_type( array $types ): array {
		$known    = array_values( array_intersect( $types, array_keys( Entity::ORG_TYPES ) ) );
		$specific = array_values( array_diff( $known, array( 'Organization', 'LocalBusiness' ) ) );
		$local    = array_values(
			array_filter(
				$specific,
				static function ( $type ) {
					return Entity::ORG_TYPES[ $type ];
				}
			)
		);
		if ( $local ) {
			$type = $local[0];
		} elseif ( $specific ) {
			$type = $specific[0];
		} else {
			$type = in_array( 'LocalBusiness', $known, true ) ? 'LocalBusiness' : 'Organization';
		}
		$implied = array( $type, 'Organization' );
		if ( Entity::ORG_TYPES[ $type ] ) {
			$implied[] = 'LocalBusiness';
		}
		return array(
			'type'  => $type,
			'exact' => ! array_diff( $types, $implied ),
		);
	}

	/** All index keys reachable over @id references from the given keys. */
	private static function reachable( array $index, array $start ): array {
		$seen  = array();
		$queue = $start;
		while ( $queue ) {
			$key = (string) array_shift( $queue );
			if ( isset( $seen[ $key ] ) || ! isset( $index['nodes'][ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$refs         = array();
			self::refs( $index['nodes'][ $key ], $refs );
			$queue = array_merge( $queue, $refs );
		}
		return $seen;
	}

	private static function refs( array $value, array &$refs ): void {
		foreach ( $value as $key => $child ) {
			if ( '@id' === $key && is_string( $child ) ) {
				$refs[] = $child;
			} elseif ( is_array( $child ) ) {
				self::refs( $child, $refs );
			}
		}
	}

	/** Replace @id values (at any depth) by their new @ids. */
	public static function remap( $value, array $map ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		foreach ( $value as $key => $child ) {
			if ( '@id' === $key && is_string( $child ) && isset( $map[ $child ] ) ) {
				$value[ $key ] = $map[ $child ];
			} elseif ( is_array( $child ) ) {
				$value[ $key ] = self::remap( $child, $map );
			}
		}
		return $value;
	}

	/** Properties of a node that are not in $keys and not empty. */
	private static function rest( array $node, array $keys ): array {
		$out = array();
		foreach ( $node as $key => $value ) {
			if ( ! in_array( (string) $key, $keys, true ) && ! self::blank( $value ) ) {
				$out[ $key ] = $value;
			}
		}
		return $out;
	}

	private static function skip( array &$plan, array $node, string $reason ): void {
		$plan['skipped'][] = array(
			'id'     => Graph::id_of( $node ),
			'type'   => implode( ', ', Validator::types_of( $node ) ),
			'reason' => $reason,
		);
	}

	/** A reference {"@id"} resolved to its definition; other values unchanged. */
	private static function resolve( $value, array $index ) {
		if ( is_array( $value ) && 1 === count( $value ) && '' !== Graph::id_of( $value ) ) {
			$id = Graph::id_of( $value );
			return $index['nodes'][ $id ] ?? ( $index['embedded'][ $id ] ?? null );
		}
		return $value;
	}

	/** URL of an image value: URL, ImageObject or reference; first of a list. */
	private static function image_url( $value, array $index ): string {
		$list  = self::as_list( $value );
		$value = $list ? self::resolve( $list[0], $index ) : null;
		if ( is_string( $value ) ) {
			return trim( $value );
		}
		if ( is_array( $value ) ) {
			foreach ( array( 'contentUrl', 'url' ) as $key ) {
				$url = self::text( $value[ $key ] ?? '' );
				if ( '' !== $url ) {
					return $url;
				}
			}
		}
		return '';
	}

	/** First text of a value: string, number, list, {"@value"} or {"name"}. */
	private static function text( $value ): string {
		$list = self::strings( $value );
		return $list ? $list[0] : '';
	}

	/** @return string[] All texts of a value (strings, numbers, objects with @value, name or url). */
	private static function strings( $value ): array {
		$out = array();
		foreach ( self::as_list( $value ) as $item ) {
			if ( is_array( $item ) ) {
				$item = $item['@value'] ?? ( $item['name'] ?? ( $item['url'] ?? null ) );
			}
			if ( is_scalar( $item ) && ! is_bool( $item ) ) {
				$item = trim( (string) $item );
				if ( '' !== $item ) {
					$out[] = $item;
				}
			}
		}
		return $out;
	}

	private static function as_list( $value ): array {
		if ( null === $value || '' === $value ) {
			return array();
		}
		return is_array( $value ) && Graph::is_list( $value ) ? $value : array( $value );
	}

	private static function is_type( array $node, string $type ): bool {
		return in_array( $type, Validator::types_of( $node ), true );
	}

	private static function is_org( array $node ): bool {
		foreach ( Validator::types_of( $node ) as $type ) {
			if ( isset( Entity::ORG_TYPES[ $type ] ) || in_array( $type, self::MORE_ORG_TYPES, true ) || preg_match( '/(Business|Organization)$/', $type ) ) {
				return true;
			}
		}
		return false;
	}

	private static function blank( $value ): bool {
		return null === $value || '' === $value || array() === $value;
	}
}
