<?php
/**
 * Handles product attribute saving via WP extension hooks.
 *
 * Hooks into:
 * - wcabe_g2_allowed_fields       → adds attr_pa_* keys to the allowlist
 * - wcabe_g2_validate_extra_fields → validates {terms, visible, variation} shape
 * - wcabe_g2_before_product_save  → updates WC_Product_Attribute objects
 *
 * @package WCABE_G2\Handlers
 */

namespace WCABE_G2\Handlers;

use WCABE_G2\Services\Attribute_Service;

defined( 'ABSPATH' ) || exit;

class Attribute_Save_Handler {

	/**
	 * Schema lookup: 'attr_pa_color' => attribute definition array.
	 *
	 * @var array|null
	 */
	private static $field_lookup = null;

	/**
	 * Whether resolve_term_ids() created new terms during the current save.
	 *
	 * @var bool
	 */
	private $new_terms_created = false;

	public function __construct() {
		add_filter( 'wcabe_g2_allowed_fields', [ $this, 'extend_allowed_fields' ], 10, 2 );
		add_filter( 'wcabe_g2_validate_extra_fields', [ $this, 'validate_attribute_fields' ], 10, 3 );
		add_action( 'wcabe_g2_before_product_save', [ $this, 'save_attribute_fields' ], 10, 3 );
	}

	/**
	 * Clear the request-level field lookup cache (for testing).
	 */
	public static function clear_cache(): void {
		self::$field_lookup = null;
	}

	/**
	 * Build the field lookup map from the attribute schema.
	 *
	 * @return array<string, array>
	 */
	private static function get_field_lookup(): array {
		if ( self::$field_lookup !== null ) {
			return self::$field_lookup;
		}

		self::$field_lookup = [];
		$schema = Attribute_Service::get_attribute_schema();

		foreach ( $schema as $attr_def ) {
			$data_key = 'attr_' . $attr_def['taxonomy'];
			self::$field_lookup[ $data_key ] = $attr_def;
		}

		return self::$field_lookup;
	}

	/**
	 * Hook 1: Extend the editable field allowlist with attribute keys.
	 * Attributes are editable on parent products only, not variations.
	 *
	 * @param array       $allowed_fields Current allowed fields.
	 * @param \WC_Product $product        The product being edited.
	 * @return array Extended allowed fields.
	 */
	public function extend_allowed_fields( array $allowed_fields, \WC_Product $product ): array {
		if ( $product instanceof \WC_Product_Variation ) {
			return $allowed_fields;
		}

		$lookup = self::get_field_lookup();
		foreach ( array_keys( $lookup ) as $data_key ) {
			if ( ! in_array( $data_key, $allowed_fields, true ) ) {
				$allowed_fields[] = $data_key;
			}
		}
		return $allowed_fields;
	}

