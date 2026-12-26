<?php
/**
 * Reading and writing link rows.
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Links;

use Performant\TemporaryLogin\Lifecycle\Schema;

// The links table is custom: there is no WordPress API for it, and the spend update must never be cached.
// phpcs:disable WordPress.DB.DirectDatabaseQuery

/**
 * The only place that queries the links table. Every query goes through $wpdb->prepare() (SPEC §13).
 * With the table missing, reads give null, [] or 0 and writes give false or 0, without logging a database error.
 */
final class LinkRepository {

	public const USER_META = 'perftl_link_id';

	public const STATE_ACTIVE  = 'active';
	public const STATE_USED    = 'used';
	public const STATE_EXPIRED = 'expired';
	public const STATE_REVOKED = 'revoked';

	/**
	 * Insert a new active link.
	 *
	 * @param array<string,mixed> $fields user_id, creator_id, role, token_hash, created_at, expires_at, uses_allowed, redirect_path.
	 * @return int New id, or 0 on failure.
	 */
	public function insert( array $fields ): int {
		global $wpdb;
		$row = array(
			'user_id'       => (int) ( $fields['user_id'] ?? 0 ),
			'creator_id'    => (int) ( $fields['creator_id'] ?? 0 ),
			'role'          => (string) ( $fields['role'] ?? '' ),
			'token_hash'    => (string) ( $fields['token_hash'] ?? '' ),
			'created_at'    => (int) ( $fields['created_at'] ?? 0 ),
			'expires_at'    => (int) ( $fields['expires_at'] ?? 0 ),
			'last_used_at'  => 0,
			'uses_allowed'  => (int) ( $fields['uses_allowed'] ?? 1 ),
			'uses_made'     => 0,
			'redirect_path' => (string) ( $fields['redirect_path'] ?? '' ),
			'state'         => self::STATE_ACTIVE,
			'removal_note'  => '',
		);

		$previous = $wpdb->suppress_errors( true );
		$done     = $wpdb->insert( $this->table(), $row, array( '%d', '%d', '%s', '%s', '%d', '%d', '%d', '%d', '%d', '%s', '%s', '%s' ) );
		$wpdb->suppress_errors( $previous );

		return $done ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Store the token hash once the id is known.
	 *
	 * @param int    $id   Link id.
	 * @param string $hash Token hash.
	 * @return bool
	 */
	public function set_token_hash( int $id, string $hash ): bool {
		return $this->update_one( 'UPDATE %i SET token_hash = %s WHERE id = %d', array( $hash, $id ), false );
	}

	/**
	 * Find a link by id.
	 *
	 * @param int $id Link id.
	 * @return Link|null
	 */
	public function find( int $id ): ?Link {
		return $this->one( 'SELECT * FROM %i WHERE id = %d', array( $id ) );
	}

	/**
	 * Find the link of a temporary user.
	 *
	 * @param int $user_id User id.
	 * @return Link|null
	 */
	public function find_by_user( int $user_id ): ?Link {
		return $this->one( 'SELECT * FROM %i WHERE user_id = %d ORDER BY id DESC LIMIT 1', array( $user_id ) );
	}

	/**
	 * Use the link once, atomically: true only when this call changed a row.
	 *
	 * `state` is assigned first because MySQL evaluates single-table SET assignments left to right.
	 *
	 * @param int $id  Link id.
	 * @param int $now UTC unix time.
	 * @return bool
	 */
	public function spend( int $id, int $now ): bool {
		return $this->update_one(
			"UPDATE %i SET state = IF( uses_allowed <> 0 AND uses_made + 1 >= uses_allowed, 'used', state ),
				uses_made = uses_made + 1, last_used_at = %d
				WHERE id = %d AND state = 'active' AND expires_at > %d AND ( uses_allowed = 0 OR uses_made < uses_allowed )",
			array( $now, $id, $now )
		);
	}

	/**
	 * Set a link's state and removal note.
	 *
	 * @param int    $id    Link id.
	 * @param string $state One of the STATE_* values.
	 * @param string $note  Removal note.
	 * @return bool
	 */
	public function set_state( int $id, string $state, string $note = '' ): bool {
		return $this->update_one( 'UPDATE %i SET state = %s, removal_note = %s WHERE id = %d', array( $state, $note, $id ), false );
	}

	/**
	 * One page of links, newest first.
	 *
	 * @param int $per_page Rows per page.
	 * @param int $page     Page number from 1.
	 * @return Link[]
	 */
	public function page( int $per_page, int $page ): array {
		global $wpdb;
		$per_page = max( 1, $per_page );
		$offset   = ( max( 1, $page ) - 1 ) * $per_page;

		$previous = $wpdb->suppress_errors( true );
		$rows     = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT %d OFFSET %d', $this->table(), $per_page, $offset ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->suppress_errors( $previous );

		$links = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( $row instanceof \stdClass ) {
				$links[] = Link::from_row( $row );
			}
		}
		return $links;
	}

