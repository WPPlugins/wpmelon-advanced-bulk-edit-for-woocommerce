<?php
/**
 * REST controller for product operations (create, duplicate, trash, delete).
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\REST;

use WCABE_G2\Helpers\Permission_Helper;
use WCABE_G2\Services\Operations_Service;

defined( 'ABSPATH' ) || exit;

class Operations_Controller extends \WP_REST_Controller {

	public const OPERATIONS_LIMIT = 500;

	protected $namespace = 'wcabe/g2';
	protected $rest_base = 'products/operations';

	public function register_routes(): void {
		register_rest_route( $this->namespace, '/' . $this->rest_base, [
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'handle_operation' ],
				'permission_callback' => [ Permission_Helper::class, 'rest_permission_check' ],
				'args'                => [
					'operation'   => [
						'description'       => __( 'Operation to perform.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						'type'              => 'string',
						'required'          => true,
						'enum'              => [ 'create', 'duplicate', 'trash', 'delete' ],
						'sanitize_callback' => 'sanitize_text_field',
					],
					'product_ids' => [
						'description'       => __( 'Product IDs to operate on.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						'type'              => 'array',
						'default'           => [],
						'items'             => [ 'type' => 'integer' ],
						'sanitize_callback' => function ( $value ) {
							if ( ! is_array( $value ) ) {
								return [];
							}
							return array_filter( array_map( 'absint', $value ) );
						},
					],
					'count'        => [
						'description'       => __( 'Number of copies per source product (duplicate operation only).', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						'type'              => 'integer',
						'required'          => false,
						'default'           => 1,
						'minimum'           => 1,
						// The minimum/maximum bounds below are enforced by clamping
						// in the sanitize_callback (self::sanitize_count) — Free's
						// REST pattern uses sanitize_callback, not validate_callback,
						// so an out-of-range request is clamped rather than rejected.
						// The cap of 50 must stay in sync with
						// Operations_Service::MAX_COPIES_PER_PRODUCT: a performance
						// cap, not a tier gate. The service clamps again as
						// defense-in-depth for direct (non-REST) callers.
						'maximum'           => 50,
						'sanitize_callback' => [ self::class, 'sanitize_count' ],
					],
					'product_type' => [
						'description'       => __( 'Product type for create operation.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						'type'              => 'string',
						'default'           => 'simple',
						'enum'              => [ 'simple', 'variable', 'grouped', 'external' ],
						'sanitize_callback' => 'sanitize_text_field',
					],
				],
			],
		] );
	}

	/**
	 * Sanitize the duplicate `count` REST parameter — clamps to [1, MAX_COPIES_PER_PRODUCT].
	 *
	 * Free's REST pattern uses sanitize_callback rather than validate_callback,
	 * so the schema's minimum/maximum bounds are enforced by clamping at this
	 * layer. Negative integers, zero, non-numeric strings, floats, and
	 * over-max values all collapse to the nearest in-bound integer. The
	 * service's own clamp at Operations_Service::duplicate_products()
	 * remains as defense-in-depth for direct (non-REST) callers.
	 *
	 * @param mixed $value Raw request value.
	 * @return int Clamped copy count.
	 */
	public static function sanitize_count( $value ): int {
		$value = is_scalar( $value ) ? (int) $value : 0;
		return max( 1, min( $value, Operations_Service::MAX_COPIES_PER_PRODUCT ) );
	}

	/**
	 * Handle a product operation request.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error A refusal for an application password (#443).
	 */
	public function handle_operation( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$locked = Settings_Controller::screen_only_error();
		if ( null !== $locked ) {
			return $locked;
		}

		$operation   = $request->get_param( 'operation' );
		$product_ids = $request->get_param( 'product_ids' );
		$count       = (int) $request->get_param( 'count' );

		// Enforce batch limit for non-create operations.
		if ( 'create' !== $operation ) {
			/**
			 * Filter the maximum number of products per operation.
			 *
			 * @param int $limit Default 500.
			 */
			$limit = max( 1, (int) apply_filters( 'wcabe_g2_operations_limit', self::OPERATIONS_LIMIT ) );

			// Duplicate fans out: each source product yields $count copies.
			$total_operations = ( 'duplicate' === $operation )
				? count( $product_ids ) * $count
				: count( $product_ids );

			if ( $total_operations > $limit ) {
				return new \WP_REST_Response(
					[
						'code'    => 'too_many_products',
						'message' => sprintf(
							/* translators: 1: maximum number of operations, 2: requested number of operations. */
							__( 'Maximum %1$d operations per request. Requested: %2$d.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
							$limit,
							$total_operations
						),
					],
					400
				);
			}
		}

		$service = new Operations_Service();

		switch ( $operation ) {
			case 'create':
				$product_type = $request->get_param( 'product_type' );
				$result       = $service->create_product( $product_type );
				break;

			case 'duplicate':
				$result = $service->duplicate_products( $product_ids, $count );
				break;

			case 'trash':
				$result = $service->trash_products( $product_ids );
				break;

			case 'delete':
				$result = $service->delete_products( $product_ids );
				break;

			default:
				return new \WP_REST_Response(
					[
						'code'    => 'invalid_operation',
						'message' => __( 'Invalid operation.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
					],
					400
				);
		}

		if ( isset( $result['success'] ) && false === $result['success'] ) {
			return new \WP_REST_Response( $result, 400 );
		}

		return rest_ensure_response( $result );
	}
}
