<?php
/**
 * WordPress Abilities API + MCP integration for llemmy.
 *
 * Registers llemmy's GEO primitives as first-class WordPress "abilities" and
 * exposes the safe ones as MCP tools, so an AI agent inside WordPress (the
 * editor assistant, Telex) or an external MCP client (Claude, Cursor, Copilot)
 * can DRIVE Generative Engine Optimization: ask where you're invisible in AI
 * answers, see which of your pages win citations, generate a brief for the gap,
 * and attach it to a campaign.
 *
 * Design principles carried over verbatim from the rest of the plugin:
 *   - Completely INERT on WordPress < 6.9: the whole class no-ops unless the
 *     Abilities API is present, so it can never fatal an older core. This mirrors
 *     how the self-hosted updater is guarded.
 *   - The API key stays server-side. Abilities run in PHP, so this is natural.
 *   - Every read tool preserves reporting integrity: llemmy's own responses carry
 *     sample size (n) and a 95% confidence interval; we pass them through untouched
 *     and never fabricate a bare metric.
 *   - Read tools require `manage_options` (same as the dashboard). Action tools
 *     require `edit_posts` AND the account's generation/campaign entitlement, and
 *     never publish — generation produces a brief, not a live post.
 *
 * @package Llemmy
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class Llemmy_Abilities
 */
class Llemmy_Abilities {

	/**
	 * Ability category slug (namespaces every tool under one group).
	 *
	 * @var string
	 */
	const CATEGORY = 'llemmy';

	/**
	 * Register the Abilities API hooks. No-op unless the Abilities API exists
	 * (WordPress 6.9+ / the wp-abilities feature). Safe on every older core.
	 *
	 * @return void
	 */
	public function register() {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}
		add_action( 'wp_abilities_api_categories_init', array( $this, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
	}

	/**
	 * Register the "llemmy GEO" ability category (guarded — the function name is
	 * only present when the Abilities API is loaded).
	 *
	 * @return void
	 */
	public function register_category() {
		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}
		// The Abilities API is a WordPress 6.9+ feature and this plugin supports 5.8+, so registration
		// is a feature-gated progressive enhancement. The call is made through a variable function name
		// (guarded above) to keep it a genuine no-op on older cores, never a hard 6.9 dependency.
		$register_category = 'wp_register_ability_category';
		$register_category(
			self::CATEGORY,
			array(
				'label'       => __( 'llemmy GEO', 'llemmy' ),
				'description' => __( 'Generative Engine Optimization: measure how AI answers describe your brand, and act on it.', 'llemmy' ),
			)
		);
	}

