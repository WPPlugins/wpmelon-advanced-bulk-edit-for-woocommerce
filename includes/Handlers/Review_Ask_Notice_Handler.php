<?php
/**
 * Admin notice for the one-time WordPress.org review ask (#447).
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\Handlers;

use WCABE_G2\Admin;
use WCABE_G2\Services\Review_Ask_Service;

defined( 'ABSPATH' ) || exit;

/**
 * Prints the review ask (Services\Review_Ask_Service) once it is due, to users
 * who can use Bulk Edit, on the Bulk Edit and Catalog Health screens and the
 * WordPress Dashboard. Never in the network admin, never on the storefront.
 * It is printed with the page, above the app, so it never opens over the grid
 * or in the middle of an edit.
 *
 * "Tell us" opens the Send feedback window on the Bulk Edit screens (#448).
 *
 * The buttons post the choice to wcabe/g2/review-ask; core's × counts as
 * "Maybe later". A failed request only means the notice shows again on the
 * next page. Without JavaScript the links still work and nothing is stored.
 *
 * The hooks are object callbacks on purpose: Pro's notice suppression on the
 * Bulk Edit screens removes `[ 'Class', 'method' ]` callbacks, and keeps
 * callbacks of WCABE_G2 objects.
 */
class Review_Ask_Notice_Handler {

	/** Script and style handle (inline only). */
	private const HANDLE = 'wcabe-g2-review-ask';

	private Review_Ask_Service $ask;

	public function __construct( ?Review_Ask_Service $ask = null ) {
		$this->ask = $ask ?? new Review_Ask_Service();
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue' ] );
		add_action( 'admin_notices', [ $this, 'print_notice' ] );
	}

	/**
	 * Whether the notice shows for this screen and user now.
	 *
	 * @param \WP_Screen|null $screen  Current screen.
	 * @param int             $user_id User.
	 * @param int             $now     Unix time.
	 */
	public function should_show( ?\WP_Screen $screen, int $user_id, int $now ): bool {
		return self::is_eligible_screen( $screen )
			&& user_can( $user_id, 'manage_woocommerce' )
			&& $this->ask->is_due( $now );
	}

	/**
	 * The Bulk Edit screens and the Dashboard, never the network admin.
	 *
	 * @param \WP_Screen|null $screen Current screen.
	 */
	public static function is_eligible_screen( ?\WP_Screen $screen ): bool {
		if ( null === $screen || $screen->in_admin( 'network' ) || is_network_admin() ) {
			return false;
		}
		return 'dashboard' === $screen->id || Admin::is_plugin_screen( $screen );
	}

	/**
	 * Enqueues the inline script and styles, only where the notice shows.
	 */
	public function enqueue(): void {
		if ( ! $this->should_show( get_current_screen(), get_current_user_id(), time() ) ) {
			return;
		}

		// Inline-only handles: wp-api-fetch carries core's REST nonce middleware.
		wp_register_script( self::HANDLE, false, [ 'wp-api-fetch' ], WCABE_G2_VERSION, true );
		wp_add_inline_script( self::HANDLE, self::script() );
		wp_enqueue_script( self::HANDLE );

		wp_register_style( self::HANDLE, false, [], WCABE_G2_VERSION );
		wp_add_inline_style( self::HANDLE, self::styles() );
		wp_enqueue_style( self::HANDLE );
	}

