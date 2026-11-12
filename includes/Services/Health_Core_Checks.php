<?php
/**
 * The core (Free) Catalog Health checks.
 *
 * @package WCABE_G2\Services
 */

namespace WCABE_G2\Services;

defined( 'ABSPATH' ) || exit;

/**
 * Checks 1–14 of the Catalog Health design (§6.1), in the entry shape of
 * Health_Check_Registry.
 *
 * Every predicate mirrors what WooCommerce itself reads or enforces, cited per
 * check. Postmeta lookups by post id take their table reference from
 * Product_Service::sql_postmeta_by_post_id() (rule 12). `own` predicates run on
 * the products query's `{$wpdb->posts}` row, `child` predicates on a published
 * variation aliased `c`.
 */
class Health_Core_Checks {

	/**
	 * The core checks, in screen order (critical, warning, notice).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function definitions(): array {
		return [
			[
				'id'          => 'missing-regular-price',
				'label'       => __( 'Missing regular price', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'description' => __( 'Customers cannot buy a product or variation without a price.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'severity'    => 'critical',
				'pack'        => 'core',
				'rows'        => 'both',
				'population'  => 'purchasable',
				'own'         => static fn( \wpdb $wpdb ): string => self::simple_like( $wpdb ) . ' AND NOT ' . self::meta( "{$wpdb->posts}.ID", '_regular_price', 'hc_rp', "hc_rp.meta_value <> ''" ),
				'child'       => static fn( \wpdb $wpdb ): string => 'NOT ' . self::meta( 'c.ID', '_regular_price', 'hc_rp', "hc_rp.meta_value <> ''" ),
				'fix'         => self::fix( __( 'Set a regular price', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), [ self::op( 'regular_price', 'set', '' ) ], [ 0 ] ),
			],
			[
				'id'          => 'negative-stock',
				'label'       => __( 'Negative stock', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'description' => __( 'Stock is below zero on a product that does not allow backorders.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'severity'    => 'critical',
				'pack'        => 'core',
				'rows'        => 'both',
				'population'  => 'all',
				'own'         => static fn( \wpdb $wpdb ): string => self::negative_stock( "{$wpdb->posts}.ID" ),
				'child'       => static fn( \wpdb $wpdb ): string => self::negative_stock( 'c.ID' ),
				'fix'         => self::fix( __( 'Set stock to 0', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), [ self::op( 'stock_quantity', 'set', '0' ) ] ),
			],
			[
				'id'          => 'variable-no-variations',
				'label'       => __( 'Variable product without published variations', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'description' => __( 'Customers see the product but cannot choose anything to buy.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'severity'    => 'critical',
				'pack'        => 'core',
				'rows'        => 'products',
				'population'  => 'variable',
				'own'         => static fn( \wpdb $wpdb ): string => self::is_variable( $wpdb )
					. " AND NOT EXISTS ( SELECT 1 FROM {$wpdb->posts} hc_v WHERE hc_v.post_parent = {$wpdb->posts}.ID"
					. " AND hc_v.post_type = 'product_variation' AND hc_v.post_status = 'publish' )",
				'fix'         => self::fix( __( 'Set to draft', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), [ self::op( 'status', 'set', 'draft' ) ] ),
			],
			[
				'id'          => 'sale-ended-price-not-reverted',
				'label'       => __( 'Sale ended but the price was not reverted', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'description' => __( 'The sale end date has passed, but customers still pay the sale price.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'severity'    => 'critical',
				'pack'        => 'core',
				'rows'        => 'both',
				'population'  => 'purchasable',
				// Purchasable rows only, like its population: not variable, grouped or external.
				'own'         => static fn( \wpdb $wpdb ): string => self::simple_like( $wpdb ) . ' AND ' . self::sale_not_reverted( "{$wpdb->posts}.ID" ),
				'child'       => static fn( \wpdb $wpdb ): string => self::sale_not_reverted( 'c.ID' ),
				// Clearing the sale price and its dates makes WooCommerce recompute `_price` on save.
				'fix'         => self::fix(
					__( 'End the sale', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
					[ self::op( 'sale_price', 'set', '' ), self::op( 'date_on_sale_from', 'clear', '' ), self::op( 'date_on_sale_to', 'clear', '' ) ]
				),
			],
			[
				'id'          => 'sale-not-below-regular',
				'label'       => __( 'Sale price not below the regular price', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'description' => __( 'WooCommerce ignores a sale price that is equal to or higher than the regular price.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'severity'    => 'warning',
				'pack'        => 'core',
				'rows'        => 'both',
				'population'  => 'purchasable',
				'own'         => static fn( \wpdb $wpdb ): string => self::simple_like( $wpdb ) . ' AND ' . self::sale_not_below_regular( "{$wpdb->posts}.ID" ),
				'child'       => static fn( \wpdb $wpdb ): string => self::sale_not_below_regular( 'c.ID' ),
				// An empty numeric Set clears the value.
				'fix'         => self::fix( __( 'Clear the sale price', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), [ self::op( 'sale_price', 'set', '' ) ] ),
			],
			[
				'id'          => 'no-image',
				'label'       => __( 'No product image', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'description' => __( 'The product has no featured image.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'severity'    => 'warning',
				'pack'        => 'core',
				'rows'        => 'products',
				'population'  => 'all',
				'own'         => static fn( \wpdb $wpdb ): string => 'NOT ' . self::has_image( $wpdb, "{$wpdb->posts}.ID" ),
				'fix'         => self::fix( __( 'Set a featured image', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), [ self::op( 'image_id', 'set', '' ) ], [ 0 ] ),
			],
			[
				'id'          => 'default-category-only',
				'label'       => __( 'Only in the default category', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'description' => __( 'The product is only in the category WooCommerce assigns when none is chosen.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'severity'    => 'warning',
				'pack'        => 'core',
				'rows'        => 'products',
				'population'  => 'all',
				'applies'     => static fn(): bool => self::default_category_tt() > 0,
				'own'         => static fn( \wpdb $wpdb ): string => self::default_category_only( $wpdb ),
				// One Replace all: a product with this problem holds only the default category.
				'fix'         => self::fix( __( 'Choose categories', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), [ self::op( 'categories', 'set', [] ) ], [ 0 ] ),
			],
			[
				'id'          => 'missing-sku',
				'label'       => __( 'Missing SKU', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'description' => __( 'The product or variation has no SKU of its own.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'severity'    => 'warning',
				'pack'        => 'core',
				'rows'        => 'both',
				'population'  => 'all',
				'own'         => static fn( \wpdb $wpdb ): string => 'NOT ' . self::meta( "{$wpdb->posts}.ID", '_sku', 'hc_k', "hc_k.meta_value <> ''" ),
				'child'       => static fn( \wpdb $wpdb ): string => 'NOT ' . self::meta( 'c.ID', '_sku', 'hc_k', "hc_k.meta_value <> ''" ),
			],
			[
				'id'          => 'duplicate-sku',
				'label'       => __( 'Duplicate SKU', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'description' => __( 'Another product or variation has the same SKU.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'severity'    => 'warning',
				'pack'        => 'core',
				'rows'        => 'both',
				'population'  => 'all',
				'own'         => static fn( \wpdb $wpdb ): string => self::duplicate_sku( $wpdb, "{$wpdb->posts}.ID" ),
				'child'       => static fn( \wpdb $wpdb ): string => self::duplicate_sku( $wpdb, 'c.ID' ),
			],
			[
				'id'          => 'zero-price',
				'label'       => __( 'Price is zero', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'description' => __( 'Customers can buy the product or variation for free.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'severity'    => 'warning',
				'pack'        => 'core',
				'rows'        => 'both',
				'population'  => 'purchasable',
				'own'         => static fn( \wpdb $wpdb ): string => self::simple_like( $wpdb ) . ' AND ' . self::zero_price( "{$wpdb->posts}.ID" ),
				'child'       => static fn( \wpdb $wpdb ): string => self::zero_price( 'c.ID' ),
			],
			[
				'id'          => 'no-weight',
				'label'       => __( 'No weight', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'description' => __( 'A shipped product or variation has no weight, so shipping rates may be wrong.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'severity'    => 'warning',
				'pack'        => 'core',
				'rows'        => 'both',
				'population'  => 'physical',
				'applies'     => static fn(): bool => function_exists( 'wc_shipping_enabled' ) && wc_shipping_enabled(),
				'own'         => static fn( \wpdb $wpdb ): string => self::simple_like( $wpdb ) . ' AND ' . self::no_weight( "{$wpdb->posts}.ID" ),
				// A variation's weight inherits the parent's while its own is empty (WC_Product_Variation::get_weight()).
				'child'       => static fn( \wpdb $wpdb ): string => self::no_weight( 'c.ID' ) . ' AND ' . self::weight_empty( 'c.post_parent', 'hc_pw' ),
				'fix'         => self::fix( __( 'Set a weight', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), [ self::op( 'weight', 'set', '' ) ], [ 0 ] ),
			],
			[
				'id'          => 'managed-stock-no-quantity',
				'label'       => __( 'Stock managed but quantity empty', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'description' => __( 'Manage stock is on but no quantity is set, so WooCommerce treats it as out of stock or on backorder on the next save.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'severity'    => 'warning',
				'pack'        => 'core',
				'rows'        => 'both',
				'population'  => 'all',
				'own'         => static fn( \wpdb $wpdb ): string => self::managed_no_quantity( "{$wpdb->posts}.ID" ),
				'child'       => static fn( \wpdb $wpdb ): string => self::managed_no_quantity( 'c.ID' ),
				'fix'         => self::fix( __( 'Set a stock quantity', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), [ self::op( 'stock_quantity', 'set', '' ) ], [ 0 ] ),
			],
			[
				'id'          => 'empty-description',
				'label'       => __( 'Empty description', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'description' => __( 'The product has no description.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'severity'    => 'warning',
				'pack'        => 'core',
				'rows'        => 'products',
				'population'  => 'all',
				'own'         => static fn( \wpdb $wpdb ): string => self::blank( "{$wpdb->posts}.post_content" ),
			],
			[
				'id'          => 'empty-short-description',
				'label'       => __( 'Empty short description', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'description' => __( 'The product has no short description.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'severity'    => 'notice',
				'pack'        => 'core',
				'rows'        => 'products',
				'population'  => 'all',
				'own'         => static fn( \wpdb $wpdb ): string => self::blank( "{$wpdb->posts}.post_excerpt" ),
			],
		];
	}

	/**
	 * A check's suggested Bulk Edit rows (#370), in the bulk-job wire shape:
	 * `input_required` lists the rows that need a value only the user knows,
	 * which keep Preview disabled until filled (for these an empty value is a
	 * valid operation that clears).
	 *
	 * @param string                           $label          What the fix does.
	 * @param array<int, array<string, mixed>> $operations     Wire operations.
	 * @param int[]                            $input_required Indices into $operations.
	 * @return array{label: string, operations: array<int, array<string, mixed>>, input_required: int[]}
	 */
	private static function fix( string $label, array $operations, array $input_required = [] ): array {
		return [
			'label'          => $label,
			'operations'     => $operations,
			'input_required' => $input_required,
		];
	}

