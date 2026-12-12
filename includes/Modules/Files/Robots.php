<?php
/**
 * robots.txt through the core filter "robots_txt". WordPress only runs that filter when no
 * physical robots.txt exists in the web root (Files::notices() reports that case).
 *
 * Standard mode: WordPress default plus other plugins' lines, own additions.
 * Custom mode:   the own text is the file (what the admin page edits, like Yoast's file editor).
 * Both modes:    one group for the AI crawlers switched to "block" (switches on the admin page, abilities; since 1.4.0
 *                also in custom mode, crawlers the text already blocks completely are left out), the Sitemap line if
 *                missing, the credit comment.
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

		// The switches (files.bot_*) apply in both modes; a crawler the text already blocks completely is not repeated.
		$blocked = self::blocked_agents( self::split_ai_groups( $body )['slugs'] );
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

	/**
	 * @param string[] $skip Crawler slugs to leave out (already blocked by the text).
	 * @return string[] User agents switched to "block".
	 */
	public static function blocked_agents( array $skip = array() ): array {
		$out = array();
		foreach ( Files::ai_bots() as $slug => $bot ) {
			if ( 'block' === Settings::get( Files::ID, 'bot_' . $slug, 'allow' ) && ! in_array( $slug, $skip, true ) ) {
				$out[] = $bot['agent'];
			}
		}
		return $out;
	}

	/**
	 * Splits the groups off a robots.txt text that only block known AI crawlers completely: one or more "User-agent:"
	 * lines with AI crawlers of Files::ai_bots(), then exactly "Disallow: /", then an empty line, the next group or the
	 * end. The admin page shows these crawlers as switches (files.bot_*) and the rest as text, so one rule is never kept
	 * in two places. Groups with other agents or other rules stay in the text.
	 *
	 * @return array{text:string,slugs:string[]} Text without these groups, slugs of the crawlers they blocked.
	 */
	public static function split_ai_groups( string $text ): array {
		$known = array();
		foreach ( Files::ai_bots() as $slug => $bot ) {
			$known[ strtolower( $bot['agent'] ) ] = $slug;
		}
		$lines = explode( "\n", self::normalize( $text ) );
		$count = count( $lines );
		$keep  = array();
		$slugs = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$agents = array();
			$j      = $i;
			while ( $j < $count && preg_match( '/^\s*user-agent\s*:\s*(\S+)\s*$/i', $lines[ $j ], $m ) ) {
				$agents[] = strtolower( $m[1] );
				++$j;
			}
			if ( ! $agents ) {
				$keep[] = $lines[ $i ];
				continue;
			}
			$pure = $j < $count && preg_match( '/^\s*disallow\s*:\s*\/\s*$/i', $lines[ $j ] )
				&& ( $j + 1 >= $count || '' === trim( $lines[ $j + 1 ] ) || preg_match( '/^\s*user-agent\s*:/i', $lines[ $j + 1 ] ) )
				&& ! array_diff( $agents, array_keys( $known ) );
			if ( $pure ) {
				foreach ( $agents as $agent ) {
					$slugs[] = $known[ $agent ];
				}
				$i = $j;
				continue;
			}
			for ( $k = $i; $k < $j; $k++ ) {
				$keep[] = $lines[ $k ];
			}
			$i = $j - 1;
		}
		$out = trim( (string) preg_replace( "/\n{3,}/", "\n\n", implode( "\n", $keep ) ) );
		return array(
			'text'  => '' === $out ? '' : $out . "\n",
			'slugs' => array_values( array_unique( $slugs ) ),
		);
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
