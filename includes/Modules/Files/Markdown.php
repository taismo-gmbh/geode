<?php
/**
 * Experimental Markdown versions: ?format=markdown on an indexable single page returns its rendered
 * content as text/markdown, announced with <link rel="alternate" type="text/markdown"> in the head.
 *
 * The converter is deliberately small: headings, paragraphs, lists, links, bold/italic, images with
 * alt text, quotes, code, simple tables. Scripts, styles, forms and embeds are dropped.
 * The response carries noindex and a canonical Link header pointing to the HTML page.
 *
 * @package Geode
 */

namespace Geode\Modules\Files;

use Geode\Modules\Sitemaps\Cache;
use Geode\Modules\Sitemaps\Indexability;

defined( 'ABSPATH' ) || exit;

final class Markdown {

	const SKIP  = array( 'script', 'style', 'noscript', 'template', 'svg', 'math', 'iframe', 'form', 'button', 'input', 'select', 'textarea', 'label', 'canvas', 'object', 'embed', 'video', 'audio', 'map', 'head' );
	const BLOCK = array( 'div', 'section', 'article', 'main', 'header', 'footer', 'aside', 'nav', 'figure', 'figcaption', 'details', 'summary', 'dl', 'dt', 'dd', 'address', 'center', 'li' );

	/** @var string Base URL for relative links of the page being converted. */
	private static $base = '';

	public static function url( \WP_Post $post ): string {
		return add_query_arg( 'format', 'markdown', (string) get_permalink( $post ) );
	}

	public static function requested(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public read-only view.
		return isset( $_GET['format'] ) && 'markdown' === sanitize_key( wp_unslash( $_GET['format'] ) );
	}

	/** template_redirect: answer ?format=markdown on indexable single pages, leave everything else alone. */
	public static function serve(): void {
		if ( ! self::requested() || ! is_singular() ) {
			return;
		}
		$post = get_queried_object();
		if ( ! $post instanceof \WP_Post || ! Indexability::post_is_indexable( $post ) ) {
			return;
		}
		$markdown = self::for_post( $post );
		if ( ! headers_sent() ) {
			status_header( 200 );
			header( 'Content-Type: text/markdown; charset=utf-8' );
			header( 'X-Content-Type-Options: nosniff' );
			header( 'X-Robots-Tag: noindex, follow' );
			header( 'Link: <' . esc_url_raw( (string) get_permalink( $post ) ) . '>; rel="canonical"' );
		}
		echo $markdown; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plain text response, not HTML.
		exit;
	}

