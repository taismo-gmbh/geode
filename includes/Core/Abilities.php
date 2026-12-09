<?php
/**
 * Registers module abilities with the WordPress Abilities API (WordPress 6.9+).
 * The Abilities API exposes them via REST, the official MCP Adapter as MCP tools. GEODE's own MCP server
 * (Mcp\Server) uses the same definitions and the same execution path (run()), also without the Abilities API.
 *
 * Rules for every write ability (enforced here, not by each module):
 * - "dry_run" defaults to TRUE: nothing is written unless the caller sends dry_run=false.
 * - unknown input properties are rejected (additionalProperties=false).
 * - the response always says whether it was a dry run.
 *
 * @package Geode
 */

namespace Geode\Core;

defined( 'ABSPATH' ) || exit;

final class Abilities {

	const CATEGORY = 'geode';

	public static function init(): void {
		add_action( 'wp_abilities_api_categories_init', array( __CLASS__, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( __CLASS__, 'register_all' ) );
	}

	public static function available(): bool {
		return function_exists( 'wp_register_ability' );
	}

	public static function register_category(): void {
		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}
		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'GEODE SEO & GEO', 'geode' ),
				'description' => __( 'Read and change SEO and AI visibility data: meta data, structured data, sitemaps, robots.txt, llms.txt and redirects.', 'geode' ),
			)
		);
	}

	public static function register_all(): void {
		foreach ( self::definitions() as $name => $args ) {
			self::register( $name, $args );
		}
		/** Add-ons register further abilities through self::register() (or the filter geode/ability_definitions). */
		do_action( 'geode/abilities' );
	}

	/**
	 * Ability definitions as returned by Module::abilities(): core, active modules and add-ons.
	 * Used for the Abilities API, the MCP server and the self-report of geode/get-status.
	 */
	public static function definitions(): array {
		$out = self::core_abilities();
		foreach ( Plugin::instance()->active_modules() as $module ) {
			$out = array_merge( $out, $module->abilities() );
		}
		/**
		 * Further ability definitions (format of Module::abilities()), e.g. from add-ons.
		 *
		 * @param array<string,array<string,mixed>> $out Definitions keyed by ability name.
		 */
		$out = apply_filters( 'geode/ability_definitions', $out );
		return is_array( $out ) ? $out : array();
	}

	/** Capability needed to use an ability (default: edit SEO data). */
	public static function capability( array $def ): string {
		return (string) ( $def['capability'] ?? Installer::CAP_EDIT );
	}

	/**
	 * Input schema of an ability as a PHP array: the declared properties, "dry_run" for write abilities,
	 * no unknown properties. "properties" stays an array here (also when empty), so it can be used with
	 * rest_validate_value_from_schema(); JSON output turns an empty list into an object.
	 */
	public static function input_schema( array $def ): array {
		$properties = (array) ( $def['input'] ?? array() );
		if ( empty( $def['readonly'] ) ) {
			$properties['dry_run'] = array(
				'type'        => 'boolean',
				'default'     => true,
				'description' => 'Preview only. Nothing is saved unless dry_run is false. Always preview first.',
			);
		}
		$schema = array(
			'type'                 => 'object',
			'properties'           => $properties,
			'additionalProperties' => false,
		);
		if ( ! empty( $def['required'] ) ) {
			$schema['required'] = array_values( $def['required'] );
		}
		return $schema;
	}

	/**
	 * Run the execute callback of a definition: dry run handling and the "dry_run"/"note" keys of the result.
	 * Input must be validated and the permission checked before (Abilities API or run()).
	 *
	 * @param mixed $input
	 * @return array|\WP_Error
	 */
	public static function invoke( array $def, $input ) {
		$readonly = ! empty( $def['readonly'] );
		$input    = is_array( $input ) ? $input : array();
		$dry_run  = $readonly ? false : ( ! array_key_exists( 'dry_run', $input ) || false !== $input['dry_run'] );
		unset( $input['dry_run'] );
		$result = call_user_func( $def['execute'], $input, $dry_run );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( ! $readonly && is_array( $result ) ) {
			$result = array( 'dry_run' => $dry_run ) + $result;
			if ( $dry_run ) {
				$result['note'] = 'Dry run: nothing was saved. Repeat with dry_run=false to apply.';
			}
		}
		return $result;
	}

	/**
	 * Full call of an ability without the Abilities API (GEODE's MCP server): validate the input against the
	 * schema, check the capability of the current user, then invoke(). Same rules as through the Abilities API.
	 *
	 * @param mixed $input
	 * @return array|\WP_Error
	 */
	public static function run( string $name, array $def, $input ) {
		$input  = null === $input ? array() : $input;
		$schema = self::input_schema( $def );
		$valid  = rest_validate_value_from_schema( $input, $schema, 'input' );
		if ( is_wp_error( $valid ) ) {
			return new \WP_Error( 'geode_invalid_input', 'Invalid input for ' . $name . ': ' . $valid->get_error_message(), array( 'status' => 400 ) );
		}
		if ( ! current_user_can( self::capability( $def ) ) ) {
			return new \WP_Error( 'geode_forbidden', 'Your role may not use ' . $name . '.', array( 'status' => 403 ) );
		}
		try {
			return self::invoke( $def, $input );
		} catch ( \Throwable $e ) {
			return new \WP_Error( 'geode_ability_failed', $name . ' failed: ' . $e->getMessage(), array( 'status' => 500 ) );
		}
	}

	public static function register( string $name, array $def ): void {
		if ( ! self::available() ) {
			return;
		}
		$readonly     = ! empty( $def['readonly'] );
		$destructive  = ! empty( $def['destructive'] );
		$input_schema = self::input_schema( $def );
		if ( empty( $input_schema['properties'] ) ) {
			$input_schema['properties'] = new \stdClass();
		}
		if ( empty( $def['required'] ) ) {
			// Calls without any input (e.g. GET .../run) arrive as null; the API applies this default before validating.
			$input_schema['default'] = array();
		}

		$capability = self::capability( $def );

		$args = array(
			'label'               => $def['label'] ?? $name,
			'description'         => $def['description'] ?? '',
			'category'            => self::CATEGORY,
			'input_schema'        => $input_schema,
			'execute_callback'    => static function ( $input = array() ) use ( $def ) {
				return self::invoke( $def, $input );
			},
			'permission_callback' => static function () use ( $capability ) {
				return current_user_can( $capability );
			},
			'meta'                => array(
				'show_in_rest' => true,
				'mcp'          => array( 'public' => true ),
				'annotations'  => array(
					'readonly'    => $readonly,
					'destructive' => $destructive,
					'idempotent'  => ! empty( $def['idempotent'] ) || $readonly,
				),
			),
		);
		if ( ! empty( $def['output'] ) ) {
			$args['output_schema'] = $def['output'];
		}
		wp_register_ability( $name, $args );
	}

	/** Abilities that belong to the core, not to a module. */
	private static function core_abilities(): array {
		return array(
			'geode/get-status'          => array(
				'label'       => __( 'Get GEODE status', 'geode' ),
				'description' => 'Plugin version, active modules, available abilities and site basics. other_seo_plugins lists other active SEO plugins (taken_over false: both print titles, meta tags and schema, so pages carry them twice). Call this first.',
				'readonly'    => true,
				'execute'     => array( __CLASS__, 'exec_status' ),
			),
			'geode/list-posts'          => array(
				'label'       => __( 'List pages with SEO data', 'geode' ),
				'description' => 'Inventory of posts/pages with URL, status, language, page role and all GEODE fields. Use for audits and bulk work.',
				'readonly'    => true,
				'input'       => array(
					'post_type' => array( 'type' => 'string', 'description' => 'Post type, default all handled types.' ),
					'status'    => array( 'type' => 'string', 'enum' => array( 'publish', 'draft', 'future', 'private', 'any' ), 'default' => 'publish' ),
					'search'    => array( 'type' => 'string' ),
					'per_page'  => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'default' => 50 ),
					'page'      => array( 'type' => 'integer', 'minimum' => 1, 'default' => 1 ),
				),
				'execute'     => array( __CLASS__, 'exec_list_posts' ),
			),
			'geode/get-post-fields'     => array(
				'label'       => __( 'Get SEO fields of a page', 'geode' ),
				'description' => 'All GEODE fields of one post, with field definitions (type, allowed options).',
				'readonly'    => true,
				'input'       => array( 'post_id' => array( 'type' => 'integer' ) ),
				'required'    => array( 'post_id' ),
				'execute'     => array( __CLASS__, 'exec_get_post_fields' ),
			),
			'geode/update-post-fields'  => array(
				'label'       => __( 'Update SEO fields of pages', 'geode' ),
				'description' => 'Change GEODE fields (title, description, robots, role, ...) of up to 100 posts at once. Unknown fields are rejected. Does not change the post modified date.',
				'idempotent'  => true,
				'input'       => array(
					'items' => array(
						'type'     => 'array',
						'maxItems' => 100,
						'items'    => array(
							'type'                 => 'object',
							'properties'           => array(
								'post_id' => array( 'type' => 'integer' ),
								'fields'  => array( 'type' => 'object' ),
							),
							'required'             => array( 'post_id', 'fields' ),
							'additionalProperties' => false,
						),
					),
				),
				'required'    => array( 'items' ),
				'execute'     => array( __CLASS__, 'exec_update_post_fields' ),
			),
			'geode/list-changes'        => array(
				'label'       => __( 'List recent changes', 'geode' ),
				'description' => 'Change log: who changed what and when (UI, AI, import), with before and after values.',
				'readonly'    => true,
				'input'       => array(
					'object_type' => array( 'type' => 'string', 'enum' => array( 'post', 'term', 'setting', 'redirect' ) ),
					'object_id'   => array( 'type' => 'integer' ),
					'limit'       => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'default' => 50 ),
				),
				'execute'     => array( __CLASS__, 'exec_list_changes' ),
			),
			'geode/revert-change'       => array(
				'label'       => __( 'Revert a change', 'geode' ),
				'description' => 'Restore the value before a logged change. The restore is logged as well.',
				'input'       => array( 'change_id' => array( 'type' => 'integer' ) ),
				'required'    => array( 'change_id' ),
				'execute'     => array( __CLASS__, 'exec_revert_change' ),
			),
		);
	}

	public static function exec_status( array $input ): array {
		$plugin  = Plugin::instance();
		$modules = array();
		foreach ( $plugin->modules() as $id => $module ) {
			$modules[] = array(
				'id'     => $id,
				'label'  => $module->label(),
				'active' => $plugin->is_active( $id ),
			);
		}
		return array(
			'plugin'            => 'GEODE',
			'version'           => GEODE_VERSION,
			'site'              => array(
				'name'     => get_bloginfo( 'name' ),
				'url'      => home_url( '/' ),
				'language' => get_bloginfo( 'language' ),
				'timezone' => wp_timezone_string(),
			),
			'modules'           => $modules,
			'abilities'         => array_keys( self::definitions() ),
			'post_types'        => PostFields::post_types(),
			'fields'            => array_keys( PostFields::all() ),
			'other_seo_plugins' => Conflicts::active(),
		);
	}

	public static function exec_list_posts( array $input ): array {
		$types  = PostFields::post_types();
		$type   = isset( $input['post_type'] ) && in_array( $input['post_type'], $types, true ) ? $input['post_type'] : $types;
		$status = $input['status'] ?? 'publish';
		$query  = new \WP_Query(
			array(
				'post_type'      => $type,
				'post_status'    => $status,
				's'              => $input['search'] ?? '',
				'posts_per_page' => (int) ( $input['per_page'] ?? 50 ),
				'paged'          => (int) ( $input['page'] ?? 1 ),
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'no_found_rows'  => false,
			)
		);
		$items  = array();
		$hidden = 0;
		foreach ( $query->posts as $post ) {
			// Unpublished posts only for users who may edit them (see PostFields::map_meta_cap).
			if ( ! current_user_can( PostFields::EDIT_CAP, $post->ID ) ) {
				++$hidden;
				continue;
			}
			$items[] = array(
				'post_id'  => $post->ID,
				'url'      => get_permalink( $post ),
				'type'     => $post->post_type,
				'status'   => $post->post_status,
				'title'    => get_the_title( $post ),
				'modified' => get_post_modified_time( 'c', true, $post ),
				'language' => apply_filters( 'geode/post_language', get_bloginfo( 'language' ), $post ),
				'role'     => PageRole::of( $post ),
				'fields'   => PostFields::values( $post->ID ),
			);
		}
		$result = array(
			'total' => (int) $query->found_posts,
			'pages' => (int) $query->max_num_pages,
			'items' => $items,
		);
		if ( $hidden ) {
			$result['hidden'] = $hidden;
			$result['note']   = 'Some unpublished posts on this page are hidden: your role may not edit them.';
		}
		return $result;
	}

	public static function exec_get_post_fields( array $input ) {
		$post = get_post( (int) $input['post_id'] );
		if ( ! $post || ! current_user_can( PostFields::EDIT_CAP, $post->ID ) ) {
			return new \WP_Error( 'geode_invalid_post', 'Post not found or not accessible with your role.', array( 'status' => 404 ) );
		}
		$definitions = array();
		foreach ( PostFields::all() as $key => $field ) {
			$definitions[ $key ] = array_intersect_key( $field, array_flip( array( 'label', 'type', 'section', 'options', 'description', 'module' ) ) );
		}
		return array(
			'post_id'     => $post->ID,
			'url'         => get_permalink( $post ),
			'role'        => PageRole::of( $post ),
			'values'      => PostFields::values( $post->ID ),
			'definitions' => $definitions,
		);
	}

	public static function exec_update_post_fields( array $input, bool $dry_run ) {
		$results = array();
		foreach ( (array) $input['items'] as $item ) {
			$post_id = (int) ( $item['post_id'] ?? 0 );
			$result  = PostFields::update( $post_id, (array) ( $item['fields'] ?? array() ), $dry_run, 'ability' );
			$results[] = is_wp_error( $result )
				? array( 'post_id' => $post_id, 'error' => $result->get_error_message() )
				: array( 'post_id' => $post_id ) + $result;
		}
		return array( 'results' => $results );
	}

	public static function exec_list_changes( array $input ): array {
		return array( 'changes' => array_values( array_filter( Changelog::query( $input ), array( Changelog::class, 'can_view' ) ) ) );
	}

	public static function exec_revert_change( array $input, bool $dry_run ) {
		$entry = Changelog::get( (int) $input['change_id'] );
		if ( ! $entry || ! Changelog::can_view( $entry ) ) {
			return new \WP_Error( 'geode_change_not_found', 'Change not found.', array( 'status' => 404 ) );
		}
		if ( ! Changelog::can_revert( $entry ) ) {
			return new \WP_Error( 'geode_change_forbidden', 'Your role may not revert this change.', array( 'status' => 403 ) );
		}
		if ( $dry_run ) {
			return array( 'would_restore' => $entry );
		}
		$result = Changelog::revert( (int) $input['change_id'], 'ability' );
		return is_wp_error( $result ) ? $result : array( 'reverted' => $entry['id'] );
	}
}
