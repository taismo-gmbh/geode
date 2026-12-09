<?php
/**
 * Content analysis like Yoast SEO Free: SEO checks around the focus keyword and readability checks.
 * Deliberately without a keyword density rule (GEODE does not reward repeating a keyword); instead it checks
 * where the keyword stands: SEO title, description, URL, H1, introduction, subheadings, image alt texts.
 *
 * Input: title, seo_title, description, slug, content (HTML), keyword, language ("de", "en", other),
 * cornerstone, post_id. Output: seo and readability results (score + checks) and stats.
 * Each check: id, status (good|ok|bad), text.
 *
 * @package Geode
 */

namespace Geode\Modules\Analysis;

defined( 'ABSPATH' ) || exit;

final class Analyzer {

	const POINTS = array(
		'good' => 9,
		'ok'   => 6,
		'bad'  => 3,
	);

	/** Transition words (lower case); multi-word entries are matched as phrases. */
	const TRANSITIONS = array(
		'en' => array( 'accordingly', 'additionally', 'afterwards', 'also', 'although', 'besides', 'because', 'but', 'consequently', 'conversely', 'finally', 'first', 'firstly', 'furthermore', 'hence', 'however', 'indeed', 'instead', 'likewise', 'meanwhile', 'moreover', 'nevertheless', 'next', 'nonetheless', 'otherwise', 'second', 'secondly', 'similarly', 'since', 'so', 'still', 'subsequently', 'then', 'therefore', 'thus', 'ultimately', 'whereas', 'while', 'yet', 'for example', 'for instance', 'in addition', 'in conclusion', 'in contrast', 'in fact', 'in other words', 'in short', 'as a result', 'after all', 'above all', 'to sum up', 'on the other hand', 'at the same time', 'in particular', 'especially', 'specifically' ),
		'de' => array( 'aber', 'allerdings', 'also', 'anschließend', 'außerdem', 'beispielsweise', 'bevor', 'dadurch', 'daher', 'damit', 'danach', 'dann', 'darum', 'dagegen', 'demnach', 'denn', 'deshalb', 'deswegen', 'dennoch', 'doch', 'ebenfalls', 'ebenso', 'einerseits', 'andererseits', 'endlich', 'erstens', 'zweitens', 'drittens', 'folglich', 'ferner', 'genauso', 'gleichzeitig', 'hingegen', 'infolgedessen', 'insbesondere', 'jedoch', 'kurzum', 'letztlich', 'nachdem', 'nämlich', 'schließlich', 'seitdem', 'sobald', 'sodass', 'somit', 'später', 'stattdessen', 'trotzdem', 'vorher', 'während', 'weil', 'weiterhin', 'zudem', 'zuerst', 'zuletzt', 'zum beispiel', 'zusammenfassend', 'im gegensatz dazu', 'mit anderen worten', 'das heißt', 'auf diese weise', 'aus diesem grund', 'darüber hinaus', 'im folgenden', 'zum schluss' ),
	);

	/**
	 * @param array $in See class doc.
	 * @return array{seo:array,readability:array,stats:array}
	 */
	public static function run( array $in ): array {
		$html     = (string) ( $in['content'] ?? '' );
		$lang     = substr( strtolower( (string) ( $in['language'] ?? 'en' ) ), 0, 2 );
		$doc      = self::parse( $html );
		$words    = self::word_count( $doc['text'] );
		$keyword  = self::normalize( (string) ( $in['keyword'] ?? '' ) );
		$sentences = self::sentences( $doc['blocks'] );
		$flesch   = self::flesch( $sentences, $lang );

		return array(
			'seo'         => self::score( self::seo_checks( $in, $doc, $words, $keyword ) ),
			'readability' => self::score( self::readability_checks( $doc, $sentences, $words, $flesch, $lang ) ),
			'stats'       => array(
				'words'   => $words,
				'minutes' => max( 1, (int) ceil( $words / 200 ) ),
				'flesch'  => null === $flesch ? null : (int) round( $flesch ),
			),
		);
	}

	/* ------------------------------------------------------------------
	 * SEO
	 * ------------------------------------------------------------------ */

