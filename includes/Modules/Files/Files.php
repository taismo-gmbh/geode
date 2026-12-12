<?php
/**
 * Files module: robots.txt (edited as one text, like Yoast's file editor), llms.txt (dynamic) and optional,
 * experimental Markdown versions of pages. All served virtually. The only file operation: on explicit request,
 * an existing physical robots.txt is deleted so the edited text can take effect. Its content is kept before in the
 * option geode_robots_backup (not autoloaded) and can be loaded into the editor again.
 *
 * @package Geode
 */

namespace Geode\Modules\Files;

use Geode\Admin\Admin;
use Geode\Core\Installer;
use Geode\Core\Module;
use Geode\Core\Settings;
use Geode\Core\Store;
use Geode\Modules\Sitemaps\Cache;
use Geode\Modules\Sitemaps\Indexability;
use Geode\Modules\Sitemaps\Site;

defined( 'ABSPATH' ) || exit;

final class Files extends Module {

	const ID = 'files';

	/**
	 * Google-Extended: listed as training crawler, but Google also uses it for grounding answers in Gemini. Not part of
	 * the button "Block AI training crawlers" (1.4.0), still blockable with its own switch.
	 */
	const GROUNDING = 'google_extended';

	/** Option with the content of a replaced physical robots.txt: array( 'time' => int, 'content' => string ). */
	const ROBOTS_BACKUP_OPT = 'geode_robots_backup';

	/** Largest robots.txt kept as backup (Google reads 500 KiB at most). */
	const ROBOTS_BACKUP_MAX = 512000;

	public function id(): string {
		return self::ID;
	}

	public function label(): string {
		return __( 'robots.txt & llms.txt', 'geode' );
	}

	public function description(): string {
		return __( 'Edit your robots.txt, get a dynamic llms.txt for AI systems and optional Markdown versions of your pages.', 'geode' );
	}

	public function register(): void {
		if ( is_admin() ) {
			add_action( 'geode/settings_saved', array( __CLASS__, 'after_save' ) );
		}
		add_filter( 'robots_txt', array( $this, 'filter_robots' ), 99, 2 );
		add_action( 'parse_request', array( $this, 'serve_llms' ), 1 );
		Cache::watch( Llms::GROUP );
		if ( (bool) $this->setting( 'markdown', false ) ) {
			add_action( 'template_redirect', array( Markdown::class, 'serve' ), 20 );
			add_action( 'geode/head', array( $this, 'markdown_link' ) );
		}
	}

	/**
	 * AI crawlers with their robots.txt token. Type: search (answers with sources), user (fetches
	 * on a user's request) or training (collects content for model training).
	 *
	 * @return array<string,array<string,string>>
	 */
	public static function ai_bots(): array {
		return array(
			'oai_searchbot'      => array( 'agent' => 'OAI-SearchBot', 'operator' => 'OpenAI', 'type' => 'search' ),
			'chatgpt_user'       => array( 'agent' => 'ChatGPT-User', 'operator' => 'OpenAI', 'type' => 'user' ),
			'perplexitybot'      => array( 'agent' => 'PerplexityBot', 'operator' => 'Perplexity', 'type' => 'search' ),
			'perplexity_user'    => array( 'agent' => 'Perplexity-User', 'operator' => 'Perplexity', 'type' => 'user' ),
			'claude_searchbot'   => array( 'agent' => 'Claude-SearchBot', 'operator' => 'Anthropic', 'type' => 'search' ),
			'claude_user'        => array( 'agent' => 'Claude-User', 'operator' => 'Anthropic', 'type' => 'user' ),
			'gptbot'             => array( 'agent' => 'GPTBot', 'operator' => 'OpenAI', 'type' => 'training' ),
			'claudebot'          => array( 'agent' => 'ClaudeBot', 'operator' => 'Anthropic', 'type' => 'training' ),
			'google_extended'    => array( 'agent' => 'Google-Extended', 'operator' => 'Google', 'type' => 'training' ),
			'applebot_extended'  => array( 'agent' => 'Applebot-Extended', 'operator' => 'Apple', 'type' => 'training' ),
			'ccbot'              => array( 'agent' => 'CCBot', 'operator' => 'Common Crawl', 'type' => 'training' ),
			'bytespider'         => array( 'agent' => 'Bytespider', 'operator' => 'ByteDance', 'type' => 'training' ),
			'meta_externalagent' => array( 'agent' => 'meta-externalagent', 'operator' => 'Meta', 'type' => 'training' ),
		);
	}