	/**
	 * The temporary user id of each given link, by link id (one query). Missing links are absent.
	 *
	 * @param int[] $ids Link ids.
	 * @return array<int,int>
	 */
	public function user_ids_of( array $ids ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( ! $ids ) {
			return array();
		}
		$previous = $wpdb->suppress_errors( true );
		$rows     = $wpdb->get_results( $wpdb->prepare( 'SELECT id, user_id FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( $this->table() ), $ids ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$wpdb->suppress_errors( $previous );
		$map = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$map[ (int) $row->id ] = (int) $row->user_id;
		}
		return $map;
	}

	/**
	 * Number of link rows.
	 *
	 * @return int
	 */
	public function count(): int {
		global $wpdb;
		$previous = $wpdb->suppress_errors( true );
		$count    = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $this->table() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->suppress_errors( $previous );
		return (int) $count;
	}

	/**
	 * Number of links in each state.
	 *
	 * @return array<string,int> State => count; every state is present.
	 */
	public function count_by_state(): array {
		global $wpdb;
		$previous = $wpdb->suppress_errors( true );
		$rows     = $wpdb->get_results( $wpdb->prepare( 'SELECT state, COUNT(*) AS total FROM %i GROUP BY state', $this->table() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->suppress_errors( $previous );
		$counts = array_fill_keys( array( self::STATE_ACTIVE, self::STATE_USED, self::STATE_EXPIRED, self::STATE_REVOKED ), 0 );
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$counts[ (string) $row->state ] = (int) $row->total;
		}
		return $counts;
	}

	/**
	 * Active or used links whose expiry passed before the cutoff: the cleanup is not keeping up.
	 *
	 * @param int $cutoff UTC unix time.
	 * @return int
	 */
	public function overdue_count( int $cutoff ): int {
		global $wpdb;
		$previous = $wpdb->suppress_errors( true );
		$count    = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE state IN ( 'active', 'used' ) AND expires_at < %d", $this->table(), $cutoff ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->suppress_errors( $previous );
		return (int) $count;
	}

	/**
	 * User ids of links that are active or used and not yet expired, oldest link first.
	 *
	 * @param int|null $now UTC unix time; defaults to the current time.
	 * @return int[]
	 */
	public function user_ids_of_live_links( ?int $now = null ): array {
		global $wpdb;
		$now      = $now ?? time();
		$previous = $wpdb->suppress_errors( true );
		$ids      = $wpdb->get_col( $wpdb->prepare( "SELECT user_id FROM %i WHERE state IN ( 'active', 'used' ) AND expires_at > %d ORDER BY id ASC", $this->table(), $now ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->suppress_errors( $previous );
		return array_map( 'intval', is_array( $ids ) ? $ids : array() );
	}

	/**
	 * Ids of links that are active or used and not yet expired, oldest first.
	 *
	 * @param int|null $now UTC unix time; defaults to the current time.
	 * @return int[]
	 */
	public function live_ids( ?int $now = null ): array {
		global $wpdb;
		$now      = $now ?? time();
		$previous = $wpdb->suppress_errors( true );
		$ids      = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE state IN ( 'active', 'used' ) AND expires_at > %d ORDER BY id ASC", $this->table(), $now ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->suppress_errors( $previous );
		return array_map( 'intval', is_array( $ids ) ? $ids : array() );
	}

	/**
	 * Links the hourly cleanup should handle: ended live links first, then expired or revoked links whose user is still there.
	 *
	 * @param int $now   UTC unix time.
	 * @param int $limit Most links to return.
	 * @return Link[]
	 */
	public function due_for_cleanup( int $now, int $limit ): array {
		global $wpdb;
		$previous = $wpdb->suppress_errors( true );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the condition is itself prepared.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE ( state IN ( 'active', 'used' ) AND expires_at <= %d )
					OR ( {$this->left_behind_sql()} )
					ORDER BY ( state IN ( 'expired', 'revoked' ) ) ASC, expires_at ASC, id ASC LIMIT %d",
				$this->table(),
				$now,
				max( 1, $limit )
			)
		); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->suppress_errors( $previous );
		return $this->links_from( $rows );
	}

	/**
	 * Expired or revoked links whose temporary user is still here, earliest expiry first: what Site Health reports.
	 *
	 * @param int $limit Most links to return.
	 * @return Link[]
	 */
	public function left_behind( int $limit ): array {
		global $wpdb;
		$previous = $wpdb->suppress_errors( true );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the condition is itself prepared.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE {$this->left_behind_sql()} ORDER BY expires_at ASC, id ASC LIMIT %d", $this->table(), max( 1, $limit ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->suppress_errors( $previous );
		return $this->links_from( $rows );
	}

	/**
	 * How many links left_behind() would list.
	 *
	 * @return int
	 */
	public function left_behind_count(): int {
		global $wpdb;
		$previous = $wpdb->suppress_errors( true );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the condition is itself prepared.
		$count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE {$this->left_behind_sql()}", $this->table() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->suppress_errors( $previous );
		return (int) $count;
	}

	/**
	 * The condition shared by the cleanup's retry and Site Health, so the two cannot drift: an expired or revoked link whose user is still here.
	 * On multisite a user kept by another site is done for this one: still here means a capabilities row on this site.
	 *
	 * @return string Prepared SQL condition on the links table.
	 */
	private function left_behind_sql(): string {
		global $wpdb;
		$here = is_multisite()
			? $wpdb->prepare( 'SELECT user_id FROM %i WHERE meta_key = %s', $wpdb->usermeta, $wpdb->get_blog_prefix() . 'capabilities' )
			: $wpdb->prepare( 'SELECT ID FROM %i', $wpdb->users );
		return "state IN ( 'expired', 'revoked' ) AND user_id IN ( {$here} )";
	}

	/**
	 * Build links from query rows, skipping anything that is not a row.
	 *
	 * @param mixed $rows Rows from get_results(), or null.
	 * @return Link[]
	 */
	private function links_from( mixed $rows ): array {
		$links = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( $row instanceof \stdClass ) {
				$links[] = Link::from_row( $row );
			}
		}
		return $links;
	}

	/**
	 * The links table name for the current site.
	 *
	 * @return string
	 */
	private function table(): string {
		return Schema::current_tables()['links'];
	}

	/**
	 * Run a prepared SELECT for one row.
	 *
	 * @param string            $sql  Query with %i for the table first.
	 * @param array<int|string> $args Remaining placeholders.
	 * @return Link|null
	 */
	private function one( string $sql, array $args ): ?Link {
		global $wpdb;
		$previous = $wpdb->suppress_errors( true );
		$row      = $wpdb->get_row( $wpdb->prepare( $sql, $this->table(), ...$args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->suppress_errors( $previous );
		return $row instanceof \stdClass ? Link::from_row( $row ) : null;
	}

	/**
	 * Run a prepared UPDATE and report whether it worked.
	 *
	 * @param string            $sql  Query with %i for the table first.
	 * @param array<int|string> $args Remaining placeholders.
	 * @param bool              $must_change Whether a row has to change; false accepts a match that changed nothing.
	 * @return bool
	 */
	private function update_one( string $sql, array $args, bool $must_change = true ): bool {
		global $wpdb;
		$previous = $wpdb->suppress_errors( true );
		$result   = $wpdb->query( $wpdb->prepare( $sql, $this->table(), ...$args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->suppress_errors( $previous );
		return false !== $result && ( ! $must_change || 1 === (int) $wpdb->rows_affected );
	}
}
