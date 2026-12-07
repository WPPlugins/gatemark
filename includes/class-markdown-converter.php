<?php
/**
 * HTML-to-Markdown & WP_Post-to-Markdown Converter.
 *
 * Converts WordPress posts, pages, and archives into clean, token-efficient
 * Markdown with configurable YAML frontmatter and DOM sanitization.
 *
 * @package WP_LLM_Full_Control
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WP_LLM_Markdown_Converter {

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
	}

	/**
	 * Count words in a string with multibyte / Unicode support (Russian, CJK, etc.).
	 *
	 * @param string $text Plain text.
	 * @return int Word count.
	 */
	public static function count_words( $text ) {
		$clean = trim( wp_strip_all_tags( $text ) );
		if ( '' === $clean ) {
			return 0;
		}
		// Match Unicode word sequences (\p{L} = letters, \p{N} = numbers)
		$words = preg_split( '/[^\p{L}\p{N}]+/u', $clean, -1, PREG_SPLIT_NO_EMPTY );
		return is_array( $words ) ? count( $words ) : 0;
	}

	/**
	 * Estimate LLM token count with configurable tokenizer heuristic and multibyte script awareness.
	 *
	 * Models:
	 * - 'standard': OpenAI o200k / GPT-4o (~4.0 chars/token for Latin, ~2.4 chars/token for Cyrillic/CJK)
	 * - 'conservative': Anthropic Claude & Llama (~3.3 chars/token)
	 * - 'multilingual': Dense multilingual corpora (~2.4 chars/token)
	 *
	 * @param string      $text  Plain or Markdown text.
	 * @param string|null $model Tokenizer model heuristic ('standard', 'conservative', 'multilingual'), or null to use saved setting.
	 * @return int Estimated token count.
	 */
	public static function estimate_tokens( $text, $model = null ) {
		if ( null === $model || '' === $model ) {
			$model = WP_LLM_Settings::get_instance()->get( 'tokenizer_model', 'standard' );
		}
		$clean = trim( $text );
		if ( '' === $clean ) {
			return 0;
		}

		$char_len = mb_strlen( $clean, 'UTF-8' );
		$words    = self::count_words( $clean );

		// Detect non-Latin / multibyte density (Cyrillic, CJK, etc.)
		$non_ascii       = preg_match_all( '/[^\x00-\x7F]/u', $clean );
		$non_ascii_ratio = $char_len > 0 ? ( $non_ascii / $char_len ) : 0.0;

		if ( 'conservative' === $model ) {
			$char_ratio = 3.3;
			$word_mult  = 1.45;
		} elseif ( 'multilingual' === $model || $non_ascii_ratio > 0.35 ) {
			$char_ratio = 2.4;
			$word_mult  = 1.7;
		} else {
			$char_ratio = 4.0;
			$word_mult  = 1.33;
		}

		$char_estimate = (int) ceil( $char_len / $char_ratio );
		$word_estimate = (int) ceil( $words * $word_mult );

		return max( 1, (int) round( ( $char_estimate + $word_estimate ) / 2 ) );
	}

	/**
	 * Convert a WP_Post object into a complete Markdown document.
	 *
	 * @param WP_Post|int $post              Post object or ID.
	 * @param array       $override_options  Optional runtime overrides for conversion settings.
	 * @return string Generated Markdown document.
	 */
	public function post_to_markdown( $post, $override_options = array() ) {
		$post = get_post( $post );
		if ( ! $post instanceof WP_Post ) {
			return '';
		}

		$opts = wp_parse_args( $override_options, $this->settings->get_all() );

		// Check if post has a full custom Markdown override in post meta
		$custom_markdown = get_post_meta( $post->ID, '_wp_llm_custom_markdown', true );
		if ( ! empty( trim( (string) $custom_markdown ) ) ) {
			$body_md = trim( (string) $custom_markdown );
		} else {
			$raw_content = $post->post_content;

			// Shortcode handling
			$shortcode_mode = isset( $opts['process_shortcodes'] ) ? $opts['process_shortcodes'] : 'execute';
			if ( 'strip' === $shortcode_mode ) {
				$raw_content = strip_shortcodes( $raw_content );
			} elseif ( 'execute' === $shortcode_mode ) {
				// Strip sensitive or interactive shortcodes before processing
				$sensitive_tags = apply_filters(
					'wp_llm_sensitive_shortcode_tags',
					array(
						'contact-form-7',
						'wpforms',
						'ninja_form',
						'formidable',
						'gravityform',
						'woocommerce_checkout',
						'woocommerce_cart',
						'woocommerce_my_account',
						'login-form',
						'memberpress',
					)
				);
				if ( ! empty( $sensitive_tags ) && function_exists( 'get_shortcode_regex' ) ) {
					$pattern     = get_shortcode_regex( $sensitive_tags );
					$raw_content = preg_replace( "/$pattern/", '', $raw_content );
				}
				$raw_content = do_shortcode( $raw_content );
			}

			// Render Gutenberg blocks if present
			if ( function_exists( 'do_blocks' ) && has_blocks( $raw_content ) ) {
				$raw_content = do_blocks( $raw_content );
			}

			$raw_content = wptexturize( $raw_content );
			$raw_content = wpautop( $raw_content );

			$body_md = $this->html_to_markdown( $raw_content, $opts );
		}

		$parts = array();

		// 1. Optional YAML Frontmatter
		if ( ! empty( $opts['include_frontmatter'] ) ) {
			$frontmatter = $this->build_frontmatter( $post, $body_md, $opts );
			if ( ! empty( $frontmatter ) ) {
				$parts[] = $frontmatter;
			}
		}

		// 2. Main H1 Title
		$title = html_entity_decode( get_the_title( $post ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		if ( 'setext' === $opts['heading_style'] ) {
			$parts[] = $title . "\n" . str_repeat( '=', max( 3, mb_strlen( $title, 'UTF-8' ) ) );
		} else {
			$parts[] = '# ' . $title;
		}

		// 3. Optional Custom LLM Summary / TL;DR callout
		$custom_summary = get_post_meta( $post->ID, '_wp_llm_custom_summary', true );
		if ( ! empty( trim( (string) $custom_summary ) ) ) {
			$parts[] = '> **Summary:** ' . trim( (string) $custom_summary );
		}

		// 4. Optional Featured Image
		if ( ! empty( $opts['include_featured_image'] ) && has_post_thumbnail( $post->ID ) ) {
			$img_url = get_the_post_thumbnail_url( $post->ID, 'full' );
			$thumb_id = get_post_thumbnail_id( $post->ID );
			$alt      = get_post_meta( $thumb_id, '_wp_attachment_image_alt', true );
			if ( empty( $alt ) ) {
				$alt = $title;
			}
			if ( $img_url ) {
				$safe_alt = str_replace( array( '[', ']', "\n", "\r" ), array( '(', ')', ' ', ' ' ), trim( (string) $alt ) );
				$parts[]  = sprintf( '![%s](%s)', $safe_alt, esc_url_raw( $img_url ) );
			}
		}

		// 5. Converted Markdown Body
		$parts[] = $body_md;

		// 6. Optional Approved Comments Summary
		if ( ! empty( $opts['include_comments_in_md'] ) ) {
			$comments_md = $this->build_comments_markdown( $post->ID );
			if ( ! empty( $comments_md ) ) {
				$parts[] = $comments_md;
			}
		}

		// 7. Optional Source Attribution Footer
		if ( ! empty( $opts['append_source_footer'] ) && ! empty( $opts['markdown_footer_template'] ) ) {
			$footer = str_replace(
				array( '{title}', '{url}', '{site_name}', '{date}' ),
				array(
					$title,
					get_permalink( $post ),
					get_bloginfo( 'name' ),
					get_the_date( 'Y-m-d', $post ),
				),
				$opts['markdown_footer_template']
			);
			$parts[] = trim( $footer );
		}

		$output = implode( "\n\n", array_filter( $parts ) ) . "\n";

		return apply_filters( 'wp_llm_post_markdown', $output, $post, $opts );
	}

	/**
	 * Build Markdown representation for archive/index queries when `enable_archive_markdown` is enabled.
	 *
	 * @return string
	 */
	public function archive_to_markdown() {
		global $wp_query;

		$title = get_bloginfo( 'name' );
		if ( is_category() || is_tag() || is_tax() ) {
			$title = single_term_title( '', false ) . ' - ' . $title;
		} elseif ( is_post_type_archive() ) {
			$title = post_type_archive_title( '', false ) . ' - ' . $title;
		}

		$lines   = array();
		$lines[] = '---';
		$lines[] = 'title: ' . $this->yaml_escape( $title );
		$lines[] = 'url: ' . esc_url_raw( home_url( add_query_arg( array() ) ) );
		$lines[] = 'type: archive';
		$lines[] = '---';
		$lines[] = '';
		$lines[] = '# ' . $title;
		$lines[] = '';

		$term_desc = term_description();
		if ( ! empty( $term_desc ) ) {
			$lines[] = '> ' . trim( wp_strip_all_tags( $term_desc ) );
			$lines[] = '';
		}

		if ( ! empty( $wp_query->posts ) ) {
			foreach ( $wp_query->posts as $post ) {
				if ( ! empty( $post->post_password ) || get_post_meta( $post->ID, '_wp_llm_exclude_from_llm', true ) ) {
					continue;
				}
				$permalink = get_permalink( $post );
				if ( $this->settings->get( 'llms_txt_use_md_links', true ) && $this->settings->get( 'enable_md_extension', true ) ) {
					$permalink = self::get_markdown_url( $post );
				}
				$excerpt = self::get_clean_excerpt( $post );
				$date    = get_the_date( 'Y-m-d', $post );
				$lines[] = sprintf(
					'- [%s](%s) (%s)%s',
					html_entity_decode( get_the_title( $post ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
					$permalink,
					$date,
					$excerpt ? ': ' . $excerpt : ''
				);
			}
		} else {
			$lines[] = '*No entries found.*';
		}

		return implode( "\n", $lines ) . "\n";
	}

	/**
	 * Build YAML Frontmatter block for a post.
	 *
	 * @param WP_Post $post    Post object.
	 * @param string  $body_md Converted Markdown body.
	 * @param array   $opts    Settings array.
	 * @return string
	 */
	private function build_frontmatter( WP_Post $post, $body_md, $opts ) {
		$fields = isset( $opts['frontmatter_fields'] ) && is_array( $opts['frontmatter_fields'] )
			? $opts['frontmatter_fields']
			: array();

		if ( empty( $fields ) ) {
			return '';
		}

		$lines   = array( '---' );
		$title   = html_entity_decode( get_the_title( $post ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$plain   = wp_strip_all_tags( $body_md );
		$words   = self::count_words( $plain );
		$tokens  = self::estimate_tokens( $body_md );
		$summary = self::get_clean_excerpt( $post );

		foreach ( $fields as $field ) {
			switch ( $field ) {
				case 'title':
					$lines[] = 'title: ' . $this->yaml_escape( $title );
					break;
				case 'url':
					$lines[] = 'url: ' . esc_url_raw( get_permalink( $post ) );
					break;
				case 'date':
					$lines[] = 'date: ' . get_the_date( 'c', $post );
					break;
				case 'modified':
					$lines[] = 'modified: ' . get_the_modified_date( 'c', $post );
					break;
				case 'author':
					$author_name = get_the_author_meta( 'display_name', $post->post_author );
					if ( $author_name ) {
						$lines[] = 'author: ' . $this->yaml_escape( $author_name );
					}
					break;
				case 'excerpt':
					if ( $summary ) {
						$lines[] = 'description: ' . $this->yaml_escape( $summary );
					}
					break;
				case 'categories':
					$cats = get_the_category( $post->ID );
					if ( ! empty( $cats ) && ! is_wp_error( $cats ) ) {
						$cat_names = wp_list_pluck( $cats, 'name' );
						$lines[]   = 'categories: [' . implode( ', ', array_map( array( $this, 'yaml_escape' ), $cat_names ) ) . ']';
					}
					break;
				case 'tags':
					$tags = get_the_tags( $post->ID );
					if ( ! empty( $tags ) && ! is_wp_error( $tags ) ) {
						$tag_names = wp_list_pluck( $tags, 'name' );
						$lines[]   = 'tags: [' . implode( ', ', array_map( array( $this, 'yaml_escape' ), $tag_names ) ) . ']';
					}
					break;
				case 'word_count':
					$lines[] = 'word_count: ' . $words;
					break;
				case 'estimated_tokens':
					$tok_model = isset( $opts['tokenizer_model'] ) ? $opts['tokenizer_model'] : 'standard';
					$tokens    = self::estimate_tokens( $body_md, $tok_model );
					$lines[]   = 'estimated_tokens: ' . $tokens;
					break;
				case 'license':
					$license = ! empty( $opts['content_license'] ) ? $opts['content_license'] : 'All Rights Reserved';
					$lines[] = 'license: ' . $this->yaml_escape( $license );
					break;
				case 'type':
					$lines[] = 'type: ' . $this->yaml_escape( $post->post_type );
					break;
				case 'lang':
				case 'language':
					$lines[] = 'language: ' . $this->yaml_escape( get_locale() );
					break;
				case 'canonical_url':
					$lines[] = 'canonical_url: ' . esc_url_raw( get_permalink( $post ) );
					break;
				case 'custom_fields':
					if ( ! empty( $opts['frontmatter_custom_keys'] ) ) {
						$keys = array_filter( array_map( 'trim', explode( ',', $opts['frontmatter_custom_keys'] ) ) );
						foreach ( $keys as $meta_key ) {
							// Skip protected internal keys unless explicitly named without leading underscore restriction
							$val = get_post_meta( $post->ID, $meta_key, true );
							if ( is_scalar( $val ) && '' !== (string) $val ) {
								$safe_key = preg_replace( '/[^a-zA-Z0-9_-]/', '_', $meta_key );
								$lines[]  = $safe_key . ': ' . $this->yaml_escape( (string) $val );
							}
						}
					}
					break;
			}
		}

		$lines[] = '---';
		return implode( "\n", $lines );
	}

	/**
	 * Get a clean single-line excerpt or custom LLM summary for a post.
	 *
	 * @param WP_Post $post   Post object.
	 * @param int     $length Max words.
	 * @return string
	 */
	public static function get_clean_excerpt( WP_Post $post, $length = 30 ) {
		$custom_summary = get_post_meta( $post->ID, '_wp_llm_custom_summary', true );
		if ( ! empty( trim( (string) $custom_summary ) ) ) {
			return preg_replace( '/\s+/', ' ', trim( wp_strip_all_tags( $custom_summary ) ) );
		}

		$raw = has_excerpt( $post ) ? $post->post_excerpt : $post->post_content;
		$raw = strip_shortcodes( $raw );
		$raw = wp_strip_all_tags( $raw );
		$raw = html_entity_decode( $raw, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$raw = preg_replace( '/\s+/', ' ', trim( $raw ) );

		return wp_trim_words( $raw, $length, '...' );
	}

	/**
	 * Get the direct `.md` URL for a given post.
	 *
	 * @param WP_Post|int $post Post object or ID.
	 * @return string
	 */
	public static function get_markdown_url( $post ) {
		$permalink = get_permalink( $post );
		if ( ! $permalink ) {
			return '';
		}

		$settings     = WP_LLM_Settings::get_instance();
		$enable_md    = (bool) $settings->get( 'enable_md_extension', true );
		$enable_param = (bool) $settings->get( 'enable_query_param', true );

		// If using plain permalinks (?p=123)
		if ( false !== strpos( $permalink, '?' ) ) {
			if ( $enable_param ) {
				$param = $settings->get( 'query_param_name', 'format' );
				return add_query_arg( $param, 'markdown', $permalink );
			}
			return '';
		}

		// Pretty permalinks: prefer .md if enabled, otherwise fallback to ?format=markdown if enabled
		if ( $enable_md ) {
			return untrailingslashit( $permalink ) . '.md';
		} elseif ( $enable_param ) {
			$param = $settings->get( 'query_param_name', 'format' );
			return add_query_arg( $param, 'markdown', $permalink );
		}

		return '';
	}

	/**
	 * Escape a string for safe single-line YAML output.
	 *
	 * @param string $value Raw string.
	 * @return string
	 */
	private function yaml_escape( $value ) {
		$clean = preg_replace( '/[\r\n]+/', ' ', trim( (string) $value ) );
		$clean = str_replace( array( '\\', '"' ), array( '\\\\', '\\"' ), $clean );
		return '"' . $clean . '"';
	}

	/**
	 * Convert HTML snippet/document to clean Markdown using DOMDocument + recursive traversal.
	 *
	 * @param string $html Raw HTML content.
	 * @param array  $opts Conversion options.
	 * @return string Clean Markdown.
	 */
	public function html_to_markdown( $html, $opts = array() ) {
		$opts = wp_parse_args( $opts, $this->settings->get_all() );
		$html = trim( (string) $html );
		if ( '' === $html ) {
			return '';
		}

		if ( ! class_exists( 'DOMDocument' ) ) {
			return wp_strip_all_tags( $html );
		}

		$dom = new DOMDocument( '1.0', 'UTF-8' );
		libxml_use_internal_errors( true );
		$wrapped_html = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body><div id="wp-llm-root">' . $html . '</div></body></html>';
		$dom->loadHTML( $wrapped_html, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
		libxml_clear_errors();

		$xpath = new DOMXPath( $dom );

		// Strip configured selectors (tags, .classes, #ids)
		$this->strip_configured_nodes( $xpath, isset( $opts['strip_selectors'] ) ? $opts['strip_selectors'] : '' );

		// Strip HTML comments
		foreach ( $xpath->query( '//comment()' ) as $comment ) {
			if ( $comment->parentNode ) {
				$comment->parentNode->removeChild( $comment );
			}
		}

		$root = $dom->getElementById( 'wp-llm-root' );
		if ( ! $root ) {
			return wp_strip_all_tags( $html );
		}

		$markdown = $this->convert_children( $root, $opts );

		// Normalize excessive blank lines (3+ newlines -> 2 newlines)
		$markdown = preg_replace( "/[ \t]+\n/", "\n", $markdown );
		$markdown = preg_replace( "/\n{3,}/", "\n\n", $markdown );

		return trim( $markdown );
	}

	/**
	 * Strip DOM elements matching tag names, `.class`, or `#id` selectors.
	 *
	 * @param DOMXPath $xpath     XPath instance.
	 * @param string   $selectors Comma or newline separated list of selectors.
	 */
	public function strip_configured_nodes( DOMXPath $xpath, $selectors ) {
		if ( empty( $selectors ) ) {
			return;
		}

		$items = preg_split( '/[\s,]+/', $selectors, -1, PREG_SPLIT_NO_EMPTY );
		$queries = array();

		foreach ( $items as $sel ) {
			$sel = trim( $sel );
			if ( '' === $sel ) {
				continue;
			}
			if ( 0 === strpos( $sel, '.' ) ) {
				$class = preg_replace( '/[^a-zA-Z0-9_-]/', '', substr( $sel, 1 ) );
				if ( $class ) {
					$queries[] = "//*[contains(concat(' ', normalize-space(@class), ' '), ' {$class} ')]";
				}
			} elseif ( 0 === strpos( $sel, '#' ) ) {
				$id = preg_replace( '/[^a-zA-Z0-9_-]/', '', substr( $sel, 1 ) );
				if ( $id ) {
					$queries[] = "//*[@id='{$id}']";
				}
			} else {
				$tag = preg_replace( '/[^a-zA-Z0-9_-]/', '', strtolower( $sel ) );
				if ( $tag && 'body' !== $tag && 'html' !== $tag ) {
					if ( 'iframe' === $tag ) {
						// Strip ad/tracking iframes while preserving rich media embeds (YouTube, Vimeo, Spotify, SoundCloud, or Gutenberg embeds)
						$queries[] = "//iframe[not(contains(@src, 'youtube') or contains(@src, 'youtu.be') or contains(@src, 'vimeo') or contains(@src, 'spotify') or contains(@src, 'soundcloud') or contains(@src, 'player') or contains(@src, 'embed') or ancestor::*[contains(@class, 'wp-block-embed')])]";
					} else {
						$queries[] = "//{$tag}";
					}
				}
			}
		}

		if ( empty( $queries ) ) {
			return;
		}

		$combined_query = implode( ' | ', array_unique( $queries ) );
		$nodes          = $xpath->query( $combined_query );
		if ( $nodes ) {
			$to_remove = array();
			foreach ( $nodes as $node ) {
				$to_remove[] = $node;
			}
			foreach ( $to_remove as $node ) {
				if ( $node->parentNode ) {
					$node->parentNode->removeChild( $node );
				}
			}
		}
	}

	/**
	 * Convert all child nodes of a DOMNode into Markdown.
	 *
	 * @param DOMNode $node    Parent DOM node.
	 * @param array   $opts    Conversion options.
	 * @param array   $context Recursion context (list depth, inside pre, etc.).
	 * @return string
	 */
	private function convert_children( DOMNode $node, $opts, $context = array() ) {
		$output = '';
		if ( ! $node->hasChildNodes() ) {
			return $output;
		}
		foreach ( $node->childNodes as $child ) {
			$output .= $this->convert_node( $child, $opts, $context );
		}
		return $output;
	}

	/**
	 * Convert a single DOMNode to Markdown.
	 *
	 * @param DOMNode $node    DOM node.
	 * @param array   $opts    Conversion options.
	 * @param array   $context Recursion context.
	 * @return string
	 */
	private function convert_node( DOMNode $node, $opts, $context = array() ) {
		if ( XML_TEXT_NODE === $node->nodeType ) {
			$text = $node->nodeValue;
			if ( ! empty( $context['in_pre'] ) ) {
				return $text;
			}
			// Collapse whitespace in normal flow
			$text = preg_replace( '/[ \t\r\n]+/', ' ', $text );
			return $text;
		}

		if ( XML_ELEMENT_NODE !== $node->nodeType ) {
			return '';
		}

		$tag = strtolower( $node->nodeName );

		switch ( $tag ) {
			case 'h1':
			case 'h2':
			case 'h3':
			case 'h4':
			case 'h5':
			case 'h6':
				$level = (int) substr( $tag, 1 );
				// If normalize_headings is enabled, demote internal h1 to h2 so the main post title remains the sole H1
				if ( 1 === $level && ! empty( $opts['normalize_headings'] ) ) {
					$level = 2;
				}
				$inner = trim( $this->convert_children( $node, $opts, $context ) );
				if ( '' === $inner ) {
					return '';
				}
				if ( 'setext' === $opts['heading_style'] && $level <= 2 ) {
					$underline_char = ( 1 === $level ) ? '=' : '-';
					return "\n\n" . $inner . "\n" . str_repeat( $underline_char, max( 3, mb_strlen( $inner, 'UTF-8' ) ) ) . "\n\n";
				}
				return "\n\n" . str_repeat( '#', $level ) . ' ' . $inner . "\n\n";

			case 'p':
				$inner = trim( $this->convert_children( $node, $opts, $context ) );
				return '' === $inner ? '' : "\n\n" . $inner . "\n\n";

			case 'br':
				return "  \n";

			case 'hr':
				return "\n\n---\n\n";

			case 'strong':
			case 'b':
				$inner = trim( $this->convert_children( $node, $opts, $context ) );
				return '' === $inner ? '' : '**' . $inner . '**';

			case 'em':
			case 'i':
				$inner = trim( $this->convert_children( $node, $opts, $context ) );
				return '' === $inner ? '' : '*' . $inner . '*';

			case 'del':
			case 's':
			case 'strike':
				$inner = trim( $this->convert_children( $node, $opts, $context ) );
				return '' === $inner ? '' : '~~' . $inner . '~~';

			case 'code':
				if ( ! empty( $context['in_pre'] ) ) {
					return $this->convert_children( $node, $opts, $context );
				}
				$code_text = trim( $node->textContent );
				if ( '' === $code_text ) {
					return '';
				}
				$fence = ( false !== strpos( $code_text, '`' ) ) ? '`` ' : '`';
				return $fence . $code_text . trim( $fence );

			case 'pre':
				$lang = '';
				// Detect language from <pre class="language-..."> or child <code class="language-...">
				if ( $node instanceof DOMElement && $node->hasAttribute( 'class' ) ) {
					$lang = $this->extract_code_language( $node->getAttribute( 'class' ) );
				}
				foreach ( $node->childNodes as $child ) {
					if ( XML_ELEMENT_NODE === $child->nodeType && 'code' === strtolower( $child->nodeName ) ) {
						if ( empty( $lang ) && $child instanceof DOMElement && $child->hasAttribute( 'class' ) ) {
							$lang = $this->extract_code_language( $child->getAttribute( 'class' ) );
						}
					}
				}
				$pre_context           = $context;
				$pre_context['in_pre'] = true;
				$raw_code              = trim( $node->textContent, "\r\n" );
				$fence                 = ( isset( $opts['code_fence_style'] ) && 'tildes' === $opts['code_fence_style'] ) ? '~~~' : '```';
				return "\n\n" . $fence . $lang . "\n" . $raw_code . "\n" . $fence . "\n\n";

			case 'blockquote':
				$inner = trim( $this->convert_children( $node, $opts, $context ) );
				if ( '' === $inner ) {
					return '';
				}
				$lines  = explode( "\n", $inner );
				$quoted = array_map(
					function ( $line ) {
						return '' === trim( $line ) ? '>' : '> ' . $line;
					},
					$lines
				);
				return "\n\n" . implode( "\n", $quoted ) . "\n\n";

			case 'ul':
			case 'ol':
				$list_depth            = isset( $context['list_depth'] ) ? (int) $context['list_depth'] : 0;
				$sub_context           = $context;
				$sub_context['list_depth'] = $list_depth + 1;
				$items                 = array();
				$index                 = 1;
				$marker                = isset( $opts['bullet_list_marker'] ) ? $opts['bullet_list_marker'] : '-';

				foreach ( $node->childNodes as $child ) {
					if ( XML_ELEMENT_NODE === $child->nodeType && 'li' === strtolower( $child->nodeName ) ) {
						$indent  = str_repeat( '  ', $list_depth );
						$prefix  = ( 'ol' === $tag ) ? ( $index++ ) . '. ' : $marker . ' ';
						$li_body = trim( $this->convert_children( $child, $opts, $sub_context ) );
						// Normalize GFM task list checkbox spacing
						$li_body = preg_replace( '/^(\[[ xX]\])\s+/', '$1 ', $li_body );
						// Collapse blank lines before nested sub-lists inside a list item
						$li_body = preg_replace( "/\n{2,}([ ]{2,}[-*+] |[ ]{2,}\d+\. )/", "\n$1", $li_body );
						// Indent multi-line list items cleanly
						$li_body = preg_replace( "/\n(?!  )/", "\n" . $indent . '  ', $li_body );
						$items[] = $indent . $prefix . $li_body;
					}
				}
				if ( empty( $items ) ) {
					return '';
				}
				$spacing = ( 0 === $list_depth ) ? "\n\n" : "\n";
				return $spacing . implode( "\n", $items ) . ( 0 === $list_depth ? "\n\n" : '' );

			case 'a':
				$href  = ( $node instanceof DOMElement ) ? trim( $node->getAttribute( 'href' ) ) : '';
				$inner = trim( $this->convert_children( $node, $opts, $context ) );
				if ( '' === $inner ) {
					return '';
				}
				if ( '' === $href || 0 === strpos( strtolower( $href ), 'javascript:' ) ) {
					return $inner;
				}
				// Make relative URLs absolute for LLM context clarity
				if ( 0 === strpos( $href, '/' ) && 0 !== strpos( $href, '//' ) ) {
					$href = home_url( $href );
				}
				return '[' . $inner . '](' . $href . ')';

			case 'img':
				if ( ! ( $node instanceof DOMElement ) ) {
					return '';
				}
				$src = trim( $node->getAttribute( 'src' ) );
				if ( '' === $src || 0 === strpos( $src, 'data:' ) ) {
					return '';
				}
				$alt = trim( $node->getAttribute( 'alt' ) );
				// Contextual fallback: if alt is empty, inspect parent figure's figcaption
				if ( '' === $alt && $node->parentNode && 'figure' === strtolower( $node->parentNode->nodeName ) ) {
					foreach ( $node->parentNode->childNodes as $sibling ) {
						if ( XML_ELEMENT_NODE === $sibling->nodeType && 'figcaption' === strtolower( $sibling->nodeName ) ) {
							$alt = trim( $sibling->textContent );
							break;
						}
					}
				}
				$alt = str_replace( array( '[', ']', "\n", "\r" ), array( '(', ')', ' ', ' ' ), $alt );
				return '![' . $alt . '](' . $src . ')';

			case 'input':
				if ( $node instanceof DOMElement && 'checkbox' === strtolower( $node->getAttribute( 'type' ) ) ) {
					$checked = $node->hasAttribute( 'checked' ) || 'checked' === strtolower( $node->getAttribute( 'aria-checked' ) );
					return $checked ? '[x] ' : '[ ] ';
				}
				return '';

			case 'math':
				$alttext = ( $node instanceof DOMElement ) ? trim( $node->getAttribute( 'alttext' ) ) : '';
				if ( '' !== $alttext ) {
					return '$' . $alttext . '$';
				}
				$math_inner = trim( $node->textContent );
				return '' === $math_inner ? '' : '$' . $math_inner . '$';

			case 'figure':
				$inner = trim( $this->convert_children( $node, $opts, $context ) );
				return '' === $inner ? '' : "\n\n" . $inner . "\n\n";

			case 'figcaption':
				$inner = trim( $this->convert_children( $node, $opts, $context ) );
				return '' === $inner ? '' : "\n*" . $inner . "*\n";

			case 'table':
				return $this->convert_table( $node, $opts, $context );

			case 'dl':
				$inner = trim( $this->convert_children( $node, $opts, $context ) );
				return '' === $inner ? '' : "\n\n" . $inner . "\n\n";

			case 'dt':
				$inner = trim( $this->convert_children( $node, $opts, $context ) );
				return "\n**" . $inner . "**\n";

			case 'dd':
				$inner = trim( $this->convert_children( $node, $opts, $context ) );
				return ': ' . $inner . "\n";

			case 'details':
				$inner = trim( $this->convert_children( $node, $opts, $context ) );
				return '' === $inner ? '' : "\n\n" . $inner . "\n\n";

			case 'summary':
				$inner = trim( $this->convert_children( $node, $opts, $context ) );
				return '' === $inner ? '' : "\n\n**" . $inner . "**\n\n";

			case 'kbd':
				$inner = trim( $this->convert_children( $node, $opts, $context ) );
				return '' === $inner ? '' : '`' . $inner . '`';

			case 'mark':
				$inner = trim( $this->convert_children( $node, $opts, $context ) );
				return '' === $inner ? '' : '==' . $inner . '==';

			case 'abbr':
				$inner = trim( $this->convert_children( $node, $opts, $context ) );
				if ( '' === $inner ) {
					return '';
				}
				$title = ( $node instanceof DOMElement ) ? trim( $node->getAttribute( 'title' ) ) : '';
				return ( '' !== $title ) ? $inner . ' (' . $title . ')' : $inner;

			case 'sup':
				$inner = trim( $this->convert_children( $node, $opts, $context ) );
				if ( '' === $inner ) {
					return '';
				}
				$is_fn = false;
				if ( $node instanceof DOMElement ) {
					$class = $node->getAttribute( 'class' );
					if ( false !== strpos( $class, 'fn' ) || false !== strpos( $class, 'footnote' ) ) {
						$is_fn = true;
					}
					foreach ( $node->childNodes as $child ) {
						if ( XML_ELEMENT_NODE === $child->nodeType && $child instanceof DOMElement ) {
							$href = $child->getAttribute( 'href' );
							$role = $child->getAttribute( 'role' );
							if ( 'doc-noteref' === $role || 0 === strpos( $href, '#fn' ) ) {
								$is_fn = true;
								break;
							}
						}
					}
				}
				if ( $is_fn ) {
					$fn_num = trim( $inner, '[]' );
					return '[^' . $fn_num . ']';
				}
				return '^' . $inner . '^';

			case 'sub':
				$inner = trim( $this->convert_children( $node, $opts, $context ) );
				return '' === $inner ? '' : '~' . $inner . '~';

			case 'q':
				$inner = trim( $this->convert_children( $node, $opts, $context ) );
				return '' === $inner ? '' : '"' . $inner . '"';

			case 'cite':
				$inner = trim( $this->convert_children( $node, $opts, $context ) );
				return '' === $inner ? '' : '*' . $inner . '*';

			case 'iframe':
				if ( ! ( $node instanceof DOMElement ) ) {
					return '';
				}
				$src = trim( $node->getAttribute( 'src' ) );
				if ( '' === $src || 0 === strpos( $src, 'javascript:' ) || 0 === strpos( $src, 'about:' ) ) {
					return '';
				}
				$title = trim( $node->getAttribute( 'title' ) );
				if ( '' === $title ) {
					$title = trim( $node->getAttribute( 'aria-label' ) );
				}
				if ( '' === $title ) {
					$host  = wp_parse_url( $src, PHP_URL_HOST );
					$title = $host ? 'Embedded Media (' . $host . ')' : 'Embedded Media';
				}
				$safe_title = str_replace( array( '[', ']', "\n", "\r" ), array( '(', ')', ' ', ' ' ), $title );
				return "\n\n[" . $safe_title . '](' . $src . ")\n\n";

			case 'video':
				if ( ! ( $node instanceof DOMElement ) ) {
					return '';
				}
				$src = trim( $node->getAttribute( 'src' ) );
				if ( '' === $src ) {
					foreach ( $node->childNodes as $child ) {
						if ( XML_ELEMENT_NODE === $child->nodeType && 'source' === strtolower( $child->nodeName ) && $child instanceof DOMElement ) {
							$src = trim( $child->getAttribute( 'src' ) );
							if ( '' !== $src ) {
								break;
							}
						}
					}
				}
				if ( '' === $src || 0 === strpos( $src, 'data:' ) ) {
					return '';
				}
				$title = trim( $node->getAttribute( 'title' ) );
				if ( '' === $title ) {
					$title = trim( $node->getAttribute( 'aria-label' ) );
				}
				if ( '' === $title ) {
					$title = 'Video';
				}
				$safe_title = str_replace( array( '[', ']', "\n", "\r" ), array( '(', ')', ' ', ' ' ), $title );
				return "\n\n[Video: " . $safe_title . '](' . $src . ")\n\n";

			case 'audio':
				if ( ! ( $node instanceof DOMElement ) ) {
					return '';
				}
				$src = trim( $node->getAttribute( 'src' ) );
				if ( '' === $src ) {
					foreach ( $node->childNodes as $child ) {
						if ( XML_ELEMENT_NODE === $child->nodeType && 'source' === strtolower( $child->nodeName ) && $child instanceof DOMElement ) {
							$src = trim( $child->getAttribute( 'src' ) );
							if ( '' !== $src ) {
								break;
							}
						}
					}
				}
				if ( '' === $src || 0 === strpos( $src, 'data:' ) ) {
					return '';
				}
				$title = trim( $node->getAttribute( 'title' ) );
				if ( '' === $title ) {
					$title = trim( $node->getAttribute( 'aria-label' ) );
				}
				if ( '' === $title ) {
					$title = 'Audio';
				}
				$safe_title = str_replace( array( '[', ']', "\n", "\r" ), array( '(', ')', ' ', ' ' ), $title );
				return "\n\n[Audio: " . $safe_title . '](' . $src . ")\n\n";

			case 'div':
			case 'section':
			case 'article':
			case 'main':
			case 'header':
				$inner = trim( $this->convert_children( $node, $opts, $context ) );
				return '' === $inner ? '' : "\n\n" . $inner . "\n\n";

			default:
				return $this->convert_children( $node, $opts, $context );
		}
	}

	/**
	 * Convert an HTML `<table>` into a GitHub-Flavored Markdown table.
	 *
	 * @param DOMNode $table_node Table element.
	 * @param array   $opts       Conversion options.
	 * @param array   $context    Recursion context.
	 * @return string
	 */
	private function convert_table( DOMNode $table_node, $opts, $context ) {
		$rows = array();
		$tr_nodes = array();

		foreach ( $table_node->childNodes as $child ) {
			if ( XML_ELEMENT_NODE !== $child->nodeType ) {
				continue;
			}
			$name = strtolower( $child->nodeName );
			if ( 'tr' === $name ) {
				$tr_nodes[] = $child;
			} elseif ( in_array( $name, array( 'thead', 'tbody', 'tfoot' ), true ) ) {
				foreach ( $child->childNodes as $sub ) {
					if ( XML_ELEMENT_NODE === $sub->nodeType && 'tr' === strtolower( $sub->nodeName ) ) {
						$tr_nodes[] = $sub;
					}
				}
			}
		}

		if ( empty( $tr_nodes ) ) {
			return '';
		}

		$col_count = 0;
		$col_aligns = array();

		foreach ( $tr_nodes as $tr_idx => $tr ) {
			$cells = array();
			$c_idx = 0;
			foreach ( $tr->childNodes as $cell ) {
				if ( XML_ELEMENT_NODE === $cell->nodeType && in_array( strtolower( $cell->nodeName ), array( 'th', 'td' ), true ) ) {
					$cell_md = trim( $this->convert_children( $cell, $opts, $context ) );
					$cell_md = preg_replace( '/\s+/', ' ', $cell_md );
					$cell_md = str_replace( '|', '\\|', $cell_md );
					$cells[] = $cell_md;

					// Detect alignment from align attribute or inline CSS text-align on first row
					if ( 0 === $tr_idx && $cell instanceof DOMElement ) {
						$align      = 'left';
						$align_attr = strtolower( trim( $cell->getAttribute( 'align' ) ) );
						$style_attr = strtolower( trim( $cell->getAttribute( 'style' ) ) );
						if ( in_array( $align_attr, array( 'center', 'right' ), true ) ) {
							$align = $align_attr;
						} elseif ( false !== strpos( $style_attr, 'text-align: center' ) || false !== strpos( $style_attr, 'text-align:center' ) ) {
							$align = 'center';
						} elseif ( false !== strpos( $style_attr, 'text-align: right' ) || false !== strpos( $style_attr, 'text-align:right' ) ) {
							$align = 'right';
						}
						$col_aligns[ $c_idx ] = $align;
					}
					$c_idx++;
				}
			}
			if ( ! empty( $cells ) ) {
				$col_count = max( $col_count, count( $cells ) );
				$rows[]    = $cells;
			}
		}

		if ( empty( $rows ) || 0 === $col_count ) {
			return '';
		}

		$md_lines = array();
		foreach ( $rows as $idx => $row ) {
			while ( count( $row ) < $col_count ) {
				$row[] = '';
			}
			$md_lines[] = '| ' . implode( ' | ', $row ) . ' |';
			if ( 0 === $idx ) {
				$sep = array();
				for ( $c = 0; $c < $col_count; $c++ ) {
					$alignment = isset( $col_aligns[ $c ] ) ? $col_aligns[ $c ] : 'left';
					if ( 'center' === $alignment ) {
						$sep[] = ':---:';
					} elseif ( 'right' === $alignment ) {
						$sep[] = '---:';
					} else {
						$sep[] = '---';
					}
				}
				$md_lines[] = '| ' . implode( ' | ', $sep ) . ' |';
			}
		}

		return "\n\n" . implode( "\n", $md_lines ) . "\n\n";
	}

	/**
	 * Extract programming language identifier from a CSS class string (e.g. `language-php`, `lang-python`).
	 *
	 * @param string $class_attr Class attribute value.
	 * @return string
	 */
	private function extract_code_language( $class_attr ) {
		if ( preg_match( '/(?:language|lang|brush)-([a-zA-Z0-9_+-]+)/i', $class_attr, $matches ) ) {
			return strtolower( $matches[1] );
		}
		return '';
	}

	/**
	 * Build Markdown section for approved post comments if enabled.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	private function build_comments_markdown( $post_id ) {
		$comments = get_comments(
			array(
				'post_id' => $post_id,
				'status'  => 'approve',
				'number'  => 20,
				'order'   => 'ASC',
			)
		);

		if ( empty( $comments ) ) {
			return '';
		}

		$lines   = array( '## Comments' );
		foreach ( $comments as $comment ) {
			$author  = $comment->comment_author ? $comment->comment_author : 'Anonymous';
			$date    = mysql2date( 'Y-m-d', $comment->comment_date );
			$content = trim( wp_strip_all_tags( $comment->comment_content ) );
			$lines[] = sprintf( '- **%s** (%s): %s', $author, $date, $content );
		}

		return implode( "\n", $lines );
	}
}