	public static function for_post( \WP_Post $post ): string {
		$key    = 'md_' . $post->ID . '_' . $post->post_modified_gmt;
		$cached = Cache::get( Llms::GROUP, $key );
		if ( is_string( $cached ) && '' !== $cached ) {
			return $cached;
		}

		self::$base = (string) get_permalink( $post );
		$GLOBALS['post'] = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- needed for the_content.
		setup_postdata( $post );
		$html = (string) apply_filters( 'the_content', get_the_content( null, false, $post ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- core hook.
		wp_reset_postdata();

		$markdown = '# ' . Indexability::plain( get_the_title( $post ) ) . "\n\n" . self::convert( $html );
		/**
		 * Markdown version of a post.
		 *
		 * @param string   $markdown
		 * @param \WP_Post $post
		 */
		$markdown = rtrim( (string) apply_filters( 'geode/files/markdown', $markdown, $post ) ) . "\n";
		// Only the anonymous view is cached: logged-in users may see member-only or personal content.
		if ( ! is_user_logged_in() ) {
			Cache::set( Llms::GROUP, $key, $markdown, 12 * HOUR_IN_SECONDS );
		}
		return $markdown;
	}

	public static function convert( string $html ): string {
		$html = trim( $html );
		if ( '' === $html ) {
			return '';
		}
		if ( ! class_exists( '\DOMDocument' ) ) {
			return trim( Indexability::plain( $html ) ) . "\n";
		}

		$doc      = new \DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$doc->loadHTML( '<?xml encoding="utf-8" ?><html><body><div id="geode-md-root">' . $html . '</div></body></html>' );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		$xpath = new \DOMXPath( $doc );
		$nodes = $xpath->query( '//div[@id="geode-md-root"]' );
		$root  = $nodes ? $nodes->item( 0 ) : null;
		if ( ! $root ) {
			return '';
		}

		$markdown = self::children( $root, 0 );
		$markdown = (string) preg_replace( "/[ \t]+\n/", "\n", $markdown );
		$markdown = (string) preg_replace( "/\n (?=\S)/", "\n", $markdown );
		$markdown = (string) preg_replace( "/\n{3,}/", "\n\n", $markdown );
		return trim( $markdown ) . "\n";
	}

	private static function children( \DOMNode $node, int $depth ): string {
		$out = '';
		foreach ( $node->childNodes as $child ) {
			$out .= self::node( $child, $depth );
		}
		return $out;
	}

	private static function node( \DOMNode $node, int $depth ): string {
		if ( XML_TEXT_NODE === $node->nodeType || XML_CDATA_SECTION_NODE === $node->nodeType ) {
			return self::escape( (string) preg_replace( '/\s+/u', ' ', (string) $node->textContent ) );
		}
		if ( ! $node instanceof \DOMElement ) {
			return '';
		}
		$tag = strtolower( $node->nodeName );
		if ( in_array( $tag, self::SKIP, true ) ) {
			return '';
		}

		switch ( $tag ) {
			case 'h1':
			case 'h2':
			case 'h3':
			case 'h4':
			case 'h5':
			case 'h6':
				$text = self::inline( $node, $depth );
				return '' === $text ? '' : "\n\n" . str_repeat( '#', (int) substr( $tag, 1 ) ) . ' ' . $text . "\n\n";
			case 'p':
				$text = trim( self::children( $node, $depth ) );
				return '' === $text ? '' : "\n\n" . $text . "\n\n";
			case 'br':
				return "\n";
			case 'hr':
				return "\n\n---\n\n";
			case 'strong':
			case 'b':
				return self::wrap( '**', self::children( $node, $depth ) );
			case 'em':
			case 'i':
				return self::wrap( '_', self::children( $node, $depth ) );
			case 'del':
			case 's':
				return self::wrap( '~~', self::children( $node, $depth ) );
			case 'code':
				$code = str_replace( '`', "'", (string) $node->textContent );
				return '' === trim( $code ) ? '' : '`' . $code . '`';
			case 'pre':
				$code  = rtrim( (string) $node->textContent );
				$fence = false !== strpos( $code, '```' ) ? '~~~' : '```';
				return '' === trim( $code ) ? '' : "\n\n" . $fence . "\n" . $code . "\n" . $fence . "\n\n";
			case 'a':
				return self::link( $node, $depth );
			case 'img':
				return self::image( $node );
			case 'ul':
			case 'ol':
				return self::listing( $node, $depth );
			case 'blockquote':
				$inner = trim( self::children( $node, $depth ) );
				if ( '' === $inner ) {
					return '';
				}
				$lines = array();
				foreach ( explode( "\n", $inner ) as $line ) {
					$lines[] = '' === trim( $line ) ? '>' : '> ' . $line;
				}
				return "\n\n" . implode( "\n", $lines ) . "\n\n";
			case 'table':
				return self::table( $node, $depth );
			default:
				if ( in_array( $tag, self::BLOCK, true ) ) {
					$inner = trim( self::children( $node, $depth ) );
					return '' === $inner ? '' : "\n\n" . $inner . "\n\n";
				}
				return self::children( $node, $depth );
		}
	}

	/** Children on one line. */
	private static function inline( \DOMNode $node, int $depth ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', self::children( $node, $depth ) ) );
	}

	private static function wrap( string $marker, string $text ): string {
		$trimmed = trim( $text );
		if ( '' === $trimmed ) {
			return $text;
		}
		$lead  = $text !== ltrim( $text ) ? ' ' : '';
		$trail = $text !== rtrim( $text ) ? ' ' : '';
		return $lead . $marker . $trimmed . $marker . $trail;
	}

	private static function link( \DOMElement $link, int $depth ): string {
		$text = self::inline( $link, $depth );
		$href = trim( $link->getAttribute( 'href' ) );
		if ( '' === $text ) {
			return '';
		}
		if ( '' === $href || '#' === $href[0] || preg_match( '/^(javascript|data|vbscript):/i', $href ) ) {
			return $text;
		}
		return '[' . $text . '](' . self::url_part( self::absolute( $href ) ) . ')';
	}

	private static function image( \DOMElement $img ): string {
		$src = trim( $img->getAttribute( 'src' ) );
		foreach ( array( 'data-src', 'data-lazy-src', 'data-original' ) as $attribute ) {
			if ( ( '' === $src || 0 === strpos( $src, 'data:' ) ) && $img->hasAttribute( $attribute ) ) {
				$src = trim( $img->getAttribute( $attribute ) );
			}
		}
		if ( '' === $src || 0 === strpos( $src, 'data:' ) ) {
			return '';
		}
		$alt = self::escape( trim( (string) preg_replace( '/\s+/u', ' ', $img->getAttribute( 'alt' ) ) ) );
		return '![' . $alt . '](' . self::url_part( self::absolute( $src ) ) . ')';
	}

	private static function listing( \DOMElement $list, int $depth ): string {
		$ordered = 'ol' === strtolower( $list->nodeName );
		$number  = $ordered && $list->hasAttribute( 'start' ) ? (int) $list->getAttribute( 'start' ) : 1;
		$out     = '';
		foreach ( $list->childNodes as $item ) {
			if ( ! $item instanceof \DOMElement || 'li' !== strtolower( $item->nodeName ) ) {
				continue;
			}
			$marker = $ordered ? $number . '. ' : '- ';
			++$number;
			$content = trim( self::children( $item, $depth + 1 ) );
			$content = (string) preg_replace( "/\n{2,}/", "\n", $content );
			if ( '' === $content ) {
				continue;
			}
			$lines = explode( "\n", $content );
			$out  .= $marker . ltrim( (string) array_shift( $lines ) ) . "\n";
			$pad   = str_repeat( ' ', strlen( $marker ) );
			foreach ( $lines as $line ) {
				$out .= ( '' === trim( $line ) ? '' : $pad . $line ) . "\n";
			}
		}
		if ( '' === $out ) {
			return '';
		}
		// Nested lists start on a new line inside the parent item; top-level lists are blocks.
		return $depth > 0 ? "\n" . $out : "\n\n" . $out . "\n";
	}

	private static function table( \DOMElement $table, int $depth ): string {
		$rows = array();
		foreach ( $table->getElementsByTagName( 'tr' ) as $row ) {
			$cells = array();
			foreach ( $row->childNodes as $cell ) {
				if ( ! $cell instanceof \DOMElement ) {
					continue;
				}
				$name = strtolower( $cell->nodeName );
				if ( 'td' === $name || 'th' === $name ) {
					$cells[] = str_replace( '|', '\\|', self::inline( $cell, $depth ) );
				}
			}
			if ( $cells ) {
				$rows[] = $cells;
			}
		}
		if ( ! $rows ) {
			return '';
		}
		$columns = max( array_map( 'count', $rows ) );
		$out     = '';
		foreach ( $rows as $index => $cells ) {
			$out .= '| ' . implode( ' | ', array_pad( $cells, $columns, '' ) ) . " |\n";
			if ( 0 === $index ) {
				$out .= '|' . str_repeat( ' --- |', $columns ) . "\n";
			}
		}
		return "\n\n" . $out . "\n";
	}

	private static function escape( string $text ): string {
		return addcslashes( $text, '\\`*_[]' );
	}

	private static function absolute( string $url ): string {
		if ( 0 === strpos( $url, '//' ) ) {
			return ( is_ssl() ? 'https:' : 'http:' ) . $url;
		}
		if ( preg_match( '/^[a-z][a-z0-9+.\-]*:/i', $url ) ) {
			return $url;
		}
		$base = '' !== self::$base ? self::$base : home_url( '/' );
		return \WP_Http::make_absolute_url( $url, $base );
	}

	private static function url_part( string $url ): string {
		return str_replace( array( ' ', '(', ')' ), array( '%20', '%28', '%29' ), $url );
	}
}
