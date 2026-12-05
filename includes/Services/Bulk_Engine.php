<?php
/**
 * The PHP bulk-edit engine.
 *
 * @package WCABE_G2\Services
 */

namespace WCABE_G2\Services;

use WCABE_G2\Helpers\Bulk_Value;

defined( 'ABSPATH' ) || exit;

/**
 * Turns one saved row (in grid vocabulary, as Product_Helper::format_product()
 * / format_variation() return it) plus bulk operations into the payload a grid
 * save would send: `{ field: value }` for Product_Service::batch_update().
 *
 * A port of the TypeScript engine — computeFieldValue() / isFieldApplicable()
 * (utils/bulk-edit-engine.ts; the stock rules come from stockFieldLock() in
 * utils/stock-lock.ts), applyRow() (utils/bulk-apply-compute.ts), and
 * the stage plan and no-op resolution (utils/bulk-edit-validation.ts) — for
 * the server paths of the Change Simulator (design §6). The two engines must
 * produce the same payloads: the golden fixtures in tests/fixtures/bulk-engine/
 * run against both (release-gating). A change to an operation lands in both
 * engines, with its fixtures, in the same change.
 *
 * Saved values only: the server has no pending edits, so a row's current
 * values are its saved ones and the no-op check compares against them.
 * JavaScript semantics (number parsing, toFixed, truthiness) come from
 * Helpers\Bulk_Value and nowhere else.
 *
 * Operations use the server's wire shape: `field`, `operation`, `value`,
 * `find_value`, `attr_visible`, `attr_variation`; any other key is kept for
 * extensions, which publish the keys they read through operation_keys()
 * (Pro: `flags`, `rounding_mode`, `rounding_ending`, `template_pattern`).
 */
class Bulk_Engine {

	/** The operation keys this engine reads. */
	public const WIRE_KEYS = [ 'field', 'operation', 'value', 'find_value', 'attr_visible', 'attr_variation' ];

	/** Fields that Manage stock = No drops (MANAGE_STOCK_DEPENDENT_FIELDS). */
	public const MANAGE_STOCK_DEPENDENT_FIELDS = [ 'stock_quantity', 'backorders' ];

	/**
	 * Fields that Manage stock = Yes drops (MANAGE_STOCK_DERIVED_FIELDS), and
	 * that are skipped wherever WooCommerce derives them (#327): see
	 * stock_status_is_derived().
	 */
	public const DERIVED_STOCK_FIELDS = [ 'stock_status' ];

	/**
	 * Operations for which an EMPTY computed slug is the user's intent: Clear,
	 * or Set with the value left blank. Any other operation that computes ''
	 * would silently regenerate the permalink, so it is invalid.
	 */
	private const EXPLICIT_EMPTY_SLUG_OPERATIONS = [ 'clear', 'set' ];

	/** @var Bulk_Field_Registry */
	private $registry;

	/** @var int The store's price decimals. */
	private $price_decimals;

	/** @var callable|null The modify-computed-value chain, or null for none. */
	private $modify;

	/** @var array{enrich: callable, record: callable}|null The job's row context, or null. */
	private $row_context;

	/** @var string[]|null The variable product types, read once per engine (is_applicable() runs per row and operation). */
	private $variable_types = null;

	/**
	 * @param Bulk_Field_Registry $registry       Field registry.
	 * @param int                 $price_decimals The store's price decimals.
	 * @param array|null          $extensions     From no_extensions() (the default) or extensions_from_filters().
	 */
	public function __construct( Bulk_Field_Registry $registry, int $price_decimals, ?array $extensions = null ) {
		$extensions           = $extensions ?? self::no_extensions();
		$this->registry       = $registry;
		$this->price_decimals = $price_decimals;
		$this->modify         = is_callable( $extensions['modify'] ?? null ) ? $extensions['modify'] : null;
		$this->row_context    = self::is_row_context( $extensions['row_context'] ?? null ) ? $extensions['row_context'] : null;
	}

	/**
	 * The operation keys a bulk job reads, published to the Bulk Edit panel
	 * (#298). The panel offers its all-matching scope only when every key an
	 * operation row sends is in this list: a key nothing reads would otherwise
	 * be dropped silently and the job would write a different value than the
	 * grid computes.
	 *
	 * @return string[]
	 */
	public static function operation_keys(): array {
		/**
		 * Filters the operation keys bulk jobs read. An extension that computes
		 * from an extra key (through `wcabe_g2_bulk_compute_value` or
		 * `wcabe_g2_bulk_modify_computed_value`) adds it here.
		 *
		 * @param string[] $keys The keys; Free's are always kept.
		 */
		$keys = apply_filters( 'wcabe_g2_bulk_job_operation_keys', self::WIRE_KEYS );
		$keys = is_array( $keys ) ? array_filter( $keys, 'is_string' ) : [];
		return array_values( array_unique( array_merge( self::WIRE_KEYS, $keys ) ) );
	}

	/**
	 * No extensions: computed values are not modified and there is no row
	 * context. The engine as the golden fixtures run it, like the Vitest
	 * runner's `{ applyContext: null, modifiers: [] }`.
	 *
	 * @return array{modify: null, row_context: null}
	 */
	public static function no_extensions(): array {
		return [
			'modify'      => null,
			'row_context' => null,
		];
	}

	/**
	 * The extensions one job runs with, from the generic filters (mirrors the
	 * `modifyComputedValue` and `bulkApplyRowContextProvider` registry slots).
	 * Called once per simulate request and once per apply step, so the row
	 * context it returns may keep state only per parent family (a parent and
	 * the variations listed under it, keyed by the parent): the job runs every
	 * family whole and in job order, in both phases, but a family may start a
	 * new request (#297).
	 *
	 * @param array<string, mixed> $job_context What the job knows (its id, scope, …); passed to the row-context filter.
	 * @return array{modify: callable, row_context: array|null}
	 */
	public static function extensions_from_filters( array $job_context ): array {
		/**
		 * Filters the row context of one bulk job (mirrors `bulkApplyRowContextProvider`).
		 *
		 * Return null, or `[ 'enrich' => callable, 'record' => callable ]`:
		 * - `enrich( array $context, array $row ): array` returns the row's
		 *   context with what the extension's operations read (it runs once per
		 *   row, before the operations);
		 * - `record( int $id, string $field, mixed $value ): void` sees every
		 *   valid computed value, in job order.
		 *
		 * @param array|null           $row_context Null by default.
		 * @param array<string, mixed> $job_context The job.
		 */
		$row_context = apply_filters( 'wcabe_g2_bulk_job_row_context', null, $job_context );
		if ( null !== $row_context && ! self::is_row_context( $row_context ) ) {
			_doing_it_wrong(
				__METHOD__,
				esc_html( 'wcabe_g2_bulk_job_row_context must return null or an array with callable "enrich" and "record".' ),
				'1.0.0'
			);
			$row_context = null;
		}

		return [
			'modify'      => static function ( $value, array $operation, array $context ) {
				/**
				 * Filters a computed bulk value before it is normalised and
				 * validated (mirrors the `modifyComputedValue` chain; hook
				 * priority sets the order).
				 *
				 * @param mixed                $value     The computed value.
				 * @param array<string, mixed> $operation The operation.
				 * @param array{field: string, is_price_field: bool, decimals: int} $context
				 */
				return apply_filters( 'wcabe_g2_bulk_modify_computed_value', $value, $operation, $context );
			},
			'row_context' => $row_context,
		];
	}

