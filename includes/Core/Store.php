<?php
/**
 * The only write path for GEODE data. Every change is recorded in the changelog,
 * so it can be shown and reverted. Writing post meta never touches post_modified.
 *
 * @package Geode
 */

namespace Geode\Core;

defined( 'ABSPATH' ) || exit;

final class Store {

	/**
	 * @param string $source ui|ability|rest|import|revert|system
	 * @return bool True if the value changed.
	 */
	public static function set_post_meta( int $post_id, string $key, $value, string $source = 'ui' ): bool {
		$before = get_post_meta( $post_id, $key, true );
		if ( self::same( $before, $value ) ) {
			return false;
		}
		if ( self::is_empty( $value ) ) {
			delete_post_meta( $post_id, $key );
		} else {
			update_post_meta( $post_id, $key, wp_slash( $value ) );
		}
		Changelog::record( 'post', $post_id, $key, $before, $value, $source );
		do_action( 'geode/post_meta_changed', $post_id, $key, $value, $before, $source );
		return true;
	}

	public static function set_term_meta( int $term_id, string $key, $value, string $source = 'ui' ): bool {
		$before = get_term_meta( $term_id, $key, true );
		if ( self::same( $before, $value ) ) {
			return false;
		}
		if ( self::is_empty( $value ) ) {
			delete_term_meta( $term_id, $key );
		} else {
			update_term_meta( $term_id, $key, wp_slash( $value ) );
		}
		Changelog::record( 'term', $term_id, $key, $before, $value, $source );
		do_action( 'geode/term_meta_changed', $term_id, $key, $value, $before, $source );
		return true;
	}

	public static function set_setting( string $module, string $key, $value, string $source = 'ui' ): bool {
		$values = Settings::module( $module );
		$before = array_key_exists( $key, $values ) ? $values[ $key ] : null;
		if ( self::same( $before, $value ) ) {
			return false;
		}
		Settings::write( $module, $key, $value );
		Changelog::record( 'setting', 0, $module . '.' . $key, $before, $value, $source );
		do_action( 'geode/setting_changed', $module, $key, $value, $before, $source );
		return true;
	}

	private static function same( $a, $b ): bool {
		if ( self::is_empty( $a ) && self::is_empty( $b ) ) {
			return true;
		}
		return wp_json_encode( $a ) === wp_json_encode( $b );
	}

	private static function is_empty( $value ): bool {
		return null === $value || '' === $value || array() === $value;
	}
}
