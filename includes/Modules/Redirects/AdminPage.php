<?php
/**
 * Admin page of the redirects module (tabs: redirects, 404 log, import/export, settings) and the
 * admin-post handlers behind its forms. Every handler checks the capability geode_edit_seo and a
 * nonce; every change goes through the Planner/Repository and lands in the change log.
 *
 * @package Geode
 */

namespace Geode\Modules\Redirects;

use Geode\Admin\Admin;
use Geode\Core\Installer;
use Geode\Core\Settings;

defined( 'ABSPATH' ) || exit;

final class AdminPage {

	const SLUG     = 'geode-redirects';
	const PER_PAGE = 50;
	const PREVIEW  = 300;

	/** @var array|null Form values after a failed save. */
	private static $old = null;

	public static function init(): void {
		foreach ( array( 'save', 'delete', 'log_delete', 'log_clear', 'export', 'import_preview', 'import_run', 'import_cancel' ) as $action ) {
			add_action( 'admin_post_geode_redirects_' . $action, array( __CLASS__, 'handle_' . $action ) );
		}
	}

	/* ------------------------------------------------------------------ page */

	public static function render( Redirects $module ): void {
		if ( ! current_user_can( Installer::CAP_EDIT ) ) {
			return;
		}
		$tabs = array(
			'redirects' => __( 'Redirects', 'geode' ),
			'404'       => __( '404 log', 'geode' ),
			'import'    => __( 'Import / export', 'geode' ),
			'settings'  => __( 'Settings', 'geode' ),
		);
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- navigation only.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		if ( '' === $tab && isset( $_GET['geode_saved'] ) ) {
			$tab = 'settings'; // The core settings form returns here without a tab.
		}
		// phpcs:enable
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'redirects';
		}

		self::flash_notices();
		echo '<nav class="nav-tab-wrapper" style="margin-bottom:16px">';
		foreach ( $tabs as $key => $label ) {
			$class = 'nav-tab' . ( $key === $tab ? ' nav-tab-active' : '' );
			echo '<a class="' . esc_attr( $class ) . '" href="' . esc_url( self::url( array( 'tab' => $key ) ) ) . '">' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';

		switch ( $tab ) {
			case '404':
				self::tab_404();
				break;
			case 'import':
				self::tab_import();
				break;
			case 'settings':
				if ( current_user_can( Installer::CAP_MANAGE ) ) {
					Admin::render_settings_form( $module );
				}
				break;
			default:
				self::tab_redirects();
		}
	}

