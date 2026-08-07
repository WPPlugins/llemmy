<?php
/**
 * Server-side llemmy API client.
 *
 * All calls run in PHP via wp_remote_*; the secret API key never reaches the
 * browser. Every request sends:
 *   Authorization: Bearer {api_key}
 *   X-Project-ID:  {project_id}
 *
 * The llemmy API always responds with the envelope:
 *   { "success": bool, "data": ..., "error": "..." }
 *
 * Each method returns array( $data, $error ):
 *   - on success: array( <data>, '' )
 *   - on failure: array( null, '<human-readable error>' )
 *
 * @package Llemmy
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class Llemmy_Api
 */
class Llemmy_Api {

	/**
	 * Request timeout in seconds.
	 *
	 * @var int
	 */
	const TIMEOUT = 15;

	/**
	 * Timeout (seconds) for AI-generation calls, which can legitimately take
	 * tens of seconds end to end. Everything else keeps the short TIMEOUT.
	 *
	 * @var int
	 */
	const GEN_TIMEOUT = 60;

	/**
	 * HTTP status of the last request; 0 before any request or on transport
	 * errors (timeout, DNS) that never produced a response.
	 *
	 * @var int
	 */
	private $last_status = 0;

	/**
	 * The API key to use for the current instance.
	 *
	 * @var string
	 */
	private $api_key;

	/**
	 * The base URL (no trailing slash).
	 *
	 * @var string
	 */
	private $base_url;

	/**
	 * The project id sent as X-Project-ID.
	 *
	 * @var string
	 */
	private $project_id;

	/**
	 * Constructor.
	 *
	 * When arguments are omitted the values are read from settings. Passing an
	 * explicit key/base is used by the connect flow to test a key before it is
	 * persisted.
	 *
	 * @param string|null $api_key    Optional override API key.
	 * @param string|null $base_url   Optional override base URL.
	 * @param string|null $project_id Optional override project id.
	 */
	public function __construct( $api_key = null, $base_url = null, $project_id = null ) {
		$this->api_key    = ( null === $api_key ) ? Llemmy_Settings::get_api_key() : (string) $api_key;
		$this->base_url   = ( null === $base_url ) ? Llemmy_Settings::get_base_url() : untrailingslashit( (string) $base_url );
		$this->project_id = ( null === $project_id ) ? Llemmy_Settings::get_project_id() : (string) $project_id;
	}

	/**
	 * Is the client configured with an API key?
	 *
	 * @return bool
	 */
	public function is_connected() {
		return '' !== trim( (string) $this->api_key );
	}

	/**
	 * HTTP status code of the last request (0 when it never got a response,
	 * e.g. a timeout or DNS failure). Lets callers tell a plan/quota 403 apart
	 * from a transport error.
	 *
	 * @return int
	 */
	public function last_status() {
		return $this->last_status;
	}

	/**
	 * Perform a GET request.
	 *
	 * @param string $path  API path beginning with a slash, e.g. /api/v2/projects.
	 * @param array  $query Optional query args.
	 * @return array array( $data, $error )
	 */
	public function get( $path, $query = array() ) {
		$url = $this->base_url . $path;
		if ( ! empty( $query ) ) {
			$url .= '?' . http_build_query( $query );
		}

		$response = wp_remote_get(
			$url,
			array(
				'timeout' => self::TIMEOUT,
				'headers' => $this->headers(),
			)
		);

		return $this->handle( $response );
	}

	/**
	 * Perform a POST request with a JSON body.
	 *
	 * @param string   $path    API path beginning with a slash.
	 * @param array    $body    Body to JSON-encode.
	 * @param int|null $timeout Optional timeout override in seconds.
	 * @return array array( $data, $error )
	 */
	public function post( $path, $body = array(), $timeout = null ) {
		$url = $this->base_url . $path;

		$response = wp_remote_post(
			$url,
			array(
				'timeout' => ( null === $timeout ) ? self::TIMEOUT : (int) $timeout,
				'headers' => array_merge(
					$this->headers(),
					array( 'Content-Type' => 'application/json' )
				),
				'body'    => wp_json_encode( $body ),
			)
		);

		return $this->handle( $response );
	}

	/**
	 * Build request headers.
	 *
	 * @return array
	 */
	private function headers() {
		return array(
			'Authorization' => 'Bearer ' . $this->api_key,
			'X-Project-ID'  => $this->project_id,
			'Accept'        => 'application/json',
			'User-Agent'    => 'llemmy-wp/' . LLEMMY_VERSION . '; ' . home_url( '/' ),
		);
	}

