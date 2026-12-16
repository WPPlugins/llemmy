<?php
/**
 * Settings store + settings page for the llemmy plugin.
 *
 * Owns:
 *  - the llemmy_settings option array (base_url, project_id, tag_enabled, ...)
 *  - secure storage of the secret API key (encrypted at rest when possible)
 *  - rendering the top-level settings screen
 *
 * @package Llemmy
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class Llemmy_Settings
 */
class Llemmy_Settings {

	/**
	 * Option key holding the plugin settings array.
	 *
	 * @var string
	 */
	const OPTION = 'llemmy_settings';

	/**
	 * Option key holding the (possibly encrypted) API key.
	 *
	 * @var string
	 */
	const KEY_OPTION = 'llemmy_api_key';

	/**
	 * Flag option: 1 when the API key is stored as plaintext (no encryption available).
	 *
	 * @var string
	 */
	const KEY_PLAIN_FLAG = '_llemmy_key_plain';

	/**
	 * Default base URL for the llemmy API.
	 *
	 * @var string
	 */
	const DEFAULT_BASE_URL = 'https://llemmy.com';

	/**
	 * Cipher of the legacy v1 at-rest format (read-only since 0.17.0).
	 *
	 * @var string
	 */
	const CIPHER = 'aes-256-cbc';

