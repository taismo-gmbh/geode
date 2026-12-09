<?php
/**
 * Visible breadcrumbs: template tag geode_breadcrumb(), shortcode [geode_breadcrumb], block "geode/breadcrumbs".
 * The trail is the same as the BreadcrumbList in the schema graph (Schema\Trail).
 *
 * Switching from Yoast: many themes call yoast_breadcrumb() or use [wpseo_breadcrumb]. If Yoast is not loaded,
 * GEODE provides both, so the breadcrumbs stay visible. The markup matches Yoast's (span, breadcrumb_last),
 * so theme CSS keeps working. Yoast's breadcrumb settings are imported (empty GEODE settings only).
 *
 * @package Geode
 */

namespace Geode\Modules\Breadcrumbs;

use Geode\Core\Module;
use Geode\Core\Settings;
use Geode\Core\Store;
use Geode\Modules\Schema\Context;
use Geode\Modules\Schema\Trail;

defined( 'ABSPATH' ) || exit;

final class Breadcrumbs extends Module {

	const ID = 'breadcrumbs';

	/** Yoast option (wpseo_titles) => GEODE setting. */
	const YOAST_MAP = array(
		'breadcrumbs-sep'               => 'separator',
		'breadcrumbs-home'              => 'home',
		'breadcrumbs-prefix'            => 'prefix',
		'breadcrumbs-archiveprefix'     => 'archive_prefix',
		'breadcrumbs-searchprefix'      => 'search_prefix',
		'breadcrumbs-404crumb'          => 'crumb_404',
		'breadcrumbs-boldlast'          => 'bold_last',
		'breadcrumbs-display-blog-page' => 'blog_page',
		'breadcrumbs-enable'            => 'theme_output',
	);

	public function id(): string {
		return self::ID;
	}

	public function label(): string {
		return __( 'Breadcrumbs', 'geode' );
	}

	public function description(): string {
		return __( 'Visible breadcrumbs as template tag, shortcode and block, with the same path as the structured data. Themes that call yoast_breadcrumb() keep working.', 'geode' );
	}

	public function register(): void {
		add_action( 'geode/import/yoast/settings', array( __CLASS__, 'import_from_yoast' ), 10, 3 );
		add_filter( 'geode/schema/breadcrumb_home', array( __CLASS__, 'home_label' ) );
		add_filter( 'geode/breadcrumbs/show_blog_page', array( __CLASS__, 'show_blog_page' ) );
		require_once __DIR__ . '/functions.php';
		add_action( 'init', array( __CLASS__, 'init' ) );
	}

	public function settings_fields(): array {
		return array(
			array(
				'key'         => 'separator',
				'label'       => __( 'Separator', 'geode' ),
				'type'        => 'text',
				'default'     => "\u{00BB}",
				'description' => __( 'Between the entries, e.g. » or / or >.', 'geode' ),
			),
			array(
				'key'     => 'home',
				'label'   => __( 'Name of the home page', 'geode' ),
				'type'    => 'text',
				'default' => __( 'Home', 'geode' ),
			),
			array(
				'key'         => 'prefix',
				'label'       => __( 'Text before the path', 'geode' ),
				'type'        => 'text',
				'default'     => '',
				'description' => __( 'For example "You are here:". Empty: no text.', 'geode' ),
			),
			array(
				'key'     => 'archive_prefix',
				'label'   => __( 'Prefix for author and date archives', 'geode' ),
				'type'    => 'text',
				'default' => __( 'Archives for', 'geode' ),
			),
			array(
				'key'     => 'search_prefix',
				'label'   => __( 'Prefix for search results', 'geode' ),
				'type'    => 'text',
				'default' => __( 'You searched for', 'geode' ),
			),
			array(
				'key'     => 'crumb_404',
				'label'   => __( 'Entry on the 404 page', 'geode' ),
				'type'    => 'text',
				'default' => __( 'Error 404: Page not found', 'geode' ),
			),
			array(
				'key'     => 'blog_page',
				'label'   => __( 'Show the posts page in the path of posts', 'geode' ),
				'type'    => 'checkbox',
				'default' => true,
			),
			array(
				'key'     => 'bold_last',
				'label'   => __( 'Last entry in bold', 'geode' ),
				'type'    => 'checkbox',
				'default' => false,
			),
			array(
				'key'         => 'theme_output',
				'label'       => __( 'Output for yoast_breadcrumb() in themes', 'geode' ),
				'type'        => 'checkbox',
				'default'     => true,
				'description' => __( 'Only when Yoast SEO is not active. Imported from Yoast: off if breadcrumbs were switched off there.', 'geode' ),
			),
		);
	}

