<?php
/**
 * The wp-admin "Campaigns" screen.
 *
 * Renders a server-side shell that admin.js fills via AJAX. It lists llemmy
 * campaigns (GET /api/v2/campaigns), lets the user create a new campaign, and
 * shows the effectiveness of a selected campaign: baseline vs current for
 * visibility, share of voice, sentiment and citation rate, each with sample
 * size and 95% confidence interval. It also lists the WordPress drafts and
 * posts this site created against the campaign.
 *
 * All llemmy calls are proxied by PHP (see Llemmy_Ajax); the secret API key
 * never reaches the browser.
 *
 * @package Llemmy
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class Llemmy_Campaigns
 */
class Llemmy_Campaigns {

	/**
	 * Render the Campaigns page shell.
	 *
	 * @return void
	 */
	public static function render_page() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'llemmy' ) );
		}

		$connected    = Llemmy_Settings::has_api_key() && '' !== Llemmy_Settings::get_project_id();
		$base_url     = Llemmy_Settings::get_base_url();
		$app_url      = $base_url . '/app';
		$settings_url = admin_url( 'admin.php?page=' . Llemmy_Plugin::MENU_SETTINGS );
		?>
		<div class="wrap llemmy-wrap">
			<h1 class="llemmy-page-title">
				<span class="llemmy-mark">llemmy</span>
				<?php echo esc_html__( 'Campaigns', 'llemmy' ); ?>
			</h1>

			<p class="llemmy-subtitle">
				<?php echo esc_html__( 'Track how the content you ship changes your visibility over time. Each campaign compares a baseline to the latest data, so you can see the lift from what you published.', 'llemmy' ); ?>
			</p>

			<?php if ( ! $connected ) : ?>
				<div class="llemmy-card llemmy-empty">
					<h2><?php echo esc_html__( 'Not connected yet', 'llemmy' ); ?></h2>
					<p>
						<?php echo esc_html__( 'Add your llemmy API key and pick a project to see your campaigns here.', 'llemmy' ); ?>
					</p>
					<p>
						<a class="button button-primary" href="<?php echo esc_url( $settings_url ); ?>">
							<?php echo esc_html__( 'Go to settings', 'llemmy' ); ?>
						</a>
					</p>
				</div>
				<?php return; ?>
			<?php endif; ?>

			<p class="llemmy-toolbar">
				<a class="button" href="<?php echo esc_url( $app_url ); ?>" target="_blank" rel="noopener">
					<?php echo esc_html__( 'Open full project in llemmy', 'llemmy' ); ?>
				</a>
				<button type="button" class="button" id="llemmy-refresh-campaigns">
					<?php echo esc_html__( 'Refresh', 'llemmy' ); ?>
				</button>
				<span class="llemmy-inline-status" id="llemmy-campaigns-status" aria-live="polite"></span>
			</p>

			<div class="llemmy-campaigns-layout">
				<div class="llemmy-card llemmy-campaigns-list-card">
					<h2><?php echo esc_html__( 'Campaigns', 'llemmy' ); ?></h2>
					<div id="llemmy-campaigns-list" class="llemmy-campaigns-list">
						<span class="llemmy-loading"><?php echo esc_html__( 'Loading...', 'llemmy' ); ?></span>
					</div>

					<div class="llemmy-new-campaign">
						<h4 class="llemmy-subhead"><?php echo esc_html__( 'New campaign', 'llemmy' ); ?></h4>
						<p>
							<label for="llemmy-new-campaign-name" class="screen-reader-text"><?php echo esc_html__( 'Campaign name', 'llemmy' ); ?></label>
							<input type="text" id="llemmy-new-campaign-name" class="widefat" placeholder="<?php echo esc_attr__( 'Campaign name', 'llemmy' ); ?>" />
						</p>
						<p>
							<label for="llemmy-new-campaign-desc" class="screen-reader-text"><?php echo esc_html__( 'Description', 'llemmy' ); ?></label>
							<textarea id="llemmy-new-campaign-desc" class="widefat" rows="2" placeholder="<?php echo esc_attr__( 'Description (optional)', 'llemmy' ); ?>"></textarea>
						</p>
						<p>
							<button type="button" class="button button-primary" id="llemmy-create-campaign">
								<?php echo esc_html__( 'Create campaign', 'llemmy' ); ?>
							</button>
							<span class="llemmy-inline-status" id="llemmy-new-campaign-status" aria-live="polite"></span>
						</p>
					</div>
				</div>

				<div class="llemmy-card llemmy-campaign-detail-card">
					<h2><?php echo esc_html__( 'Campaign impact', 'llemmy' ); ?></h2>
					<div id="llemmy-campaign-detail" class="llemmy-campaign-detail">
						<p class="llemmy-empty-line"><?php echo esc_html__( 'Select a campaign to see its impact.', 'llemmy' ); ?></p>
					</div>
					<p class="description">
						<?php echo esc_html__( 'Every proportion is shown with its sample size (n) and 95% confidence interval. Sentiment is a mean, shown without a confidence interval. A metric reads "not enough data yet" until llemmy has collected enough answers.', 'llemmy' ); ?>
					</p>
				</div>
			</div>
		</div>
		<?php
	}
}
