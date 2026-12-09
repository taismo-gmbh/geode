<?php
/**
 * Small search result preview (title, URL, description) above the GEODE meta box fields,
 * with character counters. Updates live while typing; works without JavaScript, too.
 *
 * @package Geode
 */

namespace Geode\Modules\Meta;

use Geode\Core\Installer;
use Geode\Core\PostFields;

defined( 'ABSPATH' ) || exit;

final class SnippetPreview {

	public static function init(): void {
		add_action( 'geode/metabox/before', array( __CLASS__, 'render' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	/** Live update of the preview (assets/snippet-preview.js), on the edit screens that show the GEODE box. */
	public static function enqueue( $hook ): void {
		if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) || ! current_user_can( Installer::CAP_EDIT ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( (string) $screen->post_type, PostFields::post_types(), true ) ) {
			return;
		}
		// In the footer: the meta box with the preview and the fields exists when it runs.
		wp_enqueue_script( 'geode-snippet-preview', GEODE_URL . 'assets/snippet-preview.js', array(), GEODE_VERSION, true );
	}

	/**
	 * @param \WP_Post $post Post being edited.
	 */
	public static function render( $post ): void {
		if ( ! $post instanceof \WP_Post ) {
			return;
		}
		$vars = array_merge(
			Resolver::global_vars(),
			array(
				'term' => '',
				'page' => '',
			),
			Resolver::post_vars( $post, false, '%excerpt% %category%' )
		);
		$front = Resolver::is_static_front( $post );
		$data  = array(
			'autoTitle' => Resolver::post_title( $post, false, false ),
			'autoDesc'  => Resolver::post_description( $post, false, false ),
			'sep'       => Resolver::separator(),
			'vars'      => $vars,
			// Values for %customfield(name)%: fields the saved values and templates use, plus public custom fields.
			'fields'    => (object) CustomField::preview_values(
				$post,
				array(
					(string) get_post_meta( $post->ID, '_geode_title', true ),
					(string) get_post_meta( $post->ID, '_geode_description', true ),
					(string) Meta::option( $front ? 'title_home' : 'title_pt_' . $post->post_type ),
					(string) Meta::option( $front ? 'desc_home' : 'desc_pt_' . $post->post_type ),
				)
			),
		);
		$title       = Resolver::post_title( $post, true, false );
		$description = Resolver::post_description( $post, true, false );

		echo '<div id="geode-snippet" data-geode="' . esc_attr( (string) wp_json_encode( $data ) ) . '" style="border:1px solid #dcdcde;background:#fff;padding:10px 12px;margin:0 0 10px;max-width:640px">';
		echo '<div style="font-size:12px;color:#50575e;margin-bottom:4px">' . esc_html__( 'Search result preview', 'geode' );
		if ( Resolver::post_noindex( $post ) ) {
			echo ' &middot; <strong style="color:#b32d2e">' . esc_html__( 'hidden from search engines (noindex)', 'geode' ) . '</strong>';
		}
		echo '</div>';
		echo '<div style="color:#202124;font-size:13px;word-break:break-all">' . esc_html( (string) get_permalink( $post ) ) . '</div>';
		echo '<div class="geode-snippet-title" style="color:#1a0dab;font-size:18px;line-height:1.3;margin:2px 0">' . esc_html( $title ) . '</div>';
		echo '<div class="geode-snippet-desc" style="color:#4d5156;font-size:13px;line-height:1.5">' . esc_html( $description ) . '</div>';
		echo '<div style="font-size:11px;color:#50575e;margin-top:6px">';
		echo esc_html__( 'Title', 'geode' ) . ': <span class="geode-count-title">' . (int) mb_strlen( $title ) . '</span> / 60 &middot; ';
		echo esc_html__( 'Description', 'geode' ) . ': <span class="geode-count-desc">' . (int) mb_strlen( $description ) . '</span> / 155';
		echo '</div></div>';
	}
}