	/**
	 * Register every llemmy ability. Read tools are open to admins; action tools
	 * additionally require the account's entitlement (checked at execute time).
	 *
	 * @return void
	 */
	public function register_abilities() {
		// ── Read tools (measure) ──────────────────────────────────────────────

		$this->ability(
			'get-visibility',
			__( 'Get AI visibility', 'llemmy' ),
			__( 'Your brand\'s AI visibility, share of voice, sentiment and GEO score across the tracked AI engines. Each headline figure carries its sample size and 95% confidence interval.', 'llemmy' ),
			self::no_input(),
			function () {
				return self::api_result(
					function ( $api ) {
						return $api->stats_overview();
					}
				);
			}
		);

		$this->ability(
			'get-citation-gaps',
			__( 'Get citation gaps', 'llemmy' ),
			__( 'The prompts and topics where your brand is invisible in AI answers and a competitor is named instead — the opportunities to act on first.', 'llemmy' ),
			self::limit_input( __( 'Maximum gaps to return (1-50).', 'llemmy' ), 20 ),
			function ( $input ) {
				$limit = self::clamp_int( isset( $input['limit'] ) ? $input['limit'] : 20, 1, 50, 20 );
				return self::api_result(
					function ( $api ) use ( $limit ) {
						return $api->opportunities( $limit );
					}
				);
			}
		);

		$this->ability(
			'get-cited-pages',
			__( 'Get cited pages', 'llemmy' ),
			__( 'Which of your own pages AI engines cite in answers, separated from the third-party sources that also appear — so you know what content is already winning citations.', 'llemmy' ),
			self::limit_input( __( 'Maximum pages to return (1-50).', 'llemmy' ), 20 ),
			function ( $input ) {
				$limit  = self::clamp_int( isset( $input['limit'] ) ? $input['limit'] : 20, 1, 50, 20 );
				$domain = wp_parse_url( home_url( '/' ), PHP_URL_HOST );
				$domain = is_string( $domain ) ? $domain : '';
				return self::api_result(
					function ( $api ) use ( $limit, $domain ) {
						return $api->stats_citations( $limit, $domain );
					}
				);
			}
		);

		$this->ability(
			'get-ai-traffic',
			__( 'Get AI referral traffic', 'llemmy' ),
			__( 'Human visitors who arrived from AI answers, by engine, over a rolling window — the AI visibility that turned into real traffic on your site.', 'llemmy' ),
			self::window_input(),
			function ( $input ) {
				$window = self::clamp_window( isset( $input['window'] ) ? $input['window'] : 7 );
				return self::api_result(
					function ( $api ) use ( $window ) {
						return $api->tag_summary( $window );
					}
				);
			}
		);

		// Local reads — no API round trip; the plugin owns this data on the site.

		$this->ability(
			'get-crawler-activity',
			__( 'Get AI crawler activity', 'llemmy' ),
			__( 'Which AI crawlers fetched this site\'s pages, split by intent (training, retrieval, agent), verified against published bot IP ranges. A retrieval-bot hit is the leading indicator that an engine may cite the page.', 'llemmy' ),
			self::days_input(),
			function ( $input ) {
				$days = self::clamp_int( isset( $input['days'] ) ? $input['days'] : 7, 1, 90, 7 );
				if ( ! class_exists( 'Llemmy_Crawlers' ) ) {
					return new WP_Error( 'llemmy_unavailable', __( 'Crawler telemetry is unavailable.', 'llemmy' ) );
				}
				return Llemmy_Crawlers::summary( $days );
			}
		);

		$this->ability(
			'get-content-freshness',
			__( 'Get content freshness', 'llemmy' ),
			__( 'Your published pages ranked by staleness (oldest modified first), with an age bucket for each. AI engines favour fresh, recently-updated sources, so this is the refresh queue.', 'llemmy' ),
			self::limit_input( __( 'Maximum pages to return (1-50).', 'llemmy' ), 20 ),
			function ( $input ) {
				$limit = self::clamp_int( isset( $input['limit'] ) ? $input['limit'] : 20, 1, 50, 20 );
				if ( ! class_exists( 'Llemmy_Content_Studio' ) ) {
					return new WP_Error( 'llemmy_unavailable', __( 'Content freshness is unavailable.', 'llemmy' ) );
				}
				return array( 'items' => Llemmy_Content_Studio::freshness_items( $limit ) );
			}
		);

		// ── Action tools (act) — gated on capability AND entitlement; draft-only ─

		$this->ability(
			'generate-brief',
			__( 'Generate a content brief', 'llemmy' ),
			__( 'Generate a GEO-optimized content brief for a title, topic or URL — an outline built to win AI citations. Produces a brief for a human to act on; it does not publish anything.', 'llemmy' ),
			array(
				'type'                 => 'object',
				'properties'           => array(
					'title'    => array(
						'type'        => 'string',
						'description' => __( 'Working title or headline for the piece.', 'llemmy' ),
					),
					'topic'    => array(
						'type'        => 'string',
						'description' => __( 'Topic or question the content should answer.', 'llemmy' ),
					),
					'url'      => array(
						'type'        => 'string',
						'description' => __( 'An existing URL to base the brief on (optional).', 'llemmy' ),
					),
					'keywords' => array(
						'type'        => 'array',
						'items'       => array( 'type' => 'string' ),
						'description' => __( 'Optional keywords to weave in.', 'llemmy' ),
					),
					'tone'     => array(
						'type'        => 'string',
						'description' => __( 'Optional tone (e.g. authoritative, friendly).', 'llemmy' ),
					),
				),
				'additionalProperties' => false,
			),
			function ( $input ) {
				if ( ! Llemmy_Entitlements::can_generate() ) {
					return new WP_Error( 'llemmy_locked', __( 'Content generation is a paid feature. Upgrade your llemmy plan to generate briefs.', 'llemmy' ) );
				}
				$args = array();
				foreach ( array( 'title', 'topic', 'url', 'tone' ) as $k ) {
					if ( ! empty( $input[ $k ] ) && is_string( $input[ $k ] ) ) {
						$args[ $k ] = sanitize_text_field( $input[ $k ] );
					}
				}
				if ( ! empty( $input['keywords'] ) && is_array( $input['keywords'] ) ) {
					$args['keywords'] = array_values( array_filter( array_map( 'sanitize_text_field', $input['keywords'] ) ) );
				}
				if ( empty( $args['title'] ) && empty( $args['topic'] ) && empty( $args['url'] ) ) {
					return new WP_Error( 'llemmy_bad_input', __( 'Provide at least a title, topic or url.', 'llemmy' ) );
				}
				return self::api_result(
					function ( $api ) use ( $args ) {
						return $api->content_brief( $args );
					}
				);
			},
			'write'
		);

		$this->ability(
			'track-campaign',
			__( 'Track a content campaign', 'llemmy' ),
			__( 'Create a llemmy campaign to measure whether a piece of content moved your AI visibility against a day-0 baseline, optionally seeding it with a prompt to track. Does not publish content.', 'llemmy' ),
			array(
				'type'                 => 'object',
				'properties'           => array(
					'name'            => array(
						'type'        => 'string',
						'description' => __( 'Campaign name (required).', 'llemmy' ),
					),
					'description'     => array(
						'type'        => 'string',
						'description' => __( 'Optional description of what you shipped.', 'llemmy' ),
					),
					'prompt_template' => array(
						'type'        => 'string',
						'description' => __( 'Optional prompt to track for this campaign (e.g. "best CRM for startups").', 'llemmy' ),
					),
				),
				'required'             => array( 'name' ),
				'additionalProperties' => false,
			),
			function ( $input ) {
				if ( ! Llemmy_Entitlements::can_campaigns() ) {
					return new WP_Error( 'llemmy_locked', __( 'Campaigns is a paid feature. Upgrade your llemmy plan to track effectiveness.', 'llemmy' ) );
				}
				$name = isset( $input['name'] ) ? sanitize_text_field( $input['name'] ) : '';
				if ( '' === $name ) {
					return new WP_Error( 'llemmy_bad_input', __( 'A campaign name is required.', 'llemmy' ) );
				}
				$description = isset( $input['description'] ) ? sanitize_textarea_field( $input['description'] ) : '';
				$template    = isset( $input['prompt_template'] ) ? sanitize_text_field( $input['prompt_template'] ) : '';

				if ( ! Llemmy_Settings::has_api_key() ) {
					return new WP_Error( 'llemmy_not_connected', __( 'Connect this site to llemmy first (Settings → llemmy).', 'llemmy' ) );
				}
				$api = new Llemmy_Api();

				$prompt_ids = array();
				if ( '' !== $template ) {
					list( $prompt, $perr ) = $api->create_prompt( $template );
					if ( '' === $perr && is_array( $prompt ) && ! empty( $prompt['id'] ) ) {
						$prompt_ids[] = (string) $prompt['id'];
					}
				}
				$campaign_args = array( 'name' => $name );
				if ( '' !== $description ) {
					$campaign_args['description'] = $description;
				}
				if ( ! empty( $prompt_ids ) ) {
					$campaign_args['promptIds'] = $prompt_ids;
				}
				list( $data, $error ) = $api->create_campaign( $campaign_args );
				if ( '' !== $error ) {
					return new WP_Error( 'llemmy_api_error', $error );
				}
				return is_array( $data ) ? $data : array();
			},
			'write'
		);
	}

