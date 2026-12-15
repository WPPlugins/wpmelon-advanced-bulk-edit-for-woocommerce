<?php
/**
 * What the owner's agent did (#437, design §11.3).
 *
 * - `wcabe_g2_agent_log`: the last 100 entries, newest first: every call of a
 *   write ability and every refused call of any ability.
 * - `wcabe_g2_agent_reads`: today's (UTC) counters: successful read calls per
 *   ability, and rate-limited refusals as `rate-limited-<ability>`, so neither
 *   floods the log.
 *
 * Entries keep a fixed set of keys: never input values, tokens or passwords.
 * `summary` (#441) is the ability's own plain sentence built from counts and
 * ids, or a line built from our own error codes and known input names, never
 * agent-sent text (design S12), for the Settings popover's Recent agent
 * activity.
 * A failed write never fails the call; concurrent calls may lose an entry.
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\Abilities;

defined( 'ABSPATH' ) || exit;

class Agent_Log {

	public const OPTION_LOG   = 'wcabe_g2_agent_log';
	public const OPTION_READS = 'wcabe_g2_agent_reads';
	public const MAX_ENTRIES  = 100;
	public const MAX_SUMMARY  = 200;

	/**
	 * Add an entry.
	 *
	 * @param array<string, mixed> $entry `ability`, `outcome`, optional `counts`, `job`, `operation`, `summary`, `error`.
	 */
	public static function record( array $entry ): void {
		$clean = [
			'time'    => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'user'    => get_current_user_id(),
			'ability' => sanitize_key( (string) ( $entry['ability'] ?? '' ) ),
			'outcome' => sanitize_key( (string) ( $entry['outcome'] ?? '' ) ),
		];
		if ( isset( $entry['counts'] ) && is_array( $entry['counts'] ) ) {
			$counts = [];
			foreach ( $entry['counts'] as $name => $value ) {
				if ( is_string( $name ) && is_numeric( $value ) ) {
					$counts[ sanitize_key( $name ) ] = (int) $value;
				}
			}
			$clean['counts'] = $counts;
		}
		if ( isset( $entry['job'] ) && is_string( $entry['job'] ) ) {
			$clean['job'] = substr( sanitize_key( $entry['job'] ), 0, 8 );
		}
		if ( isset( $entry['operation'] ) && is_numeric( $entry['operation'] ) ) {
			$clean['operation'] = (int) $entry['operation'];
		}
		if ( isset( $entry['summary'] ) && is_string( $entry['summary'] ) && '' !== $entry['summary'] ) {
			// The plain line Recent agent activity shows (#441).
			$clean['summary'] = mb_substr( self::plain_text( $entry['summary'] ), 0, self::MAX_SUMMARY );
		}
		if ( isset( $entry['error'] ) && is_string( $entry['error'] ) && '' !== $entry['error'] ) {
			$clean['error'] = mb_substr( sanitize_text_field( $entry['error'] ), 0, 300 );
		}

		try {
			$log = get_option( self::OPTION_LOG, [] );
			$log = is_array( $log ) ? $log : [];
			array_unshift( $log, $clean );
			update_option( self::OPTION_LOG, array_slice( $log, 0, self::MAX_ENTRIES ), false );
		} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
			// The log never fails the call.
		}
	}

	/**
	 * A summary as plain text: control characters and runs of whitespace become
	 * one space. Not sanitize_text_field(): the screen renders it as text, and
	 * that function would mangle a "<" or a "%ab" (#441).
	 *
	 * @param string $text The text.
	 * @return string
	 */
	private static function plain_text( string $text ): string {
		$text = wp_check_invalid_utf8( $text, true );
		return trim( (string) preg_replace( '/[\x00-\x1F\x7F\s]+/u', ' ', $text ) );
	}

	/**
	 * Count one call in today's counters.
	 *
	 * @param string $ability The ability's slug, or `rate-limited-<slug>`.
	 */
	public static function count_read( string $ability ): void {
		try {
			$today = gmdate( 'Y-m-d' );
			$reads = get_option( self::OPTION_READS, [] );
			if ( ! is_array( $reads ) || ( $reads['date'] ?? '' ) !== $today || ! is_array( $reads['counts'] ?? null ) ) {
				$reads = [
					'date'   => $today,
					'counts' => [],
				];
			}
			$key                     = sanitize_key( $ability );
			$reads['counts'][ $key ] = (int) ( $reads['counts'][ $key ] ?? 0 ) + 1;
			update_option( self::OPTION_READS, $reads, false );
		} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
			// The log never fails the call.
		}
	}

	/**
	 * The newest entries.
	 *
	 * @param int $count How many.
	 * @return array<int, array<string, mixed>>
	 */
	public static function recent( int $count = 10 ): array {
		$log = get_option( self::OPTION_LOG, [] );
		return is_array( $log ) ? array_slice( $log, 0, max( 0, $count ) ) : [];
	}

	/**
	 * Today's (UTC) read counts per ability.
	 *
	 * @return array<string, int>
	 */
	public static function reads_today(): array {
		$reads = get_option( self::OPTION_READS, [] );
		if ( ! is_array( $reads ) || ( $reads['date'] ?? '' ) !== gmdate( 'Y-m-d' ) || ! is_array( $reads['counts'] ?? null ) ) {
			return [];
		}
		return array_map( 'intval', $reads['counts'] );
	}
}
