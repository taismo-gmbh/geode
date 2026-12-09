<?php
/**
 * Plans changes to redirect rules before anything is written, so the admin form, imports, the
 * automatic slug redirect and the AI abilities share one set of checks, and a dry run shows
 * exactly what apply() will do.
 *
 * Checks per item: valid status, source and target; duplicates; "source = target"; loops through
 * existing rules; a plain source that means the home page (rejected). Effects: rules X -> A are bent to
 * X -> B when A -> B is created, so no chains build up. Warnings: target redirected again, source is a
 * published page, query string of the source ignored, pattern also matches the home page, and (1.2.0) a plain rule
 * and a regex rule that asks for a query string on the same path (Matcher tries such regex rules first).
 *
 * Works on an in-memory snapshot of all rules (admin and abilities only, never on the frontend).
 *
 * @package Geode
 */

namespace Geode\Modules\Redirects;

use Geode\Core\Installer;

defined( 'ABSPATH' ) || exit;

final class Planner {

	const MAX_HOPS = 10;

	/** @var array<int,array> Rules by id; negative ids are rules planned in this batch. */
	private $rules = array();

	/** @var array<string,int> source_hash => id */
	private $by_hash = array();

	/** @var array<string,array<int,bool>> path key => ids of enabled plain rules */
	private $by_key = array();

	/** @var array<string,array<int,bool>> target key => ids */
	private $by_target = array();

	/** @var array<int,bool> ids of enabled regex rules, in frontend order */
	private $regex = array();

	/** @var array<int,array> planned write operations */
	private $ops = array();

	/** @var int */
	private $next_temp = -1;

	/** @var bool */
	private $respect;

	/** @var bool Look up whether a source is a published page (costly; small batches only). */
	private $check_pages = true;

	/** @param array|null $rules Snapshot of rules; null loads all rules from the database. */
	public function __construct( ?array $rules = null ) {
		$this->respect = Index::respect_query();
		foreach ( null === $rules ? Repository::all() : $rules as $rule ) {
			$this->put( $rule );
		}
	}

	/**
	 * Plan a batch.
	 *
	 * @param array $items   Each: id?, source, target?, status?, regex?, enabled?, note?
	 * @param array $options on_existing: "update" (default) or "skip"
	 * @return array<int,array> One report entry per item (index, action, id, warnings, ...).
	 */
	public function plan( array $items, array $options = array() ): array {
		$on_existing       = isset( $options['on_existing'] ) && 'skip' === $options['on_existing'] ? 'skip' : 'update';
		$this->check_pages = count( $items ) <= 200;
		$report            = array();
		$seen              = array();
		foreach ( array_values( $items ) as $index => $item ) {
			$report[] = $this->plan_item( $index, is_array( $item ) ? $item : array(), $on_existing, $seen );
		}
		return $report;
	}

	/** True if apply() would write anything. */
	public function has_changes(): bool {
		return ! empty( $this->ops );
	}

	/**
	 * Write the planned operations (each one logged in the change log), then rebuild the index.
	 *
	 * @return array{created:array<int,int>,failed:array} created: item index => new rule id
	 */
	public function apply( string $source ): array {
		global $wpdb;
		$ids     = array();
		$created = array();
		$failed  = array();
		foreach ( $this->ops as $op ) {
			$id = (int) $op['id'];
			if ( 'create' === $op['type'] ) {
				$new = Repository::insert( $op['row'], $source );
				if ( $new ) {
					$ids[ $id ]              = $new;
					$created[ $op['item'] ] = $new;
					$this->forget_404( $op['row'] );
				} else {
					$failed[] = array(
						'index'  => $op['item'],
						'source' => $op['row']['source'],
						'error'  => $wpdb->last_error ? $wpdb->last_error : 'insert failed',
					);
				}
				continue;
			}
			if ( $id < 0 ) {
				if ( ! isset( $ids[ $id ] ) ) {
					continue; // Its creation failed.
				}
				$id = $ids[ $id ];
			}
			Repository::update( $id, $op['row'], $source );
			$this->forget_404( $op['row'] );
		}
		$this->ops = array();
		Index::rebuild();
		return array(
			'created' => $created,
			'failed'  => $failed,
		);
	}

