<?php
/**
 * Clean Server-Rendered HTML & Semantic Optimizer for Chat Assistants (ChatGPT-User, Perplexity, etc.).
 *
 * Based on empirical findings that chat assistants fetch standard HTML 99%+ of the time,
 * this class ensures the HTML delivered to AI bots (or all visitors) is lightweight, semantic,
 * free of script/SVG bloat, and enriched with clean Schema.org JSON-LD.
 *
 * @package WP_LLM_Full_Control
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WP_LLM_HTML_Optimizer {

	/**
	 * Settings instance.
	 *
	 * @var WP_LLM_Settings
	 */
	private $settings;

	/**
	 * Bot tracker instance.
	 *
	 * @var WP_LLM_Bot_Tracker|null
	 */
	private $tracker;

	/**
	 * Constructor.
	 *
	 * @param WP_LLM_Settings         $settings Settings instance.
	 * @param WP_LLM_Bot_Tracker|null $tracker  Bot tracker instance.
	 */
	public function __construct( WP_LLM_Settings $settings, $tracker = null ) {
		$this->settings = $settings;
		$this->tracker  = $tracker;

		add_action( 'wp_head', array( $this, 'output_clean_json_ld' ), 6 );
		add_filter( 'the_content', array( $this, 'enhance_semantic_content' ), 99 );
		add_action( 'template_redirect', array( $this, 'maybe_start_html_cleanup_buffer' ), 5 );
	}

	/**
	 * Determine if HTML cleanup should run for the current request.
	 *
	 * @return bool
	 */
	public function should_optimize_html() {
		if ( is_admin() || wp_doing_ajax() || wp_is_json_request() ) {
			return false;
		}

		// Explicit test parameter `?llm_clean_html=1`
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['llm_clean_html'] ) && '1' === $_GET['llm_clean_html'] ) {
			return true;
		}

		if ( $this->settings->get( 'enable_html_cleanup_globally', false ) ) {
			return true;
		}

		if ( $this->settings->get( 'enable_html_cleanup_for_bots', true ) ) {
			$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
			if ( WP_LLM_Robots_Manager::identify_bot_from_ua( $ua ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Emit clean, concise Schema.org JSON-LD for singular posts and pages.
	 */
	public function output_clean_json_ld() {
		if ( ! is_singular() || ! $this->settings->get( 'inject_clean_json_ld', true ) ) {
			return;
		}

		$post = get_queried_object();
		if ( ! ( $post instanceof WP_Post ) || 'publish' !== $post->post_status || ! empty( $post->post_password ) ) {
			return;
		}

		$excluded = get_post_meta( $post->ID, '_wp_llm_exclude_from_llm', true );
		if ( ! empty( $excluded ) ) {
			return;
		}

		$active_seo_plugins = array();
		if ( defined( 'WPSEO_VERSION' ) ) {
			$active_seo_plugins[] = 'Yoast SEO';
		}
		if ( defined( 'RANK_MATH_VERSION' ) ) {
			$active_seo_plugins[] = 'Rank Math';
		}
		if ( defined( 'AIOSEO_VERSION' ) ) {
			$active_seo_plugins[] = 'All in One SEO';
		}

		// If a major SEO plugin is managing Schema graph, avoid injecting duplicate conflicting JSON-LD
		if ( ! empty( $active_seo_plugins ) ) {
			return;
		}
		$schema_type = ( 'page' === $post->post_type ) ? 'WebPage' : 'Article';
		$title       = html_entity_decode( get_the_title( $post ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$excerpt     = WP_LLM_Markdown_Converter::get_clean_excerpt( $post, 45 );
		$author_name = get_the_author_meta( 'display_name', $post->post_author );
		$plain_body  = wp_strip_all_tags( strip_shortcodes( $post->post_content ) );

		$data = array(
			'@context'         => 'https://schema.org',
			'@type'            => $schema_type,
			'headline'         => $title,
			'description'      => $excerpt,
			'url'              => get_permalink( $post ),
			'datePublished'    => get_the_date( 'c', $post ),
			'dateModified'     => get_the_modified_date( 'c', $post ),
			'wordCount'        => WP_LLM_Markdown_Converter::count_words( $plain_body ),
			'inLanguage'       => get_bloginfo( 'language' ),
			'mainEntityOfPage' => array(
				'@type' => 'WebPage',
				'@id'   => get_permalink( $post ),
			),
			'publisher'        => array(
				'@type' => 'Organization',
				'name'  => get_bloginfo( 'name' ),
				'url'   => home_url( '/' ),
			),
		);

		if ( $author_name ) {
			$data['author'] = array(
				'@type' => 'Person',
				'name'  => $author_name,
			);
		}

		if ( $this->settings->get( 'enable_md_extension', true ) ) {
			$data['encoding'] = array(
				'@type'          => 'MediaObject',
				'encodingFormat' => 'text/markdown',
				'contentUrl'     => WP_LLM_Markdown_Converter::get_markdown_url( $post ),
			);
		}

		$tags = get_the_tags( $post->ID );
		if ( ! empty( $tags ) && ! is_wp_error( $tags ) ) {
			$data['keywords'] = implode( ', ', wp_list_pluck( $tags, 'name' ) );
		}

		echo '<script type="application/ld+json" id="wp-llm-json-ld">' . wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP ) . "</script>\n";
	}

	/**
	 * Wrap post content in semantic `itemprop="articleBody"` landmark when configured.
	 *
	 * @param string $content Post HTML content.
	 * @return string
	 */
	public function enhance_semantic_content( $content ) {
		if ( is_admin() || ! is_singular() || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}

		if ( ! $this->settings->get( 'inject_semantic_landmarks', true ) ) {
			return $content;
		}

		$post = get_post();
		if ( ! $post || ! empty( $post->post_password ) ) {
			return $content;
		}

		$summary_block = '';
		$custom_summary = get_post_meta( $post->ID, '_wp_llm_custom_summary', true );
		if ( ! empty( trim( (string) $custom_summary ) ) && $this->should_optimize_html() ) {
			$summary_block = sprintf(
				'<aside class="wp-llm-summary" role="note" aria-label="Article Summary"><strong>Summary:</strong> %s</aside>',
				esc_html( trim( (string) $custom_summary ) )
			);
		}

		return sprintf(
			'<div class="wp-llm-article-body" itemscope itemtype="https://schema.org/Article" data-llm-content="primary">%s<div itemprop="articleBody">%s</div></div>',
			$summary_block,
			$content
		);
	}

	/**
	 * Start output buffering for AI bots (or `?llm_clean_html=1`) to strip scripts, styles, SVGs,
	 * and HTML comments that waste LLM tokens and obscure core article text.
	 */
	public function maybe_start_html_cleanup_buffer() {
		if ( ! $this->should_optimize_html() ) {
			return;
		}

		// Log HTML bot visit if applicable
		if ( $this->tracker ) {
			$post_id = is_singular() ? get_queried_object_id() : 0;
			$this->tracker->log_request( 'html_optimized', $post_id );
		}

		if ( ! $this->settings->get( 'enable_html_cleanup_globally', false ) ) {
			if ( ! defined( 'DONOTCACHEPAGE' ) ) {
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Standard constant checked by WordPress page-caching plugins to bypass caching for bot-specific HTML responses.
				define( 'DONOTCACHEPAGE', true );
			}
			if ( ! headers_sent() ) {
				header( 'Vary: User-Agent', false );
			}
		}

		if ( ! headers_sent() ) {
			header( 'X-LLM-HTML-Optimized: true' );
		}

		// Use WordPress 6.9+ core-managed template enhancement output buffer instead of an unclosed ob_start().
		add_filter( 'wp_template_enhancement_output_buffer', array( $this, 'sanitize_html_buffer_for_llm' ) );
	}

	/**
	 * Output buffer callback that cleans HTML for AI chat assistants.
	 *
	 * @param string $buffer Full HTML response buffer.
	 * @return string Sanitized HTML buffer.
	 */
	public function sanitize_html_buffer_for_llm( $buffer ) {
		if ( empty( $buffer ) || false === stripos( $buffer, '<html' ) ) {
			return $buffer;
		}

		if ( ! $this->settings->get( 'strip_inline_scripts_for_bots', true ) ) {
			return $buffer;
		}

		$original = $buffer;

		// 1. Preserve `<script type="application/ld+json">...</script>` while removing all executable JS `<script>` tags
		$ld_json_blocks = array();
		$buffer         = preg_replace_callback(
			'#<script\b[^>]*type=["\']application/ld\+json["\'][^>]*>.*?</script>#is',
			function ( $matches ) use ( &$ld_json_blocks ) {
				$placeholder                     = '<!--WP_LLM_LD_JSON_' . count( $ld_json_blocks ) . '-->';
				$ld_json_blocks[ $placeholder ] = $matches[0];
				return $placeholder;
			},
			$buffer
		);

		// 2. Strip all remaining <script>, <style>, <svg>, <noscript>, and <iframe...> tags
		if ( ! is_string( $buffer ) ) {
			return $original;
		}
		$patterns = array(
			'#<script\b[^>]*>.*?</script>#is',
			'#<style\b[^>]*>.*?</style>#is',
			'#<svg\b[^>]*>.*?</svg>#is',
			'#<noscript\b[^>]*>.*?</noscript>#is',
			// 3. Strip HTML comments (except our LD+JSON placeholders)
			'#<!--(?!WP_LLM_LD_JSON_).*?-->#s',
		);
		foreach ( $patterns as $pattern ) {
			$buffer = preg_replace( $pattern, '', $buffer );
			if ( ! is_string( $buffer ) ) {
				return $original;
			}
		}

		// 4. Restore JSON-LD blocks
		if ( ! empty( $ld_json_blocks ) ) {
			$buffer = strtr( $buffer, $ld_json_blocks );
		}

		// 5. Collapse excessive blank lines
		$buffer = preg_replace( "/\n{3,}/", "\n\n", (string) $buffer );

		// A failed regex (e.g. pcre.backtrack_limit on a huge page) returns null/empty; never blank the page.
		if ( ! is_string( $buffer ) || '' === $buffer ) {
			return $original;
		}

		return $buffer;
	}
}
