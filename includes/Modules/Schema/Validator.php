<?php
/**
 * Static checks for a JSON-LD graph. Usable for GEODE's own graph and for any other graph
 * (e.g. a graph read from a rendered page). No requests, no side effects.
 *
 * Result: list of array( 'level' => 'error'|'warning', 'code' => string, 'message' => string, 'node_id' => string ).
 *
 * @package Geode
 */

namespace Geode\Modules\Schema;

defined( 'ABSPATH' ) || exit;

final class Validator {

	/** Types that need author and datePublished. */
	const ARTICLE_TYPES = array(
		'Article',
		'AdvertiserContentArticle',
		'AnalysisNewsArticle',
		'AskPublicNewsArticle',
		'BackgroundNewsArticle',
		'BlogPosting',
		'DiscussionForumPosting',
		'LiveBlogPosting',
		'NewsArticle',
		'OpinionNewsArticle',
		'ReportageNewsArticle',
		'ReviewNewsArticle',
		'Report',
		'SatiricalArticle',
		'ScholarlyArticle',
		'SocialMediaPosting',
		'TechArticle',
	);

	/**
	 * WebPage and its subtypes. FAQPage and QAPage are left out on purpose: they are often
	 * modelled as a separate node that is part of the page.
	 */
	const WEBPAGE_TYPES = array(
		'WebPage',
		'AboutPage',
		'CheckoutPage',
		'CollectionPage',
		'ContactPage',
		'ImageGallery',
		'ItemPage',
		'MediaGallery',
		'MedicalWebPage',
		'ProfilePage',
		'RealEstateListing',
		'SearchResultsPage',
		'VideoGallery',
	);

