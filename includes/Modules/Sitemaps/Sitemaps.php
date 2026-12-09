<?php
/**
 * Sitemaps module: dynamic XML sitemaps at the addresses Yoast SEO uses, so sites that switch
 * from Yoast keep the URL the Search Console already knows.
 *
 * /sitemap_index.xml                 index
 * /{post_type}-sitemap.xml, ...2.xml  posts of one type (1000 per file by default)
 * /{taxonomy}-sitemap.xml            term archives
 * /author-sitemap.xml                author archives (off by default)
 * /sitemap.xsl                       browser view
 * /sitemap.xml, /wp-sitemap*.xml     301 to the index (WordPress core sitemaps are switched off)
 *
 * Routing: rewrite rules with the query var geode_sitemap (also usable as ?geode_sitemap= with plain
 * permalinks) plus a path check on parse_request, so the sitemaps answer even before the rules are
 * flushed or when another plugin registered the same addresses first.
 *
 * @package Geode
 */

namespace Geode\Modules\Sitemaps;

use Geode\Admin\Admin;
use Geode\Core\Installer;
use Geode\Core\Module;

defined( 'ABSPATH' ) || exit;

final class Sitemaps extends Module {

	const ID        = 'sitemaps';
	const QUERY_VAR = 'geode_sitemap';
	const PAGE_VAR  = 'geode_sitemap_n';

	public function id(): string {
		return self::ID;
	}

	public function label(): string {
		return __( 'XML sitemaps', 'geode' );
	}

	public function description(): string {
		return __( 'Dynamic XML sitemaps at the addresses known from Yoast SEO (sitemap_index.xml), with real modification dates, featured images and language versions. Pages with noindex or a canonical to another URL are left out.', 'geode' );
	}

	public function register(): void {
		add_filter( 'wp_sitemaps_enabled', '__return_false' );
		add_action( 'init', array( __CLASS__, 'add_rewrite_rules' ), 20 );
		add_filter( 'query_vars', array( $this, 'query_vars' ) );
		add_action( 'parse_request', array( $this, 'serve' ), 1 );
		add_action( 'geode/activate', array( __CLASS__, 'add_rewrite_rules' ) );
		add_action( 'geode/deactivate', array( __CLASS__, 'remove_rewrite_rules' ) );
		add_action( 'geode/settings_saved', array( $this, 'settings_saved' ) );
		Cache::watch( Builder::GROUP );
	}

	/* ------------------------------------------------------------------
	 * Routing
	 * ------------------------------------------------------------------ */

	public static function add_rewrite_rules(): void {
		global $wp_rewrite;
		if ( ! $wp_rewrite instanceof \WP_Rewrite ) {
			return;
		}
		$var = self::QUERY_VAR;
		add_rewrite_rule( '^sitemap_index\.xml$', 'index.php?' . $var . '=_index', 'top' );
		add_rewrite_rule( '^sitemap\.xml$', 'index.php?' . $var . '=_redirect', 'top' );
		add_rewrite_rule( '^wp-sitemap\.xml$', 'index.php?' . $var . '=_redirect', 'top' );
		add_rewrite_rule( '^sitemap\.xsl$', 'index.php?' . $var . '=_xsl', 'top' );
		add_rewrite_rule( '^([^/]+?)-sitemap([0-9]+)?\.xml$', 'index.php?' . $var . '=$matches[1]&' . self::PAGE_VAR . '=$matches[2]', 'top' );
	}

