<?php
/**
 * People of the organization (founders, team, authors): cleaning of the stored list and their
 * Person nodes. Stable @id {home}#person-{slug}; the slug is set once and kept when the name changes.
 * A person linked to a WordPress user replaces that user's author node in articles.
 *
 * Stored format (setting "persons"): list of array( slug, name, job_title (string[]), image (attachment ID
 * or URL), url, description, same_as (string[]), email, founder (bool), user_id (int) ).
 * url and same_as may start with {home} (Graph::HOME, 1.2.0): stored as written, replaced by the home URL on output.
 *
 * @package Geode
 */

namespace Geode\Modules\Schema;

defined( 'ABSPATH' ) || exit;

final class Persons {

	const MAX = 50;

	/** Fields of one person as accepted from forms and abilities. */
	const FIELDS = array( 'slug', 'name', 'job_title', 'image', 'url', 'description', 'same_as', 'email', 'founder', 'user_id' );

	/** @return array[] Stored persons with name and slug. */
	public static function all( array $s ): array {
		$out = array();
		foreach ( (array) ( $s['persons'] ?? array() ) as $person ) {
			if ( is_array( $person ) && ! empty( $person['name'] ) && ! empty( $person['slug'] ) && is_string( $person['slug'] ) ) {
				$out[] = $person;
			}
		}
		return $out;
	}

	public static function id( array $person ): string {
		return Graph::id( 'person-' . $person['slug'] );
	}

	/** @return string[] @ids of all persons. */
	public static function ids( array $s ): array {
		return array_map( array( __CLASS__, 'id' ), self::all( $s ) );
	}

	/** The person linked to a WordPress user, or null. */
	public static function for_user( array $s, int $user_id ): ?array {
		if ( $user_id <= 0 ) {
			return null;
		}
		foreach ( self::all( $s ) as $person ) {
			if ( (int) ( $person['user_id'] ?? 0 ) === $user_id ) {
				return $person;
			}
		}
		return null;
	}

	/** @return array[] {"@id": ...} of the founders. Only for organizations. */
	public static function founder_refs( array $s ): array {
		if ( Entity::is_person( $s ) ) {
			return array();
		}
		$out = array();
		foreach ( self::all( $s ) as $person ) {
			if ( ! empty( $person['founder'] ) ) {
				$out[] = array( '@id' => self::id( $person ) );
			}
		}
		return $out;
	}

	/** Person node. */
	public static function node( array $person, array $s ): array {
		$titles = array_values( array_filter( array_map( array( Context::class, 'text' ), (array) ( $person['job_title'] ?? array() ) ), 'strlen' ) );
		$url    = Entity::clean_url( Graph::expand_home( (string) ( $person['url'] ?? '' ) ) );
		$user   = (int) ( $person['user_id'] ?? 0 );
		if ( '' === $url && $user > 0 && get_userdata( $user ) ) {
			$url = (string) get_author_posts_url( $user );
		}
		$node  = array(
			'@type'       => 'Person',
			'@id'         => self::id( $person ),
			'name'        => Context::text( $person['name'] ),
			'jobTitle'    => 1 === count( $titles ) ? $titles[0] : $titles,
			'url'         => $url,
			'description' => Context::text( $person['description'] ?? '' ),
			'sameAs'      => Entity::url_list( array_map( array( Graph::class, 'expand_home' ), array_map( 'strval', array_filter( (array) ( $person['same_as'] ?? array() ), 'is_scalar' ) ) ) ),
			'email'       => isset( $person['email'] ) && is_scalar( $person['email'] ) ? sanitize_email( (string) $person['email'] ) : '',
		);
		$image = Entity::image_data( $person['image'] ?? '' );
		if ( $image ) {
			$node['image'] = array(
				'@type'      => 'ImageObject',
				'url'        => $image['url'],
				'contentUrl' => $image['url'],
				'width'      => ! empty( $image['width'] ) ? (int) $image['width'] : null,
				'height'     => ! empty( $image['height'] ) ? (int) $image['height'] : null,
			);
		}
		if ( ! Entity::is_person( $s ) ) {
			$node['worksFor'] = array( '@id' => Entity::id( $s ) );
		}
		return $node;
	}

	/**
	 * Clean a submitted list of persons. Entries without any value are ignored.
	 *
	 * @param mixed    $items  List of person arrays.
	 * @param string[] $errors Receives one message per problem; the caller saves nothing if there are any.
	 */
	public static function clean_list( $items, array &$errors ): array {
		$out   = array();
		$slugs = array();
		$users = array();
		foreach ( array_values( is_array( $items ) ? $items : array() ) as $i => $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$person = self::clean_one( $item, $errors, $i + 1 );
			if ( null === $person ) {
				continue;
			}
			$base = $person['slug'];
			$n    = 2;
			while ( in_array( $person['slug'], $slugs, true ) ) {
				$person['slug'] = $base . '-' . $n++;
			}
			$slugs[] = $person['slug'];
			if ( $person['user_id'] > 0 ) {
				if ( in_array( $person['user_id'], $users, true ) ) {
					/* translators: %s: person name */
					$errors[] = sprintf( __( '%s: this WordPress user is already linked to another person.', 'geode' ), $person['name'] );
				}
				$users[] = $person['user_id'];
			}
			$out[] = $person;
		}
		if ( count( $out ) > self::MAX ) {
			/* translators: %d: maximum number of persons */
			$errors[] = sprintf( __( 'At most %d persons.', 'geode' ), self::MAX );
		}
		return $out;
	}

