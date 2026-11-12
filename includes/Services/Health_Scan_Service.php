<?php
/**
 * Catalog Health scan.
 *
 * @package WCABE_G2\Services
 */

namespace WCABE_G2\Services;

defined( 'ABSPATH' ) || exit;

/**
 * Counts the Catalog Health checks and keeps the results (#368; design §5.7).
 *
 * One check per call: the screen drives the scan one request per check, so the
 * counts arrive as they finish and a slow check cannot take the others down.
 * Each count runs under a statement timeout; a check that runs out is `slow`, a
 * failed read is `error`, and neither is ever stored as 0.
 *
 * Results live in two site options (autoload off): the last row per check and
 * the muted check ids. Two requests may scan at once, so every write is a
 * read-modify-write under a named lock.
 */
class Health_Scan_Service {

	public const OPTION_SCAN  = 'wcabe_g2_health_scan';
	public const OPTION_MUTED = 'wcabe_g2_health_muted';

	/** Stored shape version of OPTION_SCAN. */
	private const VERSION = 1;

	/** Default statement budget per count, in milliseconds. */
	public const DEFAULT_BUDGET_MS = 20000;

	private Product_Service $products;

	public function __construct( ?Product_Service $products = null ) {
		$this->products = $products ?? new Product_Service();
	}

	/**
	 * The statement budget per count.
	 */
	public static function budget_ms(): int {
		/**
		 * Filter the statement timeout of each Catalog Health count, in milliseconds.
		 * A count that runs out is shown as "too slow to count", never as 0.
		 *
		 * @param int $ms Default 20000.
		 */
		return max( 0, (int) apply_filters( 'wcabe_g2_health_check_budget_ms', self::DEFAULT_BUDGET_MS ) );
	}

	/**
	 * Count one check and store the result.
	 *
	 * @param string $id Check id.
	 * @return array<string, mixed>|null The stored row, or null for an unknown id.
	 */
	public function scan_check( string $id ): ?array {
		$check = Health_Check_Registry::get( $id );
		if ( null === $check ) {
			return null;
		}
		$row = $this->compute( $check );
		$this->store_row( $id, $row );

		/**
		 * Fires after a check was counted and its result stored (#373): Pro's
		 * score trend follows every count. A listener's throw is contained, so a
		 * stored result is never reported as failed.
		 *
		 * @param string               $id  The check id.
		 * @param array<string, mixed> $row The stored result.
		 */
		try {
			do_action( 'wcabe_g2_health_check_scanned', $id, $row );
		} catch ( \Throwable $e ) {
			// Contained (see above).
			unset( $e );
		}
		return $row;
	}

	/**
	 * Count one check without storing it.
	 *
	 * @param array<string, mixed> $check A registry entry.
	 * @return array{status: string, count: int|null, variations: int|null, population: int|null, ms: int, scanned_at: int}
	 */
	public function compute( array $check ): array {
		$started = hrtime( true );
		$row     = [
			'status'     => 'ok',
			'count'      => null,
			'variations' => null,
			'population' => null,
			'ms'         => 0,
			'scanned_at' => time(),
		];
		$finish  = static function ( array $row ) use ( $started ): array {
			$row['ms'] = (int) round( ( hrtime( true ) - $started ) / 1e6 );
			return $row;
		};

		if ( ! Health_Check_Registry::applies( $check ) ) {
			$row['status'] = 'na';
			return $finish( $row );
		}

		// One budget for the check's three statements (population, count,
		// variations), so a request stays within proxy timeouts; each statement
		// gets what is left, and at least a second.
		$budget    = self::budget_ms();
		$remaining = static function () use ( $budget, $started ): int {
			if ( $budget <= 0 ) {
				return 0;
			}
			return max( 1000, $budget - (int) ( ( hrtime( true ) - $started ) / 1e6 ) );
		};
		$status_of = static fn( array $result ): string => 'timeout' === $result['error'] ? 'slow' : 'error';

		try {
			// Counted through the products query, like the count itself, so both
			// narrow the same way (language, visibility).
			$population = $this->products->count_products(
				[
					'health_population' => (string) $check['population'],
					'status'            => [ 'publish' ],
				],
				false,
				$remaining()
			);
			if ( null !== $population['error'] ) {
				$row['status'] = $status_of( $population );
				return $finish( $row );
			}
			$row['population'] = (int) $population['count'];
			if ( 0 === $row['population'] ) {
				$row['status'] = 'na';
				return $finish( $row );
			}

			$filters = [
				'health_check' => (string) $check['id'],
				'status'       => [ 'publish' ],
			];
			$count   = $this->products->count_products( $filters, true, $remaining() );
			if ( null !== $count['error'] ) {
				$row['status'] = $status_of( $count );
				return $finish( $row );
			}

			if ( isset( $check['child'] ) ) {
				$variations = $this->products->count_health_variation_rows( (string) $check['id'], $filters, $remaining() );
				if ( null !== $variations['error'] ) {
					$row['status'] = $status_of( $variations );
					return $finish( $row );
				}
				$row['variations'] = (int) $variations['count'];
			}
			$row['count'] = (int) $count['count'];
		} catch ( \RuntimeException $e ) {
			// An extension predicate that cannot run, or a products query a plugin
			// rebuilt: an error for this check, never a zero.
			$row['status']     = 'error';
			$row['count']      = null;
			$row['variations'] = null;
		}

		return $finish( $row );
	}

