<?php
/**
 * AI access with one click: a user with the role "GEODE AI access" (created, or an existing pure AI user reused)
 * and a WordPress application password for GEODE's MCP server. The password is returned once and never stored
 * in plain text (WordPress keeps only its hash). Revoking deletes the application password; the user stays, so
 * the change log keeps its author.
 *
 * The option geode_mcp_access remembers which application password GEODE created (user id and uuid, no secret).
 * Setting up and revoking are recorded in the change log (object type "ai_access", visible with geode_manage).
 * Setting up also switches MCP access on (setting mcp.enabled, logged by Store like every setting).
 *
 * @package Geode
 */

namespace Geode\Mcp;

use Geode\Core\Changelog;
use Geode\Core\Installer;
use Geode\Core\Store;

defined( 'ABSPATH' ) || exit;

final class Access {

	const OPTION   = 'geode_mcp_access';
	const LOGIN    = 'geode-ai';
	const APP_NAME = 'GEODE MCP';

	/** app_id of the application passwords created by GEODE (fixed UUID, identifies them in the user profile and on uninstall). */
	const APP_ID = '4f1c2b7e-8d3a-4c6e-9b5f-0e2d7a1c3b94';

	/** Setting up or revoking needs the GEODE settings right and the right to create users. */
	public static function can_manage(): bool {
		return current_user_can( Installer::CAP_MANAGE ) && current_user_can( 'create_users' );
	}

	/**
	 * Why application passwords cannot be used here: '' (available), 'https' (site without HTTPS and not a local
	 * environment) or 'disabled' (switched off by a plugin, the host or a filter).
	 */
	public static function unavailable_reason(): string {
		if ( ! function_exists( 'wp_is_application_passwords_available' ) || ! class_exists( '\WP_Application_Passwords' ) ) {
			return 'disabled';
		}
		if ( wp_is_application_passwords_available() ) {
			return '';
		}
		return wp_is_application_passwords_supported() ? 'disabled' : 'https';
	}

	/**
	 * The access GEODE set up, if its application password still exists.
	 *
	 * @return array{user_id:int,uuid:string,login:string,created:int,last_used:int}|null
	 */
	public static function current(): ?array {
		$stored = get_option( self::OPTION );
		if ( ! is_array( $stored ) || empty( $stored['user_id'] ) || empty( $stored['uuid'] ) || ! class_exists( '\WP_Application_Passwords' ) ) {
			return null;
		}
		$user = get_userdata( (int) $stored['user_id'] );
		$item = $user ? \WP_Application_Passwords::get_user_application_password( $user->ID, (string) $stored['uuid'] ) : null;
		if ( ! $user || ! $item ) {
			// Deleted in the user profile or with the user: nothing is set up any more.
			delete_option( self::OPTION );
			return null;
		}
		return array(
			'user_id'   => (int) $user->ID,
			'uuid'      => (string) $stored['uuid'],
			'login'     => (string) $user->user_login,
			'created'   => (int) ( $item['created'] ?? 0 ),
			'last_used' => (int) ( $item['last_used'] ?? 0 ),
		);
	}