	public function post_fields(): array {
		return array(
			array(
				'key'         => Trail::TITLE_META,
				'label'       => __( 'Breadcrumb title', 'geode' ),
				'type'        => 'text',
				'section'     => 'advanced',
				'description' => __( 'Shorter name of this page in breadcrumbs and in the structured data. Empty: the title.', 'geode' ),
			),
		);
	}

	/* ------------------------------------------------------------------
	 * Hooks
	 * ------------------------------------------------------------------ */

	public static function init(): void {
		add_shortcode( 'geode_breadcrumb', array( __CLASS__, 'shortcode' ) );
		if ( ! defined( 'WPSEO_VERSION' ) && ! shortcode_exists( 'wpseo_breadcrumb' ) ) {
			add_shortcode( 'wpseo_breadcrumb', array( __CLASS__, 'shortcode' ) );
		}
		if ( function_exists( 'register_block_type' ) ) {
			wp_register_script(
				'geode-breadcrumbs-block',
				GEODE_URL . 'assets/breadcrumbs-block.js',
				array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-server-side-render', 'wp-i18n' ),
				GEODE_VERSION,
				true
			);
			wp_set_script_translations( 'geode-breadcrumbs-block', 'geode', GEODE_DIR . 'languages' );
			register_block_type(
				'geode/breadcrumbs',
				array(
					'api_version'     => 3,
					'title'           => __( 'Breadcrumbs (GEODE)', 'geode' ),
					'category'        => 'theme',
					'editor_script'   => 'geode-breadcrumbs-block',
					'render_callback' => array( __CLASS__, 'render_block' ),
					'supports'        => array( 'html' => false ),
				)
			);
		}
	}

	/** Home label for the schema trail, so both trails use the same name. */
	public static function home_label( $label ): string {
		$home = trim( (string) self::opt( 'home' ) );
		return '' !== $home ? $home : (string) $label;
	}

	public static function show_blog_page( $show ): bool {
		return (bool) self::opt( 'blog_page' );
	}

	/** Whether yoast_breadcrumb() (provided by GEODE) prints anything. */
	public static function theme_output(): bool {
		return (bool) self::opt( 'theme_output' );
	}

	/** @param array|string $atts Shortcode attributes (unused). */
	public static function shortcode( $atts = array() ): string {
		return self::render();
	}

