<?php
/**
 * Turns an out-of-memory fatal on the products page into a page-too-large error.
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\Handlers;

defined( 'ABSPATH' ) || exit;

/**
 * The backstop behind Page_Memory_Budget (#390).
 *
 * The budget stops a page build between chunks; it cannot stop one chunk that
 * alone exhausts memory (a single family of thousands of variations), nor the
 * final JSON encode. Those end in a PHP fatal, which WordPress's fatal-error
 * handler answers on a REST request with `500 internal_server_error` and its HTML
 * "critical error" message — the grid could only say "Failed to load products".
 *
 * Products_Controller::get_items() arms this handler for the rest of its request
 * (the JSON encode runs after get_items() returns, so it is never disarmed). On an
 * "Allowed memory size … exhausted" E_ERROR only, the default error template's
 * filters change the error code to `wcabe_g2_page_too_large` (`_wp_die_process_input()`
 * keeps a non-empty `code` arg over the WP_Error's own) and the message to the
 * plain one the controller translated when arming — never at fatal time, when
 * nothing may be loaded. The status stays 500. Every other fatal is left alone.
 *
 * Scope: once armed, ANY later out-of-memory fatal in the same PHP request gets
 * this message — including one in another route of a REST batch request, or in
 * code that runs after an internal rest_do_request() to the products route.
 * Accepted: the products route is the request's heaviest work by far.
 *
 * Not involved when WordPress's handler is off (WP_DISABLE_FATAL_ERROR_HANDLER) or
 * replaced by a php-error.php drop-in, nor for a client that sends no JSON Accept
 * or Content-Type header (WordPress then renders its HTML template, with this
 * message, as a 500); the grid then shows its generic message.
 */
class Page_Memory_Fatal_Handler {

	public const ERROR_CODE = 'wcabe_g2_page_too_large';

	/** The plain message, translated when armed. */
	private static string $message = '';

	/**
	 * Arm the handler for the rest of this request. Arming again only replaces the
	 * message; the filters are added once.
	 *
	 * @param string $message Plain, already translated message.
	 */
	public static function arm( string $message ): void {
		self::$message = $message;

		if ( false === has_filter( 'wp_php_error_message', [ self::class, 'filter_message' ] ) ) {
			add_filter( 'wp_php_error_message', [ self::class, 'filter_message' ], 10, 2 );
		}
		if ( false === has_filter( 'wp_php_error_args', [ self::class, 'filter_args' ] ) ) {
			add_filter( 'wp_php_error_args', [ self::class, 'filter_args' ], 10, 2 );
		}
	}

	/**
	 * @param string $message HTML message of the default error template.
	 * @param mixed  $error   error_get_last().
	 * @return string
	 */
	public static function filter_message( $message, $error ) {
		if ( ! self::is_out_of_memory( $error ) || '' === self::$message ) {
			return $message;
		}
		return self::$message;
	}

	/**
	 * @param array $args  wp_die() args of the default error template.
	 * @param mixed $error error_get_last().
	 * @return array
	 */
	public static function filter_args( $args, $error ) {
		if ( ! self::is_out_of_memory( $error ) || ! is_array( $args ) ) {
			return $args;
		}
		$args['code'] = self::ERROR_CODE;
		return $args;
	}

	/**
	 * @param mixed $error error_get_last().
	 */
	private static function is_out_of_memory( $error ): bool {
		return is_array( $error )
			&& isset( $error['type'], $error['message'] )
			&& E_ERROR === (int) $error['type']
			&& 0 === strpos( (string) $error['message'], 'Allowed memory size of' );
	}
}