	/**
	 * Plugin deactivation: drop the own rules before the core flushes, otherwise the stored rules keep
	 * pointing to a query var nobody handles and /sitemap_index.xml would show the home page.
	 * The core rule for /wp-sitemap.xml gets its original target back.
	 */
	public static function remove_rewrite_rules(): void {
		global $wp_rewrite;
		if ( ! $wp_rewrite instanceof \WP_Rewrite || ! is_array( $wp_rewrite->extra_rules_top ) ) {
			return;
		}
		foreach ( $wp_rewrite->extra_rules_top as $regex => $query ) {
			if ( false === strpos( (string) $query, self::QUERY_VAR . '=' ) ) {
				continue;
			}
			if ( '^wp-sitemap\.xml$' === $regex ) {
				$wp_rewrite->extra_rules_top[ $regex ] = 'index.php?sitemap=index';
			} else {
				unset( $wp_rewrite->extra_rules_top[ $regex ] );
			}
		}
	}

	public function query_vars( $vars ): array {
		$vars   = is_array( $vars ) ? $vars : array();
		$vars[] = self::QUERY_VAR;
		$vars[] = self::PAGE_VAR;
		return $vars;
	}

	/** The rules do not depend on settings, but the task list says: write them again on save. */
	public function settings_saved( $module_id ): void {
		if ( self::ID === $module_id ) {
			self::add_rewrite_rules();
			flush_rewrite_rules( false );
		}
	}

	/** Map a request path to array( name, page ), or null if it is not a sitemap address. */
	public static function route( string $path ): ?array {
		$path = trim( $path, '/' );
		if ( '' === $path ) {
			return null;
		}
		if ( 'sitemap_index.xml' === $path ) {
			return array( '_index', 0 );
		}
		if ( 'sitemap.xsl' === $path ) {
			return array( '_xsl', 0 );
		}
		if ( 'sitemap.xml' === $path || preg_match( '/^wp-sitemap(-[a-z0-9_-]+)?\.xml$/', $path ) ) {
			return array( '_redirect', 0 );
		}
		if ( preg_match( '/^([^\/]+?)-sitemap([0-9]*)\.xml$/', $path, $match ) ) {
			return array( $match[1], (int) $match[2] );
		}
		return null;
	}

	/** @param \WP $wp */
	public function serve( $wp ): void {
		if ( ! $wp instanceof \WP ) {
			return;
		}
		$name = isset( $wp->query_vars[ self::QUERY_VAR ] ) ? sanitize_text_field( (string) $wp->query_vars[ self::QUERY_VAR ] ) : '';
		$page = isset( $wp->query_vars[ self::PAGE_VAR ] ) ? absint( $wp->query_vars[ self::PAGE_VAR ] ) : 0;
		if ( '' === $name ) {
			$route = self::route( (string) $wp->request );
			if ( null === $route ) {
				return;
			}
			list( $name, $page ) = $route;
		}

		if ( '_redirect' === $name || ( 'wp' === $name && '' === Builder::kind_of( 'wp' ) ) ) {
			wp_safe_redirect( self::index_url(), 301, 'GEODE' );
			exit;
		}
		if ( '_xsl' === $name ) {
			Stylesheet::output();
			exit;
		}

		$xml = '_index' === $name ? Builder::index() : Builder::sitemap( $name, max( 1, (int) $page ) );
		if ( null === $xml ) {
			// Unknown or empty sitemap: let WordPress answer with its normal 404 page.
			unset( $wp->query_vars[ self::QUERY_VAR ], $wp->query_vars[ self::PAGE_VAR ] );
			$wp->query_vars['error'] = '404';
			return;
		}

		if ( ! headers_sent() ) {
			status_header( 200 );
			header( 'Content-Type: application/xml; charset=UTF-8' );
			header( 'X-Robots-Tag: noindex, follow', true );
		}
		echo $xml; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built with esc_xml() in Builder.
		exit;
	}

	/* ------------------------------------------------------------------
	 * URLs
	 * ------------------------------------------------------------------ */

	public static function index_url(): string {
		return self::url_for( '_index', 0 );
	}

	/** Protocol-relative, so the browser view works on http and https alike. */
	public static function stylesheet_url(): string {
		return (string) preg_replace( '#^https?:#i', '', self::url_for( '_xsl', 0 ) );
	}

