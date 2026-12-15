<?php
/**
 * Catalog Health check registry.
 *
 * @package WCABE_G2\Services
 */

namespace WCABE_G2\Services;

defined( 'ABSPATH' ) || exit;

/**
 * The one list of Catalog Health checks (#367; design:
 * _files/docs/features/feature-catalog-health-design.md §5.1).
 *
 * Every check is a server-side predicate, exposed as the products-route filter
 * key `health_check`, so one definition gives the screen's count, the grid view,
 * saved views, the export, the variation count and bulk jobs.
 *
 * An entry:
 * - `id`: kebab-case, sanitize_key()-clean (it goes into URLs and utm_content).
 * - `label`, `description`: translated strings.
 * - `severity`: critical | warning | notice.
 * - `pack`: core (Free) | feed (Pro) | custom (Pro).
 * - `tag` (optional): a short translated label the screen shows after the
 *   check's label, e.g. the part of a pack it belongs to ("SEO and
 *   accessibility"). Display only: not in the score, the filter or the chip.
 * - `rows`: products | variations | both — which rows can have the problem.
 * - `population`: the products the check can apply to, for the score (§7).
 * - `applies` (optional): callable(): bool. False makes the check match nothing
 *   (shipping disabled, no default category, …).
 * - `own`: callable( \wpdb ): string — a predicate on the products query's own
 *   `{$wpdb->posts}` row (simple products and parents). Required unless rows is
 *   `variations`, forbidden then.
 * - `child`: callable( \wpdb ): string — a predicate on a variation aliased `c`,
 *   referencing only `c.*` (the parent through `c.post_parent`), so a standalone
 *   count and the bulk-job row gate can reuse it. Required unless rows is
 *   `products`, forbidden then.
 *
 * Predicates read postmeta through Product_Service::sql_postmeta_by_post_id()
 * (CLAUDE.md rule 12) and are built only from constants and the site's own
 * options: no request input reaches them, the check id is validated against
 * this registry first.
 *
 * Not memoised: it is cheap and read a few times per request, like the Title
 * operator extensions.
 */
class Health_Check_Registry {

	public const SEVERITIES  = [ 'critical', 'warning', 'notice' ];
	public const PACKS       = [ 'core', 'feed', 'custom' ];
	public const ROWS        = [ 'products', 'variations', 'both' ];
	public const POPULATIONS = [ 'all', 'purchasable', 'variable', 'physical', 'with_image' ];

	/**
	 * Every registered check, core first, keyed by id.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function all(): array {
		$checks = [];
		foreach ( Health_Core_Checks::definitions() as $check ) {
			$checks[ $check['id'] ] = $check;
		}

		/**
		 * Filter the extension Catalog Health checks (Pro's feed pack, watched views).
		 * Each entry has the shape documented on Health_Check_Registry; an entry with
		 * a core check's id, or a malformed one, is dropped with _doing_it_wrong().
		 *
		 * @param array<int|string, array<string, mixed>> $checks
		 */
		$extensions = apply_filters( 'wcabe_g2_health_checks', [] );
		if ( ! is_array( $extensions ) ) {
			return $checks;
		}

		foreach ( $extensions as $entry ) {
			$problem = self::validate_extension( $entry, $checks );
			if ( null !== $problem ) {
				_doing_it_wrong(
					__METHOD__,
					esc_html( sprintf( 'Catalog Health check "%s" dropped: %s.', is_array( $entry ) && is_string( $entry['id'] ?? null ) ? $entry['id'] : '?', $problem ) ),
					'1.7.0'
				);
				continue;
			}
			$checks[ $entry['id'] ] = $entry;
		}