	/**
	 * One wire operation.
	 *
	 * @param string       $field     Bulk field.
	 * @param string       $operation Operation.
	 * @param string|array $value     Value.
	 * @return array{field: string, operation: string, value: string|array}
	 */
	private static function op( string $field, string $operation, $value ): array {
		return [
			'field'     => $field,
			'operation' => $operation,
			'value'     => $value,
		];
	}

	/**
	 * The products a population names (Health_Check_Registry::POPULATIONS), as a
	 * predicate on a published `{$wpdb->posts}` product row: the denominator of a
	 * check's share in the score (design §7).
	 *
	 * - all: every product.
	 * - purchasable: not grouped or external (a variable product counts: its variations are bought).
	 * - variable: variable products.
	 * - physical: purchasable and not a virtual simple-like product.
	 * - with_image: products with a featured image.
	 *
	 * @param string $population A population name.
	 * @param \wpdb  $wpdb
	 * @return string
	 */
	public static function population_predicate( string $population, \wpdb $wpdb ): string {
		$purchasable = 'NOT ' . Product_Service::sql_has_product_type( $wpdb, [ 'grouped', 'external' ] );
		switch ( $population ) {
			case 'purchasable':
				return $purchasable;
			case 'variable':
				return self::is_variable( $wpdb );
			case 'physical':
				return $purchasable . ' AND NOT ( ' . self::simple_like( $wpdb ) . ' AND '
					. self::meta( "{$wpdb->posts}.ID", '_virtual', 'hc_pv', "hc_pv.meta_value = 'yes'" ) . ' )';
			case 'with_image':
				return self::has_image( $wpdb, "{$wpdb->posts}.ID" );
			default:
				return '1 = 1';
		}
	}