	/**
	 * Create the access and switch MCP access on. Returns the login and the plain application password (shown once),
	 * or WP_Error. switched_on: MCP access was off and has been switched on.
	 *
	 * @return array{login:string,password:string,user_id:int,new_user:bool,switched_on:bool}|\WP_Error
	 */
	public static function setup() {
		if ( ! self::can_manage() ) {
			return new \WP_Error( 'geode_ai_forbidden', __( 'Only users who may change the GEODE settings and create users can set up AI access.', 'geode' ) );
		}
		$reason = self::unavailable_reason();
		if ( '' !== $reason ) {
			return new \WP_Error( 'geode_ai_unavailable', self::reason_text( $reason ) );
		}
		if ( self::current() ) {
			return new \WP_Error( 'geode_ai_exists', __( 'AI access is already set up. Revoke it first to create a new password.', 'geode' ) );
		}
		Installer::ensure_ai_role();

		$new_user = false;
		$user     = self::find_ai_user();
		if ( ! $user ) {
			$user_id = wp_insert_user(
				array(
					'user_login'   => self::free_login(),
					'user_pass'    => wp_generate_password( 32, true, true ),
					'display_name' => 'GEODE AI',
					'role'         => Installer::AI_ROLE,
				)
			);
			if ( is_wp_error( $user_id ) ) {
				return $user_id;
			}
			$user     = get_userdata( (int) $user_id );
			$new_user = true;
		}
		if ( ! $user || ! wp_is_application_passwords_available_for_user( $user ) ) {
			return new \WP_Error( 'geode_ai_unavailable', self::reason_text( 'disabled' ) );
		}

		$created = \WP_Application_Passwords::create_new_application_password(
			$user->ID,
			array(
				'name'   => self::APP_NAME,
				'app_id' => self::APP_ID,
			)
		);
		if ( is_wp_error( $created ) ) {
			return $created;
		}
		list( $password, $item ) = $created;
		update_option(
			self::OPTION,
			array(
				'user_id' => (int) $user->ID,
				'uuid'    => (string) $item['uuid'],
			),
			false
		);
		Changelog::record(
			'ai_access',
			(int) $user->ID,
			'application_password',
			null,
			array(
				'login'    => $user->user_login,
				'name'     => self::APP_NAME,
				'uuid'     => (string) $item['uuid'],
				'new_user' => $new_user,
			),
			'ui'
		);
		$switched_on = ! Server::setting_enabled() && Store::set_setting( Server::SETTINGS, Server::ENABLED, true, 'ui' );
		return array(
			'login'       => (string) $user->user_login,
			'password'    => (string) $password,
			'user_id'     => (int) $user->ID,
			'new_user'    => $new_user,
			'switched_on' => $switched_on,
		);
	}

	/**
	 * Delete the application password GEODE created. The user stays.
	 *
	 * @return true|\WP_Error
	 */
	public static function revoke() {
		if ( ! self::can_manage() ) {
			return new \WP_Error( 'geode_ai_forbidden', __( 'Only users who may change the GEODE settings and create users can revoke AI access.', 'geode' ) );
		}
		$access = self::current();
		if ( ! $access ) {
			return new \WP_Error( 'geode_ai_missing', __( 'There is no AI access to revoke.', 'geode' ) );
		}
		$deleted = \WP_Application_Passwords::delete_application_password( $access['user_id'], $access['uuid'] );
		if ( is_wp_error( $deleted ) ) {
			return $deleted;
		}
		delete_option( self::OPTION );
		Changelog::record(
			'ai_access',
			$access['user_id'],
			'application_password',
			array(
				'login' => $access['login'],
				'name'  => self::APP_NAME,
				'uuid'  => $access['uuid'],
			),
			null,
			'ui'
		);
		return true;
	}

	/** Value of the Authorization header for a login and an application password. */
	public static function auth_header( string $login, string $password ): string {
		return 'Basic ' . base64_encode( $login . ':' . str_replace( ' ', '', $password ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic authentication (RFC 7617), shown once to the administrator, no obfuscation.
	}

	/** Command that adds GEODE's MCP server to Claude Code. */
	public static function claude_command( string $header ): string {
		return 'claude mcp add --transport http geode ' . Server::url() . ' --header "Authorization: ' . $header . '"';
	}

	/** Explanation for unavailable_reason(). */
	public static function reason_text( string $reason ): string {
		if ( 'https' === $reason ) {
			return __( 'Application passwords need HTTPS. Switch the site to HTTPS; on a local test site, setting WP_ENVIRONMENT_TYPE to "local" is enough.', 'geode' );
		}
		return __( 'Application passwords are switched off on this site, usually by a security plugin or the host. Allow them there to connect an AI agent.', 'geode' );
	}

	/**
	 * An existing user whose only role is "GEODE AI access" and who has no further editing or admin rights.
	 * Users with more rights are never reused: an application password for them would grant those rights to the agent.
	 */
	private static function find_ai_user(): ?\WP_User {
		$users = get_users(
			array(
				'role'    => Installer::AI_ROLE,
				'orderby' => 'ID',
				'order'   => 'ASC',
				'number'  => 20,
			)
		);
		foreach ( $users as $user ) {
			if ( array( Installer::AI_ROLE ) === array_values( (array) $user->roles )
				&& ! user_can( $user, 'edit_posts' ) && ! user_can( $user, 'manage_options' ) && ! user_can( $user, Installer::CAP_MANAGE ) ) {
				return $user;
			}
		}
		return null;
	}

	private static function free_login(): string {
		$login = self::LOGIN;
		for ( $i = 2; username_exists( $login ) && $i < 100; $i++ ) {
			$login = self::LOGIN . '-' . $i;
		}
		return $login;
	}
}
