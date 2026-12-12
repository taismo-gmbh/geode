<?php
/**
 * Meta module: titles and descriptions (templates and per entry), canonical, robots,
 * Open Graph and Twitter tags, term fields, bulk editing and the snippet preview.
 *
 * Other modules use the static helpers: Meta::is_noindex(), Meta::title_for(), Meta::description_for().
 *
 * @package Geode
 */

namespace Geode\Modules\Meta;

use Geode\Admin\Admin;
use Geode\Core\Installer;
use Geode\Core\Module;
use Geode\Core\Plugin;
use Geode\Core\PostFields;
use Geode\Core\Settings;
use Geode\Core\Store;

defined( 'ABSPATH' ) || exit;

final class Meta extends Module {

	const ID = 'meta';

	/** All template variables, for the help texts. */
	const VARIABLES_HTML = '<code>%title%</code> <code>%sitename%</code> <code>%tagline%</code> <code>%sep%</code> <code>%page%</code> <code>%excerpt%</code> <code>%category%</code> <code>%term%</code> <code>%author%</code> <code>%date%</code> <code>%search%</code> <code>%year%</code> <code>%post_type%</code> <code>%customfield(name)%</code>';

	/** @var array|null Settings fields, cached once all post types exist. */
	private $fields_cache = null;

	/** @var array|null Defaults keyed by setting key. */
	private static $defaults = null;

	public function id(): string {
		return self::ID;
	}

	public function label(): string {
		return __( 'Titles & meta', 'geode' );
	}

	public function description(): string {
		return __( 'Title and description templates, canonical URLs, robots rules, Open Graph and Twitter tags, bulk editing.', 'geode' );
	}

	public function register(): void {
		// Permalinks are built in the admin, in REST and in the frontend alike.
		add_filter( 'post_link_category', array( __CLASS__, 'permalink_category' ), 10, 3 );
		if ( is_admin() ) {
			TermFields::init();
			BulkEdit::init();
			SnippetPreview::init();
			TemplatePreview::init();
			// Before the generic save handler (priority 10), see save_templates().
			add_action( 'admin_post_geode_save', array( __CLASS__, 'save_templates' ), 1 );
			add_action( 'geode/overview', array( __CLASS__, 'render_title_tag_hint' ), 3 );
			return;
		}
		Frontend::init();
	}

	/** Overview: the theme prints the title with wp_title() (no title-tag support), GEODE sets it through that filter. */
	public static function render_title_tag_hint(): void {
		if ( ! current_user_can( Installer::CAP_MANAGE ) || Frontend::theme_supports_title_tag() || ! self::output_enabled() ) {
			return;
		}
		echo '<div class="notice notice-info inline geode-title-tag-hint"><p>' . esc_html__( 'Your theme does not declare title-tag support and prints the title with wp_title(). GEODE sets its titles through that function. If the browser tab shows more than the GEODE title, for example the site name twice, the theme adds that text around wp_title() in its header template.', 'geode' ) . '</p></div>';
	}

	/**
	 * sanitize_text_field() removes "%" plus two hex characters as URL octets, which destroys variables
	 * such as %category% ("%ca") and %date% ("%da"). This keeps %variables% and %customfield(name)% intact
	 * (Settings::sanitize_text(), the same cleaning as text fields of the settings and the meta box).
	 *
	 * @param mixed $value     Raw input.
	 * @param bool  $multiline Keep line breaks.
	 */
	public static function sanitize_template( $value, bool $multiline = false ): string {
		return Settings::sanitize_text( $value, $multiline );
	}

