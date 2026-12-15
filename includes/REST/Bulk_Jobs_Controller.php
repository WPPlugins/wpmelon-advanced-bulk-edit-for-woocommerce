<?php
/**
 * REST controller for bulk jobs.
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\REST;

use WCABE_G2\Helpers\Permission_Helper;
use WCABE_G2\Helpers\Product_Helper;
use WCABE_G2\Services\Bulk_Job_Service;
use WCABE_G2\Services\Review_Ask_Service;

defined( 'ABSPATH' ) || exit;

/**
 * The bulk-job API (Change Simulator design §12): create a preview, advance
 * its scan, read its status and items (#296); apply it, run its steps,
 * cancel and resume it (#297); dismiss its completion notice (#298). The
 * service checks ownership; every route needs `manage_woocommerce`.
 */
class Bulk_Jobs_Controller extends \WP_REST_Controller {

	use Raises_Resource_Limits;

	/** Most items per page of `GET bulk-jobs/{id}/items`. */
	public const MAX_ITEMS_PER_PAGE = 100;

	protected $namespace = 'wcabe/g2';
	protected $rest_base = 'bulk-jobs';

	/** A job uuid (wp_generate_uuid4()). */
	private const UUID_PATTERN = '(?P<id>[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})';

	public function register_routes(): void {
		register_rest_route( $this->namespace, '/' . $this->rest_base, [
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'create_job' ],
				'permission_callback' => [ Permission_Helper::class, 'rest_permission_check' ],
				'args'                => $this->get_create_params(),
			],
		] );

		register_rest_route( $this->namespace, '/' . $this->rest_base . '/' . self::UUID_PATTERN, [
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_job' ],
				'permission_callback' => [ Permission_Helper::class, 'rest_permission_check' ],
			],
		] );

		register_rest_route( $this->namespace, '/' . $this->rest_base . '/' . self::UUID_PATTERN . '/simulate', [
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'simulate_job' ],
				'permission_callback' => [ Permission_Helper::class, 'rest_permission_check' ],
			],
		] );

		foreach ( [ 'apply', 'run', 'cancel', 'resume', 'acknowledge' ] as $action ) {
			register_rest_route( $this->namespace, '/' . $this->rest_base . '/' . self::UUID_PATTERN . '/' . $action, [
				[
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => [ $this, $action . '_job' ],
					'permission_callback' => [ Permission_Helper::class, 'rest_permission_check' ],
				],
			] );
		}

		register_rest_route( $this->namespace, '/' . $this->rest_base . '/' . self::UUID_PATTERN . '/items', [
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_job_items' ],
				'permission_callback' => [ Permission_Helper::class, 'rest_permission_check' ],
				'args'                => [
					'state'    => [
						'description' => __( 'Item states to list; all when omitted.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						'type'        => 'array',
						'items'       => [
							'type' => 'string',
							'enum' => Bulk_Job_Service::ITEM_STATES,
						],
						'default'     => [],
					],
					'page'     => [
						'description' => __( 'Current page.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						'type'        => 'integer',
						'default'     => 1,
						'minimum'     => 1,
					],
					'per_page' => [
						'description' => __( 'Items per page.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						'type'        => 'integer',
						'default'     => self::MAX_ITEMS_PER_PAGE,
						'minimum'     => 1,
						'maximum'     => self::MAX_ITEMS_PER_PAGE,
					],
				],
			],
		] );
	}

	/**
	 * Args of `POST bulk-jobs`: the products route's filter args, never a copy
	 * (#275), so an extension's filter (`wcabe_g2_rest_query_args`) applies here
	 * too; or `product_ids`. Plus the sort, the variations toggle and the
	 * operations. The direction is `sort_dir` only: a new route takes no legacy
	 * `order` (#254).
	 *
	 * @return array
	 */
	public function get_create_params(): array {
		return array_merge(
			( new Products_Controller() )->get_filter_params(),
			[
				// No default: sent at all, it selects the ids scope, and a list with
				// no valid id is a 400, never the filters (the whole catalogue).
				'product_ids'                          => [
					'description'       => __( 'Specific product or variation IDs, in order. Takes the place of the filters.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
					'type'              => 'array',
					'items'             => [ 'type' => 'integer' ],
					// NOT absint: absint( -7 ) is 7, an unrelated product.
					'sanitize_callback' => static function ( $value ) {
						return is_array( $value ) ? Product_Helper::normalize_product_ids( $value ) : [];
					},
				],
				'include_variations'                   => [
					'description'       => __( 'Cover the variations the grid lists under each product.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
					'type'              => 'boolean',
					'default'           => false,
					'sanitize_callback' => 'rest_sanitize_boolean',
				],
				'orderby'                              => [
					'description'       => __( 'Sort column: the job order.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
					'type'              => 'string',
					'default'           => 'id',
					// Request-time validation, as on the products route (see there).
					'validate_callback' => [ Products_Controller::class, 'validate_orderby' ],
				],
				Products_Controller::SORT_DIR_PARAM => Products_Controller::sort_dir_arg(),
				'operations'                           => [
					'description' => __( 'Bulk operations, in the Bulk Edit panel\'s wire shape.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
					'type'        => 'array',
					'required'    => true,
					'minItems'    => 1,
					'items'       => [ 'type' => 'object' ],
				],
			]
		);
	}

	/**
	 * `POST bulk-jobs`: create a preview.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_job( \WP_REST_Request $request ) {
		$locked = Settings_Controller::screen_only_error();
		if ( null !== $locked ) {
			return $locked;
		}
		$this->raise_resource_limits();

		$direction   = $request->get_param( Products_Controller::SORT_DIR_PARAM );
		$product_ids = $request->get_param( 'product_ids' );
		$args        = [
			'product_ids'        => null === $product_ids ? null : (array) $product_ids,
			'include_variations' => (bool) $request->get_param( 'include_variations' ),
			'orderby'            => (string) $request->get_param( 'orderby' ),
			'sort_dir'           => is_string( $direction ) ? $direction : '',
			'operations'         => (array) $request->get_param( 'operations' ),
		];
		if ( null === $args['product_ids'] ) {
			$args['filters'] = Products_Controller::build_filters( $request );
		}

		try {
			$result = $this->service()->create( $args, get_current_user_id() );
		} catch ( \RuntimeException $e ) {
			// The only exceptions create() lets through: the products query lost its
			// filters, an extension filter could not decide what matches (#352), or
			// its statement ran out of its time limit or failed (#400).
			return Products_Controller::query_error( $e );
		}

		return is_wp_error( $result ) ? $result : new \WP_REST_Response( $result, 201 );
	}

	/**
	 * `GET bulk-jobs/{id}`: status, progress and counts. Runs nothing.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_job( \WP_REST_Request $request ) {
		return rest_ensure_response( $this->service()->get_status( (string) $request['id'] ) );
	}

	/**
	 * `POST bulk-jobs/{id}/simulate`: advance the scan by one time budget.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function simulate_job( \WP_REST_Request $request ) {
		$locked = Settings_Controller::screen_only_error();
		if ( null !== $locked ) {
			return $locked;
		}
		$this->raise_resource_limits();
		return rest_ensure_response( $this->service()->simulate( (string) $request['id'], get_current_user_id() ) );
	}

	/**
	 * `POST bulk-jobs/{id}/apply`: create the new terms once, queue the job,
	 * schedule its WP-Cron tick and kick WP-Cron (the only route that does:
	 * spawn_cron() redirects GET requests under ALTERNATE_WP_CRON).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function apply_job( \WP_REST_Request $request ) {
		$locked = Settings_Controller::screen_only_error();
		if ( null !== $locked ) {
			return $locked;
		}
		$this->raise_resource_limits();
		// Before the apply, which kicks WP-Cron: a tick may finish a small job
		// before this request returns, and the review ask counts it then (#447).
		$review_ask = new Review_Ask_Service();
		$review_ask->watch_job( (string) $request['id'] );
		$result = $this->service()->apply( (string) $request['id'], get_current_user_id() );
		if ( is_wp_error( $result ) ) {
			$review_ask->unwatch_job( (string) $request['id'] );
			return $result;
		}
		$this->kick_cron();
		return new \WP_REST_Response( $result, 202 );
	}

	/**
	 * `POST bulk-jobs/{id}/run`: one apply step, or `busy` while another
	 * driver holds the job.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function run_job( \WP_REST_Request $request ) {
		$locked = Settings_Controller::screen_only_error();
		if ( null !== $locked ) {
			return $locked;
		}
		$this->raise_resource_limits();
		return rest_ensure_response( $this->service()->run( (string) $request['id'], get_current_user_id() ) );
	}

	/**
	 * `POST bulk-jobs/{id}/cancel`.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function cancel_job( \WP_REST_Request $request ) {
		return rest_ensure_response( $this->service()->cancel( (string) $request['id'], get_current_user_id() ) );
	}

	/**
	 * `POST bulk-jobs/{id}/resume`: re-arm a failed or cancelled apply (the
	 * owner, or any manager when `wcabe_g2_bulk_job_resume_any_time` allows
	 * it, #440), within 7 days of it stopping (#303).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function resume_job( \WP_REST_Request $request ) {
		$locked = Settings_Controller::screen_only_error();
		if ( null !== $locked ) {
			return $locked;
		}
		return rest_ensure_response( $this->service()->resume( (string) $request['id'], get_current_user_id() ) );
	}

	/**
	 * `POST bulk-jobs/{id}/acknowledge`: dismiss a finished job's completion
	 * notice (the owner, or a manager who may resume the stopped job, #440).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function acknowledge_job( \WP_REST_Request $request ) {
		return rest_ensure_response( $this->service()->acknowledge( (string) $request['id'], get_current_user_id() ) );
	}

	/**
	 * `GET bulk-jobs/{id}/items`: one page of items in job order.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_job_items( \WP_REST_Request $request ) {
		$states   = (array) $request->get_param( 'state' );
		$page     = max( 1, (int) $request->get_param( 'page' ) );
		$per_page = min( self::MAX_ITEMS_PER_PAGE, max( 1, (int) ( $request->get_param( 'per_page' ) ?? self::MAX_ITEMS_PER_PAGE ) ) );

		return rest_ensure_response( $this->service()->get_items( (string) $request['id'], array_map( 'strval', $states ), $page, $per_page ) );
	}

	/**
	 * Test seam: kick WP-Cron after an apply.
	 */
	protected function kick_cron(): void {
		Bulk_Job_Service::maybe_spawn_cron();
	}

	/**
	 * Test seam: the service the routes call.
	 *
	 * @return Bulk_Job_Service
	 */
	protected function service(): Bulk_Job_Service {
		return new Bulk_Job_Service();
	}
}
