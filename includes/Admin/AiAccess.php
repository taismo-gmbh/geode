<?php
/**
 * Page GEODE > AI access: switch "MCP access enabled" (setting mcp.enabled, geode_manage), status of GEODE's MCP
 * server, one-click setup (user with the role "GEODE AI access" and an application password, shown once together
 * with the command for Claude Code; switches MCP access on), revoking, manual setup.
 *
 * The forms post to the page itself and are handled on its load hook, before any output: the new password is shown
 * in the answer to that request only. It never goes into the database in plain text, a transient or a URL.
 *
 * @package Geode
 */

namespace Geode\Admin;

use Geode\Core\Abilities;
use Geode\Core\Installer;
use Geode\Core\Store;
use Geode\Mcp\Access;
use Geode\Mcp\Server;

defined( 'ABSPATH' ) || exit;

final class AiAccess {

	const SLUG  = 'geode-ai';
	const NONCE = 'geode_ai_access';

	/** @var array|null Access created in this request (login, password). */
	private static $created = null;

	/** @var array{0:string,1:string}|array{} Notice of this request: type, text. */
	private static $notice = array();

	public static function add_page(): void {
		$hook = add_submenu_page( Admin::SLUG, __( 'AI access', 'geode' ), __( 'AI access', 'geode' ), Installer::CAP_MANAGE, self::SLUG, array( __CLASS__, 'render' ) );
		if ( $hook ) {
			add_action( 'load-' . $hook, array( __CLASS__, 'handle' ) );
		}
	}

	public static function url(): string {
		return admin_url( 'admin.php?page=' . self::SLUG );
	}

