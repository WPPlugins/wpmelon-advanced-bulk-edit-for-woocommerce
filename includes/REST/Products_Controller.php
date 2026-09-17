<?php
/**
 * REST controller for products.
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\REST;

use WCABE_G2\Helpers\Page_Size_Helper;
use WCABE_G2\Helpers\Permission_Helper;
use WCABE_G2\Helpers\Product_Helper;
use WCABE_G2\Services\Filter_Service;
use WCABE_G2\Services\Product_Service;
use WCABE_G2\Services\View_Service;

defined( 'ABSPATH' ) || exit;

class Products_Controller extends \WP_REST_Controller {

	use Raises_Resource_Limits;

	/**
	 * Maximum number of products per batch request.
	 */
	const BATCH_LIMIT = 100;

	protected $namespace = 'wcabe/g2';
	protected $rest_base = 'products';

	/**
	 * The effective per-request batch ceiling.
	 *
	 * `wcabe_g2_batch_limit` may LOWER the limit per site; it can never raise it
	 * above BATCH_LIMIT, because the REST arg schema's `maxItems` uses the raw
	 * constant and would reject the larger request anyway. Shared by the batch
	 * runtime check, the by-ids read route, Admin.php's `batchLimit` config (so
	 * the client caps its chunk sizes to the same value), and Pro's restore
	 * endpoint.
	 */
	public static function effective_batch_limit(): int {
		return min( self::BATCH_LIMIT, max( 1, absint( apply_filters( 'wcabe_g2_batch_limit', self::BATCH_LIMIT ) ) ) );
	}

	public function register_routes(): void {
		register_rest_route( $this->namespace, '/' . $this->rest_base, [
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_items' ],
				'permission_callback' => [ Permission_Helper::class, 'rest_permission_check' ],
				'args'                => $this->get_collection_params(),
			],
		] );

		register_rest_route( $this->namespace, '/' . $this->rest_base . '/search', [
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ $this, 'search_items' ],
				'permission_callback' => [ Permission_Helper::class, 'rest_permission_check' ],
				'args'                => [
					'term' => [
						'description'       => __( 'Search term — matches product title, SKU, GTIN, or a bare product ID.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						'required'          => true,
						'type'              => 'string',
						'minLength'         => 1,
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => static function ( $value ) {
							if ( '' === trim( (string) $value ) ) {
								return new \WP_Error(
									'rest_invalid_param',
									__( 'Search term cannot be empty.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
									[ 'status' => 400 ]
								);
							}
							return true;
						},
					],
					'exclude' => [
						'description'       => __( 'Product IDs to omit from results (e.g. the product being edited).', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						'type'              => 'array',
						'default'           => [],
						'items'             => [ 'type' => 'integer' ],
						'sanitize_callback' => static function ( $value ) {
							if ( ! is_array( $value ) ) {
								return [];
							}
							// intval, NOT absint: absint( -7 ) is 7, so a negative would
							// silently exclude the wrong product.
							return array_values( array_filter(
								array_map( 'intval', $value ),
								static fn( $id ) => $id > 0
							) );
						},
					],
					'limit' => [
						'description'       => __( 'Maximum number of results.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						'type'              => 'integer',
						'default'           => 30,
						'minimum'           => 1,
						'maximum'           => 50,
						'sanitize_callback' => 'absint',
						'validate_callback' => 'rest_validate_request_arg',
					],
				],
			],
		] );

		register_rest_route( $this->namespace, '/' . $this->rest_base . '/by-ids', [
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_items_by_ids' ],
				'permission_callback' => [ Permission_Helper::class, 'rest_permission_check' ],
				'args'                => [
					'ids' => [
						'description'       => __( 'Product/variation IDs to fetch, as an array or CSV string.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						'required'          => true,
						// No 'type': the sanitizer accepts both an array and a CSV
						// string, and declaring 'array' would reject the CSV form before
						// the sanitizer ever ran. Normalised through the shared helper —
						// intval + "> 0", NOT wp_parse_id_list()/absint: absint( -7 ) is
						// 7, which would silently read an unrelated product (see
						// Product_Helper::normalize_product_ids()).
						'sanitize_callback' => static function ( $value ) {
							$raw = is_array( $value )
								? $value
								: preg_split( '/[,\s]+/', (string) $value, -1, PREG_SPLIT_NO_EMPTY );
							return Product_Helper::normalize_product_ids( is_array( $raw ) ? $raw : [] );
						},
					],
				],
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
					'batch_id' => [
						'required'          => false,
						'type'              => 'string',
						'description'       => __( 'Optional client-generated identifier correlating all chunks of one save.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => 'sanitize_text_field',
					],
				],
			],
		] );
	}

	/**
	 * Product lookup for the linked-product picker.
	 *
	 * Route parsing and response shaping only — the search itself lives in
	 * Product_Service::search_products(), where the business logic belongs.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response
	 */
	public function search_items( $request ): \WP_REST_Response {
		$service = new Product_Service();

		$results = $service->search_products(
			(string) $request->get_param( 'term' ),
			(array) $request->get_param( 'exclude' ),
			(int) $request->get_param( 'limit' )
		);

		return new \WP_REST_Response( $results, 200 );
	}

	/**
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response
	 */
	public function get_items( $request ): \WP_REST_Response {
		$this->raise_resource_limits();

		$page     = absint( $request->get_param( 'page' ) ) ?: 1;
		// Clamped again here (the schema's sanitize_callback already ran) because
		// get_items() must hold the bound for any caller, including internal
		// dispatches that build a request without the registered schema.
		$per_page = Page_Size_Helper::clamp( $request->get_param( 'per_page' ) );
		$include_variations = (bool) $request->get_param( 'include_variations' );

		// Build filters array from request params.
		$filters = [];

		$search_name = $request->get_param( 'search_name' );
		if ( ! empty( $search_name ) ) {
			$filters['search_name'] = sanitize_text_field( $search_name );
		}
		$search_name_mode = $request->get_param( 'search_name_mode' );
		if ( in_array( $search_name_mode, Product_Service::TITLE_SEARCH_MODES, true ) ) {
			$filters['search_name_mode'] = $search_name_mode;
		}
		// Strict '' test, not empty(): "0" is a valid SKU.
		$search_sku = sanitize_text_field( (string) $request->get_param( 'search_sku' ) );
		if ( '' !== $search_sku ) {
			$filters['search_sku'] = $search_sku;
		}
		$search_sku_mode = $request->get_param( 'search_sku_mode' );
		if ( in_array( $search_sku_mode, Product_Service::SKU_SEARCH_MODES, true ) ) {
			$filters['search_sku_mode'] = $search_sku_mode;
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

		// Product URL filter. Deliberately NOT gated on a non-empty value: the
		// is_empty / is_not_empty operators are effective with none, so the usual
		// `if ( ! empty( $value ) )` shape would silently drop them here.
		$product_url_operator = $request->get_param( 'product_url_operator' ) ?: 'contains';
		$product_url_value    = View_Service::sanitize_url_filter_value( $request->get_param( 'product_url_value' ) ?? '' );
		if ( Product_Service::product_url_filter_is_effective( $product_url_operator, $product_url_value ) ) {
			$filters['product_url_operator'] = $product_url_operator;
			$filters['product_url_value']    = $product_url_value;
		}

		// Term-ID filters. A param that is PRESENT but parses to zero valid IDs must match
		// NOTHING (the [0] sentinel — no term has ID 0), not drop the filter: silently
		// widening a filtered request back to the whole catalog is the worse failure, and
		// the same parse feeds CSV export. The presence test is deliberately `'' !==`
		// rather than `! empty()` — empty('0') is true, so the single most likely corrupt
		// value would otherwise slip through as "no filter".
		$category = $request->get_param( 'category' );
		if ( null !== $category && '' !== $category ) {
			$category_ids        = array_filter( array_map( 'absint', explode( ',', $category ) ) );
			$filters['category'] = empty( $category_ids ) ? [ 0 ] : $category_ids;
		}

		$tag = $request->get_param( 'tag' );
		if ( null !== $tag && '' !== $tag ) {
			$tag_ids        = array_filter( array_map( 'absint', explode( ',', $tag ) ) );
			$filters['tag'] = empty( $tag_ids ) ? [ 0 ] : $tag_ids;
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

		$filters = Filter_Service::apply_shipping_class_param(
			$request->get_param( 'shipping_class' ),
			$filters
		);

		$price_min = $request->get_param( 'price_min' );
		if ( null !== $price_min && '' !== $price_min ) {
			$filters['price_min'] = sanitize_text_field( $price_min );
		}

		$price_max = $request->get_param( 'price_max' );
		if ( null !== $price_max && '' !== $price_max ) {
			$filters['price_max'] = sanitize_text_field( $price_max );
		}

		// Cost of Goods range — only honored when the COGS feature is enabled, so a
		// stale param can't trigger the COGS query path (or get_cogs_value()).
		if ( Product_Helper::is_cogs_enabled() ) {
			$cogs_min = $request->get_param( 'cogs_min' );
			if ( null !== $cogs_min && '' !== $cogs_min ) {
				$filters['cogs_min'] = sanitize_text_field( $cogs_min );
			}

			$cogs_max = $request->get_param( 'cogs_max' );
			if ( null !== $cogs_max && '' !== $cogs_max ) {
				$filters['cogs_max'] = sanitize_text_field( $cogs_max );
			}
		}

		$stock_qty_min = $request->get_param( 'stock_qty_min' );
		if ( null !== $stock_qty_min && '' !== $stock_qty_min ) {
			$filters['stock_qty_min'] = sanitize_text_field( $stock_qty_min );
		}

		$stock_qty_max = $request->get_param( 'stock_qty_max' );
		if ( null !== $stock_qty_max && '' !== $stock_qty_max ) {
			$filters['stock_qty_max'] = sanitize_text_field( $stock_qty_max );
		}

		$menu_order_min = $request->get_param( 'menu_order_min' );
		if ( null !== $menu_order_min && '' !== $menu_order_min ) {
			$filters['menu_order_min'] = sanitize_text_field( $menu_order_min );
		}

		$menu_order_max = $request->get_param( 'menu_order_max' );
		if ( null !== $menu_order_max && '' !== $menu_order_max ) {
			$filters['menu_order_max'] = sanitize_text_field( $menu_order_max );
		}

		$manage_stock = $request->get_param( 'manage_stock' );
		if ( ! empty( $manage_stock ) ) {
			$filters['manage_stock'] = array_filter( array_map( 'sanitize_text_field', explode( ',', $manage_stock ) ) );
		}

		$backorders = $request->get_param( 'backorders' );
		if ( ! empty( $backorders ) ) {
			$filters['backorders'] = array_filter( array_map( 'sanitize_text_field', explode( ',', $backorders ) ) );
		}

		$date_params = [
			'date_created_after',
			'date_created_before',
			'date_modified_after',
			'date_modified_before',
			'sale_start_after',
			'sale_start_before',
			'sale_end_after',
			'sale_end_before',
			'image_date_after',
			'image_date_before',
		];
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
				// sanitize_text_field(), not sanitize_key(): WC registers non-Latin
				// attribute names verbatim (e.g. `pa_цвет`), which sanitize_key()
				// would collapse to `pa_`. This enforces the pa_* shape only;
				// existence is gated in Product_Service via taxonomy_exists().
				$sanitized_slug = sanitize_text_field( (string) $slug );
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

		// Server-side sort. Whitelisted by validate_orderby() against the service's
		// sort-spec table (Product_Service::get_sortable_columns()) at request time;
		// the service applies it through a posts_clauses ORDER BY override.
		$orderby = (string) $request->get_param( 'orderby' );
		$order   = (string) $request->get_param( 'order' );

		$service = new Product_Service();
		$data = $service->get_products( $page, $per_page, $include_variations, $filters, $orderby, $order );

		$response = rest_ensure_response( $data );
		$response->header( 'X-WP-Total', (string) $data['total'] );
		$response->header( 'X-WP-TotalPages', (string) $data['total_pages'] );

		return $response;
	}

	/**
	 * Targeted read of exact rows, independent of the active filters/pagination.
	 *
	 * Serves the failed-chunk reconcile: after a timed-out/500 batch chunk the
	 * client verifies the chunk's ids against authoritative rows, so the fetch
	 * must not depend on whether a committed row still matches the active filter.
	 * Deleted/unknown ids are simply ABSENT from the response (no 404 semantics);
	 * the client infers deletion. Capped at BATCH_LIMIT ids — the raw constant,
	 * not effective_batch_limit(): a lowered WRITE ceiling has no reason to
	 * shrink this read, and a failed chunk can never exceed the schema max.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response
	 */
	public function get_items_by_ids( $request ): \WP_REST_Response {
		$this->raise_resource_limits();

		$ids = $request->get_param( 'ids' );

		$service  = new Product_Service();
		$products = $service->get_products_by_ids( is_array( $ids ) ? $ids : [], self::BATCH_LIMIT );

		return rest_ensure_response( [ 'products' => $products ] );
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

		$limit = self::effective_batch_limit();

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
					// Canonical WP error `data` shape, carrying the CURRENT limit: the
					// client's localized batchLimit is a page-load snapshot, so it adopts
					// this value and re-chunks the retry below it (saveBatch.ts) instead
					// of failing identically forever when the filter lowered mid-session.
					'data'    => [
						'status' => 400,
						'limit'  => $limit,
					],
				],
				400
			);
		}

		$batch_id = $request->get_param( 'batch_id' );

		$service = new Product_Service();
		$results = $service->batch_update(
			$products,
			[ 'batch_id' => is_string( $batch_id ) ? $batch_id : null ]
		);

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
	 * `orderby` validate_callback: accepted values are the live sort-spec ids
	 * (Product_Service::get_sortable_columns()). Kept out of the schema `enum` on
	 * purpose — see the arg definition in get_collection_params().
	 *
	 * @param mixed            $value   Raw request value.
	 * @param \WP_REST_Request $request Incoming request.
	 * @param string           $param   Parameter name.
	 * @return true|\WP_Error
	 */
	public static function validate_orderby( $value, \WP_REST_Request $request, string $param ) {
		$columns = Product_Service::get_sortable_columns();
		if ( is_string( $value ) && in_array( $value, $columns, true ) ) {
			return true;
		}
		return new \WP_Error(
			'rest_invalid_param',
			sprintf(
				/* translators: 1: parameter name, 2: comma-separated accepted values */
				__( '%1$s is not one of %2$s.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				$param,
				implode( ', ', $columns )
			),
			[ 'status' => 400 ]
		);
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
				'default'           => Page_Size_Helper::DEFAULT_PAGE_SIZE,
				// Deliberately no 'minimum'/'maximum'/'validate_callback': an
				// out-of-range or malformed per_page must degrade to a clamped
				// value, never 400 the whole grid fetch. Page_Size_Helper::clamp
				// bounds every input (including non-scalars) without erroring, so
				// schema validation would only add a failure mode. The effective
				// maximum is filterable per site, which a static schema 'maximum'
				// could not express anyway.
				'sanitize_callback' => [ Page_Size_Helper::class, 'clamp' ],
			],
			'include_variations' => [
				'description'       => __( 'Include variations interleaved after parent products.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'type'              => 'boolean',
				'default'           => false,
				'sanitize_callback' => 'rest_sanitize_boolean',
			],
			'orderby' => [
				'description'       => __( 'Server-side sort column.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'type'              => 'string',
				'default'           => 'id',
				// Validated at REQUEST time, not as a schema `enum` captured at route
				// registration: get_sortable_columns() runs the wcabe_g2_sort_specs
				// filter, and an extension's specs can be derived from configuration
				// (Pro's ACF discovery). An eager enum would (a) pay that derivation on
				// every REST request site-wide — rest_api_init registers every route
				// for every request — and (b) publish the derived ids (field names,
				// meta keys) in the unauthenticated REST index. The accepted set is
				// still exactly get_sortable_columns(), read live, so schema and
				// service cannot drift.
				'validate_callback' => [ self::class, 'validate_orderby' ],
			],
			'order' => [
				'description'       => __( 'Server-side sort direction.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'type'              => 'string',
				'default'           => 'desc',
				'enum'              => [ 'asc', 'desc' ],
			],
			'search_name' => [
				'description'       => __( 'Search by product name.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			],
			'search_name_mode' => [
				'description'       => __( 'Title match mode: all (every word, default), any (any word), or phrase (exact phrase).', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'type'              => 'string',
				'default'           => 'all',
				'enum'              => Product_Service::TITLE_SEARCH_MODES,
				'sanitize_callback' => 'sanitize_text_field',
			],
			'search_sku' => [
				/* translators: %d: maximum number of comma-separated SKU values. */
				'description'       => sprintf( __( 'Search by SKU. Comma-separate multiple values to match any of them under the selected mode (capped at %d values).', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), Product_Service::SKU_SEARCH_MAX_TOKENS ),
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			],
			'search_sku_mode' => [
				'description'       => __( 'SKU match mode: contains, is_exactly, not_contains, starts_with, or ends_with. Comma-separated values match any of them (none of them for not_contains). Omit or send an empty string for the legacy behaviour: comma-separated = exact, single value = partial.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'type'              => 'string',
				'default'           => '',
				'enum'              => array_merge( [ '' ], Product_Service::SKU_SEARCH_MODES ),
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
			'product_url_operator' => [
				'description'       => __( 'Product URL filter operator.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'type'              => 'string',
				'default'           => 'contains',
				'enum'              => Product_Service::PRODUCT_URL_OPERATORS,
				'sanitize_callback' => 'sanitize_text_field',
			],
			'product_url_value' => [
				'description'       => __( 'Product URL filter value (substring).', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'type'              => 'string',
				// NOT sanitize_text_field: it strips percent-encoded octets (%20,
				// %2F), which are legitimate content in a URL substring search.
				'sanitize_callback' => [ View_Service::class, 'sanitize_url_filter_value' ],
			],
			'category' => [
				'description'       => __( 'Comma-separated category term IDs.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			],
			'tag' => [
				'description'       => __( 'Comma-separated tag term IDs.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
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
			'shipping_class' => [
				// No sanitize_callback: sanitize_text_field() strips percent-encoded
				// octets, which is exactly how WP stores non-ASCII term slugs
				// (sanitize_title() -> utf8_uri_encode()). That would silently reduce
				// e.g. a Cyrillic class's slug to '', match-noning every request for
				// it. Filter_Service::apply_shipping_class_param() is the real
				// sanitizer — sanitize_title() per comma-separated token.
				'description' => __( 'Comma-separated shipping class slugs.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'type'        => 'string',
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
			'cogs_min' => [
				'description'       => __( 'Minimum Cost of Goods filter.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => function( $value ) {
					if ( '' === $value ) {
						return true;
					}
					return is_numeric( $value ) ? true : new \WP_Error(
						'rest_invalid_param',
						__( 'Cost of Goods must be numeric.', 'wpmelon-advanced-bulk-edit-for-woocommerce' )
					);
				},
			],
			'cogs_max' => [
				'description'       => __( 'Maximum Cost of Goods filter.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => function( $value ) {
					if ( '' === $value ) {
						return true;
					}
					return is_numeric( $value ) ? true : new \WP_Error(
						'rest_invalid_param',
						__( 'Cost of Goods must be numeric.', 'wpmelon-advanced-bulk-edit-for-woocommerce' )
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
			'menu_order_min' => [
				'description'       => __( 'Minimum menu order filter.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => function( $value ) {
					// Integer-only (menu order is a whole number; may be negative) —
					// deliberately stricter than the decimal-allowing stock_qty filter.
					if ( '' === $value ) {
						return true;
					}
					return preg_match( '/^-?\d+$/', (string) $value ) ? true : new \WP_Error(
						'rest_invalid_param',
						__( 'Menu order must be a whole number.', 'wpmelon-advanced-bulk-edit-for-woocommerce' )
					);
				},
			],
			'menu_order_max' => [
				'description'       => __( 'Maximum menu order filter.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => function( $value ) {
					if ( '' === $value ) {
						return true;
					}
					return preg_match( '/^-?\d+$/', (string) $value ) ? true : new \WP_Error(
						'rest_invalid_param',
						__( 'Menu order must be a whole number.', 'wpmelon-advanced-bulk-edit-for-woocommerce' )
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
			'sale_start_after' => [
				'description'       => __( 'Filter products whose sale starts on or after this date (YYYY-MM-DD).', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => [ $this, 'validate_date_param' ],
			],
			'sale_start_before' => [
				'description'       => __( 'Filter products whose sale starts on or before this date (YYYY-MM-DD).', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => [ $this, 'validate_date_param' ],
			],
			'sale_end_after' => [
				'description'       => __( 'Filter products whose sale ends on or after this date (YYYY-MM-DD).', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => [ $this, 'validate_date_param' ],
			],
			'sale_end_before' => [
				'description'       => __( 'Filter products whose sale ends on or before this date (YYYY-MM-DD).', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => [ $this, 'validate_date_param' ],
			],
			'image_date_after' => [
				'description'       => __( 'Filter products whose featured image was uploaded on or after this date (YYYY-MM-DD).', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => [ $this, 'validate_date_param' ],
			],
			'image_date_before' => [
				'description'       => __( 'Filter products whose featured image was uploaded on or before this date (YYYY-MM-DD).', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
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
