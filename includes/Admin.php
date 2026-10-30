<?php
/**
 * Admin page registration and asset enqueuing.
 *
 * @package WCABE_G2
 */

namespace WCABE_G2;

defined( 'ABSPATH' ) || exit;

class Admin {

	public function register_menu(): void {
		add_submenu_page(
			'woocommerce',
			__( 'Bulk Edit', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
			__( 'Bulk Edit', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
			'manage_woocommerce',
			'wcabe-g2',
			[ $this, 'render_page' ]
		);
	}

	/**
	 * Add a shortcut to the Bulk Edit page in the WordPress admin bar.
	 *
	 * Gated by the per-user `showAdminBarShortcut` setting (default on) and the
	 * `manage_woocommerce` capability. Fires in both admin and front-end contexts
	 * wherever the admin bar renders for a capable user.
	 *
	 * @param \WP_Admin_Bar $admin_bar The admin bar instance.
	 */
	public function add_admin_bar_link( \WP_Admin_Bar $admin_bar ): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$settings = REST\User_Settings_Controller::get_all();
		if ( empty( $settings['showAdminBarShortcut'] ) ) {
			return;
		}

		$admin_bar->add_node(
			[
				'id'    => 'wcabe-g2-shortcut',
				'title' => '<span class="ab-icon dashicons dashicons-edit" aria-hidden="true"></span><span class="ab-label">'
					. esc_html__( 'Bulk Edit Products', 'wpmelon-advanced-bulk-edit-for-woocommerce' )
					. '</span>',
				'href'  => admin_url( 'admin.php?page=wcabe-g2' ),
				'meta'  => [
					'title' => __( 'WPMelon Advanced Bulk Edit for WooCommerce', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				],
			]
		);
	}

	public function render_page(): void {
		// Settings tab — Pro license page (pure PHP, no React assets).
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only routing check on a query string parameter; no form data is processed and no state is mutated based on this value.
		if (
			sanitize_text_field( wp_unslash( $_GET['tab'] ?? '' ) ) === 'settings'
			&& defined( 'WCABE_G2_PRO' ) && WCABE_G2_PRO
		) {
			do_action( 'wcabe_g2_render_settings_page' );
			return;
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$this->enqueue_assets();
		echo '<div id="wcabe-g2-root" class="wcabe-g2-wrap"></div>';
	}

	private function enqueue_assets(): void {
		wp_enqueue_media();

		// Read once: the config publishes them and the bulk-job field registry
		// is built from them.
		$attribute_schema = Services\Attribute_Service::get_attribute_schema();
		$shipping_classes = Helpers\Product_Helper::get_shipping_class_terms();
		$cogs_enabled     = Helpers\Product_Helper::is_cogs_enabled();

		$config = [
			'apiUrl'            => rest_url( 'wcabe/g2/' ),
			'nonce'             => wp_create_nonce( 'wp_rest' ),
			'version'           => WCABE_G2_VERSION,
			'priceDecimals'     => wc_get_price_decimals(),
			'adminUrl'          => admin_url(),
			'weightUnit'        => get_option( 'woocommerce_weight_unit', 'kg' ),
			'dimensionUnit'     => get_option( 'woocommerce_dimension_unit', 'cm' ),
			'isPro'             => defined( 'WCABE_G2_PRO' ) && WCABE_G2_PRO,
			'cogsEnabled'       => $cogs_enabled,
			// Description saves run wp_kses_post only for users without
			// unfiltered_html (Product_Service::sanitize_description_html()); the
			// description dialog skips its pre-Apply sanitise preview when true —
			// except for the purchase note, which is filtered for everyone (#336,
			// ALWAYS_FILTERED_HTML_FIELDS).
			'canUnfilteredHtml' => current_user_can( 'unfiltered_html' ),
			// Whether this site's woocommerce_stock_amount filter truncates a
			// decimal stock quantity to a whole number (true on a default
			// install). The client only shows the decimal-truncation warning
			// when this is exactly true — a false positive on a float-stock
			// store risks a user re-entering data and losing the fractional
			// part for real, so "unknown" (absent) defaults to no warning.
			'stockAmountIsInteger' => Helpers\Product_Helper::is_stock_amount_integer(),
			// URL protocols the server will accept for the Product URL field.
			// Localized rather than hardcoded client-side because
			// wp_allowed_protocols() is filterable — a site that adds a scheme must
			// not have the client reject it before the request reaches the
			// authoritative server-side check.
			'allowedProtocols'  => array_values( wp_allowed_protocols() ),
			'operationsLimit'   => REST\Operations_Controller::OPERATIONS_LIMIT,
			// Server-authoritative page-size ceiling. The client clamps every page
			// size (picker, custom input, view apply, dirty baselines) to this, so a
			// site that LOWERS wcabe_g2_max_per_page never shows a size the products
			// route would silently reduce.
			'maxPageSize'       => Helpers\Page_Size_Helper::get_max(),
			// Effective batch-save ceiling (min of BATCH_LIMIT and the
			// wcabe_g2_batch_limit filter) — the client caps its save/restore
			// chunk sizes to this so a lowered limit never 400s a chunk.
			'batchLimit'        => REST\Products_Controller::effective_batch_limit(),
			// Variable-capable type slugs ('variable' + registered WC_Product_Variable
			// subclasses, e.g. 'variable-subscription') so the frontend's expand /
			// "Varies" / variation gates match the backend's (#137).
			'variableProductTypes' => Services\Product_Service::get_variable_product_types(),
			// Every accepted REST `orderby` value (the sort-spec table, extension
			// entries included). The client's built-in list covers Free's columns;
			// this is how a persisted sort on a Pro/extension column is recognised
			// at store hydration, BEFORE Pro's bundle has registered it — otherwise
			// the first fetch goes out in default order and is refetched (#223).
			'serverSortableColumns' => Services\Product_Service::get_sortable_columns(),
			'attributesSchema'  => $attribute_schema,
			// Shipping classes as [ slug, name ]. Localized rather than fetched
			// because the grid cell editor, the bulk-edit field and the paste
			// resolver all need the vocabulary synchronously, before any request
			// resolves. The filter panel's copy arrives via GET /filters.
			'shippingClasses'   => $shipping_classes,
			'pluginSettings'    => REST\Settings_Controller::get_all(),
			'userSettings'      => REST\User_Settings_Controller::get_all(),
			// Sync cursor (transport, not a setting) so the client seeds its _rev counter
			// above the last persisted value — see get_stored_rev()/store/ui.ts (review #4).
			'userSettingsRev'   => REST\User_Settings_Controller::get_stored_rev(),
			// The (field, operation) pairs a bulk job accepts: the Bulk Edit panel
			// offers "All matching products" only when every row is one (#298).
			// An object even when empty, so the client always reads a map.
			'bulkJobOperations' => (object) ( new Services\Bulk_Field_Registry( $attribute_schema, $shipping_classes, $cogs_enabled ) )->supported_operations(),
			'bulkJobs'          => self::bulk_jobs_config(),
			// Prices and the Black Friday phase for the upgrade dialog (#341).
			'upgradeOffer'      => Helpers\Upgrade_Offer::js_config( Helpers\Upgrade_Offer::current_phase() ),
		];

		$config = apply_filters( 'wcabe_g2_js_config', $config );


		$this->enqueue_prod_assets( $config );
	}

	/**
	 * What the Bulk Edit panel needs about bulk jobs on load (#298): the
	 * operation keys a job reads, who is looking (a job's owner drives it), when
	 * another manager may cancel an idle job, the site's active apply and this
	 * user's completion notice.
	 *
	 * @return array<string, mixed>
	 */
	private static function bulk_jobs_config(): array {
		$user_id = get_current_user_id();
		return array_merge(
			[
				'operationKeys'   => Services\Bulk_Engine::operation_keys(),
				'userId'          => $user_id,
				'idleCancelAfter' => Services\Bulk_Job_Service::idle_cancel_after(),
			],
			( new Services\Bulk_Job_Service() )->current( $user_id )
		);
	}



	public function add_module_type_to_admin_script( string $tag, string $handle ): string {
		$module_handles = [
			'wcabe-g2-admin',
		];
		if ( in_array( $handle, $module_handles, true ) ) {
			$tag = str_replace( ' src=', ' type="module" src=', $tag );
		}
		return $tag;
	}

	private function enqueue_prod_assets( array $config ): void {
		$manifest_path = WCABE_G2_PLUGIN_DIR . 'assets/dist/manifest.json';

		if ( ! file_exists( $manifest_path ) ) {
			return;
		}

		$manifest = json_decode( file_get_contents( $manifest_path ), true );
		if ( ! $manifest ) {
			return;
		}

		$entry_key = 'assets/src/main.tsx';
		if ( ! isset( $manifest[ $entry_key ] ) ) {
			return;
		}

		$entry = $manifest[ $entry_key ];
		$dist_url = WCABE_G2_PLUGIN_URL . 'assets/dist/';

		// Enqueue CSS if present.
		if ( ! empty( $entry['css'] ) ) {
			foreach ( $entry['css'] as $i => $css_file ) {
				wp_enqueue_style(
					'wcabe-g2-admin' . ( $i > 0 ? '-' . $i : '' ),
					$dist_url . $css_file,
					[],
					WCABE_G2_VERSION
				);
			}
		}

		// Enqueue JS. No `ver` query string, deliberately: the lazily loaded
		// description-editor chunk (#248) imports shared code from this entry by
		// its bare file URL, and a module loaded as `main-X.js?ver=1.0` is a
		// DIFFERENT module to the browser — the entry would evaluate a second
		// time. The Vite content hash in the file name already busts caches.
		// phpcs:disable WordPress.WP.EnqueuedResourceParameters.MissingVersion,WordPress.WP.EnqueuedResourceParameters.NoExplicitVersion -- content-hashed file name; see above.
		wp_enqueue_script(
			'wcabe-g2-admin',
			$dist_url . $entry['file'],
			[ 'wp-element', 'wp-i18n', 'wp-api-fetch', 'wp-autop' ],
			null,
			true
		);
		// phpcs:enable WordPress.WP.EnqueuedResourceParameters.MissingVersion,WordPress.WP.EnqueuedResourceParameters.NoExplicitVersion

		wp_set_script_translations(
			'wcabe-g2-admin',
			'wpmelon-advanced-bulk-edit-for-woocommerce',
			WCABE_G2_PLUGIN_DIR . 'languages'
		);

		// Add type="module" to the script tag.
		add_filter( 'script_loader_tag', [ $this, 'add_module_type_to_admin_script' ], 10, 2 );

		// Output config as inline script to preserve types (wp_localize_script coerces to strings).
		wp_add_inline_script(
			'wcabe-g2-admin',
			'window.wcabeG2 = ' . wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP ) . ';'
			. 'if(window.wcabeG2.userSettings&&window.wcabeG2.userSettings.darkMode)'
			. '{document.body.setAttribute("data-wcabe-theme","dark");}',
			'before'
		);

		do_action( 'wcabe_g2_after_enqueue_scripts' );
	}
}
