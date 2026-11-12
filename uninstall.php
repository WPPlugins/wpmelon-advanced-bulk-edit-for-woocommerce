<?php
/**
 * Uninstall handler for WPMelon Advanced Bulk Edit for WooCommerce.
 *
 * Runs when the plugin is deleted from the WordPress admin. Removes the plugin's
 * own leftover data. Procedural by design (no function/class declarations) so it
 * stays re-runnable and testable.
 *
 * @package WCABE_G2
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// Free's own leftovers, removed unconditionally: small settings, and the
// bulk-job tables, whose rows are transient previews and job reports with no
// use once the plugin is gone.
delete_option( 'wcabe_g2_settings' );                              // Settings_Controller::OPTION_KEY.
delete_metadata( 'user', 0, 'wcabe_g2_user_settings', '', true );  // $delete_all = true deletes for all users.
delete_metadata( 'user', 0, 'wcabe_g2_dismissed_notices', '', true ); // Notices_Controller::META_KEY.

// Bulk-job tables (Bulk_Job_Schema) and their apply ticks, per site: each blog
// has its own through $wpdb->prefix. Literal names, because the plugin is not
// loaded here.
$wcabe_g2_site_ids = is_multisite() ? get_sites(
	[
		'fields' => 'ids',
		'number' => 0,
	]
) : [ get_current_blog_id() ];
foreach ( $wcabe_g2_site_ids as $wcabe_g2_site_id ) {
	if ( is_multisite() ) {
		switch_to_blog( (int) $wcabe_g2_site_id );
	}
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$GLOBALS['wpdb']->query( "DROP TABLE IF EXISTS {$GLOBALS['wpdb']->prefix}wcabe_g2_bulk_job_items" );
	$GLOBALS['wpdb']->query( "DROP TABLE IF EXISTS {$GLOBALS['wpdb']->prefix}wcabe_g2_bulk_jobs" );
	// phpcs:enable
	delete_option( 'wcabe_g2_db_version' );                         // Bulk_Job_Schema::OPTION_KEY.
	// Pending apply ticks (cron is a per-site option); every job's, whatever its uuid.
	wp_unschedule_hook( 'wcabe_g2_bulk_job_tick' );                 // Bulk_Job_Service::TICK_HOOK.
	// Catalog Health: the last scan and the muted checks (#368).
	delete_option( 'wcabe_g2_health_scan' );                        // Health_Scan_Service::OPTION_SCAN.
	delete_option( 'wcabe_g2_health_muted' );                       // Health_Scan_Service::OPTION_MUTED.
	if ( is_multisite() ) {
		restore_current_blog();
	}
}
unset( $wcabe_g2_site_ids, $wcabe_g2_site_id );

// NOTE: saved views ( 'wcabe_g2_views' user meta ) are intentionally NOT deleted here — they are
// user-created content, beyond this file's tiny/non-destructive scope. A future "remove all Free
// data" opt-in could revisit.

// Pro cleanup, only when the Pro package is installed. Degrades cleanly in Free builds
// ( no pro/ directory means nothing to require ).
if ( file_exists( __DIR__ . '/pro/uninstall.php' ) ) {
	require __DIR__ . '/pro/uninstall.php';
}
