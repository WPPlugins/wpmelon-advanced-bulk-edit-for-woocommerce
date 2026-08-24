<?php
/**
 * Product service — business logic for product retrieval.
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\Services;

use WCABE_G2\Handlers\WP_Save_Hooks_Handler;
use WCABE_G2\Helpers\Product_Helper;

defined( 'ABSPATH' ) || exit;

class Product_Service {

	/** Allowed Title-search match modes. */
	public const TITLE_SEARCH_MODES = [ 'phrase', 'all', 'any' ];

	/** Allowed Product URL filter match modes (mirrors ProductUrlOperator in TS). */
	public const PRODUCT_URL_OPERATORS = [ 'contains', 'not_contains', 'starts_with', 'ends_with', 'is_empty', 'is_not_empty' ];

	/**
	 * Allowed SKU-search match modes (mirrors SkuSearchMode in TS).
	 *
	 * The empty string is deliberately NOT a member: it is the "auto" state,
	 * which routes to the legacy branch (comma-separated => exact IN, single
	 * term => substring LIKE). Keeping it out of the list means every
	 * `in_array( $mode, self::SKU_SEARCH_MODES, true )` gate treats auto and
	 * garbage identically — both fall back to legacy.
	 */
	public const SKU_SEARCH_MODES = [ 'contains', 'is_exactly', 'not_contains', 'starts_with', 'ends_with' ];

	/**
	 * Cap on the number of comma-separated tokens a SKU search term expands to.
	 *
	 * Unlike title search (10 words, a typo-tolerance affordance), pasting a
	 * large SKU list is a genuine bulk-edit workflow, so this is generous. It
	 * still exists because each token becomes its own LIKE/NOT LIKE clause,
	 * doubled again for the variation subquery when include_variations is on —
	 * an unbounded paste is a self-inflicted slow-query / DB-error risk on an
	 * otherwise `manage_woocommerce`-gated endpoint.
	 */
	public const SKU_SEARCH_MAX_TOKENS = 200;

	/**
	 * Whether a Product URL operator takes no value.
	 *
	 * These stay effective with an empty value, unlike every other text filter —
	 * callers must not gate them behind a truthiness check on the value.
	 *
	 * @param string $operator
	 * @return bool
	 */
	public static function is_product_url_empty_check( string $operator ): bool {
		return 'is_empty' === $operator || 'is_not_empty' === $operator;
	}

	/**
	 * Whether the Product URL filter is effective for a given operator/value pair.
	 *
	 * @param string $operator
	 * @param string $value
	 * @return bool
	 */
	public static function product_url_filter_is_effective( string $operator, string $value ): bool {
		return '' !== trim( $value ) || self::is_product_url_empty_check( $operator );
	}

	/**
	 * Normalise a raw search_sku_mode filter value to a known mode or '' (auto).
	 *
	 * Deliberately untyped: a direct service caller can put anything in the
	 * filter bag (an array from a malformed request shape, null, an int), and a
	 * `string` type hint would raise a TypeError before this could fall back.
	 * Every consumer — the SQL builder AND the per-variation matching mirrors —
	 * routes through here, so an invalid mode can never make the SQL take the
	 * legacy branch while variation narrowing takes a different one.
	 *
	 * @param mixed $mode Raw filter value.
	 * @return string One of self::SKU_SEARCH_MODES, or '' for auto/legacy.
	 */
	public static function normalize_sku_mode( $mode ): string {
		return is_string( $mode ) && in_array( $mode, self::SKU_SEARCH_MODES, true ) ? $mode : '';
	}

	/**
	 * Split a search_sku term into its comma-separated tokens.
	 *
	 * Filters on `'' !== $token` rather than array_filter()'s default
	 * truthiness: "0" is a valid WooCommerce SKU and must survive.
	 *
	 * Truncated to self::SKU_SEARCH_MAX_TOKENS. The cap lives HERE — not in the
	 * SQL builder alone — because this is the one function both the SQL builder
	 * and the PHP variation-narrowing mirror call to get their token list. A cap
	 * applied only on the SQL side would silently reopen the exact SQL/mirror
	 * divergence match modes were built to close: the query would ignore
	 * tokens past the limit while the mirror kept honouring all of them.
	 *
	 * @param string $term Raw (already sanitized) search_sku value.
	 * @return string[] Zero or more non-empty tokens, re-indexed, capped.
	 */
	private static function split_sku_term( string $term ): array {
		$tokens = array_map( 'sanitize_text_field', array_map( 'trim', explode( ',', $term ) ) );
		$tokens = array_values(
			array_filter(
				$tokens,
				static fn( string $token ): bool => '' !== $token
			)
		);
		return array_slice( $tokens, 0, self::SKU_SEARCH_MAX_TOKENS );
	}

	/** Signed 32-bit bounds for wp_posts.menu_order (a MySQL signed INT). */
	public const MENU_ORDER_MIN = -2147483648;
	public const MENU_ORDER_MAX = 2147483647;

	/**
	 * Private WP_Query marker scoping search_products()'s posts_join / posts_where callbacks
	 * to our own query. Without it those filters would apply to every WP_Query alive while
	 * they are registered — see the comment at the callbacks.
	 */
	private const REF_SEARCH_QUERY_VAR = 'wcabe_ref_search';

	/**
	 * Private WP_Query marker scoping get_products()'s Product URL posts_join / posts_where
	 * callbacks to our own query. Same rationale and shape as REF_SEARCH_QUERY_VAR above —
	 * see the comment at those callbacks.
	 */
	private const PRODUCT_URL_QUERY_VAR = 'wcabe_product_url_filter';

	/**
	 * Allowed editable fields per product type.
	 */
	private const ALLOWED_FIELDS = [
		'simple'   => [
			'name', 'sku', 'regular_price', 'sale_price', 'stock_quantity', 'stock_status', 'status', 'catalog_visibility',
			'cogs_value',
			'date_created',
			'categories', 'tags', 'description', 'short_description',
			'weight', 'length', 'width', 'height', 'shipping_class',
			'date_on_sale_from', 'date_on_sale_to',
			'featured', 'virtual', 'downloadable',
			'manage_stock', 'backorders',
			'image_id', 'gallery_image_ids',
			'upsell_ids', 'cross_sell_ids',
			'menu_order',
		],
		'variable' => [
			'name', 'sku', 'status', 'catalog_visibility',
			'cogs_value',
			'date_created',
			'categories', 'tags', 'description', 'short_description',
			'weight', 'length', 'width', 'height', 'shipping_class',
			'featured',
			'manage_stock', 'stock_quantity', 'stock_status', 'backorders',
			'image_id', 'gallery_image_ids',
			'upsell_ids', 'cross_sell_ids',
			'menu_order',
		],
		'variation' => [
			'sku', 'regular_price', 'sale_price', 'stock_quantity', 'stock_status', 'status',
			'cogs_value',
			'description',
			'weight', 'length', 'width', 'height', 'shipping_class',
			'date_on_sale_from', 'date_on_sale_to',
			'virtual', 'downloadable',
			'manage_stock', 'backorders',
			'image_id',
			'menu_order',
		],
		'grouped'  => [
			'name', 'sku', 'status', 'catalog_visibility',
			'date_created',
			'categories', 'tags', 'description', 'short_description',
			'featured',
			'image_id', 'gallery_image_ids',
			// Upsells only. WooCommerce hides Cross-sells on grouped and external products
			// (hide_if_grouped hide_if_external in its Linked Products metabox): cross-sells are
			// promoted in the CART, and neither type is ever added to the cart. Writing them
			// would persist meta that nothing ever renders. Upsells have no such restriction.
			'upsell_ids',
			'menu_order',
		],
		'external' => [
			'name', 'sku', 'regular_price', 'sale_price', 'stock_status', 'status', 'catalog_visibility',
			'cogs_value',
			'date_created',
			'categories', 'tags', 'description', 'short_description',
			'weight', 'length', 'width', 'height',
			'date_on_sale_from', 'date_on_sale_to',
			'featured', 'virtual', 'downloadable',
			'image_id', 'gallery_image_ids',
			// Upsells only — see the grouped note above.
			'upsell_ids',
			'menu_order',
			// External-only: the add-to-cart button label (WC_Product_External).
			'button_text',
			// External-only: the affiliate/destination link (WC_Product_External).
			'product_url',
		],
		// WooCommerce Product Bundles (third-party type, #137). The 'simple' list
		// minus virtual/downloadable — Bundles derives those from its own
		// "assembled/unassembled" settings, so direct writes would fight the plugin.
		// Prices and stock are valid: static-priced bundles store them natively.
		'bundle'   => [
			'name', 'sku', 'regular_price', 'sale_price', 'stock_quantity', 'stock_status', 'status', 'catalog_visibility',
			'cogs_value',
			'date_created',
			'categories', 'tags', 'description', 'short_description',
			'weight', 'length', 'width', 'height', 'shipping_class',
			'date_on_sale_from', 'date_on_sale_to',
			'featured',
			'manage_stock', 'backorders',
			'image_id', 'gallery_image_ids',
			'upsell_ids', 'cross_sell_ids',
			'menu_order',
		],
	];

	/**
	 * Conservative allowlist for product types with no curated ALLOWED_FIELDS
	 * entry (third-party types such as 'subscription', 'composite', 'booking').
	 * Type-agnostic post/taxonomy-level fields only — no prices, stock, or
	 * virtual/downloadable, because third-party types commonly derive those
	 * (e.g. Subscriptions syncs price from its own subscription fields).
	 * Cross-sells excluded for the same reason as grouped/external: we cannot
	 * know the type is cart-addable. Mirrored in the TS DEFAULT_EDITABLE_FIELDS
	 * (editable-fields.ts) — keep both in lockstep.
	 */
	private const DEFAULT_ALLOWED_FIELDS = [
		'name', 'sku', 'status', 'catalog_visibility',
		'date_created',
		'categories', 'tags', 'description', 'short_description',
		'weight', 'length', 'width', 'height', 'shipping_class',
		'featured',
		'image_id', 'gallery_image_ids',
		'upsell_ids',
		'menu_order',
	];

	/**
	 * Allowed status values per product type.
	 */
	private const ALLOWED_STATUSES = [
		'variation' => [ 'publish', 'private' ],
		'default'   => [ 'publish', 'draft', 'pending', 'private' ],
	];

	/**
	 * Allowed stock status values.
	 */
	private const ALLOWED_STOCK_STATUSES = [ 'instock', 'outofstock', 'onbackorder' ];

	/**
	 * Allowed catalog visibility values.
	 */
	private const ALLOWED_CATALOG_VISIBILITY = [ 'visible', 'catalog', 'search', 'hidden' ];

	/**
	 * Allowed backorders values.
	 */
	private const ALLOWED_BACKORDERS = [ 'no', 'notify', 'yes' ];

	/**
	 * All queryable product types: the WooCommerce natives plus every type a
	 * third-party plugin has registered via the product-type selector (e.g.
	 * 'bundle', 'subscription', 'composite'). The natives are merged in
	 * explicitly so a plugin that filters its own type out of
	 * wc_get_product_types() cannot hide native products from the grid.
	 *
	 * @return string[] Product type slugs.
	 */
	public static function get_known_product_types(): array {
		return array_values( array_unique( array_merge(
			[ 'simple', 'variable', 'grouped', 'external' ],
			array_map( 'strval', array_keys( wc_get_product_types() ) )
		) ) );
	}

	/**
	 * Variable-capable product types: 'variable' plus every registered type
	 * whose product class extends WC_Product_Variable (e.g. WC Subscriptions'
	 * 'variable-subscription'). These are the types whose rows carry variations
	 * the grid can count, interleave, and expand (#137 follow-up).
	 *
	 * Object-context checks use `instanceof \WC_Product_Variable` directly;
	 * this list serves the query paths (tax_query terms, SQL clauses) that run
	 * before any product object exists. Both derive from the same truth — the
	 * registered product class.
	 *
	 * Deliberately uncached: wc_get_product_types() is a filter call and
	 * get_product_classname() is cheap, and callers outside per-row loops keep
	 * the call count small.
	 *
	 * @return string[] Product type slugs.
	 */
	public static function get_variable_product_types(): array {
		$types = [ 'variable' ];

		foreach ( array_keys( wc_get_product_types() ) as $slug ) {
			$classname = \WC_Product_Factory::get_product_classname( 0, (string) $slug );
			if ( is_a( $classname, \WC_Product_Variable::class, true ) ) {
				$types[] = (string) $slug;
			}
		}

		return array_values( array_unique( $types ) );
	}

	/**
	 * Get paginated products.
	 *
	 * @param int    $page
	 * @param int    $per_page
	 * @param bool   $include_variations
	 * @param array  $filters Optional filter criteria.
	 * @param string $orderby Sort column: 'id' (default) or 'menu_order'.
	 * @param string $order   Sort direction: 'asc' or 'desc' (default).
	 * @return array
	 */
	public function get_products(
		int $page = 1,
		int $per_page = 100,
		bool $include_variations = false,
		array $filters = [],
		string $orderby = 'id',
		string $order = 'desc'
	): array {
		$query_result = $this->get_products_wc_crud( $page, $per_page, $filters, $include_variations, false, $orderby, $order );

		// Allow Pro to prime caches before per-product formatting.
		$product_ids = array_map( fn( $p ) => $p->get_id(), $query_result['products'] );
		do_action( 'wcabe_g2_before_format_products', $product_ids );

		// Prime the post cache for every attachment ID referenced on this page — the
		// gallery IDs and each product's featured image — in a single query, so that
		// wp_get_attachment_image_url() and get_image_upload_date() inside
		// format_product() hit the object cache instead of making individual DB
		// queries (N+1 prevention).
		$attachment_ids_to_prime = [];
		foreach ( $query_result['products'] as $product ) {
			$gids = $product->get_gallery_image_ids();
			if ( ! empty( $gids ) ) {
				array_push( $attachment_ids_to_prime, ...$gids );
			}
			// Both contexts: view feeds wp_get_attachment_image_url() (thumbnail_url),
			// edit/raw feeds get_image_upload_date() (image_date). They differ only
			// when a plugin hooks woocommerce_product_get_image_id; array_unique
			// below collapses them on every other site.
			$featured_id = (int) $product->get_image_id();
			if ( $featured_id > 0 ) {
				$attachment_ids_to_prime[] = $featured_id;
			}
			$raw_featured_id = (int) $product->get_image_id( 'edit' );
			if ( $raw_featured_id > 0 && $raw_featured_id !== $featured_id ) {
				$attachment_ids_to_prime[] = $raw_featured_id;
			}
		}
		if ( ! empty( $attachment_ids_to_prime ) ) {
			_prime_post_caches( array_unique( $attachment_ids_to_prime ), false, false );
		}

		// Batch-resolve every upsell/cross-sell ref on the page in one pass. Returns []
		// (and primes nothing) when no product on the page has refs, so stores that don't
		// use these fields pay nothing. Must be passed into format_product() explicitly —
		// array_map() would only pass one arg, and the null fallback would resolve each
		// product's refs individually, i.e. the N+1 this exists to prevent.
		$ref_map = Product_Helper::build_product_ref_map( $query_result['products'] );

		$formatted = array_map(
			static fn( $product ) => Product_Helper::format_product( $product, $ref_map ),
			$query_result['products']
		);

		// Interleave variations if requested.
		if ( $include_variations ) {
			// Batch-prime variation caches to prevent N+1 queries.
			// format_product() already called get_children() for variation_count,
			// so this second get_children() call returns from WC's internal cache.
			$children_map           = [];
			$variation_ids_to_prime = [];
			foreach ( $query_result['products'] as $product ) {
				// instanceof, not is_type('variable'): third-party variable
				// subclasses (variable-subscription, …) carry variations too (#137).
				if ( $product instanceof \WC_Product_Variable ) {
					$children = $product->get_children();
					$children_map[ $product->get_id() ] = $children;
					array_push( $variation_ids_to_prime, ...$children );
				}
			}
			if ( ! empty( $variation_ids_to_prime ) ) {
				$unique_variation_ids = array_unique( $variation_ids_to_prime );

				// Primes post objects, postmeta, and object term caches in ~3 batch
				// queries. Uses both flags = true intentionally: WC's data store reads
				// ALL postmeta per product (not specific keys), and extensions reading
				// from term/post-meta caches benefit from this priming.
				// Do not "optimize" to targeted key-specific priming — it would break
				// the broad cache coverage and cause individual queries to reappear.
				_prime_post_caches( $unique_variation_ids, true, true );

				// Prime attachment post caches for variation images so
				// wp_get_attachment_image_url() inside format_variation() doesn't
				// trigger per-image DB queries.
				$this->prime_variation_image_caches( $unique_variation_ids );
			}

			$formatted = $this->interleave_variations( $formatted, $filters, $children_map );
		}

		$response = [
			'products'    => $formatted,
			'total'       => $query_result['total'],
			'total_pages' => $query_result['total_pages'],
			'page'        => $page,
			'per_page'    => $per_page,
		];

		// Only compute the "with variations" total when the client asked for
		// variations — skipping it when include_variations=false keeps the common
		// case free of the extra queries. Allow disabling via filter for hosts
		// that see measurable load from the extra COUNT query.
		if (
			$include_variations
			&& (bool) apply_filters( 'wcabe_g2_compute_variation_total', true, $filters )
		) {
			$variation_total = $this->get_total_with_variations(
				(int) $query_result['total'],
				$filters
			);
			$response['total_with_variations']                = $variation_total['total'];
			$response['total_with_variations_is_approximate'] = $variation_total['is_approximate'];
		}

		return $response;
	}

	/**
	 * Get variations for a specific product.
	 *
	 * @param int $product_id
	 * @return array|\WP_Error
	 */
	public function get_variations( int $product_id ) {
		$product = wc_get_product( $product_id );

		if ( ! $product ) {
			return new \WP_Error(
				'product_not_found',
				__( 'Product not found.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				[ 'status' => 404 ]
			);
		}

		// instanceof, not is_type('variable'): accepts third-party variable
		// subclasses (variable-subscription, …) whose children are real
		// variations (#137).
		if ( ! $product instanceof \WC_Product_Variable ) {
			return new \WP_Error(
				'not_variable',
				__( 'Product is not a variable product.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				[ 'status' => 400 ]
			);
		}

		$children = $product->get_children();

		// Primes post objects, postmeta, and object term caches in ~3 batch
		// queries. Uses both flags = true intentionally: WC's data store reads
		// ALL postmeta per product (not specific keys), and Pro filter hooks
		// (ACF, custom meta, custom taxonomies) also read from these caches.
		// Do not "optimize" to targeted key-specific priming — it would break
		// the broad cache coverage and cause individual queries to reappear.
		if ( ! empty( $children ) ) {
			_prime_post_caches( $children, true, true );

			// Prime attachment post caches for variation images so
			// wp_get_attachment_image_url() inside format_variation() doesn't
			// trigger per-image DB queries.
			$this->prime_variation_image_caches( $children );
		}

		$variations = [];

		foreach ( $children as $child_id ) {
			$variation = wc_get_product( $child_id );
			if ( $variation && $variation->is_type( 'variation' ) ) {
				$variations[] = Product_Helper::format_variation( $variation );
			}
		}

		return $variations;
	}

	/**
	 * Default page size for stream_products() when the caller doesn't specify one.
	 *
	 * The variation-mode value is deliberately smaller. Page size bounds PARENTS,
	 * not emitted rows: get_products() primes and formats every variation of a
	 * page's parents before the stream can slice, so a variation-heavy page is the
	 * export's residual memory spike. 25 parents reduces the typical spike (a single
	 * parent with hundreds of variations can still exceed it).
	 */
	private const STREAM_PAGE_SIZE            = 100;
	private const STREAM_PAGE_SIZE_VARIATIONS = 25;

	/**
	 * Page through filtered products, handing each formatted page to $consumer.
	 *
	 * The export path's collection seam. Nothing accumulates here — each page is
	 * released before the next query runs — which is what keeps a 10k-row export
	 * inside a modest memory_limit. Lives in the service (not the controller)
	 * because Export_Controller::export() terminates with exit() and so cannot be
	 * reached from PHPUnit; this method is the covered half.
	 *
	 * $consumer is called once per NON-EMPTY page. Cache releases run for every
	 * page regardless, including pages that yielded nothing and pages whose
	 * collection or consumption threw.
	 *
	 * @param array    $filters            Sanitized filters.
	 * @param bool     $include_variations Interleave variations under their parents.
	 * @param int      $max_rows           Hard cap on total rows emitted.
	 * @param callable $consumer           fn( array $formatted_rows ): void
	 * @param int|null $per_page           Page size. Null = STREAM_PAGE_SIZE(_VARIATIONS).
	 * @return int Total rows emitted (0..$max_rows).
	 */
	public function stream_products(
		array $filters,
		bool $include_variations,
		int $max_rows,
		callable $consumer,
		?int $per_page = null
	): int {
		if ( $max_rows <= 0 ) {
			return 0;
		}

		if ( null === $per_page ) {
			$per_page = $include_variations ? self::STREAM_PAGE_SIZE_VARIATIONS : self::STREAM_PAGE_SIZE;
		}

		// The export never reads total_with_variations, but get_products() would run
		// an extra COUNT for it on EVERY page. Suppress it for the duration of the
		// loop. A unique closure, not __return_false: removing the shared string
		// callback could unhook a registration someone else made.
		$suppress_variation_total = static fn() => false;
		add_filter( 'wcabe_g2_compute_variation_total', $suppress_variation_total, 999 );

		$count = 0;
		$page  = 1;

		try {
			do {
				// Collection lives INSIDE the try: get_products() primes caches and runs
				// third-party format filters (Pro's ACF reads, for one), so a throw
				// during collection must still release what it allocated.
				try {
					$result      = $this->get_products( $page, $per_page, $include_variations, $filters );
					$rows        = $result['products'];
					$total_pages = (int) $result['total_pages'];

					// Detach the page from $result before the next query, or two pages
					// would be live at once.
					unset( $result );

					// Interleaved variations mean a page can overshoot the budget
					// mid-page. Slicing per page is equivalent to the old
					// accumulate-then-slice: slicing a concatenation at N is slicing the
					// last contributing page.
					$remaining = $max_rows - $count;
					if ( count( $rows ) > $remaining ) {
						$rows = array_slice( $rows, 0, $remaining );
					}

					$count += count( $rows );

					if ( ! empty( $rows ) ) {
						$consumer( $rows );
					}
				} finally {
					unset( $rows );
					Product_Helper::flush_runtime_cache();

					/**
					 * Fires after each export chunk has been consumed and released.
					 *
					 * Extensions (Pro) use this to drop their own request-local caches —
					 * ACF, for instance, retains every field value it reads for the whole
					 * request, which would otherwise grow with rows × fields.
					 */
					do_action( 'wcabe_g2_export_after_chunk' );
				}

				$page++;
			} while ( $count < $max_rows && $page <= $total_pages );
		} finally {
			remove_filter( 'wcabe_g2_compute_variation_total', $suppress_variation_total, 999 );
		}

		return $count;
	}

	/**
	 * Chunked variant of get_products_by_ids() — the "export selected rows" stream.
	 *
	 * Same contract as get_products_by_ids() (normalise, clamp BEFORE any read, drop
	 * non-products, prime once per batch), but only one chunk of WC_Product objects
	 * and formatted arrays is live at a time.
	 *
	 * One intentional difference: the shared ref map and the
	 * wcabe_g2_before_format_products batch span a chunk rather than the whole
	 * selection. Output is identical; selections over $chunk_size pay slightly more
	 * priming queries in exchange for bounded memory.
	 *
	 * @param int[]    $ids
	 * @param int      $max_rows   Hard cap on total rows emitted.
	 * @param callable $consumer   fn( array $formatted_rows ): void
	 * @param int      $chunk_size Ids per batch.
	 * @return int Total rows emitted (0..$max_rows).
	 */
	public function stream_products_by_ids(
		array $ids,
		int $max_rows,
		callable $consumer,
		int $chunk_size = 100
	): int {
		if ( $max_rows <= 0 ) {
			return 0;
		}

		// Clamp the NORMALISED list before any read, so a 50k-id request cannot fan out.
		$ids = Product_Helper::normalize_product_ids( $ids, $max_rows );

		if ( empty( $ids ) ) {
			return 0;
		}

		$count = 0;

		foreach ( array_chunk( $ids, max( 1, $chunk_size ) ) as $chunk ) {
			// Collection inside the try for the same reason as stream_products():
			// it primes caches and runs format filters before it can return.
			try {
				$rows   = $this->get_products_by_ids( $chunk, count( $chunk ) );
				$count += count( $rows );

				// A chunk of only dead ids yields nothing — but it still primed post
				// caches, so the release in finally still has work to do.
				if ( ! empty( $rows ) ) {
					$consumer( $rows );
				}
			} finally {
				unset( $rows );
				Product_Helper::flush_runtime_cache();

				/** This filter is documented in Product_Service::stream_products(). */
				do_action( 'wcabe_g2_export_after_chunk' );
			}
		}

		return $count;
	}

	/**
	 * Format an explicit list of product/variation IDs — the "export selected rows" path.
	 *
	 * Lives here, not in Export_Controller, for two reasons. It is product-collection logic,
	 * which is a service concern (the controller does route parsing and response shaping).
	 * And Export_Controller::export() terminates with exit(), so anything inlined there is
	 * unreachable from PHPUnit — this seam is what makes the selected-rows export testable.
	 *
	 * Contract, in order:
	 *   1. Normalise to positive ints, dedupe (FIRST occurrence wins), preserve caller order.
	 *      intval, not absint — absint( -7 ) is 7, which would export an unrelated product.
	 *   2. Clamp the NORMALISED list to $limit, before any read, so a 50k-id request cannot
	 *      fan out and so duplicates don't eat the budget.
	 *   3. Drop ids that are not a product or variation (deleted, or never one).
	 *   4. Prime once, then format once against ONE shared ref map — never per row.
	 *
	 * @param int[] $ids
	 * @param int   $limit Max rows to return.
	 * @return array[] Formatted product/variation arrays, in the caller's id order.
	 */
	public function get_products_by_ids( array $ids, int $limit ): array {
		if ( $limit <= 0 ) {
			return [];
		}

		$source_ids = Product_Helper::prime_product_caches( $ids, $limit );

		if ( empty( $source_ids ) ) {
			return [];
		}

		$wc_products = [];
		foreach ( $source_ids as $id ) {
			$wc_product = wc_get_product( $id );
			if ( $wc_product ) {
				$wc_products[] = $wc_product;
			}
		}

		if ( empty( $wc_products ) ) {
			return [];
		}

		// Same contract as get_products() and batch_update(): let Free's attribute handler and
		// Pro's taxonomy handler warm their caches before the formatting loop.
		do_action( 'wcabe_g2_before_format_products', array_map( static fn( $p ) => $p->get_id(), $wc_products ) );

		// ONE ref map for the whole selection. Formatting per product with no map would resolve
		// each row's refs individually — the N+1 this exists to prevent, up to $limit rows deep.
		$ref_map = Product_Helper::build_product_ref_map( $wc_products );

		$products = [];
		foreach ( $wc_products as $wc_product ) {
			$products[] = $wc_product->is_type( 'variation' )
				? Product_Helper::format_variation( $wc_product )
				: Product_Helper::format_product( $wc_product, $ref_map );
		}

		return $products;
	}

	/**
	 * Search products and variations for the linked-product picker.
	 *
	 * Deliberately NOT WC_Data_Store::search_products(). Core's query has three properties
	 * that are wrong for a picker:
	 *
	 *  1. It matches post_content and post_excerpt, and applies its LIMIT in SQL (ordered by
	 *     post_parent, post_title). A term appearing in a hundred product descriptions
	 *     therefore truncates the candidate set BEFORE any post-filter can run — the real
	 *     title/SKU match is never returned at all. Recall loss no downstream filter can fix.
	 *  2. It appends a numeric-ID hit AFTER its SQL exclusion and status filtering, with no
	 *     exclude check and no status check — so a numeric term defeats $exclude (a product
	 *     could offer itself as its own upsell) and resurrects drafts.
	 *  3. It surfaces the PARENTS of matching variations; a picker needs the variation itself.
	 *
	 * This searches exactly the three fields a picker should search — post_title, sku and
	 * global_unique_id (GTIN/EAN, which G1 never had) — so content-only matches cannot enter
	 * the candidate set by construction, and applies exclusion, post type and status
	 * uniformly, including to the numeric pin.
	 *
	 * Variations are included as selectable targets, matching WooCommerce core's own Linked
	 * Products metabox.
	 *
	 * @param string $term    Search term (title, SKU, GTIN, or a bare product ID).
	 * @param int[]  $exclude Product IDs to omit (e.g. the product being edited).
	 * @param int    $limit   Max results (clamped to 1..50).
	 * @return array[] Ordered ref descriptors: [ id, name, sku, type, status, missing ].
	 */
	public function search_products( string $term, array $exclude = [], int $limit = 30 ): array {
		global $wpdb;

		$term = trim( $term );
		if ( '' === $term ) {
			return [];
		}

		$exclude = array_values( array_filter( array_map( 'intval', $exclude ), static fn( $id ) => $id > 0 ) );
		$limit   = max( 1, min( $limit, 50 ) );

		// Same status vocabulary WooCommerce uses for its own product search: private
		// products are visible only to users who may edit them.
		$post_statuses = current_user_can( 'edit_private_products' )
			? [ 'private', 'publish' ]
			: [ 'publish' ];

		$like        = '%' . $wpdb->esc_like( $term ) . '%';
		$name_clause = $this->build_name_search_clause( $wpdb, $term, 'phrase' );

		// Both callbacks take the WP_Query and bail unless it carries our private marker.
		// posts_join / posts_where fire on EVERY WP_Query for as long as they are registered —
		// including any a third-party pre_get_posts listener spins up inside ours. Unscoped,
		// those queries would inherit our WHERE; and because the JOIN is added only once (the
		// strpos guard), a nested query could even receive the wcabe_ref_lookup WHERE WITHOUT
		// the JOIN and hard-fail on an unknown column. Same guard shape as
		// Pro_Revision_Filter_Handler::filter_post_mime_where().
		$join_callback = static function ( string $join, \WP_Query $query ) use ( $wpdb ): string {
			if ( ! $query->get( self::REF_SEARCH_QUERY_VAR ) ) {
				return $join;
			}
			if ( false === strpos( $join, 'wcabe_ref_lookup' ) ) {
				$join .= " LEFT JOIN {$wpdb->prefix}wc_product_meta_lookup AS wcabe_ref_lookup ON {$wpdb->posts}.ID = wcabe_ref_lookup.product_id ";
			}
			return $join;
		};

		$where_callback = static function ( string $where, \WP_Query $query ) use ( $wpdb, $name_clause, $like ): string {
			if ( ! $query->get( self::REF_SEARCH_QUERY_VAR ) ) {
				return $where;
			}
			$sku_clause = $wpdb->prepare(
				'( wcabe_ref_lookup.sku LIKE %s OR wcabe_ref_lookup.global_unique_id LIKE %s )',
				$like,
				$like
			);
			// Title OR SKU OR GTIN. No post_content, no post_excerpt — that is the point.
			return $where . " AND ( {$name_clause} OR {$sku_clause} ) ";
		};

		add_filter( 'posts_join', $join_callback, 10, 2 );
		add_filter( 'posts_where', $where_callback, 10, 2 );

		try {
			$query = new \WP_Query( [
				'post_type'                 => [ 'product', 'product_variation' ],
				'post_status'               => $post_statuses,
				'post__not_in'              => $exclude,
				'posts_per_page'            => $limit,
				'fields'                    => 'ids',
				'orderby'                   => 'title',
				'order'                     => 'ASC',
				// No total is consumed, so skip SQL_CALC_FOUND_ROWS.
				'no_found_rows'             => true,
				'ignore_sticky_posts'       => true,
				// resolve_product_ref_ids() primes exactly the caches it needs.
				'update_post_meta_cache'    => false,
				'update_post_term_cache'    => false,
				// The marker the two callbacks above key off. Private to us.
				self::REF_SEARCH_QUERY_VAR  => true,
			] );
			$ids = array_map( 'intval', (array) $query->posts );
		} finally {
			remove_filter( 'posts_join', $join_callback, 10 );
			remove_filter( 'posts_where', $where_callback, 10 );
		}

		// Numeric ID pin — our ID search; core does not offer one.
		//
		// ctype_digit(), NOT is_numeric(). is_numeric() also accepts '1.5', '1e3', '+12' and
		// '-7', every one of which is a legitimate SKU to search for — and absint('1e3') is
		// 1000, so searching for a SKU literally named "1e3" would pin an unrelated product
		// #1000 into the results. Core's search_products() has exactly this bug.
		//
		// Exclusion, post type and status are applied HERE, to the pin itself. Core appends
		// its numeric hit after those filters, which is precisely how a numeric term ends up
		// defeating $exclude and resurrecting drafts.
		if ( ctype_digit( $term ) ) {
			$pin_id = absint( $term );
			if ( $pin_id > 0 && ! in_array( $pin_id, $exclude, true ) ) {
				$pin_post = get_post( $pin_id );
				if (
					$pin_post
					&& in_array( $pin_post->post_type, [ 'product', 'product_variation' ], true )
					&& in_array( $pin_post->post_status, $post_statuses, true )
				) {
					array_unshift( $ids, $pin_id );
					// array_unique keeps the FIRST occurrence, so the pin stays on top.
					$ids = array_values( array_unique( $ids ) );
				}
			}
		}

		$ids = array_slice( $ids, 0, $limit );

		if ( empty( $ids ) ) {
			return [];
		}

		// Resolve the search HITS themselves. resolve_product_ref_ids(), never
		// build_product_ref_map() — the latter takes owners and would hand back each hit's
		// upsells instead of the hit.
		$map = Product_Helper::resolve_product_ref_ids( $ids );

		return array_values( array_filter( array_map(
			static fn( int $id ) => $map[ $id ] ?? null,
			$ids
		) ) );
	}

	/**
	 * Batch update products.
	 *
	 * @param array $items   Array of [ 'id' => int, 'changes' => array ].
	 * @param array $context Optional per-save context threaded through to the
	 *                       `wcabe_g2_before_product_save` hook. Shape: [ 'batch_id' => ?string ].
	 *                       Free reads nothing from it; extensions may.
	 * @return array Array of per-item results.
	 *
	 * Each item runs one "save cycle", identified by an opaque $save_token threaded
	 * through both the before- and after-save seams, so listeners can correlate the two
	 * halves of ONE cycle even when cycles nest — a save_post listener woken by the
	 * after-save seam can itself call batch_update() on the SAME product id, so post id
	 * alone does not identify a cycle. WP_Save_Hooks_Handler::finish_cycle() in the
	 * finally below is the guaranteed teardown for whatever the before-seam armed.
	 */
	public function batch_update( array $items, array $context = [] ): array {
		$results = [];
		// Successful saves, keyed by their index in $results. Formatting is deferred to
		// phase 2 (after the loop) so linked-product descriptors are built once, and built
		// fresh — see the comment there.
		$saved = [];

		// Batch-prime post, term, and meta caches for every target id in one pass so the
		// per-item wc_get_product() below — and any listener on wcabe_g2_before_product_save
		// that re-reads the product (e.g. Operation History's pre/post-image capture, which
		// formats each product twice) — hit warm caches instead of firing individual queries
		// per product. Same N+1-prevention rule get_products() follows; a no-op behaviorally.
		$prime_ids = [];
		foreach ( $items as $item ) {
			$prime_id = absint( $item['id'] ?? 0 );
			if ( $prime_id ) {
				$prime_ids[] = $prime_id;
			}
		}
		if ( ! empty( $prime_ids ) && function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( array_unique( $prime_ids ), true, true );
		}

		foreach ( $items as $item ) {
			$id      = absint( $item['id'] ?? 0 );
			$changes = $item['changes'] ?? [];

			if ( ! $id ) {
				$results[] = [
					'id'      => $id,
					'success' => false,
					'errors'  => [
						[ 'field' => '_general', 'value' => null, 'message' => __( 'Invalid product ID.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ) ],
					],
				];
				continue;
			}

			// Opaque, unique per save cycle. Generated before anything can fail so the
			// finally below always has a token to tear down with — even on paths that
			// never armed anything (finish_cycle() no-ops on an unknown token).
			$save_token = uniqid( 'wcabe_save_', true );

			try {
				$product = wc_get_product( $id );

				if ( ! $product ) {
					$results[] = [
						'id'      => $id,
						'success' => false,
						'errors'  => [
							[ 'field' => '_general', 'value' => null, 'message' => __( 'Product not found.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ) ],
						],
					];
					continue;
				}

				$type = $product->get_type();

				// Validate all changes before applying any.
				$validation        = $this->validate_item( $product, $changes );
				$allowed_fields    = $validation['allowed_fields'];
				$validation_errors = $validation['errors'];
				if ( ! empty( $validation_errors ) ) {
					$results[] = [
						'id'      => $id,
						'success' => false,
						'errors'  => $validation_errors,
					];
					continue;
				}

				$warnings = [];

				foreach ( $changes as $field => $value ) {
					if ( ! in_array( $field, $allowed_fields, true ) ) {
						$warnings[] = sprintf(
							/* translators: 1: field name, 2: product type */
							__( 'Field "%1$s" is not editable for %2$s products.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
							$field,
							$type
						);
						continue;
					}

					$this->apply_field_change( $product, $field, $value, $type );
				}

				// Pre-save snapshot, read before any listener can mutate the post. Passed to
				// the after-seam so listeners get the same $post_before WordPress hands to
				// wp_after_insert_post(). Post caches were primed for the whole batch above,
				// so this is a cache read, not a query.
				$post_before = get_post( $id );

				do_action( 'wcabe_g2_before_product_save', $product, $changes, $allowed_fields, $context, $save_token );

				$product->save();

				// THE WRITE HAS COMMITTED. Everything below is notification, and notification
				// must never be able to report a committed write as failed — the client would
				// surface it as an error and re-send rows that were in fact written.
				//
				// \Throwable, not \Exception: this seam wakes arbitrary third-party code (its
				// whole purpose is firing save_post for sync plugins), and the enclosing
				// catch below only takes \Exception — a listener raising Error/TypeError would
				// escape batch_update() entirely and 500 the request. Same rule, and the same
				// reasoning, as the formatting phase below.
				try {
					do_action( 'wcabe_g2_after_product_save', $product, $changes, $context, $post_before, $save_token );
				} catch ( \Throwable $t ) {
					$warnings[] = sprintf(
						/* translators: %s: error message from the third-party callback */
						__( 'The product was saved, but another plugin errored while being notified: %s', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						$t->getMessage()
					);
				}

				$result = [
					'id'      => $id,
					'success' => true,
					'data'    => null, // Filled in phase 2 below.
				];

				if ( ! empty( $warnings ) ) {
					$result['warnings'] = $warnings;
				}

				$results[] = $result;

				// Retain the saved object AND its slot in $results, so phase 2 can write
				// each formatted row back in place and the response order is preserved.
				$saved[ array_key_last( $results ) ] = $product;

			} catch ( \Exception $e ) {
				$results[] = [
					'id'      => $id,
					'success' => false,
					'errors'  => [
						[ 'field' => '_general', 'value' => null, 'message' => $e->getMessage() ],
					],
				];
			} finally {
				// Unconditional teardown for this cycle — runs on every exit path, including
				// the `continue`s above (validation failure, product not found) and any
				// exception. Deliberately a direct static call and NOT a do_action: a public
				// teardown hook would let a third-party Throwable escape this finally and
				// override an already-successful result, re-opening the exact failure mode
				// the after-seam's Throwable isolation just closed. Teardown is an internal
				// lifecycle detail, not an extension point.
				WP_Save_Hooks_Handler::finish_cycle( $save_token );
			}
		}

		// --- Phase 2: format every successful save against ONE freshly-built ref map. ---
		//
		// Deliberately after ALL saves, never before. A single batch can (a) give a product
		// new upsell IDs, and (b) rename or re-SKU a product that another row in the same
		// batch points at. A map built before the loop would miss (a) entirely and carry
		// stale descriptors for (b). save() invalidates each product's post cache, so the
		// re-prime inside resolve_product_ref_ids() reads post-write values.
		//
		// EVERY WRITE ABOVE HAS ALREADY COMMITTED. Formatting is presentation, so nothing below
		// may throw out of this method: an uncaught exception here becomes a 500 (no REST caller
		// wraps us), the client marks the whole chunk failed, and the user re-saves rows that
		// were in fact written. \Throwable, not \Exception — wcabe_g2_format_product is a public
		// filter and third-party callbacks raise Error/TypeError as readily as Exception.
		if ( ! empty( $saved ) ) {
			// Re-read every saved product before formatting. NOT an optimisation to be tidied away:
			//
			// WC_Data::apply_changes() (abstract-wc-data.php:907) merges with array_replace_recursive(),
			// and WC_Product does not override it. That merges ARRAY props by INDEX instead of
			// replacing them — so an array prop that SHRANK leaves the in-memory object corrupt after
			// save(). Upsells [A, B, C] → [B] persists [B] correctly, but the object is left holding
			// array_replace_recursive([A,B,C], [B]) === [B, B, C]. Formatting from that object hands
			// the grid a row contradicting the write that just succeeded, and the user watches the
			// link they removed come straight back. Same trap for gallery_image_ids, categories, tags
			// and attributes — every array prop, whenever the new value is shorter than the old.
			//
			// WooCommerce's own REST controller re-reads after save for exactly this reason
			// (WC_REST_CRUD_Controller::save_object). Priming first is what keeps it affordable: post
			// and meta for the whole batch come from one prime, so the per-product read stays off the
			// query path.
			$saved_ids = array_values( array_map( static fn( $p ) => $p->get_id(), $saved ) );
			Product_Helper::prime_product_caches( $saved_ids );

			foreach ( $saved as $index => $product ) {
				$reread = wc_get_product( $product->get_id() );
				if ( $reread ) {
					$saved[ $index ] = $reread;
				}
			}

			$ref_map = null;

			try {
				// Same contract as get_products(): let Free's attribute handler and Pro's
				// taxonomy handler warm their caches before a batch formatting loop, or their
				// per-product term lookups become the N+1 we just removed from ours.
				do_action( 'wcabe_g2_before_format_products', $saved_ids );

				$ref_map = Product_Helper::build_product_ref_map( $saved );
			} catch ( \Throwable $e ) {
				// null, NOT []. project_product_refs() does `$ref_map[$id] ?? missing_product_ref($id)`,
				// so an empty map would mark every ref DEAD and tell the user their upsells are
				// all broken. null makes format_product() self-resolve per product — an N+1, but
				// correct, on a path that should never fire.
				$ref_map = null;
			}

			foreach ( $saved as $index => $product ) {
				try {
					$results[ $index ]['data'] = $product->is_type( 'variation' )
						? Product_Helper::format_variation( $product )
						: Product_Helper::format_product( $product, $ref_map );
				} catch ( \Throwable $e ) {
					// The write committed, so `success` stays true — flipping it would strand the
					// pending change client-side and invite a duplicate re-send. Drop the key
					// rather than nulling it: BatchResult.data is declared OPTIONAL (absent), not
					// nullable. The client tolerates a missing data (useSave gates on
					// `item.success && item.data`, and clears the pending change either way), and
					// the background refetch supplies the true row.
					unset( $results[ $index ]['data'] );
				}
			}
		}

		return $results;
	}

	/**
	 * Resolve the effective field allowlist and validate a change set — WITHOUT
	 * applying anything.
	 *
	 * VALIDATION ONLY — zero side effects: no setters, no save, no hooks beyond
	 * the two established validation filters. Safe to call as a pure dry-run.
	 *
	 * Deliberate shared extension seam (the first since Phase A's $context arg
	 * on wcabe_g2_before_product_save): batch_update() runs its validation
	 * through this method, and Pro's Operation History pre-flight calls it
	 * directly so restorability is judged by the exact allowlist + validation
	 * pipeline that will perform the write — never by a reimplementation.
	 * Free functions identically without any caller besides batch_update().
	 *
	 * @param \WC_Product $product The product the changes target.
	 * @param array       $changes Field => value map (input vocabulary).
	 * @return array{allowed_fields: array, errors: array} allowed_fields is the
	 *                post-filter allowlist for the product's type; errors is an
	 *                array of [ 'field' => string, 'value' => mixed, 'message' => string ].
	 */
	public function validate_item( \WC_Product $product, array $changes ): array {
		$type           = $product->get_type();
		$allowed_fields = self::ALLOWED_FIELDS[ $type ] ?? self::DEFAULT_ALLOWED_FIELDS;
		$allowed_fields = apply_filters( 'wcabe_g2_allowed_fields', $allowed_fields, $product );

		$errors = $this->validate_changes( $product, $changes, $allowed_fields );
		$errors = apply_filters( 'wcabe_g2_validate_extra_fields', $errors, $product, $changes );

		return [
			'allowed_fields' => $allowed_fields,
			'errors'         => $errors,
		];
	}

	/**
	 * Validate all changes for a product before applying them.
	 *
	 * Returns an array of field-level errors, or an empty array if valid.
	 *
	 * @param \WC_Product $product
	 * @param array       $changes
	 * @param array       $allowed_fields
	 * @return array Array of [ 'field' => string, 'value' => mixed, 'message' => string ].
	 */
	private function validate_changes( \WC_Product $product, array $changes, array $allowed_fields ): array {
		$errors = [];
		$type = $product->get_type();

		foreach ( $changes as $field => $value ) {
			// Skip fields not in allowlist — those become warnings, not validation errors.
			if ( ! in_array( $field, $allowed_fields, true ) ) {
				continue;
			}

			// Price validation (COGS is a monetary cost — same numeric ≥ 0 rule).
			if ( in_array( $field, [ 'regular_price', 'sale_price', 'cogs_value' ], true ) ) {
				$sanitized = trim( (string) $value );
				if ( '' !== $sanitized ) {
					$decimal = wc_format_decimal( $sanitized );
					if ( ! is_numeric( $decimal ) || (float) $decimal < 0 ) {
						$errors[] = [
							'field'   => $field,
							'value'   => $value,
							'message' => sprintf(
								/* translators: %s: field name */
								__( '%s must be a positive number.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
								ucfirst( $field )
							),
						];
					}
				}
			} elseif ( 'stock_quantity' === $field ) {
				if ( null !== $value && '' !== $value && ! is_numeric( $value ) ) {
					$errors[] = [
						'field'   => $field,
						'value'   => $value,
						'message' => __( 'Stock quantity must be a valid number.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
					];
				}
			} elseif ( 'menu_order' === $field ) {
				// Menu order is a signed 32-bit integer (default 0). Empty is allowed
				// (treated as 0 on save). Decimals/non-numeric are rejected; so are
				// values outside the signed-INT range — WordPress runs MySQL non-strict,
				// so an out-of-range value would clamp silently on save.
				if ( null !== $value && '' !== $value ) {
					$str = (string) $value;
					if ( ! preg_match( '/^-?\d+$/', $str ) ) {
						$errors[] = [
							'field'   => $field,
							'value'   => $value,
							'message' => __( 'Menu order must be a whole number.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						];
					} elseif ( ! self::menu_order_in_int32_range( $str ) ) {
						$errors[] = [
							'field'   => $field,
							'value'   => $value,
							'message' => __( 'Menu order is out of range.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						];
					}
				}
			} elseif ( 'product_url' === $field ) {
				// External-product destination link. Policy (server authoritative):
				// - non-string (array/object) is rejected outright: esc_url_raw()
				//   would throw or a (string) cast would store the literal "Array";
				// - empty clears the field;
				// - otherwise valid iff esc_url_raw() keeps something, i.e. only
				//   disallowed protocols (javascript:, data:, ...) are rejected.
				//   Anything wp_allowed_protocols() permits (http, https, ftp,
				//   mailto, tel, ...) is accepted, matching WooCommerce's own
				//   product-data panel — being stricter would break bulk
				//   prepend/append over legitimately stored non-http values.
				//   Schemeless input ("example.com") is accepted and normalized to
				//   http:// on save.
				//
				// Validated against the TRIMMED value, matching what the write path
				// in apply_field_change() actually stores.
				if ( null !== $value && ! is_string( $value ) ) {
					$errors[] = [
						'field'   => $field,
						'value'   => $value,
						'message' => __( 'Product URL must be text.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
					];
				} elseif ( null !== $value && '' !== trim( $value ) && '' === esc_url_raw( trim( $value ) ) ) {
					$errors[] = [
						'field'   => $field,
						'value'   => $value,
						'message' => __( 'Product URL is not a valid URL.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
					];
				}
			} elseif ( in_array( $field, [ 'weight', 'length', 'width', 'height' ], true ) ) {
				// Weight/dimension validation.
				$sanitized = trim( (string) $value );
				if ( '' !== $sanitized ) {
					$decimal = wc_format_decimal( $sanitized );
					if ( ! is_numeric( $decimal ) ) {
						$errors[] = [
							'field'   => $field,
							'value'   => $value,
							'message' => sprintf(
								/* translators: %s: field name */
								__( 'Invalid numeric value for %s.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
								$field
							),
						];
					} elseif ( (float) $decimal < 0 ) {
						$errors[] = [
							'field'   => $field,
							'value'   => $value,
							'message' => sprintf(
								/* translators: %s: field name */
								__( '%s must be a positive number.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
								ucfirst( $field )
							),
						];
					}
				}
			} elseif ( 'date_created' === $field ) {
				// Publish date (post_date) — REQUIRED. Unlike sale dates it cannot be
				// emptied (every post has a post_date; an empty value would reset it to
				// "now" on save). Must be a valid Y-m-d or Y-m-d H:i:s (a bare date is
				// accepted for back-compat; WC pads it to 00:00:00). Future dates are allowed.
				$sanitized = sanitize_text_field( (string) $value );
				if ( '' === $sanitized ) {
					$errors[] = [
						'field'   => $field,
						'value'   => $value,
						'message' => __( 'Published date cannot be empty.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
					];
				} elseif ( ! preg_match( '/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}:\d{2})?$/', $sanitized ) ) {
					$errors[] = [
						'field'   => $field,
						'value'   => $value,
						'message' => __( 'Invalid date format for Published on. Expected YYYY-MM-DD or YYYY-MM-DD HH:MM:SS.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
					];
				} else {
					$parts = explode( '-', substr( $sanitized, 0, 10 ) );
					$valid = checkdate( (int) $parts[1], (int) $parts[2], (int) $parts[0] );
					if ( $valid && strlen( $sanitized ) > 10 ) {
						// Time part present: the regex guarantees an exact HH:MM:SS shape.
						list( $h, $i, $s ) = array_map( 'intval', explode( ':', substr( $sanitized, 11 ) ) );
						$valid = ( $h <= 23 && $i <= 59 && $s <= 59 );
					}
					if ( ! $valid ) {
						$errors[] = [
							'field'   => $field,
							'value'   => $value,
							'message' => __( 'Invalid date for Published on.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						];
					}
				}
			} elseif ( in_array( $field, [ 'date_on_sale_from', 'date_on_sale_to' ], true ) ) {
				// Date validation — must be empty or Y-m-d format.
				$sanitized = sanitize_text_field( (string) $value );
				if ( '' !== $sanitized && ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $sanitized ) ) {
					$errors[] = [
						'field'   => $field,
						'value'   => $value,
						'message' => sprintf(
							/* translators: %s: field name */
							__( 'Invalid date format for %s. Expected YYYY-MM-DD.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
							$field
						),
					];
				} elseif ( '' !== $sanitized ) {
					$parts = explode( '-', $sanitized );
					if ( ! checkdate( (int) $parts[1], (int) $parts[2], (int) $parts[0] ) ) {
						$errors[] = [
							'field'   => $field,
							'value'   => $value,
							'message' => sprintf(
								/* translators: %s: field name */
								__( 'Invalid date for %s.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
								$field
							),
						];
					}
				}
			} elseif ( in_array( $field, [ 'categories', 'tags' ], true ) ) {
				if ( ! is_array( $value ) ) {
					$errors[] = [
						'field'   => $field,
						'value'   => $value,
						'message' => __( 'Must be an array of terms.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
					];
				} else {
					foreach ( $value as $term_data ) {
						if ( ! is_array( $term_data ) || ( ! isset( $term_data['id'] ) && ! isset( $term_data['name'] ) ) ) {
							$errors[] = [
								'field'   => $field,
								'value'   => $value,
								'message' => __( 'Invalid term data format.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
							];
							break;
						}
					}
				}
			} elseif ( 'image_id' === $field ) {
				$int_val = (int) $value;
				if ( $int_val < 0 ) {
					$errors[] = [
						'field'   => $field,
						'value'   => $value,
						'message' => __( 'Invalid image ID.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
					];
				}
			} elseif ( 'gallery_image_ids' === $field ) {
				if ( ! is_array( $value ) ) {
					$errors[] = [
						'field'   => $field,
						'value'   => $value,
						'message' => __( 'Gallery must be an array of image IDs.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
					];
				} else {
					// Empty array is valid — this is the "clear gallery" path.
					foreach ( $value as $gid ) {
						if ( ! self::is_positive_int_id( $gid ) ) {
							$errors[] = [
								'field'   => $field,
								'value'   => $value,
								'message' => __( 'Invalid gallery image ID.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
							];
							break;
						}
					}
				}
			} elseif ( in_array( $field, [ 'upsell_ids', 'cross_sell_ids' ], true ) ) {
				// Accepts both wire shapes the normaliser accepts: int[] (Operation History
				// restore) and [{ id: int }] (the grid). Existence is deliberately NOT
				// checked — dead refs are preserved, see normalize_product_refs().
				if ( ! is_array( $value ) ) {
					$errors[] = [
						'field'   => $field,
						'value'   => $value,
						'message' => __( 'Linked products must be an array of product IDs.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
					];
				} else {
					// Empty array is valid — this is the "clear" path.
					foreach ( $value as $ref ) {
						$ref_id = is_array( $ref ) ? ( $ref['id'] ?? null ) : $ref;
						if ( ! self::is_positive_int_id( $ref_id ) ) {
							$errors[] = [
								'field'   => $field,
								'value'   => $value,
								'message' => __( 'Invalid linked product ID.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
							];
							break;
						}
					}
				}
			} elseif ( 'sku' === $field ) {
				$sanitized = sanitize_text_field( (string) $value );
				if ( '' !== $sanitized && ! wc_product_has_unique_sku( $product->get_id(), $sanitized ) ) {
					$errors[] = [
						'field'   => 'sku',
						'value'   => $value,
						'message' => sprintf(
							/* translators: %s: the duplicate SKU value */
							__( 'SKU "%s" is already in use by another product.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
							$sanitized
						),
					];
				}
			}

			// Enum validation.
			if ( 'stock_status' === $field ) {
				$sanitized = sanitize_text_field( (string) $value );
				if ( ! in_array( $sanitized, self::ALLOWED_STOCK_STATUSES, true ) ) {
					$errors[] = [
						'field'   => $field,
						'value'   => $value,
						'message' => sprintf(
							/* translators: %s: stock status value */
							__( 'Invalid stock status: %s', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
							$sanitized
						),
					];
				}
			} elseif ( 'status' === $field ) {
				$sanitized = sanitize_text_field( (string) $value );
				$allowed_values = self::ALLOWED_STATUSES[ $type ] ?? self::ALLOWED_STATUSES['default'];
				if ( ! in_array( $sanitized, $allowed_values, true ) ) {
					$errors[] = [
						'field'   => $field,
						'value'   => $value,
						'message' => sprintf(
							/* translators: %s: status value */
							__( 'Invalid status: %s', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
							$sanitized
						),
					];
				}
			} elseif ( 'catalog_visibility' === $field ) {
				$sanitized = sanitize_text_field( (string) $value );
				if ( ! in_array( $sanitized, self::ALLOWED_CATALOG_VISIBILITY, true ) ) {
					$errors[] = [
						'field'   => $field,
						'value'   => $value,
						'message' => sprintf(
							/* translators: %s: visibility value */
							__( 'Invalid catalog visibility: %s', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
							$sanitized
						),
					];
				}
			} elseif ( 'backorders' === $field ) {
				$sanitized = sanitize_text_field( (string) $value );
				if ( ! in_array( $sanitized, self::ALLOWED_BACKORDERS, true ) ) {
					$errors[] = [
						'field'   => $field,
						'value'   => $value,
						'message' => sprintf(
							/* translators: %s: backorders value */
							__( 'Invalid backorders value: %s', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
							$sanitized
						),
					];
				}
			} elseif ( 'shipping_class' === $field ) {
				// Unlike the enums above the vocabulary is per-site, so validate
				// against the taxonomy itself. The wire value must be a STRING, and
				// only the exact empty string '' means "clear" (no class on a parent,
				// "same as parent" on a variation). A non-string (null, false, an
				// array) is invalid input, not an implicit clear — and so is a
				// non-empty string that sanitize_title() reduces to '' (junk like
				// '!!!'). Conflating either with the real empty-string clear would
				// silently wipe an existing shipping class instead of rejecting the
				// request.
				if ( ! is_string( $value ) ) {
					$errors[] = [
						'field'   => $field,
						'value'   => $value,
						'message' => __( 'Shipping class must be a string.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
					];
				} else {
					$sanitized = sanitize_title( $value );
					if ( '' !== $value && '' === $sanitized ) {
						$errors[] = [
							'field'   => $field,
							'value'   => $value,
							'message' => sprintf(
								/* translators: %s: shipping class slug */
								__( 'Unknown shipping class: %s', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
								$value
							),
						];
					} elseif ( '' !== $sanitized && ! get_term_by( 'slug', $sanitized, 'product_shipping_class' ) ) {
						$errors[] = [
							'field'   => $field,
							'value'   => $value,
							'message' => sprintf(
								/* translators: %s: shipping class slug */
								__( 'Unknown shipping class: %s', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
								$sanitized
							),
						];
					}
				}
			}
		}

		return $errors;
	}

	/**
	 * Apply a single field change to a product.
	 *
	 * @param \WC_Product $product
	 * @param string      $field
	 * @param mixed       $value
	 * @param string      $type
	 * @throws \InvalidArgumentException If validation fails.
	 */
	private function apply_field_change( \WC_Product $product, string $field, $value, string $type ): void {
		switch ( $field ) {
			case 'name':
				$product->set_name( sanitize_text_field( (string) $value ) );
				break;

			case 'sku':
				$product->set_sku( sanitize_text_field( (string) $value ) );
				break;

			case 'button_text':
				// External-only (allowlist-gated): set_button_text() exists only on
				// WC_Product_External. The instanceof guard turns a misconfigured
				// wcabe_g2_allowed_fields filter into a no-op instead of a fatal.
				if ( $product instanceof \WC_Product_External ) {
					$product->set_button_text( sanitize_text_field( (string) $value ) );
				}
				break;

			case 'product_url':
				// External-only (allowlist-gated), same instanceof rationale as
				// button_text above.
				//
				// esc_url_raw() here is load-bearing: WooCommerce sanitizes in the
				// GETTER (WC_Product_External::get_product_url() wraps esc_url_raw),
				// not the setter — set_product_url() only runs
				// htmlspecialchars_decode(). WC's own admin sanitizes before calling
				// the setter for the same reason. Passing the raw value would store
				// "example.com" in _product_url while the getter and grid display
				// "http://example.com", and the SQL filter matches the raw stored
				// meta — so the column users see would silently diverge from what
				// the filter finds. Canonicalize here so meta, getter and filter agree.
				//
				// trim() BEFORE esc_url_raw() is load-bearing, not tidiness: esc_url()
				// only LTRIMS, then percent-encodes the spaces it kept, so a
				// copy-pasted "https://a.com " would be stored as "https://a.com%20"
				// — a silently broken affiliate link. Every other text field escapes
				// this via sanitize_text_field(), which trims; esc_url_raw() does not.
				if ( $product instanceof \WC_Product_External ) {
					$product->set_product_url( esc_url_raw( trim( (string) $value ) ) );
				}
				break;

			case 'regular_price':
				$product->set_regular_price( wc_format_decimal( (string) $value ) );
				break;

			case 'sale_price':
				$sanitized = trim( (string) $value );
				if ( '' === $sanitized ) {
					$product->set_sale_price( '' );
				} else {
					$product->set_sale_price( wc_format_decimal( $sanitized ) );
				}
				break;

			case 'cogs_value':
				// Native WooCommerce Cost of Goods Sold. Route through the CRUD
				// setter (not raw post meta) so $product->save() persists it
				// rather than clobbering it from the in-memory cogs_value prop.
				// No-op when the feature is off — set_cogs_value() would emit
				// wc_doing_it_wrong() otherwise.
				if ( Product_Helper::is_cogs_enabled() ) {
					$sanitized = trim( (string) $value );
					$product->set_cogs_value( '' === $sanitized ? null : (float) wc_format_decimal( $sanitized ) );
				}
				break;

			case 'stock_quantity':
				if ( null === $value || '' === $value ) {
					$product->set_stock_quantity( null );
				} else {
					$product->set_stock_quantity( wc_stock_amount( $value ) );
				}
				break;

			case 'menu_order':
				// Native wp_posts.menu_order. No "unset" state — an empty value
				// resets to 0. set_menu_order() casts via intval() (validated as an
				// integer upstream in validate_changes()).
				$product->set_menu_order( ( '' === $value || null === $value ) ? 0 : (int) $value );
				break;

			case 'stock_status':
				$sanitized = sanitize_text_field( (string) $value );
				if ( ! in_array( $sanitized, self::ALLOWED_STOCK_STATUSES, true ) ) {
					throw new \InvalidArgumentException(
						sprintf(
							/* translators: %s: stock status value */
							esc_html__( 'Invalid stock status: %s', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
							esc_html( $sanitized )
						)
					);
				}
				$product->set_stock_status( $sanitized );
				break;

			case 'status':
				$sanitized      = sanitize_text_field( (string) $value );
				$allowed_values = self::ALLOWED_STATUSES[ $type ] ?? self::ALLOWED_STATUSES['default'];
				if ( ! in_array( $sanitized, $allowed_values, true ) ) {
					throw new \InvalidArgumentException(
						sprintf(
							/* translators: %s: status value */
							esc_html__( 'Invalid status: %s', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
							esc_html( $sanitized )
						)
					);
				}
				$product->set_status( $sanitized );
				break;

			case 'catalog_visibility':
				$sanitized = sanitize_text_field( (string) $value );
				if ( ! in_array( $sanitized, self::ALLOWED_CATALOG_VISIBILITY, true ) ) {
					throw new \InvalidArgumentException(
						sprintf(
							/* translators: %s: visibility value */
							esc_html__( 'Invalid catalog visibility: %s', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
							esc_html( $sanitized )
						)
					);
				}
				$product->set_catalog_visibility( $sanitized );
				break;

			case 'categories':
			case 'tags':
				$this->apply_taxonomy_change( $product, $field, $value );
				break;

			case 'description':
				$product->set_description( wp_kses_post( (string) $value ) );
				break;

			case 'short_description':
				$product->set_short_description( wp_kses_post( (string) $value ) );
				break;

			case 'weight':
				$sanitized = trim( (string) $value );
				$product->set_weight( '' === $sanitized ? '' : wc_format_decimal( $sanitized ) );
				break;

			case 'length':
				$sanitized = trim( (string) $value );
				$product->set_length( '' === $sanitized ? '' : wc_format_decimal( $sanitized ) );
				break;

			case 'width':
				$sanitized = trim( (string) $value );
				$product->set_width( '' === $sanitized ? '' : wc_format_decimal( $sanitized ) );
				break;

			case 'height':
				$sanitized = trim( (string) $value );
				$product->set_height( '' === $sanitized ? '' : wc_format_decimal( $sanitized ) );
				break;

			case 'date_created':
				// Publish date (post_date). Validation guarantees a non-empty, valid
				// Y-m-d or Y-m-d H:i:s; guard defensively so an empty value never resets
				// post_date to "now". set_date_created() interprets the string as
				// site-local and persists post_date at full date-time granularity (a bare
				// Y-m-d is padded to 00:00:00 site time).
				$sanitized = sanitize_text_field( (string) $value );
				if ( '' !== $sanitized ) {
					$product->set_date_created( $sanitized );
				}
				break;

			case 'date_on_sale_from':
				$sanitized = sanitize_text_field( (string) $value );
				$product->set_date_on_sale_from( '' === $sanitized ? null : $sanitized );
				break;

			case 'date_on_sale_to':
				$sanitized = sanitize_text_field( (string) $value );
				$product->set_date_on_sale_to( '' === $sanitized ? null : $sanitized );
				break;

			case 'featured':
				$product->set_featured( filter_var( $value, FILTER_VALIDATE_BOOLEAN ) );
				break;

			case 'virtual':
				$product->set_virtual( filter_var( $value, FILTER_VALIDATE_BOOLEAN ) );
				break;

			case 'downloadable':
				$product->set_downloadable( filter_var( $value, FILTER_VALIDATE_BOOLEAN ) );
				break;

			case 'manage_stock':
				$product->set_manage_stock( filter_var( $value, FILTER_VALIDATE_BOOLEAN ) );
				break;

			case 'backorders':
				$sanitized = sanitize_text_field( (string) $value );
				if ( ! in_array( $sanitized, self::ALLOWED_BACKORDERS, true ) ) {
					throw new \InvalidArgumentException(
						sprintf(
							/* translators: %s: backorders value */
							esc_html__( 'Invalid backorders value: %s', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
							esc_html( $sanitized )
						)
					);
				}
				$product->set_backorders( $sanitized );
				break;

			case 'image_id':
				$product->set_image_id( absint( $value ) );
				break;

			case 'gallery_image_ids':
				$ids = array_map( 'absint', (array) $value );
				$product->set_gallery_image_ids( $ids );
				break;

			case 'upsell_ids':
				$product->set_upsell_ids( self::normalize_product_refs( $value, $product->get_id() ) );
				break;

			case 'cross_sell_ids':
				$product->set_cross_sell_ids( self::normalize_product_refs( $value, $product->get_id() ) );
				break;

			case 'shipping_class':
				$sanitized = sanitize_title( (string) $value );
				if ( '' === $sanitized ) {
					// 0 makes WC write an empty term list: no class on a parent,
					// "same as parent" on a variation. Both are the same clear.
					$product->set_shipping_class_id( 0 );
					break;
				}
				$term = get_term_by( 'slug', $sanitized, 'product_shipping_class' );
				if ( ! $term ) {
					throw new \InvalidArgumentException(
						sprintf(
							/* translators: %s: shipping class slug */
							esc_html__( 'Unknown shipping class: %s', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
							esc_html( $sanitized )
						)
					);
				}
				$product->set_shipping_class_id( (int) $term->term_id );
				break;
		}
	}

	/**
	 * Is $v a positive integer id — strictly?
	 *
	 * NOT is_numeric() followed by a cast. is_numeric() accepts '1.9', '1e3', '+12', ' 12' and
	 * '-7', and the (int)/absint() cast that follows SILENTLY REWRITES them: (int)'1e3' is 1000,
	 * (int)'1.9' is 1, absint('-7') is 7. A value that passed validation would then be written
	 * as a DIFFERENT id. This is the same trap search_products() documents at its ctype_digit()
	 * call, and the same one it notes WooCommerce core falls into.
	 *
	 * ctype_digit() alone is not enough either: it passes arbitrarily long digit strings, and
	 * (int)'999999999999999999999999' saturates to PHP_INT_MAX. The round-trip below pins the
	 * cast as lossless. It also rejects leading-zero forms like '012'.
	 *
	 * Shared by the linked-product and gallery_image_ids validators — both feed a cast.
	 *
	 * @param mixed $v
	 * @return bool
	 */
	private static function is_positive_int_id( $v ): bool {
		if ( is_int( $v ) ) {
			return $v > 0;
		}

		if ( is_string( $v ) ) {
			return ctype_digit( $v ) && (string) (int) $v === $v && (int) $v > 0;
		}

		// Floats, bools, null, arrays, objects. A JSON `12` decodes to a PHP int, and JS
		// JSON.stringify(12.0) emits "12", so no legitimate client lands here.
		return false;
	}

	/**
	 * Normalise a linked-product list to an ordered int[].
	 *
	 * Accepts BOTH wire shapes, deliberately:
	 *
	 *   [ { id: 12, name: …, sku: … }, … ]  — from the grid, which needs names to render
	 *   [ 12, 45, 900 ]                     — raw ints
	 *
	 * The raw-int path is not hypothetical. Operation History captures the canonical CRUD
	 * value (an int[]) and Pro_History_Input_Adapter::to_input() is an identity passthrough,
	 * so restore replays int[] straight back through here. Without dual-shape support,
	 * restore breaks. It also makes a future paste-from-spreadsheet path work for free.
	 *
	 * Rules, in order:
	 *   1. Coerce each entry to a positive int (from 'id' when it's an object/array).
	 *   2. Dedupe, preserving FIRST-occurrence order. Order is data — WooCommerce renders
	 *      upsells in stored order — so never rebuild this from a set.
	 *   3. Drop self-reference. (Also dropped client-side, per row, so the bulk preview
	 *      shows what actually lands; this is the server-side backstop.)
	 *   4. Do NOT check existence. WooCommerce core's set_upsell_ids() stores whatever it
	 *      is given, which is exactly why dead refs accumulate in real stores. We match it
	 *      and surface dead refs in the UI instead, so a user who never touches a dead chip
	 *      keeps it. Silently mutating data the user didn't touch is what erodes trust in a
	 *      tool that writes to a hundred products at once.
	 *   5. An empty array is valid — that is Clear.
	 *
	 * Note this runs AFTER validate_changes(), whose is_positive_int_id() gate has already
	 * rejected any entry whose (int) cast would be lossy — so the casts below are safe.
	 *
	 * @param mixed $value    int[] or array of { id: int }.
	 * @param int   $self_id  The product being written (excluded from its own list).
	 * @return int[]
	 */
	private static function normalize_product_refs( $value, int $self_id ): array {
		if ( ! is_array( $value ) ) {
			return [];
		}

		$ids = [];

		foreach ( $value as $entry ) {
			if ( is_array( $entry ) ) {
				$id = isset( $entry['id'] ) ? (int) $entry['id'] : 0;
			} elseif ( is_object( $entry ) ) {
				$id = isset( $entry->id ) ? (int) $entry->id : 0;
			} else {
				$id = (int) $entry;
			}

			if ( $id <= 0 || $id === $self_id ) {
				continue;
			}

			// array_search-free dedupe that preserves first-occurrence order.
			if ( ! isset( $ids[ $id ] ) ) {
				$ids[ $id ] = true;
			}
		}

		return array_map( 'intval', array_keys( $ids ) );
	}

	/**
	 * Apply a taxonomy (categories/tags) change to a product.
	 *
	 * Accepts an array of {id, name} objects.
	 * - id > 0: use existing term ID.
	 * - id <= 0 + name: look up by name or create new term.
	 *
	 * @param \WC_Product $product
	 * @param string      $field 'categories' or 'tags'.
	 * @param mixed       $value Array of {id, name} objects.
	 */
	private function apply_taxonomy_change( \WC_Product $product, string $field, $value ): void {
		if ( ! is_array( $value ) ) {
			return;
		}

		$taxonomy = 'categories' === $field ? 'product_cat' : 'product_tag';
		$term_ids = [];

		foreach ( $value as $term_data ) {
			if ( ! is_array( $term_data ) ) {
				continue;
			}

			$term_id = isset( $term_data['id'] ) ? (int) $term_data['id'] : 0;
			$name    = isset( $term_data['name'] ) ? sanitize_text_field( (string) $term_data['name'] ) : '';

			if ( $term_id > 0 ) {
				$term = get_term( $term_id, $taxonomy );
				if ( $term && ! is_wp_error( $term ) ) {
					$term_ids[] = $term_id;
				}
			} elseif ( $name ) {
				// Look up existing term by name.
				$existing = get_term_by( 'name', $name, $taxonomy );
				if ( $existing ) {
					$term_ids[] = $existing->term_id;
				} else {
					// Create new term.
					$insert_args = [];
					if ( ! empty( $term_data['parent'] ) ) {
						$insert_args['parent'] = absint( $term_data['parent'] );
					}
					$result = wp_insert_term( $name, $taxonomy, $insert_args );
					if ( ! is_wp_error( $result ) ) {
						$term_ids[] = $result['term_id'];
					}
				}
			}
		}

		if ( 'categories' === $field ) {
			$product->set_category_ids( $term_ids );
		} else {
			$product->set_tag_ids( $term_ids );
		}
	}

	/**
	 * Whether a menu_order string — already matching /^-?\d+$/ — fits the signed
	 * 32-bit range (self::MENU_ORDER_MIN..MAX).
	 *
	 * Compares as strings (magnitude length, then lexically) to stay
	 * platform-independent: a lossy (int) cast of an out-of-range value clamps to
	 * PHP_INT_MAX on 32-bit builds and would wrongly pass. Leading zeros are
	 * tolerated (mirrors the regex and the frontend): '0005' → 5, '0'/'-0' → 0.
	 *
	 * @param string $value Digit string, optionally sign-prefixed.
	 * @return bool
	 */
	private static function menu_order_in_int32_range( string $value ): bool {
		$negative  = ( '' !== $value && '-' === $value[0] );
		$magnitude = ltrim( $negative ? substr( $value, 1 ) : $value, '0' );
		if ( '' === $magnitude ) {
			return true; // All zeros → 0, always in range.
		}
		// Derive the bound magnitudes from the constants (string-safe, no abs()).
		$limit = $negative ? ltrim( (string) self::MENU_ORDER_MIN, '-' ) : (string) self::MENU_ORDER_MAX;
		if ( strlen( $magnitude ) !== strlen( $limit ) ) {
			return strlen( $magnitude ) < strlen( $limit );
		}
		return strcmp( $magnitude, $limit ) <= 0;
	}

	/**
	 * Get products via WooCommerce CRUD API.
	 *
	 * @param int   $page
	 * @param int   $per_page
	 * @param array $filters Optional filter criteria.
	 * @param bool  $include_variations Whether variations will be interleaved (affects meta_query behavior).
	 * @param bool   $ids_only_all_variable When true, override pagination/type to fetch ALL matching
	 *                                      variable parent IDs (unbounded, fields=ids). Used by the
	 *                                      variation-total helper; products array in this mode is int[].
	 * @param string $orderby Sort column: 'id' (default) or 'menu_order'.
	 * @param string $order   Sort direction: 'asc' or 'desc' (default).
	 * @return array{ products: \WC_Product[]|int[], total: int, total_pages: int }
	 */
	private function get_products_wc_crud(
		int $page,
		int $per_page,
		array $filters = [],
		bool $include_variations = false,
		bool $ids_only_all_variable = false,
		string $orderby = 'id',
		string $order = 'desc'
	): array {
		// Map the whitelisted orderby to a WC/WP_Query-supported value. 'menu_order'
		// passes through to WP_Query natively; append ID as a stable tiebreaker so
		// pagination is deterministic when rows share a menu_order (the default 0) —
		// WP_Query parses the space-separated form into "menu_order <dir>, ID <dir>".
		// Anything else falls back to ID.
		$wc_orderby = ( 'menu_order' === $orderby ) ? 'menu_order ID' : 'ID';
		$wc_order   = ( 'asc' === strtolower( $order ) ) ? 'ASC' : 'DESC';

		// A shipping_class param that survived REST sanitisation as nothing at all
		// (e.g. '!!!') must match NOTHING, never widen to the whole catalog. There
		// is no "impossible slug" to encode this with — sanitize_title() output is
		// exactly the legal slug vocabulary — so the REST layer sets this flag.
		if ( ! empty( $filters['shipping_class_match_none'] ) ) {
			return [
				'products'    => [],
				'total'       => 0,
				'total_pages' => 1,
			];
		}

		$args = [
			'limit'    => $per_page,
			'page'     => $page,
			'orderby'  => $wc_orderby,
			'order'    => $wc_order,
			'paginate' => true,
		];

		// When the caller requests "all matching variable parent IDs", override:
		// unlimited results, return IDs. Compose the type filter with 'variable'
		// rather than overwriting it — when the user's type filter excludes
		// 'variable' (e.g. type=['simple']), no variable parents can match, so
		// early-return empty. All other filter hooks below still run.
		if ( $ids_only_all_variable ) {
			$args['limit']    = -1;
			$args['paginate'] = false;
			$args['return']   = 'ids';

			$variable_types = self::get_variable_product_types();
			if ( ! empty( $filters['type'] ) ) {
				$intersection = array_values(
					array_intersect( (array) $filters['type'], $variable_types )
				);
				if ( empty( $intersection ) ) {
					return [
						'products'    => [],
						'total'       => 0,
						'total_pages' => 1,
					];
				}
				$filters['type'] = $intersection;
			} else {
				$filters['type'] = $variable_types;
			}
		}

		// Status filter — use provided values or defaults.
		$args['status'] = ! empty( $filters['status'] )
			? (array) $filters['status']
			// 'future' (Scheduled) is included so products given a future publish
			// date — which WordPress auto-transitions publish -> future — stay
			// visible in the grid instead of silently disappearing.
			: [ 'publish', 'draft', 'private', 'pending', 'future' ];

		// Type filter — use provided values, or default to every known type so
		// third-party types (bundle, subscription, …) appear in the grid (#137).
		$args['type'] = ! empty( $filters['type'] )
			? (array) $filters['type']
			: self::get_known_product_types();

		// ID filter — simple comparison or expression (CSV + ranges).
		// Local vars captured by the posts_where closure — never stored in $args.
		$id_compare_filter    = null;
		$id_expression_filter = null;

		if ( ! empty( $filters['id_value'] ) ) {
			$allowed_operators = [ '=', '>', '<', '>=', '<=', 'expression' ];
			$id_operator       = $filters['id_operator'] ?? '=';
			if ( ! in_array( $id_operator, $allowed_operators, true ) ) {
				$id_operator = '=';
			}
			$id_raw = trim( $filters['id_value'] );

			if ( in_array( $id_operator, [ '>', '<', '>=', '<=' ], true ) ) {
				// Comparison operators — single absint, handled via posts_where hook.
				$id_val = absint( $id_raw );
				if ( 0 === $id_val ) {
					$args['include'] = [ 0 ];
				} else {
					$id_compare_filter = [
						'operator' => $id_operator,
						'value'    => $id_val,
					];
				}
			} elseif ( 'expression' === $id_operator || preg_match( '/[,\-]/', $id_raw ) ) {
				// Explicit expression mode, or `=` with commas/dashes (forgiving parse).
				$parsed = self::parse_id_expression( $id_raw );
				if ( ! empty( $parsed['ids'] ) || ! empty( $parsed['ranges'] ) ) {
					$id_expression_filter = $parsed;
				} else {
					$args['include'] = [ 0 ];
				}
			} else {
				// Simple `= single_id`.
				$id = absint( $id_raw );
				$args['include'] = $id > 0 ? [ $id ] : [ 0 ];
			}
		}

		// Search filters — handled via posts_join/posts_where hooks below.
		$search_name_term = ! empty( $filters['search_name'] ) ? sanitize_text_field( $filters['search_name'] ) : '';
		// Title match mode: 'all' (every word, AND, default), 'any' (any word, OR), 'phrase' (whole-term LIKE).
		$search_name_mode = isset( $filters['search_name_mode'] ) && in_array( $filters['search_name_mode'], self::TITLE_SEARCH_MODES, true )
			? $filters['search_name_mode']
			: 'all';
		// Strict '' test, not empty(): "0" is a valid SKU and must not be dropped.
		$search_sku_term = isset( $filters['search_sku'] ) ? sanitize_text_field( (string) $filters['search_sku'] ) : '';
		$has_search_sku  = '' !== $search_sku_term;
		// SKU match mode: '' (auto/legacy) or one of self::SKU_SEARCH_MODES.
		$search_sku_mode = self::normalize_sku_mode( $filters['search_sku_mode'] ?? '' );
		$search_description_term       = ! empty( $filters['search_description'] )       ? sanitize_text_field( $filters['search_description'] )       : '';
		$search_short_description_term = ! empty( $filters['search_short_description'] ) ? sanitize_text_field( $filters['search_short_description'] ) : '';

		// Product URL filter (external/affiliate link). "Effective" is NOT a
		// non-empty-value test: is_empty / is_not_empty carry meaning with none.
		$product_url_operator = isset( $filters['product_url_operator'] ) && in_array( $filters['product_url_operator'], self::PRODUCT_URL_OPERATORS, true )
			? $filters['product_url_operator']
			: 'contains';
		$product_url_value    = isset( $filters['product_url_value'] ) ? trim( (string) $filters['product_url_value'] ) : '';
		$has_product_url_filter = self::product_url_filter_is_effective( $product_url_operator, $product_url_value );

		// Category filter — exact matching (include_children => false).
		if ( ! empty( $filters['category'] ) ) {
			$args['category'] = array_map( 'absint', (array) $filters['category'] );
		}

		// Tag filter — WC's data store natively maps 'product_tag_id' (term IDs) to a
		// product_tag tax_query. Flat taxonomy, so no include_children handling needed
		// (unlike category). Note WC's 'tag' arg expects slugs — do not use it.
		if ( ! empty( $filters['tag'] ) ) {
			$args['product_tag_id'] = array_map( 'absint', (array) $filters['tag'] );
		}

		// Stock status filter.
		if ( ! empty( $filters['stock_status'] ) ) {
			$args['stock_status'] = (array) $filters['stock_status'];
		}

		// Shipping class filter. WooCommerce's own 'shipping_class' query var
		// builds the tax_query, matching on SLUG (see WC_Product_Data_Store_CPT) —
		// which is why the whole feature speaks slugs rather than term IDs.
		// Parent-level by design: variations follow whichever parent matched, and
		// a variation that overrides its parent's class is not independently
		// surfaced. Narrowing per variation would instead HIDE every variation
		// that inherits (its own stored class is empty), which is the wrong
		// default for the common case.
		if ( ! empty( $filters['shipping_class'] ) ) {
			$args['shipping_class'] = array_map( 'sanitize_title', (array) $filters['shipping_class'] );
		}

		// Price range filters — passed as custom args, handled in handle_custom_query_args.
		if ( isset( $filters['price_min'] ) && '' !== $filters['price_min'] ) {
			$args['wcabe_price_min'] = wc_format_decimal( $filters['price_min'] );
		}
		if ( isset( $filters['price_max'] ) && '' !== $filters['price_max'] ) {
			$args['wcabe_price_max'] = wc_format_decimal( $filters['price_max'] );
		}

		// Cost of Goods range filters — gated on the COGS feature so direct service
		// calls carrying stale cogs_min/max can't reach the variation matcher or
		// get_cogs_value() while the feature is disabled.
		if ( Product_Helper::is_cogs_enabled() ) {
			if ( isset( $filters['cogs_min'] ) && '' !== $filters['cogs_min'] ) {
				$args['wcabe_cogs_min'] = (float) $filters['cogs_min'];
			}
			if ( isset( $filters['cogs_max'] ) && '' !== $filters['cogs_max'] ) {
				$args['wcabe_cogs_max'] = (float) $filters['cogs_max'];
			}
		}

		// Stock quantity range filters — meta_query on _stock.
		if ( isset( $filters['stock_qty_min'] ) && '' !== $filters['stock_qty_min'] ) {
			$args['wcabe_stock_qty_min'] = (float) $filters['stock_qty_min'];
		}
		if ( isset( $filters['stock_qty_max'] ) && '' !== $filters['stock_qty_max'] ) {
			$args['wcabe_stock_qty_max'] = (float) $filters['stock_qty_max'];
		}

		// Manage stock filter.
		if ( ! empty( $filters['manage_stock'] ) ) {
			$args['wcabe_manage_stock'] = array_map( 'sanitize_text_field', (array) $filters['manage_stock'] );
		}

		// Backorders filter.
		if ( ! empty( $filters['backorders'] ) ) {
			$args['wcabe_backorders'] = array_map( 'sanitize_text_field', (array) $filters['backorders'] );
		}

		// Date range filters.
		$created_after  = $filters['date_created_after'] ?? '';
		$created_before = $filters['date_created_before'] ?? '';
		if ( $created_after || $created_before ) {
			$args['date_created'] = $this->build_date_range( $created_after, $created_before );
		}

		$modified_after  = $filters['date_modified_after'] ?? '';
		$modified_before = $filters['date_modified_before'] ?? '';
		if ( $modified_after || $modified_before ) {
			$args['date_modified'] = $this->build_date_range( $modified_after, $modified_before );
		}

		// Sale-schedule date range filters. WC's native date_on_sale_from/date_on_sale_to
		// query args are deliberately NOT used: for day precision WC compares the range
		// end against the START of that day and derives both bounds through gmdate(), so
		// sale-to timestamps stored at local 23:59:59 (WC admin's own convention) never
		// match and non-UTC sites shift by a day. We compute site-local bounds here and
		// expand them in the query callbacks below.
		list( $sale_start_min, $sale_start_max ) = $this->sale_date_filter_bounds(
			$filters['sale_start_after'] ?? '',
			$filters['sale_start_before'] ?? ''
		);
		list( $sale_end_min, $sale_end_max ) = $this->sale_date_filter_bounds(
			$filters['sale_end_after'] ?? '',
			$filters['sale_end_before'] ?? ''
		);

		if ( null !== $sale_start_min ) {
			$args['wcabe_sale_start_min'] = $sale_start_min;
		}
		if ( null !== $sale_start_max ) {
			$args['wcabe_sale_start_max'] = $sale_start_max;
		}
		if ( null !== $sale_end_min ) {
			$args['wcabe_sale_end_min'] = $sale_end_min;
		}
		if ( null !== $sale_end_max ) {
			$args['wcabe_sale_end_max'] = $sale_end_max;
		}

		$has_price_filter = isset( $args['wcabe_price_min'] ) || isset( $args['wcabe_price_max'] );

		// Attribute filters — Free feature (no Pro gate).
		$attribute_tax_queries = [];
		if ( ! empty( $filters['attribute_filter'] ) ) {
			foreach ( $filters['attribute_filter'] as $tax_slug => $term_ids ) {
				if ( ! taxonomy_exists( $tax_slug ) ) {
					continue;
				}
				$attribute_tax_queries[] = [
					'taxonomy'         => sanitize_key( $tax_slug ),
					'field'            => 'term_id',
					'terms'            => array_map( 'absint', $term_ids ),
					'include_children' => false,
				];
			}
			if ( ! empty( $attribute_tax_queries ) ) {
				$args['wcabe_attribute_filter'] = $attribute_tax_queries;
			}
		}

		/**
		 * Allow extensions (Pro) to add query args (e.g. wcabe_taxonomy_filter)
		 * before WC's data store builds its tax_query. Pro independently hooks
		 * woocommerce_product_data_store_cpt_get_products_query to translate
		 * its own wcabe_* keys into tax_query clauses.
		 *
		 * @param array $args    WC product query args.
		 * @param array $filters The filter inputs in their sanitized form.
		 */
		$args = apply_filters( 'wcabe_g2_get_products_args', $args, $filters );

		$has_stock_qty_filter    = isset( $args['wcabe_stock_qty_min'] ) || isset( $args['wcabe_stock_qty_max'] );
		$has_cogs_filter         = isset( $args['wcabe_cogs_min'] ) || isset( $args['wcabe_cogs_max'] );
		$has_manage_stock_filter = ! empty( $args['wcabe_manage_stock'] );
		$has_backorders_filter   = ! empty( $args['wcabe_backorders'] );
		$has_sale_date_filter    = isset( $args['wcabe_sale_start_min'] ) || isset( $args['wcabe_sale_start_max'] )
			|| isset( $args['wcabe_sale_end_min'] ) || isset( $args['wcabe_sale_end_max'] );

		// Hook for exact category matching, multi-value stock_status, price, stock qty, COGS, manage stock, backorders, sale dates, and attribute filtering.
		$needs_custom_query = ! empty( $filters['category'] ) || ( ! empty( $filters['stock_status'] ) && count( (array) $filters['stock_status'] ) > 1 ) || $has_price_filter || $has_stock_qty_filter || $has_cogs_filter || $has_manage_stock_filter || $has_backorders_filter || $has_sale_date_filter || ! empty( $attribute_tax_queries );

		$filter_callback = function ( array $wp_query_args, array $query_vars ) use ( $include_variations ): array {
			// Exact category matching — replace WC's default tax_query with include_children => false.
			if ( ! empty( $query_vars['category'] ) ) {
				$category_ids = array_map( 'absint', (array) $query_vars['category'] );

				// Remove WC's default product_cat tax_query entries.
				if ( ! empty( $wp_query_args['tax_query'] ) ) {
					$wp_query_args['tax_query'] = array_filter(
						$wp_query_args['tax_query'],
						function ( $clause ) {
							return ! is_array( $clause ) || ( $clause['taxonomy'] ?? '' ) !== 'product_cat';
						}
					);
					$wp_query_args['tax_query'] = array_values( $wp_query_args['tax_query'] );
				}

				$wp_query_args['tax_query'][] = [
					'taxonomy'         => 'product_cat',
					'field'            => 'term_id',
					'terms'            => $category_ids,
					'include_children' => false,
				];
			}

			// Multi-value stock_status — replace WC's single-value meta_query.
			if ( ! empty( $query_vars['stock_status'] ) && is_array( $query_vars['stock_status'] ) && count( $query_vars['stock_status'] ) > 1 ) {
				// Remove WC's default _stock_status meta_query.
				if ( ! empty( $wp_query_args['meta_query'] ) ) {
					$wp_query_args['meta_query'] = array_filter(
						$wp_query_args['meta_query'],
						function ( $clause ) {
							return ! is_array( $clause ) || ( $clause['key'] ?? '' ) !== '_stock_status';
						}
					);
					$wp_query_args['meta_query'] = array_values( $wp_query_args['meta_query'] );
				}

				$wp_query_args['meta_query'][] = [
					'key'     => '_stock_status',
					'value'   => array_map( 'sanitize_text_field', $query_vars['stock_status'] ),
					'compare' => 'IN',
				];
			}

			// Price range filtering via _price meta.
			$has_min = isset( $query_vars['wcabe_price_min'] ) && '' !== $query_vars['wcabe_price_min'];
			$has_max = isset( $query_vars['wcabe_price_max'] ) && '' !== $query_vars['wcabe_price_max'];

			if ( $has_min || $has_max ) {
				if ( ! isset( $wp_query_args['meta_query'] ) ) {
					$wp_query_args['meta_query'] = [];
				}

				if ( $has_min && $has_max ) {
					$wp_query_args['meta_query'][] = [
						'key'     => '_price',
						'value'   => [ (float) $query_vars['wcabe_price_min'], (float) $query_vars['wcabe_price_max'] ],
						'compare' => 'BETWEEN',
						'type'    => 'DECIMAL(10,2)',
					];
				} elseif ( $has_min ) {
					$wp_query_args['meta_query'][] = [
						'key'     => '_price',
						'value'   => (float) $query_vars['wcabe_price_min'],
						'compare' => '>=',
						'type'    => 'DECIMAL(10,2)',
					];
				} else {
					$wp_query_args['meta_query'][] = [
						'key'     => '_price',
						'value'   => (float) $query_vars['wcabe_price_max'],
						'compare' => '<=',
						'type'    => 'DECIMAL(10,2)',
					];
				}
			}

			// Cost of Goods range filtering via _cogs_total_value meta.
			// When include_variations is true, handled by the posts_where hook
			// below instead — variable parents carry a non-null default cost, so
			// the _stock-style "OR IS NULL" trick doesn't apply.
			$has_cogs_min = isset( $query_vars['wcabe_cogs_min'] );
			$has_cogs_max = isset( $query_vars['wcabe_cogs_max'] );

			if ( ( $has_cogs_min || $has_cogs_max ) && ! $include_variations ) {
				if ( ! isset( $wp_query_args['meta_query'] ) ) {
					$wp_query_args['meta_query'] = [];
				}

				if ( $has_cogs_min && $has_cogs_max ) {
					$cogs_range_clause = [
						'key'     => '_cogs_total_value',
						'value'   => [ (float) $query_vars['wcabe_cogs_min'], (float) $query_vars['wcabe_cogs_max'] ],
						'compare' => 'BETWEEN',
						'type'    => 'DECIMAL(10,2)',
					];
				} elseif ( $has_cogs_min ) {
					$cogs_range_clause = [
						'key'     => '_cogs_total_value',
						'value'   => (float) $query_vars['wcabe_cogs_min'],
						'compare' => '>=',
						'type'    => 'DECIMAL(10,2)',
					];
				} else {
					$cogs_range_clause = [
						'key'     => '_cogs_total_value',
						'value'   => (float) $query_vars['wcabe_cogs_max'],
						'compare' => '<=',
						'type'    => 'DECIMAL(10,2)',
					];
				}

				// Guard _cogs_total_value != '' (grouped AND with the range) so a
				// stray empty row can't CAST to 0 and match a 0-inclusive range.
				$wp_query_args['meta_query'][] = [
					'relation' => 'AND',
					[
						'key'     => '_cogs_total_value',
						'value'   => '',
						'compare' => '!=',
					],
					$cogs_range_clause,
				];
			}

			// Sale-schedule date range filtering via _sale_price_dates_from/_to
			// (Unix timestamps). When include_variations is true this is handled by
			// the posts_where hook below instead, so a variable parent can surface
			// via a matching child variation.
			$sale_bounds = [
				'_sale_price_dates_from' => [
					$query_vars['wcabe_sale_start_min'] ?? null,
					$query_vars['wcabe_sale_start_max'] ?? null,
				],
				'_sale_price_dates_to'   => [
					$query_vars['wcabe_sale_end_min'] ?? null,
					$query_vars['wcabe_sale_end_max'] ?? null,
				],
			];

			$has_sale_filter = false;
			foreach ( $sale_bounds as $bounds ) {
				if ( null !== $bounds[0] || null !== $bounds[1] ) {
					$has_sale_filter = true;
					break;
				}
			}

			if ( $has_sale_filter && ! $include_variations ) {
				if ( ! isset( $wp_query_args['meta_query'] ) ) {
					$wp_query_args['meta_query'] = [];
				}

				foreach ( $sale_bounds as $meta_key => $bounds ) {
					list( $min, $max ) = $bounds;
					if ( null === $min && null === $max ) {
						continue;
					}

					if ( null !== $min && null !== $max ) {
						$sale_range_clause = [
							'key'     => $meta_key,
							'value'   => [ $min, $max ],
							'compare' => 'BETWEEN',
							'type'    => 'NUMERIC',
						];
					} elseif ( null !== $min ) {
						$sale_range_clause = [
							'key'     => $meta_key,
							'value'   => $min,
							'compare' => '>=',
							'type'    => 'NUMERIC',
						];
					} else {
						$sale_range_clause = [
							'key'     => $meta_key,
							'value'   => $max,
							'compare' => '<=',
							'type'    => 'NUMERIC',
						];
					}

					// Guard != '' (grouped AND with the range) so an empty row can't
					// CAST to 0 and satisfy a <=-bounded range.
					$wp_query_args['meta_query'][] = [
						'relation' => 'AND',
						[
							'key'     => $meta_key,
							'value'   => '',
							'compare' => '!=',
						],
						$sale_range_clause,
					];
				}

				// A variable parent never legitimately carries a sale schedule (the
				// plugin treats sale dates as absent on them), and in this mode a child
				// never surfaces its parent — but stale _sale_price_dates_* rows can
				// survive a simple->variable type conversion, so exclude them outright.
				if ( ! isset( $wp_query_args['tax_query'] ) ) {
					$wp_query_args['tax_query'] = [];
				}
				$wp_query_args['tax_query'][] = [
					'taxonomy' => 'product_type',
					'field'    => 'slug',
					'terms'    => self::get_variable_product_types(),
					'operator' => 'NOT IN',
				];
			}

			// Stock quantity range filtering via _stock meta.
			// When include_variations is false, standard meta_query applies.
			// When include_variations is true, we skip the meta_query here and use a
			// posts_where hook instead, because variable parents often have _stock = NULL
			// in the DB (stock tracked per-variation) and WP meta_query can't match NULL
			// meta_value. The posts_where hook adds an OR for NULL values so variable
			// parents survive the main query; interleave_variations() filters their
			// variations later.
			$has_stock_min = isset( $query_vars['wcabe_stock_qty_min'] );
			$has_stock_max = isset( $query_vars['wcabe_stock_qty_max'] );

			if ( ( $has_stock_min || $has_stock_max ) && ! $include_variations ) {
				if ( ! isset( $wp_query_args['meta_query'] ) ) {
					$wp_query_args['meta_query'] = [];
				}

				if ( $has_stock_min && $has_stock_max ) {
					$wp_query_args['meta_query'][] = [
						'key'     => '_stock',
						'value'   => [ $query_vars['wcabe_stock_qty_min'], $query_vars['wcabe_stock_qty_max'] ],
						'compare' => 'BETWEEN',
						'type'    => 'DECIMAL(10,2)',
					];
				} elseif ( $has_stock_min ) {
					$wp_query_args['meta_query'][] = [
						'key'     => '_stock',
						'value'   => $query_vars['wcabe_stock_qty_min'],
						'compare' => '>=',
						'type'    => 'DECIMAL(10,2)',
					];
				} else {
					$wp_query_args['meta_query'][] = [
						'key'     => '_stock',
						'value'   => $query_vars['wcabe_stock_qty_max'],
						'compare' => '<=',
						'type'    => 'DECIMAL(10,2)',
					];
				}
			}

			// Manage stock filter via _manage_stock meta.
			// Note: matches the literal _manage_stock value on each post. Variable parents with
			// manage_stock=no won't match even if their individual variations manage stock.
			if ( ! empty( $query_vars['wcabe_manage_stock'] ) ) {
				if ( ! isset( $wp_query_args['meta_query'] ) ) {
					$wp_query_args['meta_query'] = [];
				}
				$wp_query_args['meta_query'][] = [
					'key'     => '_manage_stock',
					'value'   => $query_vars['wcabe_manage_stock'],
					'compare' => 'IN',
				];
			}

			// Backorders filter via _backorders meta.
			if ( ! empty( $query_vars['wcabe_backorders'] ) ) {
				if ( ! isset( $wp_query_args['meta_query'] ) ) {
					$wp_query_args['meta_query'] = [];
				}
				$wp_query_args['meta_query'][] = [
					'key'     => '_backorders',
					'value'   => $query_vars['wcabe_backorders'],
					'compare' => 'IN',
				];
			}

			// Attribute filters.
			if ( ! empty( $query_vars['wcabe_attribute_filter'] ) ) {
				if ( ! isset( $wp_query_args['tax_query'] ) ) {
					$wp_query_args['tax_query'] = [];
				}
				foreach ( $query_vars['wcabe_attribute_filter'] as $clause ) {
					$wp_query_args['tax_query'][] = $clause;
				}
			}

			return $wp_query_args;
		};

		// Search hooks — join wc_product_meta_lookup and filter by title OR SKU.
		$search_join_callback  = null;
		$search_where_callback = null;

		if ( $search_name_term || $has_search_sku ) {
			global $wpdb;

			// JOIN is only needed when filtering by SKU.
			if ( $has_search_sku ) {
				$search_join_callback = function ( string $join ) use ( $wpdb ): string {
					if ( strpos( $join, 'wcabe_sku_lookup' ) === false ) {
						$join .= " LEFT JOIN {$wpdb->prefix}wc_product_meta_lookup AS wcabe_sku_lookup ON {$wpdb->posts}.ID = wcabe_sku_lookup.product_id ";
					}
					return $join;
				};
			}

			// Build WHERE clauses — both conditions are ANDed when both are present.
			$name_clause = '';
			if ( $search_name_term ) {
				$name_clause = $this->build_name_search_clause( $wpdb, $search_name_term, $search_name_mode );
			}

			$sku_clause = '';
			if ( $has_search_sku ) {
				$sku_clause = $this->build_sku_search_clause( $wpdb, $search_sku_term, $search_sku_mode, $include_variations );
			}

			if ( $name_clause || $sku_clause ) {
				$clauses = array_filter( [ $name_clause, $sku_clause ] );
				$search_where_callback = function ( string $where ) use ( $clauses ): string {
					$where .= ' AND ' . implode( ' AND ', $clauses );
					return $where;
				};
			}
		}

		// Description filter — separate posts_where hook.
		// Parent products store descriptions in post_content. Variations store
		// theirs in _variation_description postmeta (get_description() reads it).
		// When include_variations is true, also match parents that have a child
		// variation with a matching _variation_description so the parent survives
		// the main query and interleave_variations() can load its children.
		$description_where_callback = null;
		if ( $search_description_term ) {
			global $wpdb;
			$desc_like                  = '%' . $wpdb->esc_like( $search_description_term ) . '%';
			$description_where_callback = function ( string $where ) use ( $wpdb, $desc_like, $include_variations ): string {
				if ( $include_variations ) {
					// The child branch is gated on the parent being variable — a
					// stale variation left behind by a variable->simple type
					// conversion must not surface its now-simple parent.
					$is_variable = $this->sql_is_variable_product();
					// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $is_variable is this class's own hardcoded SQL literal (sql_is_variable_product()); the search term is passed through prepare() via %s.
					$where      .= $wpdb->prepare(
						" AND ( {$wpdb->posts}.post_content LIKE %s OR ( {$is_variable} AND {$wpdb->posts}.ID IN ("
						. " SELECT p.post_parent FROM {$wpdb->posts} p"
						. " INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id"
						. " WHERE p.post_type = 'product_variation'"
						. " AND pm.meta_key = '_variation_description'"
						. " AND pm.meta_value LIKE %s"
						. ' ) ) )',
						$desc_like,
						$desc_like
					);
					// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				} else {
					$where .= $wpdb->prepare( " AND {$wpdb->posts}.post_content LIKE %s", $desc_like );
				}
				return $where;
			};
		}

		// Short description filter — separate posts_where hook.
		// Variations don't have a short_description equivalent in postmeta, so
		// only post_excerpt on the parent (wp_posts) is searched.
		$short_desc_where_callback = null;
		if ( $search_short_description_term ) {
			global $wpdb;
			$short_desc_like           = '%' . $wpdb->esc_like( $search_short_description_term ) . '%';
			$short_desc_where_callback = function ( string $where ) use ( $wpdb, $short_desc_like ): string {
				$where .= $wpdb->prepare( " AND {$wpdb->posts}.post_excerpt LIKE %s", $short_desc_like );
				return $where;
			};
		}

		// ID filter hooks — comparison operators and expressions via posts_where.
		$id_where_callback = null;

		if ( ! empty( $id_compare_filter ) || ! empty( $id_expression_filter ) ) {
			global $wpdb;

			$id_where_callback = function ( string $where ) use ( $wpdb, $id_compare_filter, $id_expression_filter ): string {
				if ( ! empty( $id_compare_filter ) ) {
					$op      = $id_compare_filter['operator'];
					$val     = (int) $id_compare_filter['value'];
					$allowed = [ '>', '<', '>=', '<=' ];
					if ( $val > 0 && in_array( $op, $allowed, true ) ) {
						// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $op is whitelisted to ['>', '<', '>=', '<='] by the in_array() check above.
						$where .= $wpdb->prepare( " AND {$wpdb->posts}.ID {$op} %d", $val );
					}
				}
				if ( ! empty( $id_expression_filter ) ) {
					$expr    = $id_expression_filter;
					$clauses = [];
					if ( ! empty( $expr['ids'] ) ) {
						$placeholders = implode( ',', array_fill( 0, count( $expr['ids'] ), '%d' ) );
						// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $placeholders is a comma-joined string of `%d` placeholders, one per element of $expr['ids'], all expanded by prepare() via spread.
						$clauses[]    = $wpdb->prepare(
							"{$wpdb->posts}.ID IN ($placeholders)",
							...$expr['ids']
						);
						// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
					}
					foreach ( $expr['ranges'] as $range ) {
						$clauses[] = $wpdb->prepare(
							"{$wpdb->posts}.ID BETWEEN %d AND %d",
							$range['start'],
							$range['end']
						);
					}
					if ( ! empty( $clauses ) ) {
						$where .= ' AND (' . implode( ' OR ', $clauses ) . ')';
					}
				}
				return $where;
			};
		}

		// Stock qty filtering via posts_where when include_variations is true.
		// WP meta_query can't match NULL meta_value, so we use raw SQL that allows
		// products with NULL _stock through (variable parents track stock per-variation).
		// interleave_variations() handles filtering variations; variation_matches_filters()
		// handles filtering simple/non-variable products post-query if needed.
		$stock_qty_join_callback  = null;
		$stock_qty_where_callback = null;

		if ( $include_variations && $has_stock_qty_filter ) {
			global $wpdb;

			$stock_qty_min = isset( $filters['stock_qty_min'] ) && '' !== $filters['stock_qty_min']
				? (float) $filters['stock_qty_min'] : null;
			$stock_qty_max = isset( $filters['stock_qty_max'] ) && '' !== $filters['stock_qty_max']
				? (float) $filters['stock_qty_max'] : null;

			$stock_qty_join_callback = function ( string $join ) use ( $wpdb ): string {
				if ( strpos( $join, 'wcabe_stock_meta' ) === false ) {
					$join .= " LEFT JOIN {$wpdb->postmeta} AS wcabe_stock_meta ON ( {$wpdb->posts}.ID = wcabe_stock_meta.post_id AND wcabe_stock_meta.meta_key = '_stock' ) ";
				}
				return $join;
			};

			$stock_qty_where_callback = function ( string $where ) use ( $wpdb, $stock_qty_min, $stock_qty_max ): string {
				if ( null !== $stock_qty_min && null !== $stock_qty_max ) {
					$where .= $wpdb->prepare(
						" AND ( ( CAST( wcabe_stock_meta.meta_value AS DECIMAL(10,2) ) BETWEEN %f AND %f ) OR wcabe_stock_meta.meta_value IS NULL ) ",
						$stock_qty_min,
						$stock_qty_max
					);
				} elseif ( null !== $stock_qty_min ) {
					$where .= $wpdb->prepare(
						" AND ( CAST( wcabe_stock_meta.meta_value AS DECIMAL(10,2) ) >= %f OR wcabe_stock_meta.meta_value IS NULL ) ",
						$stock_qty_min
					);
				} else {
					$where .= $wpdb->prepare(
						" AND ( CAST( wcabe_stock_meta.meta_value AS DECIMAL(10,2) ) <= %f OR wcabe_stock_meta.meta_value IS NULL ) ",
						$stock_qty_max
					);
				}
				return $where;
			};
		}

		// Product URL filtering (external/affiliate link, _product_url meta).
		// Raw SQL rather than meta_query for the same reason as stock qty above:
		// WP's meta_query cannot express "meta row missing", which the is_empty
		// operator needs. Every column is alias-qualified — an unqualified
		// post_id/meta_key/meta_value becomes ambiguous the moment another meta
		// join (e.g. stock qty) is active in the same query.
		$product_url_join_callback   = null;
		$product_url_where_callback  = null;
		$product_url_marker_callback = null;

		if ( $has_product_url_filter ) {
			global $wpdb;

			// posts_join / posts_where fire on EVERY WP_Query for as long as they are
			// registered — including any a third-party pre_get_posts listener spins up
			// inside ours. Unscoped, those queries would inherit our WHERE; and because
			// the JOIN is added only once (the strpos guard), a nested query could even
			// receive the WHERE WITHOUT the JOIN and hard-fail on an unknown column.
			// So both callbacks below bail unless the query carries our private marker,
			// which this callback stamps onto our own query only. Same guard shape as
			// search_products() / REF_SEARCH_QUERY_VAR.
			$product_url_marker_callback = static function ( array $wp_query_args ): array {
				$wp_query_args[ self::PRODUCT_URL_QUERY_VAR ] = true;
				return $wp_query_args;
			};

			$product_url_join_callback = function ( string $join, \WP_Query $query ) use ( $wpdb ): string {
				if ( ! $query->get( self::PRODUCT_URL_QUERY_VAR ) ) {
					return $join;
				}
				if ( strpos( $join, 'wcabe_product_url_meta' ) === false ) {
					$join .= " LEFT JOIN {$wpdb->postmeta} AS wcabe_product_url_meta ON ( {$wpdb->posts}.ID = wcabe_product_url_meta.post_id AND wcabe_product_url_meta.meta_key = '_product_url' ) ";
				}
				return $join;
			};

			$is_external_sql = $this->sql_is_external_product();

			$product_url_where_callback = function ( string $where, \WP_Query $query ) use ( $wpdb, $product_url_operator, $product_url_value, $is_external_sql ): string {
				if ( ! $query->get( self::PRODUCT_URL_QUERY_VAR ) ) {
					return $where;
				}

				$col       = 'wcabe_product_url_meta.meta_value';
				$has_a_url = "( {$col} IS NOT NULL AND {$col} <> '' )";

				// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $has_a_url and $col are this method's own hardcoded column expressions; the user-supplied URL value is passed through prepare() via %s in every branch.
				switch ( $product_url_operator ) {
					case 'is_empty':
						$clause = "( {$col} IS NULL OR {$col} = '' )";
						break;

					case 'is_not_empty':
						$clause = $has_a_url;
						break;

					case 'not_contains':
						// Scoped to rows that HAVE a URL, so this reads as "URLs that
						// don't contain X" rather than "every external product without one".
						$clause = $wpdb->prepare(
							"( {$has_a_url} AND {$col} NOT LIKE %s )",
							'%' . $wpdb->esc_like( $product_url_value ) . '%'
						);
						break;

					case 'starts_with':
						$clause = $wpdb->prepare(
							"( {$has_a_url} AND {$col} LIKE %s )",
							$wpdb->esc_like( $product_url_value ) . '%'
						);
						break;

					case 'ends_with':
						$clause = $wpdb->prepare(
							"( {$has_a_url} AND {$col} LIKE %s )",
							'%' . $wpdb->esc_like( $product_url_value )
						);
						break;

					case 'contains':
					default:
						$clause = $wpdb->prepare(
							"( {$has_a_url} AND {$col} LIKE %s )",
							'%' . $wpdb->esc_like( $product_url_value ) . '%'
						);
						break;
				}
				// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

				// EVERY operator is scoped to external products, not just is_empty.
				// product_url is an external-only field: Product_Helper::format_product()
				// and the CSV exporter both emit '' for any other type, and the grid cell
				// is blank and read-only there. A non-external row carries _product_url
				// only as STALE meta (converted external → simple), so matching it would
				// surface a row whose Product URL is blank on every surface the user can
				// see, with no way to tell why it matched. Scoping the whole filter keeps
				// "what the filter finds" and "what the column shows" the same set.
				return $where . " AND ( {$clause} AND {$is_external_sql} ) ";
			};
		}

		// ── Combined variation-aware filtering: COGS, menu order, sale dates, image date ──
		//
		// ONE callback pair covers all four deliberately. Each of them can surface a
		// variable parent either on its OWN value or through a child variation, and
		// emitting them as separate `( own_i OR child_i )` clauses would let *different*
		// siblings satisfy different filters — surfacing a parent whose children are
		// then all rejected by variation_matches_filters(), i.e. an empty parent row.
		// (The sale-date filter already solved this across its own two ranges; this
		// generalises the same fix across filters.) The emitted shape is
		//
		//     ( own_A AND own_B AND … ) OR ( is_variable AND EXISTS ( … child_A AND child_B … ) )
		//
		// so a variable parent surfaces only when it matches entirely on its own
		// values, or when ONE renderable child satisfies every active predicate —
		// exactly what variation_matches_filters() accepts when it narrows the
		// children. Distributing the child branch this way also emits the correlated
		// subquery once instead of once per filter. With a single filter active the
		// shape collapses to that filter's previous `( own OR child )` clause, so
		// single-filter behaviour is unchanged.
		//
		// SCOPE: these four filters only. Price, stock status, stock quantity, manage
		// stock, backorders, SKU search and description search surface parents through
		// other mechanisms (meta_query, the OR-NULL stock posts_where above, IN
		// subqueries below) and are NOT folded in — a filter from this group combined
		// with one of those can still produce an empty parent row. Known and accepted;
		// folding the rest in is tracked separately.
		//
		// The child status list matches WC get_children() (publish/private only) so a
		// parent never surfaces via a variation that won't render. The child branch is
		// gated on the parent being variable — a variable->simple type conversion can
		// leave published variation posts behind, and a stale child must not surface
		// its now-simple parent (interleaving only narrows children of variable
		// parents, so such a false positive is uncorrectable downstream). COGS and
		// sale dates participate only when include_variations is on; with it off they
		// stay on their meta_query paths and never reach this callback, so with
		// variations off only menu order and image date are emitted here.
		$combined_join_callback  = null;
		$combined_where_callback = null;

		$cogs_min = isset( $filters['cogs_min'] ) && '' !== $filters['cogs_min'] ? (float) $filters['cogs_min'] : null;
		$cogs_max = isset( $filters['cogs_max'] ) && '' !== $filters['cogs_max'] ? (float) $filters['cogs_max'] : null;

		$menu_order_min = ( isset( $filters['menu_order_min'] ) && '' !== $filters['menu_order_min'] ) ? (int) $filters['menu_order_min'] : null;
		$menu_order_max = ( isset( $filters['menu_order_max'] ) && '' !== $filters['menu_order_max'] ) ? (int) $filters['menu_order_max'] : null;

		// Image-uploaded bounds. The signal is the featured image attachment's
		// post_date — a site-local DATETIME, the same basis the grid renders — so
		// day-precision Y-m-d bounds expand to literal day-start / day-end strings and
		// compare directly. No timestamp arithmetic, hence no DST edge (contrast the
		// sale-date bounds above, which are Unix timestamps stored in meta).
		$image_date_after  = isset( $filters['image_date_after'] ) ? (string) $filters['image_date_after'] : '';
		$image_date_before = isset( $filters['image_date_before'] ) ? (string) $filters['image_date_before'] : '';
		$image_date_min    = '' !== $image_date_after ? $image_date_after . ' 00:00:00' : null;
		$image_date_max    = '' !== $image_date_before ? $image_date_before . ' 23:59:59' : null;

		$use_cogs  = $include_variations && $has_cogs_filter;
		$use_sale  = $include_variations && $has_sale_date_filter;
		$use_menu  = ( null !== $menu_order_min || null !== $menu_order_max );
		$use_image = ( null !== $image_date_min || null !== $image_date_max );

		if ( $use_cogs || $use_sale || $use_menu || $use_image ) {
			global $wpdb;

			// Active sale ranges (either or both of from/to may be filtered).
			$sale_predicates = ! $use_sale ? [] : array_values(
				array_filter(
					[
						[
							'meta_key'     => '_sale_price_dates_from',
							'parent_alias' => 'wcabe_sale_from_meta',
							'child_alias'  => 'wcabe_sale_from_child',
							'min'          => $sale_start_min,
							'max'          => $sale_start_max,
						],
						[
							'meta_key'     => '_sale_price_dates_to',
							'parent_alias' => 'wcabe_sale_to_meta',
							'child_alias'  => 'wcabe_sale_to_child',
							'min'          => $sale_end_min,
							'max'          => $sale_end_max,
						],
					],
					static function ( array $range ): bool {
						return null !== $range['min'] || null !== $range['max'];
					}
				)
			);

			// Only COGS, sale dates and image date need parent-side joins; menu_order
			// reads a native wp_posts column.
			if ( $use_cogs || $use_sale || $use_image ) {
				$combined_join_callback = function ( string $join ) use ( $wpdb, $use_cogs, $use_image, $sale_predicates ): string {
					if ( $use_cogs && strpos( $join, 'wcabe_cogs_meta' ) === false ) {
						$join .= " LEFT JOIN {$wpdb->postmeta} AS wcabe_cogs_meta ON ( {$wpdb->posts}.ID = wcabe_cogs_meta.post_id AND wcabe_cogs_meta.meta_key = '_cogs_total_value' ) ";
					}

					foreach ( $sale_predicates as $range ) {
						if ( strpos( $join, $range['parent_alias'] ) === false ) {
							$join .= " LEFT JOIN {$wpdb->postmeta} AS {$range['parent_alias']} ON ( {$wpdb->posts}.ID = {$range['parent_alias']}.post_id AND {$range['parent_alias']}.meta_key = '{$range['meta_key']}' ) ";
						}
					}

					if ( $use_image && strpos( $join, 'wcabe_img_meta' ) === false ) {
						// No GROUP BY guard: a duplicate _thumbnail_id meta row would
						// duplicate the product row. Same accepted exposure as
						// wcabe_stock_meta / wcabe_cogs_meta — _thumbnail_id is written
						// through update_post_meta (single-row) on every core/WC path.
						// The post_type gate mirrors Product_Helper::get_image_upload_date(),
						// so a _thumbnail_id pointing at a non-attachment is excluded here
						// and renders blank there.
						$join .= " LEFT JOIN {$wpdb->postmeta} AS wcabe_img_meta ON ( {$wpdb->posts}.ID = wcabe_img_meta.post_id AND wcabe_img_meta.meta_key = '_thumbnail_id' ) ";
						$join .= " LEFT JOIN {$wpdb->posts} AS wcabe_img ON ( wcabe_img.ID = CAST( wcabe_img_meta.meta_value AS UNSIGNED ) AND wcabe_img.post_type = 'attachment' ) ";
					}

					return $join;
				};
			}

			$combined_where_callback = function ( string $where ) use (
				$wpdb,
				$include_variations,
				$use_cogs,
				$use_sale,
				$use_menu,
				$use_image,
				$sale_predicates,
				$cogs_min,
				$cogs_max,
				$menu_order_min,
				$menu_order_max,
				$image_date_min,
				$image_date_max
			): string {
				// Bounded comparison in the three shapes prepare() needs. $expr and $ph
				// are always this method's own literals, never request data.
				$build_bound = function ( string $expr, $min, $max, string $ph ) use ( $wpdb ): string {
					// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $expr is a hardcoded column/CAST expression and $ph a hardcoded placeholder token (invisible to the sniff but expanded by prepare()); the bound values are passed through prepare().
					if ( null !== $min && null !== $max ) {
						return $wpdb->prepare( "( {$expr} BETWEEN {$ph} AND {$ph} )", $min, $max );
					}
					if ( null !== $min ) {
						return $wpdb->prepare( "( {$expr} >= {$ph} )", $min );
					}
					return $wpdb->prepare( "( {$expr} <= {$ph} )", $max );
					// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				};

				$is_variable = $this->sql_is_variable_product();

				$own_parts   = [];
				$child_parts = [];
				$child_joins = '';

				if ( $use_cogs ) {
					$own_col       = 'wcabe_cogs_meta.meta_value';
					$child_col     = 'wcabe_child_cogs.meta_value';
					$child_joins  .= " INNER JOIN {$wpdb->postmeta} AS wcabe_child_cogs ON ( wcabe_child_cogs.post_id = c.ID AND wcabe_child_cogs.meta_key = '_cogs_total_value' ) ";
					$own_parts[]   = "( {$own_col} <> '' AND " . $build_bound( "CAST( {$own_col} AS DECIMAL(10,2) )", $cogs_min, $cogs_max, '%f' ) . ' )';
					$child_parts[] = "( {$child_col} <> '' AND " . $build_bound( "CAST( {$child_col} AS DECIMAL(10,2) )", $cogs_min, $cogs_max, '%f' ) . ' )';
				}

				if ( $use_menu ) {
					$own_parts[]   = $build_bound( "{$wpdb->posts}.menu_order", $menu_order_min, $menu_order_max, '%d' );
					$child_parts[] = $build_bound( 'c.menu_order', $menu_order_min, $menu_order_max, '%d' );
				}

				if ( $use_image ) {
					$child_joins  .= " INNER JOIN {$wpdb->postmeta} AS wcabe_child_img_meta ON ( wcabe_child_img_meta.post_id = c.ID AND wcabe_child_img_meta.meta_key = '_thumbnail_id' ) ";
					$child_joins  .= " INNER JOIN {$wpdb->posts} AS wcabe_child_img ON ( wcabe_child_img.ID = CAST( wcabe_child_img_meta.meta_value AS UNSIGNED ) AND wcabe_child_img.post_type = 'attachment' ) ";
					// A product with no image, a stale _thumbnail_id, or one pointing at
					// a non-attachment leaves post_date NULL through the LEFT JOIN, and
					// NULL fails every comparison — excluded, as intended.
					$own_parts[]   = $build_bound( 'wcabe_img.post_date', $image_date_min, $image_date_max, '%s' );
					$child_parts[] = $build_bound( 'wcabe_child_img.post_date', $image_date_min, $image_date_max, '%s' );
				}

				foreach ( $sale_predicates as $range ) {
					$parent_col    = "{$range['parent_alias']}.meta_value";
					$child_col     = "{$range['child_alias']}.meta_value";
					$child_joins  .= " INNER JOIN {$wpdb->postmeta} AS {$range['child_alias']} ON ( {$range['child_alias']}.post_id = c.ID AND {$range['child_alias']}.meta_key = '{$range['meta_key']}' ) ";
					$own_parts[]   = "( {$parent_col} <> '' AND " . $build_bound( "CAST( {$parent_col} AS UNSIGNED )", $range['min'], $range['max'], '%d' ) . ' )';
					$child_parts[] = "( {$child_col} <> '' AND " . $build_bound( "CAST( {$child_col} AS UNSIGNED )", $range['min'], $range['max'], '%d' ) . ' )';
				}

				if ( $use_sale ) {
					// A variable parent's own sale meta is necessarily stale (the plugin
					// treats sale dates as absent on variable parents and never writes
					// them), so while a sale filter is active such a parent may only
					// match through a child variation.
					$own_parts[] = "NOT {$is_variable}";
				}

				$own = empty( $own_parts ) ? '' : '( ' . implode( ' AND ', $own_parts ) . ' )';

				$child = '';
				if ( $include_variations && ! empty( $child_parts ) ) {
					$child = "( {$is_variable} AND EXISTS ( SELECT 1 FROM {$wpdb->posts} c{$child_joins}"
						. " WHERE c.post_parent = {$wpdb->posts}.ID AND c.post_type = 'product_variation'"
						. " AND c.post_status IN ( 'publish', 'private' ) AND " . implode( ' AND ', $child_parts ) . ' ) )';
				}

				// Parenthesize so the OR cannot escape the query's other predicates.
				if ( '' !== $own && '' !== $child ) {
					$where .= " AND ( {$own} OR {$child} ) ";
				} elseif ( '' !== $own ) {
					$where .= " AND {$own} ";
				} elseif ( '' !== $child ) {
					$where .= " AND {$child} ";
				}

				return $where;
			};
		}

		if ( $needs_custom_query ) {
			add_filter(
				'woocommerce_product_data_store_cpt_get_products_query',
				$filter_callback,
				10,
				2
			);
		}

		if ( $stock_qty_join_callback ) {
			add_filter( 'posts_join', $stock_qty_join_callback, 10, 1 );
			add_filter( 'posts_where', $stock_qty_where_callback, 10, 1 );
		}

		if ( $product_url_join_callback ) {
			// Marker first — it must be on the query args before WP_Query is built.
			add_filter( 'woocommerce_product_data_store_cpt_get_products_query', $product_url_marker_callback, 10, 1 );
			add_filter( 'posts_join', $product_url_join_callback, 10, 2 );
			add_filter( 'posts_where', $product_url_where_callback, 10, 2 );
		}

		if ( $combined_join_callback ) {
			add_filter( 'posts_join', $combined_join_callback, 10, 1 );
		}
		if ( $combined_where_callback ) {
			add_filter( 'posts_where', $combined_where_callback, 10, 1 );
		}

		if ( $search_join_callback ) {
			add_filter( 'posts_join', $search_join_callback, 10, 1 );
		}
		if ( $search_where_callback ) {
			add_filter( 'posts_where', $search_where_callback, 10, 1 );
		}
		if ( $description_where_callback ) {
			add_filter( 'posts_where', $description_where_callback, 10, 1 );
		}
		if ( $short_desc_where_callback ) {
			add_filter( 'posts_where', $short_desc_where_callback, 10, 1 );
		}

		if ( $id_where_callback ) {
			add_filter( 'posts_where', $id_where_callback, 10, 1 );
		}

		try {
			$results = wc_get_products( $args );
		} finally {
			if ( $needs_custom_query ) {
				remove_filter(
					'woocommerce_product_data_store_cpt_get_products_query',
					$filter_callback,
					10
				);
			}
			if ( $stock_qty_join_callback ) {
				remove_filter( 'posts_join', $stock_qty_join_callback, 10 );
				remove_filter( 'posts_where', $stock_qty_where_callback, 10 );
			}
			if ( $product_url_join_callback ) {
				remove_filter( 'woocommerce_product_data_store_cpt_get_products_query', $product_url_marker_callback, 10 );
				remove_filter( 'posts_join', $product_url_join_callback, 10 );
				remove_filter( 'posts_where', $product_url_where_callback, 10 );
			}
			if ( $combined_join_callback ) {
				remove_filter( 'posts_join', $combined_join_callback, 10 );
			}
			if ( $combined_where_callback ) {
				remove_filter( 'posts_where', $combined_where_callback, 10 );
			}
			if ( $search_join_callback ) {
				remove_filter( 'posts_join', $search_join_callback, 10 );
			}
			if ( $search_where_callback ) {
				remove_filter( 'posts_where', $search_where_callback, 10 );
			}
			if ( $description_where_callback ) {
				remove_filter( 'posts_where', $description_where_callback, 10 );
			}
			if ( $short_desc_where_callback ) {
				remove_filter( 'posts_where', $short_desc_where_callback, 10 );
			}
			if ( $id_where_callback ) {
				remove_filter( 'posts_where', $id_where_callback, 10 );
			}
		}

		if ( $ids_only_all_variable ) {
			// wc_get_products returns a plain array of IDs in this mode (paginate=false, return=ids).
			return [
				'products'    => is_array( $results ) ? $results : [],
				'total'       => is_array( $results ) ? count( $results ) : 0,
				'total_pages' => 1,
			];
		}

		return [
			'products'    => $results->products,
			'total'       => (int) $results->total,
			'total_pages' => (int) $results->max_num_pages,
		];
	}

	/**
	 * Build the post_title search WHERE clause for the given match mode.
	 *
	 * - 'all' (default): every whitespace-separated word must appear (joined with AND).
	 * - 'any': at least one word must appear (joined with OR).
	 * - 'phrase' or a single-word term: the whole term as one LIKE
	 *   (matches the historical behavior — contiguous substring, order-sensitive).
	 *
	 * Multi-word matching splits on whitespace and caps at 10 words to bound the
	 * number of LIKE clauses. The fragment is parenthesized so the caller can
	 * safely AND it with the SKU clause.
	 *
	 * @param \wpdb  $wpdb WordPress database handle.
	 * @param string $term Sanitized search term.
	 * @param string $mode One of 'phrase', 'all', 'any'.
	 * @return string Prepared SQL fragment (already wrapped in parentheses).
	 */
	private function build_name_search_clause( \wpdb $wpdb, string $term, string $mode ): string {
		$words = [];
		if ( 'phrase' !== $mode ) {
			$split = preg_split( '/\s+/', trim( $term ), -1, PREG_SPLIT_NO_EMPTY );
			$words = is_array( $split ) ? $split : [];
		}

		// Phrase mode, or fewer than two words: original whole-term LIKE.
		if ( count( $words ) < 2 ) {
			$like = '%' . $wpdb->esc_like( $term ) . '%';
			return $wpdb->prepare( "( {$wpdb->posts}.post_title LIKE %s )", $like );
		}

		// Cap the word count to bound the LIKE chain length.
		$words     = array_slice( $words, 0, 10 );
		$connector = ( 'any' === $mode ) ? 'OR' : 'AND';

		$likes  = [];
		$values = [];
		foreach ( $words as $word ) {
			$likes[]  = "{$wpdb->posts}.post_title LIKE %s";
			$values[] = '%' . $wpdb->esc_like( $word ) . '%';
		}

		$sql = '( ' . implode( " {$connector} ", $likes ) . ' )';

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $sql is a fixed chain of `%s` placeholders (one per word), each expanded by prepare() via the spread of $values below.
		return $wpdb->prepare( $sql, ...$values );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
	}

	/**
	 * Build the SKU search WHERE clause for the given match mode.
	 *
	 * A comma-separated term is a LIST OF VALUES applied under the selected
	 * mode — the mode is authoritative, the comma only multiplies it. The four
	 * positive modes OR their values together (match ANY); not_contains ANDs
	 * them (match NONE).
	 *
	 * Mode '' is the legacy "auto" behaviour, preserved for requests and saved
	 * views written before match modes existed: a comma in the term means
	 * exact IN, otherwise a whole-term substring LIKE. It maps onto
	 * is_exactly / contains, which produce that same SQL — with two
	 * deliberate exceptions, not regressions: "0" is now treated as a real
	 * token (see split_sku_term()) instead of being dropped by truthiness
	 * filtering, and the token count is capped at self::SKU_SEARCH_MAX_TOKENS.
	 *
	 * not_contains reads the SKU through COALESCE so a product with no SKU (or
	 * no lookup row at all — the JOIN is a LEFT JOIN) counts as "does not
	 * contain". The positive modes deliberately keep the bare column: NULL LIKE
	 * is NULL, which correctly excludes, and the plain column stays
	 * index-eligible for the anchored LIKE of starts_with.
	 *
	 * The fragment is parenthesized so the caller can safely AND it with the
	 * name clause.
	 *
	 * @param \wpdb  $wpdb
	 * @param string $term               Raw (already sanitized) search_sku value.
	 * @param string $mode               One of self::SKU_SEARCH_MODES, or '' for auto/legacy.
	 * @param bool   $include_variations Whether to also surface parents via a matching child.
	 * @return string SQL fragment, or '' when the term holds no usable tokens.
	 */
	private function build_sku_search_clause( \wpdb $wpdb, string $term, string $mode, bool $include_variations ): string {
		$mode   = self::normalize_sku_mode( $mode );
		$tokens = self::split_sku_term( $term );

		if ( '' === $mode ) {
			// Legacy auto: the comma was the (implicit) mode selector.
			$mode = ( strpos( $term, ',' ) !== false ) ? 'is_exactly' : 'contains';
		}

		// Comma-only term ( ",,, " ) yields no tokens — no clause, as before.
		if ( empty( $tokens ) ) {
			return '';
		}

		$negated = ( 'not_contains' === $mode );

		/**
		 * Build a parenthesized predicate over one column for every token.
		 *
		 * @param string $column SQL column expression.
		 * @return array{0: string, 1: string[]} [ sql, prepare values ]
		 */
		$build_predicate = function ( string $column ) use ( $wpdb, $mode, $tokens, $negated ): array {
			if ( 'is_exactly' === $mode ) {
				$placeholders = implode( ',', array_fill( 0, count( $tokens ), '%s' ) );
				return [ "( {$column} IN ({$placeholders}) )", $tokens ];
			}

			$operator  = $negated ? 'NOT LIKE' : 'LIKE';
			$connector = $negated ? ' AND ' : ' OR ';

			$parts  = [];
			$values = [];
			foreach ( $tokens as $token ) {
				$escaped = $wpdb->esc_like( $token );
				switch ( $mode ) {
					case 'starts_with':
						$values[] = $escaped . '%';
						break;
					case 'ends_with':
						$values[] = '%' . $escaped;
						break;
					default: // contains / not_contains.
						$values[] = '%' . $escaped . '%';
						break;
				}
				$parts[] = "{$column} {$operator} %s";
			}

			return [ '( ' . implode( $connector, $parts ) . ' )', $values ];
		};

		$parent_column = $negated ? "COALESCE( wcabe_sku_lookup.sku, '' )" : 'wcabe_sku_lookup.sku';
		[ $parent_sql, $parent_values ] = $build_predicate( $parent_column );

		if ( ! $include_variations ) {
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $parent_sql is a fixed chain of `%s` placeholders (one per token), each expanded by prepare() via the spread below.
			return $wpdb->prepare( $parent_sql, ...$parent_values );
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		}

		// Also surface a parent whose child variation matches, so
		// interleave_variations() can show that variation. Status predicate
		// matches WC get_children(), which returns only publish/private
		// variations. The child branch is gated on the parent being variable —
		// a stale variation left behind by a variable->simple type conversion
		// must not surface its now-simple parent.
		//
		// not_contains joins LEFT with meta_key in the ON clause so a variation
		// with no _sku row still counts as "does not contain"; an INNER JOIN
		// would make it invisible.
		$child_column = $negated ? "COALESCE( pm.meta_value, '' )" : 'pm.meta_value';
		[ $child_sql, $child_values ] = $build_predicate( $child_column );

		$child_join = $negated
			? "LEFT JOIN {$wpdb->postmeta} pm ON ( p.ID = pm.post_id AND pm.meta_key = '_sku' )"
			: "INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id";
		$meta_key_where = $negated ? '' : " AND pm.meta_key = '_sku'";

		$is_variable = $this->sql_is_variable_product();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $parent_sql/$child_sql are fixed chains of `%s` placeholders (one per token), all expanded by prepare() via the merged spread below.
		return $wpdb->prepare(
			"( {$parent_sql}"
			. " OR ( {$is_variable} AND {$wpdb->posts}.ID IN ("
			. " SELECT p.post_parent FROM {$wpdb->posts} p"
			. " {$child_join}"
			. " WHERE p.post_type = 'product_variation'"
			. " AND p.post_status IN ('publish','private')"
			. $meta_key_where
			. " AND {$child_sql}"
			. ' ) ) )',
			...array_merge( $parent_values, $child_values )
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
	}

	/**
	 * Build a WC date range string for date_created / date_modified args.
	 *
	 * WooCommerce date query supports three formats:
	 * - Both bounds:  '2025-01-01...2025-03-15' (day-precision, inclusive)
	 * - After only:   '>=2025-01-01'
	 * - Before only:  '<=2025-03-15'
	 *
	 * Day-precision queries (no time component) are inherently inclusive of
	 * the full day on both sides, so no 23:59:59 suffix is needed.
	 *
	 * @param string $after  Start date (YYYY-MM-DD) or empty.
	 * @param string $before End date (YYYY-MM-DD) or empty.
	 * @return string WC range string.
	 */
	private function build_date_range( string $after, string $before ): string {
		if ( $after && $before ) {
			return $after . '...' . $before;
		}
		if ( $after ) {
			return '>=' . $after;
		}
		return '<=' . $before;
	}

	/**
	 * Resolve a sale-date filter range to site-local Unix timestamp bounds.
	 *
	 * _sale_price_dates_from / _sale_price_dates_to are stored as Unix timestamps
	 * derived from site-local dates, and the grid renders them in site time — so
	 * bounds must be computed in site time too.
	 *
	 * The upper bound is derived from an explicit local 23:59:59, NOT from
	 * "local midnight + DAY_IN_SECONDS - 1": a local day is 23 or 25 hours long
	 * across a DST transition, so the arithmetic form would spill into the next
	 * day or drop the final hour.
	 *
	 * @param string $after  Start date (YYYY-MM-DD) or empty.
	 * @param string $before End date (YYYY-MM-DD) or empty.
	 * @return array{0: ?int, 1: ?int} [ min_timestamp, max_timestamp ], null when unbounded.
	 */
	private function sale_date_filter_bounds( string $after, string $before ): array {
		$min = '' !== $after ? wc_string_to_datetime( $after )->getTimestamp() : null;
		$max = '' !== $before ? wc_string_to_datetime( $before . ' 23:59:59' )->getTimestamp() : null;

		return [ $min, $max ];
	}

	/**
	 * SQL EXISTS expression testing whether the current wp_posts row is a
	 * variable product.
	 *
	 * Used by the posts_where filter callbacks to gate child-variation EXISTS
	 * branches on the parent actually being variable. A variable->simple type
	 * conversion can leave published variation posts behind, and without the
	 * gate a stale child's matching meta would surface its now-simple parent —
	 * a false-positive row interleave_variations() can neither narrow nor
	 * remove, since it only processes children of variable parents.
	 *
	 * @return string
	 */
	private function sql_is_variable_product(): string {
		global $wpdb;

		// Covers third-party variable subclasses (variable-subscription, …), not
		// just the native 'variable' slug (#137). Slugs come from registered
		// product classes, not user input, but are escaped anyway.
		$slugs_in = implode(
			',',
			array_map(
				static fn( string $slug ): string => "'" . esc_sql( $slug ) . "'",
				self::get_variable_product_types()
			)
		);

		return "EXISTS ( SELECT 1 FROM {$wpdb->term_relationships} tr"
			. " INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id"
			. " INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id"
			. " WHERE tr.object_id = {$wpdb->posts}.ID AND tt.taxonomy = 'product_type' AND t.slug IN ( {$slugs_in} ) )";
	}

	/**
	 * SQL predicate matching external (affiliate) products.
	 *
	 * Mirrors sql_is_variable_product(). Scopes EVERY Product URL filter operator
	 * to the only type that surfaces the field — see the note at the filter's
	 * where-callback.
	 *
	 * @return string
	 */
	private function sql_is_external_product(): string {
		global $wpdb;

		return "EXISTS ( SELECT 1 FROM {$wpdb->term_relationships} tr"
			. " INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id"
			. " INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id"
			. " WHERE tr.object_id = {$wpdb->posts}.ID AND tt.taxonomy = 'product_type' AND t.slug = 'external' )";
	}

	/**
	 * Parse an ID filter expression into individual IDs and ranges.
	 *
	 * Accepts comma-separated IDs and ranges. Examples:
	 * - "234"         → { ids: [234], ranges: [] }
	 * - "234,345"     → { ids: [234, 345], ranges: [] }
	 * - "450-576"     → { ids: [], ranges: [{start:450, end:576}] }
	 * - "234,450-576" → { ids: [234], ranges: [{start:450, end:576}] }
	 *
	 * @param string $expression Raw expression string.
	 * @return array{ ids: int[], ranges: array<array{start: int, end: int}> }
	 */
	private static function parse_id_expression( string $expression ): array {
		$ids    = [];
		$ranges = [];
		$parts  = array_map( 'trim', explode( ',', $expression ) );

		foreach ( $parts as $part ) {
			if ( '' === $part ) {
				continue;
			}

			if ( strpos( $part, '-' ) !== false ) {
				// Range: "450-576" (reversed ranges like "576-450" are auto-swapped).
				$range = explode( '-', $part, 2 );
				$start = absint( trim( $range[0] ) );
				$end   = absint( trim( $range[1] ) );
				if ( $start > $end ) {
					[ $start, $end ] = [ $end, $start ];
				}
				if ( $start > 0 && $end > 0 ) {
					$ranges[] = [ 'start' => $start, 'end' => $end ];
				}
			} else {
				$id = absint( $part );
				if ( $id > 0 ) {
					$ids[] = $id;
				}
			}
		}

		return [
			'ids'    => array_values( array_unique( $ids ) ),
			'ranges' => $ranges,
		];
	}

	/**
	 * Prime attachment post caches for variation images so
	 * wp_get_attachment_image_url() inside format_variation() doesn't
	 * trigger per-image DB queries.
	 *
	 * MUST be called after _prime_post_caches() has primed postmeta,
	 * because the get_post_meta() calls here read from that cache.
	 *
	 * @param array $variation_ids Variation post IDs whose image caches to prime.
	 */
	private function prime_variation_image_caches( array $variation_ids ): void {
		$image_ids = [];
		foreach ( $variation_ids as $vid ) {
			$img = get_post_meta( $vid, '_thumbnail_id', true );
			if ( $img ) {
				$image_ids[] = (int) $img;
			}
		}
		if ( ! empty( $image_ids ) ) {
			_prime_post_caches( array_unique( $image_ids ), false, false );
		}
	}

	/**
	 * Interleave variation rows after their parent variable products.
	 *
	 * @param array $formatted_products Formatted product arrays from format_product().
	 * @param array $filters            Active filters to apply to variations.
	 * @param array $children_map       Optional map of parent_id => [child_ids].
	 *                                  When provided, avoids redundant wc_get_product()
	 *                                  calls to re-load variable parents.
	 * @return array
	 */
	// TODO: Phase 5 — consider capping variations per product when include_variations is on,
	// for extreme edge cases (5000+ variations on a single product).
	private function interleave_variations( array $formatted_products, array $filters = [], array $children_map = [] ): array {
		$result          = [];
		$has_meta_filter = $this->has_variation_meta_filters( $filters );

		foreach ( $formatted_products as $product ) {
			$result[] = $product;

			// variation_count is only non-zero for variable-capable products
			// (format_product gates it on instanceof WC_Product_Variable), so it
			// doubles as the "has interleavable children" signal — covering
			// third-party variable subclasses, not just type === 'variable' (#137).
			if ( ! empty( $product['variation_count'] ) ) {
				// Use pre-collected children IDs when available, falling back to
				// loading the parent product (should only happen if called without
				// a children map, e.g. from a future code path).
				$children = $children_map[ $product['id'] ] ?? null;
				if ( null === $children ) {
					$wc_product = wc_get_product( $product['id'] );
					$children   = $wc_product ? $wc_product->get_children() : [];
				}

				// If the parent surfaced via its OWN SKU, show all its variations:
				// a SKU match on the product itself means "show this product", not
				// "filter its variants". Other meta filters still narrow children.
				//
				// NOT for not_contains: under a negative mode nearly every parent
				// matches on its own SKU, so honouring the rule there would switch
				// variation narrowing off wholesale and show children whose SKUs DO
				// contain the term. Accepted consequence: a parent that passes
				// not_contains while all of its children fail renders as an empty
				// parent row — the same class of edge as the limitation below.
				//
				// Inverse edge, positive modes: build_sku_search_clause() ORs the
				// parent's own SKU with "any child matches" — a parent whose OWN
				// SKU does NOT match still surfaces (and its non-matching own SKU
				// is what the grid displays) as long as at least one child does.
				// That parent row's visible SKU therefore will not itself contain
				// the searched term. Intentional: the parent row is a container for
				// the matching child, not a claim that the parent's own SKU matches.
				//
				// Known limitation: when search_sku and search_description match
				// DIFFERENT siblings, the SQL ORs surface the parent but the
				// per-child AND below can hide both → empty parent. Pre-existing
				// with search_description; not resolved here.
				$child_filters         = $filters;
				$child_has_meta_filter = $has_meta_filter;
				$sku_mode              = self::normalize_sku_mode( $filters['search_sku_mode'] ?? '' );
				if (
					$has_meta_filter
					&& 'not_contains' !== $sku_mode
					&& true === $this->sku_term_matches( (string) ( $product['sku'] ?? '' ), (string) ( $filters['search_sku'] ?? '' ), $sku_mode )
				) {
					unset( $child_filters['search_sku'], $child_filters['search_sku_mode'] );
					$child_has_meta_filter = $this->has_variation_meta_filters( $child_filters );
				}

				foreach ( $children as $child_id ) {
					$variation = wc_get_product( $child_id );
					if ( $variation && $variation->is_type( 'variation' ) ) {
						if ( $child_has_meta_filter && ! $this->variation_matches_filters( $variation, $child_filters ) ) {
							continue;
						}
						$result[] = Product_Helper::format_variation( $variation );
					}
				}
			}
		}

		return $result;
	}

	// TODO: If post-launch profiling shows repeated queries across
	// filter-change cycles are expensive on large stores, cache the
	// result in a transient keyed on md5(serialize($filters)) with
	// ~60s TTL. React Query already handles same-filter pagination
	// client-side, so this would only help the filter-churn case.
	/**
	 * Count total rows (parents + variations) that would be rendered if
	 * include_variations=true for the current filter set, across ALL matching
	 * pages. Only the variable-parents' children contribute extra rows; simple,
	 * grouped, and external products already count as one row each in $total.
	 *
	 * Returns an approximate flag because the raw COUNT(*) does not replicate
	 * variation_matches_filters() — variation-level filters (price, stock_qty,
	 * menu_order, manage_stock, backorders, search_description, search_sku) cause
	 * an over-count at render time. Accepted as a safe upper bound.
	 *
	 * @param int   $total_parents Total parents matching filters (from main query).
	 * @param array $filters       Same filters passed to get_products_wc_crud().
	 * @return array{total: int, is_approximate: bool}
	 */
	private function get_total_with_variations( int $total_parents, array $filters ): array {
		$variable_parent_ids = $this->get_matching_variable_parent_ids( $filters );

		if ( empty( $variable_parent_ids ) ) {
			return [
				'total'          => $total_parents,
				'is_approximate' => false,
			];
		}

		global $wpdb;
		$variation_count = 0;

		// Chunk to keep prepared-statement size bounded regardless of how many
		// variable parents match. 1000 placeholders per query stays well under
		// max_allowed_packet / max_prepared_stmt_count on default MySQL configs.
		foreach ( array_chunk( $variable_parent_ids, 1000 ) as $chunk ) {
			$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			// post_status IN ('publish', 'private') mirrors the render path:
			// WC_Product_Variable::get_children() queries variation children with
			// post_status => array( publish, private ) (verified in WC 10.8.1,
			// class-wc-product-variable-data-store-cpt.php), so the grid only ever
			// renders those. Counting draft/pending here would over-report rows
			// that never display. Parent status filtering is already applied via
			// the parent-ID query above; this clause is the independent
			// VARIATION-status axis in WC's data model.
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $placeholders is a comma-joined string of `%d` placeholders, one per element of $chunk, all expanded by prepare() via spread.
			$sql          = $wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->posts}
				 WHERE post_type = 'product_variation'
				   AND post_status IN ('publish', 'private')
				   AND post_parent IN ($placeholders)",
				...$chunk
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- $sql is the return value of $wpdb->prepare() above; direct query needed for COUNT(*) over chunked IN list, no caching needed because this runs only on filtered admin-side total recomputes.
			$variation_count += (int) $wpdb->get_var( $sql );
		}

		return [
			'total'          => $total_parents + $variation_count,
			'is_approximate' => $this->has_variation_meta_filters( $filters ),
		];
	}

	/**
	 * Get the IDs of all variable-type parent products matching the given
	 * filters, across all pages. Delegates to get_products_wc_crud() in
	 * IDs-only unlimited mode so the filter semantics are identical to the
	 * main paginated query (include_variations=true is load-bearing — see note
	 * inside: stock_qty and search_description filters behave differently).
	 *
	 * @param array $filters
	 * @return int[]
	 */
	private function get_matching_variable_parent_ids( array $filters ): array {
		$result = $this->get_products_wc_crud(
			1,      // page (unused when paginate=false)
			-1,     // per_page (overridden to -1 internally)
			$filters,
			true,   // include_variations — MUST mirror main query's semantics
			true    // ids_only_all_variable
		);
		return array_values( array_filter( array_map( 'absint', $result['products'] ) ) );
	}

	/**
	 * Check whether any variation-applicable meta filters are active.
	 *
	 * @param array $filters
	 * @return bool
	 */
	private function has_variation_meta_filters( array $filters ): bool {
		if ( ! empty( $filters['price_min'] ) || ! empty( $filters['price_max'] ) ) {
			return true;
		}
		if ( ! empty( $filters['stock_status'] ) ) {
			return true;
		}
		if ( isset( $filters['stock_qty_min'] ) && '' !== $filters['stock_qty_min'] ) {
			return true;
		}
		if ( isset( $filters['stock_qty_max'] ) && '' !== $filters['stock_qty_max'] ) {
			return true;
		}
		if ( isset( $filters['menu_order_min'] ) && '' !== $filters['menu_order_min'] ) {
			return true;
		}
		if ( isset( $filters['menu_order_max'] ) && '' !== $filters['menu_order_max'] ) {
			return true;
		}
		if (
			( ( isset( $filters['cogs_min'] ) && '' !== $filters['cogs_min'] ) || ( isset( $filters['cogs_max'] ) && '' !== $filters['cogs_max'] ) )
			&& Product_Helper::is_cogs_enabled()
		) {
			return true;
		}
		if ( ! empty( $filters['manage_stock'] ) ) {
			return true;
		}
		if ( ! empty( $filters['backorders'] ) ) {
			return true;
		}
		foreach ( [ 'sale_start_after', 'sale_start_before', 'sale_end_after', 'sale_end_before' ] as $sale_param ) {
			if ( isset( $filters[ $sale_param ] ) && '' !== $filters[ $sale_param ] ) {
				return true;
			}
		}
		foreach ( [ 'image_date_after', 'image_date_before' ] as $image_param ) {
			if ( isset( $filters[ $image_param ] ) && '' !== $filters[ $image_param ] ) {
				return true;
			}
		}
		if ( ! empty( $filters['search_description'] ) ) {
			return true;
		}
		// Strict '' test, not empty(): "0" is a valid SKU.
		if ( $this->sku_term_is_effective( (string) ( $filters['search_sku'] ?? '' ) ) ) {
			return true;
		}
		// search_short_description is not checked — variations don't have short
		// descriptions; the parent-level post_excerpt filter is sufficient.
		// product_url is not checked either — only external products carry one,
		// and an external product is never variable, so the filter can never
		// surface a parent through a child variation.
		return false;
	}

	/**
	 * Whether a search_sku term would produce an actual SQL clause. False for an
	 * empty term or a comma-only term with no real tokens — the query builds no
	 * clause in those cases. Shared so per-variation narrowing and the
	 * approximate-count flag agree on what counts as an active SKU filter.
	 *
	 * Deliberately takes no mode: effectiveness is mode-invariant, because every
	 * mode (and the legacy auto branch) builds its clause from the same token
	 * list — see build_sku_search_clause(), which returns '' on an empty list
	 * regardless of mode.
	 *
	 * @param string $term Raw search_sku filter value.
	 * @return bool
	 */
	private function sku_term_is_effective( string $term ): bool {
		return [] !== self::split_sku_term( sanitize_text_field( $term ) );
	}

	/**
	 * Match a SKU against a search_sku term + mode, mirroring the SQL built by
	 * build_sku_search_clause() and its sanitization. Returns null when the term
	 * is not an effective filter, so callers neither surface nor narrow on it —
	 * callers compare against true/false strictly and rely on that third state.
	 * mb_* keeps case-folding parity with MySQL's default utf8mb4_*_ci collation
	 * for multibyte SKUs.
	 *
	 * The positive modes match ANY token; not_contains must miss EVERY token,
	 * and an empty SKU therefore matches it — mirroring the COALESCE in the SQL.
	 *
	 * @param string $sku  The SKU to test.
	 * @param string $term Raw search_sku filter value.
	 * @param mixed  $mode Raw search_sku_mode filter value (normalised here).
	 * @return bool|null
	 */
	private function sku_term_matches( string $sku, string $term, $mode = '' ): ?bool {
		if ( ! $this->sku_term_is_effective( $term ) ) {
			return null;
		}

		$term   = sanitize_text_field( $term );
		$mode   = self::normalize_sku_mode( $mode );
		$tokens = self::split_sku_term( $term );

		if ( '' === $mode ) {
			// Legacy auto: the comma was the (implicit) mode selector.
			$mode = ( strpos( $term, ',' ) !== false ) ? 'is_exactly' : 'contains';
		}

		$sku_folded = mb_strtolower( $sku );

		if ( 'is_exactly' === $mode ) {
			$folded = array_map(
				static fn( string $token ): string => mb_strtolower( $token ),
				$tokens
			);
			return in_array( $sku_folded, $folded, true );
		}

		foreach ( $tokens as $token ) {
			$token_folded = mb_strtolower( $token );

			switch ( $mode ) {
				case 'starts_with':
					$hit = 0 === mb_strpos( $sku_folded, $token_folded );
					break;
				case 'ends_with':
					$token_length = mb_strlen( $token_folded );
					$hit          = $token_length <= mb_strlen( $sku_folded )
						&& mb_substr( $sku_folded, -$token_length ) === $token_folded;
					break;
				default: // contains / not_contains.
					$hit = false !== mb_strpos( $sku_folded, $token_folded );
					break;
			}

			if ( 'not_contains' === $mode ) {
				// Must miss every token — one hit disqualifies.
				if ( $hit ) {
					return false;
				}
			} elseif ( $hit ) {
				// Positive modes match any token — one hit is enough.
				return true;
			}
		}

		return 'not_contains' === $mode;
	}

	/**
	 * Check whether a variation matches all active meta-based filters.
	 *
	 * Uses WC getter methods for consistency with Product_Helper.
	 * Each filter is only checked if set — missing filters are not restrictive.
	 *
	 * @param \WC_Product $variation
	 * @param array       $filters
	 * @return bool
	 */
	private function variation_matches_filters( \WC_Product $variation, array $filters ): bool {
		// Price range.
		if ( ! empty( $filters['price_min'] ) || ! empty( $filters['price_max'] ) ) {
			$price = (float) $variation->get_price();
			if ( ! empty( $filters['price_min'] ) && $price < (float) wc_format_decimal( $filters['price_min'] ) ) {
				return false;
			}
			if ( ! empty( $filters['price_max'] ) && $price > (float) wc_format_decimal( $filters['price_max'] ) ) {
				return false;
			}
		}

		// Stock status.
		if ( ! empty( $filters['stock_status'] ) ) {
			if ( ! in_array( $variation->get_stock_status(), (array) $filters['stock_status'], true ) ) {
				return false;
			}
		}

		// Stock quantity range.
		$has_qty_min = isset( $filters['stock_qty_min'] ) && '' !== $filters['stock_qty_min'];
		$has_qty_max = isset( $filters['stock_qty_max'] ) && '' !== $filters['stock_qty_max'];
		if ( $has_qty_min || $has_qty_max ) {
			$qty = $variation->get_stock_quantity();
			// Variations without a stock value (null) don't match quantity filters.
			if ( null === $qty ) {
				return false;
			}
			if ( $has_qty_min && $qty < (float) $filters['stock_qty_min'] ) {
				return false;
			}
			if ( $has_qty_max && $qty > (float) $filters['stock_qty_max'] ) {
				return false;
			}
		}

		// Cost of Goods range — match on the variation's OWN defined value (null =
		// inherits parent, treated as no-match, like stock qty). Gated on
		// is_cogs_enabled() so get_cogs_value() never fires when the feature is off.
		$has_cogs_min = isset( $filters['cogs_min'] ) && '' !== $filters['cogs_min'];
		$has_cogs_max = isset( $filters['cogs_max'] ) && '' !== $filters['cogs_max'];
		if ( ( $has_cogs_min || $has_cogs_max ) && Product_Helper::is_cogs_enabled() ) {
			$cogs = $variation->get_cogs_value();
			if ( null === $cogs ) {
				return false;
			}
			if ( $has_cogs_min && $cogs < (float) $filters['cogs_min'] ) {
				return false;
			}
			if ( $has_cogs_max && $cogs > (float) $filters['cogs_max'] ) {
				return false;
			}
		}

		// Menu order range — the variation's own value (get_menu_order() is always
		// an int, default 0; no null-guard needed like stock qty / COGS).
		$has_menu_min = isset( $filters['menu_order_min'] ) && '' !== $filters['menu_order_min'];
		$has_menu_max = isset( $filters['menu_order_max'] ) && '' !== $filters['menu_order_max'];
		if ( $has_menu_min || $has_menu_max ) {
			$order = $variation->get_menu_order();
			if ( $has_menu_min && $order < (int) $filters['menu_order_min'] ) {
				return false;
			}
			if ( $has_menu_max && $order > (int) $filters['menu_order_max'] ) {
				return false;
			}
		}

		// Sale-schedule date ranges — the variation's OWN schedule (null = no sale
		// scheduled, treated as no-match, like stock qty / COGS). Y-m-d strings are
		// zero-padded so lexical comparison is chronological, and WC_DateTime::date()
		// renders in site time — the same basis as the SQL bounds.
		$sale_date_ranges = [
			[ 'get_date_on_sale_from', 'sale_start_after', 'sale_start_before' ],
			[ 'get_date_on_sale_to', 'sale_end_after', 'sale_end_before' ],
		];
		foreach ( $sale_date_ranges as list( $getter, $after_key, $before_key ) ) {
			$has_after  = isset( $filters[ $after_key ] ) && '' !== $filters[ $after_key ];
			$has_before = isset( $filters[ $before_key ] ) && '' !== $filters[ $before_key ];
			if ( ! $has_after && ! $has_before ) {
				continue;
			}

			$sale_date = $variation->{$getter}();
			if ( null === $sale_date ) {
				return false;
			}

			$value = $sale_date->date( 'Y-m-d' );
			if ( $has_after && $value < $filters[ $after_key ] ) {
				return false;
			}
			if ( $has_before && $value > $filters[ $before_key ] ) {
				return false;
			}
		}

		// Image-uploaded date range — the variation's OWN featured image ('edit'
		// context bypasses the filter that inherits the parent image for imageless
		// variations, matching format_variation()). No own image, a stale
		// _thumbnail_id, or one pointing at a non-attachment = no match, like stock
		// qty / COGS / sale dates. Y-m-d strings are zero-padded so lexical
		// comparison is chronological, and the attachment post_date is site-local —
		// the same basis as the SQL bounds.
		$has_image_after  = isset( $filters['image_date_after'] ) && '' !== $filters['image_date_after'];
		$has_image_before = isset( $filters['image_date_before'] ) && '' !== $filters['image_date_before'];
		if ( $has_image_after || $has_image_before ) {
			$image_date = Product_Helper::get_image_upload_date( (int) $variation->get_image_id( 'edit' ) );
			if ( '' === $image_date ) {
				return false;
			}

			$value = substr( $image_date, 0, 10 );
			if ( $has_image_after && $value < $filters['image_date_after'] ) {
				return false;
			}
			if ( $has_image_before && $value > $filters['image_date_before'] ) {
				return false;
			}
		}

		// Manage stock.
		if ( ! empty( $filters['manage_stock'] ) ) {
			$manages = $variation->get_manage_stock();
			// WC returns bool or 'parent' for variations; normalize to 'yes'/'no'.
			if ( 'parent' === $manages ) {
				$parent = wc_get_product( $variation->get_parent_id() );
				$manages = $parent ? $parent->get_manage_stock() : false;
			}
			$value = $manages ? 'yes' : 'no';
			if ( ! in_array( $value, (array) $filters['manage_stock'], true ) ) {
				return false;
			}
		}

		// Backorders.
		if ( ! empty( $filters['backorders'] ) ) {
			if ( ! in_array( $variation->get_backorders(), (array) $filters['backorders'], true ) ) {
				return false;
			}
		}

		// Description (_variation_description meta).
		if ( ! empty( $filters['search_description'] ) ) {
			$desc = $variation->get_description();
			if ( stripos( $desc, $filters['search_description'] ) === false ) {
				return false;
			}
		}

		// SKU (_sku meta). A null result means the term is not an effective
		// filter (empty / comma-only) — the SQL builds no clause then, so don't
		// narrow here either. See sku_term_matches() for per-mode parity.
		//
		// 'edit' context, deliberately: WC_Product_Variation::get_sku() falls back
		// to the PARENT's SKU whenever the variation's own value is empty() — and
		// PHP counts the perfectly valid SKU "0" as empty. The SQL matches on the
		// variation's own _sku meta, so the mirror must read the own value or it
		// narrows on a SKU the query never looked at.
		if (
			false === $this->sku_term_matches(
				(string) $variation->get_sku( 'edit' ),
				(string) ( $filters['search_sku'] ?? '' ),
				$filters['search_sku_mode'] ?? ''
			)
		) {
			return false;
		}

		// Short description — variations don't have one (no postmeta equivalent),
		// so skip this check; the parent-level post_excerpt filter already ran.

		return true;
	}
}