	/** Counts per action for a report. */
	public static function summarize( array $report ): array {
		$summary = array(
			'create'        => 0,
			'update'        => 0,
			'unchanged'     => 0,
			'skip'          => 0,
			'error'         => 0,
			'chain_updates' => 0,
			'warnings'      => 0,
		);
		foreach ( $report as $item ) {
			if ( isset( $summary[ $item['action'] ] ) ) {
				++$summary[ $item['action'] ];
			}
			$summary['chain_updates'] += count( $item['chain_updates'] ?? array() );
			$summary['warnings']      += count( $item['warnings'] ?? array() );
		}
		return $summary;
	}

	/** Public representation of a rule (for reports and abilities). */
	public static function present( array $rule ): array {
		$id = (int) ( $rule['id'] ?? 0 );
		return array(
			'id'         => $id > 0 ? $id : null,
			'source'     => (string) $rule['source'],
			'target'     => (string) $rule['target'],
			'target_url' => '' !== (string) $rule['target'] ? Rules::absolute( (string) $rule['target'] ) : '',
			'status'     => (int) $rule['status'],
			'regex'      => (bool) $rule['is_regex'],
			'enabled'    => (bool) $rule['enabled'],
			'note'       => (string) ( $rule['note'] ?? '' ),
		);
	}

