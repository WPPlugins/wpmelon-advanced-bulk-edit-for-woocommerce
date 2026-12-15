<?php
/**
 * "Connect Claude" (#443): an application password for a store manager, and the
 * two values Claude's custom connector asks for (the MCP server URL and a ready
 * `Authorization` header), so a shop owner never base64-encodes a password by hand.
 *
 * Core does the credential: WP_Application_Passwords::create_new_application_password(),
 * with the checks core's REST route runs before it (availability, the user, multisite
 * membership, `create_app_password`). The password is returned once and never stored
 * or logged here.
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\Services;

use WCABE_G2\Abilities\Abilities_Registrar;

defined( 'ABSPATH' ) || exit;

class Agent_Connection_Service {

	/** The application password's name (" 2", " 3"… when the user already has one). */
	public const NAME = 'Claude (Bulk Edit)';

	/** Marks the passwords this helper made (core's schema wants a UUID). */
	public const APP_ID = '6f1d3c52-8e4b-4f8a-9b7e-2c5a0d9e4b13';

	/** The most users the picker lists. */
	public const MAX_CANDIDATES = 50;

	/** Users read per get_users() page while looking for eligible ones (#452). */
	private const SCAN_PAGE = 100;

	/** The most users one picker request reads (#452); beyond it `more` is set and search finds the rest. */
	public const MAX_SCANNED = 2000;

	/**
	 * Why a connection can't work right now, or null when it can. The first
	 * reason wins, in the order the owner fixes them.
	 *
	 * @param string $adapter_class The MCP Adapter's class (a test seam).
	 * @return array{code: string, message: string}|null
	 */
	public static function availability( string $adapter_class = Abilities_Registrar::ADAPTER_CLASS ): ?array {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return self::reason( 'wordpress', __( 'Needs WordPress 6.9 or newer.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ) );
		}
		if ( ! Abilities_Registrar::enabled() ) {
			return self::reason( 'setting_off', __( 'Turn on "Let AI agents use Bulk Edit" first.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ) );
		}
		$adapter = Abilities_Registrar::adapter_state( $adapter_class );
		if ( 'missing' === $adapter ) {
			return self::reason( 'adapter_missing', __( 'Install and activate the free MCP Adapter plugin first. Claude connects through it.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ) );
		}
		if ( 'supported' !== $adapter ) {
			return self::reason( 'adapter_unsupported', __( "Your MCP Adapter version isn't supported yet. Update Advanced Bulk Edit or the MCP Adapter.", 'wpmelon-advanced-bulk-edit-for-woocommerce' ) );
		}
		if ( 'failed' === self::server_state() ) {
			return self::reason( 'server_failed', __( "The MCP Adapter didn't accept Advanced Bulk Edit's connection. Update both plugins, then reload this page.", 'wpmelon-advanced-bulk-edit-for-woocommerce' ) );
		}
		if ( ! wp_is_application_passwords_available() ) {
			return wp_is_application_passwords_supported()
				? self::reason( 'app_passwords_off', __( 'Application passwords are turned off on this site, often by a security plugin. Turn them back on to connect Claude.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ) )
				: self::reason( 'https', __( 'Your site needs HTTPS (a web address starting with https://). WordPress allows application passwords only then.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ) );
		}
		return null;
	}

	/**
	 * The users the current user may create a connection for: store managers
	 * (`manage_woocommerce`) whose application passwords they may create, the
	 * current user first. At most MAX_CANDIDATES; see find_candidates().
	 *
	 * @param int $current_user_id The current user.
	 * @return list<array{id: int, login: string, name: string, administrator: bool, current: bool, available: bool}>
	 */
	public static function candidates( int $current_user_id ): array {
		return self::find_candidates( $current_user_id )['users'];
	}

	/**
	 * The eligible users for the picker, filtered BEFORE the limit (#452): a
	 * store with more managers than MAX_CANDIDATES, or with managers the caller
	 * may not connect sorted first, still lists every eligible one up to the
	 * limit, and `more` says when others exist (the dialog then offers search).
	 *
	 * Pages through get_users() in a stable order (display name, then ID) and
	 * checks each user with user_problem(); at most MAX_SCANNED users are read
	 * per request, and reaching that bound sets `more` (it may then be set
	 * although every eligible user is listed: the search box is harmless). The current user leads when eligible and, under a search,
	 * when they match it; they count toward the limit.
	 *
	 * @param int    $current_user_id The current user.
	 * @param string $search          A name or username to look for ('' for none).
	 * @return array{users: list<array{id: int, login: string, name: string, administrator: bool, current: bool, available: bool}>, more: bool}
	 */
	public static function find_candidates( int $current_user_id, string $search = '' ): array {
		$search = self::search_term( $search );
		$query  = [
			'capability'  => 'manage_woocommerce',
			'orderby'     => [ 'display_name' => 'ASC', 'ID' => 'ASC' ],
			'fields'      => 'all',
			'count_total' => false,
		];
		if ( '' !== $search ) {
			$query['search']         = '*' . $search . '*';
			$query['search_columns'] = [ 'user_login', 'user_nicename', 'display_name' ];
		}

		$list = [];
		$seen = [];
		$add  = static function ( \WP_User $user ) use ( &$list, &$seen, $current_user_id ): void {
			$id = (int) $user->ID;
			if ( isset( $seen[ $id ] ) || null !== self::user_problem( $user ) ) {
				return;
			}
			$seen[ $id ] = true;
			$list[]      = self::candidate_row( $user, $current_user_id );
		};

		// The current user first: outside the scan, so a super admin without a
		// role here is still offered, and a match is never cut off by the limit.
		$current = get_userdata( $current_user_id );
		if ( $current && user_can( $current, 'manage_woocommerce' ) ) {
			$matches = '' === $search || [] !== get_users(
				array_diff_key( $query, [ 'capability' => true ] ) + [ 'include' => [ $current_user_id ], 'blog_id' => 0, 'number' => 1 ]
			);
			if ( $matches ) {
				$add( $current );
			}
		}

		$scanned = 0;
		$more    = false;
		for ( $page = 1; ; $page++ ) {
			$users = get_users( $query + [ 'number' => self::SCAN_PAGE, 'paged' => $page ] );
			foreach ( $users as $user ) {
				$add( $user );
				if ( count( $list ) > self::MAX_CANDIDATES ) {
					$more = true;
					break 2;
				}
			}
			$scanned += count( $users );
			if ( count( $users ) < self::SCAN_PAGE ) {
				break;
			}
			if ( $scanned >= self::MAX_SCANNED ) {
				$more = true; // Users left unread: the dialog offers search.
				break;
			}
		}

		return [
			'users' => array_slice( $list, 0, self::MAX_CANDIDATES ),
			'more'  => $more,
		];
	}

	/**
	 * A search term as the picker sends it: trimmed, plain text, at most 100
	 * characters (longer is cut, never refused); '' for none.
	 *
	 * @param string $search Raw term.
	 */
	public static function search_term( string $search ): string {
		$search = trim( sanitize_text_field( $search ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $search, 0, 100 ) : substr( $search, 0, 100 );
	}

	/**
	 * One user as the picker lists them.
	 *
	 * @param \WP_User $user            User.
	 * @param int      $current_user_id The current user.
	 * @return array{id: int, login: string, name: string, administrator: bool, current: bool, available: bool}
	 */
	private static function candidate_row( \WP_User $user, int $current_user_id ): array {
		$id = (int) $user->ID;
		return [
			'id'            => $id,
			'login'         => (string) $user->user_login,
			'name'          => (string) $user->display_name,
			'administrator' => user_can( $user, 'manage_options' ),
			'current'       => $id === $current_user_id,
			// A colon in the login can't be carried by Basic auth (create() refuses it too).
			'available'     => wp_is_application_passwords_available_for_user( $user ) && ! str_contains( (string) $user->user_login, ':' ),
		];
	}

	/**
	 * Create the connection for a user: an application password, and the values
	 * Claude's custom connector asks for.
	 *
	 * @param int    $user_id       The user Claude signs in as.
	 * @param string $adapter_class The MCP Adapter's class (a test seam).
	 * @return array{server_url: string, header: string, user: array{id: int, login: string, name: string}, name: string, uuid: string, revoke_url: string}|\WP_Error
	 */
	public static function create( int $user_id, string $adapter_class = Abilities_Registrar::ADAPTER_CLASS ) {
		$unavailable = self::availability( $adapter_class );
		if ( null !== $unavailable ) {
			return new \WP_Error( 'wcabe_g2_agent_connection_' . $unavailable['code'], $unavailable['message'], [ 'status' => 400 ] );
		}

		$user = $user_id > 0 ? get_userdata( $user_id ) : false;
		if ( ! $user || ! $user->exists() ) {
			return new \WP_Error( 'wcabe_g2_agent_connection_user', __( 'That user no longer exists.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), [ 'status' => 404 ] );
		}
		$problem = self::user_problem( $user );
		if ( null !== $problem ) {
			return $problem;
		}
		if ( ! wp_is_application_passwords_available_for_user( $user ) ) {
			return new \WP_Error( 'wcabe_g2_agent_connection_user_off', __( 'Application passwords are turned off for this user. Pick another user, or ask whoever manages the site.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), [ 'status' => 400 ] );
		}
		if ( str_contains( (string) $user->user_login, ':' ) ) {
			// Basic auth splits the user name from the password at the first colon.
			return new \WP_Error( 'wcabe_g2_agent_connection_login', __( "This user's login name contains a colon, which the sign-in can't carry. Pick another user.", 'wpmelon-advanced-bulk-edit-for-woocommerce' ), [ 'status' => 400 ] );
		}

		$created = \WP_Application_Passwords::create_new_application_password(
			$user->ID,
			wp_slash(
				[
					'name'   => self::unique_name( (int) $user->ID ),
					'app_id' => self::APP_ID,
				]
			)
		);
		if ( is_wp_error( $created ) ) {
			return new \WP_Error( 'wcabe_g2_agent_connection_failed', __( "WordPress couldn't create the application password. Try again.", 'wpmelon-advanced-bulk-edit-for-woocommerce' ), [ 'status' => 500 ] );
		}
		[ $password, $item ] = $created;

		return [
			'server_url' => rest_url( Abilities_Registrar::ROUTE_NAMESPACE . '/' . Abilities_Registrar::ROUTE ),
			'header'     => 'Basic ' . base64_encode( $user->user_login . ':' . $password ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic auth, not obfuscation.
			'user'       => [
				'id'    => (int) $user->ID,
				'login' => (string) $user->user_login,
				'name'  => (string) $user->display_name,
			],
			'name'       => (string) $item['name'],
			'uuid'       => (string) $item['uuid'],
			'revoke_url' => ( get_current_user_id() === (int) $user->ID ? admin_url( 'profile.php' ) : add_query_arg( 'user_id', (int) $user->ID, admin_url( 'user-edit.php' ) ) ) . '#application-passwords-section',
		];
	}

	/**
	 * Why the current user can't make a connection for this user, or null. The
	 * checks core's application-passwords route runs, plus ours: the abilities
	 * need `manage_woocommerce`.
	 *
	 * @param \WP_User $user The user Claude would sign in as.
	 * @return \WP_Error|null
	 */
	private static function user_problem( \WP_User $user ): ?\WP_Error {
		if ( is_multisite() && ! user_can( $user->ID, 'manage_sites' ) && ! is_user_member_of_blog( $user->ID ) ) {
			return new \WP_Error( 'wcabe_g2_agent_connection_user', __( 'That user is not a member of this site.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), [ 'status' => 404 ] );
		}
		if ( ! current_user_can( 'create_app_password', $user->ID ) ) {
			return new \WP_Error( 'wcabe_g2_agent_connection_forbidden', __( "You can't create an application password for that user.", 'wpmelon-advanced-bulk-edit-for-woocommerce' ), [ 'status' => 403 ] );
		}
		if ( ! user_can( $user, 'manage_woocommerce' ) ) {
			return new \WP_Error( 'wcabe_g2_agent_connection_role', __( 'That user needs the Shop manager or Administrator role: Claude can only use Bulk Edit as someone who manages the store.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), [ 'status' => 400 ] );
		}
		return null;
	}

	/**
	 * NAME, or NAME plus the first free number. Core 7.1 accepts duplicate names;
	 * a number keeps the user's list readable when they connect twice.
	 *
	 * @param int $user_id The user.
	 * @return string
	 */
	private static function unique_name( int $user_id ): string {
		$name = self::NAME;
		for ( $n = 2; \WP_Application_Passwords::application_name_exists_for_user( $user_id, $name ) && $n < 100; $n++ ) {
			$name = self::NAME . ' ' . $n;
		}
		return $name;
	}

	/**
	 * This request's server creation, or the stored outcome when it did not run.
	 *
	 * @return string 'none', 'created' or 'failed'.
	 */
	private static function server_state(): string {
		$state = Abilities_Registrar::server_state();
		return 'none' !== $state ? $state : Abilities_Registrar::stored_server_state();
	}

	/**
	 * @param string $code    Our reason code.
	 * @param string $message Plain words for the owner.
	 * @return array{code: string, message: string}
	 */
	private static function reason( string $code, string $message ): array {
		return [
			'code'    => $code,
			'message' => $message,
		];
	}
}
