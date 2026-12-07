<?php
/**
 * Generator and endpoint router for `/llms.txt` and `/llms-full.txt`.
 *
 * Implements the curated Markdown index specification along with transient caching,
 * grouping by post type or taxonomy, token estimates, and custom resource links.
 *
 * @package WP_LLM_Full_Control
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WP_LLM_Txt_Generator {

	/**
	 * Transient keys for cached output.
	 */
	const CACHE_KEY_LLMS_TXT      = 'wp_llm_cached_llms_txt';
	const CACHE_KEY_LLMS_FULL_TXT = 'wp_llm_cached_llms_full_txt';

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
	 * @param WP_LLM_Bot_Tracker|null   $tracker   Bot tracker.
	 */
	public function __construct( WP_LLM_Settings $settings, WP_LLM_Markdown_Converter $converter, $tracker = null ) {
		$this->settings  = $settings;
		$this->converter = $converter;
		$this->tracker   = $tracker;

		add_action( 'init', array( $this, 'register_rewrite_rules' ) );
		add_filter( 'query_vars', array( $this, 'register_query_vars' ) );
		add_action( 'parse_request', array( $this, 'intercept_llms_txt_request' ), 1 );
		add_action( 'save_post', array( $this, 'maybe_flush_cache_on_save' ), 10, 2 );
		add_action( 'deleted_post', array( $this, 'flush_cache' ) );
		add_action( 'added_post_meta', array( $this, 'maybe_flush_cache_on_meta_change' ), 10, 4 );
		add_action( 'updated_post_meta', array( $this, 'maybe_flush_cache_on_meta_change' ), 10, 4 );
		add_action( 'deleted_post_meta', array( $this, 'maybe_flush_cache_on_meta_change' ), 10, 4 );
		add_action( 'transition_comment_status', array( $this, 'flush_cache' ) );
		add_action( 'set_object_terms', array( $this, 'flush_cache' ) );
		add_action( 'update_option_blogname', array( $this, 'flush_cache' ) );
		add_action( 'update_option_blogdescription', array( $this, 'flush_cache' ) );
		add_action( 'wp_llm_flush_caches', array( $this, 'flush_cache' ) );
	}

	/**
	 * Register rewrite rules for `/llms.txt` and `/llms-full.txt`.
	 */
	public function register_rewrite_rules() {
		add_rewrite_rule( '^llms\.txt$', 'index.php?wp_llm_file=llms.txt', 'top' );
		add_rewrite_rule( '^llms-full\.txt$', 'index.php?wp_llm_file=llms-full.txt', 'top' );
		add_rewrite_rule( '^\.well-known/agent-skills/index\.json$', 'index.php?wp_llm_file=agent-skills.json', 'top' );
		add_rewrite_rule( '^\.well-known/openapi\.json$', 'index.php?wp_llm_file=openapi.json', 'top' );
	}

	/**
	 * Register `wp_llm_file` query var.
	 *
	 * @param array $vars Existing query vars.
	 * @return array
	 */
	public function register_query_vars( $vars ) {
		$vars[] = 'wp_llm_file';
		return $vars;
	}

	/**
	 * Intercept `/llms.txt` and `/llms-full.txt` requests even if rewrite rules haven't been flushed.
	 *
	 * @param WP $wp Current WP environment instance.
	 */
	public function intercept_llms_txt_request( $wp ) {
		$target_file = '';

		if ( ! empty( $wp->query_vars['wp_llm_file'] ) ) {
			$target_file = $wp->query_vars['wp_llm_file'];
		} else {
			$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
			$path        = wp_parse_url( $request_uri, PHP_URL_PATH );
			if ( '/llms.txt' === $path ) {
				$target_file = 'llms.txt';
			} elseif ( '/llms-full.txt' === $path ) {
				$target_file = 'llms-full.txt';
			} elseif ( '/.well-known/agent-skills/index.json' === $path ) {
				$target_file = 'agent-skills.json';
			} elseif ( '/.well-known/openapi.json' === $path ) {
				$target_file = 'openapi.json';
			}
		}

		if ( '' === $target_file ) {
			return;
		}

		// Disabled resources remain unavailable for all methods, including OPTIONS.
		$disabled = ( 'llms.txt' === $target_file && ! $this->settings->get( 'enable_llms_txt', true ) )
			|| ( 'llms-full.txt' === $target_file && ! $this->settings->get( 'enable_llms_full_txt', true ) )
			|| ( 'openapi.json' === $target_file && 'strict_lockdown' === $this->settings->get( 'preset_mode' ) )
			|| ( 'agent-skills.json' === $target_file && ( 'strict_lockdown' === $this->settings->get( 'preset_mode' ) || ( ! $this->settings->get( 'enable_llms_txt', true ) && ! $this->settings->get( 'enable_md_extension', true ) && ! $this->settings->get( 'enable_accept_markdown', true ) ) ) );

		// These endpoints only provide representations; never process write methods.
		if ( ! $disabled && in_array( $target_file, array( 'llms.txt', 'llms-full.txt', 'agent-skills.json', 'openapi.json' ), true ) ) {
			$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
			if ( ! in_array( $method, array( 'GET', 'HEAD' ), true ) ) {
				header( 'Allow: GET, HEAD, OPTIONS' );
				header( 'Access-Control-Allow-Origin: *' );
				header( 'Access-Control-Allow-Methods: GET, HEAD, OPTIONS' );
				header( 'Access-Control-Allow-Headers: If-None-Match' );
				header( 'Cache-Control: no-store' );
				if ( 'OPTIONS' === $method ) {
					status_header( 204 );
				} else {
					status_header( 405 );
					header( 'Content-Type: text/plain; charset=UTF-8' );
					echo "Method Not Allowed\n";
				}
				exit;
			}
		}

		if ( 'llms.txt' === $target_file ) {
			if ( ! $this->settings->get( 'enable_llms_txt', true ) ) {
				status_header( 404 );
				header( 'Content-Type: text/markdown; charset=UTF-8' );
				echo "# 404 Not Found\n\n`/llms.txt` has been disabled in the site configuration.\n";
				exit;
			}

			if ( $this->tracker ) {
				$this->tracker->log_request( 'llms_txt', 0 );
			}

			$content = $this->get_llms_txt_content();
			$this->send_markdown_response( $content, 'llms.txt' );
		}

		if ( 'llms-full.txt' === $target_file ) {
			if ( ! $this->settings->get( 'enable_llms_full_txt', true ) ) {
				status_header( 404 );
				header( 'Content-Type: text/markdown; charset=UTF-8' );
				echo "# 404 Not Found\n\n`/llms-full.txt` has been disabled in the site configuration.\n";
				exit;
			}

			if ( $this->tracker ) {
				$this->tracker->log_request( 'llms_full_txt', 0 );
			}

			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public, read-only pagination.
			$page_value = isset( $_GET['page'] ) ? ( is_string( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : '' ) : '1';
			if ( ! ctype_digit( $page_value ) || (int) $page_value < 1 ) {
				status_header( 400 );
				header( 'Content-Type: text/plain; charset=UTF-8' );
				echo "Invalid corpus page.\n";
				exit;
			}
			$page = (int) $page_value;
			$result = $this->get_corpus_page( $page );
			if ( $page > $result['total_pages'] ) {
				status_header( 404 );
				header( 'Content-Type: text/plain; charset=UTF-8' );
				echo "Corpus page not found.\n";
				exit;
			}
			$content = $result['content'];
			$extra_headers = array(
				'X-Corpus-Page' => (string) $page,
				'X-Corpus-Total-Pages' => (string) $result['total_pages'],
				'X-Corpus-Total-Items' => (string) $result['total_items'],
			);
			if ( $page < $result['total_pages'] ) {
				$next_url = add_query_arg( 'page', $page + 1, home_url( '/llms-full.txt' ) );
				$extra_headers['Link'] = '<' . esc_url_raw( $next_url ) . '>; rel="next"';
			}
			$this->send_markdown_response( $content, 'llms-full.txt', $extra_headers );
		}

		if ( 'agent-skills.json' === $target_file ) {
			if ( 'strict_lockdown' === $this->settings->get( 'preset_mode' ) || ( ! $this->settings->get( 'enable_llms_txt', true ) && ! $this->settings->get( 'enable_md_extension', true ) && ! $this->settings->get( 'enable_accept_markdown', true ) ) ) {
				status_header( 404 );
				header( 'Content-Type: application/json; charset=UTF-8' );
				echo wp_json_encode( array( 'error' => 'Agent skills discovery is disabled.' ) );
				exit;
			}

			$default_skills = array();
			if ( $this->settings->get( 'enable_rest_api', true ) ) {
				$search_base      = rest_url( 'wp-llm/v1/search' );
				$search_template  = $search_base . ( false !== strpos( $search_base, '?' ) ? '&' : '?' ) . 'q={query}';
				$default_skills[] = array(
					'id'          => 'wp-site-search',
					'name'        => 'Search ' . get_bloginfo( 'name' ),
					'description' => 'Query site articles, documentation, and pages via keyword search returning token-budgeted Markdown references.',
					'url'         => $search_template,
					'method'      => 'GET',
				);
			}

			if ( $this->settings->get( 'enable_llms_txt', true ) ) {
				$default_skills[] = array(
					'id'          => 'wp-llms-txt-index',
					'name'        => 'Site Markdown Directory (llms.txt)',
					'description' => 'Curated directory of key pages and structured content optimized for LLM ingestion.',
					'url'         => home_url( '/llms.txt' ),
					'method'      => 'GET',
				);
			}

			if ( $this->settings->get( 'enable_md_extension', true ) ) {
				$default_skills[] = array(
					'id'          => 'wp-markdown-fetch',
					'name'        => 'Fetch Markdown Document',
					'description' => 'Retrieve any article or page in clean Markdown by appending .md to the URL.',
					'url'         => home_url( '/{slug}.md' ),
					'method'      => 'GET',
				);
			}

			if ( $this->settings->get( 'enable_rest_api', true ) ) {
				$default_skills[] = array(
					'id'          => 'wp-llm-status',
					'name'        => 'LLM Capabilities Status',
					'description' => 'Inspect active endpoints, presets, and content negotiation features for this site.',
					'url'         => rest_url( 'wp-llm/v1/status' ),
					'method'      => 'GET',
				);
				$default_skills[] = array(
					'id'          => 'wp-openapi-spec',
					'name'        => 'OpenAPI 3.1 AI Agent Tool Spec',
					'description' => 'Machine-readable OpenAPI 3.1 tool declarations for LLM agent actions and tool calling.',
					'url'         => home_url( '/.well-known/openapi.json' ),
					'method'      => 'GET',
				);
			}

			$custom_json = trim( (string) $this->settings->get( 'custom_agent_skills_json', '' ) );
			if ( '' !== $custom_json ) {
				$parsed = json_decode( $custom_json, true );
				if ( is_array( $parsed ) ) {
					$default_skills = array_merge( $default_skills, $parsed );
				}
			}

			$data = array(
				'$schema' => 'https://agentskills.io/schema/v1/discovery.json',
				'skills'  => apply_filters( 'wp_llm_agent_skills_index', $default_skills ),
			);

			$json_output   = wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
			$cache_max_age = (int) $this->settings->get( 'llm_cache_control_max_age', 3600 );
			if ( $cache_max_age > 0 ) {
				header( sprintf( 'Cache-Control: public, max-age=%d, stale-while-revalidate=%d', $cache_max_age, $cache_max_age * 2 ), false );
			}

			status_header( 200 );
			header( 'Content-Type: application/json; charset=UTF-8' );
			header( 'Access-Control-Allow-Origin: *' );
			header( 'Access-Control-Allow-Methods: GET, HEAD, OPTIONS' );
			header( 'Content-Length: ' . strlen( $json_output ) );

			$req_method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
			if ( 'HEAD' === $req_method ) {
				exit;
			}

			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON response generated by wp_json_encode.
			echo $json_output;
			exit;
		}

		if ( 'openapi.json' === $target_file ) {
			if ( 'strict_lockdown' === $this->settings->get( 'preset_mode' ) ) {
				status_header( 404 );
				header( 'Content-Type: application/json; charset=UTF-8' );
				echo wp_json_encode( array( 'error' => 'OpenAPI discovery is disabled in strict lockdown.' ) );
				exit;
			}

			$openapi_data  = WP_LLM_REST_API::get_openapi_data();
			$json_output   = wp_json_encode( $openapi_data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
			$cache_max_age = (int) $this->settings->get( 'llm_cache_control_max_age', 3600 );
			if ( $cache_max_age > 0 ) {
				header( sprintf( 'Cache-Control: public, max-age=%d, stale-while-revalidate=%d', $cache_max_age, $cache_max_age * 2 ), false );
			}

			status_header( 200 );
			header( 'Content-Type: application/json; charset=UTF-8' );
			header( 'Access-Control-Allow-Origin: *' );
			header( 'Access-Control-Allow-Methods: GET, HEAD, OPTIONS' );
			header( 'Content-Length: ' . strlen( $json_output ) );

			$req_method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
			if ( 'HEAD' === $req_method ) {
				exit;
			}

			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON response generated by wp_json_encode.
			echo $json_output;
			exit;
		}
	}

	/**
	 * Output the generated Markdown file with appropriate HTTP headers.
	 *
	 * @param string $content       File body.
	 * @param string $filename      Endpoint identifier.
	 * @param array  $extra_headers Optional additional HTTP headers.
	 */
	private function send_markdown_response( $content, $filename, $extra_headers = array() ) {
		$tokens        = WP_LLM_Markdown_Converter::estimate_tokens( $content );
		$cache_max_age = (int) $this->settings->get( 'llm_cache_control_max_age', 3600 );
		$etag          = 'W/"llms-' . md5( $content ) . '"';
		$private = 'llms-full.txt' === $filename || is_user_logged_in() || ! empty( $_COOKIE[ LOGGED_IN_COOKIE ] );
		$cache_control = $private ? 'private, no-cache, no-store, must-revalidate' : ( $cache_max_age > 0 ? sprintf( 'public, max-age=%d, stale-while-revalidate=%d', $cache_max_age, $cache_max_age * 2 ) : '' );

		// Conditional GET: check If-None-Match
		$if_none_match = isset( $_SERVER['HTTP_IF_NONE_MATCH'] ) ? trim( sanitize_text_field( wp_unslash( $_SERVER['HTTP_IF_NONE_MATCH'] ) ) ) : '';
		if ( '' !== $if_none_match ) {
			$tags = array_map( 'trim', explode( ',', $if_none_match ) );
			$tags = array_map( function ( $tag ) { return preg_replace( '/^W\//', '', $tag ); }, $tags );
			if ( in_array( preg_replace( '/^W\//', '', $etag ), $tags, true ) || in_array( '*', $tags, true ) ) {
				status_header( 304 );
				header( 'ETag: ' . $etag );
				if ( '' !== $cache_control ) {
					header( 'Cache-Control: ' . $cache_control, true );
				}
				exit;
			}
		}

		status_header( 200 );
		header( 'Content-Type: text/markdown; charset=UTF-8' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Markdown-Tokens: ' . $tokens );
		header( 'X-LLM-Endpoint: ' . $filename );
		header( 'ETag: ' . $etag );
		header( 'Access-Control-Allow-Origin: *' );
		header( 'Access-Control-Allow-Methods: GET, HEAD, OPTIONS' );
		header( 'Access-Control-Expose-Headers: Link, ETag, X-Corpus-Page, X-Corpus-Total-Pages, X-Corpus-Total-Items' );
		header( 'Content-Length: ' . strlen( $content ) );

		foreach ( $extra_headers as $h_name => $h_val ) {
			header( $h_name . ': ' . $h_val );
		}

		if ( '' !== $cache_control ) {
			header( 'Cache-Control: ' . $cache_control, true );
		}

		$req_method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		if ( 'HEAD' === $req_method ) {
			exit;
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo $content;
		exit;
	}

	/**
	 * Flush cached `/llms.txt` and `/llms-full.txt` transients when a public post is saved (ignoring autosaves/revisions).
	 *
	 * @param int          $post_id Post ID.
	 * @param WP_Post|null $post    Post object.
	 */
	public function maybe_flush_cache_on_save( $post_id, $post = null ) {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		if ( $post instanceof WP_Post && 'auto-draft' === $post->post_status ) {
			return;
		}
		$this->flush_cache();
	}

	/**
	 * Invalidate corpus caches when relevant post meta (like LLM exclusion flags) changes.
	 *
	 * @param int    $meta_id    Meta ID.
	 * @param int    $object_id  Post ID.
	 * @param string $meta_key   Meta key.
	 * @param mixed  $_meta_value Meta value.
	 */
	public function maybe_flush_cache_on_meta_change( $meta_id, $object_id, $meta_key, $_meta_value = null ) {
		if ( 0 === strpos( $meta_key, '_wp_llm_' ) || in_array( $meta_key, array_map( 'trim', explode( ',', (string) $this->settings->get( 'frontmatter_custom_keys', '' ) ) ), true ) ) {
			$this->flush_cache();
		}
	}

	/**
	 * Flush cached `/llms.txt` and `/llms-full.txt` transients.
	 */
	public function flush_cache() {
		delete_transient( self::CACHE_KEY_LLMS_TXT );
		delete_transient( self::CACHE_KEY_LLMS_FULL_TXT );
	}

	/**
	 * Get or generate `/llms.txt` content.
	 *
	 * @param bool $bypass_cache Whether to bypass transient cache.
	 * @return string
	 */
	public function get_llms_txt_content( $bypass_cache = false ) {
		$ttl = (int) $this->settings->get( 'llms_txt_cache_ttl', 3600 );
		$public_types = array_keys( get_post_types( array( 'public' => true ) ) );
		sort( $public_types );
		$type_signature = md5( implode( ',', $public_types ) );

		if ( ! $bypass_cache && $ttl > 0 ) {
			$cached = get_transient( self::CACHE_KEY_LLMS_TXT );
			if ( is_array( $cached ) && isset( $cached['types'], $cached['content'] ) && $type_signature === $cached['types'] && is_string( $cached['content'] ) ) {
				return $cached['content'];
			}
		}

		$lines = array();

		// 1. H1 Site Title (Required by llms.txt spec)
		$title = trim( (string) $this->settings->get( 'llms_txt_title', '' ) );
		if ( '' === $title ) {
			$title = get_bloginfo( 'name' );
		}
		if ( '' === $title ) {
			$title = 'Website LLM Index';
		}
		$lines[] = '# ' . html_entity_decode( $title, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$lines[] = '';

		// 2. Blockquote Summary
		$summary = trim( (string) $this->settings->get( 'llms_txt_summary', '' ) );
		if ( '' === $summary ) {
			$summary = get_bloginfo( 'description' );
		}
		if ( '' !== $summary ) {
			$lines[] = '> ' . html_entity_decode( $summary, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$lines[] = '';
		}

		// 3. Optional Intro / Preamble
		$intro = trim( (string) $this->settings->get( 'llms_txt_intro', '' ) );
		if ( '' !== $intro ) {
			$lines[] = $intro;
			$lines[] = '';
		}

		// 4. Optional Custom Pinned Links section
		$custom_links = trim( (string) $this->settings->get( 'llms_txt_custom_links', '' ) );
		if ( '' !== $custom_links ) {
			if ( 0 !== strpos( $custom_links, '#' ) ) {
				$lines[] = '## Key Resources';
				$lines[] = '';
			}
			$lines[] = $custom_links;
			$lines[] = '';
		}

		// 4.5. Eligible Pinned Key Pages / Items section
		$excluded            = $this->get_excluded_post_ids();
		$pinned_posts        = $this->get_eligible_pinned_posts();
		$pinned_ids_rendered = array();
		if ( ! empty( $pinned_posts ) ) {
			$pinned_section_title = apply_filters( 'wp_llm_pinned_section_title', __( 'Key Pages', 'gatemark' ) );
			$lines[]              = '## ' . $pinned_section_title;
			$lines[]              = '';
			foreach ( $pinned_posts as $pinned_post ) {
				$lines[]               = $this->format_llms_txt_item( $pinned_post );
				$pinned_ids_rendered[] = $pinned_post->ID;
			}
			$lines[] = '';
		}

		// Merge rendered pinned IDs with excluded IDs so they are not duplicated in subsequent automatic sections.
		$section_excluded = array_values( array_unique( array_merge( $excluded, $pinned_ids_rendered ) ) );

		// 5. Dynamic Content Sections
		$group_by   = $this->settings->get( 'llms_txt_group_by', 'post_type' );
		$post_types = array_values( array_intersect( (array) $this->settings->get( 'llms_txt_post_types', array( 'post', 'page' ) ), array_keys( get_post_types( array( 'public' => true ) ) ) ) );
		$max_items  = (int) $this->settings->get( 'llms_txt_max_items_per_section', 50 );
		$orderby    = $this->settings->get( 'llms_txt_orderby', 'date' );
		$order      = $this->settings->get( 'llms_txt_order', 'DESC' );

		if ( empty( $post_types ) ) {
			// Do not allow an empty post type list to fall back to WordPress defaults.
		} elseif ( 'category' === $group_by ) {
			// Group posts by Category, then list Pages separately if 'page' is selected
			$categories = in_array( 'post', $post_types, true ) ? get_categories(
				array(
					'hide_empty' => true,
					'orderby'    => 'name',
					'order'      => 'ASC',
				)
			) : array();

			foreach ( $categories as $cat ) {
				$posts = get_posts(
					array(
						'post_type'      => 'post',
						'post_status'    => 'publish',
						'posts_per_page' => $max_items,
						'cat'            => $cat->term_id,
						'orderby'        => $orderby,
						'order'          => $order,
						'post__not_in'   => $section_excluded, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- Excludes pinned/already-listed entries; list is short.
						'has_password'   => false,
						'meta_query'     => $this->public_exclusion_meta_query(), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Needed to honour the per-post exclusion flag; result sets are small and capped.
					)
				);

				if ( ! empty( $posts ) ) {
					$lines[] = '## Category: ' . html_entity_decode( $cat->name, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
					if ( ! empty( $cat->description ) ) {
						$lines[] = '';
						$lines[] = '*' . trim( wp_strip_all_tags( $cat->description ) ) . '*';
					}
					$lines[] = '';
					foreach ( $posts as $post ) {
						$lines[] = $this->format_llms_txt_item( $post );
					}
					$lines[] = '';
				}
			}

			// Include non-post types (e.g. Pages)
			$other_types = array_diff( $post_types, array( 'post' ) );
			foreach ( $other_types as $pt ) {
				$pt_obj = get_post_type_object( $pt );
				$label  = $pt_obj ? $pt_obj->labels->name : ucfirst( $pt );
				$posts  = $this->query_posts_for_section( $pt, $max_items, $orderby, $order, $section_excluded );
				if ( ! empty( $posts ) ) {
					$lines[] = '## ' . $label;
					$lines[] = '';
					foreach ( $posts as $post ) {
						$lines[] = $this->format_llms_txt_item( $post );
					}
					$lines[] = '';
				}
			}
		} elseif ( 'flat' === $group_by ) {
			$posts = $this->query_posts_for_section( $post_types, $max_items, $orderby, $order, $section_excluded );
			if ( ! empty( $posts ) ) {
				$lines[] = '## Content Index';
				$lines[] = '';
				foreach ( $posts as $post ) {
					$lines[] = $this->format_llms_txt_item( $post );
				}
				$lines[] = '';
			}
		} else {
			// Default: Group by Post Type
			foreach ( $post_types as $pt ) {
				$pt_obj = get_post_type_object( $pt );
				$label  = $pt_obj ? $pt_obj->labels->name : ucfirst( $pt );
				$posts  = $this->query_posts_for_section( $pt, $max_items, $orderby, $order, $section_excluded );
				if ( ! empty( $posts ) ) {
					$lines[] = '## ' . $label;
					$lines[] = '';
					foreach ( $posts as $post ) {
						$lines[] = $this->format_llms_txt_item( $post );
					}
					$lines[] = '';
				}
			}
		}

		// 6. Optional Section per llmstxt.org specification
		$footer          = trim( (string) $this->settings->get( 'llms_txt_footer', '' ) );
		$has_full_corpus = (bool) $this->settings->get( 'enable_llms_full_txt', true );
		if ( $has_full_corpus || '' !== $footer ) {
			$lines[] = '## Optional';
			$lines[] = '';
			if ( $has_full_corpus ) {
				$lines[] = sprintf( '- [Full Site Corpus (llms-full.txt)](%s): A paginated collection of indexed pages and articles in Markdown.', esc_url_raw( home_url( '/llms-full.txt' ) ) );
			}
			if ( '' !== $footer ) {
				$lines[] = $footer;
			}
			$lines[] = '';
		}

		$output = apply_filters( 'wp_llm_llms_txt_content', implode( "\n", $lines ) );

		if ( $ttl > 0 ) {
			set_transient( self::CACHE_KEY_LLMS_TXT, array( 'types' => $type_signature, 'content' => $output ), $ttl );
		}

		return $output;
	}

	/**
	 * Get the first page of `/llms-full.txt`. Use get_corpus_page() to iterate.
	 *
	 * @param bool $bypass_cache Whether to bypass transient cache.
	 * @return string
	 */
	public function get_llms_full_txt_content( $bypass_cache = false ) {
		$result = $this->get_corpus_page( 1 );
		return $result['content'];
	}

	/**
	 * Generate one public corpus page. Pages contain at most 100 documents.
	 * Content can change between requests, so callers should restart an export if the site changes.
	 *
	 * @param int $page One-based page number.
	 * @return array Page content, total items and total pages.
	 */
	public function get_corpus_page( $page = 1 ) {
		$page = max( 1, (int) $page );
		$previous_user = get_current_user_id();
		$skip_dynamic = function ( $pre_render, $block ) {
			if ( ! empty( $block['blockName'] ) ) {
				$type = WP_Block_Type_Registry::get_instance()->get_registered( $block['blockName'] );
				if ( $type && $type->is_dynamic() ) {
					return '';
				}
			}
			return $pre_render;
		};
		wp_set_current_user( 0 );
		add_filter( 'pre_render_block', $skip_dynamic, 10, 2 );
		try {
			return $this->generate_public_corpus_page( $page );
		} finally {
			remove_filter( 'pre_render_block', $skip_dynamic, 10 );
			wp_set_current_user( $previous_user );
		}
	}

	/** Build a bounded page without sharing user-dependent cached output. */
	private function generate_public_corpus_page( $page ) {
		$post_types = array_values( array_intersect( (array) $this->settings->get( 'llms_txt_post_types', array( 'post', 'page' ) ), array_keys( get_post_types( array( 'public' => true ) ) ) ) );
		$orderby = $this->settings->get( 'llms_txt_orderby', 'date' );
		$order = $this->settings->get( 'llms_txt_order', 'DESC' );
		$excluded = array_filter( array_map( 'absint', explode( ',', (string) $this->settings->get( 'llms_txt_excluded_ids', '' ) ) ) );
		$posts = array();
		$total = 0;
		if ( ! empty( $post_types ) ) {
			$query = new WP_Query( array(
				'post_type' => $post_types,
				'post_status' => 'publish',
				'has_password' => false,
				'post__not_in' => $excluded, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- Excludes pinned/already-listed entries; list is short.
				'posts_per_page' => 100,
				'paged' => $page,
				'orderby' => array( $orderby => $order, 'ID' => $order ),
				'no_found_rows' => false,
				'meta_query' => $this->public_exclusion_meta_query(), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Needed to honour the per-post exclusion flag; result sets are small and capped.
			) );
			$posts = $query->posts;
			$total = (int) $query->found_posts;
		}
		$total_pages = max( 1, (int) ceil( $total / 100 ) );
		$title = trim( (string) $this->settings->get( 'llms_txt_title', '' ) );
		if ( '' === $title ) {
			$title = get_bloginfo( 'name' );
		}
		$summary = trim( (string) $this->settings->get( 'llms_txt_summary', '' ) );
		if ( '' === $summary ) {
			$summary = get_bloginfo( 'description' );
		}
		$blocks = array( '# ' . html_entity_decode( $title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) . ' (Full Corpus)' );
		if ( '' !== $summary ) {
			$blocks[] = '> ' . html_entity_decode( $summary, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}
		if ( $total_pages > 1 ) {
			$blocks[] = sprintf( '> Corpus page %d of %d (%d documents).', $page, $total_pages, $total );
			if ( $page < $total_pages ) {
				$blocks[] = '[Next corpus page](' . esc_url_raw( add_query_arg( 'page', $page + 1, home_url( '/llms-full.txt' ) ) ) . ')';
			}
		}
		foreach ( $posts as $post ) {
			// Recheck immediately before conversion in case its visibility changed.
			if ( 'publish' !== $post->post_status || ! empty( $post->post_password ) || get_post_meta( $post->ID, '_wp_llm_exclude_from_llm', true ) ) {
				continue;
			}
			$post_md = $this->converter->post_to_markdown( $post, array(
				'include_frontmatter' => true,
				'append_source_footer' => false,
				'process_shortcodes' => 'strip',
			) );
			$blocks[] = "================================================================================\n" . trim( $post_md );
		}
		$content = apply_filters( 'wp_llm_llms_full_txt_content', implode( "\n\n", $blocks ) . "\n" );
		return array( 'content' => $content, 'total_items' => $total, 'total_pages' => $total_pages );
	}

	/**
	 * Format a single post entry line in `/llms.txt` following the `[Title](url): Description` spec.
	 *
	 * @param WP_Post $post Post object.
	 * @return string
	 */
	private function format_llms_txt_item( WP_Post $post ) {
		$title = html_entity_decode( get_the_title( $post ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		if ( '' === trim( $title ) ) {
			$title = 'Untitled (#' . $post->ID . ')';
		}

		$url = get_permalink( $post );
		if ( $this->settings->get( 'llms_txt_use_md_links', true ) && $this->settings->get( 'enable_md_extension', true ) ) {
			$url = WP_LLM_Markdown_Converter::get_markdown_url( $post );
		}

		$excerpt = WP_LLM_Markdown_Converter::get_clean_excerpt( $post, 28 );
		$meta    = array();

		if ( $this->settings->get( 'llms_txt_include_date', true ) ) {
			$meta[] = get_the_date( 'Y-m-d', $post );
		}

		if ( $this->settings->get( 'llms_txt_include_token_est', true ) ) {
			$tokens = WP_LLM_Markdown_Converter::estimate_tokens( $post->post_content );
			$meta[] = '~' . $tokens . ' tokens';
		}

		$meta_str = ! empty( $meta ) ? ' (' . implode( ', ', $meta ) . ')' : '';
		$desc_str = '' !== $excerpt ? ': ' . $excerpt : '';

		return sprintf( '- [%s](%s)%s%s', $title, $url, $meta_str, $desc_str );
	}

	/**
	 * Query published posts that are not excluded from LLM indexing.
	 *
	 * @param string|array $post_type Post type(s).
	 * @param int          $limit     Max posts.
	 * @param string       $orderby   Orderby field.
	 * @param string       $order     ASC or DESC.
	 * @param array        $excluded  Excluded post IDs.
	 * @return WP_Post[]
	 */
	private function query_posts_for_section( $post_type, $limit, $orderby, $order, $excluded ) {
		if ( empty( $post_type ) ) {
			return array();
		}

		return get_posts(
			array(
				'post_type'      => $post_type,
				'post_status'    => 'publish',
				'posts_per_page' => $limit,
				'orderby'        => $orderby,
				'order'          => $order,
				'post__not_in'   => $excluded, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- Excludes pinned/already-listed entries; list is short.
				'has_password'   => false,
				'meta_query'     => $this->public_exclusion_meta_query(), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Needed to honour the per-post exclusion flag; result sets are small and capped.
			)
		);
	}

	/** Public entries with no exclusion flag, or a false flag. */
	private function public_exclusion_meta_query() {
		return array(
			'relation' => 'OR',
			array( 'key' => '_wp_llm_exclude_from_llm', 'compare' => 'NOT EXISTS' ),
			array( 'key' => '_wp_llm_exclude_from_llm', 'value' => '', 'compare' => '=' ),
			array( 'key' => '_wp_llm_exclude_from_llm', 'value' => '0', 'compare' => '=' ),
		);
	}

	/**
	 * Get globally excluded post IDs; per-post exclusions are applied by the content query.
	 *
	 * @return int[]
	 */
	private function get_excluded_post_ids() {
		$raw_ids = $this->settings->get( 'llms_txt_excluded_ids', '' );
		$ids     = array();

		if ( ! empty( $raw_ids ) ) {
			$parts = explode( ',', $raw_ids );
			foreach ( $parts as $p ) {
				$id = absint( trim( $p ) );
				if ( $id > 0 ) {
					$ids[] = $id;
				}
			}
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * Get eligibility explanation for a pinned post ID.
	 *
	 * @param int $post_id Post ID.
	 * @return array Array with 'eligible' (bool) and 'reason' (string).
	 */
	public function get_pinned_post_eligibility( $post_id ) {
		$post = get_post( (int) $post_id );
		if ( ! $post ) {
			return array(
				'eligible' => false,
				'reason'   => __( 'Post does not exist', 'gatemark' ),
			);
		}

		if ( 'publish' !== $post->post_status ) {
			return array(
				'eligible' => false,
				/* translators: %s: post status */
				'reason'   => sprintf( __( 'Not published (%s)', 'gatemark' ), $post->post_status ),
			);
		}

		if ( ! empty( $post->post_password ) ) {
			return array(
				'eligible' => false,
				'reason'   => __( 'Password protected', 'gatemark' ),
			);
		}

		if ( ! empty( get_post_meta( $post->ID, '_wp_llm_exclude_from_llm', true ) ) ) {
			return array(
				'eligible' => false,
				'reason'   => __( 'Excluded via post settings', 'gatemark' ),
			);
		}

		$excluded_ids = $this->get_excluded_post_ids();
		if ( in_array( $post->ID, $excluded_ids, true ) ) {
			return array(
				'eligible' => false,
				'reason'   => __( 'Excluded by ID in plugin settings', 'gatemark' ),
			);
		}

		$index_types = (array) $this->settings->get( 'llms_txt_post_types', array( 'post', 'page' ) );
		if ( ! in_array( $post->post_type, $index_types, true ) ) {
			return array(
				'eligible' => false,
				/* translators: %s: post type name */
				'reason'   => sprintf( __( 'Post type (%s) not included in index', 'gatemark' ), $post->post_type ),
			);
		}

		return array(
			'eligible' => true,
			'reason'   => __( 'Eligible', 'gatemark' ),
		);
	}

	/**
	 * Check if a post is eligible to appear in the curated index (/llms.txt).
	 *
	 * @param WP_Post $post Post object.
	 * @return bool
	 */
	public function is_post_eligible_for_index( WP_Post $post ) {
		$eligibility = $this->get_pinned_post_eligibility( $post->ID );
		return ! empty( $eligibility['eligible'] );
	}

	/**
	 * Get eligible pinned posts in configured order.
	 *
	 * @return WP_Post[]
	 */
	public function get_eligible_pinned_posts() {
		$pinned_ids = (array) $this->settings->get( 'llms_txt_pinned_post_ids', array() );
		if ( empty( $pinned_ids ) ) {
			return array();
		}

		$posts = array();
		foreach ( $pinned_ids as $pid ) {
			$post = get_post( (int) $pid );
			if ( $post && $this->is_post_eligible_for_index( $post ) ) {
				$posts[] = $post;
			}
		}

		return $posts;
	}
}
