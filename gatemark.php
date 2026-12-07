<?php
/**
 * Plugin Name:       Gatemark – Markdown & AI Crawler Control
 * Description:       Publish clean Markdown via HTTP content negotiation (Accept: text/markdown) and .md URLs, manage /llms.txt and paginated /llms-full.txt corpora, configure robots.txt AI bot rules, and inspect optional local request logs.
 * Version:           1.0.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            warps
 * Author URI:        https://profiles.wordpress.org/warps/
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       gatemark
 *
 * @package WP_LLM_Full_Control
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// The former plugin uses the same PHP classes and storage. Avoid loading both copies.
$wp_llm_full_control_legacy_plugins = array( 'wp-gatemark/wp-gatemark.php', 'wp-llm-optimizer/wp-llm-optimizer.php' );
$wp_llm_full_control_active_plugins = (array) get_option( 'active_plugins', array() );
if ( is_multisite() ) {
	$wp_llm_full_control_active_plugins = array_merge( $wp_llm_full_control_active_plugins, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
}
if ( array_intersect( $wp_llm_full_control_legacy_plugins, $wp_llm_full_control_active_plugins ) || class_exists( 'WP_LLM_Settings', false ) ) {
	add_action( 'admin_notices', function () {
		echo '<div class="notice notice-error"><p>' . esc_html__( 'Gatemark did not load because an older version is active. Deactivate the older plugin to complete the upgrade; do not uninstall it while the plugins share data.', 'gatemark' ) . '</p></div>';
	} );
	return;
}
unset( $wp_llm_full_control_legacy_plugins, $wp_llm_full_control_active_plugins );

define( 'WP_LLM_FULL_CONTROL_VERSION', '1.0.0' );
define( 'WP_LLM_FULL_CONTROL_FILE', __FILE__ );
define( 'WP_LLM_FULL_CONTROL_PATH', plugin_dir_path( __FILE__ ) );
define( 'WP_LLM_FULL_CONTROL_URL', plugin_dir_url( __FILE__ ) );

// Backward compatibility constants
if ( ! defined( 'WP_LLM_OPTIMIZER_VERSION' ) ) {
	define( 'WP_LLM_OPTIMIZER_VERSION', WP_LLM_FULL_CONTROL_VERSION );
}
if ( ! defined( 'WP_LLM_OPTIMIZER_FILE' ) ) {
	define( 'WP_LLM_OPTIMIZER_FILE', WP_LLM_FULL_CONTROL_FILE );
}
if ( ! defined( 'WP_LLM_OPTIMIZER_PATH' ) ) {
	define( 'WP_LLM_OPTIMIZER_PATH', WP_LLM_FULL_CONTROL_PATH );
}
if ( ! defined( 'WP_LLM_OPTIMIZER_URL' ) ) {
	define( 'WP_LLM_OPTIMIZER_URL', WP_LLM_FULL_CONTROL_URL );
}

// Load core classes
require_once WP_LLM_FULL_CONTROL_PATH . 'includes/class-settings.php';
require_once WP_LLM_FULL_CONTROL_PATH . 'includes/class-markdown-converter.php';
require_once WP_LLM_FULL_CONTROL_PATH . 'includes/class-bot-tracker.php';
require_once WP_LLM_FULL_CONTROL_PATH . 'includes/class-content-negotiation.php';
require_once WP_LLM_FULL_CONTROL_PATH . 'includes/class-llms-txt.php';
require_once WP_LLM_FULL_CONTROL_PATH . 'includes/class-robots-manager.php';
require_once WP_LLM_FULL_CONTROL_PATH . 'includes/class-html-optimizer.php';
require_once WP_LLM_FULL_CONTROL_PATH . 'includes/class-post-meta.php';
require_once WP_LLM_FULL_CONTROL_PATH . 'includes/class-rest-api.php';
require_once WP_LLM_FULL_CONTROL_PATH . 'includes/class-content-coverage.php';
require_once WP_LLM_FULL_CONTROL_PATH . 'admin/class-admin-ui.php';

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once WP_LLM_FULL_CONTROL_PATH . 'includes/class-wp-cli.php';
}

/**
 * Main Plugin Container Class.
 */
