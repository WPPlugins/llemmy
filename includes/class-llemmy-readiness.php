<?php
/**
 * Instant, local AI-readiness score + checklist.
 *
 * Everything here is computed on this site with ZERO network calls: it reads
 * the plugin's own toggles (Llemmy_AIReady, Llemmy_Settings), WordPress state
 * (permalinks, published content dates) and nothing else. This is the first
 * thing a brand-new install sees, so it must deliver honest value before any
 * llemmy account exists.
 *
 * The one-click "Fix" actions only flip the plugin's own settings. The two
 * that involve an external service once enabled (IndexNow pings, the crawler
 * bot-IP-list download) keep their endpoint disclosure right on the row, so
 * the opt-in stays informed (WordPress.org guidelines 7/9).
 *
 * @package Llemmy
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class Llemmy_Readiness
 */
class Llemmy_Readiness {

	/**
	 * Compute the readiness checks. Pure function of local state.
	 *
	 * Each check: id, label, points (max), earned (int), status
	 * ('ok'|'warn'|'off'), detail (string), action ('toggle'|'link'|''),
	 * plus toggle/link specifics.
	 *
	 * @return array
	 */
	public static function checks() {
		$checks = array();

		// 1. Structured data (JSON-LD) — 20 pts.
		$seo_plugin = Llemmy_AIReady::seo_plugin_name();
		$schema_on  = Llemmy_AIReady::schema_enabled();
		if ( '' !== $seo_plugin ) {
			$checks[] = array(
				'id'     => 'schema',
				'label'  => __( 'Structured data (JSON-LD)', 'llemmy' ),
				'points' => 20,
				'earned' => 20,
				'status' => 'ok',
				/* translators: %s: SEO plugin name */
				'detail' => sprintf( __( 'Handled by %s. AI engines can read who you are and when content was updated.', 'llemmy' ), $seo_plugin ),
				'action' => '',
			);
		} else {
			$checks[] = array(
				'id'     => 'schema',
				'label'  => __( 'Structured data (JSON-LD)', 'llemmy' ),
				'points' => 20,
				'earned' => $schema_on ? 20 : 0,
				'status' => $schema_on ? 'ok' : 'off',
				'detail' => $schema_on
					? __( 'Organization and Article markup is on, so AI engines can read who you are and when content was updated.', 'llemmy' )
					: __( 'Without schema, AI engines have to guess who published your content and how fresh it is.', 'llemmy' ),
				'action' => $schema_on ? '' : 'toggle',
				'toggle' => 'schema',
			);
		}

		// 2. robots.txt AI-crawler access — 15 pts.
		$robots_on       = Llemmy_AIReady::robots_enabled();
		$physical_robots = Llemmy_AIReady::physical_robots_exists();
		$robots_ok       = $robots_on && ! $physical_robots;
		$robots_detail   = __( 'Your robots.txt explicitly welcomes the major AI crawlers and points them at your sitemap.', 'llemmy' );
		if ( $physical_robots ) {
			$robots_detail = __( 'A physical robots.txt file exists, so WordPress (and this rule set) cannot manage it. Review that file to make sure AI crawlers are not blocked.', 'llemmy' );
		} elseif ( ! $robots_on ) {
			$robots_detail = __( 'AI engines that cannot crawl you cannot cite you. Add explicit welcome rules for the major AI crawlers.', 'llemmy' );
		}
		$checks[] = array(
			'id'     => 'robots',
			'label'  => __( 'AI crawlers allowed in robots.txt', 'llemmy' ),
			'points' => 15,
			'earned' => $robots_ok ? 15 : 0,
			'status' => $robots_ok ? 'ok' : ( $physical_robots ? 'warn' : 'off' ),
			'detail' => $robots_detail,
			'action' => ( ! $robots_on && ! $physical_robots ) ? 'toggle' : '',
			'toggle' => 'robots',
		);

		// 3. llms.txt — 15 pts.
		$llms_on       = Llemmy_AIReady::llms_enabled();
		$physical_llms = Llemmy_AIReady::physical_llms_exists();
		$pretty        = (bool) get_option( 'permalink_structure' );
		$llms_ok       = $llms_on || $physical_llms;
		$checks[]      = array(
			'id'     => 'llms',
			'label'  => __( 'llms.txt site overview', 'llemmy' ),
			'points' => 15,
			'earned' => $llms_ok ? 15 : 0,
			'status' => $llms_ok ? 'ok' : 'off',
			'detail' => $llms_ok
				? __( 'Your site serves /llms.txt, a plain-text overview AI tools use to understand what you publish.', 'llemmy' )
				: __( 'llms.txt is a simple convention that hands AI tools a clean overview of your site: name, key pages, recent posts.', 'llemmy' ),
			'action' => ( ! $llms_ok && $pretty ) ? 'toggle' : ( $llms_ok ? '' : 'link' ),
			'toggle' => 'llms',
			'link'   => $pretty ? '' : admin_url( 'options-permalink.php' ),
			'link_label' => __( 'Fix permalinks first', 'llemmy' ),
		);

		// 4. Pretty permalinks — 10 pts.
		$checks[] = array(
			'id'     => 'permalinks',
			'label'  => __( 'Readable URLs (pretty permalinks)', 'llemmy' ),
			'points' => 10,
			'earned' => $pretty ? 10 : 0,
			'status' => $pretty ? 'ok' : 'off',
			'detail' => $pretty
				? __( 'Your URLs are human-readable, which AI answers quote and link far more often than plain ?p= links.', 'llemmy' )
				: __( 'Plain ?p= permalinks are rarely quoted by AI answers, and llms.txt and IndexNow both need a pretty permalink structure.', 'llemmy' ),
			'action' => $pretty ? '' : 'link',
			'link'   => admin_url( 'options-permalink.php' ),
			'link_label' => __( 'Open permalink settings', 'llemmy' ),
		);

		// 5. Content freshness — up to 20 pts, scaled by the non-stale share.
		list( $total, $stale ) = Llemmy_Content_Studio::freshness_totals();
		if ( $total < 1 ) {
			$checks[] = array(
				'id'     => 'freshness',
				'label'  => __( 'Content freshness', 'llemmy' ),
				'points' => 20,
				'earned' => 10,
				'status' => 'warn',
				'detail' => __( 'No published posts or pages yet. AI engines cite sites that publish; your first citable content is the biggest single win available.', 'llemmy' ),
				'action' => 'link',
				'link'   => admin_url( 'post-new.php' ),
				'link_label' => __( 'Write something', 'llemmy' ),
			);
		} else {
			$fresh_share = 1 - ( $stale / max( 1, $total ) );
			$earned      = (int) round( 20 * $fresh_share );
			$ok          = $fresh_share >= 0.75;
			$checks[]    = array(
				'id'     => 'freshness',
				'label'  => __( 'Content freshness', 'llemmy' ),
				'points' => 20,
				'earned' => $earned,
				'status' => $ok ? 'ok' : 'warn',
				'detail' => sprintf(
					/* translators: 1: stale count, 2: total published count */
					__( '%1$s of %2$s published items have not been touched in over a year. Studies of AI citations skew toward recently updated content.', 'llemmy' ),
					number_format_i18n( $stale ),
					number_format_i18n( $total )
				),
				'action' => $ok ? '' : 'link',
				'link'   => admin_url( 'admin.php?page=' . Llemmy_Plugin::MENU_CONTENT_STUDIO ),
				'link_label' => __( 'See the refresh list', 'llemmy' ),
			);
		}

		// 6. AI crawler visibility — 10 pts. Opt-in; disclosure stays on the row.
		$crawlers_on = Llemmy_Settings::is_crawler_tracking_enabled();
		$checks[]    = array(
			'id'         => 'crawlers',
			'label'      => __( 'AI crawler visibility', 'llemmy' ),
			'points'     => 10,
			'earned'     => $crawlers_on ? 10 : 0,
			'status'     => $crawlers_on ? 'ok' : 'off',
			'detail'     => $crawlers_on
				? __( 'Counting visits from GPTBot, ClaudeBot, PerplexityBot and other AI bots. Bots only, stored on your server.', 'llemmy' )
				: __( 'See which AI bots already read your site (bots only, stored locally, no visitor data).', 'llemmy' ),
			'action'     => $crawlers_on ? '' : 'toggle',
			'toggle'     => 'crawlers',
			'disclosure' => $crawlers_on ? '' : __( 'Enabling also downloads the published bot IP lists from openai.com daily so hits can be verified.', 'llemmy' ),
		);

		// 7. IndexNow — 10 pts. Opt-in; disclosure stays on the row.
		$indexnow_on = Llemmy_Settings::is_indexnow_enabled();
		$checks[]    = array(
			'id'         => 'indexnow',
			'label'      => __( 'Instant indexing (IndexNow)', 'llemmy' ),
			'points'     => 10,
			'earned'     => $indexnow_on ? 10 : 0,
			'status'     => $indexnow_on ? 'ok' : 'off',
			'detail'     => $indexnow_on
				? __( 'Publishing or updating a post notifies the participating search engines immediately, so new content becomes citable sooner.', 'llemmy' )
				: __( 'Tell search engines the moment you publish. Faster indexing can mean your content becomes citable by AI answers sooner.', 'llemmy' ),
			'action'     => $indexnow_on ? '' : 'toggle',
			'toggle'     => 'indexnow',
			'disclosure' => $indexnow_on ? '' : __( 'Enabling sends the changed post URL, your site host and a plugin-generated key to api.indexnow.org on publish.', 'llemmy' ),
		);

		return $checks;
	}

