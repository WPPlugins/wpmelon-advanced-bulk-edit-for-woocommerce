<?php
/**
 * Attribute discovery and term resolution service.
 *
 * @package WCABE_G2\Services
 */

namespace WCABE_G2\Services;

defined( 'ABSPATH' ) || exit;

class Attribute_Service {

	/**
	 * Request-level cache for schema.
	 *
	 * @var array|null
	 */
	private static $schema_cache = null;

	// TODO: Custom per-product text attributes (non-taxonomy) are not supported.
	// Global taxonomy-backed attributes only. Per-product attributes are a different
	// data model (no shared terms, no taxonomy) and will be handled in a later phase.

	/**
	 * Get schema for all global product attributes.
	 *
	 * Returns every attribute registered via WooCommerce > Attributes admin.
	 * No settings/enable step — all discovered attributes are included.
	 *
	 * @return array Array of [ 'slug' => 'color', 'label' => 'Color', 'taxonomy' => 'pa_color', 'hierarchical' => false, 'orderby' => 'menu_order' ].
	 */
	public static function get_attribute_schema(): array {
		if ( self::$schema_cache !== null ) {
			return self::$schema_cache;
		}

		$attribute_taxonomies = wc_get_attribute_taxonomies();
		if ( empty( $attribute_taxonomies ) ) {
			self::$schema_cache = [];
			return [];
		}

		$result = [];

		foreach ( $attribute_taxonomies as $attr ) {
			$taxonomy = wc_attribute_taxonomy_name( $attr->attribute_name );
			$tax_obj  = get_taxonomy( $taxonomy );

			$result[] = [
				'slug'         => $attr->attribute_name,
				'label'        => $attr->attribute_label ?: $attr->attribute_name,
				'taxonomy'     => $taxonomy,
				'hierarchical' => $tax_obj ? (bool) $tax_obj->hierarchical : false,
				'orderby'      => $attr->attribute_orderby ?: 'menu_order',
			];
		}

		// Sort by label for consistent column ordering.
		usort( $result, function ( $a, $b ) {
			return strcasecmp( $a['label'], $b['label'] );
		} );

		self::$schema_cache = $result;
		return $result;
	}

	/**
	 * Sort WP_Term objects according to an attribute's orderby setting.
	 * Handles its own term meta cache priming for menu_order mode.
	 *
	 * @param \WP_Term[] $terms   Array of WP_Term objects (sorted in place).
	 * @param string     $orderby Sort mode: 'name', 'name_num', 'id', or 'menu_order'.
	 */
	public static function sort_terms( array &$terms, string $orderby ): void {
		if ( 'menu_order' === $orderby ) {
			$term_ids = wp_list_pluck( $terms, 'term_id' );
			update_termmeta_cache( $term_ids );

			usort( $terms, function ( $a, $b ) {
				$a_order = (int) get_term_meta( $a->term_id, 'order', true );
				$b_order = (int) get_term_meta( $b->term_id, 'order', true );
				if ( $a_order === $b_order ) {
					return $a->term_id - $b->term_id;
				}
				return $a_order - $b_order;
			} );
		} elseif ( 'name_num' === $orderby ) {
			usort( $terms, function ( $a, $b ) {
				return strnatcasecmp( $a->name, $b->name );
			} );
		} elseif ( 'id' === $orderby ) {
			usort( $terms, function ( $a, $b ) {
				return $a->term_id - $b->term_id;
			} );
		} else {
			// Default: 'name' — alphabetical.
			usort( $terms, function ( $a, $b ) {
				return strcasecmp( $a->name, $b->name );
			} );
		}
	}

	/**
	 * Get terms for an attribute taxonomy.
	 *
	 * @param string $taxonomy Full taxonomy slug, e.g. 'pa_color'.
	 * @param string $orderby  Sort mode: 'name', 'id', 'menu_order', or 'name_num'.
	 * @return array Array of [ 'id' => int, 'name' => string, 'count' => int ].
	 */
	public static function get_attribute_terms( string $taxonomy, string $orderby = 'name' ): array {
		$get_terms_orderby = 'name';
		if ( 'id' === $orderby ) {
			$get_terms_orderby = 'term_id';
		}

		$terms = get_terms( [
			'taxonomy'   => $taxonomy,
			'hide_empty' => false,
			'orderby'    => $get_terms_orderby,
			'order'      => 'ASC',
		] );

		if ( is_wp_error( $terms ) ) {
			return [];
		}

		self::sort_terms( $terms, $orderby );

		$result = [];
		foreach ( $terms as $term ) {
			$result[] = [
				'id'    => $term->term_id,
				'name'  => wp_specialchars_decode( $term->name ),
				'count' => $term->count,
			];
		}

		return $result;
	}

	/**
	 * Clear the request-level schema cache (for testing).
	 */
	public static function clear_cache(): void {
		self::$schema_cache = null;
	}
}
