<?php
/**
 * Page GEODE > Change log (1.4.0): the change log of Core\Changelog in the admin area, with undo per entry. Lists what
 * the user may see (Changelog::can_view()), newest first, 50 per page; "Undo" restores the value before the change with
 * the same logic as the ability geode/revert-change (Changelog::revert(), rights per entry: Changelog::can_revert()).
 * The undo is a POST to admin-post.php (action geode_revert_change) with capability and nonce check; the undo itself is
 * logged as a new entry (source "revert") and can be undone again.
 *
 * @package Geode
 */

namespace Geode\Admin;

use Geode\Core\Changelog;
use Geode\Core\Installer;
use Geode\Core\Plugin;
use Geode\Core\PostFields;
use Geode\Core\Settings;

defined( 'ABSPATH' ) || exit;

final class History {

	const SLUG = 'geode-changes';

	/** Nonce action of the undo form. */
	const NONCE = 'geode_revert_change';

	/** Entries per page. */
	const PER_PAGE = 50;

	/** Longest value shown in the table (characters). */
	const MAX_VALUE = 160;

	public static function init(): void {
		add_action( 'admin_post_geode_revert_change', array( __CLASS__, 'handle_revert' ) );
	}

	/** Submenu entry before AI access. Editors with geode_edit_seo see the entries of posts they may work on. */
	public static function add_page(): void {
		add_submenu_page( Admin::SLUG, __( 'Change log', 'geode' ), __( 'Change log', 'geode' ), Installer::CAP_EDIT, self::SLUG, array( __CLASS__, 'render' ) );
	}

