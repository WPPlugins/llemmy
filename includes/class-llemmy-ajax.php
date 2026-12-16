<?php
/**
 * AJAX handlers (admin-ajax) for the llemmy plugin.
 *
 * Every handler:
 *   1. verifies the nonce with check_ajax_referer( 'llemmy_nonce' )
 *   2. checks a capability (manage_options for settings/dashboard,
 *      edit_posts for brief generation, Content Studio and Campaigns)
 *   3. sanitizes all input
 *   4. calls llemmy via Llemmy_Api (server-side; secret key never leaves PHP)
 *   5. returns wp_send_json_success / wp_send_json_error
 *
 * The secret API key is never localized to JS. Only a nonce, ajaxurl,
 * base_url and non-secret display data are exposed to the browser.
 *
 * @package Llemmy
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class Llemmy_Ajax
 */
class Llemmy_Ajax {

	/**
	 * Nonce action shared by all handlers.
	 *
	 * @var string
	 */
	const NONCE = 'llemmy_nonce';

	/**
	 * Register the AJAX actions.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'wp_ajax_llemmy_test_connection', array( $this, 'test_connection' ) );
		add_action( 'wp_ajax_llemmy_save_connection', array( $this, 'save_connection' ) );
		add_action( 'wp_ajax_llemmy_save_aiready', array( $this, 'save_aiready' ) );
		add_action( 'wp_ajax_llemmy_save_crawlers', array( $this, 'save_crawlers' ) );
		add_action( 'wp_ajax_llemmy_readiness_toggle', array( $this, 'readiness_toggle' ) );
		add_action( 'wp_ajax_llemmy_dismiss_review', array( $this, 'dismiss_review' ) );
		add_action( 'wp_ajax_llemmy_indexnow_test', array( $this, 'indexnow_test' ) );
		add_action( 'wp_ajax_llemmy_dashboard_data', array( $this, 'dashboard_data' ) );
		add_action( 'wp_ajax_llemmy_metric_series', array( $this, 'metric_series' ) );
		add_action( 'wp_ajax_llemmy_tag_funnel', array( $this, 'tag_funnel' ) );
		add_action( 'wp_ajax_llemmy_recheck_tag', array( $this, 'recheck_tag' ) );
		add_action( 'wp_ajax_llemmy_generate_brief', array( $this, 'generate_brief' ) );

		// Content Studio.
		add_action( 'wp_ajax_llemmy_opportunities', array( $this, 'opportunities' ) );
		add_action( 'wp_ajax_llemmy_studio_brief', array( $this, 'studio_brief' ) );
		add_action( 'wp_ajax_llemmy_create_draft', array( $this, 'create_draft' ) );

		// Campaigns.
		add_action( 'wp_ajax_llemmy_campaigns', array( $this, 'campaigns' ) );
		add_action( 'wp_ajax_llemmy_create_campaign', array( $this, 'create_campaign' ) );
		add_action( 'wp_ajax_llemmy_campaign_metrics', array( $this, 'campaign_metrics' ) );
	}

	/**
	 * Shared guard: verify nonce + capability. Dies via wp_send_json_error
	 * when the check fails.
	 *
	 * @param string $capability Required capability.
	 * @return void
	 */
	private function guard( $capability ) {
		// check_ajax_referer dies with -1 on failure by default; make it JSON.
		if ( ! check_ajax_referer( self::NONCE, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed. Please reload the page.', 'llemmy' ) ), 403 );
		}
		if ( ! current_user_can( $capability ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do that.', 'llemmy' ) ), 403 );
		}
	}

	/**
	 * Read a POST field, sanitized as text.
	 *
	 * Only ever called after guard() has verified the AJAX nonce and the
	 * caller capability, hence the NonceVerification ignores below.
	 *
	 * @param string $key      Field name.
	 * @param string $fallback Default value.
	 * @return string
	 */
	private function post_text( $key, $fallback = '' ) {
		if ( ! isset( $_POST[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in guard().
			return $fallback;
		}
		return sanitize_text_field( wp_unslash( $_POST[ $key ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in guard().
	}

	/**
	 * Read a POST field, sanitized as multi-line text.
	 *
	 * Only ever called after guard() has verified the AJAX nonce.
	 *
	 * @param string $key Field name.
	 * @return string
	 */
	private function post_textarea( $key ) {
		if ( ! isset( $_POST[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in guard().
			return '';
		}
		return sanitize_textarea_field( wp_unslash( $_POST[ $key ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in guard().
	}

	/**
	 * Read a POST field that is an array of strings, each sanitized as text.
	 *
	 * Non-array input and empty values are dropped; the result is re-indexed.
	 * Only ever called after guard() has verified the AJAX nonce.
	 *
	 * @param string $key Field name.
	 * @return array List of sanitized, non-empty strings.
	 */
	private function post_text_array( $key ) {
		if ( ! isset( $_POST[ $key ] ) || ! is_array( $_POST[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in guard().
			return array();
		}
		$raw = wp_unslash( $_POST[ $key ] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce verified in guard(); sanitized per element below.
		$out = array();
		foreach ( (array) $raw as $value ) {
			$value = sanitize_text_field( (string) $value );
			if ( '' !== $value ) {
				$out[] = $value;
			}
		}
		return array_values( $out );
	}

	/**
	 * Build the error payload for a failed brief generation.
	 *
	 * A plan/quota rejection (HTTP 403) carries a pricing link and an is_quota
	 * flag so the UI can offer an upgrade and stop batch runs; transport or
	 * server errors stay plain so a timeout never shows "See plans".
	 *
	 * @param Llemmy_Api $api   The client that made the call.
	 * @param string     $error The error message.
	 * @return array
	 */
	private function brief_error_payload( $api, $error ) {
		$payload = array(
			'message'  => $error,
			'is_quota' => false,
		);
		// 403 = plan/deep-analysis gate; 429 = the daily AI token budget.
		// Both are quota rejections: offer the upgrade link and stop batches.
		if ( in_array( $api->last_status(), array( 403, 429 ), true ) ) {
			$payload['is_quota']    = true;
			$payload['pricing_url'] = esc_url_raw( Llemmy_Settings::get_base_url() . '/pricing' );
		}
		return $payload;
	}

	/**
	 * Turn a raw connect-flow API error into an actionable message.
	 *
	 * A 401/403 means the key itself was rejected; a status of 0 means the
	 * request never got a response (bad base URL, DNS, blocked outbound HTTP).
	 * Everything else passes through untouched.
	 *
	 * @param Llemmy_Api $api      The client that made the call.
	 * @param string     $error    The raw error message.
	 * @param string     $base_url The base URL that was called.
	 * @return string
	 */
	private function connect_error_message( $api, $error, $base_url ) {
		$status = $api->last_status();
		if ( in_array( $status, array( 401, 403 ), true ) ) {
			return __( 'llemmy did not accept that API key. Copy the full key from your llemmy account under Settings, then API Keys, and paste it again.', 'llemmy' );
		}
		if ( 0 === $status ) {
			return sprintf(
				/* translators: 1: base URL, 2: transport error detail */
				__( 'Could not reach llemmy at %1$s (%2$s). Check the base URL and that your server can make outbound HTTPS requests.', 'llemmy' ),
				$base_url,
				$error
			);
		}
		return $error;
	}

	/*
	 * ------------------------------------------------------------------
	 *  test_connection: validate a key + return the project list.
	 * ------------------------------------------------------------------
	 */

	/**
	 * Test an API key (posted, or the stored one) and list projects.
	 *
	 * @return void
	 */
	public function test_connection() {
		$this->guard( 'manage_options' );

		$base_url = $this->post_text( 'base_url' );
		$base_url = ( '' !== $base_url ) ? esc_url_raw( $base_url ) : Llemmy_Settings::get_base_url();
		$base_url = untrailingslashit( $base_url );
		if ( '' === $base_url ) {
			$base_url = Llemmy_Settings::DEFAULT_BASE_URL;
		}
		if ( ! Llemmy_Settings::is_allowed_base_url( $base_url ) ) {
			wp_send_json_error( array( 'message' => __( 'The llemmy server address must start with https://.', 'llemmy' ) ) );
		}

		// If no key was posted, fall back to the stored one.
		$api_key = $this->post_text( 'api_key' );
		if ( '' === $api_key ) {
			$api_key = Llemmy_Settings::get_api_key();
		}
		if ( '' === $api_key ) {
			wp_send_json_error( array( 'message' => __( 'Enter an API key first.', 'llemmy' ) ) );
		}

		$api                  = new Llemmy_Api( $api_key, $base_url, '' );
		list( $data, $error ) = $api->list_projects();

		if ( '' !== $error ) {
			wp_send_json_error( array( 'message' => $this->connect_error_message( $api, $error, $base_url ) ) );
		}

		$projects = array();
		if ( is_array( $data ) ) {
			foreach ( $data as $project ) {
				if ( ! is_array( $project ) || empty( $project['id'] ) ) {
					continue;
				}
				$projects[] = array(
					'id'     => sanitize_text_field( (string) $project['id'] ),
					'name'   => isset( $project['name'] ) ? sanitize_text_field( (string) $project['name'] ) : (string) $project['id'],
					'domain' => isset( $project['domain'] ) ? sanitize_text_field( (string) $project['domain'] ) : '',
				);
			}
		}

		wp_send_json_success( array( 'projects' => $projects ) );
	}

	/*
	 * ------------------------------------------------------------------
	 *  save_connection: test key -> register site -> persist everything.
	 * ------------------------------------------------------------------
	 */

	/**
	 * Save the connection: validate key + project, register the site,
	 * store the key encrypted, run an external-tag re-check.
	 *
	 * @return void
	 */
	public function save_connection() {
		$this->guard( 'manage_options' );

		$base_url = $this->post_text( 'base_url' );
		$base_url = ( '' !== $base_url ) ? esc_url_raw( $base_url ) : Llemmy_Settings::DEFAULT_BASE_URL;
		$base_url = untrailingslashit( $base_url );
		if ( '' === $base_url ) {
			$base_url = Llemmy_Settings::DEFAULT_BASE_URL;
		}
		if ( ! Llemmy_Settings::is_allowed_base_url( $base_url ) ) {
			wp_send_json_error( array( 'message' => __( 'The llemmy server address must start with https://.', 'llemmy' ) ) );
		}

		$project_id  = $this->post_text( 'project_id' );
		$managed_by  = $this->post_text( 'managed_by' );
		$tag_enabled = '1' === $this->post_text( 'tag_enabled' );
		$show_badge  = '1' === $this->post_text( 'show_badge' );

		// If a new key was posted, use and store it; else keep the stored one.
		$posted_key = $this->post_text( 'api_key' );
		$api_key    = ( '' !== $posted_key ) ? $posted_key : Llemmy_Settings::get_api_key();

		if ( '' === $api_key ) {
			wp_send_json_error( array( 'message' => __( 'Enter an API key first.', 'llemmy' ) ) );
		}
		if ( '' === $project_id ) {
			wp_send_json_error( array( 'message' => __( 'Choose a project first.', 'llemmy' ) ) );
		}

		// Verify the key + project by listing projects and matching.
		$api                      = new Llemmy_Api( $api_key, $base_url, $project_id );
		list( $projects, $error ) = $api->list_projects();
		if ( '' !== $error ) {
			wp_send_json_error( array( 'message' => $this->connect_error_message( $api, $error, $base_url ) ) );
		}

		$project_name = '';
		if ( is_array( $projects ) ) {
			foreach ( $projects as $project ) {
				if ( is_array( $project ) && isset( $project['id'] ) && (string) $project['id'] === $project_id ) {
					$project_name = isset( $project['name'] ) ? sanitize_text_field( (string) $project['name'] ) : $project_id;
					break;
				}
			}
		}
		if ( '' === $project_name ) {
			wp_send_json_error( array( 'message' => __( 'That project was not found for this API key.', 'llemmy' ) ) );
		}

		// Register the site (idempotent get-or-create).
		$domain    = wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		$domain    = is_string( $domain ) ? $domain : '';
		$site_name = sanitize_text_field( get_bloginfo( 'name' ) );

		list( $site_data, $site_error ) = $api->register_site( $domain, $site_name );
		if ( '' !== $site_error ) {
			wp_send_json_error( array( 'message' => $site_error ) );
		}

		$site_key = '';
		if ( is_array( $site_data ) && ! empty( $site_data['site_key'] ) ) {
			$site_key = sanitize_text_field( (string) $site_data['site_key'] );
		}

		// Persist everything.
		Llemmy_Settings::set_api_key( $api_key );
		Llemmy_Settings::update(
			array(
				'base_url'    => $base_url,
				'project_id'  => $project_id,
				'managed_by'  => $managed_by,
				'tag_enabled' => $tag_enabled,
				'show_badge'  => $show_badge,
			)
		);
		update_option( 'llemmy_project_name', $project_name, false );
		update_option( 'llemmy_site_domain', $domain, false );
		if ( '' !== $site_key ) {
			Llemmy_Tag::set_site_key( $site_key );
		}

		// Refresh entitlements now that the key/project are stored, so the UI
		// and the front-end badge reflect the current plan immediately.
		$ent = Llemmy_Entitlements::refresh();

		// A (re)connect changes what the network overview should show for this
		// site; drop its cached headline metric so the next view refetches.
		delete_transient( Llemmy_Network::METRIC_TRANSIENT );
		Llemmy_Readiness::mark_connected();

		// Scan the front end for a pre-existing tag so we do not double-inject.
		list( $detected ) = Llemmy_Tag::recheck_external();

		wp_send_json_success(
			array(
				'message'              => __( 'Connected to llemmy.', 'llemmy' ),
				'project_name'         => $project_name,
				'key_hint'             => Llemmy_Settings::masked_hint(),
				'external_tag'         => (bool) $detected,
				'will_inject'          => Llemmy_Tag::will_inject(),
				'plan'                 => isset( $ent['plan'] ) ? (string) $ent['plan'] : 'free',
				'paid'                 => ! empty( $ent['paid'] ),
				'can_generate'         => ! empty( $ent['features']['generation'] ),
				'can_campaigns'        => ! empty( $ent['features']['campaigns'] ),
				'remove_badge_allowed' => ! empty( $ent['features']['remove_badge_allowed'] ),
			)
		);
	}

	/*
	 * ------------------------------------------------------------------
	 *  save_aiready: persist the AI readiness toggles.
	 * ------------------------------------------------------------------
	 */

	/**
	 * Save the AI readiness toggles (schema, robots.txt, llms.txt). These are
	 * local features and need no llemmy connection. Toggling llms.txt
	 * schedules a rewrite flush for the next load; rules are never flushed on
	 * a normal page view.
	 *
	 * @return void
	 */
	public function save_aiready() {
		$this->guard( 'manage_options' );

		$schema = '1' === $this->post_text( 'schema' );
		$robots = '1' === $this->post_text( 'robots' );
		$llms   = '1' === $this->post_text( 'llms' );

		$llms_was = Llemmy_AIReady::llms_enabled();

		Llemmy_Settings::update(
			array(
				'aiready_schema' => $schema,
				'aiready_robots' => $robots,
				'aiready_llms'   => $llms,
			)
		);

		if ( $llms_was !== $llms ) {
			Llemmy_AIReady::schedule_rewrite_flush();
			delete_transient( Llemmy_AIReady::LLMS_TRANSIENT );
		}

		wp_send_json_success(
			array(
				'message'  => __( 'AI readiness settings saved.', 'llemmy' ),
				'llms_url' => esc_url_raw( home_url( '/llms.txt' ) ),
			)
		);
	}

	/*
	 * ------------------------------------------------------------------
	 *  save_crawlers: crawler-telemetry + IndexNow toggles.
	 * ------------------------------------------------------------------
	 */

	/**
	 * Save the "Track AI crawler visits" and IndexNow toggles. Enabling
	 * IndexNow ensures a key exists and schedules the rewrite flush that
	 * makes the key file reachable.
	 *
	 * @return void
	 */
	public function save_crawlers() {
		$this->guard( 'manage_options' );

		$crawlers = '1' === $this->post_text( 'crawler_tracking' );
		$indexnow = '1' === $this->post_text( 'indexnow' );

		$indexnow_was = Llemmy_Settings::is_indexnow_enabled();
		$ping         = '1' === $this->post_text( 'install_ping' );
		$ping_was     = Llemmy_Settings::is_install_ping_enabled();

		Llemmy_Settings::update(
			array(
				'crawler_tracking' => $crawlers,
				'indexnow_enabled' => $indexnow,
				'install_ping'     => $ping,
			)
		);

		Llemmy_Ping::apply( $ping, $ping_was );

		if ( $indexnow ) {
			// ensure_key() schedules a rewrite flush when it mints a new key;
			// re-enabling with an existing key needs the flush for the rule.
			Llemmy_Indexnow::ensure_key();
			if ( ! $indexnow_was ) {
				Llemmy_AIReady::schedule_rewrite_flush();
			}
		} elseif ( $indexnow_was ) {
			// Toggled off: drop the key-file rule on the next load.
			Llemmy_AIReady::schedule_rewrite_flush();
		}

		if ( $crawlers ) {
			Llemmy_Crawlers::ensure_cron();
		}

		wp_send_json_success(
			array(
				'message' => __( 'Crawler and IndexNow settings saved.', 'llemmy' ),
			)
		);
	}

	/*
	 * ------------------------------------------------------------------
	 *  readiness_toggle: one-click enable from the readiness checklist.
	 * ------------------------------------------------------------------
	 */

	/**
	 * Enable ONE readiness feature from the dashboard checklist and return the
	 * re-rendered panel. Enable-only by design: the checklist's "Turn on"
	 * button is an explicit, informed opt-in (external-service rows carry
	 * their endpoint disclosure right on the row); turning features off stays
	 * on the settings screen. Side effects mirror save_aiready/save_crawlers.
	 *
	 * @return void
	 */
	public function readiness_toggle() {
		$this->guard( 'manage_options' );

		$feature = $this->post_text( 'feature' );

		switch ( $feature ) {
			case 'schema':
				Llemmy_Settings::update( array( 'aiready_schema' => true ) );
				break;
			case 'robots':
				Llemmy_Settings::update( array( 'aiready_robots' => true ) );
				break;
			case 'llms':
				Llemmy_Settings::update( array( 'aiready_llms' => true ) );
				Llemmy_AIReady::schedule_rewrite_flush();
				delete_transient( Llemmy_AIReady::LLMS_TRANSIENT );
				break;
			case 'crawlers':
				Llemmy_Settings::update( array( 'crawler_tracking' => true ) );
				Llemmy_Crawlers::ensure_cron();
				break;
			case 'indexnow':
				$was = Llemmy_Settings::is_indexnow_enabled();
				Llemmy_Settings::update( array( 'indexnow_enabled' => true ) );
				Llemmy_Indexnow::ensure_key();
				if ( ! $was ) {
					Llemmy_AIReady::schedule_rewrite_flush();
				}
				break;
			default:
				wp_send_json_error( array( 'message' => __( 'Unknown readiness feature.', 'llemmy' ) ), 400 );
		}

		ob_start();
		Llemmy_Readiness::render_panel();
		$html = ob_get_clean();

		wp_send_json_success(
			array(
				'message' => __( 'Done. Score updated.', 'llemmy' ),
				'html'    => $html,
			)
		);
	}

	/**
	 * Dismiss the review ask forever.
	 *
	 * @return void
	 */
	public function dismiss_review() {
		$this->guard( 'manage_options' );
		update_option( Llemmy_Readiness::REVIEW_DISMISSED_OPTION, 1, false );
		wp_send_json_success( array( 'message' => __( 'Dismissed.', 'llemmy' ) ) );
	}

	/*
	 * ------------------------------------------------------------------
	 *  indexnow_test: send a test ping for the home URL.
	 * ------------------------------------------------------------------
	 */

	/**
	 * Send a test IndexNow ping and report the response code.
	 *
	 * @return void
	 */
	public function indexnow_test() {
		$this->guard( 'manage_options' );

		list( $status, $error ) = Llemmy_Indexnow::test_ping();

		if ( '' !== $error ) {
			wp_send_json_error( array( 'message' => $error ) );
		}

		if ( $status >= 200 && $status < 300 ) {
			$message = sprintf(
				/* translators: %d: HTTP status code */
				__( 'Ping accepted (HTTP %d). Acceptance does not guarantee or time indexing.', 'llemmy' ),
				$status
			);
			wp_send_json_success(
				array(
					'message' => $message,
					'status'  => $status,
				)
			);
		}

		$fail = sprintf(
			/* translators: %d: HTTP status code */
			__( 'IndexNow answered HTTP %d. A 403 usually means the key file is not reachable yet; check the key file link and your permalinks.', 'llemmy' ),
			$status
		);
		wp_send_json_error(
			array(
				'message' => $fail,
				'status'  => $status,
			)
		);
	}

	/*
	 * ------------------------------------------------------------------
	 *  dashboard_data: proxy overview + summary + citations + verify.
	 * ------------------------------------------------------------------
	 */

	/**
	 * Fetch everything the dashboard renders in one round trip.
	 *
	 * @return void
	 */
	public function dashboard_data() {
		$this->guard( 'manage_options' );

		$window          = absint( $this->post_text( 'window', '28' ) );
		$allowed_windows = array( 7, 14, 28, 90 );
		if ( ! in_array( $window, $allowed_windows, true ) ) {
			$window = 28;
		}

		$api = new Llemmy_Api();
		if ( ! $api->is_connected() ) {
			wp_send_json_error( array( 'message' => __( 'llemmy is not connected. Add your API key in settings.', 'llemmy' ) ) );
		}

		$out = array(
			'window'    => $window,
			'overview'  => null,
			'summary'   => null,
			'citations' => null,
			'verify'    => null,
			'errors'    => array(),
		);

		list( $overview, $overview_err ) = $api->stats_overview();
		if ( '' === $overview_err ) {
			$out['overview'] = $overview;
		} else {
			$out['errors']['overview'] = $overview_err;
		}

		list( $summary, $summary_err ) = $api->tag_summary( $window );
		if ( '' === $summary_err ) {
			$out['summary'] = $summary;
		} else {
			$out['errors']['summary'] = $summary_err;
		}

		$site_host                         = wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		list( $citations, $citations_err ) = $api->stats_citations( 20, is_string( $site_host ) ? $site_host : '' );
		if ( '' === $citations_err ) {
			$out['citations'] = $this->enrich_cited_pages_edit_links( $citations );
		} else {
			$out['errors']['citations'] = $citations_err;
		}

		$site_key = Llemmy_Tag::get_site_key();
		if ( '' !== $site_key ) {
			list( $verify, $verify_err ) = $api->verify_site( $site_key );
			if ( '' === $verify_err ) {
				$out['verify'] = $verify;
			} else {
				$out['errors']['verify'] = $verify_err;
			}
		}

		// Non-secret local health context.
		$out['tag'] = array(
			'enabled'      => Llemmy_Settings::is_tag_enabled(),
			'has_site_key' => ( '' !== $site_key ),
			'external'     => Llemmy_Tag::external_detected(),
			'will_inject'  => Llemmy_Tag::will_inject(),
		);

		wp_send_json_success( $out );
	}

	/**
	 * For each of the site's own pages that won AI citations, resolve the public
	 * URL to a local post and attach its wp-admin edit link, so a cited page is
	 * one click from the editor (see the content structure that won the citation).
	 * Pages that don't map to a local post keep only their public URL.
	 *
	 * @param mixed $citations Decoded /stats/citations payload.
	 * @return mixed Same payload with edit_url added to matching yourPages rows.
	 */
	private function enrich_cited_pages_edit_links( $citations ) {
		if ( ! is_array( $citations ) || empty( $citations['yourPages'] ) || ! is_array( $citations['yourPages'] ) ) {
			return $citations;
		}
		foreach ( $citations['yourPages'] as $i => $page ) {
			if ( empty( $page['url'] ) ) {
				continue;
			}
			// url_to_postid matches the absolute URL against home_url() (permalinks,
			// pages, CPTs); returns 0 when it isn't a local post.
			$post_id = url_to_postid( $page['url'] );
			if ( $post_id && current_user_can( 'edit_post', $post_id ) ) {
				$edit = get_edit_post_link( $post_id, 'raw' );
				if ( $edit ) {
					$citations['yourPages'][ $i ]['edit_url'] = $edit;
				}
			}
		}
		return $citations;
	}

	/*
	 * ------------------------------------------------------------------
	 *  metric_series: proxy the visibility/SoV/citation/position/sentiment
	 *  time series (you vs competitors) for the "Visibility over time" band.
	 * ------------------------------------------------------------------
	 */

	/**
	 * Fetch the per-metric, per-brand time series for the dashboard trend charts.
	 *
	 * Raw pass-through of the llemmy API response, same as dashboard_data: the
	 * shape (buckets + metrics{...brands{...points{value,n,ciLow,ciHigh}}})
	 * already carries n/CI per point, and every value renders via textContent
	 * client-side, never innerHTML, so no field whitelist is needed here.
	 *
	 * @return void
	 */
	public function metric_series() {
		$this->guard( 'manage_options' );

		$range          = $this->post_text( 'range', '30d' );
		$allowed_ranges = array( '7d', '30d', '90d', 'all' );
		if ( ! in_array( $range, $allowed_ranges, true ) ) {
			$range = '30d';
		}

		$api = new Llemmy_Api();
		if ( ! $api->is_connected() ) {
			wp_send_json_error( array( 'message' => __( 'llemmy is not connected. Add your API key in settings.', 'llemmy' ) ) );
		}

		list( $data, $error ) = $api->metric_series( $range, 'day' );
		if ( '' !== $error ) {
			wp_send_json_error( array( 'message' => $error ) );
		}

		wp_send_json_success( is_array( $data ) ? $data : array() );
	}

	/*
	 * ------------------------------------------------------------------
	 *  tag_funnel: proxy the AI-vs-organic on-site conversion funnel.
	 * ------------------------------------------------------------------
	 */

	/**
	 * Fetch the windowed AI-vs-organic on-site conversion funnel.
	 *
	 * Raw pass-through, same rationale as metric_series() above.
	 *
	 * @return void
	 */
	public function tag_funnel() {
		$this->guard( 'manage_options' );

		$window = absint( $this->post_text( 'window', '28' ) );
		if ( $window < 1 || $window > 90 ) {
			$window = 28;
		}

		$api = new Llemmy_Api();
		if ( ! $api->is_connected() ) {
			wp_send_json_error( array( 'message' => __( 'llemmy is not connected. Add your API key in settings.', 'llemmy' ) ) );
		}

		list( $data, $error ) = $api->tag_funnel( $window );
		if ( '' !== $error ) {
			wp_send_json_error( array( 'message' => $error ) );
		}

		wp_send_json_success( is_array( $data ) ? $data : array() );
	}

	/*
	 * ------------------------------------------------------------------
	 *  recheck_tag: re-scan the home page for an external tag.
	 * ------------------------------------------------------------------
	 */

	/**
	 * Re-run the external-tag scan and return the new state.
	 *
	 * @return void
	 */
	public function recheck_tag() {
		$this->guard( 'manage_options' );

		list( $detected, $error ) = Llemmy_Tag::recheck_external();

		if ( '' !== $error ) {
			wp_send_json_error( array( 'message' => $error ) );
		}

		wp_send_json_success(
			array(
				'external'    => (bool) $detected,
				'will_inject' => Llemmy_Tag::will_inject(),
				'message'     => $detected
					? __( 'A llemmy tag is already on your site. Auto-injection stays paused.', 'llemmy' )
					: __( 'No existing tag found. llemmy will inject the tag.', 'llemmy' ),
			)
		);
	}

	/*
	 * ------------------------------------------------------------------
	 *  generate_brief: POST /api/v2/content/brief for a post/page.
	 * ------------------------------------------------------------------
	 */

	/**
	 * Generate a content brief for a given post.
	 *
	 * @return void
	 */
	public function generate_brief() {
		$this->guard( 'edit_posts' );

		$post_id = absint( $this->post_text( 'post_id', '0' ) );
		$tone    = $this->post_text( 'tone', 'neutral' );

		// Whitelist tone values.
		$allowed_tones = array( 'neutral', 'professional', 'friendly', 'authoritative', 'conversational' );
		if ( ! in_array( $tone, $allowed_tones, true ) ) {
			$tone = 'neutral';
		}

		$title = '';
		$url   = '';
		if ( $post_id > 0 ) {
			// Per-post capability check.
			if ( ! current_user_can( 'edit_post', $post_id ) ) {
				wp_send_json_error( array( 'message' => __( 'You cannot edit this post.', 'llemmy' ) ), 403 );
			}
			$title     = sanitize_text_field( get_the_title( $post_id ) );
			$permalink = get_permalink( $post_id );
			$url       = $permalink ? esc_url_raw( $permalink ) : '';
		}

		// A title posted from an unsaved editor overrides the stored one.
		$posted_title = $this->post_text( 'title' );
		if ( '' !== $posted_title ) {
			$title = $posted_title;
		}

		$api = new Llemmy_Api();
		if ( ! $api->is_connected() ) {
			wp_send_json_error( array( 'message' => __( 'llemmy is not connected. Add your API key in settings.', 'llemmy' ) ) );
		}

		$args = array( 'tone' => $tone );
		if ( '' !== $title ) {
			$args['title'] = $title;
		}
		if ( '' !== $url ) {
			$args['url'] = $url;
		}

		list( $data, $error ) = $api->content_brief( $args );

		if ( '' !== $error ) {
			wp_send_json_error( $this->brief_error_payload( $api, $error ) );
		}

		$text = '';
		if ( is_array( $data ) && isset( $data['text'] ) ) {
			$text = (string) $data['text'];
		}
		if ( '' === $text ) {
			wp_send_json_error( array( 'message' => __( 'llemmy did not return a brief. Please try again.', 'llemmy' ) ) );
		}

		// Return the raw markdown text; the client escapes before rendering.
		wp_send_json_success( array( 'text' => $text ) );
	}

	/*
	 * ------------------------------------------------------------------
	 *  Content Studio: opportunities, brief, draft-create + track.
	 * ------------------------------------------------------------------
	 */

	/**
	 * Sanitize one opportunity from the llemmy API into the shape the client
	 * renders. Unknown fields are dropped; strings are text-sanitized.
	 *
	 * @param array $op Raw opportunity.
	 * @return array|null Clean opportunity, or null when it is not usable.
	 */
	private function clean_opportunity( $op ) {
		if ( ! is_array( $op ) ) {
			return null;
		}

		$type = isset( $op['type'] ) ? sanitize_text_field( (string) $op['type'] ) : '';
		if ( ! in_array( $type, array( 'visibility_gap', 'topic_gap' ), true ) ) {
			$type = 'topic_gap';
		}

		$keywords = array();
		if ( isset( $op['keywords'] ) && is_array( $op['keywords'] ) ) {
			foreach ( $op['keywords'] as $kw ) {
				$kw = sanitize_text_field( (string) $kw );
				if ( '' !== $kw ) {
					$keywords[] = $kw;
				}
			}
		}

		$metric = null;
		if ( isset( $op['metric'] ) && is_array( $op['metric'] ) && isset( $op['metric']['value'] ) && null !== $op['metric']['value'] ) {
			$metric = array(
				'value'  => is_numeric( $op['metric']['value'] ) ? (float) $op['metric']['value'] : null,
				'n'      => ( isset( $op['metric']['n'] ) && is_numeric( $op['metric']['n'] ) ) ? (int) $op['metric']['n'] : null,
				'ciLow'  => ( isset( $op['metric']['ciLow'] ) && is_numeric( $op['metric']['ciLow'] ) ) ? (float) $op['metric']['ciLow'] : null,
				'ciHigh' => ( isset( $op['metric']['ciHigh'] ) && is_numeric( $op['metric']['ciHigh'] ) ) ? (float) $op['metric']['ciHigh'] : null,
			);
		}

		return array(
			'type'     => $type,
			'title'    => isset( $op['title'] ) ? sanitize_text_field( (string) $op['title'] ) : '',
			'why'      => isset( $op['why'] ) ? sanitize_text_field( (string) $op['why'] ) : '',
			'prompt'   => isset( $op['prompt'] ) ? sanitize_textarea_field( (string) $op['prompt'] ) : '',
			'promptId' => isset( $op['promptId'] ) ? sanitize_text_field( (string) $op['promptId'] ) : '',
			'keywords' => array_values( $keywords ),
			'metric'   => $metric,
		);
	}

	/**
	 * GET the list of content opportunities.
	 *
	 * @return void
	 */
	public function opportunities() {
		$this->guard( 'edit_posts' );

		$api = new Llemmy_Api();
		if ( ! $api->is_connected() ) {
			wp_send_json_error( array( 'message' => __( 'llemmy is not connected. Add your API key in settings.', 'llemmy' ) ) );
		}

		list( $data, $error ) = $api->opportunities( 20 );
		if ( '' !== $error ) {
			wp_send_json_error( array( 'message' => $error ) );
		}

		$list = array();
		$raw  = ( is_array( $data ) && isset( $data['opportunities'] ) && is_array( $data['opportunities'] ) )
			? $data['opportunities']
			: array();
		foreach ( $raw as $op ) {
			$clean = $this->clean_opportunity( $op );
			if ( null !== $clean ) {
				$list[] = $clean;
			}
		}

		wp_send_json_success( array( 'opportunities' => $list ) );
	}

	/**
	 * Generate a brief for an opportunity (title + topic + keywords + tone).
	 *
	 * @return void
	 */
	public function studio_brief() {
		$this->guard( 'edit_posts' );

		$title    = $this->post_text( 'title' );
		$topic    = $this->post_textarea( 'topic' );
		$keywords = $this->post_text_array( 'keywords' );
		$tone     = $this->post_text( 'tone', 'neutral' );

		$allowed_tones = array( 'neutral', 'professional', 'friendly', 'authoritative', 'conversational' );
		if ( ! in_array( $tone, $allowed_tones, true ) ) {
			$tone = 'neutral';
		}

		if ( '' === $title && '' === $topic ) {
			wp_send_json_error( array( 'message' => __( 'This opportunity has nothing to brief on yet.', 'llemmy' ) ) );
		}

		$api = new Llemmy_Api();
		if ( ! $api->is_connected() ) {
			wp_send_json_error( array( 'message' => __( 'llemmy is not connected. Add your API key in settings.', 'llemmy' ) ) );
		}

		$args = array( 'tone' => $tone );
		if ( '' !== $title ) {
			$args['title'] = $title;
		}
		if ( '' !== $topic ) {
			$args['topic'] = $topic;
		}
		if ( ! empty( $keywords ) ) {
			$args['keywords'] = $keywords;
		}

		list( $data, $error ) = $api->content_brief( $args );

		if ( '' !== $error ) {
			wp_send_json_error( $this->brief_error_payload( $api, $error ) );
		}

		$text = ( is_array( $data ) && isset( $data['text'] ) ) ? (string) $data['text'] : '';
		if ( '' === $text ) {
			wp_send_json_error( array( 'message' => __( 'llemmy did not return a brief. Please try again.', 'llemmy' ) ) );
		}

		wp_send_json_success( array( 'text' => $text ) );
	}

	/**
	 * Create a WordPress DRAFT from a brief and, when possible, attach the
	 * opportunity's tracked prompt to a campaign so effectiveness is measured.
	 *
	 * Never publishes: post_status is always 'draft'.
	 *
	 * @return void
	 */
	public function create_draft() {
		$this->guard( 'edit_posts' );

		// A capable user must be able to author a draft post.
		if ( ! current_user_can( 'publish_posts' ) && ! current_user_can( 'edit_posts' ) ) {
			wp_send_json_error( array( 'message' => __( 'You cannot create posts.', 'llemmy' ) ), 403 );
		}

		$title     = $this->post_text( 'title' );
		$brief     = isset( $_POST['brief'] ) ? wp_unslash( $_POST['brief'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce verified in guard(); markdown converted + wp_kses_post'd below.
		$brief     = is_string( $brief ) ? $brief : '';
		$prompt    = $this->post_textarea( 'prompt' );
		$prompt_id = $this->post_text( 'prompt_id' );

		// Campaign target: an existing id OR a new campaign name.
		$campaign_id   = $this->post_text( 'campaign_id' );
		$campaign_name = $this->post_text( 'campaign_name' );

		$title = trim( wp_strip_all_tags( $title ) );
		if ( '' === $title ) {
			$title = __( 'llemmy content draft', 'llemmy' );
		}
		if ( '' === trim( $brief ) ) {
			wp_send_json_error( array( 'message' => __( 'Generate a brief before creating a draft.', 'llemmy' ) ) );
		}

		// Convert markdown -> safe block HTML (wp_kses_post'd inside).
		$content = Llemmy_Content::markdown_to_blocks( $brief );

		$post_id = wp_insert_post(
			array(
				'post_title'   => $title,
				'post_content' => $content,
				'post_status'  => 'draft',
				'post_type'    => 'post',
			),
			true
		);

		if ( is_wp_error( $post_id ) ) {
			wp_send_json_error( array( 'message' => $post_id->get_error_message() ) );
		}
		$post_id = (int) $post_id;

		// -----------------------------------------------------------------
		// Track effectiveness: resolve a prompt id, attach it to a campaign,
		// and store both ids as post meta. Failures here do not lose the draft.
		// -----------------------------------------------------------------
		$tracked_campaign = '';
		$tracked_prompt   = '';
		$track_notice     = '';

		$wants_tracking = ( '' !== $campaign_id || '' !== $campaign_name );

		if ( $wants_tracking ) {
			$api = new Llemmy_Api();
			if ( ! $api->is_connected() ) {
				$track_notice = __( 'Draft created. llemmy is not connected, so it was not tracked.', 'llemmy' );
			} else {
				// 1) Resolve the prompt id.
				$resolved_prompt = $prompt_id;
				if ( '' === $resolved_prompt && '' !== $prompt ) {
					list( $pdata, $perr ) = $api->create_prompt( $prompt );
					if ( '' === $perr && is_array( $pdata ) && ! empty( $pdata['id'] ) ) {
						$resolved_prompt = sanitize_text_field( (string) $pdata['id'] );
					} else {
						$track_notice = __( 'Draft created, but the tracked prompt could not be created in llemmy.', 'llemmy' );
					}
				}

				// Topic gaps have no prompt text/id: draft only, skip tracking.
				if ( '' === $resolved_prompt ) {
					if ( '' === $track_notice ) {
						$track_notice = __( 'Draft created. This opportunity has no tracked prompt, so campaign tracking was skipped.', 'llemmy' );
					}
				} else {
					// 2) Attach the prompt to a campaign (existing or new).
					$resolved_campaign = '';
					if ( '' !== $campaign_id ) {
						list( , $cerr ) = $api->campaign_add_prompts( $campaign_id, array( $resolved_prompt ) );
						if ( '' === $cerr ) {
							$resolved_campaign = $campaign_id;
						} else {
							$track_notice = $cerr;
						}
					} else {
						list( $cdata, $cerr ) = $api->create_campaign(
							array(
								'name'      => $campaign_name,
								'promptIds' => array( $resolved_prompt ),
							)
						);
						if ( '' === $cerr && is_array( $cdata ) && ! empty( $cdata['id'] ) ) {
							$resolved_campaign = sanitize_text_field( (string) $cdata['id'] );
						} else {
							$track_notice = ( '' !== $cerr ) ? $cerr : __( 'Draft created, but the campaign could not be created.', 'llemmy' );
						}
					}

					// 3) Store the linkage as post meta.
					if ( '' !== $resolved_campaign ) {
						update_post_meta( $post_id, Llemmy_Content::META_CAMPAIGN, $resolved_campaign );
						update_post_meta( $post_id, Llemmy_Content::META_PROMPT, $resolved_prompt );
						$tracked_campaign = $resolved_campaign;
						$tracked_prompt   = $resolved_prompt;
					}
				}
			}
		}

		$edit_url = get_edit_post_link( $post_id, 'raw' );

		wp_send_json_success(
			array(
				'post_id'  => $post_id,
				'edit_url' => $edit_url ? (string) $edit_url : '',
				'title'    => $title,
				'tracked'  => ( '' !== $tracked_campaign ),
				'campaign' => $tracked_campaign,
				'prompt'   => $tracked_prompt,
				'notice'   => $track_notice,
			)
		);
	}

	/*
	 * ------------------------------------------------------------------
	 *  Campaigns: list, create, metrics + local posts.
	 * ------------------------------------------------------------------
	 */

	/**
	 * Sanitize a campaign summary row from the llemmy API.
	 *
	 * @param array $c Raw campaign.
	 * @return array|null
	 */
	private function clean_campaign( $c ) {
		if ( ! is_array( $c ) || empty( $c['id'] ) ) {
			return null;
		}
		return array(
			'id'          => sanitize_text_field( (string) $c['id'] ),
			'name'        => isset( $c['name'] ) ? sanitize_text_field( (string) $c['name'] ) : (string) $c['id'],
			'description' => isset( $c['description'] ) ? sanitize_text_field( (string) $c['description'] ) : '',
			'status'      => isset( $c['status'] ) ? sanitize_text_field( (string) $c['status'] ) : '',
			'startDate'   => isset( $c['start_date'] ) ? sanitize_text_field( (string) $c['start_date'] ) : '',
			'promptCount' => ( isset( $c['promptCount'] ) && is_numeric( $c['promptCount'] ) ) ? (int) $c['promptCount'] : 0,
		);
	}

	/**
	 * GET the list of campaigns.
	 *
	 * @return void
	 */
	public function campaigns() {
		$this->guard( 'edit_posts' );

		$api = new Llemmy_Api();
		if ( ! $api->is_connected() ) {
			wp_send_json_error( array( 'message' => __( 'llemmy is not connected. Add your API key in settings.', 'llemmy' ) ) );
		}

		list( $data, $error ) = $api->list_campaigns();
		if ( '' !== $error ) {
			wp_send_json_error( array( 'message' => $error ) );
		}

		$list = array();
		if ( is_array( $data ) ) {
			foreach ( $data as $c ) {
				$clean = $this->clean_campaign( $c );
				if ( null !== $clean ) {
					$list[] = $clean;
				}
			}
		}

		wp_send_json_success( array( 'campaigns' => $list ) );
	}

	/**
	 * Create a new campaign.
	 *
	 * @return void
	 */
	public function create_campaign() {
		// Campaigns are created in the connected llemmy account, so this needs
		// more than draft-writing rights. Filterable for sites that want it wider.
		$this->guard( (string) apply_filters( 'llemmy_campaign_capability', 'publish_posts' ) );

		$name = $this->post_text( 'name' );
		$desc = $this->post_textarea( 'description' );
		if ( '' === $name ) {
			wp_send_json_error( array( 'message' => __( 'Enter a campaign name.', 'llemmy' ) ) );
		}

		$api = new Llemmy_Api();
		if ( ! $api->is_connected() ) {
			wp_send_json_error( array( 'message' => __( 'llemmy is not connected. Add your API key in settings.', 'llemmy' ) ) );
		}

		$args = array( 'name' => $name );
		if ( '' !== $desc ) {
			$args['description'] = $desc;
		}

		list( $data, $error ) = $api->create_campaign( $args );
		if ( '' !== $error ) {
			wp_send_json_error( array( 'message' => $error ) );
		}

		$clean = $this->clean_campaign( is_array( $data ) ? $data : array() );
		if ( null === $clean ) {
			wp_send_json_error( array( 'message' => __( 'llemmy did not return the new campaign.', 'llemmy' ) ) );
		}

		wp_send_json_success( array( 'campaign' => $clean ) );
	}

	/**
	 * Sanitize a metric group ({value,n,ciLow,ciHigh}) from the API.
	 *
	 * @param mixed $m Raw metric.
	 * @return array|null
	 */
	private function clean_metric( $m ) {
		if ( ! is_array( $m ) || ! isset( $m['value'] ) || null === $m['value'] || ! is_numeric( $m['value'] ) ) {
			return null;
		}
		return array(
			'value'  => (float) $m['value'],
			'n'      => ( isset( $m['n'] ) && is_numeric( $m['n'] ) ) ? (int) $m['n'] : null,
			'ciLow'  => ( isset( $m['ciLow'] ) && is_numeric( $m['ciLow'] ) ) ? (float) $m['ciLow'] : null,
			'ciHigh' => ( isset( $m['ciHigh'] ) && is_numeric( $m['ciHigh'] ) ) ? (float) $m['ciHigh'] : null,
		);
	}

	/**
	 * Sanitize a baseline/current metric bundle.
	 *
	 * @param mixed $group Raw group with visibility/shareOfVoice/sentiment/citationRate.
	 * @return array
	 */
	private function clean_metric_group( $group ) {
		if ( ! is_array( $group ) ) {
			return array();
		}
		return array(
			'visibility'   => $this->clean_metric( isset( $group['visibility'] ) ? $group['visibility'] : null ),
			'shareOfVoice' => $this->clean_metric( isset( $group['shareOfVoice'] ) ? $group['shareOfVoice'] : null ),
			'sentiment'    => $this->clean_metric( isset( $group['sentiment'] ) ? $group['sentiment'] : null ),
			'citationRate' => $this->clean_metric( isset( $group['citationRate'] ) ? $group['citationRate'] : null ),
		);
	}

	/**
	 * GET a campaign's impact metrics + the local posts created against it.
	 *
	 * @return void
	 */
	public function campaign_metrics() {
		$this->guard( 'edit_posts' );

		$campaign_id = $this->post_text( 'campaign_id' );
		if ( '' === $campaign_id ) {
			wp_send_json_error( array( 'message' => __( 'No campaign selected.', 'llemmy' ) ) );
		}

		$api = new Llemmy_Api();
		if ( ! $api->is_connected() ) {
			wp_send_json_error( array( 'message' => __( 'llemmy is not connected. Add your API key in settings.', 'llemmy' ) ) );
		}

		list( $data, $error ) = $api->campaign_metrics( $campaign_id );
		if ( '' !== $error ) {
			wp_send_json_error( array( 'message' => $error ) );
		}

		$meta_in = ( is_array( $data ) && isset( $data['meta'] ) && is_array( $data['meta'] ) ) ? $data['meta'] : array();
		$meta    = array(
			'elapsedDays'  => ( isset( $meta_in['elapsedDays'] ) && is_numeric( $meta_in['elapsedDays'] ) ) ? (int) $meta_in['elapsedDays'] : null,
			'promptCount'  => ( isset( $meta_in['promptCount'] ) && is_numeric( $meta_in['promptCount'] ) ) ? (int) $meta_in['promptCount'] : null,
			'startDate'    => isset( $meta_in['startDate'] ) ? sanitize_text_field( (string) $meta_in['startDate'] ) : '',
			'primaryBrand' => isset( $meta_in['primaryBrand'] ) ? sanitize_text_field( (string) $meta_in['primaryBrand'] ) : '',
		);

		$out = array(
			'baseline'   => $this->clean_metric_group( isset( $data['baseline'] ) ? $data['baseline'] : null ),
			'current'    => $this->clean_metric_group( isset( $data['current'] ) ? $data['current'] : null ),
			'meta'       => $meta,
			'appUrl'     => esc_url_raw( Llemmy_Settings::get_base_url() . '/app/campaigns/' . rawurlencode( $campaign_id ) ),
			'localPosts' => Llemmy_Content::posts_for_campaign( $campaign_id ),
		);

		wp_send_json_success( $out );
	}
}
