<?php
/**
 * Settings management and configuration registry for LLM Full Control.
 *
 * @package WP_LLM_Full_Control
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WP_LLM_Settings {

	/**
	 * Option key in wp_options table.
	 */
	const OPTION_KEY = 'wp_llm_full_control_settings';

	/**
	 * Singleton instance.
	 *
	 * @var WP_LLM_Settings|null
	 */
	private static $instance = null;

	/**
	 * Cached settings array.
	 *
	 * @var array|null
	 */
	private $settings = null;

	/**
	 * Get singleton instance.
	 *
	 * @return WP_LLM_Settings
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		add_action( 'admin_init', array( $this, 'register_settings' ) );
	}

	/**
	 * Return comprehensive metadata about known AI Bots categorized per empirical research.
	 *
	 * Categories:
	 * - assistant: Live user-triggered browsing / AI search citations (ChatGPT-User, OAI-SearchBot, Perplexity, Claude-Web)
	 * - training: Model pre-training / foundation corpus crawlers (GPTBot, ClaudeBot, Google-Extended, CCBot)
	 * - coding: Developer / coding agents (Claude-Code, Cursor, OpenCode, etc.)
	 *
	 * @return array
	 */
	public static function get_known_bots() {
		return array(
			// 1. Live Chat Assistants & Search Bots (High visibility impact!)
			'ChatGPT-User'       => array(
				'label'       => 'ChatGPT-User (OpenAI Live Assistant)',
				'vendor'      => 'OpenAI',
				'category'    => 'assistant',
				'description' => 'Used when ChatGPT fetches a web page in real-time to answer a user query. Real-world research shows this is the #1 source of real LLM traffic and reads rendered HTML.',
				'default'     => 'allow',
			),
			'OAI-SearchBot'      => array(
				'label'       => 'OAI-SearchBot (OpenAI Search)',
				'vendor'      => 'OpenAI',
				'category'    => 'assistant',
				'description' => 'Indexes sites for search results and citations in ChatGPT Search (not used for training foundation models).',
				'default'     => 'allow',
			),
			'PerplexityBot'      => array(
				'label'       => 'PerplexityBot (Perplexity Search Indexer)',
				'vendor'      => 'Perplexity AI',
				'category'    => 'assistant',
				'description' => 'Crawls pages for Perplexity AI answer engine citations.',
				'default'     => 'allow',
			),
			'Perplexity-User'    => array(
				'label'       => 'Perplexity-User (Perplexity Live Fetch)',
				'vendor'      => 'Perplexity AI',
				'category'    => 'assistant',
				'description' => 'Triggered by live user queries inside Perplexity AI.',
				'default'     => 'allow',
			),
			'Claude-Web'         => array(
				'label'       => 'Claude-Web (Anthropic Live Web Fetch)',
				'vendor'      => 'Anthropic',
				'category'    => 'assistant',
				'description' => 'Used by Claude for live user-directed web browsing and citations.',
				'default'     => 'allow',
			),
			'Claude-SearchBot'   => array(
				'label'       => 'Claude-SearchBot (Anthropic Search)',
				'vendor'      => 'Anthropic',
				'category'    => 'assistant',
				'description' => 'Indexes web content for Claude search grounding.',
				'default'     => 'allow',
			),
			'DuckAssistBot'      => array(
				'label'       => 'DuckAssistBot (DuckDuckGo AI Assist)',
				'vendor'      => 'DuckDuckGo',
				'category'    => 'assistant',
				'description' => 'Fetches sources for DuckDuckGo AI-assisted answers.',
				'default'     => 'allow',
			),
			'TavilyBot'          => array(
				'label'       => 'TavilyBot (Tavily AI Search Agent)',
				'vendor'      => 'Tavily',
				'category'    => 'assistant',
				'description' => 'Real-time web search engine optimized for AI agents and LLM tool calling.',
				'default'     => 'allow',
			),
			'ExaBot'             => array(
				'label'       => 'ExaBot (Exa AI Search & Embeddings)',
				'vendor'      => 'Exa.ai',
				'category'    => 'assistant',
				'description' => 'Neural embeddings crawler used for AI agent web search and semantic retrieval.',
				'default'     => 'allow',
			),

			// 2. Foundation Model Training Crawlers
			'GPTBot'             => array(
				'label'       => 'GPTBot (OpenAI Training Crawler)',
				'vendor'      => 'OpenAI',
				'category'    => 'training',
				'description' => 'Crawls content to train OpenAI generative foundation models.',
				'default'     => 'allow',
			),
			'ClaudeBot'          => array(
				'label'       => 'ClaudeBot (Anthropic Training Crawler)',
				'vendor'      => 'Anthropic',
				'category'    => 'training',
				'description' => 'Crawls content for Anthropic model training.',
				'default'     => 'allow',
			),
			'DeepSeekBot'        => array(
				'label'       => 'DeepSeekBot (DeepSeek AI Crawler)',
				'vendor'      => 'DeepSeek',
				'category'    => 'training',
				'description' => 'Crawls web pages for DeepSeek reasoning and foundation models.',
				'default'     => 'allow',
			),
			'MistralBot'         => array(
				'label'       => 'MistralBot (Mistral AI Crawler)',
				'vendor'      => 'Mistral AI',
				'category'    => 'training',
				'description' => 'Crawls content to train Mistral and Le Chat generative models.',
				'default'     => 'allow',
			),
			'GrokBot'            => array(
				'label'       => 'GrokBot (xAI / Grok Crawler)',
				'vendor'      => 'xAI',
				'category'    => 'training',
				'description' => 'Web crawler operated by xAI for Grok real-time grounding and training.',
				'default'     => 'allow',
			),
			'Google-Extended'    => array(
				'label'       => 'Google-Extended (Gemini Training Control)',
				'vendor'      => 'Google',
				'category'    => 'training',
				'description' => 'Controls whether Google can use content to train Gemini models (does not affect Google Search indexing).',
				'default'     => 'allow',
			),
			'Applebot-Extended'  => array(
				'label'       => 'Applebot-Extended (Apple Intelligence)',
				'vendor'      => 'Apple',
				'category'    => 'training',
				'description' => 'Controls whether Apple can use content to train Apple Intelligence foundation models.',
				'default'     => 'allow',
			),
			'Meta-ExternalAgent' => array(
				'label'       => 'Meta-ExternalAgent (Meta AI / Llama)',
				'vendor'      => 'Meta',
				'category'    => 'training',
				'description' => 'Crawls web pages for Meta AI models and services.',
				'default'     => 'allow',
			),
			'CCBot'              => array(
				'label'       => 'CCBot (Common Crawl)',
				'vendor'      => 'Common Crawl',
				'category'    => 'training',
				'description' => 'Open repository of web crawl data widely used to train LLMs.',
				'default'     => 'allow',
			),
			'Bytespider'         => array(
				'label'       => 'Bytespider (ByteDance / Doubao)',
				'vendor'      => 'ByteDance',
				'category'    => 'training',
				'description' => 'Web crawler operated by ByteDance for LLM training.',
				'default'     => 'allow',
			),
			'Amazonbot'          => array(
				'label'       => 'Amazonbot (Alexa / Amazon AI)',
				'vendor'      => 'Amazon',
				'category'    => 'training',
				'description' => 'Amazon web crawler used for Alexa answers and AI indexing.',
				'default'     => 'allow',
			),
			'cohere-ai'          => array(
				'label'       => 'cohere-ai (Cohere)',
				'vendor'      => 'Cohere',
				'category'    => 'training',
				'description' => 'Fetches data for Cohere enterprise models and RAG.',
				'default'     => 'allow',
			),
		);
	}

	/**
	 * Get default settings array.
	 *
	 * @return array
	 */
	public static function get_defaults() {
		$bot_rules   = array();
		$custom_path = array();
		foreach ( self::get_known_bots() as $bot_ua => $meta ) {
			$bot_rules[ $bot_ua ]   = $meta['default'];
			$custom_path[ $bot_ua ] = "Allow: /\nDisallow: /wp-admin/";
		}

		return array(
			// Preset Mode
			'preset_mode'                    => 'full_visibility_recommended',

			// 1. Content Negotiation & Markdown Delivery (For Coding Agents: Claude Code, Cursor, OpenCode)
			'enable_accept_markdown'         => true,
			'enable_md_extension'            => true,
			'enable_query_param'             => true,
			'query_param_name'               => 'format',
			'send_vary_accept_header'        => true,
			'add_alternate_link_tag'         => true,
			'add_http_link_header'           => true,
			'markdown_post_types'            => array( 'post', 'page' ),
			'enable_archive_markdown'        => true,
			'llm_cache_control_max_age'      => 3600,

			// 2. Markdown Conversion & Frontmatter Formatting
			'include_frontmatter'            => true,
			'frontmatter_fields'             => array(
				'title',
				'url',
				'date',
				'modified',
				'author',
				'excerpt',
				'categories',
				'tags',
				'word_count',
				'estimated_tokens',
				'license',
			),
			'frontmatter_custom_keys'        => '',
			'content_license'                => 'All Rights Reserved',
			'tokenizer_model'                => 'standard', // 'standard', 'conservative', 'multilingual'
			'normalize_headings'             => true,
			'heading_style'                  => 'atx', // 'atx' (#) or 'setext' (===)
			'code_fence_style'               => 'backticks', // 'backticks' (```) or 'tildes' (~~~)
			'bullet_list_marker'             => '-', // '-', '*', '+'
			'process_shortcodes'             => 'execute', // 'execute', 'strip', 'keep'
			'include_featured_image'         => true,
			'include_comments_in_md'         => false,
			'strip_selectors'                => 'nav, aside, footer, form, script, style, noscript, iframe, svg, .sharedaddy, .jp-relatedposts, .wp-post-navigation, .comments-area, .sidebar, .ad-container, .cookie-banner',
			'append_source_footer'           => true,
			'markdown_footer_template'       => "---\n*Source: [{title}]({url}) on {site_name}*",

			// 3. /llms.txt & /llms-full.txt Configuration
			'enable_llms_txt'                => true,
			'enable_llms_full_txt'           => true,
			'llms_txt_title'                 => '', // Empty = falls back to get_bloginfo('name')
			'llms_txt_summary'               => '', // Empty = falls back to get_bloginfo('description')
			'llms_txt_intro'                 => 'This file provides a structured index of content on this site for Large Language Models (LLMs) and AI coding agents. All articles also support `Accept: text/markdown` content negotiation and `.md` URL suffixes.',
			'llms_txt_footer'                => 'For the paginated Markdown corpus, visit `/llms-full.txt`.',
			'llms_txt_post_types'            => array( 'post', 'page' ),
			'llms_txt_group_by'              => 'post_type', // 'post_type', 'category', 'flat'
			'llms_txt_max_items_per_section' => 50,
			'llms_txt_orderby'               => 'date', // 'date', 'modified', 'title', 'menu_order', 'comment_count'
			'llms_txt_order'                 => 'DESC',
			'llms_txt_use_md_links'          => true,
			'llms_txt_include_date'          => true,
			'llms_txt_include_token_est'     => true,
			'llms_txt_custom_links'          => '',
			'llms_txt_pinned_post_ids'       => array(),
			'llms_txt_excluded_ids'          => '',
			'llms_txt_cache_ttl'             => 3600,
			'custom_agent_skills_json'       => '',

			// 4. Clean Server-Rendered HTML for Chat Assistants (ChatGPT-User, Perplexity)
			'enable_html_cleanup_for_bots'   => false,
			'enable_html_cleanup_globally'   => false,
			'strip_inline_scripts_for_bots'  => false,
			'inject_semantic_landmarks'      => true,
			'inject_clean_json_ld'           => true,

			// 5. robots.txt & AI Bot Access Control
			'manage_robots_txt'              => true,
			'enable_content_signals'         => true,
			'send_content_signal_header'     => true,
			'content_signal_search'          => 'yes',
			'content_signal_ai_input'        => 'yes',
			'content_signal_ai_train'        => 'yes',
			'ai_crawl_delay'                 => 0,
			'append_llms_txt_to_robots'      => true,
			'send_x_robots_tag'              => true,
			'bot_rules'                      => $bot_rules,
			'bot_custom_paths'               => $custom_path,
			'custom_robots_rules'            => '',

			// 6. Telemetry, Analytics & Developer Interfaces
			'enable_bot_logging'             => false,
			'trusted_proxy_header'           => '', // '', 'cf-connecting-ip', 'x-forwarded-for', 'x-real-ip'
			'log_retention_days'             => 30,
			'enable_rest_api'                => true,
		);
	}

	/**
	 * Apply a named preset configuration on top of current or default settings.
	 *
	 * @param string $preset Preset identifier.
	 * @param array  $base   Base settings array.
	 * @return array
	 */
	public static function apply_preset( $preset, $base = array() ) {
		$settings                = wp_parse_args( $base, self::get_defaults() );
		$settings['preset_mode'] = $preset;
		$known_bots              = self::get_known_bots();

		switch ( $preset ) {
			case 'full_visibility_recommended':
				$settings['enable_accept_markdown']        = true;
				$settings['enable_md_extension']           = true;
				$settings['enable_query_param']            = true;
				$settings['send_vary_accept_header']       = true;
				$settings['add_alternate_link_tag']        = true;
				$settings['add_http_link_header']          = true;
				$settings['enable_llms_txt']               = true;
				$settings['enable_llms_full_txt']          = true;
				$settings['llms_txt_use_md_links']         = true;
				$settings['llms_txt_include_date']         = true;
				$settings['llms_txt_include_token_est']    = true;
				$settings['enable_html_cleanup_for_bots']  = true;
				$settings['strip_inline_scripts_for_bots'] = true;
				$settings['inject_semantic_landmarks']     = true;
				$settings['inject_clean_json_ld']          = true;
				$settings['manage_robots_txt']             = true;
				$settings['enable_content_signals']        = true;
				$settings['content_signal_search']         = 'yes';
				$settings['content_signal_ai_input']       = 'yes';
				$settings['content_signal_ai_train']       = 'yes';
				foreach ( $known_bots as $ua => $meta ) {
					$settings['bot_rules'][ $ua ] = 'allow';
				}
				break;

			case 'search_only_block_training':
				// Allow live user-triggered search/chat bots + coding agents, disallow foundation training crawlers
				$settings['enable_accept_markdown']       = true;
				$settings['enable_md_extension']          = true;
				$settings['enable_llms_txt']              = true;
				$settings['enable_llms_full_txt']         = false;
				$settings['enable_html_cleanup_for_bots'] = true;
				$settings['manage_robots_txt']            = true;
				$settings['enable_content_signals']       = true;
				$settings['content_signal_search']        = 'yes';
				$settings['content_signal_ai_input']      = 'yes';
				$settings['content_signal_ai_train']      = 'no';
				foreach ( $known_bots as $ua => $meta ) {
					$settings['bot_rules'][ $ua ] = ( 'assistant' === $meta['category'] ) ? 'allow' : 'disallow';
				}
				break;

			case 'developer_docs':
				// Optimized heavily for coding agents (Claude Code, Cursor, OpenCode)
				$settings['enable_accept_markdown']       = true;
				$settings['enable_md_extension']          = true;
				$settings['enable_query_param']           = true;
				$settings['include_frontmatter']          = true;
				$settings['enable_llms_txt']              = true;
				$settings['enable_llms_full_txt']         = true;
				$settings['llms_txt_use_md_links']        = true;
				$settings['llms_txt_include_token_est']   = true;
				$settings['enable_html_cleanup_for_bots'] = true;
				$settings['enable_content_signals']       = true;
				$settings['content_signal_search']        = 'yes';
				$settings['content_signal_ai_input']      = 'yes';
				$settings['content_signal_ai_train']      = 'yes';
				foreach ( $known_bots as $ua => $meta ) {
					$settings['bot_rules'][ $ua ] = 'allow';
				}
				break;

			case 'strict_lockdown':
				// Block all AI bots and disable LLM endpoints
				$settings['enable_accept_markdown']       = false;
				$settings['enable_md_extension']          = false;
				$settings['enable_query_param']           = false;
				$settings['add_alternate_link_tag']       = false;
				$settings['add_http_link_header']         = false;
				$settings['enable_llms_txt']              = false;
				$settings['enable_llms_full_txt']         = false;
				$settings['enable_html_cleanup_for_bots'] = false;
				$settings['manage_robots_txt']            = true;
				$settings['send_x_robots_tag']            = true;
				$settings['enable_content_signals']       = true;
				$settings['content_signal_search']        = 'no';
				$settings['content_signal_ai_input']      = 'no';
				$settings['content_signal_ai_train']      = 'no';
				foreach ( $known_bots as $ua => $meta ) {
					$settings['bot_rules'][ $ua ] = 'disallow';
				}
				break;

			case 'custom':
			default:
				break;
		}

		return $settings;
	}

	/**
	 * Compute a detailed diff between current saved settings and a target preset.
	 *
	 * @param string $preset_name Target preset name.
	 * @param array  $current     Current settings array.
	 * @return array Detailed diff structure organized by categories.
	 */
	public static function diff_preset( $preset_name, $current = array() ) {
		$base      = ! empty( $current ) ? $current : self::get_defaults();
		$candidate = self::apply_preset( $preset_name, $base );

		$field_meta = array(
			'enable_accept_markdown'        => array(
				'category' => 'markdown',
				'label'    => __( 'Accept: text/markdown negotiation', 'gatemark' ),
				'type'     => 'bool',
			),
			'enable_md_extension'           => array(
				'category' => 'markdown',
				'label'    => __( 'Direct .md URL extension', 'gatemark' ),
				'type'     => 'bool',
			),
			'enable_query_param'            => array(
				'category' => 'markdown',
				'label'    => __( 'Query parameter trigger (?format=markdown)', 'gatemark' ),
				'type'     => 'bool',
			),
			'send_vary_accept_header'       => array(
				'category' => 'markdown',
				'label'    => __( 'Send Vary: Accept header', 'gatemark' ),
				'type'     => 'bool',
			),
			'add_alternate_link_tag'        => array(
				'category' => 'markdown',
				'label'    => __( 'HTML <link rel="alternate"> tag', 'gatemark' ),
				'type'     => 'bool',
			),
			'add_http_link_header'          => array(
				'category' => 'markdown',
				'label'    => __( 'HTTP Link header for Markdown', 'gatemark' ),
				'type'     => 'bool',
			),
			'enable_llms_txt'               => array(
				'category' => 'index_corpus',
				'label'    => __( 'Curated /llms.txt index', 'gatemark' ),
				'type'     => 'bool',
			),
			'enable_llms_full_txt'          => array(
				'category' => 'index_corpus',
				'label'    => __( 'Paginated /llms-full.txt corpus', 'gatemark' ),
				'type'     => 'bool',
			),
			'llms_txt_use_md_links'         => array(
				'category' => 'index_corpus',
				'label'    => __( 'Link to .md URLs in /llms.txt', 'gatemark' ),
				'type'     => 'bool',
			),
			'enable_html_cleanup_for_bots'  => array(
				'category' => 'discovery',
				'label'    => __( 'Clean HTML for chat assistants', 'gatemark' ),
				'type'     => 'bool',
			),
			'strip_inline_scripts_for_bots' => array(
				'category' => 'discovery',
				'label'    => __( 'Strip inline scripts for AI bots', 'gatemark' ),
				'type'     => 'bool',
			),
			'inject_semantic_landmarks'     => array(
				'category' => 'discovery',
				'label'    => __( 'Semantic article landmarks', 'gatemark' ),
				'type'     => 'bool',
			),
			'inject_clean_json_ld'          => array(
				'category' => 'discovery',
				'label'    => __( 'Schema.org Article JSON-LD', 'gatemark' ),
				'type'     => 'bool',
			),
			'enable_content_signals'        => array(
				'category' => 'discovery',
				'label'    => __( 'Content-Signal policy', 'gatemark' ),
				'type'     => 'bool',
			),
			'content_signal_search'         => array(
				'category' => 'discovery',
				'label'    => __( 'Content-Signal search directive', 'gatemark' ),
				'type'     => 'text',
			),
			'content_signal_ai_input'       => array(
				'category' => 'discovery',
				'label'    => __( 'Content-Signal ai-input directive', 'gatemark' ),
				'type'     => 'text',
			),
			'content_signal_ai_train'       => array(
				'category' => 'discovery',
				'label'    => __( 'Content-Signal ai-train directive', 'gatemark' ),
				'type'     => 'text',
			),
			'manage_robots_txt'             => array(
				'category' => 'crawler_policy',
				'label'    => __( 'Manage robots.txt rules', 'gatemark' ),
				'type'     => 'bool',
			),
			'send_x_robots_tag'             => array(
				'category' => 'crawler_policy',
				'label'    => __( 'Send X-Robots-Tag: noai', 'gatemark' ),
				'type'     => 'bool',
			),
		);

		$categories = array(
			'markdown'       => array(
				'label'   => __( 'Markdown Delivery & Negotiation', 'gatemark' ),
				'changes' => array(),
			),
			'index_corpus'   => array(
				'label'   => __( 'Curated Index & Corpus', 'gatemark' ),
				'changes' => array(),
			),
			'discovery'      => array(
				'label'   => __( 'Search & AI Discovery', 'gatemark' ),
				'changes' => array(),
			),
			'crawler_policy' => array(
				'label'       => __( 'Crawler Directives & Bot Rules', 'gatemark' ),
				'changes'     => array(),
				'bot_changes' => array(
					'total'       => 0,
					'to_allow'    => array(),
					'to_disallow' => array(),
					'to_custom'   => array(),
					'details'     => array(),
				),
			),
		);

		$total_changes = 0;

		foreach ( $field_meta as $key => $meta ) {
			$cur_val  = isset( $base[ $key ] ) ? $base[ $key ] : false;
			$cand_val = isset( $candidate[ $key ] ) ? $candidate[ $key ] : false;

			if ( 'bool' === $meta['type'] ) {
				$cur_bool  = (bool) $cur_val;
				$cand_bool = (bool) $cand_val;
				if ( $cur_bool !== $cand_bool ) {
					$total_changes++;
					$cat = $meta['category'];
					$categories[ $cat ]['changes'][] = array(
						'key'    => $key,
						'label'  => $meta['label'],
						'before' => $cur_bool ? __( 'Enabled', 'gatemark' ) : __( 'Disabled', 'gatemark' ),
						'after'  => $cand_bool ? __( 'Enabled', 'gatemark' ) : __( 'Disabled', 'gatemark' ),
						'state'  => $cand_bool ? 'enabled' : 'disabled',
					);
				}
			} elseif ( $cur_val !== $cand_val ) {
				$total_changes++;
				$cat = $meta['category'];
				$categories[ $cat ]['changes'][] = array(
					'key'    => $key,
					'label'  => $meta['label'],
					'before' => (string) $cur_val,
					'after'  => (string) $cand_val,
					'state'  => 'changed',
				);
			}
		}

		// Bot rules diff
		$cur_bots  = isset( $base['bot_rules'] ) && is_array( $base['bot_rules'] ) ? $base['bot_rules'] : array();
		$cand_bots = isset( $candidate['bot_rules'] ) && is_array( $candidate['bot_rules'] ) ? $candidate['bot_rules'] : array();
		$known     = self::get_known_bots();

		foreach ( $known as $bot_name => $bot_info ) {
			$b_cur  = isset( $cur_bots[ $bot_name ] ) ? $cur_bots[ $bot_name ] : 'allow';
			$b_cand = isset( $cand_bots[ $bot_name ] ) ? $cand_bots[ $bot_name ] : 'allow';

			if ( $b_cur !== $b_cand ) {
				$total_changes++;
				$categories['crawler_policy']['bot_changes']['total']++;
				if ( 'allow' === $b_cand ) {
					$categories['crawler_policy']['bot_changes']['to_allow'][] = $bot_name;
				} elseif ( 'disallow' === $b_cand ) {
					$categories['crawler_policy']['bot_changes']['to_disallow'][] = $bot_name;
				} else {
					$categories['crawler_policy']['bot_changes']['to_custom'][] = $bot_name;
				}
				$categories['crawler_policy']['bot_changes']['details'][] = array(
					'bot'    => $bot_name,
					'vendor' => isset( $bot_info['vendor'] ) ? $bot_info['vendor'] : '',
					'before' => $b_cur,
					'after'  => $b_cand,
				);
			}
		}

		return array(
			'preset'        => $preset_name,
			'total_changes' => $total_changes,
			'categories'    => $categories,
		);
	}

	/**
	 * Get all settings merged with defaults.
	 *
	 * @param bool $force_refresh Force reload from DB.
	 * @return array
	 */
	public function get_all( $force_refresh = false ) {
		if ( null === $this->settings || $force_refresh ) {
			$saved = get_option( self::OPTION_KEY, null );
			if ( empty( $saved ) || ! is_array( $saved ) ) {
				$legacy = get_option( 'wp_llm_optimizer_settings', null );
				if ( ! empty( $legacy ) && is_array( $legacy ) ) {
					$saved = $legacy;
					update_option( self::OPTION_KEY, $saved );
				} else {
					$saved = array();
				}
			}
			$defaults       = self::get_defaults();
			$this->settings = wp_parse_args( is_array( $saved ) ? $saved : array(), $defaults );

			// Deep-merge bot_rules and bot_custom_paths
			$this->settings['bot_rules']        = wp_parse_args(
				isset( $saved['bot_rules'] ) && is_array( $saved['bot_rules'] ) ? $saved['bot_rules'] : array(),
				$defaults['bot_rules']
			);
			$this->settings['bot_custom_paths'] = wp_parse_args(
				isset( $saved['bot_custom_paths'] ) && is_array( $saved['bot_custom_paths'] ) ? $saved['bot_custom_paths'] : array(),
				$defaults['bot_custom_paths']
			);
		}
		return $this->settings;
	}

	/**
	 * Get a specific setting value.
	 *
	 * @param string $key     Setting key.
	 * @param mixed  $default Fallback default if key not found.
	 * @return mixed
	 */
	public function get( $key, $default = null ) {
		$all = $this->get_all();
		return array_key_exists( $key, $all ) ? $all[ $key ] : $default;
	}

	/**
	 * Update settings in database and clear caches.
	 *
	 * @param array $new_settings Settings to save.
	 * @return bool
	 */
	public function update( $new_settings ) {
		$sanitized      = $this->sanitize_settings( $new_settings );
		$result         = update_option( self::OPTION_KEY, $sanitized );
		$this->settings = $sanitized;
		do_action( 'wp_llm_settings_updated', $sanitized );
		return $result;
	}

	/**
	 * Register setting with WordPress Settings API.
	 */
	public function register_settings() {
		register_setting(
			'wp_llm_full_control_group',
			self::OPTION_KEY,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_settings' ),
				'default'           => self::get_defaults(),
			)
		);
		// Backward compatibility group registration
		register_setting(
			'wp_llm_full_control_group',
			self::OPTION_KEY,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_settings' ),
				'default'           => self::get_defaults(),
			)
		);
	}

	/**
	 * Sanitize and validate settings input.
	 *
	 * @param mixed $input Raw input from form or programmatic update.
	 * @return array
	 */
	public function sanitize_settings( $input ) {
		if ( ! is_array( $input ) ) {
			return self::get_defaults();
		}

		// Check if user requested applying a quick preset directly
		if ( ! empty( $input['_apply_preset'] ) && 'custom' !== $input['_apply_preset'] ) {
			$preset_name = sanitize_key( $input['_apply_preset'] );
			$applied     = self::apply_preset( $preset_name, $this->get_all() );
			do_action( 'wp_llm_flush_caches' );
			return $applied;
		}

		$defaults = self::get_defaults();
		$clean    = array();

		// Preset mode
		$valid_presets        = array( 'custom', 'full_visibility_recommended', 'search_only_block_training', 'developer_docs', 'strict_lockdown' );
		$clean['preset_mode'] = ( isset( $input['preset_mode'] ) && in_array( $input['preset_mode'], $valid_presets, true ) )
			? $input['preset_mode']
			: 'custom';

		// Boolean toggles
		$bool_keys = array(
			'enable_accept_markdown',
			'enable_md_extension',
			'enable_query_param',
			'send_vary_accept_header',
			'add_alternate_link_tag',
			'add_http_link_header',
			'enable_archive_markdown',
			'include_frontmatter',
			'normalize_headings',
			'include_featured_image',
			'include_comments_in_md',
			'append_source_footer',
			'enable_llms_txt',
			'enable_llms_full_txt',
			'llms_txt_use_md_links',
			'llms_txt_include_date',
			'llms_txt_include_token_est',
			'enable_html_cleanup_for_bots',
			'enable_html_cleanup_globally',
			'strip_inline_scripts_for_bots',
			'inject_semantic_landmarks',
			'inject_clean_json_ld',
			'manage_robots_txt',
			'enable_content_signals',
			'send_content_signal_header',
			'append_llms_txt_to_robots',
			'send_x_robots_tag',
			'enable_bot_logging',
			'enable_rest_api',
		);

		foreach ( $bool_keys as $key ) {
			$clean[ $key ] = ! empty( $input[ $key ] );
		}

		// Strings & Enums
		$clean['query_param_name'] = ! empty( $input['query_param_name'] )
			? sanitize_key( $input['query_param_name'] )
			: 'format';

		$clean['llm_cache_control_max_age'] = isset( $input['llm_cache_control_max_age'] )
			? max( 0, min( 604800, intval( $input['llm_cache_control_max_age'] ) ) )
			: 3600;

		$clean['content_license'] = isset( $input['content_license'] )
			? sanitize_text_field( $input['content_license'] )
			: 'All Rights Reserved';

		$valid_tokenizers = array( 'standard', 'conservative', 'multilingual' );
		$clean['tokenizer_model'] = ( isset( $input['tokenizer_model'] ) && in_array( $input['tokenizer_model'], $valid_tokenizers, true ) )
			? $input['tokenizer_model']
			: 'standard';

		$clean['trusted_proxy_header'] = ( isset( $input['trusted_proxy_header'] ) && in_array( $input['trusted_proxy_header'], array( '', 'cf-connecting-ip', 'x-forwarded-for', 'x-real-ip' ), true ) )
			? $input['trusted_proxy_header']
			: '';

		$clean['heading_style'] = ( isset( $input['heading_style'] ) && in_array( $input['heading_style'], array( 'atx', 'setext' ), true ) )
			? $input['heading_style']
			: 'atx';

		$clean['code_fence_style'] = ( isset( $input['code_fence_style'] ) && in_array( $input['code_fence_style'], array( 'backticks', 'tildes' ), true ) )
			? $input['code_fence_style']
			: 'backticks';

		$clean['bullet_list_marker'] = ( isset( $input['bullet_list_marker'] ) && in_array( $input['bullet_list_marker'], array( '-', '*', '+' ), true ) )
			? $input['bullet_list_marker']
			: '-';

		$clean['process_shortcodes'] = ( isset( $input['process_shortcodes'] ) && in_array( $input['process_shortcodes'], array( 'execute', 'strip', 'keep' ), true ) )
			? $input['process_shortcodes']
			: 'execute';

		$clean['frontmatter_custom_keys']  = isset( $input['frontmatter_custom_keys'] ) ? sanitize_text_field( $input['frontmatter_custom_keys'] ) : '';
		$clean['strip_selectors']          = isset( $input['strip_selectors'] ) ? sanitize_textarea_field( $input['strip_selectors'] ) : $defaults['strip_selectors'];
		$clean['markdown_footer_template'] = isset( $input['markdown_footer_template'] ) ? wp_kses_post( $input['markdown_footer_template'] ) : $defaults['markdown_footer_template'];

		// Post Types arrays (strictly validate against registered public post types)
		$public_post_types = get_post_types( array( 'public' => true ) );
		unset( $public_post_types['attachment'] );
		$valid_types = ! empty( $public_post_types ) ? array_keys( $public_post_types ) : array( 'post', 'page' );

		$clean['markdown_post_types'] = isset( $input['markdown_post_types'] ) && is_array( $input['markdown_post_types'] )
			? array_values( array_intersect( array_map( 'sanitize_key', $input['markdown_post_types'] ), $valid_types ) )
			: array( 'post', 'page' );
		if ( empty( $clean['markdown_post_types'] ) ) {
			$clean['markdown_post_types'] = array( 'post', 'page' );
		}

		$clean['llms_txt_post_types'] = isset( $input['llms_txt_post_types'] ) && is_array( $input['llms_txt_post_types'] )
			? array_values( array_intersect( array_map( 'sanitize_key', $input['llms_txt_post_types'] ), $valid_types ) )
			: array( 'post', 'page' );
		if ( empty( $clean['llms_txt_post_types'] ) ) {
			$clean['llms_txt_post_types'] = array( 'post', 'page' );
		}

		// Frontmatter fields
		$valid_fm_fields             = array( 'title', 'url', 'date', 'modified', 'author', 'excerpt', 'categories', 'tags', 'word_count', 'estimated_tokens', 'license', 'canonical_url', 'custom_fields' );
		$clean['frontmatter_fields'] = isset( $input['frontmatter_fields'] ) && is_array( $input['frontmatter_fields'] )
			? array_values( array_intersect( $input['frontmatter_fields'], $valid_fm_fields ) )
			: array();

		// llms.txt settings
		$clean['llms_txt_title']   = isset( $input['llms_txt_title'] ) ? sanitize_text_field( $input['llms_txt_title'] ) : '';
		$clean['llms_txt_summary'] = isset( $input['llms_txt_summary'] ) ? sanitize_textarea_field( $input['llms_txt_summary'] ) : '';
		$clean['llms_txt_intro']   = isset( $input['llms_txt_intro'] ) ? sanitize_textarea_field( $input['llms_txt_intro'] ) : '';
		$clean['llms_txt_footer']  = isset( $input['llms_txt_footer'] ) ? sanitize_textarea_field( $input['llms_txt_footer'] ) : '';

		// Validate and sanitize custom_agent_skills_json
		$raw_skills_json = isset( $input['custom_agent_skills_json'] ) ? trim( (string) $input['custom_agent_skills_json'] ) : '';
		if ( '' !== $raw_skills_json ) {
			$decoded_skills = json_decode( $raw_skills_json, true );
			if ( JSON_ERROR_NONE === json_last_error() && is_array( $decoded_skills ) ) {
				$sanitized_skills                  = $this->sanitize_agent_skills_list( $decoded_skills );
				$clean['custom_agent_skills_json'] = wp_json_encode( $sanitized_skills, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
			} else {
				if ( function_exists( 'add_settings_error' ) ) {
					add_settings_error(
						self::OPTION_KEY,
						'invalid_agent_skills_json',
						__( 'Invalid JSON in Custom Agent Skills configuration. Keeping previous valid value.', 'gatemark' ),
						'error'
					);
				}
				$clean['custom_agent_skills_json'] = $this->get( 'custom_agent_skills_json', '' );
			}
		} else {
			$clean['custom_agent_skills_json'] = '';
		}

		$clean['ai_crawl_delay'] = isset( $input['ai_crawl_delay'] ) ? max( 0, min( 60, intval( $input['ai_crawl_delay'] ) ) ) : 0;

		// Content-Signal values ('yes' or 'no')
		$valid_signals                    = array( 'yes', 'no' );
		$clean['content_signal_search']   = ( isset( $input['content_signal_search'] ) && in_array( $input['content_signal_search'], $valid_signals, true ) )
			? $input['content_signal_search']
			: 'yes';
		$clean['content_signal_ai_input'] = ( isset( $input['content_signal_ai_input'] ) && in_array( $input['content_signal_ai_input'], $valid_signals, true ) )
			? $input['content_signal_ai_input']
			: 'yes';
		$clean['content_signal_ai_train'] = ( isset( $input['content_signal_ai_train'] ) && in_array( $input['content_signal_ai_train'], $valid_signals, true ) )
			? $input['content_signal_ai_train']
			: 'yes';

		$clean['llms_txt_group_by'] = ( isset( $input['llms_txt_group_by'] ) && in_array( $input['llms_txt_group_by'], array( 'post_type', 'category', 'flat' ), true ) )
			? $input['llms_txt_group_by']
			: 'post_type';

		$clean['llms_txt_max_items_per_section'] = isset( $input['llms_txt_max_items_per_section'] )
			? max( 1, min( 500, intval( $input['llms_txt_max_items_per_section'] ) ) )
			: 50;

		$valid_orderby             = array( 'date', 'modified', 'title', 'menu_order', 'comment_count' );
		$clean['llms_txt_orderby'] = ( isset( $input['llms_txt_orderby'] ) && in_array( $input['llms_txt_orderby'], $valid_orderby, true ) )
			? $input['llms_txt_orderby']
			: 'date';

		$clean['llms_txt_order'] = ( isset( $input['llms_txt_order'] ) && in_array( strtoupper( $input['llms_txt_order'] ), array( 'ASC', 'DESC' ), true ) )
			? strtoupper( $input['llms_txt_order'] )
			: 'DESC';

		$clean['llms_txt_custom_links'] = isset( $input['llms_txt_custom_links'] ) ? sanitize_textarea_field( $input['llms_txt_custom_links'] ) : '';
		if ( isset( $input['llms_txt_pinned_post_ids'] ) ) {
			if ( is_array( $input['llms_txt_pinned_post_ids'] ) ) {
				$raw_pinned = $input['llms_txt_pinned_post_ids'];
			} elseif ( is_string( $input['llms_txt_pinned_post_ids'] ) ) {
				$raw_pinned = explode( ',', $input['llms_txt_pinned_post_ids'] );
			} else {
				$raw_pinned = array();
			}
			$pinned_ids = array();
			foreach ( $raw_pinned as $item ) {
				$pid = intval( trim( (string) $item ) );
				if ( $pid > 0 && ! in_array( $pid, $pinned_ids, true ) ) {
					$pinned_ids[] = $pid;
				}
			}
			$clean['llms_txt_pinned_post_ids'] = $pinned_ids;
		} else {
			$clean['llms_txt_pinned_post_ids'] = array();
		}
		$clean['llms_txt_excluded_ids'] = isset( $input['llms_txt_excluded_ids'] ) ? sanitize_text_field( $input['llms_txt_excluded_ids'] ) : '';
		$clean['llms_txt_cache_ttl']    = isset( $input['llms_txt_cache_ttl'] ) ? max( 0, intval( $input['llms_txt_cache_ttl'] ) ) : 3600;

		// Bot Rules
		$clean['bot_rules']        = array();
		$clean['bot_custom_paths'] = array();
		$valid_bot_modes           = array( 'allow', 'disallow', 'custom', 'ignore' );

		foreach ( self::get_known_bots() as $bot_ua => $meta ) {
			$mode                            = isset( $input['bot_rules'][ $bot_ua ] ) ? $input['bot_rules'][ $bot_ua ] : $meta['default'];
			$clean['bot_rules'][ $bot_ua ]   = in_array( $mode, $valid_bot_modes, true ) ? $mode : $meta['default'];
			$clean['bot_custom_paths'][ $bot_ua ] = isset( $input['bot_custom_paths'][ $bot_ua ] )
				? sanitize_textarea_field( $input['bot_custom_paths'][ $bot_ua ] )
				: "Allow: /\nDisallow: /wp-admin/";
		}

		$clean['custom_robots_rules'] = isset( $input['custom_robots_rules'] ) ? sanitize_textarea_field( $input['custom_robots_rules'] ) : '';
		$clean['log_retention_days']  = isset( $input['log_retention_days'] ) ? max( 1, min( 365, intval( $input['log_retention_days'] ) ) ) : 30;

		do_action( 'wp_llm_flush_caches' );

		return $clean;
	}

	/**
	 * Recursively sanitize decoded custom agent skills entries before storage.
	 *
	 * @param array $skills Decoded JSON array.
	 * @return array Sanitized array.
	 */
	private function sanitize_agent_skills_list( array $skills ) {
		$valid_methods = array( 'GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS' );
		$sanitized     = array();

		foreach ( $skills as $key => $value ) {
			$clean_key = is_int( $key ) ? $key : sanitize_key( (string) $key );
			if ( is_array( $value ) ) {
				$sanitized[ $clean_key ] = $this->sanitize_agent_skills_list( $value );
			} elseif ( is_bool( $value ) || is_int( $value ) || is_float( $value ) || is_null( $value ) ) {
				$sanitized[ $clean_key ] = $value;
			} elseif ( 'url' === $clean_key || 'endpoint' === $clean_key ) {
				$sanitized[ $clean_key ] = esc_url_raw( (string) $value );
			} elseif ( 'method' === $clean_key ) {
				$method                  = strtoupper( sanitize_text_field( (string) $value ) );
				$sanitized[ $clean_key ] = in_array( $method, $valid_methods, true ) ? $method : 'GET';
			} elseif ( 'id' === $clean_key ) {
				$sanitized[ $clean_key ] = sanitize_key( (string) $value );
			} else {
				$sanitized[ $clean_key ] = sanitize_text_field( (string) $value );
			}
		}

		return $sanitized;
	}
}
