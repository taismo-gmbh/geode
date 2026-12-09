<?php
/**
 * Builds the sitemap index and the single sitemaps straight from the database.
 *
 * Per post type, taxonomy and author list there is one "inventory": all indexable entries with
 * their last modification, in a stable order (by id). The index and every page are slices of it.
 * Inventories and finished XML are cached (see Cache) and rebuilt after content changes.
 * Posts are read with lean SQL (no post_content) in chunks, so large sites stay within memory.
 *
 * @package Geode
 */

namespace Geode\Modules\Sitemaps;

use Geode\Core\Settings;

defined( 'ABSPATH' ) || exit;

final class Builder {

	const GROUP        = 'sitemaps';
	const CHUNK        = 500;
	const MAX_PER_FILE = 50000;

	// Column lists are written out in each query (literal SQL, as Plugin Check expects).

	/* ------------------------------------------------------------------
	 * Settings
	 * ------------------------------------------------------------------ */

	public static function per_file(): int {
		$value = (int) Settings::get( Sitemaps::ID, 'per_file', 1000 );
		return max( 1, min( self::MAX_PER_FILE, $value ) );
	}

	public static function post_type_enabled( string $post_type ): bool {
		return (bool) Settings::get( Sitemaps::ID, 'pt_' . $post_type, true );
	}

	/** Default: hierarchical taxonomies (categories) yes, flat ones (tags) no. */
	public static function taxonomy_enabled( string $taxonomy ): bool {
		return (bool) Settings::get( Sitemaps::ID, 'tax_' . $taxonomy, is_taxonomy_hierarchical( $taxonomy ) );
	}

	public static function authors_enabled(): bool {
		return (bool) Settings::get( Sitemaps::ID, 'authors', false ) && ! Indexability::authors_are_noindex();
	}

	public static function images_enabled(): bool {
		return (bool) Settings::get( Sitemaps::ID, 'images', true );
	}

	/** @return string[] Post types with a sitemap. */
	public static function post_types(): array {
		$out = array();
		foreach ( Indexability::post_types() as $post_type ) {
			if ( self::post_type_enabled( $post_type ) ) {
				$out[] = $post_type;
			}
		}
		return $out;
	}

	/** @return string[] Taxonomies with a sitemap. A post type of the same name wins. */
	public static function taxonomies(): array {
		$post_types = self::post_types();
		$out        = array();
		foreach ( Indexability::taxonomies() as $taxonomy ) {
			if ( 'author' !== $taxonomy && ! in_array( $taxonomy, $post_types, true ) && self::taxonomy_enabled( $taxonomy ) ) {
				$out[] = $taxonomy;
			}
		}
		return $out;
	}

	/** 'post_type', 'taxonomy', 'author' or '' (unknown or switched off). */
	public static function kind_of( string $name ): string {
		if ( 'author' === $name && self::authors_enabled() ) {
			return 'author';
		}
		if ( in_array( $name, self::post_types(), true ) ) {
			return 'post_type';
		}
		if ( in_array( $name, self::taxonomies(), true ) ) {
			return 'taxonomy';
		}
		return '';
	}

	/* ------------------------------------------------------------------
	 * Index and single sitemaps
	 * ------------------------------------------------------------------ */

