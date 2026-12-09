<?php
/**
 * "Check internal links": fetches every published page of the site, collects all links to the own
 * domain and requests each address once (no redirects followed). Broken targets (404, 410, server
 * errors) and links that only arrive through a redirect are reported with the pages they appear on.
 *
 * The test requests send the page they were found on as referrer, so broken targets also land in the
 * 404 log (if it is switched on) and can be turned into redirects there.
 *
 * Runs in steps of a few seconds (admin-ajax or the ability geode/check-internal-links); the state is
 * one internal option, removed on uninstall.
 *
 * @package Geode
 */

namespace Geode\Modules\Redirects;

use Geode\Core\Installer;
use Geode\Core\PostFields;

defined( 'ABSPATH' ) || exit;

final class LinkCheck {

	const OPTION    = 'geode_linkcheck';
	const ACTION    = 'geode_linkcheck';
	const MAX_PAGES = 2000;
	const MAX_LINKS = 20000;
	const STEP_TIME = 8;

	public static function init(): void {
		add_action( 'wp_ajax_' . self::ACTION, array( __CLASS__, 'ajax' ) );
	}

	/** @return array Current state (empty if never run). */
	public static function state(): array {
		$state = get_option( self::OPTION, array() );
		return is_array( $state ) ? $state : array();
	}

	public static function start(): array {
		$state = array(
			'status'      => 'running',
			'started'     => time(),
			'finished'    => 0,
			'offset'      => 0,
			'total'       => min( self::MAX_PAGES, count( self::page_ids( 0, self::MAX_PAGES ) ) ),
			'pages'       => 0,
			'links'       => 0,
			'page_errors' => array(),
			'checked'     => array(),
			'problems'    => array(),
		);
		update_option( self::OPTION, $state, false );
		return $state;
	}

	/** Process pages for a few seconds. */
	public static function step(): array {
		$state = self::state();
		if ( empty( $state ) || 'running' !== ( $state['status'] ?? '' ) ) {
			return $state;
		}
		$deadline = microtime( true ) + self::STEP_TIME;
		while ( $state['offset'] < $state['total'] && microtime( true ) < $deadline ) {
			$ids = self::page_ids( (int) $state['offset'], 1 );
			if ( ! $ids ) {
				$state['offset'] = $state['total'];
				break;
			}
			// A page with many new links may not finish in time; it is fetched again in the next step
			// and continues with the links not tested yet.
			if ( ! self::check_page( $state, (int) $ids[0], $deadline ) ) {
				break;
			}
			++$state['offset'];
			++$state['pages'];
		}
		if ( $state['offset'] >= $state['total'] ) {
			$state['status']   = 'done';
			$state['finished'] = time();
		}
		update_option( self::OPTION, $state, false );
		return $state;
	}

	/** Progress and results for the admin page and the ability. */
	public static function summary( array $state, int $limit = 200 ): array {
		$broken     = array();
		$redirected = array();
		foreach ( (array) ( $state['problems'] ?? array() ) as $url => $problem ) {
			$row = array(
				'url'      => $url,
				'status'   => (int) $problem['code'],
				'location' => (string) ( $problem['location'] ?? '' ),
				'count'    => (int) $problem['count'],
				'found_on' => array_map(
					static function ( $id ) {
						return array(
							'post_id' => (int) $id,
							'title'   => get_the_title( (int) $id ),
							'url'     => (string) get_permalink( (int) $id ),
						);
					},
					array_slice( (array) $problem['found_on'], 0, 10 )
				),
			);
			if ( $row['status'] >= 300 && $row['status'] < 400 ) {
				$redirected[] = $row;
			} else {
				$broken[] = $row;
			}
		}
		$sort = static function ( $a, $b ) {
			return $b['count'] <=> $a['count'];
		};
		usort( $broken, $sort );
		usort( $redirected, $sort );
		return array(
			'status'      => (string) ( $state['status'] ?? 'never' ),
			'started'     => (int) ( $state['started'] ?? 0 ),
			'finished'    => (int) ( $state['finished'] ?? 0 ),
			'pages_done'  => (int) ( $state['pages'] ?? 0 ),
			'pages_total' => (int) ( $state['total'] ?? 0 ),
			'links'       => (int) ( $state['links'] ?? 0 ),
			'broken'      => array_slice( $broken, 0, $limit ),
			'redirected'  => array_slice( $redirected, 0, $limit ),
			'page_errors' => array_values( (array) ( $state['page_errors'] ?? array() ) ),
		);
	}

	/* ------------------------------------------------------------------ admin-ajax */

