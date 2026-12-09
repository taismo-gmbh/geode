<?php
/**
 * Maintenance mode: visitors get HTTP 503 with Retry-After, noindex and no caching, on a plain
 * page with the site name, a heading and a text. Users who can edit posts see the site normally,
 * with a notice in the admin bar. Login, admin, REST, AJAX, cron and XML-RPC are never blocked.
 *
 * Off by default (module and switch).
 *
 * @package Geode
 */

namespace Geode\Modules\Maintenance;

use Geode\Core\Installer;
use Geode\Core\Module;
use Geode\Core\Settings;
use Geode\Core\Store;

defined( 'ABSPATH' ) || exit;

final class Maintenance extends Module {

	const DEFAULT_RETRY = 60;
	const MAX_RETRY     = 10080; // One week in minutes.

	public function id(): string {
		return 'maintenance';
	}

	public function label(): string {
		return __( 'Maintenance mode', 'geode' );
	}

	public function description(): string {
		return __( 'Shows visitors a short maintenance page with status 503, so search engines come back later instead of dropping pages. Logged-in editors see the site as usual.', 'geode' );
	}

	public function default_enabled(): bool {
		return false;
	}

	public function register(): void {
		// Priority 0: before redirects (1), canonical redirects and the template. Requests that never reach
		// template_redirect (wp-login.php, wp-admin, REST, AJAX, cron, XML-RPC) are not affected at all.
		add_action( 'template_redirect', array( $this, 'maybe_block' ), 0 );
		add_action( 'admin_bar_menu', array( $this, 'admin_bar' ), 100 );
		add_action( 'wp_enqueue_scripts', array( $this, 'admin_bar_style' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'admin_bar_style' ) );
	}

	public function settings_fields(): array {
		return array(
			array(
				'key'         => 'active',
				'label'       => __( 'Maintenance mode active', 'geode' ),
				'type'        => 'checkbox',
				'default'     => false,
				'description' => __( 'Visitors see the maintenance page (status 503). Users who can edit posts see the site.', 'geode' ),
			),
			array(
				'key'         => 'heading',
				'label'       => __( 'Heading', 'geode' ),
				'type'        => 'text',
				'default'     => '',
				'placeholder' => self::default_heading(),
			),
			array(
				'key'         => 'text',
				'label'       => __( 'Text', 'geode' ),
				'type'        => 'textarea',
				'default'     => '',
				'placeholder' => self::default_text(),
			),
			array(
				'key'         => 'retry_after',
				'label'       => __( 'Retry after (minutes)', 'geode' ),
				'type'        => 'number',
				'default'     => self::DEFAULT_RETRY,
				'description' => __( 'Sent as Retry-After header: when search engines and other clients should try again.', 'geode' ),
			),
		);
	}

	public function is_active(): bool {
		return (bool) $this->setting( 'active', false );
	}

	public function maybe_block(): void {
		if ( ! $this->is_active() || $this->bypass() ) {
			return;
		}
		$this->render();
	}

