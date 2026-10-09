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

	/**
	 * Request-level memo for attribute_key(), raw taxonomy => map key.
	 *
	 * @var array<string, string>
	 */
	private static $attribute_keys = [];

	/**
	 * Request-level memo for taxonomy_for_key(), attribute-map key => registered
	 * pa_* taxonomy name. Null until first needed; forget_taxonomy_key() drops it
	 * whenever a pa_* taxonomy is (un)registered.
	 *
	 * @var array<string, string>|null
	 */
	private static $taxonomies_by_key = null;

	/**
	 * Request-level memo for attribute_registry_hazards(). Null until first needed;
	 * dropped by clear_cache() and forget_taxonomy_key().
	 *
	 * @var array{unsafe: array<string, string>, unregistered: string[]}|null
	 */
	private static $registry_hazards = null;

	// TODO: Custom per-product text attributes (non-taxonomy) are not supported.
	// Global taxonomy-backed attributes only. Per-product attributes are a different
	// data model (no shared terms, no taxonomy) and will be handled in a later phase.

	/**
	 * Get schema for all global product attributes.
	 *
	 * Returns every attribute registered via WooCommerce > Attributes admin.
	 * No settings/enable step — all discovered attributes are included, except
	 * ones WooCommerce cannot currently round-trip (unregistered, or flagged by
	 * attribute_registry_hazards()): a column for those would feed edits into a
	 * save that converts or drops them. In a normal setup nothing is excluded.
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

		$unsafe = self::attribute_registry_hazards()['unsafe'];
		$result = [];

		foreach ( $attribute_taxonomies as $attr ) {
			// The stored-slug name — what products store. Equal to
			// wc_attribute_taxonomy_name() whenever the row is not unsafe.
			$taxonomy = 'pa_' . $attr->attribute_name;
			if ( ! taxonomy_exists( $taxonomy ) || isset( $unsafe[ $taxonomy ] ) ) {
				continue;
			}
			$tax_obj = get_taxonomy( $taxonomy );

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
	 * The key WooCommerce uses for a taxonomy attribute inside a product's
	 * attribute map.
	 *
	 * `WC_Product::set_attributes()` keys a parent's `WC_Product_Attribute` objects
	 * by `sanitize_title( $attribute->get_name() )`, and
	 * `wc_get_product_variation_attributes()` derives a variation's
	 * `taxonomy => slug` key from that same parent key. For an ASCII name
	 * (`pa_color`) this is the identity; for a non-Latin name it is the
	 * percent-encoded form (`pa_цвет` → `pa_%d1%86%d0%b2%d0%b5%d1%82`), so
	 * indexing `get_attributes()` by the raw taxonomy silently misses (#206).
	 *
	 * Every read of, or write into, a map that came from / goes to
	 * `get_attributes()` / `set_attributes()` (parent or variation) must go
	 * through this helper. Everything else — the attribute schema, `attr_*`
	 * column keys, term maps, `WC_Product_Attribute::set_name()` — stays on
	 * the RAW taxonomy name. `Product_Service::resolve_attribute_filter_slugs()`
	 * (#202) keys its result the same way.
	 *
	 * Memoized per request: callers sit in per-row × per-attribute loops
	 * (grid formatting, sibling signatures), and sanitize_title() runs the
	 * whole filter chain. This assumes that chain is stable once the request
	 * is handling products — the same assumption WC makes when it re-keys
	 * maps on read.
	 *
	 * @param string $taxonomy Raw taxonomy name, e.g. 'pa_цвет'.
	 * @return string WooCommerce's attribute-map key for it.
	 */
	public static function attribute_key( string $taxonomy ): string {
		if ( ! isset( self::$attribute_keys[ $taxonomy ] ) ) {
			self::$attribute_keys[ $taxonomy ] = sanitize_title( $taxonomy );
		}
		return self::$attribute_keys[ $taxonomy ];
	}

	/**
	 * Inverse of attribute_key(): the registered taxonomy behind a key read out of
	 * a `get_attributes()` map (parent or variation), or null when the key is not a
	 * global attribute (a custom per-product attribute, or a taxonomy that is no
	 * longer registered).
	 *
	 * Only `pa_*` keys qualify: a custom attribute named like a WordPress taxonomy
	 * ("Category" → `category`) would otherwise resolve through that taxonomy.
	 * A `pa_*` key that is itself a registered taxonomy (every ASCII name) resolves
	 * to itself. Otherwise the key is looked up in a map built from the REGISTERED
	 * pa_* taxonomy names, keyed through attribute_key(). Deliberately not
	 * urldecode( $key ): a transliterating `sanitize_title` filter makes the key
	 * `pa_czvet` for the taxonomy `pa_цвет`, which no decoding recovers. And not
	 * wc_get_attribute_taxonomy_names(): it re-runs sanitize_title() through
	 * wc_attribute_taxonomy_name(), so under that same filter it names a
	 * taxonomy (`pa_czvet`) that was never registered (#245).
	 *
	 * @param string $key Attribute-map key, e.g. 'pa_%d1%86%d0%b2%d0%b5%d1%82'.
	 * @return string|null Registered taxonomy name, e.g. 'pa_цвет'.
	 */
	public static function taxonomy_for_key( string $key ): ?string {
		if ( 0 !== strncmp( $key, 'pa_', 3 ) ) {
			return null;
		}

		if ( taxonomy_exists( $key ) ) {
			return $key;
		}

		if ( null === self::$taxonomies_by_key ) {
			self::$taxonomies_by_key = [];
			foreach ( get_taxonomies() as $taxonomy ) {
				if ( 0 === strncmp( $taxonomy, 'pa_', 3 ) ) {
					self::$taxonomies_by_key[ self::attribute_key( $taxonomy ) ] = $taxonomy;
				}
			}
		}

		return self::$taxonomies_by_key[ $key ] ?? null;
	}

	/**
	 * Drop the memos built from the taxonomy registry (key map, registry hazards,
	 * schema) when a `pa_*` taxonomy is registered or unregistered. Hooked on
	 * `registered_taxonomy` / `unregistered_taxonomy` (Attribute_Handler); the
	 * memos otherwise live for the whole process, which a long-running WP-CLI or
	 * queue worker outlives.
	 *
	 * @param string $taxonomy Taxonomy name.
	 */
	public static function forget_taxonomy_key( string $taxonomy ): void {
		if ( 0 === strncmp( $taxonomy, 'pa_', 3 ) ) {
			self::$taxonomies_by_key = null;
			self::$registry_hazards  = null;
			// The schema lists only registered, round-trippable attributes.
			self::$schema_cache = null;
		}
	}

	/**
	 * Labels of the attributes that make attribute writes on $product unsafe, or
	 * [] when WooCommerce can round-trip every attribute it carries. Every WCABE
	 * path that writes a product's attributes (parent attribute edits, variation
	 * attribute edits, duplication, variation creation) must refuse the product
	 * while this is non-empty.
	 *
	 * Decided from the attribute REGISTRY, not the loaded attributes alone: by the
	 * time a product is loaded, WooCommerce may already have collapsed two
	 * attributes onto one map key or dropped one (see attribute_registry_hazards()).
	 * A collision always leaves a member of the colliding group behind, and every
	 * member is unsafe, so the survivor flags the product whichever one won. A
	 * dropped attribute leaves nothing behind, so an unregistered stored taxonomy
	 * flags EVERY product.
	 *
	 * A variation is checked through its parent: its own get_attributes() is a
	 * key => slug map with no attribute names.
	 *
	 * @param \WC_Product $product Parent product, or a variation (its parent is checked).
	 * @return string[] Attribute labels, for the refusal message.
	 */
	public static function unsafe_attribute_labels( \WC_Product $product ): array {
		$hazards = self::attribute_registry_hazards();
		if ( ! empty( $hazards['unregistered'] ) ) {
			return $hazards['unregistered'];
		}
		if ( empty( $hazards['unsafe'] ) ) {
			return [];
		}

		if ( $product instanceof \WC_Product_Variation ) {
			$parent = wc_get_product( $product->get_parent_id() );
			if ( ! $parent ) {
				return [];
			}
			$product = $parent;
		}

		$labels = [];
		foreach ( $product->get_attributes() as $attribute ) {
			if ( $attribute instanceof \WC_Product_Attribute && isset( $hazards['unsafe'][ $attribute->get_name() ] ) ) {
				$labels[] = $hazards['unsafe'][ $attribute->get_name() ];
			}
		}
		return array_values( array_unique( $labels ) );
	}

	/**
	 * The refusal message for a non-empty unsafe_attribute_labels() result.
	 *
	 * When the refusal is the site-wide one (an attribute's stored taxonomy is not
	 * registered), the product being saved may not carry the named attribute at
	 * all, so the message says the pause applies to every product and why.
	 *
	 * @param string[] $labels Attribute labels.
	 */
	public static function unsafe_attributes_message( array $labels ): string {
		if ( ! empty( self::attribute_registry_hazards()['unregistered'] ) ) {
			return sprintf(
				/* translators: %s: comma-separated attribute names */
				__( 'Nothing was changed: attribute changes are paused for every product because WooCommerce has no registered taxonomy for the attribute(s) %s. Saving attributes now could remove them from the products that use them. This usually follows a change to how slugs are generated, such as a transliteration plugin.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				implode( ', ', $labels )
			);
		}

		return sprintf(
			/* translators: %s: comma-separated attribute names */
			__( 'Nothing was changed: WooCommerce cannot currently resolve the attribute(s) %s, and writing attributes now would convert or remove them.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
			implode( ', ', $labels )
		);
	}

	/**
	 * Global attributes WooCommerce cannot currently round-trip, from the registry.
	 *
	 * WooCommerce registers `pa_*` taxonomies at init:5 and re-derives names through
	 * sanitize_title() everywhere after that. When the sanitize chain changes in
	 * between (a transliterating filter hooked late), its own read path breaks:
	 * read_attributes() resolves ids through wc_attribute_taxonomy_id_by_name() (0,
	 * or ANOTHER attribute's id), set_attributes() collapses names that now sanitize
	 * to the same key, and an attribute whose stored taxonomy is not registered is
	 * dropped. Any attribute save then rewrites the whole set from that damaged view.
	 *
	 * Per attribute row, S = 'pa_' . attribute_name (the stored-slug taxonomy, which
	 * is what products store) and D = wc_attribute_taxonomy_name() (today's derivation):
	 * - S not registered → 'unregistered' (WC drops it from every product carrying it);
	 * - D !== S, or WC's id lookup for S is not this row's id → 'unsafe';
	 * - two registered S sharing one attribute_key() → every member 'unsafe'.
	 * In a normal setup stored slugs are canonical, so both lists are empty.
	 *
	 * @return array{unsafe: array<string, string>, unregistered: string[]}
	 *         'unsafe' is taxonomy => label; 'unregistered' is labels.
	 */
	private static function attribute_registry_hazards(): array {
		if ( null !== self::$registry_hazards ) {
			return self::$registry_hazards;
		}

		$unsafe       = [];
		$unregistered = [];
		$by_key       = [];

		foreach ( wc_get_attribute_taxonomies() as $attr ) {
			$stored = 'pa_' . $attr->attribute_name;
			$label  = $attr->attribute_label ?: $attr->attribute_name;

			if ( ! taxonomy_exists( $stored ) ) {
				$unregistered[] = $label;
				continue;
			}

			if (
				wc_attribute_taxonomy_name( $attr->attribute_name ) !== $stored
				|| wc_attribute_taxonomy_id_by_name( $stored ) !== (int) $attr->attribute_id
			) {
				$unsafe[ $stored ] = $label;
			}

			$by_key[ self::attribute_key( $stored ) ][ $stored ] = $label;
		}

		foreach ( $by_key as $members ) {
			if ( count( $members ) > 1 ) {
				$unsafe += $members;
			}
		}

		self::$registry_hazards = [
			'unsafe'       => $unsafe,
			'unregistered' => $unregistered,
		];
		return self::$registry_hazards;
	}

	/**
	 * Clear the request-level schema cache and attribute-key memos (for testing).
	 */
	public static function clear_cache(): void {
		self::$schema_cache      = null;
		self::$attribute_keys    = [];
		self::$taxonomies_by_key = null;
		self::$registry_hazards  = null;
	}
}