	/**
	 * Normalize a wp_remote_* response into array( $data, $error ).
	 *
	 * @param array|WP_Error $response Raw response.
	 * @return array
	 */
	private function handle( $response ) {
		if ( is_wp_error( $response ) ) {
			$this->last_status = 0;
			return array( null, $response->get_error_message() );
		}

		$code              = (int) wp_remote_retrieve_response_code( $response );
		$this->last_status = $code;
		$raw               = wp_remote_retrieve_body( $response );
		$json              = json_decode( $raw, true );

		// Pull an error message out of the envelope if present.
		$envelope_error = '';
		if ( is_array( $json ) ) {
			if ( isset( $json['error'] ) && is_string( $json['error'] ) && '' !== $json['error'] ) {
				$envelope_error = $json['error'];
			} elseif ( isset( $json['data']['error'] ) && is_string( $json['data']['error'] ) && '' !== $json['data']['error'] ) {
				$envelope_error = $json['data']['error'];
			}
		}

		// Non-2xx is always an error.
		if ( $code < 200 || $code >= 300 ) {
			$msg = $envelope_error;
			if ( '' === $msg ) {
				$msg = sprintf(
					/* translators: %d: HTTP status code */
					__( 'llemmy returned an unexpected response (HTTP %d).', 'llemmy' ),
					$code
				);
			}
			return array( null, $msg );
		}

		// 2xx but no parseable JSON envelope.
		if ( ! is_array( $json ) ) {
			return array( null, __( 'llemmy returned an unreadable response.', 'llemmy' ) );
		}

		// Explicit success=false.
		if ( isset( $json['success'] ) && false === $json['success'] ) {
			$msg = ( '' !== $envelope_error ) ? $envelope_error : __( 'The llemmy request was not successful.', 'llemmy' );
			return array( null, $msg );
		}

		$data = isset( $json['data'] ) ? $json['data'] : null;
		return array( $data, '' );
	}

	/*
	 * ------------------------------------------------------------------
	 *  Typed convenience wrappers for the endpoints the plugin uses.
	 * ------------------------------------------------------------------
	 */

	/**
	 * GET /api/v2/projects
	 *
	 * @return array array( $data, $error )
	 */
	public function list_projects() {
		return $this->get( '/api/v2/projects' );
	}

	/**
	 * GET /api/v2/plugin/entitlements
	 *
	 * Works with any valid API key. Returns the plan + a feature map:
	 *   { plan, paid, features: { analytics, generation, campaigns,
	 *     badge_required, remove_badge_allowed } }
	 *
	 * @return array array( $data, $error )
	 */
	public function entitlements() {
		return $this->get( '/api/v2/plugin/entitlements' );
	}

	/**
	 * POST /api/v2/plugin/connect/exchange
	 *
	 * One-click connect: trade the short-lived one-time code from the approval
	 * redirect for the account's API key. Public endpoint (no key required yet);
	 * protected by the code (single-use, short TTL, bound to this site).
	 *
	 * @param string $code One-time code from the connect redirect.
	 * @param string $site This site's home URL, for the server-side site check.
	 * @return array array( $data, $error ) — $data has { api_key }.
	 */
	public function connect_exchange( $code, $site ) {
		return $this->post(
			'/api/v2/plugin/connect/exchange',
			array( 'code' => (string) $code, 'site' => (string) $site )
		);
	}

	/**
	 * POST /api/v2/sites
	 *
	 * @param string $domain Site domain.
	 * @param string $name   Optional site name.
	 * @return array array( $data, $error )
	 */
	public function register_site( $domain, $name = '' ) {
		$body = array( 'domain' => $domain );
		if ( '' !== $name ) {
			$body['name'] = $name;
		}
		return $this->post( '/api/v2/sites', $body );
	}

	/**
	 * GET /api/v2/sites/{site_key}/verify
	 *
	 * @param string $site_key Public site token.
	 * @return array array( $data, $error )
	 */
	public function verify_site( $site_key ) {
		return $this->get( '/api/v2/sites/' . rawurlencode( $site_key ) . '/verify' );
	}

	/**
	 * GET /api/v2/tag/summary?window=
	 *
	 * @param int $window Window in days (7|14|28|90).
	 * @return array array( $data, $error )
	 */
	public function tag_summary( $window = 7 ) {
		return $this->get( '/api/v2/tag/summary', array( 'window' => (int) $window ) );
	}

	/**
	 * GET /api/v2/stats/overview
	 *
	 * @return array array( $data, $error )
	 */
	public function stats_overview() {
		return $this->get( '/api/v2/stats/overview' );
	}

	/**
	 * GET /api/v2/stats/citations?limit=&domain=
	 *
	 * @param int    $limit  Max rows.
	 * @param string $domain This site's host, so llemmy can split your own cited pages from other sources.
	 * @return array array( $data, $error )
	 */
	public function stats_citations( $limit = 20, $domain = '' ) {
		$query = array( 'limit' => (int) $limit );
		// Tell llemmy THIS site's domain so "your cited pages" are the site's own pages,
		// not the competitor/third-party sources that also appear in AI answers.
		if ( '' !== $domain ) {
			$query['domain'] = $domain;
		}
		return $this->get( '/api/v2/stats/citations', $query );
	}

