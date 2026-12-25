<?php
/**
 * RoleGuard: a role is offered only when the creator holds every capability it grants (SPEC §6.1).
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Tests;

use Performant\TemporaryLogin\Roles\RoleGuard;
use WP_UnitTestCase;

/**
 * Covers RoleGuard against a default install, custom roles and the perftl_allowed_roles filter.
 */
class RoleGuardTest extends WP_UnitTestCase {

	public function tear_down() {
		remove_all_filters( 'perftl_allowed_roles' );
		remove_role( 'shop_manager' );
		remove_role( 'custom_editor' );
		parent::tear_down();
	}

	private function user_with_role( string $role ): \WP_User {
		return new \WP_User( self::factory()->user->create( array( 'role' => $role ) ) );
	}

	public function test_administrator_is_offered_every_default_role() {
		$admin = $this->user_with_role( 'administrator' );
		$slugs = array_keys( RoleGuard::allowed_roles( $admin ) );
		$this->assertSame( array( 'administrator', 'editor', 'author', 'contributor', 'subscriber' ), $slugs );
	}

	public function test_editor_is_offered_everything_below_administrator() {
		$editor = $this->user_with_role( 'editor' );
		$slugs  = array_keys( RoleGuard::allowed_roles( $editor ) );
		$this->assertSame( array( 'editor', 'author', 'contributor', 'subscriber' ), $slugs );
		$this->assertFalse( RoleGuard::is_allowed( $editor, 'administrator' ) );
	}

	public function test_offered_roles_map_slug_to_translated_name() {
		$admin = $this->user_with_role( 'administrator' );
		$roles = RoleGuard::allowed_roles( $admin );
		$this->assertSame( wp_roles()->role_names['editor'], $roles['editor'] );
	}

	public function test_role_with_a_capability_the_editor_lacks_is_refused() {
		add_role(
			'shop_manager',
			'Shop manager',
			array(
				'edit_posts'         => true,
				'manage_woocommerce' => true,
			)
		);
		$editor = $this->user_with_role( 'editor' );
		$this->assertFalse( RoleGuard::is_allowed( $editor, 'shop_manager' ) );
	}

	public function test_custom_role_equal_to_editor_plus_one_capability_is_refused_until_the_capability_is_removed() {
		$editor_caps = wp_roles()->get_role( 'editor' )->capabilities;
		add_role( 'custom_editor', 'Custom editor', $editor_caps + array( 'manage_options' => true ) );
		$editor = $this->user_with_role( 'editor' );
		$this->assertFalse( RoleGuard::is_allowed( $editor, 'custom_editor' ) );

		get_role( 'custom_editor' )->remove_cap( 'manage_options' );
		$this->assertTrue( RoleGuard::is_allowed( $editor, 'custom_editor' ) );
	}

	public function test_creator_demoted_between_two_calls_loses_the_role() {
		$editor = $this->user_with_role( 'editor' );
		$this->assertTrue( RoleGuard::is_allowed( $editor, 'editor' ) );

		$editor->set_role( 'author' );
		$this->assertFalse( RoleGuard::is_allowed( $editor, 'editor' ) );
		$this->assertArrayNotHasKey( 'editor', RoleGuard::allowed_roles( $editor ) );
	}

	public function test_filter_can_remove_a_role_but_not_add_one() {
		add_filter(
			'perftl_allowed_roles',
			static function ( $roles ) {
				unset( $roles['author'] );
				$roles['made_up_role'] = 'Made up';
				return $roles;
			}
		);
		$admin = $this->user_with_role( 'administrator' );
		$roles = RoleGuard::allowed_roles( $admin );

		$this->assertArrayNotHasKey( 'author', $roles );
		$this->assertArrayNotHasKey( 'made_up_role', $roles );
		$this->assertArrayHasKey( 'editor', $roles );
	}

	public function test_is_allowed_is_false_for_an_unknown_slug() {
		$admin = $this->user_with_role( 'administrator' );
		$this->assertFalse( RoleGuard::is_allowed( $admin, 'nope' ) );
	}

	public function test_only_administrator_needs_confirmation() {
		$this->assertTrue( RoleGuard::needs_confirmation( 'administrator' ) );
		$this->assertFalse( RoleGuard::needs_confirmation( 'editor' ) );
	}

	public function test_creator_with_no_role_capabilities_gets_an_empty_list() {
		$nobody = new \WP_User( self::factory()->user->create( array( 'role' => '' ) ) );
		$this->assertSame( array(), RoleGuard::allowed_roles( $nobody ) );
	}
}
