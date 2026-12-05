<?php
/**
 * Field registry for the PHP bulk engine.
 *
 * @package WCABE_G2\Services
 */

namespace WCABE_G2\Services;

use WCABE_G2\Helpers\Product_Helper;

defined( 'ABSPATH' ) || exit;

/**
 * What the bulk engine knows about each field: its data type (how values are
 * computed and compared), its bulk type and operations (what the Bulk Edit
 * panel offers), and the product types it applies to.
 *
 * Hand-kept mirror of the TypeScript registries: FIELD_REGISTRY,
 * EDITABLE_FIELDS and PROJECTED_VALUE_FIELDS (utils/editable-fields.ts),
 * BULK_EDIT_FIELDS, OPERATIONS_BY_TYPE and DELTA_OPERATIONS
 * (utils/bulk-edit-fields.ts), and the attribute registration in
 * utils/attribute-columns.ts. The two sides are compared through
 * tests/fixtures/bulk-field-registry.json by a Vitest and a PHPUnit test
 * (release-gating), so a change to one side fails until the other follows.
 *
 * The per-type allowlists are not copied: they are Product_Service's, the
 * same lists the save path enforces.
 *
 * Built once per instance, with no static cache: a job builds its own.
 */
class Bulk_Field_Registry {

	/** Data types (TypeScript FieldType). */
	public const FIELD_TYPES = [
		'text', 'price', 'decimal', 'numeric', 'integer', 'select', 'taxonomy',
		'boolean', 'date', 'html', 'attribute', 'products', 'choices',
	];

	/** Bulk Edit input types (TypeScript BulkFieldType). */
	public const BULK_FIELD_TYPES = [
		'text', 'numeric', 'select', 'taxonomy', 'date', 'datetime', 'image',
		'gallery', 'attribute', 'products', 'choices',
	];

	/** Operations per bulk type (OPERATIONS_BY_TYPE, without Pro's operations). */
	public const OPERATIONS_BY_TYPE = [
		'text'      => [ 'set', 'prepend', 'append', 'find_replace', 'clear' ],
		'numeric'   => [ 'set', 'increase_value', 'decrease_value', 'increase_percent', 'decrease_percent' ],
		'select'    => [ 'set' ],
		'taxonomy'  => [ 'set', 'add', 'remove' ],
		'date'      => [ 'set', 'clear' ],
		'datetime'  => [ 'set' ],
		'image'     => [ 'set', 'clear' ],
		'gallery'   => [ 'set', 'add', 'clear' ],
		'attribute' => [ 'set', 'add', 'remove', 'settings' ],
		'products'  => [ 'set', 'add', 'remove' ],
		'choices'   => [ 'set', 'add', 'remove', 'clear' ],
	];

	/** Operations whose value is an amount or a percentage (DELTA_OPERATIONS). */
	public const DELTA_OPERATIONS = [
		'increase_value', 'decrease_value', 'increase_percent', 'decrease_percent', 'decrease_percent_from_regular',
	];

	/** Fields whose row value is a sanitised read, so they always stage (PROJECTED_VALUE_FIELDS). */
	public const PROJECTED_FIELDS = [ 'product_url' ];

	/**
	 * The product types an `attr_*` field applies to (PARENT_PRODUCT_TYPES in
	 * utils/attribute-columns.ts).
	 *
	 * Deliberately narrower than the save path, which admits `attr_*` on every
	 * non-variation type (Attribute_Save_Handler::extend_allowed_fields()). The
	 * engine follows the TypeScript engine, so an unknown third-party type skips
	 * attribute operations in both. Do not widen this to match the save gate.
	 */
	public const ATTRIBUTE_PRODUCT_TYPES = [ 'simple', 'variable', 'grouped', 'external', 'bundle', 'yith_bundle' ];

	/** The Bulk Edit panel's "no shipping class" value (SHIPPING_CLASS_BULK_NONE). */
	public const SHIPPING_CLASS_BULK_NONE = 'wcabe:none';

	/** The Bulk Edit panel's "Standard" tax class value (TAX_CLASS_BULK_STANDARD, #392). */
	public const TAX_CLASS_BULK_STANDARD = 'wcabe:standard';

	/** A variation's "Same as parent" tax class value (#392). */
	public const TAX_CLASS_PARENT = 'parent';