	/* ------------------------------------------------------------------
	 * Frontend
	 * ------------------------------------------------------------------ */

	public function filter_robots( $output, $public ): string {
		return Robots::build( (string) $output, (bool) $public );
	}

	/** @param \WP $wp */
	public function serve_llms( $wp ): void {
		if ( ! $wp instanceof \WP || 'llms.txt' !== trim( (string) $wp->request, '/' ) ) {
			return;
		}
		$text = Llms::content();
		if ( ! headers_sent() ) {
			status_header( 200 );
			header( 'Content-Type: text/plain; charset=utf-8' );
			header( 'X-Content-Type-Options: nosniff' );
		}
		echo $text; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plain text response, not HTML.
		exit;
	}

	/** On geode/head: announce the Markdown version of an indexable single page. */
	public function markdown_link(): void {
		if ( ! is_singular() ) {
			return;
		}
		$post = get_queried_object();
		if ( ! $post instanceof \WP_Post || ! Indexability::post_is_indexable( $post ) ) {
			return;
		}
		echo '<link rel="alternate" type="text/markdown" href="' . esc_url( Markdown::url( $post ) ) . '" />' . "\n";
	}

	/* ------------------------------------------------------------------
	 * Settings
	 * ------------------------------------------------------------------ */

	public function settings_fields(): array {
		$fields = array(
			array(
				'key'         => 'robots_mode',
				'label'       => __( 'robots.txt mode', 'geode' ),
				'type'        => 'select',
				'options'     => array(
					'default' => __( 'WordPress default plus additions', 'geode' ),
					'custom'  => __( 'Own text', 'geode' ),
				),
				'default'     => 'default',
				'description' => __( 'The AI crawler switches and the Sitemap line are added in both modes.', 'geode' ),
			),
			array(
				'key'         => 'robots_extra',
				'label'       => __( 'Additional robots.txt lines', 'geode' ),
				'type'        => 'raw',
				'default'     => '',
				'description' => __( 'Mode "WordPress default plus additions": appended after the WordPress rules.', 'geode' ),
			),
			array(
				'key'         => 'robots_custom',
				'label'       => __( 'Own robots.txt', 'geode' ),
				'type'        => 'raw',
				'default'     => '',
				'description' => __( 'Mode "Own text": replaces everything WordPress and other plugins would print. Empty: the WordPress default is used.', 'geode' ),
			),
		);

		foreach ( self::ai_bots() as $slug => $bot ) {
			if ( 'training' === $bot['type'] ) {
				/* translators: %s: crawler name */
				$label = sprintf( __( 'AI training: %s', 'geode' ), $bot['agent'] );
				/* translators: %s: company */
				$help = sprintf( __( 'Operated by %s. Collects content to train AI models. Blocking it does not change your rankings in search engines.', 'geode' ), $bot['operator'] );
				if ( self::GROUNDING === $slug ) {
					$help = self::google_extended_hint();
				}
			} elseif ( 'user' === $bot['type'] ) {
				/* translators: %s: crawler name */
				$label = sprintf( __( 'AI search: %s', 'geode' ), $bot['agent'] );
				/* translators: %s: company */
				$help = sprintf( __( 'Operated by %s. Fetches a page when a person asks the assistant about it. Requests started by users may not always follow robots.txt.', 'geode' ), $bot['operator'] );
			} else {
				/* translators: %s: crawler name */
				$label = sprintf( __( 'AI search: %s', 'geode' ), $bot['agent'] );
				/* translators: %s: company */
				$help = sprintf( __( 'Operated by %s. Finds pages to answer questions and cite sources in AI search. Blocking it can remove your pages from these answers.', 'geode' ), $bot['operator'] );
			}
			$fields[] = array(
				'key'         => 'bot_' . $slug,
				'label'       => $label,
				'type'        => 'select',
				'options'     => array(
					'allow' => __( 'Allow', 'geode' ),
					'block' => __( 'Block', 'geode' ),
				),
				'default'     => 'allow',
				'description' => $help,
			);
		}

		$fields[] = array(
			'key'         => 'llms_mode',
			'label'       => __( 'llms.txt mode', 'geode' ),
			'type'        => 'select',
			'options'     => array(
				'auto'   => __( 'Automatic', 'geode' ),
				'custom' => __( 'Own text', 'geode' ),
			),
			'default'     => 'auto',
			'description' => __( 'Automatic: name and description of your entity (structured data settings, else the tagline), then your pages grouped by page role. Pages with noindex, legal and utility pages are left out.', 'geode' ),
		);
		$fields[] = array(
			'key'         => 'llms_intro',
			'label'       => __( 'llms.txt introduction', 'geode' ),
			'type'        => 'textarea',
			'default'     => '',
			'description' => __( 'Optional. Markdown text after the description, e.g. what you offer and for whom.', 'geode' ),
		);
		$fields[] = array(
			'key'         => 'llms_outro',
			'label'       => __( 'llms.txt closing text', 'geode' ),
			'type'        => 'textarea',
			'default'     => '',
			'description' => __( 'Optional. Markdown text at the end.', 'geode' ),
		);
		$fields[] = array(
			'key'         => 'llms_limit',
			'label'       => __( 'Entries per section', 'geode' ),
			'type'        => 'number',
			'default'     => 25,
			'description' => __( 'Keep the file short: it is a briefing, not a sitemap. Articles show the newest first.', 'geode' ),
		);
		$fields[] = array(
			'key'         => 'llms_custom',
			'label'       => __( 'Own llms.txt', 'geode' ),
			'type'        => 'raw',
			'default'     => '',
			'description' => __( 'Mode "Own text": served as it is. Empty: the automatic version is used.', 'geode' ),
		);
		$fields[] = array(
			'key'         => 'markdown',
			'label'       => __( 'Markdown versions (experimental)', 'geode' ),
			'type'        => 'checkbox',
			'default'     => false,
			'description' => __( '<strong>Experimental, off by default.</strong> Adds ?format=markdown to every indexable page and links it in the head. Page builders and shortcodes may produce incomplete text, page caches may serve the HTML page instead, and no search engine is known to use these versions. Check a few pages after switching it on.', 'geode' ),
		);
		return $fields;
	}

