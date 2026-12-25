<?php
/**
 * Writes one row to the log for each event (SPEC §6.8, §9 Data).
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Log;

use Performant\TemporaryLogin\Lifecycle\Schema;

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
