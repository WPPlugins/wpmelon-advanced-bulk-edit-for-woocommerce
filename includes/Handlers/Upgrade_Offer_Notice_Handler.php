<?php
/**
 * The Black Friday 2026 admin notice (#341).
 *
 * WordPress.org notice rules: it shows only on the plugin's own screen, only
 * during the sale, only to users who can use that screen, and only until the
 * user dismisses it. The dismissal is stored per user and never expires.
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\Handlers;

use WCABE_G2\Helpers\Upgrade_Offer;
use WCABE_G2\REST\Notices_Controller;

defined( 'ABSPATH' ) || exit;

class Upgrade_Offer_Notice_Handler {

	/** The Bulk Edit screen, the plugin's only admin screen. */
	private const SCREEN_ID = 'woocommerce_page_wcabe-g2';

	private const SCRIPT_HANDLE = 'wcabe-g2-notice-dismiss';

	public function __construct() {
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_dismiss_script' ] );
		add_action( 'admin_notices', [ $this, 'print_notice' ] );
	}

	/**
	 * Whether the notice shows. The phase is already `none` on Pro.
	 */
	public static function should_show( string $phase, ?\WP_Screen $screen, int $user_id ): bool {
		return Upgrade_Offer::PHASE_SALE === $phase
			&& null !== $screen
			&& self::SCREEN_ID === $screen->id
			&& user_can( $user_id, 'manage_woocommerce' )
			&& ! Notices_Controller::is_dismissed( $user_id, Upgrade_Offer::NOTICE_ID );
	}

	/**
	 * Persists core's × button. Core removes the notice itself; a failed
	 * request only means it shows again on the next page load.
	 */
	public function enqueue_dismiss_script(): void {
		if ( ! self::should_show( Upgrade_Offer::current_phase(), get_current_screen(), get_current_user_id() ) ) {
			return;
		}

		// Inline-only handle: wp-api-fetch carries core's REST nonce middleware.
		wp_register_script( self::SCRIPT_HANDLE, false, [ 'wp-api-fetch' ], WCABE_G2_VERSION, true );
		wp_add_inline_script( self::SCRIPT_HANDLE, self::dismiss_script() );
		wp_enqueue_script( self::SCRIPT_HANDLE );
	}

	public function print_notice(): void {
		echo $this->render( Upgrade_Offer::current_phase() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render() escapes every part.
	}

	/**
	 * The notice's markup for the current screen and user, or '' when it does not show.
	 */
	public function render( string $phase ): string {
		if ( ! self::should_show( $phase, get_current_screen(), get_current_user_id() ) ) {
			return '';
		}

		return sprintf(
			'<div class="notice notice-info is-dismissible" data-wcabe-g2-notice="%1$s"><p>%2$s</p><p><a class="button button-primary" href="%3$s" target="_blank" rel="noopener noreferrer">%4$s</a></p></div>',
			esc_attr( Upgrade_Offer::NOTICE_ID ),
			esc_html( Upgrade_Offer::notice_text() ),
			esc_url( Upgrade_Offer::campaign_url( Upgrade_Offer::PRICING_URL, 'admin-notice', 'sale-notice' ) ),
			esc_html( Upgrade_Offer::notice_button() )
		);
	}

	/**
	 * Delegated, because core adds the × button on DOM ready. After core's fade
	 * and slide (about 200 ms) a resize event lets the grid take the freed height.
	 */
	private static function dismiss_script(): string {
		return 'document.addEventListener("click",function(e){'
			. 'var b=e.target instanceof Element?e.target.closest(".notice-dismiss"):null;'
			. 'var n=b?b.closest("[data-wcabe-g2-notice]"):null;'
			. 'if(!n){return;}'
			. 'wp.apiFetch({path:"/wcabe/g2/notices/dismiss",method:"POST",data:{notice:n.getAttribute("data-wcabe-g2-notice")}}).catch(function(){});'
			. 'setTimeout(function(){window.dispatchEvent(new Event("resize"));},400);'
			. '});';
	}
}
