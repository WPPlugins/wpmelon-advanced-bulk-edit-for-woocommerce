<?php
/**
 * `wpmelon-bulk-edit/find-products` (#438, design §6.4): how many products
 * match, and what a few of them look like, without pulling the catalogue
 * through the agent's context.
 *
 * Filters go through Agent_Filter_Input (B1); products come from the grid's
 * own page build (Product_Service::get_products()), its count mode and its
 * variation count. No query of its own.
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\Abilities;

use WCABE_G2\Helpers\Product_Helper;
use WCABE_G2\REST\Products_Controller;
use WCABE_G2\Services\Filter_Match_Exception;
use WCABE_G2\Services\Page_Too_Large_Exception;
use WCABE_G2\Services\Product_Service;
use WCABE_G2\Services\Query_Failed_Exception;
use WCABE_G2\Services\Query_Timeout_Exception;

defined( 'ABSPATH' ) || exit;

class Find_Products_Ability {

	public const SLUG = 'find-products';

	public const SAMPLE_MAX     = 20;
	public const SAMPLE_DEFAULT = 10;
	public const IDS_MAX        = 1000;
	public const FIELDS_MAX     = 15;

	/** Every sample row carries these. */
	private const BASE_FIELDS = [ 'id', 'parent_id', 'type', 'status', 'name', 'sku' ];

	/**
	 * @return array<string, mixed>
	 */
	public static function input_schema(): array {
		return [
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => [
				'filters'            => [
					'type'        => 'object',
					'description' => 'Filters as describe-fields lists them, in their wire shape: a list filter is one comma-separated string, e.g. {"category": "12,15", "stock_status": "instock"}.',
				],
				'product_ids'        => [
					'type'        => 'array',
					'maxItems'    => self::IDS_MAX,
					'items'       => [
						'type'    => 'integer',
						'minimum' => 1,
					],
					'description' => 'Specific product or variation IDs instead of filters; each is one row (include_variations and the sort do not apply). count.products is then the number of IDs accepted; the sample shows the ones that exist.',
				],
				'include_variations' => [
					'type'        => 'boolean',
					'default'     => false,
					'description' => 'Also count and list the variations under each variable product.',
				],
				'orderby'            => [
					'type'        => 'string',
					'default'     => 'id',
					'description' => 'Sort column, from describe-fields sort.orderby.',
				],
				'sort_dir'           => [
					'type'    => 'string',
					'enum'    => [ 'asc', 'desc' ],
					'default' => 'desc',
				],
				'sample_size'        => [
					'type'        => 'integer',
					'minimum'     => 0,
					'maximum'     => self::SAMPLE_MAX,
					'default'     => self::SAMPLE_DEFAULT,
					'description' => 'How many matching rows to return (0 for the count only).',
				],
				'fields'             => [
					'type'        => 'array',
					'maxItems'    => self::FIELDS_MAX,
					'items'       => [ 'type' => 'string' ],
					'description' => 'Extra columns per row, from describe-fields readable_fields.',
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
				'status'          => [ 'type' => 'string' ],
				'count'           => [
					'type'       => 'object',
					'properties' => [
						'products'               => [ 'type' => 'integer' ],
						'variations'             => [ 'type' => [ 'integer', 'null' ] ],
						'variations_approximate' => [ 'type' => 'boolean' ],
					],
				],
				'sample'          => [ 'type' => 'array', 'items' => [ 'type' => 'object' ] ],
				'filters_applied' => [ 'type' => 'object' ],
				'language'        => [ 'type' => [ 'string', 'null' ] ],
				'next_step'       => [ 'type' => 'string' ],
				'problems'        => [ 'type' => 'array', 'items' => [ 'type' => 'object' ] ],
			],
		];
	}

	/**
	 * @param mixed                $input   The ability input.
	 * @param Product_Service|null $service A test seam.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function execute( $input, ?Product_Service $service = null ) {
		$input              = is_array( $input ) ? $input : [];
		$include_variations = ! empty( $input['include_variations'] );
		$orderby            = isset( $input['orderby'] ) ? (string) $input['orderby'] : 'id';
		$sort_dir           = 'asc' === ( $input['sort_dir'] ?? 'desc' ) ? 'asc' : 'desc';
		$sample_size        = max( 0, min( self::SAMPLE_MAX, (int) ( $input['sample_size'] ?? self::SAMPLE_DEFAULT ) ) );
		$fields             = array_values( array_unique( array_map( 'strval', is_array( $input['fields'] ?? null ) ? $input['fields'] : [] ) ) );
		$has_filters        = is_array( $input['filters'] ?? null ) && [] !== $input['filters'];
		$has_ids            = isset( $input['product_ids'] );

		$problems = [];
		if ( $has_filters && $has_ids ) {
			$problems[] = self::problem( 'product_ids', __( 'Send either filters or product_ids, not both.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ) );
		}
		$orderby_problem = Agent_Filter_Input::orderby_problem( $orderby );
		if ( null !== $orderby_problem ) {
			$problems[] = self::problem( 'orderby', $orderby_problem );
		}
		$readable = array_column( Describe_Fields_Ability::readable_fields(), 'id' );
		foreach ( $fields as $field ) {
			if ( ! in_array( $field, $readable, true ) ) {
				/* translators: %s: column name */
				$problems[] = self::problem( 'fields', sprintf( __( 'Unknown column "%s". describe-fields lists them under readable_fields.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), $field ) );
			}
		}

		$filters = [];
		if ( ! $has_ids ) {
			$built    = Agent_Filter_Input::to_filters( $has_filters ? $input['filters'] : [] );
			$problems = array_merge( $problems, $built['problems'] );
			$filters  = $built['filters'];
		}
		$ids = $has_ids ? Product_Helper::normalize_product_ids( is_array( $input['product_ids'] ) ? $input['product_ids'] : [] ) : [];
		if ( $has_ids && empty( $ids ) ) {
			// Never widened to the filters: with none, that is the whole catalogue.
			$problems[] = self::problem( 'product_ids', __( 'None of the product IDs is valid.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ) );
		}

		if ( ! empty( $problems ) ) {
			return [
				'status'   => 'needs_changes',
				'problems' => $problems,
			];
		}

		$service = $service ?? new Product_Service();
		try {
			if ( $has_ids ) {
				// As a bulk job's ids scope: each id is one row (a product or a
				// variation). Only the sample is formatted.
				$rows  = $sample_size > 0 ? $service->get_products_by_ids( array_slice( $ids, 0, $sample_size ), $sample_size ) : [];
				$count = [
					'products'               => count( $ids ),
					'variations'             => null,
					'variations_approximate' => false,
				];
			} else {
				$count = [
					'products'               => 0,
					'variations'             => null,
					'variations_approximate' => false,
				];
				$rows  = [];
				if ( $sample_size > 0 ) {
					$page              = $service->get_products( 1, $sample_size, $include_variations, $filters, $orderby, $sort_dir );
					$rows              = is_array( $page['products'] ?? null ) ? $page['products'] : [];
					$count['products'] = (int) ( $page['total'] ?? 0 );
				} else {
					// The same include_variations as the sample path: it decides which
					// parents match (a parent surfaces through a matching variation).
					$counted = $service->count_products( $filters, $include_variations, Product_Service::products_query_timeout_ms( 'page' ) );
					if ( null === ( $counted['count'] ?? null ) || ! empty( $counted['error'] ) ) {
						return self::count_error( (string) ( $counted['error'] ?? 'failed' ) );
					}
					$count['products'] = (int) $counted['count'];
				}
				if ( $include_variations ) {
					$variations = $service->get_variation_count( $filters );
					if ( null !== $variations ) {
						$count['variations']             = (int) $variations['variation_count'];
						$count['variations_approximate'] = ! empty( $variations['is_approximate'] );
					}
				}
			}
		} catch ( Page_Too_Large_Exception | Filter_Match_Exception | Query_Timeout_Exception | Query_Failed_Exception $e ) {
			throw $e; // Agent_Request maps these.
		} catch ( \RuntimeException $e ) {
			// The products query lost its filters (another plugin altered it).
			return Agent_Request::without_detail( Products_Controller::query_error( $e ) );
		}

		$sample = [];
		foreach ( array_slice( $rows, 0, $sample_size ) as $row ) {
			if ( is_array( $row ) ) {
				$sample[] = self::project( $row, $fields );
			}
		}

		Agent_Request::note(
			[
				'counts' => [
					'matching'   => $count['products'],
					'variations' => (int) $count['variations'],
				],
			]
		);

		return [
			'status'          => 'ok',
			'count'           => $count,
			'sample'          => $sample,
			'filters_applied' => Agent_Output::map( $filters ),
			'language'        => Agent_Output::language(),
			'next_step'       => Agent_Editing::edit_pointer(
				self::SLUG,
				$has_ids
					? __( 'To change these products, call preview-edit with the same product_ids.', 'wpmelon-advanced-bulk-edit-for-woocommerce' )
					: __( 'To change these products, call preview-edit with the same filters and include_variations.', 'wpmelon-advanced-bulk-edit-for-woocommerce' )
			),
		];
	}

	/**
	 * One row with the base columns and the requested ones, cut for the agent.
	 *
	 * @param array<string, mixed> $row    A formatted product or variation row.
	 * @param string[]             $fields Requested columns.
	 * @return array<string, mixed>
	 */
	private static function project( array $row, array $fields ): array {
		$out = [];
		foreach ( array_merge( self::BASE_FIELDS, $fields ) as $field ) {
			if ( 'parent_id' === $field ) {
				$out['parent_id'] = (int) ( $row['parent_id'] ?? 0 );
				continue;
			}
			$out[ $field ] = Agent_Output::cut( $row[ $field ] ?? null );
		}
		return $out;
	}

	/**
	 * @param string $error count_products()'s error: 'timeout' or 'failed'.
	 * @return \WP_Error
	 */
	private static function count_error( string $error ): \WP_Error {
		if ( 'timeout' === $error ) {
			return new \WP_Error(
				'wcabe_g2_query_timeout',
				__( 'Counting the matching products took too long. Narrow the filters and try again.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				[ 'status' => 400 ]
			);
		}
		return new \WP_Error(
			'wcabe_g2_query_failed',
			__( 'The database could not count the matching products. Please try again.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
			[ 'status' => 500 ]
		);
	}

	/**
	 * @param string $key     Input key.
	 * @param string $message Plain words.
	 * @return array{key: string, message: string}
	 */
	private static function problem( string $key, string $message ): array {
		return [
			'key'     => $key,
			'message' => $message,
		];
	}
}
