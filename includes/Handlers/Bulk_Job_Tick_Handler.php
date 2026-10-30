<?php
/**
 * WP-Cron fallback for bulk-job applies.
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\Handlers;

use WCABE_G2\REST\Raises_Resource_Limits;
use WCABE_G2\Services\Bulk_Job_Service;

defined( 'ABSPATH' ) || exit;

/**
 * Listens for the `wcabe_g2_bulk_job_tick` event, which carries an apply on
 * while no tab drives its steps (Change Simulator design §10, #297). The
 * event is scheduled by apply and resume, and by each tick while work remains.
 */
class Bulk_Job_Tick_Handler {

	use Raises_Resource_Limits;

	public function __construct() {
		add_action( Bulk_Job_Service::TICK_HOOK, [ $this, 'handle' ] );
	}

	/**
	 * Run the tick for one job. wp-cron.php raises only the memory limit, so
	 * the time limit is raised here.
	 *
	 * @param mixed $uuid The job uuid (the event's argument).
	 */
	public function handle( $uuid ): void {
		if ( ! is_string( $uuid ) || '' === $uuid ) {
			return;
		}
		$this->raise_resource_limits();
		( new Bulk_Job_Service() )->tick( $uuid );
	}
}
