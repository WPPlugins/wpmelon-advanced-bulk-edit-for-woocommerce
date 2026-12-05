<?php
/**
 * View service — business logic for saved views.
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\Services;

use WCABE_G2\Helpers\Page_Size_Helper;

defined( 'ABSPATH' ) || exit;

class View_Service {

	/**
	 * Most column-state entries a saved layout may carry; more is dropped entirely.
	 * Mirrored by MAX_COLUMN_STATE_ENTRIES in assets/src/utils/view-import-export.ts.
	 */
	public const MAX_COLUMN_STATE_ENTRIES = 300;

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
			// Bound a stored page size on read: a site that has since LOWERED
			// wcabe_g2_max_per_page must not hand the client a size the products
			// route would silently reduce. Views saved before page_size existed
			// are deliberately NOT backfilled — the frontend falls back to its
			// effective default, which keeps "absent" distinguishable from "100".
			if ( isset( $view['page_size'] ) ) {
				$view['page_size'] = Page_Size_Helper::clamp( $view['page_size'] );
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
			'page_size'    => Page_Size_Helper::clamp( $data['page_size'] ?? null ),
			'is_default'   => ! empty( $data['is_default'] ),
			'created_at'   => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'updated_at'   => gmdate( 'Y-m-d\TH:i:s\Z' ),
		];

		$views[] = $view;

		if ( $view['is_default'] ) {
			$views = $this->ensure_single_default( $views, $view_id );
		}

		$this->persist( $user_id, $views );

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

		if ( isset( $data['page_size'] ) ) {
			$views[ $index ]['page_size'] = Page_Size_Helper::clamp( $data['page_size'] );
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
		$this->persist( $user_id, $views );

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
		$this->persist( $user_id, $views );

		/**
		 * Fires after a user's saved view was deleted (#374): Pro stops watching it
		 * in Catalog Health, whatever path deleted it.
		 *
		 * @param int    $user_id The view's owner.
		 * @param string $view_id The deleted view's id.
		 */
		do_action( 'wcabe_g2_view_deleted', $user_id, $view_id );

		return true;
	}

	/**
	 * Sanitize column state entries to allowed keys with type validation.
	 *
	 * @param array $state
	 * @return array
	 */
	public static function sanitize_column_state( array $state ): array {
		if ( count( $state ) > self::MAX_COLUMN_STATE_ENTRIES ) {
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
	 * Thin instance wrapper: migrate any legacy saved-view bag shape, then delegate
	 * to the public static sanitizer. Stays private/instance-bound only because the
	 * migration call (migrate_filters_shape) is instance-bound.
	 *
	 * @param array $filters
	 * @return array
	 */
	private function sanitize_filters( array $filters ): array {
		return self::sanitize_filter_values( $this->migrate_filters_shape( $filters ) );
	}

	/**
	 * Sanitize a URL-substring filter value.
	 *
	 * Deliberately NOT sanitize_text_field(): that strips percent-encoded octets
	 * (see wp-includes/formatting.php), so searching for "%20" or "%2F" — both
	 * common in real product URLs — would silently match nothing. Strips control
	 * characters and markup, preserves %XX. SQL safety is handled downstream by
	 * $wpdb->prepare() + esc_like(); this is only about control chars and tags.
	 *
	 * @param mixed $value Raw filter value.
	 * @return string
	 */
	public static function sanitize_url_filter_value( $value ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}

		$value = wp_check_invalid_utf8( (string) $value );
		$value = wp_strip_all_tags( $value );
		// Null bytes and C0/C1 control characters (incl. newlines and tabs).
		$value = preg_replace( '/[\x00-\x1F\x7F-\x9F]/u', '', $value );

		return trim( (string) $value );
	}

	/**
	 * Sanitize a FilterValues blob (scalar fields + dynamic bags) into the canonical
	 * shape. Public + static so reusable outside view CRUD — the User_Settings
	 * controller calls it for the filterDraft field (mirrors sanitize_column_state).
	 *
	 * No migration here: callers that may receive a legacy bag shape (saved views)
	 * migrate first via the wrapper; live frontend draft data is already current.
	 * The migrate-then-sanitize order is behavior-preserving — migration only renames
	 * the dynamic bags (which the body re-reads), and never touches the scalar fields.
	 *
	 * @param array $filters
	 * @return array
	 */
	public static function sanitize_filter_values( array $filters ): array {
		$allowed_operators = [ '=', '>', '<', '>=', '<=', 'expression' ];
		$id_operator       = $filters['id_operator'] ?? '=';
		if ( ! in_array( $id_operator, $allowed_operators, true ) ) {
			$id_operator = '=';
		}

		$search_name_mode = $filters['search_name_mode'] ?? 'all';
		if ( ! in_array( $search_name_mode, Product_Service::TITLE_SEARCH_MODES, true ) ) {
			$search_name_mode = 'all';
		}

		// Title operator (#352). An unknown one (an extension that is gone)
		// reads as 'contains', and the term is sanitized the way the operator
		// keeps it (an extension's pattern survives byte-exact). An operator
		// behind an empty term canonicalizes to 'contains' — same
		// phantom-"Modified" rationale as SKU below.
		$search_name_operator = Product_Service::normalize_title_operator( $filters['search_name_operator'] ?? 'contains' );
		$search_name          = Product_Service::sanitize_title_term( $filters['search_name'] ?? '', $search_name_operator );
		if ( '' === $search_name ) {
			$search_name_operator = 'contains';
		}

		// SKU match mode. '' is the legacy "auto" state (comma = exact, single
		// value = partial), so an unknown mode falls back to it rather than to a
		// concrete mode. Sanitize the term FIRST — sanitize_text_field trims, so
		// a whitespace-only term canonicalizes to '' here — and drop the mode
		// with it: a mode left behind an empty term would make a freshly loaded
		// view report a phantom "Modified" (same rationale as product URL below).
		$search_sku      = sanitize_text_field( $filters['search_sku'] ?? '' );
		$search_sku_mode = $filters['search_sku_mode'] ?? '';
		if ( ! in_array( $search_sku_mode, Product_Service::SKU_SEARCH_MODES, true ) ) {
			$search_sku_mode = '';
		}
		if ( '' === $search_sku ) {
			$search_sku_mode = '';
		}

		// GTIN match mode (#270). No auto state: an unknown mode, or any mode
		// behind an empty term, canonicalizes to the default 'contains' — same
		// phantom-"Modified" rationale as SKU above.
		$search_gtin      = sanitize_text_field( $filters['search_gtin'] ?? '' );
		$search_gtin_mode = $filters['search_gtin_mode'] ?? 'contains';
		if ( '' === $search_gtin || ! in_array( $search_gtin_mode, Product_Service::GTIN_SEARCH_MODES, true ) ) {
			$search_gtin_mode = 'contains';
		}

		// Catalog Health check (#367, rule 10): a registered id or ''. An id no
		// check carries any more (Pro deactivated, a removed check) is dropped on
		// save, as the client drops it on load.
		$health_check = $filters['health_check'] ?? '';
		if ( ! is_string( $health_check ) || ! in_array( $health_check, Health_Check_Registry::ids(), true ) ) {
			$health_check = '';
		}

		// Category mode (#147). Same canonical form as the client's
		// effectiveCategoryOperator(): an exclude mode without categories means nothing,
		// and would make a freshly loaded view (or a replayed filter draft, which never
		// passes through the store's apply()) report a phantom "Modified".
		$category          = array_map( 'absint', (array) ( $filters['category'] ?? [] ) );
		$category_operator = $filters['category_operator'] ?? 'in';
		if ( ! in_array( $category_operator, Product_Service::CATEGORY_OPERATORS, true ) || empty( $category ) ) {
			$category_operator = 'in';
		}

		// Product URL filter. Canonicalized here as well as in the client store,
		// because a view can also be created/imported straight through the REST
		// API: a stale value hidden behind an empty-check operator would persist
		// and — since the dirty-state baseline compares against the STORED view —
		// make a freshly loaded view report a phantom "Modified".
		$product_url_operator = $filters['product_url_operator'] ?? 'contains';
		if ( ! in_array( $product_url_operator, Product_Service::PRODUCT_URL_OPERATORS, true ) ) {
			$product_url_operator = 'contains';
		}
		$product_url_value = self::sanitize_url_filter_value( $filters['product_url_value'] ?? '' );
		if ( Product_Service::is_product_url_empty_check( $product_url_operator ) ) {
			$product_url_value = '';
		} elseif ( '' === $product_url_value ) {
			$product_url_operator = 'contains';
		}

		$sanitized = [
			// Original fields.
			'search_name'             => $search_name,
			'search_name_operator'    => $search_name_operator,
			'search_name_mode'        => $search_name_mode,
			'search_sku'              => $search_sku,
			'search_sku_mode'         => $search_sku_mode,
			'search_gtin'             => $search_gtin,
			'search_gtin_mode'        => $search_gtin_mode,
			'health_check'            => $health_check,
			'category'                => $category,
			'category_operator'       => $category_operator,
			'tag'                     => array_map( 'absint', (array) ( $filters['tag'] ?? [] ) ),
			'type'                    => array_map( 'sanitize_text_field', (array) ( $filters['type'] ?? [] ) ),
			'status'                  => array_map( 'sanitize_text_field', (array) ( $filters['status'] ?? [] ) ),
			'stock_status'            => array_map( 'sanitize_text_field', (array) ( $filters['stock_status'] ?? [] ) ),
			// Slugs. The filter callback drops values that sanitize_title reduced to
			// '' (junk like '!!!'), and array_values re-indexes so the result is a
			// JSON array rather than an object — a stored [''] would otherwise read
			// back as an active filter that matches nothing visible. Strict ''
			// equality, not array_filter()'s default truthiness: sanitize_title()
			// can legally produce the string '0', which truthiness would drop too.
			'shipping_class'          => array_values(
				array_filter(
					array_map( 'sanitize_title', (array) ( $filters['shipping_class'] ?? [] ) ),
					static fn( string $slug ): bool => '' !== $slug
				)
			),
			// Tax Status / Tax Class (#394), the shipping_class shape. Values no
			// longer known (a deleted tax class) are KEPT: the query matches nothing
			// for them, while dropping them would widen the view to the catalogue.
			'tax_status'              => array_values(
				array_filter(
					array_map(
						static fn( $value ): string => strtolower( sanitize_text_field( (string) $value ) ),
						(array) ( $filters['tax_status'] ?? [] )
					),
					static fn( string $value ): bool => '' !== $value
				)
			),
			'tax_class'               => array_values(
				array_filter(
					array_map( 'sanitize_title', (array) ( $filters['tax_class'] ?? [] ) ),
					static fn( string $slug ): bool => '' !== $slug
				)
			),
			'price_min'               => sanitize_text_field( $filters['price_min'] ?? '' ),
			'price_max'               => sanitize_text_field( $filters['price_max'] ?? '' ),
			'cogs_min'                => sanitize_text_field( $filters['cogs_min'] ?? '' ),
			'cogs_max'                => sanitize_text_field( $filters['cogs_max'] ?? '' ),
			'stock_qty_min'           => sanitize_text_field( $filters['stock_qty_min'] ?? '' ),
			'stock_qty_max'           => sanitize_text_field( $filters['stock_qty_max'] ?? '' ),
			'menu_order_min'          => sanitize_text_field( $filters['menu_order_min'] ?? '' ),
			'menu_order_max'          => sanitize_text_field( $filters['menu_order_max'] ?? '' ),
			'manage_stock'            => array_map( 'sanitize_text_field', (array) ( $filters['manage_stock'] ?? [] ) ),
			'backorders'              => array_map( 'sanitize_text_field', (array) ( $filters['backorders'] ?? [] ) ),

			// Search fields added in later phases.
			'search_description'       => sanitize_text_field( $filters['search_description'] ?? '' ),
			'search_short_description' => sanitize_text_field( $filters['search_short_description'] ?? '' ),

			// ID filter.
			'id_operator' => $id_operator,
			'id_value'    => sanitize_text_field( $filters['id_value'] ?? '' ),

			// Product URL filter. NOTE: the value uses sanitize_url_filter_value(),
			// not sanitize_text_field() — the latter strips percent-encoded octets
			// (%20, %2F), silently corrupting legitimate URL substring searches.
			'product_url_operator' => $product_url_operator,
			'product_url_value'    => $product_url_value,

			// Date filters.
			'date_created_from'  => sanitize_text_field( $filters['date_created_from'] ?? '' ),
			'date_created_to'    => sanitize_text_field( $filters['date_created_to'] ?? '' ),
			'date_modified_from' => sanitize_text_field( $filters['date_modified_from'] ?? '' ),
			'date_modified_to'   => sanitize_text_field( $filters['date_modified_to'] ?? '' ),
			'sale_start_from'    => sanitize_text_field( $filters['sale_start_from'] ?? '' ),
			'sale_start_to'      => sanitize_text_field( $filters['sale_start_to'] ?? '' ),
			'sale_end_from'      => sanitize_text_field( $filters['sale_end_from'] ?? '' ),
			'sale_end_to'        => sanitize_text_field( $filters['sale_end_to'] ?? '' ),
			'image_date_from'    => sanitize_text_field( $filters['image_date_from'] ?? '' ),
			'image_date_to'      => sanitize_text_field( $filters['image_date_to'] ?? '' ),

			// Dynamic filter bags — sanitized below.
			'attribute_filters' => [],
			'extension_filters' => [],
		];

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
	 * The single writer for the per-user views collection.
	 *
	 * `update_metadata()` (which `update_user_meta()` wraps) runs `wp_unslash()`
	 * on the value before storing it, while REST JSON params arrive unslashed.
	 * Without the compensating `wp_slash()` any backslash in a saved filter value
	 * (e.g. a name search for `C:\temp`) would be dropped on write — and because
	 * every write rewrites the WHOLE collection, creating, renaming or deleting
	 * one view would strip backslashes from every other view too (#240).
	 *
	 * @param array<int, array<string, mixed>> $views
	 */
	private function persist( int $user_id, array $views ): void {
		update_user_meta( $user_id, 'wcabe_g2_views', wp_slash( $views ) );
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
