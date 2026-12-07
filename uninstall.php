<?php
/**
 * Uninstall handler for LLM Full Control.
 *
 * @package WP_LLM_Full_Control
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// The renamed and legacy plugins share their data. Do not delete it while a legacy copy is active.
$wp_llm_full_control_legacy_plugins = array(
	'wp-gatemark/wp-gatemark.php',
	'wp-llm-optimizer/wp-llm-optimizer.php',
);

if ( is_multisite() ) {
	$wp_llm_network_active = array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) );
	if ( array_intersect( $wp_llm_network_active, $wp_llm_full_control_legacy_plugins ) ) {
		delete_option( 'wp_llm_settings_migration_version' );
		return;
	}
}

/**
 * Uninstall plugin data for the currently active site unless a legacy copy is active on it.
 *
 * @param string[] $legacy_plugins Legacy plugin basenames sharing storage.
 */
function wp_llm_full_control_uninstall_single_site( array $legacy_plugins = array() ) {
	$site_active = (array) get_option( 'active_plugins', array() );
	if ( ! empty( $legacy_plugins ) && array_intersect( $site_active, $legacy_plugins ) ) {
		delete_option( 'wp_llm_settings_migration_version' );
		return;
	}

	delete_option( 'wp_llm_full_control_settings' );
	// Preserve legacy settings so a rollback to the previous plugin remains possible.
	delete_option( 'wp_llm_settings_migration_version' );
	delete_option( 'wp_llm_db_version' );
	delete_option( 'wp_llm_md_cache_version' );
	delete_transient( 'wp_llm_cached_llms_txt' );
	delete_transient( 'wp_llm_cached_llms_full_txt' );

	if ( function_exists( 'delete_post_meta_by_key' ) ) {
		delete_post_meta_by_key( '_wp_llm_exclude_from_llm' );
		delete_post_meta_by_key( '_wp_llm_custom_summary' );
		delete_post_meta_by_key( '_wp_llm_custom_markdown' );
	}

	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( '_transient_wp_llm_md_' ) . '%', $wpdb->esc_like( '_transient_timeout_wp_llm_md_' ) . '%' ) );
	$wp_llm_full_control_table_name = esc_sql( $wpdb->prefix . 'llm_bot_logs' );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( "DROP TABLE IF EXISTS `{$wp_llm_full_control_table_name}`" );
}

if ( is_multisite() && function_exists( 'get_sites' ) && function_exists( 'switch_to_blog' ) && function_exists( 'restore_current_blog' ) ) {
	$wp_llm_sites = get_sites( array( 'fields' => 'ids', 'number' => 0 ) );
	foreach ( $wp_llm_sites as $wp_llm_site_id ) {
		switch_to_blog( (int) $wp_llm_site_id );
		wp_llm_full_control_uninstall_single_site( $wp_llm_full_control_legacy_plugins );
		restore_current_blog();
	}
} else {
	wp_llm_full_control_uninstall_single_site( $wp_llm_full_control_legacy_plugins );
}
