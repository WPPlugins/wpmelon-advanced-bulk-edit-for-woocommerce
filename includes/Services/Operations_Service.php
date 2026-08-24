<?php
/**
 * Product operations service — create, duplicate, trash, delete.
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\Services;

use WCABE_G2\Helpers\Product_Helper;

defined( 'ABSPATH' ) || exit;

class Operations_Service {

	private const ALLOWED_TYPES = [
		'simple'   => \WC_Product_Simple::class,
		'variable' => \WC_Product_Variable::class,
		'grouped'  => \WC_Product_Grouped::class,
		'external' => \WC_Product_External::class,
	];

	/**
	 * Per-product duplication ceiling — performance cap, not a tier gate.
	 *
	 * Bounds a single duplicate operation so a user can't accidentally
	 * request thousands of copies. Same architectural role as the
	 * universal per-page cap of 100 in Products_Controller and the
	 * operations limit of 500 in Operations_Controller — operational
	 * protection, not Free/Pro differentiation. The Pro plugin does not
	 * modify this value.
	 */
	public const MAX_COPIES_PER_PRODUCT = 50;

	/**
	 * Create a new blank product (draft).
	 *
	 * @param string $type Product type (simple, variable, grouped, external).
	 * @return array { success: true, products: [ formatted ] }
	 */
	public function create_product( string $type = 'simple' ): array {
		if ( ! isset( self::ALLOWED_TYPES[ $type ] ) ) {
			return [
				'success' => false,
				'message' => __( 'Invalid product type.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
			];
		}

		$class   = self::ALLOWED_TYPES[ $type ];
		$product = new $class();
		$product->set_name( 'New Product' );
		$product->set_status( 'draft' );
		try {
			$product->save();
		} catch ( \Exception $e ) {
			return [
				'success' => false,
				'message' => __( 'Failed to create product.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
			];
		}

		return [
			'success'  => true,
			'products' => [ Product_Helper::format_product( $product ) ],
		];
	}

	/**
	 * Duplicate one or more products.
	 *
	 * `created_ids` is the authoritative record of what was written: every TOP-LEVEL duplicate
	 * that saved, in creation order (never the variations duplicate_variations() creates).
	 * `products` is the subset that could also be formatted for display, and may be SHORTER —
	 * see the phase-2 comment. Count creations off created_ids; render rows off products.
	 *
	 * @param int[] $product_ids Source product IDs.
	 * @param int   $count       Number of copies to create per source product.
	 * @return array { success: true, created_ids: int[], products: [ ... ], failed: [ ... ], warnings?: string[] }
	 */
	public function duplicate_products( array $product_ids, int $count = 1 ): array {
		// Defense in depth — the REST controller also validates, but the service
		// must be safe to call directly from tests or future internal callers.
		$count = max( 1, min( (int) $count, self::MAX_COPIES_PER_PRODUCT ) );

		$products           = [];
		$fresh_products     = [];
		$failed             = [];
		$total_var_failures = 0;

		if ( empty( $product_ids ) ) {
			return [
				'success'     => true,
				'created_ids' => [],
				'products'    => [],
				'failed'      => [],
			];
		}

		foreach ( $product_ids as $id ) {
			$source = wc_get_product( $id );

			if ( ! $source ) {
				$failed[] = [
					'id'      => $id,
					'message' => __( 'Product not found.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				];
				continue;
			}

			if ( $source->is_type( 'variation' ) ) {
				$failed[] = [
					'id'      => $id,
					'message' => __( 'Variations cannot be duplicated directly.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				];
				continue;
			}

			for ( $i = 1; $i <= $count; $i++ ) {
				$suffix    = ( 1 === $i ) ? ' (Copy)' : sprintf( ' (Copy %d)', $i );
				$duplicate = clone $source;
				$duplicate->set_id( 0 );
				$duplicate->set_name( $source->get_name() . $suffix );
				$duplicate->set_sku( '' );
				$duplicate->set_status( 'draft' );
				$duplicate->set_date_created( null );
				$duplicate->set_slug( '' );
				$duplicate->set_total_sales( 0 );

				// Preserve media, taxonomy, attributes, and related products.
				$duplicate->set_image_id( $source->get_image_id() );
				$duplicate->set_gallery_image_ids( $source->get_gallery_image_ids() );
				$duplicate->set_category_ids( $source->get_category_ids() );
				$duplicate->set_tag_ids( $source->get_tag_ids() );
				$duplicate->set_attributes( $source->get_attributes() );
				// 'edit' context: the view getters run through
				// woocommerce_product_get_upsell_ids / _cross_sell_ids, which third-party
				// code can filter. Copying a filtered projection would bake that plugin's
				// display-time view permanently into the duplicate's stored data.
				$duplicate->set_upsell_ids( $source->get_upsell_ids( 'edit' ) );
				$duplicate->set_cross_sell_ids( $source->get_cross_sell_ids( 'edit' ) );

				if ( $source->is_type( 'variable' ) ) {
					$duplicate->set_default_attributes( $source->get_default_attributes() );
				}

				try {
					$duplicate->save();

					// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- intentionally firing WooCommerce's native `woocommerce_product_duplicate` action so third-party plugins listening for WC product duplications (SEO meta copiers, etc.) hook in. Not a hook we own.
					do_action( 'woocommerce_product_duplicate', $duplicate, $source );

					// Duplicate variations for variable products.
					if ( $source->is_type( 'variable' ) ) {
						$total_var_failures += $this->duplicate_variations( $source, $duplicate );
					}

					// Re-read from DB to get full data (variation_count, etc.). Formatting is
					// deferred until every duplicate exists, so linked-product descriptors
					// are resolved in one batch rather than per copy — a clone carries the
					// source's upsells/cross-sells, so every duplicate has refs to resolve.
					$fresh = wc_get_product( $duplicate->get_id() );
					if ( $fresh ) {
						$fresh_products[] = $fresh;
					}
				} catch ( \Exception $e ) {
					$failed[] = [
						'id'      => $id,
						'message' => sprintf(
							/* translators: 1: copy index, 2: total copies */
							__( 'Failed to duplicate product (copy %1$d of %2$d).', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
							$i,
							$count
						),
					];
					continue;
				}
			}
		}

		// Every duplicate above is already IN THE DATABASE. Formatting is presentation, so
		// nothing below may throw out of this method: an uncaught exception becomes a 500 (no
		// REST caller wraps us), the client reports "Failed to duplicate products", and the user
		// retries — creating a SECOND set of copies. \Throwable, not \Exception: third-party
		// callbacks on wcabe_g2_format_product raise Error/TypeError as readily as Exception.
		//
		// created_ids is the truthful record of what was WRITTEN. $products is only what could
		// also be RENDERED, and may be shorter. Never conflate them: the client counts creations
		// off created_ids and prepends rows off products.
		//
		// TOP-LEVEL ONLY. $fresh_products holds parent duplicates; the variations that
		// duplicate_variations() saves are deliberately never collected here. Including them
		// would inflate the "Duplicated N products" count and auto-select variation rows.
		$created_ids     = array_map( static fn( $p ) => $p->get_id(), $fresh_products );
		$format_failures = 0;

		if ( ! empty( $fresh_products ) ) {
			$ref_map = null;

			try {
				// The hook lets Free's attribute handler and Pro's taxonomy handler warm their
				// caches before the loop, matching the contract get_products() and batch_update()
				// follow.
				do_action( 'wcabe_g2_before_format_products', $created_ids );

				$ref_map = Product_Helper::build_product_ref_map( $fresh_products );
			} catch ( \Throwable $e ) {
				// null, NOT []. An empty map makes project_product_refs() mark every ref dead;
				// null makes format_product() self-resolve per product — slower, but correct.
				$ref_map = null;
			}

			foreach ( $fresh_products as $fresh ) {
				try {
					$products[] = Product_Helper::format_product( $fresh, $ref_map );
				} catch ( \Throwable $e ) {
					// SKIP the row — never push null. useProductOperations' toast reducer does
					// `'variation_count' in p`, which TypeErrors on a null element. The duplicate
					// exists; created_ids still counts it, and the warning below tells the user
					// to reload to see it.
					$format_failures++;
				}
			}
		}

		$result = [
			'success'     => true,
			'created_ids' => $created_ids,
			'products'    => $products,
			'failed'      => $failed,
		];

		$warnings = [];

		if ( $total_var_failures > 0 ) {
			$warnings[] = sprintf(
				/* translators: %d: number of failed variations */
				__( '%d variation(s) failed to duplicate.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				$total_var_failures
			);
		}

		if ( $format_failures > 0 ) {
			// Appended, never replacing — a run can hit both a variation failure and a format
			// failure, and dropping either would misreport what happened.
			$warnings[] = sprintf(
				/* translators: %d: number of duplicates that were created but could not be displayed */
				__( '%d duplicate(s) were created but could not be displayed. Reload to see them.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				$format_failures
			);
		}

		if ( ! empty( $warnings ) ) {
			$result['warnings'] = $warnings;
		}

		return $result;
	}

	/**
	 * Duplicate all variations from source to new parent.
	 *
	 * Public so per-source duplication loops can invoke it independently of
	 * the higher-level variable-product duplicate flow. Not part of the
	 * stable extension surface; callers should treat this as internal.
	 *
	 * @param \WC_Product $source     Original variable product.
	 * @param \WC_Product $new_parent Newly created duplicate.
	 * @return int Number of failed variation duplications.
	 */
	public function duplicate_variations( \WC_Product $source, \WC_Product $new_parent ): int {
		$children = $source->get_children();
		$failed   = 0;

		foreach ( $children as $child_id ) {
			$child = wc_get_product( $child_id );
			if ( ! $child || ! $child->is_type( 'variation' ) ) {
				continue;
			}

			$new_variation = clone $child;
			$new_variation->set_id( 0 );
			$new_variation->set_parent_id( $new_parent->get_id() );
			$new_variation->set_sku( '' );
			$new_variation->set_date_created( null );
			try {
				$new_variation->save();
			} catch ( \Exception $e ) {
				$failed++;
				continue;
			}
		}

		return $failed;
	}

	/**
	 * Trash one or more products (move to trash, recoverable).
	 *
	 * @param int[] $product_ids
	 * @return array { success: true, trashed: [ ... ], failed: [ ... ] }
	 */
	public function trash_products( array $product_ids ): array {
		$trashed = [];
		$failed  = [];

		if ( empty( $product_ids ) ) {
			return [
				'success' => true,
				'trashed' => [],
				'failed'  => [],
			];
		}

		foreach ( $product_ids as $id ) {
			$product = wc_get_product( $id );

			if ( ! $product ) {
				$failed[] = [
					'id'      => $id,
					'message' => __( 'Product not found.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				];
				continue;
			}

			if ( $product->is_type( 'variation' ) ) {
				$failed[] = [
					'id'      => $id,
					'message' => __( 'Variations cannot be trashed directly.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				];
				continue;
			}

			try {
				$product->delete( false );
				$trashed[] = $id;
			} catch ( \Exception $e ) {
				$failed[] = [
					'id'      => $id,
					'message' => __( 'Failed to trash product.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				];
			}
		}

		return [
			'success' => true,
			'trashed' => $trashed,
			'failed'  => $failed,
		];
	}

	/**
	 * Permanently delete one or more products.
	 *
	 * @param int[] $product_ids
	 * @return array { success: true, deleted: [ ... ], failed: [ ... ] }
	 */
	public function delete_products( array $product_ids ): array {
		$deleted = [];
		$failed  = [];

		if ( empty( $product_ids ) ) {
			return [
				'success' => true,
				'deleted' => [],
				'failed'  => [],
			];
		}

		foreach ( $product_ids as $id ) {
			$product = wc_get_product( $id );

			if ( ! $product ) {
				$failed[] = [
					'id'      => $id,
					'message' => __( 'Product not found.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				];
				continue;
			}

			try {
				$product->delete( true );
				$deleted[] = $id;
			} catch ( \Exception $e ) {
				$failed[] = [
					'id'      => $id,
					'message' => __( 'Failed to delete product.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				];
			}
		}

		return [
			'success' => true,
			'deleted' => $deleted,
			'failed'  => $failed,
		];
	}
}
