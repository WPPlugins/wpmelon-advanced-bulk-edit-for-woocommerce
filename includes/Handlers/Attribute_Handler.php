<?php
/**
 * Handles reading global attribute values into product/variation data.
 *
 * Hooks into:
 * - wcabe_g2_format_product          → appends attr_pa_* values as {terms, visible, variation} objects
 * - wcabe_g2_format_variation        → appends attr_pa_* values for the variation's specific terms
 * - wcabe_g2_filter_options          → injects 'attributes' key with terms per attribute
 * - wcabe_g2_before_format_products  → primes term cache for batch efficiency
 *
 * @package WCABE_G2\Handlers
 */

namespace WCABE_G2\Handlers;

use WCABE_G2\Services\Attribute_Service;

defined( 'ABSPATH' ) || exit;

class Attribute_Handler {

	/**
	 * Term lookup maps per taxonomy.
	 * Structure: [ 'pa_color' => [ 'by_id' => [ 5 => 'Red', ... ], 'by_slug' => [ 'red' => [ 'id' => 5, 'name' => 'Red' ], ... ], 'positions' => [ 5 => 0, 6 => 1, ... ] ] ]
	 *
	 * Static so that Attribute_Save_Handler can invalidate it after creating new terms.
	 *
	 * @var array
	 */
	private static $term_maps = [];

	public function __construct() {
		add_filter( 'wcabe_g2_format_product', [ $this, 'append_attribute_fields' ], 10, 2 );
		add_filter( 'wcabe_g2_format_variation', [ $this, 'append_attribute_fields_variation' ], 10, 2 );
		add_filter( 'wcabe_g2_filter_options', [ $this, 'inject_attribute_terms' ] );
		add_action( 'wcabe_g2_before_format_products', [ $this, 'prime_attribute_cache' ] );
		// Attribute_Service memoizes lookups built from the taxonomy registry.
		add_action( 'registered_taxonomy', [ Attribute_Service::class, 'forget_taxonomy_key' ] );
		add_action( 'unregistered_taxonomy', [ Attribute_Service::class, 'forget_taxonomy_key' ] );
	}

	/**
	 * Clear the static term maps cache.
	 * Called by Attribute_Save_Handler after creating new terms.
	 */
	public static function clear_term_maps(): void {
		self::$term_maps = [];
	}

	/**
	 * Ensure term maps are populated. Lazy fallback for contexts where
	 * before_format_products doesn't fire (get_variations).
	 *
	 * batch_update() DOES fire it now, from its phase-2 formatting block — do not "clean up"
	 * that do_action on the assumption this fallback covers it.
	 */
	private function ensure_term_maps(): void {
		if ( ! empty( self::$term_maps ) ) {
			return;
		}

		$schema = Attribute_Service::get_attribute_schema();
		if ( empty( $schema ) ) {
			return;
		}

		foreach ( $schema as $attr ) {
			$taxonomy = $attr['taxonomy'];
			$orderby  = $attr['orderby'] ?? 'menu_order';
			$terms    = get_terms( [
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
			] );

			if ( is_wp_error( $terms ) ) {
				self::$term_maps[ $taxonomy ] = [ 'by_id' => [], 'by_slug' => [], 'positions' => [] ];
				continue;
			}

			$map = [ 'by_id' => [], 'by_slug' => [] ];
			foreach ( $terms as $term ) {
				$name                            = wp_specialchars_decode( $term->name );
				$map['by_id'][ $term->term_id ]  = $name;
				$map['by_slug'][ $term->slug ]   = [
					'id'   => $term->term_id,
					'name' => $name,
				];
			}

			// Sort terms and build a position map for O(1) lookups in append_attribute_fields().
			Attribute_Service::sort_terms( $terms, $orderby );

			$positions = [];
			foreach ( $terms as $index => $term ) {
				$positions[ $term->term_id ] = $index;
			}
			$map['positions'] = $positions;

			self::$term_maps[ $taxonomy ] = $map;
		}
	}

	/**
	 * Prime term cache before the per-product formatting loop.
	 *
	 * @param int[] $product_ids Array of product IDs about to be formatted.
	 */
	public function prime_attribute_cache( array $product_ids ): void {
		$schema = Attribute_Service::get_attribute_schema();
		if ( empty( $schema ) || empty( $product_ids ) ) {
			return;
		}

		// Prime WP's object term cache for all pa_* taxonomies in one call.
		update_object_term_cache( $product_ids, 'product' );

		// Build/refresh term lookup maps.
		self::$term_maps = [];
		$this->ensure_term_maps();
	}

