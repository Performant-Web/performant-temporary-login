<?php
/**
 * Creating a link writes no post, term or site option (SPEC §6.6).
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Tests;

use Performant\TemporaryLogin\Cleanup\UserRemover;
use Performant\TemporaryLogin\Links\CreateRequest;
use Performant\TemporaryLogin\Links\LinkFactory;

/**
 * Milestone 3 extends this with the reassigned posts.
 */
class NoContentWritesTest extends LinkTestCase {

	private function checksum(): array {
		global $wpdb;
		$parts = array();
		foreach ( array( $wpdb->posts, $wpdb->postmeta, $wpdb->terms, $wpdb->term_taxonomy ) as $table ) {
			$parts[] = $wpdb->get_results( "SELECT * FROM {$table}", ARRAY_A ); // phpcs:ignore WordPress.DB
		}
		$parts[] = $wpdb->get_results( // phpcs:ignore WordPress.DB
			$wpdb->prepare( "SELECT * FROM {$wpdb->options} WHERE option_name NOT LIKE %s AND option_name NOT LIKE %s ORDER BY option_name", 'perftl\_%', '\_transient%' ), // phpcs:ignore WordPress.DB
			ARRAY_A
		);
		$options = wp_list_pluck( $parts[4], 'option_value', 'option_name' );
		// Core's own user counter, bumped by any wp_insert_user(); not content.
		unset( $options['user_count'] );
		$parts[4] = $options;
		return $parts;
	}

	public function test_create_writes_no_content() {
		$admin = $this->admin();
		self::factory()->post->create();
		$before = $this->checksum();
		$result = ( new LinkFactory( $this->repo ) )->create( $admin, new CreateRequest( 'Helper', 'editor' ) );
		$this->assertIsArray( $result );
		$this->assertSame( $before, $this->checksum() );
	}

	public function test_removal_changes_only_reassigned_post_authors() {
		$creator = $this->admin();
		$user    = self::factory()->user->create( array( 'role' => 'editor' ) );
		$link    = $this->marked_link( $user, $creator->ID );
		$post    = self::factory()->post->create( array( 'post_author' => $user ) );
		$before  = $this->checksum();

		$this->assertTrue( ( new UserRemover( $this->repo ) )->remove( $this->repo->find( $link ) ) );

		$after = $this->checksum();
		foreach ( $before[0] as $i => $row ) {
			if ( (int) $row['ID'] === $post ) {
				$before[0][ $i ]['post_author'] = (string) $creator->ID;
			}
		}
		$this->assertEquals( $before, $after );
	}
}
