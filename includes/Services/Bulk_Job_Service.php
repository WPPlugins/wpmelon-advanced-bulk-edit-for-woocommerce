<?php
/**
 * Bulk jobs: create a preview, advance its scan, read its status and items.
 *
 * @package WCABE_G2\Services
 */

namespace WCABE_G2\Services;

use WCABE_G2\Helpers\Bulk_Value;
use WCABE_G2\Helpers\Product_Helper;
use WCABE_G2\Helpers\Term_Helper;
use WCABE_G2\REST\Products_Controller;

defined( 'ABSPATH' ) || exit;

/**
 * A bulk job (Change Simulator design §8–§10): its preview (#296) and its
 * apply (#297).
 *
 * - create() freezes the job's rows: the parents the grid would list across
 *   all its pages (get_matching_product_ids()), or the ids given, in order.
 *   It validates the operations and returns cheap counts.
 * - simulate() advances the scan by one time budget, under the job's lease:
 *   the grid's rows for the next parents (stream_parent_rows(), which expands
 *   the variations now), the engine per row in job order, the validate_item()
 *   dry run, the row's state, fingerprint and result hash. When the scan is
 *   done, the intra-job SKU / GTIN uniqueness pass, then `ready`.
 * - get_status() and get_items() read.
 * - apply() creates the new terms once and queues the job; run() advances it
 *   by one time-budgeted step under the job's lease: the per-item claim, the
 *   recompute and drift check, batch_update(), the item's outcome; then, once
 *   every item was reached, the settlement of interrupted ones. The open tab
 *   (or an agent) calls run() back to back; tick() is the WP-Cron fallback.
 *   cancel() and resume() complete the state machine. Only apply and run
 *   write product data, and only through batch_update().
 *
 * Items are stored in job order: `seq` 0..n-1 is a parent, then the
 * variations the grid lists under it. `seq` is also the row's position passed
 * to the engine (`{seq_num}`), and "first in job order" for the uniqueness
 * pass.
 *
 * current() and acknowledge() serve the Bulk Edit panel (#298): the site's
 * active apply and the owner's completion notice on page load.
 */
class Bulk_Job_Service {

	// Job statuses (design §5).
	public const STATUS_SIMULATING = 'simulating';
	public const STATUS_READY      = 'ready';
	public const STATUS_EXPIRED    = 'expired';
	public const STATUS_QUEUED     = 'queued';
	public const STATUS_RUNNING    = 'running';
	public const STATUS_CANCELLING = 'cancelling';
	public const STATUS_DONE       = 'done';
	public const STATUS_CANCELLED  = 'cancelled';
	public const STATUS_FAILED     = 'failed';

	/** Statuses of a job that has not been applied: they expire. */
	public const PREVIEW_STATUSES = [ self::STATUS_SIMULATING, self::STATUS_READY, self::STATUS_EXPIRED ];

	/** Statuses of an apply in progress: one per site, never cleaned up, never expired. */
	public const ACTIVE_STATUSES = [ self::STATUS_QUEUED, self::STATUS_RUNNING, self::STATUS_CANCELLING ];

	/** Final statuses: kept FINISHED_RETENTION_DAYS for the report. */
	public const FINISHED_STATUSES = [ self::STATUS_DONE, self::STATUS_CANCELLED, self::STATUS_FAILED ];

	/** Final statuses an apply can be resumed from, within FINISHED_RETENTION_DAYS (#303). */
	public const RESUMABLE_STATUSES = [ self::STATUS_FAILED, self::STATUS_CANCELLED ];

	// Item states (design §8). The simulation writes the first four, apply the rest.
	public const STATE_CHANGE    = 'change';
	public const STATE_UNCHANGED = 'unchanged';
	public const STATE_SKIPPED   = 'skipped';
	public const STATE_INVALID   = 'invalid';
	public const STATE_APPLYING  = 'applying';
	public const STATE_APPLIED   = 'applied';
	public const STATE_DRIFTED   = 'drifted';
	public const STATE_FAILED    = 'failed';

	/**
	 * Totals keys (#453): rows the preview expects WooCommerce to empty the sale
	 * price of (a lower regular price), and the rows whose sale price the apply
	 * did empty.
	 */
	public const TOTAL_SALE_DROP    = 'sale_price_removed';
	public const TOTAL_SALE_DROPPED = 'sale_price_removed_applied';

	/** Every item state. */
	public const ITEM_STATES = [ self::STATE_CHANGE, self::STATE_UNCHANGED, self::STATE_SKIPPED, self::STATE_INVALID, self::STATE_APPLYING, self::STATE_APPLIED, self::STATE_DRIFTED, self::STATE_FAILED ];

	/** The WP-Cron event that carries an apply on without the tab (design §10). */
	public const TICK_HOOK = 'wcabe_g2_bulk_job_tick';

	/** Seconds one apply step runs for; `wcabe_g2_bulk_job_run_budget` (design §14). */
	public const DEFAULT_RUN_BUDGET = 10.0;

	/** Seconds of steps one WP-Cron tick runs, under WP_CRON_LOCK_TIMEOUT (design §14). */
	public const TICK_BUDGET_SECONDS = 20.0;

	/** Seconds after which an `applying` item is taken for interrupted (design §14). */
	public const SETTLE_AFTER_SECONDS = 300;

	/** Idle seconds after which any manager may cancel a job; `wcabe_g2_bulk_job_idle_cancel_after`. */
	public const DEFAULT_IDLE_CANCEL_AFTER = 1800;

	/** Items read per page while an apply step looks for its next window. */
	private const ITEMS_PAGE = 500;

	/** Rows (parents plus variations) one job may cover; `wcabe_g2_bulk_job_max_rows` (design §14). */
	public const DEFAULT_MAX_ROWS = 100000;

	/** Seconds one simulate request scans for; `wcabe_g2_bulk_job_simulate_budget` (design §14). */
	public const DEFAULT_SIMULATE_BUDGET = 5.0;

	/** Seconds a preview lives; `wcabe_g2_bulk_job_preview_ttl` (design §8). */
	public const DEFAULT_PREVIEW_TTL = 3600;

	/** Days a finished job is kept for its report (design §8). */
	public const FINISHED_RETENTION_DAYS = 7;

	/** Finished jobs current() reads to find the newest one that reached apply (the SQL already narrows to those). */
	private const NOTICE_CANDIDATES = 10;

	/** Parents per scan chunk (design §14): the fastest setting with variations. */
	private const PARENTS_PER_CHUNK_WITH_VARIATIONS = 50;
	private const PARENTS_PER_CHUNK                 = 100;

	/**
	 * Taxonomy of each term-list bulk field whose new terms the job creates
	 * once; `attr_<taxonomy>` fields carry theirs. Extended through
	 * `wcabe_g2_bulk_job_term_taxonomies` (term_field_taxonomies()).
	 */
	private const TERM_FIELD_TAXONOMIES = [
		'categories' => 'product_cat',
		'tags'       => 'product_tag',
	];

	/** @var Product_Service */
	private $products;

	/** @var Bulk_Job_Repository */
	private $repository;

	/** @var int|null Parents per scan chunk; null = the defaults above. */
	private $parents_per_chunk;

	/**
	 * Product objects hydrated for the chunk being scanned, by id, so the
	 * validate_item() dry run does not hydrate them again. Emptied after every
	 * chunk: nothing may outlive the chunk's cache release.
	 *
	 * @var array<int, \WC_Product>
	 */
	private $captured = [];

	/**
	 * Whether the row simulate_row() just classified will lose its sale price (#453).
	 *
	 * @var bool
	 */
	private $sale_drop = false;

	/**
	 * Every claim token the current apply step issued, so a step that throws
	 * can hand its claims straight to settlement.
	 *
	 * @var string[]
	 */
	private $step_tokens = [];

	/**
	 * @param Product_Service|null     $products          Product service.
	 * @param Bulk_Job_Repository|null $repository        Repository.
	 * @param int|null                 $parents_per_chunk Parents per scan chunk (tests); null for the defaults.
	 */
	public function __construct( ?Product_Service $products = null, ?Bulk_Job_Repository $repository = null, ?int $parents_per_chunk = null ) {
		$this->products          = $products ?? new Product_Service();
		$this->repository        = $repository ?? new Bulk_Job_Repository();
		$this->parents_per_chunk = null === $parents_per_chunk ? null : max( 1, $parents_per_chunk );
	}

