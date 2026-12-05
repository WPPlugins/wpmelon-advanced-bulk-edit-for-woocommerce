<?php
/**
 * REST controller for per-user settings (stored as user meta).
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\REST;

use WCABE_G2\Helpers\Page_Size_Helper;
use WCABE_G2\Helpers\Permission_Helper;
use WCABE_G2\Services\Export_Service;
use WCABE_G2\Services\View_Service;

defined( 'ABSPATH' ) || exit;

class User_Settings_Controller extends \WP_REST_Controller {

	protected $namespace = 'wcabe/g2';
	protected $rest_base = 'user-settings';

	/** Entries kept in a bool_map setting, newest last. */
	private const MAX_BOOL_MAP_ENTRIES = 500;

	private const META_KEY = 'wcabe_g2_user_settings';

	/**
	 * Settings schema. Every 'integer' field MUST have a matching case in
	 * update_settings()'s switch statement, or its value will be silently
	 * dropped — see the pageSize branch as the current reference pattern.
	 * 'string' fields with a fixed vocabulary MUST declare 'enum' (invalid
	 * values are then dropped, keeping the prior value); a 'string' field
	 * without 'enum' accepts any sanitized string.
	 *
	 * A method rather than a const because constant expressions cannot call
	 * array_keys() — the exportDelimiter enum derives from
	 * Export_Service::DELIMITERS so the two can never drift.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function schema(): array {
		return [
			'pageSize'            => [ 'type' => 'integer', 'default' => Page_Size_Helper::DEFAULT_PAGE_SIZE ],
			'includeVariations'   => [ 'type' => 'boolean', 'default' => false ],
			'darkMode'            => [ 'type' => 'boolean', 'default' => false ],
			'rowHeightPreset'     => [
				'type'    => 'string',
				'default' => 'default',
				'enum'    => [ 'compact', 'default', 'comfortable' ],
			],
			// Mirrors GRID_HEIGHT_PRESETS in assets/src/types/api.ts (#410).
			'gridHeightPreset'    => [
				'type'    => 'string',
				'default' => 'auto',
				'enum'    => [ 'auto', 'tall', 'full' ],
			],
			'columnState'         => [ 'type' => 'json',    'default' => null ],
			'imagePreviewEnabled' => [ 'type' => 'boolean', 'default' => true ],
			'autoLoadProducts'    => [ 'type' => 'boolean', 'default' => true ],
			'showAdminBarShortcut' => [ 'type' => 'boolean', 'default' => true ],
			'refreshAfterSave'    => [ 'type' => 'boolean', 'default' => true ],
			'keepSelectionAfterSave' => [ 'type' => 'boolean', 'default' => true ],
			'filterPanelOpen'     => [ 'type' => 'boolean', 'default' => false ],
			// Working-layout draft (views working-state redesign). filterDraft is the
			// filter half (view `filters` shape); activeViewId is the baseline pointer
			// and the load-precedence "has-draft" marker (nullable — never (string)-cast).
			'filterDraft'         => [ 'type' => 'filters',         'default' => null ],
			'activeViewId'        => [ 'type' => 'nullable_string', 'default' => null ],
			// Opaque scope stamp recorded alongside filterDraft, identifying the context
			// the draft's entity ids were resolved in. Tier-neutral: Free never
			// interprets the value, it only round-trips it so the frontend can compare
			// the stored stamp against the current one and discard a draft whose entity
			// ids belong to a different scope (see stripScopedFilters / filterScopeKey
			// registry slot). Null = no stamp recorded.
			'filterScopeKey'      => [ 'type' => 'nullable_string', 'default' => null ],
			'exportDelimiter'     => [
				'type'    => 'string',
				'default' => 'comma',
				'enum'    => array_keys( Export_Service::DELIMITERS ),
			],
			// Export columns the user set away from the grid: colId => checked. Only
			// these are kept, so a saved view still decides every other column and
			// the order. Nothing reads them on the server.
			'exportColumnOverrides' => [ 'type' => 'bool_map', 'default' => null ],
			// Mirrors EXPORT_SCOPES in assets/src/types/api.ts. Defaults to 'selected'
			// so a selection exports as selected until the user picks otherwise.
			'exportScope'         => [
				'type'    => 'string',
				'default' => 'selected',
				'enum'    => [ 'all', 'selected' ],
			],
			// Products per save batch. Tier-neutral: Free stores and round-trips the
			// mode without interpreting it — only Pro's saveChunkSizer registry slot
			// gives the values meaning (a Free install saves fixed-25 regardless).
			// Mirrors SAVE_BATCH_SIZES in assets/src/types/api.ts.
			'saveBatchSize'       => [
				'type'    => 'string',
				'default' => 'adaptive',
				'enum'    => [ 'adaptive', '25', '50', '100' ],
			],
			// Last-used description dialog tab (#248). Mirrors
			// DESCRIPTION_EDITOR_MODES in assets/src/types/api.ts.
			'descriptionEditorMode' => [
				'type'    => 'string',
				'default' => 'visual',
				'enum'    => [ 'visual', 'html' ],
			],
		];
	}

	public function register_routes(): void {
		register_rest_route( $this->namespace, '/' . $this->rest_base, [
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_settings' ],
				'permission_callback' => [ Permission_Helper::class, 'rest_permission_check' ],
			],
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'update_settings' ],
				'permission_callback' => [ Permission_Helper::class, 'rest_permission_check' ],
			],
		] );
	}

	public function get_settings( \WP_REST_Request $request ): \WP_REST_Response {
		return rest_ensure_response( self::get_all() );
	}

	public function update_settings( \WP_REST_Request $request ): \WP_REST_Response {
		$body = $request->get_json_params();

		// Order-safe write gate via a monotonic client _rev (R7.1/R8.1/R8.2). The
		// settings sync is last-write-wins partial merge, so a stale in-flight request
		// landing after the unload beacon could clobber individual keys. Stamping every
		// write with a client _rev and applying-only-if-newer closes that race.
		//
		// Read the RAW stored meta for the prior _rev — get_all() is SCHEMA-only and
		// would drop _rev, so the compare and write-back must use the raw array (R8.1).
		$raw = get_user_meta( get_current_user_id(), self::META_KEY, true );
		if ( ! is_array( $raw ) ) {
			$raw = [];
		}
		// Use the RAW numeric value — do NOT (int)-cast. The client seeds _rev from
		// Date.now() (~1.75e12), which exceeds PHP_INT_MAX on 32-bit PHP where (int)
		// saturates to 2147483647, collapsing stored and incoming to the same value so
		// every write after the first is wrongly rejected as stale (review #8). On 32-bit
		// JSON decodes such a value to a float; on 64-bit it stays an int. Comparing the
		// raw numeric values is correct on both (PHP compares numerically) and preserves
		// the stored int type on 64-bit. is_numeric() already validated them.
		$stored_rev   = ( isset( $raw['_rev'] ) && is_numeric( $raw['_rev'] ) ) ? $raw['_rev'] : null;
		$incoming_rev = ( isset( $body['_rev'] ) && is_numeric( $body['_rev'] ) ) ? $body['_rev'] : null;

		if ( null !== $incoming_rev ) {
			// Drop exact-rev replays and older writes.
			if ( null !== $stored_rev && $incoming_rev <= $stored_rev ) {
				return rest_ensure_response( self::get_all() );
			}
		} elseif ( null !== $stored_rev ) {
			// Absent _rev applies ONLY before any _rev is stored (pre-_rev install /
			// first write). Once a _rev exists, treat a missing _rev as stale — else a
			// no-rev write would reopen the race (R8.2).
			return rest_ensure_response( self::get_all() );
		}

		$current = self::get_all();

		foreach ( self::schema() as $key => $schema ) {
			if ( ! array_key_exists( $key, $body ) ) {
				continue;
			}

			$value = $body[ $key ];

			switch ( $schema['type'] ) {
				case 'boolean':
					$current[ $key ] = (bool) $value;
					break;

				case 'integer':
					if ( 'pageSize' === $key ) {
						$current[ $key ] = Page_Size_Helper::clamp( $value );
					}
					// else: no other integer fields defined. Future integer fields
					// must add their own case here — intentionally unreachable
					// fallthrough rather than a silent catch-all cap.
					break;

				case 'string':
					$sanitized = sanitize_text_field( (string) $value );
					// Enum-constrained strings DROP invalid values (the prior value is
					// kept) rather than resetting to the default — a malformed request
					// must not have side effects.
					if ( ! isset( $schema['enum'] ) || in_array( $sanitized, $schema['enum'], true ) ) {
						$current[ $key ] = $sanitized;
					}
					break;

				case 'json':
					if ( null === $value ) {
						$current[ $key ] = null;
					} elseif ( is_array( $value ) ) {
						$current[ $key ] = View_Service::sanitize_column_state( $value );
					}
					break;

				case 'filters':
					if ( null === $value ) {
						$current[ $key ] = null;
					} elseif ( is_array( $value ) ) {
						// Live frontend draft — already the current FilterValues shape,
						// never a legacy bag shape, so no migration (mirrors columnState).
						$current[ $key ] = View_Service::sanitize_filter_values( $value );
					}
					break;

				case 'bool_map':
					if ( null === $value ) {
						$current[ $key ] = null;
					} elseif ( is_array( $value ) ) {
						$current[ $key ] = self::sanitize_bool_map( $value );
					}
					break;

				case 'nullable_string':
					// Preserve null/'' as null (don't (string)-cast) so the load-precedence
					// marker (activeViewId !== null) stays meaningful.
					if ( null === $value || '' === $value ) {
						$current[ $key ] = null;
					} else {
						$current[ $key ] = sanitize_text_field( (string) $value );
					}
					break;
			}
		}

		// Re-add the rev into the meta array so the $current = get_all() rebuild
		// (SCHEMA-only) doesn't erase the stored _rev (R8.1). Newest rev wins.
		if ( null !== $incoming_rev ) {
			$current['_rev'] = max( $incoming_rev, $stored_rev ?? 0 );
		}

		// wp_slash() cancels update_metadata()'s wp_unslash(); REST JSON params are
		// unslashed, so a backslash in the filter draft would otherwise be dropped on
		// every write (#240).
		update_user_meta( get_current_user_id(), self::META_KEY, wp_slash( $current ) );

		// Return SCHEMA-only settings (get_all strips _rev) so _rev never surfaces
		// to the client as a setting (R8.1).
		return rest_ensure_response( self::get_all() );
	}

	/**
	 * Keep the string-keyed boolean entries of a map, newest last, up to the cap.
	 *
	 * Overrides for a column that is gone stay stored on purpose (Pro's columns are
	 * not mounted yet when an early export writes this map), so the cap is what
	 * bounds it.
	 *
	 * @param array<mixed, mixed> $map Decoded request value.
	 * @return array<string, bool>
	 */
	private static function sanitize_bool_map( array $map ): array {
		$clean = [];
		foreach ( $map as $key => $value ) {
			if ( ! is_string( $key ) || ! is_bool( $value ) ) {
				continue;
			}
			$key = sanitize_text_field( $key );
			if ( '' !== $key ) {
				$clean[ $key ] = $value;
			}
		}

		return array_slice( $clean, -self::MAX_BOOL_MAP_ENTRIES, null, true );
	}

	/**
	 * The stored monotonic sync cursor (_rev), or 0.0 when none has been written yet.
	 *
	 * Localized to the client (window.wcabeG2.userSettingsRev) so it can seed its rev
	 * counter ABOVE the last persisted value. Without this the client seeds from a bare
	 * Date.now(); a backward wall-clock step between sessions (NTP correction, VM resume,
	 * wrong RTC, manual change) then makes every new write's _rev look stale, silently
	 * halting all settings persistence until real time catches up (review #4). This is
	 * transport, deliberately kept out of get_all()/UserSettings so _rev never surfaces
	 * as a setting. Returned as float for 32-bit safety (see update_settings, #8).
	 */
	public static function get_stored_rev(): float {
		$raw = get_user_meta( get_current_user_id(), self::META_KEY, true );
		return ( is_array( $raw ) && isset( $raw['_rev'] ) && is_numeric( $raw['_rev'] ) ) ? (float) $raw['_rev'] : 0.0;
	}

	/**
	 * Read all user settings with defaults applied.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_all(): array {
		$stored = get_user_meta( get_current_user_id(), self::META_KEY, true );
		if ( ! is_array( $stored ) ) {
			$stored = [];
		}

		$result = [];
		foreach ( self::schema() as $key => $schema ) {
			$result[ $key ] = array_key_exists( $key, $stored ) ? $stored[ $key ] : $schema['default'];
		}

		// Defensive clamp on read. update_settings() already enforces the bound on
		// writes, but values written to user meta outside this controller (legacy
		// installs, future schema changes, direct DB updates) or a site that has
		// since LOWERED wcabe_g2_max_per_page could fall outside it.
		if ( isset( $result['pageSize'] ) ) {
			$result['pageSize'] = Page_Size_Helper::clamp( $result['pageSize'] );
		}

		return $result;
	}
}
