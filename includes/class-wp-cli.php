<?php
/**
 * WP-CLI Commands for LLM Full Control (`wp llm ...`).
 *
 * @package WP_LLM_Full_Control
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

class WP_LLM_CLI_Command {

	/**
	 * Show current LLM Full Control configuration status and endpoints.
	 *
	 * ## EXAMPLES
	 *
	 *     wp llm status
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Associative args.
	 */
	public function status( $args, $assoc_args ) {
		$settings = WP_LLM_Settings::get_instance();
		$all      = $settings->get_all();

		$rows = array(
			array(
				'Setting' => 'Active Preset',
				'Value'   => $all['preset_mode'],
			),
			array(
				'Setting' => 'Accept: text/markdown Negotiation',
				'Value'   => $all['enable_accept_markdown'] ? 'Enabled' : 'Disabled',
			),
			array(
				'Setting' => '.md URL Extension Support',
				'Value'   => $all['enable_md_extension'] ? 'Enabled' : 'Disabled',
			),
			array(
				'Setting' => 'Query Param (?format=markdown)',
				'Value'   => $all['enable_query_param'] ? 'Enabled (' . $all['query_param_name'] . ')' : 'Disabled',
			),
			array(
				'Setting' => '/llms.txt Endpoint',
				'Value'   => $all['enable_llms_txt'] ? home_url( '/llms.txt' ) : 'Disabled',
			),
			array(
				'Setting' => '/llms-full.txt Endpoint',
				'Value'   => $all['enable_llms_full_txt'] ? home_url( '/llms-full.txt' ) : 'Disabled',
			),
			array(
				'Setting' => 'Agent Skills Endpoint',
				'Value'   => home_url( '/.well-known/agent-skills/index.json' ),
			),
			array(
				'Setting' => 'OpenAPI Spec Endpoint',
				'Value'   => home_url( '/.well-known/openapi.json' ),
			),
			array(
				'Setting' => 'Agent Search Endpoint',
				'Value'   => rest_url( 'wp-llm/v1/search' ) . ( false !== strpos( rest_url( 'wp-llm/v1/search' ), '?' ) ? '&' : '?' ) . 'q={query}',
			),
			array(
				'Setting' => 'Content-Signal Directives',
				'Value'   => ! empty( $all['enable_content_signals'] ) ? sprintf( 'search=%s, ai-input=%s, ai-train=%s', $all['content_signal_search'], $all['content_signal_ai_input'], $all['content_signal_ai_train'] ) : 'Disabled',
			),
			array(
				'Setting' => 'HTML Cleanup for AI Chat Bots',
				'Value'   => $all['enable_html_cleanup_for_bots'] ? 'Enabled' : 'Disabled',
			),
			array(
				'Setting' => 'Manage robots.txt AI Rules',
				'Value'   => $all['manage_robots_txt'] ? 'Enabled' : 'Disabled',
			),
		);

		WP_CLI\Utils\format_items( 'table', $rows, array( 'Setting', 'Value' ) );
	}

	/**
	 * Render a post or page as Markdown to stdout.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : The ID of the post or page to render.
	 *
	 * ## EXAMPLES
	 *
	 *     wp llm render 1
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Associative args.
	 */
	public function render( $args, $assoc_args ) {
		$post_id = absint( $args[0] );
		$post    = get_post( $post_id );

		if ( ! $post ) {
			WP_CLI::error( "Post ID {$post_id} not found." );
		}

		$converter = new WP_LLM_Markdown_Converter( WP_LLM_Settings::get_instance() );
		$md        = $converter->post_to_markdown( $post );
		WP_CLI::line( $md );
	}

	/**
	 * Output the generated `/llms.txt` or `/llms-full.txt` content.
	 *
	 * ## OPTIONS
	 *
	 * [--full]
	 * : Output all pages of the public corpus instead of `/llms.txt`.
	 *
	 * ## EXAMPLES
	 *
	 *     wp llm llms-txt
	 *     wp llm llms-txt --full
	 *
	 * @subcommand llms-txt
	 * @param array $args       Positional args.
	 * @param array $assoc_args Associative args.
	 */
	public function llms_txt( $args, $assoc_args ) {
		$settings  = WP_LLM_Settings::get_instance();
		$converter = new WP_LLM_Markdown_Converter( $settings );
		$generator = new WP_LLM_Txt_Generator( $settings, $converter );

		if ( ! empty( $assoc_args['full'] ) ) {
			$page = 1;
			do {
				$result = $generator->get_corpus_page( $page );
				WP_CLI::line( $result['content'] );
				++$page;
			} while ( $page <= $result['total_pages'] );
		} else {
			WP_CLI::line( $generator->get_llms_txt_content( true ) );
		}
	}

	/**
	 * Apply a configuration preset (`full_visibility_recommended`, `search_only_block_training`, `developer_docs`, `strict_lockdown`).
	 *
	 * ## OPTIONS
	 *
	 * <preset>
	 * : The preset identifier.
	 *
	 * ## EXAMPLES
	 *
	 *     wp llm preset full_visibility_recommended
	 *     wp llm preset search_only_block_training
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Associative args.
	 */
	public function preset( $args, $assoc_args ) {
		$preset        = sanitize_key( $args[0] );
		$valid_presets = array( 'full_visibility_recommended', 'search_only_block_training', 'developer_docs', 'strict_lockdown', 'custom' );

		if ( ! in_array( $preset, $valid_presets, true ) ) {
			WP_CLI::error( 'Invalid preset. Choose from: ' . implode( ', ', $valid_presets ) );
		}

		$settings = WP_LLM_Settings::get_instance();
		$updated  = WP_LLM_Settings::apply_preset( $preset, $settings->get_all() );
		update_option( WP_LLM_Settings::OPTION_KEY, $updated );
		do_action( 'wp_llm_flush_caches' );

		WP_CLI::success( "Applied preset '{$preset}'." );
	}

	/**
	 * Show AI Bot & Agent telemetry statistics.
	 *
	 * ## EXAMPLES
	 *
	 *     wp llm stats
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Associative args.
	 */
	public function stats( $args, $assoc_args ) {
		$tracker = new WP_LLM_Bot_Tracker( WP_LLM_Settings::get_instance() );
		$summary = $tracker->get_stats_summary();

		WP_CLI::line( 'Total Logged LLM/Bot Requests: ' . $summary['total'] );

		if ( ! empty( $summary['by_type'] ) ) {
			WP_CLI::line( "\nRequests by Delivery Format:" );
			WP_CLI\Utils\format_items( 'table', $summary['by_type'], array( 'request_type', 'count' ) );
		}

		if ( ! empty( $summary['by_bot'] ) ) {
			WP_CLI::line( "\nRequests by Bot / Agent:" );
			WP_CLI\Utils\format_items( 'table', $summary['by_bot'], array( 'bot_name', 'bot_category', 'count' ) );
		}
	}

	/**
	 * Flush the index transient and any legacy corpus transient.
	 *
	 * ## EXAMPLES
	 *
	 *     wp llm cache-flush
	 *
	 * @subcommand cache-flush
	 * @param array $args       Positional args.
	 * @param array $assoc_args Associative args.
	 */
	public function cache_flush( $args, $assoc_args ) {
		do_action( 'wp_llm_flush_caches' );
		WP_CLI::success( 'Flushed the /llms.txt index and any legacy corpus cache.' );
	}

	/**
	 * Stream all pages of the public Markdown corpus to stdout.
	 * The export is not a snapshot; run it while content is stable.
	 *
	 * ## EXAMPLES
	 *
	 *     wp llm export-corpus > site-corpus.md
	 *
	 * @subcommand export-corpus
	 * @param array $args       Positional args.
	 * @param array $assoc_args Associative args.
	 */
	public function export_corpus( $args, $assoc_args ) {
		$settings  = WP_LLM_Settings::get_instance();
		$converter = new WP_LLM_Markdown_Converter( $settings );
		$generator = new WP_LLM_Txt_Generator( $settings, $converter );

		$page           = 1;
		$expected_items = null;
		$expected_pages = null;

		do {
			$result = $generator->get_corpus_page( $page );
			if ( null === $expected_items ) {
				$expected_items = $result['total_items'];
				$expected_pages = $result['total_pages'];
			} elseif ( $expected_items !== $result['total_items'] || $expected_pages !== $result['total_pages'] ) {
				WP_CLI::error( 'The corpus changed during export. Retry when content is stable.' );
			}
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Raw Markdown streamed to CLI stdout.
			echo $result['content'];
			++$page;
		} while ( $page <= $expected_pages );
	}

	/**
	 * Export AI bot telemetry logs to stdout as CSV or JSON.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Format to export: 'csv' (default) or 'json'.
	 *
	 * [--limit=<limit>]
	 * : Maximum log records to export (default 5000).
	 *
	 * [--days=<days>]
	 * : Optional days filter (0 = all logs).
	 *
	 * ## EXAMPLES
	 *
	 *     wp llm export-logs --format=csv > ai-bot-logs.csv
	 *     wp llm export-logs --days=7 --format=json
	 *
	 * @subcommand export-logs
	 * @param array $args       Positional args.
	 * @param array $assoc_args Associative args.
	 */
	public function export_logs( $args, $assoc_args ) {
		$format = isset( $assoc_args['format'] ) ? strtolower( sanitize_key( $assoc_args['format'] ) ) : 'csv';
		$limit  = isset( $assoc_args['limit'] ) ? absint( $assoc_args['limit'] ) : 5000;
		$days   = isset( $assoc_args['days'] ) ? absint( $assoc_args['days'] ) : 0;

		if ( ! in_array( $format, array( 'csv', 'json' ), true ) ) {
			$format = 'csv';
		}

		$tracker = new WP_LLM_Bot_Tracker( WP_LLM_Settings::get_instance() );
		$payload = $tracker->export_logs( $limit, $format, $days );

		WP_CLI::line( $payload );
	}

	/**
	 * Clear all AI bot and agent request telemetry logs.
	 *
	 * ## EXAMPLES
	 *
	 *     wp llm clear-logs
	 *
	 * @subcommand clear-logs
	 * @param array $args       Positional args.
	 * @param array $assoc_args Associative args.
	 */
	public function clear_logs( $args, $assoc_args ) {
		$tracker = new WP_LLM_Bot_Tracker( WP_LLM_Settings::get_instance() );
		$tracker->clear_all_logs();
		WP_CLI::success( 'Cleared all telemetry logs.' );
	}
}

WP_CLI::add_command( 'llm', 'WP_LLM_CLI_Command' );
