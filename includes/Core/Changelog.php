<?php
/**
 * Change log with undo. Who changed what, when, from where (UI, AI ability, import), before and after.
 *
 * @package Geode
 */

namespace Geode\Core;

defined( 'ABSPATH' ) || exit;

final class Changelog {

	const TABLE = 'geode_changelog';

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . self::TABLE;
	}

	public static function record( string $object_type, int $object_id, string $field, $before, $after, string $source = 'ui' ): int {
		global $wpdb;
		$ok = $wpdb->insert(
			self::table(),
			array(
				'created_at'   => current_time( 'mysql', true ),
				'user_id'      => get_current_user_id(),
				'source'       => substr( $source, 0, 20 ),
				'object_type'  => substr( $object_type, 0, 20 ),
				'object_id'    => $object_id,
				'field'        => substr( $field, 0, 191 ),
				'value_before' => wp_json_encode( $before ),
				'value_after'  => wp_json_encode( $after ),
			),
			array( '%s', '%d', '%s', '%s', '%d', '%s', '%s', '%s' )
		);
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * @param array $args object_type, object_id, field, limit (max 200), offset
	 * @return array<int,array<string,mixed>>
	 */
	public static function query( array $args = array() ): array {
		global $wpdb;
		$where  = array( '1=1' );
		$params = array();
		if ( ! empty( $args['object_type'] ) ) {
			$where[]  = 'object_type = %s';
			$params[] = (string) $args['object_type'];
		}
		if ( isset( $args['object_id'] ) && '' !== $args['object_id'] ) {
			$where[]  = 'object_id = %d';
			$params[] = (int) $args['object_id'];
		}
		if ( ! empty( $args['field'] ) ) {
			$where[]  = 'field = %s';
			$params[] = (string) $args['field'];
		}
		$limit    = max( 1, min( 200, (int) ( $args['limit'] ?? 50 ) ) );
		$offset   = max( 0, (int) ( $args['offset'] ?? 0 ) );
		$params[] = $limit;
		$params[] = $offset;

		$sql  = 'SELECT * FROM ' . self::table() . ' WHERE ' . implode( ' AND ', $where ) . ' ORDER BY id DESC LIMIT %d OFFSET %d';
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return array_map( array( __CLASS__, 'hydrate' ), $rows ?: array() );
	}

	public static function get( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return $row ? self::hydrate( $row ) : null;
	}

	/**
	 * Restore the "before" value of a change. The restore itself is logged as a new change.
	 *
	 * @return true|\WP_Error
	 */
	public static function revert( int $id, string $source = 'revert' ) {
		global $wpdb;
		$entry = self::get( $id );
		if ( ! $entry ) {
			return new \WP_Error( 'geode_change_not_found', __( 'Change not found.', 'geode' ) );
		}
		if ( ! self::can_revert( $entry ) ) {
			return new \WP_Error( 'geode_change_forbidden', __( 'You are not allowed to revert this change.', 'geode' ), array( 'status' => 403 ) );
		}
		if ( ! empty( $entry['reverted_at'] ) ) {
			return new \WP_Error( 'geode_change_already_reverted', __( 'This change has already been reverted.', 'geode' ) );
		}
		$before = $entry['value_before'];
		switch ( $entry['object_type'] ) {
			case 'post':
				Store::set_post_meta( (int) $entry['object_id'], $entry['field'], $before, $source );
				break;
			case 'term':
				Store::set_term_meta( (int) $entry['object_id'], $entry['field'], $before, $source );
				break;
			case 'setting':
				$parts = explode( '.', $entry['field'], 2 );
				if ( 2 !== count( $parts ) ) {
					return new \WP_Error( 'geode_change_invalid', __( 'Invalid setting key.', 'geode' ) );
				}
				Store::set_setting( $parts[0], $parts[1], $before, $source );
				break;
			default:
				/**
				 * Modules with their own storage (e.g. redirects) revert their entries here.
				 * Return true or WP_Error. Leave null if not handled.
				 */
				$result = apply_filters( 'geode/changelog/revert/' . $entry['object_type'], null, $entry, $source );
				if ( null === $result ) {
					return new \WP_Error( 'geode_change_not_revertable', __( 'This change cannot be reverted automatically.', 'geode' ) );
				}
				if ( is_wp_error( $result ) ) {
					return $result;
				}
		}
		$wpdb->update( self::table(), array( 'reverted_at' => current_time( 'mysql', true ) ), array( 'id' => $id ), array( '%s' ), array( '%d' ) );
		return true;
	}

	/**
	 * Undo needs the same right as the original change: settings need geode_manage (raw fields also
	 * unfiltered_html), posts the SEO right for that post, terms edit_term, own storage (redirects) geode_manage.
	 */
	public static function can_revert( array $entry ): bool {
		$id = (int) $entry['object_id'];
		switch ( $entry['object_type'] ) {
			case 'post':
				return current_user_can( PostFields::EDIT_CAP, $id );
			case 'term':
				return current_user_can( Installer::CAP_EDIT ) && current_user_can( 'edit_term', $id );
			case 'setting':
				if ( ! current_user_can( Installer::CAP_MANAGE ) ) {
					return false;
				}
				$parts = explode( '.', (string) $entry['field'], 2 );
				$field = 2 === count( $parts ) ? Settings::field( $parts[0], $parts[1] ) : null;
				return 'raw' !== ( $field['type'] ?? '' ) || current_user_can( 'unfiltered_html' );
			default:
				return (bool) apply_filters( 'geode/changelog/can_revert', current_user_can( Installer::CAP_MANAGE ), $entry );
		}
	}

	/** Settings and AI access rows only for geode_manage, post rows only for posts the user may work on. */
	public static function can_view( array $entry ): bool {
		switch ( $entry['object_type'] ) {
			case 'setting':
			case 'ai_access':
				return current_user_can( Installer::CAP_MANAGE );
			case 'post':
				return current_user_can( PostFields::EDIT_CAP, (int) $entry['object_id'] );
			default:
				return current_user_can( Installer::CAP_EDIT );
		}
	}

	private static function hydrate( array $row ): array {
		$row['id']           = (int) $row['id'];
		$row['user_id']      = (int) $row['user_id'];
		$row['object_id']    = (int) $row['object_id'];
		$row['value_before'] = json_decode( (string) $row['value_before'], true );
		$row['value_after']  = json_decode( (string) $row['value_after'], true );
		return $row;
	}

	/** Remove entries older than the retention period (days). */
	public static function prune( int $days = 365 ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . ' WHERE created_at < %s', gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}
}
