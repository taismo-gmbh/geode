<?php
/**
 * GEODE's own MCP server: the Model Context Protocol over Streamable HTTP at POST /wp-json/geode/v1/mcp.
 * AI agents such as Claude Code connect without the MCP Adapter plugin and without a local proxy.
 *
 * - Tools are the GEODE abilities (Core\Abilities::definitions()), named geode_<ability> (geode/list-changes
 *   becomes geode_list_changes). They run through Abilities::run(): same input schema, capability check,
 *   dry run default and change log as through the Abilities API.
 * - Authentication is WordPress' own (application password via HTTP Basic). The route needs a logged-in user with
 *   geode_edit_seo; tools/list only lists the tools the user may call. Nothing is answered to anonymous callers.
 * - Both protocol generations are served on the same address ("dual-era"): requests that carry the per-request
 *   metadata of revision 2026-07-28 are answered statelessly (server/discover, tools/list, tools/call, ping);
 *   everything else follows the initialize handshake of 2025-11-25 back to 2024-11-05.
 * - No sessions, no SSE, no batches: JSON answers only, GET and DELETE answer 405, notifications 202 without body.
 * - Switch: setting mcp.enabled (default on, page GEODE > AI access; "Set up AI access" switches it on), filter
 *   geode/mcp/enabled wins. Switched off, the route is not registered: the address answers 404 like any unknown
 *   route, with a JSON-RPC error that says the server is switched off. The Abilities API is not affected.
 * - No limit of tool calls by default; filter geode/mcp/rate_limit sets one (calls per user and minute).
 *
 * @package Geode
 */

namespace Geode\Mcp;

use Geode\Core\Abilities;
use Geode\Core\Installer;
use Geode\Core\Settings;

defined( 'ABSPATH' ) || exit;

final class Server {

	const REST_NAMESPACE = 'geode/v1';
	const ROUTE          = '/mcp';

	/** Protocol revisions with per-request metadata (no initialize handshake). */
	const MODERN = array( '2026-07-28' );

	/** Revisions with the initialize handshake, newest first. The first one is offered if a client asks for another. */
	const LEGACY = array( '2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05' );

	/** Assumed by Streamable HTTP when a legacy request carries no MCP-Protocol-Version header. */
	const DEFAULT_LEGACY = '2025-03-26';

	/* JSON-RPC 2.0 and MCP error codes. */
	const PARSE_ERROR      = -32700;
	const INVALID_REQUEST  = -32600;
	const METHOD_NOT_FOUND = -32601;
	const INVALID_PARAMS   = -32602;
	const INTERNAL_ERROR   = -32603;
	const HEADER_MISMATCH  = -32020;
	const UNSUPPORTED      = -32022;

	const META_VERSION      = 'io.modelcontextprotocol/protocolVersion';
	const META_CAPABILITIES = 'io.modelcontextprotocol/clientCapabilities';
	const META_SERVER_INFO  = 'io.modelcontextprotocol/serverInfo';

	/** Settings group and key of the switch (Core\Settings::CORE_FIELDS). */
	const SETTINGS = 'mcp';
	const ENABLED  = 'enabled';

	public static function init(): void {
		// The switch is read when the REST API starts, so filters of themes count as well.
		add_action( 'rest_api_init', array( __CLASS__, 'register_route' ) );
		add_filter( 'rest_post_dispatch', array( __CLASS__, 'jsonrpc_errors' ), 20, 3 );
	}

	/** The setting "MCP access enabled" (default on). A value removed by an undo counts as the default. */
	public static function setting_enabled(): bool {
		$value = Settings::get( self::SETTINGS, self::ENABLED );
		return null === $value ? true : (bool) $value;
	}

	/** Whether the MCP server answers: the setting, unless the filter geode/mcp/enabled decides otherwise. */
	public static function enabled(): bool {
		/**
		 * Switch GEODE's MCP server on or off, whatever the setting on the page GEODE > AI access says.
		 * The abilities stay available through the Abilities API.
		 *
		 * @param bool $enabled The setting mcp.enabled.
		 */
		return (bool) apply_filters( 'geode/mcp/enabled', self::setting_enabled() );
	}