	/** What blocking Google-Extended means (switch description on the robots.txt page and in the settings). */
	public static function google_extended_hint(): string {
		return __( 'Operated by Google. Not a crawler of its own: it decides whether Google may use your content for Gemini, for training and for grounding answers with Google Search. Blocking it can keep your pages out of Gemini answers; Google Search is not affected. For this reason it is not part of the button "Block AI training crawlers".', 'geode' );
	}

	/** @return string[] Problems that stop robots.txt or llms.txt from being served. */
	public static function notices(): array {
		return array_values( self::notices_by_key() );
	}

	/** @return array<string,string> robots_file|llms_file|subdir|plain|private => message */
	private static function notices_by_key(): array {
		$out = array();
		if ( Site::physical_file( 'robots.txt' ) ) {
			$out['robots_file'] = __( 'A robots.txt file exists on the server. The web server delivers it directly, so GEODE cannot serve its version until the file is replaced (option below the text).', 'geode' );
		}
		if ( Site::physical_file( 'llms.txt' ) ) {
			$out['llms_file'] = __( 'A real llms.txt file exists in the web root. The web server delivers it directly, so the llms.txt settings here have no effect. Rename or delete the file to use them.', 'geode' );
		}
		if ( ! Site::is_root_install() ) {
			$out['subdir'] = __( 'The site address contains a subdirectory. Crawlers only read robots.txt and llms.txt at the root of the domain, which WordPress does not serve here.', 'geode' );
		}
		if ( ! Site::pretty_permalinks() ) {
			$out['plain'] = __( 'Plain permalinks are active. Most web servers then do not pass /robots.txt and /llms.txt to WordPress. Choose another permalink structure under Settings > Permalinks.', 'geode' );
		}
		if ( ! get_option( 'blog_public' ) ) {
			$out['private'] = __( 'Search engines are discouraged from indexing this site (Settings > Reading). The Sitemap line is left out of robots.txt.', 'geode' );
		}
		return $out;
	}

