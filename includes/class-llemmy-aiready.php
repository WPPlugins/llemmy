<?php
/**
 * AI readiness generators: JSON-LD schema, robots.txt AI-crawler rules,
 * and an /llms.txt overview of the site.
 *
 * Three independently toggleable features (settings live in the
 * llemmy_settings option array; see Llemmy_Settings):
 *
 *  - Schema: Organization JSON-LD on the front page and Article JSON-LD
 *    (headline, datePublished, dateModified, author, publisher) on single
 *    posts and pages. When an SEO plugin that already emits schema is
 *    detected (Yoast SEO, Rank Math, All in One SEO, SEOPress), the default
 *    flips to OFF so pages never carry duplicate markup.
 *  - robots.txt: appends explicit Allow rules for the major AI crawlers to
 *    the WordPress-generated robots.txt (the filter never runs when a
 *    physical robots.txt file exists), plus a Sitemap line when missing.
 *  - llms.txt: serves /llms.txt as plain-text markdown per the llms.txt
 *    convention: site name, tagline, key pages and recent posts. The body is
 *    cached in a transient (~12h) and invalidated on post save.
 *
 * Rewrite rules are flushed only on activation (when llms.txt is enabled)
 * and when the llms.txt toggle changes, via a deferred flag consumed on
 * wp_loaded. Never on every load.
 *
 * @package Llemmy
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class Llemmy_AIReady
 */
class Llemmy_AIReady {

	/**
	 * Query var that marks an /llms.txt request.
	 *
	 * @var string
	 */
	const LLMS_QUERY_VAR = 'llemmy_llms_txt';

	/**
	 * Transient key caching the generated llms.txt body (~12h).
	 *
	 * @var string
	 */
	const LLMS_TRANSIENT = 'llemmy_llms_txt';

	/**
	 * Option flag: 1 when rewrite rules should be flushed on the next load.
	 *
	 * @var string
	 */
	const FLUSH_FLAG = 'llemmy_aiready_flush';

