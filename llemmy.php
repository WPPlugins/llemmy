<?php
/**
 * Plugin Name:       llemmy - AI Visibility, GEO & AI Traffic Analytics
 * Plugin URI:        https://llemmy.com/features/wordpress
 * Description:       See how ChatGPT, Claude, Perplexity and Google AI talk about your brand, measure your AI traffic, and turn visibility gaps into WordPress content.
 * Version:           0.18.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            llemmy
 * Author URI:        https://llemmy.com
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       llemmy
 * Domain Path:       /languages
 *
 * @package Llemmy
 */

defined( 'ABSPATH' ) || exit;

/**
 * Plugin constants.
 */
define( 'LLEMMY_VERSION', '0.18.0' );
define( 'LLEMMY_PLUGIN_FILE', __FILE__ );
define( 'LLEMMY_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'LLEMMY_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'LLEMMY_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );

/**
 * Include the plugin classes.
 */
require_once LLEMMY_PLUGIN_DIR . 'includes/class-llemmy-settings.php';
require_once LLEMMY_PLUGIN_DIR . 'includes/class-llemmy-api.php';
require_once LLEMMY_PLUGIN_DIR . 'includes/class-llemmy-entitlements.php';
require_once LLEMMY_PLUGIN_DIR . 'includes/class-llemmy-tag.php';
require_once LLEMMY_PLUGIN_DIR . 'includes/class-llemmy-aiready.php';
require_once LLEMMY_PLUGIN_DIR . 'includes/class-llemmy-badge.php';
require_once LLEMMY_PLUGIN_DIR . 'includes/class-llemmy-admin.php';
require_once LLEMMY_PLUGIN_DIR . 'includes/class-llemmy-content.php';
require_once LLEMMY_PLUGIN_DIR . 'includes/class-llemmy-content-studio.php';
require_once LLEMMY_PLUGIN_DIR . 'includes/class-llemmy-campaigns.php';
require_once LLEMMY_PLUGIN_DIR . 'includes/class-llemmy-metabox.php';
require_once LLEMMY_PLUGIN_DIR . 'includes/class-llemmy-ajax.php';
require_once LLEMMY_PLUGIN_DIR . 'includes/class-llemmy-network.php';
require_once LLEMMY_PLUGIN_DIR . 'includes/class-llemmy-crawlers.php';
require_once LLEMMY_PLUGIN_DIR . 'includes/class-llemmy-indexnow.php';
require_once LLEMMY_PLUGIN_DIR . 'includes/class-llemmy-ping.php';
require_once LLEMMY_PLUGIN_DIR . 'includes/class-llemmy-readiness.php';
require_once LLEMMY_PLUGIN_DIR . 'includes/class-llemmy-abilities.php';
require_once LLEMMY_PLUGIN_DIR . 'includes/class-llemmy-plugin.php';

// The self-hosted build (downloaded from llemmy.com) bundles an update checker
// and declares an Update URI header; the WordPress.org build ships without them
// and updates through the plugin directory instead.
if ( file_exists( LLEMMY_PLUGIN_DIR . 'includes/class-llemmy-updater.php' ) ) {
	require_once LLEMMY_PLUGIN_DIR . 'includes/class-llemmy-updater.php';
}

/**
 * Seed default settings for the CURRENT site if none exist, and schedule a
 * rewrite flush when /llms.txt is enabled (a reactivation with the toggle
 * already on needs its rewrite rule back). Rules are never flushed on a
 * normal page load.
 *
 * @return void
 */
function llemmy_activate_site() {
	$existing = get_option( 'llemmy_settings', false );
	if ( false === $existing ) {
		// Everything that touches an external service or the public site is
		// OFF by default (WordPress.org guidelines 7, 9 and 10): the footer
		// badge, crawler tracking (whose daily job downloads published bot
		// IP lists) and IndexNow pings are explicit opt-ins in settings.
		// tag_enabled is inert until the admin connects a llemmy account:
		// without a site key nothing is ever injected or loaded.
		add_option(
			'llemmy_settings',
			array(
				'base_url'         => 'https://llemmy.com',
				'project_id'       => '',
				'managed_by'       => '',
				'tag_enabled'      => true,
				'show_badge'       => false,
				'aiready_robots'   => true,
				'aiready_llms'     => false,
				'crawler_tracking' => false,
				'indexnow_enabled' => false,
			)
		);
	}

	// AI-crawler telemetry: create/upgrade the hits table + daily cron.
	Llemmy_Crawlers::install();

	// IndexNow: mint the site key and get its key-file rewrite rule in place.
	if ( Llemmy_Settings::is_indexnow_enabled() ) {
		Llemmy_Indexnow::ensure_key();
		Llemmy_AIReady::schedule_rewrite_flush();
	}
	update_option( Llemmy_Plugin::INSTALLED_VERSION, LLEMMY_VERSION, false );

	if ( Llemmy_AIReady::llms_enabled() ) {
		Llemmy_AIReady::schedule_rewrite_flush();
	}
}

/**
 * Activation hook. On a single site (or a per-site activation inside a
 * network) this seeds the current site. On a network activation it seeds
 * every subsite, because each subsite keeps its own llemmy connection.
 *
 * @param bool $network_wide True when network-activated on multisite.
 * @return void
 */
function llemmy_activate( $network_wide = false ) {
	// First-run welcome: send the activating admin straight to the readiness
	// screen (single-site, single-plugin activation only — never on network
	// or bulk activations). Consumed once by llemmy_maybe_activation_redirect.
	if ( ! $network_wide && ! wp_doing_ajax() ) {
		set_transient( 'llemmy_activation_redirect', 1, MINUTE_IN_SECONDS );
	}
	if ( is_multisite() && $network_wide ) {
		$site_ids = get_sites(
			array(
				'fields' => 'ids',
				'number' => 500,
			)
		);
		foreach ( (array) $site_ids as $blog_id ) {
			switch_to_blog( (int) $blog_id );
			llemmy_activate_site();
			restore_current_blog();
		}
		return;
	}
	llemmy_activate_site();
}
register_activation_hook( __FILE__, 'llemmy_activate' );

/**
 * When the plugin is network-active and a NEW subsite is created, seed the
 * default settings for it so its settings screen starts from a sane state.
 *
 * @param WP_Site $new_site The site being initialized.
 * @return void
 */
function llemmy_initialize_new_site( $new_site ) {
	if ( ! is_multisite() || ! is_object( $new_site ) || empty( $new_site->blog_id ) ) {
		return;
	}
	if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}
	if ( ! is_plugin_active_for_network( LLEMMY_PLUGIN_BASENAME ) ) {
		return;
	}
	switch_to_blog( (int) $new_site->blog_id );
	llemmy_activate_site();
	restore_current_blog();
}
add_action( 'wp_initialize_site', 'llemmy_initialize_new_site', 900 );

