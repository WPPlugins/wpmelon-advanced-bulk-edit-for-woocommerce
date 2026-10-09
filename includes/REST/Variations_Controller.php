<?php
/**
 * REST controller for product variations.
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\REST;

use WCABE_G2\Helpers\Permission_Helper;
use WCABE_G2\Services\Product_Service;

defined( 'ABSPATH' ) || exit;

class Variations_Controller extends \WP_REST_Controller {

	use Raises_Resource_Limits;

	protected $namespace = 'wcabe/g2';
	protected $rest_base = 'products';

	public function register_routes(): void {
		register_rest_route( $this->namespace, '/' . $this->rest_base . '/(?P<id>[\d]+)/variations', [
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_items' ],
				'permission_callback' => [ Permission_Helper::class, 'rest_permission_check' ],
				'args'                => [
					'id'      => [
						'description'       => __( 'Product ID.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					],
					// The grid's active sort (#247): the expanded variations are
					// ordered exactly as they would be interleaved under the parent.
					// Same request-time validation as the products route — see the
					// note on Products_Controller::validate_orderby().
					'orderby' => [
						'description'       => __( 'Order the variations by this column.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						'type'              => 'string',
						'default'           => 'id',
						'validate_callback' => [ Products_Controller::class, 'validate_orderby' ],
					],
					// Shared with the products and export routes — see
					// Products_Controller::sort_dir_arg().
					Products_Controller::SORT_DIR_PARAM => Products_Controller::sort_dir_arg(),
					'order'                             => Products_Controller::legacy_order_arg(),
				],
			],
		] );
	}

	/**
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_items( $request ) {
		// A single parent can carry hundreds of variations, every one of which
		// get_variations() hydrates — the same shape as a large grid page.
		$this->raise_resource_limits();

		$product_id = absint( $request->get_param( 'id' ) );
		$orderby    = (string) $request->get_param( 'orderby' );
		$order      = Products_Controller::resolve_sort_direction( $request );

		$service = new Product_Service();
		$result  = $service->get_variations( $product_id, $orderby, $order );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return rest_ensure_response( $result );
	}
}