		return $checks;
	}

	/**
	 * One check by id, or null when no check has that id.
	 *
	 * @param mixed $id Raw id.
	 * @return array<string, mixed>|null
	 */
	public static function get( $id ): ?array {
		if ( ! is_string( $id ) || '' === $id ) {
			return null;
		}
		return self::all()[ $id ] ?? null;
	}

	/**
	 * Every registered id.
	 *
	 * @return string[]
	 */
	public static function ids(): array {
		return array_keys( self::all() );
	}

	/**
	 * Whether the check applies on this site (its `applies` callback, true when absent).
	 *
	 * @param array<string, mixed> $check
	 */
	public static function applies( array $check ): bool {
		return ! isset( $check['applies'] ) || (bool) call_user_func( $check['applies'] );
	}

	/**
	 * The client's view of the registry, for window.wcabeG2.healthChecks: what the
	 * filter chip labels and what a stale id is checked against.
	 *
	 * @return array<int, array{id: string, label: string, severity: string, rows: string, pack: string}>
	 */
	public static function public_list(): array {
		$list = [];
		foreach ( self::all() as $check ) {
			$list[] = [
				'id'       => $check['id'],
				'label'    => $check['label'],
				'severity' => $check['severity'],
				'rows'     => $check['rows'],
				'pack'     => $check['pack'],
			];
		}
		return $list;
	}

	/**
	 * Every check's fix (#370; design §5.6): the Bulk Edit rows "Fix in bulk"
	 * prefills, in the bulk-job wire shape `{ label, operations, input_required }`,
	 * or null for a check without one. Keyed by id, in registry order.
	 *
	 * Each passes through `wcabe_g2_health_check_fix`, and is checked against
	 * what a bulk job can run: every operation's field and operation must be
	 * published by Bulk_Field_Registry::supported_operations() and every key read
	 * by Bulk_Engine::operation_keys(), so the panel never offers rows the "All
	 * matching products" scope refuses. Values are not validated: a row listed in
	 * `input_required` is empty on purpose. A filtered fix that fails is dropped
	 * with _doing_it_wrong() in favour of the check's own (an invalid own fix
	 * gives none); null from the filter removes the fix.
	 *
	 * @return array<string, array{label: string, operations: array<int, array<string, mixed>>, input_required: int[]}|null>
	 */
	public static function fixes(): array {
		$supported = ( new Bulk_Field_Registry() )->supported_operations();
		$keys      = Bulk_Engine::operation_keys();
		$fixes     = [];

		foreach ( self::all() as $id => $check ) {
			$own = isset( $check['fix'] ) && null === self::fix_problem( $check['fix'], $supported, $keys ) ? $check['fix'] : null;

			/**
			 * Filter a Catalog Health check's fix: the Bulk Edit rows "Fix in bulk"
			 * prefills (Pro's SKU generator for missing SKUs, #372). Null removes it.
			 *
			 * @param array|null           $fix   `{ label, operations, input_required }` in the bulk-job
			 *                                    wire shape; `input_required` lists the indices of the
			 *                                    rows that need the user's value before Preview.
			 * @param string               $id    The check id.
			 * @param array<string, mixed> $check The check.
			 */
			$filtered = apply_filters( 'wcabe_g2_health_check_fix', $own, $id, $check );
			if ( null === $filtered ) {
				$fixes[ $id ] = null;
				continue;
			}

			$problem = self::fix_problem( $filtered, $supported, $keys );
			if ( null !== $problem ) {
				_doing_it_wrong(
					__METHOD__,
					esc_html( sprintf( 'Catalog Health fix for "%s" ignored: %s.', $id, $problem ) ),
					'1.7.0'
				);
				$filtered = $own;
			}
			$fixes[ $id ] = $filtered;
		}

		return $fixes;
	}

	/**
	 * One check's fix (see fixes()), or null when it has none or no check has that id.
	 *
	 * @param string $id Check id.
	 * @return array<string, mixed>|null
	 */
	public static function fix_for( string $id ): ?array {
		return self::fixes()[ $id ] ?? null;
	}

	/**
	 * The rows of a bulk-job operation list that need the user's value because a
	 * check's fix lists them in `input_required` (#437, design §8): an empty value
	 * there is itself a valid operation (an empty Set clears, an empty term list
	 * removes every term), so the agent abilities refuse it on the server. The
	 * Bulk Edit panel enforces the same rule for people (utils/input-required.ts).
	 *
	 * Stricter than the panel, which follows the prefilled row by its id: the
	 * server has no row ids, so EVERY row with a required (field, operation)
	 * pair needs a value while the job is filtered by that check. A row moved to
	 * another field or operation is free, as in the panel.
	 *
	 * @param string            $check      The check id (the job's `health_check` filter).
	 * @param array<int, mixed> $operations Bulk-job wire operations, as a list.
	 * @return array<int, string> Message per operation index; empty when nothing is missing.
	 */
	public static function input_required_errors( string $check, array $operations ): array {
		$fix = self::fix_for( $check );
		if ( null === $fix || empty( $fix['input_required'] ) || ! is_array( $fix['operations'] ?? null ) ) {
			return [];
		}

		$required = [];
		foreach ( (array) $fix['input_required'] as $index ) {
			$row = $fix['operations'][ $index ] ?? null;
			if ( is_array( $row ) && isset( $row['field'], $row['operation'] ) ) {
				$required[] = $row['field'] . '|' . $row['operation'];
			}
		}

		$errors = [];
		foreach ( array_values( $operations ) as $i => $operation ) {
			if ( ! is_array( $operation ) || ! in_array( ( $operation['field'] ?? '' ) . '|' . ( $operation['operation'] ?? '' ), $required, true ) ) {
				continue;
			}
			$value = $operation['value'] ?? null;
			if ( is_array( $value ) ) {
				if ( [] === $value ) {
					$errors[ $i ] = __( 'Select at least one value', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
				}
			} elseif ( null === $value || ( is_string( $value ) && '' === trim( $value ) ) ) {
				$errors[ $i ] = __( 'Enter a value', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
			}
		}
		return $errors;
	}

	/**
	 * Shape check for one fix.
	 *
	 * @param mixed                   $fix       The fix.
	 * @param array<string, string[]> $supported Field => operations a bulk job runs.
	 * @param string[]                $keys      The operation keys a bulk job reads.
	 * @return string|null Human-readable problem, or null when the fix is valid.
	 */
	private static function fix_problem( $fix, array $supported, array $keys ): ?string {
		if ( ! is_array( $fix ) ) {
			return 'the fix is not an array';
		}
		if ( ! is_string( $fix['label'] ?? null ) || '' === $fix['label'] ) {
			return 'label must be a non-empty string';
		}
		$operations = $fix['operations'] ?? null;
		if ( ! is_array( $operations ) || [] === $operations || array_values( $operations ) !== $operations ) {
			return 'operations must be a non-empty list';
		}
		foreach ( $operations as $index => $operation ) {
			if ( ! is_array( $operation ) || ! is_string( $operation['field'] ?? null ) || ! is_string( $operation['operation'] ?? null ) ) {
				return "operation {$index} needs a field and an operation";
			}
			if ( ! in_array( $operation['operation'], $supported[ $operation['field'] ] ?? [], true ) ) {
				return "operation {$index} ({$operation['field']} / {$operation['operation']}) cannot run as a bulk job";
			}
			foreach ( array_keys( $operation ) as $key ) {
				if ( ! in_array( $key, $keys, true ) ) {
					return "operation {$index} sends the key \"{$key}\", which a bulk job does not read";
				}
			}
		}
		$required = $fix['input_required'] ?? null;
		if ( ! is_array( $required ) || array_values( $required ) !== $required ) {
			return 'input_required must be a list of operation indices';
		}
		foreach ( $required as $index ) {
			if ( ! is_int( $index ) || ! isset( $operations[ $index ] ) ) {
				return 'input_required must be a list of operation indices';
			}
		}
		return null;
	}

	/**
	 * Shape check for one `wcabe_g2_health_checks` entry.
	 *
	 * @param mixed                               $entry  The entry.
	 * @param array<string, array<string, mixed>> $checks The checks registered so far.
	 * @return string|null Human-readable problem, or null when the entry is valid.
	 */
	private static function validate_extension( $entry, array $checks ): ?string {
		if ( ! is_array( $entry ) ) {
			return 'the entry is not an array';
		}
		$id = $entry['id'] ?? null;
		if ( ! is_string( $id ) || '' === $id || sanitize_key( $id ) !== $id ) {
			return 'the id must be a sanitize_key()-clean string';
		}
		if ( isset( $checks[ $id ] ) ) {
			return 'a check with this id is already registered';
		}
		foreach ( [ 'label', 'description' ] as $key ) {
			if ( ! is_string( $entry[ $key ] ?? null ) || '' === $entry[ $key ] ) {
				return $key . ' must be a non-empty string';
			}
		}
		if ( array_key_exists( 'tag', $entry ) && null !== $entry['tag'] && ( ! is_string( $entry['tag'] ) || '' === $entry['tag'] ) ) {
			return 'tag must be a non-empty string when set';
		}
		$enums = [
			'severity'   => self::SEVERITIES,
			'pack'       => self::PACKS,
			'rows'       => self::ROWS,
			'population' => self::POPULATIONS,
		];
		foreach ( $enums as $key => $allowed ) {
			if ( ! in_array( $entry[ $key ] ?? null, $allowed, true ) ) {
				return $key . ' must be one of ' . implode( ', ', $allowed );
			}
		}
		if ( 'core' === $entry['pack'] ) {
			return 'the core pack is reserved for built-in checks';
		}
		if ( isset( $entry['applies'] ) && ! is_callable( $entry['applies'] ) ) {
			return 'applies is not callable';
		}
		$needs_own   = 'variations' !== $entry['rows'];
		$needs_child = 'products' !== $entry['rows'];
		foreach ( [ 'own' => $needs_own, 'child' => $needs_child ] as $slot => $needed ) {
			$present = isset( $entry[ $slot ] );
			if ( $needed && ( ! $present || ! is_callable( $entry[ $slot ] ) ) ) {
				return $slot . ' must be callable for rows "' . $entry['rows'] . '"';
			}
			if ( ! $needed && $present ) {
				return $slot . ' must be absent for rows "' . $entry['rows'] . '"';
			}
		}
		return null;
	}
}