	/**
	 * The major AI crawlers explicitly welcomed in robots.txt.
	 *
	 * @var array
	 */
	const AI_CRAWLERS = array(
		'GPTBot',
		'OAI-SearchBot',
		'ChatGPT-User',
		'ClaudeBot',
		'anthropic-ai',
		'PerplexityBot',
		'Google-Extended',
		'Applebot-Extended',
		'CCBot',
		'Bytespider',
	);

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'wp_head', array( $this, 'output_schema' ), 8 );
		add_filter( 'robots_txt', array( $this, 'filter_robots' ), 99, 2 );

		add_action( 'init', array( $this, 'register_llms_rewrite' ) );
		add_filter( 'query_vars', array( $this, 'register_query_var' ) );
		add_action( 'template_redirect', array( $this, 'maybe_serve_llms' ), 0 );
		add_action( 'wp_loaded', array( $this, 'maybe_flush_rewrites' ) );

		add_action( 'save_post', array( $this, 'invalidate_llms_cache' ) );
		add_action( 'deleted_post', array( $this, 'invalidate_llms_cache' ) );
	}

	/*
	 * ------------------------------------------------------------------
	 *  Feature state
	 * ------------------------------------------------------------------
	 */

	/**
	 * Display name of an active SEO plugin that already emits schema,
	 * or '' when none is detected.
	 *
	 * @return string
	 */
	public static function seo_plugin_name() {
		if ( defined( 'WPSEO_VERSION' ) ) {
			return 'Yoast SEO';
		}
		if ( class_exists( 'RankMath' ) ) {
			return 'Rank Math';
		}
		if ( defined( 'AIOSEO_VERSION' ) ) {
			return 'All in One SEO';
		}
		if ( defined( 'SEOPRESS_VERSION' ) ) {
			return 'SEOPress';
		}
		return '';
	}

	/**
	 * Is schema output enabled?
	 *
	 * Tri-state: until the admin explicitly saves the toggle, the default is
	 * ON, unless an SEO plugin that already emits schema is active, in which
	 * case the default is OFF (duplicate markup helps no one).
	 *
	 * @return bool
	 */
	public static function schema_enabled() {
		$stored = Llemmy_Settings::get( 'aiready_schema', null );
		if ( null === $stored ) {
			return '' === self::seo_plugin_name();
		}
		return (bool) $stored;
	}

	/**
	 * Is the robots.txt AI-crawler block enabled? Default on.
	 *
	 * @return bool
	 */
	public static function robots_enabled() {
		return (bool) Llemmy_Settings::get( 'aiready_robots', true );
	}

	/**
	 * Is /llms.txt enabled? Default off until the admin turns it on.
	 *
	 * @return bool
	 */
	public static function llms_enabled() {
		return (bool) Llemmy_Settings::get( 'aiready_llms', false );
	}

	/**
	 * Does a physical robots.txt file exist? When it does, the server serves
	 * it directly and the robots_txt filter never runs.
	 *
	 * @return bool
	 */
	public static function physical_robots_exists() {
		return file_exists( ABSPATH . 'robots.txt' );
	}

	/**
	 * Does a physical llms.txt file exist? When it does, the server serves it
	 * before WordPress routing, so the generated one is never reached.
	 *
	 * @return bool
	 */
	public static function physical_llms_exists() {
		return file_exists( ABSPATH . 'llms.txt' );
	}

	/**
	 * Schedule a rewrite flush for the next page load. Called on activation
	 * (when llms.txt is enabled) and when the llms.txt toggle changes.
	 *
	 * @return void
	 */
	public static function schedule_rewrite_flush() {
		update_option( self::FLUSH_FLAG, 1, false );
	}

	/**
	 * Consume the deferred flush flag after all init-time rewrite rules are
	 * registered. Never flushes without the flag.
	 *
	 * @return void
	 */
	public function maybe_flush_rewrites() {
		if ( ! get_option( self::FLUSH_FLAG ) ) {
			return;
		}
		delete_option( self::FLUSH_FLAG );
		flush_rewrite_rules( false );
	}

	/*
	 * ------------------------------------------------------------------
	 *  JSON-LD schema
	 * ------------------------------------------------------------------
	 */

	/**
	 * Print one JSON-LD block in wp_head: Organization on the front page,
	 * Article on single posts/pages. Never more than one script tag.
	 *
	 * @return void
	 */
	public function output_schema() {
		if ( ! self::schema_enabled() ) {
			return;
		}

		$nodes = array();
		if ( is_front_page() ) {
			$nodes[] = $this->organization_node();
		} elseif ( is_singular( array( 'post', 'page' ) ) ) {
			$article = $this->article_node();
			if ( null !== $article ) {
				$nodes[] = $article;
			}
		}

		if ( empty( $nodes ) ) {
			return;
		}

		$data = ( 1 === count( $nodes ) )
			? array_merge( array( '@context' => 'https://schema.org' ), $nodes[0] )
			: array(
				'@context' => 'https://schema.org',
				'@graph'   => $nodes,
			);

		// wp_json_encode escapes forward slashes, so "</script>" cannot occur.
		echo '<script type="application/ld+json" id="llemmy-jsonld">' . wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP ) . '</script>' . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_json_encode() produces safe JSON; HTML-escaping would corrupt the JSON-LD.
	}

	/**
	 * Build the Organization node: site name, url, and the site icon when set.
	 *
	 * @return array
	 */
	private function organization_node() {
		$node = array(
			'@type' => 'Organization',
			'name'  => wp_strip_all_tags( get_bloginfo( 'name' ) ),
			'url'   => home_url( '/' ),
		);

		$icon = get_site_icon_url( 512 );
		if ( $icon ) {
			$node['logo'] = $icon;
		}

		return $node;
	}

	/**
	 * Build the Article node for the queried single post/page.
	 *
	 * @return array|null Null when the queried object is not a post.
	 */
	private function article_node() {
		$post = get_queried_object();
		if ( ! $post instanceof WP_Post ) {
			return null;
		}

		$node = array(
			'@type'            => 'Article',
			'headline'         => wp_strip_all_tags( get_the_title( $post ) ),
			'datePublished'    => get_the_date( DATE_W3C, $post ),
			'dateModified'     => get_the_modified_date( DATE_W3C, $post ),
			'mainEntityOfPage' => get_permalink( $post ),
			'publisher'        => $this->organization_node(),
		);

		$author = get_the_author_meta( 'display_name', (int) $post->post_author );
		if ( is_string( $author ) && '' !== $author ) {
			$node['author'] = array(
				'@type' => 'Person',
				'name'  => $author,
			);
		}

		return $node;
	}

	/*
	 * ------------------------------------------------------------------
	 *  robots.txt
	 * ------------------------------------------------------------------
	 */

	/**
	 * Append the AI-crawler Allow block (and a Sitemap line when missing) to
	 * the WordPress-generated robots.txt. Runs late (99) so the core sitemap
	 * line is already present. Sites that discourage search engines are left
	 * untouched.
	 *
	 * @param string $output    The robots.txt content so far.
	 * @param string $is_public Whether the site is public ('1') or not ('0').
	 * @return string
	 */
	public function filter_robots( $output, $is_public ) {
		if ( ! self::robots_enabled() ) {
			return $output;
		}
		if ( '0' === (string) $is_public ) {
			return $output;
		}

		$output = rtrim( (string) $output ) . "\n\n";

		// Neutral comment: no plugin attribution in public output (guideline 10).
		$lines = array( '# Explicitly allow AI crawlers' );
		foreach ( self::AI_CRAWLERS as $agent ) {
			$lines[] = 'User-agent: ' . $agent;
		}
		$lines[] = 'Allow: /';

		$output .= implode( "\n", $lines ) . "\n";

		if ( false === stripos( $output, 'sitemap:' ) ) {
			$output .= "\nSitemap: " . home_url( '/wp-sitemap.xml' ) . "\n";
		}

		return $output;
	}

	/*
	 * ------------------------------------------------------------------
	 *  llms.txt
	 * ------------------------------------------------------------------
	 */

	/**
	 * Register the /llms.txt rewrite rule (only while the feature is on, so a
	 * flush while it is off drops the rule).
	 *
	 * @return void
	 */
	public function register_llms_rewrite() {
		if ( ! self::llms_enabled() ) {
			return;
		}
		add_rewrite_rule( '^llms\.txt$', 'index.php?' . self::LLMS_QUERY_VAR . '=1', 'top' );
	}

	/**
	 * Register the query var used by the rewrite rule.
	 *
	 * @param array $vars Public query vars.
	 * @return array
	 */
	public function register_query_var( $vars ) {
		$vars[] = self::LLMS_QUERY_VAR;
		return $vars;
	}

	/**
	 * Serve /llms.txt as text/plain markdown, from the transient cache when
	 * warm. When the feature was toggled off but a stale rewrite rule still
	 * matches, behave like a 404.
	 *
	 * @return void
	 */
	public function maybe_serve_llms() {
		if ( '1' !== get_query_var( self::LLMS_QUERY_VAR ) ) {
			return;
		}

		if ( ! self::llms_enabled() ) {
			global $wp_query;
			$wp_query->set_404();
			status_header( 404 );
			return;
		}

		$body = get_transient( self::LLMS_TRANSIENT );
		if ( ! is_string( $body ) || '' === $body ) {
			$body = $this->build_llms_body();
			set_transient( self::LLMS_TRANSIENT, $body, 12 * HOUR_IN_SECONDS );
		}

		header( 'Content-Type: text/plain; charset=' . get_option( 'blog_charset' ) );
		header( 'X-Content-Type-Options: nosniff' );
		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- text/plain markdown; every field is sanitized in build_llms_body(), and HTML-escaping plain text would corrupt it.
		exit;
	}

	/**
	 * Drop the cached llms.txt body when content changes.
	 *
	 * @return void
	 */
	public function invalidate_llms_cache() {
		delete_transient( self::LLMS_TRANSIENT );
	}

	/**
	 * Build the llms.txt markdown body: site name, tagline, up to 10 key
	 * pages (front page first, then published pages by menu order) and up to
	 * 20 recent posts with a one-line summary and last-updated date.
	 *
	 * @return string
	 */
	private function build_llms_body() {
		$name    = self::md_text( get_bloginfo( 'name' ) );
		$tagline = self::md_text( get_bloginfo( 'description' ) );

		$lines = array( '# ' . $name );
		if ( '' !== $tagline ) {
			$lines[] = '';
			$lines[] = '> ' . $tagline;
		}

		// Key pages: the front page, then published pages by menu order.
		$page_lines   = array();
		$page_lines[] = '- [' . ( '' !== $name ? $name : 'Home' ) . '](' . esc_url_raw( home_url( '/' ) ) . ')';

		$front_id = (int) get_option( 'page_on_front' );
		$pages    = get_posts(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'has_password' => false,
				'numberposts' => 11,
				'orderby'     => 'menu_order title',
				'order'       => 'ASC',
			)
		);
		foreach ( $pages as $page ) {
			// The front page is already listed first; cap the section at ~10.
			if ( (int) $page->ID === $front_id || count( $page_lines ) > 10 ) {
				continue;
			}
			$line = '- [' . self::md_text( get_the_title( $page ) ) . '](' . esc_url_raw( (string) get_permalink( $page ) ) . ')';
			$one  = self::one_liner( $page );
			if ( '' !== $one ) {
				$line .= ': ' . $one;
			}
			$page_lines[] = $line;
		}

		$lines[] = '';
		$lines[] = '## Pages';
		$lines[] = '';
		$lines   = array_merge( $lines, $page_lines );

		// Recent posts, newest first.
		$posts = get_posts(
			array(
				'post_type'    => 'post',
				'post_status'  => 'publish',
				'has_password' => false,
				'numberposts'  => 20,
			)
		);
		if ( ! empty( $posts ) ) {
			$lines[] = '';
			$lines[] = '## Recent posts';
			$lines[] = '';
			foreach ( $posts as $post ) {
				$line = '- [' . self::md_text( get_the_title( $post ) ) . '](' . esc_url_raw( (string) get_permalink( $post ) ) . ')';
				$one  = self::one_liner( $post );
				if ( '' !== $one ) {
					$line .= ': ' . $one;
				}
				$line   .= ', updated ' . get_the_modified_date( 'Y-m-d', $post );
				$lines[] = $line;
			}
		}

		return implode( "\n", $lines ) . "\n";
	}

	/**
	 * Sanitize a string for use inside markdown: strip tags and shortcodes,
	 * decode entities, drop square brackets, collapse whitespace.
	 *
	 * @param string $text Raw text.
	 * @return string
	 */
	private static function md_text( $text ) {
		$text = wp_strip_all_tags( strip_shortcodes( (string) $text ) );
		$text = wp_specialchars_decode( $text, ENT_QUOTES );
		$text = str_replace( array( '[', ']' ), '', $text );
		$text = preg_replace( '/\s+/', ' ', $text );
		return trim( (string) $text );
	}

	/**
	 * A one-line summary for a post: its excerpt when set, otherwise the
	 * first ~20 words of its content.
	 *
	 * @param WP_Post $post The post.
	 * @return string
	 */
	private static function one_liner( $post ) {
		$text = ( '' !== trim( (string) $post->post_excerpt ) ) ? $post->post_excerpt : $post->post_content;
		$text = self::md_text( $text );
		if ( '' === $text ) {
			return '';
		}
		return wp_trim_words( $text, 20, '...' );
	}
}
