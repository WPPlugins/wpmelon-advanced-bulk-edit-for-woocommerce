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
	 * @param int[] $product_ids Source product IDs.
	 * @param int   $count       Number of copies to create per source product.
	 * @return array { success: true, products: [ ... ], failed: [ ... ] }
	 */
	public function duplicate_products( array $product_ids, int $count = 1 ): array {
		// Defense in depth — the REST controller also validates, but the service
		// must be safe to call directly from tests or future internal callers.
		$count = max( 1, min( (int) $count, self::MAX_COPIES_PER_PRODUCT ) );

		$products           = [];
		$failed             = [];
		$total_var_failures = 0;

		if ( empty( $product_ids ) ) {
			return [
				'success'  => true,
				'products' => [],
				'failed'   => [],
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
				$duplicate->set_upsell_ids( $source->get_upsell_ids() );
				$duplicate->set_cross_sell_ids( $source->get_cross_sell_ids() );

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

					// Re-read from DB to get full data (variation_count, etc.).
					$fresh = wc_get_product( $duplicate->get_id() );
					if ( $fresh ) {
						$products[] = Product_Helper::format_product( $fresh );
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

		$result = [
			'success'  => true,
			'products' => $products,
			'failed'   => $failed,
		];

		if ( $total_var_failures > 0 ) {
			$result['warnings'] = [
				sprintf(
					/* translators: %d: number of failed variations */
					__( '%d variation(s) failed to duplicate.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
					$total_var_failures
				),
			];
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
