<?php
/**
 * REST controller for per-user settings (stored as user meta).
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\REST;

use WCABE_G2\Helpers\Permission_Helper;
use WCABE_G2\Services\View_Service;

defined( 'ABSPATH' ) || exit;

class User_Settings_Controller extends \WP_REST_Controller {

	protected $namespace = 'wcabe/g2';
	protected $rest_base = 'user-settings';

	private const META_KEY = 'wcabe_g2_user_settings';

	/**
	 * Settings schema. Every 'integer' field MUST have a matching
	 * case in update_settings()'s switch statement, or its value
	 * will be silently dropped. See the pageSize branch as the
	 * current reference pattern.
	 */
	private const SCHEMA = [
		'pageSize'            => [ 'type' => 'integer', 'default' => 100 ],
		'includeVariations'   => [ 'type' => 'boolean', 'default' => false ],
		'darkMode'            => [ 'type' => 'boolean', 'default' => false ],
		'rowHeightPreset'     => [ 'type' => 'string',  'default' => 'default' ],
		'columnState'         => [ 'type' => 'json',    'default' => null ],
		'imagePreviewEnabled' => [ 'type' => 'boolean', 'default' => true ],
		'autoLoadProducts'    => [ 'type' => 'boolean', 'default' => true ],
	];

	private const VALID_ROW_HEIGHT_PRESETS = [ 'compact', 'default', 'comfortable' ];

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
		$current = self::get_all();
		$body    = $request->get_json_params();

		foreach ( self::SCHEMA as $key => $schema ) {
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
						/** This filter is documented in includes/REST/Products_Controller.php */
						$max             = (int) apply_filters( 'wcabe_g2_max_per_page', 100 );
						$current[ $key ] = max( 1, min( absint( $value ), $max ) );
					}
					// else: no other integer fields defined. Future integer fields
					// must add their own case here — intentionally unreachable
					// fallthrough rather than a silent catch-all cap.
					break;

				case 'string':
					if ( 'rowHeightPreset' === $key ) {
						$sanitized = sanitize_text_field( (string) $value );
						if ( in_array( $sanitized, self::VALID_ROW_HEIGHT_PRESETS, true ) ) {
							$current[ $key ] = $sanitized;
						}
					} else {
						$current[ $key ] = sanitize_text_field( (string) $value );
					}
					break;

				case 'json':
					if ( null === $value ) {
						$current[ $key ] = null;
					} elseif ( is_array( $value ) ) {
						$current[ $key ] = View_Service::sanitize_column_state( $value );
					}
					break;
			}
		}

		update_user_meta( get_current_user_id(), self::META_KEY, $current );

		return rest_ensure_response( $current );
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
		foreach ( self::SCHEMA as $key => $schema ) {
			$result[ $key ] = array_key_exists( $key, $stored ) ? $stored[ $key ] : $schema['default'];
		}

		// Defensive clamp on read. The schema and update_settings() already
		// enforce the bound on writes, but values written to user meta outside
		// this controller (legacy installs, future schema changes, direct DB
		// updates) could fall outside it. Same filter and bound as the write path.
		if ( isset( $result['pageSize'] ) ) {
			/** This filter is documented in includes/REST/Products_Controller.php */
			$max                = (int) apply_filters( 'wcabe_g2_max_per_page', 100 );
			$result['pageSize'] = min( max( 1, (int) $result['pageSize'] ), $max );
		}

		return $result;
	}
}
