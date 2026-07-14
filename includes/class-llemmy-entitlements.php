<?php
/**
 * Entitlements cache + accessors for the llemmy plugin.
 *
 * The llemmy API exposes GET /api/v2/plugin/entitlements (works with any valid
 * key). It returns the plan and a feature map:
 *
 *   {
 *     plan: string,
 *     paid: bool,
 *     features: {
 *       analytics: true,
 *       generation: bool,           // brief + draft generation
 *       campaigns: bool,            // campaign create / effectiveness tracking
 *       crawler_analytics: bool,    // deep AI-crawler analytics (Enterprise)
 *       badge_required: bool,       // legacy flag; no current server sends true
 *       remove_badge_allowed: bool  // legacy flag; badge is optional on every plan
 *     }
 *   }
 *
 * We cache the map in a short-lived transient so front-end page loads never hit
 * the API, and so admin screens do not make an extra round trip per view.
 *
 * Safe defaults (uncached, disconnected, or an API error) treat the site as the
 * FREE tier: every paid feature is locked. This keeps the plugin graceful and
 * never lets a fetch failure unlock paid functionality. The front-end badge is
 * governed solely by the local opt-in setting (off by default) and is never
 * affected by entitlement state.
 *
 * The API key is NEVER exposed here; entitlements are fetched server-side by
 * Llemmy_Api and only the resulting booleans reach the browser.
 *
 * @package Llemmy
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class Llemmy_Entitlements
 */
class Llemmy_Entitlements {

	/**
	 * Transient key for the cached entitlement map.
	 *
	 * @var string
	 */
	const TRANSIENT = 'llemmy_entitlements';

	/**
	 * Cache lifetime, roughly six hours.
	 *
	 * @var int
	 */
	const TTL = 21600; // 6 * HOUR_IN_SECONDS.

	/**
	 * The safe default map: FREE tier, paid features locked. (The badge is a
	 * separate local opt-in setting; entitlements never turn it on.)
	 *
	 * @return array
	 */
	private static function defaults() {
		return array(
			'plan'     => 'free',
			'paid'     => false,
			'features' => array(
				'analytics'            => true,
				'generation'           => false,
				'campaigns'            => false,
				// Free content-brief allowance remaining (the "taste"): 0..N on
				// free, -1 = unlimited on paid. Surfaced so the UI can show it.
				'free_briefs'          => 0,
				// Crawler analytics DEPTH (history, trend, cloud sync) is an
				// Enterprise feature; the local 7-day teaser is always free.
				'crawler_analytics'    => false,
				// The badge is optional on every plan; the fallback must
				// never force it on against the site's stored setting.
				'badge_required'       => false,
				'remove_badge_allowed' => true,
			),
		);
	}

	/**
	 * Normalize a raw entitlements payload into our canonical shape.
	 *
	 * Anything missing or malformed falls back to the FREE defaults, so a
	 * partial response can never silently unlock a paid feature.
	 *
	 * @param mixed $raw Raw data from the API (the envelope's `data`).
	 * @return array
	 */
	private static function normalize( $raw ) {
		$out = self::defaults();
		if ( ! is_array( $raw ) ) {
			return $out;
		}

		if ( isset( $raw['plan'] ) && is_string( $raw['plan'] ) && '' !== $raw['plan'] ) {
			$out['plan'] = sanitize_text_field( $raw['plan'] );
		}
		$out['paid'] = ! empty( $raw['paid'] );

		$features = ( isset( $raw['features'] ) && is_array( $raw['features'] ) ) ? $raw['features'] : array();

		// Analytics is always available; keep it true regardless of payload.
		$out['features']['analytics']         = true;
		$out['features']['generation']        = ! empty( $features['generation'] );
		$out['features']['campaigns']         = ! empty( $features['campaigns'] );
		$out['features']['crawler_analytics'] = ! empty( $features['crawler_analytics'] );
		$out['features']['free_briefs']       = isset( $features['free_briefs'] ) ? (int) $features['free_briefs'] : 0;
		// The badge is optional on every plan; only an explicit true from the
		// server marks it required (no current server sends that).
		$out['features']['badge_required']       = ! empty( $features['badge_required'] );
		$out['features']['remove_badge_allowed'] = ! ( isset( $features['remove_badge_allowed'] ) && false === (bool) $features['remove_badge_allowed'] );

		return $out;
	}