	/**
	 * Whether this engine runs a row context. An apply step then recomputes
	 * every row of a family in job order, not only the rows it saves, so the
	 * context sees what it saw during the preview (Bulk_Job_Service, #297).
	 *
	 * @return bool
	 */
	public function has_row_context(): bool {
		return null !== $this->row_context;
	}

	/**
	 * @param mixed $row_context Candidate row context.
	 * @return bool
	 */
	private static function is_row_context( $row_context ): bool {
		return is_array( $row_context )
			&& is_callable( $row_context['enrich'] ?? null )
			&& is_callable( $row_context['record'] ?? null );
	}

	/**
	 * Run every operation on one saved row and decide its payload.
	 *
	 * @param array<string, mixed>              $row        The saved row; `id` and `type` required.
	 * @param array<int, array<string, mixed>> $operations Operations in order.
	 * @param int                               $index      The row's position in the job (`__selectionIndex`).
	 * @return array{changes: array<string, mixed>, unchanged: bool, invalid: array<int, array{field: string, value: mixed, operation: string, message: string}>, skipped: string[], uncomputed: string[], reads: array<string, mixed>}
	 *     `changes` is the batch_update() payload. `unchanged`: the row had valid
	 *     results and none changes it. `invalid`: the results that failed
	 *     validation, in computation order. `skipped`: one field per operation
	 *     that does not apply to the row. `uncomputed`: one field per applicable
	 *     operation that computed nothing (a delta on a non-number or an empty
	 *     value, an append of nothing). `reads`: read_set(), the values the result depends on.
	 */
	public function compute_row( array $row, array $operations, int $index ): array {
		$applied  = $this->apply_row( $row, $operations, $index );
		$plan     = $this->stage_plan( $applied['candidates'] );
		$resolved = $this->resolve_row( $row, $plan['stage'] );

		$changes = [];
		foreach ( $resolved['changes'] as $field => $value ) {
			$changes[ $field ] = Bulk_Value::to_wire( $value );
		}

		return [
			'changes'    => $changes,
			'unchanged'  => $resolved['unchanged'],
			'invalid'    => $plan['invalid'],
			'skipped'    => $applied['skipped'],
			'uncomputed' => $applied['uncomputed'],
			'reads'      => self::read_set( $row, $operations, $applied['enriched'] ),
		];
	}

	/**
	 * Every value one row's result can depend on: the bulk job's drift check
	 * (Change Simulator design §8) hashes it at preview and again at apply, and
	 * skips the product when the two differ.
	 *
	 * A static superset of what the engine reads, so it can over-report drift
	 * but never miss it:
	 * - `type` and `manage_stock`: applicability (is_applicable());
	 * - `parent_manages_stock`: a variation's stock status is derived from its
	 *   parent's stock (is_applicable()), so it is read only when an operation
	 *   targets a DERIVED_STOCK_FIELDS field: unrelated jobs must not drift
	 *   when a parent toggles Manage stock;
	 * - each operation's field: its current value, and the no-op comparison;
	 * - `regular_price` under "% off regular";
	 * - `@enriched`: what the row context's `enrich` added to the row or changed
	 *   in it (another product's value, a job counter), when it did.
	 * `id` (linked products drop the product itself) never changes, so it is
	 * left out. A field the row lacks is left out, so it appearing changes the
	 * set. An extension operation computed through `wcabe_g2_bulk_compute_value`
	 * sees the whole context: what it reads beyond its own field must reach this
	 * set through `enrich` (Pro's SKU generator: the parent's SKU, the child
	 * counter, the stored slug).
	 *
	 * @param array<string, mixed>              $row        The saved row.
	 * @param array<int, array<string, mixed>> $operations Operations in order.
	 * @param array<string, mixed>              $enriched   apply_row()'s `enriched`.
	 * @return array<string, mixed> Field => saved value, plus `@enriched`.
	 */
	public static function read_set( array $row, array $operations, array $enriched = [] ): array {
		$fields = [ 'type', 'manage_stock' ];
		foreach ( $operations as $operation ) {
			$field    = Bulk_Value::to_string( $operation['field'] ?? '' );
			$fields[] = $field;
			if ( in_array( $field, self::DERIVED_STOCK_FIELDS, true ) ) {
				$fields[] = 'parent_manages_stock';
			}
			if ( 'decrease_percent_from_regular' === Bulk_Value::to_string( $operation['operation'] ?? '' ) ) {
				$fields[] = 'regular_price';
			}
		}

		$reads = [];
		foreach ( $fields as $field ) {
			if ( '' !== $field && array_key_exists( $field, $row ) ) {
				$reads[ $field ] = $row[ $field ];
			}
		}
		if ( [] !== $enriched ) {
			$reads['@enriched'] = $enriched;
		}
		return $reads;
	}

