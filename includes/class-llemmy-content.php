<?php
/**
 * Content pipeline helper for the llemmy plugin.
 *
 * Owns the shared logic behind Content Studio:
 *   - converting a markdown brief into safe WordPress post HTML (block markup),
 *   - the post-meta keys that link a draft to a llemmy campaign / prompt,
 *   - the publish -> annotation loop (transition_post_status), which tells
 *     llemmy when the tracked content actually shipped.
 *
 * Drafts are always created with post_status 'draft'. Nothing is ever
 * published automatically; publishing is a separate human action.
 *
 * @package Llemmy
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class Llemmy_Content
 */
class Llemmy_Content {

	/**
	 * Post meta: the llemmy campaign id a draft is tracked against.
	 *
	 * @var string
	 */
	const META_CAMPAIGN = '_llemmy_campaign_id';

	/**
	 * Post meta: the llemmy prompt id that tracks this draft's topic.
	 *
	 * @var string
	 */
	const META_PROMPT = '_llemmy_prompt_id';

	/**
	 * Post meta: guard flag so the publish annotation fires exactly once.
	 *
	 * @var string
	 */
	const META_ANNOUNCED = '_llemmy_published_annotated';

	/**
	 * Register the publish hook.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'transition_post_status', array( $this, 'on_transition' ), 10, 3 );
	}

	/**
	 * Convert a markdown brief into safe WordPress post HTML.
	 *
	 * The conversion is intentionally minimal (headings, bold, unordered lists,
	 * paragraphs) and mirrors the client-side renderMarkdown so what the editor
	 * previews matches what lands in the draft. Plain HTML is emitted rather
	 * than Gutenberg block comments, because wp_kses_post strips HTML comments;
	 * the block editor parses raw h/p/ul markup into blocks on load. The result
	 * is always passed through wp_kses_post, so no untrusted HTML survives.
	 *
	 * @param string $markdown Raw markdown from the llemmy brief.
	 * @return string Safe post HTML.
	 */
	public static function markdown_to_blocks( $markdown ) {
		$lines   = preg_split( '/\r\n|\r|\n/', (string) $markdown );
		$blocks  = array();
		$in_list = false;
		$items   = array();

		$flush_list = function () use ( &$blocks, &$in_list, &$items ) {
			if ( $in_list && ! empty( $items ) ) {
				$li = '';
				foreach ( $items as $item ) {
					$li .= '<li>' . $item . '</li>';
				}
				$blocks[] = '<ul>' . $li . '</ul>';
			}
			$in_list = false;
			$items   = array();
		};

		foreach ( (array) $lines as $raw ) {
			$line = rtrim( (string) $raw );

			// Heading: #..###### text.
			if ( preg_match( '/^(#{1,6})\s+(.*)$/', $line, $m ) ) {
				$flush_list();
				$level    = min( 6, strlen( $m[1] ) );
				$text     = self::inline( $m[2] );
				$blocks[] = "<h{$level}>{$text}</h{$level}>";
				continue;
			}

			// Unordered list item: - text or * text.
			if ( preg_match( '/^[-*]\s+(.*)$/', $line, $m ) ) {
				if ( ! $in_list ) {
					$in_list = true;
					$items   = array();
				}
				$items[] = self::inline( $m[1] );
				continue;
			}

			$flush_list();

			// Blank line: paragraph break, nothing to emit.
			if ( '' === trim( $line ) ) {
				continue;
			}

			$text     = self::inline( $line );
			$blocks[] = "<p>{$text}</p>";
		}

		$flush_list();

		$html = implode( "\n\n", $blocks );

		// Final safety net: only allow the small set of tags wp_kses_post permits.
		return wp_kses_post( $html );
	}

	/**
	 * Escape a line, then apply the only inline markdown we support (bold).
	 *
	 * Escaping happens first so brief text can never inject markup; the
	 * <strong> tags are added afterwards on the already-escaped string.
	 *
	 * @param string $text Raw line text.
	 * @return string Escaped HTML with **bold** turned into <strong>.
	 */
	private static function inline( $text ) {
		$escaped = esc_html( (string) $text );
		$escaped = preg_replace( '/\*\*([^*]+)\*\*/', '<strong>$1</strong>', $escaped );
		return $escaped;
	}

	/**
	 * Fire a "content published" annotation to llemmy exactly once when a
	 * campaign-linked post transitions to publish.
	 *
	 * @param string  $new_status New post status.
	 * @param string  $old_status Old post status.
	 * @param WP_Post $post       The post object.
	 * @return void
	 */
	public function on_transition( $new_status, $old_status, $post ) {
		if ( 'publish' !== $new_status || 'publish' === $old_status ) {
			return;
		}
		if ( ! ( $post instanceof WP_Post ) ) {
			return;
		}

		$campaign_id = get_post_meta( $post->ID, self::META_CAMPAIGN, true );
		$campaign_id = is_string( $campaign_id ) ? trim( $campaign_id ) : '';
		if ( '' === $campaign_id ) {
			return; // Not a tracked draft.
		}

		// Fire once. The guard is set before the call so a slow/failed request
		// cannot cause a duplicate on a later transition.
		if ( get_post_meta( $post->ID, self::META_ANNOUNCED, true ) ) {
			return;
		}
		update_post_meta( $post->ID, self::META_ANNOUNCED, 1 );

		$api = new Llemmy_Api();
		if ( ! $api->is_connected() ) {
			return;
		}

		$title = get_the_title( $post->ID );
		$title = is_string( $title ) ? wp_strip_all_tags( $title ) : '';
		if ( '' === $title ) {
			$title = __( '(untitled)', 'llemmy' );
		}

		$label = sprintf(
			/* translators: %s: post title */
			__( 'Published: %s', 'llemmy' ),
			$title
		);

		$permalink = get_permalink( $post->ID );

		$api->create_annotation(
			array(
				'scope'   => 'campaign',
				'scopeId' => $campaign_id,
				'kind'    => 'content_published',
				'label'   => $label,
				'note'    => $permalink ? (string) $permalink : '',
				'date'    => gmdate( 'c' ),
			)
		);
	}

	/**
	 * Find the WordPress drafts/posts this site created against a campaign.
	 *
	 * @param string $campaign_id llemmy campaign id.
	 * @param int    $limit       Max posts to return.
	 * @return array List of { id, title, status, edit_url, view_url }.
	 */
	public static function posts_for_campaign( $campaign_id, $limit = 50 ) {
		$campaign_id = trim( (string) $campaign_id );
		if ( '' === $campaign_id ) {
			return array();
		}

		$query = new WP_Query(
			array(
				'post_type'        => array( 'post', 'page' ),
				'post_status'      => array( 'draft', 'pending', 'future', 'publish', 'private' ),
				'posts_per_page'   => (int) $limit,
				'no_found_rows'    => true,
				'suppress_filters' => false,
				'meta_query'       => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'   => self::META_CAMPAIGN,
						'value' => $campaign_id,
					),
				),
			)
		);

		$out = array();
		foreach ( $query->posts as $post ) {
			if ( ! current_user_can( 'edit_post', $post->ID ) ) {
				continue;
			}
			$edit  = get_edit_post_link( $post->ID, 'raw' );
			$view  = get_permalink( $post->ID );
			$out[] = array(
				'id'       => (int) $post->ID,
				'title'    => wp_strip_all_tags( get_the_title( $post->ID ) ),
				'status'   => get_post_status( $post->ID ),
				'edit_url' => $edit ? (string) $edit : '',
				'view_url' => ( 'publish' === get_post_status( $post->ID ) && $view ) ? (string) $view : '',
			);
		}
		return $out;
	}
}
