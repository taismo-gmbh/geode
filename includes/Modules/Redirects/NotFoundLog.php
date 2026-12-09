<?php
/**
 * 404 log: one row per path (case- and trailing-slash-tolerant), with hit count, first and last
 * visit and the last referrer (scheme, host and path only). No IP addresses, no user agents.
 * Asset requests (images, scripts, fonts ...) and hidden files (/.env, /.git/ ...) are skipped. The query
 * string is dropped except WordPress' content variables: a 404 on "/?p=12" is about post 12, not the home
 * page. A daily cron removes rows older than 90 days and trims the table to the configured maximum.
 *
 * @package Geode
 */

namespace Geode\Modules\Redirects;

use Geode\Core\Settings;

defined( 'ABSPATH' ) || exit;

final class NotFoundLog {

	const CRON         = 'geode_redirects_cleanup';
	const MAX_AGE_DAYS = 90;
	const DEFAULT_MAX  = 1000;

	/** File extensions that are not pages: assets and typical probes. */
	const SKIP_EXTENSIONS = array(
		'css', 'js', 'mjs', 'map', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'avif', 'svg', 'ico', 'bmp', 'tif', 'tiff',
		'woff', 'woff2', 'ttf', 'otf', 'eot', 'mp3', 'mp4', 'm4a', 'm4v', 'webm', 'ogg', 'wav', 'mov',
		'env', 'ini', 'log', 'sql', 'bak', 'git', 'swp', 'ds_store',
	);

	/**
	 * Query variables that address content in WordPress. They stay in the logged path; all other
	 * parameters are dropped (tracking parameters, search terms and form data can carry personal data).
	 */
	const CONTENT_VARS = array(
		'p', 'page_id', 'attachment_id', 'cat', 'tag', 'tag_id', 'category_name', 'author', 'author_name',
		'name', 'pagename', 'post_type', 'm', 'year', 'monthnum', 'day', 'w', 'paged', 'page', 'cpage',
	);

	/** Runs late on template_redirect (after WordPress' own redirect guesses). */
	public static function maybe_log(): void {
		if ( ! is_404() || Matcher::handled() || ! Settings::get( 'redirects', 'log_404', true ) ) {
			return;
		}
		list( $path, $query ) = Matcher::request();
		if ( self::skip( $path ) ) {
			return;
		}
		$kept = self::content_query( $query );
		self::log( '' !== $kept ? $path . '?' . $kept : $path, self::referrer() );
	}

	/** The WordPress content variables of a query string ("p=12&utm_source=x" -> "p=12"), sorted. */
	public static function content_query( string $query ): string {
		$kept = array();
		foreach ( explode( '&', $query ) as $pair ) {
			$parts = explode( '=', $pair, 2 );
			$key   = strtolower( rawurldecode( $parts[0] ) );
			$value = isset( $parts[1] ) ? rawurldecode( str_replace( '+', ' ', $parts[1] ) ) : '';
			if ( isset( $kept[ $key ] ) || ! in_array( $key, self::CONTENT_VARS, true ) || ! preg_match( '#^[\p{L}\p{N}_.,/-]{1,100}$#u', $value ) ) {
				continue;
			}
			$kept[ $key ] = $key . '=' . rawurlencode( $value );
		}
		ksort( $kept );
		return implode( '&', $kept );
	}

	public static function skip( string $path ): bool {
		$lower = Rules::lower( rawurldecode( $path ) );
		$skip  = 0 === strpos( $lower, '/wp-content/' ) || 0 === strpos( $lower, '/wp-includes/' ) || false !== strpos( $lower, '/.' );
		if ( ! $skip ) {
			$extension = strtolower( (string) pathinfo( rtrim( $lower, '/' ), PATHINFO_EXTENSION ) );
			$skip      = '' !== $extension && in_array( $extension, self::SKIP_EXTENSIONS, true );
		}
		/**
		 * Filters whether a 404 path is logged.
		 *
		 * @param bool   $log  True to log.
		 * @param string $path Requested path, relative to the site.
		 */
		return ! apply_filters( 'geode/redirects/log_404', ! $skip, $path );
	}

	public static function max_rows(): int {
		return max( 100, min( 100000, (int) Settings::get( 'redirects', 'log_404_max', self::DEFAULT_MAX ) ) );
	}

