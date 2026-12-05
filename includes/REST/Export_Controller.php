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
use WCABE_G2\Services\Filter_Match_Exception;
use WCABE_G2\Services\Product_Service;
use WCABE_G2\Services\Query_Failed_Exception;
use WCABE_G2\Services\Query_Timeout_Exception;
use WCABE_G2\Services\View_Service;

defined( 'ABSPATH' ) || exit;

class Export_Controller extends \WP_REST_Controller {

	use Raises_Resource_Limits;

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
						// NOT absint: absint( -7 ) is 7, which would export an unrelated
						// product. Normalising here keeps the route consistent with the
						// service contract (positive ints, deduped, first occurrence wins).
						'sanitize_callback' => function ( $value ) {
							if ( ! is_array( $value ) ) {
								return [];
							}
							return Product_Helper::normalize_product_ids( $value );
						},
					],
					'include_variations' => [
						'description'       => __( 'Include variations.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						'type'              => 'boolean',
						'default'           => false,
						'sanitize_callback' => 'rest_sanitize_boolean',
					],
					// Shared with the products route (#352).
					'search_name'          => Products_Controller::search_name_arg(),
					'search_name_operator' => Products_Controller::search_name_operator_arg(),
					'search_name_mode'   => [
						'description'       => __( 'Title match mode: all (every word, default), any (any word), or phrase (exact phrase).', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						'type'              => 'string',
						'default'           => 'all',
						'enum'              => Product_Service::TITLE_SEARCH_MODES,
						'sanitize_callback' => 'sanitize_text_field',
					],
					'search_sku'         => [
						/* translators: %d: maximum number of comma-separated SKU values. */
						'description'       => sprintf( __( 'Search by SKU. Comma-separate multiple values to match any of them under the selected mode (capped at %d values).', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), Product_Service::SKU_SEARCH_MAX_TOKENS ),
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					],
					'search_sku_mode'    => [
						'description'       => __( 'SKU match mode: contains, is_exactly, not_contains, starts_with, or ends_with. Comma-separated values match any of them (none of them for not_contains). Omit or send an empty string for the legacy behaviour: comma-separated = exact, single value = partial.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						'type'              => 'string',
						'default'           => '',
						'enum'              => array_merge( [ '' ], Product_Service::SKU_SEARCH_MODES ),
						'sanitize_callback' => 'sanitize_text_field',
					],
					// Shared with the products route (#270).
					'search_gtin'        => Products_Controller::search_gtin_arg(),
					'search_gtin_mode'   => Products_Controller::search_gtin_mode_arg(),
					// Shared with the products route (#367).
					'health_check'       => Products_Controller::health_check_arg(),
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
					// Shared with the products route — its sanitiser must not
					// HTML-encode `<` / `>` (see Products_Controller::id_operator_arg()).
					'id_operator'        => Products_Controller::id_operator_arg(),
					'id_value'           => [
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
					'product_url_value'  => [
						'description'       => __( 'Product URL filter value (substring).', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						'type'              => 'string',
						// NOT sanitize_text_field: it strips percent-encoded octets.
						'sanitize_callback' => [ View_Service::class, 'sanitize_url_filter_value' ],
					],
					'category'           => [
						'description'       => __( 'Comma-separated category IDs.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					],
					'category_operator'  => Products_Controller::category_operator_arg(),
					'tag'                => [
						'description'       => __( 'Comma-separated tag term IDs.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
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
					'shipping_class'     => [
						// No sanitize_callback: sanitize_text_field() strips percent-encoded
						// octets, which is exactly how WP stores non-ASCII term slugs
						// (sanitize_title() -> utf8_uri_encode()). That would silently
						// reduce e.g. a Cyrillic class's slug to '', match-noning every
						// export for it. Filter_Service::apply_shipping_class_param() is
						// the real sanitizer — sanitize_title() per comma-separated token.
						'description' => __( 'Comma-separated shipping class slugs.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						'type'        => 'string',
					],
					// Shared with the products route (#394).
					'tax_status'         => Products_Controller::tax_status_arg(),
					'tax_class'          => Products_Controller::tax_class_arg(),
					// Numeric range bounds share the grid's definitions so a non-numeric
					// value is a 400 here too (see Products_Controller::numeric_filter_arg()).
					'price_min'          => Products_Controller::numeric_filter_arg(
						__( 'Minimum price filter.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						__( 'Price must be numeric.', 'wpmelon-advanced-bulk-edit-for-woocommerce' )
					),
					'price_max'          => Products_Controller::numeric_filter_arg(
						__( 'Maximum price filter.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						__( 'Price must be numeric.', 'wpmelon-advanced-bulk-edit-for-woocommerce' )
					),
					'stock_qty_min'      => Products_Controller::numeric_filter_arg(
						__( 'Minimum stock quantity filter.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						__( 'Stock quantity must be numeric.', 'wpmelon-advanced-bulk-edit-for-woocommerce' )
					),
					'stock_qty_max'      => Products_Controller::numeric_filter_arg(
						__( 'Maximum stock quantity filter.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						__( 'Stock quantity must be numeric.', 'wpmelon-advanced-bulk-edit-for-woocommerce' )
					),
					'menu_order_min'     => [
						'description'       => __( 'Minimum menu order filter.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => function ( $value ) {
							if ( '' === $value ) {
								return true;
							}
							return preg_match( '/^-?\d+$/', (string) $value ) ? true : new \WP_Error(
								'rest_invalid_param',
								__( 'Menu order must be a whole number.', 'wpmelon-advanced-bulk-edit-for-woocommerce' )
							);
						},
					],
					'menu_order_max'     => [
						'description'       => __( 'Maximum menu order filter.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => function ( $value ) {
							if ( '' === $value ) {
								return true;
							}
							return preg_match( '/^-?\d+$/', (string) $value ) ? true : new \WP_Error(
								'rest_invalid_param',
								__( 'Menu order must be a whole number.', 'wpmelon-advanced-bulk-edit-for-woocommerce' )
							);
						},
					],
					'cogs_min'           => Products_Controller::numeric_filter_arg(
						__( 'Minimum Cost of Goods filter.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						__( 'Cost of Goods must be numeric.', 'wpmelon-advanced-bulk-edit-for-woocommerce' )
					),
					'cogs_max'           => Products_Controller::numeric_filter_arg(
						__( 'Maximum Cost of Goods filter.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						__( 'Cost of Goods must be numeric.', 'wpmelon-advanced-bulk-edit-for-woocommerce' )
					),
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
					'orderby'            => [
						'description'       => __( 'Server-side sort column for a filtered export; the file streams in the same order as the grid. Ignored when product_ids is set — that export keeps the order of the ids given.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						'type'              => 'string',
						'default'           => 'id',
						// Validated at REQUEST time against the live sort-spec table, NOT
						// as a schema `enum` — see the `orderby` arg in
						// Products_Controller::get_collection_params() for why an eager
						// enum is wrong here (Pro spec derivation on every request, derived
						// ids published in the REST index).
						'validate_callback' => [ Products_Controller::class, 'validate_orderby' ],
					],
					// Shared with the products and variations routes — see
					// Products_Controller::sort_dir_arg().
					Products_Controller::SORT_DIR_PARAM => Products_Controller::sort_dir_arg(),
					'order'              => Products_Controller::legacy_order_arg(),
					'delimiter'          => [
						'description'       => __( 'CSV field delimiter.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						'type'              => 'string',
						'default'           => 'comma',
						'enum'              => array_keys( Export_Service::DELIMITERS ),
						// Hand-registered args get NO default validate_callback (core only
						// injects rest_validate_request_arg for schema-derived args), and an
						// explicit sanitize_callback suppresses rest_parse_request_arg's
						// schema validation — without this line the enum is dead metadata
						// and an invalid delimiter silently falls back to comma instead of
						// being rejected with a 400.
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => 'sanitize_text_field',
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
	 * On success: streams the CSV and terminates with exit() — NOT wp_die(). That is why
	 * this method itself has no test coverage: rest_do_request() from PHPUnit would kill
	 * the process. Everything except the header/stream/exit tail lives in
	 * build_csv_stream(), which IS testable; keep new logic there (or in the service)
	 * rather than here.
	 * On error: returns WP_REST_Response with JSON error body.
	 *
	 * Note the one thing this method cannot guarantee: once fpassthru() has started,
	 * a failure mid-transfer can no longer be converted into a JSON error. The
	 * fail-loud writes in Export_Service ensure the buffer is COMPLETE before any
	 * header is sent, which is the strongest guarantee available short of buffering
	 * to a real temp file and sending Content-Length.
	 *
	 * Catches \Throwable, not just \RuntimeException: build_csv_stream() also runs
	 * third-party format filters (Pro's ACF reads, for one), and a bug there must
	 * still surface as a JSON error the frontend can render — not an uncaught fatal
	 * that WP's REST fatal handler turns into a bodyless/HTML 500 with no message,
	 * which is the exact failure mode #177 is about. The original error is logged
	 * so the underlying bug stays visible to whoever reads the PHP error log.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|void
	 */
	public function export( \WP_REST_Request $request ) {
		$this->raise_resource_limits();

		try {
			$stream = $this->build_csv_stream( $request );
		} catch ( Filter_Match_Exception | Query_Timeout_Exception | Query_Failed_Exception $e ) {
			// An extension filter could not decide what matches (#352), or the
			// products statement ran out of its time limit or failed (#400): the
			// grid's own error, rather than the generic failure below.
			return Products_Controller::query_error( $e );
		} catch ( \Throwable $e ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- no logging abstraction exists in this codebase (grepped); this is the standard PHP fallback so the underlying cause isn't lost once it's converted to a generic JSON message below.
			error_log( sprintf( 'WCABE G2 export failed: %s', $e->getMessage() ) );

			return new \WP_REST_Response(
				[
					'code'    => 'export_failed',
					'message' => __( 'Export failed while generating the CSV file.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				],
				500
			);
		}

		$handle = $stream['handle'];
		$count  = $stream['count'];

		if ( 0 === $count ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closing the in-memory php://temp stream from build_csv_stream().
			fclose( $handle );

			return new \WP_REST_Response(
				[
					'code'    => 'no_products',
					'message' => __( 'No products found to export.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				],
				404
			);
		}

		// Checked BEFORE any header is sent — this is the last point at which a
		// failure can still become a JSON error rather than a truncated 200.
		if ( ! rewind( $handle ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closing the in-memory php://temp stream from build_csv_stream().
			fclose( $handle );

			return new \WP_REST_Response(
				[
					'code'    => 'export_failed',
					'message' => __( 'Export failed while generating the CSV file.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				],
				500
			);
		}

		header( 'Content-Type: text/csv; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="wcabe-export.csv"' );
		header( 'X-WCABE-Export-Count: ' . $count );
		if ( $count >= self::MAX_EXPORT_ROWS ) {
			header( 'X-WCABE-Export-Capped: true' );
		}
		header( 'Cache-Control: no-cache, no-store, must-revalidate' );

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- streams a CSV-format response body produced by fputcsv() with proper RFC 4180 quoting; Content-Type is text/csv (set above), so HTML escaping is incorrect and would corrupt the output.
		fpassthru( $handle );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closing the in-memory php://temp stream from build_csv_stream().
		fclose( $handle );
		exit;
	}

	/**
	 * Build the CSV into a temporary stream.
	 *
	 * TEST SEAM: this is export() minus the headers/stream/exit tail, so PHPUnit can
	 * drive the whole collection → CSV bridge through a proxy subclass.
	 *
	 * The stream is php://temp (spills to disk past 2MB) rather than php://output:
	 * an error must still be able to return JSON, and a mid-loop failure must never
	 * emit a truncated 200 CSV.
	 *
	 * @param \WP_REST_Request $request
	 * @return array{handle: resource, count: int} Caller owns the handle and must fclose() it.
	 * @throws \RuntimeException When the stream cannot be opened or written.
	 */
	protected function build_csv_stream( \WP_REST_Request $request ): array {
		$columns            = $request->get_param( 'columns' );
		$product_ids        = $request->get_param( 'product_ids' );
		$include_variations = (bool) $request->get_param( 'include_variations' );

		// Outside real REST dispatch (e.g. integration tests calling this method with a
		// raw request) the route's schema default doesn't apply and get_param() returns
		// null; (string) null is '', which begin_csv() maps to comma via its unknown-name
		// fallback — no second default needed here.
		$delimiter = (string) $request->get_param( 'delimiter' );

		// Same outside-dispatch caveat, same resolution as Products_Controller: the
		// service treats '' as the default sort ('' has no sort spec; any non-'asc'
		// direction is DESC), so the raw strings pass straight through. Only the
		// filtered path sorts server-side — a product_ids export keeps the caller's
		// order, which the client already builds from the grid's display order (#225).
		$orderby = (string) $request->get_param( 'orderby' );
		$order   = Products_Controller::resolve_sort_direction( $request );

		$units = [
			'weight_unit'    => $request->get_param( 'weight_unit' ),
			'dimension_unit' => $request->get_param( 'dimension_unit' ),
		];

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- php://temp is an in-memory PHP stream (disk-backed past 2MB), not a filesystem operation; WP_Filesystem does not apply.
		$handle = fopen( 'php://temp', 'r+' );

		if ( false === $handle ) {
			throw new \RuntimeException( 'Unable to open a temporary stream for CSV export.' );
		}

		try {
			$export_service = new Export_Service();

			// begin_csv() once, write_rows() per chunk, all on the SAME instance — that
			// instance holds the resolved Pro column map every row write reads.
			$resolved = $export_service->begin_csv( $handle, $columns, true, $units, $delimiter );

			$sink = static function ( array $rows ) use ( $export_service, $handle, $resolved ): void {
				$export_service->write_rows( $handle, $rows, $resolved );
			};

			$service = new Product_Service();

			$count = ! empty( $product_ids )
				? $service->stream_products_by_ids( (array) $product_ids, self::MAX_EXPORT_ROWS, $sink )
				: $service->stream_products(
					$this->extract_filters( $request ),
					$include_variations,
					self::MAX_EXPORT_ROWS,
					$sink,
					null,
					$orderby,
					$order
				);
		} catch ( \Throwable $e ) {
			// Catch solely to release the handle — the caller never receives it, so
			// nothing else could close it. Rethrown unchanged.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closing the in-memory php://temp stream opened above.
			fclose( $handle );
			throw $e;
		}

		return [
			'handle' => $handle,
			'count'  => $count,
		];
	}

	/**
	 * The export's filter set: the grid's own builder, so a filtered export
	 * applies exactly the filters the grid applies. A hand-kept copy here once
	 * silently dropped the ID and description filters (#275).
	 *
	 * Protected rather than inlined as a TEST SEAM: export() itself ends in
	 * exit(), so it cannot run under PHPUnit — a test subclass exposes this
	 * method instead, which is what keeps the filter→CSV bridge covered.
	 *
	 * @param \WP_REST_Request $request
	 * @return array
	 */
	protected function extract_filters( \WP_REST_Request $request ): array {
		return Products_Controller::build_filters( $request );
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