	/** Native data types (FIELD_REGISTRY). gallery_image_ids has none, as in TypeScript. */
	private const NATIVE_TYPES = [
		'name'               => 'text',
		'sku'                => 'text',
		'global_unique_id'   => 'text',
		'slug'               => 'text',
		'regular_price'      => 'price',
		'sale_price'         => 'price',
		'cogs_value'         => 'price',
		'stock_quantity'     => 'integer',
		'stock_status'       => 'select',
		'status'             => 'select',
		'catalog_visibility' => 'select',
		'categories'         => 'taxonomy',
		'tags'               => 'taxonomy',
		'description'        => 'html',
		'short_description'  => 'html',
		'purchase_note'      => 'html',
		'weight'             => 'decimal',
		'length'             => 'decimal',
		'width'              => 'decimal',
		'height'             => 'decimal',
		'date_on_sale_from'  => 'date',
		'date_on_sale_to'    => 'date',
		'date_created'       => 'date',
		'button_text'        => 'text',
		'product_url'        => 'text',
		'featured'           => 'boolean',
		'virtual'            => 'boolean',
		'downloadable'       => 'boolean',
		'manage_stock'       => 'boolean',
		'backorders'         => 'select',
		'shipping_class'     => 'select',
		'product_tax_status' => 'select',
		'product_tax_class'  => 'select',
		'image_id'           => 'integer',
		'menu_order'         => 'integer',
		'upsell_ids'         => 'products',
		'cross_sell_ids'     => 'products',
	];

	/** Option values of a yes / no select. */
	private const YES_NO = [ 'true', 'false' ];

	/**
	 * Every field, by name.
	 *
	 * @var array<string, array{type: ?string, bulk_type: ?string, label: string, operations: ?string[], options: ?string[], product_types: ?string[], projected: bool, validate: ?callable}>
	 */
	private $fields = [];

	/** @var bool Whether WooCommerce's Cost of Goods is on. */
	private $cogs_enabled;

	/** @var array<string, string[]> editable_fields() per product type. */
	private $editable = [];

	/**
	 * Operations extensions add to a bulk type (mirrors `extraOperations`), in
	 * the order they were registered.
	 *
	 * @var array<string, array<int, array{operation: string, fields: ?string[]}>>
	 */
	private $extra_operations = [];

