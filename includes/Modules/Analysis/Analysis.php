<?php
/**
 * Content analysis (like Yoast SEO Free): SEO and readability checks in the editor, updated while typing,
 * cornerstone content, scores and internal link counts in the post lists, filters by score.
 *
 * Stored per post (derived values, not edited by hand): _geode_seo_score and _geode_readability_score
 * (good|ok|bad|none), plus the link counter keys of Links.
 *
 * @package Geode
 */

namespace Geode\Modules\Analysis;

use Geode\Core\Installer;
use Geode\Core\Module;
use Geode\Core\PostFields;
use Geode\Core\Settings;
use Geode\Modules\Meta\Resolver;

defined( 'ABSPATH' ) || exit;

final class Analysis extends Module {

	const ID             = 'analysis';
	const CORNERSTONE    = '_geode_cornerstone';
	const SEO_SCORE      = '_geode_seo_score';
	const READ_SCORE     = '_geode_readability_score';
	const FILTER         = 'geode_score';
	const SCHEDULE_CHECK = 'geode_links_check';

	public function id(): string {
		return self::ID;
	}

	public function label(): string {
		return __( 'Content analysis', 'geode' );
	}

	public function description(): string {
		return __( 'SEO and readability checks in the editor, cornerstone content, scores and internal link counts in the post lists. No keyword density rule.', 'geode' );
	}

	public function settings_fields(): array {
		return array(
			array(
				'key'     => 'seo_analysis',
				'label'   => __( 'SEO analysis (focus keyword)', 'geode' ),
				'type'    => 'checkbox',
				'default' => true,
			),
			array(
				'key'     => 'readability',
				'label'   => __( 'Readability analysis', 'geode' ),
				'type'    => 'checkbox',
				'default' => true,
			),
			array(
				'key'         => 'cornerstone',
				'label'       => __( 'Cornerstone content', 'geode' ),
				'type'        => 'checkbox',
				'default'     => true,
				'description' => __( 'Mark your most important pages. They are checked more strictly and can be filtered in the post lists.', 'geode' ),
			),
			array(
				'key'         => 'link_counter',
				'label'       => __( 'Internal link counter', 'geode' ),
				'type'        => 'checkbox',
				'default'     => true,
				'description' => __( 'Shows in the post lists how many internal links a post has and how many posts link to it. Existing content is counted in the background.', 'geode' ),
			),
		);
	}

	public function post_fields(): array {
		if ( ! self::opt( 'cornerstone' ) ) {
			return array();
		}
		return array(
			array(
				'key'         => self::CORNERSTONE,
				'label'       => __( 'Cornerstone content', 'geode' ),
				'type'        => 'checkbox',
				'section'     => 'search',
				'description' => __( 'One of the most important pages of the site: checked more strictly (at least 900 words).', 'geode' ),
			),
		);
	}

