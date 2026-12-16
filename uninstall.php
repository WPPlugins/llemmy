<?php
/**
 * Uninstall routine for the llemmy plugin.
 *
 * Runs only when the user deletes the plugin from the WordPress admin.
 * Removes every option the plugin stored.
 *
 * @package Llemmy
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Every option key the plugin may have written.
 *
 * Keep this list in sync with the option keys used across the plugin.
 */
$llemmy_options = array(
	'llemmy_settings',
	'llemmy_api_key',            // encrypted or raw key store (non-autoloaded).
	'_llemmy_key_plain',         // flag: key stored in plaintext (no openssl).
	'llemmy_site_key',           // public site token from POST /api/v2/sites.
	'llemmy_site_domain',        // domain registered with the site key.
	'llemmy_project_name',       // display name of the connected project.
	'llemmy_tag_detected_external', // bool: an external tag was found on the home page.
	'llemmy_tag_last_check',     // timestamp of the last external-tag scan.
	'llemmy_onboarding_dismissed', // flag: the first-run connect notice was dismissed.
	'llemmy_aiready_flush',      // flag: flush rewrite rules on the next load (llms.txt toggle).
	'llemmy_installed_version',  // version the install/upgrade steps last ran for.
	'llemmy_crawlers_db_version', // crawler-hits table schema marker.
	'llemmy_crawler_ip_ranges',  // cached published bot IP ranges.
	'llemmy_crawler_sync_status', // last cloud-sync attempt.
	'llemmy_crawler_sync_backoff', // 403 backoff timestamp for cloud sync.
	'llemmy_indexnow_key',       // IndexNow site key.
	'llemmy_indexnow_log',       // last-10 IndexNow pings.
	'llemmy_first_connected_at', // timestamp of the first successful connect (review-ask timer).
	'llemmy_install_id',         // random id for the opt-in anonymous install count.
	'llemmy_review_dismissed',   // flag: the review ask was dismissed forever.
);

/**
 * Per-site cleanup beyond options: the crawler-hits table and the daily cron.
 * Runs against the CURRENT (possibly switched) site.
 *
 * @return void
 */
function llemmy_uninstall_site_extras() {
	global $wpdb;

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- dropping the plugin's own table on uninstall; table name is prefix + constant.
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}llemmy_crawler_hits" );

	wp_clear_scheduled_hook( 'llemmy_crawlers_daily' );
	wp_clear_scheduled_hook( 'llemmy_install_ping_weekly' );
}

foreach ( $llemmy_options as $llemmy_option ) {
	delete_option( $llemmy_option );
}
llemmy_uninstall_site_extras();

/**
 * Transients the plugin caches. The entitlements map (plan + feature flags)
 * is cached for ~6h; the generated llms.txt body for ~12h; the network
 * overview's per-site headline metric for ~6h. Remove all three.
 */
delete_transient( 'llemmy_entitlements' );
delete_transient( 'llemmy_llms_txt' );
delete_transient( 'llemmy_network_metric' );

/**
 * Post meta keys the plugin wrote to link a draft to a llemmy campaign/prompt.
 * Keep in sync with Llemmy_Content::META_*.
 */
$llemmy_meta_keys = array(
	'_llemmy_campaign_id',
	'_llemmy_prompt_id',
	'_llemmy_published_annotated',
);

foreach ( $llemmy_meta_keys as $llemmy_meta_key ) {
	delete_post_meta_by_key( $llemmy_meta_key );
}

// Multisite: also clean up per-site options if the plugin ran network-wide.
if ( is_multisite() ) {
	$llemmy_sites = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( (array) $llemmy_sites as $llemmy_blog_id ) {
		switch_to_blog( (int) $llemmy_blog_id );
		foreach ( $llemmy_options as $llemmy_option ) {
			delete_option( $llemmy_option );
		}
		delete_transient( 'llemmy_entitlements' );
		delete_transient( 'llemmy_llms_txt' );
		delete_transient( 'llemmy_network_metric' );
		foreach ( $llemmy_meta_keys as $llemmy_meta_key ) {
			delete_post_meta_by_key( $llemmy_meta_key );
		}
		llemmy_uninstall_site_extras();
		restore_current_blog();
	}
}
