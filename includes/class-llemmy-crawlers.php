<?php
/**
 * AI-crawler telemetry: count AI bot visits server-side, verify them against
 * published bot IP ranges where available, and surface the result in wp-admin.
 *
 * OFF BY DEFAULT — explicit opt-in (WordPress.org guidelines 7 & 9): the
 * whole feature, including the daily download of the published bot IP lists
 * from openai.com, is inert until the administrator enables the crawler
 * tracking toggle on the settings screen, where the external download is
 * disclosed. The IP-list fetch is a download only; nothing about the site
 * or its visitors is sent. Cloud sync additionally requires a connected,
 * entitled llemmy account (a service relationship the admin set up).
 *
 * What it records (custom table {prefix}llemmy_crawler_hits, one row per
 * day + bot + path + status):
 *  - bots ONLY, matched by User-Agent against a conservative, filterable
 *    table of known AI crawlers ('llemmy_ai_crawlers')
 *  - NO visitor data, ever: no IPs, no cookies, no human requests. The
 *    remote address is compared against published bot IP ranges in memory
 *    to set the verified counter and is never stored.
 *
 * Honest limits, stated in the UI: counts come from PHP requests, so a
 * full-page cache or CDN that serves a bot without reaching PHP is invisible
 * here. The numbers are a floor, not a census.
 *
 * A daily WP-cron job refreshes the published bot IP lists (OpenAI publishes
 * theirs; families without a published list simply stay unverified), prunes
 * rows older than 90 days, and, for accounts entitled to crawler analytics,
 * pushes the aggregated rows to llemmy for history + portfolio rollups.
 *
 * @package Llemmy
 */

defined( 'ABSPATH' ) || exit;

// Every query in this file targets ONE custom aggregate table whose name is $wpdb->prefix + the
// class constant self::TABLE (never user input); all values are passed through $wpdb->prepare().
// Table identifiers cannot be %s placeholders, so interpolating the trusted table name is safe and
// intentional throughout — suppress the interpolation warning file-wide rather than per-statement.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

/**
 * Class Llemmy_Crawlers
 */
class Llemmy_Crawlers {

	/**
	 * Custom table name, without the WordPress prefix.
	 *
	 * @var string
	 */
	const TABLE = 'llemmy_crawler_hits';

	/**
	 * Option marking the installed schema version (also serves as the
	 * "table exists" marker so hot paths never run SHOW TABLES).
	 *
	 * @var string
	 */
	const DB_VERSION_OPTION = 'llemmy_crawlers_db_version';

	/**
	 * Current schema version.
	 *
	 * @var string
	 */
	const DB_VERSION = '1';

	/**
	 * Daily cron hook: refresh IP lists, prune old rows, cloud-sync.
	 *
	 * @var string
	 */
	const CRON_HOOK = 'llemmy_crawlers_daily';

	/**
	 * Option caching the published bot IP ranges (per family), non-autoloaded.
	 *
	 * @var string
	 */
	const RANGES_OPTION = 'llemmy_crawler_ip_ranges';

	/**
	 * Option holding the last cloud-sync attempt: array( time, status, ok ).
	 *
	 * @var string
	 */
	const SYNC_STATUS_OPTION = 'llemmy_crawler_sync_status';

	/**
	 * Option holding a timestamp until which cloud sync is paused after the
	 * API said 403 (not entitled). Prevents a daily retry-loop against a
	 * plan gate.
	 *
	 * @var string
	 */
	const SYNC_BACKOFF_OPTION = 'llemmy_crawler_sync_backoff';

	/**
	 * How long a 403 pauses cloud sync, in seconds (7 days).
	 *
	 * @var int
	 */
	const SYNC_BACKOFF = 604800;

	/**
	 * Days of local history kept before pruning.
	 *
	 * @var int
	 */
	const RETENTION_DAYS = 90;

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register() {
		// Priority 0 on template_redirect: earliest point where is_404() is
		// reliable, still ahead of template output.
		add_action( 'template_redirect', array( $this, 'maybe_record' ), 0 );
		add_action( self::CRON_HOOK, array( $this, 'run_daily' ) );
	}

	/*
	 * ------------------------------------------------------------------
	 *  Bot table
	 * ------------------------------------------------------------------
	 */