	public function register(): void {
		add_action( 'save_post', array( __CLASS__, 'on_save' ), 20, 2 );
		add_action( 'geode/post_meta_changed', array( __CLASS__, 'on_meta_changed' ), 20, 1 );
		add_action( Links::CRON, array( Links::class, 'cron' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'rest_routes' ) );
		if ( ! is_admin() ) {
			return;
		}
		add_action( 'geode/metabox/after', array( __CLASS__, 'panel' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_init', array( __CLASS__, 'list_hooks' ) );
		add_action( 'restrict_manage_posts', array( __CLASS__, 'list_filter' ) );
		add_action( 'pre_get_posts', array( __CLASS__, 'apply_filter' ) );
	}

	/** Setting with its default; switches default to on. */
	private static function opt( string $key ): bool {
		return (bool) Settings::get( self::ID, $key, true );
	}

	/* ------------------------------------------------------------------
	 * Analysis of a post
	 * ------------------------------------------------------------------ */

	/**
	 * Analyse a post, optionally with values from the editor that are not saved yet.
	 *
	 * @param \WP_Post $post Post.
	 * @param array    $live title, content, slug, seo_title, description, keyword, cornerstone (unsaved values).
	 */
	public static function analyze( \WP_Post $post, array $live = array() ): array {
		$data = get_object_vars( $post );
		foreach ( array( 'title' => 'post_title', 'content' => 'post_content', 'slug' => 'post_name' ) as $in => $field ) {
			if ( array_key_exists( $in, $live ) ) {
				$data[ $field ] = (string) $live[ $in ];
			}
		}
		$clone = new \WP_Post( (object) $data );

		$title_field = array_key_exists( 'seo_title', $live ) ? trim( (string) $live['seo_title'] ) : trim( (string) get_post_meta( $post->ID, '_geode_title', true ) );
		$desc_field  = array_key_exists( 'description', $live ) ? trim( (string) $live['description'] ) : trim( (string) get_post_meta( $post->ID, '_geode_description', true ) );
		$seo_title   = '' !== $title_field ? Resolver::replace( $title_field, Resolver::post_vars( $clone, false, $title_field ) ) : Resolver::post_title( $clone, false, false );
		$description = '' !== $desc_field ? Resolver::replace( $desc_field, Resolver::post_vars( $clone, false, $desc_field ) ) : Resolver::post_description( $clone, false, false );
		$keyword     = array_key_exists( 'keyword', $live ) ? (string) $live['keyword'] : (string) get_post_meta( $post->ID, '_geode_focus_keyword', true );
		$cornerstone = array_key_exists( 'cornerstone', $live ) ? ! empty( $live['cornerstone'] ) : (bool) get_post_meta( $post->ID, self::CORNERSTONE, true );
		$slug        = '' !== $clone->post_name ? $clone->post_name : sanitize_title( $clone->post_title );

		return Analyzer::run(
			array(
				'title'       => $clone->post_title,
				'seo_title'   => $seo_title,
				'description' => $description,
				'slug'        => $slug,
				'content'     => $clone->post_content,
				'keyword'     => $keyword,
				'language'    => self::language( $post ),
				'cornerstone' => $cornerstone && self::opt( 'cornerstone' ),
				'post_id'     => $post->ID,
			)
		);
	}

	/** Two-letter language of a post (WPML if present, else the site language). */
	private static function language( \WP_Post $post ): string {
		$code = apply_filters( 'wpml_element_language_code', null, array( 'element_id' => $post->ID, 'element_type' => 'post_' . $post->post_type ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API filter.
		$code = is_string( $code ) && '' !== $code ? $code : get_locale();
		return strtolower( substr( $code, 0, 2 ) );
	}

	/** Store scores (and link counts) after the post and the GEODE fields are saved. */
	public static function on_save( $post_id, $post ): void {
		if ( ! $post instanceof \WP_Post || wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) || 'auto-draft' === $post->post_status ) {
			return;
		}
		if ( ! in_array( $post->post_type, PostFields::post_types(), true ) ) {
			return;
		}
		self::store_scores( $post );
		if ( self::opt( 'link_counter' ) ) {
			Links::count_post( (int) $post->ID );
		}
	}

	/** @var array<int,true> Posts whose GEODE fields changed in this request. */
	private static $pending = array();

	/**
	 * GEODE fields changed (UI, REST, import, AI): rescore once at the end of the request.
	 *
	 * @param int $post_id Post id.
	 */
	public static function on_meta_changed( $post_id ): void {
		if ( ! self::$pending ) {
			add_action( 'shutdown', array( __CLASS__, 'rescore_pending' ) );
		}
		self::$pending[ (int) $post_id ] = true;
	}

	public static function rescore_pending(): void {
		foreach ( array_keys( self::$pending ) as $post_id ) {
			$post = get_post( (int) $post_id );
			if ( $post instanceof \WP_Post && in_array( $post->post_type, PostFields::post_types(), true ) ) {
				self::store_scores( $post );
			}
		}
		self::$pending = array();
	}

	private static function store_scores( \WP_Post $post ): void {
		$result  = self::analyze( $post );
		$keyword = trim( (string) get_post_meta( $post->ID, '_geode_focus_keyword', true ) );
		update_post_meta( $post->ID, self::SEO_SCORE, '' !== $keyword ? $result['seo']['score'] : 'none' );
		update_post_meta( $post->ID, self::READ_SCORE, '' !== $result['readability']['score'] ? $result['readability']['score'] : 'none' );
	}

	/* ------------------------------------------------------------------
	 * Editor
	 * ------------------------------------------------------------------ */

	public static function assets( $hook ): void {
		if ( ! in_array( $hook, array( 'post.php', 'post-new.php', 'edit.php' ), true ) ) {
			return;
		}
		wp_enqueue_style( 'geode-analysis', GEODE_URL . 'assets/analysis.css', array(), GEODE_VERSION );
		if ( 'edit.php' !== $hook ) {
			wp_enqueue_script( 'geode-analysis', GEODE_URL . 'assets/analysis.js', array( 'wp-api-fetch' ), GEODE_VERSION, true );
		}
	}

	/** Panel at the end of the GEODE meta box. */
	public static function panel( $post ): void {
		if ( ! $post instanceof \WP_Post || ( ! self::opt( 'seo_analysis' ) && ! self::opt( 'readability' ) ) ) {
			return;
		}
		echo '<div id="geode-analysis" class="geode-analysis" data-post="' . esc_attr( (string) $post->ID ) . '">';
		echo '<div class="geode-analysis-body">' . self::render( self::analyze( $post ) ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render() escapes every value.
		echo '<p><button type="button" class="button geode-analysis-refresh">' . esc_html__( 'Check again', 'geode' ) . '</button> <span class="description">' . esc_html__( 'Updates while you edit; saved values count for the post list.', 'geode' ) . '</span></p>';
		echo '</div>';
	}

	/** HTML of the result; every value escaped here. */
	public static function render( array $result ): string {
		$labels = self::labels();
		$html   = '';
		$parts  = array();
		if ( self::opt( 'seo_analysis' ) ) {
			$parts['seo'] = __( 'SEO', 'geode' );
		}
		if ( self::opt( 'readability' ) ) {
			$parts['readability'] = __( 'Readability', 'geode' );
		}
		foreach ( $parts as $key => $title ) {
			$score = (string) ( $result[ $key ]['score'] ?? '' );
			$html .= '<h4>' . self::dot( $score ) . esc_html( $title ) . ( '' !== $score ? ': ' . esc_html( $labels[ $score ] ) : '' ) . '</h4><ul>';
			foreach ( (array) ( $result[ $key ]['checks'] ?? array() ) as $check ) {
				$html .= '<li>' . self::dot( (string) $check['status'] ) . '<span>' . esc_html( (string) $check['text'] ) . '</span></li>';
			}
			$html .= '</ul>';
		}
		$stats = (array) ( $result['stats'] ?? array() );
		/* translators: 1: number of words, 2: reading time in minutes */
		$line = sprintf( __( '%1$d words, about %2$d min reading time', 'geode' ), (int) ( $stats['words'] ?? 0 ), (int) ( $stats['minutes'] ?? 1 ) );
		if ( isset( $stats['flesch'] ) && null !== $stats['flesch'] ) {
			/* translators: %d: Flesch reading ease */
			$line .= ', ' . sprintf( __( 'Flesch %d', 'geode' ), (int) $stats['flesch'] );
		}
		return $html . '<p class="description">' . esc_html( $line ) . '</p>';
	}

	private static function labels(): array {
		return array(
			'good' => __( 'good', 'geode' ),
			'ok'   => __( 'can be improved', 'geode' ),
			'bad'  => __( 'problem', 'geode' ),
			'none' => __( 'no focus keyword', 'geode' ),
		);
	}

	private static function dot( string $status ): string {
		$status = in_array( $status, array( 'good', 'ok', 'bad' ), true ) ? $status : 'none';
		$labels = self::labels();
		return '<span class="geode-dot geode-' . esc_attr( $status ) . '" aria-hidden="true"></span><span class="screen-reader-text">' . esc_html( $labels[ $status ] ) . ': </span>';
	}

	/* ------------------------------------------------------------------
	 * REST: live analysis from the editor
	 * ------------------------------------------------------------------ */

	public static function rest_routes(): void {
		register_rest_route(
			'geode/v1',
			'/analyze',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'rest_analyze' ),
				'permission_callback' => static function ( \WP_REST_Request $request ) {
					$id = (int) $request->get_param( 'post_id' );
					return $id > 0 && current_user_can( Installer::CAP_EDIT ) && current_user_can( 'edit_post', $id );
				},
				// Read only: nothing of the request is stored. Every argument is still sanitized for its kind.
				'args'                => array(
					'post_id'     => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
					'title'       => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'content'     => array(
						'type'              => 'string',
						'sanitize_callback' => 'wp_kses_post',
					),
					'slug'        => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_title',
					),
					'seo_title'   => array(
						'type'              => 'string',
						'sanitize_callback' => array( __CLASS__, 'sanitize_template_arg' ),
					),
					'description' => array(
						'type'              => 'string',
						'sanitize_callback' => array( __CLASS__, 'sanitize_template_arg' ),
					),
					'keyword'     => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'cornerstone' => array(
						'type'              => array( 'string', 'boolean' ),
						'sanitize_callback' => 'rest_sanitize_boolean',
					),
				),
			)
		);
	}

	/** @return \WP_REST_Response|\WP_Error */
	/** REST argument with template variables (%sitename%, %sep%): sanitize_text_field() that keeps them. */
	public static function sanitize_template_arg( $value ): string {
		return \Geode\Core\Settings::sanitize_text( $value, false );
	}

	public static function rest_analyze( \WP_REST_Request $request ) {
		$post = get_post( (int) $request->get_param( 'post_id' ) );
		if ( ! $post instanceof \WP_Post ) {
			return new \WP_Error( 'geode_not_found', __( 'Post not found.', 'geode' ), array( 'status' => 404 ) );
		}
		$live = array();
		foreach ( array( 'title', 'content', 'slug', 'seo_title', 'description', 'keyword', 'cornerstone' ) as $key ) {
			if ( null !== $request->get_param( $key ) ) {
				$live[ $key ] = $request->get_param( $key );
			}
		}
		$result = self::analyze( $post, $live );
		return rest_ensure_response(
			array(
				'html'   => self::render( $result ),
				'result' => $result,
			)
		);
	}

	/* ------------------------------------------------------------------
	 * Post lists: columns, filter
	 * ------------------------------------------------------------------ */

	public static function list_hooks(): void {
		foreach ( PostFields::post_types() as $type ) {
			add_filter( "manage_{$type}_posts_columns", array( __CLASS__, 'columns' ) );
			add_action( "manage_{$type}_posts_custom_column", array( __CLASS__, 'column' ), 10, 2 );
		}
		if ( self::opt( 'link_counter' ) && false === get_transient( self::SCHEDULE_CHECK ) ) {
			set_transient( self::SCHEDULE_CHECK, 1, HOUR_IN_SECONDS );
			Links::maybe_schedule();
		}
	}

	/** @param array $columns Columns. */
	public static function columns( $columns ) {
		$columns = is_array( $columns ) ? $columns : array();
		if ( self::opt( 'seo_analysis' ) || self::opt( 'readability' ) ) {
			$columns['geode_seo'] = __( 'SEO', 'geode' );
		}
		if ( self::opt( 'link_counter' ) ) {
			$columns['geode_links'] = __( 'Links', 'geode' );
		}
		return $columns;
	}

	/**
	 * @param string $column  Column key.
	 * @param int    $post_id Post id.
	 */
	public static function column( $column, $post_id ): void {
		$post_id = (int) $post_id;
		if ( 'geode_seo' === $column ) {
			$labels = self::labels();
			$out    = '';
			if ( self::opt( 'seo_analysis' ) ) {
				$seo  = (string) get_post_meta( $post_id, self::SEO_SCORE, true );
				$seo  = '' !== $seo ? $seo : 'none';
				$out .= '<span title="' . esc_attr( __( 'SEO', 'geode' ) . ': ' . ( $labels[ $seo ] ?? $seo ) ) . '">' . self::dot( $seo ) . '</span>';
			}
			if ( self::opt( 'readability' ) ) {
				$read = (string) get_post_meta( $post_id, self::READ_SCORE, true );
				$read = '' !== $read ? $read : 'none';
				$out .= '<span title="' . esc_attr( __( 'Readability', 'geode' ) . ': ' . ( $labels[ $read ] ?? $read ) ) . '">' . self::dot( $read ) . '</span>';
			}
			if ( self::opt( 'cornerstone' ) && get_post_meta( $post_id, self::CORNERSTONE, true ) ) {
				$out .= ' <span class="geode-cornerstone" title="' . esc_attr__( 'Cornerstone content', 'geode' ) . '">&#9733;</span>';
			}
			echo $out; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts above.
		} elseif ( 'geode_links' === $column ) {
			$targets = get_post_meta( $post_id, Links::TARGETS, true );
			if ( '' === $targets ) {
				echo '<span class="description">' . esc_html__( 'not counted yet', 'geode' ) . '</span>';
				return;
			}
			$out_count = (int) get_post_meta( $post_id, Links::OUT, true );
			$in_count  = Links::incoming( $post_id );
			echo '<span title="' . esc_attr__( 'Internal links in this post', 'geode' ) . '">&#8599; ' . esc_html( (string) $out_count ) . '</span> &middot; <span title="' . esc_attr__( 'Posts that link here', 'geode' ) . '">&#8601; ' . esc_html( (string) $in_count ) . '</span>';
		}
	}

	/** @param string $post_type Post type of the list. */
	public static function list_filter( $post_type ): void {
		if ( ! in_array( (string) $post_type, PostFields::post_types(), true ) ) {
			return;
		}
		$current = isset( $_GET[ self::FILTER ] ) ? sanitize_key( wp_unslash( $_GET[ self::FILTER ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- list filter, read only.
		$options = array(
			''            => __( 'All SEO scores', 'geode' ),
			'bad'         => __( 'SEO: problem', 'geode' ),
			'ok'          => __( 'SEO: can be improved', 'geode' ),
			'good'        => __( 'SEO: good', 'geode' ),
			'none'        => __( 'SEO: no focus keyword', 'geode' ),
			'cornerstone' => __( 'Cornerstone content', 'geode' ),
		);
		echo '<select name="' . esc_attr( self::FILTER ) . '">';
		foreach ( $options as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '" ' . selected( $current, $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
	}

	/** @param \WP_Query $query Query of the post list. */
	public static function apply_filter( $query ): void {
		if ( ! $query instanceof \WP_Query || ! $query->is_main_query() || ! is_admin() ) {
			return;
		}
		$value = isset( $_GET[ self::FILTER ] ) ? sanitize_key( wp_unslash( $_GET[ self::FILTER ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- list filter, read only.
		if ( '' === $value ) {
			return;
		}
		$meta = (array) $query->get( 'meta_query' );
		if ( 'cornerstone' === $value ) {
			$meta[] = array(
				'key'   => self::CORNERSTONE,
				'value' => '1',
			);
		} elseif ( in_array( $value, array( 'good', 'ok', 'bad', 'none' ), true ) ) {
			$meta[] = array(
				'key'   => self::SEO_SCORE,
				'value' => $value,
			);
		}
		$query->set( 'meta_query', $meta );
	}

	/* ------------------------------------------------------------------
	 * Abilities
	 * ------------------------------------------------------------------ */

	public function abilities(): array {
		return array(
			'geode/analyze-post' => array(
				'label'       => __( 'Analyse a post', 'geode' ),
				'description' => 'SEO and readability checks of a post as GEODE shows them in the editor (saved values): focus keyword in SEO title, description, URL, H1, introduction, subheadings, alt texts; links, length, title and description length; sentence and paragraph length, subheadings, Flesch, transition words, passive voice. No keyword density rule.',
				'readonly'    => true,
				'input'       => array(
					'post_id' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
				),
				'required'    => array( 'post_id' ),
				'execute'     => array( $this, 'ability_analyze' ),
			),
			'geode/count-links'  => array(
				'label'       => __( 'Count internal links', 'geode' ),
				'description' => 'Counts the internal links of posts that were never counted, one batch of up to 50 posts per call; call again while "remaining" is above 0. restart:true forgets all counts first (e.g. after a permalink change). The dry run only reports how many posts are left.',
				'input'       => array(
					'restart' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
				'execute'     => array( $this, 'ability_count_links' ),
			),
		);
	}

	/** @return array|\WP_Error */
	public function ability_analyze( array $input, bool $dry_run = true ) {
		$post = get_post( (int) ( $input['post_id'] ?? 0 ) );
		if ( ! $post instanceof \WP_Post || ! current_user_can( 'edit_post', $post->ID ) ) {
			return new \WP_Error( 'geode_not_found', 'Post not found or not editable.' );
		}
		return self::analyze( $post );
	}

	/** @return array */
	public function ability_count_links( array $input, bool $dry_run ) {
		if ( $dry_run ) {
			return array( 'remaining' => Links::remaining() );
		}
		if ( ! empty( $input['restart'] ) ) {
			delete_post_meta_by_key( Links::TARGETS );
			delete_post_meta_by_key( Links::OUT );
		}
		return Links::batch();
	}
}
