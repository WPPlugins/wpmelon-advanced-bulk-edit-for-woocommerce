<?php
/**
 * REST controller for dismissing the plugin's admin notices (stored as user meta).
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\REST;

use WCABE_G2\Helpers\Permission_Helper;
use WCABE_G2\Helpers\Upgrade_Offer;

defined( 'ABSPATH' ) || exit;

class Notices_Controller extends \WP_REST_Controller {

	protected $namespace = 'wcabe/g2';
	protected $rest_base = 'notices';

	/** The ids of the notices a user dismissed, removed by uninstall.php. */
	public const META_KEY = 'wcabe_g2_dismissed_notices';

	/** Every notice that can be dismissed. */
	private const NOTICE_IDS = [ Upgrade_Offer::NOTICE_ID ];

	public function register_routes(): void {
		register_rest_route( $this->namespace, '/' . $this->rest_base . '/dismiss', [
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'dismiss' ],
				'permission_callback' => [ Permission_Helper::class, 'rest_permission_check' ],
				'args'                => [
					'notice' => [
						'type'     => 'string',
						'enum'     => self::NOTICE_IDS,
						'required' => true,
					],
				],
			],
		] );
	}

	/**
	 * Dismiss a notice for the current user, for good. Repeating it changes nothing.
	 */
	public function dismiss( \WP_REST_Request $request ): \WP_REST_Response {
		$user_id   = get_current_user_id();
		$notice    = (string) $request->get_param( 'notice' );
		$dismissed = self::dismissed_ids( $user_id );

		if ( ! in_array( $notice, $dismissed, true ) ) {
			$dismissed[] = $notice;
			update_user_meta( $user_id, self::META_KEY, $dismissed );
		}

		return rest_ensure_response( [ 'dismissed' => true ] );
	}

	public static function is_dismissed( int $user_id, string $notice ): bool {
		return in_array( $notice, self::dismissed_ids( $user_id ), true );
	}

	/**
	 * @return list<string>
	 */
	private static function dismissed_ids( int $user_id ): array {
		$stored = get_user_meta( $user_id, self::META_KEY, true );
		if ( ! is_array( $stored ) ) {
			return [];
		}
		return array_values( array_filter( $stored, 'is_string' ) );
	}
}
