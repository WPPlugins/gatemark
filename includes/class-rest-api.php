<?php
/**
 * WordPress REST API Endpoints for LLM Full Control (`/wp-json/wp-llm/v1/*`).
 *
 * @package WP_LLM_Full_Control
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WP_LLM_REST_API {

	/**
	 * Settings instance.
	 *
	 * @var WP_LLM_Settings
	 */
	private $settings;

	/**
	 * Markdown converter instance.
	 *
	 * @var WP_LLM_Markdown_Converter
	 */
	private $converter;

	/**
	 * llms.txt generator instance.
	 *
	 * @var WP_LLM_Txt_Generator
	 */
	private $llms_txt;

	/**
	 * Bot tracker instance.
	 *
	 * @var WP_LLM_Bot_Tracker|null
	 */
	private $tracker;

	/**
	 * Constructor.
	 *
	 * @param WP_LLM_Settings           $settings  Settings instance.
	 * @param WP_LLM_Markdown_Converter $converter Markdown converter.
	 * @param WP_LLM_Txt_Generator      $llms_txt  llms.txt generator.
	 * @param WP_LLM_Bot_Tracker|null   $tracker   Bot tracker.
	 */
	public function __construct( WP_LLM_Settings $settings, WP_LLM_Markdown_Converter $converter, WP_LLM_Txt_Generator $llms_txt, $tracker = null ) {
		$this->settings  = $settings;
		$this->converter = $converter;
		$this->llms_txt  = $llms_txt;
		$this->tracker   = $tracker;

		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register REST API routes under `wp-llm/v1`.
	 */
	public function register_routes() {
		if ( ! $this->settings->get( 'enable_rest_api', true ) ) {
			return;
		}

		register_rest_route(
			'wp-llm/v1',
			'/status',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_status' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			'wp-llm/v1',
			'/search',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'search_posts' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'q'      => array(
						'sanitize_callback' => 'sanitize_text_field',
						'default'           => '',
					),
					'search' => array(
						'sanitize_callback' => 'sanitize_text_field',
						'default'           => '',
					),
					'limit'  => array(
						'sanitize_callback' => 'absint',
						'default'           => 5,
					),
				),
			)
		);

		register_rest_route(
			'wp-llm/v1',
			'/openapi.json',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_openapi_spec' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			'wp-llm/v1',
			'/markdown/(?P<id>\d+)',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_post_markdown' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'id' => array(
						'validate_callback' => function ( $param ) {
							return is_numeric( $param ) && $param > 0;
						},
					),
				),
			)
		);

		register_rest_route(
			'wp-llm/v1',
			'/llms-txt',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_llms_txt' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Return plugin capability and endpoint discovery status.
	 *
	 * @return WP_REST_Response
	 */
	public function get_status() {
		$search_base     = rest_url( 'wp-llm/v1/search' );
		$search_template = $search_base . ( false !== strpos( $search_base, '?' ) ? '&' : '?' ) . 'q={query}';

		$data = array(
			'plugin'       => 'Gatemark',
			'version'      => WP_LLM_FULL_CONTROL_VERSION,
			'preset_mode'  => $this->settings->get( 'preset_mode' ),
			'capabilities' => array(
				'accept_markdown_negotiation' => (bool) $this->settings->get( 'enable_accept_markdown', true ),
				'md_url_extension'            => (bool) $this->settings->get( 'enable_md_extension', true ),
				'query_param_markdown'        => (bool) $this->settings->get( 'enable_query_param', true ),
				'query_param_name'            => $this->settings->get( 'query_param_name', 'format' ),
				'llms_txt_enabled'            => (bool) $this->settings->get( 'enable_llms_txt', true ),
				'llms_full_txt_enabled'       => (bool) $this->settings->get( 'enable_llms_full_txt', true ),
				'html_cleanup_for_bots'       => (bool) $this->settings->get( 'enable_html_cleanup_for_bots', true ),
				'robots_txt_managed'          => (bool) $this->settings->get( 'manage_robots_txt', true ),
			),
			'endpoints'    => array(
				'llms_txt'      => home_url( '/llms.txt' ),
				'llms_full_txt' => home_url( '/llms-full.txt' ),
				'robots_txt'    => home_url( '/robots.txt' ),
				'agent_skills'  => home_url( '/.well-known/agent-skills/index.json' ),
				'openapi'       => home_url( '/.well-known/openapi.json' ),
				'search'        => $search_template,
			),
		);

		return rest_ensure_response( $data );
	}

	/**
	 * Search site content and return structured, token-budgeted Markdown references.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function search_posts( WP_REST_Request $request ) {
		if ( 'strict_lockdown' === $this->settings->get( 'preset_mode' ) ) {
			return new WP_Error( 'disabled', 'Search is disabled in strict lockdown.', array( 'status' => 404 ) );
		}
		$q = trim( (string) $request->get_param( 'q' ) );
		if ( '' === $q ) {
			$q = trim( (string) $request->get_param( 'search' ) );
		}

		$limit = absint( $request->get_param( 'limit' ) );
		if ( $limit <= 0 ) {
			$limit = 5;
		}
		if ( $limit > 20 ) {
			$limit = 20;
		}

		$allowed_types = array_values( array_intersect( (array) $this->settings->get( 'markdown_post_types', array( 'post', 'page' ) ), array_keys( get_post_types( array( 'public' => true ) ) ) ) );
		if ( empty( $allowed_types ) ) {
			return rest_ensure_response( array( 'query' => $q, 'total_results' => 0, 'results' => array() ) );
		}

		$args = array(
			'post_type'      => $allowed_types,
			'post_status'    => 'publish',
			'has_password'   => false,
			'posts_per_page' => $limit,
			'no_found_rows'  => true,
			'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Needed to honour the per-post exclusion flag; result sets are small and capped.
				'relation' => 'OR',
				array( 'key' => '_wp_llm_exclude_from_llm', 'compare' => 'NOT EXISTS' ),
				array( 'key' => '_wp_llm_exclude_from_llm', 'value' => '', 'compare' => '=' ),
				array( 'key' => '_wp_llm_exclude_from_llm', 'value' => '0', 'compare' => '=' ),
			),
		);

		if ( '' !== $q ) {
			$args['s'] = $q;
		}

		$query   = new WP_Query( $args );
		$results = array();

		if ( $query->have_posts() ) {
			foreach ( $query->posts as $post ) {
				$excluded = get_post_meta( $post->ID, '_wp_llm_exclude_from_llm', true );
				if ( ! empty( $excluded ) ) {
					continue;
				}

				$clean_excerpt = WP_LLM_Markdown_Converter::get_clean_excerpt( $post );
				$tokens        = WP_LLM_Markdown_Converter::estimate_tokens( $post->post_content );
				$cats          = get_the_category( $post->ID );
				$cat_names     = ( ! empty( $cats ) && ! is_wp_error( $cats ) ) ? wp_list_pluck( $cats, 'name' ) : array();

				$results[] = array(
					'id'               => $post->ID,
					'title'            => html_entity_decode( get_the_title( $post ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
					'url'              => get_permalink( $post ),
					'markdown_url'     => WP_LLM_Markdown_Converter::get_markdown_url( $post ),
					'excerpt'          => $clean_excerpt,
					'date'             => get_the_date( 'Y-m-d', $post ),
					'estimated_tokens' => $tokens,
					'categories'       => $cat_names,
				);
			}
		}

		if ( $this->tracker ) {
			$this->tracker->log_request( 'rest_api_search' );
		}

		return rest_ensure_response(
			array(
				'query'         => $q,
				'total_results' => count( $results ),
				'results'       => $results,
			)
		);
	}

	/**
	 * Return OpenAPI 3.1.0 specification for AI Agent actions and tool calling.
	 *
	 * @return WP_REST_Response
	 */
	public function get_openapi_spec() {
		if ( 'strict_lockdown' === $this->settings->get( 'preset_mode' ) ) {
			return new WP_Error( 'disabled', 'OpenAPI discovery is disabled in strict lockdown.', array( 'status' => 404 ) );
		}
		return rest_ensure_response( self::get_openapi_data() );
	}

	/**
	 * Build structured OpenAPI 3.1.0 specification array.
	 *
	 * @return array
	 */
	public static function get_openapi_data() {
		$site_title = get_bloginfo( 'name' );
		$home_url   = home_url();

		return array(
			'openapi' => '3.1.0',
			'info'    => array(
				'title'       => $site_title . ' AI Agent API',
				'description' => 'Native OpenAPI specification for AI agents to discover, search, and retrieve clean Markdown content from ' . $site_title . '.',
				'version'     => WP_LLM_FULL_CONTROL_VERSION,
			),
			'servers' => array(
				array(
					'url'         => $home_url,
					'description' => 'Production Endpoint',
				),
			),
			'paths'   => array(
				'/wp-json/wp-llm/v1/search'    => array(
					'get' => array(
						'operationId' => 'searchContent',
						'summary'     => 'Search site articles and pages',
						'description' => 'Query site content and receive token-budgeted Markdown excerpts and direct markdown URLs.',
						'parameters'  => array(
							array(
								'name'        => 'q',
								'in'          => 'query',
								'required'    => true,
								'description' => 'Search keywords or phrases',
								'schema'      => array( 'type' => 'string' ),
							),
							array(
								'name'        => 'limit',
								'in'          => 'query',
								'required'    => false,
								'description' => 'Maximum results (1-20)',
								'schema'      => array(
									'type'    => 'integer',
									'default' => 5,
								),
							),
						),
						'responses'   => array(
							'200' => array(
								'description' => 'Matching search results',
								'content'     => array(
									'application/json' => array(
										'schema' => array( 'type' => 'object' ),
									),
								),
							),
						),
					),
				),
				'/wp-json/wp-llm/v1/markdown/{id}' => array(
					'get' => array(
						'operationId' => 'getPostMarkdown',
						'summary'     => 'Get full Markdown document for a post or page',
						'description' => 'Retrieve clean, token-efficient Markdown with YAML frontmatter for a specific post ID.',
						'parameters'  => array(
							array(
								'name'        => 'id',
								'in'          => 'path',
								'required'    => true,
								'description' => 'Numeric post ID',
								'schema'      => array( 'type' => 'integer' ),
							),
						),
						'responses'   => array(
							'200' => array(
								'description' => 'Post Markdown and metadata',
								'content'     => array(
									'application/json' => array(
										'schema' => array( 'type' => 'object' ),
									),
								),
							),
						),
					),
				),
				'/wp-json/wp-llm/v1/status'   => array(
					'get' => array(
						'operationId' => 'getStatus',
						'summary'     => 'Inspect site LLM capabilities and endpoints',
						'responses'   => array(
							'200' => array(
								'description' => 'Active LLM capabilities and endpoints',
							),
						),
					),
				),
				'/llms.txt'                    => array(
					'get' => array(
						'operationId' => 'getLlmsTxtIndex',
						'summary'     => 'Retrieve curated site index per llmstxt.org specification',
						'responses'   => array(
							'200' => array(
								'description' => 'Curated Markdown index',
								'content'     => array(
									'text/markdown' => array(
										'schema' => array( 'type' => 'string' ),
									),
								),
							),
						),
					),
				),
				'/llms-full.txt'               => array(
					'get' => array(
						'operationId' => 'getFullCorpus',
						'summary'     => 'Retrieve one page of the public Markdown corpus',
						'parameters' => array( array( 'name' => 'page', 'in' => 'query', 'required' => false, 'schema' => array( 'type' => 'integer', 'minimum' => 1, 'default' => 1 ) ) ),
						'responses'   => array(
							'200' => array(
								'description' => 'Corpus page containing up to 100 documents. Follow Link rel=next; X-Corpus-Page, X-Corpus-Total-Pages and X-Corpus-Total-Items report pagination.',
								'content'     => array(
									'text/markdown' => array(
										'schema' => array( 'type' => 'string' ),
									),
								),
							),
						),
					),
				),
			),
		);
	}

	/**
	 * Return Markdown representation and metadata for a specific post ID.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_post_markdown( WP_REST_Request $request ) {
		if ( ! $this->settings->get( 'enable_accept_markdown', true ) && ! $this->settings->get( 'enable_md_extension', true ) && ! $this->settings->get( 'enable_query_param', true ) ) {
			return new WP_Error( 'markdown_disabled', 'Markdown delivery is currently disabled.', array( 'status' => 403 ) );
		}

		$post_id = absint( $request->get_param( 'id' ) );
		$post    = get_post( $post_id );

		if ( ! $post || 'publish' !== $post->post_status || ! empty( $post->post_password ) ) {
			return new WP_Error( 'not_found', 'Post not found or not public.', array( 'status' => 404 ) );
		}

		$post_type_obj = get_post_type_object( $post->post_type );
		if ( ! $post_type_obj || empty( $post_type_obj->public ) ) {
			return new WP_Error( 'unsupported_post_type', 'Post type is not public.', array( 'status' => 403 ) );
		}

		$excluded = get_post_meta( $post->ID, '_wp_llm_exclude_from_llm', true );
		if ( ! empty( $excluded ) ) {
			return new WP_Error( 'excluded_from_llm', 'This post is excluded from LLM indexing.', array( 'status' => 403 ) );
		}

		$allowed_types = (array) $this->settings->get( 'markdown_post_types', array( 'post', 'page' ) );
		if ( ! in_array( $post->post_type, $allowed_types, true ) ) {
			return new WP_Error( 'unsupported_post_type', 'Markdown output is disabled for this post type.', array( 'status' => 403 ) );
		}

		if ( $this->tracker ) {
			$this->tracker->log_request( 'rest_api', $post->ID );
		}

		$markdown = $this->converter->post_to_markdown( $post );
		$tokens   = WP_LLM_Markdown_Converter::estimate_tokens( $markdown );

		return rest_ensure_response(
			array(
				'id'               => $post->ID,
				'title'            => html_entity_decode( get_the_title( $post ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
				'url'              => get_permalink( $post ),
				'markdown_url'     => WP_LLM_Markdown_Converter::get_markdown_url( $post ),
				'estimated_tokens' => $tokens,
				'markdown'         => $markdown,
			)
		);
	}

	/**
	 * Return the generated `/llms.txt` index via REST.
	 *
	 * @return WP_REST_Response
	 */
	public function get_llms_txt() {
		if ( ! $this->settings->get( 'enable_llms_txt', true ) ) {
			return new WP_Error( 'disabled', '/llms.txt is currently disabled.', array( 'status' => 404 ) );
		}

		$content = $this->llms_txt->get_llms_txt_content();
		return rest_ensure_response(
			array(
				'url'              => home_url( '/llms.txt' ),
				'estimated_tokens' => WP_LLM_Markdown_Converter::estimate_tokens( $content ),
				'content'          => $content,
			)
		);
	}
}