	/**
	 * @param array|null $attribute_schema Attribute_Service::get_attribute_schema() rows; null reads it.
	 * @param array|null $shipping_classes Product_Helper::get_shipping_class_terms() rows; null reads them.
	 * @param bool|null  $cogs_enabled     Whether Cost of Goods is on; null reads it.
	 * @param array|null $tax_classes      Product_Helper::get_tax_classes() rows; null reads them.
	 * @param array|null $stock_statuses   Product_Helper::get_stock_status_keys(); null reads them (#426).
	 */
	public function __construct( ?array $attribute_schema = null, ?array $shipping_classes = null, ?bool $cogs_enabled = null, ?array $tax_classes = null, ?array $stock_statuses = null ) {
		$this->cogs_enabled = $cogs_enabled ?? Product_Helper::is_cogs_enabled();

		$natives = self::native_definitions(
			$shipping_classes ?? Product_Helper::get_shipping_class_terms(),
			$tax_classes ?? Product_Helper::get_tax_classes(),
			$stock_statuses ?? Product_Helper::get_stock_status_keys()
		);
		foreach ( $natives as $field => $definition ) {
			$this->fields[ $field ] = $definition;
		}

		foreach ( $attribute_schema ?? Attribute_Service::get_attribute_schema() as $attribute ) {
			$taxonomy = is_array( $attribute ) ? ( $attribute['taxonomy'] ?? null ) : null;
			if ( ! is_string( $taxonomy ) || '' === $taxonomy ) {
				continue;
			}
			$field = 'attr_' . $taxonomy;
			if ( isset( $this->fields[ $field ] ) ) {
				continue;
			}
			$label                  = $attribute['label'] ?? null;
			$this->fields[ $field ] = self::definition(
				'attribute',
				'attribute',
				is_string( $label ) && '' !== $label ? $label : $taxonomy,
				null,
				null,
				self::ATTRIBUTE_PRODUCT_TYPES
			);
		}

		/**
		 * Filters the extension fields the bulk engine can edit (mirrors the
		 * `bulkFields` registry slot and registerField() / registerEditableField()).
		 *
		 * Each entry is `field => [ ... ]` with:
		 * - `type` (required): a data type, one of self::FIELD_TYPES;
		 * - `product_types` (required): the product types the field applies to;
		 * - `bulk_type`: one of self::BULK_FIELD_TYPES. Without it the field can be
		 *   computed but not requested (Bulk_Operation_Validator refuses it);
		 * - `label`, `operations` (overrides the bulk type's), `options` (select values);
		 * - `projected`: the row value is a sanitised read, so a result always stages;
		 * - `validate`: callable( string $value, string $operation ): ?string, the
		 *   field's own value check, authoritative like `bulkFieldValidators`.
		 *
		 * An entry that is malformed, or that names a native field or an attribute
		 * field the schema already registered, is dropped with _doing_it_wrong().
		 *
		 * @param array<string, array<string, mixed>> $fields Extension fields; empty by default.
		 */
		$extensions = apply_filters( 'wcabe_g2_bulk_fields', [] );
		if ( ! is_array( $extensions ) ) {
			$extensions = [];
		}
		foreach ( $extensions as $field => $entry ) {
			$problem = self::extension_problem( $field, $entry );
			if ( null === $problem && isset( $this->fields[ $field ] ) ) {
				$problem = 'redefines a registered field';
			}
			if ( null !== $problem ) {
				_doing_it_wrong(
					__METHOD__,
					esc_html( sprintf( 'Bulk field "%s" dropped: %s.', (string) $field, $problem ) ),
					'1.0.0'
				);
				continue;
			}
			$this->fields[ $field ] = self::definition(
				$entry['type'],
				$entry['bulk_type'] ?? null,
				$entry['label'] ?? $field,
				$entry['operations'] ?? null,
				$entry['options'] ?? null,
				array_values( $entry['product_types'] ),
				! empty( $entry['projected'] ),
				$entry['validate'] ?? null
			);
		}

		/**
		 * Filters the operations extensions add to a bulk type (mirrors the
		 * `extraOperations` registry slot and its `applicableFields`): Pro's
		 * regex replace on every text field, its SKU generator on `sku`.
		 *
		 * Each entry is `bulk_type => [ [ 'operation' => string, 'fields' => ?string[] ], … ]`:
		 * - `operation` (required): the operation name;
		 * - `fields`: the fields it applies to; omitted or null for every field of the type.
		 *
		 * As in getOperationsForType(), an extra operation is offered after the
		 * type's own and never to a field that lists its own `operations`. A
		 * malformed entry, or one for an unknown bulk type, is dropped with
		 * _doing_it_wrong().
		 *
		 * @param array<string, array<int, array<string, mixed>>> $extra Extra operations by bulk type; empty by default.
		 */
		$extra = apply_filters( 'wcabe_g2_bulk_extra_operations', [] );
		foreach ( is_array( $extra ) ? $extra : [] as $bulk_type => $operations ) {
			foreach ( is_array( $operations ) ? $operations : [ $operations ] as $operation ) {
				$problem = self::extra_operation_problem( $bulk_type, $operation );
				if ( null !== $problem ) {
					_doing_it_wrong(
						__METHOD__,
						esc_html( sprintf( 'Extra bulk operation for "%s" dropped: %s.', (string) $bulk_type, $problem ) ),
						'1.0.0'
					);
					continue;
				}
				$this->extra_operations[ $bulk_type ][] = [
					'operation' => $operation['operation'],
					'fields'    => isset( $operation['fields'] ) ? array_values( $operation['fields'] ) : null,
				];
			}
		}
	}

	/**
	 * Why an extra-operation entry is malformed, or null when it is well formed.
	 *
	 * @param mixed $bulk_type Entry key.
	 * @param mixed $operation Entry value.
	 * @return string|null
	 */
	private static function extra_operation_problem( $bulk_type, $operation ): ?string {
		if ( ! is_string( $bulk_type ) || ! in_array( $bulk_type, self::BULK_FIELD_TYPES, true ) ) {
			return 'the key must be one of ' . implode( '|', self::BULK_FIELD_TYPES );
		}
		if ( ! is_array( $operation ) || ! isset( $operation['operation'] ) || ! is_string( $operation['operation'] ) || '' === $operation['operation'] ) {
			return 'each entry needs a non-empty string "operation"';
		}
		if ( isset( $operation['fields'] ) && ! self::is_string_list( $operation['fields'] ) ) {
			return 'fields must be a list of strings';
		}
		return null;
	}

