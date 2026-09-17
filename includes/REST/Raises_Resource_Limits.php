<?php
/**
 * Shared request-limit raise for the read-heavy REST controllers.
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\REST;

defined( 'ABSPATH' ) || exit;

/**
 * Raise the request's memory and time limits before building a large response.
 *
 * REST runs OUTSIDE wp-admin, so the WP_MAX_MEMORY_LIMIT that WordPress applies
 * to admin screens (and that hosts and WooCommerce docs tell people to raise)
 * never applied to grid loads, variation expands or CSV exports until this
 * call. One trait, used by every controller that hydrates many products, so a
 * change to the policy cannot land on one endpoint and miss another.
 *
 * Belt and braces. wp_raise_memory_limit() only raises as far as
 * WP_MAX_MEMORY_LIMIT (256M by default), so on a host already at 256M it is a
 * no-op — the memory fixes that actually matter are hydrating only candidate
 * variations (#218) and the streaming export collection in Product_Service, not
 * this call. The time limit is only RAISED to 300s, never lowered:
 * set_time_limit() replaces the current budget, so a host that configured
 * max_execution_time above 300 — or 0 (unlimited) — keeps its setting. 300
 * rather than 0 because these are synchronous web requests and should not be
 * made unbounded by us.
 *
 * TEST SEAM: the method is protected so a test proxy can override it to record
 * the call (or to a no-op); the request-path tests then never call
 * set_time_limit()/ini_set() on the shared PHPUnit process. One test exercises
 * the real method directly and resets the limit afterwards.
 */
trait Raises_Resource_Limits {

	protected function raise_resource_limits(): void {
		wp_raise_memory_limit( 'admin' );
		$current = (int) ini_get( 'max_execution_time' );
		if ( $current > 0 && $current < 300 ) {
			wc_set_time_limit( 300 );
		}
	}
}
