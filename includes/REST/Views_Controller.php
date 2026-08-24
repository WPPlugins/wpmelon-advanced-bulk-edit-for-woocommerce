<?php
/**
 * REST controller for saved views.
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\REST;

use WCABE_G2\Helpers\Page_Size_Helper;
use WCABE_G2\Helpers\Permission_Helper;
use WCABE_G2\Services\View_Service;

defined( 'ABSPATH' ) || exit;

class Views_Controller extends \WP_REST_Controller {

	protected $namespace = 'wcabe/g2';
	protected $rest_base = 'views';

	/**
	 * Validate a view name parameter.
	 *
	 * @param mixed $value
	 * @return true|\WP_Error
	 */
	public static function validate_view_name( $value ) {
		$trimmed = trim( (string) $value );
		if ( '' === $trimmed ) {
			return new \WP_Error(
				'rest_invalid_param',
				__( 'View name cannot be empty.', 'wpmelon-advanced-bulk-edit-for-woocommerce' )
			);
		}
		if ( mb_strlen( $trimmed ) > 100 ) {
			return new \WP_Error(
				'rest_invalid_param',
				__( 'View name must be 100 characters or fewer.', 'wpmelon-advanced-bulk-edit-for-woocommerce' )
			);
		}
		// Validate the SANITIZED value too — WP core runs validate_callback on the
		// raw param before sanitize_callback, so a raw value like '<b></b>' passes
		// the non-empty check above but sanitizes to '' and would otherwise persist
		// a blank-named view.
		if ( '' === trim( sanitize_text_field( $trimmed ) ) ) {
			return new \WP_Error(
				'rest_invalid_param',
				__( 'View name cannot be empty.', 'wpmelon-advanced-bulk-edit-for-woocommerce' )
			);
		}
		return true;
	}

	public function register_routes(): void {
		register_rest_route( $this->namespace, '/' . $this->rest_base, [
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_items' ],
				'permission_callback' => [ Permission_Helper::class, 'rest_permission_check' ],
			],
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'create_item' ],
				'permission_callback' => [ Permission_Helper::class, 'rest_permission_check' ],
				'args'                => [
					'name' => [
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => [ __CLASS__, 'validate_view_name' ],
					],
					'filters' => [
						'required' => true,
						'type'     => 'object',
					],
					'column_state' => [
						'required' => true,
						'type'     => 'array',
					],
					// No minimum/maximum/validate_callback: a malformed page_size
					// must not fail the whole view save. clamp() bounds any input,
					// including non-scalars, without erroring.
					'page_size' => [
						'required'          => false,
						'type'              => 'integer',
						'sanitize_callback' => [ Page_Size_Helper::class, 'clamp' ],
					],
					'is_default' => [
						'required' => false,
						'type'     => 'boolean',
						'default'  => false,
					],
				],
			],
		] );

		register_rest_route( $this->namespace, '/' . $this->rest_base . '/(?P<id>[a-zA-Z0-9_]+)', [
			[
				'methods'             => \WP_REST_Server::EDITABLE,
				'callback'            => [ $this, 'update_item' ],
				'permission_callback' => [ Permission_Helper::class, 'rest_permission_check' ],
				'args'                => [
					'id' => [
						'required' => true,
						'type'     => 'string',
					],
					'name' => [
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => [ __CLASS__, 'validate_view_name' ],
					],
					'filters' => [
						'required' => false,
						'type'     => 'object',
					],
					'column_state' => [
						'required' => false,
						'type'     => 'array',
					],
					'page_size' => [
						'required'          => false,
						'type'              => 'integer',
						'sanitize_callback' => [ Page_Size_Helper::class, 'clamp' ],
					],
					'is_default' => [
						'required' => false,
						'type'     => 'boolean',
					],
				],
			],
			[
				'methods'             => \WP_REST_Server::DELETABLE,
				'callback'            => [ $this, 'delete_item' ],
				'permission_callback' => [ Permission_Helper::class, 'rest_permission_check' ],
				'args'                => [
					'id' => [
						'required' => true,
						'type'     => 'string',
					],
				],
			],
		] );
	}

	/**
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response
	 */
	public function get_items( $request ): \WP_REST_Response {
		$service = new View_Service();
		$views   = $service->get_views( get_current_user_id() );

		return rest_ensure_response( [
			'views' => $views,
		] );
	}

	/**
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response
	 */
	public function create_item( $request ): \WP_REST_Response {
		$service = new View_Service();

		$data = [
			'name'         => $request->get_param( 'name' ),
			'filters'      => $request->get_param( 'filters' ),
			'column_state' => $request->get_param( 'column_state' ),
			'page_size'    => $request->get_param( 'page_size' ),
			'is_default'   => $request->get_param( 'is_default' ),
		];

		$result = $service->create_view( get_current_user_id(), $data );

		if ( is_wp_error( $result ) ) {
			$status = $result->get_error_data()['status'] ?? 400;
			return new \WP_REST_Response(
				[
					'code'    => $result->get_error_code(),
					'message' => $result->get_error_message(),
				],
				$status
			);
		}

		return new \WP_REST_Response( $result, 201 );
	}

	/**
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response
	 */
	public function update_item( $request ): \WP_REST_Response {
		$service = new View_Service();
		$view_id = $request->get_param( 'id' );

		$data = [];
		if ( null !== $request->get_param( 'name' ) ) {
			$data['name'] = $request->get_param( 'name' );
		}
		if ( null !== $request->get_param( 'filters' ) ) {
			$data['filters'] = $request->get_param( 'filters' );
		}
		if ( null !== $request->get_param( 'column_state' ) ) {
			$data['column_state'] = $request->get_param( 'column_state' );
		}
		if ( null !== $request->get_param( 'page_size' ) ) {
			$data['page_size'] = $request->get_param( 'page_size' );
		}
		if ( null !== $request->get_param( 'is_default' ) ) {
			$data['is_default'] = $request->get_param( 'is_default' );
		}

		$result = $service->update_view( get_current_user_id(), $view_id, $data );

		if ( is_wp_error( $result ) ) {
			$status = $result->get_error_data()['status'] ?? 400;
			return new \WP_REST_Response(
				[
					'code'    => $result->get_error_code(),
					'message' => $result->get_error_message(),
				],
				$status
			);
		}

		return rest_ensure_response( $result );
	}

	/**
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response
	 */
	public function delete_item( $request ): \WP_REST_Response {
		$service = new View_Service();
		$view_id = $request->get_param( 'id' );

		$result = $service->delete_view( get_current_user_id(), $view_id );

		if ( is_wp_error( $result ) ) {
			$status = $result->get_error_data()['status'] ?? 400;
			return new \WP_REST_Response(
				[
					'code'    => $result->get_error_code(),
					'message' => $result->get_error_message(),
				],
				$status
			);
		}

		return new \WP_REST_Response( null, 204 );
	}
}
