<?php
/**
 * Product formatting helpers.
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\Helpers;

use WCABE_G2\Services\Attribute_Service;

defined( 'ABSPATH' ) || exit;

class Product_Helper {

	/**
	 * Request-level cache of the shipping class term list.
	 *
	 * @var array|null
	 */
	private static $shipping_classes_cache = null;

	/**
	 * Every shipping class on the site, as [ 'slug' => ..., 'name' => ... ].
	 *
	 * Sorted by name, empty classes included — this is a picker list, not a
	 * report. No 'count': WooCommerce registers product_shipping_class for
	 * variations as well as products, so a term whose only users are variations
	 * carries count > 0 while the (deliberately parent-level) shipping class
	 * filter returns nothing for it. Shipping a number that contradicts the
	 * filter is worse than shipping no number.
	 *
	 * @return array<int, array{slug: string, name: string}>
	 */
	public static function get_shipping_class_terms(): array {
		self::register_shipping_class_hooks();

		if ( null !== self::$shipping_classes_cache ) {
			return self::$shipping_classes_cache;
		}

		$terms = get_terms( [
			'taxonomy'   => 'product_shipping_class',
			'hide_empty' => false,
			'orderby'    => 'name',
		] );

		if ( is_wp_error( $terms ) || empty( $terms ) ) {
			self::$shipping_classes_cache = [];
			return [];
		}

		$result = [];
		foreach ( $terms as $term ) {
			$result[] = [
				'slug' => $term->slug,
				'name' => wp_specialchars_decode( $term->name ),
			];
		}

		self::$shipping_classes_cache = $result;
		return $result;
	}

	/**
	 * A product's OWN shipping class slug, or '' when it has none.
	 *
	 * 'edit' context is load-bearing, and get_shipping_class() must never be
	 * substituted here. That getter resolves through get_shipping_class_id() in
	 * default (view) context, and WC_Product_Variation::get_shipping_class_id()
	 * falls back to the PARENT's class in view context. A variation that
	 * inherits would then display the parent's class as though it were its own,
	 * the user would "change" a value that was never set, and the diff engine
	 * would compare against a value the variation does not store. '' here means
	 * exactly "this row stores no class of its own" — rendered as "Same as
	 * parent" on variations and "No shipping class" on parents.
	 *
	 * @param \WC_Product $product
	 * @return string Term slug, or '' when unset (or the term has been deleted).
	 */
	public static function get_shipping_class_slug( \WC_Product $product ): string {
		$term_id = (int) $product->get_shipping_class_id( 'edit' );
		if ( $term_id <= 0 ) {
			return '';
		}

		$term = get_term( $term_id, 'product_shipping_class' );
		if ( ! $term || is_wp_error( $term ) ) {
			return '';
		}

		return (string) $term->slug;
	}

	/**
	 * Clear the request-level shipping class cache.
	 *
	 * Also the callback registered on the term CRUD hooks below, so the cache
	 * self-invalidates whenever a shipping class is created, renamed, or
	 * deleted — a request that lists classes, creates one, then lists again
	 * (or a test suite that creates a term as a fixture) sees it immediately,
	 * with no manual clear to remember. Still exposed publicly for tests that
	 * insert terms directly via wp_insert_term() outside any of those hooks'
	 * normal request lifecycle (e.g. across PHPUnit test classes sharing one
	 * process, where fixtures roll back but this static would otherwise not).
	 */
	public static function clear_shipping_class_cache(): void {
		self::$shipping_classes_cache = null;
	}

	/**
	 * Wire up cache invalidation on shipping-class term CRUD.
	 *
	 * Called unconditionally on every get_shipping_class_terms() rather than
	 * behind an "already registered" flag: WP_UnitTestCase snapshots $wp_filter
	 * before the first test and restores that snapshot after EVERY test's
	 * tearDown, silently stripping any add_action() call made mid-test. A
	 * once-only static flag would go stale the moment that happens — it would
	 * report "registered" while the underlying hook was actually gone. Calling
	 * add_action() every time is cheap and safe: WP_Hook computes the same
	 * identity string for this array callback on every call, so re-adding it
	 * overwrites the same slot rather than creating a duplicate.
	 */
	private static function register_shipping_class_hooks(): void {
		add_action( 'create_product_shipping_class', [ self::class, 'clear_shipping_class_cache' ] );
		add_action( 'edited_product_shipping_class', [ self::class, 'clear_shipping_class_cache' ] );
		add_action( 'delete_product_shipping_class', [ self::class, 'clear_shipping_class_cache' ] );
	}

	/**
	 * The site's additional tax classes, as [ 'slug' => ..., 'name' => ... ], in
	 * WooCommerce's own order (#392). Standard is not a class: it is the empty
	 * slug '', and every caller adds it itself.
	 *
	 * Left out, because WC_Product::set_tax_class() would silently save them as
	 * Standard: the slug 'standard' (mapped to ''), and a slug sanitize_title()
	 * changes — the setter sanitizes before comparing with the stored slugs, so
	 * a class created in code with a slug like 'My_Class' can never be stored
	 * (WooCommerce's own screens always create sanitized slugs). No request
	 * cache: WC_Tax keeps the list in the object cache and clears it when a
	 * class is created or deleted.
	 *
	 * @return array<int, array{slug: string, name: string}>
	 */
	public static function get_tax_classes(): array {
		$result = [];
		foreach ( \WC_Tax::get_tax_rate_classes() as $class ) {
			$slug = is_object( $class ) && isset( $class->slug ) ? (string) $class->slug : '';
			if ( '' === $slug || 'standard' === $slug || sanitize_title( $slug ) !== $slug ) {
				continue;
			}
			$result[] = [
				'slug' => $slug,
				'name' => (string) $class->name,
			];
		}
		return $result;
	}

	/**
	 * The slugs of get_tax_classes().
	 *
	 * @return string[]
	 */
	public static function get_tax_class_slugs(): array {
		return array_column( self::get_tax_classes(), 'slug' );
	}

	/**
	 * The stock statuses WooCommerce accepts, as [ 'value' => ..., 'label' => ... ],
	 * in WooCommerce's own order (#426): wc_get_product_stock_status_options(),
	 * which a site extends, relabels or trims through the
	 * `woocommerce_product_stock_status_options` filter. WC_Product::set_stock_status()
	 * accepts exactly these keys and stores 'instock' for anything else, so this is
	 * the one list the save, the filter options, the bulk registry and the client
	 * read.
	 *
	 * Keys are cast to strings and empty ones skipped; a non-string or empty label
	 * falls back to the key. The save compares a sanitize_text_field()ed value with
	 * these keys, so a key that function would change (tags, line breaks, edge
	 * spaces) can never be saved: accepted, since stock status keys are slugs in
	 * practice.
	 *
	 * Read per call, never cached: the filter can change within a request (tests,
	 * a long WP-Cron run). A plugin that adds its filter only under is_admin() has
	 * its status listed on the admin page but refused by the REST save and the
	 * WP-Cron apply, where is_admin() is false: visible, never a silent 'instock'.
	 *
	 * @return array<int, array{value: string, label: string}>
	 */
	public static function get_stock_status_options(): array {
		$options = function_exists( 'wc_get_product_stock_status_options' ) ? wc_get_product_stock_status_options() : [];
		$result  = [];
		foreach ( (array) $options as $key => $label ) {
			$value = (string) $key;
			if ( '' === $value ) {
				continue;
			}
			$result[] = [
				'value' => $value,
				'label' => is_string( $label ) && '' !== $label ? $label : $value,
			];
		}
		return $result;
	}

	/**
	 * The values of get_stock_status_options().
	 *
	 * @return string[]
	 */
	public static function get_stock_status_keys(): array {
		return array_column( self::get_stock_status_options(), 'value' );
	}

	/**
	 * Whether WooCommerce's Cost of Goods Sold feature is enabled.
	 *
	 * Intentionally NOT memoized: the underlying option already lives in WP's
	 * alloptions cache, so repeated calls are cheap, and a static cache would
	 * go stale when the option is toggled within a single request (e.g. tests).
	 * Callers must gate WC's get_cogs_value()/set_cogs_value() on this — those
	 * methods emit wc_doing_it_wrong() when the feature is disabled.
	 *
	 * @return bool
	 */
	public static function is_cogs_enabled(): bool {
		return class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' )
			&& \Automattic\WooCommerce\Utilities\FeaturesUtil::feature_is_enabled( 'cost_of_goods_sold' );
	}

	/**
	 * Whether the site's `woocommerce_stock_amount` filter truncates stock
	 * quantities to whole numbers (WC core registers `intval` by default; stores
	 * selling by weight/length swap it for `floatval`, which returns false here).
	 *
	 * `wc_is_stock_amount_integer()` (WC 10.1+) is `wc_stock_amount( 1 ) === 1`.
	 * Our floor is WC 10.0, so below that the same probe is run inline: a
	 * floatval pipeline yields float `1.0`, and `1.0 === 1` is false in PHP.
	 *
	 * Intentionally NOT memoized: the filter can be swapped within a request
	 * (tests do so inside try/finally), so a static cache would go stale.
	 *
	 * @return bool
	 */
	public static function is_stock_amount_integer(): bool {
		if ( function_exists( 'wc_is_stock_amount_integer' ) ) {
			return wc_is_stock_amount_integer();
		}
		return function_exists( 'wc_stock_amount' ) && wc_stock_amount( 1 ) === 1;
	}

	/**
	 * Upload date of an image attachment, or '' when there is no usable image.
	 *
	 * The single source of truth for the "Image uploaded" value: the grid/CSV
	 * cell, the per-variation filter predicate, and the SQL filter must all agree
	 * on which _thumbnail_id values count. A stale ID (deleted attachment) or one
	 * pointing at a non-attachment post yields '' here, mirroring the query's
	 * post_type = 'attachment' join gate.
	 *
	 * @param int $image_id Attachment ID from _thumbnail_id.
	 * @return string 'Y-m-d H:i:s' in site time, or '' when unusable.
	 */
	public static function get_image_upload_date( int $image_id ): string {
		if ( $image_id <= 0 || 'attachment' !== get_post_type( $image_id ) ) {
			return '';
		}

		// 'raw' context — the SQL filter compares the raw post_date column, and
		// display context would run the post_date filter, breaking that parity.
		return (string) get_post_field( 'post_date', $image_id, 'raw' );
	}

	/**
	 * Format a WC_Product into a flat array for the grid.
	 *
	 * @param \WC_Product $product
	 * @param array|null  $ref_map Pre-resolved upsell/cross-sell descriptors from
	 *                             build_product_ref_map(). Every multi-item caller MUST
	 *                             pass one — omitting it resolves this product's refs on
	 *                             its own, which inside a loop is an N+1. Null is for the
	 *                             genuine singleton (Operations_Service::create_product).
	 * @return array
	 */
	public static function format_product( \WC_Product $product, ?array $ref_map = null ): array {
		$image_id = $product->get_image_id();
		$thumbnail_url = $image_id
			? wp_get_attachment_image_url( $image_id, 'thumbnail' )
			: '';

		// instanceof, not is_type('variable'): third-party variable subclasses
		// (variable-subscription, …) carry countable variations too (#137). The
		// count doubles as the frontend's expand/interleave signal.
		$variation_count = 0;
		if ( $product instanceof \WC_Product_Variable ) {
			$variation_count = count( $product->get_children() );
		}

		$product_id = $product->get_id();

		// Categories.
		$categories = self::resolve_term_names( $product->get_category_ids(), 'product_cat' );

		// Tags.
		$tags = self::resolve_term_names( $product->get_tag_ids(), 'product_tag' );

		// Sale dates — not on variable parents (incl. variable subclasses).
		$date_on_sale_from = '';
		$date_on_sale_to   = '';
		if ( ! $product instanceof \WC_Product_Variable ) {
			$from = $product->get_date_on_sale_from();
			$to   = $product->get_date_on_sale_to();
			$date_on_sale_from = $from ? $from->date( 'Y-m-d' ) : '';
			$date_on_sale_to   = $to ? $to->date( 'Y-m-d' ) : '';
		}

		// Publish date (post_date) and last-modified (post_modified). Present on
		// every product post regardless of type. Full date-time (Y-m-d H:i:s) in
		// site timezone, matching WooCommerce's native date_created/date_modified
		// (a WC_DateTime backed by the post_date DATETIME column).
		$created  = $product->get_date_created();
		$modified = $product->get_date_modified();

		// Canonical form (#319). WooCommerce reads _product_image_gallery through
		// array_filter( explode() ) and wp_parse_id_list(), both key-preserving, so a
		// stored "5,,7" or "5,5,7" reads back as [0 => 5, 2 => 7] and json-encodes as
		// an object the gallery editor cannot read. The thumbnails are built from the
		// same list so the two stay aligned.
		$gallery_ids  = self::canonical_ref_ids( $product->get_gallery_image_ids(), 0 );
		$gallery_urls = [];
		foreach ( $gallery_ids as $gid ) {
			$url            = wp_get_attachment_image_url( $gid, 'thumbnail' );
			$gallery_urls[] = $url ?: '';
		}

		// Linked products. 'edit' context — the view getters run through
		// woocommerce_product_get_upsell_ids, and the grid writes this value straight
		// back, so a third-party projection would overwrite the stored list.
		$upsell_ids     = array_map( 'intval', $product->get_upsell_ids( 'edit' ) );
		$cross_sell_ids = array_map( 'intval', $product->get_cross_sell_ids( 'edit' ) );

		if ( null === $ref_map ) {
			$ref_map = self::resolve_product_ref_ids( array_merge( $upsell_ids, $cross_sell_ids ) );
		}

		$data = [
			'id'                     => $product_id,
			'name'                   => wp_specialchars_decode( $product->get_name() ),
			// urldecode(): sanitize_title() stores non-ASCII slugs percent-encoded
			// (utf8_uri_encode), and WP admin's own slug box decodes them for display
			// via the `editable_slug` → urldecode filter. Emit the readable form so the
			// grid and CSV match what the user sees elsewhere; the write path
			// re-encodes through sanitize_title(), so the round trip is stable.
			'slug'                   => urldecode( $product->get_slug() ),
			'sku'                    => $product->get_sku(),
			// GTIN / UPC / EAN / ISBN (#250). 'edit' context: the stored value, the
			// same read as the sort (lookup table), history capture and the save.
			'global_unique_id'       => $product->get_global_unique_id( 'edit' ),
			'type'                   => $product->get_type(),
			'status'                 => $product->get_status(),
			// 'edit' context: the stored base-currency price (#301). Currency switchers
			// and pricing plugins filter the view getters (woocommerce_product_get_*),
			// and the grid, the bulk engines and the export work from this value and
			// write it back.
			'regular_price'          => $product->get_regular_price( 'edit' ),
			'sale_price'             => $product->get_sale_price( 'edit' ),
			'stock_quantity'         => $product->get_stock_quantity(),
			'stock_status'           => $product->get_stock_status(),
			'catalog_visibility'     => $product->get_catalog_visibility(),
			'manage_stock'           => (bool) $product->get_manage_stock(),
			'image_id'               => (int) $image_id,
			'thumbnail_url'          => $thumbnail_url ?: '',
			'permalink'              => get_permalink( $product_id ),
			'gallery_image_ids'      => $gallery_ids,
			'gallery_thumbnail_urls' => $gallery_urls,
			'variation_count'        => $variation_count,
			'categories'             => $categories,
			'tags'                   => $tags,
			// Linked products (WooCommerce upsells / cross-sells). Ordered — WC renders
			// them in stored order — so never rebuild these from a set. Parent-only:
			// deliberately omitted from format_variation().
			'upsell_ids'             => self::project_product_refs( $upsell_ids, $ref_map ),
			'cross_sell_ids'         => self::project_product_refs( $cross_sell_ids, $ref_map ),
			'description'            => $product->get_description(),
			'short_description'      => $product->get_short_description(),
			// Purchase note (#336). 'edit' context: the stored value, as History
			// captures it — a woocommerce_product_get_purchase_note filter must not
			// make the editable cell disagree with storage. Parent-only:
			// deliberately omitted from format_variation(), because WooCommerce
			// never reads a variation's own _purchase_note.
			'purchase_note'          => $product->get_purchase_note( 'edit' ),
			'weight'                 => $product->get_weight(),
			'length'                 => $product->get_length(),
			'width'                  => $product->get_width(),
			'height'                 => $product->get_height(),
			'date_on_sale_from'      => $date_on_sale_from,
			'date_on_sale_to'        => $date_on_sale_to,
			'featured'               => $product->get_featured(),
			'virtual'                => $product->get_virtual(),
			'downloadable'           => $product->get_downloadable(),
			'backorders'             => $product->get_backorders(),
			// Cost of Goods (WooCommerce native COGS). Getter only when the
			// feature is on — it emits wc_doing_it_wrong() otherwise. Key is
			// always present (null when off) so the TS type stays non-optional.
			'cogs_value'             => self::is_cogs_enabled() ? $product->get_cogs_value() : null,
			// Publish date (post_date) and last-modified (post_modified), full date-time
			// (Y-m-d H:i:s, site timezone). Editable "Published on" + read-only
			// "Modified on". Parent products only — deliberately omitted from
			// format_variation() (blank on variation rows).
			'date_created'           => $created ? $created->date( 'Y-m-d H:i:s' ) : '',
			'date_modified'          => $modified ? $modified->date( 'Y-m-d H:i:s' ) : '',
			// Featured image upload date (the attachment's post_date). Read-only
			// display + export + the "Image uploaded" filter. '' when the product
			// has no image, or _thumbnail_id is stale / not an attachment.
			// 'edit' context deliberately, unlike $image_id above: the SQL filter
			// reads raw _thumbnail_id, so a plugin hooking
			// woocommerce_product_get_image_id (placeholder images, multilingual
			// media mapping) must not make this date diverge from what the filter
			// matches. thumbnail_url stays view-context — it renders whatever WC
			// would display.
			'image_date'             => self::get_image_upload_date( (int) $product->get_image_id( 'edit' ) ),
			// Menu order (native wp_posts.menu_order). Signed integer, default 0.
			'menu_order'             => (int) $product->get_menu_order(),
			// Button text (External/Affiliate products' add-to-cart button label).
			// The getter only exists on WC_Product_External; every other type
			// emits '' so the key is always present (VariesRenderer shows a dash).
			'button_text'            => $product instanceof \WC_Product_External ? $product->get_button_text() : '',
			// Product URL (External/Affiliate products' destination link). Like
			// button_text, the getter only exists on WC_Product_External; every
			// other type emits '' so the key is always present.
			// 'edit' context deliberately: view context runs third-party
			// woocommerce_product_get_product_url filters, and the SQL filter
			// matches the raw stored _product_url meta — a filtered display value
			// would make the editable grid value diverge from what the filter
			// finds. (WC's getter wraps esc_url_raw() in both contexts.)
			'product_url'            => $product instanceof \WC_Product_External ? $product->get_product_url( 'edit' ) : '',
			// Shipping class slug ('' = none). Slug rather than term ID because
			// WooCommerce's own shipping_class query var matches on slug, so the
			// grid, the filter, the save payload and the CSV all speak one format.
			'shipping_class'         => self::get_shipping_class_slug( $product ),
			// Tax status and tax class (#392), 'edit' context: the stored values,
			// unfiltered. Keys are product_tax_*, not WooCommerce's tax_* prop names,
			// because Pro reads every tax_* key as a custom taxonomy column.
			// Tax class '' is Standard (WooCommerce reads a deleted class as '' too).
			'product_tax_status'     => $product->get_tax_status( 'edit' ),
			'product_tax_class'      => $product->get_tax_class( 'edit' ),
		];

		return apply_filters( 'wcabe_g2_format_product', $data, $product );
	}

	/**
	 * Resolve term IDs to [ id, name ] arrays via a single get_terms query.
	 *
	 * Public so Pro's history reader can reuse the same resolution (including
	 * the empty-include and hide_empty=false guards) for its term-name display
	 * metadata.
	 *
	 * @param int[]  $term_ids
	 * @param string $taxonomy
	 * @return array Array of [ 'id' => int, 'name' => string ].
	 */
	public static function resolve_term_names( array $term_ids, string $taxonomy ): array {
		if ( empty( $term_ids ) ) {
			return [];
		}

		$terms = get_terms( [
			'taxonomy'   => $taxonomy,
			'include'    => $term_ids,
			'hide_empty' => false,
			'orderby'    => 'include',
		] );

		if ( is_wp_error( $terms ) ) {
			return [];
		}

		return array_map( function ( $term ) {
			return [
				'id'   => $term->term_id,
				'name' => wp_specialchars_decode( $term->name ),
			];
		}, $terms );
	}

	/**
	 * Human-readable display name for a variation ("Parent (Blue)(Large)").
	 *
	 * Always built from attribute meta — the stored WC post title is deliberately
	 * ignored (hard switch, issue #181): WC only embeds attributes in stored
	 * titles for variations with ≤2 attributes, and stale/custom stored titles
	 * can lack attribute values entirely, so trusting it yields inconsistent
	 * rows. Per-value parentheses match the legacy WCABE scannable format.
	 * Taxonomy attribute slugs resolve to term names; custom attributes show
	 * their raw stored value; "Any" (empty) attributes are skipped.
	 *
	 * Deliberately NOT WC's get_formatted_name(): that returns HTML (it embeds a
	 * "#<id>" and a <span class="description"> block), which must never reach a
	 * JSON response. Shared by format_variation() and resolve_product_ref_ids()
	 * so a variation reads the same everywhere it is named.
	 *
	 * @param \WC_Product_Variation $variation
	 * @return string Plain text, not HTML. Not yet specialchars-decoded.
	 */
	public static function variation_display_name( \WC_Product_Variation $variation ): string {
		// Raw post title, NOT get_the_title() (#195): the_title filters run
		// wptexturize, which turns " - " into the numeric entity &#8211; —
		// wp_specialchars_decode() at the callers decodes only NAMED entities,
		// so the literal "&#8211;" would reach the JSON response. Raw also keeps
		// variation names byte-consistent with parent rows, which display the
		// untexturized get_name(). Same source WC's own title generator uses.
		$parent_title = get_post_field( 'post_title', $variation->get_parent_id() );

		$attrs = $variation->get_attributes();
		ksort( $attrs );
		$term_names = [];
		foreach ( $attrs as $key => $slug ) {
			if ( '' === $slug ) {
				continue; // Skip "Any" attributes.
			}
			// Keys are WC's attribute-map keys, not taxonomy names — they differ for
			// non-Latin attribute names (#245). Null = custom attribute: raw value.
			$taxonomy = Attribute_Service::taxonomy_for_key( (string) $key );
			$term     = null !== $taxonomy ? get_term_by( 'slug', $slug, $taxonomy ) : false;
			if ( $term && ! is_wp_error( $term ) ) {
				$term_names[] = $term->name;
			} else {
				$term_names[] = $slug;
			}
		}

		$name = $parent_title;
		if ( ! empty( $term_names ) ) {
			$name .= ' (' . implode( ')(', $term_names ) . ')';
		}

		return $name;
	}

	/**
	 * Normalise a list of product/variation IDs: positive ints only, deduped
	 * (FIRST occurrence wins), caller order preserved, optionally clamped.
	 *
	 * intval + "> 0", NOT absint: absint( -7 ) is 7, which would silently read the
	 * wrong product. The REST layer sanitises through this for the same reason.
	 *
	 * $limit clamps AFTER normalisation, deliberately. Clamping the raw input first
	 * would let duplicates or junk in the leading entries eat the budget —
	 * [5,5,5,7,9] with a limit of 3 must yield [5,7,9], not [5].
	 *
	 * This sanitises REQUEST id lists. The canonical form of a STORED id list
	 * (upsells, cross-sells, gallery) is canonical_ref_ids() — keep them apart.
	 *
	 * @param int[]    $ids
	 * @param int|null $limit Optional cap, applied to the normalised list.
	 * @return int[]
	 */
	public static function normalize_product_ids( array $ids, ?int $limit = null ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( $id ) => $id > 0 ) ) );

		if ( null !== $limit ) {
			$ids = array_slice( $ids, 0, max( 0, $limit ) );
		}

		return $ids;
	}

	/**
	 * The canonical form of a stored id list — upsell_ids, cross_sell_ids and
	 * gallery_image_ids: positive ints only, deduped (FIRST occurrence wins),
	 * self-reference dropped, re-indexed from 0.
	 *
	 * ONE definition for both halves of the Operation History contract (#156):
	 * Product_Service::normalize_product_refs() persists linked products through
	 * it, and Pro_History_Reader captures all three fields through it. Restore
	 * compares the captured before-image against a fresh post-write read under
	 * strict ===, so a capture in any other form than the one the write persists
	 * reports a successful restore as failed and pins the field to a permanent
	 * STATE_CONFLICT. WooCommerce core itself stores non-canonical lists —
	 * set_upsell_ids() is array_filter() with no dedupe, imports leave gappy keys,
	 * a CSV row can self-reference, a stored gallery "5,,7" reads back gappy — so
	 * the form is enforced on BOTH sides, never assumed. See CLAUDE.md, "Reader ↔
	 * normaliser canonical-form contract".
	 *
	 * Rules:
	 *   - Order is data (WooCommerce renders upsells in stored order): never sort,
	 *     never rebuild from a set.
	 *   - No existence check: dead refs are kept, as WooCommerce keeps them.
	 *   - IDEMPOTENT: canonical input comes back unchanged, so every list G2 wrote
	 *     is untouched.
	 *   - $self_id is the owner's id for upsells / cross-sells. Gallery passes 0:
	 *     attachment ids live in another id space, and no positive id equals 0.
	 *
	 * Changing this form is a stored-data change: History before-images captured
	 * under the old form would stop verifying on restore.
	 *
	 * Deliberately NOT built on normalize_product_ids(), the request-id sanitiser:
	 * a change to request sanitising must never move what History captures.
	 *
	 * @param array $ids     Raw id list (may be duplicated, gappy-keyed or digit strings).
	 * @param int   $self_id Owner id dropped from its own list; 0 to drop nothing.
	 * @return int[] Positive ints, deduped, self dropped, re-indexed from 0.
	 */
	public static function canonical_ref_ids( array $ids, int $self_id ): array {
		$seen = [];
		foreach ( $ids as $id ) {
			$id = (int) $id;
			if ( $id <= 0 || $id === $self_id ) {
				continue;
			}
			// First-occurrence dedupe; the value key preserves insertion order.
			$seen[ $id ] = true;
		}

		return array_map( 'intval', array_keys( $seen ) );
	}

	/**
	 * Drop WordPress's in-process object cache, if the active backend supports it.
	 *
	 * Long export loops prime post/meta/term caches on every page and nothing ever
	 * evicts them, so the runtime cache becomes the dominant memory consumer once
	 * row accumulation is gone. Each page re-primes what it needs, so dropping the
	 * in-process layer between chunks is safe — it costs a few re-priming queries
	 * per chunk and bounds memory in exchange.
	 *
	 * Three-tier guard. wp_cache_flush_runtime() exists as a compat shim from WP 6.0,
	 * but it emits _doing_it_wrong() and returns false when the active object-cache
	 * drop-in doesn't support it — and wp_cache_supports() itself only exists from
	 * WP 6.1. So: ask wp_cache_supports() when it is available; on 6.0 call the
	 * function only for the core default cache, which does support it; otherwise
	 * skip. This is an optimisation, never worth a _doing_it_wrong() notice.
	 */
	public static function flush_runtime_cache(): void {
		if ( function_exists( 'wp_cache_supports' ) ) {
			if ( wp_cache_supports( 'flush_runtime' ) ) {
				wp_cache_flush_runtime();
			}
			return;
		}

		if ( function_exists( 'wp_cache_flush_runtime' ) && ! wp_using_ext_object_cache() ) {
			wp_cache_flush_runtime();
		}
	}

	/**
	 * Normalise a list of product/variation IDs and prime every cache a read of them needs.
	 *
	 * Two primes, not one. The first covers the ids themselves (posts + meta for _sku + terms
	 * for product_type). The second covers the PARENTS of any variation in the list: a
	 * variation is named from its parent's title, so without this each variation's
	 * get_the_title( parent ) is an individual query.
	 *
	 * Normalisation (positive-int filter, dedupe, clamp-after-dedupe) is delegated to
	 * normalize_product_ids() — see that method for why absint is wrong here and why
	 * $limit is applied last.
	 *
	 * @param int[]    $ids
	 * @param int|null $limit Optional cap, applied to the normalised list.
	 * @return int[] The normalised, deduped, positive ids, in first-occurrence order.
	 */
	public static function prime_product_caches( array $ids, ?int $limit = null ): array {
		$ids = self::normalize_product_ids( $ids, $limit );

		if ( empty( $ids ) ) {
			return [];
		}

		_prime_post_caches( $ids, true, true );

		$parent_ids = [];
		foreach ( $ids as $id ) {
			$post = get_post( $id );
			if ( $post && 'product_variation' === $post->post_type && $post->post_parent ) {
				$parent_ids[] = (int) $post->post_parent;
			}
		}

		$parent_ids = array_values( array_diff( array_unique( $parent_ids ), $ids ) );
		if ( ! empty( $parent_ids ) ) {
			_prime_post_caches( $parent_ids, true, true );
		}

		return $ids;
	}

	/**
	 * Resolve a flat list of product IDs into upsell/cross-sell ref descriptors.
	 *
	 * Deliberately does NOT construct a WC_Product per ID. wc_get_product() runs the
	 * full data-store read — and for variable parents that means get_children(), a DB
	 * query each. Measured on a 100-row page: wc_get_product()-per-ref costs ~227
	 * queries; reading the primed post cache instead costs 0 for product refs. Only
	 * variation refs fall back to wc_get_product(), because naming them needs their
	 * attribute terms; that cost saturates (WP's term cache amortizes a store's small
	 * attribute vocabulary), so it is bounded by vocabulary, not by ref count.
	 *
	 * post_type is checked explicitly: the write path stores any positive ID without an
	 * existence check (dead refs are preserved by design — see Product_Service::
	 * normalize_product_refs), so a list can legitimately hold a page or post ID from a
	 * bad import or a paste. Without this gate get_post() would return a valid WP_Post
	 * and we would render that page as a simple product.
	 *
	 * @param int[] $ids
	 * @return array<int, array> Map of id => [ id, name, sku, type, status, missing ].
	 */
	public static function resolve_product_ref_ids( array $ids ): array {
		$ids = self::prime_product_caches( $ids );

		if ( empty( $ids ) ) {
			return [];
		}

		$map = [];

		foreach ( $ids as $id ) {
			$post = get_post( $id );

			if ( ! $post || ! in_array( $post->post_type, [ 'product', 'product_variation' ], true ) ) {
				$map[ $id ] = self::missing_product_ref( $id );
				continue;
			}

			if ( 'product_variation' === $post->post_type ) {
				$variation = wc_get_product( $id );
				if ( ! $variation instanceof \WC_Product_Variation ) {
					$map[ $id ] = self::missing_product_ref( $id );
					continue;
				}
				$map[ $id ] = [
					'id'      => $id,
					'name'    => wp_specialchars_decode( self::variation_display_name( $variation ) ),
					// 'edit' context: a SKU-less variation must resolve to its OWN (empty) SKU,
					// never the parent's. WC_Product_Variation::get_sku() inherits the parent SKU
					// in view context, so the default read would export the parent's SKU for the
					// variation — and WC import maps that SKU back to the PARENT, silently
					// retargeting the link from variation to parent. The inherited SKU also feeds
					// the picker chips, so a chip search for the shown SKU would find the parent.
					// Matches the plain-product arm below, which reads raw _sku meta for the same
					// persistence-safety.
					'sku'     => (string) $variation->get_sku( 'edit' ),
					'type'    => 'variation',
					'status'  => $post->post_status,
					'missing' => false,
				];
				continue;
			}

			// Plain product — read straight off the primed caches. No WC_Product.
			$terms = get_the_terms( $id, 'product_type' );
			$type  = ( $terms && ! is_wp_error( $terms ) ) ? $terms[0]->slug : 'simple';

			$map[ $id ] = [
				'id'      => $id,
				'name'    => wp_specialchars_decode( $post->post_title ),
				'sku'     => (string) get_post_meta( $id, '_sku', true ),
				'type'    => $type,
				'status'  => $post->post_status,
				'missing' => false,
			];
		}

		return $map;
	}

	/**
	 * Gather the distinct upsell/cross-sell union OWNED BY these products, and resolve it.
	 *
	 * Note the direction: this takes OWNERS and returns descriptors for the products they
	 * point AT. Do not use it to resolve an arbitrary list of IDs (e.g. search results) —
	 * that is resolve_product_ref_ids(), and passing search hits here would hand back each
	 * hit's upsells instead of the hit itself.
	 *
	 * Reads 'edit' context: the default view getters run through
	 * woocommerce_product_get_upsell_ids, which third-party code can filter. The grid
	 * round-trips this value straight back into a write (open picker → add one → Apply),
	 * so a filtered projection would silently overwrite the stored list.
	 *
	 * @param \WC_Product[] $owners
	 * @return array<int, array> Map of id => ref descriptor.
	 */
	public static function build_product_ref_map( array $owners ): array {
		$ref_ids = [];

		foreach ( $owners as $owner ) {
			if ( ! $owner instanceof \WC_Product || $owner->is_type( 'variation' ) ) {
				continue; // Variations do not own these fields.
			}
			foreach ( $owner->get_upsell_ids( 'edit' ) as $ref_id ) {
				$ref_ids[] = (int) $ref_id;
			}
			foreach ( $owner->get_cross_sell_ids( 'edit' ) as $ref_id ) {
				$ref_ids[] = (int) $ref_id;
			}
		}

		if ( empty( $ref_ids ) ) {
			return []; // Stores that don't use these fields pay nothing.
		}

		return self::resolve_product_ref_ids( $ref_ids );
	}

	/**
	 * Descriptor for a ref whose target no longer exists (or was never a product).
	 *
	 * @param int $id
	 * @return array
	 */
	private static function missing_product_ref( int $id ): array {
		return [
			'id'      => $id,
			'name'    => null,
			'sku'     => null,
			'type'    => null,
			'status'  => null,
			'missing' => true,
		];
	}

	/**
	 * Project an ordered ID list onto a ref map, preserving order.
	 *
	 * @param int[] $ids
	 * @param array $ref_map
	 * @return array[]
	 */
	private static function project_product_refs( array $ids, array $ref_map ): array {
		return array_values( array_map(
			static fn( int $id ) => $ref_map[ $id ] ?? self::missing_product_ref( $id ),
			$ids
		) );
	}

	/**
	 * Format a WC_Product_Variation into a flat array for the grid.
	 *
	 * @param \WC_Product_Variation $variation
	 * @return array
	 */
	public static function format_variation( \WC_Product_Variation $variation ): array {
		// 'edit' context: bypass filters that inherit parent image for imageless variations.
		$image_id = $variation->get_image_id( 'edit' );
		$thumbnail_url = $image_id
			? wp_get_attachment_image_url( $image_id, 'thumbnail' )
			: '';

		$from = $variation->get_date_on_sale_from();
		$to   = $variation->get_date_on_sale_to();

		$name = self::variation_display_name( $variation );

		$data = [
			'id'                     => $variation->get_id(),
			'parent_id'              => $variation->get_parent_id(),
			'name'                   => wp_specialchars_decode( $name ),
			// urldecode(): see format_product() — readable form of a percent-encoded slug.
			'slug'                   => urldecode( $variation->get_slug() ),
			// 'edit' context: the variation's OWN SKU, empty when it has none. The view
			// getter inherits the parent SKU whenever the own value is empty() — which
			// also swallows the valid SKU "0" — so a cleared SKU looked unsaved and the
			// cell disagreed with the SKU filter, which matches on the own _sku meta
			// (#118, #178). Same derivation as the ref map in build_product_ref_map()
			// above and Product_Service::variation_matches_filters().
			'sku'                    => $variation->get_sku( 'edit' ),
			// A variation's own GTIN — WooCommerce never inherits the parent's (#250).
			'global_unique_id'       => $variation->get_global_unique_id( 'edit' ),
			'type'                   => 'variation',
			'status'                 => $variation->get_status(),
			// 'edit' context: the stored price, not a currency-converted projection
			// (woocommerce_product_variation_get_*). See format_product() (#301).
			'regular_price'          => $variation->get_regular_price( 'edit' ),
			'sale_price'             => $variation->get_sale_price( 'edit' ),
			'stock_quantity'         => $variation->get_stock_quantity(),
			'stock_status'           => $variation->get_stock_status(),
			'catalog_visibility'     => $variation->get_catalog_visibility(),
			'manage_stock'           => (bool) $variation->get_manage_stock( 'edit' ),
			// View context, which is what WC_Product::validate_props() reads: 'parent'
			// when the variation does not manage stock and its parent does. WooCommerce
			// then derives the variation's stock status from the parent's stock, so the
			// grid locks the cell (#327). Parent rows do not carry the key.
			'parent_manages_stock'   => 'parent' === $variation->get_manage_stock(),
			'image_id'               => (int) $image_id,
			'thumbnail_url'          => $thumbnail_url ?: '',
			'gallery_image_ids'      => [],
			'gallery_thumbnail_urls' => [],
			'description'            => $variation->get_description(),
			'weight'                 => $variation->get_weight(),
			'length'                 => $variation->get_length(),
			'width'                  => $variation->get_width(),
			'height'                 => $variation->get_height(),
			'date_on_sale_from'      => $from ? $from->date( 'Y-m-d' ) : '',
			'date_on_sale_to'        => $to ? $to->date( 'Y-m-d' ) : '',
			'virtual'                => $variation->get_virtual(),
			'downloadable'           => $variation->get_downloadable(),
			'backorders'             => $variation->get_backorders(),
			// Cost of Goods — variation's own defined value (null = inherit
			// parent). Getter only when the feature is on (see format_product).
			'cogs_value'             => self::is_cogs_enabled() ? $variation->get_cogs_value() : null,
			// Menu order (native wp_posts.menu_order) — the variation's sort
			// position within its parent. Signed integer, default 0.
			'menu_order'             => (int) $variation->get_menu_order(),
			// Featured image upload date. DELIBERATELY present on variations,
			// unlike date_created/date_modified which are parent-only: a variation
			// owns its own _thumbnail_id, and the "Image uploaded" filter narrows
			// variation rows by it. Do not "align" this with the other date fields.
			'image_date'             => self::get_image_upload_date( (int) $image_id ),
			// Shipping class — the variation's OWN class. '' means "Same as
			// parent", which is why get_shipping_class_slug() reads edit context:
			// WC's view-context getter would inherit the parent's class here and
			// make every inheriting variation look like it stores an override.
			'shipping_class'         => self::get_shipping_class_slug( $variation ),
			// Tax class (#392) — the variation's OWN value: 'parent' ("Same as
			// parent", also what WooCommerce reads when no _tax_class row exists),
			// '' (Standard) or a class slug. 'edit' context is load-bearing: view
			// context resolves 'parent' to the parent's class. No product_tax_status:
			// a variation has none of its own (WooCommerce copies the parent's on read).
			'product_tax_class'      => $variation->get_tax_class( 'edit' ),
		];

		return apply_filters( 'wcabe_g2_format_variation', $data, $variation );
	}
}