	/**
	 * Append attribute term data to the product array.
	 *
	 * For parent products, reads $product->get_attributes() to get
	 * the WC_Product_Attribute objects, then resolves term IDs to names.
	 *
	 * @param array       $data    Product data being built.
	 * @param \WC_Product $product WooCommerce product object.
	 * @return array Modified data with attr_pa_* keys.
	 */
	public function append_attribute_fields( array $data, \WC_Product $product ): array {
		$schema = Attribute_Service::get_attribute_schema();
		if ( empty( $schema ) ) {
			return $data;
		}

		$this->ensure_term_maps();

		$attributes = $product->get_attributes();

		foreach ( $schema as $attr ) {
			$taxonomy = $attr['taxonomy'];
			$data_key = 'attr_' . $taxonomy;

			// WC keys the map by sanitize_title( name ), not the raw taxonomy (#206).
			$map_key = Attribute_Service::attribute_key( $taxonomy );

			if ( ! isset( $attributes[ $map_key ] ) || ! ( $attributes[ $map_key ] instanceof \WC_Product_Attribute ) ) {
				$data[ $data_key ] = [
					'terms'     => [],
					'visible'   => false,
					'variation' => false,
				];
				continue;
			}

			$wc_attr   = $attributes[ $map_key ];
			$term_ids  = $wc_attr->get_options();
			$terms     = [];
			$by_id     = self::$term_maps[ $taxonomy ]['by_id'] ?? [];
			$positions = self::$term_maps[ $taxonomy ]['positions'] ?? [];

			foreach ( $term_ids as $tid ) {
				if ( isset( $by_id[ $tid ] ) ) {
					$terms[] = [
						'id'   => $tid,
						'name' => $by_id[ $tid ],
					];
				}
			}

			// Sort terms to match the attribute's configured display order.
			if ( count( $terms ) > 1 && ! empty( $positions ) ) {
				usort( $terms, function ( $a, $b ) use ( $positions ) {
					$a_pos = $positions[ $a['id'] ] ?? PHP_INT_MAX;
					$b_pos = $positions[ $b['id'] ] ?? PHP_INT_MAX;
					return $a_pos - $b_pos;
				} );
			}

			$data[ $data_key ] = [
				'terms'     => $terms,
				'visible'   => $wc_attr->get_visible(),
				'variation' => $wc_attr->get_variation(),
			];
		}

		return $data;
	}

	/**
	 * Append attribute term data to the variation array.
	 *
	 * Only global (taxonomy-backed) attributes get columns via the schema.
	 * Local/custom text attributes from get_attributes() are safely ignored
	 * since they won't match any schema entry.
	 *
	 * For variations, reads $variation->get_attributes() which returns
	 * term slugs (not IDs) keyed by WooCommerce's attribute-map key —
	 * sanitize_title( taxonomy ), e.g. [ 'pa_color' => 'red' ] for ASCII
	 * but [ 'pa_%d1%86%d0%b2%d0%b5%d1%82' => 'krasnyj' ] for `pa_цвет` —
	 * see Attribute_Service::attribute_key() (#206). An empty slug
	 * means "Any" — the variation applies to all terms of that attribute.
	 *
	 * @param array                   $data      Variation data being built.
	 * @param \WC_Product_Variation   $variation WooCommerce variation object.
	 * @return array Modified data with attr_pa_* keys.
	 */
	public function append_attribute_fields_variation( array $data, \WC_Product_Variation $variation ): array {
		$schema = Attribute_Service::get_attribute_schema();
		if ( empty( $schema ) ) {
			return $data;
		}

		$this->ensure_term_maps();

		$var_attrs = $variation->get_attributes();

		foreach ( $schema as $attr ) {
			$taxonomy = $attr['taxonomy'];
			$data_key = 'attr_' . $taxonomy;
			$slug     = $var_attrs[ Attribute_Service::attribute_key( $taxonomy ) ] ?? '';

			if ( '' === $slug ) {
				// "Any" — variation doesn't specify this attribute.
				$data[ $data_key ] = [
					'terms'     => [],
					'visible'   => false,
					'variation' => false,
				];
				continue;
			}

			$term_info = self::$term_maps[ $taxonomy ]['by_slug'][ $slug ] ?? null;
			$data[ $data_key ] = [
				'terms'     => $term_info ? [ $term_info ] : [],
				'visible'   => false,
				'variation' => false,
			];
		}

		return $data;
	}

	/**
	 * Inject attribute terms into the filter options response.
	 * Adds an 'attributes' key with terms per discovered attribute.
	 *
	 * @param array $options Current filter options.
	 * @return array Modified options with 'attributes' key.
	 */
	public function inject_attribute_terms( array $options ): array {
		$schema = Attribute_Service::get_attribute_schema();
		if ( empty( $schema ) ) {
			return $options;
		}

		$attributes = [];

		foreach ( $schema as $attr ) {
			$attributes[ $attr['taxonomy'] ] = Attribute_Service::get_attribute_terms( $attr['taxonomy'], $attr['orderby'] );
		}

		$options['attributes'] = $attributes;

		return $options;
	}
}
