<?php
/**
 * Additional schema: raw JSON-LD nodes the site owner adds to the graph, each on all pages or on the
 * home page only (e.g. Brand, Service, OfferCatalog, Book, FAQ of the home page). A node with the @id
 * of a node GEODE builds (organization, website, a person, the home page) extends it property by
 * property, like the custom JSON-LD of a page; every other node needs an @type.
 *
 * Stored format (setting "extra_nodes"): list of array( 'json' => one node as JSON, 'scope' => all|home ).
 * "#fragment" @ids are stored as home URL plus fragment, at any depth (1.2.0; before only the top @id). {home}
 * (Graph::HOME) is stored as written and replaced on output, so the nodes survive a move of the site.
 *
 * @package Geode
 */

namespace Geode\Modules\Schema;

defined( 'ABSPATH' ) || exit;

final class Extra {

	const MAX = 200;

	const SCOPES = array( 'all', 'home' );

	/** @var array<string,array|null> Decoded nodes per JSON string, per request. */
	private static $decoded = array();

	/** @ids of the nodes GEODE builds itself on every page or on the home page (targets for extensions). */
	public static function built_ids( array $s ): array {
		$home = Context::for_home();
		return array_values(
			array_unique(
				array_merge(
					array( Graph::id( 'website' ), Entity::id( $s ), Graph::id( 'logo' ), Graph::id( 'personimage' ), (string) $home['url'] ),
					Persons::ids( $s )
				)
			)
		);
	}

	/** @return array[] Stored entries with their decoded node: array( node, scope ). */
	public static function entries( array $s ): array {
		$out = array();
		foreach ( (array) ( $s['extra_nodes'] ?? array() ) as $item ) {
			if ( ! is_array( $item ) || ! isset( $item['json'] ) || ! is_string( $item['json'] ) ) {
				continue;
			}
			if ( ! array_key_exists( $item['json'], self::$decoded ) ) {
				$node                           = json_decode( $item['json'], true );
				self::$decoded[ $item['json'] ] = is_array( $node ) && ! Graph::is_list( $node ) ? $node : null;
			}
			if ( null !== self::$decoded[ $item['json'] ] ) {
				$out[] = array(
					'node'  => self::$decoded[ $item['json'] ],
					'scope' => 'home' === ( $item['scope'] ?? '' ) ? 'home' : 'all',
				);
			}
		}
		return $out;
	}

	/**
	 * @param string $scope "all" or "home" for the nodes of one scope, "" for all nodes.
	 * @return string[] @ids of the stored nodes, {home} replaced.
	 */
	public static function ids( array $s, string $scope = '' ): array {
		$ids = array();
		foreach ( self::entries( $s ) as $entry ) {
			if ( isset( $entry['node']['@id'] ) && is_string( $entry['node']['@id'] ) && ( '' === $scope || $scope === $entry['scope'] ) ) {
				$ids[] = Graph::expand_home( $entry['node']['@id'] );
			}
		}
		return $ids;
	}

	/** Nodes for a page: all "all pages" nodes, plus the "home page only" nodes on the home page. {home} replaced. */
	public static function for_context( array $s, array $context ): array {
		$front = self::is_front( $context );
		$out   = array();
		foreach ( self::entries( $s ) as $entry ) {
			if ( 'all' === $entry['scope'] || $front ) {
				$out[] = self::resolve( $entry['node'] );
			}
		}
		return $out;
	}

	/** A node as it is printed: {home} replaced and "#fragment" @ids (older stored values) resolved against the home URL. */
	public static function resolve( array $node ): array {
		return Graph::resolve_ids( $node, Graph::base() );
	}

	public static function is_front( array $context ): bool {
		if ( 'home' === ( $context['type'] ?? '' ) ) {
			return true;
		}
		$post     = $context['post'] ?? null;
		$front_id = 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_on_front' ) : 0;
		return $post instanceof \WP_Post && $front_id > 0 && (int) $post->ID === $front_id && (int) ( $context['paged'] ?? 1 ) < 2;
	}

