<?php
/**
 * Filter match exception — an extension filter could not decide what matches.
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\Services;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown by the products query when an extension Title-search operator's
 * `matching_ids` returns a WP_Error (#352), carrying its message. The
 * controllers turn it into a 400 (Products_Controller::query_error()), so the
 * grid, the export and a bulk-job create show why instead of an empty or a
 * widened result. A RuntimeException, so a caller that only handles the
 * query's "scope lost" failure still catches it rather than fatals.
 */
class Filter_Match_Exception extends \RuntimeException {
}
