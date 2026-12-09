<?php
/**
 * Structured data module: entity settings (organization or person, with persons, opening hours and
 * additional nodes), exactly one JSON-LD @graph per page, removal of the schema output of Yoast SEO,
 * Rank Math and All in One SEO, detection and import of existing structured data, abilities to read,
 * check and change the graph. Admin screens: AdminPage.
 *
 * @package Geode
 */

namespace Geode\Modules\Schema;

use Geode\Core\Installer;
use Geode\Core\Module;
use Geode\Core\PostFields;
use Geode\Core\Settings;
use Geode\Core\Store;

defined( 'ABSPATH' ) || exit;

final class Schema extends Module {

	const ID = 'schema';

	/** Per-page JSON-LD (override and extension of the generated graph). */
	const META_KEY = '_geode_schema_json';

	public function id(): string {
		return self::ID;
	}

	public function label(): string {
		return __( 'Structured data', 'geode' );
	}

	public function description(): string {
		return __( 'One clean JSON-LD graph per page: website, organization or person, team, opening hours, web page, breadcrumbs, featured image and articles.', 'geode' );
	}

	public function register(): void {
		add_action( 'geode/head', array( $this, 'print_graph' ) );
		add_action( 'template_redirect', array( $this, 'suppress_foreign' ) );
		add_action( 'geode/setting_changed', array( $this, 'on_setting_changed' ), 10, 2 );
		add_action( 'geode/post_meta_changed', array( Graph::class, 'flush' ) );
		add_action( 'save_post', array( Graph::class, 'flush' ) );
		add_action( 'edit_attachment', array( Entity::class, 'flush_images' ) );
		add_action( 'delete_attachment', array( Entity::class, 'flush_images' ) );
		add_action( 'geode/import/yoast/settings', array( $this, 'import_yoast' ), 10, 3 );
		Blocks::register();
		Feed::register();
		if ( Importer::is_raw_request() ) {
			// Import request of the site to itself: Yoast prints its original output, nothing is cached.
			add_filter( 'geode/yoast/takeover', '__return_false', 99 );
			add_action( 'template_redirect', array( Importer::class, 'raw_headers' ), 0 );
		}
		if ( is_admin() ) {
			add_action( 'geode/metabox/after', array( $this, 'metabox_check' ) );
			AdminPage::init();
		}
	}

	public function settings_fields(): array {
		return self::fields();
	}

