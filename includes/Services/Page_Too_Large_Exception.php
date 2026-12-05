<?php
/**
 * Page too large exception — the grid page would not fit in the memory limit.
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\Services;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown by Product_Service::get_products() when Page_Memory_Budget finds no room
 * for the page's next chunk (#390). Products_Controller::get_items() turns it into
 * a `wcabe_g2_page_too_large` error carrying get_fitted_products(), so the grid can
 * say the page is too large and suggest a page size, instead of the request dying
 * with a PHP fatal. A RuntimeException, so a caller that only handles the query's
 * "scope lost" failure still catches it rather than fatals.
 */
class Page_Too_Large_Exception extends \RuntimeException {

	private int $fitted_products;

	private int $rows_built;

	/**
	 * @param int $fitted_products Parents built before the stop.
	 * @param int $rows_built      Rows built from them.
	 */
	public function __construct( int $fitted_products, int $rows_built ) {
		$this->fitted_products = max( 0, $fitted_products );
		$this->rows_built      = max( 0, $rows_built );
		parent::__construct(
			sprintf(
				'The page was stopped after %d products (%d rows): the next part would not fit in the PHP memory limit.',
				$this->fitted_products,
				$this->rows_built
			)
		);
	}

	/** Parents built before the stop: about as many products as fit on one page. */
	public function get_fitted_products(): int {
		return $this->fitted_products;
	}

	public function get_rows_built(): int {
		return $this->rows_built;
	}
}
