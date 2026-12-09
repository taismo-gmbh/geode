<?php
/**
 * FAQ and how-to content: structured data from Yoast's FAQ and how-to blocks (so nothing is lost when
 * switching) and from GEODE's own blocks "geode/faq" (core Details blocks: summary = question) and
 * "geode/howto" (intro paragraph + ordered list = steps). Both own blocks save plain HTML, so the content
 * stays visible without GEODE.
 *
 * Output: the WebPage gets the type FAQPage and mainEntity = the questions; each question is a Question
 * node with an Answer; each how-to is a HowTo node with HowToStep entries.
 *
 * @package Geode
 */

namespace Geode\Modules\Schema;

defined( 'ABSPATH' ) || exit;

final class Blocks {

	/** HTML allowed in answers and step texts (what Google documents for FAQ answers). */
	const ANSWER_TAGS = array(
		'a'      => array( 'href' => true ),
		'br'     => array(),
		'p'      => array(),
		'ul'     => array(),
		'ol'     => array(),
		'li'     => array(),
		'strong' => array(),
		'b'      => array(),
		'em'     => array(),
		'i'      => array(),
		'h2'     => array(),
		'h3'     => array(),
		'h4'     => array(),
		'h5'     => array(),
		'h6'     => array(),
		'div'    => array(),
	);

	/** @var array<int,array> FAQ and how-to data per post id. */
	private static $cache = array();

	public static function register(): void {
		add_filter( 'geode/schema/node', array( __CLASS__, 'webpage_node' ), 10, 3 );
		add_filter( 'geode/schema/graph', array( __CLASS__, 'graph' ), 10, 2 );
		add_action( 'init', array( __CLASS__, 'register_blocks' ) );
	}