	/** Block output; in the editor preview a sample path, because the editor has no page context. */
	public static function render_block( $attributes = array() ): string {
		$wrap_open  = '<nav class="geode-breadcrumbs" aria-label="' . esc_attr__( 'Breadcrumb', 'geode' ) . '">';
		$wrap_close = '</nav>';
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return self::markup(
				array(
					array(
						'name' => self::home_label( __( 'Home', 'geode' ) ),
						'url'  => home_url( '/' ),
					),
					array(
						'name' => __( 'Parent page', 'geode' ),
						'url'  => home_url( '/' ),
					),
					array(
						'name' => __( 'This page', 'geode' ),
						'url'  => '',
					),
				),
				$wrap_open,
				$wrap_close
			);
		}
		return self::render( $wrap_open, $wrap_close );
	}

	/* ------------------------------------------------------------------
	 * Output
	 * ------------------------------------------------------------------ */

	/**
	 * Breadcrumb HTML for the current request. $before and $after come from the theme (like Yoast).
	 *
	 * @param string $before HTML before the breadcrumb.
	 * @param string $after  HTML after the breadcrumb.
	 */
	public static function render( string $before = '', string $after = '' ): string {
		return self::markup( self::crumbs(), $before, $after );
	}

	/** Entries ( name, url ) for the current request. */
	public static function crumbs(): array {
		$home = array(
			'name' => self::home_label( __( 'Home', 'geode' ) ),
			'url'  => home_url( '/' ),
		);
		if ( is_front_page() ) {
			return array( $home );
		}
		if ( is_search() ) {
			return array(
				$home,
				array(
					'name' => trim( self::opt( 'search_prefix' ) . ' "' . get_search_query( false ) . '"' ),
					'url'  => '',
				),
			);
		}
		if ( is_404() ) {
			return array(
				$home,
				array(
					'name' => (string) self::opt( 'crumb_404' ),
					'url'  => '',
				),
			);
		}
		$context = Context::from_query();
		$items   = Trail::items( $context );
		if ( ! $items ) {
			return array( $home );
		}
		$type   = (string) ( $context['type'] ?? '' );
		$prefix = trim( (string) self::opt( 'archive_prefix' ) );
		$last   = count( $items ) - 1;
		if ( '' !== $prefix && in_array( $type, array( 'author', 'date' ), true ) ) {
			$items[ $last ]['name'] = $prefix . ' ' . $items[ $last ]['name'];
		}
		return $items;
	}

	/**
	 * @param array  $crumbs Entries ( name, url ); the last one is the current page.
	 * @param string $before HTML before.
	 * @param string $after  HTML after.
	 */
	private static function markup( array $crumbs, string $before, string $after ): string {
		if ( ! $crumbs ) {
			return '';
		}
		$last  = count( $crumbs ) - 1;
		$tag   = self::opt( 'bold_last' ) ? 'strong' : 'span';
		$parts = array();
		foreach ( array_values( $crumbs ) as $i => $crumb ) {
			$name = esc_html( (string) $crumb['name'] );
			if ( $i === $last ) {
				$parts[] = '<' . $tag . ' class="breadcrumb_last" aria-current="page">' . $name . '</' . $tag . '>';
			} elseif ( '' !== (string) $crumb['url'] ) {
				$parts[] = '<span><a href="' . esc_url( (string) $crumb['url'] ) . '">' . $name . '</a></span>';
			} else {
				$parts[] = '<span>' . $name . '</span>';
			}
		}
		$prefix = trim( (string) self::opt( 'prefix' ) );
		$html   = '<span class="geode-breadcrumb">' . ( '' !== $prefix ? esc_html( $prefix ) . ' ' : '' )
			. implode( ' ' . esc_html( (string) self::opt( 'separator' ) ) . ' ', $parts ) . '</span>';
		return $before . $html . $after;
	}

	/** Setting with its default from settings_fields(). */
	private static function opt( string $key ) {
		static $defaults = null;
		if ( null === $defaults ) {
			$defaults = array();
			foreach ( ( new self() )->settings_fields() as $field ) {
				$defaults[ $field['key'] ] = $field['default'] ?? '';
			}
		}
		return Settings::get( self::ID, $key, $defaults[ $key ] ?? '' );
	}

	/* ------------------------------------------------------------------
	 * Yoast import (called from Yoast\Importer via hook)
	 * ------------------------------------------------------------------ */

	/**
	 * Takes over Yoast's breadcrumb settings where GEODE has none stored yet.
	 *
	 * @param mixed $wpseo_titles Option wpseo_titles.
	 * @param mixed $wpseo        Option wpseo (unused).
	 * @param mixed $wpseo_social Option wpseo_social (unused).
	 */
	public static function import_from_yoast( $wpseo_titles = array(), $wpseo = array(), $wpseo_social = array() ): void {
		if ( ! is_array( $wpseo_titles ) ) {
			return;
		}
		$stored = Settings::module( self::ID );
		foreach ( self::YOAST_MAP as $yoast_key => $geode_key ) {
			if ( array_key_exists( $geode_key, $stored ) || ! array_key_exists( $yoast_key, $wpseo_titles ) ) {
				continue;
			}
			$value = $wpseo_titles[ $yoast_key ];
			if ( in_array( $geode_key, array( 'bold_last', 'blog_page', 'theme_output' ), true ) ) {
				$value = (bool) $value;
				// Yoast also prints breadcrumbs when the theme declares support, even with the setting off.
				if ( 'theme_output' === $geode_key && ! $value && current_theme_supports( 'yoast-seo-breadcrumbs' ) ) {
					$value = true;
				}
			} else {
				$value = trim( html_entity_decode( wp_strip_all_tags( (string) $value ), ENT_QUOTES, 'UTF-8' ) );
				if ( '' === $value && 'prefix' !== $geode_key ) {
					continue;
				}
			}
			Store::set_setting( self::ID, $geode_key, $value, 'import' );
		}
	}
}