	/**
	 * Saves the text templates of the settings form with sanitize_template() and removes them from the
	 * request, so the generic handler (which uses sanitize_text_field) saves only the other fields.
	 * Same nonce and capability as the generic handler; every change is logged through Store.
	 */
	public static function save_templates(): void {
		// Same capability and nonce as the generic handler, checked before anything of the request is read.
		if ( ! current_user_can( Installer::CAP_MANAGE ) ) {
			return;
		}
		check_admin_referer( 'geode_save' );
		if ( ! isset( $_POST['geode_page'] ) || self::ID !== sanitize_key( wp_unslash( $_POST['geode_page'] ) ) ) {
			return;
		}
		if ( ! isset( $_POST['geode_settings'] ) || ! is_array( $_POST['geode_settings'] ) ) {
			return;
		}
		foreach ( self::instance()->settings_fields() as $field ) {
			$type = $field['type'] ?? 'text';
			$key  = (string) ( $field['key'] ?? '' );
			if ( '' === $key || ! in_array( $type, array( 'text', 'textarea' ), true ) || ! isset( $_POST['geode_settings'][ $key ] ) ) {
				continue;
			}
			$value = self::sanitize_template( wp_unslash( $_POST['geode_settings'][ $key ] ), 'textarea' === $type ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized by sanitize_template().
			Store::set_setting( self::ID, $key, $value, 'ui' );
			unset( $_POST['geode_settings'][ $key ] );
		}
	}

	/* ------------------------------------------------------------------
	 * Public helpers for other modules
	 * ------------------------------------------------------------------ */

	/** Is the post hidden from search engines (own checkbox or post type default)? */
	public static function is_noindex( $post ): bool {
		$post = get_post( $post );
		return $post instanceof \WP_Post ? Resolver::post_noindex( $post ) : false;
	}

	/** Effective SEO title of a post (plain text, not escaped). */
	public static function title_for( $post ): string {
		$post = get_post( $post );
		return $post instanceof \WP_Post ? Resolver::post_title( $post ) : '';
	}

	/** Effective meta description: own value, template, else excerpt (max. ~155 characters). */
	public static function description_for( $post ): string {
		$post = get_post( $post );
		return $post instanceof \WP_Post ? Resolver::post_description( $post ) : '';
	}

	/**
	 * Whether Meta prints its tags. The Yoast module switches this off while Yoast is active
	 * and its output is not taken over, so nothing appears twice.
	 */
	public static function output_enabled(): bool {
		return (bool) apply_filters( 'geode/meta/output_enabled', true );
	}

	/** Read a setting of this module with its declared default. */
	public static function option( string $key ) {
		$defaults = self::defaults();
		return Settings::get( self::ID, $key, array_key_exists( $key, $defaults ) ? $defaults[ $key ] : '' );
	}

	public static function instance(): Meta {
		$module = Plugin::instance()->module( self::ID );
		return $module instanceof self ? $module : new self();
	}

	private static function defaults(): array {
		if ( null !== self::$defaults ) {
			return self::$defaults;
		}
		$defaults = array();
		foreach ( self::instance()->settings_fields() as $field ) {
			if ( isset( $field['key'] ) ) {
				$defaults[ $field['key'] ] = isset( $field['default'] ) ? $field['default'] : '';
			}
		}
		if ( did_action( 'wp_loaded' ) ) {
			self::$defaults = $defaults;
		}
		return $defaults;
	}

	/** Separators offered in the settings (stored as the character itself). */
	public static function separators(): array {
		return array( '-', "\u{2013}", "\u{2014}", '|', ':', "\u{00B7}", "\u{2022}", '*', "\u{22C6}", '~', "\u{00AB}", "\u{00BB}", '/', '<', '>' );
	}

	/* ------------------------------------------------------------------
	 * Fields
	 * ------------------------------------------------------------------ */

	public function post_fields(): array {
		return array(
			array(
				'key'         => '_geode_title',
				'label'       => __( 'SEO title', 'geode' ),
				'type'        => 'text',
				'section'     => 'search',
				/* translators: 1: variable, 2: variable */
				'description' => sprintf( __( 'Empty: the title template is used. Variables such as %1$s and %2$s work here, too.', 'geode' ), '<code>%sep%</code>', '<code>%sitename%</code>' ),
			),
			array(
				'key'         => '_geode_description',
				'label'       => __( 'Meta description', 'geode' ),
				'type'        => 'textarea',
				'section'     => 'search',
				'description' => __( 'Empty: the description template, else the excerpt (about 155 characters).', 'geode' ),
			),
			array(
				'key'     => '_geode_focus_keyword',
				'label'   => __( 'Focus keyword', 'geode' ),
				'type'    => 'text',
				'section' => 'search',
			),
			array(
				'key'         => '_geode_canonical',
				'label'       => __( 'Canonical URL', 'geode' ),
				'type'        => 'url',
				'section'     => 'advanced',
				'description' => __( 'Empty: the page points to itself (recommended).', 'geode' ),
			),
			array(
				'key'         => '_geode_noindex',
				'label'       => __( 'Hide from search engines (noindex)', 'geode' ),
				'type'        => 'checkbox',
				'section'     => 'advanced',
				'description' => __( 'Also removes the page from the XML sitemap and llms.txt.', 'geode' ),
			),
			array(
				'key'     => '_geode_nofollow',
				'label'   => __( 'Do not follow links (nofollow)', 'geode' ),
				'type'    => 'checkbox',
				'section' => 'advanced',
			),
			array(
				'key'         => '_geode_noimageindex',
				'label'       => __( 'Do not index images of this page (noimageindex)', 'geode' ),
				'type'        => 'checkbox',
				'section'     => 'advanced',
			),
			array(
				'key'         => '_geode_noarchive',
				'label'       => __( 'No cached copy (noarchive)', 'geode' ),
				'type'        => 'checkbox',
				'section'     => 'advanced',
			),
			array(
				'key'         => '_geode_nosnippet',
				'label'       => __( 'No text snippet in search results (nosnippet)', 'geode' ),
				'type'        => 'checkbox',
				'section'     => 'advanced',
				'description' => __( 'Also keeps the text out of AI Overviews. Use rarely.', 'geode' ),
			),
			array(
				'key'         => '_geode_og_title',
				'label'       => __( 'Social title', 'geode' ),
				'type'        => 'text',
				'section'     => 'social',
				'description' => __( 'Empty: the SEO title.', 'geode' ),
			),
			array(
				'key'         => '_geode_og_description',
				'label'       => __( 'Social description', 'geode' ),
				'type'        => 'textarea',
				'section'     => 'social',
				'description' => __( 'Empty: the meta description.', 'geode' ),
			),
			array(
				'key'         => '_geode_og_image',
				'label'       => __( 'Social image', 'geode' ),
				'type'        => 'text',
				'section'     => 'social',
				'placeholder' => __( 'Attachment ID or image URL', 'geode' ),
				'description' => __( 'Empty: the featured image, else the default image from the settings. Recommended size 1200 x 630 pixels.', 'geode' ),
			),
			array(
				'key'         => \Geode\Modules\Schema\Trail::PRIMARY_META,
				'label'       => __( 'Primary category', 'geode' ),
				'type'        => 'text', // Term id as string (post meta is registered as string for REST).
				'section'     => 'advanced',
				/* translators: %s: the permalink variable %category% */
				'description' => sprintf( __( 'Used for the breadcrumb and for %s in the permalink. Shows the categories saved with the post.', 'geode' ), '%category%' ),
				'show_if'     => array( __CLASS__, 'has_categories' ),
				'render'      => array( __CLASS__, 'render_primary_category' ),
			),
		);
	}

	/** Primary category only for post types with categories. */
	public static function has_categories( \WP_Post $post ): bool {
		return in_array( 'category', get_object_taxonomies( $post->post_type ), true );
	}

	/**
	 * Select with the categories of the post (as saved). Empty choice = WordPress decides as usual.
	 *
	 * @param array    $field Field definition.
	 * @param string   $name  Input name.
	 * @param string   $id    Input id.
	 * @param mixed    $value Stored term id.
	 * @param \WP_Post $post  Post.
	 */
	public static function render_primary_category( array $field, string $name, string $id, $value, \WP_Post $post ): void {
		$terms = get_the_terms( $post, 'category' );
		$terms = is_array( $terms ) ? $terms : array();
		echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '">';
		echo '<option value="0">' . esc_html__( 'Automatic (as WordPress chooses)', 'geode' ) . '</option>';
		foreach ( $terms as $term ) {
			echo '<option value="' . esc_attr( (string) $term->term_id ) . '" ' . selected( (int) $value, (int) $term->term_id, false ) . '>' . esc_html( $term->name ) . '</option>';
		}
		echo '</select>';
	}

	/**
	 * %category% in permalinks: use the primary category, but only if one was chosen (or imported from Yoast)
	 * and the post still has it. Without a choice, WordPress keeps its own pick, so no URL changes.
	 *
	 * @param \WP_Term|mixed $category Category WordPress picked.
	 * @param array          $cats     All categories of the post.
	 * @param \WP_Post|mixed $post     Post.
	 * @return \WP_Term|mixed
	 */
	public static function permalink_category( $category, $cats, $post ) {
		if ( ! $post instanceof \WP_Post || ! is_array( $cats ) ) {
			return $category;
		}
		$chosen = (int) get_post_meta( $post->ID, \Geode\Modules\Schema\Trail::PRIMARY_META, true );
		if ( $chosen <= 0 ) {
			return $category;
		}
		foreach ( $cats as $cat ) {
			if ( $cat instanceof \WP_Term && (int) $cat->term_id === $chosen ) {
				return $cat;
			}
		}
		return $category;
	}

	public function settings_fields(): array {
		if ( null !== $this->fields_cache ) {
			return $this->fields_cache;
		}
		$fields = $this->build_fields();
		if ( did_action( 'wp_loaded' ) ) {
			$this->fields_cache = $fields;
		}
		return $fields;
	}

	private function build_fields(): array {
		/* translators: %s: list of variables */
		$help = sprintf( __( 'Variables: %s', 'geode' ), self::VARIABLES_HTML );

		$separators = array();
		foreach ( self::separators() as $sep ) {
			$separators[ $sep ] = $sep;
		}

		$fields   = array();
		$fields[] = array(
			'key'         => 'separator',
			'label'       => __( 'Title separator', 'geode' ),
			'type'        => 'select',
			'options'     => $separators,
			'default'     => "\u{2013}",
			/* translators: %s: variable */
			'description' => sprintf( __( 'Replaces %s in all templates.', 'geode' ), '<code>%sep%</code>' ),
		);
		$fields[] = array(
			'key'         => 'title_home',
			'label'       => __( 'Home page: title', 'geode' ),
			'type'        => 'text',
			'default'     => '%sitename% %page% %sep% %tagline%',
			'description' => $help,
		);
		$fields[] = array(
			'key'         => 'desc_home',
			'label'       => __( 'Home page: description', 'geode' ),
			'type'        => 'textarea',
			'default'     => '',
			'description' => __( 'Empty: the excerpt of the front page, else the tagline.', 'geode' ),
		);

		foreach ( PostFields::post_types() as $type ) {
			$object   = get_post_type_object( $type );
			$name     = $object ? $object->labels->name : $type;
			$fields[] = array(
				'key'     => 'title_pt_' . $type,
				/* translators: %s: post type name */
				'label'   => sprintf( __( '%s: title', 'geode' ), $name ),
				'type'    => 'text',
				'default' => Resolver::DEFAULT_TITLE,
			);
			$fields[] = array(
				'key'         => 'desc_pt_' . $type,
				/* translators: %s: post type name */
				'label'       => sprintf( __( '%s: description', 'geode' ), $name ),
				'type'        => 'textarea',
				'default'     => '',
				'description' => __( 'Empty: the excerpt, else the beginning of the content.', 'geode' ),
			);
			$fields[] = array(
				'key'         => 'noindex_pt_' . $type,
				/* translators: %s: post type name */
				'label'       => sprintf( __( '%s: noindex', 'geode' ), $name ),
				'type'        => 'checkbox',
				'default'     => false,
				'description' => __( 'Hide all entries of this type from search engines.', 'geode' ),
			);
			if ( $object && ! empty( $object->has_archive ) ) {
				$fields[] = array(
					'key'     => 'title_ptarchive_' . $type,
					/* translators: %s: post type name */
					'label'   => sprintf( __( '%s archive: title', 'geode' ), $name ),
					'type'    => 'text',
					'default' => Resolver::DEFAULT_TITLE,
				);
				$fields[] = array(
					'key'     => 'desc_ptarchive_' . $type,
					/* translators: %s: post type name */
					'label'   => sprintf( __( '%s archive: description', 'geode' ), $name ),
					'type'    => 'textarea',
					'default' => '',
				);
			}
		}

		foreach ( TermFields::taxonomies() as $taxonomy ) {
			$object   = get_taxonomy( $taxonomy );
			$name     = $object ? $object->labels->name : $taxonomy;
			$fields[] = array(
				'key'     => 'title_tax_' . $taxonomy,
				/* translators: %s: taxonomy name */
				'label'   => sprintf( __( '%s: title', 'geode' ), $name ),
				'type'    => 'text',
				'default' => '%term% %page% %sep% %sitename%',
			);
			$fields[] = array(
				'key'         => 'desc_tax_' . $taxonomy,
				/* translators: %s: taxonomy name */
				'label'       => sprintf( __( '%s: description', 'geode' ), $name ),
				'type'        => 'textarea',
				'default'     => '',
				'description' => __( 'Empty: the term description.', 'geode' ),
			);
			$fields[] = array(
				'key'     => 'noindex_tax_' . $taxonomy,
				/* translators: %s: taxonomy name */
				'label'   => sprintf( __( '%s: noindex', 'geode' ), $name ),
				'type'    => 'checkbox',
				'default' => false,
			);
		}

		$fields[] = array(
			'key'     => 'title_author',
			'label'   => __( 'Author archives: title', 'geode' ),
			'type'    => 'text',
			'default' => '%author% %page% %sep% %sitename%',
		);
		$fields[] = array(
			'key'         => 'desc_author',
			'label'       => __( 'Author archives: description', 'geode' ),
			'type'        => 'textarea',
			'default'     => '',
			'description' => __( 'Empty: the biographical info of the author.', 'geode' ),
		);
		$fields[] = array(
			'key'         => 'noindex_author',
			'label'       => __( 'Author archives: noindex', 'geode' ),
			'type'        => 'checkbox',
			'default'     => false,
			'description' => __( 'Authors without published entries are always noindex.', 'geode' ),
		);
		foreach ( array( 'author' => __( 'Author archives', 'geode' ), 'date' => __( 'Date archives', 'geode' ) ) as $archive => $name ) {
			$fields[] = array(
				'key'         => 'og_title_' . $archive,
				/* translators: %s: archive kind */
				'label'       => sprintf( __( '%s: social title', 'geode' ), $name ),
				'type'        => 'text',
				'default'     => '',
				'description' => __( 'Empty: the SEO title.', 'geode' ),
			);
			$fields[] = array(
				'key'         => 'og_desc_' . $archive,
				/* translators: %s: archive kind */
				'label'       => sprintf( __( '%s: social description', 'geode' ), $name ),
				'type'        => 'textarea',
				'default'     => '',
				'description' => __( 'Empty: the meta description.', 'geode' ),
			);
			$fields[] = array(
				'key'         => 'og_image_' . $archive,
				/* translators: %s: archive kind */
				'label'       => sprintf( __( '%s: social image', 'geode' ), $name ),
				'type'        => 'url',
				'default'     => '',
				'description' => __( 'Empty: the default social image.', 'geode' ),
			);
		}
		$fields[] = array(
			'key'     => 'title_date',
			'label'   => __( 'Date archives: title', 'geode' ),
			'type'    => 'text',
			'default' => '%title% %page% %sep% %sitename%',
		);
		$fields[] = array(
			'key'     => 'desc_date',
			'label'   => __( 'Date archives: description', 'geode' ),
			'type'    => 'textarea',
			'default' => '',
		);
		$fields[] = array(
			'key'     => 'noindex_date',
			'label'   => __( 'Date archives: noindex', 'geode' ),
			'type'    => 'checkbox',
			'default' => true,
		);
		$fields[] = array(
			'key'         => 'title_search',
			'label'       => __( 'Search results: title', 'geode' ),
			'type'        => 'text',
			/* translators: %s: search phrase variable */
			'default'     => sprintf( __( 'Search results for "%s"', 'geode' ), '%search%' ) . ' %page% %sep% %sitename%',
			'description' => __( 'Search result pages are always noindex.', 'geode' ),
		);
		$fields[] = array(
			'key'     => 'title_404',
			'label'   => __( 'Page not found (404): title', 'geode' ),
			'type'    => 'text',
			'default' => __( 'Page not found', 'geode' ) . ' %sep% %sitename%',
		);
		$fields[] = array(
			'key'         => 'noindex_attachment',
			'label'       => __( 'Attachment pages: noindex', 'geode' ),
			'type'        => 'checkbox',
			'default'     => true,
			'description' => __( 'Attachment pages show a single file and rarely deserve a place in search results.', 'geode' ),
		);
		$fields[] = array(
			'key'     => 'og_enabled',
			'label'   => __( 'Open Graph tags', 'geode' ),
			'type'    => 'checkbox',
			'default' => true,
		);
		$fields[] = array(
			'key'         => 'og_default_image',
			'label'       => __( 'Default social image', 'geode' ),
			'type'        => 'url',
			'default'     => '',
			'description' => __( 'Used when an entry has neither its own social image nor a featured image. Recommended size 1200 x 630 pixels.', 'geode' ),
		);
		$fields[] = array(
			'key'     => 'twitter_enabled',
			'label'   => __( 'Twitter / X tags', 'geode' ),
			'type'    => 'checkbox',
			'default' => true,
		);
		$fields[] = array(
			'key'     => 'twitter_card',
			'label'   => __( 'Twitter / X card type', 'geode' ),
			'type'    => 'select',
			'options' => array(
				'summary_large_image' => __( 'Large image', 'geode' ),
				'summary'             => __( 'Small image', 'geode' ),
			),
			'default' => 'summary_large_image',
		);
		$fields[] = array(
			'key'         => 'twitter_site',
			'label'       => __( 'Twitter / X account', 'geode' ),
			'type'        => 'text',
			'default'     => '',
			'placeholder' => '@account',
		);
		return $fields;
	}

	/* ------------------------------------------------------------------
	 * Admin page: settings and bulk editing
	 * ------------------------------------------------------------------ */

	public function render_admin_page(): bool {
		$tab  = isset( $_GET['tab'] ) && 'bulk' === sanitize_key( wp_unslash( $_GET['tab'] ) ) ? 'bulk' : 'settings'; // phpcs:ignore WordPress.Security.NonceVerification
		$base = admin_url( 'admin.php?page=' . Admin::SLUG . '-' . self::ID );

		echo '<nav class="nav-tab-wrapper" style="margin-bottom:12px">';
		echo '<a href="' . esc_url( $base ) . '" class="nav-tab' . ( 'settings' === $tab ? ' nav-tab-active' : '' ) . '">' . esc_html__( 'Templates & settings', 'geode' ) . '</a>';
		echo '<a href="' . esc_url( add_query_arg( 'tab', 'bulk', $base ) ) . '" class="nav-tab' . ( 'bulk' === $tab ? ' nav-tab-active' : '' ) . '">' . esc_html__( 'Bulk editing', 'geode' ) . '</a>';
		echo '</nav>';

		if ( 'bulk' === $tab ) {
			BulkEdit::render();
			return true;
		}
		echo '<p>' . esc_html__( 'Templates apply wherever an entry has no own value. Every value is computed when the page is requested, so URLs and dates are always current.', 'geode' ) . '</p>';
		self::render_variable_help();
		Admin::render_settings_form( $this );
		return true;
	}

	/** Variables of the templates, with the custom field variable explained. */
	private static function render_variable_help(): void {
		/* translators: %s: list of variables */
		echo '<div class="geode-variables"><p>' . wp_kses_post( sprintf( __( 'Variables: %s', 'geode' ), self::VARIABLES_HTML ) ) . '</p>';
		echo '<p class="description">' . wp_kses_post(
			sprintf(
				/* translators: 1: variable with a placeholder for the field name, 2: example, 3: maximum number of characters */
				__( '%1$s inserts the value of a custom field of the entry, for example %2$s. It works in the templates of posts, pages and other post types and in the values of single entries, also for fields whose name starts with an underscore; in archives it stays empty. Internal WordPress fields (such as _edit_lock), fields whose name suggests a secret (password, token, secret, key, auth, nonce) and lists stay empty. HTML is removed, long values are shortened to %3$d characters.', 'geode' ),
				'<code>%customfield(name)%</code>',
				'<code>%customfield(_price)%</code>',
				CustomField::MAX_VALUE
			)
		) . '</p></div>';
	}

	/** Editors with geode_edit_seo may open the page for bulk editing; the settings form itself needs geode_manage. */
	public function admin_capability(): string {
		return Installer::CAP_EDIT;
	}
}