	/**
	 * Whether an operation on `$field` applies to a product type
	 * (isFieldApplicable()): the field is editable for the type, stock quantity
	 * and backorders need managed stock, and stock status must not be one
	 * WooCommerce derives (#327, stock_status_is_derived()).
	 *
	 * @param string $product_type         Product type.
	 * @param string $field                Field name.
	 * @param bool   $manage_stock         Whether the row manages stock.
	 * @param bool   $parent_manages_stock Whether a variation's parent manages stock (the variation then uses it).
	 * @return bool
	 */
	public function is_applicable( string $product_type, string $field, bool $manage_stock, bool $parent_manages_stock = false ): bool {
		if ( ! in_array( $field, $this->registry->editable_fields( $product_type ), true ) ) {
			return false;
		}
		if ( in_array( $field, self::MANAGE_STOCK_DEPENDENT_FIELDS, true ) && ! $manage_stock ) {
			return false;
		}
		if ( in_array( $field, self::DERIVED_STOCK_FIELDS, true )
			&& $this->stock_status_is_derived( $product_type, $manage_stock, $parent_manages_stock ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Whether an operation's VALUE applies to a row the field applies to
	 * (operationAppliesToRow()). The one value-dependent case (#392): "Same as
	 * parent" exists for a variation's tax class only, so it does not apply to
	 * any other row, which is left as it is.
	 *
	 * @param string               $product_type The row's type.
	 * @param array<string, mixed> $operation    The operation.
	 */
	public static function operation_applies( string $product_type, array $operation ): bool {
		return ! ( 'product_tax_class' === ( $operation['field'] ?? null )
			&& 'set' === ( $operation['operation'] ?? null )
			&& Bulk_Field_Registry::TAX_CLASS_PARENT === ( $operation['value'] ?? null )
			&& 'variation' !== $product_type );
	}

	/**
	 * Whether WooCommerce sets the row's stock status itself, so a manual value
	 * would be overwritten on save (#327; stockFieldLock()): External is always
	 * in stock, a product that manages stock derives it from its quantity, a
	 * variation using its parent's stock derives it from the parent's, and a
	 * variable parent derives it from its variations (or from its own stock).
	 *
	 * @param string $product_type         Product type.
	 * @param bool   $manage_stock         Whether the row manages stock.
	 * @param bool   $parent_manages_stock Whether a variation's parent manages stock.
	 * @return bool
	 */
	private function stock_status_is_derived( string $product_type, bool $manage_stock, bool $parent_manages_stock ): bool {
		if ( 'external' === $product_type || $manage_stock ) {
			return true;
		}
		if ( 'variation' === $product_type ) {
			return $parent_manages_stock;
		}
		if ( null === $this->variable_types ) {
			$this->variable_types = Product_Service::get_variable_product_types();
		}
		return in_array( $product_type, $this->variable_types, true );
	}

	/**
	 * Every operation on one row, in order (applyRow()). Later operations read
	 * earlier valid results; an invalid result is a candidate but never feeds
	 * the context or the row-context record.
	 *
	 * @param array<string, mixed>              $row        The saved row.
	 * @param array<int, array<string, mixed>> $operations Operations in order.
	 * @param int                               $index      The row's position in the job.
	 * @return array{candidates: array<int, array{field: string, value: mixed, operation: string, message: ?string}>, skipped: string[], uncomputed: string[], enriched: array<string, mixed>}
	 *     `uncomputed`: one field per applicable operation that computed nothing.
	 *     `enriched`: the context keys the row context's `enrich` added or
	 *     changed (empty without a row context).
	 */
	public function apply_row( array $row, array $operations, int $index ): array {
		$context                     = $row;
		$context['__selectionIndex'] = $index;
		$enriched                    = [];
		if ( null !== $this->row_context ) {
			$returned = ( $this->row_context['enrich'] )( $context, $row );
			$context  = is_array( $returned ) ? $returned : $context;
			foreach ( $context as $key => $value ) {
				if ( '__selectionIndex' !== $key && ( ! array_key_exists( $key, $row ) || $row[ $key ] !== $value ) ) {
					$enriched[ $key ] = $value;
				}
			}
		}

		$type       = Bulk_Value::to_string( array_key_exists( 'type', $row ) ? $row['type'] : Bulk_Value::undefined() );
		$candidates = [];
		$skipped    = [];
		$uncomputed = [];

		foreach ( $operations as $operation ) {
			$field = Bulk_Value::to_string( $operation['field'] ?? '' );
			$name  = Bulk_Value::to_string( $operation['operation'] ?? '' );

			$manage_stock = array_key_exists( 'manage_stock', $context ) ? $context['manage_stock'] : null;
			$parent_stock = array_key_exists( 'parent_manages_stock', $context ) ? $context['parent_manages_stock'] : null;
			if ( ! $this->is_applicable( $type, $field, Bulk_Value::truthy( $manage_stock ), Bulk_Value::truthy( $parent_stock ) )
				|| ! self::operation_applies( $type, $operation ) ) {
				$skipped[] = $field;
				continue;
			}

			$current = array_key_exists( $field, $context ) ? $context[ $field ] : Bulk_Value::undefined();
			$value   = $this->compute( $current, $operation, $context );
			if ( Bulk_Value::is_undefined( $value ) ) {
				$uncomputed[] = $field;
				continue;
			}
			// An extension operation that could not compute (a PCRE limit, Pro's
			// SKU pad cap): an invalid result with its message, nothing else.
			if ( $value instanceof \WP_Error ) {
				$candidates[] = [
					'field'     => $field,
					'value'     => null,
					'operation' => $name,
					'message'   => $value->get_error_message(),
				];
				continue;
			}

			if ( null !== $this->modify ) {
				$value = ( $this->modify )(
					$value,
					$operation,
					[
						'field'          => $field,
						'is_price_field' => 'price' === $this->registry->field_type( $field ),
						'decimals'       => $this->price_decimals,
					]
				);
				if ( Bulk_Value::is_undefined( $value ) ) {
					$uncomputed[] = $field;
					continue;
				}
			}
			// Select values arrive as 'true' / 'false'.
			if ( 'boolean' === $this->registry->field_type( $field ) ) {
				$value = 'true' === $value || true === $value;
			}
			if ( 'image_id' === $field ) {
				$value = Bulk_Value::parse_int( Bulk_Value::to_string( $value ) ) ?: 0;
			}

			// Normalised before validation, so the payload is what the server stores.
			$value        = $this->normalize_computed_value( $field, $value );
			$message      = $this->validate_computed_value( $field, $value, $name );
			$candidates[] = [
				'field'     => $field,
				'value'     => $value,
				'operation' => $name,
				'message'   => $message,
			];
			if ( null !== $message ) {
				continue;
			}

			if ( null !== $this->row_context ) {
				( $this->row_context['record'] )( $row['id'] ?? null, $field, $value );
			}
			$context[ $field ] = $value;
		}

		return [
			'candidates' => $candidates,
			'skipped'    => $skipped,
			'uncomputed' => $uncomputed,
			'enriched'   => $enriched,
		];
	}

	/**
	 * Split candidates into the ones to stage and the invalid ones
	 * (buildValidatedStagePlan()).
	 *
	 * @param array<int, array{field: string, value: mixed, operation: string, message: ?string}> $candidates From apply_row().
	 * @return array{stage: array<int, array{field: string, value: mixed, operation: string}>, invalid: array<int, array{field: string, value: mixed, operation: string, message: string}>}
	 */
	public function stage_plan( array $candidates ): array {
		$plan = [
			'stage'   => [],
			'invalid' => [],
		];
		foreach ( $candidates as $candidate ) {
			$message = $candidate['message'];
			unset( $candidate['message'] );
			if ( null === $message ) {
				$plan['stage'][] = $candidate;
			} else {
				$candidate['message'] = $message;
				$plan['invalid'][]    = $candidate;
			}
		}
		return $plan;
	}

	/**
	 * Drop the staged results that would not change the saved row
	 * (resolveBulkNoOps(), with no pending edits). The last result per field
	 * wins; a final Manage stock = No drops stock quantity and backorders, and a
	 * final Manage stock = Yes drops stock status (WooCommerce derives it then);
	 * a field whose comparison is undecided (null) always stages.
	 *
	 * @param array<string, mixed>                                             $row    The saved row.
	 * @param array<int, array{field: string, value: mixed, operation: string}> $staged From stage_plan().
	 * @return array{changes: array<string, mixed>, unchanged: bool}
	 */
	public function resolve_row( array $row, array $staged ): array {
		// Re-assigning a key keeps its first position, as a JavaScript Map does.
		$finals = [];
		foreach ( $staged as $candidate ) {
			$finals[ $candidate['field'] ] = $candidate['value'];
		}
		if ( [] === $finals ) {
			return [
				'changes'   => [],
				'unchanged' => false,
			];
		}

		if ( array_key_exists( 'manage_stock', $finals ) && false === $finals['manage_stock'] ) {
			foreach ( self::MANAGE_STOCK_DEPENDENT_FIELDS as $dependent ) {
				unset( $finals[ $dependent ] );
			}
		}
		if ( array_key_exists( 'manage_stock', $finals ) && true === $finals['manage_stock'] ) {
			foreach ( self::DERIVED_STOCK_FIELDS as $derived ) {
				unset( $finals[ $derived ] );
			}
		}

		$changes = [];
		foreach ( $finals as $field => $value ) {
			$saved = array_key_exists( $field, $row ) ? $row[ $field ] : Bulk_Value::undefined();
			if ( false !== $this->compare_field_value( (string) $field, $saved, $value ) ) {
				$changes[ $field ] = $value;
			}
		}

		return [
			'changes'   => $changes,
			'unchanged' => [] === $changes,
		];
	}

	/**
	 * One operation on one value (computeFieldValue()). Returns
	 * Bulk_Value::undefined() when the operation computes nothing.
	 *
	 * @param mixed                $current   The field's current value (Bulk_Value::undefined() when the row lacks it).
	 * @param array<string, mixed> $operation The operation.
	 * @param array<string, mixed> $context   The row context: the row, with earlier valid results.
	 * @return mixed
	 */
	public function compute( $current, array $operation, array $context ) {
		$field     = Bulk_Value::to_string( $operation['field'] ?? '' );
		$value     = array_key_exists( 'value', $operation ) ? $operation['value'] : Bulk_Value::undefined();
		$type      = $this->registry->field_type( $field );
		$undefined = Bulk_Value::undefined();
		$name      = $operation['operation'] ?? null;

		switch ( is_string( $name ) ? $name : '' ) {
			case 'set':
				// Multi-choice "Replace all": the chosen keys.
				if ( 'choices' === $type ) {
					return Bulk_Value::is_list( $value ) ? $value : [];
				}
				if ( 'attribute' === $type ) {
					return $this->wrap_attribute_value( Bulk_Value::is_list( $value ) ? $value : [], $current, $operation );
				}
				// Linked products: an empty list is the clear; the row itself is dropped.
				if ( 'products' === $type ) {
					if ( ! Bulk_Value::is_list( $value ) ) {
						return [];
					}
					$self_id = self::self_id( $context );
					$kept    = [];
					foreach ( $value as $ref ) {
						if ( ! Bulk_Value::strict_equals( self::item_id( $ref ), $self_id ) ) {
							$kept[] = $ref;
						}
					}
					return $kept;
				}
				// menu_order has no "unset" state: an empty Set means 0.
				if ( 'menu_order' === $field && ( '' === $value || null === $value || Bulk_Value::is_undefined( $value ) ) ) {
					return 0;
				}
				if ( 'shipping_class' === $field ) {
					$slug = is_string( $value ) ? $value : '';
					return Bulk_Field_Registry::SHIPPING_CLASS_BULK_NONE === $slug ? '' : $slug;
				}
				// Tax class (#392): the panel's Standard sentinel is '' on the wire.
				if ( 'product_tax_class' === $field ) {
					$slug = is_string( $value ) ? $value : '';
					return Bulk_Field_Registry::TAX_CLASS_BULK_STANDARD === $slug ? '' : $slug;
				}
				return $value;

			case 'prepend':
				if ( ! Bulk_Value::truthy( $value ) ) {
					return $undefined;
				}
				return Bulk_Value::to_string( $value ) . self::current_string( $current );

			case 'append':
				if ( ! Bulk_Value::truthy( $value ) ) {
					return $undefined;
				}
				return self::current_string( $current ) . Bulk_Value::to_string( $value );

			case 'find_replace':
				$find = array_key_exists( 'find_value', $operation ) ? $operation['find_value'] : $undefined;
				if ( ! Bulk_Value::truthy( $find ) ) {
					return $current;
				}
				// split( find ).join( replacement ): literal, every occurrence, left to right.
				return str_replace(
					Bulk_Value::to_string( $find ),
					is_string( $value ) ? $value : '',
					self::current_string( $current )
				);

			case 'clear':
				if ( 'image_id' === $field ) {
					return 0;
				}
				if ( 'choices' === $type || 'gallery_image_ids' === $field ) {
					return [];
				}
				return '';

			case 'add':
				return $this->compute_add( $field, $type, $current, $value, $operation, $context );

			case 'remove':
				return $this->compute_remove( $type, $current, $value, $operation );

			case 'settings':
				// Attribute "Change settings only" (#311): the flag overrides on the terms
				// the row already has; the value is ignored. A row without the attribute
				// computes nothing — flags alone would save as no attribute at all.
				if ( 'attribute' !== $type || ! self::is_attribute_value( $current ) || [] === $current['terms'] ) {
					return $undefined;
				}
				return $this->wrap_attribute_value( $current['terms'], $current, $operation );

			case 'increase_value':
			case 'decrease_value':
			case 'increase_percent':
			case 'decrease_percent':
				return $this->compute_delta( $name, $field, $current, $value );

			case 'decrease_percent_from_regular':
				$regular = Bulk_Value::parse_decimal_number( array_key_exists( 'regular_price', $context ) ? $context['regular_price'] : null );
				$percent = Bulk_Value::parse_decimal_number( $value );
				if ( null === $regular || null === $percent ) {
					return $undefined;
				}
				$result = $regular * ( 1 - $percent / 100 );
				return self::format_fixed( $result < 0 ? 0.0 : $result, $this->price_decimals );

			default:
				/**
				 * Computes an operation Free does not know (mirrors the
				 * `bulkOperations` registry slot): Pro's regex replace and SKU
				 * generator. Return null to leave the value unchanged, like
				 * TypeScript's `result ?? currentValue`. Server only: return a
				 * WP_Error when the operation cannot compute at all (a PCRE
				 * limit), and the result is invalid with its message. The
				 * message must not quote the value or the operation's input.
				 *
				 * @param mixed|null           $result         Null by default.
				 * @param mixed                $current        The current value (Bulk_Value::undefined() when the row lacks the field).
				 * @param array<string, mixed> $operation      The operation.
				 * @param array<string, mixed> $context        The row context.
				 * @param int                  $price_decimals The store's price decimals.
				 */
				$result = apply_filters( 'wcabe_g2_bulk_compute_value', null, $current, $operation, $context, $this->price_decimals );
				return null === $result || Bulk_Value::is_undefined( $result ) ? $current : $result;
		}
	}

	/**
	 * `add`: merge into a multi-choice, gallery, linked-products, attribute or
	 * taxonomy list, keeping the current order and appending new members.
	 *
	 * @return mixed
	 */
	private function compute_add( string $field, ?string $type, $current, $value, array $operation, array $context ) {
		// Multi-choice: keep the row's keys (a key that is no longer a choice
		// included) and append the new ones.
		if ( 'choices' === $type ) {
			$merged  = self::choice_keys( $current );
			$present = [];
			foreach ( $merged as $key ) {
				$present[ 'k' . $key ] = true;
			}
			foreach ( self::choice_keys( $value ) as $key ) {
				if ( isset( $present[ 'k' . $key ] ) ) {
					continue;
				}
				$merged[]              = $key;
				$present[ 'k' . $key ] = true;
			}
			return $merged;
		}

		if ( 'gallery_image_ids' === $field ) {
			$merged = Bulk_Value::is_list( $current ) ? $current : [];
			$seen   = [];
			foreach ( $merged as $id ) {
				$seen[ Bulk_Value::same_value_zero_key( $id ) ] = true;
			}
			foreach ( Bulk_Value::is_list( $value ) ? $value : [] as $id ) {
				$key = Bulk_Value::same_value_zero_key( $id );
				if ( ! isset( $seen[ $key ] ) ) {
					$merged[]     = $id;
					$seen[ $key ] = true;
				}
			}
			return $merged;
		}

		// Linked products: append at the end, dedupe by id, drop the row itself.
		// A row without the list (a variation) computes nothing: never a replace.
		if ( 'products' === $type ) {
			if ( ! Bulk_Value::is_list( $value ) || ! Bulk_Value::is_list( $current ) ) {
				return $current;
			}
			$self_id = self::self_id( $context );
			$merged  = $current;
			$seen    = self::id_keys( $current );
			foreach ( $value as $ref ) {
				$id = self::item_id( $ref );
				$key = Bulk_Value::same_value_zero_key( $id );
				if ( Bulk_Value::strict_equals( $id, $self_id ) || isset( $seen[ $key ] ) ) {
					continue;
				}
				$merged[]     = $ref;
				$seen[ $key ] = true;
			}
			return $merged;
		}

		if ( ! Bulk_Value::is_list( $value ) ) {
			return $current;
		}

		$base   = 'attribute' === $type ? self::attribute_terms( $current ) : ( Bulk_Value::is_list( $current ) ? $current : [] );
		$merged = $base;
		$seen   = self::id_keys( $base );
		foreach ( $value as $item ) {
			$key = Bulk_Value::same_value_zero_key( self::item_id( $item ) );
			if ( ! isset( $seen[ $key ] ) ) {
				$merged[]     = $item;
				$seen[ $key ] = true;
			}
		}
		return 'attribute' === $type ? $this->wrap_attribute_value( $merged, $current, $operation ) : $merged;
	}

	/**
	 * `remove`: filter a multi-choice, linked-products, attribute or taxonomy
	 * list in place; the survivors keep their order.
	 *
	 * @return mixed
	 */
	private function compute_remove( ?string $type, $current, $value, array $operation ) {
		if ( 'choices' === $type ) {
			$remove = [];
			foreach ( self::choice_keys( $value ) as $key ) {
				$remove[ 'k' . $key ] = true;
			}
			$kept = [];
			foreach ( self::choice_keys( $current ) as $key ) {
				if ( ! isset( $remove[ 'k' . $key ] ) ) {
					$kept[] = $key;
				}
			}
			return $kept;
		}

		if ( 'attribute' === $type ) {
			if ( ! Bulk_Value::is_list( $value ) ) {
				return $current;
			}
			return $this->wrap_attribute_value( self::without_ids( self::attribute_terms( $current ), $value ), $current, $operation );
		}

		// Linked products and taxonomies.
		if ( ! Bulk_Value::is_list( $value ) || ! Bulk_Value::is_list( $current ) ) {
			return $current;
		}
		return self::without_ids( $current, $value );
	}

	/**
	 * `increase_*` / `decrease_*`: arithmetic on the parsed current value, in
	 * the TypeScript order of operations so the doubles are identical. Prices
	 * clamp at 0 on the way down; other numbers do not.
	 *
	 * @return mixed
	 */
	private function compute_delta( string $name, string $field, $current, $value ) {
		$number = Bulk_Value::parse_decimal_number( $current );
		$delta  = Bulk_Value::parse_decimal_number( $value );
		if ( null === $number || null === $delta ) {
			return Bulk_Value::undefined();
		}

		$is_price = 'price' === $this->registry->field_type( $field );
		switch ( $name ) {
			case 'increase_value':
				$result = $number + $delta;
				break;
			case 'decrease_value':
				$result = $number - $delta;
				break;
			case 'increase_percent':
				$result = $number * ( 1 + $delta / 100 );
				break;
			default:
				$result = $number * ( 1 - $delta / 100 );
		}
		// Math.max( 0, result ), never max(): PHP's max() would return int 0.
		if ( $is_price && 'increase_value' !== $name && 'increase_percent' !== $name && $result < 0 ) {
			$result = 0.0;
		}

		return self::format_fixed( $result, $is_price ? $this->price_decimals : 4 );
	}

	/**
	 * parseFloat( n.toFixed( digits ) ).toString(): rounded by toFixed, then
	 * trailing zeros and the dot dropped (`10.50` → `10.5`, `-0` → `0`).
	 *
	 * @param float $number Number.
	 * @param int   $digits Fraction digits.
	 * @return string
	 */
	private static function format_fixed( float $number, int $digits ): string {
		return Bulk_Value::number_to_string( Bulk_Value::parse_float_prefix( Bulk_Value::to_fixed( $number, $digits ) ) );
	}

	/**
	 * An attribute value `{ terms, visible, variation }`. Adding terms to a
	 * product without the attribute turns `visible` on unless the operation
	 * overrides it; null overrides keep the current flags.
	 *
	 * @param array                $terms     The new term list.
	 * @param mixed                $current   The current value.
	 * @param array<string, mixed> $operation The operation.
	 * @return array{terms: array, visible: mixed, variation: mixed}
	 */
	private function wrap_attribute_value( array $terms, $current, array $operation ): array {
		$base = self::is_attribute_value( $current )
			? $current
			: [
				'terms'     => [],
				'visible'   => false,
				'variation' => false,
			];

		$visible_override   = $operation['attr_visible'] ?? null;
		$variation_override = $operation['attr_variation'] ?? null;

		if ( null !== $visible_override && ! Bulk_Value::is_undefined( $visible_override ) ) {
			$visible = $visible_override;
		} elseif ( [] === $base['terms'] && [] !== $terms ) {
			$visible = true;
		} else {
			$visible = $base['visible'];
		}

		return [
			'terms'     => $terms,
			'visible'   => $visible,
			'variation' => null !== $variation_override && ! Bulk_Value::is_undefined( $variation_override )
				? $variation_override
				: ( array_key_exists( 'variation', $base ) ? $base['variation'] : Bulk_Value::undefined() ),
		];
	}

	/**
	 * isAttributeValue(): an object with a `terms` list and a `visible` key.
	 *
	 * @param mixed $value Any value.
	 * @return bool
	 */
	private static function is_attribute_value( $value ): bool {
		return is_array( $value )
			&& array_key_exists( 'terms', $value )
			&& Bulk_Value::is_list( $value['terms'] )
			&& array_key_exists( 'visible', $value )
			&& ! Bulk_Value::is_list( $value );
	}

	/**
	 * The term list of an attribute value, of a plain list, or [].
	 *
	 * @param mixed $value Any value.
	 * @return array
	 */
	private static function attribute_terms( $value ): array {
		if ( self::is_attribute_value( $value ) ) {
			return $value['terms'];
		}
		return Bulk_Value::is_list( $value ) ? $value : [];
	}

	/**
	 * toChoiceKeys(): any stored or requested value as a list of string keys.
	 *
	 * @param mixed $value Any value.
	 * @return string[]
	 */
	private static function choice_keys( $value ): array {
		if ( null === $value || '' === $value || Bulk_Value::is_undefined( $value ) ) {
			return [];
		}
		if ( Bulk_Value::is_list( $value ) ) {
			return array_map( [ Bulk_Value::class, 'to_string' ], $value );
		}
		return [ Bulk_Value::to_string( $value ) ];
	}

	/**
	 * `item.id`: the id of a term or product reference, or `undefined`.
	 *
	 * @param mixed $item List item.
	 * @return mixed
	 */
	private static function item_id( $item ) {
		return is_array( $item ) && array_key_exists( 'id', $item ) ? $item['id'] : Bulk_Value::undefined();
	}

	/**
	 * `typeof rowContext.id === 'number' ? rowContext.id : undefined`.
	 *
	 * @param array<string, mixed> $context Row context.
	 * @return mixed
	 */
	private static function self_id( array $context ) {
		$id = $context['id'] ?? null;
		return is_int( $id ) || is_float( $id ) ? $id : Bulk_Value::undefined();
	}

	/**
	 * Set membership keys of the items' ids.
	 *
	 * @param array $items List items.
	 * @return array<string, true>
	 */
	private static function id_keys( array $items ): array {
		$keys = [];
		foreach ( $items as $item ) {
			$keys[ Bulk_Value::same_value_zero_key( self::item_id( $item ) ) ] = true;
		}
		return $keys;
	}

	/**
	 * The items whose id is not among the removal list's ids, in order.
	 *
	 * @param array $items  List items.
	 * @param array $remove Items to remove.
	 * @return array
	 */
	private static function without_ids( array $items, array $remove ): array {
		$drop = self::id_keys( $remove );
		$kept = [];
		foreach ( $items as $item ) {
			if ( ! isset( $drop[ Bulk_Value::same_value_zero_key( self::item_id( $item ) ) ] ) ) {
				$kept[] = $item;
			}
		}
		return $kept;
	}

	/**
	 * currentString(): '' for null and `undefined`, else String( value ).
	 *
	 * @param mixed $value Any value.
	 * @return string
	 */
	private static function current_string( $value ): string {
		return null === $value || Bulk_Value::is_undefined( $value ) ? '' : Bulk_Value::to_string( $value );
	}

	/**
	 * Normalise a computed value before validation and staging, so the payload
	 * is what the server will store (normalizeComputedValue()): Product URL is
	 * trimmed (esc_url_raw() would encode a trailing space), and a GTIN loses
	 * its whitespace (set_global_unique_id() strips it anyway).
	 *
	 * @param string $field Field name.
	 * @param mixed  $value Computed value.
	 * @return mixed
	 */
	public function normalize_computed_value( string $field, $value ) {
		if ( 'product_url' === $field && is_string( $value ) ) {
			return Bulk_Value::trim( $value );
		}
		if ( 'global_unique_id' === $field && is_string( $value ) ) {
			return Product_Service::normalize_gtin( $value );
		}
		return $value;
	}

	/**
	 * Validate one computed value (validateComputedValue()). Fields without a
	 * computed-value rule always pass.
	 *
	 * @param string $field     Field name.
	 * @param mixed  $value     Normalised computed value.
	 * @param string $operation The operation that computed it.
	 * @return string|null The error, or null when valid.
	 */
	public function validate_computed_value( string $field, $value, string $operation ): ?string {
		switch ( $field ) {
			case 'product_url':
				return self::url_error( $value );
			case 'slug':
				return self::slug_error( $value, $operation );
			case 'global_unique_id':
				return self::gtin_error( $value );
		}
		return null;
	}

	/**
	 * validateUrl(): empty and schemeless values pass (WordPress normalises
	 * them); a scheme must be one of wp_allowed_protocols(), the list the
	 * client gets as `allowedProtocols`.
	 *
	 * @param mixed $value Value.
	 * @return string|null
	 */
	private static function url_error( $value ): ?string {
		if ( null === $value || '' === $value || Bulk_Value::is_undefined( $value ) ) {
			return null;
		}
		$url = Bulk_Value::trim( Bulk_Value::to_string( $value ) );
		if ( '' === $url || 1 !== preg_match( '/^([a-z][a-z0-9+.\-]*):/i', $url, $match ) ) {
			return null;
		}
		if ( in_array( strtolower( $match[1] ), wp_allowed_protocols(), true ) ) {
			return null;
		}
		return __( 'URL uses a protocol that is not allowed', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
	}

	/**
	 * validateComputedSlug(): a computed empty slug is invalid unless the
	 * operation asked for it, and a slug that WordPress's 200-byte cap would
	 * provably change is invalid (validateSlugLength(): only the ASCII class
	 * whose encoded length is exact; the save path checks the rest).
	 *
	 * @param mixed  $value     Value.
	 * @param string $operation Operation.
	 * @return string|null
	 */
	private static function slug_error( $value, string $operation ): ?string {
		if ( '' === $value && ! in_array( $operation, self::EXPLICIT_EMPTY_SLUG_OPERATIONS, true ) ) {
			return __( 'This would leave the slug empty. Use "Clear" to regenerate it from the title.', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
		}
		if ( null === $value || '' === $value || Bulk_Value::is_undefined( $value ) ) {
			return null;
		}
		$slug = Bulk_Value::to_string( $value );
		// slugExactEncodedBytes(): one byte per character for printable ASCII
		// without `<`, `%` and `---`; anything else cannot be measured here.
		if ( false !== strpos( $slug, '---' ) || 1 !== preg_match( '/^[\x20-\x7E]*$/D', $slug ) || 1 === preg_match( '/[<%]/', $slug ) ) {
			return null;
		}
		if ( strlen( $slug ) > Product_Service::SLUG_MAX_BYTES
			&& 1 === preg_match( Product_Service::SLUG_KEPT_TAIL_PATTERN, substr( $slug, Product_Service::SLUG_MAX_BYTES ) ) ) {
			return __( 'Slug is too long after URL encoding. Shorten it and try again.', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
		}
		return null;
	}

	/**
	 * validateGtin(): digits and hyphens, an X only last, whitespace ignored.
	 *
	 * @param mixed $value Value.
	 * @return string|null
	 */
	private static function gtin_error( $value ): ?string {
		if ( null === $value || '' === $value || Bulk_Value::is_undefined( $value ) ) {
			return null;
		}
		$raw = is_string( $value ) || is_int( $value ) || is_float( $value ) ? Bulk_Value::to_string( $value ) : null;
		if ( null !== $raw && Product_Service::is_valid_gtin_format( Product_Service::normalize_gtin( $raw ) ) ) {
			return null;
		}
		return sprintf(
			/* translators: %s: the entered GTIN / UPC / EAN / ISBN value */
			__( 'GTIN "%s" is not valid. Use digits and hyphens only; an X is allowed only as the last character.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
			$raw ?? ''
		);
	}

	/**
	 * Bulk Edit's no-op comparison (compareBulkFieldValue()): false only when
	 * writing `$next` provably leaves the saved value as it is; null when there
	 * is no comparison, which always stages.
	 *
	 * - projected fields: the row value is not the stored value → null;
	 * - text / html / date / select and extension `numeric`: exact strings;
	 * - native price / decimal / integer: canonical decimal strings, so
	 *   '19.990' over '19.99' is a no-op but distinct long digit strings are not;
	 * - the rest (compareFieldValue()): images, gallery, booleans, taxonomies,
	 *   attributes, linked products and choices compare structurally, and a
	 *   field with no type has no comparison.
	 *
	 * @param string $field    Field name.
	 * @param mixed  $original Saved value (Bulk_Value::undefined() when absent).
	 * @param mixed  $next     Computed value.
	 * @return bool|null True when it changes the field.
	 */
	public function compare_field_value( string $field, $original, $next ): ?bool {
		if ( $this->registry->is_projected( $field ) ) {
			return null;
		}

		$type = $this->registry->field_type( $field );
		if ( 'image_id' !== $field ) {
			if ( in_array( $type, [ 'text', 'html', 'date', 'select', 'numeric' ], true ) ) {
				return ! self::same_scalar( $original, $next );
			}
			if ( in_array( $type, [ 'price', 'decimal', 'integer' ], true ) ) {
				return ! self::same_native_number( $original, $next );
			}
		}

		if ( 'gallery_image_ids' === $field ) {
			return ! self::ordered_ids_equal( $original, $next );
		}
		if ( 'image_id' === $field ) {
			return self::image_id( $original ) !== self::image_id( $next );
		}

		switch ( $type ) {
			case 'boolean':
				return Bulk_Value::truthy( $original ) !== Bulk_Value::truthy( $next );
			case 'taxonomy':
				return ! self::same_sorted_ids( self::list_ids( $original ), self::list_ids( $next ) );
			case 'attribute':
				return self::attribute_changed( $original, $next );
			case 'products':
				return ! self::same_ids( self::product_ref_ids( $original ), self::product_ref_ids( $next ) );
			case 'choices':
				return ! self::same_choice_keys( $original, $next );
		}
		// No type (an unknown field): no comparison.
		return null;
	}

	/**
	 * canonicalDecimal(): the canonical string of a plain decimal, or null.
	 * String work only, so distinct long digit strings stay distinct; leading
	 * integer zeros and trailing fraction zeros drop, and '-0' is '0'.
	 *
	 * @param mixed $value Any value.
	 * @return string|null
	 */
	public static function canonical_decimal( $value ): ?string {
		if ( ! is_string( $value ) && ! is_int( $value ) && ! is_float( $value ) ) {
			return null;
		}
		if ( 1 !== preg_match( '/^(-?)([0-9]+)(?:\.([0-9]+))?$/D', Bulk_Value::to_string( $value ), $match ) ) {
			return null;
		}
		$integer  = ltrim( $match[2], '0' );
		$integer  = '' === $integer ? '0' : $integer;
		$fraction = rtrim( $match[3] ?? '', '0' );
		$digits   = '' === $fraction ? $integer : $integer . '.' . $fraction;
		return '-' === $match[1] && '0' !== $digits ? '-' . $digits : $digits;
	}

	/**
	 * @param mixed $value Any value.
	 * @return bool
	 */
	private static function is_blank( $value ): bool {
		return null === $value || '' === $value || Bulk_Value::is_undefined( $value );
	}

	/**
	 * sameScalar(): exact string equality; only null / `undefined` / '' are
	 * equivalent. Never trims.
	 *
	 * @return bool
	 */
	private static function same_scalar( $original, $next ): bool {
		if ( self::is_blank( $original ) || self::is_blank( $next ) ) {
			return self::is_blank( $original ) && self::is_blank( $next );
		}
		if ( ! is_scalar( $original ) || ! is_scalar( $next ) ) {
			return false;
		}
		return Bulk_Value::to_string( $original ) === Bulk_Value::to_string( $next );
	}

	/**
	 * sameNativeNumber(): sameScalar(), except two plain decimals compare by
	 * their canonical strings.
	 *
	 * @return bool
	 */
	private static function same_native_number( $original, $next ): bool {
		if ( self::is_blank( $original ) || self::is_blank( $next ) ) {
			return self::is_blank( $original ) && self::is_blank( $next );
		}
		$a = self::canonical_decimal( $original );
		$b = self::canonical_decimal( $next );
		return null !== $a && null !== $b ? $a === $b : self::same_scalar( $original, $next );
	}

	/**
	 * The featured image id as the picker compares it: Number(), with anything
	 * not a positive finite number reading as 0 ("no image").
	 *
	 * @param mixed $value Any value.
	 * @return float
	 */
	private static function image_id( $value ): float {
		$number = Bulk_Value::to_number( $value );
		return is_finite( $number ) && $number > 0 ? $number : 0.0;
	}

	/**
	 * orderedIdsEqual(): the gallery's ids, Number()-coerced, in order.
	 *
	 * @return bool
	 */
	private static function ordered_ids_equal( $a, $b ): bool {
		$left  = Bulk_Value::is_list( $a ) ? array_map( [ Bulk_Value::class, 'to_number' ], $a ) : [];
		$right = Bulk_Value::is_list( $b ) ? array_map( [ Bulk_Value::class, 'to_number' ], $b ) : [];
		if ( count( $left ) !== count( $right ) ) {
			return false;
		}
		foreach ( $left as $i => $id ) {
			if ( $id !== $right[ $i ] ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * productRefIds(): the positive ids of a linked-product list, whether it
	 * holds references or plain ids.
	 *
	 * @param mixed $value Any value.
	 * @return float[]
	 */
	private static function product_ref_ids( $value ): array {
		if ( ! Bulk_Value::is_list( $value ) ) {
			return [];
		}
		$ids = [];
		foreach ( $value as $entry ) {
			$id = is_array( $entry ) ? Bulk_Value::to_number( self::item_id( $entry ) ) : Bulk_Value::to_number( $entry );
			if ( is_finite( $id ) && $id > 0 ) {
				$ids[] = $id;
			}
		}
		return $ids;
	}

	/**
	 * The `.id` of every item of a list ([] for anything else).
	 *
	 * @param mixed $value Any value.
	 * @return array
	 */
	private static function list_ids( $value ): array {
		return Bulk_Value::is_list( $value ) ? array_map( [ self::class, 'item_id' ], $value ) : [];
	}

	/**
	 * Equal id lists in order, by strict equality.
	 *
	 * @return bool
	 */
	private static function same_ids( array $a, array $b ): bool {
		if ( count( $a ) !== count( $b ) ) {
			return false;
		}
		foreach ( $a as $i => $id ) {
			if ( ! Bulk_Value::strict_equals( $id, $b[ $i ] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Equal id lists once each is sorted numerically (`sort( ( a, b ) => a - b )`).
	 *
	 * @return bool
	 */
	private static function same_sorted_ids( array $a, array $b ): bool {
		$numeric = static function ( $x, $y ): int {
			$difference = Bulk_Value::to_number( $x ) - Bulk_Value::to_number( $y );
			if ( is_nan( $difference ) || 0.0 === $difference ) {
				return 0;
			}
			return $difference < 0 ? -1 : 1;
		};
		usort( $a, $numeric );
		usort( $b, $numeric );
		return self::same_ids( $a, $b );
	}

	/**
	 * isAttributeChanged(): the term-id set, `visible` and `variation`; a value
	 * that is not an attribute reads as an empty one.
	 *
	 * @return bool
	 */
	private static function attribute_changed( $original, $next ): bool {
		$empty = [
			'terms'     => [],
			'visible'   => false,
			'variation' => false,
		];
		$a     = self::is_attribute_value( $original ) ? $original : $empty;
		$b     = self::is_attribute_value( $next ) ? $next : $empty;

		$flag = static function ( array $value, string $key ) {
			return array_key_exists( $key, $value ) ? $value[ $key ] : Bulk_Value::undefined();
		};
		if ( ! Bulk_Value::strict_equals( $flag( $a, 'visible' ), $flag( $b, 'visible' ) )
			|| ! Bulk_Value::strict_equals( $flag( $a, 'variation' ), $flag( $b, 'variation' ) ) ) {
			return true;
		}
		return ! self::same_sorted_ids( self::list_ids( $a['terms'] ), self::list_ids( $b['terms'] ) );
	}

	/**
	 * choiceKeysEqual(): the same keys, in any order.
	 *
	 * @return bool
	 */
	private static function same_choice_keys( $a, $b ): bool {
		$left  = array_fill_keys( array_map( static fn( $key ) => 'k' . $key, self::choice_keys( $a ) ), true );
		$right = array_fill_keys( array_map( static fn( $key ) => 'k' . $key, self::choice_keys( $b ) ), true );
		if ( count( $left ) !== count( $right ) ) {
			return false;
		}
		return [] === array_diff_key( $left, $right );
	}
}
