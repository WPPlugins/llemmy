<?php
/**
 * Anonymous install count (opt-in, OFF by default).
 *
 * When the site admin ticks "Share an anonymous install count" in settings,
 * the plugin sends one small request to llemmy.com right away and then once
 * a week. It carries exactly four values: a random install id generated on
 * this site for this purpose, the plugin version, the WordPress version and
 * the PHP version. No domain, no site name, no account, no content, no
 * visitor data. Unticking the box stops the requests and deletes the id.
 *
 * Nothing in this file runs until the box is ticked.
 *
 * @package Llemmy
 */

defined( 'ABSPATH' ) || exit;

/**
 * Opt-in anonymous install ping.
 */
class Llemmy_Ping {

	const CRON_HOOK = 'llemmy_install_ping_weekly';
	const ID_OPTION = 'llemmy_install_id';
	const ENDPOINT  = 'https://llemmy.com/api/v2/plugin/ping';

	/**
	 * Register the cron handler.
	 *
	 * @return void
	 */
	public function register() {
		add_action( self::CRON_HOOK, array( __CLASS__, 'send' ) );
	}

	/**
	 * Apply the saved choice: on = ensure an id and a weekly schedule and
	 * send the first ping; off = unschedule and delete the id.
	 *
	 * @param bool $enabled Whether the admin opted in.
	 * @param bool $was     Whether it was already on before this save.
	 * @return void
	 */
	public static function apply( $enabled, $was ) {
		if ( ! $enabled ) {
			self::clear_cron();
			delete_option( self::ID_OPTION );
			return;
		}
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + WEEK_IN_SECONDS, 'weekly', self::CRON_HOOK );
		}
		if ( ! $was ) {
			self::send();
		}
	}

	/**
	 * The random install id, created on first use after opt-in.
	 *
	 * @return string
	 */
	private static function install_id() {
		$id = (string) get_option( self::ID_OPTION, '' );
		if ( '' === $id ) {
			$id = wp_generate_uuid4();
			update_option( self::ID_OPTION, $id, false );
		}
		return $id;
	}

	/**
	 * Send one ping. Does nothing unless the admin has opted in.
	 *
	 * @return void
	 */
	public static function send() {
		if ( ! Llemmy_Settings::is_install_ping_enabled() ) {
			return;
		}
		wp_remote_post(
			self::ENDPOINT,
			array(
				'timeout'  => 5,
				'blocking' => false,
				'headers'  => array( 'Content-Type' => 'application/json' ),
				'body'     => wp_json_encode(
					array(
						'install_id'     => self::install_id(),
						'plugin_version' => LLEMMY_VERSION,
						'wp_version'     => get_bloginfo( 'version' ),
						'php_version'    => PHP_VERSION,
					)
				),
			)
		);
	}

	/**
	 * Unschedule the weekly ping (opt-out, deactivation).
	 *
	 * @return void
	 */
	public static function clear_cron() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}
}
