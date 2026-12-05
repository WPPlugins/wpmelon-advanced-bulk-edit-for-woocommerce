<?php
/**
 * Query failed exception — the products statement failed on the database server.
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\Services;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown by the products query when the statement it ran itself under the time
 * limit failed for another reason than the limit (#400). WP_Query would report
 * the failure as an empty result: an empty grid, an empty bulk-job freeze or an
 * empty export. The message is the database's error text.
 * Products_Controller::query_error() turns it into a `wcabe_g2_query_failed`
 * error. A RuntimeException, like Query_Timeout_Exception.
 */
class Query_Failed_Exception extends \RuntimeException {
}