	/**
	 * All sitemap files with URL count and last modification. Empty ones are left out.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function list_sitemaps(): array {
		$out = array();
		$per = self::per_file();
		foreach ( self::post_types() as $post_type ) {
			if ( 'author' === $post_type && self::authors_enabled() ) {
				continue;
			}
			self::add_pages( $out, $post_type, 'post_type', self::post_inventory( $post_type ), $per );
		}
		foreach ( self::taxonomies() as $taxonomy ) {
			self::add_pages( $out, $taxonomy, 'taxonomy', self::term_inventory( $taxonomy ), $per );
		}
		if ( self::authors_enabled() ) {
			self::add_pages( $out, 'author', 'author', self::author_inventory(), $per );
		}
		return $out;
	}

	public static function index(): string {
		$cached = Cache::get( self::GROUP, 'index' );
		if ( is_string( $cached ) && '' !== $cached ) {
			return $cached;
		}
		$xml = self::head() . '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
		foreach ( self::list_sitemaps() as $sitemap ) {
			$xml .= "\t<sitemap>\n\t\t<loc>" . esc_xml( (string) $sitemap['url'] ) . "</loc>\n";
			if ( '' !== $sitemap['lastmod'] ) {
				$xml .= "\t\t<lastmod>" . esc_xml( (string) $sitemap['lastmod'] ) . "</lastmod>\n";
			}
			$xml .= "\t</sitemap>\n";
		}
		$xml .= "</sitemapindex>\n" . self::foot();
		Cache::set( self::GROUP, 'index', $xml );
		return $xml;
	}

	/** XML of one sitemap page, or null if it does not exist (404). */
	public static function sitemap( string $name, int $page ): ?string {
		$kind = self::kind_of( $name );
		if ( '' === $kind ) {
			return null;
		}
		$page   = max( 1, $page );
		$key    = 'map_' . $name . '_' . $page;
		$cached = Cache::get( self::GROUP, $key );
		if ( is_string( $cached ) && '' !== $cached ) {
			return $cached;
		}

		if ( 'post_type' === $kind ) {
			$items = self::post_inventory( $name );
		} elseif ( 'taxonomy' === $kind ) {
			$items = self::term_inventory( $name );
		} else {
			$items = self::author_inventory();
		}
		$per   = self::per_file();
		$slice = array_slice( $items, ( $page - 1 ) * $per, $per );
		if ( ! $slice ) {
			return null;
		}

		if ( 'post_type' === $kind ) {
			$entries = self::post_entries( $name, $slice );
		} elseif ( 'taxonomy' === $kind ) {
			$entries = self::term_entries( $name, $slice );
		} else {
			$entries = self::author_entries( $slice );
		}
		$xml = self::urlset( $entries );
		Cache::set( self::GROUP, $key, $xml );
		return $xml;
	}

	/* ------------------------------------------------------------------
	 * Inventories: array( array( id, unix time ), ... )
	 * ------------------------------------------------------------------ */

	/**
	 * Indexable posts of one type, by id. Id 0 stands for the home page (latest posts on the front page),
	 * id -1 for the post type archive.
	 *
	 * @return array<int,array{0:int,1:int}>
	 */
	public static function post_inventory( string $post_type ): array {
		$key    = 'inv_pt_' . $post_type;
		$cached = Cache::get( self::GROUP, $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		global $wpdb;
		$items   = array();
		$latest  = 0;
		$last_id = 0;
		$release = ! wp_using_ext_object_cache();
		do {
			$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT ID, post_author, post_date, post_date_gmt, post_status, post_password, post_name, post_modified, post_modified_gmt, post_parent, post_type, menu_order, post_title FROM {$wpdb->posts} WHERE post_type = %s AND post_status = 'publish' AND post_password = '' AND ID > %d ORDER BY ID ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$post_type,
					$last_id,
					self::CHUNK
				)
			);
			$rows  = is_array( $rows ) ? $rows : array();
			$posts = self::posts_from_rows( $rows );
			foreach ( $posts as $id => $post ) {
				$last_id = max( $last_id, (int) $id );
				if ( ! Indexability::post_is_indexable( $post ) ) {
					continue;
				}
				$modified = self::timestamp( (string) $post->post_modified_gmt, (string) $post->post_date_gmt );
				$latest   = max( $latest, $modified );
				$items[]  = array( (int) $id, $modified );
			}
			if ( $release ) {
				// Without a persistent object cache the meta of every post would stay in memory.
				foreach ( array_keys( $posts ) as $id ) {
					wp_cache_delete( $id, 'post_meta' );
				}
			}
		} while ( count( $rows ) === self::CHUNK );

