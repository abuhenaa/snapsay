<?php
/**
 * Capability registration and moderation permission helper.
 *
 * @package Snapsay\Compliance
 */

declare(strict_types=1);

namespace Snapsay\Compliance;

use Snapsay\Core\Hooks;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class CapabilityManager {

	public const CAP_MANAGE   = 'snapsay_manage';
	public const CAP_MODERATE = 'snapsay_moderate';

	/**
	 * Grant Snapsay capabilities to default WordPress/WooCommerce roles on activation.
	 *
	 * @return void
	 */
	public function grant_defaults(): void {
		$admin = get_role( 'administrator' );
		if ( null !== $admin ) {
			$admin->add_cap( self::CAP_MANAGE );
			$admin->add_cap( self::CAP_MODERATE );
		}

		foreach ( array( 'editor', 'shop_manager' ) as $role_name ) {
			$role = get_role( $role_name );
			if ( null !== $role ) {
				$role->add_cap( self::CAP_MODERATE );
			}
		}
	}

	/**
	 * Remove Snapsay capabilities from all roles (used on opt-in uninstall).
	 *
	 * @return void
	 */
	public function revoke_all(): void {
		$wp_roles = wp_roles();
		foreach ( array_keys( $wp_roles->roles ) as $role_name ) {
			$role = get_role( $role_name );
			if ( null !== $role ) {
				$role->remove_cap( self::CAP_MANAGE );
				$role->remove_cap( self::CAP_MODERATE );
			}
		}
	}

	/**
	 * Determine whether a user can moderate Snapsay media.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return bool
	 */
	public function user_can_moderate( int $user_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}

		$can = user_can( $user_id, self::CAP_MODERATE ) || user_can( $user_id, 'moderate_comments' );

		return (bool) apply_filters( Hooks::CAN_MODERATE, $can, $user_id );
	}
}
