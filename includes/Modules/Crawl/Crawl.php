<?php
/**
 * Crawl optimization, as in Yoast SEO Free: switch off archives (301), category base, RSS additions,
 * remove head links and headers, switch off feeds (301 to the page of the feed), search clean-up, URL
 * parameter clean-up and robots.txt rules for search and wp-json. Every switch is off by default except
 * the attachment redirect and the RSS line, like in Yoast. Yoast's values are imported (empty GEODE
 * settings only).
 *
 * @package Geode
 */

namespace Geode\Modules\Crawl;

use Geode\Core\Module;
use Geode\Core\Settings;
use Geode\Core\Store;

defined( 'ABSPATH' ) || exit;

final class Crawl extends Module {

	const ID = 'crawl';

	/** Yoast wpseo_titles => GEODE setting. */
	const YOAST_TITLES = array(
		'disable-author'      => 'disable_author',
		'disable-date'        => 'disable_date',
		'disable-post_format' => 'disable_post_format',
		'disable-attachment'  => 'disable_attachment',
		'stripcategorybase'   => 'strip_category_base',
		'rssbefore'           => 'rss_before',
		'rssafter'            => 'rss_after',
	);

	/** Yoast wpseo => GEODE setting (same meaning). */
	const YOAST_WPSEO = array(
		'remove_feed_global'               => 'remove_feed_global',
		'remove_feed_global_comments'      => 'remove_feed_global_comments',
		'remove_feed_post_comments'        => 'remove_feed_post_comments',
		'remove_feed_authors'              => 'remove_feed_authors',
		'remove_feed_categories'           => 'remove_feed_categories',
		'remove_feed_tags'                 => 'remove_feed_tags',
		'remove_feed_custom_taxonomies'    => 'remove_feed_custom_taxonomies',
		'remove_feed_post_types'           => 'remove_feed_post_types',
		'remove_feed_search'               => 'remove_feed_search',
		'remove_atom_rdf_feeds'            => 'remove_atom_rdf_feeds',
		'remove_shortlinks'                => 'remove_shortlinks',
		'remove_rest_api_links'            => 'remove_rest_api_links',
		'remove_rsd_wlw_links'             => 'remove_rsd_wlw_links',
		'remove_oembed_links'              => 'remove_oembed_links',
		'remove_generator'                 => 'remove_generator',
		'remove_emoji_scripts'             => 'remove_emoji_scripts',
		'remove_powered_by_header'         => 'remove_powered_by_header',
		'remove_pingback_header'           => 'remove_pingback_header',
		'clean_campaign_tracking_urls'     => 'clean_campaign_tracking_urls',
		'clean_permalinks'                 => 'clean_permalinks',
		'clean_permalinks_extra_variables' => 'clean_permalinks_extra',
		'search_cleanup'                   => 'search_cleanup',
		'search_cleanup_emoji'             => 'search_cleanup_emoji',
		'search_cleanup_patterns'          => 'search_cleanup_patterns',
		'search_character_limit'           => 'search_character_limit',
		'redirect_search_pretty_urls'      => 'redirect_search_pretty_urls',
		'deny_search_crawling'             => 'deny_search_crawling',
		'deny_wp_json_crawling'            => 'deny_wp_json_crawling',
		'deny_adsbot_crawling'             => 'deny_adsbot_crawling',
	);

	/** Yoast AI crawler switches => setting of the files module (value "block"). */
	const YOAST_BOTS = array(
		'deny_gptbot_crawling'          => 'bot_gptbot',
		'deny_ccbot_crawling'           => 'bot_ccbot',
		'deny_google_extended_crawling' => 'bot_google_extended',
	);

	/** Query parameters that are never removed by the permalink clean-up (ad click ids, debugging). */
	const KEEP_PARAMS = array( 'gclid', 'gbraid', 'wbraid', 'gad_source', 'gad_campaignid', 'msclkid', 'fbclid', 'gtm_debug', 'replytocom', 'preview', 'p', 'page_id', 's' );

	public function id(): string {
		return self::ID;
	}

	public function label(): string {
		return __( 'Crawl optimization', 'geode' );
	}

