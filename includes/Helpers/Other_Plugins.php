<?php
/**
 * The "Check our other plugins" cards (#346).
 *
 * The same class and the same catalog go in every WPMelon plugin. Each copy
 * changes CURRENT_SLUG and the text domain, and ships the icons of the other
 * plugins. A new plugin is one new entry in catalog(). There is no HTML here, so a
 * plugin can render the cards in PHP or pass them to a React screen.
 *
 * WordPress.org rules: nothing here calls a remote server. The list and the icons
 * ship with the plugin, and the install state comes from the local plugin headers.
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\Helpers;

defined( 'ABSPATH' ) || exit;

class Other_Plugins {

	/** This plugin: never listed, and the source of its outbound links. */
	public const CURRENT_SLUG = 'wpmelon-advanced-bulk-edit-for-woocommerce';

	public const STATUS_ACTIVE    = 'active';
	public const STATUS_INSTALLED = 'installed';
	public const STATUS_AVAILABLE = 'available';

	/**
	 * Every WPMelon plugin, this one included. `slug` is the WordPress.org slug and
	 * the plugin's text domain.
	 *
	 * @return array<int, array{slug: string, name: string, pitch: string, icon: string, pro_url: string}>
	 */
	public static function catalog(): array {
		return [
			[
				'slug'    => 'wpmelon-advanced-bulk-edit-for-woocommerce',
				'name'    => 'WPMelon Advanced Bulk Edit for WooCommerce',
				'pitch'   => __( 'Bulk edit WooCommerce products in a fast Excel-like grid. Edit prices, stock, SKUs, images, categories, tags, and variations inline.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'icon'    => 'wpmelon-advanced-bulk-edit-for-woocommerce.png',
				'pro_url' => 'https://wpmelon.com/bulk-edit/',
			],
			[
				'slug'    => 'wpmelon-product-customization-fields',
				'name'    => 'WPMelon Product Customization Fields for WooCommerce',
				'pitch'   => __( 'Add option fields to WooCommerce products: text, select, swatches, dates, file uploads and more, each with its own price.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				'icon'    => 'wpmelon-product-customization-fields.png',
				'pro_url' => 'https://wpmelon.com/product-options/#pro',
			],
		];
	}

	/**
	 * The other plugins, with what a card needs to show them.
	 *
	 * @return array<int, array<string, string|null>>
	 */
	public static function cards(): array {
		// Admin-only file: loaded on admin pages, but not in REST or the tests.
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$can_install  = current_user_can( 'install_plugins' );
		$is_multisite = is_multisite();

		$cards = [];
		foreach ( self::catalog() as $plugin ) {
			if ( self::CURRENT_SLUG === $plugin['slug'] ) {
				continue;
			}

			$cards[] = [
				'slug'        => $plugin['slug'],
				'name'        => $plugin['name'],
				'pitch'       => $plugin['pitch'],
				'status'      => self::status( $plugin['slug'] ),
				'icon_url'    => WCABE_G2_PLUGIN_URL . 'assets/images/other-plugins/' . $plugin['icon'],
				'details_url' => self::details_url( $plugin['slug'], $can_install, $is_multisite ),
				'listing_url' => 'https://wordpress.org/plugins/' . $plugin['slug'] . '/',
				'pro_link'    => self::pro_link( $plugin['pro_url'], $plugin['slug'] ),
			];
		}

		return $cards;
	}

	/**
	 * The core plugin-details screen for the install modal, or null when this user
	 * can't use it. Multisite gets null too: `plugin-install.php` only works in the
	 * network admin, which is cross-origin from a sub-site on a subdomain network,
	 * and core's modal script can't reach into a cross-origin frame.
	 */
	public static function details_url( string $slug, bool $can_install, bool $is_multisite ): ?string {
		if ( ! $can_install || $is_multisite ) {
			return null;
		}

		return admin_url( 'plugin-install.php?tab=plugin-information&plugin=' . $slug . '&TB_iframe=true&width=600&height=550' );
	}

	/**
	 * Matched on the Text Domain header, not the folder: a Pro package has its own
	 * folder, and a development copy can sit in any folder.
	 */
	private static function status( string $slug ): string {
		$status = self::STATUS_AVAILABLE;

		foreach ( get_plugins() as $file => $headers ) {
			if ( ( $headers['TextDomain'] ?? '' ) !== $slug ) {
				continue;
			}
			if ( is_plugin_active( $file ) ) {
				return self::STATUS_ACTIVE;
			}
			$status = self::STATUS_INSTALLED;
		}

		return $status;
	}

	private static function pro_link( string $url, string $target_slug ): string {
		return add_query_arg(
			[
				'utm_source'   => self::CURRENT_SLUG,
				'utm_medium'   => 'plugin-settings',
				'utm_campaign' => 'cross-promo',
				'utm_content'  => $target_slug,
			],
			$url
		);
	}
}