	/**
	 * Switch, set up or revoke. Capability first, then the nonce, then the first read of $_POST. The switch needs the
	 * GEODE settings right like every setting; setting up and revoking also need the right to create users.
	 */
	public static function handle(): void {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		if ( 'POST' !== $method ) {
			return;
		}
		if ( ! current_user_can( Installer::CAP_MANAGE ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'geode' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::NONCE );
		$action = isset( $_POST['geode_ai_do'] ) ? sanitize_key( wp_unslash( $_POST['geode_ai_do'] ) ) : '';
		if ( 'switch' === $action ) {
			$enabled = isset( $_POST['geode_mcp_enabled'] ) && '1' === sanitize_key( wp_unslash( $_POST['geode_mcp_enabled'] ) );
			if ( Server::setting_enabled() !== $enabled ) {
				Store::set_setting( Server::SETTINGS, Server::ENABLED, $enabled, 'ui' );
			}
			self::$notice = array(
				'success',
				$enabled
					? __( 'MCP access is switched on.', 'geode' )
					: __( 'MCP access is switched off. Agents can no longer connect; application passwords stay and work again when you switch access on.', 'geode' ),
			);
			return;
		}
		if ( ! Access::can_manage() ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'geode' ), '', array( 'response' => 403 ) );
		}
		if ( 'setup' === $action ) {
			$result = Access::setup();
			if ( is_wp_error( $result ) ) {
				self::$notice = array( 'error', $result->get_error_message() );
			} else {
				self::$created = $result;
			}
		} elseif ( 'revoke' === $action ) {
			$result       = Access::revoke();
			self::$notice = is_wp_error( $result )
				? array( 'error', $result->get_error_message() )
				: array( 'success', __( 'AI access revoked: the application password no longer works. The user stays, so the change log keeps its author; delete it under Users if you no longer need it.', 'geode' ) );
		}
	}

	public static function render(): void {
		if ( ! current_user_can( Installer::CAP_MANAGE ) ) {
			return;
		}
		echo '<div class="wrap geode-wrap"><h1>' . esc_html__( 'AI access', 'geode' ) . '</h1>';
		if ( self::$notice ) {
			echo '<div class="notice notice-' . ( 'error' === self::$notice[0] ? 'error' : 'success' ) . ' is-dismissible"><p>' . esc_html( self::$notice[1] ) . '</p></div>';
		}
		echo '<p>' . esc_html__( 'Connect AI agents such as Claude Code to GEODE. They read and change SEO data through the MCP server built into GEODE (Model Context Protocol). No further plugin is needed.', 'geode' ) . '</p>';
		if ( self::$created ) {
			self::render_created( self::$created );
		}
		self::render_status();
		self::render_manual();
		self::render_rules();
		echo '</div>';
	}

	/** The new password, the command for Claude Code and the values for other clients. Shown once. */
	private static function render_created( array $created ): void {
		$header = Access::auth_header( $created['login'], $created['password'] );
		echo '<div class="notice notice-success inline geode-ai-created">';
		echo '<p><strong>' . esc_html__( 'AI access is set up.', 'geode' ) . '</strong> ' . esc_html__( 'Copy the password or the command now: GEODE shows the password only this once and does not store it.', 'geode' ) . '</p>';
		if ( ! empty( $created['switched_on'] ) ) {
			echo '<p id="geode-mcp-switched-on">' . esc_html__( 'MCP access was switched off and has been switched on.', 'geode' ) . '</p>';
		}
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row">' . esc_html__( 'Address', 'geode' ) . '</th><td><code>' . esc_html( Server::url() ) . '</code></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Username', 'geode' ) . '</th><td><code id="geode-ai-login">' . esc_html( $created['login'] ) . '</code></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Application password', 'geode' ) . '</th><td><code id="geode-ai-password">' . esc_html( $created['password'] ) . '</code></td></tr>';
		echo '</tbody></table>';
		echo '<h3>' . esc_html__( 'Command for Claude Code:', 'geode' ) . '</h3>';
		echo '<pre class="geode-code" id="geode-ai-command">' . esc_html( Access::claude_command( $header ) ) . '</pre>';
		echo '<p>';
		self::copy_button( 'geode-ai-command' );
		echo ' <span class="description">' . esc_html__( 'Run it in the folder of your project. With --scope user the connection is available in all your projects.', 'geode' ) . '</span></p>';
		echo '<h3>' . esc_html__( 'Other MCP clients', 'geode' ) . '</h3>';
		echo '<p>' . esc_html__( 'Transport "Streamable HTTP" (in some clients simply "HTTP"), this address and this header:', 'geode' ) . '</p>';
		echo '<pre class="geode-code" id="geode-ai-header">' . esc_html( Server::url() . "\nAuthorization: " . $header ) . '</pre>';
		echo '<p>';
		self::copy_button( 'geode-ai-header' );
		echo '</p>';
		echo '</div>';
	}

	private static function render_status(): void {
		$reason = Access::unavailable_reason();
		$access = Access::current();
		echo '<h2>' . esc_html__( 'Status', 'geode' ) . '</h2>';
		echo '<table class="form-table" role="presentation"><tbody>';
		self::render_switch();
		echo '<tr><th scope="row">' . esc_html__( 'MCP server', 'geode' ) . '</th><td><code>' . esc_html( Server::url() ) . '</code>';
		echo '<p class="description">' . esc_html__( 'Transport Streamable HTTP. Agents sign in with a WordPress application password (HTTP Basic).', 'geode' ) . '</p></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Application passwords', 'geode' ) . '</th><td>' . esc_html( '' === $reason ? __( 'Available.', 'geode' ) : Access::reason_text( $reason ) ) . '</td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Access', 'geode' ) . '</th><td>';
		if ( $access ) {
			$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
			$used   = $access['last_used'] ? wp_date( $format, $access['last_used'] ) : __( 'not yet', 'geode' );
			/* translators: 1: user name, 2: date and time, 3: date and time or "not yet" */
			echo esc_html( sprintf( __( 'Set up for the user %1$s on %2$s. Last used: %3$s.', 'geode' ), $access['login'], wp_date( $format, $access['created'] ), $used ) );
		} else {
			echo esc_html__( 'Not set up.', 'geode' );
		}
		echo '</td></tr></tbody></table>';

		if ( ! Access::can_manage() ) {
			echo '<p class="description">' . esc_html__( 'Only users who may create users can set up AI access.', 'geode' ) . '</p>';
			return;
		}
		if ( $access ) {
			echo '<form method="post" action="' . esc_url( self::url() ) . '">';
			wp_nonce_field( self::NONCE );
			echo '<input type="hidden" name="geode_ai_do" value="revoke" />';
			echo '<button type="submit" class="button" data-geode-confirm="' . esc_attr__( 'Revoke AI access? Agents that use this password lose access at once.', 'geode' ) . '">' . esc_html__( 'Revoke access', 'geode' ) . '</button>';
			echo '</form>';
		} elseif ( '' === $reason ) {
			echo '<form method="post" action="' . esc_url( self::url() ) . '">';
			wp_nonce_field( self::NONCE );
			echo '<input type="hidden" name="geode_ai_do" value="setup" />';
			echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Set up AI access', 'geode' ) . '</button></p>';
			/* translators: %s: user name */
			echo '<p class="description">' . esc_html( sprintf( __( 'Creates the user %s with the role "GEODE AI access" (or uses an existing user with only this role) and an application password. The role can change SEO data only: no content, plugins or users.', 'geode' ), Access::LOGIN ) ) . '</p>';
			echo '</form>';
		}
	}

	/** Row "MCP access": the switch (setting mcp.enabled) and what applies right now, including the filter. */
	private static function render_switch(): void {
		$setting = Server::setting_enabled();
		$enabled = Server::enabled();
		if ( $enabled !== $setting ) {
			$state = $enabled
				? __( 'On, because the code of this site switches it on (filter geode/mcp/enabled), although the setting is off.', 'geode' )
				: __( 'Off, because the code of this site switches it off (filter geode/mcp/enabled). The setting has no effect while the filter is in place.', 'geode' );
		} elseif ( $enabled ) {
			$state = __( 'On: agents with an application password can connect to the MCP server.', 'geode' );
		} else {
			$state = __( 'Off: the MCP server does not answer, also not to agents with a valid application password. "Set up AI access" switches it on as well.', 'geode' );
		}
		echo '<tr><th scope="row">' . esc_html__( 'MCP access', 'geode' ) . '</th><td>';
		echo '<form method="post" action="' . esc_url( self::url() ) . '">';
		wp_nonce_field( self::NONCE );
		echo '<input type="hidden" name="geode_ai_do" value="switch" /><input type="hidden" name="geode_mcp_enabled" value="0" />';
		echo '<label for="geode-mcp-enabled"><input type="checkbox" id="geode-mcp-enabled" name="geode_mcp_enabled" value="1"' . checked( $setting, true, false ) . ' /> ' . esc_html__( 'MCP access enabled', 'geode' ) . '</label> ';
		echo '<button type="submit" class="button">' . esc_html__( 'Save', 'geode' ) . '</button>';
		echo '</form>';
		echo '<p class="description" id="geode-mcp-state" data-enabled="' . ( $enabled ? '1' : '0' ) . '" data-setting="' . ( $setting ? '1' : '0' ) . '">' . esc_html( $state ) . '</p>';
		if ( ! $enabled && Abilities::available() ) {
			echo '<p class="description">' . esc_html__( 'This switch only concerns GEODE\'s own MCP server. The functions GEODE registers with the WordPress Abilities API stay available to users with the right permissions.', 'geode' ) . '</p>';
		}
		echo '</td></tr>';
	}

	private static function render_manual(): void {
		echo '<h2>' . esc_html__( 'Set up by hand', 'geode' ) . '</h2><ol>';
		echo '<li>' . esc_html__( 'Create a user with the role "GEODE AI access" (Users > Add User).', 'geode' ) . '</li>';
		echo '<li>' . esc_html__( 'Create an application password for that user (Users > All Users > edit the user > Application Passwords).', 'geode' ) . '</li>';
		echo '<li>' . esc_html__( 'Connect the agent with the address above and the header "Authorization: Basic" followed by the Base64 encoding of "username:application password".', 'geode' ) . '</li>';
		echo '</ol>';
		echo '<pre class="geode-code">' . esc_html( Access::claude_command( 'Basic <base64 of username:application password>' ) ) . '</pre>';
		echo '<p class="description">' . esc_html__( 'If an agent is refused although the password is right, the web server may drop the Authorization header (some Apache and FastCGI setups). Your host can pass it on to WordPress.', 'geode' ) . '</p>';
	}

	private static function render_rules(): void {
		echo '<h2>' . esc_html__( 'What agents can do', 'geode' ) . '</h2>';
		echo '<p>' . esc_html__( 'Every change made by an agent is logged and can be reverted by the agent. Write actions are previews (dry run) unless the agent explicitly confirms them.', 'geode' ) . '</p>';
		echo '<p>' . esc_html__( 'The role "GEODE AI access" can change SEO data only, never content, plugins or users. Tools for GEODE settings need a role with the right to manage GEODE.', 'geode' ) . '</p>';
		if ( Abilities::available() ) {
			echo '<p class="description">' . esc_html__( 'GEODE also registers its functions with the WordPress Abilities API of this site. If you already use the plugin "MCP Adapter", they are available there as well.', 'geode' ) . '</p>';
		}
	}

	/** Button that copies the text of an element (assets/admin.js). */
	private static function copy_button( string $target ): void {
		echo '<button type="button" class="button" data-geode-copy="' . esc_attr( $target ) . '" data-geode-copied="' . esc_attr__( 'Copied', 'geode' ) . '">' . esc_html__( 'Copy', 'geode' ) . '</button>';
	}
}
