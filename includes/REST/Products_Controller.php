<?php
/**
 * REST controller for products.
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\REST;

use WCABE_G2\Handlers\Page_Memory_Fatal_Handler;
use WCABE_G2\Helpers\Html_Loss_Detector;
use WCABE_G2\Helpers\Page_Size_Helper;
use WCABE_G2\Helpers\Permission_Helper;
use WCABE_G2\Helpers\Product_Helper;
use WCABE_G2\Services\Filter_Match_Exception;
use WCABE_G2\Services\Filter_Service;
use WCABE_G2\Services\Health_Check_Registry;
use WCABE_G2\Services\Page_Too_Large_Exception;
use WCABE_G2\Services\Product_Service;
use WCABE_G2\Services\Query_Failed_Exception;
use WCABE_G2\Services\Query_Timeout_Exception;
use WCABE_G2\Services\Review_Ask_Service;
use WCABE_G2\Services\View_Service;

defined( 'ABSPATH' ) || exit;

class Products_Controller extends \WP_REST_Controller {

	use Raises_Resource_Limits;

	/**
	 * Maximum number of products per batch request.
	 */
	const BATCH_LIMIT = 100;

	/**
	 * Maximum number of just-created products the products route keeps on top of
	 * the page (`pinned_ids`, #393). Mirrored by MAX_PINNED_PRODUCTS in
	 * assets/src/utils/products-query.ts; extra ids are dropped, never a 400.
	 */
	const PINNED_LIMIT = 100;

	/**
	 * Request param carrying the server-sort direction. Deliberately not `order`:
	 * third-party code on real sites treats any `?order=<x>` as an order id and
	 * redirects the request to its edit screen, so an ascending sort came back as
	 * wp-admin HTML (#254). `order` stays accepted as a legacy alias — see
	 * resolve_sort_direction().
	 */
	const SORT_DIR_PARAM = 'sort_dir';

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
		// Built once: it runs `wcabe_g2_rest_query_args` on every REST request.
		$collection_params = $this->get_collection_params();

		register_rest_route( $this->namespace, '/' . $this->rest_base, [
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_items' ],
				'permission_callback' => [ Permission_Helper::class, 'rest_permission_check' ],
				// `pinned_ids` belongs to this route only: added here rather than in
				// get_collection_params(), it stays out of get_filter_params() (the
				// variation count, bulk-job create) and of the export route (#393).
				'args'                => array_merge( $collection_params, [ 'pinned_ids' => self::pinned_ids_arg() ] ),
			],
		] );

		// The "with variations" row count for a filter set (#274), split from the
		// products list so page and sort changes do not re-run it.
		register_rest_route( $this->namespace, '/' . $this->rest_base . '/variation-count', [
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_variation_count' ],
				'permission_callback' => [ Permission_Helper::class, 'rest_permission_check' ],
				'args'                => $this->get_filter_params( $collection_params ),
			],
		] );

		// Pre-Apply preview for the description dialog (#248): runs the same
		// sanitiser the save runs, as the requesting user, so the dialog can list
		// what WordPress will remove before the value is staged. Read-only.
		register_rest_route( $this->namespace, '/' . $this->rest_base . '/sanitize-html', [
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'sanitize_html' ],
				'permission_callback' => [ Permission_Helper::class, 'rest_permission_check' ],
				'args'                => [
					// No sanitize_callback: the raw submitted HTML is the input under test.
					'value' => [
						'description'       => __( 'HTML to sanitise.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						'required'          => true,
						'type'              => 'string',
						'validate_callback' => 'rest_validate_request_arg',
					],
					// Optional: which field's save to preview (#336). Omitted, the
					// description rule applies, as before the field existed. Not
					// sanitize_key: an extension field's key keeps its case (#257).
					'field' => [
						'description'       => __( 'Field whose save to preview, e.g. purchase_note. Defaults to the description rule.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => 'rest_validate_request_arg',
					],
				],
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
	 * Preview what saving this HTML would store (#248), under the sanitiser of
	 * the named field's save (#336: the purchase note is filtered for everyone).
	 * An extension field (#257, Pro's ACF wysiwyg) is answered by its owner
	 * through `wcabe_g2_sanitize_html_preview`.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response `{ sanitized, losses: [{ type, tag, attribute, detail, message }] }`.
	 */
	public function sanitize_html( $request ): \WP_REST_Response {
		$field  = (string) $request->get_param( 'field' );
		$value  = (string) $request->get_param( 'value' );
		$result = self::extension_html_preview( $value, $field )
			?? Product_Service::sanitize_html_for_field( $field, $value );

		$losses = [];
		foreach ( $result['losses'] as $loss ) {
			$losses[] = $loss + [ 'message' => Html_Loss_Detector::describe( [ $loss ] )[0] ];
		}

		return new \WP_REST_Response(
			[
				'sanitized' => $result['value'],
				'losses'    => $losses,
			],
			200
		);
	}

	/**
	 * An extension's preview of its own HTML field's save (#257).
	 *
	 * `wcabe_g2_sanitize_html_preview( null, $value, $field )` returns the save's
	 * own result for a field the extension owns — `{ value, losses }` in
	 * Html_Loss_Detector's loss shape — or null to leave the field to Free's rule.
	 * Deliberately here and not in Product_Service::sanitize_html_for_field(),
	 * which the save also runs. A listener that throws or returns another shape
	 * gets Free's rule, never a 500: the preview is advisory, the save still
	 * reports what it removed.
	 *
	 * @param string $value Submitted HTML.
	 * @param string $field Field key as sent.
	 * @return array{value: string, losses: list<array{type: string, tag: string, attribute: string, detail: string}>}|null
	 */
	private static function extension_html_preview( string $value, string $field ): ?array {
		try {
			$result = apply_filters( 'wcabe_g2_sanitize_html_preview', null, $value, $field );
		} catch ( \Throwable $e ) {
			_doing_it_wrong(
				__METHOD__,
				esc_html( 'A wcabe_g2_sanitize_html_preview listener threw: ' . $e->getMessage() ),
				'1.0.0'
			);
			return null;
		}
		if ( null === $result ) {
			return null;
		}
		if ( ! self::is_html_preview_result( $result ) ) {
			_doing_it_wrong(
				__METHOD__,
				esc_html( 'wcabe_g2_sanitize_html_preview must return null or { value: string, losses: list of losses }.' ),
				'1.0.0'
			);
			return null;
		}
		return $result;
	}

	/**
	 * Whether a filter return is `{ value: string, losses: list }` whose every
	 * loss carries the string keys Html_Loss_Detector::describe() reads.
	 *
	 * @param mixed $result Filter return.
	 */
	private static function is_html_preview_result( $result ): bool {
		if ( ! is_array( $result ) || ! is_string( $result['value'] ?? null ) || ! is_array( $result['losses'] ?? null ) ) {
			return false;
		}
		if ( array_values( $result['losses'] ) !== $result['losses'] ) {
			return false;
		}
		foreach ( $result['losses'] as $loss ) {
			if ( ! is_array( $loss ) ) {
				return false;
			}
			foreach ( [ 'type', 'tag', 'attribute', 'detail' ] as $key ) {
				if ( ! is_string( $loss[ $key ] ?? null ) ) {
					return false;
				}
			}
		}
		return true;
	}

	/**
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_items( $request ) {
		$this->raise_resource_limits();

		$page     = absint( $request->get_param( 'page' ) ) ?: 1;
		// Clamped again here (the schema's sanitize_callback already ran) because
		// get_items() must hold the bound for any caller, including internal
		// dispatches that build a request without the registered schema.
		$per_page = Page_Size_Helper::clamp( $request->get_param( 'per_page' ) );
		$include_variations = (bool) $request->get_param( 'include_variations' );

		// A memory fatal the page build's budget could not prevent (#390) still
		// answers with the page-too-large error, not WordPress's generic one.
		Page_Memory_Fatal_Handler::arm( self::page_too_large_message( $include_variations ) );

		$filters = self::build_filters( $request );

		// Server-side sort. Whitelisted by validate_orderby() against the service's
		// sort-spec table (Product_Service::get_sortable_columns()) at request time;
		// the service applies it through a posts_clauses ORDER BY override.
		$orderby = (string) $request->get_param( 'orderby' );
		$order   = self::resolve_sort_direction( $request );

		// Normalised again for the same reason as per_page: an internal dispatch may
		// skip the schema's sanitize_callback.
		$pinned_ids = self::sanitize_pinned_ids( $request->get_param( 'pinned_ids' ) );

		$service = new Product_Service();
		try {
			$data = $service->get_products( $page, $per_page, $include_variations, $filters, $orderby, $order, $pinned_ids );
		} catch ( Page_Too_Large_Exception $e ) {
			// Before the RuntimeException catch: query_error() would report it as a
			// lost query scope.
			return self::page_too_large_error( $e, $include_variations );
		} catch ( \RuntimeException $e ) {
			return self::query_error( $e );
		}

		$response = rest_ensure_response( $data );
		$response->header( 'X-WP-Total', (string) $data['total'] );
		$response->header( 'X-WP-TotalPages', (string) $data['total_pages'] );

		return $response;
	}

	/**
	 * The plain message of a page too large for the server's memory (#390): the
	 * guard's error and the fatal backstop's.
	 *
	 * @param bool $include_variations Whether the page interleaves variations.
	 * @return string
	 */
	public static function page_too_large_message( bool $include_variations ): string {
		return $include_variations
			? __( 'This page has too many rows for your server\'s memory. Lower Products per page, filter to fewer products or turn off Include Variations.', 'wpmelon-advanced-bulk-edit-for-woocommerce' )
			: __( 'This page has too many rows for your server\'s memory. Lower Products per page or filter to fewer products.', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
	}

	/**
	 * The error for a page build the memory budget stopped (#390). A 400, like
	 * WordPress's own answer to a per_page above its limit: the request asks for
	 * more than this server can build, and a 4xx body survives proxies that
	 * replace 5xx pages. `fitted_products` is how many products were built before
	 * the stop, so the client can suggest a page size that fits.
	 *
	 * @param Page_Too_Large_Exception $e
	 * @param bool                     $include_variations
	 * @return \WP_Error
	 */
	public static function page_too_large_error( Page_Too_Large_Exception $e, bool $include_variations ): \WP_Error {
		return new \WP_Error(
			Page_Memory_Fatal_Handler::ERROR_CODE,
			self::page_too_large_message( $include_variations ),
			[
				'status'          => 400,
				'fitted_products' => $e->get_fitted_products(),
			]
		);
	}

	/**
	 * The variation rows the grid adds across all matching pages when variations
	 * are interleaved (#274). Split from get_items() because it re-runs the
	 * filtered query unpaginated: the client asks once per filter set, not once
	 * per page or sort.
	 *
	 * `variation_count` is null when the `wcabe_g2_compute_variation_total` filter
	 * switches the count off.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_variation_count( $request ) {
		$this->raise_resource_limits();

		$service = new Product_Service();
		try {
			$count = $service->get_variation_count( self::build_filters( $request ) );
		} catch ( \RuntimeException $e ) {
			return self::query_error( $e );
		}

		return rest_ensure_response( [
			'variation_count' => null === $count ? null : $count['variation_count'],
			'is_approximate'  => null === $count ? false : $count['is_approximate'],
		] );
	}

	/**
	 * The error for an exception the products query lets through: an extension
	 * filter that could not decide what matches (Filter_Match_Exception, #352) is
	 * a 400 carrying its message; a statement the server stopped at the time limit
	 * (Query_Timeout_Exception, #400) is `wcabe_g2_query_timeout`, one that failed
	 * otherwise (Query_Failed_Exception) `wcabe_g2_query_failed`; anything else is
	 * a lost query scope. Shared with the variation count, the bulk-job create
	 * route and the export route.
	 *
	 * @param \RuntimeException $e
	 * @return \WP_Error
	 */
	public static function query_error( \RuntimeException $e ): \WP_Error {
		if ( $e instanceof Filter_Match_Exception ) {
			return new \WP_Error( 'wcabe_g2_filter_match_failed', $e->getMessage(), [ 'status' => 400 ] );
		}
		if ( $e instanceof Query_Timeout_Exception ) {
			return self::query_timeout_error( $e );
		}
		if ( $e instanceof Query_Failed_Exception ) {
			return new \WP_Error(
				'wcabe_g2_query_failed',
				__( 'The database could not run the product query. Please try again. If it keeps happening, ask your host to check the database server.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				[
					'status' => 500,
					'detail' => $e->getMessage(),
				]
			);
		}
		return self::query_scope_lost_error( $e );
	}

	/**
	 * The error for a products statement the database server stopped at the time
	 * limit (#400). A 400, like the page-too-large error (#390): a 4xx body
	 * survives proxies that replace 5xx pages, and the same request fails the same
	 * way again, so the client does not retry it. `timeout_seconds` is the limit in
	 * whole seconds (at least 1); `orderby` the sort column, null when unsorted.
	 *
	 * @param Query_Timeout_Exception $e
	 * @return \WP_Error
	 */
	public static function query_timeout_error( Query_Timeout_Exception $e ): \WP_Error {
		$seconds = max( 1, (int) ceil( $e->get_timeout_ms() / 1000 ) );
		return new \WP_Error(
			'wcabe_g2_query_timeout',
			self::query_timeout_message( $seconds, '' !== $e->get_orderby() ),
			[
				'status'          => 400,
				'timeout_seconds' => $seconds,
				'orderby'         => '' === $e->get_orderby() ? null : $e->get_orderby(),
			]
		);
	}

	/**
	 * The plain message of a products statement stopped at the time limit (#400).
	 *
	 * @param int  $seconds The limit, in whole seconds.
	 * @param bool $sorted  Whether the query was sorted by a column.
	 * @return string
	 */
	public static function query_timeout_message( int $seconds, bool $sorted ): string {
		return $sorted
			? sprintf(
				/* translators: %d: a number of seconds. */
				_n(
					'Sorting the products took longer than %d second, so the database query was stopped. Sort by another column or filter to fewer products, then try again.',
					'Sorting the products took longer than %d seconds, so the database query was stopped. Sort by another column or filter to fewer products, then try again.',
					$seconds,
					'wpmelon-advanced-bulk-edit-for-woocommerce'
				),
				$seconds
			)
			: sprintf(
				/* translators: %d: a number of seconds. */
				_n(
					'Finding the matching products took longer than %d second, so the database query was stopped. Filter to fewer products and try again. If it keeps happening, ask your host to check the database server.',
					'Finding the matching products took longer than %d seconds, so the database query was stopped. Filter to fewer products and try again. If it keeps happening, ask your host to check the database server.',
					$seconds,
					'wpmelon-advanced-bulk-edit-for-woocommerce'
				),
				$seconds
			);
	}

	/**
	 * The service refuses to return a result set whose filters/sort it could not
	 * enforce (its query marker was stripped by another plugin). Surface that as an
	 * explicit error instead of a PHP fatal, so the grid shows a message rather
	 * than an unfiltered catalogue or a blank 500. Shared with the bulk-job
	 * create route, whose parent enumeration runs the same query.
	 *
	 * @param \RuntimeException $e
	 * @return \WP_Error
	 */
	public static function query_scope_lost_error( \RuntimeException $e ): \WP_Error {
		return new \WP_Error(
			'wcabe_g2_query_scope_lost',
			__( 'The product query could not be filtered because another plugin altered it. Check for plugins that rewrite WooCommerce product queries.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
			[
				'status' => 500,
				'detail' => $e->getMessage(),
			]
		);
	}

	/**
	 * Build the service's filters array from the request params. The one reader
	 * of filter params: the products list, the variation count and the CSV export
	 * (Export_Controller::extract_filters()) all call it, so all three apply the
	 * same filter set. The export once kept its own copy, which silently dropped
	 * the ID and description filters (#275). Static so the export controller can
	 * call it without an instance.
	 *
	 * @param \WP_REST_Request $request
	 * @return array
	 */
	public static function build_filters( \WP_REST_Request $request ): array {
		$filters = [];

		// Title (#352): the term is sanitized the way its operator keeps it, and
		// the operator travels only with a term ('contains' is the absent default).
		$search_name = $request->get_param( 'search_name' );
		if ( ! empty( $search_name ) ) {
			$search_name_operator   = Product_Service::normalize_title_operator( $request->get_param( 'search_name_operator' ) );
			$filters['search_name'] = Product_Service::sanitize_title_term( $search_name, $search_name_operator );
			if ( '' !== $filters['search_name'] && 'contains' !== $search_name_operator ) {
				$filters['search_name_operator'] = $search_name_operator;
			}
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
		// GTIN (#270). Strict '' test: "0" is a GTIN WooCommerce saves. The mode
		// travels only with a term; a missing or unknown one reads as 'contains'.
		$search_gtin = sanitize_text_field( (string) $request->get_param( 'search_gtin' ) );
		if ( '' !== $search_gtin ) {
			$filters['search_gtin'] = $search_gtin;
			$search_gtin_mode       = $request->get_param( 'search_gtin_mode' );
			if ( in_array( $search_gtin_mode, Product_Service::GTIN_SEARCH_MODES, true ) ) {
				$filters['search_gtin_mode'] = $search_gtin_mode;
			}
		}
		// Catalog Health check (#367): validated against the registry by the arg.
		$health_check = sanitize_key( (string) $request->get_param( 'health_check' ) );
		if ( '' !== $health_check ) {
			$filters['health_check'] = $health_check;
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
			// The schema enum is NOT enforced (the arg has its own sanitize_callback
			// and no validate_callback); Product_Service's whitelist is what rejects
			// an unknown operator, falling back to '='.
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
			$category_ids                 = array_filter( array_map( 'absint', explode( ',', $category ) ) );
			$filters['category']          = empty( $category_ids ) ? [ 0 ] : $category_ids;
			$filters['category_operator'] = $request->get_param( 'category_operator' ) ?: 'in';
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

		// Tax Status / Tax Class (#394): a param that is present but leaves no
		// token matches nothing, never the whole catalogue.
		$filters = Filter_Service::apply_tax_status_param( $request->get_param( 'tax_status' ), $filters );
		$filters = Filter_Service::apply_tax_class_param( $request->get_param( 'tax_class' ), $filters );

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
		return apply_filters( 'wcabe_g2_rest_request_filters', $filters, $request );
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
	 * @return \WP_REST_Response|\WP_Error A refusal for an application password (#441).
	 */
	public function batch_update( $request ): \WP_REST_Response|\WP_Error {
		$locked = Settings_Controller::screen_only_error();
		if ( null !== $locked ) {
			return $locked;
		}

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

		// The review ask counts a save once, however many chunks share its batch_id (#447).
		if ( in_array( true, array_column( $results, 'success' ), true ) ) {
			( new Review_Ask_Service() )->count_save( is_string( $batch_id ) && '' !== $batch_id ? 'save:' . $batch_id : null, time() );
		}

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
	 * Shared by the products, variations and export routes. WordPress validates
	 * args BEFORE it runs `permission_callback` (WP_REST_Server::dispatch() →
	 * has_valid_params(), and respond_to_request() skips the permission check
	 * once validation has failed), so for a caller without the capability this
	 * defers to the route's Permission_Helper::rest_permission_check() — the
	 * same can_manage() test — which answers 403. Otherwise a logged-out request
	 * would get the 400 below, listing every sortable id (Pro's ACF field names
	 * and custom meta keys included), and would run the spec derivation.
	 *
	 * @param mixed            $value   Raw request value.
	 * @param \WP_REST_Request $request Incoming request.
	 * @param string           $param   Parameter name.
	 * @return true|\WP_Error
	 */
	public static function validate_orderby( $value, \WP_REST_Request $request, string $param ) {
		if ( ! Permission_Helper::can_manage() ) {
			return true;
		}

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
	 * The server-sort direction of a products / variations / export request:
	 * SORT_DIR_PARAM when the caller sent a value, else the legacy `order` (#254).
	 *
	 * "Sent a value" is a non-empty string, not has_param(): an explicit JSON
	 * `null` skips WordPress's validation (it only validates non-null params) and
	 * is then sanitized to '', and must not shadow a valid `order`. SORT_DIR_PARAM
	 * has NO default on any route (see sort_dir_arg()) — a default would make it
	 * read non-empty on every request and always shadow `order`, which keeps its
	 * 'desc' default. Outside a real dispatch (tests calling a controller with a
	 * raw request) neither has a default and this returns '', which the service
	 * reads as the default sort.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return string 'asc', 'desc', or '' when neither param carries a value.
	 */
	public static function resolve_sort_direction( \WP_REST_Request $request ): string {
		$direction = self::sent_sort_dir( $request );
		return '' !== $direction ? $direction : (string) $request->get_param( 'order' );
	}

	/**
	 * The caller's SORT_DIR_PARAM value, or '' when it carries none (absent, null,
	 * empty, or not a string — the last two are rejected by its own validation).
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return string
	 */
	private static function sent_sort_dir( \WP_REST_Request $request ): string {
		$value = $request->get_param( self::SORT_DIR_PARAM );
		return is_string( $value ) ? $value : '';
	}

	/**
	 * Arg definition of `category_operator`, shared by the products and export routes
	 * (#147). NO `default`: the controllers read it only next to a present `category`
	 * and fall back to 'in' themselves. Validation is wired explicitly because an arg
	 * with its own sanitize_callback gets no schema validation from core, so an unknown
	 * mode is a 400 rather than a silent flip to the other set.
	 *
	 * @return array
	 */
	public static function category_operator_arg(): array {
		return [
			'description'       => __( 'Category filter mode: in (products in any of the categories, the default) or not_in (products in none of them).', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
			'type'              => 'string',
			'enum'              => Product_Service::CATEGORY_OPERATORS,
			'validate_callback' => 'rest_validate_request_arg',
			'sanitize_callback' => 'sanitize_text_field',
		];
	}

	/**
	 * Arg definition of `tax_status` (#394), shared by the products and export
	 * routes so the two cannot drift. Filter_Service::apply_tax_status_param() is
	 * the sanitizer (per token, with the match-none rule for junk).
	 *
	 * @return array
	 */
	public static function tax_status_arg(): array {
		return [
			'description' => __( 'Comma-separated tax statuses (taxable, shipping, none).', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
			'type'        => 'string',
		];
	}

	/**
	 * Arg definition of `tax_class` (#394), shared by the products and export
	 * routes. No sanitize_callback, for the reason `shipping_class` has none:
	 * sanitize_text_field() strips the percent-encoded octets of a non-Latin
	 * class slug. Filter_Service::apply_tax_class_param() is the sanitizer
	 * (sanitize_title() per token).
	 *
	 * @return array
	 */
	public static function tax_class_arg(): array {
		return [
			'description' => __( 'Comma-separated tax class tokens: standard, parent (Same as parent, variations) or a tax class slug.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
			'type'        => 'string',
		];
	}

	/**
	 * Arg definition of `id_operator`, shared by the products and export routes
	 * (#275) so its sanitiser cannot drift between them: sanitize_text_field()
	 * HTML-encodes `<` and `>`, which breaks the operator whitelist match in
	 * Product_Service, so strings pass through untouched.
	 *
	 * @return array
	 */
	public static function id_operator_arg(): array {
		return [
			'description'       => __( 'ID filter operator: =, >, <, >=, <=, or expression.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
			'type'              => 'string',
			'default'           => '=',
			'enum'              => [ '=', '>', '<', '>=', '<=', 'expression' ],
			'sanitize_callback' => static function ( $value ) {
				return is_string( $value ) ? $value : '=';
			},
		];
	}

	/**
	 * Arg definition of `search_name`, shared by the products and export routes
	 * (#352). The term is NOT sanitized here: build_filters() sanitizes it the way
	 * its operator keeps it (Product_Service::sanitize_title_term()), because
	 * sanitize_text_field() would mangle an extension operator's pattern
	 * (`(?<=…)`, `%25`) before anything reads it. The validator runs the
	 * extension operator's own check, so a bad pattern is a 400 on every route
	 * that takes the filter args.
	 *
	 * @return array
	 */
	public static function search_name_arg(): array {
		return [
			'description'       => __( 'Search by product name, matched under search_name_operator.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
			'type'              => 'string',
			'validate_callback' => [ self::class, 'validate_search_name' ],
			'sanitize_callback' => static function ( $value ) {
				return is_scalar( $value ) ? (string) $value : '';
			},
		];
	}

	/**
	 * Validate `search_name` against its operator (#352). Core runs validate
	 * callbacks before sanitize callbacks, so the operator is read raw here and
	 * normalized like build_filters() reads it. Free's operators accept any
	 * string; an extension operator's `validate` decides, and its WP_Error
	 * becomes core's `rest_invalid_param` 400 with the message under
	 * `params.search_name`.
	 *
	 * @param mixed            $value   The raw term.
	 * @param \WP_REST_Request $request The request.
	 * @param string           $param   The param name.
	 * @return true|\WP_Error
	 */
	public static function validate_search_name( $value, \WP_REST_Request $request, string $param ) {
		$valid = rest_validate_request_arg( $value, $request, $param );
		if ( true !== $valid || ! is_string( $value ) || '' === $value ) {
			return $valid;
		}

		// Read the operator as its own arg sanitizes it (sanitize_text_field()), so
		// the validator and build_filters() always resolve the same operator.
		$raw_operator = $request->get_param( 'search_name_operator' );
		$operator     = Product_Service::normalize_title_operator( is_scalar( $raw_operator ) ? sanitize_text_field( (string) $raw_operator ) : '' );
		$extension    = in_array( $operator, Product_Service::TITLE_SEARCH_OPERATORS, true )
			? null
			: ( Product_Service::title_search_extensions()[ $operator ] ?? null );
		if ( null === $extension || ! isset( $extension['validate'] ) ) {
			return true;
		}

		$result = call_user_func( $extension['validate'], Product_Service::sanitize_title_term( $value, $operator ) );
		return is_wp_error( $result ) ? $result : true;
	}

	/**
	 * Arg definition of `search_name_operator` (#352), shared by the products and
	 * export routes. No `enum` (an extension registers its own operators) and no
	 * `default`: build_filters() reads it only next to a present `search_name`,
	 * and a missing or unknown operator reads as 'contains'.
	 *
	 * @return array
	 */
	public static function search_name_operator_arg(): array {
		return [
			'description'       => __( 'Title match operator: contains (the default), is_exactly, not_contains, starts_with, ends_with, or one an extension registers. search_name_mode applies to contains and not_contains.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
			'type'              => 'string',
			'sanitize_callback' => 'sanitize_text_field',
		];
	}

	/**
	 * Arg definition of `search_gtin` (#270), shared by the products and export
	 * routes so the two cannot drift.
	 *
	 * @return array
	 */
	public static function search_gtin_arg(): array {
		return [
			/* translators: %d: maximum number of comma-separated GTIN values. */
			'description'       => sprintf( __( 'Search by GTIN, UPC, EAN, or ISBN. Comma-separate multiple values to match any of them under the selected mode (capped at %d values); spaces are ignored.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), Product_Service::SKU_SEARCH_MAX_TOKENS ),
			'type'              => 'string',
			'sanitize_callback' => 'sanitize_text_field',
		];
	}

	/**
	 * Arg definition of `health_check` (#367), shared by the products and export
	 * routes (and, through get_filter_params(), the variation-count and bulk-job
	 * create routes). Unlike the GTIN mode, an unknown id is a 400: it must never
	 * read as "no filter", which would widen an export or a bulk job to the whole
	 * catalogue. The validator runs on the raw value, before the sanitizer.
	 *
	 * @return array
	 */
	public static function health_check_arg(): array {
		return [
			'description'       => __( 'Catalog Health check id: only the products that have this problem.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
			'type'              => 'string',
			'validate_callback' => static function ( $value ) {
				if ( null === $value || '' === $value ) {
					return true;
				}
				if ( is_string( $value ) && null !== Health_Check_Registry::get( $value ) ) {
					return true;
				}
				return new \WP_Error( 'rest_invalid_param', __( 'Unknown Catalog Health check.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), [ 'status' => 400 ] );
			},
			'sanitize_callback' => 'sanitize_key',
		];
	}

	/**
	 * Arg definition of `search_gtin_mode` (#270), shared by the products and
	 * export routes. NO `default`: build_filters() reads it only next to a
	 * present `search_gtin`, and the service reads a missing or unknown mode as
	 * 'contains'. Like `search_sku_mode` on the same routes, the enum is not
	 * enforced (an arg with its own sanitize_callback gets no schema validation
	 * from core), so an unknown mode falls back instead of failing the request.
	 *
	 * @return array
	 */
	public static function search_gtin_mode_arg(): array {
		return [
			'description'       => __( 'GTIN match mode: contains (the default), is_exactly, not_contains, starts_with, or ends_with. Comma-separated values match any of them (none of them for not_contains).', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
			'type'              => 'string',
			'enum'              => Product_Service::GTIN_SEARCH_MODES,
			'sanitize_callback' => 'sanitize_text_field',
		];
	}

	/**
	 * Arg definition of a numeric range bound (price, COGS, stock quantity),
	 * shared by the products and export routes (#279). The export once declared
	 * these without a validator, so a non-numeric bound the grid rejects reached
	 * Product_Service there and was coerced: (float) 'abc' is a COGS / stock
	 * bound of 0, and wc_format_decimal() strips a price bound's non-digits.
	 *
	 * @param string $description     Arg description.
	 * @param string $invalid_message Error message for a non-numeric value.
	 * @return array
	 */
	public static function numeric_filter_arg( string $description, string $invalid_message ): array {
		return [
			'description'       => $description,
			'type'              => 'string',
			'sanitize_callback' => 'sanitize_text_field',
			'validate_callback' => static function ( $value ) use ( $invalid_message ) {
				if ( '' === $value ) {
					return true;
				}
				return is_numeric( $value ) ? true : new \WP_Error( 'rest_invalid_param', $invalid_message );
			},
		];
	}

	/**
	 * Arg definition of the products route's `pinned_ids` (#393): products the
	 * grid just created, returned on top of the page whether or not the filters
	 * match them. Accepts an array or a CSV string like /by-ids' `ids`, so no
	 * 'type' (an 'array' type would reject the CSV form before the sanitizer ran).
	 *
	 * @return array
	 */
	public static function pinned_ids_arg(): array {
		return [
			'description'       => __( 'Products to show on top of the page regardless of the filters, as an array or CSV string.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
			'sanitize_callback' => [ self::class, 'sanitize_pinned_ids' ],
		];
	}

	/**
	 * Positive, unique ids, at most PINNED_LIMIT, in request order. Through
	 * Product_Helper::normalize_product_ids() (intval + "> 0", never absint()).
	 *
	 * @param mixed $value Array, CSV string or nothing.
	 * @return int[]
	 */
	public static function sanitize_pinned_ids( $value ): array {
		if ( null === $value || '' === $value ) {
			return [];
		}
		$raw = is_array( $value )
			? $value
			: ( is_scalar( $value ) ? preg_split( '/[,\s]+/', (string) $value, -1, PREG_SPLIT_NO_EMPTY ) : [] );
		// Scalars only: intval() reads a nested array as 1, which would pin product 1.
		$raw = is_array( $raw ) ? array_filter( $raw, 'is_scalar' ) : [];
		return Product_Helper::normalize_product_ids( $raw, self::PINNED_LIMIT );
	}

	/**
	 * Arg definition of SORT_DIR_PARAM, shared by the products, variations and
	 * export routes so the no-default rule cannot drift between them.
	 *
	 * NO `default`: resolve_sort_direction() falls back to the legacy `order` only
	 * while SORT_DIR_PARAM reads empty. Validation is wired explicitly because an
	 * arg with its own sanitize_callback gets no schema validation from core.
	 *
	 * @return array
	 */
	public static function sort_dir_arg(): array {
		return [
			'description'       => __( 'Server-side sort direction.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
			'type'              => 'string',
			'enum'              => [ 'asc', 'desc' ],
			'validate_callback' => 'rest_validate_request_arg',
			'sanitize_callback' => 'sanitize_text_field',
		];
	}

	/**
	 * Arg definition of the legacy `order` alias, shared by the same three routes.
	 *
	 * @return array
	 */
	public static function legacy_order_arg(): array {
		return [
			'description'       => __( 'Deprecated alias of sort_dir, used only when sort_dir is absent.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
			'type'              => 'string',
			'default'           => 'desc',
			'enum'              => [ 'asc', 'desc' ],
			'validate_callback' => [ self::class, 'validate_legacy_order' ],
			'sanitize_callback' => 'sanitize_text_field',
		];
	}

	/**
	 * `order` validate_callback: the enum is enforced only while `order` is the
	 * direction in use. When the caller also sent SORT_DIR_PARAM, `order` is
	 * ignored by resolve_sort_direction(), so a stray value — e.g. third-party
	 * code appending an `order` of its own, the #254 conflict class — must not
	 * 400 an otherwise valid request. An invalid SORT_DIR_PARAM still fails on
	 * its own validation.
	 *
	 * @param mixed            $value   Raw request value.
	 * @param \WP_REST_Request $request Incoming request.
	 * @param string           $param   Parameter name.
	 * @return true|\WP_Error
	 */
	public static function validate_legacy_order( $value, \WP_REST_Request $request, string $param ) {
		if ( '' !== self::sent_sort_dir( $request ) ) {
			return true;
		}
		return rest_validate_request_arg( $value, $request, $param );
	}

	/**
	 * The collection params minus paging, sort and include_variations: the filter
	 * args alone, including any an extension adds through `wcabe_g2_rest_query_args`.
	 * Used by the variation count, whose result depends on the filters only.
	 *
	 * @param array|null $collection_params get_collection_params(), when the caller
	 *                                      already built it.
	 * @return array
	 */
	public function get_filter_params( ?array $collection_params = null ): array {
		return array_diff_key(
			$collection_params ?? $this->get_collection_params(),
			array_flip( [ 'page', 'per_page', 'include_variations', 'orderby', self::SORT_DIR_PARAM, 'order' ] )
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
			// Shared with the variations and export routes — see sort_dir_arg().
			self::SORT_DIR_PARAM => self::sort_dir_arg(),
			'order'              => self::legacy_order_arg(),
			// Shared with the export route (#352).
			'search_name'          => self::search_name_arg(),
			'search_name_operator' => self::search_name_operator_arg(),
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
			// Shared with the export route (#270).
			'search_gtin' => self::search_gtin_arg(),
			'search_gtin_mode' => self::search_gtin_mode_arg(),
			// Shared with the export route (#367).
			'health_check' => self::health_check_arg(),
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
			'id_operator' => self::id_operator_arg(),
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
			'category_operator' => self::category_operator_arg(),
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
			'tax_status' => self::tax_status_arg(),
			'tax_class'  => self::tax_class_arg(),
			'price_min' => self::numeric_filter_arg(
				__( 'Minimum price filter.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				__( 'Price must be numeric.', 'wpmelon-advanced-bulk-edit-for-woocommerce' )
			),
			'price_max' => self::numeric_filter_arg(
				__( 'Maximum price filter.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				__( 'Price must be numeric.', 'wpmelon-advanced-bulk-edit-for-woocommerce' )
			),
			'cogs_min' => self::numeric_filter_arg(
				__( 'Minimum Cost of Goods filter.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				__( 'Cost of Goods must be numeric.', 'wpmelon-advanced-bulk-edit-for-woocommerce' )
			),
			'cogs_max' => self::numeric_filter_arg(
				__( 'Maximum Cost of Goods filter.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				__( 'Cost of Goods must be numeric.', 'wpmelon-advanced-bulk-edit-for-woocommerce' )
			),
			'stock_qty_min' => self::numeric_filter_arg(
				__( 'Minimum stock quantity filter.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				__( 'Stock quantity must be numeric.', 'wpmelon-advanced-bulk-edit-for-woocommerce' )
			),
			'stock_qty_max' => self::numeric_filter_arg(
				__( 'Maximum stock quantity filter.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				__( 'Stock quantity must be numeric.', 'wpmelon-advanced-bulk-edit-for-woocommerce' )
			),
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
