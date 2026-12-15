<?php
/**
 * Bulk-job repository: every SQL statement on the two bulk-job tables.
 *
 * @package WCABE_G2\Services
 */

namespace WCABE_G2\Services;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes the bulk-job tables (Bulk_Job_Schema). No business rules:
 * Bulk_Job_Service decides, this class runs the statements.
 *
 * Every write is checked through `$wpdb->query()`'s return value: `false` is
 * an error (a `query` filter that empties the SQL also returns false), never
 * read as "nothing matched".
 *
 * The lease (Change Simulator design §10): one guarded UPDATE takes it, and
 * every later write of the step that holds it carries `AND lease_token = %s`,
 * so a step that lost its lease to a successor changes nothing. A guarded
 * write reads "1 row" as "still mine", which relies on MySQL counting CHANGED
 * rows: every guarded UPDATE here changes at least one column (a new token, an
 * advancing cursor, a new status). A guarded UPDATE that could leave its row
 * unchanged would read as "lease lost"; keep that true when adding one: the
 * apply runner (#297) writes progress only when a window advanced the cursor
 * or settled an item, and every other guarded write changes the status or
 * clears the token.
 *
 * Items carry a second guard: the per-item claim. An apply step moves an item
 * `change` → `applying` with its claim token, and every later write to that
 * item carries `AND claim_token = %s`, so a product is written at most once
 * even when two steps overlap (design §10).
 *
 * Exception messages (`$wpdb->last_error` included) are never printed as HTML:
 * Bulk_Job_Service stores them as the job's error or returns them in a WP_Error,
 * and the UI shows them as React text. Escaping them here would show `&amp;`
 * to the reader, so the throws carry an ExceptionNotEscaped ignore instead.
 */
class Bulk_Job_Repository {

	/** Seconds a lease lasts. Fixed and never renewed (design §10, §14). */
	public const LEASE_SECONDS = 60;

	/** Rows per INSERT statement, so a chunk stays under a 1 MB max_allowed_packet. */
	private const INSERT_ROWS_PER_STATEMENT = 500;

	/** Jobs deleted per cleanup call. */
	private const CLEANUP_BATCH = 50;

	/** Key columns the uniqueness pass may group by. */
	private const UNIQUE_COLUMNS = [ 'unique_key', 'gtin_key' ];

	/** Seconds the one-running-apply lock waits (the duplicate SKU lock's timeout). */
	public const APPLY_LOCK_TIMEOUT = 5;

	/**
	 * The job columns every job read returns (all but `parent_ids`), with
	 * `past_expiry`, `lease_live` and `idle_seconds`: seconds since the last step,
	 * or since the last write when no step ran, on the database's clock. It is
	 * the base of the idle-cancel predicate in cancel(), so the UI can tell when
	 * another manager may cancel without comparing clocks.
	 */
	private const JOB_COLUMNS = 'id, uuid, user_id, status, request_json, totals_json, preview_json, scan_cursor, item_count, cursor_seq, error_message, lease_token, lease_expires_at, last_step_at, created_at, updated_at, expires_at, finished_at, acknowledged_at, ( expires_at IS NOT NULL AND expires_at < UTC_TIMESTAMP() ) AS past_expiry, ( lease_expires_at IS NOT NULL AND lease_expires_at >= UTC_TIMESTAMP() ) AS lease_live, GREATEST( 0, TIMESTAMPDIFF( SECOND, COALESCE( last_step_at, updated_at ), UTC_TIMESTAMP() ) ) AS idle_seconds';

	/** SQL: the job's lease is held and has not expired (the complement of the take predicate). */
	private const LEASE_LIVE = '( lease_expires_at IS NOT NULL AND lease_expires_at >= UTC_TIMESTAMP() )';

	/**
	 * SQL, one `%d` (the retention days): a stopped job is still within its
	 * keep time. The exact complement of delete_stale_jobs()' finished-job
	 * predicate, so a job can be resumed, and its History operation is
	 * protected (#303), exactly until cleanup may delete it. A missing
	 * `finished_at` (never written for a stopped job) reads as within: the
	 * protecting direction.
	 */
	private const WITHIN_RETENTION = '( finished_at IS NULL OR finished_at >= UTC_TIMESTAMP() - INTERVAL %d DAY )';

	/**
	 * Insert a new job.
	 *
	 * @param array{uuid: string, user_id: int, status: string, request_json: string, parent_ids: string, totals_json: string} $job
	 * @param int                                                                                                            $ttl Seconds until a preview expires.
	 * @return int The job id.
	 * @throws \RuntimeException When the insert fails.
	 */
	public function insert_job( array $job, int $ttl ): int {
		global $wpdb;
		$table = Bulk_Job_Schema::jobs_table();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom table, name from the schema class.
		$result = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$table} ( uuid, user_id, status, request_json, parent_ids, totals_json, created_at, updated_at, expires_at )
				VALUES ( %s, %d, %s, %s, %s, %s, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP() + INTERVAL %d SECOND )",
				$job['uuid'],
				$job['user_id'],
				$job['status'],
				$job['request_json'],
				$job['parent_ids'],
				$job['totals_json'],
				max( 0, $ttl )
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
		if ( 1 !== $result ) {
			throw new \RuntimeException( 'Could not store the bulk job: ' . $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- job error text: stored, sent as REST JSON, rendered as React text (see the class docblock).
		}
		return (int) $wpdb->insert_id;
	}

	/**
	 * One job by uuid, with `past_expiry` (1 when `expires_at` has passed).
	 *
	 * @param string $uuid            Job uuid.
	 * @param bool   $with_parent_ids Also read the frozen parent list (large).
	 * @return array<string, mixed>|null
	 */
	public function find_by_uuid( string $uuid, bool $with_parent_ids = false ): ?array {
		global $wpdb;
		$table   = Bulk_Job_Schema::jobs_table();
		$columns = self::JOB_COLUMNS;
		if ( $with_parent_ids ) {
			$columns .= ', parent_ids';
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom table from Bulk_Job_Schema; {$columns} is JOB_COLUMNS (a class constant), plus parent_ids.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT {$columns} FROM {$table} WHERE uuid = %s", $uuid ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Take the job's lease (design §10). Owned only when exactly one row
	 * changed; the token always changes, so "changed" equals "matched".
	 *
	 * @param int             $id           Job id.
	 * @param string          $token        The step's new token.
	 * @param string|string[] $statuses     The status (or statuses) the job must be in.
	 * @param string          $promote_from A status the same statement moves on ('' for none): an apply
	 *                                      step takes `queued` to `running` with its lease.
	 * @param string          $promote_to   The status it moves to.
	 * @return bool Whether the lease was taken.
	 * @throws \RuntimeException When the statement fails.
	 */
	public function take_lease( int $id, string $token, $statuses, string $promote_from = '', string $promote_to = '' ): bool {
		global $wpdb;
		$table    = Bulk_Job_Schema::jobs_table();
		$statuses = array_values( (array) $statuses );
		$in       = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );
		$promote  = '' === $promote_from ? '' : $wpdb->prepare( ', status = IF( status = %s, %s, status )', $promote_from, $promote_to );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom table from Bulk_Job_Schema; {$in} is the placeholder chain built above, {$promote} prepare() output.
		$result = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET lease_token = %s, lease_expires_at = UTC_TIMESTAMP() + INTERVAL %d SECOND, last_step_at = UTC_TIMESTAMP(){$promote}
				WHERE id = %d AND status IN ( {$in} ) AND ( lease_expires_at IS NULL OR lease_expires_at < UTC_TIMESTAMP() )",
				array_merge( [ $token, self::LEASE_SECONDS, $id ], $statuses )
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter
		if ( false === $result ) {
			throw new \RuntimeException( 'Could not take the bulk job lease: ' . $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- job error text: stored, sent as REST JSON, rendered as React text (see the class docblock).
		}
		return 1 === $result;
	}

	/**
	 * Whether the job still carries this token (a successor replaces it).
	 *
	 * @param int    $id    Job id.
	 * @param string $token The step's token.
	 * @return bool
	 * @throws \RuntimeException When the read fails.
	 */
	public function holds_lease( int $id, string $token ): bool {
		global $wpdb;
		$table = Bulk_Job_Schema::jobs_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom table from Bulk_Job_Schema.
		$count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE id = %d AND lease_token = %s", $id, $token ) );
		if ( null === $count && '' !== $wpdb->last_error ) {
			throw new \RuntimeException( 'Could not read the bulk job lease: ' . $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- job error text: stored, sent as REST JSON, rendered as React text (see the class docblock).
		}
		return 1 === (int) $count;
	}

	/**
	 * Release the lease. 0 rows means a successor holds it: never an error.
	 *
	 * @param int    $id    Job id.
	 * @param string $token The step's token.
	 * @return bool Whether this step still held it.
	 */
	public function release_lease( int $id, string $token ): bool {
		return $this->guarded_update( $id, $token, 'lease_token = NULL, lease_expires_at = NULL', [] );
	}

	/**
	 * Delete the items a step inserted before it died without recording them
	 * (every `seq` from the job's `item_count` on). Only under the lease.
	 *
	 * @param int $job_id Job id.
	 * @param int $from   First orphan seq.
	 * @throws \RuntimeException When the statement fails.
	 */
	public function delete_items_from( int $job_id, int $from ): void {
		global $wpdb;
		$table = Bulk_Job_Schema::items_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom table from Bulk_Job_Schema.
		$result = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE job_id = %d AND seq >= %d", $job_id, $from ) );
		if ( false === $result ) {
			throw new \RuntimeException( 'Could not clear the bulk job items: ' . $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- job error text: stored, sent as REST JSON, rendered as React text (see the class docblock).
		}
	}

	/**
	 * Insert items, at most INSERT_ROWS_PER_STATEMENT per statement.
	 *
	 * @param int                               $job_id Job id.
	 * @param array<int, array<string, mixed>> $items  Each: seq, product_id, parent_id, state, and the nullable
	 *                                                 fingerprint / result_hash (raw 16 bytes), unique_key, gtin_key,
	 *                                                 messages (JSON).
	 * @throws \RuntimeException When a statement fails (a duplicate seq included).
	 */
	public function insert_items( int $job_id, array $items ): void {
		global $wpdb;
		$table = Bulk_Job_Schema::items_table();

		foreach ( array_chunk( $items, self::INSERT_ROWS_PER_STATEMENT ) as $chunk ) {
			$values = [];
			foreach ( $chunk as $item ) {
				$values[] = '(' . implode(
					', ',
					[
						$wpdb->prepare( '%d, %d, %d, %d, %s', $job_id, $item['seq'], $item['product_id'], $item['parent_id'], $item['state'] ),
						self::nullable_hex( $item['fingerprint'] ?? null ),
						self::nullable_hex( $item['result_hash'] ?? null ),
						self::nullable_string( $item['unique_key'] ?? null ),
						self::nullable_string( $item['gtin_key'] ?? null ),
						self::nullable_string( $item['messages'] ?? null ),
					]
				) . ')';
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- tuples prepared above.
			$result = $wpdb->query( "INSERT INTO {$table} ( job_id, seq, product_id, parent_id, state, fingerprint, result_hash, unique_key, gtin_key, messages ) VALUES " . implode( ', ', $values ) );
			if ( false === $result ) {
				throw new \RuntimeException( 'Could not store the bulk job items: ' . $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- job error text: stored, sent as REST JSON, rendered as React text (see the class docblock).
			}
		}
	}

	/**
	 * Record a scanned chunk: cursor, item count, totals, the step time and the
	 * preview detail (when given). Guarded by the lease.
	 *
	 * @param int         $id           Job id.
	 * @param string      $token        The step's token.
	 * @param int         $scan_cursor  Parents scanned.
	 * @param int         $item_count   Items stored (the next seq).
	 * @param string      $totals_json  Totals.
	 * @param string|null $preview_json Preview detail, or null to leave it.
	 * @return bool Whether this step still held the lease.
	 */
	public function save_progress( int $id, string $token, int $scan_cursor, int $item_count, string $totals_json, ?string $preview_json ): bool {
		global $wpdb;
		$set  = 'scan_cursor = %d, item_count = %d, totals_json = %s, last_step_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP()';
		$args = [ $scan_cursor, $item_count, $totals_json ];
		if ( null !== $preview_json ) {
			$set   .= ', preview_json = %s';
			$args[] = $preview_json;
		}
		return $this->guarded_update( $id, $token, $set, $args );
	}

	/**
	 * Mark the scan complete: status, final totals, lease released. Guarded.
	 *
	 * @param int    $id          Job id.
	 * @param string $token       The step's token.
	 * @param string $status      The new status.
	 * @param string $totals_json Totals.
	 * @return bool Whether this step still held the lease.
	 */
	public function finish_scan( int $id, string $token, string $status, string $totals_json ): bool {
		return $this->guarded_update(
			$id,
			$token,
			'status = %s, totals_json = %s, lease_token = NULL, lease_expires_at = NULL, updated_at = UTC_TIMESTAMP()',
			[ $status, $totals_json ]
		);
	}

	/**
	 * Mark the job failed and release the lease. Guarded, so a step that lost
	 * its lease cannot fail a job its successor is advancing.
	 *
	 * @param int    $id      Job id.
	 * @param string $token   The step's token.
	 * @param string $status  The failed status.
	 * @param string $message The error.
	 * @return bool Whether this step still held the lease.
	 */
	public function mark_failed( int $id, string $token, string $status, string $message ): bool {
		return $this->guarded_update(
			$id,
			$token,
			'status = %s, error_message = %s, finished_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP(), lease_token = NULL, lease_expires_at = NULL',
			[ $status, $message ]
		);
	}

	/**
	 * Mark a preview past its expiry as expired. A preview still being scanned
	 * under a live lease is left to that step.
	 *
	 * @param int      $id       Job id.
	 * @param string   $expired  The expired status.
	 * @param string[] $previews The preview statuses.
	 * @return bool Whether the job was marked.
	 * @throws \RuntimeException When the statement fails.
	 */
	public function mark_expired( int $id, string $expired, array $previews ): bool {
		global $wpdb;
		$table = Bulk_Job_Schema::jobs_table();
		$in    = implode( ', ', array_fill( 0, count( $previews ), '%s' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom table from Bulk_Job_Schema; {$in} is the placeholder chain built above.
		$result = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = %s, updated_at = UTC_TIMESTAMP()
				WHERE id = %d AND status IN ( {$in} ) AND expires_at < UTC_TIMESTAMP()
				AND ( lease_expires_at IS NULL OR lease_expires_at < UTC_TIMESTAMP() )",
				array_merge( [ $expired, $id ], $previews )
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter
		if ( false === $result ) {
			throw new \RuntimeException( 'Could not expire the bulk job: ' . $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- job error text: stored, sent as REST JSON, rendered as React text (see the class docblock).
		}
		return 1 === $result;
	}

	/**
	 * The intra-job uniqueness pass for one key column (design §9): among the
	 * `change` items that share a key, every one after the first in job order
	 * becomes invalid with $messages. Keys compare under the column's collation,
	 * like WooCommerce's own uniqueness reads.
	 *
	 * The UPDATE joins the items table to an aggregate derived table over the
	 * same table. MySQL materialises an aggregate derived table, so the
	 * self-reference is allowed (no error 1093); MariaDB does the same for a
	 * non-mergeable derived table, but no test leg runs MariaDB.
	 *
	 * @param int    $job_id   Job id.
	 * @param string $column   'unique_key' (SKU) or 'gtin_key' (GTIN).
	 * @param string $messages The messages JSON to store on each duplicate.
	 * @return int Items made invalid.
	 * @throws \InvalidArgumentException On an unknown column.
	 * @throws \RuntimeException When the statement fails.
	 */
	public function invalidate_duplicates( int $job_id, string $column, string $messages ): int {
		global $wpdb;
		if ( ! in_array( $column, self::UNIQUE_COLUMNS, true ) ) {
			throw new \InvalidArgumentException( "Unknown key column {$column}." ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a developer error (callers pass the two literals); same sinks as the rest.
		}
		$table = Bulk_Job_Schema::items_table();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom table from Bulk_Job_Schema; {$column} passed the UNIQUE_COLUMNS check above.
		$result = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} i
				JOIN (
					SELECT {$column} AS dup_key, MIN( seq ) AS first_seq
					FROM {$table}
					WHERE job_id = %d AND state = 'change' AND {$column} IS NOT NULL
					GROUP BY {$column}
					HAVING COUNT(*) > 1
				) d ON i.{$column} = d.dup_key
				SET i.state = 'invalid', i.messages = %s
				WHERE i.job_id = %d AND i.state = 'change' AND i.seq > d.first_seq",
				$job_id,
				$messages,
				$job_id
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
		if ( false === $result ) {
			throw new \RuntimeException( 'Could not run the uniqueness pass: ' . $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- job error text: stored, sent as REST JSON, rendered as React text (see the class docblock).
		}
		return (int) $result;
	}

	/**
	 * A job's item count per state.
	 *
	 * @param int $job_id Job id.
	 * @return array<string, int> State => count.
	 * @throws \RuntimeException When the read fails.
	 */
	public function count_by_state( int $job_id ): array {
		global $wpdb;
		$table = Bulk_Job_Schema::items_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom table from Bulk_Job_Schema.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT state, COUNT(*) AS n FROM {$table} WHERE job_id = %d GROUP BY state", $job_id ), ARRAY_A );
		if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
			throw new \RuntimeException( 'Could not count the bulk job items: ' . $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- job error text: stored, sent as REST JSON, rendered as React text (see the class docblock).
		}
		$counts = [];
		foreach ( $rows as $row ) {
			$counts[ (string) $row['state'] ] = (int) $row['n'];
		}
		return $counts;
	}

	/**
	 * Count a job's items, optionally in some states.
	 *
	 * @param int      $job_id Job id.
	 * @param string[] $states States; empty = all.
	 * @return int
	 */
	public function count_items( int $job_id, array $states ): int {
		global $wpdb;
		$table = Bulk_Job_Schema::items_table();
		[ $where, $args ] = self::item_filter( $job_id, $states );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- custom table from Bulk_Job_Schema; {$where} is item_filter()'s placeholder chain.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE {$where}", $args ) );
	}

	/**
	 * One page of a job's items in job order.
	 *
	 * @param int      $job_id Job id.
	 * @param string[] $states States; empty = all.
	 * @param int      $limit  Page size.
	 * @param int      $offset Offset.
	 * @return array<int, array<string, mixed>> seq, product_id, parent_id, state, messages.
	 */
	public function get_items( int $job_id, array $states, int $limit, int $offset ): array {
		global $wpdb;
		$table            = Bulk_Job_Schema::items_table();
		[ $where, $args ] = self::item_filter( $job_id, $states );
		$args[]           = $limit;
		$args[]           = $offset;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- custom table from Bulk_Job_Schema; {$where} is item_filter()'s placeholder chain.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT seq, product_id, parent_id, state, messages FROM {$table} WHERE {$where} ORDER BY seq LIMIT %d OFFSET %d", $args ), ARRAY_A );
		return is_array( $rows ) ? $rows : [];
	}

	// ---------------------------------------------------------------------
	// The apply runner (design §10, #297).
	// ---------------------------------------------------------------------

	/**
	 * The status of one job (a cheap re-read between apply windows).
	 *
	 * @param int $id Job id.
	 * @return string|null Null when the job is gone.
	 * @throws \RuntimeException When the read fails.
	 */
	public function job_status( int $id ): ?string {
		global $wpdb;
		$table = Bulk_Job_Schema::jobs_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom table from Bulk_Job_Schema.
		$status = $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$table} WHERE id = %d", $id ) );
		if ( null === $status && '' !== $wpdb->last_error ) {
			throw new \RuntimeException( 'Could not read the bulk job status: ' . $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- job error text: stored, sent as REST JSON, rendered as React text (see the class docblock).
		}
		return null === $status ? null : (string) $status;
	}

	/**
	 * Another job of this site in one of $statuses (the one-running-apply rule).
	 *
	 * @param string[] $statuses   The active statuses.
	 * @param int      $exclude_id The job asking.
	 * @return array<string, mixed>|null The oldest such job, as find_by_uuid() reads it.
	 * @throws \RuntimeException When the read fails.
	 */
	public function find_active_job( array $statuses, int $exclude_id ): ?array {
		global $wpdb;
		$table = Bulk_Job_Schema::jobs_table();
		$in    = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- custom table from Bulk_Job_Schema; JOB_COLUMNS is a class constant, {$in} the placeholder chain built above.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT ' . self::JOB_COLUMNS . " FROM {$table} WHERE status IN ( {$in} ) AND id <> %d ORDER BY id LIMIT 1", array_merge( array_values( $statuses ), [ $exclude_id ] ) ), ARRAY_A );
		if ( null === $row && '' !== $wpdb->last_error ) {
			throw new \RuntimeException( 'Could not read the running bulk jobs: ' . $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- job error text: stored, sent as REST JSON, rendered as React text (see the class docblock).
		}
		return is_array( $row ) ? $row : null;
	}

	/**
	 * The uuids of this site's jobs in one of $statuses, oldest first.
	 *
	 * @param string[] $statuses Statuses.
	 * @return string[]
	 * @throws \RuntimeException When the read fails.
	 */
	public function find_uuids_by_status( array $statuses ): array {
		global $wpdb;
		$table = Bulk_Job_Schema::jobs_table();
		$in    = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- custom table from Bulk_Job_Schema; {$in} is the placeholder chain built above.
		$result = $wpdb->query( $wpdb->prepare( "SELECT uuid FROM {$table} WHERE status IN ( {$in} ) ORDER BY id", array_values( $statuses ) ) );
		if ( false === $result ) {
			throw new \RuntimeException( 'Could not read the active bulk jobs: ' . $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- job error text: stored, sent as REST JSON, rendered as React text (see the class docblock).
		}
		return array_values( array_map( static fn( $row ): string => (string) $row->uuid, (array) $wpdb->last_result ) );
	}

	/**
	 * This site's stopped jobs that can still be resumed: in one of $statuses,
	 * reached apply, and stopped no more than $retention_days ago
	 * (WITHIN_RETENTION), oldest first, as uuid and stored request. Pro's
	 * Operation History keeps their operations (#303). The `"apply":{` match
	 * (apply_key_like()) is not confirmed by decoding: for protection a superset
	 * is the safe direction, and a job that never reached apply has no operation
	 * to keep. Bulk_Job_Service::resumable_uuids() leaves out a job whose resume
	 * was closed (#440) only after decoding it, never by a narrowing match.
	 *
	 * @param string[] $statuses       The resumable statuses.
	 * @param int      $retention_days Days a finished job is kept.
	 * @return array<int, array{uuid: string, request_json: string}>
	 * @throws \RuntimeException When the read fails.
	 */
	public function find_resumable_jobs( array $statuses, int $retention_days ): array {
		global $wpdb;
		$table = Bulk_Job_Schema::jobs_table();
		$in    = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- custom table from Bulk_Job_Schema; WITHIN_RETENTION is a class constant (one %d), {$in} the placeholder chain built above.
		$result = $wpdb->query( $wpdb->prepare( "SELECT uuid, request_json FROM {$table} WHERE status IN ( {$in} ) AND request_json LIKE %s AND " . self::WITHIN_RETENTION . ' ORDER BY id', array_merge( array_values( $statuses ), [ self::apply_key_like(), $retention_days ] ) ) );
		if ( false === $result ) {
			throw new \RuntimeException( 'Could not read the resumable bulk jobs: ' . $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- job error text: stored, sent as REST JSON, rendered as React text (see the class docblock).
		}
		return array_values(
			array_map(
				static fn( $row ): array => [
					'uuid'         => (string) $row->uuid,
					'request_json' => (string) $row->request_json,
				],
				(array) $wpdb->last_result
			)
		);
	}

	/**
	 * The site's newest stopped jobs that reached apply, not dismissed, within
	 * the resume window (WITHIN_RETENTION), whoever owns them, newest stopped
	 * first (#440): current() offers the first one a manager may resume as their
	 * notice. The `"apply":{` match narrows in SQL; the caller decodes
	 * `request_json` to confirm.
	 *
	 * @param string[] $statuses       The resumable statuses.
	 * @param int      $retention_days Days a finished job is kept.
	 * @param int      $limit          Rows to read.
	 * @return array<int, array<string, mixed>> Jobs as find_by_uuid() reads them.
	 * @throws \RuntimeException When the read fails.
	 */
	public function find_latest_stopped_applied( array $statuses, int $retention_days, int $limit ): array {
		global $wpdb;
		$table = Bulk_Job_Schema::jobs_table();
		$in    = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- custom table from Bulk_Job_Schema; JOB_COLUMNS and WITHIN_RETENTION are class constants, {$in} the placeholder chain built above.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT ' . self::JOB_COLUMNS . " FROM {$table} WHERE status IN ( {$in} ) AND acknowledged_at IS NULL AND request_json LIKE %s AND " . self::WITHIN_RETENTION . ' ORDER BY finished_at DESC, id DESC LIMIT %d', array_merge( array_values( $statuses ), [ self::apply_key_like(), $retention_days, max( 1, $limit ) ] ) ), ARRAY_A );
		if ( ! is_array( $rows ) || ( empty( $rows ) && '' !== $wpdb->last_error ) ) {
			throw new \RuntimeException( 'Could not read the stopped bulk jobs: ' . $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- job error text: stored, sent as REST JSON, rendered as React text (see the class docblock).
		}
		return $rows;
	}

	/**
	 * Close a stopped job's resume (#440): write its request with
	 * `apply.closed` set, only while it is still in $status with the request
	 * the caller read. The caller holds the apply lock.
	 *
	 * @param int    $id          Job id.
	 * @param string $status      The status read.
	 * @param string $old_request The request_json read.
	 * @param string $new_request The request_json to write.
	 * @return bool Whether the row changed.
	 * @throws \RuntimeException When the statement fails.
	 */
	public function close_resume( int $id, string $status, string $old_request, string $new_request ): bool {
		global $wpdb;
		$table = Bulk_Job_Schema::jobs_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom table from Bulk_Job_Schema.
		$result = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET request_json = %s, updated_at = UTC_TIMESTAMP() WHERE id = %d AND status = %s AND request_json = %s", $new_request, $id, $status, $old_request ) );
		if ( false === $result ) {
			throw new \RuntimeException( "Could not close the bulk job's resume: " . $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- job error text: stored, sent as REST JSON, rendered as React text (see the class docblock).
		}
		return 1 === $result;
	}

	/**
	 * A user's newest finished jobs that reached apply, newest finished first,
	 * dismissed or not: only the newest one can carry the completion notice. The
	 * `"apply":{` match narrows in SQL (apply_key_like()); the caller decodes
	 * `request_json` to confirm.
	 *
	 * @param int      $user_id  The owner.
	 * @param string[] $finished The finished statuses.
	 * @param int      $limit    Rows to read.
	 * @return array<int, array<string, mixed>> Jobs as find_by_uuid() reads them.
	 * @throws \RuntimeException When the read fails.
	 */
	public function find_latest_applied( int $user_id, array $finished, int $limit ): array {
		global $wpdb;
		$table = Bulk_Job_Schema::jobs_table();
		$in    = implode( ', ', array_fill( 0, count( $finished ), '%s' ) );
		$like  = self::apply_key_like();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- custom table from Bulk_Job_Schema; JOB_COLUMNS is a class constant, {$in} the placeholder chain built above.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT ' . self::JOB_COLUMNS . " FROM {$table} WHERE user_id = %d AND status IN ( {$in} ) AND request_json LIKE %s ORDER BY finished_at DESC, id DESC LIMIT %d", array_merge( [ $user_id ], array_values( $finished ), [ $like, max( 1, $limit ) ] ) ), ARRAY_A );
		if ( ! is_array( $rows ) || ( empty( $rows ) && '' !== $wpdb->last_error ) ) {
			throw new \RuntimeException( 'Could not read the finished bulk jobs: ' . $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- job error text: stored, sent as REST JSON, rendered as React text (see the class docblock).
		}
		return $rows;
	}

	/**
	 * Record that the owner dismissed a finished job's completion notice. Only
	 * the first dismissal writes; a later one changes nothing.
	 *
	 * @param int      $id       Job id.
	 * @param int      $user_id  The owner.
	 * @param string[] $finished The finished statuses.
	 * @return bool Whether this call recorded it.
	 * @throws \RuntimeException When the statement fails.
	 */
	public function acknowledge( int $id, int $user_id, array $finished ): bool {
		global $wpdb;
		$table = Bulk_Job_Schema::jobs_table();
		$in    = implode( ', ', array_fill( 0, count( $finished ), '%s' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom table from Bulk_Job_Schema; {$in} is the placeholder chain built above.
		$result = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET acknowledged_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP()
				WHERE id = %d AND user_id = %d AND status IN ( {$in} ) AND acknowledged_at IS NULL",
				array_merge( [ $id, $user_id ], array_values( $finished ) )
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter
		if ( false === $result ) {
			throw new \RuntimeException( 'Could not record the bulk job notice: ' . $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- job error text: stored, sent as REST JSON, rendered as React text (see the class docblock).
		}
		return 1 === $result;
	}

	/**
	 * Take the site's one-running-apply lock: a MySQL named lock around "no
	 * other job is active" and the write that makes this one active, so two
	 * concurrent applies cannot both pass the check (the duplicate SKU lock's
	 * precedent, Operations_Service::acquire_sku_lock()).
	 *
	 * @return bool|null True when held; false when it timed out (another apply is
	 *                   starting); null when the database has no GET_LOCK() (a
	 *                   SQLite drop-in, some clusters): best effort, unlocked.
	 */
	public function acquire_apply_lock(): ?bool {
		global $wpdb;
		try {
			// Through run_chunk_query(): a failed GET_LOCK() must read as unavailable,
			// never as the previous query's stale '1'.
			$rows = Product_Service::run_chunk_query(
				$wpdb->prepare( 'SELECT GET_LOCK( %s, %d ) AS held', self::apply_lock_name(), self::APPLY_LOCK_TIMEOUT ),
				'bulk job apply lock unavailable; the apply goes ahead unlocked.'
			);
		} catch ( \Throwable $e ) {
			$rows = null;
		}
		if ( null === $rows || ! isset( $rows[0]->held ) || null === $rows[0]->held ) {
			return null;
		}
		return '1' === (string) $rows[0]->held;
	}

	/**
	 * Release the one-running-apply lock. Never throws: it runs in a `finally`,
	 * and MySQL releases a named lock with its connection anyway.
	 */
	public function release_apply_lock(): void {
		global $wpdb;
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', self::apply_lock_name() ) );
		} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
			// See the docblock.
		}
	}

	/**
	 * Start the apply: `ready` → `queued` with the rewritten request, the cursor
	 * at 0 and the lease released. Guarded by the lease apply took on `ready`.
	 *
	 * @param int    $id           Job id.
	 * @param string $token        Apply's lease token.
	 * @param string $queued       The queued status.
	 * @param string $request_json The request, operations rewritten, with `apply`.
	 * @return bool Whether apply still held the lease.
	 */
	public function start_apply( int $id, string $token, string $queued, string $request_json ): bool {
		return $this->guarded_update(
			$id,
			$token,
			'status = %s, request_json = %s, cursor_seq = 0, error_message = NULL, updated_at = UTC_TIMESTAMP(), lease_token = NULL, lease_expires_at = NULL',
			[ $queued, $request_json ]
		);
	}

	/**
	 * Re-arm a failed or cancelled job (resume). Not guarded by a lease: a
	 * finished job holds none, and a stale step's writes stay guarded by a token
	 * this write clears. A dismissed completion notice is cleared with it, so
	 * the resumed run's own end gets one. Only within the job's keep time
	 * (WITHIN_RETENTION, #303): past it, nothing protects the job's History
	 * operation any more.
	 *
	 * @param int         $id             Job id.
	 * @param string      $queued         The queued status.
	 * @param string[]    $from           The resumable statuses.
	 * @param int         $retention_days Days a finished job is kept.
	 * @param string|null $request_json   The request the caller read: re-arm only while it is
	 *                                    unchanged, so a resume closed since (#440) is refused
	 *                                    even where the apply lock is unavailable.
	 * @return bool Whether the job was re-armed.
	 * @throws \RuntimeException When the statement fails.
	 */
	public function resume( int $id, string $queued, array $from, int $retention_days, ?string $request_json = null ): bool {
		global $wpdb;
		$table   = Bulk_Job_Schema::jobs_table();
		$in      = implode( ', ', array_fill( 0, count( $from ), '%s' ) );
		$request = null === $request_json ? '' : ' AND request_json = %s';
		$args    = array_merge( [ $queued, $id ], array_values( $from ), [ $retention_days ] );
		if ( null !== $request_json ) {
			$args[] = $request_json;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom table from Bulk_Job_Schema; WITHIN_RETENTION is a class constant (one %d), {$in} the placeholder chain built above, {$request} a fixed fragment.
		$result = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = %s, error_message = NULL, finished_at = NULL, acknowledged_at = NULL, updated_at = UTC_TIMESTAMP(), lease_token = NULL, lease_expires_at = NULL
				WHERE id = %d AND status IN ( {$in} ) AND " . self::WITHIN_RETENTION . $request,
				$args
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter
		if ( false === $result ) {
			throw new \RuntimeException( 'Could not resume the bulk job: ' . $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- job error text: stored, sent as REST JSON, rendered as React text (see the class docblock).
		}
		return 1 === $result;
	}

	/**
	 * Cancel an active job in one statement: `cancelling` while a step holds a
	 * live lease (that step ends the job), otherwise `cancelled` at once, with
	 * the lease cleared so a stale step's guarded writes fail. Assignments run
	 * left to right; every one reads the lease before the last two clear it.
	 *
	 * @param int      $id           Job id.
	 * @param string[] $active       The active statuses.
	 * @param string   $cancelling   The cancelling status.
	 * @param string   $cancelled    The cancelled status.
	 * @param int|null $idle_seconds Null for the owner; otherwise the job must have
	 *                               been idle this long (no step, no write).
	 * @return bool Whether a row changed (re-read the job to tell why not).
	 * @throws \RuntimeException When the statement fails.
	 */
	public function cancel( int $id, array $active, string $cancelling, string $cancelled, ?int $idle_seconds ): bool {
		global $wpdb;
		$table = Bulk_Job_Schema::jobs_table();
		$live  = self::LEASE_LIVE;
		$in    = implode( ', ', array_fill( 0, count( $active ), '%s' ) );
		$idle  = null === $idle_seconds ? '' : $wpdb->prepare( ' AND COALESCE( last_step_at, updated_at ) < UTC_TIMESTAMP() - INTERVAL %d SECOND', max( 0, $idle_seconds ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom table from Bulk_Job_Schema; {$live} is the LEASE_LIVE constant, {$in} the placeholder chain built above, {$idle} prepare() output.
		$result = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET
					status = IF( {$live}, %s, %s ),
					finished_at = IF( {$live}, NULL, UTC_TIMESTAMP() ),
					updated_at = UTC_TIMESTAMP(),
					lease_token = IF( {$live}, lease_token, NULL ),
					lease_expires_at = IF( {$live}, lease_expires_at, NULL )
				WHERE id = %d AND status IN ( {$in} ){$idle}",
				array_merge( [ $cancelling, $cancelled, $id ], array_values( $active ) )
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter
		if ( false === $result ) {
			throw new \RuntimeException( 'Could not cancel the bulk job: ' . $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- job error text: stored, sent as REST JSON, rendered as React text (see the class docblock).
		}
		return 1 === $result;
	}

	/**
	 * End a job whose step died: `$from` → `$to` once its lease has expired
	 * (a `cancelling` job nobody drives any more must not block every apply).
	 *
	 * @param int    $id   Job id.
	 * @param string $from The status it must be in.
	 * @param string $to   The final status.
	 * @return bool Whether the job was ended.
	 * @throws \RuntimeException When the statement fails.
	 */
	public function end_unleased( int $id, string $from, string $to ): bool {
		global $wpdb;
		$table = Bulk_Job_Schema::jobs_table();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom table from Bulk_Job_Schema.
		$result = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = %s, finished_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP(), lease_token = NULL, lease_expires_at = NULL
				WHERE id = %d AND status = %s AND ( lease_expires_at IS NULL OR lease_expires_at < UTC_TIMESTAMP() )",
				$to,
				$id,
				$from
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
		if ( false === $result ) {
			throw new \RuntimeException( 'Could not end the bulk job: ' . $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- job error text: stored, sent as REST JSON, rendered as React text (see the class docblock).
		}
		return 1 === $result;
	}

	/**
	 * Items in job order from a seq on, all states.
	 *
	 * @param int $job_id Job id.
	 * @param int $from   First seq.
	 * @param int $limit  Rows.
	 * @return array<int, array<string, mixed>> seq, product_id, parent_id, state, fingerprint (raw bytes).
	 * @throws \RuntimeException When the read fails.
	 */
	public function items_from( int $job_id, int $from, int $limit ): array {
		global $wpdb;
		$table = Bulk_Job_Schema::items_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom table from Bulk_Job_Schema.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT seq, product_id, parent_id, state, fingerprint FROM {$table} WHERE job_id = %d AND seq >= %d ORDER BY seq LIMIT %d", $job_id, $from, max( 1, $limit ) ), ARRAY_A );
		if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
			throw new \RuntimeException( 'Could not read the bulk job items: ' . $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- job error text: stored, sent as REST JSON, rendered as React text (see the class docblock).
		}
		return $rows;
	}

	/**
	 * The per-item claim (design §10): `change` → `applying` for the given
	 * seqs, in one statement. Each row's transition is guarded by its own
	 * `state = 'change'`, so a row another step claimed first is not matched;
	 * the seqs this call owns are read back by its token.
	 *
	 * @param int    $job_id Job id.
	 * @param int[]  $seqs   Seqs to claim.
	 * @param string $token  The claim token.
	 * @return int[] The seqs claimed.
	 * @throws \RuntimeException When a statement fails.
	 */
	public function claim_items( int $job_id, array $seqs, string $token ): array {
		global $wpdb;
		$seqs = array_values( array_unique( array_map( 'intval', $seqs ) ) );
		if ( empty( $seqs ) ) {
			return [];
		}
		$table = Bulk_Job_Schema::items_table();
		$in    = implode( ', ', $seqs );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- int-cast seqs.
		$result = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET state = 'applying', claim_token = %s, claimed_at = UTC_TIMESTAMP(), payload = NULL WHERE job_id = %d AND seq IN ( {$in} ) AND state = 'change'", $token, $job_id ) );
		if ( false === $result ) {
			throw new \RuntimeException( 'Could not claim the bulk job items: ' . $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- job error text: stored, sent as REST JSON, rendered as React text (see the class docblock).
		}
		if ( 0 === $result ) {
			return [];
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- int-cast seqs.
		$claimed = $wpdb->get_col( $wpdb->prepare( "SELECT seq FROM {$table} WHERE job_id = %d AND seq IN ( {$in} ) AND state = 'applying' AND claim_token = %s ORDER BY seq", $job_id, $token ) );
		if ( ! is_array( $claimed ) || '' !== $wpdb->last_error ) {
			throw new \RuntimeException( 'Could not read the claimed bulk job items: ' . $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- job error text: stored, sent as REST JSON, rendered as React text (see the class docblock).
		}
		return array_map( 'intval', $claimed );
	}

	/**
	 * Re-claim an interrupted item for settlement by swapping its token, so two
	 * settling steps cannot both take it. The age is checked again in the same
	 * statement: a step that touched its claim since the item was read as stale
	 * (store_payload(), right before its save) keeps it.
	 *
	 * @param int    $job_id    Job id.
	 * @param int    $seq       Item seq.
	 * @param string $old_token The token it carries.
	 * @param string $new_token This step's token.
	 * @param int    $seconds   The settlement timeout.
	 * @return bool Whether this step now holds it.
	 * @throws \RuntimeException When the statement fails.
	 */
	public function reclaim_item( int $job_id, int $seq, string $old_token, string $new_token, int $seconds ): bool {
		global $wpdb;
		$table = Bulk_Job_Schema::items_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom table from Bulk_Job_Schema.
		$result = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET claim_token = %s, claimed_at = UTC_TIMESTAMP() WHERE job_id = %d AND seq = %d AND state = 'applying' AND claim_token = %s AND claimed_at < UTC_TIMESTAMP() - INTERVAL %d SECOND", $new_token, $job_id, $seq, $old_token, max( 0, $seconds ) ) );
		if ( false === $result ) {
			throw new \RuntimeException( 'Could not re-claim the bulk job item: ' . $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- job error text: stored, sent as REST JSON, rendered as React text (see the class docblock).
		}
		return 1 === $result;
	}

	/**
	 * Right before an item's save: store the changes it is saved with (for
	 * settlement, if the step dies before it records the outcome) and touch
	 * its claim, so settlement takes it for interrupted only SETTLE_AFTER
	 * seconds after this point, not after the claim. Reports whether the step
	 * still holds the item: one that settlement re-claimed in the meantime
	 * must not be saved.
	 *
	 * @param int    $job_id  Job id.
	 * @param int    $seq     Item seq.
	 * @param string $token   The claim token.
	 * @param string $payload The changes, JSON.
	 * @return bool Whether this step still holds the item.
	 * @throws \RuntimeException When a statement fails.
	 */
	public function store_payload( int $job_id, int $seq, string $token, string $payload ): bool {
		global $wpdb;
		$table = Bulk_Job_Schema::items_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom table from Bulk_Job_Schema.
		$result = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET payload = %s, claimed_at = UTC_TIMESTAMP() WHERE job_id = %d AND seq = %d AND state = 'applying' AND claim_token = %s", $payload, $job_id, $seq, $token ) );
		if ( false === $result ) {
			throw new \RuntimeException( 'Could not store the bulk job payload: ' . $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- job error text: stored, sent as REST JSON, rendered as React text (see the class docblock).
		}
		if ( 1 === $result ) {
			return true;
		}
		// 0 rows: the same payload in the same second (a settlement re-store), or
		// the item is not ours any more. Only a read tells them apart.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom table from Bulk_Job_Schema.
		$held = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE job_id = %d AND seq = %d AND state = 'applying' AND claim_token = %s", $job_id, $seq, $token ) );
		if ( null === $held && '' !== $wpdb->last_error ) {
			throw new \RuntimeException( 'Could not read the bulk job claim: ' . $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- job error text: stored, sent as REST JSON, rendered as React text (see the class docblock).
		}
		return 1 === (int) $held;
	}

	/**
	 * Hand some of a step's claims straight to settlement (see age_claims()),
	 * by seq: the items a window stopped short of saving.
	 *
	 * @param int    $job_id Job id.
	 * @param int[]  $seqs   Item seqs.
	 * @param string $token  Their claim token.
	 * @throws \RuntimeException When the statement fails.
	 */
	public function age_items( int $job_id, array $seqs, string $token ): void {
		global $wpdb;
		$seqs = array_values( array_unique( array_map( 'intval', $seqs ) ) );
		if ( empty( $seqs ) ) {
			return;
		}
		$table = Bulk_Job_Schema::items_table();
		$in    = implode( ', ', $seqs );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- int-cast seqs.
		$result = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET claimed_at = UTC_TIMESTAMP() - INTERVAL 1 DAY WHERE job_id = %d AND seq IN ( {$in} ) AND state = 'applying' AND claim_token = %s", $job_id, $token ) );
		if ( false === $result ) {
			throw new \RuntimeException( 'Could not release the bulk job claims: ' . $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- job error text: stored, sent as REST JSON, rendered as React text (see the class docblock).
		}
	}

	/**
	 * Record an item's outcome, guarded by its claim token; the payload is
	 * dropped. 0 rows: the item was re-claimed (settled) by another step.
	 *
	 * @param int         $job_id   Job id.
	 * @param int         $seq      Item seq.
	 * @param string      $token    The claim token.
	 * @param string      $state    The final state.
	 * @param string|null $messages Messages JSON, or null.
	 * @return bool Whether this step still held the item.
	 * @throws \RuntimeException When the statement fails.
	 */
	public function finish_item( int $job_id, int $seq, string $token, string $state, ?string $messages ): bool {
		global $wpdb;
		$table = Bulk_Job_Schema::items_table();

		// A message may hold '%': it goes in as an argument, never into the format.
		$set  = null === $messages ? 'state = %s, messages = NULL' : 'state = %s, messages = %s';
		$args = null === $messages ? [ $state ] : [ $state, $messages ];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- custom table from Bulk_Job_Schema; {$set} is one of the two literals above.
		$result = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET {$set}, payload = NULL WHERE job_id = %d AND seq = %d AND state = 'applying' AND claim_token = %s", array_merge( $args, [ $job_id, $seq, $token ] ) ) );
		if ( false === $result ) {
			throw new \RuntimeException( 'Could not record the bulk job item: ' . $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- job error text: stored, sent as REST JSON, rendered as React text (see the class docblock).
		}
		return 1 === $result;
	}

	/**
	 * Hand a failed step's claims straight to settlement: their `claimed_at`
	 * moves a day back, so the next step settles them without waiting.
	 *
	 * @param int      $job_id Job id.
	 * @param string[] $tokens Every claim token the step issued.
	 * @throws \RuntimeException When the statement fails.
	 */
	public function age_claims( int $job_id, array $tokens ): void {
		global $wpdb;
		$tokens = array_values( array_unique( $tokens ) );
		if ( empty( $tokens ) ) {
			return;
		}
		$table = Bulk_Job_Schema::items_table();
		$in    = implode( ', ', array_fill( 0, count( $tokens ), '%s' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom table from Bulk_Job_Schema; {$in} is the placeholder chain built above.
		$result = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET claimed_at = UTC_TIMESTAMP() - INTERVAL 1 DAY WHERE job_id = %d AND state = 'applying' AND claim_token IN ( {$in} )", array_merge( [ $job_id ], $tokens ) ) );
		if ( false === $result ) {
			throw new \RuntimeException( 'Could not release the bulk job claims: ' . $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- job error text: stored, sent as REST JSON, rendered as React text (see the class docblock).
		}
	}

	/**
	 * `applying` items claimed more than $seconds ago, in job order: interrupted.
	 *
	 * @param int $job_id  Job id.
	 * @param int $seconds Settlement timeout.
	 * @param int $limit   Rows.
	 * @return array<int, array<string, mixed>> seq, product_id, parent_id, state, fingerprint, claim_token, payload.
	 * @throws \RuntimeException When the read fails.
	 */
	public function stale_applying( int $job_id, int $seconds, int $limit ): array {
		global $wpdb;
		$table = Bulk_Job_Schema::items_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom table from Bulk_Job_Schema.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT seq, product_id, parent_id, state, fingerprint, claim_token, payload FROM {$table} WHERE job_id = %d AND state = 'applying' AND claimed_at < UTC_TIMESTAMP() - INTERVAL %d SECOND ORDER BY seq LIMIT %d", $job_id, max( 0, $seconds ), max( 1, $limit ) ), ARRAY_A );
		if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
			throw new \RuntimeException( 'Could not read the interrupted bulk job items: ' . $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- job error text: stored, sent as REST JSON, rendered as React text (see the class docblock).
		}
		return $rows;
	}

	/**
	 * Record an apply window: cursor, totals, the step time. Guarded by the lease.
	 *
	 * @param int    $id          Job id.
	 * @param string $token       The step's token.
	 * @param int    $cursor_seq  The next seq to look at.
	 * @param string $totals_json Totals.
	 * @return bool Whether this step still held the lease.
	 */
	public function save_apply_progress( int $id, string $token, int $cursor_seq, string $totals_json ): bool {
		return $this->guarded_update(
			$id,
			$token,
			'cursor_seq = %d, totals_json = %s, last_step_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP()',
			[ $cursor_seq, $totals_json ]
		);
	}

	/**
	 * End an apply step: cursor, totals and the lease release in one statement
	 * (design §10), plus the final status when the job ends. Guarded; 0 rows
	 * means a successor holds the lease, never an error.
	 *
	 * @param int         $id           Job id.
	 * @param string      $token        The step's token.
	 * @param int         $cursor_seq   The next seq to look at.
	 * @param string      $totals_json  Totals.
	 * @param string|null $final_status `done` / `cancelled`, or null while work remains.
	 * @return bool Whether this step still held the lease.
	 */
	public function end_apply_step( int $id, string $token, int $cursor_seq, string $totals_json, ?string $final_status ): bool {
		$set  = 'cursor_seq = %d, totals_json = %s, last_step_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP(), lease_token = NULL, lease_expires_at = NULL';
		$args = [ $cursor_seq, $totals_json ];
		if ( null !== $final_status ) {
			$set   .= ', status = %s, finished_at = UTC_TIMESTAMP()';
			$args[] = $final_status;
		}
		return $this->guarded_update( $id, $token, $set, $args );
	}

	/**
	 * Delete jobs past their keep time, items first: previews past `expires_at`
	 * (unless a live lease is scanning them), and finished jobs older than
	 * $retention_days (the complement of WITHIN_RETENTION). Queued and running
	 * jobs are never touched.
	 *
	 * @param string[] $previews       Preview statuses.
	 * @param string[] $finished       Finished statuses.
	 * @param int      $retention_days Days a finished job is kept.
	 * @return int Jobs deleted.
	 * @throws \RuntimeException When a statement fails.
	 */
	public function delete_stale_jobs( array $previews, array $finished, int $retention_days ): int {
		global $wpdb;
		$jobs  = Bulk_Job_Schema::jobs_table();
		$items = Bulk_Job_Schema::items_table();
		$in_p  = implode( ', ', array_fill( 0, count( $previews ), '%s' ) );
		$in_f  = implode( ', ', array_fill( 0, count( $finished ), '%s' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom table from Bulk_Job_Schema; {$in_p} / {$in_f} are the placeholder chains built above.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM {$jobs}
				WHERE ( status IN ( {$in_p} ) AND expires_at < UTC_TIMESTAMP() AND ( lease_expires_at IS NULL OR lease_expires_at < UTC_TIMESTAMP() ) )
				OR ( status IN ( {$in_f} ) AND finished_at < UTC_TIMESTAMP() - INTERVAL %d DAY )
				ORDER BY id LIMIT %d",
				array_merge( $previews, $finished, [ $retention_days, self::CLEANUP_BATCH ] )
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter
		$ids = array_map( 'intval', is_array( $ids ) ? $ids : [] );
		if ( empty( $ids ) ) {
			return 0;
		}

		$in = implode( ', ', $ids );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- int-cast ids.
		if ( false === $wpdb->query( "DELETE FROM {$items} WHERE job_id IN ( {$in} )" ) ) {
			throw new \RuntimeException( 'Could not delete old bulk job items: ' . $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- job error text: stored, sent as REST JSON, rendered as React text (see the class docblock).
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- int-cast ids.
		$deleted = $wpdb->query( "DELETE FROM {$jobs} WHERE id IN ( {$in} )" );
		if ( false === $deleted ) {
			throw new \RuntimeException( 'Could not delete old bulk jobs: ' . $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- job error text: stored, sent as REST JSON, rendered as React text (see the class docblock).
		}
		return (int) $deleted;
	}

	/**
	 * A lease-guarded UPDATE of one job.
	 *
	 * @param int                $id    Job id.
	 * @param string             $token The step's token.
	 * @param string             $set   SET clause with placeholders.
	 * @param array<int, mixed> $args  Its arguments.
	 * @return bool Whether exactly one row changed (the step still held the lease).
	 * @throws \RuntimeException When the statement fails.
	 */
	private function guarded_update( int $id, string $token, string $set, array $args ): bool {
		global $wpdb;
		$table = Bulk_Job_Schema::jobs_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- custom table from Bulk_Job_Schema; {$set} is the caller's placeholder chain, filled by $args.
		$result = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET {$set} WHERE id = %d AND lease_token = %s", array_merge( $args, [ $id, $token ] ) ) );
		if ( false === $result ) {
			throw new \RuntimeException( 'Could not update the bulk job: ' . $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- job error text: stored, sent as REST JSON, rendered as React text (see the class docblock).
		}
		return 1 === $result;
	}

	/**
	 * @param int      $job_id Job id.
	 * @param string[] $states States; empty = all.
	 * @return array{0: string, 1: array<int, mixed>} WHERE clause and its arguments.
	 */
	private static function item_filter( int $job_id, array $states ): array {
		$where = 'job_id = %d';
		$args  = [ $job_id ];
		if ( ! empty( $states ) ) {
			$where .= ' AND state IN ( ' . implode( ', ', array_fill( 0, count( $states ), '%s' ) ) . ' )';
			$args   = array_merge( $args, array_values( $states ) );
		}
		return [ $where, $args ];
	}

	/**
	 * The one-running-apply lock's name: per site (scoped by the jobs table, as
	 * the duplicate SKU lock is by the lookup table), within MySQL's 64 chars.
	 *
	 * @return string
	 */
	private static function apply_lock_name(): string {
		return 'wcabe_g2_bulk_apply_' . md5( Bulk_Job_Schema::jobs_table() );
	}

	/**
	 * The LIKE pattern that finds a job whose request reached apply: an object
	 * keyed `apply`. A JSON-encoded string value escapes its quotes, so no value
	 * matches; a nested key named `apply` (in the stored context, say) could, so
	 * the match narrows, and a caller that needs certainty decodes the request.
	 *
	 * @return string
	 */
	private static function apply_key_like(): string {
		global $wpdb;
		return '%' . $wpdb->esc_like( '"apply":{' ) . '%';
	}

	/**
	 * @param string|null $bytes Raw bytes, or null.
	 * @return string SQL literal.
	 */
	private static function nullable_hex( ?string $bytes ): string {
		global $wpdb;
		return null === $bytes ? 'NULL' : $wpdb->prepare( 'UNHEX( %s )', bin2hex( $bytes ) );
	}

	/**
	 * @param string|null $value String, or null.
	 * @return string SQL literal.
	 */
	private static function nullable_string( ?string $value ): string {
		global $wpdb;
		return null === $value ? 'NULL' : $wpdb->prepare( '%s', $value );
	}
}