	/**
	 * Field definitions of the organisation tab (also used to sanitize ability input).
	 * "group" structures the form: basics, contact, organization, person, output.
	 */
	public static function fields(): array {
		$defaults = Entity::defaults();
		$org      = ' ' . __( 'Organizations only.', 'geode' );
		$person   = ' ' . __( 'Persons only.', 'geode' );
		$types    = array();
		foreach ( Entity::ORG_TYPES as $type => $local ) {
			/* translators: %s: schema.org type */
			$types[ $type ] = $local ? sprintf( __( '%s (local business)', 'geode' ), $type ) : $type;
		}
		return array(
			array(
				'key'         => 'entity_type',
				'group'       => 'basics',
				'label'       => __( 'This website represents', 'geode' ),
				'type'        => 'select',
				'options'     => array(
					'organization' => __( 'An organization (company, practice, association)', 'geode' ),
					'person'       => __( 'A person', 'geode' ),
				),
				'default'     => $defaults['entity_type'],
				'description' => __( 'Publisher of the website and of all articles.', 'geode' ),
			),
			array(
				'key'         => 'org_type',
				'group'       => 'basics',
				'label'       => __( 'Type of organization', 'geode' ),
				'type'        => 'select',
				'options'     => $types,
				'default'     => $defaults['org_type'],
				'description' => __( 'The most specific schema.org type that fits. Local business types also output opening hours and price range.', 'geode' ) . $org,
			),
			array(
				'key'         => 'name',
				'group'       => 'basics',
				'label'       => __( 'Name', 'geode' ),
				'type'        => 'text',
				'default'     => '',
				'description' => __( 'Leave empty to use the site title.', 'geode' ),
			),
			array(
				'key'         => 'alternate_name',
				'group'       => 'basics',
				'label'       => __( 'Alternative name', 'geode' ),
				'type'        => 'text',
				'default'     => '',
				'description' => __( 'Short name or abbreviation that people also use.', 'geode' ),
			),
			array(
				'key'         => 'legal_name',
				'group'       => 'basics',
				'label'       => __( 'Official name', 'geode' ),
				'type'        => 'text',
				'default'     => '',
				'description' => __( 'Registered name including the legal form.', 'geode' ) . $org,
			),
			array(
				'key'         => 'url',
				'group'       => 'basics',
				'label'       => __( 'URL', 'geode' ),
				'type'        => 'url',
				'default'     => '',
				'description' => __( 'Leave empty to use the home page.', 'geode' ),
			),
			array(
				'key'         => 'logo',
				'group'       => 'basics',
				'label'       => __( 'Logo', 'geode' ),
				'type'        => 'media',
				'default'     => '',
				'description' => __( 'Image URL or a file from the media library. At least 112 x 112 pixels.', 'geode' ),
			),
			array(
				'key'         => 'description',
				'group'       => 'basics',
				'label'       => __( 'Description', 'geode' ),
				'type'        => 'textarea',
				'default'     => '',
				'description' => __( 'One or two sentences: who you are and what you do.', 'geode' ),
			),
			array(
				'key'         => 'slogan',
				'group'       => 'basics',
				'label'       => __( 'Slogan', 'geode' ),
				'type'        => 'text',
				'default'     => '',
				'description' => trim( $org ),
			),
			array(
				'key'         => 'same_as',
				'group'       => 'basics',
				'label'       => __( 'Profiles (sameAs)', 'geode' ),
				'type'        => 'url_list',
				'default'     => array(),
				'description' => __( 'One URL per line: social profiles, Wikidata, Wikipedia, business directories. Only profiles that clearly belong to this entity.', 'geode' ),
			),
			array(
				'key'         => 'telephone',
				'group'       => 'contact',
				'label'       => __( 'Telephone', 'geode' ),
				'type'        => 'text',
				'default'     => '',
				'description' => __( 'International format, e.g. +49 89 1234567.', 'geode' ),
			),
			array(
				'key'     => 'email',
				'group'   => 'contact',
				'label'   => __( 'Email', 'geode' ),
				'type'    => 'email',
				'default' => '',
			),
			array(
				'key'     => 'street',
				'group'   => 'contact',
				'label'   => __( 'Street and number', 'geode' ),
				'type'    => 'text',
				'default' => '',
			),
			array(
				'key'     => 'postal_code',
				'group'   => 'contact',
				'label'   => __( 'Postal code', 'geode' ),
				'type'    => 'text',
				'default' => '',
			),
			array(
				'key'     => 'locality',
				'group'   => 'contact',
				'label'   => __( 'City', 'geode' ),
				'type'    => 'text',
				'default' => '',
			),
			array(
				'key'     => 'region',
				'group'   => 'contact',
				'label'   => __( 'Region / state', 'geode' ),
				'type'    => 'text',
				'default' => '',
			),
			array(
				'key'         => 'country',
				'group'       => 'contact',
				'label'       => __( 'Country', 'geode' ),
				'type'        => 'text',
				'default'     => '',
				'description' => __( 'Two-letter country code, e.g. DE.', 'geode' ),
			),
			array(
				'key'         => 'latitude',
				'group'       => 'contact',
				'label'       => __( 'Latitude', 'geode' ),
				'type'        => 'text',
				'default'     => '',
				'placeholder' => '48.1371',
				'description' => __( 'Decimal degrees. Together with the longitude it becomes the geo coordinates.', 'geode' ) . $org,
			),
			array(
				'key'         => 'longitude',
				'group'       => 'contact',
				'label'       => __( 'Longitude', 'geode' ),
				'type'        => 'text',
				'default'     => '',
				'placeholder' => '11.5754',
				'description' => trim( $org ),
			),
			array(
				'key'         => 'price_range',
				'group'       => 'organization',
				'label'       => __( 'Price range', 'geode' ),
				'type'        => 'text',
				'default'     => '',
				'placeholder' => '$$',
				'description' => __( 'E.g. $$ or "from 90 EUR". Local businesses only.', 'geode' ),
			),
			array(
				'key'         => 'vat_id',
				'group'       => 'organization',
				'label'       => __( 'VAT ID', 'geode' ),
				'type'        => 'text',
				'default'     => '',
				'description' => trim( $org ),
			),
			array(
				'key'         => 'founding_date',
				'group'       => 'organization',
				'label'       => __( 'Founding date', 'geode' ),
				'type'        => 'text',
				'default'     => '',
				'placeholder' => 'YYYY-MM-DD',
				'description' => __( 'Year (YYYY) or full date (YYYY-MM-DD).', 'geode' ) . $org,
			),
			array(
				'key'         => 'employees',
				'group'       => 'organization',
				'label'       => __( 'Number of employees', 'geode' ),
				'type'        => 'text',
				'default'     => '',
				'placeholder' => '25 / 11-50',
				'description' => __( 'A number or a range.', 'geode' ) . $org,
			),
			array(
				'key'         => 'tax_id',
				'group'       => 'organization',
				'label'       => __( 'Tax ID', 'geode' ),
				'type'        => 'text',
				'default'     => '',
				'description' => trim( $org ),
			),
			array(
				'key'         => 'duns',
				'group'       => 'organization',
				'label'       => __( 'D-U-N-S number', 'geode' ),
				'type'        => 'text',
				'default'     => '',
				'description' => trim( $org ),
			),
			array(
				'key'         => 'lei_code',
				'group'       => 'organization',
				'label'       => __( 'LEI code', 'geode' ),
				'type'        => 'text',
				'default'     => '',
				'description' => trim( $org ),
			),
			array(
				'key'         => 'naics',
				'group'       => 'organization',
				'label'       => __( 'NAICS code', 'geode' ),
				'type'        => 'text',
				'default'     => '',
				'description' => trim( $org ),
			),
			array(
				'key'         => 'iso6523',
				'group'       => 'organization',
				'label'       => __( 'ISO 6523 code', 'geode' ),
				'type'        => 'text',
				'default'     => '',
				'description' => trim( $org ),
			),
			array(
				'key'         => 'publishing_principles',
				'group'       => 'organization',
				'label'       => __( 'Publishing principles (URL)', 'geode' ),
				'type'        => 'url',
				'default'     => '',
				'description' => __( 'Pages that show how you work: they support trust (E-E-A-T) for search engines and AI systems.', 'geode' ),
			),
			array(
				'key'     => 'ethics_policy',
				'group'   => 'organization',
				'label'   => __( 'Ethics policy (URL)', 'geode' ),
				'type'    => 'url',
				'default' => '',
			),
			array(
				'key'     => 'corrections_policy',
				'group'   => 'organization',
				'label'   => __( 'Corrections policy (URL)', 'geode' ),
				'type'    => 'url',
				'default' => '',
			),
			array(
				'key'     => 'ownership_funding',
				'group'   => 'organization',
				'label'   => __( 'Ownership and funding (URL)', 'geode' ),
				'type'    => 'url',
				'default' => '',
			),
			array(
				'key'     => 'actionable_feedback',
				'group'   => 'organization',
				'label'   => __( 'Feedback policy (URL)', 'geode' ),
				'type'    => 'url',
				'default' => '',
			),
			array(
				'key'     => 'diversity_policy',
				'group'   => 'organization',
				'label'   => __( 'Diversity policy (URL)', 'geode' ),
				'type'    => 'url',
				'default' => '',
			),
			array(
				'key'     => 'diversity_staffing',
				'group'   => 'organization',
				'label'   => __( 'Diversity staffing report (URL)', 'geode' ),
				'type'    => 'url',
				'default' => '',
			),
			array(
				'key'         => 'job_title',
				'group'       => 'person',
				'label'       => __( 'Job title', 'geode' ),
				'type'        => 'text',
				'default'     => '',
				'description' => trim( $person ),
			),
			array(
				'key'         => 'image',
				'group'       => 'person',
				'label'       => __( 'Photo', 'geode' ),
				'type'        => 'media',
				'default'     => '',
				'description' => __( 'Portrait. Without a photo the logo is used.', 'geode' ) . $person,
			),
			array(
				'key'         => 'search_action',
				'group'       => 'output',
				'label'       => __( 'Site search', 'geode' ),
				'type'        => 'checkbox',
				'default'     => $defaults['search_action'],
				'description' => __( 'Tell search engines and AI systems how to search this website.', 'geode' ),
			),
			array(
				'key'         => 'article_type',
				'group'       => 'output',
				'label'       => __( 'Type for articles', 'geode' ),
				'type'        => 'select',
				'options'     => array(
					'BlogPosting' => 'BlogPosting',
					'Article'     => 'Article',
					'NewsArticle' => 'NewsArticle',
				),
				'default'     => $defaults['article_type'],
				'description' => __( 'Used on pages with the role "Article / blog post".', 'geode' ),
			),
			array(
				'key'         => 'suppress_foreign',
				'group'       => 'output',
				'label'       => __( 'Remove other schema output', 'geode' ),
				'type'        => 'checkbox',
				'default'     => $defaults['suppress_foreign'],
				'description' => __( 'Removes the JSON-LD of Yoast SEO, Rank Math and All in One SEO so that every page has exactly one graph. Themes and other plugins are not affected.', 'geode' ),
			),
			array(
				'key'         => 'schema_feed',
				'group'       => 'output',
				'label'       => __( 'Schema feed for AI agents', 'geode' ),
				'type'        => 'checkbox',
				'default'     => false,
				'description' => __( 'Publishes the structured data of all pages in one place: /schemamap.xml lists the feeds per post type (format of schema feeds, as used by NLWeb and Yoast SEO).', 'geode' ),
			),
		);
	}

