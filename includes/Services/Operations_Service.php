<?php
/**
 * Product operations service — create, duplicate, trash, delete.
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\Services;

use WCABE_G2\Helpers\Product_Helper;
use WCABE_G2\REST\Settings_Controller;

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
	 * Candidates set_sku() may REJECT before assign_duplicate_sku() gives the copy a blank SKU.
	 *
	 * Normally one candidate suffices (the suffix scan starts the walk past every holder it can
	 * read); the bound only stops a uniqueness filter that rejects every candidate from walking
	 * forever. Candidates a lookup row already holds do not count — see MAX_HELD_SKU_PROBES.
	 */
	private const MAX_SKU_PROBES = 100;

	/**
	 * Held candidates assign_duplicate_sku() walks past before giving the copy a blank SKU.
	 *
	 * Normally none: the suffix scan starts the walk past every holder it can read. A FAILED scan
	 * starts it at 1, and the walk then steps past each existing `-N` holder, one query each —
	 * slow, but the copy still gets its SKU. The ceiling only stops a `query` filter that makes
	 * every holder check read "held" from looping forever. Protected so a test subclass can
	 * shrink it.
	 */
	protected const MAX_HELD_SKU_PROBES = 10000;

	/**
	 * Bases max_numeric_suffixes() scans per statement. Protected so a test subclass can shrink
	 * it to pin the per-chunk branch alignment.
	 */
	protected const SUFFIX_SCAN_CHUNK = 100;

	/**
	 * Seconds acquire_sku_lock() waits for a concurrent duplicate's copy to save. A copy holds it
	 * for one variation save, so a wait this long means something is stuck: go ahead unlocked.
	 * Protected so a test subclass can shorten it.
	 */
	protected const SKU_LOCK_TIMEOUT = 5;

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
	 * Follows WC core's own Duplicate (`WC_Admin_Duplicate_Product::product_duplicate()`) in what
	 * it resets (total sales, ratings, GTIN, status, slug, date) and fires the same current hooks,
	 * in core's order: `woocommerce_duplicate_product_exclude_meta`,
	 * `woocommerce_product_duplicate_before_save` (copy and each variation),
	 * `woocommerce_duplicate_product_exclude_children`, then `woocommerce_product_duplicate` once
	 * the copy is complete (core's admin action fires it; core's REST duplicate does not). The
	 * deprecated `woocommerce_duplicate_product` action (deprecated since WC 3.0, fired only by
	 * core's admin action) is not fired. It deliberately does not delegate to core, because it
	 * differs on purpose in these ways:
	 * - Copies are named "(Copy)", "(Copy 2)", … instead of always "(Copy)".
	 * - SKUs are assigned by assign_duplicate_sku(), which is stricter than core's: it respects the
	 *   lookup column's width and WC's create-time lock predicate, and reports copies it had to
	 *   leave without a SKU. Under the `duplicate_sku` setting's 'blank' mode (#310) copies and
	 *   their variations get no SKU at all, as before 1.4.0 — see derives_duplicate_skus().
	 * - A variation that fails is counted and reported, where core would throw out of the copy.
	 * - A source whose attributes cannot be copied safely is refused.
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
		// Highest SKU suffix handed out or probed per source SKU in THIS call — shared by every
		// source, copy and variation so N copies cost one suffix scan per distinct parent SKU
		// plus one batched scan per source's variations, not N.
		$sku_cursor = [];
		// Saved copies of a SKU'd source left without a SKU — counted apart, because the toast
		// counts products only and a single total would read as more copies than it reports.
		$sku_blanked_products   = 0;
		$sku_blanked_variations = 0;
		// Saved copies whose post-save steps (variations, listeners) threw.
		$unfinished = 0;
		// SKU lock names that timed out in THIS call — see acquire_sku_lock().
		$lock_timeouts = [];
		// Read once, so one call never splits its copies across both modes.
		$derive_sku = self::derives_duplicate_skus();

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

			// A copy is written from the source's LOADED attributes, which WooCommerce
			// may already have downgraded, collapsed or dropped — refuse instead.
			$unsafe = Attribute_Service::unsafe_attribute_labels( $source );
			if ( ! empty( $unsafe ) ) {
				$failed[] = [
					'id'      => $id,
					'message' => Attribute_Service::unsafe_attributes_message( $unsafe ),
				];
				continue;
			}

			// 'edit': the copy must derive from the stored SKU, not a filtered view of it. Empty
			// when the site leaves duplicate SKUs empty: assign_duplicate_sku() then blanks the
			// copy with no lock, scan or warning — the blank is the user's choice, not a failure.
			$source_sku = $derive_sku ? $source->get_sku( 'edit' ) : '';

			for ( $i = 1; $i <= $count; $i++ ) {
				$suffix    = ( 1 === $i ) ? ' (Copy)' : sprintf( ' (Copy %d)', $i );
				$duplicate = clone $source;
				$duplicate->set_id( 0 );
				$duplicate->set_name( $source->get_name() . $suffix );
				// Held from the SKU checks through the save — see acquire_sku_lock().
				$sku_lock = self::acquire_sku_lock( $source_sku, $lock_timeouts );
				try {
					$sku_derived = $this->assign_duplicate_sku( $duplicate, $source_sku, $sku_cursor );
					// GTINs must be unique; a copied one is flagged "Invalid or duplicated GTIN" by WC's
					// product editor on every later save of either product. Core's Duplicate clears it too.
					$duplicate->set_global_unique_id( '' );
					$duplicate->set_status( 'draft' );
					$duplicate->set_date_created( null );
					$duplicate->set_slug( '' );
					$duplicate->set_total_sales( 0 );
					// A copy has no reviews of its own — core's Duplicate resets these too.
					$duplicate->set_rating_counts( 0 );
					$duplicate->set_average_rating( 0 );
					$duplicate->set_review_count( 0 );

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

					// Third-party code runs from here on (the exclude-meta filter, the before-save
					// action, save listeners), so the catch below is \Throwable: an Error escaping after
					// earlier copies were saved would fail the request, and a retry would duplicate them
					// again. Up to save() nothing is written, so a throw there is a truthful failure.
					try {
						// Core's Duplicate contract, in core's order: integrations name the meta a copy
						// must not inherit (external sync IDs and the like), then get the unsaved copy.
						// Before WC 10.3 made brands a product prop, WC's own Brands copied them here.
						$meta_to_exclude = self::meta_keys_excluded_from_duplicate( $source );
						foreach ( $meta_to_exclude as $meta_key ) {
							$duplicate->delete_meta_data( $meta_key );
						}
						// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core's own duplicate hook, fired so listeners treat this copy like a core duplicate. Not a hook we own.
						do_action( 'woocommerce_product_duplicate_before_save', $duplicate, $source );

						$duplicate->save();
					} catch ( \Throwable $e ) {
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
				} finally {
					self::release_sku_lock( $sku_lock );
				}

				// SAVED from here on. A throw below must not report the copy as failed: it exists,
				// and a "failed" copy invites a retry that duplicates it again. It stays in
				// created_ids and is counted into the "unfinished" warning instead.

				// Read back, not assumed: a before-save listener may have set a SKU of its own.
				if ( ! $sku_derived && '' === $duplicate->get_sku( 'edit' ) ) {
					$sku_blanked_products++;
				}

				try {
					// Duplicate variations for variable products — unless an integration opts
					// out through core's own filter, which core's Duplicate honours too.
					// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core's own duplicate filter. Not a hook we own.
					if ( $source->is_type( 'variable' ) && ! apply_filters( 'woocommerce_duplicate_product_exclude_children', false, $source ) ) {
						$variations              = $this->duplicate_variations( $source, $duplicate, $meta_to_exclude, $derive_sku, $sku_cursor, $lock_timeouts );
						$total_var_failures     += $variations['failed'];
						$sku_blanked_variations += $variations['sku_blanked'];
						// As in core: listeners get the copy re-read with its variations in place.
						$duplicate = wc_get_product( $duplicate->get_id() ) ?: $duplicate;
					}

					// Fired once the copy is complete — after its variations, as core's admin
					// Duplicate does — so listeners (SEO meta copiers, translation plugins
					// duplicating the copy) see its children.
					// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- intentionally firing WooCommerce's native `woocommerce_product_duplicate` action so third-party plugins listening for WC product duplications (SEO meta copiers, etc.) hook in. Not a hook we own.
					do_action( 'woocommerce_product_duplicate', $duplicate, $source );
				} catch ( \Throwable $e ) {
					$unfinished++;
				}

				// Re-read from DB to get full data (variation_count, etc.) — deliberately a second
				// read for a variable copy: it runs AFTER the listeners, so their changes reach the
				// grid. Formatting is deferred until every duplicate exists, so linked-product
				// descriptors are resolved in one batch rather than per copy — a clone carries the
				// source's upsells/cross-sells, so every duplicate has refs to resolve. A re-read
				// that throws keeps the saved object, so the copy is never dropped from
				// created_ids; one that finds nothing (a listener deleted the copy) drops it.
				try {
					$fresh = wc_get_product( $duplicate->get_id() );
				} catch ( \Throwable $e ) {
					$fresh = $duplicate;
				}
				if ( $fresh ) {
					$fresh_products[] = $fresh;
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

		if ( $unfinished > 0 ) {
			$warnings[] = sprintf(
				/* translators: %d: number of duplicates that were saved but not finished */
				__( '%d duplicate(s) were created, but an error after saving (for example in another plugin) left them unfinished. Check them before duplicating again.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				$unfinished
			);
		}

		if ( $sku_blanked_products > 0 || $sku_blanked_variations > 0 ) {
			// A copy that vanishes from a SKU-filtered grid must not do so silently (#252).
			$warnings[] = self::sku_blank_warning( $sku_blanked_products, $sku_blanked_variations );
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
	 * The warning for copies left without a SKU, naming products and variations apart: the
	 * duplicate toast reads "Duplicated N products." and counts top-level copies only, so one
	 * total over both would read as more SKU-less copies than products duplicated.
	 *
	 * @param int $products   Top-level copies left without a SKU.
	 * @param int $variations Variation copies left without a SKU.
	 * @return string
	 */
	private static function sku_blank_warning( int $products, int $variations ): string {
		if ( 0 === $variations ) {
			return sprintf(
				/* translators: %d: number of duplicated products left without a SKU */
				__( '%d duplicated product(s) could not get a SKU based on the original\'s and were left without one.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				$products
			);
		}

		if ( 0 === $products ) {
			return sprintf(
				/* translators: %d: number of duplicated variations left without a SKU */
				__( '%d duplicated variation(s) could not get a SKU based on the original\'s and were left without one.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				$variations
			);
		}

		return sprintf(
			/* translators: 1: number of duplicated products left without a SKU, 2: number of duplicated variations left without a SKU */
			__( '%1$d duplicated product(s) and %2$d variation(s) could not get a SKU based on the original\'s and were left without one.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
			$products,
			$variations
		);
	}

	/**
	 * Duplicate all variations from source to new parent.
	 *
	 * Private: its one caller is duplicate_products(). It was public for Pro's per-source
	 * duplicate loop, which has since moved into Free; the SKU cursor it shares with every copy
	 * of the call is an implementation detail, not an extension surface.
	 *
	 * @param \WC_Product $source          Original variable product.
	 * @param \WC_Product $new_parent      Newly created duplicate.
	 * @param array       $meta_to_exclude The PARENT's excluded meta keys — see
	 *                                     meta_keys_excluded_from_duplicate().
	 * @param bool        $derive_sku      Whether copies get a SKU derived from the source's — see
	 *                                     derives_duplicate_skus(). False leaves every copy blank.
	 * @param array       $sku_cursor      Per-call SKU suffix cursor, shared by every source and
	 *                                     copy of the call — see assign_duplicate_sku().
	 * @param array       $lock_timeouts   Per-call set of SKU lock names that timed out — see
	 *                                     acquire_sku_lock().
	 * @return array{failed: int, sku_blanked: int} Variation copies that failed, and saved
	 *                                              copies of a SKU'd variation left without a SKU.
	 */
	private function duplicate_variations( \WC_Product $source, \WC_Product $new_parent, array $meta_to_exclude, bool $derive_sku, array &$sku_cursor, array &$lock_timeouts ): array {
		global $wpdb;

		$sku_blanked = 0;

		$children = [];
		foreach ( $source->get_children() as $child_id ) {
			$child = wc_get_product( $child_id );
			if ( $child && $child->is_type( 'variation' ) ) {
				$children[] = $child;
			}
		}
		$failed = 0;

		// One batched suffix scan for every variation SKU not seeded yet in this call: the first
		// copy pays it, later copies find every key seeded. 'edit' context — see below. The parent
		// copy is already saved, so a throw here (a third-party `query` filter) must not fail it:
		// every key left unseeded is seeded per copy by assign_duplicate_sku(), under its guard.
		// Nothing to seed when copies are left blank.
		if ( $derive_sku ) {
			try {
				$this->seed_sku_cursor(
					$sku_cursor,
					array_map( static fn( \WC_Product $child ): string => $child->get_sku( 'edit' ), $children )
				);
			} catch ( \Throwable $e ) {
				// Fall back to the per-copy seed — see above.
			}
		}

		// Slugs — see next_variation_slug(). One batched scan per copy, not per call: it reads
		// the previous copy's saved variations, so no cursor has to outlive this method. A throw
		// keeps the clones' slugs, which wp_unique_post_slug() still makes unique, only slower.
		$slug_roots  = array_map( static fn( \WC_Product $child ): string => self::variation_slug_root( $child->get_slug( 'edit' ) ), $children );
		$slug_cursor = [];
		try {
			$slug_cursor = $this->max_numeric_suffixes( $wpdb->posts, 'post_name', "post_type = 'product_variation'", $slug_roots );
		} catch ( \Throwable $e ) {
			// Nothing seeded: every copy keeps its clone's slug — see above.
		}

		foreach ( $children as $i => $child ) {
			$new_variation = clone $child;
			$new_variation->set_id( 0 );
			$new_variation->set_parent_id( $new_parent->get_id() );
			$slug = self::next_variation_slug( $slug_roots[ $i ], $slug_cursor );
			if ( null !== $slug ) {
				$new_variation->set_slug( $slug );
			}
			// 'edit', not the default 'view': a variation's view-context SKU falls back to its
			// PARENT's SKU, which would hand a SKU-less variation a derivative of the parent's.
			// Empty when copies are left blank — see duplicate_products().
			$child_sku = $derive_sku ? $child->get_sku( 'edit' ) : '';
			// Held from the SKU checks through the save — see acquire_sku_lock().
			$sku_lock = self::acquire_sku_lock( $child_sku, $lock_timeouts );
			try {
				$sku_derived = $this->assign_duplicate_sku( $new_variation, $child_sku, $sku_cursor );
				$new_variation->set_global_unique_id( '' );
				$new_variation->set_date_created( null );
				// As in core: the PARENT's exclusion list, then the before-save action per
				// variation. \Throwable for the same reason as duplicate_products()' per-copy
				// catch: the parent copy is already saved, and an escaping Error would report it
				// as failed.
				try {
					foreach ( $meta_to_exclude as $meta_key ) {
						$new_variation->delete_meta_data( $meta_key );
					}
					// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core's own duplicate hook, fired so listeners treat this copy like a core duplicate. Not a hook we own.
					do_action( 'woocommerce_product_duplicate_before_save', $new_variation, $child );

					$new_variation->save();
					if ( ! $sku_derived && '' === $new_variation->get_sku( 'edit' ) ) {
						$sku_blanked++;
					}
				} catch ( \Throwable $e ) {
					$failed++;
				}
			} finally {
				self::release_sku_lock( $sku_lock );
			}
		}

		return [
			'failed'      => $failed,
			'sku_blanked' => $sku_blanked,
		];
	}

	/**
	 * Take a MySQL named lock on a copy's source SKU for the span from assign_duplicate_sku()
	 * through the copy's save. Returns the lock name, or null when no lock is held.
	 *
	 * Two concurrent duplicates of the same product derive the same candidates: both would pass
	 * the checks for `V-RED-1` and both save it. Variation creates take no SKU lock in WC, and
	 * product create() takes one only when WC()->is_rest_api_request() holds and
	 * `wc_product_pre_lock_on_sku` does not short-circuit it — so parent and variation copies
	 * both take this one. Candidates are `<source SKU>-<n>`, and only equal source SKUs derive
	 * equal candidates (see assign_duplicate_sku()), so one lock per source SKU serialises exactly
	 * the copies that can collide: the second waits, then its checks see the first one's saved
	 * row and it walks on. Case-folded, as SKU uniqueness is case-insensitive under the column
	 * collation; accent-equal source SKUs (dirty data — WC's uniqueness check forbids them) take
	 * different locks. The lock is held while before-save and save listeners run, so a slow
	 * listener makes a concurrent duplicate wait longer.
	 *
	 * Best effort, never a failure: on a timeout, or a database without GET_LOCK() (a SQLite
	 * drop-in, some clusters), the copy goes ahead unlocked — the checks still run, only the
	 * concurrent race stays open. A name that timed out, or a GET_LOCK() that failed, is recorded
	 * in `$timed_out` and not waited on again in this call: a lock held by a stuck request would
	 * otherwise cost SKU_LOCK_TIMEOUT per copy, enough to push a "Duplicate X times" run past
	 * max_execution_time partway through. MySQL releases a dead request's locks with its
	 * connection. The name is scoped by the lookup table, so sites sharing a database server do
	 * not contend.
	 *
	 * @param string $source_sku The source's SKU in 'edit' context.
	 * @param array  $timed_out  Per-call set of lock names not to wait on again.
	 * @return string|null
	 */
	private static function acquire_sku_lock( string $source_sku, array &$timed_out ): ?string {
		global $wpdb;

		if ( '' === $source_sku ) {
			return null;
		}

		$name = static::sku_lock_name( $source_sku );
		if ( isset( $timed_out[ $name ] ) ) {
			return null;
		}

		try {
			// Through run_chunk_query(): a failed GET_LOCK() must read as "not held", never as the
			// previous query's stale '1'.
			$rows = Product_Service::run_chunk_query(
				$wpdb->prepare( 'SELECT GET_LOCK( %s, %d ) AS held', $name, static::SKU_LOCK_TIMEOUT ),
				'duplicate SKU lock unavailable; the copy goes ahead unlocked.'
			);
		} catch ( \Throwable $e ) {
			// A third-party `query` filter threw: unlocked, as above.
			$rows = null;
		}

		if ( isset( $rows[0]->held ) && '1' === (string) $rows[0]->held ) {
			return $name;
		}

		$timed_out[ $name ] = true;
		return null;
	}

	/**
	 * Release a lock taken by acquire_sku_lock().
	 *
	 * @param string|null $name Lock name, or null when none was taken.
	 * @return void
	 */
	private static function release_sku_lock( ?string $name ): void {
		global $wpdb;

		if ( null === $name ) {
			return;
		}

		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see acquire_sku_lock().
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $name ) );
		} catch ( \Throwable $e ) {
			// Runs in a `finally`: a throw here would replace the loop's outcome. The lock goes
			// with the connection at the end of the request.
		}
	}

	/**
	 * Named-lock name for a source SKU: 45 characters, within MySQL's 64. Protected so a test can
	 * hold the same lock from a second connection.
	 *
	 * @param string $source_sku Source SKU.
	 * @return string
	 */
	protected static function sku_lock_name( string $source_sku ): string {
		global $wpdb;

		return 'wcabe_g2_sku_' . md5( $wpdb->wc_product_meta_lookup . '|' . mb_strtolower( $source_sku ) );
	}

	/**
	 * Meta keys a duplicate of `$source` must not inherit, from the
	 * `woocommerce_duplicate_product_exclude_meta` filter of WC core's own Duplicate —
	 * integrations list their external IDs there (catalogue / POS sync IDs and the like) so a
	 * copy is not linked to the original's remote item. Applied to the copy and, as in core, to
	 * each of its variations.
	 *
	 * @param \WC_Product $source Product being duplicated.
	 * @return array
	 */
	private static function meta_keys_excluded_from_duplicate( \WC_Product $source ): array {
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core's own duplicate filter, applied so integrations' exclusions hold for this copy too. Not a hook we own.
		$excluded = apply_filters(
			'woocommerce_duplicate_product_exclude_meta',
			[],
			array_map( static fn( \WC_Meta_Data $meta ) => $meta->key, $source->get_meta_data() )
		);
		// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

		return array_filter( (array) $excluded );
	}

	/**
	 * Whether duplicates get a SKU derived from the original's (the `duplicate_sku` setting's
	 * 'original' mode, the default since 1.4.0) rather than none ('blank', the pre-1.4.0 behaviour,
	 * #310). In 'blank' mode the callers pass an empty source SKU to assign_duplicate_sku(), so a
	 * copy and each of its variations are saved without a SKU — WooCommerce then stores no `_sku`
	 * row — and a `woocommerce_product_duplicate_before_save` listener can still set one.
	 *
	 * @return bool
	 */
	private static function derives_duplicate_skus(): bool {
		return 'blank' !== Settings_Controller::get( 'duplicate_sku' );
	}

	/**
	 * Give a duplicate a unique SKU derived from its source: `ABC` → `ABC-1`, `ABC-2`, …
	 *
	 * Mirrors WooCommerce core's own Duplicate (WC 10.5+ `WC_Admin_Duplicate_Product::
	 * generate_unique_sku()`, which is private/@internal), so a copy stays in a SKU-filtered
	 * grid ("contains" / "starts with") instead of vanishing on the post-duplicate refetch.
	 * A source without a SKU gives a copy without one, as in core — and so does every source when
	 * the site leaves duplicate SKUs empty: the callers then pass '' (derives_duplicate_skus()).
	 *
	 * `$cursor` maps a source SKU to the highest suffix handed out or probed. It is seeded once
	 * per distinct SKU by seed_sku_cursor() — here lazily for a parent's SKU, in one batch per
	 * source by duplicate_variations() for its variations' — and advanced by every candidate
	 * tried, so the Nth copy of a call never rescans and never re-probes a candidate an earlier
	 * copy rejected. Each
	 * candidate, from the next suffix up, must pass three checks — normally the first one tried
	 * does:
	 *
	 * 1. It fits the lookup table's `sku` column (fits_lookup_sku_column()). A longer SKU makes
	 *    wpdb reject the copy's lookup row, and under REST WC's lock INSERT truncates it — for a
	 *    100-char source, into the source's own SKU. Walking on only lengthens the suffix, so the
	 *    copy gets a blank SKU instead.
	 * 2. No lookup row holds it (lookup_holds_sku()) — WC's create-time SKU lock's own predicate,
	 *    trash and collation-equal holders included. The suffix scan misreads some of those (a
	 *    trailing space under a PAD SPACE collation, `ß` vs `ss` under an expansion collation)
	 *    and set_sku()'s uniqueness check skips trash; without this check such a holder fails the
	 *    copy at create() on every attempt, and a variation (no lock) silently takes a
	 *    collation-duplicate of it.
	 * 3. set_sku() accepts it. Its wc_product_has_unique_sku() check is the ONLY uniqueness check
	 *    (no separate probe repeating it) and runs the uniqueness filters
	 *    (`wc_product_pre_has_unique_sku` / `wc_product_has_unique_sku`), e.g. WCML's. A rejection
	 *    — a filter claim, or a writer that took the candidate since check 2 — walks on to the
	 *    next suffix. On rejection set_sku() also asks WC for a suggestion
	 *    (wc_product_generate_unique_sku() from the candidate), which recurses without bound only
	 *    under a filter that rejects every string — one that would already crash WC's own product
	 *    editor on any rejected SKU.
	 *
	 * A copy is never failed over its SKU: when no candidate passes (too long, MAX_SKU_PROBES
	 * rejected by set_sku(), or MAX_HELD_SKU_PROBES held), or third-party code on the SKU path
	 * throws, it gets a blank SKU and this returns false, which duplicate_products() reports as a
	 * warning. Concurrent duplicates of the same source are serialised by the callers: both hold
	 * a named lock per source SKU from this call through the save (acquire_sku_lock()), so the
	 * second waits and then walks past the first one's saved copy. WC's own create-time SKU lock
	 * (product create(), REST requests only, filterable) is not relied on. If it still fires — a
	 * writer outside G2, or the named lock unavailable — WC deletes the half-created post and
	 * throws a plain Exception, which duplicate_products() reports as a failed copy (truthful —
	 * nothing is orphaned). Recovery is deliberately not attempted: it would re-run create()
	 * after WC's delete( true ) fired its delete hooks, and would have to recognise the lock
	 * failure by message text. Check 2 reads exactly what that lock reads, so it can only fail on
	 * a genuine race.
	 *
	 * @param \WC_Product $copy       The unsaved duplicate (its ID must already be 0).
	 * @param string      $source_sku The source's SKU in 'edit' context.
	 * @param array       $cursor     Per-call map of source SKU → highest suffix handed out or probed.
	 * @return bool False when the source has a SKU but the copy was left without one.
	 */
	private function assign_duplicate_sku( \WC_Product $copy, string $source_sku, array &$cursor ): bool {
		if ( '' === $source_sku ) {
			$copy->set_sku( '' );
			return true;
		}

		try {
			if ( ! isset( $cursor[ $source_sku ] ) ) {
				$this->seed_sku_cursor( $cursor, [ $source_sku ] );
			}

			// Two budgets: a held candidate is a real row, so walking past it is progress; a
			// rejection may be a filter that rejects everything.
			$rejected = 0;
			$held     = 0;
			while ( $rejected < self::MAX_SKU_PROBES && $held < static::MAX_HELD_SKU_PROBES ) {
				$candidate = $source_sku . '-' . ( ++$cursor[ $source_sku ] );

				if ( ! self::fits_lookup_sku_column( $candidate ) ) {
					break;
				}

				if ( self::lookup_holds_sku( $candidate ) ) {
					$held++;
					continue;
				}

				try {
					$copy->set_sku( $candidate );
					return true;
				} catch ( \WC_Data_Exception $e ) {
					$rejected++;
				}
			}
		} catch ( \Throwable $e ) {
			// Third-party code on the SKU path threw — a uniqueness filter inside set_sku(), or a
			// `query` / `pre_get_col_charset` filter under the checks. This runs outside the
			// callers' per-copy try, after earlier copies were saved: an escape would 500 the
			// request (and a retry would duplicate those copies again) or report a saved parent
			// as failed. Give up on the SKU rather than walk on — the next candidate would run
			// the same code.
		}

		// Blank it explicitly: the clone still carries the source's SKU.
		$copy->set_sku( '' );
		return false;
	}

	/**
	 * Whether `$sku` can be stored in `wc_product_meta_lookup.sku` unchanged.
	 *
	 * Asks wpdb the same question its insert/replace helpers ask before writing (process_fields()
	 * → strip_invalid_text()): character-based on utf8mb4, and it honours a column a host has
	 * altered. A WP_Error (column metadata unreadable) counts as "does not fit".
	 *
	 * @param string $sku Candidate SKU.
	 * @return bool
	 */
	private static function fits_lookup_sku_column( string $sku ): bool {
		global $wpdb;

		return $wpdb->strip_invalid_text_for_column( $wpdb->wc_product_meta_lookup, 'sku', $sku ) === $sku;
	}

	/**
	 * Whether any lookup row holds `$sku` under the column collation, trash included.
	 *
	 * Direct SQL — the documented CORRECTNESS exception to the WC-CRUD rule (CLAUDE.md, PHP
	 * Backend #3): this is the predicate of WC's create-time SKU lock (`WC_Product_Data_Store_CPT::
	 * obtain_lock_on_sku_for_concurrent_requests()`, itself raw SQL, same unslashed value), and
	 * no CRUD API reads "any lookup row". A failed query reads as "not held" — never a stale row
	 * (Product_Service::run_chunk_query()) — and set_sku()'s check and the lock still guard the
	 * save.
	 *
	 * @param string $sku Candidate SKU.
	 * @return bool
	 */
	private static function lookup_holds_sku( string $sku ): bool {
		global $wpdb;

		$rows = Product_Service::run_chunk_query(
			$wpdb->prepare(
				"SELECT 1 AS held FROM {$wpdb->wc_product_meta_lookup} WHERE sku = %s LIMIT 1",
				$sku
			),
			'duplicate SKU holder check failed; relying on set_sku() and the create-time lock.'
		);

		return ! empty( $rows );
	}

	/**
	 * Seed `$cursor` with the highest purely numeric `-N` suffix already used on each SKU in
	 * `$skus` (0 when none): `ABC-7` over `ABC` → 7.
	 *
	 * Direct SQL (max_numeric_suffixes()) — a documented, measured performance exception to the
	 * WC-CRUD rule (numbers below). wc_product_generate_unique_sku() alone probes one index at a
	 * time from the start, which goes quadratic across "Duplicate X times" (up to
	 * MAX_COPIES_PER_PRODUCT) and repeated duplication of the same product; WC core replaced it
	 * with a single suffix query in 10.5 for that reason. This goes one step further on both
	 * axes: MAX is computed in SQL, so a short base in an `A-00001…` catalogue returns one row
	 * instead of every match; and every unseeded SKU of `$skus` is scanned in one statement per
	 * SUFFIX_SCAN_CHUNK, so a variable product's variations cost one statement, not one per
	 * variation SKU. Empty and already-seeded SKUs are skipped.
	 *
	 * Measured (MySQL 8.0.35 over a local socket, the PHPUnit test DB, 2026-09-24; median of 5
	 * runs, SKU work only — the saves are excluded):
	 * - 50 copies of a SKU that already has 200 `-N` holders: per-index probing from 1 takes
	 *   11,276 queries / 589 ms; this scan plus the per-copy checks takes 101 queries / 4.6 ms.
	 * - A prefix with 20,000 matching lookup rows: fetching them all for a PHP MAX takes 11.5 ms
	 *   and 20,000 rows of PHP memory; the SQL MAX takes 5.7 ms and returns one row.
	 * - 500 distinct SKUs: one statement each takes 500 queries / 16.1 ms; batched, 5 / 8.8 ms —
	 *   and every avoided round trip costs more against a networked database.
	 *
	 * Suffix rules: see max_numeric_suffixes(). No status filter: a trashed product's SKU counts,
	 * so restoring it can never collide (WC's create-time SKU lock reads the same rows). The prefix match is case-insensitive through
	 * the column collation, like WC's own uniqueness check, and the suffix is cut by CHARACTER
	 * length, so an accent variant (`PÀ-7` over `PA`) reads as 7.
	 *
	 * The result is only where the walk starts. Holders the scan still misreads (a trailing
	 * space under a PAD SPACE collation, an expansion collation's `ß` vs `ss`) are caught by
	 * assign_duplicate_sku()'s per-candidate lock-predicate check, and a failed statement seeds
	 * 0, after which the walk steps past every existing holder — held candidates do not count
	 * toward MAX_SKU_PROBES. Either way it costs extra queries, never a wrong or missing SKU
	 * (short of MAX_HELD_SKU_PROBES holders).
	 *
	 * @param array $cursor Per-call map of source SKU → highest suffix handed out or probed.
	 * @param array $skus   SKUs to seed.
	 * @return void
	 */
	private function seed_sku_cursor( array &$cursor, array $skus ): void {
		global $wpdb;

		$pending = array_filter(
			$skus,
			static fn( $sku ): bool => ! isset( $cursor[ (string) $sku ] )
		);

		foreach ( $this->max_numeric_suffixes( $wpdb->wc_product_meta_lookup, 'sku', '', $pending ) as $sku => $max ) {
			$cursor[ $sku ] = $max;
		}
	}

	/**
	 * The slug for the next copy of a variation whose slug has root `$root` (see
	 * variation_slug_root()): `root-(N+1)`, N the highest suffix handed out or already taken
	 * under that root — or null to keep the clone's slug (no root, or no scan result).
	 *
	 * A clone keeps its source's slug, which wp_unique_post_slug() then walks from `-2`, one
	 * query per taken suffix. Every earlier copy — in this call or any before — adds a step for
	 * every variation, so "Duplicate X times" went quadratic, and a variation with 3+ attributes
	 * (whose title, and so slug, is the parent's) walked past its own siblings too. WC core
	 * computes the suffix up front for the same reason (`WC_Admin_Duplicate_Product::
	 * generate_unique_slug()`, private). The handed-out slug is normally free, so the insert
	 * pays one check; when it is not (a concurrent writer, a failed scan, a root near the
	 * 200-character `post_name` limit, which sanitize_title() truncates),
	 * wp_unique_post_slug() still walks — slower, never a duplicate slug.
	 *
	 * The scan is direct SQL on `wp_posts` (max_numeric_suffixes()) — a documented, measured
	 * performance exception to the CRUD rule: no API reads "the highest suffix in use". Scoped
	 * like the check it replaces, `post_type = 'product_variation'` and no status filter.
	 *
	 * Measured (MySQL 8.0.35 over a local socket, the PHPUnit test DB, 2026-09-24; median of 3
	 * runs of one duplicate_products() call making 50 copies of a published 20-variation
	 * product, saves included — slug checks / all queries / wall time):
	 * - 1 attribute: 26,500 / 165,557 / 8.0 s before; 1,000 (+50 scans) / 140,103 / 7.1 s after.
	 * - 3 attributes (every variation shares the parent's slug): 27,450 / 169,513 / 9.2 s
	 *   before; 1,000 (+50 scans) / 143,103 / 7.7 s after.
	 * The saves dominate the wall time on a local socket; the ~25,000 avoided round trips weigh
	 * more against a networked database, and before, every EARLIER duplicate of the product
	 * lengthened each walk too.
	 *
	 * @param string $root   Slug root, '' for none.
	 * @param array  $cursor Per-copy map of slug root → highest suffix handed out or taken.
	 * @return string|null
	 */
	private static function next_variation_slug( string $root, array &$cursor ): ?string {
		if ( '' === $root || ! isset( $cursor[ $root ] ) ) {
			return null;
		}

		return $root . '-' . ( ++$cursor[ $root ] );
	}

	/**
	 * A variation slug without its trailing `-N`, so copies of copies share their source's root
	 * instead of nesting (`shirt-red-3` → `shirt-red`), as in WC core.
	 *
	 * @param string $slug Slug in 'edit' context.
	 * @return string
	 */
	private static function variation_slug_root( string $slug ): string {
		return (string) preg_replace( '/-[0-9]+$/', '', $slug );
	}

	/**
	 * The highest purely numeric `-N` suffix already used on each base in `$bases`, keyed by base
	 * (0 when none; empty bases skipped): `ABC-7` over `ABC` → 7. Every row of `$table` within
	 * `$scope` counts, whatever its status.
	 *
	 * One statement per SUFFIX_SCAN_CHUNK bases — a `UNION ALL` of constant-pattern branches,
	 * each keeping its index range scan on `$column` and returning exactly one row, the MAX
	 * computed in SQL. Suffix rules: digits only — stricter than core's is_numeric(): `1e3`,
	 * `1.5` and `1-2` are not suffixes — and at most 18 of them, so the cast fits BIGINT and the
	 * PHP int. The prefix match follows the column collation and the suffix is cut by CHARACTER
	 * length. A failed statement reads as 0 for its bases. Callers document why their scan is a
	 * measured performance exception to the CRUD rule.
	 *
	 * @param string $table  Table name — a $wpdb property, never input.
	 * @param string $column Column to scan — a fixed identifier, never input.
	 * @param string $scope  Fixed SQL predicate ANDed into every branch, or '' — never input.
	 * @param array  $bases  Bases to scan.
	 * @return array<int|string, int> Base → highest suffix (numeric-string bases come back as int keys).
	 */
	private function max_numeric_suffixes( string $table, string $column, string $scope, array $bases ): array {
		global $wpdb;

		$pending = [];
		foreach ( $bases as $base ) {
			$base = (string) $base;
			if ( '' !== $base ) {
				$pending[ $base ] = true;
			}
		}

		$where = '' !== $scope ? "{$scope} AND " : '';
		$max   = [];

		// array_keys() hands numeric-string bases back as ints — cast them back.
		foreach ( array_chunk( array_map( 'strval', array_keys( $pending ) ), static::SUFFIX_SCAN_CHUNK ) as $chunk ) {
			$branches = [];
			$args     = [];
			foreach ( $chunk as $k => $base ) {
				$branches[] = 'SELECT ' . (int) $k . " AS k, MAX( CAST( SUBSTRING( {$column}, CHAR_LENGTH( %s ) + 2 ) AS UNSIGNED ) ) AS m"
					. " FROM {$table}"
					. " WHERE {$where}{$column} LIKE %s AND SUBSTRING( {$column}, CHAR_LENGTH( %s ) + 2 ) REGEXP '^[0-9]{1,18}\$'";
				array_push( $args, $base, $wpdb->esc_like( $base ) . '-%', $base );
			}

			// Through run_chunk_query(): a failed statement must read as "no rows", never as the
			// previous query's stale rows (wpdb leaves those in place when a `query` filter
			// empties the SQL).
			$rows = Product_Service::run_chunk_query(
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- documented, measured performance exception (see the callers' docblocks). The statement is fixed SQL plus the int branch index and the caller's fixed table, column and scope; every base goes through prepare()'s three %s per branch.
				$wpdb->prepare( implode( ' UNION ALL ', $branches ), $args ),
				'duplicate suffix scan failed; its bases start at 0 and the walk steps past each holder.'
			);

			$max_by_branch = [];
			foreach ( (array) $rows as $row ) {
				// MAX over no rows is NULL → 0.
				$max_by_branch[ (int) $row->k ] = (int) $row->m;
			}
			foreach ( $chunk as $k => $base ) {
				$max[ $base ] = $max_by_branch[ $k ] ?? 0;
			}
		}

		return $max;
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
