<?php
/**
 * Frontend matching. Runs on template_redirect (priority 1): only real frontend requests reach
 * it (no admin, REST, AJAX, cron or XML-RPC), it runs before WordPress' own canonical and
 * old-slug redirects (priority 10), and the request path is final.
 *
 * Order: plain rules first (cached index, case- and trailing-slash-tolerant), then regex rules. Since 1.2.0 a request
 * with a query string first tries the regex rules that ask for one ("\?" in the pattern): a plain rule for the bare
 * path ignores the query string (unless "Respect query strings" is on) and would otherwise swallow them.
 *
 * @package Geode
 */

namespace Geode\Modules\Redirects;

defined( 'ABSPATH' ) || exit;

final class Matcher {

	/** @var bool True once this request was answered with 410/451, so the 404 log skips it. */
	private static $handled = false;

	public static function handled(): bool {
		return self::$handled;
	}

	public static function handle(): void {
		if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return;
		}
		list( $path, $query ) = self::request();
		$match                = self::match( $path, $query );
		if ( null === $match ) {
			return;
		}
		$rule = $match['rule'];

		if ( ! Rules::needs_target( $rule['status'] ) ) {
			self::$handled = true;
			self::count_hit( $rule['id'] );
			self::gone( $rule['status'] );
			return;
		}