	public function post_fields(): array {
		$page_types    = array( '' => __( 'Automatic (from the page role)', 'geode' ) ) + array_combine( Graph::PAGE_TYPES, Graph::PAGE_TYPES );
		$article_types = array(
			''     => __( 'Automatic (from the page role)', 'geode' ),
			'none' => __( 'No article', 'geode' ),
		) + array_combine( Graph::ARTICLE_TYPES, Graph::ARTICLE_TYPES );
		return array(
			array(
				'key'         => '_geode_page_type',
				'label'       => __( 'Page type', 'geode' ),
				'type'        => 'select',
				'section'     => 'schema',
				'options'     => $page_types,
				'default'     => '',
				'description' => __( 'schema.org type of this page. Automatic uses the page role.', 'geode' ),
			),
			array(
				'key'         => '_geode_article_type',
				'label'       => __( 'Article type', 'geode' ),
				'type'        => 'select',
				'section'     => 'schema',
				'options'     => $article_types,
				'default'     => '',
				'description' => __( 'A type adds an article node, "No article" removes it.', 'geode' ),
			),
			array(
				'key'         => self::META_KEY,
				'label'       => __( 'Custom JSON-LD', 'geode' ),
				'type'        => 'json',
				'section'     => 'schema',
				'placeholder' => '{"@graph": [{"@id": "#article", "headline": "..."}]}',
				'description' => __( 'Optional. A node with the @id of a generated node replaces its properties one by one: your value wins, lists are replaced, null removes a property. Nodes with other @ids are added. An @id starting with # refers to this page, except the nodes of the whole site (#organization or #person, #website, #logo, persons and additional nodes on all pages), which refer to the home page. {home} stands for the address of this site, e.g. {home}#organization or {home}/about-us/.', 'geode' ),
			),
		);
	}

