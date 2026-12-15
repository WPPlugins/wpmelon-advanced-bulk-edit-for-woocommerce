<?php
/**
 * Per-user rate limits for agent abilities (#437, design §6.1–6.2).
 *
 * Fixed windows in transients. Best effort: a window is read, then written,
 * so a few parallel calls can pass the limit. The MCP Adapter has no rate
 * limiting of its own, and `wp_pre_execute_ability` exists only from 7.1.
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\Abilities;

defined( 'ABSPATH' ) || exit;

class Agent_Rate_Limiter {

	/** Default buckets: name => [ calls, window seconds ]. */
	public const DEFAULT_BUCKETS = [
		'read'    => [ 60, 60 ],
		'preview' => [ 20, 600 ],
		'apply'   => [ 10, 3600 ],
		'undo'    => [ 10, 3600 ],
	];

	public const TRANSIENT_PREFIX = 'wcabe_g2_agent_rl_';

	/**
	 * Count one call against a bucket.
	 *
	 * @param int    $user_id The caller.
	 * @param string $bucket  Bucket name.
	 * @param int    $now     Current Unix time (a test seam).
	 * @return int|null Seconds until the window resets when the limit is reached, else null.
	 */
	public static function hit( int $user_id, string $bucket, ?int $now = null ): ?int {
		$buckets = self::buckets();
		if ( ! isset( $buckets[ $bucket ] ) ) {
			_doing_it_wrong( __METHOD__, esc_html( sprintf( 'Unknown agent rate-limit bucket "%s".', $bucket ) ), '1.8.0' );
			return null;
		}

		[ $limit, $window ] = $buckets[ $bucket ];
		$now                = $now ?? time();
		$index              = intdiv( $now, $window );
		$key                = self::TRANSIENT_PREFIX . $user_id . '_' . $bucket . '_' . $index;
		$count              = (int) get_transient( $key );

		if ( $count >= $limit ) {
			return max( 1, ( $index + 1 ) * $window - $now );
		}

		set_transient( $key, $count + 1, $window );
		return null;
	}

	/**
	 * The buckets after `wcabe_g2_agent_rate_limits`. Malformed entries keep the default.
	 *
	 * @return array<string, array{0: int, 1: int}>
	 */
	public static function buckets(): array {
		/**
		 * Filter the agent rate limits (#437): bucket => [ calls, window seconds ].
		 *
		 * @param array<string, array{0: int, 1: int}> $buckets
		 */
		$filtered = apply_filters( 'wcabe_g2_agent_rate_limits', self::DEFAULT_BUCKETS );
		$buckets  = self::DEFAULT_BUCKETS;
		if ( ! is_array( $filtered ) ) {
			return $buckets;
		}
		foreach ( $filtered as $name => $pair ) {
			if ( is_string( $name ) && is_array( $pair ) && isset( $pair[0], $pair[1] ) && (int) $pair[0] > 0 && (int) $pair[1] > 0 ) {
				$buckets[ $name ] = [ (int) $pair[0], (int) $pair[1] ];
			}
		}
		return $buckets;
	}
}