	public function description(): string {
		return __( 'Switch off archives and feeds, remove the category base, clean up the head, URL parameters and the internal search, add a line to RSS items. Like in Yoast SEO, imported from there.', 'geode' );
	}

	public function settings_fields(): array {
		$check = static function ( string $key, string $label, bool $default = false, string $description = '' ): array {
			return array(
				'key'         => $key,
				'label'       => $label,
				'type'        => 'checkbox',
				'default'     => $default,
				'description' => $description,
			);
		};
		return array(
			// Archives and URLs.
			$check( 'disable_author', __( 'Switch off author archives (301 to the home page)', 'geode' ), false, __( 'For sites with one author: the author archive repeats the blog.', 'geode' ) ),
			$check( 'disable_date', __( 'Switch off date archives (301 to the home page)', 'geode' ) ),
			$check( 'disable_post_format', __( 'Switch off post format archives (301 to the home page)', 'geode' ) ),
			$check( 'disable_attachment', __( 'Redirect attachment pages to the file itself', 'geode' ), true, __( 'Attachment pages are thin pages with only an image.', 'geode' ) ),
			$check( 'strip_category_base', __( 'Remove the category base from category URLs', 'geode' ), false, __( '/category/news/ becomes /news/. Old URLs redirect with 301.', 'geode' ) ),
			// RSS.
			array(
				'key'         => 'rss_before',
				'label'       => __( 'RSS: text before each item', 'geode' ),
				'type'        => 'textarea',
				'default'     => '',
				/* translators: %s: list of variables */
				'description' => sprintf( __( 'Variables: %s', 'geode' ), '%postlink%, %bloglink%, %authorlink%, %blogdesclink%' ),
			),
			array(
				'key'         => 'rss_after',
				'label'       => __( 'RSS: text after each item', 'geode' ),
				'type'        => 'textarea',
				'default'     => self::rss_after_default(),
				'description' => __( 'Names the source when others copy the feed. Empty: no text.', 'geode' ),
			),
			// Head and headers.
			$check( 'remove_shortlinks', __( 'Remove shortlinks (?p=123) from head and headers', 'geode' ) ),
			$check( 'remove_rest_api_links', __( 'Remove REST API links from head and headers', 'geode' ) ),
			$check( 'remove_rsd_wlw_links', __( 'Remove RSD and Windows Live Writer links', 'geode' ) ),
			$check( 'remove_oembed_links', __( 'Remove oEmbed links', 'geode' ) ),
			$check( 'remove_generator', __( 'Remove the generator tag (WordPress version)', 'geode' ) ),
			$check( 'remove_emoji_scripts', __( 'Remove the emoji scripts', 'geode' ) ),
			$check( 'remove_powered_by_header', __( 'Remove the X-Powered-By header', 'geode' ) ),
			$check( 'remove_pingback_header', __( 'Remove the X-Pingback header', 'geode' ) ),
			// Feeds.
			$check( 'remove_feed_global', __( 'Switch off the main feed of the posts', 'geode' ) ),
			$check( 'remove_feed_global_comments', __( 'Switch off the comments feed of the site', 'geode' ) ),
			$check( 'remove_feed_post_comments', __( 'Switch off the comments feeds of single posts', 'geode' ) ),
			$check( 'remove_feed_authors', __( 'Switch off author feeds', 'geode' ) ),
			$check( 'remove_feed_categories', __( 'Switch off category feeds', 'geode' ) ),
			$check( 'remove_feed_tags', __( 'Switch off tag feeds', 'geode' ) ),
			$check( 'remove_feed_custom_taxonomies', __( 'Switch off feeds of other taxonomies', 'geode' ) ),
			$check( 'remove_feed_post_types', __( 'Switch off feeds of post type archives', 'geode' ) ),
			$check( 'remove_feed_search', __( 'Switch off search result feeds', 'geode' ) ),
			$check( 'remove_atom_rdf_feeds', __( 'Switch off Atom and RDF feeds (RSS stays)', 'geode' ) ),
			// Internal search.
			$check( 'search_cleanup', __( 'Limit the length of search terms', 'geode' ) ),
			array(
				'key'     => 'search_character_limit',
				'label'   => __( 'Maximum length of a search term', 'geode' ),
				'type'    => 'number',
				'default' => 50,
				'min'     => 1,
				'max'     => 500,
			),
			$check( 'search_cleanup_emoji', __( 'Block searches with emoji and other symbols', 'geode' ) ),
			$check( 'search_cleanup_patterns', __( 'Block searches with typical spam patterns', 'geode' ), false, __( 'Links, HTML and spam punctuation in the search term.', 'geode' ) ),
			$check( 'redirect_search_pretty_urls', __( 'Redirect /search/term/ to ?s=term', 'geode' ) ),
			$check( 'deny_search_crawling', __( 'robots.txt: keep crawlers out of internal search results', 'geode' ) ),
			$check( 'deny_wp_json_crawling', __( 'robots.txt: keep crawlers out of /wp-json/', 'geode' ) ),
			$check( 'deny_adsbot_crawling', __( 'robots.txt: keep Google AdsBot out', 'geode' ), false, __( 'Only if you do not run Google Ads.', 'geode' ) ),
			// URL parameters.
			$check( 'clean_campaign_tracking_urls', __( 'Move utm_ parameters behind a # (one URL per page for search engines)', 'geode' ), false, __( 'Analytics tools that read the hash keep counting campaigns.', 'geode' ) ),
			$check( 'clean_permalinks', __( 'Redirect URLs with unknown parameters to the clean URL', 'geode' ), false, __( 'Advanced. Click ids of ad networks (gclid, msclkid, fbclid and similar) always stay.', 'geode' ) ),
			array(
				'key'         => 'clean_permalinks_extra',
				'label'       => __( 'Additional parameters to keep', 'geode' ),
				'type'        => 'list',
				'default'     => array(),
				'description' => __( 'One per line, e.g. ref or lang.', 'geode' ),
			),
		);
	}

