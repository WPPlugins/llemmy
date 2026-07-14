<?php
/**
 * WordPress Multisite support: the network admin "llemmy sites" overview.
 *
 * Every subsite keeps its own connection (API key, project, tag, badge), so
 * each client site on a network maps to its own llemmy project. This class
 * adds a read-only overview under network admin for agencies and consultants
 * managing several client sites from one install:
 *
 *  - every subsite with its connection status and connected project
 *  - the headline visibility metric per connected site, fetched server-side
 *    and cached in a per-site transient (shown with sample size and 95% CI,
 *    per house reporting-integrity rules)
 *  - a "Configure" link into each subsite's llemmy settings screen
 *
 * All of this is inert on single-site installs: register() is a no-op unless
 * is_multisite() is true, and the class is only wired from Llemmy_Plugin
 * behind the same guard.
 *
 * @package Llemmy
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class Llemmy_Network
 */
class Llemmy_Network {

	/**
	 * Network admin menu slug.
	 *
	 * @var string
	 */
	const MENU_SLUG = 'llemmy-network';

	/**
	 * Per-site transient caching that site's headline metric.
	 *
	 * @var string
	 */
	const METRIC_TRANSIENT = 'llemmy_network_metric';

	/**
	 * Cache lifetime for a successful metric fetch, roughly six hours.
	 *
	 * @var int
	 */
	const METRIC_TTL = 21600;

	/**
	 * Cache lifetime for a failed fetch, fifteen minutes, so one flaky call
	 * does not hammer the API on every overview load.
	 *
	 * @var int
	 */
	const ERROR_TTL = 900;

	/**
	 * Maximum uncached sites fetched per page load. Keeps the overview fast on
	 * larger networks; the rest fill in from cache on subsequent loads.
	 *
	 * @var int
	 */
	const FETCH_BUDGET = 5;

	/**
	 * Maximum subsites listed. Well above the 5-10 client sites the page is
	 * designed for, and a hard bound for very large networks.
	 *
	 * @var int
	 */
	const MAX_SITES = 100;

	/**
	 * Register network admin hooks. No-op outside multisite.
	 *
	 * @return void
	 */
	public function register() {
		if ( ! is_multisite() ) {
			return;
		}
		add_action( 'network_admin_menu', array( $this, 'register_menu' ) );
		add_filter( 'network_admin_plugin_action_links_' . LLEMMY_PLUGIN_BASENAME, array( $this, 'network_action_links' ) );
	}

	/**
	 * Add the network admin menu page.
	 *
	 * @return void
	 */
	public function register_menu() {
		add_menu_page(
			esc_html__( 'llemmy sites', 'llemmy' ),
			esc_html__( 'llemmy', 'llemmy' ),
			'manage_network_options',
			self::MENU_SLUG,
			array( $this, 'render_page' ),
			'dashicons-chart-area',
			58
		);
	}

	/**
	 * Add a "Sites overview" link on the network plugins list row.
	 *
	 * @param array $links Existing action links.
	 * @return array
	 */
	public function network_action_links( $links ) {
		$overview = sprintf(
			'<a href="%s">%s</a>',
			esc_url( network_admin_url( 'admin.php?page=' . self::MENU_SLUG ) ),
			esc_html__( 'Sites overview', 'llemmy' )
		);
		array_unshift( $links, $overview );
		return $links;
	}

	/**
	 * The subsites the overview covers.
	 *
	 * @return array List of WP_Site objects.
	 */
	private function sites() {
		return get_sites(
			array(
				'number'   => self::MAX_SITES,
				'orderby'  => 'id',
				'order'    => 'ASC',
				'deleted'  => 0,
				'archived' => 0,
			)
		);
	}

