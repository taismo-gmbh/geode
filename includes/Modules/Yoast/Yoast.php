<?php
/**
 * Yoast SEO module: detects Yoast SEO, takes over its website output (title, meta tags, robots,
 * schema including breadcrumb schema, XML sitemaps) so nothing appears twice, and imports its data.
 * Yoast options and post meta are never changed or deleted.
 *
 * Yoast hooks used (verified against github.com/Yoast/wordpress-seo, trunk, 2026-10-30):
 * - Front_End_Integration::register_hooks(): wpseo_head -> present_head (-9999), pre_get_document_title and
 *   wp_title -> filter_title (15); it also removes core's _wp_render_title_tag and rel_canonical.
 * - WP_Robots_Integration: wp_robots -> add_robots (PHP_INT_MAX - 10).
 * - Force_Rewrite_Title: template_redirect -> force_rewrite_output_buffer (99999), wp_footer -> flush_cache (-1).
 * - Filters: wpseo_frontend_presenters, wpseo_debug_markers, wpseo_json_ld_output (false disables schema).
 * - YoastSEO()->classes->get( $class ): documented by Yoast as "handy for unhooking things".
 * - Sitemaps: wpseo_init() (plugins_loaded 14) creates WPSEO_Sitemaps only if WPSEO_Options::get( 'enable_xml_sitemap' )
 *   is true; Robots_Txt_Integration and Disable_Core_Sitemaps read the same option. Yoast has no filter for it,
 *   so GEODE filters the option value at runtime (frontend only) and protects it against being saved.
 * - Robots_Txt_Integration: robots_txt -> filter_robots (99999) removes WordPress' default lines and appends the
 *   "YOAST BLOCK" (checked 2026-11-02). Unhooked from inside the same filter at 99998 while the files module serves
 *   robots.txt, in the frontend and for the editor on the admin page.
 *
 * @package Geode
 */

namespace Geode\Modules\Yoast;

use Geode\Admin\Admin;
use Geode\Core\Installer;
use Geode\Core\Module;
use Geode\Core\Plugin;
use Geode\Core\Settings;
use Geode\Modules\Meta\Meta;

defined( 'ABSPATH' ) || exit;

final class Yoast extends Module {

	const ID            = 'yoast';
	const IMPORT_ACTION = 'geode_yoast_import';

	/** Nonce action of the link that continues a running import with its next batch. */
	const CONTINUE_ACTION = 'geode_yoast_continue';

	/** Internal state of the automatic import (option, removed on uninstall). */
	const AUTO_OPTION = 'geode_yoast_auto_import';

	public function id(): string {
		return self::ID;
	}

	/**
	 * No menu entry and no module switch: Yoast data is taken over automatically and silently.
	 * The overview shows one short section with the result and "Import again".
	 */
	public function hidden(): bool {
		return true;
	}

	public function label(): string {
		return __( 'Yoast SEO', 'geode' );
	}

	public function description(): string {
		return __( 'Switch from Yoast SEO: take over its website output and import titles, descriptions, robots settings and templates.', 'geode' );
	}

	public static function yoast_active(): bool {
		return defined( 'WPSEO_VERSION' );
	}

	/** Yoast is active and its output is taken over. Safe before init (no translated defaults involved). */
	public static function takeover(): bool {
		return self::yoast_active() && (bool) apply_filters( 'geode/yoast/takeover', true );
	}

