<?php
/**
 * Imports Yoast SEO data into GEODE: per post (_yoast_wpseo_*), per term (wpseo_taxonomy_meta)
 * and global templates (wpseo_titles, wpseo_social). Works in batches, always previewable,
 * writes only through PostFields/Store (source "import", logged and revertable) and never
 * changes or deletes Yoast data.
 *
 * @package Geode
 */

namespace Geode\Modules\Yoast;

use Geode\Core\Installer;
use Geode\Core\Plugin;
use Geode\Core\PostFields;
use Geode\Core\Settings;
use Geode\Core\Store;
use Geode\Modules\Meta\CustomField;
use Geode\Modules\Meta\Meta;
use Geode\Modules\Meta\TermFields;

defined( 'ABSPATH' ) || exit;

final class Importer {

	/** Posts per batch in the admin screen. */
	const BATCH = 100;

	/** Yoast post meta keys (without the "_yoast_wpseo_" prefix) that carry importable data. */
	const POST_KEYS = array( 'title', 'metadesc', 'canonical', 'meta-robots-noindex', 'meta-robots-nofollow', 'opengraph-title', 'opengraph-description', 'opengraph-image', 'opengraph-image-id', 'focuskw', 'primary_category', 'bctitle', 'meta-robots-adv', 'schema_page_type', 'schema_article_type' );

	/**
	 * Yoast separator option => character Yoast actually prints.
	 * Note: Yoast labels "sc-lt" as "less than" but prints "&#062;" (>) and vice versa; the import keeps
	 * what visitors saw.
	 */
	const SEPARATORS = array(
		'sc-dash'   => '-',
		'sc-ndash'  => "\u{2013}",
		'sc-mdash'  => "\u{2014}",
		'sc-colon'  => ':',
		'sc-middot' => "\u{00B7}",
		'sc-bull'   => "\u{2022}",
		'sc-star'   => '*',
		'sc-smstar' => "\u{22C6}",
		'sc-pipe'   => '|',
		'sc-tilde'  => '~',
		'sc-laquo'  => "\u{00AB}",
		'sc-raquo'  => "\u{00BB}",
		'sc-lt'     => '>',
		'sc-gt'     => '<',
	);

	/**
	 * Yoast variable (without %%) => GEODE variable. Also translated: %%cf_<field>%% => %customfield(<field>)%
	 * (custom field, unless CustomField blocks the name) and, in the values and templates of entries only,
	 * %%focuskw%% => the imported focus keyword (FOCUS_KEYWORD). Everything else is removed and reported as warning.
	 */
	const VARIABLES = array(
		'title'                => '%title%',
		'sitename'             => '%sitename%',
		'sitedesc'             => '%tagline%',
		'sep'                  => '%sep%',
		'page'                 => '%page%',
		'excerpt'              => '%excerpt%',
		'excerpt_only'         => '%excerpt%',
		'category'             => '%category%',
		'primary_category'     => '%category%',
		'term_title'           => '%term%',
		'category_title'       => '%term%',
		'term_description'     => '%excerpt%',
		'category_description' => '%excerpt%',
		'tag_description'      => '%excerpt%',
		'name'                 => '%author%',
		'searchphrase'         => '%search%',
		'date'                 => '%date%',
		'currentyear'          => '%year%',
		'pt_plural'            => '%post_type%',
		'pt_single'            => '%post_type%',
		'archive_title'        => '%title%',
	);

	/** %%focuskw%% of an entry: its focus keyword, which the import copies from _yoast_wpseo_focuskw. */
	const FOCUS_KEYWORD = '%customfield(_geode_focus_keyword)%';

	/** Context of translate() for values and templates of entries (posts, pages, other post types). */
	const ENTRY = 'entry';

	/** @var array<string,int> Unmapped Yoast variables found during this run. */
	private static $unmapped = array();

	/** @var array<string,array> Warnings of this run (Yoast variables removed), keyed by place and variable. */
	private static $warnings = array();

	/** @var string[] Variables the last translate() call removed. */
	private static $removed = array();

	/** @var string Context of the running translate() call. */
	private static $context = '';