	public static function url( int $paged = 1 ): string {
		$args = array( 'page' => self::SLUG );
		if ( $paged > 1 ) {
			$args['paged'] = $paged;
		}
		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/* ------------------------------------------------------------------
	 * Undo
	 * ------------------------------------------------------------------ */

	/** Handler of the undo form: capability, nonce, then the entry id; back to the page with a message. */
	public static function handle_revert(): void {
		if ( ! current_user_can( Installer::CAP_EDIT ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'geode' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::NONCE );
		$id     = isset( $_POST['change_id'] ) ? absint( wp_unslash( $_POST['change_id'] ) ) : 0;
		$paged  = isset( $_POST['paged'] ) ? max( 1, absint( wp_unslash( $_POST['paged'] ) ) ) : 1;
		$result = self::revert( $id );
		$target = self::url( $paged );
		if ( is_wp_error( $result ) ) {
			Admin::flash_error( $result->get_error_message() );
		} else {
			$target = add_query_arg( 'geode_reverted', 1, $target );
		}
		wp_safe_redirect( $target );
		exit;
	}

	/**
	 * Undo one entry for the current user: only entries the user may see and revert (same checks as the ability).
	 *
	 * @return true|\WP_Error
	 */
	public static function revert( int $id ) {
		$entry = $id > 0 ? Changelog::get( $id ) : null;
		if ( ! $entry || ! Changelog::can_view( $entry ) ) {
			return new \WP_Error( 'geode_change_not_found', __( 'Change not found.', 'geode' ), array( 'status' => 404 ) );
		}
		if ( ! self::revertable( $entry ) ) {
			return new \WP_Error( 'geode_change_not_revertable', __( 'This change cannot be reverted automatically.', 'geode' ), array( 'status' => 400 ) );
		}
		return Changelog::revert( $id, 'revert' );
	}

	/** Object types with an undo: posts, terms, settings and own storage with a revert filter (redirects). */
	private static function revertable( array $entry ): bool {
		$type = (string) $entry['object_type'];
		return in_array( $type, array( 'post', 'term', 'setting' ), true ) || has_filter( 'geode/changelog/revert/' . $type );
	}

	/* ------------------------------------------------------------------
	 * Page
	 * ------------------------------------------------------------------ */

	public static function render(): void {
		if ( ! current_user_can( Installer::CAP_EDIT ) ) {
			return;
		}
		$paged = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- page number of a list, changes nothing.
		$rows  = Changelog::query(
			array(
				'limit'  => self::PER_PAGE + 1,
				'offset' => ( $paged - 1 ) * self::PER_PAGE,
			)
		);
		$more  = count( $rows ) > self::PER_PAGE;
		$rows  = array_filter( array_slice( $rows, 0, self::PER_PAGE ), array( Changelog::class, 'can_view' ) );

		echo '<div class="wrap geode-wrap geode-history"><h1>' . esc_html__( 'Change log', 'geode' ) . '</h1>';
		self::notices();
		echo '<p>' . esc_html__( 'Every change GEODE makes to SEO data and settings, from the settings pages, the editor, imports and AI agents, newest first. "Undo" restores the value before the change; the undo is logged as well and can be undone again. Entries are kept for one year.', 'geode' ) . '</p>';
		if ( ! $rows ) {
			echo '<p class="geode-history-empty">' . esc_html__( 'No changes logged yet.', 'geode' ) . '</p>';
			self::pagination( $paged, $more );
			echo '</div>';
			return;
		}
		$nonce = wp_create_nonce( self::NONCE );
		/* translators: question before a change is undone */
		$confirm = __( 'Restore the value before this change?', 'geode' );
		echo '<table class="widefat striped geode-history-table"><thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Date', 'geode' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'User', 'geode' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Source', 'geode' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'What', 'geode' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Before', 'geode' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'After', 'geode' ) . '</th>';
		echo '<th scope="col"><span class="screen-reader-text">' . esc_html__( 'Undo', 'geode' ) . '</span></th>';
		echo '</tr></thead><tbody>';
		foreach ( $rows as $entry ) {
			echo '<tr data-change-id="' . esc_attr( (string) $entry['id'] ) . '">';
			echo '<td>' . esc_html( self::date( (string) $entry['created_at'] ) ) . '</td>';
			echo '<td>' . esc_html( self::user( (int) $entry['user_id'] ) ) . '</td>';
			echo '<td>' . esc_html( self::source( (string) $entry['source'] ) ) . '</td>';
			echo '<td>' . self::what( $entry ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- what() escapes every part.
			echo '<td class="geode-history-value">' . esc_html( self::value( $entry['value_before'], $entry ) ) . '</td>';
			echo '<td class="geode-history-value">' . esc_html( self::value( $entry['value_after'], $entry ) ) . '</td>';
			echo '<td>';
			if ( ! empty( $entry['reverted_at'] ) ) {
				/* translators: %s: date and time */
				echo '<span class="description">' . esc_html( sprintf( __( 'Undone on %s', 'geode' ), self::date( (string) $entry['reverted_at'] ) ) ) . '</span>';
			} elseif ( self::revertable( $entry ) && Changelog::can_revert( $entry ) ) {
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-geode-confirm="' . esc_attr( $confirm ) . '">';
				echo '<input type="hidden" name="action" value="geode_revert_change" />';
				echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( $nonce ) . '" />';
				echo '<input type="hidden" name="change_id" value="' . esc_attr( (string) $entry['id'] ) . '" />';
				echo '<input type="hidden" name="paged" value="' . esc_attr( (string) $paged ) . '" />';
				echo '<button type="submit" class="button button-small">' . esc_html__( 'Undo', 'geode' ) . '</button>';
				echo '</form>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		self::pagination( $paged, $more );
		echo '</div>';
	}

	private static function notices(): void {
		if ( isset( $_GET['geode_reverted'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only shows a message after a redirect, changes nothing.
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Change undone. The value before the change is restored.', 'geode' ) . '</p></div>';
		}
		$key   = 'geode_admin_error_' . get_current_user_id();
		$error = get_transient( $key );
		if ( is_string( $error ) && '' !== $error ) {
			delete_transient( $key );
			echo '<div class="notice notice-error"><p>' . esc_html( $error ) . '</p></div>';
		}
	}

	private static function pagination( int $paged, bool $more ): void {
		if ( $paged < 2 && ! $more ) {
			return;
		}
		echo '<p class="geode-history-pages">';
		if ( $paged > 1 ) {
			echo '<a class="button" href="' . esc_url( self::url( $paged - 1 ) ) . '">' . esc_html__( 'Newer changes', 'geode' ) . '</a> ';
		}
		if ( $more ) {
			echo '<a class="button" href="' . esc_url( self::url( $paged + 1 ) ) . '">' . esc_html__( 'Older changes', 'geode' ) . '</a>';
		}
		echo '</p>';
	}

	/* ------------------------------------------------------------------
	 * Cells
	 * ------------------------------------------------------------------ */

	/** GMT time of the log in the site's date and time format. */
	private static function date( string $gmt ): string {
		return (string) get_date_from_gmt( $gmt, get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) );
	}

	private static function user( int $user_id ): string {
		if ( $user_id <= 0 ) {
			return __( 'System', 'geode' );
		}
		$user = get_userdata( $user_id );
		/* translators: %d: user id of a deleted user */
		return $user ? (string) $user->display_name : sprintf( __( 'Deleted user #%d', 'geode' ), $user_id );
	}

	private static function source( string $source ): string {
		$labels = array(
			'ui'      => __( 'Admin area', 'geode' ),
			'ability' => __( 'AI agent or ability', 'geode' ),
			'rest'    => __( 'REST API', 'geode' ),
			'import'  => __( 'Import', 'geode' ),
			'revert'  => __( 'Undo', 'geode' ),
			'system'  => __( 'GEODE', 'geode' ),
		);
		return $labels[ $source ] ?? $source;
	}

	/** Object and field: post or term with link, setting with module and label, redirect, AI access. Escaped HTML. */
	private static function what( array $entry ): string {
		$id    = (int) $entry['object_id'];
		$field = (string) $entry['field'];
		switch ( $entry['object_type'] ) {
			case 'post':
				$title = get_the_title( $id );
				$title = '' !== $title ? $title : '#' . $id;
				$link  = get_edit_post_link( $id, 'raw' );
				$label = PostFields::all()[ $field ]['label'] ?? '';
				$out   = $link ? '<a href="' . esc_url( $link ) . '">' . esc_html( $title ) . '</a>' : esc_html( $title );
				return $out . '<br /><span class="description">' . esc_html( '' !== $label ? $label : $field ) . '</span>';
			case 'term':
				$term = get_term( $id );
				$name = $term instanceof \WP_Term ? $term->name : '#' . $id;
				return esc_html( $name ) . '<br /><span class="description">' . esc_html( $field ) . '</span>';
			case 'setting':
				$parts  = explode( '.', $field, 2 );
				$module = 2 === count( $parts ) ? Plugin::instance()->module( $parts[0] ) : null;
				if ( 2 === count( $parts ) && 'modules' === $parts[0] ) {
					$switched = Plugin::instance()->module( $parts[1] );
					/* translators: %s: name of a GEODE module */
					return esc_html( sprintf( __( 'Module "%s" on or off', 'geode' ), $switched ? $switched->label() : $parts[1] ) );
				}
				$def   = 2 === count( $parts ) ? Settings::field( $parts[0], $parts[1] ) : null;
				$group = $module ? $module->label() : ( 'mcp' === ( $parts[0] ?? '' ) ? __( 'AI access', 'geode' ) : ( $parts[0] ?? '' ) );
				$label = isset( $def['label'] ) ? wp_strip_all_tags( (string) $def['label'] ) : ( $parts[1] ?? $field );
				return esc_html( $group ) . '<br /><span class="description">' . esc_html( $label ) . '</span>';
			case 'redirect':
				/* translators: %d: id of a redirect */
				return esc_html( sprintf( __( 'Redirect #%d', 'geode' ), $id ) );
			case 'ai_access':
				return esc_html__( 'AI access', 'geode' );
			default:
				return esc_html( $entry['object_type'] . ' #' . $id ) . '<br /><span class="description">' . esc_html( $field ) . '</span>';
		}
	}

	/** A logged value as short plain text: empty, on/off, the label of a select option, JSON for lists, shortened. */
	private static function value( $value, array $entry ): string {
		if ( null === $value || '' === $value || array() === $value ) {
			return __( '(empty)', 'geode' );
		}
		if ( is_bool( $value ) ) {
			return $value ? __( 'on', 'geode' ) : __( 'off', 'geode' );
		}
		if ( 'setting' === $entry['object_type'] && is_scalar( $value ) ) {
			$parts = explode( '.', (string) $entry['field'], 2 );
			$def   = 2 === count( $parts ) ? Settings::field( $parts[0], $parts[1] ) : null;
			if ( isset( $def['options'] ) && is_array( $def['options'] ) && isset( $def['options'][ (string) $value ] ) ) {
				return (string) $def['options'][ (string) $value ];
			}
		}
		$text = is_array( $value ) ? (string) wp_json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) : (string) $value;
		$text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
		if ( function_exists( 'mb_strlen' ) && mb_strlen( $text ) > self::MAX_VALUE ) {
			return mb_substr( $text, 0, self::MAX_VALUE ) . '…';
		}
		return $text;
	}
}
