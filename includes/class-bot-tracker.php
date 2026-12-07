<?php
/**
 * AI Bot & Agent Request Telemetry Tracker.
 *
 * Logs visits from AI chat assistants (`ChatGPT-User`, `PerplexityBot`), training crawlers
 * (`GPTBot`, `ClaudeBot`), coding agents (`Accept: text/markdown`, `.md` URLs), and `/llms.txt` fetches.
 *
 * @package WP_LLM_Full_Control
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WP_LLM_Bot_Tracker {

	/**
	 * Settings instance.
	 *
	 * @var WP_LLM_Settings
	 */
	private $settings;

	/**
	 * Flag to prevent duplicate logging within the same PHP request lifecycle.
	 *
	 * @var bool
	 */
	private $logged_this_request = false;

	/**
	 * Constructor.
	 *
	 * @param WP_LLM_Settings $settings Settings instance.
	 */
	public function __construct( WP_LLM_Settings $settings ) {
		$this->settings = $settings;

		if ( (int) get_option( 'wp_llm_db_version', 1 ) < 2 ) {
			self::create_table();
			update_option( 'wp_llm_db_version', 2 );
		}

		add_action( 'template_redirect', array( $this, 'maybe_log_standard_bot_visit' ), 20 );
		add_action( 'wp_llm_daily_cleanup', array( $this, 'prune_old_logs' ) );
		add_action( 'admin_init', array( $this, 'add_privacy_policy_content' ) );
	}

	/**
	 * Resolve the client IP, honouring the configured trusted proxy header.
	 *
	 * @return string Valid IP address or empty string.
	 */
	public function get_client_ip() {
		$remote = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$choice = (string) $this->settings->get( 'trusted_proxy_header', '' );
		$map    = array(
			'cf-connecting-ip' => 'HTTP_CF_CONNECTING_IP',
			'x-forwarded-for'  => 'HTTP_X_FORWARDED_FOR',
			'x-real-ip'        => 'HTTP_X_REAL_IP',
		);
		if ( isset( $map[ $choice ] ) && ! empty( $_SERVER[ $map[ $choice ] ] ) ) {
			$raw = sanitize_text_field( wp_unslash( $_SERVER[ $map[ $choice ] ] ) );
			// X-Forwarded-For is a list; the left-most entry is the original client.
			$first = trim( explode( ',', $raw )[0] );
			if ( false !== filter_var( $first, FILTER_VALIDATE_IP ) ) {
				return $first;
			}
		}
		return $remote;
	}

	/** Suggest site privacy policy text for the optional local telemetry feature. */
	public function add_privacy_policy_content() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$content = '<p>' . esc_html__( 'If enabled, Gatemark records selected requests locally, including request paths, user agents, referrer hosts, timestamps, and a salted truncated IP hash. Query strings and full referrer URLs are not included in new records. Administrators can export or clear logs. The default retention is 30 days, subject to WordPress scheduled cleanup. Existing logs from older versions may retain additional data until removed.', 'gatemark' ) . '</p>';
		wp_add_privacy_policy_content( 'Gatemark', $content );
	}

	/**
	 * Get custom database table name.
	 *
	 * @return string
	 */
	public static function get_table_name() {
		global $wpdb;
		return $wpdb->prefix . 'llm_bot_logs';
	}

	/**
	 * Create or upgrade the custom telemetry table on plugin activation.
	 */
	public static function create_table() {
		global $wpdb;

		$table_name      = self::get_table_name();
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table_name} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			visited_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			bot_name varchar(100) NOT NULL DEFAULT '',
			bot_category varchar(50) NOT NULL DEFAULT '',
			request_type varchar(50) NOT NULL DEFAULT 'html',
			request_uri varchar(500) NOT NULL DEFAULT '',
			post_id bigint(20) unsigned NOT NULL DEFAULT 0,
			accept_header varchar(255) NOT NULL DEFAULT '',
			user_agent varchar(500) NOT NULL DEFAULT '',
			referrer varchar(500) NOT NULL DEFAULT '',
			referrer_host varchar(100) NOT NULL DEFAULT '',
			ip_hash varchar(64) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			KEY visited_at (visited_at),
			KEY bot_name (bot_name),
			KEY bot_name_category (bot_name, bot_category),
			KEY request_type (request_type),
			KEY post_id (post_id),
			KEY referrer_host (referrer_host)
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Detect if an HTTP referer is from a known AI platform.
	 *
	 * @param string $referer Raw referer URL.
	 * @return array|null Array with 'platform' and 'host', or null.
	 */
	public static function classify_ai_referer( $referer ) {
		if ( empty( $referer ) ) {
			return null;
		}

		$parsed = wp_parse_url( $referer );
		if ( empty( $parsed['host'] ) ) {
			return null;
		}

		$host = strtolower( $parsed['host'] );
		$ai_platforms = array(
			'chatgpt.com'           => 'ChatGPT Referral',
			'chat.openai.com'       => 'ChatGPT Referral',
			'claude.ai'             => 'Claude Referral',
			'perplexity.ai'         => 'Perplexity Referral',
			'copilot.microsoft.com' => 'Copilot Referral',
			'gemini.google.com'     => 'Gemini Referral',
			'notebooklm.google.com' => 'NotebookLM Referral',
			'grok.com'              => 'Grok Referral',
			'x.ai'                  => 'Grok Referral',
			'deepseek.com'          => 'DeepSeek Referral',
			'chat.deepseek.com'     => 'DeepSeek Referral',
			'meta.ai'               => 'Meta AI Referral',
			'poe.com'               => 'Poe Referral',
			'you.com'               => 'You.com Referral',
		);

		foreach ( $ai_platforms as $domain => $name ) {
			if ( $host === $domain || substr( $host, -strlen( '.' . $domain ) ) === '.' . $domain ) {
				return array(
					'platform' => $name,
					'host'     => $host,
				);
			}
		}

		return null;
	}

	/**
	 * Catch standard HTML requests from recognized AI bots or inbound referrals from AI platforms
	 * that weren't already logged by the Markdown or llms.txt handlers.
	 */
	public function maybe_log_standard_bot_visit() {
		if ( $this->logged_this_request || ! $this->settings->get( 'enable_bot_logging', true ) ) {
			return;
		}

		$ua      = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		$referer = isset( $_SERVER['HTTP_REFERER'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : '';
		$bot     = WP_LLM_Robots_Manager::identify_bot_from_ua( $ua );
		$ai_ref  = self::classify_ai_referer( $referer );

		if ( $bot ) {
			$post_id = is_singular() ? (int) get_queried_object_id() : 0;
			$this->log_request( 'html', $post_id );
		} elseif ( $ai_ref ) {
			$post_id = is_singular() ? (int) get_queried_object_id() : 0;
			$this->log_request( 'ai_referral', $post_id );
		}
	}

	/**
	 * Record an LLM/bot request in the database.
	 *
	 * @param string $request_type Type of delivery ('html', 'html_optimized', 'markdown_accept_header', 'markdown_md_extension', 'markdown_query_param', 'llms_txt', 'llms_full_txt', 'rest_api', 'ai_referral').
	 * @param int    $post_id      Post ID if singular, or 0.
	 */
	public function log_request( $request_type, $post_id = 0 ) {
		if ( $this->logged_this_request || ! $this->settings->get( 'enable_bot_logging', true ) ) {
			return;
		}

		global $wpdb;
		$this->logged_this_request = true;

		$ua          = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		$accept      = isset( $_SERVER['HTTP_ACCEPT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_ACCEPT'] ) ) : '';
		$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';
		$remote_addr = $this->get_client_ip();
		$referer     = isset( $_SERVER['HTTP_REFERER'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : '';
		$ip_hash     = $remote_addr ? substr( hash( 'sha256', $remote_addr . wp_salt() ), 0, 16 ) : '';

		// Data minimization: strip arbitrary query parameters to avoid logging tokens or credentials
		$clean_uri = wp_parse_url( $request_uri, PHP_URL_PATH );
		if ( empty( $clean_uri ) ) {
			$clean_uri = '/';
		}

		$request_uri = $clean_uri;

		$parsed_ref = wp_parse_url( $referer );
		$ref_host   = ! empty( $parsed_ref['host'] ) ? strtolower( $parsed_ref['host'] ) : '';

		$matched_bot  = WP_LLM_Robots_Manager::identify_bot_from_ua( $ua );
		$known_bots   = WP_LLM_Settings::get_known_bots();
		$ai_ref       = self::classify_ai_referer( $referer );

		if ( 'ai_referral' === $request_type && $ai_ref ) {
			$bot_name     = $ai_ref['platform'];
			$bot_category = 'ai_referral';
		} elseif ( $matched_bot && isset( $known_bots[ $matched_bot ] ) ) {
			$bot_name     = $matched_bot;
			$bot_category = $known_bots[ $matched_bot ]['category'];
		} elseif ( 0 === strpos( $request_type, 'markdown_' ) ) {
			$bot_name     = $matched_bot ? $matched_bot : 'Coding Agent (Markdown)';
			$bot_category = 'coding';
		} elseif ( 0 === strpos( $request_type, 'llms_' ) ) {
			$bot_name     = $matched_bot ? $matched_bot : 'LLMS Indexer';
			$bot_category = 'indexer';
		} else {
			$bot_name     = $matched_bot ? $matched_bot : 'Generic / Coding Agent';
			$bot_category = 'coding';
		}

		$table = self::get_table_name();

		// Ensure table exists before inserting
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->insert(
			$table,
			array(
				'visited_at'    => current_time( 'mysql' ),
				'bot_name'      => substr( $bot_name, 0, 100 ),
				'bot_category'  => substr( $bot_category, 0, 50 ),
				'request_type'  => substr( $request_type, 0, 50 ),
				'request_uri'   => substr( $request_uri, 0, 500 ),
				'post_id'       => absint( $post_id ),
				'accept_header' => substr( $accept, 0, 255 ),
				'user_agent'    => substr( $ua, 0, 500 ),
				'referrer'      => substr( $ref_host, 0, 100 ),
				'referrer_host' => substr( $ref_host, 0, 100 ),
				'ip_hash'       => $ip_hash,
			),
			array( '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s' )
		);
	}

	/**
	 * Get telemetry cutoffs in the site's configured timezone.
	 *
	 * Log rows are stored with current_time( 'mysql' ), which uses site time.
	 * Keeping the boundaries in that same timezone avoids database-session drift.
	 *
	 * @return array<string, string>
	 */
	private function get_site_time_boundaries() {
		$now = new DateTimeImmutable( 'now', wp_timezone() );

		return array(
			'today'   => $now->setTime( 0, 0, 0 )->format( 'Y-m-d H:i:s' ),
			'7_days'  => $now->modify( '-7 days' )->format( 'Y-m-d H:i:s' ),
			'30_days' => $now->modify( '-30 days' )->format( 'Y-m-d H:i:s' ),
		);
	}

	/**
	 * Prune log entries older than `log_retention_days`.
	 */
	public function prune_old_logs() {
		global $wpdb;
		$days  = max( 1, (int) $this->settings->get( 'log_retention_days', 30 ) );
		$table = esc_sql( self::get_table_name() );
		$cutoff = ( new DateTimeImmutable( 'now', wp_timezone() ) )->modify( '-' . $days . ' days' )->format( 'Y-m-d H:i:s' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "DELETE FROM `{$table}` WHERE visited_at < %s", $cutoff ) );
	}

	/**
	 * Clear all telemetry logs.
	 */
	public function clear_all_logs() {
		global $wpdb;
		$table = esc_sql( self::get_table_name() );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "TRUNCATE TABLE `{$table}`" );
	}

	/**
	 * Get distinct request types present in the logs.
	 *
	 * @return string[]
	 */
	public function get_distinct_request_types() {
		global $wpdb;
		$table = esc_sql( self::get_table_name() );

		// Verify table exists
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$results = $wpdb->get_col( "SELECT DISTINCT request_type FROM `{$table}` WHERE request_type != '' ORDER BY request_type ASC" );
		return is_array( $results ) ? $results : array();
	}

	/**
	 * Get aggregated statistics for the Admin Analytics dashboard and WP-CLI.
	 *
	 * @param array $filters Optional filters: 'date_range' ('all'|'today'|'7d'|'30d'), 'request_type' (string).
	 * @return array
	 */
	public function get_stats_summary( array $filters = array() ) {
		global $wpdb;
		$table = esc_sql( self::get_table_name() );

		$date_range   = isset( $filters['date_range'] ) ? sanitize_key( $filters['date_range'] ) : 'all';
		$request_type = isset( $filters['request_type'] ) ? sanitize_text_field( $filters['request_type'] ) : '';

		// Verify table exists
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) {
			return array(
				'total'        => 0,
				'total_today'  => 0,
				'total_7d'     => 0,
				'total_30d'    => 0,
				'scoped_total' => 0,
				'date_range'   => $date_range,
				'request_type' => $request_type,
				'by_type'      => array(),
				'by_bot'       => array(),
				'by_referral'  => array(),
				'recent_logs'  => array(),
			);
		}

		$boundaries = $this->get_site_time_boundaries();

		// Calculate period totals (scoped to request_type if specified) using single-pass prepare calls.
		if ( '' !== $request_type ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$total_all = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$table}` WHERE request_type = %s", $request_type ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$total_today = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$table}` WHERE visited_at >= %s AND request_type = %s", $boundaries['today'], $request_type ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$total_7d = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$table}` WHERE visited_at >= %s AND request_type = %s", $boundaries['7_days'], $request_type ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$total_30d = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$table}` WHERE visited_at >= %s AND request_type = %s", $boundaries['30_days'], $request_type ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$total_all = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$total_today = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$table}` WHERE visited_at >= %s", $boundaries['today'] ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$total_7d = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$table}` WHERE visited_at >= %s", $boundaries['7_days'] ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$total_30d = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$table}` WHERE visited_at >= %s", $boundaries['30_days'] ) );
		}

		// Determine the date boundary for the scoped breakdown & recent logs.
		$filter_cutoff = '1970-01-01 00:00:00';
		if ( 'today' === $date_range ) {
			$filter_cutoff = $boundaries['today'];
		} elseif ( '7d' === $date_range ) {
			$filter_cutoff = $boundaries['7_days'];
		} elseif ( '30d' === $date_range ) {
			$filter_cutoff = $boundaries['30_days'];
		}

		// Scoped total and breakdowns using direct single-pass prepare calls.
		if ( '' !== $request_type ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$scoped_total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$table}` WHERE visited_at >= %s AND request_type = %s", $filter_cutoff, $request_type ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$by_type = $wpdb->get_results( $wpdb->prepare( "SELECT request_type, COUNT(*) as count FROM `{$table}` WHERE visited_at >= %s AND request_type = %s GROUP BY request_type ORDER BY count DESC", $filter_cutoff, $request_type ), ARRAY_A );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$by_bot = $wpdb->get_results( $wpdb->prepare( "SELECT bot_name, bot_category, COUNT(*) as count FROM `{$table}` WHERE visited_at >= %s AND request_type = %s GROUP BY bot_name, bot_category ORDER BY count DESC LIMIT 15", $filter_cutoff, $request_type ), ARRAY_A );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$by_referral = $wpdb->get_results( $wpdb->prepare( "SELECT referrer_host, COUNT(*) as count FROM `{$table}` WHERE visited_at >= %s AND request_type = %s AND referrer_host != '' GROUP BY referrer_host ORDER BY count DESC LIMIT 10", $filter_cutoff, $request_type ), ARRAY_A );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$recent = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE visited_at >= %s AND request_type = %s ORDER BY id DESC LIMIT 30", $filter_cutoff, $request_type ), ARRAY_A );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$scoped_total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$table}` WHERE visited_at >= %s", $filter_cutoff ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$by_type = $wpdb->get_results( $wpdb->prepare( "SELECT request_type, COUNT(*) as count FROM `{$table}` WHERE visited_at >= %s GROUP BY request_type ORDER BY count DESC", $filter_cutoff ), ARRAY_A );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$by_bot = $wpdb->get_results( $wpdb->prepare( "SELECT bot_name, bot_category, COUNT(*) as count FROM `{$table}` WHERE visited_at >= %s GROUP BY bot_name, bot_category ORDER BY count DESC LIMIT 15", $filter_cutoff ), ARRAY_A );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$by_referral = $wpdb->get_results( $wpdb->prepare( "SELECT referrer_host, COUNT(*) as count FROM `{$table}` WHERE visited_at >= %s AND referrer_host != '' GROUP BY referrer_host ORDER BY count DESC LIMIT 10", $filter_cutoff ), ARRAY_A );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$recent = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE visited_at >= %s ORDER BY id DESC LIMIT 30", $filter_cutoff ), ARRAY_A );
		}

		return array(
			'total'        => $total_all,
			'total_today'  => $total_today,
			'total_7d'     => $total_7d,
			'total_30d'    => $total_30d,
			'scoped_total' => $scoped_total,
			'date_range'   => $date_range,
			'request_type' => $request_type,
			'by_type'      => is_array( $by_type ) ? $by_type : array(),
			'by_bot'       => is_array( $by_bot ) ? $by_bot : array(),
			'by_referral'  => is_array( $by_referral ) ? $by_referral : array(),
			'recent_logs'  => is_array( $recent ) ? $recent : array(),
		);
	}

	/**
	 * Export telemetry logs in CSV or JSON format.
	 *
	 * @param int        $limit        Maximum records to export.
	 * @param string     $format       Export format ('csv' or 'json').
	 * @param int|string $days         Day constraint (0/'all', 'today', 7/'7d', 30/'30d').
	 * @param string     $request_type Optional request type filter.
	 * @return string Formatted export payload.
	 */
	public function export_logs( $limit = 5000, $format = 'csv', $days = 0, $request_type = '' ) {
		global $wpdb;
		$table = esc_sql( self::get_table_name() );
		$limit = max( 1, min( 50000, absint( $limit ) ) );

		$cutoff     = '';
		$boundaries = $this->get_site_time_boundaries();

		if ( 'today' === $days ) {
			$cutoff = $boundaries['today'];
		} elseif ( '7d' === $days || 7 === (int) $days ) {
			$cutoff = $boundaries['7_days'];
		} elseif ( '30d' === $days || 30 === (int) $days ) {
			$cutoff = $boundaries['30_days'];
		} elseif ( is_numeric( $days ) && (int) $days > 0 ) {
			$cutoff = ( new DateTimeImmutable( 'now', wp_timezone() ) )->modify( '-' . (int) $days . ' days' )->format( 'Y-m-d H:i:s' );
		}

		$request_type = is_string( $request_type ) ? sanitize_text_field( $request_type ) : '';

		$effective_cutoff = '' !== $cutoff ? $cutoff : '1970-01-01 00:00:00';
		if ( '' !== $request_type ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table identifier is derived from wpdb prefix and escaped above.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, visited_at, bot_name, bot_category, request_type, request_uri, post_id, referrer, referrer_host, user_agent FROM `{$table}` WHERE visited_at >= %s AND request_type = %s ORDER BY id DESC LIMIT %d", $effective_cutoff, $request_type, $limit ), ARRAY_A );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table identifier is derived from wpdb prefix and escaped above.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, visited_at, bot_name, bot_category, request_type, request_uri, post_id, referrer, referrer_host, user_agent FROM `{$table}` WHERE visited_at >= %s ORDER BY id DESC LIMIT %d", $effective_cutoff, $limit ), ARRAY_A );
		}

		if ( empty( $rows ) ) {
			return 'csv' === $format ? "id,visited_at,bot_name,bot_category,request_type,request_uri,post_id,referrer,referrer_host,user_agent\n" : '[]';
		}

		if ( 'json' === $format ) {
			return (string) wp_json_encode( $rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- php://temp is an in-memory CSV stream, not a filesystem path.
		$fp = fopen( 'php://temp', 'r+' );
		fputcsv( $fp, array( 'id', 'visited_at', 'bot_name', 'bot_category', 'request_type', 'request_uri', 'post_id', 'referrer', 'referrer_host', 'user_agent' ) );
		foreach ( $rows as $row ) {
			// Prevent spreadsheet applications from executing untrusted log fields as formulas.
			foreach ( $row as $key => $value ) {
				if ( is_string( $value ) && preg_match( '/^[\x00-\x20]*[=+@-]/', $value ) ) {
					$row[ $key ] = "'" . $value;
				}
			}
			fputcsv( $fp, $row );
		}
		rewind( $fp );
		$csv = stream_get_contents( $fp );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the temporary in-memory CSV stream.
		fclose( $fp );

		return (string) $csv;
	}
}
