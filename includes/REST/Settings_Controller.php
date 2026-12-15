<?php
/**
 * REST controller for plugin-level settings.
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\REST;

use WCABE_G2\Abilities\Abilities_Registrar;
use WCABE_G2\Abilities\Agent_Log;
use WCABE_G2\Abilities\Catalog_Health_Ability;
use WCABE_G2\Abilities\Describe_Fields_Ability;
use WCABE_G2\Abilities\Find_Products_Ability;
use WCABE_G2\Helpers\Permission_Helper;
use WCABE_G2\Services\Agent_Connection_Service;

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
		// Let the store owner's own AI agent use the abilities (#437). Off by default.
		'agent_abilities' => [
			'type'    => 'boolean',
			'default' => false,
		],
	];

	/**
	 * Settings a request authenticated by an application password may not change
	 * (#437, design D13): the agent's own credential must not be able to turn off
	 * its guard rails. A cookie request from the Bulk Edit screen can.
	 */
	public const APP_PASSWORD_LOCKED = [ 'agent_abilities' ];

	/** Entries Recent agent activity shows (#441). */
	public const ACTIVITY_ENTRIES = 10;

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

		// GET /settings/agent-activity — Recent agent activity under the AI
		// agents switch (#441, design §11.3): read only, from the call log.
		register_rest_route( $this->namespace, '/' . $this->rest_base . '/agent-activity', [
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_agent_activity' ],
				'permission_callback' => [ Permission_Helper::class, 'rest_permission_check' ],
			],
		] );

		// GET / POST /settings/agent-connection — "Connect Claude" (#443): who a
		// connection can be made for, and making one (an application password
		// and the values Claude's custom connector asks for, shown once).
		register_rest_route( $this->namespace, '/' . $this->rest_base . '/agent-connection', [
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_agent_connection' ],
				'permission_callback' => [ Permission_Helper::class, 'rest_permission_check' ],
				'args'                => [
					// A name or username to look for (#452); cut at 100 characters, '' for none.
					'search' => [
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => [ Agent_Connection_Service::class, 'search_term' ],
					],
				],
			],
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'create_agent_connection' ],
				'permission_callback' => [ Permission_Helper::class, 'rest_permission_check' ],
				'args'                => [
					'user_id' => [
						'type'              => 'integer',
						'required'          => true,
						'minimum'           => 1,
						'sanitize_callback' => 'absint',
					],
				],
			],
		] );
	}

	/**
	 * Whether a connection can be made now, and for whom: up to 50 users and
	 * whether more exist (#452), optionally those matching `search`.
	 *
	 * @param \WP_REST_Request|null $request The request.
	 * @return \WP_REST_Response
	 */
	public function get_agent_connection( ?\WP_REST_Request $request = null ): \WP_REST_Response {
		$found    = Agent_Connection_Service::find_candidates( get_current_user_id(), $request ? (string) $request->get_param( 'search' ) : '' );
		$response = rest_ensure_response(
			[
				'unavailable' => Agent_Connection_Service::availability(),
				'users'       => $found['users'],
				'more'        => $found['more'],
				'server_url'  => rest_url( Abilities_Registrar::ROUTE_NAMESPACE . '/' . Abilities_Registrar::ROUTE ),
			]
		);
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * Create a connection. Never with an application password: an agent's
	 * credential can't use this helper to mint another (core's own
	 * application-passwords route is WordPress's to guard).
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_agent_connection( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$locked = self::screen_only_error();
		if ( null !== $locked ) {
			return $locked;
		}
		$created = Agent_Connection_Service::create( (int) $request->get_param( 'user_id' ), $this->connection_adapter_class() );
		if ( is_wp_error( $created ) ) {
			return $created;
		}
		// 201, and `no-store`: it holds a password no browser or proxy may keep.
		$response = new \WP_REST_Response( $created, 201 );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * The MCP Adapter class the connection checks for. A seam for the tests,
	 * which run without the adapter plugin.
	 *
	 * @return string
	 */
	protected function connection_adapter_class(): string {
		return Abilities_Registrar::ADAPTER_CLASS;
	}

	/**
	 * The newest log entries, a start and its finish collapsed into one line
	 * (the newest successful entry per ability and job or operation; refusals
	 * always show), plus today's (UTC) look-ups.
	 *
	 * @return \WP_REST_Response
	 */
	public function get_agent_activity(): \WP_REST_Response {
		$entries = [];
		$seen    = [];
		$labels  = [];
		$names   = [];
		foreach ( Agent_Log::recent( Agent_Log::MAX_ENTRIES ) as $entry ) {
			if ( count( $entries ) >= self::ACTIVITY_ENTRIES ) {
				break;
			}
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$ability = (string) ( $entry['ability'] ?? '' );
			$outcome = (string) ( $entry['outcome'] ?? '' );
			$thread  = isset( $entry['job'] ) ? 'job:' . $entry['job'] : ( isset( $entry['operation'] ) ? 'operation:' . $entry['operation'] : null );
			// A finish (ok) or a stopped edit (failed) hides the same job's earlier
			// progress lines; other refusals always show.
			if ( in_array( $outcome, [ 'ok', 'failed' ], true ) && null !== $thread ) {
				$key = $ability . '|' . $thread;
				if ( isset( $seen[ $key ] ) ) {
					continue;
				}
				$seen[ $key ] = true;
			}

			if ( ! isset( $labels[ $ability ] ) ) {
				$labels[ $ability ] = self::ability_label( $ability );
			}
			$user_id = (int) ( $entry['user'] ?? 0 );
			if ( ! isset( $names[ $user_id ] ) ) {
				$user               = $user_id > 0 ? get_userdata( $user_id ) : false;
				$names[ $user_id ] = $user ? (string) $user->display_name : __( 'a deleted user', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
			}

			$entries[] = [
				'time'    => (string) ( $entry['time'] ?? '' ),
				'user'    => $names[ $user_id ],
				'ability' => $labels[ $ability ],
				'outcome' => $outcome,
				'summary' => (string) ( $entry['summary'] ?? '' ),
			];
		}

		$reads   = 0;
		$limited = 0;
		$read_slugs = [ Describe_Fields_Ability::SLUG, Find_Products_Ability::SLUG, Catalog_Health_Ability::SLUG ];
		foreach ( Agent_Log::reads_today() as $key => $count ) {
			if ( 0 === strpos( (string) $key, 'rate-limited-' ) ) {
				$limited += (int) $count;
			} elseif ( in_array( $key, $read_slugs, true ) ) {
				// Look-ups only: an edit's or an undo's follow-up calls are counted too.
				$reads += (int) $count;
			}
		}

		return rest_ensure_response(
			[
				'entries'       => $entries,
				'reads_today'   => $reads,
				'limited_today' => $limited,
			]
		);
	}

	/**
	 * An ability's label when it is registered (the setting is on), else its slug.
	 *
	 * @param string $slug The ability's slug, e.g. `apply-edit`.
	 * @return string
	 */
	private static function ability_label( string $slug ): string {
		$name = Abilities_Registrar::NS . '/' . $slug;
		if ( '' !== $slug && function_exists( 'wp_has_ability' ) && function_exists( 'wp_get_ability' ) && wp_has_ability( $name ) ) {
			$ability = wp_get_ability( $name );
			if ( $ability instanceof \WP_Ability ) {
				return (string) $ability->get_label();
			}
		}
		return $slug;
	}

	public function get_settings( \WP_REST_Request $request ): \WP_REST_Response {
		return rest_ensure_response( self::get_all() );
	}

	/**
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_settings( \WP_REST_Request $request ) {
		$current = self::get_all();
		$body    = $request->get_json_params();

		$locked = self::locked_change( is_array( $body ) ? $body : [], $current );
		if ( null !== $locked && self::is_app_password_request() ) {
			return new \WP_Error(
				'wcabe_g2_setting_locked',
				__( "This setting can't be changed with an application password. Change it in Bulk Edit → Settings.", 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				[
					'status'  => 403,
					'setting' => $locked,
				]
			);
		}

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

		if ( empty( $current['agent_abilities'] ) ) {
			// The next turn-on reports a fresh server creation (#441).
			Abilities_Registrar::forget_server_state();
		}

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
	 * The first locked setting the body would change, if any.
	 *
	 * @param array<string, mixed> $body    Request body.
	 * @param array<string, mixed> $current Current settings.
	 * @return string|null
	 */
	private static function locked_change( array $body, array $current ): ?string {
		foreach ( self::APP_PASSWORD_LOCKED as $key ) {
			if ( array_key_exists( $key, $body ) && (bool) $body[ $key ] !== (bool) ( $current[ $key ] ?? false ) ) {
				return $key;
			}
		}
		return null;
	}

	/**
	 * Whether this REST request was authenticated by an application password.
	 *
	 * @return bool
	 */
	public static function is_app_password_request(): bool {
		return function_exists( 'rest_get_authenticated_app_password' ) && null !== rest_get_authenticated_app_password();
	}

	/**
	 * The refusal for a screen-only write route under an application password
	 * (an AI agent's credential, #441): the grid's batch save, the bulk-job
	 * start and continue routes, Pro's restore lease release; since #443 also
	 * the product operations (create, duplicate, trash, delete), Pro's
	 * variation bulk-create and the "Connect Claude" helper's create. An agent
	 * changes products only through its abilities, which call the services
	 * directly. Null for any other request.
	 *
	 * @return \WP_Error|null
	 */
	public static function screen_only_error(): ?\WP_Error {
		if ( ! self::is_app_password_request() ) {
			return null;
		}
		return new \WP_Error(
			'wcabe_g2_screen_only',
			__( 'This can only be done from the Bulk Edit screen, not with an application password. An AI agent changes products with preview-edit and apply-edit.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
			[ 'status' => 403 ]
		);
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
