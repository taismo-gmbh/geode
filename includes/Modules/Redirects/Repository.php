<?php
/**
 * Database access for redirect rules: tables, reads and the logged write path.
 * Every write is recorded in the GEODE change log (object type "redirect") and can be reverted.
 * Callers rebuild the lookup index (Index::rebuild()) once after their writes.
 *
 * @package Geode
 */

namespace Geode\Modules\Redirects;

use Geode\Core\Changelog;

defined( 'ABSPATH' ) || exit;

final class Repository {

	const DB_VERSION        = '1';
	const DB_VERSION_OPTION = 'geode_redirects_db_version';
	const TABLE             = 'geode_redirects';
	const LOG_TABLE         = 'geode_404';

	/** @var array<string,bool> */
	private static $tables = array();

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . self::TABLE;
	}

	public static function log_table(): string {
		global $wpdb;
		return $wpdb->prefix . self::LOG_TABLE;
	}

	/** Create or update the tables when the stored version differs (option is autoloaded: no query). */
	public static function maybe_install(): void {
		if ( get_option( self::DB_VERSION_OPTION ) !== self::DB_VERSION ) {
			self::install();
		}
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		$table   = self::table();
		$log     = self::log_table();

		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				source varchar(2000) NOT NULL DEFAULT '',
				source_hash char(32) NOT NULL DEFAULT '',
				target varchar(2000) NOT NULL DEFAULT '',
				target_hash char(32) NOT NULL DEFAULT '',
				status smallint(5) unsigned NOT NULL DEFAULT 301,
				is_regex tinyint(1) unsigned NOT NULL DEFAULT 0,
				enabled tinyint(1) unsigned NOT NULL DEFAULT 1,
				hits bigint(20) unsigned NOT NULL DEFAULT 0,
				last_hit datetime NULL DEFAULT NULL,
				note varchar(255) NOT NULL DEFAULT '',
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY source_hash (source_hash),
				KEY target_hash (target_hash),
				KEY enabled (enabled)
			) {$charset};"
		);
		dbDelta(
			"CREATE TABLE {$log} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				path varchar(2000) NOT NULL DEFAULT '',
				path_hash char(32) NOT NULL DEFAULT '',
				hits bigint(20) unsigned NOT NULL DEFAULT 0,
				first_seen datetime NOT NULL,
				last_seen datetime NOT NULL,
				last_referrer varchar(2000) NOT NULL DEFAULT '',
				PRIMARY KEY  (id),
				UNIQUE KEY path_hash (path_hash),
				KEY last_seen (last_seen),
				KEY hits (hits)
			) {$charset};"
		);

		// Autoloaded on purpose: maybe_install() runs on every request and must not cause a query.
		update_option( self::DB_VERSION_OPTION, self::DB_VERSION, true );
		self::$tables = array();
		Index::rebuild();
		NotFoundLog::schedule();
	}

	public static function table_exists( string $table = '' ): bool {
		global $wpdb;
		$table = '' === $table ? self::table() : $table;
		if ( ! isset( self::$tables[ $table ] ) ) {
			self::$tables[ $table ] = $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		}
		return self::$tables[ $table ];
	}

	/** Typed row as used everywhere (hash columns are derived and left out). */
	public static function hydrate( array $row ): array {
		return array(
			'id'         => (int) $row['id'],
			'source'     => (string) $row['source'],
			'target'     => (string) $row['target'],
			'status'     => (int) $row['status'],
			'is_regex'   => (bool) (int) $row['is_regex'],
			'enabled'    => (bool) (int) $row['enabled'],
			'hits'       => (int) $row['hits'],
			'last_hit'   => empty( $row['last_hit'] ) ? null : (string) $row['last_hit'],
			'note'       => (string) $row['note'],
			'created_at' => (string) $row['created_at'],
			'updated_at' => (string) $row['updated_at'],
		);
	}

	public static function get( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return $row ? self::hydrate( $row ) : null;
	}

	public static function find_by_hash( string $hash ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE source_hash = %s', $hash ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return $row ? self::hydrate( $row ) : null;
	}

	/** All rules, oldest first (admin and abilities only, never on the frontend). */
	public static function all(): array {
		global $wpdb;
		if ( ! self::table_exists() ) {
			return array();
		}
		$rows = $wpdb->get_results( 'SELECT * FROM ' . self::table() . ' ORDER BY id ASC', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return array_map( array( __CLASS__, 'hydrate' ), $rows ? $rows : array() );
	}

	/**
	 * Paged list for the admin table and the list ability.
	 *
	 * @param array $args search, status, regex (bool|null), enabled (bool|null), orderby, per_page, page
	 * @return array{total:int,pages:int,items:array}
	 */
	public static function query( array $args ): array {
		global $wpdb;
		if ( ! self::table_exists() ) {
			return array( 'total' => 0, 'pages' => 0, 'items' => array() );
		}
		$where  = array( '1=1' );
		$params = array();
		if ( isset( $args['search'] ) && '' !== (string) $args['search'] ) {
			$like     = '%' . $wpdb->esc_like( (string) $args['search'] ) . '%';
			$where[]  = '( source LIKE %s OR target LIKE %s OR note LIKE %s )';
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}
		if ( ! empty( $args['status'] ) ) {
			$where[]  = 'status = %d';
			$params[] = (int) $args['status'];
		}
		if ( isset( $args['regex'] ) && null !== $args['regex'] ) {
			$where[]  = 'is_regex = %d';
			$params[] = $args['regex'] ? 1 : 0;
		}
		if ( isset( $args['enabled'] ) && null !== $args['enabled'] ) {
			$where[]  = 'enabled = %d';
			$params[] = $args['enabled'] ? 1 : 0;
		}
		$orders   = array(
			'id'       => 'id DESC',
			'hits'     => 'hits DESC, id DESC',
			'last_hit' => 'last_hit DESC, id DESC',
			'source'   => 'source ASC, id ASC',
		);
		$order    = isset( $args['orderby'] ) && is_string( $args['orderby'] ) ? $args['orderby'] : 'id';
		$orderby  = isset( $orders[ $order ] ) ? $orders[ $order ] : $orders['id'];
		$per_page = max( 1, min( 200, (int) ( $args['per_page'] ?? 50 ) ) );
		$page     = max( 1, (int) ( $args['page'] ?? 1 ) );
		$sql_from = ' FROM ' . self::table() . ' WHERE ' . implode( ' AND ', $where );

		$count_sql = 'SELECT COUNT(*)' . $sql_from;
		$total     = (int) ( $params ? $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) ) : $wpdb->get_var( $count_sql ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		$list_params = array_merge( $params, array( $per_page, ( $page - 1 ) * $per_page ) );
		$rows        = $wpdb->get_results( $wpdb->prepare( 'SELECT *' . $sql_from . ' ORDER BY ' . $orderby . ' LIMIT %d OFFSET %d', $list_params ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		return array(
			'total' => $total,
			'pages' => (int) ceil( $total / $per_page ),
			'items' => array_map( array( __CLASS__, 'hydrate' ), $rows ? $rows : array() ),
		);
	}

	public static function count(): int {
		global $wpdb;
		return self::table_exists() ? (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::table() ) : 0; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Insert a rule and log it. Keys: source, target, status, is_regex, enabled, note;
	 * optional id, hits, last_hit, created_at (used when a deleted rule is restored).
	 *
	 * @return int New rule id, 0 on failure.
	 */
	public static function insert( array $row, string $source ): int {
		global $wpdb;
		$now                  = current_time( 'mysql', true );
		list( $data, $types ) = self::db_data( $row );
		$data['created_at']   = ! empty( $row['created_at'] ) ? (string) $row['created_at'] : $now;
		$data['updated_at']   = $now;
		$types[]              = '%s';
		$types[]              = '%s';
		if ( ! empty( $row['id'] ) && (int) $row['id'] > 0 ) {
			$data['id'] = (int) $row['id'];
			$types[]    = '%d';
		}
		if ( ! empty( $row['hits'] ) ) {
			$data['hits'] = (int) $row['hits'];
			$types[]      = '%d';
		}
		if ( ! empty( $row['last_hit'] ) ) {
			$data['last_hit'] = (string) $row['last_hit'];
			$types[]          = '%s';
		}
		if ( ! $wpdb->insert( self::table(), $data, $types ) ) {
			return 0;
		}
		$id = (int) $wpdb->insert_id;
		Changelog::record( 'redirect', $id, 'redirect', null, self::get( $id ), $source );
		return $id;
	}

	/**
	 * Change fields of a rule (source, target, status, is_regex, enabled, note) and log it.
	 * Hit counters are never changed here.
	 *
	 * @return bool True if the row changed.
	 */
	public static function update( int $id, array $changes, string $source ): bool {
		global $wpdb;
		$before = self::get( $id );
		if ( ! $before ) {
			return false;
		}
		$merged = array_merge( $before, array_intersect_key( $changes, array_flip( array( 'source', 'target', 'status', 'is_regex', 'enabled', 'note' ) ) ) );
		if ( self::same( $before, $merged ) ) {
			return false;
		}
		list( $data, $types ) = self::db_data( $merged );
		$data['updated_at']   = current_time( 'mysql', true );
		$types[]              = '%s';
		if ( false === $wpdb->update( self::table(), $data, array( 'id' => $id ), $types, array( '%d' ) ) ) {
			return false;
		}
		Changelog::record( 'redirect', $id, 'redirect', $before, self::get( $id ), $source );
		return true;
	}

	/**
	 * Delete a rule and log it.
	 *
	 * @return int Change log id (0 if nothing was deleted).
	 */
	public static function delete( int $id, string $source ): int {
		global $wpdb;
		$before = self::get( $id );
		if ( ! $before ) {
			return 0;
		}
		if ( ! $wpdb->delete( self::table(), array( 'id' => $id ), array( '%d' ) ) ) {
			return 0;
		}
		return Changelog::record( 'redirect', $id, 'redirect', $before, null, $source );
	}

	/** One atomic UPDATE per hit; no change log entry, updated_at stays. */
	public static function count_hit( int $id ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . ' SET hits = hits + 1, last_hit = %s WHERE id = %d', current_time( 'mysql', true ), $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/** True if two rows have the same rule (ignores counters and dates). */
	public static function same( array $a, array $b ): bool {
		foreach ( array( 'source', 'target', 'note' ) as $key ) {
			if ( (string) ( $a[ $key ] ?? '' ) !== (string) ( $b[ $key ] ?? '' ) ) {
				return false;
			}
		}
		return (int) ( $a['status'] ?? 0 ) === (int) ( $b['status'] ?? 0 )
			&& ! empty( $a['is_regex'] ) === ! empty( $b['is_regex'] )
			&& ( ! isset( $a['enabled'] ) || $a['enabled'] ) === ( ! isset( $b['enabled'] ) || $b['enabled'] );
	}

	/**
	 * Undo handler for the change log (filter geode/changelog/revert/redirect).
	 * Before = null: the rule was created, so it is deleted. Otherwise the old row is restored.
	 *
	 * @param mixed  $result Result of an earlier handler (null if unhandled).
	 * @param array  $entry  Change log entry.
	 * @param string $source Source of the revert.
	 * @return true|\WP_Error|mixed
	 */
	public static function revert( $result, $entry, $source ) {
		if ( null !== $result || ! is_array( $entry ) ) {
			return $result;
		}
		$id      = (int) $entry['object_id'];
		$before  = $entry['value_before'];
		$current = self::get( $id );

		if ( ! is_array( $before ) ) {
			if ( $current ) {
				self::delete( $id, (string) $source );
				Index::rebuild();
			}
			return true;
		}

		$is_regex = ! empty( $before['is_regex'] );
		$conflict = self::find_by_hash( Rules::source_hash( (string) ( $before['source'] ?? '' ), $is_regex ) );
		if ( $conflict && $conflict['id'] !== $id ) {
			return new \WP_Error(
				'geode_redirect_conflict',
				/* translators: %d: redirect id */
				sprintf( __( 'Another redirect (#%d) now uses this source. Change or delete it first.', 'geode' ), $conflict['id'] )
			);
		}
		if ( $current ) {
			self::update( $id, $before, (string) $source );
		} elseif ( ! self::insert( array( 'id' => $id ) + $before, (string) $source ) ) {
			return new \WP_Error( 'geode_redirect_restore_failed', __( 'The redirect could not be restored.', 'geode' ) );
		}
		Index::rebuild();
		return true;
	}

	/** @return array{0:array,1:array} column data and formats */
	private static function db_data( array $row ): array {
		$is_regex = ! empty( $row['is_regex'] );
		$source   = (string) ( $row['source'] ?? '' );
		$target   = (string) ( $row['target'] ?? '' );
		$data     = array(
			'source'      => $source,
			'source_hash' => Rules::source_hash( $source, $is_regex ),
			'target'      => $target,
			'target_hash' => Rules::target_hash( $target, $is_regex ),
			'status'      => (int) ( $row['status'] ?? 301 ),
			'is_regex'    => $is_regex ? 1 : 0,
			'enabled'     => ( ! isset( $row['enabled'] ) || $row['enabled'] ) ? 1 : 0,
			'note'        => Rules::truncate( (string) ( $row['note'] ?? '' ), 255 ),
		);
		return array( $data, array( '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%s' ) );
	}
}
