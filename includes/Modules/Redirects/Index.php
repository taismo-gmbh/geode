<?php
/**
 * Cached lookup index of all enabled rules, kept in one option.
 *
 * The frontend reads only this option: plain rules as fingerprint => rule id, regex rules as
 * id => pattern. A request that matches no rule causes no database query. The option is
 * autoloaded up to a size limit (filter geode/redirects/index_autoload_max), above that it
 * costs one query per request instead of bloating every page load.
 *
 * @package Geode
 */

namespace Geode\Modules\Redirects;

use Geode\Core\Settings;

defined( 'ABSPATH' ) || exit;

final class Index {

	const OPTION       = 'geode_redirects_index';
	const FORMAT       = 1;
	const AUTOLOAD_MAX = 5000;

	/** @var array|null */
	private static $cache = null;

	/** @return array{format:int,query:bool,exact:array<string,int>,regex:array<int,string>} */
	public static function get(): array {
		if ( null !== self::$cache ) {
			return self::$cache;
		}
		$index = get_option( self::OPTION );
		if ( ! is_array( $index )
			|| (int) ( $index['format'] ?? 0 ) !== self::FORMAT
			|| (bool) ( $index['query'] ?? false ) !== self::respect_query()
			|| ! isset( $index['exact'], $index['regex'] ) ) {
			$index = self::rebuild();
		}
		self::$cache = $index;
		return $index;
	}

	/** Setting "respect query string": plain rules with a query string only match that query. */
	public static function respect_query(): bool {
		return (bool) Settings::get( 'redirects', 'respect_query', false );
	}

	public static function rebuild(): array {
		global $wpdb;
		$respect = self::respect_query();
		$index   = array(
			'format' => self::FORMAT,
			'query'  => $respect,
			'exact'  => array(),
			'regex'  => array(),
		);
		if ( Repository::table_exists() ) {
			$rows = $wpdb->get_results( 'SELECT id, source, is_regex FROM ' . Repository::table() . ' WHERE enabled = 1 ORDER BY id ASC', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			foreach ( (array) $rows as $row ) {
				$id = (int) $row['id'];
				if ( (int) $row['is_regex'] ) {
					$index['regex'][ $id ] = (string) $row['source'];
					continue;
				}
				list( $path, $query ) = Rules::split( (string) $row['source'] );
				$fingerprint          = Rules::fingerprint( Rules::key( $path, $respect ? $query : '' ) );
				if ( ! isset( $index['exact'][ $fingerprint ] ) ) {
					$index['exact'][ $fingerprint ] = $id; // The oldest rule wins.
				}
			}
		}
		$max      = (int) apply_filters( 'geode/redirects/index_autoload_max', self::AUTOLOAD_MAX );
		$autoload = ( count( $index['exact'] ) + count( $index['regex'] ) ) <= $max;
		update_option( self::OPTION, $index, $autoload );
		self::$cache = $index;
		return $index;
	}

	public static function flush(): void {
		self::$cache = null;
	}
}
