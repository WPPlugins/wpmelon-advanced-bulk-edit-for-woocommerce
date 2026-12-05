<?php
/**
 * Memory budget of the grid page build.
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\Helpers;

use WCABE_G2\Services\Page_Too_Large_Exception;

defined( 'ABSPATH' ) || exit;

/**
 * Decides, between the chunks of a grid page (#390), whether the next chunk still
 * fits in PHP's memory limit, so a page too large for the server stops with a
 * Page_Too_Large_Exception instead of a fatal "Allowed memory size exhausted".
 *
 * Product_Service::get_products() builds the page through stream_rows(): each
 * chunk's hydration is released before the next, and only the formatted rows
 * stay. What the next chunk needs is predicted from what the chunks so far
 * measured, per ROW (chunks are sized by rows per parent, so per-row figures
 * compare like with like):
 *
 * - its transient: the chunk's peak over its starting usage, which includes the
 *   rows it keeps. Only a chunk that raised the request's peak measured it (PHP
 *   8.0 cannot reset the peak, and resetting it would also skew what profilers
 *   report), and the largest such figure wins. Until a chunk raises the peak the
 *   transient is planned as 0: the build is still below a peak this request has
 *   already survived, and a bound from (peak − chunk start) would refuse small
 *   pages whenever something earlier in the request peaked high;
 * - its JSON: measured per chunk (strlen of the encoded rows, record_json()),
 *   never derived from memory use — on an object cache that cannot flush at
 *   runtime the usage also grows with caches that are never released, and a
 *   reserve derived from it would refuse pages that fit.
 *
 * The response is encoded as one string once the page is built, which can
 * briefly hold it twice while it grows, hence JSON_RESERVE_FACTOR on every JSON
 * byte, the rows built so far included.
 *
 * Readings are the allocator's own (memory_get_usage( false )): figures from the
 * real heap size would count the free space a released chunk leaves inside the
 * heap, which the next chunk reuses, and refuse pages that fit. The real size,
 * which memory_limit is enforced on, is checked too: no chunk starts while it is
 * already over the ceiling. CEILING leaves room for that difference and for the
 * request's own work after the page is built.
 *
 * No check runs before the first chunk (nothing is measured yet) or after the
 * last (its JSON was reserved at the check before it). A fatal there is turned
 * into the same error by Handlers\Page_Memory_Fatal_Handler.
 */
class Page_Memory_Budget {

	/** Share of the memory limit a page build may plan to use. */
	public const CEILING = 0.85;

	/** Bytes reserved per byte of JSON: the final encode may briefly hold the string twice. */
	public const JSON_RESERVE_FACTOR = 2;

	private int $limit;

	/** @var callable(): int */
	private $usage;

	/** @var callable(): int */
	private $real_usage;

	/** @var callable(): int */
	private $peak;

	private int $chunk_start = 0;

	private int $chunk_start_peak = 0;

	private int $chunk_start_rows = 0;

	private int $json_bytes = 0;

	/** Largest measured transient per row; 0 until a chunk raised the peak. */
	private float $transient_per_row = 0.0;

	/**
	 * @param int           $limit      Memory limit in bytes, above 0.
	 * @param callable|null $usage      fn(): int — default memory_get_usage().
	 * @param callable|null $real_usage fn(): int — default memory_get_usage( true ).
	 * @param callable|null $peak       fn(): int — default memory_get_peak_usage().
	 */
	public function __construct( int $limit, ?callable $usage = null, ?callable $real_usage = null, ?callable $peak = null ) {
		$this->limit      = max( 1, $limit );
		$this->usage      = $usage ?? static fn(): int => memory_get_usage();
		$this->real_usage = $real_usage ?? static fn(): int => memory_get_usage( true );
		$this->peak       = $peak ?? static fn(): int => memory_get_peak_usage();
	}

	/**
	 * The memory limit a page build stays within, in bytes, or null for no limit.
	 *
	 * PHP's memory_limit, read when the page is built (after the REST controller
	 * raised it). Unlimited (-1) is null.
	 *
	 * @return int|null
	 */
	public static function limit(): ?int {
		$bytes = (int) wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );

