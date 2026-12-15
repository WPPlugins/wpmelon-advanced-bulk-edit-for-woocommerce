<?php
/**
 * `wpmelon-bulk-edit/describe-fields` (#438, design §6.3): everything an agent
 * needs to write a valid find-products or preview-edit call, so it never
 * guesses a filter name, a value's shape or an id.
 *
 * Every list comes from the code the screen uses: the products route's filter
 * args (Agent_Filter_Input::accepted_args()), the bulk field registry, the CSV
 * export's columns, the filter options and the Catalog Health registry.
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\Abilities;

use WCABE_G2\Services\Attribute_Service;
use WCABE_G2\Services\Bulk_Engine;
use WCABE_G2\Services\Bulk_Field_Registry;
use WCABE_G2\Services\Export_Service;
use WCABE_G2\Services\Filter_Service;
use WCABE_G2\Services\Health_Check_Registry;
use WCABE_G2\Services\Product_Service;

defined( 'ABSPATH' ) || exit;

class Describe_Fields_Ability {

	public const SLUG = 'describe-fields';

	/** Items per list by default, and per `values_for` search. */
	public const VALUES_MAX = 200;
	public const SEARCH_MAX = 100;

	/** Filter arg → the `values` list that holds its allowed values. */
	private const VALUES_REF = [
		'category'         => 'category',
		'tag'              => 'tag',
		'type'             => 'type',
		'status'           => 'status',
		'stock_status'     => 'stock_status',
		'shipping_class'   => 'shipping_class',
		'health_check'     => 'health_check',
		'attribute_filter' => 'attributes',
	];

	/** `values` list → Filter_Service::get_filter_options() key. */
	private const OPTION_KEYS = [
		'category'       => 'categories',
		'tag'            => 'tags',
		'type'           => 'types',
		'status'         => 'statuses',
		'stock_status'   => 'stock_statuses',
		'shipping_class' => 'shipping_classes',
	];

	/**
	 * @return array<string, mixed>
	 */
	public static function input_schema(): array {
		return [
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => [
				'values_for' => [
					'type'        => 'string',
					'maxLength'   => 100,
					'description' => 'List all allowed values of one list: category, tag, type, status, stock_status, shipping_class, health_check, attributes, or an attribute taxonomy such as pa_color.',
				],
				'search'     => [
					'type'        => 'string',
					'maxLength'   => 100,
					'description' => 'With values_for: only values whose name contains this text (up to 100 matches; without search, up to 200 values).',
				],
			],
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function output_schema(): array {
		return [
			'type'                 => 'object',
			'additionalProperties' => true,
			'properties'           => [
				'status'          => [ 'type' => 'string' ],
				'edition'         => [ 'type' => 'string' ],
				'plugin_version'  => [ 'type' => 'string' ],
				'language'        => [ 'type' => [ 'string', 'null' ] ],
				'editing'         => [ 'type' => 'object' ],
				'filter_format'   => [ 'type' => 'string' ],
				'filters'         => [ 'type' => 'array', 'items' => [ 'type' => 'object' ] ],
				'fields'          => [ 'type' => 'array', 'items' => [ 'type' => 'object' ] ],
				'readable_fields' => [ 'type' => 'array', 'items' => [ 'type' => 'object' ] ],
				'operation_keys'  => [ 'type' => 'array', 'items' => [ 'type' => 'string' ] ],
				'sort'            => [ 'type' => 'object' ],
				'health_checks'   => [ 'type' => 'array', 'items' => [ 'type' => 'object' ] ],
				'values'          => [ 'type' => 'object' ],
				'limits'          => [ 'type' => 'object' ],
				'problems'        => [ 'type' => 'array', 'items' => [ 'type' => 'object' ] ],
			],
		];
	}

	/**
	 * @param mixed $input The ability input.
	 * @return array<string, mixed>
	 */
	public static function execute( $input ): array {
		$input      = is_array( $input ) ? $input : [];
		$values_for = isset( $input['values_for'] ) ? trim( (string) $input['values_for'] ) : '';
		$search     = isset( $input['search'] ) ? trim( (string) $input['search'] ) : '';
		$options    = ( new Filter_Service() )->get_filter_options();

		if ( '' !== $values_for ) {
			$list = self::values_list( $values_for, $search, $options, '' === $search ? self::VALUES_MAX : self::SEARCH_MAX );
			if ( null === $list ) {
				return [
					'status'   => 'needs_changes',
					'problems' => [
						[
							'key'     => 'values_for',
							/* translators: %s: list name */
							'message' => sprintf( __( 'There is no list "%s". Use one of: category, tag, type, status, stock_status, shipping_class, health_check, attributes, or an attribute taxonomy such as pa_color.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), $values_for ),
						],
					],
				];
			}
			return [
				'status'   => 'ok',
				'language' => Agent_Output::language(),
				'values'   => [ $values_for => $list ],
			];
		}

		$editing = Agent_Editing::info();
		$values  = [];
		foreach ( [ 'type', 'status', 'stock_status', 'shipping_class', 'category', 'tag', 'attributes', 'health_check' ] as $name ) {
			$list = self::values_list( $name, '', $options, self::VALUES_MAX );
			if ( null !== $list ) {
				$values[ $name ] = $list;
			}
		}

		$result = [
			'status'          => 'ok',
			'edition'         => defined( 'WCABE_G2_PRO' ) && WCABE_G2_PRO ? 'pro' : 'free',
			'plugin_version'  => defined( 'WCABE_G2_VERSION' ) ? (string) WCABE_G2_VERSION : '',
			'language'        => Agent_Output::language(),
			'editing'         => $editing,
			'filter_format'   => __( 'Send filters as the products list takes them: a list filter takes ONE comma-separated string of values or IDs, e.g. "12,15", never a JSON list. attribute_filter takes an object such as {"pa_color": "12,15"}. Dates are YYYY-MM-DD.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
			'filters'         => self::filters(),
			'fields'          => self::fields( ! empty( $editing['available'] ) ),
			'readable_fields' => self::readable_fields(),
			'operation_keys'  => array_values( Bulk_Engine::operation_keys() ),
			'sort'            => [
				'orderby'  => array_values( Product_Service::get_sortable_columns() ),
				'sort_dir' => [ 'asc', 'desc' ],
			],
			'health_checks'   => array_map(
				static fn( array $check ): array => [
					'id'    => (string) $check['id'],
					'label' => (string) $check['label'],
				],
				Health_Check_Registry::public_list()
			),
			'values'          => Agent_Output::map( $values ),
			'limits'          => [
				'sample_max'      => Find_Products_Ability::SAMPLE_MAX,
				'product_ids_max' => Find_Products_Ability::IDS_MAX,
				'fields_max'      => Find_Products_Ability::FIELDS_MAX,
				'values_max'      => self::VALUES_MAX,
				'search_max'      => self::SEARCH_MAX,
			],
		];

		/**
		 * Filter describe-fields' answer (#438): an extension adds what agents need
		 * to know about its own fields and limits (Pro: its limits, the values of
		 * its taxonomy fields). A non-array return keeps the answer as built.
		 *
		 * @param array<string, mixed> $result The answer.
		 */
		$filtered = apply_filters( 'wcabe_g2_agent_describe_fields', $result );
		return is_array( $filtered ) && 'ok' === ( $filtered['status'] ?? null ) ? $filtered : $result;
	}

	/**
	 * The filters an agent may send.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function filters(): array {
		$filters = [];
		foreach ( Agent_Filter_Input::accepted_args() as $name => $arg ) {
			if ( ! is_array( $arg ) ) {
				continue;
			}
			$entry = [
				'name'        => (string) $name,
				'type'        => is_string( $arg['type'] ?? null ) ? $arg['type'] : 'string',
				'description' => wp_strip_all_tags( (string) ( $arg['description'] ?? '' ) ),
			];
			if ( isset( $arg['enum'] ) && is_array( $arg['enum'] ) ) {
				$entry['enum'] = array_values( $arg['enum'] );
			}
			if ( array_key_exists( 'default', $arg ) && is_scalar( $arg['default'] ) ) {
				$entry['default'] = $arg['default'];
			}
			if ( isset( self::VALUES_REF[ $name ] ) ) {
				$entry['values_ref'] = self::VALUES_REF[ $name ];
			}
			$filters[] = $entry;
		}
		return $filters;
	}

	/**
	 * The fields a bulk edit can change, and how each value is written.
	 *
	 * @param bool $editable Whether agents can change products here.
	 * @return array<int, array<string, mixed>>
	 */
	private static function fields( bool $editable ): array {
		$registry = new Bulk_Field_Registry();
		$fields   = [];
		foreach ( $registry->supported_operations() as $id => $operations ) {
			$definition = $registry->bulk_field( (string) $id );
			if ( null === $definition ) {
				continue;
			}
			$bulk_type = (string) $definition['bulk_type'];
			$entry     = [
				'id'                => (string) $id,
				'label'             => (string) $definition['label'],
				'type'              => (string) ( $definition['type'] ?? '' ),
				'bulk_type'         => $bulk_type,
				'operations'        => array_values( $operations ),
				'value_shape'       => self::value_shape( $bulk_type ),
				'editable_by_agent' => $editable,
			];
			if ( is_array( $definition['options'] ) ) {
				$entry['options'] = array_values( $definition['options'] );
			}
			$values_ref = self::field_values_ref( (string) $id );
			if ( null !== $values_ref ) {
				$entry['values_ref'] = $values_ref;
			}
			$fields[] = $entry;
		}
		return $fields;
	}

	/**
	 * How a value of a bulk type is written, in one sentence.
	 *
	 * @param string $bulk_type Bulk type.
	 * @return string
	 */
	public static function value_shape( string $bulk_type ): string {
		switch ( $bulk_type ) {
			case 'text':
				return __( 'Text. find_replace also takes find_value. An empty set clears the field.', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
			case 'numeric':
				return __( 'A number as text, e.g. "19.90". For a percent operation, the percentage, e.g. "10". An empty set clears the field.', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
			case 'select':
				return __( 'One of the field\'s options.', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
			case 'taxonomy':
				return __( 'A list of existing term IDs from values_ref, e.g. [12, 15].', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
			case 'date':
				return __( 'A date, YYYY-MM-DD.', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
			case 'datetime':
				return __( 'A date, YYYY-MM-DD, or a date and time, YYYY-MM-DD HH:MM:SS.', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
			case 'image':
				return __( 'A media library attachment ID.', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
			case 'gallery':
				return __( 'A list of media library attachment IDs.', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
			case 'attribute':
				return __( 'A list of existing term IDs of that attribute (values_ref). settings takes attr_visible and attr_variation (true or false).', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
			case 'products':
				return __( 'A list of product IDs.', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
			case 'choices':
				return __( 'A list of the field\'s options.', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
			default:
				return __( 'See the field\'s operations.', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
		}
	}

	/**
	 * @param string $field Field id.
	 * @return string|null
	 */
	private static function field_values_ref( string $field ): ?string {
		if ( 'categories' === $field ) {
			return 'category';
		}
		if ( 'tags' === $field ) {
			return 'tag';
		}
		if ( 0 === strpos( $field, 'attr_pa_' ) ) {
			return substr( $field, 5 );
		}
		return null;
	}

	/**
	 * The columns find-products can return: the CSV export's (CLAUDE.md, Grid vs
	 * CSV surface types: a data surface), attribute columns and the extension
	 * columns the export knows.
	 *
	 * @return array<int, array{id: string, label: string}>
	 */
	public static function readable_fields(): array {
		$columns = [];
		foreach ( Export_Service::EXPORTABLE_COLUMNS as $id => $label ) {
			$columns[ $id ] = (string) $label;
		}
		foreach ( self::attribute_taxonomies() as $taxonomy => $label ) {
			$columns[ 'attr_' . $taxonomy ] = $label;
		}
		// phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- existing hook.
		$extra = apply_filters( 'wcabe_g2_export_extra_columns', [] );
		if ( is_array( $extra ) ) {
			foreach ( $extra as $id => $label ) {
				if ( is_string( $id ) && is_string( $label ) && ! isset( $columns[ $id ] ) ) {
					$columns[ $id ] = $label;
				}
			}
		}

		$fields = [];
		foreach ( $columns as $id => $label ) {
			$fields[] = [
				'id'    => (string) $id,
				'label' => $label,
			];
		}
		return $fields;
	}

	/**
	 * One list of allowed values, or null when there is no such list.
	 *
	 * @param string               $name    List name.
	 * @param string               $search  Name filter ('' for none).
	 * @param array<string, mixed> $options Filter_Service::get_filter_options().
	 * @param int                  $max     Most items.
	 * @return array{items: array<int, mixed>, total: int, truncated: bool}|null
	 */
	private static function values_list( string $name, string $search, array $options, int $max ): ?array {
		$items = null;

		if ( isset( self::OPTION_KEYS[ $name ] ) ) {
			$items = self::normalise_items( is_array( $options[ self::OPTION_KEYS[ $name ] ] ?? null ) ? $options[ self::OPTION_KEYS[ $name ] ] : [] );
		} elseif ( 'health_check' === $name ) {
			$items = array_map(
				static fn( array $check ): array => [
					'id'   => (string) $check['id'],
					'name' => (string) $check['label'],
				],
				Health_Check_Registry::public_list()
			);
		} elseif ( 'attributes' === $name ) {
			$items = [];
			foreach ( self::attribute_taxonomies() as $taxonomy => $label ) {
				$items[] = [
					'id'   => $taxonomy,
					'name' => $label,
				];
			}
		} else {
			$key = 0 === strpos( $name, 'attr_pa_' ) ? substr( $name, 5 ) : $name;
			if ( is_numeric( $key ) ) {
				return null; // Never an index into a list.
			}
			if ( self::is_list( $options[ $key ] ?? null ) ) {
				// A list the filter options carry under its own key (an extension's).
				$items = self::normalise_items( $options[ $key ] );
			} else {
				// A list nested in a map one level down: an attribute's terms under
				// `attributes` (the ids attribute_filter accepts); an extension's
				// taxonomy terms the same way. Lists of rows are not maps.
				foreach ( $options as $group ) {
					if ( is_array( $group ) && ! self::is_list( $group ) && self::is_list( $group[ $key ] ?? null ) ) {
						$items = self::normalise_items( $group[ $key ] );
						break;
					}
				}
			}
		}

		if ( null === $items ) {
			return null;
		}
		if ( '' !== $search ) {
			$items = array_values(
				array_filter(
					$items,
					static fn( $item ): bool => false !== mb_stripos( is_array( $item ) ? (string) ( $item['name'] ?? $item['id'] ?? '' ) : (string) $item, $search )
				)
			);
		}

		return [
			'items'     => array_slice( $items, 0, $max ),
			'total'     => count( $items ),
			'truncated' => count( $items ) > $max,
		];
	}

	/**
	 * A list (keys 0..n-1); an empty array counts as one.
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	private static function is_list( $value ): bool {
		return is_array( $value ) && ( [] === $value || array_keys( $value ) === range( 0, count( $value ) - 1 ) );
	}

	/**
	 * Option lists come as strings, `{ value, label }` or `{ id, name, … }`:
	 * make them `{ id, name }` (keeping `parent`).
	 *
	 * @param array<int, mixed> $list The list.
	 * @return array<int, array<string, mixed>>
	 */
	private static function normalise_items( array $list ): array {
		$items = [];
		foreach ( $list as $item ) {
			if ( is_object( $item ) ) {
				$item = (array) $item;
			}
			if ( is_scalar( $item ) ) {
				$items[] = [
					'id'   => (string) $item,
					'name' => (string) $item,
				];
			} elseif ( is_array( $item ) ) {
				$entry = [
					'id'   => $item['id'] ?? $item['value'] ?? $item['slug'] ?? '',
					'name' => (string) ( $item['name'] ?? $item['label'] ?? $item['id'] ?? $item['value'] ?? '' ),
				];
				if ( isset( $item['parent'] ) ) {
					$entry['parent'] = (int) $item['parent'];
				}
				$items[] = $entry;
			}
		}
		return $items;
	}

	/**
	 * Attribute taxonomies: `pa_color` => label.
	 *
	 * @return array<string, string>
	 */
	private static function attribute_taxonomies(): array {
		// The grid's own list: it leaves out the attributes it has no column for.
		$taxonomies = [];
		foreach ( Attribute_Service::get_attribute_schema() as $attribute ) {
			if ( isset( $attribute['taxonomy'], $attribute['label'] ) ) {
				$taxonomies[ (string) $attribute['taxonomy'] ] = (string) $attribute['label'];
			}
		}
		return $taxonomies;
	}
}