if ( ! class_exists( 'WP_LLM_Full_Control', false ) ) {
final class WP_LLM_Full_Control {

	/**
	 * Singleton instance.
	 *
	 * @var WP_LLM_Full_Control|null
	 */
	private static $instance = null;

	/**
	 * Settings manager.
	 *
	 * @var WP_LLM_Settings
	 */
	public $settings;

	/**
	 * Markdown converter.
	 *
	 * @var WP_LLM_Markdown_Converter
	 */
	public $converter;

	/**
	 * Bot telemetry tracker.
	 *
	 * @var WP_LLM_Bot_Tracker
	 */
	public $tracker;

	/**
	 * Content negotiation handler.
	 *
	 * @var WP_LLM_Content_Negotiation
	 */
	public $negotiation;

	/**
	 * llms.txt & llms-full.txt generator.
	 *
	 * @var WP_LLM_Txt_Generator
	 */
	public $llms_txt;

	/**
	 * robots.txt & X-Robots-Tag manager.
	 *
	 * @var WP_LLM_Robots_Manager
	 */
	public $robots;

	/**
	 * Clean HTML optimizer for Chat Assistants.
	 *
	 * @var WP_LLM_HTML_Optimizer
	 */
	public $html_optimizer;

	/**
	 * Per-post metabox & meta fields handler.
	 *
	 * @var WP_LLM_Post_Meta
	 */
	public $post_meta;

	/**
	 * REST API controller.
	 *
	 * @var WP_LLM_REST_API
	 */
	public $rest_api;

	/**
	 * Admin UI controller.
	 *
	 * @var WP_LLM_Admin_UI|null
	 */
	public $admin_ui = null;

	/**
	 * Get singleton instance.
	 *
	 * @return WP_LLM_Full_Control
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Initialize all plugin subsystems.
	 */
	private function __construct() {
		$this->settings       = WP_LLM_Settings::get_instance();
		$this->converter      = new WP_LLM_Markdown_Converter( $this->settings );
		$this->tracker        = new WP_LLM_Bot_Tracker( $this->settings );
		$this->negotiation    = new WP_LLM_Content_Negotiation( $this->settings, $this->converter, $this->tracker );
		$this->llms_txt       = new WP_LLM_Txt_Generator( $this->settings, $this->converter, $this->tracker );
		$this->robots         = new WP_LLM_Robots_Manager( $this->settings );
		$this->html_optimizer = new WP_LLM_HTML_Optimizer( $this->settings, $this->tracker );
		$this->post_meta      = new WP_LLM_Post_Meta( $this->settings, $this->converter );
		$this->rest_api       = new WP_LLM_REST_API( $this->settings, $this->converter, $this->llms_txt, $this->tracker );

		// The previous plugin may clear the shared cleanup event when it is deactivated.
		if ( ! wp_next_scheduled( 'wp_llm_daily_cleanup' ) ) {
			wp_schedule_event( time(), 'daily', 'wp_llm_daily_cleanup' );
		}

		if ( is_admin() ) {
			$this->admin_ui = new WP_LLM_Admin_UI(
				$this->settings,
				$this->converter,
				$this->llms_txt,
				$this->robots,
				$this->tracker
			);
		}
	}

	/**
	 * Plugin activation hook.
	 */
	public static function activate() {
		if ( false === get_option( WP_LLM_Settings::OPTION_KEY ) ) {
			$legacy = get_option( 'wp_llm_optimizer_settings', false );
			add_option( WP_LLM_Settings::OPTION_KEY, is_array( $legacy ) && ! empty( $legacy ) ? $legacy : WP_LLM_Settings::get_defaults() );
		}

		// Mark the migration only after the new option exists; the legacy option remains for rollback.
		if ( false !== get_option( WP_LLM_Settings::OPTION_KEY ) ) {
			update_option( 'wp_llm_settings_migration_version', 1 );
		}

		WP_LLM_Bot_Tracker::create_table();
		update_option( 'wp_llm_db_version', 2 );

		if ( ! wp_next_scheduled( 'wp_llm_daily_cleanup' ) ) {
			wp_schedule_event( time(), 'daily', 'wp_llm_daily_cleanup' );
		}

		add_rewrite_rule( '^llms\.txt$', 'index.php?wp_llm_file=llms.txt', 'top' );
		add_rewrite_rule( '^llms-full\.txt$', 'index.php?wp_llm_file=llms-full.txt', 'top' );
		add_rewrite_rule( '^\.well-known/agent-skills/index\.json$', 'index.php?wp_llm_file=agent-skills.json', 'top' );
		flush_rewrite_rules();
	}

	/**
	 * Plugin deactivation hook.
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( 'wp_llm_daily_cleanup' );
		delete_transient( WP_LLM_Txt_Generator::CACHE_KEY_LLMS_TXT );
		delete_transient( WP_LLM_Txt_Generator::CACHE_KEY_LLMS_FULL_TXT );
		flush_rewrite_rules();
	}
}
}

// Backward-compatible class alias
class_alias( 'WP_LLM_Full_Control', 'WP_LLM_Optimizer' );

register_activation_hook( __FILE__, array( 'WP_LLM_Full_Control', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'WP_LLM_Full_Control', 'deactivate' ) );

/**
 * Global accessor for the WP_LLM_Full_Control singleton.
 *
 * @return WP_LLM_Full_Control
 */
if ( ! function_exists( 'wp_llm_full_control' ) ) {
	function wp_llm_full_control() {
		return WP_LLM_Full_Control::get_instance();
	}
}

/**
 * Backward compatibility function for wp_llm_optimizer().
 *
 * @return WP_LLM_Full_Control
 */
if ( ! function_exists( 'wp_llm_optimizer' ) ) {
	function wp_llm_optimizer() {
		return wp_llm_full_control();
	}
}

add_action( 'plugins_loaded', 'wp_llm_full_control' );