	/**
	 * Hook 2: Validate attribute field values.
	 *
	 * Expected shape: { terms: [{id, name}, ...], visible: bool, variation: bool }
	 *
	 * @param array       $errors  Current validation errors.
	 * @param \WC_Product $product The product being saved.
	 * @param array       $changes The changes being applied.
	 * @return array Updated validation errors.
	 */
	public function validate_attribute_fields( array $errors, \WC_Product $product, array $changes ): array {
		// Parent products only. Variation attribute selections are owned by Pro's
		// variation handler (#131); guard here so this parent handler never processes
		// a variation even once Pro adds attr_* to the variation allowlist (the
		// handler builds WC_Product_Attribute objects, which is wrong for variations).
		if ( $product instanceof \WC_Product_Variation ) {
			return $errors;
		}

		// Fail closed when WooCommerce cannot round-trip this product's attributes:
		// the save would rewrite them from WC's damaged read. Every attr_pa_* key is
		// refused, including ones the schema no longer lists, so a stale request or
		// a history restore gets an error instead of a silent skip.
		$attr_keys = array_filter(
			array_keys( $changes ),
			static fn( $key ) => is_string( $key ) && 0 === strncmp( $key, 'attr_pa_', 8 )
		);
		if ( ! empty( $attr_keys ) ) {
			$unsafe = Attribute_Service::unsafe_attribute_labels( $product );
			if ( ! empty( $unsafe ) ) {
				foreach ( $attr_keys as $data_key ) {
					$errors[] = [
						'field'   => $data_key,
						'value'   => $changes[ $data_key ],
						'message' => Attribute_Service::unsafe_attributes_message( $unsafe ),
					];
				}
				return $errors;
			}
		}

		$lookup = self::get_field_lookup();

		foreach ( $changes as $data_key => $value ) {
			if ( ! isset( $lookup[ $data_key ] ) ) {
				continue;
			}

			if ( ! is_array( $value ) ) {
				$errors[] = [
					'field'   => $data_key,
					'value'   => $value,
					'message' => __( 'Must be an attribute value object.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				];
				continue;
			}

			if ( ! array_key_exists( 'terms', $value ) ) {
				$errors[] = [
					'field'   => $data_key,
					'value'   => $value,
					'message' => __( 'Missing "terms" key.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				];
				continue;
			}

			if ( ! is_array( $value['terms'] ) ) {
				$errors[] = [
					'field'   => $data_key,
					'value'   => $value,
					'message' => __( 'Terms must be an array.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				];
				continue;
			}

			foreach ( $value['terms'] as $term_data ) {
				if ( ! is_array( $term_data ) || ( ! isset( $term_data['id'] ) && ! isset( $term_data['name'] ) ) ) {
					$errors[] = [
						'field'   => $data_key,
						'value'   => $value,
						'message' => __( 'Invalid term data format.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
					];
					break;
				}
			}
		}

		return $errors;
	}

	/**
	 * Hook 3: Persist attribute changes.
	 *
	 * Reads the full product attributes array, updates/adds/removes
	 * the target attribute, then writes back the whole collection.
	 * WC's $product->save() (called after this hook) syncs term
	 * relationships automatically.
	 *
	 * If terms are empty, the attribute is removed from the product.
	 *
	 * @param \WC_Product $product        The product being saved.
	 * @param array       $changes        The changes being applied.
	 * @param array       $allowed_fields The list of allowed fields.
	 */
	public function save_attribute_fields( \WC_Product $product, array $changes, array $allowed_fields ): void {
		// Parent products only — see validate_attribute_fields(). Pro's variation
		// handler persists variation attribute selections (#131).
		if ( $product instanceof \WC_Product_Variation ) {
			return;
		}

		$this->new_terms_created = false;
		$lookup     = self::get_field_lookup();
		$attributes = $product->get_attributes();
		$modified   = false;

		foreach ( $changes as $data_key => $value ) {
			if ( ! isset( $lookup[ $data_key ] ) ) {
				continue;
			}
			if ( ! in_array( $data_key, $allowed_fields, true ) ) {
				continue;
			}
			if ( ! is_array( $value ) || ! isset( $value['terms'] ) ) {
				continue;
			}

			$attr_def  = $lookup[ $data_key ];
			$taxonomy  = $attr_def['taxonomy'];
			// WC keys the map by sanitize_title( name ), not the raw taxonomy (#206).
			$map_key   = Attribute_Service::attribute_key( $taxonomy );
			$terms     = $value['terms'];
			$visible   = isset( $value['visible'] ) ? (bool) $value['visible'] : true;
			$variation = isset( $value['variation'] ) ? (bool) $value['variation'] : false;

			// Resolve term IDs (handle new terms with negative/zero IDs).
			$term_ids = $this->resolve_term_ids( $terms, $taxonomy );

			if ( empty( $term_ids ) ) {
				// No terms — remove the attribute from the product.
				unset( $attributes[ $map_key ] );
				$modified = true;
				continue;
			}

			// Create or update WC_Product_Attribute.
			// Clone existing attributes so WC's set_prop() detects the change
			// (it compares object identity via !==, not internal state).
			if ( isset( $attributes[ $map_key ] ) && $attributes[ $map_key ] instanceof \WC_Product_Attribute ) {
				$wc_attr = clone $attributes[ $map_key ];
			} else {
				$wc_attr = new \WC_Product_Attribute();
				$wc_attr->set_id( wc_attribute_taxonomy_id_by_name( $taxonomy ) );
				$wc_attr->set_name( $taxonomy );

				// New attribute: position after existing ones.
				$max_position = 0;
				foreach ( $attributes as $existing_attr ) {
					if ( $existing_attr instanceof \WC_Product_Attribute ) {
						$max_position = max( $max_position, $existing_attr->get_position() );
					}
				}
				$wc_attr->set_position( $max_position + 1 );
			}

			$wc_attr->set_options( $term_ids );
			$wc_attr->set_visible( $visible );
			$wc_attr->set_variation( $variation );

			$attributes[ $map_key ] = $wc_attr;
			$modified               = true;
		}

		if ( $modified ) {
			$product->set_attributes( $attributes );
		}

		// Invalidate Attribute_Handler's term maps so response formatting picks up new terms.
		if ( $this->new_terms_created ) {
			Attribute_Handler::clear_term_maps();
			$this->new_terms_created = false;
		}
	}

	/**
	 * Resolve {id, name} term data to valid term IDs.
	 *
	 * - id > 0: use existing term (verify it exists).
	 * - id <= 0 + name: look up by name or create new term.
	 *
	 * @param array  $terms    Array of {id, name} data.
	 * @param string $taxonomy The attribute taxonomy slug (e.g. 'pa_color').
	 * @return int[] Resolved term IDs.
	 */
	private function resolve_term_ids( array $terms, string $taxonomy ): array {
		$term_ids = [];

		foreach ( $terms as $term_data ) {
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
				$existing = get_term_by( 'name', $name, $taxonomy );
				if ( $existing ) {
					$term_ids[] = $existing->term_id;
				} else {
					$result = wp_insert_term( $name, $taxonomy );
					if ( ! is_wp_error( $result ) && isset( $result['term_id'] ) ) {
						$term_ids[]              = $result['term_id'];
						$this->new_terms_created = true;
					}
				}
			}
		}

		return array_values( array_unique( $term_ids ) );
	}
}
