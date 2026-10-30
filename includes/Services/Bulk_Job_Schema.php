<?php
/**
 * Bulk-job schema: installs and upgrades the two bulk-job tables.
 *
 * @package WCABE_G2\Services
 */

namespace WCABE_G2\Services;

defined( 'ABSPATH' ) || exit;

/**
 * Owns the CREATE TABLE definitions and the dbDelta version gate for Free's
 * custom tables (Change Simulator design §8, #296): one row per bulk job and
 * one per product or variation it covers. They hold plugin bookkeeping (the
 * frozen rows of a preview, its fingerprints and counts), not product data;
 * every product read and write stays on the WC CRUD API.
 *
 * Installed the way Pro's Operation History schema is (Pro_History_Schema):
 * on admin_init and lazily before the first job is created, never from an
 * activation hook. Per blog on multisite, through `$wpdb->prefix`. Dropped by
 * uninstall.php.
 *
 * Tests install the tables once in tests/php/bootstrap.php, before any test
 * transaction: inside one, WP's test case rewrites CREATE TABLE into CREATE
 * TEMPORARY TABLE, which SHOW TABLES does not list.
 */
final class Bulk_Job_Schema {

	/**
	 * Bump when the CREATE TABLE definitions change; dbDelta reconciles the live
	 * tables on the next maybe_install().
	 *
	 * '1': the jobs and items tables (#296), with the runner's lease, claim and
	 *      cursor columns already in place for #297.
	 * '2': `payload` on the items table: the changes an apply step is about to
	 *      save, kept only while the item is `applying`, for settlement (#297).
	 * '3': `acknowledged_at` on the jobs table: when the owner dismissed the
	 *      job's completion notice (#298).
	 */
	public const DB_VERSION = '3';

	public const OPTION_KEY = 'wcabe_g2_db_version';

	/**
	 * Request-level cache for the version check.
	 *
	 * @var bool|null
	 */
	private static $is_current = null;

	/**
	 * Install or upgrade the tables when the stored version is stale.
	 */
	public static function maybe_install(): void {
		if ( self::is_current() ) {
			return;
		}
		self::install();
	}

	/**
	 * Whether the stored schema version matches DB_VERSION (request-cached).
	 * install() stamps it only once both tables verifiably exist, so it doubles
	 * as the "tables are ready" check.
	 */
	public static function is_current(): bool {
		if ( null === self::$is_current ) {
			self::$is_current = ( get_option( self::OPTION_KEY ) === self::DB_VERSION );
		}
		return self::$is_current;
	}

	/**
	 * Clear the request-level cache (after install(), and for tests).
	 */
	public static function reset_cache(): void {
		self::$is_current = null;
	}

	/**
	 * @return string The jobs table.
	 */
	public static function jobs_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'wcabe_g2_bulk_jobs';
	}

	/**
	 * @return string The items table.
	 */
	public static function items_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'wcabe_g2_bulk_job_items';
	}

	/**
	 * Create or reconcile both tables, then stamp the version when both exist.
	 * A host that cannot create them stays unstamped and is retried on the next
	 * admin_init or job creation.
	 */
	public static function install(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset_collate = $wpdb->get_charset_collate();
		$jobs            = self::jobs_table();
		$items           = self::items_table();

		// dbDelta syntax constraints: each column and key on its own line, two
		// spaces after PRIMARY KEY, the KEY keyword (never INDEX), no DEFAULT on
		// TEXT columns, no spaces inside key column lists. `cursor` is a MySQL
		// reserved word, hence `cursor_seq`. Every DATETIME is UTC, written from
		// UTC_TIMESTAMP() so the lease and the expiry compare on one clock.
		dbDelta(
			"CREATE TABLE {$jobs} (
	id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
	uuid CHAR(36) NOT NULL,
	user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
	status VARCHAR(16) NOT NULL,
	request_json LONGTEXT NOT NULL,
	parent_ids LONGTEXT NOT NULL,
	totals_json TEXT NULL,
	preview_json MEDIUMTEXT NULL,
	scan_cursor INT UNSIGNED NOT NULL DEFAULT 0,
	item_count INT UNSIGNED NOT NULL DEFAULT 0,
	cursor_seq INT UNSIGNED NOT NULL DEFAULT 0,
	error_message TEXT NULL,
	lease_token CHAR(32) NULL,
	lease_expires_at DATETIME NULL,
	last_step_at DATETIME NULL,
	created_at DATETIME NOT NULL,
	updated_at DATETIME NOT NULL,
	expires_at DATETIME NULL,
	finished_at DATETIME NULL,
	acknowledged_at DATETIME NULL,
	PRIMARY KEY  (id),
	UNIQUE KEY uuid (uuid),
	KEY status (status),
	KEY user_id (user_id)
) ENGINE=InnoDB {$charset_collate};"
		);

		// `job_unique` / `job_gtin` make the uniqueness pass about 7× faster at
		// 116k items for about 16% more insert time (design §14).
		dbDelta(
			"CREATE TABLE {$items} (
	job_id BIGINT UNSIGNED NOT NULL,
	seq INT UNSIGNED NOT NULL,
	product_id BIGINT UNSIGNED NOT NULL,
	parent_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
	state VARCHAR(16) NOT NULL,
	fingerprint BINARY(16) NULL,
	result_hash BINARY(16) NULL,
	unique_key VARCHAR(191) NULL,
	gtin_key VARCHAR(191) NULL,
	claim_token CHAR(32) NULL,
	claimed_at DATETIME NULL,
	payload MEDIUMTEXT NULL,
	messages TEXT NULL,
	PRIMARY KEY  (job_id,seq),
	KEY job_state (job_id,state),
	KEY job_unique (job_id,unique_key),
	KEY job_gtin (job_id,gtin_key)
) ENGINE=InnoDB {$charset_collate};"
		);

		if ( self::table_exists( $jobs ) && self::table_exists( $items ) ) {
			update_option( self::OPTION_KEY, self::DB_VERSION, false );
		}

		self::reset_cache();
	}

	/**
	 * @param string $table Table name.
	 * @return bool
	 */
	private static function table_exists( string $table ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table;
	}
}