	public function register(): void {
		add_action( 'geode/import/yoast/settings', array( __CLASS__, 'import_from_yoast' ), 10, 3 );
		add_action( 'geode/setting_changed', array( __CLASS__, 'setting_changed' ), 10, 2 );
		add_action( 'init', array( CategoryBase::class, 'maybe_flush' ), 99 );
		if ( self::opt( 'strip_category_base' ) ) {
			CategoryBase::register();
		}
		add_filter( 'robots_txt', array( __CLASS__, 'robots_txt' ), 20 );
		if ( is_admin() ) {
			return;
		}
		self::clean_head();
		add_action( 'template_redirect', array( __CLASS__, 'template_redirect' ), 1 );
		add_action( 'pre_get_posts', array( __CLASS__, 'limit_search' ) );
		add_filter( 'the_content_feed', array( __CLASS__, 'rss_content' ) );
		add_filter( 'the_excerpt_rss', array( __CLASS__, 'rss_content' ) );
	}

	/**
	 * Defaults without translation calls: settings are read on plugins_loaded, and loading translations
	 * that early triggers a notice (WordPress 6.7+) whose output breaks every redirect.
	 */
	const DEFAULTS = array(
		'disable_attachment'     => true,
		'search_character_limit' => 50,
		'clean_permalinks_extra' => array(),
		'rss_before'             => '',
	);

	/** Setting with its default (false for switches). */
	private static function opt( string $key ) {
		if ( 'rss_after' === $key ) {
			// Only read in feeds (after init), so the translated default is safe here.
			return Settings::get( self::ID, $key, self::rss_after_default() );
		}
		return Settings::get( self::ID, $key, array_key_exists( $key, self::DEFAULTS ) ? self::DEFAULTS[ $key ] : false );
	}

	/** Default text after each feed item; the variables are inserted after translation, so translators keep them. */
	private static function rss_after_default(): string {
		/* translators: 1: variable for the link to the post, 2: variable for the link to the site */
		return sprintf( __( 'The post %1$s appeared first on %2$s.', 'geode' ), '%postlink%', '%bloglink%' );
	}

	/**
	 * Category base switched on or off: rebuild the rewrite rules on the next request.
	 *
	 * @param string $module Module id.
	 * @param string $key    Setting key.
	 */
	public static function setting_changed( $module, $key ): void {
		if ( self::ID === $module && 'strip_category_base' === $key ) {
			CategoryBase::schedule_flush();
		}
	}

