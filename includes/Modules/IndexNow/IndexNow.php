<?php
/**
 * IndexNow: tells participating search engines about new, changed and removed URLs.
 * Off by default, because it sends URLs of this site to an external service (api.indexnow.org).
 *
 * - Key: created once, stored as setting "key", served virtually at /{key}.txt.
 * - Publishing, updating, unpublishing, trashing or deleting an indexable entry queues its URL
 *   (old URL as well when the slug changed). A single cron event sends the queue in one request
 *   a minute later. The same URL is sent at most every 10 minutes; younger ones wait.
 * - The last 20 submissions are kept with their HTTP status.
 *
 * Protocol (indexnow.org/documentation): POST JSON {host, key, keyLocation, urlList},
 * Content-Type application/json; charset=utf-8, at most 10,000 URLs, key 8-128 characters [a-zA-Z0-9-].
 *
 * @package Geode
 */

namespace Geode\Modules\IndexNow;

use Geode\Admin\Admin;
use Geode\Core\Installer;
use Geode\Core\Module;
use Geode\Core\Store;
use Geode\Modules\Sitemaps\Indexability;
use Geode\Modules\Sitemaps\Site;

defined( 'ABSPATH' ) || exit;

final class IndexNow extends Module {

	const ID           = 'indexnow';
	const ENDPOINT     = 'https://api.indexnow.org/indexnow';
	const CRON_HOOK    = 'geode_indexnow_send';
	const QUEUE_OPTION = 'geode_indexnow_queue';
	const SENT_OPTION  = 'geode_indexnow_sent';
	const LOG_OPTION   = 'geode_indexnow_log';
	const MIN_INTERVAL = 600;
	const DELAY        = 60;
	const LOG_SIZE     = 20;
	const MAX_URLS     = 10000;
	const TIMEOUT      = 5;

	/** @var array<int,string> Permalinks of published entries before the update of this request. */
	private $before = array();

	/** @var array<string,int> URL => post id (0 = fixed URL, e.g. a removed page), written on shutdown. */
	private $pending = array();

	public function id(): string {
		return self::ID;
	}

	public function label(): string {
		return 'IndexNow';
	}

	public function description(): string {
		return __( 'Tells participating search engines (for example Bing) right away when you publish, update or delete a page. Sends page URLs of this site to api.indexnow.org, therefore off by default.', 'geode' );
	}

	public function default_enabled(): bool {
		return false;
	}

	public function register(): void {
		add_action( 'parse_request', array( $this, 'serve_key' ), 1 );
		add_action( self::CRON_HOOK, array( $this, 'process_queue' ) );
		add_action( 'admin_init', array( $this, 'ensure_key' ) );
		add_action( 'admin_post_geode_indexnow', array( $this, 'handle_action' ) );
		add_action( 'geode/deactivate', array( $this, 'deactivate' ) );
		if ( (bool) $this->setting( 'auto', true ) ) {
			add_action( 'pre_post_update', array( $this, 'remember' ) );
			add_action( 'transition_post_status', array( $this, 'on_transition' ), 10, 3 );
			add_action( 'wp_trash_post', array( $this, 'on_remove' ) );
			add_action( 'before_delete_post', array( $this, 'on_remove' ) );
		}
	}

	/* ------------------------------------------------------------------
	 * Key
	 * ------------------------------------------------------------------ */

	/** The valid key, or '' if none exists. With $create a missing or invalid key is replaced. */
	public function key( bool $create = false ): string {
		$key = (string) $this->setting( 'key', '' );
		if ( self::valid_key( $key ) ) {
			return $key;
		}
		if ( ! $create ) {
			return '';
		}
		$key = self::generate_key();
		Store::set_setting( self::ID, 'key', $key, 'system' );
		return $key;
	}