	/**
	 * The stored rows, keyed by check id (unregistered ids included).
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function stored_rows(): array {
		$stored = get_option( self::OPTION_SCAN, [] );
		if ( ! is_array( $stored ) || ( $stored['version'] ?? null ) !== self::VERSION || ! is_array( $stored['checks'] ?? null ) ) {
			return [];
		}
		return array_filter( $stored['checks'], 'is_array' );
	}

	/**
	 * The muted check ids.
	 *
	 * @return string[]
	 */
	public static function muted(): array {
		$muted = get_option( self::OPTION_MUTED, [] );
		return is_array( $muted ) ? array_values( array_filter( $muted, 'is_string' ) ) : [];
	}

	/**
	 * Mute or unmute a check.
	 *
	 * @return string[] The muted ids after the change.
	 */
	public function set_muted( string $id, bool $muted ): array {
		return self::locked(
			static function () use ( $id, $muted ): array {
				self::forget_cached( self::OPTION_MUTED );
				$ids = array_values( array_diff( self::muted(), [ $id ] ) );
				if ( $muted ) {
					$ids[] = $id;
				}
				update_option( self::OPTION_MUTED, $ids, false );
				return $ids;
			}
		);
	}

	/**
	 * Every registered check with its stored row and muted flag, in registry
	 * order: the score's input and the screen's list.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function checks_with_results(): array {
		$rows  = self::stored_rows();
		$muted = self::muted();
		$list  = [];
		foreach ( Health_Check_Registry::all() as $id => $check ) {
			$row    = $rows[ $id ] ?? null;
			$list[] = [
				'id'          => $id,
				'label'       => $check['label'],
				'description' => $check['description'],
				'severity'    => $check['severity'],
				'pack'        => $check['pack'],
				'rows'        => $check['rows'],
				'population'  => $check['population'],
				'tag'         => isset( $check['tag'] ) && is_string( $check['tag'] ) ? $check['tag'] : null,
				'muted'       => in_array( $id, $muted, true ),
				'result'      => $row,
			];
		}
		return $list;
	}

	/**
	 * The score inputs of checks_with_results(): severity, pack, muted and the result.
	 *
	 * @param array<int, array<string, mixed>> $checks
	 * @return array<int, array<string, mixed>>
	 */
	public static function score_inputs( array $checks ): array {
		return array_map(
			static fn( array $c ): array => [
				'severity'   => $c['severity'],
				'pack'       => $c['pack'],
				'muted'      => $c['muted'],
				'status'     => $c['result']['status'] ?? null,
				'count'      => $c['result']['count'] ?? null,
				'population' => $c['result']['population'] ?? null,
			],
			$checks
		);
	}

	/**
	 * The Catalog score of the stored scan.
	 *
	 * @return array<string, mixed>
	 */
	public static function score(): array {
		return Health_Score::compute( self::score_inputs( self::checks_with_results() ), 'core' );
	}