	/**
	 * Total score out of 100 for a checks array.
	 *
	 * @param array $checks Output of self::checks().
	 * @return int
	 */
	public static function score( array $checks ) {
		$earned = 0;
		foreach ( $checks as $check ) {
			$earned += (int) $check['earned'];
		}
		return max( 0, min( 100, $earned ) );
	}

	/**
	 * Human grade label for a score.
	 *
	 * @param int $score 0-100.
	 * @return string
	 */
	public static function grade( $score ) {
		if ( $score >= 85 ) {
			return __( 'Excellent', 'llemmy' );
		}
		if ( $score >= 65 ) {
			return __( 'Good', 'llemmy' );
		}
		if ( $score >= 40 ) {
			return __( 'Needs work', 'llemmy' );
		}
		return __( 'At risk', 'llemmy' );
	}

	/**
	 * Plain-text summary for the copy-to-clipboard action.
	 *
	 * @param array $checks Output of self::checks().
	 * @param int   $score  Total score.
	 * @return string
	 */
	public static function text_summary( array $checks, $score ) {
		$host  = wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		$lines = array(
			sprintf(
				/* translators: 1: site host, 2: score, 3: grade */
				__( 'AI readiness for %1$s: %2$d/100 (%3$s)', 'llemmy' ),
				is_string( $host ) ? $host : '',
				$score,
				self::grade( $score )
			),
		);
		foreach ( $checks as $check ) {
			$mark    = ( 'ok' === $check['status'] ) ? '+' : ( ( 'warn' === $check['status'] ) ? '~' : '-' );
			$lines[] = sprintf( '%s %s (%d/%d)', $mark, $check['label'], (int) $check['earned'], (int) $check['points'] );
		}
		$lines[] = __( 'Measured locally by the llemmy WordPress plugin.', 'llemmy' );
		return implode( "\n", $lines );
	}

