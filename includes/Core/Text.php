<?php
/**
 * Shared text helpers.
 *
 * @package Geode
 */

namespace Geode\Core;

defined( 'ABSPATH' ) || exit;

final class Text {

	/**
	 * Plain text from HTML: tags removed, entities decoded, white space collapsed. Block boundaries separate
	 * sentences: a heading or list item without closing punctuation gets a full stop, so
	 * "<h2>Why it matters</h2><ul><li>AI answers</li></ul>" becomes "Why it matters. AI answers", not one run-on line.
	 * Line breaks inside a block separate with a comma: "Jane Doe<br>Main Street 1<br>Springfield" becomes
	 * "Jane Doe, Main Street 1, Springfield".
	 */
	public static function plain( $html ): string {
		if ( ! is_scalar( $html ) ) {
			return '';
		}
		$html = (string) $html;
		$text = preg_replace( '#<br\b[^>]*>#i', "\x1F", $html );
		$text = preg_replace( '#<hr\b[^>]*>#i', ' ', null === $text ? $html : $text );
		$text = preg_replace( '#</(p|div|h[1-6]|li|dt|dd|td|th|tr|blockquote|section|article|figcaption|pre)>#i', "\x1E", null === $text ? $html : $text );
		$text = wp_strip_all_tags( null === $text ? $html : $text );
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		$parts = array();
		foreach ( explode( "\x1E", $text ) as $part ) {
			$part = self::join_lines( explode( "\x1F", $part ) );
			if ( '' !== $part ) {
				$parts[] = $part;
			}
		}
		$last = count( $parts ) - 1;
		foreach ( $parts as $i => $part ) {
			if ( $i < $last && ! preg_match( '/[.!?:;…]["\'»«“”)\]]*$/u', $part ) ) {
				$parts[ $i ] = $part . '.';
			}
		}
		return implode( ' ', $parts );
	}

	/** Lines of one block, joined with a comma unless a line already ends with punctuation. */
	private static function join_lines( array $lines ): string {
		$out = '';
		foreach ( $lines as $line ) {
			$line = trim( (string) preg_replace( '/\s+/u', ' ', $line ) );
			if ( '' === $line ) {
				continue;
			}
			if ( '' !== $out ) {
				$out .= preg_match( '/[.!?:;,…]["\'»«“”)\]]*$/u', $out ) ? ' ' : ', ';
			}
			$out .= $line;
		}
		return $out;
	}
}
