<?php
/**
 * The Catalog Health score.
 *
 * @package WCABE_G2\Services
 */

namespace WCABE_G2\Services;

defined( 'ABSPATH' ) || exit;

/**
 * The 0–100 Catalog Health score (design §7), a pure function of the scan's
 * rows. Its TypeScript twin is computeHealthScore() in utils/health-score.ts;
 * both are pinned by tests/fixtures/health-score/*.json (release-gating), so
 * the screen, the Dashboard widget and the digest show the same number.
 *
 * Score = round( 100 × ( 1 − Σ wᵢ·√sᵢ / Σ wᵢ ) ) over the counted checks of one
 * pack, wᵢ = 3 / 2 / 1 by severity, sᵢ = affected / population; capped at 89
 * while any counted critical check has a hit. A check is counted when it is not
 * muted, applies (status not `na`), counted fine (status `ok`) and has a
 * population. The sum runs in check order so both languages add the same floats.
 */
class Health_Score {

	public const WEIGHTS = [
		'critical' => 3,
		'warning'  => 2,
		'notice'   => 1,
	];

	/** The highest score while a critical check has a hit. */
	public const CRITICAL_CAP = 89;

	/**
	 * @param array<int, array{severity: string, pack: string, muted?: bool, status?: string|null, count?: int|null, population?: int|null}> $checks
	 *        The checks in registry order, each with its scan result (or none).
	 * @param string $pack The pack the score is for ('core' for the Catalog score).
	 * @return array{score: int|null, band: string|null, counted: int, considered: int, capped: bool}
	 *         `considered` is the checks that apply and are not muted; `counted` those
	 *         that took part. `score` and `band` are null when none took part.
	 */
	public static function compute( array $checks, string $pack = 'core' ): array {
		$weights    = 0;
		$penalty    = 0.0;
		$counted    = 0;
		$considered = 0;
		$critical   = false;

		foreach ( $checks as $check ) {
			if ( ( $check['pack'] ?? '' ) !== $pack || ! empty( $check['muted'] ) ) {
				continue;
			}
			$status = $check['status'] ?? null;
			if ( 'na' === $status ) {
				continue;
			}
			++$considered;

			$population = (int) ( $check['population'] ?? 0 );
			$weight     = self::WEIGHTS[ $check['severity'] ?? '' ] ?? 0;
			if ( 'ok' !== $status || $population <= 0 || 0 === $weight ) {
				continue;
			}
			++$counted;

			$affected = max( 0, min( (int) ( $check['count'] ?? 0 ), $population ) );
			$weights += $weight;
			$penalty += $weight * sqrt( $affected / $population );
			if ( 'critical' === $check['severity'] && $affected > 0 ) {
				$critical = true;
			}
		}

		if ( 0 === $counted ) {
			return [
				'score'      => null,
				'band'       => null,
				'counted'    => 0,
				'considered' => $considered,
				'capped'     => false,
			];
		}

		// Half up by floor( x + 0.5 ), not round(): before PHP 8.4 round() pre-rounds
		// (57.49999999999999 → 58), and the TypeScript twin must agree on every host.
		$score  = (int) floor( 100 * ( 1 - $penalty / $weights ) + 0.5 );
		$capped = $critical && $score > self::CRITICAL_CAP;
		if ( $capped ) {
			$score = self::CRITICAL_CAP;
		}

		return [
			'score'      => $score,
			'band'       => self::band( $score ),
			'counted'    => $counted,
			'considered' => $considered,
			'capped'     => $capped,
		];
	}

	/** good (90–100), attention (70–89) or poor (0–69). */
	public static function band( int $score ): string {
		if ( $score >= 90 ) {
			return 'good';
		}
		return $score >= 70 ? 'attention' : 'poor';
	}

	/**
	 * A counted check's share of the penalty, w·√s, for ranking the "top
	 * problems" (the Dashboard widget, the digest). 0 for anything not counted.
	 *
	 * @param array<string, mixed> $check As for compute().
	 */
	public static function weight_of( array $check ): float {
		$population = (int) ( $check['population'] ?? 0 );
		$weight     = self::WEIGHTS[ $check['severity'] ?? '' ] ?? 0;
		if ( ! empty( $check['muted'] ) || 'ok' !== ( $check['status'] ?? null ) || $population <= 0 ) {
			return 0.0;
		}
		$affected = max( 0, min( (int) ( $check['count'] ?? 0 ), $population ) );
		return $weight * sqrt( $affected / $population );
	}
}