	private function plan_item( int $index, array $item, string $on_existing, array &$seen ): array {
		$result = array(
			'index'         => $index,
			'action'        => 'error',
			'id'            => null,
			'source'        => isset( $item['source'] ) ? (string) $item['source'] : '',
			'warnings'      => array(),
			'chain_updates' => array(),
		);

		$existing = null;
		if ( ! empty( $item['id'] ) ) {
			$id = (int) $item['id'];
			if ( $id < 1 || ! isset( $this->rules[ $id ] ) ) {
				/* translators: %d: redirect id */
				$result['error'] = sprintf( __( 'Redirect #%d not found.', 'geode' ), $id );
				return $result;
			}
			$existing = $this->rules[ $id ];
		}

		$is_regex = array_key_exists( 'regex', $item ) ? Rules::truthy( $item['regex'] ) : ( $existing ? $existing['is_regex'] : false );
		$source   = Rules::clean_source( (string) ( $item['source'] ?? ( $existing ? $existing['source'] : '' ) ), $is_regex );
		if ( is_wp_error( $source ) ) {
			$result['error'] = $source->get_error_message();
			return $result;
		}
		$result['source'] = $source;
		$hash             = Rules::source_hash( $source, $is_regex );

		$home = $is_regex ? '' : self::home_source_error( $source );
		if ( '' !== $home ) {
			$result['error'] = $home;
			return $result;
		}

		if ( $existing ) {
			if ( isset( $this->by_hash[ $hash ] ) && $this->by_hash[ $hash ] !== $existing['id'] ) {
				/* translators: %d: redirect id */
				$result['error'] = sprintf( __( 'Another redirect (#%d) already uses this source.', 'geode' ), $this->by_hash[ $hash ] );
				return $result;
			}
		} elseif ( isset( $this->by_hash[ $hash ] ) ) {
			$existing = $this->rules[ $this->by_hash[ $hash ] ];
			if ( isset( $seen[ $hash ] ) ) {
				/* translators: %d: number of the earlier item */
				$result['error'] = sprintf( __( 'The same source appears earlier in this batch (item %d).', 'geode' ), $seen[ $hash ] + 1 );
				return $result;
			}
			if ( 'skip' === $on_existing ) {
				$result['action'] = 'skip';
				$result['id']     = $existing['id'] > 0 ? $existing['id'] : null;
				$result['before'] = self::present( $existing );
				return $result;
			}
		}

		$status = isset( $item['status'] ) && '' !== $item['status'] ? (int) $item['status'] : ( $existing ? $existing['status'] : 301 );
		if ( ! in_array( $status, Rules::STATUSES, true ) ) {
			/* translators: %d: status code */
			$result['error'] = sprintf( __( 'Status code %d is not supported.', 'geode' ), $status );
			return $result;
		}
		$raw_target = array_key_exists( 'target', $item ) ? (string) $item['target'] : ( $existing ? $existing['target'] : '' );
		$target     = Rules::clean_target( $raw_target, $status, $is_regex );
		if ( is_wp_error( $target ) ) {
			$result['error'] = $target->get_error_message();
			return $result;
		}

		$row = array(
			'source'   => $source,
			'target'   => $target,
			'status'   => $status,
			'is_regex' => $is_regex,
			'enabled'  => array_key_exists( 'enabled', $item ) ? Rules::truthy( $item['enabled'] ) : ( $existing ? $existing['enabled'] : true ),
			'note'     => array_key_exists( 'note', $item ) ? Rules::truncate( sanitize_text_field( (string) $item['note'] ), 255 ) : ( $existing ? $existing['note'] : '' ),
		);

		// Regex rules run on every request and can catch the whole site; external targets send visitors
		// elsewhere. Creating or changing such rules needs geode_manage, editing their note does not.
		$external = '' !== $target && (bool) preg_match( '#^https?://#i', $target );
		if ( ( $is_regex || $external ) && ! current_user_can( Installer::CAP_MANAGE ) ) {
			$changed = ! $existing
				|| $existing['source'] !== $source
				|| $existing['target'] !== $target
				|| (bool) $existing['is_regex'] !== $is_regex
				|| ( $row['enabled'] && ! $existing['enabled'] );
			if ( $changed ) {
				$result['error'] = __( 'Regex rules and redirects to other websites can only be created by users who manage GEODE.', 'geode' );
				return $result;
			}
		}

		if ( ! $is_regex && '' !== $target && $this->points_to_itself( $row ) ) {
			$result['error'] = __( 'Source and target are the same address.', 'geode' );
			return $result;
		}

		if ( $existing && Repository::same( $existing, $row ) ) {
			$seen[ $hash ]    = $index;
			$result['action'] = 'unchanged';
			$result['id']     = $existing['id'] > 0 ? $existing['id'] : null;
			$result['after']  = self::present( $existing );
			return $result;
		}

		$self_id = $existing ? (int) $existing['id'] : 0;
		$loop    = $this->find_loop( $row, $self_id );
		if ( $loop ) {
			/* translators: %s: chain of addresses */
			$result['error'] = sprintf( __( 'This redirect would create a loop: %s', 'geode' ), implode( ' -> ', $loop ) );
			return $result;
		}

		$result['warnings'] = $this->warnings( $row, $self_id );
		$seen[ $hash ]      = $index;

		if ( $existing ) {
			$id               = (int) $existing['id'];
			$new              = array_merge( $existing, $row );
			$result['action'] = 'update';
			$result['before'] = self::present( $existing );
			$this->ops[]      = array(
				'type' => 'update',
				'id'   => $id,
				'row'  => $row,
				'item' => $index,
			);
		} else {
			$id               = $this->next_temp--;
			$new              = $row + array(
				'id'         => $id,
				'hits'       => 0,
				'last_hit'   => null,
				'created_at' => '',
				'updated_at' => '',
			);
			$result['action'] = 'create';
			$this->ops[]      = array(
				'type' => 'create',
				'id'   => $id,
				'row'  => $row,
				'item' => $index,
			);
		}
		$this->put( $new );
		$result['id']            = $id > 0 ? $id : null;
		$result['after']         = self::present( $new );
		$result['chain_updates'] = $this->flatten( $new );
		return $result;
	}

	/** Plain rule whose target is its own source (respecting the query string setting). */
	private function points_to_itself( array $row ): bool {
		list( $path, $query ) = Rules::split( $row['source'] );
		if ( $this->respect && '' !== $query ) {
			return false; // "/page?replytocom=5" -> "/page" is a real redirect.
		}
		return Rules::key( $path ) === Rules::target_key( $row['target'], false );
	}

