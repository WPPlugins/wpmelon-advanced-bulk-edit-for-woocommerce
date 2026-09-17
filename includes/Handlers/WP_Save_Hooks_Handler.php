<?php
/**
 * Fires the WordPress post-save hook pipeline after WCABE saves a product.
 *
 * WHY THIS EXISTS
 *
 * WCABE saves go through the WooCommerce CRUD layer ($product->save()). For a
 * meta-backed change — price, stock, SKU, custom meta — WC_Product_Data_Store_CPT
 * deliberately skips wp_update_post() and writes post meta directly, so the
 * WordPress post-save pipeline (save_post & friends) never runs. WooCommerce's own
 * REST API behaves identically; the admin's quick/bulk edit screens do not, because
 * they route through wp_update_post().
 *
 * Third-party sync and field-derivation plugins overwhelmingly listen on that
 * WordPress pipeline, so from their point of view a WCABE price edit never happened.
 * This handler closes that gap, opt-in via the `trigger_wp_save_hooks` setting
 * (default OFF — it wakes arbitrary third-party code, so it is the site owner's call).
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\Handlers;

use WCABE_G2\REST\Settings_Controller;

defined( 'ABSPATH' ) || exit;

class WP_Save_Hooks_Handler {

	/**
	 * G2 change keys that WooCommerce's PRODUCT data store persists via wp_update_post()
	 * BEFORE it fires the native save hooks.
	 *
	 * Derived from the array_intersect() list in WC_Product_Data_Store_CPT::update() —
	 * but narrowed to props that wp_update_post() actually WRITES, which is the property
	 * that matters here (see the "final state" note on should_suppress()). WC's list is
	 * `description, short_description, name, parent_id, reviews_allowed, status,
	 * menu_order, date_created, date_modified, slug, post_password`; the entries below
	 * are the ones that also exist in G2's change vocabulary (Product_Service::apply_field_change).
	 */
	private const CORE_POST_FIELDS_PRODUCT = [
		'name',
		'slug',
		'status',
		'menu_order',
		'description',
		'short_description',
		'date_created',
	];

	/**
	 * Same, for WC_Product_Variation_Data_Store_CPT::update().
	 *
	 * TWO deliberate differences from the product list — do not "unify" these:
	 *
	 * 1. `description` is ABSENT. Variations store their description as _variation_description
	 *    POST META, written after the native fire, not as post_content. A variation save of
	 *    { status, description } fires the native hooks for `status` while the old description
	 *    is still stored; suppressing our own fire there would leave listeners looking at
	 *    stale data forever.
	 * 2. `attributes` is ABSENT even though it IS in WC's trigger list. It triggers the native
	 *    fire (it feeds post_excerpt via the attribute summary) but the real attribute data is
	 *    written afterwards by update_attributes(). Trigger list != persisted-before-fire list.
	 */
	private const CORE_POST_FIELDS_VARIATION = [
		'name',
		'status',
		'menu_order',
		'date_created',
	];

	/**
	 * Data store classes whose native-fire ordering the constants above describe.
	 *
	 * A product using any other data store (a third-party store, or a future WC one)
	 * gets NO suppression — see should_suppress().
	 */
	private const KNOWN_DATA_STORES = [
		'WC_Product_Data_Store_CPT'           => self::CORE_POST_FIELDS_PRODUCT,
		'WC_Product_Variation_Data_Store_CPT' => self::CORE_POST_FIELDS_VARIATION,
	];

	/**
	 * Hooks we fire, in WordPress's own order.
	 *
	 * Used both for firing and — as the set of hooks to detect re-entrancy against —
	 * in currently_in_native_save_pipeline().
	 */
	private const PIPELINE_HOOKS = [ 'save_post', 'wp_insert_post', 'wp_after_insert_post' ];

	/**
	 * Armed save cycles, innermost last (LIFO).
	 *
	 * Static, not per-instance: Product_Service tears cycles down through the static
	 * finish_cycle() below, and the handler instance lives in Main and is not reachable
	 * from there. Frames: [ 'token' => string, 'post_id' => int, 'native_fired' => bool ].
	 *
	 * @var array<int, array{token: string, post_id: int, native_fired: bool}>
	 */
	private static array $stack = [];

	/** True only while THIS handler is firing its manual hook set. */
	private static bool $dispatching = false;

	public function __construct() {
		// Registered unconditionally; the setting is read at fire time, matching
		// Image_Cleanup_Handler / Debug_Trace_Handler. A site that flips the toggle
		// takes effect on the next save, with no re-registration.
		add_action( 'save_post', [ $this, 'record_native_save_post' ], 10, 1 );
		add_action( 'wcabe_g2_before_product_save', [ $this, 'arm_cycle' ], 10, 5 );
		add_action( 'wcabe_g2_after_product_save', [ $this, 'maybe_fire_wp_save_hooks' ], 10, 5 );
	}

	/**
	 * Note that WordPress fired save_post natively for the innermost armed cycle.
	 *
	 * Attribution is to the TOP frame rather than by matching post id across the whole
	 * stack: save_post carries no cycle token, and cycles nest strictly LIFO, so the
	 * innermost armed cycle is the one whose $product->save() is on the stack right now.
	 *
	 * @param int $post_id Post being saved.
	 */
	public function record_native_save_post( $post_id ): void {
		if ( empty( self::$stack ) ) {
			return;
		}

		$top = array_key_last( self::$stack );

		if ( self::$stack[ $top ]['post_id'] === (int) $post_id ) {
			self::$stack[ $top ]['native_fired'] = true;
		}
	}

	/**
	 * Arm a save cycle.
	 *
	 * @param \WC_Product $product        Product about to be saved.
	 * @param array       $changes        Requested change set (G2 field vocabulary).
	 * @param array       $allowed_fields Effective allowlist (unused here).
	 * @param array       $context        Per-save context (unused here).
	 * @param string      $save_token     Opaque cycle id.
	 */
	public function arm_cycle( $product, $changes = [], $allowed_fields = [], $context = [], $save_token = '' ): void {
		if ( ! $product instanceof \WC_Product || '' === $save_token ) {
			return;
		}

		self::$stack[] = [
			'token'        => $save_token,
			'post_id'      => $product->get_id(),
			'native_fired' => false,
		];
	}

	/**
	 * Tear down a save cycle. Called from Product_Service's finally, on every exit path.
	 *
	 * Removes ONLY the frame carrying this token. Never by post id: an outer save of
	 * product 123 whose listener runs a nested, validation-failing update of product 123
	 * ends that nested cycle without ever arming a frame — removing "the frame for 123"
	 * there would disarm the outer cycle and corrupt its native-fire bookkeeping.
	 *
	 * @param string $save_token Opaque cycle id.
	 */
	public static function finish_cycle( string $save_token ): void {
		foreach ( self::$stack as $index => $frame ) {
			if ( $frame['token'] === $save_token ) {
				unset( self::$stack[ $index ] );
				// Re-index so array_key_last() keeps meaning "innermost frame".
				self::$stack = array_values( self::$stack );
				return;
			}
		}
	}

	/**
	 * Reset all handler state. Test seam only (mirrors Attribute_Save_Handler::clear_cache()).
	 */
	public static function reset_state(): void {
		self::$stack       = [];
		self::$dispatching = false;
	}

	/**
	 * Number of armed cycles. Test seam only — lets tests assert no frame leaked.
	 */
	public static function armed_cycle_count(): int {
		return count( self::$stack );
	}

	/**
	 * Fire the WordPress post-save pipeline for a just-saved product, if warranted.
	 *
	 * @param \WC_Product   $product     Product that was saved.
	 * @param array         $changes     Requested change set (G2 field vocabulary).
	 * @param array         $context     Per-save context (unused here).
	 * @param \WP_Post|null $post_before Pre-save post snapshot.
	 * @param string        $save_token  Opaque cycle id.
	 */
	public function maybe_fire_wp_save_hooks( $product, $changes = [], $context = [], $post_before = null, $save_token = '' ): void {
		if ( ! $product instanceof \WC_Product ) {
			return;
		}

		// Peek only — removal belongs exclusively to finish_cycle(). A missing frame
		// (nothing armed this cycle) is treated as "native never fired", which is the
		// conservative reading: it can only lead to firing, never to suppressing.
		$frame        = $this->find_frame( $save_token );
		$native_fired = $frame['native_fired'] ?? false;

		$enabled = (bool) Settings_Controller::get( 'trigger_wp_save_hooks' );

		/**
		 * Force the WordPress save-hook pipeline on or off for a single product.
		 *
		 * @param bool        $enabled Whether the pipeline will be fired.
		 * @param \WC_Product $product Product that was saved.
		 * @param array       $changes Requested change set.
		 */
		if ( ! apply_filters( 'wcabe_g2_trigger_wp_save_hooks', $enabled, $product, $changes ) ) {
			return;
		}

		$post_type = $product->is_type( 'variation' ) ? 'product_variation' : 'product';

		// Re-entrancy, guard 1: a listener we woke is saving again, through us.
		if ( self::$dispatching ) {
			return;
		}

		// Re-entrancy, guard 2: we are running inside somebody else's save pipeline —
		// including WordPress's own. Checking save_post alone is NOT enough: WP fires
		// save_post_{$post_type} BEFORE generic save_post, so a listener on a NATIVE
		// save_post_product that triggers a WCABE save would see $dispatching false and
		// doing_action('save_post') false, and we would re-fire save_post_product from
		// inside save_post_product.
		if ( $this->currently_in_native_save_pipeline( $post_type ) ) {
			return;
		}

		if ( $this->should_suppress( $product, $changes, $native_fired ) ) {
			return;
		}

		// Re-read: a listener earlier in this cycle may have deleted the product.
		$post = get_post( $product->get_id() );
		if ( ! $post instanceof \WP_Post ) {
			return;
		}

		self::$dispatching = true;

		try {
			// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Deliberately re-firing WordPress core's native post-save hooks (the entire purpose of this handler, opt-in via the trigger_wp_save_hooks setting) so third-party listeners see WCABE saves. These are core hook names, not plugin-invented ones.
			do_action( "save_post_{$post->post_type}", $post->ID, $post, true );
			do_action( 'save_post', $post->ID, $post, true );
			do_action( 'wp_insert_post', $post->ID, $post, true );
			// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

			// WordPress's own helper, not a bare do_action: it re-fetches the post and
			// bails if one of the three hooks above deleted it. Passing the ID rather
			// than $post is load-bearing — get_post( WP_Post ) short-circuits and returns
			// the same stale instance, which would defeat both the refresh and the check.
			wp_after_insert_post( $post->ID, true, $post_before );
		} finally {
			self::$dispatching = false;
		}
	}

	/**
	 * Whether WordPress already announced this save's FINAL state natively.
	 *
	 * The invariant this protects is "listeners see final data", NOT "hooks fire exactly
	 * once". WooCommerce calls wp_update_post() — firing the native hooks — BEFORE it
	 * writes post meta, terms and attributes. So on a mixed { name, regular_price } save,
	 * native listeners run while the OLD price is still stored. Suppressing our fire there
	 * would leave the new price permanently unannounced.
	 *
	 * We therefore suppress only when every changed field was already persisted by the
	 * wp_update_post() call that produced the native fire. Both ways of getting this wrong
	 * are safe in the same direction: an unrecognised field, or an unrecognised data store,
	 * means we fire a second time with correct final data (harmless — WP core flows fire
	 * save_post more than once per request routinely), never that we stay silent about it.
	 *
	 * @param \WC_Product $product      Product that was saved.
	 * @param array       $changes      Requested change set (G2 field vocabulary).
	 * @param bool        $native_fired Whether save_post fired natively during this cycle.
	 * @return bool
	 */
	private function should_suppress( \WC_Product $product, array $changes, bool $native_fired ): bool {
		if ( ! $native_fired ) {
			return false;
		}

		$store_class = $product->get_data_store()->get_current_class_name();
		if ( ! isset( self::KNOWN_DATA_STORES[ $store_class ] ) ) {
			return false;
		}

		$core_fields = self::KNOWN_DATA_STORES[ $store_class ];

		foreach ( array_keys( $changes ) as $field ) {
			if ( ! in_array( $field, $core_fields, true ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether a save-pipeline hook for this post type is currently executing.
	 *
	 * @param string $post_type Post type of the product being saved.
	 * @return bool
	 */
	private function currently_in_native_save_pipeline( string $post_type ): bool {
		if ( doing_action( "save_post_{$post_type}" ) ) {
			return true;
		}

		foreach ( self::PIPELINE_HOOKS as $hook ) {
			if ( doing_action( $hook ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Find the frame for a cycle token.
	 *
	 * @param string $save_token Opaque cycle id.
	 * @return array{token: string, post_id: int, native_fired: bool}|null
	 */
	private function find_frame( string $save_token ): ?array {
		foreach ( self::$stack as $frame ) {
			if ( $frame['token'] === $save_token ) {
				return $frame;
			}
		}

		return null;
	}
}
