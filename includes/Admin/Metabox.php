<?php
/**
 * The GEODE box on posts and pages. Works in the block editor, the classic editor and
 * page builders that keep the WordPress edit screen (no JavaScript required).
 * Fields come from PostFields (declared by modules); saving goes through PostFields::update().
 *
 * @package Geode
 */

namespace Geode\Admin;

use Geode\Core\Installer;
use Geode\Core\PostFields;

defined( 'ABSPATH' ) || exit;

final class Metabox {

	public static function init(): void {
		add_action( 'add_meta_boxes', array( __CLASS__, 'add' ) );
		add_action( 'save_post', array( __CLASS__, 'save' ), 10, 2 );
	}

	public static function sections(): array {
		return apply_filters(
			'geode/metabox/sections',
			array(
				'search'   => __( 'Search results', 'geode' ),
				'social'   => __( 'Social sharing', 'geode' ),
				'schema'   => __( 'Structured data', 'geode' ),
				'advanced' => __( 'Advanced', 'geode' ),
			)
		);
	}

	public static function add(): void {
		if ( ! current_user_can( Installer::CAP_EDIT ) ) {
			return;
		}
		foreach ( PostFields::post_types() as $post_type ) {
			add_meta_box( 'geode-box', 'GEODE – SEO & GEO', array( __CLASS__, 'render' ), $post_type, 'normal', 'high' );
		}
	}

	public static function render( \WP_Post $post ): void {
		wp_nonce_field( 'geode_metabox', 'geode_metabox_nonce' );
		$values   = PostFields::values( $post->ID );
		$sections = self::sections();
		$grouped  = array();
		foreach ( PostFields::all() as $key => $field ) {
			// Optional 'show_if' => callable( WP_Post ): bool, e.g. primary category only where categories exist.
			if ( isset( $field['show_if'] ) && is_callable( $field['show_if'] ) && ! call_user_func( $field['show_if'], $post ) ) {
				continue;
			}
			$section               = isset( $sections[ $field['section'] ] ) ? $field['section'] : 'advanced';
			$grouped[ $section ][] = $field;
		}

		/** Modules can print something above the fields, e.g. a snippet preview. */
		do_action( 'geode/metabox/before', $post );

		$first = true;
		foreach ( $sections as $section => $label ) {
			if ( empty( $grouped[ $section ] ) ) {
				continue;
			}
			echo '<details class="geode-section"' . ( $first ? ' open' : '' ) . ' style="margin:0 0 8px;border:1px solid #dcdcde;padding:6px 10px">';
			echo '<summary style="cursor:pointer;font-weight:600">' . esc_html( $label ) . '</summary><table class="form-table" role="presentation"><tbody>';
			foreach ( $grouped[ $section ] as $field ) {
				$key = $field['key'];
				$id  = 'geode-field-' . sanitize_html_class( $key );
				echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $field['label'] ?? $key ) . '</label></th><td>';
				// Optional 'render' => callable( $field, $name, $id, $value, WP_Post ) for inputs that depend on the post.
				if ( isset( $field['render'] ) && is_callable( $field['render'] ) ) {
					call_user_func( $field['render'], $field, 'geode_fields[' . $key . ']', $id, $values[ $key ] ?? '', $post );
				} else {
					Admin::render_input( $field, 'geode_fields[' . $key . ']', $id, $values[ $key ] ?? '' );
				}
				if ( ! empty( $field['description'] ) ) {
					echo '<p class="description">' . wp_kses_post( $field['description'] ) . '</p>';
				}
				echo '</td></tr>';
			}
			echo '</tbody></table></details>';
			$first = false;
		}

		do_action( 'geode/metabox/after', $post );
	}

	public static function save( int $post_id, \WP_Post $post ): void {
		if ( ! isset( $_POST['geode_metabox_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['geode_metabox_nonce'] ) ), 'geode_metabox' ) ) {
			return;
		}
		if ( wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
			return;
		}
		if ( ! current_user_can( Installer::CAP_EDIT ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		$known = array();
		foreach ( PostFields::all() as $key => $field ) {
			if ( isset( $_POST['geode_fields'][ $key ] ) ) {
				// Sanitized when read, by the type of the field (PostFields::sanitize_input()); update() validates.
				$known[ $key ] = PostFields::sanitize_input( $field, wp_unslash( $_POST['geode_fields'][ $key ] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized by PostFields::sanitize_input() according to the field type.
			}
		}
		PostFields::update( $post_id, $known, false, 'ui' );
	}
}
