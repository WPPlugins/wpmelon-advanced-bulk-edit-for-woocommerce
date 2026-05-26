<?php
/**
 * Permission helper utilities.
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\Helpers;

defined( 'ABSPATH' ) || exit;

class Permission_Helper {

	public static function can_manage(): bool {
		return current_user_can( 'manage_woocommerce' );
	}

	/**
	 * @return true|\WP_Error
	 */
	public static function rest_permission_check( \WP_REST_Request $request ) {
		if ( ! self::can_manage() ) {
			return new \WP_Error(
				'wcabe_g2_forbidden',
				__( 'You do not have permission to manage products.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				[ 'status' => 403 ]
			);
		}
		return true;
	}
}
