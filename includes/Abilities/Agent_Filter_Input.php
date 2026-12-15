<?php
/**
 * Agent filters in, the products query's filters out, nothing dropped (#437,
 * design §5.3).
 *
 * An agent sends the products route's own filter params in their wire shape
 * (`"category": "12,15"`, not a JSON array). They run the way
 * WP_REST_Server::dispatch() runs a request (defaults, validate callbacks,
 * sanitize callbacks) and are read by Products_Controller::build_filters(), the
 * one filter reader the grid, the export and bulk jobs use. On top of the
 * route, every way a filter could silently fall away is refused, because a
 * dropped filter widens what an edit touches:
 *
 * - an unknown name (a typo);
 * - a value of the wrong shape: the route's list args are strings sanitised by
 *   sanitize_text_field(), which turns an array into '', and build_filters()
 *   reads '' as "no filter";
 * - a value the reader drops or empties (`"stock_status": ","`, an
 *   `attribute_filter` slug without `pa_`, Cost of Goods bounds while the
 *   feature is off): found by rebuilding without the key ("leave one out");
 * - a part of a list the reader or the query would skip: a non-numeric id in
 *   `category`, `tag`, `attribute_filter` or `id_value`, an empty or unusable
 *   SKU / GTIN term, an attribute taxonomy that does not exist. With a negating
 *   operator (`not_in`, `not_contains`, `!=`) a skipped part widens the match;
 * - a mode or operator that changes nothing without the filter it modifies.
 *
 * The list checks know Free's list args by name (LIST_CHECKS). An extension's
 * list args report their own problems through `wcabe_g2_agent_filter_problems`.
 *
 * Problems come back as a list for a `needs_changes` answer; filters only
 * when there is none.
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\Abilities;

use WCABE_G2\REST\Products_Controller;
use WCABE_G2\Services\Product_Service;

defined( 'ABSPATH' ) || exit;

class Agent_Filter_Input {

	/** Arg names ending like this modify another filter instead of filtering. */
	private const MODIFIER_PATTERN = '/_(operator|mode|op)$/';

	/** Free's list args and how each part must read (list_problems()). */
	private const LIST_CHECKS = [
		'category'         => 'ids',
		'tag'              => 'ids',
		'id_value'         => 'id_expression',
		'search_sku'       => 'sku_terms',
		'search_gtin'      => 'gtin_terms',
		'attribute_filter' => 'id_bag',
	];

	/**
	 * The filter args an agent may send: the products route's, after
	 * `wcabe_g2_agent_filter_params` (Pro removes its `lang` arg, B3).
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function accepted_args(): array {
		/**
		 * Filter the products-route filter args agents may send (#437). Remove an
		 * arg that is not a filter for an agent.
		 *
		 * @param array<string, array<string, mixed>> $args Products_Controller::get_filter_params().
		 */
		$args = apply_filters( 'wcabe_g2_agent_filter_params', ( new Products_Controller() )->get_filter_params() );
		return is_array( $args ) ? $args : [];
	}

	/**
	 * Turn an agent's filter params into the products query's filters.
	 *
	 * @param array<string, mixed> $raw The agent's `filters` object.
	 * @return array{filters: array<string, mixed>, problems: list<array{key: string, message: string}>}
	 */
	public static function to_filters( array $raw ): array {
		$args     = self::accepted_args();
		$problems = [];
		$params   = [];

		foreach ( $raw as $key => $value ) {
			$key = (string) $key;
			if ( ! isset( $args[ $key ] ) || ! is_array( $args[ $key ] ) ) {
				$problems[] = self::problem(
					$key,
					/* translators: %s: filter name */
					sprintf( __( 'Unknown filter "%s". Call describe-fields for the filters you can use.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), $key )
				);
				continue;
			}
			if ( self::is_blank( $value ) ) {
				continue;
			}
			$shaped = self::shape( $key, $value, $args[ $key ] );
			if ( is_wp_error( $shaped ) ) {
				$problems[] = self::problem( $key, $shaped->get_error_message() );
				continue;
			}
			$params[ $key ] = $shaped;
		}

		if ( empty( $problems ) ) {
			$problems = array_merge( self::list_problems( $params ), self::title_operator_problems( $params ) );
		}
		if ( ! empty( $problems ) ) {
			return self::result( [], $problems );
		}

		$built = self::build( $params, $args );
		if ( is_wp_error( $built ) ) {
			return self::result( [], self::route_problems( $built ) );
		}

		$problems = array_merge(
			self::modifier_problems( $params, $args, $built ),
			self::no_effect_problems( $params, $args, $built ),
			self::attribute_problems( $built['filters'] )
		);

		/**
		 * Filter the problems with an agent's filters (#437): an extension reports
		 * entries it would drop later, after build_filters() (Pro: custom-meta keys
		 * that are not enabled fields, B3).
		 *
		 * @param list<array{key: string, message: string}> $problems Empty.
		 * @param array<string, mixed>                       $filters  The built filters.
		 * @param array<string, mixed>                       $raw      The agent's input.
		 */
		$extra = apply_filters( 'wcabe_g2_agent_filter_problems', [], $built['filters'], $raw );
		if ( is_array( $extra ) ) {
			foreach ( $extra as $item ) {
				if ( is_array( $item ) && isset( $item['key'], $item['message'] ) ) {
					$problems[] = self::problem( (string) $item['key'], (string) $item['message'] );
				}
			}
		}

		return empty( $problems ) ? self::result( $built['filters'], [] ) : self::result( [], $problems );
	}

	/**
	 * A problem when `orderby` is not a column the grid can sort by.
	 *
	 * @param string $orderby The requested sort column.
	 * @return string|null
	 */
	public static function orderby_problem( string $orderby ): ?string {
		if ( in_array( $orderby, Product_Service::get_sortable_columns(), true ) ) {
			return null;
		}
		/* translators: %s: column name */
		return sprintf( __( '"%s" is not a column you can sort by. Call describe-fields for the list.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), $orderby );
	}

	/**
	 * Check one value's JSON shape against its arg, casting numbers for text args.
	 *
	 * @param string               $key   The arg name.
	 * @param mixed                $value The agent's value (not blank).
	 * @param array<string, mixed> $arg   The arg's schema.
	 * @return mixed|\WP_Error The value to send, or the problem.
	 */
	private static function shape( string $key, $value, array $arg ) {
		$type = $arg['type'] ?? null;

		if ( 'string' === $type ) {
			$value = self::as_text( $value );
			if ( null === $value ) {
				return new \WP_Error(
					'wcabe_g2_agent_filter_shape',
					/* translators: %s: filter name */
					sprintf( __( '"%s" takes text. For several values send one comma-separated string, e.g. "12,15", not a list.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), $key )
				);
			}
		} elseif ( 'object' === $type ) {
			// array_keys() === range() rather than array_is_list(): PHP 8.0 floor.
			if ( ! is_array( $value ) || array_keys( $value ) === range( 0, count( $value ) - 1 ) ) {
				return new \WP_Error(
					'wcabe_g2_agent_filter_shape',
					/* translators: %s: filter name */
					sprintf( __( '"%s" takes an object of names and values, e.g. {"pa_color": "12,15"}.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), $key )
				);
			}
			$inner = is_array( $arg['additionalProperties'] ?? null ) ? ( $arg['additionalProperties']['type'] ?? null ) : null;
			if ( 'string' === $inner ) {
				foreach ( $value as $sub => $sub_value ) {
					$text = self::as_text( $sub_value );
					if ( null === $text ) {
						return new \WP_Error(
							'wcabe_g2_agent_filter_shape',
							/* translators: 1: filter name, 2: entry name */
							sprintf( __( '"%1$s.%2$s" takes text. For several values send one comma-separated string, not a list.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), $key, (string) $sub )
						);
					}
					$value[ $sub ] = $text;
				}
			}
		}

		$valid = rest_validate_value_from_schema( $value, $arg, $key );
		if ( is_wp_error( $valid ) ) {
			return new \WP_Error( 'wcabe_g2_agent_filter_invalid', $valid->get_error_message() );
		}
		return $value;
	}

	/**
	 * Text, or a number as text; null for anything else.
	 *
	 * @param mixed $value Value.
	 * @return string|null
	 */
	private static function as_text( $value ): ?string {
		if ( is_string( $value ) ) {
			return $value;
		}
		if ( is_int( $value ) || is_float( $value ) ) {
			return (string) $value;
		}
		return null;
	}

	/**
	 * Every part of a list arg must be one the reader and the query use: a
	 * skipped part narrows an inclusion, but widens a `not_in`, `not_contains`
	 * or `!=` match.
	 *
	 * @param array<string, mixed> $params The shaped params.
	 * @return list<array{key: string, message: string}>
	 */
	private static function list_problems( array $params ): array {
		$problems = [];
		foreach ( self::LIST_CHECKS as $key => $kind ) {
			if ( ! isset( $params[ $key ] ) ) {
				continue;
			}
			if ( 'id_bag' === $kind ) {
				foreach ( (array) $params[ $key ] as $sub => $value ) {
					if ( null !== self::list_value_problem( 'ids', (string) $value ) ) {
						$problems[] = self::problem( $key . '.' . $sub, self::list_message( $key . '.' . $sub, 'ids' ) );
					}
				}
				continue;
			}
			if ( 'id_expression' === $kind && in_array( $params['id_operator'] ?? '', [ '>', '<', '>=', '<=' ], true ) ) {
				$kind = 'id_single'; // A comparison takes one id (Product_Service: absint()).
			}
			$kind_problem = self::list_value_problem( $kind, (string) $params[ $key ] );
			if ( null !== $kind_problem ) {
				$problems[] = self::problem( $key, self::list_message( $key, $kind_problem ) );
			}
		}
		return $problems;
	}

	/**
	 * Which rule a list value breaks, if any.
	 *
	 * @param string $kind  'ids', 'id_single', 'id_expression', 'sku_terms' or 'gtin_terms'.
	 * @param string $value The comma-separated value.
	 * @return string|null The kind of problem: the list kind, 'empty' or 'too_many'.
	 */
	private static function list_value_problem( string $kind, string $value ): ?string {
		$parts = array_values(
			array_filter(
				array_map( 'trim', explode( ',', $value ) ),
				static fn( string $part ): bool => '' !== $part
			)
		);
		if ( empty( $parts ) ) {
			return 'empty';
		}
		if ( ( 'sku_terms' === $kind || 'gtin_terms' === $kind ) && count( $parts ) > Product_Service::SKU_SEARCH_MAX_TOKENS ) {
			return 'too_many';
		}
		if ( 'id_single' === $kind ) {
			return 1 === count( $parts ) && 1 === preg_match( '/^\d+$/', $parts[0] ) && absint( $parts[0] ) > 0 ? null : $kind;
		}
		foreach ( $parts as $part ) {
			$ok = true;
			switch ( $kind ) {
				case 'ids':
					$ok = 1 === preg_match( '/^\d+$/', $part ) && absint( $part ) > 0;
					break;
				case 'id_expression':
					// Product_Service::parse_id_expression(): an id, or a range of two ids.
					$ok = ( 1 === preg_match( '/^\d+$/', $part ) && absint( $part ) > 0 )
						|| ( 1 === preg_match( '/^(\d+)\s*-\s*(\d+)$/', $part, $m ) && absint( $m[1] ) > 0 && absint( $m[2] ) > 0 );
					break;
				case 'sku_terms':
					$ok = '' !== sanitize_text_field( $part );
					break;
				case 'gtin_terms':
					$ok = '' !== Product_Service::normalize_gtin( sanitize_text_field( $part ) );
					break;
			}
			if ( ! $ok ) {
				return $kind;
			}
		}
		return null;
	}

	/**
	 * @param string $key  The filter.
	 * @param string $kind list_value_problem()'s answer.
	 * @return string
	 */
	private static function list_message( string $key, string $kind ): string {
		switch ( $kind ) {
			case 'empty':
				/* translators: %s: filter name */
				return sprintf( __( '"%s" has no value the search can use.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), $key );
			case 'too_many':
				/* translators: 1: filter name, 2: the most values allowed */
				return sprintf( __( '"%1$s" takes at most %2$d values.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), $key, Product_Service::SKU_SEARCH_MAX_TOKENS );
			case 'ids':
				/* translators: %s: filter name */
				return sprintf( __( '"%s" takes IDs (whole numbers), comma-separated, e.g. "12,15". Call describe-fields for the IDs.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), $key );
			case 'id_expression':
				/* translators: %s: filter name */
				return sprintf( __( '"%s" takes product IDs or ranges, comma-separated, e.g. "10,20-30".', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), $key );
			case 'id_single':
				/* translators: %s: filter name */
				return sprintf( __( '"%s" takes one product ID with >, <, >= or <=.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), $key );
			default:
				/* translators: %s: filter name */
				return sprintf( __( '"%s" has a value the search can\'t use. Remove empty or unusable parts.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), $key );
		}
	}

	/**
	 * The title operator must be a known name (the reader turns an unknown one
	 * into "contains").
	 *
	 * @param array<string, mixed> $params The shaped params.
	 * @return list<array{key: string, message: string}>
	 */
	private static function title_operator_problems( array $params ): array {
		if ( isset( $params['search_name_operator'] ) && is_string( $params['search_name_operator'] ) && Product_Service::normalize_title_operator( $params['search_name_operator'] ) !== $params['search_name_operator'] ) {
			return [
				self::problem(
					'search_name_operator',
					/* translators: %s: operator name */
					sprintf( __( 'Unknown title match "%s". Call describe-fields for the ones you can use.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), $params['search_name_operator'] )
				),
			];
		}
		return [];
	}

	/**
	 * A mode or operator that changes nothing without the filter it modifies is
	 * refused (`category_operator` alone); one that filters on its own is fine
	 * (`product_url_operator: is_empty`).
	 *
	 * @param array<string, mixed>                $params The shaped params.
	 * @param array<string, array<string, mixed>> $args   The accepted args.
	 * @param array{filters: array<string, mixed>, sanitized: array<string, mixed>} $built build()'s result.
	 * @return list<array{key: string, message: string}>
	 */
	private static function modifier_problems( array $params, array $args, array $built ): array {
		$problems = [];
		$filters  = self::without_empty( $built['filters'] );
		foreach ( $params as $key => $value ) {
			if ( 1 !== preg_match( self::MODIFIER_PATTERN, $key ) || self::equals_default( $value, $args[ $key ] ) ) {
				continue;
			}
			$base = self::modifier_base( $key, $args );
			if ( null === $base || isset( $params[ $base ] ) ) {
				continue;
			}
			$without = $params;
			unset( $without[ $key ] );
			if ( self::same_filters( $without, $args, $filters ) ) {
				$problems[] = self::problem(
					$key,
					/* translators: 1: modifier name, 2: filter name */
					sprintf( __( '"%1$s" only works together with "%2$s".', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), $key, $base )
				);
			}
		}
		return $problems;
	}

	/**
	 * An attribute taxonomy that does not exist is skipped by the query.
	 *
	 * @param array<string, mixed> $filters The built filters.
	 * @return list<array{key: string, message: string}>
	 */
	private static function attribute_problems( array $filters ): array {
		$problems = [];
		foreach ( array_keys( is_array( $filters['attribute_filter'] ?? null ) ? $filters['attribute_filter'] : [] ) as $taxonomy ) {
			if ( ! taxonomy_exists( (string) $taxonomy ) ) {
				$problems[] = self::problem(
					'attribute_filter.' . $taxonomy,
					/* translators: %s: attribute taxonomy */
					sprintf( __( 'There is no attribute "%s" in this store. Call describe-fields for the attributes.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), (string) $taxonomy )
				);
			}
		}
		return $problems;
	}

	/**
	 * The filter a modifier arg modifies: `category_operator` → `category`,
	 * `id_operator` → `id_value`, `custom_meta_filter_op` → `custom_meta_filter`.
	 *
	 * @param string                              $key  The modifier's name.
	 * @param array<string, array<string, mixed>> $args The accepted args.
	 * @return string|null
	 */
	private static function modifier_base( string $key, array $args ): ?string {
		$stem = (string) preg_replace( self::MODIFIER_PATTERN, '', $key );
		foreach ( [ $stem, $stem . '_value' ] as $candidate ) {
			if ( isset( $args[ $candidate ] ) ) {
				return $candidate;
			}
		}
		return null;
	}

	/**
	 * Build the filters as the route would.
	 *
	 * @param array<string, mixed>                $params The shaped params.
	 * @param array<string, array<string, mixed>> $args   The accepted args.
	 * @return array{filters: array<string, mixed>, sanitized: array<string, mixed>}|\WP_Error
	 */
	private static function build( array $params, array $args ) {
		$request = new \WP_REST_Request( 'GET', '/wcabe/g2/products' );
		$request->set_query_params( $params );
		$request->set_attributes( [ 'args' => $args ] );

		$defaults = [];
		foreach ( $args as $name => $arg ) {
			if ( is_array( $arg ) && array_key_exists( 'default', $arg ) ) {
				$defaults[ $name ] = $arg['default'];
			}
		}
		$request->set_default_params( $defaults );

		$valid = $request->has_valid_params();
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}
		$sanitized = $request->sanitize_params();
		if ( is_wp_error( $sanitized ) ) {
			return $sanitized;
		}

		$values = [];
		foreach ( array_keys( $params ) as $name ) {
			$values[ $name ] = $request->get_param( $name );
		}

		return [
			'filters'   => Products_Controller::build_filters( $request ),
			'sanitized' => $values,
		];
	}

	/**
	 * Find what had no effect: rebuild without each key (and each entry of an
	 * object arg) and compare, empty entries counting as absent.
	 *
	 * @param array<string, mixed>                $params The shaped params.
	 * @param array<string, array<string, mixed>> $args   The accepted args.
	 * @param array{filters: array<string, mixed>, sanitized: array<string, mixed>} $built build()'s result.
	 * @return list<array{key: string, message: string}>
	 */
	private static function no_effect_problems( array $params, array $args, array $built ): array {
		$problems = [];
		$filters  = self::without_empty( $built['filters'] );

		foreach ( $params as $key => $value ) {
			if ( self::equals_default( $value, $args[ $key ] ) || 1 === preg_match( self::MODIFIER_PATTERN, $key ) ) {
				// A default changes nothing on purpose; a modifier with its filter is
				// checked through that filter (modifier_problems() did the rest).
				continue;
			}

			if ( 'object' === ( $args[ $key ]['type'] ?? null ) && is_array( $value ) ) {
				foreach ( array_keys( $value ) as $sub ) {
					$without = $params;
					unset( $without[ $key ][ $sub ] );
					if ( empty( $without[ $key ] ) ) {
						unset( $without[ $key ] );
					}
					if ( self::same_filters( $without, $args, $filters ) ) {
						$problems[] = self::no_effect( $key . '.' . $sub );
					}
				}
				continue;
			}

			$sanitized = $built['sanitized'][ $key ] ?? null;
			if ( array_key_exists( $key, $filters ) && $filters[ $key ] === $sanitized ) {
				continue; // Survived as sent.
			}

			$without = $params;
			unset( $without[ $key ] );
			if ( self::same_filters( $without, $args, $filters ) ) {
				$problems[] = self::no_effect( $key );
			}
		}
		return $problems;
	}

	/**
	 * Whether the params build the same (non-empty) filters.
	 *
	 * @param array<string, mixed>                $params  Params.
	 * @param array<string, array<string, mixed>> $args    The accepted args.
	 * @param array<string, mixed>                $filters The full build, empty entries removed.
	 * @return bool
	 */
	private static function same_filters( array $params, array $args, array $filters ): bool {
		$other = self::build( $params, $args );
		return ! is_wp_error( $other ) && self::without_empty( $other['filters'] ) == $filters; // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- order-insensitive array compare.
	}

	/**
	 * The filters without '', [] and null entries, which the query ignores.
	 *
	 * @param array<string, mixed> $filters Filters.
	 * @return array<string, mixed>
	 */
	private static function without_empty( array $filters ): array {
		return array_filter(
			$filters,
			static function ( $value ): bool {
				return ! self::is_blank( $value );
			}
		);
	}

	/**
	 * @param mixed $value Value.
	 * @return bool
	 */
	private static function is_blank( $value ): bool {
		return null === $value || [] === $value || ( is_string( $value ) && '' === trim( $value ) );
	}

	/**
	 * @param mixed                $value The shaped value.
	 * @param array<string, mixed> $arg   The arg.
	 * @return bool
	 */
	private static function equals_default( $value, array $arg ): bool {
		return array_key_exists( 'default', $arg ) && $value === $arg['default'];
	}

	/**
	 * @param \WP_Error $error has_valid_params() / sanitize_params()'s error.
	 * @return list<array{key: string, message: string}>
	 */
	private static function route_problems( \WP_Error $error ): array {
		$data     = $error->get_error_data();
		$problems = [];
		if ( is_array( $data ) && is_array( $data['params'] ?? null ) ) {
			foreach ( $data['params'] as $key => $message ) {
				$problems[] = self::problem( (string) $key, wp_strip_all_tags( (string) $message ) );
			}
		}
		return empty( $problems ) ? [ self::problem( '', wp_strip_all_tags( $error->get_error_message() ) ) ] : $problems;
	}

	/**
	 * @param string $key The filter.
	 * @return array{key: string, message: string}
	 */
	private static function no_effect( string $key ): array {
		return self::problem(
			$key,
			/* translators: %s: filter name */
			sprintf( __( '"%s" had no effect, so it was not used: check its value against describe-fields. Nothing was searched or changed.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), $key )
		);
	}

	/**
	 * @param string $key     The filter.
	 * @param string $message Plain words.
	 * @return array{key: string, message: string}
	 */
	private static function problem( string $key, string $message ): array {
		return [
			'key'     => $key,
			'message' => $message,
		];
	}

	/**
	 * @param array<string, mixed>                       $filters  Filters.
	 * @param list<array{key: string, message: string}> $problems Problems.
	 * @return array{filters: array<string, mixed>, problems: list<array{key: string, message: string}>}
	 */
	private static function result( array $filters, array $problems ): array {
		return [
			'filters'  => $filters,
			'problems' => array_values( $problems ),
		];
	}
}