	private static function seo_checks( array $in, array $doc, int $words, string $keyword ): array {
		$checks      = array();
		$cornerstone = ! empty( $in['cornerstone'] );
		$seo_title   = trim( (string) ( $in['seo_title'] ?? '' ) );
		$description = trim( (string) ( $in['description'] ?? '' ) );

		if ( '' === $keyword ) {
			$checks[] = self::check( 'keyword', 'bad', __( 'Focus keyword: none set. Enter the search term this page should be found for.', 'geode' ) );
		} else {
			$level    = self::match( $seo_title, $keyword );
			$checks[] = self::check( 'kw_title', array( 'bad', 'ok', 'good' )[ $level ], array(
				__( 'Focus keyword in the SEO title: missing.', 'geode' ),
				__( 'Focus keyword in the SEO title: all words appear, but not as a phrase.', 'geode' ),
				__( 'Focus keyword in the SEO title: yes.', 'geode' ),
			)[ $level ] );

			$level    = self::match( $description, $keyword );
			$checks[] = self::check( 'kw_description', array( 'bad', 'good', 'good' )[ $level ], 0 === $level ? __( 'Focus keyword in the meta description: missing.', 'geode' ) : __( 'Focus keyword in the meta description: yes.', 'geode' ) );

			$level    = self::slug_match( (string) ( $in['slug'] ?? '' ), $keyword );
			$checks[] = self::check( 'kw_slug', array( 'bad', 'ok', 'good' )[ $level ], array(
				__( 'Focus keyword in the URL: missing.', 'geode' ),
				__( 'Focus keyword in the URL: partly.', 'geode' ),
				__( 'Focus keyword in the URL: yes.', 'geode' ),
			)[ $level ] );

			$h1_level = self::match( (string) ( $in['title'] ?? '' ), $keyword );
			foreach ( $doc['h1'] as $h1 ) {
				$h1_level = max( $h1_level, self::match( $h1, $keyword ) );
			}
			$checks[] = self::check( 'kw_h1', 0 === $h1_level ? 'bad' : 'good', 0 === $h1_level ? __( 'Focus keyword in the H1 (title): missing.', 'geode' ) : __( 'Focus keyword in the H1 (title): yes.', 'geode' ) );

			$intro    = self::first_words( $doc['blocks'], 120 );
			$level    = self::match( $intro, $keyword );
			$checks[] = self::check( 'kw_intro', 0 === $level ? 'bad' : 'good', 0 === $level ? __( 'Focus keyword in the introduction: missing. Name the topic in the first paragraph.', 'geode' ) : __( 'Focus keyword in the introduction: yes.', 'geode' ) );

			if ( $doc['subheadings'] ) {
				$found = false;
				foreach ( $doc['subheadings'] as $heading ) {
					if ( self::match( $heading, $keyword ) > 0 ) {
						$found = true;
						break;
					}
				}
				$checks[] = self::check( 'kw_subheadings', $found ? 'good' : 'ok', $found ? __( 'Focus keyword in a subheading: yes.', 'geode' ) : __( 'Focus keyword in a subheading: not yet. One H2 or H3 with the topic helps.', 'geode' ) );
			}

			if ( $doc['images'] ) {
				$found = false;
				foreach ( $doc['images'] as $alt ) {
					if ( self::match( $alt, $keyword ) > 0 ) {
						$found = true;
						break;
					}
				}
				$checks[] = self::check( 'kw_alt', $found ? 'good' : 'ok', $found ? __( 'Focus keyword in an image alt text: yes.', 'geode' ) : __( 'Focus keyword in an image alt text: not yet.', 'geode' ) );
			}

			$used = self::keyword_used_elsewhere( (string) ( $in['keyword'] ?? '' ), (int) ( $in['post_id'] ?? 0 ) );
			if ( $used ) {
				/* translators: %s: title of the other page */
				$checks[] = self::check( 'kw_used', 'ok', sprintf( __( 'Focus keyword already used on "%s". Two pages for one search term compete with each other.', 'geode' ), $used ) );
			}
		}

		if ( ! $doc['images'] ) {
			$checks[] = self::check( 'images', 'ok', __( 'Images: none in the text. An image with a good alt text helps image search and AI systems.', 'geode' ) );
		} else {
			$missing = count( array_filter( $doc['images'], static function ( $alt ) {
				return '' === trim( $alt );
			} ) );
			/* translators: %d: number of images */
			$checks[] = self::check( 'alt_missing', $missing ? 'ok' : 'good', $missing ? sprintf( _n( 'Alt texts: %d image has none.', 'Alt texts: %d images have none.', $missing, 'geode' ), $missing ) : __( 'Alt texts: every image has one.', 'geode' ) );
		}

		$checks[] = self::check( 'internal_links', $doc['internal'] ? 'good' : 'bad', $doc['internal'] ? __( 'Internal links: yes.', 'geode' ) : __( 'Internal links: none. Link related pages of your site.', 'geode' ) );
		$checks[] = self::check( 'outbound_links', $doc['external'] ? 'good' : 'ok', $doc['external'] ? __( 'Outbound links: yes.', 'geode' ) : __( 'Outbound links: none. A link to a strong source supports your statements.', 'geode' ) );

		$minimum = $cornerstone ? 900 : 300;
		if ( $words >= $minimum ) {
			/* translators: %d: number of words */
			$checks[] = self::check( 'length', 'good', sprintf( __( 'Text length: %d words.', 'geode' ), $words ) );
		} else {
			/* translators: 1: number of words, 2: recommended minimum */
			$checks[] = self::check( 'length', $words >= (int) ( $minimum * 0.66 ) ? 'ok' : 'bad', sprintf( __( 'Text length: %1$d words, recommended at least %2$d.', 'geode' ), $words, $minimum ) );
		}

		$length = self::length( $seo_title );
		if ( 0 === $length ) {
			$checks[] = self::check( 'title_length', 'bad', __( 'SEO title: empty.', 'geode' ) );
		} else {
			/* translators: %d: number of characters */
			$checks[] = self::check( 'title_length', $length >= 30 && $length <= 60 ? 'good' : 'ok', sprintf( __( 'SEO title: %d characters (30 to 60 recommended).', 'geode' ), $length ) );
		}
		$length = self::length( $description );
		if ( 0 === $length ) {
			$checks[] = self::check( 'description_length', 'bad', __( 'Meta description: empty.', 'geode' ) );
		} else {
			/* translators: %d: number of characters */
			$checks[] = self::check( 'description_length', $length >= 120 && $length <= 156 ? 'good' : 'ok', sprintf( __( 'Meta description: %d characters (120 to 156 recommended).', 'geode' ), $length ) );
		}
		return $checks;
	}

