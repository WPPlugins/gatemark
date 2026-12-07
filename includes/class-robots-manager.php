<?php
/**
 * Manages `robots.txt` AI crawler rules and `X-Robots-Tag` HTTP headers.
 *
 * Implements granular control over AI Search Assistants vs Foundation Model Training Crawlers
 * as recommended by empirical AI agent traffic research.
 *
 * @package WP_LLM_Full_Control
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WP_LLM_Robots_Manager {

	/**
	 * Settings instance.
	 *
	 * @var WP_LLM_Settings
	 */
	private $settings;

	/**
	 * Constructor.
	 *
	 * @param WP_LLM_Settings $settings Settings instance.
	 */
	public function __construct( WP_LLM_Settings $settings ) {
		$this->settings = $settings;

		add_filter( 'robots_txt', array( $this, 'filter_robots_txt' ), 99, 2 );
		// Hook on 'wp' (after query_posts) rather than 'send_headers' so is_singular() works on WordPress 6.0+.
		add_action( 'wp', array( $this, 'send_x_robots_headers' ) );
		add_action( 'wp_head', array( $this, 'output_content_signal_meta' ), 5 );
	}

	/**
	 * Append AI Bot rules and optional `llms.txt` hints to WordPress's `robots.txt`.
	 *
	 * @param string $output Existing robots.txt output.
	 * @param bool   $public Whether the site is public (`blog_public` option).
	 * @return string
	 */
	public function filter_robots_txt( $output, $public ) {
		if ( ! $this->settings->get( 'manage_robots_txt', true ) ) {
			return $output;
		}

		// SAFETY CHECK 1: If the site is private/discouraging search engines (blog_public = 0), NEVER emit Allow rules!
		if ( ! $public ) {
			return $output;
		}

		// SAFETY CHECK 2: Extract existing Disallow rules ONLY from generic User-agent: * group
		$existing_disallows = array( 'Disallow: /wp-admin/' );
		if ( preg_match( '/User-agent:\s*\*\s*[\r\n]+(.*?)(?=(?:[\r\n]+\s*User-agent:)|$)/si', $output, $star_match ) ) {
			if ( preg_match_all( '/^\s*Disallow:\s*([^\r\n#]+)/mi', $star_match[1], $matches ) ) {
				foreach ( $matches[1] as $path ) {
					$path = trim( $path );
					if ( '' !== $path && '/' !== $path ) {
						$existing_disallows[] = 'Disallow: ' . $path;
					}
				}
			}
		}
		$existing_disallows = array_values( array_unique( $existing_disallows ) );

		$lines   = array();
		$lines[] = '';
		$lines[] = '# ===================================================================';
		$lines[] = '# LLM Full Control - AI Assistant & Crawler Directives';
		$lines[] = '# ===================================================================';

		// Emerging Cloudflare Content-Signal directive (Cloudflare RFC / contentsignals.org)
		if ( $this->settings->get( 'enable_content_signals', true ) ) {
			$search_sig   = $this->settings->get( 'content_signal_search', 'yes' );
			$ai_input_sig = $this->settings->get( 'content_signal_ai_input', 'yes' );
			$ai_train_sig = $this->settings->get( 'content_signal_ai_train', 'yes' );

			$lines[] = '# Content-Signal Policy (https://contentsignals.org)';
			$lines[] = 'User-agent: *';
			$lines[] = sprintf( 'Content-Signal: search=%s, ai-input=%s, ai-train=%s', $search_sig, $ai_input_sig, $ai_train_sig );
		}

		$known_bots   = WP_LLM_Settings::get_known_bots();
		$bot_rules    = (array) $this->settings->get( 'bot_rules', array() );
		$custom_paths = (array) $this->settings->get( 'bot_custom_paths', array() );
		$crawl_delay  = (int) $this->settings->get( 'ai_crawl_delay', 0 );

		foreach ( $known_bots as $bot_ua => $meta ) {
			$mode = isset( $bot_rules[ $bot_ua ] ) ? $bot_rules[ $bot_ua ] : $meta['default'];
			if ( 'ignore' === $mode ) {
				continue;
			}

			$lines[] = '';
			$lines[] = sprintf( '# %s [%s]', $meta['label'], strtoupper( $meta['category'] ) );
			$lines[] = 'User-agent: ' . $bot_ua;

			if ( $crawl_delay > 0 ) {
				$lines[] = 'Crawl-delay: ' . $crawl_delay;
			}

			if ( 'allow' === $mode ) {
				$lines[] = 'Allow: /';
				// Inherit existing site disallows so specific User-Agent group does not bypass them!
				foreach ( $existing_disallows as $disallow_line ) {
					$lines[] = $disallow_line;
				}
			} elseif ( 'disallow' === $mode ) {
				$lines[] = 'Disallow: /';
			} elseif ( 'custom' === $mode ) {
				$raw_custom = isset( $custom_paths[ $bot_ua ] ) ? trim( $custom_paths[ $bot_ua ] ) : 'Allow: /';
				$path_lines = preg_split( '/\r\n|\r|\n/', $raw_custom );
				foreach ( $path_lines as $pl ) {
					$pl = trim( $pl );
					if ( '' !== $pl ) {
						$lines[] = $pl;
					}
				}
			}
		}

		// Custom additional rules
		$extra = trim( (string) $this->settings->get( 'custom_robots_rules', '' ) );
		if ( '' !== $extra ) {
			$lines[] = '';
			$lines[] = '# Custom AI Crawler Rules';
			$lines[] = $extra;
		}

		// Optional llms.txt reference directive
		if ( $this->settings->get( 'append_llms_txt_to_robots', true ) && $this->settings->get( 'enable_llms_txt', true ) ) {
			$lines[] = '';
			$lines[] = '# LLM Content Index';
			$lines[] = '# llms-txt: ' . esc_url_raw( home_url( '/llms.txt' ) );
			if ( $this->settings->get( 'enable_llms_full_txt', true ) ) {
				$lines[] = '# llms-full-txt: ' . esc_url_raw( home_url( '/llms-full.txt' ) );
			}
		}

		$lines[] = '# ===================================================================';
		$lines[] = '';

		return rtrim( $output ) . "\n" . implode( "\n", $lines );
	}

	/**
	 * Output `<meta name="content-signal" content="..." />` in HTML `<head>`.
	 */
	public function output_content_signal_meta() {
		if ( ! $this->settings->get( 'enable_content_signals', true ) ) {
			return;
		}

		$search_sig   = $this->settings->get( 'content_signal_search', 'yes' );
		$ai_input_sig = $this->settings->get( 'content_signal_ai_input', 'yes' );
		$ai_train_sig = $this->settings->get( 'content_signal_ai_train', 'yes' );

		printf(
			'<meta name="content-signal" content="search=%s, ai-input=%s, ai-train=%s" />' . "\n",
			esc_attr( $search_sig ),
			esc_attr( $ai_input_sig ),
			esc_attr( $ai_train_sig )
		);
	}

	/**
	 * Send `X-Robots-Tag` and `Content-Signal` HTTP headers when configured or when a specific post is excluded from AI.
	 */
	public function send_x_robots_headers() {
		if ( is_admin() || headers_sent() ) {
			return;
		}

		// 1. Send Content-Signal HTTP Response Header per contentsignals.org & Cloudflare RFC
		if ( $this->settings->get( 'enable_content_signals', true ) && $this->settings->get( 'send_content_signal_header', true ) ) {
			$search_sig   = $this->settings->get( 'content_signal_search', 'yes' );
			$ai_input_sig = $this->settings->get( 'content_signal_ai_input', 'yes' );
			$ai_train_sig = $this->settings->get( 'content_signal_ai_train', 'yes' );
			header( sprintf( 'Content-Signal: search=%s, ai-input=%s, ai-train=%s', $search_sig, $ai_input_sig, $ai_train_sig ), false );
		}

		if ( ! $this->settings->get( 'send_x_robots_tag', true ) ) {
			return;
		}

		// 2. If Strict Lockdown preset is active, emit global X-Robots-Tag: noai, noimageai
		if ( 'strict_lockdown' === $this->settings->get( 'preset_mode' ) ) {
			header( 'X-Robots-Tag: noai, noimageai', false );
			return;
		}

		// 3. Check if current singular post is marked as excluded from LLMs
		if ( is_singular() ) {
			$post = get_queried_object();
			if ( $post instanceof WP_Post ) {
				$excluded = get_post_meta( $post->ID, '_wp_llm_exclude_from_llm', true );
				if ( ! empty( $excluded ) ) {
					header( 'X-Robots-Tag: noai, noimageai', false );
					return;
				}
			}
		}

		// 3. Check if the requesting User-Agent is a disallowed AI bot
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		if ( '' === $ua ) {
			return;
		}

		$matched_bot = self::identify_bot_from_ua( $ua );
		if ( $matched_bot ) {
			$bot_rules = (array) $this->settings->get( 'bot_rules', array() );
			$mode      = isset( $bot_rules[ $matched_bot ] ) ? $bot_rules[ $matched_bot ] : 'allow';
			if ( 'disallow' === $mode ) {
				header( sprintf( 'X-Robots-Tag: %s: noindex, nofollow, noai', $matched_bot ), false );
			}
		}
	}

	/**
	 * Identify which known AI bot matches a given User-Agent string.
	 *
	 * @param string $user_agent HTTP User-Agent string.
	 * @return string|false Known bot key or false if not matched.
	 */
	public static function identify_bot_from_ua( $user_agent ) {
		if ( empty( $user_agent ) ) {
			return false;
		}

		foreach ( array_keys( WP_LLM_Settings::get_known_bots() ) as $bot_key ) {
			if ( false !== stripos( $user_agent, $bot_key ) ) {
				return $bot_key;
			}
		}

		// Also detect common aliases and coding agent User-Agents with token/word boundary checks to avoid false positives (e.g. "Exabyte")
		$bot_regex_aliases = array(
			'/\bClaude-?Code\b/i'                  => 'Claude-Code',
			'/\b(Cursor-Agent|Cursor\/)/i'         => 'Cursor-Agent',
			'/\b(OpenCode-Agent|OpenCode\b)/i'     => 'OpenCode-Agent',
			'/\b(Windsurf-Agent|Windsurf\b)/i'     => 'Windsurf-Agent',
			'/\b(Aider-Agent|Aider\/)/i'           => 'Aider-Agent',
			'/\bDeepSeek(Bot)?\b/i'                => 'DeepSeekBot',
			'/\bMistral(Bot|-AI)?\b/i'             => 'MistralBot',
			'/\b(GrokBot|Grok\/|xAI-Bot|xAI\/)/i'  => 'GrokBot',
			'/\bTavily(Bot|-Search)?\b/i'          => 'TavilyBot',
			'/\b(ExaBot|Exa-Search|Exa\/)/i'       => 'ExaBot',
		);

		foreach ( $bot_regex_aliases as $pattern => $normalized ) {
			if ( preg_match( $pattern, $user_agent ) ) {
				return $normalized;
			}
		}

		return false;
	}
}
