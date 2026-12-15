<?php
/**
 * The guard every agent ability callback runs first (#437, design §6.2).
 *
 * Agent_Request::run( $ability, $opts, $input, $callback ):
 *  0. fresh state: a STDIO session is one long-lived WP-CLI process, so the
 *     setting is re-read past any cached copy, and the call is refused when it
 *     is off; `wcabe_g2_agent_request_start` lets Pro clear its own caches;
 *  1. the capability again (`wp_pre_execute_ability` and custom servers can
 *     route around the permission callback);
 *  2. the input size cap;
 *  3. the per-user rate limit;
 *  4. memory and time limits, as the bulk-job routes raise them;
 *  5. the callback, with query failures mapped to plain messages (never the
 *     database's own text) and anything else to one generic message;
 *  6. the call log, in a `finally`.
 *
 * A WP_Error's message must be complete on its own: the MCP Adapter passes the
 * message only, never `data`.
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\Abilities;

use WCABE_G2\Helpers\Permission_Helper;
use WCABE_G2\REST\Products_Controller;
use WCABE_G2\REST\Raises_Resource_Limits;
use WCABE_G2\Services\Bulk_Field_Registry;
use WCABE_G2\Services\Filter_Match_Exception;
use WCABE_G2\Services\Page_Too_Large_Exception;
use WCABE_G2\Services\Query_Failed_Exception;
use WCABE_G2\Services\Query_Timeout_Exception;

defined( 'ABSPATH' ) || exit;

class Agent_Request {

	use Raises_Resource_Limits;

	/** Largest accepted input, as JSON. */
	public const MAX_INPUT_BYTES = 65536;

	/**
	 * The entry the running call will log, so a callback can add to it.
	 *
	 * @var array<string, mixed>|null
	 */
	private static $entry = null;

	/**
	 * Run an ability callback behind the guard.
	 *
	 * @param string               $ability  The ability's slug, e.g. `find-products`.
	 * @param array<string, mixed> $opts     `bucket` (?string: rate-limit bucket, null for none, e.g. a
	 *                                       continuation) and `write` (bool: log every call, not only refusals).
	 * @param mixed                $input    The ability input.
	 * @param callable             $callback Receives $input; returns the result or a WP_Error.
	 * @return mixed The callback's result, or a WP_Error.
	 */
	public static function run( string $ability, array $opts, $input, callable $callback ) {
		return ( new static() )->handle( $ability, $opts, $input, $callback );
	}

	/**
	 * Add counts, a job id, an operation id or an error text to the running call's log entry.
	 * `write => true` logs a call that was run with `write: false` (Pro's apply-edit:
	 * a call that starts or finishes an edit, not one that only follows it).
	 *
	 * @param array<string, mixed> $data Keys Agent_Log::record() keeps, and `write`.
	 */
	public static function note( array $data ): void {
		if ( null === self::$entry ) {
			return;
		}
		if ( isset( $data['counts'] ) && is_array( $data['counts'] ) ) {
			self::$entry['counts'] = array_merge( self::$entry['counts'] ?? [], $data['counts'] );
			unset( $data['counts'] );
		}
		self::$entry = array_merge( self::$entry, $data );
	}

	/**
	 * How a call gets fresh state, by where it runs.
	 *
	 * @param bool $is_cli             Running under WP-CLI (a STDIO session).
	 * @param bool $ext_object_cache   An external object cache is in use.
	 * @return string 'none' (a web request starts fresh), 'flush_runtime' or 'delete_keys'.
	 */
	public static function refresh_strategy( bool $is_cli, bool $ext_object_cache ): string {
		if ( ! $is_cli ) {
			return 'none';
		}
		return $ext_object_cache ? 'delete_keys' : 'flush_runtime';
	}

	/**
	 * @param string               $ability  See run().
	 * @param array<string, mixed> $opts     See run().
	 * @param mixed                $input    See run().
	 * @param callable             $callback See run().
	 * @return mixed
	 */
	protected function handle( string $ability, array $opts, $input, callable $callback ) {
		$previous    = self::$entry;
		self::$entry = [
			'ability' => $ability,
			'outcome' => '',
		];
		$write       = ! empty( $opts['write'] );
		$result      = null;

		try {
			$result = $this->guard( $ability, $opts, $input );
			if ( null === $result ) {
				$this->raise_limits();
				$result = $this->call( $callback, $input );
			}
			return $result;
		} finally {
			$this->log( $ability, $write, $result );
			self::$entry = $previous;
		}
	}

	/**
	 * Steps 0–3.
	 *
	 * @param string               $ability The ability's slug.
	 * @param array<string, mixed> $opts    See run().
	 * @param mixed                $input   The input.
	 * @return \WP_Error|null A refusal, or null to go on.
	 */
	protected function guard( string $ability, array $opts, $input ): ?\WP_Error {
		$this->refresh_state();
		if ( ! Abilities_Registrar::enabled() ) {
			return new \WP_Error(
				'wcabe_g2_agent_disabled',
				__( 'AI agent access is turned off for this store. The store owner can turn it on in Bulk Edit → Settings.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				[ 'status' => 403 ]
			);
		}

		/**
		 * Fires at the start of every agent ability call, after the setting check
		 * (#437). Pro clears its per-request caches here, which a long-lived STDIO
		 * session would otherwise keep.
		 *
		 * @param string $ability The ability's slug.
		 */
		do_action( 'wcabe_g2_agent_request_start', $ability );

		if ( ! Permission_Helper::can_manage() ) {
			return new \WP_Error(
				'wcabe_g2_agent_forbidden',
				__( "This WordPress user can't manage products. Use a user with the Shop manager or Administrator role.", 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				[ 'status' => 403 ]
			);
		}

		$json = wp_json_encode( $input );
		if ( false === $json || strlen( $json ) > self::MAX_INPUT_BYTES ) {
			return new \WP_Error(
				'wcabe_g2_agent_input_too_large',
				false === $json
					? __( 'This request could not be read. Send plain text in UTF-8.', 'wpmelon-advanced-bulk-edit-for-woocommerce' )
					/* translators: %d: the size limit in kilobytes */
					: sprintf( __( 'This request is too large. Keep it under %d KB: fewer product IDs or shorter values.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), (int) ( self::MAX_INPUT_BYTES / 1024 ) ),
				[ 'status' => 400 ]
			);
		}

		$bucket = $opts['bucket'] ?? null;
		if ( is_string( $bucket ) && '' !== $bucket ) {
			$wait = Agent_Rate_Limiter::hit( get_current_user_id(), $bucket );
			if ( null !== $wait ) {
				return self::rate_limited_error( $wait );
			}
		}

		return null;
	}

	/**
	 * The refusal for a full rate-limit bucket. Public for abilities that know
	 * only inside their callback whether a call counts (Pro's apply-edit counts
	 * starts, not continuations); the log counts it instead of recording it.
	 *
	 * @param int $wait Seconds until the bucket's window resets.
	 * @return \WP_Error
	 */
	public static function rate_limited_error( int $wait ): \WP_Error {
		return new \WP_Error(
			'wcabe_g2_agent_rate_limited',
			/* translators: %d: seconds to wait */
			sprintf( _n( 'Too many requests. Try again in %d second.', 'Too many requests. Try again in %d seconds.', $wait, 'wpmelon-advanced-bulk-edit-for-woocommerce' ), $wait ),
			[ 'status' => 429 ]
		);
	}

	/**
	 * Step 0's cache refresh. In a long-lived process the current user is
	 * loaded again too, so a role changed meanwhile applies at once.
	 */
	protected function refresh_state(): void {
		$strategy = $this->strategy();
		if ( 'none' === $strategy ) {
			return;
		}
		if ( 'flush_runtime' === $strategy && function_exists( 'wp_cache_flush_runtime' ) ) {
			wp_cache_flush_runtime();
		} elseif ( 'delete_keys' === $strategy ) {
			// The shared cache stays coherent for other keys; this process's copy
			// of the setting is what may be stale.
			wp_cache_delete( 'wcabe_g2_settings', 'options' );
		}

		$user_id = get_current_user_id();
		if ( $user_id > 0 ) {
			clean_user_cache( $user_id );
			$GLOBALS['current_user'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- wp_set_current_user() returns the cached object for the same id otherwise.
			wp_set_current_user( $user_id );
		}
	}

	/**
	 * Where this call runs, as refresh_strategy() reads it. A test seam.
	 *
	 * @return string
	 */
	protected function strategy(): string {
		return self::refresh_strategy( defined( 'WP_CLI' ) && WP_CLI, (bool) wp_using_ext_object_cache() );
	}

	/**
	 * Step 4. A test seam: the request-path tests override it to a no-op, so
	 * they never change the shared PHPUnit process's limits.
	 */
	protected function raise_limits(): void {
		$this->raise_resource_limits();
	}

	/**
	 * Step 5.
	 *
	 * @param callable $callback The callback.
	 * @param mixed    $input    The input.
	 * @return mixed
	 */
	protected function call( callable $callback, $input ) {
		try {
			return $callback( $input );
		} catch ( Page_Too_Large_Exception $e ) {
			// Before the query exceptions: query_error() would call it a lost query scope.
			return self::without_detail( Products_Controller::page_too_large_error( $e, false ) );
		} catch ( Filter_Match_Exception | Query_Timeout_Exception | Query_Failed_Exception $e ) {
			return self::without_detail( Products_Controller::query_error( $e ) );
		} catch ( \Throwable $e ) {
			self::note( [ 'error' => get_class( $e ) . ': ' . $e->getMessage() ] );
			return new \WP_Error(
				'wcabe_g2_agent_failed',
				__( "Something went wrong on the store's side. Try again; if it keeps happening, ask the store owner to check the site's error log.", 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				[ 'status' => 500 ]
			);
		}
	}

	/**
	 * A WP_Error with its code, message and status only: no database text.
	 *
	 * @param \WP_Error $error The error.
	 * @return \WP_Error
	 */
	public static function without_detail( \WP_Error $error ): \WP_Error {
		$data   = $error->get_error_data();
		$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 500;
		return new \WP_Error( $error->get_error_code(), $error->get_error_message(), [ 'status' => $status ] );
	}

	/**
	 * Step 6.
	 *
	 * @param string $ability The ability's slug.
	 * @param bool   $write   Whether the ability writes.
	 * @param mixed  $result  The result.
	 */
	protected function log( string $ability, bool $write, $result ): void {
		$entry = self::$entry ?? [ 'ability' => $ability ];
		$write = $write || ! empty( $entry['write'] );
		if ( is_wp_error( $result ) ) {
			$entry['outcome'] = $result->get_error_code();
		} elseif ( is_array( $result ) && in_array( $result['status'] ?? null, [ 'needs_changes', 'failed' ], true ) ) {
			// `failed`: an edit that stopped (Pro's apply-edit), not a refused call.
			$entry['outcome'] = $result['status'];
		} else {
			$entry['outcome'] = 'ok';
		}

		if ( empty( $entry['summary'] ) ) {
			$entry['summary'] = self::fallback_summary( $result );
		}

		if ( 'wcabe_g2_agent_rate_limited' === $entry['outcome'] ) {
			// Counted, not logged: an agent retrying after a refusal would otherwise
			// push the edits out of the 100-entry log.
			Agent_Log::count_read( 'rate-limited-' . $ability );
		} elseif ( $write || 'ok' !== $entry['outcome'] ) {
			Agent_Log::record( $entry );
		} else {
			Agent_Log::count_read( $ability );
		}
	}

	/**
	 * The activity line of a call whose ability gave none (#441). Built from our
	 * own codes and keys only, never from text the agent sent (design S12): a
	 * refusal reads its error code in plain words, a needs-changes answer the
	 * keys of its problems, each a known filter, field or input name or
	 * "unknown field".
	 *
	 * @param mixed $result The result.
	 * @return string
	 */
	protected static function fallback_summary( $result ): string {
		if ( is_wp_error( $result ) ) {
			return self::refusal_summary( (string) $result->get_error_code() );
		}
		if ( ! is_array( $result ) || 'needs_changes' !== ( $result['status'] ?? null ) ) {
			return '';
		}
		$known = self::known_keys();
		$names = [];
		foreach ( is_array( $result['problems'] ?? null ) ? $result['problems'] : [] as $problem ) {
			$key  = is_array( $problem ) && is_string( $problem['key'] ?? null ) ? $problem['key'] : '';
			$base = (string) preg_replace( '/[\[.].*$/s', '', $key );
			$name = '' !== $base && isset( $known[ $base ] ) ? $base : __( 'unknown field', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
			$names[ $name ] = true;
		}
		if ( [] === $names ) {
			return __( 'The request needs changes.', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
		}
		/* translators: %s: comma-separated names of the inputs to change, e.g. "category, operations" */
		return sprintf( __( 'Needs changes: %s.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), implode( ', ', array_slice( array_keys( $names ), 0, 5 ) ) );
	}

	/**
	 * A refusal's activity line from its error code: plain words for the
	 * guard's own codes, the code's words otherwise (codes are ours).
	 *
	 * @param string $code The WP_Error code.
	 * @return string
	 */
	protected static function refusal_summary( string $code ): string {
		switch ( $code ) {
			case 'wcabe_g2_agent_disabled':
				return __( 'Refused: AI agent access is turned off.', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
			case 'wcabe_g2_agent_forbidden':
				return __( "Refused: this user can't manage products.", 'wpmelon-advanced-bulk-edit-for-woocommerce' );
			case 'wcabe_g2_agent_input_too_large':
				return __( 'Refused: the request was too large.', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
			case 'wcabe_g2_agent_failed':
				return __( "Failed: an error on the store's side.", 'wpmelon-advanced-bulk-edit-for-woocommerce' );
		}
		$words = trim( str_replace( '_', ' ', (string) preg_replace( '/^(wcabe_g2_agent_|wcabe_g2_)/', '', sanitize_key( $code ) ) ) );
		/* translators: %s: the refusal's code in words, e.g. "token invalid" */
		return '' === $words ? __( 'Refused.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ) : sprintf( __( 'Refused (%s).', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), $words );
	}

	/**
	 * The names an activity line may show: the agent filter args, the bulk
	 * fields and the abilities' own input names.
	 *
	 * @return array<string, true>
	 */
	protected static function known_keys(): array {
		$keys = array_fill_keys( [ 'filters', 'product_ids', 'operations', 'include_variations', 'orderby', 'sort_dir', 'fields', 'sample_size', 'preview_token', 'operation_id', 'values_for', 'search', 'top', 'wait_seconds', 'dry_run' ], true );
		foreach ( array_keys( Agent_Filter_Input::accepted_args() ) as $arg ) {
			$keys[ (string) $arg ] = true;
		}
		foreach ( array_keys( ( new Bulk_Field_Registry() )->supported_operations() ) as $field ) {
			$keys[ (string) $field ] = true;
		}
		return $keys;
	}
}
