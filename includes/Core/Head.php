<?php
/**
 * One block in <head> for everything GEODE outputs. Modules echo their tags on the
 * "geode/head" action; core wraps them with the credit comment and the generator tag.
 *
 * @package Geode
 */

namespace Geode\Core;

defined( 'ABSPATH' ) || exit;

final class Head {

	public static function init(): void {
		add_action( 'wp_head', array( __CLASS__, 'output' ), 1 );
	}

	/**
	 * Credit comment and generator tag in the page source, robots.txt, llms.txt and sitemaps. Always on, as with
	 * Yoast SEO, Rank Math and AIOSEO: source comments are no visible credit. Developers switch it off with
	 * add_filter( 'geode/credit', '__return_false' ).
	 */
	public static function credit(): bool {
		return (bool) apply_filters( 'geode/credit', true );
	}

	public static function output(): void {
		if ( is_admin() || is_feed() ) {
			return;
		}
		$credit = self::credit();

		if ( $credit ) {
			// Fixed text inside an HTML comment: "&" stays readable, only the version is escaped.
			echo "\n<!-- GEODE SEO & GEO by taismo v" . esc_html( GEODE_VERSION ) . " - " . esc_url( \Geode\Modules\Sitemaps\Site::credit_url() ) . " -->\n";
			echo '<meta name="generator" content="' . esc_attr( 'GEODE ' . GEODE_VERSION ) . '" />' . "\n";
		}

		/**
		 * Modules print their head tags here. Everything must be escaped by the module.
		 */
		do_action( 'geode/head' );

		if ( $credit ) {
			echo "<!-- / GEODE -->\n\n";
		}
	}
}