	/**
	 * GET /api/v2/stats/metric-series?range=&res=
	 *
	 * Visibility/share-of-voice/citation-rate/position/sentiment time series,
	 * you vs competitors, each point carrying n + a 95% Wilson CI.
	 *
	 * @param string $range 7d|30d|90d|all.
	 * @param string $res   day|week|month (auto-widened server-side).
	 * @return array array( $data, $error )
	 */
	public function metric_series( $range = '30d', $res = 'day' ) {
		return $this->get( '/api/v2/stats/metric-series', array( 'range' => (string) $range, 'res' => (string) $res ) );
	}

	/**
	 * GET /api/v2/tag/funnel?window=
	 *
	 * On-site AI-vs-organic conversion funnel (landed/engaged/intent/converted).
	 *
	 * @param int $window Window in days.
	 * @return array array( $data, $error )
	 */
	public function tag_funnel( $window = 28 ) {
		return $this->get( '/api/v2/tag/funnel', array( 'window' => (int) $window ) );
	}

	/**
	 * POST /api/v2/content/brief
	 *
	 * @param array $args { title?, topic?, url?, keywords?[], tone? }.
	 * @return array array( $data, $error )
	 */
	public function content_brief( array $args ) {
		// Generation is the one legitimately slow call. The long wait is safe
		// under max_execution_time, which counts CPU time, not network wait.
		return $this->post( '/api/v2/content/brief', $args, self::GEN_TIMEOUT );
	}

	/**
	 * GET /api/v2/opportunities?limit=
	 *
	 * @param int $limit Max opportunities to return.
	 * @return array array( $data, $error )
	 */
	public function opportunities( $limit = 20 ) {
		return $this->get( '/api/v2/opportunities', array( 'limit' => (int) $limit ) );
	}

	/**
	 * The AI citation gap: keywords where you rank in Google (or where rivals win the AI citation) but
	 * AI answers do not cite you. The single most persuasive artifact for showing a webmaster what to
	 * fix. GET /api/v2/citation-gap
	 *
	 * @return array array( $data, $error )
	 */
	public function citation_gap() {
		return $this->get( '/api/v2/citation-gap' );
	}

	/**
	 * GET /api/v2/campaigns
	 *
	 * @return array array( $data, $error )
	 */
	public function list_campaigns() {
		return $this->get( '/api/v2/campaigns' );
	}

	/**
	 * POST /api/v2/campaigns
	 *
	 * @param array $args { name, description?, startDate?, promptIds?[] }.
	 * @return array array( $data, $error )
	 */
	public function create_campaign( array $args ) {
		return $this->post( '/api/v2/campaigns', $args );
	}

	/**
	 * GET /api/v2/campaigns/{id}/metrics
	 *
	 * @param string $id Campaign id.
	 * @return array array( $data, $error )
	 */
	public function campaign_metrics( $id ) {
		return $this->get( '/api/v2/campaigns/' . rawurlencode( (string) $id ) . '/metrics' );
	}

	/**
	 * POST /api/v2/campaigns/{id}/prompts
	 *
	 * @param string $id         Campaign id.
	 * @param array  $prompt_ids Prompt ids to attach.
	 * @return array array( $data, $error )
	 */
	public function campaign_add_prompts( $id, array $prompt_ids ) {
		return $this->post(
			'/api/v2/campaigns/' . rawurlencode( (string) $id ) . '/prompts',
			array( 'promptIds' => array_values( $prompt_ids ) )
		);
	}

	/**
	 * POST /api/v2/prompts
	 *
	 * @param string $template Prompt template text.
	 * @param array  $tags     Optional tags.
	 * @return array array( $data, $error )
	 */
	public function create_prompt( $template, array $tags = array() ) {
		$body = array( 'template' => (string) $template );
		if ( ! empty( $tags ) ) {
			$body['tags'] = array_values( $tags );
		}
		return $this->post( '/api/v2/prompts', $body );
	}

	/**
	 * POST /api/v2/crawlers/ingest
	 *
	 * Pushes aggregated AI-crawler telemetry (bots only, no visitor data):
	 *   { domain, days: [{ date, bots: [{ bot, kind, hits, verified_hits,
	 *     errors, top_paths: [{path, hits}] }] }] }
	 * The server upserts per day, so re-sending the same day is safe.
	 *
	 * @param array $payload The ingest payload.
	 * @return array array( $data, $error )
	 */
	public function crawlers_ingest( array $payload ) {
		return $this->post( '/api/v2/crawlers/ingest', $payload );
	}

	/**
	 * POST /api/v2/annotations
	 *
	 * @param array $args { scope, scopeId, label, note?, kind?, date? }.
	 * @return array array( $data, $error )
	 */
	public function create_annotation( array $args ) {
		return $this->post( '/api/v2/annotations', $args );
	}
}
