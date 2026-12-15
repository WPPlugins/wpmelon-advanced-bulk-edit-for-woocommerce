<?php
/**
 * Registers the AI agent abilities and our MCP server (#435, #437).
 *
 * The store owner's own agent (Claude Desktop, Claude Code, …) uses G2 through
 * the WordPress Abilities API (core since 6.9) and the MCP Adapter plugin the
 * owner installs. G2 runs no AI and calls no AI service.
 *
 * - Off by default: nothing is registered unless the `agent_abilities` setting
 *   is on and the Abilities API exists (should_register()). On WordPress
 *   6.0–6.8 the init actions never fire and nothing loads.
 * - Every ability goes through register_ability(): our namespace and category,
 *   our permission callback (manage_woocommerce + the setting), and no default
 *   MCP server, Abilities REST or `public` exposure. The abilities are offered
 *   only as direct tools of our own MCP server, so the client sees each tool's
 *   annotations and asks before the write tools (design §1.2 D2).
 * - Free registers its abilities on `wcabe_g2_register_abilities`, Pro its own;
 *   this file names no Pro class (Free/Pro critical invariant).
 *
 * Design: _files/docs/features/feature-mcp-abilities-design.md, §5.2.
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\Abilities;

use WCABE_G2\Helpers\Permission_Helper;
use WCABE_G2\REST\Settings_Controller;

defined( 'ABSPATH' ) || exit;

class Abilities_Registrar {

	/** Ability namespace: names are `wpmelon-bulk-edit/<slug>` (permanent contracts). */
	public const NS = 'wpmelon-bulk-edit';

	/** Ability category slug. */
	public const CATEGORY = 'wpmelon-bulk-edit';

	/** Our MCP server's id: `wp mcp-adapter serve --server=wpmelon-bulk-edit`. */
	public const SERVER_ID = 'wpmelon-bulk-edit';

	/** The server's HTTP route: /wp-json/wcabe/g2/mcp (CLAUDE.md, PHP Backend rule 5). */
	public const ROUTE_NAMESPACE = 'wcabe/g2';
	public const ROUTE           = 'mcp';

	/** MCP Adapter classes (v0.7.2), referenced by name only: the adapter is optional. */
	public const ADAPTER_CLASS  = 'WP\MCP\Core\McpAdapter';
	public const HTTP_TRANSPORT = 'WP\MCP\Transport\HttpTransport';
	public const ERROR_HANDLER  = 'WP\MCP\Infrastructure\ErrorHandling\ErrorLogMcpErrorHandler';

	/**
	 * Option holding the last server creation's outcome ('created' or
	 * 'failed', autoload off) for the Settings popover (#441): the adapter
	 * fires mcp_adapter_init on rest_api_init (init under WP-CLI), never on the
	 * admin page, so server_state() is always 'none' there.
	 */
	public const OPTION_SERVER_STATE = 'wcabe_g2_agent_server';

	/** create_server()'s parameter count in the adapter versions we support. */
	private const CREATE_SERVER_PARAMS = 13;

	/**
	 * Names registered through register_ability() in this request.
	 *
	 * @var array<string, true>
	 */
	private static $names = [];

	/** 'none', 'created' or 'failed': what register_mcp_server() did in this request. */
	private static $server_state = 'none';

	/**
	 * Hook the registration. Called once from Main.
	 */
	public function register(): void {
		add_action( 'wp_abilities_api_categories_init', [ $this, 'register_category' ] );
		add_action( 'wp_abilities_api_init', [ $this, 'register_abilities' ] );
		add_action( 'mcp_adapter_init', [ $this, 'register_mcp_server' ] );
		add_filter( 'wp_ability_normalize_input', [ self::class, 'empty_input' ], 10, 3 );
	}

	/**
	 * No input means `{}` for our abilities (WordPress 7.1+ filter, #441). Our
	 * object schemas carry no top-level `default`: the MCP Adapter would list a
	 * `default: []` (an array) on an object schema, which a strict client may
	 * refuse, and it sends `[]` itself for a call without arguments.
	 *
	 * An ability without an input schema keeps null: core refuses any other
	 * input for it.
	 *
	 * @param mixed            $input        The input after core's default handling.
	 * @param string           $ability_name The ability's name.
	 * @param \WP_Ability|null $ability      The ability.
	 * @return mixed
	 */
	public static function empty_input( $input, $ability_name = '', $ability = null ) {
		if ( null !== $input || ! is_string( $ability_name ) || 0 !== strpos( $ability_name, self::NS . '/' ) ) {
			return $input;
		}
		if ( $ability instanceof \WP_Ability && [] === $ability->get_input_schema() ) {
			return $input;
		}
		return [];
	}

	/**
	 * The gate: the Abilities API exists and the setting is on.
	 *
	 * @param bool $api_present Whether wp_register_ability() exists (WordPress 6.9+).
	 * @param bool $enabled     The `agent_abilities` setting.
	 * @return bool
	 */
	public static function should_register( bool $api_present, bool $enabled ): bool {
		return $api_present && $enabled;
	}

	/**
	 * The gate for this site, read now. Callers that may run in a long-lived
	 * process (STDIO) refresh the option cache first (Agent_Request).
	 *
	 * @return bool
	 */
	public static function enabled(): bool {
		return self::should_register( function_exists( 'wp_register_ability' ), (bool) Settings_Controller::get( 'agent_abilities' ) );
	}

	/**
	 * `wp_abilities_api_categories_init`.
	 */
	public function register_category(): void {
		if ( ! self::enabled() || ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}
		wp_register_ability_category(
			self::CATEGORY,
			[
				'label'       => __( 'Bulk editing (WPMelon Advanced Bulk Edit)', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'description' => __( 'Find, check and bulk edit WooCommerce products.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
			]
		);
	}

	/**
	 * `wp_abilities_api_init`: lets Free and Pro register their abilities.
	 */
	public function register_abilities(): void {
		if ( ! self::enabled() ) {
			return;
		}

		/**
		 * Register agent abilities through $registrar->register_ability() (#437).
		 * Fires only while the `agent_abilities` setting is on, on WordPress 6.9+.
		 *
		 * @param Abilities_Registrar $registrar The registrar.
		 */
		do_action( 'wcabe_g2_register_abilities', $this );
	}

	/**
	 * Register one ability under our namespace, category and permission.
	 *
	 * The exposure keys of `meta` (`public`, `show_in_rest`, `mcp`) and the
	 * permission callback cannot be overridden: the ability is reachable only
	 * through our MCP server and only for managers while the setting is on.
	 * The caller's `annotations` are kept.
	 *
	 * @param string               $slug The part after the namespace, e.g. `find-products`.
	 * @param array<string, mixed> $args wp_register_ability() args.
	 * @return \WP_Ability|null Null when the API is missing, the slug is invalid or registration failed.
	 */
	public function register_ability( string $slug, array $args ): ?\WP_Ability {
		if ( ! function_exists( 'wp_register_ability' ) || 1 !== preg_match( '/^[a-z0-9-]+$/', $slug ) ) {
			return null;
		}

		$meta                        = is_array( $args['meta'] ?? null ) ? $args['meta'] : [];
		$meta['public']              = false;
		$meta['show_in_rest']        = false;
		$meta['mcp']                 = [
			'public' => false,
			'type'   => 'tool',
		];
		$args['meta']                = $meta;
		$args['category']            = self::CATEGORY;
		$args['permission_callback'] = [ self::class, 'permission' ];

		$name    = self::NS . '/' . $slug;
		$ability = wp_register_ability( $name, $args );
		if ( $ability instanceof \WP_Ability ) {
			self::$names[ $name ] = true;
		}
		return $ability;
	}

	/**
	 * Every ability's permission callback.
	 *
	 * @return bool
	 */
	public static function permission(): bool {
		return Permission_Helper::can_manage() && self::enabled();
	}

	/**
	 * The names of our registered abilities. Reads the registry first, which
	 * runs `wp_abilities_api_init` if nothing has yet.
	 *
	 * @return string[]
	 */
	public static function ability_names(): array {
		if ( ! function_exists( 'wp_get_abilities' ) || ! function_exists( 'wp_has_ability' ) ) {
			return [];
		}
		wp_get_abilities();

		$names = [];
		foreach ( array_keys( self::$names ) as $name ) {
			if ( wp_has_ability( $name ) ) {
				$names[] = $name;
			}
		}
		return $names;
	}

	/**
	 * Whether the MCP Adapter is active and offers the server API we call.
	 *
	 * @param string $class The adapter class (a test seam).
	 * @return string 'missing', 'unsupported' or 'supported'.
	 */
	public static function adapter_state( string $class = self::ADAPTER_CLASS ): string {
		if ( ! class_exists( $class ) ) {
			return 'missing';
		}
		if ( ! method_exists( $class, 'create_server' ) ) {
			return 'unsupported';
		}
		$method = new \ReflectionMethod( $class, 'create_server' );
		return $method->getNumberOfParameters() >= self::CREATE_SERVER_PARAMS ? 'supported' : 'unsupported';
	}

	/**
	 * `mcp_adapter_init`: create our server with our abilities as direct tools.
	 * No server while the setting is off, the adapter's API differs, or no
	 * ability is registered (an empty endpoint is not exposed).
	 *
	 * @param mixed $adapter The adapter instance.
	 */
	public function register_mcp_server( $adapter ): void {
		if ( ! is_object( $adapter ) || ! self::enabled() || 'supported' !== self::adapter_state( get_class( $adapter ) ) ) {
			return;
		}
		$tools = self::ability_names();
		if ( empty( $tools ) ) {
			return;
		}

		try {
			$result = $adapter->create_server(
				self::SERVER_ID,
				self::ROUTE_NAMESPACE,
				self::ROUTE,
				__( 'WPMelon Advanced Bulk Edit', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				__( 'Find WooCommerce products, check the catalog and, with Pro, change products with a preview first and undo after.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				defined( 'WCABE_G2_VERSION' ) ? (string) WCABE_G2_VERSION : '0',
				[ self::HTTP_TRANSPORT ],
				class_exists( self::ERROR_HANDLER ) ? self::ERROR_HANDLER : null,
				null,
				$tools,
				[],
				[],
				[ self::class, 'transport_permission' ]
			);
			self::$server_state = is_wp_error( $result ) ? 'failed' : 'created';
		} catch ( \Throwable $e ) {
			self::$server_state = 'failed';
		}
		self::remember_server_state( self::$server_state );
	}

	/**
	 * Store the outcome for the Settings popover, only when it changed: this
	 * runs on every REST request while the setting is on.
	 *
	 * @param string $state 'created' or 'failed'.
	 */
	private static function remember_server_state( string $state ): void {
		if ( get_option( self::OPTION_SERVER_STATE, '' ) !== $state ) {
			update_option( self::OPTION_SERVER_STATE, $state, false );
		}
	}

	/**
	 * The last server creation's outcome, for the Settings popover: 'none'
	 * (not tried since the setting was turned on), 'created' or 'failed'.
	 *
	 * @return string
	 */
	public static function stored_server_state(): string {
		$state = get_option( self::OPTION_SERVER_STATE, '' );
		return in_array( $state, [ 'created', 'failed' ], true ) ? $state : 'none';
	}

	/**
	 * Forget the stored outcome (the setting was turned off), so an old
	 * failure does not linger after the owner fixed it.
	 */
	public static function forget_server_state(): void {
		delete_option( self::OPTION_SERVER_STATE );
	}

	/**
	 * Our server's HTTP transport check (the adapter's default is only `read`).
	 *
	 * @param mixed $request The REST request (unused).
	 * @return bool
	 */
	public static function transport_permission( $request = null ): bool {
		return Permission_Helper::can_manage() && self::enabled();
	}

	/**
	 * What register_mcp_server() did in this request: 'none', 'created' or 'failed'.
	 *
	 * @return string
	 */
	public static function server_state(): string {
		return self::$server_state;
	}

	/**
	 * The server's REST route, e.g. for handlers that must leave it alone.
	 *
	 * @return string `/wcabe/g2/mcp`
	 */
	public static function route(): string {
		return '/' . self::ROUTE_NAMESPACE . '/' . self::ROUTE;
	}

	/**
	 * Forget this request's registrations. Test seam only: the abilities
	 * registry is a process singleton, so tests unregister and reset.
	 *
	 * @internal
	 */
	public static function reset(): void {
		self::$names        = [];
		self::$server_state = 'none';
	}
}
