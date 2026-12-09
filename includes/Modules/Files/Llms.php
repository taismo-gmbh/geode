<?php
/**
 * llms.txt, served virtually at /llms.txt (never written to disk).
 *
 * Automatic mode, following the llms.txt proposal (llmstxt.org):
 *   # {entity name; the site title if a person publishes the site}
 *   > {entity description (organizations only), else the tagline, else the description of the home page}
 *   {optional introduction}
 *   ## {section per page role}   - [Title](URL): description
 *   ## Optional                  other pages an agent may skip
 *   {optional closing text}
 * Pages with noindex, a canonical elsewhere or the roles home, legal and utility are left out.
 * Custom mode serves the stored text. The credit line at the end follows Head::credit() (filter geode/credit).
 *
 * @package Geode
 */

namespace Geode\Modules\Files;

use Geode\Core\PageRole;
use Geode\Core\Settings;
use Geode\Modules\Sitemaps\Cache;
use Geode\Modules\Sitemaps\Indexability;
use Geode\Modules\Sitemaps\Site;

defined( 'ABSPATH' ) || exit;

final class Llms {

	const GROUP           = 'files';
	const DESCRIPTION_MAX = 300;

	/** The llms.txt as it is served now. */
	public static function content(): string {
		if ( 'custom' === Settings::get( Files::ID, 'llms_mode', 'auto' ) ) {
			$custom = trim( str_replace( array( "\r\n", "\r" ), "\n", (string) Settings::get( Files::ID, 'llms_custom', '' ) ) );
			if ( '' !== $custom ) {
				return $custom . "\n" . self::credit();
			}
		}

		$locale = get_locale();
		$key    = 'llms_' . $locale;
		$cached = Cache::get( self::GROUP, $key );
		if ( is_string( $cached ) && '' !== $cached ) {
			return $cached;
		}
		// Headings in the site language, also when an admin with another language opens the preview.
		$switched = switch_to_locale( $locale );
		$text     = self::generate();
		if ( $switched ) {
			restore_previous_locale();
		}
		Cache::set( self::GROUP, $key, $text );
		return $text;
	}

	/**
	 * Section headings per page role, in output order. Roles not listed here are left out.
	 * "Optional" is the keyword of the llms.txt proposal for links an agent may skip, so it is not translated.
	 *
	 * @return array<string,string>
	 */
	public static function sections(): array {
		/**
		 * Sections of the automatic llms.txt: page role => heading.
		 *
		 * @param array<string,string> $sections
		 */
		return (array) apply_filters(
			'geode/files/llms_sections',
			array(
				'service'  => __( 'Services', 'geode' ),
				'location' => __( 'Locations', 'geode' ),
				'about'    => __( 'About', 'geode' ),
				'contact'  => __( 'Contact', 'geode' ),
				'hub'      => __( 'Overviews', 'geode' ),
				'article'  => __( 'Articles', 'geode' ),
				'glossary' => __( 'Glossary', 'geode' ),
				'job'      => __( 'Jobs', 'geode' ),
				'page'     => 'Optional',
			)
		);
	}

	private static function generate(): string {
		// A person who publishes the site is not its name: "Halber Tag Urlaub", not "Jane Doe".
		$organization = 'person' !== Settings::get( 'schema', 'entity_type', 'organization' );
		$name         = $organization ? Indexability::plain( (string) Settings::get( 'schema', 'name', '' ) ) : '';
		if ( '' === $name ) {
			$name = Indexability::plain( get_bloginfo( 'name' ) );
		}
		$description = $organization ? Indexability::plain( (string) Settings::get( 'schema', 'description', '' ) ) : '';
		if ( '' === $description ) {
			$description = Indexability::plain( get_bloginfo( 'description' ) );
		}
		if ( '' === $description ) {
			$description = self::home_description();
		}

		$out = '# ' . $name . "\n";
		if ( '' !== $description ) {
			$out .= "\n> " . $description . "\n";
		}
		$intro = self::block( (string) Settings::get( Files::ID, 'llms_intro', '' ) );
		if ( '' !== $intro ) {
			$out .= "\n" . $intro . "\n";
		}

		$entries = self::collect();
		foreach ( self::sections() as $role => $heading ) {
			if ( empty( $entries[ $role ] ) ) {
				continue;
			}
			$out .= "\n## " . Indexability::plain( $heading ) . "\n\n";
			foreach ( $entries[ $role ] as $entry ) {
				$out .= '- [' . self::link_text( $entry['title'] ) . '](' . self::link_url( $entry['url'] ) . ')';
				$out .= '' !== $entry['description'] ? ': ' . $entry['description'] : '';
				$out .= "\n";
			}
		}

		$outro = self::block( (string) Settings::get( Files::ID, 'llms_outro', '' ) );
		if ( '' !== $outro ) {
			$out .= "\n" . $outro . "\n";
		}
		return $out . self::credit();
	}

