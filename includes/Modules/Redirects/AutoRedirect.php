<?php
/**
 * Automatic 301 when the address of a published post changes (slug, parent, date-based
 * permalinks). Child pages of hierarchical types get their own redirects. A rule that sent the
 * new address elsewhere is removed, because a live page now exists there.
 *
 * @package Geode
 */

namespace Geode\Modules\Redirects;

use Geode\Core\Settings;

defined( 'ABSPATH' ) || exit;

final class AutoRedirect {

	const MAX_CHILDREN = 200;

	/**
	 * @param int      $post_id Post id.
	 * @param \WP_Post $after   Post after the update.
	 * @param \WP_Post $before  Post before the update.
	 */
	public static function post_updated( $post_id, $after, $before ): void {
		if ( ! $after instanceof \WP_Post || ! $before instanceof \WP_Post ) {
			return;
		}
		if ( 'publish' !== $before->post_status || 'publish' !== $after->post_status ) {
			return;
		}
		if ( ! Settings::get( 'redirects', 'auto_redirect', true ) || wp_is_post_revision( $after ) || wp_is_post_autosave( $after ) ) {
			return;
		}
		$type = get_post_type_object( $after->post_type );
		if ( ! $type || ! is_post_type_viewable( $type ) ) {
			return;
		}
		/**
		 * Filters whether GEODE creates a redirect for this post.
		 *
		 * @param bool     $create True to create.
		 * @param \WP_Post $after  Post after the update.
		 * @param \WP_Post $before Post before the update.
		 */
		if ( ! apply_filters( 'geode/redirects/auto_redirect', true, $after, $before ) ) {
			return;
		}

		// get_permalink() uses the passed object, so $before yields the old address.
		$old = Rules::internal_path( (string) get_permalink( $before ) );
		$new = Rules::internal_path( (string) get_permalink( $after ) );
		if ( null === $old || null === $new || Rules::source_key( $old ) === Rules::source_key( $new ) ) {
			return;
		}

		$title = wp_strip_all_tags( get_the_title( $after ) );
		/* translators: %s: post title */
		$note  = Rules::truncate( sprintf( __( 'Automatic: address of "%s" changed', 'geode' ), $title ), 255 );
		$pairs = array( array( $old, $new ) );

		if ( is_post_type_hierarchical( $after->post_type ) ) {
			$children = get_pages(
				array(
					'child_of'    => (int) $post_id,
					'post_type'   => $after->post_type,
					'post_status' => 'publish',
					'number'      => self::MAX_CHILDREN,
				)
			);
			$old_base = rtrim( Rules::split( $old )[0], '/' );
			$new_base = rtrim( Rules::split( $new )[0], '/' );
			foreach ( (array) $children as $child ) {
				$child_new = Rules::internal_path( (string) get_permalink( $child ) );
				if ( null === $child_new ) {
					continue;
				}
				$child_path = Rules::split( $child_new )[0];
				if ( 0 === strpos( $child_path, $new_base . '/' ) ) {
					$pairs[] = array( $old_base . substr( $child_path, strlen( $new_base ) ), $child_path );
				}
			}
		}

		$items = array();
		foreach ( $pairs as $pair ) {
			// A rule for the new address would hide the page that lives there now.
			$blocking = Repository::find_by_hash( Rules::source_hash( Rules::split( $pair[1] )[0], false ) );
			if ( $blocking ) {
				Repository::delete( $blocking['id'], 'system' );
			}
			$items[] = array(
				'source' => $pair[0],
				'target' => $pair[1],
				'status' => 301,
				'note'   => $note,
			);
		}

		$planner = new Planner();
		$planner->plan( $items );
		if ( $planner->has_changes() ) {
			$planner->apply( 'system' );
		} else {
			Index::rebuild();
		}
	}
}