	/** URL of a sitemap file; with plain permalinks the query-var form. */
	public static function url_for( string $name, int $page ): string {
		if ( Site::pretty_permalinks() ) {
			if ( '_index' === $name ) {
				return home_url( '/sitemap_index.xml' );
			}
			if ( '_xsl' === $name ) {
				return home_url( '/sitemap.xsl' );
			}
			return home_url( '/' . $name . '-sitemap' . ( $page > 1 ? (string) $page : '' ) . '.xml' );
		}
		$args = array( self::QUERY_VAR => $name );
		if ( $page > 1 ) {
			$args[ self::PAGE_VAR ] = $page;
		}
		return add_query_arg( $args, home_url( '/' ) );
	}

	/* ------------------------------------------------------------------
	 * Settings
	 * ------------------------------------------------------------------ */

	public function settings_fields(): array {
		$fields = array();
		foreach ( Indexability::post_types() as $post_type ) {
			$object   = get_post_type_object( $post_type );
			$fields[] = array(
				'key'         => 'pt_' . $post_type,
				/* translators: %s: post type name, e.g. "Pages" */
				'label'       => sprintf( __( 'Post type: %s', 'geode' ), $object ? $object->labels->name : $post_type ),
				'type'        => 'checkbox',
				'default'     => true,
				'description' => '<code>' . esc_html( $post_type . '-sitemap.xml' ) . '</code>',
			);
		}
		foreach ( Indexability::taxonomies() as $taxonomy ) {
			$object   = get_taxonomy( $taxonomy );
			$fields[] = array(
				'key'         => 'tax_' . $taxonomy,
				/* translators: %s: taxonomy name, e.g. "Categories" */
				'label'       => sprintf( __( 'Taxonomy: %s', 'geode' ), $object ? $object->labels->name : $taxonomy ),
				'type'        => 'checkbox',
				'default'     => is_taxonomy_hierarchical( $taxonomy ),
				'description' => '<code>' . esc_html( $taxonomy . '-sitemap.xml' ) . '</code>',
			);
		}
		$fields[] = array(
			'key'         => 'authors',
			'label'       => __( 'Author archives', 'geode' ),
			'type'        => 'checkbox',
			'default'     => false,
			'description' => __( 'Only worth it if your author pages have real content. Authors without published posts are never listed.', 'geode' ),
		);
		$fields[] = array(
			'key'         => 'images',
			'label'       => __( 'Featured images', 'geode' ),
			'type'        => 'checkbox',
			'default'     => true,
			'description' => __( 'Adds the featured image of each entry as image:image.', 'geode' ),
		);
		$fields[] = array(
			'key'         => 'per_file',
			'label'       => __( 'URLs per sitemap file', 'geode' ),
			'type'        => 'number',
			'default'     => 1000,
			'description' => __( 'Between 1 and 50,000. Larger files take longer to build.', 'geode' ),
		);
		return $fields;
	}

	/** @return string[] Problems that stop the sitemaps from working as expected. */
	public static function conflicts(): array {
		$out = array();
		foreach ( array( 'sitemap_index.xml', 'sitemap.xml' ) as $file ) {
			if ( Site::physical_file( $file ) ) {
				/* translators: %s: file name */
				$out[] = sprintf( __( 'A real file %s exists in the web root. The web server delivers it instead of the GEODE sitemap. Delete or rename it.', 'geode' ), $file );
			}
		}
		if ( defined( 'WPSEO_VERSION' ) ) {
			$yoast = get_option( 'wpseo' );
			if ( ! is_array( $yoast ) || ! array_key_exists( 'enable_xml_sitemap', $yoast ) || ! empty( $yoast['enable_xml_sitemap'] ) ) {
				$out[] = __( 'Yoast SEO is active and its XML sitemaps seem to be switched on. GEODE answers the sitemap addresses first, but switch off the Yoast sitemaps to avoid confusion.', 'geode' );
			}
		}
		if ( ! Site::pretty_permalinks() ) {
			$out[] = __( 'Plain permalinks are active, so the sitemaps use query addresses (?geode_sitemap=...). Choose another permalink structure for the usual addresses.', 'geode' );
		}
		if ( ! get_option( 'blog_public' ) ) {
			$out[] = __( 'Search engines are discouraged from indexing this site (Settings > Reading).', 'geode' );
		}
		return $out;
	}