	/** Does the rule (new or changed, not yet in the snapshot) match this path key? */
	private function rule_matches_key( array $row, string $key ): bool {
		if ( $row['is_regex'] ) {
			return null !== Rules::regex_match( $row['source'], $key );
		}
		list( $path, $query ) = Rules::split( $row['source'] );
		if ( $this->respect && '' !== $query ) {
			return false;
		}
		return Rules::key( $path ) === $key;
	}

	/**
	 * Follow the rule's target through all other rules. Returns the chain of addresses if it
	 * comes back to the rule itself, otherwise an empty array.
	 */
	private function find_loop( array $row, int $self_id ): array {
		if ( ! $row['enabled'] || '' === $row['target'] ) {
			return array();
		}
		$target = $row['target'];
		if ( $row['is_regex'] && preg_match( '/\$\d/', $target ) ) {
			// Placeholders: test a sample value against the rule's own pattern.
			$sample = Rules::target_key( (string) preg_replace( '/\$\d{1,2}/', 'x', $target ), false );
			if ( '' !== $sample && $this->rule_matches_key( $row, $sample ) ) {
				return array( $row['source'], $target );
			}
			return array();
		}
		$chain   = array( $row['source'] );
		$visited = array();
		for ( $hop = 0; $hop < self::MAX_HOPS; $hop++ ) {
			$key     = Rules::target_key( $target, false );
			$chain[] = $target;
			if ( '' === $key ) {
				return array();
			}
			if ( $this->rule_matches_key( $row, $key ) ) {
				return $chain;
			}
			if ( isset( $visited[ $key ] ) ) {
				return array(); // An existing loop among other rules, not caused by this one.
			}
			$visited[ $key ] = true;
			$next            = $this->rule_for_key( $key, $self_id );
			if ( null === $next || '' === $next['target'] ) {
				return array();
			}
			$target = $next['target'];
		}
		return array();
	}

	/**
	 * The rule the frontend would apply to a path key (excluding one id).
	 *
	 * @return array|null array( 'rule' => row, 'target' => target after placeholders ) or null
	 */
	private function rule_for_key( string $key, int $exclude ): ?array {
		if ( ! empty( $this->by_key[ $key ] ) ) {
			foreach ( self::order( array_keys( $this->by_key[ $key ] ) ) as $id ) {
				if ( $id !== $exclude ) {
					$rule = $this->rules[ $id ];
					return array(
						'rule'   => $rule,
						'target' => Rules::needs_target( $rule['status'] ) ? $rule['target'] : '',
					);
				}
			}
		}
		foreach ( array_keys( $this->regex ) as $id ) {
			if ( $id === $exclude ) {
				continue;
			}
			$rule    = $this->rules[ $id ];
			$matches = Rules::regex_match( $rule['source'], $key );
			if ( null !== $matches ) {
				return array(
					'rule'   => $rule,
					'target' => Rules::needs_target( $rule['status'] ) ? Rules::substitute( $rule['target'], $matches ) : '',
				);
			}
		}
		return null;
	}

	/** Oldest real rules first (like the frontend index), then rules planned in this batch. */
	private static function order( array $ids ): array {
		usort(
			$ids,
			static function ( $a, $b ) {
				if ( ( $a > 0 ) !== ( $b > 0 ) ) {
					return $a > 0 ? -1 : 1;
				}
				return $a > 0 ? $a - $b : $b - $a;
			}
		);
		return $ids;
	}

	/**
	 * Error text if a plain source would catch the home page: "/" itself, or "/?p=12" while query strings
	 * are ignored (then the rule matches every request to "/"). A whole website moves on the server.
	 */
	private static function home_source_error( string $source ): string {
		list( $path, $query ) = Rules::split( $source );
		if ( '/' !== Rules::key( $path ) || ( '' !== $query && Index::respect_query() ) ) {
			return '';
		}
		/**
		 * Allow a plain redirect of the home page (off by default).
		 *
		 * @param bool   $allow
		 * @param string $source
		 */
		if ( apply_filters( 'geode/redirects/allow_home_source', false, $source ) ) {
			return '';
		}
		if ( '' !== $query ) {
			return __( 'While query strings are ignored, this source means the home page, so every visitor of the home page would be redirected. Switch on "Respect query strings" in the settings to redirect only this address.', 'geode' );
		}
		return __( 'The home page cannot be redirected. To move a whole website, set up the redirect on the server or with your hosting provider.', 'geode' );
	}

