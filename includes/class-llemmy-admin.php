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

			<!-- GEO snapshot -->
			<div class="llemmy-card">
				<h2><?php echo esc_html__( 'GEO snapshot', 'llemmy' ); ?></h2>
				<div id="llemmy-snapshot" class="llemmy-metrics">
					<span class="llemmy-loading"><?php echo esc_html__( 'Loading...', 'llemmy' ); ?></span>
				</div>
				<p class="description">
					<?php echo esc_html__( 'Every proportion is shown with its sample size (n) and 95% confidence interval. Metrics show "not enough data yet" until llemmy has collected enough answers.', 'llemmy' ); ?>
				</p>
			</div>

			<!-- AI traffic -->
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

			<!-- Citations -->
			<div class="llemmy-card">
				<h2><?php echo esc_html__( 'Top cited pages and domains', 'llemmy' ); ?></h2>
				<div id="llemmy-citations" class="llemmy-citations">
					<span class="llemmy-loading"><?php echo esc_html__( 'Loading...', 'llemmy' ); ?></span>
				</div>
			</div>

			<!-- Local AI readiness (works entirely on this site) -->
			<div class="llemmy-card">
				<h2><?php echo esc_html__( 'AI readiness', 'llemmy' ); ?></h2>
				<?php Llemmy_Readiness::render_panel(); ?>
			</div>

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
