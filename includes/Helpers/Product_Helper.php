<?php
/**
 * Product formatting helpers.
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\Helpers;

defined( 'ABSPATH' ) || exit;

class Product_Helper {

	/**
	 * Format a WC_Product into a flat array for the grid.
	 *
	 * @param \WC_Product $product
	 * @return array
	 */
	public static function format_product( \WC_Product $product ): array {
		$image_id = $product->get_image_id();
		$thumbnail_url = $image_id
			? wp_get_attachment_image_url( $image_id, 'thumbnail' )
			: '';

		$variation_count = 0;
		if ( $product->is_type( 'variable' ) ) {
			$variation_count = count( $product->get_children() );
		}

		$product_id = $product->get_id();

		// Categories.
		$categories = self::resolve_term_names( $product->get_category_ids(), 'product_cat' );

		// Tags.
		$tags = self::resolve_term_names( $product->get_tag_ids(), 'product_tag' );

		// Sale dates — not on variable parents.
		$date_on_sale_from = '';
		$date_on_sale_to   = '';
		if ( ! $product->is_type( 'variable' ) ) {
			$from = $product->get_date_on_sale_from();
			$to   = $product->get_date_on_sale_to();
			$date_on_sale_from = $from ? $from->date( 'Y-m-d' ) : '';
			$date_on_sale_to   = $to ? $to->date( 'Y-m-d' ) : '';
		}

		$gallery_ids  = $product->get_gallery_image_ids();
		$gallery_urls = [];
		if ( ! empty( $gallery_ids ) ) {
			foreach ( $gallery_ids as $gid ) {
				$url           = wp_get_attachment_image_url( (int) $gid, 'thumbnail' );
				$gallery_urls[] = $url ?: '';
			}
		}

		$data = [
			'id'                     => $product_id,
			'name'                   => wp_specialchars_decode( $product->get_name() ),
			'slug'                   => $product->get_slug(),
			'sku'                    => $product->get_sku(),
			'type'                   => $product->get_type(),
			'status'                 => $product->get_status(),
			'regular_price'          => $product->get_regular_price(),
			'sale_price'             => $product->get_sale_price(),
			'stock_quantity'         => $product->get_stock_quantity(),
			'stock_status'           => $product->get_stock_status(),
			'catalog_visibility'     => $product->get_catalog_visibility(),
			'manage_stock'           => (bool) $product->get_manage_stock(),
			'image_id'               => (int) $image_id,
			'thumbnail_url'          => $thumbnail_url ?: '',
			'permalink'              => get_permalink( $product_id ),
			'gallery_image_ids'      => array_map( 'intval', $gallery_ids ),
			'gallery_thumbnail_urls' => $gallery_urls,
			'variation_count'        => $variation_count,
			'categories'             => $categories,
			'tags'                   => $tags,
			'description'            => $product->get_description(),
			'short_description'      => $product->get_short_description(),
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
		];

		return apply_filters( 'wcabe_g2_format_product', $data, $product );
	}

	/**
	 * Resolve term IDs to [ id, name ] arrays via a single get_terms query.
	 *
	 * @param int[]  $term_ids
	 * @param string $taxonomy
	 * @return array Array of [ 'id' => int, 'name' => string ].
	 */
	private static function resolve_term_names( array $term_ids, string $taxonomy ): array {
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

		// Build variation display name.
		// WC stores just the parent title in post_title for variations, so we
		// append attribute values ourselves. If a custom title has been set on
		// the variation that differs from the parent, respect it.
		$parent_title    = get_the_title( $variation->get_parent_id() );
		$variation_title = $variation->get_title();

		if ( '' !== $variation_title && $variation_title !== $parent_title ) {
			$name = $variation_title;
		} else {
			$attrs = $variation->get_attributes();
			ksort( $attrs );
			$term_names = [];
			foreach ( $attrs as $taxonomy => $slug ) {
				if ( '' === $slug ) {
					continue; // Skip "Any" attributes.
				}
				$term = get_term_by( 'slug', $slug, $taxonomy );
				if ( $term && ! is_wp_error( $term ) ) {
					$term_names[] = $term->name;
				} else {
					$term_names[] = $slug;
				}
			}
			$name = $parent_title;
			if ( ! empty( $term_names ) ) {
				$name .= ' – ' . implode( ', ', $term_names );
			}
		}

		$data = [
			'id'                     => $variation->get_id(),
			'parent_id'              => $variation->get_parent_id(),
			'name'                   => wp_specialchars_decode( $name ),
			'slug'                   => $variation->get_slug(),
			'sku'                    => $variation->get_sku(),
			'type'                   => 'variation',
			'status'                 => $variation->get_status(),
			'regular_price'          => $variation->get_regular_price(),
			'sale_price'             => $variation->get_sale_price(),
			'stock_quantity'         => $variation->get_stock_quantity(),
			'stock_status'           => $variation->get_stock_status(),
			'catalog_visibility'     => $variation->get_catalog_visibility(),
			'manage_stock'           => (bool) $variation->get_manage_stock( 'edit' ),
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
		];

		return apply_filters( 'wcabe_g2_format_variation', $data, $variation );
	}
}
