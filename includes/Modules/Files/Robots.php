<?php
/**
 * robots.txt through the core filter "robots_txt". WordPress only runs that filter when no
 * physical robots.txt exists in the web root (Files::notices() reports that case).
 *
 * Standard mode: WordPress default plus other plugins' lines, own additions, one group for the AI crawlers
 *                switched to "block" (abilities).
 * Custom mode:   the own text is the file (what the admin page edits, like Yoast's file editor).
 * Both modes:    the Sitemap line if missing, the credit comment.
 *
 * @package Geode
 */

namespace Geode\Modules\Files;

use Geode\Core\Plugin;
use Geode\Core\Settings;
use Geode\Modules\Sitemaps\Site;
use Geode\Modules\Sitemaps\Sitemaps;

defined( 'ABSPATH' ) || exit;

final class Robots {

	/** Callback of the robots_txt filter. */
	public static function build( string $output, bool $public ): string {
		$mode = (string) Settings::get( Files::ID, 'robots_mode', 'default' );
		$body = self::normalize( $output );

		$custom = 'custom' === $mode ? self::normalize( (string) Settings::get( Files::ID, 'robots_custom', '' ) ) : '';
		if ( '' !== trim( $custom ) ) {
			$body = $custom;
		} else {
			$extra = trim( self::normalize( (string) Settings::get( Files::ID, 'robots_extra', '' ) ) );
			if ( '' !== $extra ) {
				$body = self::join( $body, $extra );
			}
		}

		// In custom mode the text already says which crawlers are blocked.
		$blocked = '' === trim( $custom ) ? self::blocked_agents() : array();
		if ( $blocked ) {
			$group = '';
			foreach ( $blocked as $agent ) {
				$group .= 'User-agent: ' . $agent . "\n";
			}
			$group .= "Disallow: /\n";
			$body   = self::join( $body, $group );
		}

		if ( $public && Plugin::instance()->is_active( 'sitemaps' ) ) {
			$line = 'Sitemap: ' . Sitemaps::index_url();
			if ( false === stripos( $body, $line ) ) {
				$body = self::join( $body, $line );
			}
		}

		$body = trim( $body ) . "\n";
		if ( Site::credit() ) {
			$body = '# ' . Site::CREDIT_NAME . ' - ' . Site::credit_url() . "\n\n" . $body;
		}
		return $body;
	}

	/** The robots.txt exactly as WordPress would serve it now (same base text as do_robots()). */
	public static function current(): string {
		$public = (bool) get_option( 'blog_public' );
		$output = "User-agent: *\n";
		$output .= 'Disallow: ' . wp_parse_url( admin_url(), PHP_URL_PATH ) . "\n";
		$output .= 'Allow: ' . wp_parse_url( admin_url( 'admin-ajax.php' ), PHP_URL_PATH ) . "\n";
		return (string) apply_filters( 'robots_txt', $output, $public ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- core hook.
	}

	/**
	 * Text for the editor on the admin page: the own text if there is one, else the real file on the server,
	 * else what WordPress serves now. Without GEODE's credit comment, which is added automatically.
	 */
	public static function editable(): string {
		$custom = (string) Settings::get( Files::ID, 'robots_custom', '' );
		if ( 'custom' === Settings::get( Files::ID, 'robots_mode', 'default' ) && '' !== trim( $custom ) ) {
			return self::normalize( $custom );
		}
		$file = Site::home_path() . 'robots.txt';
		$text = is_readable( $file ) ? (string) file_get_contents( $file ) : self::current(); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
		$text = (string) preg_replace( '/^# ' . preg_quote( Site::CREDIT_NAME, '/' ) . '[^\n]*\n+/u', '', self::normalize( $text ) );
		return trim( $text ) . "\n";
	}

	/** @return string[] User agents switched to "block". */
	public static function blocked_agents(): array {
		$out = array();
		foreach ( Files::ai_bots() as $slug => $bot ) {
			if ( 'block' === Settings::get( Files::ID, 'bot_' . $slug, 'allow' ) ) {
				$out[] = $bot['agent'];
			}
		}
		return $out;
	}

	private static function join( string $first, string $second ): string {
		$first  = rtrim( $first );
		$second = trim( $second );
		if ( '' === $first ) {
			return $second . "\n";
		}
		return $first . "\n\n" . $second . "\n";
	}

	private static function normalize( string $text ): string {
		return str_replace( array( "\r\n", "\r" ), "\n", $text );
	}
}