	private function warnings( array $row, int $self_id ): array {
		$warnings = array();
		if ( ! $row['enabled'] ) {
			return $warnings;
		}
		if ( $row['is_regex'] ) {
			if ( null !== Rules::regex_match( $row['source'], '/' ) ) {
				$warnings[] = __( 'This pattern also matches the home page.', 'geode' );
			}
			if ( Matcher::asks_for_query( $row['source'] ) ) {
				foreach ( $this->by_key as $key => $ids ) {
					$ids = array_values( array_diff( self::order( array_keys( $ids ) ), array( $self_id ) ) );
					if ( $ids && self::query_pattern_covers( $row['source'], (string) $key ) ) {
						$warnings[] = sprintf(
							/* translators: %s: source of a plain redirect */
							__( 'The plain rule "%s" redirects the same path. Addresses with a query string that this pattern matches follow this rule, all others the plain rule.', 'geode' ),
							$this->rules[ $ids[0] ]['source']
						);
					}
				}
			}
		} else {
			list( $path, $query ) = Rules::split( $row['source'] );
			if ( '' !== $query && ! Index::respect_query() ) {
				$warnings[] = sprintf(
					/* translators: %s: path without query string */
					__( 'The query string of the source is ignored ("Respect query strings" is off): this redirect applies to every address with the path %s.', 'geode' ),
					$path
				);
			}
			// A plain rule for the bare path would swallow regex rules that ask for a query string; the frontend
			// therefore tries those first. Say which addresses go where.
			if ( ! ( $this->respect && '' !== $query ) ) {
				foreach ( array_keys( $this->regex ) as $id ) {
					$pattern = (string) $this->rules[ $id ]['source'];
					if ( $id !== $self_id && Matcher::asks_for_query( $pattern ) && self::query_pattern_covers( $pattern, Rules::key( $path ) ) ) {
						$warnings[] = sprintf(
							/* translators: %s: regular expression of a redirect */
							__( 'The regex rule "%s" asks for a query string on the same path. Addresses with a query string that it matches follow that rule, all others this one.', 'geode' ),
							$pattern
						);
					}
				}
			}
		}
		if ( '' !== $row['target'] ) {
			$key  = Rules::target_key( $row['target'], $row['is_regex'] );
			$next = '' !== $key ? $this->rule_for_key( $key, $self_id ) : null;
			if ( $next ) {
				if ( '' !== $next['target'] ) {
					$warnings[] = sprintf(
						/* translators: 1: rule source, 2: next target */
						__( 'The target is redirected again (rule "%1$s" to %2$s). Point this redirect to the final address to avoid a chain.', 'geode' ),
						$next['rule']['source'],
						$next['target']
					);
				} else {
					$warnings[] = sprintf(
						/* translators: %d: status code */
						__( 'The target answers with status %d.', 'geode' ),
						$next['rule']['status']
					);
				}
			}
		}
		if ( $this->check_pages && ! $row['is_regex'] ) {
			$post_id = (int) url_to_postid( Rules::absolute( $row['source'] ) );
			if ( $post_id && 'publish' === get_post_status( $post_id ) ) {
				$warnings[] = sprintf(
					/* translators: %s: page title */
					__( 'The source is a published page ("%s"). Visitors and search engines will no longer reach it.', 'geode' ),
					wp_strip_all_tags( get_the_title( $post_id ) )
				);
			}
		}
		return $warnings;
	}

