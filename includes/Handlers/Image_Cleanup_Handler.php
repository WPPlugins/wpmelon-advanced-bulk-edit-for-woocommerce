<?php
/**
 * Deletes orphaned product images when a product is permanently deleted.
 *
 * Hooks into WordPress's global before_delete_post / delete_post actions
 * so cleanup fires regardless of how the product is deleted (WCABE, WooCommerce
 * native, REST API, WP-CLI).
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\Handlers;

use WCABE_G2\REST\Settings_Controller;

defined( 'ABSPATH' ) || exit;

class Image_Cleanup_Handler {

	/**
	 * Attachment IDs collected in before_delete_post, keyed by post ID.
	 *
	 * @var array<int, int[]>
	 */
	private array $pending_attachments = [];

	public function __construct() {
		add_action( 'before_delete_post', [ $this, 'collect_product_images' ] );
		add_action( 'delete_post', [ $this, 'cleanup_orphaned_images' ] );
	}

	/**
	 * Collect featured + gallery image attachment IDs while the product's meta still exists.
	 *
	 * Fires before WordPress deletes post meta rows.
	 *
	 * @param int $post_id Post being deleted.
	 */
	public function collect_product_images( int $post_id ): void {
		$post_type = get_post_type( $post_id );
		if ( ! in_array( $post_type, [ 'product', 'product_variation' ], true ) ) {
			return;
		}

		// For variable products, WooCommerce deletes child variations first via wp_delete_post(),
		// which fires before_delete_post/delete_post per variation. Each variation's images are
		// collected individually by this handler — no explicit variation recursion needed.

		if ( ! Settings_Controller::get( 'delete_product_images' ) ) {
			return;
		}

		$product = wc_get_product( $post_id );
		if ( ! $product ) {
			return;
		}

		$ids = [];

		$thumb_id = $product->get_image_id();
		if ( $thumb_id ) {
			$ids[] = (int) $thumb_id;
		}

		foreach ( $product->get_gallery_image_ids() as $gal_id ) {
			if ( $gal_id ) {
				$ids[] = (int) $gal_id;
			}
		}

		if ( ! empty( $ids ) ) {
			$this->pending_attachments[ $post_id ] = $ids;
		}
	}

	/**
	 * Delete collected attachments that are not used by any other post.
	 *
	 * Fires after WordPress has removed the product's meta rows from the database,
	 * so the orphan-check COUNT queries naturally exclude the deleted product.
	 *
	 * @param int $post_id Post that was deleted.
	 */
	public function cleanup_orphaned_images( int $post_id ): void {
		if ( ! isset( $this->pending_attachments[ $post_id ] ) ) {
			return;
		}

		$attachment_ids = $this->pending_attachments[ $post_id ];
		unset( $this->pending_attachments[ $post_id ] );

		foreach ( $attachment_ids as $att_id ) {
			if ( ! $this->is_attachment_orphaned( $att_id ) ) {
				continue;
			}

			wp_delete_attachment( $att_id, true );
		}
	}

	/**
	 * Check if an attachment is not referenced by any post's featured image or product gallery.
	 *
	 * @param int $att_id Attachment ID.
	 * @return bool True if the attachment is orphaned (safe to delete).
	 */
	// These meta keys (_thumbnail_id, _product_image_gallery) remain in wp_postmeta
	// even with HPOS enabled. HPOS only migrates order data to custom tables, not product meta.
	private function is_attachment_orphaned( int $att_id ): bool {
		global $wpdb;

		// Check if any post uses this as featured image.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- direct count over postmeta for orphan check on attachment delete; runs once per delete, no caching benefit. No WP API matches a postmeta value across all post types efficiently.
		$thumb_usage = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->postmeta}
				 WHERE meta_key = '_thumbnail_id' AND meta_value = %s",
				(string) $att_id
			)
		);

		if ( $thumb_usage > 0 ) {
			return false;
		}

		// Check if any product uses this in its gallery.
		// FIND_IN_SET handles boundary-safe matching (won't match 12 inside "112").
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- direct count using FIND_IN_SET on _product_image_gallery for boundary-safe ID matching (won't match 12 inside "112"). meta_query LIKE '%,12,%' is not boundary-safe; FIND_IN_SET is the correct primitive. No caching benefit on a delete handler.
		$gallery_usage = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->postmeta}
				 WHERE meta_key = '_product_image_gallery'
				 AND FIND_IN_SET(%s, meta_value) > 0",
				(string) $att_id
			)
		);

		if ( $gallery_usage > 0 ) {
			return false;
		}

		return true;
	}
}
