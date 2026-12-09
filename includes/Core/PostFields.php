<?php
/**
 * Registry of all per-post fields declared by modules (plus the core role field).
 * Registers them as REST-visible post meta and offers one read/write path for UI and AI.
 *
 * @package Geode
 */

namespace Geode\Core;

defined( 'ABSPATH' ) || exit;

final class PostFields {

	/** Meta capability for reading and changing the SEO data of one post: current_user_can( EDIT_CAP, $post_id ). */
	const EDIT_CAP = 'geode_edit_post_seo';

	/** @var array<string,array>|null */
	private static $fields = null;

	public static function init(): void {
		add_action( 'init', array( __CLASS__, 'register_meta' ), 20 );
		add_filter( 'map_meta_cap', array( __CLASS__, 'map_meta_cap' ), 10, 4 );
	}

	/**
	 * EDIT_CAP needs the SEO right; for posts that are not public (drafts, scheduled, private) also the right
	 * to edit the post itself. So the AI role works on the public site, not on unpublished content.
	 * Site owners can narrow it with the filter geode/post_seo_caps.
	 */
	public static function map_meta_cap( $caps, $cap, $user_id, $args ) {
		if ( self::EDIT_CAP !== $cap ) {
			return $caps;
		}
		$post = isset( $args[0] ) ? get_post( (int) $args[0] ) : null;
		if ( ! $post ) {
			return array( 'do_not_allow' );
		}
		$caps = array( Installer::CAP_EDIT );
		if ( ! is_post_publicly_viewable( $post ) ) {
			$caps = array_merge( $caps, map_meta_cap( 'edit_post', $user_id, $post->ID ) );
		}
		return (array) apply_filters( 'geode/post_seo_caps', $caps, $post, (int) $user_id );
	}

	/** Public post types GEODE handles (attachments excluded). */
	public static function post_types(): array {
		$types = get_post_types( array( 'public' => true ), 'names' );
		unset( $types['attachment'] );
		return array_values( apply_filters( 'geode/post_types', $types ) );
	}

	/** @return array<string,array> keyed by meta key */
	public static function all(): array {
		if ( null !== self::$fields ) {
			return self::$fields;
		}
		$fields = array(
			PageRole::META_KEY => array(
				'key'         => PageRole::META_KEY,
				'label'       => __( 'Page role', 'geode' ),
				'type'        => 'select',
				'section'     => 'advanced',
				'options'     => PageRole::roles(),
				'default'     => 'auto',
				'description' => __( 'What this page is for. Controls structured data, sitemap group and checks.', 'geode' ),
				'module'      => 'core',
			),
		);
		foreach ( Plugin::instance()->active_modules() as $module ) {
			foreach ( $module->post_fields() as $field ) {
				if ( empty( $field['key'] ) ) {
					continue;
				}
				$field['module']          = $module->id();
				$field['section']         = $field['section'] ?? 'advanced';
				$fields[ $field['key'] ] = $field;
			}
		}
		self::$fields = apply_filters( 'geode/post_fields', $fields );
		return self::$fields;
	}

	public static function register_meta(): void {
		foreach ( self::post_types() as $post_type ) {
			foreach ( self::all() as $key => $field ) {
				register_post_meta(
					$post_type,
					$key,
					array(
						'single'            => true,
						'type'              => 'checkbox' === ( $field['type'] ?? '' ) ? 'boolean' : 'string',
						// Values only in the edit context (block editor); the public REST view would expose e.g. focus keywords.
						'show_in_rest'      => array(
							'prepare_callback' => static function ( $value, $request, $args ) {
								if ( ! $request instanceof \WP_REST_Request || 'edit' !== $request['context'] ) {
									return null;
								}
								$schema = $args['schema'];
								if ( '' === $value && 'boolean' === ( $schema['type'] ?? '' ) ) {
									$value = false;
								}
								return is_wp_error( rest_validate_value_from_schema( $value, $schema ) ) ? null : rest_sanitize_value_from_schema( $value, $schema );
							},
						),
						'sanitize_callback' => static function ( $value ) use ( $field ) {
							return Settings::sanitize_field( $field, $value );
						},
						'auth_callback'     => static function ( $allowed, $meta_key, $post_id ) {
							return current_user_can( Installer::CAP_EDIT ) && current_user_can( 'edit_post', $post_id );
						},
					)
				);
			}
		}
	}

