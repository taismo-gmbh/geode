<?php
/**
 * All plugin settings live in ONE option (geode_settings), grouped by module id.
 * Never write the option directly: use Store::set_setting() so every change is logged.
 *
 * @package Geode
 */

namespace Geode\Core;

defined( 'ABSPATH' ) || exit;

final class Settings {

	const OPTION = 'geode_settings';

	/**
	 * Settings of the core that belong to no module, by group (stored like module settings, logged by Store, part of
	 * the export and import). No labels: they are read early (plugins_loaded, rest_api_init) and their own pages
	 * render them. mcp.enabled: GEODE's MCP server answers (Admin\AiAccess, Mcp\Server::enabled()).
	 */
	const CORE_FIELDS = array(
		'mcp' => array(
			array(
				'key'     => 'enabled',
				'type'    => 'checkbox',
				'default' => true,
			),
		),
	);

	/** @var array|null */
	private static $cache = null;

	public static function all(): array {
		if ( null === self::$cache ) {
			$value       = get_option( self::OPTION, array() );
			self::$cache = is_array( $value ) ? $value : array();
		}
		return self::$cache;
	}

	public static function module( string $module ): array {
		$all = self::all();
		return isset( $all[ $module ] ) && is_array( $all[ $module ] ) ? $all[ $module ] : array();
	}

	/**
	 * Read one setting. Falls back to the field default declared by the module, then to $default.
	 */
	public static function get( string $module, string $key, $default = null ) {
		$values = self::module( $module );
		if ( array_key_exists( $key, $values ) ) {
			return $values[ $key ];
		}
		if ( null === $default ) {
			$default = self::field_default( $module, $key );
		}
		return $default;
	}

	public static function module_enabled( string $id, bool $default ): bool {
		$modules = self::module( 'modules' );
		return array_key_exists( $id, $modules ) ? (bool) $modules[ $id ] : $default;
	}

	/** Internal: used by Store only. */
	public static function write( string $module, string $key, $value ): void {
		$all = self::all();
		if ( ! isset( $all[ $module ] ) || ! is_array( $all[ $module ] ) ) {
			$all[ $module ] = array();
		}
		$all[ $module ][ $key ] = $value;
		update_option( self::OPTION, $all, true );
		self::$cache = $all;
	}

	public static function flush_cache(): void {
		self::$cache = null;
	}

	/** Field definition a module (or the core, CORE_FIELDS) declares for a setting, or null. */
	public static function field( string $module_id, string $key ): ?array {
		$module = Plugin::instance()->module( $module_id );
		$fields = $module ? $module->settings_fields() : ( self::CORE_FIELDS[ $module_id ] ?? array() );
		foreach ( $fields as $field ) {
			if ( isset( $field['key'] ) && $field['key'] === $key ) {
				return $field;
			}
		}
		return null;
	}

	private static function field_default( string $module_id, string $key ) {
		$field = self::field( $module_id, $key );
		return $field ? ( $field['default'] ?? null ) : null;
	}

	/**
	 * Sanitize a value according to a field definition (used by admin forms and abilities).
	 */
	public static function sanitize_field( array $field, $value ) {
		$type = $field['type'] ?? 'text';
		switch ( $type ) {
			case 'checkbox':
				return (bool) $value;
			case 'number':
				$number = is_numeric( $value ) ? $value + 0 : ( $field['default'] ?? 0 );
				if ( isset( $field['min'] ) && $number < $field['min'] ) {
					$number = $field['min'];
				}
				if ( isset( $field['max'] ) && $number > $field['max'] ) {
					$number = $field['max'];
				}
				return $number;
			case 'url':
			case 'media':
				return esc_url_raw( (string) $value );
			case 'email':
				return sanitize_email( (string) $value );
			case 'textarea':
				return self::sanitize_text( $value, true );
			case 'raw':
				// Text files for trusted users only (robots.txt, llms.txt): every printable character is kept, because
				// paths, Markdown links in angle brackets and percent encoding must survive. Callers must check caps.
				return self::sanitize_plain_text( $value );
			case 'list':
			case 'url_list':
				if ( is_string( $value ) ) {
					$value = preg_split( '/\r\n|\r|\n/', $value );
				}
				$value = is_array( $value ) ? $value : array();
				// URLs keep percent encoding (e.g. Wikipedia links with umlauts); sanitize_text_field would destroy it.
				$value = array_map( 'url_list' === $type ? 'esc_url_raw' : 'sanitize_text_field', array_map( 'trim', array_map( 'strval', $value ) ) );
				return array_values( array_filter( $value, 'strlen' ) );
			case 'select':
				$options = isset( $field['options'] ) && is_array( $field['options'] ) ? array_keys( $field['options'] ) : array();
				$value   = (string) $value;
				return in_array( $value, array_map( 'strval', $options ), true ) ? $value : (string) ( $field['default'] ?? '' );
			case 'json':
				$value = is_string( $value ) ? trim( $value ) : wp_json_encode( $value );
				if ( '' === $value ) {
					return '';
				}
				json_decode( $value );
				return JSON_ERROR_NONE === json_last_error() ? $value : '';
			default:
				return self::sanitize_text( $value, false );
		}
	}

	/**
	 * Plain text that must keep every printable character: contents of text files (robots.txt, llms.txt,
	 * .htaccess), JSON while it is being corrected, URLs typed into a form. Removes invalid UTF-8 and all
	 * control characters (multi-line text keeps tab and line breaks, normalized to \n). sanitize_text_field()
	 * and sanitize_textarea_field() cannot be used here: they remove "<...>" (Markdown autolinks, Apache
	 * sections such as <IfModule>) and percent-encoded octets (%20, %C3%BC) and so change what the file means.
	 * Output is always escaped (esc_textarea(), esc_attr()) or served as text/plain with nosniff.
	 */
	public static function sanitize_plain_text( $value, bool $multiline = true ): string {
		$value = is_scalar( $value ) ? (string) $value : '';
		$value = wp_check_invalid_utf8( $value, true );
		$value = str_replace( array( "\r\n", "\r" ), "\n", $value );
		$value = (string) preg_replace( $multiline ? '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/' : '/[\x00-\x1F\x7F]/', '', $value );
		return $multiline ? $value : trim( $value );
	}

	/**
	 * Like sanitize_text_field(), but keeps template variables such as %category%, %date% or %customfield(name)%.
	 * sanitize_text_field() treats "%ca" or "%da" as URL-encoded octets and deletes them.
	 */
	public static function sanitize_text( $value, bool $multiline = false ): string {
		$value  = is_scalar( $value ) ? (string) $value : '';
		$tokens = array();
		$masked = preg_replace_callback(
			'/%customfield\([A-Za-z0-9_-]{1,100}\)%|%[a-z_]+%/i',
			static function ( $match ) use ( &$tokens ) {
				$placeholder            = 'GEODEVAR' . count( $tokens ) . 'Z';
				$tokens[ $placeholder ] = $match[0];
				return $placeholder;
			},
			$value
		);
		$value = null === $masked ? $value : $masked;
		$value = $multiline ? sanitize_textarea_field( $value ) : sanitize_text_field( $value );
		return strtr( $value, $tokens );
	}
}
