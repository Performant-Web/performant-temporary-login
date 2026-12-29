<?php
/**
 * Shared setup for the link repository tests.
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Tests;

use Performant\TemporaryLogin\Lifecycle\Lifecycle;
use Performant\TemporaryLogin\Lifecycle\Schema;
use Performant\TemporaryLogin\Links\LinkRepository;
use WP_UnitTestCase;

/**
 * DDL commits in MySQL, so the real table is created and dropped by hand.
 */
abstract class LinkTestCase extends WP_UnitTestCase {
	/**
	 * Repository under test.
	 *
	 * @var LinkRepository
	 */
	protected LinkRepository $repo;


	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_tables();
		Lifecycle::activate();
		$this->repo = new LinkRepository();
	}

	public function tear_down() {
		$this->drop_tables();
		parent::tear_down();
	}

	/** A creator who passes the create_users check (super admin on multisite). */
	protected function admin(): \WP_User {
		$id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $id );
		}
		return new \WP_User( $id );
	}

	protected function drop_tables(): void {
		global $wpdb;
		foreach ( Schema::current_tables() as $table ) {
			$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB
		}
		delete_option( Lifecycle::OPTION );
		wp_clear_scheduled_hook( Lifecycle::CRON_HOOK );
	}

	protected function make( array $over = array() ): int {
		return $this->repo->insert(
			array_merge(
				array(
					'user_id'       => 5,
					'creator_id'    => 1,
					'role'          => 'editor',
					'token_hash'    => str_repeat( 'a', 64 ),
					'created_at'    => 1000,
					'expires_at'    => 5000,
					'uses_allowed'  => 1,
					'redirect_path' => '/wp-admin/',
				),
				$over
			)
		);
	}

	/**
	 * A link row for an existing user and creator, with the user marker set.
	 *
	 * @param int $user    Temporary user id.
	 * @param int $creator Creator id.
	 * @return int Link id.
	 */
	protected function marked_link( int $user, int $creator ): int {
		$link = $this->make(
			array(
				'user_id'    => $user,
				'creator_id' => $creator,
			)
		);
		add_user_meta( $user, LinkRepository::USER_META, $link, true );
		return $link;
	}

	/**
	 * A user with a display name and role, for a test.
	 *
	 * @param string $name Display name.
	 * @param string $role Role slug.
	 */
	protected function person( string $name, string $role ): int {
		return (int) self::factory()->user->create(
			array(
				'role'         => $role,
				'display_name' => $name,
			)
		);
	}

	/**
	 * A user who existed and was then deleted, so a link can point at nothing.
	 */
	protected function deleted_person(): int {
		$id = $this->person( 'Gone', 'subscriber' );
		wp_delete_user( $id );
		return $id;
	}

	/**
	 * Insert a link row exactly as given. insert() always starts a link active with no uses, so a
	 * fixture that needs another state, uses or last use writes the row itself.
	 *
	 * @param array<string,mixed> $fields Column values; missing ones take the defaults below.
	 * @return int Link id.
	 */
	protected function raw_link( array $fields ): int {
		global $wpdb;
		$row = array_merge(
			array(
				'user_id'       => 0,
				'creator_id'    => 0,
				'role'          => 'editor',
				'token_hash'    => hash( 'sha256', uniqid( '', true ) ),
				'created_at'    => 0,
				'expires_at'    => 0,
				'last_used_at'  => 0,
				'uses_allowed'  => 1,
				'uses_made'     => 0,
				'redirect_path' => '/wp-admin/',
				'state'         => LinkRepository::STATE_ACTIVE,
				'removal_note'  => '',
			),
			$fields
		);
		$wpdb->insert( Schema::current_tables()['links'], $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test fixture.
		return (int) $wpdb->insert_id;
	}

	/**
	 * One link in each state, plus each edge case the Links list and Diagnostics must show correctly.
	 * Users left behind: only `left_behind`, whose user is still present.
	 *
	 * @param int $now UTC unix time the seed is built around.
	 * @return array<string,int> Link id by key.
	 */
	protected function seed_report_links( int $now ): array {
		$day     = DAY_IN_SECONDS;
		$creator = $this->person( 'Ada Creator', 'administrator' );
		$base    = array(
			'creator_id' => $creator,
			'created_at' => $now - HOUR_IN_SECONDS,
			'expires_at' => $now + $day,
		);
		$seed    = array(
			'active'       => array(
				'user_id' => $this->person( 'Temp Active', 'editor' ),
				'state'   => LinkRepository::STATE_ACTIVE,
			),
			'used'         => array(
				'user_id'      => $this->person( 'Temp Used', 'editor' ),
				'state'        => LinkRepository::STATE_USED,
				'uses_made'    => 1,
				'last_used_at' => $now - 60,
			),
			'left_behind'  => array(
				'user_id'      => $this->person( 'Temp Left', 'editor' ),
				'state'        => LinkRepository::STATE_EXPIRED,
				'expires_at'   => $now - $day,
				'removal_note' => 'Posts could not be handed over',
			),
			'revoked'      => array(
				'user_id' => $this->deleted_person(),
				'state'   => LinkRepository::STATE_REVOKED,
			),
			'until_expiry' => array(
				'user_id'      => $this->person( 'Temp Many', 'editor' ),
				'uses_allowed' => 0,
				'uses_made'    => 3,
				'last_used_at' => $now - 120,
			),
			'never'        => array(
				'user_id' => $this->person( 'Temp Never', 'editor' ),
			),
			'user_gone'    => array(
				'user_id'    => $this->deleted_person(),
				'state'      => LinkRepository::STATE_EXPIRED,
				'expires_at' => $now - $day,
			),
			'creator_gone' => array(
				'user_id'    => $this->person( 'Temp Orphan', 'editor' ),
				'creator_id' => $this->deleted_person(),
			),
		);
		$ids     = array();
		foreach ( $seed as $key => $over ) {
			$ids[ $key ] = $this->raw_link( array_merge( $base, $over ) );
		}
		return $ids;
	}
}
