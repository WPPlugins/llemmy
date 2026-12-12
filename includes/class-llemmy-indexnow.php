<?php
/**
 * IndexNow integration, free on every plan (it needs no llemmy account).
 *
 * OFF BY DEFAULT — explicit opt-in (WordPress.org guidelines 7 & 9): the
 * plugin never contacts api.indexnow.org (and never even mints the site
 * key) until the administrator enables the IndexNow toggle on the settings
 * screen, where the external call is disclosed. What is sent when enabled:
 * the changed post's URL, the site host and the plugin-generated key — no
 * content, no visitor data.
 *
 * Why it matters for GEO: IndexNow tells Bing and the other participating
 * search engines the moment a URL is published, updated or removed, instead
 * of waiting for a recrawl. Bing's index is one of the sources AI answer
 * engines such as ChatGPT search read, so faster indexing can mean your new
 * or refreshed content becomes citable sooner.
 *
 * Mechanics:
 *  - a random 32-hex site key, generated once and stored in an option
 *  - the key file served at /{key}.txt via a rewrite rule (IndexNow's
 *    ownership proof)
 *  - on transition_post_status for public post types: publish, update of a
 *    published post, and unpublish all queue the permalink; the queue is
 *    deduped and flushed in ONE request on shutdown
 *  - a last-10-pings log (url, time, status) and a settings test button
 *
 * @package Llemmy
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class Llemmy_Indexnow
 */
class Llemmy_Indexnow {

	/**
	 * Option holding the 32-hex IndexNow key.
	 *
	 * @var string
	 */
	const KEY_OPTION = 'llemmy_indexnow_key';

	/**
	 * Option holding the last-10-pings log.
	 *
	 * @var string
	 */
	const LOG_OPTION = 'llemmy_indexnow_log';

	/**
	 * Query var carrying a matched key-file request.
	 *
	 * @var string
	 */
	const QUERY_VAR = 'llemmy_indexnow';

	/**
	 * The shared IndexNow endpoint (fans out to all participating engines).
	 *
	 * @var string
	 */
	const ENDPOINT = 'https://api.indexnow.org/indexnow';

	/**
	 * Max URLs sent in one ping.
	 *
	 * @var int
	 */
	const MAX_URLS = 100;