	/**
	 * Check a graph.
	 *
	 * @param array  $graph    JSON-LD document with @graph, a list of nodes or one node.
	 * @param string $site_url Home URL. References to this host are checked. Default: home_url( '/' ).
	 * @param string $page_url URL of the page. References to this page or to the home URL must resolve.
	 * @return array<int,array<string,string>>
	 */
	public static function validate( array $graph, string $site_url = '', string $page_url = '' ): array {
		if ( '' === $site_url ) {
			$site_url = home_url( '/' );
		}
		$nodes    = self::nodes_of( $graph );
		$findings = self::duplicate_ids( $nodes );

		// Node level checks.
		$known = array();
		foreach ( $nodes as $node ) {
			$id = self::id_of( $node );
			if ( '' !== $id ) {
				$known[ $id ] = 1;
			}
		}
		foreach ( $nodes as $node ) {
			self::collect_embedded( $node, $known, true );
		}
		$webpages = array();
		foreach ( $nodes as $node ) {
			$id    = self::id_of( $node );
			$types = self::types_of( $node );
			if ( ! $types ) {
				$findings[] = self::finding( 'error', 'missing_type', __( 'A node has no @type.', 'geode' ), $id );
			}
			if ( array_intersect( $types, self::ARTICLE_TYPES ) ) {
				if ( empty( $node['author'] ) ) {
					$findings[] = self::finding( 'error', 'article_missing_author', __( 'The article has no author.', 'geode' ), $id );
				}
				if ( empty( $node['datePublished'] ) ) {
					$findings[] = self::finding( 'error', 'article_missing_date', __( 'The article has no datePublished.', 'geode' ), $id );
				}
			}
			if ( in_array( 'BreadcrumbList', $types, true ) ) {
				self::check_breadcrumb( $node, $id, $findings );
			}
			if ( array_intersect( $types, self::WEBPAGE_TYPES ) ) {
				$webpages[] = $id;
				if ( false !== strpos( $id, '#' ) ) {
					$findings[] = self::finding( 'warning', 'webpage_id_fragment', __( 'The @id of the web page contains a fragment (#). Use the plain URL of the page, otherwise other tools create a second node for the same page.', 'geode' ), $id );
				}
			}
			if ( isset( $node['inLanguage'] ) && is_array( $node['inLanguage'] ) ) {
				$findings[] = self::finding( 'warning', 'inlanguage_list', __( 'inLanguage is a list. A page has one language: use one language code as text.', 'geode' ), $id );
			}
		}
		if ( count( $webpages ) > 1 ) {
			$labels = array();
			foreach ( $webpages as $webpage_id ) {
				$labels[] = '' !== $webpage_id ? $webpage_id : __( '(no @id)', 'geode' );
			}
			$findings[] = self::finding(
				'error',
				'multiple_webpages',
				/* translators: 1: number of nodes, 2: list of @ids */
				sprintf( __( 'The graph contains %1$d web page nodes (%2$s). A page needs exactly one.', 'geode' ), count( $webpages ), implode( ', ', $labels ) ),
				(string) $webpages[1]
			);
		}

		// References to @ids of the same site that do not exist in the graph.
		$refs = array();
		foreach ( $nodes as $node ) {
			$from = self::id_of( $node );
			foreach ( $node as $value ) {
				if ( is_array( $value ) ) {
					self::collect_refs( $value, $refs, $from );
				}
			}
		}
		$site_host = strtolower( (string) wp_parse_url( $site_url, PHP_URL_HOST ) );
		$site_doc  = untrailingslashit( $site_url );
		$page_doc  = '' !== $page_url ? untrailingslashit( $page_url ) : '';
		$reported  = array();
		foreach ( $refs as $ref ) {
			$target = $ref[0];
			if ( 0 === strpos( $target, '#' ) && '' !== $page_url ) {
				$target = $page_url . $target;
			}
			if ( isset( $known[ $target ] ) || isset( $reported[ $target ] ) ) {
				continue;
			}
			$host = strtolower( (string) wp_parse_url( $target, PHP_URL_HOST ) );
			if ( '' === $site_host || $host !== $site_host ) {
				continue;
			}
			$reported[ $target ] = true;
			$parts               = explode( '#', $target, 2 );
			$doc                 = untrailingslashit( $parts[0] );
			$from                = '' !== $ref[1] ? $ref[1] : __( 'A node', 'geode' );
			if ( $doc === $site_doc || ( '' !== $page_doc && $doc === $page_doc ) ) {
				$findings[] = self::finding(
					'error',
					'dangling_reference',
					/* translators: 1: @id of the referring node, 2: missing @id */
					sprintf( __( '%1$s refers to %2$s, but no node with this @id exists in the graph.', 'geode' ), $from, $target ),
					$ref[1]
				);
			} else {
				$findings[] = self::finding(
					'warning',
					'reference_elsewhere',
					/* translators: 1: @id of the referring node, 2: referenced @id */
					sprintf( __( '%1$s refers to %2$s, which is not part of this page\'s graph. Search engines usually do not follow such references.', 'geode' ), $from, $target ),
					$ref[1]
				);
			}
		}
		return $findings;
	}

	/**
	 * Errors for @ids defined by more than one node of a list (also used for the additional schema nodes,
	 * because the graph builder merges repeated @ids and the final graph never shows them).
	 *
	 * @param array[] $nodes Top-level nodes.
	 */
	public static function duplicate_ids( array $nodes ): array {
		$defined = array();
		foreach ( $nodes as $node ) {
			$id = is_array( $node ) ? self::id_of( $node ) : '';
			if ( '' !== $id ) {
				$defined[ $id ] = isset( $defined[ $id ] ) ? $defined[ $id ] + 1 : 1;
			}
		}
		$findings = array();
		foreach ( $defined as $id => $count ) {
			if ( $count > 1 ) {
				$findings[] = self::finding(
					'error',
					'duplicate_id',
					/* translators: 1: number of nodes, 2: @id */
					sprintf( __( '%1$d nodes use the same @id %2$s. Each @id may be defined only once per page.', 'geode' ), $count, (string) $id ),
					(string) $id
				);
			}
		}
		return $findings;
	}