	/**
	 * Create a preview: freeze the rows, validate the operations, store the
	 * job and return its status with the cheap counts.
	 *
	 * @param array{product_ids?: int[]|null, filters?: array, include_variations?: bool, orderby?: string, sort_dir?: string, operations: array} $args
	 *        `product_ids` as an array selects the ids scope (order kept, each id
	 *        one row), and one with no valid id is refused: it never widens to the
	 *        filters. Absent or null: `filters` (Products_Controller::build_filters()).
	 * @param int $user_id The creating user.
	 * @return array|\WP_Error The status payload, or a 400 / 500 error.
	 * @throws \RuntimeException When the products query lost its filters (another plugin
	 *                           altered it), or its statement ran out of its time limit or
	 *                           failed (Query_Timeout_Exception / Query_Failed_Exception, #400):
	 *                           get_matching_product_ids(), get_variation_count(). Never read as
	 *                           "no matches".
	 */
	public function create( array $args, int $user_id ) {
		Bulk_Job_Schema::maybe_install();
		if ( ! Bulk_Job_Schema::is_current() ) {
			return new \WP_Error(
				'wcabe_g2_bulk_jobs_unavailable',
				__( 'The bulk job tables could not be created.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				[ 'status' => 500 ]
			);
		}

		try {
			$this->repository->delete_stale_jobs( self::PREVIEW_STATUSES, self::FINISHED_STATUSES, self::FINISHED_RETENTION_DAYS );
		} catch ( \RuntimeException $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
			// Housekeeping: a failed cleanup must not block a new preview.
		}

		$operations         = array_values( is_array( $args['operations'] ?? null ) ? $args['operations'] : [] );
		$ids_scope          = is_array( $args['product_ids'] ?? null );
		$product_ids        = $ids_scope ? Product_Helper::normalize_product_ids( $args['product_ids'] ) : [];
		$filters            = $ids_scope ? [] : ( is_array( $args['filters'] ?? null ) ? $args['filters'] : [] );
		$include_variations = ! $ids_scope && ! empty( $args['include_variations'] );
		$orderby            = is_string( $args['orderby'] ?? null ) && '' !== $args['orderby'] ? $args['orderby'] : 'id';
		$sort_dir           = 'asc' === ( $args['sort_dir'] ?? '' ) ? 'asc' : 'desc';
		$cap                = max( 1, (int) apply_filters( 'wcabe_g2_bulk_job_max_rows', self::DEFAULT_MAX_ROWS ) );

		$matching = [
			'products'               => 0,
			'variations'             => 0,
			'variations_approximate' => false,
		];
		if ( $ids_scope && empty( $product_ids ) ) {
			// An ids list that normalises to nothing must not fall back to the
			// filters: with none, that is the whole catalogue.
			return new \WP_Error(
				'wcabe_g2_bulk_job_invalid_product_ids',
				__( 'None of the product IDs is valid.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				[ 'status' => 400 ]
			);
		}
		if ( $ids_scope ) {
			$parent_ids           = $product_ids;
			$matching['products'] = count( $parent_ids );
			$rows                 = count( $parent_ids );
		} else {
			// N + 1 detects "more than N" without counting the rest.
			$parent_ids           = $this->products->get_matching_product_ids( $filters, $include_variations, $orderby, $sort_dir, $cap + 1 );
			$matching['products'] = count( $parent_ids );
			if ( count( $parent_ids ) > $cap ) {
				return self::too_large( $cap + 1, $cap );
			}
			if ( $include_variations && ! empty( $parent_ids ) ) {
				$count = $this->products->get_variation_count( $filters );
				// Null: the count is switched off (`wcabe_g2_compute_variation_total`).
				$matching['variations']             = null === $count ? null : (int) $count['variation_count'];
				$matching['variations_approximate'] = null !== $count && ! empty( $count['is_approximate'] );
			}
			$rows = $matching['products'] + (int) $matching['variations'];
		}

		if ( $rows > $cap ) {
			return self::too_large( $rows, $cap );
		}
		if ( 0 === $rows ) {
			return new \WP_Error(
				'wcabe_g2_bulk_job_no_matches',
				__( 'No products match.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				[ 'status' => 400 ]
			);
		}

		$validator = new Bulk_Operation_Validator( new Bulk_Field_Registry() );
		$errors    = $validator->validate( $operations, [ 'count' => $rows ] );
		if ( ! empty( $errors ) ) {
			return new \WP_Error(
				'wcabe_g2_bulk_job_invalid_operations',
				__( 'Some operations are not valid.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				[
					'status' => 400,
					// An object keyed by operation index, also when the indexes run 0..n
					// (a PHP list would encode as a JSON array).
					'errors' => (object) $errors,
				]
			);
		}

		/**
		 * Filters what a bulk job keeps of the request that created it, for its
		 * later steps: the steps run in other requests (the tab's, WP-Cron's),
		 * and the stored context wins over theirs. Pro's WPML handler stores the
		 * job's language here and switches to it on `wcabe_g2_bulk_job_context`.
		 *
		 * @param array $context Empty by default.
		 * @param array $args    create()'s arguments.
		 */
		$context = apply_filters( 'wcabe_g2_bulk_job_stored_context', [], $args );

		$request = [
			'scope'              => $ids_scope ? 'ids' : 'filters',
			'filters'            => $filters,
			'include_variations' => $include_variations,
			'orderby'            => $orderby,
			'sort_dir'           => $sort_dir,
			'operations'         => $operations,
			'price_decimals'     => wc_get_price_decimals(),
			'matching'           => $matching,
			'new_terms'          => self::new_terms( $operations ),
			'context'            => is_array( $context ) ? $context : [],
		];
		$uuid    = wp_generate_uuid4();
		$ttl     = max( 1, (int) apply_filters( 'wcabe_g2_bulk_job_preview_ttl', self::DEFAULT_PREVIEW_TTL ) );

		try {
			$this->repository->insert_job(
				[
					'uuid'         => $uuid,
					'user_id'      => $user_id,
					'status'       => self::STATUS_SIMULATING,
					'request_json' => self::encode( $request ),
					'parent_ids'   => self::encode( array_values( $parent_ids ) ),
					'totals_json'  => self::encode( self::empty_totals() ),
				],
				$ttl
			);
			$job = $this->repository->find_by_uuid( $uuid );
		} catch ( \RuntimeException $e ) {
			return self::storage_error( $e );
		}

		return null === $job ? self::storage_error( new \RuntimeException( 'The new bulk job could not be read back.' ) ) : $this->status_payload( $job );
	}

	/**
	 * Advance the scan by one time budget (design §9). Owner only.
	 *
	 * Takes the job's lease first: a second caller (another tab, a double
	 * click) gets the status with `busy: true` and writes nothing. Every job-row
	 * write after that carries the lease token, so a step that outlived its
	 * lease and lost it to a successor cannot record progress or fail the job.
	 * Item inserts are not guarded; a collision on `(job_id, seq)` is settled
	 * by who holds the lease (scan()).
	 *
	 * @param string $uuid    Job uuid.
	 * @param int    $user_id The caller.
	 * @return array|\WP_Error The status payload; 403, 404, 409 or 500.
	 */
	public function simulate( string $uuid, int $user_id ) {
		$job = $this->repository->find_by_uuid( $uuid, true );
		if ( null === $job ) {
			return self::not_found();
		}
		if ( (int) $job['user_id'] !== $user_id ) {
			return self::forbidden();
		}

		$job = $this->apply_expiry( $job );
		if ( self::STATUS_EXPIRED === $job['status'] ) {
			return self::expired();
		}
		if ( self::STATUS_READY === $job['status'] ) {
			return $this->status_payload( $job );
		}
		if ( self::STATUS_SIMULATING !== $job['status'] ) {
			return new \WP_Error(
				'wcabe_g2_bulk_job_state',
				__( 'This bulk job is not being previewed.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				[
					'status'     => 409,
					'job_status' => $job['status'],
				]
			);
		}

		$token = bin2hex( random_bytes( 16 ) );
		if ( ! $this->repository->take_lease( (int) $job['id'], $token, self::STATUS_SIMULATING ) ) {
			// Busy only while another step is still scanning; the job may have
			// become ready (or failed) since it was read.
			$current = $this->repository->find_by_uuid( $uuid ) ?? $job;
			return $this->status_payload( $current, self::STATUS_SIMULATING === $current['status'] );
		}

		// Re-read under the lease: a predecessor past its lease, but not yet
		// replaced, could still record a chunk between the first read and the take.
		$job = $this->repository->find_by_uuid( $uuid, true ) ?? $job;

		try {
			// The scan formats rows in the job's language, or apply reads drift.
			$this->enter_job_context( $job );
			$held = $this->scan( $job, $token );
		} catch ( \Throwable $e ) {
			$failed = false;
			try {
				$failed = $this->repository->mark_failed( (int) $job['id'], $token, self::STATUS_FAILED, $e->getMessage() );
			} catch ( \Throwable $ignored ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
				// The job stays as it was; its lease expires on its own.
			}
			if ( ! $failed ) {
				// The lease went to a successor (or the write failed): the job is
				// not this step's to fail, so report it as it stands.
				$current = $this->repository->find_by_uuid( $uuid );
				if ( null !== $current && self::STATUS_SIMULATING === $current['status'] ) {
					return $this->status_payload( $current, true );
				}
			}
			return new \WP_Error(
				'wcabe_g2_bulk_job_failed',
				__( 'The preview failed.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				[
					'status' => 500,
					'detail' => $e->getMessage(),
				]
			);
		}

		$current = $this->repository->find_by_uuid( $uuid );
		return null === $current ? self::not_found() : $this->status_payload( $current, ! $held );
	}

	/**
	 * A job's status. Any `manage_woocommerce` user may read it (design §8), so
	 * a refused action can say whose job is running.
	 *
	 * @param string $uuid Job uuid.
	 * @return array|\WP_Error The status payload, or 404.
	 */
	public function get_status( string $uuid ) {
		$job = $this->repository->find_by_uuid( $uuid );
		return null === $job ? self::not_found() : $this->status_payload( $this->apply_expiry( $job ) );
	}

	/**
	 * What the Bulk Edit page shows on load (#298): the site's active apply, by
	 * any owner (its banner; the owner's tab drives it), and this user's
	 * completion notice: the newest finished job that reached apply, unless its
	 * notice was dismissed. Older undismissed jobs never resurface once a newer
	 * one ended. A failed preview never reached apply and has no notice: its
	 * dialog reported it.
	 *
	 * Runs on every page load, so it never fails the page: without the tables,
	 * or on a database error, both are null.
	 *
	 * @param int $user_id The current user.
	 * @return array{active: array<string, mixed>|null, notice: array<string, mixed>|null} Status payloads.
	 */
	public function current( int $user_id ): array {
		$current = [
			'active' => null,
			'notice' => null,
		];
		if ( ! Bulk_Job_Schema::is_current() ) {
			return $current;
		}

		try {
			$active = $this->active_job( 0 );
			if ( null !== $active ) {
				$current['active'] = $this->status_payload( $active );
			}
			if ( $user_id > 0 ) {
				foreach ( $this->repository->find_latest_applied( $user_id, self::FINISHED_STATUSES, self::NOTICE_CANDIDATES ) as $job ) {
					if ( empty( self::decode( (string) $job['request_json'] )['apply'] ) ) {
						continue;
					}
					if ( null === $job['acknowledged_at'] ) {
						$current['notice'] = $this->status_payload( $job );
					}
					break;
				}
				// No notice of their own: a stopped job someone else owns that this
				// user may resume (#440, e.g. an AI agent's job) is theirs to see.
				// Only an extension can allow that, so without one there is no read.
				if ( null === $current['notice'] && has_filter( 'wcabe_g2_bulk_job_resume_any_time' ) ) {
					foreach ( $this->repository->find_latest_stopped_applied( self::RESUMABLE_STATUSES, self::FINISHED_RETENTION_DAYS, self::NOTICE_CANDIDATES ) as $job ) {
						if ( (int) $job['user_id'] !== $user_id && self::may_resume( $job, $user_id ) ) {
							$current['notice'] = $this->status_payload( $job );
							break;
						}
					}
				}
			}
		} catch ( \RuntimeException $e ) {
			return [
				'active' => null,
				'notice' => null,
			];
		}
		return $current;
	}

	/**
	 * The uuids of the site's active applies (queued, running, cancelling):
	 * Pro's Operation History keeps their operations from being pruned between
	 * steps (design §11, #300). Their operations are keyed by the job uuid
	 * (apply_families() passes it as `batch_id`).
	 *
	 * @return string[]|null The uuids; [] when the tables were never installed;
	 *                       null when they cannot be read (protection unverifiable).
	 */
	public static function active_uuids(): ?array {
		if ( false === get_option( Bulk_Job_Schema::OPTION_KEY, false ) ) {
			return [];
		}
		try {
			return ( new Bulk_Job_Repository() )->find_uuids_by_status( self::ACTIVE_STATUSES );
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/**
	 * The uuids of the site's stopped applies that can still be resumed:
	 * failed or cancelled after reaching apply, within FINISHED_RETENTION_DAYS
	 * of stopping (#303). Pro's Operation History keeps their operations too,
	 * so a resumed job keeps recording into the operation its earlier steps
	 * wrote. The window is the one resume() enforces and the complement of the
	 * cleanup's (Bulk_Job_Repository::WITHIN_RETENTION): keep the three in step.
	 * A job whose resume was closed (an AI agent undid it, #440) is left out,
	 * decided by decoding its request: a row that cannot be decoded stays in.
	 *
	 * @return string[]|null The uuids; [] when the tables were never installed;
	 *                       null when they cannot be read (protection unverifiable).
	 */
	public static function resumable_uuids(): ?array {
		if ( false === get_option( Bulk_Job_Schema::OPTION_KEY, false ) ) {
			return [];
		}
		try {
			$uuids = [];
			foreach ( ( new Bulk_Job_Repository() )->find_resumable_jobs( self::RESUMABLE_STATUSES, self::FINISHED_RETENTION_DAYS ) as $row ) {
				if ( ! self::is_resume_closed( self::decode( $row['request_json'] ) ) ) {
					$uuids[] = $row['uuid'];
				}
			}
			return $uuids;
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/**
	 * Whether a job's resume was closed (#440): `request.apply.closed` set.
	 *
	 * @param array<string, mixed> $request The job's stored request, decoded.
	 * @return bool
	 */
	private static function is_resume_closed( array $request ): bool {
		return is_array( $request['apply'] ?? null ) && ! empty( $request['apply']['closed'] );
	}

	/**
	 * Dismiss a finished job's completion notice (#298). The owner, or a
	 * manager who may resume the stopped job (may_resume(), #440); a job still
	 * in progress is refused. Dismissing twice is not an error.
	 *
	 * @param string $uuid    Job uuid.
	 * @param int    $user_id The caller.
	 * @return array|\WP_Error The status payload; 403, 404, 409 or 500.
	 */
	public function acknowledge( string $uuid, int $user_id ) {
		// REST requests never run admin_init, where the column is added.
		Bulk_Job_Schema::maybe_install();
		if ( ! Bulk_Job_Schema::is_current() ) {
			return new \WP_Error(
				'wcabe_g2_bulk_jobs_unavailable',
				__( 'The bulk job tables could not be created.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				[ 'status' => 500 ]
			);
		}

		$job = $this->repository->find_by_uuid( $uuid );
		if ( null === $job ) {
			return self::not_found();
		}
		// Whoever may resume a stopped job may dismiss its notice (#440).
		if ( (int) $job['user_id'] !== $user_id && ! self::may_resume( $job, $user_id ) ) {
			return self::forbidden();
		}
		if ( ! in_array( $job['status'], self::FINISHED_STATUSES, true ) ) {
			return $this->state_error( $job );
		}

		try {
			$this->repository->acknowledge( (int) $job['id'], (int) $job['user_id'], self::FINISHED_STATUSES );
		} catch ( \RuntimeException $e ) {
			return self::storage_error( $e );
		}
		$current = $this->repository->find_by_uuid( $uuid );
		return null === $current ? self::not_found() : $this->status_payload( $current );
	}

	/**
	 * One page of a job's items in job order, with names and messages. No
	 * values: Pro's before / after detail comes through the preview-detail
	 * filter (#300).
	 *
	 * @param string   $uuid     Job uuid.
	 * @param string[] $states   Item states; empty = all.
	 * @param int      $page     1-based page.
	 * @param int      $per_page Page size.
	 * @return array|\WP_Error `{ items, total, page, per_page }`, or 404.
	 */
	public function get_items( string $uuid, array $states, int $page, int $per_page ) {
		$job = $this->repository->find_by_uuid( $uuid );
		if ( null === $job ) {
			return self::not_found();
		}

		$states   = array_values( array_intersect( self::ITEM_STATES, $states ) );
		$page     = max( 1, $page );
		$per_page = max( 1, $per_page );
		$rows     = $this->repository->get_items( (int) $job['id'], $states, $per_page, ( $page - 1 ) * $per_page );

		$ids = array_map( static fn( array $row ): int => (int) $row['product_id'], $rows );
		Product_Helper::prime_product_caches( $ids );

		$items = [];
		foreach ( $rows as $row ) {
			$product  = wc_get_product( (int) $row['product_id'] );
			$messages = null === $row['messages'] ? [] : json_decode( (string) $row['messages'], true );
			$items[]  = [
				'seq'        => (int) $row['seq'],
				'product_id' => (int) $row['product_id'],
				'parent_id'  => (int) $row['parent_id'],
				'state'      => (string) $row['state'],
				'name'       => self::display_name( $product ),
				'messages'   => is_array( $messages ) ? $messages : [],
			];
		}

		return [
			'items'    => $items,
			'total'    => $this->repository->count_items( (int) $job['id'], $states ),
			'page'     => $page,
			'per_page' => $per_page,
		];
	}

	/**
	 * Start applying a ready preview (design §10). Owner only.
	 *
	 * Takes the job's lease on `ready` (no expiry, no simulate meanwhile), then,
	 * under the site's apply lock: refuses while another apply is active, creates
	 * the operations' new terms once and writes their real ids into the stored
	 * operations, and queues the job. Schedules the WP-Cron tick; the caller (the
	 * REST route) kicks WP-Cron with maybe_spawn_cron().
	 *
	 * @param string $uuid    Job uuid.
	 * @param int    $user_id The caller.
	 * @return array|\WP_Error The status payload; 403, 404, 409 or 500.
	 */
	public function apply( string $uuid, int $user_id ) {
		// A REST request never runs admin_init: bring the tables up to the
		// version apply writes (the `payload` column) before the first step.
		Bulk_Job_Schema::maybe_install();
		$job = $this->repository->find_by_uuid( $uuid );
		if ( null === $job ) {
			return self::not_found();
		}
		if ( (int) $job['user_id'] !== $user_id ) {
			return self::forbidden();
		}
		$job = $this->apply_expiry( $job );
		if ( self::STATUS_EXPIRED === $job['status'] ) {
			return self::expired();
		}
		if ( self::STATUS_READY !== $job['status'] ) {
			return $this->state_error( $job );
		}
		$totals = self::decode( (string) $job['totals_json'] );
		if ( (int) ( $totals[ self::STATE_CHANGE ] ?? 0 ) <= 0 ) {
			return new \WP_Error(
				'wcabe_g2_bulk_job_nothing_to_apply',
				__( 'Nothing in this preview changes a product.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				[ 'status' => 409 ]
			);
		}

		/**
		 * Filters whether a ready preview may start applying (#439). Return a
		 * WP_Error to refuse; the apply route sends it as is. Runs on every
		 * channel that starts an apply, before anything is written: Pro refuses
		 * an agent's preview here once its token expired or while Operation
		 * History recording is off. The job context fires later, inside the
		 * apply, so it cannot tell a start from a simulate step.
		 *
		 * @param \WP_Error|null       $refusal     Null to allow.
		 * @param array<string, mixed> $job_context The job's request, with `context` and `uuid`.
		 * @param int                  $user_id     The caller.
		 */
		$refusal = apply_filters( 'wcabe_g2_bulk_job_before_apply', null, self::job_context( $job ), $user_id );
		if ( is_wp_error( $refusal ) ) {
			return $refusal;
		}

		$token = self::new_token();
		if ( ! $this->repository->take_lease( (int) $job['id'], $token, self::STATUS_READY ) ) {
			return $this->state_error( $this->repository->find_by_uuid( $uuid ) ?? $job, true );
		}
		$job = $this->repository->find_by_uuid( $uuid ) ?? $job;

		$locked = $this->repository->acquire_apply_lock();
		if ( false === $locked ) {
			$this->repository->release_lease( (int) $job['id'], $token );
			return self::lock_busy();
		}
		try {
			$active = $this->active_job( (int) $job['id'] );
			if ( null !== $active ) {
				$this->repository->release_lease( (int) $job['id'], $token );
				return $this->running_error( $active );
			}

			$request = self::decode( (string) $job['request_json'] );
			try {
				// Terms are created in the job's language.
				$this->enter_job_context( $job );
				[ $operations, $created ] = $this->create_new_terms( is_array( $request['operations'] ?? null ) ? $request['operations'] : [] );
			} catch ( \Throwable $e ) {
				$this->repository->mark_failed( (int) $job['id'], $token, self::STATUS_FAILED, $e->getMessage() );
				return new \WP_Error(
					'wcabe_g2_bulk_job_terms_failed',
					__( 'The bulk edit could not start.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
					[
						'status' => 500,
						'detail' => $e->getMessage(),
					]
				);
			}

			$request['operations'] = $operations;
			$request['apply']      = [
				'started_at'    => gmdate( 'Y-m-d\TH:i:s\Z' ),
				'by'            => $user_id,
				'created_terms' => $created,
			];
			if ( ! $this->repository->start_apply( (int) $job['id'], $token, self::STATUS_QUEUED, self::encode( $request ) ) ) {
				return $this->state_error( $this->repository->find_by_uuid( $uuid ) ?? $job, true );
			}
		} finally {
			if ( true === $locked ) {
				$this->repository->release_apply_lock();
			}
		}

		self::schedule_tick( $uuid, time() );
		$current = $this->repository->find_by_uuid( $uuid );
		return null === $current ? self::not_found() : $this->status_payload( $current );
	}

	/**
	 * One apply step (design §10). Owner only.
	 *
	 * Takes the job's lease (a second driver gets `busy: true` and does
	 * nothing), runs in the owner's capability and the job's context, applies
	 * windows of whole families until the step budget is used, settles the
	 * interrupted items once every item was reached, and releases the lease in
	 * the statement that records the cursor and the totals. `waiting: true`:
	 * nothing left but items another step may still be saving.
	 *
	 * @param string $uuid    Job uuid.
	 * @param int    $user_id The caller (the owner; the tick passes the owner).
	 * @return array|\WP_Error The status payload; 403, 404, 409 or 500.
	 */
	public function run( string $uuid, int $user_id ) {
		$job = $this->repository->find_by_uuid( $uuid );
		if ( null === $job ) {
			return self::not_found();
		}
		if ( (int) $job['user_id'] !== $user_id ) {
			return self::forbidden();
		}
		if ( in_array( $job['status'], self::FINISHED_STATUSES, true ) ) {
			return $this->status_payload( $job );
		}
		if ( ! in_array( $job['status'], self::ACTIVE_STATUSES, true ) ) {
			return $this->state_error( $job );
		}

		$token = self::new_token();
		if ( ! $this->repository->take_lease( (int) $job['id'], $token, self::ACTIVE_STATUSES, self::STATUS_QUEUED, self::STATUS_RUNNING ) ) {
			$current = $this->repository->find_by_uuid( $uuid ) ?? $job;
			return $this->status_payload( $current, in_array( $current['status'], self::ACTIVE_STATUSES, true ) );
		}
		$job = $this->repository->find_by_uuid( $uuid ) ?? $job;

		$this->step_tokens = [];
		try {
			$outcome = $this->apply_step( $job, $token );
		} catch ( \Throwable $e ) {
			return $this->fail_step( $job, $token, $e );
		} finally {
			// After fail_step() when the step threw: its claims are aged and the job failed.
			$this->after_step( $job );
		}

		$current = $this->repository->find_by_uuid( $uuid );
		if ( null === $current ) {
			return self::not_found();
		}
		if ( ! in_array( $current['status'], self::ACTIVE_STATUSES, true ) ) {
			self::clear_tick( $uuid );
		}
		$payload = $this->status_payload( $current, 'busy' === $outcome );
		if ( 'waiting' === $outcome ) {
			$payload['waiting'] = true;
		}
		return $payload;
	}

	/**
	 * Cancel an apply (design §10). The owner at any time; any other
	 * `manage_woocommerce` user once no step has touched the job for
	 * `wcabe_g2_bulk_job_idle_cancel_after` seconds. A job a step is running
	 * becomes `cancelling` and that step ends it; any other becomes `cancelled`.
	 *
	 * @param string $uuid    Job uuid.
	 * @param int    $user_id The caller.
	 * @return array|\WP_Error The status payload; 403, 404 or 409.
	 */
	public function cancel( string $uuid, int $user_id ) {
		$job = $this->repository->find_by_uuid( $uuid );
		if ( null === $job ) {
			return self::not_found();
		}
		if ( ! in_array( $job['status'], self::ACTIVE_STATUSES, true ) ) {
			return $this->state_error( $job );
		}

		$is_owner = (int) $job['user_id'] === $user_id;
		$idle     = $is_owner || self::cancel_any_time( $job, $user_id ) ? null : self::idle_cancel_after();
		$changed  = $this->repository->cancel( (int) $job['id'], self::ACTIVE_STATUSES, self::STATUS_CANCELLING, self::STATUS_CANCELLED, $idle );
		$current  = $this->repository->find_by_uuid( $uuid ) ?? $job;

		if ( ! $changed ) {
			if ( ! in_array( $current['status'], self::ACTIVE_STATUSES, true ) ) {
				return $this->state_error( $current );
			}
			// Nothing changed on an active job: it was already `cancelling`, or a
			// non-owner's cancel came before the idle time.
			if ( self::STATUS_CANCELLING !== $current['status'] ) {
				return new \WP_Error(
					'wcabe_g2_bulk_job_forbidden',
					__( 'This bulk edit is still running. Only the user who started it can cancel it now.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
					[
						'status' => 403,
						'job'    => $this->status_payload( $current ),
					]
				);
			}
		}

		if ( self::STATUS_CANCELLED === $current['status'] ) {
			self::clear_tick( $uuid );
		}
		return $this->status_payload( $current );
	}

	/**
	 * Whether any manager may cancel this job at once, without the idle wait.
	 *
	 * @param array<string, mixed> $job     The job.
	 * @param int                  $user_id The caller.
	 * @return bool
	 */
	private static function cancel_any_time( array $job, int $user_id ): bool {
		/**
		 * Filters whether any manager may cancel this job at once, without the
		 * idle wait a non-owner otherwise has (#439). Pro allows it for a job an
		 * AI agent previewed: with a dedicated agent user, the store owner would
		 * otherwise wait until the job sat idle. The status payload's
		 * `cancel_any_time` reads the same answer, so the banner offers Cancel.
		 *
		 * @param bool                 $any_time    False by default.
		 * @param array<string, mixed> $job_context The job's request, with `context` and `uuid`.
		 * @param int                  $user_id     The caller.
		 */
		return true === apply_filters( 'wcabe_g2_bulk_job_cancel_any_time', false, self::job_context( $job ), $user_id );
	}

	/**
	 * Whether any manager, not only the owner, may resume this job.
	 *
	 * @param array<string, mixed> $job     The job.
	 * @param int                  $user_id The caller.
	 * @return bool
	 */
	private static function resume_any_time( array $job, int $user_id ): bool {
		/**
		 * Filters whether any manager may resume this stopped job, not only the
		 * user who started it (#440). Pro allows it for a job an AI agent
		 * previewed: with a dedicated agent user, the store owner could otherwise
		 * never resume it. The status payload's `resume_any_time` reads the same
		 * answer, so the screen offers Resume; such a manager may also dismiss
		 * the job's notice. `wcabe_g2_bulk_job_before_resume` still applies.
		 *
		 * @param bool                 $any_time    False by default.
		 * @param array<string, mixed> $job_context The job's request, with `context` and `uuid`.
		 * @param int                  $user_id     The caller.
		 */
		return true === apply_filters( 'wcabe_g2_bulk_job_resume_any_time', false, self::job_context( $job ), $user_id );
	}

	/**
	 * Whether this user may resume this job now, as far as its state and
	 * owner tell (resume() also asks `wcabe_g2_bulk_job_before_resume` and the
	 * resume window): stopped after reaching apply, its resume not closed, and
	 * the owner or allowed by `wcabe_g2_bulk_job_resume_any_time`.
	 *
	 * @param array<string, mixed> $job     The job.
	 * @param int                  $user_id The caller.
	 * @return bool
	 */
	private static function may_resume( array $job, int $user_id ): bool {
		if ( ! in_array( $job['status'], self::RESUMABLE_STATUSES, true ) ) {
			return false;
		}
		$request = self::decode( (string) $job['request_json'] );
		if ( empty( $request['apply'] ) || self::is_resume_closed( $request ) ) {
			return false;
		}
		return (int) $job['user_id'] === $user_id || self::resume_any_time( $job, $user_id );
	}

	/**
	 * Close a stopped job's resume for good (#440, design §6.8 step 2): an AI
	 * agent's undo of the job's History operation calls it before restoring,
	 * so a later resume cannot write new rows into the undone operation.
	 * Writes `request.apply.closed` under the apply lock (resume() checks it
	 * under the same lock); resume() then refuses the job and
	 * resumable_uuids() leaves it out. Nothing to close for a job that is done,
	 * never reached apply, or no longer exists.
	 *
	 * @param string $uuid    Job uuid.
	 * @param int    $user_id The user closing it.
	 * @return bool|\WP_Error True when the job can no longer be resumed; a 409
	 *                        while it is applying (or another apply is starting),
	 *                        a 500 when the write fails.
	 */
	public function close_resume( string $uuid, int $user_id ) {
		$locked = $this->repository->acquire_apply_lock();
		if ( false === $locked ) {
			return self::lock_busy();
		}
		try {
			$job = $this->repository->find_by_uuid( $uuid );
			if ( null === $job ) {
				return true;
			}
			if ( in_array( $job['status'], self::ACTIVE_STATUSES, true ) ) {
				return $this->state_error( $job );
			}
			$request = self::decode( (string) $job['request_json'] );
			if ( ! in_array( $job['status'], self::RESUMABLE_STATUSES, true ) || empty( $request['apply'] ) || self::is_resume_closed( $request ) ) {
				return true;
			}

			$request['apply']['closed'] = [
				'at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
				'by' => $user_id,
			];
			if ( $this->repository->close_resume( (int) $job['id'], (string) $job['status'], (string) $job['request_json'], self::encode( $request ) ) ) {
				return true;
			}
			// Nothing else moves a stopped job under the apply lock, but the lock is
			// best effort where GET_LOCK() is missing: say what happened instead.
			$current = $this->repository->find_by_uuid( $uuid );
			if ( null === $current || self::is_resume_closed( self::decode( (string) $current['request_json'] ) ) ) {
				return true;
			}
			return $this->state_error( $current );
		} catch ( \RuntimeException $e ) {
			return self::storage_error( $e );
		} finally {
			if ( true === $locked ) {
				$this->repository->release_apply_lock();
			}
		}
	}

	/**
	 * Seconds without a step after which any manager may cancel a job
	 * (`wcabe_g2_bulk_job_idle_cancel_after`, design §10).
	 */
	public static function idle_cancel_after(): int {
		return max( 0, (int) apply_filters( 'wcabe_g2_bulk_job_idle_cancel_after', self::DEFAULT_IDLE_CANCEL_AFTER ) );
	}

	/**
	 * Re-arm a failed or cancelled apply (design §10). The owner, or any
	 * manager when `wcabe_g2_bulk_job_resume_any_time` allows it (#440: Pro, an
	 * AI agent's job); `wcabe_g2_bulk_job_before_resume` may still refuse. A job
	 * that never reached apply (its scan or its term creation failed) is
	 * refused: preview it again. So is one that stopped more than
	 * FINISHED_RETENTION_DAYS ago (#303): Pro's Operation History protects a
	 * stopped job's operation only that long (resumable_uuids()), and cleanup
	 * may delete the job after it. So is one whose resume was closed
	 * (close_resume(), #440), checked again under the apply lock, which
	 * close_resume() takes too. The cursor stays; the items left `change` are
	 * checked as they come, and those left `applying` are settled. Drifted
	 * items are not retried. The WP-Cron tick carries the job on as its owner.
	 *
	 * @param string $uuid    Job uuid.
	 * @param int    $user_id The caller.
	 * @return array|\WP_Error The status payload; 403, 404 or 409.
	 */
	public function resume( string $uuid, int $user_id ) {
		$job = $this->repository->find_by_uuid( $uuid );
		if ( null === $job ) {
			return self::not_found();
		}
		if ( (int) $job['user_id'] !== $user_id && ! self::resume_any_time( $job, $user_id ) ) {
			return self::forbidden();
		}
		$request = self::decode( (string) $job['request_json'] );
		if ( ! in_array( $job['status'], self::RESUMABLE_STATUSES, true ) || empty( $request['apply'] ) ) {
			return $this->state_error( $job );
		}
		if ( self::is_resume_closed( $request ) ) {
			return $this->resume_closed( $job );
		}

		/**
		 * Filters whether a stopped apply may be resumed now (#440). Return a
		 * WP_Error to refuse; the resume route sends it as is. Runs for the owner
		 * and for any other manager, before anything is written: Pro refuses an
		 * AI agent's job while Operation History recording is off, so it is not
		 * re-armed only to fail at its first step.
		 *
		 * @param \WP_Error|null       $refusal     Null to allow.
		 * @param array<string, mixed> $job_context The job's request, with `context` and `uuid`.
		 * @param int                  $user_id     The caller.
		 */
		$refusal = apply_filters( 'wcabe_g2_bulk_job_before_resume', null, self::job_context( $job ), $user_id );
		if ( is_wp_error( $refusal ) ) {
			return $refusal;
		}

		$locked = $this->repository->acquire_apply_lock();
		if ( false === $locked ) {
			return self::lock_busy();
		}
		try {
			// An agent's undo may have closed the resume since the read above.
			$job = $this->repository->find_by_uuid( $uuid ) ?? $job;
			if ( self::is_resume_closed( self::decode( (string) $job['request_json'] ) ) ) {
				return $this->resume_closed( $job );
			}
			$active = $this->active_job( (int) $job['id'] );
			if ( null !== $active ) {
				return $this->running_error( $active );
			}
			if ( ! $this->repository->resume( (int) $job['id'], self::STATUS_QUEUED, self::RESUMABLE_STATUSES, self::FINISHED_RETENTION_DAYS, (string) $job['request_json'] ) ) {
				// Under the apply lock nothing else moves a stopped job, so one
				// still stopped (or deleted by cleanup) was refused by the window —
				// or, where the lock is unavailable, closed meanwhile.
				$current = $this->repository->find_by_uuid( $uuid );
				if ( null !== $current && self::is_resume_closed( self::decode( (string) $current['request_json'] ) ) ) {
					return $this->resume_closed( $current );
				}
				if ( null === $current || in_array( $current['status'], self::RESUMABLE_STATUSES, true ) ) {
					return $this->resume_expired( $current ?? $job );
				}
				return $this->state_error( $current );
			}
		} finally {
			if ( true === $locked ) {
				$this->repository->release_apply_lock();
			}
		}

		self::schedule_tick( $uuid, time() );
		$current = $this->repository->find_by_uuid( $uuid );
		return null === $current ? self::not_found() : $this->status_payload( $current );
	}

	/**
	 * The WP-Cron tick (design §10): carries an apply on without the tab. Runs
	 * as the job's owner (WP-Cron runs as user 0; the owner's capabilities,
	 * `unfiltered_html` included, apply as in their own saves) and restores the
	 * previous user after, steps until the tick budget is used, and reschedules
	 * itself while work remains. Never cleans up. The caller
	 * (Bulk_Job_Tick_Handler) raises the resource limits.
	 *
	 * @param string $uuid Job uuid.
	 */
	public function tick( string $uuid ): void {
		$job = $this->repository->find_by_uuid( $uuid );
		if ( null === $job || ! in_array( $job['status'], self::ACTIVE_STATUSES, true ) ) {
			return;
		}
		$owner    = (int) $job['user_id'];
		$previous = get_current_user_id();
		wp_set_current_user( $owner );

		try {
			$started = microtime( true );
			$next    = time();
			do {
				$status = $this->run( $uuid, $owner );
				if ( is_wp_error( $status ) || ! in_array( $status['status'], self::ACTIVE_STATUSES, true ) ) {
					return;
				}
				if ( ! empty( $status['busy'] ) || ! empty( $status['waiting'] ) ) {
					// Another driver is working, or interrupted items are not old enough
					// to settle: look again once a lease could have expired.
					$next = time() + Bulk_Job_Repository::LEASE_SECONDS;
					break;
				}
			} while ( microtime( true ) - $started < self::TICK_BUDGET_SECONDS );

			self::schedule_tick( $uuid, $next );
		} finally {
			// wp-cron.php runs every due event in one request: the next one must not
			// run as this job's owner.
			wp_set_current_user( $previous );
		}
	}

	/**
	 * Schedule a job's tick. WordPress refuses a second event with the same
	 * hook and arguments within ten minutes; that refusal means a tick is
	 * already on its way, so it reads as success.
	 *
	 * @param string $uuid Job uuid.
	 * @param int    $at   Unix time.
	 * @return bool Whether a tick is scheduled.
	 */
	public static function schedule_tick( string $uuid, int $at ): bool {
		$result = wp_schedule_single_event( $at, self::TICK_HOOK, [ $uuid ], true );
		if ( is_wp_error( $result ) ) {
			return 'duplicate_event' === $result->get_error_code();
		}
		return (bool) $result;
	}

	/**
	 * Unschedule a job's tick.
	 *
	 * @param string $uuid Job uuid.
	 */
	public static function clear_tick( string $uuid ): void {
		wp_clear_scheduled_hook( self::TICK_HOOK, [ $uuid ] );
	}

	/**
	 * Kick WP-Cron after an apply, so the tick starts without waiting for the
	 * next request. Never under DISABLE_WP_CRON (spawn_cron() does not check it;
	 * those sites run a real cron), and never from inside WP-Cron. Only the
	 * POST apply route calls this: under ALTERNATE_WP_CRON spawn_cron()
	 * redirects GET requests.
	 *
	 * @param bool|null $cron_disabled Whether WP-Cron is disabled; null reads DISABLE_WP_CRON (tests pass it).
	 * @return bool Whether WP-Cron was kicked.
	 */
	public static function maybe_spawn_cron( ?bool $cron_disabled = null ): bool {
		$cron_disabled = $cron_disabled ?? ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON );
		if ( $cron_disabled || wp_doing_cron() ) {
			return false;
		}
		spawn_cron();
		return true;
	}

	/**
	 * Raw MD5 (16 bytes) of a value's canonical JSON: associative arrays sorted
	 * by key at every depth, lists in order. The fingerprint and the result
	 * hash (design §8) are both this, so apply (#297) must hash the same way.
	 *
	 * @param mixed $value JSON-encodable value.
	 * @return string 16 raw bytes.
	 * @throws \RuntimeException When the value cannot be encoded.
	 */
	public static function canonical_hash( $value ): string {
		$json = wp_json_encode( self::canonicalize( $value ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION );
		if ( false === $json ) {
			throw new \RuntimeException( 'A bulk job value could not be encoded for hashing.' );
		}
		return md5( $json, true );
	}

	/**
	 * Keep the hydrated product objects of the chunk being scanned (hooked on
	 * the format filters at PHP_INT_MAX for the duration of a scan only).
	 *
	 * @internal
	 * @param array       $data    The formatted row.
	 * @param \WC_Product $product The object it was formatted from.
	 * @return array The row, unchanged.
	 */
	public function capture_formatted_product( $data, $product ) {
		if ( $product instanceof \WC_Product ) {
			$this->captured[ $product->get_id() ] = $product;
		}
		return $data;
	}

	/**
	 * The scan loop of one simulate request, under the lease.
	 *
	 * @param array<string, mixed> $job   The job, with `parent_ids`.
	 * @param string               $token The lease token.
	 * @return bool Whether this step held the lease to the end.
	 * @throws \Throwable Any failure: the caller marks the job failed.
	 */
	private function scan( array $job, string $token ): bool {
		$job_id     = (int) $job['id'];
		$request    = self::decode( (string) $job['request_json'] );
		$parent_ids = array_map( 'intval', self::decode( (string) $job['parent_ids'] ) );
		$totals     = array_merge( self::empty_totals(), self::decode( (string) $job['totals_json'] ) );
		$detail     = null === $job['preview_json'] ? [] : self::decode( (string) $job['preview_json'] );
		$cursor     = (int) $job['scan_cursor'];
		$seq        = (int) $job['item_count'];
		$total      = count( $parent_ids );

		// A step that died between inserting a chunk and recording it left rows
		// from `item_count` on; this step re-scans those parents.
		$this->repository->delete_items_from( $job_id, $seq );

		$operations         = is_array( $request['operations'] ?? null ) ? $request['operations'] : [];
		$include_variations = ! empty( $request['include_variations'] );
		$ids_scope          = 'ids' === ( $request['scope'] ?? '' );
		$filters            = is_array( $request['filters'] ?? null ) ? $request['filters'] : [];
		$orderby            = (string) ( $request['orderby'] ?? 'id' );
		$sort_dir           = (string) ( $request['sort_dir'] ?? 'desc' );
		$job_context        = array_merge( $request, [ 'uuid' => (string) $job['uuid'] ] );
		$health_check       = self::job_health_check( $request );

		$engine = new Bulk_Engine(
			new Bulk_Field_Registry(),
			(int) ( $request['price_decimals'] ?? wc_get_price_decimals() ),
			Bulk_Engine::extensions_from_filters( $job_context )
		);

		$per_chunk = $this->parents_per_chunk ?? ( $include_variations ? self::PARENTS_PER_CHUNK_WITH_VARIATIONS : self::PARENTS_PER_CHUNK );
		$budget    = (float) apply_filters( 'wcabe_g2_bulk_job_simulate_budget', self::DEFAULT_SIMULATE_BUDGET );
		$started   = microtime( true );

		$this->start_capture();
		try {
			// At least one chunk per request, so a zero budget still advances.
			while ( $cursor < $total ) {
				$chunk     = array_slice( $parent_ids, $cursor, $per_chunk );
				$chunk_seq = $seq;
				$items     = [];

				$consumer = function ( array $rows ) use ( $engine, $operations, $job_context, $health_check, &$items, &$seq, &$totals, &$detail ): void {
					try {
						// The row gate (#370): which rows have the check's problem, one read per chunk.
						$members = null === $health_check ? null : self::health_members( $health_check, $rows );
						foreach ( $rows as $row ) {
							$member = null === $members ? null : isset( $members[ (int) ( $row['id'] ?? 0 ) ] );
							$item   = $this->simulate_row( $engine, $row, $operations, $seq, $job_context, $detail, $member );
							++$totals[ $item['state'] ];
							++$totals['scanned'];
							if ( $this->sale_drop ) {
								$totals[ self::TOTAL_SALE_DROP ] = (int) ( $totals[ self::TOTAL_SALE_DROP ] ?? 0 ) + 1;
							}
							$items[] = $item;
							++$seq;
						}
					} finally {
						$this->captured = [];
					}
				};

				if ( $ids_scope ) {
					$this->products->stream_products_by_ids( $chunk, count( $chunk ), $consumer, count( $chunk ) );
				} else {
					$this->products->stream_parent_rows( $chunk, $include_variations, $filters, $consumer, count( $chunk ), $orderby, $sort_dir );
				}

				try {
					$this->repository->insert_items( $job_id, $items );
				} catch ( \RuntimeException $e ) {
					// A collision on (job_id, seq) comes from another step that scanned
					// the same parents. If a successor took the expired lease, this step
					// lost: stop, write nothing more.
					if ( ! $this->repository->holds_lease( $job_id, $token ) ) {
						return false;
					}
					// This step holds the lease, so the rows in its range are a stale
					// predecessor's, inserted after the orphan clean-up: replace them once.
					$this->repository->delete_items_from( $job_id, $chunk_seq );
					$this->repository->insert_items( $job_id, $items );
				}

				$cursor += count( $chunk );
				$saved   = $this->repository->save_progress(
					$job_id,
					$token,
					$cursor,
					$seq,
					self::encode( $totals ),
					empty( $detail ) ? null : self::encode( $detail )
				);
				if ( ! $saved ) {
					return false;
				}

				if ( microtime( true ) - $started >= $budget ) {
					break;
				}
			}
		} finally {
			$this->stop_capture();
		}

		if ( $cursor < $total ) {
			return $this->repository->release_lease( $job_id, $token );
		}

		// Uniqueness within the job (design §9): validate_item() only checks the
		// database, so two rows set to the same SKU would both pass and the
		// second would fail at save.
		$this->repository->invalidate_duplicates(
			$job_id,
			'unique_key',
			self::encode( [ self::message( 'sku', __( 'Another product in this bulk edit gets the same SKU.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ) ) ] )
		);
		$this->repository->invalidate_duplicates(
			$job_id,
			'gtin_key',
			self::encode( [ self::message( 'global_unique_id', __( 'Another product in this bulk edit gets the same GTIN.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ) ) ] )
		);

		// Recounted from the items, so the totals hold whatever an earlier step did.
		$counts = $this->repository->count_by_state( $job_id );
		foreach ( [ self::STATE_CHANGE, self::STATE_UNCHANGED, self::STATE_SKIPPED, self::STATE_INVALID ] as $state ) {
			$totals[ $state ] = (int) ( $counts[ $state ] ?? 0 );
		}
		$totals['scanned'] = array_sum( $counts );

		return $this->repository->finish_scan( $job_id, $token, self::STATUS_READY, self::encode( $totals ) );
	}

	/**
	 * Compute one row and decide its item (design §9; #296 plan, decision 4).
	 *
	 * @param Bulk_Engine          $engine      The job's engine.
	 * @param array<string, mixed> $row         A formatted row.
	 * @param array                $operations  The operations.
	 * @param int                  $seq         The row's position in the job.
	 * @param array<string, mixed> $job_context The job, for the preview-detail filter.
	 * @param array                $detail      The preview detail, updated in place.
	 * @param bool|null            $member      With a Catalog Health check in the job's filters,
	 *                                          whether the row has the problem; null without one.
	 * @return array<string, mixed> The item.
	 */
	private function simulate_row( Bulk_Engine $engine, array $row, array $operations, int $seq, array $job_context, array &$detail, ?bool $member = null ): array {
		$this->sale_drop = false;
		// Every row is computed, member or not: a row context sees the family as apply replays it.
		$result     = $engine->compute_row( $row, $operations, $seq );
		$product_id = (int) ( $row['id'] ?? 0 );
		if ( null !== $member ) {
			// Membership is a read the result depends on (rule 15): a row that stops
			// matching before apply must read as drifted.
			$result['reads']['@health'] = $member;
		}
		if ( false === $member ) {
			// A row that surfaced without the problem (a parent through its variation):
			// never classified, so never validated or written.
			$state    = self::STATE_SKIPPED;
			$changes  = [];
			$messages = [ self::message( '', __( 'Does not have this problem.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ) ) ];
		} else {
			[ 'state' => $state, 'changes' => $changes, 'messages' => $messages ] = $this->classify( $result, $product_id );
		}

		$is_change = self::STATE_CHANGE === $state;
		if ( $is_change ) {
			// #453: counted for the preview ("N products will lose their sale price").
			$product         = $this->captured[ $product_id ] ?? wc_get_product( $product_id );
			$this->sale_drop = $product instanceof \WC_Product && Product_Service::woocommerce_drops_sale_price( $product, $changes );
		}
		$item      = [
			'seq'         => $seq,
			'product_id'  => $product_id,
			'parent_id'   => (int) ( $row['parent_id'] ?? 0 ),
			'state'       => $state,
			'fingerprint' => self::canonical_hash( $result['reads'] ),
			'result_hash' => $is_change ? self::canonical_hash( $changes ) : null,
			'unique_key'  => $is_change ? self::sku_key( $changes ) : null,
			'gtin_key'    => $is_change ? self::gtin_key( $changes ) : null,
			'messages'    => empty( $messages ) ? null : self::encode( $messages ),
		];

		/**
		 * Filters a bulk job's preview detail as each row is computed. Free keeps
		 * none; Pro collects its before / after samples and per-field counts here
		 * (#300). The detail is stored with the job and returned as `detail` in the
		 * status of a ready preview when non-empty (#304).
		 *
		 * @param array                $detail      The detail so far.
		 * @param array<string, mixed> $row         The formatted row.
		 * @param array<string, mixed> $result      compute_row()'s result, with the decided
		 *                                          `state`, `changes` and `messages`, and
		 *                                          `dropped`: the fields it computed that the
		 *                                          save would not write (a change row carries
		 *                                          no messages to say so).
		 * @param array<string, mixed> $job_context The job's request and uuid.
		 */
		$filtered = apply_filters(
			'wcabe_g2_bulk_job_preview_detail',
			$detail,
			$row,
			array_merge(
				$result,
				[
					'state'    => $state,
					'changes'  => $changes,
					'messages' => $messages,
					'dropped'  => array_values( array_map( 'strval', array_keys( array_diff_key( $result['changes'], $changes ) ) ) ),
				],
				// A row without the check's problem writes nothing: every operation field
				// counts as skipped (rule 17), never as invalid or "already holds".
				false === $member
					? [
						'invalid' => [],
						'dropped' => array_values( array_unique( array_map( static fn( $op ): string => (string) ( $op['field'] ?? '' ), $operations ) ) ),
					]
					: []
			),
			$job_context
		);
		if ( is_array( $filtered ) ) {
			$detail = $filtered;
		}

		return $item;
	}

	/**
	 * Decide the state of a computed row: the simulation's item state, and at
	 * apply the outcome of a row whose fingerprint still holds (one rule, so
	 * apply writes exactly what the preview called a change).
	 *
	 * State precedence: invalid > change > unchanged > skipped.
	 * - invalid: any result failed the engine's validation, validate_item()
	 *   refused the payload, or (later) the uniqueness pass. The row is not
	 *   applied at all, as batch_update() fails a whole item.
	 * - change: a payload remains after dropping the fields validate_item()
	 *   would not write (batch_update() skips them with a warning).
	 * - unchanged: valid results, none changes the row.
	 * - skipped: no operation applied to the row or computed anything.
	 *
	 * @param array<string, mixed> $result     compute_row()'s result.
	 * @param int                  $product_id The row's product.
	 * @return array{state: string, changes: array<string, mixed>, messages: array<int, array{field: string, message: string}>}
	 */
	private function classify( array $result, int $product_id ): array {
		$changes  = $result['changes'];
		$messages = [];

		if ( ! empty( $result['invalid'] ) ) {
			$state = self::STATE_INVALID;
			foreach ( $result['invalid'] as $invalid ) {
				$messages[] = self::message( $invalid['field'], $invalid['message'] );
			}
		} elseif ( ! empty( $changes ) ) {
			$product = $this->captured[ $product_id ] ?? wc_get_product( $product_id );
			if ( ! $product instanceof \WC_Product ) {
				$state      = self::STATE_INVALID;
				$messages[] = self::message( '', __( 'This product no longer exists.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ) );
			} else {
				$validation = $this->products->validate_item( $product, $changes );
				if ( ! empty( $validation['errors'] ) ) {
					$state = self::STATE_INVALID;
					foreach ( $validation['errors'] as $error ) {
						$messages[] = self::message( (string) ( $error['field'] ?? '' ), (string) ( $error['message'] ?? '' ) );
					}
				} else {
					foreach ( array_keys( $changes ) as $field ) {
						if ( ! in_array( $field, $validation['allowed_fields'], true ) ) {
							unset( $changes[ $field ] );
							$messages[] = self::message( (string) $field, __( "Can't be edited on this product.", 'wpmelon-advanced-bulk-edit-for-woocommerce' ) );
						}
					}
					$state = empty( $changes ) ? self::STATE_SKIPPED : self::STATE_CHANGE;
				}
			}
		} elseif ( $result['unchanged'] ) {
			$state = self::STATE_UNCHANGED;
		} else {
			$state = self::STATE_SKIPPED;
		}

		if ( self::STATE_SKIPPED === $state ) {
			foreach ( array_unique( $result['skipped'] ) as $field ) {
				$messages[] = self::message( $field, __( 'Does not apply to this product.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ) );
			}
			foreach ( array_unique( $result['uncomputed'] ) as $field ) {
				$messages[] = self::message( $field, __( 'Nothing to compute from the current value.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ) );
			}
		} elseif ( self::STATE_CHANGE === $state ) {
			// Only a change carries no messages: the uniqueness pass overwrites them.
			$messages = [];
		}

		return [
			'state'    => $state,
			'changes'  => $changes,
			'messages' => $messages,
		];
	}

	/**
	 * The body of one apply step, under the lease.
	 *
	 * @param array<string, mixed> $job   The job, re-read under the lease.
	 * @param string               $token The lease token.
	 * @return string 'continue' (work remains), 'waiting' (only items another step
	 *                may still be saving), 'final' (the job ended) or 'busy' (the
	 *                lease was lost to a successor).
	 * @throws \Throwable Any failure: run() fails the job.
	 */
	private function apply_step( array $job, string $token ): string {
		$job_id = (int) $job['id'];
		if ( ! user_can( (int) $job['user_id'], 'manage_woocommerce' ) ) {
			throw new \RuntimeException( __( 'The job owner can no longer manage products.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- job error text: stored, sent as REST JSON, rendered as React text.
		}
		$this->enter_job_context( $job );

		$totals = array_merge( self::empty_totals(), self::decode( (string) $job['totals_json'] ) );
		$cursor = (int) $job['cursor_seq'];
		if ( self::STATUS_CANCELLING === $job['status'] ) {
			$totals = $this->recount_apply_totals( $job_id, $totals );
			return $this->repository->end_apply_step( $job_id, $token, $cursor, self::encode( $totals ), self::STATUS_CANCELLED ) ? 'final' : 'busy';
		}

		$request    = self::decode( (string) $job['request_json'] );
		$operations = is_array( $request['operations'] ?? null ) ? $request['operations'] : [];
		$limit      = Products_Controller::effective_batch_limit();
		$budget     = (float) apply_filters( 'wcabe_g2_bulk_job_run_budget', self::DEFAULT_RUN_BUDGET );
		$started    = microtime( true );
		$item_count = (int) $job['item_count'];
		$engine     = $this->job_engine( $job, $request );

		// At least one window per step, so a zero budget still advances.
		while ( $cursor < $item_count ) {
			[ $families, $next ] = $this->collect_families(
				$job_id,
				$cursor,
				static fn( array $item ): bool => self::STATE_CHANGE === $item['state'],
				$limit
			);
			if ( ! empty( $families ) ) {
				$this->apply_families( $engine, $job, $families, [], $operations, $totals );
			}
			$cursor = max( $next, $cursor + 1 );

			// The cursor always advances, so this write always changes the row.
			if ( ! $this->repository->save_apply_progress( $job_id, $token, $cursor, self::encode( $totals ) ) ) {
				return 'busy';
			}
			if ( self::STATUS_CANCELLING === $this->repository->job_status( $job_id ) ) {
				$totals = $this->recount_apply_totals( $job_id, $totals );
				return $this->repository->end_apply_step( $job_id, $token, $cursor, self::encode( $totals ), self::STATUS_CANCELLED ) ? 'final' : 'busy';
			}
			if ( microtime( true ) - $started >= $budget ) {
				return $this->repository->end_apply_step( $job_id, $token, $cursor, self::encode( $totals ), null ) ? 'continue' : 'busy';
			}
		}

		// Every item was reached. A `change` item left behind the cursor (it
		// cannot happen, but it must never strand the job): go back for it.
		$left = $this->repository->get_items( $job_id, [ self::STATE_CHANGE ], 1, 0 );
		if ( ! empty( $left ) ) {
			return $this->repository->end_apply_step( $job_id, $token, (int) $left[0]['seq'], self::encode( $totals ), null ) ? 'continue' : 'busy';
		}

		// Settlement (design §10): items left `applying` by a step that died. At
		// least one pass per step, like the windows.
		for ( $pass = 0; 0 === $pass || microtime( true ) - $started < $budget; $pass++ ) {
			$stale = $this->repository->stale_applying( $job_id, self::SETTLE_AFTER_SECONDS, $limit );
			if ( empty( $stale ) ) {
				break;
			}
			// A fresh engine per pass: a row context must carry neither the main
			// pass's state nor a previous pass's (one family can span two passes).
			$before = self::encode( $totals );
			$this->settle( $this->job_engine( $job, $request ), $job, $stale, $operations, $totals );
			if ( self::encode( $totals ) === $before ) {
				// Every re-claim was lost to another step: nothing changed here.
				break;
			}
			if ( ! $this->repository->save_apply_progress( $job_id, $token, $cursor, self::encode( $totals ) ) ) {
				return 'busy';
			}
		}

		if ( 0 === $this->repository->count_items( $job_id, [ self::STATE_CHANGE, self::STATE_APPLYING ] ) ) {
			$totals = $this->recount_apply_totals( $job_id, $totals );
			return $this->repository->end_apply_step( $job_id, $token, $cursor, self::encode( $totals ), self::STATUS_DONE ) ? 'final' : 'busy';
		}
		$waiting = empty( $this->repository->stale_applying( $job_id, self::SETTLE_AFTER_SECONDS, 1 ) );
		if ( ! $this->repository->end_apply_step( $job_id, $token, $cursor, self::encode( $totals ), null ) ) {
			return 'busy';
		}
		return $waiting ? 'waiting' : 'continue';
	}

	/**
	 * Settle interrupted items (design §10): re-claim each by swapping its
	 * token, then decide it from the current values: the payload it was being
	 * saved with is already held → applied; the fingerprint still matches →
	 * apply it now; otherwise → drifted.
	 *
	 * @param Bulk_Engine $engine     A fresh engine.
	 * @param array       $job        The job.
	 * @param array       $stale      stale_applying() rows.
	 * @param array       $operations The operations.
	 * @param array       $totals     Totals, updated in place.
	 */
	private function settle( Bulk_Engine $engine, array $job, array $stale, array $operations, array &$totals ): void {
		$job_id  = (int) $job['id'];
		$token   = self::new_token();
		$held    = [];
		$payload = [];
		foreach ( $stale as $item ) {
			$seq = (int) $item['seq'];
			if ( $this->repository->reclaim_item( $job_id, $seq, (string) $item['claim_token'], $token, self::SETTLE_AFTER_SECONDS ) ) {
				$held[ $seq ]    = $token;
				$decoded         = null === $item['payload'] ? null : json_decode( (string) $item['payload'], true );
				$payload[ $seq ] = is_array( $decoded ) ? $decoded : null;
			}
		}
		if ( empty( $held ) ) {
			return;
		}
		$this->step_tokens[] = $token;

		if ( $engine->has_row_context() ) {
			// The families of the held items, whole and in job order.
			[ $families ] = $this->collect_families(
				$job_id,
				0,
				static fn( array $item ): bool => isset( $held[ (int) $item['seq'] ] ),
				count( $held )
			);
		} else {
			$families = array_map(
				static fn( array $item ): array => [ $item ],
				array_values( array_filter( $stale, static fn( array $item ): bool => isset( $held[ (int) $item['seq'] ] ) ) )
			);
		}
		$this->apply_families( $engine, $job, $families, $payload, $operations, $totals, $held );
	}

	/**
	 * Read items from $from in job order, grouped into parent families, and
	 * return the families that hold a target, until $max_targets targets were
	 * found (whole families: a window never splits one).
	 *
	 * @param int      $job_id      Job id.
	 * @param int      $from        First seq.
	 * @param callable $is_target   fn( array $item ): bool.
	 * @param int      $max_targets Targets wanted (at least one family is taken).
	 * @return array{0: array<int, array<int, array<string, mixed>>>, 1: int} The families and the seq after the last item read into them.
	 */
	private function collect_families( int $job_id, int $from, callable $is_target, int $max_targets ): array {
		$families = [];
		$found    = 0;
		$family   = [];
		$has      = false;
		$previous = null;

		while ( true ) {
			$rows = $this->repository->items_from( $job_id, $from, self::ITEMS_PAGE );
			foreach ( $rows as $row ) {
				if ( [] !== $family && self::starts_family( $previous, $row ) ) {
					if ( $has ) {
						$families[] = $family;
					}
					$family = [];
					$has    = false;
					if ( $found >= max( 1, $max_targets ) ) {
						return [ $families, (int) $row['seq'] ];
					}
				}
				$family[] = $row;
				if ( $is_target( $row ) ) {
					$has = true;
					++$found;
				}
				$previous = $row;
				$from     = (int) $row['seq'] + 1;
			}
			if ( count( $rows ) < self::ITEMS_PAGE ) {
				break;
			}
		}
		if ( $has ) {
			$families[] = $family;
		}
		return [ $families, $from ];
	}

	/**
	 * Whether an item starts a parent family: a parent row does, and a
	 * variation does unless the item before it is its parent or a sibling (a
	 * lone variation in the ids scope starts its own).
	 *
	 * @param array|null           $previous The item before, or null.
	 * @param array<string, mixed> $item     The item.
	 * @return bool
	 */
	private static function starts_family( ?array $previous, array $item ): bool {
		$parent = (int) $item['parent_id'];
		if ( null === $previous || 0 === $parent ) {
			return true;
		}
		return (int) $previous['product_id'] !== $parent && (int) $previous['parent_id'] !== $parent;
	}

	/**
	 * Claim, recompute and save the targets of some families, and record each
	 * one's outcome.
	 *
	 * The main pass passes no $held: it claims the families' `change` items here.
	 * Settlement passes the items it re-claimed and their stored payloads. With
	 * a row context, every row of a family is recomputed in job order, so the
	 * context sees what it saw during the preview; without one, only the held
	 * rows are hydrated.
	 *
	 * @param Bulk_Engine               $engine     The step's engine.
	 * @param array<string, mixed>      $job        The job.
	 * @param array<int, array>         $families   collect_families() families.
	 * @param array<int, array|null>    $payloads   Settlement: seq => the payload it was being saved with.
	 * @param array                     $operations The operations.
	 * @param array<string, int>        $totals     Totals, updated in place.
	 * @param array<int, string>|null   $held       Settlement: seq => claim token; null to claim here.
	 * @throws \Throwable From the save: run() fails the job.
	 */
	private function apply_families( Bulk_Engine $engine, array $job, array $families, array $payloads, array $operations, array &$totals, ?array $held = null ): void {
		$job_id     = (int) $job['id'];
		$claimed_at = microtime( true );

		if ( null === $held ) {
			$seqs = [];
			foreach ( $families as $family ) {
				foreach ( $family as $item ) {
					if ( self::STATE_CHANGE === $item['state'] ) {
						$seqs[] = (int) $item['seq'];
					}
				}
			}
			$token               = self::new_token();
			$this->step_tokens[] = $token;
			$held                = array_fill_keys( $this->repository->claim_items( $job_id, $seqs, $token ), $token );
		}
		if ( empty( $held ) ) {
			return;
		}

		$replay = $engine->has_row_context();
		$rows   = [];
		foreach ( $families as $family ) {
			$touched = false;
			foreach ( $family as $item ) {
				if ( isset( $held[ (int) $item['seq'] ] ) ) {
					$touched = true;
					break;
				}
			}
			if ( ! $touched ) {
				continue;
			}
			foreach ( $family as $item ) {
				if ( $replay || isset( $held[ (int) $item['seq'] ] ) ) {
					$rows[] = $item;
				}
			}
		}

		$health_check         = self::job_health_check( self::decode( (string) $job['request_json'] ) );
		[ $outcomes, $saves ] = $this->decide_rows( $engine, $rows, $held, $payloads, $operations, $health_check );

		// Outcomes that need no save are recorded first: they hold whatever the save does.
		foreach ( $outcomes as $seq => $outcome ) {
			$this->finish( $job_id, $seq, $held[ $seq ], $outcome['state'], $outcome['messages'], $totals );
		}

		$limit   = Products_Controller::effective_batch_limit();
		$pending = $saves;
		foreach ( array_chunk( $saves, $limit, true ) as $batch ) {
			// A product must never be saved once settlement may take its item for
			// interrupted (SETTLE_AFTER_SECONDS after its claim was last touched):
			// a window still saving half that time after it claimed stops, and
			// hands what it has not saved to settlement at once.
			if ( microtime( true ) - $claimed_at > self::SETTLE_AFTER_SECONDS / 2 ) {
				foreach ( $pending as $seq => $save ) {
					$this->repository->age_items( $job_id, [ $seq ], $held[ $seq ] );
				}
				break;
			}
			foreach ( $batch as $seq => $save ) {
				unset( $pending[ $seq ] );
				// Touches the claim right before the save. An item settlement took
				// meanwhile is not this step's to save, nor to record.
				if ( ! $this->repository->store_payload( $job_id, $seq, $held[ $seq ], self::encode( $save['changes'] ) ) ) {
					unset( $batch[ $seq ] );
				}
			}
			if ( empty( $batch ) ) {
				continue;
			}

			// `bulk_job`: only this path sets it (the REST batch route builds its own
			// context); Pro's Operation History records the job under source `job`.
			$results = $this->products->batch_update(
				array_values( $batch ),
				[
					'batch_id' => (string) $job['uuid'],
					'bulk_job' => true,
				]
			);

			$by_id = [];
			foreach ( $results as $result ) {
				$by_id[ (int) ( $result['id'] ?? 0 ) ] = $result;
			}
			foreach ( $batch as $seq => $save ) {
				$result = $by_id[ (int) $save['id'] ] ?? null;
				if ( null !== $result && ! empty( $result['success'] ) ) {
					$messages = array_map(
						static fn( $warning ): array => self::message( '', (string) $warning ),
						is_array( $result['warnings'] ?? null ) ? $result['warnings'] : []
					);
					$sale_dropped = ! empty( $result['sale_price_removed'] );
					if ( $sale_dropped ) {
						$messages[] = self::message( 'sale_price', __( 'WooCommerce removed the sale price: the new regular price is not above it.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ) );
					}
					// #453: counted only once the item's outcome is recorded (a step that loses
					// its claim records nothing). At least this many: a step that dies after the
					// save leaves the item to settlement, which does not save again.
					if ( $this->finish( $job_id, $seq, $held[ $seq ], self::STATE_APPLIED, $messages, $totals ) && $sale_dropped ) {
						$totals[ self::TOTAL_SALE_DROPPED ] = (int) ( $totals[ self::TOTAL_SALE_DROPPED ] ?? 0 ) + 1;
					}
				} else {
					$messages = [];
					foreach ( (array) ( $result['errors'] ?? [] ) as $error ) {
						$messages[] = self::message( (string) ( $error['field'] ?? '' ), (string) ( $error['message'] ?? '' ) );
					}
					if ( empty( $messages ) ) {
						$messages[] = self::message( '', __( 'The product could not be saved.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ) );
					}
					$this->finish( $job_id, $seq, $held[ $seq ], self::STATE_FAILED, $messages, $totals );
				}
			}

			// WooCommerce defers variable-parent syncs to `shutdown`; a tick runs
			// several steps in one request. Then the stream's release sequence,
			// again: batch_update()'s formatting refilled the caches (design §14).
			if ( is_callable( [ \WC_Post_Data::class, 'do_deferred_product_sync' ] ) ) {
				\WC_Post_Data::do_deferred_product_sync();
			}
			unset( $results, $by_id );
			Product_Helper::flush_runtime_cache();
			/** This action is documented in Product_Service::stream_rows(). */
			do_action( 'wcabe_g2_export_after_chunk' );
		}
	}

	/**
	 * Hydrate rows in job order, recompute each, and decide every held one:
	 * an outcome that needs no save, or a save.
	 *
	 * @param Bulk_Engine            $engine     The step's engine.
	 * @param array<int, array>      $rows       Items to hydrate, in job order.
	 * @param array<int, string>     $held       seq => claim token: the items to decide.
	 * @param array<int, array|null> $payloads   Settlement: seq => stored payload.
	 * @param array                  $operations   The operations.
	 * @param string|null            $health_check The job's Catalog Health check (the row gate, #370), or null.
	 * @return array{0: array<int, array{state: string, messages: array}>, 1: array<int, array{id: int, changes: array}>} Outcomes and saves, by seq.
	 */
	private function decide_rows( Bulk_Engine $engine, array $rows, array $held, array $payloads, array $operations, ?string $health_check = null ): array {
		$outcomes = [];
		$saves    = [];
		if ( empty( $rows ) ) {
			return [ $outcomes, $saves ];
		}
		$gone    = [
			'state'    => self::STATE_DRIFTED,
			'messages' => [ self::message( '', __( 'This product no longer exists.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ) ) ],
		];
		$drifted = [
			'state'    => self::STATE_DRIFTED,
			'messages' => [ self::message( '', __( 'Changed since the preview.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ) ) ],
		];

		$ids      = array_map( static fn( array $item ): int => (int) $item['product_id'], $rows );
		$held_ids = [];
		foreach ( $rows as $item ) {
			if ( isset( $held[ (int) $item['seq'] ] ) ) {
				$held_ids[ (int) $item['product_id'] ] = true;
			}
		}
		$consumer = function ( array $formatted ) use ( $engine, $rows, $held, $payloads, $operations, $gone, $drifted, $health_check, $held_ids, &$outcomes, &$saves ): void {
			try {
				$by_id = [];
				foreach ( $formatted as $row ) {
					$by_id[ (int) ( $row['id'] ?? 0 ) ] = $row;
				}
				// The row gate (#370): membership now, for the rows this step decides.
				$members = null === $health_check
					? null
					: self::health_members( $health_check, array_values( array_intersect_key( $by_id, $held_ids ) ) );
				foreach ( $rows as $item ) {
					$seq     = (int) $item['seq'];
					$is_held = isset( $held[ $seq ] );
					$row     = $by_id[ (int) $item['product_id'] ] ?? null;
					if ( null === $row ) {
						if ( $is_held ) {
							$outcomes[ $seq ] = $gone;
						}
						continue;
					}
					// Every row is computed, held or not: a row context sees the family.
					$result = $engine->compute_row( $row, $operations, $seq );
					if ( ! $is_held ) {
						continue;
					}
					if ( 'trash' === ( $row['status'] ?? '' ) ) {
						$outcomes[ $seq ] = $gone;
						continue;
					}
					$payload = $payloads[ $seq ] ?? null;
					if ( null !== $payload && $this->holds_payload( $engine, $row, $payload ) ) {
						// Settlement: the save happened, its outcome was never recorded.
						$outcomes[ $seq ] = [
							'state'    => self::STATE_APPLIED,
							'messages' => [],
						];
						continue;
					}
					if ( null !== $members ) {
						$result['reads']['@health'] = isset( $members[ (int) $item['product_id'] ] );
					}
					if ( ! hash_equals( (string) $item['fingerprint'], self::canonical_hash( $result['reads'] ) ) ) {
						$outcomes[ $seq ] = $drifted;
						continue;
					}

					$decided = $this->classify( $result, (int) $item['product_id'] );
					if ( self::STATE_CHANGE === $decided['state'] ) {
						$saves[ $seq ] = [
							'id'      => (int) $item['product_id'],
							'changes' => $decided['changes'],
						];
					} elseif ( self::STATE_UNCHANGED === $decided['state'] ) {
						// Already holds the result (a new term that existed after all).
						$outcomes[ $seq ] = [
							'state'    => self::STATE_APPLIED,
							'messages' => [],
						];
					} else {
						// Invalid or skipped now, though it was a change at preview
						// (a SKU taken since, risk 12): not written.
						$outcomes[ $seq ] = [
							'state'    => self::STATE_FAILED,
							'messages' => $decided['messages'],
						];
					}
				}
			} finally {
				$this->captured = [];
			}
		};

		$this->start_capture();
		try {
			$this->products->stream_products_by_ids( $ids, count( $ids ), $consumer, count( $ids ) );
		} finally {
			$this->stop_capture();
		}

		// A held item whose product the stream dropped entirely (no row at all).
		foreach ( array_keys( $held ) as $seq ) {
			if ( ! isset( $outcomes[ $seq ] ) && ! isset( $saves[ $seq ] ) ) {
				$outcomes[ $seq ] = $gone;
			}
		}
		ksort( $outcomes );
		ksort( $saves );
		return [ $outcomes, $saves ];
	}

	/**
	 * Whether a row already holds every field of a payload, by the engine's
	 * own no-op compare (compare_field_value(): false = writing it changes
	 * nothing). No comparison (null) reads as "not held": the safe direction.
	 *
	 * @param Bulk_Engine          $engine  The engine.
	 * @param array<string, mixed> $row     The current row.
	 * @param array<string, mixed> $payload The changes the item was being saved with.
	 * @return bool
	 */
	private function holds_payload( Bulk_Engine $engine, array $row, array $payload ): bool {
		if ( empty( $payload ) ) {
			return false;
		}
		foreach ( $payload as $field => $value ) {
			$saved = array_key_exists( $field, $row ) ? $row[ $field ] : Bulk_Value::undefined();
			if ( false !== $engine->compare_field_value( (string) $field, $saved, $value ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Record one item's outcome and count it.
	 *
	 * @param int    $job_id   Job id.
	 * @param int    $seq      Item seq.
	 * @param string $token    Its claim token.
	 * @param string $state    applied / drifted / failed.
	 * @param array  $messages Messages.
	 * @param array  $totals   Totals, updated in place.
	 */
	private function finish( int $job_id, int $seq, string $token, string $state, array $messages, array &$totals ): bool {
		if ( $this->repository->finish_item( $job_id, $seq, $token, $state, empty( $messages ) ? null : self::encode( $messages ) ) ) {
			$totals[ $state ] = (int) ( $totals[ $state ] ?? 0 ) + 1;
			return true;
		}
		return false;
	}

	/**
	 * Fail a step that threw: its claims go straight to settlement, and the
	 * job fails under the lease (a step that lost its lease fails nothing).
	 *
	 * @param array<string, mixed> $job   The job.
	 * @param string               $token The lease token.
	 * @param \Throwable           $e     What went wrong.
	 * @return array|\WP_Error The status (`busy`) when the lease went to a successor; the error otherwise.
	 */
	private function fail_step( array $job, string $token, \Throwable $e ) {
		$failed = false;
		try {
			$this->repository->age_claims( (int) $job['id'], $this->step_tokens );
			$failed = $this->repository->mark_failed( (int) $job['id'], $token, self::STATUS_FAILED, $e->getMessage() );
		} catch ( \Throwable $ignored ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
			// The job stays as it was; its lease expires on its own.
		}
		if ( $failed ) {
			self::clear_tick( (string) $job['uuid'] );
		} else {
			$current = $this->repository->find_by_uuid( (string) $job['uuid'] );
			if ( null !== $current && in_array( $current['status'], self::ACTIVE_STATUSES, true ) ) {
				return $this->status_payload( $current, true );
			}
		}
		return new \WP_Error(
			'wcabe_g2_bulk_job_failed',
			__( 'The bulk edit failed.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
			[
				'status' => 500,
				'detail' => $e->getMessage(),
			]
		);
	}

	/**
	 * The apply states recounted from the items when the job ends (done or
	 * cancelled), so the report holds whatever overlapping steps did. The
	 * preview's counts stay.
	 *
	 * @param int   $job_id Job id.
	 * @param array $totals Totals.
	 * @return array
	 */
	private function recount_apply_totals( int $job_id, array $totals ): array {
		$counts = $this->repository->count_by_state( $job_id );
		foreach ( [ self::STATE_APPLIED, self::STATE_DRIFTED, self::STATE_FAILED ] as $state ) {
			$totals[ $state ] = (int) ( $counts[ $state ] ?? 0 );
		}
		return $totals;
	}

	/**
	 * The job's engine for one step: a fresh row context each time, as
	 * simulate builds one per request.
	 *
	 * @param array<string, mixed> $job     The job.
	 * @param array<string, mixed> $request Its request.
	 * @return Bulk_Engine
	 */
	private function job_engine( array $job, array $request ): Bulk_Engine {
		return new Bulk_Engine(
			new Bulk_Field_Registry(),
			(int) ( $request['price_decimals'] ?? wc_get_price_decimals() ),
			Bulk_Engine::extensions_from_filters( array_merge( $request, [ 'uuid' => (string) $job['uuid'] ] ) )
		);
	}

	/**
	 * Put a step in the job's context (design §10, §12): fire
	 * `wcabe_g2_bulk_job_context` with the job's request, its stored context and
	 * its uuid.
	 *
	 * @param array<string, mixed> $job The job.
	 */
	private function enter_job_context( array $job ): void {
		/**
		 * Fires before a bulk job does work: at the start of every simulate
		 * request, of apply, and of every apply step (the tab's, an agent's or
		 * WP-Cron's). The job's stored context (`context`, from
		 * `wcabe_g2_bulk_job_stored_context`) wins over the request's: Pro's WPML
		 * handler switches to the job's language here. A listener may throw to
		 * stop the work: the job fails with its message.
		 *
		 * @param array<string, mixed> $job_context The job's request, with `context` and `uuid`.
		 */
		do_action( 'wcabe_g2_bulk_job_context', self::job_context( $job ) );
	}

	/**
	 * A job's request with its stored `context` and its `uuid`: what the job
	 * hooks pass their listeners.
	 *
	 * @param array<string, mixed> $job The job.
	 * @return array<string, mixed>
	 */
	private static function job_context( array $job ): array {
		return array_merge( self::decode( (string) $job['request_json'] ), [ 'uuid' => (string) $job['uuid'] ] );
	}

	/**
	 * End an apply step (#300): fire `wcabe_g2_bulk_job_after_step`. A
	 * listener's failure never changes the step's outcome.
	 *
	 * @param array<string, mixed> $job The job.
	 */
	private function after_step( array $job ): void {
		try {
			$request = self::decode( (string) $job['request_json'] );

			/**
			 * Fires at the end of every apply step that took the job's lease (the
			 * tab's, an agent's or each one of a WP-Cron tick's), also when the
			 * step threw. A tick runs several steps in one request, so
			 * request-scoped work belongs here rather than on `shutdown`: Pro's
			 * Operation History flushes the entries a failed save left staged.
			 *
			 * @param array<string, mixed> $job_context The job's request, with `context` and `uuid`.
			 */
			do_action( 'wcabe_g2_bulk_job_after_step', array_merge( $request, [ 'uuid' => (string) $job['uuid'] ] ) );
		} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
			// The step is over and its outcome recorded.
		}
	}

	/**
	 * Another active apply on this site, or null. A `cancelling` job whose step
	 * died (its lease expired) is ended on the way, so it blocks nothing.
	 *
	 * @param int $exclude_id The job asking.
	 * @return array<string, mixed>|null
	 */
	private function active_job( int $exclude_id ): ?array {
		for ( $guard = 0; $guard < 10; $guard++ ) {
			$other = $this->repository->find_active_job( self::ACTIVE_STATUSES, $exclude_id );
			if ( null === $other || self::STATUS_CANCELLING !== $other['status'] || '1' === (string) $other['lease_live'] ) {
				return $other;
			}
			if ( $this->repository->end_unleased( (int) $other['id'], self::STATUS_CANCELLING, self::STATUS_CANCELLED ) ) {
				self::clear_tick( (string) $other['uuid'] );
			}
		}
		return $this->repository->find_active_job( self::ACTIVE_STATUSES, $exclude_id );
	}

	/**
	 * Create the new terms the operations name, once, and write their real ids
	 * into the operations (design §10). The same lookups as the save path:
	 * categories and tags by name under their parent (apply_taxonomy_change()),
	 * attribute terms by name (Attribute_Save_Handler::resolve_term_ids()).
	 *
	 * @param array<int, mixed> $operations The stored operations.
	 * @return array{0: array<int, mixed>, 1: array<int, array{field: string, name: string, id: int}>} The operations, and the terms created.
	 * @throws \RuntimeException When a term cannot be created, or names a parent that does not exist yet.
	 */
	private function create_new_terms( array $operations ): array {
		$resolved        = [];
		$created         = [];
		$term_taxonomies = self::term_field_taxonomies();
		foreach ( $operations as $index => $operation ) {
			if ( ! is_array( $operation ) || ! is_array( $operation['value'] ?? null ) ) {
				continue;
			}
			if ( in_array( (string) ( $operation['operation'] ?? '' ), [ 'remove', 'clear' ], true ) ) {
				continue;
			}
			$field        = (string) ( $operation['field'] ?? '' );
			$is_attribute = 0 === strpos( $field, 'attr_' );
			$taxonomy     = $is_attribute ? substr( $field, 5 ) : ( $term_taxonomies[ $field ] ?? '' );
			if ( '' === $taxonomy || ! taxonomy_exists( $taxonomy ) ) {
				continue;
			}

			foreach ( $operation['value'] as $key => $term ) {
				if ( ! is_array( $term ) || (int) ( $term['id'] ?? 0 ) > 0 ) {
					continue;
				}
				$name = sanitize_text_field( (string) ( $term['name'] ?? '' ) );
				if ( '' === $name ) {
					continue;
				}
				$parent = (int) ( $term['parent'] ?? 0 );
				if ( $parent < 0 ) {
					// absint() would read it as an unrelated real term; the panel never sends one.
					// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- job error text: stored, sent as REST JSON, rendered as React text; escaping would show a term's `&` as `&amp;`.
					throw new \RuntimeException(
						sprintf(
							/* translators: %s: a new category or tag name */
							__( 'The new term "%s" has a parent that does not exist yet.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
							$name
						)
					);
					// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
				}
				$parent = $is_attribute ? 0 : $parent;
				$lookup = $taxonomy . "\0" . $name . "\0" . $parent;
				if ( ! isset( $resolved[ $lookup ] ) ) {
					[ $term_id, $is_new ] = self::find_or_create_term( $name, $taxonomy, $parent, $is_attribute );
					$resolved[ $lookup ]  = $term_id;
					if ( $is_new ) {
						$created[] = [
							'field' => $field,
							'name'  => $name,
							'id'    => $term_id,
						];
					}
				}
				$operations[ $index ]['value'][ $key ]['id'] = $resolved[ $lookup ];
			}
		}
		return [ $operations, $created ];
	}

	/**
	 * Find a term the way the save path would, or create it.
	 *
	 * @param string $name         Sanitised name.
	 * @param string $taxonomy     Taxonomy.
	 * @param int    $parent       Parent term id (0 for none; attributes have none).
	 * @param bool   $is_attribute An attribute taxonomy.
	 * @return array{0: int, 1: bool} The term id, and whether it was created.
	 * @throws \RuntimeException When it cannot be created.
	 */
	private static function find_or_create_term( string $name, string $taxonomy, int $parent, bool $is_attribute ): array {
		if ( $is_attribute ) {
			$existing = get_term_by( 'name', $name, $taxonomy );
			$found    = $existing instanceof \WP_Term ? (int) $existing->term_id : 0;
		} else {
			$found = Term_Helper::find_existing_term( $name, $taxonomy, $parent );
		}
		if ( $found > 0 ) {
			return [ $found, false ];
		}

		$result = wp_insert_term( $name, $taxonomy, $parent > 0 ? [ 'parent' => $parent ] : [] );
		if ( is_wp_error( $result ) ) {
			// Created by someone else in the meantime: use it.
			$existing_id = (int) $result->get_error_data( 'term_exists' );
			if ( 'term_exists' === $result->get_error_code() && $existing_id > 0 ) {
				return [ $existing_id, false ];
			}
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- job error text: stored, sent as REST JSON, rendered as React text; escaping would show a term's `&` as `&amp;`.
			throw new \RuntimeException(
				sprintf(
					/* translators: 1: a new term name, 2: the error */
					__( 'The new term "%1$s" could not be created: %2$s', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
					$name,
					$result->get_error_message()
				)
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
		return [ (int) $result['term_id'], true ];
	}

	/**
	 * @return string A random 32-character token (lease or claim).
	 */
	private static function new_token(): string {
		return bin2hex( random_bytes( 16 ) );
	}

	/**
	 * 409 for an action the job's status does not allow.
	 *
	 * @param array<string, mixed> $job  The job.
	 * @param bool                 $busy Another step holds its lease.
	 * @return \WP_Error
	 */
	private function state_error( array $job, bool $busy = false ): \WP_Error {
		return new \WP_Error(
			'wcabe_g2_bulk_job_state',
			__( 'This bulk job cannot do that in its current state.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
			[
				'status'     => 409,
				'job_status' => (string) $job['status'],
				'job'        => $this->status_payload( $job, $busy ),
			]
		);
	}

	/**
	 * 409 for a stopped job past FINISHED_RETENTION_DAYS: it can no longer be
	 * resumed (#303).
	 *
	 * @param array<string, mixed> $job The job.
	 * @return \WP_Error
	 */
	private function resume_expired( array $job ): \WP_Error {
		return new \WP_Error(
			'wcabe_g2_bulk_job_resume_expired',
			sprintf(
				/* translators: %d: number of days a stopped bulk edit can be resumed for. */
				__( 'This bulk edit stopped more than %d days ago and can no longer be resumed. Run a new preview to change the remaining products.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				self::FINISHED_RETENTION_DAYS
			),
			[
				'status'     => 409,
				'job_status' => (string) $job['status'],
				'job'        => $this->status_payload( $job ),
			]
		);
	}

	/**
	 * 409 for a stopped job whose resume was closed (#440): an AI agent undid
	 * its changes, so resuming would write into an undone History operation.
	 *
	 * @param array<string, mixed> $job The job.
	 * @return \WP_Error
	 */
	private function resume_closed( array $job ): \WP_Error {
		return new \WP_Error(
			'wcabe_g2_bulk_job_resume_closed',
			__( "This bulk edit was undone, so it can't be resumed. Run a new preview to change the products again.", 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
			[
				'status'     => 409,
				'job_status' => (string) $job['status'],
				'job'        => $this->status_payload( $job ),
			]
		);
	}

	/**
	 * 409 while another apply runs on the site, with whose it is and how far
	 * it got, so the refusal can say why.
	 *
	 * @param array<string, mixed> $other The active job.
	 * @return \WP_Error
	 */
	private function running_error( array $other ): \WP_Error {
		return new \WP_Error(
			'wcabe_g2_bulk_job_running',
			__( 'Another bulk edit is running on this site.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
			[
				'status' => 409,
				'job'    => $this->status_payload( $other ),
			]
		);
	}

	/**
	 * Mark a preview past its expiry as expired (lazily, on read).
	 *
	 * @param array<string, mixed> $job The job.
	 * @return array<string, mixed> The job, with its status updated when marked.
	 */
	private function apply_expiry( array $job ): array {
		$is_preview = in_array( $job['status'], [ self::STATUS_SIMULATING, self::STATUS_READY ], true );
		if ( $is_preview && '1' === (string) $job['past_expiry']
			&& $this->repository->mark_expired( (int) $job['id'], self::STATUS_EXPIRED, [ self::STATUS_SIMULATING, self::STATUS_READY ] ) ) {
			$job['status'] = self::STATUS_EXPIRED;
		}
		return $job;
	}

	/**
	 * The status payload of a job.
	 *
	 * @param array<string, mixed> $job  The job row.
	 * @param bool                 $busy Another step holds the lease.
	 * @return array<string, mixed>
	 */
	private function status_payload( array $job, bool $busy = false ): array {
		$request  = self::decode( (string) $job['request_json'] );
		$matching = is_array( $request['matching'] ?? null ) ? $request['matching'] : [];
		$owner    = get_userdata( (int) $job['user_id'] );
		$totals   = array_merge( self::empty_totals(), self::decode( (string) $job['totals_json'] ) );
		$applying = ! empty( $request['apply'] );

		$payload = [
			'uuid'               => (string) $job['uuid'],
			'status'             => (string) $job['status'],
			'owner'              => [
				'id'   => (int) $job['user_id'],
				'name' => $owner ? (string) $owner->display_name : '',
			],
			'scope'              => (string) ( $request['scope'] ?? 'filters' ),
			// The Catalog Health check the job was filtered by (#370), or null.
			'health_check'       => self::job_health_check( $request ),
			'include_variations' => ! empty( $request['include_variations'] ),
			'matching'           => $matching,
			// The preview counts parents scanned; the apply, the changes it settled.
			'phase'              => $applying ? 'apply' : 'preview',
			'progress'           => $applying
				? [
					'done'  => $totals[ self::STATE_APPLIED ] + $totals[ self::STATE_DRIFTED ] + $totals[ self::STATE_FAILED ],
					'total' => $totals[ self::STATE_CHANGE ],
				]
				: [
					'done'  => (int) $job['scan_cursor'],
					'total' => (int) ( $matching['products'] ?? 0 ),
				],
			'totals'             => $totals,
			'new_terms'          => is_array( $request['new_terms'] ?? null ) ? $request['new_terms'] : [],
			'created_at'         => self::iso_datetime( $job['created_at'] ),
			'expires_at'         => self::iso_datetime( $job['expires_at'] ),
			'last_step_at'       => self::iso_datetime( $job['last_step_at'] ),
			// Seconds without a step (or a write, before the first), on the
			// database's clock: the base of the idle cancel (#298).
			'idle_seconds'       => (int) ( $job['idle_seconds'] ?? 0 ),
			// Whether this reader may cancel the apply without the idle wait (#439).
			'cancel_any_time'    => in_array( $job['status'], self::ACTIVE_STATUSES, true ) && self::cancel_any_time( $job, get_current_user_id() ),
			// Whether this reader may resume (and dismiss) the stopped apply without
			// being its owner (#440), and whether its resume was closed by an undo.
			'resume_any_time'    => in_array( $job['status'], self::RESUMABLE_STATUSES, true ) && self::may_resume( $job, get_current_user_id() ) && self::resume_any_time( $job, get_current_user_id() ),
			'resume_closed'      => $applying && self::is_resume_closed( $request ),
		];
		if ( $busy ) {
			$payload['busy'] = true;
		}
		if ( self::STATUS_FAILED === $job['status'] ) {
			$payload['error'] = (string) $job['error_message'];
		}
		// Only a ready preview's dialog renders the detail (#304), so scan steps,
		// apply steps, the banner's polls and the page config go without it. A
		// 409 about a ready job keeps it: the client stores that body over the
		// open dialog's.
		if ( self::STATUS_READY === $job['status'] ) {
			$detail = null === $job['preview_json'] ? [] : self::decode( (string) $job['preview_json'] );
			if ( ! empty( $detail ) ) {
				$payload['detail'] = $detail;
			}
		}
		return $payload;
	}

	/**
	 * The Catalog Health check a job is filtered by (#370), or null. Only a
	 * filters-scope job has one: an ids-scope job runs on the rows the user picked.
	 *
	 * @param array<string, mixed> $request The job's stored request.
	 */
	private static function job_health_check( array $request ): ?string {
		if ( 'ids' === ( $request['scope'] ?? '' ) ) {
			return null;
		}
		$check = $request['filters']['health_check'] ?? '';
		return is_string( $check ) && '' !== $check ? $check : null;
	}

	/**
	 * The bulk-job row gate (#370; design §5.5): which of these formatted rows
	 * have the check's problem — products and parents by the check's own
	 * predicate, variations by its child predicate. A parent the grid lists
	 * because one of its variations has the problem is not a member.
	 *
	 * @param string                           $check The check id.
	 * @param array<int, array<string, mixed>> $rows  Formatted rows.
	 * @return array<int, true> Member ids, as keys.
	 * @throws Filter_Match_Exception When no check has that id or the read fails: the step fails, never guesses.
	 */
	private static function health_members( string $check, array $rows ): array {
		$products   = [];
		$variations = [];
		foreach ( $rows as $row ) {
			if ( 'variation' === ( $row['type'] ?? '' ) ) {
				$variations[] = (int) ( $row['id'] ?? 0 );
			} else {
				$products[] = (int) ( $row['id'] ?? 0 );
			}
		}
		return Product_Service::health_check_product_members( $check, $products )
			+ Product_Service::health_check_variation_members( $check, $variations );
	}

	/**
	 * The term-list bulk fields whose new terms a job creates once, by field:
	 * categories and tags, plus what extensions add (Pro's `tax_*` fields).
	 * Free's own fields and the `attr_*` prefix cannot be remapped.
	 *
	 * @return array<string, string> Field => taxonomy.
	 */
	public static function term_field_taxonomies(): array {
		/**
		 * Filters the term-list bulk fields whose new terms a bulk job creates
		 * once, before its first step, and reports in its preview. Each new
		 * term is looked up by name under its parent (Term_Helper::find_existing_term()),
		 * the lookup the save path uses, and created when missing.
		 *
		 * @param array<string, string> $taxonomies Field => taxonomy.
		 */
		$filtered   = apply_filters( 'wcabe_g2_bulk_job_term_taxonomies', self::TERM_FIELD_TAXONOMIES );
		$taxonomies = self::TERM_FIELD_TAXONOMIES;
		foreach ( is_array( $filtered ) ? $filtered : [] as $field => $taxonomy ) {
			if ( is_string( $field ) && '' !== $field && ! isset( self::TERM_FIELD_TAXONOMIES[ $field ] )
				&& 0 !== strpos( $field, 'attr_' ) && is_string( $taxonomy ) && '' !== $taxonomy ) {
				$taxonomies[ $field ] = $taxonomy;
			}
		}
		return $taxonomies;
	}

	/**
	 * The new terms the operations name (a temporary id ≤ 0 and a name), minus
	 * those the save path would find instead of creating: categories and tags by
	 * name under their parent (apply_taxonomy_change()), attributes by name
	 * (Attribute_Save_Handler::resolve_term_ids()). Lookups only.
	 *
	 * @param array<int, mixed> $operations The operations.
	 * @return array<int, array{field: string, name: string}>
	 */
	private static function new_terms( array $operations ): array {
		$found           = [];
		$term_taxonomies = self::term_field_taxonomies();
		foreach ( $operations as $operation ) {
			if ( ! is_array( $operation ) || ! is_array( $operation['value'] ?? null ) ) {
				continue;
			}
			$field = (string) ( $operation['field'] ?? '' );
			if ( in_array( (string) ( $operation['operation'] ?? '' ), [ 'remove', 'clear' ], true ) ) {
				continue;
			}
			$is_attribute = 0 === strpos( $field, 'attr_' );
			$taxonomy     = $is_attribute ? substr( $field, 5 ) : ( $term_taxonomies[ $field ] ?? '' );
			if ( '' === $taxonomy || ! taxonomy_exists( $taxonomy ) ) {
				continue;
			}

			foreach ( $operation['value'] as $term ) {
				if ( ! is_array( $term ) || (int) ( $term['id'] ?? 0 ) > 0 ) {
					continue;
				}
				$name = sanitize_text_field( (string) ( $term['name'] ?? '' ) );
				if ( '' === $name ) {
					continue;
				}
				$parent = (int) ( $term['parent'] ?? 0 );
				if ( $is_attribute ) {
					$exists = false !== get_term_by( 'name', $name, $taxonomy );
				} else {
					// A temporary parent is itself new, so its child is too.
					$exists = $parent >= 0 && Term_Helper::find_existing_term( $name, $taxonomy, $parent ) > 0;
				}
				$key = $field . "\0" . $name . "\0" . $parent;
				if ( ! $exists && ! isset( $found[ $key ] ) ) {
					$found[ $key ] = [
						'field' => $field,
						'name'  => $name,
					];
				}
			}
		}
		return array_values( $found );
	}

	/**
	 * The SKU a change writes, as the save path stores it, for the uniqueness
	 * pass; null when it writes none or clears it.
	 *
	 * @param array<string, mixed> $changes The payload.
	 * @return string|null
	 */
	private static function sku_key( array $changes ): ?string {
		if ( ! array_key_exists( 'sku', $changes ) || ! is_scalar( $changes['sku'] ) ) {
			return null;
		}
		$sku = sanitize_text_field( (string) $changes['sku'] );
		return '' === $sku ? null : mb_substr( $sku, 0, 191 );
	}

	/**
	 * The GTIN a change writes, normalised as the save path stores it; null
	 * when it writes none, or an empty() one (which WooCommerce does not check).
	 *
	 * @param array<string, mixed> $changes The payload.
	 * @return string|null
	 */
	private static function gtin_key( array $changes ): ?string {
		if ( ! array_key_exists( 'global_unique_id', $changes ) ) {
			return null;
		}
		$gtin = Product_Service::normalize_gtin( $changes['global_unique_id'] );
		return empty( $gtin ) ? null : mb_substr( $gtin, 0, 191 );
	}

	private function start_capture(): void {
		$this->captured = [];
		add_filter( 'wcabe_g2_format_product', [ $this, 'capture_formatted_product' ], PHP_INT_MAX, 2 );
		add_filter( 'wcabe_g2_format_variation', [ $this, 'capture_formatted_product' ], PHP_INT_MAX, 2 );
	}

	private function stop_capture(): void {
		remove_filter( 'wcabe_g2_format_product', [ $this, 'capture_formatted_product' ], PHP_INT_MAX );
		remove_filter( 'wcabe_g2_format_variation', [ $this, 'capture_formatted_product' ], PHP_INT_MAX );
		$this->captured = [];
	}

	/**
	 * @param mixed $value Value.
	 * @return mixed Associative arrays key-sorted at every depth.
	 */
	private static function canonicalize( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		$is_list = array_keys( $value ) === range( 0, count( $value ) - 1 );
		if ( ! $is_list ) {
			ksort( $value, SORT_STRING );
		}
		foreach ( $value as $key => $item ) {
			$value[ $key ] = self::canonicalize( $item );
		}
		return $value;
	}

	/**
	 * @param mixed $value Value.
	 * @return string JSON.
	 * @throws \RuntimeException When the value cannot be encoded.
	 */
	private static function encode( $value ): string {
		$json = wp_json_encode( $value );
		if ( false === $json ) {
			throw new \RuntimeException( 'A bulk job value could not be encoded.' );
		}
		return $json;
	}

	/**
	 * @param string $json JSON.
	 * @return array Decoded array, or [] when it is not one.
	 */
	private static function decode( string $json ): array {
		$value = json_decode( $json, true );
		return is_array( $value ) ? $value : [];
	}

	/**
	 * @param string $field   Field.
	 * @param string $message Message.
	 * @return array{field: string, message: string}
	 */
	private static function message( string $field, string $message ): array {
		return [
			'field'   => $field,
			'message' => $message,
		];
	}

	/**
	 * @param \WC_Product|false|null $product Product.
	 * @return string The name the grid shows.
	 */
	private static function display_name( $product ): string {
		if ( $product instanceof \WC_Product_Variation ) {
			return Product_Helper::variation_display_name( $product );
		}
		return $product instanceof \WC_Product ? $product->get_name() : '';
	}

	/**
	 * @param mixed $datetime A UTC DATETIME, or null.
	 * @return string|null ISO 8601 in UTC.
	 */
	private static function iso_datetime( $datetime ): ?string {
		return is_string( $datetime ) && '' !== $datetime ? str_replace( ' ', 'T', $datetime ) . 'Z' : null;
	}

	/**
	 * @return array<string, int>
	 */
	private static function empty_totals(): array {
		// The #453 keys (TOTAL_SALE_DROP / TOTAL_SALE_DROPPED) appear only once counted.
		return [
			'scanned'             => 0,
			self::STATE_CHANGE    => 0,
			self::STATE_UNCHANGED => 0,
			self::STATE_SKIPPED   => 0,
			self::STATE_INVALID   => 0,
			self::STATE_APPLIED   => 0,
			self::STATE_DRIFTED   => 0,
			self::STATE_FAILED    => 0,
		];
	}

	private static function forbidden(): \WP_Error {
		return new \WP_Error(
			'wcabe_g2_bulk_job_forbidden',
			__( 'Only the user who created this bulk job can run it.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
			[ 'status' => 403 ]
		);
	}

	private static function expired(): \WP_Error {
		return new \WP_Error(
			'wcabe_g2_bulk_job_expired',
			__( 'This preview expired. Run it again.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
			[ 'status' => 409 ]
		);
	}

	private static function lock_busy(): \WP_Error {
		return new \WP_Error(
			'wcabe_g2_bulk_job_lock_busy',
			__( 'Another bulk edit is starting. Try again in a moment.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
			[ 'status' => 409 ]
		);
	}

	private static function not_found(): \WP_Error {
		return new \WP_Error(
			'wcabe_g2_bulk_job_not_found',
			__( 'Bulk job not found.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
			[ 'status' => 404 ]
		);
	}

	/**
	 * @param int $count Rows the job would cover (at least).
	 * @param int $cap   The cap.
	 */
	private static function too_large( int $count, int $cap ): \WP_Error {
		return new \WP_Error(
			'wcabe_g2_bulk_job_too_large',
			sprintf(
				/* translators: %s: the most products and variations one bulk edit may cover */
				__( 'This bulk edit covers more than %s products and variations. Narrow the filters and try again.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				number_format_i18n( $cap )
			),
			[
				'status' => 400,
				'count'  => $count,
				'cap'    => $cap,
			]
		);
	}

	private static function storage_error( \RuntimeException $e ): \WP_Error {
		return new \WP_Error(
			'wcabe_g2_bulk_jobs_unavailable',
			__( 'The bulk job could not be stored.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
			[
				'status' => 500,
				'detail' => $e->getMessage(),
			]
		);
	}
}