	/**
	 * After the robots.txt form was saved (nonce and capability checked by Admin::handle_save()): replace a
	 * physical robots.txt if the user asked for it. Its content is saved in an option first (nothing is written to
	 * the site root), then the file is deleted; if the backup cannot be saved, the file stays.
	 */
	public static function after_save( string $module_id ): void {
		if ( self::ID !== $module_id || ! current_user_can( 'unfiltered_html' ) ) {
			return;
		}
		// Admin::handle_save() has checked the nonce already; checked again here, as this action may also run elsewhere.
		if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['_wpnonce'] ) ), 'geode_save' ) ) {
			return;
		}
		if ( empty( $_POST['geode_robots_replace_file'] ) ) {
			return;
		}
		$file = Site::home_path() . 'robots.txt';
		if ( ! file_exists( $file ) ) {
			return;
		}
		$error_key = 'geode_files_error_' . get_current_user_id();
		$content   = is_readable( $file ) ? file_get_contents( $file, false, null, 0, self::ROBOTS_BACKUP_MAX + 1 ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file, read only.
		if ( false === $content || strlen( $content ) > self::ROBOTS_BACKUP_MAX ) {
			set_transient( $error_key, __( 'The robots.txt file could not be read, so it was not replaced. Delete it by FTP to use this text.', 'geode' ), 300 );
			return;
		}
		$backup = array(
			'time'    => time(),
			'content' => Settings::sanitize_plain_text( $content ),
		);
		update_option( self::ROBOTS_BACKUP_OPT, $backup, false );
		if ( get_option( self::ROBOTS_BACKUP_OPT ) !== $backup ) {
			set_transient( $error_key, __( 'The backup of the robots.txt file could not be saved, so the file was not replaced.', 'geode' ), 300 );
			return;
		}
		wp_delete_file( $file );
		clearstatcache( true, $file );
		if ( file_exists( $file ) ) {
			set_transient( $error_key, __( 'The robots.txt file could not be deleted (missing write permission). Delete it by FTP.', 'geode' ), 300 );
		}
	}

	/* ------------------------------------------------------------------
	 * Admin page
	 * ------------------------------------------------------------------ */

	public function render_admin_page(): bool {
		if ( ! current_user_can( Installer::CAP_MANAGE ) ) {
			return true;
		}
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'robots'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- tab of a settings page, changes nothing.
		$tab  = in_array( $tab, array( 'robots', 'llms', 'markdown' ), true ) ? $tab : 'robots';
		$base = admin_url( 'admin.php?page=' . Admin::SLUG . '-' . self::ID );
		$tabs = array(
			'robots'   => 'robots.txt',
			'llms'     => 'llms.txt',
			'markdown' => __( 'Markdown versions', 'geode' ),
		);
		echo '<nav class="nav-tab-wrapper" style="margin-bottom:12px">';
		foreach ( $tabs as $id => $label ) {
			echo '<a href="' . esc_url( add_query_arg( 'tab', $id, $base ) ) . '" class="nav-tab' . ( $tab === $id ? ' nav-tab-active' : '' ) . '">' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';

		$relevant = array(
			'robots'   => array( 'robots_file', 'subdir', 'plain', 'private' ),
			'llms'     => array( 'llms_file', 'subdir', 'plain' ),
			'markdown' => array(),
		);
		foreach ( array_intersect_key( self::notices_by_key(), array_flip( $relevant[ $tab ] ) ) as $message ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( $message ) . '</p></div>';
		}
		$error = get_transient( 'geode_files_error_' . get_current_user_id() );
		if ( is_string( $error ) && '' !== $error ) {
			delete_transient( 'geode_files_error_' . get_current_user_id() );
			echo '<div class="notice notice-error inline"><p>' . esc_html( $error ) . '</p></div>';
		}

		if ( 'robots' === $tab ) {
			$this->render_robots_tab();
		} elseif ( 'llms' === $tab ) {
			$this->render_llms_tab();
		} else {
			$this->render_fields_form( array( 'markdown' ) );
		}
		return true;
	}

	/** robots.txt as one editable text, prefilled with what is served now (or the real file on the server). */
	private function render_robots_tab(): void {
		$url = home_url( '/robots.txt' );
		echo '<p>' . esc_html__( 'Your robots.txt as it is served at', 'geode' ) . ' <a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html( $url ) . '</a>. ';
		echo esc_html__( 'Edit and save. The Sitemap line is added automatically if it is missing; an empty field restores the WordPress default.', 'geode' ) . '</p>';
		$can_save = current_user_can( 'unfiltered_html' );
		if ( ! $can_save ) {
			echo '<p class="description">' . esc_html__( 'Only users who may post unfiltered HTML can save the robots.txt.', 'geode' ) . '</p>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'geode_save' );
		echo '<input type="hidden" name="action" value="geode_save" /><input type="hidden" name="geode_page" value="' . esc_attr( self::ID ) . '" />';
		echo '<input type="hidden" name="geode_settings[robots_mode]" value="custom" />';
		// Groups that only block AI crawlers completely are shown as switches below, not as text (Robots::split_ai_groups()).
		$split = Robots::split_ai_groups( Robots::editable() );
		echo '<textarea id="geode-robots" name="geode_settings[robots_custom]" rows="16" class="large-text code" spellcheck="false" style="max-width:900px"' . ( $can_save ? '' : ' readonly' ) . '>' . esc_textarea( $split['text'] ) . '</textarea>';
		if ( Site::physical_file( 'robots.txt' ) ) {
			echo '<p><label><input type="checkbox" name="geode_robots_replace_file" value="1" checked="checked" /> ' . esc_html__( 'Replace the robots.txt file on the server with this text (the file is deleted, its content is kept as a backup in the database).', 'geode' ) . '</label></p>';
		}
		$backup = get_option( self::ROBOTS_BACKUP_OPT );
		if ( is_array( $backup ) && isset( $backup['content'], $backup['time'] ) ) {
			$when = get_date_from_gmt( gmdate( 'Y-m-d H:i:s', (int) $backup['time'] ), get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) );
			/* translators: %s: date and time */
			echo '<details style="max-width:900px;margin-top:8px"><summary style="cursor:pointer">' . esc_html( sprintf( __( 'Backup of the former robots.txt file (replaced on %s)', 'geode' ), $when ) ) . '</summary>';
			echo '<textarea id="geode-robots-backup" rows="8" class="large-text code" readonly="readonly" style="max-width:900px">' . esc_textarea( (string) $backup['content'] ) . '</textarea>';
			if ( $can_save ) {
				echo '<p><button type="button" class="button geode-robots-restore">' . esc_html__( 'Load the backup into the editor', 'geode' ) . '</button> <span class="description">' . esc_html__( 'Then save to serve it.', 'geode' ) . '</span></p>';
			}
			echo '</details>';
		}

		$this->render_bot_switches( $split['slugs'], $can_save );
		if ( $can_save ) {
			submit_button( __( 'Save robots.txt', 'geode' ) );
		}
		echo '</form>';
	}

	/**
	 * One switch per AI crawler (settings files.bot_*, saved with the form by Admin::handle_save()). A crawler counts as
	 * blocked if its switch says so or if the text blocked it completely before (Robots::split_ai_groups(): saving moves
	 * that rule from the text to the switch). The buttons set several switches at once (assets/admin.js,
	 * data-geode-bots); nothing changes before the form is saved.
	 *
	 * @param string[] $from_text Crawler slugs the text blocked completely.
	 * @param bool     $can_save  The user may save the robots.txt (unfiltered_html).
	 */
	private function render_bot_switches( array $from_text, bool $can_save ): void {
		$types    = array(
			'training' => __( 'AI training', 'geode' ),
			'search'   => __( 'AI search', 'geode' ),
			'user'     => __( 'Fetches on a user\'s request', 'geode' ),
		);
		$fields   = array();
		$training = array();
		$all      = array();
		foreach ( $this->settings_fields() as $field ) {
			$fields[ $field['key'] ] = $field;
		}
		foreach ( self::ai_bots() as $slug => $bot ) {
			$all[] = $slug;
			if ( 'training' === $bot['type'] && self::GROUNDING !== $slug ) {
				$training[] = $slug;
			}
		}
		echo '<h2 id="geode-ai-crawlers">' . esc_html__( 'AI crawlers', 'geode' ) . '</h2>';
		echo '<p class="description" style="max-width:900px">' . esc_html__( 'One switch per crawler. Crawlers set to "Block" get one group with "Disallow: /" at the end of the robots.txt, in addition to the text above. Training crawlers collect content for AI models; blocking them does not change search rankings. Blocking AI search crawlers can remove your pages from AI answers and their sources. Changes take effect when you save.', 'geode' ) . '</p>';
		if ( $can_save ) {
			echo '<p><button type="button" class="button" data-geode-bots="' . esc_attr( implode( ',', $training ) ) . '" data-geode-bots-value="block">' . esc_html__( 'Block AI training crawlers', 'geode' ) . '</button> ';
			echo '<button type="button" class="button" data-geode-bots="' . esc_attr( implode( ',', $all ) ) . '" data-geode-bots-value="block">' . esc_html__( 'Block all AI crawlers', 'geode' ) . '</button> ';
			echo '<button type="button" class="button" data-geode-bots="' . esc_attr( implode( ',', $all ) ) . '" data-geode-bots-value="allow">' . esc_html__( 'Allow all AI crawlers', 'geode' ) . '</button></p>';
		}
		echo '<table class="widefat striped geode-bot-switches" style="max-width:900px"><thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Crawler', 'geode' ) . '</th><th scope="col">' . esc_html__( 'Operator', 'geode' ) . '</th><th scope="col">' . esc_html__( 'Type', 'geode' ) . '</th><th scope="col">' . esc_html__( 'Access', 'geode' ) . '</th>';
		echo '</tr></thead><tbody>';
		foreach ( self::ai_bots() as $slug => $bot ) {
			$key     = 'bot_' . $slug;
			$id      = 'geode-' . self::ID . '-' . $key;
			$blocked = 'block' === Settings::get( self::ID, $key, 'allow' ) || in_array( $slug, $from_text, true );
			$options = (array) ( $fields[ $key ]['options'] ?? array() );
			echo '<tr><td><label for="' . esc_attr( $id ) . '"><code>' . esc_html( $bot['agent'] ) . '</code></label>';
			if ( self::GROUNDING === $slug ) {
				echo '<p class="description">' . esc_html( self::google_extended_hint() ) . '</p>';
			}
			echo '</td><td>' . esc_html( $bot['operator'] ) . '</td><td>' . esc_html( $types[ $bot['type'] ] ?? $bot['type'] ) . '</td><td>';
			echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( 'geode_settings[' . $key . ']' ) . '" data-geode-bot="' . esc_attr( $slug ) . '"' . ( $can_save ? '' : ' disabled="disabled"' ) . '>';
			foreach ( $options as $value => $label ) {
				echo '<option value="' . esc_attr( (string) $value ) . '" ' . selected( $blocked ? 'block' : 'allow', (string) $value, false ) . '>' . esc_html( $label ) . '</option>';
			}
			echo '</select></td></tr>';
		}
		echo '</tbody></table>';
	}

	/** llms.txt: preview first, then only the fields that belong to the chosen mode. */
	private function render_llms_tab(): void {
		$url = home_url( '/llms.txt' );
		echo '<p>' . esc_html__( 'Served at', 'geode' ) . ' <a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html( $url ) . '</a></p>';
		echo '<pre style="background:#fff;border:1px solid #dcdcde;padding:12px;max-width:900px;max-height:320px;overflow:auto;white-space:pre-wrap">' . esc_html( Llms::content() ) . '</pre>';
		$this->render_fields_form(
			array( 'llms_mode', 'llms_intro', 'llms_outro', 'llms_limit', 'llms_custom' ),
			array(
				'llms_intro'  => 'auto',
				'llms_outro'  => 'auto',
				'llms_limit'  => 'auto',
				'llms_custom' => 'custom',
			),
			'llms_mode'
		);
	}

	/**
	 * Form for some fields of this module. Rows listed in $show_for appear only while the select $switch has that value.
	 *
	 * @param string[]              $keys     Setting keys in display order.
	 * @param array<string,string>  $show_for key => value of $switch.
	 */
	private function render_fields_form( array $keys, array $show_for = array(), string $switch = '' ): void {
		$fields = array();
		foreach ( $this->settings_fields() as $field ) {
			$fields[ $field['key'] ] = $field;
		}
		// Rows of $show_for are shown and hidden by assets/admin.js (data-geode-switch, data-geode-show).
		$switch_attr = '' !== $switch ? ' data-geode-switch="' . esc_attr( 'geode-' . self::ID . '-' . $switch ) . '"' : '';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"' . $switch_attr . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- attribute escaped above.
		wp_nonce_field( 'geode_save' );
		echo '<input type="hidden" name="action" value="geode_save" /><input type="hidden" name="geode_page" value="' . esc_attr( self::ID ) . '" />';
		echo '<table class="form-table" role="presentation"><tbody>';
		foreach ( $keys as $key ) {
			if ( ! isset( $fields[ $key ] ) ) {
				continue;
			}
			$field = $fields[ $key ];
			$id    = 'geode-' . self::ID . '-' . $key;
			$attr  = isset( $show_for[ $key ] ) ? ' data-geode-show="' . esc_attr( $show_for[ $key ] ) . '"' : '';
			echo '<tr' . $attr . '><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $field['label'] ?? $key ) . '</label></th><td>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above.
			Admin::render_input( $field, 'geode_settings[' . $key . ']', $id, Settings::get( self::ID, $key, $field['default'] ?? null ) );
			if ( ! empty( $field['description'] ) ) {
				echo '<p class="description">' . wp_kses_post( $field['description'] ) . '</p>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		submit_button();
		echo '</form>';
	}

	/* ------------------------------------------------------------------
	 * Abilities
	 * ------------------------------------------------------------------ */

	public function abilities(): array {
		$properties = array();
		foreach ( $this->settings_fields() as $field ) {
			$properties[ $field['key'] ] = self::schema_for( $field );
		}
		return array(
			'geode/get-robots-txt'        => array(
				'label'       => __( 'Get robots.txt', 'geode' ),
				'description' => 'The robots.txt exactly as WordPress serves it (including lines of other plugins), the state of every AI crawler switch and whether a physical file overrides it.',
				'readonly'    => true,
				'execute'     => array( $this, 'ability_get_robots' ),
			),
			'geode/get-llms-txt'          => array(
				'label'       => __( 'Get llms.txt', 'geode' ),
				'description' => 'The llms.txt as it is served at /llms.txt, its mode and whether a physical file overrides it.',
				'readonly'    => true,
				'execute'     => array( $this, 'ability_get_llms' ),
			),
			'geode/update-files-settings' => array(
				'label'       => __( 'Update robots.txt, llms.txt and Markdown settings', 'geode' ),
				'description' => 'Change settings of the files module: robots_mode, robots_extra, robots_custom, bot_* (allow|block per AI crawler), llms_mode, llms_intro, llms_outro, llms_limit, llms_custom, markdown. robots_mode "custom" with robots_custom = the whole robots.txt except the AI crawler switches (what the admin page edits); mode "default" = WordPress default + robots_extra. In both modes one group "Disallow: /" is appended for every bot_* set to block, unless the text already blocks that crawler completely (since 1.4.0; before, custom mode ignored bot_*). Unknown keys and invalid values are rejected. Free text fields (robots_extra, robots_custom, llms_custom) need the unfiltered_html capability. Returns before and after; after saving also the resulting robots.txt and llms.txt.',
				'capability'  => Installer::CAP_MANAGE,
				'idempotent'  => true,
				'input'       => array(
					'settings' => array(
						'type'                 => 'object',
						'properties'           => $properties,
						'additionalProperties' => false,
						'minProperties'        => 1,
					),
				),
				'required'    => array( 'settings' ),
				'execute'     => array( $this, 'ability_update_settings' ),
			),
		);
	}

	public function ability_get_robots( array $input = array(), bool $dry_run = false ): array {
		$crawlers = array();
		foreach ( self::ai_bots() as $slug => $bot ) {
			$crawlers[] = array(
				'setting'    => 'bot_' . $slug,
				'user_agent' => $bot['agent'],
				'operator'   => $bot['operator'],
				'type'       => $bot['type'],
				'value'      => (string) Settings::get( self::ID, 'bot_' . $slug, 'allow' ),
			);
		}
		$physical = Site::physical_file( 'robots.txt' );
		return array(
			'url'                 => home_url( '/robots.txt' ),
			'served_by_wordpress' => ! $physical && Site::is_root_install(),
			'physical_file'       => $physical,
			'mode'                => (string) Settings::get( self::ID, 'robots_mode', 'default' ),
			'content'             => Robots::current(),
			'ai_crawlers'         => $crawlers,
			'warnings'            => self::notices(),
		);
	}

	public function ability_get_llms( array $input = array(), bool $dry_run = false ): array {
		$physical = Site::physical_file( 'llms.txt' );
		return array(
			'url'                 => home_url( '/llms.txt' ),
			'served_by_wordpress' => ! $physical && Site::is_root_install() && Site::pretty_permalinks(),
			'physical_file'       => $physical,
			'mode'                => (string) Settings::get( self::ID, 'llms_mode', 'auto' ),
			'content'             => Llms::content(),
			'warnings'            => self::notices(),
		);
	}

	/** @return array|\WP_Error */
	public function ability_update_settings( array $input, bool $dry_run ) {
		$fields = array();
		foreach ( $this->settings_fields() as $field ) {
			$fields[ $field['key'] ] = $field;
		}
		$values = isset( $input['settings'] ) && is_array( $input['settings'] ) ? $input['settings'] : array();
		if ( ! $values ) {
			return new \WP_Error( 'geode_no_settings', 'No settings given.' );
		}
		$unknown = array_diff( array_keys( $values ), array_keys( $fields ) );
		if ( $unknown ) {
			return new \WP_Error( 'geode_unknown_setting', 'Unknown setting(s): ' . implode( ', ', $unknown ) . '. Allowed: ' . implode( ', ', array_keys( $fields ) ) . '.' );
		}

		$errors  = array();
		$changes = array();
		foreach ( $values as $key => $value ) {
			$field = $fields[ $key ];
			$type  = $field['type'] ?? 'text';
			if ( 'raw' === $type && ! current_user_can( 'unfiltered_html' ) ) {
				$errors[] = $key . ': needs the unfiltered_html capability.';
				continue;
			}
			if ( 'select' === $type && ! array_key_exists( (string) $value, (array) $field['options'] ) ) {
				$errors[] = $key . ': allowed values are ' . implode( ', ', array_keys( (array) $field['options'] ) ) . '.';
				continue;
			}
			if ( 'number' === $type && ! is_numeric( $value ) ) {
				$errors[] = $key . ': must be a number.';
				continue;
			}
			$clean  = Settings::sanitize_field( $field, $value );
			$before = Settings::get( self::ID, $key, $field['default'] ?? '' );
			if ( wp_json_encode( $before ) === wp_json_encode( $clean ) ) {
				continue;
			}
			$changes[ $key ] = array(
				'before' => $before,
				'after'  => $clean,
			);
		}
		if ( $errors ) {
			return new \WP_Error( 'geode_invalid_setting', implode( ' ', $errors ) );
		}

		$result = array( 'changes' => $changes );
		if ( ! $dry_run ) {
			foreach ( $changes as $key => $change ) {
				Store::set_setting( self::ID, $key, $change['after'], 'ability' );
			}
			$result['robots_txt'] = Robots::current();
			$result['llms_txt']   = Llms::content();
			if ( array_key_exists( 'markdown', $changes ) ) {
				$result['note'] = 'The Markdown switch takes effect with the next request.';
			}
		}
		return $result;
	}

	/** JSON schema of one settings field, for the ability input. */
	private static function schema_for( array $field ): array {
		$description = wp_strip_all_tags( (string) ( $field['label'] ?? '' ) );
		switch ( $field['type'] ?? 'text' ) {
			case 'checkbox':
				return array( 'type' => 'boolean', 'description' => $description );
			case 'number':
				return array( 'type' => 'integer', 'minimum' => 1, 'description' => $description );
			case 'select':
				return array(
					'type'        => 'string',
					'enum'        => array_map( 'strval', array_keys( (array) ( $field['options'] ?? array() ) ) ),
					'description' => $description,
				);
			case 'list':
				return array( 'type' => 'array', 'items' => array( 'type' => 'string' ), 'description' => $description );
			default:
				return array( 'type' => 'string', 'description' => $description );
		}
	}
}
