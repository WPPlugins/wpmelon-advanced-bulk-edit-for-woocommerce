<?php
/**
 * Product service — business logic for product retrieval.
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\Services;

use WCABE_G2\Handlers\WP_Save_Hooks_Handler;
use WCABE_G2\Helpers\Html_Loss_Detector;
use WCABE_G2\Helpers\Page_Memory_Budget;
use WCABE_G2\Helpers\Product_Helper;
use WCABE_G2\Helpers\Term_Helper;

defined( 'ABSPATH' ) || exit;

class Product_Service {

	/** Allowed Title-search match modes. */
	public const TITLE_SEARCH_MODES = [ 'phrase', 'all', 'any' ];

	/**
	 * Free's Title-search match operators (mirrors TitleSearchOperator in TS,
	 * #352): legacy WCABE's title operators, and the SKU / GTIN modes. The word
	 * modes (TITLE_SEARCH_MODES) apply to 'contains' and 'not_contains' only. An
	 * extension adds its own operators through `wcabe_g2_title_search_operators`
	 * (title_search_extensions()); these five can be neither overridden nor removed.
	 */
	public const TITLE_SEARCH_OPERATORS = [ 'contains', 'is_exactly', 'not_contains', 'starts_with', 'ends_with' ];

	/** Allowed Category filter modes (mirrors CategoryOperator in TS). 'in' is the default. */
	public const CATEGORY_OPERATORS = [ 'in', 'not_in' ];

	/** Allowed Product URL filter match modes (mirrors ProductUrlOperator in TS). */
	public const PRODUCT_URL_OPERATORS = [ 'contains', 'not_contains', 'starts_with', 'ends_with', 'is_empty', 'is_not_empty' ];

	/**
	 * Allowed SKU-search match modes (mirrors SkuSearchMode in TS).
	 *
	 * The empty string is deliberately NOT a member: it is the "auto" state,
	 * which routes to the legacy branch (comma-separated => exact IN, single
	 * term => substring LIKE). Keeping it out of the list means every
	 * `in_array( $mode, self::SKU_SEARCH_MODES, true )` gate treats auto and
	 * garbage identically — both fall back to legacy.
	 */
	public const SKU_SEARCH_MODES = [ 'contains', 'is_exactly', 'not_contains', 'starts_with', 'ends_with' ];

	/**
	 * Allowed GTIN-search match modes (mirrors GtinSearchMode in TS, #270): the
	 * SKU modes, which are also legacy WCABE's GTIN modes. Unlike SKU there is no
	 * "auto" state — no request or saved view predates the filter — so anything
	 * else reads as 'contains' (see normalize_gtin_mode()).
	 */
	public const GTIN_SEARCH_MODES = [ 'contains', 'is_exactly', 'not_contains', 'starts_with', 'ends_with' ];

	/**
	 * Cap on the number of comma-separated tokens a SKU search term expands to.
	 *
	 * Unlike title search (10 words, a typo-tolerance affordance), pasting a
	 * large SKU list is a genuine bulk-edit workflow, so this is generous. It
	 * still exists because each token becomes its own LIKE/NOT LIKE clause,
	 * doubled again for the variation subquery when include_variations is on —
	 * an unbounded paste is a self-inflicted slow-query / DB-error risk on an
	 * otherwise `manage_woocommerce`-gated endpoint.
	 */
	public const SKU_SEARCH_MAX_TOKENS = 200;

	/**
	 * Whether a Product URL operator takes no value.
	 *
	 * These stay effective with an empty value, unlike every other text filter —
	 * callers must not gate them behind a truthiness check on the value.
	 *
	 * @param string $operator
	 * @return bool
	 */
	public static function is_product_url_empty_check( string $operator ): bool {
		return 'is_empty' === $operator || 'is_not_empty' === $operator;
	}

	/**
	 * Whether the Product URL filter is effective for a given operator/value pair.
	 *
	 * @param string $operator
	 * @param string $value
	 * @return bool
	 */
	public static function product_url_filter_is_effective( string $operator, string $value ): bool {
		return '' !== trim( $value ) || self::is_product_url_empty_check( $operator );
	}

	/**
	 * Normalise a raw search_sku_mode filter value to a known mode or '' (auto).
	 *
	 * Deliberately untyped: a direct service caller can put anything in the
	 * filter bag (an array from a malformed request shape, null, an int), and a
	 * `string` type hint would raise a TypeError before this could fall back.
	 * Every consumer — the SQL builder AND the per-variation matching mirrors —
	 * routes through here, so an invalid mode can never make the SQL take the
	 * legacy branch while variation narrowing takes a different one.
	 *
	 * @param mixed $mode Raw filter value.
	 * @return string One of self::SKU_SEARCH_MODES, or '' for auto/legacy.
	 */
	public static function normalize_sku_mode( $mode ): string {
		return is_string( $mode ) && in_array( $mode, self::SKU_SEARCH_MODES, true ) ? $mode : '';
	}

	/**
	 * Split a search_sku term into its comma-separated tokens.
	 *
	 * Filters on `'' !== $token` rather than array_filter()'s default
	 * truthiness: "0" is a valid WooCommerce SKU and must survive.
	 *
	 * Truncated to self::SKU_SEARCH_MAX_TOKENS. The cap lives HERE — not in the
	 * SQL builder alone — because this is the one function both the SQL builder
	 * and the PHP variation-narrowing mirror call to get their token list. A cap
	 * applied only on the SQL side would silently reopen the exact SQL/mirror
	 * divergence match modes were built to close: the query would ignore
	 * tokens past the limit while the mirror kept honouring all of them.
	 *
	 * @param string $term Raw (already sanitized) search_sku value.
	 * @return string[] Zero or more non-empty tokens, re-indexed, capped.
	 */
	private static function split_sku_term( string $term ): array {
		$tokens = array_map( 'sanitize_text_field', array_map( 'trim', explode( ',', $term ) ) );
		$tokens = array_values(
			array_filter(
				$tokens,
				static fn( string $token ): bool => '' !== $token
			)
		);
		return array_slice( $tokens, 0, self::SKU_SEARCH_MAX_TOKENS );
	}

	/**
	 * Normalise a raw search_gtin_mode filter value to a known mode, 'contains'
	 * otherwise. Untyped for the same reason as normalize_sku_mode(), and every
	 * consumer — the SQL builder and the variation-narrowing mirror — routes
	 * through here.
	 *
	 * @param mixed $mode Raw filter value.
	 * @return string One of self::GTIN_SEARCH_MODES.
	 */
	public static function normalize_gtin_mode( $mode ): string {
		return is_string( $mode ) && in_array( $mode, self::GTIN_SEARCH_MODES, true ) ? $mode : 'contains';
	}

	/**
	 * The extension Title-search operators (#352), keyed by operator.
	 *
	 * Filtered through `wcabe_g2_title_search_operators`. Each entry:
	 * - `matching_ids` (required): callable( string $term, array $filters ):
	 *   int[]|\WP_Error — the product (parent) ids whose title matches. The
	 *   query is restricted to them. A WP_Error stops the query with its message
	 *   (Filter_Match_Exception); any other return matches nothing, so an
	 *   extension failure never widens what a page, an export or a bulk job selects.
	 * - `sanitize` (optional): callable( string $raw ): string. Defaults to
	 *   sanitize_text_field(), which a pattern language may not survive.
	 * - `validate` (optional): callable( string $term ): true|\WP_Error. Runs on
	 *   the REST routes before the query; a WP_Error there is a 400.
	 *
	 * Malformed entries, and entries named like one of Free's operators, are
	 * dropped with _doing_it_wrong(). Deliberately not memoised, like the sort
	 * spec table: it is read a few times per request and is cheap.
	 *
	 * @return array<string, array<string, callable>>
	 */
	public static function title_search_extensions(): array {
		/**
		 * Filter the extension Title-search operators (see above for the entry shape).
		 *
		 * @param array<string, array<string, callable>> $operators
		 */
		$operators = apply_filters( 'wcabe_g2_title_search_operators', [] );
		if ( ! is_array( $operators ) ) {
			return [];
		}

		$valid = [];
		foreach ( $operators as $operator => $entry ) {
			$problem = self::validate_title_search_extension( $operator, $entry );
			if ( null !== $problem ) {
				_doing_it_wrong(
					__METHOD__,
					esc_html( sprintf( 'Title search operator "%s" dropped: %s.', (string) $operator, $problem ) ),
					'1.0.0'
				);
				continue;
			}
			$valid[ $operator ] = $entry;
		}
		return $valid;
	}

	/**
	 * Shape check for one `wcabe_g2_title_search_operators` entry.
	 *
	 * @param mixed $operator The entry's key.
	 * @param mixed $entry    The entry.
	 * @return string|null Human-readable problem, or null when the entry is valid.
	 */
	private static function validate_title_search_extension( $operator, $entry ): ?string {
		if ( ! is_string( $operator ) || '' === $operator || sanitize_key( $operator ) !== $operator ) {
			return 'the operator must be a sanitize_key()-clean string';
		}
		if ( in_array( $operator, self::TITLE_SEARCH_OPERATORS, true ) ) {
			return 'the operator is one of the built-in operators';
		}
		if ( ! is_array( $entry ) || ! isset( $entry['matching_ids'] ) || ! is_callable( $entry['matching_ids'] ) ) {
			return 'matching_ids is not callable';
		}
		foreach ( [ 'sanitize', 'validate' ] as $slot ) {
			if ( isset( $entry[ $slot ] ) && ! is_callable( $entry[ $slot ] ) ) {
				return $slot . ' is not callable';
			}
		}
		return null;
	}

	/**
	 * Normalise a raw search_name_operator to a known operator: one of Free's or
	 * a registered extension's, else 'contains'. An extension that is gone (Pro
	 * deactivated under a saved view) reads as Contains, like an invalid SKU
	 * mode reads as auto. Untyped for the same reason as normalize_sku_mode().
	 *
	 * @param mixed $operator Raw filter value.
	 * @return string
	 */
	public static function normalize_title_operator( $operator ): string {
		if ( ! is_string( $operator ) || '' === $operator ) {
			return 'contains';
		}
		if ( in_array( $operator, self::TITLE_SEARCH_OPERATORS, true ) || isset( self::title_search_extensions()[ $operator ] ) ) {
			return $operator;
		}
		return 'contains';
	}

	/**
	 * The Title-search term as the given operator keeps it (#352): Free's
	 * operators take sanitize_text_field(), an extension its own `sanitize`
	 * (sanitize_text_field() by default). The REST routes, the query and saved
	 * views all sanitize the term here, so a pattern an extension keeps
	 * byte-exact is never mangled by one of them.
	 *
	 * @param mixed  $raw      Raw term.
	 * @param string $operator A normalized operator (normalize_title_operator()).
	 * @return string
	 */
	public static function sanitize_title_term( $raw, string $operator ): string {
		if ( ! is_scalar( $raw ) ) {
			return '';
		}
		$raw       = (string) $raw;
		$extension = in_array( $operator, self::TITLE_SEARCH_OPERATORS, true )
			? null
			: ( self::title_search_extensions()[ $operator ] ?? null );
		if ( null === $extension || ! isset( $extension['sanitize'] ) ) {
			return sanitize_text_field( $raw );
		}
		$term = call_user_func( $extension['sanitize'], $raw );
		return is_string( $term ) ? $term : '';
	}

	/**
	 * Split a search_gtin term into its comma-separated tokens (#270): the SKU
	 * tokens (sanitised, capped at self::SKU_SEARCH_MAX_TOKENS), each with its
	 * whitespace removed by normalize_gtin() — WooCommerce never stores a space in
	 * a GTIN, and codes are often typed in digit groups. The one tokenizer for
	 * the SQL builder and the PHP mirror, so the two cannot disagree.
	 *
	 * Strict '' test, not truthiness: "0" is a GTIN WooCommerce saves.
	 *
	 * @param string $term Raw (already sanitized) search_gtin value.
	 * @return string[] Zero or more non-empty tokens, re-indexed, capped.
	 */
	private static function split_gtin_term( string $term ): array {
		$tokens = array_map( [ self::class, 'normalize_gtin' ], self::split_sku_term( $term ) );
		return array_values(
			array_filter(
				$tokens,
				static fn( string $token ): bool => '' !== $token
			)
		);
	}

	/** Signed 32-bit bounds for wp_posts.menu_order (a MySQL signed INT). */
	public const MENU_ORDER_MIN = -2147483648;
	public const MENU_ORDER_MAX = 2147483647;

	/**
	 * Byte cap WordPress applies to a slug's percent-encoded form.
	 *
	 * sanitize_title_with_dashes() runs `utf8_uri_encode( $title, 200 )`, so a
	 * slug is cut at 200 BYTES of its encoded form — ASCII included, and a
	 * non-Latin character costs 6–12 bytes. The cut is silent.
	 */
	public const SLUG_MAX_BYTES = 200;

	/**
	 * Priority for the observer in slug_exceeds_wp_limit(): one below core's
	 * sanitize_title_with_dashes() (10, default-filters.php), so a just-in-time
	 * registration runs immediately before the cap.
	 */
	private const SLUG_CAP_OBSERVER_PRIORITY = 9;

	/**
	 * A byte that survives sanitize_title_with_dashes()'s post-cap cleanup when
	 * it sits in the tail the SLUG_MAX_BYTES cap cuts off (#216).
	 *
	 * The capped encoding is a character-boundary prefix of the uncapped one,
	 * so the cap changes the slug only when that tail would have contributed to
	 * it. A tail with none of these bytes is removed in full by the post-cap
	 * stages anyway, in either context:
	 * - no `;`: no `&…;` entity removal (nor a `&nbsp;`-style 'save' mapping)
	 *   can match inside it or across the cut;
	 * - no `%`: no 'save'-context octet mapping or strip touches it;
	 * - everything else (`!`, `.`, `/`, whitespace, `-`, …) is stripped by
	 *   `[^%a-z0-9 _-]`, or is a space / becomes a `-`, and a trailing run of
	 *   those is collapsed and trimmed.
	 * Letters (either case), digits and `_` are kept. Conservative by design:
	 * a non-ASCII character that only the 'save' context strips (curly quote,
	 * soft hyphen, ZWSP…), or an entity lying wholly in the tail, still counts —
	 * exempting them would need a hand-kept copy of core's 'save' list.
	 *
	 * Mirrored by SLUG_KEPT_TAIL in validators.ts (validateSlugLength()) —
	 * keep both in step. Public for the bulk engine (Bulk_Engine), which
	 * applies the same pattern to computed slugs.
	 */
	public const SLUG_KEPT_TAIL_PATTERN = '/[A-Za-z0-9_%;]/';

	/**
	 * The installed core's own UTF-8 validity check.
	 *
	 * wp_is_valid_utf8() arrived in 6.9 (where seems_utf8() is deprecated and
	 * the two disagree on overlong sequences and CESU surrogate pairs — the new
	 * one rejects them). The plugin supports 6.0+, so prefer the current API
	 * and fall back to what those older cores use themselves. Using the
	 * installed core's check keeps slug_exceeds_wp_limit() in step with the
	 * decision sanitize_title_with_dashes() makes on that same install.
	 *
	 * @param string $s
	 * @return bool
	 */
	public static function is_valid_utf8_compat( string $s ): bool {
		if ( function_exists( 'wp_is_valid_utf8' ) ) {
			return wp_is_valid_utf8( $s );
		}
		// phpcs:ignore WordPress.WP.DeprecatedFunctions.seems_utf8Found -- Reached only on WP < 6.9, where wp_is_valid_utf8() does not exist and core's own sanitize_title_with_dashes() still calls seems_utf8(); the plugin supports 6.0+.
		return seems_utf8( $s );
	}

	/**
	 * Whether sanitize_title()'s SLUG_MAX_BYTES cap would silently change this
	 * slug — store something other than what the same chain stores uncapped.
	 *
	 * Being over 200 bytes before the cap is not enough (#216): the cleanup that
	 * runs after the cap strips, collapses and trims, so `'a' × 200 . ' '` or
	 * `'a' × 150 . '!' × 60` is cut and still stored exactly as an uncapped core
	 * would store it. Comparing the CLEANED uncapped length with 200 is not the
	 * test either — `'a' × 199 . '!!b'` cleans to 200 bytes, yet the cap loses
	 * the `b`, and `'a' × 196 . '&amp;'` splits the entity and stores `…amp`.
	 * What decides it is whether the cut-off tail holds a byte the cleanup would
	 * have kept (SLUG_KEPT_TAIL_PATTERN).
	 *
	 * Pure predicate. There is no way to ask WordPress: sanitize_title() has no
	 * uncapped mode and returns <= 200 bytes by construction, and the STORED
	 * length is not a truncation signal either — the 'save'-context cleanup that
	 * runs AFTER the cap (curly quotes, soft hyphens, dash collapsing) only
	 * removes bytes, so a truncated slug can be stored well under 200 (150 'a' +
	 * 30 curly quotes + 60 'b' stores at 150). A sentinel comparison
	 * (`sanitize_title( $v ) === sanitize_title( $v . 'x' )`) was rejected too:
	 * it false-rejects a slug that is exactly 200 bytes.
	 *
	 * The cap sits inside sanitize_title_with_dashes(), which is only the
	 * priority-10 callback on the OPEN 'sanitize_title' filter that
	 * sanitize_title() applies after remove_accents(). What the cap measures is
	 * therefore whatever the rest of that chain hands it, and that varies per
	 * site: Cyr-To-Lat-style plugins hook at 9 and shrink Cyrillic to ASCII
	 * before the cap (40 × 'ж' is 80 bytes there, not 240), while WPML hooks at
	 * 10 for German/Danish and RE-ENTERS sanitize_title() on the raw title with
	 * ø→oe, ä→ae, ß→ss, so the cap runs a second time on a longer string (40 × 'ø'
	 * + 160 × 'a' is 200 bytes to core alone, 240 on that install — reproduced).
	 * A hand-rolled mirror of core's stages cannot see any of that.
	 *
	 * So this OBSERVES the real chain: it registers a callback at priority 9
	 * just in time (WP_Hook runs a priority's callbacks in registration order,
	 * so a late registration runs last among the <= 9 callbacks — immediately
	 * before sanitize_title_with_dashes()), calls sanitize_title() exactly as the
	 * save will, and has the observer test the tail the cap cuts off the
	 * string it receives. The last invocation wins: a re-entrant filter like
	 * WPML's fires the observer again with the expanded title, and that nested
	 * call is the one whose output core returns.
	 *
	 * The observer mirrors only sanitize_title_with_dashes()'s own pre-cap
	 * stages — strip_tags(), the percent-octet dance (which also rewrites
	 * literal ASCII `---XX---` to `%XX`), the UTF-8 validity gate, the
	 * mbstring-guarded lowercase, then utf8_uri_encode() with and without the
	 * cap. Those have been byte-identical since WP 2.x (bar seems_utf8 →
	 * wp_is_valid_utf8, handled by is_valid_utf8_compat()); everything upstream
	 * of them — remove_accents() with its locale rules, NFC normalisation and
	 * Latin-1 repair, plus every third-party callback — is core's own work,
	 * observed rather than re-derived. Keep the observer's stages in order and
	 * verbatim.
	 *
	 * Invalid UTF-8 mirrors core: no encoding, no cap, so never "too long" here.
	 * It is unreachable via REST anyway (JSON decoding rejects it), and the
	 * column length is then wpdb's concern, not this check's.
	 *
	 * @param string $value Raw wire value.
	 * @return bool
	 */
	public static function slug_exceeds_wp_limit( string $value ): bool {
		$exceeds  = false;
		$observer = static function ( $title ) use ( &$exceeds ) {
			$tail    = self::slug_cap_cut_tail( (string) $title );
			$exceeds = null !== $tail && 1 === preg_match( self::SLUG_KEPT_TAIL_PATTERN, $tail );
			return $title;
		};

		add_filter( 'sanitize_title', $observer, self::SLUG_CAP_OBSERVER_PRIORITY );
		try {
			sanitize_title( $value );
		} finally {
			remove_filter( 'sanitize_title', $observer, self::SLUG_CAP_OBSERVER_PRIORITY );
		}

		return $exceeds;
	}

	/**
	 * Sanitise description / short-description HTML the way WordPress's own
	 * editor does, and report what was removed (#248).
	 *
	 * KSES runs only for users WITHOUT `unfiltered_html`, mirroring core's
	 * kses_init_filters() and the WooCommerce product editor (multisite: super
	 * admins only; DISALLOW_UNFILTERED_HTML removes the capability). Running it
	 * for everyone silently stripped administrators' iframes and embeds on any
	 * edit. When it does run, Html_Loss_Detector lists every removed element,
	 * attribute, CSS declaration and rewritten URL so the loss is never silent.
	 *
	 * Reached through sanitize_html_for_field(), the one entry behind both the
	 * save (apply_field_change()) and the dialog's pre-Apply preview (POST
	 * products/sanitize-html), so the preview shows exactly what the save will
	 * store.
	 *
	 * @param string $value Submitted HTML.
	 * @return array{value: string, losses: list<array{type: string, tag: string, attribute: string, detail: string}>}
	 */
	public static function sanitize_description_html( string $value ): array {
		if ( current_user_can( 'unfiltered_html' ) ) {
			return [
				'value'  => $value,
				'losses' => [],
			];
		}

		$sanitized = wp_kses_post( $value );

		return [
			'value'  => $sanitized,
			'losses' => ( new Html_Loss_Detector() )->diff( $value, $sanitized ),
		];
	}

	/**
	 * Sanitise purchase-note HTML the way WooCommerce does, and report what was
	 * removed (#336).
	 *
	 * KSES runs for EVERY user, administrators included: WooCommerce's own product
	 * editor (WC_Meta_Box_Product_Data::save()), its REST API (v1–v3) and its CSV
	 * importer all run wp_kses_post() on the purchase note unconditionally, and its
	 * order-details and email templates run it again on output. Storing more than
	 * that would keep markup customers never see and that WooCommerce strips on the
	 * next product-page save.
	 *
	 * @param string $value Submitted HTML.
	 * @return array{value: string, losses: list<array{type: string, tag: string, attribute: string, detail: string}>}
	 */
	public static function sanitize_purchase_note_html( string $value ): array {
		$sanitized = wp_kses_post( $value );

		return [
			'value'  => $sanitized,
			'losses' => ( new Html_Loss_Detector() )->diff( $value, $sanitized ),
		];
	}

	/**
	 * The HTML sanitiser a field's save runs: the purchase note is filtered for
	 * everyone, every other HTML field by the description rule. The one place that
	 * maps a field to its sanitiser, shared by the save and the preview route.
	 * Mirrored by ALWAYS_FILTERED_HTML_FIELDS in editable-fields.ts, which tells the
	 * dialog to preview for users with `unfiltered_html` too — keep both in step.
	 *
	 * @param string $field Field key ('' when the caller names none).
	 * @param string $value Submitted HTML.
	 * @return array{value: string, losses: list<array{type: string, tag: string, attribute: string, detail: string}>}
	 */
	public static function sanitize_html_for_field( string $field, string $value ): array {
		if ( 'purchase_note' === $field ) {
			return self::sanitize_purchase_note_html( $value );
		}
		return self::sanitize_description_html( $value );
	}

	/**
	 * A submitted GTIN with its whitespace removed (#250). UPC / EAN codes are
	 * often printed in digit groups, and WC_Product::set_global_unique_id()
	 * strips the spaces anyway. The whitespace set (U+0009–U+000D, space, NBSP)
	 * is spelled as code points because `\s` / `\v` mean different sets in PCRE
	 * and JavaScript; normalizeGtin() in validators.ts mirrors it — keep both in
	 * step.
	 *
	 * Invalid UTF-8 makes the /u replace fail (null); the input is then returned
	 * unchanged so the format check rejects it, never read as '' (a clear).
	 *
	 * @param mixed $value Submitted value; null reads as ''. validate_changes()
	 *                     rejects non-scalars before the save reaches here.
	 * @return string
	 */
	public static function normalize_gtin( $value ): string {
		$raw        = is_scalar( $value ) ? (string) $value : '';
		$normalized = preg_replace( '/[\x{0009}-\x{000D}\x{0020}\x{00A0}]+/u', '', $raw );
		return null === $normalized ? $raw : $normalized;
	}

	/**
	 * Whether a normalised GTIN is in the form WooCommerce stores unchanged:
	 * digits and hyphens, with an X only as the final ISBN-10 check digit.
	 * set_global_unique_id() silently strips every other character (so "N/A"
	 * would wipe the stored GTIN) and throws when an X is not last; the save
	 * rejects both up front instead (#250). The pattern is WooCommerce's own
	 * format check and is mirrored by validateGtin() in validators.ts.
	 *
	 * @param string $gtin Normalised GTIN (see normalize_gtin()).
	 * @return bool
	 */
	public static function is_valid_gtin_format( string $gtin ): bool {
		return 1 === preg_match( '/^[0-9\-]*[0-9Xx]?$/', $gtin );
	}

	/**
	 * The part of this title's encoding that sanitize_title_with_dashes()'s
	 * 200-byte cap cuts off ('' when it fits), or null where core skips encoding
	 * (invalid UTF-8). utf8_uri_encode() with a length stops at a character
	 * boundary of the very string it builds without one, so the capped encoding
	 * is a prefix of the uncapped one. "Character" is the encoder's: a literal
	 * `%XX` octet the pre-cap stages preserved is three ASCII characters to it
	 * and can be split, which leaves a `%` or a hex digit in the tail — a kept
	 * byte, so SLUG_KEPT_TAIL_PATTERN rejects it. $title is what the
	 * 'sanitize_title' filter chain hands to that callback — see
	 * slug_exceeds_wp_limit().
	 *
	 * @param string $title Title as received by the priority-10 callback.
	 * @return string|null
	 */
	private static function slug_cap_cut_tail( string $title ): ?string {
		$title = strip_tags( $title ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- mirroring sanitize_title_with_dashes() byte-for-byte.
		// Preserve escaped octets, drop lone percent signs, restore octets.
		$title = preg_replace( '|%([a-fA-F0-9][a-fA-F0-9])|', '---$1---', $title );
		$title = str_replace( '%', '', $title );
		$title = preg_replace( '|---([a-fA-F0-9][a-fA-F0-9])---|', '%$1', $title );

		if ( ! self::is_valid_utf8_compat( $title ) ) {
			return null;
		}
		if ( function_exists( 'mb_strtolower' ) ) {
			$title = mb_strtolower( $title, 'UTF-8' );
		}

		$uncapped = utf8_uri_encode( $title );
		$capped   = utf8_uri_encode( $title, self::SLUG_MAX_BYTES );

		return substr( $uncapped, strlen( $capped ) );
	}

	/**
	 * Private WP_Query marker scoping search_products()'s posts_join / posts_where callbacks
	 * to our own query. Without it those filters would apply to every WP_Query alive while
	 * they are registered — see the comment at the callbacks.
	 */
	private const REF_SEARCH_QUERY_VAR = 'wcabe_ref_search';

	/**
	 * Private WP_Query marker scoping EVERY posts_join / posts_where / posts_clauses
	 * callback that get_products_wc_crud() registers (stock quantity, search, description,
	 * short description, ID, the combined COGS / sale / image / manage-stock / backorders
	 * predicates, Product URL, and the server sort) to the ONE invocation that registered
	 * them. Same rationale as REF_SEARCH_QUERY_VAR above (those filters fire on every
	 * WP_Query alive while registered), and more critical for the sort callback, which
	 * REPLACES the ORDER BY wholesale rather than appending a predicate.
	 *
	 * The value is a per-invocation token, not a boolean: every callback compares it
	 * strictly against the token its own invocation minted, so a recursive service call
	 * started by a third-party listener (which mints its own token) never inherits the
	 * outer invocation's clauses. The token is derived from the nesting depth
	 * ($products_query_depth), NOT from uniqid(): a random value would land in
	 * WP_Query's posts-cache key and make every service query a guaranteed cache miss,
	 * while the depth is identical for identical requests (cache keys stay stable — the
	 * key also hashes the final SQL, so a stable token can never serve a differently
	 * filtered result) and still differs between an invocation and any service call
	 * nested inside its query. The token is set on the wc_get_products() args and
	 * reaches WP_Query through WC's unmapped-arg passthrough; a nested wc_get_products()
	 * call started by a third-party listener during ours does not carry it unless that
	 * listener copies the originating args wholesale (WC hands them to
	 * woocommerce_product_object_query_args and the data-store filter) — an accepted
	 * edge: such a clone asks for our query and gets it. See the registration block
	 * in get_products_wc_crud() for the mechanism.
	 */
	private const PRODUCTS_QUERY_VAR = 'wcabe_products_query';

	/**
	 * Number of get_products_wc_crud() invocations currently inside their
	 * wc_get_products() call. Incremented right before the query, decremented in its
	 * finally, and folded into the PRODUCTS_QUERY_VAR token (see there). Sibling
	 * sequential invocations share a depth — harmless, because every scoped callback
	 * is removed in the same finally before a sibling can register its own.
	 */
	private static int $products_query_depth = 0;

	/**
	 * get_products_wc_crud() query modes.
	 *
	 * PAGE             — one LIMIT/OFFSET page of WC_Product objects with totals (the grid).
	 * IDS              — the matching ids only, in sort order, capped at $per_page, no
	 *                    FOUND_ROWS (the export's one-shot catalogue selection).
	 * IDS_ALL_VARIABLE — every matching VARIABLE parent id, unbounded, unsorted (the
	 *                    variation-total helper).
	 * COUNT            — nothing runs: the final SQL of the unbounded ids query is
	 *                    captured and returned for count_products() (#367).
	 */
	private const QUERY_MODE_PAGE             = 'page';
	private const QUERY_MODE_IDS              = 'ids';
	private const QUERY_MODE_IDS_ALL_VARIABLE = 'ids_all_variable';
	private const QUERY_MODE_COUNT            = 'count';

	/**
	 * Default statement time limit of the products query's page, ids and
	 * variation-count statements, in milliseconds (#400). Filterable per context
	 * through `wcabe_g2_products_query_timeout_ms` (products_query_timeout_ms()).
	 * Matches the Catalog Health budget: two limited statements in one request (a
	 * bulk-job create's freeze and variation count) stay under a 60 s proxy timeout.
	 */
	public const PRODUCTS_QUERY_TIMEOUT_MS = 20000;

	/**
	 * The time-limit context of each limited query mode, as the filter receives it.
	 */
	private const QUERY_TIMEOUT_CONTEXTS = [
		self::QUERY_MODE_PAGE             => 'page',
		self::QUERY_MODE_IDS              => 'ids',
		self::QUERY_MODE_IDS_ALL_VARIABLE => 'variation_count',
	];

	/**
	 * The statuses the grid lists when the Status filter is empty. 'future'
	 * (Scheduled) is included so products given a future publish date — which
	 * WordPress auto-transitions publish -> future — stay visible in the grid
	 * instead of silently disappearing. Also the statuses a pinned product may
	 * have (#393).
	 */
	private const DEFAULT_LIST_STATUSES = [ 'publish', 'draft', 'private', 'pending', 'future' ];

	/**
	 * Most matching _stock_status rows the stock-status pre-read (#276) may
	 * return before it is dropped for the per-row probes: it bounds the memory
	 * and the literal id lists. Only a COMMON status reaches it, and then the
	 * child EXISTS stops at its first match anyway.
	 */
	private const STOCK_STATUS_PREFILTER_CAP = 50000;

	/**
	 * Most variation parents the SKU / GTIN (#321) and description (#322)
	 * pre-reads may return before one is dropped for its subquery: it bounds the
	 * memory and the literal id list. Only a term most variations match reaches it.
	 */
	private const LIST_SEARCH_PREFILTER_CAP = 50000;

	/**
	 * A plain decimal with at most nine integer digits, as a quoted SQL REGEXP
	 * literal — the only stored values the child numeric range tests compare;
	 * everything else is kept for PHP (sql_decimal_range_or_keep()).
	 */
	private const SQL_PLAIN_DECIMAL_REGEX = "'^-?[0-9]{1,9}([.][0-9]+)?$'";

	/**
	 * The plain decimals whose string truncation provably equals PHP's intval():
	 * intval() parses through a double first, so a fraction within half an ulp of
	 * the next integer rounds up ('9.99999999999999999' → 10), while cutting the
	 * string at '.' gives 9. With at most nine integer digits the half-ulp is
	 * under 1e-7, and a fraction of at most six digits stays at least 1e-6 short
	 * of the next integer — so the two always agree. Longer fractions are kept.
	 */
	private const SQL_INTVAL_EXACT_DECIMAL_REGEX = "'^-?[0-9]{1,9}([.][0-9]{1,6})?$'";

	/**
	 * Alias under which build_sort_clauses() joins wc_product_meta_lookup. Other
	 * filters join the same table under their own aliases (`wcabe_sku_lookup` for
	 * SKU search, `wcabe_gtin_lookup` for GTIN search, `wcabe_ref_lookup` for
	 * linked-product refs), so the join guard checks for this exact alias, never
	 * the bare table name.
	 */
	private const SORT_LOOKUP_ALIAS = 'wcabe_sort_lookup';

	/**
	 * Shared curated allowlist for bundle-style third-party parent types
	 * ('bundle' #137, 'yith_bundle' #188). The 'simple' list minus
	 * virtual/downloadable — both plugins derive those from their own bundle
	 * settings, so direct writes would fight them. Prices and stock are valid:
	 * static/flat-priced bundles store them natively (WC PB's dynamic pricing
	 * and YITH Premium's per-item pricing recompute on their own saves —
	 * accepted; see smoke TPT-4/TPT-10). Referenced by both ALLOWED_FIELDS
	 * entries so the two types cannot drift apart silently; a deliberate
	 * divergence (e.g. the TPT-10 shrink contingency) means splitting this
	 * const back into per-type lists. Mirrored in the TS EDITABLE_FIELDS
	 * (editable-fields.ts) — keep both in lockstep.
	 */
	private const BUNDLE_ALLOWED_FIELDS = [
		'name', 'sku', 'global_unique_id', 'slug', 'regular_price', 'sale_price', 'stock_quantity', 'stock_status', 'status', 'catalog_visibility',
		'cogs_value',
		'product_tax_status', 'product_tax_class',
		'date_created',
		'categories', 'tags', 'description', 'short_description',
		'purchase_note',
		'weight', 'length', 'width', 'height', 'shipping_class',
		'date_on_sale_from', 'date_on_sale_to',
		'featured',
		'manage_stock', 'backorders',
		'image_id', 'gallery_image_ids',
		'upsell_ids', 'cross_sell_ids',
		'menu_order',
	];

	/**
	 * Allowed editable fields per product type.
	 */
	private const ALLOWED_FIELDS = [
		'simple'   => [
			'name', 'sku', 'global_unique_id', 'slug', 'regular_price', 'sale_price', 'stock_quantity', 'stock_status', 'status', 'catalog_visibility',
			'cogs_value',
			'product_tax_status', 'product_tax_class',
			'date_created',
			'categories', 'tags', 'description', 'short_description',
			'purchase_note',
			'weight', 'length', 'width', 'height', 'shipping_class',
			'date_on_sale_from', 'date_on_sale_to',
			'featured', 'virtual', 'downloadable',
			'manage_stock', 'backorders',
			'image_id', 'gallery_image_ids',
			'upsell_ids', 'cross_sell_ids',
			'menu_order',
		],
		'variable' => [
			'name', 'sku', 'global_unique_id', 'slug', 'status', 'catalog_visibility',
			'cogs_value',
			'product_tax_status', 'product_tax_class',
			'date_created',
			'categories', 'tags', 'description', 'short_description',
			'purchase_note',
			'weight', 'length', 'width', 'height', 'shipping_class',
			'featured',
			'manage_stock', 'stock_quantity', 'stock_status', 'backorders',
			'image_id', 'gallery_image_ids',
			'upsell_ids', 'cross_sell_ids',
			'menu_order',
		],
		'variation' => [
			'sku', 'global_unique_id', 'regular_price', 'sale_price', 'stock_quantity', 'stock_status', 'status',
			'cogs_value',
			// Tax class only: a variation has no tax status of its own (#392).
			'product_tax_class',
			'description',
			'weight', 'length', 'width', 'height', 'shipping_class',
			'date_on_sale_from', 'date_on_sale_to',
			'virtual', 'downloadable',
			'manage_stock', 'backorders',
			'image_id',
			'menu_order',
		],
		'grouped'  => [
			'name', 'sku', 'global_unique_id', 'slug', 'status', 'catalog_visibility',
			'date_created',
			'categories', 'tags', 'description', 'short_description',
			'featured',
			'image_id', 'gallery_image_ids',
			// Upsells only. WooCommerce hides Cross-sells on grouped and external products
			// (hide_if_grouped hide_if_external in its Linked Products metabox): cross-sells are
			// promoted in the CART, and neither type is ever added to the cart. Writing them
			// would persist meta that nothing ever renders. Upsells have no such restriction.
			'upsell_ids',
			'menu_order',
		],
		'external' => [
			'name', 'sku', 'global_unique_id', 'slug', 'regular_price', 'sale_price', 'stock_status', 'status', 'catalog_visibility',
			'cogs_value',
			'product_tax_status', 'product_tax_class',
			'date_created',
			'categories', 'tags', 'description', 'short_description',
			'weight', 'length', 'width', 'height',
			'date_on_sale_from', 'date_on_sale_to',
			'featured', 'virtual', 'downloadable',
			'image_id', 'gallery_image_ids',
			// Upsells only — see the grouped note above.
			'upsell_ids',
			'menu_order',
			// External-only: the add-to-cart button label (WC_Product_External).
			'button_text',
			// External-only: the affiliate/destination link (WC_Product_External).
			'product_url',
		],
		// WooCommerce Product Bundles (third-party type, #137) and YITH Product
		// Bundles (#188) share BUNDLE_ALLOWED_FIELDS — see its docblock for the
		// virtual/downloadable exclusion and pricing-mode rationale.
		'bundle'      => self::BUNDLE_ALLOWED_FIELDS,
		'yith_bundle' => self::BUNDLE_ALLOWED_FIELDS,
	];

	/**
	 * Conservative allowlist for product types with no curated ALLOWED_FIELDS
	 * entry (third-party types such as 'subscription', 'composite', 'booking').
	 * Type-agnostic post/taxonomy-level fields only — no prices, stock, or
	 * virtual/downloadable, because third-party types commonly derive those
	 * (e.g. Subscriptions syncs price from its own subscription fields).
	 * Cross-sells excluded for the same reason as grouped/external: we cannot
	 * know the type is cart-addable. The purchase note is included: it is
	 * type-agnostic meta no known third-party type derives, and WooCommerce's
	 * editor shows it for every type except external and grouped (#336). So
	 * are tax status and tax class (#392): type-agnostic meta no known
	 * third-party type derives.
	 * Mirrored in the TS DEFAULT_EDITABLE_FIELDS (editable-fields.ts) — keep
	 * both in lockstep.
	 */
	private const DEFAULT_ALLOWED_FIELDS = [
		'name', 'sku', 'global_unique_id', 'slug', 'status', 'catalog_visibility',
		'product_tax_status', 'product_tax_class',
		'date_created',
		'categories', 'tags', 'description', 'short_description',
		'purchase_note',
		'weight', 'length', 'width', 'height', 'shipping_class',
		'featured',
		'image_id', 'gallery_image_ids',
		'upsell_ids',
		'menu_order',
	];

	/**
	 * The native fields a product type may change, before the
	 * `wcabe_g2_allowed_fields` filter: its curated ALLOWED_FIELDS entry, else
	 * DEFAULT_ALLOWED_FIELDS. The one reader of both lists — validate_item()
	 * and the bulk engine's field registry (Bulk_Field_Registry) go through it.
	 *
	 * @param string $type Product type.
	 * @return string[]
	 */
	public static function allowed_fields_for_type( string $type ): array {
		return self::ALLOWED_FIELDS[ $type ] ?? self::DEFAULT_ALLOWED_FIELDS;
	}

	/**
	 * The product types with a curated ALLOWED_FIELDS entry.
	 *
	 * @return string[]
	 */
	public static function curated_product_types(): array {
		return array_keys( self::ALLOWED_FIELDS );
	}

	/**
	 * Allowed status values per product type.
	 */
	private const ALLOWED_STATUSES = [
		'variation' => [ 'publish', 'private' ],
		'default'   => [ 'publish', 'draft', 'pending', 'private' ],
	];

	/**
	 * Allowed catalog visibility values.
	 */
	private const ALLOWED_CATALOG_VISIBILITY = [ 'visible', 'catalog', 'search', 'hidden' ];

	/**
	 * Allowed backorders values.
	 */
	private const ALLOWED_BACKORDERS = [ 'no', 'notify', 'yes' ];

	/**
	 * Allowed tax status values (#392) — WooCommerce's ProductTaxStatus set.
	 */
	private const ALLOWED_TAX_STATUSES = [ 'taxable', 'shipping', 'none' ];

	/**
	 * A variation's "Same as parent" tax class value (#392).
	 */
	private const TAX_CLASS_PARENT = 'parent';

	/**
	 * The Tax Class filter's token for Standard (#394). WooCommerce's own alias:
	 * set_tax_class() maps 'standard' to '', and Product_Helper::get_tax_classes()
	 * skips a class slugged 'standard', so the token can name no other class. ''
	 * itself cannot travel in a comma-separated param. TS twin:
	 * TAX_CLASS_FILTER_STANDARD in utils/tax-fields.ts.
	 */
	public const TAX_CLASS_FILTER_STANDARD = 'standard';

	/**
	 * All queryable product types: the WooCommerce natives plus every type a
	 * third-party plugin has registered via the product-type selector (e.g.
	 * 'bundle', 'subscription', 'composite'). The natives are merged in
	 * explicitly so a plugin that filters its own type out of
	 * wc_get_product_types() cannot hide native products from the grid.
	 *
	 * @return string[] Product type slugs.
	 */
	public static function get_known_product_types(): array {
		return array_values( array_unique( array_merge(
			[ 'simple', 'variable', 'grouped', 'external' ],
			array_map( 'strval', array_keys( wc_get_product_types() ) )
		) ) );
	}

	/**
	 * Variable-capable product types: 'variable' plus every registered type
	 * whose product class extends WC_Product_Variable (e.g. WC Subscriptions'
	 * 'variable-subscription'). These are the types whose rows carry variations
	 * the grid can count, interleave, and expand (#137 follow-up).
	 *
	 * Object-context checks use `instanceof \WC_Product_Variable` directly;
	 * this list serves the query paths (tax_query terms, SQL clauses) that run
	 * before any product object exists. Both derive from the same truth — the
	 * registered product class.
	 *
	 * Deliberately uncached: wc_get_product_types() is a filter call and
	 * get_product_classname() is cheap, and callers outside per-row loops keep
	 * the call count small.
	 *
	 * @return string[] Product type slugs.
	 */
	public static function get_variable_product_types(): array {
		$types = [ 'variable' ];

		foreach ( array_keys( wc_get_product_types() ) as $slug ) {
			$classname = \WC_Product_Factory::get_product_classname( 0, (string) $slug );
			if ( is_a( $classname, \WC_Product_Variable::class, true ) ) {
				$types[] = (string) $slug;
			}
		}

		return array_values( array_unique( $types ) );
	}

	/**
	 * Get paginated products.
	 *
	 * The page query selects the page's parent ids; the rows are built in chunks
	 * through stream_rows(), the export's and the bulk job's chunk loop (#390), so
	 * only the formatted rows accumulate and each chunk's hydration caches are
	 * released before the next. The chunks are sized by rows (next_page_chunk_size()),
	 * and when PHP has a memory limit, Page_Memory_Budget stops the build with a
	 * Page_Too_Large_Exception before a chunk that would not fit, instead of a fatal.
	 *
	 * @param int    $page
	 * @param int    $per_page
	 * @param bool   $include_variations
	 * @param array  $filters Optional filter criteria.
	 * @param string $orderby Sort column: 'id' (default) or any key of get_sort_specs().
	 * @param string $order   Sort direction: 'asc' or 'desc' (default).
	 * @param int[]  $pinned_ids Products the grid just created (#393): returned first,
	 *                           in this order, whether or not the filters match them,
	 *                           and moved up when they are on the page already.
	 *                           Not counted in `total`. See pinnable_parent_ids().
	 * @return array
	 * @throws Page_Too_Large_Exception When the page would not fit in the memory limit.
	 * @throws Query_Timeout_Exception When the page statement ran out of its time limit (#400).
	 * @throws Query_Failed_Exception When the page statement failed otherwise (#400).
	 */
	public function get_products(
		int $page = 1,
		int $per_page = 100,
		bool $include_variations = false,
		array $filters = [],
		string $orderby = 'id',
		string $order = 'desc',
		array $pinned_ids = []
	): array {
		// Detection scope for the postmeta index hint (see enter_postmeta_index_scope()).
		self::enter_postmeta_index_scope();
		try {
			$query_result = $this->get_products_wc_crud( $page, $per_page, $filters, $include_variations, self::QUERY_MODE_PAGE, $orderby, $order );

			$page_ids = array_map( 'intval', $query_result['products'] );
			$pinned   = $this->pinnable_parent_ids( $pinned_ids );
			if ( ! empty( $pinned ) ) {
				$page_ids = array_values( array_unique( array_merge( $pinned, $page_ids ) ) );
			}

			$child_sort = $include_variations ? self::resolve_child_sort( $orderby, $order ) : null;
			$formatted  = $this->build_page_rows( $page_ids, $include_variations, $filters, $child_sort );

			// The "across all pages, with variations" count is deliberately NOT part of
			// the page response (#274): it re-runs the whole filtered query unpaginated,
			// which roughly doubled the request under a variation-aware filter. The
			// client fetches it separately (get_variation_count()), keyed on the filters
			// only, so page and sort changes reuse it.
			return [
				'products'    => $formatted,
				'total'       => $query_result['total'],
				'total_pages' => $query_result['total_pages'],
				'page'        => $page,
				'per_page'    => $per_page,
			];
		} finally {
			self::leave_postmeta_index_scope();
		}
	}

	/**
	 * The pinned ids get_products() may put on top of a page (#393), in request
	 * order: top-level products (post type `product`) in one of the statuses the
	 * grid lists by default. A variation would format as a parent row, and trash,
	 * auto-drafts and missing ids are not products the grid shows; all are dropped.
	 *
	 * Deliberately nothing else: a pinned id skips everything the products query
	 * applies (the filters, but also its type default, a WPML language or a
	 * third-party pre_get_posts restriction). The ids come from the grid's own
	 * create / duplicate responses, on a route that requires manage_woocommerce.
	 *
	 * @param int[] $ids Requested ids (already positive and unique when they come
	 *                   from the REST route).
	 * @return int[]
	 */
	private function pinnable_parent_ids( array $ids ): array {
		$ids = Product_Helper::normalize_product_ids( $ids );
		if ( empty( $ids ) ) {
			return [];
		}

		_prime_post_caches( $ids, false, false );

		$pinnable = [];
		foreach ( $ids as $id ) {
			if ( 'product' === get_post_type( $id ) && in_array( get_post_status( $id ), self::DEFAULT_LIST_STATUSES, true ) ) {
				$pinnable[] = $id;
			}
		}
		return $pinnable;
	}

	/**
	 * Build the grid rows of one page of parent ids, chunk by chunk (#390).
	 *
	 * The same rows format_products_page() builds for the whole page in one pass:
	 * stream_rows() runs it per chunk and releases each chunk's object graph and
	 * runtime cache before the next, as the export does. The ref map and
	 * wcabe_g2_before_format_products span a chunk instead of the page; the output
	 * is identical.
	 *
	 * With a memory limit (Page_Memory_Budget::for_request() is not null), each
	 * chunk's JSON is measured and the budget is consulted between chunks: it
	 * throws Page_Too_Large_Exception when the next chunk would not fit.
	 *
	 * @param int[]      $ids                The page's parent ids, in page order.
	 * @param bool       $include_variations Interleave variations under their parents.
	 * @param array      $filters            Sanitized filters.
	 * @param array|null $child_sort         resolve_child_sort(), resolved once by the caller.
	 * @return array[] The page's rows.
	 * @throws Page_Too_Large_Exception When the next chunk would not fit in the memory limit.
	 */
	private function build_page_rows( array $ids, bool $include_variations, array $filters, ?array $child_sort ): array {
		if ( empty( $ids ) ) {
			return [];
		}

		$rows   = [];
		$budget = Page_Memory_Budget::for_request();
		if ( null !== $budget ) {
			$budget->start();
		}

		// The chunk just built: its size and where it started.
		$last = [
			'size'    => $include_variations ? self::PAGE_FIRST_CHUNK_VARIATIONS : self::PAGE_FIRST_CHUNK,
			'parents' => 0,
			'rows'    => 0,
		];

		$this->stream_rows(
			$ids,
			$include_variations,
			$filters,
			static function ( array $chunk_rows ) use ( &$rows, $budget ): void {
				if ( null !== $budget ) {
					// The response is JSON-encoded as a whole once the page is built:
					// its size is measured per chunk, never derived from memory use.
					$budget->record_json( strlen( (string) wp_json_encode( $chunk_rows ) ) );
				}
				foreach ( $chunk_rows as $row ) {
					$rows[] = $row;
				}
			},
			$last['size'],
			$child_sort,
			PHP_INT_MAX,
			static function ( int $parents_done, int $rows_done ) use ( $budget, $include_variations, &$last ): int {
				$chunk_parents = $parents_done - $last['parents'];
				$chunk_rows    = $rows_done - $last['rows'];

				// The larger of the page's rate and the last chunk's: a page sorted
				// by anything can move from small families to large ones.
				$rows_per_parent = max(
					$parents_done > 0 ? $rows_done / $parents_done : 0.0,
					$chunk_parents > 0 ? $chunk_rows / $chunk_parents : 0.0
				);

				$next = self::next_page_chunk_size( $rows_per_parent, $last['size'], $include_variations );
				if ( null !== $budget ) {
					$budget->between_chunks( $parents_done, $rows_done, (int) ceil( $rows_per_parent * $next ) );
				}

				$last = [
					'size'    => $next,
					'parents' => $parents_done,
					'rows'    => $rows_done,
				];
				return $next;
			}
		);

		return $rows;
	}

	/**
	 * Count the variation rows that the grid would add across ALL matching pages
	 * with include_variations on: the publish/private variations of every matching
	 * variable parent. The client adds this to the page response's `total` for the
	 * toolbar's "across all pages" figure.
	 *
	 * Served by its own route rather than get_products() (#274): it re-runs the
	 * filtered query unpaginated, and that cost belongs to the one request that
	 * needs it, not to every page and sort change.
	 *
	 * `is_approximate` is true when variation-level filters are active: the raw
	 * COUNT does not replicate variation_matches_filters(), so the figure is an
	 * upper bound. Under a Catalog Health check (#376) the figure is the check's
	 * published matching variations, the rows the variation gate keeps
	 * (count_health_variation_rows()), exact unless another variation-level
	 * filter is active; if that count fails, the upper bound is returned.
	 *
	 * @param array $filters Sanitized filters, as for get_products().
	 * @return array{variation_count: int, is_approximate: bool}|null Null when the
	 *         `wcabe_g2_compute_variation_total` filter disables the count.
	 * @throws Query_Timeout_Exception When the parent statement ran out of its time limit (#400).
	 * @throws Query_Failed_Exception When the parent statement failed otherwise (#400).
	 */
	public function get_variation_count( array $filters ): ?array {
		/**
		 * Whether to compute the "with variations" count for this filter set. Hosts
		 * that see measurable load from the extra query can switch it off.
		 *
		 * @param bool  $compute Default true.
		 * @param array $filters Sanitized filters.
		 */
		if ( ! (bool) apply_filters( 'wcabe_g2_compute_variation_total', true, $filters ) ) {
			return null;
		}

		// A products-only health check shows no variation rows (#367): the figure
		// is an exact zero, whatever matches.
		if ( isset( $filters['health_check'] ) && '' !== (string) $filters['health_check'] ) {
			$check = self::require_health_check( (string) $filters['health_check'] );
			if ( ! isset( $check['child'] ) || ! Health_Check_Registry::applies( $check ) ) {
				return [
					'variation_count' => 0,
					'is_approximate'  => false,
				];
			}

			// #376: the rows the variation gate keeps are exactly what the scan
			// counts (count_health_variation_rows()), so the figure is exact unless
			// another variation-level filter narrows the rows further. It runs under
			// the scan's statement budget: a timeout or a failure falls back to the
			// upper bound below, never to 0.
			$exact = $this->count_health_variation_rows( (string) $filters['health_check'], $filters, Health_Scan_Service::budget_ms() );
			if ( null === $exact['error'] ) {
				$others = $filters;
				unset( $others['health_check'] );
				return [
					'variation_count' => (int) $exact['count'],
					'is_approximate'  => $this->has_variation_meta_filters( $others ),
				];
			}
		}

		// Detection scope for the postmeta index hint (see enter_postmeta_index_scope()).
		self::enter_postmeta_index_scope();
		try {
			$variable_parent_ids = $this->get_matching_variable_parent_ids( $filters );

			// No variable parent matches: nothing to over-count, so the zero is exact.
			if ( empty( $variable_parent_ids ) ) {
				return [
					'variation_count' => 0,
					'is_approximate'  => false,
				];
			}

			return [
				'variation_count' => $this->count_renderable_variations( $variable_parent_ids ),
				'is_approximate'  => $this->has_variation_meta_filters( $filters ),
			];
		} finally {
			self::leave_postmeta_index_scope();
		}
	}

	/**
	 * How many products match the filters, as the products route counts them
	 * (grid rows: parents, not variations), without loading any (#367).
	 *
	 * The query is built through get_products_wc_crud() exactly as a page would be
	 * (QUERY_MODE_COUNT captures its SQL instead of running it) and counted as a
	 * statement of its own, so a failure is visible: inside wc_get_products() a
	 * killed statement would read as an empty, zero-total result.
	 *
	 * @param array $filters            Sanitized filters, as for get_products().
	 * @param bool  $include_variations As for get_products().
	 * @param int   $timeout_ms         Statement timeout in milliseconds; 0 for none.
	 * @return array{count: int|null, error: string|null} `error` is null, 'timeout'
	 *         (the statement timeout fired) or 'failed'; `count` is null with an error.
	 * @throws Filter_Match_Exception For an unknown health check or an extension's
	 *         failed match, as get_products() does.
	 * @throws \RuntimeException When a plugin rebuilt the products query and its
	 *         filters were lost (see the lost-token check in get_products_wc_crud()).
	 */
	public function count_products( array $filters, bool $include_variations, int $timeout_ms = 0 ): array {
		global $wpdb;

		return $this->count_over_products_query(
			$filters,
			$include_variations,
			$timeout_ms,
			static fn( string $request ): string => 'COUNT(*) AS wcabe_count FROM ( ' . $request . ' ) wcabe_counted',
			'Could not count the matching products.'
		);
	}

	/**
	 * How many variation rows a Catalog Health check adds under the products the
	 * filters match (#368): the published variations of those products that are
	 * variable and that the check's child predicate matches — the rows the grid
	 * shows with Include variations on. Counted over the products query itself,
	 * so it narrows like the grid (language, visibility).
	 *
	 * @param string $id         Check id (with a child predicate).
	 * @param array  $filters    Sanitized filters, including `health_check` => $id.
	 * @param int    $timeout_ms Statement timeout in milliseconds; 0 for none.
	 * @return array{count: int|null, error: string|null} As count_products().
	 * @throws Filter_Match_Exception For an unknown check, as count_products().
	 */
	public function count_health_variation_rows( string $id, array $filters, int $timeout_ms = 0 ): array {
		global $wpdb;
		$check = self::require_health_check( $id );
		if ( ! isset( $check['child'] ) || ! Health_Check_Registry::applies( $check ) ) {
			return [
				'count' => 0,
				'error' => null,
			];
		}
		$child       = self::health_predicate( $check, 'child' );
		$is_variable = self::sql_has_product_type( $wpdb, self::get_variable_product_types() );

		return $this->count_over_products_query(
			$filters,
			true,
			$timeout_ms,
			static fn( string $request ): string => "COUNT(*) AS wcabe_count FROM {$wpdb->posts}"
				. " INNER JOIN {$wpdb->posts} c ON c.post_parent = {$wpdb->posts}.ID"
				. " AND c.post_type = 'product_variation' AND c.post_status = 'publish'"
				. " WHERE {$wpdb->posts}.ID IN ( SELECT wcabe_parents.ID FROM ( {$request} ) wcabe_parents )"
				. " AND {$is_variable} AND ( {$child} )",
			'Could not count the variation rows of a health check.'
		);
	}

	/**
	 * Build the products query for $filters without running it (QUERY_MODE_COUNT)
	 * and run `SELECT {$select( $request )}` over its SQL as a statement of its
	 * own, under the statement timeout. A failure is an error, never 0.
	 *
	 * @param callable(string): string $select Builds the select list and the rest of
	 *                                         the statement from the captured SQL.
	 * @return array{count: int|null, error: string|null}
	 */
	private function count_over_products_query( array $filters, bool $include_variations, int $timeout_ms, callable $select, string $on_error ): array {
		global $wpdb;

		self::enter_postmeta_index_scope();
		try {
			$result = $this->get_products_wc_crud( 1, -1, $filters, $include_variations, self::QUERY_MODE_COUNT );

			// The filters provably match nothing (an early return before any query).
			if ( ! empty( $result['empty'] ) ) {
				return [
					'count' => 0,
					'error' => null,
				];
			}

			$request = (string) ( $result['request'] ?? '' );
			if ( '' === $request ) {
				return [
					'count' => null,
					'error' => 'failed',
				];
			}

			list( $prefix, $hint ) = self::statement_timeout_hint( $timeout_ms, (string) $wpdb->db_server_info() );
			$timed_out             = false;
			$rows                  = self::run_chunk_query( $prefix . 'SELECT' . $hint . ' ' . $select( $request ), $on_error, $timed_out );
		} finally {
			self::leave_postmeta_index_scope();
		}

		if ( null === $rows ) {
			return [
				'count' => null,
				'error' => $timed_out ? 'timeout' : 'failed',
			];
		}

		return [
			'count' => (int) ( $rows[0]->wcabe_count ?? 0 ),
			'error' => null,
		];
	}

	/**
	 * Whether a server error message is a statement timeout: MySQL's
	 * ER_QUERY_TIMEOUT 3024 ("… maximum statement execution time exceeded",
	 * MAX_EXECUTION_TIME) or MariaDB's ER_STATEMENT_TIMEOUT 1969 ("… (max_statement_time
	 * exceeded)"). Read from the message, not the error number: Free makes no
	 * direct mysqli call (#378, WP.org Plugin Check). A server with translated
	 * messages reads as an ordinary failure — still an error, never a count.
	 */
	public static function is_statement_timeout_error( string $message ): bool {
		$message = strtolower( $message );
		return str_contains( $message, 'maximum statement execution time exceeded' )
			|| str_contains( $message, 'max_statement_time exceeded' );
	}

	/**
	 * The statement-timeout syntax for this server, as [ prefix, hint ]: MySQL
	 * 5.7.8+ takes an optimizer hint after SELECT, MariaDB 10.1.2+ a SET STATEMENT
	 * prefix (in seconds); anything else gets none (the statement runs to the end).
	 * Pure, so the three cases are testable without three servers.
	 *
	 * @param int    $timeout_ms  Milliseconds; 0 or less for none.
	 * @param string $server_info $wpdb->db_server_info().
	 * @return array{0: string, 1: string}
	 */
	public static function statement_timeout_hint( int $timeout_ms, string $server_info ): array {
		if ( $timeout_ms <= 0 ) {
			return [ '', '' ];
		}
		if ( false !== stripos( $server_info, 'mariadb' ) ) {
			if ( preg_match( '/(\d+)\.(\d+)\.(\d+)-MariaDB/i', $server_info, $m ) && version_compare( "{$m[1]}.{$m[2]}.{$m[3]}", '10.1.2', '>=' ) ) {
				return [ 'SET STATEMENT max_statement_time=' . rtrim( rtrim( sprintf( '%.3F', $timeout_ms / 1000 ), '0' ), '.' ) . ' FOR ', '' ];
			}
			return [ '', '' ];
		}
		if ( preg_match( '/^(\d+)\.(\d+)\.(\d+)/', $server_info, $m ) && version_compare( "{$m[1]}.{$m[2]}.{$m[3]}", '5.7.8', '>=' ) ) {
			return [ '', ' /*+ MAX_EXECUTION_TIME(' . $timeout_ms . ') */' ];
		}
		return [ '', '' ];
	}

	/**
	 * The statement prefix that turns MariaDB's split materialization off, for a
	 * server whose `@@optimizer_switch` lists `split_materialized=on`; '' for any
	 * other value (MySQL lists no such flag, an admin may have turned it off).
	 *
	 * Why (#399): MariaDB 10.3+ may run the family-extreme table `wcabe_sort_child`
	 * (#247) as a LATERAL DERIVED table, refilled once per product, and rebuild the
	 * grouped meta table nested inside it (sql_join_first_meta()) on every refill.
	 * A Stock Qty sort over ~15k products took 10–20 minutes on a customer's host;
	 * at 2,000 products in a MariaDB 10.11 bench the page took 72 s plain and 29 ms
	 * with this prefix, same rows and FOUND_ROWS(). With the flag off MariaDB
	 * materializes the table once, the plan MySQL uses.
	 *
	 * Every server that lists the flag supports SET STATEMENT (MariaDB 10.1.2+), so
	 * no version parsing. Pure, so it is testable on a MySQL test database.
	 */
	public static function split_materialized_off_prefix( string $optimizer_switch ): string {
		return 1 === preg_match( '/(?:^|,)\s*split_materialized=on\s*(?:,|$)/', $optimizer_switch )
			? "SET STATEMENT optimizer_switch='split_materialized=off' FOR "
			: '';
	}

	/**
	 * The split-materialization prefix for this connection (#399), or '' when it
	 * must not be used: the `wcabe_g2_sql_split_materialized_off` kill switch is
	 * not exactly true, the server does not list the flag as on, or it rejects the
	 * prefixed probe (a proxy or read/write splitter that refuses SET STATEMENT).
	 * Any failed read means ''. The products query has no error signal, so a
	 * prefix the server rejects would come back as an empty page.
	 *
	 * $found_rows (page mode): WP_Query reads the total with `SELECT FOUND_ROWS()`
	 * after the prefixed statement. HyperDB and LudicrousDB keep that result only
	 * after a statement that STARTS with `SELECT SQL_CALC_FOUND_ROWS`, so on those
	 * drop-ins the prefix would turn every total into 0. The probe then runs that
	 * exact path and requires FOUND_ROWS() to count both of its rows. The ids
	 * modes read no total, so they keep the plain probe.
	 *
	 * Not cached: at most three trivial reads per affected sorted query build.
	 */
	private static function split_materialized_prefix( bool $found_rows = false ): string {
		if ( true !== apply_filters( 'wcabe_g2_sql_split_materialized_off', true ) ) {
			return '';
		}

		$rows   = self::run_chunk_query( 'SELECT @@optimizer_switch AS wcabe_optimizer_switch', 'Could not read the optimizer switches.' );
		$prefix = null === $rows ? '' : self::split_materialized_off_prefix( (string) ( $rows[0]->wcabe_optimizer_switch ?? '' ) );
		if ( '' === $prefix ) {
			return '';
		}

		return self::statement_decoration_accepted( $prefix, '', $found_rows, 'SET STATEMENT optimizer_switch' ) ? $prefix : '';
	}

	/**
	 * Whether the server accepts a statement decorated with $prefix (a SET STATEMENT
	 * prefix) and $hint (an optimizer hint after SELECT), probed with a trivial
	 * statement through run_chunk_query(). Shared by the #399 split-materialization
	 * prefix and the #400 time limit; with an empty hint it runs #399's probe
	 * statements byte for byte.
	 *
	 * $found_rows (page mode): WP_Query reads the total with `SELECT FOUND_ROWS()`
	 * right after the decorated statement. HyperDB and LudicrousDB keep that result
	 * only after a statement that STARTS with `SELECT SQL_CALC_FOUND_ROWS`, which
	 * either decoration breaks, so the probe runs that exact path and requires
	 * FOUND_ROWS() to count both of its rows. The ids modes read no total.
	 *
	 * @param string $prefix     '' or `SET STATEMENT … FOR `.
	 * @param string $hint       '' or ` /*+ … *\/` (leading space).
	 * @param bool   $found_rows Probe the SQL_CALC_FOUND_ROWS / FOUND_ROWS() path.
	 * @param string $label      What is probed, for the debug log.
	 */
	private static function statement_decoration_accepted( string $prefix, string $hint, bool $found_rows, string $label ): bool {
		$refused = 'The server refused ' . $label . '.';
		if ( ! $found_rows ) {
			return null !== self::run_chunk_query( $prefix . 'SELECT' . $hint . ' 1 AS wcabe_probe', $refused );
		}

		$probe = self::run_chunk_query(
			$prefix . 'SELECT' . $hint . ' SQL_CALC_FOUND_ROWS 1 AS wcabe_probe FROM ( SELECT 1 AS n UNION ALL SELECT 2 ) wcabe_probe_rows LIMIT 1',
			$refused
		);
		if ( null === $probe ) {
			return false;
		}
		$found = self::run_chunk_query( 'SELECT FOUND_ROWS() AS wcabe_found_rows', 'Could not read FOUND_ROWS() after ' . $label . '.' );

		return null !== $found && 2 === (int) ( $found[0]->wcabe_found_rows ?? 0 );
	}

	/**
	 * The statement time limit of the products query in $context, in milliseconds;
	 * 0 for none (#400). One of 'page' (the grid page), 'ids' (a bulk job's frozen
	 * parents and the CSV export's selection) or 'variation_count' (the "with
	 * variations" total's parent list).
	 */
	public static function products_query_timeout_ms( string $context ): int {
		/**
		 * Filter the statement time limit of the products query, in milliseconds.
		 * A statement that runs out is stopped by the database server and reported
		 * as a `wcabe_g2_query_timeout` error, never as an empty result. 0 turns the
		 * limit off: the statement then runs as WordPress runs it, without limit.
		 *
		 * @param int    $ms      Default Product_Service::PRODUCTS_QUERY_TIMEOUT_MS (20000).
		 * @param string $context 'page', 'ids' or 'variation_count'.
		 */
		return max( 0, (int) apply_filters( 'wcabe_g2_products_query_timeout_ms', self::PRODUCTS_QUERY_TIMEOUT_MS, $context ) );
	}

	/**
	 * The time-limit decoration of the products statement for this connection, as
	 * [ prefix, hint ] (statement_timeout_hint()), or [ '', '' ] when there is none:
	 * no limit, a server without the syntax, or a refused probe
	 * (statement_decoration_accepted()). Not cached, like the #399 prefix: at most
	 * two trivial statements per limited query build.
	 *
	 * @return array{0: string, 1: string}
	 */
	private static function products_query_time_limit( int $timeout_ms, bool $found_rows ): array {
		global $wpdb;
		list( $prefix, $hint ) = self::statement_timeout_hint( $timeout_ms, (string) $wpdb->db_server_info() );
		if ( '' === $prefix && '' === $hint ) {
			return [ '', '' ];
		}
		return self::statement_decoration_accepted( $prefix, $hint, $found_rows, 'the statement time limit' )
			? [ $prefix, $hint ]
			: [ '', '' ];
	}

	/**
	 * Merge SET STATEMENT prefixes into one (#400): a statement takes a single
	 * `SET STATEMENT a=1, b=2 FOR`, so the #399 optimizer switch and the MariaDB
	 * time limit share it. Empty prefixes are skipped; each non-empty one must be
	 * exactly `SET STATEMENT <assignments> FOR ` as this class builds it. Pure.
	 *
	 * @param string ...$prefixes `SET STATEMENT … FOR ` or ''.
	 * @return string The merged prefix, or '' when every input is empty.
	 * @throws \InvalidArgumentException For a non-empty input of another shape.
	 */
	public static function merge_set_statement_prefixes( string ...$prefixes ): string {
		$assignments = [];
		foreach ( $prefixes as $prefix ) {
			if ( '' === $prefix ) {
				continue;
			}
			if ( 1 !== preg_match( '/^SET STATEMENT (.+) FOR $/s', $prefix, $m ) ) {
				throw new \InvalidArgumentException( 'Not a SET STATEMENT prefix: ' . esc_html( $prefix ) );
			}
			$assignments[] = $m[1];
		}
		return empty( $assignments ) ? '' : 'SET STATEMENT ' . implode( ', ', $assignments ) . ' FOR ';
	}

	/**
	 * $request with $hint right after its leading SELECT keyword, the only place
	 * MySQL reads an optimizer hint (`SELECT /*+ MAX_EXECUTION_TIME(n) *\/
	 * SQL_CALC_FOUND_ROWS …`). A statement that does not start with SELECT, or an
	 * empty hint, is returned unchanged. Pure.
	 */
	public static function add_select_hint( string $request, string $hint ): string {
		if ( '' === $hint || 1 !== preg_match( '/^(\s*SELECT)(?=\s)/i', $request, $m ) ) {
			return $request;
		}
		return $m[1] . $hint . substr( $request, strlen( $m[1] ) );
	}

	/**
	 * The products statement to run under the time limit (#400): WP_Query's final
	 * $request with the limit added, merged into the #399 prefix when $request
	 * carries exactly that one. Null when $request is anything else (another plugin
	 * rewrote it): WP then runs it itself, without the limit, as before. Pure.
	 *
	 * @param string $request      WP_Query::$request at posts_pre_query.
	 * @param string $split_prefix This invocation's #399 prefix, or ''.
	 * @param string $time_prefix  products_query_time_limit()'s prefix, or ''.
	 * @param string $time_hint    products_query_time_limit()'s hint, or ''.
	 */
	public static function time_limited_statement( string $request, string $split_prefix, string $time_prefix, string $time_hint ): ?string {
		$own_prefix = '';
		if ( '' !== $split_prefix && str_starts_with( $request, $split_prefix ) ) {
			$own_prefix = $split_prefix;
			$request    = substr( $request, strlen( $split_prefix ) );
		}
		if ( 1 !== preg_match( '/^\s*SELECT\s/i', $request ) ) {
			return null;
		}
		return self::merge_set_statement_prefixes( $own_prefix, $time_prefix ) . self::add_select_hint( $request, $time_hint );
	}

	/**
	 * Run the products query's own statement (#400), as WP_Query runs it: through
	 * `$wpdb->get_col()` (which, unlike a bare query(), skips the invalid-text strip
	 * for safe collations), errors suppressed. Read-only: WP_Query's SELECT with a
	 * time limit added (documented exception to the direct-SQL rule, PHP Backend
	 * rule 3). wpdb is flushed first, so a previous statement's error or result
	 * cannot be read as this one's. A `query` filter that empties the SQL makes
	 * wpdb return before it runs anything or records an error; the final SQL is
	 * read through a `query` listener at PHP_INT_MAX, so an emptied statement
	 * counts as failed, never as an empty result. (Read there rather than from
	 * `last_query`, which a db.php drop-in need not set.)
	 *
	 * Never throws: it runs inside posts_pre_query, and an exception through
	 * apply_filters() would leave $wp_current_filter wrong for the rest of the
	 * request. A throwing `query` filter is caught and returned; the hook names its
	 * unwinding left on $wp_current_filter are removed, so doing_filter() reads
	 * right afterwards.
	 *
	 * @return array{ids: array, error: string, elapsed_ms: float, thrown: ?\Throwable}
	 *         `ids` is [] unless the statement succeeded; `error` is wpdb's last error.
	 */
	private static function run_products_statement( string $sql ): array {
		global $wpdb, $wp_current_filter;
		$wpdb->flush();
		$was_suppressed = $wpdb->suppress_errors( true );
		$filter_depth   = is_array( $wp_current_filter ) ? count( $wp_current_filter ) : 0;
		$observed       = false;
		$final_sql      = null;
		$observe        = static function ( $query ) use ( &$observed, &$final_sql ) {
			if ( ! $observed ) {
				$observed  = true;
				$final_sql = $query;
			}
			return $query;
		};
		$started        = microtime( true );
		$ids            = [];
		$thrown         = null;
		add_filter( 'query', $observe, PHP_INT_MAX );
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- WP_Query's own final statement for this invocation (built by WP_Query and this class's filters), with a time limit added; WP_Query would run the same get_col() and its query cache is bypassed on purpose (see get_products_wc_crud()).
			$ids = $wpdb->get_col( $sql );
		} catch ( \Throwable $e ) {
			$thrown = $e;
			if ( is_array( $wp_current_filter ) && count( $wp_current_filter ) > $filter_depth ) {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- removes only the names the caught exception's unwinding left behind, above this call's depth.
				$wp_current_filter = array_slice( $wp_current_filter, 0, $filter_depth );
			}
		} finally {
			remove_filter( 'query', $observe, PHP_INT_MAX );
			$wpdb->suppress_errors( $was_suppressed );
		}
		$error = null === $thrown ? (string) $wpdb->last_error : '';
		if ( null === $thrown && '' === $error && $observed && ! $final_sql ) {
			$error = 'The products statement did not run: a query filter emptied it.';
		}

		return [
			'ids'        => ( null === $thrown && '' === $error ) ? $ids : [],
			'error'      => $error,
			'elapsed_ms' => ( microtime( true ) - $started ) * 1000,
			'thrown'     => $thrown,
		];
	}

	/**
	 * Turn a failed run_products_statement() into an exception (#400): the
	 * Throwable it caught, a Query_Timeout_Exception when the server stopped the
	 * statement (its message, or a failure after at least 90% of the limit, which
	 * covers servers whose messages are translated), otherwise a
	 * Query_Failed_Exception. A successful run returns.
	 *
	 * @param array  $run        run_products_statement()'s result.
	 * @param int    $timeout_ms The limit the statement ran under.
	 * @param string $orderby    The sort column, '' when unsorted.
	 * @throws \Throwable The caught one, rethrown.
	 * @throws Query_Timeout_Exception When the statement timed out.
	 * @throws Query_Failed_Exception When it failed otherwise.
	 */
	private static function throw_if_products_statement_failed( array $run, int $timeout_ms, string $orderby ): void {
		if ( null !== $run['thrown'] ) {
			throw $run['thrown'];
		}
		if ( '' === $run['error'] ) {
			return;
		}
		if ( self::is_statement_timeout_error( $run['error'] ) || $run['elapsed_ms'] >= 0.9 * $timeout_ms ) {
			// The sort id goes back to the browser verbatim in the REST error's data, where the
			// grid matches it to a column header; escaping would change ids with ' or & (custom
			// meta keys). The exception message is never printed as HTML.
			throw new Query_Timeout_Exception( (int) $timeout_ms, $orderby ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- see above.
		}
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG && function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->warning( 'WCABE G2: the products query failed. ' . $run['error'], [ 'source' => 'wcabe-g2' ] );
		}
		throw new Query_Failed_Exception( $run['error'] ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a database error message for the REST error's `detail` (JSON) and the log, never HTML.
	}

	/**
	 * Run $fn inside a postmeta index detection scope (see
	 * enter_postmeta_index_scope()), for services outside this class that build
	 * predicates with sql_postmeta_by_post_id() — the Catalog Health scan and the
	 * bulk-job row gate (#367).
	 *
	 * @template T
	 * @param callable(): T $fn
	 * @return T
	 */
	public static function in_postmeta_index_scope( callable $fn ) {
		self::enter_postmeta_index_scope();
		try {
			return $fn();
		} finally {
			self::leave_postmeta_index_scope();
		}
	}

	/**
	 * The WHERE predicate of a Catalog Health check (#367): the row's own problem,
	 * OR a variable row with a published variation that has it. A check that does
	 * not apply on this site matches nothing.
	 *
	 * @param string $id Check id.
	 * @return string
	 * @throws Filter_Match_Exception When no check has that id.
	 */
	private static function health_check_clause( string $id ): string {
		global $wpdb;

		$check = self::require_health_check( $id );
		if ( ! Health_Check_Registry::applies( $check ) ) {
			return '1 = 0';
		}

		$parts = [];
		if ( isset( $check['own'] ) ) {
			$parts[] = '( ' . self::health_predicate( $check, 'own' ) . ' )';
		}
		if ( isset( $check['child'] ) ) {
			$parts[] = '( ' . self::sql_has_product_type( $wpdb, self::get_variable_product_types() )
				. " AND EXISTS ( SELECT 1 FROM {$wpdb->posts} c WHERE c.post_parent = {$wpdb->posts}.ID"
				. " AND c.post_type = 'product_variation' AND c.post_status = 'publish'"
				. ' AND ( ' . self::health_predicate( $check, 'child' ) . ' ) ) )';
		}

		return '( ' . implode( ' OR ', $parts ) . ' )';
	}

	/**
	 * A check's own or child predicate. An extension's callback that returns
	 * anything but a non-empty string would turn into broken SQL (an empty grid
	 * while the count fails), so it is refused here instead.
	 *
	 * @param array<string, mixed> $check The check.
	 * @param string               $slot  'own' or 'child'.
	 * @return string
	 * @throws Filter_Match_Exception When the predicate is not a non-empty string.
	 */
	private static function health_predicate( array $check, string $slot ): string {
		global $wpdb;
		$sql = call_user_func( $check[ $slot ], $wpdb );
		if ( ! is_string( $sql ) || '' === trim( $sql ) ) {
			throw new Filter_Match_Exception(
				esc_html( sprintf( 'The health check "%s" returned no %s predicate.', sanitize_key( (string) $check['id'] ), $slot ) )
			);
		}
		return $sql;
	}

	/**
	 * The registered check with this id.
	 *
	 * @param string $id Check id.
	 * @return array<string, mixed>
	 * @throws Filter_Match_Exception When no check has that id.
	 */
	private static function require_health_check( string $id ): array {
		$check = Health_Check_Registry::get( $id );
		if ( null === $check ) {
			throw new Filter_Match_Exception(
				esc_html( sprintf( 'Unknown health check "%s".', sanitize_key( $id ) ) )
			);
		}
		return $check;
	}

	/**
	 * Which of these variations have the check's problem (#367): the published
	 * ones its child predicate matches. A check without a child predicate, or one
	 * that does not apply, has none. Chunked on the child ids, like the narrowing
	 * query (never on post_parent: a woocommerce_get_children filter may list a
	 * child under another parent).
	 *
	 * @param string $id            Check id.
	 * @param int[]  $variation_ids Variation ids.
	 * @return array<int, true> The matching ids, as keys.
	 * @throws Filter_Match_Exception When no check has that id, or the read fails.
	 */
	public static function health_check_variation_members( string $id, array $variation_ids ): array {
		global $wpdb;

		$check = self::require_health_check( $id );
		$ids   = array_values( array_unique( array_filter( array_map( 'intval', $variation_ids ), static fn( int $v ): bool => $v > 0 ) ) );
		if ( empty( $ids ) || ! isset( $check['child'] ) || ! Health_Check_Registry::applies( $check ) ) {
			return [];
		}

		$members = [];
		return self::in_postmeta_index_scope(
			static function () use ( $wpdb, $check, $ids, &$members ): array {
				$predicate = self::health_predicate( $check, 'child' );
				foreach ( array_chunk( $ids, 500 ) as $chunk ) {
					$rows = self::run_chunk_query(
						"SELECT /* wcabe_g2_health_gate */ c.ID FROM {$wpdb->posts} c WHERE c.ID IN ( " . implode( ',', $chunk ) . ' )'
						. " AND c.post_type = 'product_variation' AND c.post_status = 'publish' AND ( {$predicate} )",
						'Could not evaluate the health check for variations.'
					);
					if ( null === $rows ) {
						throw new Filter_Match_Exception( esc_html__( 'Could not evaluate the health check. Please try again.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ) );
					}
					foreach ( $rows as $row ) {
						$members[ (int) $row->ID ] = true;
					}
				}
				return $members;
			}
		);
	}

	/**
	 * Which of these products (simple products and parents) have the check's
	 * problem themselves (#367): its own predicate over their ids. A check
	 * without an own predicate, or one that does not apply, has none.
	 *
	 * @param string $id          Check id.
	 * @param int[]  $product_ids Product ids.
	 * @return array<int, true> The matching ids, as keys.
	 * @throws Filter_Match_Exception When no check has that id, or the read fails.
	 */
	public static function health_check_product_members( string $id, array $product_ids ): array {
		global $wpdb;

		$check = self::require_health_check( $id );
		$ids   = array_values( array_unique( array_filter( array_map( 'intval', $product_ids ), static fn( int $v ): bool => $v > 0 ) ) );
		if ( empty( $ids ) || ! isset( $check['own'] ) || ! Health_Check_Registry::applies( $check ) ) {
			return [];
		}

		$members = [];
		return self::in_postmeta_index_scope(
			static function () use ( $wpdb, $check, $ids, &$members ): array {
				$predicate = self::health_predicate( $check, 'own' );
				foreach ( array_chunk( $ids, 500 ) as $chunk ) {
					$rows = self::run_chunk_query(
						"SELECT /* wcabe_g2_health_own */ {$wpdb->posts}.ID FROM {$wpdb->posts} WHERE {$wpdb->posts}.ID IN ( " . implode( ',', $chunk ) . ' )'
						. " AND ( {$predicate} )",
						'Could not evaluate the health check for products.'
					);
					if ( null === $rows ) {
						throw new Filter_Match_Exception( esc_html__( 'Could not evaluate the health check. Please try again.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ) );
					}
					foreach ( $rows as $row ) {
						$members[ (int) $row->ID ] = true;
					}
				}
				return $members;
			}
		);
	}

	/**
	 * Narrow each parent's children to the variations that have the check's
	 * problem (#367). A parent left with none keeps an empty list, never an unset
	 * key (which would re-expand to every child).
	 *
	 * @param array<int, int[]> $children_map Parent id => child ids.
	 * @param string            $id           Check id.
	 * @return array<int, int[]>
	 */
	private function gate_children_by_health_check( array $children_map, string $id ): array {
		$all = [];
		foreach ( $children_map as $children ) {
			foreach ( (array) $children as $child ) {
				$all[] = (int) $child;
			}
		}
		$members = self::health_check_variation_members( $id, $all );

		foreach ( $children_map as $parent => $children ) {
			$children_map[ $parent ] = array_values(
				array_filter( (array) $children, static fn( $child ): bool => isset( $members[ (int) $child ] ) )
			);
		}
		return $children_map;
	}

	/**
	 * Format one chunk of WC_Product objects into grid rows — the shared half of
	 * get_products() (the grid) and the row streams (stream_products() for the
	 * export, stream_parent_rows() for a bulk job), which differ only in how they
	 * SELECT the parents. All three reach it through stream_rows(), one chunk at a
	 * time (the grid since #390), so everything below spans a chunk, not a page.
	 *
	 * Fires wcabe_g2_before_format_products for the page, primes the attachment
	 * caches in batch, formats each product against ONE shared ref map, and (when
	 * interleaving) hands the page to expand_variations(). The priming calls are
	 * load-bearing — see the notes inline.
	 *
	 * @param \WC_Product[] $wc_products        The page, in output order.
	 * @param bool          $include_variations Interleave variations under their parents.
	 * @param array         $filters            Sanitized filters (variation narrowing).
	 * @param array|null    $child_sort         resolve_child_sort() for the request's sort,
	 *                                          resolved ONCE by the caller (the spec table
	 *                                          is not memoised; the export calls this per
	 *                                          chunk). Null keeps WooCommerce's child order.
	 * @return array[] Formatted rows.
	 */
	private function format_products_page( array $wc_products, bool $include_variations, array $filters, ?array $child_sort = null ): array {
		// Allow Pro to prime caches before per-product formatting.
		$product_ids = array_map( fn( $p ) => $p->get_id(), $wc_products );
		do_action( 'wcabe_g2_before_format_products', $product_ids );

		// Prime the post cache for every attachment ID referenced on this page — the
		// gallery IDs and each product's featured image — in a single query, so that
		// wp_get_attachment_image_url() and get_image_upload_date() inside
		// format_product() hit the object cache instead of making individual DB
		// queries (N+1 prevention).
		$attachment_ids_to_prime = [];
		foreach ( $wc_products as $product ) {
			$gids = $product->get_gallery_image_ids();
			if ( ! empty( $gids ) ) {
				array_push( $attachment_ids_to_prime, ...$gids );
			}
			// Both contexts: view feeds wp_get_attachment_image_url() (thumbnail_url),
			// edit/raw feeds get_image_upload_date() (image_date). They differ only
			// when a plugin hooks woocommerce_product_get_image_id; array_unique
			// below collapses them on every other site.
			$featured_id = (int) $product->get_image_id();
			if ( $featured_id > 0 ) {
				$attachment_ids_to_prime[] = $featured_id;
			}
			$raw_featured_id = (int) $product->get_image_id( 'edit' );
			if ( $raw_featured_id > 0 && $raw_featured_id !== $featured_id ) {
				$attachment_ids_to_prime[] = $raw_featured_id;
			}
		}
		if ( ! empty( $attachment_ids_to_prime ) ) {
			_prime_post_caches( array_unique( $attachment_ids_to_prime ), false, false );
		}

		// Batch-resolve every upsell/cross-sell ref on the page in one pass. Returns []
		// (and primes nothing) when no product on the page has refs, so stores that don't
		// use these fields pay nothing. Must be passed into format_product() explicitly —
		// array_map() would only pass one arg, and the null fallback would resolve each
		// product's refs individually, i.e. the N+1 this exists to prevent.
		$ref_map = Product_Helper::build_product_ref_map( $wc_products );

		$formatted = array_map(
			static fn( $product ) => Product_Helper::format_product( $product, $ref_map ),
			$wc_products
		);

		if ( $include_variations ) {
			$formatted = $this->expand_variations( $wc_products, $formatted, $filters, $child_sort );
		}

		return $formatted;
	}

	/**
	 * The grid's variation expansion: each variable parent of a page followed by
	 * the variations the grid lists under it, in display order.
	 *
	 * Collects the children, pre-narrows them in SQL (#218), orders them for the
	 * sort (#247), primes what survives, then lets interleave_variations() apply
	 * variation_matches_filters() and the own-SKU rule and emit the rows. Every
	 * grid row source runs through here (via format_products_page()), so the grid,
	 * the export and a bulk job (stream_parent_rows(), #295) list the same
	 * variations.
	 *
	 * @param \WC_Product[] $wc_products The page, in output order.
	 * @param array[]       $formatted   Their formatted rows, same order: the expansion
	 *                                   reads each parent's variation_count and own SKU
	 *                                   from them (after wcabe_g2_format_product).
	 * @param array         $filters     Sanitized filters (variation narrowing).
	 * @param array|null    $child_sort  resolve_child_sort(), resolved once by the caller.
	 * @return array[] The page's rows with the variations interleaved.
	 */
	private function expand_variations( array $wc_products, array $formatted, array $filters, ?array $child_sort ): array {
		// Batch-prime variation caches to prevent N+1 queries.
		// format_product() already called get_children() for variation_count,
		// so this second get_children() call returns from WC's internal cache.
		$children_map = [];
		foreach ( $wc_products as $product ) {
			// instanceof, not is_type('variable'): third-party variable
			// subclasses (variable-subscription, …) carry variations too (#137).
			if ( $product instanceof \WC_Product_Variable ) {
				$children_map[ $product->get_id() ] = $product->get_children();
			}
		}

		// Pre-filter in SQL BEFORE priming: drop the children that provably
		// cannot pass variation_matches_filters(), so only candidates are primed
		// and hydrated (#218). PHP remains the authoritative gate afterwards —
		// the rendered rows are unchanged, only the hydration volume drops.
		$child_spec = $this->resolve_variation_child_spec( $filters );
		if (
			null !== $child_spec
			/**
			 * Filters whether variations are pre-narrowed in SQL before hydration.
			 *
			 * Default true. The pre-filter compares STORED meta, while the PHP gate
			 * compares what WooCommerce REPORTS; the two agree on every core path,
			 * but a plugin that alters a variation's reported value through a
			 * view-context getter filter, or redirects meta reads (WPML-style),
			 * could make a stored value fail here for a child PHP would keep.
			 * Return false to hydrate every child of every parent on the page
			 * and let variation_matches_filters() alone decide.
			 *
			 * @param bool  $narrow  Whether to run the SQL pre-filter.
			 * @param array $filters The active filters.
			 */
			&& (bool) apply_filters( 'wcabe_g2_sql_narrow_variations', true, $filters )
		) {
			$children_map = $this->narrow_children_by_sql( $children_map, $child_spec );
		}

		// Catalog Health gate (#367): under a matching parent only the variations
		// that have the problem. Not an optimisation like the narrowing above, so
		// not behind its kill switch: it decides which rows exist.
		if ( isset( $filters['health_check'] ) && '' !== (string) $filters['health_check'] ) {
			$children_map = $this->gate_children_by_health_check( $children_map, (string) $filters['health_check'] );
		}

		// Order each parent's surviving children by the sort column's displayed
		// value (#247) — after narrowing (fewer ids per chunk), before priming
		// (hydration order is display order).
		$children_map = $this->order_children_map( $children_map, $child_sort, $filters );

		$variation_ids_to_prime = [];
		foreach ( $children_map as $children ) {
			if ( ! empty( $children ) ) {
				array_push( $variation_ids_to_prime, ...$children );
			}
		}
		if ( ! empty( $variation_ids_to_prime ) ) {
			$unique_variation_ids = array_unique( $variation_ids_to_prime );

			// Primes post objects, postmeta, and object term caches in ~3 batch
			// queries. Uses both flags = true intentionally: WC's data store reads
			// ALL postmeta per product (not specific keys), and extensions reading
			// from term/post-meta caches benefit from this priming.
			// Do not "optimize" to targeted key-specific priming — it would break
			// the broad cache coverage and cause individual queries to reappear.
			_prime_post_caches( $unique_variation_ids, true, true );

			// Prime attachment post caches for variation images so
			// wp_get_attachment_image_url() inside format_variation() doesn't
			// trigger per-image DB queries.
			$this->prime_variation_image_caches( $unique_variation_ids );
		}

		return $this->interleave_variations( $formatted, $filters, $children_map, $child_sort );
	}

	/**
	 * Get variations for a specific product.
	 *
	 * @param int $product_id
	 * @return array|\WP_Error
	 */
	public function get_variations( int $product_id, string $orderby = 'id', string $order = 'desc' ) {
		// Detection scope for the postmeta index hint (see enter_postmeta_index_scope()).
		self::enter_postmeta_index_scope();
		try {
			$product = wc_get_product( $product_id );

			if ( ! $product ) {
				return new \WP_Error(
					'product_not_found',
					__( 'Product not found.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
					[ 'status' => 404 ]
				);
			}

			// instanceof, not is_type('variable'): accepts third-party variable
			// subclasses (variable-subscription, …) whose children are real
			// variations (#137).
			if ( ! $product instanceof \WC_Product_Variable ) {
				return new \WP_Error(
					'not_variable',
					__( 'Product is not a variable product.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
					[ 'status' => 400 ]
				);
			}

			$children = $product->get_children();

			// Same child ordering as the interleaved page (#247): the expand-mode
			// endpoint must show the variations in the grid's active sort.
			$child_sort = self::resolve_child_sort( $orderby, $order );
			$children   = $this->order_children_map( [ $product_id => $children ], $child_sort, [] )[ $product_id ] ?? $children;

			// Primes post objects, postmeta, and object term caches in ~3 batch
			// queries. Uses both flags = true intentionally: WC's data store reads
			// ALL postmeta per product (not specific keys), and Pro filter hooks
			// (ACF, custom meta, custom taxonomies) also read from these caches.
			// Do not "optimize" to targeted key-specific priming — it would break
			// the broad cache coverage and cause individual queries to reappear.
			if ( ! empty( $children ) ) {
				_prime_post_caches( $children, true, true );

				// Prime attachment post caches for variation images so
				// wp_get_attachment_image_url() inside format_variation() doesn't
				// trigger per-image DB queries.
				$this->prime_variation_image_caches( $children );
			}

			$variations = [];

			foreach ( $children as $child_id ) {
				$variation = wc_get_product( $child_id );
				if ( $variation && $variation->is_type( 'variation' ) ) {
					$variations[] = Product_Helper::format_variation( $variation );
				}
			}

			return $this->order_formatted_children( [ $variations ], $child_sort, [] )[0];
		} finally {
			self::leave_postmeta_index_scope();
		}
	}

	/**
	 * Default chunk size for the row streams (stream_products(), stream_parent_rows())
	 * when the caller doesn't specify one.
	 *
	 * The variation-mode value is deliberately smaller. Chunk size bounds PARENTS,
	 * not emitted rows: format_products_page() primes and formats every variation
	 * of a chunk's parents before the stream can slice, so a variation-heavy chunk
	 * is the export's residual memory spike. 25 parents reduces the typical spike (a
	 * single parent with hundreds of variations can still exceed it).
	 */
	private const STREAM_PAGE_SIZE            = 100;
	private const STREAM_PAGE_SIZE_VARIATIONS = 25;

	/**
	 * Chunking of the grid page (#390). get_products() keeps every row it builds, so
	 * its chunks are sized by ROWS, not parents: the first chunk is a fixed number of
	 * parents (small with variations, where one parent can bring hundreds of rows),
	 * and every later one is sized by next_page_chunk_size() from the rows per parent
	 * seen so far. Large families get small chunks, small families large ones, so an
	 * ordinary large page does not pay a flush-and-reprime cycle per handful of
	 * parents. A chunk is at most twice the previous one — the rows per parent seen
	 * so far may come from a few small families — and at most 50 parents with
	 * variations, 250 without.
	 */
	private const PAGE_FIRST_CHUNK                  = 100;
	private const PAGE_FIRST_CHUNK_VARIATIONS       = 10;
	private const PAGE_CHUNK_ROW_BUDGET             = 500;
	private const PAGE_CHUNK_MAX_PARENTS            = 250;
	private const PAGE_CHUNK_MAX_PARENTS_VARIATIONS = 50;

	/**
	 * The parents of the grid page's next chunk: PAGE_CHUNK_ROW_BUDGET rows at
	 * $rows_per_parent, at most twice $last_size and at most the cap for the mode.
	 * With no rows per parent yet (nothing built, or only deleted ids) the growth
	 * limit alone applies.
	 *
	 * @internal Public for the tests only.
	 *
	 * @param float $rows_per_parent    Rows per parent to plan for (the caller takes the
	 *                                  larger of the page's so far and the last chunk's).
	 * @param int   $last_size          Parents in the chunk just built.
	 * @param bool  $include_variations Whether the page interleaves variations.
	 * @return int At least 1.
	 */
	public static function next_page_chunk_size( float $rows_per_parent, int $last_size, bool $include_variations ): int {
		$cap = $include_variations ? self::PAGE_CHUNK_MAX_PARENTS_VARIATIONS : self::PAGE_CHUNK_MAX_PARENTS;
		$cap = min( $cap, 2 * max( 1, $last_size ) );
		if ( $rows_per_parent <= 0 ) {
			return $cap;
		}
		$size = (int) floor( self::PAGE_CHUNK_ROW_BUDGET / $rows_per_parent );
		return max( 1, min( $cap, $size ) );
	}

	/**
	 * Stream filtered products in the requested sort order, handing each formatted
	 * chunk to $consumer.
	 *
	 * The export path's collection seam. The catalogue is SELECTED once — one
	 * ids-only query in sort order, capped at $max_rows (parents never outnumber
	 * emitted rows, so the cap is a valid superset) — and then HYDRATED in chunks
	 * of $per_page from the primed post cache. The sort therefore runs exactly once,
	 * as a plain ORDER BY … LIMIT with no FOUND_ROWS: paging the sorted query with
	 * LIMIT/OFFSET instead would rebuild the derived-table join and the filesort on
	 * every page, under SQL_CALC_FOUND_ROWS (#225 review). The two halves are public
	 * on their own — get_matching_product_ids() and stream_parent_rows() — so a bulk
	 * job can freeze the parents at creation and expand them later (#295).
	 *
	 * The id snapshot freezes parent MEMBERSHIP and ORDER; values and children are
	 * read later, per chunk. A product trashed or deleted between the snapshot and
	 * its chunk is emitted as it is then / dropped — accepted; the OFFSET loop this
	 * replaced had the worse converse (rows shifting across page boundaries).
	 *
	 * Nothing accumulates across chunks — each chunk's objects and rows are
	 * released before the next is hydrated — which is what keeps a 10k-row export
	 * inside a modest memory_limit. Hydration memory is bounded by the parents per
	 * chunk PLUS their variations (a single parent with thousands of children is
	 * still the residual spike). Lives in the service (not the controller) because
	 * Export_Controller::export() terminates with exit() and so cannot be reached
	 * from PHPUnit; this method is the covered half.
	 *
	 * $consumer is called once per NON-EMPTY chunk. Cache releases run for every
	 * chunk regardless, including chunks that yielded nothing and chunks whose
	 * hydration or consumption threw.
	 *
	 * @param array    $filters            Sanitized filters.
	 * @param bool     $include_variations Interleave variations under their parents.
	 * @param int      $max_rows           Hard cap on total rows emitted.
	 * @param callable $consumer           fn( array $formatted_rows ): void
	 * @param int|null $per_page           Parents per chunk. Null = STREAM_PAGE_SIZE(_VARIATIONS).
	 * @param string   $orderby            Sort column id (see get_sortable_columns()).
	 * @param string   $order              'asc' | 'desc'.
	 * @return int Total rows emitted (0..$max_rows).
	 * @throws Query_Timeout_Exception When the selection statement ran out of its time limit (#400).
	 * @throws Query_Failed_Exception When the selection statement failed otherwise (#400).
	 */
	public function stream_products(
		array $filters,
		bool $include_variations,
		int $max_rows,
		callable $consumer,
		?int $per_page = null,
		string $orderby = 'id',
		string $order = 'desc'
	): int {
		// Detection scope for the postmeta index hint (see enter_postmeta_index_scope()).
		self::enter_postmeta_index_scope();
		try {
			if ( $max_rows <= 0 ) {
				return 0;
			}

			if ( null === $per_page ) {
				$per_page = $include_variations ? self::STREAM_PAGE_SIZE_VARIATIONS : self::STREAM_PAGE_SIZE;
			}

			$ids = $this->get_matching_product_ids( $filters, $include_variations, $orderby, $order, $max_rows );
			// Once per stream, not per chunk: resolving derives the (unmemoised) spec table.
			$child_sort = $include_variations ? self::resolve_child_sort( $orderby, $order ) : null;

			return $this->stream_rows( $ids, $include_variations, $filters, $consumer, $per_page, $child_sort, $max_rows );
		} finally {
			self::leave_postmeta_index_scope();
		}
	}

	/**
	 * Stream the grid rows of an ordered list of parent ids, handing each formatted
	 * chunk to $consumer: each parent, followed by the variations the grid lists
	 * under it.
	 *
	 * The bulk-job scan step (#295, Change Simulator design §7). A job freezes its
	 * parents once, with get_matching_product_ids(), and expands them here later,
	 * chunk by chunk. The rows are the ones get_products() renders for the same
	 * parents, filters and sort: the same hydration, format_products_page() and
	 * variation expansion (SQL narrowing, child ordering, variation_matches_filters(),
	 * the own-SKU rule). stream_products() is the same two calls in one, so the
	 * export and a bulk job list the same rows.
	 *
	 * Contract:
	 * - Parents are emitted in the order given. Duplicate ids are dropped (first
	 *   occurrence wins), so no parent is emitted twice.
	 * - Parent membership is NOT re-checked: a parent that stopped matching
	 *   $filters after the enumeration is still emitted (frozen at enumeration).
	 * - Variations are expanded now, against $filters (frozen at scan time).
	 * - A deleted id yields nothing. Any other id is emitted as it is now, exactly
	 *   as get_products() would emit it, so pass ids from get_matching_product_ids().
	 * - Rows carry `id` and `parent_id`, so the caller can tell which parents
	 *   yielded rows and which parent each variation belongs to.
	 * - Chunking and releases as in stream_products(): $consumer is called once per
	 *   NON-EMPTY chunk, and every chunk ends with the cache release and
	 *   wcabe_g2_export_after_chunk, even when it yielded nothing or threw.
	 *
	 * @param int[]    $parent_ids         Ordered parent ids, from get_matching_product_ids().
	 * @param bool     $include_variations Interleave variations under their parents.
	 * @param array    $filters            Sanitized filters. They narrow the variations only.
	 * @param callable $consumer           fn( array $formatted_rows ): void
	 * @param int|null $per_page           Parents per chunk. Null = STREAM_PAGE_SIZE(_VARIATIONS).
	 * @param string   $orderby            Sort column id (see get_sortable_columns()): orders the variations.
	 * @param string   $order              'asc' | 'desc'.
	 * @return int Total rows emitted.
	 */
	public function stream_parent_rows(
		array $parent_ids,
		bool $include_variations,
		array $filters,
		callable $consumer,
		?int $per_page = null,
		string $orderby = 'id',
		string $order = 'desc'
	): int {
		// Detection scope for the postmeta index hint (see enter_postmeta_index_scope()).
		self::enter_postmeta_index_scope();
		try {
			$ids = Product_Helper::normalize_product_ids( $parent_ids );
			if ( empty( $ids ) ) {
				return 0;
			}

			if ( null === $per_page ) {
				$per_page = $include_variations ? self::STREAM_PAGE_SIZE_VARIATIONS : self::STREAM_PAGE_SIZE;
			}

			// Once per call, not per chunk: resolving derives the (unmemoised) spec table.
			$child_sort = $include_variations ? self::resolve_child_sort( $orderby, $order ) : null;

			return $this->stream_rows( $ids, $include_variations, $filters, $consumer, $per_page, $child_sort, PHP_INT_MAX );
		} finally {
			self::leave_postmeta_index_scope();
		}
	}

	/**
	 * The chunk loop behind stream_products(), stream_parent_rows() and the grid page
	 * (build_page_rows(), #390): hydrate each chunk of parent ids from the primed post
	 * cache, format it with format_products_page() (variations included), hand it to
	 * $consumer, and release it before the next chunk. stream_products() says why
	 * nothing may accumulate across chunks; the grid page keeps the formatted rows
	 * only.
	 *
	 * $between_chunks runs after a chunk's release (its `finally`) and only when
	 * another chunk follows. It receives the parents processed and the rows emitted
	 * so far, may throw to stop the stream (the exception propagates; every chunk
	 * started so far has been released), and returns the next chunk's parent count,
	 * or null to keep the current size. Without it every chunk is $per_page parents.
	 *
	 * @param int[]         $ids                Ordered parent ids.
	 * @param bool          $include_variations Interleave variations under their parents.
	 * @param array         $filters            Sanitized filters.
	 * @param callable      $consumer           fn( array $formatted_rows ): void
	 * @param int           $per_page           Parents per chunk (the first chunk, with $between_chunks).
	 * @param array|null    $child_sort         resolve_child_sort(), resolved once by the caller.
	 * @param int           $max_rows           Hard cap on total rows emitted.
	 * @param callable|null $between_chunks     fn( int $parents_done, int $rows_done ): ?int
	 * @return int Total rows emitted (0..$max_rows).
	 */
	private function stream_rows(
		array $ids,
		bool $include_variations,
		array $filters,
		callable $consumer,
		int $per_page,
		?array $child_sort,
		int $max_rows,
		?callable $between_chunks = null
	): int {
		$count  = 0;
		$ids    = array_values( $ids );
		$total  = count( $ids );
		$offset = 0;
		$size   = max( 1, $per_page );

		while ( $offset < $total ) {
			$chunk   = array_slice( $ids, $offset, $size );
			$offset += count( $chunk );

			// Hydration lives INSIDE the try: it primes caches and runs third-party
			// format filters (Pro's ACF reads, for one), so a throw there must still
			// release what it allocated.
			try {
				// One batch prime per chunk, then PK reads from the cache — the same
				// hydration as get_products_by_ids(); order is the chunk's order.
				Product_Helper::prime_product_caches( $chunk );

				$wc_products = [];
				foreach ( $chunk as $id ) {
					$wc_product = wc_get_product( $id );
					if ( $wc_product ) {
						$wc_products[] = $wc_product;
					}
				}

				$rows = empty( $wc_products )
					? []
					: $this->format_products_page( $wc_products, $include_variations, $filters, $child_sort );

				// Interleaved variations mean a chunk can overshoot the budget
				// mid-chunk. Slicing per chunk is equivalent to the old
				// accumulate-then-slice: slicing a concatenation at N is slicing the
				// last contributing chunk.
				$remaining = $max_rows - $count;
				if ( count( $rows ) > $remaining ) {
					$rows = array_slice( $rows, 0, $remaining );
				}

				$count += count( $rows );

				if ( ! empty( $rows ) ) {
					$consumer( $rows );
				}
			} finally {
				// Drop the chunk's object graph BEFORE the cache flush — flushing the
				// runtime cache does not release references this scope still holds.
				unset( $wc_products, $wc_product, $rows );
				Product_Helper::flush_runtime_cache();

				/**
				 * Fires after each chunk of a row stream has been consumed and released:
				 * the CSV export (stream_products(), stream_products_by_ids()), the
				 * bulk-job scan (stream_parent_rows()) and the grid page
				 * (get_products(), #390).
				 *
				 * Extensions (Pro) use this to drop their own request-local caches —
				 * ACF, for instance, retains every field value it reads for the whole
				 * request, which would otherwise grow with rows × fields.
				 */
				do_action( 'wcabe_g2_export_after_chunk' );
			}

			if ( $count >= $max_rows ) {
				break;
			}

			if ( null !== $between_chunks && $offset < $total ) {
				$next = $between_chunks( $offset, $count );
				if ( is_int( $next ) && $next > 0 ) {
					$size = $next;
				}
			}
		}

		return $count;
	}

	/**
	 * The ids of every product matching $filters, in the grid's sort order, capped at
	 * $cap: the parent rows the grid lists across all its pages. The export stream's
	 * one-shot catalogue selection, and a bulk job's frozen parent list (#295);
	 * stream_parent_rows() turns the list into the grid's rows.
	 *
	 * Delegates to get_products_wc_crud() in ids mode, so the query is the grid's own
	 * build: the same filters, extension query args (Pro, WPML), sort spec table and
	 * ID tiebreak (include_variations is load-bearing there: stock_qty and
	 * search_description filters behave differently). Only the paging differs: one
	 * ORDER BY … LIMIT, with no FOUND_ROWS.
	 *
	 * The cap is explicit and at least 1. WP_Query reads posts_per_page 0 as the
	 * site's posts_per_page option and -1 as the whole catalogue, so a cap below 1 is
	 * refused, never coerced. To tell whether more than N products match, ask for
	 * N + 1.
	 *
	 * @param array  $filters            Sanitized filters.
	 * @param bool   $include_variations Whether the grid interleaves variations.
	 * @param string $orderby            Sort column id (see get_sortable_columns()).
	 * @param string $order              'asc' | 'desc'.
	 * @param int    $cap                Maximum number of ids returned, at least 1.
	 * @return int[] At most $cap ids, in grid order.
	 * @throws \InvalidArgumentException When $cap is below 1.
	 * @throws \RuntimeException When a plugin dropped the query marker (see
	 *                           get_products_wc_crud()). Never read it as "no matches".
	 * @throws Query_Timeout_Exception When the statement ran out of its time limit (#400).
	 * @throws Query_Failed_Exception When the statement failed otherwise (#400).
	 */
	public function get_matching_product_ids(
		array $filters,
		bool $include_variations,
		string $orderby,
		string $order,
		int $cap
	): array {
		if ( $cap < 1 ) {
			throw new \InvalidArgumentException( sprintf( 'get_matching_product_ids() needs a cap of at least 1, got %d.', (int) $cap ) );
		}

		// Detection scope for the postmeta index hint (see enter_postmeta_index_scope()).
		self::enter_postmeta_index_scope();
		try {
			$result = $this->get_products_wc_crud(
				1,
				$cap,
				$filters,
				$include_variations,
				self::QUERY_MODE_IDS,
				$orderby,
				$order
			);
			return array_values( array_unique( array_filter( array_map( 'absint', $result['products'] ) ) ) );
		} finally {
			self::leave_postmeta_index_scope();
		}
	}

	/**
	 * Chunked variant of get_products_by_ids() — the "export selected rows" stream.
	 *
	 * Same contract as get_products_by_ids() (normalise, clamp BEFORE any read, drop
	 * non-products, prime once per batch), but only one chunk of WC_Product objects
	 * and formatted arrays is live at a time.
	 *
	 * One intentional difference: the shared ref map and the
	 * wcabe_g2_before_format_products batch span a chunk rather than the whole
	 * selection. Output is identical; selections over $chunk_size pay slightly more
	 * priming queries in exchange for bounded memory.
	 *
	 * @param int[]    $ids
	 * @param int      $max_rows   Hard cap on total rows emitted.
	 * @param callable $consumer   fn( array $formatted_rows ): void
	 * @param int      $chunk_size Ids per batch.
	 * @return int Total rows emitted (0..$max_rows).
	 */
	public function stream_products_by_ids(
		array $ids,
		int $max_rows,
		callable $consumer,
		int $chunk_size = 100
	): int {
		if ( $max_rows <= 0 ) {
			return 0;
		}

		// Clamp the NORMALISED list before any read, so a 50k-id request cannot fan out.
		$ids = Product_Helper::normalize_product_ids( $ids, $max_rows );

		if ( empty( $ids ) ) {
			return 0;
		}

		$count = 0;

		foreach ( array_chunk( $ids, max( 1, $chunk_size ) ) as $chunk ) {
			// Collection inside the try for the same reason as stream_products():
			// it primes caches and runs format filters before it can return.
			try {
				$rows   = $this->get_products_by_ids( $chunk, count( $chunk ) );
				$count += count( $rows );

				// A chunk of only dead ids yields nothing — but it still primed post
				// caches, so the release in finally still has work to do.
				if ( ! empty( $rows ) ) {
					$consumer( $rows );
				}
			} finally {
				unset( $rows );
				Product_Helper::flush_runtime_cache();

				/** This filter is documented in Product_Service::stream_rows(). */
				do_action( 'wcabe_g2_export_after_chunk' );
			}
		}

		return $count;
	}

	/**
	 * Format an explicit list of product/variation IDs — the "export selected rows" path.
	 *
	 * Lives here, not in Export_Controller, for two reasons. It is product-collection logic,
	 * which is a service concern (the controller does route parsing and response shaping).
	 * And Export_Controller::export() terminates with exit(), so anything inlined there is
	 * unreachable from PHPUnit — this seam is what makes the selected-rows export testable.
	 *
	 * Contract, in order:
	 *   1. Normalise to positive ints, dedupe (FIRST occurrence wins), preserve caller order.
	 *      intval, not absint — absint( -7 ) is 7, which would export an unrelated product.
	 *   2. Clamp the NORMALISED list to $limit, before any read, so a 50k-id request cannot
	 *      fan out and so duplicates don't eat the budget.
	 *   3. Drop ids that are not a product or variation (deleted, or never one).
	 *   4. Prime once, then format once against ONE shared ref map — never per row.
	 *
	 * @param int[] $ids
	 * @param int   $limit Max rows to return.
	 * @return array[] Formatted product/variation arrays, in the caller's id order.
	 */
	public function get_products_by_ids( array $ids, int $limit ): array {
		if ( $limit <= 0 ) {
			return [];
		}

		$source_ids = Product_Helper::prime_product_caches( $ids, $limit );

		if ( empty( $source_ids ) ) {
			return [];
		}

		$wc_products = [];
		foreach ( $source_ids as $id ) {
			$wc_product = wc_get_product( $id );
			if ( $wc_product ) {
				$wc_products[] = $wc_product;
			}
		}

		if ( empty( $wc_products ) ) {
			return [];
		}

		// Same contract as get_products() and batch_update(): let Free's attribute handler and
		// Pro's taxonomy handler warm their caches before the formatting loop.
		do_action( 'wcabe_g2_before_format_products', array_map( static fn( $p ) => $p->get_id(), $wc_products ) );

		// ONE ref map for the whole selection. Formatting per product with no map would resolve
		// each row's refs individually — the N+1 this exists to prevent, up to $limit rows deep.
		$ref_map = Product_Helper::build_product_ref_map( $wc_products );

		$products = [];
		foreach ( $wc_products as $wc_product ) {
			$products[] = $wc_product->is_type( 'variation' )
				? Product_Helper::format_variation( $wc_product )
				: Product_Helper::format_product( $wc_product, $ref_map );
		}

		return $products;
	}

	/**
	 * Search products and variations for the linked-product picker.
	 *
	 * Deliberately NOT WC_Data_Store::search_products(). Core's query has three properties
	 * that are wrong for a picker:
	 *
	 *  1. It matches post_content and post_excerpt, and applies its LIMIT in SQL (ordered by
	 *     post_parent, post_title). A term appearing in a hundred product descriptions
	 *     therefore truncates the candidate set BEFORE any post-filter can run — the real
	 *     title/SKU match is never returned at all. Recall loss no downstream filter can fix.
	 *  2. It appends a numeric-ID hit AFTER its SQL exclusion and status filtering, with no
	 *     exclude check and no status check — so a numeric term defeats $exclude (a product
	 *     could offer itself as its own upsell) and resurrects drafts.
	 *  3. It surfaces the PARENTS of matching variations; a picker needs the variation itself.
	 *
	 * This searches exactly the three fields a picker should search — post_title, sku and
	 * global_unique_id (GTIN/EAN, which G1 never had) — so content-only matches cannot enter
	 * the candidate set by construction, and applies exclusion, post type and status
	 * uniformly, including to the numeric pin.
	 *
	 * Variations are included as selectable targets, matching WooCommerce core's own Linked
	 * Products metabox.
	 *
	 * @param string $term    Search term (title, SKU, GTIN, or a bare product ID).
	 * @param int[]  $exclude Product IDs to omit (e.g. the product being edited).
	 * @param int    $limit   Max results (clamped to 1..50).
	 * @return array[] Ordered ref descriptors: [ id, name, sku, type, status, missing ].
	 */
	public function search_products( string $term, array $exclude = [], int $limit = 30 ): array {
		global $wpdb;

		$term = trim( $term );
		if ( '' === $term ) {
			return [];
		}

		$exclude = array_values( array_filter( array_map( 'intval', $exclude ), static fn( $id ) => $id > 0 ) );
		$limit   = max( 1, min( $limit, 50 ) );

		// Same status vocabulary WooCommerce uses for its own product search: private
		// products are visible only to users who may edit them.
		$post_statuses = current_user_can( 'edit_private_products' )
			? [ 'private', 'publish' ]
			: [ 'publish' ];

		$like        = '%' . $wpdb->esc_like( $term ) . '%';
		$name_clause = $this->build_name_search_clause( $wpdb, $term, 'phrase' );

		// Both callbacks take the WP_Query and bail unless it carries our private marker.
		// posts_join / posts_where fire on EVERY WP_Query for as long as they are registered —
		// including any a third-party pre_get_posts listener spins up inside ours. Unscoped,
		// those queries would inherit our JOIN and WHERE and return a wrongly filtered
		// result. Same guard shape as Pro_Revision_Filter_Handler::filter_post_mime_where().
		$join_callback = static function ( string $join, \WP_Query $query ) use ( $wpdb ): string {
			if ( ! $query->get( self::REF_SEARCH_QUERY_VAR ) ) {
				return $join;
			}
			if ( false === strpos( $join, 'wcabe_ref_lookup' ) ) {
				$join .= " LEFT JOIN {$wpdb->prefix}wc_product_meta_lookup AS wcabe_ref_lookup ON {$wpdb->posts}.ID = wcabe_ref_lookup.product_id ";
			}
			return $join;
		};

		$where_callback = static function ( string $where, \WP_Query $query ) use ( $wpdb, $name_clause, $like ): string {
			if ( ! $query->get( self::REF_SEARCH_QUERY_VAR ) ) {
				return $where;
			}
			$sku_clause = $wpdb->prepare(
				'( wcabe_ref_lookup.sku LIKE %s OR wcabe_ref_lookup.global_unique_id LIKE %s )',
				$like,
				$like
			);
			// Title OR SKU OR GTIN. No post_content, no post_excerpt — that is the point.
			return $where . " AND ( {$name_clause} OR {$sku_clause} ) ";
		};

		add_filter( 'posts_join', $join_callback, 10, 2 );
		add_filter( 'posts_where', $where_callback, 10, 2 );

		try {
			$query = new \WP_Query( [
				'post_type'                 => [ 'product', 'product_variation' ],
				'post_status'               => $post_statuses,
				'post__not_in'              => $exclude,
				'posts_per_page'            => $limit,
				'fields'                    => 'ids',
				'orderby'                   => 'title',
				'order'                     => 'ASC',
				// No total is consumed, so skip SQL_CALC_FOUND_ROWS.
				'no_found_rows'             => true,
				'ignore_sticky_posts'       => true,
				// resolve_product_ref_ids() primes exactly the caches it needs.
				'update_post_meta_cache'    => false,
				'update_post_term_cache'    => false,
				// The marker the two callbacks above key off. Private to us.
				self::REF_SEARCH_QUERY_VAR  => true,
			] );
			$ids = array_map( 'intval', (array) $query->posts );
		} finally {
			remove_filter( 'posts_join', $join_callback, 10 );
			remove_filter( 'posts_where', $where_callback, 10 );
		}

		// Numeric ID pin — our ID search; core does not offer one.
		//
		// ctype_digit(), NOT is_numeric(). is_numeric() also accepts '1.5', '1e3', '+12' and
		// '-7', every one of which is a legitimate SKU to search for — and absint('1e3') is
		// 1000, so searching for a SKU literally named "1e3" would pin an unrelated product
		// #1000 into the results. Core's search_products() has exactly this bug.
		//
		// Exclusion, post type and status are applied HERE, to the pin itself. Core appends
		// its numeric hit after those filters, which is precisely how a numeric term ends up
		// defeating $exclude and resurrecting drafts.
		if ( ctype_digit( $term ) ) {
			$pin_id = absint( $term );
			if ( $pin_id > 0 && ! in_array( $pin_id, $exclude, true ) ) {
				$pin_post = get_post( $pin_id );
				if (
					$pin_post
					&& in_array( $pin_post->post_type, [ 'product', 'product_variation' ], true )
					&& in_array( $pin_post->post_status, $post_statuses, true )
				) {
					array_unshift( $ids, $pin_id );
					// array_unique keeps the FIRST occurrence, so the pin stays on top.
					$ids = array_values( array_unique( $ids ) );
				}
			}
		}

		$ids = array_slice( $ids, 0, $limit );

		if ( empty( $ids ) ) {
			return [];
		}

		// Resolve the search HITS themselves. resolve_product_ref_ids(), never
		// build_product_ref_map() — the latter takes owners and would hand back each hit's
		// upsells instead of the hit.
		$map = Product_Helper::resolve_product_ref_ids( $ids );

		return array_values( array_filter( array_map(
			static fn( int $id ) => $map[ $id ] ?? null,
			$ids
		) ) );
	}

	/**
	 * True while this request's outermost batch_update() owns an armed
	 * wp_defer_term_counting( true ) whose flush has not yet succeeded. Read by
	 * the shutdown safety net below: unlike WC's ProductTransientsDeferrer
	 * (which flushes from its own shutdown hook at priority 0), core's
	 * wp_defer_term_counting() queues counts in a static with NO shutdown
	 * flush — so a mid-batch fatal (e.g. max_execution_time on a large chunk)
	 * that skips batch_update()'s finally would strand the queue and leave
	 * every term written by the already-committed items with a stale count (a
	 * previously-empty category stays count=0 and hidden on the storefront).
	 *
	 * @var bool
	 */
	private static bool $term_count_flush_pending = false;

	/**
	 * Shutdown safety net for the deferred term-count queue armed in
	 * batch_update(). No-ops on every normal request (the finally clears the
	 * flag after a successful flush); it only ever acts when the batch loop
	 * died fatally before its finally ran, or when the in-request flush threw
	 * (wp_update_term_count() unsets each taxonomy's queue entry as it is
	 * processed, so a retry flushes only the unprocessed remainder — safe).
	 * Public only so add_action can invoke it; not an extension point.
	 */
	public static function flush_stranded_term_counts(): void {
		if ( ! self::$term_count_flush_pending ) {
			return;
		}
		self::$term_count_flush_pending = false;
		try {
			wp_defer_term_counting( false );
		} catch ( \Throwable $t ) {
			self::log_teardown_failure( 'shutdown term-count flush', $t );
		}
	}

	/**
	 * Batch update products.
	 *
	 * @param array $items   Array of [ 'id' => int, 'changes' => array ].
	 * @param array $context Optional per-save context threaded through to the
	 *                       `wcabe_g2_before_product_save` hook. Shape: [ 'batch_id' => ?string,
	 *                       'bulk_job' => true ] — `bulk_job` only on a bulk job's apply step
	 *                       (Bulk_Job_Service; never from the REST batch route).
	 *                       Free reads nothing from it; extensions may.
	 * @return array Array of per-item results.
	 *
	 * Each item runs one "save cycle", identified by an opaque $save_token threaded
	 * through both the before- and after-save seams, so listeners can correlate the two
	 * halves of ONE cycle even when cycles nest — a save_post listener woken by the
	 * after-save seam can itself call batch_update() on the SAME product id, so post id
	 * alone does not identify a cycle. WP_Save_Hooks_Handler::finish_cycle() in the
	 * finally below is the guaranteed teardown for whatever the before-seam armed.
	 */
	public function batch_update( array $items, array $context = [] ): array {
		// Per-item results and successful saves, both keyed by the item's index in the
		// REQUEST. The loop below may process the items in another order (variations
		// last, #327); both are sorted back into request order after it. Formatting is
		// deferred to phase 2 (after the loop) so linked-product descriptors are built
		// once, and built fresh — see the comment there.
		$results = [];
		$saved   = [];
		$items   = array_values( $items );

		// Batch-prime post, term, and meta caches for every target id in one pass so the
		// per-item wc_get_product() below — and any listener on wcabe_g2_before_product_save
		// that re-reads the product (e.g. Operation History's pre/post-image capture, which
		// formats each product twice) — hit warm caches instead of firing individual queries
		// per product. Same N+1-prevention rule get_products() follows; a no-op behaviorally.
		$prime_ids = [];
		foreach ( $items as $item ) {
			$prime_id = absint( $item['id'] ?? 0 );
			if ( $prime_id ) {
				$prime_ids[] = $prime_id;
			}
		}
		if ( ! empty( $prime_ids ) && function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( array_unique( $prime_ids ), true, true );
		}

		// Variations are processed after every other item (#327), so a variation sent
		// alongside its parent is judged against the parent's NEW stock mode: WooCommerce
		// derives a variation's stock status from a parent that manages stock, and reads
		// the parent's saved meta when the variation is loaded. Otherwise stable.
		$order = $this->batch_processing_order( $items );

		// Per-chunk write-amplification guards (issue #196). Without them, every
		// $product->save() below deletes the four global product transients (plus the
		// product's own, and its parent's for variations) and recounts terms per
		// wp_set_object_terms() call — N items pay the bookkeeping N (or 2N) times.
		// Deferring coalesces that work to one flush after the loop.
		//
		// wp_defer_term_counting() is WordPress core — always available, no guard
		// needed (WC's own REST batch controllers adopted the same pattern in 10.4).
		// ProductTransientsDeferrer is WC-internal and newer than our WC 10.0 floor,
		// so only IT is defensively guarded and no-ops gracefully on older WC.
		//
		// Deliberately NO parent-sync dedupe here: WC already coalesces variable-parent
		// sync — wc_deferred_product_sync() enqueues and WC_Post_Data::do_deferred_product_sync()
		// flushes deduplicated at shutdown priority 10, AFTER the transients deferrer's
		// own shutdown safety-net at priority 0. Nothing below touches either hook or
		// their ordering; do not "add" dedupe or reorder those flushes.
		$transients_deferrer = null;
		if ( function_exists( 'wc_get_container' )
			&& class_exists( \Automattic\WooCommerce\Internal\Caches\ProductTransientsDeferrer::class ) ) {
			try {
				$transients_deferrer = wc_get_container()->get( \Automattic\WooCommerce\Internal\Caches\ProductTransientsDeferrer::class );
				$transients_deferrer->start_deferring();
			} catch ( \Throwable $t ) {
				$transients_deferrer = null; // Container refused — plain per-item behavior.
			}
		}
		$already_deferred = wp_defer_term_counting();
		wp_defer_term_counting( true );
		if ( ! $already_deferred ) {
			// We armed the OUTERMOST deferral, so we own the flush — and core
			// gives it no shutdown net of its own. Arm ours (priority 0 to
			// mirror WC's transients deferrer and run before WC's deferred
			// product sync at 10) so a mid-batch fatal cannot strand the queue.
			// Registration is keyed on has_action, not a static guard: statics
			// outlive WP_UnitTestCase's per-test hook restoration, and a stale
			// guard would silently leave the net unregistered.
			self::$term_count_flush_pending = true;
			if ( false === has_action( 'shutdown', [ self::class, 'flush_stranded_term_counts' ] ) ) {
				add_action( 'shutdown', [ self::class, 'flush_stranded_term_counts' ], 0 );
			}
		}

		try {
			foreach ( $order as $index ) {
				$item    = $items[ $index ];
				$id      = absint( $item['id'] ?? 0 );
				$changes = $item['changes'] ?? [];

				if ( ! $id ) {
					$results[ $index ] = [
						'id'      => $id,
						'success' => false,
						'errors'  => [
							[ 'field' => '_general', 'value' => null, 'message' => __( 'Invalid product ID.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ) ],
						],
					];
					continue;
				}

				// Opaque, unique per save cycle. Generated before anything can fail so the
				// finally below always has a token to tear down with — even on paths that
				// never armed anything (finish_cycle() no-ops on an unknown token).
				$save_token = uniqid( 'wcabe_save_', true );

				try {
					$product = wc_get_product( $id );

					if ( ! $product ) {
						$results[ $index ] = [
							'id'      => $id,
							'success' => false,
							'errors'  => [
								[ 'field' => '_general', 'value' => null, 'message' => __( 'Product not found.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ) ],
							],
						];
						continue;
					}

					$type = $product->get_type();

					// Validate all changes before applying any.
					$validation        = $this->validate_item( $product, $changes );
					$allowed_fields    = $validation['allowed_fields'];
					$validation_errors = $validation['errors'];
					if ( ! empty( $validation_errors ) ) {
						$results[ $index ] = [
							'id'      => $id,
							'success' => false,
							'errors'  => $validation_errors,
						];
						continue;
					}

					$warnings = [];
					// #453: WooCommerce may empty the sale price on save; reported from the saved object.
					$sale_before = (string) $product->get_sale_price( 'edit' );

					foreach ( $changes as $field => $value ) {
						if ( ! in_array( $field, $allowed_fields, true ) ) {
							$warnings[] = sprintf(
								/* translators: 1: field name, 2: product type */
								__( 'Field "%1$s" is not editable for %2$s products.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
								$field,
								$type
							);
							continue;
						}

						// COGS is in the allowlist and validates numerically, but the write is
						// a no-op while WooCommerce's Cost of Goods Sold feature is off (#153).
						// Skip it here with a warning so the item never reports a value as saved
						// that was not; the other fields in the row still persist.
						if ( 'cogs_value' === $field && ! Product_Helper::is_cogs_enabled() ) {
							$warnings[] = __( 'Cost of goods is disabled on this site, so the cost value was not saved.', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
							continue;
						}

						$warnings = array_merge( $warnings, $this->apply_field_change( $product, $field, $value, $type ) );
					}

					// Pre-save snapshot, read before any listener can mutate the post. Passed to
					// the after-seam so listeners get the same $post_before WordPress hands to
					// wp_after_insert_post(). Post caches were primed for the whole batch above,
					// so this is a cache read, not a query.
					$post_before = get_post( $id );

					do_action( 'wcabe_g2_before_product_save', $product, $changes, $allowed_fields, $context, $save_token );

					$product->save();

					// A Stock Status WooCommerce set itself on save (#327): the grid locks those
					// cells, so this fires for API callers and stale pending edits. Read from the
					// saved object, before the warnings seam so extensions see it.
					$warnings = array_merge( $warnings, $this->stock_status_override_warnings( $product, $changes, $allowed_fields ) );

					// THE WRITE HAS COMMITTED. Everything below is notification, and notification
					// must never be able to report a committed write as failed — the client would
					// surface it as an error and re-send rows that were in fact written.
					//
					// \Throwable, not \Exception: this seam wakes arbitrary third-party code (its
					// whole purpose is firing save_post for sync plugins), and the enclosing
					// catch below only takes \Exception — a listener raising Error/TypeError would
					// escape batch_update() entirely and 500 the request. Same rule, and the same
					// reasoning, as the formatting phase below.
					//
					// Warning collection (#242): extension code that persisted its own fields on
					// the before-seam (an action, so its return is discarded) hands back item
					// warnings here, keyed by $save_token. Own try/catch, separate from the
					// after-seam below, so a throwing warnings callback can neither fail the
					// committed write nor skip the after-save notification.
					try {
						$filtered = apply_filters( 'wcabe_g2_batch_item_warnings', $warnings, $product, $changes, $save_token );
						$warnings = is_array( $filtered ) ? array_values( array_filter( $filtered, 'is_string' ) ) : $warnings;
					} catch ( \Throwable $t ) {
						$warnings[] = sprintf(
							/* translators: %s: error message from the third-party callback */
							__( 'The product was saved, but another plugin errored while reporting warnings: %s', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
							$t->getMessage()
						);
					}

					try {
						do_action( 'wcabe_g2_after_product_save', $product, $changes, $context, $post_before, $save_token );
					} catch ( \Throwable $t ) {
						$warnings[] = sprintf(
							/* translators: %s: error message from the third-party callback */
							__( 'The product was saved, but another plugin errored while being notified: %s', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
							$t->getMessage()
						);
					}

					$result = [
						'id'      => $id,
						'success' => true,
						'data'    => null, // Filled in phase 2 below.
					];

					// WooCommerce emptied a sale price nobody sent (#453): the new regular price
					// is not above it. The client announces it; History recorded the old value.
					if ( '' !== $sale_before && array_key_exists( 'regular_price', $changes ) && ! array_key_exists( 'sale_price', $changes ) && '' === (string) $product->get_sale_price( 'edit' ) ) {
						$result['sale_price_removed'] = true;
					}

					if ( ! empty( $warnings ) ) {
						$result['warnings'] = $warnings;
					}

					$results[ $index ] = $result;

					// Retain the saved object AND its slot in $results, so phase 2 can write
					// each formatted row back in place and the response order is preserved.
					$saved[ $index ] = $product;

				} catch ( \Exception $e ) {
					$results[ $index ] = [
						'id'      => $id,
						'success' => false,
						'errors'  => [
							[ 'field' => '_general', 'value' => null, 'message' => $e->getMessage() ],
						],
					];
				} finally {
					// Unconditional teardown for this cycle — runs on every exit path, including
					// the `continue`s above (validation failure, product not found) and any
					// exception. Deliberately a direct static call and NOT a do_action: a public
					// teardown hook would let a third-party Throwable escape this finally and
					// override an already-successful result, re-opening the exact failure mode
					// the after-seam's Throwable isolation just closed. Teardown is an internal
					// lifecycle detail, not an extension point.
					WP_Save_Hooks_Handler::finish_cycle( $save_token );
				}
			}
		} finally {
			// EVERY WRITE ABOVE HAS COMMITTED — teardown is bookkeeping and must never
			// turn a committed batch into a failed request (same guarantee as the
			// after-save seam above). Both flushes wake third-party code: the term flush
			// runs taxonomy update_count callbacks; the transient flush fires the public
			// woocommerce_delete_product_transients action per product. Each teardown op
			// is therefore INDEPENDENTLY Throwable-isolated — a throw in one must not
			// skip the other, and neither may escape into Phase 2 / the response.
			//
			// Restoring the INCOMING deferral state (not hardcoding false/stop) keeps
			// nesting safe: when this method owns the outermost scope (the normal REST
			// case) the restore IS the flush, so Phase 2 formats against flushed state;
			// under a pre-existing outer deferral only the outer state is restored and
			// the flush belongs to the outer owner.
			try {
				wp_defer_term_counting( $already_deferred ); // false → flushes deferred counts now.
				// Disarm the shutdown net only when THIS call owned the flush (a
				// nested batch_update() restores true and must not disarm the outer
				// owner's net), and only AFTER a successful flush: on a throw the
				// flag stays set, and the net retries the unprocessed remainder at
				// shutdown (wp_update_term_count() unsets queue entries as it
				// processes them, so the retry cannot double-count).
				if ( ! $already_deferred ) {
					self::$term_count_flush_pending = false;
				}
			} catch ( \Throwable $t ) {
				// Swallowed: the shutdown net attempts the remainder; worst case is
				// stale term counts until the next term write.
				self::log_teardown_failure( 'deferred term-count flush', $t );
			}
			if ( $transients_deferrer ) {
				try {
					$transients_deferrer->stop_deferring(); // Nesting-safe; flushes deferred deletions.
				} catch ( \Throwable $t ) {
					// Swallowed — and NOT retried: WC's deferrer removes its shutdown hook
					// and clears the queued IDs BEFORE flushing, so a throw mid-flush loses
					// the queue permanently. Consequence is stale product transients
					// (price/onsale caches) until the next save of the affected products;
					// logged so support can spot it.
					self::log_teardown_failure( 'deferred transient flush', $t );
				}
			}
		}

		// Back to request order: every index above wrote exactly one result, so the keys are
		// 0..n-1 and the response (and phase 2's write-back by index) is unchanged (#327).
		ksort( $results );
		ksort( $saved );

		// --- Phase 2: format every successful save against ONE freshly-built ref map. ---
		//
		// Deliberately after ALL saves, never before. A single batch can (a) give a product
		// new upsell IDs, and (b) rename or re-SKU a product that another row in the same
		// batch points at. A map built before the loop would miss (a) entirely and carry
		// stale descriptors for (b). save() invalidates each product's post cache, so the
		// re-prime inside resolve_product_ref_ids() reads post-write values.
		//
		// EVERY WRITE ABOVE HAS ALREADY COMMITTED. Formatting is presentation, so nothing below
		// may throw out of this method: an uncaught exception here becomes a 500 (no REST caller
		// wraps us), the client marks the whole chunk failed, and the user re-saves rows that
		// were in fact written. \Throwable, not \Exception — wcabe_g2_format_product is a public
		// filter and third-party callbacks raise Error/TypeError as readily as Exception.
		if ( ! empty( $saved ) ) {
			// Re-read every saved product before formatting. NOT an optimisation to be tidied away:
			//
			// WC_Data::apply_changes() (abstract-wc-data.php:907) merges with array_replace_recursive(),
			// and WC_Product does not override it. That merges ARRAY props by INDEX instead of
			// replacing them — so an array prop that SHRANK leaves the in-memory object corrupt after
			// save(). Upsells [A, B, C] → [B] persists [B] correctly, but the object is left holding
			// array_replace_recursive([A,B,C], [B]) === [B, B, C]. Formatting from that object hands
			// the grid a row contradicting the write that just succeeded, and the user watches the
			// link they removed come straight back. Same trap for gallery_image_ids, categories, tags
			// and attributes — every array prop, whenever the new value is shorter than the old.
			//
			// WooCommerce's own REST controller re-reads after save for exactly this reason
			// (WC_REST_CRUD_Controller::save_object). Priming first is what keeps it affordable: post
			// and meta for the whole batch come from one prime, so the per-product read stays off the
			// query path.
			$saved_ids = array_values( array_map( static fn( $p ) => $p->get_id(), $saved ) );
			Product_Helper::prime_product_caches( $saved_ids );

			foreach ( $saved as $index => $product ) {
				$reread = wc_get_product( $product->get_id() );
				if ( $reread ) {
					$saved[ $index ] = $reread;
				}
			}

			$ref_map = null;

			try {
				// Same contract as get_products(): let Free's attribute handler and Pro's
				// taxonomy handler warm their caches before a batch formatting loop, or their
				// per-product term lookups become the N+1 we just removed from ours.
				do_action( 'wcabe_g2_before_format_products', $saved_ids );

				$ref_map = Product_Helper::build_product_ref_map( $saved );
			} catch ( \Throwable $e ) {
				// null, NOT []. project_product_refs() does `$ref_map[$id] ?? missing_product_ref($id)`,
				// so an empty map would mark every ref DEAD and tell the user their upsells are
				// all broken. null makes format_product() self-resolve per product — an N+1, but
				// correct, on a path that should never fire.
				$ref_map = null;
			}

			foreach ( $saved as $index => $product ) {
				try {
					$results[ $index ]['data'] = $product->is_type( 'variation' )
						? Product_Helper::format_variation( $product )
						: Product_Helper::format_product( $product, $ref_map );
				} catch ( \Throwable $e ) {
					// The write committed, so `success` stays true — flipping it would strand the
					// pending change client-side and invite a duplicate re-send. Drop the key
					// rather than nulling it: BatchResult.data is declared OPTIONAL (absent), not
					// nullable. The client tolerates a missing data (useSave gates on
					// `item.success && item.data`, and clears the pending change either way), and
					// the background refetch supplies the true row.
					unset( $results[ $index ]['data'] );
				}
			}
		}

		return $results;
	}

	/**
	 * The order batch_update() processes its items in: every item that is not a
	 * variation first, then the variations, each group in request order (#327).
	 *
	 * A variation whose parent manages stock has its stock status derived from
	 * the parent, so when a batch changes the parent's Manage stock and sets the
	 * variation's status, the parent must be saved first for WooCommerce to judge
	 * the variation against the new mode. An id that does not resolve to a post
	 * keeps its place among the non-variations (it fails on its own). The post
	 * caches were primed by the caller, so this reads the cache.
	 *
	 * @param array $items Request items, a list.
	 * @return int[] Indexes into $items.
	 */
	private function batch_processing_order( array $items ): array {
		$first = [];
		$last  = [];

		foreach ( $items as $index => $item ) {
			$id   = absint( $item['id'] ?? 0 );
			$post = $id ? get_post( $id ) : null;

			if ( $post instanceof \WP_Post && 'product_variation' === $post->post_type ) {
				$last[] = $index;
			} else {
				$first[] = $index;
			}
		}

		return array_merge( $first, $last );
	}

	/**
	 * The item warning for a Stock Status that WooCommerce did not keep (#327).
	 *
	 * WooCommerce derives the status on save for a product that manages stock,
	 * for a variation using its parent's stock and for a variable parent, and
	 * overwrites a manual value without saying so. Compares the status sent with
	 * the saved object's (set by validate_props()) and names the reason. Own
	 * Throwable guard: the write has committed, so a warning that cannot be built
	 * is dropped rather than turning the item into a failure.
	 *
	 * @param \WC_Product $product        The product after save().
	 * @param array       $changes        The item's changes (input vocabulary).
	 * @param array       $allowed_fields The fields batch_update() applied.
	 * @return string[] Zero or one warning.
	 */
	private function stock_status_override_warnings( \WC_Product $product, array $changes, array $allowed_fields ): array {
		if ( ! array_key_exists( 'stock_status', $changes ) || ! in_array( 'stock_status', $allowed_fields, true ) ) {
			return [];
		}

		try {
			$requested = sanitize_text_field( (string) $changes['stock_status'] );
			$kept      = (string) $product->get_stock_status( 'edit' );
			if ( $kept === $requested ) {
				return [];
			}

			$labels          = wc_get_product_stock_status_options();
			$kept_label      = isset( $labels[ $kept ] ) ? (string) $labels[ $kept ] : $kept;
			$requested_label = isset( $labels[ $requested ] ) ? (string) $labels[ $requested ] : $requested;

			// The reason comes from the saved product, not from the request.
			if ( in_array( $product->get_type(), self::get_variable_product_types(), true ) && ! $product->get_manage_stock( 'edit' ) ) {
				/* translators: 1: the stock status that was kept, 2: the stock status that was requested */
				$template = __( 'Stock status stayed "%1$s" instead of "%2$s": WooCommerce sets it from the product\'s variations.', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
			} elseif ( $product->get_manage_stock( 'edit' ) ) {
				/* translators: 1: the stock status that was kept, 2: the stock status that was requested */
				$template = __( 'Stock status stayed "%1$s" instead of "%2$s": WooCommerce sets it from the stock quantity because Manage stock is on.', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
			} elseif ( $product instanceof \WC_Product_Variation && 'parent' === $product->get_manage_stock() ) {
				/* translators: 1: the stock status that was kept, 2: the stock status that was requested */
				$template = __( 'Stock status stayed "%1$s" instead of "%2$s": WooCommerce sets it from the parent product\'s stock quantity.', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
			} else {
				/* translators: 1: the stock status that was kept, 2: the stock status that was requested */
				$template = __( 'Stock status stayed "%1$s" instead of "%2$s": WooCommerce changed it on save.', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
			}

			return [ sprintf( $template, $kept_label, $requested_label ) ];
		} catch ( \Throwable $t ) {
			// Best-effort, like the teardown below: the status is already saved.
			return [];
		}
	}

	/**
	 * Best-effort logging for batch_update()'s deferral teardown.
	 *
	 * The never-escape guarantee on the teardown must hold even when a custom
	 * `woocommerce_logging_class` logger itself throws — logging a failure must
	 * never become the failure.
	 *
	 * @param string     $what Human-readable name of the teardown operation.
	 * @param \Throwable $t    The swallowed teardown error.
	 */
	private static function log_teardown_failure( string $what, \Throwable $t ): void {
		try {
			wc_get_logger()->warning( "WCABE batch save: {$what} failed: " . $t->getMessage(), [ 'source' => 'wcabe-g2' ] );
		} catch ( \Throwable $ignored ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
			// Logging is best-effort — a throwing custom logger must not break the response.
		}
	}

	/**
	 * Whether WooCommerce will clear this product's sale price when these changes
	 * are saved (#453): its data store empties the sale price when the regular
	 * price changes and the sale price is not below it
	 * (WC_Product_Data_Store_CPT::handle_updated_props(), for every type whose price
	 * is not synced). Mirrors that rule exactly, for the previews that announce it;
	 * the save itself reports what happened (`sale_price_removed`). A sale price
	 * sent with the change is the user's own and is not counted.
	 *
	 * @param \WC_Product $product The product before the save.
	 * @param array       $changes The changes to save.
	 */
	public static function woocommerce_drops_sale_price( \WC_Product $product, array $changes ): bool {
		if ( ! array_key_exists( 'regular_price', $changes ) || array_key_exists( 'sale_price', $changes ) ) {
			return false;
		}
		if ( $product->is_type( [ 'variable', 'grouped' ] ) ) {
			return false;
		}
		$sale = (string) $product->get_sale_price( 'edit' );
		if ( '' === $sale ) {
			return false;
		}
		// What apply_field_change() sets, and WooCommerce records a change only when it differs.
		$regular = (string) wc_format_decimal( (string) $changes['regular_price'] );
		if ( $regular === (string) $product->get_regular_price( 'edit' ) ) {
			return false;
		}
		// WooCommerce's own comparison, numeric strings and all ('80' >= '' too).
		return $sale >= $regular;
	}

	/**
	 * Resolve the effective field allowlist and validate a change set — WITHOUT
	 * applying anything.
	 *
	 * VALIDATION ONLY — zero side effects: no setters, no save, no hooks beyond
	 * the two established validation filters. Safe to call as a pure dry-run.
	 *
	 * Deliberate shared extension seam (the first since Phase A's $context arg
	 * on wcabe_g2_before_product_save): batch_update() runs its validation
	 * through this method, and Pro's Operation History pre-flight calls it
	 * directly so restorability is judged by the exact allowlist + validation
	 * pipeline that will perform the write — never by a reimplementation.
	 * Free functions identically without any caller besides batch_update().
	 *
	 * @param \WC_Product $product The product the changes target.
	 * @param array       $changes Field => value map (input vocabulary).
	 * @return array{allowed_fields: array, errors: array} allowed_fields is the
	 *                post-filter allowlist for the product's type; errors is an
	 *                array of [ 'field' => string, 'value' => mixed, 'message' => string ].
	 */
	public function validate_item( \WC_Product $product, array $changes ): array {
		$allowed_fields = self::allowed_fields_for_type( $product->get_type() );
		$allowed_fields = apply_filters( 'wcabe_g2_allowed_fields', $allowed_fields, $product );

		$errors = $this->validate_changes( $product, $changes, $allowed_fields );
		$errors = apply_filters( 'wcabe_g2_validate_extra_fields', $errors, $product, $changes );

		return [
			'allowed_fields' => $allowed_fields,
			'errors'         => $errors,
		];
	}

	/**
	 * Validate all changes for a product before applying them.
	 *
	 * Returns an array of field-level errors, or an empty array if valid.
	 *
	 * @param \WC_Product $product
	 * @param array       $changes
	 * @param array       $allowed_fields
	 * @return array Array of [ 'field' => string, 'value' => mixed, 'message' => string ].
	 */
	private function validate_changes( \WC_Product $product, array $changes, array $allowed_fields ): array {
		$errors = [];
		$type = $product->get_type();

		foreach ( $changes as $field => $value ) {
			// Skip fields not in allowlist — those become warnings, not validation errors.
			if ( ! in_array( $field, $allowed_fields, true ) ) {
				continue;
			}

			// Price validation (COGS is a monetary cost — same numeric ≥ 0 rule).
			if ( in_array( $field, [ 'regular_price', 'sale_price', 'cogs_value' ], true ) ) {
				$sanitized = trim( (string) $value );
				if ( '' !== $sanitized ) {
					$decimal = wc_format_decimal( $sanitized );
					if ( ! is_numeric( $decimal ) || (float) $decimal < 0 ) {
						$errors[] = [
							'field'   => $field,
							'value'   => $value,
							'message' => sprintf(
								/* translators: %s: field name */
								__( '%s must be a positive number.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
								ucfirst( $field )
							),
						];
					}
				}
			} elseif ( 'stock_quantity' === $field ) {
				if ( null !== $value && '' !== $value && ! is_numeric( $value ) ) {
					$errors[] = [
						'field'   => $field,
						'value'   => $value,
						'message' => __( 'Stock quantity must be a valid number.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
					];
				}
			} elseif ( 'menu_order' === $field ) {
				// Menu order is a signed 32-bit integer (default 0). Empty is allowed
				// (treated as 0 on save). Decimals/non-numeric are rejected; so are
				// values outside the signed-INT range — WordPress runs MySQL non-strict,
				// so an out-of-range value would clamp silently on save.
				if ( null !== $value && '' !== $value ) {
					$str = (string) $value;
					if ( ! preg_match( '/^-?\d+$/', $str ) ) {
						$errors[] = [
							'field'   => $field,
							'value'   => $value,
							'message' => __( 'Menu order must be a whole number.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						];
					} elseif ( ! self::menu_order_in_int32_range( $str ) ) {
						$errors[] = [
							'field'   => $field,
							'value'   => $value,
							'message' => __( 'Menu order is out of range.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						];
					}
				}
			} elseif ( 'product_url' === $field ) {
				// External-product destination link. Policy (server authoritative):
				// - non-string (array/object) is rejected outright: esc_url_raw()
				//   would throw or a (string) cast would store the literal "Array";
				// - empty clears the field;
				// - otherwise valid iff esc_url_raw() keeps something, i.e. only
				//   disallowed protocols (javascript:, data:, ...) are rejected.
				//   Anything wp_allowed_protocols() permits (http, https, ftp,
				//   mailto, tel, ...) is accepted, matching WooCommerce's own
				//   product-data panel — being stricter would break bulk
				//   prepend/append over legitimately stored non-http values.
				//   Schemeless input ("example.com") is accepted and normalized to
				//   http:// on save.
				//
				// Validated against the TRIMMED value, matching what the write path
				// in apply_field_change() actually stores.
				if ( null !== $value && ! is_string( $value ) ) {
					$errors[] = [
						'field'   => $field,
						'value'   => $value,
						'message' => __( 'Product URL must be text.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
					];
				} elseif ( null !== $value && '' !== trim( $value ) && '' === esc_url_raw( trim( $value ) ) ) {
					$errors[] = [
						'field'   => $field,
						'value'   => $value,
						'message' => __( 'Product URL is not a valid URL.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
					];
				}
			} elseif ( in_array( $field, [ 'weight', 'length', 'width', 'height' ], true ) ) {
				// Weight/dimension validation.
				$sanitized = trim( (string) $value );
				if ( '' !== $sanitized ) {
					$decimal = wc_format_decimal( $sanitized );
					if ( ! is_numeric( $decimal ) ) {
						$errors[] = [
							'field'   => $field,
							'value'   => $value,
							'message' => sprintf(
								/* translators: %s: field name */
								__( 'Invalid numeric value for %s.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
								$field
							),
						];
					} elseif ( (float) $decimal < 0 ) {
						$errors[] = [
							'field'   => $field,
							'value'   => $value,
							'message' => sprintf(
								/* translators: %s: field name */
								__( '%s must be a positive number.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
								ucfirst( $field )
							),
						];
					}
				}
			} elseif ( 'date_created' === $field ) {
				// Publish date (post_date) — REQUIRED. Unlike sale dates it cannot be
				// emptied (every post has a post_date; an empty value would reset it to
				// "now" on save). Must be a valid Y-m-d or Y-m-d H:i:s (a bare date is
				// accepted for back-compat; WC pads it to 00:00:00). Future dates are allowed.
				$sanitized = sanitize_text_field( (string) $value );
				if ( '' === $sanitized ) {
					$errors[] = [
						'field'   => $field,
						'value'   => $value,
						'message' => __( 'Published date cannot be empty.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
					];
				} elseif ( ! preg_match( '/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}:\d{2})?$/', $sanitized ) ) {
					$errors[] = [
						'field'   => $field,
						'value'   => $value,
						'message' => __( 'Invalid date format for Published on. Expected YYYY-MM-DD or YYYY-MM-DD HH:MM:SS.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
					];
				} else {
					$parts = explode( '-', substr( $sanitized, 0, 10 ) );
					$valid = checkdate( (int) $parts[1], (int) $parts[2], (int) $parts[0] );
					if ( $valid && strlen( $sanitized ) > 10 ) {
						// Time part present: the regex guarantees an exact HH:MM:SS shape.
						list( $h, $i, $s ) = array_map( 'intval', explode( ':', substr( $sanitized, 11 ) ) );
						$valid = ( $h <= 23 && $i <= 59 && $s <= 59 );
					}
					if ( ! $valid ) {
						$errors[] = [
							'field'   => $field,
							'value'   => $value,
							'message' => __( 'Invalid date for Published on.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						];
					}
				}
			} elseif ( in_array( $field, [ 'date_on_sale_from', 'date_on_sale_to' ], true ) ) {
				// Date validation — must be empty or Y-m-d format.
				$sanitized = sanitize_text_field( (string) $value );
				if ( '' !== $sanitized && ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $sanitized ) ) {
					$errors[] = [
						'field'   => $field,
						'value'   => $value,
						'message' => sprintf(
							/* translators: %s: field name */
							__( 'Invalid date format for %s. Expected YYYY-MM-DD.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
							$field
						),
					];
				} elseif ( '' !== $sanitized ) {
					$parts = explode( '-', $sanitized );
					if ( ! checkdate( (int) $parts[1], (int) $parts[2], (int) $parts[0] ) ) {
						$errors[] = [
							'field'   => $field,
							'value'   => $value,
							'message' => sprintf(
								/* translators: %s: field name */
								__( 'Invalid date for %s.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
								$field
							),
						];
					}
				}
			} elseif ( in_array( $field, [ 'categories', 'tags' ], true ) ) {
				if ( ! is_array( $value ) ) {
					$errors[] = [
						'field'   => $field,
						'value'   => $value,
						'message' => __( 'Must be an array of terms.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
					];
				} else {
					$taxonomy = 'categories' === $field ? 'product_cat' : 'product_tag';
					foreach ( $value as $term_data ) {
						if ( ! is_array( $term_data ) || ( ! isset( $term_data['id'] ) && ! isset( $term_data['name'] ) ) ) {
							$errors[] = [
								'field'   => $field,
								'value'   => $value,
								'message' => __( 'Invalid term data format.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
							];
							break;
						}
						// A NEW term (id <= 0) under a parent that no longer exists (#242):
						// wp_insert_term() would fail with `missing_parent` at apply time and
						// the term would be dropped from the list while the item reports
						// success. Reject the item here instead. Every offending term is
						// reported (a preset can carry several). Read-only: validate_item()
						// is a dry-run seam (Operation History pre-flight).
						$parent_error = self::missing_parent_error( $field, $value, $term_data, $taxonomy );
						if ( null !== $parent_error ) {
							$errors[] = $parent_error;
						}
					}
				}
			} elseif ( 'image_id' === $field ) {
				$int_val = (int) $value;
				if ( $int_val < 0 ) {
					$errors[] = [
						'field'   => $field,
						'value'   => $value,
						'message' => __( 'Invalid image ID.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
					];
				}
			} elseif ( 'gallery_image_ids' === $field ) {
				if ( ! is_array( $value ) ) {
					$errors[] = [
						'field'   => $field,
						'value'   => $value,
						'message' => __( 'Gallery must be an array of image IDs.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
					];
				} else {
					// Empty array is valid — this is the "clear gallery" path.
					foreach ( $value as $gid ) {
						if ( ! self::is_positive_int_id( $gid ) ) {
							$errors[] = [
								'field'   => $field,
								'value'   => $value,
								'message' => __( 'Invalid gallery image ID.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
							];
							break;
						}
					}
				}
			} elseif ( in_array( $field, [ 'upsell_ids', 'cross_sell_ids' ], true ) ) {
				// Accepts both wire shapes the normaliser accepts: int[] (Operation History
				// restore) and [{ id: int }] (the grid). Existence is deliberately NOT
				// checked — dead refs are preserved, see normalize_product_refs().
				if ( ! is_array( $value ) ) {
					$errors[] = [
						'field'   => $field,
						'value'   => $value,
						'message' => __( 'Linked products must be an array of product IDs.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
					];
				} else {
					// Empty array is valid — this is the "clear" path.
					foreach ( $value as $ref ) {
						$ref_id = is_array( $ref ) ? ( $ref['id'] ?? null ) : $ref;
						if ( ! self::is_positive_int_id( $ref_id ) ) {
							$errors[] = [
								'field'   => $field,
								'value'   => $value,
								'message' => __( 'Invalid linked product ID.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
							];
							break;
						}
					}
				}
			} elseif ( 'sku' === $field ) {
				$sanitized = sanitize_text_field( (string) $value );
				if ( '' !== $sanitized && ! wc_product_has_unique_sku( $product->get_id(), $sanitized ) ) {
					$errors[] = [
						'field'   => 'sku',
						'value'   => $value,
						'message' => sprintf(
							/* translators: %s: the duplicate SKU value */
							__( 'SKU "%s" is already in use by another product.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
							$sanitized
						),
					];
				}
			} elseif ( 'global_unique_id' === $field ) {
				// GTIN (#250). Both checks run here, not only in the setter, so the
				// failure comes back on the field (a red cell, not a '_general' toast)
				// and Pro's restore preflight, which dry-runs validate_item(), sees a
				// GTIN another product has taken since. Uniqueness is skipped for
				// empty() values ('' and '0'), exactly as set_global_unique_id() does.
				$gtin = self::normalize_gtin( $value );
				if ( ( null !== $value && ! is_scalar( $value ) ) || ! self::is_valid_gtin_format( $gtin ) ) {
					$errors[] = [
						'field'   => 'global_unique_id',
						'value'   => $value,
						'message' => sprintf(
							/* translators: %s: the submitted GTIN / UPC / EAN / ISBN value */
							__( 'GTIN "%s" is not valid. Use digits and hyphens only; an X is allowed only as the last character.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
							is_scalar( $value ) ? (string) $value : ''
						),
					];
				} elseif ( ! empty( $gtin ) && ! wc_product_has_global_unique_id( $product->get_id(), $gtin ) ) {
					$errors[] = [
						'field'   => 'global_unique_id',
						'value'   => $value,
						'message' => sprintf(
							/* translators: %s: the duplicate GTIN / UPC / EAN / ISBN value */
							__( 'GTIN "%s" is already in use by another product.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
							$gtin
						),
					];
				}
			}

			// Enum validation.
			if ( 'stock_status' === $field ) {
				$sanitized = sanitize_text_field( (string) $value );
				if ( ! in_array( $sanitized, Product_Helper::get_stock_status_keys(), true ) ) {
					$errors[] = [
						'field'   => $field,
						'value'   => $value,
						'message' => sprintf(
							/* translators: %s: stock status value */
							__( 'Invalid stock status: %s', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
							$sanitized
						),
					];
				}
			} elseif ( 'status' === $field ) {
				$sanitized = sanitize_text_field( (string) $value );
				$allowed_values = self::ALLOWED_STATUSES[ $type ] ?? self::ALLOWED_STATUSES['default'];
				if ( ! in_array( $sanitized, $allowed_values, true ) ) {
					$errors[] = [
						'field'   => $field,
						'value'   => $value,
						'message' => sprintf(
							/* translators: %s: status value */
							__( 'Invalid status: %s', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
							$sanitized
						),
					];
				}
			} elseif ( 'catalog_visibility' === $field ) {
				$sanitized = sanitize_text_field( (string) $value );
				if ( ! in_array( $sanitized, self::ALLOWED_CATALOG_VISIBILITY, true ) ) {
					$errors[] = [
						'field'   => $field,
						'value'   => $value,
						'message' => sprintf(
							/* translators: %s: visibility value */
							__( 'Invalid catalog visibility: %s', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
							$sanitized
						),
					];
				}
			} elseif ( 'backorders' === $field ) {
				$sanitized = sanitize_text_field( (string) $value );
				if ( ! in_array( $sanitized, self::ALLOWED_BACKORDERS, true ) ) {
					$errors[] = [
						'field'   => $field,
						'value'   => $value,
						'message' => sprintf(
							/* translators: %s: backorders value */
							__( 'Invalid backorders value: %s', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
							$sanitized
						),
					];
				}
			} elseif ( 'shipping_class' === $field ) {
				// Unlike the enums above the vocabulary is per-site, so validate
				// against the taxonomy itself. The wire value must be a STRING, and
				// only the exact empty string '' means "clear" (no class on a parent,
				// "same as parent" on a variation). A non-string (null, false, an
				// array) is invalid input, not an implicit clear — and so is a
				// non-empty string that sanitize_title() reduces to '' (junk like
				// '!!!'). Conflating either with the real empty-string clear would
				// silently wipe an existing shipping class instead of rejecting the
				// request.
				if ( ! is_string( $value ) ) {
					$errors[] = [
						'field'   => $field,
						'value'   => $value,
						'message' => __( 'Shipping class must be a string.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
					];
				} else {
					$sanitized = sanitize_title( $value );
					if ( '' !== $value && '' === $sanitized ) {
						$errors[] = [
							'field'   => $field,
							'value'   => $value,
							'message' => sprintf(
								/* translators: %s: shipping class slug */
								__( 'Unknown shipping class: %s', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
								$value
							),
						];
					} elseif ( '' !== $sanitized && ! get_term_by( 'slug', $sanitized, 'product_shipping_class' ) ) {
						$errors[] = [
							'field'   => $field,
							'value'   => $value,
							'message' => sprintf(
								/* translators: %s: shipping class slug */
								__( 'Unknown shipping class: %s', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
								$sanitized
							),
						];
					}
				}
			} elseif ( 'product_tax_status' === $field ) {
				// Exact wire vocabulary. WooCommerce's setter would turn '' into
				// 'taxable' and lowercase the rest, so a sloppy value must be
				// rejected here rather than saved as something else.
				if ( ! is_string( $value ) || ! in_array( $value, self::ALLOWED_TAX_STATUSES, true ) ) {
					$errors[] = [
						'field'   => $field,
						'value'   => $value,
						'message' => sprintf(
							/* translators: %s: tax status value */
							__( 'Invalid tax status: %s', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
							is_scalar( $value ) ? (string) $value : gettype( $value )
						),
					];
				}
			} elseif ( 'product_tax_class' === $field ) {
				$message = self::tax_class_error( $value, $type );
				if ( null !== $message ) {
					$errors[] = [
						'field'   => $field,
						'value'   => $value,
						'message' => $message,
					];
				}
			} elseif ( 'slug' === $field ) {
				// Same shape as shipping_class above: the wire value must be a STRING and
				// only the exact empty string '' means "clear" (WP then regenerates the
				// slug from the title on published products and leaves drafts blank). A
				// non-string (null, false, an array) is invalid input, not an implicit
				// clear, and so is a non-empty string that sanitize_title() reduces to ''
				// (junk like '!!!') or to '0': wp_insert_post() tests empty( $post_name ),
				// so either would silently regenerate (published) or blank (draft) it.
				// Length is the third: sanitize_title() cuts the encoded form at
				// SLUG_MAX_BYTES without a word, and the batch re-read would then report
				// the shortened value as a success (#212). slug_exceeds_wp_limit()
				// observes the real 'sanitize_title' chain, so it is exact on this
				// install — third-party slug filters included — rather than a guess.
				if ( ! is_string( $value ) ) {
					$errors[] = [
						'field'   => $field,
						'value'   => $value,
						'message' => __( 'Slug must be a string.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
					];
				} elseif ( '' !== $value ) {
					$sanitized = sanitize_title( $value );
					if ( empty( $sanitized ) ) {
						$errors[] = [
							'field'   => $field,
							'value'   => $value,
							'message' => __( 'Slug must contain at least one URL-safe character and cannot be "0".', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						];
					} elseif ( self::slug_exceeds_wp_limit( $value ) ) {
						$errors[] = [
							'field'   => $field,
							'value'   => $value,
							'message' => __( 'Slug is too long after URL encoding. Shorten it and try again.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
						];
					}
				}
			}
		}

		return $errors;
	}

	/**
	 * Apply a single field change to a product.
	 *
	 * @param \WC_Product $product
	 * @param string      $field
	 * @param mixed       $value
	 * @param string      $type
	 * @return string[] Item warnings raised while applying (the taxonomy branch,
	 *                  #242, and HTML removed by the description sanitiser, #248);
	 *                  merged into the batch item's `warnings` by batch_update().
	 * @throws \InvalidArgumentException If validation fails.
	 */
	private function apply_field_change( \WC_Product $product, string $field, $value, string $type ): array {
		switch ( $field ) {
			case 'name':
				$product->set_name( sanitize_text_field( (string) $value ) );
				break;

			case 'sku':
				$product->set_sku( sanitize_text_field( (string) $value ) );
				break;

			case 'global_unique_id':
				// Format and uniqueness were checked in validate_changes(); a GTIN
				// taken between the two raises WC_Data_Exception into the item's
				// '_general' catch.
				$product->set_global_unique_id( self::normalize_gtin( $value ) );
				break;

			case 'slug':
				// sanitize_title(), not sanitize_text_field(): it is what wp_insert_post()
				// will apply anyway, so an already-canonical value is a set_prop() no-op
				// and never enters $changes. '' follows WP's empty-post_name rule —
				// regenerated from the title on published products, kept empty on
				// draft/pending. Uniqueness (-2, -3…) is WP's wp_unique_post_slug() and
				// applies to PUBLISHED products only — wp_unique_post_slug() returns early
				// for draft/pending, so drafts can hold duplicate slugs until publish, as
				// in WP's own editor. The batch response re-reads the product, so the
				// client receives the STORED slug (urldecoded by Product_Helper) rather
				// than an echo of its input. validate_changes() has already rejected
				// non-strings, values that sanitize to '' or '0', and values whose
				// encoded form sanitize_title() would silently cut at SLUG_MAX_BYTES.
				$product->set_slug( sanitize_title( (string) $value ) );
				break;

			case 'button_text':
				// External-only (allowlist-gated): set_button_text() exists only on
				// WC_Product_External. The instanceof guard turns a misconfigured
				// wcabe_g2_allowed_fields filter into a no-op instead of a fatal.
				if ( $product instanceof \WC_Product_External ) {
					$product->set_button_text( sanitize_text_field( (string) $value ) );
				}
				break;

			case 'product_url':
				// External-only (allowlist-gated), same instanceof rationale as
				// button_text above.
				//
				// esc_url_raw() here is load-bearing: WooCommerce sanitizes in the
				// GETTER (WC_Product_External::get_product_url() wraps esc_url_raw),
				// not the setter — set_product_url() only runs
				// htmlspecialchars_decode(). WC's own admin sanitizes before calling
				// the setter for the same reason. Passing the raw value would store
				// "example.com" in _product_url while the getter and grid display
				// "http://example.com", and the SQL filter matches the raw stored
				// meta — so the column users see would silently diverge from what
				// the filter finds. Canonicalize here so meta, getter and filter agree.
				//
				// trim() BEFORE esc_url_raw() is load-bearing, not tidiness: esc_url()
				// only LTRIMS, then percent-encodes the spaces it kept, so a
				// copy-pasted "https://a.com " would be stored as "https://a.com%20"
				// — a silently broken affiliate link. Every other text field escapes
				// this via sanitize_text_field(), which trims; esc_url_raw() does not.
				if ( $product instanceof \WC_Product_External ) {
					$product->set_product_url( esc_url_raw( trim( (string) $value ) ) );
				}
				break;

			case 'regular_price':
				$product->set_regular_price( wc_format_decimal( (string) $value ) );
				break;

			case 'sale_price':
				$sanitized = trim( (string) $value );
				if ( '' === $sanitized ) {
					$product->set_sale_price( '' );
				} else {
					$product->set_sale_price( wc_format_decimal( $sanitized ) );
				}
				break;

			case 'cogs_value':
				// Native WooCommerce Cost of Goods Sold. Route through the CRUD
				// setter (not raw post meta) so $product->save() persists it
				// rather than clobbering it from the in-memory cogs_value prop.
				// No-op when the feature is off — set_cogs_value() would emit
				// wc_doing_it_wrong() otherwise. batch_update() already skips the
				// field with a per-item warning before reaching here (#153); this
				// guard stays as defence in depth for any other caller.
				if ( Product_Helper::is_cogs_enabled() ) {
					$sanitized = trim( (string) $value );
					$product->set_cogs_value( '' === $sanitized ? null : (float) wc_format_decimal( $sanitized ) );
				}
				break;

			case 'stock_quantity':
				if ( null === $value || '' === $value ) {
					$product->set_stock_quantity( null );
				} else {
					$product->set_stock_quantity( wc_stock_amount( $value ) );
				}
				break;

			case 'menu_order':
				// Native wp_posts.menu_order. No "unset" state — an empty value
				// resets to 0. set_menu_order() casts via intval() (validated as an
				// integer upstream in validate_changes()).
				$product->set_menu_order( ( '' === $value || null === $value ) ? 0 : (int) $value );
				break;

			case 'stock_status':
				$sanitized = sanitize_text_field( (string) $value );
				if ( ! in_array( $sanitized, Product_Helper::get_stock_status_keys(), true ) ) {
					throw new \InvalidArgumentException(
						sprintf(
							/* translators: %s: stock status value */
							esc_html__( 'Invalid stock status: %s', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
							esc_html( $sanitized )
						)
					);
				}
				$product->set_stock_status( $sanitized );
				break;

			case 'status':
				$sanitized      = sanitize_text_field( (string) $value );
				$allowed_values = self::ALLOWED_STATUSES[ $type ] ?? self::ALLOWED_STATUSES['default'];
				if ( ! in_array( $sanitized, $allowed_values, true ) ) {
					throw new \InvalidArgumentException(
						sprintf(
							/* translators: %s: status value */
							esc_html__( 'Invalid status: %s', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
							esc_html( $sanitized )
						)
					);
				}
				$product->set_status( $sanitized );
				break;

			case 'catalog_visibility':
				$sanitized = sanitize_text_field( (string) $value );
				if ( ! in_array( $sanitized, self::ALLOWED_CATALOG_VISIBILITY, true ) ) {
					throw new \InvalidArgumentException(
						sprintf(
							/* translators: %s: visibility value */
							esc_html__( 'Invalid catalog visibility: %s', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
							esc_html( $sanitized )
						)
					);
				}
				$product->set_catalog_visibility( $sanitized );
				break;

			case 'categories':
			case 'tags':
				return $this->apply_taxonomy_change( $product, $field, $value );

			case 'purchase_note':
				// Filtered for every user, as WooCommerce's own editor does — see
				// sanitize_purchase_note_html(). Variations never reach here: the
				// allowlist leaves them out, because WooCommerce never reads a
				// variation's own _purchase_note (it falls back to the parent's).
				$sanitized = self::sanitize_html_for_field( $field, (string) $value );
				$product->set_purchase_note( $sanitized['value'] );
				if ( [] !== $sanitized['losses'] ) {
					return [
						sprintf(
							/* translators: %s: semicolon-separated list of HTML changes */
							__( 'Purchase note: some HTML was removed because WooCommerce does not allow it in purchase notes — %s.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
							implode( '; ', Html_Loss_Detector::describe( $sanitized['losses'] ) )
						),
					];
				}
				break;

			case 'description':
			case 'short_description':
				$sanitized = self::sanitize_html_for_field( $field, (string) $value );
				if ( 'description' === $field ) {
					$product->set_description( $sanitized['value'] );
				} else {
					$product->set_short_description( $sanitized['value'] );
				}
				if ( [] !== $sanitized['losses'] ) {
					return [
						sprintf(
							/* translators: 1: field label (Description / Short description), 2: semicolon-separated list of HTML changes */
							__( '%1$s: some HTML was removed because your account is not allowed to save it — %2$s.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
							'description' === $field
								? __( 'Description', 'wpmelon-advanced-bulk-edit-for-woocommerce' )
								: __( 'Short description', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
							implode( '; ', Html_Loss_Detector::describe( $sanitized['losses'] ) )
						),
					];
				}
				break;

			case 'weight':
				$sanitized = trim( (string) $value );
				$product->set_weight( '' === $sanitized ? '' : wc_format_decimal( $sanitized ) );
				break;

			case 'length':
				$sanitized = trim( (string) $value );
				$product->set_length( '' === $sanitized ? '' : wc_format_decimal( $sanitized ) );
				break;

			case 'width':
				$sanitized = trim( (string) $value );
				$product->set_width( '' === $sanitized ? '' : wc_format_decimal( $sanitized ) );
				break;

			case 'height':
				$sanitized = trim( (string) $value );
				$product->set_height( '' === $sanitized ? '' : wc_format_decimal( $sanitized ) );
				break;

			case 'date_created':
				// Publish date (post_date). Validation guarantees a non-empty, valid
				// Y-m-d or Y-m-d H:i:s; guard defensively so an empty value never resets
				// post_date to "now". set_date_created() interprets the string as
				// site-local and persists post_date at full date-time granularity (a bare
				// Y-m-d is padded to 00:00:00 site time).
				$sanitized = sanitize_text_field( (string) $value );
				if ( '' !== $sanitized ) {
					$product->set_date_created( $sanitized );
				}
				break;

			case 'date_on_sale_from':
				$sanitized = sanitize_text_field( (string) $value );
				$product->set_date_on_sale_from( '' === $sanitized ? null : $sanitized );
				break;

			case 'date_on_sale_to':
				// The sale runs through the END of the chosen day: local 23:59:59, as
				// WooCommerce's product and variation editors, Quick Edit and variation
				// bulk edit store it. A bare Y-m-d would be read as local midnight at the
				// START of the day, and is_on_sale() / the scheduled sale end compare the
				// stored instant with now, so the sale would end a day early (#330).
				// An offset-less string is read in the site timezone, like WC's own.
				// validate_changes() admits only '' or a valid Y-m-d, but a
				// wcabe_g2_validate_extra_fields callback can drop its error; the time
				// is appended only to a bare date, because 'Y-m-d H:i:s 23:59:59' would
				// not parse and WC would store the epoch.
				$sanitized = sanitize_text_field( (string) $value );
				if ( '' === $sanitized ) {
					$product->set_date_on_sale_to( null );
				} elseif ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $sanitized ) ) {
					$product->set_date_on_sale_to( $sanitized . ' 23:59:59' );
				} else {
					$product->set_date_on_sale_to( $sanitized );
				}
				break;

			case 'featured':
				$product->set_featured( filter_var( $value, FILTER_VALIDATE_BOOLEAN ) );
				break;

			case 'virtual':
				$product->set_virtual( filter_var( $value, FILTER_VALIDATE_BOOLEAN ) );
				break;

			case 'downloadable':
				$product->set_downloadable( filter_var( $value, FILTER_VALIDATE_BOOLEAN ) );
				break;

			case 'manage_stock':
				$product->set_manage_stock( filter_var( $value, FILTER_VALIDATE_BOOLEAN ) );
				break;

			case 'backorders':
				$sanitized = sanitize_text_field( (string) $value );
				if ( ! in_array( $sanitized, self::ALLOWED_BACKORDERS, true ) ) {
					throw new \InvalidArgumentException(
						sprintf(
							/* translators: %s: backorders value */
							esc_html__( 'Invalid backorders value: %s', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
							esc_html( $sanitized )
						)
					);
				}
				$product->set_backorders( $sanitized );
				break;

			case 'image_id':
				$product->set_image_id( absint( $value ) );
				break;

			case 'gallery_image_ids':
				$ids = array_map( 'absint', (array) $value );
				$product->set_gallery_image_ids( $ids );
				break;

			case 'upsell_ids':
				$product->set_upsell_ids( self::normalize_product_refs( $value, $product->get_id() ) );
				break;

			case 'cross_sell_ids':
				$product->set_cross_sell_ids( self::normalize_product_refs( $value, $product->get_id() ) );
				break;

			case 'shipping_class':
				$sanitized = sanitize_title( (string) $value );
				if ( '' === $sanitized ) {
					// 0 makes WC write an empty term list: no class on a parent,
					// "same as parent" on a variation. Both are the same clear.
					$product->set_shipping_class_id( 0 );
					break;
				}
				$term = get_term_by( 'slug', $sanitized, 'product_shipping_class' );
				if ( ! $term ) {
					throw new \InvalidArgumentException(
						sprintf(
							/* translators: %s: shipping class slug */
							esc_html__( 'Unknown shipping class: %s', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
							esc_html( $sanitized )
						)
					);
				}
				$product->set_shipping_class_id( (int) $term->term_id );
				break;

			case 'product_tax_status':
				if ( ! is_string( $value ) || ! in_array( $value, self::ALLOWED_TAX_STATUSES, true ) ) {
					throw new \InvalidArgumentException(
						sprintf(
							/* translators: %s: tax status value */
							esc_html__( 'Invalid tax status: %s', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
							esc_html( is_scalar( $value ) ? (string) $value : gettype( $value ) )
						)
					);
				}
				$product->set_tax_status( $value );
				break;

			case 'product_tax_class':
				// Checked again here: WooCommerce's setter silently saves an unknown
				// class (or 'parent' on a product) as Standard.
				$message = self::tax_class_error( $value, $type );
				if ( null !== $message ) {
					throw new \InvalidArgumentException( esc_html( $message ) );
				}
				$product->set_tax_class( (string) $value );
				break;
		}

		return [];
	}

	/**
	 * Why a tax class wire value is invalid for a product type, or null when it
	 * is valid (#392). The value must be a STRING: '' is Standard, 'parent'
	 * ("Same as parent") exists on variations only, and anything else must be
	 * one of the site's class slugs exactly — no sanitising, because
	 * WC_Product::set_tax_class() would quietly turn an unknown value into
	 * Standard instead of failing.
	 *
	 * @param mixed  $value The wire value.
	 * @param string $type  The product type.
	 */
	private static function tax_class_error( $value, string $type ): ?string {
		if ( ! is_string( $value ) ) {
			return __( 'Tax class must be a string.', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
		}
		if ( '' === $value ) {
			return null;
		}
		if ( self::TAX_CLASS_PARENT === $value ) {
			return 'variation' === $type
				? null
				: __( 'Same as parent is only available on variations.', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
		}
		if ( in_array( $value, Product_Helper::get_tax_class_slugs(), true ) ) {
			return null;
		}
		return sprintf(
			/* translators: %s: tax class slug */
			__( 'Unknown tax class: %s', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
			$value
		);
	}

	/**
	 * Is $v a positive integer id — strictly?
	 *
	 * NOT is_numeric() followed by a cast. is_numeric() accepts '1.9', '1e3', '+12', ' 12' and
	 * '-7', and the (int)/absint() cast that follows SILENTLY REWRITES them: (int)'1e3' is 1000,
	 * (int)'1.9' is 1, absint('-7') is 7. A value that passed validation would then be written
	 * as a DIFFERENT id. This is the same trap search_products() documents at its ctype_digit()
	 * call, and the same one it notes WooCommerce core falls into.
	 *
	 * ctype_digit() alone is not enough either: it passes arbitrarily long digit strings, and
	 * (int)'999999999999999999999999' saturates to PHP_INT_MAX. The round-trip below pins the
	 * cast as lossless. It also rejects leading-zero forms like '012'.
	 *
	 * Shared by the linked-product and gallery_image_ids validators — both feed a cast.
	 *
	 * @param mixed $v
	 * @return bool
	 */
	private static function is_positive_int_id( $v ): bool {
		if ( is_int( $v ) ) {
			return $v > 0;
		}

		if ( is_string( $v ) ) {
			return ctype_digit( $v ) && (string) (int) $v === $v && (int) $v > 0;
		}

		// Floats, bools, null, arrays, objects. A JSON `12` decodes to a PHP int, and JS
		// JSON.stringify(12.0) emits "12", so no legitimate client lands here.
		return false;
	}

	/**
	 * Normalise a linked-product list to an ordered int[].
	 *
	 * Accepts BOTH wire shapes, deliberately:
	 *
	 *   [ { id: 12, name: …, sku: … }, … ]  — from the grid, which needs names to render
	 *   [ 12, 45, 900 ]                     — raw ints
	 *
	 * The raw-int path is not hypothetical. Operation History captures the canonical CRUD
	 * value (an int[]) and Pro_History_Input_Adapter::to_input() is an identity passthrough,
	 * so restore replays int[] straight back through here. Without dual-shape support,
	 * restore breaks. It also makes a future paste-from-spreadsheet path work for free.
	 *
	 * Rules, in order:
	 *   1. Take each entry's id ('id' when it's an object/array, else the entry itself).
	 *   2–3. Canonicalise through Product_Helper::canonical_ref_ids(): positive ints,
	 *      FIRST-occurrence dedupe (order is data — WooCommerce renders upsells in stored
	 *      order), self-reference dropped, re-indexed. That helper is the ONE definition
	 *      Operation History also captures through, so the two cannot drift (#156). (Self
	 *      is also dropped client-side, per row, so the bulk preview shows what actually
	 *      lands; this is the server-side backstop.)
	 *   4. Do NOT check existence. WooCommerce core's set_upsell_ids() stores whatever it
	 *      is given, which is exactly why dead refs accumulate in real stores. We match it
	 *      and surface dead refs in the UI instead, so a user who never touches a dead chip
	 *      keeps it. Silently mutating data the user didn't touch is what erodes trust in a
	 *      tool that writes to a hundred products at once.
	 *   5. An empty array is valid — that is Clear.
	 *
	 * Note this runs AFTER validate_changes(), whose is_positive_int_id() gate has already
	 * rejected any entry whose (int) cast would be lossy — so the casts below are safe.
	 *
	 * @param mixed $value    int[] or array of { id: int }.
	 * @param int   $self_id  The product being written (excluded from its own list).
	 * @return int[]
	 */
	private static function normalize_product_refs( $value, int $self_id ): array {
		if ( ! is_array( $value ) ) {
			return [];
		}

		$ids = [];

		foreach ( $value as $entry ) {
			if ( is_array( $entry ) ) {
				$id = isset( $entry['id'] ) ? (int) $entry['id'] : 0;
			} elseif ( is_object( $entry ) ) {
				$id = isset( $entry->id ) ? (int) $entry->id : 0;
			} else {
				$id = (int) $entry;
			}

			$ids[] = $id;
		}

		return Product_Helper::canonical_ref_ids( $ids, $self_id );
	}

	/**
	 * Apply a taxonomy (categories/tags) change to a product.
	 *
	 * Accepts an array of {id, name} objects.
	 * - id > 0: use existing term ID.
	 * - id <= 0 + name: look up by name AND parent (hierarchical) or create
	 *   the term under that parent.
	 *
	 * @param \WC_Product $product
	 * @param string      $field 'categories' or 'tags'.
	 * @param mixed       $value Array of {id, name} objects.
	 * @return string[] Item warnings: one per new term that could not be created
	 *                  and one per existing term id that no longer resolves.
	 */
	private function apply_taxonomy_change( \WC_Product $product, string $field, $value ): array {
		if ( ! is_array( $value ) ) {
			return [];
		}

		$taxonomy = 'categories' === $field ? 'product_cat' : 'product_tag';
		$term_ids = [];
		$warnings = [];

		foreach ( $value as $term_data ) {
			if ( ! is_array( $term_data ) ) {
				continue;
			}

			$term_id = isset( $term_data['id'] ) ? (int) $term_data['id'] : 0;
			$name    = isset( $term_data['name'] ) ? sanitize_text_field( (string) $term_data['name'] ) : '';
			$parent  = isset( $term_data['parent'] ) ? absint( $term_data['parent'] ) : 0;

			if ( $term_id > 0 ) {
				$term = get_term( $term_id, $taxonomy );
				if ( $term && ! is_wp_error( $term ) ) {
					$term_ids[] = $term_id;
				} else {
					// An existing term deleted between load and save: never drop it
					// silently while the item reports success (#242 follow-up).
					$warnings[] = self::term_missing_warning( $term_id, $name );
				}
			} elseif ( $name ) {
				// Look up existing term by name AND parent.
				$existing_id = Term_Helper::find_existing_term( $name, $taxonomy, $parent );
				if ( $existing_id > 0 ) {
					$term_ids[] = $existing_id;
				} else {
					// Create new term.
					$insert_args = [];
					if ( $parent > 0 ) {
						$insert_args['parent'] = $parent;
					}
					$result = wp_insert_term( $name, $taxonomy, $insert_args );
					if ( ! is_wp_error( $result ) ) {
						$term_ids[] = $result['term_id'];
					} else {
						// validate_changes() already rejects a missing parent; this is the
						// residual race (parent deleted between validate and insert, or any
						// other insert failure). Never drop the term silently (#242).
						$warnings[] = self::term_create_failed_warning( $name, $result );
					}
				}
			}
		}

		if ( 'categories' === $field ) {
			$product->set_category_ids( $term_ids );
		} else {
			$product->set_tag_ids( $term_ids );
		}

		return $warnings;
	}

	/**
	 * Whether a parent term id does NOT resolve in the given taxonomy.
	 *
	 * Read-only. A parent belonging to another taxonomy counts as missing
	 * (get_term() returns a WP_Error for a taxonomy mismatch).
	 *
	 * @param int    $parent   Parent term id (> 0).
	 * @param string $taxonomy Taxonomy the new term will be created in.
	 */
	public static function term_parent_missing( int $parent, string $taxonomy ): bool {
		$term = get_term( $parent, $taxonomy );
		return ! $term || is_wp_error( $term );
	}

	/**
	 * Validation error for a NEW term (id <= 0) whose parent no longer resolves,
	 * or null when the term data does not describe that case.
	 *
	 * Shared with extension validators (Pro custom taxonomies) so both surfaces
	 * decide and word the rejection identically. Read-only.
	 *
	 * @param string $field     The changes key the error is reported under.
	 * @param mixed  $value     The full field value (echoed back in the error).
	 * @param array  $term_data One {id, name, parent} entry of that value.
	 * @param string $taxonomy  Taxonomy the term would be created in.
	 * @return array{field: string, value: mixed, message: string}|null
	 */
	public static function missing_parent_error( string $field, $value, array $term_data, string $taxonomy ): ?array {
		$term_id = isset( $term_data['id'] ) ? (int) $term_data['id'] : 0;
		$parent  = isset( $term_data['parent'] ) ? absint( $term_data['parent'] ) : 0;
		if ( $term_id > 0 || $parent <= 0 || ! self::term_parent_missing( $parent, $taxonomy ) ) {
			return null;
		}

		return [
			'field'   => $field,
			'value'   => $value,
			'message' => sprintf(
				/* translators: %s: name of the new term */
				__( 'Parent term no longer exists for "%s".', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				sanitize_text_field( (string) ( $term_data['name'] ?? '' ) )
			),
		];
	}

	/**
	 * Item warning for an existing term id that no longer resolves at save time.
	 *
	 * Shared with extension save handlers (Pro custom taxonomies).
	 *
	 * @param int    $term_id The term id the client sent.
	 * @param string $name    Sanitized term name as the client knew it ('' if absent).
	 */
	public static function term_missing_warning( int $term_id, string $name ): string {
		return sprintf(
			/* translators: 1: term name, 2: term id */
			__( 'Term "%1$s" (ID %2$d) no longer exists and was skipped.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
			$name,
			$term_id
		);
	}

	/**
	 * Item warning for a new term that wp_insert_term() refused to create.
	 *
	 * Shared with extension save handlers (Pro custom taxonomies) so the two
	 * surfaces word the same failure the same way.
	 *
	 * @param string    $name  Sanitized term name.
	 * @param \WP_Error $error The wp_insert_term() error.
	 */
	public static function term_create_failed_warning( string $name, \WP_Error $error ): string {
		return sprintf(
			/* translators: 1: term name, 2: WordPress error message */
			__( 'Term "%1$s" could not be created and was skipped: %2$s', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
			$name,
			$error->get_error_message()
		);
	}

	/**
	 * Whether a menu_order string — already matching /^-?\d+$/ — fits the signed
	 * 32-bit range (self::MENU_ORDER_MIN..MAX).
	 *
	 * Compares as strings (magnitude length, then lexically) to stay
	 * platform-independent: a lossy (int) cast of an out-of-range value clamps to
	 * PHP_INT_MAX on 32-bit builds and would wrongly pass. Leading zeros are
	 * tolerated (mirrors the regex and the frontend): '0005' → 5, '0'/'-0' → 0.
	 *
	 * @param string $value Digit string, optionally sign-prefixed.
	 * @return bool
	 */
	private static function menu_order_in_int32_range( string $value ): bool {
		$negative  = ( '' !== $value && '-' === $value[0] );
		$magnitude = ltrim( $negative ? substr( $value, 1 ) : $value, '0' );
		if ( '' === $magnitude ) {
			return true; // All zeros → 0, always in range.
		}
		// Derive the bound magnitudes from the constants (string-safe, no abs()).
		$limit = $negative ? ltrim( (string) self::MENU_ORDER_MIN, '-' ) : (string) self::MENU_ORDER_MAX;
		if ( strlen( $magnitude ) !== strlen( $limit ) ) {
			return strlen( $magnitude ) < strlen( $limit );
		}
		return strcmp( $magnitude, $limit ) <= 0;
	}

	/**
	 * Get products via WooCommerce CRUD API.
	 *
	 * @param int   $page
	 * @param int   $per_page
	 * @param array $filters Optional filter criteria.
	 * @param bool  $include_variations Whether variations will be interleaved (affects meta_query behavior).
	 * @param string $mode    One of the QUERY_MODE_* constants. The products array is
	 *                        int[] in every mode: QUERY_MODE_PAGE is one paginated page of
	 *                        ids in sort order (get_products() hydrates it in chunks,
	 *                        #390); QUERY_MODE_IDS caps the list at $per_page and keeps the
	 *                        sort, QUERY_MODE_IDS_ALL_VARIABLE is unbounded, unsorted, and
	 *                        composes the type filter with the variable types.
	 * @param string $orderby Sort column: 'id' (default) or any key of get_sort_specs().
	 * @param string $order   Sort direction: 'asc' or 'desc' (default).
	 * @return array{ products: int[], total: int, total_pages: int }
	 */
	private function get_products_wc_crud(
		int $page,
		int $per_page,
		array $filters = [],
		bool $include_variations = false,
		string $mode = self::QUERY_MODE_PAGE,
		string $orderby = 'id',
		string $order = 'desc'
	): array {
		$ids_only_all_variable = ( self::QUERY_MODE_IDS_ALL_VARIABLE === $mode );

		// Per-invocation marker token (see PRODUCTS_QUERY_VAR): the depth this call's
		// query will run at. Minted before any closure below is built — they capture it
		// by value at construction. The depth itself is only bumped around the query.
		$token = 'wcabe_' . ( self::$products_query_depth + 1 );

		// Set by the WC-args callback and the posts_where sentinel once they see a query
		// carrying THIS token. Checked after the query: a lost token would otherwise make
		// every scoped callback bail and return the unfiltered catalogue silently.
		$wc_args_seen = false;
		$token_seen   = false;

		// Every non-default sort is applied by build_sort_clauses() below, which
		// REPLACES the ORDER BY clause wholesale through posts_clauses. WP_Query's own
		// orderby therefore stays 'ID' as a harmless placeholder: neither
		// wc_get_products nor WP_Query supports most of the sortable columns (price,
		// SKU, postmeta, taxonomy terms — they would silently fall back to
		// post_date), and routing the few it does support (title, menu_order, dates)
		// through the same builder keeps blank-last handling and the ID tiebreaker
		// identical for every column. The default sort (id desc) registers no
		// callback, so the unsorted page query is untouched.
		$wc_orderby = 'ID';
		$wc_order   = ( 'asc' === strtolower( $order ) ) ? 'ASC' : 'DESC';

		// A shipping_class param that survived REST sanitisation as nothing at all
		// (e.g. '!!!') must match NOTHING, never widen to the whole catalog. There
		// is no "impossible slug" to encode this with — sanitize_title() output is
		// exactly the legal slug vocabulary — so the REST layer sets this flag.
		// The Tax Status / Tax Class params raise the same flag for input that left
		// no token (#394, Filter_Service::apply_tax_status_param() / _class_param()).
		if (
			! empty( $filters['shipping_class_match_none'] )
			|| ! empty( $filters['tax_status_match_none'] )
			|| ! empty( $filters['tax_class_match_none'] )
		) {
			return [
				'products'    => [],
				'total'       => 0,
				'total_pages' => 1,
				'empty'       => true,
			];
		}

		// Page mode returns ids too (#390): get_products() hydrates the page in chunks
		// through stream_rows(), so WooCommerce must not hydrate every parent of the
		// page as one batch here. paginate stays on, so total / max_num_pages (and
		// SQL_CALC_FOUND_ROWS) are unchanged; only update_post_caches() and the
		// wc_get_product() map are skipped, and stream_rows() does both per chunk.
		$args = [
			'limit'    => $per_page,
			'page'     => $page,
			'orderby'  => $wc_orderby,
			'order'    => $wc_order,
			'paginate' => true,
			'return'   => 'ids',
		];

		// When the caller requests "all matching variable parent IDs", override:
		// unlimited results, return IDs. Compose the type filter with 'variable'
		// rather than overwriting it — when the user's type filter excludes
		// 'variable' (e.g. type=['simple']), no variable parents can match, so
		// early-return empty. All other filter hooks below still run.
		// One-shot catalogue selection (the export stream, a bulk job's parents): the
		// matching ids in sort order, capped at $per_page. paginate=false makes WC set
		// no_found_rows, so the sort runs once as a plain ORDER BY … LIMIT, never under
		// SQL_CALC_FOUND_ROWS. Every filter hook below still runs unchanged. The cap is
		// used as given: get_matching_product_ids(), this mode's only caller, refuses
		// one below 1 (WP_Query would read 0 as the site option and -1 as no limit).
		if ( self::QUERY_MODE_IDS === $mode ) {
			$args['page']     = 1;
			$args['limit']    = $per_page;
			$args['paginate'] = false;
			$args['return']   = 'ids';
		}

		// Count (#367): the unbounded ids query, never executed — the capture below
		// takes its SQL, and count_products() counts it as a statement of its own.
		if ( self::QUERY_MODE_COUNT === $mode ) {
			$args['page']     = 1;
			$args['limit']    = -1;
			$args['paginate'] = false;
			$args['return']   = 'ids';
			// The capture answers with an empty list, and WP_Query would cache that
			// under its query vars + SQL: a later unbounded ids query with the same
			// vars (the variation count's) would read it. Never cache this one.
			$args['cache_results'] = false;
		}

		if ( $ids_only_all_variable ) {
			$args['limit']    = -1;
			$args['paginate'] = false;
			$args['return']   = 'ids';

			$variable_types = self::get_variable_product_types();
			if ( ! empty( $filters['type'] ) ) {
				$intersection = array_values(
					array_intersect( (array) $filters['type'], $variable_types )
				);
				if ( empty( $intersection ) ) {
					return [
						'products'    => [],
						'total'       => 0,
						'total_pages' => 1,
					];
				}
				$filters['type'] = $intersection;
			} else {
				$filters['type'] = $variable_types;
			}
		}

		// Status filter — use provided values or defaults.
		$args['status'] = ! empty( $filters['status'] )
			? (array) $filters['status']
			: self::DEFAULT_LIST_STATUSES;

		// Type filter — use provided values, or default to every known type so
		// third-party types (bundle, subscription, …) appear in the grid (#137).
		$args['type'] = ! empty( $filters['type'] )
			? (array) $filters['type']
			: self::get_known_product_types();

		// ID filter — simple comparison or expression (CSV + ranges).
		// Local vars captured by the posts_where closure — never stored in $args.
		$id_compare_filter    = null;
		$id_expression_filter = null;

		if ( ! empty( $filters['id_value'] ) ) {
			$allowed_operators = [ '=', '>', '<', '>=', '<=', 'expression' ];
			$id_operator       = $filters['id_operator'] ?? '=';
			if ( ! in_array( $id_operator, $allowed_operators, true ) ) {
				$id_operator = '=';
			}
			$id_raw = trim( $filters['id_value'] );

			if ( in_array( $id_operator, [ '>', '<', '>=', '<=' ], true ) ) {
				// Comparison operators — single absint, handled via posts_where hook.
				$id_val = absint( $id_raw );
				if ( 0 === $id_val ) {
					$args['include'] = [ 0 ];
				} else {
					$id_compare_filter = [
						'operator' => $id_operator,
						'value'    => $id_val,
					];
				}
			} elseif ( 'expression' === $id_operator || preg_match( '/[,\-]/', $id_raw ) ) {
				// Explicit expression mode, or `=` with commas/dashes (forgiving parse).
				$parsed = self::parse_id_expression( $id_raw );
				if ( ! empty( $parsed['ids'] ) || ! empty( $parsed['ranges'] ) ) {
					$id_expression_filter = $parsed;
				} else {
					$args['include'] = [ 0 ];
				}
			} else {
				// Simple `= single_id`.
				$id = absint( $id_raw );
				$args['include'] = $id > 0 ? [ $id ] : [ 0 ];
			}
		}

		// Search filters — handled via posts_join/posts_where hooks below.
		// Title operator (#352): one of Free's (SQL below) or an extension's
		// (its matching_ids). The term is sanitized the way the operator keeps it.
		$search_name_operator = self::normalize_title_operator( $filters['search_name_operator'] ?? '' );
		$search_name_term     = ! empty( $filters['search_name'] ) ? self::sanitize_title_term( $filters['search_name'], $search_name_operator ) : '';
		// Title match mode: 'all' (every word, AND, default), 'any' (any word, OR), 'phrase' (whole-term LIKE).
		$search_name_mode = isset( $filters['search_name_mode'] ) && in_array( $filters['search_name_mode'], self::TITLE_SEARCH_MODES, true )
			? $filters['search_name_mode']
			: 'all';
		// Strict '' test, not empty(): "0" is a valid SKU and must not be dropped.
		$search_sku_term = isset( $filters['search_sku'] ) ? sanitize_text_field( (string) $filters['search_sku'] ) : '';
		$has_search_sku  = '' !== $search_sku_term;
		// SKU match mode: '' (auto/legacy) or one of self::SKU_SEARCH_MODES.
		$search_sku_mode = self::normalize_sku_mode( $filters['search_sku_mode'] ?? '' );
		// GTIN (#270): same strict '' test — "0" is a GTIN WooCommerce saves.
		$search_gtin_term = isset( $filters['search_gtin'] ) ? sanitize_text_field( (string) $filters['search_gtin'] ) : '';
		$has_search_gtin  = '' !== $search_gtin_term;
		$search_gtin_mode = self::normalize_gtin_mode( $filters['search_gtin_mode'] ?? '' );
		// Whether the type filter keeps a variable type (#321): without one, the
		// SKU / GTIN and description (#322) child branches are moot behind their
		// is_variable gates, so their parent pre-reads would be full reads for
		// nothing.
		$search_may_surface_variable = empty( $filters['type'] )
			|| ! empty( array_intersect( (array) $filters['type'], self::get_variable_product_types() ) );
		$search_description_term      = ! empty( $filters['search_description'] )       ? sanitize_text_field( $filters['search_description'] )       : '';
		$search_short_description_term = ! empty( $filters['search_short_description'] ) ? sanitize_text_field( $filters['search_short_description'] ) : '';

		// Product URL filter (external/affiliate link). "Effective" is NOT a
		// non-empty-value test: is_empty / is_not_empty carry meaning with none.
		$product_url_operator = isset( $filters['product_url_operator'] ) && in_array( $filters['product_url_operator'], self::PRODUCT_URL_OPERATORS, true )
			? $filters['product_url_operator']
			: 'contains';
		$product_url_value    = isset( $filters['product_url_value'] ) ? trim( (string) $filters['product_url_value'] ) : '';
		$has_product_url_filter = self::product_url_filter_is_effective( $product_url_operator, $product_url_value );

		// Category filter — exact matching (include_children => false). Only an exact
		// 'not_in' excludes (#147); anything else keeps the default include.
		if ( ! empty( $filters['category'] ) ) {
			$args['category'] = array_map( 'absint', (array) $filters['category'] );
			if ( 'not_in' === ( $filters['category_operator'] ?? 'in' ) ) {
				$args['wcabe_category_operator'] = 'not_in';
			}
		}

		// Tag filter — WC's data store natively maps 'product_tag_id' (term IDs) to a
		// product_tag tax_query. Flat taxonomy, so no include_children handling needed
		// (unlike category). Note WC's 'tag' arg expects slugs — do not use it.
		if ( ! empty( $filters['tag'] ) ) {
			$args['product_tag_id'] = array_map( 'absint', (array) $filters['tag'] );
		}

		// Stock status filter.
		if ( ! empty( $filters['stock_status'] ) ) {
			$args['stock_status'] = (array) $filters['stock_status'];
		}

		// Shipping class filter. WooCommerce's own 'shipping_class' query var
		// builds the tax_query, matching on SLUG (see WC_Product_Data_Store_CPT) —
		// which is why the whole feature speaks slugs rather than term IDs.
		// Parent-level by design: variations follow whichever parent matched, and
		// a variation that overrides its parent's class is not independently
		// surfaced. Narrowing per variation would instead HIDE every variation
		// that inherits (its own stored class is empty), which is the wrong
		// default for the common case.
		if ( ! empty( $filters['shipping_class'] ) ) {
			$args['shipping_class'] = array_map( 'sanitize_title', (array) $filters['shipping_class'] );
		}

		// Tax Status filter (#394): parent-level. A variation has no tax status of
		// its own (WooCommerce copies the parent's), so variation rows follow the
		// parent that matched. Applied by its own posts_where callback below.
		if ( ! empty( $filters['tax_status'] ) ) {
			$args['wcabe_tax_status'] = array_values( array_map( 'strval', (array) $filters['tax_status'] ) );
		}

		// Tax Class filter (#394): variation-aware, on the EFFECTIVE class — a
		// variation set to Same as parent matches its parent's class, and the
		// 'parent' token also matches every inheriting variation. Part of the
		// combined variation-aware group below.
		if ( ! empty( $filters['tax_class'] ) ) {
			$args['wcabe_tax_class'] = array_values( array_map( 'strval', (array) $filters['tax_class'] ) );
		}

		// Price range filters — passed as custom args, handled in handle_custom_query_args.
		if ( isset( $filters['price_min'] ) && '' !== $filters['price_min'] ) {
			$args['wcabe_price_min'] = wc_format_decimal( $filters['price_min'] );
		}
		if ( isset( $filters['price_max'] ) && '' !== $filters['price_max'] ) {
			$args['wcabe_price_max'] = wc_format_decimal( $filters['price_max'] );
		}

		// Cost of Goods range filters — gated on the COGS feature so direct service
		// calls carrying stale cogs_min/max can't reach the variation matcher or
		// get_cogs_value() while the feature is disabled.
		if ( Product_Helper::is_cogs_enabled() ) {
			if ( isset( $filters['cogs_min'] ) && '' !== $filters['cogs_min'] ) {
				$args['wcabe_cogs_min'] = (float) $filters['cogs_min'];
			}
			if ( isset( $filters['cogs_max'] ) && '' !== $filters['cogs_max'] ) {
				$args['wcabe_cogs_max'] = (float) $filters['cogs_max'];
			}
		}

		// Stock quantity range filters — meta_query on _stock.
		if ( isset( $filters['stock_qty_min'] ) && '' !== $filters['stock_qty_min'] ) {
			$args['wcabe_stock_qty_min'] = (float) $filters['stock_qty_min'];
		}
		if ( isset( $filters['stock_qty_max'] ) && '' !== $filters['stock_qty_max'] ) {
			$args['wcabe_stock_qty_max'] = (float) $filters['stock_qty_max'];
		}

		// Manage stock filter.
		if ( ! empty( $filters['manage_stock'] ) ) {
			$args['wcabe_manage_stock'] = array_map( 'sanitize_text_field', (array) $filters['manage_stock'] );
		}

		// Backorders filter.
		if ( ! empty( $filters['backorders'] ) ) {
			$args['wcabe_backorders'] = array_map( 'sanitize_text_field', (array) $filters['backorders'] );
		}

		// Date range filters.
		$created_after  = $filters['date_created_after'] ?? '';
		$created_before = $filters['date_created_before'] ?? '';
		if ( $created_after || $created_before ) {
			$args['date_created'] = $this->build_date_range( $created_after, $created_before );
		}

		$modified_after  = $filters['date_modified_after'] ?? '';
		$modified_before = $filters['date_modified_before'] ?? '';
		if ( $modified_after || $modified_before ) {
			$args['date_modified'] = $this->build_date_range( $modified_after, $modified_before );
		}

		// Sale-schedule date range filters. WC's native date_on_sale_from/date_on_sale_to
		// query args are deliberately NOT used: for day precision WC compares the range
		// end against the START of that day and derives both bounds through gmdate(), so
		// sale-to timestamps stored at local 23:59:59 (WC admin's own convention) never
		// match and non-UTC sites shift by a day. We compute site-local bounds here and
		// expand them in the query callbacks below.
		list( $sale_start_min, $sale_start_max ) = $this->sale_date_filter_bounds(
			$filters['sale_start_after'] ?? '',
			$filters['sale_start_before'] ?? ''
		);
		list( $sale_end_min, $sale_end_max ) = $this->sale_date_filter_bounds(
			$filters['sale_end_after'] ?? '',
			$filters['sale_end_before'] ?? ''
		);

		if ( null !== $sale_start_min ) {
			$args['wcabe_sale_start_min'] = $sale_start_min;
		}
		if ( null !== $sale_start_max ) {
			$args['wcabe_sale_start_max'] = $sale_start_max;
		}
		if ( null !== $sale_end_min ) {
			$args['wcabe_sale_end_min'] = $sale_end_min;
		}
		if ( null !== $sale_end_max ) {
			$args['wcabe_sale_end_max'] = $sale_end_max;
		}

		$has_price_filter = isset( $args['wcabe_price_min'] ) || isset( $args['wcabe_price_max'] );

		// Attribute filters — Free feature (no Pro gate). This is the PARENT-level
		// match (a variable parent carries every variation term). With variations
		// included, interleave_variations() → variation_matches_filters() then
		// narrows children on the axes the parent uses for variations (#202).
		$attribute_tax_queries = [];
		if ( ! empty( $filters['attribute_filter'] ) ) {
			foreach ( $filters['attribute_filter'] as $tax_slug => $term_ids ) {
				// taxonomy_exists() on the RAW name is the allowlist. WC registers
				// non-Latin attribute names verbatim (wc_sanitize_taxonomy_name()
				// urldecodes, so "Цвет" is `pa_цвет`); sanitize_key() would strip
				// that to `pa_`, a name that never exists. Same rule as
				// resolve_attribute_filter_slugs() so both halves agree.
				$tax_slug = (string) $tax_slug;
				if ( ! taxonomy_exists( $tax_slug ) ) {
					continue;
				}
				$attribute_tax_queries[] = [
					'taxonomy'         => $tax_slug,
					'field'            => 'term_id',
					'terms'            => array_map( 'absint', $term_ids ),
					'include_children' => false,
				];
			}
			if ( ! empty( $attribute_tax_queries ) ) {
				$args['wcabe_attribute_filter'] = $attribute_tax_queries;
			}
		}

		/**
		 * Allow extensions (Pro) to add query args (e.g. wcabe_taxonomy_filter)
		 * before WC's data store builds its tax_query. Pro independently hooks
		 * woocommerce_product_data_store_cpt_get_products_query to translate
		 * its own wcabe_* keys into tax_query clauses.
		 *
		 * @param array $args    WC product query args.
		 * @param array $filters The filter inputs in their sanitized form.
		 */
		$args = apply_filters( 'wcabe_g2_get_products_args', $args, $filters );

		$has_stock_qty_filter    = isset( $args['wcabe_stock_qty_min'] ) || isset( $args['wcabe_stock_qty_max'] );
		$has_cogs_filter         = isset( $args['wcabe_cogs_min'] ) || isset( $args['wcabe_cogs_max'] );
		$has_manage_stock_filter = ! empty( $args['wcabe_manage_stock'] );
		$has_backorders_filter   = ! empty( $args['wcabe_backorders'] );
		$has_sale_date_filter    = isset( $args['wcabe_sale_start_min'] ) || isset( $args['wcabe_sale_start_max'] )
			|| isset( $args['wcabe_sale_end_min'] ) || isset( $args['wcabe_sale_end_max'] );
		// WC's own query var, read post-hook like the wcabe_* args above.
		$has_stock_status_filter = ! empty( $args['stock_status'] );

		// Hook for exact category matching, stock_status (multi-value, or handed to the combined callback with variations), price, stock qty, COGS, manage stock, backorders, sale dates, and attribute filtering.
		$needs_custom_query = ! empty( $filters['category'] ) || ( ! empty( $filters['stock_status'] ) && count( (array) $filters['stock_status'] ) > 1 ) || ( $include_variations && $has_stock_status_filter ) || $has_price_filter || $has_stock_qty_filter || $has_cogs_filter || $has_manage_stock_filter || $has_backorders_filter || $has_sale_date_filter || ! empty( $attribute_tax_queries );

		$filter_callback = function ( array $wp_query_args, array $query_vars ) use ( $include_variations, $token, &$wc_args_seen ): array {
			// This filter fires for every wc_get_products() call while registered; a nested
			// Woo query from a third-party listener passing its own `category` or a
			// multi-value `stock_status` must keep WC's semantics, not get ours. Only the
			// args carrying this invocation's token are rewritten (see PRODUCTS_QUERY_VAR).
			if ( ( $query_vars[ self::PRODUCTS_QUERY_VAR ] ?? null ) !== $token ) {
				return $wp_query_args;
			}
			$wc_args_seen = true;

			// Exact category matching — replace WC's default tax_query with include_children => false.
			if ( ! empty( $query_vars['category'] ) ) {
				$category_ids = array_map( 'absint', (array) $query_vars['category'] );

				// Remove WC's default product_cat tax_query entries.
				if ( ! empty( $wp_query_args['tax_query'] ) ) {
					$wp_query_args['tax_query'] = array_filter(
						$wp_query_args['tax_query'],
						function ( $clause ) {
							return ! is_array( $clause ) || ( $clause['taxonomy'] ?? '' ) !== 'product_cat';
						}
					);
					$wp_query_args['tax_query'] = array_values( $wp_query_args['tax_query'] );
				}

				$category_clause = [
					'taxonomy'         => 'product_cat',
					'field'            => 'term_id',
					'terms'            => $category_ids,
					'include_children' => false,
				];

				// Exclude mode (#147): products in none of the terms, uncategorized ones
				// included. Parents only — variations follow their parent. NOT IN over no
				// real term would match the whole catalogue, so the controllers' [0]
				// "match nothing" marker for an unparseable value stays IN: a request whose
				// categories could not be read must never widen to everything. Accepted
				// edges: excluding only categories that have since been deleted (a stale
				// saved view) returns every product, which is true — nothing is in them;
				// in WPML's all-languages mode the other-language copies of an excluded
				// product are not excluded; PublishPress revisions (no product_cat terms)
				// pass.
				if ( 'not_in' === ( $query_vars['wcabe_category_operator'] ?? '' ) && array_filter( $category_ids ) ) {
					$category_clause['operator'] = 'NOT IN';
				}

				$wp_query_args['tax_query'][] = $category_clause;
			}

			// Remove WC's default _stock_status meta_query (the parent's own row only).
			$strip_stock_status_clause = static function ( array $wp_query_args ): array {
				if ( ! empty( $wp_query_args['meta_query'] ) ) {
					$wp_query_args['meta_query'] = array_filter(
						$wp_query_args['meta_query'],
						function ( $clause ) {
							return ! is_array( $clause ) || ( $clause['key'] ?? '' ) !== '_stock_status';
						}
					);
					$wp_query_args['meta_query'] = array_values( $wp_query_args['meta_query'] );
				}
				return $wp_query_args;
			};

			if ( $include_variations && ! empty( $query_vars['stock_status'] ) ) {
				// With variations the combined posts_where callback below owns stock
				// status — `own OR a renderable child reports it` (#273) — so WC's
				// own-row clause must not AND in on top and veto the child branch.
				$wp_query_args = $strip_stock_status_clause( $wp_query_args );
			} elseif ( ! empty( $query_vars['stock_status'] ) && is_array( $query_vars['stock_status'] ) && count( $query_vars['stock_status'] ) > 1 ) {
				// Multi-value stock_status — replace WC's single-value meta_query.
				$wp_query_args = $strip_stock_status_clause( $wp_query_args );

				$wp_query_args['meta_query'][] = [
					'key'     => '_stock_status',
					'value'   => array_map( 'sanitize_text_field', $query_vars['stock_status'] ),
					'compare' => 'IN',
				];
			}

			// Price range filtering via _price meta.
			$has_min = isset( $query_vars['wcabe_price_min'] ) && '' !== $query_vars['wcabe_price_min'];
			$has_max = isset( $query_vars['wcabe_price_max'] ) && '' !== $query_vars['wcabe_price_max'];

			if ( $has_min || $has_max ) {
				if ( ! isset( $wp_query_args['meta_query'] ) ) {
					$wp_query_args['meta_query'] = [];
				}

				if ( $has_min && $has_max ) {
					$wp_query_args['meta_query'][] = [
						'key'     => '_price',
						'value'   => [ (float) $query_vars['wcabe_price_min'], (float) $query_vars['wcabe_price_max'] ],
						'compare' => 'BETWEEN',
						'type'    => 'DECIMAL(10,2)',
					];
				} elseif ( $has_min ) {
					$wp_query_args['meta_query'][] = [
						'key'     => '_price',
						'value'   => (float) $query_vars['wcabe_price_min'],
						'compare' => '>=',
						'type'    => 'DECIMAL(10,2)',
					];
				} else {
					$wp_query_args['meta_query'][] = [
						'key'     => '_price',
						'value'   => (float) $query_vars['wcabe_price_max'],
						'compare' => '<=',
						'type'    => 'DECIMAL(10,2)',
					];
				}
			}

			// Cost of Goods range filtering via _cogs_total_value meta.
			// When include_variations is true, handled by the posts_where hook
			// below instead — variable parents carry a non-null default cost, so
			// the _stock-style "OR IS NULL" trick doesn't apply.
			$has_cogs_min = isset( $query_vars['wcabe_cogs_min'] );
			$has_cogs_max = isset( $query_vars['wcabe_cogs_max'] );

			if ( ( $has_cogs_min || $has_cogs_max ) && ! $include_variations ) {
				if ( ! isset( $wp_query_args['meta_query'] ) ) {
					$wp_query_args['meta_query'] = [];
				}

				if ( $has_cogs_min && $has_cogs_max ) {
					$cogs_range_clause = [
						'key'     => '_cogs_total_value',
						'value'   => [ (float) $query_vars['wcabe_cogs_min'], (float) $query_vars['wcabe_cogs_max'] ],
						'compare' => 'BETWEEN',
						'type'    => 'DECIMAL(10,2)',
					];
				} elseif ( $has_cogs_min ) {
					$cogs_range_clause = [
						'key'     => '_cogs_total_value',
						'value'   => (float) $query_vars['wcabe_cogs_min'],
						'compare' => '>=',
						'type'    => 'DECIMAL(10,2)',
					];
				} else {
					$cogs_range_clause = [
						'key'     => '_cogs_total_value',
						'value'   => (float) $query_vars['wcabe_cogs_max'],
						'compare' => '<=',
						'type'    => 'DECIMAL(10,2)',
					];
				}

				// Guard _cogs_total_value != '' (grouped AND with the range) so a
				// stray empty row can't CAST to 0 and match a 0-inclusive range.
				$wp_query_args['meta_query'][] = [
					'relation' => 'AND',
					[
						'key'     => '_cogs_total_value',
						'value'   => '',
						'compare' => '!=',
					],
					$cogs_range_clause,
				];
			}

			// Sale-schedule date range filtering via _sale_price_dates_from/_to
			// (Unix timestamps). When include_variations is true this is handled by
			// the posts_where hook below instead, so a variable parent can surface
			// via a matching child variation.
			$sale_bounds = [
				'_sale_price_dates_from' => [
					$query_vars['wcabe_sale_start_min'] ?? null,
					$query_vars['wcabe_sale_start_max'] ?? null,
				],
				'_sale_price_dates_to'   => [
					$query_vars['wcabe_sale_end_min'] ?? null,
					$query_vars['wcabe_sale_end_max'] ?? null,
				],
			];

			$has_sale_filter = false;
			foreach ( $sale_bounds as $bounds ) {
				if ( null !== $bounds[0] || null !== $bounds[1] ) {
					$has_sale_filter = true;
					break;
				}
			}

			if ( $has_sale_filter && ! $include_variations ) {
				if ( ! isset( $wp_query_args['meta_query'] ) ) {
					$wp_query_args['meta_query'] = [];
				}

				foreach ( $sale_bounds as $meta_key => $bounds ) {
					list( $min, $max ) = $bounds;
					if ( null === $min && null === $max ) {
						continue;
					}

					if ( null !== $min && null !== $max ) {
						$sale_range_clause = [
							'key'     => $meta_key,
							'value'   => [ $min, $max ],
							'compare' => 'BETWEEN',
							'type'    => 'NUMERIC',
						];
					} elseif ( null !== $min ) {
						$sale_range_clause = [
							'key'     => $meta_key,
							'value'   => $min,
							'compare' => '>=',
							'type'    => 'NUMERIC',
						];
					} else {
						$sale_range_clause = [
							'key'     => $meta_key,
							'value'   => $max,
							'compare' => '<=',
							'type'    => 'NUMERIC',
						];
					}

					// Guard != '' (grouped AND with the range) so an empty row can't
					// CAST to 0 and satisfy a <=-bounded range.
					$wp_query_args['meta_query'][] = [
						'relation' => 'AND',
						[
							'key'     => $meta_key,
							'value'   => '',
							'compare' => '!=',
						],
						$sale_range_clause,
					];
				}

				// A variable parent never legitimately carries a sale schedule (the
				// plugin treats sale dates as absent on them), and in this mode a child
				// never surfaces its parent — but stale _sale_price_dates_* rows can
				// survive a simple->variable type conversion, so exclude them outright.
				if ( ! isset( $wp_query_args['tax_query'] ) ) {
					$wp_query_args['tax_query'] = [];
				}
				$wp_query_args['tax_query'][] = [
					'taxonomy' => 'product_type',
					'field'    => 'slug',
					'terms'    => self::get_variable_product_types(),
					'operator' => 'NOT IN',
				];
			}

			// Stock quantity range filtering via _stock meta.
			// When include_variations is false, standard meta_query applies.
			// When include_variations is true it is handled by the combined posts_where
			// hook below instead, so a variable parent can surface through a child
			// variation whose (inherited) quantity matches, while a product whose own
			// _stock is NULL — WC's stored value for "does not manage stock" — never
			// matches on its own row (#259).
			$has_stock_min = isset( $query_vars['wcabe_stock_qty_min'] );
			$has_stock_max = isset( $query_vars['wcabe_stock_qty_max'] );

			if ( ( $has_stock_min || $has_stock_max ) && ! $include_variations ) {
				if ( ! isset( $wp_query_args['meta_query'] ) ) {
					$wp_query_args['meta_query'] = [];
				}

				if ( $has_stock_min && $has_stock_max ) {
					$wp_query_args['meta_query'][] = [
						'key'     => '_stock',
						'value'   => [ $query_vars['wcabe_stock_qty_min'], $query_vars['wcabe_stock_qty_max'] ],
						'compare' => 'BETWEEN',
						'type'    => 'DECIMAL(10,2)',
					];
				} elseif ( $has_stock_min ) {
					$wp_query_args['meta_query'][] = [
						'key'     => '_stock',
						'value'   => $query_vars['wcabe_stock_qty_min'],
						'compare' => '>=',
						'type'    => 'DECIMAL(10,2)',
					];
				} else {
					$wp_query_args['meta_query'][] = [
						'key'     => '_stock',
						'value'   => $query_vars['wcabe_stock_qty_max'],
						'compare' => '<=',
						'type'    => 'DECIMAL(10,2)',
					];
				}
			}

			// Manage stock filter via _manage_stock meta.
			// Matches the literal _manage_stock value on each post, which is the whole
			// story with variations off. When include_variations is true this is handled
			// by the combined posts_where hook below instead, so a variable parent can
			// surface through a child variation whose (inherited) value matches (#207).
			if ( ! empty( $query_vars['wcabe_manage_stock'] ) && ! $include_variations ) {
				if ( ! isset( $wp_query_args['meta_query'] ) ) {
					$wp_query_args['meta_query'] = [];
				}
				$wp_query_args['meta_query'][] = [
					'key'     => '_manage_stock',
					'value'   => $query_vars['wcabe_manage_stock'],
					'compare' => 'IN',
				];
			}

			// Backorders filter via _backorders meta. Same split as manage stock: with
			// include_variations on, the combined posts_where hook below owns it (#207).
			if ( ! empty( $query_vars['wcabe_backorders'] ) && ! $include_variations ) {
				if ( ! isset( $wp_query_args['meta_query'] ) ) {
					$wp_query_args['meta_query'] = [];
				}
				$wp_query_args['meta_query'][] = [
					'key'     => '_backorders',
					'value'   => $query_vars['wcabe_backorders'],
					'compare' => 'IN',
				];
			}

			// Attribute filters.
			if ( ! empty( $query_vars['wcabe_attribute_filter'] ) ) {
				if ( ! isset( $wp_query_args['tax_query'] ) ) {
					$wp_query_args['tax_query'] = [];
				}
				foreach ( $query_vars['wcabe_attribute_filter'] as $clause ) {
					$wp_query_args['tax_query'][] = $clause;
				}
			}

			return $wp_query_args;
		};

		// Search hooks — join wc_product_meta_lookup and filter by title, SKU and GTIN.
		$search_join_callback  = null;
		$search_where_callback = null;

		if ( $search_name_term || $has_search_sku || $has_search_gtin ) {
			global $wpdb;

			// JOINs are only needed when filtering by SKU / GTIN, each under its own
			// alias so either clause reads its column whether or not the other runs.
			if ( $has_search_sku || $has_search_gtin ) {
				$search_join_callback = function ( string $join ) use ( $wpdb, $has_search_sku, $has_search_gtin ): string {
					if ( $has_search_sku && strpos( $join, 'wcabe_sku_lookup' ) === false ) {
						$join .= " LEFT JOIN {$wpdb->prefix}wc_product_meta_lookup AS wcabe_sku_lookup ON {$wpdb->posts}.ID = wcabe_sku_lookup.product_id ";
					}
					if ( $has_search_gtin && strpos( $join, 'wcabe_gtin_lookup' ) === false ) {
						$join .= " LEFT JOIN {$wpdb->prefix}wc_product_meta_lookup AS wcabe_gtin_lookup ON {$wpdb->posts}.ID = wcabe_gtin_lookup.product_id ";
					}
					return $join;
				};
			}

			// Build WHERE clauses — every condition present is ANDed.
			$name_clause = '';
			if ( $search_name_term ) {
				$name_clause = in_array( $search_name_operator, self::TITLE_SEARCH_OPERATORS, true )
					? $this->build_name_search_clause( $wpdb, $search_name_term, $search_name_mode, $search_name_operator )
					: self::extension_title_clause( $search_name_term, $search_name_operator, $filters );
			}

			$sku_clause = '';
			if ( $has_search_sku ) {
				$sku_clause = $this->build_sku_search_clause( $wpdb, $search_sku_term, $search_sku_mode, $include_variations, $search_may_surface_variable );
			}

			$gtin_clause = '';
			if ( $has_search_gtin ) {
				$gtin_clause = $this->build_gtin_search_clause( $wpdb, $search_gtin_term, $search_gtin_mode, $include_variations, $search_may_surface_variable );
			}

			if ( $name_clause || $sku_clause || $gtin_clause ) {
				$clauses = array_filter( [ $name_clause, $sku_clause, $gtin_clause ] );
				$search_where_callback = function ( string $where ) use ( $clauses ): string {
					$where .= ' AND ' . implode( ' AND ', $clauses );
					return $where;
				};
			}
		}

		// Description filter — separate posts_where hook.
		// Parent products store descriptions in post_content. Variations store
		// theirs in _variation_description postmeta (get_description() reads it).
		// When include_variations is true, also match parents that have a child
		// variation with a matching _variation_description so the parent survives
		// the main query and interleave_variations() can load its children.
		// Only publish/private variations count, mirroring the render path
		// (WC_Product_Variable::get_children()) and the with-variations count, so a
		// draft/pending/trashed child cannot surface a parent that renders empty.
		// The matching variations' parents are read ONCE (#322), here rather than
		// in the posts_where callback; null keeps the IN subquery below (the read
		// is off, failed or over its cap, or the type filter keeps no variable
		// type, which makes the child branch moot behind its is_variable gate).
		$description_where_callback = null;
		if ( $search_description_term ) {
			global $wpdb;
			$desc_like                  = '%' . $wpdb->esc_like( $search_description_term ) . '%';
			$description_parent_ids     = $include_variations && $search_may_surface_variable
				? $this->description_parent_ids( $wpdb, $desc_like )
				: null;
			$description_where_callback = function ( string $where ) use ( $wpdb, $desc_like, $include_variations, $description_parent_ids ): string {
				if ( $include_variations ) {
					// The child branch is gated on the parent being variable — a
					// stale variation left behind by a variable->simple type
					// conversion must not surface its now-simple parent.
					$is_variable = $this->sql_is_variable_product();
					if ( null !== $description_parent_ids ) {
						// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- $is_variable is this class's own hardcoded SQL literal (sql_is_variable_product()) and sql_id_in() emits int-cast ids or `1 = 0`; the search term is passed through prepare() via %s.
						$where .= $wpdb->prepare(
							" AND ( {$wpdb->posts}.post_content LIKE %s OR ( {$is_variable} AND " . self::sql_id_in( "{$wpdb->posts}.ID", $description_parent_ids ) . ' ) )',
							$desc_like
						);
						// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
						return $where;
					}
					// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- $is_variable is this class's own hardcoded SQL literal (sql_is_variable_product()) and sql_postmeta_by_post_id() returns this class's own postmeta table reference (plus the post_id index hint only where that key exists); the search term is passed through prepare() via %s.
					$where      .= $wpdb->prepare(
						" AND ( {$wpdb->posts}.post_content LIKE %s OR ( {$is_variable} AND {$wpdb->posts}.ID IN ("
						. " SELECT p.post_parent FROM {$wpdb->posts} p"
						. ' INNER JOIN ' . self::sql_postmeta_by_post_id( 'pm' ) . ' ON p.ID = pm.post_id'
						. " WHERE p.post_type = 'product_variation'"
						. " AND p.post_status IN ('publish','private')"
						. " AND pm.meta_key = '_variation_description'"
						. " AND pm.meta_value LIKE %s"
						. ' ) ) )',
						$desc_like,
						$desc_like
					);
					// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
				} else {
					$where .= $wpdb->prepare( " AND {$wpdb->posts}.post_content LIKE %s", $desc_like );
				}
				return $where;
			};
		}

		// Short description filter — separate posts_where hook.
		// Variations don't have a short_description equivalent in postmeta, so
		// only post_excerpt on the parent (wp_posts) is searched.
		$short_desc_where_callback = null;
		if ( $search_short_description_term ) {
			global $wpdb;
			$short_desc_like           = '%' . $wpdb->esc_like( $search_short_description_term ) . '%';
			$short_desc_where_callback = function ( string $where ) use ( $wpdb, $short_desc_like ): string {
				$where .= $wpdb->prepare( " AND {$wpdb->posts}.post_excerpt LIKE %s", $short_desc_like );
				return $where;
			};
		}

		// ID filter hooks — comparison operators and expressions via posts_where.
		$id_where_callback = null;

		if ( ! empty( $id_compare_filter ) || ! empty( $id_expression_filter ) ) {
			global $wpdb;

			$id_where_callback = function ( string $where ) use ( $wpdb, $id_compare_filter, $id_expression_filter ): string {
				if ( ! empty( $id_compare_filter ) ) {
					$op      = $id_compare_filter['operator'];
					$val     = (int) $id_compare_filter['value'];
					$allowed = [ '>', '<', '>=', '<=' ];
					if ( $val > 0 && in_array( $op, $allowed, true ) ) {
						// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $op is whitelisted to ['>', '<', '>=', '<='] by the in_array() check above.
						$where .= $wpdb->prepare( " AND {$wpdb->posts}.ID {$op} %d", $val );
					}
				}
				if ( ! empty( $id_expression_filter ) ) {
					$expr    = $id_expression_filter;
					$clauses = [];
					if ( ! empty( $expr['ids'] ) ) {
						$placeholders = implode( ',', array_fill( 0, count( $expr['ids'] ), '%d' ) );
						// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $placeholders is a comma-joined string of `%d` placeholders, one per element of $expr['ids'], all expanded by prepare() via spread.
						$clauses[]    = $wpdb->prepare(
							"{$wpdb->posts}.ID IN ($placeholders)",
							...$expr['ids']
						);
						// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
					}
					foreach ( $expr['ranges'] as $range ) {
						$clauses[] = $wpdb->prepare(
							"{$wpdb->posts}.ID BETWEEN %d AND %d",
							$range['start'],
							$range['end']
						);
					}
					if ( ! empty( $clauses ) ) {
						$where .= ' AND (' . implode( ' OR ', $clauses ) . ')';
					}
				}
				return $where;
			};
		}

		// Catalog Health check (#367): one predicate from Health_Check_Registry, the
		// product's own problem OR a published variation's. An unknown id throws
		// (a 400 on every filter route), never widens to the catalogue.
		$health_where_callback = null;
		$health_clauses        = [];
		if ( isset( $filters['health_check'] ) && '' !== (string) $filters['health_check'] ) {
			$health_clauses[] = self::health_check_clause( (string) $filters['health_check'] );
		}
		// A check's population (#368): the scan's denominator, counted through this
		// same query so it narrows exactly like the count (language, visibility).
		// Service-internal: no REST route reads it.
		if ( isset( $filters['health_population'] ) && in_array( $filters['health_population'], Health_Check_Registry::POPULATIONS, true ) ) {
			global $wpdb;
			$health_clauses[] = '( ' . Health_Core_Checks::population_predicate( (string) $filters['health_population'], $wpdb ) . ' )';
		}
		if ( ! empty( $health_clauses ) ) {
			$health_where_callback = static function ( string $where ) use ( $health_clauses ): string {
				return $where . ' AND ' . implode( ' AND ', $health_clauses ) . ' ';
			};
		}

		// Product URL filtering (external/affiliate link, _product_url meta).
		// Raw SQL rather than meta_query because
		// WP's meta_query cannot express "meta row missing", which the is_empty
		// operator needs. Every column is alias-qualified — an unqualified
		// post_id/meta_key/meta_value becomes ambiguous the moment another meta
		// join (e.g. stock qty) is active in the same query.
		$product_url_join_callback  = null;
		$product_url_where_callback = null;

		if ( $has_product_url_filter ) {
			global $wpdb;

			$product_url_join_callback = function ( string $join ) use ( $wpdb ): string {
				if ( strpos( $join, 'wcabe_product_url_meta' ) === false ) {
					$join .= " LEFT JOIN " . self::sql_postmeta_by_post_id( 'wcabe_product_url_meta' ) . " ON ( {$wpdb->posts}.ID = wcabe_product_url_meta.post_id AND wcabe_product_url_meta.meta_key = '_product_url' ) ";
				}
				return $join;
			};

			$is_external_sql = $this->sql_is_external_product();

			$product_url_where_callback = function ( string $where ) use ( $wpdb, $product_url_operator, $product_url_value, $is_external_sql ): string {

				$col       = 'wcabe_product_url_meta.meta_value';
				$has_a_url = "( {$col} IS NOT NULL AND {$col} <> '' )";

				// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $has_a_url and $col are this method's own hardcoded column expressions; the user-supplied URL value is passed through prepare() via %s in every branch.
				switch ( $product_url_operator ) {
					case 'is_empty':
						$clause = "( {$col} IS NULL OR {$col} = '' )";
						break;

					case 'is_not_empty':
						$clause = $has_a_url;
						break;

					case 'not_contains':
						// Scoped to rows that HAVE a URL, so this reads as "URLs that
						// don't contain X" rather than "every external product without one".
						$clause = $wpdb->prepare(
							"( {$has_a_url} AND {$col} NOT LIKE %s )",
							'%' . $wpdb->esc_like( $product_url_value ) . '%'
						);
						break;

					case 'starts_with':
						$clause = $wpdb->prepare(
							"( {$has_a_url} AND {$col} LIKE %s )",
							$wpdb->esc_like( $product_url_value ) . '%'
						);
						break;

					case 'ends_with':
						$clause = $wpdb->prepare(
							"( {$has_a_url} AND {$col} LIKE %s )",
							'%' . $wpdb->esc_like( $product_url_value )
						);
						break;

					case 'contains':
					default:
						$clause = $wpdb->prepare(
							"( {$has_a_url} AND {$col} LIKE %s )",
							'%' . $wpdb->esc_like( $product_url_value ) . '%'
						);
						break;
				}
				// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

				// EVERY operator is scoped to external products, not just is_empty.
				// product_url is an external-only field: Product_Helper::format_product()
				// and the CSV exporter both emit '' for any other type, and the grid cell
				// is blank and read-only there. A non-external row carries _product_url
				// only as STALE meta (converted external → simple), so matching it would
				// surface a row whose Product URL is blank on every surface the user can
				// see, with no way to tell why it matched. Scoping the whole filter keeps
				// "what the filter finds" and "what the column shows" the same set.
				return $where . " AND ( {$clause} AND {$is_external_sql} ) ";
			};
		}

		// Tax Status filtering (#394). Parent-level: a variation reports its parent's
		// status (the variation data store copies it on read), so variation rows
		// follow the parent that matched and there is no child predicate. Applied as
		// a top-level AND in both variation modes — never inside the combined group's
		// `own OR child` below, where a parent whose own status fails could surface
		// through a child matching another axis. The value is read from the FIRST
		// _tax_status row (lowest meta_id, as get_post_meta( …, true ) and the #392
		// sort read it) through a scalar subquery, so a duplicate meta row can
		// neither duplicate the product row nor change the reading, and it is
		// normalised exactly as the sort spec ranks it (sql_tax_status_value()).
		// Keyed on $args, like the combined group's value lists.
		$tax_status_where_callback = null;
		if ( ! empty( $args['wcabe_tax_status'] ) ) {
			global $wpdb;
			$tax_status_values = array_values( array_map( 'strval', (array) $args['wcabe_tax_status'] ) );
			$tax_status_where_callback = static function ( string $where ) use ( $wpdb, $tax_status_values ): string {
				$first_row = '( SELECT wcabe_taxstatus_meta.meta_value FROM ' . self::sql_postmeta_by_post_id( 'wcabe_taxstatus_meta' )
					. " WHERE wcabe_taxstatus_meta.post_id = {$wpdb->posts}.ID AND wcabe_taxstatus_meta.meta_key = '_tax_status'"
					. ' ORDER BY wcabe_taxstatus_meta.meta_id ASC LIMIT 1 )';
				return $where . ' AND ' . self::sql_in( $wpdb, 'CAST( ' . self::sql_tax_status_value( $first_row ) . ' AS BINARY )', $tax_status_values ) . ' ';
			};
		}

		// ── Combined variation-aware filtering: COGS, menu order, sale dates, image date,
		//    manage stock, backorders, stock quantity, stock status, tax class ──
		//
		// ONE callback pair covers all nine deliberately. Each of them can surface a
		// variable parent either on its OWN value or through a child variation, and
		// emitting them as separate `( own_i OR child_i )` clauses would let *different*
		// siblings satisfy different filters — surfacing a parent whose children are
		// then all rejected by variation_matches_filters(), i.e. an empty parent row.
		// (The sale-date filter already solved this across its own two ranges; this
		// generalises the same fix across filters.) The emitted shape is
		//
		//     ( own_A AND own_B AND … ) OR ( is_variable AND EXISTS ( … child_A AND child_B … ) )
		//
		// so a variable parent surfaces only when it matches entirely on its own
		// values, or when ONE renderable child satisfies every active predicate —
		// exactly what variation_matches_filters() accepts when it narrows the
		// children. Distributing the child branch this way also emits the correlated
		// subquery once instead of once per filter. With a single filter active the
		// shape collapses to that filter's previous `( own OR child )` clause, so
		// single-filter behaviour is unchanged.
		//
		// SCOPE: these nine filters only. Price, SKU search, GTIN search (#270) and
		// description search surface parents through other mechanisms (meta_query,
		// IN subqueries, or the parent id lists the SKU / GTIN and description
		// pre-reads return, #321 / #322)
		// and are NOT folded in — a filter from this group combined with one of those
		// can still produce an empty parent row. Known and accepted.
		// Stock quantity joined the group in #259: its old standalone callback let
		// every product with a NULL own _stock through (WC stores NULL for "does not
		// manage stock"), so non-variable products matched any range and non-managing
		// variable parents surfaced with no matching child.
		// Stock status joined in #273: on WC's own meta_query a variable parent could
		// match only on its own _stock_status, which WC syncs from the children
		// (instock while ANY child is), so "out of stock" never reached the
		// out-of-stock variations of a family that still had one in stock.
		// Tax class joined in #394, matching the EFFECTIVE class: a variation set to
		// Same as parent (no _tax_class row, or 'parent') reads as its parent's class,
		// which the child predicate takes from the outer wcabe_tc_meta row, and the
		// 'parent' token also matches it. Byte-exact in both modes, like stock status
		// and stock quantity, with no earlier parent selection to preserve. Unlike the
		// stock axes it is emitted in BOTH variation modes (own-only with variations
		// off), like menu order and image date.
		//
		// The child predicates themselves live in build_variation_child_predicates()
		// ('surface' mode here), shared with the candidate query that pre-narrows
		// which children get hydrated (narrow_children_by_sql(), #218).
		//
		// The child status list matches WC get_children() (publish/private only) so a
		// parent never surfaces via a variation that won't render. The child branch is
		// gated on the parent being variable — a variable->simple type conversion can
		// leave published variation posts behind, and a stale child must not surface
		// its now-simple parent (interleaving only narrows children of variable
		// parents, so such a false positive is uncorrectable downstream). COGS, sale
		// dates, manage stock, backorders, stock quantity and stock status participate
		// only when include_variations is on; with it off they stay on their
		// meta_query paths and never reach this callback, so with variations off only
		// menu order, image date and tax class are emitted here.
		//
		// Manage stock / backorders child predicates use the value WooCommerce REPORTS
		// for a variation, not the value it stores, because variation_matches_filters()
		// (the PHP narrowing that runs afterwards) compares the reported value — and
		// the two differ through inheritance (WC_Product_Variation::get_manage_stock()
		// / get_backorders()):
		//
		//   effective manage_stock(child) = child manages OR parent manages ? yes : no
		//   effective backorders(child)   = child does not manage AND parent manages
		//                                     ? parent _backorders : child _backorders
		//
		// Missing meta is deliberately asymmetric: a missing _manage_stock row reads as
		// '' → wc_string_to_bool → false, so it coalesces to 'no' inside the inheritance
		// test (hence the LEFT joins on the child side); a missing _backorders row reads
		// as '' and never equals a selected value, so it stays NULL and never matches.
		// The OWN predicates never coalesce: a product with no row must behave the same
		// as on the variation-off meta_query path, which requires a real row (#207).
		// The stock quantity own predicate is that meta_query's shape (a
		// DECIMAL(10,2) cast of the own _stock, NULL failing), so non-variable rows are
		// identical with the toggle on or off (for bounds of up to six decimals, the
		// %f rendering the other own predicates share); its child predicate inherits like
		// backorders and is never tighter than PHP (see the builder).
		// The stock status own predicate is WC's meta_query shape too (any own
		// _stock_status row in the list, collation-bound, a missing row failing), so
		// non-variable rows are again identical with the toggle on or off. It is an
		// EXISTS, not a joined alias: the meta_query it replaces brought WP_Query's
		// GROUP BY with it, and a plain join would duplicate a product that carries two
		// _stock_status rows. Its child predicate is byte-exact (see the builder).
		$combined_join_callback  = null;
		$combined_where_callback = null;

		$cogs_min = isset( $filters['cogs_min'] ) && '' !== $filters['cogs_min'] ? (float) $filters['cogs_min'] : null;
		$cogs_max = isset( $filters['cogs_max'] ) && '' !== $filters['cogs_max'] ? (float) $filters['cogs_max'] : null;

		$menu_order_min = ( isset( $filters['menu_order_min'] ) && '' !== $filters['menu_order_min'] ) ? (int) $filters['menu_order_min'] : null;
		$menu_order_max = ( isset( $filters['menu_order_max'] ) && '' !== $filters['menu_order_max'] ) ? (int) $filters['menu_order_max'] : null;

		// Image-uploaded bounds. The signal is the featured image attachment's
		// post_date — a site-local DATETIME, the same basis the grid renders — so
		// day-precision Y-m-d bounds expand to literal day-start / day-end strings and
		// compare directly. No timestamp arithmetic, hence no DST edge (contrast the
		// sale-date bounds above, which are Unix timestamps stored in meta).
		$image_date_after  = isset( $filters['image_date_after'] ) ? (string) $filters['image_date_after'] : '';
		$image_date_before = isset( $filters['image_date_before'] ) ? (string) $filters['image_date_before'] : '';
		$image_date_min    = '' !== $image_date_after ? $image_date_after . ' 00:00:00' : null;
		$image_date_max    = '' !== $image_date_before ? $image_date_before . ' 23:59:59' : null;

		$use_cogs  = $include_variations && $has_cogs_filter;
		$use_sale  = $include_variations && $has_sale_date_filter;
		$use_menu  = ( null !== $menu_order_min || null !== $menu_order_max );
		$use_image = ( null !== $image_date_min || null !== $image_date_max );
		$use_ms    = $include_variations && $has_manage_stock_filter;
		$use_bk    = $include_variations && $has_backorders_filter;
		$use_qty   = $include_variations && $has_stock_qty_filter;
		$use_ss    = $include_variations && $has_stock_status_filter;
		// Both variation modes (#394): own-only with variations off.
		$use_tc    = ! empty( $args['wcabe_tax_class'] );

		$manage_stock_values = $use_ms ? array_values( array_map( 'strval', (array) $args['wcabe_manage_stock'] ) ) : [];
		$backorders_values   = $use_bk ? array_values( array_map( 'strval', (array) $args['wcabe_backorders'] ) ) : [];
		// (array): WC's query var also takes a single string, and a hook may set one.
		$stock_status_values = $use_ss ? array_values( array_map( 'strval', (array) $args['stock_status'] ) ) : [];
		$tax_class_values    = $use_tc ? array_values( array_map( 'strval', (array) $args['wcabe_tax_class'] ) ) : [];

		// Keyed on $args like the value lists above (see the surface spec below).
		$stock_qty_min = $use_qty && isset( $args['wcabe_stock_qty_min'] ) ? (float) $args['wcabe_stock_qty_min'] : null;
		$stock_qty_max = $use_qty && isset( $args['wcabe_stock_qty_max'] ) ? (float) $args['wcabe_stock_qty_max'] : null;

		if ( $use_cogs || $use_sale || $use_menu || $use_image || $use_ms || $use_bk || $use_qty || $use_ss || $use_tc ) {
			global $wpdb;

			// Active sale ranges (either or both of from/to may be filtered).
			$sale_predicates = ! $use_sale ? [] : array_values(
				array_filter(
					[
						[
							'meta_key'     => '_sale_price_dates_from',
							'parent_alias' => 'wcabe_sale_from_meta',
							'child_alias'  => 'wcabe_sale_from_child',
							'min'          => $sale_start_min,
							'max'          => $sale_start_max,
						],
						[
							'meta_key'     => '_sale_price_dates_to',
							'parent_alias' => 'wcabe_sale_to_meta',
							'child_alias'  => 'wcabe_sale_to_child',
							'min'          => $sale_end_min,
							'max'          => $sale_end_max,
						],
					],
					static function ( array $range ): bool {
						return null !== $range['min'] || null !== $range['max'];
					}
				)
			);

			// Only COGS, sale dates, image date, manage stock, backorders, stock
			// quantity and tax class need parent-side joins; menu_order reads a native
			// wp_posts column.
			if ( $use_cogs || $use_sale || $use_image || $use_ms || $use_bk || $use_qty || $use_tc ) {
				$combined_join_callback = function ( string $join ) use ( $wpdb, $use_cogs, $use_image, $use_ms, $use_bk, $use_qty, $use_tc, $sale_predicates ): string {
					if ( $use_cogs && strpos( $join, 'wcabe_cogs_meta' ) === false ) {
						$join .= " LEFT JOIN " . self::sql_postmeta_by_post_id( 'wcabe_cogs_meta' ) . " ON ( {$wpdb->posts}.ID = wcabe_cogs_meta.post_id AND wcabe_cogs_meta.meta_key = '_cogs_total_value' ) ";
					}

					// Own _tax_class for the own predicate, and the parent's class an
					// inheriting child reads in the child predicate (#394). A plain LEFT
					// JOIN like the group's other aliases: _tax_class is single-row on
					// every WooCommerce write path (same accepted exposure).
					if ( $use_tc && strpos( $join, 'wcabe_tc_meta' ) === false ) {
						$join .= " LEFT JOIN " . self::sql_postmeta_by_post_id( 'wcabe_tc_meta' ) . " ON ( {$wpdb->posts}.ID = wcabe_tc_meta.post_id AND wcabe_tc_meta.meta_key = '_tax_class' ) ";
					}

					// Own _stock for the own predicate, and the parent's _stock that a
					// non-managing child inherits in the child predicate.
					if ( $use_qty && strpos( $join, 'wcabe_stock_meta' ) === false ) {
						$join .= " LEFT JOIN " . self::sql_postmeta_by_post_id( 'wcabe_stock_meta' ) . " ON ( {$wpdb->posts}.ID = wcabe_stock_meta.post_id AND wcabe_stock_meta.meta_key = '_stock' ) ";
					}

					// The parent's manage flag is needed for all three stock filters:
					// backorders and stock quantity inherit from the parent only while
					// the parent manages stock.
					if ( ( $use_ms || $use_bk || $use_qty ) && strpos( $join, 'wcabe_ms_meta' ) === false ) {
						$join .= " LEFT JOIN " . self::sql_postmeta_by_post_id( 'wcabe_ms_meta' ) . " ON ( {$wpdb->posts}.ID = wcabe_ms_meta.post_id AND wcabe_ms_meta.meta_key = '_manage_stock' ) ";
					}

					if ( $use_bk && strpos( $join, 'wcabe_bk_meta' ) === false ) {
						$join .= " LEFT JOIN " . self::sql_postmeta_by_post_id( 'wcabe_bk_meta' ) . " ON ( {$wpdb->posts}.ID = wcabe_bk_meta.post_id AND wcabe_bk_meta.meta_key = '_backorders' ) ";
					}

					foreach ( $sale_predicates as $range ) {
						if ( strpos( $join, $range['parent_alias'] ) === false ) {
							$join .= " LEFT JOIN " . self::sql_postmeta_by_post_id( $range['parent_alias'] ) . " ON ( {$wpdb->posts}.ID = {$range['parent_alias']}.post_id AND {$range['parent_alias']}.meta_key = '{$range['meta_key']}' ) ";
						}
					}

					if ( $use_image && strpos( $join, 'wcabe_img_meta' ) === false ) {
						// No GROUP BY guard: a duplicate _thumbnail_id meta row would
						// duplicate the product row. Same accepted exposure as
						// wcabe_stock_meta / wcabe_cogs_meta — _thumbnail_id is written
						// through update_post_meta (single-row) on every core/WC path.
						// The post_type gate mirrors Product_Helper::get_image_upload_date(),
						// so a _thumbnail_id pointing at a non-attachment is excluded here
						// and renders blank there.
						$join .= " LEFT JOIN " . self::sql_postmeta_by_post_id( 'wcabe_img_meta' ) . " ON ( {$wpdb->posts}.ID = wcabe_img_meta.post_id AND wcabe_img_meta.meta_key = '_thumbnail_id' ) ";
						$join .= " LEFT JOIN {$wpdb->posts} AS wcabe_img ON ( wcabe_img.ID = CAST( wcabe_img_meta.meta_value AS UNSIGNED ) AND wcabe_img.post_type = 'attachment' ) ";
					}

					return $join;
				};
			}

			// The child branch is built by build_variation_child_predicates() in
			// 'surface' mode, from the SAME inputs the own-branch uses: the
			// $args-derived value lists and the bounds resolved above. Keep this
			// spec keyed on $args, not $filters — a wcabe_g2_get_products_args hook
			// may legitimately change which PARENTS surface (#218 keeps that intact).
			// The builder reads every axis through `! empty( $spec[...] )`, so an
			// absent key and a null one are the same thing.
			// The stock-status matches (#276), read once from the _stock_status rows
			// instead of one probe per product and per variation: the products whose
			// own row matches, and the parents of the variations that match. Null:
			// no pre-read, both branches keep their EXISTS.
			$ss_ids = $use_ss ? $this->stock_status_surface_ids( $stock_status_values, $filters ) : null;

			$surface_spec = [
				'cogs'         => $use_cogs ? [ 'min' => $cogs_min, 'max' => $cogs_max ] : null,
				'menu'         => $use_menu ? [ 'min' => $menu_order_min, 'max' => $menu_order_max ] : null,
				'image'        => $use_image ? [ 'min' => $image_date_min, 'max' => $image_date_max ] : null,
				'sale'         => $sale_predicates,
				'manage_stock' => $use_ms ? $manage_stock_values : null,
				'backorders'   => $use_bk ? $backorders_values : null,
				'stock_qty'    => $use_qty ? [ 'min' => $stock_qty_min, 'max' => $stock_qty_max ] : null,
				'stock_status' => $use_ss ? $stock_status_values : null,
				'tax_class'    => $use_tc ? $tax_class_values : null,
				// The EXISTS is correlated to the outer parent row, whose
				// _manage_stock / _backorders / _stock rows the join callback above
				// already attaches (wcabe_ms_meta whenever $use_ms || $use_bk ||
				// $use_qty, wcabe_bk_meta whenever $use_bk, wcabe_stock_meta whenever
				// $use_qty — exactly when the builder needs each). Reuse them instead
				// of re-joining the same rows once per child row scanned.
				'parent_ms_col'    => 'wcabe_ms_meta.meta_value',
				'parent_bk_col'    => 'wcabe_bk_meta.meta_value',
				'parent_stock_col' => 'wcabe_stock_meta.meta_value',
				// The parent's own _tax_class (wcabe_tc_meta, joined whenever
				// $use_tc), which an inheriting child reads (#394).
				'parent_tc_col'    => 'wcabe_tc_meta.meta_value',
			];

			$combined_where_callback = function ( string $where ) use (
				$wpdb,
				$include_variations,
				$use_cogs,
				$use_sale,
				$use_menu,
				$use_image,
				$use_ms,
				$use_bk,
				$use_qty,
				$use_ss,
				$use_tc,
				$sale_predicates,
				$cogs_min,
				$cogs_max,
				$menu_order_min,
				$menu_order_max,
				$image_date_min,
				$image_date_max,
				$manage_stock_values,
				$backorders_values,
				$stock_qty_min,
				$stock_qty_max,
				$stock_status_values,
				$tax_class_values,
				$ss_ids,
				$surface_spec
			): string {
				$is_variable = $this->sql_is_variable_product();

				$own_parts = [];

				if ( $use_cogs ) {
					$own_col     = 'wcabe_cogs_meta.meta_value';
					$own_parts[] = "( {$own_col} <> '' AND " . self::sql_bound( $wpdb, "CAST( {$own_col} AS DECIMAL(10,2) )", $cogs_min, $cogs_max, '%f' ) . ' )';
				}

				if ( $use_menu ) {
					$own_parts[] = self::sql_bound( $wpdb, "{$wpdb->posts}.menu_order", $menu_order_min, $menu_order_max, '%d' );
				}

				if ( $use_image ) {
					// A product with no image, a stale _thumbnail_id, or one pointing at
					// a non-attachment leaves post_date NULL through the LEFT JOIN, and
					// NULL fails every comparison — excluded, as intended.
					$own_parts[] = self::sql_bound( $wpdb, 'wcabe_img.post_date', $image_date_min, $image_date_max, '%s' );
				}

				foreach ( $sale_predicates as $range ) {
					$parent_col  = "{$range['parent_alias']}.meta_value";
					$own_parts[] = "( {$parent_col} <> '' AND " . self::sql_bound( $wpdb, "CAST( {$parent_col} AS UNSIGNED )", $range['min'], $range['max'], '%d' ) . ' )';
				}

				if ( $use_sale ) {
					// A variable parent's own sale meta is necessarily stale (the plugin
					// treats sale dates as absent on variable parents and never writes
					// them), so while a sale filter is active such a parent may only
					// match through a child variation.
					$own_parts[] = "NOT {$is_variable}";
				}

				if ( $use_ms ) {
					// Own: literal row value, no coalesce (see the header note).
					$own_parts[] = self::sql_in( $wpdb, 'wcabe_ms_meta.meta_value', $manage_stock_values );
				}

				if ( $use_bk ) {
					$own_parts[] = self::sql_in( $wpdb, 'wcabe_bk_meta.meta_value', $backorders_values );
				}

				if ( $use_qty ) {
					// The variations-off meta_query's shape: a NULL or missing own
					// _stock fails, so a product that does not manage stock never
					// matches on its own row (#259).
					$own_parts[] = self::sql_bound( $wpdb, 'CAST( wcabe_stock_meta.meta_value AS DECIMAL(10,2) )', $stock_qty_min, $stock_qty_max, '%f' );
				}

				if ( $use_ss ) {
					// WC's meta_query, which the filter callback stripped (see the
					// header note): any own _stock_status row in the list. With the
					// #276 pre-read, the ids that have such a row — the same test.
					$own_parts[] = null !== $ss_ids
						? self::sql_id_in( "{$wpdb->posts}.ID", $ss_ids['own'] )
						: 'EXISTS ( SELECT 1 FROM ' . self::sql_postmeta_by_post_id( 'wcabe_ss_meta' )
							. " WHERE wcabe_ss_meta.post_id = {$wpdb->posts}.ID AND wcabe_ss_meta.meta_key = '_stock_status' AND "
							. self::sql_in( $wpdb, 'wcabe_ss_meta.meta_value', $stock_status_values ) . ' )';
				}

				if ( $use_tc ) {
					// The product's own class as WooCommerce reads it (#394): a current
					// class slug byte-exactly, anything else — no row, '', a deleted
					// class — Standard. A variable parent's own class is what its
					// inheriting variations charge, so it surfaces here with them.
					$own_parts[] = self::sql_in_literals( self::sql_tax_class_token( 'wcabe_tc_meta.meta_value', false ), $tax_class_values );
				}

				$own = empty( $own_parts ) ? '' : '( ' . implode( ' AND ', $own_parts ) . ' )';

				$child = '';
				if ( $include_variations ) {
					$fragment = $this->build_variation_child_predicates( $surface_spec, 'surface' );
					if ( ! empty( $fragment['parts'] ) ) {
						// #276: only the parents of a variation with a selected status
						// reach the EXISTS, which stays the gate for every axis.
						$prefilter = self::sql_id_restriction( "{$wpdb->posts}.ID", null !== $ss_ids ? $ss_ids['parents'] : null );
						$child     = "( {$is_variable}{$prefilter} AND EXISTS ( SELECT 1 FROM {$wpdb->posts} c{$fragment['joins']}"
							. " WHERE c.post_parent = {$wpdb->posts}.ID AND c.post_type = 'product_variation'"
							. " AND c.post_status IN ( 'publish', 'private' ) AND " . implode( ' AND ', $fragment['parts'] ) . ' ) )';
					}
				}

				// Parenthesize so the OR cannot escape the query's other predicates.
				if ( '' !== $own && '' !== $child ) {
					$where .= " AND ( {$own} OR {$child} ) ";
				} elseif ( '' !== $own ) {
					$where .= " AND {$own} ";
				} elseif ( '' !== $child ) {
					$where .= " AND {$child} ";
				}

				return $where;
			};
		}

		// Server-side (whole-catalogue) sort — one posts_clauses ORDER BY override for
		// every sortable column, driven by the spec table in get_sort_specs(). Documented
		// exception to the "no direct SQL" rule: WP_Query has no orderby for prices,
		// SKUs, postmeta or taxonomy terms, and the price branch is WC's own mechanism
		// (order_by_price_{asc,desc}_post_clauses in includes/class-wc-query.php).
		$sort_clauses_callback = null;

		$sort_spec = ( 'id' !== $orderby && ! $ids_only_all_variable )
			? ( self::get_sort_specs()[ $orderby ] ?? null )
			: null;

		if ( null !== $sort_spec ) {
			$sort_clauses_callback = self::build_sort_clauses( $sort_spec, 'ASC' === $wc_order );
		}

		// MariaDB split materialization (#399): run a sort whose family-extreme table
		// nests a grouped derived table with `split_materialized` off, or MariaDB may
		// refill that table once per product and rebuild the nested one each time
		// (10–20 minute pages on a customer's host). Only on servers that list the
		// flag and accept the prefix (split_materialized_prefix()). Added to the final
		// statement at PHP_INT_MAX, so lower-priority posts_request listeners see the
		// plain SQL, and only while it still starts with SELECT. Count mode never sorts
		// today; the guard keeps a future sorted count from nesting the prefix inside
		// its own statement (count_over_products_query()). When the time limit below
		// runs the statement, it merges its own setting into this prefix (#400).
		$split_prefix       = '';
		$split_off_callback = null;
		if ( null !== $sort_spec && self::QUERY_MODE_COUNT !== $mode && self::spec_nests_grouped_child( $sort_spec, 'ASC' === $wc_order ) ) {
			$split_prefix = self::split_materialized_prefix( self::QUERY_MODE_PAGE === $mode );
			if ( '' !== $split_prefix ) {
				$split_off_callback = self::scoped_to(
					$token,
					static function ( $request ) use ( $split_prefix ) {
						return ( is_string( $request ) && 1 === preg_match( '/^\s*SELECT\s/i', $request ) )
							? $split_prefix . $request
							: $request;
					}
				);
			}
		}

		// Statement time limit (#400). Without one, a pathological plan keeps running on
		// the database server long after PHP or the proxy gave up, and every retry adds
		// a copy. WP_Query also hides a failed statement: get_col() returns [] and WP
		// caches that empty result, so a killed statement would read as an empty page,
		// an empty bulk-job freeze or an empty export. So when a limit applies, this
		// invocation runs its own final statement at posts_pre_query (run_products_statement(),
		// the get_col() call WP_Query makes, read-only), adds the limit only there, and
		// turns a failure into an exception after wc_get_products() returns. A statement
		// WP runs itself (another plugin answered or rewrote it) never carries the
		// limit, so it can never time out silently. Count mode has its own budget.
		$time_limit_ms                   = isset( self::QUERY_TIMEOUT_CONTEXTS[ $mode ] )
			? self::products_query_timeout_ms( self::QUERY_TIMEOUT_CONTEXTS[ $mode ] )
			: 0;
		list( $time_prefix, $time_hint ) = $time_limit_ms > 0
			? self::products_query_time_limit( $time_limit_ms, self::QUERY_MODE_PAGE === $mode )
			: [ '', '' ];
		$limited_run                     = null;
		$limited_runner                  = null;
		if ( '' !== $time_prefix || '' !== $time_hint ) {
			// Our runner answers posts_pre_query, so WP never reads its query cache for
			// this statement; turning the cache off also keeps it from storing the empty
			// result of a statement that failed.
			$args['cache_results'] = false;
			$limited_runner        = static function ( $posts, \WP_Query $query ) use ( $token, $split_prefix, $time_prefix, $time_hint, &$limited_run ) {
				if ( null !== $posts || null !== $limited_run || $query->get( self::PRODUCTS_QUERY_VAR ) !== $token ) {
					return $posts;
				}
				try {
					$statement = self::time_limited_statement( (string) $query->request, $split_prefix, $time_prefix, $time_hint );
				} catch ( \Throwable $e ) {
					// Never through apply_filters() (see run_products_statement()):
					// rethrown once wc_get_products() has returned.
					$limited_run = [
						'ids'        => [],
						'error'      => '',
						'elapsed_ms' => 0.0,
						'thrown'     => $e,
					];
					return [];
				}
				if ( null === $statement ) {
					return $posts;
				}
				$limited_run = self::run_products_statement( $statement );
				return $limited_run['ids'];
			};
		}

		// posts_join / posts_where / posts_clauses fire on EVERY WP_Query for as long
		// as they are registered — including any a third-party pre_get_posts listener
		// (multilingual, membership, …) spins up inside ours. Unscoped, those queries
		// would inherit our JOINs and WHERE and return a wrongly filtered result — and
		// the sort callback REPLACES the ORDER BY wholesale, so it would silently
		// reorder them too. Every callback registered below therefore bails unless the
		// query carries this invocation's token under PRODUCTS_QUERY_VAR.
		//
		// How the token reaches WP_Query: it is set on the wc_get_products() args, and
		// WC's data store passes every unmapped arg straight through to the WP_Query
		// args (WC_Data_Store_WP::get_wp_query_args(), verified on WC 11.1) — that
		// passthrough is the load-bearing step, so this `$args` stamp must stay. The
		// marker filter below is defence in depth only: it re-stamps the token from the
		// ORIGINATING query vars in case a WC version or a lower-priority listener
		// strips unknown keys. A nested wc_get_products() started by a third-party
		// listener is not stamped because its own args do not carry the key (unless
		// the listener clones the originating args wholesale — accepted, see
		// PRODUCTS_QUERY_VAR), and a recursive service call mints its own token. (REF_SEARCH_QUERY_VAR is safe
		// differently: search_products() stamps its own WP_Query args directly.)
		//
		// The one thing the guards cannot see is the token NOT arriving at all (a
		// listener AFTER the re-stamp that rebuilds the args from a whitelist, or a
		// pre_get_posts listener that reassigns query_vars): every callback would bail
		// and the grid would show the whole catalogue with its filter chips still on.
		// So the sentinel below records whether any WP_Query carried this token, and
		// the check after the query turns a lost token into an exception rather than
		// a silently unfiltered result set.
		$args[ self::PRODUCTS_QUERY_VAR ] = $token;

		$products_marker_callback = static function ( array $wp_query_args, array $query_vars ): array {
			if ( ! empty( $query_vars[ self::PRODUCTS_QUERY_VAR ] ) ) {
				$wp_query_args[ self::PRODUCTS_QUERY_VAR ] = $query_vars[ self::PRODUCTS_QUERY_VAR ];
			}
			return $wp_query_args;
		};

		$token_sentinel = static function ( string $where, \WP_Query $query ) use ( $token, &$token_seen ): string {
			if ( $query->get( self::PRODUCTS_QUERY_VAR ) === $token ) {
				$token_seen = true;
			}
			return $where;
		};

		// Every posts_* callback this invocation registers, in registration order,
		// wrapped by scoped_to() so it fires for this invocation's query only. The
		// clause order is preserved from before the wrapping: joins in the order the
		// WHEREs reference their aliases, WHEREs as AND-appended predicates.
		$scoped_callbacks = [];
		foreach ( [
			[ 'posts_join', $product_url_join_callback ],
			[ 'posts_where', $product_url_where_callback ],
			[ 'posts_where', $tax_status_where_callback ],
			[ 'posts_join', $combined_join_callback ],
			[ 'posts_where', $combined_where_callback ],
			[ 'posts_join', $search_join_callback ],
			[ 'posts_where', $search_where_callback ],
			[ 'posts_where', $description_where_callback ],
			[ 'posts_where', $short_desc_where_callback ],
			[ 'posts_where', $id_where_callback ],
			[ 'posts_where', $health_where_callback ],
			[ 'posts_clauses', $sort_clauses_callback ],
		] as [ $hook, $callback ] ) {
			if ( $callback ) {
				$scoped_callbacks[] = [ $hook, self::scoped_to( $token, $callback ) ];
			}
		}
		$has_scoped_callbacks = ! empty( $scoped_callbacks );

		// Marker first — it must be on the query args before WP_Query is built.
		add_filter( 'woocommerce_product_data_store_cpt_get_products_query', $products_marker_callback, 10, 2 );

		if ( $has_scoped_callbacks ) {
			add_filter( 'posts_where', $token_sentinel, 10, 2 );
		}

		if ( $needs_custom_query ) {
			add_filter(
				'woocommerce_product_data_store_cpt_get_products_query',
				$filter_callback,
				10,
				2
			);
		}

		foreach ( $scoped_callbacks as [ $hook, $callback ] ) {
			add_filter( $hook, $callback, 10, 2 );
		}

		if ( null !== $split_off_callback ) {
			add_filter( 'posts_request', $split_off_callback, PHP_INT_MAX, 2 );
		}

		// Count mode (#367): take this invocation's final SQL and stop WP_Query from
		// running it. Its own closure, because scoped_to() hands a callback only the
		// clause; posts_pre_query runs after WP_Query has built $request.
		$captured_request = null;
		$count_capture    = null;
		if ( self::QUERY_MODE_COUNT === $mode ) {
			$count_capture = static function ( $posts, \WP_Query $query ) use ( $token, &$captured_request ) {
				if ( $query->get( self::PRODUCTS_QUERY_VAR ) !== $token ) {
					return $posts;
				}
				$captured_request = (string) $query->request;
				return [];
			};
			add_filter( 'posts_pre_query', $count_capture, PHP_INT_MAX, 2 );
		}

		if ( null !== $limited_runner ) {
			add_filter( 'posts_pre_query', $limited_runner, PHP_INT_MAX, 2 );
		}

		try {
			++self::$products_query_depth;
			$results = wc_get_products( $args );
		} finally {
			--self::$products_query_depth;
			if ( null !== $count_capture ) {
				remove_filter( 'posts_pre_query', $count_capture, PHP_INT_MAX );
			}
			if ( null !== $limited_runner ) {
				remove_filter( 'posts_pre_query', $limited_runner, PHP_INT_MAX );
			}
			remove_filter( 'woocommerce_product_data_store_cpt_get_products_query', $products_marker_callback, 10 );
			if ( $has_scoped_callbacks ) {
				remove_filter( 'posts_where', $token_sentinel, 10 );
			}
			if ( $needs_custom_query ) {
				remove_filter(
					'woocommerce_product_data_store_cpt_get_products_query',
					$filter_callback,
					10
				);
			}
			foreach ( $scoped_callbacks as [ $hook, $callback ] ) {
				remove_filter( $hook, $callback, 10 );
			}
			if ( null !== $split_off_callback ) {
				remove_filter( 'posts_request', $split_off_callback, PHP_INT_MAX );
			}
		}

		if ( ( $has_scoped_callbacks && ! $token_seen ) || ( $needs_custom_query && ! $wc_args_seen ) ) {
			// See the sentinel comment above. Loud beats a silently unfiltered catalogue:
			// the same result feeds "select all matching" and every bulk operation.
			throw new \RuntimeException(
				'WCABE: the product query marker (' . esc_html( self::PRODUCTS_QUERY_VAR ) . ') did not reach the query — '
				. 'a plugin rebuilt the WooCommerce product query args after ours were applied, so the active '
				. 'filters and sort could not be enforced. Refusing to return an unfiltered result set.'
			);
		}

		// The statement this invocation ran itself (#400): WP_Query saw [] for a
		// failure, which must never reach the caller as "no matches".
		if ( null !== $limited_run ) {
			self::throw_if_products_statement_failed( $limited_run, $time_limit_ms, null !== $sort_spec ? $orderby : '' );
		}

		if ( self::QUERY_MODE_COUNT === $mode ) {
			// No captured SQL means the query never reached WP_Query as ours: the
			// caller reads that as a failure, never as zero.
			return [
				'products'    => [],
				'total'       => 0,
				'total_pages' => 1,
				'request'     => $captured_request,
			];
		}

		if ( self::QUERY_MODE_PAGE !== $mode ) {
			// wc_get_products returns a plain array of IDs in the ids modes (paginate=false, return=ids).
			return [
				'products'    => is_array( $results ) ? $results : [],
				'total'       => is_array( $results ) ? count( $results ) : 0,
				'total_pages' => 1,
			];
		}

		return [
			'products'    => array_values( array_filter( array_map( 'absint', (array) $results->products ) ) ),
			'total'       => (int) $results->total,
			'total_pages' => (int) $results->max_num_pages,
		];
	}

	/**
	 * Build the post_title search WHERE clause for the given operator and match mode.
	 *
	 * Operators (#352):
	 * - 'contains' (default): the word modes below.
	 * - 'not_contains': the exact complement of 'contains' under the same word
	 *   mode (`post_title` is NOT NULL, so NOT needs no COALESCE). With 'all',
	 *   a title missing any one word passes; with 'any', a title containing no
	 *   word passes. Legacy WCABE negated the same way.
	 * - 'is_exactly': `post_title = term`, collation-bound (case-insensitive
	 *   under *_ci), like the SKU filter's is_exactly.
	 * - 'starts_with' / 'ends_with': the whole term anchored at one end.
	 *
	 * Word modes ('contains' / 'not_contains' only):
	 * - 'all' (default): every whitespace-separated word must appear (joined with AND).
	 * - 'any': at least one word must appear (joined with OR).
	 * - 'phrase' or a single-word term: the whole term as one LIKE
	 *   (matches the historical behavior — contiguous substring, order-sensitive).
	 *
	 * Multi-word matching splits on whitespace and caps at 10 words to bound the
	 * number of LIKE clauses. The fragment is parenthesized so the caller can
	 * safely AND it with the SKU clause.
	 *
	 * @param \wpdb  $wpdb     WordPress database handle.
	 * @param string $term     Sanitized search term.
	 * @param string $mode     One of 'phrase', 'all', 'any'.
	 * @param string $operator One of self::TITLE_SEARCH_OPERATORS.
	 * @return string Prepared SQL fragment (already wrapped in parentheses).
	 */
	private function build_name_search_clause( \wpdb $wpdb, string $term, string $mode, string $operator = 'contains' ): string {
		switch ( $operator ) {
			case 'is_exactly':
				return $wpdb->prepare( "( {$wpdb->posts}.post_title = %s )", $term );
			case 'starts_with':
				return $wpdb->prepare( "( {$wpdb->posts}.post_title LIKE %s )", $wpdb->esc_like( $term ) . '%' );
			case 'ends_with':
				return $wpdb->prepare( "( {$wpdb->posts}.post_title LIKE %s )", '%' . $wpdb->esc_like( $term ) );
			case 'not_contains':
				return '( NOT ' . $this->build_name_search_clause( $wpdb, $term, $mode ) . ' )';
		}

		$words = [];
		if ( 'phrase' !== $mode ) {
			$split = preg_split( '/\s+/', trim( $term ), -1, PREG_SPLIT_NO_EMPTY );
			$words = is_array( $split ) ? $split : [];
		}

		// Phrase mode, or fewer than two words: original whole-term LIKE.
		if ( count( $words ) < 2 ) {
			$like = '%' . $wpdb->esc_like( $term ) . '%';
			return $wpdb->prepare( "( {$wpdb->posts}.post_title LIKE %s )", $like );
		}

		// Cap the word count to bound the LIKE chain length.
		$words     = array_slice( $words, 0, 10 );
		$connector = ( 'any' === $mode ) ? 'OR' : 'AND';

		$likes  = [];
		$values = [];
		foreach ( $words as $word ) {
			$likes[]  = "{$wpdb->posts}.post_title LIKE %s";
			$values[] = '%' . $wpdb->esc_like( $word ) . '%';
		}

		$sql = '( ' . implode( " {$connector} ", $likes ) . ' )';

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $sql is a fixed chain of `%s` placeholders (one per word), each expanded by prepare() via the spread of $values below.
		return $wpdb->prepare( $sql, ...$values );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
	}

	/**
	 * The post_title WHERE clause of an extension Title-search operator (#352):
	 * the products its `matching_ids` returns. A WP_Error stops the query
	 * (Filter_Match_Exception, a 400 at the REST routes); any other non-array
	 * return matches nothing, never everything — this clause bounds what an
	 * export or a bulk job selects.
	 *
	 * @param string               $term     The term, sanitized by the operator.
	 * @param string               $operator A registered extension operator.
	 * @param array<string, mixed> $filters  The query's filters.
	 * @return string SQL fragment (already wrapped in parentheses).
	 * @throws Filter_Match_Exception When the extension reports an error.
	 */
	private static function extension_title_clause( string $term, string $operator, array $filters ): string {
		global $wpdb;

		$extension = self::title_search_extensions()[ $operator ] ?? null;
		$ids       = null === $extension ? null : call_user_func( $extension['matching_ids'], $term, $filters );
		if ( is_wp_error( $ids ) ) {
			throw new Filter_Match_Exception( $ids->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an extension's WP_Error text, sent as a REST error message (JSON) and shown as React text, never HTML; escaping would show entities to the reader.
		}
		return '( ' . self::sql_id_in( "{$wpdb->posts}.ID", is_array( $ids ) ? $ids : [] ) . ' )';
	}

	/**
	 * Build the SKU search WHERE clause for the given match mode.
	 *
	 * A comma-separated term is a LIST OF VALUES applied under the selected
	 * mode — the mode is authoritative, the comma only multiplies it. The four
	 * positive modes OR their values together (match ANY); not_contains ANDs
	 * them (match NONE).
	 *
	 * Mode '' is the legacy "auto" behaviour, preserved for requests and saved
	 * views written before match modes existed: a comma in the term means
	 * exact IN, otherwise a whole-term substring LIKE. It maps onto
	 * is_exactly / contains, which produce that same SQL — with two
	 * deliberate exceptions, not regressions: "0" is now treated as a real
	 * token (see split_sku_term()) instead of being dropped by truthiness
	 * filtering, and the token count is capped at self::SKU_SEARCH_MAX_TOKENS.
	 *
	 * The clause itself is build_list_search_clause()'s, shared with the GTIN
	 * filter (#270).
	 *
	 * @param \wpdb  $wpdb
	 * @param string $term                 Raw (already sanitized) search_sku value.
	 * @param string $mode                 One of self::SKU_SEARCH_MODES, or '' for auto/legacy.
	 * @param bool   $include_variations   Whether to also surface parents via a matching child.
	 * @param bool   $may_surface_variable Whether the type filter keeps a variable type (see build_list_search_clause()).
	 * @return string SQL fragment, or '' when the term holds no usable tokens.
	 */
	private function build_sku_search_clause( \wpdb $wpdb, string $term, string $mode, bool $include_variations, bool $may_surface_variable ): string {
		$mode = self::normalize_sku_mode( $mode );

		if ( '' === $mode ) {
			// Legacy auto: the comma was the (implicit) mode selector.
			$mode = ( strpos( $term, ',' ) !== false ) ? 'is_exactly' : 'contains';
		}

		return $this->build_list_search_clause( $wpdb, self::split_sku_term( $term ), $mode, $include_variations, $may_surface_variable, 'wcabe_sku_lookup.sku', '_sku' );
	}

	/**
	 * Build the GTIN search WHERE clause for the given match mode (#270): the
	 * SKU filter's semantics (see build_sku_search_clause()) over the GTIN — the
	 * parent's wc_product_meta_lookup.global_unique_id (joined as
	 * wcabe_gtin_lookup) and each variation's OWN _global_unique_id meta.
	 * Variations never inherit the parent's GTIN, so the child side is the value
	 * get_global_unique_id( 'edit' ) reads, which variation_matches_filters()
	 * compares. No auto mode: an unknown mode reads as 'contains'.
	 *
	 * @param \wpdb  $wpdb
	 * @param string $term                 Raw (already sanitized) search_gtin value.
	 * @param string $mode                 One of self::GTIN_SEARCH_MODES.
	 * @param bool   $include_variations   Whether to also surface parents via a matching child.
	 * @param bool   $may_surface_variable Whether the type filter keeps a variable type (see build_list_search_clause()).
	 * @return string SQL fragment, or '' when the term holds no usable tokens.
	 */
	private function build_gtin_search_clause( \wpdb $wpdb, string $term, string $mode, bool $include_variations, bool $may_surface_variable ): string {
		return $this->build_list_search_clause(
			$wpdb,
			self::split_gtin_term( $term ),
			self::normalize_gtin_mode( $mode ),
			$include_variations,
			$may_surface_variable,
			'wcabe_gtin_lookup.global_unique_id',
			'_global_unique_id'
		);
	}

	/**
	 * The WHERE clause shared by the SKU and GTIN filters: a list of values under
	 * one resolved match mode, over the parent's lookup column and — with
	 * variations — each publish/private variation's own meta value.
	 *
	 * not_contains reads the value through COALESCE so a product with none (or
	 * no lookup row at all — the JOIN is a LEFT JOIN) counts as "does not
	 * contain". The positive modes deliberately keep the bare column: NULL LIKE
	 * is NULL, which correctly excludes, and the plain column stays
	 * index-eligible for the anchored LIKE of starts_with.
	 *
	 * The child branch of the positive modes reads its parents ONCE, through
	 * list_search_parent_ids() (#321), and tests them as an id list; the IN
	 * subquery it replaces stays for not_contains, when the type filter keeps no
	 * variable type (the is_variable gate makes the branch moot, and the
	 * subquery short-circuits on it), and whenever the read is skipped.
	 *
	 * The fragment is parenthesized so the caller can safely AND it with the
	 * other search clauses.
	 *
	 * @param \wpdb    $wpdb
	 * @param string[] $tokens               Non-empty values (split_sku_term() / split_gtin_term()).
	 * @param string   $mode                 A resolved mode: contains, is_exactly, not_contains, starts_with or ends_with.
	 * @param bool     $include_variations   Whether to also surface parents via a matching child.
	 * @param bool     $may_surface_variable Whether the type filter keeps a variable type.
	 * @param string   $parent_column        The parent's value: a column of the caller's lookup join.
	 * @param string   $child_meta_key       The variation meta key holding its own value.
	 * @return string SQL fragment, or '' when there are no tokens.
	 */
	private function build_list_search_clause( \wpdb $wpdb, array $tokens, string $mode, bool $include_variations, bool $may_surface_variable, string $parent_column, string $child_meta_key ): string {
		// Comma-only term ( ",,, " ) yields no tokens — no clause, as before.
		if ( empty( $tokens ) ) {
			return '';
		}

		$negated = ( 'not_contains' === $mode );

		/**
		 * Build a parenthesized predicate over one column for every token.
		 *
		 * @param string $column SQL column expression.
		 * @return array{0: string, 1: string[]} [ sql, prepare values ]
		 */
		$build_predicate = function ( string $column ) use ( $wpdb, $mode, $tokens, $negated ): array {
			if ( 'is_exactly' === $mode ) {
				$placeholders = implode( ',', array_fill( 0, count( $tokens ), '%s' ) );
				return [ "( {$column} IN ({$placeholders}) )", $tokens ];
			}

			$operator  = $negated ? 'NOT LIKE' : 'LIKE';
			$connector = $negated ? ' AND ' : ' OR ';

			$parts  = [];
			$values = [];
			foreach ( $tokens as $token ) {
				$escaped = $wpdb->esc_like( $token );
				switch ( $mode ) {
					case 'starts_with':
						$values[] = $escaped . '%';
						break;
					case 'ends_with':
						$values[] = '%' . $escaped;
						break;
					default: // contains / not_contains.
						$values[] = '%' . $escaped . '%';
						break;
				}
				$parts[] = "{$column} {$operator} %s";
			}

			return [ '( ' . implode( $connector, $parts ) . ' )', $values ];
		};

		[ $parent_sql, $parent_values ] = $build_predicate( $negated ? "COALESCE( {$parent_column}, '' )" : $parent_column );

		if ( ! $include_variations ) {
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $parent_sql is a fixed chain of `%s` placeholders (one per token) over this class's own column literal, each expanded by prepare() via the spread below.
			return $wpdb->prepare( $parent_sql, ...$parent_values );
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		}

		// Also surface a parent whose child variation matches, so
		// interleave_variations() can show that variation. Status predicate
		// matches WC get_children(), which returns only publish/private
		// variations. The child branch is gated on the parent being variable —
		// a stale variation left behind by a variable->simple type conversion
		// must not surface its now-simple parent.
		$is_variable = $this->sql_is_variable_product();

		// Positive modes: the parents of the matching variations, read once
		// (#321). Null keeps the IN subquery below.
		$parent_ids = null;
		if ( ! $negated && $may_surface_variable ) {
			[ $read_sql, $read_values ] = $build_predicate( 'wcabe_ls_pre.meta_value' );
			$parent_ids                 = $this->list_search_parent_ids( $wpdb, $child_meta_key, $read_sql, $read_values );
		}

		if ( null !== $parent_ids ) {
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $parent_sql is a fixed chain of `%s` placeholders (one per token) expanded by prepare() via the spread below; $is_variable is this class's own SQL literal and sql_id_in() emits int-cast ids or `1 = 0`.
			return $wpdb->prepare(
				"( {$parent_sql} OR ( {$is_variable} AND " . self::sql_id_in( "{$wpdb->posts}.ID", $parent_ids ) . ' ) )',
				...$parent_values
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		}

		// not_contains joins LEFT with meta_key in the ON clause so a variation
		// with no meta row still counts as "does not contain"; an INNER JOIN
		// would make it invisible.
		$child_column = $negated ? "COALESCE( pm.meta_value, '' )" : 'pm.meta_value';
		[ $child_sql, $child_values ] = $build_predicate( $child_column );

		$child_join = $negated
			? 'LEFT JOIN ' . self::sql_postmeta_by_post_id( 'pm' ) . " ON ( p.ID = pm.post_id AND pm.meta_key = '{$child_meta_key}' )"
			: 'INNER JOIN ' . self::sql_postmeta_by_post_id( 'pm' ) . ' ON p.ID = pm.post_id';
		$meta_key_where = $negated ? '' : " AND pm.meta_key = '{$child_meta_key}'";

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $parent_sql/$child_sql are fixed chains of `%s` placeholders (one per token), all expanded by prepare() via the merged spread below; $child_meta_key is one of this class's own meta-key literals.
		return $wpdb->prepare(
			"( {$parent_sql}"
			. " OR ( {$is_variable} AND {$wpdb->posts}.ID IN ("
			. " SELECT p.post_parent FROM {$wpdb->posts} p"
			. " {$child_join}"
			. " WHERE p.post_type = 'product_variation'"
			. " AND p.post_status IN ('publish','private')"
			. $meta_key_where
			. " AND {$child_sql}"
			. ' ) ) )',
			...array_merge( $parent_values, $child_values )
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
	}

	/**
	 * The parents of the renderable variations whose own $child_meta_key value
	 * matches a positive SKU / GTIN filter (#321): the set the child branch's
	 * `IN ( SELECT p.post_parent … )` subquery yields, read once through
	 * variation_meta_parent_ids().
	 *
	 * Without it, MySQL runs that subquery once per product, because it sits
	 * inside an OR: for a term few variations match, every variation of every
	 * variable parent whose own value fails, each through a post_id probe that
	 * reads all of the variation's meta rows.
	 *
	 * Known cost: the read takes every row of the key, once per query build, so a
	 * term that nearly every variation matches (and no parent) pays it where the
	 * per-product subquery stopped at each parent's first variation. Measured at
	 * 20k products / 96k variations: about +0.4 s on a 32 MB buffer pool, about
	 * even when postmeta fits in memory. Accepted for the 2-8x it saves on the
	 * narrow terms the filter is used for.
	 *
	 * @param \wpdb    $wpdb
	 * @param string   $child_meta_key The variation meta key searched: '_sku' or '_global_unique_id'.
	 * @param string   $predicate_sql  The filter's predicate over wcabe_ls_pre.meta_value, one `%s` per value.
	 * @param string[] $values         Its prepare() values.
	 * @return int[]|null The parent ids; empty when no variation matches. Null: keep
	 *                    the subquery (the filter switched the read off, it failed,
	 *                    or more parents than the cap matched).
	 */
	private function list_search_parent_ids( \wpdb $wpdb, string $child_meta_key, string $predicate_sql, array $values ): ?array {
		/**
		 * Filters whether the SKU / GTIN filter with variations reads the parents
		 * of the matching variations in one pass over the meta key's rows,
		 * instead of a subquery MySQL runs once per product.
		 *
		 * Default true. The rows do not change either way; return false to keep
		 * the subquery.
		 *
		 * @param bool   $prefilter Whether to read the parents in one pass.
		 * @param string $meta_key  The variation meta key searched: '_sku' or '_global_unique_id'.
		 */
		if ( ! (bool) apply_filters( 'wcabe_g2_sql_prefilter_sku_gtin', true, $child_meta_key ) ) {
			return null;
		}

		return $this->variation_meta_parent_ids( $wpdb, $child_meta_key, $predicate_sql, $values );
	}

	/**
	 * The parents of the renderable variations whose `_variation_description`
	 * matches the description filter (#322): the set the child branch's
	 * `IN ( SELECT p.post_parent … )` subquery yields, read once through
	 * variation_meta_parent_ids().
	 *
	 * Without it, building that subquery (MySQL materializes it, inside the OR)
	 * scans every post and probes every variation's meta rows by post_id, on
	 * every page and every count where some parent's own content fails the term.
	 *
	 * Known cost: the read takes every `_variation_description` row once per query
	 * build, so a term every parent's own description matches, where the OR never
	 * reached the subquery, pays it for nothing. Measured at 20k products / 96k
	 * variations: about +0.5 s on a 32 MB buffer pool, +20-40 ms at 4k products
	 * in memory, against 2-2.6x (in memory about 6x) on every other term.
	 *
	 * @param \wpdb  $wpdb
	 * @param string $like The filter's LIKE pattern (esc_like()'d term between `%`).
	 * @return int[]|null The parent ids; empty when no variation matches. Null: keep
	 *                    the subquery (the filter switched the read off, it failed,
	 *                    or more parents than the cap matched).
	 */
	private function description_parent_ids( \wpdb $wpdb, string $like ): ?array {
		/**
		 * Filters whether the description filter with variations reads the
		 * parents of the matching variations in one pass over the
		 * `_variation_description` rows, instead of a subquery that probes every
		 * variation's meta.
		 *
		 * Default true. The rows do not change either way; return false to keep
		 * the subquery.
		 *
		 * @param bool $prefilter Whether to read the parents in one pass.
		 */
		if ( ! (bool) apply_filters( 'wcabe_g2_sql_prefilter_description', true ) ) {
			return null;
		}

		return $this->variation_meta_parent_ids( $wpdb, '_variation_description', 'wcabe_ls_pre.meta_value LIKE %s', [ $like ] );
	}

	/**
	 * The parents of the renderable variations whose own $meta_key value matches
	 * $predicate_sql, read ONCE from that key's rows — the shared read of the
	 * SKU / GTIN (#321) and description (#322) filters with variations, each
	 * replacing a child branch `IN ( SELECT p.post_parent … )` subquery.
	 *
	 * Exact, not a superset, so rows, totals and ids cannot change: the same
	 * predicate (the caller builds it over this read's alias), the same meta key,
	 * the same variation type and status gates and the same real post_parent. A
	 * duplicate meta row only repeats a parent, which DISTINCT drops; an orphan's
	 * post_parent 0 is dropped by sql_id_in(), and never matched a product row.
	 *
	 * Plan: as stock_status_surface_ids() (#276), STRAIGHT_JOIN reads postmeta
	 * first, by its meta_key condition, and the post by primary key. It names no
	 * key, so it cannot fail on a missing one, and the post_id pin (CLAUDE.md
	 * rule 12) does not apply: no row is looked up by post_id here, this is a
	 * scan of a whole meta key.
	 *
	 * @param \wpdb    $wpdb
	 * @param string   $meta_key      The variation meta key searched.
	 * @param string   $predicate_sql The filter's predicate over wcabe_ls_pre.meta_value, one `%s` per value.
	 * @param string[] $values        Its prepare() values.
	 * @return int[]|null The parent ids; empty when no variation matches. Null: the
	 *                    read failed, or more parents than the cap matched.
	 */
	private function variation_meta_parent_ids( \wpdb $wpdb, string $meta_key, string $predicate_sql, array $values ): ?array {
		$cap = $this->list_search_prefilter_cap();

		// The leading comment is a stable marker for the failure-injection tests.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $predicate_sql is a fixed chain of `%s` placeholders over this read's alias (build_list_search_clause()'s, or description_parent_ids()' literal), expanded by prepare() with the meta key via the spread below, so the replacement count is dynamic; $cap is an int.
		$rows = self::run_chunk_query(
			$wpdb->prepare(
				'SELECT /* wcabe_g2_list_search_parents */ DISTINCT c.post_parent'
				. " FROM {$wpdb->postmeta} AS wcabe_ls_pre"
				. " STRAIGHT_JOIN {$wpdb->posts} AS c ON ( c.ID = wcabe_ls_pre.post_id )"
				. " WHERE wcabe_ls_pre.meta_key = %s AND {$predicate_sql}"
				. " AND c.post_type = 'product_variation' AND c.post_status IN ( 'publish', 'private' )"
				. ' LIMIT ' . ( $cap + 1 ),
				$meta_key,
				...$values
			),
			"Variation parent pre-read ({$meta_key}) failed; filtering with the per-product subquery."
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		if ( null === $rows || count( $rows ) > $cap ) {
			return null;
		}

		return array_map( static fn( $row ): int => (int) $row->post_parent, $rows );
	}

	/**
	 * LIST_SEARCH_PREFILTER_CAP — a method so a test subclass can lower it.
	 */
	protected function list_search_prefilter_cap(): int {
		return self::LIST_SEARCH_PREFILTER_CAP;
	}

	/**
	 * Build a WC date range string for date_created / date_modified args.
	 *
	 * WooCommerce date query supports three formats:
	 * - Both bounds:  '2025-01-01...2025-03-15' (day-precision, inclusive)
	 * - After only:   '>=2025-01-01'
	 * - Before only:  '<=2025-03-15'
	 *
	 * Day-precision queries (no time component) are inherently inclusive of
	 * the full day on both sides, so no 23:59:59 suffix is needed.
	 *
	 * @param string $after  Start date (YYYY-MM-DD) or empty.
	 * @param string $before End date (YYYY-MM-DD) or empty.
	 * @return string WC range string.
	 */
	private function build_date_range( string $after, string $before ): string {
		if ( $after && $before ) {
			return $after . '...' . $before;
		}
		if ( $after ) {
			return '>=' . $after;
		}
		return '<=' . $before;
	}

	/**
	 * Resolve a sale-date filter range to site-local Unix timestamp bounds.
	 *
	 * _sale_price_dates_from / _sale_price_dates_to are stored as Unix timestamps
	 * derived from site-local dates, and the grid renders them in site time — so
	 * bounds must be computed in site time too.
	 *
	 * The upper bound is derived from an explicit local 23:59:59, NOT from
	 * "local midnight + DAY_IN_SECONDS - 1": a local day is 23 or 25 hours long
	 * across a DST transition, so the arithmetic form would spill into the next
	 * day or drop the final hour.
	 *
	 * @param string $after  Start date (YYYY-MM-DD) or empty.
	 * @param string $before End date (YYYY-MM-DD) or empty.
	 * @return array{0: ?int, 1: ?int} [ min_timestamp, max_timestamp ], null when unbounded.
	 */
	private function sale_date_filter_bounds( string $after, string $before ): array {
		$min = '' !== $after ? wc_string_to_datetime( $after )->getTimestamp() : null;
		$max = '' !== $before ? wc_string_to_datetime( $before . ' 23:59:59' )->getTimestamp() : null;

		return [ $min, $max ];
	}

	/**
	 * SQL EXISTS expression testing whether the current wp_posts row is a
	 * variable product.
	 *
	 * Used by the posts_where filter callbacks to gate child-variation EXISTS
	 * branches on the parent actually being variable. A variable->simple type
	 * conversion can leave published variation posts behind, and without the
	 * gate a stale child's matching meta would surface its now-simple parent —
	 * a false-positive row interleave_variations() can neither narrow nor
	 * remove, since it only processes children of variable parents.
	 *
	 * @return string
	 */
	private function sql_is_variable_product(): string {
		global $wpdb;

		// Covers third-party variable subclasses (variable-subscription, …), not
		// just the native 'variable' slug (#137).
		return self::sql_has_product_type( $wpdb, self::get_variable_product_types() );
	}

	/**
	 * SQL predicate matching external (affiliate) products.
	 *
	 * Mirrors sql_is_variable_product(). Scopes EVERY Product URL filter operator
	 * to the only type that surfaces the field — see the note at the filter's
	 * where-callback.
	 *
	 * @return string
	 */
	private function sql_is_external_product(): string {
		global $wpdb;

		return self::sql_has_product_type( $wpdb, [ 'external' ] );
	}

	/**
	 * SQL EXISTS expression: the current wp_posts row carries one of the given
	 * product_type term slugs. Shared shape behind sql_is_variable_product() and
	 * sql_is_external_product(). Public for the Catalog Health predicates (#367),
	 * which run on the same outer row.
	 *
	 * @param \wpdb    $wpdb
	 * @param string[] $slugs Term slugs (escaped here).
	 * @return string
	 */
	public static function sql_has_product_type( \wpdb $wpdb, array $slugs ): string {
		$slugs_in = self::sql_quoted_list( $slugs );

		return "EXISTS ( SELECT 1 FROM {$wpdb->term_relationships} tr"
			. " INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id"
			. " INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id"
			. " WHERE tr.object_id = {$wpdb->posts}.ID AND tt.taxonomy = 'product_type' AND t.slug IN ( {$slugs_in} ) )";
	}

	/**
	 * @param string[] $values
	 * @return string  'a','b',… (escaped).
	 */
	private static function sql_quoted_list( array $values ): string {
		return implode(
			',',
			array_map(
				static fn( string $v ): string => "'" . esc_sql( $v ) . "'",
				$values
			)
		);
	}

	/**
	 * Result of postmeta_post_id_index_hint()'s key detection for the running
	 * service operation, keyed by postmeta table name (switch_to_blog() changes
	 * it): true = the `post_id` key exists and a hint may name it, false = it does
	 * not, it is INVISIBLE / IGNORED, or detection failed. Emptied when the
	 * outermost operation ends — see enter_postmeta_index_scope().
	 *
	 * @var array<string, bool>
	 */
	private static array $postmeta_post_id_index = [];

	/**
	 * Nesting depth of running service operations (get_products(),
	 * get_variations(), get_variation_count(), get_matching_product_ids(),
	 * stream_products(), stream_parent_rows()) — the only lifetime the detection
	 * result is kept for.
	 */
	private static int $postmeta_index_scope_depth = 0;

	/**
	 * Open a detection scope for one service operation. The detection result is
	 * kept only while the outermost scope is open: a static would otherwise
	 * live as long as the PHP process, and a long-lived one (a WP-CLI loop, an
	 * Action Scheduler batch, a worker-mode server) would keep pinning a key an
	 * index plugin or a DBA dropped in the meantime — a hard SQL error, and on the
	 * main products query an empty grid. Every enter must be paired with
	 * leave_postmeta_index_scope() in a `finally`.
	 */
	private static function enter_postmeta_index_scope(): void {
		if ( 0 === self::$postmeta_index_scope_depth ) {
			self::$postmeta_post_id_index = [];
		}
		++self::$postmeta_index_scope_depth;
	}

	private static function leave_postmeta_index_scope(): void {
		self::$postmeta_index_scope_depth = max( 0, self::$postmeta_index_scope_depth - 1 );
		if ( 0 === self::$postmeta_index_scope_depth ) {
			self::$postmeta_post_id_index = [];
		}
	}

	/**
	 * ' FORCE INDEX (post_id)' for a postmeta read that must stay on WP core's
	 * `post_id` key, or '' when that key is not proven usable in a hint.
	 *
	 * Why pin: while InnoDB statistics are stale (right after a bulk import) MySQL
	 * can move a post_id-keyed postmeta read onto the meta_key index. Measured at
	 * 20k products / 720k postmeta rows: the regular_price "has a price" probe
	 * went from ~230ms to ~190s (#249); a chunk-restricted first-meta join
	 * scans the whole meta key (365ms vs 15ms, #247). Every other postmeta lookup
	 * by post_id — filter joins, variation child predicates, description / SKU
	 * searches — takes its table reference from sql_postmeta_by_post_id().
	 *
	 * Why only when present: FORCE INDEX naming a missing key is a hard SQL
	 * error, and the main products query has no error signal — WP_Query would
	 * return an empty page, a zero total and an empty matching-id list. The key is
	 * not guaranteed: "Index WP MySQL For Speed" replaces postmeta's keys with a
	 * (post_id, meta_key, meta_id) primary key and drops `post_id`. An unpinned
	 * read is the plan every query had before the hint, so every doubt reads as ''.
	 * A listed key is not enough either: an INVISIBLE key (MySQL 8) or an IGNORED
	 * one (MariaDB 10.6+) still appears in SHOW INDEX, but a hint naming it is the
	 * same "doesn't exist" error — see post_id_key_is_usable().
	 *
	 * Detection reads schema metadata (SHOW INDEX), not product data, so the WC
	 * CRUD rule does not apply. It goes through run_chunk_query(), whose query()
	 * return check is the only failure signal to trust (a `query` filter that
	 * empties the SQL leaves last_result stale). Inside a service operation it
	 * runs once per table and the result ("no such key" and a failed read both
	 * cached as false) ends with the operation; outside one nothing is kept, so
	 * an entry point that forgot its scope costs a SHOW INDEX per call, never a
	 * stale answer.
	 *
	 * Table and connection both come from the global $wpdb — never from a caller's
	 * instance: every pinned read runs on the global connection (the main query
	 * through WP_Query, child ordering through run_chunk_query()), and so does the
	 * detection, so the key is always checked on the table and connection the
	 * hinted SQL will actually hit.
	 *
	 * `wcabe_g2_sql_force_postmeta_index` can only DISABLE the hint: it is applied
	 * on every call, and the hint needs the detected key AND the filter returning
	 * exactly true, so no callback can pin a key that is not there.
	 */
	private static function postmeta_post_id_index_hint(): string {
		global $wpdb;
		$table = (string) $wpdb->postmeta;

		/**
		 * Filters whether postmeta reads may be pinned to WP core's `post_id` key.
		 *
		 * Disable-only: anything but true removes the hint; true has no effect
		 * when the key was not detected on the table.
		 *
		 * @param bool   $allow Default true.
		 * @param string $table The postmeta table name.
		 */
		if ( true !== apply_filters( 'wcabe_g2_sql_force_postmeta_index', true, $table ) ) {
			return '';
		}

		if ( ! isset( self::$postmeta_post_id_index[ $table ] ) ) {
			// Seeded before the query, so a re-entrant call made while it runs reads
			// "no key" (unpinned) instead of detecting again.
			self::$postmeta_post_id_index[ $table ] = false;

			// The table name is $wpdb's own property, not input.
			$rows = self::run_chunk_query(
				'SHOW INDEX FROM ' . self::sql_quote_table_name( $table ) . " WHERE Key_name = 'post_id'",
				'Could not read the postmeta indexes; postmeta reads run without an index hint.'
			);

			self::$postmeta_post_id_index[ $table ] = self::post_id_key_is_usable( $rows );
		}

		$usable = self::$postmeta_post_id_index[ $table ];
		if ( 0 === self::$postmeta_index_scope_depth ) {
			unset( self::$postmeta_post_id_index[ $table ] );
		}

		return $usable ? ' FORCE INDEX (post_id)' : '';
	}

	/**
	 * `{$wpdb->postmeta} AS $alias`, pinned to the `post_id` key where
	 * postmeta_post_id_index_hint() allows it — the table reference for every
	 * postmeta row looked up by `$alias.post_id = <a row's id>` (the filter joins,
	 * the variation child predicates, the variation description / SKU searches).
	 *
	 * Why all of them, not only the #249 price probe: stale InnoDB statistics
	 * can move ANY such lookup onto the meta_key index, and then every probe
	 * scans the whole meta key — rows × key rows, the ~190s page of #249. Pinned,
	 * a lookup costs one post_id probe per row, the same order as the scan the
	 * query already makes over those rows. The plan the pin rules out — driving
	 * an INNER JOIN from a RARE meta key — saves at most that same order of
	 * probes, so the trade is bounded either way. Not for a join on meta_id (the
	 * primary key: sql_join_first_meta()'s outer join) nor for a scan of a whole
	 * meta key (its unrestricted grouped form), where post_id is the wrong key.
	 *
	 * Public because extension filters build the same kind of lookup from a
	 * `posts_where` hook on the products query — Pro's custom meta "is empty" /
	 * "is not empty" EXISTS probe (#141). Called there, it runs inside the
	 * detection scope the products query's entry points (get_products(),
	 * get_matching_product_ids(), get_variation_count()) already hold.
	 */
	public static function sql_postmeta_by_post_id( string $alias ): string {
		global $wpdb;
		return "{$wpdb->postmeta} AS {$alias}" . self::postmeta_post_id_index_hint();
	}

	/**
	 * `$table` as a quoted SQL identifier with one backtick-quoted part per dotted
	 * segment, so a database-qualified name (`otherdb.wp_postmeta`, as some hosts
	 * set `$wpdb->postmeta`) names that table rather than one literally called
	 * "otherdb.wp_postmeta" — a failed detection, and the hint silently gone.
	 * A part that arrives already backtick-quoted is unwrapped first.
	 */
	private static function sql_quote_table_name( string $table ): string {
		return implode(
			'.',
			array_map(
				static fn( string $part ): string => '`' . str_replace( '`', '``', trim( $part, '`' ) ) . '`',
				explode( '.', $table )
			)
		);
	}

	/**
	 * Whether the SHOW INDEX rows of the `post_id` key describe a key an index
	 * hint may name. The key must be listed, and every row of it (one per
	 * column) must be neither INVISIBLE (MySQL 8 `Visible`) nor IGNORED (MariaDB
	 * 10.6+ `Ignored`): FORCE INDEX on such a key fails exactly like a missing one.
	 * A server that reports neither column (MySQL 5.7, older MariaDB) has neither
	 * state. Column names are matched case-insensitively, and any value other than
	 * the usable one reads as unusable.
	 *
	 * @param array<int, object>|null $rows run_chunk_query()'s result; null = failed read.
	 */
	private static function post_id_key_is_usable( ?array $rows ): bool {
		if ( empty( $rows ) ) {
			return false;
		}

		foreach ( $rows as $row ) {
			$columns = array_change_key_case( (array) $row, CASE_LOWER );
			if ( array_key_exists( 'visible', $columns ) && 'YES' !== strtoupper( (string) $columns['visible'] ) ) {
				return false;
			}
			if ( array_key_exists( 'ignored', $columns ) && 'NO' !== strtoupper( (string) $columns['ignored'] ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * LEFT JOIN fragment resolving ONE postmeta row per product for a meta key,
	 * under alias `$alias` (a wp_postmeta row: `$alias.meta_value`).
	 *
	 * Derived-table shape, chosen by measurement (#223): a correlated scalar
	 * subquery in ORDER BY, or a plain LEFT JOIN probed per product on the post_id
	 * index, both cost a postmeta seek per catalogue row at sort time (20k rows:
	 * 2.2–3.1 s / 1.8 s on the dev box); one range scan of the meta_key index,
	 * grouped, then a PRIMARY KEY join, halves that (≈1 s) on WP's default
	 * postmeta indexes (separate post_id and meta_key(191) — no composite). The
	 * derived table is grouped by post_id, so a duplicate meta row can neither
	 * multiply the product row nor change SQL_CALC_FOUND_ROWS, and MIN(meta_id)
	 * picks the row get_post_meta( …, true ) would return.
	 *
	 * @param \wpdb  $wpdb
	 * @param string $meta_key
	 * @param string $alias
	 * @return string
	 */
	private static function sql_join_first_meta( \wpdb $wpdb, string $meta_key, string $alias, string $on = '', ?array $ids = null ): string {
		$meta_key = esc_sql( $meta_key );
		$on       = '' === $on ? "{$wpdb->posts}.ID" : $on;
		$restrict = self::sql_id_restriction( 'd.post_id', $ids );
		// Restricted (chunk-scoped) form: MySQL 8 still picks the meta_key index
		// for a several-hundred-id IN list and scans every row of the key
		// (measured 365ms vs 15ms at 120k rows of `_stock`), so pin WP core's
		// `post_id` key — only where it exists (postmeta_post_id_index_hint()).
		$hint     = '' === $restrict ? '' : self::postmeta_post_id_index_hint();

		return " LEFT JOIN ( SELECT d.post_id, MIN( d.meta_id ) AS meta_id FROM {$wpdb->postmeta} d{$hint}"
			. " WHERE d.meta_key = '{$meta_key}'{$restrict} GROUP BY d.post_id ) {$alias}_d ON ( {$alias}_d.post_id = {$on} )"
			. " LEFT JOIN {$wpdb->postmeta} {$alias} ON ( {$alias}.meta_id = {$alias}_d.meta_id ) ";
	}

	/**
	 * The id restriction for a grouped derived table: '' for null (unrestricted —
	 * the catalogue-wide main query and the parent aggregate), ` AND {$col} IN ( … )`
	 * for a non-empty list, and ` AND 1 = 0` for a list with no positive id —
	 * "restricted to nothing", never silently widened to the whole catalogue
	 * (child ordering, #247, keys every chunk-scoped join on this). Values are
	 * cast to int here, so callers never interpolate raw input.
	 *
	 * @param int[]|null $ids
	 */
	private static function sql_id_restriction( string $col, ?array $ids ): string {
		return null === $ids ? '' : ' AND ' . self::sql_id_in( $col, $ids );
	}

	/**
	 * `$col IN ( … )` over the positive ids in $ids, or `1 = 0` when there is
	 * none — the predicate sql_id_restriction() appends. Values are cast to int.
	 *
	 * @param int[] $ids
	 */
	private static function sql_id_in( string $col, array $ids ): string {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) ) );
		return empty( $ids ) ? '1 = 0' : "{$col} IN ( " . implode( ',', $ids ) . ' )';
	}

	/**
	 * The parent-side restriction for a chunk's child ordering query (#247): the
	 * REAL parents of the chunk's variations, resolved in SQL from `post_parent`,
	 * not the map keys the children were listed under — a `woocommerce_get_children`
	 * filter may list a child under a parent that is not its own, and the grid
	 * shows that child's real parent data. Callers pass the returned list as the
	 * `$ids` of the parent-side sql_join_first_meta() joins; an empty list (no
	 * child has a real parent) restricts those joins to nothing.
	 *
	 * Null when the lookup failed. Read through query()'s return value, never
	 * get_col(): wpdb returns false before flush() when the `query` filter empties
	 * the SQL, and get_col() would then read the PREVIOUS query's stale result as
	 * the parent set.
	 *
	 * @param int[] $child_ids
	 * @return int[]|null
	 */
	private static function real_parent_ids( \wpdb $wpdb, array $child_ids ): ?array {
		$list = implode( ',', array_map( 'intval', $child_ids ) );
		if ( '' === $list ) {
			return [];
		}
		// Int-cast id list; a per-chunk PK read. The leading comment is a stable
		// marker for the failure-injection test.
		$rows = self::run_chunk_query(
			"SELECT /* wcabe_g2_order_variations_parents */ DISTINCT post_parent FROM {$wpdb->posts} WHERE ID IN ({$list}) AND post_parent > 0",
			'variation parent lookup failed; keeping the stored child order for this chunk.'
		);
		return null === $rows ? null : array_map( static fn( $row ): int => (int) $row->post_parent, $rows );
	}

	/**
	 * Run one chunked variation read — the #218 pre-filter, the #247 parent
	 * lookup, child ordering and name ordering, the #276 stock-status
	 * pre-read, the #321 / #322 SKU / GTIN and description parent pre-read —
	 * and return its rows, or null when it failed. Public for
	 * Operations_Service's duplicate SKU / slug reads,
	 * which need the same failure signal. postmeta_post_id_index_hint() (#249)
	 * reads null as "no post_id key": the one reading whose wrong direction
	 * would empty the grid, so a contract change must keep it safe too.
	 *
	 * query()'s return value is the ONLY failure signal to trust:
	 * it is false on every failure path (SQL error, emptied by the `query` filter,
	 * connection not ready), and wpdb returns false BEFORE flush() when the filter
	 * empties the SQL, leaving last_error and last_result as the previous
	 * statement left them — so neither of those, nor get_col(), may be read
	 * instead. last_error is cleared before the call, so after a failure it holds
	 * this statement's message or ''. Error printing is suppressed for
	 * the call and restored on every exit path, including a `query` filter that
	 * throws (the exception still propagates). A failure is logged under WP_DEBUG;
	 * the caller takes the fallback $on_error describes.
	 *
	 * @param string    $sql       Complete SQL: $wpdb->prepare() output, or built from
	 *                             int-cast ids and this class's own fragments — see
	 *                             each call site's note.
	 * @param string    $on_error  What failed and the fallback the caller takes.
	 * @param bool|null $timed_out Set to whether the statement failed on its time
	 *                             limit (is_statement_timeout_error() of this
	 *                             statement's message): count_products() tells a
	 *                             timeout from any other failure with it (#367, #378).
	 * @return object[]|null
	 */
	public static function run_chunk_query( string $sql, string $on_error, ?bool &$timed_out = null ): ?array {
		global $wpdb;
		$timed_out = false;
		// A filter that empties the SQL returns before wpdb clears the last error:
		// start clean, so a previous statement's timeout cannot be read as this one's.
		$wpdb->last_error = '';

		$was_suppressed = $wpdb->suppress_errors( true );
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- every caller passes prepare() output or SQL built from int-cast ids and this class's own fragments (see each call site); per-request chunked reads, nothing to cache.
			$result = $wpdb->query( $sql );
		} finally {
			$wpdb->suppress_errors( $was_suppressed );
		}

		if ( false === $result ) {
			$timed_out = self::is_statement_timeout_error( (string) $wpdb->last_error );
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG && function_exists( 'wc_get_logger' ) ) {
				wc_get_logger()->warning( 'WCABE G2: ' . $on_error . ' ' . $wpdb->last_error, [ 'source' => 'wcabe-g2' ] );
			}
			return null;
		}
		return (array) $wpdb->last_result;
	}

	/**
	 * LEFT JOIN fragment resolving the FIRST term (by slug) of a taxonomy per
	 * product, under alias `$alias` exposing `$alias.slug` and `$alias.name`.
	 * Same grouped derived-table shape as sql_join_first_meta(), for the same
	 * reasons (one row per product, no per-row EXISTS at sort time).
	 *
	 * @param \wpdb  $wpdb
	 * @param string $taxonomy
	 * @param string $alias
	 * @return string
	 */
	private static function sql_join_first_term( \wpdb $wpdb, string $taxonomy, string $alias, string $on = '', ?array $ids = null ): string {
		$taxonomy = esc_sql( $taxonomy );
		$on       = '' === $on ? "{$wpdb->posts}.ID" : $on;
		$restrict = self::sql_id_restriction( 'tr.object_id', $ids );

		return " LEFT JOIN ( SELECT tr.object_id, MIN( t.slug ) AS slug, MIN( t.name ) AS name"
			. " FROM {$wpdb->term_relationships} tr"
			. " INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id"
			. " INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id"
			. " WHERE tt.taxonomy = '{$taxonomy}'{$restrict} GROUP BY tr.object_id ) {$alias} ON ( {$alias}.object_id = {$on} ) ";
	}

	/**
	 * LEFT JOIN fragment exposing the product_visibility flags per product under
	 * alias `wcabe_sort_vis`: `featured`, `ex_catalog`, `ex_search` (0/1, NULL
	 * when the product carries no visibility term at all).
	 *
	 * @param \wpdb $wpdb
	 * @return string
	 */
	private static function sql_join_visibility_flags( \wpdb $wpdb, string $on = '', ?array $ids = null ): string {
		$on       = '' === $on ? "{$wpdb->posts}.ID" : $on;
		$restrict = self::sql_id_restriction( 'tr.object_id', $ids );

		return " LEFT JOIN ( SELECT tr.object_id,"
			. " MAX( t.slug = 'featured' ) AS featured,"
			. " MAX( t.slug = 'exclude-from-catalog' ) AS ex_catalog,"
			. " MAX( t.slug = 'exclude-from-search' ) AS ex_search"
			. " FROM {$wpdb->term_relationships} tr"
			. " INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id"
			. " INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id"
			. " WHERE tt.taxonomy = 'product_visibility'{$restrict} GROUP BY tr.object_id ) wcabe_sort_vis ON ( wcabe_sort_vis.object_id = {$on} ) ";
	}

	/**
	 * The product_type join every type-dependent spec shares (the `type` column
	 * itself and the display guards). A product with no product_type term reads
	 * as 'simple' (WC_Product_Factory's default) — hence the COALESCE in
	 * sql_product_type_expr().
	 */
	private const SORT_TYPE_ALIAS = 'wcabe_sort_ptype';

	private static function sql_join_product_type( \wpdb $wpdb, string $on = '', ?array $ids = null ): string {
		return self::sql_join_first_term( $wpdb, 'product_type', self::SORT_TYPE_ALIAS, $on, $ids );
	}

	/**
	 * The `( $wpdb, $ctx )` closure context resolved to the row id expression
	 * and the id restriction the join helpers take. `$ctx` is the array
	 * resolve_sort_expressions() hands to every spec closure: `row` (table
	 * alias of the row being ranked) and `ids` (int[]|null — null unrestricted,
	 * a list restricts, an empty list matches nothing; see sql_id_restriction()).
	 * Closures that predate #247 declare `( \wpdb $wpdb )` only and never see
	 * it — fine for a parent-row sort, which is why third-party specs must opt
	 * in to `child`.
	 *
	 * @param array<string, mixed> $ctx
	 * @return array{0: string, 1: int[]|null} [ on-expression, ids ]
	 */
	private static function sort_ctx_join_args( \wpdb $wpdb, array $ctx ): array {
		$row = (string) ( $ctx['row'] ?? '' );
		$on  = '' === $row ? "{$wpdb->posts}.ID" : "{$row}.ID";
		$ids = $ctx['ids'] ?? null;
		return [ $on, null === $ids ? null : (array) $ids ];
	}

	/**
	 * Whether a spec closure is ranking VARIATION rows: the child builders
	 * (child_sort_expressions() / child_aggregate_expressions()) pass the
	 * variation alias as `row`, the products query passes ''.
	 *
	 * @param array<string, mixed> $ctx
	 */
	private static function sort_ctx_is_child( array $ctx ): bool {
		return '' !== (string) ( $ctx['row'] ?? '' );
	}

	/**
	 * SQL: a variation's stored tax class means "Same as parent" — no _tax_class
	 * row (WooCommerce reads that as 'parent') or 'parent' itself (#392).
	 * Byte-exact: WooCommerce stores the sanitized slug.
	 */
	private static function sql_tax_class_inherits( string $col ): string {
		return "( {$col} IS NULL OR CAST( {$col} AS BINARY ) = CAST( 'parent' AS BINARY ) )";
	}

	/**
	 * SQL: a tax status as WC_Product::set_tax_status() reads the stored value
	 * (#392, #394) — lowercased, 'shipping' / 'none' kept, anything else (no
	 * row, '', an invalid value) 'taxable'. Shared by the sort spec's key and the
	 * Tax Status filter, so the two cannot read a row differently.
	 */
	private static function sql_tax_status_value( string $col ): string {
		return "( CASE CAST( LOWER( {$col} ) AS BINARY )"
			. " WHEN CAST( 'shipping' AS BINARY ) THEN 'shipping'"
			. " WHEN CAST( 'none' AS BINARY ) THEN 'none'"
			. " ELSE 'taxable' END )";
	}

	/**
	 * SQL: the Tax Class filter token of a stored _tax_class value (#394), as
	 * WooCommerce reads it. A current class slug (Product_Helper::get_tax_classes())
	 * byte-exactly is that slug; anything else — no row, '', a deleted class —
	 * is TAX_CLASS_FILTER_STANDARD, exactly as set_tax_class() coerces it. On a
	 * variation, "Same as parent" (no row, or 'parent') is TAX_CLASS_PARENT,
	 * tested BEFORE the slugs so a class slugged 'parent' cannot read as an
	 * explicit class there (WooCommerce cannot tell them apart either).
	 *
	 * Accepted edge, as in sql_tax_class_sort_key(): a stored value WooCommerce
	 * would first have to sanitize_title() (only a direct database write produces
	 * one) reads as Standard here. The candidate query keeps such variations for
	 * the PHP gate (build_variation_child_predicates()).
	 *
	 * Literals go through esc_sql() only; compare the result with
	 * sql_in_literals(), not sql_in(). A percent-encoded slug's '%' is safe
	 * because esc_sql() placeholder-escapes it (wpdb's `query` filter restores
	 * it): the fragment may then sit inside a $wpdb->prepare() template, as in
	 * narrow_children_by_sql(), without its '%' reading as a placeholder. Never
	 * interpolate a raw slug instead.
	 */
	private static function sql_tax_class_token( string $col, bool $is_child ): string {
		$standard = "'" . self::TAX_CLASS_FILTER_STANDARD . "'";
		$whens    = '';
		foreach ( Product_Helper::get_tax_class_slugs() as $slug ) {
			$literal = esc_sql( $slug );
			$whens  .= " WHEN CAST( '{$literal}' AS BINARY ) THEN '{$literal}'";
		}
		$token = '' === $whens ? $standard : "( CASE CAST( {$col} AS BINARY ){$whens} ELSE {$standard} END )";

		if ( ! $is_child ) {
			return $token;
		}
		return '( CASE WHEN ' . self::sql_tax_class_inherits( $col ) . " THEN '" . self::TAX_CLASS_PARENT . "' ELSE {$token} END )";
	}

	/**
	 * SQL `( CAST( expr AS BINARY ) IN ( 'a', 'b' ) )` built WITHOUT
	 * $wpdb->prepare(): the values (tax class tokens, which may hold a
	 * percent-encoded slug's '%') go through esc_sql(), whose placeholder escape
	 * keeps a '%' literal even when the fragment later sits inside a prepare()
	 * template; $expr may itself carry such literals (sql_tax_class_token()).
	 * Byte-exact: a binary operand makes MySQL compare the literals as bytes.
	 *
	 * @param string   $expr   This class's own SQL expression.
	 * @param string[] $values Non-empty.
	 */
	private static function sql_in_literals( string $expr, array $values ): string {
		$list = implode( ', ', array_map( static fn( string $value ): string => "'" . esc_sql( $value ) . "'", $values ) );
		return "( CAST( {$expr} AS BINARY ) IN ( {$list} ) )";
	}

	/**
	 * SQL sort key for the tax class column (#392): the label the grid shows.
	 * A site class's stored slug maps to its name; anything else — no row, '',
	 * a deleted class — reads as Standard, exactly as WC_Product::set_tax_class()
	 * coerces it on read. On a variation, "Same as parent" is NULL (blank).
	 *
	 * Byte-exact `CASE CAST( v AS BINARY )` keys (Pro_Sort_Handler's choice-label
	 * pattern): WooCommerce stores sanitized slugs, and a collation-aware match
	 * could tie two slugs a case- or accent-insensitive collation folds together.
	 * The THEN branches are literals only, so the result orders under the
	 * connection collation. Literals go through esc_sql() and never through
	 * $wpdb->prepare(): a '%' in a class name ("MwSt 7%") must stay literal
	 * (order_children_by_sql() builds its statement without prepare() for the
	 * same reason).
	 */
	private static function sql_tax_class_sort_key( string $col, bool $is_child ): string {
		$standard = "'" . esc_sql( __( 'Standard', 'wpmelon-advanced-bulk-edit-for-woocommerce' ) ) . "'";
		$whens    = '';
		foreach ( Product_Helper::get_tax_classes() as $class ) {
			$whens .= " WHEN CAST( '" . esc_sql( $class['slug'] ) . "' AS BINARY ) THEN '" . esc_sql( $class['name'] ) . "'";
		}
		$label = '' === $whens ? $standard : "( CASE CAST( {$col} AS BINARY ){$whens} ELSE {$standard} END )";

		if ( ! $is_child ) {
			return $label;
		}
		return '( CASE WHEN ' . self::sql_tax_class_inherits( $col ) . " THEN NULL ELSE {$label} END )";
	}

	private static function sql_product_type_expr(): string {
		return 'COALESCE( ' . self::SORT_TYPE_ALIAS . ".slug, 'simple' )";
	}

	/**
	 * The server-sort spec table: every column the grid can sort across the whole
	 * catalogue, keyed by column id (the REST `orderby` value), and how to derive
	 * its sort key in SQL. build_sort_clauses() turns one entry into JOINs plus an
	 * ORDER BY.
	 *
	 * Each entry:
	 *  - kind   'post'   — a wp_posts column (`key` = column name).
	 *           'lookup' — a wc_product_meta_lookup column (`key` = column name;
	 *                      the lookup join is added on demand).
	 *           'meta'   — a postmeta key (`key`), resolved to one row per product
	 *                      through sql_join_first_meta().
	 *           'expr'   — `joins` (closure( \wpdb ): string, LEFT JOIN fragments)
	 *                      plus `key` (closure( \wpdb ): string, a SQL scalar over
	 *                      those aliases).
	 *  - type   'numeric_text'   — a postmeta STRING holding a number. The key is
	 *                              CAST( NULLIF( TRIM( raw ), '' ) AS DECIMAL ):
	 *                              NULLIF runs on the string BEFORE the cast, so
	 *                              '0' survives as a real zero and only ''/NULL
	 *                              are blank. (NULLIF( 0, '' ) on a number would
	 *                              be NULL — MySQL compares the two as numbers.)
	 *                              A non-number casts to a value ('abc' → 0,
	 *                              '12abc' → 12, an overflow to the type's max).
	 *           'numeric_double' — a postmeta STRING holding a number, ranked as an
	 *                              IEEE double the way the grid's client comparator
	 *                              reads it (#227): TRIM( raw ) + 0E0, but only for
	 *                              a string the DECIMAL_NUMBER grammar accepts
	 *                              (SORT_NUMBER_REGEXP) and whose value is finite.
	 *                              Anything else — 'abc', '12abc', '1e309', '',
	 *                              a serialized blob, a missing row — is BLANK.
	 *                              '0' is a value. TRIM() strips spaces only, so
	 *                              tab / newline padding is not trimmed. Pro's ACF
	 *                              number / range and numeric custom-meta columns;
	 *                              Free's own columns stay on numeric_text.
	 *           'numeric_native' — an already-numeric column or expression (lookup
	 *                              decimals/tinyints, menu_order, 0/1 flags). No
	 *                              cast, no NULLIF; only NULL is blank, so 0 and
	 *                              false rank as values.
	 *           'string'         — raw string compare under the column collation;
	 *                              NULL and '' are blank (post_title and post_name
	 *                              CAN be '' — non-nullable is not non-empty).
	 *  - guard  Optional 'not_variable' | 'external'. When the guard is false the
	 *           row is treated as blank regardless of stored data — used where the
	 *           grid shows the cell EMPTY for a product type, so a stale meta value
	 *           never ranks it: Product_Helper::format_product() blanks the sale
	 *           dates on variable parents and the External-only fields on every
	 *           other type; sale_price is emitted by format_product() but rendered
	 *           as "Varies" on variable parents by the grid's VariesRenderer. Adds
	 *           the product_type join. Applied LAST, so it also wraps the
	 *           key_asc / key_desc / blank overrides below.
	 *  - default Optional string substituted for a MISSING or NULL meta row before
	 *           the type rules run (COALESCE), for meta whose reader returns a
	 *           default when the row is absent — `_manage_stock` and `_backorders`
	 *           read as 'no', so a product that never had the row ranks with the
	 *           explicit 'no' rows instead of in the blank bucket; Pro passes an
	 *           ACF field's `default_value` the same way.
	 *  - key_asc / key_desc / blank
	 *           Full overrides (closure( \wpdb ): string each); only regular_price
	 *           uses them, to keep WC core's min/max asymmetry and `_price` probe.
	 *           That probe is the ONE correlated subquery this table emits into
	 *           ORDER BY: "has a price" cannot be read from a single meta row
	 *           (variable parents carry one `_price` row per child) nor from the
	 *           lookup (an empty `_price` coerces to 0.0000, never NULL).
	 *  - child  How a VARIATION row's displayed value on this column is derived
	 *           (#247). Feeds BOTH the parent aggregate below and the ordering of
	 *           variations under their parent — per-row form
	 *           child_sort_expressions(), aggregate form
	 *           child_aggregate_expressions(): the same displayed-value
	 *           semantics, each called directly by its consumer.
	 *             'same'         — the spec's own expressions evaluated on the
	 *                              variation row (post / lookup / meta / expr).
	 *             'none'         — the grid shows nothing for variations on this
	 *                              column: children order by ID in the sort
	 *                              direction, no query, no aggregate.
	 *             'display_name' — ranked on the formatted `name`
	 *                              (variation_display_name(): parent title +
	 *                              attribute labels, NOT the stored post_title)
	 *                              by a literal-list query under the
	 *                              `post_title` collation the parent rows sort
	 *                              by (order_formatted_children()).
	 *             [ 'inherit' => 'parent_meta', 'meta' => '_weight' ]
	 *                            — own meta unless it formats empty() through
	 *                              wc_format_decimal() (sql_formats_empty()),
	 *                              then the parent's (WC's view-context getters
	 *                              for weight / dimensions).
	 *             [ 'inherit' => 'managed_stock', 'meta' => '_stock' | '_backorders',
	 *               'type' => 'stock_qty' | 'string' ]
	 *                            — the parent's value while the child does not
	 *                              manage stock and the parent does (WC's
	 *                              get_stock_quantity() / get_backorders()).
	 *           Parent-side reads use sql_join_first_meta() on c.post_parent —
	 *           never a plain postmeta join: a duplicate parent row would
	 *           multiply the child rows and hand one child two ranks. A spec
	 *           WITHOUT `child` (third-party) keeps parent-only ranking and WC's
	 *           child order — its closures may hard-code the posts table.
	 *           Closures receive `( $wpdb, $ctx )`; see sort_ctx_join_args().
	 *  - aggregate
	 *           bool, default true whenever `child` is 'same' or an inherit array
	 *           (never for 'none' / 'display_name'). A VARIABLE parent then ranks
	 *           by the family extreme: MIN (asc) / MAX (desc) over its own
	 *           non-blank value and its variations' non-blank displayed values;
	 *           blank only when the whole family is blank. Gated on the product
	 *           type so leftover variation posts under a converted simple product
	 *           contribute nothing. Aggregates over every publish/private child,
	 *           not the filter-narrowed set (accepted approximation).
	 *
	 * Blank rows sort LAST in both directions, mirroring the grid's client-side
	 * comparator, and posts.ID is always the final tiebreaker so pagination is
	 * deterministic on ties.
	 *
	 * Cost model of the 'meta' / term joins: sql_join_first_meta() and
	 * sql_join_first_term() are grouped derived tables materialised over EVERY row
	 * of that meta key / taxonomy, and MySQL does not push the outer WHERE into
	 * them (the join predicate is `ON post_id = posts.ID`, not a WHERE constant).
	 * Measured 2–3× faster than a plain LEFT JOIN or a correlated subquery for the
	 * unfiltered catalogue at 20k products; a heavily FILTERED page still pays that
	 * fixed per-key grouping cost (~1 row per product plus variations) before the
	 * outer filter applies. Accepted: the shape also guarantees one row per
	 * product, so a duplicate meta row can neither multiply the row nor change the
	 * total, which the plain join cannot.
	 *
	 * Entries added through the `wcabe_g2_sort_specs` filter are validated by
	 * validate_sort_spec() and DROPPED (with _doing_it_wrong()) when malformed:
	 * `post` / `lookup` keys must be bare SQL identifiers — they are interpolated
	 * into ORDER BY as column names — and every closure slot must be callable.
	 *
	 * Deliberately NOT memoised: it is an array literal plus one option read
	 * (is_cogs_enabled()), and the REST schema builds it once per request; a
	 * static cache would go stale when COGS is toggled or the extension filter
	 * is installed within one PHP process (tests).
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function get_sort_specs(): array {
		$specs = [
			// wp_posts columns.
			// id / slug / status: variations carry them (child 'same') but a family
			// extreme over ids or slugs is meaningless, so no aggregate. id children
			// rank by ID in PHP, no query (spec_ranks_children_by_id()). name: the
			// grid shows variation_display_name(), not the stored post_title (WC may
			// omit the attributes from it), so children are ranked in PHP on the
			// formatted name. The two dates are parent-only in format_variation().
			'id'                 => [ 'kind' => 'post', 'key' => 'ID', 'type' => 'numeric_native', 'child' => 'same', 'aggregate' => false ],
			// menu_order: a variation's menu_order is its position WITHIN the parent,
			// so a family extreme would be meaningless — children are ordered, the
			// parent ranks by its own value.
			'menu_order'         => [ 'kind' => 'post', 'key' => 'menu_order', 'type' => 'numeric_native', 'child' => 'same', 'aggregate' => false ],
			'name'               => [ 'kind' => 'post', 'key' => 'post_title', 'type' => 'string', 'child' => 'display_name' ],
			'slug'               => [ 'kind' => 'post', 'key' => 'post_name', 'type' => 'string', 'child' => 'same', 'aggregate' => false ],
			'status'             => [ 'kind' => 'post', 'key' => 'post_status', 'type' => 'string', 'child' => 'same', 'aggregate' => false ],
			'date_created'       => [ 'kind' => 'post', 'key' => 'post_date', 'type' => 'string', 'child' => 'none' ],
			'date_modified'      => [ 'kind' => 'post', 'key' => 'post_modified', 'type' => 'string', 'child' => 'none' ],

			// wc_product_meta_lookup columns (one row per product, PK product_id).
			// `sku` is varchar NULL default '' populated from raw _sku, so '' and NULL
			// are both SKU-less; lexical ordering under the table collation (typically
			// *_ci) puts letters above digits on a descending sort — Woo-native (#189).
			'sku'                => [ 'kind' => 'lookup', 'key' => 'sku', 'type' => 'string', 'child' => 'same' ],
			// global_unique_id (GTIN, #250): varchar NULL default '', written from the
			// product's own _global_unique_id (variations never inherit it). Same
			// shape as sku, aggregate included: GTINs usually sit on the variations,
			// so a variable parent without its own ranks by its family's extreme
			// instead of sinking to the blanks.
			'global_unique_id'   => [ 'kind' => 'lookup', 'key' => 'global_unique_id', 'type' => 'string', 'child' => 'same' ],
			// stock_quantity is NULL when stock is not managed — blank, matching the
			// "Varies"/empty cell. virtual/downloadable are tinyint 0/1.
			// stock_quantity: a variation row DISPLAYS the parent's quantity while it
			// inherits stock management (WC_Product_Variation::get_stock_quantity(),
			// view context) — the lookup row holds only its own _stock, so the child
			// branch reads postmeta with the inheritance rule instead.
			'stock_quantity'     => [ 'kind' => 'lookup', 'key' => 'stock_quantity', 'type' => 'numeric_native', 'child' => [ 'inherit' => 'managed_stock', 'meta' => '_stock', 'type' => 'stock_qty' ] ],
			'stock_status'       => [ 'kind' => 'lookup', 'key' => 'stock_status', 'type' => 'string', 'child' => 'same' ],
			// virtual / downloadable: WooCommerce ignores a variable parent's own flag
			// (always unchecked, not editable), so the guard blanks it and a variable
			// parent ranks by its variations only (#247); one with no variations is
			// blank.
			'virtual'            => [ 'kind' => 'lookup', 'key' => 'virtual', 'type' => 'numeric_native', 'guard' => 'not_variable', 'child' => 'same' ],
			'downloadable'       => [ 'kind' => 'lookup', 'key' => 'downloadable', 'type' => 'numeric_native', 'guard' => 'not_variable', 'child' => 'same' ],
			// Price — mirrors WooCommerce core's order_by_price_{asc,desc}_post_clauses().
			// Ascending ranks a variable parent by its cheapest child (min_price),
			// descending by its most expensive (max_price). "Has a price" must be read
			// from postmeta, not the lookup: WC writes an EMPTY `_price` for an unpriced
			// product and the lookup's decimal columns coerce that to 0.0000, never
			// NULL. EXISTS is multi-row safe (variable parents carry one `_price` row
			// per child) and keeps a literal '0' price a real price.
			//
			// Children (#247): the same expressions on the variation's own lookup row
			// rank variations by their EFFECTIVE (sale-aware `_price`) price while
			// the cell shows the regular price — the one documented exception to
			// "children sort by what the grid displays", inherited from #184 and
			// deliberately not widened. No aggregate: min_price / max_price on the
			// parent row already ARE the children's extremes (WC syncs them).
			'regular_price'      => [
				'kind'      => 'lookup',
				'key'       => 'min_price',
				'type'      => 'numeric_native',
				'child'     => 'same',
				'aggregate' => false,
				'key_asc'   => static fn( \wpdb $wpdb ): string => self::SORT_LOOKUP_ALIAS . '.min_price',
				'key_desc'  => static fn( \wpdb $wpdb ): string => self::SORT_LOOKUP_ALIAS . '.max_price',
				// The probe is pinned to the post_id key where it exists: under stale
				// statistics MySQL moved it to meta_key and a page took ~190s (#249).
				'blank'     => static function ( \wpdb $wpdb, array $ctx = [] ): string {
					[ $on ] = self::sort_ctx_join_args( $wpdb, $ctx );
					$hint   = self::postmeta_post_id_index_hint();
					return "NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} wcabe_price_probe{$hint}"
						. " WHERE wcabe_price_probe.post_id = {$on}"
						. " AND wcabe_price_probe.meta_key = '_price'"
						. " AND wcabe_price_probe.meta_value <> '' )";
				},
			],

			// postmeta strings holding numbers.
			// sale_price: format_product() emits the raw value, but the grid renders
			// "Varies" on variable parents (VariesRenderer), which hold no meaningful
			// _sale_price of their own (a stale one can survive a type change), so
			// they sort as blank rather than by that stale value.
			// The variable parent then ranks by its children's sale prices (#247).
			'sale_price'         => [ 'kind' => 'meta', 'key' => '_sale_price', 'type' => 'numeric_text', 'guard' => 'not_variable', 'child' => 'same' ],
			// Weight / dimensions: a variation DISPLAYS the parent's value while its
			// own, as wc_format_decimal() reads it, is empty() — see
			// sql_formats_empty() (WC_Product_Variation::get_weight()).
			'weight'             => [ 'kind' => 'meta', 'key' => '_weight', 'type' => 'numeric_text', 'child' => [ 'inherit' => 'parent_meta', 'meta' => '_weight' ] ],
			'length'             => [ 'kind' => 'meta', 'key' => '_length', 'type' => 'numeric_text', 'child' => [ 'inherit' => 'parent_meta', 'meta' => '_length' ] ],
			'width'              => [ 'kind' => 'meta', 'key' => '_width', 'type' => 'numeric_text', 'child' => [ 'inherit' => 'parent_meta', 'meta' => '_width' ] ],
			'height'             => [ 'kind' => 'meta', 'key' => '_height', 'type' => 'numeric_text', 'child' => [ 'inherit' => 'parent_meta', 'meta' => '_height' ] ],
			// Sale dates are stored as UNIX timestamps; format_product() blanks them
			// on variable parents, so the guard does the same.
			'date_on_sale_from'  => [ 'kind' => 'meta', 'key' => '_sale_price_dates_from', 'type' => 'numeric_text', 'guard' => 'not_variable', 'child' => 'same' ],
			'date_on_sale_to'    => [ 'kind' => 'meta', 'key' => '_sale_price_dates_to', 'type' => 'numeric_text', 'guard' => 'not_variable', 'child' => 'same' ],

			// postmeta strings. Both read as 'no' when the row is missing (WC's
			// getters default; format_product() renders an unchecked box / "Do not
			// allow"), so a meta-less product ranks with the explicit 'no' rows.
			// backorders: a variation DISPLAYS the parent's value while it inherits
			// stock management (get_backorders(), view context); manage_stock is
			// emitted in edit context — the variation's own flag.
			'backorders'         => [ 'kind' => 'meta', 'key' => '_backorders', 'type' => 'string', 'default' => 'no', 'child' => [ 'inherit' => 'managed_stock', 'meta' => '_backorders', 'type' => 'string' ] ],
			'manage_stock'       => [ 'kind' => 'meta', 'key' => '_manage_stock', 'type' => 'string', 'default' => 'no', 'child' => 'same' ],
			// External-only fields: format_product() emits '' on every other type.
			'button_text'        => [ 'kind' => 'meta', 'key' => '_button_text', 'type' => 'string', 'guard' => 'external', 'child' => 'none' ],
			'product_url'        => [ 'kind' => 'meta', 'key' => '_product_url', 'type' => 'string', 'guard' => 'external', 'child' => 'none' ],

			// Taxonomy-backed and derived columns.
			'type'               => [
				'kind'  => 'expr',
				'joins' => static fn( \wpdb $wpdb ): string => self::sql_join_product_type( $wpdb ),
				'key'   => static fn( \wpdb $wpdb ): string => self::sql_product_type_expr(),
				'type'  => 'string',
				'child' => 'none',
			],
			// Sorted by the class NAME the grid displays, not the stored slug.
			// A variation's OWN class ('' = same as parent renders blank — #247
			// ranks the inheriting child as blank, as the cell shows).
			'shipping_class'     => [
				'kind'  => 'expr',
				'joins' => static function ( \wpdb $wpdb, array $ctx = [] ): string {
					[ $on, $ids ] = self::sort_ctx_join_args( $wpdb, $ctx );
					return self::sql_join_first_term( $wpdb, 'product_shipping_class', 'wcabe_sort_ship', $on, $ids );
				},
				'key'   => static fn( \wpdb $wpdb ): string => 'wcabe_sort_ship.name',
				'type'  => 'string',
				'child' => 'same',
			],
			// Tax status (#392), as get_tax_status() reads it: WooCommerce lowercases
			// the stored value and reads a missing, empty or unknown one as
			// 'taxable', so every product has a value and none ranks blank.
			// Variations show none of their own (format_variation() omits it).
			'product_tax_status' => [
				'kind'  => 'expr',
				'joins' => static function ( \wpdb $wpdb, array $ctx = [] ): string {
					[ $on, $ids ] = self::sort_ctx_join_args( $wpdb, $ctx );
					return self::sql_join_first_meta( $wpdb, '_tax_status', 'wcabe_sort_taxstatus', $on, $ids );
				},
				'key'   => static fn( \wpdb $wpdb ): string => self::sql_tax_status_value( 'wcabe_sort_taxstatus.meta_value' ),
				'type'  => 'string',
				'child' => 'none',
			],
			// Tax class (#392), ranked by the label the grid shows: the class name,
			// Standard for '' (a value, never blank on a product), and on a
			// variation "Same as parent" — no _tax_class row, or 'parent' — ranks
			// blank, as an inheriting shipping class does (#247). See
			// sql_tax_class_sort_key().
			'product_tax_class'  => [
				'kind'  => 'expr',
				'joins' => static function ( \wpdb $wpdb, array $ctx = [] ): string {
					[ $on, $ids ] = self::sort_ctx_join_args( $wpdb, $ctx );
					return self::sql_join_first_meta( $wpdb, '_tax_class', 'wcabe_sort_taxclass', $on, $ids );
				},
				'key'   => static fn( \wpdb $wpdb, array $ctx = [] ): string => self::sql_tax_class_sort_key( 'wcabe_sort_taxclass.meta_value', self::sort_ctx_is_child( $ctx ) ),
				'blank' => static fn( \wpdb $wpdb, array $ctx = [] ): string => self::sort_ctx_is_child( $ctx )
					? self::sql_tax_class_inherits( 'wcabe_sort_taxclass.meta_value' )
					: '( 1 = 0 )',
				'type'  => 'string',
				'child' => 'same',
			],
			// 0/1 flag; a product with no visibility term at all is simply not featured.
			'featured'           => [
				'kind'  => 'expr',
				'joins' => static fn( \wpdb $wpdb ): string => self::sql_join_visibility_flags( $wpdb ),
				'key'   => static fn( \wpdb $wpdb ): string => 'COALESCE( wcabe_sort_vis.featured, 0 )',
				'type'  => 'numeric_native',
				'child' => 'none',
			],
			// WC encodes visibility as two exclusion terms: both → hidden,
			// exclude-from-search only → catalog, exclude-from-catalog only → search.
			'catalog_visibility' => [
				'kind'  => 'expr',
				'joins' => static fn( \wpdb $wpdb ): string => self::sql_join_visibility_flags( $wpdb ),
				'key'   => static fn( \wpdb $wpdb ): string => "( CASE WHEN wcabe_sort_vis.ex_catalog = 1 AND wcabe_sort_vis.ex_search = 1 THEN 'hidden'"
					. " WHEN wcabe_sort_vis.ex_catalog = 1 THEN 'search'"
					. " WHEN wcabe_sort_vis.ex_search = 1 THEN 'catalog'"
					. " ELSE 'visible' END )",
				'type'  => 'string',
				'child' => 'none',
			],
			// Featured image upload date: the attachment's post_date. The post_type
			// gate mirrors Product_Helper::get_image_upload_date(), so a stale
			// _thumbnail_id (deleted attachment, non-attachment post) is blank here
			// exactly as it renders blank there.
			'image_date'         => [
				'kind'  => 'expr',
				'joins' => static function ( \wpdb $wpdb, array $ctx = [] ): string {
					[ $on, $ids ] = self::sort_ctx_join_args( $wpdb, $ctx );
					return self::sql_join_first_meta( $wpdb, '_thumbnail_id', 'wcabe_sort_img_meta', $on, $ids )
						. " LEFT JOIN {$wpdb->posts} wcabe_sort_img ON ( wcabe_sort_img.ID = CAST( wcabe_sort_img_meta.meta_value AS UNSIGNED ) AND wcabe_sort_img.post_type = 'attachment' ) ";
				},
				'key'   => static fn( \wpdb $wpdb ): string => 'wcabe_sort_img.post_date',
				'type'  => 'string',
				'child' => 'same',
			],
		];

		// Cost of Goods only exists while WC's feature is on: the grid does not
		// render the column otherwise, and the REST enum rejects the key.
		if ( Product_Helper::is_cogs_enabled() ) {
			$specs['cogs_value'] = [ 'kind' => 'meta', 'key' => '_cogs_total_value', 'type' => 'numeric_text', 'child' => 'same' ];
		}

		/**
		 * Filter the server-sort spec table. Extensions add entries for the
		 * columns they contribute (same shape as the built-in entries); the key
		 * becomes an accepted REST `orderby` value.
		 *
		 * @param array<string, array<string, mixed>> $specs
		 */
		$specs = apply_filters( 'wcabe_g2_sort_specs', $specs );

		foreach ( $specs as $id => $spec ) {
			$problem = is_array( $spec ) ? self::validate_sort_spec( $spec ) : 'entry is not an array';
			if ( null !== $problem ) {
				_doing_it_wrong(
					__METHOD__,
					esc_html( sprintf( 'Sort spec "%s" dropped: %s.', (string) $id, $problem ) ),
					'1.0.0'
				);
				unset( $specs[ $id ] );
			}
		}

		return $specs;
	}

	private const SORT_KINDS         = [ 'post', 'lookup', 'meta', 'expr' ];
	private const SORT_TYPES         = [ 'numeric_text', 'numeric_double', 'numeric_native', 'string' ];
	private const SORT_GUARDS        = [ 'not_variable', 'external' ];
	private const SORT_CHILD_MODES   = [ 'same', 'none', 'display_name' ];
	private const SORT_CHILD_INHERIT = [ 'parent_meta', 'managed_stock' ];
	private const SORT_CHILD_TYPES   = [ 'stock_qty', 'string' ];

	/**
	 * The `numeric_double` number grammar — DECIMAL_NUMBER in
	 * assets/src/types/sort-comparators.ts, the client comparator's: decimal or
	 * scientific notation, whole string, no hex / binary / octal literals. Held
	 * as the bare pattern; the SQL side passes it through esc_sql() because a
	 * MySQL string literal consumes the backslash in `\.` (leaving a
	 * match-anything dot).
	 */
	private const SORT_NUMBER_REGEXP = '^[+-]?([0-9]+(\.[0-9]*)?|\.[0-9]+)([eE][+-]?[0-9]+)?$';

	/**
	 * Largest finite IEEE double. MySQL clamps an out-of-range literal to ±DBL_MAX
	 * (with a truncation warning) where JS yields Infinity, so a bound at DBL_MAX
	 * classifies overflow the way Number.isFinite() does.
	 */
	private const SORT_DBL_MAX = '1.7976931348623157E308';

	/**
	 * Shape check for one sort-spec entry — the seam between the public filter and
	 * build_sort_clauses(), which interpolates `key` into SQL for the `post` and
	 * `lookup` kinds and calls the closure slots unguarded. A filter callback that
	 * derives a spec from configuration (a user-typed meta key, say) must never be
	 * able to reach ORDER BY with anything but a column identifier.
	 *
	 * @param array<string, mixed> $spec
	 * @return string|null Human-readable problem, or null when the spec is valid.
	 */
	private static function validate_sort_spec( array $spec ): ?string {
		$kind = $spec['kind'] ?? null;
		if ( ! in_array( $kind, self::SORT_KINDS, true ) ) {
			return 'kind must be one of ' . implode( '|', self::SORT_KINDS );
		}
		if ( ! in_array( $spec['type'] ?? null, self::SORT_TYPES, true ) ) {
			return 'type must be one of ' . implode( '|', self::SORT_TYPES );
		}
		if ( 'expr' === $kind ) {
			if ( ! is_callable( $spec['key'] ?? null ) ) {
				return 'expr key must be callable';
			}
			if ( isset( $spec['joins'] ) && ! is_callable( $spec['joins'] ) ) {
				return 'expr joins must be callable';
			}
		} else {
			$key = $spec['key'] ?? null;
			if ( ! is_string( $key ) || '' === $key ) {
				return 'key must be a non-empty string';
			}
			if ( 'meta' !== $kind && ! preg_match( '/^[A-Za-z_][A-Za-z0-9_]*$/', $key ) ) {
				return "{$kind} key must be a bare column identifier";
			}
		}
		if ( isset( $spec['guard'] ) && ! in_array( $spec['guard'], self::SORT_GUARDS, true ) ) {
			return 'guard must be one of ' . implode( '|', self::SORT_GUARDS );
		}
		if ( isset( $spec['default'] ) && ! is_string( $spec['default'] ) ) {
			return 'default must be a string';
		}
		foreach ( [ 'key_asc', 'key_desc', 'blank' ] as $slot ) {
			if ( isset( $spec[ $slot ] ) && ! is_callable( $spec[ $slot ] ) ) {
				return "{$slot} must be callable";
			}
		}
		if ( array_key_exists( 'child', $spec ) ) {
			$child = $spec['child'];
			if ( is_string( $child ) ) {
				if ( ! in_array( $child, self::SORT_CHILD_MODES, true ) ) {
					return 'child must be one of ' . implode( '|', self::SORT_CHILD_MODES ) . ' or an inherit array';
				}
			} elseif ( is_array( $child ) ) {
				if ( ! in_array( $child['inherit'] ?? null, self::SORT_CHILD_INHERIT, true ) ) {
					return 'child inherit must be one of ' . implode( '|', self::SORT_CHILD_INHERIT );
				}
				if ( ! is_string( $child['meta'] ?? null ) || '' === $child['meta'] ) {
					return 'child meta must be a non-empty string';
				}
				if ( 'managed_stock' === $child['inherit'] && ! in_array( $child['type'] ?? null, self::SORT_CHILD_TYPES, true ) ) {
					return 'child type must be one of ' . implode( '|', self::SORT_CHILD_TYPES );
				}
			} else {
				return 'child must be a string mode or an inherit array';
			}
		}
		if ( array_key_exists( 'aggregate', $spec ) ) {
			if ( ! is_bool( $spec['aggregate'] ) ) {
				return 'aggregate must be a bool';
			}
			if ( $spec['aggregate'] && ! self::spec_orders_children_in_sql( $spec ) ) {
				return "aggregate requires child 'same' or an inherit array";
			}
		}
		return null;
	}

	/**
	 * Whether a spec's variation rows are ranked by SQL (child 'same' or an
	 * inherit array) — the precondition for the parent aggregate and for
	 * order_children_by_sql(). 'none' and 'display_name' are ranked in PHP.
	 */
	private static function spec_orders_children_in_sql( array $spec ): bool {
		$child = $spec['child'] ?? null;
		return 'same' === $child || is_array( $child );
	}

	/**
	 * Whether a spec ranks a variation row by nothing but its own ID (the `id`
	 * column: post kind keyed on `ID`, no overrides). Such children are ordered
	 * in PHP — the id lists are already in hand — instead of by a query whose
	 * only effect would be ORDER BY c.ID (#247). Derived from the spec shape,
	 * not the column id, so a filter that reshapes `id` is never mis-routed.
	 */
	private static function spec_ranks_children_by_id( array $spec ): bool {
		return 'same' === ( $spec['child'] ?? null )
			&& 'post' === ( $spec['kind'] ?? null )
			&& 'ID' === ( $spec['key'] ?? null )
			&& ! isset( $spec['key_asc'] )
			&& ! isset( $spec['key_desc'] )
			&& ! isset( $spec['blank'] );
	}

	/**
	 * Whether the parent row ranks by the family extreme (#247).
	 */
	private static function spec_aggregates( array $spec ): bool {
		return ( $spec['aggregate'] ?? true ) && self::spec_orders_children_in_sql( $spec );
	}

	/**
	 * Whether the family-extreme table `wcabe_sort_child` for this spec nests a
	 * grouped derived table (#399): a child key read through sql_join_first_meta(),
	 * sql_join_first_term() or a spec-declared grouped join. That nesting is what
	 * MariaDB's split materialization rebuilds on every refill. A child read from
	 * the lookup table (SKU, GTIN, Stock status, Virtual, Downloadable) nests none,
	 * and its lateral plan stays cheap.
	 */
	private static function spec_nests_grouped_child( array $spec, bool $asc ): bool {
		if ( ! self::spec_aggregates( $spec ) ) {
			return false;
		}
		$joins = self::child_aggregate_expressions( $spec, $asc )['joins'];
		return 1 === preg_match( '/\bGROUP\s+BY\b/i', implode( ' ', $joins ) );
	}

	/**
	 * WC's wc_string_to_bool() truthy set as a SQL predicate over a `_manage_stock`
	 * meta column: strtolower(), then byte-exact 'yes' / 'true' / '1'; a missing
	 * row reads as 'no'. WC itself only ever writes 'yes', but a third-party
	 * writer storing '1' / 'true' must resolve the same way everywhere this is
	 * consulted (the variation pre-filter, #218; child sort inheritance, #247).
	 *
	 * @param string $col   SQL column expression.
	 * @param bool   $exact Byte-exact (CAST AS BINARY) comparison; false keeps the
	 *                      collation-dependent form the surface-mode EXISTS relies on.
	 */
	private static function sql_manages_stock( string $col, bool $exact ): string {
		return $exact
			? "( CAST( LOWER( COALESCE( {$col}, 'no' ) ) AS BINARY ) IN ( 'yes', '1', 'true' ) )"
			: "( COALESCE( {$col}, 'no' ) IN ( 'yes', '1', 'true' ) )";
	}

	/**
	 * Whether a raw weight / dimension meta value reads as empty() once
	 * WooCommerce has formatted it — the condition under which a variation's
	 * view-context getter (get_weight() & co.) shows the PARENT's value (#247).
	 * WC reads the own value through set_weight() → wc_format_decimal():
	 * wc_clean(), then keep only [0-9.-] and drop every dot except a last one
	 * that still has a character after it. The result is empty() when it is ''
	 * (no digit, no '-', no surviving dot) or '0' (one '0' digit, nothing else
	 * from [0-9-], no surviving dot). REGEXP only — REGEXP_REPLACE needs MySQL 8.
	 *
	 * "A character after the last dot" is judged after wc_clean(), which
	 * collapses [\r\n\t ] runs and PHP-trim()s the value, so exactly space, \t,
	 * \n, \r and \v do not count, and \f too on PHP 8.6+, whose trim() strips it
	 * by default (#401). The class spells them out: MySQL's [:space:] also
	 * matches \f (before PHP 8.6, where WordPress keeps it) and (ICU) no-break
	 * space, which WordPress keeps. They are raw bytes inside a plain string literal — no backslash escape (MySQL 5.7's
	 * regex library reads none, and NO_BACKSLASH_ESCAPES would disable the
	 * string ones) and no CHAR(): a CHAR( … USING utf8mb4 ) carries the
	 * charset's default collation, and CONCAT()ed with a literal of another
	 * collation it becomes utf8mb4_bin with no coercibility, an illegal mix
	 * against the meta column. A lone literal is COERCIBLE, so the column's
	 * collation always wins.
	 *
	 * Not modelled — each changes only which way the inherit decision goes:
	 *  - %XX octets: wc_clean() deletes them first ('0%20' → '0', '%30' → ''
	 *    inherit in WC); here their digits count, so the child keeps its value.
	 *  - Markup: wc_clean() strips tags first; here the markup is ordinary text,
	 *    so [0-9.-] inside a tag counts ('<i class="a-1">0</i>') and markup after
	 *    the last dot keeps that dot alive ('0.<b></b>' formats to '0' and
	 *    inherits in WC; here the child keeps its value).
	 *  - A decimal separator other than '.' (the price setting or the PHP
	 *    locale's): WC turns it into '.' first; here it is an ordinary stripped
	 *    character. Under ',' the values '0,kg' and ',a' keep their own value
	 *    in WC ('0.' / '.') but inherit here.
	 *  - A trailing NUL byte: PHP's trim() drops it, the class cannot carry it
	 *    (MySQL 5.7 compiles the pattern as a C string), so '0.\0' keeps its own
	 *    value here and inherits in WC.
	 *
	 * @param string $col SQL column expression holding the raw meta value.
	 */
	private static function sql_formats_empty( string $col ): string {
		// PHP 8.6's trim() also strips a form feed: WooCommerce runs in this process, so follow it.
		$stripped          = PHP_VERSION_ID >= 80600 ? " \t\n\v\f\r" : " \t\n\v\r";
		$last_dot_survives = "'[.][^.]*[^.{$stripped}][^.]*\$'";
		return "( {$col} IS NULL OR ( ( NOT {$col} REGEXP '[0-9-]' OR {$col} REGEXP '^[^0-9-]*0[^0-9-]*\$' )"
			. " AND NOT {$col} REGEXP {$last_dot_survives} ) )";
	}

	/**
	 * The accepted REST `orderby` values: every sort-spec key, 'id' first.
	 *
	 * @return string[]
	 */
	public static function get_sortable_columns(): array {
		return array_values( array_unique( array_merge( [ 'id' ], array_keys( self::get_sort_specs() ) ) ) );
	}

	/**
	 * Scope a posts_join / posts_where / posts_clauses callback to the ONE WP_Query
	 * carrying `$token` under PRODUCTS_QUERY_VAR (see that constant). Every scoped
	 * callback get_products_wc_crud() registers goes through here, so the guard
	 * cannot be forgotten on the next one: the callbacks themselves stay guard-free
	 * and receive only the clause they modify.
	 *
	 * @param string   $token    The invoking get_products_wc_crud() call's token.
	 * @param callable $callback function( string|array $clause ): string|array
	 * @return callable( string|array, \WP_Query ): string|array
	 */
	private static function scoped_to( string $token, callable $callback ): callable {
		return static function ( $clause, \WP_Query $query ) use ( $token, $callback ) {
			if ( $query->get( self::PRODUCTS_QUERY_VAR ) !== $token ) {
				return $clause;
			}
			return $callback( $clause );
		};
	}

	/**
	 * Build the posts_clauses callback applying one sort spec.
	 *
	 * ORDER BY shape: `( <blank> ) ASC, <key> <dir>, posts.ID <dir>` — blank rows
	 * last in BOTH directions, then the key, then a tiebreaker that is never NULL
	 * (unlike lookup.product_id on a LEFT JOIN miss, which would let tied rows
	 * duplicate or vanish across page boundaries).
	 *
	 * Every non-post key is a plain column of a LEFT JOINed one-row-per-product
	 * source (lookup table, or a grouped derived table — see sql_join_first_meta),
	 * so the key expression is cheap to repeat in the blank test and
	 * `$clauses['fields']` stays untouched: projecting a SELECT alias would make
	 * WP_Query skip its query-result cache and its split-ID fast path (both keyed
	 * on `fields` being unmodified).
	 *
	 * Each join fragment is added only if its alias is not already in the JOIN
	 * clause (the visibility flags join is shared by two specs; a guard shares the
	 * product_type join with the `type` spec).
	 *
	 * The returned callback is NOT scoped to a query by itself — the caller wraps it
	 * with scoped_to() like every other posts_* callback in get_products_wc_crud().
	 *
	 * @param array<string, mixed> $spec One get_sort_specs() entry.
	 * @param bool                 $asc  Sort direction.
	 * @return callable( array ): array
	 */
	private static function build_sort_clauses( array $spec, bool $asc ): callable {
		return static function ( array $clauses ) use ( $spec, $asc ): array {
			global $wpdb;

			$dir = $asc ? 'ASC' : 'DESC';

			$own   = self::resolve_sort_expressions( $spec, $asc, [ 'row' => '', 'ids' => null, 'guard' => true ] );
			$key   = $own['key'];
			$blank = $own['blank'];
			$joins = $own['joins'];

			if ( self::spec_aggregates( $spec ) ) {
				// Family extreme (#247): a VARIABLE parent ranks by MIN (asc) / MAX
				// (desc) over its own non-blank value and its variations' non-blank
				// DISPLAYED values. The children are read through ONE grouped derived
				// table over every publish/private variation (≤ 1 row per parent, so
				// SQL_CALC_FOUND_ROWS cannot change), from the aggregate form of the
				// displayed-value expressions (child_aggregate_expressions()).
				$child = self::child_aggregate_expressions( $spec, $asc );

				// Gate on the parent's type: a variable→simple conversion can leave
				// published variation posts behind (see sql_is_variable_product()),
				// and a simple product must never rank by children it does not show.
				if ( ! isset( $joins[ self::SORT_TYPE_ALIAS ] ) ) {
					$joins[ self::SORT_TYPE_ALIAS ] = self::sql_join_product_type( $wpdb );
				}
				$is_variable = self::sql_product_type_expr() . ' IN ( ' . self::sql_quoted_list( self::get_variable_product_types() ) . ' )';

				// Keyed LITERALLY — first_join_alias() would pick the first inner
				// alias out of this text (e.g. `wcabe_sort_pm_d`) — and inserted AFTER
				// the own-row joins: the join de-dup below is a substring check, and
				// this fragment contains the outer aliases. Only the extreme this
				// direction ranks by is computed: every child row pays the key and
				// blank SQL once per aggregate (#228).
				$fn = $asc ? 'LEAST' : 'GREATEST';
				$joins['wcabe_sort_child'] = ' LEFT JOIN ( SELECT c.post_parent,'
					. ' ' . ( $asc ? 'MIN' : 'MAX' ) . "( CASE WHEN NOT ( {$child['blank']} ) THEN {$child['key']} END ) AS k"
					. " FROM {$wpdb->posts} c" . implode( '', $child['joins'] )
					. " WHERE c.post_type = 'product_variation' AND c.post_status IN ( 'publish', 'private' )"
					. " GROUP BY c.post_parent ) wcabe_sort_child ON ( wcabe_sort_child.post_parent = {$wpdb->posts}.ID ) ";

				$k      = "( CASE WHEN {$is_variable} THEN wcabe_sort_child.k END )";
				$own_nb = "( CASE WHEN NOT ( {$blank} ) THEN {$key} END )";
				// LEAST / GREATEST return NULL when either side is NULL, so the
				// COALESCE chain yields the extreme when both exist, the one present
				// otherwise, and NULL (blank) only when the whole family is blank.
				$key   = "COALESCE( {$fn}( {$own_nb}, {$k} ), {$own_nb}, {$k} )";
				$blank = "( {$own_nb} IS NULL AND {$k} IS NULL )";
			}

			foreach ( $joins as $join_alias => $fragment ) {
				// Exact-alias guard: other filters join the same tables under their own
				// aliases (`wcabe_sku_lookup`, `wcabe_ref_lookup`, `wcabe_img_meta`), so
				// the check is on OUR alias, never the bare table name.
				if ( false === strpos( (string) $clauses['join'], (string) $join_alias ) ) {
					$clauses['join'] .= $fragment;
				}
			}

			$clauses['orderby'] = " ( {$blank} ) ASC, {$key} {$dir}, {$wpdb->posts}.ID {$dir} ";

			return $clauses;
		};
	}

	/**
	 * One spec → the key / blank SQL and the JOINs they need, for the row named
	 * by `$ctx['row']` (the posts table when '', or a variation alias such as
	 * `c`). `$ctx['ids']` restricts the grouped derived tables to those ids so a
	 * chunk-scoped query never groups the whole catalogue; `$ctx['guard']` applies
	 * the display guards, which are only meaningful on the parent row.
	 *
	 * @param array<string, mixed> $spec
	 * @param array{row?: string, ids?: int[]|null, guard?: bool} $ctx
	 * @return array{key: string, blank: string, joins: array<string, string>}
	 */
	private static function resolve_sort_expressions( array $spec, bool $asc, array $ctx ): array {
		global $wpdb;

		$row = '' === (string) ( $ctx['row'] ?? '' ) ? $wpdb->posts : (string) $ctx['row'];
		[ $on, $ids ] = self::sort_ctx_join_args( $wpdb, $ctx );

		$alias = self::SORT_LOOKUP_ALIAS;
		$joins = [];

		switch ( $spec['kind'] ) {
			case 'post':
				$raw = "{$row}." . $spec['key'];
				break;
			case 'lookup':
				$joins[ $alias ] = " LEFT JOIN {$wpdb->prefix}wc_product_meta_lookup AS {$alias}"
					. " ON {$on} = {$alias}.product_id ";
				$raw = "{$alias}." . $spec['key'];
				break;
			case 'meta':
				$joins['wcabe_sort_pm'] = self::sql_join_first_meta( $wpdb, (string) $spec['key'], 'wcabe_sort_pm', $on, $ids );
				$raw = 'wcabe_sort_pm.meta_value';
				break;
			default:
				$raw = (string) call_user_func( $spec['key'], $wpdb, $ctx );
				if ( isset( $spec['joins'] ) ) {
					$fragment = (string) call_user_func( $spec['joins'], $wpdb, $ctx );
					// Keyed on the first alias in the fragment so a shared join
					// (visibility flags, product type) is added once.
					$joins[ self::first_join_alias( $fragment ) ] = $fragment;
				}
				break;
		}

		if ( isset( $spec['default'] ) ) {
			$raw = "COALESCE( {$raw}, '" . esc_sql( (string) $spec['default'] ) . "' )";
		}

		[ $key, $blank ] = self::sort_type_expressions( (string) $spec['type'], $raw );

		// Overrides FIRST, guard LAST: the guard wraps whatever key/blank the
		// spec ends up with, so a spec combining `guard` with `key_asc` /
		// `key_desc` / `blank` keeps the guard (the other order silently
		// dropped it — the override replaced the guarded key wholesale).
		$key_override = $asc ? ( $spec['key_asc'] ?? null ) : ( $spec['key_desc'] ?? null );
		if ( null !== $key_override ) {
			$key = (string) call_user_func( $key_override, $wpdb, $ctx );
		}
		if ( isset( $spec['blank'] ) ) {
			$blank = (string) call_user_func( $spec['blank'], $wpdb, $ctx );
		}

		if ( ! empty( $ctx['guard'] ) && ! empty( $spec['guard'] ) ) {
			$joins[ self::SORT_TYPE_ALIAS ] = self::sql_join_product_type( $wpdb, $on, $ids );
			$type_expr = self::sql_product_type_expr();
			$guard     = ( 'external' === $spec['guard'] )
				? "{$type_expr} = 'external'"
				: "{$type_expr} NOT IN ( " . self::sql_quoted_list( self::get_variable_product_types() ) . ' )';
			$key   = "( CASE WHEN {$guard} THEN {$key} ELSE NULL END )";
			$blank = "( NOT ( {$guard} ) OR {$blank} )";
		}

		return [
			'key'   => $key,
			'blank' => $blank,
			'joins' => $joins,
		];
	}

	/**
	 * The key / blank pair for a raw SQL value under one of the spec `type`s.
	 *
	 * @return array{0: string, 1: string} [ key, blank ]
	 */
	private static function sort_type_expressions( string $type, string $raw ): array {
		switch ( $type ) {
			case 'numeric_text':
				return [ "CAST( NULLIF( TRIM( {$raw} ), '' ) AS DECIMAL(24,8) )", "NULLIF( TRIM( {$raw} ), '' ) IS NULL" ];
			case 'numeric_double':
				$is_num = "( TRIM( {$raw} ) REGEXP '" . esc_sql( self::SORT_NUMBER_REGEXP ) . "' )";
				// `+ 0E0` coerces the string to DOUBLE on every MySQL / MariaDB WordPress
				// supports (CAST( … AS DOUBLE ) needs MySQL 8.0.17). CASE short-circuits, so
				// only strings the grammar accepted reach the coercion.
				$d      = "( TRIM( {$raw} ) + 0E0 )";
				$finite = "( ABS( {$d} ) < " . self::SORT_DBL_MAX . ' )';
				$is_val = "( {$is_num} AND {$finite} )";
				// COALESCE is load-bearing: a missing row makes `raw` NULL, `NULL REGEXP …`
				// is NULL, and a NULL blank predicate sorts FIRST under `( blank ) ASC`.
				return [ "( CASE WHEN {$is_val} THEN {$d} ELSE NULL END )", "( NOT COALESCE( {$is_val}, 0 ) )" ];
			case 'numeric_native':
				return [ $raw, "{$raw} IS NULL" ];
			default:
				return [ $raw, "COALESCE( {$raw}, '' ) = ''" ];
		}
	}

	/**
	 * The key / blank SQL for a VARIATION row (alias `c`) on one spec — what the
	 * grid DISPLAYS for that variation — plus the JOINs needed: the PER-ROW form,
	 * consumed by order_children_by_sql() (#247). The ids restrict the grouped
	 * derived tables to the chunk's children / real parents; null means
	 * unrestricted, as everywhere (sql_id_restriction()) — never "aggregate": the
	 * parent aggregate has its own entry point, child_aggregate_expressions().
	 * Precondition: spec_orders_children_in_sql().
	 *
	 * Parent-side values are read through sql_join_first_meta() on
	 * `c.post_parent` (lowest meta_id wins): WP does not enforce uniqueness on
	 * (post_id, meta_key), and a plain postmeta join on a duplicated parent row
	 * would multiply the child rows and hand one child two ranks.
	 *
	 * @param array<string, mixed> $spec
	 * @param int[]|null           $child_ids
	 * @param int[]|null           $parent_ids
	 * @return array{key: string, blank: string, joins: array<string, string>}
	 */
	private static function child_sort_expressions( array $spec, bool $asc, ?array $child_ids, ?array $parent_ids ): array {
		global $wpdb;

		if ( ! is_array( $spec['child'] ) ) {
			return self::resolve_sort_expressions( $spec, $asc, [ 'row' => 'c', 'ids' => $child_ids, 'guard' => false ] );
		}

		$child  = $spec['child'];
		$meta   = (string) $child['meta'];
		$joins  = [
			'wcabe_sort_chm' => self::sql_join_first_meta( $wpdb, $meta, 'wcabe_sort_chm', 'c.ID', $child_ids ),
			'wcabe_sort_par' => self::sql_join_first_meta( $wpdb, $meta, 'wcabe_sort_par', 'c.post_parent', $parent_ids ),
		];
		$own    = 'wcabe_sort_chm.meta_value';
		$parent = 'wcabe_sort_par.meta_value';

		if ( 'parent_meta' === $child['inherit'] ) {
			// WC_Product_Variation::get_weight() & co. (view context): the parent's
			// value whenever the own one, read through wc_format_decimal(), is
			// empty() — see sql_formats_empty().
			$eff = '( CASE WHEN ' . self::sql_formats_empty( $own ) . " THEN {$parent} ELSE {$own} END )";
			[ $key, $blank ] = self::sort_type_expressions( (string) $spec['type'], $eff );
			return [
				'key'   => $key,
				'blank' => $blank,
				'joins' => $joins,
			];
		}

		// managed_stock: the parent's value while the child does not manage stock
		// and the parent does (get_stock_quantity() / get_backorders(), view
		// context — "manages" is WC's wc_string_to_bool() set, see
		// sql_manages_stock()).
		$joins['wcabe_sort_chms'] = self::sql_join_first_meta( $wpdb, '_manage_stock', 'wcabe_sort_chms', 'c.ID', $child_ids );
		$joins['wcabe_sort_parms'] = self::sql_join_first_meta( $wpdb, '_manage_stock', 'wcabe_sort_parms', 'c.post_parent', $parent_ids );
		$inherits = '( NOT ' . self::sql_manages_stock( 'wcabe_sort_chms.meta_value', true )
			. ' AND ' . self::sql_manages_stock( 'wcabe_sort_parms.meta_value', true ) . ' )';

		if ( 'stock_qty' === $child['type'] ) {
			// Mirrors the stock-quantity filter rules: an own _stock row that is
			// missing or byte-empty is NULL (no quantity), an inherited parent row
			// that is missing or empty reads as 0 (WC's parent-data reader). The
			// cast makes '10' rank after '2'; a whitespace-only value casts to 0
			// exactly as wc_stock_amount() does.
			$own_qty    = "CASE WHEN {$own} IS NULL OR OCTET_LENGTH( {$own} ) = 0 THEN NULL ELSE {$own} END";
			$parent_qty = "CASE WHEN {$parent} IS NULL OR OCTET_LENGTH( {$parent} ) = 0 THEN '0' ELSE {$parent} END";
			$eff        = "( CASE WHEN {$inherits} THEN {$parent_qty} ELSE {$own_qty} END )";
			return [
				'key'   => "CAST( TRIM( {$eff} ) AS DECIMAL(24,8) )",
				'blank' => "{$eff} IS NULL",
				'joins' => $joins,
			];
		}

		// string (backorders): a missing OWN row ranks as the spec default ('no',
		// the getter's default); a missing PARENT row inherits '' exactly as WC's
		// parent-data reader supplies it; an explicitly stored '' survives either
		// branch (set_backorders() keeps it) and is blank — derived from the
		// effective value, never a constant.
		$default = esc_sql( (string) ( $spec['default'] ?? '' ) );
		$eff     = "( CASE WHEN {$inherits} THEN COALESCE( {$parent}, '' ) ELSE COALESCE( {$own}, '{$default}' ) END )";
		return [
			'key'   => $eff,
			'blank' => "( {$eff} = '' )",
			'joins' => $joins,
		];
	}

	/**
	 * The child expressions for the PARENT AGGREGATE (unrestricted, catalogue-wide
	 * derived table) — the one entry point build_sort_clauses() calls. Same
	 * displayed-value semantics as the per-row form in child_sort_expressions().
	 *
	 *  - child 'same':  the spec's own expressions on the variation row, exactly
	 *                   as the per-row form builds them, unrestricted.
	 *
	 * Inherit specs take a shape that needs NO parent-side join: an INHERITING
	 * child displays the parent's own value, and the parent's own value already
	 * participates in the family extreme (build_sort_clauses() folds `own_nb`
	 * in), so such a child contributes nothing new and is emitted as NULL.
	 * Measured at 20k products / 100k
	 * variations: the per-row form's four catalogue-wide groupings cost 1.6–2.0s
	 * per page against ~0.3s here.
	 *
	 *  - parent_meta:   own value unless it formats empty() (sql_formats_empty():
	 *                   inherits → NULL here) — the same predicate as the per-row
	 *                   form, with the same documented limits.
	 *  - managed_stock: "child manages" is read from the child's lookup row —
	 *                   WC_Product_Data_Store_CPT::get_data_for_lookup_table()
	 *                   writes stock_quantity only when `_manage_stock` is
	 *                   byte-exactly 'yes', NULL otherwise — so no `_manage_stock`
	 *                   grouping is needed. A non-managing child either inherits
	 *                   (the parent participates) or shows its own value, which
	 *                   WC_Product::validate_props() has cleared to '' / 'no' on
	 *                   any WC save (a non-managing PARENT's own backorders is that
	 *                   same 'no'). The VALUE is still the child's own meta row
	 *                   under the per-row empty rules — never the lookup number,
	 *                   which turns an empty `_stock` into 0. Exact for WC-saved
	 *                   data; a third-party `_manage_stock = '1'` child manages
	 *                   per-row but not here (accepted, documented in CLAUDE.md).
	 *
	 * @return array{key: string, blank: string, joins: array<string, string>}
	 */
	private static function child_aggregate_expressions( array $spec, bool $asc ): array {
		global $wpdb;

		if ( ! is_array( $spec['child'] ) ) {
			return self::resolve_sort_expressions( $spec, $asc, [ 'row' => 'c', 'ids' => null, 'guard' => false ] );
		}

		$child = $spec['child'];
		$meta  = (string) $child['meta'];

		if ( 'parent_meta' === $child['inherit'] ) {
			$own = 'wcabe_sort_chm.meta_value';
			$eff = '( CASE WHEN ' . self::sql_formats_empty( $own ) . " THEN NULL ELSE {$own} END )";
			[ $key, $blank ] = self::sort_type_expressions( (string) $spec['type'], $eff );
			return [
				'key'   => $key,
				'blank' => $blank,
				'joins' => [ 'wcabe_sort_chm' => self::sql_join_first_meta( $wpdb, $meta, 'wcabe_sort_chm', 'c.ID' ) ],
			];
		}

		$lookup = self::SORT_LOOKUP_ALIAS;
		$joins  = [
			$lookup          => " LEFT JOIN {$wpdb->prefix}wc_product_meta_lookup AS {$lookup} ON c.ID = {$lookup}.product_id ",
			'wcabe_sort_chm' => self::sql_join_first_meta( $wpdb, $meta, 'wcabe_sort_chm', 'c.ID' ),
		];
		// The lookup is the manage FLAG only. Its stock_quantity is
		// wc_stock_amount( _stock ) — an empty _stock becomes 0 there — so the
		// VALUE is read from the child's own meta row with the per-row form's
		// empty rule, or the two forms would disagree on a managing child with no
		// quantity (blank in the grid and in the ordering, 0 in the lookup).
		$manages = "{$lookup}.stock_quantity IS NOT NULL";
		$own     = 'wcabe_sort_chm.meta_value';

		if ( 'stock_qty' === $child['type'] ) {
			$eff = "( CASE WHEN {$manages} AND {$own} IS NOT NULL AND OCTET_LENGTH( {$own} ) > 0 THEN {$own} END )";
			return [
				'key'   => "CAST( TRIM( {$eff} ) AS DECIMAL(24,8) )",
				'blank' => "{$eff} IS NULL",
				'joins' => $joins,
			];
		}

		$default = esc_sql( (string) ( $spec['default'] ?? '' ) );
		$eff     = "( CASE WHEN {$manages} THEN COALESCE( {$own}, '{$default}' ) END )";
		return [
			'key'   => $eff,
			'blank' => "( {$eff} IS NULL OR {$eff} = '' )",
			'joins' => $joins,
		];
	}

	/**
	 * The first `wcabe_sort_*` alias named in a JOIN fragment — the key under
	 * which build_sort_clauses() de-duplicates shared joins.
	 */
	private static function first_join_alias( string $fragment ): string {
		return preg_match( '/\b(wcabe_sort_[a-z_]+)\b/', $fragment, $m ) ? $m[1] : md5( $fragment );
	}


	/**
	 * Parse an ID filter expression into individual IDs and ranges.
	 *
	 * Accepts comma-separated IDs and ranges. Examples:
	 * - "234"         → { ids: [234], ranges: [] }
	 * - "234,345"     → { ids: [234, 345], ranges: [] }
	 * - "450-576"     → { ids: [], ranges: [{start:450, end:576}] }
	 * - "234,450-576" → { ids: [234], ranges: [{start:450, end:576}] }
	 *
	 * @param string $expression Raw expression string.
	 * @return array{ ids: int[], ranges: array<array{start: int, end: int}> }
	 */
	private static function parse_id_expression( string $expression ): array {
		$ids    = [];
		$ranges = [];
		$parts  = array_map( 'trim', explode( ',', $expression ) );

		foreach ( $parts as $part ) {
			if ( '' === $part ) {
				continue;
			}

			if ( strpos( $part, '-' ) !== false ) {
				// Range: "450-576" (reversed ranges like "576-450" are auto-swapped).
				$range = explode( '-', $part, 2 );
				$start = absint( trim( $range[0] ) );
				$end   = absint( trim( $range[1] ) );
				if ( $start > $end ) {
					[ $start, $end ] = [ $end, $start ];
				}
				if ( $start > 0 && $end > 0 ) {
					$ranges[] = [ 'start' => $start, 'end' => $end ];
				}
			} else {
				$id = absint( $part );
				if ( $id > 0 ) {
					$ids[] = $id;
				}
			}
		}

		return [
			'ids'    => array_values( array_unique( $ids ) ),
			'ranges' => $ranges,
		];
	}

	/**
	 * Prime attachment post caches for variation images so
	 * wp_get_attachment_image_url() inside format_variation() doesn't
	 * trigger per-image DB queries.
	 *
	 * MUST be called after _prime_post_caches() has primed postmeta,
	 * because the get_post_meta() calls here read from that cache.
	 *
	 * @param array $variation_ids Variation post IDs whose image caches to prime.
	 */
	private function prime_variation_image_caches( array $variation_ids ): void {
		$image_ids = [];
		foreach ( $variation_ids as $vid ) {
			$img = get_post_meta( $vid, '_thumbnail_id', true );
			if ( $img ) {
				$image_ids[] = (int) $img;
			}
		}
		if ( ! empty( $image_ids ) ) {
			_prime_post_caches( array_unique( $image_ids ), false, false );
		}
	}

	/**
	 * Bounded comparison in the three shapes prepare() needs.
	 *
	 * $expr and $ph are always this class's own literals (a column / CAST / CASE
	 * expression and a placeholder token), never request data; the bound values go
	 * through prepare().
	 *
	 * @param \wpdb          $wpdb
	 * @param string         $expr SQL expression to bound.
	 * @param int|float|null $min  Lower bound, null when unbounded.
	 * @param int|float|null $max  Upper bound, null when unbounded.
	 * @param string         $ph   Placeholder token: '%d', '%f' or '%s'.
	 * @return string
	 */
	private static function sql_bound( \wpdb $wpdb, string $expr, $min, $max, string $ph ): string {
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $expr is a hardcoded column/CAST expression and $ph a hardcoded placeholder token (invisible to the sniff but expanded by prepare()); the bound values are passed through prepare().
		if ( null !== $min && null !== $max ) {
			return $wpdb->prepare( "( {$expr} BETWEEN {$ph} AND {$ph} )", $min, $max );
		}
		if ( null !== $min ) {
			return $wpdb->prepare( "( {$expr} >= {$ph} )", $min );
		}
		return $wpdb->prepare( "( {$expr} <= {$ph} )", $max );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
	}

	/**
	 * Prepared `( expr IN ( … ) )` over a non-empty list of string values.
	 *
	 * $expr is always this class's own literal; the values go through prepare(),
	 * one %s each.
	 *
	 * @param \wpdb    $wpdb
	 * @param string   $expr
	 * @param string[] $values Non-empty.
	 * @return string
	 */
	private static function sql_in( \wpdb $wpdb, string $expr, array $values ): string {
		$placeholders = implode( ', ', array_fill( 0, count( $values ), '%s' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $expr is a hardcoded column/CASE expression and $placeholders a chain of `%s` tokens (one per value), all expanded by prepare() via the spread.
		return $wpdb->prepare( "( {$expr} IN ( {$placeholders} ) )", ...$values );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
	}

	/**
	 * Candidate-mode numeric test: compare only values provably inside the CAST's
	 * safe range, and KEEP everything else for the PHP gate.
	 *
	 * CAST( x AS DECIMAL(12,2) ) silently clamps values outside ±9,999,999,999.99,
	 * so a stored stock of 10000000001 with the same filter minimum passes in PHP
	 * (which compares the float) but would be clamped below the minimum here — a
	 * child-row loss. Raising the precision only moves the boundary. So a value
	 * is compared only when it is a plain decimal with at most nine integer
	 * digits; anything else (huge, exponent form, whitespace, non-numeric) is
	 * never dropped by SQL and falls through to variation_matches_filters().
	 *
	 * @param \wpdb          $wpdb
	 * @param string         $expr SQL expression yielding the stored string.
	 * @param int|float|null $min
	 * @param int|float|null $max
	 * @return string
	 */
	private static function sql_decimal_range_or_keep( \wpdb $wpdb, string $expr, $min, $max ): string {
		return self::sql_range_or_keep( $wpdb, $expr, self::SQL_PLAIN_DECIMAL_REGEX, 'DECIMAL(12,2)', '%f', $min, $max );
	}

	/**
	 * The variation stock quantity range test over $expr (the reported quantity,
	 * already known non-NULL), for either child-predicate mode. Returns '' when no
	 * range test is safe, i.e. the caller keeps every child with a quantity.
	 *
	 * Neither mode may reject a child that variation_matches_filters() accepts.
	 * PHP compares wc_stock_amount( stored ), so the form depends on which
	 * `woocommerce_stock_amount` normaliser this request runs
	 * (stock_amount_normaliser()); non-plain values (huge, exponent form,
	 * whitespace, non-numeric) are always kept:
	 *
	 *   normaliser  surface (decides parents)           candidate (#218; bounds pre-widened ±1)
	 *   intval      integer part vs the EXACT bounds     DECIMAL(12,2) range-or-keep
	 *   floatval    DECIMAL(12,2) range-or-keep ±0.01    DECIMAL(12,2) range-or-keep
	 *   unknown     no range test                        no range test
	 *
	 * intval: SUBSTRING_INDEX( x, '.', 1 ) is intval()'s truncation toward zero
	 * on a plain decimal of at most six fraction digits ('9.9' → 9, '-0.5' → '-0'
	 * → 0; see SQL_INTVAL_EXACT_DECIMAL_REGEX for why longer fractions are kept),
	 * so WC-saved data surfaces exactly — no empty parent row, no hidden variation. floatval: the cast
	 * rounds to cents, at most 0.005 away from PHP's 6-place value, which the
	 * ±0.01 absorbs. unknown: a custom normaliser can move a value arbitrarily
	 * far (1000 → 10), so no finite widening is a superset; such sites may get
	 * empty parent rows but never lose a matching variation.
	 *
	 * @param \wpdb          $wpdb
	 * @param string         $expr      SQL expression yielding the stored string.
	 * @param int|float|null $min
	 * @param int|float|null $max
	 * @param bool           $candidate Candidate mode (bounds already widened).
	 * @return string
	 */
	private static function sql_stock_qty_bound( \wpdb $wpdb, string $expr, $min, $max, bool $candidate ): string {
		$normaliser = self::stock_amount_normaliser();

		if ( 'unknown' === $normaliser ) {
			return '';
		}

		if ( $candidate ) {
			return self::sql_decimal_range_or_keep( $wpdb, $expr, $min, $max );
		}

		if ( 'floatval' === $normaliser ) {
			return self::sql_decimal_range_or_keep(
				$wpdb,
				$expr,
				null === $min ? null : $min - 0.01,
				null === $max ? null : $max + 0.01
			);
		}

		$numeric = '( ' . $expr . ' REGEXP ' . self::SQL_INTVAL_EXACT_DECIMAL_REGEX . ' )';
		$bound   = self::sql_bound( $wpdb, "CAST( SUBSTRING_INDEX( {$expr}, '.', 1 ) AS SIGNED )", $min, $max, '%f' );
		return "( NOT {$numeric} OR {$bound} )";
	}

	/**
	 * Which normaliser wc_stock_amount() applies on this request: 'intval' (WC's
	 * default, the only callback), 'floatval' (the only callback, or none — then
	 * WC's NumberUtil::normalize() floatval()s the raw numeric string and rounds
	 * to 6 places), or 'unknown' for anything else. Read per call: a filter added
	 * mid-request must not leave a stale classification behind.
	 *
	 * @return string 'intval' | 'floatval' | 'unknown'
	 */
	private static function stock_amount_normaliser(): string {
		global $wp_filter;

		$hook = $wp_filter['woocommerce_stock_amount'] ?? null;
		if ( ! $hook instanceof \WP_Hook || ! $hook->has_filters() ) {
			return 'floatval';
		}

		$functions = [];
		foreach ( $hook->callbacks as $by_priority ) {
			foreach ( $by_priority as $callback ) {
				$functions[] = $callback['function'];
			}
		}

		if ( 1 === count( $functions ) && is_string( $functions[0] ) ) {
			$name = strtolower( ltrim( $functions[0], '\\' ) );
			if ( 'intval' === $name || 'floatval' === $name ) {
				return $name;
			}
		}

		return 'unknown';
	}

	/**
	 * Candidate-mode timestamp test: same range-or-keep idea for the sale-date
	 * meta, which WC stores as Unix timestamps. A legacy non-numeric value
	 * (pre-WC-3.0 `Y-m-d` strings) is parsed by PHP but CASTs to garbage here, so
	 * it is kept for the PHP gate rather than compared.
	 *
	 * @param \wpdb    $wpdb
	 * @param string   $expr
	 * @param int|null $min
	 * @param int|null $max
	 * @return string
	 */
	private static function sql_timestamp_range_or_keep( \wpdb $wpdb, string $expr, $min, $max ): string {
		return self::sql_range_or_keep( $wpdb, $expr, "'^[0-9]{1,10}$'", 'UNSIGNED', '%d', $min, $max );
	}

	/**
	 * Shared shape of the two range-or-keep tests: compare only when the stored
	 * string matches $regex, KEEP the row otherwise.
	 *
	 * Emitted as `( NOT numeric OR bound )`, which is the same truth table as
	 * `( ( numeric AND bound ) OR NOT numeric )` — including a NULL $expr, where
	 * both are NULL — but evaluates the REGEXP once per row instead of twice;
	 * MySQL does no common-subexpression elimination, and $expr can itself be a
	 * nested CASE (the stock-quantity inheritance cell).
	 *
	 * @param \wpdb          $wpdb
	 * @param string         $expr  SQL expression yielding the stored string.
	 * @param string         $regex Quoted SQL string literal for REGEXP.
	 * @param string         $cast  CAST target type.
	 * @param string         $ph    Placeholder token for the bounds.
	 * @param int|float|null $min
	 * @param int|float|null $max
	 * @return string
	 */
	private static function sql_range_or_keep( \wpdb $wpdb, string $expr, string $regex, string $cast, string $ph, $min, $max ): string {
		$numeric = "( {$expr} REGEXP {$regex} )";
		$bound   = self::sql_bound( $wpdb, "CAST( {$expr} AS {$cast} )", $min, $max, $ph );
		return "( NOT {$numeric} OR {$bound} )";
	}

	/**
	 * Whether a date filter bound is a real, zero-padded calendar day.
	 *
	 * REST sanitises the date params but does not validate their shape. PHP's
	 * variation_matches_filters() compares such strings LEXICALLY ('2026-05-10' <
	 * '2026-4-30' is true), while MySQL parses them as dates — so a malformed
	 * bound must never reach the candidate query, where SQL could be tighter than
	 * PHP. Each bound is validated on its own so an ordinary one-sided filter
	 * still narrows.
	 *
	 * @param string $date
	 * @return bool
	 */
	private static function is_canonical_date( string $date ): bool {
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m ) ) {
			return false;
		}
		return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
	}

	/**
	 * Child-side SQL predicates over a `c`-aliased wp_posts variation row.
	 *
	 * ONE builder feeds two consumers so their child predicates cannot drift:
	 *
	 *  - 'surface'   — the combined posts_where callback's EXISTS branch, which
	 *                  decides whether a variable PARENT surfaces through a child.
	 *                  Emits the fragments exactly as they have always been
	 *                  (collation-dependent comparisons, DECIMAL(10,2) casts), so
	 *                  parent selection, totals and empty-parent rows are
	 *                  unchanged by #218.
	 *  - 'candidate' — narrow_children_by_sql()'s standalone query, which decides
	 *                  which CHILDREN are worth hydrating. Every predicate here
	 *                  must be a SUPERSET of what variation_matches_filters()
	 *                  accepts (PHP stays the gate), so the comparisons are
	 *                  byte-exact (CAST AS BINARY after case folding — PHP uses
	 *                  strict in_array()/isset(), MySQL collations are case- and,
	 *                  under PAD SPACE, trailing-space-insensitive), empty checks
	 *                  use OCTET_LENGTH (NULLIF( col, '' ) is collation-bound),
	 *                  numeric/timestamp tests keep out-of-range strings for PHP,
	 *                  and the caller has already widened the bounds.
	 *
	 * The inheritance CASEs read the PARENT's _manage_stock / _backorders / _stock
	 * from `$spec['parent_ms_col']` / `$spec['parent_bk_col']` /
	 * `$spec['parent_stock_col']` when the caller supplies them — the surface caller
	 * passes its outer wcabe_ms_meta / wcabe_bk_meta / wcabe_stock_meta aliases,
	 * which the correlated EXISTS can reference directly, so the main
	 * query does not re-join the same parent rows once per child row scanned.
	 * When absent (the standalone candidate query has no outer row) the fragment
	 * joins them itself, keyed on c.post_parent — the variation's REAL parent,
	 * which is what variation_matches_filters() reads too.
	 *
	 * Inheritance mirrors WC_Product_Variation (#207):
	 *   manage_stock(child) = child manages OR parent manages ? yes : no
	 *   backorders(child)   = child does not manage AND parent manages ? parent : child
	 *   stock_qty(child)    = same branch rule; the inherited parent value passes
	 *                         through wc_stock_amount(), so a missing/empty parent
	 *                         _stock reads as 0, while an own empty _stock reads as
	 *                         null (never matches).
	 *
	 * Stock quantity, stock status and tax class are the three axes whose surface
	 * form is NOT the collation-bound one: they joined the surface EXISTS in #259,
	 * #273 and #394 (with no earlier parent selection to preserve), so all three are
	 * byte-exact in both modes. Tax class reads an inheriting child's class from the
	 * parent column `$spec['parent_tc_col']` in surface mode; its candidate form
	 * needs no parent and keeps every inheriting child for PHP. Stock quantity's
	 * range test is never tighter than PHP in either — see
	 * sql_stock_qty_bound() for the per-normaliser forms; stock status mirrors
	 * PHP's read of the stored row, WooCommerce's instock normalisation included
	 * (a view-context get_stock_status filter or a duplicate meta row is outside
	 * it, as on every other axis).
	 *
	 * @param array  $spec Predicate inputs — see resolve_variation_child_spec().
	 *                     Optional `parent_ms_col` / `parent_bk_col` /
	 *                     `parent_stock_col` / `parent_tc_col`: SQL column
	 *                     expressions for the parent's _manage_stock / _backorders /
	 *                     _stock / _tax_class already joined by the caller (surface
	 *                     mode only).
	 * @param string $mode 'surface' or 'candidate'.
	 * @return array{joins: string, parts: string[]}
	 */
	private function build_variation_child_predicates( array $spec, string $mode ): array {
		global $wpdb;

		$candidate = ( 'candidate' === $mode );
		$joins     = '';
		$parts     = [];

		$non_empty = static function ( string $col ) use ( $candidate ): string {
			return $candidate ? "OCTET_LENGTH( {$col} ) > 0" : "{$col} <> ''";
		};
		$exact     = static function ( string $expr ) use ( $candidate ): string {
			return $candidate ? "CAST( {$expr} AS BINARY )" : $expr;
		};
		// Truthy set mirrors wc_string_to_bool(): strtolower(), then byte-exact
		// 'yes' / 'true' / '1'. WC itself only ever writes 'yes', but a third-party
		// writer storing '1'/'true' must resolve the same way here or the parent
		// surfaces on a child the narrowing then drops.
		$manages   = static function ( string $col ) use ( $candidate ): string {
			return self::sql_manages_stock( $col, $candidate );
		};

		if ( ! empty( $spec['cogs'] ) ) {
			$col     = 'wcabe_child_cogs.meta_value';
			$joins  .= " INNER JOIN " . self::sql_postmeta_by_post_id( 'wcabe_child_cogs' ) . " ON ( wcabe_child_cogs.post_id = c.ID AND wcabe_child_cogs.meta_key = '_cogs_total_value' ) ";
			$bound   = $candidate
				? self::sql_decimal_range_or_keep( $wpdb, $col, $spec['cogs']['min'], $spec['cogs']['max'] )
				: self::sql_bound( $wpdb, "CAST( {$col} AS DECIMAL(10,2) )", $spec['cogs']['min'], $spec['cogs']['max'], '%f' );
			$parts[] = '( ' . $non_empty( $col ) . " AND {$bound} )";
		}

		if ( ! empty( $spec['menu'] ) ) {
			$parts[] = self::sql_bound( $wpdb, 'c.menu_order', $spec['menu']['min'], $spec['menu']['max'], '%d' );
		}

		if ( ! empty( $spec['image'] ) ) {
			// INNER joins: no own image, a stale _thumbnail_id, or one pointing at a
			// non-attachment means no row — the same "no match" PHP reaches through
			// Product_Helper::get_image_upload_date().
			$joins  .= " INNER JOIN " . self::sql_postmeta_by_post_id( 'wcabe_child_img_meta' ) . " ON ( wcabe_child_img_meta.post_id = c.ID AND wcabe_child_img_meta.meta_key = '_thumbnail_id' ) ";
			$joins  .= " INNER JOIN {$wpdb->posts} AS wcabe_child_img ON ( wcabe_child_img.ID = CAST( wcabe_child_img_meta.meta_value AS UNSIGNED ) AND wcabe_child_img.post_type = 'attachment' ) ";
			$parts[] = self::sql_bound( $wpdb, 'wcabe_child_img.post_date', $spec['image']['min'], $spec['image']['max'], '%s' );
		}

		foreach ( (array) ( $spec['sale'] ?? [] ) as $range ) {
			$col     = "{$range['child_alias']}.meta_value";
			$joins  .= " INNER JOIN " . self::sql_postmeta_by_post_id( $range['child_alias'] ) . " ON ( {$range['child_alias']}.post_id = c.ID AND {$range['child_alias']}.meta_key = '{$range['meta_key']}' ) ";
			$bound   = $candidate
				? self::sql_timestamp_range_or_keep( $wpdb, $col, $range['min'], $range['max'] )
				: self::sql_bound( $wpdb, "CAST( {$col} AS UNSIGNED )", $range['min'], $range['max'], '%d' );
			$parts[] = '( ' . $non_empty( $col ) . " AND {$bound} )";
		}

		$needs_manage_flags = ! empty( $spec['manage_stock'] ) || ! empty( $spec['backorders'] ) || ! empty( $spec['stock_qty'] );
		if ( $needs_manage_flags ) {
			// LEFT (not INNER) on both sides: a variation with no _manage_stock row
			// must still be examined, reading as 'no' — and a variation with no
			// _backorders / _stock row must still exist for the inheritance branch,
			// where the parent's value is used instead.
			$joins .= " LEFT JOIN " . self::sql_postmeta_by_post_id( 'wcabe_child_ms' ) . " ON ( wcabe_child_ms.post_id = c.ID AND wcabe_child_ms.meta_key = '_manage_stock' ) ";

			$parent_ms_col = $spec['parent_ms_col'] ?? null;
			if ( null === $parent_ms_col ) {
				$joins        .= " LEFT JOIN " . self::sql_postmeta_by_post_id( 'wcabe_child_pms' ) . " ON ( wcabe_child_pms.post_id = c.post_parent AND wcabe_child_pms.meta_key = '_manage_stock' ) ";
				$parent_ms_col = 'wcabe_child_pms.meta_value';
			}

			$child_manages  = $manages( 'wcabe_child_ms.meta_value' );
			$parent_manages = $manages( $parent_ms_col );
			$inherits       = "NOT {$child_manages} AND {$parent_manages}";

			if ( ! empty( $spec['manage_stock'] ) ) {
				// WC reports 'parent' (→ the parent's value, i.e. yes) for a
				// non-managing child under a managing parent.
				$parts[] = self::sql_in( $wpdb, $exact( "CASE WHEN {$child_manages} OR {$parent_manages} THEN 'yes' ELSE 'no' END" ), $spec['manage_stock'] );
			}

			if ( ! empty( $spec['backorders'] ) ) {
				$joins        .= " LEFT JOIN " . self::sql_postmeta_by_post_id( 'wcabe_child_bk' ) . " ON ( wcabe_child_bk.post_id = c.ID AND wcabe_child_bk.meta_key = '_backorders' ) ";
				$parent_bk_col = $spec['parent_bk_col'] ?? null;
				if ( null === $parent_bk_col ) {
					$joins        .= " LEFT JOIN " . self::sql_postmeta_by_post_id( 'wcabe_child_pbk' ) . " ON ( wcabe_child_pbk.post_id = c.post_parent AND wcabe_child_pbk.meta_key = '_backorders' ) ";
					$parent_bk_col = 'wcabe_child_pbk.meta_value';
				}
				$parts[] = self::sql_in( $wpdb, $exact( "CASE WHEN {$inherits} THEN {$parent_bk_col} ELSE wcabe_child_bk.meta_value END" ), $spec['backorders'] );
			}

			if ( ! empty( $spec['stock_qty'] ) ) {
				$joins .= " LEFT JOIN " . self::sql_postmeta_by_post_id( 'wcabe_child_stock' ) . " ON ( wcabe_child_stock.post_id = c.ID AND wcabe_child_stock.meta_key = '_stock' ) ";

				$parent_stock_col = $spec['parent_stock_col'] ?? null;
				if ( null === $parent_stock_col ) {
					$joins           .= " LEFT JOIN " . self::sql_postmeta_by_post_id( 'wcabe_child_pstock' ) . " ON ( wcabe_child_pstock.post_id = c.post_parent AND wcabe_child_pstock.meta_key = '_stock' ) ";
					$parent_stock_col = 'wcabe_child_pstock.meta_value';
				}

				// Byte-exact in BOTH modes, inheritance included: this predicate
				// decides parents only since #259 and has no earlier collation-bound
				// selection to preserve, and it must never be tighter than PHP.
				// Under PAD SPACE collations NULLIF( col, '' ) would turn an own
				// _stock of ' ' into NULL and drop the child, while PHP's '' !== ' '
				// keeps it and wc_stock_amount( ' ' ) yields 0.
				$qty_inherits = 'NOT ' . self::sql_manages_stock( 'wcabe_child_ms.meta_value', true ) . ' AND ' . self::sql_manages_stock( $parent_ms_col, true );
				$own_qty      = 'CASE WHEN wcabe_child_stock.meta_value IS NULL OR OCTET_LENGTH( wcabe_child_stock.meta_value ) = 0 THEN NULL ELSE wcabe_child_stock.meta_value END';
				$parent_qty   = "CASE WHEN {$parent_stock_col} IS NULL OR OCTET_LENGTH( {$parent_stock_col} ) = 0 THEN '0' ELSE {$parent_stock_col} END";
				$qty          = "( CASE WHEN {$qty_inherits} THEN {$parent_qty} ELSE {$own_qty} END )";
				$bound        = self::sql_stock_qty_bound( $wpdb, $qty, $spec['stock_qty']['min'], $spec['stock_qty']['max'], $candidate );
				$parts[]      = '' === $bound ? "( {$qty} IS NOT NULL )" : "( {$qty} IS NOT NULL AND {$bound} )";
			}
		}

		if ( ! empty( $spec['stock_status'] ) ) {
			// The data store feeds the stored value through set_stock_status(), which
			// maps a missing, empty or (byte-exactly) invalid value to 'instock'. So
			// when 'instock' is selected, every such row must be KEPT; otherwise it
			// reports 'instock', which is not selected, and cannot match anyway.
			// Byte-exact in BOTH modes (#273): this predicate decides parents only
			// since then and has no earlier collation-bound selection to preserve.
			// A collation match would surface a parent through a child stored as
			// 'OUTOFSTOCK', which PHP reports as instock and drops — an empty row.
			$col     = 'wcabe_child_ss.meta_value';
			$bin     = "CAST( {$col} AS BINARY )";
			$joins  .= " LEFT JOIN " . self::sql_postmeta_by_post_id( 'wcabe_child_ss' ) . " ON ( wcabe_child_ss.post_id = c.ID AND wcabe_child_ss.meta_key = '_stock_status' ) ";
			$in      = self::sql_in( $wpdb, $bin, $spec['stock_status'] );
			$parts[] = self::stock_status_child_matches_unset( $spec['stock_status'] )
				? "( {$in} OR {$col} IS NULL OR NOT " . self::sql_in( $wpdb, $bin, self::valid_stock_statuses() ) . ' )'
				: $in;
		}

		if ( ! empty( $spec['tax_class'] ) ) {
			// Tax class (#394), on the EFFECTIVE class variation_matches_filters()
			// compares. LEFT join: a variation with no _tax_class row inherits.
			$col    = 'wcabe_child_tc.meta_value';
			$joins .= " LEFT JOIN " . self::sql_postmeta_by_post_id( 'wcabe_child_tc' ) . " ON ( wcabe_child_tc.post_id = c.ID AND wcabe_child_tc.meta_key = '_tax_class' ) ";
			if ( $candidate ) {
				// SUPERSET of the PHP gate, with no parent join: drop a child only when
				// its stored value is byte-exactly one WooCommerce reads as itself —
				// '' (Standard) or a current class slug (a sanitize_title() fixed point,
				// see Product_Helper::get_tax_classes()) — and that token is not
				// selected. A child that inherits (its parent's class decides), a
				// deleted class and a value WooCommerce would first sanitize_title()
				// are all kept for PHP. A duplicate row keeps the child if any row
				// survives, never tighter than PHP's first-row read. A stored
				// 'parent' is never decidable, even where a class is slugged 'parent':
				// on a variation WooCommerce reads it as Same as parent.
				$selected  = array_map( 'strval', (array) $spec['tax_class'] );
				$decidable = in_array( self::TAX_CLASS_FILTER_STANDARD, $selected, true ) ? [] : [ '' ];
				foreach ( Product_Helper::get_tax_class_slugs() as $slug ) {
					if ( self::TAX_CLASS_PARENT !== $slug && ! in_array( $slug, $selected, true ) ) {
						$decidable[] = $slug;
					}
				}
				if ( ! empty( $decidable ) ) {
					$parts[] = "NOT ( {$col} IS NOT NULL AND " . self::sql_in_literals( $col, $decidable ) . ' )';
				}
			} else {
				// Byte-exact, like stock status: this predicate decides parents only and
				// has no earlier collation-bound selection to preserve. An inheriting
				// child matches on 'parent' or on its parent's own class, read through
				// the OUTER row's alias (never re-joined per child row, rule 9).
				$own_token    = self::sql_in_literals( self::sql_tax_class_token( $col, true ), $spec['tax_class'] );
				$parent_col   = (string) ( $spec['parent_tc_col'] ?? '' );
				$parent_token = '' !== $parent_col
					? ' OR ( ' . self::sql_tax_class_inherits( $col ) . ' AND ' . self::sql_in_literals( self::sql_tax_class_token( $parent_col, false ), $spec['tax_class'] ) . ' )'
					: '';
				$parts[]      = "( {$own_token}{$parent_token} )";
			}
		}

		return [
			'joins' => $joins,
			'parts' => $parts,
		];
	}

	/**
	 * The stock statuses WooCommerce accepts, as set_stock_status() checks them.
	 *
	 * @return string[]
	 */
	private static function valid_stock_statuses(): array {
		return array_values( array_map( 'strval', array_keys( (array) wc_get_product_stock_status_options() ) ) );
	}

	/**
	 * Whether the variation stock-status predicate for $values also matches a
	 * variation whose stored _stock_status is missing, empty or invalid — the
	 * rows set_stock_status() reads as 'instock'. True exactly when 'instock' is
	 * selected and WooCommerce lists its valid statuses.
	 *
	 * Shared by build_variation_child_predicates() and the stock-status pre-read
	 * (stock_status_surface_ids(), #276): the pre-read lists stored rows, so it
	 * can stand in only for the predicate's plain IN form.
	 *
	 * @param string[] $values The selected statuses.
	 */
	private static function stock_status_child_matches_unset( array $values ): bool {
		return in_array( 'instock', $values, true ) && ! empty( self::valid_stock_statuses() );
	}

	/**
	 * The stock-status matches of the combined surface clause (#276), read ONCE
	 * from the _stock_status rows: `own`, the posts with a _stock_status row in
	 * $values (collation-bound, as WC's meta_query the own branch replaces), and
	 * `parents`, the parents of the renderable variations whose row is
	 * byte-exactly in $values (the child predicate's plain IN form).
	 *
	 * Without it, the own branch probes the meta rows of every product and the
	 * child EXISTS those of every variation of every parent it tests: for a rare
	 * status, the whole catalogue's meta, one post_id probe at a time.
	 *
	 * Both lists are exact for their test, so rows, totals and ids cannot change:
	 *  - `own` replaces the own EXISTS outright: the same rows, the same
	 *    comparison (meta_value IN, under the column's collation), any post type,
	 *    and a duplicate row only repeats an id.
	 *  - `parents` is a necessary condition in FRONT of the child EXISTS, which
	 *    stays the gate, because every active axis must hold on the SAME
	 *    variation. It applies the EXISTS's variation type and status gates and
	 *    keys on the same real post_parent.
	 *
	 * Plan: STRAIGHT_JOIN reads postmeta first, by its meta_key condition, and the
	 * post by primary key. It names no key, so unlike an index hint it cannot fail
	 * on a missing one: without a meta_key index the read is one scan of postmeta
	 * per query, never one per row. The post_id pin (CLAUDE.md rule 12) does not
	 * apply: no row is looked up by post_id here, this is a scan of a whole meta
	 * key. The collation-bound IN selects a superset of the byte-exact one and
	 * lets a (meta_key, meta_value) index range-scan where a site has one.
	 *
	 * @param string[] $values  The selected statuses ($args-derived, as both branches).
	 * @param array    $filters The active filters (for the kill switch).
	 * @return array{own: int[], parents: int[]}|null Either list may be empty. Null:
	 *         keep both EXISTS — the selection also matches unset rows ('instock'),
	 *         the filter switched the read off, it failed, or more rows than the
	 *         cap matched.
	 */
	private function stock_status_surface_ids( array $values, array $filters ): ?array {
		global $wpdb;

		if ( empty( $values ) || self::stock_status_child_matches_unset( $values ) ) {
			return null;
		}

		/**
		 * Filters whether the stock-status filter with variations reads the
		 * matching products and variation parents in one pass over the
		 * _stock_status rows, instead of probing each product and variation.
		 *
		 * Default true. The rows do not change either way; return false to keep
		 * the per-row probes.
		 *
		 * @param bool  $prefilter Whether to read the matches in one pass.
		 * @param array $filters   The active filters.
		 */
		if ( ! (bool) apply_filters( 'wcabe_g2_sql_prefilter_stock_status', true, $filters ) ) {
			return null;
		}

		$cap     = $this->stock_status_prefilter_cap();
		$renders = "c.post_type = 'product_variation' AND c.post_status IN ( 'publish', 'private' ) AND "
			. self::sql_in( $wpdb, 'CAST( wcabe_ss_pre.meta_value AS BINARY )', $values );

		// The leading comment is a stable marker for the failure-injection test.
		$rows = self::run_chunk_query(
			"SELECT /* wcabe_g2_stock_status_ids */ wcabe_ss_pre.post_id, IF( {$renders}, c.post_parent, 0 ) AS surfaced_parent"
			. " FROM {$wpdb->postmeta} AS wcabe_ss_pre"
			. " STRAIGHT_JOIN {$wpdb->posts} AS c ON ( c.ID = wcabe_ss_pre.post_id )"
			. " WHERE wcabe_ss_pre.meta_key = '_stock_status' AND " . self::sql_in( $wpdb, 'wcabe_ss_pre.meta_value', $values )
			. ' LIMIT ' . ( $cap + 1 ),
			'stock status pre-read failed; filtering with the per-row probes.'
		);

		if ( null === $rows || count( $rows ) > $cap ) {
			return null;
		}

		$own     = [];
		$parents = [];
		foreach ( $rows as $row ) {
			$own[ (int) $row->post_id ] = true;
			if ( (int) $row->surfaced_parent > 0 ) {
				$parents[ (int) $row->surfaced_parent ] = true;
			}
		}

		return [
			'own'     => array_keys( $own ),
			'parents' => array_keys( $parents ),
		];
	}

	/**
	 * STOCK_STATUS_PREFILTER_CAP — a method so a test subclass can lower it.
	 */
	protected function stock_status_prefilter_cap(): int {
		return self::STOCK_STATUS_PREFILTER_CAP;
	}

	/**
	 * Resolve the ORIGINAL request filters into the child-predicate spec the
	 * candidate query narrows by.
	 *
	 * Deliberately fed from $filters, never from the post-hook $args:
	 * variation_matches_filters() — the authoritative PHP gate — reads $filters,
	 * so a wcabe_g2_get_products_args hook that injects or edits an arg (which
	 * legitimately changes which PARENTS surface) must not narrow CHILDREN that
	 * PHP has no filter for. The combined callback keeps its own $args-derived
	 * spec for parent surfacing.
	 *
	 * Date bounds are validated per bound (see is_canonical_date()); an invalid
	 * bound is simply omitted so PHP alone judges it.
	 *
	 * Protected (not private) alongside narrow_children_by_sql() so a test
	 * subclass can drive the candidate query directly with a supplied children map.
	 *
	 * @param array $filters Sanitized request filters.
	 * @return array|null Spec, or null when no SQL-expressible child filter is active.
	 */
	protected function resolve_variation_child_spec( array $filters ): ?array {
		$num = static function ( $value ): ?float {
			return isset( $value ) && '' !== $value ? (float) $value : null;
		};
		$int = static function ( $value ): ?int {
			return isset( $value ) && '' !== $value ? (int) $value : null;
		};
		$date = static function ( $value ): string {
			$value = isset( $value ) ? (string) $value : '';
			return self::is_canonical_date( $value ) ? $value : '';
		};
		$list = static function ( $value ): ?array {
			$values = array_values( array_map( 'strval', (array) $value ) );
			return empty( $values ) ? null : $values;
		};
		$range = static function ( $min, $max ): ?array {
			return ( null === $min && null === $max ) ? null : [ 'min' => $min, 'max' => $max ];
		};

		$spec = [
			'cogs'         => Product_Helper::is_cogs_enabled() ? $range( $num( $filters['cogs_min'] ?? null ), $num( $filters['cogs_max'] ?? null ) ) : null,
			'menu'         => $range( $int( $filters['menu_order_min'] ?? null ), $int( $filters['menu_order_max'] ?? null ) ),
			'image'        => null,
			'sale'         => [],
			'manage_stock' => ! empty( $filters['manage_stock'] ) ? $list( $filters['manage_stock'] ) : null,
			'backorders'   => ! empty( $filters['backorders'] ) ? $list( $filters['backorders'] ) : null,
			'stock_status' => ! empty( $filters['stock_status'] ) ? $list( $filters['stock_status'] ) : null,
			'stock_qty'    => $range( $num( $filters['stock_qty_min'] ?? null ), $num( $filters['stock_qty_max'] ?? null ) ),
			'tax_class'    => ! empty( $filters['tax_class'] ) ? $list( $filters['tax_class'] ) : null,
		];

		$image_after  = $date( $filters['image_date_after'] ?? null );
		$image_before = $date( $filters['image_date_before'] ?? null );
		$spec['image'] = $range(
			'' !== $image_after ? $image_after . ' 00:00:00' : null,
			'' !== $image_before ? $image_before . ' 23:59:59' : null
		);

		$sale_axes = [
			[ '_sale_price_dates_from', 'wcabe_sale_from_child', 'sale_start_after', 'sale_start_before' ],
			[ '_sale_price_dates_to', 'wcabe_sale_to_child', 'sale_end_after', 'sale_end_before' ],
		];
		foreach ( $sale_axes as list( $meta_key, $child_alias, $after_key, $before_key ) ) {
			list( $min, $max ) = $this->sale_date_filter_bounds( $date( $filters[ $after_key ] ?? null ), $date( $filters[ $before_key ] ?? null ) );
			if ( null !== $min || null !== $max ) {
				$spec['sale'][] = [
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Key of this class's own narrowing-spec array (consumed by build_variation_child_predicates()), not a WP_Query argument.
					'meta_key'    => $meta_key,
					'child_alias' => $child_alias,
					'min'         => $min,
					'max'         => $max,
				];
			}
		}

		// Every inactive axis is null or []; a spec with no active axis is null so
		// the caller skips the query. Derived, not enumerated, so a new axis can
		// not be forgotten here and silently disable the pre-filter for itself.
		return array_filter( $spec ) ? $spec : null;
	}

	/**
	 * Widen a candidate spec so every SQL predicate is a superset of the PHP check.
	 *
	 *  - sale dates: ± (one day + one hour) on the timestamp bounds — at least one
	 *    local day in every zone, DST-safe, versus PHP's site-local Y-m-d compare;
	 *  - COGS: ± 0.01 — the DECIMAL cast rounds to cents, PHP compares the float;
	 *  - stock qty: ± 1 — wc_stock_amount() truncates ('9.9' → 9 passes max=9 in
	 *    PHP), a floatval override does not, and the cents rounding sits inside.
	 *
	 * Menu order and image date compare exactly in both layers and are not widened.
	 *
	 * @param array $spec
	 * @return array
	 */
	private static function widen_candidate_spec( array $spec ): array {
		$widen = static function ( ?array $range, float $by ): ?array {
			if ( null === $range ) {
				return null;
			}
			return [
				'min' => null === $range['min'] ? null : $range['min'] - $by,
				'max' => null === $range['max'] ? null : $range['max'] + $by,
			];
		};

		$spec['cogs']      = $widen( $spec['cogs'], 0.01 );
		$spec['stock_qty'] = $widen( $spec['stock_qty'], 1.0 );

		$slack = DAY_IN_SECONDS + HOUR_IN_SECONDS;
		foreach ( $spec['sale'] as &$range ) {
			$range['min'] = null === $range['min'] ? null : (int) $range['min'] - $slack;
			$range['max'] = null === $range['max'] ? null : (int) $range['max'] + $slack;
		}
		unset( $range );

		return $spec;
	}

	/**
	 * Resolve how variations are ordered under their parent for a request's
	 * sort (#247): null for the default `id desc` (no sort callback runs, WC's
	 * child order is kept) or an unknown column; otherwise the spec, direction
	 * and mode. Called once per request by get_products(), get_variations(),
	 * stream_products() and stream_parent_rows() and passed down — it derives the
	 * spec table, which is deliberately not memoised, so never call it per chunk.
	 *
	 * @return array{spec: array<string, mixed>, asc: bool, mode: string}|null
	 *         mode: 'sql' | 'id' (child 'none', or a spec keyed on the row ID
	 *         itself — ranked in PHP, no query) | 'display_name'
	 */
	private static function resolve_child_sort( string $orderby, string $order ): ?array {
		$asc = 'asc' === strtolower( $order );
		if ( 'id' === $orderby && ! $asc ) {
			return null;
		}
		$spec = self::get_sort_specs()[ $orderby ] ?? null;
		if ( null === $spec || ! array_key_exists( 'child', $spec ) ) {
			return null;
		}
		if ( self::spec_ranks_children_by_id( $spec ) ) {
			// The ids are already in hand — a query would only ORDER BY c.ID.
			$mode = 'id';
		} elseif ( self::spec_orders_children_in_sql( $spec ) ) {
			$mode = 'sql';
		} else {
			$mode = 'none' === $spec['child'] ? 'id' : 'display_name';
		}
		return [
			'spec' => $spec,
			'asc'  => $asc,
			'mode' => $mode,
		];
	}

	/**
	 * Order each parent's child-id list for the resolved sort: by SQL rank
	 * ('sql'), by ID in the sort direction ('id'), or untouched
	 * ('display_name' — ranked after formatting by order_formatted_children(),
	 * which honours the same kill switch).
	 *
	 * @param array<int, int[]> $children_map
	 * @param array             $filters Passed to the kill-switch filter.
	 * @return array<int, int[]>
	 */
	private function order_children_map( array $children_map, ?array $child_sort, array $filters ): array {
		if ( null === $child_sort || empty( $children_map ) ) {
			return $children_map;
		}
		if ( 'id' === $child_sort['mode'] ) {
			foreach ( $children_map as $parent_id => $children ) {
				$children = array_map( 'intval', (array) $children );
				$child_sort['asc'] ? sort( $children, SORT_NUMERIC ) : rsort( $children, SORT_NUMERIC );
				$children_map[ $parent_id ] = $children;
			}
			return $children_map;
		}
		if ( 'sql' !== $child_sort['mode'] ) {
			return $children_map;
		}
		/**
		 * Filters whether variations are ordered under their parent in SQL for
		 * the active sort (#247). Return false to keep WooCommerce's child order;
		 * the parent ranking is unaffected.
		 *
		 * @param bool  $order   Whether to run the ordering query.
		 * @param array $filters The active filters.
		 */
		if ( ! (bool) apply_filters( 'wcabe_g2_sql_order_variations', true, $filters ) ) {
			return $children_map;
		}
		return $this->order_children_by_sql( $children_map, $child_sort['spec'], $child_sort['asc'] );
	}

	/**
	 * Order each parent's children by the sort column's DISPLAYED value in SQL
	 * (#247): one chunked query per page over the chunk's child ids, ORDER BY
	 * the same `(blank) ASC, key <dir>, ID <dir>` contract the parent sort uses,
	 * with the expressions from child_sort_expressions() restricted to the
	 * chunk's child / parent ids so no derived table groups the catalogue.
	 * Chunks hold WHOLE parents — a rank is only meaningful within one parent.
	 * A failed chunk keeps its parents' original order (a DB error must never
	 * scramble a page); ids the query did not return keep their relative order
	 * at the end. Only the ORDER changes: every list comes back with exactly the
	 * entries it went in with — duplicates and non-positive values included — so
	 * the rows a page emits never depend on the sort or on a query failing.
	 *
	 * @param array<int, int[]> $children_map parent id => child ids.
	 * @return array<int, int[]>
	 */
	protected function order_children_by_sql( array $children_map, array $spec, bool $asc ): array {
		global $wpdb;

		$lists = [];
		foreach ( $children_map as $parent_id => $children ) {
			$lists[ (int) $parent_id ] = array_values( array_unique( array_filter( array_map( 'intval', (array) $children ), static fn( int $id ): bool => $id > 0 ) ) );
		}
		$chunks = self::chunk_whole_parents( $lists, max( 1, $this->narrow_children_chunk_size() ) );

		$dir = $asc ? 'ASC' : 'DESC';

		foreach ( $chunks as $chunk ) {
			$child_ids  = array_values( array_unique( array_merge( ...array_values( $chunk ) ) ) );
			$parent_ids = null;
			if ( is_array( $spec['child'] ) ) {
				// Inherit specs read the parent side restricted to the REAL parents.
				// A failed lookup must not run the chunk on a guessed parent set
				// (unrestricted, or a stale result set): keep its stored order.
				$parent_ids = self::real_parent_ids( $wpdb, $child_ids );
				if ( null === $parent_ids ) {
					continue;
				}
			}
			$expr = self::child_sort_expressions( $spec, $asc, $child_ids, $parent_ids );

			// NOT $wpdb->prepare(): the spec SQL is interpolated whole, and a `%d` /
			// `%s` inside a Pro choice label or ACF default ("5%discount") would read
			// as a placeholder, empty the statement and silently keep WC order. Every
			// id is int-cast (sql_id_restriction() and the list below), the joins and
			// expressions are this class's own fragments over those ids and esc_sql()'d
			// keys. The leading comment is a stable marker for the failure-injection test.
			$id_list = implode( ',', array_map( 'intval', $child_ids ) );
			$sql     = "SELECT /* wcabe_g2_order_variations */ c.ID FROM {$wpdb->posts} c" . implode( '', $expr['joins'] )
				. " WHERE c.ID IN ({$id_list}) AND c.post_type = 'product_variation'"
				. " ORDER BY ( {$expr['blank']} ) ASC, {$expr['key']} {$dir}, c.ID {$dir}";

			$rows = self::run_chunk_query( $sql, 'variation ordering query failed; keeping the stored child order for this chunk.' );
			if ( null === $rows ) {
				continue;
			}

			$rank = [];
			foreach ( $rows as $row ) {
				$id = (int) $row->ID;
				if ( ! isset( $rank[ $id ] ) ) {
					$rank[ $id ] = count( $rank );
				}
			}

			// Reorder the ORIGINAL list, not the normalised copy the chunk holds: a
			// child sort only changes the order, so a duplicate or non-positive
			// entry a `woocommerce_get_children` filter supplied is kept exactly as
			// the default sort (and a failed chunk) would keep it.
			foreach ( array_keys( $chunk ) as $parent_id ) {
				$original  = array_values( (array) $children_map[ $parent_id ] );
				$positions = array_keys( $original );
				usort(
					$positions,
					static function ( int $a, int $b ) use ( $rank, $original ): int {
						$ra = $rank[ (int) $original[ $a ] ] ?? PHP_INT_MAX;
						$rb = $rank[ (int) $original[ $b ] ] ?? PHP_INT_MAX;
						return ( $ra <=> $rb ) ?: ( $a <=> $b );
					}
				);
				$children_map[ $parent_id ] = array_map( static fn( int $i ) => $original[ $i ], $positions );
			}
		}

		return $children_map;
	}

	/**
	 * Split per-parent lists into query chunks of WHOLE parents (#247): a rank is
	 * only meaningful within one parent, so a parent is never split — one with
	 * more entries than $chunk_size gets a chunk of its own. Lists with fewer
	 * than two entries have nothing to order and are left out.
	 *
	 * @param array<int|string, array<int, mixed>> $lists parent key => entries.
	 * @return array<int, array<int|string, array<int, mixed>>> chunks, keys preserved.
	 */
	private static function chunk_whole_parents( array $lists, int $chunk_size ): array {
		$chunks  = [];
		$current = [];
		$count   = 0;
		foreach ( $lists as $key => $list ) {
			if ( count( $list ) < 2 ) {
				continue;
			}
			if ( $count > 0 && $count + count( $list ) > $chunk_size ) {
				$chunks[] = $current;
				$current  = [];
				$count    = 0;
			}
			$current[ $key ] = $list;
			$count          += count( $list );
		}
		if ( ! empty( $current ) ) {
			$chunks[] = $current;
		}
		return $chunks;
	}

	/**
	 * Rank formatted variation rows for a 'display_name' child sort (#247) — the
	 * emitted `name` (variation_display_name()) is not a stored column, so the
	 * formatted names go back to MySQL as a literal list and are ordered under
	 * the EXACT collation the parent rows sort by: the derived table's first
	 * branch is an empty SELECT of `posts.post_title`, and MySQL's collation
	 * aggregation gives the column (IMPLICIT) precedence over the literals
	 * (COERCIBLE), whatever the connection collation. Accent / case equivalents
	 * and expansions (ß = ss under the UCA collations) therefore tie exactly
	 * where they tie for parents, then fall to the ID tiebreak; blank (`= ''`,
	 * PAD SPACE included) sorts last, as the parent-row rule does.
	 *
	 * One query per chunk of WHOLE parents (narrow_children_chunk_size() rows),
	 * built with prepare() — names are arguments, so a `%` in a name is inert.
	 * A failed chunk keeps its formatted (WooCommerce) order. On a utf8mb3 posts
	 * table a name holding 4-byte characters can fail the literal-to-column
	 * conversion — that chunk keeps its order too. Identity for every other mode
	 * (the id lists were ordered before formatting).
	 *
	 * @param array<int|string, array<int, array<string, mixed>>> $groups  One row list per parent, keyed as the caller likes.
	 * @param array                                              $filters Passed to the kill-switch filter.
	 * @return array<int|string, array<int, array<string, mixed>>> Same keys, rows reordered.
	 */
	private function order_formatted_children( array $groups, ?array $child_sort, array $filters ): array {
		if ( null === $child_sort || 'display_name' !== $child_sort['mode'] || empty( $groups ) ) {
			return $groups;
		}
		/** This filter is documented in Product_Service::order_children_map(). */
		if ( ! (bool) apply_filters( 'wcabe_g2_sql_order_variations', true, $filters ) ) {
			return $groups;
		}

		global $wpdb;

		$chunks = self::chunk_whole_parents( $groups, max( 1, $this->narrow_children_chunk_size() ) );
		$dir    = $child_sort['asc'] ? 'ASC' : 'DESC';

		foreach ( $chunks as $chunk ) {
			$branches = [ "SELECT ID AS id, post_title AS n FROM {$wpdb->posts} WHERE 1 = 0" ];
			$args     = [];
			foreach ( $chunk as $rows ) {
				foreach ( $rows as $row ) {
					$branches[] = 'SELECT %d, %s';
					$args[]     = (int) ( $row['id'] ?? 0 );
					$args[]     = (string) ( $row['name'] ?? '' );
				}
			}
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the branches are `SELECT %d, %s` tokens expanded by prepare() via spread, plus the fixed empty post_title branch. The leading comment is a stable marker for the failure-injection test.
			$sql = $wpdb->prepare(
				'SELECT /* wcabe_g2_order_variation_names */ t.id FROM ( ' . implode( ' UNION ALL ', $branches ) . ' ) t'
				. " ORDER BY ( t.n = '' ) ASC, t.n {$dir}, t.id {$dir}",
				...$args
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

			$ordered = self::run_chunk_query( $sql, 'variation name ordering query failed; keeping the stored child order for this chunk.' );
			if ( null === $ordered ) {
				continue;
			}

			$rank = [];
			foreach ( $ordered as $row ) {
				$id = (int) $row->id;
				if ( ! isset( $rank[ $id ] ) ) {
					$rank[ $id ] = count( $rank );
				}
			}

			foreach ( $chunk as $key => $rows ) {
				$positions = array_keys( $rows );
				usort(
					$positions,
					static function ( int $a, int $b ) use ( $rank, $rows ): int {
						$ra = $rank[ (int) ( $rows[ $a ]['id'] ?? 0 ) ] ?? PHP_INT_MAX;
						$rb = $rank[ (int) ( $rows[ $b ]['id'] ?? 0 ) ] ?? PHP_INT_MAX;
						return ( $ra <=> $rb ) ?: ( $a <=> $b );
					}
				);
				$groups[ $key ] = array_map( static fn( int $i ): array => $rows[ $i ], $positions );
			}
		}

		return $groups;
	}

	/**
	 * Child ids per candidate query. Overridable so tests can exercise the
	 * per-chunk failure fallback without seeding thousands of variations.
	 *
	 * 1000 placeholders per query stays well under max_allowed_packet /
	 * max_prepared_stmt_count on default MySQL configs.
	 *
	 * @return int
	 */
	protected function narrow_children_chunk_size(): int {
		return 1000;
	}

	/**
	 * Drop, from each parent's child list, the variations that provably cannot
	 * pass variation_matches_filters() — BEFORE they are primed and hydrated.
	 *
	 * With Include Variations on, every child of every parent on the page used
	 * to be loaded as a full WC_Product_Variation and then discarded by the PHP
	 * gate; a backorders search matching 50 variations still hydrated thousands.
	 * This runs the candidate-mode fragment from build_variation_child_predicates()
	 * as one standalone query per chunk of CHILD ids and intersects the result
	 * with the existing child lists. It is a pre-filter only:
	 *
	 *  - it never ADDS ids, and it preserves get_children() order and whatever a
	 *    third-party `woocommerce_get_children` filter did to the list — including
	 *    an id it ADDED whose real post_parent is another product. That is why
	 *    the query is keyed on `c.ID IN (…)`, the exact set PHP will iterate, and
	 *    not on `c.post_parent`: a parent-keyed query could never return such a
	 *    child and would silently drop a row the PHP gate accepts. The
	 *    inheritance CASEs still read the variation's REAL parent through
	 *    c.post_parent, which is what variation_matches_filters() reads too;
	 *  - it carries no post_status predicate — the intersection with
	 *    get_children() is the status gate, so a `woocommerce_variable_children_args`
	 *    filter that widens to drafts keeps working;
	 *  - a parent with no surviving child keeps an EMPTY list (never an absent key:
	 *    interleave_variations() re-expands an absent key to the full list);
	 *  - a chunk whose query FAILS keeps the full lists of every parent that had
	 *    a child in it — a DB error must never read as "no candidates", which
	 *    would hide every child of the chunk. Failure is read from query()'s
	 *    return value, not from last_error: wpdb::query() returns false BEFORE
	 *    flush() when the `query` filter empties the SQL or the connection is not
	 *    ready, and on those paths last_error is untouched (still '') while
	 *    last_result still holds the PREVIOUS query's rows.
	 *
	 * variation_matches_filters() remains the authoritative gate afterwards, so
	 * the rendered rows are unchanged; only the hydration volume drops.
	 *
	 * @param array<int, int[]> $children_map parent id => child ids (from get_children()).
	 * @param array             $spec         Unwidened spec from resolve_variation_child_spec().
	 * @return array<int, int[]>
	 */
	protected function narrow_children_by_sql( array $children_map, array $spec ): array {
		if ( empty( $children_map ) ) {
			return $children_map;
		}

		$fragment = $this->build_variation_child_predicates( self::widen_candidate_spec( $spec ), 'candidate' );
		if ( empty( $fragment['parts'] ) ) {
			return $children_map;
		}

		// child id => parent ids that list it (a filter may list one id under
		// several parents), in children_map order so chunks follow the page.
		$child_parents = [];
		foreach ( $children_map as $parent_id => $children ) {
			foreach ( (array) $children as $child_id ) {
				$child_id = (int) $child_id;
				if ( $child_id > 0 ) {
					$child_parents[ $child_id ][] = $parent_id;
				}
			}
		}
		if ( empty( $child_parents ) ) {
			return $children_map;
		}

		global $wpdb;

		$chunk_size     = max( 1, $this->narrow_children_chunk_size() );
		$survivor_set   = [];
		$failed_parents = [];

		foreach ( array_chunk( array_keys( $child_parents ), $chunk_size ) as $chunk ) {
			$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $placeholders is a comma-joined string of `%d` tokens (one per child id, expanded by prepare() via spread); the joins/parts are this class's own prepared fragments. The leading comment is a stable marker for the failure-injection test.
			$sql = $wpdb->prepare(
				"SELECT /* wcabe_g2_narrow_variations */ c.ID FROM {$wpdb->posts} c{$fragment['joins']}"
				. " WHERE c.ID IN ({$placeholders}) AND c.post_type = 'product_variation'"
				. ' AND ' . implode( ' AND ', $fragment['parts'] ),
				...$chunk
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

			$rows = self::run_chunk_query( $sql, 'variation pre-filter query failed; hydrating the full child lists for this chunk.' );
			if ( null === $rows ) {
				foreach ( $chunk as $child_id ) {
					foreach ( $child_parents[ $child_id ] as $parent_id ) {
						$failed_parents[ $parent_id ] = true;
					}
				}
				continue;
			}

			foreach ( $rows as $row ) {
				$survivor_set[ (int) $row->ID ] = true;
			}
		}

		foreach ( $children_map as $parent_id => $children ) {
			if ( isset( $failed_parents[ $parent_id ] ) ) {
				continue;
			}
			$children_map[ $parent_id ] = array_values(
				array_filter(
					(array) $children,
					static function ( $child_id ) use ( $survivor_set ): bool {
						return isset( $survivor_set[ (int) $child_id ] );
					}
				)
			);
		}

		return $children_map;
	}

	/**
	 * Interleave variation rows after their parent variable products.
	 *
	 * @param array $formatted_products Formatted product arrays from format_product().
	 * @param array $filters            Active filters to apply to variations.
	 * @param array $children_map       Optional map of parent_id => [child_ids].
	 *                                  When provided, avoids redundant wc_get_product()
	 *                                  calls to re-load variable parents. get_products()
	 *                                  passes lists already pre-narrowed in SQL
	 *                                  (narrow_children_by_sql(), #218); an EMPTY list
	 *                                  means "no candidate survived" and must not be
	 *                                  confused with an ABSENT key, which re-expands to
	 *                                  the full child list below.
	 * @return array
	 */
	// TODO: Phase 5 — consider capping variations per product when include_variations is on,
	// for extreme edge cases (5000+ variations on a single product).
	private function interleave_variations( array $formatted_products, array $filters = [], array $children_map = [], ?array $child_sort = null ): array {
		$result          = [];
		$has_meta_filter = $this->has_variation_meta_filters( $filters );
		// Term ids → slugs once per page (#202); the per-child check compares
		// against the variation's own stored slug without further lookups.
		$attribute_slugs = $this->resolve_attribute_filter_slugs( $filters['attribute_filter'] ?? [] );

		// Two passes: format every parent's variation rows first, so the
		// formatted-name sort can rank the whole page in chunked queries (#247),
		// then emit parents and their rows in page order.
		$groups = [];
		foreach ( $formatted_products as $index => $product ) {
			// variation_count is only non-zero for variable-capable products
			// (format_product gates it on instanceof WC_Product_Variable), so it
			// doubles as the "has interleavable children" signal — covering
			// third-party variable subclasses, not just type === 'variable' (#137).
			if ( ! empty( $product['variation_count'] ) ) {
				// Use pre-collected children IDs when available, falling back to
				// loading the parent product (should only happen if called without
				// a children map, e.g. from a future code path).
				$children = $children_map[ $product['id'] ] ?? null;
				if ( null === $children ) {
					$wc_product = wc_get_product( $product['id'] );
					$children   = $wc_product ? $wc_product->get_children() : [];
				}

				// If the parent surfaced via its OWN SKU, show all its variations:
				// a SKU match on the product itself means "show this product", not
				// "filter its variants". Other meta filters still narrow children.
				// The GTIN filter (#270) follows the same rule, each filter on its
				// own: a parent matching its own GTIN drops only the GTIN filter.
				//
				// NOT for not_contains: under a negative mode nearly every parent
				// matches on its own SKU, so honouring the rule there would switch
				// variation narrowing off wholesale and show children whose SKUs DO
				// contain the term. Accepted consequence: a parent that passes
				// not_contains while all of its children fail renders as an empty
				// parent row — the same class of edge as the limitation below.
				//
				// Inverse edge, positive modes: build_sku_search_clause() ORs the
				// parent's own SKU with "any child matches" — a parent whose OWN
				// SKU does NOT match still surfaces (and its non-matching own SKU
				// is what the grid displays) as long as at least one child does.
				// That parent row's visible SKU therefore will not itself contain
				// the searched term. Intentional: the parent row is a container for
				// the matching child, not a claim that the parent's own SKU matches.
				//
				// Known limitation: when search_sku and search_description match
				// DIFFERENT siblings, the SQL ORs surface the parent but the
				// per-child AND below can hide both → empty parent. Pre-existing
				// with search_description; not resolved here. The same holds for
				// search_gtin next to search_sku, search_description or any filter
				// of the combined group.
				$child_filters         = $filters;
				$child_has_meta_filter = $has_meta_filter;
				$sku_mode              = self::normalize_sku_mode( $filters['search_sku_mode'] ?? '' );
				$gtin_mode             = self::normalize_gtin_mode( $filters['search_gtin_mode'] ?? '' );
				$own_match_dropped     = false;
				if (
					$has_meta_filter
					&& 'not_contains' !== $sku_mode
					&& true === $this->sku_term_matches( (string) ( $product['sku'] ?? '' ), (string) ( $filters['search_sku'] ?? '' ), $sku_mode )
				) {
					unset( $child_filters['search_sku'], $child_filters['search_sku_mode'] );
					$own_match_dropped = true;
				}
				if (
					$has_meta_filter
					&& 'not_contains' !== $gtin_mode
					&& true === $this->gtin_term_matches( (string) ( $product['global_unique_id'] ?? '' ), (string) ( $filters['search_gtin'] ?? '' ), $gtin_mode )
				) {
					unset( $child_filters['search_gtin'], $child_filters['search_gtin_mode'] );
					$own_match_dropped = true;
				}
				if ( $own_match_dropped ) {
					$child_has_meta_filter = $this->has_variation_meta_filters( $child_filters );
				}

				$rows = [];
				foreach ( $children as $child_id ) {
					$variation = wc_get_product( $child_id );
					if ( $variation && $variation->is_type( 'variation' ) ) {
						if ( $child_has_meta_filter && ! $this->variation_matches_filters( $variation, $child_filters, $attribute_slugs ) ) {
							continue;
						}
						$rows[] = Product_Helper::format_variation( $variation );
					}
				}
				$groups[ $index ] = $rows;
			}
		}

		// $children arrived already ordered for SQL / id child sorts; only the
		// formatted-name sort needs the rows themselves (#247).
		$groups = $this->order_formatted_children( $groups, $child_sort, $filters );

		foreach ( $formatted_products as $index => $product ) {
			$result[] = $product;
			foreach ( $groups[ $index ] ?? [] as $row ) {
				$result[] = $row;
			}
		}

		return $result;
	}

	/**
	 * Count the variation rows the grid renders under the given variable parents:
	 * their publish/private variations, all of them. Simple, grouped and external
	 * products add no rows beyond their own, which the page total already counts.
	 *
	 * Every variation counts, matching or not: the raw COUNT(*) does not replicate
	 * variation_matches_filters(), so variation-level filters (price, stock_qty,
	 * menu_order, manage_stock, backorders, search_description, search_sku,
	 * search_gtin, attribute_filter) over-count. Accepted as a safe upper bound; the caller
	 * flags it through has_variation_meta_filters().
	 *
	 * The client caches the result per filter set (#274), so page and sort changes
	 * never re-run it. A server-side cache would only help repeated filter changes.
	 *
	 * @param int[] $variable_parent_ids From get_matching_variable_parent_ids().
	 * @return int
	 */
	private function count_renderable_variations( array $variable_parent_ids ): int {
		global $wpdb;
		$variation_count = 0;

		// Chunk to keep prepared-statement size bounded regardless of how many
		// variable parents match. 1000 placeholders per query stays well under
		// max_allowed_packet / max_prepared_stmt_count on default MySQL configs.
		foreach ( array_chunk( $variable_parent_ids, 1000 ) as $chunk ) {
			$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			// post_status IN ('publish', 'private') mirrors the render path:
			// WC_Product_Variable::get_children() queries variation children with
			// post_status => array( publish, private ) (verified in WC 10.8.1,
			// class-wc-product-variable-data-store-cpt.php), so the grid only ever
			// renders those. Counting draft/pending here would over-report rows
			// that never display. Parent status filtering is already applied via
			// get_matching_variable_parent_ids(); this clause is the independent
			// VARIATION-status axis in WC's data model.
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $placeholders is a comma-joined string of `%d` placeholders, one per element of $chunk, all expanded by prepare() via spread.
			$sql          = $wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->posts}
				 WHERE post_type = 'product_variation'
				   AND post_status IN ('publish', 'private')
				   AND post_parent IN ($placeholders)",
				...$chunk
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- $sql is the return value of $wpdb->prepare() above; direct query needed for COUNT(*) over chunked IN list, no caching needed because this runs only on filtered admin-side total recomputes.
			$variation_count += (int) $wpdb->get_var( $sql );
		}

		return $variation_count;
	}

	/**
	 * Get the IDs of all variable-type parent products matching the given
	 * filters, across all pages. Delegates to get_products_wc_crud() in
	 * IDs-only unlimited mode so the filter semantics are identical to the
	 * main paginated query (include_variations=true is load-bearing — see note
	 * inside: stock_qty and search_description filters behave differently).
	 *
	 * @param array $filters
	 * @return int[]
	 */
	private function get_matching_variable_parent_ids( array $filters ): array {
		$result = $this->get_products_wc_crud(
			1,      // page (unused when paginate=false)
			-1,     // per_page (overridden to -1 internally)
			$filters,
			true,   // include_variations — MUST mirror main query's semantics
			self::QUERY_MODE_IDS_ALL_VARIABLE
		);
		return array_values( array_filter( array_map( 'absint', $result['products'] ) ) );
	}

	/**
	 * Check whether any variation-applicable meta filters are active.
	 *
	 * @param array $filters
	 * @return bool
	 */
	private function has_variation_meta_filters( array $filters ): bool {
		// A health check gates variations by its child predicate (#367). Its exact
		// count (#376) asks this without the key; with it, the figure is the raw
		// upper bound get_variation_count() falls back to.
		if ( isset( $filters['health_check'] ) && '' !== (string) $filters['health_check'] ) {
			return true;
		}
		// Not empty(): a bound of '0' is a bound (#366), as in the main query.
		if (
			( isset( $filters['price_min'] ) && '' !== $filters['price_min'] )
			|| ( isset( $filters['price_max'] ) && '' !== $filters['price_max'] )
		) {
			return true;
		}
		if ( ! empty( $filters['stock_status'] ) ) {
			return true;
		}
		if ( isset( $filters['stock_qty_min'] ) && '' !== $filters['stock_qty_min'] ) {
			return true;
		}
		if ( isset( $filters['stock_qty_max'] ) && '' !== $filters['stock_qty_max'] ) {
			return true;
		}
		if ( isset( $filters['menu_order_min'] ) && '' !== $filters['menu_order_min'] ) {
			return true;
		}
		if ( isset( $filters['menu_order_max'] ) && '' !== $filters['menu_order_max'] ) {
			return true;
		}
		if (
			( ( isset( $filters['cogs_min'] ) && '' !== $filters['cogs_min'] ) || ( isset( $filters['cogs_max'] ) && '' !== $filters['cogs_max'] ) )
			&& Product_Helper::is_cogs_enabled()
		) {
			return true;
		}
		if ( ! empty( $filters['manage_stock'] ) ) {
			return true;
		}
		if ( ! empty( $filters['backorders'] ) ) {
			return true;
		}
		// Tax class narrows variations on their effective class (#394). Tax status
		// is parent-level (variations report their parent's), so it is not checked.
		if ( ! empty( $filters['tax_class'] ) ) {
			return true;
		}
		foreach ( [ 'sale_start_after', 'sale_start_before', 'sale_end_after', 'sale_end_before' ] as $sale_param ) {
			if ( isset( $filters[ $sale_param ] ) && '' !== $filters[ $sale_param ] ) {
				return true;
			}
		}
		foreach ( [ 'image_date_after', 'image_date_before' ] as $image_param ) {
			if ( isset( $filters[ $image_param ] ) && '' !== $filters[ $image_param ] ) {
				return true;
			}
		}
		if ( ! empty( $filters['search_description'] ) ) {
			return true;
		}
		// Strict '' test, not empty(): "0" is a valid SKU.
		if ( $this->sku_term_is_effective( (string) ( $filters['search_sku'] ?? '' ) ) ) {
			return true;
		}
		if ( $this->gtin_term_is_effective( (string) ( $filters['search_gtin'] ?? '' ) ) ) {
			return true;
		}
		// Attribute filter narrows children on axes used for variations (#202).
		if ( ! empty( $filters['attribute_filter'] ) ) {
			return true;
		}
		// search_short_description is not checked — variations don't have short
		// descriptions; the parent-level post_excerpt filter is sufficient.
		// product_url is not checked either — only external products carry one,
		// and an external product is never variable, so the filter can never
		// surface a parent through a child variation.
		return false;
	}

	/**
	 * Whether a search_sku term would produce an actual SQL clause. False for an
	 * empty term or a comma-only term with no real tokens — the query builds no
	 * clause in those cases. Shared so per-variation narrowing and the
	 * approximate-count flag agree on what counts as an active SKU filter.
	 *
	 * Deliberately takes no mode: effectiveness is mode-invariant, because every
	 * mode (and the legacy auto branch) builds its clause from the same token
	 * list — see build_sku_search_clause(), which returns '' on an empty list
	 * regardless of mode.
	 *
	 * @param string $term Raw search_sku filter value.
	 * @return bool
	 */
	private function sku_term_is_effective( string $term ): bool {
		return [] !== self::split_sku_term( sanitize_text_field( $term ) );
	}

	/**
	 * Match a SKU against a search_sku term + mode, mirroring the SQL built by
	 * build_sku_search_clause() and its sanitization. Returns null when the term
	 * is not an effective filter, so callers neither surface nor narrow on it —
	 * callers compare against true/false strictly and rely on that third state.
	 *
	 * @param string $sku  The SKU to test.
	 * @param string $term Raw search_sku filter value.
	 * @param mixed  $mode Raw search_sku_mode filter value (normalised here).
	 * @return bool|null
	 */
	private function sku_term_matches( string $sku, string $term, $mode = '' ): ?bool {
		if ( ! $this->sku_term_is_effective( $term ) ) {
			return null;
		}

		$term = sanitize_text_field( $term );
		$mode = self::normalize_sku_mode( $mode );

		if ( '' === $mode ) {
			// Legacy auto: the comma was the (implicit) mode selector.
			$mode = ( strpos( $term, ',' ) !== false ) ? 'is_exactly' : 'contains';
		}

		return self::list_term_matches( $sku, self::split_sku_term( $term ), $mode );
	}

	/**
	 * Whether a search_gtin term would produce an actual SQL clause (#270): false
	 * for an empty term, a comma-only term or one that is only whitespace inside
	 * its commas — split_gtin_term() leaves no token, and
	 * build_gtin_search_clause() builds no clause. Mode-invariant, like
	 * sku_term_is_effective().
	 *
	 * @param string $term Raw search_gtin filter value.
	 * @return bool
	 */
	private function gtin_term_is_effective( string $term ): bool {
		return [] !== self::split_gtin_term( sanitize_text_field( $term ) );
	}

	/**
	 * Match a GTIN against a search_gtin term + mode, mirroring
	 * build_gtin_search_clause() (#270). Null when the term is not an effective
	 * filter, as sku_term_matches().
	 *
	 * @param string $gtin The product's own GTIN.
	 * @param string $term Raw search_gtin filter value.
	 * @param mixed  $mode Raw search_gtin_mode filter value (normalised here).
	 * @return bool|null
	 */
	private function gtin_term_matches( string $gtin, string $term, $mode = 'contains' ): ?bool {
		if ( ! $this->gtin_term_is_effective( $term ) ) {
			return null;
		}

		return self::list_term_matches( $gtin, self::split_gtin_term( sanitize_text_field( $term ) ), self::normalize_gtin_mode( $mode ) );
	}

	/**
	 * Match a value against a token list under a resolved mode, mirroring
	 * build_list_search_clause(). mb_* keeps case-folding parity with MySQL's
	 * default utf8mb4_*_ci collation for multibyte values.
	 *
	 * The positive modes match ANY token; not_contains must miss EVERY token,
	 * and an empty value therefore matches it — mirroring the COALESCE in the SQL.
	 *
	 * @param string   $value  The value to test.
	 * @param string[] $tokens Non-empty tokens.
	 * @param string   $mode   A resolved mode (never '').
	 * @return bool
	 */
	private static function list_term_matches( string $value, array $tokens, string $mode ): bool {
		$value_folded = mb_strtolower( $value );

		if ( 'is_exactly' === $mode ) {
			$folded = array_map(
				static fn( string $token ): string => mb_strtolower( $token ),
				$tokens
			);
			return in_array( $value_folded, $folded, true );
		}

		foreach ( $tokens as $token ) {
			$token_folded = mb_strtolower( $token );

			switch ( $mode ) {
				case 'starts_with':
					$hit = 0 === mb_strpos( $value_folded, $token_folded );
					break;
				case 'ends_with':
					$token_length = mb_strlen( $token_folded );
					$hit          = $token_length <= mb_strlen( $value_folded )
						&& mb_substr( $value_folded, -$token_length ) === $token_folded;
					break;
				default: // contains / not_contains.
					$hit = false !== mb_strpos( $value_folded, $token_folded );
					break;
			}

			if ( 'not_contains' === $mode ) {
				// Must miss every token — one hit disqualifies.
				if ( $hit ) {
					return false;
				}
			} elseif ( $hit ) {
				// Positive modes match any token — one hit is enough.
				return true;
			}
		}

		return 'not_contains' === $mode;
	}

	/**
	 * The Tax Class filter token of a tax class value WooCommerce has already
	 * read (#394): a current class slug is itself, anything else ('', a slug no
	 * longer on the site, an inherited 'parent' with no class of that slug) is
	 * Standard — what sql_tax_class_token() reads for the same stored row.
	 */
	private static function tax_class_filter_token( string $class ): string {
		return '' !== $class && in_array( $class, Product_Helper::get_tax_class_slugs(), true )
			? $class
			: self::TAX_CLASS_FILTER_STANDARD;
	}

	/**
	 * Check whether a variation matches all active meta-based filters.
	 *
	 * Uses WC getter methods for consistency with Product_Helper.
	 * Each filter is only checked if set — missing filters are not restrictive.
	 *
	 * @param \WC_Product             $variation
	 * @param array                   $filters
	 * @param array<string, string[]> $attribute_slugs Variation-attribute key => selected term
	 *                                                 slugs, from resolve_attribute_filter_slugs().
	 *                                                 Empty when no attribute filter is active.
	 *                                                 Required (no default) on purpose: every other
	 *                                                 predicate here reads $filters, so a caller
	 *                                                 that forgot this argument would silently skip
	 *                                                 attribute narrowing (#202).
	 * @return bool
	 */
	private function variation_matches_filters( \WC_Product $variation, array $filters, array $attribute_slugs ): bool {
		// Price range. 'edit' context: the price WooCommerce derives from the stored
		// regular / sale price, not a currency-converted view price (#301).
		// A bound of '0' is a bound (#366): not empty(), which reads '0' as unset and
		// let every variation of a parent surfaced by the main query's `_price`
		// BETWEEN through. An unpriced variation reads as 0 here (the main query
		// casts an empty `_price` to 0 the same way for simple products; a variable
		// parent surfaces only through its priced variations' `_price` rows).
		$has_price_min = isset( $filters['price_min'] ) && '' !== $filters['price_min'];
		$has_price_max = isset( $filters['price_max'] ) && '' !== $filters['price_max'];
		if ( $has_price_min || $has_price_max ) {
			$price = (float) $variation->get_price( 'edit' );
			if ( $has_price_min && $price < (float) wc_format_decimal( $filters['price_min'] ) ) {
				return false;
			}
			if ( $has_price_max && $price > (float) wc_format_decimal( $filters['price_max'] ) ) {
				return false;
			}
		}

		// Stock status.
		if ( ! empty( $filters['stock_status'] ) ) {
			if ( ! in_array( $variation->get_stock_status(), (array) $filters['stock_status'], true ) ) {
				return false;
			}
		}

		// Stock quantity range.
		$has_qty_min = isset( $filters['stock_qty_min'] ) && '' !== $filters['stock_qty_min'];
		$has_qty_max = isset( $filters['stock_qty_max'] ) && '' !== $filters['stock_qty_max'];
		if ( $has_qty_min || $has_qty_max ) {
			$qty = $variation->get_stock_quantity();
			// Variations without a stock value (null) don't match quantity filters.
			if ( null === $qty ) {
				return false;
			}
			if ( $has_qty_min && $qty < (float) $filters['stock_qty_min'] ) {
				return false;
			}
			if ( $has_qty_max && $qty > (float) $filters['stock_qty_max'] ) {
				return false;
			}
		}

		// Cost of Goods range — match on the variation's OWN defined value (null =
		// inherits parent, treated as no-match, like stock qty). Gated on
		// is_cogs_enabled() so get_cogs_value() never fires when the feature is off.
		$has_cogs_min = isset( $filters['cogs_min'] ) && '' !== $filters['cogs_min'];
		$has_cogs_max = isset( $filters['cogs_max'] ) && '' !== $filters['cogs_max'];
		if ( ( $has_cogs_min || $has_cogs_max ) && Product_Helper::is_cogs_enabled() ) {
			$cogs = $variation->get_cogs_value();
			if ( null === $cogs ) {
				return false;
			}
			if ( $has_cogs_min && $cogs < (float) $filters['cogs_min'] ) {
				return false;
			}
			if ( $has_cogs_max && $cogs > (float) $filters['cogs_max'] ) {
				return false;
			}
		}

		// Menu order range — the variation's own value (get_menu_order() is always
		// an int, default 0; no null-guard needed like stock qty / COGS).
		$has_menu_min = isset( $filters['menu_order_min'] ) && '' !== $filters['menu_order_min'];
		$has_menu_max = isset( $filters['menu_order_max'] ) && '' !== $filters['menu_order_max'];
		if ( $has_menu_min || $has_menu_max ) {
			$order = $variation->get_menu_order();
			if ( $has_menu_min && $order < (int) $filters['menu_order_min'] ) {
				return false;
			}
			if ( $has_menu_max && $order > (int) $filters['menu_order_max'] ) {
				return false;
			}
		}

		// Sale-schedule date ranges — the variation's OWN schedule (null = no sale
		// scheduled, treated as no-match, like stock qty / COGS). Y-m-d strings are
		// zero-padded so lexical comparison is chronological, and WC_DateTime::date()
		// renders in site time — the same basis as the SQL bounds.
		$sale_date_ranges = [
			[ 'get_date_on_sale_from', 'sale_start_after', 'sale_start_before' ],
			[ 'get_date_on_sale_to', 'sale_end_after', 'sale_end_before' ],
		];
		foreach ( $sale_date_ranges as list( $getter, $after_key, $before_key ) ) {
			$has_after  = isset( $filters[ $after_key ] ) && '' !== $filters[ $after_key ];
			$has_before = isset( $filters[ $before_key ] ) && '' !== $filters[ $before_key ];
			if ( ! $has_after && ! $has_before ) {
				continue;
			}

			$sale_date = $variation->{$getter}();
			if ( null === $sale_date ) {
				return false;
			}

			$value = $sale_date->date( 'Y-m-d' );
			if ( $has_after && $value < $filters[ $after_key ] ) {
				return false;
			}
			if ( $has_before && $value > $filters[ $before_key ] ) {
				return false;
			}
		}

		// Image-uploaded date range — the variation's OWN featured image ('edit'
		// context bypasses the filter that inherits the parent image for imageless
		// variations, matching format_variation()). No own image, a stale
		// _thumbnail_id, or one pointing at a non-attachment = no match, like stock
		// qty / COGS / sale dates. Y-m-d strings are zero-padded so lexical
		// comparison is chronological, and the attachment post_date is site-local —
		// the same basis as the SQL bounds.
		$has_image_after  = isset( $filters['image_date_after'] ) && '' !== $filters['image_date_after'];
		$has_image_before = isset( $filters['image_date_before'] ) && '' !== $filters['image_date_before'];
		if ( $has_image_after || $has_image_before ) {
			$image_date = Product_Helper::get_image_upload_date( (int) $variation->get_image_id( 'edit' ) );
			if ( '' === $image_date ) {
				return false;
			}

			$value = substr( $image_date, 0, 10 );
			if ( $has_image_after && $value < $filters['image_date_after'] ) {
				return false;
			}
			if ( $has_image_before && $value > $filters['image_date_before'] ) {
				return false;
			}
		}

		// Manage stock.
		if ( ! empty( $filters['manage_stock'] ) ) {
			$manages = $variation->get_manage_stock();
			// WC returns bool or 'parent' for variations; normalize to 'yes'/'no'.
			if ( 'parent' === $manages ) {
				$parent = wc_get_product( $variation->get_parent_id() );
				$manages = $parent ? $parent->get_manage_stock() : false;
			}
			$value = $manages ? 'yes' : 'no';
			if ( ! in_array( $value, (array) $filters['manage_stock'], true ) ) {
				return false;
			}
		}

		// Backorders.
		if ( ! empty( $filters['backorders'] ) ) {
			if ( ! in_array( $variation->get_backorders(), (array) $filters['backorders'], true ) ) {
				return false;
			}
		}

		// Tax class (#394), on the EFFECTIVE class. 'edit' context: the variation's
		// own value — 'parent' (Same as parent, also a missing row), '' or a class
		// slug, coerced by set_tax_class(). An inheriting variation matches the
		// 'parent' token or its parent's class, read from the parent data
		// WooCommerce itself resolves 'parent' to (normalised on read, '' for a
		// missing parent) — no parent product is loaded per variation. Tax status
		// is deliberately not checked: a variation reports its parent's, and the
		// parent already passed the parent-level filter.
		if ( ! empty( $filters['tax_class'] ) ) {
			$selected = array_map( 'strval', (array) $filters['tax_class'] );
			$own      = (string) $variation->get_tax_class( 'edit' );
			if ( self::TAX_CLASS_PARENT === $own ) {
				$parent_data = method_exists( $variation, 'get_parent_data' ) ? (array) $variation->get_parent_data() : [];
				$matches     = in_array( self::TAX_CLASS_PARENT, $selected, true )
					|| in_array( self::tax_class_filter_token( (string) ( $parent_data['tax_class'] ?? '' ) ), $selected, true );
			} else {
				$matches = in_array( self::tax_class_filter_token( $own ), $selected, true );
			}
			if ( ! $matches ) {
				return false;
			}
		}

		// Description (_variation_description meta).
		if ( ! empty( $filters['search_description'] ) ) {
			$desc = $variation->get_description();
			if ( stripos( $desc, $filters['search_description'] ) === false ) {
				return false;
			}
		}

		// SKU (_sku meta). A null result means the term is not an effective
		// filter (empty / comma-only) — the SQL builds no clause then, so don't
		// narrow here either. See sku_term_matches() for per-mode parity.
		//
		// 'edit' context, deliberately: WC_Product_Variation::get_sku() falls back
		// to the PARENT's SKU whenever the variation's own value is empty() — and
		// PHP counts the perfectly valid SKU "0" as empty. The SQL matches on the
		// variation's own _sku meta, so the mirror must read the own value or it
		// narrows on a SKU the query never looked at.
		if (
			false === $this->sku_term_matches(
				(string) $variation->get_sku( 'edit' ),
				(string) ( $filters['search_sku'] ?? '' ),
				$filters['search_sku_mode'] ?? ''
			)
		) {
			return false;
		}

		// GTIN (_global_unique_id meta, #270). The variation's own value: WC's
		// getter is a plain prop read with no parent fallback, and the SQL matches
		// the variation's own meta row. Null = not an effective filter.
		if (
			false === $this->gtin_term_matches(
				(string) $variation->get_global_unique_id( 'edit' ),
				(string) ( $filters['search_gtin'] ?? '' ),
				$filters['search_gtin_mode'] ?? ''
			)
		) {
			return false;
		}

		// Attribute filter — narrows only on axes this parent USES for variations
		// (#202). WC's wc_get_product_variation_attributes() (behind
		// get_attributes()) already drops variation meta for attributes the parent
		// does not flag is_variation, and injects '' for a variation-enabled axis
		// the child has no meta for. So: key absent → descriptive attribute →
		// parent-level match → keep the child; '' → "Any" → matches every selected
		// term; otherwise the child's own slug must be one of the selected slugs.
		// Multiple taxonomies AND together, multiple terms within one taxonomy OR
		// together — mirroring the parent-level tax_query. $attribute_slugs is
		// keyed by the same variation-attribute key get_attributes() uses (see
		// resolve_attribute_filter_slugs()), so this is a plain key lookup.
		if ( ! empty( $attribute_slugs ) ) {
			$own = $variation->get_attributes();
			foreach ( $attribute_slugs as $axis_key => $slugs ) {
				if ( ! array_key_exists( $axis_key, $own ) ) {
					continue;
				}
				$value = (string) $own[ $axis_key ];
				if ( '' === $value ) {
					continue;
				}
				if ( ! in_array( $value, $slugs, true ) ) {
					return false;
				}
			}
		}

		// Short description — variations don't have one (no postmeta equivalent),
		// so skip this check; the parent-level post_excerpt filter already ran.

		return true;
	}

	/**
	 * Resolve the attribute filter's selected term ids to slugs, once per page,
	 * so variation_matches_filters() compares against a variation's own stored
	 * attribute value (a term slug) without a term lookup per child.
	 *
	 * Taxonomies that do not exist or resolve to no slugs are omitted: the
	 * parent-level tax_query cannot surface a parent through them (it resolves
	 * term ids through the same WP_Term_Query filters get_terms() uses), so
	 * omitting is defensive, not behavioural.
	 *
	 * The result is keyed by WC's VARIATION-attribute key, not the taxonomy
	 * name. WC_Product::set_attributes() stores a parent attribute under
	 * sanitize_title( name ) and wc_get_product_variation_attributes() derives
	 * the child's key from that, so a non-Latin taxonomy such as `pa_цвет`
	 * reads as `pa_%d1%86%d0%b2%d0%b5%d1%82` on the variation. Identity for
	 * ASCII names. Existence is checked on the raw name — sanitize_key() would
	 * collapse `pa_цвет` to `pa_` (see the parent-level tax_query build).
	 *
	 * @param array<string, int[]> $attribute_filter Taxonomy => selected term ids.
	 * @return array<string, string[]> Variation-attribute key => selected term slugs.
	 */
	private function resolve_attribute_filter_slugs( array $attribute_filter ): array {
		$resolved = [];
		foreach ( $attribute_filter as $taxonomy => $term_ids ) {
			$taxonomy = (string) $taxonomy;
			$term_ids = array_values( array_filter( array_map( 'absint', (array) $term_ids ) ) );
			if ( '' === $taxonomy || empty( $term_ids ) || ! taxonomy_exists( $taxonomy ) ) {
				continue;
			}
			$slugs = get_terms(
				[
					'taxonomy'   => $taxonomy,
					'include'    => $term_ids,
					'hide_empty' => false,
					'fields'     => 'slugs',
				]
			);
			if ( is_wp_error( $slugs ) || empty( $slugs ) ) {
				continue;
			}
			$resolved[ Attribute_Service::attribute_key( $taxonomy ) ] = array_values( array_map( 'strval', $slugs ) );
		}
		return $resolved;
	}
}
