<?php
/**
 * Keeps the "Connect Claude" application password to Bulk Edit's agent tools (#456).
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\Handlers;

use WCABE_G2\Abilities\Abilities_Registrar;
use WCABE_G2\Services\Agent_Connection_Service;

defined( 'ABSPATH' ) || exit;

/**
 * An application password made by Connect Claude (`app_id` =
 * Agent_Connection_Service::APP_ID) carries its user's whole role, so this
 * handler narrows it:
 *
 * - it signs in only on REST requests, and only while "Let AI agents use Bulk
 *   Edit" is on (`wp_authenticate_application_password_errors`): never over
 *   XML-RPC or any other channel that accepts application passwords;
 * - on REST it reaches only Bulk Edit's MCP route (`rest_pre_dispatch`, which
 *   also runs for every request inside a batch). The refusal replaces anything
 *   an earlier callback answered.
 *
 * Application passwords people make themselves are untouched. Constructed in the
 * main plugin file (not on plugins_loaded, not behind the WooCommerce check). The
 * rule holds while Bulk Edit is active on the site: uninstall revokes these
 * passwords; while it is deactivated, or on a network site where it is not active,
 * the password is a plain one (documented).
 */
class Agent_Password_Scope_Handler {

	/**
	 * The password item core authenticated in this request, when it is a Connect Claude one.
	 *
	 * @var array|null
	 */
	private static $item = null;

	/**
	 * @internal Tests only: whether to treat the sign-in as a REST request (the suite cannot
	 * define REST_REQUEST without leaking it into every later test). Null in use.
	 *
	 * @var bool|null
	 */
	public static $rest_request_for_tests = null;

	public function __construct() {
		add_action( 'wp_authenticate_application_password_errors', [ $this, 'check_sign_in' ], 10, 4 );
		add_action( 'application_password_did_authenticate', [ $this, 'remember' ], 10, 2 );
		add_filter( 'rest_pre_dispatch', [ $this, 'check_route' ], PHP_INT_MAX, 3 );
	}

	/**
	 * Whether a Connect Claude password must not sign in: AI agents off, or not a
	 * REST request. False for any other password.
	 *
	 * @param array $item    The application password item.
	 * @param bool  $enabled Whether "Let AI agents use Bulk Edit" is on.
	 * @param bool  $rest    Whether this is a REST API request.
	 */
	public static function refuses( array $item, bool $enabled, bool $rest ): bool {
		if ( ! self::is_connect_claude( $item ) ) {
			return false;
		}
		return ! $enabled || ! $rest;
	}

	/**
	 * Whether a route is Bulk Edit's MCP route: exactly that one (the MCP Adapter
	 * registers no sub-routes), so nothing later registered beside it opens up.
	 *
	 * @param string $route Request route.
	 */
	public static function is_mcp_route( string $route ): bool {
		return Abilities_Registrar::route() === $route;
	}

	/**
	 * `wp_authenticate_application_password_errors`.
	 *
	 * @param \WP_Error $error    Errors to add to; any error fails the sign-in.
	 * @param \WP_User  $user     The user.
	 * @param array     $item     The password item.
	 * @param string    $password The raw password (unused).
	 */
	public function check_sign_in( $error, $user, $item, $password ): void {
		if ( ! $error instanceof \WP_Error || ! is_array( $item ) || ! self::is_connect_claude( $item ) ) {
			return;
		}
		$enabled = Abilities_Registrar::enabled();
		$rest    = self::$rest_request_for_tests ?? ( defined( 'REST_REQUEST' ) && REST_REQUEST );
		if ( ! self::refuses( $item, $enabled, $rest ) ) {
			return;
		}
		if ( ! $enabled ) {
			$error->add(
				'wcabe_g2_agent_password_off',
				__( 'AI agents are turned off in Bulk Edit → Settings, so this password from Connect Claude doesn’t sign in.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				[ 'status' => 401 ]
			);
			return;
		}
		$error->add(
			'wcabe_g2_agent_password_scope',
			__( 'This password from Connect Claude only works for Bulk Edit’s AI agent tools.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
			[ 'status' => 401 ]
		);
	}

	/**
	 * `application_password_did_authenticate`: remember a Connect Claude item.
	 *
	 * @param \WP_User $user The user.
	 * @param array    $item The password item.
	 */
	public function remember( $user, $item ): void {
		self::$item = is_array( $item ) && self::is_connect_claude( $item ) ? $item : null;
	}

	/**
	 * `rest_pre_dispatch`: a Connect Claude password reaches only the MCP route.
	 *
	 * @param mixed            $result  An earlier callback's answer (replaced on a refusal).
	 * @param \WP_REST_Server  $server  Server.
	 * @param \WP_REST_Request $request Request.
	 * @return mixed
	 */
	public function check_route( $result, $server, $request ) {
		if ( ! $request instanceof \WP_REST_Request || null === self::authenticated_item() ) {
			return $result;
		}
		if ( self::is_mcp_route( (string) $request->get_route() ) ) {
			return $result;
		}
		return new \WP_Error(
			'wcabe_g2_agent_password_scope',
			__( 'This password from Connect Claude only works for Bulk Edit’s AI agent tools.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
			[ 'status' => 403 ]
		);
	}

	/**
	 * The Connect Claude item this request was authenticated with, or null.
	 *
	 * @return array|null
	 */
	private static function authenticated_item(): ?array {
		$uuid = function_exists( 'rest_get_authenticated_app_password' ) ? rest_get_authenticated_app_password() : null;
		if ( null === $uuid ) {
			return null;
		}
		if ( null !== self::$item && ( self::$item['uuid'] ?? '' ) === $uuid ) {
			return self::$item;
		}
		$item = \WP_Application_Passwords::get_user_application_password( get_current_user_id(), $uuid );
		return is_array( $item ) && self::is_connect_claude( $item ) ? $item : null;
	}

	/**
	 * @param array $item Password item.
	 */
	private static function is_connect_claude( array $item ): bool {
		return Agent_Connection_Service::APP_ID === ( $item['app_id'] ?? '' );
	}
}