	/* ------------------------------------------------------------------
	 * Readability
	 * ------------------------------------------------------------------ */

	private static function readability_checks( array $doc, array $sentences, int $words, ?float $flesch, string $lang ): array {
		$checks = array();
		$total  = count( $sentences );

		if ( $total > 0 ) {
			$long  = count( array_filter( $sentences, static function ( $s ) {
				return self::word_count( $s ) > 20;
			} ) );
			$share = (int) round( 100 * $long / $total );
			/* translators: %d: percentage */
			$checks[] = self::check( 'sentence_length', $share <= 25 ? 'good' : ( $share <= 30 ? 'ok' : 'bad' ), sprintf( __( 'Sentence length: %d %% of the sentences have more than 20 words (25 %% at most recommended).', 'geode' ), $share ) );
		}

		$long_paragraphs = count( array_filter( $doc['paragraphs'], static function ( $p ) {
			return self::word_count( $p ) > 150;
		} ) );
		/* translators: %d: number of paragraphs */
		$checks[] = self::check( 'paragraph_length', $long_paragraphs ? 'bad' : 'good', $long_paragraphs ? sprintf( _n( 'Paragraph length: %d paragraph has more than 150 words.', 'Paragraph length: %d paragraphs have more than 150 words.', $long_paragraphs, 'geode' ), $long_paragraphs ) : __( 'Paragraph length: fine.', 'geode' ) );

		if ( $words > 300 ) {
			$longest = 0;
			foreach ( $doc['sections'] as $section ) {
				$longest = max( $longest, self::word_count( $section ) );
			}
			if ( ! $doc['subheadings'] ) {
				$checks[] = self::check( 'subheadings', 'bad', __( 'Subheadings: none. Structure longer texts with H2 and H3.', 'geode' ) );
			} else {
				/* translators: %d: number of words */
				$checks[] = self::check( 'subheadings', $longest > 300 ? 'ok' : 'good', $longest > 300 ? sprintf( __( 'Subheadings: one section has %d words without a subheading.', 'geode' ), $longest ) : __( 'Subheadings: well distributed.', 'geode' ) );
			}
		}

		if ( null !== $flesch ) {
			$score = (int) round( $flesch );
			/* translators: %d: Flesch reading ease */
			$checks[] = self::check( 'flesch', $score >= 60 ? 'good' : ( $score >= 50 ? 'ok' : 'bad' ), sprintf( __( 'Flesch reading ease: %d (60 or more is easy to read).', 'geode' ), $score ) );
		}

		if ( $total > 0 && isset( self::TRANSITIONS[ $lang ] ) ) {
			$with  = count( array_filter( $sentences, static function ( $s ) use ( $lang ) {
				return self::has_transition( $s, $lang );
			} ) );
			$share = (int) round( 100 * $with / $total );
			/* translators: %d: percentage */
			$checks[] = self::check( 'transitions', $share >= 30 ? 'good' : ( $share >= 20 ? 'ok' : 'bad' ), sprintf( __( 'Transition words: in %d %% of the sentences (30 %% or more recommended).', 'geode' ), $share ) );

			$passive = count( array_filter( $sentences, static function ( $s ) use ( $lang ) {
				return self::is_passive( $s, $lang );
			} ) );
			$share   = (int) round( 100 * $passive / $total );
			/* translators: %d: percentage */
			$checks[] = self::check( 'passive', $share <= 10 ? 'good' : ( $share <= 15 ? 'ok' : 'bad' ), sprintf( __( 'Passive voice: in about %d %% of the sentences (10 %% at most recommended).', 'geode' ), $share ) );
		}

		if ( $total >= 3 ) {
			$run   = 1;
			$worst = 1;
			$prev  = '';
			foreach ( $sentences as $s ) {
				$first = self::first_word( $s );
				$run   = ( '' !== $first && $first === $prev ) ? $run + 1 : 1;
				$worst = max( $worst, $run );
				$prev  = $first;
			}
			$checks[] = self::check( 'consecutive', $worst >= 3 ? 'ok' : 'good', $worst >= 3 ? __( 'Sentence beginnings: three or more sentences in a row start with the same word.', 'geode' ) : __( 'Sentence beginnings: varied.', 'geode' ) );
		}
		return $checks;
	}

