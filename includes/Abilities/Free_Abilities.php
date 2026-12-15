<?php
/**
 * Free's three agent abilities (#438, design §6.3–6.5): describe-fields,
 * find-products and get-catalog-health. Read only; every call runs behind
 * Agent_Request (setting, capability, input cap, rate limit, call log).
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\Abilities;

defined( 'ABSPATH' ) || exit;

class Free_Abilities {

	/** MCP annotations of a read ability. */
	private const READ_ANNOTATIONS = [
		'readonly'    => true,
		'destructive' => false,
		'idempotent'  => true,
	];

	/**
	 * `wcabe_g2_register_abilities`.
	 *
	 * @param Abilities_Registrar $registrar The registrar.
	 */
	public static function register( Abilities_Registrar $registrar ): void {
		$registrar->register_ability(
			Describe_Fields_Ability::SLUG,
			[
				'label'            => __( 'Describe the product fields and filters', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'description'      => __( 'Lists the filters find-products takes (in their exact format), the product fields a bulk edit can change and how each value is written, the readable columns, the sort columns, the Catalog Health checks and the allowed values (categories, tags, attributes, statuses). Call it first. values_for lists one list (up to 200 values, or 100 matches with search).', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'input_schema'     => Describe_Fields_Ability::input_schema(),
				'output_schema'    => Describe_Fields_Ability::output_schema(),
				'execute_callback' => static fn( $input = null ) => self::run( Describe_Fields_Ability::SLUG, $input, [ Describe_Fields_Ability::class, 'execute' ] ),
				'meta'             => [ 'annotations' => self::READ_ANNOTATIONS ],
			]
		);

		$registrar->register_ability(
			Find_Products_Ability::SLUG,
			[
				'label'            => __( 'Find products', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'description'      => __( 'Counts the WooCommerce products that match filters (or a list of IDs) and returns a few of them. Use the filters exactly as describe-fields lists them. Problems with the input come back under problems, with nothing searched.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'input_schema'     => Find_Products_Ability::input_schema(),
				'output_schema'    => Find_Products_Ability::output_schema(),
				'execute_callback' => static fn( $input = null ) => self::run( Find_Products_Ability::SLUG, $input, [ Find_Products_Ability::class, 'execute' ] ),
				'meta'             => [ 'annotations' => self::READ_ANNOTATIONS ],
			]
		);

		$registrar->register_ability(
			Catalog_Health_Ability::SLUG,
			[
				'label'            => __( 'Get the catalog health', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'description'      => __( 'Returns the store\'s Catalog Health score and the problems that weigh most on it (products without an image, missing prices, …), each with its filter and its suggested fix, from the last check. Read only.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'input_schema'     => Catalog_Health_Ability::input_schema(),
				'output_schema'    => Catalog_Health_Ability::output_schema(),
				'execute_callback' => static fn( $input = null ) => self::run( Catalog_Health_Ability::SLUG, $input, [ Catalog_Health_Ability::class, 'execute' ] ),
				'meta'             => [ 'annotations' => self::READ_ANNOTATIONS ],
			]
		);
	}

	/**
	 * Run a read ability behind the guard.
	 *
	 * @param string   $slug     The ability's slug.
	 * @param mixed    $input    The input.
	 * @param callable $callback The ability's execute().
	 * @return mixed
	 */
	private static function run( string $slug, $input, callable $callback ) {
		return Agent_Request::run(
			$slug,
			[ 'bucket' => 'read' ],
			is_array( $input ) ? $input : [],
			static fn( array $input ) => $callback( $input )
		);
	}
}