	public static function valid_key( string $key ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9-]{8,128}$/', $key );
	}

	private static function generate_key(): string {
		try {
			return bin2hex( random_bytes( 16 ) );
		} catch ( \Exception $e ) {
			return md5( wp_generate_password( 32, true, true ) );
		}
	}

	public function ensure_key(): void {
		if ( current_user_can( Installer::CAP_MANAGE ) ) {
			$this->key( true );
		}
	}

	public static function key_url( string $key ): string {
		return home_url( '/' . $key . '.txt' );
	}

	/** @param \WP $wp */
	public function serve_key( $wp ): void {
		if ( ! $wp instanceof \WP ) {
			return;
		}
		$key = $this->key();
		if ( '' === $key || trim( (string) $wp->request, '/' ) !== $key . '.txt' ) {
			return;
		}
		if ( ! headers_sent() ) {
			status_header( 200 );
			header( 'Content-Type: text/plain; charset=utf-8' );
			header( 'X-Robots-Tag: noindex' );
		}
		echo esc_html( $key );
		exit;
	}

	/* ------------------------------------------------------------------
	 * Collecting URLs
	 * ------------------------------------------------------------------ */

	/** pre_post_update: remember the published URL before it changes. */
	public function remember( $post_id ): void {
		$post = get_post( (int) $post_id );
		if ( $post instanceof \WP_Post && Indexability::post_is_indexable( $post ) ) {
			$this->before[ $post->ID ] = (string) get_permalink( $post );
		}
	}

	public function on_transition( $new_status, $old_status, $post ): void {
		if ( ! $post instanceof \WP_Post || wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) ) {
			return;
		}
		if ( ! in_array( $post->post_type, Indexability::post_types(), true ) ) {
			return;
		}
		$before = $this->before[ $post->ID ] ?? '';
		if ( 'publish' === $new_status ) {
			// Indexability is checked again when the queue is sent: meta boxes are saved after this hook.
			$this->add( (string) get_permalink( $post ), (int) $post->ID );
			if ( '' !== $before && Indexability::is_other_url( $before, (string) get_permalink( $post ) ) ) {
				$this->add( $before, 0 );
			}
		} elseif ( 'publish' === $old_status && '' !== $before ) {
			$this->add( $before, 0 );
		}
	}

	/** wp_trash_post / before_delete_post: the URL is still the published one here. */
	public function on_remove( $post_id ): void {
		$post = get_post( (int) $post_id );
		if ( $post instanceof \WP_Post && Indexability::post_is_indexable( $post ) ) {
			$this->add( (string) get_permalink( $post ), 0 );
		}
	}

	private function add( string $url, int $post_id ): void {
		$url = esc_url_raw( $url );
		if ( '' === $url || ! self::same_host( $url ) ) {
			return;
		}
		if ( ! $this->pending ) {
			add_action( 'shutdown', array( $this, 'persist' ) );
		}
		$this->pending[ $url ] = $post_id;
	}

	/** Shutdown: one option write per request, however many posts were saved. */
	public function persist(): void {
		if ( ! $this->pending ) {
			return;
		}
		$queue = $this->queue();
		foreach ( $this->pending as $url => $post_id ) {
			$queue[ $url ] = $post_id;
		}
		$this->pending = array();
		if ( count( $queue ) > self::MAX_URLS ) {
			$queue = array_slice( $queue, -self::MAX_URLS, null, true );
		}
		update_option( self::QUEUE_OPTION, $queue, false );
		$this->schedule( time() + self::DELAY );
	}

	private function schedule( int $when ): void {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_single_event( $when, self::CRON_HOOK );
		}
	}

	/** @return array<string,int> */
	private function queue(): array {
		wp_cache_delete( self::QUEUE_OPTION, 'options' );
		$queue = get_option( self::QUEUE_OPTION, array() );
		return is_array( $queue ) ? $queue : array();
	}

	/* ------------------------------------------------------------------
	 * Sending
	 * ------------------------------------------------------------------ */

	/** Cron: send what is due, keep URLs sent less than 10 minutes ago for a later run. */
	public function process_queue(): void {
		$queue = $this->queue();
		if ( ! $queue ) {
			return;
		}
		$sent    = $this->recently_sent();
		$now     = time();
		$ready   = array();
		$handled = array();
		$wait    = 0;

		foreach ( $queue as $url => $post_id ) {
			$url     = (string) $url;
			$post_id = (int) $post_id;
			if ( $post_id > 0 ) {
				$post = get_post( $post_id );
				if ( ! $post instanceof \WP_Post || ! Indexability::post_is_indexable( $post ) ) {
					$handled[] = $url;
					continue;
				}
				$target = (string) get_permalink( $post );
			} else {
				$target = $url;
			}
			if ( isset( $sent[ $target ] ) && $now - $sent[ $target ] < self::MIN_INTERVAL ) {
				$due  = $sent[ $target ] + self::MIN_INTERVAL;
				$wait = $wait ? min( $wait, $due ) : $due;
				continue;
			}
			if ( count( $ready ) >= self::MAX_URLS ) {
				continue;
			}
			$ready[ $target ] = true;
			$handled[]        = $url;
		}

		if ( $ready ) {
			$this->submit( array_keys( $ready ), 'auto' );
		}

		// Read again: other requests may have added URLs meanwhile.
		$queue = $this->queue();
		foreach ( $handled as $url ) {
			unset( $queue[ $url ] );
		}
		update_option( self::QUEUE_OPTION, $queue, false );
		if ( $queue ) {
			$this->schedule( max( $now + self::DELAY, $wait ) );
		}
	}

	/**
	 * Send URLs now and log the result.
	 *
	 * @param string[] $urls   absolute URLs of this host
	 * @param string   $source auto|manual|ability
	 */
	public function submit( array $urls, string $source ): array {
		$payload  = $this->payload( $urls, $this->key( true ) );
		$response = wp_remote_post(
			self::ENDPOINT,
			array(
				'timeout' => self::TIMEOUT,
				'headers' => array( 'Content-Type' => 'application/json; charset=utf-8' ),
				'body'    => (string) wp_json_encode( $payload ),
			)
		);
		if ( is_wp_error( $response ) ) {
			$status  = 0;
			$message = $response->get_error_message();
		} else {
			$status  = (int) wp_remote_retrieve_response_code( $response );
			$message = self::status_text( $status );
		}
		$ok = $status >= 200 && $status < 300;
		if ( $ok ) {
			$this->mark_sent( $payload['urlList'] );
		}
		$this->log(
			array(
				'time'    => time(),
				'source'  => $source,
				'count'   => count( $payload['urlList'] ),
				'urls'    => array_slice( $payload['urlList'], 0, 3 ),
				'status'  => $status,
				'message' => $message,
			)
		);
		return array(
			'ok'      => $ok,
			'status'  => $status,
			'message' => $message,
			'count'   => count( $payload['urlList'] ),
		);
	}

	private function payload( array $urls, string $key ): array {
		return array(
			'host'        => self::host(),
			'key'         => $key,
			'keyLocation' => '' !== $key ? self::key_url( $key ) : '',
			'urlList'     => array_values( array_slice( $urls, 0, self::MAX_URLS ) ),
		);
	}

	public static function host(): string {
		return strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	}

	private static function same_host( string $url ): bool {
		return '' !== self::host() && strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) === self::host();
	}

	public static function status_text( int $status ): string {
		switch ( $status ) {
			case 200:
				return __( 'OK: URLs submitted.', 'geode' );
			case 202:
				return __( 'Accepted: the key is still being validated.', 'geode' );
			case 400:
				return __( 'Bad request: invalid format.', 'geode' );
			case 403:
				return __( 'Key not valid: the key file is missing or does not contain the key.', 'geode' );
			case 422:
				return __( 'URLs do not belong to this host, or the key does not match.', 'geode' );
			case 429:
				return __( 'Too many requests.', 'geode' );
			default:
				/* translators: %d: HTTP status code */
				return sprintf( __( 'Unexpected response (HTTP %d).', 'geode' ), $status );
		}
	}

	/** @return array<string,int> URL => time sent, only the last 10 minutes */
	private function recently_sent(): array {
		$sent = get_option( self::SENT_OPTION, array() );
		$sent = is_array( $sent ) ? $sent : array();
		$now  = time();
		foreach ( $sent as $url => $time ) {
			if ( $now - (int) $time >= self::MIN_INTERVAL ) {
				unset( $sent[ $url ] );
			}
		}
		return $sent;
	}

	private function mark_sent( array $urls ): void {
		$sent = $this->recently_sent();
		$now  = time();
		foreach ( $urls as $url ) {
			$sent[ (string) $url ] = $now;
		}
		update_option( self::SENT_OPTION, $sent, false );
	}

	private function log( array $entry ): void {
		$log = get_option( self::LOG_OPTION, array() );
		$log = is_array( $log ) ? $log : array();
		array_unshift( $log, $entry );
		update_option( self::LOG_OPTION, array_slice( $log, 0, self::LOG_SIZE ), false );
	}

	public function deactivate(): void {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/* ------------------------------------------------------------------
	 * Settings and admin page
	 * ------------------------------------------------------------------ */

	public function settings_fields(): array {
		return array(
			array(
				'key'         => 'auto',
				'label'       => __( 'Submit automatically', 'geode' ),
				'type'        => 'checkbox',
				'default'     => true,
				'description' => __( 'When an indexable entry is published, updated, unpublished or deleted. The same URL is sent at most every 10 minutes.', 'geode' ),
			),
			array(
				'key'         => 'key',
				'label'       => __( 'IndexNow key', 'geode' ),
				'type'        => 'text',
				'default'     => '',
				'description' => __( 'Created automatically. 8 to 128 characters: letters, digits and dashes. An invalid value is replaced by a new key.', 'geode' ),
			),
		);
	}

	public function render_admin_page(): bool {
		if ( ! current_user_can( Installer::CAP_MANAGE ) ) {
			return true;
		}
		$key = $this->key();
		echo '<p>' . esc_html__( 'Data sent: the addresses of changed pages, your host name and the key, to api.indexnow.org. Participating search engines share them with each other.', 'geode' ) . '</p>';
		if ( ! Site::pretty_permalinks() ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Plain permalinks are active: the key file cannot be served, and search engines will reject the submissions. Choose another permalink structure.', 'geode' ) . '</p></div>';
		}
		if ( '' !== $key ) {
			$url = self::key_url( $key );
			echo '<p><strong>' . esc_html__( 'Key file:', 'geode' ) . '</strong> <a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html( $url ) . '</a></p>';
		}
		$queue = $this->queue();
		$next  = wp_next_scheduled( self::CRON_HOOK );
		echo '<p>' . esc_html(
			sprintf(
				/* translators: %d: number of URLs */
				_n( '%d URL waiting.', '%d URLs waiting.', count( $queue ), 'geode' ),
				count( $queue )
			)
		);
		if ( $next ) {
			/* translators: %s: date and time */
			echo ' ' . esc_html( sprintf( __( 'Next run: %s', 'geode' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $next ) ) );
		}
		echo '</p>';
		if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
			echo '<p class="description">' . esc_html__( 'WP-Cron is disabled on this site. Submissions run when your server cron calls wp-cron.php.', 'geode' ) . '</p>';
		}

		Admin::render_settings_form( $this );

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:12px 0">';
		wp_nonce_field( 'geode_indexnow' );
		echo '<input type="hidden" name="action" value="geode_indexnow" />';
		echo '<button class="button" name="geode_op" value="process">' . esc_html__( 'Send waiting URLs now', 'geode' ) . '</button> ';
		echo '<button class="button" name="geode_op" value="regenerate">' . esc_html__( 'Create new key', 'geode' ) . '</button>';
		echo '</form>';

		echo '<h2>' . esc_html__( 'Last submissions', 'geode' ) . '</h2>';
		$log = get_option( self::LOG_OPTION, array() );
		$log = is_array( $log ) ? $log : array();
		echo '<table class="widefat striped" style="max-width:1000px"><thead><tr>';
		foreach ( array( __( 'Time', 'geode' ), __( 'Source', 'geode' ), __( 'URLs', 'geode' ), __( 'Status', 'geode' ) ) as $head ) {
			echo '<th>' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		if ( ! $log ) {
			echo '<tr><td colspan="4">' . esc_html__( 'Nothing sent yet.', 'geode' ) . '</td></tr>';
		}
		foreach ( $log as $entry ) {
			$urls = isset( $entry['urls'] ) && is_array( $entry['urls'] ) ? $entry['urls'] : array();
			echo '<tr><td>' . esc_html( (string) wp_date( 'Y-m-d H:i', (int) ( $entry['time'] ?? 0 ) ) ) . '</td>';
			echo '<td>' . esc_html( (string) ( $entry['source'] ?? '' ) ) . '</td>';
			echo '<td>' . esc_html( (string) (int) ( $entry['count'] ?? 0 ) );
			foreach ( $urls as $url ) {
				echo '<br /><code>' . esc_html( (string) $url ) . '</code>';
			}
			echo '</td><td>' . esc_html( (string) (int) ( $entry['status'] ?? 0 ) . ' ' . (string) ( $entry['message'] ?? '' ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
		return true;
	}

	public function handle_action(): void {
		if ( ! current_user_can( Installer::CAP_MANAGE ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'geode' ) );
		}
		check_admin_referer( 'geode_indexnow' );
		$op = isset( $_POST['geode_op'] ) ? sanitize_key( wp_unslash( $_POST['geode_op'] ) ) : '';
		if ( 'regenerate' === $op ) {
			Store::set_setting( self::ID, 'key', self::generate_key(), 'ui' );
		} elseif ( 'process' === $op ) {
			$this->process_queue();
		}
		wp_safe_redirect( add_query_arg( 'geode_saved', 1, admin_url( 'admin.php?page=' . Admin::SLUG . '-' . self::ID ) ) );
		exit;
	}

	/* ------------------------------------------------------------------
	 * Ability
	 * ------------------------------------------------------------------ */

	public function abilities(): array {
		return array(
			'geode/indexnow-submit' => array(
				'label'       => __( 'Submit URLs to IndexNow', 'geode' ),
				'description' => 'Send up to 1000 URLs of this site to IndexNow (api.indexnow.org; participating search engines such as Bing share them). The dry run shows the exact JSON payload and which URLs would be skipped: other hosts, invalid URLs, URLs sent less than 10 minutes ago.',
				'input'       => array(
					'urls' => array(
						'type'     => 'array',
						'items'    => array( 'type' => 'string' ),
						'minItems' => 1,
						'maxItems' => 1000,
					),
				),
				'required'    => array( 'urls' ),
				'open_world'  => true,
				'execute'     => array( $this, 'ability_submit' ),
			),
		);
	}

	/** @return array|\WP_Error */
	public function ability_submit( array $input, bool $dry_run ) {
		$urls     = isset( $input['urls'] ) && is_array( $input['urls'] ) ? $input['urls'] : array();
		$sent     = $this->recently_sent();
		$now      = time();
		$accepted = array();
		$skipped  = array();
		foreach ( array_slice( $urls, 0, 1000 ) as $raw ) {
			$raw = trim( (string) $raw );
			$url = esc_url_raw( $raw );
			if ( '' === $url || ! preg_match( '#^https?://#i', $url ) ) {
				$skipped[] = array( 'url' => $raw, 'reason' => 'invalid URL' );
			} elseif ( ! self::same_host( $url ) ) {
				$skipped[] = array( 'url' => $raw, 'reason' => 'other host, only ' . self::host() . ' is allowed' );
			} elseif ( isset( $sent[ $url ] ) && $now - $sent[ $url ] < self::MIN_INTERVAL ) {
				$skipped[] = array( 'url' => $raw, 'reason' => 'sent less than 10 minutes ago' );
			} else {
				$accepted[ $url ] = true;
			}
		}
		$accepted = array_keys( $accepted );

		if ( $dry_run ) {
			$key    = $this->key();
			$result = array(
				'endpoint' => self::ENDPOINT,
				'payload'  => $this->payload( $accepted, $key ),
				'skipped'  => $skipped,
			);
			if ( '' === $key ) {
				$result['key_note'] = 'No key yet. It is created on the first real submission.';
			}
			return $result;
		}
		if ( ! $accepted ) {
			return new \WP_Error( 'geode_indexnow_nothing', 'No URL left to send.', array( 'skipped' => $skipped ) );
		}
		$result            = $this->submit( $accepted, 'ability' );
		$result['skipped'] = $skipped;
		return $result;
	}
}
