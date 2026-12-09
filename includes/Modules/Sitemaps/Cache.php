<?php
/**
 * Output cache for generated files (sitemaps, llms.txt, Markdown versions).
 *
 * Every group has a generation. Cache keys contain it, so flushing a group is one option
 * update and old entries simply expire. Content changes mark the watched groups as changed:
 * the new generation applies at once in this request and is saved once, on shutdown.
 *
 * Shared by the sitemaps and files modules. Candidate for the core.
 *
 * @package Geode
 */

namespace Geode\Modules\Sitemaps;

defined( 'ABSPATH' ) || exit;

final class Cache {

	const OPTION_PREFIX = 'geode_cache_';

	/** @var array<string,bool> Groups flushed when content or settings change. */
	private static $watched = array();

	/** @var array<string,string> New generations of this request, saved on shutdown. */
	private static $changed = array();

	/** @var bool */
	private static $hooked = false;

	/** @return mixed|false */
	public static function get( string $group, string $key ) {
		return get_transient( self::key( $group, $key ) );
	}

	public static function set( string $group, string $key, $value, int $ttl = DAY_IN_SECONDS ): void {
		set_transient( self::key( $group, $key ), $value, $ttl );
	}

	public static function flush( string $group ): void {
		self::$changed[ $group ] = uniqid( '', true );
		if ( false === has_action( 'shutdown', array( __CLASS__, 'persist' ) ) ) {
			add_action( 'shutdown', array( __CLASS__, 'persist' ) );
		}
	}

	/** Save the new generations (once per request, however many posts were saved). */
	public static function persist(): void {
		foreach ( self::$changed as $group => $generation ) {
			update_option( self::OPTION_PREFIX . $group, $generation, false );
		}
		self::$changed = array();
	}

	public static function generation( string $group ): string {
		if ( isset( self::$changed[ $group ] ) ) {
			return self::$changed[ $group ];
		}
		return (string) get_option( self::OPTION_PREFIX . $group, '0' );
	}

	/** Flush this group whenever published content, terms, users or GEODE settings change. */
	public static function watch( string $group ): void {
		self::$watched[ $group ] = true;
		if ( self::$hooked ) {
			return;
		}
		self::$hooked = true;

		add_action( 'save_post', array( __CLASS__, 'on_save_post' ), 10, 2 );
		add_action( 'transition_post_status', array( __CLASS__, 'on_transition' ), 10, 3 );
		add_action( 'deleted_post', array( __CLASS__, 'flush_watched' ) );
		foreach ( array( 'created_term', 'edited_term', 'delete_term', 'profile_update', 'deleted_user' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'flush_watched' ) );
		}
		foreach ( array( 'geode/setting_changed', 'geode/post_meta_changed', 'geode/term_meta_changed' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'flush_watched' ) );
		}
		$options = array( 'blogname', 'blogdescription', 'blog_public', 'home', 'permalink_structure', 'show_on_front', 'page_on_front', 'page_for_posts' );
		foreach ( $options as $option ) {
			add_action( 'update_option_' . $option, array( __CLASS__, 'flush_watched' ) );
		}
	}

	public static function flush_watched(): void {
		foreach ( array_keys( self::$watched ) as $group ) {
			self::flush( $group );
		}
	}

	/** @param int $post_id */
	public static function on_save_post( $post_id, $post = null ): void {
		if ( wp_is_post_revision( (int) $post_id ) || wp_is_post_autosave( (int) $post_id ) ) {
			return;
		}
		if ( $post instanceof \WP_Post && 'publish' === $post->post_status ) {
			self::flush_watched();
		}
	}

	/** Covers publishing, unpublishing and scheduled posts going live (they do not always pass save_post). */
	public static function on_transition( $new_status, $old_status, $post = null ): void {
		if ( 'publish' === $new_status || 'publish' === $old_status ) {
			self::flush_watched();
		}
	}

	/** The plugin version is part of the key, so an update never serves files built by the old version. */
	private static function key( string $group, string $key ): string {
		return 'geode_' . $group . '_' . md5( GEODE_VERSION . '|' . self::generation( $group ) . '|' . $key );
	}
}
