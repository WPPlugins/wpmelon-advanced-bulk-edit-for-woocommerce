<?php
/**
 * The one-time WordPress.org review ask (#447).
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\Services;

defined( 'ABSPATH' ) || exit;

/**
 * Asks the store owner for a WordPress.org review once, after a real success:
 * the third saved bulk edit on the site (plan decision D9, the same behaviour
 * as Product Customization Fields' ask).
 *
 * A saved bulk edit is a grid save in which at least one product saved
 * (`POST products/batch`, once per save however many chunks carry its
 * `batch_id`), or an "All matching products" edit started from the screen
 * (`POST bulk-jobs/{id}/apply`) that finishes with at least one item applied.
 * AI agent edits, History undo and restore never use those routes, so they
 * never count. Only saves made since this version count.
 *
 * State is one per-site option, so on multisite each site is asked on its own
 * and a choice made by one manager holds for the site:
 *
 *   saves      saved bulk edits counted so far (stops at SAVES_TO_ASK)
 *   recent     the last counted keys (md5 of save:<batch_id> or job:<uuid>)
 *   jobs       the screen-started bulk jobs waiting to finish
 *   started    when the ask started (Unix time), 0 before
 *   show_after the notice shows from then on (started, or the end of a snooze)
 *   snoozed    1 once "Maybe later" was chosen
 *   done       '' while open; reviewed, dismissed or later once closed for good
 *
 * Once started, counting returns after one autoloaded option read. No request
 * leaves the site: the notice's buttons post to our own REST route
 * (Review_Ask_Controller) and its links are plain links.
 */
class Review_Ask_Service {

	/** Per-site option holding the state, removed by uninstall.php. */
	public const OPTION = 'wcabe_g2_review_ask';

	/** The saved bulk edit that starts the ask. */
	public const SAVES_TO_ASK = 3;

	/** How long "Maybe later" hides the notice. */
	public const SNOOZE = 14 * DAY_IN_SECONDS;

	/**
	 * The plugin's review form on WordPress.org (Pro users review the same
	 * plugin: Pro is the WordPress.org plugin plus pro/).
	 */
	public const REVIEW_URL = 'https://wordpress.org/support/plugin/wpmelon-advanced-bulk-edit-for-woocommerce/reviews/#new-post';

	/** "Something's not right? Tell us": WPMelon's feedback desk, through a short link wpmelon.com can re-point. */
	public const FEEDBACK_URL = 'https://wpmelon.com/r/feedback';

	public const CHOICE_REVIEW  = 'review';
	public const CHOICE_LATER   = 'later';
	public const CHOICE_DISMISS = 'dismiss';

	/** How many counted keys are kept, so the chunks of one save count once. */
	private const RECENT_MAX = 10;

	/** How many screen-started bulk jobs are remembered until they finish. */
	private const JOBS_MAX = 5;

	/**
	 * Count a saved bulk edit. Never throws: a count must not fail a save.
	 *
	 * @param string|null $key An id shared by every request of one save (stored hashed, so its length is
	 *                         bounded), or null to count the request on its own.
	 * @param int         $now Unix time.
	 * @return bool Whether it was counted (false once started, or for a key already counted).
	 */
	public function count_save( ?string $key, int $now ): bool {
		try {
			$state = $this->state();
			if ( $state['started'] > 0 ) {
				return false;
			}
			if ( null !== $key ) {
				$key = md5( $key );
				if ( in_array( $key, $state['recent'], true ) ) {
					return false;
				}
				$state['recent'][] = $key;
				$state['recent']   = array_slice( $state['recent'], -self::RECENT_MAX );
			}
			++$state['saves'];
			if ( $state['saves'] >= self::SAVES_TO_ASK ) {
				$state['started']    = $now;
				$state['show_after'] = $now;
				$state['recent']     = [];
				$state['jobs']       = [];
			}
			update_option( self::OPTION, $state, true );
			return true;
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Remember a bulk job started from the screen, so its finish counts
	 * (on_job_step()). Called before the apply starts: the apply kicks WP-Cron,
	 * which may finish a small job before the request that started it returns.
	 *
	 * @param string $uuid Job uuid.
	 */
	public function watch_job( string $uuid ): void {
		try {
			$state = $this->state();
			if ( $state['started'] > 0 || '' === $uuid || in_array( $uuid, $state['jobs'], true ) ) {
				return;
			}
			$state['jobs'][] = $uuid;
			$state['jobs']   = array_slice( $state['jobs'], -self::JOBS_MAX );
			update_option( self::OPTION, $state, true );
		} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
			// A job that is not remembered is only not counted.
		}
	}

	/**
	 * Forget a job whose apply was refused (not the owner, not ready, or a
	 * `wcabe_g2_bulk_job_before_apply` refusal): no person started it.
	 *
	 * @param string $uuid Job uuid.
	 */
	public function unwatch_job( string $uuid ): void {
		try {
			$state = $this->state();
			if ( ! in_array( $uuid, $state['jobs'], true ) ) {
				return;
			}
			$state['jobs'] = array_values( array_diff( $state['jobs'], [ $uuid ] ) );
			update_option( self::OPTION, $state, true );
		} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
			// A job left remembered counts only if it later finishes.
		}
	}

