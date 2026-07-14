<?php
/**
 * "llemmy: Content brief" meta box on post + page edit screens.
 *
 * Renders a Generate button + tone select. On click, admin.js posts to the
 * generate_brief AJAX handler, which proxies POST /api/v2/content/brief. The
 * returned markdown is rendered (escaped) with a Copy button.
 *
 * v1 is display + copy only: it never auto-inserts into the post.
 *
 * @package Llemmy
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class Llemmy_Metabox
 */
class Llemmy_Metabox {

	/**
	 * Register the meta box on post + page screens.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'add_meta_boxes', array( $this, 'add_meta_box' ) );
	}

	/**
	 * Add the meta box to the desired post types.
	 *
	 * @return void
	 */
	public function add_meta_box() {
		// Only for users who can edit posts.
		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}

		$screens = array( 'post', 'page' );
		foreach ( $screens as $screen ) {
			add_meta_box(
				'llemmy_content_brief',
				esc_html__( 'llemmy: Content brief', 'llemmy' ),
				array( $this, 'render' ),
				$screen,
				'side',
				'default'
			);
		}
	}

	/**
	 * Render the meta box contents.
	 *
	 * @param WP_Post $post The post being edited.
	 * @return void
	 */
	public function render( $post ) {
		$connected = Llemmy_Settings::has_api_key() && '' !== Llemmy_Settings::get_project_id();
		$base_url  = Llemmy_Settings::get_base_url();

		if ( ! $connected ) {
			printf(
				'<p>%s</p>',
				esc_html__( 'Connect this site to llemmy in the llemmy settings to generate content briefs.', 'llemmy' )
			);
			return;
		}

		// Generating a brief is a paid feature: on the free plan show an
		// upgrade nudge instead of a button that would 403.
		if ( ! Llemmy_Entitlements::can_generate() ) {
			$pricing_url = $base_url . '/pricing';
			echo '<p class="description">' . esc_html__( 'Content briefs are a paid feature.', 'llemmy' ) . '</p>';
			printf(
				'<p><a class="button button-primary" href="%s" target="_blank" rel="noopener">%s</a></p>',
				esc_url( $pricing_url ),
				esc_html__( 'Upgrade to generate', 'llemmy' )
			);
			return;
		}
		?>
		<div class="llemmy-brief-box" data-post-id="<?php echo esc_attr( (string) $post->ID ); ?>">
			<p class="description">
				<?php echo esc_html__( 'Generate a GEO content brief for this page, grounded in the questions AI is actually asked about your brand.', 'llemmy' ); ?>
			</p>

			<p>
				<label for="llemmy-brief-tone"><strong><?php echo esc_html__( 'Tone', 'llemmy' ); ?></strong></label><br />
				<select id="llemmy-brief-tone" class="widefat">
					<option value="neutral"><?php echo esc_html__( 'Neutral', 'llemmy' ); ?></option>
					<option value="professional"><?php echo esc_html__( 'Professional', 'llemmy' ); ?></option>
					<option value="friendly"><?php echo esc_html__( 'Friendly', 'llemmy' ); ?></option>
					<option value="authoritative"><?php echo esc_html__( 'Authoritative', 'llemmy' ); ?></option>
					<option value="conversational"><?php echo esc_html__( 'Conversational', 'llemmy' ); ?></option>
				</select>
			</p>

			<p>
				<button type="button" class="button button-primary" id="llemmy-generate-brief">
					<?php echo esc_html__( 'Generate brief', 'llemmy' ); ?>
				</button>
				<span class="spinner llemmy-brief-spinner" style="float:none;"></span>
			</p>

			<div class="llemmy-brief-status" id="llemmy-brief-status" aria-live="polite"></div>

			<div class="llemmy-brief-result" id="llemmy-brief-result" hidden>
				<p>
					<button type="button" class="button button-small" id="llemmy-copy-brief">
						<?php echo esc_html__( 'Copy', 'llemmy' ); ?>
					</button>
				</p>
				<div class="llemmy-brief-markdown" id="llemmy-brief-markdown"></div>
			</div>

			<p class="description llemmy-brief-footnote">
				<?php echo esc_html__( 'The brief is shown here for you to copy. It is never inserted into your post automatically.', 'llemmy' ); ?>
			</p>
		</div>
		<?php
	}
}