	/**
	 * The known AI crawlers, one filterable array.
	 *
	 * Each entry: ua (User-Agent substring, matched case-insensitively),
	 * bot (canonical name), kind (training|retrieval|agent), family (key
	 * into the published-IP-list map, '' when the operator publishes none).
	 *
	 * kind:
	 *  - training:  bulk crawls that feed model training corpora
	 *  - retrieval: answer-time or search-index fetches (what shows up when
	 *    an AI engine actually cites you)
	 *  - agent:     agentic browsing. Deliberately empty by default: the major
	 *    operators currently route agent traffic through their -User agents
	 *    (ChatGPT-User, Claude-User, Perplexity-User), which are classed as
	 *    retrieval above. Add defensible agent UAs via the filter as they
	 *    are published.
	 *
	 * Note Google-Extended and Applebot-Extended are robots.txt control
	 * tokens more than distinct fetchers; they are matched here in case they
	 * ever appear in a UA, but normally record nothing.
	 *
	 * @return array
	 */
	public static function bot_table() {
		$table = array(
			// Training crawlers.
			array(
				'ua'     => 'GPTBot',
				'bot'    => 'GPTBot',
				'kind'   => 'training',
				'family' => 'openai-gptbot',
			),
			array(
				'ua'     => 'ClaudeBot',
				'bot'    => 'ClaudeBot',
				'kind'   => 'training',
				'family' => '',
			),
			array(
				'ua'     => 'Google-Extended',
				'bot'    => 'Google-Extended',
				'kind'   => 'training',
				'family' => '',
			),
			array(
				'ua'     => 'Applebot-Extended',
				'bot'    => 'Applebot-Extended',
				'kind'   => 'training',
				'family' => '',
			),
			array(
				'ua'     => 'Bytespider',
				'bot'    => 'Bytespider',
				'kind'   => 'training',
				'family' => '',
			),
			array(
				'ua'     => 'CCBot',
				'bot'    => 'CCBot',
				'kind'   => 'training',
				'family' => '',
			),
			array(
				'ua'     => 'meta-externalagent',
				'bot'    => 'meta-externalagent',
				'kind'   => 'training',
				'family' => '',
			),
			array(
				'ua'     => 'cohere-ai',
				'bot'    => 'cohere-ai',
				'kind'   => 'training',
				'family' => '',
			),
			array(
				'ua'     => 'Amazonbot',
				'bot'    => 'Amazonbot',
				'kind'   => 'training',
				'family' => '',
			),

			// Retrieval: answer-time / search-index fetches.
			array(
				'ua'     => 'OAI-SearchBot',
				'bot'    => 'OAI-SearchBot',
				'kind'   => 'retrieval',
				'family' => 'openai-searchbot',
			),
			array(
				'ua'     => 'ChatGPT-User',
				'bot'    => 'ChatGPT-User',
				'kind'   => 'retrieval',
				'family' => 'openai-chatgpt-user',
			),
			array(
				'ua'     => 'PerplexityBot',
				'bot'    => 'PerplexityBot',
				'kind'   => 'retrieval',
				'family' => '',
			),
			array(
				'ua'     => 'Perplexity-User',
				'bot'    => 'Perplexity-User',
				'kind'   => 'retrieval',
				'family' => '',
			),
			array(
				'ua'     => 'Claude-SearchBot',
				'bot'    => 'Claude-SearchBot',
				'kind'   => 'retrieval',
				'family' => '',
			),
			array(
				'ua'     => 'Claude-User',
				'bot'    => 'Claude-User',
				'kind'   => 'retrieval',
				'family' => '',
			),
			array(
				'ua'     => 'DuckAssistBot',
				'bot'    => 'DuckAssistBot',
				'kind'   => 'retrieval',
				'family' => '',
			),
			array(
				'ua'     => 'Meta-ExternalFetcher',
				'bot'    => 'Meta-ExternalFetcher',
				'kind'   => 'retrieval',
				'family' => '',
			),
		);

		/**
		 * Filter the AI-crawler detection table.
		 *
		 * @param array $table List of arrays with ua, bot, kind, family keys.
		 */
		$table = apply_filters( 'llemmy_ai_crawlers', $table );

		return is_array( $table ) ? $table : array();
	}

	/**
	 * Published bot IP list URLs, per family. Families not listed here have
	 * no published list; their hits count as unverified and the UI says so.
	 *
	 * @return array family => URL
	 */
	public static function ip_list_urls() {
		return array(
			'openai-gptbot'       => 'https://openai.com/gptbot.json',
			'openai-searchbot'    => 'https://openai.com/searchbot.json',
			'openai-chatgpt-user' => 'https://openai.com/chatgpt-user.json',
		);
	}

	/**
	 * Match a User-Agent against the bot table.
	 *
	 * @param string $ua Raw User-Agent header.
	 * @return array|null The matched entry, or null for humans/unknown bots.
	 */
	public static function match_bot( $ua ) {
		$ua = (string) $ua;
		if ( '' === $ua ) {
			return null;
		}
		foreach ( self::bot_table() as $entry ) {
			if ( ! is_array( $entry ) || empty( $entry['ua'] ) || empty( $entry['bot'] ) ) {
				continue;
			}
			if ( false !== stripos( $ua, (string) $entry['ua'] ) ) {
				return array(
					'bot'    => substr( (string) $entry['bot'], 0, 64 ),
					'kind'   => in_array( isset( $entry['kind'] ) ? $entry['kind'] : '', array( 'training', 'retrieval', 'agent' ), true ) ? $entry['kind'] : 'retrieval',
					'family' => isset( $entry['family'] ) ? (string) $entry['family'] : '',
				);
			}
		}
		return null;
	}

	/*
	 * ------------------------------------------------------------------
	 *  Schema
	 * ------------------------------------------------------------------
	 */

	/**
	 * Full table name for the current site.
	 *
	 * @return string
	 */
	public static function table_name() {
		global $wpdb;
		return $wpdb->prefix . self::TABLE;
	}

	/**
	 * Is the table installed (per the version marker)? Used by hot paths so
	 * they never probe the schema.
	 *
	 * @return bool
	 */
	public static function installed() {
		return self::DB_VERSION === get_option( self::DB_VERSION_OPTION, '' );
	}

	/**
	 * Create/upgrade the table via dbDelta and ensure the daily cron exists.
	 * Called from activation and the version-bump upgrade path.
	 *
	 * @return void
	 */
	public static function install() {
		global $wpdb;

		$table   = self::table_name();
		$charset = $wpdb->get_charset_collate();

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		// dbDelta needs its exact formatting (two spaces before key defs).
		$sql = "CREATE TABLE {$table} (
			day date NOT NULL,
			bot varchar(64) NOT NULL,
			kind varchar(16) NOT NULL DEFAULT '',
			path varchar(191) NOT NULL DEFAULT '/',
			status smallint NOT NULL DEFAULT 200,
			hits int unsigned NOT NULL DEFAULT 0,
			verified_hits int unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (day, bot, path, status)
		) {$charset};";

		dbDelta( $sql );

		// Only mark installed when the table actually exists, so a failed
		// create keeps the feature safely inert.
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema probe during install.
		if ( $found === $table ) {
			update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
		}

