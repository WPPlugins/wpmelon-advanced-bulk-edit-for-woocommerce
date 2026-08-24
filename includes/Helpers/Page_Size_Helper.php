<?php
/**
 * Page-size bounds and clamping.
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\Helpers;

defined( 'ABSPATH' ) || exit;

/**
 * Single source of truth for grid page-size (per_page) bounds.
 *
 * Every surface that accepts a page size — the products REST route, the
 * per-user pageSize setting, and the per-view page_size field — bounds its
 * value through self::clamp(), so a stored or requested size can never exceed
 * what the products route will actually serve.
 */
class Page_Size_Helper {

	/**
	 * Hard ceiling for a page size.
	 *
	 * Hand-kept mirror of MAX_PAGE_SIZE in assets/src/utils/constants.ts. Each
	 * side is pinned by a test (tests/php/Unit/PageSizeHelperTest.php and
	 * tests/js/utils/page-size.test.ts) so neither can drift alone.
	 */
	public const MAX_PAGE_SIZE = 10000;

	/** Fallback when no usable page size was supplied. */
	public const DEFAULT_PAGE_SIZE = 100;

	/**
	 * The effective maximum page size for this site.
	 *
	 * @return int Always within [1, self::MAX_PAGE_SIZE].
	 */
	public static function get_max(): int {
		/**
		 * Filters the maximum number of products returned per request.
		 *
		 * Default self::MAX_PAGE_SIZE. Site owners on constrained hosting can
		 * lower this to protect against memory exhaustion when variations are
		 * expanded. Both Free and Pro honor it — Pro does not hook it.
		 *
		 * LOWER-ONLY: the returned value is clamped to [1, MAX_PAGE_SIZE].
		 * Values above MAX_PAGE_SIZE are ignored because the frontend hard-caps
		 * at the same constant, and a higher server bound would let the client
		 * and server disagree about what a page size means.
		 *
		 * @param int $max_per_page Default self::MAX_PAGE_SIZE.
		 */
		$filtered = (int) apply_filters( 'wcabe_g2_max_per_page', self::MAX_PAGE_SIZE );

		return min( self::MAX_PAGE_SIZE, max( 1, $filtered ) );
	}

	/**
	 * Clamp an arbitrary request or stored value to a usable page size.
	 *
	 * Accepts integer-shaped scalars only: a positive int, or a string whose
	 * trimmed form is all digits. Everything else — arrays, objects, floats,
	 * decimal strings ('12.5'), numeric-prefix strings ('12cats'), negatives,
	 * zero, '' and booleans — degrades to DEFAULT_PAGE_SIZE rather than to a
	 * surprising partial value such as absint()'s 12 for '12cats'. This mirrors
	 * parsePageSize() in assets/src/utils/page-size.ts so both sides accept and
	 * reject exactly the same inputs.
	 *
	 * Safe as a REST sanitize_callback: it never errors, never emits an
	 * array-to-int conversion notice, and always returns an int within
	 * [1, get_max()]. Extra callback arguments ($request, $param) are ignored.
	 *
	 * @param mixed $value Raw value from a request, user meta, or view record.
	 * @return int
	 */
	public static function clamp( $value ): int {
		$size = self::DEFAULT_PAGE_SIZE;

		if ( is_int( $value ) && $value >= 1 ) {
			$size = $value;
		} elseif ( is_string( $value ) ) {
			$trimmed = trim( $value );
			if ( ctype_digit( $trimmed ) && (int) $trimmed >= 1 ) {
				$size = (int) $trimmed;
			}
		}

		return min( $size, self::get_max() );
	}
}