	/**
	 * The `term_taxonomy_id` of the default product category (option
	 * `default_product_cat`), or 0 when it is unset or no longer a product_cat term.
	 */
	public static function default_category_tt(): int {
		$term_id = (int) get_option( 'default_product_cat', 0 );
		if ( $term_id <= 0 ) {
			return 0;
		}
		$term = get_term( $term_id, 'product_cat' );
		return $term instanceof \WP_Term ? (int) $term->term_taxonomy_id : 0;
	}

	/**
	 * EXISTS over the post's `$key` meta row(s), optionally narrowed by `$condition`
	 * on `$alias`. `$owner` is the column holding the post id; key and condition
	 * are this class's constants.
	 */
	private static function meta( string $owner, string $key, string $alias, string $condition = '' ): string {
		return 'EXISTS ( SELECT 1 FROM ' . Product_Service::sql_postmeta_by_post_id( $alias )
			. " WHERE {$alias}.post_id = {$owner} AND {$alias}.meta_key = '{$key}'"
			. ( '' !== $condition ? " AND {$condition}" : '' ) . ' )';
	}

	/** The row is a variable product (any variable subclass, #137). */
	private static function is_variable( \wpdb $wpdb ): string {
		return Product_Service::sql_has_product_type( $wpdb, Product_Service::get_variable_product_types() );
	}