	public function register(): void {
		add_filter( 'geode/meta/output_enabled', array( __CLASS__, 'filter_meta_output' ) );
		if ( self::yoast_active() ) {
			add_filter( 'robots_txt', array( __CLASS__, 'drop_yoast_robots' ), 99998 );
		}

		if ( is_admin() ) {
			add_action( 'admin_post_' . self::IMPORT_ACTION, array( $this, 'handle_import' ) );
			add_action( 'admin_init', array( __CLASS__, 'maybe_auto_import' ), 20 );
			add_action( 'geode/overview', array( __CLASS__, 'render_overview_section' ) );
			return;
		}
		if ( ! self::yoast_active() ) {
			return;
		}
		// Must be in place before wpseo_init() (plugins_loaded 14). GEODE boots on plugins_loaded 10.
		if ( ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			add_filter( 'option_wpseo', array( __CLASS__, 'filter_wpseo_option' ), 99 );
			add_filter( 'pre_update_option_wpseo', array( __CLASS__, 'protect_wpseo_option' ), 10, 2 );
			if ( class_exists( 'WPSEO_Options', false ) && method_exists( 'WPSEO_Options', 'clear_cache' ) ) {
				\WPSEO_Options::clear_cache();
			}
		}
		// Yoast registers its frontend hooks on init; undo them before the template runs.
		add_action( 'wp', array( __CLASS__, 'take_over_frontend' ), 1 );
	}

	/* ------------------------------------------------------------------
	 * Automatic import
	 * ------------------------------------------------------------------ */

	/**
	 * Takes over Yoast data once, on the first admin page view of a GEODE manager after activation.
	 * Only empty GEODE fields are filled; large sites continue in batches on the next admin page views.
	 */
	public static function maybe_auto_import(): void {
		if ( wp_doing_ajax() || ! current_user_can( Installer::CAP_MANAGE ) || ! Plugin::instance()->is_active( Meta::ID ) ) {
			return;
		}
		$state = get_option( self::AUTO_OPTION, array() );
		$state = is_array( $state ) ? $state : array();
		if ( ! empty( $state['done'] ) ) {
			return;
		}
		if ( ! self::has_yoast_data() ) {
			update_option( self::AUTO_OPTION, array( 'done' => true, 'empty' => true, 'at' => time() ), false );
			return;
		}
		$offset = (int) ( $state['offset'] ?? 0 );
		$start  = microtime( true );
		do {
			$result = Importer::run(
				array(
					'offset'    => $offset,
					'limit'     => Importer::BATCH,
					'overwrite' => false,
				),
				false
			);
			if ( is_wp_error( $result ) ) {
				return;
			}
			$state['entries']  = (int) ( $state['entries'] ?? 0 ) + (int) $result['posts']['with_changes'];
			$state['fields']   = (int) ( $state['fields'] ?? 0 ) + (int) $result['posts']['field_changes'];
			$state['terms']    = (int) ( $state['terms'] ?? 0 ) + count( (array) ( $result['terms']['items'] ?? array() ) );
			$state['settings'] = (int) ( $state['settings'] ?? 0 ) + count( (array) ( $result['settings']['changes'] ?? array() ) );
			$state['warnings'] = Importer::merge_warnings( (array) ( $state['warnings'] ?? array() ), (array) ( $result['warnings'] ?? array() ) );
			$offset            = (int) $result['next_offset'];
			$done              = ! empty( $result['done'] );
		} while ( ! $done && microtime( true ) - $start < 8 );

		$state['offset'] = $offset;
		$state['done']   = $done;
		$state['at']     = time();
		update_option( self::AUTO_OPTION, $state, false );
	}

	public static function has_yoast_data(): bool {
		return self::yoast_active() || Importer::count_posts() > 0 || Importer::count_terms() > 0 || false !== get_option( 'wpseo_titles', false );
	}

	/* ------------------------------------------------------------------
	 * Take over the output
	 * ------------------------------------------------------------------ */

	/** Meta stays silent while Yoast is active and not taken over, so no tag appears twice. */
	public static function filter_meta_output( $enabled ) {
		if ( self::yoast_active() && ! self::takeover() ) {
			return false;
		}
		return $enabled;
	}

	/** The automatic import has run to the end and found Yoast data. */
	public static function import_done(): bool {
		$state = get_option( self::AUTO_OPTION, array() );
		return is_array( $state ) && ! empty( $state['done'] ) && empty( $state['empty'] );
	}