		/**
		 * Filters the memory limit the products page build plans within (#390).
		 *
		 * Default: PHP's memory_limit in bytes (-1 when unlimited). The grid page
		 * is built in chunks, and before each chunk the build checks that the
		 * chunk, and the JSON of the whole page, still fit under 85% of this
		 * value; when they do not, the request answers `wcabe_g2_page_too_large`
		 * instead of dying with a PHP fatal. Lower it on a host whose real limit
		 * is below what PHP reports (a container limit, for one). Return 0 or less
		 * to turn the check off.
		 *
		 * @param int $limit Memory limit in bytes.
		 */
		$filtered = apply_filters( 'wcabe_g2_page_memory_limit', $bytes );
		$filtered = is_numeric( $filtered ) ? (int) $filtered : $bytes;

		return $filtered > 0 ? $filtered : null;
	}

	/**
	 * A budget for this request's page build, or null when there is no limit.
	 *
	 * @return self|null
	 */
	public static function for_request(): ?self {
		$limit = self::limit();
		return null === $limit ? null : new self( $limit );
	}

	/**
	 * Whether a chunk needing $next_need more bytes fits: the planned use under
	 * CEILING × $limit, and the real heap size not already over it.
	 *
	 * @param int $limit     Memory limit in bytes.
	 * @param int $used      Allocated now (memory_get_usage()).
	 * @param int $real      Real heap size now (memory_get_usage( true )).
	 * @param int $reserved  Bytes reserved for what is already built (its JSON).
	 * @param int $next_need Bytes the next chunk is predicted to need.
	 * @return bool
	 */
	public static function has_room( int $limit, int $used, int $real, int $reserved, int $next_need ): bool {
		$ceiling = (int) floor( $limit * self::CEILING );
		return $real <= $ceiling && $used + $reserved + $next_need <= $ceiling;
	}

	/** Mark the start of the page build: right before its first chunk. */
	public function start(): void {
		$this->chunk_start       = (int) ( $this->usage )();
		$this->chunk_start_peak  = (int) ( $this->peak )();
		$this->chunk_start_rows  = 0;
		$this->json_bytes        = 0;
		$this->transient_per_row = 0.0;
	}

	/**
	 * Count the JSON size of a chunk's rows.
	 *
	 * @param int $bytes strlen() of the chunk's encoded rows.
	 */
	public function record_json( int $bytes ): void {
		$this->json_bytes += max( 0, $bytes );
	}

	/**
	 * After a chunk's release, before the next: record the chunk, then stop the
	 * build when the next chunk would not fit.
	 *
	 * @param int $parents_done Parents processed so far.
	 * @param int $rows_done    Rows built from them.
	 * @param int $next_rows    Rows the next chunk is expected to bring (the caller
	 *                          plans its size from its rows per parent).
	 * @throws Page_Too_Large_Exception When the next chunk would not fit.
	 */
	public function between_chunks( int $parents_done, int $rows_done, int $next_rows ): void {
		$used = (int) ( $this->usage )();
		$real = (int) ( $this->real_usage )();
		$peak = (int) ( $this->peak )();

		$chunk_rows = $rows_done - $this->chunk_start_rows;
		if ( $chunk_rows > 0 && $peak > $this->chunk_start_peak ) {
			$this->transient_per_row = max(
				$this->transient_per_row,
				max( 0, $peak - $this->chunk_start ) / $chunk_rows
			);
		}

		// No chunk has yielded a row yet: there is no per-row figure to plan with.
		if ( $rows_done > 0 ) {
			$json_per_row = $this->json_bytes / $rows_done;
			$next_need    = (int) ceil( max( 1, $next_rows ) * ( $this->transient_per_row + $json_per_row * self::JSON_RESERVE_FACTOR ) );
			$reserved     = (int) ceil( $this->json_bytes * self::JSON_RESERVE_FACTOR );

			if ( ! self::has_room( $this->limit, $used, $real, $reserved, $next_need ) ) {
				throw new Page_Too_Large_Exception( (int) $parents_done, (int) $rows_done );
			}
		}

		$this->chunk_start      = $used;
		$this->chunk_start_peak = $peak;
		$this->chunk_start_rows = $rows_done;
	}
}