	/**
	 * Run one batch.
	 *
	 * @param array $args offset, limit, overwrite, include_terms, include_settings.
	 * @return array|\WP_Error Report.
	 */
	public static function run( array $args, bool $dry_run ) {
		if ( ! Plugin::instance()->is_active( Meta::ID ) ) {
			return new \WP_Error( 'geode_meta_inactive', __( 'The module "Titles & meta" must be active to import Yoast data.', 'geode' ) );
		}
		$offset           = max( 0, (int) ( $args['offset'] ?? 0 ) );
		$limit            = max( 1, min( 500, (int) ( $args['limit'] ?? self::BATCH ) ) );
		$overwrite        = ! empty( $args['overwrite'] );
		$include_terms    = ! array_key_exists( 'include_terms', $args ) || ! empty( $args['include_terms'] );
		$include_settings = ! array_key_exists( 'include_settings', $args ) || ! empty( $args['include_settings'] );
		self::$unmapped   = array();
		self::$warnings   = array();

		$total  = self::count_posts();
		$ids    = self::post_ids( $offset, $limit );
		$report = array(
			'dry_run'     => $dry_run,
			'yoast'       => Yoast::yoast_active() ? (string) WPSEO_VERSION : '',
			'offset'      => $offset,
			'limit'       => $limit,
			'overwrite'   => $overwrite,
			'total_posts' => $total,
			'processed'   => count( $ids ),
			'next_offset' => $offset + count( $ids ),
			'done'        => count( $ids ) < $limit || $offset + count( $ids ) >= $total,
			'posts'       => array(
				'with_changes'  => 0,
				'field_changes' => 0,
				'kept_existing' => 0,
				'errors'        => array(),
				'items'         => array(),
			),
		);

		if ( $ids ) {
			update_meta_cache( 'post', $ids );
		}
		foreach ( $ids as $post_id ) {
			$result = self::import_post( $post_id, $overwrite, $dry_run, $report['posts']['kept_existing'] );
			if ( null === $result ) {
				continue;
			}
			if ( isset( $result['error'] ) ) {
				$report['posts']['errors'][] = $result;
				continue;
			}
			++$report['posts']['with_changes'];
			$report['posts']['field_changes'] += count( $result['changes'] );
			if ( count( $report['posts']['items'] ) < 50 ) {
				$report['posts']['items'][] = $result;
			}
		}

		// Terms and global templates once, with the first batch.
		if ( 0 === $offset ) {
			if ( $include_terms ) {
				$report['terms'] = self::import_terms( $overwrite, $dry_run );
			}
			if ( $include_settings ) {
				if ( current_user_can( Installer::CAP_MANAGE ) ) {
					$report['settings'] = self::import_settings( $overwrite, $dry_run );
					if ( ! $dry_run ) {
						$titles = get_option( 'wpseo_titles', array() );
						/**
						 * Fires after the Yoast settings import, so other modules (schema) can take over
						 * organisation, person and profile data.
						 *
						 * @param array $wpseo_titles Option wpseo_titles.
						 * @param array $wpseo        Option wpseo (unfiltered).
						 * @param array $wpseo_social Option wpseo_social.
						 */
						$social = get_option( 'wpseo_social', array() );
						do_action( 'geode/import/yoast/settings', is_array( $titles ) ? $titles : array(), Yoast::raw_wpseo_option(), is_array( $social ) ? $social : array() );
					}
				} else {
					$report['settings'] = array( 'note' => 'Skipped: importing global templates requires the geode_manage capability.' );
				}
			}
		}

		$report['unmapped_variables'] = self::$unmapped;
		$report['warnings']           = self::finish_warnings( self::$warnings );
		return $report;
	}

	/* ------------------------------------------------------------------
	 * Posts
	 * ------------------------------------------------------------------ */

	/** SQL fragment and parameters for posts with importable Yoast data. */
	private static function where(): array {
		global $wpdb;
		$keys = array();
		foreach ( self::POST_KEYS as $key ) {
			$keys[] = '_yoast_wpseo_' . $key;
		}
		$types = PostFields::post_types();
		if ( ! $types ) {
			$types = array( 'post' );
		}
		$key_placeholders  = implode( ', ', array_fill( 0, count( $keys ), '%s' ) );
		$type_placeholders = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
		$sql               = "FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id"
			. " WHERE pm.meta_key IN ({$key_placeholders}) AND pm.meta_value NOT IN ('', '0')"
			. " AND p.post_type IN ({$type_placeholders}) AND p.post_status NOT IN ('trash', 'auto-draft', 'inherit')";
		return array( $sql, array_merge( $keys, $types ) );
	}