	/**
	 * Render the score ring + checklist. Used on the Dashboard (both the
	 * pre-connect welcome and, compact, after connect) and re-rendered via
	 * AJAX after a quick fix is applied.
	 *
	 * @return void
	 */
	public static function render_panel() {
		$checks = self::checks();
		$score  = self::score( $checks );
		$grade  = self::grade( $score );

		// SVG ring geometry: r=52 → circumference ~326.7.
		$circ = 2 * M_PI * 52;
		$dash = $circ * $score / 100;
		?>
		<div class="llemmy-readiness is-<?php echo esc_attr( $score >= 65 ? 'good' : ( $score >= 40 ? 'mid' : 'low' ) ); ?>" id="llemmy-readiness" data-score="<?php echo esc_attr( (string) $score ); ?>">
			<div class="llemmy-readiness-hero">
				<div class="llemmy-score-ring" role="img" aria-label="<?php echo esc_attr( sprintf( /* translators: %d: score */ __( 'AI readiness score: %d out of 100', 'llemmy' ), $score ) ); ?>">
					<svg viewBox="0 0 120 120" width="150" height="150" aria-hidden="true">
						<circle class="llemmy-ring-track" cx="60" cy="60" r="52" />
						<circle
							class="llemmy-ring-fill"
							cx="60" cy="60" r="52"
							stroke-dasharray="<?php echo esc_attr( sprintf( '%.1f %.1f', $dash, $circ ) ); ?>"
						/>
					</svg>
					<div class="llemmy-score-num">
						<span class="llemmy-score-value"><?php echo esc_html( (string) $score ); ?></span>
						<span class="llemmy-score-max">/100</span>
					</div>
				</div>
				<div class="llemmy-readiness-headline">
					<span class="llemmy-grade-pill is-<?php echo esc_attr( $score >= 65 ? 'good' : ( $score >= 40 ? 'mid' : 'low' ) ); ?>">
						<?php echo esc_html( $grade ); ?>
					</span>
					<h2><?php echo esc_html__( 'How ready is this site for AI search?', 'llemmy' ); ?></h2>
					<p>
						<?php echo esc_html__( 'Measured on your server just now, from real site signals. Every fix below is one click, and the score updates as you go.', 'llemmy' ); ?>
					</p>
					<p>
						<button type="button" class="button" id="llemmy-copy-readiness" data-summary="<?php echo esc_attr( self::text_summary( $checks, $score ) ); ?>">
							<?php echo esc_html__( 'Copy summary', 'llemmy' ); ?>
						</button>
						<span class="llemmy-inline-status" id="llemmy-readiness-status" aria-live="polite"></span>
					</p>
				</div>
			</div>

			<?php
			// Quick wins: what the one-click fixes on this screen are worth.
			$quick_count  = 0;
			$quick_points = 0;
			foreach ( $checks as $check ) {
				if ( 'toggle' === $check['action'] ) {
					++$quick_count;
					$quick_points += max( 0, (int) $check['points'] - (int) $check['earned'] );
				}
			}
			?>
			<?php if ( $quick_count > 0 && $quick_points > 0 ) : ?>
				<div class="llemmy-quickwins">
					<span class="llemmy-quickwins-badge">+<?php echo esc_html( (string) $quick_points ); ?></span>
					<span>
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: number of fixes, 2: current score, 3: score after the fixes */
								_n(
									'%1$d one-click fix below takes this site from %2$d to %3$d.',
									'%1$d one-click fixes below take this site from %2$d to %3$d.',
									$quick_count,
									'llemmy'
								),
								$quick_count,
								$score,
								min( 100, $score + $quick_points )
							)
						);
						?>
					</span>
				</div>
			<?php elseif ( $score >= 90 ) : ?>
				<div class="llemmy-quickwins is-done">
					<span class="llemmy-quickwins-badge">&#10003;</span>
					<span><?php echo esc_html__( 'The on-site basics are in place. Next: see what AI says about you.', 'llemmy' ); ?></span>
				</div>
			<?php endif; ?>

			<ul class="llemmy-checks">
				<?php foreach ( $checks as $check ) : ?>
					<li class="llemmy-check is-<?php echo esc_attr( $check['status'] ); ?>">
						<span class="llemmy-check-dot" aria-hidden="true"></span>
						<div class="llemmy-check-body">
							<span class="llemmy-check-label">
								<?php echo esc_html( $check['label'] ); ?>
								<span class="llemmy-check-points"><?php echo esc_html( sprintf( '%d/%d', (int) $check['earned'], (int) $check['points'] ) ); ?></span>
							</span>
							<span class="llemmy-check-detail"><?php echo esc_html( $check['detail'] ); ?></span>
							<?php if ( ! empty( $check['disclosure'] ) ) : ?>
								<span class="llemmy-check-disclosure"><?php echo esc_html( $check['disclosure'] ); ?></span>
							<?php endif; ?>
						</div>
						<?php if ( 'toggle' === $check['action'] ) : ?>
							<button type="button" class="button button-primary llemmy-check-fix" data-toggle="<?php echo esc_attr( $check['toggle'] ); ?>">
								<?php echo esc_html__( 'Turn on', 'llemmy' ); ?>
							</button>
						<?php elseif ( 'link' === $check['action'] && ! empty( $check['link'] ) ) : ?>
							<a class="button llemmy-check-fix" href="<?php echo esc_url( $check['link'] ); ?>">
								<?php echo esc_html( ! empty( $check['link_label'] ) ? $check['link_label'] : __( 'Review', 'llemmy' ) ); ?>
							</a>
						<?php endif; ?>
					</li>
				<?php endforeach; ?>
			</ul>
		</div>
		<?php
	}

	/**
	 * Render the pre-connect welcome screen: readiness panel + what connecting
	 * adds + an honest, clearly-labeled example of the connected dashboard.
	 *
	 * @return void
	 */
	public static function render_welcome() {
		$connect_url  = Llemmy_Settings::connect_url();
		$settings_url = admin_url( 'admin.php?page=' . Llemmy_Plugin::MENU_SETTINGS );
		?>
		<p class="llemmy-subtitle">
			<?php echo esc_html__( 'AI assistants are already answering questions about your topics. Step one takes ten seconds and happens entirely on this site: see how ready you are, and fix the gaps.', 'llemmy' ); ?>
		</p>

		<div class="llemmy-card">
			<?php self::render_panel(); ?>
		</div>

		<div class="llemmy-card llemmy-connect-band">
			<div class="llemmy-connect-copy">
				<h2><?php echo esc_html__( 'Then: see what AI actually says about you', 'llemmy' ); ?></h2>
				<p>
					<?php echo esc_html__( 'Connect a free llemmy account and this dashboard fills with how ChatGPT, Claude, Perplexity and Google AI answer questions about your brand: visibility, sentiment, which of your pages get cited, and the AI sessions landing on this site.', 'llemmy' ); ?>
				</p>
				<ol class="llemmy-steps">
					<li><?php echo esc_html__( 'Click connect and approve (free account, about two minutes, no key to paste)', 'llemmy' ); ?></li>
					<li><?php echo esc_html__( 'llemmy starts asking AI engines about your brand on a schedule', 'llemmy' ); ?></li>
					<li><?php echo esc_html__( 'Your first visibility numbers appear right here, with honest sample sizes', 'llemmy' ); ?></li>
				</ol>
				<p>
					<a class="button button-primary button-hero" href="<?php echo esc_url( $connect_url ); ?>">
						<?php echo esc_html__( 'Connect free', 'llemmy' ); ?>
					</a>
					<a class="button" href="<?php echo esc_url( $settings_url ); ?>">
						<?php echo esc_html__( 'Use an API key instead', 'llemmy' ); ?>
					</a>
				</p>
			</div>
			<div class="llemmy-preview" aria-hidden="true">
				<div class="llemmy-preview-tag"><?php echo esc_html__( 'Example data', 'llemmy' ); ?></div>
				<div class="llemmy-preview-metrics">
					<div class="llemmy-preview-metric">
						<span><?php echo esc_html__( 'Visibility', 'llemmy' ); ?></span>
						<strong>38%</strong>
						<em>n=214 · 95% CI ±6%</em>
					</div>
					<div class="llemmy-preview-metric">
						<span><?php echo esc_html__( 'Share of voice', 'llemmy' ); ?></span>
						<strong>22%</strong>
						<em>n=214 · 95% CI ±5%</em>
					</div>
					<div class="llemmy-preview-metric">
						<span><?php echo esc_html__( 'AI sessions (28d)', 'llemmy' ); ?></span>
						<strong>167</strong>
						<em><?php echo esc_html__( 'by engine', 'llemmy' ); ?></em>
					</div>
				</div>
				<div class="llemmy-preview-bars">
					<div class="llemmy-preview-bar"><span style="width:72%"></span><label>ChatGPT</label></div>
					<div class="llemmy-preview-bar"><span style="width:48%"></span><label>Perplexity</label></div>
					<div class="llemmy-preview-bar"><span style="width:31%"></span><label>Claude</label></div>
					<div class="llemmy-preview-bar"><span style="width:22%"></span><label>Gemini</label></div>
				</div>
				<p class="llemmy-preview-note"><?php echo esc_html__( 'Yours appears here after you connect. Real numbers always carry their sample size and confidence interval.', 'llemmy' ); ?></p>
			</div>
		</div>
		<?php
	}

	/*
	 * ------------------------------------------------------------------
	 *  Review nudge (5-star ask) — own screens only, dismissible forever.
	 * ------------------------------------------------------------------
	 */

	/**
	 * Option: timestamp of the first successful connect.
	 *
	 * @var string
	 */
	const CONNECTED_AT_OPTION = 'llemmy_first_connected_at';

	/**
	 * Option flag: review ask dismissed (never shown again).
	 *
	 * @var string
	 */
	const REVIEW_DISMISSED_OPTION = 'llemmy_review_dismissed';

	/**
	 * Days of connected use before the review ask may appear.
	 *
	 * @var int
	 */
	const REVIEW_AFTER_DAYS = 7;

	/**
	 * Record the first-connect moment (idempotent). Called from both connect
	 * paths so the review ask can wait for real usage.
	 *
	 * @return void
	 */
	public static function mark_connected() {
		if ( ! get_option( self::CONNECTED_AT_OPTION ) ) {
			update_option( self::CONNECTED_AT_OPTION, time(), false );
		}
	}

	/**
	 * Should the review ask render? Connected for 7+ days, not dismissed.
	 *
	 * @return bool
	 */
	public static function should_ask_review() {
		if ( get_option( self::REVIEW_DISMISSED_OPTION ) ) {
			return false;
		}
		$since = (int) get_option( self::CONNECTED_AT_OPTION, 0 );
		return $since > 0 && ( time() - $since ) >= self::REVIEW_AFTER_DAYS * DAY_IN_SECONDS;
	}

	/**
	 * Render the dismissible review ask (llemmy screens only; caller gates).
	 *
	 * @return void
	 */
	public static function render_review_ask() {
		if ( ! self::should_ask_review() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		?>
		<div class="llemmy-card llemmy-review-ask" id="llemmy-review-ask">
			<p>
				<span class="llemmy-review-stars" aria-hidden="true">★★★★★</span>
				<?php echo esc_html__( 'Is llemmy helping you see how AI talks about your brand? A quick review helps other WordPress users find it.', 'llemmy' ); ?>
			</p>
			<p>
				<a class="button button-primary" href="https://wordpress.org/support/plugin/llemmy/reviews/#new-post" target="_blank" rel="noopener">
					<?php echo esc_html__( 'Leave a review', 'llemmy' ); ?>
				</a>
				<button type="button" class="button-link" id="llemmy-review-dismiss">
					<?php echo esc_html__( 'No thanks', 'llemmy' ); ?>
				</button>
			</p>
		</div>
		<?php
	}
}
