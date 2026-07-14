<?php
/**
 * "AI visibility by llemmy" front-end footer badge — strictly OPT-IN.
 *
 * WordPress.org guideline 10 compliance: this attribution NEVER renders on
 * the public site unless the site administrator explicitly opts in by
 * checking the badge box on the plugin's settings screen. The setting
 * defaults to OFF on every plan (including free), no plan or entitlement
 * state can force it on, and it can be turned off again at any time.
 *
 * The decision reads only the local show_badge option, so it is stable on
 * the front end regardless of entitlement-cache state and never calls the
 * llemmy API.
 *
 * When (and only when) enabled, the badge is a single small, muted line
 * hooked into wp_footer. It links to the configured base url with campaign
 * UTM parameters so referrals are attributable. The href is escaped and
 * carries rel="noopener".
 *
 * @package Llemmy
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class Llemmy_Badge
 */
class Llemmy_Badge {

	/**
	 * Register front-end hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'wp_footer', array( $this, 'maybe_render' ), 100 );
	}

	/**
	 * Decide whether the badge should show on the front end.
	 *
	 * Solely the local show_badge setting, which defaults to OFF: the badge
	 * appears only after an explicit admin opt-in, and entitlement-cache
	 * state must never force it on against the site's choice.
	 *
	 * @return bool
	 */
	public static function should_show() {
		return Llemmy_Settings::show_badge();
	}

	/**
	 * The badge target URL with campaign UTM parameters.
	 *
	 * @return string Raw (unescaped) URL; callers must escape on output.
	 */
	public static function badge_url() {
		$base = Llemmy_Settings::get_base_url();
		return add_query_arg(
			array(
				'utm_source'   => 'wp-plugin',
				'utm_medium'   => 'badge',
				'utm_campaign' => 'powered_by',
			),
			$base . '/'
		);
	}

	/**
	 * Front-end: print the badge in the footer when appropriate.
	 *
	 * @return void
	 */
	public function maybe_render() {
		if ( ! self::should_show() ) {
			return;
		}

		$url = self::badge_url();
		printf(
			'<div class="llemmy-powered-by" style="text-align:center;font-size:12px;line-height:1.6;padding:8px 0;opacity:0.7;">%s</div>',
			sprintf(
				'<a href="%s" target="_blank" rel="noopener" style="color:inherit;text-decoration:none;">%s</a>',
				esc_url( $url ),
				esc_html__( 'AI visibility by llemmy', 'llemmy' )
			)
		);
	}
}
