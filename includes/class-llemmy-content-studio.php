<?php
/**
 * The wp-admin "Content Studio" screen.
 *
 * Renders a server-side shell that admin.js fills via AJAX. It lists the
 * data-driven GEO opportunities from llemmy (GET /api/v2/opportunities), lets
 * the editor generate a brief for any opportunity, turn that brief into a
 * WordPress DRAFT, and optionally attach the opportunity's tracked prompt to a
 * campaign so its effectiveness is measured over time.
 *
 * All llemmy calls are proxied by PHP (see Llemmy_Ajax); the secret API key
 * never reaches the browser. Content is only ever created as a draft; nothing
 * is published automatically.
 *
 * @package Llemmy
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class Llemmy_Content_Studio
 */
class Llemmy_Content_Studio {

	/**
	 * Render the Content Studio page shell.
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
				<?php echo esc_html__( 'Content Studio', 'llemmy' ); ?>
			</h1>

			<p class="llemmy-subtitle">
				<?php echo esc_html__( 'Turn the questions AI is actually asked about your brand into WordPress drafts. Pick an opportunity, generate a brief, and create a draft you can track for effectiveness over time.', 'llemmy' ); ?>
			</p>

			<?php if ( ! $connected ) : ?>
				<div class="llemmy-card llemmy-empty">
					<h2><?php echo esc_html__( 'Not connected yet', 'llemmy' ); ?></h2>
					<p>
						<?php echo esc_html__( 'Add your llemmy API key and pick a project to see your content opportunities here.', 'llemmy' ); ?>
					</p>
					<p>
						<a class="button button-primary" href="<?php echo esc_url( $settings_url ); ?>">
							<?php echo esc_html__( 'Go to settings', 'llemmy' ); ?>
						</a>
					</p>
				</div>
			<?php else : ?>
				<p class="llemmy-toolbar">
					<a class="button" href="<?php echo esc_url( $app_url ); ?>" target="_blank" rel="noopener">
						<?php echo esc_html__( 'Open full project in llemmy', 'llemmy' ); ?>
					</a>
					<button type="button" class="button" id="llemmy-refresh-opportunities">
						<?php echo esc_html__( 'Refresh opportunities', 'llemmy' ); ?>
					</button>

					<span class="llemmy-batch-control">
						<label for="llemmy-batch-count" class="screen-reader-text"><?php echo esc_html__( 'Number of drafts', 'llemmy' ); ?></label>
						<select id="llemmy-batch-count">
							<option value="3">3</option>
							<option value="5">5</option>
						</select>
						<button type="button" class="button" id="llemmy-batch-draft">
							<?php echo esc_html__( 'Draft top opportunities', 'llemmy' ); ?>
						</button>
					</span>

					<span class="llemmy-inline-status" id="llemmy-studio-status" aria-live="polite"></span>
				</p>

				<div class="llemmy-batch-log" id="llemmy-batch-log" hidden aria-live="polite"></div>

				<div class="llemmy-card">
					<h2><?php echo esc_html__( 'Content opportunities', 'llemmy' ); ?></h2>
					<p class="description">
						<?php echo esc_html__( 'Visibility gaps show how often AI cites you today, with the sample size (n) and 95% confidence interval. Topic gaps are themes AI covers where you are not yet part of the answer. Briefs and drafts you create can be attached to a campaign so you can measure the lift.', 'llemmy' ); ?>
					</p>
					<div id="llemmy-opportunities" class="llemmy-opportunities">
						<span class="llemmy-loading"><?php echo esc_html__( 'Loading...', 'llemmy' ); ?></span>
					</div>
				</div>

				<?php self::render_citation_gap(); ?>
			<?php endif; ?>

			<?php self::render_freshness(); ?>
		</div>
		<?php
	}

	/*
	 * ------------------------------------------------------------------
	 *  Content freshness
	 * ------------------------------------------------------------------
	 */

	/**
	 * Number of days after which content counts as aging (90) or stale (365).
	 */
	const AGING_DAYS = 90;

	/**
	 * Days after which content counts as stale.
	 */
	const STALE_DAYS = 365;