	public static function finding( string $level, string $code, string $message, string $node_id = '' ): array {
		return array(
			'level'   => 'error' === $level ? 'error' : 'warning',
			'code'    => $code,
			'message' => $message,
			'node_id' => $node_id,
		);
	}

	/** @return array{errors:int,warnings:int} */
	public static function summary( array $findings ): array {
		$errors = 0;
		foreach ( $findings as $finding ) {
			if ( isset( $finding['level'] ) && 'error' === $finding['level'] ) {
				++$errors;
			}
		}
		return array(
			'errors'   => $errors,
			'warnings' => count( $findings ) - $errors,
		);
	}

	/* ------------------------------------------------------------------ */

	private static function nodes_of( array $graph ): array {
		if ( isset( $graph['@graph'] ) && is_array( $graph['@graph'] ) ) {
			$list = $graph['@graph'];
		} elseif ( Graph::is_list( $graph ) ) {
			$list = $graph;
		} else {
			unset( $graph['@context'] );
			$list = array( $graph );
		}
		return array_values( array_filter( $list, 'is_array' ) );
	}

	private static function id_of( array $node ): string {
		return isset( $node['@id'] ) && is_string( $node['@id'] ) ? $node['@id'] : '';
	}

	/** @return string[] The @type values of a node. */
	public static function types_of( array $node ): array {
		$type = $node['@type'] ?? null;
		if ( is_string( $type ) && '' !== $type ) {
			return array( $type );
		}
		$out = array();
		if ( is_array( $type ) ) {
			foreach ( $type as $item ) {
				if ( is_string( $item ) && '' !== $item ) {
					$out[] = $item;
				}
			}
		}
		return $out;
	}

	private static function check_breadcrumb( array $node, string $id, array &$findings ): void {
		$items = $node['itemListElement'] ?? null;
		if ( ! is_array( $items ) || array() === $items ) {
			$findings[] = self::finding( 'warning', 'breadcrumb_empty', __( 'The breadcrumb list has no entries.', 'geode' ), $id );
			return;
		}
		if ( ! Graph::is_list( $items ) ) {
			$items = array( $items );
		}
		$last = count( $items ) - 1;
		foreach ( $items as $i => $item ) {
			$target = is_array( $item ) && isset( $item['item'] ) ? $item['item'] : null;
			$has    = ( is_string( $target ) && '' !== $target )
				|| ( is_array( $target ) && ( ! empty( $target['@id'] ) || ! empty( $target['url'] ) ) );
			if ( ! $has ) {
				$findings[] = self::finding(
					$i === $last ? 'warning' : 'error',
					'breadcrumb_item_missing',
					/* translators: %d: position in the breadcrumb */
					sprintf( __( 'Breadcrumb entry %d has no "item" (URL).', 'geode' ), $i + 1 ),
					$id
				);
			}
		}
	}

	/** Collect pure references ({"@id": "..."} without further properties). */
	private static function collect_refs( array $value, array &$refs, string $from ): void {
		if ( 1 === count( $value ) && isset( $value['@id'] ) && is_string( $value['@id'] ) ) {
			$refs[] = array( $value['@id'], $from );
			return;
		}
		foreach ( $value as $child ) {
			if ( is_array( $child ) ) {
				self::collect_refs( $child, $refs, $from );
			}
		}
	}

	/** Nodes embedded inside other nodes also define their @id. */
	private static function collect_embedded( array $value, array &$known, bool $top ): void {
		if ( ! $top && isset( $value['@id'] ) && is_string( $value['@id'] ) && count( $value ) > 1 ) {
			$known[ $value['@id'] ] = 1;
		}
		foreach ( $value as $child ) {
			if ( is_array( $child ) ) {
				self::collect_embedded( $child, $known, false );
			}
		}
	}
}
