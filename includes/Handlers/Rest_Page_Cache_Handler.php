<?php
/**
 * Keeps page caches from storing WCABE G2 REST responses (#277).
 *
 * LiteSpeed Cache with its default "Cache REST API" + "Cache Logged-in Users"
 * settings marks every REST request cacheable on rest_api_init and stores
 * logged-in responses in its private cache. It decides from its own
 * X-LiteSpeed-Cache-Control header, not the Cache-Control: no-cache WordPress
 * sends for logged-in REST requests — so a reload after a save (and the grid's
 * own post-save refetch) was served the pre-save response.
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\Handlers;

defined( 'ABSPATH' ) || exit;

class Rest_Page_Cache_Handler {

	/** Every WCABE route (Free and Pro) lives under this prefix. */
	private const ROUTE_PREFIX = '/wcabe/g2/';

	public function __construct() {
		// rest_post_dispatch, not rest_pre_dispatch: serve_request() skips dispatch() — and
		// with it rest_pre_dispatch — when authentication fails, but filters every response.
		add_filter( 'rest_post_dispatch', [ $this, 'maybe_disable_page_cache' ], 10, 3 );
	}

	/**
	 * Mark the current request uncacheable when it targets one of our routes.
	 *
	 * @param mixed            $response Response to send (usually a WP_REST_Response).
	 * @param \WP_REST_Server  $server   Server instance.
	 * @param \WP_REST_Request $request  Request.
	 * @return mixed Unchanged $response.
	 */
	public function maybe_disable_page_cache( $response, \WP_REST_Server $server, \WP_REST_Request $request ) {
		if ( 0 === strncmp( $request->get_route(), self::ROUTE_PREFIX, strlen( self::ROUTE_PREFIX ) ) ) {
			$this->disable_page_cache();
		}
		return $response;
	}

	/**
	 * Tell page caches not to store this response. Both signals are no-ops
	 * when no cache plugin listens. Protected as a test seam.
	 */
	protected function disable_page_cache(): void {
		// LiteSpeed Cache public API; it decides cacheability at output, so this is in time.
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's public API; not a hook we own.
		do_action( 'litespeed_control_set_nocache', 'WPMelon Advanced Bulk Edit REST API' );

		// Honoured by LiteSpeed Cache, WP Rocket, W3 Total Cache and WP Super Cache;
		// WooCommerce sets the same constant for cart and checkout.
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the cross-plugin page-cache convention (WooCommerce sets it too); not a constant we own.
			define( 'DONOTCACHEPAGE', true );
		}
	}
}
