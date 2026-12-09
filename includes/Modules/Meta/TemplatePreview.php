<?php
/**
 * Search result preview under every title/description template on the "Titles & meta" page.
 * Each preview uses a real example from the site (latest post of the type, busiest term, an author)
 * and updates live while the template is typed. Without JavaScript the page works as before.
 *
 * @package Geode
 */

namespace Geode\Modules\Meta;

use Geode\Core\PageRole;
use Geode\Core\PostFields;

defined( 'ABSPATH' ) || exit;

final class TemplatePreview {

	public static function init(): void {
		add_action( 'geode/settings_form/after', array( __CLASS__, 'render' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	/** The previews are built by assets/template-preview.js, on the "Titles & meta" page. */
	public static function enqueue( $hook ): void {
		if ( false === strpos( (string) $hook, '_page_' . \Geode\Admin\Admin::SLUG . '-' . Meta::ID ) ) {
			return;
		}
		wp_enqueue_script( 'geode-template-preview', GEODE_URL . 'assets/template-preview.js', array(), GEODE_VERSION, true );
	}

	/**
	 * @param \Geode\Core\Module $module Module whose settings form was printed.
	 */
	public static function render( $module ): void {
		if ( ! $module instanceof Meta ) {
			return;
		}
		$defaults = array();
		foreach ( $module->settings_fields() as $field ) {
			$defaults[ $field['key'] ] = (string) ( $field['default'] ?? '' );
		}
		$globals = Resolver::global_vars();
		$data    = array(
			'vars'     => array(
				'sitename' => $globals['sitename'],
				'tagline'  => $globals['tagline'],
				'year'     => $globals['year'],
				'page'     => '',
			),
			'contexts' => self::contexts( $defaults ),
			'labels'   => array(
				'preview' => __( 'Preview', 'geode' ),
				'example' => __( 'Example', 'geode' ),
				'title'   => __( 'Title', 'geode' ),
				'desc'    => __( 'Description', 'geode' ),
				'noindex' => __( 'hidden from search engines (noindex)', 'geode' ),
				'nodesc'  => __( 'No description: search engines pick a text from the page.', 'geode' ),
			),
		);
		echo '<div id="geode-template-preview" hidden data-geode="' . esc_attr( (string) wp_json_encode( $data ) ) . '"></div>';
	}

	/**
	 * One entry per template pair: field keys, example URL, example variables and the automatic description.
	 */
	private static function contexts( array $defaults ): array {
		$contexts = array();
		$front    = 'page' === get_option( 'show_on_front' ) ? get_post( (int) get_option( 'page_on_front' ) ) : null;
		$globals  = Resolver::global_vars();

		$home = array(
			'title'        => 'title_home',
			'desc'         => 'desc_home',
			'defaultTitle' => $defaults['title_home'] ?? '',
			'url'          => home_url( '/' ),
			'example'      => $globals['sitename'],
			'vars'         => array( 'title' => $globals['sitename'] ),
			'autoDesc'     => $globals['tagline'],
		);
		if ( $front instanceof \WP_Post ) {
			$home['vars']     = Resolver::post_vars( $front, false, '%excerpt% %category%' );
			$home['fields']   = self::fields( $front, 'title_home', 'desc_home' );
			$home['autoDesc'] = Resolver::post_excerpt( $front );
			if ( '' === $home['autoDesc'] ) {
				$home['autoDesc'] = $globals['tagline'];
			}
		}
		$contexts[] = $home;

		foreach ( PostFields::post_types() as $type ) {
			$object  = get_post_type_object( $type );
			$name    = $object ? Resolver::plain( $object->labels->singular_name ) : $type;
			$recent = get_posts(
				array(
					'post_type'        => $type,
					'post_status'      => 'publish',
					'numberposts'      => 10,
					'has_password'     => false,
					'exclude'          => $front instanceof \WP_Post ? array( $front->ID ) : array(),
					'suppress_filters' => false,
				)
			);
			// A typical entry, not the imprint or a noindex page.
			$post = $recent ? $recent[0] : null;
			foreach ( $recent as $candidate ) {
				if ( ! Resolver::post_noindex( $candidate ) && ! in_array( PageRole::of( $candidate ), array( 'legal', 'utility' ), true ) ) {
					$post = $candidate;
					break;
				}
			}
			$context = array(
				'title'        => 'title_pt_' . $type,
				'desc'         => 'desc_pt_' . $type,
				'noindex'      => 'noindex_pt_' . $type,
				'defaultTitle' => $defaults[ 'title_pt_' . $type ] ?? Resolver::DEFAULT_TITLE,
			);
			if ( $post instanceof \WP_Post ) {
				$context['url']      = (string) get_permalink( $post );
				$context['example']  = Resolver::plain( $post->post_title );
				$context['vars']     = Resolver::post_vars( $post, false, '%excerpt% %category%' );
				$context['fields']   = self::fields( $post, 'title_pt_' . $type, 'desc_pt_' . $type );
				$context['autoDesc'] = Resolver::post_excerpt( $post );
			} else {
				/* translators: %s: post type name */
				$label               = sprintf( __( 'Example %s', 'geode' ), $name );
				$context['url']      = home_url( '/' . sanitize_title( $label ) . '/' );
				$context['example']  = $label;
				$context['vars']     = array(
					'title'     => $label,
					'post_type' => $name,
					'author'    => Resolver::plain( wp_get_current_user()->display_name ),
					'date'      => Resolver::plain( wp_date( (string) get_option( 'date_format' ) ) ),
				);
				$context['autoDesc'] = '';
			}
			$contexts[] = $context;

			if ( $object && ! empty( $object->has_archive ) ) {
				$label      = Resolver::plain( $object->labels->name );
				$contexts[] = array(
					'title'        => 'title_ptarchive_' . $type,
					'desc'         => 'desc_ptarchive_' . $type,
					'defaultTitle' => $defaults[ 'title_ptarchive_' . $type ] ?? Resolver::DEFAULT_TITLE,
					'url'          => (string) get_post_type_archive_link( $type ),
					'example'      => $label,
					'vars'         => array(
						'title'     => $label,
						'post_type' => $label,
						'excerpt'   => Resolver::truncate( Resolver::plain( $object->description ) ),
					),
					'autoDesc'     => Resolver::truncate( Resolver::plain( $object->description ) ),
				);
			}
		}

		foreach ( TermFields::taxonomies() as $taxonomy ) {
			$terms = get_terms(
				array(
					'taxonomy'   => $taxonomy,
					'number'     => 1,
					'orderby'    => 'count',
					'order'      => 'DESC',
					'hide_empty' => true,
				)
			);
			$term  = is_array( $terms ) && $terms ? $terms[0] : null;
			if ( ! $term instanceof \WP_Term ) {
				continue;
			}
			$link       = get_term_link( $term );
			$contexts[] = array(
				'title'        => 'title_tax_' . $taxonomy,
				'desc'         => 'desc_tax_' . $taxonomy,
				'noindex'      => 'noindex_tax_' . $taxonomy,
				'defaultTitle' => $defaults[ 'title_tax_' . $taxonomy ] ?? '',
				'url'          => is_wp_error( $link ) ? '' : (string) $link,
				'example'      => Resolver::plain( $term->name ),
				'vars'         => Resolver::term_vars( $term, false, '%excerpt%' ),
				'autoDesc'     => Resolver::truncate( Resolver::plain( $term->description ) ),
			);
		}

		$authors = get_users(
			array(
				'has_published_posts' => PostFields::post_types(),
				'number'              => 1,
				'fields'              => array( 'ID', 'display_name' ),
			)
		);
		if ( $authors ) {
			$author     = $authors[0];
			$name       = Resolver::plain( $author->display_name );
			$bio        = Resolver::truncate( Resolver::plain( (string) get_the_author_meta( 'description', (int) $author->ID ) ) );
			$contexts[] = array(
				'title'        => 'title_author',
				'desc'         => 'desc_author',
				'noindex'      => 'noindex_author',
				'defaultTitle' => $defaults['title_author'] ?? '',
				'url'          => (string) get_author_posts_url( (int) $author->ID ),
				'example'      => $name,
				'vars'         => array(
					'title'   => $name,
					'author'  => $name,
					'excerpt' => $bio,
				),
				'autoDesc'     => $bio,
			);
		}

		$month      = Resolver::plain( wp_date( 'F Y' ) );
		$contexts[] = array(
			'title'        => 'title_date',
			'desc'         => 'desc_date',
			'noindex'      => 'noindex_date',
			'defaultTitle' => $defaults['title_date'] ?? '',
			'url'          => (string) get_month_link( (int) wp_date( 'Y' ), (int) wp_date( 'n' ) ),
			'example'      => $month,
			'vars'         => array(
				'title' => $month,
				'date'  => $month,
			),
			'autoDesc'     => '',
		);

		$search     = _x( 'example', 'search phrase in the preview', 'geode' );
		$contexts[] = array(
			'title'        => 'title_search',
			'desc'         => null,
			'alwaysNoindex' => true,
			'defaultTitle' => $defaults['title_search'] ?? '',
			'url'          => (string) get_search_link( $search ),
			'example'      => $search,
			'vars'         => array( 'search' => $search ),
			'autoDesc'     => '',
		);
		$contexts[] = array(
			'title'         => 'title_404',
			'desc'          => null,
			'alwaysNoindex' => true,
			'defaultTitle'  => $defaults['title_404'] ?? '',
			'url'           => home_url( '/' . _x( 'missing-page', 'example URL of a 404 page', 'geode' ) . '/' ),
			'example'       => '404',
			'vars'          => array(),
			'autoDesc'      => '',
		);
		return $contexts;
	}

	/**
	 * Values for %customfield(name)% in the preview of an example entry: fields its saved templates use, plus its
	 * public custom fields (CustomField::preview_values()). An object, so it stays a JSON object when empty.
	 */
	private static function fields( \WP_Post $post, string $title_key, string $desc_key ): object {
		return (object) CustomField::preview_values( $post, array( (string) Meta::option( $title_key ), (string) Meta::option( $desc_key ) ) );
	}
}