	/* ------------------------------------------------------------------
	 * Head and headers
	 * ------------------------------------------------------------------ */

	private static function clean_head(): void {
		if ( self::opt( 'remove_shortlinks' ) ) {
			remove_action( 'wp_head', 'wp_shortlink_wp_head', 10 );
			remove_action( 'template_redirect', 'wp_shortlink_header', 11 );
		}
		if ( self::opt( 'remove_rest_api_links' ) ) {
			remove_action( 'wp_head', 'rest_output_link_wp_head', 10 );
			remove_action( 'template_redirect', 'rest_output_link_header', 11 );
		}
		if ( self::opt( 'remove_rsd_wlw_links' ) ) {
			remove_action( 'wp_head', 'rsd_link' );
			remove_action( 'wp_head', 'wlwmanifest_link' );
		}
		if ( self::opt( 'remove_oembed_links' ) ) {
			remove_action( 'wp_head', 'wp_oembed_add_discovery_links' );
		}
		if ( self::opt( 'remove_generator' ) ) {
			remove_action( 'wp_head', 'wp_generator' );
			add_filter( 'the_generator', '__return_empty_string' );
		}
		if ( self::opt( 'remove_emoji_scripts' ) ) {
			remove_action( 'wp_head', 'print_emoji_detection_script', 7 );
			remove_action( 'wp_print_styles', 'print_emoji_styles' );
			remove_action( 'wp_enqueue_scripts', 'wp_enqueue_emoji_styles' );
			remove_filter( 'the_content_feed', 'wp_staticize_emoji' );
			remove_filter( 'comment_text_rss', 'wp_staticize_emoji' );
			remove_filter( 'wp_mail', 'wp_staticize_emoji_for_email' );
			add_filter( 'emoji_svg_url', '__return_false' );
		}
		if ( self::opt( 'remove_powered_by_header' ) ) {
			add_action( 'wp', array( __CLASS__, 'remove_powered_by' ) );
		}
		if ( self::opt( 'remove_pingback_header' ) ) {
			add_filter( 'wp_headers', array( __CLASS__, 'remove_pingback' ) );
		}
		$feed_links = array(
			'feed_links_show_posts_feed'                  => 'remove_feed_global',
			'feed_links_show_comments_feed'               => 'remove_feed_global_comments',
			'feed_links_extra_show_post_comments_feed'    => 'remove_feed_post_comments',
			'feed_links_extra_show_author_feed'           => 'remove_feed_authors',
			'feed_links_extra_show_category_feed'         => 'remove_feed_categories',
			'feed_links_extra_show_tag_feed'              => 'remove_feed_tags',
			'feed_links_extra_show_tax_feed'              => 'remove_feed_custom_taxonomies',
			'feed_links_extra_show_post_type_archive_feed' => 'remove_feed_post_types',
			'feed_links_extra_show_search_feed'           => 'remove_feed_search',
		);
		foreach ( $feed_links as $filter => $setting ) {
			if ( self::opt( $setting ) ) {
				add_filter( $filter, '__return_false' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filters.
			}
		}
	}

	public static function remove_powered_by(): void {
		if ( function_exists( 'header_remove' ) && ! headers_sent() ) {
			header_remove( 'X-Powered-By' );
		}
	}

	/** @param array $headers Response headers. */
	public static function remove_pingback( $headers ) {
		if ( is_array( $headers ) ) {
			unset( $headers['X-Pingback'] );
		}
		return $headers;
	}

	/* ------------------------------------------------------------------
	 * Redirects: archives, attachments, feeds, search, URL parameters
	 * ------------------------------------------------------------------ */

	public static function template_redirect(): void {
		if ( is_feed() ) {
			self::maybe_redirect_feed();
			return;
		}
		if ( is_author() && self::opt( 'disable_author' ) ) {
			self::redirect( home_url( '/' ) );
		}
		if ( is_date() && self::opt( 'disable_date' ) ) {
			self::redirect( home_url( '/' ) );
		}
		if ( is_tax( 'post_format' ) && self::opt( 'disable_post_format' ) ) {
			self::redirect( home_url( '/' ) );
		}
		if ( is_attachment() && self::opt( 'disable_attachment' ) ) {
			$file = wp_get_attachment_url( (int) get_queried_object_id() );
			self::redirect( $file ? (string) $file : home_url( '/' ) );
		}
		if ( is_search() ) {
			self::search_redirects();
		}
		if ( ! is_user_logged_in() && 'GET' === self::method() ) {
			self::clean_parameters();
		}
	}

	private static function maybe_redirect_feed(): void {
		$type   = (string) get_query_var( 'feed' );
		$key    = 'remove_feed_global';
		$target = home_url( '/' );
		$object = get_queried_object();
		if ( is_comment_feed() ) {
			if ( is_singular() ) {
				$key    = 'remove_feed_post_comments';
				$target = (string) get_permalink( (int) get_queried_object_id() );
			} else {
				$key = 'remove_feed_global_comments';
			}
		} elseif ( is_category() || is_tag() || is_tax() ) {
			$key  = is_category() ? 'remove_feed_categories' : ( is_tag() ? 'remove_feed_tags' : 'remove_feed_custom_taxonomies' );
			$link = $object instanceof \WP_Term ? get_term_link( $object ) : '';
			if ( is_string( $link ) && '' !== $link ) {
				$target = $link;
			}
		} elseif ( is_author() ) {
			$key    = 'remove_feed_authors';
			$target = (string) get_author_posts_url( (int) get_queried_object_id() );
		} elseif ( is_search() ) {
			$key    = 'remove_feed_search';
			$target = (string) get_search_link( get_search_query( false ) );
		} elseif ( is_post_type_archive() ) {
			$key  = 'remove_feed_post_types';
			$link = get_post_type_archive_link( (string) get_query_var( 'post_type' ) );
			if ( $link ) {
				$target = (string) $link;
			}
		}
		if ( self::opt( $key ) ) {
			self::redirect( $target );
		}
		if ( in_array( $type, array( 'atom', 'rdf' ), true ) && self::opt( 'remove_atom_rdf_feeds' ) ) {
			$current = self::current_url();
			$rss     = false !== strpos( $current, '?' ) && false !== strpos( $current, 'feed=' )
				? add_query_arg( 'feed', 'rss2', $current )
				: (string) preg_replace( '#/(atom|rdf)/?(\?.*)?$#', '/$2', $current );
			self::redirect( $rss );
		}
	}

	private static function search_redirects(): void {
		$term = get_search_query( false );
		if ( self::opt( 'redirect_search_pretty_urls' ) && ! isset( $_GET['s'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only check of the URL form.
			self::redirect( add_query_arg( 's', rawurlencode( $term ), home_url( '/' ) ) );
		}
		if ( self::opt( 'search_cleanup_emoji' ) && preg_match( '/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{FE0F}\x{200D}]/u', $term ) ) {
			self::redirect( home_url( '/' ) );
		}
		if ( self::opt( 'search_cleanup_patterns' ) && preg_match( '#(https?:|www\.|<[a-z/]|[：（）【】［］])#iu', $term ) ) {
			self::redirect( home_url( '/' ) );
		}
	}

	/**
	 * Limit the search term of the main query (Yoast: search_cleanup with search_character_limit).
	 *
	 * @param \WP_Query $query Query.
	 */
	public static function limit_search( $query ): void {
		if ( ! $query instanceof \WP_Query || ! $query->is_main_query() || ! $query->is_search() || ! self::opt( 'search_cleanup' ) ) {
			return;
		}
		$limit = max( 1, (int) self::opt( 'search_character_limit' ) );
		$term  = (string) $query->get( 's' );
		if ( function_exists( 'mb_strlen' ) && mb_strlen( $term ) > $limit ) {
			$query->set( 's', mb_substr( $term, 0, $limit ) );
		}
	}

	/** utm_ parameters behind a #, unknown parameters away (each only if switched on). */
	private static function clean_parameters(): void {
		$query = array();
		// The query string of the sanitized request URI (request_uri()), not $_SERVER['QUERY_STRING'].
		$raw   = (string) wp_parse_url( self::request_uri(), PHP_URL_QUERY );
		if ( '' === $raw || is_preview() || is_customize_preview() ) {
			return;
		}
		parse_str( $raw, $query );
		$utm   = array();
		$drop  = array();
		$keep  = array_merge( self::KEEP_PARAMS, array_map( 'strval', (array) self::opt( 'clean_permalinks_extra' ) ) );
		$known = isset( $GLOBALS['wp'] ) && $GLOBALS['wp'] instanceof \WP ? (array) $GLOBALS['wp']->public_query_vars : array();
		foreach ( array_keys( $query ) as $param ) {
			$param = (string) $param;
			if ( 0 === strpos( $param, 'utm_' ) ) {
				if ( self::opt( 'clean_campaign_tracking_urls' ) ) {
					$utm[ $param ] = $query[ $param ];
				}
				continue;
			}
			if ( self::opt( 'clean_permalinks' ) && ! in_array( $param, $keep, true ) && ! in_array( $param, $known, true ) ) {
				$drop[] = $param;
			}
		}
		if ( ! $utm && ! $drop ) {
			return;
		}
		$target = remove_query_arg( array_merge( array_keys( $utm ), $drop ), self::current_url() );
		if ( $utm ) {
			$target .= '#' . http_build_query( $utm );
		}
		self::redirect( $target );
	}

	/* ------------------------------------------------------------------
	 * RSS
	 * ------------------------------------------------------------------ */

	/** @param string $content Feed content of an item. */
	public static function rss_content( $content ) {
		if ( ! is_feed() ) {
			return $content;
		}
		$before = self::rss_text( (string) self::opt( 'rss_before' ) );
		$after  = self::rss_text( (string) self::opt( 'rss_after' ) );
		return ( '' !== $before ? '<p>' . $before . '</p>' : '' ) . $content . ( '' !== $after ? '<p>' . $after . '</p>' : '' );
	}

	/** Text with the four RSS variables replaced by links; the text itself is escaped. */
	private static function rss_text( string $text ): string {
		$text = trim( $text );
		if ( '' === $text ) {
			return '';
		}
		$post   = get_post();
		$author = $post instanceof \WP_Post ? (int) $post->post_author : 0;
		$links  = array(
			'%postlink%'     => $post instanceof \WP_Post ? '<a href="' . esc_url( (string) get_permalink( $post ) ) . '">' . esc_html( get_the_title( $post ) ) . '</a>' : '',
			'%bloglink%'     => '<a href="' . esc_url( home_url( '/' ) ) . '">' . esc_html( get_bloginfo( 'name' ) ) . '</a>',
			'%authorlink%'   => $author ? '<a href="' . esc_url( (string) get_author_posts_url( $author ) ) . '">' . esc_html( (string) get_the_author_meta( 'display_name', $author ) ) . '</a>' : '',
			'%blogdesclink%' => '<a href="' . esc_url( home_url( '/' ) ) . '">' . esc_html( trim( get_bloginfo( 'name' ) . ' - ' . get_bloginfo( 'description' ), ' -' ) ) . '</a>',
		);
		return strtr( esc_html( $text ), $links );
	}

	/* ------------------------------------------------------------------
	 * robots.txt
	 * ------------------------------------------------------------------ */

	/**
	 * Adds Disallow lines to the group "User-agent: *" (and a group for AdsBot).
	 *
	 * @param string $output robots.txt.
	 */
	public static function robots_txt( $output ) {
		$output = (string) $output;
		$lines  = array();
		if ( self::opt( 'deny_search_crawling' ) ) {
			$lines[] = 'Disallow: /?s=';
			$lines[] = 'Disallow: /page/*/?s=';
			$lines[] = 'Disallow: /search/';
		}
		if ( self::opt( 'deny_wp_json_crawling' ) ) {
			$lines[] = 'Disallow: /wp-json/';
			$lines[] = 'Disallow: /?rest_route=';
		}
		if ( $lines ) {
			$lines = array_values( array_filter( $lines, static function ( $line ) use ( $output ) {
				return false === stripos( $output, $line );
			} ) );
		}
		if ( $lines ) {
			if ( preg_match( '/^User-agent:\s*\*\s*$/mi', $output, $match, PREG_OFFSET_CAPTURE ) ) {
				$pos    = $match[0][1] + strlen( $match[0][0] );
				$output = substr( $output, 0, $pos ) . "\n" . implode( "\n", $lines ) . substr( $output, $pos );
			} else {
				$output = "User-agent: *\n" . implode( "\n", $lines ) . "\n\n" . $output;
			}
		}
		if ( self::opt( 'deny_adsbot_crawling' ) && false === stripos( $output, 'User-agent: AdsBot' ) ) {
			$output = rtrim( $output ) . "\n\nUser-agent: AdsBot\nDisallow: /\n";
		}
		return $output;
	}

	/* ------------------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------------------ */

	private static function method(): string {
		return isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
	}

	/**
	 * Request URI (path and query), sanitized with esc_url_raw(): percent encoding is kept, characters that are
	 * not allowed in URLs are dropped. Only used to build redirects on this host (wp_safe_redirect()).
	 */
	private static function request_uri(): string {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		return '' !== $uri ? $uri : '/';
	}

	/** Requested URL (host + request URI; REQUEST_URI already contains a subdirectory install path). */
	private static function current_url(): string {
		$uri  = self::request_uri();
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$port = wp_parse_url( home_url(), PHP_URL_PORT );
		return set_url_scheme( 'http://' . $host . ( $port ? ':' . $port : '' ) . $uri );
	}

	/** 301 on the same site, then stop. */
	private static function redirect( string $url ): void {
		if ( '' === $url || untrailingslashit( $url ) === untrailingslashit( self::current_url() ) ) {
			return;
		}
		wp_safe_redirect( $url, 301, 'GEODE' );
		exit;
	}

	/* ------------------------------------------------------------------
	 * Yoast import (called from Yoast\Importer via hook)
	 * ------------------------------------------------------------------ */

	/**
	 * @param mixed $wpseo_titles Option wpseo_titles.
	 * @param mixed $wpseo        Option wpseo (unfiltered).
	 * @param mixed $wpseo_social Option wpseo_social (unused).
	 */
	public static function import_from_yoast( $wpseo_titles = array(), $wpseo = array(), $wpseo_social = array() ): void {
		$titles = is_array( $wpseo_titles ) ? $wpseo_titles : array();
		$wpseo  = is_array( $wpseo ) ? $wpseo : array();
		$stored = Settings::module( self::ID );
		$fields = array();
		foreach ( ( new self() )->settings_fields() as $field ) {
			$fields[ $field['key'] ] = $field;
		}
		$pairs = array();
		foreach ( self::YOAST_TITLES as $yoast_key => $key ) {
			if ( array_key_exists( $yoast_key, $titles ) ) {
				$pairs[ $key ] = $titles[ $yoast_key ];
			}
		}
		foreach ( self::YOAST_WPSEO as $yoast_key => $key ) {
			if ( array_key_exists( $yoast_key, $wpseo ) ) {
				$pairs[ $key ] = $wpseo[ $yoast_key ];
			}
		}
		foreach ( $pairs as $key => $value ) {
			if ( array_key_exists( $key, $stored ) || ! isset( $fields[ $key ] ) ) {
				continue;
			}
			if ( in_array( $key, array( 'rss_before', 'rss_after' ), true ) ) {
				$value = self::from_yoast_variables( (string) $value );
			} elseif ( 'clean_permalinks_extra' === $key ) {
				$value = array_values( array_filter( array_map( 'trim', explode( ',', (string) $value ) ) ) );
			}
			Store::set_setting( self::ID, $key, Settings::sanitize_field( $fields[ $key ], $value ), 'import' );
		}
		$files = Settings::module( 'files' );
		foreach ( self::YOAST_BOTS as $yoast_key => $files_key ) {
			if ( ! empty( $wpseo[ $yoast_key ] ) && ! array_key_exists( $files_key, $files ) ) {
				Store::set_setting( 'files', $files_key, 'block', 'import' );
			}
		}
	}

	/** %%POSTLINK%% => %postlink% (Yoast variables in RSS texts). */
	private static function from_yoast_variables( string $text ): string {
		$text = (string) preg_replace_callback(
			'/%%(POSTLINK|BLOGLINK|AUTHORLINK|BLOGDESCLINK)%%/i',
			static function ( $match ) {
				return '%' . strtolower( $match[1] ) . '%';
			},
			$text
		);
		return trim( wp_strip_all_tags( $text ) );
	}
}