	/**
	 * Runs just before Yoast's robots.txt filter and removes it, so robots.txt has no "YOAST BLOCK" and keeps
	 * WordPress' default lines. Only while GEODE serves robots.txt (module "files").
	 *
	 * @param string $output robots.txt so far.
	 */
	public static function drop_yoast_robots( $output ) {
		if ( self::takeover() && Plugin::instance()->is_active( 'files' ) ) {
			self::unhook(
				'Yoast\\WP\\SEO\\Integrations\\Front_End\\Robots_Txt_Integration',
				array(
					array( 'robots_txt', 'filter_robots', 99999 ),
				)
			);
		}
		return $output;
	}

	/**
	 * Yoast's sitemaps are only switched off when GEODE serves its own (module "sitemaps"),
	 * otherwise /sitemap_index.xml, as submitted to search engines, would disappear.
	 */
	public static function takes_over_sitemaps(): bool {
		return self::takeover() && Plugin::instance()->is_active( 'sitemaps' );
	}

	/** Frontend only: Yoast behaves as if its XML sitemaps were switched off. */
	public static function filter_wpseo_option( $value ) {
		if ( is_array( $value ) && self::takes_over_sitemaps() ) {
			$value['enable_xml_sitemap'] = false;
		}
		return $value;
	}

	/** If Yoast saves its option during a frontend or REST request, the stored sitemap setting is kept. */
	public static function protect_wpseo_option( $value, $old_value ) {
		if ( ! is_array( $value ) || ! self::takes_over_sitemaps() ) {
			return $value;
		}
		$raw                         = self::raw_wpseo_option();
		$value['enable_xml_sitemap'] = array_key_exists( 'enable_xml_sitemap', $raw ) ? $raw['enable_xml_sitemap'] : true;
		return $value;
	}

	/** Option "wpseo" as stored, without GEODE's runtime change. */
	public static function raw_wpseo_option(): array {
		$priority = has_filter( 'option_wpseo', array( __CLASS__, 'filter_wpseo_option' ) );
		if ( false !== $priority ) {
			remove_filter( 'option_wpseo', array( __CLASS__, 'filter_wpseo_option' ), $priority );
		}
		$value = get_option( 'wpseo', array() );
		if ( false !== $priority ) {
			add_filter( 'option_wpseo', array( __CLASS__, 'filter_wpseo_option' ), $priority );
		}
		return is_array( $value ) ? $value : array();
	}

	public static function take_over_frontend(): void {
		if ( ! self::takeover() ) {
			return;
		}
		// Documented Yoast filters: no presenters (title, meta, robots, canonical, OG, Twitter, schema), no debug marker.
		add_filter( 'wpseo_frontend_presenters', '__return_empty_array', 99 );
		add_filter( 'wpseo_debug_markers', '__return_false', 99 );
		add_filter( 'wpseo_json_ld_output', '__return_false', 99 );

		self::unhook(
			'Yoast\\WP\\SEO\\Integrations\\Front_End_Integration',
			array(
				array( 'wpseo_head', 'present_head', -9999 ),
				array( 'pre_get_document_title', 'filter_title', 15 ),
				array( 'wp_title', 'filter_title', 15 ),
			)
		);
		self::unhook(
			'Yoast\\WP\\SEO\\Integrations\\Front_End\\WP_Robots_Integration',
			array(
				array( 'wp_robots', 'add_robots', PHP_INT_MAX - 10 ),
			)
		);
		self::unhook(
			'Yoast\\WP\\SEO\\Integrations\\Front_End\\Force_Rewrite_Title',
			array(
				array( 'template_redirect', 'force_rewrite_output_buffer', 99999 ),
				array( 'wp_footer', 'flush_cache', -1 ),
			)
		);

		// Yoast removed core's title tag because it printed its own. Give it back (it checks theme support itself).
		if ( false === has_action( 'wp_head', '_wp_render_title_tag' ) ) {
			add_action( 'wp_head', '_wp_render_title_tag', 1 );
		}
		// Yoast also removed core's canonical. Without the Meta module nobody would print one.
		if ( ! Plugin::instance()->is_active( Meta::ID ) && false === has_action( 'wp_head', 'rel_canonical' ) ) {
			add_action( 'wp_head', 'rel_canonical' );
		}
	}