	/**
	 * `wcabe_g2_bulk_job_after_step` listener: a remembered job that a step left
	 * `done` with at least one item applied counts once. A cancelled or failed
	 * job stays remembered, so a resume that finishes it counts then. Reads
	 * nothing more for a job it does not remember (an AI agent's, or any job
	 * once the ask started).
	 *
	 * @param mixed $job_context The job's request with `uuid`.
	 */
	public function on_job_step( mixed $job_context ): void {
		try {
			$uuid  = is_array( $job_context ) && is_string( $job_context['uuid'] ?? null ) ? $job_context['uuid'] : '';
			$state = $this->state();
			if ( '' === $uuid || $state['started'] > 0 || ! in_array( $uuid, $state['jobs'], true ) ) {
				return;
			}

			$job = ( new Bulk_Job_Repository() )->find_by_uuid( $uuid );
			if ( null !== $job && Bulk_Job_Service::STATUS_DONE !== $job['status'] ) {
				return;
			}

			$state['jobs'] = array_values( array_diff( $state['jobs'], [ $uuid ] ) );
			update_option( self::OPTION, $state, true );

			$totals = null === $job ? [] : json_decode( (string) $job['totals_json'], true );
			if ( is_array( $totals ) && (int) ( $totals[ Bulk_Job_Service::STATE_APPLIED ] ?? 0 ) > 0 ) {
				$this->count_save( 'job:' . $uuid, time() );
			}
		} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
			// The step is over; a lost count only delays the ask.
		}
	}

	/**
	 * The state, normalised.
	 *
	 * @return array{saves: int, recent: list<string>, jobs: list<string>, started: int, show_after: int, snoozed: int, done: string}
	 */
	public function state(): array {
		$stored = get_option( self::OPTION );
		$stored = is_array( $stored ) ? $stored : [];
		$list   = static fn( $value ): array => is_array( $value ) ? array_values( array_filter( $value, 'is_string' ) ) : [];
		return [
			'saves'      => (int) ( $stored['saves'] ?? 0 ),
			'recent'     => $list( $stored['recent'] ?? null ),
			'jobs'       => $list( $stored['jobs'] ?? null ),
			'started'    => (int) ( $stored['started'] ?? 0 ),
			'show_after' => (int) ( $stored['show_after'] ?? 0 ),
			'snoozed'    => (int) ( $stored['snoozed'] ?? 0 ),
			'done'       => is_string( $stored['done'] ?? null ) ? $stored['done'] : '',
		];
	}

	/**
	 * Whether the notice is due: started, not closed, not snoozed.
	 *
	 * @param int $now Unix time.
	 */
	public function is_due( int $now ): bool {
		$state = $this->state();
		return $state['started'] > 0 && '' === $state['done'] && $now >= $state['show_after'];
	}

	/**
	 * Whether "Maybe later" is still on offer: only the first time it shows.
	 */
	public function can_snooze(): bool {
		return 0 === $this->state()['snoozed'];
	}

	/**
	 * Records a manager's choice.
	 *
	 * - review, dismiss: closed for good.
	 * - later: hidden for SNOOZE the first time; the second time it shows,
	 *   closes it. A "later" while snoozed (the notice still open in another
	 *   tab, or for another manager) changes nothing.
	 *
	 * @param string $choice One of the CHOICE_* constants.
	 * @param int    $now    Unix time.
	 * @return bool False when nothing changed (not started, already closed, snoozed, unknown choice).
	 */
	public function record( string $choice, int $now ): bool {
		$state = $this->state();
		if ( 0 === $state['started'] || '' !== $state['done'] ) {
			return false;
		}

		switch ( $choice ) {
			case self::CHOICE_REVIEW:
				$state['done'] = 'reviewed';
				break;
			case self::CHOICE_DISMISS:
				$state['done'] = 'dismissed';
				break;
			case self::CHOICE_LATER:
				if ( $now < $state['show_after'] ) {
					return false;
				}
				if ( 0 === $state['snoozed'] ) {
					$state['snoozed']    = 1;
					$state['show_after'] = $now + self::SNOOZE;
				} else {
					$state['done'] = 'later';
				}
				break;
			default:
				return false;
		}

		update_option( self::OPTION, $state, true );
		return true;
	}
}