	/**
	 * The site's own published posts and pages, oldest-modified first.
	 *
	 * Each row: id, type, title, url, modified (display date), age_days,
	 * bucket ('fresh' under 90 days, 'aging' 90 to 365, 'stale' over 365),
	 * all computed from post_modified.
	 *
	 * @param int $limit Max rows (default 50).
	 * @return array
	 */
	public static function freshness_items( $limit = 50 ) {
		$query = new WP_Query(
			array(
				'post_type'              => array( 'post', 'page' ),
				'post_status'            => 'publish',
				'orderby'                => 'modified',
				'order'                  => 'ASC',
				'posts_per_page'         => (int) $limit,
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);

		$now   = time();
		$items = array();
		foreach ( $query->posts as $post ) {
			$modified = (int) get_post_modified_time( 'U', true, $post );
			$age_days = max( 0, (int) floor( ( $now - $modified ) / DAY_IN_SECONDS ) );

			$bucket = 'fresh';
			if ( $age_days > self::STALE_DAYS ) {
				$bucket = 'stale';
			} elseif ( $age_days >= self::AGING_DAYS ) {
				$bucket = 'aging';
			}

			$items[] = array(
				'id'       => (int) $post->ID,
				'type'     => (string) $post->post_type,
				'title'    => get_the_title( $post ),
				'url'      => (string) get_permalink( $post ),
				'modified' => get_the_modified_date( '', $post ),
				'age_days' => $age_days,
				'bucket'   => $bucket,
			);
		}

		return $items;
	}

	/**
	 * Count all published posts+pages, and how many were last modified more
	 * than a year ago. Public: the readiness score (Llemmy_Readiness) reads
	 * it too.
	 *
	 * @return array array( $total(int), $stale(int) ).
	 */
	public static function freshness_totals() {
		$posts = wp_count_posts( 'post' );
		$pages = wp_count_posts( 'page' );
		$total = (int) $posts->publish + (int) $pages->publish;

		$stale_query = new WP_Query(
			array(
				'post_type'      => array( 'post', 'page' ),
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'date_query'     => array(
					array(
						'column' => 'post_modified_gmt',
						'before' => gmdate( 'Y-m-d H:i:s', time() - YEAR_IN_SECONDS ),
					),
				),
			)
		);

		return array( $total, (int) $stale_query->found_posts );
	}

	/**
	 * Render the "Content freshness" card: published posts/pages ranked
	 * oldest-modified first, with age chips and a practical refresh checklist
	 * on anything aging or stale. Local data only; no llemmy connection
	 * needed.
	 *
	 * @return void
	 */
	/**
	 * The AI citation gap card: where you rank in Google (or where rivals win the AI citation) but AI
	 * does not cite you. Server-rendered from GET /api/v2/citation-gap. Viewing the gap is free; the
	 * "Generate the content" fix is what the app gates as paid. Degrades quietly on any API error.
	 */
	private static function render_citation_gap() {
		$api                  = new Llemmy_Api();
		list( $data, $error ) = $api->citation_gap();
		if ( $error || ! is_array( $data ) || empty( $data['gap'] ) ) {
			return; // Nothing to show yet: no data, not connected deeply, or a transient error.
		}
		$rows          = array_slice( $data['gap'], 0, 10 );
		$gsc_connected = ! empty( $data['gsc_connected'] );
		$studio_url    = Llemmy_Settings::get_base_url() . '/app/studio';
		?>
		<div class="llemmy-card" id="llemmy-citation-gap">
			<h2><?php echo esc_html__( 'Your AI citation gap', 'llemmy' ); ?></h2>
			<p class="description">
				<?php
				if ( $gsc_connected ) {
					echo esc_html__( 'Keywords you rank for in Google where AI answers do not cite you yet. Being ranked is not the same as being recommended. Each row is a winnable citation.', 'llemmy' );
				} else {
					echo esc_html__( 'Topics where AI answers cite a competitor but not you yet. Each row is a winnable citation. Connect Search Console in llemmy to also see the Google keywords you rank for but AI ignores.', 'llemmy' );
				}
				?>
			</p>
			<table class="widefat striped llemmy-gap-table">
				<thead>
					<tr>
						<th scope="col"><?php echo esc_html__( 'Topic / keyword', 'llemmy' ); ?></th>
						<?php if ( $gsc_connected ) : ?>
							<th scope="col"><?php echo esc_html__( 'Your Google rank', 'llemmy' ); ?></th>
						<?php endif; ?>
						<th scope="col"><?php echo esc_html__( 'AI cites you?', 'llemmy' ); ?></th>
						<th scope="col"><?php echo esc_html__( 'Next step', 'llemmy' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $rows as $row ) : ?>
						<?php
						$keyword    = isset( $row['keyword'] ) ? (string) $row['keyword'] : '';
						$cited      = ! empty( $row['cited_by_ai'] );
						$comp_cited = ! empty( $row['competitor_cited'] );
						$pos        = isset( $row['google_position'] ) && null !== $row['google_position'] ? (float) $row['google_position'] : null;
						$action     = isset( $row['action'] ) ? (string) $row['action'] : __( 'Create content to get cited', 'llemmy' );
						if ( '' === $keyword ) {
							continue;
						}
						?>
						<tr>
							<td>
								<strong><?php echo esc_html( $keyword ); ?></strong>
								<?php if ( ! empty( $row['insight'] ) ) : ?>
									<span class="llemmy-gap-insight description"><?php echo esc_html( (string) $row['insight'] ); ?></span>
								<?php endif; ?>
							</td>
							<?php if ( $gsc_connected ) : ?>
								<td class="llemmy-gap-rank">
									<?php echo null !== $pos ? esc_html( '#' . number_format_i18n( $pos, ( $pos < 10 ) ? 1 : 0 ) ) : esc_html( '—' ); ?>
								</td>
							<?php endif; ?>
							<td>
								<?php if ( $cited ) : ?>
									<span class="llemmy-gap-yes"><?php echo esc_html__( 'Yes', 'llemmy' ); ?></span>
								<?php elseif ( $comp_cited ) : ?>
									<span class="llemmy-gap-no"><?php echo esc_html__( 'No - a rival is', 'llemmy' ); ?></span>
								<?php else : ?>
									<span class="llemmy-gap-no"><?php echo esc_html__( 'Not yet', 'llemmy' ); ?></span>
								<?php endif; ?>
							</td>
							<td>
								<a class="button button-small" href="<?php echo esc_url( $studio_url ); ?>" target="_blank" rel="noopener">
									<?php echo esc_html( $action ); ?>
								</a>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	private static function render_freshness() {
		$items                       = self::freshness_items( 50 );
		list( $total, $stale_count ) = self::freshness_totals();
		?>
		<div class="llemmy-card" id="llemmy-freshness">
			<h2><?php echo esc_html__( 'Content freshness', 'llemmy' ); ?></h2>
			<p class="description">
				<?php echo esc_html__( 'AI answer engines retrieve and rerank web content, and studies of AI citations skew heavily toward recently updated pages. Keeping cornerstone content current is one of the few freshness levers you control.', 'llemmy' ); ?>
			</p>

			<?php if ( empty( $items ) ) : ?>
				<p class="llemmy-empty-line"><?php echo esc_html__( 'No published posts or pages yet.', 'llemmy' ); ?></p>
			<?php else : ?>
				<p class="llemmy-freshness-summary">
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: number of items untouched for over a year, 2: total published items */
							__( '%1$s of %2$s published items untouched for over a year.', 'llemmy' ),
							number_format_i18n( $stale_count ),
							number_format_i18n( $total )
						)
					);
					?>
				</p>

				<ul class="llemmy-freshness-list">
					<?php foreach ( $items as $item ) : ?>
						<?php
						$edit_link = get_edit_post_link( $item['id'] );
						$link      = $edit_link ? $edit_link : $item['url'];
						?>
						<li class="llemmy-fresh-item">
							<div class="llemmy-fresh-row">
								<a class="llemmy-fresh-title" href="<?php echo esc_url( $link ); ?>">
									<?php echo esc_html( $item['title'] ? $item['title'] : __( '(no title)', 'llemmy' ) ); ?>
								</a>
								<span class="llemmy-fresh-type"><?php echo esc_html( $item['type'] ); ?></span>
								<span class="llemmy-fresh-date">
									<?php
									echo esc_html(
										sprintf(
											/* translators: %s: last updated date */
											__( 'Last updated %s', 'llemmy' ),
											$item['modified']
										)
									);
									?>
								</span>
								<span class="llemmy-age-chip is-<?php echo esc_attr( $item['bucket'] ); ?>">
									<?php
									if ( 'stale' === $item['bucket'] ) {
										echo esc_html__( 'stale', 'llemmy' );
									} elseif ( 'aging' === $item['bucket'] ) {
										echo esc_html__( 'aging', 'llemmy' );
									} else {
										echo esc_html__( 'fresh', 'llemmy' );
									}
									?>
								</span>
							</div>
							<?php if ( 'fresh' !== $item['bucket'] ) : ?>
								<details class="llemmy-fresh-details">
									<summary><?php echo esc_html__( 'Refresh checklist', 'llemmy' ); ?></summary>
									<?php self::render_refresh_checklist(); ?>
								</details>
							<?php endif; ?>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * The static, tactical refresh checklist shown for aging/stale items.
	 * Curated once here; no AI call involved.
	 *
	 * @return void
	 */
	private static function render_refresh_checklist() {
		$settings_url = admin_url( 'admin.php?page=' . Llemmy_Plugin::MENU_SETTINGS ) . '#llemmy-aiready-card';
		?>
		<ul class="llemmy-fresh-checklist">
			<li><?php echo esc_html__( 'Refresh the data points, examples and screenshots, and update the sections a reader would actually notice. Cosmetic date bumps do nothing.', 'llemmy' ); ?></li>
			<li><?php echo esc_html__( 'Add a short "what changed" note near the top so readers and crawlers can see the substance of the update.', 'llemmy' ); ?></li>
			<li>
				<?php
				if ( current_user_can( 'manage_options' ) ) {
					echo wp_kses_post(
						sprintf(
							/* translators: %s: settings page URL (AI readiness section) */
							__( 'Verify the page emits dateModified in its schema. The <a href="%s">AI readiness section</a> in llemmy settings handles this.', 'llemmy' ),
							esc_url( $settings_url )
						)
					);
				} else {
					echo esc_html__( 'Verify the page emits dateModified in its schema. The AI readiness section in llemmy settings handles this.', 'llemmy' );
				}
				?>
			</li>
			<li><?php echo esc_html__( 'Re-run the topic through the content opportunities list on this screen to fold in the questions AI is being asked now.', 'llemmy' ); ?></li>
			<li><?php echo esc_html__( 'After a real update, resubmit the URL in Google Search Console so the refreshed version is recrawled sooner.', 'llemmy' ); ?></li>
		</ul>
		<?php
	}
}