	/** Who and what is never blocked. */
	private function bypass(): bool {
		if ( current_user_can( 'edit_posts' ) ) {
			return true;
		}
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron()
			|| ( defined( 'REST_REQUEST' ) && REST_REQUEST )
			|| ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST )
			|| ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return true;
		}
		// Short login addresses that WordPress forwards to wp-login.php (wp_redirect_admin_locations()).
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
		$home = rtrim( (string) wp_parse_url( (string) get_option( 'home' ), PHP_URL_PATH ), '/' );
		if ( '' !== $home && 0 === stripos( $path, $home . '/' ) ) {
			$path = substr( $path, strlen( $home ) );
		}
		$path = strtolower( trim( $path, '/' ) );
		if ( in_array( $path, array( 'login', 'admin', 'dashboard', 'wp-login', 'wp-login.php', 'wp-admin' ), true ) ) {
			return true;
		}
		/**
		 * Filters whether the current request bypasses maintenance mode.
		 *
		 * @param bool $bypass True to show the site.
		 */
		return (bool) apply_filters( 'geode/maintenance/bypass', false );
	}

	private function render(): void {
		$minutes = $this->retry_minutes();
		$name    = wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES );
		$heading = trim( (string) $this->setting( 'heading', '' ) );
		$text    = trim( (string) $this->setting( 'text', '' ) );
		$heading = '' !== $heading ? $heading : self::default_heading();
		$text    = '' !== $text ? $text : self::default_text();
		$charset = (string) preg_replace( '/[^A-Za-z0-9_\-]/', '', (string) get_option( 'blog_charset' ) );
		$charset = '' !== $charset ? $charset : 'UTF-8';

		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- standard constant respected by the common page cache plugins.
		}
		if ( ! headers_sent() ) {
			status_header( 503 );
			nocache_headers();
			header( 'Retry-After: ' . ( $minutes * 60 ) );
			header( 'X-Robots-Tag: noindex' );
			header( 'Content-Type: text/html; charset=' . $charset );
		}

		$html  = '<!DOCTYPE html>' . "\n";
		$html .= '<html lang="' . esc_attr( get_bloginfo( 'language' ) ) . '"><head>';
		$html .= '<meta charset="' . esc_attr( $charset ) . '" />';
		$html .= '<meta name="viewport" content="width=device-width, initial-scale=1" />';
		$html .= '<meta name="robots" content="noindex" />';
		$html .= '<title>' . esc_html( $heading . ' - ' . $name ) . '</title>';
		$html .= self::styles();
		$html .= '</head><body><main>';
		$html .= '<p class="site">' . esc_html( $name ) . '</p>';
		$html .= '<h1>' . esc_html( $heading ) . '</h1>';
		$html .= wpautop( esc_html( $text ) );
		$html .= '</main></body></html>';

		/**
		 * Filters the complete maintenance page. Must be escaped HTML.
		 *
		 * @param string $html    Page.
		 * @param string $heading Heading.
		 * @param string $text    Text.
		 */
		echo apply_filters( 'geode/maintenance/html', $html, $heading, $text ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts above.
		exit;
	}

	/**
	 * Stylesheet of the maintenance page (assets/maintenance.css). The page is printed without the theme and
	 * without wp_head(), so only this one registered style is printed, by WordPress (wp_print_styles()).
	 */
	private static function styles(): string {
		wp_register_style( 'geode-maintenance', GEODE_URL . 'assets/maintenance.css', array(), GEODE_VERSION );
		ob_start();
		wp_print_styles( array( 'geode-maintenance' ) );
		return (string) ob_get_clean();
	}

	private function retry_minutes(): int {
		return max( 1, min( self::MAX_RETRY, (int) $this->setting( 'retry_after', self::DEFAULT_RETRY ) ) );
	}

	private static function default_heading(): string {
		return __( 'Back soon', 'geode' );
	}

	private static function default_text(): string {
		return __( 'This website is undergoing scheduled maintenance. Please try again in a few minutes.', 'geode' );
	}

	/** Notice in the admin bar while the mode is active. */
	public function admin_bar( $bar ): void {
		if ( ! $bar instanceof \WP_Admin_Bar || ! $this->is_active() || ! current_user_can( 'edit_posts' ) ) {
			return;
		}
		$bar->add_node(
			array(
				'id'    => 'geode-maintenance',
				'title' => esc_html__( 'Maintenance mode is on', 'geode' ),
				'href'  => current_user_can( Installer::CAP_MANAGE ) ? admin_url( 'admin.php?page=geode-maintenance' ) : false,
				'meta'  => array(
					'class' => 'geode-maintenance-active',
					'title' => __( 'Visitors see the maintenance page (status 503).', 'geode' ),
				),
			)
		);
	}

	public function admin_bar_style(): void {
		if ( ! $this->is_active() || ! is_admin_bar_showing() ) {
			return;
		}
		wp_add_inline_style( 'admin-bar', '#wpadminbar .geode-maintenance-active>.ab-item{background:#b32d2e;color:#fff}#wpadminbar .geode-maintenance-active>.ab-item:hover{background:#8a2424;color:#fff}' );
	}

	public function abilities(): array {
		return array(
			'geode/set-maintenance' => array(
				'label'       => __( 'Switch maintenance mode', 'geode' ),
				'description' => 'Turn maintenance mode on or off and set heading, text and Retry-After (minutes). While active, visitors who cannot edit posts get HTTP 503 with Retry-After, X-Robots-Tag noindex and no caching; logged-in editors see the site. Only the fields sent are changed. Preview first (dry_run defaults to true); the preview shows current and new values.',
				'capability'  => Installer::CAP_MANAGE,
				'idempotent'  => true,
				'input'       => array(
					'active'      => array( 'type' => 'boolean' ),
					'heading'     => array(
						'type'      => 'string',
						'maxLength' => 200,
					),
					'text'        => array(
						'type'      => 'string',
						'maxLength' => 5000,
					),
					'retry_after' => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'maximum'     => self::MAX_RETRY,
						'description' => 'Minutes until clients should retry (Retry-After header).',
					),
				),
				'execute'     => array( $this, 'exec_set_maintenance' ),
			),
		);
	}

	/** @return array|\WP_Error */
	public function exec_set_maintenance( array $input, bool $dry_run ) {
		$fields = array();
		foreach ( $this->settings_fields() as $field ) {
			$fields[ $field['key'] ] = $field;
		}
		$given = array_intersect_key( $input, $fields );
		if ( ! $given ) {
			return new \WP_Error( 'geode_maintenance_empty', 'Send at least one of: active, heading, text, retry_after.' );
		}
		$before  = $this->state();
		$changes = array();
		foreach ( $given as $key => $value ) {
			$clean = Settings::sanitize_field( $fields[ $key ], $value );
			if ( 'retry_after' === $key ) {
				$clean = max( 1, min( self::MAX_RETRY, (int) $clean ) );
			}
			if ( wp_json_encode( $before[ $key ] ) === wp_json_encode( $clean ) ) {
				continue;
			}
			$changes[ $key ] = array(
				'before' => $before[ $key ],
				'after'  => $clean,
			);
		}
		if ( ! $dry_run ) {
			foreach ( $changes as $key => $change ) {
				Store::set_setting( $this->id(), $key, $change['after'], 'ability' );
			}
		}
		$after = $before;
		foreach ( $changes as $key => $change ) {
			$after[ $key ] = $change['after'];
		}
		return array(
			'before'  => $before,
			'after'   => $after,
			'changes' => $changes,
			'effect'  => $after['active']
				? sprintf( 'Visitors get HTTP 503 with Retry-After: %d (seconds) and the heading "%s".', (int) $after['retry_after'] * 60, '' !== $after['heading'] ? $after['heading'] : self::default_heading() )
				: 'Visitors see the website normally.',
		);
	}

	/** Current stored values (empty heading/text mean the built-in defaults). */
	private function state(): array {
		return array(
			'active'      => $this->is_active(),
			'heading'     => (string) $this->setting( 'heading', '' ),
			'text'        => (string) $this->setting( 'text', '' ),
			'retry_after' => $this->retry_minutes(),
		);
	}
}
