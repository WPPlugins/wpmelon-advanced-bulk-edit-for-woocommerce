<?php
/**
 * Request-level validation of bulk operations.
 *
 * @package WCABE_G2\Services
 */

namespace WCABE_G2\Services;

use WCABE_G2\Helpers\Bulk_Value;

defined( 'ABSPATH' ) || exit;

/**
 * Checks a request's bulk operations before any product is read: the port of
 * the Bulk Edit panel's validateOperations() (components/bulk-edit/BulkEditPanel.tsx),
 * with the same rules, in the same order, and the same messages.
 *
 * The server cannot trust the panel's controls, so it first checks what they
 * make impossible: the shape of each operation, a known field, an operation
 * the field offers, a value of the right shape. A select value must be one of
 * the field's options.
 *
 * Validation of COMPUTED values (a prepended slug, a computed URL) stays with
 * the engine (Bulk_Engine::validate_computed_value()), per row.
 */
class Bulk_Operation_Validator {

	/** Bulk types whose value is a string. */
	private const STRING_VALUE_TYPES = [ 'text', 'numeric', 'select', 'date', 'datetime', 'image' ];

	/** @var Bulk_Field_Registry */
	private $registry;

	/**
	 * @param Bulk_Field_Registry $registry Field registry.
	 */
	public function __construct( Bulk_Field_Registry $registry ) {
		$this->registry = $registry;
	}

	/**
	 * The first error of each invalid operation, keyed by its index.
	 *
	 * @param array                $operations Operations in the wire shape.
	 * @param array<string, mixed> $context    `count` (required): the number of rows in scope (a GTIN or a slug can go on one product only).
	 * @return array<int, string> Empty when every operation is valid.
	 * @throws \InvalidArgumentException When the context has no integer `count`.
	 */
	public function validate( array $operations, array $context ): array {
		if ( ! isset( $context['count'] ) || ! is_int( $context['count'] ) ) {
			throw new \InvalidArgumentException( 'Bulk operation validation needs the scope\'s row count.' );
		}
		$count  = $context['count'];
		$errors = [];

		foreach ( array_values( $operations ) as $index => $operation ) {
			$error = $this->operation_error( $operation, $count );
			if ( null !== $error ) {
				$errors[ $index ] = $error;
			}
		}

		/**
		 * Filters the errors of a request's bulk operations, for operations Free
		 * does not validate itself (mirrors the `bulkOperationCrossCuttingValidators`
		 * and `validators` registry slots and the find-and-replace operation set).
		 *
		 * Free keeps the first error: an index that already has one keeps it,
		 * whatever the filter returns for it.
		 *
		 * Deliberate difference from validateOperations(): the panel runs these
		 * checks between its own (cross-cutting validators before the find-value
		 * check, operation validators after it, both skipped for an empty
		 * numeric Set). Here they run once, after every Free rule. That only
		 * differs when an extension and Free both flag the same operation, and
		 * Free's message wins.
		 *
		 * @param array<int, string>   $errors     Free's errors, by operation index.
		 * @param array                $operations The operations.
		 * @param array<string, mixed> $context    The request context (`count`).
		 */
		$filtered = apply_filters( 'wcabe_g2_bulk_validate_operations', $errors, array_values( $operations ), $context );
		if ( is_array( $filtered ) ) {
			foreach ( $filtered as $index => $message ) {
				if ( is_int( $index ) && is_string( $message ) && '' !== $message && ! isset( $errors[ $index ] ) ) {
					$errors[ $index ] = $message;
				}
			}
		}

		ksort( $errors );
		return $errors;
	}