	/* ------------------------------------------------------------------
	 * Admin page
	 * ------------------------------------------------------------------ */

	public function render_admin_page(): bool {
		if ( ! current_user_can( Installer::CAP_MANAGE ) ) {
			return true;
		}
		$index = self::index_url();
		echo '<p><strong>' . esc_html__( 'Sitemap index:', 'geode' ) . '</strong> <a href="' . esc_url( $index ) . '" target="_blank" rel="noopener">' . esc_html( $index ) . '</a></p>';
		echo '<p class="description">' . esc_html__( 'Submit this address in Google Search Console and Bing Webmaster Tools. Sites coming from Yoast SEO keep the same address.', 'geode' ) . '</p>';
		foreach ( self::conflicts() as $message ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( $message ) . '</p></div>';
		}

		Admin::render_settings_form( $this );

		echo '<h2>' . esc_html__( 'Sitemap files', 'geode' ) . '</h2>';
		$list = Builder::list_sitemaps();
		echo '<table class="widefat striped" style="max-width:900px"><thead><tr>';
		echo '<th>' . esc_html__( 'Sitemap', 'geode' ) . '</th><th>' . esc_html__( 'URLs', 'geode' ) . '</th><th>' . esc_html__( 'Last modified', 'geode' ) . '</th>';
		echo '</tr></thead><tbody>';
		if ( ! $list ) {
			echo '<tr><td colspan="3">' . esc_html__( 'No indexable content found.', 'geode' ) . '</td></tr>';
		}
		foreach ( $list as $sitemap ) {
			echo '<tr><td><a href="' . esc_url( $sitemap['url'] ) . '" target="_blank" rel="noopener">' . esc_html( $sitemap['url'] ) . '</a></td>';
			echo '<td>' . esc_html( number_format_i18n( (int) $sitemap['urls'] ) ) . '</td>';
			echo '<td>' . esc_html( (string) $sitemap['lastmod'] ) . '</td></tr>';
		}
		echo '</tbody></table>';
		return true;
	}

	/* ------------------------------------------------------------------
	 * Abilities
	 * ------------------------------------------------------------------ */

	public function abilities(): array {
		return array(
			'geode/get-sitemaps' => array(
				'label'       => __( 'List XML sitemaps', 'geode' ),
				'description' => 'All XML sitemap files of the site with URL, number of URLs and last modification, plus the index URL, the active settings and warnings (physical files, Yoast sitemaps, plain permalinks). Entries with noindex, a canonical to another URL, a password or a status other than published are never included.',
				'readonly'    => true,
				'execute'     => array( $this, 'ability_get_sitemaps' ),
			),
		);
	}

	public function ability_get_sitemaps( array $input = array(), bool $dry_run = false ): array {
		$list  = Builder::list_sitemaps();
		$total = 0;
		foreach ( $list as $sitemap ) {
			$total += (int) $sitemap['urls'];
		}
		return array(
			'index_url'  => self::index_url(),
			'total_urls' => $total,
			'sitemaps'   => $list,
			'settings'   => array(
				'post_types' => Builder::post_types(),
				'taxonomies' => Builder::taxonomies(),
				'authors'    => Builder::authors_enabled(),
				'images'     => Builder::images_enabled(),
				'per_file'   => Builder::per_file(),
				'languages'  => '' !== Alternates::plugin() ? Alternates::plugin() : 'none',
			),
			'warnings'   => self::conflicts(),
		);
	}
}
