<?php
/**
 * Main plugin class.
 *
 * @package WCABE_G2
 */

namespace WCABE_G2;

defined( 'ABSPATH' ) || exit;

class Main {

	/** @var Main|null */
	private static $instance = null;

	public static function instance(): Main {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		$this->init_hooks();
	}

	private function init_hooks(): void {
		$admin = new Admin();
		add_action( 'admin_menu', [ $admin, 'register_menu' ] );
		add_action( 'admin_bar_menu', [ $admin, 'add_admin_bar_link' ], 99 );
		add_action( 'rest_api_init', [ $this, 'register_rest_routes' ] );

		// Attribute columns — Free feature, always active.
		new Handlers\Attribute_Handler();
		new Handlers\Attribute_Save_Handler();

		// Image cleanup on product delete — Free feature, controlled by plugin setting.
		new Handlers\Image_Cleanup_Handler();

		// Debug tracing — appends server metrics to REST responses when enabled.
		new Handlers\Debug_Trace_Handler();

		// Page-cache opt-out — keeps cache plugins from serving stale REST responses.
		new Handlers\Rest_Page_Cache_Handler();

		// WordPress save-hook compatibility — Free feature, controlled by plugin setting.
		new Handlers\WP_Save_Hooks_Handler();

		// Bulk-job tables (#296): installed and upgraded on admin_init, and lazily
		// before the first job.
		add_action( 'admin_init', [ Services\Bulk_Job_Schema::class, 'maybe_install' ] );
		// The WP-Cron tick that carries an apply on without the tab (#297).
		new Handlers\Bulk_Job_Tick_Handler();

		// Black Friday 2026 notice on the Bulk Edit screen (#341) — Free only, sale phase only.
		new Handlers\Upgrade_Offer_Notice_Handler();

		// The one-time WordPress.org review ask (#447): counted on saves, the notice
		// on the Bulk Edit screens and the Dashboard. A screen-started bulk edit
		// counts when a step (the tab's or WP-Cron's) finishes it.
		add_action( 'wcabe_g2_bulk_job_after_step', [ new Services\Review_Ask_Service(), 'on_job_step' ] );
		new Handlers\Review_Ask_Notice_Handler();

		// Catalog Health on the WordPress Dashboard (#371): the stored scan, never a new one.
		new Handlers\Catalog_Health_Widget_Handler();

		// AI agent abilities and our MCP server (#437): registered only while the
		// `agent_abilities` setting is on, on WordPress 6.9+.
		( new Abilities\Abilities_Registrar() )->register();
		// Free's three read abilities (#438).
		add_action( 'wcabe_g2_register_abilities', [ Abilities\Free_Abilities::class, 'register' ] );
	}

	public function register_rest_routes(): void {
		$controllers = [
			new REST\Products_Controller(),
			new REST\Variations_Controller(),
			new REST\Filters_Controller(),
			new REST\Views_Controller(),
			new REST\Export_Controller(),
			new REST\Operations_Controller(),
			new REST\Settings_Controller(),
			new REST\User_Settings_Controller(),
			new REST\Bulk_Jobs_Controller(),
			new REST\Notices_Controller(),
			new REST\Review_Ask_Controller(),
			new REST\Feedback_Controller(),
			new REST\Health_Controller(),
		];

		$controllers = apply_filters( 'wcabe_g2_rest_controllers', $controllers );

		foreach ( $controllers as $controller ) {
			$controller->register_routes();
		}
	}
}
