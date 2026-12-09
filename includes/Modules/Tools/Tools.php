<?php
/**
 * Tools (like Yoast SEO Free's tools and first-time configuration):
 * - First steps: checklist with status and links. At the top of the GEODE overview while not every point is done,
 *   until it is hidden for the site (option geode_setup_hidden); always on Tools > First steps. After activation one
 *   notice on the plugins screen (not on the dashboard) points to it, until it was seen or the notice was hidden.
 * - Back up and transfer: export all GEODE settings as JSON, import them on another site (known fields only,
 *   sanitized like the settings forms, logged with source "import").
 * - File editor: .htaccess and a physical robots.txt, backup before saving, automatic rollback of .htaccess
 *   if the home page no longer answers. Respects DISALLOW_FILE_EDIT; not on multisite sub-sites.
 *
 * @package Geode
 */

namespace Geode\Modules\Tools;

use Geode\Core\Installer;
use Geode\Core\Module;
use Geode\Core\Plugin;
use Geode\Core\Settings;
use Geode\Core\Store;

defined( 'ABSPATH' ) || exit;

final class Tools extends Module {

	const ID         = 'tools';
	const SEEN_META  = 'geode_setup_seen';
	const HIDDEN_OPT = 'geode_setup_hidden';
	const BACKUP_OPT = 'geode_file_backup_';
	const MAX_BYTES  = 204800;

	public function id(): string {
		return self::ID;
	}

	public function label(): string {
		return __( 'Tools', 'geode' );
	}

	public function description(): string {
		return __( 'First steps, backup and transfer of the settings, file editor for .htaccess and robots.txt.', 'geode' );
	}

	public function register(): void {
		if ( ! is_admin() ) {
			return;
		}
		add_action( 'admin_notices', array( __CLASS__, 'setup_notice' ) );
		add_action( 'geode/overview/top', array( __CLASS__, 'overview_steps' ) );
		foreach ( array( 'export', 'import', 'save_file', 'restore_file', 'hide_setup', 'steps' ) as $action ) {
			add_action( 'admin_post_geode_tools_' . $action, array( __CLASS__, 'handle_' . $action ) );
		}
	}

	public function render_admin_page(): bool {
		$tabs = array(
			'setup'    => __( 'First steps', 'geode' ),
			'transfer' => __( 'Back up and transfer', 'geode' ),
			'files'    => __( 'File editor', 'geode' ),
		);
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'setup'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- tab switch, changes nothing.
		$tab  = isset( $tabs[ $tab ] ) ? $tab : 'setup';
		self::flash_notices();
		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $key => $label ) {
			echo '<a class="nav-tab' . ( $key === $tab ? ' nav-tab-active' : '' ) . '" href="' . esc_url( self::url( array( 'tab' => $key ) ) ) . '">' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';
		if ( 'setup' === $tab ) {
			update_user_meta( get_current_user_id(), self::SEEN_META, 1 );
			self::render_setup();
		} elseif ( 'transfer' === $tab ) {
			self::render_transfer();
		} else {
			self::render_files();
		}
		return true;
	}

	/* ------------------------------------------------------------------
	 * First steps
	 * ------------------------------------------------------------------ */

