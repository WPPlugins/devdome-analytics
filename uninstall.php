<?php
/**
 * Uninstall — only deletes settings if the user opted in.
 *
 * Scope: this plugin's OWN `devdalyt_*` rows plus a coordinated shared-core cleanup.
 * The suite-shared connection state (`devdcorev1_site_id` / `_site_token` / `_account_id` /
 * `_account_email` / `_connected_at`) is deliberately NOT deleted here — other DevDome
 * plugins on the same site read those rows, and the shared-core helper below removes the
 * shared artifacts only when this is the LAST DevDome plugin installed.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

if ( ! get_option( 'devdalyt_delete_data_on_uninstall', false ) ) {
	return;
}

delete_option( 'devdalyt_tracking_enabled' );
delete_option( 'devdalyt_click_tracking_enabled' );
delete_option( 'devdalyt_outbound_tracking_enabled' );
delete_option( 'devdalyt_ai_tracking_enabled' );
delete_option( 'devdalyt_bot_tracking_enabled' );
delete_option( 'devdalyt_dnt_admins' );
delete_option( 'devdalyt_excluded_roles' );
delete_option( 'devdalyt_debug_mode' );
delete_option( 'devdalyt_respect_dnt' );
delete_option( 'devdalyt_returning_visitors' );
delete_option( 'devdalyt_api_endpoint' );
delete_option( 'devdalyt_status_endpoint' );
delete_option( 'devdalyt_stats_endpoint' );
delete_option( 'devdalyt_script_url' );
delete_option( 'devdalyt_dashboard_url' );
delete_option( 'devdalyt_plugin_version' );
delete_option( 'devdalyt_last_connection_test' );
delete_option( 'devdalyt_last_event_sent_at' );
delete_option( 'devdalyt_migrated_ids' );
delete_option( 'devdalyt_delete_data_on_uninstall' );

// This plugin's transients use dynamic keys (per-request-token connect handles, per-IP
// beacon rate buckets, the update-metadata cache), so they can't be listed one by one —
// sweep them by the plugin's own prefix. `_` is a LIKE wildcard and must be escaped.
global $wpdb;
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_devdalyt\_%' OR option_name LIKE '\_transient\_timeout\_devdalyt\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- uninstall-time cleanup of dynamic transient keys

// Coordinate shared-core cleanup: the daily feed cron, the cached feed option and the shared
// hub/account rows are removed only if this is the LAST DevDome plugin still installed, so
// uninstalling this one never orphans the core for its siblings.
require_once __DIR__ . '/lib/devdome-core/uninstall.php';
devdcorev1_uninstall_cleanup( 'devdome-analytics/devdome-analytics.php' );