	/**
	 * Get the full settings array with defaults applied.
	 *
	 * @return array
	 */
	public static function all() {
		$defaults = array(
			'base_url'       => self::DEFAULT_BASE_URL,
			'project_id'     => '',
			// Optional "managed by" note for agencies/consultants; shown on the
			// wp-admin dashboard footer when set. Default empty (hidden).
			'managed_by'     => '',
			'tag_enabled'    => true,
			// Front-end attribution badge. OFF by default: WordPress.org
			// guideline 10 requires explicit opt-in before any credit link
			// appears on the public site. It renders only after an admin
			// checks the box in settings.
			'show_badge'     => false,
			// AI readiness (see Llemmy_AIReady). 'aiready_schema' is deliberately
			// absent here: until it is explicitly saved, its default is computed
			// (on, unless an SEO plugin already emits schema).
			'aiready_robots' => true,
			'aiready_llms'   => false,
			// AI-crawler telemetry: count AI bot visits (bots only, never
			// visitor data). OFF by default: enabling it also downloads the
			// published bot IP lists (an external request), so per WordPress.org
			// guidelines 7/9 it must be an explicit opt-in.
			'crawler_tracking' => false,
			// IndexNow pings on publish/update/removal. OFF by default: pinging
			// api.indexnow.org is an external request, so per WordPress.org
			// guidelines 7/9 it must be an explicit opt-in.
			'indexnow_enabled' => false,
			// Anonymous install count (see Llemmy_Ping). OFF by default: it
			// is an external request, so per WordPress.org guidelines 7/9 it
			// must be an explicit opt-in.
			'install_ping'     => false,
		);
		$stored   = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}
		return wp_parse_args( $stored, $defaults );
	}

	/**
	 * Get a single setting value.
	 *
	 * @param string $key      Setting key.
	 * @param mixed  $fallback Default when unset.
	 * @return mixed
	 */
	public static function get( $key, $fallback = '' ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : $fallback;
	}

	/**
	 * Persist a partial update of the settings array.
	 *
	 * @param array $changes Key/value pairs to merge in.
	 * @return void
	 */
	public static function update( array $changes ) {
		$all = self::all();
		$all = array_merge( $all, $changes );
		update_option( self::OPTION, $all );
	}

	/**
	 * Whether a llemmy server URL is acceptable to store and send the API
	 * key to. HTTPS is required so the key never travels in clear text; plain
	 * HTTP is allowed only for local development (WP_DEBUG) or when a site
	 * owner opts in with the llemmy_allow_insecure_base_url filter.
	 *
	 * @param string $url Candidate base URL.
	 * @return bool
	 */
	public static function is_allowed_base_url( $url ) {
		$scheme = strtolower( (string) wp_parse_url( (string) $url, PHP_URL_SCHEME ) );
		$host   = (string) wp_parse_url( (string) $url, PHP_URL_HOST );
		if ( '' === $host ) {
			return false;
		}
		if ( 'https' === $scheme ) {
			return true;
		}
		$insecure_ok = ( defined( 'WP_DEBUG' ) && WP_DEBUG );
		return 'http' === $scheme && (bool) apply_filters( 'llemmy_allow_insecure_base_url', $insecure_ok, $url );
	}

	/**
	 * Get the configured base URL, always without a trailing slash.
	 *
	 * @return string
	 */
	public static function get_base_url() {
		$url = self::get( 'base_url', self::DEFAULT_BASE_URL );
		$url = trim( (string) $url );
		if ( '' === $url ) {
			$url = self::DEFAULT_BASE_URL;
		}
		return untrailingslashit( $url );
	}

	/**
	 * Get the selected project id.
	 *
	 * @return string
	 */
	public static function get_project_id() {
		return (string) self::get( 'project_id', '' );
	}

	/**
	 * The optional "managed by" note (agency or consultant name).
	 *
	 * @return string Empty string when unset.
	 */
	public static function get_managed_by() {
		return (string) self::get( 'managed_by', '' );
	}

	/**
	 * Is the AI-traffic tag toggle on?
	 *
	 * @return bool
	 */
	public static function is_tag_enabled() {
		return (bool) self::get( 'tag_enabled', true );
	}

	/**
	 * Is the "Powered by llemmy" badge toggle on? OFF by default on every
	 * plan: the badge renders only after an admin explicitly opts in from
	 * the settings screen (WordPress.org guideline 10).
	 *
	 * @return bool
	 */
	public static function show_badge() {
		return (bool) self::get( 'show_badge', false );
	}

	/**
	 * Is AI-crawler telemetry on? OFF by default: the whole feature
	 * (local counting AND the daily bot-IP-list download) is inert until an
	 * admin explicitly enables it (WordPress.org guidelines 7/9).
	 *
	 * @return bool
	 */
	public static function is_crawler_tracking_enabled() {
		return (bool) self::get( 'crawler_tracking', false );
	}

	/**
	 * Is IndexNow pinging on? OFF by default: no ping is ever sent until an
	 * admin explicitly enables it (WordPress.org guidelines 7/9). It needs
	 * no llemmy account.
	 *
	 * @return bool
	 */
	public static function is_indexnow_enabled() {
		return (bool) self::get( 'indexnow_enabled', false );
	}

	/**
	 * Has the admin opted in to the anonymous install count? OFF by default.
	 *
	 * @return bool
	 */
	public static function is_install_ping_enabled() {
		return (bool) self::get( 'install_ping', false );
	}

	/*
	 * ------------------------------------------------------------------
	 *  API key: secure storage
	 * ------------------------------------------------------------------
	 */

	/**
	 * Derive a 32-byte encryption key from the WordPress auth salt.
	 *
	 * This is the key used by the original "v1" (AES-256-CBC) format. It is
	 * kept only so keys saved by older versions can still be read and moved
	 * to the current format.
	 *
	 * @return string|false Binary key, or false when salts are unusable.
	 */
	private static function derive_key() {
		if ( ! function_exists( 'wp_salt' ) ) {
			return false;
		}
		$salt = wp_salt( 'auth' );
		if ( empty( $salt ) ) {
			return false;
		}
		// hash() with raw output gives a fixed-length binary key.
		return hash( 'sha256', $salt, true );
	}

	/**
	 * Derive the 32-byte key for the current "v2" format.
	 *
	 * Separate from the v1 key (different label) so the two formats never
	 * share key material.
	 *
	 * @return string|false Binary key, or false when salts are unusable.
	 */
	private static function derive_box_key() {
		if ( ! function_exists( 'wp_salt' ) ) {
			return false;
		}
		$salt = wp_salt( 'auth' );
		if ( empty( $salt ) ) {
			return false;
		}
		return hash_hmac( 'sha256', 'llemmy-api-key-v2', $salt, true );
	}

	/**
	 * Whether authenticated encryption is available (libsodium, bundled with
	 * WordPress since 5.2, plus a usable salt).
	 *
	 * @return bool
	 */
	private static function can_box() {
		return function_exists( 'sodium_crypto_secretbox' )
			&& function_exists( 'sodium_crypto_secretbox_open' )
			&& false !== self::derive_box_key();
	}

	/**
	 * Whether the legacy v1 format can be read (openssl present + usable salt).
	 *
	 * @return bool
	 */
	private static function can_encrypt() {
		return function_exists( 'openssl_encrypt' )
			&& function_exists( 'openssl_decrypt' )
			&& false !== self::derive_key();
	}

	/**
	 * Store the secret API key.
	 *
	 * Encrypts at rest with authenticated encryption (XSalsa20-Poly1305 via
	 * libsodium) keyed from the site's salts, so a tampered or truncated value
	 * is rejected instead of being decrypted into garbage. If that is not
	 * available the key is stored raw in a non-autoloaded option and flagged,
	 * and the settings screen says so.
	 * Passing an empty string clears the stored key.
	 *
	 * @param string $api_key The secret key. Empty string clears it.
	 * @return void
	 */
	public static function set_api_key( $api_key ) {
		$api_key = trim( (string) $api_key );

		if ( '' === $api_key ) {
			delete_option( self::KEY_OPTION );
			delete_option( self::KEY_PLAIN_FLAG );
			return;
		}

		if ( self::can_box() ) {
			try {
				$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
				$box   = sodium_crypto_secretbox( $api_key, $nonce, self::derive_box_key() );
				// Store nonce + box together, base64-encoded, versioned.
				$payload = 'v2:' . base64_encode( $nonce . $box ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- binary payload for at-rest key storage, not obfuscation.
				// Non-autoloaded so it is not loaded on every page.
				update_option( self::KEY_OPTION, $payload, false );
				delete_option( self::KEY_PLAIN_FLAG );
				return;
			} catch ( Exception $e ) {
				// Fall through to the plaintext fallback below.
				unset( $e );
			}
		}

		// Fallback: store raw, non-autoloaded, and flag it.
		update_option( self::KEY_OPTION, $api_key, false );
		update_option( self::KEY_PLAIN_FLAG, 1, false );
	}

	/**
	 * Retrieve the decrypted secret API key.
	 *
	 * Reads the current v2 format, and still reads keys saved by older
	 * versions (v1, or the plaintext fallback). An older key is re-saved in
	 * the current format the first time it is read, so sites upgrade
	 * themselves without the owner re-entering anything.
	 *
	 * @return string Empty string when not set or undecryptable.
	 */
	public static function get_api_key() {
		$stored = get_option( self::KEY_OPTION, '' );
		if ( ! is_string( $stored ) || '' === $stored ) {
			return '';
		}

		$is_plain = (int) get_option( self::KEY_PLAIN_FLAG, 0 );
		if ( 1 === $is_plain ) {
			self::maybe_upgrade_storage( $stored );
			return $stored;
		}

		if ( 0 === strpos( $stored, 'v2:' ) ) {
			return self::open_v2( $stored );
		}

		if ( 0 === strpos( $stored, 'v1:' ) ) {
			$plain = self::open_v1( $stored );
			if ( '' !== $plain ) {
				self::maybe_upgrade_storage( $plain );
			}
			return $plain;
		}

		// Unexpected format: treat as unusable.
		return '';
	}

	/**
	 * Decrypt a v2 (authenticated) payload.
	 *
	 * @param string $stored The stored option value, including the prefix.
	 * @return string Empty string when it cannot be opened.
	 */
	private static function open_v2( $stored ) {
		if ( ! self::can_box() ) {
			return '';
		}
		$raw = base64_decode( substr( $stored, 3 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- binary payload for at-rest key storage, not obfuscation.
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return '';
		}
		$nonce = substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$box   = substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		try {
			$plain = sodium_crypto_secretbox_open( $box, $nonce, self::derive_box_key() );
		} catch ( Exception $e ) {
			unset( $e );
			return '';
		}
		return ( false === $plain ) ? '' : $plain;
	}

	/**
	 * Decrypt a legacy v1 (AES-256-CBC) payload saved by 0.16.0 or earlier.
	 *
	 * @param string $stored The stored option value, including the prefix.
	 * @return string Empty string when it cannot be opened.
	 */
	private static function open_v1( $stored ) {
		if ( ! self::can_encrypt() ) {
			return '';
		}
		$raw = base64_decode( substr( $stored, 3 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- binary AES payload for at-rest key storage, not obfuscation.
		if ( false === $raw ) {
			return '';
		}

		$iv_len = openssl_cipher_iv_length( self::CIPHER );
		if ( strlen( $raw ) <= $iv_len ) {
			return '';
		}

		$iv     = substr( $raw, 0, $iv_len );
		$cipher = substr( $raw, $iv_len );
		$key    = self::derive_key();

		$plain = openssl_decrypt( $cipher, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv );
		return ( false === $plain ) ? '' : $plain;
	}

	/**
	 * Re-save a key read from an older format in the current one.
	 *
	 * Runs at most once per request, and only when authenticated encryption
	 * is available, so a site that cannot encrypt is left exactly as it was.
	 *
	 * @param string $plain The decrypted key.
	 * @return void
	 */
	private static function maybe_upgrade_storage( $plain ) {
		static $tried = false;
		if ( $tried || ! self::can_box() ) {
			return;
		}
		$tried = true;
		self::set_api_key( $plain );
	}

	/**
	 * Is the stored API key sitting in the database unencrypted?
	 *
	 * True only on a server where encryption is unavailable. The settings
	 * screen uses this to tell the site owner.
	 *
	 * @return bool
	 */
	public static function is_key_plaintext() {
		$stored = get_option( self::KEY_OPTION, '' );
		return is_string( $stored ) && '' !== $stored && 1 === (int) get_option( self::KEY_PLAIN_FLAG, 0 );
	}

	/**
	 * Does a stored API key exist?
	 *
	 * @return bool
	 */
	public static function has_api_key() {
		return '' !== self::get_api_key();
	}

	/**
	 * A masked hint of the stored key, e.g. "sk_live_****abcd".
	 * Never returns the full key.
	 *
	 * @return string
	 */
	public static function masked_hint() {
		$key = self::get_api_key();
		if ( '' === $key ) {
			return '';
		}
		$len = strlen( $key );
		if ( $len <= 8 ) {
			return str_repeat( '*', max( 0, $len - 2 ) ) . substr( $key, -2 );
		}
		$prefix = substr( $key, 0, 4 );
		$suffix = substr( $key, -4 );
		return $prefix . '****' . $suffix;
	}

	/*
	 * ------------------------------------------------------------------
	 *  Settings page rendering
	 * ------------------------------------------------------------------
	 */

	/**
	 * Render the settings screen. Registered under the top-level menu.
	 *
	 * @return void
	 */
	/**
	 * Build the one-click "Connect to llemmy" URL and store a fresh state nonce (CSRF) the return
	 * callback must echo back. The user approves on llemmy.com; it redirects back here with a
	 * one-time code + the state. No API key or WordPress Application Password is ever pasted.
	 *
	 * @return string
	 */
	public static function connect_url() {
		$state = wp_generate_password( 32, false );
		set_transient( 'llemmy_connect_state_' . get_current_user_id(), $state, 15 * MINUTE_IN_SECONDS );
		$callback = admin_url( 'admin.php?page=' . Llemmy_Plugin::MENU_SETTINGS );
		return add_query_arg(
			array(
				'site'     => home_url( '/' ),
				'name'     => get_bloginfo( 'name' ),
				'redirect' => $callback,
				'state'    => $state,
			),
			self::get_base_url() . '/app/connect'
		);
	}

	/**
	 * Handle the one-click connect return from llemmy.com (hooked on admin_init). When the approval
	 * page redirects back with a one-time code + our state nonce, verify the state, exchange the code
	 * for an API key server-to-server, then complete the connection (pick the first project, register
	 * the site) with no further user input.
	 *
	 * @return void
	 */
	public static function handle_connect_callback() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the `state` param below IS the CSRF token, verified with hash_equals.
		if ( ! is_admin() || empty( $_GET['llemmy_connect'] ) || empty( $_GET['code'] ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$code         = sanitize_text_field( wp_unslash( $_GET['code'] ) );
		$state        = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$settings_url = admin_url( 'admin.php?page=' . Llemmy_Plugin::MENU_SETTINGS );

		$expected = get_transient( 'llemmy_connect_state_' . get_current_user_id() );
		delete_transient( 'llemmy_connect_state_' . get_current_user_id() );
		if ( '' === $state || empty( $expected ) || ! hash_equals( (string) $expected, $state ) ) {
			wp_safe_redirect( add_query_arg( 'llemmy_connect_error', 'state', $settings_url ) );
			exit;
		}

		$base_url = self::get_base_url();
		$home     = home_url( '/' );

		// Exchange the one-time code for the API key (public endpoint; no key needed yet).
		$exchange             = new Llemmy_Api( '', $base_url, '' );
		list( $data, $error ) = $exchange->connect_exchange( $code, $home );
		if ( '' !== $error || ! is_array( $data ) || empty( $data['api_key'] ) ) {
			wp_safe_redirect( add_query_arg( 'llemmy_connect_error', 'exchange', $settings_url ) );
			exit;
		}
		$api_key = (string) $data['api_key'];

		// Bind THIS site to the project that actually tracks its domain. Blindly picking the first
		// project bound a multi-project account (an agency, or the account owner) to the WRONG project,
		// which then showed ANOTHER project's data on this site. Match by domain; only auto-pick when
		// it is unambiguous (a single project); otherwise make the user choose in settings.
		$api                     = new Llemmy_Api( $api_key, $base_url, '' );
		list( $projects, $perr ) = $api->list_projects();

		$site_host  = strtolower( (string) wp_parse_url( $home, PHP_URL_HOST ) );
		$site_host  = preg_replace( '/^www\./', '', $site_host );
		$candidates = ( '' === $perr && is_array( $projects ) ) ? array_values( array_filter( $projects, 'is_array' ) ) : array();

		$project_id   = '';
		$project_name = '';

		// Prefer the project whose tracked domain matches this site.
		foreach ( $candidates as $p ) {
			if ( empty( $p['id'] ) ) {
				continue;
			}
			$pd = isset( $p['domain'] ) ? preg_replace( '/^www\./', '', strtolower( trim( (string) $p['domain'] ) ) ) : '';
			if ( '' !== $pd && '' !== $site_host && $pd === $site_host ) {
				$project_id   = (string) $p['id'];
				$project_name = isset( $p['name'] ) ? sanitize_text_field( (string) $p['name'] ) : $project_id;
				break;
			}
		}
		// No domain match: auto-pick ONLY when there is a single project (unambiguous).
		if ( '' === $project_id && 1 === count( $candidates ) && ! empty( $candidates[0]['id'] ) ) {
			$project_id   = (string) $candidates[0]['id'];
			$project_name = isset( $candidates[0]['name'] ) ? sanitize_text_field( (string) $candidates[0]['name'] ) : $project_id;
		}
		if ( '' === $project_id ) {
			// Unresolved: store the key and let the user choose a project in settings. Distinguish
			// "no projects yet" from "several, none matching this site" so the notice is accurate.
			self::set_api_key( $api_key );
			Llemmy_Entitlements::refresh();
			$reason = empty( $candidates ) ? 'noproject' : 'chooseproject';
			wp_safe_redirect( add_query_arg( 'llemmy_connect_error', $reason, $settings_url ) );
			exit;
		}

		// Register the site (idempotent get-or-create) so the tag can auto-install.
		$api2      = new Llemmy_Api( $api_key, $base_url, $project_id );
		$domain    = wp_parse_url( $home, PHP_URL_HOST );
		$domain    = is_string( $domain ) ? $domain : '';
		$site_name = sanitize_text_field( get_bloginfo( 'name' ) );

		list( $site_data ) = $api2->register_site( $domain, $site_name );
		$site_key          = ( is_array( $site_data ) && ! empty( $site_data['site_key'] ) ) ? sanitize_text_field( (string) $site_data['site_key'] ) : '';

		// Persist everything.
		self::set_api_key( $api_key );
		self::update(
			array(
				'base_url'    => $base_url,
				'project_id'  => $project_id,
				'tag_enabled' => true,
			)
		);
		update_option( 'llemmy_project_name', $project_name, false );
		update_option( 'llemmy_site_domain', $domain, false );
		if ( '' !== $site_key ) {
			Llemmy_Tag::set_site_key( $site_key );
		}
		Llemmy_Entitlements::refresh();
		delete_transient( Llemmy_Network::METRIC_TRANSIENT );
		Llemmy_Readiness::mark_connected();

		wp_safe_redirect( add_query_arg( 'llemmy_connected', '1', $settings_url ) );
		exit;
	}

	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'llemmy' ) );
		}

		$base_url    = self::get_base_url();
		$project_id  = self::get_project_id();
		$project_nm  = get_option( 'llemmy_project_name', '' );
		$managed_by  = self::get_managed_by();
		$tag_enabled = self::is_tag_enabled();
		$connected   = self::has_api_key();
		$hint        = self::masked_hint();
		$pricing_url = $base_url . '/pricing';
		$app_url     = $base_url . '/app';
		// One-click connect URL (fresh state nonce). Only built when not yet connected.
		$connect_url = $connected ? '' : self::connect_url();

		// One-click connect result notices (set by handle_connect_callback's redirect).
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display-only flags on our own redirect.
		$just_connected = ! empty( $_GET['llemmy_connected'] );
		$connect_error  = isset( $_GET['llemmy_connect_error'] ) ? sanitize_key( wp_unslash( $_GET['llemmy_connect_error'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		// Entitlements drive the plan badge + the badge-removal toggle. When
		// disconnected these fall back to the safe FREE defaults.
		$plan_name  = Llemmy_Entitlements::plan();
		$is_paid    = Llemmy_Entitlements::is_paid();
		$show_badge = self::show_badge();
		// The badge is an explicit OPT-IN on every plan (off by default, per
		// WordPress.org guideline 10); the checkbox always reflects the stored
		// value and is always editable.
		$badge_checkbox_on = $show_badge;
		?>
		<div class="wrap llemmy-wrap">
			<h1 class="llemmy-page-title">
				<span class="llemmy-mark">llemmy</span>
				<?php echo esc_html__( 'Settings', 'llemmy' ); ?>
			</h1>

			<p class="llemmy-subtitle">
				<?php echo esc_html__( 'Connect this site to llemmy to install the AI-traffic tag and surface your GEO analytics in wp-admin.', 'llemmy' ); ?>
			</p>

			<?php if ( self::is_key_plaintext() ) : ?>
				<div class="notice notice-warning"><p><?php echo esc_html__( 'Your llemmy API key is saved without encryption, because this server has no encryption library available. Ask your host to enable the PHP sodium extension, then save your settings again to encrypt it.', 'llemmy' ); ?></p></div>
			<?php endif; ?>

			<?php if ( $just_connected ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html__( 'Connected to llemmy. Your AI-traffic tag is installed and your GEO analytics are loading.', 'llemmy' ); ?></p></div>
			<?php elseif ( '' !== $connect_error ) : ?>
				<?php
				$is_choose = ( 'chooseproject' === $connect_error );
				if ( 'noproject' === $connect_error ) {
					$connect_msg = __( 'Connected your key, but your llemmy account has no project yet. Create one in llemmy, then reconnect.', 'llemmy' );
				} elseif ( $is_choose ) {
					// Not an error: the connect worked, but a multi-project account needs the user to say
					// which project THIS site reports into (we never auto-bind the wrong one).
					$connect_msg = __( 'Connected. Your account has several projects and none matched this site, so choose which one this site reports into below, then Save changes.', 'llemmy' );
				} elseif ( 'exchange' === $connect_error ) {
					$connect_msg = __( 'That connect link expired before it completed. Please try connecting again.', 'llemmy' );
				} else {
					$connect_msg = __( 'The connection could not be verified. Please try connecting again.', 'llemmy' );
				}
				?>
				<div class="notice <?php echo $is_choose ? 'notice-warning' : 'notice-error'; ?> is-dismissible"><p><?php echo esc_html( $connect_msg ); ?></p></div>
			<?php endif; ?>

			<div class="llemmy-card" id="llemmy-connect-card">
				<h2><?php echo esc_html__( 'Connection', 'llemmy' ); ?></h2>

				<p class="description">
					<?php echo esc_html__( 'Connecting is free: analytics, the AI-traffic tag, content opportunities and a couple of free content briefs are included with a free llemmy account. Unlimited briefs, WordPress drafts and Campaigns effectiveness tracking need a paid plan.', 'llemmy' ); ?>
				</p>

				<?php if ( '' !== $connect_url ) : ?>
					<p style="margin:14px 0 6px">
						<a class="button button-primary button-hero" href="<?php echo esc_url( $connect_url ); ?>">
							<?php echo esc_html__( 'Connect to llemmy', 'llemmy' ); ?>
						</a>
					</p>
					<p class="description" style="margin-top:6px">
						<?php echo esc_html__( 'One click: sign in or create a free account, approve, and you are connected. No API key to paste, no WordPress Application Password needed.', 'llemmy' ); ?>
					</p>
					<hr style="margin:18px 0" />
					<p class="description" style="margin-bottom:10px">
						<strong><?php echo esc_html__( 'Prefer to paste a key?', 'llemmy' ); ?></strong>
						<?php echo esc_html__( 'Enter it manually below instead.', 'llemmy' ); ?>
					</p>
				<?php endif; ?>

				<table class="form-table" role="presentation">
					<tbody>
						<tr>
							<th scope="row">
								<label for="llemmy-api-key"><?php echo esc_html__( 'API key', 'llemmy' ); ?></label>
							</th>
							<td>
								<input
									type="password"
									id="llemmy-api-key"
									class="regular-text"
									autocomplete="off"
									placeholder="<?php echo $connected ? esc_attr__( 'Key stored. Leave blank to keep it.', 'llemmy' ) : esc_attr__( 'Paste your llemmy API key', 'llemmy' ); ?>"
								/>
								<?php if ( $connected ) : ?>
									<p class="description llemmy-key-hint">
										<?php
										echo esc_html(
											sprintf(
												/* translators: %s: masked key hint */
												__( 'Connected. Stored key: %s', 'llemmy' ),
												$hint
											)
										);
										?>
									</p>
								<?php else : ?>
									<p class="description">
										<?php
										echo wp_kses_post(
											sprintf(
												/* translators: %s: settings/keys URL */
												__( 'Create a key in your llemmy account under Settings then API Keys. <a href="%s" target="_blank" rel="noopener">Open llemmy</a>.', 'llemmy' ),
												esc_url( $app_url )
											)
										);
										?>
									</p>
								<?php endif; ?>
							</td>
						</tr>
						<tr>
							<th scope="row">
								<label for="llemmy-project"><?php echo esc_html__( 'Project', 'llemmy' ); ?></label>
							</th>
							<td>
								<select id="llemmy-project" class="regular-text" data-current="<?php echo esc_attr( $project_id ); ?>">
									<?php if ( $project_id ) : ?>
										<option value="<?php echo esc_attr( $project_id ); ?>" selected>
											<?php echo esc_html( $project_nm ? $project_nm : $project_id ); ?>
										</option>
									<?php else : ?>
										<option value=""><?php echo esc_html__( 'Test your key to load projects', 'llemmy' ); ?></option>
									<?php endif; ?>
								</select>
								<button type="button" class="button" id="llemmy-load-projects">
									<?php echo esc_html__( 'Test key and load projects', 'llemmy' ); ?>
								</button>
								<p class="description">
									<?php echo esc_html__( 'Choose which llemmy project this site reports into. Agencies: give each client site its own project so its data stays separate.', 'llemmy' ); ?>
								</p>
							</td>
						</tr>
						<tr>
							<th scope="row">
								<label for="llemmy-managed-by"><?php echo esc_html__( 'Managed by', 'llemmy' ); ?></label>
							</th>
							<td>
								<input
									type="text"
									id="llemmy-managed-by"
									class="regular-text"
									value="<?php echo esc_attr( $managed_by ); ?>"
									placeholder="<?php echo esc_attr__( 'Your agency name (optional)', 'llemmy' ); ?>"
								/>
								<p class="description">
									<?php echo esc_html__( 'Optional. For agencies and consultants: shows a small "Site managed by" note on the llemmy dashboard in wp-admin. Leave blank to hide it.', 'llemmy' ); ?>
								</p>
							</td>
						</tr>
						<?php if ( $connected ) : ?>
						<tr>
							<th scope="row"><?php echo esc_html__( 'Plan', 'llemmy' ); ?></th>
							<td>
								<span class="llemmy-plan-pill<?php echo $is_paid ? ' is-paid' : ''; ?>">
									<?php echo esc_html( $plan_name ); ?>
								</span>
								<p class="description">
									<?php if ( $is_paid ) : ?>
										<?php echo esc_html__( 'Content generation and Campaigns effectiveness tracking are included on your plan.', 'llemmy' ); ?>
									<?php else : ?>
										<?php
										echo wp_kses_post(
											sprintf(
												/* translators: %s: pricing URL */
												__( 'The free plan includes analytics and content opportunities. <a href="%s" target="_blank" rel="noopener">Upgrade</a> to generate briefs and drafts, track campaign effectiveness, and remove the badge.', 'llemmy' ),
												esc_url( $pricing_url )
											)
										);
										?>
									<?php endif; ?>
								</p>
							</td>
						</tr>
						<?php endif; ?>
						<tr>
							<th scope="row"><?php echo esc_html__( 'AI-traffic tag', 'llemmy' ); ?></th>
							<td>
								<label for="llemmy-tag-enabled">
									<input
										type="checkbox"
										id="llemmy-tag-enabled"
										value="1"
										<?php checked( $tag_enabled ); ?>
									/>
									<?php echo esc_html__( 'Auto-install the llemmy AI-traffic tag on this site', 'llemmy' ); ?>
								</label>
								<p class="description">
									<?php echo esc_html__( 'The tag is only injected when it is not already present on your site. It carries a public site token, never your secret API key.', 'llemmy' ); ?>
								</p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php echo esc_html__( 'Powered by llemmy badge', 'llemmy' ); ?></th>
							<td>
								<label for="llemmy-show-badge">
									<input
										type="checkbox"
										id="llemmy-show-badge"
										value="1"
										<?php checked( $badge_checkbox_on ); ?>
									/>
									<?php echo esc_html__( "Show an 'AI visibility by llemmy' badge in the site footer", 'llemmy' ); ?>
								</label>
								<p class="description">
									<?php echo esc_html__( 'Off by default and entirely optional on every plan. If you check this box, a small "AI visibility by llemmy" link is added to your site footer. Nothing is shown on your site unless you enable it here.', 'llemmy' ); ?>
								</p>
							</td>
						</tr>
					</tbody>
				</table>
				<?php
				/*
				 * Self-hosting lives behind a disclosure, not in front of the API key.
				 *
				 * "llemmy base URL" used to be the FIRST field on this screen. Self-hosting is a
				 * niche path, so the first thing nearly every installer saw was a question that
				 * does not apply to them, phrased as if it might. It also implies a decision where
				 * there is none: the default is correct for everyone using llemmy.com.
				 *
				 * The field still works, and a self-hoster who needs it will open "Advanced".
				 * Collapsed by default UNLESS the stored value is already non-default, so an
				 * existing self-hosted install still sees its own setting without hunting.
				 */
				$is_self_hosted = ( untrailingslashit( $base_url ) !== untrailingslashit( self::DEFAULT_BASE_URL ) );
				?>
				<details class="llemmy-advanced"<?php echo $is_self_hosted ? ' open' : ''; ?>>
					<summary><?php echo esc_html__( 'Advanced (self-hosted llemmy)', 'llemmy' ); ?></summary>
					<table class="form-table" role="presentation">
						<tbody>
							<tr>
								<th scope="row">
									<label for="llemmy-base-url"><?php echo esc_html__( 'llemmy base URL', 'llemmy' ); ?></label>
								</th>
								<td>
									<input
										type="url"
										id="llemmy-base-url"
										class="regular-text"
										value="<?php echo esc_attr( $base_url ); ?>"
										placeholder="https://llemmy.com"
									/>
									<p class="description">
										<?php echo esc_html__( 'Only change this if you run your own llemmy instance. Everyone else should leave it alone.', 'llemmy' ); ?>
									</p>
								</td>
							</tr>
						</tbody>
					</table>
				</details>


				<p class="submit">
					<button type="button" class="button button-primary" id="llemmy-save-connection">
						<?php echo esc_html__( 'Save and connect', 'llemmy' ); ?>
					</button>
					<span class="llemmy-inline-status" id="llemmy-connect-status" aria-live="polite"></span>
				</p>
			</div>

			<?php self::render_aiready_card(); ?>

			<?php self::render_crawlers_indexnow_card(); ?>

			<p class="llemmy-footnote">
				<?php
				echo wp_kses_post(
					sprintf(
						/* translators: %s: pricing URL */
						__( 'Connect, analytics, and content opportunities are free. Generating briefs and drafts and Campaigns effectiveness tracking need a paid plan. <a href="%s" target="_blank" rel="noopener">See plans</a>.', 'llemmy' ),
						esc_url( $pricing_url )
					)
				);
				?>
			</p>
		</div>
		<?php
	}

	/**
	 * Render the "AI readiness" card: three independent toggles (JSON-LD
	 * schema, robots.txt AI-crawler rules, llms.txt), each with an honest
	 * status line. These features are local to this site, free, and work
	 * without a llemmy connection.
	 *
	 * @return void
	 */
	private static function render_aiready_card() {
		$seo_plugin      = Llemmy_AIReady::seo_plugin_name();
		$schema_on       = Llemmy_AIReady::schema_enabled();
		$robots_on       = Llemmy_AIReady::robots_enabled();
		$llms_on         = Llemmy_AIReady::llms_enabled();
		$physical_robots = Llemmy_AIReady::physical_robots_exists();
		$physical_llms   = Llemmy_AIReady::physical_llms_exists();
		$llms_url        = home_url( '/llms.txt' );
		$pretty_links    = (bool) get_option( 'permalink_structure' );
		?>
		<div class="llemmy-card" id="llemmy-aiready-card">
			<h2><?php echo esc_html__( 'AI readiness', 'llemmy' ); ?></h2>
			<p class="description">
				<?php echo esc_html__( 'Make this site easier for AI engines to read and cite. Everything here runs locally, is free, and needs no llemmy account.', 'llemmy' ); ?>
			</p>

			<table class="form-table" role="presentation">
				<tbody>
					<tr>
						<th scope="row"><?php echo esc_html__( 'JSON-LD schema', 'llemmy' ); ?></th>
						<td>
							<label for="llemmy-aiready-schema">
								<input
									type="checkbox"
									id="llemmy-aiready-schema"
									value="1"
									<?php checked( $schema_on ); ?>
								/>
								<?php echo esc_html__( 'Add Organization and Article schema to this site', 'llemmy' ); ?>
							</label>
							<p class="description">
								<?php if ( '' !== $seo_plugin ) : ?>
									<?php
									echo esc_html(
										sprintf(
											/* translators: %s: name of the active SEO plugin */
											__( 'Schema markup is handled by %s, so llemmy leaves this off by default. Two schema sources on one page is rarely what you want.', 'llemmy' ),
											$seo_plugin
										)
									);
									?>
								<?php elseif ( $schema_on ) : ?>
									<?php echo esc_html__( 'Active: Organization schema on the front page, Article schema with datePublished and dateModified on posts and pages.', 'llemmy' ); ?>
								<?php else : ?>
									<?php echo esc_html__( 'Off. Turn it on to emit Organization schema on the front page and Article schema on posts and pages.', 'llemmy' ); ?>
								<?php endif; ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php echo esc_html__( 'AI crawlers in robots.txt', 'llemmy' ); ?></th>
						<td>
							<label for="llemmy-aiready-robots">
								<input
									type="checkbox"
									id="llemmy-aiready-robots"
									value="1"
									<?php checked( $robots_on ); ?>
								/>
								<?php echo esc_html__( 'Explicitly welcome the major AI crawlers in robots.txt', 'llemmy' ); ?>
							</label>
							<p class="description">
								<?php if ( $physical_robots ) : ?>
									<?php echo esc_html__( 'A physical robots.txt file exists on your server, and the server serves it directly. This option has no effect until that file is removed.', 'llemmy' ); ?>
								<?php elseif ( $robots_on ) : ?>
									<?php echo esc_html__( 'Active: GPTBot, OAI-SearchBot, ClaudeBot, PerplexityBot, Google-Extended and other AI crawlers are explicitly allowed, and your sitemap is referenced.', 'llemmy' ); ?>
								<?php else : ?>
									<?php echo esc_html__( 'Off. WordPress serves its default robots.txt without the AI-crawler rules.', 'llemmy' ); ?>
								<?php endif; ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php echo esc_html__( 'llms.txt', 'llemmy' ); ?></th>
						<td>
							<label for="llemmy-aiready-llms">
								<input
									type="checkbox"
									id="llemmy-aiready-llms"
									value="1"
									<?php checked( $llms_on ); ?>
								/>
								<?php echo esc_html__( 'Publish an llms.txt overview of this site', 'llemmy' ); ?>
							</label>
							<p class="description">
								<?php if ( $physical_llms ) : ?>
									<?php echo esc_html__( 'A physical llms.txt file exists on your server, and the server serves it directly. The generated one stays out of the way until that file is removed.', 'llemmy' ); ?>
								<?php elseif ( $llms_on ) : ?>
									<?php
									echo wp_kses_post(
										sprintf(
											/* translators: %s: llms.txt URL */
											__( 'Active: a plain-text markdown overview of your site name, key pages and recent posts. <a href="%s" target="_blank" rel="noopener">View your llms.txt</a>.', 'llemmy' ),
											esc_url( $llms_url )
										)
									);
									if ( ! $pretty_links ) {
										echo ' ';
										echo esc_html__( 'Note: your site uses plain permalinks, which cannot route /llms.txt. Choose any pretty permalink structure under Settings, Permalinks.', 'llemmy' );
									}
									?>
								<?php else : ?>
									<?php echo esc_html__( 'Off until you enable it. llms.txt is a plain-text markdown index some AI tools read to understand a site.', 'llemmy' ); ?>
								<?php endif; ?>
							</p>
						</td>
					</tr>
				</tbody>
			</table>

			<p class="submit">
				<button type="button" class="button button-primary" id="llemmy-save-aiready">
					<?php echo esc_html__( 'Save AI readiness', 'llemmy' ); ?>
				</button>
				<span class="llemmy-inline-status" id="llemmy-aiready-status" aria-live="polite"></span>
			</p>
		</div>
		<?php
	}

	/**
	 * Render the "AI crawlers and IndexNow" card: the crawler-telemetry
	 * toggle, the IndexNow toggle + test button, and the last-10-pings log.
	 * Both features are OFF by default (each involves an external request
	 * once enabled) and need no llemmy account; the descriptions below name
	 * the exact external service each opt-in contacts.
	 *
	 * @return void
	 */
	private static function render_crawlers_indexnow_card() {
		$crawlers_on  = self::is_crawler_tracking_enabled();
		$indexnow_on  = self::is_indexnow_enabled();
		$ping_on      = self::is_install_ping_enabled();
		$key_location = Llemmy_Indexnow::key_location();
		$pings        = Llemmy_Indexnow::recent_pings();
		$crawlers_url = admin_url( 'admin.php?page=' . Llemmy_Plugin::MENU_CRAWLERS );
		$pretty_links = (bool) get_option( 'permalink_structure' );
		?>
		<div class="llemmy-card" id="llemmy-crawlers-card">
			<h2><?php echo esc_html__( 'AI crawlers, IndexNow and install count', 'llemmy' ); ?></h2>
			<p class="description">
				<?php echo esc_html__( 'Count the AI bots that read this site, and tell search engines the moment you publish. Everything here is off by default, needs no llemmy account, and makes no external requests until you enable it.', 'llemmy' ); ?>
			</p>

			<table class="form-table" role="presentation">
				<tbody>
					<tr>
						<th scope="row"><?php echo esc_html__( 'Help llemmy count installs', 'llemmy' ); ?></th>
						<td>
							<label for="llemmy-install-ping">
								<input
									type="checkbox"
									id="llemmy-install-ping"
									value="1"
									<?php checked( $ping_on ); ?>
								/>
								<?php echo esc_html__( 'Share an anonymous install count', 'llemmy' ); ?>
							</label>
							<p class="description">
								<?php echo esc_html__( 'Optional, and off unless you tick it. When enabled, the plugin sends llemmy.com four values, once now and then once a week: a random id generated on this site for this purpose, the plugin version, your WordPress version and your PHP version. It does not send your domain, site name, account, content or anything about your visitors. Untick to stop and delete the id.', 'llemmy' ); ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php echo esc_html__( 'AI crawler visits', 'llemmy' ); ?></th>
						<td>
							<label for="llemmy-crawler-tracking">
								<input
									type="checkbox"
									id="llemmy-crawler-tracking"
									value="1"
									<?php checked( $crawlers_on ); ?>
								/>
								<?php echo esc_html__( 'Track AI crawler visits', 'llemmy' ); ?>
							</label>
							<p class="description">
								<?php echo esc_html__( 'Counts requests from known AI bots (GPTBot, ClaudeBot, PerplexityBot and others) by day, bot and path, stored locally on your server. Bots only: no visitor IPs and no human data are ever stored. When enabled, a daily job also downloads the published bot IP lists from openai.com so bot hits can be verified as genuine; nothing about your site or visitors is sent.', 'llemmy' ); ?>
								<?php if ( $crawlers_on ) : ?>
									<a href="<?php echo esc_url( $crawlers_url ); ?>"><?php echo esc_html__( 'View the AI crawlers report', 'llemmy' ); ?></a>
								<?php endif; ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php echo esc_html__( 'IndexNow', 'llemmy' ); ?></th>
						<td>
							<label for="llemmy-indexnow-enabled">
								<input
									type="checkbox"
									id="llemmy-indexnow-enabled"
									value="1"
									<?php checked( $indexnow_on ); ?>
								/>
								<?php echo esc_html__( 'Ping IndexNow on publish and update', 'llemmy' ); ?>
							</label>
							<p class="description">
								<?php echo esc_html__( 'When enabled, publishing, updating or unpublishing a post sends that post\'s URL, your site host and your IndexNow key to api.indexnow.org, which shares it with Bing and the other participating engines so they hear about the change immediately instead of waiting for a recrawl. Bing\'s index is one of the sources ChatGPT search reads, so faster indexing can mean your content becomes citable sooner. No content and no visitor data are sent.', 'llemmy' ); ?>
								<?php if ( $indexnow_on && '' !== $key_location ) : ?>
									<?php
									echo wp_kses_post(
										sprintf(
											/* translators: %s: key file URL */
											__( 'Ownership is proven by a key file at <a href="%s" target="_blank" rel="noopener">this URL</a>.', 'llemmy' ),
											esc_url( $key_location )
										)
									);
									?>
								<?php endif; ?>
								<?php if ( $indexnow_on && ! $pretty_links ) : ?>
									<?php echo esc_html__( 'Note: your site uses plain permalinks, which cannot route the key file. Choose any pretty permalink structure under Settings, Permalinks.', 'llemmy' ); ?>
								<?php endif; ?>
							</p>
							<p>
								<button type="button" class="button" id="llemmy-indexnow-test" <?php disabled( ! $indexnow_on ); ?>>
									<?php echo esc_html__( 'Send a test ping', 'llemmy' ); ?>
								</button>
								<span class="llemmy-inline-status" id="llemmy-indexnow-test-status" aria-live="polite"></span>
							</p>
							<?php if ( ! empty( $pings ) ) : ?>
								<table class="llemmy-table llemmy-pings">
									<thead>
										<tr>
											<th><?php echo esc_html__( 'URL', 'llemmy' ); ?></th>
											<th><?php echo esc_html__( 'When', 'llemmy' ); ?></th>
											<th><?php echo esc_html__( 'Status', 'llemmy' ); ?></th>
										</tr>
									</thead>
									<tbody>
										<?php foreach ( $pings as $ping ) : ?>
											<tr>
												<td><?php echo esc_html( $ping['url'] ); ?></td>
												<td>
													<?php
													echo esc_html(
														sprintf(
															/* translators: %s: human time diff */
															__( '%s ago', 'llemmy' ),
															human_time_diff( $ping['time'] )
														)
													);
													?>
												</td>
												<td>
													<?php echo ( $ping['status'] > 0 ) ? esc_html( (string) $ping['status'] ) : esc_html__( 'no response', 'llemmy' ); ?>
												</td>
											</tr>
										<?php endforeach; ?>
									</tbody>
								</table>
								<p class="description">
									<?php echo esc_html__( 'Last 10 pings. A 200 or 202 means the notification was accepted; acceptance does not guarantee or time indexing.', 'llemmy' ); ?>
								</p>
							<?php endif; ?>
						</td>
					</tr>
				</tbody>
			</table>

			<p class="submit">
				<button type="button" class="button button-primary" id="llemmy-save-crawlers">
					<?php echo esc_html__( 'Save crawler and IndexNow settings', 'llemmy' ); ?>
				</button>
				<span class="llemmy-inline-status" id="llemmy-crawlers-status" aria-live="polite"></span>
			</p>
		</div>
		<?php
	}
}