	/**
	 * Register one ability with llemmy's common defaults + MCP tool exposure.
	 *
	 * @param string   $name        Ability name (appended to the llemmy/ namespace).
	 * @param string   $label       Human label.
	 * @param string   $description Human description (also the tool description an agent reads).
	 * @param array    $input       JSON-schema for the input.
	 * @param callable $execute     Execute callback ( $input ) => array|WP_Error.
	 * @param string   $perm        'read' (manage_options) or 'write' (edit_posts). Default 'read'.
	 * @return void
	 */
	private function ability( $name, $label, $description, $input, $execute, $perm = 'read' ) {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}
		$cap = ( 'write' === $perm ) ? 'edit_posts' : 'manage_options';
		// Invoked through a variable function name — see register_category(): the Abilities API is a
		// WordPress 6.9+ feature and this plugin supports 5.8+, so the registration stays a no-op there.
		$register = 'wp_register_ability';
		$register(
			'llemmy/' . $name,
			array(
				'label'               => $label,
				'description'         => $description,
				'category'            => self::CATEGORY,
				'input_schema'        => $input,
				'output_schema'       => array( 'type' => 'object' ),
				'execute_callback'    => $execute,
				'permission_callback' => function () use ( $cap ) {
					return current_user_can( $cap );
				},
				// Expose the ability to MCP clients as a callable tool.
				'meta'                => array(
					'mcp' => array(
						'public' => true,
						'type'   => 'tool',
					),
				),
			)
		);
	}

	/**
	 * Run a Llemmy_Api call, returning its data array or a WP_Error an agent can read.
	 * Requires the site to be connected (has an API key).
	 *
	 * @param callable $call function ( Llemmy_Api $api ) => array( $data, $error ).
	 * @return array|WP_Error
	 */
	private static function api_result( callable $call ) {
		if ( ! Llemmy_Settings::has_api_key() ) {
			return new WP_Error( 'llemmy_not_connected', __( 'Connect this site to llemmy first (Settings → llemmy).', 'llemmy' ) );
		}
		$api                  = new Llemmy_Api();
		list( $data, $error ) = $call( $api );
		if ( '' !== $error ) {
			return new WP_Error( 'llemmy_api_error', $error );
		}
		return is_array( $data ) ? $data : array();
	}

	/**
	 * An empty (no-argument) input schema.
	 *
	 * @return array
	 */
	private static function no_input() {
		return array(
			'type'                 => 'object',
			'properties'           => (object) array(),
			'additionalProperties' => false,
		);
	}

	/**
	 * A single-integer `limit` input schema.
	 *
	 * @param string $desc    Field description.
	 * @param int    $default Default value.
	 * @return array
	 */
	private static function limit_input( $desc, $default ) {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'limit' => array(
					'type'        => 'integer',
					'description' => $desc,
					'default'     => (int) $default,
				),
			),
			'additionalProperties' => false,
		);
	}

	/**
	 * A `window` (days) input schema for windowed rollups.
	 *
	 * @return array
	 */
	private static function window_input() {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'window' => array(
					'type'        => 'integer',
					'enum'        => array( 7, 14, 28, 90 ),
					'description' => __( 'Rolling window in days (7, 14, 28 or 90).', 'llemmy' ),
					'default'     => 7,
				),
			),
			'additionalProperties' => false,
		);
	}

	/**
	 * A `days` input schema for the local crawler summary.
	 *
	 * @return array
	 */
	private static function days_input() {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'days' => array(
					'type'        => 'integer',
					'description' => __( 'Look-back window in days (1-90).', 'llemmy' ),
					'default'     => 7,
				),
			),
			'additionalProperties' => false,
		);
	}

	/**
	 * Clamp an integer to [min,max], falling back to a default on non-numeric input.
	 *
	 * @param mixed $v   Value.
	 * @param int   $min Minimum.
	 * @param int   $max Maximum.
	 * @param int   $def Default.
	 * @return int
	 */
	private static function clamp_int( $v, $min, $max, $def ) {
		if ( ! is_numeric( $v ) ) {
			return $def;
		}
		$v = (int) $v;
		if ( $v < $min ) {
			return $min;
		}
		if ( $v > $max ) {
			return $max;
		}
		return $v;
	}

	/**
	 * Clamp a window to the allowed set {7,14,28,90}.
	 *
	 * @param mixed $v Value.
	 * @return int
	 */
	private static function clamp_window( $v ) {
		$v = is_numeric( $v ) ? (int) $v : 7;
		return in_array( $v, array( 7, 14, 28, 90 ), true ) ? $v : 7;
	}
}
