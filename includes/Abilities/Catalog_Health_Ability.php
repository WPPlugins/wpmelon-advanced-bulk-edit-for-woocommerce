<?php
/**
 * `wpmelon-bulk-edit/get-catalog-health` (#438, design §6.5): the catalog
 * score and the problems that weigh most, read from the stored scan.
 *
 * Read only, like the Dashboard widget (CLAUDE.md rule 18): it never counts a
 * check (a scan is up to 20 s per check) and writes nothing. The ranking is
 * the widget's (Catalog_Health_Widget_Handler::top_problems()), the payload the
 * screen's (Health_Controller::payload()).
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\Abilities;

use WCABE_G2\Admin;
use WCABE_G2\Handlers\Catalog_Health_Widget_Handler;
use WCABE_G2\REST\Health_Controller;

defined( 'ABSPATH' ) || exit;

class Catalog_Health_Ability {

	public const SLUG = 'get-catalog-health';

	/** A stored result older than this is stale: HEALTH_STALE_MS in utils/health-screen.ts. */
	public const STALE_AFTER_SECONDS = DAY_IN_SECONDS;

	public const TOP_MAX     = 10;
	public const TOP_DEFAULT = 5;

	/**
	 * @return array<string, mixed>
	 */
	public static function input_schema(): array {
		return [
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => [
				'top'                => [
					'type'        => 'integer',
					'minimum'     => 1,
					'maximum'     => self::TOP_MAX,
					'default'     => self::TOP_DEFAULT,
					'description' => 'How many of the problems that weigh most on the score to list.',
				],
				'include_all_checks' => [
					'type'        => 'boolean',
					'default'     => false,
					'description' => 'Also list every check with its last result.',
				],
			],
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function output_schema(): array {
		return [
			'type'                 => 'object',
			'additionalProperties' => true,
			'properties'           => [
				'status'       => [ 'type' => 'string' ],
				'score'        => [
					'type'       => 'object',
					'properties' => [
						'value'      => [ 'type' => [ 'integer', 'null' ] ],
						'band'       => [ 'type' => [ 'string', 'null' ] ],
						'counted'    => [ 'type' => 'integer' ],
						'considered' => [ 'type' => 'integer' ],
						'capped'     => [ 'type' => 'boolean' ],
					],
				],
				'scores'       => [ 'type' => 'object' ],
				'scanned_at'   => [ 'type' => [ 'string', 'null' ] ],
				'stale'        => [ 'type' => 'boolean' ],
				'top_problems' => [ 'type' => 'array', 'items' => [ 'type' => 'object' ] ],
				'checks'       => [ 'type' => 'array', 'items' => [ 'type' => 'object' ] ],
				'screen_url'   => [ 'type' => 'string' ],
				'next_step'    => [ 'type' => 'string' ],
			],
		];
	}

	/**
	 * @param mixed $input The ability input.
	 * @param int   $now   Current Unix time (a test seam).
	 * @return array<string, mixed>
	 */
	public static function execute( $input, ?int $now = null ): array {
		$input   = is_array( $input ) ? $input : [];
		$top     = max( 1, min( self::TOP_MAX, (int) ( $input['top'] ?? self::TOP_DEFAULT ) ) );
		$now     = $now ?? time();
		$payload = Health_Controller::payload();
		$checks  = is_array( $payload['checks'] ?? null ) ? $payload['checks'] : [];
		$scanned = Catalog_Health_Widget_Handler::last_scanned( $checks );
		$score   = is_array( $payload['score'] ?? null ) ? $payload['score'] : [];

		$problems = array_map( [ self::class, 'problem' ], Catalog_Health_Widget_Handler::top_problems( $checks, $top ) );

		$result = [
			'status'       => 'ok',
			'score'        => [
				'value'      => isset( $score['score'] ) ? (int) $score['score'] : null,
				'band'       => isset( $score['band'] ) ? (string) $score['band'] : null,
				'counted'    => (int) ( $score['counted'] ?? 0 ),
				'considered' => (int) ( $score['considered'] ?? 0 ),
				'capped'     => ! empty( $score['capped'] ),
			],
			'scores'       => Agent_Output::map( is_array( $payload['scores'] ?? null ) ? $payload['scores'] : [] ),
			'scanned_at'   => Agent_Output::iso( $scanned ),
			'stale'        => self::is_stale( $scanned, $now ),
			'top_problems' => $problems,
			'screen_url'   => admin_url( 'admin.php?page=' . Admin::HEALTH_PAGE ),
			'next_step'    => self::next_step( $problems, null === $scanned || self::is_stale( $scanned, $now ) ),
		];

		if ( ! empty( $input['include_all_checks'] ) ) {
			$result['checks'] = array_map( [ self::class, 'check' ], $checks );
		}
		return $result;
	}

	/**
	 * Whether the last scan is missing or older than a day.
	 *
	 * @param int|null $scanned Oldest unmuted result time.
	 * @param int      $now     Now.
	 * @return bool
	 */
	public static function is_stale( ?int $scanned, int $now ): bool {
		return null === $scanned || $now - $scanned > self::STALE_AFTER_SECONDS;
	}

	/**
	 * A ranked problem for the agent.
	 *
	 * @param array<string, mixed> $check A check with its result and fix.
	 * @return array<string, mixed>
	 */
	private static function problem( array $check ): array {
		$result = is_array( $check['result'] ?? null ) ? $check['result'] : [];
		return [
			'check'              => (string) $check['id'],
			'label'              => (string) $check['label'],
			'severity'           => (string) $check['severity'],
			'count'              => (int) ( $result['count'] ?? 0 ),
			'variations'         => (int) ( $result['variations'] ?? 0 ),
			'population'         => (int) ( $result['population'] ?? 0 ),
			// What the scan counted (Health_Scan_Service): published products, with
			// the variations when the check covers them, as Show products applies it.
			'filters'            => [
				'health_check' => (string) $check['id'],
				'status'       => 'publish',
			],
			'include_variations' => 'products' !== ( $check['rows'] ?? 'products' ),
			'fix'                => is_array( $check['fix'] ?? null ) ? $check['fix'] : null,
		];
	}

	/**
	 * One check with its last result.
	 *
	 * @param array<string, mixed> $check A check with its result and fix.
	 * @return array<string, mixed>
	 */
	private static function check( array $check ): array {
		$result = is_array( $check['result'] ?? null ) ? $check['result'] : null;
		return [
			'check'    => (string) $check['id'],
			'label'    => (string) $check['label'],
			'severity' => (string) $check['severity'],
			'pack'     => (string) $check['pack'],
			'muted'    => ! empty( $check['muted'] ),
			'filters'            => [
				'health_check' => (string) $check['id'],
				'status'       => 'publish',
			],
			'include_variations' => 'products' !== ( $check['rows'] ?? 'products' ),
			'result'   => null === $result ? null : [
				'status'     => (string) ( $result['status'] ?? '' ),
				'count'      => isset( $result['count'] ) ? (int) $result['count'] : null,
				'variations' => isset( $result['variations'] ) ? (int) $result['variations'] : null,
				'population' => isset( $result['population'] ) ? (int) $result['population'] : null,
				'scanned_at' => Agent_Output::iso( isset( $result['scanned_at'] ) ? (int) $result['scanned_at'] : null ),
			],
			'fix'      => is_array( $check['fix'] ?? null ) ? $check['fix'] : null,
		];
	}

	/**
	 * @param array<int, array<string, mixed>> $problems The ranked problems.
	 * @param bool                             $stale    Whether the scan is missing or old.
	 * @return string
	 */
	private static function next_step( array $problems, bool $stale ): string {
		if ( $stale ) {
			return __( 'This result is more than a day old or the catalog was never checked. Ask the store owner to open Catalog Health so it counts again.', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
		}
		if ( empty( $problems ) ) {
			return __( 'No problems found in the last check.', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
		}
		return Agent_Editing::edit_pointer(
			self::SLUG,
			__( 'To fix one, call preview-edit with its filters, its include_variations and its fix operations. Fill in every row listed in input_required first.', 'wpmelon-advanced-bulk-edit-for-woocommerce' )
		);
	}
}
