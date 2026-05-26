<?php
/**
 * Product service — business logic for product retrieval.
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\Services;

use WCABE_G2\Helpers\Product_Helper;

defined( 'ABSPATH' ) || exit;

class Product_Service {

	/**
	 * Allowed editable fields per product type.
	 */
	private const ALLOWED_FIELDS = [
		'simple'   => [
			'name', 'sku', 'regular_price', 'sale_price', 'stock_quantity', 'stock_status', 'status', 'catalog_visibility',
			'categories', 'tags', 'description', 'short_description',
			'weight', 'length', 'width', 'height',
			'date_on_sale_from', 'date_on_sale_to',
			'featured', 'virtual', 'downloadable',
			'manage_stock', 'backorders',
			'image_id', 'gallery_image_ids',
		],
		'variable' => [
			'name', 'sku', 'status', 'catalog_visibility',
			'categories', 'tags', 'description', 'short_description',
			'weight', 'length', 'width', 'height',
			'featured',
			'manage_stock', 'stock_quantity', 'stock_status', 'backorders',
			'image_id', 'gallery_image_ids',
		],
		'variation' => [
			'sku', 'regular_price', 'sale_price', 'stock_quantity', 'stock_status', 'status',
			'description',
			'weight', 'length', 'width', 'height',
			'date_on_sale_from', 'date_on_sale_to',
			'virtual', 'downloadable',
			'manage_stock', 'backorders',
			'image_id',
		],
		'grouped'  => [
			'name', 'sku', 'status', 'catalog_visibility',
			'categories', 'tags', 'description', 'short_description',
			'featured',
			'image_id', 'gallery_image_ids',
		],
		'external' => [
			'name', 'sku', 'regular_price', 'sale_price', 'stock_status', 'status', 'catalog_visibility',
			'categories', 'tags', 'description', 'short_description',
			'weight', 'length', 'width', 'height',
			'date_on_sale_from', 'date_on_sale_to',
			'featured', 'virtual', 'downloadable',
			'image_id', 'gallery_image_ids',
		],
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
	 * Get paginated products.
	 *
	 * @param int   $page
	 * @param int   $per_page
	 * @param bool  $include_variations
	 * @param array $filters Optional filter criteria.
	 * @return array
	 */
	public function get_products(
		int $page = 1,
		int $per_page = 100,
		bool $include_variations = false,
		array $filters = []
	): array {
		$query_result = $this->get_products_wc_crud( $page, $per_page, $filters, $include_variations );

		// Allow Pro to prime caches before per-product formatting.
		$product_ids = array_map( fn( $p ) => $p->get_id(), $query_result['products'] );
		do_action( 'wcabe_g2_before_format_products', $product_ids );

		// Prime the post cache for all gallery attachment IDs in a single query
		// so that wp_get_attachment_image_url() inside format_product() hits the
		// object cache instead of making individual DB queries (N+1 prevention).
		$gallery_ids_to_prime = [];
		foreach ( $query_result['products'] as $product ) {
			$gids = $product->get_gallery_image_ids();
			if ( ! empty( $gids ) ) {
				array_push( $gallery_ids_to_prime, ...$gids );
			}
		}
		if ( ! empty( $gallery_ids_to_prime ) ) {
			_prime_post_caches( array_unique( $gallery_ids_to_prime ), false, false );
		}

		$formatted = array_map( [ Product_Helper::class, 'format_product' ], $query_result['products'] );

		// Interleave variations if requested.
		if ( $include_variations ) {
			// Batch-prime variation caches to prevent N+1 queries.
			// format_product() already called get_children() for variation_count,
			// so this second get_children() call returns from WC's internal cache.
			$children_map           = [];
			$variation_ids_to_prime = [];
			foreach ( $query_result['products'] as $product ) {
				if ( $product->is_type( 'variable' ) ) {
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

		if ( ! $product->is_type( 'variable' ) ) {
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
	 * Batch update products.
	 *
	 * @param array $items Array of [ 'id' => int, 'changes' => array ].
	 * @return array Array of per-item results.
	 */
	public function batch_update( array $items ): array {
		$results = [];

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
				$allowed_fields = self::ALLOWED_FIELDS[ $type ] ?? [];
				$allowed_fields = apply_filters( 'wcabe_g2_allowed_fields', $allowed_fields, $product );

				// Validate all changes before applying any.
				$validation_errors = $this->validate_changes( $product, $changes, $allowed_fields );
				$validation_errors = apply_filters( 'wcabe_g2_validate_extra_fields', $validation_errors, $product, $changes );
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

				do_action( 'wcabe_g2_before_product_save', $product, $changes, $allowed_fields );

				$product->save();

				$is_variation = $product->is_type( 'variation' );
				$data = $is_variation
					? Product_Helper::format_variation( $product )
					: Product_Helper::format_product( $product );

				$result = [
					'id'      => $id,
					'success' => true,
					'data'    => $data,
				];

				if ( ! empty( $warnings ) ) {
					$result['warnings'] = $warnings;
				}

				$results[] = $result;

			} catch ( \Exception $e ) {
				$results[] = [
					'id'      => $id,
					'success' => false,
					'errors'  => [
						[ 'field' => '_general', 'value' => null, 'message' => $e->getMessage() ],
					],
				];
			}
		}

		return $results;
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

			// Price validation.
			if ( in_array( $field, [ 'regular_price', 'sale_price' ], true ) ) {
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
						if ( ! is_numeric( $gid ) || (int) $gid <= 0 ) {
							$errors[] = [
								'field'   => $field,
								'value'   => $value,
								'message' => __( 'Invalid gallery image ID.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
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

			case 'stock_quantity':
				if ( null === $value || '' === $value ) {
					$product->set_stock_quantity( null );
				} else {
					$product->set_stock_quantity( wc_stock_amount( $value ) );
				}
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
		}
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
	 * Get products via WooCommerce CRUD API.
	 *
	 * @param int   $page
	 * @param int   $per_page
	 * @param array $filters Optional filter criteria.
	 * @param bool  $include_variations Whether variations will be interleaved (affects meta_query behavior).
	 * @param bool  $ids_only_all_variable When true, override pagination/type to fetch ALL matching
	 *                                     variable parent IDs (unbounded, fields=ids). Used by the
	 *                                     variation-total helper; products array in this mode is int[].
	 * @return array{ products: \WC_Product[]|int[], total: int, total_pages: int }
	 */
	private function get_products_wc_crud(
		int $page,
		int $per_page,
		array $filters = [],
		bool $include_variations = false,
		bool $ids_only_all_variable = false
	): array {
		$args = [
			'limit'    => $per_page,
			'page'     => $page,
			'orderby'  => 'ID',
			'order'    => 'DESC',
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

			if ( ! empty( $filters['type'] ) ) {
				$intersection = array_values(
					array_intersect( (array) $filters['type'], [ 'variable' ] )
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
				$filters['type'] = [ 'variable' ];
			}
		}

		// Status filter — use provided values or defaults.
		$args['status'] = ! empty( $filters['status'] )
			? (array) $filters['status']
			: [ 'publish', 'draft', 'private', 'pending' ];

		// Type filter — use provided values or defaults.
		$args['type'] = ! empty( $filters['type'] )
			? (array) $filters['type']
			: [ 'simple', 'variable', 'grouped', 'external' ];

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
		$search_sku_term  = ! empty( $filters['search_sku'] )  ? sanitize_text_field( $filters['search_sku'] )  : '';
		$search_description_term       = ! empty( $filters['search_description'] )       ? sanitize_text_field( $filters['search_description'] )       : '';
		$search_short_description_term = ! empty( $filters['search_short_description'] ) ? sanitize_text_field( $filters['search_short_description'] ) : '';

		// Category filter — exact matching (include_children => false).
		if ( ! empty( $filters['category'] ) ) {
			$args['category'] = array_map( 'absint', (array) $filters['category'] );
		}

		// Stock status filter.
		if ( ! empty( $filters['stock_status'] ) ) {
			$args['stock_status'] = (array) $filters['stock_status'];
		}

		// Price range filters — passed as custom args, handled in handle_custom_query_args.
		if ( isset( $filters['price_min'] ) && '' !== $filters['price_min'] ) {
			$args['wcabe_price_min'] = wc_format_decimal( $filters['price_min'] );
		}
		if ( isset( $filters['price_max'] ) && '' !== $filters['price_max'] ) {
			$args['wcabe_price_max'] = wc_format_decimal( $filters['price_max'] );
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
		$has_manage_stock_filter = ! empty( $args['wcabe_manage_stock'] );
		$has_backorders_filter   = ! empty( $args['wcabe_backorders'] );

		// Hook for exact category matching, multi-value stock_status, price, stock qty, manage stock, backorders, and attribute filtering.
		$needs_custom_query = ! empty( $filters['category'] ) || ( ! empty( $filters['stock_status'] ) && count( (array) $filters['stock_status'] ) > 1 ) || $has_price_filter || $has_stock_qty_filter || $has_manage_stock_filter || $has_backorders_filter || ! empty( $attribute_tax_queries );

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

		if ( $search_name_term || $search_sku_term ) {
			global $wpdb;

			// JOIN is only needed when filtering by SKU.
			if ( $search_sku_term ) {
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
				$name_like   = '%' . $wpdb->esc_like( $search_name_term ) . '%';
				$name_clause = $wpdb->prepare( "( {$wpdb->posts}.post_title LIKE %s )", $name_like );
			}

			$sku_clause = '';
			if ( $search_sku_term ) {
				if ( strpos( $search_sku_term, ',' ) !== false ) {
					// CSV mode: exact match against each SKU.
					$skus = array_filter( array_map( 'trim', explode( ',', $search_sku_term ) ) );
					$skus = array_map( 'sanitize_text_field', $skus );
					if ( ! empty( $skus ) ) {
						$placeholders = implode( ',', array_fill( 0, count( $skus ), '%s' ) );
						// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $placeholders is a comma-joined string of `%s` placeholders, one per element of $skus, all expanded by prepare() via spread.
						$sku_clause   = $wpdb->prepare(
							"( wcabe_sku_lookup.sku IN ($placeholders) )",
							...$skus
						);
						// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
					}
				} else {
					// Single term: LIKE search.
					$sku_like   = '%' . $wpdb->esc_like( $search_sku_term ) . '%';
					$sku_clause = $wpdb->prepare( '( wcabe_sku_lookup.sku LIKE %s )', $sku_like );
				}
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
					$where .= $wpdb->prepare(
						" AND ( {$wpdb->posts}.post_content LIKE %s OR {$wpdb->posts}.ID IN ("
						. " SELECT p.post_parent FROM {$wpdb->posts} p"
						. " INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id"
						. " WHERE p.post_type = 'product_variation'"
						. " AND pm.meta_key = '_variation_description'"
						. " AND pm.meta_value LIKE %s"
						. ' ) )',
						$desc_like,
						$desc_like
					);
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

			if ( $product['type'] === 'variable' && $product['variation_count'] > 0 ) {
				// Use pre-collected children IDs when available, falling back to
				// loading the parent product (should only happen if called without
				// a children map, e.g. from a future code path).
				$children = $children_map[ $product['id'] ] ?? null;
				if ( null === $children ) {
					$wc_product = wc_get_product( $product['id'] );
					$children   = $wc_product ? $wc_product->get_children() : [];
				}

				foreach ( $children as $child_id ) {
					$variation = wc_get_product( $child_id );
					if ( $variation && $variation->is_type( 'variation' ) ) {
						if ( $has_meta_filter && ! $this->variation_matches_filters( $variation, $filters ) ) {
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
	 * manage_stock, backorders, search_description) cause an over-count at
	 * render time. Accepted as a safe upper bound.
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
			// post_status NOT IN ('trash', 'auto-draft') matches what the main
			// rendering path surfaces: get_children() returns all non-trashed
			// child IDs, and wc_get_product() returns any non-auto-draft
			// variation. Earlier version used IN ('publish', 'private'), which
			// under-counted drafts. See Product_Service::get_variations() for
			// the matching path. Parent status filtering is already applied
			// via the parent-ID query above; this clause is the independent
			// VARIATION-status axis in WC's data model.
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $placeholders is a comma-joined string of `%d` placeholders, one per element of $chunk, all expanded by prepare() via spread.
			$sql          = $wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->posts}
				 WHERE post_type = 'product_variation'
				   AND post_status NOT IN ('trash', 'auto-draft')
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
		if ( ! empty( $filters['manage_stock'] ) ) {
			return true;
		}
		if ( ! empty( $filters['backorders'] ) ) {
			return true;
		}
		if ( ! empty( $filters['search_description'] ) ) {
			return true;
		}
		// search_short_description is not checked — variations don't have short
		// descriptions; the parent-level post_excerpt filter is sufficient.
		return false;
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

		// Short description — variations don't have one (no postmeta equivalent),
		// so skip this check; the parent-level post_excerpt filter already ran.

		return true;
	}
}
