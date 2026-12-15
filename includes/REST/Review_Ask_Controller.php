<?php
/**
 * REST: the review ask's choices (#447).
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\REST;

use WCABE_G2\Helpers\Permission_Helper;
use WCABE_G2\Services\Review_Ask_Service;

defined( 'ABSPATH' ) || exit;

/**
 * Stores a manager's answer to the review ask. Requires manage_woocommerce.
 *
 *   POST /review-ask { choice: review|later|dismiss }  { recorded: bool }
 *
 * recorded is false when nothing changed (the ask has not started or is
 * already closed), so repeating a request is harmless. Like notices/dismiss it
 * writes no product data, so an application password may use it.
 */
class Review_Ask_Controller extends \WP_REST_Controller {

	protected $namespace = 'wcabe/g2';
	protected $rest_base = 'review-ask';

	public function register_routes(): void {
		register_rest_route( $this->namespace, '/' . $this->rest_base, [
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'record' ],
				'permission_callback' => [ Permission_Helper::class, 'rest_permission_check' ],
				'args'                => [
					'choice' => [
						'type'     => 'string',
						'enum'     => [ Review_Ask_Service::CHOICE_REVIEW, Review_Ask_Service::CHOICE_LATER, Review_Ask_Service::CHOICE_DISMISS ],
						'required' => true,
					],
				],
			],
		] );
	}

	public function record( \WP_REST_Request $request ): \WP_REST_Response {
		$recorded = ( new Review_Ask_Service() )->record( (string) $request->get_param( 'choice' ), time() );
		return rest_ensure_response( [ 'recorded' => $recorded ] );
	}
}
