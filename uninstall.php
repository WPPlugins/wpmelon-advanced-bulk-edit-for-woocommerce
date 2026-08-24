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

// Free's own leftovers — tiny, non-destructive, removed unconditionally.
delete_option( 'wcabe_g2_settings' );                              // Settings_Controller::OPTION_KEY.
delete_metadata( 'user', 0, 'wcabe_g2_user_settings', '', true );  // $delete_all = true deletes for all users.

// NOTE: saved views ( 'wcabe_g2_views' user meta ) are intentionally NOT deleted here — they are
// user-created content, beyond this file's tiny/non-destructive scope. A future "remove all Free
// data" opt-in could revisit.

// Pro cleanup, only when the Pro package is installed. Degrades cleanly in Free builds
// ( no pro/ directory means nothing to require ).
if ( file_exists( __DIR__ . '/pro/uninstall.php' ) ) {
	require __DIR__ . '/pro/uninstall.php';
}
