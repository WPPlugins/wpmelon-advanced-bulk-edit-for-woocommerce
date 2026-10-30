<?php
/**
 * REST controller for plugin-level settings.
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\REST;

use WCABE_G2\Helpers\Permission_Helper;

defined( 'ABSPATH' ) || exit;

class Settings_Controller extends \WP_REST_Controller {

	protected $namespace = 'wcabe/g2';
	protected $rest_base = 'settings';

	/**
	 * Setting definitions: key => [ type, default ], plus `values` for an `enum` (its allowed
	 * strings).
	 */
	private const SETTINGS = [
		'delete_product_images' => [
			'type'    => 'boolean',
			'default' => false,
		],
		'debug_tracing' => [
			'type'    => 'boolean',
			'default' => false,
		],
		'trigger_wp_save_hooks' => [
			'type'    => 'boolean',
			'default' => false,
		],
		// The SKU a duplicate and its variations get — see Operations_Service::duplicate_products().
		'duplicate_sku' => [
			'type'    => 'enum',
			'values'  => [ 'original', 'blank' ],
			'default' => 'original',
		],
	];

	private const OPTION_KEY = 'wcabe_g2_settings';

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

		foreach ( self::SETTINGS as $key => $schema ) {
			if ( ! array_key_exists( $key, $body ) ) {
				continue;
			}

			$value = $body[ $key ];

			if ( 'boolean' === $schema['type'] ) {
				$current[ $key ] = (bool) $value;
			} elseif ( 'enum' === $schema['type'] && self::is_allowed( $schema, $value ) ) {
				// Anything else is ignored, like an unknown key: the stored value stays.
				$current[ $key ] = $value;
			}
		}

		update_option( self::OPTION_KEY, $current, false );

		return rest_ensure_response( $current );
	}

	/**
	 * Read all settings with defaults applied.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_all(): array {
		$stored = get_option( self::OPTION_KEY, [] );
		if ( ! is_array( $stored ) ) {
			$stored = [];
		}

		$result = [];
		foreach ( self::SETTINGS as $key => $schema ) {
			$value = array_key_exists( $key, $stored ) ? $stored[ $key ] : $schema['default'];
			// A stored enum value outside its set (a hand-edited option) reads as the default, so
			// no unknown mode reaches the page config or a service.
			if ( 'enum' === $schema['type'] && ! self::is_allowed( $schema, $value ) ) {
				$value = $schema['default'];
			}
			$result[ $key ] = $value;
		}

		return $result;
	}

	/**
	 * Whether `$value` is one of an enum setting's allowed strings.
	 *
	 * @param array $schema The setting's SETTINGS entry.
	 * @param mixed $value  Candidate value.
	 * @return bool
	 */
	private static function is_allowed( array $schema, $value ): bool {
		return is_string( $value ) && in_array( $value, $schema['values'], true );
	}

	/**
	 * Get a single setting value.
	 *
	 * @param string $key Setting key.
	 * @return mixed Setting value (with default fallback).
	 */
	public static function get( string $key ) {
		$all = self::get_all();
		return $all[ $key ] ?? null;
	}
}