	/**
	 * Remove hooks of a Yoast integration instance.
	 *
	 * @param string $class Yoast class name.
	 * @param array  $hooks array( hook, method, priority ).
	 */
	private static function unhook( string $class, array $hooks ): bool {
		$instance = self::yoast_instance( $class );
		if ( ! is_object( $instance ) ) {
			return false;
		}
		foreach ( $hooks as $hook ) {
			remove_filter( $hook[0], array( $instance, $hook[1] ), $hook[2] );
		}
		return true;
	}

	/** Instance from Yoast's container, or null (class missing, container error). */
	private static function yoast_instance( string $class ) {
		if ( ! function_exists( 'YoastSEO' ) || ! class_exists( $class ) ) {
			return null;
		}
		try {
			return \YoastSEO()->classes->get( $class );
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/* ------------------------------------------------------------------
	 * Abilities
	 * ------------------------------------------------------------------ */

	public function abilities(): array {
		$input = array(
			'offset'           => array(
				'type'        => 'integer',
				'minimum'     => 0,
				'default'     => 0,
				'description' => 'Position in the list of entries with Yoast data. Start with 0, then use next_offset until done is true.',
			),
			'limit'            => array(
				'type'        => 'integer',
				'minimum'     => 1,
				'maximum'     => 500,
				'default'     => Importer::BATCH,
				'description' => 'Entries per batch.',
			),
			'overwrite'        => array(
				'type'        => 'boolean',
				'default'     => false,
				'description' => 'Replace existing GEODE values. Default false: only empty GEODE fields are filled.',
			),
			'include_terms'    => array(
				'type'        => 'boolean',
				'default'     => true,
				'description' => 'Also import category and tag data (only in the batch with offset 0).',
			),
			'include_settings' => array(
				'type'        => 'boolean',
				'default'     => true,
				'description' => 'Also import global title/description templates and robots defaults (only with offset 0, needs the geode_manage capability).',
			),
		);
		return array(
			'geode/yoast-import-preview' => array(
				'label'       => __( 'Preview Yoast SEO import', 'geode' ),
				'description' => 'Dry run of the Yoast SEO import for one batch of entries (plus terms and global templates when offset is 0): before/after per field, Yoast variables that have no GEODE equivalent (unmapped_variables, and warnings per template, post type or taxonomy with a readable message), next_offset and done. %%cf_name%% becomes %customfield(name)%. Changes nothing.',
				'readonly'    => true,
				'input'       => $input,
				'execute'     => array( $this, 'ability_preview' ),
			),
			'geode/yoast-import'         => array(
				'label'       => __( 'Import Yoast SEO data', 'geode' ),
				'description' => 'Copy Yoast SEO data into GEODE in batches: SEO title, meta description, canonical, noindex/nofollow, Open Graph title/description/image, focus keyword; with offset 0 also term data and global templates. Yoast variables are translated (%%cf_name%% becomes %customfield(name)%); those without equivalent are removed and listed in warnings. Yoast data is never changed or deleted. Repeat with next_offset until done is true. Every change is logged with source "import" and can be reverted.',
				'idempotent'  => true,
				'input'       => $input,
				'execute'     => array( $this, 'ability_import' ),
			),
		);
	}

	public function ability_preview( array $input, bool $dry_run ) {
		return Importer::run( $input, true );
	}

	public function ability_import( array $input, bool $dry_run ) {
		return Importer::run( $input, $dry_run );
	}

	/* ------------------------------------------------------------------
	 * Admin page
	 * ------------------------------------------------------------------ */

	/** Short section on the GEODE overview, only when Yoast data exists. */
	public static function render_overview_section(): void {
		if ( ! current_user_can( Installer::CAP_MANAGE ) || ! self::has_yoast_data() ) {
			return;
		}
		$state = get_option( self::AUTO_OPTION, array() );
		$state = is_array( $state ) ? $state : array();
		echo '<h2>' . esc_html__( 'Data from other SEO plugins', 'geode' ) . '</h2>';
		if ( ! empty( $state['done'] ) && empty( $state['empty'] ) ) {
			echo '<p>' . esc_html(
				sprintf(
					/* translators: 1: date, 2: number of entries, 3: number of fields */
					__( 'Data from Yoast SEO was taken over on %1$s (entries: %2$d, fields: %3$d), plus categories, tags and templates. Values already set in GEODE were kept.', 'geode' ),
					wp_date( (string) get_option( 'date_format' ), (int) ( $state['at'] ?? time() ) ),
					(int) ( $state['entries'] ?? 0 ),
					(int) ( $state['fields'] ?? 0 )
				)
			) . '</p>';
		} elseif ( ! empty( $state['offset'] ) ) {
			/* translators: %d: number of entries */
			echo '<p>' . esc_html( sprintf( __( 'Taking over data from Yoast SEO: %d entries done, the rest follows with the next page views in the admin area.', 'geode' ), (int) $state['offset'] ) ) . '</p>';
		}
		$report = isset( $_GET['geode_report'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only opens the section and shows this user's own report, changes nothing.
		// Variables the automatic import could not transfer, unless the report of a manual run is shown below.
		if ( ! $report ) {
			self::render_warnings( (array) ( $state['warnings'] ?? array() ) );
		}
		if ( self::yoast_active() ) {
			echo '<p>' . esc_html__( 'Yoast SEO is still active. GEODE prints titles, meta tags and structured data in its place, so you can deactivate Yoast SEO. Its data stays in the database.', 'geode' ) . '</p>';
		}
		$open = $report || null !== self::continuation();
		echo '<details' . ( $open ? ' open' : '' ) . ' style="max-width:900px"><summary style="cursor:pointer">' . esc_html__( 'Import from Yoast SEO again', 'geode' ) . '</summary>';
		self::render_status();
		self::render_report();
		self::render_import_form();
		echo '</details>';
	}

	private static function page_slug(): string {
		return Admin::SLUG;
	}

	private static function report_key(): string {
		return 'geode_yoast_report_' . get_current_user_id();
	}

	private static function continue_key(): string {
		return 'geode_yoast_continue_' . get_current_user_id();
	}

	/**
	 * Next batch of an import this user started: offset and overwrite come from the server (transient written by
	 * handle_import()), never from the URL. The page only continues by itself with the nonce of the redirect.
	 *
	 * @return array{offset:int,overwrite:bool}|null
	 */
	private static function continuation(): ?array {
		if ( ! isset( $_GET['_geode_continue'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_GET['_geode_continue'] ) ), self::CONTINUE_ACTION ) ) {
			return null;
		}
		$next = get_transient( self::continue_key() );
		if ( ! is_array( $next ) || empty( $next['offset'] ) ) {
			return null;
		}
		return array(
			'offset'    => absint( $next['offset'] ),
			'overwrite' => ! empty( $next['overwrite'] ),
		);
	}

	private static function render_status(): void {
		$active      = self::yoast_active();
		$meta_active = Plugin::instance()->is_active( Meta::ID );
		if ( ! $active ) {
			$output = __( 'GEODE only', 'geode' );
		} elseif ( self::takes_over_sitemaps() ) {
			$output = __( 'taken over: Yoast prints no title, meta tags, robots tag, schema or sitemaps', 'geode' );
		} elseif ( self::takeover() ) {
			$output = __( 'taken over: Yoast prints no title, meta tags, robots tag or schema. Its XML sitemaps stay on until the GEODE sitemaps module is active.', 'geode' );
		} else {
			$output = __( 'not taken over: Yoast prints its tags, GEODE prints none', 'geode' );
		}
		$rows = array(
			array(
				__( 'Yoast SEO', 'geode' ),
				/* translators: %s: version number */
				$active ? sprintf( __( 'active (version %s)', 'geode' ), (string) WPSEO_VERSION ) : __( 'not active (its data can still be imported)', 'geode' ),
			),
			array( __( 'Website output', 'geode' ), $output ),
			array( __( 'Entries with Yoast data', 'geode' ), number_format_i18n( Importer::count_posts() ) ),
			array( __( 'Terms with Yoast data', 'geode' ), number_format_i18n( Importer::count_terms() ) ),
			array( __( 'Module "Titles & meta"', 'geode' ), $meta_active ? __( 'active', 'geode' ) : __( 'inactive: required for the import and for GEODE titles', 'geode' ) ),
		);
		echo '<table class="widefat striped" style="max-width:900px"><tbody>';
		foreach ( $rows as $row ) {
			echo '<tr><th scope="row" style="width:260px">' . esc_html( $row[0] ) . '</th><td>' . esc_html( $row[1] ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	private static function render_import_form(): void {
		$continue  = self::continuation();
		$next      = $continue ? $continue['offset'] : 0;
		$overwrite = $continue ? $continue['overwrite'] : false;

		if ( ! Plugin::instance()->is_active( Meta::ID ) ) {
			echo '<p>' . esc_html__( 'Activate the module "Titles & meta" on the GEODE overview page first.', 'geode' ) . '</p>';
			return;
		}

		if ( $next > 0 ) {
			// Sent by assets/admin.js after 400 ms (data-geode-autosubmit); the button works without JavaScript.
			echo '<form id="geode-yoast-continue" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-geode-autosubmit="400">';
			wp_nonce_field( self::IMPORT_ACTION );
			echo '<input type="hidden" name="action" value="' . esc_attr( self::IMPORT_ACTION ) . '" />';
			echo '<input type="hidden" name="geode_mode" value="import" />';
			echo '<input type="hidden" name="geode_offset" value="' . (int) $next . '" />';
			echo '<input type="hidden" name="geode_overwrite" value="' . ( $overwrite ? '1' : '' ) . '" />';
			/* translators: %d: number of entries */
			echo '<p>' . esc_html( sprintf( __( 'Import running: %d entries processed. The next batch starts automatically.', 'geode' ), $next ) ) . '</p>';
			submit_button( __( 'Continue import', 'geode' ) );
			echo '</form>';
			return;
		}

		echo '<p>' . esc_html__( 'Copies SEO titles, meta descriptions, canonical URLs, noindex/nofollow, social title/description/image and focus keywords of all entries, the data of categories and tags, and the global templates. Yoast variables are translated. Yoast data stays untouched; every change is logged.', 'geode' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( self::IMPORT_ACTION );
		echo '<input type="hidden" name="action" value="' . esc_attr( self::IMPORT_ACTION ) . '" />';
		echo '<input type="hidden" name="geode_offset" value="0" />';
		echo '<p><label><input type="checkbox" name="geode_overwrite" value="1" /> ' . esc_html__( 'Overwrite values that already exist in GEODE (default: only fill empty fields)', 'geode' ) . '</label></p>';
		echo '<p>';
		echo '<button type="submit" name="geode_mode" value="preview" class="button button-primary">' . esc_html__( 'Preview (dry run)', 'geode' ) . '</button> ';
		echo '<button type="submit" name="geode_mode" value="import" class="button" data-geode-confirm="' . esc_attr__( 'Import the Yoast data now?', 'geode' ) . '">' . esc_html__( 'Import', 'geode' ) . '</button>';
		echo '</p></form>';
	}

	private static function render_report(): void {
		if ( ! isset( $_GET['geode_report'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- shows this user's own report, changes nothing.
			return;
		}
		$report = get_transient( self::report_key() );
		if ( ! is_array( $report ) || empty( $report['posts'] ) ) {
			return;
		}
		if ( ! empty( $report['dry_run'] ) ) {
			$heading = __( 'Preview (dry run): nothing was saved', 'geode' );
		} elseif ( ! empty( $report['done'] ) ) {
			$heading = __( 'Import finished', 'geode' );
		} else {
			$heading = __( 'Import running', 'geode' );
		}
		$posts = $report['posts'];
		echo '<h2>' . esc_html( $heading ) . '</h2>';
		echo '<p>' . esc_html(
			sprintf(
				/* translators: 1: checked entries, 2: entries with Yoast data, 3: entries with changes, 4: changed fields, 5: kept values */
				__( 'Entries checked: %1$d of %2$d. Entries with changes: %3$d (%4$d fields). Existing GEODE values kept: %5$d.', 'geode' ),
				(int) $report['processed'],
				(int) $report['total_posts'],
				(int) $posts['with_changes'],
				(int) $posts['field_changes'],
				(int) $posts['kept_existing']
			)
		) . '</p>';
		if ( ! empty( $report['dry_run'] ) && empty( $report['done'] ) ) {
			/* translators: %d: number of entries */
			echo '<p class="description">' . esc_html( sprintf( __( 'The preview covers the first %d entries. The import processes all entries in batches.', 'geode' ), (int) $report['processed'] ) ) . '</p>';
		}
		self::render_warnings( (array) ( $report['warnings'] ?? array() ) );

		if ( isset( $report['settings'] ) ) {
			$rows = array();
			foreach ( (array) ( $report['settings']['changes'] ?? array() ) as $key => $change ) {
				$rows[] = array( __( 'Settings', 'geode' ), $key, $change['before'], $change['after'] );
			}
			echo '<h3>' . esc_html__( 'Global templates', 'geode' ) . '</h3>';
			if ( ! empty( $report['settings']['note'] ) ) {
				echo '<p>' . esc_html( (string) $report['settings']['note'] ) . '</p>';
			}
			if ( ! empty( $report['settings']['kept_existing'] ) ) {
				/* translators: %s: list of setting keys */
				echo '<p class="description">' . esc_html( sprintf( __( 'Kept because already customized in GEODE: %s', 'geode' ), implode( ', ', (array) $report['settings']['kept_existing'] ) ) ) . '</p>';
			}
			self::render_changes( $rows );
		}

		if ( isset( $report['terms'] ) ) {
			$rows = array();
			foreach ( (array) ( $report['terms']['items'] ?? array() ) as $item ) {
				foreach ( (array) $item['changes'] as $key => $change ) {
					$rows[] = array( $item['name'] . ' (' . $item['taxonomy'] . ')', $key, $change['before'], $change['after'] );
				}
			}
			echo '<h3>' . esc_html__( 'Categories, tags and other terms', 'geode' ) . '</h3>';
			self::render_changes( $rows );
		}

		$rows = array();
		foreach ( (array) $posts['items'] as $item ) {
			foreach ( (array) $item['changes'] as $key => $change ) {
				$rows[] = array( $item['title'] . ' (#' . $item['post_id'] . ')', $key, $change['before'], $change['after'] );
			}
		}
		echo '<h3>' . esc_html__( 'Entries (first 50 with changes)', 'geode' ) . '</h3>';
		self::render_changes( $rows );

		if ( ! empty( $posts['errors'] ) ) {
			echo '<h3>' . esc_html__( 'Errors', 'geode' ) . '</h3><ul style="list-style:disc;padding-left:20px">';
			foreach ( (array) $posts['errors'] as $error ) {
				echo '<li>#' . (int) $error['post_id'] . ': ' . esc_html( (string) $error['error'] ) . '</li>';
			}
			echo '</ul>';
		}
	}

	/**
	 * Yoast variables GEODE could not transfer, one line per template, post type or taxonomy and variable.
	 *
	 * @param array $warnings Warnings of a report (Importer::run(), Importer::merge_warnings()).
	 */
	private static function render_warnings( array $warnings ): void {
		$warnings = array_values( array_filter( $warnings, 'is_array' ) );
		if ( ! $warnings ) {
			return;
		}
		echo '<div class="notice notice-warning inline geode-yoast-warnings"><p><strong>' . esc_html__( 'Not everything could be transferred from Yoast SEO', 'geode' ) . '</strong></p>';
		echo '<ul style="list-style:disc;padding-left:20px">';
		foreach ( array_slice( $warnings, 0, 50 ) as $warning ) {
			echo '<li>' . esc_html( Importer::warning_message( $warning ) ) . '</li>';
		}
		echo '</ul>';
		if ( count( $warnings ) > 50 ) {
			/* translators: %d: number of further warnings */
			echo '<p>' . esc_html( sprintf( __( 'And %d more.', 'geode' ), count( $warnings ) - 50 ) ) . '</p>';
		}
		echo '<p>' . esc_html__( 'GEODE has no equivalent for these Yoast variables. Check the templates and fields named here and replace the removed variables with text or a GEODE variable.', 'geode' ) . '</p></div>';
	}

	/** @param array $rows array( object, field, before, after ). */
	private static function render_changes( array $rows ): void {
		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'No changes.', 'geode' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr>';
		foreach ( array( __( 'Object', 'geode' ), __( 'Field', 'geode' ), __( 'Before', 'geode' ), __( 'After', 'geode' ) ) as $head ) {
			echo '<th>' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			echo '<tr><td>' . esc_html( (string) $row[0] ) . '</td><td><code>' . esc_html( (string) $row[1] ) . '</code></td>';
			echo '<td>' . esc_html( self::show( $row[2] ) ) . '</td><td>' . esc_html( self::show( $row[3] ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	private static function show( $value ): string {
		if ( true === $value ) {
			return 'true';
		}
		if ( false === $value ) {
			return 'false';
		}
		if ( null === $value || '' === $value ) {
			return "\u{2013}";
		}
		return is_scalar( $value ) ? (string) $value : (string) wp_json_encode( $value );
	}

	public function handle_import(): void {
		if ( ! current_user_can( Installer::CAP_MANAGE ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'geode' ) );
		}
		check_admin_referer( self::IMPORT_ACTION );

		$mode      = isset( $_POST['geode_mode'] ) ? sanitize_key( wp_unslash( $_POST['geode_mode'] ) ) : 'preview';
		$dry_run   = 'import' !== $mode;
		$offset    = ( ! $dry_run && isset( $_POST['geode_offset'] ) ) ? absint( $_POST['geode_offset'] ) : 0;
		$overwrite = ! empty( $_POST['geode_overwrite'] );

		$result = Importer::run(
			array(
				'offset'    => $offset,
				'limit'     => Importer::BATCH,
				'overwrite' => $overwrite,
			),
			$dry_run
		);
		$base = array( 'page' => self::page_slug() );
		delete_transient( self::continue_key() );
		if ( is_wp_error( $result ) ) {
			Admin::flash_error( $result->get_error_message() );
			wp_safe_redirect( add_query_arg( $base, admin_url( 'admin.php' ) ) );
			exit;
		}

		$previous = ( ! $dry_run && $offset > 0 ) ? get_transient( self::report_key() ) : array();
		set_transient( self::report_key(), Importer::merge( is_array( $previous ) ? $previous : array(), $result ), HOUR_IN_SECONDS );

		$args = $base + array( 'geode_report' => 1 );
		if ( ! $dry_run && empty( $result['done'] ) ) {
			// The next batch is known to the server only; the redirect carries a nonce, not the values.
			set_transient(
				self::continue_key(),
				array(
					'offset'    => (int) $result['next_offset'],
					'overwrite' => $overwrite,
				),
				HOUR_IN_SECONDS
			);
			$args['_geode_continue'] = wp_create_nonce( self::CONTINUE_ACTION );
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}
}
