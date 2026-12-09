<?php
/**
 * Bulk editing of SEO titles and meta descriptions in one table (50 entries per page).
 * Each field can be saved on its own (button or Enter, via admin-ajax), or all changed rows at once with the form.
 * Both paths write through PostFields::update() (logged, revertable).
 *
 * @package Geode
 */

namespace Geode\Modules\Meta;

use Geode\Admin\Admin;
use Geode\Core\Installer;
use Geode\Core\PostFields;
use Geode\Core\Settings;

defined( 'ABSPATH' ) || exit;

final class BulkEdit {

	const ACTION   = 'geode_meta_bulk';
	const PER_PAGE = 50;

	/** Field in the form => meta key. */
	const COLUMNS = array(
		'title'       => '_geode_title',
		'description' => '_geode_description',
	);

	public static function init(): void {
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle' ) );
		add_action( 'wp_ajax_' . self::ACTION . '_field', array( __CLASS__, 'ajax_save_field' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	/** Character counters, change markers and saving single fields (assets/bulk-edit.js), on the "Titles & meta" page. */
	public static function enqueue( $hook ): void {
		if ( false === strpos( (string) $hook, '_page_' . self::page_slug() ) ) {
			return;
		}
		wp_enqueue_script( 'geode-bulk-edit', GEODE_URL . 'assets/bulk-edit.js', array(), GEODE_VERSION, true );
	}

	private static function page_slug(): string {
		return Admin::SLUG . '-' . Meta::ID;
	}

	/** Filters from the query string, sanitized. */
	private static function request(): array {
		// phpcs:disable WordPress.Security.NonceVerification -- read-only filters of a list view.
		$types  = PostFields::post_types();
		$type   = isset( $_GET['geode_type'] ) ? sanitize_key( wp_unslash( $_GET['geode_type'] ) ) : '';
		$filter = isset( $_GET['geode_filter'] ) ? sanitize_key( wp_unslash( $_GET['geode_filter'] ) ) : '';
		$search = isset( $_GET['geode_s'] ) ? sanitize_text_field( wp_unslash( $_GET['geode_s'] ) ) : '';
		$paged  = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		// phpcs:enable
		return array(
			'geode_type'   => in_array( $type, $types, true ) ? $type : '',
			'geode_filter' => in_array( $filter, array( 'missing_description', 'noindex' ), true ) ? $filter : '',
			'geode_s'      => $search,
			'paged'        => $paged,
		);
	}

	private static function query( array $request ): \WP_Query {
		$args = array(
			'post_type'           => '' !== $request['geode_type'] ? $request['geode_type'] : PostFields::post_types(),
			'post_status'         => array( 'publish', 'future', 'draft', 'pending', 'private' ),
			'posts_per_page'      => self::PER_PAGE,
			'paged'               => $request['paged'],
			'orderby'             => 'date',
			'order'               => 'DESC',
			'ignore_sticky_posts' => true,
		);
		if ( '' !== $request['geode_s'] ) {
			$args['s'] = $request['geode_s'];
		}
		if ( 'missing_description' === $request['geode_filter'] ) {
			$args['meta_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery
				'relation' => 'OR',
				array(
					'key'     => '_geode_description',
					'compare' => 'NOT EXISTS',
				),
				array(
					'key'   => '_geode_description',
					'value' => '',
				),
			);
		} elseif ( 'noindex' === $request['geode_filter'] ) {
			$args['meta_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery
				array(
					'key'   => '_geode_noindex',
					'value' => '1',
				),
			);
		}
		return new \WP_Query( $args );
	}

	public static function render(): void {
		if ( ! current_user_can( Installer::CAP_EDIT ) ) {
			echo '<p>' . esc_html__( 'You are not allowed to edit SEO data.', 'geode' ) . '</p>';
			return;
		}
		$request = self::request();
		$query   = self::query( $request );

		// phpcs:disable WordPress.Security.NonceVerification -- display of a redirect result.
		if ( isset( $_GET['geode_updated'] ) ) {
			$updated = absint( $_GET['geode_updated'] );
			$failed  = isset( $_GET['geode_failed'] ) ? absint( $_GET['geode_failed'] ) : 0;
			/* translators: %d: number of entries */
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( sprintf( _n( '%d entry updated.', '%d entries updated.', $updated, 'geode' ), $updated ) ) . '</p></div>';
			if ( $failed ) {
				/* translators: %d: number of entries */
				echo '<div class="notice notice-error"><p>' . esc_html( sprintf( _n( '%d entry could not be saved.', '%d entries could not be saved.', $failed, 'geode' ), $failed ) ) . '</p></div>';
			}
		}
		// phpcs:enable

		self::render_filters( $request );

		if ( ! $query->have_posts() ) {
			echo '<p>' . esc_html__( 'No entries found.', 'geode' ) . '</p>';
			return;
		}

		echo '<p class="description">' . esc_html__( 'Empty fields use the templates; the grey text shows the automatic value. Recommended: titles up to 60, descriptions up to 155 characters. Save a single field with its button (or Enter in a title, Ctrl+Enter in a description), or all changed rows at once at the bottom.', 'geode' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( self::ACTION );
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
		foreach ( $request as $key => $value ) {
			echo '<input type="hidden" name="return_' . esc_attr( $key ) . '" value="' . esc_attr( (string) $value ) . '" />';
		}

		echo '<table class="widefat striped geode-bulk" data-auto="' . esc_attr__( 'automatic', 'geode' ) . '"'
			. ' data-ajax="' . esc_url( admin_url( 'admin-ajax.php' ) ) . '" data-action="' . esc_attr( self::ACTION . '_field' ) . '"'
			. ' data-nonce="' . esc_attr( wp_create_nonce( self::ACTION . '_field' ) ) . '"'
			. ' data-l-saved="' . esc_attr__( 'Saved', 'geode' ) . '" data-l-error="' . esc_attr__( 'Not saved', 'geode' ) . '"><thead><tr>';
		echo '<th style="width:24%">' . esc_html__( 'Entry', 'geode' ) . '</th>';
		echo '<th style="width:32%">' . esc_html__( 'SEO title', 'geode' ) . '</th>';
		echo '<th>' . esc_html__( 'Meta description', 'geode' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $query->posts as $post ) {
			if ( ! $post instanceof \WP_Post || ! current_user_can( PostFields::EDIT_CAP, $post->ID ) ) {
				continue;
			}
			$id          = (int) $post->ID;
			$title       = (string) get_post_meta( $id, '_geode_title', true );
			$description = (string) get_post_meta( $id, '_geode_description', true );
			$type        = get_post_type_object( $post->post_type );
			$name        = 'geode_bulk[' . $id . ']';
			$can_edit    = current_user_can( 'edit_post', $id );
			$disabled    = $can_edit ? '' : ' disabled="disabled"';

			echo '<tr><td>';
			echo '<strong>' . ( $can_edit ? '<a href="' . esc_url( (string) get_edit_post_link( $id ) ) . '">' . esc_html( get_the_title( $post ) ?: '#' . $id ) . '</a>' : esc_html( get_the_title( $post ) ?: '#' . $id ) ) . '</strong><br />';
			echo '<span class="description">' . esc_html( ( $type ? $type->labels->singular_name : $post->post_type ) . " \u{00B7} " . $post->post_status ) . '</span>';
			if ( Resolver::post_noindex( $post ) ) {
				echo ' <span class="description" style="color:#b32d2e">noindex</span>';
			}
			echo '<br /><a href="' . esc_url( (string) get_permalink( $post ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'View', 'geode' ) . '</a>';
			$data     = ' data-post="' . $id . '"';
			$save     = $can_edit ? ' <button type="button" class="button button-small geode-save-field" disabled="disabled">' . esc_html__( 'Save', 'geode' ) . '</button> <span class="geode-save-status description" role="status"></span>' : '';
			echo '</td><td>';
			echo '<input type="text" class="large-text geode-count" data-max="60" data-column="title"' . $data . ' name="' . esc_attr( $name . '[title]' ) . '" value="' . esc_attr( $title ) . '" placeholder="' . esc_attr( Resolver::post_title( $post, false, false ) ) . '"' . $disabled . ' />'; // phpcs:ignore WordPress.Security.EscapeOutput -- $data and $disabled are built from an int and fixed strings.
			echo '<input type="hidden" name="' . esc_attr( $name . '[o_title]' ) . '" value="' . esc_attr( $title ) . '" />';
			echo '<span class="geode-counter description"></span>' . $save; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above.
			echo '</td><td>';
			echo '<textarea rows="2" class="large-text geode-count" data-max="155" data-column="description"' . $data . ' name="' . esc_attr( $name . '[description]' ) . '" placeholder="' . esc_attr( Resolver::post_description( $post, false, false ) ) . '"' . $disabled . '>' . esc_textarea( $description ) . '</textarea>'; // phpcs:ignore WordPress.Security.EscapeOutput -- $data and $disabled are built from an int and fixed strings.
			echo '<input type="hidden" name="' . esc_attr( $name . '[o_description]' ) . '" value="' . esc_attr( $description ) . '" />';
			echo '<span class="geode-counter description"></span>' . $save; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above.
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		submit_button( __( 'Save changes', 'geode' ) );
		echo '</form>';

		self::render_pagination( $request, (int) $query->max_num_pages );
	}

	private static function render_filters( array $request ): void {
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" style="margin:12px 0">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::page_slug() ) . '" /><input type="hidden" name="tab" value="bulk" />';

		echo '<label class="screen-reader-text" for="geode-bulk-type">' . esc_html__( 'Post type', 'geode' ) . '</label>';
		echo '<select id="geode-bulk-type" name="geode_type"><option value="">' . esc_html__( 'All types', 'geode' ) . '</option>';
		foreach ( PostFields::post_types() as $type ) {
			$object = get_post_type_object( $type );
			echo '<option value="' . esc_attr( $type ) . '" ' . selected( $request['geode_type'], $type, false ) . '>' . esc_html( $object ? $object->labels->name : $type ) . '</option>';
		}
		echo '</select> ';

		echo '<label class="screen-reader-text" for="geode-bulk-filter">' . esc_html__( 'Filter', 'geode' ) . '</label>';
		echo '<select id="geode-bulk-filter" name="geode_filter">';
		$filters = array(
			''                    => __( 'All entries', 'geode' ),
			'missing_description' => __( 'Description missing', 'geode' ),
			'noindex'             => __( 'Set to noindex', 'geode' ),
		);
		foreach ( $filters as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '" ' . selected( $request['geode_filter'], $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select> ';

		echo '<label class="screen-reader-text" for="geode-bulk-search">' . esc_html__( 'Search', 'geode' ) . '</label>';
		echo '<input type="search" id="geode-bulk-search" name="geode_s" value="' . esc_attr( $request['geode_s'] ) . '" placeholder="' . esc_attr__( 'Search', 'geode' ) . '" /> ';
		submit_button( __( 'Filter', 'geode' ), 'secondary', 'geode_filter_submit', false );
		echo '</form>';
	}

	private static function render_pagination( array $request, int $pages ): void {
		if ( $pages < 2 ) {
			return;
		}
		$args = array_filter(
			array(
				'page'         => self::page_slug(),
				'tab'          => 'bulk',
				'geode_type'   => $request['geode_type'],
				'geode_filter' => $request['geode_filter'],
				'geode_s'      => rawurlencode( $request['geode_s'] ),
			),
			'strlen'
		);
		$links = paginate_links(
			array(
				'base'      => add_query_arg( 'paged', '%#%', add_query_arg( $args, admin_url( 'admin.php' ) ) ),
				'format'    => '',
				'current'   => $request['paged'],
				'total'     => $pages,
				'prev_text' => '&lsaquo;',
				'next_text' => '&rsaquo;',
			)
		);
		if ( $links ) {
			echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post( $links ) . '</div></div>';
		}
	}

	public static function handle(): void {
		if ( ! current_user_can( Installer::CAP_EDIT ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'geode' ) );
		}
		check_admin_referer( self::ACTION );

		$rows    = isset( $_POST['geode_bulk'] ) && is_array( $_POST['geode_bulk'] ) ? self::clean_rows( wp_unslash( $_POST['geode_bulk'] ) ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized field by field in clean_rows().
		$updated = 0;
		$failed  = 0;
		foreach ( $rows as $post_id => $row ) {
			if ( ! current_user_can( 'edit_post', $post_id ) ) {
				continue;
			}
			$values = array();
			foreach ( self::COLUMNS as $column => $meta_key ) {
				if ( ! array_key_exists( $column, $row ) ) {
					continue;
				}
				if ( $row[ $column ] !== ( $row[ 'o_' . $column ] ?? '' ) ) {
					$values[ $meta_key ] = $row[ $column ];
				}
			}
			if ( ! $values ) {
				continue;
			}
			$result = PostFields::update( $post_id, $values, false, 'ui' );
			if ( is_wp_error( $result ) ) {
				++$failed;
			} elseif ( ! empty( $result['changes'] ) ) {
				++$updated;
			}
		}

		$args = array(
			'page'          => self::page_slug(),
			'tab'           => 'bulk',
			'geode_updated' => $updated,
			'geode_failed'  => $failed,
		);
		foreach ( array( 'geode_type', 'geode_filter', 'geode_s', 'paged' ) as $key ) {
			if ( isset( $_POST[ 'return_' . $key ] ) ) {
				$value = sanitize_text_field( wp_unslash( $_POST[ 'return_' . $key ] ) );
				if ( '' !== $value ) {
					$args[ $key ] = rawurlencode( $value );
				}
			}
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/** Save one field of one entry (button or Enter in the table). Same rights and write path as the form. */
	public static function ajax_save_field(): void {
		check_ajax_referer( self::ACTION . '_field' );
		$post_id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
		$column  = isset( $_POST['column'] ) ? sanitize_key( wp_unslash( $_POST['column'] ) ) : '';
		if ( ! current_user_can( Installer::CAP_EDIT ) || ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'geode' ) ), 403 );
		}
		if ( ! isset( self::COLUMNS[ $column ] ) ) {
			wp_send_json_error( array( 'message' => __( 'Unknown field.', 'geode' ) ), 400 );
		}
		$meta_key = self::COLUMNS[ $column ];
		$value    = self::clean( $column, isset( $_POST['value'] ) ? wp_unslash( $_POST['value'] ) : '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized by clean() with the field definition.
		$result   = PostFields::update( $post_id, array( $meta_key => $value ), false, 'ui' );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 400 );
		}
		wp_send_json_success(
			array(
				'value'   => (string) get_post_meta( $post_id, $meta_key, true ),
				'changed' => ! empty( $result['changes'] ),
			)
		);
	}

	/**
	 * Rows of the form, sanitized when read: post id => column (and o_column, the value shown before) => text.
	 *
	 * @param array $raw Unslashed geode_bulk array.
	 * @return array<int,array<string,string>>
	 */
	private static function clean_rows( array $raw ): array {
		$rows = array();
		foreach ( $raw as $post_id => $row ) {
			$post_id = absint( $post_id );
			if ( ! $post_id || ! is_array( $row ) ) {
				continue;
			}
			foreach ( array_keys( self::COLUMNS ) as $column ) {
				foreach ( array( $column, 'o_' . $column ) as $name ) {
					if ( array_key_exists( $name, $row ) ) {
						$rows[ $post_id ][ $name ] = self::clean( $column, $row[ $name ] );
					}
				}
			}
		}
		return $rows;
	}

	/** One value of a column, sanitized by the definition of its field (as PostFields::update() does). */
	private static function clean( string $column, $value ): string {
		$fields = PostFields::all();
		$key    = self::COLUMNS[ $column ] ?? '';
		$field  = $fields[ $key ] ?? array( 'type' => 'description' === $column ? 'textarea' : 'text' );
		return self::normalize( Settings::sanitize_field( $field, self::normalize( $value ) ) );
	}

	/** Same line endings and no outer white space, so unchanged textareas compare equal. */
	private static function normalize( $value ): string {
		$value = is_scalar( $value ) ? (string) $value : '';
		return trim( str_replace( array( "\r\n", "\r" ), "\n", $value ) );
	}
}
