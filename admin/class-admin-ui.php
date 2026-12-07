<?php
/**
 * WordPress Admin Interface & Settings Dashboard for LLM Full Control.
 *
 * @package WP_LLM_Full_Control
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WP_LLM_Admin_UI {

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
	 * Robots manager instance.
	 *
	 * @var WP_LLM_Robots_Manager
	 */
	private $robots;

	/**
	 * Bot tracker instance.
	 *
	 * @var WP_LLM_Bot_Tracker
	 */
	private $tracker;

	/**
	 * Constructor.
	 *
	 * @param WP_LLM_Settings           $settings  Settings instance.
	 * @param WP_LLM_Markdown_Converter $converter Markdown converter.
	 * @param WP_LLM_Txt_Generator      $llms_txt  llms.txt generator.
	 * @param WP_LLM_Robots_Manager     $robots    Robots manager.
	 * @param WP_LLM_Bot_Tracker        $tracker   Bot tracker.
	 */
	public function __construct(
		WP_LLM_Settings $settings,
		WP_LLM_Markdown_Converter $converter,
		WP_LLM_Txt_Generator $llms_txt,
		WP_LLM_Robots_Manager $robots,
		WP_LLM_Bot_Tracker $tracker
	) {
		$this->settings  = $settings;
		$this->converter = $converter;
		$this->llms_txt  = $llms_txt;
		$this->robots    = $robots;
		$this->tracker   = $tracker;

		add_action( 'admin_menu', array( $this, 'register_admin_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_post_wp_llm_flush_cache', array( $this, 'handle_flush_cache' ) );
		add_action( 'admin_post_wp_llm_clear_logs', array( $this, 'handle_clear_logs' ) );
		add_action( 'admin_post_wp_llm_export_logs', array( $this, 'handle_export_logs' ) );
		add_action( 'admin_post_wp_llm_download_corpus_sample', array( $this, 'handle_download_corpus_sample' ) );
		add_action( 'admin_post_wp_llm_export_settings', array( $this, 'handle_export_settings' ) );
		add_action( 'admin_post_wp_llm_import_settings', array( $this, 'handle_import_settings' ) );
		add_action( 'admin_post_wp_llm_reset_defaults', array( $this, 'handle_reset_defaults' ) );
		add_action( 'wp_ajax_wp_llm_simulate_request', array( $this, 'handle_ajax_simulate_request' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( WP_LLM_FULL_CONTROL_FILE ), array( $this, 'add_plugin_action_links' ) );
	}

	/**
	 * Register top-level and Settings submenu items.
	 */
	public function register_admin_menu() {
		add_menu_page(
			__( 'Gatemark', 'gatemark' ),
			__( 'Gatemark', 'gatemark' ),
			'manage_options',
			'gatemark',
			array( $this, 'render_settings_page' ),
			'dashicons-superhero-alt',
			81
		);
	}

	/**
	 * Add Settings link on the Plugins list table.
	 *
	 * @param array $links Existing action links.
	 * @return array
	 */
	public function add_plugin_action_links( $links ) {
		$settings_link = sprintf(
			'<a href="%s">%s</a>',
			esc_url( admin_url( 'admin.php?page=gatemark' ) ),
			esc_html__( 'Settings', 'gatemark' )
		);
		array_unshift( $links, $settings_link );
		return $links;
	}

	/**
	 * Enqueue admin CSS and JS on the plugin settings page.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public function enqueue_assets( $hook ) {
		if ( 'toplevel_page_gatemark' !== $hook ) {
			return;
		}

		wp_enqueue_style(
			'gatemark-admin',
			WP_LLM_FULL_CONTROL_URL . 'admin/css/admin.css',
			array(),
			WP_LLM_FULL_CONTROL_VERSION
		);

		wp_enqueue_script(
			'gatemark-admin',
			WP_LLM_FULL_CONTROL_URL . 'admin/js/admin.js',
			array(),
			WP_LLM_FULL_CONTROL_VERSION,
			true
		);

		wp_localize_script(
			'gatemark-admin',
			'wpLlmAdmin',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'wp_llm_simulate_nonce' ),
			)
		);
	}

	/**
	 * Handle manual cache flush action.
	 */
	public function handle_flush_cache() {
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'wp_llm_flush_cache_action' ) ) {
			wp_die( esc_html__( 'Unauthorized request.', 'gatemark' ) );
		}
		do_action( 'wp_llm_flush_caches' );
		wp_safe_redirect( admin_url( 'admin.php?page=gatemark&tab=llms-txt&llm_notice=cache_flushed' ) );
		exit;
	}

	/**
	 * Handle clearing bot telemetry logs.
	 */
	public function handle_clear_logs() {
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'wp_llm_clear_logs_action' ) ) {
			wp_die( esc_html__( 'Unauthorized request.', 'gatemark' ) );
		}
		$this->tracker->clear_all_logs();
		wp_safe_redirect( admin_url( 'admin.php?page=gatemark&tab=inspector&llm_notice=logs_cleared' ) );
		exit;
	}

	/**
	 * Handle exporting bot telemetry logs as CSV.
	 */
	public function handle_export_logs() {
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'wp_llm_export_logs_action' ) ) {
			wp_die( esc_html__( 'Unauthorized request.', 'gatemark' ) );
		}

		$range = isset( $_GET['telemetry_range'] ) ? sanitize_key( wp_unslash( $_GET['telemetry_range'] ) ) : 'all';
		$type  = isset( $_GET['telemetry_type'] ) ? sanitize_text_field( wp_unslash( $_GET['telemetry_type'] ) ) : '';

		$csv = $this->tracker->export_logs( 10000, 'csv', $range, $type );

		$filename_parts = array( 'wp-llm-observed-traffic' );
		if ( 'all' !== $range && '' !== $range ) {
			$filename_parts[] = $range;
		}
		if ( '' !== $type ) {
			$filename_parts[] = sanitize_title( $type );
		}
		$filename_parts[] = gmdate( 'Y-m-d' );
		$filename         = sanitize_file_name( implode( '-', $filename_parts ) . '.csv' );

		header( 'Content-Type: text/csv; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'X-Telemetry-Range: ' . ( '' !== $range ? $range : 'all' ) );
		if ( '' !== $type ) {
			header( 'X-Telemetry-Type: ' . sanitize_key( $type ) );
		}
		header( 'Pragma: no-cache' );
		header( 'Expires: 0' );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV download; HTML escaping would corrupt the data.
		echo $csv;
		exit;
	}

	/**
	 * Handle downloading a bounded corpus sample as Markdown.
	 */
	public function handle_download_corpus_sample() {
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'wp_llm_download_corpus_sample_action' ) ) {
			wp_die( esc_html__( 'Unauthorized request.', 'gatemark' ), 403 );
		}

		if ( ! $this->settings->get( 'enable_llms_full_txt', true ) ) {
			wp_die( esc_html__( 'Full corpus is currently disabled.', 'gatemark' ), 403 );
		}

		$page_data = $this->llms_txt->get_corpus_page( 1 );
		$content   = isset( $page_data['content'] ) ? $page_data['content'] : '';

		$filename = sanitize_file_name( sprintf( 'llms-full-corpus-sample-%s.md', gmdate( 'Y-m-d' ) ) );

		header( 'Content-Type: text/markdown; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'Cache-Control: private, no-store, no-cache, must-revalidate' );
		header( 'Pragma: no-cache' );
		header( 'Expires: 0' );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Direct Markdown file download.
		echo $content;
		exit;
	}

	/**
	 * Handle exporting plugin configuration as a JSON file.
	 */
	public function handle_export_settings() {
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'wp_llm_export_settings_action' ) ) {
			wp_die( esc_html__( 'Unauthorized request.', 'gatemark' ) );
		}
		$settings = $this->settings->get_all();
		header( 'Content-Type: application/json; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="gatemark-settings-' . gmdate( 'Y-m-d' ) . '.json"' );
		echo wp_json_encode( $settings, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
		exit;
	}

	/**
	 * Handle importing plugin configuration from JSON.
	 */
	public function handle_import_settings() {
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'wp_llm_import_settings_action' ) ) {
			wp_die( esc_html__( 'Unauthorized request.', 'gatemark' ) );
		}
		$raw_json = isset( $_POST['wp_llm_import_json'] ) && is_string( $_POST['wp_llm_import_json'] ) ? sanitize_textarea_field( wp_unslash( $_POST['wp_llm_import_json'] ) ) : '';
		$decoded  = json_decode( $raw_json, true );
		$defaults = WP_LLM_Settings::get_defaults();
		if ( is_array( $decoded ) && $this->is_complete_settings_backup( $decoded, $defaults ) ) {
			// Ignore unknown keys so a backup from a newer version cannot invoke form-only actions,
			// and explicitly sanitize every setting value before storage.
			$sanitized = $this->settings->sanitize_settings( array_intersect_key( $decoded, $defaults ) );
			$this->settings->update( $sanitized );
			wp_safe_redirect( admin_url( 'admin.php?page=gatemark&llm_notice=imported' ) );
			exit;
		}
		wp_safe_redirect( admin_url( 'admin.php?page=gatemark&llm_notice=import_error' ) );
		exit;
	}

	/**
	 * Check that an imported file has the complete exported settings shape.
	 *
	 * @param mixed $value    Candidate decoded JSON value.
	 * @param mixed $defaults Current settings defaults.
	 * @return bool
	 */
	private function is_complete_settings_backup( $value, $defaults ) {
		if ( is_array( $defaults ) ) {
			if ( ! is_array( $value ) ) {
				return false;
			}
			if ( array_keys( $defaults ) !== range( 0, count( $defaults ) - 1 ) ) {
				foreach ( $defaults as $key => $default ) {
					if ( ! array_key_exists( $key, $value ) || ! $this->is_complete_settings_backup( $value[ $key ], $default ) ) {
						return false;
					}
				}
				return true;
			}
			if ( empty( $defaults ) ) {
				return true;
			}
			$default_item = reset( $defaults );
			foreach ( $value as $item ) {
				if ( ! $this->is_complete_settings_backup( $item, $default_item ) ) {
					return false;
				}
			}
			return true;
		}

		if ( is_bool( $defaults ) ) {
			return is_bool( $value );
		}
		if ( is_int( $defaults ) ) {
			return is_int( $value );
		}
		if ( is_float( $defaults ) ) {
			return is_float( $value ) || is_int( $value );
		}
		return is_string( $value );
	}

	/**
	 * Select an eligible published post for the simulator and example commands.
	 * Filters out password-protected and LLM-excluded entries, restricting to
	 * currently active and public configured Markdown post types.
	 *
	 * @param array $settings Current settings.
	 * @return WP_Post|null
	 */
	public function get_eligible_sample_post( $settings ) {
		$configured_types = isset( $settings['markdown_post_types'] ) ? (array) $settings['markdown_post_types'] : array( 'post', 'page' );
		$public_types     = array_keys( get_post_types( array( 'public' => true ) ) );
		$allowed_types    = array_values( array_intersect( $configured_types, $public_types ) );

		if ( empty( $allowed_types ) ) {
			return null;
		}

		$query = new WP_Query(
			array(
				'post_type'      => $allowed_types,
				'post_status'    => 'publish',
				'has_password'   => false,
				'posts_per_page' => 1,
				'orderby'        => 'date',
				'order'          => 'DESC',
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Needed to honour the per-post exclusion flag; result sets are small and capped.
					'relation' => 'OR',
					array( 'key' => '_wp_llm_exclude_from_llm', 'compare' => 'NOT EXISTS' ),
					array( 'key' => '_wp_llm_exclude_from_llm', 'value' => '', 'compare' => '=' ),
					array( 'key' => '_wp_llm_exclude_from_llm', 'value' => '0', 'compare' => '=' ),
				),
				'no_found_rows'  => true,
			)
		);

		return ! empty( $query->posts ) ? $query->posts[0] : null;
	}

	/**
	 * Handle resetting settings to defaults.
	 */
	public function handle_reset_defaults() {
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'wp_llm_reset_defaults_action' ) ) {
			wp_die( esc_html__( 'Unauthorized request.', 'gatemark' ) );
		}
		update_option( WP_LLM_Settings::OPTION_KEY, WP_LLM_Settings::get_defaults() );
		do_action( 'wp_llm_flush_caches' );
		wp_safe_redirect( admin_url( 'admin.php?page=gatemark&llm_notice=reset' ) );
		exit;
	}

	/**
	 * Handle AJAX request from the Interactive AI Agent Request Simulator.
	 * Performs a server-side loopback request so custom User-Agent headers (e.g. ChatGPT-User, GPTBot) can be tested.
	 */
	public function handle_ajax_simulate_request() {
		if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( 'wp_llm_simulate_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Unauthorized simulator request.', 'gatemark' ) ), 403 );
		}

		$target_url = isset( $_POST['url'] ) ? esc_url_raw( wp_unslash( $_POST['url'] ) ) : '';
		$persona    = isset( $_POST['persona'] ) ? sanitize_key( wp_unslash( $_POST['persona'] ) ) : 'claude_code';

		$site_host   = wp_parse_url( home_url(), PHP_URL_HOST );
		$target_host = wp_parse_url( $target_url, PHP_URL_HOST );

		$site_parts   = wp_parse_url( home_url() );
		$target_parts = wp_parse_url( $target_url );
		$site_scheme  = isset( $site_parts['scheme'] ) ? strtolower( $site_parts['scheme'] ) : '';
		$target_scheme = isset( $target_parts['scheme'] ) ? strtolower( $target_parts['scheme'] ) : '';
		$site_port    = isset( $site_parts['port'] ) ? (int) $site_parts['port'] : ( 'https' === $site_scheme ? 443 : 80 );
		$target_port  = isset( $target_parts['port'] ) ? (int) $target_parts['port'] : ( 'https' === $target_scheme ? 443 : 80 );
		if ( empty( $target_url ) || empty( $target_host ) || empty( $site_host ) || ! in_array( $target_scheme, array( 'http', 'https' ), true ) || $site_scheme !== $target_scheme || $site_port !== $target_port || isset( $target_parts['user'] ) || strtolower( $site_host ) !== strtolower( $target_host ) ) {
			wp_send_json_error( array( 'message' => __( 'Simulator only allows testing URLs on this site.', 'gatemark' ) ), 400 );
		}

		$headers = array();
		switch ( $persona ) {
			case 'claude_code':
				$headers['User-Agent'] = 'Claude-Code/1.0 (+https://anthropic.com)';
				$headers['Accept']     = 'text/markdown, text/html;q=0.8';
				break;
			case 'chatgpt_user':
				$headers['User-Agent'] = 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible; ChatGPT-User/1.0; +https://openai.com/bot';
				$headers['Accept']     = 'text/html,application/xhtml+xml';
				break;
			case 'perplexity_bot':
				$headers['User-Agent'] = 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible; PerplexityBot/1.0; +https://perplexity.ai/perplexitybot';
				$headers['Accept']     = 'text/html,application/xhtml+xml';
				break;
			case 'deepseek_bot':
				$headers['User-Agent'] = 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible; DeepSeekBot/1.0; +https://deepseek.com';
				$headers['Accept']     = 'text/html,application/xhtml+xml';
				break;
			case 'tavily_bot':
				$headers['User-Agent'] = 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible; TavilyBot/1.0; +https://tavily.com';
				$headers['Accept']     = 'text/html,application/xhtml+xml';
				break;
			case 'gptbot':
				$headers['User-Agent'] = 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible; GPTBot/1.0; +https://openai.com/gptbot';
				$headers['Accept']     = 'text/html,application/xhtml+xml';
				break;
			default:
				$headers['User-Agent'] = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 Chrome/125.0.0.0 Safari/537.36';
				$headers['Accept']     = 'text/html,application/xhtml+xml';
				break;
		}

		$request_url = $target_url;
		$parsed_port = wp_parse_url( $target_url, PHP_URL_PORT );
		if ( in_array( strtolower( $target_host ), array( 'localhost', '127.0.0.1' ), true ) && ! empty( $parsed_port ) && 80 !== (int) $parsed_port ) {
			$path        = wp_parse_url( $target_url, PHP_URL_PATH );
			$query       = wp_parse_url( $target_url, PHP_URL_QUERY );
			$request_url = 'http://127.0.0.1' . ( $path ? $path : '/' ) . ( $query ? '?' . $query : '' );
			$headers['Host'] = $target_host . ':' . $parsed_port;
		}

		$start_time = microtime( true );
		$response   = wp_remote_get(
			$request_url,
			array(
				'headers'   => $headers,
				'timeout'   => 10,
				'sslverify' => true,
				'redirection' => 0,
			)
		);
		$latency_ms = round( ( microtime( true ) - $start_time ) * 1000, 1 );

		if ( is_wp_error( $response ) ) {
			wp_send_json_error( array( 'message' => $response->get_error_message() ), 500 );
		}

		$status_code = wp_remote_retrieve_response_code( $response );
		$status_msg  = wp_remote_retrieve_response_message( $response );
		$raw_headers = wp_remote_retrieve_headers( $response );
		$body        = wp_remote_retrieve_body( $response );

		$out_headers = array();
		if ( $raw_headers instanceof Requests_Utility_CaseInsensitiveDictionary || is_iterable( $raw_headers ) ) {
			foreach ( $raw_headers as $k => $v ) {
				$k_lower = strtolower( (string) $k );
				if ( 0 === strpos( $k_lower, 'x-' ) || in_array( $k_lower, array( 'content-type', 'vary', 'link', 'content-signal', 'cache-control', 'etag', 'last-modified' ), true ) ) {
					$out_headers[ $k_lower ] = is_array( $v ) ? implode( ', ', $v ) : (string) $v;
				}
			}
		}

		wp_send_json_success(
			array(
				'status'      => $status_code,
				'status_text' => $status_msg,
				'latency_ms'  => $latency_ms,
				'headers'     => $out_headers,
				'body'        => mb_substr( $body, 0, 800, 'UTF-8' ) . ( mb_strlen( $body, 'UTF-8' ) > 800 ? "\n... [truncated]" : '' ),
			)
		);
	}

	/**
	 * Render the complete tabbed settings interface.
	 */
	public function render_settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$s          = $this->settings->get_all();
		$opt_key    = WP_LLM_Settings::OPTION_KEY;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$active_tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'overview';
		$valid_tabs = array( 'overview', 'markdown', 'llms-txt', 'html', 'robots', 'inspector', 'coverage' );
		if ( ! in_array( $active_tab, $valid_tabs, true ) ) {
			$active_tab = 'overview';
		}

		$public_post_types = get_post_types( array( 'public' => true ), 'objects' );
		unset( $public_post_types['attachment'] );

		$known_bots = WP_LLM_Settings::get_known_bots();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$telemetry_range = isset( $_GET['telemetry_range'] ) ? sanitize_key( wp_unslash( $_GET['telemetry_range'] ) ) : 'all';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$telemetry_type  = isset( $_GET['telemetry_type'] ) ? sanitize_text_field( wp_unslash( $_GET['telemetry_type'] ) ) : '';
		$valid_ranges    = array( 'all', 'today', '7d', '30d' );
		if ( ! in_array( $telemetry_range, $valid_ranges, true ) ) {
			$telemetry_range = 'all';
		}

		$stats = $this->tracker ? $this->tracker->get_stats_summary( array(
			'date_range'   => $telemetry_range,
			'request_type' => $telemetry_type,
		) ) : array(
			'total'        => 0,
			'total_today'  => 0,
			'total_7d'     => 0,
			'total_30d'    => 0,
			'scoped_total' => 0,
			'date_range'   => 'all',
			'request_type' => '',
			'by_type'      => array(),
			'by_bot'       => array(),
			'by_referral'  => array(),
			'recent_logs'  => array(),
		);

		$available_request_types = $this->tracker ? $this->tracker->get_distinct_request_types() : array();

		$sample_post       = $this->get_eligible_sample_post( $s );
		$sample_url        = $sample_post ? get_permalink( $sample_post ) : '';
		$llms_txt_enabled  = ! empty( $s['enable_llms_txt'] );
		$llms_full_enabled = ! empty( $s['enable_llms_full_txt'] );
		$openapi_enabled   = 'strict_lockdown' !== $s['preset_mode'] && ! empty( $s['enable_rest_api'] );

		$preset_labels = array(
			'full_visibility_recommended' => __( 'Full Visibility (Recommended)', 'gatemark' ),
			'search_only_block_training'  => __( 'Search Assistants Only', 'gatemark' ),
			'developer_docs'              => __( 'Developer Docs & Coding Agents', 'gatemark' ),
			'strict_lockdown'             => __( 'Strict AI Lockdown', 'gatemark' ),
			'custom'                      => __( 'Custom Settings', 'gatemark' ),
		);
		$current_preset_mode = ! empty( $s['preset_mode'] ) ? $s['preset_mode'] : 'custom';
		$active_preset_label = isset( $preset_labels[ $current_preset_mode ] ) ? $preset_labels[ $current_preset_mode ] : __( 'Active Strategy', 'gatemark' );
		$is_lockdown         = ( 'strict_lockdown' === $current_preset_mode );
		?>
		<div class="wrap wp-llm-admin-wrap">
			<div class="wp-llm-header">
				<div>
					<div class="wp-llm-header-title-row">
						<h1><?php esc_html_e( 'Gatemark', 'gatemark' ); ?></h1>
						<span class="wp-llm-status-pill <?php echo ! empty( $s['enable_accept_markdown'] ) ? 'is-enabled' : 'is-disabled'; ?>">
							<span class="wp-llm-status-pulse"></span>
							<?php echo ! empty( $s['enable_accept_markdown'] ) ? esc_html__( 'HTTP Negotiation Enabled', 'gatemark' ) : esc_html__( 'HTTP Negotiation Disabled', 'gatemark' ); ?>
						</span>
						<span class="wp-llm-badge wp-llm-badge-info" style="font-family: var(--wp-llm-font-mono);">
							v<?php echo esc_html( WP_LLM_FULL_CONTROL_VERSION ); ?>
						</span>
					</div>
					<p>
						<?php esc_html_e( 'Serve clean Markdown to AI agents, manage /llms.txt, and control AI crawlers in robots.txt.', 'gatemark' ); ?>
					</p>
				</div>
				<div class="wp-llm-endpoint-pills">
					<?php if ( $llms_txt_enabled ) : ?>
						<a href="<?php echo esc_url( home_url( '/llms.txt' ) ); ?>" target="_blank" class="wp-llm-endpoint-pill" title="<?php esc_attr_e( 'Open curated site index', 'gatemark' ); ?>">
							<code>/llms.txt</code> ↗
						</a>
					<?php else : ?>
						<span class="wp-llm-endpoint-pill is-disabled" aria-disabled="true"><code>/llms.txt</code> <span class="wp-llm-endpoint-state"><?php esc_html_e( 'Disabled', 'gatemark' ); ?></span></span>
					<?php endif; ?>
					<?php if ( $llms_full_enabled ) : ?>
						<a href="<?php echo esc_url( home_url( '/llms-full.txt' ) ); ?>" target="_blank" class="wp-llm-endpoint-pill" title="<?php esc_attr_e( 'Open first corpus page', 'gatemark' ); ?>">
							<code>/llms-full.txt</code> ↗
						</a>
					<?php else : ?>
						<span class="wp-llm-endpoint-pill is-disabled" aria-disabled="true"><code>/llms-full.txt</code> <span class="wp-llm-endpoint-state"><?php esc_html_e( 'Disabled', 'gatemark' ); ?></span></span>
					<?php endif; ?>
					<?php if ( $openapi_enabled ) : ?>
						<a href="<?php echo esc_url( home_url( '/.well-known/openapi.json' ) ); ?>" target="_blank" class="wp-llm-endpoint-pill" title="<?php esc_attr_e( 'Open OpenAPI 3.1 specification', 'gatemark' ); ?>">
							<code>openapi.json</code> ↗
						</a>
					<?php else : ?>
						<span class="wp-llm-endpoint-pill is-disabled" aria-disabled="true"><code>openapi.json</code> <span class="wp-llm-endpoint-state"><?php esc_html_e( 'Disabled', 'gatemark' ); ?></span></span>
					<?php endif; ?>
					<a href="<?php echo esc_url( home_url( '/robots.txt' ) ); ?>" target="_blank" class="wp-llm-endpoint-pill" title="<?php esc_attr_e( 'Open robots.txt directives', 'gatemark' ); ?>">
						<code>/robots.txt</code> ↗
					</a>
				</div>
			</div>

			<?php $this->render_notices(); ?>

			<?php $settings_page_url = admin_url( 'admin.php?page=gatemark' ); ?>
			<nav class="nav-tab-wrapper">
				<a href="<?php echo esc_url( add_query_arg( 'tab', 'overview', $settings_page_url ) ); ?>" class="nav-tab wp-llm-nav-tab <?php echo 'overview' === $active_tab ? 'nav-tab-active' : ''; ?>" data-tab="overview" <?php echo 'overview' === $active_tab ? 'aria-current="page"' : ''; ?>>
					<?php esc_html_e( 'Overview', 'gatemark' ); ?>
				</a>
				<a href="<?php echo esc_url( add_query_arg( 'tab', 'markdown', $settings_page_url ) ); ?>" class="nav-tab wp-llm-nav-tab <?php echo 'markdown' === $active_tab ? 'nav-tab-active' : ''; ?>" data-tab="markdown" <?php echo 'markdown' === $active_tab ? 'aria-current="page"' : ''; ?>>
					<?php esc_html_e( 'Markdown', 'gatemark' ); ?>
				</a>
				<a href="<?php echo esc_url( add_query_arg( 'tab', 'llms-txt', $settings_page_url ) ); ?>" class="nav-tab wp-llm-nav-tab <?php echo 'llms-txt' === $active_tab ? 'nav-tab-active' : ''; ?>" data-tab="llms-txt" <?php echo 'llms-txt' === $active_tab ? 'aria-current="page"' : ''; ?>>
					<?php esc_html_e( '/llms.txt', 'gatemark' ); ?>
				</a>
				<a href="<?php echo esc_url( add_query_arg( 'tab', 'html', $settings_page_url ) ); ?>" class="nav-tab wp-llm-nav-tab <?php echo 'html' === $active_tab ? 'nav-tab-active' : ''; ?>" data-tab="html" <?php echo 'html' === $active_tab ? 'aria-current="page"' : ''; ?>>
					<?php esc_html_e( 'Clean HTML', 'gatemark' ); ?>
				</a>
				<a href="<?php echo esc_url( add_query_arg( 'tab', 'robots', $settings_page_url ) ); ?>" class="nav-tab wp-llm-nav-tab <?php echo 'robots' === $active_tab ? 'nav-tab-active' : ''; ?>" data-tab="robots" <?php echo 'robots' === $active_tab ? 'aria-current="page"' : ''; ?>>
					<?php esc_html_e( 'robots.txt & Bots', 'gatemark' ); ?>
				</a>
				<a href="<?php echo esc_url( add_query_arg( 'tab', 'inspector', $settings_page_url ) ); ?>" class="nav-tab wp-llm-nav-tab <?php echo 'inspector' === $active_tab ? 'nav-tab-active' : ''; ?>" data-tab="inspector" <?php echo 'inspector' === $active_tab ? 'aria-current="page"' : ''; ?>>
					<?php esc_html_e( 'Inspector & Logs', 'gatemark' ); ?>
				</a>
				<a href="<?php echo esc_url( add_query_arg( 'tab', 'coverage', $settings_page_url ) ); ?>" class="nav-tab wp-llm-nav-tab <?php echo 'coverage' === $active_tab ? 'nav-tab-active' : ''; ?>" data-tab="coverage" <?php echo 'coverage' === $active_tab ? 'aria-current="page"' : ''; ?>>
					<?php esc_html_e( 'Content Coverage', 'gatemark' ); ?>
				</a>
			</nav>

			<form id="wp-llm-settings-form" method="post" action="options.php">
				<?php settings_fields( 'wp_llm_full_control_group' ); ?>
				<input type="hidden" id="wp_llm_active_tab" name="_wp_llm_active_tab" value="<?php echo esc_attr( $active_tab ); ?>" />
				<input type="hidden" name="<?php echo esc_attr( $opt_key ); ?>[preset_mode]" value="<?php echo esc_attr( $s['preset_mode'] ); ?>" />

				<!-- ============================================================ -->
				<!-- TAB 1: OVERVIEW & PRESETS                                    -->
				<!-- ============================================================ -->
				<div id="wp-llm-panel-overview" class="wp-llm-tab-panel <?php echo 'overview' === $active_tab ? 'active' : ''; ?>">
					<!-- First Delivery Checklist / Get Started Card -->
					<div id="wp-llm-get-started-card" class="wp-llm-card wp-llm-get-started-card">
						<div class="wp-llm-get-started-header">
							<div>
								<span class="wp-llm-badge wp-llm-badge-primary"><?php esc_html_e( 'GETTING STARTED', 'gatemark' ); ?></span>
								<h2 class="wp-llm-get-started-title"><?php esc_html_e( 'First Delivery Checklist', 'gatemark' ); ?></h2>
								<p class="wp-llm-get-started-subtitle">
									<?php esc_html_e( 'Verify your site’s AI readiness in 3 steps: review your strategy, check active endpoints, and run a simulated response check.', 'gatemark' ); ?>
								</p>
							</div>
							<button type="button" id="wp-llm-dismiss-guide" class="button-link wp-llm-guide-dismiss-btn" aria-label="<?php esc_attr_e( 'Dismiss first delivery checklist', 'gatemark' ); ?>">
								<?php esc_html_e( 'Dismiss guide', 'gatemark' ); ?> &times;
							</button>
						</div>

						<div class="wp-llm-guide-steps">
							<!-- Step 1 -->
							<div class="wp-llm-guide-step">
								<div class="wp-llm-guide-step-badge">1</div>
								<div class="wp-llm-guide-step-body">
									<div class="wp-llm-guide-step-heading">
										<strong><?php esc_html_e( 'Review Delivery Strategy', 'gatemark' ); ?></strong>
									</div>
									<div class="wp-llm-guide-strategy-pill">
										<span class="wp-llm-badge <?php echo $is_lockdown ? 'wp-llm-badge-warning' : 'wp-llm-badge-info'; ?>">
											<?php echo esc_html( $active_preset_label ); ?>
										</span>
									</div>
									<p>
										<?php esc_html_e( 'Your active profile determines crawler rules and content formats. You can change presets below or fine-tune tabs anytime.', 'gatemark' ); ?>
									</p>
									<div class="wp-llm-guide-step-actions">
										<a href="#wp-llm-presets-section" class="button button-secondary wp-llm-btn-sm wp-llm-scroll-presets">
											<?php esc_html_e( 'Review Presets Below', 'gatemark' ); ?> ↓
										</a>
									</div>
								</div>
							</div>

							<!-- Step 2 -->
							<div class="wp-llm-guide-step">
								<div class="wp-llm-guide-step-badge">2</div>
								<div class="wp-llm-guide-step-body">
									<div class="wp-llm-guide-step-heading">
										<strong><?php esc_html_e( 'Check Active Endpoints & Directives', 'gatemark' ); ?></strong>
									</div>
									<?php if ( $is_lockdown ) : ?>
										<p>
											<?php esc_html_e( 'Directives request that AI crawlers do not index or train on your content, and Markdown delivery endpoints are disabled.', 'gatemark' ); ?>
										</p>
										<p class="wp-llm-guide-note">
											<strong><?php esc_html_e( 'Advisory note:', 'gatemark' ); ?></strong> <?php esc_html_e( 'Crawler directives (robots.txt and X-Robots-Tag: noai) are advisory instructions for compliant crawlers; they do not cryptographically block access.', 'gatemark' ); ?>
										</p>
										<div class="wp-llm-guide-step-actions">
											<a href="<?php echo esc_url( home_url( '/robots.txt' ) ); ?>" target="_blank" class="button button-secondary wp-llm-btn-sm">
												<code>/robots.txt</code> ↗
											</a>
											<button type="button" class="button button-secondary wp-llm-btn-sm wp-llm-switch-tab" data-tab="robots">
												<?php esc_html_e( 'View Bot Rules', 'gatemark' ); ?>
											</button>
										</div>
									<?php else : ?>
										<p>
											<?php if ( $llms_txt_enabled ) : ?>
												<?php esc_html_e( 'Your site serves a curated index at /llms.txt and token-efficient Markdown representations for coding agents.', 'gatemark' ); ?>
											<?php else : ?>
												<?php esc_html_e( 'Content negotiation is configured based on your saved settings.', 'gatemark' ); ?>
											<?php endif; ?>
										</p>
										<p class="wp-llm-guide-note">
											<strong><?php esc_html_e( 'Advisory note:', 'gatemark' ); ?></strong> <?php esc_html_e( 'Enabling endpoints allows AI tools to read your content when requested; it does not guarantee immediate external indexation.', 'gatemark' ); ?>
										</p>
										<div class="wp-llm-guide-step-actions">
											<?php if ( $llms_txt_enabled ) : ?>
												<a href="<?php echo esc_url( home_url( '/llms.txt' ) ); ?>" target="_blank" class="button button-secondary wp-llm-btn-sm">
													<code>/llms.txt</code> ↗
												</a>
											<?php endif; ?>
											<?php if ( ! empty( $sample_url ) && ! empty( $s['enable_md_extension'] ) ) : ?>
												<a href="<?php echo esc_url( $sample_url . '.md' ); ?>" target="_blank" class="button button-secondary wp-llm-btn-sm">
													<?php esc_html_e( 'Sample .md URL', 'gatemark' ); ?> ↗
												</a>
											<?php endif; ?>
										</div>
									<?php endif; ?>
								</div>
							</div>

							<!-- Step 3 -->
							<div class="wp-llm-guide-step">
								<div class="wp-llm-guide-step-badge">3</div>
								<div class="wp-llm-guide-step-body">
									<div class="wp-llm-guide-step-heading">
										<strong><?php esc_html_e( 'Run Simulated Delivery Check', 'gatemark' ); ?></strong>
									</div>
									<p>
										<?php if ( $is_lockdown ) : ?>
											<?php esc_html_e( 'Test the simulator to verify that simulated AI bots receive blocked or standard HTML responses without Markdown representation.', 'gatemark' ); ?>
										<?php else : ?>
											<?php esc_html_e( 'Test simulated requests to see headers, token savings, and clean Markdown formatting for AI personas like Claude Code.', 'gatemark' ); ?>
										<?php endif; ?>
									</p>
									<p class="wp-llm-guide-note">
										<strong><?php esc_html_e( 'Test note:', 'gatemark' ); ?></strong> <?php esc_html_e( 'A successful simulation confirms local server delivery behavior; it does not imply external crawlers have crawled your site.', 'gatemark' ); ?>
									</p>
									<div class="wp-llm-guide-step-actions">
										<button type="button" class="button button-primary wp-llm-btn-sm wp-llm-switch-tab wp-llm-sim-guide-btn" data-tab="inspector" data-persona="<?php echo $is_lockdown ? 'gptbot' : 'claude_code'; ?>">
											<?php esc_html_e( 'Open Request Simulator', 'gatemark' ); ?> →
										</button>
									</div>
								</div>
							</div>
						</div>
					</div>

					<div id="wp-llm-reopen-guide-wrap" class="wp-llm-reopen-guide-wrap" style="display: none;">
						<button type="button" id="wp-llm-reopen-guide" class="button button-secondary">
							<span class="dashicons dashicons-clipboard" style="margin-top: 3px; font-size: 16px;"></span>
							<?php esc_html_e( 'Show First Delivery Checklist', 'gatemark' ); ?>
						</button>
					</div>

					<div class="wp-llm-card" id="wp-llm-presets-section">
						<h2><?php esc_html_e( 'Quick Configuration Presets', 'gatemark' ); ?></h2>
						<p><?php esc_html_e( 'Apply a pre-configured optimization profile with one click, or customize every setting across the tabs above.', 'gatemark' ); ?></p>

						<div class="wp-llm-preset-cards">
							<?php
							$presets = array(
								'full_visibility_recommended' => array(
									'title' => __( 'Full Visibility (Recommended)', 'gatemark' ),
									'desc'  => __( 'Full visibility: Clean HTML for ChatGPT/Perplexity, Accept: text/markdown & .md URLs for coding agents, /llms.txt enabled, all AI bots allowed.', 'gatemark' ),
								),
								'search_only_block_training'  => array(
									'title' => __( 'Search Assistants Only', 'gatemark' ),
									'desc'  => __( 'Allow live search/citation bots (ChatGPT-User, OAI-SearchBot, PerplexityBot, Claude-Web) + Markdown negotiation, while requesting that foundation model training crawlers do not crawl (GPTBot, CCBot, Google-Extended).', 'gatemark' ),
								),
								'developer_docs'              => array(
									'title' => __( 'Developer Docs & Coding Agents', 'gatemark' ),
									'desc'  => __( 'Tailored for Claude Code, Cursor & OpenCode: Rich YAML frontmatter with token counts, direct .md links in /llms.txt, and /llms-full.txt corpus.', 'gatemark' ),
								),
								'strict_lockdown'             => array(
									'title' => __( 'Strict AI Lockdown', 'gatemark' ),
									'desc'  => __( 'Disallow all AI bots in robots.txt, emit X-Robots-Tag: noai, and disable /llms.txt and Markdown endpoints.', 'gatemark' ),
								),
							);
							$preset_diffs = array();
							foreach ( $presets as $preset_key => $preset_info ) {
								$preset_diffs[ $preset_key ] = WP_LLM_Settings::diff_preset( $preset_key, $s );
							}
							foreach ( $presets as $preset_key => $preset_info ) :
								$is_active = ( $s['preset_mode'] === $preset_key );
								?>
								<div class="wp-llm-preset-card <?php echo $is_active ? 'active' : ''; ?>">
									<h3>
										<?php echo esc_html( $preset_info['title'] ); ?>
										<?php if ( $is_active ) : ?>
											<span class="wp-llm-badge wp-llm-badge-info"><?php esc_html_e( 'Active', 'gatemark' ); ?></span>
										<?php endif; ?>
									</h3>
									<p><?php echo esc_html( $preset_info['desc'] ); ?></p>
									<button type="submit" name="<?php echo esc_attr( $opt_key ); ?>[_apply_preset]" value="<?php echo esc_attr( $preset_key ); ?>" class="button wp-llm-preset-trigger <?php echo $is_active ? 'button-primary' : ''; ?>" data-preset="<?php echo esc_attr( $preset_key ); ?>" data-title="<?php echo esc_attr( $preset_info['title'] ); ?>" data-diff="<?php echo esc_attr( wp_json_encode( $preset_diffs[ $preset_key ] ) ); ?>">
										<?php echo $is_active ? esc_html__( 'Review & Re-apply Preset', 'gatemark' ) : esc_html__( 'Review & Apply Preset', 'gatemark' ); ?>
									</button>
								</div>
							<?php endforeach; ?>
						</div>

						<!-- Preset Review & Confirmation Modal -->
						<div id="wp-llm-preset-modal" class="wp-llm-modal-backdrop" style="display: none;" role="dialog" aria-modal="true" aria-labelledby="wp-llm-modal-title">
							<div class="wp-llm-modal-card">
								<div class="wp-llm-modal-header">
									<div>
										<span class="wp-llm-badge wp-llm-badge-primary"><?php esc_html_e( 'PRESET REVIEW', 'gatemark' ); ?></span>
										<h2 id="wp-llm-modal-title" class="wp-llm-modal-title"><?php esc_html_e( 'Review Preset Changes', 'gatemark' ); ?></h2>
									</div>
									<button type="button" class="wp-llm-modal-close" aria-label="<?php esc_attr_e( 'Close review dialog', 'gatemark' ); ?>">&times;</button>
								</div>
								<div class="wp-llm-modal-body">
									<div class="wp-llm-modal-notice">
										<strong><?php esc_html_e( 'Scope of Preview:', 'gatemark' ); ?></strong>
										<?php esc_html_e( 'This comparison reflects your current saved database settings against the candidate preset. Any unsaved edits in other tabs are not included and will not be applied.', 'gatemark' ); ?>
									</div>
									<div id="wp-llm-modal-diff-content"></div>
								</div>
								<div class="wp-llm-modal-footer">
									<button type="button" id="wp-llm-cancel-preset" class="button button-secondary">
										<?php esc_html_e( 'Cancel (Keep Current Settings)', 'gatemark' ); ?>
									</button>
									<button type="submit" id="wp-llm-confirm-preset" name="<?php echo esc_attr( $opt_key ); ?>[_apply_preset]" value="" class="button button-primary">
										<?php esc_html_e( 'Confirm & Apply Preset', 'gatemark' ); ?>
									</button>
								</div>
							</div>
						</div>
					</div>

					<div class="wp-llm-grid-2">
						<div class="wp-llm-card">
							<h2><?php esc_html_e( 'What Actually Works (Active Strategy Checklist)', 'gatemark' ); ?></h2>
							<table class="wp-llm-bot-table">
								<tbody>
									<tr>
										<td>
											<strong><?php esc_html_e( '1. Clean Server-Rendered HTML (For Chat Assistants)', 'gatemark' ); ?></strong>
											<div class="description"><?php esc_html_e( 'ChatGPT-User & Perplexity read rendered HTML. Delivers semantic article body landmarks without cloaking or UA-sniffing.', 'gatemark' ); ?></div>
										</td>
										<td style="width: 110px; text-align: right;">
											<?php if ( $s['inject_semantic_landmarks'] ) : ?>
												<span class="wp-llm-badge wp-llm-badge-success"><?php esc_html_e( 'Enabled', 'gatemark' ); ?></span>
											<?php else : ?>
												<span class="wp-llm-badge wp-llm-badge-warning"><?php esc_html_e( 'Disabled', 'gatemark' ); ?></span>
											<?php endif; ?>
										</td>
									</tr>
									<tr>
										<td>
											<strong><?php esc_html_e( '2. Content Negotiation (Accept: text/markdown)', 'gatemark' ); ?></strong>
											<div class="description"><?php esc_html_e( 'Coding agents (Claude Code, Cursor, OpenCode) send Accept: text/markdown to request token-efficient text.', 'gatemark' ); ?></div>
										</td>
										<td style="text-align: right;">
											<?php if ( $s['enable_accept_markdown'] ) : ?>
												<span class="wp-llm-badge wp-llm-badge-success"><?php esc_html_e( 'Enabled', 'gatemark' ); ?></span>
											<?php else : ?>
												<span class="wp-llm-badge wp-llm-badge-warning"><?php esc_html_e( 'Disabled', 'gatemark' ); ?></span>
											<?php endif; ?>
										</td>
									</tr>
									<tr>
										<td>
											<strong><?php esc_html_e( '3. Direct .md URLs & <link rel="alternate">', 'gatemark' ); ?></strong>
											<div class="description"><?php esc_html_e( 'Every post/page can be fetched at /slug.md and advertises its Markdown twin in HTTP headers & <head>.', 'gatemark' ); ?></div>
										</td>
										<td style="text-align: right;">
											<?php if ( $s['enable_md_extension'] ) : ?>
												<span class="wp-llm-badge wp-llm-badge-success"><?php esc_html_e( 'Enabled', 'gatemark' ); ?></span>
											<?php else : ?>
												<span class="wp-llm-badge wp-llm-badge-warning"><?php esc_html_e( 'Disabled', 'gatemark' ); ?></span>
											<?php endif; ?>
										</td>
									</tr>
									<tr>
										<td>
											<strong><?php esc_html_e( '4. Explicit AI Bot Rules in robots.txt', 'gatemark' ); ?></strong>
											<div class="description"><?php esc_html_e( 'Granular permissions separating live search assistants (ChatGPT-User, OAI-SearchBot) from training crawlers.', 'gatemark' ); ?></div>
										</td>
										<td style="text-align: right;">
											<?php if ( $s['manage_robots_txt'] ) : ?>
												<span class="wp-llm-badge wp-llm-badge-success"><?php esc_html_e( 'Managed', 'gatemark' ); ?></span>
											<?php else : ?>
												<span class="wp-llm-badge wp-llm-badge-warning"><?php esc_html_e( 'Unmanaged', 'gatemark' ); ?></span>
											<?php endif; ?>
										</td>
									</tr>
									<tr>
										<td>
											<strong><?php esc_html_e( '5. Curated /llms.txt & /llms-full.txt', 'gatemark' ); ?></strong>
											<div class="description"><?php esc_html_e( 'Serves a lightweight root Markdown map for developer tools and indexers without hurting standard HTML delivery.', 'gatemark' ); ?></div>
										</td>
										<td style="text-align: right;">
											<?php if ( $s['enable_llms_txt'] ) : ?>
												<span class="wp-llm-badge wp-llm-badge-success"><?php esc_html_e( 'Enabled', 'gatemark' ); ?></span>
											<?php else : ?>
												<span class="wp-llm-badge wp-llm-badge-warning"><?php esc_html_e( 'Disabled', 'gatemark' ); ?></span>
											<?php endif; ?>
										</td>
									</tr>
								</tbody>
							</table>
						</div>

						<div class="wp-llm-card">
							<details class="wp-llm-collapsible">
								<summary class="wp-llm-collapsible-summary">
									<span><?php esc_html_e( '8 Anti-Patterns Intentionally Avoided', 'gatemark' ); ?></span>
									<span class="wp-llm-badge wp-llm-badge-info"><?php esc_html_e( 'Why we skip them', 'gatemark' ); ?></span>
								</summary>
								<p style="margin-top: 12px;"><?php esc_html_e( 'This plugin intentionally avoids unstandardized patterns that generate zero bot hits or risk search penalties:', 'gatemark' ); ?></p>
								<ul class="wp-llm-myth-list" style="list-style: disc; margin-left: 20px; line-height: 1.6;">
									<li><strong>No <code>/ai.txt</code> files:</strong> <?php esc_html_e( 'Completely unstandardized and ignored by OpenAI, Anthropic, and Perplexity. Only /robots.txt and /llms.txt are crawled.', 'gatemark' ); ?></li>
									<li><strong>No invented <code>&lt;meta name="ai-content-url"&gt;</code> or <code>&lt;meta name="llms"&gt;</code> tags:</strong> <?php esc_html_e( 'Completely ignored by AI agents. Content negotiation via HTTP Accept headers and standard &lt;link rel="alternate"&gt; tags are the accepted standard.', 'gatemark' ); ?></li>
									<li><strong>No hidden <code>display:none</code> or <code>visibility:hidden</code> "AI Prompt" blocks:</strong> <?php esc_html_e( 'Generates zero specialized bot attention and risks severe search engine cloaking penalties.', 'gatemark' ); ?></li>
									<li><strong>No hidden HTML comments directed at AI:</strong> <?php esc_html_e( 'Prompt injections and instructions inside &lt;!-- comments --&gt; are stripped by LLM scrapers or flagged by safety filters, wasting token budgets.', 'gatemark' ); ?></li>
									<li><strong>No client-side JS toggle switchers (Human vs AI buttons):</strong> <?php esc_html_e( 'Invisible to AI crawlers that do not execute client-side JavaScript, wasting hydration bandwidth.', 'gatemark' ); ?></li>
									<li><strong>No User-Agent cloaking for Markdown:</strong> <?php esc_html_e( 'Serving Markdown to bots on the same URL while serving HTML to browsers without proper RFC 9110 Accept negotiation breaks CDN caching and risks SEO penalties.', 'gatemark' ); ?></li>
									<li><strong>No duplicate "For AI" shadow pages:</strong> <?php esc_html_e( 'Maintains a single canonical URL per article with alternate representations, preventing duplicate content SEO penalties.', 'gatemark' ); ?></li>
									<li><strong>No blanket AI blocking out of fear:</strong> <?php esc_html_e( 'Distinguishes between training crawlers (GPTBot, ClaudeBot) and real-time chat assistants (ChatGPT-User, PerplexityBot) so your site remains visible in AI search answers.', 'gatemark' ); ?></li>
								</ul>
							</details>
						</div>
					</div>
				</div>

				<!-- ============================================================ -->
				<!-- TAB 2: MARKDOWN & CONTENT NEGOTIATION                        -->
				<!-- ============================================================ -->
				<div id="wp-llm-panel-markdown" class="wp-llm-tab-panel <?php echo 'markdown' === $active_tab ? 'active' : ''; ?>">
					<div class="wp-llm-tab-explainer">
						<p><strong><?php esc_html_e( 'Token-Efficient Markdown for Coding Agents', 'gatemark' ); ?>:</strong> <?php esc_html_e( 'Coding assistants (Claude Code, Cursor, OpenCode) negotiate Accept: text/markdown or request .md URLs to strip away layout HTML, saving up to 80% of prompt tokens.', 'gatemark' ); ?></p>
					</div>

					<div class="wp-llm-card">
						<h2><?php esc_html_e( 'Content Negotiation & Markdown Delivery Triggers', 'gatemark' ); ?></h2>
						<div class="wp-llm-callout">
							<strong><?php esc_html_e( 'How it works:', 'gatemark' ); ?></strong> <?php esc_html_e( 'When an AI agent requests a page with an Accept header or .md suffix, WordPress bypasses theme rendering and returns clean, lightweight Markdown. Standard web browsers continue receiving normal HTML.', 'gatemark' ); ?>
						</div>
						<table class="form-table" role="presentation">
							<tr>
								<th scope="row"><?php esc_html_e( 'HTTP Content Negotiation (Accept: text/markdown)', 'gatemark' ); ?></th>
								<td>
									<label>
										<input type="checkbox" name="<?php echo esc_attr( $opt_key ); ?>[enable_accept_markdown]" value="1" <?php checked( $s['enable_accept_markdown'] ); ?> />
										<?php esc_html_e( 'Serve clean Markdown when a client sends Accept: text/markdown or Accept: text/x-markdown (Claude Code, Cursor, OpenCode)', 'gatemark' ); ?>
									</label>
								</td>
							</tr>
							<tr>
								<th scope="row"><?php esc_html_e( 'Direct .md URL Extension', 'gatemark' ); ?></th>
								<td>
									<label>
										<input type="checkbox" name="<?php echo esc_attr( $opt_key ); ?>[enable_md_extension]" value="1" <?php checked( $s['enable_md_extension'] ); ?> />
										<?php esc_html_e( 'Allow fetching any enabled post or page by appending .md or /index.md to its URL (e.g. /my-post.md)', 'gatemark' ); ?>
									</label>
								</td>
							</tr>
							<tr>
								<th scope="row"><?php esc_html_e( 'Query Parameter Trigger', 'gatemark' ); ?></th>
								<td>
									<label>
										<input type="checkbox" name="<?php echo esc_attr( $opt_key ); ?>[enable_query_param]" value="1" <?php checked( $s['enable_query_param'] ); ?> />
										<?php esc_html_e( 'Allow fetching Markdown via query parameter (e.g. ?format=markdown or ?format=md)', 'gatemark' ); ?>
									</label>
									<div style="margin-top: 8px;">
										<label>
											<?php esc_html_e( 'Query Parameter Name:', 'gatemark' ); ?>
											<input type="text" name="<?php echo esc_attr( $opt_key ); ?>[query_param_name]" value="<?php echo esc_attr( $s['query_param_name'] ); ?>" class="small-text" />
										</label>
									</div>
								</td>
							</tr>
							<tr>
								<th scope="row"><?php esc_html_e( 'Discovery & Caching Headers', 'gatemark' ); ?></th>
								<td>
									<fieldset>
										<label style="display: block; margin-bottom: 6px;">
											<input type="checkbox" name="<?php echo esc_attr( $opt_key ); ?>[send_vary_accept_header]" value="1" <?php checked( $s['send_vary_accept_header'] ); ?> />
											<?php esc_html_e( 'Emit Vary: Accept HTTP header so CDNs/reverse proxies cache HTML and Markdown separately', 'gatemark' ); ?>
										</label>
										<label style="display: block; margin-bottom: 6px;">
											<input type="checkbox" name="<?php echo esc_attr( $opt_key ); ?>[add_alternate_link_tag]" value="1" <?php checked( $s['add_alternate_link_tag'] ); ?> />
											<?php esc_html_e( 'Output <link rel="alternate" type="text/markdown" href="..." /> in HTML <head>', 'gatemark' ); ?>
										</label>
										<label style="display: block; margin-bottom: 6px;">
											<input type="checkbox" name="<?php echo esc_attr( $opt_key ); ?>[add_http_link_header]" value="1" <?php checked( $s['add_http_link_header'] ); ?> />
											<?php esc_html_e( 'Output Link: <...>; rel="alternate"; type="text/markdown" in HTTP response headers', 'gatemark' ); ?>
										</label>
									</fieldset>
									<div style="margin-top: 10px;">
										<label>
											<strong><?php esc_html_e( 'Edge CDN & Reverse Proxy Caching (Cache-Control max-age):', 'gatemark' ); ?></strong><br />
											<input type="number" name="<?php echo esc_attr( $opt_key ); ?>[llm_cache_control_max_age]" value="<?php echo esc_attr( (string) $s['llm_cache_control_max_age'] ); ?>" class="small-text" min="0" max="604800" step="60" />
											<?php esc_html_e( 'seconds (default: 3600 = 1 hr). Applies to cacheable index and discovery responses. Markdown and full corpus responses are private because content can vary by visitor.', 'gatemark' ); ?>
										</label>
									</div>
								</td>
							</tr>
							<tr>
								<th scope="row"><?php esc_html_e( 'Enabled Post Types for Markdown', 'gatemark' ); ?></th>
								<td>
									<fieldset>
										<?php foreach ( $public_post_types as $pt_slug => $pt_obj ) : ?>
											<label style="display: inline-block; margin-right: 16px;">
												<input type="checkbox" name="<?php echo esc_attr( $opt_key ); ?>[markdown_post_types][]" value="<?php echo esc_attr( $pt_slug ); ?>" <?php checked( in_array( $pt_slug, (array) $s['markdown_post_types'], true ) ); ?> />
												<?php echo esc_html( $pt_obj->labels->name ); ?> (<code><?php echo esc_html( $pt_slug ); ?></code>)
											</label>
										<?php endforeach; ?>
									</fieldset>
									<p style="margin-top: 8px;">
										<label>
											<input type="checkbox" name="<?php echo esc_attr( $opt_key ); ?>[enable_archive_markdown]" value="1" <?php checked( $s['enable_archive_markdown'] ); ?> />
											<?php esc_html_e( 'Also serve Markdown index on Homepage / Category / Tag archives when requested with Accept: text/markdown', 'gatemark' ); ?>
										</label>
									</p>
								</td>
							</tr>
						</table>
					</div>

					<div class="wp-llm-card">
						<h2><?php esc_html_e( 'YAML Frontmatter & Markdown Formatting Options', 'gatemark' ); ?></h2>
						<table class="form-table" role="presentation">
							<tr>
								<th scope="row"><?php esc_html_e( 'Include YAML Frontmatter', 'gatemark' ); ?></th>
								<td>
									<label>
										<input type="checkbox" name="<?php echo esc_attr( $opt_key ); ?>[include_frontmatter]" value="1" <?php checked( $s['include_frontmatter'] ); ?> />
										<?php esc_html_e( 'Prepend structured YAML frontmatter (---) to Markdown documents', 'gatemark' ); ?>
									</label>
								</td>
							</tr>
							<tr>
								<th scope="row"><?php esc_html_e( 'Frontmatter Fields', 'gatemark' ); ?></th>
								<td>
									<fieldset>
										<?php
										$fm_options = array(
											'title'            => __( 'Title', 'gatemark' ),
											'url'              => __( 'URL', 'gatemark' ),
											'canonical_url'    => __( 'Canonical URL', 'gatemark' ),
											'date'             => __( 'Published Date (ISO 8601)', 'gatemark' ),
											'modified'         => __( 'Modified Date (ISO 8601)', 'gatemark' ),
											'author'           => __( 'Author Name', 'gatemark' ),
											'license'          => __( 'Content License', 'gatemark' ),
											'excerpt'          => __( 'Description / LLM Summary', 'gatemark' ),
											'categories'       => __( 'Categories', 'gatemark' ),
											'tags'             => __( 'Tags', 'gatemark' ),
											'word_count'       => __( 'Word Count', 'gatemark' ),
											'estimated_tokens' => __( 'Estimated LLM Tokens', 'gatemark' ),
											'custom_fields'    => __( 'Custom Post Meta Keys', 'gatemark' ),
										);
										foreach ( $fm_options as $fm_key => $fm_label ) :
											?>
											<label style="display: inline-block; width: 220px; margin-bottom: 6px;">
												<input type="checkbox" name="<?php echo esc_attr( $opt_key ); ?>[frontmatter_fields][]" value="<?php echo esc_attr( $fm_key ); ?>" <?php checked( in_array( $fm_key, (array) $s['frontmatter_fields'], true ) ); ?> />
												<?php echo esc_html( $fm_label ); ?>
											</label>
										<?php endforeach; ?>
									</fieldset>
									<div style="margin-top: 8px; display: flex; gap: 20px; flex-wrap: wrap;">
										<label style="flex: 1; min-width: 250px;">
											<?php esc_html_e( 'Content License Declaration (when "Content License" is checked above):', 'gatemark' ); ?><br />
											<input type="text" name="<?php echo esc_attr( $opt_key ); ?>[content_license]" value="<?php echo esc_attr( $s['content_license'] ); ?>" class="regular-text" placeholder="e.g. CC BY 4.0, All Rights Reserved" />
										</label>
										<label style="flex: 1; min-width: 250px;">
											<?php esc_html_e( 'Custom Meta Keys (comma-separated, when "Custom Post Meta Keys" is checked):', 'gatemark' ); ?><br />
											<input type="text" name="<?php echo esc_attr( $opt_key ); ?>[frontmatter_custom_keys]" value="<?php echo esc_attr( $s['frontmatter_custom_keys'] ); ?>" class="regular-text" placeholder="e.g. github_repo, api_version, difficulty" />
										</label>
									</div>
								</td>
							</tr>
							<tr>
								<th scope="row"><?php esc_html_e( 'Markdown Syntax Preferences', 'gatemark' ); ?></th>
								<td>
									<div style="display: flex; gap: 24px; flex-wrap: wrap;">
										<label>
											<strong><?php esc_html_e( 'Heading Style:', 'gatemark' ); ?></strong><br />
											<select name="<?php echo esc_attr( $opt_key ); ?>[heading_style]">
												<option value="atx" <?php selected( $s['heading_style'], 'atx' ); ?>><?php esc_html_e( 'ATX (# H1, ## H2)', 'gatemark' ); ?></option>
												<option value="setext" <?php selected( $s['heading_style'], 'setext' ); ?>><?php esc_html_e( 'Setext (Underlined H1/H2)', 'gatemark' ); ?></option>
											</select>
										</label>
										<label>
											<strong><?php esc_html_e( 'Tokenizer Model Heuristic:', 'gatemark' ); ?></strong><br />
											<select name="<?php echo esc_attr( $opt_key ); ?>[tokenizer_model]">
												<option value="standard" <?php selected( $s['tokenizer_model'], 'standard' ); ?>><?php esc_html_e( 'Standard (OpenAI o200k / GPT-4o ~4 chars/token)', 'gatemark' ); ?></option>
												<option value="conservative" <?php selected( $s['tokenizer_model'], 'conservative' ); ?>><?php esc_html_e( 'Conservative (Claude & Llama ~3.3 chars/token)', 'gatemark' ); ?></option>
												<option value="multilingual" <?php selected( $s['tokenizer_model'], 'multilingual' ); ?>><?php esc_html_e( 'Multilingual (Cyrillic / CJK ~2.4 chars/token)', 'gatemark' ); ?></option>
											</select>
										</label>
										<label>
											<strong><?php esc_html_e( 'Code Block Fence:', 'gatemark' ); ?></strong><br />
											<select name="<?php echo esc_attr( $opt_key ); ?>[code_fence_style]">
												<option value="backticks" <?php selected( $s['code_fence_style'], 'backticks' ); ?>><?php esc_html_e( 'Backticks (```)', 'gatemark' ); ?></option>
												<option value="tildes" <?php selected( $s['code_fence_style'], 'tildes' ); ?>><?php esc_html_e( 'Tildes (~~~)', 'gatemark' ); ?></option>
											</select>
										</label>
										<label>
											<strong><?php esc_html_e( 'Bullet List Marker:', 'gatemark' ); ?></strong><br />
											<select name="<?php echo esc_attr( $opt_key ); ?>[bullet_list_marker]">
												<option value="-" <?php selected( $s['bullet_list_marker'], '-' ); ?>>- (Dash)</option>
												<option value="*" <?php selected( $s['bullet_list_marker'], '*' ); ?>>* (Asterisk)</option>
												<option value="+" <?php selected( $s['bullet_list_marker'], '+' ); ?>>+ (Plus)</option>
											</select>
										</label>
										<label>
											<strong><?php esc_html_e( 'Shortcode Handling:', 'gatemark' ); ?></strong><br />
											<select name="<?php echo esc_attr( $opt_key ); ?>[process_shortcodes]">
												<option value="execute" <?php selected( $s['process_shortcodes'], 'execute' ); ?>><?php esc_html_e( 'Execute shortcodes before converting', 'gatemark' ); ?></option>
												<option value="strip" <?php selected( $s['process_shortcodes'], 'strip' ); ?>><?php esc_html_e( 'Strip shortcodes completely', 'gatemark' ); ?></option>
												<option value="keep" <?php selected( $s['process_shortcodes'], 'keep' ); ?>><?php esc_html_e( 'Keep raw [shortcode] text', 'gatemark' ); ?></option>
											</select>
										</label>
									</div>
								</td>
							</tr>
							<tr>
								<th scope="row"><?php esc_html_e( 'Additional Content Elements', 'gatemark' ); ?></th>
								<td>
									<label style="display: block; margin-bottom: 6px;">
										<input type="checkbox" name="<?php echo esc_attr( $opt_key ); ?>[normalize_headings]" value="1" <?php checked( $s['normalize_headings'] ); ?> />
										<?php esc_html_e( 'Normalize content headings (demote internal <h1> to <h2> so post title remains the sole canonical H1)', 'gatemark' ); ?>
									</label>
									<label style="display: block; margin-bottom: 6px;">
										<input type="checkbox" name="<?php echo esc_attr( $opt_key ); ?>[include_featured_image]" value="1" <?php checked( $s['include_featured_image'] ); ?> />
										<?php esc_html_e( 'Include Featured Image Markdown (![alt](url)) below main title', 'gatemark' ); ?>
									</label>
									<label style="display: block;">
										<input type="checkbox" name="<?php echo esc_attr( $opt_key ); ?>[include_comments_in_md]" value="1" <?php checked( $s['include_comments_in_md'] ); ?> />
										<?php esc_html_e( 'Append approved comments summary section to Markdown output', 'gatemark' ); ?>
									</label>
								</td>
							</tr>
							<tr>
								<th scope="row"><?php esc_html_e( 'HTML Tags / Classes / IDs to Strip', 'gatemark' ); ?></th>
								<td>
									<textarea name="<?php echo esc_attr( $opt_key ); ?>[strip_selectors]" rows="3" class="large-text code"><?php echo esc_textarea( $s['strip_selectors'] ); ?></textarea>
									<p class="description"><?php esc_html_e( 'Comma-separated list of HTML tags (e.g. nav, aside, svg), CSS classes (.sharedaddy, .ad-banner), or IDs (#sidebar) to remove before converting HTML to Markdown.', 'gatemark' ); ?></p>
								</td>
							</tr>
							<tr>
								<th scope="row"><?php esc_html_e( 'Source Attribution Footer', 'gatemark' ); ?></th>
								<td>
									<label style="display: block; margin-bottom: 8px;">
										<input type="checkbox" name="<?php echo esc_attr( $opt_key ); ?>[append_source_footer]" value="1" <?php checked( $s['append_source_footer'] ); ?> />
										<?php esc_html_e( 'Append source citation footer to generated Markdown', 'gatemark' ); ?>
									</label>
									<textarea name="<?php echo esc_attr( $opt_key ); ?>[markdown_footer_template]" rows="2" class="large-text code"><?php echo esc_textarea( $s['markdown_footer_template'] ); ?></textarea>
									<p class="description"><?php esc_html_e( 'Supported placeholders: {title}, {url}, {site_name}, {date}', 'gatemark' ); ?></p>
								</td>
							</tr>
						</table>
					</div>
				</div>

				<!-- ============================================================ -->
				<!-- TAB 3: /llms.txt & /llms-full.txt                            -->
				<!-- ============================================================ -->
				<div id="wp-llm-panel-llms-txt" class="wp-llm-tab-panel <?php echo 'llms-txt' === $active_tab ? 'active' : ''; ?>">
					<div class="wp-llm-tab-explainer">
						<p><strong><?php esc_html_e( 'Structured AI Directory & Full-Text Corpus', 'gatemark' ); ?>:</strong> <?php esc_html_e( 'Publishes standard /llms.txt and /llms-full.txt endpoints per the llmstxt.org specification, providing an index and documentation corpus for AI agents.', 'gatemark' ); ?></p>
					</div>

					<div class="wp-llm-card">
						<h2><?php esc_html_e( '/llms.txt and /llms-full.txt Endpoints', 'gatemark' ); ?></h2>
						<div class="wp-llm-callout">
							<strong><?php esc_html_e( 'What is llms.txt?', 'gatemark' ); ?></strong> <?php esc_html_e( 'Like sitemap.xml for search engines, /llms.txt gives AI models a curated markdown directory of key articles with estimated token counts, while /llms-full.txt provides up to 100 documents per page with links to the next page.', 'gatemark' ); ?>
						</div>
						<table class="form-table" role="presentation">
							<tr>
								<th scope="row"><?php esc_html_e( 'Enable Root Endpoints', 'gatemark' ); ?></th>
								<td>
									<label style="display: block; margin-bottom: 6px;">
										<input type="checkbox" name="<?php echo esc_attr( $opt_key ); ?>[enable_llms_txt]" value="1" <?php checked( $s['enable_llms_txt'] ); ?> />
										<?php esc_html_e( 'Serve curated index at /llms.txt', 'gatemark' ); ?>
									</label>
									<label style="display: block;">
										<input type="checkbox" name="<?php echo esc_attr( $opt_key ); ?>[enable_llms_full_txt]" value="1" <?php checked( $s['enable_llms_full_txt'] ); ?> />
										<?php esc_html_e( 'Serve the paginated Markdown corpus at /llms-full.txt', 'gatemark' ); ?>
									</label>
								</td>
							</tr>
							<tr>
								<th scope="row"><?php esc_html_e( 'Corpus Sample Download', 'gatemark' ); ?></th>
								<td>
									<?php if ( ! empty( $s['enable_llms_full_txt'] ) ) : ?>
										<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=wp_llm_download_corpus_sample' ), 'wp_llm_download_corpus_sample_action' ) ); ?>" class="button button-secondary wp-llm-download-corpus-sample-btn">
											📥 <?php esc_html_e( 'Download Corpus Sample (Markdown)', 'gatemark' ); ?>
										</a>
										<p class="description" style="margin-top: 6px;">
											<?php esc_html_e( 'Exports a portable sample containing the first page of up to 100 eligible documents from your site corpus. For the full paginated corpus across all pages, visit /llms-full.txt or run "wp llm export-corpus" via WP-CLI.', 'gatemark' ); ?>
										</p>
									<?php else : ?>
										<p class="description" style="color: #646970;">
											<?php esc_html_e( 'The /llms-full.txt corpus endpoint is currently disabled. Enable "Serve the paginated Markdown corpus at /llms-full.txt" above to generate and download a corpus sample.', 'gatemark' ); ?>
										</p>
									<?php endif; ?>
								</td>
							</tr>
							<tr>
								<th scope="row"><?php esc_html_e( 'Custom H1 Title', 'gatemark' ); ?></th>
								<td>
									<input type="text" name="<?php echo esc_attr( $opt_key ); ?>[llms_txt_title]" value="<?php echo esc_attr( $s['llms_txt_title'] ); ?>" class="regular-text" placeholder="<?php echo esc_attr( get_bloginfo( 'name' ) ); ?>" />
									<p class="description"><?php esc_html_e( 'Defaults to your WordPress Site Title if left blank.', 'gatemark' ); ?></p>
								</td>
							</tr>
							<tr>
								<th scope="row"><?php esc_html_e( 'Blockquote Summary (> )', 'gatemark' ); ?></th>
								<td>
									<textarea name="<?php echo esc_attr( $opt_key ); ?>[llms_txt_summary]" rows="2" class="large-text" placeholder="<?php echo esc_attr( get_bloginfo( 'description' ) ); ?>"><?php echo esc_textarea( $s['llms_txt_summary'] ); ?></textarea>
									<p class="description"><?php esc_html_e( 'Concise summary of your site\'s purpose placed right below the H1 heading. Defaults to Site Tagline.', 'gatemark' ); ?></p>
								</td>
							</tr>
							<tr>
								<th scope="row"><?php esc_html_e( 'Introductory Guidance Markdown', 'gatemark' ); ?></th>
								<td>
									<textarea name="<?php echo esc_attr( $opt_key ); ?>[llms_txt_intro]" rows="3" class="large-text"><?php echo esc_textarea( $s['llms_txt_intro'] ); ?></textarea>
								</td>
							</tr>
							<tr>
								<th scope="row"><?php esc_html_e( 'Pinned Key Pages', 'gatemark' ); ?></th>
								<td>
									<div id="wp-llm-pinned-posts-wrap" style="max-width: 720px;">
										<ul id="wp-llm-pinned-posts-list" style="margin: 0 0 12px 0;">
											<?php
											$pinned_ids = (array) $this->settings->get( 'llms_txt_pinned_post_ids', array() );
											foreach ( $pinned_ids as $pid ) :
												$pid         = (int) $pid;
												$pinned_post = get_post( $pid );
												if ( ! $pinned_post ) {
													continue;
												}
												$eligibility = $this->llms_txt->get_pinned_post_eligibility( $pid );
												$title       = get_the_title( $pinned_post );
												if ( '' === trim( $title ) ) {
													/* translators: %d: post ID */
													$title = sprintf( __( 'Untitled (#%d)', 'gatemark' ), $pid );
												}
												?>
												<li class="wp-llm-pinned-item" style="display: flex; align-items: center; gap: 8px; margin-bottom: 8px; padding: 8px 12px; background: #fff; border: 1px solid #c3c4c7; border-radius: 4px;">
													<button type="button" class="button button-small wp-llm-pin-up-btn" title="<?php esc_attr_e( 'Move Up', 'gatemark' ); ?>">▲</button>
													<button type="button" class="button button-small wp-llm-pin-down-btn" title="<?php esc_attr_e( 'Move Down', 'gatemark' ); ?>">▼</button>
													<span style="flex: 1; font-weight: 500;">
														<?php echo esc_html( $title ); ?>
														<span style="color: #646970; font-size: 12px; font-weight: normal;">(<?php echo esc_html( $pinned_post->post_type ); ?>, #<?php echo (int) $pid; ?>)</span>
													</span>
													<?php if ( ! empty( $eligibility['eligible'] ) ) : ?>
														<span class="wp-llm-badge wp-llm-badge-eligible" style="background:#edf8ee;color:#1e7e34;padding:2px 8px;border-radius:3px;font-size:11px;font-weight:600;border:1px solid #c3e6cb;"><?php esc_html_e( 'Eligible', 'gatemark' ); ?></span>
													<?php else : ?>
														<span class="wp-llm-badge wp-llm-badge-ineligible" style="background:#fcf0f2;color:#d63638;padding:2px 8px;border-radius:3px;font-size:11px;font-weight:600;border:1px solid #f8c9cf;">
															<?php
															/* translators: %s: reason why post is ineligible */
															printf( esc_html__( 'Ineligible: %s', 'gatemark' ), esc_html( $eligibility['reason'] ) );
															?>
														</span>
													<?php endif; ?>
													<input type="hidden" name="<?php echo esc_attr( $opt_key ); ?>[llms_txt_pinned_post_ids][]" value="<?php echo esc_attr( (string) $pid ); ?>" />
													<button type="button" class="button button-small button-link-delete wp-llm-pin-remove-btn" title="<?php esc_attr_e( 'Remove Pin', 'gatemark' ); ?>">✕</button>
												</li>
											<?php endforeach; ?>
										</ul>

										<div style="display: flex; gap: 8px; align-items: center; flex-wrap: wrap;">
											<select id="wp-llm-pin-post-select" class="regular-text" style="max-width: 480px;">
												<option value=""><?php esc_html_e( '— Select a page or post to pin —', 'gatemark' ); ?></option>
												<?php
												$pin_candidate_types = array_values( array_intersect( (array) $s['llms_txt_post_types'], array_keys( $public_post_types ) ) );
												$candidate_posts     = ! empty( $pin_candidate_types )
													? get_posts(
														array(
															'post_type'      => $pin_candidate_types,
															'post_status'    => array( 'publish', 'draft' ),
															'posts_per_page' => 150,
															'orderby'        => 'title',
															'order'          => 'ASC',
														)
													)
													: array();
												foreach ( $candidate_posts as $cand ) :
													$cand_elig  = $this->llms_txt->get_pinned_post_eligibility( $cand->ID );
													$cand_title = get_the_title( $cand );
													if ( '' === trim( $cand_title ) ) {
														/* translators: %d: post ID */
														$cand_title = sprintf( __( 'Untitled (#%d)', 'gatemark' ), $cand->ID );
													}
													?>
													<option value="<?php echo esc_attr( (string) $cand->ID ); ?>" data-eligible="<?php echo $cand_elig['eligible'] ? '1' : '0'; ?>" data-reason="<?php echo esc_attr( $cand_elig['reason'] ); ?>">
														<?php echo esc_html( $cand_title ); ?> (<?php echo esc_html( $cand->post_type ); ?>, #<?php echo (int) $cand->ID; ?>)<?php echo ! $cand_elig['eligible'] ? ' — [' . esc_html( $cand_elig['reason'] ) . ']' : ''; ?>
													</option>
												<?php endforeach; ?>
											</select>
											<button type="button" id="wp-llm-add-pin-btn" class="button"><?php esc_html_e( 'Pin Item', 'gatemark' ); ?></button>
										</div>
										<p class="description"><?php esc_html_e( 'Pinned items appear first in a dedicated priority section ("Key Pages") in /llms.txt in this exact order, and are not duplicated in lower automatic sections.', 'gatemark' ); ?></p>
									</div>
								</td>
							</tr>
							<tr>
								<th scope="row"><?php esc_html_e( 'Pinned / Custom Resources Section', 'gatemark' ); ?></th>
								<td>
									<textarea name="<?php echo esc_attr( $opt_key ); ?>[llms_txt_custom_links]" rows="4" class="large-text code" placeholder="- [API Reference](https://example.com/api.md): REST API specification&#10;- [GitHub Repository](https://github.com/org/repo): Source code"><?php echo esc_textarea( $s['llms_txt_custom_links'] ); ?></textarea>
									<p class="description"><?php esc_html_e( 'Optional custom Markdown links rendered at the top of /llms.txt before automatic post listings.', 'gatemark' ); ?></p>
								</td>
							</tr>
							<tr>
								<th scope="row"><?php esc_html_e( 'Included Post Types', 'gatemark' ); ?></th>
								<td>
									<?php foreach ( $public_post_types as $pt_slug => $pt_obj ) : ?>
										<label style="display: inline-block; margin-right: 16px;">
											<input type="checkbox" name="<?php echo esc_attr( $opt_key ); ?>[llms_txt_post_types][]" value="<?php echo esc_attr( $pt_slug ); ?>" <?php checked( in_array( $pt_slug, (array) $s['llms_txt_post_types'], true ) ); ?> />
											<?php echo esc_html( $pt_obj->labels->name ); ?> (<code><?php echo esc_html( $pt_slug ); ?></code>)
										</label>
									<?php endforeach; ?>
								</td>
							</tr>
							<tr>
								<th scope="row"><?php esc_html_e( 'Organization & Ordering', 'gatemark' ); ?></th>
								<td>
									<div style="display: flex; gap: 20px; flex-wrap: wrap;">
										<label>
											<strong><?php esc_html_e( 'Group Sections By:', 'gatemark' ); ?></strong><br />
											<select name="<?php echo esc_attr( $opt_key ); ?>[llms_txt_group_by]">
												<option value="post_type" <?php selected( $s['llms_txt_group_by'], 'post_type' ); ?>><?php esc_html_e( 'Post Type (Posts, Pages, etc.)', 'gatemark' ); ?></option>
												<option value="category" <?php selected( $s['llms_txt_group_by'], 'category' ); ?>><?php esc_html_e( 'Category Taxonomy', 'gatemark' ); ?></option>
												<option value="flat" <?php selected( $s['llms_txt_group_by'], 'flat' ); ?>><?php esc_html_e( 'Single Flat List', 'gatemark' ); ?></option>
											</select>
										</label>
										<label>
											<strong><?php esc_html_e( 'Max Items Per Section:', 'gatemark' ); ?></strong><br />
											<input type="number" name="<?php echo esc_attr( $opt_key ); ?>[llms_txt_max_items_per_section]" value="<?php echo esc_attr( (string) $s['llms_txt_max_items_per_section'] ); ?>" min="1" max="500" class="small-text" />
										</label>
										<label>
											<strong><?php esc_html_e( 'Order By:', 'gatemark' ); ?></strong><br />
											<select name="<?php echo esc_attr( $opt_key ); ?>[llms_txt_orderby]">
												<option value="date" <?php selected( $s['llms_txt_orderby'], 'date' ); ?>><?php esc_html_e( 'Published Date', 'gatemark' ); ?></option>
												<option value="modified" <?php selected( $s['llms_txt_orderby'], 'modified' ); ?>><?php esc_html_e( 'Last Modified Date', 'gatemark' ); ?></option>
												<option value="title" <?php selected( $s['llms_txt_orderby'], 'title' ); ?>><?php esc_html_e( 'Alphabetical Title', 'gatemark' ); ?></option>
												<option value="menu_order" <?php selected( $s['llms_txt_orderby'], 'menu_order' ); ?>><?php esc_html_e( 'Menu Order', 'gatemark' ); ?></option>
												<option value="comment_count" <?php selected( $s['llms_txt_orderby'], 'comment_count' ); ?>><?php esc_html_e( 'Comment Count', 'gatemark' ); ?></option>
											</select>
										</label>
										<label>
											<strong><?php esc_html_e( 'Direction:', 'gatemark' ); ?></strong><br />
											<select name="<?php echo esc_attr( $opt_key ); ?>[llms_txt_order]">
												<option value="DESC" <?php selected( $s['llms_txt_order'], 'DESC' ); ?>><?php esc_html_e( 'Descending (Newest first)', 'gatemark' ); ?></option>
												<option value="ASC" <?php selected( $s['llms_txt_order'], 'ASC' ); ?>><?php esc_html_e( 'Ascending (Oldest / A-Z)', 'gatemark' ); ?></option>
											</select>
										</label>
									</div>
								</td>
							</tr>
							<tr>
								<th scope="row"><?php esc_html_e( 'Link & Metadata Formatting', 'gatemark' ); ?></th>
								<td>
									<label style="display: block; margin-bottom: 6px;">
										<input type="checkbox" name="<?php echo esc_attr( $opt_key ); ?>[llms_txt_use_md_links]" value="1" <?php checked( $s['llms_txt_use_md_links'] ); ?> />
										<?php esc_html_e( 'Point links in /llms.txt directly to .md URLs (e.g. /post-slug.md) when .md extension support is enabled', 'gatemark' ); ?>
									</label>
									<label style="display: block; margin-bottom: 6px;">
										<input type="checkbox" name="<?php echo esc_attr( $opt_key ); ?>[llms_txt_include_date]" value="1" <?php checked( $s['llms_txt_include_date'] ); ?> />
										<?php esc_html_e( 'Include publication date next to each entry', 'gatemark' ); ?>
									</label>
									<label style="display: block;">
										<input type="checkbox" name="<?php echo esc_attr( $opt_key ); ?>[llms_txt_include_token_est]" value="1" <?php checked( $s['llms_txt_include_token_est'] ); ?> />
										<?php esc_html_e( 'Include estimated token count (~N tokens) next to each entry', 'gatemark' ); ?>
									</label>
								</td>
							</tr>
							<tr>
								<th scope="row"><?php esc_html_e( 'Excluded Post/Page IDs', 'gatemark' ); ?></th>
								<td>
									<input type="text" name="<?php echo esc_attr( $opt_key ); ?>[llms_txt_excluded_ids]" value="<?php echo esc_attr( $s['llms_txt_excluded_ids'] ); ?>" class="regular-text" placeholder="e.g. 42, 108" />
									<p class="description"><?php esc_html_e( 'Comma-separated post or page IDs to omit from /llms.txt and /llms-full.txt.', 'gatemark' ); ?></p>
								</td>
							</tr>
							<tr>
								<th scope="row"><?php esc_html_e( 'Footer Text & Caching', 'gatemark' ); ?></th>
								<td>
									<textarea name="<?php echo esc_attr( $opt_key ); ?>[llms_txt_footer]" rows="2" class="large-text"><?php echo esc_textarea( $s['llms_txt_footer'] ); ?></textarea>
									<div style="margin-top: 10px; display: flex; align-items: center; gap: 16px;">
										<label>
											<?php esc_html_e( '/llms.txt index cache TTL (seconds, 0 to disable):', 'gatemark' ); ?>
											<input type="number" name="<?php echo esc_attr( $opt_key ); ?>[llms_txt_cache_ttl]" value="<?php echo esc_attr( (string) $s['llms_txt_cache_ttl'] ); ?>" min="0" class="small-text" />
										</label>
										<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=wp_llm_flush_cache' ), 'wp_llm_flush_cache_action' ) ); ?>" class="button">
											<?php esc_html_e( 'Purge /llms.txt Cache Now', 'gatemark' ); ?>
										</a>
									</div>
								</td>
							</tr>
							<tr>
								<th scope="row"><?php esc_html_e( 'Agent Skills JSON Discovery', 'gatemark' ); ?></th>
								<td>
									<textarea name="<?php echo esc_attr( $opt_key ); ?>[custom_agent_skills_json]" rows="3" class="large-text code" placeholder='[{"id": "api-docs", "name": "API Docs", "description": "Search docs", "url": "https://example.com/api.md", "method": "GET"}]'><?php echo esc_textarea( $s['custom_agent_skills_json'] ); ?></textarea>
									<p class="description"><?php esc_html_e( 'Optional JSON array of custom agent tools merged into /.well-known/agent-skills/index.json (Cloudflare Agent Skills RFC). Built-in site search and Markdown fetch skills are declared automatically.', 'gatemark' ); ?></p>
								</td>
							</tr>
						</table>
					</div>
				</div>

				<!-- ============================================================ -->
				<!-- TAB 4: HTML FOR CHAT ASSISTANTS                              -->
				<!-- ============================================================ -->
				<div id="wp-llm-panel-html" class="wp-llm-tab-panel <?php echo 'html' === $active_tab ? 'active' : ''; ?>">
					<div class="wp-llm-tab-explainer">
						<p><strong><?php esc_html_e( 'Clean Server-Rendered HTML for Chat Assistants', 'gatemark' ); ?>:</strong> <?php esc_html_e( 'ChatGPT and Perplexity fetch standard HTML 99%+ of the time. This module removes client script bloat and adds semantic Schema.org Article metadata so AI answers accurately cite your work.', 'gatemark' ); ?></p>
					</div>

					<div class="wp-llm-card">
						<h2><?php esc_html_e( 'HTML Structure & Semantics (For Chat Assistants: ChatGPT, Perplexity)', 'gatemark' ); ?></h2>
						<div class="wp-llm-callout">
							<strong><?php esc_html_e( 'Why HTML cleanup matters:', 'gatemark' ); ?></strong> <?php esc_html_e( 'Removing scripts, SVGs, and layout markup can reduce the amount of HTML a crawler must process. Results depend on your theme and content.', 'gatemark' ); ?>
						</div>
						<table class="form-table" role="presentation">
							<tr>
								<th scope="row"><?php esc_html_e( 'Optimize HTML for AI Bots', 'gatemark' ); ?></th>
								<td>
									<label style="display: block; margin-bottom: 6px;">
										<input type="checkbox" name="<?php echo esc_attr( $opt_key ); ?>[enable_html_cleanup_for_bots]" value="1" <?php checked( $s['enable_html_cleanup_for_bots'] ); ?> />
										<?php esc_html_e( 'Automatically sanitize HTML output when requested by recognized AI User-Agents (or when ?llm_clean_html=1 is passed)', 'gatemark' ); ?>
									</label>
									<label style="display: block;">
										<input type="checkbox" name="<?php echo esc_attr( $opt_key ); ?>[enable_html_cleanup_globally]" value="1" <?php checked( $s['enable_html_cleanup_globally'] ); ?> />
										<?php esc_html_e( 'Apply HTML cleanup globally to all visitors (Warning: strips inline <script> and <svg> for human browsers too!)', 'gatemark' ); ?>
									</label>
								</td>
							</tr>
							<tr>
								<th scope="row"><?php esc_html_e( 'Strip Script, Style & SVG Bloat for Bots', 'gatemark' ); ?></th>
								<td>
									<label>
										<input type="checkbox" name="<?php echo esc_attr( $opt_key ); ?>[strip_inline_scripts_for_bots]" value="1" <?php checked( $s['strip_inline_scripts_for_bots'] ); ?> />
										<?php esc_html_e( 'Remove executable <script>, <style>, <svg>, <noscript>, and HTML comments for AI bot requests (preserves application/ld+json)', 'gatemark' ); ?>
									</label>
								</td>
							</tr>
							<tr>
								<th scope="row"><?php esc_html_e( 'Semantic Content Landmarks', 'gatemark' ); ?></th>
								<td>
									<label>
										<input type="checkbox" name="<?php echo esc_attr( $opt_key ); ?>[inject_semantic_landmarks]" value="1" <?php checked( $s['inject_semantic_landmarks'] ); ?> />
										<?php esc_html_e( 'Wrap primary post content with itemprop="articleBody" and data-llm-content="primary" attributes', 'gatemark' ); ?>
									</label>
								</td>
							</tr>
							<tr>
								<th scope="row"><?php esc_html_e( 'Schema.org JSON-LD Structured Data', 'gatemark' ); ?></th>
								<td>
									<label>
										<input type="checkbox" name="<?php echo esc_attr( $opt_key ); ?>[inject_clean_json_ld]" value="1" <?php checked( $s['inject_clean_json_ld'] ); ?> />
										<?php esc_html_e( 'Inject clean Article / WebPage JSON-LD in <head> with headline, description, dates, wordCount, and Markdown encoding pointer', 'gatemark' ); ?>
									</label>
								</td>
							</tr>
						</table>
					</div>
				</div>

				<!-- ============================================================ -->
				<!-- TAB 5: robots.txt & AI BOT MATRIX                            -->
				<!-- ============================================================ -->
				<div id="wp-llm-panel-robots" class="wp-llm-tab-panel <?php echo 'robots' === $active_tab ? 'active' : ''; ?>">
					<div class="wp-llm-tab-explainer">
						<p><strong><?php esc_html_e( 'AI Crawler Governance & Copyright Control', 'gatemark' ); ?>:</strong> <?php esc_html_e( 'Separate live search citation bots (which send referral traffic) from background foundation model training crawlers (which scrape content for dataset training).', 'gatemark' ); ?></p>
					</div>

					<div class="wp-llm-card">
						<h2><?php esc_html_e( 'robots.txt & X-Robots-Tag AI Bot Governance', 'gatemark' ); ?></h2>
						<div class="wp-llm-callout">
							<strong><?php esc_html_e( 'Search vs Training:', 'gatemark' ); ?></strong> <?php esc_html_e( 'Allowing ChatGPT-User, OAI-SearchBot, and PerplexityBot ensures users get answers citing your URLs. Training crawlers (GPTBot, CCBot, Google-Extended) train models without attributing traffic—toggle each bot below according to your copyright policy.', 'gatemark' ); ?>
						</div>
						<table class="form-table" role="presentation">
							<tr>
								<th scope="row"><?php esc_html_e( 'Dynamic robots.txt Management', 'gatemark' ); ?></th>
								<td>
									<label style="display: block; margin-bottom: 6px;">
										<input type="checkbox" name="<?php echo esc_attr( $opt_key ); ?>[manage_robots_txt]" value="1" <?php checked( $s['manage_robots_txt'] ); ?> />
										<?php esc_html_e( 'Inject configured AI bot rules into WordPress virtual /robots.txt', 'gatemark' ); ?>
									</label>
									<label style="display: block; margin-bottom: 6px;">
										<input type="checkbox" name="<?php echo esc_attr( $opt_key ); ?>[enable_content_signals]" value="1" <?php checked( ! empty( $s['enable_content_signals'] ) ); ?> />
										<?php esc_html_e( 'Emit Content-Signal in /robots.txt (Cloudflare RFC / contentsignals.org)', 'gatemark' ); ?>
									</label>
									<label style="display: block; margin-bottom: 6px;">
										<input type="checkbox" name="<?php echo esc_attr( $opt_key ); ?>[send_content_signal_header]" value="1" <?php checked( ! empty( $s['send_content_signal_header'] ) ); ?> />
										<?php esc_html_e( 'Send Content-Signal HTTP response header on all requests (for edge CDN / Cloudflare enforcement)', 'gatemark' ); ?>
									</label>
									<div style="margin: 6px 0 10px 24px; display: flex; gap: 14px; flex-wrap: wrap; align-items: center;">
										<label>
											<code>search=</code>
											<select name="<?php echo esc_attr( $opt_key ); ?>[content_signal_search]">
												<option value="yes" <?php selected( isset( $s['content_signal_search'] ) ? $s['content_signal_search'] : 'yes', 'yes' ); ?>>yes</option>
												<option value="no" <?php selected( isset( $s['content_signal_search'] ) ? $s['content_signal_search'] : 'yes', 'no' ); ?>>no</option>
											</select>
										</label>
										<label>
											<code>ai-input=</code>
											<select name="<?php echo esc_attr( $opt_key ); ?>[content_signal_ai_input]">
												<option value="yes" <?php selected( isset( $s['content_signal_ai_input'] ) ? $s['content_signal_ai_input'] : 'yes', 'yes' ); ?>>yes</option>
												<option value="no" <?php selected( isset( $s['content_signal_ai_input'] ) ? $s['content_signal_ai_input'] : 'yes', 'no' ); ?>>no</option>
											</select>
										</label>
										<label>
											<code>ai-train=</code>
											<select name="<?php echo esc_attr( $opt_key ); ?>[content_signal_ai_train]">
												<option value="yes" <?php selected( isset( $s['content_signal_ai_train'] ) ? $s['content_signal_ai_train'] : 'yes', 'yes' ); ?>>yes</option>
												<option value="no" <?php selected( isset( $s['content_signal_ai_train'] ) ? $s['content_signal_ai_train'] : 'yes', 'no' ); ?>>no</option>
											</select>
										</label>
									</div>
									<label style="display: block; margin-bottom: 6px;">
										<input type="checkbox" name="<?php echo esc_attr( $opt_key ); ?>[append_llms_txt_to_robots]" value="1" <?php checked( $s['append_llms_txt_to_robots'] ); ?> />
										<?php esc_html_e( 'Append # llms-txt discovery reference comment to /robots.txt', 'gatemark' ); ?>
									</label>
									<label style="display: block;">
										<input type="checkbox" name="<?php echo esc_attr( $opt_key ); ?>[send_x_robots_tag]" value="1" <?php checked( $s['send_x_robots_tag'] ); ?> />
										<?php esc_html_e( 'Send X-Robots-Tag: noai HTTP headers on excluded posts and for disallowed AI crawlers', 'gatemark' ); ?>
									</label>
								</td>
							</tr>
							<tr>
								<th scope="row"><?php esc_html_e( 'AI Crawler Rate Limiting (Crawl-Delay)', 'gatemark' ); ?></th>
								<td>
									<label>
										<?php esc_html_e( 'Crawl-delay (seconds):', 'gatemark' ); ?>
										<input type="number" name="<?php echo esc_attr( $opt_key ); ?>[ai_crawl_delay]" value="<?php echo esc_attr( (string) $s['ai_crawl_delay'] ); ?>" min="0" max="60" class="small-text" />
									</label>
									<p class="description"><?php esc_html_e( 'Appends Crawl-delay: X under AI bot blocks in robots.txt to reduce server load from aggressive scrapers. Set to 0 to disable.', 'gatemark' ); ?></p>
								</td>
							</tr>
						</table>

						<div style="margin: 16px 0; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px;">
							<div style="display: flex; gap: 8px; flex-wrap: wrap; align-items: center;">
								<strong><?php esc_html_e( 'Quick Bulk Actions:', 'gatemark' ); ?></strong>
								<button type="button" class="button button-small wp-llm-bulk-bot-btn" data-category="assistant" data-action="allow">
									<?php esc_html_e( 'Allow All Search/Chat Assistants', 'gatemark' ); ?>
								</button>
								<button type="button" class="button button-small wp-llm-bulk-bot-btn" data-category="training" data-action="disallow">
									<?php esc_html_e( 'Block All Model Training Crawlers', 'gatemark' ); ?>
								</button>
								<button type="button" class="button button-small wp-llm-bulk-bot-btn" data-category="all" data-action="allow">
									<?php esc_html_e( 'Allow All', 'gatemark' ); ?>
								</button>
								<button type="button" class="button button-small wp-llm-bulk-bot-btn" data-category="all" data-action="disallow">
									<?php esc_html_e( 'Disallow All', 'gatemark' ); ?>
								</button>
							</div>
							<div style="display: flex; align-items: center; gap: 8px;">
								<input type="search" id="wp-llm-bot-filter-input" placeholder="<?php esc_attr_e( 'Filter bots by name or vendor...', 'gatemark' ); ?>" class="regular-text" style="width: 240px; font-size: 12px; height: 30px; margin: 0;" />
							</div>
						</div>

						<table id="wp-llm-robots-bot-table" class="wp-llm-bot-table">
							<thead>
								<tr>
									<th style="width: 24%;"><?php esc_html_e( 'User-Agent', 'gatemark' ); ?></th>
									<th style="width: 15%;"><?php esc_html_e( 'Category', 'gatemark' ); ?></th>
									<th style="width: 39%;"><?php esc_html_e( 'Role & Traffic Impact', 'gatemark' ); ?></th>
									<th style="width: 22%;"><?php esc_html_e( 'Access Policy', 'gatemark' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php
								foreach ( $known_bots as $bot_ua => $meta ) :
									$current_rule = isset( $s['bot_rules'][ $bot_ua ] ) ? $s['bot_rules'][ $bot_ua ] : $meta['default'];
									$custom_path  = isset( $s['bot_custom_paths'][ $bot_ua ] ) ? $s['bot_custom_paths'][ $bot_ua ] : "Allow: /\nDisallow: /wp-admin/";
									?>
									<tr>
										<td>
											<code><?php echo esc_html( $bot_ua ); ?></code>
											<div style="font-size: 12px; color: #50575e;"><?php echo esc_html( $meta['vendor'] ); ?></div>
										</td>
										<td>
											<?php if ( 'assistant' === $meta['category'] ) : ?>
												<span class="wp-llm-badge wp-llm-badge-success"><?php esc_html_e( 'Chat / Search', 'gatemark' ); ?></span>
											<?php else : ?>
												<span class="wp-llm-badge wp-llm-badge-info"><?php esc_html_e( 'Model Training', 'gatemark' ); ?></span>
											<?php endif; ?>
										</td>
										<td><?php echo esc_html( $meta['description'] ); ?></td>
										<td>
											<select
												name="<?php echo esc_attr( $opt_key ); ?>[bot_rules][<?php echo esc_attr( $bot_ua ); ?>]"
												class="wp-llm-bot-rule-select"
												data-bot="<?php echo esc_attr( $bot_ua ); ?>"
												data-category="<?php echo esc_attr( $meta['category'] ); ?>"
											>
												<option value="allow" <?php selected( $current_rule, 'allow' ); ?>><?php esc_html_e( 'Allow (Allow: /)', 'gatemark' ); ?></option>
												<option value="disallow" <?php selected( $current_rule, 'disallow' ); ?>><?php esc_html_e( 'Disallow (Disallow: /)', 'gatemark' ); ?></option>
												<option value="custom" <?php selected( $current_rule, 'custom' ); ?>><?php esc_html_e( 'Custom Path Rules', 'gatemark' ); ?></option>
												<option value="ignore" <?php selected( $current_rule, 'ignore' ); ?>><?php esc_html_e( 'Omit from robots.txt', 'gatemark' ); ?></option>
											</select>
											<div id="wp-llm-custom-path-<?php echo esc_attr( $bot_ua ); ?>" style="margin-top: 6px; display: <?php echo 'custom' === $current_rule ? 'block' : 'none'; ?>;">
												<textarea
													name="<?php echo esc_attr( $opt_key ); ?>[bot_custom_paths][<?php echo esc_attr( $bot_ua ); ?>]"
													rows="2"
													class="large-text code"
													style="font-size: 11.5px;"
												><?php echo esc_textarea( $custom_path ); ?></textarea>
											</div>
										</td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>

						<div style="margin-top: 18px;">
							<label for="wp_llm_custom_robots_rules" style="font-weight: 600; display: block; margin-bottom: 6px;">
								<?php esc_html_e( 'Additional Custom robots.txt Directives:', 'gatemark' ); ?>
							</label>
							<textarea id="wp_llm_custom_robots_rules" name="<?php echo esc_attr( $opt_key ); ?>[custom_robots_rules]" rows="3" class="large-text code" placeholder="User-agent: MyCustomBot&#10;Allow: /docs/"><?php echo esc_textarea( $s['custom_robots_rules'] ); ?></textarea>
						</div>
					</div>
				</div>

				<!-- ============================================================ -->
				<!-- TAB 6: LIVE INSPECTOR & BOT ANALYTICS                        -->
				<!-- ============================================================ -->
				<div id="wp-llm-panel-inspector" class="wp-llm-tab-panel <?php echo 'inspector' === $active_tab ? 'active' : ''; ?>">
					<div class="wp-llm-tab-explainer">
						<p><strong><?php esc_html_e( 'Live Telemetry & AI Request Simulator', 'gatemark' ); ?>:</strong> <?php esc_html_e( 'Monitor real-time AI crawler traffic and test how your site responds to simulated AI agents directly from your browser.', 'gatemark' ); ?></p>
					</div>

					<div class="wp-llm-card">
						<h2><?php esc_html_e( 'Telemetry & REST API Configuration', 'gatemark' ); ?></h2>
						<table class="form-table" role="presentation">
							<tr>
								<th scope="row"><?php esc_html_e( 'AI Bot & Agent Request Logging', 'gatemark' ); ?></th>
								<td>
									<label style="display: block; margin-bottom: 8px;">
										<input type="checkbox" name="<?php echo esc_attr( $opt_key ); ?>[enable_bot_logging]" value="1" <?php checked( $s['enable_bot_logging'] ); ?> />
										<?php esc_html_e( 'Record incoming requests from AI bots, Accept: text/markdown clients, and /llms.txt fetches', 'gatemark' ); ?>
									</label>
									<label>
										<?php esc_html_e( 'Log Retention Period (days):', 'gatemark' ); ?>
										<input type="number" name="<?php echo esc_attr( $opt_key ); ?>[log_retention_days]" value="<?php echo esc_attr( (string) $s['log_retention_days'] ); ?>" min="1" max="365" class="small-text" />
									</label>
									<div style="margin-top: 8px;">
										<label for="wp-llm-trusted-proxy-header">
											<?php esc_html_e( 'Visitor IP source:', 'gatemark' ); ?>
										</label>
										<select id="wp-llm-trusted-proxy-header" name="<?php echo esc_attr( $opt_key ); ?>[trusted_proxy_header]">
											<option value="" <?php selected( $s['trusted_proxy_header'], '' ); ?>><?php esc_html_e( 'Direct connection (REMOTE_ADDR)', 'gatemark' ); ?></option>
											<option value="cf-connecting-ip" <?php selected( $s['trusted_proxy_header'], 'cf-connecting-ip' ); ?>>CF-Connecting-IP (Cloudflare)</option>
											<option value="x-forwarded-for" <?php selected( $s['trusted_proxy_header'], 'x-forwarded-for' ); ?>>X-Forwarded-For</option>
											<option value="x-real-ip" <?php selected( $s['trusted_proxy_header'], 'x-real-ip' ); ?>>X-Real-IP</option>
										</select>
										<p class="description"><?php esc_html_e( 'Only change this if your site sits behind a proxy or CDN that sets the header. A forged header would otherwise skew the hashed IP stats.', 'gatemark' ); ?></p>
									</div>
								</td>
							</tr>
							<tr>
								<th scope="row"><?php esc_html_e( 'REST API Endpoints', 'gatemark' ); ?></th>
								<td>
									<label>
										<input type="checkbox" name="<?php echo esc_attr( $opt_key ); ?>[enable_rest_api]" value="1" <?php checked( $s['enable_rest_api'] ); ?> />
										<?php esc_html_e( 'Enable /wp-json/wp-llm/v1/status, /wp-json/wp-llm/v1/markdown/<id>, and /wp-json/wp-llm/v1/llms-txt', 'gatemark' ); ?>
									</label>
								</td>
							</tr>
						</table>
					</div>

					<div class="wp-llm-card">
						<h2><?php esc_html_e( 'Interactive AI Agent Request Simulator', 'gatemark' ); ?></h2>
						<p><?php esc_html_e( 'Simulate how different AI user-agents read your site and inspect the returned HTTP headers and response body in real time.', 'gatemark' ); ?></p>
						<div style="display: flex; gap: 12px; flex-wrap: wrap; margin-bottom: 12px; align-items: center;">
							<label for="wp-llm-sim-url" style="font-weight: 600;">
								<?php esc_html_e( 'Target URL:', 'gatemark' ); ?>
							</label>
							<input type="url" id="wp-llm-sim-url" class="regular-text" value="<?php echo esc_url( $sample_url ); ?>" placeholder="<?php esc_attr_e( 'https://example.com/sample-article/', 'gatemark' ); ?>" style="width: 360px;" />
							<label for="wp-llm-sim-agent" style="font-weight: 600;">
								<?php esc_html_e( 'Simulate Persona:', 'gatemark' ); ?>
							</label>
							<select id="wp-llm-sim-agent">
								<option value="claude_code"><?php esc_html_e( 'Claude Code (Accept: text/markdown)', 'gatemark' ); ?></option>
								<option value="chatgpt_user"><?php esc_html_e( 'ChatGPT-User (Search Assistant HTML)', 'gatemark' ); ?></option>
								<option value="perplexity_bot"><?php esc_html_e( 'PerplexityBot (Search Indexer HTML)', 'gatemark' ); ?></option>
								<option value="deepseek_bot"><?php esc_html_e( 'DeepSeekBot (AI Crawler)', 'gatemark' ); ?></option>
								<option value="tavily_bot"><?php esc_html_e( 'TavilyBot (Agent Search)', 'gatemark' ); ?></option>
								<option value="gptbot"><?php esc_html_e( 'GPTBot (Model Training Crawler)', 'gatemark' ); ?></option>
								<option value="browser"><?php esc_html_e( 'Standard Web Browser (HTML)', 'gatemark' ); ?></option>
							</select>
							<button type="button" id="wp-llm-run-sim-btn" class="button button-primary">
								<?php esc_html_e( 'Simulate Request', 'gatemark' ); ?>
							</button>
						</div>
						<?php if ( empty( $sample_url ) ) : ?>
							<p class="description wp-llm-sim-empty-note" style="margin: -4px 0 12px; color: var(--wp-llm-slate-500);">
								<?php esc_html_e( 'No eligible published post found in enabled post types. Enter a URL manually, or publish a public post that is not password-protected or excluded from LLMs.', 'gatemark' ); ?>
							</p>
						<?php endif; ?>
						<div id="wp-llm-sim-output" class="wp-llm-simulator-output" role="status" aria-live="polite"></div>
					</div>

					<div class="wp-llm-card">
						<div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px;">
							<h2 style="border: none; margin: 0; padding: 0;">
								<?php /* translators: 1: scoped matching requests count, 2: all-time retained requests count */ printf( esc_html__( 'AI Bot & Agent Observed Traffic (%1$d Matching Requests / %2$d Retained)', 'gatemark' ), (int) $stats['scoped_total'], (int) $stats['total'] ); ?>
							</h2>
							<div style="display: flex; flex-direction: column; align-items: flex-end; gap: 4px;">
								<div style="display: flex; gap: 8px;">
									<?php
									$range_labels = array(
										'all'   => __( 'All time', 'gatemark' ),
										'today' => __( 'Today', 'gatemark' ),
										'7d'    => __( 'Last 7 days', 'gatemark' ),
										'30d'   => __( 'Last 30 days', 'gatemark' ),
									);
									$range_name = isset( $range_labels[ $telemetry_range ] ) ? $range_labels[ $telemetry_range ] : __( 'All time', 'gatemark' );
									$type_name  = '' !== $telemetry_type ? ' (' . $telemetry_type . ')' : '';
									$export_url = wp_nonce_url(
										add_query_arg(
											array(
												'action'          => 'wp_llm_export_logs',
												'telemetry_range' => $telemetry_range,
												'telemetry_type'  => $telemetry_type,
											),
											admin_url( 'admin-post.php' )
										),
										'wp_llm_export_logs_action'
									);
									?>
									<a href="<?php echo esc_url( $export_url ); ?>" class="button button-secondary button-small wp-llm-export-btn">
										📥 <?php esc_html_e( 'Export Observed Traffic (CSV)', 'gatemark' ); ?>
									</a>
									<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=wp_llm_clear_logs' ), 'wp_llm_clear_logs_action' ) ); ?>" class="button button-small">
										<?php esc_html_e( 'Clear Telemetry Logs', 'gatemark' ); ?>
									</a>
								</div>
								<span class="description wp-llm-export-range-note" style="font-size: 11px; color: #646970;">
									<?php
									/* translators: 1: selected date range label, 2: optional request type suffix */
									printf( esc_html__( 'Export slice: %1$s%2$s', 'gatemark' ), esc_html( $range_name ), esc_html( $type_name ) );
									?>
								</span>
							</div>
						</div>

						<?php if ( empty( $s['enable_bot_logging'] ) ) : ?>
							<div class="notice notice-warning inline wp-llm-logging-disabled-notice" style="margin: 14px 0 8px;">
								<p>
									<strong><?php esc_html_e( 'Telemetry logging is currently disabled.', 'gatemark' ); ?></strong>
									<?php esc_html_e( 'New requests are not being recorded. You can enable opt-in logging in the Telemetry Configuration table above.', 'gatemark' ); ?>
								</p>
							</div>
						<?php endif; ?>

						<div class="wp-llm-telemetry-filter-bar" style="display: flex; gap: 10px; align-items: center; flex-wrap: wrap; margin: 14px 0 16px; padding: 10px 14px; background: #f6f7f7; border: 1px solid #c3c4c7; border-radius: 4px;">
							<label for="wp-llm-telemetry-range" style="font-weight: 600;">
								<?php esc_html_e( 'Date Range:', 'gatemark' ); ?>
							</label>
							<select id="wp-llm-telemetry-range" name="telemetry_range">
								<option value="all" <?php selected( $telemetry_range, 'all' ); ?>><?php esc_html_e( 'All time (Retained data)', 'gatemark' ); ?></option>
								<option value="today" <?php selected( $telemetry_range, 'today' ); ?>><?php esc_html_e( 'Today', 'gatemark' ); ?></option>
								<option value="7d" <?php selected( $telemetry_range, '7d' ); ?>><?php esc_html_e( 'Last 7 days', 'gatemark' ); ?></option>
								<option value="30d" <?php selected( $telemetry_range, '30d' ); ?>><?php esc_html_e( 'Last 30 days', 'gatemark' ); ?></option>
							</select>

							<label for="wp-llm-telemetry-type" style="font-weight: 600; margin-left: 6px;">
								<?php esc_html_e( 'Request Type:', 'gatemark' ); ?>
							</label>
							<select id="wp-llm-telemetry-type" name="telemetry_type">
								<option value="" <?php selected( $telemetry_type, '' ); ?>><?php esc_html_e( 'All Request Types', 'gatemark' ); ?></option>
								<?php foreach ( $available_request_types as $req_type ) : ?>
									<option value="<?php echo esc_attr( $req_type ); ?>" <?php selected( $telemetry_type, $req_type ); ?>>
										<?php echo esc_html( $req_type ); ?>
									</option>
								<?php endforeach; ?>
							</select>

							<button type="button" id="wp-llm-filter-traffic-btn" class="button button-primary">
								<?php esc_html_e( 'Filter Observed Traffic', 'gatemark' ); ?>
							</button>

							<?php if ( 'all' !== $telemetry_range || '' !== $telemetry_type ) : ?>
								<a href="<?php echo esc_url( admin_url( 'admin.php?page=gatemark&tab=inspector' ) ); ?>" class="button button-secondary">
									<?php esc_html_e( 'Clear Filters', 'gatemark' ); ?>
								</a>
							<?php endif; ?>
						</div>

						<div style="display: flex; gap: 16px; margin-top: 12px; margin-bottom: 6px; flex-wrap: wrap;">
							<div class="wp-llm-metric-pill <?php echo 'today' === $telemetry_range ? 'wp-llm-metric-pill-active' : ''; ?>" style="<?php echo 'today' === $telemetry_range ? 'border-color: #2271b1; background: #f0f6fc;' : ''; ?>">
								<span style="font-size: 11px; text-transform: uppercase; color: #646970;"><?php esc_html_e( 'Today', 'gatemark' ); ?></span>
								<strong style="font-size: 15px; color: #1d2327; margin-left: 6px;"><?php echo (int) $stats['total_today']; ?></strong>
							</div>
							<div class="wp-llm-metric-pill <?php echo '7d' === $telemetry_range ? 'wp-llm-metric-pill-active' : ''; ?>" style="<?php echo '7d' === $telemetry_range ? 'border-color: #2271b1; background: #f0f6fc;' : ''; ?>">
								<span style="font-size: 11px; text-transform: uppercase; color: #646970;"><?php esc_html_e( 'Last 7 Days', 'gatemark' ); ?></span>
								<strong style="font-size: 15px; color: #1d2327; margin-left: 6px;"><?php echo (int) $stats['total_7d']; ?></strong>
							</div>
							<div class="wp-llm-metric-pill <?php echo '30d' === $telemetry_range ? 'wp-llm-metric-pill-active' : ''; ?>" style="<?php echo '30d' === $telemetry_range ? 'border-color: #2271b1; background: #f0f6fc;' : ''; ?>">
								<span style="font-size: 11px; text-transform: uppercase; color: #646970;"><?php esc_html_e( 'Last 30 Days', 'gatemark' ); ?></span>
								<strong style="font-size: 15px; color: #1d2327; margin-left: 6px;"><?php echo (int) $stats['total_30d']; ?></strong>
							</div>
							<div class="wp-llm-metric-pill <?php echo 'all' === $telemetry_range ? 'wp-llm-metric-pill-active' : ''; ?>" style="<?php echo 'all' === $telemetry_range ? 'border-color: #2271b1; background: #f0f6fc;' : ''; ?>">
								<span style="font-size: 11px; text-transform: uppercase; color: #646970;"><?php esc_html_e( 'All Time', 'gatemark' ); ?></span>
								<strong style="font-size: 15px; color: #1d2327; margin-left: 6px;"><?php echo (int) $stats['total']; ?></strong>
							</div>
						</div>

						<?php if ( 0 === (int) $stats['scoped_total'] ) : ?>
							<div class="wp-llm-empty-state wp-llm-zero-traffic-state" style="padding: 28px 16px; text-align: center; background: #fff; border: 1px dashed #c3c4c7; border-radius: 4px; margin-top: 14px;">
								<p style="margin: 0; font-size: 14px; font-weight: 600; color: #1d2327;">
									<?php esc_html_e( 'Zero matching observed requests.', 'gatemark' ); ?>
								</p>
								<p class="description" style="margin-top: 6px;">
									<?php esc_html_e( 'No observed traffic was found matching the selected date range and request type filters.', 'gatemark' ); ?>
								</p>
							</div>
						<?php else : ?>
							<div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 16px; margin-top: 14px;">
								<div>
									<h3><?php esc_html_e( 'Requests by Delivery Mechanism', 'gatemark' ); ?></h3>
									<?php if ( ! empty( $stats['by_type'] ) ) : ?>
										<table class="wp-llm-bot-table">
											<thead>
												<tr>
													<th><?php esc_html_e( 'Delivery Format / Trigger', 'gatemark' ); ?></th>
													<th><?php esc_html_e( 'Hits', 'gatemark' ); ?></th>
												</tr>
											</thead>
											<tbody>
												<?php foreach ( $stats['by_type'] as $row ) : ?>
													<tr>
														<td><code><?php echo esc_html( $row['request_type'] ); ?></code></td>
														<td><strong><?php echo esc_html( $row['count'] ); ?></strong></td>
													</tr>
												<?php endforeach; ?>
											</tbody>
										</table>
									<?php else : ?>
										<p class="description"><?php esc_html_e( 'No LLM requests recorded yet. Run one of the curl commands below to test!', 'gatemark' ); ?></p>
									<?php endif; ?>
								</div>

								<div>
									<h3><?php esc_html_e( 'Requests by AI Bot / Agent', 'gatemark' ); ?></h3>
									<?php if ( ! empty( $stats['by_bot'] ) ) : ?>
										<table class="wp-llm-bot-table">
											<thead>
												<tr>
													<th><?php esc_html_e( 'Bot / Client', 'gatemark' ); ?></th>
													<th><?php esc_html_e( 'Category', 'gatemark' ); ?></th>
													<th><?php esc_html_e( 'Hits', 'gatemark' ); ?></th>
												</tr>
											</thead>
											<tbody>
												<?php foreach ( $stats['by_bot'] as $row ) : ?>
													<tr>
														<td><code><?php echo esc_html( $row['bot_name'] ); ?></code></td>
														<td><?php echo esc_html( $row['bot_category'] ); ?></td>
														<td><strong><?php echo esc_html( $row['count'] ); ?></strong></td>
													</tr>
												<?php endforeach; ?>
											</tbody>
										</table>
									<?php else : ?>
										<p class="description"><?php esc_html_e( 'No bot visits recorded yet.', 'gatemark' ); ?></p>
									<?php endif; ?>
								</div>

								<div>
									<h3><?php esc_html_e( 'Inbound AI Referrals (Citation Traffic)', 'gatemark' ); ?></h3>
									<?php if ( ! empty( $stats['by_referral'] ) ) : ?>
										<table class="wp-llm-bot-table">
											<thead>
												<tr>
													<th><?php esc_html_e( 'Referring AI Platform', 'gatemark' ); ?></th>
													<th><?php esc_html_e( 'Human Visits', 'gatemark' ); ?></th>
												</tr>
											</thead>
											<tbody>
												<?php foreach ( $stats['by_referral'] as $row ) : ?>
													<tr>
														<td><code><?php echo esc_html( $row['referrer_host'] ); ?></code></td>
														<td><strong><?php echo esc_html( $row['count'] ); ?></strong></td>
													</tr>
												<?php endforeach; ?>
											</tbody>
										</table>
									<?php else : ?>
										<p class="description"><?php esc_html_e( 'No inbound AI referral clicks recorded yet. When users click citations on ChatGPT, Claude, or Perplexity, their visits appear here.', 'gatemark' ); ?></p>
									<?php endif; ?>
								</div>
							</div>

							<?php if ( ! empty( $stats['recent_logs'] ) ) : ?>
								<h3 style="margin-top: 20px;"><?php esc_html_e( 'Recent AI Agent Requests', 'gatemark' ); ?></h3>
								<table class="wp-llm-bot-table">
									<thead>
										<tr>
											<th><?php esc_html_e( 'Time', 'gatemark' ); ?></th>
											<th><?php esc_html_e( 'Bot / Source', 'gatemark' ); ?></th>
											<th><?php esc_html_e( 'Delivery / Event', 'gatemark' ); ?></th>
											<th><?php esc_html_e( 'URI', 'gatemark' ); ?></th>
											<th><?php esc_html_e( 'Referrer / Accept Header', 'gatemark' ); ?></th>
										</tr>
									</thead>
									<tbody>
										<?php foreach ( array_slice( $stats['recent_logs'], 0, 12 ) as $log ) : ?>
											<tr>
												<td><?php echo esc_html( $log['visited_at'] ); ?></td>
												<td><code><?php echo esc_html( $log['bot_name'] ); ?></code></td>
												<td><span class="wp-llm-badge wp-llm-badge-info"><?php echo esc_html( $log['request_type'] ); ?></span></td>
												<td><code><?php echo esc_html( $log['request_uri'] ); ?></code></td>
												<td><code><?php echo esc_html( ! empty( $log['referrer_host'] ) ? $log['referrer_host'] : ( $log['accept_header'] ? $log['accept_header'] : '*/*' ) ); ?></code></td>
											</tr>
										<?php endforeach; ?>
									</tbody>
								</table>
							<?php endif; ?>
						<?php endif; ?>
					</div>

					<div class="wp-llm-grid-2">
						<div class="wp-llm-card">
							<h2><?php esc_html_e( 'Live /llms.txt Preview', 'gatemark' ); ?></h2>
							<div class="wp-llm-code-preview"><?php echo esc_html( $this->llms_txt->get_llms_txt_content() ); ?></div>
						</div>

						<div class="wp-llm-card">
							<h2><?php esc_html_e( 'Quick CLI & cURL Verification Commands', 'gatemark' ); ?></h2>
							<p><?php esc_html_e( 'Test how different AI agents see your website from your terminal:', 'gatemark' ); ?></p>
							<div class="wp-llm-code-preview"># 1. Coding Agent Content Negotiation (Accept: text/markdown)
curl -i -H "Accept: text/markdown" -A "Claude-Code/1.0" "<?php echo esc_url( $sample_url ? $sample_url : home_url( '/sample-page/' ) ); ?>"

# 2. Direct .md URL Extension
curl -i "<?php echo esc_url( $sample_post ? WP_LLM_Markdown_Converter::get_markdown_url( $sample_post ) : home_url( '/sample-page.md' ) ); ?>"

# 3. Chat Assistant Clean HTML (ChatGPT-User)
curl -i -A "Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible; ChatGPT-User/1.0; +https://openai.com/bot" "<?php echo esc_url( $sample_url ? $sample_url : home_url( '/sample-page/' ) ); ?>"

# 4. Curated /llms.txt & /llms-full.txt
curl -s "<?php echo esc_url( home_url( '/llms.txt' ) ); ?>"
curl -s "<?php echo esc_url( home_url( '/llms-full.txt' ) ); ?>"

# 5. robots.txt AI Bot Rules
curl -s "<?php echo esc_url( home_url( '/robots.txt' ) ); ?>"</div>
						</div>
					</div>
				</div>

				<div id="wp-llm-action-bar" class="wp-llm-action-bar"<?php echo 'coverage' === $active_tab ? ' style="display: none;"' : ''; ?>>
					<div class="wp-llm-action-bar-primary">
						<button type="submit" class="button button-primary button-hero">
							<?php esc_html_e( 'Save All LLM Optimization Settings', 'gatemark' ); ?>
						</button>
						<span id="wp-llm-dirty-indicator" class="wp-llm-badge wp-llm-badge-warning" style="display: none;">
							<?php esc_html_e( 'Unsaved changes', 'gatemark' ); ?>
						</span>
					</div>
					<div class="status-hint">
						<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=wp_llm_flush_cache' ), 'wp_llm_flush_cache_action' ) ); ?>" class="button button-small">
							<?php esc_html_e( 'Flush LLM Cache', 'gatemark' ); ?>
						</a>
					</div>
				</div>
			</form>

			<!-- ============================================================ -->
			<!-- TAB 7: EDITORIAL CONTENT COVERAGE REPORT                     -->
			<!-- ============================================================ -->
			<div id="wp-llm-panel-coverage" class="wp-llm-tab-panel <?php echo 'coverage' === $active_tab ? 'active' : ''; ?>">
				<?php $this->render_coverage_panel( $s, $settings_page_url ); ?>
			</div>

			<!-- Import / Export / Reset Card (Outside Main Settings Form) -->
			<div class="wp-llm-card" style="margin-top: 24px;">
				<h2><?php esc_html_e( 'Portability: Export, Import, or Reset Configuration', 'gatemark' ); ?></h2>
				<div style="display: flex; gap: 24px; flex-wrap: wrap; align-items: flex-start;">
					<div>
						<p><?php esc_html_e( 'Download your current configuration as JSON or reset all options to factory defaults.', 'gatemark' ); ?></p>
						<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=wp_llm_export_settings' ), 'wp_llm_export_settings_action' ) ); ?>" class="button">
							<?php esc_html_e( 'Export Settings JSON', 'gatemark' ); ?>
						</a>
						<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=wp_llm_reset_defaults' ), 'wp_llm_reset_defaults_action' ) ); ?>" class="button" onclick="return confirm('Reset all LLM Full Control settings to defaults?');">
							<?php esc_html_e( 'Reset to Defaults', 'gatemark' ); ?>
						</a>
					</div>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php?action=wp_llm_import_settings' ) ); ?>" style="flex: 1; min-width: 300px;">
						<?php wp_nonce_field( 'wp_llm_import_settings_action' ); ?>
						<textarea name="wp_llm_import_json" rows="2" class="large-text code" placeholder="<?php esc_attr_e( 'Paste exported JSON configuration here to import...', 'gatemark' ); ?>"></textarea>
						<button type="submit" class="button" style="margin-top: 6px;"><?php esc_html_e( 'Import Settings JSON', 'gatemark' ); ?></button>
					</form>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the editorial content coverage audit panel.
	 *
	 * @param array  $s                 Current plugin settings.
	 * @param string $settings_page_url Base settings page URL.
	 */
	private function render_coverage_panel( $s, $settings_page_url ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$search_query  = isset( $_GET['coverage_search'] ) ? sanitize_text_field( wp_unslash( $_GET['coverage_search'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$selected_type = isset( $_GET['coverage_type'] ) ? sanitize_key( wp_unslash( $_GET['coverage_type'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$current_page  = isset( $_GET['coverage_paged'] ) ? max( 1, intval( $_GET['coverage_paged'] ) ) : 1;

		$public_types = get_post_types( array( 'public' => true ), 'objects' );
		unset( $public_types['attachment'] );

		$query_types = ! empty( $selected_type ) && isset( $public_types[ $selected_type ] )
			? array( $selected_type )
			: array_keys( $public_types );

		$per_page = 15;
		$args     = array(
			'post_type'      => $query_types,
			'post_status'    => array( 'publish', 'draft', 'pending', 'future', 'private' ),
			'posts_per_page' => $per_page,
			'paged'          => $current_page,
			'orderby'        => 'date',
			'order'          => 'DESC',
		);

		if ( '' !== trim( $search_query ) ) {
			$args['s'] = $search_query;
		}

		$report_query = new WP_Query( $args );
		$posts        = $report_query->posts;
		$total_posts  = $report_query->found_posts;
		$total_pages  = $report_query->max_num_pages;
		?>
		<div class="wp-llm-tab-explainer">
			<p><strong><?php esc_html_e( 'Editorial Content Coverage Audit', 'gatemark' ); ?>:</strong> <?php esc_html_e( 'Inspect why articles appear in or are excluded from Markdown delivery, the curated /llms.txt index, or the paginated /llms-full.txt corpus without opening edit screens or inspecting HTTP headers.', 'gatemark' ); ?></p>
		</div>

		<div class="wp-llm-card">
			<div class="wp-llm-coverage-header">
				<div>
					<h2 style="border: none; margin: 0 0 6px; padding: 0;"><?php esc_html_e( 'Content Surface Coverage Report', 'gatemark' ); ?></h2>
					<p style="margin: 0; color: var(--wp-llm-slate-600); font-size: 13px;">
						<?php esc_html_e( 'This report audits the plugin’s local delivery eligibility across published surfaces. It describes local response behavior when queried, not external search engine or AI indexation.', 'gatemark' ); ?>
					</p>
				</div>
			</div>

			<!-- Filter Bar -->
			<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="wp-llm-coverage-filter-bar">
				<input type="hidden" name="page" value="gatemark" />
				<input type="hidden" name="tab" value="coverage" />

				<div style="display: flex; gap: 10px; flex-wrap: wrap; align-items: center; margin: 16px 0;">
					<label for="wp-llm-coverage-search" class="screen-reader-text"><?php esc_html_e( 'Filter by title or keyword', 'gatemark' ); ?></label>
					<input type="search" id="wp-llm-coverage-search" name="coverage_search" value="<?php echo esc_attr( $search_query ); ?>" placeholder="<?php esc_attr_e( 'Search by title or keyword...', 'gatemark' ); ?>" class="regular-text" style="width: 260px;" />

					<label for="wp-llm-coverage-type" class="screen-reader-text"><?php esc_html_e( 'Filter by post type', 'gatemark' ); ?></label>
					<select id="wp-llm-coverage-type" name="coverage_type">
						<option value=""><?php esc_html_e( 'All Public Post Types', 'gatemark' ); ?></option>
						<?php foreach ( $public_types as $pt_name => $pt_obj ) : ?>
							<option value="<?php echo esc_attr( $pt_name ); ?>" <?php selected( $selected_type, $pt_name ); ?>>
								<?php echo esc_html( $pt_obj->labels->name ); ?> (<?php echo esc_html( $pt_name ); ?>)
							</option>
						<?php endforeach; ?>
					</select>

					<button type="submit" class="button button-secondary"><?php esc_html_e( 'Filter Items', 'gatemark' ); ?></button>

					<?php if ( '' !== $search_query || '' !== $selected_type ) : ?>
						<a href="<?php echo esc_url( add_query_arg( 'tab', 'coverage', $settings_page_url ) ); ?>" class="button-link" style="margin-left: 6px;">
							<?php esc_html_e( 'Reset Filters', 'gatemark' ); ?>
						</a>
					<?php endif; ?>

					<span class="wp-llm-coverage-count" style="margin-left: auto; font-size: 13px; color: var(--wp-llm-slate-500);">
						<?php /* translators: %d: total matching items */ printf( esc_html__( '%d item(s) found', 'gatemark' ), (int) $total_posts ); ?>
					</span>
				</div>
			</form>

			<div class="wp-llm-bot-table-container">
				<table class="wp-llm-bot-table wp-llm-coverage-table">
					<thead>
						<tr>
							<th style="width: 32%;"><?php esc_html_e( 'Post / Article', 'gatemark' ); ?></th>
							<th style="width: 22%;"><?php esc_html_e( 'Markdown Delivery', 'gatemark' ); ?></th>
							<th style="width: 23%;"><?php esc_html_e( 'Curated Index (/llms.txt)', 'gatemark' ); ?></th>
							<th style="width: 23%;"><?php esc_html_e( 'Full Corpus (/llms-full.txt)', 'gatemark' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php if ( empty( $posts ) ) : ?>
							<tr>
								<td colspan="4" style="text-align: center; padding: 32px; color: var(--wp-llm-slate-500); font-style: italic;">
									<?php esc_html_e( 'No posts or articles found matching your criteria.', 'gatemark' ); ?>
								</td>
							</tr>
						<?php else : ?>
							<?php
							foreach ( $posts as $post ) :
								$audit    = WP_LLM_Content_Coverage::audit_post( $post, $s );
								$can_edit = current_user_can( 'edit_post', $post->ID );
								/* translators: %d: post ID */
								$display_title = $audit['title'] ? $audit['title'] : sprintf( __( '(Untitled #%d)', 'gatemark' ), $post->ID );
								?>
								<tr>
									<td>
										<div class="wp-llm-coverage-title-row">
											<?php if ( $can_edit && $audit['edit_url'] ) : ?>
												<a href="<?php echo esc_url( $audit['edit_url'] ); ?>" class="wp-llm-coverage-title" title="<?php esc_attr_e( 'Open in WordPress Editor', 'gatemark' ); ?>" style="font-weight: 600; font-size: 13.5px; color: var(--wp-llm-primary);">
													<?php echo esc_html( $display_title ); ?>
												</a>
											<?php else : ?>
												<strong class="wp-llm-coverage-title" style="font-size: 13.5px;">
													<?php echo esc_html( $display_title ); ?>
												</strong>
											<?php endif; ?>
										</div>
										<div class="wp-llm-coverage-meta" style="margin-top: 4px; display: flex; gap: 8px; align-items: center; font-size: 11.5px; color: var(--wp-llm-slate-500);">
											<span class="wp-llm-badge wp-llm-badge-outline"><?php echo esc_html( $post->post_type ); ?></span>
											<span><?php echo esc_html( ucfirst( $post->post_status ) ); ?></span>
											<span>&bull;</span>
											<span><?php echo esc_html( get_the_date( 'Y-m-d', $post ) ); ?></span>
											<?php if ( $can_edit && $audit['edit_url'] ) : ?>
												<span>&bull;</span>
												<a href="<?php echo esc_url( $audit['edit_url'] ); ?>" class="wp-llm-edit-link"><?php esc_html_e( 'Edit', 'gatemark' ); ?> ↗</a>
											<?php endif; ?>
										</div>
									</td>
									<td>
										<?php if ( $audit['markdown']['eligible'] ) : ?>
											<span class="wp-llm-badge wp-llm-badge-success"><?php esc_html_e( 'Eligible', 'gatemark' ); ?></span>
										<?php else : ?>
											<span class="wp-llm-badge wp-llm-badge-warning"><?php esc_html_e( 'Ineligible', 'gatemark' ); ?></span>
										<?php endif; ?>
										<div class="description" style="font-size: 11.5px; margin-top: 4px; color: var(--wp-llm-slate-600);">
											<?php echo esc_html( $audit['markdown']['reason'] ); ?>
										</div>
									</td>
									<td>
										<?php if ( 'listed' === $audit['llms_txt']['status'] ) : ?>
											<span class="wp-llm-badge wp-llm-badge-success"><?php esc_html_e( 'Listed', 'gatemark' ); ?></span>
										<?php elseif ( 'capped' === $audit['llms_txt']['status'] ) : ?>
											<span class="wp-llm-badge wp-llm-badge-info"><?php esc_html_e( 'Capped', 'gatemark' ); ?></span>
										<?php else : ?>
											<span class="wp-llm-badge wp-llm-badge-warning"><?php esc_html_e( 'Ineligible', 'gatemark' ); ?></span>
										<?php endif; ?>
										<div class="description" style="font-size: 11.5px; margin-top: 4px; color: var(--wp-llm-slate-600);">
											<?php echo esc_html( $audit['llms_txt']['reason'] ); ?>
										</div>
									</td>
									<td>
										<?php if ( $audit['corpus']['eligible'] ) : ?>
											<span class="wp-llm-badge wp-llm-badge-success"><?php esc_html_e( 'Eligible', 'gatemark' ); ?></span>
										<?php else : ?>
											<span class="wp-llm-badge wp-llm-badge-warning"><?php esc_html_e( 'Ineligible', 'gatemark' ); ?></span>
										<?php endif; ?>
										<div class="description" style="font-size: 11.5px; margin-top: 4px; color: var(--wp-llm-slate-600);">
											<?php echo esc_html( $audit['corpus']['reason'] ); ?>
										</div>
									</td>
								</tr>
							<?php endforeach; ?>
						<?php endif; ?>
					</tbody>
				</table>
			</div>

			<?php
			if ( $total_pages > 1 ) {
				$pagination_base = add_query_arg(
					array(
						'page'            => 'gatemark',
						'tab'             => 'coverage',
						'coverage_search' => $search_query ? urlencode( $search_query ) : false,
						'coverage_type'   => $selected_type ? urlencode( $selected_type ) : false,
						'coverage_paged'  => '%#%',
					),
					admin_url( 'admin.php' )
				);

				$page_links = paginate_links(
					array(
						'base'      => $pagination_base,
						'format'    => '',
						'prev_text' => '&laquo; ' . __( 'Previous', 'gatemark' ),
						'next_text' => __( 'Next', 'gatemark' ) . ' &raquo;',
						'total'     => $total_pages,
						'current'   => $current_page,
					)
				);
				if ( $page_links ) {
					echo '<div class="tablenav" style="margin-top: 14px;"><div class="tablenav-pages">' . wp_kses_post( $page_links ) . '</div></div>';
				}
			}
			?>
		</div>
		<?php
	}

	/**
	 * Render admin feedback notices.
	 */
	private function render_notices() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['settings-updated'] ) && 'true' === $_GET['settings-updated'] ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'LLM Full Control settings saved and caches refreshed.', 'gatemark' ) . '</p></div>';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$notice = isset( $_GET['llm_notice'] ) ? sanitize_key( wp_unslash( $_GET['llm_notice'] ) ) : '';
		if ( 'cache_flushed' === $notice ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Purged the /llms.txt index cache and any legacy corpus cache.', 'gatemark' ) . '</p></div>';
		} elseif ( 'logs_cleared' === $notice ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Cleared all AI bot telemetry logs.', 'gatemark' ) . '</p></div>';
		} elseif ( 'imported' === $notice ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Configuration imported successfully.', 'gatemark' ) . '</p></div>';
		} elseif ( 'import_error' === $notice ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__( 'Invalid JSON provided for import.', 'gatemark' ) . '</p></div>';
		} elseif ( 'reset' === $notice ) {
			echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html__( 'Settings reset to factory defaults.', 'gatemark' ) . '</p></div>';
		}
	}
}