	/**
	 * Indexable posts grouped by role, sorted and capped per section.
	 *
	 * @return array<string,array<int,array<string,mixed>>>
	 */
	private static function collect(): array {
		$roles   = array_keys( self::sections() );
		$limit   = max( 1, min( 500, (int) Settings::get( Files::ID, 'llms_limit', 25 ) ) );
		$buckets = array();

		foreach ( Indexability::post_types() as $post_type ) {
			/**
			 * Query of one post type for llms.txt. Language plugins filter it to the current language.
			 *
			 * @param array  $args
			 * @param string $post_type
			 */
			$args  = apply_filters(
				'geode/files/llms_query_args',
				array(
					'post_type'           => $post_type,
					'post_status'         => 'publish',
					'has_password'        => false,
					'posts_per_page'      => 300,
					'orderby'             => 'date',
					'order'               => 'DESC',
					'no_found_rows'       => true,
					'ignore_sticky_posts' => true,
					'suppress_filters'    => false,
				),
				$post_type
			);
			$query = new \WP_Query( $args );
			foreach ( $query->posts as $post ) {
				if ( ! $post instanceof \WP_Post ) {
					continue;
				}
				$role = PageRole::of( $post );
				if ( ! in_array( $role, $roles, true ) || ! Indexability::post_is_indexable( $post ) ) {
					continue;
				}
				$title = Indexability::plain( $post->post_title );
				if ( '' === $title ) {
					continue;
				}
				$buckets[ $role ][] = array(
					'title'       => $title,
					'url'         => (string) get_permalink( $post ),
					'description' => self::shorten( Indexability::description_for( $post ) ),
					'date'        => (string) $post->post_date_gmt,
					'order'       => (int) $post->menu_order,
				);
			}
		}

		foreach ( $buckets as $role => $list ) {
			if ( 'article' === $role || 'job' === $role ) {
				usort(
					$list,
					static function ( $a, $b ) {
						return strcmp( $b['date'], $a['date'] );
					}
				);
			} elseif ( 'glossary' === $role ) {
				usort(
					$list,
					static function ( $a, $b ) {
						return strnatcasecmp( $a['title'], $b['title'] );
					}
				);
			} else {
				usort(
					$list,
					static function ( $a, $b ) {
						return $a['order'] === $b['order'] ? strnatcasecmp( $a['title'], $b['title'] ) : $a['order'] - $b['order'];
					}
				);
			}
			$buckets[ $role ] = array_slice( $list, 0, $limit );
		}
		return $buckets;
	}

	/** Description of a static front page (meta description, excerpt), '' if there is none or it is not indexable. */
	private static function home_description(): string {
		$front = 'page' === get_option( 'show_on_front' ) ? get_post( (int) get_option( 'page_on_front' ) ) : null;
		if ( ! $front instanceof \WP_Post || 'publish' !== $front->post_status || ! Indexability::post_is_indexable( $front ) ) {
			return '';
		}
		return self::shorten( Indexability::description_for( $front ) );
	}

	private static function credit(): string {
		return Site::credit() ? "\nGenerated by " . Site::CREDIT_NAME . ': ' . Site::credit_url() . "\n" : '';
	}

	/** Free text from the settings: line endings normalized, trimmed. */
	private static function block( string $text ): string {
		return trim( str_replace( array( "\r\n", "\r" ), "\n", $text ) );
	}

	private static function shorten( string $text ): string {
		if ( mb_strlen( $text ) <= self::DESCRIPTION_MAX ) {
			return $text;
		}
		$cut   = mb_substr( $text, 0, self::DESCRIPTION_MAX - 1 );
		$words = preg_replace( '/\s+\S*$/u', '', $cut );
		return ( is_string( $words ) && '' !== $words ? $words : $cut ) . "\u{2026}";
	}

	private static function link_text( string $text ): string {
		return str_replace( array( '\\', '[', ']' ), array( '\\\\', '\\[', '\\]' ), $text );
	}

	private static function link_url( string $url ): string {
		return str_replace( array( ' ', '(', ')' ), array( '%20', '%28', '%29' ), $url );
	}
}
