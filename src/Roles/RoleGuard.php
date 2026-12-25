<?php
/**
 * The capability-subset rule: a role is offered only when the creator holds every capability it grants (SPEC §6.1).
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Roles;

use WP_User;

/**
 * Decides which roles a creator may give a temporary user. Nothing is cached between calls, so a creator
 * demoted after making a link, or a role edited to gain a capability, is judged on the current state.
 */
final class RoleGuard {

	/**
	 * Role that needs a tick-box confirmation before it is offered (SPEC §6.9).
	 */
	private const CONFIRMED_ROLE = 'administrator';

	/**
	 * Roles the creator may give, as slug => translated name, in wp_roles() order.
	 *
	 * @param WP_User $creator The user making the link.
	 * @return array<string, string>
	 */
	public static function allowed_roles( WP_User $creator ): array {
		$allowed = array();
		foreach ( wp_roles()->role_names as $slug => $name ) {
			if ( self::holds_every_capability_of( $creator, (string) $slug ) ) {
				$allowed[ $slug ] = $name;
			}
		}

		// The filter may only remove roles: array_intersect_key drops anything it adds.
		$filtered = apply_filters( 'perftl_allowed_roles', $allowed, $creator );
		if ( ! is_array( $filtered ) ) {
			return array();
		}
		return array_intersect_key( $allowed, $filtered );
	}

	/**
	 * Whether the creator may give this role.
	 *
	 * @param WP_User $creator The user making the link.
	 * @param string  $role    Role slug.
	 */
	public static function is_allowed( WP_User $creator, string $role ): bool {
		return array_key_exists( $role, self::allowed_roles( $creator ) );
	}

	/**
	 * Whether choosing this role needs an explicit tick-box.
	 *
	 * @param string $role Role slug.
	 */
	public static function needs_confirmation( string $role ): bool {
		return self::CONFIRMED_ROLE === $role;
	}

	/**
	 * True when every truthy capability the role grants is one the creator holds.
	 *
	 * @param WP_User $creator The user making the link.
	 * @param string  $slug    Role slug.
	 */
	private static function holds_every_capability_of( WP_User $creator, string $slug ): bool {
		$role = get_role( $slug );
		if ( null === $role ) {
			return false;
		}
		// allcaps, not user_can(): user_can() runs meta-capability mapping, which denies some caps (manage_links,
		// unfiltered_upload) even to an administrator who holds them, and would leave the admin screen unusable.
		foreach ( $role->capabilities as $capability => $granted ) {
			if ( $granted && empty( $creator->allcaps[ $capability ] ) ) {
				return false;
			}
		}
		return true;
	}
}