	/**
	 * The native fields, in the Bulk Edit panel's order (getAllBulkFields()).
	 *
	 * @param array $shipping_classes Rows with a `slug`.
	 * @param array $tax_classes      Rows with a `slug`.
	 * @param array $stock_statuses   Stock status keys, WooCommerce's order.
	 * @return array<string, array>
	 */
	private static function native_definitions( array $shipping_classes, array $tax_classes, array $stock_statuses ): array {
		$shipping_options = [ self::SHIPPING_CLASS_BULK_NONE ];
		foreach ( $shipping_classes as $class ) {
			if ( is_array( $class ) && isset( $class['slug'] ) && is_string( $class['slug'] ) ) {
				$shipping_options[] = $class['slug'];
			}
		}
		// Standard, Same as parent (variations only), then the site's classes
		// (getTaxClassBulkOptions()).
		$tax_class_options = [ self::TAX_CLASS_BULK_STANDARD, self::TAX_CLASS_PARENT ];
		foreach ( $tax_classes as $class ) {
			if ( is_array( $class ) && isset( $class['slug'] ) && is_string( $class['slug'] ) ) {
				$tax_class_options[] = $class['slug'];
			}
		}

		// WooCommerce's stock statuses, custom ones included (#426).
		$stock_status_options = array_values( array_filter( array_map( 'strval', $stock_statuses ), 'strlen' ) );

		$set = [ 'set' ];

		// field => [ bulk type, label, operations override, options ].
		$bulk = [
			'name'               => [ 'text', __( 'Title', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), null, null ],
			'slug'               => [ 'text', __( 'Slug', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), null, null ],
			'date_created'       => [ 'datetime', __( 'Published on', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), $set, null ],
			'menu_order'         => [ 'numeric', __( 'Menu Order', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), [ 'set', 'increase_value', 'decrease_value' ], null ],
			'button_text'        => [ 'text', __( 'Button Text', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), null, null ],
			'product_url'        => [ 'text', __( 'Product URL', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), null, null ],
			'status'             => [ 'select', __( 'Status', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), null, [ 'publish', 'draft', 'pending', 'private' ] ],
			'catalog_visibility' => [ 'select', __( 'Catalog Visibility', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), null, [ 'visible', 'catalog', 'search', 'hidden' ] ],
			'featured'           => [ 'select', __( 'Featured', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), null, self::YES_NO ],
			'virtual'            => [ 'select', __( 'Virtual', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), null, self::YES_NO ],
			'downloadable'       => [ 'select', __( 'Downloadable', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), null, self::YES_NO ],
			'regular_price'      => [ 'numeric', __( 'Regular Price', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), null, null ],
			'cogs_value'         => [ 'numeric', __( 'Cost of Goods', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), null, null ],
			'sale_price'         => [
				'numeric',
				__( 'Sale Price', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				[ 'set', 'increase_value', 'decrease_value', 'increase_percent', 'decrease_percent', 'decrease_percent_from_regular' ],
				null,
			],
			'date_on_sale_from'  => [ 'date', __( 'Sale Date From', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), null, null ],
			'date_on_sale_to'    => [ 'date', __( 'Sale Date To', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), null, null ],
			'sku'                => [ 'text', __( 'SKU', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), null, null ],
			'global_unique_id'   => [ 'text', __( 'GTIN, UPC, EAN, or ISBN', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), null, null ],
			'stock_quantity'     => [ 'numeric', __( 'Stock Quantity', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), null, null ],
			'stock_status'       => [ 'select', __( 'Stock Status', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), null, $stock_status_options ],
			'manage_stock'       => [ 'select', __( 'Manage Stock', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), null, self::YES_NO ],
			'backorders'         => [ 'select', __( 'Backorders', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), null, [ 'no', 'notify', 'yes' ] ],
			'weight'             => [ 'numeric', __( 'Weight', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), null, null ],
			'length'             => [ 'numeric', __( 'Length', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), null, null ],
			'width'              => [ 'numeric', __( 'Width', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), null, null ],
			'height'             => [ 'numeric', __( 'Height', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), null, null ],
			'description'        => [ 'text', __( 'Description', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), null, null ],
			'short_description'  => [ 'text', __( 'Short Description', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), null, null ],
			'purchase_note'      => [ 'text', __( 'Purchase Note', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), null, null ],
			'categories'         => [ 'taxonomy', __( 'Categories', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), null, null ],
			'tags'               => [ 'taxonomy', __( 'Tags', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), null, null ],
			'image_id'           => [ 'image', __( 'Featured Image', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), null, null ],
			'gallery_image_ids'  => [ 'gallery', __( 'Gallery Images', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), null, null ],
			'upsell_ids'         => [ 'products', __( 'Upsells', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), null, null ],
			'cross_sell_ids'     => [ 'products', __( 'Cross-sells', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), null, null ],
			'shipping_class'     => [ 'select', __( 'Shipping Class', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), null, $shipping_options ],
			'product_tax_status' => [ 'select', __( 'Tax Status', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), null, [ 'taxable', 'shipping', 'none' ] ],
			'product_tax_class'  => [ 'select', __( 'Tax Class', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), null, $tax_class_options ],
		];

		$fields = [];
		foreach ( $bulk as $field => [ $bulk_type, $label, $operations, $options ] ) {
			$fields[ $field ] = self::definition( self::NATIVE_TYPES[ $field ] ?? null, $bulk_type, $label, $operations, $options, null );
		}
		return $fields;
	}

	/**
	 * One normalised field definition. `product_types` null means "the
	 * product types whose Product_Service allowlist names the field".
	 *
	 * @return array
	 */
	private static function definition(
		?string $type,
		?string $bulk_type,
		string $label,
		?array $operations,
		?array $options,
		?array $product_types,
		bool $projected = false,
		?callable $validate = null
	): array {
		return [
			'type'          => $type,
			'bulk_type'     => $bulk_type,
			'label'         => $label,
			'operations'    => null === $operations ? null : array_values( $operations ),
			'options'       => null === $options ? null : array_values( $options ),
			'product_types' => $product_types,
			'projected'     => $projected,
			'validate'      => $validate,
		];
	}

	/**
	 * Why an extension entry is malformed, or null when it is well formed.
	 *
	 * @param mixed $field Entry key.
	 * @param mixed $entry Entry value.
	 * @return string|null
	 */
	private static function extension_problem( $field, $entry ): ?string {
		if ( ! is_string( $field ) || '' === $field ) {
			return 'the key must be a non-empty string';
		}
		if ( isset( self::NATIVE_TYPES[ $field ] ) || 'gallery_image_ids' === $field ) {
			return 'names a native field';
		}
		if ( ! is_array( $entry ) ) {
			return 'the entry is not an array';
		}
		if ( ! in_array( $entry['type'] ?? null, self::FIELD_TYPES, true ) ) {
			return 'type must be one of ' . implode( '|', self::FIELD_TYPES );
		}
		if ( isset( $entry['bulk_type'] ) && ! in_array( $entry['bulk_type'], self::BULK_FIELD_TYPES, true ) ) {
			return 'bulk_type must be one of ' . implode( '|', self::BULK_FIELD_TYPES );
		}
		if ( isset( $entry['label'] ) && ! is_string( $entry['label'] ) ) {
			return 'label must be a string';
		}
		foreach ( [ 'operations', 'options' ] as $key ) {
			if ( isset( $entry[ $key ] ) && ! self::is_string_list( $entry[ $key ] ) ) {
				return "{$key} must be a list of strings";
			}
		}
		if ( ! isset( $entry['product_types'] ) || ! self::is_string_list( $entry['product_types'] ) || [] === $entry['product_types'] ) {
			return 'product_types must be a non-empty list of strings';
		}
		if ( isset( $entry['projected'] ) && ! is_bool( $entry['projected'] ) ) {
			return 'projected must be a boolean';
		}
		if ( isset( $entry['validate'] ) && ! is_callable( $entry['validate'] ) ) {
			return 'validate must be callable';
		}
		return null;
	}

	/**
	 * @param mixed $value Any value.
	 * @return bool
	 */
	private static function is_string_list( $value ): bool {
		if ( ! is_array( $value ) ) {
			return false;
		}
		foreach ( $value as $item ) {
			if ( ! is_string( $item ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * The field's data type (getFieldType()), or null for gallery_image_ids and
	 * unknown fields.
	 *
	 * @param string $field Field name.
	 * @return string|null
	 */
	public function field_type( string $field ): ?string {
		return $this->fields[ $field ]['type'] ?? null;
	}

	/**
	 * Whether a result on this field always stages (PROJECTED_VALUE_FIELDS).
	 *
	 * @param string $field Field name.
	 * @return bool
	 */
	public function is_projected( string $field ): bool {
		return in_array( $field, self::PROJECTED_FIELDS, true ) || ! empty( $this->fields[ $field ]['projected'] );
	}

	/**
	 * The fields a bulk operation may change on a product type
	 * (getEditableFields() after every registration): Product_Service's
	 * allowlist, the attribute fields for parent types, and the extension
	 * fields registered for the type.
	 *
	 * @param string $product_type Product type.
	 * @return string[]
	 */
	public function editable_fields( string $product_type ): array {
		if ( isset( $this->editable[ $product_type ] ) ) {
			return $this->editable[ $product_type ];
		}

		$fields = Product_Service::allowed_fields_for_type( $product_type );
		foreach ( $this->fields as $field => $definition ) {
			if ( null !== $definition['product_types'] && in_array( $product_type, $definition['product_types'], true ) ) {
				$fields[] = $field;
			}
		}

		$this->editable[ $product_type ] = array_values( array_unique( $fields ) );
		return $this->editable[ $product_type ];
	}

	/**
	 * The field as the Bulk Edit panel offers it (getFieldDef()), or null when
	 * it cannot be requested: unknown, without a bulk type, or Cost of Goods
	 * while the feature is off.
	 *
	 * @param string $field Field name.
	 * @return array|null
	 */
	public function bulk_field( string $field ): ?array {
		$definition = $this->fields[ $field ] ?? null;
		if ( null === $definition || null === $definition['bulk_type'] ) {
			return null;
		}
		if ( 'cogs_value' === $field && ! $this->cogs_enabled ) {
			return null;
		}
		return $definition;
	}

	/**
	 * The operations offered for a field (getOperationsForType()): its own
	 * list, else its bulk type's followed by the extra operations registered
	 * for that type and field.
	 *
	 * @param string $field Field name.
	 * @return string[]
	 */
	public function operations_for( string $field ): array {
		$definition = $this->bulk_field( $field );
		if ( null === $definition ) {
			return [];
		}
		if ( null !== $definition['operations'] ) {
			return $definition['operations'];
		}
		$bulk_type  = $definition['bulk_type'];
		$operations = self::OPERATIONS_BY_TYPE[ $bulk_type ] ?? [];
		foreach ( $this->extra_operations[ $bulk_type ] ?? [] as $extra ) {
			if ( null === $extra['fields'] || in_array( $field, $extra['fields'], true ) ) {
				$operations[] = $extra['operation'];
			}
		}
		return array_values( array_unique( $operations ) );
	}

	/**
	 * Every field a bulk job accepts, with its operations: the (field,
	 * operation) pairs Bulk_Operation_Validator lets through, published to the
	 * Bulk Edit panel as `bulkJobOperations` (#298) so its all-matching scope is
	 * offered only for rows the server supports.
	 *
	 * @return array<string, string[]>
	 */
	public function supported_operations(): array {
		$supported = [];
		foreach ( array_keys( $this->fields ) as $field ) {
			$operations = $this->operations_for( (string) $field );
			if ( ! empty( $operations ) ) {
				$supported[ (string) $field ] = array_values( $operations );
			}
		}
		return $supported;
	}

	/**
	 * The native registry in the shape of tests/fixtures/bulk-field-registry.json,
	 * which the TypeScript registry is compared against too. Labels are left
	 * out (translated), and shipping-class, tax-class and stock-status options are
	 * the site's own.
	 *
	 * @return array<string, mixed>
	 */
	public static function native_contract(): array {
		$bulk_fields = [];
		foreach ( self::native_definitions( [], [], [] ) as $field => $definition ) {
			$bulk_fields[ $field ] = [
				'type'       => $definition['bulk_type'],
				'operations' => $definition['operations'] ?? self::OPERATIONS_BY_TYPE[ $definition['bulk_type'] ],
				'options'    => in_array( $field, [ 'shipping_class', 'product_tax_class', 'stock_status' ], true ) ? 'dynamic' : $definition['options'],
			];
		}

		$editable = [];
		foreach ( Product_Service::curated_product_types() as $product_type ) {
			$editable[ $product_type ] = self::sorted( Product_Service::allowed_fields_for_type( $product_type ) );
		}
		// A type with no curated list reads the default one.
		$editable['default'] = self::sorted( Product_Service::allowed_fields_for_type( '' ) );

		return [
			'field_types'             => self::NATIVE_TYPES,
			'bulk_fields'             => $bulk_fields,
			'operations_by_type'      => self::OPERATIONS_BY_TYPE,
			'delta_operations'        => self::DELTA_OPERATIONS,
			'editable_fields'         => $editable,
			'attribute_product_types' => self::sorted( self::ATTRIBUTE_PRODUCT_TYPES ),
			'projected_fields'        => self::sorted( self::PROJECTED_FIELDS ),
		];
	}

	/**
	 * @param string[] $values Strings.
	 * @return string[]
	 */
	private static function sorted( array $values ): array {
		sort( $values, SORT_STRING );
		return array_values( $values );
	}
}