	/** Address of the MCP server (also with plain permalinks: ?rest_route=...). */
	public static function url(): string {
		return rest_url( self::REST_NAMESPACE . self::ROUTE );
	}

	public static function register_route(): void {
		if ( ! self::enabled() ) {
			return;
		}
		register_rest_route(
			self::REST_NAMESPACE,
			self::ROUTE,
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'handle' ),
					'permission_callback' => array( __CLASS__, 'permission' ),
				),
				array(
					'methods'             => array( 'GET', 'DELETE' ),
					'callback'            => array( __CLASS__, 'method_not_allowed' ),
					'permission_callback' => array( __CLASS__, 'permission' ),
				),
			)
		);
	}

	/**
	 * Logged-in user (application password or cookie with REST nonce) with the right to edit SEO data.
	 * Requests from a foreign browser origin are refused (DNS rebinding protection of the MCP transport).
	 *
	 * @return true|\WP_Error
	 */
	public static function permission( \WP_REST_Request $request ) {
		if ( ! self::origin_allowed( (string) $request->get_header( 'origin' ) ) ) {
			return new \WP_Error( 'geode_mcp_origin', 'Origin not allowed.', array( 'status' => 403 ) );
		}
		if ( ! is_user_logged_in() ) {
			return new \WP_Error( 'geode_mcp_unauthorized', 'Authentication required: send a WordPress application password with HTTP Basic authentication.', array( 'status' => 401 ) );
		}
		if ( ! current_user_can( Installer::CAP_EDIT ) ) {
			return new \WP_Error( 'geode_mcp_forbidden', 'This user may not use GEODE. Use a user with the role "GEODE AI access" or another role with the GEODE right to edit SEO data.', array( 'status' => 403 ) );
		}
		return true;
	}

	/** No Origin header (CLI clients) or the site's own host. Filter geode/mcp/origin_allowed for other hosts. */
	private static function origin_allowed( string $origin ): bool {
		if ( '' === $origin ) {
			return true;
		}
		$host  = strtolower( (string) wp_parse_url( $origin, PHP_URL_HOST ) );
		$hosts = array_map( 'strtolower', array_filter( array( (string) wp_parse_url( home_url(), PHP_URL_HOST ), (string) wp_parse_url( site_url(), PHP_URL_HOST ) ) ) );
		/**
		 * Whether a request with this Origin header may use the MCP server.
		 *
		 * @param bool   $allowed
		 * @param string $origin
		 */
		return (bool) apply_filters( 'geode/mcp/origin_allowed', '' !== $host && in_array( $host, $hosts, true ), $origin );
	}

	public static function method_not_allowed(): \WP_REST_Response {
		return self::error( null, self::INVALID_REQUEST, 'Method not allowed: send JSON-RPC messages with POST. This server opens no SSE stream and keeps no sessions.', 405 );
	}

	/**
	 * Errors of WordPress itself on this route (authentication, permission, invalid JSON) as JSON-RPC errors
	 * without id. The HTTP status stays. Codes outside the JSON-RPC range are the HTTP status (401, 403 ...).
	 * Runs after rest_send_allow_header(), which lists every method of the route: a 405 answer names POST only.
	 * Switched off, the route does not exist: WordPress' 404 (rest_no_route) keeps its status and says why.
	 *
	 * @param mixed $response
	 * @return mixed
	 */
	public static function jsonrpc_errors( $response, $server, $request ) {
		if ( ! $response instanceof \WP_HTTP_Response || ! $request instanceof \WP_REST_Request || self::REST_NAMESPACE . self::ROUTE !== ltrim( $request->get_route(), '/' ) ) {
			return $response;
		}
		$data   = $response->get_data();
		$status = (int) $response->get_status();
		if ( 405 === $status ) {
			$response->header( 'Allow', 'POST' );
		}
		if ( $status < 400 || ! is_array( $data ) || isset( $data['jsonrpc'] ) || ! isset( $data['code'], $data['message'] ) ) {
			return $response;
		}
		$code    = 'rest_invalid_json' === $data['code'] ? self::PARSE_ERROR : $status;
		$message = (string) $data['message'];
		if ( 'rest_no_route' === $data['code'] && ! self::enabled() ) {
			$message = 'GEODE\'s MCP server is switched off on this site. An administrator can switch it on under GEODE > AI access.';
		}
		$response->set_data(
			array(
				'jsonrpc' => '2.0',
				'error'   => array(
					'code'    => $code,
					'message' => wp_strip_all_tags( $message ),
				),
			)
		);
		return $response;
	}

	/* ------------------------------------------------------------------
	 * JSON-RPC
	 * ------------------------------------------------------------------ */

	public static function handle( \WP_REST_Request $request ): \WP_REST_Response {
		$message = json_decode( (string) $request->get_body(), true );
		if ( JSON_ERROR_NONE !== json_last_error() ) {
			return self::error( null, self::PARSE_ERROR, 'Parse error: the body is not valid JSON.', 400 );
		}
		if ( ! is_array( $message ) || array() === $message ) {
			return self::error( null, self::INVALID_REQUEST, 'Invalid request: expected one JSON-RPC message object.', 400 );
		}
		if ( self::is_list( $message ) ) {
			return self::error( null, self::INVALID_REQUEST, 'Batch requests are not supported: send one message per POST.', 400 );
		}
		if ( '2.0' !== ( $message['jsonrpc'] ?? null ) ) {
			return self::error( null, self::INVALID_REQUEST, 'Invalid request: "jsonrpc" must be "2.0".', 400 );
		}

		if ( ! isset( $message['method'] ) ) {
			// A JSON-RPC response (older revisions allowed clients to send them). This server sends no requests: accept and ignore.
			if ( array_key_exists( 'id', $message ) && ( array_key_exists( 'result', $message ) || array_key_exists( 'error', $message ) ) ) {
				return new \WP_REST_Response( null, 202 );
			}
			return self::error( null, self::INVALID_REQUEST, 'Invalid request: "method" is missing.', 400 );
		}
		if ( ! is_string( $message['method'] ) ) {
			return self::error( null, self::INVALID_REQUEST, 'Invalid request: "method" must be a string.', 400 );
		}

		// Notifications (notifications/initialized, notifications/cancelled ...): accepted, no answer.
		if ( ! array_key_exists( 'id', $message ) ) {
			return new \WP_REST_Response( null, 202 );
		}
		$id = $message['id'];
		if ( ! is_string( $id ) && ! is_int( $id ) ) {
			return self::error( null, self::INVALID_REQUEST, 'Invalid request: "id" must be a string or an integer.', 400 );
		}

		$method = $message['method'];
		$params = $message['params'] ?? array();
		if ( ! is_array( $params ) || self::is_list( $params ) ) {
			return self::error( $id, self::INVALID_PARAMS, 'Invalid params: "params" must be an object.', 400 );
		}

		$meta    = isset( $params['_meta'] ) && is_array( $params['_meta'] ) ? $params['_meta'] : array();
		$version = $meta[ self::META_VERSION ] ?? null;
		if ( 'initialize' !== $method && null !== $version ) {
			return self::modern( $request, $id, $method, $params, $meta, $version );
		}
		return self::legacy( $request, $id, $method, $params );
	}

	/**
	 * Revision 2026-07-28: every request carries its version and client capabilities in params._meta,
	 * mirrored in the headers MCP-Protocol-Version, Mcp-Method and (tools/call) Mcp-Name.
	 *
	 * @param mixed $version
	 */
	private static function modern( \WP_REST_Request $request, $id, string $method, array $params, array $meta, $version ): \WP_REST_Response {
		if ( ! is_string( $version ) || ! in_array( $version, self::MODERN, true ) ) {
			return self::error(
				$id,
				self::UNSUPPORTED,
				'Unsupported protocol version',
				400,
				array(
					'supported' => self::supported_versions(),
					'requested' => is_scalar( $version ) ? (string) $version : '',
				)
			);
		}
		$header = (string) $request->get_header( 'mcp_protocol_version' );
		if ( $header !== $version ) {
			return self::error( $id, self::HEADER_MISMATCH, 'Header mismatch: MCP-Protocol-Version must be sent and match _meta ' . self::META_VERSION . '.', 400 );
		}
		if ( (string) $request->get_header( 'mcp_method' ) !== $method ) {
			return self::error( $id, self::HEADER_MISMATCH, 'Header mismatch: Mcp-Method must be sent and match the method of the body.', 400 );
		}
		if ( 'tools/call' === $method && ! self::name_header_matches( (string) $request->get_header( 'mcp_name' ), $params['name'] ?? null ) ) {
			return self::error( $id, self::HEADER_MISMATCH, 'Header mismatch: Mcp-Name must be sent and match params.name.', 400 );
		}
		if ( ! isset( $meta[ self::META_CAPABILITIES ] ) || ! is_array( $meta[ self::META_CAPABILITIES ] ) ) {
			return self::error( $id, self::INVALID_PARAMS, 'Invalid params: _meta ' . self::META_CAPABILITIES . ' is required.', 400 );
		}

		switch ( $method ) {
			case 'server/discover':
				return self::result(
					$id,
					array(
						'supportedVersions' => self::supported_versions(),
						'capabilities'      => self::capabilities(),
						'instructions'      => self::instructions(),
					),
					true
				);
			case 'ping':
				return self::result( $id, array(), true );
			case 'tools/list':
				return self::result( $id, array( 'tools' => self::tools() ), true );
			case 'tools/call':
				return self::call_tool( $id, $params, true );
		}
		return self::error( $id, self::METHOD_NOT_FOUND, 'Method not found: ' . $method, 404 );
	}

	/** Revisions 2024-11-05 to 2025-11-25: initialize handshake, version in the MCP-Protocol-Version header. */
	private static function legacy( \WP_REST_Request $request, $id, string $method, array $params ): \WP_REST_Response {
		if ( 'initialize' === $method ) {
			$requested = isset( $params['protocolVersion'] ) && is_string( $params['protocolVersion'] ) ? $params['protocolVersion'] : '';
			return self::result(
				$id,
				array(
					'protocolVersion' => in_array( $requested, self::LEGACY, true ) ? $requested : self::LEGACY[0],
					'capabilities'    => self::capabilities(),
					'serverInfo'      => self::server_info(),
					'instructions'    => self::instructions(),
				)
			);
		}

		$header = (string) $request->get_header( 'mcp_protocol_version' );
		if ( '' !== $header && ! in_array( $header, self::LEGACY, true ) ) {
			if ( in_array( $header, self::MODERN, true ) ) {
				return self::error( $id, self::INVALID_PARAMS, 'Invalid params: _meta ' . self::META_VERSION . ' is required for protocol version ' . $header . '.', 400 );
			}
			return self::error(
				$id,
				self::UNSUPPORTED,
				'Unsupported protocol version',
				400,
				array(
					'supported' => self::supported_versions(),
					'requested' => $header,
				)
			);
		}

		switch ( $method ) {
			case 'ping':
				return self::result( $id, array() );
			case 'tools/list':
				return self::result( $id, array( 'tools' => self::tools() ) );
			case 'tools/call':
				return self::call_tool( $id, $params, false );
		}
		return self::error( $id, self::METHOD_NOT_FOUND, 'Method not found: ' . $method );
	}

	/* ------------------------------------------------------------------
	 * Tools
	 * ------------------------------------------------------------------ */

	/** MCP tool name of an ability: geode/list-changes -> geode_list_changes. */
	public static function tool_name( string $ability ): string {
		return str_replace( array( '/', '-' ), '_', $ability );
	}

	/**
	 * Abilities the current user may call, keyed by tool name, in the order of the definitions.
	 *
	 * @return array<string,array{ability:string,def:array}>
	 */
	private static function catalog(): array {
		$out = array();
		foreach ( Abilities::definitions() as $ability => $def ) {
			if ( ! is_array( $def ) || ! isset( $def['execute'] ) || ! current_user_can( Abilities::capability( $def ) ) ) {
				continue;
			}
			$name = self::tool_name( (string) $ability );
			if ( ! isset( $out[ $name ] ) ) {
				$out[ $name ] = array(
					'ability' => (string) $ability,
					'def'     => $def,
				);
			}
		}
		return $out;
	}

	/** Tool definitions for tools/list. */
	public static function tools(): array {
		$tools = array();
		foreach ( self::catalog() as $name => $entry ) {
			$def      = $entry['def'];
			$readonly = ! empty( $def['readonly'] );
			$label    = (string) ( $def['label'] ?? $entry['ability'] );
			$tools[]  = array(
				'name'        => $name,
				'title'       => $label,
				'description' => (string) ( $def['description'] ?? '' ),
				'inputSchema' => self::json_schema( Abilities::input_schema( $def ) ),
				'annotations' => array(
					'title'           => $label,
					'readOnlyHint'    => $readonly,
					'destructiveHint' => ! $readonly && ! empty( $def['destructive'] ),
					'idempotentHint'  => $readonly || ! empty( $def['idempotent'] ),
					'openWorldHint'   => ! empty( $def['open_world'] ),
				),
			);
		}
		return $tools;
	}

	/** Schema for JSON output: empty "properties" lists become objects. */
	private static function json_schema( array $schema ) {
		foreach ( $schema as $key => $value ) {
			if ( 'properties' === $key && is_array( $value ) ) {
				if ( array() === $value ) {
					$schema[ $key ] = new \stdClass();
					continue;
				}
				foreach ( $value as $property => $sub ) {
					$schema[ $key ][ $property ] = is_array( $sub ) ? self::json_schema( $sub ) : $sub;
				}
			} elseif ( 'items' === $key && is_array( $value ) ) {
				$schema[ $key ] = self::json_schema( $value );
			}
		}
		return $schema;
	}

	/** tools/call: unknown tools are protocol errors, failures of the tool are results with isError. */
	private static function call_tool( $id, array $params, bool $modern ): \WP_REST_Response {
		$name      = $params['name'] ?? null;
		$arguments = $params['arguments'] ?? array();
		if ( ! is_string( $name ) || '' === $name ) {
			return self::error( $id, self::INVALID_PARAMS, 'Invalid params: "name" is required.', $modern ? 400 : 200 );
		}
		if ( ! is_array( $arguments ) || self::is_list( $arguments ) ) {
			return self::error( $id, self::INVALID_PARAMS, 'Invalid params: "arguments" must be an object.', $modern ? 400 : 200 );
		}
		$catalog = self::catalog();
		if ( ! isset( $catalog[ $name ] ) ) {
			return self::error( $id, self::INVALID_PARAMS, 'Unknown tool: ' . $name );
		}
		if ( ! self::within_rate_limit() ) {
			return self::result( $id, self::tool_error( 'Too many tool calls from this user in the last minute. Wait a minute and try again.' ), $modern );
		}
		$result = Abilities::run( $catalog[ $name ]['ability'], $catalog[ $name ]['def'], $arguments );
		if ( is_wp_error( $result ) ) {
			return self::result( $id, self::tool_error( $result->get_error_message() ), $modern );
		}
		$text = (string) wp_json_encode( $result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		$out  = array(
			'content' => array(
				array(
					'type' => 'text',
					'text' => $text,
				),
			),
			'isError' => false,
		);
		if ( is_array( $result ) && ! self::is_list( $result ) ) {
			$out['structuredContent'] = array() === $result ? new \stdClass() : $result;
		}
		return self::result( $id, $out, $modern );
	}

	private static function tool_error( string $message ): array {
		return array(
			'content' => array(
				array(
					'type' => 'text',
					'text' => wp_strip_all_tags( $message ),
				),
			),
			'isError' => true,
		);
	}

	/**
	 * Optional limit of tool calls per user and minute. Off by default: without the filter geode/mcp/rate_limit
	 * nothing is counted and no transient is read or written. With a limit the count is kept in a transient, so it
	 * also works without an object cache.
	 */
	private static function within_rate_limit(): bool {
		/**
		 * Tool calls per user and minute. 0 (default) means no limit.
		 *
		 * @param int $limit Default 0.
		 */
		$limit = (int) apply_filters( 'geode/mcp/rate_limit', 0 );
		if ( $limit <= 0 ) {
			return true;
		}
		$key    = 'geode_mcp_rate_' . get_current_user_id();
		$window = (int) floor( time() / MINUTE_IN_SECONDS );
		$data   = get_transient( $key );
		if ( ! is_array( $data ) || ( $data['window'] ?? null ) !== $window ) {
			$data = array(
				'window' => $window,
				'count'  => 0,
			);
		}
		++$data['count'];
		set_transient( $key, $data, 2 * MINUTE_IN_SECONDS );
		return $data['count'] <= $limit;
	}

	/* ------------------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------------------ */

	private static function server_info(): array {
		return array(
			'name'    => 'geode',
			'title'   => 'GEODE – SEO & GEO by taismo',
			'version' => GEODE_VERSION,
		);
	}

	private static function capabilities(): array {
		return array( 'tools' => array( 'listChanged' => false ) );
	}

	private static function supported_versions(): array {
		return array_merge( self::MODERN, self::LEGACY );
	}

	private static function instructions(): string {
		return 'GEODE manages the SEO and GEO data of this WordPress site: titles, descriptions, robots, structured data (JSON-LD), sitemaps, robots.txt, llms.txt and redirects. Call geode_get_status first. Write tools are previews by default (dry_run true); repeat a call with dry_run false to apply it. Every change is logged: geode_list_changes shows it, geode_revert_change undoes it.';
	}

	/** Mcp-Name header: plain value or "=?base64?...?=" (UTF-8, Base64), compared with params.name. */
	private static function name_header_matches( string $header, $name ): bool {
		if ( ! is_string( $name ) || '' === $header ) {
			return false;
		}
		$prefix = '=?base64?';
		if ( 0 === strpos( $header, $prefix ) && '?=' === substr( $header, -2 ) && strlen( $header ) > strlen( $prefix ) + 2 ) {
			// The sentinel form of the transport: compare the encoded body value instead of decoding the header.
			return substr( $header, strlen( $prefix ), -2 ) === base64_encode( $name ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- header encoding defined by the MCP transport, no obfuscation.
		}
		return $header === $name;
	}

	/** A JSON array (list), not an object. An empty array counts as object. */
	private static function is_list( array $value ): bool {
		if ( array() === $value ) {
			return false;
		}
		return array_keys( $value ) === range( 0, count( $value ) - 1 );
	}

	/** Successful answer. Modern answers carry resultType and the server info in _meta. */
	private static function result( $id, array $result, bool $modern = false ): \WP_REST_Response {
		if ( $modern ) {
			$result          = array( 'resultType' => 'complete' ) + $result;
			$result['_meta'] = array( self::META_SERVER_INFO => self::server_info() );
		}
		return new \WP_REST_Response(
			array(
				'jsonrpc' => '2.0',
				'id'      => $id,
				'result'  => array() === $result ? new \stdClass() : $result,
			),
			200
		);
	}

	/**
	 * JSON-RPC error. Without a readable id the answer has no id (MCP transport rules).
	 *
	 * @param mixed $data
	 */
	private static function error( $id, int $code, string $message, int $status = 200, $data = null ): \WP_REST_Response {
		$error = array(
			'code'    => $code,
			'message' => $message,
		);
		if ( null !== $data ) {
			$error['data'] = $data;
		}
		$body = array( 'jsonrpc' => '2.0' );
		if ( null !== $id ) {
			$body['id'] = $id;
		}
		$body['error'] = $error;
		return new \WP_REST_Response( $body, $status );
	}
}
