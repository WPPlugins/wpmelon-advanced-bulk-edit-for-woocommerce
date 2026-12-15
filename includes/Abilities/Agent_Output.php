<?php
/**
 * Small helpers for what the agent abilities return (#438, design §6.1).
 *
 * Text is cut at 300 characters and lists at 20 items, as in Pro's preview
 * samples, so a result stays small enough for the agent's context.
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\Abilities;

defined( 'ABSPATH' ) || exit;

class Agent_Output {

	public const MAX_TEXT  = 300;
	public const MAX_ITEMS = 20;

	/**
	 * Cut text and lists, at every depth.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	public static function cut( $value ) {
		if ( is_string( $value ) ) {
			return mb_strlen( $value ) > self::MAX_TEXT ? mb_substr( $value, 0, self::MAX_TEXT ) . '…' : $value;
		}
		if ( is_array( $value ) ) {
			$is_list = [] === $value || array_keys( $value ) === range( 0, count( $value ) - 1 );
			$marker  = null;
			if ( $is_list && count( $value ) > self::MAX_ITEMS ) {
				$last = $value[ count( $value ) - 1 ];
				// A list already cut upstream (a preview sample: 20 items and its
				// marker) keeps its own marker and count.
				$marker = count( $value ) === self::MAX_ITEMS + 1 && self::is_more_marker( $last )
					? $last
					: self::more_marker( count( $value ) - self::MAX_ITEMS );
				$value  = array_slice( $value, 0, self::MAX_ITEMS );
			}
			foreach ( $value as $key => $item ) {
				$value[ $key ] = self::cut( $item );
			}
			if ( null !== $marker ) {
				$value[] = $marker;
			}
		}
		return $value;
	}

	/**
	 * The item that ends a list cut at MAX_ITEMS, e.g. "… and 10 more" (#441).
	 * It always starts with '…', which is how is_more_marker() knows it in any
	 * locale.
	 *
	 * @param int $more How many items were left out.
	 * @return string
	 */
	public static function more_marker( int $more ): string {
		return '… ' . sprintf(
			/* translators: %s: how many more items a cut list had */
			_n( 'and %s more', 'and %s more', $more, 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
			number_format_i18n( $more )
		);
	}

	/**
	 * Whether an item is a cut list's marker: more_marker()'s, or the bare '…'
	 * that previews stored before #441 carry.
	 *
	 * @param mixed $item A list item.
	 * @return bool
	 */
	public static function is_more_marker( $item ): bool {
		return is_string( $item ) && ( '…' === $item || 0 === strpos( $item, '… ' ) );
	}

	/**
	 * The request's WPML language, or null without WPML.
	 *
	 * @return string|null
	 */
	public static function language(): ?string {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's public API.
		$language = apply_filters( 'wpml_current_language', null );
		return is_string( $language ) && '' !== $language ? $language : null;
	}

	/**
	 * A Unix time as an ISO 8601 UTC string.
	 *
	 * @param int|null $timestamp Unix time.
	 * @return string|null
	 */
	public static function iso( ?int $timestamp ): ?string {
		return null === $timestamp || $timestamp <= 0 ? null : gmdate( 'Y-m-d\TH:i:s\Z', $timestamp );
	}

	/**
	 * A map for JSON: an empty one encodes as {} rather than [].
	 *
	 * @param array<string, mixed> $map Map.
	 * @return array<string, mixed>|\stdClass
	 */
	public static function map( array $map ) {
		return [] === $map ? new \stdClass() : $map;
	}
}
