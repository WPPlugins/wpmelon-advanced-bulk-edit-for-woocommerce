<?php
/**
 * The Catalog Health widget on the WordPress Dashboard (#371).
 *
 * @package WCABE_G2\Handlers
 */

namespace WCABE_G2\Handlers;

use WCABE_G2\Services\Health_Scan_Service;
use WCABE_G2\Services\Health_Score;

defined( 'ABSPATH' ) || exit;

/**
 * A Dashboard widget with the stored Catalog Health result (design §8.6): the
 * score and its band, the three problems that weigh most on it, when the scan
 * ran, and a link to the screen. Plain PHP from the stored options: it never
 * scans, and it prints no script. Only for users who can open the screen.
 */
class Catalog_Health_Widget_Handler {

	public const WIDGET_ID = 'wcabe_g2_catalog_health';

	/** Problems listed at most. */
	public const TOP = 3;

	public function __construct() {
		add_action( 'wp_dashboard_setup', [ $this, 'register' ] );
	}

	public function register(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		wp_add_dashboard_widget(
			self::WIDGET_ID,
			esc_html__( 'Catalog Health', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
			[ $this, 'render' ]
		);
	}

	public function render(): void {
		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- render_html() escapes every part.
		$checks = Health_Scan_Service::checks_with_results();
		echo self::render_html(
			$checks,
			Health_Scan_Service::score(),
			admin_url( 'admin.php?page=' . \WCABE_G2\Admin::HEALTH_PAGE ),
			time(),
			Health_Scan_Service::extra_scores( $checks )
		);
		// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * The widget's markup.
	 *
	 * @param array<int, array<string, mixed>> $checks Health_Scan_Service::checks_with_results().
	 * @param array<string, mixed>             $score  Health_Score::compute() of them.
	 * @param string                           $url    The Catalog Health screen.
	 * @param int                              $now    Unix time, for "Last scanned … ago".
	 * @param array<string, array<string, mixed>> $extra_scores Health_Scan_Service::extra_scores(): one
	 *                                                         line each under the list (Pro's Feed readiness, #372).
	 * @return string Escaped HTML.
	 */
	public static function render_html( array $checks, array $score, string $url, int $now, array $extra_scores = [] ): string {
		$link = '<p style="margin:12px 0 0;"><a href="' . esc_url( $url ) . '">'
			. esc_html__( 'Open Catalog Health', 'wpmelon-advanced-bulk-edit-for-woocommerce' ) . '</a></p>';

		$has_result = false;
		foreach ( $checks as $check ) {
			$has_result = $has_result || is_array( $check['result'] ?? null );
		}
		if ( ! $has_result ) {
			return '<div class="wcabe-g2-health-widget">'
				. '<p style="margin:0;"><strong>' . esc_html__( 'Run your first catalog check', 'wpmelon-advanced-bulk-edit-for-woocommerce' ) . '</strong></p>'
				. '<p style="margin:4px 0 0;">' . esc_html__( 'Catalog Health checks your products for missing prices, negative stock, missing images and more, and gives your catalog a score.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ) . '</p>'
				. $link . '</div>';
		}

		// The Dashboard has none of the plugin's CSS tokens: plain hex colours here
		// (the screen's success / warning / error dark shades), never WP admin blue.
		$bands = [
			'good'      => [ __( 'Good', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), '#059669' ],
			'attention' => [ __( 'Needs attention', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), '#d97706' ],
			'poor'      => [ __( 'Poor', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), '#dc2626' ],
		];
		$band       = is_string( $score['band'] ?? null ) && isset( $bands[ $score['band'] ] ) ? $bands[ $score['band'] ] : null;
		$value      = is_int( $score['score'] ?? null ) ? (string) $score['score'] : '—';
		$counted    = (int) ( $score['counted'] ?? 0 );
		$considered = (int) ( $score['considered'] ?? 0 );

		$html  = '<div class="wcabe-g2-health-widget">';
		$html .= '<div style="display:flex;align-items:center;gap:12px;">';
		$html .= '<span style="font-size:28px;font-weight:600;line-height:1;padding-left:10px;border-left:4px solid ' . esc_attr( $band ? $band[1] : '#94a3b8' ) . ';">' . esc_html( $value ) . '</span>';
		$html .= '<span><strong>' . esc_html( $band ? $band[0] : __( 'No score yet', 'wpmelon-advanced-bulk-edit-for-woocommerce' ) ) . '</strong><br>';
		if ( $counted > 0 && $counted < $considered ) {
			$html .= esc_html(
				sprintf(
					/* translators: 1: checks counted, 2: checks that apply */
					__( 'Based on %1$d of %2$d checks.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
					$counted,
					$considered
				)
			) . ' ';
		}
		$scanned = self::last_scanned( $checks );
		if ( null !== $scanned ) {
			$html .= esc_html(
				sprintf(
					/* translators: %s: a time span, e.g. "3 hours" */
					__( 'Last scanned %s ago.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
					human_time_diff( $scanned, max( $scanned, $now ) )
				)
			);
		}
		$html .= '</span></div>';

		$top = self::top_problems( $checks );
		if ( empty( $top ) ) {
			// "No problems" only when every check that applies was counted: a slow,
			// failed or not-yet-counted check is never reported as passed (like the screen).
			if ( 0 === $considered ) {
				$message = __( 'Every check is muted or does not apply to this store.', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
			} elseif ( $counted === $considered ) {
				$message = __( 'No problems found.', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
			} else {
				$message = __( 'No problems among the checks counted so far. Some checks could not be counted.', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
			}
			$html .= '<p style="margin:12px 0 0;">' . esc_html( $message ) . '</p>';
		} else {
			$html .= '<ul style="margin:12px 0 0;">';
			foreach ( $top as $check ) {
				// Wraps in a narrow Dashboard column rather than clipping the count.
				$html .= '<li style="display:flex;flex-wrap:wrap;justify-content:space-between;column-gap:8px;margin:0 0 6px;">'
					. '<span>' . esc_html( (string) $check['label'] ) . '</span>'
					. '<span style="color:#50575e;">' . esc_html( self::count_label( $check['result'] ) ) . '</span>'
					. '</li>';
			}
			$html .= '</ul>';
		}

		foreach ( $extra_scores as $extra ) {
			if ( ! is_array( $extra ) || ! is_int( $extra['score'] ?? null ) || ! is_string( $extra['label'] ?? null ) ) {
				continue;
			}
			$html .= '<p style="margin:8px 0 0;"><a href="' . esc_url( $url ) . '">' . esc_html(
				sprintf(
					/* translators: 1: a score's name, e.g. "Feed readiness", 2: the score, 0–100 */
					__( '%1$s: %2$d', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
					$extra['label'],
					$extra['score']
				)
			) . '</a></p>';
		}

		return $html . $link . '</div>';
	}

	/**
	 * The problems that weigh most on the score (w·√s, Health_Score::weight_of()):
	 * unmuted checks counted fine with at least one product, largest first, ties in
	 * registry order. Core checks only (#372, owner's decision), so the list agrees
	 * with the score and its band; an extension's own score has its own line.
	 *
	 * @param array<int, array<string, mixed>> $checks
	 * @param int                              $count  How many (the widget shows TOP; the get-catalog-health ability asks for its own, #438).
	 * @return array<int, array<string, mixed>>
	 */
	public static function top_problems( array $checks, int $count = self::TOP ): array {
		$ranked = [];
		foreach ( array_values( $checks ) as $order => $check ) {
			$result = is_array( $check['result'] ?? null ) ? $check['result'] : [];
			if ( 'core' !== ( $check['pack'] ?? null ) || ! empty( $check['muted'] ) || 'ok' !== ( $result['status'] ?? null ) || (int) ( $result['count'] ?? 0 ) <= 0 ) {
				continue;
			}
			$ranked[] = [
				'weight' => Health_Score::weight_of(
					[
						'severity'   => $check['severity'] ?? '',
						'muted'      => false,
						'status'     => 'ok',
						'count'      => $result['count'] ?? 0,
						'population' => $result['population'] ?? 0,
					]
				),
				'order'  => $order,
				'check'  => $check,
			];
		}
		usort(
			$ranked,
			static fn( array $a, array $b ): int => [ $b['weight'], $a['order'] ] <=> [ $a['weight'], $b['order'] ]
		);
		return array_map( static fn( array $r ): array => $r['check'], array_slice( $ranked, 0, max( 0, $count ) ) );
	}

	/**
	 * When the stored result was taken: the oldest scan time of the unmuted
	 * checks with a stored result, whatever its status (the screen's "Last
	 * scanned", lastScannedAt()), or null when there is none.
	 *
	 * @param array<int, array<string, mixed>> $checks
	 */
	public static function last_scanned( array $checks ): ?int {
		$times = [];
		foreach ( $checks as $check ) {
			if ( empty( $check['muted'] ) && isset( $check['result']['scanned_at'] ) ) {
				$times[] = (int) $check['result']['scanned_at'];
			}
		}
		return empty( $times ) ? null : min( $times );
	}

	/**
	 * "12 products, including 31 variations" / "1 product".
	 *
	 * @param array<string, mixed> $result A stored result.
	 */
	private static function count_label( array $result ): string {
		$count      = (int) ( $result['count'] ?? 0 );
		$variations = (int) ( $result['variations'] ?? 0 );
		/* translators: %s: number of products */
		$products = sprintf( _n( '%s product', '%s products', $count, 'wpmelon-advanced-bulk-edit-for-woocommerce' ), number_format_i18n( $count ) );
		if ( $variations <= 0 ) {
			return $products;
		}
		return sprintf(
			/* translators: 1: "12 products", 2: number of variations */
			_n( '%1$s, including %2$s variation', '%1$s, including %2$s variations', $variations, 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
			$products,
			number_format_i18n( $variations )
		);
	}
}
