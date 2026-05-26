<?php
/**
 * Filter service — provides filter options and builds filter queries.
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\Services;

defined( 'ABSPATH' ) || exit;

class Filter_Service {

	/**
	 * Get all available filter options.
	 *
	 * @return array
	 */
	public function get_filter_options(): array {
		$options = [
			'categories'     => $this->get_category_tree(),
			'tags'           => $this->get_tags(),
			'types'          => [ 'simple', 'variable', 'grouped', 'external' ],
			'statuses'       => [ 'publish', 'draft', 'pending', 'private' ],
			'stock_statuses' => [ 'instock', 'outofstock', 'onbackorder' ],
		];

		return apply_filters( 'wcabe_g2_filter_options', $options );
	}

	/**
	 * Get product category tree as flat list with parent references.
	 *
	 * @return array Array of [ 'id', 'name', 'parent', 'count' ].
	 */
	private function get_category_tree(): array {
		$terms = get_terms( [
			'taxonomy'   => 'product_cat',
			'hide_empty' => false,
			'orderby'    => 'name',
			'order'      => 'ASC',
		] );

		if ( is_wp_error( $terms ) ) {
			return [];
		}

		$categories = [];
		foreach ( $terms as $term ) {
			$categories[] = [
				'id'     => $term->term_id,
				'name'   => wp_specialchars_decode( $term->name ),
				'parent' => $term->parent,
				'count'  => $term->count,
			];
		}

		return $categories;
	}

	/**
	 * Get product tags as flat list.
	 *
	 * @return array Array of [ 'id', 'name', 'count' ].
	 */
	private function get_tags(): array {
		$terms = get_terms( [
			'taxonomy'   => 'product_tag',
			'hide_empty' => false,
			'orderby'    => 'name',
			'order'      => 'ASC',
		] );

		if ( is_wp_error( $terms ) ) {
			return [];
		}

		$tags = [];
		foreach ( $terms as $term ) {
			$tags[] = [
				'id'    => $term->term_id,
				'name'  => wp_specialchars_decode( $term->name ),
				'count' => $term->count,
			];
		}

		return $tags;
	}
}
