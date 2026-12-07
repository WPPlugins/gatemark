<?php
/**
 * HTTP Content Negotiation (`Accept: text/markdown`), `.md` URL suffix routing,
 * query parameter handling, and `<link rel="alternate" type="text/markdown">` discovery.
 *
 * Implements the coding-agent optimization strategy based on modern LLM traffic research.
 *
 * @package WP_LLM_Full_Control
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WP_LLM_Content_Negotiation {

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
	 * Whether the current request was explicitly routed via `.md` URL extension.
	 *
	 * @var bool
	 */
	private $is_md_extension_request = false;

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

		add_action( 'init', array( $this, 'register_query_vars' ) );
		add_filter( 'do_parse_request', array( $this, 'intercept_md_extension_early' ), 10, 3 );
		add_action( 'send_headers', array( $this, 'send_discovery_headers' ) );
		add_action( 'wp_head', array( $this, 'output_alternate_link_tag' ), 5 );
		add_action( 'template_redirect', array( $this, 'maybe_serve_markdown' ), 1 );

		// Per-post and global Markdown cache invalidation.
		add_action( 'save_post', array( $this, 'invalidate_post_markdown_cache' ) );
		add_action( 'deleted_post', array( $this, 'invalidate_post_markdown_cache' ) );
		add_action( 'added_post_meta', array( $this, 'maybe_invalidate_on_meta_change' ), 10, 4 );
		add_action( 'updated_post_meta', array( $this, 'maybe_invalidate_on_meta_change' ), 10, 4 );
		add_action( 'deleted_post_meta', array( $this, 'maybe_invalidate_on_meta_change' ), 10, 4 );
		add_action( 'set_object_terms', array( $this, 'invalidate_post_markdown_cache' ) );
		add_action( 'wp_llm_flush_caches', array( $this, 'flush_all_markdown_caches' ) );
		add_action( 'update_option_blogname', array( $this, 'flush_all_markdown_caches' ) );
		add_action( 'profile_update', array( $this, 'flush_all_markdown_caches' ) );
	}

	/**
	 * Register custom query variables.
	 */
	public function register_query_vars() {
		add_rewrite_tag( '%wp_llm_md%', '([^&]+)' );
	}

	/**
	 * Intercept `.md` URL suffix early so any post or page URL ending in `.md` or `/index.md`
	 * resolves cleanly to the underlying WordPress post/page without requiring complex rewrite rules.
	 *
	 * @param bool   $continue         Whether to parse the request.
	 * @param WP     $wp               Current WordPress environment instance.
	 * @param mixed  $extra_query_vars Extra query vars.
	 * @return bool
	 */
	public function intercept_md_extension_early( $continue, $wp, $extra_query_vars ) {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		if ( ! in_array( $method, array( 'GET', 'HEAD' ), true ) ) {
			return $continue;
		}
		if ( is_admin() || ! $this->settings->get( 'enable_md_extension', true ) ) {
			return $continue;
		}

		$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$parsed_path = wp_parse_url( $request_uri, PHP_URL_PATH );
		if ( empty( $parsed_path ) ) {
			return $continue;
		}

		// Do not intercept llms.txt or static wp-content/wp-includes files
		if ( preg_match( '#^/(wp-content|wp-includes|wp-admin)/#i', $parsed_path ) ) {
			return $continue;
		}

		// Match URLs ending with `/index.md` or `.md`
		if ( preg_match( '#^(.+?)(?:/index)?\.md$#i', $parsed_path, $matches ) ) {
			$clean_path = $matches[1];
			if ( '' === $clean_path ) {
				$clean_path = '/';
			}

			$this->is_md_extension_request = true;

			// Rewrite $_SERVER['REQUEST_URI'] so WordPress's native WP::parse_request() resolves the exact post/page
			$query_string = wp_parse_url( $request_uri, PHP_URL_QUERY );
			$new_uri      = trailingslashit( $clean_path ) . ( $query_string ? '?' . $query_string : '' );
			$_SERVER['REQUEST_URI'] = $new_uri;
		}

		return $continue;
	}

	/**
	 * Check whether the current HTTP request is asking for Markdown via:
	 * 1. `.md` URL extension
	 * 2. `?format=markdown` (or `?format=md`) query parameter
	 * 3. `Accept: text/markdown` or `Accept: text/x-markdown` HTTP content negotiation
	 *
	 * @return string|false Trigger mechanism ('md_extension', 'query_param', 'accept_header') or false.
	 */
	public function detect_markdown_request() {
		if ( $this->is_md_extension_request && $this->settings->get( 'enable_md_extension', true ) ) {
			return 'md_extension';
		}

		if ( $this->settings->get( 'enable_query_param', true ) ) {
			$param_name = $this->settings->get( 'query_param_name', 'format' );
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( isset( $_GET[ $param_name ] ) && is_string( $_GET[ $param_name ] ) ) {
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$val = strtolower( sanitize_text_field( wp_unslash( $_GET[ $param_name ] ) ) );
				if ( in_array( $val, array( 'md', 'markdown', 'text/markdown', 'application/markdown' ), true ) ) {
					return 'query_param';
				}
			}
		}

		if ( $this->settings->get( 'enable_accept_markdown', true ) ) {
			$accept = isset( $_SERVER['HTTP_ACCEPT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_ACCEPT'] ) ) : '';
			if ( $this->accept_header_prefers_markdown( $accept ) ) {
				return 'accept_header';
			}
		}

		return false;
	}

	/**
	 * Parse raw Accept header into structured array of entries with q values per RFC 9110.
	 *
	 * @param string $accept Raw Accept header.
	 * @return array
	 */
	public function parse_accept_header( $accept ) {
		$entries = array();
		$parts   = explode( ',', strtolower( trim( $accept ) ) );

		foreach ( $parts as $part ) {
			$part = trim( $part );
			if ( '' === $part ) {
				continue;
			}
			$segments = explode( ';', $part );
			$type     = trim( $segments[0] );
			$q        = 1.0;

			foreach ( array_slice( $segments, 1 ) as $param ) {
				$param = trim( $param );
				if ( 0 === strpos( $param, 'q=' ) ) {
					$n = (float) substr( $param, 2 );
					if ( is_finite( $n ) && $n >= 0.0 ) {
						$q = $n;
					}
				}
			}

			$entries[] = array(
				'type' => $type,
				'q'    => $q,
			);
		}

		return empty( $entries ) ? array( array( 'type' => '*/*', 'q' => 1.0 ) ) : $entries;
	}

	/**
	 * Calculate effective quality value for a candidate MIME type per RFC 9110 specificity rules.
	 *
	 * Specificity:
	 * 3 = exact match (e.g. 'text/markdown')
	 * 2 = range match (e.g. 'text/*')
	 * 1 = wildcard match (e.g. all media types)
	 *
	 * @param array  $entries   Parsed accept entries.
	 * @param string $candidate MIME type to evaluate.
	 * @return float
	 */
	public function quality_for_mime( $entries, $candidate ) {
		$parts     = explode( '/', $candidate );
		$primary   = $parts[0];
		$best_spec = -1;
		$best_q    = 0.0;

		foreach ( $entries as $entry ) {
			$type = $entry['type'];
			$q    = $entry['q'];
			$spec = -1;

			if ( $type === $candidate ) {
				$spec = 3;
			} elseif ( $type === $primary . '/*' ) {
				$spec = 2;
			} elseif ( '*/*' === $type ) {
				$spec = 1;
			}

			if ( $spec < 0 ) {
				continue;
			}

			if ( $spec > $best_spec || ( $spec === $best_spec && $q > $best_q ) ) {
				$best_spec = $spec;
				$best_q    = $q;
			}
		}

		return $best_q;
	}

	/**
	 * Check if the accept header explicitly listed a candidate MIME type.
	 *
	 * @param array  $entries   Parsed entries.
	 * @param string $candidate MIME type.
	 * @return bool
	 */
	public function has_explicit_type( $entries, $candidate ) {
		foreach ( $entries as $entry ) {
			if ( $entry['type'] === $candidate && $entry['q'] > 0 ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Parse an HTTP `Accept` header and determine if `text/markdown` or `text/x-markdown`
	 * is explicitly requested with higher or equal priority than `text/html`.
	 *
	 * @param string $accept_header Raw HTTP Accept header string.
	 * @return bool
	 */
	public function accept_header_prefers_markdown( $accept_header ) {
		if ( empty( $accept_header ) ) {
			return false;
		}

		$entries = $this->parse_accept_header( $accept_header );
		$has_md  = $this->has_explicit_type( $entries, 'text/markdown' )
			|| $this->has_explicit_type( $entries, 'text/x-markdown' )
			|| $this->has_explicit_type( $entries, 'application/markdown' );

		if ( ! $has_md ) {
			return false;
		}

		$md_q = max(
			$this->quality_for_mime( $entries, 'text/markdown' ),
			$this->quality_for_mime( $entries, 'text/x-markdown' ),
			$this->quality_for_mime( $entries, 'application/markdown' )
		);
		$html_q = $this->quality_for_mime( $entries, 'text/html' );

		return ( $md_q > 0.0 && $md_q >= $html_q );
	}

	/**
	 * Send `Vary: Accept` and HTTP `Link` headers on negotiable singular pages.
	 */
	public function send_discovery_headers() {
		if ( is_admin() || headers_sent() ) {
			return;
		}

		$is_negotiable_target = false;
		if ( is_singular() ) {
			$post = get_queried_object();
			if ( $post instanceof WP_Post && $this->is_post_eligible_for_markdown( $post ) ) {
				$is_negotiable_target = true;
				if ( $this->settings->get( 'add_http_link_header', true ) && ! $this->detect_markdown_request() ) {
					$md_url = WP_LLM_Markdown_Converter::get_markdown_url( $post );
					if ( $md_url ) {
						header( sprintf( 'Link: <%s>; rel="alternate"; type="text/markdown"', esc_url_raw( $md_url ) ), false );
					}
				}
			}
		} elseif ( ( is_home() || is_front_page() || is_archive() ) && $this->settings->get( 'enable_archive_markdown', true ) ) {
			$is_negotiable_target = true;
		}

		// Only emit Vary: Accept on endpoints that actually support Markdown negotiation, preserving CDN cache ratio!
		if ( $is_negotiable_target && $this->settings->get( 'send_vary_accept_header', true ) && $this->settings->get( 'enable_accept_markdown', true ) ) {
			header( 'Vary: Accept', false );
		}
	}

	/**
	 * Output `<link rel="alternate" type="text/markdown" href="..." />` in HTML `<head>`.
	 */
	public function output_alternate_link_tag() {
		if ( ! is_singular() || ! $this->settings->get( 'add_alternate_link_tag', true ) ) {
			return;
		}

		$post = get_queried_object();
		if ( ! ( $post instanceof WP_Post ) || ! $this->is_post_eligible_for_markdown( $post ) ) {
			return;
		}

		$md_url = WP_LLM_Markdown_Converter::get_markdown_url( $post );
		if ( ! $md_url ) {
			return;
		}

		printf(
			'<link rel="alternate" type="text/markdown" title="%s (Markdown)" href="%s" />' . "\n",
			esc_attr( get_the_title( $post ) ),
			esc_url( $md_url )
		);
	}

	/**
	 * Check if a post is eligible to be served as Markdown.
	 *
	 * @param WP_Post $post Post object.
	 * @return bool
	 */
	public function is_post_eligible_for_markdown( WP_Post $post ) {
		if ( 'publish' !== $post->post_status || ! empty( $post->post_password ) ) {
			return false;
		}

		if ( function_exists( 'is_post_type_viewable' ) && ! is_post_type_viewable( $post->post_type ) ) {
			return false;
		}

		// Check per-post exclusion meta
		$excluded = get_post_meta( $post->ID, '_wp_llm_exclude_from_llm', true );
		if ( ! empty( $excluded ) ) {
			return false;
		}

		$allowed_types = $this->settings->get( 'markdown_post_types', array( 'post', 'page' ) );
		return in_array( $post->post_type, (array) $allowed_types, true );
	}

	/**
	 * Invalidate the cached Markdown transient for a single post.
	 *
	 * @param int $post_id Post ID.
	 */
	public function invalidate_post_markdown_cache( $post_id ) {
		$post_id = absint( $post_id );
		if ( $post_id > 0 ) {
			delete_transient( 'wp_llm_md_' . $post_id );
		}
	}

	/**
	 * Invalidate cached Markdown when relevant post meta changes.
	 *
	 * @param int    $meta_id    Meta ID.
	 * @param int    $object_id  Post ID.
	 * @param string $meta_key   Meta key.
	 * @param mixed  $meta_value Meta value.
	 */
	public function maybe_invalidate_on_meta_change( $meta_id, $object_id, $meta_key, $meta_value = null ) {
		if ( 0 === strpos( (string) $meta_key, '_wp_llm_' ) || '_thumbnail_id' === $meta_key ) {
			$this->invalidate_post_markdown_cache( $object_id );
			return;
		}
		$custom_keys = (string) $this->settings->get( 'frontmatter_custom_keys', '' );
		if ( '' !== $custom_keys ) {
			$keys = array_filter( array_map( 'trim', explode( ',', $custom_keys ) ) );
			if ( in_array( $meta_key, $keys, true ) ) {
				$this->invalidate_post_markdown_cache( $object_id );
			}
		}
	}

	/**
	 * Bump the global Markdown cache epoch so all cached post Markdown entries invalidate immediately
	 * without leaving orphaned keys in wp_options.
	 */
	public function flush_all_markdown_caches() {
		update_option( 'wp_llm_md_cache_version', (string) microtime( true ), false );
	}

	/**
	 * Check whether parsed Gutenberg blocks (including nested innerBlocks) contain
	 * any dynamic block or reusable synced pattern (`core/block`).
	 *
	 * @param array                  $blocks   Parsed block array from parse_blocks().
	 * @param WP_Block_Type_Registry $registry Block type registry instance.
	 * @return bool
	 */
	private function blocks_contain_dynamic_content( array $blocks, WP_Block_Type_Registry $registry ) {
		foreach ( $blocks as $block ) {
			if ( ! empty( $block['blockName'] ) ) {
				$name = (string) $block['blockName'];
				if ( 'core/block' === $name ) {
					return true;
				}
				$registered = $registry->get_registered( $name );
				if ( $registered && $registered->is_dynamic() ) {
					return true;
				}
			}
			if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				if ( $this->blocks_contain_dynamic_content( $block['innerBlocks'], $registry ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Whether a post's rendered Markdown depends only on stored content, so it can be cached.
	 *
	 * Logged-in requests, executable registered shortcodes, and dynamic or synced blocks
	 * can output visitor-specific data and are never stored in the shared transient.
	 *
	 * @param WP_Post $post Post object.
	 * @return bool
	 */
	public function is_markdown_cacheable( WP_Post $post ) {
		if ( is_user_logged_in() || ( defined( 'LOGGED_IN_COOKIE' ) && ! empty( $_COOKIE[ LOGGED_IN_COOKIE ] ) ) ) {
			return false;
		}
		if ( $this->settings->get( 'include_comments_in_md', false ) ) {
			return false;
		}
		$content = (string) $post->post_content;
		if ( 'execute' === $this->settings->get( 'process_shortcodes', 'execute' ) && false !== strpos( $content, '[' ) ) {
			global $shortcode_tags;
			if ( ! empty( $shortcode_tags ) && is_array( $shortcode_tags ) ) {
				// Mirror WordPress core do_shortcode() tag extraction so all valid shortcode names (including colons, dots, etc.) are matched.
				$matched = preg_match_all( '@\[([^<>&/\[\]\x00-\x20=]++)@', $content, $matches );
				if ( false === $matched ) {
					return false;
				}
				if ( $matched > 0 && ! empty( array_intersect( array_keys( $shortcode_tags ), $matches[1] ) ) ) {
					return false;
				}
			}
		}
		if ( function_exists( 'has_blocks' ) && has_blocks( $content ) && function_exists( 'parse_blocks' ) && class_exists( 'WP_Block_Type_Registry' ) ) {
			$registry = WP_Block_Type_Registry::get_instance();
			if ( $this->blocks_contain_dynamic_content( parse_blocks( $content ), $registry ) ) {
				return false;
			}
		}
		return (bool) apply_filters( 'wp_llm_cache_markdown', true, $post );
	}

	/**
	 * Get a post's Markdown, using a deterministic per-post transient with an embedded validation hash.
	 *
	 * @param WP_Post $post Post object.
	 * @return string
	 */
	private function get_post_markdown( WP_Post $post ) {
		if ( ! $this->is_markdown_cacheable( $post ) ) {
			return $this->converter->post_to_markdown( $post );
		}

		$settings_hash = md5( (string) wp_json_encode( $this->settings->get_all() ) );
		$cache_version = (string) get_option( 'wp_llm_md_cache_version', '1' );
		$version_hash  = md5(
			$post->ID . '|' .
			$post->post_modified_gmt . '|' .
			$settings_hash . '|' .
			$cache_version . '|' .
			WP_LLM_FULL_CONTROL_VERSION . '|' .
			get_option( 'home' ) . '|' .
			get_option( 'blogname' ) . '|' .
			get_locale()
		);

		$key    = 'wp_llm_md_' . (int) $post->ID;
		$cached = get_transient( $key );
		if ( is_array( $cached ) && isset( $cached['hash'], $cached['markdown'] ) && $cached['hash'] === $version_hash && is_string( $cached['markdown'] ) && '' !== $cached['markdown'] ) {
			return $cached['markdown'];
		}

		$markdown = $this->converter->post_to_markdown( $post );
		if ( '' !== $markdown ) {
			set_transient(
				$key,
				array(
					'hash'     => $version_hash,
					'markdown' => $markdown,
				),
				12 * HOUR_IN_SECONDS
			);
		}
		return $markdown;
	}

	/**
	 * Intercept template rendering when a Markdown representation was requested.
	 */
	public function maybe_serve_markdown() {
		// Leave write requests to WordPress and other plugins, such as checkout handlers.
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		if ( ! in_array( $method, array( 'GET', 'HEAD' ), true ) ) {
			return;
		}
		// 406 Not Acceptable when neither HTML nor Markdown is acceptable (per RFC 9110 & acceptmarkdown.com)
		if ( $this->settings->get( 'enable_accept_markdown', true ) && ! $this->detect_markdown_request() ) {
			$accept = isset( $_SERVER['HTTP_ACCEPT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_ACCEPT'] ) ) : '';
			if ( '' !== trim( $accept ) && is_singular() ) {
				$entries = $this->parse_accept_header( $accept );
				if ( ! empty( $entries ) ) {
					$html_q = $this->quality_for_mime( $entries, 'text/html' );
					$md_q   = max( $this->quality_for_mime( $entries, 'text/markdown' ), $this->quality_for_mime( $entries, 'text/x-markdown' ), $this->quality_for_mime( $entries, 'application/markdown' ) );

					if ( $html_q <= 0.0 && $md_q <= 0.0 ) {
						$post = get_queried_object();
						if ( $post instanceof WP_Post && $this->is_post_eligible_for_markdown( $post ) ) {
							status_header( 406 );
							header( 'Content-Type: text/plain; charset=UTF-8' );
							if ( $this->settings->get( 'send_vary_accept_header', true ) ) {
								header( 'Vary: Accept', false );
							}
							$html_url = get_permalink( $post );
							$md_url   = WP_LLM_Markdown_Converter::get_markdown_url( $post );
							if ( $html_url && $md_url ) {
								header( sprintf( 'Link: <%s>; rel="alternate"; type="text/html", <%s>; rel="alternate"; type="text/markdown"', esc_url_raw( $html_url ), esc_url_raw( $md_url ) ), false );
							}
							echo "406 Not Acceptable: Supported formats are text/html and text/markdown.\n";
							exit;
						}
					}
				}
			}
		}
		$trigger = $this->detect_markdown_request();
		if ( ! $trigger ) {
			return;
		}

		$markdown = '';
		$post_id  = 0;

		if ( is_singular() ) {
			$post = get_queried_object();
			if ( $post instanceof WP_Post && $this->is_post_eligible_for_markdown( $post ) ) {
				$post_id  = $post->ID;
				$markdown = $this->get_post_markdown( $post );
			} else {
				status_header( 404 );
				header( 'Content-Type: text/markdown; charset=UTF-8' );
				echo "# 404 Not Found\n\nThe requested Markdown resource is not available or has been excluded from LLM indexing.\n";
				exit;
			}
		} elseif ( ( is_home() || is_front_page() || is_archive() ) && $this->settings->get( 'enable_archive_markdown', true ) ) {
			$markdown = $this->converter->archive_to_markdown();
		} else {
			return;
		}

		if ( '' === $markdown ) {
			return;
		}

		// Log the Markdown request in Bot Tracker
		if ( $this->tracker ) {
			$this->tracker->log_request( 'markdown_' . $trigger, $post_id );
		}

		// Disable page caching for dynamic content negotiation response
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Standard constant checked by WordPress page-caching plugins to bypass caching for negotiated responses.
			define( 'DONOTCACHEPAGE', true );
		}

		// Shortcodes and dynamic blocks can vary with request state, so default to no shared caching.
		// Sites with static content behind a CDN can relax this, e.g. 'public, max-age=600'.
		$cache_control = trim( preg_replace( '/[\r\n]+/', '', (string) apply_filters( 'wp_llm_markdown_cache_control', 'private, no-store', $post_id, $trigger ) ) );
		if ( '' === $cache_control ) {
			$cache_control = 'private, no-store';
		}

		// The representation can change independently of post_modified; use its content hash.
		$etag = 'W/"' . md5( $markdown ) . '"';
		$if_none_match = isset( $_SERVER['HTTP_IF_NONE_MATCH'] ) ? trim( sanitize_text_field( wp_unslash( $_SERVER['HTTP_IF_NONE_MATCH'] ) ) ) : '';
		$tags = array_map( 'trim', explode( ',', $if_none_match ) );
		$tags = array_map( function ( $tag ) { return preg_replace( '/^W\//', '', $tag ); }, $tags );
		if ( in_array( '*', $tags, true ) || in_array( preg_replace( '/^W\//', '', $etag ), $tags, true ) ) {
			status_header( 304 );
			header( 'ETag: ' . $etag );
			header( 'Cache-Control: ' . $cache_control, true );
			if ( $this->settings->get( 'send_vary_accept_header', true ) ) {
				header( 'Vary: Accept', false );
			}
			exit;
		}

		$tokens = WP_LLM_Markdown_Converter::estimate_tokens( $markdown );

		$markdown_type = 'text/markdown';
		if ( 'accept_header' === $trigger ) {
			$accept = isset( $_SERVER['HTTP_ACCEPT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_ACCEPT'] ) ) : '';
			$entries = $this->parse_accept_header( $accept );
			$best_quality = -1.0;
			foreach ( array( 'text/markdown', 'text/x-markdown', 'application/markdown' ) as $candidate ) {
				$quality = $this->quality_for_mime( $entries, $candidate );
				if ( $quality > $best_quality ) {
					$markdown_type = $candidate;
					$best_quality = $quality;
				}
			}
		}
		status_header( 200 );
		header( 'Content-Type: ' . $markdown_type . '; charset=UTF-8' );
		if ( $this->settings->get( 'send_vary_accept_header', true ) ) {
			header( 'Vary: Accept', false );
		}
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Markdown-Tokens: ' . $tokens );
		header( 'X-LLM-Trigger: ' . $trigger );
		header( 'ETag: ' . $etag );
		header( 'Access-Control-Allow-Origin: *' );
		header( 'Access-Control-Allow-Methods: GET, HEAD, OPTIONS' );
		header( 'Content-Length: ' . strlen( $markdown ) );
		header( 'Cache-Control: ' . $cache_control, true );

		if ( $post_id > 0 ) {
			$canonical_url = get_permalink( $post_id );
			if ( $canonical_url ) {
				header( sprintf( 'Link: <%s>; rel="canonical", <%s>; rel="alternate"; type="text/html"', esc_url_raw( $canonical_url ), esc_url_raw( $canonical_url ) ), false );
			}
		}

		// Support HEAD requests without body
		$req_method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		if ( 'HEAD' === $req_method ) {
			exit;
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo $markdown;
		exit;
	}
}
