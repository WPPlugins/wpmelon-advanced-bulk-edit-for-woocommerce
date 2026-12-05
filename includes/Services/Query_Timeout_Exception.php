<?php
/**
 * Query timeout exception — the products statement ran out of its time limit.
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\Services;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown by the products query (the grid page, a bulk job's frozen parents, the
 * CSV export's selection, the variation total's parent list) when the database
 * server stopped its statement at the time limit (#400). Without it the statement
 * would run on long after PHP or the proxy gave up, and WP_Query would report the
 * killed statement as an empty result. Products_Controller::query_error() turns it
 * into a `wcabe_g2_query_timeout` error. A RuntimeException, so a caller that only
 * handles the query's "scope lost" failure still catches it rather than fatals.
 */
class Query_Timeout_Exception extends \RuntimeException {

	private int $timeout_ms;

	private string $orderby;

	/**
	 * @param int    $timeout_ms The limit the statement ran under, in milliseconds.
	 * @param string $orderby    The sort column id, '' when unsorted (the default order).
	 */
	public function __construct( int $timeout_ms, string $orderby ) {
		$this->timeout_ms = max( 0, $timeout_ms );
		$this->orderby    = $orderby;
		parent::__construct(
			sprintf(
				'The products query ran out of its %d ms time limit%s.',
				$this->timeout_ms,
				'' === $orderby ? '' : ' (sorted by ' . $orderby . ')'
			)
		);
	}

	public function get_timeout_ms(): int {
		return $this->timeout_ms;
	}

	/** The sort column id, '' when the query was unsorted. */
	public function get_orderby(): string {
		return $this->orderby;
	}
}
