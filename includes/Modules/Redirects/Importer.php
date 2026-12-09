<?php
/**
 * Import sources (CSV, plugin "Redirection", Yoast SEO Premium) and CSV export.
 * Every source returns plain items for the Planner, so imports get the same checks and the same
 * preview as everything else.
 *
 * Formats, verified against the plugins' source code (October 2026):
 * - Redirection: table {prefix}redirection_items (url, regex, status enabled|disabled, action_type
 *   url|error|nothing|random|pass, action_code, action_data, match_type, title) and
 *   {prefix}redirection_groups (status). For match_type "url", action_data is the target URL as
 *   plain text (older rows: serialized or JSON array with key "url"). Regex patterns are stored
 *   URL-encoded and decoded before use (Red_Regex).
 * - Yoast SEO Premium: option wpseo-premium-redirects-base, a list of
 *   array( origin, url, type, format plain|regex ); fallback options
 *   wpseo-premium-redirects-export-plain / -export-regex (origin => array( url, type )).
 *   Plain origins and relative targets are stored without leading/trailing slashes.
 *
 * @package Geode
 */

namespace Geode\Modules\Redirects;

defined( 'ABSPATH' ) || exit;

final class Importer {

	const MAX_ROWS    = 5000;
	const YOAST_BASE  = 'wpseo-premium-redirects-base';
	const YOAST_PLAIN = 'wpseo-premium-redirects-export-plain';
	const YOAST_REGEX = 'wpseo-premium-redirects-export-regex';

	/** @return array<string,string> source id => label */
	public static function sources(): array {
		return array(
			'csv'         => __( 'CSV file', 'geode' ),
			'redirection' => __( 'Plugin "Redirection"', 'geode' ),
			'yoast'       => __( 'Yoast SEO Premium', 'geode' ),
		);
	}