	public static function register_blocks(): void {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}
		wp_register_script(
			'geode-content-blocks',
			GEODE_URL . 'assets/content-blocks.js',
			array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-i18n' ),
			GEODE_VERSION,
			true
		);
		wp_set_script_translations( 'geode-content-blocks', 'geode', GEODE_DIR . 'languages' );
		register_block_type(
			'geode/faq',
			array(
				'api_version'   => 3,
				'title'         => __( 'FAQ (GEODE)', 'geode' ),
				'category'      => 'text',
				'editor_script' => 'geode-content-blocks',
				'supports'      => array( 'html' => false ),
			)
		);
		register_block_type(
			'geode/howto',
			array(
				'api_version'   => 3,
				'title'         => __( 'How-to (GEODE)', 'geode' ),
				'category'      => 'text',
				'editor_script' => 'geode-content-blocks',
				'supports'      => array( 'html' => false ),
			)
		);
	}

	/* ------------------------------------------------------------------
	 * Collect
	 * ------------------------------------------------------------------ */

	/**
	 * FAQ entries and how-tos of a post.
	 *
	 * @return array{faq:array<int,array{id:string,question:string,answer:string}>,howto:array<int,array>}
	 */
	public static function collect( \WP_Post $post ): array {
		if ( isset( self::$cache[ $post->ID ] ) ) {
			return self::$cache[ $post->ID ];
		}
		$out = array(
			'faq'   => array(),
			'howto' => array(),
		);
		if ( has_blocks( $post->post_content ) ) {
			self::walk( parse_blocks( $post->post_content ), $out );
		}
		self::$cache[ $post->ID ] = $out;
		return $out;
	}

	private static function walk( array $blocks, array &$out ): void {
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			$name  = (string) ( $block['blockName'] ?? '' );
			$attrs = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
			$inner = isset( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ? $block['innerBlocks'] : array();
			switch ( $name ) {
				case 'yoast/faq-block':
					foreach ( (array) ( $attrs['questions'] ?? array() ) as $item ) {
						if ( is_array( $item ) ) {
							self::add_faq( $out, (string) ( $item['id'] ?? '' ), (string) ( $item['jsonQuestion'] ?? '' ), (string) ( $item['jsonAnswer'] ?? '' ) );
						}
					}
					break;
				case 'geode/faq':
					foreach ( $inner as $details ) {
						if ( 'core/details' !== ( $details['blockName'] ?? '' ) ) {
							continue;
						}
						$question = preg_match( '#<summary[^>]*>(.*?)</summary>#is', (string) ( $details['innerHTML'] ?? '' ), $m ) ? $m[1] : '';
						$answer   = '';
						foreach ( (array) ( $details['innerBlocks'] ?? array() ) as $part ) {
							$answer .= render_block( $part );
						}
						self::add_faq( $out, '', $question, $answer );
					}
					continue 2;
				case 'yoast/how-to-block':
					$steps = array();
					foreach ( (array) ( $attrs['steps'] ?? array() ) as $step ) {
						if ( is_array( $step ) ) {
							$steps[] = array(
								'id'    => sanitize_html_class( (string) ( $step['id'] ?? '' ) ),
								'name'  => self::plain( (string) ( $step['jsonName'] ?? '' ) ),
								'text'  => self::answer( (string) ( $step['jsonText'] ?? '' ) ),
								'image' => esc_url_raw( (string) ( $step['jsonImageSrc'] ?? '' ) ),
							);
						}
					}
					$time = ! empty( $attrs['hasDuration'] ) ? self::duration( $attrs['days'] ?? 0, $attrs['hours'] ?? 0, $attrs['minutes'] ?? 0 ) : '';
					self::add_howto( $out, self::plain( (string) ( $attrs['jsonDescription'] ?? '' ) ), $time, $steps );
					break;
				case 'geode/howto':
					$description = '';
					$steps       = array();
					foreach ( $inner as $part ) {
						$part_name = (string) ( $part['blockName'] ?? '' );
						if ( 'core/paragraph' === $part_name && '' === $description ) {
							$description = self::plain( render_block( $part ) );
						} elseif ( 'core/list' === $part_name ) {
							foreach ( (array) ( $part['innerBlocks'] ?? array() ) as $item ) {
								$text = self::plain( (string) preg_replace( '#<(ul|ol)\b.*$#is', '', (string) ( $item['innerHTML'] ?? '' ) ) );
								if ( '' !== $text ) {
									$steps[] = array(
										'id'    => '',
										'name'  => $text,
										'text'  => esc_html( $text ),
										'image' => '',
									);
								}
							}
						}
					}
					self::add_howto( $out, $description, '', $steps );
					continue 2;
			}
			if ( $inner ) {
				self::walk( $inner, $out );
			}
		}
	}

	private static function add_faq( array &$out, string $id, string $question, string $answer ): void {
		$question = self::plain( $question );
		$answer   = self::answer( $answer );
		if ( '' === $question || '' === $answer ) {
			return;
		}
		$id            = sanitize_html_class( $id );
		$out['faq'][]  = array(
			'id'       => '' !== $id ? $id : 'faq-question-' . ( count( $out['faq'] ) + 1 ),
			'question' => $question,
			'answer'   => $answer,
		);
	}

	private static function add_howto( array &$out, string $description, string $time, array $steps ): void {
		$steps = array_values(
			array_filter(
				$steps,
				static function ( $step ) {
					return '' !== $step['name'] || '' !== $step['text'];
				}
			)
		);
		if ( ! $steps ) {
			return;
		}
		$out['howto'][] = array(
			'description' => $description,
			'total_time'  => $time,
			'steps'       => $steps,
		);
	}

	/** ISO 8601 duration from days, hours, minutes; empty if all are zero. */
	private static function duration( $days, $hours, $minutes ): string {
		$d = max( 0, (int) $days );
		$h = max( 0, (int) $hours );
		$m = max( 0, (int) $minutes );
		if ( 0 === $d + $h + $m ) {
			return '';
		}
		$time = ( $h ? $h . 'H' : '' ) . ( $m ? $m . 'M' : '' );
		return 'P' . ( $d ? $d . 'D' : '' ) . ( '' !== $time ? 'T' . $time : '' );
	}

	private static function plain( string $html ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' ) ) );
	}

	private static function answer( string $html ): string {
		$clean = trim( wp_kses( $html, self::ANSWER_TAGS ) );
		return '' !== self::plain( $clean ) ? $clean : '';
	}

	/* ------------------------------------------------------------------
	 * Graph
	 * ------------------------------------------------------------------ */

	/**
	 * WebPage with FAQ entries: type FAQPage added, questions as mainEntity.
	 *
	 * @param array  $node    Generated node.
	 * @param string $key     Node key.
	 * @param array  $context Context.
	 */
	public static function webpage_node( $node, $key, $context ) {
		if ( 'webpage' !== $key || ! is_array( $node ) || ! is_array( $context ) ) {
			return $node;
		}
		$post = $context['post'] ?? null;
		$url  = (string) ( $context['url'] ?? '' );
		if ( ! $post instanceof \WP_Post || '' === $url ) {
			return $node;
		}
		$faq = self::collect( $post )['faq'];
		if ( ! $faq ) {
			return $node;
		}
		$types = isset( $node['@type'] ) ? (array) $node['@type'] : array( 'WebPage' );
		if ( ! in_array( 'FAQPage', $types, true ) ) {
			$types[] = 'FAQPage';
		}
		$node['@type'] = array_values( $types );
		$main          = array();
		if ( isset( $node['mainEntity'] ) ) {
			$main = isset( $node['mainEntity']['@id'] ) ? array( $node['mainEntity'] ) : (array) $node['mainEntity'];
		}
		foreach ( $faq as $entry ) {
			$main[] = array( '@id' => $url . '#' . $entry['id'] );
		}
		$node['mainEntity'] = $main;
		return $node;
	}

	/**
	 * Question and HowTo nodes of the page.
	 *
	 * @param array $nodes   Generated nodes.
	 * @param array $context Context.
	 */
	public static function graph( $nodes, $context ) {
		if ( ! is_array( $nodes ) || ! is_array( $context ) ) {
			return $nodes;
		}
		$post = $context['post'] ?? null;
		$url  = (string) ( $context['url'] ?? '' );
		if ( ! $post instanceof \WP_Post || '' === $url ) {
			return $nodes;
		}
		$data = self::collect( $post );
		$lang = (string) ( $context['language'] ?? '' );
		foreach ( $data['faq'] as $i => $entry ) {
			$nodes[] = array_filter(
				array(
					'@type'          => 'Question',
					'@id'            => $url . '#' . $entry['id'],
					'position'       => $i + 1,
					'url'            => $url . '#' . $entry['id'],
					'name'           => $entry['question'],
					'answerCount'    => 1,
					'acceptedAnswer' => array_filter(
						array(
							'@type'      => 'Answer',
							'text'       => $entry['answer'],
							'inLanguage' => $lang,
						)
					),
					'inLanguage'     => $lang,
				)
			);
		}
		foreach ( $data['howto'] as $n => $howto ) {
			$steps = array();
			foreach ( $howto['steps'] as $s => $step ) {
				$anchor  = '' !== $step['id'] ? $step['id'] : 'howto-' . ( $n + 1 ) . '-step-' . ( $s + 1 );
				$steps[] = array_filter(
					array(
						'@type'           => 'HowToStep',
						'url'             => $url . '#' . $anchor,
						'name'            => $step['name'],
						'itemListElement' => '' !== $step['text'] ? array(
							array(
								'@type' => 'HowToDirection',
								'text'  => $step['text'],
							),
						) : null,
						'image'           => '' !== $step['image'] ? $step['image'] : null,
					)
				);
			}
			$nodes[] = array_filter(
				array(
					'@type'            => 'HowTo',
					'@id'              => $url . '#howto-' . ( $n + 1 ),
					'name'             => Context::text( (string) ( $context['name'] ?? $post->post_title ) ),
					'mainEntityOfPage' => array( '@id' => $url ),
					'description'      => $howto['description'],
					'totalTime'        => $howto['total_time'],
					'step'             => $steps,
					'inLanguage'       => $lang,
				)
			);
		}
		return $nodes;
	}
}