	/**
	 * The row is neither variable, grouped nor external: a product bought by
	 * itself at its own price (simple and third-party types).
	 */
	private static function simple_like( \wpdb $wpdb ): string {
		return 'NOT ' . Product_Service::sql_has_product_type(
			$wpdb,
			array_merge( Product_Service::get_variable_product_types(), [ 'grouped', 'external' ] )
		);
	}

	/**
	 * Manage stock on, backorders not allowed (a missing `_backorders` row reads as
	 * WooCommerce's default "no"), stock below zero. With backorders allowed,
	 * negative stock is how WooCommerce records units owed (design §6.2).
	 */
	private static function negative_stock( string $owner ): string {
		return self::meta( $owner, '_manage_stock', 'hc_ms', "hc_ms.meta_value = 'yes'" )
			. ' AND NOT ' . self::meta( $owner, '_backorders', 'hc_bk', "hc_bk.meta_value IN ( 'yes', 'notify' )" )
			. ' AND ' . self::meta( $owner, '_stock', 'hc_st', "hc_st.meta_value <> '' AND CAST( hc_st.meta_value AS DECIMAL(20,6) ) < 0" );
	}

	/**
	 * WooCommerce's own "sale due to end" predicate (WC_Product_Data_Store_CPT::get_ending_sales()):
	 * an end date in the past and `_price` still different from `_regular_price`.
	 * The daily scheduled-sales run resets `_price`, so a row matching here is one
	 * that run missed, and customers still pay the sale price.
	 */
	private static function sale_not_reverted( string $owner ): string {
		$now = (int) time();
		return 'EXISTS ( SELECT 1 FROM ' . Product_Service::sql_postmeta_by_post_id( 'hc_sd' )
			. ' INNER JOIN ' . Product_Service::sql_postmeta_by_post_id( 'hc_sp' ) . " ON hc_sp.post_id = hc_sd.post_id AND hc_sp.meta_key = '_price'"
			. ' INNER JOIN ' . Product_Service::sql_postmeta_by_post_id( 'hc_sr' ) . " ON hc_sr.post_id = hc_sd.post_id AND hc_sr.meta_key = '_regular_price'"
			. " WHERE hc_sd.post_id = {$owner} AND hc_sd.meta_key = '_sale_price_dates_to'"
			. " AND hc_sd.meta_value > 0 AND hc_sd.meta_value < {$now} AND hc_sp.meta_value <> hc_sr.meta_value )";
	}

	/**
	 * A sale price at or above the regular price, both set: WC_Product::is_on_sale()
	 * requires regular > sale, so the storefront shows the regular price.
	 */
	private static function sale_not_below_regular( string $owner ): string {
		return 'EXISTS ( SELECT 1 FROM ' . Product_Service::sql_postmeta_by_post_id( 'hc_s' )
			. ' INNER JOIN ' . Product_Service::sql_postmeta_by_post_id( 'hc_r' ) . " ON hc_r.post_id = hc_s.post_id AND hc_r.meta_key = '_regular_price' AND hc_r.meta_value <> ''"
			. " WHERE hc_s.post_id = {$owner} AND hc_s.meta_key = '_sale_price' AND hc_s.meta_value <> ''"
			. ' AND CAST( hc_s.meta_value AS DECIMAL(20,6) ) >= CAST( hc_r.meta_value AS DECIMAL(20,6) ) )';
	}

	/**
	 * A featured image that points at an existing attachment (the post_type gate
	 * of the image-date filter, Product_Service::get_products_wc_crud()).
	 */
	private static function has_image( \wpdb $wpdb, string $owner ): string {
		return 'EXISTS ( SELECT 1 FROM ' . Product_Service::sql_postmeta_by_post_id( 'hc_t' )
			. " INNER JOIN {$wpdb->posts} hc_a ON hc_a.ID = CAST( hc_t.meta_value AS UNSIGNED ) AND hc_a.post_type = 'attachment'"
			. " WHERE hc_t.post_id = {$owner} AND hc_t.meta_key = '_thumbnail_id' )";
	}