	/**
	 * Clean a submitted list. Each entry: array( 'json' => string ) or array( 'node' => array ), plus 'scope'.
	 * A JSON value with @graph or a list is split into one entry per node. Missing @ids are generated;
	 * "#fragment" @ids are resolved against the home URL.
	 *
	 * @param mixed    $items  Entries.
	 * @param array    $s      Settings the nodes will be used with (persons decide which @ids are extensions).
	 * @param string[] $errors Receives one message per problem; the caller saves nothing if there are any.
	 * @return array[] Entries in the stored format.
	 */
	public static function clean_list( $items, array $s, array &$errors ): array {
		$built = self::built_ids( $s );
		$nodes = array();
		$pos   = 0;
		foreach ( array_values( is_array( $items ) ? $items : array() ) as $item ) {
			++$pos;
			if ( ! is_array( $item ) ) {
				continue;
			}
			$scope = isset( $item['scope'] ) && in_array( $item['scope'], self::SCOPES, true ) ? $item['scope'] : 'all';
			$value = $item['node'] ?? null;
			if ( null === $value ) {
				$json = isset( $item['json'] ) && is_string( $item['json'] ) ? trim( $item['json'] ) : '';
				if ( '' === $json ) {
					continue;
				}
				$value = json_decode( $json, true );
				if ( JSON_ERROR_NONE !== json_last_error() ) {
					/* translators: 1: position, 2: JSON error */
					$errors[] = sprintf( __( 'Node %1$d: invalid JSON (%2$s).', 'geode' ), $pos, json_last_error_msg() );
					continue;
				}
			}
			if ( ! is_array( $value ) ) {
				/* translators: %d: position */
				$errors[] = sprintf( __( 'Node %d: expected a JSON object.', 'geode' ), $pos );
				continue;
			}
			if ( isset( $value['@graph'] ) && is_array( $value['@graph'] ) ) {
				$value = $value['@graph'];
			}
			foreach ( Graph::is_list( $value ) ? $value : array( $value ) as $node ) {
				if ( ! is_array( $node ) || array() === $node || Graph::is_list( $node ) ) {
					/* translators: %d: position */
					$errors[] = sprintf( __( 'Node %d: expected a JSON object.', 'geode' ), $pos );
					continue;
				}
				unset( $node['@context'] );
				$nodes[] = array(
					'node'  => $node,
					'scope' => $scope,
					'pos'   => $pos,
				);
			}
		}
		if ( count( $nodes ) > self::MAX ) {
			/* translators: %d: maximum number of nodes */
			$errors[] = sprintf( __( 'At most %d additional nodes.', 'geode' ), self::MAX );
		}

		$used = array();
		foreach ( $nodes as $entry ) {
			if ( isset( $entry['node']['@id'] ) && is_string( $entry['node']['@id'] ) ) {
				$used[] = Graph::expand_home( self::absolute( trim( $entry['node']['@id'] ) ) );
			}
		}
		$out  = array();
		$list = array();
		foreach ( $nodes as $entry ) {
			$node = $entry['node'];
			$id   = isset( $node['@id'] ) && is_string( $node['@id'] ) ? trim( $node['@id'] ) : '';
			if ( isset( $node['@id'] ) && ! is_string( $node['@id'] ) ) {
				/* translators: %d: position */
				$errors[] = sprintf( __( 'Node %d: @id must be text.', 'geode' ), $entry['pos'] );
				continue;
			}
			$has_type = ! empty( $node['@type'] ) && ( is_string( $node['@type'] ) || is_array( $node['@type'] ) );
			if ( '' === $id ) {
				$base = $has_type ? sanitize_title( (string) ( is_array( $node['@type'] ) ? reset( $node['@type'] ) : $node['@type'] ) ) : 'node';
				$id   = Graph::id( ( '' !== $base ? $base : 'node' ) . '-' . substr( md5( (string) wp_json_encode( $node ) ), 0, 6 ) );
				$n    = 2;
				while ( in_array( $id, $used, true ) ) {
					$id = Graph::id( $base . '-' . substr( md5( (string) wp_json_encode( $node ) . $n++ ), 0, 6 ) );
				}
				$used[] = $id;
			}
			$node = self::absolute_ids( array( '@id' => self::absolute( $id ) ) + $node );
			if ( ! $has_type && ! in_array( Graph::expand_home( $node['@id'] ), $built, true ) ) {
				/* translators: 1: position, 2: @id */
				$errors[] = sprintf( __( 'Node %1$d (%2$s) has no @type. Only nodes that extend a node built by GEODE (organization, website, a person, the home page) may leave it out.', 'geode' ), $entry['pos'], $node['@id'] );
				continue;
			}
			$list[] = self::resolve( $node );
			$out[]  = array(
				'json'  => (string) wp_json_encode( $node, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ),
				'scope' => $entry['scope'],
			);
		}
		foreach ( Validator::duplicate_ids( $list ) as $finding ) {
			$errors[] = $finding['message'];
		}
		return $out;
	}

	/** Short description of a node for lists: types, @id and whether it extends a GEODE node. */
	public static function describe( array $node, array $built ): array {
		$types = $node['@type'] ?? '';
		$id    = isset( $node['@id'] ) && is_string( $node['@id'] ) ? $node['@id'] : '';
		return array(
			'id'      => $id,
			'type'    => is_array( $types ) ? implode( ', ', array_filter( $types, 'is_string' ) ) : (string) $types,
			'extends' => in_array( Graph::expand_home( $id ), $built, true ),
		);
	}

	/** "#fragment" => home URL plus #fragment. */
	private static function absolute( string $id ): string {
		return 0 === strpos( $id, '#' ) ? Graph::base() . $id : $id;
	}

	/** "#fragment" @ids at any depth => home URL plus #fragment, e.g. "hasOfferCatalog": {"@id": "#offers"}. {home} stays. */
	private static function absolute_ids( array $value ): array {
		foreach ( $value as $key => $child ) {
			if ( '@id' === $key && is_string( $child ) ) {
				$value[ $key ] = self::absolute( trim( $child ) );
			} elseif ( is_array( $child ) ) {
				$value[ $key ] = self::absolute_ids( $child );
			}
		}
		return $value;
	}
}
