<?php
/**
 * Frontend output of the Meta module: document title, robots (through the core wp_robots filter),
 * and on "geode/head" the description, canonical, Open Graph and Twitter tags.
 *
 * @package Geode
 */

namespace Geode\Modules\Meta;

defined( 'ABSPATH' ) || exit;

final class Frontend {

	public static function init(): void {
		add_filter( 'pre_get_document_title', array( __CLASS__, 'document_title' ), 20 );
		add_filter( 'wp_robots', array( __CLASS__, 'robots' ), 20 );
		add_action( 'wp', array( __CLASS__, 'remove_core_canonical' ), 99 );
		add_action( 'geode/head', array( __CLASS__, 'head' ), 10 );
	}

	private static function active(): bool {
		return did_action( 'wp' ) && ! is_admin() && ! is_feed() && Meta::output_enabled();
	}

	/** Core prints its own canonical for single entries only; Meta prints one for every context. */
	public static function remove_core_canonical(): void {
		if ( Meta::output_enabled() ) {
			remove_action( 'wp_head', 'rel_canonical' );
		}
	}

	/**
	 * The value returned here is printed by core without escaping, so it is escaped here.
	 *
	 * @param string $title Title from earlier filters.
	 */
	public static function document_title( $title ) {
		if ( ! self::active() ) {
			return $title;
		}
		$data = Resolver::current();
		return '' !== $data['title'] ? esc_html( $data['title'] ) : $title;
	}

	/**
	 * Robots directives. Existing noindex/nofollow from core or other plugins (search, login,
	 * WooCommerce cart) are kept; GEODE only adds its own rules.
	 *
	 * @param array $robots Directive => true|string.
	 */
	public static function robots( $robots ) {
		$robots = is_array( $robots ) ? $robots : array();
		if ( ! self::active() || '0' === (string) get_option( 'blog_public' ) ) {
			return $robots;
		}
		$data     = Resolver::current();
		$noindex  = $data['noindex'] || ! empty( $robots['noindex'] );
		$nofollow = $data['nofollow'] || ! empty( $robots['nofollow'] );

		if ( $noindex ) {
			unset( $robots['index'], $robots['max-image-preview'], $robots['max-snippet'], $robots['max-video-preview'] );
			$robots['noindex'] = true;
		} else {
			unset( $robots['noindex'] );
			$robots['index']             = true;
			$robots['max-image-preview'] = 'large';
			$robots['max-snippet']       = '-1';
			$robots['max-video-preview'] = '-1';
		}
		if ( $nofollow ) {
			unset( $robots['follow'] );
			$robots['nofollow'] = true;
		} else {
			unset( $robots['nofollow'] );
			$robots['follow'] = true;
		}
		// Advanced directives per page (Yoast: meta-robots-adv).
		if ( ! $noindex && $data['object'] instanceof \WP_Post ) {
			$id = (int) $data['object']->ID;
			if ( get_post_meta( $id, '_geode_noimageindex', true ) ) {
				unset( $robots['max-image-preview'] );
				$robots['noimageindex'] = true;
			}
			if ( get_post_meta( $id, '_geode_noarchive', true ) ) {
				$robots['noarchive'] = true;
			}
			if ( get_post_meta( $id, '_geode_nosnippet', true ) ) {
				unset( $robots['max-snippet'] );
				$robots['nosnippet'] = true;
			}
		}
		return $robots;
	}

