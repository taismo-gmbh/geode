<?php
/**
 * Rank Math SEO module (hidden): GEODE has no Rank Math import yet (planned). Until then it warns when it finds
 * Rank Math data, so nobody deactivates Rank Math and loses titles and descriptions unnoticed.
 *
 * Rank Math data counts as found if the plugin is active, its option rank-math-options-titles exists or entries
 * have the meta rank_math_title or rank_math_description. The warning stands at the top of the GEODE overview and
 * as a point of the first steps (Tools), never on the dashboard or other screens. Rank Math data is only read.
 *
 * @package Geode
 */

namespace Geode\Modules\RankMath;

use Geode\Core\Installer;
use Geode\Core\Module;
use Geode\Core\Plugin;

defined( 'ABSPATH' ) || exit;

final class RankMath extends Module {

	const ID = 'rankmath';

	/** Plugin files of Rank Math SEO and Rank Math SEO PRO. */
	const PLUGINS = array( 'seo-by-rank-math/rank-math.php', 'seo-by-rank-math-pro/rank-math-pro.php' );

	/** Option with Rank Math's title and description templates. */
	const OPTION = 'rank-math-options-titles';

	/** Post meta with Rank Math's own title and description of an entry. */
	const META_KEYS = array( 'rank_math_title', 'rank_math_description' );

	/** @var array|null Result of data() for this request. */
	private static $data = null;

	public function id(): string {
		return self::ID;
	}

	public function label(): string {
		return __( 'Rank Math SEO', 'geode' );
	}

	public function description(): string {
		return __( 'Warns when Rank Math data exists that GEODE does not take over yet.', 'geode' );
	}

	/** Always on, no menu entry and no switch. */
	public function hidden(): bool {
		return true;
	}

	public function register(): void {
		if ( is_admin() ) {
			// Before the first steps (priority 10): the warning stays even when they are hidden.
			add_action( 'geode/overview/top', array( __CLASS__, 'render_overview_warning' ), 5 );
		}
	}

	/** Rank Math SEO (or PRO) is active on this site or in the network. */
	public static function plugin_active(): bool {
		if ( defined( 'RANK_MATH_VERSION' ) || class_exists( 'RankMath', false ) ) {
			return true;
		}
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		return (bool) array_intersect( self::PLUGINS, array_map( 'strval', $active ) );
	}

	/**
	 * Entries with their own title or description in Rank Math (one query, cached briefly). Trash, auto drafts,
	 * revisions and attachments (status inherit) do not count.
	 */
	public static function count_posts(): int {
		global $wpdb;
		$cached = wp_cache_get( 'rank_math_posts', 'geode' );
		if ( false !== $cached ) {
			return (int) $cached;
		}
		$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT pm.post_id) FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key IN (%s, %s) AND pm.meta_value <> '' AND p.post_status NOT IN ('trash', 'auto-draft', 'inherit')", self::META_KEYS[0], self::META_KEYS[1] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- counting entries across two meta keys has no API; cached below.
		wp_cache_set( 'rank_math_posts', $count, 'geode', 5 * MINUTE_IN_SECONDS );
		return $count;
	}

	/**
	 * What GEODE knows about Rank Math on this site.
	 *
	 * @return array{found:bool,active:bool,option:bool,posts:int}
	 */
	public static function data(): array {
		if ( null === self::$data ) {
			$active     = self::plugin_active();
			$option     = false !== get_option( self::OPTION, false );
			$posts      = self::count_posts();
			self::$data = array(
				'found'  => $active || $option || $posts > 0,
				'active' => $active,
				'option' => $option,
				'posts'  => $posts,
			);
		}
		return self::$data;
	}

	/** Forget the result of data() (tests, after changes in the same request). */
	public static function reset(): void {
		self::$data = null;
		wp_cache_delete( 'rank_math_posts', 'geode' );
	}

	/** One sentence about what was found: active or not, number of entries with own values. */
	public static function summary( array $data ): string {
		$parts   = array();
		$parts[] = $data['active']
			? __( 'Rank Math SEO is active.', 'geode' )
			: __( 'Rank Math SEO is not active, but its data is still in the database.', 'geode' );
		if ( $data['posts'] > 0 ) {
			/* translators: %d: number of entries */
			$parts[] = sprintf( _n( '%d entry has its own title or description in Rank Math.', '%d entries have their own title or description in Rank Math.', (int) $data['posts'], 'geode' ), (int) $data['posts'] );
		} else {
			$parts[] = __( 'No entry has its own title or description in Rank Math; its templates are not taken over either.', 'geode' );
		}
		return implode( ' ', $parts );
	}

	/** Where to check titles and descriptions: bulk editing of the module "Titles & meta", else the overview. */
	public static function check_url(): string {
		return Plugin::instance()->is_active( 'meta' ) ? admin_url( 'admin.php?page=geode-meta&tab=bulk' ) : admin_url( 'admin.php?page=geode' );
	}

	/** Point of the first steps (Tools > First steps and the overview), or null if no Rank Math data exists. */
	public static function checklist_item(): ?array {
		$data = self::data();
		if ( ! $data['found'] ) {
			return null;
		}
		return array(
			'status' => $data['active'] ? 'bad' : 'ok',
			'label'  => __( 'Data from Rank Math SEO: not taken over', 'geode' ),
			'text'   => self::summary( $data ) . ' ' . __( 'GEODE does not take over titles and descriptions from Rank Math yet. Check them and enter important ones in GEODE before you deactivate Rank Math.', 'geode' ),
			'link'   => self::check_url(),
		);
	}

	/** Warning at the top of the GEODE overview while Rank Math data exists. */
	public static function render_overview_warning(): void {
		if ( ! current_user_can( Installer::CAP_MANAGE ) ) {
			return;
		}
		$data = self::data();
		if ( ! $data['found'] ) {
			return;
		}
		echo '<div class="notice notice-warning inline geode-rank-math-warning" id="geode-rank-math-warning" data-entries="' . (int) $data['posts'] . '">';
		echo '<p><strong>' . esc_html__( 'Rank Math data found: titles and descriptions are not taken over', 'geode' ) . '</strong></p>';
		echo '<p>' . esc_html( self::summary( $data ) ) . '</p>';
		echo '<p>' . esc_html__( 'GEODE cannot import data from Rank Math yet; an import is planned. Without Rank Math these entries get the GEODE templates instead of the titles and descriptions written in Rank Math. Check them and enter important ones in GEODE before you deactivate Rank Math. Rank Math data stays untouched.', 'geode' ) . '</p>';
		echo '<p><a class="button" href="' . esc_url( self::check_url() ) . '">' . esc_html__( 'Check titles and descriptions', 'geode' ) . '</a></p>';
		echo '</div>';
	}
}
