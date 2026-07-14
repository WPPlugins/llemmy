<?php
/**
 * The wp-admin llemmy dashboard page.
 *
 * Renders a server-side shell (cards) that admin.js fills via AJAX. All llemmy
 * data is fetched by PHP proxies (see Llemmy_Ajax); the secret API key never
 * reaches the browser. The window selector and metric cards are populated
 * client-side, but the values themselves come from the PHP proxy.
 *
 * @package Llemmy
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class Llemmy_Admin
 */
class Llemmy_Admin {

	/**
	 * Render the dashboard page shell.
	 *
	 * @return void
	 */
	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'llemmy' ) );
		}

		$connected    = Llemmy_Settings::has_api_key() && '' !== Llemmy_Settings::get_project_id();
		$base_url     = Llemmy_Settings::get_base_url();
		$app_url      = $base_url . '/app';
		$settings_url = admin_url( 'admin.php?page=llemmy-settings' );
		?>
		<div class="wrap llemmy-wrap">
			<h1 class="llemmy-page-title">
				<span class="llemmy-mark">llemmy</span>
				<?php echo esc_html__( 'GEO dashboard', 'llemmy' ); ?>
			</h1>

			<?php if ( ! $connected ) : ?>
				<?php
				// First-run welcome: instant local readiness score + one-click
				// fixes + the connect band. Real value before any account.
				Llemmy_Readiness::render_welcome();
				return;
				?>
			<?php endif; ?>

			<?php Llemmy_Readiness::render_review_ask(); ?>

			<p class="llemmy-toolbar">
				<a class="button" href="<?php echo esc_url( $app_url ); ?>" target="_blank" rel="noopener">
					<?php echo esc_html__( 'Open full project in llemmy', 'llemmy' ); ?>
				</a>
				<button type="button" class="button" id="llemmy-refresh-dashboard">
					<?php echo esc_html__( 'Refresh', 'llemmy' ); ?>
				</button>
				<span class="llemmy-inline-status" id="llemmy-dashboard-status" aria-live="polite"></span>
			</p>

			<!-- Connection / tag health -->
			<div class="llemmy-card">
				<h2><?php echo esc_html__( 'Connection and tag health', 'llemmy' ); ?></h2>
				<div id="llemmy-health" class="llemmy-health">
					<span class="llemmy-loading"><?php echo esc_html__( 'Loading...', 'llemmy' ); ?></span>
				</div>
				<p>
					<button type="button" class="button" id="llemmy-recheck-tag">
						<?php echo esc_html__( 'Re-check tag on site', 'llemmy' ); ?>
					</button>
				</p>
			</div>

			<!-- Band A: hero KPI strip. AI readiness is local and always
			     populated (computed just below); the other five tiles are
			     filled by admin.js from the ajax payload, each honoring the
			     same n/CI integrity rules as the rest of this page. -->
			<?php $readiness_score = Llemmy_Readiness::score( Llemmy_Readiness::checks() ); ?>
			<div class="llemmy-card llemmy-hero-card">
				<h2><?php echo esc_html__( 'At a glance', 'llemmy' ); ?></h2>
				<div id="llemmy-hero" class="llemmy-hero" data-readiness="<?php echo esc_attr( (string) $readiness_score ); ?>">
					<span class="llemmy-loading"><?php echo esc_html__( 'Loading...', 'llemmy' ); ?></span>
				</div>
			</div>

			<!-- Band B: AI traffic (area-chart trend + engine donut + confirmed/suspected/other). -->
			<div class="llemmy-card">
				<h2>
					<?php echo esc_html__( 'AI traffic', 'llemmy' ); ?>
					<span class="llemmy-window-control">
						<label for="llemmy-window" class="screen-reader-text"><?php echo esc_html__( 'Window', 'llemmy' ); ?></label>
						<select id="llemmy-window">
							<option value="7"><?php echo esc_html__( 'Last 7 days', 'llemmy' ); ?></option>
							<option value="14"><?php echo esc_html__( 'Last 14 days', 'llemmy' ); ?></option>
							<option value="28" selected><?php echo esc_html__( 'Last 28 days', 'llemmy' ); ?></option>
							<option value="90"><?php echo esc_html__( 'Last 90 days', 'llemmy' ); ?></option>
						</select>
					</span>
				</h2>
				<div id="llemmy-traffic" class="llemmy-traffic">
					<span class="llemmy-loading"><?php echo esc_html__( 'Loading...', 'llemmy' ); ?></span>
				</div>
			</div>

			<!-- Band B2: visibility over time. You vs competitors, daily refresh
			     (never "real time"). Own ajax round trip (llemmy_metric_series)
			     so it loads independently of the Band B traffic window. -->
			<div class="llemmy-card">
				<h2><?php echo esc_html__( 'Visibility over time', 'llemmy' ); ?></h2>
				<div id="llemmy-visibility-trend" class="llemmy-visibility-trend">
					<span class="llemmy-loading"><?php echo esc_html__( 'Loading...', 'llemmy' ); ?></span>
				</div>
			</div>

			<!-- Band C: AI crawlers. LOCAL data (no ajax round trip): computed
			     right here in PHP from Llemmy_Crawlers::summary(), and handed
			     to admin.js as an inline JSON <script> so the same chart
			     primitives (never innerHTML) draw it. -->
			<div class="llemmy-card">
				<h2>
					<?php echo esc_html__( 'AI crawlers', 'llemmy' ); ?>
					<a class="llemmy-see-all" href="<?php echo esc_url( admin_url( 'admin.php?page=' . Llemmy_Plugin::MENU_CRAWLERS ) ); ?>">
						<?php echo esc_html__( 'See all', 'llemmy' ); ?> &rarr;
					</a>
				</h2>
				<?php if ( ! Llemmy_Settings::is_crawler_tracking_enabled() ) : ?>
					<p class="llemmy-empty-line">
						<?php echo esc_html__( 'Crawler tracking is off. Turn it on in settings to see which AI bots read this site.', 'llemmy' ); ?>
					</p>
					<p>
						<a class="button" href="<?php echo esc_url( $settings_url ); ?>">
							<?php echo esc_html__( 'Go to settings', 'llemmy' ); ?>
						</a>
					</p>
				<?php else : ?>
					<?php
					$crawl_days    = 7;
					$crawl_summary = Llemmy_Crawlers::summary( $crawl_days );
					$crawl_payload = array(
						'total'     => $crawl_summary['total'],
						'err404'    => $crawl_summary['err404'],
						'by_kind'   => $crawl_summary['by_kind'],
						'top_bots'  => array_slice( $crawl_summary['top_bots'], 0, 5 ),
						'top_paths' => array_slice( $crawl_summary['top_paths'], 0, 6 ),
					);
					?>
					<div id="llemmy-crawlers" class="llemmy-crawlers-band">
						<div class="llemmy-crawlers-grid">
							<div class="llemmy-crawlers-kind">
								<h4 class="llemmy-subhead"><?php echo esc_html__( 'By kind', 'llemmy' ); ?></h4>
								<div class="llemmy-donut-mount" id="llemmy-crawlers-donut"></div>
							</div>
							<div class="llemmy-crawlers-headline">
								<div class="llemmy-kpi llemmy-kpi-inline">
									<div class="llemmy-kpi-main">
										<div class="llemmy-kpi-label"><?php echo esc_html__( 'AI-bot 404s', 'llemmy' ); ?></div>
										<div class="llemmy-kpi-value" id="llemmy-crawlers-404"><?php echo esc_html( number_format_i18n( $crawl_summary['err404'] ) ); ?></div>
										<div class="llemmy-kpi-meta">
											<?php
											echo esc_html(
												sprintf(
													/* translators: %d: number of days */
													__( 'estimated over last %d days', 'llemmy' ),
													$crawl_days
												)
											);
											?>
										</div>
									</div>
								</div>
							</div>
							<div class="llemmy-crawlers-bots">
								<h4 class="llemmy-subhead"><?php echo esc_html__( 'Top bots', 'llemmy' ); ?></h4>
								<div class="llemmy-bars-mount" id="llemmy-crawlers-bots"></div>
							</div>
							<div class="llemmy-crawlers-paths">
								<h4 class="llemmy-subhead"><?php echo esc_html__( 'Top crawled paths', 'llemmy' ); ?></h4>
								<div class="llemmy-bars-mount" id="llemmy-crawlers-paths"></div>
							</div>
						</div>
					</div>
					<script type="application/json" id="llemmy-crawlers-data"><?php echo wp_json_encode( $crawl_payload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ); ?></script>
					<p class="description">
						<?php echo esc_html__( 'Counts come from PHP requests, so a full-page cache or CDN can serve bots without reaching PHP. Treat these as a floor, not a census.', 'llemmy' ); ?>
					</p>
				<?php endif; ?>
			</div>

			<!-- Band D: GEO snapshot. Plain, honest text figures (value, n,
			     95% CI) beneath the Band A gauges — never regress this to
			     just the gauges, the exact numbers stay available here. -->
			<div class="llemmy-card">
				<h2><?php echo esc_html__( 'GEO snapshot', 'llemmy' ); ?></h2>
				<div id="llemmy-snapshot" class="llemmy-metrics">
					<span class="llemmy-loading"><?php echo esc_html__( 'Loading...', 'llemmy' ); ?></span>
				</div>
				<p class="description">
					<?php echo esc_html__( 'Every proportion is shown with its sample size (n) and 95% confidence interval. Metrics show "not enough data yet" until llemmy has collected enough answers.', 'llemmy' ); ?>
				</p>
			</div>

			<!-- Band E: citations -->
			<div class="llemmy-card">
				<h2><?php echo esc_html__( 'Top cited pages and domains', 'llemmy' ); ?></h2>
				<div id="llemmy-citations" class="llemmy-citations">
					<span class="llemmy-loading"><?php echo esc_html__( 'Loading...', 'llemmy' ); ?></span>
				</div>
			</div>

			<!-- Band F: AI referral funnel. Landed -> engaged -> intent -> converted,
			     AI vs suspected-AI vs organic, estimated from the on-site tag. -->
			<div class="llemmy-card">
				<h2><?php echo esc_html__( 'AI referral funnel', 'llemmy' ); ?></h2>
				<div id="llemmy-funnel" class="llemmy-funnel">
					<span class="llemmy-loading"><?php echo esc_html__( 'Loading...', 'llemmy' ); ?></span>
				</div>
			</div>

			<!-- Band G: local AI readiness (works entirely on this site) -->
			<div class="llemmy-card">
				<h2><?php echo esc_html__( 'AI readiness', 'llemmy' ); ?></h2>
				<?php Llemmy_Readiness::render_panel(); ?>
			</div>

			<!-- Merchandising: what a paid plan unlocks. admin.js fills + shows this
			     only for connected free accounts (hidden for paid). -->
			<div class="llemmy-card llemmy-upsell-card" id="llemmy-upsell" hidden></div>

			<?php $managed_by = Llemmy_Settings::get_managed_by(); ?>
			<?php if ( '' !== $managed_by ) : ?>
				<p class="llemmy-footnote llemmy-managed-by">
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: agency or consultant name */
							__( 'Site managed by %s.', 'llemmy' ),
							$managed_by
						)
					);
					?>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}
}