	/**
	 * Notice on the plugins screen (where GEODE was just activated), until the first steps were seen once or the
	 * notice was hidden, and only while they are open. The GEODE overview shows the checklist itself. Never on the
	 * dashboard or other screens (guideline 11).
	 */
	public static function setup_notice(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'plugins' !== $screen->id || ! current_user_can( Installer::CAP_MANAGE ) ) {
			return;
		}
		if ( get_user_meta( get_current_user_id(), self::SEEN_META, true ) || ! self::steps_open() ) {
			return;
		}
		$hide = wp_nonce_url( admin_url( 'admin-post.php?action=geode_tools_hide_setup' ), 'geode_tools_hide_setup' );
		echo '<div class="notice notice-info"><p><strong>GEODE</strong> &middot; ' . esc_html__( 'Check the first steps: entity, profiles, verification and sitemap in a few minutes.', 'geode' ) . ' <a class="button button-primary" href="' . esc_url( admin_url( 'admin.php?page=geode' ) ) . '">' . esc_html__( 'First steps', 'geode' ) . '</a> <a href="' . esc_url( $hide ) . '">' . esc_html__( 'Hide', 'geode' ) . '</a></p></div>';
	}

	/** True if every point of the checklist is done. */
	public static function steps_done(): bool {
		foreach ( self::checklist() as $item ) {
			if ( 'good' !== $item['status'] ) {
				return false;
			}
		}
		return true;
	}

	/** The first steps belong on the overview: not every point done and not hidden for this site. */
	public static function steps_open(): bool {
		return ! get_option( self::HIDDEN_OPT ) && ! self::steps_done();
	}

	/** Top of the GEODE overview: the checklist while points are open, with "Hide" for this site. */
	public static function overview_steps(): void {
		if ( ! current_user_can( Installer::CAP_MANAGE ) || ! self::steps_open() ) {
			return;
		}
		update_user_meta( get_current_user_id(), self::SEEN_META, 1 );
		$items = self::checklist();
		$done  = count( wp_list_filter( $items, array( 'status' => 'good' ) ) );
		/* translators: 1: number of points done, 2: number of all points */
		$count = sprintf( __( '%1$d of %2$d done', 'geode' ), $done, count( $items ) );
		echo '<div class="geode-first-steps" id="geode-first-steps">';
		echo '<h2>' . esc_html__( 'First steps', 'geode' ) . ' <span class="geode-first-steps-count">' . esc_html( $count ) . '</span></h2>';
		self::render_checklist( $items );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'geode_tools_steps' );
		echo '<input type="hidden" name="action" value="geode_tools_steps" /><input type="hidden" name="geode_steps" value="hide" />';
		echo '<button type="submit" class="button">' . esc_html__( 'Hide', 'geode' ) . '</button> <span class="description">' . esc_html__( 'The first steps stay available under Tools > First steps.', 'geode' ) . '</span>';
		echo '</form></div>';
	}

	/** "Hide" on the overview (hide) and "Show on the overview again" on the Tools page (show), stored for the site. */
	public static function handle_steps(): void {
		self::guard();
		check_admin_referer( 'geode_tools_steps' );
		$show = isset( $_POST['geode_steps'] ) && 'show' === sanitize_key( wp_unslash( $_POST['geode_steps'] ) );
		if ( $show ) {
			delete_option( self::HIDDEN_OPT );
		} else {
			update_option( self::HIDDEN_OPT, 1, false );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=geode' ) );
		exit;
	}

	/** "Hide" link of the notice: remember it for this user, back to where they came from. */
	public static function handle_hide_setup(): void {
		self::guard();
		check_admin_referer( 'geode_tools_hide_setup' );
		update_user_meta( get_current_user_id(), self::SEEN_META, 1 );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	/** @return array<int,array{status:string,label:string,text:string,link:string}> */
	public static function checklist(): array {
		$items  = array();
		$public = '0' !== (string) get_option( 'blog_public' );
		$items[] = array(
			'status' => $public ? 'good' : 'bad',
			'label'  => __( 'Search engines may index the site', 'geode' ),
			'text'   => $public ? __( 'Yes.', 'geode' ) : __( 'No: "Discourage search engines" is switched on under Settings > Reading.', 'geode' ),
			'link'   => admin_url( 'options-reading.php' ),
		);
		$others  = class_exists( '\Geode\Core\Conflicts' ) ? \Geode\Core\Conflicts::active() : array();
		$items[] = array(
			'status' => $others ? 'bad' : 'good',
			'label'  => __( 'Only one SEO plugin', 'geode' ),
			/* translators: %s: plugin names */
			'text'   => $others ? sprintf( __( 'Also active: %s. Two SEO plugins print titles and structured data twice.', 'geode' ), implode( ', ', wp_list_pluck( $others, 'name' ) ) ) : __( 'Yes.', 'geode' ),
			'link'   => admin_url( 'plugins.php' ),
		);
		$name    = trim( (string) Settings::get( 'schema', 'name', '' ) );
		$logo    = trim( (string) Settings::get( 'schema', 'logo', '' ) );
		$items[] = array(
			'status' => '' !== $name && '' !== $logo ? 'good' : 'ok',
			'label'  => __( 'Who is behind the site (organization or person, name, logo)', 'geode' ),
			'text'   => '' !== $name && '' !== $logo ? $name : __( 'Name or logo missing. Search engines and AI systems use them to recognize your brand.', 'geode' ),
			'link'   => admin_url( 'admin.php?page=geode-schema' ),
		);
		$profiles = (array) Settings::get( 'schema', 'same_as', array() );
		$items[]  = array(
			'status' => $profiles ? 'good' : 'ok',
			'label'  => __( 'Profiles (LinkedIn, Facebook, directories)', 'geode' ),
			/* translators: %d: number of profiles */
			'text'   => $profiles ? sprintf( _n( '%d profile.', '%d profiles.', count( $profiles ), 'geode' ), count( $profiles ) ) : __( 'None yet. Profiles connect your website with your brand elsewhere.', 'geode' ),
			'link'   => admin_url( 'admin.php?page=geode-schema' ),
		);
		$verified = '';
		foreach ( array( 'verify_google', 'verify_bing' ) as $key ) {
			if ( '' !== (string) Settings::get( 'connections', $key, '' ) ) {
				$verified = $key;
			}
		}
		$items[] = array(
			'status' => '' !== $verified ? 'good' : 'ok',
			'label'  => __( 'Google Search Console and Bing Webmaster Tools', 'geode' ),
			'text'   => '' !== $verified ? __( 'Verification code saved.', 'geode' ) : __( 'No verification code yet (not needed if the site is verified another way, e.g. via DNS).', 'geode' ),
			'link'   => admin_url( 'admin.php?page=geode-connections' ),
		);
		$sitemaps = Plugin::instance()->is_active( 'sitemaps' );
		$items[]  = array(
			'status' => $sitemaps ? 'good' : 'ok',
			'label'  => __( 'XML sitemap', 'geode' ),
			'text'   => $sitemaps ? home_url( '/sitemap_index.xml' ) . ' ' . __( '(submit it in the Search Console)', 'geode' ) : __( 'The sitemap module is switched off.', 'geode' ),
			'link'   => $sitemaps ? home_url( '/sitemap_index.xml' ) : admin_url( 'admin.php?page=geode' ),
		);
		if ( get_option( 'wpseo' ) || get_option( 'wpseo_titles' ) ) {
			$done    = class_exists( '\Geode\Modules\Yoast\Yoast' ) && \Geode\Modules\Yoast\Yoast::import_done();
			$items[] = array(
				'status' => $done ? 'good' : 'ok',
				'label'  => __( 'Data from Yoast SEO', 'geode' ),
				'text'   => $done ? __( 'Imported.', 'geode' ) : __( 'Found, not imported yet.', 'geode' ),
				'link'   => admin_url( 'admin.php?page=geode' ),
			);
		}
		// Rank Math has no import yet: a warning point while its data exists (module rankmath, always on).
		$rank_math = class_exists( '\Geode\Modules\RankMath\RankMath' ) ? \Geode\Modules\RankMath\RankMath::checklist_item() : null;
		if ( $rank_math ) {
			$items[] = $rank_math;
		}
		return $items;
	}

	private static function render_setup(): void {
		self::render_checklist( self::checklist() );
		if ( get_option( self::HIDDEN_OPT ) && ! self::steps_done() ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin-top:12px">';
			wp_nonce_field( 'geode_tools_steps' );
			echo '<input type="hidden" name="action" value="geode_tools_steps" /><input type="hidden" name="geode_steps" value="show" />';
			submit_button( __( 'Show on the overview again', 'geode' ), 'secondary', 'submit', false );
			echo '</form>';
		}
	}

	/** Intro and checklist table, shared by the overview and Tools > First steps. */
	public static function render_checklist( array $items ): void {
		echo '<p>' . esc_html__( 'GEODE works right after activation. These points decide whether search engines and AI systems understand your site correctly.', 'geode' ) . '</p>';
		echo '<table class="widefat striped" style="max-width:960px"><tbody>';
		foreach ( $items as $item ) {
			$mark = 'good' === $item['status'] ? '&#10003;' : ( 'bad' === $item['status'] ? '&#10007;' : '!' );
			$color = 'good' === $item['status'] ? '#2e7d32' : ( 'bad' === $item['status'] ? '#c62828' : '#e65100' );
			echo '<tr><td style="width:2em;font-weight:700;color:' . esc_attr( $color ) . '">' . $mark . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed HTML entity.
			echo '<td><strong>' . esc_html( $item['label'] ) . '</strong><br />' . esc_html( $item['text'] ) . '</td>';
			echo '<td style="width:8em"><a href="' . esc_url( $item['link'] ) . '">' . esc_html__( 'Open', 'geode' ) . '</a></td></tr>';
		}
		echo '</tbody></table>';
	}

	/* ------------------------------------------------------------------
	 * Back up and transfer
	 * ------------------------------------------------------------------ */

	private static function render_transfer(): void {
		echo '<h2>' . esc_html__( 'Export', 'geode' ) . '</h2><p>' . esc_html__( 'All GEODE settings as a JSON file: modules, templates, entity, robots.txt, redirects settings. Content of posts is not included.', 'geode' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'geode_tools_export' );
		echo '<input type="hidden" name="action" value="geode_tools_export" />';
		submit_button( __( 'Download settings', 'geode' ), 'secondary', 'submit', false );
		echo '</form>';

		echo '<h2>' . esc_html__( 'Import', 'geode' ) . '</h2><p>' . esc_html__( 'Paste the content of an exported file. Only known settings are taken over and checked like in the forms; every change is logged and can be undone.', 'geode' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'geode_tools_import' );
		echo '<input type="hidden" name="action" value="geode_tools_import" />';
		echo '<textarea name="geode_import" rows="10" class="large-text code" spellcheck="false"></textarea>';
		submit_button( __( 'Import settings', 'geode' ), 'primary', 'submit', false );
		echo '</form>';
	}

	/** Everything of the GEODE settings option, with a small header. */
	public static function export_data(): array {
		return array(
			'plugin'   => 'geode',
			'version'  => GEODE_VERSION,
			'exported' => gmdate( 'c' ),
			'site'     => home_url( '/' ),
			'settings' => Settings::all(),
		);
	}

	public static function handle_export(): void {
		self::guard();
		check_admin_referer( 'geode_tools_export' );
		$json = (string) wp_json_encode( self::export_data(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="geode-settings-' . gmdate( 'Y-m-d' ) . '.json"' );
		echo $json; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON download.
		exit;
	}

	/**
	 * Apply exported settings. Known fields are sanitized by their definition; the list settings of the
	 * schema module (persons, opening hours, additional nodes) are validated by their own cleaners, exactly
	 * as the schema forms and the ability geode/update-entity do. Anything else is skipped.
	 *
	 * @return array{applied:int,skipped:array<int,string>}
	 */
	public static function import_data( array $data ): array {
		$settings = isset( $data['settings'] ) && is_array( $data['settings'] ) ? $data['settings'] : array();
		$applied  = 0;
		$skipped  = array();
		$schema   = class_exists( '\Geode\Modules\Schema\Entity' ) ? \Geode\Modules\Schema\Entity::defaults() : array();
		foreach ( $settings as $module => $values ) {
			$module = (string) $module;
			if ( ! is_array( $values ) ) {
				continue;
			}
			foreach ( $values as $key => $value ) {
				$key = (string) $key;
				if ( 'modules' === $module ) {
					if ( Plugin::instance()->module( $key ) ) {
						$applied += Store::set_setting( 'modules', $key, (bool) $value, 'import' ) ? 1 : 0;
					} else {
						$skipped[] = $module . '.' . $key;
					}
					continue;
				}
				$field = Settings::field( $module, $key );
				if ( $field ) {
					$applied += Store::set_setting( $module, $key, Settings::sanitize_field( $field, $value ), 'import' ) ? 1 : 0;
				} elseif ( 'schema' === $module && array_key_exists( $key, $schema ) && is_array( $schema[ $key ] ) && is_array( $value ) ) {
					$clean = self::clean_schema_list( $key, $value );
					if ( null === $clean ) {
						$skipped[] = $module . '.' . $key;
						continue;
					}
					$applied += Store::set_setting( $module, $key, $clean, 'import' ) ? 1 : 0;
				} else {
					$skipped[] = $module . '.' . $key;
				}
			}
		}
		return array(
			'applied' => $applied,
			'skipped' => $skipped,
		);
	}

	/**
	 * A list setting of the schema module from an import, through the same cleaner as the schema forms.
	 *
	 * @return array|null Clean value, or null if the list is invalid.
	 */
	private static function clean_schema_list( string $key, array $value ): ?array {
		$errors = array();
		switch ( $key ) {
			case 'persons':
				$clean = \Geode\Modules\Schema\Persons::clean_list( $value, $errors );
				break;
			case 'opening_hours':
				$clean = \Geode\Modules\Schema\Hours::clean( $value, $errors );
				break;
			case 'extra_nodes':
				$clean = \Geode\Modules\Schema\Extra::clean_list( $value, \Geode\Modules\Schema\Entity::settings(), $errors );
				break;
			default:
				return null;
		}
		return $errors ? null : $clean;
	}

	public static function handle_import(): void {
		self::guard();
		check_admin_referer( 'geode_tools_import' );
		// JSON text: invalid UTF-8 and control characters removed here, every value is then sanitized by its field
		// definition or list cleaner in import_data(); unknown entries are skipped.
		$raw  = isset( $_POST['geode_import'] ) ? Settings::sanitize_plain_text( wp_unslash( $_POST['geode_import'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized by Settings::sanitize_plain_text(), decoded and checked value by value in import_data().
		$data = json_decode( $raw, true );
		if ( ! is_array( $data ) || 'geode' !== ( $data['plugin'] ?? '' ) ) {
			self::flash( 'error', __( 'This is not a GEODE settings export.', 'geode' ) );
			self::back( 'transfer' );
		}
		$result = self::import_data( $data );
		/* translators: 1: number of settings, 2: number of skipped settings */
		self::flash( 'success', sprintf( __( 'Imported: %1$d settings changed, %2$d unknown entries skipped.', 'geode' ), $result['applied'], count( $result['skipped'] ) ) );
		self::back( 'transfer' );
	}

	/* ------------------------------------------------------------------
	 * File editor
	 * ------------------------------------------------------------------ */

	/** Files that can be edited: key => absolute path (only if the file exists). */
	public static function files(): array {
		$base  = function_exists( 'get_home_path' ) ? get_home_path() : ABSPATH;
		$files = array();
		foreach ( array( 'htaccess' => '.htaccess', 'robots' => 'robots.txt' ) as $key => $name ) {
			$path = trailingslashit( $base ) . $name;
			if ( file_exists( $path ) ) {
				$files[ $key ] = $path;
			}
		}
		return $files;
	}

	private static function editing_allowed(): bool {
		return ! ( defined( 'DISALLOW_FILE_EDIT' ) && DISALLOW_FILE_EDIT ) && ( ! is_multisite() || is_main_site() ) && current_user_can( 'manage_options' );
	}

	private static function render_files(): void {
		if ( ! function_exists( 'get_home_path' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$files = self::files();
		echo '<p>' . esc_html__( 'Edit .htaccess and a physical robots.txt in the root folder. Before saving, GEODE keeps the old version; if the home page does not answer after changing .htaccess, the old version is restored automatically.', 'geode' ) . '</p>';
		if ( ! $files ) {
			echo '<p><em>' . esc_html__( 'Neither .htaccess nor a physical robots.txt exists. GEODE creates robots.txt dynamically (module Files).', 'geode' ) . '</em></p>';
			return;
		}
		$allowed = self::editing_allowed();
		if ( ! $allowed ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Read only: file editing is switched off on this site (DISALLOW_FILE_EDIT, multisite sub-site or missing rights).', 'geode' ) . '</p></div>';
		}
		foreach ( $files as $key => $path ) {
			$content = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
			$label   = 'htaccess' === $key ? '.htaccess' : 'robots.txt';
			echo '<h2>' . esc_html( $label ) . '</h2>';
			if ( 'robots' === $key ) {
				echo '<p class="description">' . esc_html__( 'A physical robots.txt replaces the one GEODE creates. Delete the file to use the GEODE robots.txt settings again.', 'geode' ) . '</p>';
			}
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'geode_tools_save_file' );
			echo '<input type="hidden" name="action" value="geode_tools_save_file" /><input type="hidden" name="file" value="' . esc_attr( $key ) . '" />';
			echo '<textarea name="geode_file_content" rows="16" class="large-text code" spellcheck="false"' . ( $allowed && is_writable( $path ) ? '' : ' readonly' ) . '>' . esc_textarea( $content ) . '</textarea>'; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- status check only.
			if ( $allowed && is_writable( $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- status check only.
				/* translators: %s: file name */
				submit_button( sprintf( __( 'Save %s', 'geode' ), $label ), 'primary', 'submit', false );
			}
			echo '</form>';
			$backup = get_option( self::BACKUP_OPT . $key );
			if ( $allowed && is_array( $backup ) && isset( $backup['time'] ) ) {
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin-top:6px">';
				wp_nonce_field( 'geode_tools_restore_file' );
				echo '<input type="hidden" name="action" value="geode_tools_restore_file" /><input type="hidden" name="file" value="' . esc_attr( $key ) . '" />';
				/* translators: %s: date and time */
				submit_button( sprintf( __( 'Restore the version from %s', 'geode' ), get_date_from_gmt( gmdate( 'Y-m-d H:i:s', (int) $backup['time'] ), get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) ), 'secondary', 'submit', false );
				echo '</form>';
			}
		}
	}

	public static function handle_save_file(): void {
		self::guard();
		check_admin_referer( 'geode_tools_save_file' );
		if ( ! function_exists( 'get_home_path' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$key   = isset( $_POST['file'] ) ? sanitize_key( wp_unslash( $_POST['file'] ) ) : '';
		$files = self::files();
		if ( ! self::editing_allowed() || ! isset( $files[ $key ] ) ) {
			self::flash( 'error', __( 'This file cannot be edited here.', 'geode' ) );
			self::back( 'files' );
		}
		// File content by an administrator (manage_options, file editing allowed): invalid UTF-8 and control
		// characters removed, line breaks normalized. Apache sections such as <IfModule> and percent encoding
		// must stay, so sanitize_textarea_field() cannot be used (Settings::sanitize_plain_text()).
		$content = isset( $_POST['geode_file_content'] ) ? Settings::sanitize_plain_text( wp_unslash( $_POST['geode_file_content'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized by Settings::sanitize_plain_text(), see above.
		if ( strlen( $content ) > self::MAX_BYTES ) {
			self::flash( 'error', __( 'The content is too large.', 'geode' ) );
			self::back( 'files' );
		}
		$path   = $files[ $key ];
		$before = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
		update_option(
			self::BACKUP_OPT . $key,
			array(
				'time'    => time(),
				'content' => $before,
			),
			false
		);
		if ( ! self::write( $path, $content ) ) {
			self::flash( 'error', __( 'The file could not be written.', 'geode' ) );
			self::back( 'files' );
		}
		if ( 'htaccess' === $key && ! self::site_answers() ) {
			self::write( $path, $before );
			self::flash( 'error', __( 'After saving, the home page did not answer. The previous .htaccess was restored.', 'geode' ) );
			self::back( 'files' );
		}
		self::flash( 'success', __( 'Saved. The previous version is kept and can be restored.', 'geode' ) );
		self::back( 'files' );
	}

	public static function handle_restore_file(): void {
		self::guard();
		check_admin_referer( 'geode_tools_restore_file' );
		if ( ! function_exists( 'get_home_path' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$key    = isset( $_POST['file'] ) ? sanitize_key( wp_unslash( $_POST['file'] ) ) : '';
		$files  = self::files();
		$backup = get_option( self::BACKUP_OPT . $key );
		if ( ! self::editing_allowed() || ! isset( $files[ $key ] ) || ! is_array( $backup ) || ! isset( $backup['content'] ) ) {
			self::flash( 'error', __( 'Nothing to restore.', 'geode' ) );
			self::back( 'files' );
		}
		self::write( $files[ $key ], (string) $backup['content'] );
		self::flash( 'success', __( 'The previous version was restored.', 'geode' ) );
		self::back( 'files' );
	}

	/** Write through the WordPress filesystem API (direct access only). */
	private static function write( string $path, string $content ): bool {
		global $wp_filesystem;
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( 'direct' !== get_filesystem_method( array(), dirname( $path ) ) || ! WP_Filesystem() || ! $wp_filesystem ) {
			return false;
		}
		return (bool) $wp_filesystem->put_contents( $path, $content, FS_CHMOD_FILE );
	}

	/** Home page answers with a status below 500 (filter geode/tools/site_answers for hosts without loopback). */
	private static function site_answers(): bool {
		$response = wp_remote_get(
			home_url( '/' ),
			array(
				'timeout'     => 10,
				'redirection' => 3,
				'sslverify'   => false,
				'user-agent'  => 'GEODE health check',
				'headers'     => array( 'Cache-Control' => 'no-cache' ),
			)
		);
		$ok = ! is_wp_error( $response ) && (int) wp_remote_retrieve_response_code( $response ) < 500;
		return (bool) apply_filters( 'geode/tools/site_answers', $ok, $response );
	}

	/* ------------------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------------------ */

	/** Capability check of every handler; each handler checks its own nonce right after it. */
	private static function guard(): void {
		if ( ! current_user_can( Installer::CAP_MANAGE ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'geode' ), '', array( 'response' => 403 ) );
		}
	}

	private static function url( array $args = array() ): string {
		return add_query_arg( array_map( 'rawurlencode', array_map( 'strval', $args ) ), admin_url( 'admin.php?page=geode-' . self::ID ) );
	}

	private static function back( string $tab ): void {
		wp_safe_redirect( self::url( array( 'tab' => $tab ) ) );
		exit;
	}

	private static function flash( string $type, string $message ): void {
		set_transient( 'geode_tools_flash_' . get_current_user_id(), array( 'type' => $type, 'message' => $message ), 60 );
	}

	private static function flash_notices(): void {
		$key  = 'geode_tools_flash_' . get_current_user_id();
		$data = get_transient( $key );
		if ( is_array( $data ) && isset( $data['message'] ) ) {
			delete_transient( $key );
			echo '<div class="notice notice-' . ( 'error' === ( $data['type'] ?? '' ) ? 'error' : 'success' ) . ' is-dismissible"><p>' . esc_html( (string) $data['message'] ) . '</p></div>';
		}
	}
}