	/* ------------------------------------------------------------------
	 * Text helpers
	 * ------------------------------------------------------------------ */

	/**
	 * Structure of the HTML: plain text, text blocks (p, li, headings), paragraphs, headings, sections
	 * between headings, image alt texts, internal/external link counts.
	 */
	public static function parse( string $html ): array {
		$html = (string) preg_replace( '#<!--.*?-->#s', '', $html );
		$html = (string) preg_replace( '#<(script|style|noscript)\b.*?</\1>#is', '', $html );
		$html = strip_shortcodes( $html );
		$out  = array(
			'text'        => '',
			'blocks'      => array(),
			'paragraphs'  => array(),
			'h1'          => array(),
			'subheadings' => array(),
			'sections'    => array(),
			'images'      => array(),
			'internal'    => 0,
			'external'    => 0,
		);
		preg_match_all( '#<(p|li|h[1-6]|blockquote|td|summary|figcaption)\b[^>]*>(.*?)</\1>#is', $html, $matches, PREG_SET_ORDER );
		$section = '';
		foreach ( $matches as $m ) {
			$tag  = strtolower( $m[1] );
			$text = self::plain( $m[2] );
			if ( '' === $text ) {
				continue;
			}
			if ( 'h1' === $tag ) {
				$out['h1'][] = $text;
				continue;
			}
			if ( preg_match( '/^h[2-6]$/', $tag ) ) {
				$out['subheadings'][] = $text;
				$out['sections'][]    = $section;
				$section              = '';
				continue;
			}
			$out['blocks'][] = $text;
			$section        .= ' ' . $text;
			if ( 'p' === $tag ) {
				$out['paragraphs'][] = $text;
			}
		}
		$out['sections'][] = $section;
		if ( ! $out['blocks'] ) {
			$plain = self::plain( $html );
			if ( '' !== $plain ) {
				$out['blocks'][]     = $plain;
				$out['paragraphs'][] = $plain;
				$out['sections']     = array( $plain );
			}
		}
		$out['text'] = implode( ' ', $out['blocks'] );

		preg_match_all( '#<img\b[^>]*>#i', $html, $images );
		foreach ( $images[0] as $img ) {
			$out['images'][] = preg_match( '#\balt\s*=\s*(["\'])(.*?)\1#is', $img, $alt ) ? html_entity_decode( $alt[2], ENT_QUOTES, 'UTF-8' ) : '';
		}

		$home = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		preg_match_all( '#<a\b[^>]*\bhref\s*=\s*(["\'])(.*?)\1#is', $html, $links );
		foreach ( $links[2] as $href ) {
			$href = trim( html_entity_decode( $href, ENT_QUOTES, 'UTF-8' ) );
			if ( '' === $href || '#' === $href[0] || preg_match( '#^(mailto|tel|javascript):#i', $href ) ) {
				continue;
			}
			$host = (string) wp_parse_url( $href, PHP_URL_HOST );
			if ( '' === $host || 0 === strcasecmp( $host, $home ) ) {
				++$out['internal'];
			} else {
				++$out['external'];
			}
		}
		return $out;
	}

