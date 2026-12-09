<?php
/**
 * SEO fields (title, description, noindex) on the edit screen of categories, tags and
 * other public taxonomies. Saved through Store, so every change is logged and revertable.
 *
 * @package Geode
 */

namespace Geode\Modules\Meta;

use Geode\Core\Installer;
use Geode\Core\Store;

defined( 'ABSPATH' ) || exit;

final class TermFields {

	const NONCE_ACTION = 'geode_term_meta';
	const NONCE_NAME   = 'geode_term_nonce';

	public static function init(): void {
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
	}

	/** Public taxonomies with an admin screen (post formats excluded). */
	public static function taxonomies(): array {
		$taxonomies = get_taxonomies(
			array(
				'public'  => true,
				'show_ui' => true,
			),
			'names'
		);
		unset( $taxonomies['post_format'] );
		return array_values( (array) apply_filters( 'geode/meta/taxonomies', array_values( $taxonomies ) ) );
	}

	public static function register(): void {
		foreach ( self::taxonomies() as $taxonomy ) {
			add_action( $taxonomy . '_edit_form_fields', array( __CLASS__, 'render' ), 20, 2 );
			add_action( 'edited_' . $taxonomy, array( __CLASS__, 'save' ), 10, 1 );
		}
	}

	/**
	 * @param \WP_Term $term     Term being edited.
	 * @param string   $taxonomy Taxonomy slug.
	 */
	public static function render( $term, $taxonomy ): void {
		if ( ! $term instanceof \WP_Term || ! current_user_can( Installer::CAP_EDIT ) ) {
			return;
		}
		$title       = (string) get_term_meta( $term->term_id, '_geode_title', true );
		$description = (string) get_term_meta( $term->term_id, '_geode_description', true );
		$noindex     = (bool) get_term_meta( $term->term_id, '_geode_noindex', true );

		wp_nonce_field( self::NONCE_ACTION, self::NONCE_NAME, false );
		echo '<tr class="form-field"><th scope="row" colspan="2"><h2 style="margin:16px 0 0">GEODE &ndash; SEO &amp; GEO</h2></th></tr>';

		echo '<tr class="form-field"><th scope="row"><label for="geode-term-title">' . esc_html__( 'SEO title', 'geode' ) . '</label></th><td>';
		echo '<input type="text" id="geode-term-title" name="geode_term[title]" value="' . esc_attr( $title ) . '" placeholder="' . esc_attr( Resolver::term_title( $term, false ) ) . '" />';
		echo '<p class="description">' . esc_html__( 'Empty: the title template for this taxonomy.', 'geode' ) . '</p></td></tr>';

		echo '<tr class="form-field"><th scope="row"><label for="geode-term-description">' . esc_html__( 'Meta description', 'geode' ) . '</label></th><td>';
		echo '<textarea id="geode-term-description" name="geode_term[description]" rows="3" placeholder="' . esc_attr( Resolver::term_description( $term, false ) ) . '">' . esc_textarea( $description ) . '</textarea>';
		echo '<p class="description">' . esc_html__( 'Empty: the description template, else the term description.', 'geode' ) . '</p></td></tr>';

		echo '<tr class="form-field"><th scope="row">' . esc_html__( 'Search engines', 'geode' ) . '</th><td>';
		echo '<input type="hidden" name="geode_term[noindex]" value="0" />';
		echo '<label><input type="checkbox" name="geode_term[noindex]" value="1" ' . checked( $noindex, true, false ) . ' style="width:auto" /> ' . esc_html__( 'Hide this archive from search engines (noindex)', 'geode' ) . '</label>';
		echo '</td></tr>';
	}

	public static function save( $term_id ): void {
		$term_id = (int) $term_id;
		if ( ! isset( $_POST[ self::NONCE_NAME ] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST[ self::NONCE_NAME ] ) ), self::NONCE_ACTION ) ) {
			return;
		}
		if ( ! current_user_can( Installer::CAP_EDIT ) || ! current_user_can( 'edit_term', $term_id ) ) {
			return;
		}
		// Each field is sanitized when it is read. Templates keep their %variables% (sanitize_template()).
		$title       = isset( $_POST['geode_term']['title'] ) ? Meta::sanitize_template( wp_unslash( $_POST['geode_term']['title'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized by Meta::sanitize_template() (sanitize_text_field() that keeps %variables%).
		$description = isset( $_POST['geode_term']['description'] ) ? Meta::sanitize_template( wp_unslash( $_POST['geode_term']['description'] ), true ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized by Meta::sanitize_template() (sanitize_textarea_field() that keeps %variables%).
		// Checkbox stored as '1' or nothing, so an unchanged box is never logged as a change.
		$noindex = isset( $_POST['geode_term']['noindex'] ) && '1' === sanitize_key( wp_unslash( $_POST['geode_term']['noindex'] ) ) ? '1' : '';

		Store::set_term_meta( $term_id, '_geode_title', $title, 'ui' );
		Store::set_term_meta( $term_id, '_geode_description', $description, 'ui' );
		Store::set_term_meta( $term_id, '_geode_noindex', $noindex, 'ui' );
	}
}