	public function abilities(): array {
		$target = array(
			'post_id' => array(
				'type'        => 'integer',
				'minimum'     => 1,
				'description' => 'Post or page ID.',
			),
			'url'     => array(
				'type'        => 'string',
				'description' => 'Instead of post_id: the home page URL or the URL of a post or page.',
			),
		);
		return array(
			'geode/get-schema-graph'         => array(
				'label'       => __( 'Get structured data graph', 'geode' ),
				'description' => 'The complete JSON-LD graph GEODE prints in the head of a page, built from the saved data. Pass post_id or url; without input the home page.',
				'readonly'    => true,
				'input'       => $target,
				'execute'     => array( $this, 'exec_get_graph' ),
			),
			'geode/validate-schema'          => array(
				'label'       => __( 'Check structured data', 'geode' ),
				'description' => 'Checks the JSON-LD graph of a page: duplicate @id, nodes without @type, references to missing nodes, articles without author or datePublished, breadcrumb entries without item, more than one WebPage, invalid custom JSON-LD. Findings have level error or warning.',
				'readonly'    => true,
				'input'       => $target,
				'execute'     => array( $this, 'exec_validate' ),
			),
			'geode/update-entity'            => array(
				'label'       => __( 'Update site entity', 'geode' ),
				'description' => 'Change the organization or person that publishes the website. "fields": entity fields (name, type, logo, sameAs, contact, address, geo, founding date ...); only given fields change, sameAs replaces its list. "persons": complete list of persons (replaces the stored list; keep the slug of existing persons so their @id {home}#person-{slug} stays). "opening_hours": complete weekday table (replaces it; {} removes it). "extra_nodes": complete list of additional JSON-LD nodes with scope all or home (replaces it; each node needs @type unless its @id is a node GEODE builds, then it extends that node). The dry run shows each change and the global nodes before and after.',
				'idempotent'  => true,
				'capability'  => Installer::CAP_MANAGE,
				'input'       => array(
					'fields'        => self::entity_input_schema(),
					'persons'       => self::persons_input_schema(),
					'opening_hours' => self::hours_input_schema(),
					'extra_nodes'   => self::extra_input_schema(),
				),
				'execute'     => array( $this, 'exec_update_entity' ),
			),
			'geode/detect-entity'            => array(
				'label'       => __( 'Detect site entity data', 'geode' ),
				'description' => 'Candidates for EMPTY entity fields from the structured data on the home page, the Yoast SEO settings and WordPress (site title, tagline, custom logo, site icon), in this order. Returns per field the current and the detected value and the source; "would_fill" can be passed to geode/update-entity as "fields". Reading the home page is one request of the site to itself.',
				'readonly'    => true,
				'capability'  => Installer::CAP_MANAGE,
				'input'       => array(
					'homepage' => array(
						'type'        => 'boolean',
						'default'     => true,
						'description' => 'Also read the structured data of the home page.',
					),
				),
				'execute'     => array( $this, 'exec_detect' ),
			),
			'geode/import-structured-data'   => array(
				'label'       => __( 'Import existing structured data', 'geode' ),
				'description' => 'Takes over the structured data the website printed before GEODE (Yoast SEO, Rank Math, All in One SEO, custom code). target "site": the home page becomes entity fields, persons, opening hours and additional nodes (fills empty fields; overwrite replaces). target "pages": published pages in batches (offset, limit), nodes that are neither global nor built by GEODE go to the custom JSON-LD of the page (only if it is empty, unless overwrite). Afterwards the old source must be switched off, otherwise nodes appear twice.',
				'capability'  => Installer::CAP_MANAGE,
				'input'       => array(
					'target'    => array(
						'type'    => 'string',
						'enum'    => array( 'site', 'pages' ),
						'default' => 'site',
					),
					'overwrite' => array(
						'type'    => 'boolean',
						'default' => false,
					),
					'offset'    => array(
						'type'    => 'integer',
						'minimum' => 0,
						'default' => 0,
					),
					'limit'     => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => Importer::MAX_BATCH,
						'default' => Importer::BATCH,
					),
					'post_ids'  => array(
						'type'     => 'array',
						'maxItems' => Importer::MAX_BATCH,
						'items'    => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
					),
				),
				'execute'     => array( $this, 'exec_import' ),
			),
		);
	}

	/* ------------------------------------------------------------------ */
	/* Front end                                                          */
	/* ------------------------------------------------------------------ */

	/** Prints the one JSON-LD block. Hooked on geode/head. */
	public function print_graph(): void {
		if ( is_feed() || is_embed() || is_robots() || Importer::is_raw_request() ) {
			return;
		}
		$context = Context::from_query();
		/**
		 * Whether GEODE prints its graph on this request.
		 *
		 * @param bool  $enabled
		 * @param array $context
		 */
		if ( ! apply_filters( 'geode/schema/enabled', true, $context ) ) {
			return;
		}
		$document = Graph::document( $context );
		if ( empty( $document['@graph'] ) ) {
			return;
		}
		$json = wp_json_encode( $document, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG );
		if ( ! $json ) {
			return;
		}
		// JSON_HEX_TAG encodes < and >, so the data cannot close the script element. Printed by WordPress
		// (wp_print_inline_script_tag(), filter wp_inline_script_attributes), not as a hand-written tag.
		wp_print_inline_script_tag(
			$json,
			array(
				'type'  => 'application/ld+json',
				'class' => 'geode-schema',
			)
		);
	}

	/**
	 * Switch off the JSON-LD of other SEO plugins, only through their documented filters.
	 * Runs on template_redirect, so admin screens of those plugins are not affected.
	 * Not on the import request, which must see the original output.
	 */
	public function suppress_foreign(): void {
		$settings = Entity::settings();
		if ( empty( $settings['suppress_foreign'] ) || Importer::is_raw_request() ) {
			return;
		}
		// Yoast SEO, src/presenters/schema-presenter.php: no output if the filter returns false or [].
		add_filter( 'wpseo_json_ld_output', '__return_false', 99 );
		// Rank Math, includes/modules/schema/class-jsonld.php json_ld(): returns early if the filtered data is empty.
		add_filter( 'rank_math/json_ld', '__return_empty_array', PHP_INT_MAX );
		// All in One SEO, app/Common/Schema/Helpers.php isEnabled(): return ! apply_filters( 'aioseo_schema_disable', ... ).
		add_filter( 'aioseo_schema_disable', '__return_true', 99 );
	}

	public function on_setting_changed( $module, $key = '' ): void {
		if ( self::ID !== $module ) {
			return;
		}
		if ( 'schema_feed' === $key ) {
			update_option( Feed::FLUSH_OPT, 1, false );
		}
		Entity::flush();
		Entity::flush_images();
		Graph::flush();
	}

	/* ------------------------------------------------------------------ */
	/* Abilities                                                          */
	/* ------------------------------------------------------------------ */

	/** @return array|\WP_Error */
	public function exec_get_graph( array $input, bool $dry_run = false ) {
		$context = self::resolve_context( $input );
		if ( is_wp_error( $context ) ) {
			return $context;
		}
		return array(
			'context' => self::describe( $context ),
			'json_ld' => Graph::document( $context ),
		);
	}

	/** @return array|\WP_Error */
	public function exec_validate( array $input, bool $dry_run = false ) {
		$context = self::resolve_context( $input );
		if ( is_wp_error( $context ) ) {
			return $context;
		}
		$findings = self::check( $context );
		$summary  = Validator::summary( $findings );
		return array(
			'context'  => self::describe( $context ),
			'valid'    => 0 === $summary['errors'],
			'errors'   => $summary['errors'],
			'warnings' => $summary['warnings'],
			'findings' => $findings,
		);
	}

	/** @return array|\WP_Error */
	public function exec_update_entity( array $input, bool $dry_run = true ) {
		$fields = isset( $input['fields'] ) && is_array( $input['fields'] ) ? $input['fields'] : array();
		$lists  = array_intersect_key( $input, array_flip( array( 'persons', 'opening_hours', 'extra_nodes' ) ) );
		if ( ! $fields && ! $lists ) {
			return new \WP_Error( 'geode_schema_no_fields', 'Nothing to change: pass fields, persons, opening_hours or extra_nodes.', array( 'status' => 400 ) );
		}
		$unknown = array_diff( array_keys( $fields ), Entity::KEYS );
		if ( $unknown ) {
			return new \WP_Error( 'geode_unknown_field', sprintf( 'Unknown field(s): %1$s. Allowed: %2$s', implode( ', ', $unknown ), implode( ', ', Entity::KEYS ) ), array( 'status' => 400 ) );
		}
		$current = Entity::settings();
		$next    = $current;
		$changes = array();
		$errors  = array();
		foreach ( $fields as $key => $value ) {
			$key   = (string) $key;
			$clean = self::clean_entity_value( $key, $value );
			if ( is_wp_error( $clean ) ) {
				$errors[] = $key . ': ' . $clean->get_error_message();
				continue;
			}
			$next[ $key ] = $clean;
		}
		if ( array_key_exists( 'persons', $lists ) ) {
			$next['persons'] = Persons::clean_list( $lists['persons'], $errors );
		}
		if ( array_key_exists( 'opening_hours', $lists ) ) {
			$next['opening_hours'] = Hours::clean( $lists['opening_hours'], $errors );
		}
		if ( array_key_exists( 'extra_nodes', $lists ) ) {
			$next['extra_nodes'] = Extra::clean_list( $lists['extra_nodes'], $next, $errors );
		}
		if ( $errors ) {
			return new \WP_Error( 'geode_schema_invalid_field', 'Nothing saved. ' . implode( ' ', $errors ), array( 'status' => 400 ) );
		}
		foreach ( array_merge( array_keys( $fields ), array_keys( $lists ) ) as $key ) {
			$before = $current[ $key ] ?? '';
			if ( wp_json_encode( $before ) !== wp_json_encode( $next[ $key ] ) ) {
				$changes[ $key ] = array(
					'before' => self::readable( $key, $before ),
					'after'  => self::readable( $key, $next[ $key ] ),
				);
			}
		}
		$context = Context::for_home();
		$result  = array(
			'changes'       => $changes,
			'entity_before' => self::global_preview( $current, $context ),
			'entity_after'  => self::global_preview( $next, $context ),
		);
		if ( ! $dry_run ) {
			foreach ( array_keys( $changes ) as $key ) {
				Store::set_setting( self::ID, (string) $key, $next[ $key ], 'ability' );
			}
		}
		return $result;
	}

	/** @return array|\WP_Error */
	public function exec_detect( array $input, bool $dry_run = false ) {
		$result = Detector::candidates( ! isset( $input['homepage'] ) || false !== $input['homepage'] );
		$fill   = array();
		foreach ( $result['rows'] as $row ) {
			if ( $row['fill'] ) {
				$fill[ $row['key'] ] = $row['detected'];
			}
		}
		return array(
			'candidates' => $result['rows'],
			'would_fill' => $fill,
			'notes'      => $result['notes'],
		);
	}

	/** @return array|\WP_Error */
	public function exec_import( array $input, bool $dry_run = true ) {
		$overwrite = ! empty( $input['overwrite'] );
		if ( 'pages' === ( $input['target'] ?? 'site' ) ) {
			return Importer::import_pages( $input, $dry_run );
		}
		$plan = Importer::plan_site();
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$out = array( 'plan' => self::plan_view( $plan ) );
		if ( ! $dry_run ) {
			$out['result'] = Importer::apply_site( $plan, $overwrite );
		}
		return $out;
	}

	/** A site import plan with decoded additional nodes, for abilities. */
	public static function plan_view( array $plan ): array {
		$nodes = array();
		foreach ( (array) $plan['extra_nodes'] as $item ) {
			$nodes[] = array(
				'scope' => $item['scope'],
				'node'  => json_decode( (string) $item['json'], true ),
			);
		}
		$plan['extra_nodes'] = $nodes;
		$plan['note']        = Importer::source_note( (array) $plan['sources'] );
		unset( $plan['id_map'] );
		return $plan;
	}

	/** Global nodes (entity, logo, website, persons) plus the additional nodes of the home page. */
	private static function global_preview( array $settings, array $context ): array {
		$nodes = Graph::global_nodes( $settings, $context );
		$extra = Extra::for_context( $settings, $context );
		return $extra ? Graph::merge( $nodes, $extra ) : $nodes;
	}

	/** Additional nodes decoded for before/after output; other values unchanged. */
	private static function readable( string $key, $value ) {
		if ( 'extra_nodes' !== $key || ! is_array( $value ) ) {
			return $value;
		}
		return Extra::entries( array( 'extra_nodes' => $value ) );
	}

	/** @return array|\WP_Error Context for post_id, url or the home page. */
	private static function resolve_context( array $input ) {
		$post_id = isset( $input['post_id'] ) ? (int) $input['post_id'] : 0;
		$url     = isset( $input['url'] ) ? trim( (string) $input['url'] ) : '';
		if ( $post_id > 0 ) {
			$post = get_post( $post_id );
			if ( ! $post instanceof \WP_Post || ! in_array( $post->post_type, PostFields::post_types(), true ) ) {
				return new \WP_Error( 'geode_invalid_post', 'Post not found or not handled by GEODE.' );
			}
			$context = Context::for_post( $post );
		} elseif ( '' !== $url ) {
			$context = Context::from_url( $url );
			if ( null === $context ) {
				return new \WP_Error( 'geode_schema_url', 'Only the home page URL or the URL of a post or page can be resolved. Use post_id for other pages.' );
			}
		} else {
			$context = Context::for_home();
		}
		$post = $context['post'] ?? null;
		if ( $post instanceof \WP_Post && ! is_post_publicly_viewable( $post ) && ! current_user_can( 'edit_post', $post->ID ) ) {
			return new \WP_Error( 'geode_forbidden', 'You are not allowed to read this post.' );
		}
		return $context;
	}

	private static function describe( array $context ): array {
		$post = $context['post'] ?? null;
		return array(
			'type'     => (string) $context['type'],
			'post_id'  => $post instanceof \WP_Post ? (int) $post->ID : 0,
			'role'     => (string) $context['role'],
			'url'      => (string) $context['url'],
			'language' => (string) $context['language'],
		);
	}

	private static function entity_input_schema(): array {
		$text  = array( 'type' => 'string' );
		$image = array(
			'type'        => array( 'integer', 'string' ),
			'description' => 'Attachment ID or absolute image URL. Empty string removes it.',
		);
		return array(
			'type'                 => 'object',
			'description'          => 'Entity fields to change. Empty string removes a value.',
			'minProperties'        => 1,
			'additionalProperties' => false,
			'properties'           => array(
				'entity_type'    => array(
					'type' => 'string',
					'enum' => array( 'organization', 'person' ),
				),
				'org_type'       => array(
					'type'        => 'string',
					'enum'        => array_keys( Entity::ORG_TYPES ),
					'description' => 'schema.org type of the organization. LocalBusiness and its subtypes output opening hours and price range.',
				),
				'name'           => $text,
				'alternate_name' => $text,
				'legal_name'     => array(
					'type'        => 'string',
					'description' => 'Registered name incl. legal form. Organizations only.',
				),
				'url'            => array(
					'type'        => 'string',
					'description' => 'Absolute URL. Empty: home page.',
				),
				'logo'           => $image,
				'description'    => $text,
				'slogan'         => $text,
				'same_as'        => array(
					'type'        => 'array',
					'items'       => array( 'type' => 'string' ),
					'description' => 'Complete list of profile URLs (replaces the stored list).',
				),
				'telephone'      => $text,
				'email'          => $text,
				'street'         => $text,
				'postal_code'    => $text,
				'locality'       => $text,
				'region'         => $text,
				'country'        => array(
					'type'        => 'string',
					'description' => 'Two-letter country code, e.g. DE.',
				),
				'latitude'       => array(
					'type'        => array( 'number', 'string' ),
					'description' => 'Decimal degrees, -90 to 90.',
				),
				'longitude'      => array(
					'type'        => array( 'number', 'string' ),
					'description' => 'Decimal degrees, -180 to 180.',
				),
				'price_range'    => $text,
				'vat_id'         => $text,
				'founding_date'  => array(
					'type'        => 'string',
					'pattern'     => '^(\d{4}(-\d{2}(-\d{2})?)?)?$',
					'description' => 'YYYY or YYYY-MM-DD. Organizations only.',
				),
				'employees'      => array(
					'type'        => 'string',
					'pattern'     => '^(\d+(\s*-\s*\d+)?)?$',
					'description' => 'Number or range such as 11-50. Organizations only.',
				),
				'tax_id'         => $text,
				'duns'           => $text,
				'lei_code'       => $text,
				'naics'          => $text,
				'iso6523'        => $text,
				'publishing_principles' => array( 'type' => 'string', 'description' => 'URL of the publishing principles page, or empty.' ),
				'ethics_policy'         => array( 'type' => 'string', 'description' => 'URL, or empty.' ),
				'corrections_policy'    => array( 'type' => 'string', 'description' => 'URL, or empty.' ),
				'ownership_funding'     => array( 'type' => 'string', 'description' => 'URL, or empty.' ),
				'actionable_feedback'   => array( 'type' => 'string', 'description' => 'URL, or empty.' ),
				'diversity_policy'      => array( 'type' => 'string', 'description' => 'URL, or empty.' ),
				'diversity_staffing'    => array( 'type' => 'string', 'description' => 'URL, or empty.' ),
				'job_title'      => array(
					'type'        => 'string',
					'description' => 'Persons only.',
				),
				'image'          => $image,
			),
		);
	}

	private static function persons_input_schema(): array {
		$list = array(
			'type'  => array( 'array', 'string' ),
			'items' => array( 'type' => 'string' ),
		);
		return array(
			'type'        => 'array',
			'maxItems'    => Persons::MAX,
			'description' => 'Complete list of persons (replaces the stored list). Founders are referenced by the organization (founder); a person linked to a WordPress user (user_id) is the author of that user\'s articles.',
			'items'       => array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'required'             => array( 'name' ),
				'properties'           => array(
					'slug'        => array(
						'type'        => 'string',
						'pattern'     => '^[a-z0-9-]*$',
						'description' => 'Part of the @id {home}#person-{slug}. Keep it for existing persons; generated from the name if empty.',
					),
					'name'        => array( 'type' => 'string' ),
					'job_title'   => $list,
					'image'       => array(
						'type'        => array( 'integer', 'string' ),
						'description' => 'Attachment ID or absolute image URL.',
					),
					'url'         => array(
						'type'        => 'string',
						'description' => 'Absolute http(s) URL, or {home}/path for a page of this site (stored with the placeholder, replaced by the home URL on output). Same for same_as.',
					),
					'description' => array( 'type' => 'string' ),
					'same_as'     => $list,
					'email'       => array( 'type' => 'string' ),
					'founder'     => array( 'type' => 'boolean' ),
					'user_id'     => array(
						'type'    => 'integer',
						'minimum' => 0,
					),
				),
			),
		);
	}

	private static function hours_input_schema(): array {
		$time = array(
			'type'    => 'string',
			'pattern' => '^\d{1,2}:\d{2}$',
		);
		$day  = array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => array(
				'closed' => array( 'type' => 'boolean' ),
				'slots'  => array(
					'type'     => 'array',
					'maxItems' => Hours::MAX_SLOTS,
					'items'    => array(
						'type'                 => 'object',
						'additionalProperties' => false,
						'required'             => array( 'opens', 'closes' ),
						'properties'           => array(
							'opens'  => $time,
							'closes' => $time,
						),
					),
				),
			),
		);
		return array(
			'type'                 => 'object',
			'description'          => 'Weekday table, e.g. {"Monday": {"slots": [{"opens": "09:00", "closes": "13:00"}, {"opens": "14:00", "closes": "18:00"}]}, "Sunday": {"closed": true}}. Days left out: no information. Output only for local business types.',
			'additionalProperties' => false,
			'properties'           => array_fill_keys( Hours::DAYS, $day ),
		);
	}

	private static function extra_input_schema(): array {
		return array(
			'type'        => 'array',
			'maxItems'    => Extra::MAX,
			'description' => 'Complete list of additional JSON-LD nodes (replaces the stored list).',
			'items'       => array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'required'             => array( 'node' ),
				'properties'           => array(
					'node'  => array(
						'type'        => 'object',
						'description' => 'One JSON-LD node. @id is generated if missing; "#x" means home URL plus #x, at any depth (stored as the absolute address). The placeholder {home} (e.g. {home}#brand, {home}/about-us/) is stored as written and replaced by the home URL on output, so the node survives a move of the site.',
					),
					'scope' => array(
						'type'    => 'string',
						'enum'    => Extra::SCOPES,
						'default' => 'all',
					),
				),
			),
		);
	}

	/**
	 * Sanitize and validate one entity value.
	 *
	 * @return mixed|\WP_Error Clean value, or WP_Error with a message for the caller.
	 */
	public static function clean_entity_value( string $key, $value ) {
		$fields = array();
		foreach ( self::fields() as $field ) {
			$fields[ $field['key'] ] = $field;
		}
		if ( ! in_array( $key, Entity::KEYS, true ) || ! isset( $fields[ $key ] ) ) {
			return new \WP_Error( 'geode_unknown_field', 'Unknown entity field.' );
		}
		if ( null === $value || ( is_string( $value ) && '' === trim( $value ) ) ) {
			return 'same_as' === $key ? array() : '';
		}
		switch ( $key ) {
			case 'entity_type':
				$value = is_scalar( $value ) ? (string) $value : '';
				return in_array( $value, array( 'organization', 'person' ), true ) ? $value : new \WP_Error( 'geode_invalid_value', 'Use organization or person.' );

			case 'org_type':
				$value = is_scalar( $value ) ? (string) $value : '';
				return isset( Entity::ORG_TYPES[ $value ] ) ? $value : new \WP_Error( 'geode_invalid_value', 'Unknown organization type.' );

			case 'same_as':
				if ( is_string( $value ) ) {
					$value = preg_split( '/\r\n|\r|\n/', $value );
				}
				if ( ! is_array( $value ) ) {
					return new \WP_Error( 'geode_invalid_value', 'Expected a list of URLs.' );
				}
				$urls = array();
				$bad  = array();
				foreach ( $value as $item ) {
					$item = is_scalar( $item ) ? trim( (string) $item ) : '';
					if ( '' === $item ) {
						continue;
					}
					$url = Entity::clean_url( $item );
					if ( '' === $url ) {
						$bad[] = $item;
					} elseif ( ! in_array( $url, $urls, true ) ) {
						$urls[] = $url;
					}
				}
				return $bad ? new \WP_Error( 'geode_invalid_value', 'Not an absolute http(s) URL: ' . implode( ', ', $bad ) ) : $urls;

			case 'logo':
			case 'image':
				if ( is_int( $value ) || ( is_string( $value ) && ctype_digit( trim( $value ) ) ) ) {
					$id = absint( $value );
					if ( $id > 0 && 'attachment' === get_post_type( $id ) && 0 === strpos( (string) get_post_mime_type( $id ), 'image/' ) ) {
						return (string) $id;
					}
					return new \WP_Error( 'geode_invalid_value', 'No image with this attachment ID.' );
				}
				$url = Entity::clean_url( is_scalar( $value ) ? (string) $value : '' );
				return '' !== $url ? $url : new \WP_Error( 'geode_invalid_value', 'Expected an attachment ID or an absolute image URL.' );

			case 'url':
				$url = Entity::clean_url( is_scalar( $value ) ? (string) $value : '' );
				return '' !== $url ? $url : new \WP_Error( 'geode_invalid_value', 'Expected an absolute http(s) URL.' );

			case 'email':
				$email = sanitize_email( is_scalar( $value ) ? (string) $value : '' );
				return '' !== $email && is_email( $email ) ? $email : new \WP_Error( 'geode_invalid_value', 'Not a valid email address.' );

			case 'publishing_principles':
			case 'ethics_policy':
			case 'corrections_policy':
			case 'ownership_funding':
			case 'actionable_feedback':
			case 'diversity_policy':
			case 'diversity_staffing':
				$raw = is_scalar( $value ) ? trim( (string) $value ) : '';
				if ( '' === $raw ) {
					return '';
				}
				$url = Entity::clean_url( $raw );
				return '' !== $url ? $url : new \WP_Error( 'geode_invalid_value', 'Expected an absolute http(s) URL or an empty string.' );

			case 'employees':
				$raw = is_scalar( $value ) ? trim( (string) $value ) : '';
				return '' === $raw || preg_match( '/^\d+(\s*-\s*\d+)?$/', $raw ) ? $raw : new \WP_Error( 'geode_invalid_value', 'Use a number or a range such as 11-50.' );

			case 'founding_date':
				$date = is_scalar( $value ) ? trim( (string) $value ) : '';
				return preg_match( '/^\d{4}(-\d{2}(-\d{2})?)?$/', $date ) ? $date : new \WP_Error( 'geode_invalid_value', 'Use YYYY or YYYY-MM-DD.' );

			case 'latitude':
			case 'longitude':
				$number = Entity::coordinate( $value, 'latitude' === $key ? 90 : 180 );
				return null !== $number ? (string) $number : new \WP_Error( 'geode_invalid_value', 'latitude' === $key ? 'Expected decimal degrees between -90 and 90.' : 'Expected decimal degrees between -180 and 180.' );

			default:
				if ( ! is_scalar( $value ) ) {
					return new \WP_Error( 'geode_invalid_value', 'Expected text.' );
				}
				return Settings::sanitize_field( $fields[ $key ], (string) $value );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Yoast import                                                       */
	/* ------------------------------------------------------------------ */

	/**
	 * Takes over name, logo, contact data and social profiles from Yoast SEO. Fills empty
	 * fields only, logged with source "import". Returns its first argument, so it also works
	 * if the hook is fired as a filter.
	 *
	 * @param mixed $titles Option wpseo_titles.
	 * @param mixed $wpseo  Option wpseo (not needed).
	 * @param mixed $social Option wpseo_social.
	 * @return mixed
	 */
	public function import_yoast( $titles = array(), $wpseo = array(), $social = array() ) {
		$original = $titles;
		$titles   = is_array( $titles ) ? $titles : array();
		$social   = is_array( $social ) ? $social : array();
		$stored   = Settings::module( self::ID );
		$type     = isset( $titles['company_or_person'] ) && 'person' === $titles['company_or_person'] ? 'person' : 'organization';

		// Yoast's schema aggregation endpoint switched on: switch on the GEODE schema feed.
		if ( is_array( $wpseo ) && ! empty( $wpseo['enable_schema_aggregation_endpoint'] ) && ! array_key_exists( 'schema_feed', $stored ) ) {
			Store::set_setting( self::ID, 'schema_feed', true, 'import' );
		}

		// A different entity type is already configured here: do not mix two entities.
		if ( ! empty( $stored['entity_type'] ) && $type !== $stored['entity_type'] ) {
			return $original;
		}
		foreach ( Detector::from_yoast( $titles, $social, $type ) as $key => $value ) {
			if ( array_key_exists( $key, $stored ) && ! self::blank( $stored[ $key ] ) ) {
				continue;
			}
			$clean = self::clean_entity_value( $key, $value );
			if ( is_wp_error( $clean ) || self::blank( $clean ) ) {
				continue;
			}
			Store::set_setting( self::ID, $key, $clean, 'import' );
		}
		return $original;
	}

	private static function blank( $value ): bool {
		return null === $value || '' === $value || array() === $value;
	}

	/* ------------------------------------------------------------------ */
	/* Admin                                                              */
	/* ------------------------------------------------------------------ */

	/** Tabs: organisation, persons, opening hours, additional schema, import. */
	public function render_admin_page(): bool {
		if ( current_user_can( Installer::CAP_MANAGE ) ) {
			AdminPage::render( $this );
		}
		return true;
	}

	/** Check results below the fields of the GEODE meta box. */
	public function metabox_check( $post ): void {
		if ( ! $post instanceof \WP_Post || 'auto-draft' === $post->post_status ) {
			return;
		}
		if ( ! in_array( $post->post_type, PostFields::post_types(), true ) ) {
			return;
		}
		echo '<div class="geode-schema-check" style="margin:8px 0 0">';
		echo '<p><strong>' . esc_html__( 'Structured data check (saved version)', 'geode' ) . '</strong></p>';
		self::render_findings( self::check( Context::for_post( $post ) ) );
		echo '</div>';
	}

	/** Validator findings for a context, plus a finding for unreadable custom JSON-LD. */
	public static function check( array $context ): array {
		$url      = (string) ( $context['url'] ?? '' );
		$findings = Validator::validate( Graph::document( $context ), Graph::base(), $url );
		$post     = $context['post'] ?? null;
		if ( $post instanceof \WP_Post ) {
			$raw = trim( (string) get_post_meta( $post->ID, self::META_KEY, true ) );
			if ( '' !== $raw && null === Graph::parse_custom( $raw, $url ) ) {
				array_unshift( $findings, Validator::finding( 'error', 'custom_json_invalid', __( 'The custom JSON-LD of this page is not a JSON object or array and is ignored.', 'geode' ) ) );
			}
		}
		return $findings;
	}

	public static function render_findings( array $findings ): void {
		if ( ! $findings ) {
			echo '<p>&#10003; ' . esc_html__( 'No problems found.', 'geode' ) . '</p>';
			return;
		}
		echo '<ul style="margin:0 0 8px;list-style:disc;padding-left:20px">';
		foreach ( $findings as $finding ) {
			$error = 'error' === ( $finding['level'] ?? '' );
			echo '<li><strong style="color:' . ( $error ? '#b32d2e' : '#996800' ) . '">' . esc_html( $error ? __( 'Error', 'geode' ) : __( 'Warning', 'geode' ) ) . '</strong> ';
			echo esc_html( (string) ( $finding['message'] ?? '' ) );
			if ( ! empty( $finding['node_id'] ) ) {
				echo ' <code>' . esc_html( (string) $finding['node_id'] ) . '</code>';
			}
			echo '</li>';
		}
		echo '</ul>';
	}
}
