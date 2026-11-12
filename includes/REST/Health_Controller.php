<?php
/**
 * REST controller for Catalog Health (#368).
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\REST;

use WCABE_G2\Helpers\Permission_Helper;
use WCABE_G2\Services\Health_Check_Registry;
use WCABE_G2\Services\Health_Scan_Service;

defined( 'ABSPATH' ) || exit;

/**
 * GET /health (the checks, their last results, muted ids, the score),
 * POST /health/scan/{check} (count one check and store it),
 * POST /health/mute (mute or unmute a check). Every route needs manage_woocommerce.
 */
class Health_Controller extends \WP_REST_Controller {

	protected $namespace = 'wcabe/g2';
	protected $rest_base = 'health';

	public function register_routes(): void {
		register_rest_route( $this->namespace, '/' . $this->rest_base, [
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_health' ],
				'permission_callback' => [ Permission_Helper::class, 'rest_permission_check' ],
			],
		] );

		register_rest_route( $this->namespace, '/' . $this->rest_base . '/scan/(?P<check>[a-z0-9_-]+)', [
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'scan' ],
				'permission_callback' => [ Permission_Helper::class, 'rest_permission_check' ],
			],
		] );

		register_rest_route( $this->namespace, '/' . $this->rest_base . '/mute', [
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'mute' ],
				'permission_callback' => [ Permission_Helper::class, 'rest_permission_check' ],
				'args'                => [
					'check' => [
						'type'     => 'string',
						'required' => true,
					],
					'muted' => [
						'type'     => 'boolean',
						'required' => true,
					],
				],
			],
		] );
	}

	/**
	 * The checks with their last results, and the score.
	 */
	public function get_health( \WP_REST_Request $request ): \WP_REST_Response {
		return rest_ensure_response( self::payload() );
	}

	/**
	 * Count one check now and store the result.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function scan( \WP_REST_Request $request ) {
		$id = (string) $request['check'];
		if ( null === Health_Check_Registry::get( $id ) ) {
			return self::unknown_check();
		}
		if ( function_exists( 'wc_set_time_limit' ) ) {
			wc_set_time_limit( 120 );
		}

		( new Health_Scan_Service() )->scan_check( $id );

		$payload = self::payload();
		$checks  = array_values( array_filter( $payload['checks'], static fn( array $c ): bool => $c['id'] === $id ) );
		return rest_ensure_response(
			[
				'check'  => $checks[0] ?? null,
				'score'  => $payload['score'],
				'scores' => $payload['scores'],
			]
		);
	}

	/**
	 * Mute or unmute a check for the whole site.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function mute( \WP_REST_Request $request ) {
		$id = (string) $request->get_param( 'check' );
		if ( null === Health_Check_Registry::get( $id ) ) {
			return self::unknown_check();
		}
		( new Health_Scan_Service() )->set_muted( $id, (bool) $request->get_param( 'muted' ) );
		return rest_ensure_response( self::payload() );
	}

	/**
	 * The three routes' payload: every check with its last result and its fix
	 * (the Bulk Edit rows "Fix in bulk" prefills, #370), and the score. The fix
	 * is added here, not in checks_with_results(), which also feeds the score
	 * on every plugin page.
	 *
	 * `scores` holds the named extra scores extensions compute (Pro's Feed
	 * readiness, #372), see Health_Scan_Service::extra_scores().
	 *
	 * @return array{checks: array<int, array<string, mixed>>, score: array<string, mixed>, scores: array<string, array<string, mixed>>}
	 */
	public static function payload(): array {
		$checks = Health_Scan_Service::checks_with_results();
		$fixes  = Health_Check_Registry::fixes();
		return [
			'checks' => array_map( static fn( array $check ): array => $check + [ 'fix' => $fixes[ $check['id'] ] ?? null ], $checks ),
			'score'  => \WCABE_G2\Services\Health_Score::compute( Health_Scan_Service::score_inputs( $checks ), 'core' ),
			'scores' => Health_Scan_Service::extra_scores( $checks ),
		];
	}

	private static function unknown_check(): \WP_Error {
		return new \WP_Error(
			'wcabe_g2_health_unknown_check',
			__( 'Unknown Catalog Health check.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
			[ 'status' => 404 ]
		);
	}
}