	/** One UPDATE for known paths; COUNT + INSERT only for new paths. */
	public static function log( string $path, string $referrer ): void {
		global $wpdb;
		$table = Repository::log_table();
		$hash  = self::hash( $path );
		$now   = current_time( 'mysql', true );

		$updated = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'UPDATE ' . $table . " SET hits = hits + 1, last_seen = %s, last_referrer = IF( %s = '', last_referrer, %s ) WHERE path_hash = %s", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				$now,
				$referrer,
				$referrer,
				$hash
			)
		);
		if ( $updated ) {
			return;
		}
		if ( (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . $table ) >= self::max_rows() ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			return;
		}
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'INSERT IGNORE INTO ' . $table . ' (path, path_hash, hits, first_seen, last_seen, last_referrer) VALUES (%s, %s, 1, %s, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				self::display_path( $path ),
				$hash,
				$now,
				$now,
				$referrer
			)
		);
	}

	/** @param string $path Path, optionally with the content query ("/?p=12"). */
	public static function hash( string $path ): string {
		list( $only, $query ) = Rules::split( $path );
		return md5( Rules::key( $only, $query ) );
	}

	/** Readable path for storage: decoded if valid UTF-8, control characters removed, max. 2000 characters. */
	private static function display_path( string $path ): string {
		$decoded = rawurldecode( $path );
		if ( function_exists( 'mb_check_encoding' ) && ! mb_check_encoding( $decoded, 'UTF-8' ) ) {
			$decoded = $path;
		}
		$decoded = '/' . ltrim( Rules::strip_controls( $decoded ), '/' );
		return Rules::truncate( $decoded, Rules::MAX_LENGTH );
	}

	/** Referrer without query string and fragment (they can carry personal data). */
	private static function referrer(): string {
		if ( empty( $_SERVER['HTTP_REFERER'] ) ) {
			return '';
		}
		$url   = esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ), array( 'http', 'https' ) );
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return '';
		}
		$clean = ( $parts['scheme'] ?? 'https' ) . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' ) . ( $parts['path'] ?? '/' );
		return Rules::truncate( $clean, Rules::MAX_LENGTH );
	}

	/**
	 * @param array $args search, orderby (hits|last_seen|path), per_page, page
	 * @return array{total:int,pages:int,items:array}
	 */
	public static function query( array $args ): array {
		global $wpdb;
		$table = Repository::log_table();
		if ( ! Repository::table_exists( $table ) ) {
			return array( 'total' => 0, 'pages' => 0, 'items' => array() );
		}
		$where  = '1=1';
		$params = array();
		if ( isset( $args['search'] ) && '' !== (string) $args['search'] ) {
			$where    = 'path LIKE %s';
			$params[] = '%' . $wpdb->esc_like( (string) $args['search'] ) . '%';
		}
		$orders   = array(
			'hits'      => 'hits DESC, last_seen DESC',
			'last_seen' => 'last_seen DESC',
			'path'      => 'path ASC',
		);
		$order    = isset( $args['orderby'] ) && is_string( $args['orderby'] ) && isset( $orders[ $args['orderby'] ] ) ? $orders[ $args['orderby'] ] : $orders['hits'];
		$per_page = max( 1, min( 200, (int) ( $args['per_page'] ?? 50 ) ) );
		$page     = max( 1, (int) ( $args['page'] ?? 1 ) );

		$count_sql = 'SELECT COUNT(*) FROM ' . $table . ' WHERE ' . $where;
		$total     = (int) ( $params ? $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) ) : $wpdb->get_var( $count_sql ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$rows      = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( 'SELECT * FROM ' . $table . ' WHERE ' . $where . ' ORDER BY ' . $order . ' LIMIT %d OFFSET %d', array_merge( $params, array( $per_page, ( $page - 1 ) * $per_page ) ) ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			ARRAY_A
		);
		$items = array();
		foreach ( (array) $rows as $row ) {
			$items[] = array(
				'id'            => (int) $row['id'],
				'path'          => (string) $row['path'],
				'hits'          => (int) $row['hits'],
				'first_seen'    => (string) $row['first_seen'],
				'last_seen'     => (string) $row['last_seen'],
				'last_referrer' => (string) $row['last_referrer'],
			);
		}
		return array(
			'total' => $total,
			'pages' => (int) ceil( $total / $per_page ),
			'items' => $items,
		);
	}

	public static function delete( int $id ): void {
		global $wpdb;
		$wpdb->delete( Repository::log_table(), array( 'id' => $id ), array( '%d' ) );
	}

	/** Remove the log entry of a path once a redirect for it exists. */
	public static function forget( string $path ): void {
		global $wpdb;
		$wpdb->delete( Repository::log_table(), array( 'path_hash' => self::hash( $path ) ), array( '%s' ) );
	}

	public static function clear(): void {
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Repository::log_table() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON );
		}
	}

	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::CRON );
	}

	/** Daily: drop rows not seen for 90 days, then keep only the newest max_rows() rows. */
	public static function cleanup(): void {
		global $wpdb;
		$table = Repository::log_table();
		if ( ! Repository::table_exists( $table ) ) {
			return;
		}
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - self::MAX_AGE_DAYS * DAY_IN_SECONDS );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . $table . ' WHERE last_seen < %s', $cutoff ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$edge = $wpdb->get_var( $wpdb->prepare( 'SELECT last_seen FROM ' . $table . ' ORDER BY last_seen DESC LIMIT 1 OFFSET %d', self::max_rows() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( $edge ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . $table . ' WHERE last_seen <= %s', $edge ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
	}
}