	/**
	 * Get the cached entitlement map, fetching + caching it when missing.
	 *
	 * Never calls the API on the front end: when there is no cached value and
	 * we are not in wp-admin (or WP-CLI), it returns the safe FREE defaults
	 * without a network call. Admin screens are what warm the cache.
	 *
	 * @param bool $force When true, bypass the cache and refetch (admin only).
	 * @return array
	 */
	public static function get( $force = false ) {
		if ( ! $force ) {
			$cached = get_transient( self::TRANSIENT );
			if ( is_array( $cached ) ) {
				return self::normalize( $cached );
			}
		}

		// Only ever hit the network from an admin request or WP-CLI. Front-end
		// page loads must rely on the cache (or the safe defaults).
		$can_fetch = is_admin() || ( defined( 'WP_CLI' ) && WP_CLI );
		if ( ! $can_fetch ) {
			return self::defaults();
		}

		return self::refresh();
	}

	/**
	 * Fetch entitlements from the API and cache them.
	 *
	 * On any error (disconnected, network failure, non-2xx) we cache the FREE
	 * defaults for a short window so we do not hammer the API, and so the UI
	 * stays in the safe locked state.
	 *
	 * @return array The normalized map that was cached.
	 */
	public static function refresh() {
		if ( ! Llemmy_Settings::has_api_key() ) {
			$map = self::defaults();
			set_transient( self::TRANSIENT, $map, self::TTL );
			return $map;
		}

		$api                  = new Llemmy_Api();
		list( $data, $error ) = $api->entitlements();

		if ( '' !== $error || ! is_array( $data ) ) {
			// Cache defaults briefly so a transient outage does not unlock paid
			// features, and we retry on the next admin view after the TTL.
			$map = self::defaults();
			set_transient( self::TRANSIENT, $map, self::TTL );
			return $map;
		}

		$map = self::normalize( $data );
		set_transient( self::TRANSIENT, $map, self::TTL );
		return $map;
	}

	/**
	 * Clear the cached entitlement map (e.g. on disconnect / save).
	 *
	 * @return void
	 */
	public static function clear() {
		delete_transient( self::TRANSIENT );
	}

	/*
	 * ------------------------------------------------------------------
	 *  Boolean accessors. All read the cache via get().
	 * ------------------------------------------------------------------
	 */

	/**
	 * The current plan slug (e.g. "free", "professional").
	 *
	 * @return string
	 */
	public static function plan() {
		$map = self::get();
		return isset( $map['plan'] ) ? (string) $map['plan'] : 'free';
	}

	/**
	 * Is the connected account on a paid plan?
	 *
	 * @return bool
	 */
	public static function is_paid() {
		$map = self::get();
		return ! empty( $map['paid'] );
	}

	/**
	 * May the account generate briefs + drafts?
	 *
	 * @return bool
	 */
	public static function can_generate() {
		$map = self::get();
		return ! empty( $map['features']['generation'] );
	}

	/**
	 * May the account use Campaigns effectiveness tracking?
	 *
	 * @return bool
	 */
	public static function can_campaigns() {
		$map = self::get();
		return ! empty( $map['features']['campaigns'] );
	}

	/**
	 * May the account use the deep AI-crawler analytics (90-day history,
	 * trend, cloud rollup)? The 7-day local teaser needs no entitlement.
	 *
	 * @return bool
	 */
	public static function can_crawler_analytics() {
		$map = self::get();
		return ! empty( $map['features']['crawler_analytics'] );
	}

	/**
	 * Is the "Powered by llemmy" badge forced on (free plan)?
	 *
	 * @return bool
	 */
	public static function badge_required() {
		$map = self::get();
		return ! empty( $map['features']['badge_required'] );
	}

	/**
	 * May the account remove the badge (paid plan)?
	 *
	 * @return bool
	 */
	public static function remove_badge_allowed() {
		$map = self::get();
		return ! empty( $map['features']['remove_badge_allowed'] );
	}
}