	/**
	 * Read a CSV file: source,target,status,regex. Header row optional, comma or semicolon.
	 *
	 * @return array|\WP_Error array( 'items' => array, 'skipped' => string[] )
	 */
	public static function from_csv( string $file ) {
		$handle = fopen( $file, 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $handle ) {
			return new \WP_Error( 'geode_import_file', __( 'The file could not be read.', 'geode' ) );
		}
		$first = fgets( $handle );
		if ( false === $first ) {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return new \WP_Error( 'geode_import_empty', __( 'The file is empty.', 'geode' ) );
		}
		$delimiter = substr_count( $first, ';' ) > substr_count( $first, ',' ) ? ';' : ',';
		rewind( $handle );

		$items   = array();
		$skipped = array();
		$line    = 0;
		while ( false !== ( $cells = fgetcsv( $handle, 0, $delimiter, '"', '' ) ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition
			++$line;
			if ( ! is_array( $cells ) || array( null ) === $cells ) {
				continue;
			}
			$cells = array_map( 'trim', array_map( 'strval', $cells ) );
			if ( 1 === $line ) {
				$cells[0] = (string) preg_replace( '/^\xEF\xBB\xBF/', '', $cells[0] );
				if ( 'source' === strtolower( $cells[0] ) ) {
					continue;
				}
			}
			if ( '' === $cells[0] ) {
				continue;
			}
			if ( count( $items ) >= self::MAX_ROWS ) {
				/* translators: %d: maximum number of rows */
				$skipped[] = sprintf( __( 'Only the first %d rows were read.', 'geode' ), self::MAX_ROWS );
				break;
			}
			$items[] = array(
				'source' => $cells[0],
				'target' => $cells[1] ?? '',
				'status' => isset( $cells[2] ) && '' !== $cells[2] ? (int) $cells[2] : 301,
				'regex'  => Rules::truthy( $cells[3] ?? '' ),
			);
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return array(
			'items'   => $items,
			'skipped' => $skipped,
		);
	}

	public static function redirection_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'redirection_items';
	}

	public static function redirection_available(): bool {
		return Repository::table_exists( self::redirection_table() );
	}

	/** @return array array( 'items' => array, 'skipped' => string[] ) */
	public static function from_redirection(): array {
		global $wpdb;
		$items_table  = self::redirection_table();
		$groups_table = $wpdb->prefix . 'redirection_groups';
		if ( ! self::redirection_available() ) {
			return array( 'items' => array(), 'skipped' => array() );
		}
		if ( Repository::table_exists( $groups_table ) ) {
			$sql = "SELECT i.*, g.status AS group_status FROM {$items_table} i LEFT JOIN {$groups_table} g ON g.id = i.group_id ORDER BY i.position ASC, i.id ASC LIMIT %d";
		} else {
			$sql = "SELECT i.*, '' AS group_status FROM {$items_table} i ORDER BY i.position ASC, i.id ASC LIMIT %d";
		}
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, self::MAX_ROWS + 1 ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		$items   = array();
		$skipped = array();
		foreach ( (array) $rows as $row ) {
			if ( count( $items ) >= self::MAX_ROWS ) {
				/* translators: %d: maximum number of rows */
				$skipped[] = sprintf( __( 'Only the first %d redirects were read.', 'geode' ), self::MAX_ROWS );
				break;
			}
			$source = (string) $row['url'];
			if ( 'url' !== (string) $row['match_type'] ) {
				/* translators: 1: source, 2: match type */
				$skipped[] = sprintf( __( '%1$s: condition "%2$s" is not supported (only "URL only").', 'geode' ), $source, (string) $row['match_type'] );
				continue;
			}
			$type = (string) $row['action_type'];
			$code = (int) $row['action_code'];
			if ( 'url' === $type ) {
				$status = in_array( $code, array( 301, 302, 307, 308 ), true ) ? $code : 301;
				$target = self::redirection_target( (string) $row['action_data'] );
			} elseif ( 'error' === $type && in_array( $code, Rules::WITHOUT_TARGET, true ) ) {
				$status = $code;
				$target = '';
			} else {
				/* translators: 1: source, 2: action, 3: status code */
				$skipped[] = sprintf( __( '%1$s: action "%2$s" (%3$d) is not supported.', 'geode' ), $source, $type, $code );
				continue;
			}
			$is_regex = (bool) (int) $row['regex'];
			$title    = isset( $row['title'] ) ? trim( (string) $row['title'] ) : '';
			$items[]  = array(
				'source'  => $is_regex ? rawurldecode( $source ) : $source,
				'target'  => $target,
				'status'  => $status,
				'regex'   => $is_regex,
				'enabled' => 'enabled' === (string) $row['status'] && 'disabled' !== (string) $row['group_status'],
				'note'    => '' !== $title ? 'Redirection: ' . $title : 'Redirection',
			);
		}
		return array(
			'items'   => $items,
			'skipped' => $skipped,
		);
	}

	/** action_data of a "URL only" rule: plain URL, or serialized/JSON array with key "url". */
	private static function redirection_target( string $data ): string {
		$data = trim( $data );
		if ( is_serialized( $data ) ) {
			$value = @unserialize( $data, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize,WordPress.PHP.NoSilencedErrors.Discouraged
			return is_array( $value ) && isset( $value['url'] ) ? (string) $value['url'] : '';
		}
		if ( '' !== $data && '{' === $data[0] ) {
			$value = json_decode( $data, true );
			return is_array( $value ) && isset( $value['url'] ) ? (string) $value['url'] : '';
		}
		return $data;
	}

	public static function yoast_available(): bool {
		foreach ( array( self::YOAST_BASE, self::YOAST_PLAIN, self::YOAST_REGEX ) as $option ) {
			$value = get_option( $option );
			if ( is_array( $value ) && $value ) {
				return true;
			}
		}
		return false;
	}

	/** @return array array( 'items' => array, 'skipped' => string[] ) */
	public static function from_yoast(): array {
		$rows = array();
		$base = get_option( self::YOAST_BASE );
		if ( is_array( $base ) && $base ) {
			foreach ( $base as $redirect ) {
				if ( is_array( $redirect ) && isset( $redirect['origin'] ) ) {
					$rows[] = array(
						(string) $redirect['origin'],
						(string) ( $redirect['url'] ?? '' ),
						(int) ( $redirect['type'] ?? 301 ),
						(string) ( $redirect['format'] ?? 'plain' ),
					);
				}
			}
		} else {
			foreach ( array( 'plain' => self::YOAST_PLAIN, 'regex' => self::YOAST_REGEX ) as $format => $option ) {
				$list = get_option( $option );
				if ( ! is_array( $list ) ) {
					continue;
				}
				foreach ( $list as $origin => $redirect ) {
					if ( is_array( $redirect ) ) {
						$rows[] = array( (string) $origin, (string) ( $redirect['url'] ?? '' ), (int) ( $redirect['type'] ?? 301 ), $format );
					}
				}
			}
		}

		$items   = array();
		$skipped = array();
		foreach ( $rows as $row ) {
			list( $origin, $url, $type, $format ) = $row;
			if ( count( $items ) >= self::MAX_ROWS ) {
				/* translators: %d: maximum number of rows */
				$skipped[] = sprintf( __( 'Only the first %d redirects were read.', 'geode' ), self::MAX_ROWS );
				break;
			}
			if ( ! in_array( $type, Rules::STATUSES, true ) ) {
				/* translators: 1: source, 2: status code */
				$skipped[] = sprintf( __( '%1$s: status %2$d is not supported.', 'geode' ), $origin, $type );
				continue;
			}
			$is_regex = 'regex' === $format;
			$items[]  = array(
				'source' => $is_regex || preg_match( '#^https?://#i', $origin ) ? $origin : '/' . ltrim( $origin, '/' ),
				'target' => Rules::needs_target( $type ) ? self::yoast_target( $url ) : '',
				'status' => $type,
				'regex'  => $is_regex,
				'note'   => 'Yoast',
			);
		}
		return array(
			'items'   => $items,
			'skipped' => $skipped,
		);
	}

	/**
	 * Yoast keeps relative targets without slashes ("new-page") and adds the trailing slash of the
	 * permalink structure when redirecting. Do the same once, so no extra canonical hop follows.
	 */
	private static function yoast_target( string $url ): string {
		$url = trim( $url );
		if ( '' === $url || preg_match( '#^[a-z][a-z0-9+.\-]*:#i', $url ) ) {
			return $url;
		}
		$url = '/' . ltrim( $url, '/' );
		$last = (string) substr( $url, (int) strrpos( $url, '/' ) );
		if ( false === strpos( $url, '?' ) && false === strpos( $url, '#' ) && false === strpos( $url, '$' ) && false === strpos( $last, '.' ) ) {
			$url = user_trailingslashit( $url );
		}
		return $url;
	}

	/** Send all enabled rules as CSV (source,target,status,regex). */
	public static function export_csv(): void {
		$rows = Repository::all();
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="geode-redirects-' . gmdate( 'Y-m-d' ) . '.csv"' );
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $out ) {
			return;
		}
		fputcsv( $out, array( 'source', 'target', 'status', 'regex' ), ',', '"', '' );
		foreach ( $rows as $rule ) {
			if ( ! $rule['enabled'] ) {
				continue;
			}
			fputcsv( $out, array( $rule['source'], $rule['target'], $rule['status'], $rule['is_regex'] ? 1 : 0 ), ',', '"', '' );
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	}
}
