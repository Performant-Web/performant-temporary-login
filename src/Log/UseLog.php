<?php
/**
 * Writes one row to the log for each event (SPEC §6.8, §9 Data).
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Log;

use Performant\TemporaryLogin\Lifecycle\Schema;
use Performant\TemporaryLogin\Links\LinkRepository;

/**
 * A row holds the event, the link id, the creator id and the address. Never the token, the secret,
 * the URL or the user's name (SPEC §6.3).
 */
final class UseLog {

	public const CREATE        = 'create';
	public const USE           = 'use';
	public const REFUSE        = 'refuse';
	public const REVOKE        = 'revoke';
	public const EXPIRE        = 'expire';
	public const REMOVE        = 'remove';
	public const REMOVE_FAILED = 'remove_failed';

	// SPEC §7, §9: fixed, no setting raises them.
	public const RETENTION_DAYS = 30;
	public const MAX_ROWS       = 5000;

	// Our own table. Pruning must read the rows as they are now, so caching would be wrong.
	// phpcs:disable WordPress.DB.DirectDatabaseQuery
	/**
	 * Delete rows for links that ended more than 30 days ago and refusals older than 30 days, then
	 * the oldest rows while more than 5,000 remain (SPEC §8 F5).
	 *
	 * @param int $now UTC unix time.
	 * @return int Rows deleted.
	 */
	public static function prune( int $now ): int {
		global $wpdb;
		$suppressed = $wpdb->suppress_errors( true );
		$deleted    = self::prune_ended( $now ) + self::prune_over_cap();
		$wpdb->suppress_errors( $suppressed );
		return $deleted;
	}

	/**
	 * Delete unknown-link refusals past retention, and every row of each link that has ended.
	 *
	 * @param int $now UTC unix time.
	 * @return int Rows deleted.
	 */
	private static function prune_ended( int $now ): int {
		global $wpdb;
		$log     = Schema::current_tables()['log'];
		$cutoff  = $now - self::RETENTION_DAYS * DAY_IN_SECONDS;
		$deleted = (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE link_id = 0 AND logged_at < %d', $log, $cutoff ) );
		foreach ( self::ended_link_ids( $now, $cutoff ) as $link_id ) {
			$deleted += (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE link_id = %d', $log, $link_id ) );
		}
		return $deleted;
	}

	/**
	 * Link ids whose newest row is older than the cutoff and that are not live.
	 *
	 * @param int $now    UTC unix time.
	 * @param int $cutoff Rows logged before this are past retention.
	 * @return int[]
	 */
	private static function ended_link_ids( int $now, int $cutoff ): array {
		global $wpdb;
		$log   = Schema::current_tables()['log'];
		$stale = $wpdb->get_col( $wpdb->prepare( 'SELECT link_id FROM %i WHERE link_id > 0 GROUP BY link_id HAVING MAX(logged_at) < %d', $log, $cutoff ) );
		return array_values(
			array_filter(
				array_map( 'intval', $stale ),
				fn( int $link_id ): bool => ! self::is_live( $link_id, $now )
			)
		);
	}

	/**
	 * A link is live when its row is still active or used and its expiry is in the future. A missing row is not live.
	 *
	 * @param int $link_id Link id.
	 * @param int $now     UTC unix time.
	 */
	private static function is_live( int $link_id, int $now ): bool {
		global $wpdb;
		$links = Schema::current_tables()['links'];
		return null !== $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE id = %d AND state IN (%s, %s) AND expires_at > %d',
				$links,
				$link_id,
				LinkRepository::STATE_ACTIVE,
				LinkRepository::STATE_USED,
				$now
			)
		);
	}

	/**
	 * Delete the oldest rows, by time then id, while more than MAX_ROWS remain.
	 *
	 * @return int Rows deleted.
	 */
	private static function prune_over_cap(): int {
		global $wpdb;
		$log    = Schema::current_tables()['log'];
		$total  = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $log ) );
		$excess = $total - self::MAX_ROWS;
		if ( $excess <= 0 ) {
			return 0;
		}
		return (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i ORDER BY logged_at ASC, id ASC LIMIT %d', $log, $excess ) );
	}

	/**
	 * One page of log rows, newest first (time, then id).
	 *
	 * @param int $per_page Rows per page.
	 * @param int $page     Page number from 1.
	 * @return \stdClass[]
	 */
	public static function page( int $per_page, int $page ): array {
		global $wpdb;
		$per_page = max( 1, $per_page );
		$offset   = ( max( 1, $page ) - 1 ) * $per_page;
		$previous = $wpdb->suppress_errors( true );
		$rows     = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY logged_at DESC, id DESC LIMIT %d OFFSET %d', Schema::current_tables()['log'], $per_page, $offset ) );
		$wpdb->suppress_errors( $previous );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Number of log rows.
	 */
	public static function count(): int {
		global $wpdb;
		$previous = $wpdb->suppress_errors( true );
		$count    = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Schema::current_tables()['log'] ) );
		$wpdb->suppress_errors( $previous );
		return (int) $count;
	}

	// phpcs:enable WordPress.DB.DirectDatabaseQuery
	/**
	 * Add one row. Quiet when the table is missing: logging never blocks the action being logged.
	 *
	 * @param string $event        One of the constants.
	 * @param int    $link_id      Link id, 0 when unknown.
	 * @param int    $creator_id   The link's creator, 0 when unknown.
	 * @param bool   $with_address Record REMOTE_ADDR (web requests only).
	 */
	public static function write( string $event, int $link_id, int $creator_id, bool $with_address ): void {
		global $wpdb;
		$suppressed = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Our own table.
		$wpdb->insert(
			Schema::current_tables()['log'],
			array(
				'logged_at'  => time(),
				'event'      => $event,
				'link_id'    => max( 0, $link_id ),
				'creator_id' => max( 0, $creator_id ),
				'address'    => $with_address ? self::address() : '',
			),
			array( '%d', '%s', '%d', '%d', '%s' )
		);
		$wpdb->suppress_errors( $suppressed );
	}

	/**
	 * An event in plain words.
	 *
	 * @param string $event Event code.
	 */
	public static function label( string $event ): string {
		return match ( $event ) {
			self::CREATE        => __( 'Link created', 'performant-temporary-login' ),
			self::USE           => __( 'Signed in', 'performant-temporary-login' ),
			self::REFUSE        => __( 'Refused', 'performant-temporary-login' ),
			self::REVOKE        => __( 'Revoked', 'performant-temporary-login' ),
			self::EXPIRE        => __( 'Expired', 'performant-temporary-login' ),
			self::REMOVE        => __( 'User removed', 'performant-temporary-login' ),
			self::REMOVE_FAILED => __( 'User not removed', 'performant-temporary-login' ),
			default             => $event,
		};
	}

	/**
	 * Whether the current request came over the web, so REMOTE_ADDR means something.
	 */
	public static function is_web_request(): bool {
		return ! wp_doing_cron() && ! ( defined( 'WP_CLI' ) && WP_CLI );
	}

	/**
	 * REMOTE_ADDR when it is a valid IP address, else ''.
	 */
	private static function address(): string {
		$remote = isset( $_SERVER['REMOTE_ADDR'] ) && is_string( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return false === filter_var( $remote, FILTER_VALIDATE_IP ) ? '' : $remote;
	}
}