	/** Prints the tags on "geode/head". Everything is escaped here. */
	public static function head(): void {
		if ( ! self::active() ) {
			return;
		}
		$data = Resolver::current();
		$tags = array();

		if ( '' !== $data['description'] ) {
			$tags[] = self::tag( 'name', 'description', $data['description'] );
		}
		if ( ! $data['noindex'] && '' !== $data['canonical'] ) {
			$tags[] = '<link rel="canonical" href="' . esc_url( $data['canonical'] ) . '" />';
		}

		if ( Meta::option( 'og_enabled' ) ) {
			$tags[] = self::tag( 'property', 'og:locale', self::locale() );
			$tags[] = self::tag( 'property', 'og:type', $data['og_type'] );
			if ( '' !== $data['og_title'] ) {
				$tags[] = self::tag( 'property', 'og:title', $data['og_title'] );
			}
			if ( '' !== $data['og_description'] ) {
				$tags[] = self::tag( 'property', 'og:description', $data['og_description'] );
			}
			if ( '' !== $data['url'] ) {
				$tags[] = self::url_tag( 'property', 'og:url', $data['url'] );
			}
			$tags[] = self::tag( 'property', 'og:site_name', Resolver::plain( get_bloginfo( 'name' ) ) );
			if ( ! empty( $data['image'] ) ) {
				$image  = $data['image'];
				$tags[] = self::url_tag( 'property', 'og:image', $image['url'] );
				if ( $image['width'] > 0 && $image['height'] > 0 ) {
					$tags[] = self::tag( 'property', 'og:image:width', (string) $image['width'] );
					$tags[] = self::tag( 'property', 'og:image:height', (string) $image['height'] );
				}
				if ( '' !== $image['type'] ) {
					$tags[] = self::tag( 'property', 'og:image:type', $image['type'] );
				}
				if ( '' !== $image['alt'] ) {
					$tags[] = self::tag( 'property', 'og:image:alt', $image['alt'] );
				}
			}
			if ( '' !== $data['published'] ) {
				$tags[] = self::tag( 'property', 'article:published_time', $data['published'] );
			}
			if ( '' !== $data['modified'] ) {
				$tags[] = self::tag( 'property', 'article:modified_time', $data['modified'] );
			}
		}

		if ( Meta::option( 'twitter_enabled' ) ) {
			$card   = (string) Meta::option( 'twitter_card' );
			$tags[] = self::tag( 'name', 'twitter:card', 'summary' === $card ? 'summary' : 'summary_large_image' );
			$site   = self::twitter_handle( (string) Meta::option( 'twitter_site' ) );
			if ( '' !== $site ) {
				$tags[] = self::tag( 'name', 'twitter:site', $site );
			}
			if ( ! Meta::option( 'og_enabled' ) ) {
				// Without Open Graph, X needs its own title, description and image.
				if ( '' !== $data['og_title'] ) {
					$tags[] = self::tag( 'name', 'twitter:title', $data['og_title'] );
				}
				if ( '' !== $data['og_description'] ) {
					$tags[] = self::tag( 'name', 'twitter:description', $data['og_description'] );
				}
				if ( ! empty( $data['image'] ) ) {
					$tags[] = self::url_tag( 'name', 'twitter:image', $data['image']['url'] );
				}
			}
		}

		if ( $tags ) {
			echo implode( "\n", $tags ) . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every tag is escaped in tag()/url_tag().
		}
	}

	/** $attr is always the literal "name" or "property". */
	private static function tag( string $attr, string $name, string $content ): string {
		return '<meta ' . ( 'property' === $attr ? 'property' : 'name' ) . '="' . esc_attr( $name ) . '" content="' . esc_attr( $content ) . '" />';
	}

	private static function url_tag( string $attr, string $name, string $url ): string {
		return '<meta ' . ( 'property' === $attr ? 'property' : 'name' ) . '="' . esc_attr( $name ) . '" content="' . esc_url( $url ) . '" />';
	}

	/** Open Graph locale (ll_CC) of the current language. */
	private static function locale(): string {
		$locale = (string) get_locale();
		if ( preg_match( '/^([a-z]{2,3})_([A-Z]{2})/', $locale, $match ) ) {
			$locale = $match[1] . '_' . $match[2];
		}
		return (string) apply_filters( 'geode/meta/og_locale', $locale );
	}

	/** "@account" from "account", "@account" or a profile URL. */
	private static function twitter_handle( string $value ): string {
		$value = trim( $value );
		if ( '' === $value ) {
			return '';
		}
		$clean = preg_replace( '#^https?://(www\.)?(twitter|x)\.com/#i', '', $value );
		$value = trim( null === $clean ? $value : $clean, "/@ \t" );
		return '' !== $value ? '@' . $value : '';
	}
}
