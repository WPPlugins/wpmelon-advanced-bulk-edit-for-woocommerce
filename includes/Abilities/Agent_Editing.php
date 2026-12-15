<?php
/**
 * Whether agents can change products on this site, in plain words (#438,
 * design §6.3, §10).
 *
 * Free registers no editing ability: changing products through an agent needs
 * Pro, which adds a preview before every change and an undo after. Free says
 * so in describe-fields' answer and in the next-step line of the read
 * abilities: an informational line, never a locked tool (WP.org trialware
 * rule; CLAUDE.md's `<FeatureName>Upsell` pattern). Pro replaces the block
 * through `wcabe_g2_agent_editing` once its abilities exist (B3).
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\Abilities;

use WCABE_G2\Helpers\Upgrade_Offer;

defined( 'ABSPATH' ) || exit;

class Agent_Editing {

	/**
	 * The editing block of describe-fields.
	 *
	 * @return array<string, mixed>
	 */
	public static function info(): array {
		$pro  = defined( 'WCABE_G2_PRO' ) && WCABE_G2_PRO;
		$info = [
			'available'         => false,
			'history_recording' => null,
			'new_terms'         => false,
			'message'           => $pro
				? __( "Changing products through an AI agent isn't available in this version of Advanced Bulk Edit Pro. The store owner can update the plugin.", 'wpmelon-advanced-bulk-edit-for-woocommerce' )
				/* translators: %s: upgrade link */
				: sprintf( __( 'This store uses the free version of Advanced Bulk Edit. You can find products and check the catalog. Changing products through an AI agent needs Advanced Bulk Edit Pro: it shows a preview of every change before anything is saved, and every change can be undone. The store owner can upgrade here: %s', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), self::upgrade_url( 'describe-fields' ) ),
			'upgrade_url'       => $pro ? null : self::upgrade_url( 'describe-fields' ),
		];

		/**
		 * Filter what the agent abilities say about changing products here (#438).
		 * Pro sets `available` true once its editing abilities exist, with
		 * `history_recording`, `max_rows` and `token_minutes` (B3).
		 *
		 * @param array<string, mixed> $info `available`, `history_recording`, `new_terms`, `message`, `upgrade_url`.
		 */
		$filtered = apply_filters( 'wcabe_g2_agent_editing', $info );
		if ( ! is_array( $filtered ) || ! is_bool( $filtered['available'] ?? null ) || ! is_string( $filtered['message'] ?? null )
			|| ! ( null === ( $filtered['upgrade_url'] ?? null ) || is_string( $filtered['upgrade_url'] ) ) ) {
			return $info;
		}
		return $filtered;
	}

	/**
	 * Whether agents can change products here.
	 *
	 * @return bool
	 */
	public static function available(): bool {
		return ! empty( self::info()['available'] );
	}

	/**
	 * The next-step line a read ability ends with when its useful next step
	 * would be an edit.
	 *
	 * @param string $ability        The ability's slug (kept for B3's callers).
	 * @param string $when_available The line when editing is available.
	 * @return string
	 */
	public static function edit_pointer( string $ability, string $when_available ): string {
		if ( self::available() ) {
			return $when_available;
		}
		if ( defined( 'WCABE_G2_PRO' ) && WCABE_G2_PRO ) {
			return __( "Changing products through an AI agent isn't available in this version of the plugin.", 'wpmelon-advanced-bulk-edit-for-woocommerce' );
		}
		// The link lives in describe-fields only, so an agent does not repeat it
		// in every answer.
		return __( 'Changing products through an AI agent needs Advanced Bulk Edit Pro (preview before every change, undo after). describe-fields has the link for the store owner.', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
	}

	/**
	 * The pricing page with our own campaign tags (never the sale's).
	 *
	 * @param string $content The ability's slug.
	 * @return string
	 */
	public static function upgrade_url( string $content ): string {
		return add_query_arg(
			[
				'utm_source'  => 'wpmelon-bulk-edit',
				'utm_medium'  => 'agent',
				'utm_content' => sanitize_key( $content ),
			],
			Upgrade_Offer::PRICING_URL
		);
	}
}