	private static function tab_redirects(): void {
		$edit    = isset( $_GET['edit'] ) ? absint( $_GET['edit'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- navigation only.
		$prefill = self::query_arg( 'source' );
		$rule    = $edit ? Repository::get( $edit ) : null;
		self::render_form( $rule, $prefill );
		self::render_test();
		self::render_list();
	}

	private static function render_form( ?array $rule, string $prefill ): void {
		$values = array(
			'id'      => 0,
			'source'  => $prefill,
			'target'  => '',
			'status'  => 301,
			'regex'   => false,
			'enabled' => true,
			'note'    => '',
		);
		if ( $rule ) {
			$values = array(
				'id'      => $rule['id'],
				'source'  => $rule['source'],
				'target'  => $rule['target'],
				'status'  => $rule['status'],
				'regex'   => $rule['is_regex'],
				'enabled' => $rule['enabled'],
				'note'    => $rule['note'],
			);
		}
		if ( is_array( self::$old ) ) {
			$values = array_merge( $values, array_intersect_key( self::$old, $values ) );
		}
		$id = (int) $values['id'];

		echo '<h2 id="geode-redirect-form">';
		if ( $id ) {
			/* translators: %d: redirect id */
			echo esc_html( sprintf( __( 'Edit redirect #%d', 'geode' ), $id ) );
		} else {
			esc_html_e( 'Add redirect', 'geode' );
		}
		echo '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'geode_redirects_save' );
		echo '<input type="hidden" name="action" value="geode_redirects_save" /><input type="hidden" name="id" value="' . (int) $id . '" />';
		echo '<table class="form-table" role="presentation"><tbody>';

		echo '<tr><th scope="row"><label for="geode-r-source">' . esc_html__( 'Source', 'geode' ) . '</label></th><td>';
		echo '<input type="text" id="geode-r-source" name="geode_redirect[source]" value="' . esc_attr( (string) $values['source'] ) . '" class="large-text code" required placeholder="/old-page/" />';
		echo '<p><input type="hidden" name="geode_redirect[regex]" value="0" /><label><input type="checkbox" name="geode_redirect[regex]" value="1" ' . checked( (bool) $values['regex'], true, false ) . ' /> ' . esc_html__( 'Regular expression', 'geode' ) . '</label></p>';
		echo '<p class="description">' . esc_html__( 'Path on this website, e.g. /old-page/. Upper and lower case and a trailing slash do not matter; the query string is ignored unless the settings say otherwise.', 'geode' ) . '<br />';
		echo esc_html__( 'Regular expression: pattern without delimiters, matched case-insensitively against the path, e.g. ^/blog/(.*)$ with target /magazine/$1. Write \? in the pattern to include the query string.', 'geode' ) . '</p>';
		echo '</td></tr>';

		echo '<tr><th scope="row"><label for="geode-r-status">' . esc_html__( 'Status code', 'geode' ) . '</label></th><td><select id="geode-r-status" name="geode_redirect[status]">';
		foreach ( Rules::status_labels() as $code => $label ) {
			echo '<option value="' . (int) $code . '" ' . selected( (int) $values['status'], $code, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></td></tr>';

		echo '<tr><th scope="row"><label for="geode-r-target">' . esc_html__( 'Target', 'geode' ) . '</label></th><td>';
		echo '<input type="text" id="geode-r-target" name="geode_redirect[target]" value="' . esc_attr( (string) $values['target'] ) . '" class="large-text code" placeholder="/new-page/" />';
		echo '<p class="description">' . esc_html__( 'Path on this website (/new-page/) or full URL (https://...). Not needed for 410 and 451: those answer with the theme\'s 404 page and that status code.', 'geode' ) . '</p>';
		echo '</td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Active', 'geode' ) . '</th><td><input type="hidden" name="geode_redirect[enabled]" value="0" />';
		echo '<label><input type="checkbox" name="geode_redirect[enabled]" value="1" ' . checked( (bool) $values['enabled'], true, false ) . ' /> ' . esc_html__( 'Redirect is active', 'geode' ) . '</label></td></tr>';

		echo '<tr><th scope="row"><label for="geode-r-note">' . esc_html__( 'Note', 'geode' ) . '</label></th><td>';
		echo '<input type="text" id="geode-r-note" name="geode_redirect[note]" value="' . esc_attr( (string) $values['note'] ) . '" class="regular-text" maxlength="255" /></td></tr>';

		echo '</tbody></table>';
		submit_button( $id ? __( 'Update redirect', 'geode' ) : __( 'Add redirect', 'geode' ), 'primary', 'submit', false );
		if ( $id ) {
			echo ' <a class="button" href="' . esc_url( self::url() ) . '">' . esc_html__( 'Cancel', 'geode' ) . '</a>';
		}
		echo '</form>';
	}

	private static function render_test(): void {
		$test = self::query_arg( 'test' );
		echo '<h2>' . esc_html__( 'Test an address', 'geode' ) . '</h2>';
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '" /><input type="hidden" name="tab" value="redirects" />';
		echo '<input type="text" name="test" value="' . esc_attr( $test ) . '" class="regular-text code" placeholder="/old-page/" /> ';
		submit_button( __( 'Test', 'geode' ), 'secondary', '', false );
		echo '</form>';
		if ( '' === $test ) {
			return;
		}
		$result = Matcher::resolve( $test );
		if ( ! $result['matched'] ) {
			echo '<p>' . esc_html__( 'No redirect matches this address.', 'geode' ) . '</p>';
			return;
		}
		echo '<ol>';
		foreach ( $result['steps'] as $step ) {
			echo '<li><code>' . esc_html( $step['url'] ) . '</code> &rarr; <strong>' . (int) $step['status'] . '</strong> ';
			echo null !== $step['target'] ? '<code>' . esc_html( $step['target'] ) . '</code>' : '';
			/* translators: %d: redirect id */
			echo ' <span class="description">(' . esc_html( sprintf( __( 'redirect #%d', 'geode' ), $step['rule_id'] ) ) . ')</span></li>';
		}
		echo '</ol>';
		if ( $result['loop'] ) {
			echo '<p class="notice notice-error inline">' . esc_html__( 'Loop: the chain comes back to an address it already passed.', 'geode' ) . '</p>';
		} elseif ( $result['too_many_hops'] ) {
			echo '<p class="notice notice-warning inline">' . esc_html__( 'More than 5 redirects in a row. Search engines may stop following.', 'geode' ) . '</p>';
		} elseif ( $result['hops'] > 1 ) {
			echo '<p class="notice notice-warning inline">' . esc_html__( 'Chain of redirects: point the first redirect directly to the final address.', 'geode' ) . '</p>';
		}
	}

	private static function render_list(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- list filters only.
		$search  = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$paged   = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		$orderby = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'id';
		// phpcs:enable
		$result = Repository::query(
			array(
				'search'   => $search,
				'page'     => $paged,
				'per_page' => self::PER_PAGE,
				'orderby'  => $orderby,
			)
		);

		echo '<h2>' . esc_html__( 'All redirects', 'geode' ) . ' <span class="count">(' . (int) $result['total'] . ')</span></h2>';
		self::search_form( 'redirects', $search );

		$columns = array(
			'source'   => __( 'Source', 'geode' ),
			'target'   => __( 'Target', 'geode' ),
			'status'   => __( 'Status', 'geode' ),
			'hits'     => __( 'Hits', 'geode' ),
			'last_hit' => __( 'Last hit', 'geode' ),
			'note'     => __( 'Note', 'geode' ),
			'actions'  => '',
		);
		echo '<table class="widefat striped"><thead><tr>';
		foreach ( $columns as $key => $label ) {
			if ( in_array( $key, array( 'source', 'hits', 'last_hit' ), true ) ) {
				$label = '<a href="' . esc_url( self::url( array( 'tab' => 'redirects', 'orderby' => $key, 's' => $search ) ) ) . '">' . esc_html( $label ) . '</a>';
			} else {
				$label = esc_html( $label );
			}
			echo '<th scope="col">' . $label . '</th>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		}
		echo '</tr></thead><tbody>';
		if ( ! $result['items'] ) {
			echo '<tr><td colspan="7">' . esc_html__( 'No redirects found.', 'geode' ) . '</td></tr>';
		}
		foreach ( $result['items'] as $rule ) {
			echo '<tr><td><code>' . esc_html( $rule['source'] ) . '</code>';
			if ( $rule['is_regex'] ) {
				echo ' <span class="description">' . esc_html__( 'regex', 'geode' ) . '</span>';
			}
			if ( ! $rule['enabled'] ) {
				echo ' <span class="description">' . esc_html__( 'inactive', 'geode' ) . '</span>';
			}
			echo '</td><td>';
			if ( '' === $rule['target'] ) {
				echo '&mdash;';
			} elseif ( $rule['is_regex'] && preg_match( '/\$\d/', $rule['target'] ) ) {
				echo '<code>' . esc_html( $rule['target'] ) . '</code>';
			} else {
				echo '<a href="' . esc_url( Rules::absolute( $rule['target'] ) ) . '" target="_blank" rel="noopener noreferrer"><code>' . esc_html( $rule['target'] ) . '</code></a>';
			}
			echo '</td><td>' . (int) $rule['status'] . '</td><td>' . (int) $rule['hits'] . '</td>';
			echo '<td>' . esc_html( self::local_time( $rule['last_hit'] ) ) . '</td><td>' . esc_html( $rule['note'] ) . '</td><td style="white-space:nowrap">';
			echo '<a class="button button-small" href="' . esc_url( self::url( array( 'tab' => 'redirects', 'edit' => $rule['id'] ) ) . '#geode-redirect-form' ) . '">' . esc_html__( 'Edit', 'geode' ) . '</a> ';
			self::post_button( 'delete', array( 'id' => $rule['id'] ), 'geode_redirects_delete_' . $rule['id'], __( 'Delete', 'geode' ), __( 'Delete this redirect?', 'geode' ) );
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		self::pagination( $paged, (int) $result['pages'] );
	}

	private static function tab_404(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- list filters only.
		$search  = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$paged   = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		$orderby = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'hits';
		// phpcs:enable
		if ( ! Settings::get( 'redirects', 'log_404', true ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The 404 log is switched off in the settings.', 'geode' ) . '</p></div>';
		}
		echo '<p>' . esc_html(
			sprintf(
				/* translators: 1: days, 2: maximum rows */
				__( 'Addresses that answered with "not found", one row per path. Rows not seen for %1$d days are removed daily, at most %2$d rows are kept. Images, scripts and other files are not logged, IP addresses are never stored.', 'geode' ),
				NotFoundLog::MAX_AGE_DAYS,
				NotFoundLog::max_rows()
			)
		) . '</p>';

		self::render_link_check();

		$result = NotFoundLog::query(
			array(
				'search'   => $search,
				'page'     => $paged,
				'per_page' => self::PER_PAGE,
				'orderby'  => $orderby,
			)
		);
		echo '<h2>' . esc_html__( '404 log', 'geode' ) . '</h2>';
		self::search_form( '404', $search );
		if ( $result['total'] ) {
			echo '<p>';
			self::post_button( 'log_clear', array(), 'geode_redirects_log_clear', __( 'Clear log', 'geode' ), __( 'Delete all entries of the 404 log?', 'geode' ) );
			echo '</p>';
		}

		echo '<table class="widefat striped"><thead><tr>';
		$columns = array(
			'path'          => __( 'Path', 'geode' ),
			'hits'          => __( 'Hits', 'geode' ),
			'first_seen'    => __( 'First seen', 'geode' ),
			'last_seen'     => __( 'Last seen', 'geode' ),
			'last_referrer' => __( 'Last referrer', 'geode' ),
			'actions'       => '',
		);
		foreach ( $columns as $key => $label ) {
			if ( in_array( $key, array( 'path', 'hits', 'last_seen' ), true ) ) {
				$label = '<a href="' . esc_url( self::url( array( 'tab' => '404', 'orderby' => $key, 's' => $search ) ) ) . '">' . esc_html( $label ) . '</a>';
			} else {
				$label = esc_html( $label );
			}
			echo '<th scope="col">' . $label . '</th>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		}
		echo '</tr></thead><tbody>';
		if ( ! $result['items'] ) {
			echo '<tr><td colspan="6">' . esc_html__( 'No entries.', 'geode' ) . '</td></tr>';
		}
		foreach ( $result['items'] as $row ) {
			list( $only, $query ) = Rules::split( $row['path'] );
			$match                = Matcher::match( $only, $query );
			echo '<tr><td><code>' . esc_html( $row['path'] ) . '</code>';
			if ( $match ) {
				/* translators: %d: redirect id */
				echo ' <span class="description">' . esc_html( sprintf( __( 'now redirected (#%d)', 'geode' ), $match['rule']['id'] ) ) . '</span>';
			}
			echo '</td><td>' . (int) $row['hits'] . '</td><td>' . esc_html( self::local_time( $row['first_seen'] ) ) . '</td><td>' . esc_html( self::local_time( $row['last_seen'] ) ) . '</td><td>';
			echo '' !== $row['last_referrer'] ? '<code>' . esc_html( $row['last_referrer'] ) . '</code>' : '&mdash;';
			echo '</td><td style="white-space:nowrap">';
			if ( ! $match ) {
				echo '<a class="button button-small" href="' . esc_url( self::url( array( 'tab' => 'redirects', 'source' => $row['path'] ) ) . '#geode-redirect-form' ) . '">' . esc_html__( 'Create redirect', 'geode' ) . '</a> ';
			}
			self::post_button( 'log_delete', array( 'id' => $row['id'] ), 'geode_redirects_log_delete_' . $row['id'], __( 'Delete', 'geode' ), '' );
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		self::pagination( $paged, (int) $result['pages'] );
	}

	/** Box "Check internal links" above the 404 log: button, progress, result of the last check. */
	private static function render_link_check(): void {
		$summary = LinkCheck::summary( LinkCheck::state() );
		echo '<div class="geode-linkcheck" style="background:#fff;border:1px solid #dcdcde;padding:12px 16px;margin:0 0 20px;max-width:1100px">';
		echo '<h2 style="margin-top:0">' . esc_html__( 'Check internal links', 'geode' ) . '</h2>';
		echo '<p>' . esc_html__( 'Fetches every published page of this website, collects all links to your own domain and tests each address once. Broken links are listed with the pages they appear on and are added to the 404 log below, so you can create a redirect or fix the link.', 'geode' ) . '</p>';
		/* translators: 1: checked pages, 2: all pages, 3: tested links */
		$progress = __( 'Checked %1$d of %2$d pages, %3$d links tested.', 'geode' );
		// The button is run by assets/admin.js (admin-ajax, one batch of pages per request).
		echo '<p><button type="button" class="button button-primary" id="geode-linkcheck-start" data-ajax="' . esc_url( admin_url( 'admin-ajax.php' ) ) . '" data-nonce="' . esc_attr( wp_create_nonce( LinkCheck::ACTION ) ) . '"'
			. ' data-l-progress="' . esc_attr( $progress ) . '" data-l-error="' . esc_attr__( 'The check stopped. Reload the page and start again.', 'geode' ) . '">'
			. esc_html__( 'Check internal links', 'geode' ) . '</button> <span id="geode-linkcheck-progress" class="description" role="status"></span></p>';

		if ( 'running' === $summary['status'] ) {
			/* translators: 1: checked pages, 2: all pages */
			echo '<p class="description">' . esc_html( sprintf( __( 'An unfinished check stopped after %1$d of %2$d pages. Start it again to get a complete result.', 'geode' ), $summary['pages_done'], $summary['pages_total'] ) ) . '</p>';
		} elseif ( 'done' === $summary['status'] ) {
			echo '<p><strong>' . esc_html(
				sprintf(
					/* translators: 1: date and time, 2: pages, 3: links, 4: broken links, 5: links through a redirect */
					__( 'Last check %1$s: %2$d pages, %3$d links, %4$d broken, %5$d through a redirect.', 'geode' ),
					wp_date( (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' ), $summary['finished'] ),
					$summary['pages_done'],
					$summary['links'],
					count( $summary['broken'] ),
					count( $summary['redirected'] )
				)
			) . '</strong></p>';
			self::link_table( $summary['broken'], __( 'Broken links', 'geode' ), true );
			self::link_table( $summary['redirected'], __( 'Links through a redirect', 'geode' ), false );
			if ( $summary['page_errors'] ) {
				echo '<h3>' . esc_html__( 'Pages that could not be fetched', 'geode' ) . '</h3><ul style="list-style:disc;padding-left:20px">';
				foreach ( $summary['page_errors'] as $error ) {
					$status = $error['status'] ? (string) $error['status'] : (string) $error['error'];
					echo '<li><a href="' . esc_url( $error['url'] ) . '" target="_blank" rel="noopener">' . esc_html( $error['url'] ) . '</a> (' . esc_html( $status ) . ')</li>';
				}
				echo '</ul>';
			}
		}
		echo '</div>';
	}

	/** @param array $rows Rows of LinkCheck::summary(). */
	private static function link_table( array $rows, string $heading, bool $broken ): void {
		echo '<h3>' . esc_html( $heading ) . '</h3>';
		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'None.', 'geode' ) . '</p>';
			return;
		}
		if ( ! $broken ) {
			echo '<p class="description">' . esc_html__( 'These links work, but take a detour through a redirect. Change them to the final address in the content.', 'geode' ) . '</p>';
		}
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Link target', 'geode' ) . '</th><th>' . esc_html__( 'Status', 'geode' ) . '</th><th>' . esc_html__( 'Found on', 'geode' ) . '</th><th></th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$path   = (string) Rules::internal_path( $row['url'] );
			$status = $row['status'] ? (string) $row['status'] : __( 'not reachable', 'geode' );
			echo '<tr><td><code>' . esc_html( $path ) . '</code>';
			if ( ! $broken && '' !== $row['location'] ) {
				echo '<br />&rarr; <code>' . esc_html( $row['location'] ) . '</code>';
			}
			echo '</td><td>' . esc_html( $status ) . '</td><td>';
			$links = array();
			foreach ( $row['found_on'] as $page ) {
				$edit    = get_edit_post_link( $page['post_id'] );
				$links[] = '<a href="' . esc_url( $edit ? $edit : $page['url'] ) . '">' . esc_html( '' !== $page['title'] ? $page['title'] : '#' . $page['post_id'] ) . '</a>';
			}
			echo implode( ', ', $links ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
			if ( count( $row['found_on'] ) < $row['count'] ) {
				/* translators: %d: number of pages */
				echo ' <span class="description">' . esc_html( sprintf( __( '(%d pages in total)', 'geode' ), $row['count'] ) ) . '</span>';
			}
			echo '</td><td style="white-space:nowrap">';
			list( $only_path, $query ) = Rules::split( $path );
			if ( $broken && in_array( (int) $row['status'], array( 404, 410 ), true ) && ! Matcher::match( $only_path, $query ) ) {
				echo '<a class="button button-small" href="' . esc_url( self::url( array( 'tab' => 'redirects', 'source' => $path ) ) . '#geode-redirect-form' ) . '">' . esc_html__( 'Create redirect', 'geode' ) . '</a>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}

	private static function tab_import(): void {
		$pending = self::pending_import();
		if ( $pending && isset( $_GET['preview'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			self::render_preview( $pending );
			return;
		}

		echo '<h2>' . esc_html__( 'Export', 'geode' ) . '</h2>';
		echo '<p>' . esc_html__( 'All active redirects as a CSV file with the columns source, target, status, regex.', 'geode' ) . '</p>';
		echo '<p>';
		self::post_button( 'export', array(), 'geode_redirects_export', __( 'Download CSV', 'geode' ), '', 'button' );
		echo '</p>';

		echo '<h2>' . esc_html__( 'Import a CSV file', 'geode' ) . '</h2>';
		echo '<p>' . esc_html__( 'Columns: source, target, status, regex. A header row is optional, comma or semicolon both work. Status defaults to 301, regex to no. Example: /old-page/,/new-page/,301,0', 'geode' ) . '</p>';
		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'geode_redirects_import_preview' );
		echo '<input type="hidden" name="action" value="geode_redirects_import_preview" /><input type="hidden" name="import_source" value="csv" />';
		echo '<p><input type="file" name="geode_csv" accept=".csv,text/csv" required /></p>';
		self::on_existing_field();
		submit_button( __( 'Preview import', 'geode' ), 'secondary', 'submit', false );
		echo '</form>';

		echo '<h2>' . esc_html__( 'Import from the plugin "Redirection"', 'geode' ) . '</h2>';
		if ( Importer::redirection_available() ) {
			echo '<p>' . esc_html__( 'Rules with the condition "URL only": redirects (301, 302, 307, 308) and 410. Inactive rules and rules in inactive groups are imported as inactive.', 'geode' ) . '</p>';
			self::import_source_form( 'redirection' );
		} else {
			echo '<p class="description">' . esc_html__( 'No data of "Redirection" found on this website.', 'geode' ) . '</p>';
		}

		echo '<h2>' . esc_html__( 'Import from Yoast SEO Premium', 'geode' ) . '</h2>';
		if ( Importer::yoast_available() ) {
			echo '<p>' . esc_html__( 'Plain and regex redirects with their status codes (301, 302, 307, 410, 451).', 'geode' ) . '</p>';
			self::import_source_form( 'yoast' );
		} else {
			echo '<p class="description">' . esc_html__( 'No Yoast SEO Premium redirects found on this website.', 'geode' ) . '</p>';
		}
	}

	private static function import_source_form( string $source ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'geode_redirects_import_preview' );
		echo '<input type="hidden" name="action" value="geode_redirects_import_preview" /><input type="hidden" name="import_source" value="' . esc_attr( $source ) . '" />';
		self::on_existing_field();
		submit_button( __( 'Preview import', 'geode' ), 'secondary', 'submit', false );
		echo '</form>';
	}

	private static function on_existing_field(): void {
		echo '<p><label>' . esc_html__( 'If a redirect for the same source exists:', 'geode' ) . ' <select name="on_existing">';
		echo '<option value="update">' . esc_html__( 'update it', 'geode' ) . '</option>';
		echo '<option value="skip">' . esc_html__( 'keep it, skip the imported one', 'geode' ) . '</option>';
		echo '</select></label></p>';
	}

	private static function render_preview( array $pending ): void {
		$planner = new Planner();
		$report  = $planner->plan( $pending['items'], array( 'on_existing' => $pending['on_existing'] ) );
		$summary = Planner::summarize( $report );
		$sources = Importer::sources();

		/* translators: %s: import source */
		echo '<h2>' . esc_html( sprintf( __( 'Preview: import from %s', 'geode' ), $sources[ $pending['source'] ] ?? $pending['source'] ) ) . '</h2>';
		echo '<p>' . esc_html(
			sprintf(
				/* translators: 1: new, 2: updated, 3: unchanged, 4: skipped, 5: errors, 6: bent redirects */
				__( '%1$d new, %2$d updated, %3$d unchanged, %4$d skipped, %5$d with errors. %6$d existing redirects will be pointed directly to their new final target.', 'geode' ),
				$summary['create'],
				$summary['update'],
				$summary['unchanged'],
				$summary['skip'],
				$summary['error'],
				$summary['chain_updates']
			)
		) . '</p>';

		if ( ! empty( $pending['skipped'] ) ) {
			echo '<details><summary>' . esc_html(
				sprintf(
					/* translators: %d: number of entries */
					_n( '%d entry of the source cannot be imported', '%d entries of the source cannot be imported', count( $pending['skipped'] ), 'geode' ),
					count( $pending['skipped'] )
				)
			) . '</summary><ul style="list-style:disc;padding-left:20px">';
			foreach ( array_slice( $pending['skipped'], 0, 100 ) as $line ) {
				echo '<li>' . esc_html( (string) $line ) . '</li>';
			}
			echo '</ul></details>';
		}

		$labels = array(
			'create'    => __( 'new', 'geode' ),
			'update'    => __( 'update', 'geode' ),
			'unchanged' => __( 'unchanged', 'geode' ),
			'skip'      => __( 'skipped', 'geode' ),
			'error'     => __( 'error', 'geode' ),
		);
		echo '<table class="widefat striped" style="margin-top:12px"><thead><tr><th>#</th><th>' . esc_html__( 'Action', 'geode' ) . '</th><th>' . esc_html__( 'Source', 'geode' ) . '</th><th>' . esc_html__( 'Target', 'geode' ) . '</th><th>' . esc_html__( 'Status', 'geode' ) . '</th><th>' . esc_html__( 'Messages', 'geode' ) . '</th></tr></thead><tbody>';
		foreach ( array_slice( $report, 0, self::PREVIEW ) as $item ) {
			$after = $item['after'] ?? ( $item['before'] ?? null );
			$input = $pending['items'][ $item['index'] ] ?? array();
			echo '<tr><td>' . (int) ( $item['index'] + 1 ) . '</td><td>' . esc_html( $labels[ $item['action'] ] ?? $item['action'] ) . '</td>';
			echo '<td><code>' . esc_html( $after ? $after['source'] : (string) ( $input['source'] ?? '' ) ) . '</code>' . ( ! empty( $input['regex'] ) ? ' <span class="description">regex</span>' : '' ) . '</td>';
			echo '<td><code>' . esc_html( $after ? $after['target'] : (string) ( $input['target'] ?? '' ) ) . '</code></td>';
			echo '<td>' . (int) ( $after ? $after['status'] : ( $input['status'] ?? 0 ) ) . '</td><td>';
			$messages = array();
			if ( ! empty( $item['error'] ) ) {
				$messages[] = $item['error'];
			}
			foreach ( $item['warnings'] as $warning ) {
				$messages[] = $warning;
			}
			foreach ( $item['chain_updates'] as $change ) {
				/* translators: 1: source, 2: old target, 3: new target */
				$messages[] = sprintf( __( '%1$s: target %2$s becomes %3$s', 'geode' ), $change['source'], $change['target_before'], $change['target_after'] );
			}
			echo esc_html( implode( ' | ', $messages ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
		if ( count( $report ) > self::PREVIEW ) {
			/* translators: 1: shown rows, 2: total rows */
			echo '<p class="description">' . esc_html( sprintf( __( 'Showing the first %1$d of %2$d rows.', 'geode' ), self::PREVIEW, count( $report ) ) ) . '</p>';
		}

		echo '<p>';
		if ( $planner->has_changes() ) {
			self::post_button( 'import_run', array( 'token' => $pending['token'] ), 'geode_redirects_import_run', __( 'Import now', 'geode' ), '', 'button button-primary' );
			echo ' ';
		}
		self::post_button( 'import_cancel', array(), 'geode_redirects_import_cancel', __( 'Cancel', 'geode' ), '', 'button' );
		echo '</p>';
	}

	/* -------------------------------------------------------------- handlers */

	public static function handle_save(): void {
		self::guard();
		check_admin_referer( 'geode_redirects_save' );
		$id   = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		$item = array(
			// Source and target keep their characters (paths, regular expressions, URLs): control characters are
			// removed here, Planner::plan() validates both fully (Rules::clean_source(), Rules::clean_target()).
			'source'  => Rules::strip_controls( self::posted_text( 'source' ) ),
			'target'  => Rules::strip_controls( self::posted_text( 'target' ) ),
			'status'  => absint( self::posted_text( 'status' ) ),
			'regex'   => Rules::truthy( sanitize_key( self::posted_text( 'regex' ) ) ),
			'enabled' => Rules::truthy( sanitize_key( self::posted_text( 'enabled' ) ) ),
			'note'    => sanitize_text_field( self::posted_text( 'note' ) ),
		);
		if ( $id ) {
			$item['id'] = $id;
		}

		$planner = new Planner();
		$report  = $planner->plan( array( $item ) );
		$result  = $report[0];
		if ( 'error' === $result['action'] ) {
			self::flash( 'error', (string) $result['error'], array( 'id' => $id ) + $item );
			self::back( array( 'tab' => 'redirects', 'edit' => $id ? $id : null ) );
		}
		if ( 'unchanged' === $result['action'] ) {
			self::flash( 'info', __( 'Nothing changed.', 'geode' ) );
		} else {
			$planner->apply( 'ui' );
			self::flash( 'success', 'create' === $result['action'] ? __( 'Redirect added.', 'geode' ) : __( 'Redirect updated.', 'geode' ) );
		}
		foreach ( $result['warnings'] as $warning ) {
			self::flash( 'warning', $warning );
		}
		if ( $result['chain_updates'] ) {
			$count = count( $result['chain_updates'] );
			/* translators: %d: number of redirects */
			self::flash( 'info', sprintf( _n( '%d redirect that pointed to the source now points directly to the new target.', '%d redirects that pointed to the source now point directly to the new target.', $count, 'geode' ), $count ) );
		}
		self::back( array( 'tab' => 'redirects' ) );
	}

	public static function handle_delete(): void {
		self::guard();
		// The nonce belongs to this one redirect (action name with its id), as WordPress does it for posts.
		check_admin_referer( 'geode_redirects_delete_' . ( isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0 ) );
		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		if ( Repository::delete( $id, 'ui' ) ) {
			Index::rebuild();
			self::flash( 'success', __( 'Redirect deleted.', 'geode' ) );
		} else {
			self::flash( 'error', __( 'The redirect could not be deleted.', 'geode' ) );
		}
		self::back( array( 'tab' => 'redirects' ) );
	}

	public static function handle_log_delete(): void {
		self::guard();
		check_admin_referer( 'geode_redirects_log_delete_' . ( isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0 ) );
		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		NotFoundLog::delete( $id );
		self::back( array( 'tab' => '404' ) );
	}

	public static function handle_log_clear(): void {
		self::guard();
		check_admin_referer( 'geode_redirects_log_clear' );
		NotFoundLog::clear();
		self::flash( 'success', __( 'The 404 log was cleared.', 'geode' ) );
		self::back( array( 'tab' => '404' ) );
	}

	public static function handle_export(): void {
		self::guard();
		check_admin_referer( 'geode_redirects_export' );
		Importer::export_csv();
		exit;
	}

	public static function handle_import_preview(): void {
		self::guard();
		check_admin_referer( 'geode_redirects_import_preview' );
		$source      = isset( $_POST['import_source'] ) ? sanitize_key( wp_unslash( $_POST['import_source'] ) ) : '';
		$on_existing = isset( $_POST['on_existing'] ) && 'skip' === sanitize_key( wp_unslash( $_POST['on_existing'] ) ) ? 'skip' : 'update';
		switch ( $source ) {
			case 'csv':
				$data = self::read_upload();
				break;
			case 'redirection':
				$data = Importer::from_redirection();
				break;
			case 'yoast':
				$data = Importer::from_yoast();
				break;
			default:
				$data = new \WP_Error( 'geode_import_source', __( 'Unknown import source.', 'geode' ) );
		}
		if ( is_wp_error( $data ) ) {
			self::flash( 'error', $data->get_error_message() );
			self::back( array( 'tab' => 'import' ) );
		}
		if ( empty( $data['items'] ) ) {
			self::flash( 'warning', __( 'Nothing to import.', 'geode' ) );
			self::back( array( 'tab' => 'import' ) );
		}
		set_transient(
			self::import_key(),
			array(
				'source'      => $source,
				'on_existing' => $on_existing,
				'items'       => $data['items'],
				'skipped'     => $data['skipped'],
				'token'       => wp_generate_password( 20, false ),
			),
			HOUR_IN_SECONDS
		);
		self::back(
			array(
				'tab'     => 'import',
				'preview' => 1,
			)
		);
	}

	public static function handle_import_run(): void {
		self::guard();
		check_admin_referer( 'geode_redirects_import_run' );
		$pending = self::pending_import();
		$token   = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : '';
		if ( ! $pending || ! hash_equals( (string) $pending['token'], $token ) ) {
			self::flash( 'error', __( 'The preview has expired. Please start the import again.', 'geode' ) );
			self::back( array( 'tab' => 'import' ) );
		}
		delete_transient( self::import_key() );

		$planner = new Planner();
		$report  = $planner->plan( $pending['items'], array( 'on_existing' => $pending['on_existing'] ) );
		$summary = Planner::summarize( $report );
		$applied = $planner->has_changes() ? $planner->apply( 'import' ) : array( 'failed' => array() );
		self::flash(
			'success',
			sprintf(
				/* translators: 1: new, 2: updated, 3: unchanged, 4: skipped, 5: errors */
				__( 'Import finished: %1$d new, %2$d updated, %3$d unchanged, %4$d skipped, %5$d with errors. Every change is logged.', 'geode' ),
				$summary['create'] - count( $applied['failed'] ),
				$summary['update'],
				$summary['unchanged'],
				$summary['skip'],
				$summary['error'] + count( $applied['failed'] )
			)
		);
		self::back( array( 'tab' => 'redirects' ) );
	}

	public static function handle_import_cancel(): void {
		self::guard();
		check_admin_referer( 'geode_redirects_import_cancel' );
		delete_transient( self::import_key() );
		self::back( array( 'tab' => 'import' ) );
	}

	/**
	 * The uploaded CSV file (handle_import_preview()). Every value of the upload is sanitized when it is read;
	 * only the temporary file is read, it is never moved or kept.
	 *
	 * @return array|\WP_Error
	 */
	private static function read_upload() {
		check_admin_referer( 'geode_redirects_import_preview' );
		if ( ! isset( $_FILES['geode_csv'] ) || ! is_array( $_FILES['geode_csv'] ) ) {
			return new \WP_Error( 'geode_import_file', __( 'No file was uploaded.', 'geode' ) );
		}
		$error = isset( $_FILES['geode_csv']['error'] ) ? absint( $_FILES['geode_csv']['error'] ) : UPLOAD_ERR_NO_FILE;
		$tmp   = isset( $_FILES['geode_csv']['tmp_name'] ) ? sanitize_text_field( $_FILES['geode_csv']['tmp_name'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- temporary path set by PHP; unslashing would break Windows paths.
		$size  = isset( $_FILES['geode_csv']['size'] ) ? absint( $_FILES['geode_csv']['size'] ) : 0;
		$name  = isset( $_FILES['geode_csv']['name'] ) ? sanitize_file_name( wp_unslash( $_FILES['geode_csv']['name'] ) ) : '';
		if ( UPLOAD_ERR_OK !== $error ) {
			return new \WP_Error( 'geode_import_file', __( 'The upload failed.', 'geode' ) );
		}
		if ( '' === $tmp || ! is_uploaded_file( $tmp ) ) {
			return new \WP_Error( 'geode_import_file', __( 'The upload failed.', 'geode' ) );
		}
		if ( $size > 5 * MB_IN_BYTES ) {
			return new \WP_Error( 'geode_import_file', __( 'The file is larger than 5 MB.', 'geode' ) );
		}
		$check = wp_check_filetype( $name, array( 'csv' => 'text/csv', 'txt' => 'text/plain' ) );
		if ( empty( $check['ext'] ) ) {
			return new \WP_Error( 'geode_import_file', __( 'Please upload a .csv file.', 'geode' ) );
		}
		return Importer::from_csv( $tmp );
	}

	/* --------------------------------------------------------------- helpers */

	/** A string query argument (navigation, prefill, test box), control characters removed. */
	private static function query_arg( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput -- read-only use, escaped on output.
		$value = isset( $_GET[ $key ] ) ? wp_unslash( $_GET[ $key ] ) : '';
		return is_string( $value ) ? trim( Rules::strip_controls( $value ) ) : '';
	}

	/** Capability check of every handler; each handler checks its own nonce right after it. */
	private static function guard(): void {
		if ( ! current_user_can( Installer::CAP_EDIT ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'geode' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * One text field of the redirect form (geode_redirect[...]): scalar only, unslashed, control characters removed.
	 * The caller narrows it further for its field (absint, sanitize_key, sanitize_text_field); the Planner validates
	 * source and target completely.
	 */
	private static function posted_text( string $key ): string {
		check_admin_referer( 'geode_redirects_save' );
		if ( ! isset( $_POST['geode_redirect'][ $key ] ) || ! is_scalar( $_POST['geode_redirect'][ $key ] ) ) {
			return '';
		}
		return Rules::strip_controls( (string) wp_unslash( $_POST['geode_redirect'][ $key ] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- control characters removed; source and target are paths or patterns, validated by the Planner.
	}

	private static function url( array $args = array() ): string {
		$args = array_filter(
			$args,
			static function ( $value ) {
				return null !== $value && '' !== $value;
			}
		);
		// add_query_arg() does not encode values; paths may contain spaces, "&" or "#".
		$args = array_map( 'rawurlencode', array_map( 'strval', $args ) );
		return add_query_arg( $args, admin_url( 'admin.php?page=' . self::SLUG ) );
	}

	private static function back( array $args ): void {
		wp_safe_redirect( self::url( $args ) );
		exit;
	}

	/** A small POST form with nonce (buttons that change data must never be plain links). */
	private static function post_button( string $action, array $fields, string $nonce, string $label, string $confirm, string $class = 'button button-small' ): void {
		// The question is asked by assets/admin.js before the form is sent.
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline"' . ( '' !== $confirm ? ' data-geode-confirm="' . esc_attr( $confirm ) . '"' : '' ) . '>';
		wp_nonce_field( $nonce );
		echo '<input type="hidden" name="action" value="' . esc_attr( 'geode_redirects_' . $action ) . '" />';
		foreach ( $fields as $name => $value ) {
			echo '<input type="hidden" name="' . esc_attr( (string) $name ) . '" value="' . esc_attr( (string) $value ) . '" />';
		}
		echo '<button type="submit" class="' . esc_attr( $class ) . '">' . esc_html( $label ) . '</button></form>';
	}

	private static function search_form( string $tab, string $search ): void {
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" style="margin:8px 0">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '" /><input type="hidden" name="tab" value="' . esc_attr( $tab ) . '" />';
		echo '<input type="search" name="s" value="' . esc_attr( $search ) . '" /> ';
		submit_button( __( 'Search', 'geode' ), 'secondary', '', false );
		echo '</form>';
	}

	private static function pagination( int $current, int $pages ): void {
		if ( $pages < 2 ) {
			return;
		}
		$links = paginate_links(
			array(
				'base'    => add_query_arg( 'paged', '%#%' ),
				'format'  => '',
				'current' => $current,
				'total'   => $pages,
			)
		);
		echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post( (string) $links ) . '</div></div>';
	}

	private static function local_time( ?string $gmt ): string {
		if ( empty( $gmt ) ) {
			return '';
		}
		return get_date_from_gmt( $gmt, get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) );
	}

	private static function import_key(): string {
		return 'geode_redirects_import_' . get_current_user_id();
	}

	private static function pending_import(): ?array {
		$data = get_transient( self::import_key() );
		return is_array( $data ) && isset( $data['items'], $data['token'] ) ? $data : null;
	}

	private static function flash_key(): string {
		return 'geode_redirects_flash_' . get_current_user_id();
	}

	private static function flash( string $type, string $message, ?array $old = null ): void {
		$data = get_transient( self::flash_key() );
		if ( ! is_array( $data ) ) {
			$data = array(
				'messages' => array(),
				'old'      => null,
			);
		}
		$data['messages'][] = array( $type, $message );
		if ( null !== $old ) {
			$data['old'] = $old;
		}
		set_transient( self::flash_key(), $data, 5 * MINUTE_IN_SECONDS );
	}

	private static function flash_notices(): void {
		$data = get_transient( self::flash_key() );
		if ( ! is_array( $data ) ) {
			return;
		}
		delete_transient( self::flash_key() );
		self::$old = is_array( $data['old'] ?? null ) ? $data['old'] : null;
		foreach ( (array) ( $data['messages'] ?? array() ) as $message ) {
			$type = in_array( $message[0], array( 'success', 'error', 'warning', 'info' ), true ) ? $message[0] : 'info';
			echo '<div class="notice notice-' . esc_attr( $type ) . '"><p>' . esc_html( (string) $message[1] ) . '</p></div>';
		}
	}
}