	/** Exactly one product category, and it is the default one. */
	private static function default_category_only( \wpdb $wpdb ): string {
		$default_tt = self::default_category_tt();
		if ( $default_tt <= 0 ) {
			return '1 = 0';
		}
		return "( SELECT COUNT(*) FROM {$wpdb->term_relationships} hc_cr"
			. " INNER JOIN {$wpdb->term_taxonomy} hc_ct ON hc_ct.term_taxonomy_id = hc_cr.term_taxonomy_id AND hc_ct.taxonomy = 'product_cat'"
			. " WHERE hc_cr.object_id = {$wpdb->posts}.ID ) = 1"
			. " AND EXISTS ( SELECT 1 FROM {$wpdb->term_relationships} hc_cd WHERE hc_cd.object_id = {$wpdb->posts}.ID AND hc_cd.term_taxonomy_id = {$default_tt} )";
	}

	/**
	 * Another non-trashed product or variation holds the same SKU in the lookup
	 * table, compared under the column's collation: the table and the comparison
	 * WooCommerce's own uniqueness check uses (wc_product_has_unique_sku() →
	 * the data store's is_existing_sku()). The `sku` key makes it one index probe
	 * per row.
	 */
	private static function duplicate_sku( \wpdb $wpdb, string $owner ): string {
		$lookup = $wpdb->prefix . 'wc_product_meta_lookup';

		/**
		 * Filter a condition under which another holder of the same SKU is the same
		 * item and not a duplicate — a translation, where a multilingual plugin keeps
		 * one SKU per translation group and relaxes WooCommerce's uniqueness check to
		 * match (WCML's `wc_product_has_unique_sku` callback). Pro's WPML support
		 * supplies it. Applied as `AND NOT ( condition )`; '' adds nothing.
		 *
		 * @param string $condition   SQL condition, or ''.
		 * @param string $product_col The checked product's id column.
		 * @param string $holder_col  The other holder's id column.
		 */
		$same_item = apply_filters( 'wcabe_g2_health_duplicate_sku_same_item', '', 'hc_l1.product_id', 'hc_l2.product_id' );
		$exclusion = is_string( $same_item ) && '' !== trim( $same_item ) ? " AND NOT ( {$same_item} )" : '';

		return "EXISTS ( SELECT 1 FROM {$lookup} hc_l1"
			. " INNER JOIN {$lookup} hc_l2 ON hc_l2.sku = hc_l1.sku AND hc_l2.product_id <> hc_l1.product_id"
			. " INNER JOIN {$wpdb->posts} hc_p2 ON hc_p2.ID = hc_l2.product_id AND hc_p2.post_status <> 'trash'"
			. " AND hc_p2.post_type IN ( 'product', 'product_variation' )"
			. " WHERE hc_l1.product_id = {$owner} AND hc_l1.sku <> ''{$exclusion} )";
	}

	/** A `_price` of zero: '0', '0.00', '.0' … (junk text is not a price of zero). */
	private static function zero_price( string $owner ): string {
		return self::meta( $owner, '_price', 'hc_zp', "hc_zp.meta_value REGEXP '^[[:space:]]*0*([.]0*)?[[:space:]]*$' AND hc_zp.meta_value REGEXP '[0-9]'" );
	}

	/**
	 * The post's own weight is empty the way PHP's empty() reads it (no row, '' or
	 * '0'): the test WC_Product_Variation::get_weight() inherits on.
	 */
	private static function weight_empty( string $owner, string $alias ): string {
		return 'NOT ' . self::meta( $owner, '_weight', $alias, "{$alias}.meta_value NOT IN ( '', '0' )" );
	}

	/** Not virtual, and no weight of its own. */
	private static function no_weight( string $owner ): string {
		return 'NOT ' . self::meta( $owner, '_virtual', 'hc_vi', "hc_vi.meta_value = 'yes'" )
			. ' AND ' . self::weight_empty( $owner, 'hc_w' );
	}

	/** Manage stock on and no stock quantity stored. */
	private static function managed_no_quantity( string $owner ): string {
		return self::meta( $owner, '_manage_stock', 'hc_mm', "hc_mm.meta_value = 'yes'" )
			. ' AND NOT ' . self::meta( $owner, '_stock', 'hc_mq', "hc_mq.meta_value <> ''" );
	}

	/**
	 * A text column that holds nothing but whitespace (spaces, tabs, line breaks).
	 * A POSIX class rather than REPLACE( CHAR(…) ), which would mix character sets.
	 */
	private static function blank( string $column ): string {
		return "{$column} REGEXP '^[[:space:]]*$'";
	}
}
