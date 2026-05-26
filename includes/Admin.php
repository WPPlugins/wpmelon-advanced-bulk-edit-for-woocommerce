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

		$config = [
			'apiUrl'            => rest_url( 'wcabe/g2/' ),
			'nonce'             => wp_create_nonce( 'wp_rest' ),
			'version'           => WCABE_G2_VERSION,
			'priceDecimals'     => wc_get_price_decimals(),
			'adminUrl'          => admin_url(),
			'weightUnit'        => get_option( 'woocommerce_weight_unit', 'kg' ),
			'dimensionUnit'     => get_option( 'woocommerce_dimension_unit', 'cm' ),
			'isPro'             => defined( 'WCABE_G2_PRO' ) && WCABE_G2_PRO,
			'operationsLimit'   => REST\Operations_Controller::OPERATIONS_LIMIT,
			'attributesSchema'  => Services\Attribute_Service::get_attribute_schema(),
			'pluginSettings'    => REST\Settings_Controller::get_all(),
			'userSettings'      => REST\User_Settings_Controller::get_all(),
		];

		$config = apply_filters( 'wcabe_g2_js_config', $config );


		$this->enqueue_prod_assets( $config );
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
		$manifest_path = WCABE_G2_PLUGIN_DIR . 'assets/dist/.vite/manifest.json';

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

		// Enqueue JS.
		wp_enqueue_script(
			'wcabe-g2-admin',
			$dist_url . $entry['file'],
			[ 'wp-element', 'wp-i18n' ],
			WCABE_G2_VERSION,
			true
		);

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