	private static function plain( string $html ): string {
		$text = html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' );
		return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	}

	public static function lower( string $text ): string {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
	}

	private static function length( string $text ): int {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $text, 'UTF-8' ) : strlen( $text );
	}

	/** Lower case, typographic characters unified, punctuation removed. */
	public static function normalize( string $text ): string {
		$text = self::lower( html_entity_decode( $text, ENT_QUOTES, 'UTF-8' ) );
		$text = str_replace( array( "\u{2019}", "\u{2018}", "\u{00AD}" ), array( "'", "'", '' ), $text );
		$text = (string) preg_replace( '/[^\p{L}\p{N}\s\'-]+/u', ' ', $text );
		return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	}

	private static function words( string $text ): array {
		$parts = preg_split( '/[^\p{L}\p{N}]+/u', self::lower( $text ), -1, PREG_SPLIT_NO_EMPTY );
		return is_array( $parts ) ? $parts : array();
	}

	public static function word_count( string $text ): int {
		return count( self::words( $text ) );
	}

	/**
	 * 2 = the keyword as a phrase, 1 = all its words (also with endings, e.g. plural), 0 = not found.
	 */
	public static function match( string $text, string $keyword ): int {
		$text = self::normalize( $text );
		if ( '' === $text || '' === $keyword ) {
			return 0;
		}
		if ( false !== strpos( ' ' . $text . ' ', ' ' . $keyword . ' ' ) || false !== strpos( $text, $keyword ) ) {
			return 2;
		}
		$have = self::words( $text );
		foreach ( self::words( $keyword ) as $word ) {
			if ( self::length( $word ) < 2 ) {
				continue;
			}
			$hit = false;
			foreach ( $have as $candidate ) {
				if ( 0 === strpos( $candidate, $word ) ) {
					$hit = true;
					break;
				}
			}
			if ( ! $hit ) {
				return 0;
			}
		}
		return 1;
	}

	/** 2 = all keyword words in the slug, 1 = some, 0 = none (words transliterated like slugs). */
	private static function slug_match( string $slug, string $keyword ): int {
		$parts = array_filter( explode( '-', strtolower( urldecode( $slug ) ) ) );
		if ( ! $parts ) {
			return 0;
		}
		$found = 0;
		$need  = 0;
		foreach ( self::words( $keyword ) as $word ) {
			if ( self::length( $word ) < 2 ) {
				continue;
			}
			++$need;
			$variants = array_unique( array( sanitize_title( $word ), strtr( $word, array( 'ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss' ) ), remove_accents( $word ) ) );
			foreach ( $parts as $part ) {
				foreach ( $variants as $variant ) {
					if ( '' !== $variant && 0 === strpos( $part, $variant ) ) {
						++$found;
						continue 3;
					}
				}
			}
		}
		if ( 0 === $need || 0 === $found ) {
			return 0;
		}
		return $found === $need ? 2 : 1;
	}

	private static function first_words( array $blocks, int $limit ): string {
		$out = array();
		foreach ( $blocks as $block ) {
			foreach ( preg_split( '/\s+/u', $block ) as $word ) {
				$out[] = $word;
				if ( count( $out ) >= $limit ) {
					break 2;
				}
			}
			// The first paragraph counts as introduction, even if it is short.
			if ( count( $out ) >= 40 ) {
				break;
			}
		}
		return implode( ' ', $out );
	}

	/** Sentences of all text blocks. */
	public static function sentences( array $blocks ): array {
		$out = array();
		foreach ( $blocks as $block ) {
			$parts = preg_split( '/(?<=[.!?])\s+(?=[\p{Lu}\p{N}"„“«])/u', $block );
			foreach ( is_array( $parts ) ? $parts : array() as $part ) {
				$part = trim( $part );
				if ( self::word_count( $part ) > 0 ) {
					$out[] = $part;
				}
			}
		}
		return $out;
	}

	private static function first_word( string $sentence ): string {
		$words = self::words( $sentence );
		return $words ? $words[0] : '';
	}

	/** Flesch reading ease (English) or Amstad's adaptation (German); null for other languages or no text. */
	public static function flesch( array $sentences, string $lang ): ?float {
		if ( ! in_array( $lang, array( 'en', 'de' ), true ) || ! $sentences ) {
			return null;
		}
		$words     = 0;
		$syllables = 0;
		foreach ( $sentences as $sentence ) {
			foreach ( self::words( $sentence ) as $word ) {
				++$words;
				$syllables += self::syllables( $word, $lang );
			}
		}
		if ( 0 === $words ) {
			return null;
		}
		$asl = $words / count( $sentences );
		$asw = $syllables / $words;
		$raw = 'de' === $lang ? 180 - $asl - 58.5 * $asw : 206.835 - 1.015 * $asl - 84.6 * $asw;
		return max( 0.0, min( 100.0, $raw ) );
	}

	private static function syllables( string $word, string $lang ): int {
		$vowels = 'de' === $lang ? 'aeiouyäöü' : 'aeiouy';
		$count  = preg_match_all( '/[' . $vowels . ']+/u', $word );
		if ( 'en' === $lang && $count > 1 && preg_match( '/[^aeiouy]e$/', $word ) ) {
			--$count;
		}
		return max( 1, (int) $count );
	}

	private static function has_transition( string $sentence, string $lang ): bool {
		$text = ' ' . self::normalize( $sentence ) . ' ';
		foreach ( self::TRANSITIONS[ $lang ] as $word ) {
			if ( false !== strpos( $text, ' ' . $word . ' ' ) ) {
				return true;
			}
		}
		return false;
	}

	/** Rough passive detection: auxiliary plus past participle in the same sentence. */
	private static function is_passive( string $sentence, string $lang ): bool {
		$text = self::normalize( $sentence );
		if ( 'de' === $lang ) {
			return (bool) preg_match( '/\b(wird|werden|wurde|wurden|worden|wirst|werdet)\b/u', $text )
				&& (bool) preg_match( '/\b(ge\p{L}{2,}(t|en)|\p{L}{3,}iert|(be|er|ver|zer|ent|emp)\p{L}{2,}t)\b/u', $text );
		}
		return (bool) preg_match( '/\b(am|is|are|was|were|be|been|being)\s+(\w+\s+)?(\w{3,}ed|known|done|made|given|taken|seen|written|found|built|shown|held|told|kept|brought|sent|paid|chosen|driven|spoken|stolen|begun|won|born)\b/u', $text );
	}

	/**
	 * Title of another post with the same focus keyword, or ''. Only posts the current user may edit are reported,
	 * so the analysis never reveals the title of a private or unpublished post of someone else.
	 */
	private static function keyword_used_elsewhere( string $keyword, int $post_id ): string {
		$keyword = trim( $keyword );
		if ( '' === $keyword ) {
			return '';
		}
		$ids = get_posts(
			array(
				'post_type'      => 'any',
				'post_status'    => array( 'publish', 'future', 'draft', 'pending', 'private' ),
				'posts_per_page' => 5,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_key'       => '_geode_focus_keyword', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- admin only, five rows.
				'meta_value'     => $keyword, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- admin only, five rows.
			)
		);
		foreach ( $ids as $id ) {
			$id = (int) $id;
			if ( $id !== $post_id && current_user_can( 'edit_post', $id ) ) {
				return get_the_title( $id );
			}
		}
		return '';
	}

	/* ------------------------------------------------------------------
	 * Result
	 * ------------------------------------------------------------------ */

	private static function check( string $id, string $status, string $text ): array {
		return array(
			'id'     => $id,
			'status' => $status,
			'text'   => $text,
		);
	}

	/** Overall score from the checks (average of points) and checks sorted: problems first. */
	private static function score( array $checks ): array {
		if ( ! $checks ) {
			return array(
				'score'  => '',
				'checks' => array(),
			);
		}
		$sum = 0;
		foreach ( $checks as $check ) {
			$sum += self::POINTS[ $check['status'] ];
		}
		$avg   = $sum / count( $checks );
		$order = array_flip( array( 'bad', 'ok', 'good' ) );
		usort(
			$checks,
			static function ( $a, $b ) use ( $order ) {
				return $order[ $a['status'] ] <=> $order[ $b['status'] ];
			}
		);
		return array(
			'score'  => $avg >= 7 ? 'good' : ( $avg >= 5 ? 'ok' : 'bad' ),
			'checks' => $checks,
		);
	}
}