	/** All GEODE values of a post (raw stored values, empty string if unset). */
	public static function values( int $post_id ): array {
		$out = array();
		foreach ( self::all() as $key => $field ) {
			$value = get_post_meta( $post_id, $key, true );
			if ( 'checkbox' === ( $field['type'] ?? '' ) ) {
				$value = (bool) $value;
			}
			$out[ $key ] = $value;
		}
		return $out;
	}

	/**
	 * Validate and (unless dry run) write fields of one post.
	 *
	 * @param array $values meta key => value. Unknown keys are rejected.
	 * @return array|\WP_Error array( 'changes' => array( key => array( before, after ) ) )
	 */
	/**
	 * A value of a form field, sanitized for its type when it is read. JSON fields only lose invalid UTF-8 and
	 * control characters here: update() decodes them and rejects invalid JSON instead of storing it as empty.
	 *
	 * @param array $field Field definition.
	 * @param mixed $value Unslashed value from the request.
	 * @return mixed
	 */
	public static function sanitize_input( array $field, $value ) {
		if ( 'json' === ( $field['type'] ?? '' ) ) {
			return Settings::sanitize_plain_text( $value );
		}
		return Settings::sanitize_field( $field, $value );
	}

	public static function update( int $post_id, array $values, bool $dry_run, string $source ) {
		$post = get_post( $post_id );
		if ( ! $post || ! in_array( $post->post_type, self::post_types(), true ) ) {
			return new \WP_Error( 'geode_invalid_post', sprintf( /* translators: %d post id */ __( 'Post %d not found or not handled by GEODE.', 'geode' ), $post_id ) );
		}
		if ( ! current_user_can( self::EDIT_CAP, $post_id ) ) {
			return new \WP_Error( 'geode_forbidden', sprintf( /* translators: %d post id */ __( 'You are not allowed to change the SEO data of post %d.', 'geode' ), $post_id ) );
		}
		$fields  = self::all();
		$unknown = array_diff( array_keys( $values ), array_keys( $fields ) );
		if ( $unknown ) {
			return new \WP_Error( 'geode_unknown_field', sprintf( /* translators: %s field names */ __( 'Unknown field(s): %s', 'geode' ), implode( ', ', $unknown ) ) );
		}
		$changes = array();
		$errors  = array();
		foreach ( $values as $key => $value ) {
			$clean = Settings::sanitize_field( $fields[ $key ], $value );
			// Invalid JSON must never silently delete the stored value: reject it instead.
			if ( 'json' === ( $fields[ $key ]['type'] ?? '' ) && '' === $clean && '' !== trim( is_string( $value ) ? $value : (string) wp_json_encode( $value ) ) ) {
				$errors[ $key ] = __( 'Invalid JSON, value not saved.', 'geode' );
				continue;
			}
			$before = get_post_meta( $post_id, $key, true );
			if ( 'checkbox' === ( $fields[ $key ]['type'] ?? '' ) ) {
				$before = (bool) $before;
			}
			if ( wp_json_encode( $before ) === wp_json_encode( $clean ) ) {
				continue;
			}
			$changes[ $key ] = array(
				'before' => $before,
				'after'  => $clean,
			);
			if ( ! $dry_run ) {
				Store::set_post_meta( $post_id, $key, $clean, $source );
			}
		}
		$result = array( 'changes' => $changes );
		if ( $errors ) {
			$result['errors'] = $errors;
		}
		return $result;
	}
}
