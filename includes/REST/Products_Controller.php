<?php
/**
 * REST controller for products.
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\REST;

use WCABE_G2\Helpers\Permission_Helper;
use WCABE_G2\Services\Product_Service;

defined( 'ABSPATH' ) || exit;

class Products_Controller extends \WP_REST_Controller {

	/**
	 * Maximum number of products per batch request.
	 */
	const BATCH_LIMIT = 100;

	protected $namespace = 'wcabe/g2';
	protected $rest_base = 'products';

	public function register_routes(): void {
		register_rest_route( $this->namespace, '/' . $this->rest_base, [
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_items' ],
				'permission_callback' => [ Permission_Helper::class, 'rest_permission_check' ],
				'args'                => $this->get_collection_params(),
			],
		] );

		register_rest_route( $this->namespace, '/' . $this->rest_base . '/batch', [
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'batch_update' ],
				'permission_callback' => [ Permission_Helper::class, 'rest_permission_check' ],
				'args'                => [
					'products' => [
						'required'          => true,
						'type'              => 'array',
						'description'       => __( 'Array of products to update.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						'maxItems'          => self::BATCH_LIMIT,
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => 'rest_sanitize_request_arg',
						'items'             => [
							'type'       => 'object',
							'properties' => [
								'id'      => [
									'type'     => 'integer',
									'required' => true,
								],
								'changes' => [
									'type'                 => 'object',
									'required'             => true,
									'additionalProperties' => true,
								],
							],
						],
					],
				],
			],
		] );
	}

	/**
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response
	 */
	public function get_items( $request ): \WP_REST_Response {
		$page     = absint( $request->get_param( 'page' ) ) ?: 1;
		$per_page = absint( $request->get_param( 'per_page' ) ) ?: 100;
		$include_variations = (bool) $request->get_param( 'include_variations' );

		/**
		 * Filters the maximum number of products returned per request.
		 *
		 * Default 100 is a universal performance safety cap to prevent memory
		 * exhaustion on shared hosting when variations are expanded. Both Free
		 * and Pro honor this default — Pro does not raise it. Site admins on
		 * infrastructure that can handle larger page sizes may filter this.
		 *
		 * @param int $max_per_page Default 100.
		 */
		$max_per_page = (int) apply_filters( 'wcabe_g2_max_per_page', 100 );
		$per_page     = min( $per_page, $max_per_page );

		// Build filters array from request params.
		$filters = [];

		$search_name = $request->get_param( 'search_name' );
		if ( ! empty( $search_name ) ) {
			$filters['search_name'] = sanitize_text_field( $search_name );
		}
		$search_sku = $request->get_param( 'search_sku' );
		if ( ! empty( $search_sku ) ) {
			$filters['search_sku'] = sanitize_text_field( $search_sku );
		}
		$search_description = $request->get_param( 'search_description' );
		if ( ! empty( $search_description ) ) {
			$filters['search_description'] = sanitize_text_field( $search_description );
		}
		$search_short_description = $request->get_param( 'search_short_description' );
		if ( ! empty( $search_short_description ) ) {
			$filters['search_short_description'] = sanitize_text_field( $search_short_description );
		}

		$id_value = $request->get_param( 'id_value' );
		if ( ! empty( $id_value ) ) {
			// Do not apply sanitize_text_field to id_operator — it HTML-encodes
			// `<` and `>`, which breaks the operator whitelist in Product_Service.
			// The REST schema's enum already validates the value.
			$filters['id_operator'] = $request->get_param( 'id_operator' ) ?: '=';
			$filters['id_value']    = sanitize_text_field( $id_value );
		}

		$category = $request->get_param( 'category' );
		if ( ! empty( $category ) ) {
			$filters['category'] = array_filter( array_map( 'absint', explode( ',', $category ) ) );
		}

		$type = $request->get_param( 'type' );
		if ( ! empty( $type ) ) {
			$filters['type'] = array_filter( array_map( 'sanitize_text_field', explode( ',', $type ) ) );
		}

		$status = $request->get_param( 'status' );
		if ( ! empty( $status ) ) {
			$filters['status'] = array_filter( array_map( 'sanitize_text_field', explode( ',', $status ) ) );
		}

		$stock_status = $request->get_param( 'stock_status' );
		if ( ! empty( $stock_status ) ) {
			$filters['stock_status'] = array_filter( array_map( 'sanitize_text_field', explode( ',', $stock_status ) ) );
		}

		$price_min = $request->get_param( 'price_min' );
		if ( null !== $price_min && '' !== $price_min ) {
			$filters['price_min'] = sanitize_text_field( $price_min );
		}

		$price_max = $request->get_param( 'price_max' );
		if ( null !== $price_max && '' !== $price_max ) {
			$filters['price_max'] = sanitize_text_field( $price_max );
		}

		$stock_qty_min = $request->get_param( 'stock_qty_min' );
		if ( null !== $stock_qty_min && '' !== $stock_qty_min ) {
			$filters['stock_qty_min'] = sanitize_text_field( $stock_qty_min );
		}

		$stock_qty_max = $request->get_param( 'stock_qty_max' );
		if ( null !== $stock_qty_max && '' !== $stock_qty_max ) {
			$filters['stock_qty_max'] = sanitize_text_field( $stock_qty_max );
		}

		$manage_stock = $request->get_param( 'manage_stock' );
		if ( ! empty( $manage_stock ) ) {
			$filters['manage_stock'] = array_filter( array_map( 'sanitize_text_field', explode( ',', $manage_stock ) ) );
		}

		$backorders = $request->get_param( 'backorders' );
		if ( ! empty( $backorders ) ) {
			$filters['backorders'] = array_filter( array_map( 'sanitize_text_field', explode( ',', $backorders ) ) );
		}

		$date_params = [ 'date_created_after', 'date_created_before', 'date_modified_after', 'date_modified_before' ];
		foreach ( $date_params as $param ) {
			$val = $request->get_param( $param );
			if ( ! empty( $val ) ) {
				$filters[ $param ] = sanitize_text_field( $val );
			}
		}

		$attribute_filter = $request->get_param( 'attribute_filter' );
		if ( is_array( $attribute_filter ) && ! empty( $attribute_filter ) ) {
			$sanitized = [];
			foreach ( $attribute_filter as $slug => $ids_string ) {
				$sanitized_slug = sanitize_key( $slug );
				// Only allow pa_* taxonomy slugs.
				if ( strncmp( $sanitized_slug, 'pa_', 3 ) !== 0 ) {
					continue;
				}
				$ids = array_filter( array_map( 'absint', explode( ',', (string) $ids_string ) ) );
				if ( ! empty( $ids ) ) {
					$sanitized[ $sanitized_slug ] = $ids;
				}
			}
			if ( ! empty( $sanitized ) ) {
				$filters['attribute_filter'] = $sanitized;
			}
		}

		/**
		 * Allow extensions (Pro) to add filter slots from the request.
		 *
		 * @param array            $filters Sanitized filter array.
		 * @param \WP_REST_Request $request Incoming request.
		 */
		$filters = apply_filters( 'wcabe_g2_rest_request_filters', $filters, $request );

		$service = new Product_Service();
		$data = $service->get_products( $page, $per_page, $include_variations, $filters );

		$response = rest_ensure_response( $data );
		$response->header( 'X-WP-Total', (string) $data['total'] );
		$response->header( 'X-WP-TotalPages', (string) $data['total_pages'] );

		return $response;
	}

	/**
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response
	 */
	public function batch_update( $request ): \WP_REST_Response {
		$products = $request->get_param( 'products' );

		if ( ! is_array( $products ) || empty( $products ) ) {
			return rest_ensure_response( [ 'results' => [] ] );
		}

		$limit = max( 1, absint( apply_filters( 'wcabe_g2_batch_limit', self::BATCH_LIMIT ) ) );

		if ( count( $products ) > $limit ) {
			return new \WP_REST_Response(
				[
					'code'    => 'batch_too_large',
					'message' => sprintf(
						/* translators: 1: batch limit, 2: actual count */
						__( 'Maximum %1$d products per batch request. Received: %2$d.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						$limit,
						count( $products )
					),
				],
				400
			);
		}

		$service = new Product_Service();
		$results = $service->batch_update( $products );

		return rest_ensure_response( [ 'results' => $results ] );
	}

	/**
	 * Validate a date parameter is in YYYY-MM-DD format.
	 *
	 * @param mixed $value
	 * @return true|\WP_Error
	 */
	public function validate_date_param( $value ) {
		if ( '' === $value ) {
			return true;
		}
		$date = \DateTime::createFromFormat( 'Y-m-d', $value );
		if ( ! $date || $date->format( 'Y-m-d' ) !== $value ) {
			return new \WP_Error(
				'rest_invalid_param',
				__( 'Date must be in YYYY-MM-DD format.', 'wpmelon-advanced-bulk-edit-for-woocommerce' )
			);
		}
		return true;
	}

	/**
	 * @return array
	 */
	public function get_collection_params(): array {
		$schema = [
			'page' => [
				'description'       => __( 'Current page of the collection.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'type'              => 'integer',
				'default'           => 1,
				'minimum'           => 1,
				'sanitize_callback' => 'absint',
			],
			'per_page' => [
				'description'       => __( 'Maximum number of items per page.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'type'              => 'integer',
				'default'           => 100,
				'minimum'           => 1,
				'maximum'           => 100,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
			],
			'include_variations' => [
				'description'       => __( 'Include variations interleaved after parent products.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'type'              => 'boolean',
				'default'           => false,
				'sanitize_callback' => 'rest_sanitize_boolean',
			],
			'search_name' => [
				'description'       => __( 'Search by product name.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			],
			'search_sku' => [
				'description'       => __( 'Search by SKU. Comma-separated for exact match.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			],
			'search_description' => [
				'description'       => __( 'Search by product description.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			],
			'search_short_description' => [
				'description'       => __( 'Search by product short description.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			],
			'id_operator' => [
				'description'       => __( 'ID filter operator: =, >, <, >=, <=, or expression.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'type'              => 'string',
				'default'           => '=',
				'enum'              => [ '=', '>', '<', '>=', '<=', 'expression' ],
				'sanitize_callback' => function ( $value ) {
					// sanitize_text_field HTML-encodes `<` and `>`, which breaks the
					// operator whitelist match in Product_Service. The enum above
					// already validates input, so we just pass strings through.
					return is_string( $value ) ? $value : '=';
				},
			],
			'id_value' => [
				'description'       => __( 'ID filter value. Single ID or expression (e.g. 100,200-300,450).', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			],
			'category' => [
				'description'       => __( 'Comma-separated category term IDs.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			],
			'type' => [
				'description'       => __( 'Comma-separated product types.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			],
			'status' => [
				'description'       => __( 'Comma-separated product statuses.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			],
			'stock_status' => [
				'description'       => __( 'Comma-separated stock statuses.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			],
			'price_min' => [
				'description'       => __( 'Minimum price filter.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => function( $value ) {
					if ( '' === $value ) {
						return true;
					}
					return is_numeric( $value ) ? true : new \WP_Error(
						'rest_invalid_param',
						__( 'Price must be numeric.', 'wpmelon-advanced-bulk-edit-for-woocommerce' )
					);
				},
			],
			'price_max' => [
				'description'       => __( 'Maximum price filter.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => function( $value ) {
					if ( '' === $value ) {
						return true;
					}
					return is_numeric( $value ) ? true : new \WP_Error(
						'rest_invalid_param',
						__( 'Price must be numeric.', 'wpmelon-advanced-bulk-edit-for-woocommerce' )
					);
				},
			],
			'stock_qty_min' => [
				'description'       => __( 'Minimum stock quantity filter.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => function( $value ) {
					if ( '' === $value ) {
						return true;
					}
					return is_numeric( $value ) ? true : new \WP_Error(
						'rest_invalid_param',
						__( 'Stock quantity must be numeric.', 'wpmelon-advanced-bulk-edit-for-woocommerce' )
					);
				},
			],
			'stock_qty_max' => [
				'description'       => __( 'Maximum stock quantity filter.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => function( $value ) {
					if ( '' === $value ) {
						return true;
					}
					return is_numeric( $value ) ? true : new \WP_Error(
						'rest_invalid_param',
						__( 'Stock quantity must be numeric.', 'wpmelon-advanced-bulk-edit-for-woocommerce' )
					);
				},
			],
			'manage_stock' => [
				'description'       => __( 'Comma-separated manage stock values (yes, no).', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			],
			'backorders' => [
				'description'       => __( 'Comma-separated backorders values (no, notify, yes).', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			],
			'date_created_after' => [
				'description'       => __( 'Filter products created on or after this date (YYYY-MM-DD).', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => [ $this, 'validate_date_param' ],
			],
			'date_created_before' => [
				'description'       => __( 'Filter products created on or before this date (YYYY-MM-DD).', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => [ $this, 'validate_date_param' ],
			],
			'date_modified_after' => [
				'description'       => __( 'Filter products modified on or after this date (YYYY-MM-DD).', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => [ $this, 'validate_date_param' ],
			],
			'date_modified_before' => [
				'description'       => __( 'Filter products modified on or before this date (YYYY-MM-DD).', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => [ $this, 'validate_date_param' ],
			],
			'attribute_filter' => [
				'description'          => __( 'Attribute filters (pa_* taxonomy slug => comma-separated term IDs).', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'type'                 => 'object',
				'default'              => [],
				'additionalProperties' => [ 'type' => 'string' ],
			],
		];

		/**
		 * Allow extensions (Pro) to declare additional schema entries (e.g. taxonomy_filter).
		 *
		 * Filter shared with Export_Controller::register_routes(). Schema additions hooked
		 * here must be valid for both endpoints. If divergent schemas become necessary,
		 * split into wcabe_g2_rest_products_query_args and wcabe_g2_rest_export_query_args
		 * rather than expanding this single hook's contract.
		 *
		 * @param array $schema Collection params schema.
		 */
		return apply_filters( 'wcabe_g2_rest_query_args', $schema );
	}
}