	/**
	 * One operation's first error, or null.
	 *
	 * @param mixed $operation The operation.
	 * @param int   $count     Rows in scope.
	 * @return string|null
	 */
	private function operation_error( $operation, int $count ): ?string {
		if ( ! is_array( $operation ) || Bulk_Value::is_list( $operation ) ) {
			return __( 'Each operation must be an object.', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
		}
		$field = $operation['field'] ?? null;
		if ( ! is_string( $field ) || '' === $field ) {
			return __( 'Each operation needs a field.', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
		}
		$name = $operation['operation'] ?? null;
		if ( ! is_string( $name ) || '' === $name ) {
			return __( 'Each operation needs an operation.', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
		}

		$definition = $this->registry->bulk_field( $field );
		if ( null === $definition ) {
			/* translators: %s: field key */
			return sprintf( __( 'Unknown field "%s".', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), $field );
		}
		if ( ! in_array( $name, $this->registry->operations_for( $field ), true ) ) {
			/* translators: 1: operation key, 2: field label */
			return sprintf( __( '"%1$s" is not an operation of %2$s.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), $name, $definition['label'] );
		}

		$shape_error = self::shape_error( $operation, $definition['bulk_type'], $name );
		if ( null !== $shape_error ) {
			return $shape_error;
		}

		// validateOperations(): Clear needs no value.
		if ( 'clear' === $name ) {
			return null;
		}

		return $this->panel_error( $operation, $definition, $field, $name, $count );
	}

	/**
	 * What the panel's controls guarantee: the value's shape for the field's
	 * bulk type, and the optional keys' types.
	 *
	 * @param array  $operation The operation.
	 * @param string $bulk_type The field's bulk type.
	 * @param string $name      The operation name.
	 * @return string|null
	 */
	private static function shape_error( array $operation, string $bulk_type, string $name ): ?string {
		if ( array_key_exists( 'find_value', $operation ) && ! is_string( $operation['find_value'] ) ) {
			return __( 'The find value must be text.', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
		}
		foreach ( [ 'attr_visible', 'attr_variation' ] as $flag ) {
			if ( array_key_exists( $flag, $operation ) && null !== $operation[ $flag ] && ! is_bool( $operation[ $flag ] ) ) {
				return __( 'Attribute flags must be true, false or null.', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
			}
		}

		if ( ! array_key_exists( 'value', $operation ) ) {
			return 'clear' === $name ? null : __( 'Each operation needs a value.', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
		}
		$value = $operation['value'];

		if ( in_array( $bulk_type, self::STRING_VALUE_TYPES, true ) ) {
			return is_string( $value ) ? null : __( 'The value must be text.', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
		}
		if ( ! Bulk_Value::is_list( $value ) ) {
			return __( 'The value must be a list.', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
		}
		// Change settings only (#311): switching to it empties the panel's value, so
		// a term here never came from the panel, and no term may reach term creation.
		if ( 'settings' === $name && [] !== $value ) {
			return __( 'Settings-only changes take no terms.', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
		}

		foreach ( $value as $item ) {
			switch ( $bulk_type ) {
				case 'taxonomy':
				case 'attribute':
					// id <= 0 is a term the save creates (the save path's own rule).
					if ( ! is_array( $item ) || ! isset( $item['id'] ) || ! is_int( $item['id'] )
						|| ! isset( $item['name'] ) || ! is_string( $item['name'] ) ) {
						return __( 'Each term needs an integer id and a name.', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
					}
					if ( $item['id'] <= 0 && ( 'remove' === $name || '' === trim( $item['name'] ) ) ) {
						return __( 'A new term needs a name, and can only be added.', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
					}
					break;
				case 'products':
					if ( ! is_array( $item ) || ! isset( $item['id'] ) || ! is_int( $item['id'] ) || $item['id'] <= 0 ) {
						return __( 'Each product needs a positive integer id.', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
					}
					break;
				case 'gallery':
					if ( ! is_int( $item ) || $item <= 0 ) {
						return __( 'Each image needs a positive integer id.', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
					}
					break;
				case 'choices':
					if ( ! is_string( $item ) ) {
						return __( 'Each value must be text.', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
					}
					break;
			}
		}
		return null;
	}

	/**
	 * validateOperations(), rule for rule, in its order.
	 *
	 * @param array  $operation  The operation.
	 * @param array  $definition The field's definition.
	 * @param string $field      Field name.
	 * @param string $name       Operation name.
	 * @param int    $count      Rows in scope.
	 * @return string|null
	 */
	private function panel_error( array $operation, array $definition, string $field, string $name, int $count ): ?string {
		$value     = $operation['value'] ?? '';
		$bulk_type = $definition['bulk_type'];

		switch ( $bulk_type ) {
			case 'taxonomy':
			case 'attribute':
				// Change settings only (#311): no terms, at least one flag override.
				if ( 'settings' === $name ) {
					return null === ( $operation['attr_visible'] ?? null ) && null === ( $operation['attr_variation'] ?? null )
						? __( 'Choose at least one setting to change', 'wpmelon-advanced-bulk-edit-for-woocommerce' )
						: null;
				}
				// An empty Replace all clears; Add / Remove with nothing is a no-op.
				if ( 'set' === $name || [] !== $value ) {
					return null;
				}
				// An attribute row with a setting ticked: point to Change settings only.
				if ( 'attribute' === $bulk_type && ( null !== ( $operation['attr_visible'] ?? null ) || null !== ( $operation['attr_variation'] ?? null ) ) ) {
					/* translators: "Change settings only" is the name of an attribute operation in the Bulk Edit operation menu. */
					return __( 'Select at least one term, or use "Change settings only"', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
				}
				return __( 'Select at least one term', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
			case 'choices':
				// Unlike taxonomy, an empty Replace all is not the clear: Clear is its own operation.
				return [] === $value ? __( 'Select at least one value', 'wpmelon-advanced-bulk-edit-for-woocommerce' ) : null;
			case 'date':
			case 'datetime':
				return 'date_created' === $field ? self::required_datetime_error( $value ) : null;
			case 'image':
				return 'set' === $name && '' === $value ? __( 'Select an image', 'wpmelon-advanced-bulk-edit-for-woocommerce' ) : null;
			case 'products':
				return 'set' !== $name && [] === $value ? __( 'Select at least one product', 'wpmelon-advanced-bulk-edit-for-woocommerce' ) : null;
			case 'gallery':
				return [] === $value ? __( 'Select at least one image', 'wpmelon-advanced-bulk-edit-for-woocommerce' ) : null;
		}

		$text = is_string( $value ) ? $value : '';

		// GTIN Set (#250): a valid GTIN, on a single product only. The panel's
		// short messages, not validateGtin()'s long one.
		if ( 'global_unique_id' === $field && 'set' === $name ) {
			$gtin = Product_Service::normalize_gtin( $text );
			if ( '' !== $gtin && $count > 1 ) {
				return __( 'Each GTIN is unique: select one product', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
			}
			if ( '' !== $text && ! Product_Service::is_valid_gtin_format( $gtin ) ) {
				return __( 'Use digits and hyphens (X only last)', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
			}
		}

		// Slug Set (#213): a non-empty slug on a single product only. WordPress
		// would suffix every published slug after the first (-2, -3, …), each
		// suffix found by probing the ones before it: ~N²/2 queries. JavaScript's
		// trim, like the panel: a whitespace-only value is not refused here, the
		// save rejects it per row, so it never becomes a shared slug.
		if ( 'slug' === $field && 'set' === $name && $count > 1 && '' !== Bulk_Value::trim( $text ) ) {
			return __( 'Each slug is unique: select one product', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
		}

		// The field's own validator (an extension field) is authoritative.
		if ( null !== $definition['validate'] ) {
			$error = ( $definition['validate'] )( $text, $name );
			return is_string( $error ) && '' !== $error ? $error : null;
		}

		if ( ( 'prepend' === $name || 'append' === $name ) && '' === $text ) {
			return __( 'Enter a value', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
		}

		if ( null !== $definition['options'] && 'set' === $name ) {
			if ( '' === $text ) {
				return __( 'Select a value', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
			}
			// Server only: the panel's select cannot send anything else.
			if ( ! in_array( $text, $definition['options'], true ) ) {
				return __( 'Select a value from the list', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
			}
		}

		if ( 'numeric' === $bulk_type ) {
			// An empty Set clears the value.
			if ( '' === $text && 'set' === $name ) {
				return null;
			}
			$error = $this->numeric_error( $field, $name, $text, $definition['label'] );
			if ( null !== $error ) {
				return $error;
			}
		}

		if ( 'find_replace' === $name && ! Bulk_Value::truthy( $operation['find_value'] ?? null ) ) {
			return __( 'Enter a find value', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
		}

		return null;
	}

	/**
	 * validateRequiredDateTime(): Published on cannot be empty, must be
	 * `YYYY-MM-DD` or `YYYY-MM-DD HH:MM:SS`, and a real calendar date. Years
	 * 0–99 fail as they do in the panel, where `new Date( y, m, d )` reads
	 * them as 1900–1999.
	 *
	 * @param mixed $value Value.
	 * @return string|null
	 */
	private static function required_datetime_error( $value ): ?string {
		$text = null === $value ? '' : Bulk_Value::trim( Bulk_Value::to_string( $value ) );
		if ( '' === $text ) {
			return __( 'Published date is required', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
		}
		if ( 1 !== preg_match( '/^([0-9]{4})-([0-9]{2})-([0-9]{2})(?: ([0-9]{2}):([0-9]{2}):([0-9]{2}))?$/D', $text, $match ) ) {
			return __( 'Invalid date. Expected YYYY-MM-DD or YYYY-MM-DD HH:MM:SS', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
		}
		$year = (int) $match[1];
		if ( $year < 100 || ! checkdate( (int) $match[2], (int) $match[3], $year ) ) {
			return __( 'Invalid date', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
		}
		if ( isset( $match[4] ) && ( (int) $match[4] > 23 || (int) $match[5] > 59 || (int) $match[6] > 59 ) ) {
			return __( 'Invalid time', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
		}
		return null;
	}

	/**
	 * validateNumericBulkValue(): a non-empty value; percent off regular at
	 * most 100; deltas positive (menu order whole); Set by the field's rule.
	 *
	 * @param string $field Field name.
	 * @param string $name  Operation name.
	 * @param string $value The value (not empty).
	 * @param string $label The field's label.
	 * @return string|null
	 */
	private function numeric_error( string $field, string $name, string $value, string $label ): ?string {
		if ( '' === $value ) {
			return __( 'Enter a value', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
		}

		$trimmed = Bulk_Value::trim( $value );

		if ( 'decrease_percent_from_regular' === $name ) {
			$percent = Bulk_Value::parse_float_prefix( $trimmed );
			if ( ! is_nan( $percent ) && $percent > 100 ) {
				return __( 'Percentage cannot exceed 100', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
			}
		}

		if ( in_array( $name, Bulk_Field_Registry::DELTA_OPERATIONS, true ) ) {
			if ( 'menu_order' === $field ) {
				return 1 === preg_match( '/^[0-9]+$/D', $trimmed ) ? null : __( 'Must be a positive whole number', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
			}
			return 1 === preg_match( '/^[0-9]+([.,][0-9]{1,4})?$/D', $trimmed ) ? null : __( 'Must be a positive number', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
		}

		// Set. The checks below trim the value themselves.
		if ( 'stock_quantity' === $field ) {
			return '' === $trimmed || 1 === preg_match( '/^-?[0-9]+(\.[0-9]+)?$/D', $trimmed ) ? null : __( 'Must be a valid number', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
		}
		if ( 'menu_order' === $field ) {
			if ( '' === $trimmed ) {
				return null;
			}
			if ( 1 !== preg_match( '/^-?[0-9]+$/D', $trimmed ) ) {
				return __( 'Must be a whole number', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
			}
			$number = (float) $trimmed;
			return $number < Product_Service::MENU_ORDER_MIN || $number > Product_Service::MENU_ORDER_MAX
				? __( 'Must be between -2147483648 and 2147483647', 'wpmelon-advanced-bulk-edit-for-woocommerce' )
				: null;
		}

		$type = $this->registry->field_type( $field );
		if ( 'decimal' === $type ) {
			return '' === $trimmed || 1 === preg_match( '/^[0-9]+(\.[0-9]{1,4}|,[0-9]{1,4})?$/D', $trimmed )
				? null
				/* translators: %s: field label, e.g. "Weight" */
				: sprintf( __( '%s must be a positive number', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), $label );
		}
		if ( 'numeric' === $type ) {
			return '' === $trimmed || 1 === preg_match( '/^-?[0-9]+([.,][0-9]+)?$/D', $trimmed )
				? null
				/* translators: %s: field label */
				: sprintf( __( '%s must be a valid number', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), $label );
		}
		return '' === $trimmed || 1 === preg_match( '/^[0-9]+(\.[0-9]{1,4}|,[0-9]{1,4})?$/D', $trimmed )
			? null
			: __( 'Price must be a positive number (e.g., 29.99)', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
	}
}
