<?php
/**
 * Term lookup helper utilities.
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\Helpers;

defined( 'ABSPATH' ) || exit;

class Term_Helper {

	/**
	 * Find an existing term by name, scoped to a parent on hierarchical
	 * taxonomies.
	 *
	 * A plain name-only lookup (`get_term_by( 'name', ... )`) silently reused
	 * a same-named term under a DIFFERENT parent — e.g. picking "Accessories"
	 * under parent B would find and reuse "Accessories" under parent A (or at
	 * root), rather than creating a new term under B as the caller intended.
	 * For hierarchical taxonomies this scopes the lookup to the requested
	 * parent via `WP_Term_Query`'s `name` arg (an exact match), so
	 * "Accessories" under B is found only under B and root "Accessories" only
	 * at root ($parent === 0). Flat taxonomies (tags) have no parent concept,
	 * so they keep the original name-only lookup behaviour.
	 *
	 * @return int Term id, or 0 when no matching term exists.
	 */
	public static function find_existing_term( string $name, string $taxonomy, int $parent ): int {
		if ( is_taxonomy_hierarchical( $taxonomy ) ) {
			$terms = get_terms(
				[
					'taxonomy'   => $taxonomy,
					'name'       => $name,
					'parent'     => $parent,
					'hide_empty' => false,
					'fields'     => 'ids',
					'number'     => 1,
				]
			);

			if ( is_wp_error( $terms ) || empty( $terms ) ) {
				return 0;
			}

			return (int) $terms[0];
		}

		$term = get_term_by( 'name', $name, $taxonomy );
		if ( ! $term || is_wp_error( $term ) ) {
			return 0;
		}

		return (int) $term->term_id;
	}
}
