<?php
/**
 * The Links list: every cell of every seeded row, compared with what was seeded.
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Tests;

use Performant\TemporaryLogin\Admin\LinksTable;
use Performant\TemporaryLogin\Links\Link;

/**
 * Expected values come from the seed (LinkTestCase::seed_report_links), not from LinksTable.
 */
class LinksTableTest extends LinkTestCase {

	/**
	 * Link id by seed key.
	 *
	 * @var array<string,int>
	 */
	private array $ids = array();

	/**
	 * Time the seed was built around.
	 *
	 * @var int
	 */
	private int $now;

	public function set_up() {
		parent::set_up();
		$this->now = time();
		$this->ids = $this->seed_report_links( $this->now );
	}

	public function tear_down() {
		unset( $_GET['paged'] );
		parent::tear_down();
	}

	private function table(): LinksTable {
		$table = new LinksTable( $this->repo );
		$table->prepare_items();
		return $table;
	}

	private function item( LinksTable $table, int $id ): Link {
		foreach ( $table->items as $item ) {
			if ( (int) $item->id === $id ) {
				return $item;
			}
		}
		$this->fail( "Link $id is not on the list." );
	}

	private function cell( LinksTable $table, Link $link, string $column ): string {
		$method = perftl_accessible( new \ReflectionMethod( $table, 'column_default' ) );
		return (string) $method->invoke( $table, $link, $column );
	}

	/**
	 * What each seeded row must show, key by key (see seed_report_links).
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private function expected(): array {
		$now    = $this->now;
		$day    = DAY_IN_SECONDS;
		$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		$at     = static fn ( int $time ): string => (string) wp_date( $format, $time );
		$made   = $at( $now - HOUR_IN_SECONDS );
		$later  = $at( $now + $day );
		$past   = $at( $now - $day );

		return array(
			'active'       => array(
				'name'    => 'Temp Active',
				'creator' => 'Ada Creator',
				'uses'    => '0 of 1',
				'expires' => $later,
				'last'    => 'Never',
				'state'   => 'Active',
				'live'    => true,
				'created' => $made,
			),
			'used'         => array(
				'name'    => 'Temp Used',
				'creator' => 'Ada Creator',
				'uses'    => '1 of 1',
				'expires' => $later,
				'last'    => $at( $now - 60 ),
				'state'   => 'Used',
				'live'    => true,
				'created' => $made,
			),
			'left_behind'  => array(
				'name'    => 'Temp Left',
				'creator' => 'Ada Creator',
				'uses'    => '0 of 1',
				'expires' => $past,
				'last'    => 'Never',
				'state'   => 'Expired, user not removed: Posts could not be handed over',
				'live'    => false,
				'created' => $made,
			),
			'revoked'      => array(
				'name'    => 'User removed',
				'creator' => 'Ada Creator',
				'uses'    => '0 of 1',
				'expires' => $later,
				'last'    => 'Never',
				'state'   => 'Revoked',
				'live'    => false,
				'created' => $made,
			),
			'until_expiry' => array(
				'name'    => 'Temp Many',
				'creator' => 'Ada Creator',
				'uses'    => '3, until expiry',
				'expires' => $later,
				'last'    => $at( $now - 120 ),
				'state'   => 'Active',
				'live'    => true,
				'created' => $made,
			),
			'never'        => array(
				'name'    => 'Temp Never',
				'creator' => 'Ada Creator',
				'uses'    => '0 of 1',
				'expires' => $later,
				'last'    => 'Never',
				'state'   => 'Active',
				'live'    => true,
				'created' => $made,
			),
			'user_gone'    => array(
				'name'    => 'User removed',
				'creator' => 'Ada Creator',
				'uses'    => '0 of 1',
				'expires' => $past,
				'last'    => 'Never',
				'state'   => 'Expired',
				'live'    => false,
				'created' => $made,
			),
			'creator_gone' => array(
				'name'    => 'Temp Orphan',
				'creator' => 'Deleted user',
				'uses'    => '0 of 1',
				'expires' => $later,
				'last'    => 'Never',
				'state'   => 'Active',
				'live'    => true,
				'created' => $made,
			),
		);
	}

	public function test_every_seeded_row_is_on_the_list() {
		$table = $this->table();
		$this->assertCount( count( $this->ids ), $table->items );
	}

	public function test_every_cell_matches_the_seed() {
		$table = $this->table();
		foreach ( $this->expected() as $key => $want ) {
			$link = $this->item( $table, $this->ids[ $key ] );

			$this->assertSame( $want['name'], $this->cell( $table, $link, 'name' ), "$key: name" );
			$this->assertSame( 'Editor', $this->cell( $table, $link, 'role' ), "$key: role" );
			$this->assertSame( $want['creator'], $this->cell( $table, $link, 'creator' ), "$key: creator" );
			$this->assertSame( $want['created'], $this->cell( $table, $link, 'created' ), "$key: created" );
			$this->assertSame( $want['expires'], $this->cell( $table, $link, 'expires' ), "$key: expires" );
			$this->assertSame( $want['uses'], $this->cell( $table, $link, 'uses' ), "$key: uses" );
			$this->assertSame( $want['last'], $this->cell( $table, $link, 'last' ), "$key: last use" );
			$this->assertStringStartsWith( $want['state'], $this->cell( $table, $link, 'state' ), "$key: state" );
		}
	}

	public function test_only_live_links_offer_revoke() {
		$table = $this->table();
		foreach ( $this->expected() as $key => $want ) {
			$id    = $this->ids[ $key ];
			$state = $this->cell( $table, $this->item( $table, $id ), 'state' );
			$form  = 'name="link_id" value="' . $id . '"';
			if ( $want['live'] ) {
				$this->assertStringContainsString( $form, $state, "$key should offer Revoke" );
			} else {
				$this->assertStringNotContainsString( '<form', $state, "$key should not offer Revoke" );
			}
		}
	}
}
