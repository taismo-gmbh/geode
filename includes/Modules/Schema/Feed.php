<?php
/**
 * Schema feed for AI agents (like Yoast's schema aggregation endpoint, NLWeb "schema feeds"):
 * - /schemamap.xml lists one REST URL per post type and page (sitemap format, contentType
 *   structuredData/schema.org),
 * - /wp-json/geode/v1/schema-feed/{post_type}[/{page}] returns the schema nodes of all indexable published
 *   entries of that type, each with @context, every @id only once.
 * Off by default (setting schema_feed of the schema module), cached for an hour, reset when content changes.
 *
 * @package Geode
 */

namespace Geode\Modules\Schema;

use Geode\Core\PostFields;
use Geode\Core\Settings;

defined( 'ABSPATH' ) || exit;

final class Feed {

	const QUERY_VAR = 'geode_schemamap';
	const NS        = 'http://schema.org/schemas/schemafeed/0.1';
	const TYPE      = 'structuredData/schema.org';
	const VERSION   = 'geode_feed_version';
	const FLUSH_OPT = 'geode_flush_rewrite';

	public static function register(): void {
		add_action( 'init', array( __CLASS__, 'maybe_flush' ), 99 );
		if ( ! self::enabled() ) {
			return;
		}
		add_action( 'init', array( __CLASS__, 'rewrite' ), 20 );
		add_filter( 'query_vars', array( __CLASS__, 'query_vars' ) );
		add_action( 'template_redirect', array( __CLASS__, 'render_map' ), 0 );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'save_post', array( __CLASS__, 'bump' ) );
		add_action( 'deleted_post', array( __CLASS__, 'bump' ) );
		add_action( 'geode/setting_changed', array( __CLASS__, 'bump' ) );
	}

	public static function enabled(): bool {
		return (bool) Settings::get( Schema::ID, 'schema_feed', false );
	}

	/** New cache generation: old cached pages are no longer read. */
	public static function bump(): void {
		update_option( self::VERSION, (int) get_option( self::VERSION, 0 ) + 1, false );
	}

	/** Rebuild rewrite rules once after the switch changed (flag set by the schema module). */
	public static function maybe_flush(): void {
		if ( get_option( self::FLUSH_OPT ) ) {
			delete_option( self::FLUSH_OPT );
			flush_rewrite_rules( false );
		}
	}

	public static function rewrite(): void {
		add_rewrite_rule( '^schemamap\.xml$', 'index.php?' . self::QUERY_VAR . '=1', 'top' );
	}

	/** @param array $vars Public query vars. */
	public static function query_vars( $vars ) {
		$vars   = is_array( $vars ) ? $vars : array();
		$vars[] = self::QUERY_VAR;
		return $vars;
	}

	/** Entries per feed page (filter geode/schema/feed_per_page). */
	private static function per_page( string $post_type ): int {
		$per = (int) apply_filters( 'geode/schema/feed_per_page', 'product' === $post_type ? 100 : 500, $post_type );
		return max( 1, min( 1000, $per ) );
	}

	/** Post types in the feed: the public types GEODE handles, without attachments. */
	private static function post_types(): array {
		return array_values( array_diff( PostFields::post_types(), array( 'attachment' ) ) );
	}

	/* ------------------------------------------------------------------
	 * schemamap.xml
	 * ------------------------------------------------------------------ */

	public static function render_map(): void {
		if ( ! get_query_var( self::QUERY_VAR ) ) {
			return;
		}
		$dom    = new \DOMDocument( '1.0', 'UTF-8' );
		$urlset = $dom->createElement( 'urlset' );
		$urlset->setAttribute( 'xmlns', 'http://www.sitemaps.org/schemas/sitemap/0.9' );
		$urlset->setAttributeNS( 'http://www.w3.org/2000/xmlns/', 'xmlns:sf', self::NS );
		$dom->appendChild( $urlset );
		foreach ( self::post_types() as $type ) {
			$counts = wp_count_posts( $type );
			$total  = isset( $counts->publish ) ? (int) $counts->publish : 0;
			if ( $total < 1 ) {
				continue;
			}
			$latest  = get_posts(
				array(
					'post_type'      => $type,
					'post_status'    => 'publish',
					'posts_per_page' => 1,
					'orderby'        => 'modified',
					'order'          => 'DESC',
					'no_found_rows'  => true,
				)
			);
			$lastmod = $latest ? mysql2date( 'c', $latest[0]->post_modified_gmt . ' +0000', false ) : gmdate( 'c' );
			$pages   = (int) ceil( $total / self::per_page( $type ) );
			for ( $page = 1; $page <= $pages; $page++ ) {
				$url = $dom->createElement( 'url' );
				$url->setAttribute( 'contentType', self::TYPE );
				$url->appendChild( $dom->createElement( 'loc', esc_url_raw( rest_url( 'geode/v1/schema-feed/' . $type . ( $page > 1 ? '/' . $page : '' ) ) ) ) );
				$url->appendChild( $dom->createElement( 'lastmod', $lastmod ) );
				$content = $dom->createElementNS( self::NS, 'sf:contentType' );
				$content->appendChild( $dom->createTextNode( self::TYPE ) );
				$url->appendChild( $content );
				$urlset->appendChild( $url );
			}
		}
		status_header( 200 );
		header( 'Content-Type: application/xml; charset=UTF-8' );
		header( 'X-Robots-Tag: noindex, follow' );
		echo $dom->saveXML(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- XML built with DOMDocument, values escaped by it.
		exit;
	}

	/* ------------------------------------------------------------------
	 * REST feed
	 * ------------------------------------------------------------------ */

	public static function routes(): void {
		$args = array(
			'methods'             => 'GET',
			'callback'            => array( __CLASS__, 'feed' ),
			'permission_callback' => '__return_true',
		);
		register_rest_route( 'geode/v1', '/schema-feed/(?P<post_type>[a-z0-9_-]+)', $args );
		register_rest_route( 'geode/v1', '/schema-feed/(?P<post_type>[a-z0-9_-]+)/(?P<page>\d+)', $args );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public static function feed( \WP_REST_Request $request ) {
		$type = sanitize_key( (string) $request->get_param( 'post_type' ) );
		$page = max( 1, (int) $request->get_param( 'page' ) );
		if ( ! in_array( $type, self::post_types(), true ) ) {
			return new \WP_Error( 'geode_unknown_type', 'Unknown or excluded post type.', array( 'status' => 404 ) );
		}
		$key    = 'geode_feed_' . md5( $type . '|' . $page . '|' . (int) get_option( self::VERSION, 0 ) );
		$pieces = get_transient( $key );
		if ( ! is_array( $pieces ) ) {
			$pieces = self::pieces( $type, $page );
			set_transient( $key, $pieces, HOUR_IN_SECONDS );
		}
		$response = rest_ensure_response( $pieces );
		$response->header( 'Cache-Control', 'public, max-age=300' );
		return $response;
	}

	/** Schema nodes of one page of entries, every @id once, each with @context. */
	private static function pieces( string $type, int $page ): array {
		$ids    = get_posts(
			array(
				'post_type'      => $type,
				'post_status'    => 'publish',
				'has_password'   => false,
				'posts_per_page' => self::per_page( $type ),
				'paged'          => $page,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);
		$pieces = array();
		$seen   = array();
		foreach ( $ids as $id ) {
			$post = get_post( (int) $id );
			if ( ! $post instanceof \WP_Post || \Geode\Modules\Meta\Resolver::post_noindex( $post ) ) {
				continue;
			}
			foreach ( Graph::nodes( Context::for_post( $post ) ) as $node ) {
				if ( ! is_array( $node ) ) {
					continue;
				}
				$node_id = Graph::id_of( $node );
				if ( '' !== $node_id ) {
					if ( isset( $seen[ $node_id ] ) ) {
						continue;
					}
					$seen[ $node_id ] = true;
				}
				$pieces[] = array( '@context' => 'https://schema.org' ) + $node;
			}
		}
		return $pieces;
	}
}
