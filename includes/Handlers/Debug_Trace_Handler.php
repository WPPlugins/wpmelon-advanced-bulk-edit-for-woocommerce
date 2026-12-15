<?php
/**
 * Appends server resource usage metrics to WCABE G2 REST responses
 * when debug tracing is enabled in plugin settings.
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\Handlers;

use WCABE_G2\REST\Settings_Controller;

defined( 'ABSPATH' ) || exit;

class Debug_Trace_Handler {

	/** @var float|null */
	private ?float $start_time = null;

	/** @var int|null */
	private ?int $start_queries = null;

	/** @var int|null */
	private ?int $start_memory = null;

	public function __construct() {
		add_filter( 'rest_pre_dispatch', [ $this, 'before_dispatch' ], 10, 3 );
		add_filter( 'rest_post_dispatch', [ $this, 'after_dispatch' ], 999, 3 );
	}

	/**
	 * Capture baseline metrics before the controller runs.
	 *
	 * @param mixed            $result  Response to short-circuit with, or null.
	 * @param \WP_REST_Server  $server  Server instance.
	 * @param \WP_REST_Request $request Request.
	 * @return mixed Unchanged $result (null = continue normal dispatch).
	 */
	public function before_dispatch( $result, \WP_REST_Server $server, \WP_REST_Request $request ) {
		if ( ! $this->is_our_route( $request ) ) {
			return $result;
		}

		if ( ! Settings_Controller::get( 'debug_tracing' ) ) {
			return $result;
		}

		global $wpdb;

		$this->start_time    = microtime( true );
		$this->start_queries = $wpdb->num_queries;
		$this->start_memory  = memory_get_usage( true );

		return $result;
	}

	/**
	 * Append _trace to the response data.
	 *
	 * Priority 999 ensures this runs after all other filters have finalized
	 * the response data.
	 *
	 * @param \WP_REST_Response $result  Response.
	 * @param \WP_REST_Server   $server  Server instance.
	 * @param \WP_REST_Request  $request Request.
	 * @return \WP_REST_Response
	 */
	public function after_dispatch( \WP_REST_Response $result, \WP_REST_Server $server, \WP_REST_Request $request ): \WP_REST_Response {
		if ( null === $this->start_time ) {
			return $result;
		}

		global $wpdb;

		$elapsed_ms   = round( ( microtime( true ) - $this->start_time ) * 1000, 1 );
		$queries      = $wpdb->num_queries - $this->start_queries;
		$peak_memory  = memory_get_peak_usage( true );
		$delta_memory = memory_get_usage( true ) - $this->start_memory;

		$trace = [
			'time_ms'         => $elapsed_ms,
			'peak_memory_mb'  => round( $peak_memory / 1048576, 1 ),
			'delta_memory_mb' => round( $delta_memory / 1048576, 1 ),
			'queries'         => $queries,
			'route'           => $request->get_route(),
		];

		$data = $result->get_data();
		// Only inject into associative arrays (object responses).
		// Numeric arrays (e.g. variations list) are skipped to preserve JSON array encoding.
		if ( is_array( $data ) && ! wp_is_numeric_array( $data ) ) {
			$data['_trace'] = $trace;
			$result->set_data( $data );
		}

		// Reset for next request (unlikely in a single page load, but defensive).
		$this->start_time    = null;
		$this->start_queries = null;
		$this->start_memory  = null;

		return $result;
	}

	/**
	 * Check if the request targets our REST namespace.
	 */
	private function is_our_route( \WP_REST_Request $request ): bool {
		$route = $request->get_route();
		// Not our MCP server's route (#437): a `_trace` key in a JSON-RPC body
		// would break strict MCP clients.
		if ( 0 === strpos( $route, \WCABE_G2\Abilities\Abilities_Registrar::route() ) ) {
			return false;
		}
		return strncmp( $route, '/wcabe/g2/', 10 ) === 0;
	}
}
