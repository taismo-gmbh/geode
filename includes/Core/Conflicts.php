<?php
/**
 * Other SEO plugins running next to GEODE. Two of them print titles, meta tags, canonicals and
 * structured data twice. Yoast SEO is taken over (module "yoast" switches its output off and imports
 * its data), the others are not: their output and GEODE's appear side by side.
 *
 * Reported in three places: an admin notice for users who manage GEODE (plugins screen and GEODE pages
 * only, never the dashboard; with a deactivate button, hidden per user until the set of plugins changes),
 * a Site Health test and the ability geode/get-status ("other_seo_plugins").
 *
 * @package Geode
 */

namespace Geode\Core;

use Geode\Modules\Yoast\Yoast;

defined( 'ABSPATH' ) || exit;

final class Conflicts {

	const DISMISS_META   = 'geode_conflicts_dismissed';
	const DISMISS_ACTION = 'geode_dismiss_conflicts';
	const HEALTH_TEST    = 'geode_seo_plugins';

	/** Plugin file => name. */
	const KNOWN = array(
		'wordpress-seo/wp-seo.php'                        => 'Yoast SEO',
		'wordpress-seo-premium/wp-seo-premium.php'        => 'Yoast SEO Premium',
		'seo-by-rank-math/rank-math.php'                  => 'Rank Math SEO',
		'seo-by-rank-math-pro/rank-math-pro.php'          => 'Rank Math SEO PRO',
		'all-in-one-seo-pack/all_in_one_seo_pack.php'     => 'All in One SEO',
		'all-in-one-seo-pack-pro/all_in_one_seo_pack.php' => 'All in One SEO Pro',
		'wp-seopress/seopress.php'                        => 'SEOPress',
		'wp-seopress-pro/seopress-pro.php'                => 'SEOPress PRO',
		'autodescription/autodescription.php'             => 'The SEO Framework',
		'slim-seo/slim-seo.php'                           => 'Slim SEO',
		'squirrly-seo/squirrly.php'                       => 'Squirrly SEO',
		'smartcrawl-seo/wpmu-dev-seo.php'                 => 'SmartCrawl',
		'wp-meta-seo/wp-meta-seo.php'                     => 'WP Meta SEO',
	);

	public static function init(): void {
		add_filter( 'site_status_tests', array( __CLASS__, 'site_health_tests' ) );
		if ( is_admin() ) {
			add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
			add_action( 'admin_post_' . self::DISMISS_ACTION, array( __CLASS__, 'dismiss' ) );
		}
	}

