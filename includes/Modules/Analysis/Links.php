<?php
/**
 * Internal link counter (Yoast: text link counter). On save, the internal links of a post are resolved to
 * post ids and stored as ",12,34," in _geode_link_targets (plus the number of internal links in
 * _geode_links_out). Incoming links of a post = published posts whose targets contain its id.
 * Existing content is counted in batches (WP-Cron and ability geode/count-links).
 *
 * @package Geode
 */

namespace Geode\Modules\Analysis;

use Geode\Core\PostFields;

defined( 'ABSPATH' ) || exit;

final class Links {

	const TARGETS = '_geode_link_targets';
	const OUT     = '_geode_links_out';
	const CRON    = 'geode_count_links';
	const BATCH   = 50;

	/** Count the links of one post and store them. */
	public static function count_post( int $post_id ): void {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) ) {
			return;
		}
		$targets = array();
		$total   = 0;
		$home    = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		if ( preg_match_all( '#<a\b[^>]*\bhref\s*=\s*(["\'])(.*?)\1#is', (string) $post->post_content, $m ) ) {
			foreach ( $m[2] as $href ) {
				$href = trim( html_entity_decode( $href, ENT_QUOTES, 'UTF-8' ) );
				if ( '' === $href || '#' === $href[0] || preg_match( '#^(mailto|tel|javascript):#i', $href ) ) {
					continue;
				}
				$host = (string) wp_parse_url( $href, PHP_URL_HOST );
				if ( '' !== $host && 0 !== strcasecmp( $host, $home ) ) {
					continue;
				}
				++$total;
				$url = '' === $host ? home_url( '/' . ltrim( $href, '/' ) ) : $href;
				$url = (string) strtok( (string) strtok( $url, '#' ), '?' );
				$id  = url_to_postid( $url );
				if ( $id > 0 && $id !== $post_id ) {
					$targets[ $id ] = true;
				}
				if ( $total >= 500 ) {
					break;
				}
			}
		}
		update_post_meta( $post_id, self::TARGETS, $targets ? ',' . implode( ',', array_keys( $targets ) ) . ',' : ',' );
		update_post_meta( $post_id, self::OUT, $total );
	}

	/** Number of published posts that link to this post. */
	public static function incoming( int $post_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- counted on demand in the admin list.
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT pm.post_id) FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND pm.meta_value LIKE %s AND p.post_status = 'publish'",
				self::TARGETS,
				'%,' . $wpdb->esc_like( (string) $post_id ) . ',%'
			)
		);
	}

	/** Posts that were never counted (ids), at most $limit. */
	public static function uncounted( int $limit ): array {
		return get_posts(
			array(
				'post_type'      => PostFields::post_types(),
				'post_status'    => array( 'publish', 'future', 'draft', 'pending', 'private' ),
				'posts_per_page' => $limit,
				'fields'         => 'ids',
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'no_found_rows'  => true,
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- batch job in the background.
					array(
						'key'     => self::TARGETS,
						'compare' => 'NOT EXISTS',
					),
				),
			)
		);
	}

	/** Number of posts not yet counted. */
	public static function remaining(): int {
		$query = new \WP_Query(
			array(
				'post_type'      => PostFields::post_types(),
				'post_status'    => array( 'publish', 'future', 'draft', 'pending', 'private' ),
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- admin status.
					array(
						'key'     => self::TARGETS,
						'compare' => 'NOT EXISTS',
					),
				),
			)
		);
		return (int) $query->found_posts;
	}

	/**
	 * Count one batch. Returns the number counted and what is left.
	 *
	 * @return array{counted:int,remaining:int}
	 */
	public static function batch( int $limit = self::BATCH ): array {
		$ids = self::uncounted( $limit );
		foreach ( $ids as $id ) {
			self::count_post( (int) $id );
		}
		return array(
			'counted'   => count( $ids ),
			'remaining' => self::remaining(),
		);
	}

	/** WP-Cron: one batch, then schedule the next one while posts are left. */
	public static function cron(): void {
		$result = self::batch();
		if ( $result['remaining'] > 0 ) {
			wp_schedule_single_event( time() + 60, self::CRON );
		}
	}

	/** Start the background count if posts are left and nothing is scheduled. */
	public static function maybe_schedule(): void {
		if ( ! wp_next_scheduled( self::CRON ) && self::remaining() > 0 ) {
			wp_schedule_single_event( time() + 30, self::CRON );
		}
	}
}