	public static function count_posts(): int {
		global $wpdb;
		list( $sql, $params ) = self::where();
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT p.ID) {$sql}", $params ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
	}

	/** @return int[] */
	public static function post_ids( int $offset, int $limit ): array {
		global $wpdb;
		list( $sql, $params ) = self::where();
		$params[] = $limit;
		$params[] = $offset;
		$ids      = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT p.ID {$sql} ORDER BY p.ID ASC LIMIT %d OFFSET %d", $params ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * @param int $kept Counter of values left alone because GEODE already has one.
	 * @return array|null Null if there is nothing to change.
	 */
	private static function import_post( int $post_id, bool $overwrite, bool $dry_run, int &$kept ): ?array {
		$yoast = static function ( string $key ) use ( $post_id ): string {
			$value = get_post_meta( $post_id, '_yoast_wpseo_' . $key, true );
			return is_scalar( $value ) ? trim( (string) $value ) : '';
		};

		$values    = array();
		$post_type = (string) get_post_type( $post_id );
		$text      = array(
			'title'                 => '_geode_title',
			'metadesc'              => '_geode_description',
			'opengraph-title'       => '_geode_og_title',
			'opengraph-description' => '_geode_og_description',
		);
		foreach ( $text as $yoast_key => $geode_key ) {
			$value = self::translate( $yoast( $yoast_key ), self::ENTRY );
			self::note( 'posts', $post_type, $geode_key );
			if ( '' !== $value ) {
				$values[ $geode_key ] = $value;
			}
		}
		if ( '' !== $yoast( 'canonical' ) ) {
			$values['_geode_canonical'] = $yoast( 'canonical' );
		}
		if ( '1' === $yoast( 'meta-robots-noindex' ) ) {
			$values['_geode_noindex'] = true;
		}
		if ( '1' === $yoast( 'meta-robots-nofollow' ) ) {
			$values['_geode_nofollow'] = true;
		}
		$image_id = $yoast( 'opengraph-image-id' );
		if ( 1 === preg_match( '/^[0-9]+$/', $image_id ) && (int) $image_id > 0 ) {
			$values['_geode_og_image'] = $image_id;
		} elseif ( '' !== $yoast( 'opengraph-image' ) ) {
			$values['_geode_og_image'] = esc_url_raw( $yoast( 'opengraph-image' ) );
		}
		if ( '' !== $yoast( 'focuskw' ) ) {
			$values['_geode_focus_keyword'] = $yoast( 'focuskw' );
		}
		// Only fields that are registered (their module is active); unknown keys would reject the whole post.
		$known   = PostFields::all();
		$primary = $yoast( 'primary_category' );
		if ( isset( $known['_geode_primary_category'] ) && 1 === preg_match( '/^[0-9]+$/', $primary ) && (int) $primary > 0 && term_exists( (int) $primary, 'category' ) ) {
			$values['_geode_primary_category'] = $primary;
		}
		if ( isset( $known['_geode_breadcrumb_title'] ) && '' !== $yoast( 'bctitle' ) ) {
			$values['_geode_breadcrumb_title'] = self::translate( $yoast( 'bctitle' ), self::ENTRY );
			self::note( 'posts', $post_type, '_geode_breadcrumb_title' );
		}
		$page_type = $yoast( 'schema_page_type' );
		if ( isset( $known['_geode_page_type'] ) && in_array( $page_type, \Geode\Modules\Schema\Graph::PAGE_TYPES, true ) ) {
			$values['_geode_page_type'] = $page_type;
		}
		$article_type = $yoast( 'schema_article_type' );
		if ( isset( $known['_geode_article_type'] ) ) {
			if ( 'none' === strtolower( $article_type ) ) {
				$values['_geode_article_type'] = 'none';
			} elseif ( in_array( $article_type, \Geode\Modules\Schema\Graph::ARTICLE_TYPES, true ) ) {
				$values['_geode_article_type'] = $article_type;
			}
		}
		// "noimageindex,noarchive,nosnippet" (or "none"/"-" for nothing).
		$adv = array_map( 'trim', explode( ',', strtolower( $yoast( 'meta-robots-adv' ) ) ) );
		foreach ( array( 'noimageindex', 'noarchive', 'nosnippet' ) as $directive ) {
			if ( in_array( $directive, $adv, true ) && isset( $known[ '_geode_' . $directive ] ) ) {
				$values[ '_geode_' . $directive ] = true;
			}
		}
		if ( ! $values ) {
			return null;
		}

		if ( ! $overwrite ) {
			$current = PostFields::values( $post_id );
			foreach ( array_keys( $values ) as $key ) {
				$existing = $current[ $key ] ?? '';
				if ( true === $existing || ( is_string( $existing ) && '' !== trim( $existing ) ) ) {
					unset( $values[ $key ] );
					++$kept;
				}
			}
			if ( ! $values ) {
				return null;
			}
		}

		$result = PostFields::update( $post_id, $values, $dry_run, 'import' );
		if ( is_wp_error( $result ) ) {
			return array(
				'post_id' => $post_id,
				'error'   => $result->get_error_message(),
			);
		}
		if ( empty( $result['changes'] ) ) {
			return null;
		}
		return array(
			'post_id' => $post_id,
			'title'   => get_the_title( $post_id ),
			'changes' => $result['changes'],
		);
	}

	/* ------------------------------------------------------------------
	 * Terms
	 * ------------------------------------------------------------------ */

	public static function count_terms(): int {
		$all   = get_option( 'wpseo_taxonomy_meta', array() );
		$count = 0;
		if ( ! is_array( $all ) ) {
			return 0;
		}
		foreach ( $all as $terms ) {
			if ( ! is_array( $terms ) ) {
				continue;
			}
			foreach ( $terms as $data ) {
				if ( is_array( $data ) && ( ! empty( $data['wpseo_title'] ) || ! empty( $data['wpseo_desc'] ) || ( isset( $data['wpseo_noindex'] ) && 'noindex' === $data['wpseo_noindex'] ) ) ) {
					++$count;
				}
			}
		}
		return $count;
	}

	private static function import_terms( bool $overwrite, bool $dry_run ): array {
		$out = array(
			'with_changes'  => 0,
			'field_changes' => 0,
			'kept_existing' => 0,
			'items'         => array(),
		);
		$all = get_option( 'wpseo_taxonomy_meta', array() );
		if ( ! is_array( $all ) ) {
			return $out;
		}
		foreach ( $all as $taxonomy => $terms ) {
			$taxonomy = (string) $taxonomy;
			if ( ! is_array( $terms ) || ! taxonomy_exists( $taxonomy ) ) {
				continue;
			}
			foreach ( $terms as $term_id => $data ) {
				if ( ! is_array( $data ) ) {
					continue;
				}
				$term = get_term( (int) $term_id, $taxonomy );
				if ( ! $term instanceof \WP_Term ) {
					continue;
				}
				$title = Meta::sanitize_template( self::translate( (string) ( $data['wpseo_title'] ?? '' ) ) );
				self::note( 'terms', $taxonomy, '_geode_title' );
				$description = Meta::sanitize_template( self::translate( (string) ( $data['wpseo_desc'] ?? '' ) ), true );
				self::note( 'terms', $taxonomy, '_geode_description' );
				$values = array(
					'_geode_title'       => $title,
					'_geode_description' => $description,
					'_geode_noindex'     => ( isset( $data['wpseo_noindex'] ) && 'noindex' === $data['wpseo_noindex'] ) ? '1' : '',
				);
				$changes = array();
				foreach ( $values as $key => $value ) {
					if ( '' === $value ) {
						continue;
					}
					$before = (string) get_term_meta( $term->term_id, $key, true );
					if ( $before === $value ) {
						continue;
					}
					if ( '' !== $before && ! $overwrite ) {
						++$out['kept_existing'];
						continue;
					}
					$changes[ $key ] = array(
						'before' => $before,
						'after'  => $value,
					);
					if ( ! $dry_run ) {
						Store::set_term_meta( $term->term_id, $key, $value, 'import' );
					}
				}
				if ( ! $changes ) {
					continue;
				}
				++$out['with_changes'];
				$out['field_changes'] += count( $changes );
				if ( count( $out['items'] ) < 50 ) {
					$out['items'][] = array(
						'term_id'  => (int) $term->term_id,
						'taxonomy' => $taxonomy,
						'name'     => $term->name,
						'changes'  => $changes,
					);
				}
			}
		}
		return $out;
	}

	/* ------------------------------------------------------------------
	 * Global templates
	 * ------------------------------------------------------------------ */

	private static function import_settings( bool $overwrite, bool $dry_run ): array {
		$out    = array(
			'changes'       => array(),
			'kept_existing' => array(),
		);
		$fields = array();
		foreach ( Meta::instance()->settings_fields() as $field ) {
			if ( isset( $field['key'] ) ) {
				$fields[ $field['key'] ] = $field;
			}
		}
		$titles = get_option( 'wpseo_titles', array() );
		$social = get_option( 'wpseo_social', array() );
		$stored = Settings::module( Meta::ID );

		foreach ( self::settings_candidates( is_array( $titles ) ? $titles : array(), is_array( $social ) ? $social : array() ) as $key => $value ) {
			if ( ! isset( $fields[ $key ] ) ) {
				continue;
			}
			$type   = $fields[ $key ]['type'] ?? 'text';
			$clean  = in_array( $type, array( 'text', 'textarea' ), true )
				? Meta::sanitize_template( $value, 'textarea' === $type )
				: Settings::sanitize_field( $fields[ $key ], $value );
			$before = Meta::option( $key );
			if ( wp_json_encode( $before ) === wp_json_encode( $clean ) ) {
				continue;
			}
			$default    = $fields[ $key ]['default'] ?? '';
			$customized = array_key_exists( $key, $stored ) && wp_json_encode( $stored[ $key ] ) !== wp_json_encode( $default );
			if ( $customized && ! $overwrite ) {
				$out['kept_existing'][] = $key;
				continue;
			}
			$out['changes'][ $key ] = array(
				'before' => $before,
				'after'  => $clean,
			);
			if ( ! $dry_run ) {
				Store::set_setting( Meta::ID, $key, $clean, 'import' );
			}
		}
		return $out;
	}

	/** GEODE setting key => value derived from Yoast options. */
	private static function settings_candidates( array $titles, array $social ): array {
		$out = array();
		if ( isset( $titles['separator'] ) && array_key_exists( (string) $titles['separator'], self::SEPARATORS ) ) {
			$out['separator'] = self::SEPARATORS[ (string) $titles['separator'] ];
		}
		self::text( $out, $titles, 'title-home-wpseo', 'title_home' );
		self::text( $out, $titles, 'metadesc-home-wpseo', 'desc_home' );

		foreach ( PostFields::post_types() as $type ) {
			self::text( $out, $titles, 'title-' . $type, 'title_pt_' . $type, self::ENTRY );
			self::text( $out, $titles, 'metadesc-' . $type, 'desc_pt_' . $type, self::ENTRY );
			self::flag( $out, $titles, 'noindex-' . $type, 'noindex_pt_' . $type );
			self::text( $out, $titles, 'title-ptarchive-' . $type, 'title_ptarchive_' . $type );
			self::text( $out, $titles, 'metadesc-ptarchive-' . $type, 'desc_ptarchive_' . $type );
		}
		foreach ( TermFields::taxonomies() as $taxonomy ) {
			self::text( $out, $titles, 'title-tax-' . $taxonomy, 'title_tax_' . $taxonomy );
			self::text( $out, $titles, 'metadesc-tax-' . $taxonomy, 'desc_tax_' . $taxonomy );
			self::flag( $out, $titles, 'noindex-tax-' . $taxonomy, 'noindex_tax_' . $taxonomy );
		}

		self::text( $out, $titles, 'title-author-wpseo', 'title_author' );
		self::text( $out, $titles, 'metadesc-author-wpseo', 'desc_author' );
		self::flag( $out, $titles, 'noindex-author-wpseo', 'noindex_author' );
		self::text( $out, $titles, 'title-archive-wpseo', 'title_date' );
		self::text( $out, $titles, 'social-title-author-wpseo', 'og_title_author' );
		self::text( $out, $titles, 'social-description-author-wpseo', 'og_desc_author' );
		self::text( $out, $titles, 'social-title-archive-wpseo', 'og_title_date' );
		self::text( $out, $titles, 'social-description-archive-wpseo', 'og_desc_date' );
		foreach ( array( 'author' => 'author', 'archive' => 'date' ) as $yoast_archive => $archive ) {
			$image_id  = (int) ( $titles[ 'social-image-id-' . $yoast_archive . '-wpseo' ] ?? 0 );
			$image_url = $image_id > 0 ? (string) wp_get_attachment_url( $image_id ) : (string) ( $titles[ 'social-image-url-' . $yoast_archive . '-wpseo' ] ?? '' );
			if ( '' !== $image_url ) {
				$out[ 'og_image_' . $archive ] = esc_url_raw( $image_url );
			}
		}
		self::text( $out, $titles, 'metadesc-archive-wpseo', 'desc_date' );
		self::flag( $out, $titles, 'noindex-archive-wpseo', 'noindex_date' );
		self::text( $out, $titles, 'title-search-wpseo', 'title_search' );
		self::text( $out, $titles, 'title-404-wpseo', 'title_404' );
		if ( array_key_exists( 'noindex-attachment', $titles ) || array_key_exists( 'disable-attachment', $titles ) ) {
			// Yoast's "redirect attachment pages" keeps them out of the index, too.
			$out['noindex_attachment'] = ! empty( $titles['noindex-attachment'] ) || ! empty( $titles['disable-attachment'] );
		}

		if ( ! empty( $social['og_default_image'] ) && is_string( $social['og_default_image'] ) ) {
			$out['og_default_image'] = $social['og_default_image'];
		}
		if ( array_key_exists( 'opengraph', $social ) ) {
			$out['og_enabled'] = (bool) $social['opengraph'];
		}
		if ( array_key_exists( 'twitter', $social ) ) {
			$out['twitter_enabled'] = (bool) $social['twitter'];
		}
		if ( ! empty( $social['twitter_site'] ) && is_string( $social['twitter_site'] ) ) {
			$out['twitter_site'] = $social['twitter_site'];
		}
		if ( isset( $social['twitter_card_type'] ) && in_array( $social['twitter_card_type'], array( 'summary', 'summary_large_image' ), true ) ) {
			$out['twitter_card'] = $social['twitter_card_type'];
		}
		return $out;
	}

	/**
	 * Copy a non-empty Yoast template, with variables translated; removed variables become warnings of the template.
	 *
	 * @param string $context self::ENTRY for templates of entries, else empty.
	 */
	private static function text( array &$out, array $titles, string $yoast_key, string $geode_key, string $context = '' ): void {
		if ( isset( $titles[ $yoast_key ] ) && is_string( $titles[ $yoast_key ] ) && '' !== trim( $titles[ $yoast_key ] ) ) {
			$value = self::translate( $titles[ $yoast_key ], $context );
			self::note( 'template', $geode_key, $geode_key );
			if ( '' !== $value ) {
				$out[ $geode_key ] = $value;
			}
		}
	}

	/** Copy a Yoast on/off value. */
	private static function flag( array &$out, array $titles, string $yoast_key, string $geode_key ): void {
		if ( array_key_exists( $yoast_key, $titles ) ) {
			$out[ $geode_key ] = (bool) $titles[ $yoast_key ];
		}
	}

	/* ------------------------------------------------------------------
	 * Variables
	 * ------------------------------------------------------------------ */

	/**
	 * Translate Yoast variables (%%title%%) into GEODE variables (%title%). Unknown ones are removed and reported;
	 * the ones this call removed are kept for note().
	 *
	 * @param string $context self::ENTRY for values and templates of entries (enables %%focuskw%%), else empty.
	 */
	public static function translate( string $text, string $context = '' ): string {
		self::$removed = array();
		if ( false === strpos( $text, '%%' ) ) {
			return trim( $text );
		}
		self::$context = $context;
		$result        = preg_replace_callback( '/%%([^%\s]+)%%/', array( __CLASS__, 'translate_variable' ), $text );
		self::$context = '';
		$text          = null === $result ? $text : $result;
		$clean         = preg_replace( '/\s{2,}/u', ' ', $text );
		return trim( null === $clean ? $text : $clean );
	}

	/**
	 * Callback of translate(). Public only because preg_replace_callback calls it.
	 *
	 * @internal
	 * @param array $match Regex match.
	 */
	public static function translate_variable( array $match ): string {
		$name = strtolower( $match[1] );
		if ( array_key_exists( $name, self::VARIABLES ) ) {
			return self::VARIABLES[ $name ];
		}
		// %%cf_<field>%%: the field name keeps its case (meta keys are case-sensitive).
		if ( 0 === strpos( $name, 'cf_' ) ) {
			$field = substr( (string) $match[1], 3 );
			if ( CustomField::allowed( $field ) ) {
				return '%customfield(' . $field . ')%';
			}
		}
		if ( 'focuskw' === $name && self::ENTRY === self::$context ) {
			return self::FOCUS_KEYWORD;
		}
		$token                    = $match[0];
		self::$unmapped[ $token ] = ( self::$unmapped[ $token ] ?? 0 ) + 1;
		self::$removed[]          = $token;
		return '';
	}

	/* ------------------------------------------------------------------
	 * Warnings: Yoast variables that were removed, per template, post type or taxonomy
	 * ------------------------------------------------------------------ */

	/**
	 * Remember the variables the last translate() call removed.
	 *
	 * @param string $scope  "template" (global template), "posts" (values of entries) or "terms".
	 * @param string $object Setting key, post type or taxonomy.
	 * @param string $field  Setting key or GEODE meta key.
	 */
	private static function note( string $scope, string $object, string $field ): void {
		foreach ( array_unique( self::$removed ) as $token ) {
			$key = $scope . '|' . $object . '|' . $field . '|' . $token;
			if ( ! isset( self::$warnings[ $key ] ) ) {
				self::$warnings[ $key ] = array(
					'scope'    => $scope,
					'object'   => $object,
					'field'    => $field,
					'variable' => $token,
					'count'    => 0,
				);
			}
			++self::$warnings[ $key ]['count'];
		}
		self::$removed = array();
	}

	/**
	 * Warnings of the report: a list with a readable message each.
	 *
	 * @param array $warnings Warnings keyed by place and variable.
	 * @return array<int,array{scope:string,object:string,field:string,variable:string,count:int,message:string}>
	 */
	private static function finish_warnings( array $warnings ): array {
		$out = array();
		foreach ( $warnings as $warning ) {
			if ( ! is_array( $warning ) || ! isset( $warning['scope'], $warning['object'], $warning['field'], $warning['variable'] ) ) {
				continue;
			}
			$warning['count']   = (int) ( $warning['count'] ?? 1 );
			$warning['message'] = self::warning_message( $warning );
			$out[]              = $warning;
		}
		return $out;
	}

	/**
	 * Add the warnings of a batch to those of earlier batches (counts summed per place and variable), at most 100.
	 *
	 * @param array $total Warnings so far (list).
	 * @param array $batch Warnings of the batch (list).
	 */
	public static function merge_warnings( array $total, array $batch ): array {
		$keyed = array();
		foreach ( array_merge( $total, $batch ) as $warning ) {
			if ( ! is_array( $warning ) || ! isset( $warning['scope'], $warning['object'], $warning['field'], $warning['variable'] ) ) {
				continue;
			}
			$key = $warning['scope'] . '|' . $warning['object'] . '|' . $warning['field'] . '|' . $warning['variable'];
			if ( isset( $keyed[ $key ] ) ) {
				$keyed[ $key ]['count'] += (int) ( $warning['count'] ?? 1 );
			} else {
				$keyed[ $key ] = $warning;
			}
		}
		return array_slice( self::finish_warnings( $keyed ), 0, 100 );
	}

	/**
	 * Readable warning, e.g. 'Template "Posts: title": variable %%modified%% cannot be transferred and was removed.'
	 * Built when shown, so it appears in the language of the person who reads it.
	 *
	 * @param array $warning Entry of the report's warnings.
	 */
	public static function warning_message( array $warning ): string {
		$scope    = (string) ( $warning['scope'] ?? '' );
		$object   = (string) ( $warning['object'] ?? '' );
		$field    = (string) ( $warning['field'] ?? '' );
		$variable = (string) ( $warning['variable'] ?? '' );
		$count    = max( 1, (int) ( $warning['count'] ?? 1 ) );
		if ( 'template' === $scope ) {
			return sprintf(
				/* translators: 1: name of the template, 2: Yoast variable such as %%modified%% */
				__( 'Template "%1$s": variable %2$s cannot be transferred and was removed.', 'geode' ),
				self::setting_label( $field ),
				$variable
			);
		}
		if ( 'terms' === $scope ) {
			$taxonomy = get_taxonomy( $object );
			return sprintf(
				/* translators: 1: taxonomy name, 2: field name, 3: Yoast variable such as %%modified%%, 4: number of terms */
				_n( '%1$s, field "%2$s": variable %3$s cannot be transferred and was removed (%4$d term).', '%1$s, field "%2$s": variable %3$s cannot be transferred and was removed (%4$d terms).', $count, 'geode' ),
				$taxonomy ? $taxonomy->labels->name : $object,
				self::field_label( $field ),
				$variable,
				$count
			);
		}
		$type = get_post_type_object( $object );
		return sprintf(
			/* translators: 1: post type name, 2: field name, 3: Yoast variable such as %%modified%%, 4: number of entries */
			_n( '%1$s, field "%2$s": variable %3$s cannot be transferred and was removed (%4$d entry).', '%1$s, field "%2$s": variable %3$s cannot be transferred and was removed (%4$d entries).', $count, 'geode' ),
			$type ? $type->labels->name : $object,
			self::field_label( $field ),
			$variable,
			$count
		);
	}

	/** Label of a setting of the module "Titles & meta" ("Posts: title"), else its key. */
	private static function setting_label( string $key ): string {
		foreach ( Meta::instance()->settings_fields() as $field ) {
			if ( isset( $field['key'] ) && $key === $field['key'] ) {
				return (string) ( $field['label'] ?? $key );
			}
		}
		return $key;
	}

	/** Label of a GEODE field of entries or terms ("SEO title"), else its key. */
	private static function field_label( string $key ): string {
		$fields = PostFields::all();
		return isset( $fields[ $key ]['label'] ) ? (string) $fields[ $key ]['label'] : $key;
	}

	/* ------------------------------------------------------------------
	 * Reports across batches (admin screen)
	 * ------------------------------------------------------------------ */

	/** Add a batch report to the running total. */
	public static function merge( array $total, array $batch ): array {
		if ( ! $total ) {
			return $batch;
		}
		$total['processed']                 = (int) ( $total['processed'] ?? 0 ) + (int) $batch['processed'];
		$total['next_offset']               = $batch['next_offset'];
		$total['done']                      = $batch['done'];
		$total['total_posts']               = $batch['total_posts'];
		$total['posts']['with_changes']    += (int) $batch['posts']['with_changes'];
		$total['posts']['field_changes']   += (int) $batch['posts']['field_changes'];
		$total['posts']['kept_existing']   += (int) $batch['posts']['kept_existing'];
		$total['posts']['errors']           = array_slice( array_merge( $total['posts']['errors'], $batch['posts']['errors'] ), 0, 50 );
		$total['posts']['items']            = array_slice( array_merge( $total['posts']['items'], $batch['posts']['items'] ), 0, 50 );
		foreach ( (array) $batch['unmapped_variables'] as $token => $count ) {
			$total['unmapped_variables'][ $token ] = (int) ( $total['unmapped_variables'][ $token ] ?? 0 ) + (int) $count;
		}
		$total['warnings'] = self::merge_warnings( (array) ( $total['warnings'] ?? array() ), (array) ( $batch['warnings'] ?? array() ) );
		return $total;
	}
}
