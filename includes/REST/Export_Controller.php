<?php
/**
 * REST controller for CSV export.
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\REST;

use WCABE_G2\Helpers\Permission_Helper;
use WCABE_G2\Helpers\Product_Helper;
use WCABE_G2\Services\Export_Service;
use WCABE_G2\Services\Product_Service;

defined( 'ABSPATH' ) || exit;

class Export_Controller extends \WP_REST_Controller {

	const MAX_EXPORT_ROWS = 10000;

	protected $namespace = 'wcabe/g2';
	protected $rest_base = 'products/export';

	public function register_routes(): void {
		$args = [
					'columns'            => [
						'description'       => __( 'Columns to include in export.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						'type'              => 'array',
						'default'           => [],
						'items'             => [ 'type' => 'string' ],
						'sanitize_callback' => function ( $value ) {
							if ( ! is_array( $value ) ) {
								return [];
							}
							return array_map( 'sanitize_text_field', $value );
						},
					],
					'product_ids'        => [
						'description'       => __( 'Specific product IDs to export.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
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
					'include_variations' => [
						'description'       => __( 'Include variations.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						'type'              => 'boolean',
						'default'           => false,
						'sanitize_callback' => 'rest_sanitize_boolean',
					],
					'search_name'        => [
						'description'       => __( 'Search by product name.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					],
					'search_sku'         => [
						'description'       => __( 'Search by SKU. Comma-separated for exact match.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					],
					'category'           => [
						'description'       => __( 'Comma-separated category IDs.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					],
					'type'               => [
						'description'       => __( 'Comma-separated product types.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					],
					'status'             => [
						'description'       => __( 'Comma-separated product statuses.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					],
					'stock_status'       => [
						'description'       => __( 'Comma-separated stock statuses.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					],
					'price_min'          => [
						'description'       => __( 'Minimum price.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					],
					'price_max'          => [
						'description'       => __( 'Maximum price.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					],
					'stock_qty_min'      => [
						'description'       => __( 'Minimum stock quantity filter.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					],
					'stock_qty_max'      => [
						'description'       => __( 'Maximum stock quantity filter.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					],
					'manage_stock'       => [
						'description'       => __( 'Comma-separated manage stock values (yes, no).', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					],
					'backorders'         => [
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
					'weight_unit'        => [
						'description'       => __( 'Weight unit label for CSV headers.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					],
					'dimension_unit'     => [
						'description'       => __( 'Dimension unit label for CSV headers.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					],
					'attribute_filter'   => [
						'description'          => __( 'Attribute filters (pa_* taxonomy slug => comma-separated term IDs).', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						'type'                 => 'object',
						'default'              => [],
						'additionalProperties' => [ 'type' => 'string' ],
					],
		];

		/**
		 * Allow extensions (Pro) to declare additional schema entries (e.g. taxonomy_filter).
		 *
		 * Filter shared with Products_Controller::get_collection_params(). Schema additions
		 * hooked here must be valid for both endpoints. If divergent schemas become
		 * necessary, split into wcabe_g2_rest_products_query_args and
		 * wcabe_g2_rest_export_query_args rather than expanding this single hook's contract.
		 *
		 * @param array $args Endpoint args schema.
		 */
		$args = apply_filters( 'wcabe_g2_rest_query_args', $args );

		register_rest_route( $this->namespace, '/' . $this->rest_base, [
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'export' ],
				'permission_callback' => [ Permission_Helper::class, 'rest_permission_check' ],
				'args'                => $args,
			],
		] );
	}

	/**
	 * Export products as CSV.
	 *
	 * On success: outputs CSV directly via echo and terminates with wp_die().
	 * On error: returns WP_REST_Response with JSON error body.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|void
	 */
	public function export( \WP_REST_Request $request ) {
		$columns            = $request->get_param( 'columns' );
		$product_ids        = $request->get_param( 'product_ids' );
		$include_variations = (bool) $request->get_param( 'include_variations' );

		$products = [];

		if ( ! empty( $product_ids ) ) {
			// Export specific products by ID.
			foreach ( $product_ids as $id ) {
				$wc_product = wc_get_product( $id );
				if ( ! $wc_product ) {
					continue;
				}

				if ( $wc_product->is_type( 'variation' ) ) {
					$products[] = Product_Helper::format_variation( $wc_product );
				} else {
					$products[] = Product_Helper::format_product( $wc_product );
				}

				if ( count( $products ) >= self::MAX_EXPORT_ROWS ) {
					break;
				}
			}
		} else {
			// Export all filtered products, paginating through.
			$filters = $this->extract_filters( $request );
			$service = new Product_Service();
			$page    = 1;

			do {
				$result     = $service->get_products( $page, 100, $include_variations, $filters );
				$products   = array_merge( $products, $result['products'] );
				$has_more   = $page < $result['total_pages'];
				$page++;

				if ( count( $products ) >= self::MAX_EXPORT_ROWS ) {
					$products = array_slice( $products, 0, self::MAX_EXPORT_ROWS );
					break;
				}
			} while ( $has_more );
		}

		if ( empty( $products ) ) {
			return new \WP_REST_Response(
				[
					'code'    => 'no_products',
					'message' => __( 'No products found to export.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				],
				404
			);
		}

		$units = [
			'weight_unit'    => $request->get_param( 'weight_unit' ),
			'dimension_unit' => $request->get_param( 'dimension_unit' ),
		];

		$export_service = new Export_Service();
		$csv            = $export_service->generate_csv( $products, $columns, true, $units );
		$count          = count( $products );

		header( 'Content-Type: text/csv; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="wcabe-export.csv"' );
		header( 'X-WCABE-Export-Count: ' . $count );
		if ( $count >= self::MAX_EXPORT_ROWS ) {
			header( 'X-WCABE-Export-Capped: true' );
		}
		header( 'Cache-Control: no-cache, no-store, must-revalidate' );

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $csv is a CSV-format response body produced by fputcsv() with proper RFC 4180 quoting; Content-Type is text/csv (set above), so HTML escaping is incorrect and would corrupt the output.
		echo $csv;
		exit;
	}

	/**
	 * Extract filter parameters from the request.
	 *
	 * @param \WP_REST_Request $request
	 * @return array
	 */
	private function extract_filters( \WP_REST_Request $request ): array {
		$filters = [];

		$search_name = $request->get_param( 'search_name' );
		if ( ! empty( $search_name ) ) {
			$filters['search_name'] = sanitize_text_field( $search_name );
		}
		$search_sku = $request->get_param( 'search_sku' );
		if ( ! empty( $search_sku ) ) {
			$filters['search_sku'] = sanitize_text_field( $search_sku );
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
		return apply_filters( 'wcabe_g2_rest_request_filters', $filters, $request );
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
}
