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
}