/**
 * Deactivation hook. We intentionally keep settings on deactivate so a
 * reactivation stays connected; only the scheduled cron is removed (per
 * site, network-wide on a network deactivation). Cleanup happens in
 * uninstall.php.
 *
 * @param bool $network_wide True when network-deactivated on multisite.
 * @return void
 */
function llemmy_deactivate( $network_wide = false ) {
	if ( is_multisite() && $network_wide ) {
		$site_ids = get_sites(
			array(
				'fields' => 'ids',
				'number' => 500,
			)
		);
		foreach ( (array) $site_ids as $blog_id ) {
			switch_to_blog( (int) $blog_id );
			Llemmy_Crawlers::clear_cron();
			Llemmy_Ping::clear_cron();
			restore_current_blog();
		}
		return;
	}
	Llemmy_Crawlers::clear_cron();
	Llemmy_Ping::clear_cron();
}
register_deactivation_hook( __FILE__, 'llemmy_deactivate' );

/**
 * One-time post-activation redirect to the llemmy dashboard (the readiness
 * welcome). Skipped on bulk activations (the activate-multi param) and when
 * the user cannot manage options; the transient guarantees it fires at most
 * once, and only within a minute of activation.
 *
 * @return void
 */
function llemmy_maybe_activation_redirect() {
	if ( ! get_transient( 'llemmy_activation_redirect' ) ) {
		return;
	}
	delete_transient( 'llemmy_activation_redirect' );
	if ( ! current_user_can( 'manage_options' ) || is_network_admin() ) {
		return;
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only check of core's bulk-activation param.
	if ( isset( $_GET['activate-multi'] ) ) {
		return;
	}
	wp_safe_redirect( admin_url( 'admin.php?page=' . Llemmy_Plugin::MENU_DASHBOARD ) );
	exit;
}
add_action( 'admin_init', 'llemmy_maybe_activation_redirect' );

/**
 * Bootstrap the plugin once all plugins are loaded.
 *
 * @return void
 */
function llemmy_bootstrap() {
	Llemmy_Plugin::instance();
}
add_action( 'plugins_loaded', 'llemmy_bootstrap' );