	/**
	 * A regex rule that asks for a query string ("\?") covers the plain path key $key (Rules::key(): lower case, no
	 * trailing slash): the part of the pattern before "\?" matches the whole path, with or without trailing slash.
	 */
	private static function query_pattern_covers( string $pattern, string $key ): bool {
		$pos = strpos( $pattern, '\\?' );
		if ( ! $pos ) {
			return false;
		}
		$prefix = substr( $pattern, 0, $pos );
		foreach ( array_unique( array( $key, rtrim( $key, '/' ) . '/' ) ) as $subject ) {
			if ( null !== Rules::regex_match( $prefix . '$', $subject ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * A -> B was created or changed: bend every X -> A to X -> B. Targets with their own query
	 * string or fragment are left alone.
	 *
	 * @return array<int,array> id, source, target_before, target_after
	 */
	private function flatten( array $rule ): array {
		if ( $rule['is_regex'] || ! $rule['enabled'] || '' === $rule['target'] ) {
			return array();
		}
		list( $path, $query ) = Rules::split( $rule['source'] );
		if ( $this->respect && '' !== $query ) {
			return array();
		}
		$key = Rules::key( $path );
		if ( empty( $this->by_target[ $key ] ) ) {
			return array();
		}
		$changes = array();
		foreach ( self::order( array_keys( $this->by_target[ $key ] ) ) as $id ) {
			if ( $id === (int) $rule['id'] || ! isset( $this->rules[ $id ] ) ) {
				continue;
			}
			$other = $this->rules[ $id ];
			if ( ! Rules::needs_target( $other['status'] ) || false !== strpos( $other['target'], '?' ) || false !== strpos( $other['target'], '#' ) ) {
				continue;
			}
			$updated           = $other;
			$updated['target'] = $rule['target'];
			if ( ! $updated['is_regex'] && $this->points_to_itself( $updated ) ) {
				continue;
			}
			$this->put( $updated );
			$this->ops[] = array(
				'type' => 'update',
				'id'   => $id,
				'row'  => array( 'target' => $updated['target'] ),
			);
			$changes[]   = array(
				'id'            => $id > 0 ? $id : null,
				'source'        => $other['source'],
				'target_before' => $other['target'],
				'target_after'  => $updated['target'],
			);
		}
		return $changes;
	}

	private function put( array $rule ): void {
		$id = (int) $rule['id'];
		if ( isset( $this->rules[ $id ] ) ) {
			$this->remove( $id );
		}
		$this->rules[ $id ] = $rule;
		$this->by_hash[ Rules::source_hash( $rule['source'], $rule['is_regex'] ) ] = $id;
		$target_key = Rules::target_key( $rule['target'], $rule['is_regex'] );
		if ( '' !== $target_key ) {
			$this->by_target[ $target_key ][ $id ] = true;
		}
		if ( ! $rule['enabled'] ) {
			return;
		}
		if ( $rule['is_regex'] ) {
			$this->regex[ $id ] = true;
			return;
		}
		list( $path, $query ) = Rules::split( $rule['source'] );
		if ( ! $this->respect || '' === $query ) {
			$this->by_key[ Rules::key( $path ) ][ $id ] = true;
		}
	}

	private function remove( int $id ): void {
		$rule = $this->rules[ $id ];
		$hash = Rules::source_hash( $rule['source'], $rule['is_regex'] );
		if ( isset( $this->by_hash[ $hash ] ) && $this->by_hash[ $hash ] === $id ) {
			unset( $this->by_hash[ $hash ] );
		}
		$target_key = Rules::target_key( $rule['target'], $rule['is_regex'] );
		if ( '' !== $target_key ) {
			unset( $this->by_target[ $target_key ][ $id ] );
		}
		unset( $this->regex[ $id ] );
		if ( ! $rule['is_regex'] ) {
			unset( $this->by_key[ Rules::source_key( $rule['source'] ) ][ $id ] );
		}
		unset( $this->rules[ $id ] );
	}

	private function forget_404( array $row ): void {
		if ( empty( $row['is_regex'] ) && ! empty( $row['source'] ) ) {
			list( $path ) = Rules::split( (string) $row['source'] );
			NotFoundLog::forget( $path );
		}
	}
}
