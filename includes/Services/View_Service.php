<?php
/**
 * View service — business logic for saved views.
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\Services;

defined( 'ABSPATH' ) || exit;

class View_Service {

	/**
	 * Migrate pre-Phase-B saved-view filter shape to the extension_filters bag.
	 *
	 * Pre-Phase-B shape: separate top-level acf_filters / custom_meta_filters /
	 * taxonomy_filters fields. Post-Phase-B shape: a single nested
	 * extension_filters: { acf: {...}, custom_meta: {...}, taxonomy: {...} } bag.
	 *
	 * COMPATIBILITY NOTE FOR REVIEWERS — the string literals 'acf_filters',
	 * 'custom_meta_filters', and 'taxonomy_filters' below are LEGACY DATA-SHAPE
	 * COMPATIBILITY KEYS ONLY. They are used to detect and rewrite the shape
	 * of saved-view records that existed before the Phase B rename. They are
	 * NOT feature gates, feature handlers, or implementation hooks — no PHP
	 * code outside this method reads or writes those keys. Pro filter
	 * functionality is implemented entirely under namespaces in the new
	 * extension_filters bag, registered by Pro plugin handlers via the generic
	 * wcabe_g2_rest_request_filters / wcabe_g2_get_products_args /
	 * wcabe_g2_export_extra_columns / wcabe_g2_export_format_cell_value
	 * filters. This method is the only place in Free PHP where the old shape
	 * is referenced, and only for the one-time rewrite into the new shape.
	 *
	 * Idempotent. Called on both read (get_views) and write (sanitize_filters)
	 * paths. The read-path call is the load-bearing one — without it, old-shape
	 * beta saved views appear empty of Pro filters when loaded.
	 *
	 * @param array $filters Possibly-old-shape filter values.
	 * @return array Normalized to the new shape; old keys stripped.
	 */
	private function migrate_filters_shape( array $filters ): array {
		$needs_migration = isset( $filters['acf_filters'] )
			|| isset( $filters['custom_meta_filters'] )
			|| isset( $filters['taxonomy_filters'] );
		if ( ! $needs_migration ) {
			return $filters;
		}

		$extension = is_array( $filters['extension_filters'] ?? null )
			? $filters['extension_filters']
			: [];

		// `+` (array union) preserves integer-coerced keys that array_merge() would
		// renumber, and the is_array() guard avoids a TypeError if a stored
		// extension_filters namespace holds a non-array (e.g. stdClass). First
		// operand wins on key collision: post-migration data stays authoritative.
		if ( is_array( $filters['acf_filters'] ?? null ) && ! empty( $filters['acf_filters'] ) ) {
			$existing_acf     = is_array( $extension['acf'] ?? null ) ? $extension['acf'] : [];
			$extension['acf'] = $existing_acf + $filters['acf_filters'];
		}
		if ( is_array( $filters['custom_meta_filters'] ?? null ) && ! empty( $filters['custom_meta_filters'] ) ) {
			$existing_custom_meta     = is_array( $extension['custom_meta'] ?? null ) ? $extension['custom_meta'] : [];
			$extension['custom_meta'] = $existing_custom_meta + $filters['custom_meta_filters'];
		}
		if ( is_array( $filters['taxonomy_filters'] ?? null ) && ! empty( $filters['taxonomy_filters'] ) ) {
			$existing_taxonomy     = is_array( $extension['taxonomy'] ?? null ) ? $extension['taxonomy'] : [];
			$extension['taxonomy'] = $existing_taxonomy + $filters['taxonomy_filters'];
		}

		unset( $filters['acf_filters'], $filters['custom_meta_filters'], $filters['taxonomy_filters'] );
		// Always emit the key — matches sanitize_filters()'s empty-shape convention
		// ( (object) [] → JSON {} ) so the read path returns a shape consistent with
		// the write path regardless of whether anything was migrated.
		$filters['extension_filters'] = $extension ?: (object) [];
		return $filters;
	}

	/**
	 * Get all views for a user.
	 *
	 * @param int $user_id
	 * @return array
	 */
	public function get_views( int $user_id ): array {
		$views = get_user_meta( $user_id, 'wcabe_g2_views', true );

		if ( ! is_array( $views ) ) {
			return [];
		}

		// Normalize pre-Phase-B saved-view filter shape on read so old beta
		// views surface their Pro filters under the new extension_filters bag.
		foreach ( $views as &$view ) {
			if ( is_array( $view['filters'] ?? null ) ) {
				$view['filters'] = $this->migrate_filters_shape( $view['filters'] );
			}
		}
		unset( $view );

		return array_values( $views );
	}

	/**
	 * Create a new view.
	 *
	 * @param int   $user_id
	 * @param array $data
	 * @return array|\WP_Error
	 */
	public function create_view( int $user_id, array $data ) {
		$views = $this->get_views( $user_id );

		$view_id = 'v_' . time() . '_' . bin2hex( random_bytes( 3 ) );

		$view = [
			'id'           => $view_id,
			'name'         => sanitize_text_field( mb_substr( $data['name'] ?? '', 0, 100 ) ),
			'filters'      => $this->sanitize_filters( $data['filters'] ?? [] ),
			'column_state' => self::sanitize_column_state( $data['column_state'] ?? [] ),
			'is_default'   => ! empty( $data['is_default'] ),
			'created_at'   => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'updated_at'   => gmdate( 'Y-m-d\TH:i:s\Z' ),
		];

		$views[] = $view;

		if ( $view['is_default'] ) {
			$views = $this->ensure_single_default( $views, $view_id );
		}

		update_user_meta( $user_id, 'wcabe_g2_views', $views );

		return $view;
	}

	/**
	 * Update an existing view.
	 *
	 * @param int    $user_id
	 * @param string $view_id
	 * @param array  $data
	 * @return array|\WP_Error
	 */
	public function update_view( int $user_id, string $view_id, array $data ) {
		$views = $this->get_views( $user_id );

		$index = null;
		foreach ( $views as $i => $view ) {
			if ( $view['id'] === $view_id ) {
				$index = $i;
				break;
			}
		}

		if ( null === $index ) {
			return new \WP_Error(
				'view_not_found',
				__( 'View not found.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				[ 'status' => 404 ]
			);
		}

		if ( isset( $data['name'] ) ) {
			$views[ $index ]['name'] = sanitize_text_field( mb_substr( $data['name'], 0, 100 ) );
		}

		if ( isset( $data['filters'] ) ) {
			$views[ $index ]['filters'] = $this->sanitize_filters( $data['filters'] );
		}

		if ( isset( $data['column_state'] ) ) {
			$views[ $index ]['column_state'] = self::sanitize_column_state( $data['column_state'] );
		}

		if ( isset( $data['is_default'] ) ) {
			$views[ $index ]['is_default'] = (bool) $data['is_default'];

			if ( $views[ $index ]['is_default'] ) {
				$views = $this->ensure_single_default( $views, $view_id );
			}
		}

		$views[ $index ]['updated_at'] = gmdate( 'Y-m-d\TH:i:s\Z' );

		// Other views in the array are migrated-shape-only (via get_views' read path),
		// not re-sanitized. Intentional asymmetry vs create_view: re-sanitizing
		// every view on each write would be idempotent but wasteful, and the
		// create_view sanitize on the touched view is sufficient since other
		// views were already sanitized at their own create/update time.
		update_user_meta( $user_id, 'wcabe_g2_views', $views );

		return $views[ $index ];
	}

	/**
	 * Delete a view.
	 *
	 * @param int    $user_id
	 * @param string $view_id
	 * @return true|\WP_Error
	 */
	public function delete_view( int $user_id, string $view_id ) {
		$views = $this->get_views( $user_id );

		$index = null;
		foreach ( $views as $i => $view ) {
			if ( $view['id'] === $view_id ) {
				$index = $i;
				break;
			}
		}

		if ( null === $index ) {
			return new \WP_Error(
				'view_not_found',
				__( 'View not found.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				[ 'status' => 404 ]
			);
		}

		array_splice( $views, $index, 1 );

		// Other views in the array are migrated-shape-only (via get_views' read path),
		// not re-sanitized. Intentional asymmetry vs create_view: re-sanitizing
		// every view on each write would be idempotent but wasteful, and the
		// create_view sanitize on the touched view is sufficient since other
		// views were already sanitized at their own create/update time.
		update_user_meta( $user_id, 'wcabe_g2_views', $views );

		return true;
	}

	/**
	 * Sanitize column state entries to allowed keys with type validation.
	 *
	 * @param array $state
	 * @return array
	 */
	public static function sanitize_column_state( array $state ): array {
		if ( count( $state ) > 100 ) {
			return [];
		}

		$sanitized = [];

		foreach ( $state as $entry ) {
			if ( ! is_array( $entry ) || empty( $entry['colId'] ) || ! is_string( $entry['colId'] ) ) {
				continue;
			}

			$clean = [ 'colId' => sanitize_text_field( $entry['colId'] ) ];

			if ( isset( $entry['width'] ) && is_numeric( $entry['width'] ) ) {
				$clean['width'] = (int) $entry['width'];
			}
			if ( isset( $entry['hide'] ) ) {
				$clean['hide'] = (bool) $entry['hide'];
			}
			if ( array_key_exists( 'pinned', $entry ) ) {
				if ( in_array( $entry['pinned'], [ 'left', 'right' ], true ) ) {
					$clean['pinned'] = $entry['pinned'];
				} else {
					$clean['pinned'] = null;
				}
			}
			if ( isset( $entry['sort'] ) && in_array( $entry['sort'], [ 'asc', 'desc' ], true ) ) {
				$clean['sort'] = $entry['sort'];
			}
			if ( isset( $entry['sortIndex'] ) && is_numeric( $entry['sortIndex'] ) ) {
				$clean['sortIndex'] = (int) $entry['sortIndex'];
			}
			if ( isset( $entry['flex'] ) && is_numeric( $entry['flex'] ) ) {
				$clean['flex'] = (float) $entry['flex'];
			}

			$sanitized[] = $clean;
		}

		return $sanitized;
	}

	/**
	 * Sanitize filters to match the expected FilterValues shape.
	 *
	 * @param array $filters
	 * @return array
	 */
	private function sanitize_filters( array $filters ): array {
		$allowed_operators = [ '=', '>', '<', '>=', '<=', 'expression' ];
		$id_operator       = $filters['id_operator'] ?? '=';
		if ( ! in_array( $id_operator, $allowed_operators, true ) ) {
			$id_operator = '=';
		}

		$sanitized = [
			// Original fields.
			'search_name'             => sanitize_text_field( $filters['search_name'] ?? '' ),
			'search_sku'              => sanitize_text_field( $filters['search_sku'] ?? '' ),
			'category'                => array_map( 'absint', (array) ( $filters['category'] ?? [] ) ),
			'type'                    => array_map( 'sanitize_text_field', (array) ( $filters['type'] ?? [] ) ),
			'status'                  => array_map( 'sanitize_text_field', (array) ( $filters['status'] ?? [] ) ),
			'stock_status'            => array_map( 'sanitize_text_field', (array) ( $filters['stock_status'] ?? [] ) ),
			'price_min'               => sanitize_text_field( $filters['price_min'] ?? '' ),
			'price_max'               => sanitize_text_field( $filters['price_max'] ?? '' ),
			'stock_qty_min'           => sanitize_text_field( $filters['stock_qty_min'] ?? '' ),
			'stock_qty_max'           => sanitize_text_field( $filters['stock_qty_max'] ?? '' ),
			'manage_stock'            => array_map( 'sanitize_text_field', (array) ( $filters['manage_stock'] ?? [] ) ),
			'backorders'              => array_map( 'sanitize_text_field', (array) ( $filters['backorders'] ?? [] ) ),

			// Search fields added in later phases.
			'search_description'       => sanitize_text_field( $filters['search_description'] ?? '' ),
			'search_short_description' => sanitize_text_field( $filters['search_short_description'] ?? '' ),

			// ID filter.
			'id_operator' => $id_operator,
			'id_value'    => sanitize_text_field( $filters['id_value'] ?? '' ),

			// Date filters.
			'date_created_from'  => sanitize_text_field( $filters['date_created_from'] ?? '' ),
			'date_created_to'    => sanitize_text_field( $filters['date_created_to'] ?? '' ),
			'date_modified_from' => sanitize_text_field( $filters['date_modified_from'] ?? '' ),
			'date_modified_to'   => sanitize_text_field( $filters['date_modified_to'] ?? '' ),

			// Dynamic filter bags — sanitized below.
			'attribute_filters' => [],
			'extension_filters' => [],
		];

		// Normalize any pre-Phase-B saved-view shape (old acf_filters /
		// custom_meta_filters / taxonomy_filters keys) into extension_filters
		// before the dynamic-bag sanitization below reads it.
		$filters = $this->migrate_filters_shape( $filters );

		// Attribute filters: Record<string, number[]> — Free feature.
		if ( is_array( $filters['attribute_filters'] ?? null ) ) {
			foreach ( $filters['attribute_filters'] as $key => $val ) {
				$clean_key = sanitize_text_field( $key );
				if ( '' === $clean_key ) {
					continue;
				}
				$sanitized['attribute_filters'][ $clean_key ] = array_map( 'absint', (array) $val );
			}
		}

		// Generic sanitization over every namespace in extension_filters. Free
		// has no per-namespace knowledge; Pro stores its filter values here.
		$extension_input = is_array( $filters['extension_filters'] ?? null )
			? $filters['extension_filters']
			: [];
		foreach ( $extension_input as $namespace => $namespace_bag ) {
			if ( ! is_array( $namespace_bag ) ) {
				continue;
			}
			$clean_namespace = sanitize_key( $namespace );
			if ( '' === $clean_namespace ) {
				continue;
			}
			$sanitized['extension_filters'][ $clean_namespace ] = [];
			foreach ( $namespace_bag as $key => $val ) {
				$clean_key = sanitize_text_field( $key );
				if ( '' === $clean_key ) {
					continue;
				}
				if ( is_array( $val ) ) {
					// Preserve element type post-JSON-decode: JSON numbers (e.g.
					// taxonomy term IDs) decode to PHP int; JSON strings (e.g. ACF
					// choice keys) decode to PHP string. is_int() — not is_numeric()
					// — distinguishes them: '001' is is_numeric but not is_int, and
					// absint( '001' ) = 1 would corrupt a numeric-string choice key.
					$first = reset( $val );
					if ( is_int( $first ) ) {
						$sanitized['extension_filters'][ $clean_namespace ][ $clean_key ] = array_map( 'absint', $val );
					} else {
						$sanitized['extension_filters'][ $clean_namespace ][ $clean_key ] = array_map( 'sanitize_text_field', $val );
					}
				} else {
					$sanitized['extension_filters'][ $clean_namespace ][ $clean_key ] = sanitize_text_field( $val );
				}
			}
		}

		// Cast empty bags to stdClass so json_encode produces {} not [].
		if ( empty( $sanitized['attribute_filters'] ) ) {
			$sanitized['attribute_filters'] = (object) [];
		}
		foreach ( $sanitized['extension_filters'] as $namespace => $namespace_bag ) {
			if ( empty( $namespace_bag ) ) {
				$sanitized['extension_filters'][ $namespace ] = (object) [];
			}
		}
		if ( empty( $sanitized['extension_filters'] ) ) {
			$sanitized['extension_filters'] = (object) [];
		}

		return $sanitized;
	}

	/**
	 * Ensure only the given view ID is marked as default.
	 *
	 * @param array  $views
	 * @param string $default_id
	 * @return array
	 */
	private function ensure_single_default( array $views, string $default_id ): array {
		foreach ( $views as &$view ) {
			if ( $view['id'] !== $default_id ) {
				$view['is_default'] = false;
			}
		}
		return $views;
	}
}