	public function print_notice(): void {
		echo $this->render(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render() escapes every part.
	}

	/**
	 * The notice's markup for the current screen and user, or '' when it does not show.
	 */
	public function render(): string {
		if ( ! $this->should_show( get_current_screen(), get_current_user_id(), time() ) ) {
			return '';
		}

		$later = $this->ask->can_snooze()
			? sprintf(
				'<button type="button" class="button" data-wcabe-g2-review-choice="%1$s">%2$s</button>',
				esc_attr( Review_Ask_Service::CHOICE_LATER ),
				esc_html__( 'Maybe later', 'wpmelon-advanced-bulk-edit-for-woocommerce' )
			)
			: '';

		return sprintf(
			'<div class="notice notice-info is-dismissible wcabe-g2-review-ask" data-wcabe-g2-review-ask>'
				. '<p><strong>%1$s</strong><br>%2$s</p>'
				. '<p class="wcabe-g2-review-ask__actions">'
				. '<a class="button button-primary" href="%3$s" target="_blank" rel="noopener noreferrer" data-wcabe-g2-review-choice="%4$s">%5$s</a>'
				. '%6$s'
				. '<button type="button" class="button-link" data-wcabe-g2-review-choice="%7$s">%8$s</button>'
				. '<span class="description wcabe-g2-review-ask__help">%9$s <a href="%10$s" target="_blank" rel="noopener noreferrer" data-wcabe-g2-feedback-link>%11$s</a></span>'
				. '</p></div>',
			esc_html(
				sprintf(
					/* translators: %d: the number of saved bulk edits (3). */
					_n( 'You’ve saved %d bulk edit with Advanced Bulk Edit.', 'You’ve saved %d bulk edits with Advanced Bulk Edit.', Review_Ask_Service::SAVES_TO_ASK, 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
					Review_Ask_Service::SAVES_TO_ASK
				)
			),
			esc_html__( 'If it’s saving you time, would you leave a quick review on WordPress.org? It helps other shop owners find it.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
			esc_url( Review_Ask_Service::REVIEW_URL ),
			esc_attr( Review_Ask_Service::CHOICE_REVIEW ),
			esc_html__( 'Leave a review', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
			$later,
			esc_attr( Review_Ask_Service::CHOICE_DISMISS ),
			esc_html__( 'Don’t ask again', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
			esc_html__( 'Something’s not right?', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
			esc_url( Review_Ask_Service::FEEDBACK_URL ),
			esc_html__( 'Tell us', 'wpmelon-advanced-bulk-edit-for-woocommerce' )
		);
	}

	/**
	 * Posts the choice and removes the notice. Delegated, because core adds the
	 * × button on DOM ready. The review link keeps its default action, so the
	 * review form still opens in a new tab (a middle click on it counts too);
	 * the notice goes once that has run. After core's fade (×) or the removal,
	 * a resize event lets the grid take the freed height.
	 *
	 * "Tell us" opens the Send feedback window (#448) where the app has mounted
	 * it (it marks <html> with data-wcabe-g2-feedback-ready); elsewhere (the
	 * Dashboard), with a modifier key or without JavaScript, the link opens the
	 * feedback page. It closes nothing and records no choice.
	 */
	private static function script(): string {
		return '(function(){'
			. 'function send(c){wp.apiFetch({path:"/wcabe/g2/review-ask",method:"POST",data:{choice:c}}).catch(function(){});}'
			. 'function resize(d){setTimeout(function(){window.dispatchEvent(new Event("resize"));},d);}'
			. 'function onClick(e){'
			. 'var t=e.target instanceof Element?e.target:null;if(!t){return;}'
			. 'if(e.type==="auxclick"&&(e.button!==1||!t.closest("a[data-wcabe-g2-review-choice]"))){return;}'
			. 'var n=t.closest("[data-wcabe-g2-review-ask]");if(!n){return;}'
			. 'if(t.closest(".notice-dismiss")){send("' . Review_Ask_Service::CHOICE_LATER . '");resize(400);return;}'
			. 'if(t.closest("[data-wcabe-g2-feedback-link]")){'
			. 'if(e.type==="click"&&e.button===0&&!e.metaKey&&!e.ctrlKey&&!e.shiftKey&&!e.altKey'
			. '&&document.documentElement.hasAttribute("data-wcabe-g2-feedback-ready")){'
			. 'e.preventDefault();window.dispatchEvent(new CustomEvent("wcabe-g2:open-feedback"));}'
			. 'return;}'
			. 'var b=t.closest("[data-wcabe-g2-review-choice]");if(!b){return;}'
			. 'send(b.getAttribute("data-wcabe-g2-review-choice"));'
			. 'setTimeout(function(){n.remove();resize(0);},0);'
			. '}'
			. 'document.addEventListener("click",onClick);'
			. 'document.addEventListener("auxclick",onClick);'
			. '})();';
	}

	/**
	 * Lays out the action row with WordPress's own button styles.
	 */
	private static function styles(): string {
		return '.wcabe-g2-review-ask__actions{display:flex;flex-wrap:wrap;align-items:center;gap:8px 12px}'
			. '.wcabe-g2-review-ask__help{font-size:12px}';
	}
}