	/**
	 * Named extra scores beside the Catalog score (#372): the screen shows them
	 * next to it and the Dashboard widget lists them. Free has none.
	 *
	 * Each entry passes only when it has a non-empty `label` and Health_Score's
	 * shape (`score` an int or null, `band` a string or null, `counted`,
	 * `considered`, `capped`); anything else is dropped. Empty, it reaches the
	 * client as a JSON list, which reads like an empty map.
	 *
	 * @param array<int, array<string, mixed>> $checks Health_Scan_Service::checks_with_results().
	 * @return array<string, array<string, mixed>>
	 */
	public static function extra_scores( array $checks ): array {
		/**
		 * Filter the named extra Catalog Health scores (Pro's Feed readiness).
		 *
		 * @param array<string, array> $scores Name => `{ label, score, band, counted, considered, capped }`,
		 *                                     typically Health_Score::compute() over a set of checks plus a label.
		 * @param array<int, array>    $checks Every check with its stored result and muted flag.
		 */
		$scores = apply_filters( 'wcabe_g2_health_scores', [], $checks );
		$clean  = [];
		if ( ! is_array( $scores ) ) {
			return $clean;
		}
		foreach ( $scores as $name => $entry ) {
			if ( ! is_string( $name ) || '' === $name || ! is_array( $entry ) || ! is_string( $entry['label'] ?? null ) || '' === $entry['label'] ) {
				continue;
			}
			$score = $entry['score'] ?? null;
			$band  = $entry['band'] ?? null;
			if ( ( null !== $score && ! is_int( $score ) ) || ( null !== $band && ! is_string( $band ) ) ) {
				continue;
			}
			$clean[ $name ] = [
				'label'      => $entry['label'],
				'score'      => $score,
				'band'       => $band,
				'counted'    => (int) ( $entry['counted'] ?? 0 ),
				'considered' => (int) ( $entry['considered'] ?? 0 ),
				'capped'     => ! empty( $entry['capped'] ),
			];
		}
		return $clean;
	}

	/**
	 * Store one row (read-modify-write under the lock).
	 *
	 * @param array<string, mixed> $row
	 */
	private function store_row( string $id, array $row ): void {
		self::locked(
			static function () use ( $id, $row ): void {
				self::forget_cached( self::OPTION_SCAN );
				$checks        = self::stored_rows();
				$checks[ $id ] = $row;
				update_option(
					self::OPTION_SCAN,
					[
						'version' => self::VERSION,
						'checks'  => $checks,
					],
					false
				);
			}
		);
	}

	/**
	 * Drop an option from the object cache (and from the "no such option" list),
	 * so a read under the lock sees what another request just wrote.
	 */
	private static function forget_cached( string $option ): void {
		wp_cache_delete( $option, 'options' );
		$notoptions = wp_cache_get( 'notoptions', 'options' );
		if ( is_array( $notoptions ) && isset( $notoptions[ $option ] ) ) {
			unset( $notoptions[ $option ] );
			wp_cache_set( 'notoptions', $notoptions, 'options' );
		}
	}

	/**
	 * Run $fn under a named lock for this site's health options. A lock that
	 * cannot be taken in 5 s still runs $fn: losing a concurrent row is better
	 * than refusing to record a scan.
	 *
	 * @template T
	 * @param callable(): T $fn
	 * @return T
	 */
	private static function locked( callable $fn ) {
		global $wpdb;
		// Named locks are server-wide and at most 64 characters: the site's table
		// prefix, hashed, keeps sites on one server apart within the limit.
		$name  = 'wcabe_g2_health_' . substr( md5( $wpdb->prefix . DB_NAME ), 0, 16 );
		$rows  = Product_Service::run_chunk_query( $wpdb->prepare( 'SELECT GET_LOCK( %s, 5 ) AS wcabe_lock', $name ), 'Could not take the Catalog Health lock.' );
		$taken = null !== $rows && 1 === (int) ( $rows[0]->wcabe_lock ?? 0 );
		try {
			return $fn();
		} finally {
			if ( $taken ) {
				Product_Service::run_chunk_query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s ) AS wcabe_lock', $name ), 'Could not release the Catalog Health lock.' );
			}
		}
	}
}
