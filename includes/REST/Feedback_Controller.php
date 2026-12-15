<?php
/**
 * REST: the "Send feedback" window (#448).
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\REST;

use WCABE_G2\Helpers\Feedback_Context;
use WCABE_G2\Helpers\Permission_Helper;
use WCABE_G2\Services\Feedback_Service;

defined( 'ABSPATH' ) || exit;

/**
 * Requires manage_woocommerce (and core's REST nonce from the screen).
 *
 *   GET  /feedback/context?columns=sku,regular_price&filters=category|in,price|between
 *        The technical details the window shows before anything is sent. Plain
 *        comma lists keep the URL short on sites with many columns; neither a
 *        key nor an operator can hold `,` or `|` (Feedback_Context).
 *   POST /feedback { message, email?, context? }  201 { sent: true }
 *        Relays the message to WPMelon's Support Desk; `context` is the object
 *        the window showed, or absent when "Include technical details" is off.
 *
 * Neither route stores anything. Both are screen-only: an application password
 * can't send a message off-site in the site's name, nor read the plugin list.
 */
class Feedback_Controller extends \WP_REST_Controller {

	protected $namespace = 'wcabe/g2';
	protected $rest_base = 'feedback';

	public function register_routes(): void {
		register_rest_route( $this->namespace, '/' . $this->rest_base . '/context', [
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_context' ],
				'permission_callback' => [ Permission_Helper::class, 'rest_permission_check' ],
				'args'                => [
					'columns' => [
						'description' => 'Visible column keys, comma-separated.',
						'type'        => 'string',
						'default'     => '',
					],
					'filters' => [
						'description' => 'Active filters as field|operator, comma-separated.',
						'type'        => 'string',
						'default'     => '',
					],
				],
			],
		] );

		register_rest_route( $this->namespace, '/' . $this->rest_base, [
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'send' ],
				'permission_callback' => [ Permission_Helper::class, 'rest_permission_check' ],
				'args'                => [
					'message' => [
						'type'     => 'string',
						'required' => true,
					],
					'email'   => [
						'type'    => 'string',
						'default' => '',
					],
					'context' => [
						'type'    => [ 'object', 'null' ],
						'default' => null,
					],
				],
			],
		] );
	}

	/**
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_context( \WP_REST_Request $request ) {
		// Screen-only too: the details list the site's plugins and versions.
		$locked = Settings_Controller::screen_only_error();
		if ( null !== $locked ) {
			return $locked;
		}
		$columns = self::split( (string) $request->get_param( 'columns' ) );
		$filters = [];
		foreach ( self::split( (string) $request->get_param( 'filters' ) ) as $pair ) {
			$parts = explode( '|', $pair );
			if ( 2 === count( $parts ) ) {
				$filters[] = [
					'field'    => $parts[0],
					'operator' => $parts[1],
				];
			}
		}
		$response = rest_ensure_response( Feedback_Context::build( $columns, $filters ) );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * A comma list as its non-empty parts.
	 *
	 * @param string $list Comma list.
	 * @return list<string>
	 */
	private static function split( string $list ): array {
		return array_values( array_filter( explode( ',', $list ), static fn( string $part ): bool => '' !== $part ) );
	}

	/**
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function send( \WP_REST_Request $request ) {
		$locked = Settings_Controller::screen_only_error();
		if ( null !== $locked ) {
			return $locked;
		}

		$context = $request->get_param( 'context' );
		$sent    = ( new Feedback_Service() )->send(
			(string) $request->get_param( 'message' ),
			(string) $request->get_param( 'email' ),
			is_array( $context ) ? $context : null
		);
		if ( is_wp_error( $sent ) ) {
			return $sent;
		}
		return new \WP_REST_Response( [ 'sent' => true ], 201 );
	}
}