	/**
	 * Handle the nonce-checked "Refresh data" form: clear every cached metric
	 * so the table refetches (within the per-load budget).
	 *
	 * @return void
	 */
	private function maybe_handle_refresh() {
		if ( ! isset( $_POST['llemmy_network_refresh'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked just below.
			return;
		}
		check_admin_referer( 'llemmy-network-refresh' );
		if ( ! current_user_can( 'manage_network_options' ) ) {
			return;
		}
		foreach ( $this->sites() as $site ) {
			switch_to_blog( (int) $site->blog_id );
			delete_transient( self::METRIC_TRANSIENT );
			restore_current_blog();
		}
	}

	/**
	 * Get the cached headline metric for the CURRENT (switched) blog, fetching
	 * it server-side when the cache is cold and the per-load budget allows.
	 *
	 * Cached shape: array(
	 *   'ok'     => bool,        // false = last fetch failed
	 *   'metric' => array|null,  // { value, n, ciLow, ciHigh } or null
	 * )
	 *
	 * @param int $budget Remaining fetches for this page load, by reference.
	 * @return array|null The cache entry, or null when uncached and out of budget.
	 */
	private function metric_for_current_site( &$budget ) {
		$cached = get_transient( self::METRIC_TRANSIENT );
		if ( is_array( $cached ) && array_key_exists( 'ok', $cached ) ) {
			return $cached;
		}

		if ( $budget <= 0 ) {
			return null; // Cold cache, out of budget: show "pending" this load.
		}
		--$budget;

		// Llemmy_Api reads the switched blog's own key/base/project options.
		$api                  = new Llemmy_Api();
		list( $data, $error ) = $api->stats_overview();

		if ( '' !== $error ) {
			$entry = array(
				'ok'     => false,
				'metric' => null,
			);
			set_transient( self::METRIC_TRANSIENT, $entry, self::ERROR_TTL );
			return $entry;
		}

		$metric = null;
		if ( is_array( $data ) && isset( $data['visibility'] ) && is_array( $data['visibility'] ) ) {
			$v = $data['visibility'];
			if ( isset( $v['value'] ) && is_numeric( $v['value'] ) ) {
				$metric = array(
					'value'  => (float) $v['value'],
					'n'      => ( isset( $v['n'] ) && is_numeric( $v['n'] ) ) ? (int) $v['n'] : null,
					'ciLow'  => ( isset( $v['ciLow'] ) && is_numeric( $v['ciLow'] ) ) ? (float) $v['ciLow'] : null,
					'ciHigh' => ( isset( $v['ciHigh'] ) && is_numeric( $v['ciHigh'] ) ) ? (float) $v['ciHigh'] : null,
				);
			}
		}

		$entry = array(
			'ok'     => true,
			'metric' => $metric,
		);
		set_transient( self::METRIC_TRANSIENT, $entry, self::METRIC_TTL );
		return $entry;
	}

	/**
	 * Format a percent for display, one decimal, trailing .0 trimmed.
	 *
	 * @param float $value Percent value.
	 * @return string
	 */
	private function fmt_pct( $value ) {
		$s = number_format_i18n( (float) $value, 1 );
		return preg_replace( '/([.,])0$/', '', $s );
	}

	/**
	 * Render the visibility cell honestly: value with sample size + 95% CI,
	 * or an explicit "not enough data yet" / pending / error state.
	 *
	 * @param bool       $connected Whether the site is connected.
	 * @param array|null $entry     Cache entry from metric_for_current_site().
	 * @return void Echoes escaped HTML.
	 */
	private function render_metric_cell( $connected, $entry ) {
		if ( ! $connected ) {
			echo '<span aria-hidden="true">&#8212;</span>';
			return;
		}
		if ( null === $entry ) {
			echo esc_html__( 'Pending. Reload to fetch.', 'llemmy' );
			return;
		}
		if ( empty( $entry['ok'] ) ) {
			echo esc_html__( 'Could not fetch. Check this site\'s connection.', 'llemmy' );
			return;
		}
		$metric = isset( $entry['metric'] ) ? $entry['metric'] : null;
		if ( ! is_array( $metric ) || ! isset( $metric['value'] ) || 0 === $metric['n'] ) {
			echo esc_html__( 'not enough data yet', 'llemmy' );
			return;
		}

		echo '<strong>' . esc_html( $this->fmt_pct( $metric['value'] ) . '%' ) . '</strong>';

		$parts = array();
		if ( null !== $metric['n'] ) {
			$parts[] = 'n=' . number_format_i18n( (int) $metric['n'] );
		}
		if ( null !== $metric['ciLow'] && null !== $metric['ciHigh'] ) {
			$parts[] = sprintf(
				/* translators: 1: CI low percent, 2: CI high percent */
				__( '95%% CI %1$s-%2$s%%', 'llemmy' ),
				$this->fmt_pct( $metric['ciLow'] ),
				$this->fmt_pct( $metric['ciHigh'] )
			);
		}
		if ( ! empty( $parts ) ) {
			echo ' <span class="description">(' . esc_html( implode( ', ', $parts ) ) . ')</span>';
		}
	}

	/**
	 * Render the network overview page.
	 *
	 * @return void
	 */
	public function render_page() {
		if ( ! current_user_can( 'manage_network_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'llemmy' ) );
		}

		$this->maybe_handle_refresh();

		$budget = self::FETCH_BUDGET;
		$rows   = array();

		foreach ( $this->sites() as $site ) {
			$blog_id = (int) $site->blog_id;
			switch_to_blog( $blog_id );

			$connected  = Llemmy_Settings::has_api_key() && '' !== Llemmy_Settings::get_project_id();
			$rows[]     = array(
				'blog_id'      => $blog_id,
				'name'         => get_bloginfo( 'name' ),
				'home'         => home_url( '/' ),
				'connected'    => $connected,
				'project_name' => (string) get_option( 'llemmy_project_name', '' ),
				'managed_by'   => (string) Llemmy_Settings::get( 'managed_by', '' ),
				'metric'       => $connected ? $this->metric_for_current_site( $budget ) : null,
				// One local aggregate query per site; null when the subsite's
				// hits table is not installed (or tracking never ran there).
				'crawler_hits' => Llemmy_Settings::is_crawler_tracking_enabled() ? Llemmy_Crawlers::hits_last_days( 7 ) : null,
				'settings_url' => get_admin_url( $blog_id, 'admin.php?page=' . Llemmy_Plugin::MENU_SETTINGS ),
				'dash_url'     => get_admin_url( $blog_id, 'admin.php?page=' . Llemmy_Plugin::MENU_DASHBOARD ),
			);

			restore_current_blog();
		}

		$connected_count = 0;
		foreach ( $rows as $row ) {
			if ( $row['connected'] ) {
				++$connected_count;
			}
		}
		?>
		<div class="wrap llemmy-wrap">
			<h1 class="llemmy-page-title">
				<span class="llemmy-mark">llemmy</span>
				<?php echo esc_html__( 'Sites overview', 'llemmy' ); ?>
			</h1>

			<p class="llemmy-subtitle">
				<?php echo esc_html__( 'Every subsite on this network, its llemmy connection and its headline AI visibility. Each subsite connects to its own llemmy project from its own settings screen.', 'llemmy' ); ?>
			</p>

			<p>
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: number of connected subsites, 2: total subsites listed */
						__( '%1$d of %2$d sites connected.', 'llemmy' ),
						$connected_count,
						count( $rows )
					)
				);
				?>
			</p>

			<table class="widefat striped llemmy-table">
				<thead>
					<tr>
						<th><?php echo esc_html__( 'Site', 'llemmy' ); ?></th>
						<th><?php echo esc_html__( 'Status', 'llemmy' ); ?></th>
						<th><?php echo esc_html__( 'llemmy project', 'llemmy' ); ?></th>
						<th><?php echo esc_html__( 'Visibility', 'llemmy' ); ?></th>
						<th><?php echo esc_html__( 'AI crawlers (7d)', 'llemmy' ); ?></th>
						<th><?php echo esc_html__( 'Managed by', 'llemmy' ); ?></th>
						<th><?php echo esc_html__( 'Actions', 'llemmy' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $rows as $row ) : ?>
						<tr>
							<td>
								<strong><?php echo esc_html( $row['name'] ); ?></strong><br />
								<a href="<?php echo esc_url( $row['home'] ); ?>" target="_blank" rel="noopener">
									<?php echo esc_html( $row['home'] ); ?>
								</a>
							</td>
							<td>
								<?php if ( $row['connected'] ) : ?>
									<span class="llemmy-pill"><?php echo esc_html__( 'Connected', 'llemmy' ); ?></span>
								<?php else : ?>
									<?php echo esc_html__( 'Not connected', 'llemmy' ); ?>
								<?php endif; ?>
							</td>
							<td>
								<?php echo ( '' !== $row['project_name'] ) ? esc_html( $row['project_name'] ) : '<span aria-hidden="true">&#8212;</span>'; ?>
							</td>
							<td>
								<?php $this->render_metric_cell( $row['connected'], $row['metric'] ); ?>
							</td>
							<td>
								<?php echo ( null !== $row['crawler_hits'] ) ? esc_html( number_format_i18n( (int) $row['crawler_hits'] ) ) : '<span aria-hidden="true">&#8212;</span>'; ?>
							</td>
							<td>
								<?php echo ( '' !== $row['managed_by'] ) ? esc_html( $row['managed_by'] ) : '<span aria-hidden="true">&#8212;</span>'; ?>
							</td>
							<td>
								<a class="button" href="<?php echo esc_url( $row['settings_url'] ); ?>">
									<?php echo esc_html__( 'Configure', 'llemmy' ); ?>
								</a>
								<?php if ( $row['connected'] ) : ?>
									<a class="button" href="<?php echo esc_url( $row['dash_url'] ); ?>">
										<?php echo esc_html__( 'Dashboard', 'llemmy' ); ?>
									</a>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>

			<form method="post">
				<?php wp_nonce_field( 'llemmy-network-refresh' ); ?>
				<p class="submit">
					<button type="submit" name="llemmy_network_refresh" value="1" class="button">
						<?php echo esc_html__( 'Refresh data', 'llemmy' ); ?>
					</button>
					<span class="description">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %d: number of sites fetched per load */
								__( 'Visibility is cached for about six hours per site. Up to %d uncached sites are fetched per page load; reload to fill in the rest.', 'llemmy' ),
								self::FETCH_BUDGET
							)
						);
						?>
					</span>
				</p>
			</form>
		</div>
		<?php
	}
}