		/**
		 * Filters the absolute target URL before redirecting. Return an empty string to cancel.
		 *
		 * @param string $url  Target URL.
		 * @param array  $rule Matching rule.
		 * @param string $path Requested path, relative to the site.
		 */
		$url = (string) apply_filters( 'geode/redirects/target', $match['url'], $rule, $path );
		if ( '' === $url || self::is_current( $url, $path, $query ) ) {
			return;
		}
		self::count_hit( $rule['id'] );
		if ( wp_redirect( $url, $rule['status'], 'GEODE' ) ) { // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- targets are set by an administrator and may be external by design.
			exit;
		}
	}

	/**
	 * Path (relative to the site, as requested) and query string of the current request.
	 *
	 * @return array{0:string,1:string}
	 */
	public static function request(): array {
		// esc_url_raw() keeps path, query and percent encoding, encodes spaces and brackets and drops characters
		// that are not allowed in URLs (control characters, quotes, angle brackets). Keys decode the path anyway.
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$uri = '' !== $uri ? $uri : '/';
		if ( preg_match( '#^https?://#i', $uri ) ) {
			$path  = (string) wp_parse_url( $uri, PHP_URL_PATH );
			$query = (string) wp_parse_url( $uri, PHP_URL_QUERY );
		} else {
			list( $path, $query ) = Rules::split( $uri );
		}
		$path = Rules::strip_home_path( '' === $path ? '/' : $path );
		return array( $path, $query );
	}

	/**
	 * Find the rule for a path (relative to the site, may be URL-encoded) and a query string.
	 *
	 * @return array|null array( 'rule' => row, 'url' => absolute target or '' )
	 */
	public static function match( string $path, string $query ): ?array {
		$index = Index::get();
		if ( empty( $index['exact'] ) && empty( $index['regex'] ) ) {
			return null;
		}
		$respect    = ! empty( $index['query'] );
		$pass_query = (bool) apply_filters( 'geode/redirects/pass_query', true );

		// Regex rules that ask for a query string ("\?") come first when the request has one (1.2.0).
		if ( '' !== $query ) {
			$match = self::match_regex( (array) $index['regex'], $path, $query, $respect, $pass_query, true );
			if ( null !== $match ) {
				return $match;
			}
		}

		// Plain rules: with "respect query string", a rule for exactly this query wins over the bare path.
		$candidates = array();
		if ( $respect && '' !== $query ) {
			$candidates[] = array( Rules::key( $path, $query ), true );
		}
		$candidates[] = array( Rules::key( $path ), false );

		foreach ( $candidates as $candidate ) {
			list( $key, $with_query ) = $candidate;
			$fingerprint              = Rules::fingerprint( $key );
			if ( ! isset( $index['exact'][ $fingerprint ] ) ) {
				continue;
			}
			$rule = Repository::get( (int) $index['exact'][ $fingerprint ] );
			if ( ! $rule || ! $rule['enabled'] || $rule['is_regex'] ) {
				continue;
			}
			list( $rule_path, $rule_query ) = Rules::split( $rule['source'] );
			if ( Rules::key( $rule_path, $respect ? $rule_query : '' ) !== $key ) {
				continue; // Fingerprint collision.
			}
			$url = Rules::absolute( $rule['target'] );
			if ( '' !== $url && ! $with_query && $pass_query ) {
				$url = Rules::append_query( $url, $query );
			}
			return array(
				'rule' => $rule,
				'url'  => $url,
			);
		}

		return self::match_regex( (array) $index['regex'], $path, $query, $respect, $pass_query, false );
	}

	/** The pattern asks for a query string: it contains "\?". */
	public static function asks_for_query( string $pattern ): bool {
		return false !== strpos( $pattern, '\\?' );
	}

	/**
	 * Regex rules in index order. $query_rules: only the rules that ask for a query string (first pass, request with a
	 * query string); otherwise all others (a request with a query string already tried those in the first pass).
	 *
	 * @param array<int,string> $patterns Rule id => pattern.
	 * @return array|null array( 'rule' => row, 'url' => absolute target or '' )
	 */
	private static function match_regex( array $patterns, string $path, string $query, bool $respect, bool $pass_query, bool $query_rules ): ?array {
		foreach ( $patterns as $id => $pattern ) {
			$pattern = (string) $pattern;
			$asks    = self::asks_for_query( $pattern );
			if ( $query_rules ? ! $asks : ( $asks && '' !== $query ) ) {
				continue;
			}
			// The query string is part of the subject if the pattern asks for it ("\?") or the setting says so.
			$with_query = '' !== $query && ( $respect || $asks );
			$subject    = self::regex_subject( $path ) . ( $with_query ? '?' . $query : '' );
			$matches    = Rules::regex_match( (string) $pattern, $subject );
			if ( null === $matches ) {
				continue;
			}
			$rule = Repository::get( (int) $id );
			if ( ! $rule || ! $rule['enabled'] ) {
				continue;
			}
			$url = Rules::absolute( Rules::substitute( $rule['target'], $matches ) );
			if ( '' !== $url && ! $with_query && $pass_query ) {
				$url = Rules::append_query( $url, $query );
			}
			return array(
				'rule' => $rule,
				'url'  => $url,
			);
		}
		return null;
	}

	/** Subject for regex rules: decoded path with leading slash ("/old/page/"). */
	public static function regex_subject( string $path ): string {
		$decoded = rawurldecode( $path );
		if ( function_exists( 'mb_check_encoding' ) && ! mb_check_encoding( $decoded, 'UTF-8' ) ) {
			$decoded = $path;
		}
		return '/' . ltrim( $decoded, '/' );
	}

	/**
	 * Follow a URL through the rules (for the test-url ability and the admin test).
	 *
	 * @return array steps, final URL and status, loop flag
	 */
	public static function resolve( string $url, int $max_hops = 5 ): array {
		$url     = trim( $url );
		$current = preg_match( '#^https?://#i', $url ) ? $url : Rules::absolute( '/' . ltrim( $url, '/' ) );
		$steps   = array();
		$visited = array();
		$status  = null;
		$loop    = false;
		$more    = false;

		for ( $hop = 0; $hop <= $max_hops; $hop++ ) {
			$internal = Rules::internal_path( $current );
			if ( null === $internal ) {
				break; // External: not ours to follow.
			}
			list( $path, $query ) = Rules::split( $internal );
			$key                  = Rules::key( $path, $query );
			if ( isset( $visited[ $key ] ) ) {
				$loop = true;
				break;
			}
			$visited[ $key ] = true;
			$match           = self::match( $path, $query );
			if ( null === $match ) {
				break;
			}
			$rule = $match['rule'];
			$gone = ! Rules::needs_target( $rule['status'] );
			if ( ! $gone && ( '' === $match['url'] || self::is_current( $match['url'], $path, $query ) ) ) {
				break; // Points to itself: the frontend does not redirect.
			}
			if ( $hop === $max_hops ) {
				$more = true;
				break;
			}
			$status  = $rule['status'];
			$steps[] = array(
				'url'         => $current,
				'rule_id'     => $rule['id'],
				'rule_source' => $rule['source'],
				'regex'       => $rule['is_regex'],
				'status'      => $rule['status'],
				'target'      => $gone ? null : $match['url'],
			);
			if ( $gone ) {
				break;
			}
			$current = $match['url'];
		}

		$gone_status = null !== $status && ! Rules::needs_target( (int) $status ) ? (int) $status : null;
		$internal    = null !== Rules::internal_path( $current );
		return array(
			'input'         => $url,
			'matched'       => (bool) $steps,
			'steps'         => $steps,
			'hops'          => count( $steps ),
			'final_url'     => $current,
			// 410/451 if the chain ends in such a rule; otherwise null (the final URL itself is not requested).
			'final_status'  => $gone_status,
			'final_post_id' => $internal && null === $gone_status ? (int) url_to_postid( $current ) : 0,
			'final_is_external' => ! $internal,
			'loop'          => $loop,
			'too_many_hops' => $more,
		);
	}

	/** Target equals the requested address (exactly, not just case-/slash-tolerant): no redirect. */
	private static function is_current( string $url, string $path, string $query ): bool {
		$internal = Rules::internal_path( $url );
		if ( null === $internal ) {
			return false;
		}
		list( $target_path, $target_query ) = Rules::split( $internal );
		return rawurldecode( $target_path ) === rawurldecode( $path ) && $target_query === $query;
	}

	/** 410/451: the theme's 404 template with the rule's status code. */
	private static function gone( int $status ): void {
		global $wp_query;
		if ( $wp_query instanceof \WP_Query ) {
			$wp_query->set_404();
		}
		// WordPress must not "guess" a replacement for an address that is gone on purpose.
		add_filter( 'redirect_canonical', '__return_false' );
		add_filter( 'do_redirect_guess_404_permalink', '__return_false' );
		remove_action( 'template_redirect', 'wp_old_slug_redirect' );
		status_header( $status );
		nocache_headers();
	}

	private static function count_hit( int $id ): void {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		/** Filters whether hits are counted (one UPDATE per redirected request). */
		if ( 'HEAD' === $method || ! apply_filters( 'geode/redirects/count_hits', true, $id ) ) {
			return;
		}
		Repository::count_hit( $id );
	}
}