	/**
	 * Permalinks queued during this request, keyed by URL for dedupe.
	 *
	 * @var array
	 */
	private $queue = array();

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'init', array( $this, 'register_rewrite' ) );
		add_filter( 'query_vars', array( $this, 'register_query_var' ) );
		add_action( 'template_redirect', array( $this, 'maybe_serve_key' ), 0 );
		add_action( 'transition_post_status', array( $this, 'on_transition' ), 10, 3 );
		add_action( 'shutdown', array( $this, 'flush_queue' ) );
	}

	/**
	 * Is the IndexNow toggle on?
	 *
	 * @return bool
	 */
	public static function enabled() {
		return Llemmy_Settings::is_indexnow_enabled();
	}

	/*
	 * ------------------------------------------------------------------
	 *  Key + key file
	 * ------------------------------------------------------------------
	 */

	/**
	 * The stored key, or '' when none was generated yet.
	 *
	 * @return string
	 */
	public static function get_key() {
		$key = (string) get_option( self::KEY_OPTION, '' );
		return preg_match( '/^[a-f0-9]{32}$/', $key ) ? $key : '';
	}

	/**
	 * Generate + store the key when missing. Called from activation, upgrade
	 * and the settings save, never from anonymous front-end requests.
	 *
	 * @return string The key.
	 */
	public static function ensure_key() {
		$key = self::get_key();
		if ( '' !== $key ) {
			return $key;
		}

		try {
			$key = bin2hex( random_bytes( 16 ) );
		} catch ( Exception $e ) {
			$key = md5( wp_generate_password( 64, true, true ) . microtime() );
		}

		update_option( self::KEY_OPTION, $key, false );

		// The key file URL just changed from nothing to something: make sure
		// the rewrite rule for it lands on the next load.
		Llemmy_AIReady::schedule_rewrite_flush();

		return $key;
	}

	/**
	 * The public key-file URL, '' when no key exists yet.
	 *
	 * @return string
	 */
	public static function key_location() {
		$key = self::get_key();
		return ( '' === $key ) ? '' : home_url( '/' . $key . '.txt' );
	}

	/**
	 * Register the /{key}.txt rewrite rule. The rule is pinned to the exact
	 * stored key, so no other .txt path is captured.
	 *
	 * @return void
	 */
	public function register_rewrite() {
		if ( ! self::enabled() ) {
			return;
		}
		$key = self::get_key();
		if ( '' === $key ) {
			return;
		}
		add_rewrite_rule( '^' . $key . '\.txt$', 'index.php?' . self::QUERY_VAR . '=' . $key, 'top' );
	}

	/**
	 * Register the query var.
	 *
	 * @param array $vars Public query vars.
	 * @return array
	 */
	public function register_query_var( $vars ) {
		$vars[] = self::QUERY_VAR;
		return $vars;
	}

	/**
	 * Serve the key file as text/plain. A stale rule (feature toggled off, or
	 * a mismatched key) behaves like a 404.
	 *
	 * @return void
	 */
	public function maybe_serve_key() {
		$requested = (string) get_query_var( self::QUERY_VAR );
		if ( '' === $requested ) {
			return;
		}

		$key = self::get_key();
		if ( ! self::enabled() || '' === $key || ! hash_equals( $key, $requested ) ) {
			global $wp_query;
			$wp_query->set_404();
			status_header( 404 );
			return;
		}

		header( 'Content-Type: text/plain; charset=' . get_option( 'blog_charset' ) );
		header( 'X-Content-Type-Options: nosniff' );
		echo esc_html( $key );
		exit;
	}

	/*
	 * ------------------------------------------------------------------
	 *  Pings
	 * ------------------------------------------------------------------
	 */

	/**
	 * Queue pings on post status transitions of public post types:
	 *  - anything -> publish (new or updated published content)
	 *  - publish -> anything else (removal)
	 *
	 * @param string  $new_status New status.
	 * @param string  $old_status Old status.
	 * @param WP_Post $post       The post.
	 * @return void
	 */
	public function on_transition( $new_status, $old_status, $post ) {
		if ( ! self::enabled() || '' === self::get_key() ) {
			return;
		}
		if ( ! $post instanceof WP_Post ) {
			return;
		}
		if ( wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) ) {
			return;
		}

		$type_object = get_post_type_object( (string) $post->post_type );
		if ( ! $type_object || ! is_post_type_viewable( $type_object ) ) {
			return;
		}

		$became_public = ( 'publish' === $new_status );
		$was_removed   = ( 'publish' === $old_status && 'publish' !== $new_status );
		if ( ! $became_public && ! $was_removed ) {
			return;
		}

		$url = get_permalink( $post );
		if ( ! is_string( $url ) || '' === $url ) {
			return;
		}
		// Trashing appends __trashed to the slug; ping the URL that existed.
		if ( $was_removed ) {
			$url = str_replace( '__trashed', '', $url );
		}

		$this->queue[ $url ] = true;
	}

	/**
	 * Flush the queue: one POST to api.indexnow.org carrying every queued
	 * URL, then log the outcome per URL (last 10 kept).
	 *
	 * @return void
	 */
	public function flush_queue() {
		if ( empty( $this->queue ) ) {
			return;
		}
		$urls        = array_slice( array_keys( $this->queue ), 0, self::MAX_URLS );
		$this->queue = array();

		$status = self::ping( $urls );
		self::log_pings( $urls, $status );
	}

	/**
	 * POST a URL list to IndexNow. Blocking with a short timeout so the
	 * response code can be captured for the log.
	 *
	 * @param array $urls Absolute URLs on this host.
	 * @return int HTTP status code, 0 on transport failure.
	 */
	public static function ping( array $urls ) {
		$key = self::get_key();
		if ( '' === $key || empty( $urls ) ) {
			return 0;
		}

		$host = wp_parse_url( home_url( '/' ), PHP_URL_HOST );

		$response = wp_remote_post(
			self::ENDPOINT,
			array(
				'timeout' => 5,
				'headers' => array( 'Content-Type' => 'application/json; charset=utf-8' ),
				'body'    => wp_json_encode(
					array(
						'host'        => is_string( $host ) ? $host : '',
						'key'         => $key,
						'keyLocation' => self::key_location(),
						'urlList'     => array_values( $urls ),
					)
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return 0;
		}
		return (int) wp_remote_retrieve_response_code( $response );
	}

	/**
	 * Prepend ping entries to the last-10 log.
	 *
	 * @param array $urls   The pinged URLs.
	 * @param int   $status HTTP status of the batch (0 = transport failure).
	 * @return void
	 */
	private static function log_pings( array $urls, $status ) {
		$log = get_option( self::LOG_OPTION, array() );
		if ( ! is_array( $log ) ) {
			$log = array();
		}

		foreach ( $urls as $url ) {
			array_unshift(
				$log,
				array(
					'url'    => esc_url_raw( (string) $url ),
					'time'   => time(),
					'status' => (int) $status,
				)
			);
		}

		update_option( self::LOG_OPTION, array_slice( $log, 0, 10 ), false );
	}

	/**
	 * The last-10-pings log, newest first.
	 *
	 * @return array [ { url, time, status } ]
	 */
	public static function recent_pings() {
		$log = get_option( self::LOG_OPTION, array() );
		if ( ! is_array( $log ) ) {
			return array();
		}
		$out = array();
		foreach ( $log as $entry ) {
			if ( ! is_array( $entry ) || empty( $entry['url'] ) ) {
				continue;
			}
			$out[] = array(
				'url'    => (string) $entry['url'],
				'time'   => isset( $entry['time'] ) ? (int) $entry['time'] : 0,
				'status' => isset( $entry['status'] ) ? (int) $entry['status'] : 0,
			);
		}
		return $out;
	}

	/**
	 * Settings-page test: ping the home URL now and report the outcome.
	 *
	 * @return array array( $status(int), $error(string) )
	 */
	public static function test_ping() {
		if ( ! self::enabled() ) {
			return array( 0, __( 'IndexNow is turned off. Enable and save it first.', 'llemmy' ) );
		}

		self::ensure_key();
		$url    = home_url( '/' );
		$status = self::ping( array( $url ) );
		self::log_pings( array( $url ), $status );

		if ( 0 === $status ) {
			return array( 0, __( 'Could not reach api.indexnow.org. Check that your server can make outbound HTTPS requests.', 'llemmy' ) );
		}
		return array( $status, '' );
	}
}
