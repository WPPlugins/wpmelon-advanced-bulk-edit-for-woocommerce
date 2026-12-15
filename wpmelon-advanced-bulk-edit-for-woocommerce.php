<?php
/**
 * Plugin Name: WPMelon Advanced Bulk Edit for WooCommerce
 * Plugin URI: https://wpmelon.com/bulk-edit/
 * Description: Excel-like bulk editing interface for WooCommerce products
 * Version: 1.8.0
 * Author: WPMelon
 * Author URI: https://wpmelon.com/
 * Text Domain: wpmelon-advanced-bulk-edit-for-woocommerce
 * Domain Path: /languages
 * Requires at least: 6.0
 * Requires PHP: 8.0
 * Requires Plugins: woocommerce
 * WC requires at least: 10.0
 * WC tested up to: 11.3.0
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 *
 * @package WCABE_G2
 */

defined( 'ABSPATH' ) || exit;

// Mutual exclusion: only one of free/pro can load. The previous Free↔Pro
// counterpart constant is already defined, so this is the second plugin trying
// to load in the same request. Handle two cases:
//
//   1. We're inside an activation request (user clicked Activate on this
//      plugin). Refuse activation with a styled wp_die() page so the user
//      gets actionable feedback. WP's activation sandbox catches the wp_die()
//      and surfaces the message rather than the generic "fatal error" page.
//      We don't call deactivate_plugins() — that would mutate another
//      plugin's state, which WP.org guidance discourages outside narrow
//      error-prevention cases.
//
//   2. Both plugins are somehow loaded in a non-activation request (edge
//      cases: wp-cli plugin activate may bypass activation hooks; both
//      plugins activated within a single request before either reached the
//      mutual-exclusion check). Fall back to a dismissible admin notice
//      and bail out without initializing.
//
// The activation-request detection uses _wpnonce as the "this is a real
// activation flow" signal — we don't verify the nonce here (that's WP's
// job further up the stack), we just use its presence to distinguish
// activation requests from incidental admin pageloads.
if ( defined( 'WCABE_G2_LOADED' ) ) {
	// Scope $loaded_label, $request_action, and $is_activation_request as locals
	// (avoids polluting the plugin-file global scope at load time).
	( function () {
		// Identify which version is the blocker. Pro's bootstrap defines
		// WCABE_G2_PRO; if that constant is set here, the first-loaded plugin
		// was Pro and the file currently being included is Free (and vice versa).
		$loaded_label = defined( 'WCABE_G2_PRO' )
			? __( 'Pro', 'wpmelon-advanced-bulk-edit-for-woocommerce' )
			: __( 'Free', 'wpmelon-advanced-bulk-edit-for-woocommerce' );

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Activation-context detection: reading $_REQUEST['action'] and $_REQUEST['_wpnonce'] presence as a heuristic for whether WP's plugin-activation flow invoked this include. Actual nonce verification is performed by WP core upstream of this file (wp-admin/includes/plugin.php). $_REQUEST['action'] is sanitized via sanitize_key( wp_unslash( ... ) ) before comparison for defense-in-depth.
		$request_action = isset( $_REQUEST['action'] )
			? sanitize_key( wp_unslash( $_REQUEST['action'] ) )
			: '';

		$is_activation_request =
			is_admin()
			&& isset( $_REQUEST['_wpnonce'] )
			&& in_array( $request_action, array( 'activate', 'activate-selected' ), true );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( $is_activation_request ) {
			// WP's activate_plugin() queued a 302 redirect to a "fatal error" URL
			// BEFORE our sandbox include ran (wp-admin/includes/plugin.php:665).
			// wp_die() below sets status 200 and outputs HTML, but it does NOT
			// remove the queued Location header — the response goes out with
			// status 200 AND a Location, which some browser/server combinations
			// follow regardless, landing the user on the generic "fatal error"
			// page instead of our wp_die page. Strip the redirect headers
			// explicitly so wp_die's response is what the browser actually sees.
			if ( ! headers_sent() ) {
				header_remove( 'Location' );
				header_remove( 'X-Redirect-By' );
			}

			wp_die(
				esc_html(
					sprintf(
						/* translators: %s: Free or Pro — whichever version is currently active. */
						__(
							'The plugin can\'t be activated because its %s version is already active. You can have only one version of the plugin active — Free OR Pro.',
							'wpmelon-advanced-bulk-edit-for-woocommerce'
						),
						$loaded_label
					)
				),
				esc_html__( 'Plugin activation blocked', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				array(
					'back_link' => true,
					'response'  => 200,
				)
			);
		}

		// Non-activation context (wp-cli, edge cases where both plugins load in
		// the same request without going through the activation handler). Surface
		// the same actionable, version-aware message as a dismissible admin notice.
		add_action(
			'admin_notices',
			function () use ( $loaded_label ) {
				printf(
					'<div class="notice notice-error"><p>%s</p></div>',
					esc_html(
						sprintf(
							/* translators: %s: Free or Pro — whichever version is currently active. */
							__(
								'WPMelon Advanced Bulk Edit — the %s version is already active. You can have only one version of the plugin active — Free OR Pro.',
								'wpmelon-advanced-bulk-edit-for-woocommerce'
							),
							$loaded_label
						)
					)
				);
			}
		);
	} )();
	return;
}
define( 'WCABE_G2_LOADED', true );

define( 'WCABE_G2_VERSION', '1.8.0' );
define( 'WCABE_G2_PLUGIN_FILE', __FILE__ );
define( 'WCABE_G2_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'WCABE_G2_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

// HPOS compatibility declaration.
add_action( 'before_woocommerce_init', function() {
	if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
	}
} );

// PSR-4 style autoloader for WCABE_G2 namespace.
spl_autoload_register( function( $class ) {
	$prefix = 'WCABE_G2\\';
	$base_dir = WCABE_G2_PLUGIN_DIR . 'includes/';

	$len = strlen( $prefix );
	if ( strncmp( $prefix, $class, $len ) !== 0 ) {
		return;
	}

	$relative_class = substr( $class, $len );
	$file = $base_dir . str_replace( '\\', '/', $relative_class ) . '.php';

	if ( file_exists( $file ) ) {
		require $file;
	}
} );


// Pro bootstrap (uncommented by build script in pro package).
// require_once WCABE_G2_PLUGIN_DIR . 'pro/bootstrap-pro.php';

// The Connect Claude password reaches only the MCP route, and only while AI agents
// are on (#456). Hooked here, before plugins_loaded and outside the WooCommerce
// check: with WooCommerce inactive, or an early wp_get_current_user(), the password
// would otherwise sign in unrestricted.
new \WCABE_G2\Handlers\Agent_Password_Scope_Handler();

// Check WooCommerce is active.
add_action( 'admin_notices', function() {
	if ( ! class_exists( 'WooCommerce' ) ) {
		echo '<div class="notice notice-error"><p>';
		echo esc_html__( 'WPMelon Advanced Bulk Edit for WooCommerce requires WooCommerce to be installed and active.', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
		echo '</p></div>';
	}
} );

// Initialize plugin.
add_action( 'plugins_loaded', function() {
	if ( ! class_exists( 'WooCommerce' ) ) {
		return;
	}
	\WCABE_G2\Main::instance();
} );