		self::ensure_cron();
	}

	/**
	 * Schedule the daily cron when missing.
	 *
	 * @return void
	 */
	public static function ensure_cron() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	/**
	 * Unschedule the daily cron (deactivation).
	 *
	 * @return void
	 */
	public static function clear_cron() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/*
	 * ------------------------------------------------------------------
	 *  Recording
	 * ------------------------------------------------------------------
	 */

	/**
	 * Record the current request when it is an AI crawler hit.
	 *
	 * Frontend only: admin, AJAX, cron, feeds, previews, embeds and any
	 * logged-in request are skipped, so only anonymous bot fetches of real
	 * pages are ever counted.
	 *
	 * @return void
	 */
	public function maybe_record() {
		if ( ! Llemmy_Settings::is_crawler_tracking_enabled() || ! self::installed() ) {
			return;
		}
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() ) {
			return;
		}
		if ( is_feed() || is_preview() || is_embed() || is_robots() ) {
			return;
		}
		if ( is_user_logged_in() ) {
			return;
		}

		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';

		$match = self::match_bot( $ua );
		if ( null === $match ) {
			return;
		}

		$path   = self::normalize_path( isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '/' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- normalized + truncated in normalize_path().
		$status = is_404() ? 404 : 200;

		// Growth guards. A request can claim any bot user agent, and only
		// misses can carry an endless supply of new paths. So the first
		// misses of the day keep their path (useful for fixing broken links),
		// the rest share one row per bot, and recording stops for the day
		// once the overall budget is spent.
		if ( 404 === $status && ! self::within_daily_budget( 'nf', self::DAILY_NOT_FOUND_PATHS, 1 ) ) {
			$path = self::NOT_FOUND_PATH;
		}
		if ( ! self::within_daily_budget( 'all', (int) apply_filters( 'llemmy_crawler_daily_hit_budget', self::DAILY_HIT_BUDGET ), 25 ) ) {
			return;
		}

		// Verification: the remote address is compared in memory against the
		// bot family's published ranges and then discarded. It is never stored.
		$verified = 0;
		if ( '' !== $match['family'] ) {
			$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
			if ( '' !== $ip && self::ip_verified( $ip, $match['family'] ) ) {
				$verified = 1;
			}
		}

		self::bump( gmdate( 'Y-m-d' ), $match['bot'], $match['kind'], $path, $status, $verified );
	}

	/**
	 * Path bucket that all 404 hits are stored under.
	 *
	 * @var string
	 */
	const NOT_FOUND_PATH = '(not found)';

	/**
	 * Maximum recorded hits per UTC day. Beyond this the day is simply
	 * reported as a floor, which the screen already says the counts are.
	 *
	 * @var int
	 */
	const DAILY_HIT_BUDGET = 20000;

	/**
	 * Distinct-path budget for 404 hits per UTC day.
	 *
	 * @var int
	 */
	const DAILY_NOT_FOUND_PATHS = 500;

	/**
	 * Count this hit against one of today's budgets. Returns false once it
	 * is spent. The counter is written every $step hits (approximately) so a
	 * busy site does not write an option on every bot request.
	 *
	 * @param string $name  Budget name.
	 * @param int    $limit Maximum hits per UTC day.
	 * @param int    $step  Write the counter once per this many hits.
	 * @return bool
	 */
	private static function within_daily_budget( $name, $limit, $step ) {
		$key   = 'llemmy_crawler_' . $name . '_' . gmdate( 'Ymd' );
		$count = (int) get_transient( $key );
		if ( $count >= $limit ) {
			return false;
		}
		if ( 0 === $count ) {
			set_transient( $key, 1, DAY_IN_SECONDS );
		} elseif ( $step <= 1 || 0 === wp_rand( 0, $step - 1 ) ) {
			set_transient( $key, $count + $step, DAY_IN_SECONDS );
		}
		return true;
	}

	/**
	 * Normalize a request URI to a storable path: path component only (query
	 * string stripped), printable characters, capped at 191 chars.
	 *
	 * @param string $uri Raw REQUEST_URI.
	 * @return string
	 */
	public static function normalize_path( $uri ) {
		$path = wp_parse_url( (string) $uri, PHP_URL_PATH );
		if ( ! is_string( $path ) || '' === $path ) {
			$path = '/';
		}
		// Strip control characters; keep the path otherwise intact.
		$path = preg_replace( '/[\x00-\x1F\x7F]/', '', $path );
		$path = (string) $path;
		if ( '' === $path || '/' !== $path[0] ) {
			$path = '/' . ltrim( $path, '/' );
		}
		return substr( $path, 0, 191 );
	}

	/**
	 * Upsert one hit: INSERT ... ON DUPLICATE KEY UPDATE against the
	 * (day, bot, path, status) primary key.
	 *
	 * @param string $day      YYYY-MM-DD (UTC).
	 * @param string $bot      Bot name.
	 * @param string $kind     training|retrieval|agent.
	 * @param string $path     Normalized path.
	 * @param int    $status   HTTP status (best effort).
	 * @param int    $verified 1 when the source IP matched published ranges.
	 * @return void
	 */
	private static function bump( $day, $bot, $kind, $path, $status, $verified ) {
		global $wpdb;

		$table = self::table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom aggregate table; table name is prefix + constant; values are prepared.
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$table} (day, bot, kind, path, status, hits, verified_hits)
				VALUES (%s, %s, %s, %s, %d, 1, %d)
				ON DUPLICATE KEY UPDATE hits = hits + 1, verified_hits = verified_hits + %d",
				$day,
				$bot,
				$kind,
				$path,
				(int) $status,
				(int) $verified,
				(int) $verified
			)
		);
	}

	/*
	 * ------------------------------------------------------------------
	 *  IP verification
	 * ------------------------------------------------------------------
	 */

	/**
	 * Does the given IP fall inside the cached published ranges for a bot
	 * family? Missing cache fails open: the hit counts, just unverified.
	 *
	 * @param string $ip     Remote address (v4 or v6).
	 * @param string $family Bot family key.
	 * @return bool
	 */
	public static function ip_verified( $ip, $family ) {
		$ranges = self::cached_ranges();
		if ( empty( $ranges[ $family ] ) || ! is_array( $ranges[ $family ] ) ) {
			return false;
		}
		foreach ( $ranges[ $family ] as $cidr ) {
			if ( self::ip_in_cidr( $ip, (string) $cidr ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The cached family => CIDR-list map.
	 *
	 * @return array
	 */
	private static function cached_ranges() {
		$stored = get_option( self::RANGES_OPTION, array() );
		if ( ! is_array( $stored ) || ! isset( $stored['families'] ) || ! is_array( $stored['families'] ) ) {
			return array();
		}
		return $stored['families'];
	}

	/**
	 * Does a bot family have a published (and cached) IP list? Drives the
	 * "verification unavailable for this bot" UI note.
	 *
	 * @param string $family Family key ('' = none published).
	 * @return bool
	 */
	public static function family_verifiable( $family ) {
		if ( '' === $family ) {
			return false;
		}
		$ranges = self::cached_ranges();
		return ! empty( $ranges[ $family ] );
	}

	/**
	 * CIDR containment check for IPv4 and IPv6.
	 *
	 * @param string $ip   The address to test.
	 * @param string $cidr A range like 10.0.0.0/24 or 2001:db8::/32, or a
	 *                     bare address (exact match).
	 * @return bool
	 */
	public static function ip_in_cidr( $ip, $cidr ) {
		if ( ! function_exists( 'inet_pton' ) ) {
			return false;
		}

		$ip_bin = @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- malformed input must not warn.
		if ( false === $ip_bin ) {
			return false;
		}

		$slash = strpos( $cidr, '/' );
		if ( false === $slash ) {
			$net_bin = @inet_pton( $cidr ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- malformed input must not warn.
			return ( false !== $net_bin && $net_bin === $ip_bin );
		}

		$subnet = substr( $cidr, 0, $slash );
		$bits   = (int) substr( $cidr, $slash + 1 );

		$net_bin = @inet_pton( $subnet ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- malformed input must not warn.
		if ( false === $net_bin || strlen( $net_bin ) !== strlen( $ip_bin ) ) {
			return false; // v4 vs v6 mismatch, or malformed subnet.
		}

		$max_bits = strlen( $ip_bin ) * 8;
		if ( $bits < 0 || $bits > $max_bits ) {
			return false;
		}
		if ( 0 === $bits ) {
			return true;
		}

		$full_bytes = (int) floor( $bits / 8 );
		$rem_bits   = $bits % 8;

		if ( $full_bytes > 0 && 0 !== substr_compare( $ip_bin, $net_bin, 0, $full_bytes ) ) {
			return false;
		}
		if ( 0 === $rem_bits ) {
			return true;
		}

		$mask = 0xFF << ( 8 - $rem_bits ) & 0xFF;
		return ( ( ord( $ip_bin[ $full_bytes ] ) & $mask ) === ( ord( $net_bin[ $full_bytes ] ) & $mask ) );
	}

	/**
	 * Fetch the published bot IP lists and cache them. Each family that fails
	 * to fetch keeps its previous cached ranges (fail open, never verify less
	 * because of a transient outage).
	 *
	 * OpenAI publishes {"prefixes":[{"ipv4Prefix":"..."},{"ipv6Prefix":"..."}]}.
	 *
	 * @return void
	 */
	public static function refresh_ip_ranges() {
		$families = self::cached_ranges();

		foreach ( self::ip_list_urls() as $family => $url ) {
			$response = wp_remote_get(
				$url,
				array(
					'timeout'    => 10,
					'user-agent' => 'llemmy-wp/' . LLEMMY_VERSION . '; ' . home_url( '/' ),
				)
			);
			if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
				continue; // Skip gracefully; keep whatever we had.
			}

			$json = json_decode( (string) wp_remote_retrieve_body( $response ), true );
			if ( ! is_array( $json ) || empty( $json['prefixes'] ) || ! is_array( $json['prefixes'] ) ) {
				continue;
			}

			$cidrs = array();
			foreach ( $json['prefixes'] as $prefix ) {
				if ( ! is_array( $prefix ) ) {
					continue;
				}
				$cidr = '';
				if ( isset( $prefix['ipv4Prefix'] ) && is_string( $prefix['ipv4Prefix'] ) ) {
					$cidr = $prefix['ipv4Prefix'];
				} elseif ( isset( $prefix['ipv6Prefix'] ) && is_string( $prefix['ipv6Prefix'] ) ) {
					$cidr = $prefix['ipv6Prefix'];
				}
				$cidr = sanitize_text_field( $cidr );
				if ( '' !== $cidr && strlen( $cidr ) <= 64 ) {
					$cidrs[] = $cidr;
				}
			}

			if ( ! empty( $cidrs ) ) {
				$families[ $family ] = array_values( $cidrs );
			}
		}

		update_option(
			self::RANGES_OPTION,
			array(
				'fetched'  => time(),
				'families' => $families,
			),
			false
		);
	}

	/*
	 * ------------------------------------------------------------------
	 *  Daily cron: refresh ranges, prune, cloud-sync
	 * ------------------------------------------------------------------
	 */

	/**
	 * The daily job.
	 *
	 * @return void
	 */
	public function run_daily() {
		if ( ! Llemmy_Settings::is_crawler_tracking_enabled() || ! self::installed() ) {
			return;
		}

		self::refresh_ip_ranges();
		self::prune();
		self::maybe_sync();
	}

	/**
	 * Delete rows older than the retention window.
	 *
	 * @return void
	 */
	public static function prune() {
		global $wpdb;

		$table  = self::table_name();
		$cutoff = gmdate( 'Y-m-d', time() - self::RETENTION_DAYS * DAY_IN_SECONDS );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table prune; table name is prefix + constant.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE day < %s", $cutoff ) );
	}

	/**
	 * Push yesterday's + today's aggregates to llemmy when the account is
	 * entitled to crawler analytics. 403 sets a one-week backoff so a plan
	 * gate is never retry-looped.
	 *
	 * @return void
	 */
	public static function maybe_sync() {
		if ( ! Llemmy_Settings::has_api_key() ) {
			return;
		}

		$backoff = (int) get_option( self::SYNC_BACKOFF_OPTION, 0 );
		if ( $backoff > time() ) {
			return;
		}

		// Cron runs outside wp-admin, so the entitlements transient may be
		// cold; refresh() fetches server-side regardless of context.
		$ent = Llemmy_Entitlements::refresh();
		if ( empty( $ent['features']['crawler_analytics'] ) ) {
			return;
		}

		$days = array(
			gmdate( 'Y-m-d', time() - DAY_IN_SECONDS ),
			gmdate( 'Y-m-d' ),
		);

		$payload_days = array();
		foreach ( $days as $day ) {
			$bots = self::day_aggregate( $day );
			if ( ! empty( $bots ) ) {
				$payload_days[] = array(
					'date' => $day,
					'bots' => $bots,
				);
			}
		}

		if ( empty( $payload_days ) ) {
			return;
		}

		$domain = wp_parse_url( home_url( '/' ), PHP_URL_HOST );

		$api                  = new Llemmy_Api();
		list( , $error )      = $api->crawlers_ingest(
			array(
				'domain' => is_string( $domain ) ? $domain : '',
				'days'   => $payload_days,
			)
		);
		$status               = $api->last_status();

		update_option(
			self::SYNC_STATUS_OPTION,
			array(
				'time'   => time(),
				'status' => $status,
				'ok'     => ( '' === $error ),
			),
			false
		);

		if ( 403 === $status ) {
			update_option( self::SYNC_BACKOFF_OPTION, time() + self::SYNC_BACKOFF, false );
		}
	}

	/**
	 * Aggregate one day's rows into the ingest shape:
	 * [ { bot, kind, hits, verified_hits, errors, top_paths: [{path, hits}] } ].
	 *
	 * @param string $day YYYY-MM-DD.
	 * @return array
	 */
	public static function day_aggregate( $day ) {
		global $wpdb;

		$table = self::table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom aggregate table; table name is prefix + constant.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT bot, kind, SUM(hits) AS hits, SUM(verified_hits) AS verified_hits,
					SUM(CASE WHEN status >= 400 THEN hits ELSE 0 END) AS errors
				FROM {$table} WHERE day = %s GROUP BY bot, kind ORDER BY hits DESC",
				$day
			),
			ARRAY_A
		);

		if ( empty( $rows ) ) {
			return array();
		}

		$bots = array();
		foreach ( $rows as $row ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom aggregate table; table name is prefix + constant.
			$paths = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT path, SUM(hits) AS hits FROM {$table}
					WHERE day = %s AND bot = %s GROUP BY path ORDER BY hits DESC LIMIT 20",
					$day,
					$row['bot']
				),
				ARRAY_A
			);

			$top_paths = array();
			foreach ( (array) $paths as $p ) {
				$top_paths[] = array(
					'path' => (string) $p['path'],
					'hits' => (int) $p['hits'],
				);
			}

			$bots[] = array(
				'bot'           => (string) $row['bot'],
				'kind'          => (string) $row['kind'],
				'hits'          => (int) $row['hits'],
				'verified_hits' => (int) $row['verified_hits'],
				'errors'        => (int) $row['errors'],
				'top_paths'     => $top_paths,
			);
		}

		return $bots;
	}

	/*
	 * ------------------------------------------------------------------
	 *  Read helpers (admin screen + network overview)
	 * ------------------------------------------------------------------
	 */

	/**
	 * Total AI bot hits over the last N days for the CURRENT site, or null
	 * when the table is not installed here. Cheap enough for the network
	 * overview (one aggregate query on the local DB).
	 *
	 * @param int $days Window in days.
	 * @return int|null
	 */
	public static function hits_last_days( $days ) {
		global $wpdb;

		if ( ! self::installed() ) {
			return null;
		}

		$table = self::table_name();
		$since = gmdate( 'Y-m-d', time() - max( 1, (int) $days ) * DAY_IN_SECONDS );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom aggregate table; table name is prefix + constant.
		$sum = $wpdb->get_var( $wpdb->prepare( "SELECT SUM(hits) FROM {$table} WHERE day >= %s", $since ) );

		return ( null === $sum ) ? 0 : (int) $sum;
	}

	/**
	 * Summary rows for the admin screen, over a window.
	 *
	 * @param int $days Window in days.
	 * @return array {
	 *   total, verified, err404,
	 *   by_kind:  kind => hits,
	 *   top_bots: [ { bot, kind, family, hits, verified_hits } ] (top 5),
	 *   top_paths:[ { path, hits } ] (top 10),
	 * }
	 */
	public static function summary( $days ) {
		global $wpdb;

		$table = self::table_name();
		$since = gmdate( 'Y-m-d', time() - max( 1, (int) $days ) * DAY_IN_SECONDS );

		$out = array(
			'total'     => 0,
			'verified'  => 0,
			'err404'    => 0,
			'by_kind'   => array(
				'training'  => 0,
				'retrieval' => 0,
				'agent'     => 0,
			),
			'top_bots'  => array(),
			'top_paths' => array(),
		);

		if ( ! self::installed() ) {
			return $out;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom aggregate table; table name is prefix + constant.
		$totals = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT SUM(hits) AS hits, SUM(verified_hits) AS verified,
					SUM(CASE WHEN status = 404 THEN hits ELSE 0 END) AS err404
				FROM {$table} WHERE day >= %s",
				$since
			),
			ARRAY_A
		);
		if ( is_array( $totals ) ) {
			$out['total']    = (int) $totals['hits'];
			$out['verified'] = (int) $totals['verified'];
			$out['err404']   = (int) $totals['err404'];
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom aggregate table; table name is prefix + constant.
		$kinds = $wpdb->get_results(
			$wpdb->prepare( "SELECT kind, SUM(hits) AS hits FROM {$table} WHERE day >= %s GROUP BY kind", $since ),
			ARRAY_A
		);
		foreach ( (array) $kinds as $k ) {
			$kind = (string) $k['kind'];
			if ( isset( $out['by_kind'][ $kind ] ) ) {
				$out['by_kind'][ $kind ] = (int) $k['hits'];
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom aggregate table; table name is prefix + constant.
		$bots = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT bot, kind, SUM(hits) AS hits, SUM(verified_hits) AS verified_hits
				FROM {$table} WHERE day >= %s GROUP BY bot, kind ORDER BY hits DESC LIMIT 5",
				$since
			),
			ARRAY_A
		);
		$family_by_bot = array();
		foreach ( self::bot_table() as $entry ) {
			if ( is_array( $entry ) && isset( $entry['bot'] ) ) {
				$family_by_bot[ (string) $entry['bot'] ] = isset( $entry['family'] ) ? (string) $entry['family'] : '';
			}
		}
		foreach ( (array) $bots as $b ) {
			$bot                = (string) $b['bot'];
			$out['top_bots'][] = array(
				'bot'           => $bot,
				'kind'          => (string) $b['kind'],
				'family'        => isset( $family_by_bot[ $bot ] ) ? $family_by_bot[ $bot ] : '',
				'hits'          => (int) $b['hits'],
				'verified_hits' => (int) $b['verified_hits'],
			);
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom aggregate table; table name is prefix + constant.
		$paths = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT path, SUM(hits) AS hits FROM {$table} WHERE day >= %s GROUP BY path ORDER BY hits DESC LIMIT 10",
				$since
			),
			ARRAY_A
		);
		foreach ( (array) $paths as $p ) {
			$out['top_paths'][] = array(
				'path' => (string) $p['path'],
				'hits' => (int) $p['hits'],
			);
		}

		return $out;
	}

	/**
	 * Weekly retrieval-vs-training trend over the last 90 days (entitled
	 * depth). Weeks start on Monday, UTC days.
	 *
	 * @return array [ { week => 'YYYY-MM-DD', training, retrieval, agent } ]
	 */
	public static function weekly_trend() {
		global $wpdb;

		if ( ! self::installed() ) {
			return array();
		}

		$table = self::table_name();
		$since = gmdate( 'Y-m-d', time() - self::RETENTION_DAYS * DAY_IN_SECONDS );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom aggregate table; table name is prefix + constant.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DATE_SUB(day, INTERVAL WEEKDAY(day) DAY) AS wk, kind, SUM(hits) AS hits
				FROM {$table} WHERE day >= %s GROUP BY wk, kind ORDER BY wk ASC",
				$since
			),
			ARRAY_A
		);

		$weeks = array();
		foreach ( (array) $rows as $row ) {
			$wk = (string) $row['wk'];
			if ( ! isset( $weeks[ $wk ] ) ) {
				$weeks[ $wk ] = array(
					'week'      => $wk,
					'training'  => 0,
					'retrieval' => 0,
					'agent'     => 0,
				);
			}
			$kind = (string) $row['kind'];
			if ( isset( $weeks[ $wk ][ $kind ] ) ) {
				$weeks[ $wk ][ $kind ] = (int) $row['hits'];
			}
		}

		return array_values( $weeks );
	}

	/*
	 * ------------------------------------------------------------------
	 *  Admin screen
	 * ------------------------------------------------------------------
	 */

	/**
	 * Render one horizontal bar row (label, count, share bar). All values
	 * escaped; the bar width is a bounded integer percent.
	 *
	 * @param string $label Row label.
	 * @param int    $hits  Row hits.
	 * @param int    $max   The largest value in the set (for scaling).
	 * @param string $note  Optional muted note after the count.
	 * @return void Echoes escaped HTML.
	 */
	private static function bar_row( $label, $hits, $max, $note = '' ) {
		$pct = ( $max > 0 ) ? (int) round( 100 * $hits / $max ) : 0;
		$pct = max( 0, min( 100, $pct ) );
		?>
		<tr>
			<td class="llemmy-bar-label"><?php echo esc_html( $label ); ?></td>
			<td class="llemmy-bar-count">
				<?php echo esc_html( number_format_i18n( (int) $hits ) ); ?>
				<?php if ( '' !== $note ) : ?>
					<span class="description"><?php echo esc_html( $note ); ?></span>
				<?php endif; ?>
			</td>
			<td class="llemmy-bar-cell"><span class="llemmy-bar" style="width:<?php echo (int) $pct; ?>%"></span></td>
		</tr>
		<?php
	}

	/**
	 * Render the "AI Crawlers" wp-admin screen.
	 *
	 * @return void
	 */
	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'llemmy' ) );
		}

		$enabled      = Llemmy_Settings::is_crawler_tracking_enabled();
		$installed    = self::installed();
		$entitled     = Llemmy_Entitlements::can_crawler_analytics();
		$pricing_url  = Llemmy_Settings::get_base_url() . '/pricing';
		$settings_url = admin_url( 'admin.php?page=' . Llemmy_Plugin::MENU_SETTINGS );
		$week         = self::summary( 7 );
		?>
		<div class="wrap llemmy-wrap">
			<h1 class="llemmy-page-title">
				<span class="llemmy-mark">llemmy</span>
				<?php echo esc_html__( 'AI crawlers', 'llemmy' ); ?>
			</h1>

			<p class="llemmy-subtitle">
				<?php echo esc_html__( 'Which AI bots fetch this site, what they read, and whether the traffic really came from the operator it claims. Bots only: no visitor data is recorded.', 'llemmy' ); ?>
			</p>

			<?php if ( ! $enabled ) : ?>
				<div class="llemmy-card llemmy-empty">
					<h2><?php echo esc_html__( 'Crawler tracking is off', 'llemmy' ); ?></h2>
					<p><?php echo esc_html__( 'Turn on "Track AI crawler visits" in settings to start counting AI bot requests.', 'llemmy' ); ?></p>
					<p>
						<a class="button button-primary" href="<?php echo esc_url( $settings_url ); ?>">
							<?php echo esc_html__( 'Go to settings', 'llemmy' ); ?>
						</a>
					</p>
				</div>
			<?php elseif ( ! $installed ) : ?>
				<div class="llemmy-card llemmy-empty">
					<h2><?php echo esc_html__( 'Not ready yet', 'llemmy' ); ?></h2>
					<p><?php echo esc_html__( 'The crawler-hits table could not be created. Deactivate and reactivate the plugin, or check your database user can create tables.', 'llemmy' ); ?></p>
				</div>
			<?php else : ?>

				<div class="llemmy-card">
					<h2><?php echo esc_html__( 'Last 7 days', 'llemmy' ); ?></h2>

					<div class="llemmy-metrics">
						<div class="llemmy-metric">
							<span class="llemmy-metric-label"><?php echo esc_html__( 'AI bot hits', 'llemmy' ); ?></span>
							<span class="llemmy-metric-value"><?php echo esc_html( number_format_i18n( $week['total'] ) ); ?></span>
						</div>
						<div class="llemmy-metric">
							<span class="llemmy-metric-label"><?php echo esc_html__( 'Verified hits', 'llemmy' ); ?></span>
							<span class="llemmy-metric-value"><?php echo esc_html( number_format_i18n( $week['verified'] ) ); ?></span>
						</div>
						<div class="llemmy-metric">
							<span class="llemmy-metric-label"><?php echo esc_html__( 'Training', 'llemmy' ); ?></span>
							<span class="llemmy-metric-value"><?php echo esc_html( number_format_i18n( $week['by_kind']['training'] ) ); ?></span>
						</div>
						<div class="llemmy-metric">
							<span class="llemmy-metric-label"><?php echo esc_html__( 'Retrieval', 'llemmy' ); ?></span>
							<span class="llemmy-metric-value"><?php echo esc_html( number_format_i18n( $week['by_kind']['retrieval'] ) ); ?></span>
						</div>
						<div class="llemmy-metric">
							<span class="llemmy-metric-label"><?php echo esc_html__( 'Agent', 'llemmy' ); ?></span>
							<span class="llemmy-metric-value"><?php echo esc_html( number_format_i18n( $week['by_kind']['agent'] ) ); ?></span>
						</div>
						<div class="llemmy-metric">
							<span class="llemmy-metric-label"><?php echo esc_html__( 'Bot 404s', 'llemmy' ); ?></span>
							<span class="llemmy-metric-value"><?php echo esc_html( number_format_i18n( $week['err404'] ) ); ?></span>
						</div>
					</div>

					<p class="description">
						<?php echo esc_html__( 'Counts come from PHP requests. Full-page caches and CDNs can serve bots without reaching PHP, so treat these as a floor, not a census.', 'llemmy' ); ?>
						<?php echo esc_html__( 'Retrieval fetches are answer-time reads; training fetches feed model corpora.', 'llemmy' ); ?>
					</p>
				</div>

				<div class="llemmy-card">
					<h2><?php echo esc_html__( 'Top bots (7 days)', 'llemmy' ); ?></h2>
					<?php if ( empty( $week['top_bots'] ) ) : ?>
						<p class="description"><?php echo esc_html__( 'No AI bot hits recorded yet. Bots usually show up within a few days on an indexed site.', 'llemmy' ); ?></p>
					<?php else : ?>
						<table class="llemmy-table llemmy-bars">
							<tbody>
								<?php
								$max_bot = $week['top_bots'][0]['hits'];
								foreach ( $week['top_bots'] as $bot_row ) {
									if ( self::family_verifiable( $bot_row['family'] ) ) {
										$note = sprintf(
											/* translators: %s: verified hit count */
											__( '%s verified', 'llemmy' ),
											number_format_i18n( $bot_row['verified_hits'] )
										);
									} else {
										$note = __( 'verification unavailable for this bot', 'llemmy' );
									}
									self::bar_row( $bot_row['bot'] . ' (' . $bot_row['kind'] . ')', $bot_row['hits'], $max_bot, $note );
								}
								?>
							</tbody>
						</table>
						<p class="description">
							<?php echo esc_html__( 'Verified means the request IP matched the operator\'s published bot IP ranges. Bots whose operator publishes no list count as unverified; that says nothing bad about them.', 'llemmy' ); ?>
						</p>
					<?php endif; ?>
				</div>

				<div class="llemmy-card">
					<h2><?php echo esc_html__( 'Top crawled paths (7 days)', 'llemmy' ); ?></h2>
					<?php if ( empty( $week['top_paths'] ) ) : ?>
						<p class="description"><?php echo esc_html__( 'Nothing yet.', 'llemmy' ); ?></p>
					<?php else : ?>
						<table class="llemmy-table llemmy-bars">
							<tbody>
								<?php
								$max_path = $week['top_paths'][0]['hits'];
								foreach ( $week['top_paths'] as $path_row ) {
									self::bar_row( $path_row['path'], $path_row['hits'], $max_path );
								}
								?>
							</tbody>
						</table>
					<?php endif; ?>
				</div>

				<?php if ( $entitled ) : ?>
					<?php self::render_entitled_depth(); ?>
				<?php else : ?>
					<div class="llemmy-card llemmy-locked">
						<h2><?php echo esc_html__( '90-day history and portfolio rollup', 'llemmy' ); ?></h2>
						<p>
							<?php echo esc_html__( 'AI crawler analytics with history, verified-bot detection and portfolio rollup is part of llemmy Enterprise. The 7-day view above stays free and local to this site.', 'llemmy' ); ?>
						</p>
						<p>
							<a class="button button-primary" href="<?php echo esc_url( $pricing_url ); ?>" target="_blank" rel="noopener">
								<?php echo esc_html__( 'See plans', 'llemmy' ); ?>
							</a>
						</p>
					</div>
				<?php endif; ?>

			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * The entitlement-gated depth: 90-day summary, weekly retrieval-vs-training
	 * trend, and cloud sync status.
	 *
	 * @return void
	 */
	private static function render_entitled_depth() {
		$quarter = self::summary( self::RETENTION_DAYS );
		$trend   = self::weekly_trend();
		$sync    = get_option( self::SYNC_STATUS_OPTION, array() );
		?>
		<div class="llemmy-card">
			<h2><?php echo esc_html__( 'Last 90 days', 'llemmy' ); ?></h2>

			<div class="llemmy-metrics">
				<div class="llemmy-metric">
					<span class="llemmy-metric-label"><?php echo esc_html__( 'AI bot hits', 'llemmy' ); ?></span>
					<span class="llemmy-metric-value"><?php echo esc_html( number_format_i18n( $quarter['total'] ) ); ?></span>
				</div>
				<div class="llemmy-metric">
					<span class="llemmy-metric-label"><?php echo esc_html__( 'Verified hits', 'llemmy' ); ?></span>
					<span class="llemmy-metric-value"><?php echo esc_html( number_format_i18n( $quarter['verified'] ) ); ?></span>
				</div>
				<div class="llemmy-metric">
					<span class="llemmy-metric-label"><?php echo esc_html__( 'Training', 'llemmy' ); ?></span>
					<span class="llemmy-metric-value"><?php echo esc_html( number_format_i18n( $quarter['by_kind']['training'] ) ); ?></span>
				</div>
				<div class="llemmy-metric">
					<span class="llemmy-metric-label"><?php echo esc_html__( 'Retrieval', 'llemmy' ); ?></span>
					<span class="llemmy-metric-value"><?php echo esc_html( number_format_i18n( $quarter['by_kind']['retrieval'] ) ); ?></span>
				</div>
				<div class="llemmy-metric">
					<span class="llemmy-metric-label"><?php echo esc_html__( 'Bot 404s', 'llemmy' ); ?></span>
					<span class="llemmy-metric-value"><?php echo esc_html( number_format_i18n( $quarter['err404'] ) ); ?></span>
				</div>
			</div>

			<h3><?php echo esc_html__( 'Retrieval vs training, by week', 'llemmy' ); ?></h3>
			<?php if ( empty( $trend ) ) : ?>
				<p class="description"><?php echo esc_html__( 'Nothing yet.', 'llemmy' ); ?></p>
			<?php else : ?>
				<?php
				$max_week = 0;
				foreach ( $trend as $wk ) {
					$max_week = max( $max_week, $wk['training'], $wk['retrieval'], $wk['agent'] );
				}
				?>
				<table class="llemmy-table llemmy-bars">
					<thead>
						<tr>
							<th><?php echo esc_html__( 'Week of', 'llemmy' ); ?></th>
							<th><?php echo esc_html__( 'Hits', 'llemmy' ); ?></th>
							<th></th>
						</tr>
					</thead>
					<tbody>
						<?php
						foreach ( $trend as $wk ) {
							/* translators: %s: week start date */
							self::bar_row( sprintf( __( '%s, retrieval', 'llemmy' ), $wk['week'] ), $wk['retrieval'], $max_week );
							/* translators: %s: week start date */
							self::bar_row( sprintf( __( '%s, training', 'llemmy' ), $wk['week'] ), $wk['training'], $max_week );
							if ( $wk['agent'] > 0 ) {
								/* translators: %s: week start date */
								self::bar_row( sprintf( __( '%s, agent', 'llemmy' ), $wk['week'] ), $wk['agent'], $max_week );
							}
						}
						?>
					</tbody>
				</table>
			<?php endif; ?>

			<h3><?php echo esc_html__( 'Cloud sync', 'llemmy' ); ?></h3>
			<p class="description">
				<?php
				if ( is_array( $sync ) && ! empty( $sync['time'] ) ) {
					if ( ! empty( $sync['ok'] ) ) {
						echo esc_html(
							sprintf(
								/* translators: %s: human time diff since the last sync */
								__( 'Last synced to llemmy %s ago. Aggregated bot counts only; no visitor data leaves this site.', 'llemmy' ),
								human_time_diff( (int) $sync['time'] )
							)
						);
					} else {
						echo esc_html(
							sprintf(
								/* translators: 1: human time diff, 2: HTTP status code */
								__( 'Last sync attempt %1$s ago failed (HTTP %2$d). It retries daily.', 'llemmy' ),
								human_time_diff( (int) $sync['time'] ),
								isset( $sync['status'] ) ? (int) $sync['status'] : 0
							)
						);
					}
				} else {
					echo esc_html__( 'Not synced yet. Aggregates are pushed to llemmy once a day for history and portfolio rollups.', 'llemmy' );
				}
				?>
			</p>
		</div>
		<?php
	}
}

// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