	public static function ajax(): void {
		check_ajax_referer( self::ACTION );
		if ( ! current_user_can( Installer::CAP_EDIT ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'geode' ) ), 403 );
		}
		$state = ! empty( $_POST['restart'] ) ? self::start() : self::state();
		if ( empty( $state ) ) {
			$state = self::start();
		}
		$state = self::step();
		wp_send_json_success(
			array(
				'status' => $state['status'],
				'done'   => (int) $state['pages'],
				'total'  => (int) $state['total'],
				'links'  => (int) $state['links'],
			)
		);
	}

	/* ------------------------------------------------------------------ work */

	/** Published, public, not password-protected entries of the post types GEODE handles; front page first. */
	private static function page_ids( int $offset, int $limit ): array {
		$ids = get_posts(
			array(
				'post_type'        => PostFields::post_types(),
				'post_status'      => 'publish',
				'has_password'     => false,
				'orderby'          => 'ID',
				'order'            => 'ASC',
				'fields'           => 'ids',
				'offset'           => $offset,
				'numberposts'      => $limit,
				'suppress_filters' => false,
			)
		);
		return array_map( 'intval', (array) $ids );
	}

	/** @return bool False if the time ran out before all links of the page were tested. */
	private static function check_page( array &$state, int $post_id, float $deadline ): bool {
		$post = get_post( $post_id );
		if ( ! $post || ! is_post_publicly_viewable( $post ) ) {
			return true;
		}
		$page_url = (string) get_permalink( $post );
		$response = wp_remote_get( $page_url, self::request_args( 3 ) );
		$code     = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			if ( count( $state['page_errors'] ) < 50 ) {
				$state['page_errors'][] = array(
					'post_id' => $post_id,
					'url'     => $page_url,
					'status'  => $code,
					'error'   => is_wp_error( $response ) ? $response->get_error_message() : '',
				);
			}
			return true;
		}
		$tested = 0;
		foreach ( self::links( (string) wp_remote_retrieve_body( $response ) ) as $url ) {
			$key = md5( $url );
			if ( ! isset( $state['checked'][ $key ] ) ) {
				if ( count( $state['checked'] ) >= self::MAX_LINKS ) {
					continue;
				}
				// At least one new link per fetch, so a slow server still makes progress.
				if ( $tested > 0 && microtime( true ) >= $deadline ) {
					return false;
				}
				++$tested;
				list( $status, $location ) = self::status( $url, $page_url );
				$state['checked'][ $key ]  = $status;
				++$state['links'];
				if ( self::is_problem( $status ) ) {
					$state['problems'][ $url ] = array(
						'code'     => $status,
						'location' => $location,
						'count'    => 0,
						'found_on' => array(),
					);
				}
			}
			// Count pages, not occurrences: a page fetched again after a timeout is not counted twice.
			if ( isset( $state['problems'][ $url ] ) && ! in_array( $post_id, $state['problems'][ $url ]['found_on'], true ) ) {
				++$state['problems'][ $url ]['count'];
				if ( count( $state['problems'][ $url ]['found_on'] ) < 50 ) {
					$state['problems'][ $url ]['found_on'][] = $post_id;
				}
			}
		}
		return true;
	}

	private static function is_problem( int $status ): bool {
		return 200 !== $status && 204 !== $status;
	}

	/**
	 * Unique absolute URLs of links to this site in an HTML document (without fragments).
	 *
	 * @return string[]
	 */
	public static function links( string $html ): array {
		if ( ! preg_match_all( '#<a\s[^>]*?href\s*=\s*(["\'])(.*?)\1#is', $html, $matches ) ) {
			return array();
		}
		$out = array();
		foreach ( $matches[2] as $href ) {
			$href = trim( html_entity_decode( $href, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			if ( '' === $href || '#' === $href[0] ) {
				continue;
			}
			// Other schemes (mailto:, tel:, javascript: ...) are not pages.
			if ( preg_match( '#^([a-z][a-z0-9+.\-]*):#i', $href, $scheme ) && ! in_array( strtolower( $scheme[1] ), array( 'http', 'https' ), true ) ) {
				continue;
			}
			$path = Rules::internal_path( $href );
			if ( null === $path || self::skip( $path ) ) {
				continue;
			}
			$out[ Rules::absolute( $path ) ] = true;
		}
		return array_keys( $out );
	}

	/** Admin, login, feeds, REST and comment reply links are no content pages. */
	private static function skip( string $path ): bool {
		$lower = strtolower( $path );
		foreach ( array( '/wp-admin', '/wp-login.php', '/xmlrpc.php', '/wp-json', '/wp-cron.php', '/?rest_route=' ) as $prefix ) {
			if ( 0 === strpos( $lower, $prefix ) ) {
				return true;
			}
		}
		return (bool) preg_match( '#/feed/?(\?|$)|[?&]replytocom=|[?&]share=#', $lower );
	}

	/**
	 * Status code of one address, redirects not followed. The page it was found on is sent as referrer,
	 * so a 404 lands in the 404 log with that page.
	 *
	 * @return array{0:int,1:string} status (0 = not reachable) and Location header.
	 */
	private static function status( string $url, string $found_on ): array {
		$args                       = self::request_args( 0 );
		$args['limit_response_size'] = 4096;
		$args['headers']['Referer'] = $found_on;
		$response                   = wp_remote_get( $url, $args );
		if ( is_wp_error( $response ) ) {
			return array( 0, '' );
		}
		return array( (int) wp_remote_retrieve_response_code( $response ), (string) wp_remote_retrieve_header( $response, 'location' ) );
	}

	private static function request_args( int $redirects ): array {
		return array(
			'timeout'     => 15,
			'redirection' => $redirects,
			// Same rule as WordPress' own loopback checks (Site Health): local certificates need not be valid.
			'sslverify'   => (bool) apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- core hook.
			'user-agent'  => 'GEODE link check (WordPress; ' . home_url( '/' ) . ')',
			'headers'     => array(),
		);
	}
}