		if ( 'page' === $post_type && 'posts' === get_option( 'show_on_front' ) ) {
			array_unshift( $items, array( 0, max( $latest, self::latest_modified( 'post' ) ) ) );
		}
		if ( $items && ! in_array( $post_type, array( 'post', 'page' ), true ) ) {
			$archive = get_post_type_archive_link( $post_type );
			/**
			 * Whether the archive of a custom post type is listed at the top of its sitemap.
			 *
			 * @param bool   $include
			 * @param string $post_type
			 */
			if ( $archive && Indexability::is_other_url( $archive, home_url( '/' ) ) && apply_filters( 'geode/sitemaps/include_archive', true, $post_type ) ) {
				array_unshift( $items, array( -1, $latest ) );
			}
		}

		Cache::set( self::GROUP, $key, $items );
		return $items;
	}

	/**
	 * Indexable terms with at least one published post. Last modification = newest post in the term.
	 *
	 * @return array<int,array{0:int,1:int}>
	 */
	public static function term_inventory( string $taxonomy ): array {
		$key    = 'inv_tax_' . $taxonomy;
		$cached = Cache::get( self::GROUP, $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		global $wpdb;
		$modified = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT tr.term_taxonomy_id AS tt_id, MAX(p.post_modified_gmt) AS modified
				FROM {$wpdb->term_relationships} tr
				INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
				INNER JOIN {$wpdb->posts} p ON p.ID = tr.object_id
				WHERE tt.taxonomy = %s AND p.post_status = 'publish' AND p.post_password = ''
				GROUP BY tr.term_taxonomy_id",
				$taxonomy
			),
			OBJECT_K
		);
		$modified = is_array( $modified ) ? $modified : array();

		$items   = array();
		$last_id = 0;
		do {
			$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT t.term_id, t.name, t.slug, t.term_group, tt.term_taxonomy_id, tt.taxonomy, tt.description, tt.parent, tt.count FROM {$wpdb->terms} t INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id WHERE tt.taxonomy = %s AND tt.count > 0 AND t.term_id > %d ORDER BY t.term_id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$taxonomy,
					$last_id,
					self::CHUNK
				)
			);
			$rows  = is_array( $rows ) ? $rows : array();
			$terms = self::terms_from_rows( $rows, 'term_id' );
			foreach ( $terms as $id => $term ) {
				$last_id = max( $last_id, (int) $id );
				$tt_id   = (int) $term->term_taxonomy_id;
				if ( ! isset( $modified[ $tt_id ] ) || ! Indexability::term_is_indexable( $term ) ) {
					continue;
				}
				$items[] = array( (int) $id, self::timestamp( (string) $modified[ $tt_id ]->modified, '' ) );
			}
		} while ( count( $rows ) === self::CHUNK );

		Cache::set( self::GROUP, $key, $items );
		return $items;
	}

	/**
	 * Authors with published posts (the author archive lists the post type "post" only).
	 *
	 * @return array<int,array{0:int,1:int}>
	 */
	public static function author_inventory(): array {
		$cached = Cache::get( self::GROUP, 'inv_author' );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		global $wpdb;
		$rows  = $wpdb->get_results( "SELECT post_author, MAX(post_modified_gmt) AS modified FROM {$wpdb->posts} WHERE post_type = 'post' AND post_status = 'publish' AND post_password = '' GROUP BY post_author ORDER BY post_author ASC" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$items = array();
		foreach ( ( is_array( $rows ) ? $rows : array() ) as $row ) {
			$id = (int) $row->post_author;
			/**
			 * Whether an author archive is listed in the author sitemap.
			 *
			 * @param bool $include
			 * @param int  $user_id
			 */
			if ( $id < 1 || ! apply_filters( 'geode/sitemaps/include_author', true, $id ) ) {
				continue;
			}
			$items[] = array( $id, self::timestamp( (string) $row->modified, '' ) );
		}
		Cache::set( self::GROUP, 'inv_author', $items );
		return $items;
	}

	/* ------------------------------------------------------------------
	 * Entries of one page
	 * ------------------------------------------------------------------ */

	private static function post_entries( string $post_type, array $slice ): array {
		$ids = array();
		foreach ( $slice as $item ) {
			if ( (int) $item[0] > 0 ) {
				$ids[] = (int) $item[0];
			}
		}
		$posts      = self::load_posts( $ids );
		$images     = self::images_enabled() ? self::featured_images( $posts ) : array();
		$alternates = $posts ? Alternates::for_posts( $posts ) : array();

		$entries = array();
		foreach ( $slice as $item ) {
			$id    = (int) $item[0];
			$entry = array(
				'loc'        => '',
				'lastmod'    => (int) $item[1],
				'images'     => array(),
				'alternates' => array(),
			);
			if ( 0 === $id ) {
				$entry['loc'] = home_url( '/' );
			} elseif ( $id < 0 ) {
				$entry['loc'] = (string) get_post_type_archive_link( $post_type );
			} elseif ( isset( $posts[ $id ] ) ) {
				$post                = $posts[ $id ];
				$entry['loc']        = (string) get_permalink( $post );
				$entry['images']     = isset( $images[ $id ] ) ? array( $images[ $id ] ) : array();
				$entry['alternates'] = $alternates[ $id ] ?? array();
				/**
				 * One sitemap entry: loc, lastmod (Unix time), images (URLs), alternates (hreflang => URL).
				 *
				 * @param array             $entry
				 * @param \WP_Post|\WP_Term $object
				 */
				$entry = (array) apply_filters( 'geode/sitemaps/entry', $entry, $post );
			}
			if ( ! empty( $entry['loc'] ) ) {
				$entries[] = $entry;
			}
		}
		return $entries;
	}

	private static function term_entries( string $taxonomy, array $slice ): array {
		$ids = array();
		foreach ( $slice as $item ) {
			$ids[] = (int) $item[0];
		}
		$terms      = self::load_terms( $ids, 'term_id', $taxonomy );
		$alternates = $terms ? Alternates::for_terms( $terms ) : array();

		$entries = array();
		foreach ( $slice as $item ) {
			$id   = (int) $item[0];
			$term = $terms[ $id ] ?? null;
			if ( ! $term instanceof \WP_Term ) {
				continue;
			}
			$link = get_term_link( $term );
			if ( is_wp_error( $link ) ) {
				continue;
			}
			$entry = array(
				'loc'        => (string) $link,
				'lastmod'    => (int) $item[1],
				'images'     => array(),
				'alternates' => $alternates[ $id ] ?? array(),
			);
			/** This filter is documented in Builder::post_entries(). */
			$entry = (array) apply_filters( 'geode/sitemaps/entry', $entry, $term );
			if ( ! empty( $entry['loc'] ) ) {
				$entries[] = $entry;
			}
		}
		return $entries;
	}

	private static function author_entries( array $slice ): array {
		$ids = array();
		foreach ( $slice as $item ) {
			$ids[] = (int) $item[0];
		}
		if ( function_exists( 'cache_users' ) ) {
			cache_users( $ids );
		}
		$entries = array();
		foreach ( $slice as $item ) {
			$url = get_author_posts_url( (int) $item[0] );
			if ( $url ) {
				$entries[] = array(
					'loc'        => (string) $url,
					'lastmod'    => (int) $item[1],
					'images'     => array(),
					'alternates' => array(),
				);
			}
		}
		return $entries;
	}

	/** @return array<int,string> post id => URL of the featured image */
	private static function featured_images( array $posts ): array {
		$thumbs = array();
		foreach ( array_keys( $posts ) as $id ) {
			$thumb = (int) get_post_meta( $id, '_thumbnail_id', true );
			if ( $thumb > 0 ) {
				$thumbs[ $id ] = $thumb;
			}
		}
		if ( ! $thumbs ) {
			return array();
		}
		if ( function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( array_values( array_unique( $thumbs ) ), false, true );
		}
		$out = array();
		foreach ( $thumbs as $id => $thumb ) {
			$url = wp_get_attachment_image_url( $thumb, 'full' );
			if ( $url ) {
				$out[ $id ] = (string) $url;
			}
		}
		return $out;
	}

	/* ------------------------------------------------------------------
	 * Lean loading (no post_content), shared with Alternates
	 * ------------------------------------------------------------------ */

	/** @return array<int,\WP_Post> */
	public static function load_posts( array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( ! $ids ) {
			return array();
		}
		global $wpdb;
		$posts = array();
		foreach ( array_chunk( $ids, self::CHUNK ) as $chunk ) {
			$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			$rows         = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_author, post_date, post_date_gmt, post_status, post_password, post_name, post_modified, post_modified_gmt, post_parent, post_type, menu_order, post_title FROM {$wpdb->posts} WHERE ID IN ({$placeholders})", $chunk ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$posts       += self::posts_from_rows( is_array( $rows ) ? $rows : array() );
		}
		return $posts;
	}

	/**
	 * @param string $by       'term_id' or 'term_taxonomy_id' (WPML identifies terms by the latter)
	 * @param string $taxonomy optional restriction
	 * @return array<int,\WP_Term> keyed by $by
	 */
	public static function load_terms( array $ids, string $by = 'term_id', string $taxonomy = '' ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( ! $ids ) {
			return array();
		}
		$by     = 'term_taxonomy_id' === $by ? 'term_taxonomy_id' : 'term_id';
		$column = 'term_taxonomy_id' === $by ? 'tt.term_taxonomy_id' : 't.term_id';
		global $wpdb;
		$terms = array();
		foreach ( array_chunk( $ids, self::CHUNK ) as $chunk ) {
			$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			$sql          = "SELECT t.term_id, t.name, t.slug, t.term_group, tt.term_taxonomy_id, tt.taxonomy, tt.description, tt.parent, tt.count FROM {$wpdb->terms} t INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id WHERE {$column} IN ({$placeholders})";
			$args         = $chunk;
			if ( '' !== $taxonomy ) {
				$sql   .= ' AND tt.taxonomy = %s';
				$args[] = $taxonomy;
			}
			$rows   = $wpdb->get_results( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared
			$terms += self::terms_from_rows( is_array( $rows ) ? $rows : array(), $by );
		}
		return $terms;
	}

	/** @return array<int,\WP_Post> keyed by id, meta and term caches primed */
	private static function posts_from_rows( array $rows ): array {
		$posts = array();
		$types = array();
		foreach ( $rows as $row ) {
			if ( ! is_object( $row ) || empty( $row->ID ) ) {
				continue;
			}
			$row->ID          = (int) $row->ID;
			$row->post_parent = (int) $row->post_parent;
			$row->menu_order  = (int) $row->menu_order;
			// "raw" lets get_post() return this object instead of loading the full post again.
			$row->filter                  = 'raw';
			$post                         = new \WP_Post( $row );
			$posts[ $post->ID ]           = $post;
			$types[ $post->post_type ][]  = $post->ID;
		}
		if ( $posts ) {
			update_meta_cache( 'post', array_keys( $posts ) );
			foreach ( $types as $post_type => $ids ) {
				update_object_term_cache( $ids, $post_type );
			}
		}
		return $posts;
	}

	/** @return array<int,\WP_Term> keyed by term_id or term_taxonomy_id, term meta primed */
	private static function terms_from_rows( array $rows, string $by ): array {
		$terms = array();
		foreach ( $rows as $row ) {
			if ( ! is_object( $row ) || empty( $row->term_id ) ) {
				continue;
			}
			foreach ( array( 'term_id', 'term_group', 'term_taxonomy_id', 'parent', 'count' ) as $field ) {
				$row->$field = (int) $row->$field;
			}
			$row->filter = 'raw';
			$term        = new \WP_Term( $row );
			$key         = 'term_taxonomy_id' === $by ? $term->term_taxonomy_id : $term->term_id;
			$terms[ $key ] = $term;
		}
		if ( $terms ) {
			$ids = array();
			foreach ( $terms as $term ) {
				$ids[] = (int) $term->term_id;
			}
			update_termmeta_cache( $ids );
		}
		return $terms;
	}

	/* ------------------------------------------------------------------
	 * XML
	 * ------------------------------------------------------------------ */

	private static function urlset( array $entries ): string {
		$xml = self::head() . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:xhtml="http://www.w3.org/1999/xhtml" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">' . "\n";
		foreach ( $entries as $entry ) {
			$xml .= "\t<url>\n\t\t<loc>" . esc_xml( (string) $entry['loc'] ) . "</loc>\n";
			if ( ! empty( $entry['lastmod'] ) ) {
				$xml .= "\t\t<lastmod>" . esc_xml( self::w3c( (int) $entry['lastmod'] ) ) . "</lastmod>\n";
			}
			foreach ( (array) ( $entry['alternates'] ?? array() ) as $hreflang => $href ) {
				$xml .= "\t\t" . '<xhtml:link rel="alternate" hreflang="' . esc_xml( (string) $hreflang ) . '" href="' . esc_xml( (string) $href ) . '"/>' . "\n";
			}
			foreach ( (array) ( $entry['images'] ?? array() ) as $image ) {
				$xml .= "\t\t<image:image>\n\t\t\t<image:loc>" . esc_xml( (string) $image ) . "</image:loc>\n\t\t</image:image>\n";
			}
			$xml .= "\t</url>\n";
		}
		return $xml . "</urlset>\n" . self::foot();
	}

	private static function head(): string {
		return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
			. '<?xml-stylesheet type="text/xsl" href="' . esc_xml( Sitemaps::stylesheet_url() ) . '"?>' . "\n";
	}

	private static function foot(): string {
		return Site::credit() ? '<!-- XML sitemap by ' . Site::CREDIT_NAME . ' - ' . Site::credit_url() . " -->\n" : '';
	}

	private static function add_pages( array &$out, string $name, string $kind, array $items, int $per ): void {
		$total = count( $items );
		if ( 0 === $total ) {
			return;
		}
		$pages = (int) ceil( $total / $per );
		for ( $page = 1; $page <= $pages; $page++ ) {
			$slice  = array_slice( $items, ( $page - 1 ) * $per, $per );
			$latest = 0;
			foreach ( $slice as $item ) {
				$latest = max( $latest, (int) $item[1] );
			}
			$out[] = array(
				'name'    => $name,
				'type'    => $kind,
				'page'    => $page,
				'url'     => Sitemaps::url_for( $name, $page ),
				'urls'    => count( $slice ),
				'lastmod' => $latest > 0 ? self::w3c( $latest ) : '',
			);
		}
	}

	private static function latest_modified( string $post_type ): int {
		global $wpdb;
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT MAX(post_modified_gmt) FROM {$wpdb->posts} WHERE post_type = %s AND post_status = 'publish' AND post_password = ''", $post_type ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return self::timestamp( (string) $value, '' );
	}

	/** Unix time from a GMT MySQL date; the second value is the fallback. 0 if neither is set. */
	private static function timestamp( string $primary, string $fallback ): int {
		foreach ( array( $primary, $fallback ) as $value ) {
			if ( '' !== $value && 0 !== strpos( $value, '0000-00-00' ) ) {
				$time = strtotime( $value . ' UTC' );
				if ( false !== $time && $time > 0 ) {
					return (int) $time;
				}
			}
		}
		return 0;
	}

	/** W3C date in the site time zone, e.g. 2026-10-30T14:05:00+01:00. */
	private static function w3c( int $time ): string {
		return (string) wp_date( DATE_W3C, $time );
	}
}
