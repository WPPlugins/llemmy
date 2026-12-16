<?php
/**
 * Singleton orchestrator for the llemmy plugin.
 *
 * Wires all hooks: admin menu, script/style enqueue, wp_head tag injection,
 * meta boxes, AJAX handlers, and admin notices. Owns the shared instances of
 * the tag / ajax / metabox helpers.
 *
 * @package Llemmy
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class Llemmy_Plugin
 */
class Llemmy_Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var Llemmy_Plugin|null
	 */
	private static $instance = null;

	/**
	 * Tag helper.
	 *
	 * @var Llemmy_Tag
	 */
	private $tag;

	/**
	 * Ajax handlers.
	 *
	 * @var Llemmy_Ajax
	 */
	private $ajax;

	/**
	 * Meta box.
	 *
	 * @var Llemmy_Metabox
	 */
	private $metabox;

	/**
	 * Self-hosted updater (null on the WordPress.org build, which ships
	 * without the updater class and updates via the plugin directory).
	 *
	 * @var Llemmy_Updater|null
	 */
	private $updater = null;

	/**
	 * Content pipeline helper (markdown conversion + publish annotation).
	 *
	 * @var Llemmy_Content
	 */
	private $content;

	/**
	 * Front-end attribution badge. Renders ONLY after an explicit admin
	 * opt-in in settings; off by default on every plan (guideline 10).
	 *
	 * @var Llemmy_Badge
	 */
	private $badge;

	/**
	 * AI readiness generators (schema, robots.txt, llms.txt).
	 *
	 * @var Llemmy_AIReady
	 */
	private $aiready;

	/**
	 * Multisite network admin overview (inert on single-site installs).
	 *
	 * @var Llemmy_Network
	 */
	private $network;

	/**
	 * AI-crawler telemetry (detection, daily cron, admin screen).
	 *
	 * @var Llemmy_Crawlers
	 */
	private $crawlers;

	/**
	 * IndexNow pings + key file.
	 *
	 * @var Llemmy_Indexnow
	 */
	private $indexnow;

	/**
	 * WordPress Abilities API + MCP tool registration (inert on WP < 6.9).
	 *
	 * @var Llemmy_Abilities
	 */
	private $abilities;

	/**
	 * Menu slugs.
	 */
	const MENU_DASHBOARD      = 'llemmy';
	const MENU_CONTENT_STUDIO = 'llemmy-content-studio';
	const MENU_CAMPAIGNS      = 'llemmy-campaigns';
	const MENU_CRAWLERS       = 'llemmy-crawlers';
	const MENU_SETTINGS       = 'llemmy-settings';

	/**
	 * Get the singleton.
	 *
	 * @return Llemmy_Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor: build helpers and register hooks.
	 */
	private function __construct() {
		$this->tag     = new Llemmy_Tag();
		$this->ajax    = new Llemmy_Ajax();
		$this->metabox = new Llemmy_Metabox();
		$this->content = new Llemmy_Content();
		$this->badge   = new Llemmy_Badge();
		$this->aiready  = new Llemmy_AIReady();
		$this->network  = new Llemmy_Network();
		$this->crawlers  = new Llemmy_Crawlers();
		$this->indexnow  = new Llemmy_Indexnow();
		$this->abilities = new Llemmy_Abilities();
		if ( class_exists( 'Llemmy_Updater' ) ) {
			$this->updater = new Llemmy_Updater();
		}

		$this->register_hooks();
	}

	/**
	 * Register every WordPress hook.
	 *
	 * @return void
	 */
	private function register_hooks() {
		// Admin menu + settings link.
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_filter( 'plugin_action_links_' . LLEMMY_PLUGIN_BASENAME, array( $this, 'plugin_action_links' ) );

		// Admin assets.
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue_editor_panel' ) );

		// Front-end tag injection + admin notice.
		$this->tag->register();
		add_action( 'admin_notices', array( 'Llemmy_Tag', 'maybe_admin_notice' ) );

		// One-click connect: handle the return from the llemmy.com approval page (before any output).
		add_action( 'admin_init', array( 'Llemmy_Settings', 'handle_connect_callback' ) );

		// First-run: nudge an unconnected install toward the settings screen.
		add_action( 'admin_init', array( $this, 'handle_onboarding_dismiss' ) );
		add_action( 'admin_notices', array( $this, 'maybe_onboarding_notice' ) );

		// Front-end footer badge: opt-in only, off by default (guideline 10).
		// Llemmy_Badge::maybe_render() is a no-op until the admin enables it.
		$this->badge->register();

		// AI readiness: JSON-LD schema, robots.txt AI-crawler rules, llms.txt.
		$this->aiready->register();

		// AI-crawler telemetry (bots only) + IndexNow pings. Both are OFF by
		// default and make no external requests until the admin opts in.
		$this->crawlers->register();
		// Anonymous install count: opt-in, OFF by default, inert until ticked.
		( new Llemmy_Ping() )->register();
		$this->indexnow->register();

		// WordPress Abilities API + MCP tools (self-guards; inert on WP < 6.9).
		$this->abilities->register();

		// Version-bump upgrades (plugin updates never re-run activation).
		add_action( 'admin_init', array( $this, 'maybe_upgrade' ) );

		// Multisite: network admin overview of every subsite's connection.
		// register() is itself a no-op unless is_multisite() is true.
		if ( is_multisite() ) {
			$this->network->register();
		}

		// Meta box + AJAX.
		$this->metabox->register();
		$this->ajax->register();

		// Content pipeline: publish -> campaign annotation loop.
		$this->content->register();

		// Self-hosted update check (Update URI host filter); absent on the .org build.
		if ( null !== $this->updater ) {
			$this->updater->register();
		}
	}

	/**
	 * Option flag set once the connect nudge is dismissed.
	 *
	 * @var string
	 */
	const ONBOARDING_DISMISSED = 'llemmy_onboarding_dismissed';

	/**
	 * Persist the onboarding-notice dismissal (nonce-checked).
	 *
	 * @return void
	 */
	public function handle_onboarding_dismiss() {
		if ( ! isset( $_GET['llemmy-dismiss-onboarding'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce checked just below.
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		check_admin_referer( 'llemmy-dismiss-onboarding' );
		update_option( self::ONBOARDING_DISMISSED, 1, false );
		wp_safe_redirect( remove_query_arg( array( 'llemmy-dismiss-onboarding', '_wpnonce' ) ) );
		exit;
	}

	/**
	 * Show a connect nudge on the main dashboard + plugins screens until the
	 * site is connected (or the notice is dismissed).
	 *
	 * @return void
	 */
	public function maybe_onboarding_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( Llemmy_Settings::has_api_key() && '' !== Llemmy_Settings::get_project_id() ) {
			return;
		}
		if ( get_option( self::ONBOARDING_DISMISSED ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->id, array( 'dashboard', 'plugins' ), true ) ) {
			return;
		}
		$settings_url = admin_url( 'admin.php?page=' . self::MENU_SETTINGS );
		$dismiss_url  = wp_nonce_url( add_query_arg( 'llemmy-dismiss-onboarding', '1' ), 'llemmy-dismiss-onboarding' );
		?>
		<div class="notice notice-info llemmy-onboarding-notice">
			<p>
				<strong><?php echo esc_html__( 'llemmy is almost ready.', 'llemmy' ); ?></strong>
				<?php echo esc_html__( 'Connect this site with your llemmy API key to install the AI-traffic tag and see how AI talks about your brand. It takes about two minutes.', 'llemmy' ); ?>
			</p>
			<p>
				<a class="button button-primary" href="<?php echo esc_url( $settings_url ); ?>">
					<?php echo esc_html__( 'Connect your site', 'llemmy' ); ?>
				</a>
				<a class="button-link" href="<?php echo esc_url( $dismiss_url ); ?>">
					<?php echo esc_html__( 'Dismiss', 'llemmy' ); ?>
				</a>
			</p>
		</div>
		<?php
	}

	/**
	 * Register the top-level menu + submenus.
	 *
	 * @return void
	 */
	public function register_menu() {
		add_menu_page(
			esc_html__( 'llemmy', 'llemmy' ),
			esc_html__( 'llemmy', 'llemmy' ),
			'manage_options',
			self::MENU_DASHBOARD,
			array( 'Llemmy_Admin', 'render_page' ),
			'dashicons-chart-area',
			58
		);

		add_submenu_page(
			self::MENU_DASHBOARD,
			esc_html__( 'GEO dashboard', 'llemmy' ),
			esc_html__( 'Dashboard', 'llemmy' ),
			'manage_options',
			self::MENU_DASHBOARD,
			array( 'Llemmy_Admin', 'render_page' )
		);

		add_submenu_page(
			self::MENU_DASHBOARD,
			esc_html__( 'llemmy Content Studio', 'llemmy' ),
			esc_html__( 'Content Studio', 'llemmy' ),
			'edit_posts',
			self::MENU_CONTENT_STUDIO,
			array( 'Llemmy_Content_Studio', 'render_page' )
		);

		add_submenu_page(
			self::MENU_DASHBOARD,
			esc_html__( 'llemmy Campaigns', 'llemmy' ),
			esc_html__( 'Campaigns', 'llemmy' ),
			'edit_posts',
			self::MENU_CAMPAIGNS,
			array( 'Llemmy_Campaigns', 'render_page' )
		);

		add_submenu_page(
			self::MENU_DASHBOARD,
			esc_html__( 'llemmy AI crawlers', 'llemmy' ),
			esc_html__( 'AI Crawlers', 'llemmy' ),
			'manage_options',
			self::MENU_CRAWLERS,
			array( 'Llemmy_Crawlers', 'render_page' )
		);

		add_submenu_page(
			self::MENU_DASHBOARD,
			esc_html__( 'llemmy settings', 'llemmy' ),
			esc_html__( 'Settings', 'llemmy' ),
			'manage_options',
			self::MENU_SETTINGS,
			array( 'Llemmy_Settings', 'render_page' )
		);
	}

	/**
	 * Option holding the plugin version the install steps last ran for.
	 *
	 * @var string
	 */
	const INSTALLED_VERSION = 'llemmy_installed_version';

	/**
	 * Run per-version install steps once after an update. Plugin updates do
	 * not re-run the activation hook, so new tables/crons/rewrites land here.
	 * The option check makes every subsequent admin load a no-op.
	 *
	 * @return void
	 */
	public function maybe_upgrade() {
		if ( LLEMMY_VERSION === get_option( self::INSTALLED_VERSION, '' ) ) {
			return;
		}

		// 0.7.0: crawler-hits table + daily cron; IndexNow key + rewrite.
		Llemmy_Crawlers::install();
		if ( Llemmy_Settings::is_indexnow_enabled() ) {
			Llemmy_Indexnow::ensure_key();
			Llemmy_AIReady::schedule_rewrite_flush();
		}

		update_option( self::INSTALLED_VERSION, LLEMMY_VERSION, false );
	}

	/**
	 * Add a "Settings" link on the plugins list row.
	 *
	 * @param array $links Existing action links.
	 * @return array
	 */
	public function plugin_action_links( $links ) {
		$settings = sprintf(
			'<a href="%s">%s</a>',
			esc_url( admin_url( 'admin.php?page=' . self::MENU_SETTINGS ) ),
			esc_html__( 'Settings', 'llemmy' )
		);
		array_unshift( $links, $settings );
		return $links;
	}

	/**
	 * Enqueue the block-editor "AI readability" panel. It analyzes the post in
	 * the browser, makes no requests and needs no llemmy account. Only for the
	 * post types the content tools support.
	 *
	 * @return void
	 */
	public function enqueue_editor_panel() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->post_type, array( 'post', 'page' ), true ) ) {
			return;
		}

		wp_enqueue_script(
			'llemmy-editor',
			LLEMMY_PLUGIN_URL . 'assets/editor.js',
			array( 'wp-plugins', 'wp-element', 'wp-data', 'wp-i18n', 'wp-editor', 'wp-edit-post' ),
			LLEMMY_VERSION,
			true
		);
		wp_set_script_translations( 'llemmy-editor', 'llemmy' );
		wp_localize_script(
			'llemmy-editor',
			'LlemmyEditor',
			array(
				'connected'    => ( Llemmy_Settings::has_api_key() && '' !== Llemmy_Settings::get_project_id() ),
				'dashboardUrl' => esc_url_raw( admin_url( 'admin.php?page=' . self::MENU_DASHBOARD ) ),
			)
		);
	}

	/**
	 * Enqueue admin CSS/JS only on our screens + on post edit screens.
	 *
	 * @param string $hook Current admin page hook suffix.
	 * @return void
	 */
	public function enqueue_admin_assets( $hook ) {
		$is_llemmy_screen = ( false !== strpos( $hook, self::MENU_DASHBOARD ) );
		$is_editor        = in_array( $hook, array( 'post.php', 'post-new.php' ), true );

		if ( ! $is_llemmy_screen && ! $is_editor ) {
			return;
		}

		wp_enqueue_style(
			'llemmy-admin',
			LLEMMY_PLUGIN_URL . 'assets/admin.css',
			array(),
			LLEMMY_VERSION
		);

		wp_enqueue_script(
			'llemmy-admin',
			LLEMMY_PLUGIN_URL . 'assets/admin.js',
			array(),
			LLEMMY_VERSION,
			true
		);

		// Localize ONLY non-secret data. The API key never appears here.
		// Entitlement booleans let admin.js lock/unlock paid UI without an
		// extra round trip; the secret key is never exposed.
		$entitlements = Llemmy_Entitlements::get();
		wp_localize_script(
			'llemmy-admin',
			'LlemmyWP',
			array(
				'ajaxUrl'    => admin_url( 'admin-ajax.php' ),
				'nonce'      => wp_create_nonce( Llemmy_Ajax::NONCE ),
				'baseUrl'    => esc_url_raw( Llemmy_Settings::get_base_url() ),
				'pricingUrl' => esc_url_raw( Llemmy_Settings::get_base_url() . '/pricing' ),
				// This site's host (www-stripped) so the project picker can pre-select the project that
				// tracks THIS domain, instead of letting the dropdown default to the account's first project.
				'siteHost'   => strtolower( preg_replace( '/^www\./', '', (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) ) ),
				'connected'  => ( Llemmy_Settings::has_api_key() && '' !== Llemmy_Settings::get_project_id() ),
				'ent'        => array(
					'plan'               => isset( $entitlements['plan'] ) ? (string) $entitlements['plan'] : 'free',
					'paid'               => ! empty( $entitlements['paid'] ),
					'canGenerate'        => ! empty( $entitlements['features']['generation'] ),
					'canCampaigns'       => ! empty( $entitlements['features']['campaigns'] ),
					'crawlerAnalytics'   => ! empty( $entitlements['features']['crawler_analytics'] ),
					'freeBriefs'         => isset( $entitlements['features']['free_briefs'] ) ? (int) $entitlements['features']['free_briefs'] : 0,
					'removeBadgeAllowed' => ! empty( $entitlements['features']['remove_badge_allowed'] ),
				),
				'i18n'       => array(
					'notEnoughData'        => __( 'not enough data yet', 'llemmy' ),
					'error'                => __( 'Something went wrong.', 'llemmy' ),
					'saving'               => __( 'Saving...', 'llemmy' ),
					'saved'                => __( 'Saved.', 'llemmy' ),
					'testing'              => __( 'Testing...', 'llemmy' ),
					'loading'              => __( 'Loading...', 'llemmy' ),
					'generating'           => __( 'Generating...', 'llemmy' ),
					'copied'               => __( 'Copied.', 'llemmy' ),
					'copy'                 => __( 'Copy', 'llemmy' ),
					'recheck'              => __( 'Re-checking...', 'llemmy' ),
					'tagDetected'          => __( 'Tag detected on site', 'llemmy' ),
					'tagWaiting'           => __( 'Waiting for first hit', 'llemmy' ),
					/* translators: %s: date and time of the last tag hit */
					'lastHit'              => __( 'Last hit: %s', 'llemmy' ),
					'choosePlaceholder'    => __( 'Select a project…', 'llemmy' ),
					'oneProjectFound'      => __( '1 project found', 'llemmy' ),
					/* translators: %d: number of projects */
					'projectsFound'        => __( '%d projects found', 'llemmy' ),
					'noProjects'           => __( 'Your key works, but this account has no projects yet. Create a project in llemmy first, then test again.', 'llemmy' ),
					'tagExternal'          => __( 'A tag is already installed; auto-injection paused', 'llemmy' ),
					'tagInjecting'         => __( 'llemmy is injecting the tag', 'llemmy' ),
					'tagDisabled'          => __( 'Tag injection is off', 'llemmy' ),
					'buyPlan'              => __( 'See plans', 'llemmy' ),
					// Free-tier merchandising band.
					'upsellTitle'          => __( 'Do more with a llemmy plan', 'llemmy' ),
					'upsellIntro'          => __( 'Your free dashboard shows how AI answers see you. A plan turns that into action.', 'llemmy' ),
					'upsellSampleLabel'    => __( 'Sample: campaign impact', 'llemmy' ),
					'upsellCampaigns'      => __( 'Campaigns: prove your content moved visibility, share of voice and citation rate', 'llemmy' ),
					'upsellCompetitors'    => __( 'Track more competitors and prompts, refreshed daily', 'llemmy' ),
					'upsellBriefs'         => __( 'Unlimited content briefs and drafts in Content Studio', 'llemmy' ),
					'upsellCrawlers'       => __( 'AI crawler history and trends, not just the last 7 days', 'llemmy' ),
					/* translators: %d: number of free content briefs remaining */
					'freeBriefsLeft'       => __( 'You have %d free content briefs left.', 'llemmy' ),
					'citationRate'         => __( 'Citation rate', 'llemmy' ),
					'baselineLabel'        => __( 'Baseline', 'llemmy' ),
					'currentLabel'         => __( 'Current', 'llemmy' ),
					'sessions'             => __( 'sessions', 'llemmy' ),
					'events'               => __( 'events', 'llemmy' ),
					'aiSessions'           => __( 'AI sessions', 'llemmy' ),
					'otherSessions'        => __( 'Other sessions', 'llemmy' ),
					'byEngine'             => __( 'By AI engine', 'llemmy' ),
					'visibility'           => __( 'Visibility', 'llemmy' ),
					'shareOfVoice'         => __( 'Share of voice', 'llemmy' ),
					'sentiment'            => __( 'Sentiment', 'llemmy' ),
					'geoScore'             => __( 'GEO score', 'llemmy' ),

					// Hero KPI strip + traffic/crawler charts (Phase 1 rich dashboard).
					'aiReadiness'          => __( 'AI readiness', 'llemmy' ),
					/* translators: %d: number of days */
					'estimatedWindow'      => __( 'estimated over last %d days', 'llemmy' ),
					'aiSessionsTrend'      => __( 'AI sessions trend', 'llemmy' ),
					'trafficBreakdown'     => __( 'Confirmed vs suspected vs other', 'llemmy' ),
					'confirmedAi'          => __( 'Confirmed AI', 'llemmy' ),
					'suspectedAi'          => __( 'Suspected AI', 'llemmy' ),
					'trafficEstimatedNote' => __( 'AI sessions are estimated from the on-site llemmy tag over the selected window.', 'llemmy' ),
					'training'             => __( 'Training', 'llemmy' ),
					'retrieval'            => __( 'Retrieval', 'llemmy' ),
					'agent'                => __( 'Agent', 'llemmy' ),
					'topDomains'           => __( 'Top cited domains', 'llemmy' ),
					'topPages'             => __( 'Top cited pages', 'llemmy' ),
					'yourCitedPages'       => __( 'Your pages winning AI citations', 'llemmy' ),
					'noOwnPagesCited'      => __( 'None of your pages are cited by AI yet. Publish citable content to change that.', 'llemmy' ),
					'setDomainForPages'    => __( 'Set your brand domain in llemmy to see which of your pages AI cites.', 'llemmy' ),
					'citationSources'      => __( 'Where AI sources its answers', 'llemmy' ),
					'youLabel'             => __( 'you', 'llemmy' ),
					'citations'            => __( 'citations', 'llemmy' ),
					'meanOf'               => __( 'mean of', 'llemmy' ),
					'ciLabel'              => __( '95% CI', 'llemmy' ),
					'noData'               => __( 'No data for this window yet.', 'llemmy' ),

					// First-run / readiness.
					'snapshotPending'      => __( 'Your project is collecting its first answers. Metrics appear after the first scheduled run, usually within a day, always with their sample size.', 'llemmy' ),
					'trafficPending'       => __( 'No AI sessions recorded for this window yet. Once the tag sees its first AI-referred visit, engines show up here.', 'llemmy' ),
					'readinessSaved'       => __( 'Done. Score updated.', 'llemmy' ),

					// Phase 2: visibility-over-time + referral funnel bands.
					'trendPending'         => __( 'Not enough data yet to chart a trend. Check back after llemmy has collected a few days of answers.', 'llemmy' ),
					'trendDailyNote'       => __( 'llemmy refreshes on a daily schedule, not real time.', 'llemmy' ),
					'funnelLanded'         => __( 'Landed', 'llemmy' ),
					'funnelEngaged'        => __( 'Engaged', 'llemmy' ),
					'funnelIntent'         => __( 'Intent', 'llemmy' ),
					'funnelConverted'      => __( 'Converted', 'llemmy' ),
					'funnelChannelAi'      => __( 'AI', 'llemmy' ),
					'funnelChannelSuspected' => __( 'Suspected AI', 'llemmy' ),
					'funnelChannelOrganic' => __( 'Organic', 'llemmy' ),
					/* translators: %d: number of days */
					'funnelEstimatedNote'  => __( 'Estimated over the last %d days from the on-site llemmy tag.', 'llemmy' ),

					// Content Studio.
					'opportunities'        => __( 'Content opportunities', 'llemmy' ),
					'noOpportunities'      => __( 'No opportunities yet. Once llemmy has collected enough answers, gaps you can act on will appear here.', 'llemmy' ),
					'visibilityGap'        => __( 'Visibility gap', 'llemmy' ),
					'topicGap'             => __( 'Topic gap', 'llemmy' ),
					'citedIn'              => __( 'cited in', 'llemmy' ),
					'generateBrief'        => __( 'Generate brief', 'llemmy' ),
					'createDraft'          => __( 'Create WordPress draft', 'llemmy' ),
					'tone'                 => __( 'Tone', 'llemmy' ),
					'trackHeading'         => __( 'Track effectiveness (optional)', 'llemmy' ),
					'trackHelp'            => __( 'Attach this to a campaign so llemmy can measure the lift after you publish.', 'llemmy' ),
					'trackNone'            => __( 'Do not track', 'llemmy' ),
					'trackNewCampaign'     => __( 'New campaign...', 'llemmy' ),
					'newCampaignName'      => __( 'New campaign name', 'llemmy' ),
					'draftCreated'         => __( 'Draft created', 'llemmy' ),
					'editInWp'             => __( 'Edit in WordPress', 'llemmy' ),
					'tracked'              => __( 'Tracked in campaign', 'llemmy' ),
					'batchRunning'         => __( 'Drafting top opportunities...', 'llemmy' ),
					'batchDone'            => __( 'Done.', 'llemmy' ),
					'batchStopped'         => __( 'Stopped: your plan or monthly quota was reached.', 'llemmy' ),
					'refresh'              => __( 'Refresh', 'llemmy' ),

					// Free-tier locks + upgrade nudges.
					'upgrade'              => __( 'Upgrade', 'llemmy' ),
					'seePlans'             => __( 'See plans', 'llemmy' ),
					'lockedGenerate'       => __( 'Upgrade to generate content briefs and WordPress drafts.', 'llemmy' ),
					'campaignsLockedTitle' => __( 'Campaigns is a paid feature', 'llemmy' ),
					'campaignsLockedBody'  => __( 'Track whether the content you ship actually moved your AI visibility. Campaigns compares a baseline to the latest data for visibility, share of voice, sentiment and citation rate.', 'llemmy' ),

					// Campaigns.
					'newCampaign'          => __( 'New campaign', 'llemmy' ),
					'createCampaign'       => __( 'Create campaign', 'llemmy' ),
					'noCampaigns'          => __( 'No campaigns yet. Create one to start tracking effectiveness.', 'llemmy' ),
					'campaignsFirst'       => __( 'A campaign is a before-and-after snapshot: name the push you are about to make, ship the content, and llemmy compares your visibility, share of voice and citations against the baseline.', 'llemmy' ),
					'campaignSuggestedName' => __( 'e.g. Q3 AI visibility push', 'llemmy' ),
					'prompts'              => __( 'prompts', 'llemmy' ),
					'onePrompt'            => __( '1 prompt', 'llemmy' ),
					'baseline'             => __( 'Baseline', 'llemmy' ),
					'current'              => __( 'Current', 'llemmy' ),
					'change'               => __( 'Change', 'llemmy' ),
					'citationRate'         => __( 'Citation rate', 'llemmy' ),
					'elapsedDays'          => __( 'Days elapsed', 'llemmy' ),
					'promptsTracked'       => __( 'Prompts tracked', 'llemmy' ),
					'started'              => __( 'Started', 'llemmy' ),
					'openInLlemmy'         => __( 'Open campaign in llemmy', 'llemmy' ),
					'yourContent'          => __( 'Your content for this campaign', 'llemmy' ),
					'noLocalPosts'         => __( 'No drafts or posts on this site are attached to this campaign yet.', 'llemmy' ),
					'selectCampaign'       => __( 'Select a campaign to see its impact.', 'llemmy' ),
					'edit'                 => __( 'Edit', 'llemmy' ),
					'view'                 => __( 'View', 'llemmy' ),
					'created'              => __( 'Created.', 'llemmy' ),
				),
			)
		);
	}
}
