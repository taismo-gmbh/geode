<?php
/**
 * Admin menu: overview (first steps of the Tools module, modules, link to AI access), one settings page per module,
 * the change log with undo (History, since 1.4.0) and the page AI access (AiAccess). Modules only declare fields;
 * rendering, saving and logging happen here. Agents read and undo the same log with geode/list-changes and
 * geode/revert-change.
 *
 * @package Geode
 */

namespace Geode\Admin;

use Geode\Core\Installer;
use Geode\Core\Plugin;
use Geode\Core\Settings;
use Geode\Core\Store;

defined( 'ABSPATH' ) || exit;

final class Admin {

	const SLUG = 'geode';

	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_geode_save', array( __CLASS__, 'handle_save' ) );
		History::init();
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( GEODE_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/** True on the screens of the GEODE menu (overview and module pages). */
	public static function is_geode_screen( $hook ): bool {
		// toplevel_page_geode (overview) and geode_page_geode-<module> (module pages).
		return false !== strpos( (string) $hook, '_page_' . self::SLUG );
	}

	/**
	 * Scripts and styles of the GEODE pages: media library for "media" fields, assets/admin.js (media button,
	 * confirmations, repeatable blocks, row switches, robots.txt buttons, link check) and assets/admin.css.
	 */
	public static function enqueue( $hook ): void {
		if ( ! self::is_geode_screen( $hook ) ) {
			return;
		}
		wp_enqueue_media();
		wp_enqueue_style( 'geode-admin', GEODE_URL . 'assets/admin.css', array(), GEODE_VERSION );
		wp_enqueue_script( 'geode-admin', GEODE_URL . 'assets/admin.js', array(), GEODE_VERSION, true );
	}

	public static function menu(): void {
		add_menu_page(
			'GEODE',
			'GEODE',
			Installer::CAP_MANAGE,
			self::SLUG,
			array( __CLASS__, 'render_overview' ),
			self::menu_icon(),
			80
		);
		add_submenu_page( self::SLUG, __( 'Overview', 'geode' ), __( 'Overview', 'geode' ), Installer::CAP_MANAGE, self::SLUG, array( __CLASS__, 'render_overview' ) );

		foreach ( Plugin::instance()->active_modules() as $id => $module ) {
			$has_page = ! empty( $module->settings_fields() ) || method_exists( $module, 'render_admin_page' ) && self::has_custom_page( $module );
			if ( ! $has_page || $module->hidden() ) {
				continue;
			}
			add_submenu_page(
				self::SLUG,
				$module->label(),
				$module->label(),
				$module->admin_capability(),
				self::SLUG . '-' . $id,
				static function () use ( $module ) {
					self::render_module_page( $module );
				}
			);
		}
		// Change log and AI access are part of the core, not modules: always the last entries.
		History::add_page();
		AiAccess::add_page();
	}

	/** A module has a custom page if it overrides render_admin_page(). */
	private static function has_custom_page( $module ): bool {
		$method = new \ReflectionMethod( $module, 'render_admin_page' );
		return \Geode\Core\Module::class !== $method->getDeclaringClass()->getName();
	}

	private static function menu_icon(): string {
		$file = GEODE_DIR . 'assets/menu-icon.svg';
		if ( is_readable( $file ) ) {
			return 'data:image/svg+xml;base64,' . base64_encode( (string) file_get_contents( $file ) ); // phpcs:ignore
		}
		return 'dashicons-chart-area';
	}

	public static function action_links( array $links ): array {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ) . '">' . esc_html__( 'Settings', 'geode' ) . '</a>' );
		return $links;
	}

	public static function render_overview(): void {
		if ( ! current_user_can( Installer::CAP_MANAGE ) ) {
			return;
		}
		$plugin = Plugin::instance();
		echo '<div class="wrap geode-wrap"><h1>GEODE <span style="font-weight:400;opacity:.7">SEO &amp; GEO by taismo</span></h1>';
		self::notices();

		/** Top of the overview, e.g. the first steps of the Tools module while they are open. */
		do_action( 'geode/overview/top' );

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'geode_save' );
		echo '<input type="hidden" name="action" value="geode_save" /><input type="hidden" name="geode_page" value="overview" />';

		echo '<h2>' . esc_html__( 'Modules', 'geode' ) . '</h2><table class="widefat striped" style="max-width:900px"><tbody>';
		foreach ( $plugin->modules() as $id => $module ) {
			if ( $module->hidden() ) {
				continue;
			}
			$checked = $plugin->is_active( $id );
			echo '<tr><td style="width:40px"><input type="hidden" name="geode_modules[' . esc_attr( $id ) . ']" value="0" />';
			echo '<input type="checkbox" id="geode-mod-' . esc_attr( $id ) . '" name="geode_modules[' . esc_attr( $id ) . ']" value="1" ' . checked( $checked, true, false ) . ' /></td>';
			echo '<td><label for="geode-mod-' . esc_attr( $id ) . '"><strong>' . esc_html( $module->label() ) . '</strong></label><br /><span class="description">' . esc_html( $module->description() ) . '</span></td></tr>';
		}
		echo '</tbody></table>';
		submit_button();
		echo '</form>';

		/** Further sections of the overview, e.g. data taken over from other SEO plugins. */
		do_action( 'geode/overview' );
		echo '<p class="geode-ai-link">' . esc_html__( 'Optional: connect AI agents such as Claude Code to GEODE.', 'geode' ) . ' <a href="' . esc_url( AiAccess::url() ) . '">' . esc_html__( 'Set up AI access', 'geode' ) . '</a></p>';
		echo '</div>';
	}

	private static function render_module_page( $module ): void {
		if ( ! current_user_can( $module->admin_capability() ) ) {
			return;
		}
		echo '<div class="wrap geode-wrap"><h1>' . esc_html( $module->label() ) . '</h1>';
		self::notices();
		if ( $module->description() ) {
			echo '<p>' . esc_html( $module->description() ) . '</p>';
		}
		if ( self::has_custom_page( $module ) ) {
			$module->render_admin_page();
			echo '</div>';
			return;
		}
		self::render_settings_form( $module );
		echo '</div>';
	}

	/** Generic settings form for a module's settings_fields(). Usable from custom pages, too. */
	public static function render_settings_form( $module ): void {
		$fields = $module->settings_fields();
		if ( ! $fields || ! current_user_can( Installer::CAP_MANAGE ) ) {
			return;
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'geode_save' );
		echo '<input type="hidden" name="action" value="geode_save" /><input type="hidden" name="geode_page" value="' . esc_attr( $module->id() ) . '" />';
		echo '<table class="form-table" role="presentation"><tbody>';
		self::render_field_rows( $module->id(), $fields );
		echo '</tbody></table>';
		submit_button();
		echo '</form>';
		/** Modules add previews or scripts for their settings form here. */
		do_action( 'geode/settings_form/after', $module );
	}

	/**
	 * Table rows (label, input, description) for settings fields of a module, as in the generic settings form. For custom
	 * pages that group fields under headings (e.g. Connections); the caller prints the table around them.
	 *
	 * @param string                  $module_id Module id (setting group).
	 * @param array<int|string,array> $fields    Field definitions in display order.
	 * @param array<string,string>    $show_for  Field key => value of a select (row attribute data-geode-show, assets/admin.js).
	 */
	public static function render_field_rows( string $module_id, array $fields, array $show_for = array() ): void {
		foreach ( $fields as $field ) {
			$key   = $field['key'];
			$value = Settings::get( $module_id, $key, $field['default'] ?? null );
			$name  = 'geode_settings[' . $key . ']';
			$id    = 'geode-' . $module_id . '-' . $key;
			$attr  = isset( $show_for[ $key ] ) ? ' data-geode-show="' . esc_attr( $show_for[ $key ] ) . '"' : '';
			echo '<tr' . $attr . '><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $field['label'] ?? $key ) . '</label></th><td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $attr is escaped above.
			self::render_input( $field, $name, $id, $value );
			if ( ! empty( $field['description'] ) ) {
				echo '<p class="description">' . wp_kses_post( $field['description'] ) . '</p>';
			}
			echo '</td></tr>';
		}
	}

	/** Render one input. Shared with the meta box. */
	public static function render_input( array $field, string $name, string $id, $value ): void {
		$type        = $field['type'] ?? 'text';
		$placeholder = isset( $field['placeholder'] ) ? ' placeholder="' . esc_attr( $field['placeholder'] ) . '"' : '';
		switch ( $type ) {
			case 'checkbox':
				echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="0" />';
				echo '<input type="checkbox" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="1" ' . checked( (bool) $value, true, false ) . ' />';
				break;
			case 'textarea':
			case 'raw':
			case 'json':
			case 'list':
			case 'url_list':
				if ( in_array( $type, array( 'list', 'url_list' ), true ) && is_array( $value ) ) {
					$value = implode( "\n", $value );
				}
				$rows = 'raw' === $type || 'json' === $type ? 10 : 4;
				echo '<textarea id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" rows="' . (int) $rows . '" class="large-text' . ( 'textarea' === $type ? '' : ' code' ) . '"' . $placeholder . '>' . esc_textarea( (string) $value ) . '</textarea>'; // phpcs:ignore
				break;
			case 'select':
				echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '">';
				foreach ( (array) ( $field['options'] ?? array() ) as $option_value => $option_label ) {
					echo '<option value="' . esc_attr( (string) $option_value ) . '" ' . selected( (string) $value, (string) $option_value, false ) . '>' . esc_html( $option_label ) . '</option>';
				}
				echo '</select>';
				break;
			case 'media':
				// URL field plus a button for the media library (script: assets/admin.js).
				echo '<input type="url" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '" class="regular-text"' . $placeholder . ' /> '; // phpcs:ignore
				echo '<button type="button" class="button geode-media-button" data-target="' . esc_attr( $id ) . '" data-title="' . esc_attr( (string) ( $field['label'] ?? '' ) ) . '">' . esc_html__( 'Select from media library', 'geode' ) . '</button>';
				echo '<br /><img id="' . esc_attr( $id ) . '-preview" src="' . esc_url( (string) $value ) . '" alt="" style="max-height:60px;max-width:240px;margin-top:6px"' . ( '' === (string) $value ? ' hidden' : '' ) . ' />';
				break;
			default:
				$html_type = in_array( $type, array( 'url', 'email', 'number' ), true ) ? $type : 'text';
				echo '<input type="' . esc_attr( $html_type ) . '" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '" class="regular-text"' . $placeholder . ' />'; // phpcs:ignore
		}
	}

	public static function handle_save(): void {
		if ( ! current_user_can( Installer::CAP_MANAGE ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'geode' ) );
		}
		check_admin_referer( 'geode_save' );
		$page = isset( $_POST['geode_page'] ) ? sanitize_key( wp_unslash( $_POST['geode_page'] ) ) : '';

		if ( 'overview' === $page ) {
			// Module switches: module id => "0" or "1".
			$modules = isset( $_POST['geode_modules'] ) && is_array( $_POST['geode_modules'] ) ? array_map( 'sanitize_key', wp_unslash( $_POST['geode_modules'] ) ) : array();
			foreach ( Plugin::instance()->modules() as $id => $module ) {
				if ( array_key_exists( $id, $modules ) ) {
					Store::set_setting( 'modules', $id, '1' === $modules[ $id ], 'ui' );
				}
			}
			// The new module set is only loaded on the next request: run setup and flush rewrite rules there.
			Installer::request_setup();
			self::redirect_back( self::SLUG );
		}

		$module = Plugin::instance()->module( $page );
		if ( $module ) {
			foreach ( $module->settings_fields() as $field ) {
				$key = $field['key'];
				if ( ! isset( $_POST['geode_settings'][ $key ] ) ) {
					continue;
				}
				if ( 'raw' === ( $field['type'] ?? '' ) && ! current_user_can( 'unfiltered_html' ) ) {
					continue;
				}
				// Each value is sanitized when it is read, by the type of its field (Settings::sanitize_field()).
				$clean = Settings::sanitize_field( $field, wp_unslash( $_POST['geode_settings'][ $key ] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized by Settings::sanitize_field() according to the field type.
				Store::set_setting( $module->id(), $key, $clean, 'ui' );
			}
			do_action( 'geode/settings_saved', $module->id() );
			self::redirect_back( self::SLUG . '-' . $module->id() );
		}
		self::redirect_back( self::SLUG );
	}

	/** Back to the page the form came from (keeps tabs), else to the module page. */
	private static function redirect_back( string $page ): void {
		$target  = admin_url( 'admin.php?page=' . $page );
		$referer = wp_get_referer();
		if ( $referer && false !== strpos( $referer, 'page=' . $page ) ) {
			$target = remove_query_arg( 'geode_saved', $referer );
		}
		wp_safe_redirect( add_query_arg( 'geode_saved', 1, $target ) );
		exit;
	}

	/**
	 * Error message for the next GEODE page this user opens. Kept per user in a transient, so no text
	 * travels in the URL (a crafted link cannot show its own message in the admin area).
	 */
	public static function flash_error( string $message ): void {
		set_transient( 'geode_admin_error_' . get_current_user_id(), sanitize_text_field( $message ), 5 * MINUTE_IN_SECONDS );
	}

	private static function notices(): void {
		if ( isset( $_GET['geode_saved'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only shows "Saved." after a redirect, changes nothing.
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Saved.', 'geode' ) . '</p></div>';
		}
		$key   = 'geode_admin_error_' . get_current_user_id();
		$error = get_transient( $key );
		if ( is_string( $error ) && '' !== $error ) {
			delete_transient( $key );
			echo '<div class="notice notice-error"><p>' . esc_html( $error ) . '</p></div>';
		}
	}
}
