<?php
/**
 * Template variable %customfield(name)% (spelling of Rank Math, Yoast SEO: %%cf_name%%): the value of a custom
 * field of the entry in title, description and social templates. Entries only; in archives it stays empty.
 *
 * Every field may be used, also fields whose name starts with an underscore (as in Yoast SEO and Rank Math), except
 * WordPress' internal keys and keys whose name suggests a secret. Only scalar values are printed: tags removed,
 * white space collapsed, shortened to MAX_VALUE characters. Arrays and objects give an empty string.
 *
 * @package Geode
 */

namespace Geode\Modules\Meta;

defined( 'ABSPATH' ) || exit;

final class CustomField {

	/** Longest field name GEODE accepts. */
	const MAX_NAME = 100;

	/** Longest value inserted, in characters (shortened at a word boundary). */
	const MAX_VALUE = 160;

	/** Valid field name: letters, digits, underscore, hyphen; at most MAX_NAME characters. */
	const NAME_PATTERN = '/^[A-Za-z0-9_-]{1,100}$/';

	/** Variable with a valid name; group 1 is the name. */
	const TOKEN_PATTERN = '/%customfield\(([A-Za-z0-9_-]{1,100})\)%/';

	/** Any %customfield(...)% in a template, also with an invalid name: what has no value is removed. */
	const ANY_TOKEN_PATTERN = '/%customfield\([^()%\r\n]{0,200}\)%/';

	/** Internal keys of WordPress, never printed (compared in lower case). */
	const BLOCKED_KEYS = array(
		'_edit_lock',
		'_edit_last',
		'_wp_old_slug',
		'_wp_old_date',
		'_wp_page_template',
		'_thumbnail_id',
		'_wp_attached_file',
		'_wp_attachment_metadata',
		'_wp_attachment_backup_sizes',
		'_wp_trash_meta_status',
		'_wp_trash_meta_time',
		'_wp_desired_post_slug',
		'_encloseme',
		'_pingme',
		'enclosure',
	);

	/** Prefixes of internal keys (compared in lower case). */
	const BLOCKED_PREFIXES = array( '_wp_', '_oembed_', '_menu_item_' );

	/**
	 * Names that suggest a secret, case-insensitive: pass, token, secret, apikey/api_key, private, nonce, credential,
	 * auth (but not author or authority), and key, salt or hash as a word of the name (stripe_key, but not keyword).
	 */
	const SECRET_PATTERN = '/pass|token|secret|api[_-]?key|private|nonce|credential|auth(?!or(?!i[sz]))|(?:^|[_-])(?:key|salt|hash)(?:[_-]|$)/i';

	/** Letters, digits, underscore and hyphen, 1 to MAX_NAME characters. */
	public static function valid_name( string $name ): bool {
		return 1 === preg_match( self::NAME_PATTERN, $name );
	}

	/**
	 * May %customfield(name)% print this field? Not for invalid names, internal keys and names that suggest a secret.
	 *
	 * @param string        $name Meta key.
	 * @param \WP_Post|null $post Post, null when only the name is checked (Yoast import).
	 */
	public static function allowed( string $name, $post = null ): bool {
		if ( ! self::valid_name( $name ) ) {
			return false;
		}
		$lower   = strtolower( $name );
		$allowed = ! in_array( $lower, self::BLOCKED_KEYS, true ) && 0 === preg_match( self::SECRET_PATTERN, $name );
		foreach ( self::BLOCKED_PREFIXES as $prefix ) {
			if ( 0 === strpos( $lower, $prefix ) ) {
				$allowed = false;
			}
		}
		/**
		 * Filter whether %customfield(name)% may print a custom field. GEODE blocks WordPress' internal keys
		 * (CustomField::BLOCKED_KEYS, CustomField::BLOCKED_PREFIXES) and names that suggest a secret
		 * (CustomField::SECRET_PATTERN). Return false to block further fields, true to allow a blocked one.
		 * Invalid names (other characters than letters, digits, "_" and "-") are never used.
		 *
		 * @param bool          $allowed
		 * @param string        $name    Meta key.
		 * @param \WP_Post|null $post    Post, or null when only the name is checked.
		 */
		return (bool) apply_filters( 'geode/meta/custom_field_allowed', $allowed, $name, $post instanceof \WP_Post ? $post : null );
	}

	/** Value of one field of a post as plain text, shortened; empty if not allowed, missing, an array or an object. */
	public static function value( \WP_Post $post, string $name ): string {
		if ( ! self::allowed( $name, $post ) ) {
			return '';
		}
		$raw = get_post_meta( $post->ID, $name, true );
		/**
		 * Filter the raw value of a custom field before GEODE turns it into plain text, e.g. to turn the array of a
		 * fields plugin into text. The result is cleaned like any value: scalars only, tags removed, shortened.
		 *
		 * @param mixed    $raw
		 * @param string   $name Meta key.
		 * @param \WP_Post $post
		 */
		$raw = apply_filters( 'geode/meta/custom_field_value', $raw, $name, $post );
		if ( ! is_scalar( $raw ) ) {
			return '';
		}
		return Resolver::truncate( Resolver::plain( (string) $raw ), self::MAX_VALUE );
	}

	/**
	 * Template variables for every %customfield(name)% in a template: "customfield(name)" => value.
	 *
	 * @return array<string,string>
	 */
	public static function vars( \WP_Post $post, string $template ): array {
		$out = array();
		foreach ( self::names( $template ) as $name ) {
			$out[ 'customfield(' . $name . ')' ] = self::value( $post, $name );
		}
		return $out;
	}

	/**
	 * Valid field names used in a template.
	 *
	 * @return string[]
	 */
	public static function names( string $template ): array {
		if ( false === strpos( $template, '%customfield(' ) || ! preg_match_all( self::TOKEN_PATTERN, $template, $matches ) ) {
			return array();
		}
		return array_values( array_unique( $matches[1] ) );
	}

	/**
	 * Values for the live previews (meta box, template page): the fields the given templates use, plus up to 20
	 * public custom fields of the post (no underscore at the start, as WordPress lists them under "Custom Fields"),
	 * so a variable typed into a template shows its value right away. Empty values (blocked fields, lists) are left
	 * out: the previews treat a missing field as empty, like the website.
	 *
	 * @param string[] $templates Templates the preview starts with.
	 * @return array<string,string> Field name => value.
	 */
	public static function preview_values( \WP_Post $post, array $templates ): array {
		$out = array();
		foreach ( $templates as $template ) {
			foreach ( self::names( is_string( $template ) ? $template : '' ) as $name ) {
				$value = self::value( $post, $name );
				if ( '' !== $value ) {
					$out[ $name ] = $value;
				}
			}
		}
		$count = 0;
		foreach ( array_keys( (array) get_post_meta( $post->ID ) ) as $name ) {
			$name = (string) $name;
			if ( $count >= 20 ) {
				break;
			}
			if ( isset( $out[ $name ] ) || ! self::valid_name( $name ) || is_protected_meta( $name, 'post' ) ) {
				continue;
			}
			$value = self::value( $post, $name );
			if ( '' !== $value ) {
				$out[ $name ] = $value;
				++$count;
			}
		}
		return $out;
	}
}