	/**
	 * Absolute http(s) URL, or an address that starts with {home} (kept as {home}/path, checked with the home URL
	 * put in). Empty string if invalid.
	 */
	private static function clean_url( string $url ): string {
		$url = trim( $url );
		if ( 0 !== strpos( $url, Graph::HOME ) ) {
			return Entity::clean_url( $url );
		}
		$clean = Entity::clean_url( Graph::expand_home( $url ) );
		$home  = untrailingslashit( Graph::base() );
		if ( '' === $clean || 0 !== strpos( $clean, $home ) ) {
			return '';
		}
		return Graph::HOME . substr( $clean, strlen( $home ) );
	}

	/** One person, or null if the entry is empty. */
	private static function clean_one( array $item, array &$errors, int $position ): ?array {
		$text = static function ( $value, bool $multiline = false ): string {
			$value = is_scalar( $value ) ? (string) $value : '';
			return $multiline ? sanitize_textarea_field( $value ) : sanitize_text_field( $value );
		};
		$list = static function ( $value ): array {
			if ( is_string( $value ) ) {
				$value = preg_split( '/\r\n|\r|\n/', $value );
			}
			$out = array();
			foreach ( is_array( $value ) ? $value : array() as $entry ) {
				$entry = is_scalar( $entry ) ? trim( (string) $entry ) : '';
				if ( '' !== $entry ) {
					$out[] = $entry;
				}
			}
			return $out;
		};

		$person = array(
			'slug'        => strtolower( $text( $item['slug'] ?? '' ) ),
			'name'        => $text( $item['name'] ?? '' ),
			'job_title'   => array_slice( array_map( $text, $list( $item['job_title'] ?? array() ) ), 0, 10 ),
			'image'       => '',
			'url'         => '',
			'description' => $text( $item['description'] ?? '', true ),
			'same_as'     => array(),
			'email'       => '',
			'founder'     => ! empty( $item['founder'] ),
			'user_id'     => isset( $item['user_id'] ) && is_numeric( $item['user_id'] ) ? max( 0, (int) $item['user_id'] ) : 0,
		);
		$raw_image = isset( $item['image'] ) && is_scalar( $item['image'] ) ? trim( (string) $item['image'] ) : '';
		$raw_url   = isset( $item['url'] ) && is_scalar( $item['url'] ) ? trim( (string) $item['url'] ) : '';
		$raw_email = isset( $item['email'] ) && is_scalar( $item['email'] ) ? trim( (string) $item['email'] ) : '';
		$raw_same  = $list( $item['same_as'] ?? array() );

		$empty = '' === $person['name'] && ! $person['job_title'] && '' === $raw_image && '' === $raw_url && '' === $person['description'] && ! $raw_same && '' === $raw_email;
		if ( $empty ) {
			return null;
		}
		/* translators: %d: position of the person in the list */
		$label = '' !== $person['name'] ? $person['name'] : sprintf( __( 'Person %d', 'geode' ), $position );
		if ( '' === $person['name'] ) {
			/* translators: %s: label of the person */
			$errors[] = sprintf( __( '%s: the name is missing.', 'geode' ), $label );
		}
		if ( '' === $person['slug'] || ! preg_match( '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $person['slug'] ) ) {
			$person['slug'] = sanitize_title( $person['name'] );
			if ( ! preg_match( '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $person['slug'] ) ) {
				$person['slug'] = 'p' . substr( md5( $person['name'] ), 0, 8 );
			}
		}
		if ( '' !== $raw_image ) {
			$image = Schema::clean_entity_value( 'image', $raw_image );
			if ( is_wp_error( $image ) ) {
				/* translators: 1: label of the person, 2: error message */
				$errors[] = sprintf( __( '%1$s: photo: %2$s', 'geode' ), $label, $image->get_error_message() );
			} else {
				$person['image'] = $image;
			}
		}
		if ( '' !== $raw_url ) {
			$person['url'] = self::clean_url( $raw_url );
			if ( '' === $person['url'] ) {
				/* translators: %s: label of the person */
				$errors[] = sprintf( __( '%s: the URL is not an absolute http(s) URL.', 'geode' ), $label );
			}
		}
		foreach ( $raw_same as $url ) {
			$clean = self::clean_url( $url );
			if ( '' === $clean ) {
				/* translators: 1: label of the person, 2: URL */
				$errors[] = sprintf( __( '%1$s: not an absolute http(s) URL: %2$s', 'geode' ), $label, $url );
			} elseif ( ! in_array( $clean, $person['same_as'], true ) ) {
				$person['same_as'][] = $clean;
			}
		}
		if ( '' !== $raw_email ) {
			$person['email'] = sanitize_email( $raw_email );
			if ( '' === $person['email'] || ! is_email( $person['email'] ) ) {
				/* translators: %s: label of the person */
				$errors[] = sprintf( __( '%s: not a valid email address.', 'geode' ), $label );
			}
		}
		if ( $person['user_id'] > 0 && ! get_userdata( $person['user_id'] ) ) {
			/* translators: %s: label of the person */
			$errors[] = sprintf( __( '%s: the linked WordPress user does not exist.', 'geode' ), $label );
			$person['user_id'] = 0;
		}
		return $person;
	}
}
