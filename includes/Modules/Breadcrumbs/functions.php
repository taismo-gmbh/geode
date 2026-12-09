<?php
/**
 * Template tags for the breadcrumbs module (global namespace, loaded only when the module is active).
 *
 * @package Geode
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'geode_breadcrumb' ) ) {
	/**
	 * Print or return the breadcrumb of the current page.
	 *
	 * @param string $before  HTML before the breadcrumb (from the theme).
	 * @param string $after   HTML after the breadcrumb (from the theme).
	 * @param bool   $display Print (true) or only return (false).
	 * @return string
	 */
	function geode_breadcrumb( $before = '', $after = '', $display = true ) {
		$html = \Geode\Modules\Breadcrumbs\Breadcrumbs::render( (string) $before, (string) $after );
		if ( $display ) {
			echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in Breadcrumbs::markup(); $before/$after are theme HTML, as with Yoast.
		}
		return $html;
	}
}

/*
 * Compatibility for themes written for Yoast SEO: only when Yoast is not loaded at all. Yoast defines
 * yoast_breadcrumb() itself on plugins_loaded (priority 14), guarded by function_exists().
 */
if ( ! defined( 'WPSEO_VERSION' ) && ! function_exists( 'yoast_breadcrumb' ) ) {
	/**
	 * Same signature as Yoast's template tag.
	 *
	 * @param string $before  HTML before.
	 * @param string $after   HTML after.
	 * @param bool   $display Print or return.
	 * @return string
	 */
	function yoast_breadcrumb( $before = '', $after = '', $display = true ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- compatibility with themes built for Yoast SEO, defined only when Yoast is not loaded.
		if ( ! \Geode\Modules\Breadcrumbs\Breadcrumbs::theme_output() ) {
			return '';
		}
		return geode_breadcrumb( $before, $after, $display );
	}
}
