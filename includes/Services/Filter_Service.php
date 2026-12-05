<?php
/**
 * Filter service — provides filter options and builds filter queries.
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\Services;

use WCABE_G2\Helpers\Product_Helper;

defined( 'ABSPATH' ) || exit;

class Filter_Service {

	/**
	 * Fold a raw `shipping_class` REST param into a filters array.
	 *
	 * Shared by Products_Controller and Export_Controller so the two request
	 * paths cannot drift — a filter honoured by the grid but dropped by export
	 * is the classic failure here.
	 *
	 * Junk semantics: sanitize_title() maps '!!!' to '', so a naive array_map
	 * would yield [''] — a filter that looks active and matches nothing in a way
	 * nobody can see. Empties are dropped; if the param was PRESENT but nothing
	 * valid survived, the match-none flag is raised instead of leaving the filter
	 * absent (which would silently return the entire catalog).
	 *
	 * The filter callback checks strict '' equality, not array_filter()'s default
	 * truthiness — sanitize_title() can legally produce the string '0' (WP will
	 * generate that slug for a term named e.g. "0" or "0 items"), and a bare
	 * array_filter() call treats '0' as falsy and drops it same as a real empty.
	 *
	 * @param mixed $raw     Raw request param (comma-separated slugs).
	 * @param array $filters Filters array to extend.
	 * @return array The filters array.
	 */
	public static function apply_shipping_class_param( $raw, array $filters ): array {
		return self::apply_token_list_param( $raw, $filters, 'shipping_class', 'sanitize_title' );
	}

	/**
	 * Fold a raw `tax_status` REST param into a filters array (#394).
	 *
	 * Same junk semantics as apply_shipping_class_param(): a param that is
	 * present but leaves no token raises `tax_status_match_none`, so a filter
	 * that cannot be read never widens a page, an export or a bulk job to the
	 * whole catalogue. Tokens are lowercased (WooCommerce lowercases the stored
	 * value it reads); an unknown token is kept and simply matches nothing.
	 *
	 * @param mixed $raw     Raw request param (comma-separated statuses).
	 * @param array $filters Filters array to extend.
	 * @return array The filters array.
	 */
	public static function apply_tax_status_param( $raw, array $filters ): array {
		return self::apply_token_list_param(
			$raw,
			$filters,
			'tax_status',
			static fn( string $token ): string => strtolower( sanitize_text_field( $token ) )
		);
	}

	/**
	 * Fold a raw `tax_class` REST param into a filters array (#394).
	 *
	 * Tokens: 'standard' (Standard), 'parent' (Same as parent) or a tax class
	 * slug, each through sanitize_title() — the slug vocabulary WooCommerce
	 * stores (percent-encoded for non-Latin names, which sanitize_text_field()
	 * would strip). Junk-only input raises `tax_class_match_none`.
	 *
	 * @param mixed $raw     Raw request param (comma-separated tokens).
	 * @param array $filters Filters array to extend.
	 * @return array The filters array.
	 */
	public static function apply_tax_class_param( $raw, array $filters ): array {
		return self::apply_token_list_param( $raw, $filters, 'tax_class', 'sanitize_title' );
	}

	/**
	 * The shared comma-separated list parse behind the param folders above.
	 *
	 * @param mixed    $raw      Raw request param.
	 * @param array    $filters  Filters array to extend.
	 * @param string   $key      Filter key; the match-none flag is `{$key}_match_none`.
	 * @param callable $sanitize Per-token sanitizer returning a string.
	 * @return array The filters array.
	 */
	private static function apply_token_list_param( $raw, array $filters, string $key, callable $sanitize ): array {
		if ( null === $raw || '' === $raw ) {
			return $filters;
		}

		$tokens = array_values(
			array_filter(
				array_map( static fn( string $token ): string => (string) $sanitize( $token ), explode( ',', (string) $raw ) ),
				static fn( string $token ): bool => '' !== $token
			)
		);

		if ( empty( $tokens ) ) {
			$filters[ $key . '_match_none' ] = true;
			return $filters;
		}

		$filters[ $key ] = $tokens;
		return $filters;
	}

	/**
	 * Get all available filter options.
	 *
	 * @return array
	 */
	public function get_filter_options(): array {
		$options = [
			'categories'     => $this->get_category_tree(),
			'tags'           => $this->get_tags(),
			'types'          => $this->get_product_type_options(),
			'statuses'       => [ 'publish', 'draft', 'pending', 'private' ],
			// WooCommerce's own list, custom statuses included (#426).
			'stock_statuses' => Product_Helper::get_stock_status_keys(),
			// Same list the grid editor gets via window.wcabeG2, from one cached
			// source, so the filter and the column can never disagree on the
			// vocabulary. Deliberately no count — see get_shipping_class_terms().
			'shipping_classes' => Product_Helper::get_shipping_class_terms(),
		];

		return apply_filters( 'wcabe_g2_filter_options', $options );
	}

	/**
	 * Product type filter options — the WooCommerce natives first, then every
	 * third-party registered type (e.g. 'bundle'), as value/label pairs (#137).
	 * Labels come from wc_get_product_types() so third-party types show their
	 * plugin-provided name; the frontend overrides the four native labels with
	 * its own short translations.
	 *
	 * @return array Array of [ 'value' => slug, 'label' => label ].
	 */
	private function get_product_type_options(): array {
		$registered = wc_get_product_types();
		$options    = [];

		foreach ( [ 'simple', 'variable', 'grouped', 'external' ] as $slug ) {
			$options[] = [
				'value' => $slug,
				'label' => (string) ( $registered[ $slug ] ?? ucfirst( $slug ) ),
			];
			unset( $registered[ $slug ] );
		}

		foreach ( $registered as $slug => $label ) {
			$options[] = [
				'value' => (string) $slug,
				'label' => (string) $label,
			];
		}

		return $options;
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