	/**
	 * Active SEO plugins besides GEODE.
	 *
	 * @return array<int,array{file:string,name:string,taken_over:bool,network:bool}>
	 */
	public static function active(): array {
		$site    = (array) get_option( 'active_plugins', array() );
		$network = is_multisite() ? array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) : array();
		/**
		 * Other SEO plugins GEODE warns about: plugin file (folder/file.php) => name.
		 *
		 * @param array<string,string> $plugins
		 */
		$known = (array) apply_filters( 'geode/conflicting_plugins', self::KNOWN );
		$out   = array();
		foreach ( $known as $file => $name ) {
			$file       = (string) $file;
			$in_network = in_array( $file, $network, true );
			if ( ! $in_network && ! in_array( $file, $site, true ) ) {
				continue;
			}
			$out[] = array(
				'file'       => $file,
				'name'       => (string) $name,
				'taken_over' => self::taken_over( $file ),
				'network'    => $in_network,
			);
		}
		return $out;
	}

	/** Yoast SEO's output is switched off by the Yoast module; the other plugins keep printing. */
	private static function taken_over( string $file ): bool {
		return 0 === strpos( $file, 'wordpress-seo' ) && Yoast::takeover();
	}

	/** @param array $plugins Result of active(). */
	private static function open( array $plugins ): array {
		return array_values(
			array_filter(
				$plugins,
				static function ( $plugin ) {
					return ! $plugin['taken_over'];
				}
			)
		);
	}

	/** @param array $plugins Result of active(). */
	private static function signature( array $plugins ): string {
		return md5( implode( '|', wp_list_pluck( $plugins, 'file' ) ) );
	}

	/* ------------------------------------------------------------------ admin notice */

	/**
	 * Plugins screen and GEODE pages, for users who manage GEODE; hidden per user with "Hide this notice".
	 * Not on the dashboard or other screens (guideline 11).
	 */
	public static function notice(): void {
		if ( ! current_user_can( Installer::CAP_MANAGE ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$id     = $screen ? (string) $screen->id : '';
		if ( 'plugins' !== $id && ! \Geode\Admin\Admin::is_geode_screen( $id ) ) {
			return;
		}
		$plugins = self::active();
		if ( ! $plugins || get_user_meta( get_current_user_id(), self::DISMISS_META, true ) === self::signature( $plugins ) ) {
			return;
		}

		$open  = self::open( $plugins );
		$names = implode( ', ', wp_list_pluck( $plugins, 'name' ) );
		if ( $open ) {
			$class = 'notice-warning';
			$text  = __( 'GEODE and this plugin both print titles, meta tags and structured data, so search engines get everything twice. Keep only one of them active.', 'geode' );
			/* translators: %s: plugin names */
			$title = sprintf( __( 'Another SEO plugin is active: %s', 'geode' ), $names );
		} else {
			$class = 'notice-info';
			$text  = __( 'GEODE has taken over titles, meta tags, structured data, sitemaps and robots.txt; the other plugin only runs alongside. Deactivate it once you no longer need it. Its data stays in the database.', 'geode' );
			if ( Yoast::import_done() ) {
				$text .= ' ' . __( 'Its SEO data has been taken over by GEODE.', 'geode' );
			}
			/* translators: %s: plugin names */
			$title = sprintf( __( 'GEODE and %s are active at the same time', 'geode' ), $names );
		}

		echo '<div class="notice ' . esc_attr( $class ) . '"><p><strong>' . esc_html( $title ) . '</strong></p><p>' . esc_html( $text ) . '</p><p>';
		foreach ( $plugins as $plugin ) {
			if ( $plugin['network'] ) {
				/* translators: %s: plugin name */
				echo '<span class="description">' . esc_html( sprintf( __( '%s is active for the whole network and can only be deactivated in the network admin.', 'geode' ), $plugin['name'] ) ) . '</span> ';
				continue;
			}
			if ( ! current_user_can( 'deactivate_plugin', $plugin['file'] ) ) {
				continue;
			}
			$url = wp_nonce_url( admin_url( 'plugins.php?action=deactivate&plugin=' . rawurlencode( $plugin['file'] ) . '&plugin_status=all' ), 'deactivate-plugin_' . $plugin['file'] );
			/* translators: %s: plugin name */
			echo '<a class="button button-primary" href="' . esc_url( $url ) . '">' . esc_html( sprintf( __( 'Deactivate %s', 'geode' ), $plugin['name'] ) ) . '</a> ';
		}
		$dismiss = wp_nonce_url( admin_url( 'admin-post.php?action=' . self::DISMISS_ACTION ), self::DISMISS_ACTION );
		echo '<a class="button" href="' . esc_url( $dismiss ) . '">' . esc_html__( 'Hide this notice', 'geode' ) . '</a>';
		echo '</p></div>';
	}

	/** Hides the notice for this user until another SEO plugin is activated or one is deactivated. */
	public static function dismiss(): void {
		if ( ! current_user_can( Installer::CAP_MANAGE ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'geode' ), 403 );
		}
		check_admin_referer( self::DISMISS_ACTION );
		update_user_meta( get_current_user_id(), self::DISMISS_META, self::signature( self::active() ) );
		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : admin_url() );
		exit;
	}

	/* ------------------------------------------------------------------ Site Health */

	public static function site_health_tests( $tests ) {
		if ( is_array( $tests ) ) {
			$tests['direct'][ self::HEALTH_TEST ] = array(
				'label' => __( 'Only one SEO plugin is active', 'geode' ),
				'test'  => array( __CLASS__, 'site_health_result' ),
			);
		}
		return $tests;
	}

	public static function site_health_result(): array {
		$plugins = self::active();
		$result  = array(
			'label'       => __( 'Only one SEO plugin is active', 'geode' ),
			'status'      => 'good',
			'badge'       => array(
				'label' => 'SEO',
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html__( 'GEODE is the only plugin that prints titles, meta tags and structured data.', 'geode' ) . '</p>',
			'actions'     => '',
			'test'        => self::HEALTH_TEST,
		);
		if ( ! $plugins ) {
			return $result;
		}
		$open = self::open( $plugins );
		/* translators: %s: plugin names */
		$result['label']       = sprintf( __( 'Another SEO plugin is active: %s', 'geode' ), implode( ', ', wp_list_pluck( $plugins, 'name' ) ) );
		$result['status']      = $open ? 'critical' : 'recommended';
		$result['description'] = '<p>' . esc_html(
			$open
				? __( 'GEODE and this plugin both print titles, meta tags and structured data, so search engines get everything twice. Keep only one of them active.', 'geode' )
				: __( 'GEODE has taken over titles, meta tags, structured data, sitemaps and robots.txt; the other plugin only runs alongside. Deactivate it once you no longer need it. Its data stays in the database.', 'geode' )
		) . '</p>';
		$result['actions']     = '<p><a href="' . esc_url( admin_url( 'plugins.php' ) ) . '">' . esc_html__( 'Go to plugins', 'geode' ) . '</a></p>';
		return $result;
	}
}
