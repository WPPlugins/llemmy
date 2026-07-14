<?php
/**
 * AI-traffic tag install + external-tag detection.
 *
 * Responsibilities:
 *  - Detect whether a llemmy tag (data-llemmy script) is ALREADY on the site,
 *    installed by some other means, so we never double-inject.
 *  - On wp_head (priority 5), inject the stored site_key snippet only when the
 *    tag is enabled and no external tag was detected.
 *  - Provide an admin notice when an external tag is found.
 *
 * @package Llemmy
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class Llemmy_Tag
 */
class Llemmy_Tag {

	/**
	 * Option key: the public site token from POST /api/v2/sites.
	 *
	 * @var string
	 */
	const SITE_KEY_OPTION = 'llemmy_site_key';

	/**
	 * Option key: bool flag when an external (not-ours) tag is on the home page.
	 *
	 * @var string
	 */
	const EXTERNAL_FLAG = 'llemmy_tag_detected_external';

	/**
	 * Option key: timestamp of the last external-tag scan.
	 *
	 * @var string
	 */
	const LAST_CHECK = 'llemmy_tag_last_check';

	/**
	 * Script handle for the enqueued tag loader.
	 *
	 * @var string
	 */
	const SCRIPT_HANDLE = 'llemmy-tag';

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'wp_enqueue_scripts', array( $this, 'maybe_inject' ), 5 );
		add_filter( 'script_loader_tag', array( $this, 'filter_tag_attributes' ), 10, 2 );
	}

	/**
	 * Get the stored public site key.
	 *
	 * @return string
	 */
	public static function get_site_key() {
		return (string) get_option( self::SITE_KEY_OPTION, '' );
	}

	/**
	 * Store the public site key.
	 *
	 * @param string $site_key The site token.
	 * @return void
	 */
	public static function set_site_key( $site_key ) {
		update_option( self::SITE_KEY_OPTION, (string) $site_key, false );
	}

	/**
	 * Whether an external tag was detected on the last scan.
	 *
	 * @return bool
	 */
	public static function external_detected() {
		return (bool) get_option( self::EXTERNAL_FLAG, false );
	}

	/**
	 * Whether we will actually inject on the front end.
	 *
	 * @return bool
	 */
	public static function will_inject() {
		return Llemmy_Settings::is_tag_enabled()
			&& '' !== self::get_site_key()
			&& ! self::external_detected();
	}

	/**
	 * Front-end: enqueue the tag loader in <head> when appropriate.
	 *
	 * @return void
	 */
	public function maybe_inject() {
		if ( ! self::will_inject() ) {
			return;
		}

		$site_key = self::get_site_key();
		if ( '' === $site_key ) {
			return;
		}

		$base_url = Llemmy_Settings::get_base_url();

		// External loader; versioned server-side, so no cache-buster.
		wp_enqueue_script( self::SCRIPT_HANDLE, $base_url . '/t.js', array(), null, false ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion
	}

	/**
	 * Add async + the PUBLIC site token (data-llemmy) to our enqueued loader.
	 * Ours is marked data-llemmy-src="wp" so the external-tag scan skips it.
	 *
	 * @param string $tag    The complete script tag HTML.
	 * @param string $handle The script handle being printed.
	 * @return string
	 */
	public function filter_tag_attributes( $tag, $handle ) {
		if ( self::SCRIPT_HANDLE !== $handle ) {
			return $tag;
		}
		$site_key = self::get_site_key();
		return str_replace(
			' src=',
			' async data-llemmy="' . esc_attr( $site_key ) . '" data-llemmy-src="wp" src=',
			$tag
		);
	}

	/**
	 * Scan the site home page for an existing llemmy tag.
	 *
	 * Sets the external-detected flag to true when a script carrying a
	 * data-llemmy attribute is present that is NOT our own injection
	 * (ours is marked data-llemmy-src="wp").
	 *
	 * @return array array( $detected(bool), $error(string) )
	 */
	public static function recheck_external() {
		$home = home_url( '/' );

		$response = wp_remote_get(
			$home,
			array(
				'timeout'     => 15,
				'redirection' => 3,
				'headers'     => array(
					'User-Agent' => 'llemmy-wp-tagcheck/' . LLEMMY_VERSION,
				),
			)
		);

		update_option( self::LAST_CHECK, time(), false );

		if ( is_wp_error( $response ) ) {
			// Do not change the flag on a fetch error; report it.
			return array( self::external_detected(), $response->get_error_message() );
		}

		$html = (string) wp_remote_retrieve_body( $response );
		if ( '' === $html ) {
			return array( self::external_detected(), __( 'Could not read the site home page to check for a tag.', 'llemmy' ) );
		}

		$detected = self::html_has_external_tag( $html );
		update_option( self::EXTERNAL_FLAG, $detected ? 1 : 0, false );

		return array( $detected, '' );
	}

	/**
	 * Given a chunk of HTML, decide if it contains a NON-ours llemmy tag.
	 *
	 * A llemmy tag is any <script> tag bearing a data-llemmy attribute.
	 * Our own injection also bears data-llemmy-src="wp", so a script that
	 * has data-llemmy WITHOUT our marker counts as external.
	 *
	 * @param string $html Page HTML.
	 * @return bool
	 */
	public static function html_has_external_tag( $html ) {
		// Find every <script ...> opening tag.
		if ( ! preg_match_all( '/<script\b[^>]*>/i', $html, $matches ) ) {
			return false;
		}

		foreach ( $matches[0] as $tag ) {
			// Must carry a data-llemmy attribute to be a llemmy tag at all.
			if ( ! preg_match( '/\bdata-llemmy\b/i', $tag ) ) {
				continue;
			}
			// If it is our own injection it will carry data-llemmy-src="wp".
			if ( preg_match( '/\bdata-llemmy-src\s*=\s*("|\')wp\1/i', $tag ) ) {
				continue;
			}
			// A llemmy tag that is not ours: external install present.
			return true;
		}

		return false;
	}

	/**
	 * Admin notice when an external tag is detected.
	 *
	 * Scoped to the plugin's own screens only (guideline 11: notices must be
	 * limited in scope) — it is purely informational for someone already
	 * looking at llemmy, so it has no business on other admin pages.
	 *
	 * @return void
	 */
	public static function maybe_admin_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || false === strpos( (string) $screen->id, 'llemmy' ) ) {
			return;
		}
		if ( ! self::external_detected() ) {
			return;
		}
		if ( ! Llemmy_Settings::is_tag_enabled() ) {
			return;
		}
		?>
		<div class="notice notice-info is-dismissible">
			<p>
				<?php
				echo esc_html__( 'llemmy: a llemmy tag is already present on your site, so auto-injection is paused to avoid duplicates. Nothing more to do here.', 'llemmy' );
				?>
			</p>
		</div>
		<?php
	}
}
