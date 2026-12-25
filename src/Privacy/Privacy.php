<?php
/**
 * Personal-data exporter, eraser and suggested policy text for the log (SPEC §7, §13, CORE C13).
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Privacy;

use Performant\TemporaryLogin\Lifecycle\Schema;
use Performant\TemporaryLogin\Log\UseLog;

/**
 * Matches log rows by creator: the email's user is the creator. A helper who used a link has no
 * account here, so their address can't be found by email; retention is the control (SPEC §13).
 */
final class Privacy {

	private const KEY      = 'performant-temporary-login';
	private const PER_PAGE = 500;

	/**
	 * Hook the exporter, the eraser and the policy text.
	 */
	public static function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( self::class, 'add_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( self::class, 'add_eraser' ) );
		add_action( 'admin_init', array( self::class, 'add_policy_content' ) );
	}

	/**
	 * Register the exporter.
	 *
	 * @param mixed $exporters Exporters.
	 * @return array<string,mixed>
	 */
	public static function add_exporter( $exporters ): array {
		$exporters              = is_array( $exporters ) ? $exporters : array();
		$exporters[ self::KEY ] = array(
			'exporter_friendly_name' => __( 'Temporary Login log', 'performant-temporary-login' ),
			'callback'               => array( self::class, 'export' ),
		);
		return $exporters;
	}

	/**
	 * Register the eraser.
	 *
	 * @param mixed $erasers Erasers.
	 * @return array<string,mixed>
	 */
	public static function add_eraser( $erasers ): array {
		$erasers              = is_array( $erasers ) ? $erasers : array();
		$erasers[ self::KEY ] = array(
			'eraser_friendly_name' => __( 'Temporary Login log', 'performant-temporary-login' ),
			'callback'             => array( self::class, 'erase' ),
		);
		return $erasers;
	}

	// Our own table, read and changed as it is now: caching would be wrong.
	// phpcs:disable WordPress.DB.DirectDatabaseQuery
	/**
	 * One page of the email's user's log rows, oldest first.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page from 1.
	 * @return array{data: array<int,array<string,mixed>>, done: bool}
	 */
	public static function export( $email, $page = 1 ): array {
		global $wpdb;
		$user = get_user_by( 'email', (string) $email );
		if ( ! $user ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}
		$offset     = ( max( 1, (int) $page ) - 1 ) * self::PER_PAGE;
		$suppressed = $wpdb->suppress_errors( true );
		$rows       = $wpdb->get_results( $wpdb->prepare( 'SELECT id, logged_at, event, link_id, address FROM %i WHERE creator_id = %d ORDER BY id ASC LIMIT %d OFFSET %d', Schema::current_tables()['log'], $user->ID, self::PER_PAGE, $offset ) );
		$wpdb->suppress_errors( $suppressed );
		$rows = is_array( $rows ) ? $rows : array();
		return array(
			'data' => array_map( array( self::class, 'item' ), $rows ),
			'done' => count( $rows ) < self::PER_PAGE,
		);
	}

	/**
	 * Blank the address on up to 500 of the email's user's rows; the rows stay until retention ends them.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page from 1 (each call takes the next rows that still have an address).
	 * @return array{items_removed: bool, items_retained: bool, messages: string[], done: bool}
	 */
	public static function erase( $email, $page = 1 ): array {
		global $wpdb;
		unset( $page );
		$user = get_user_by( 'email', (string) $email );
		if ( ! $user ) {
			return array(
				'items_removed'  => false,
				'items_retained' => false,
				'messages'       => array(),
				'done'           => true,
			);
		}
		$suppressed = $wpdb->suppress_errors( true );
		$blanked    = (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET address = '' WHERE creator_id = %d AND address <> '' ORDER BY id ASC LIMIT %d", Schema::current_tables()['log'], $user->ID, self::PER_PAGE ) );
		$wpdb->suppress_errors( $suppressed );
		return array(
			'items_removed'  => $blanked > 0,
			'items_retained' => true,
			'messages'       => array( __( 'Temporary Login keeps its event rows, without the address, until 30 days after each link ends.', 'performant-temporary-login' ) ),
			'done'           => $blanked < self::PER_PAGE,
		);
	}
	// phpcs:enable WordPress.DB.DirectDatabaseQuery

	/**
	 * One export item: Time (UTC ISO 8601), Event (the Log tab's words), Link, Address.
	 *
	 * @param \stdClass $row Log row.
	 * @return array<string,mixed>
	 */
	private static function item( $row ): array {
		return array(
			'group_id'    => 'perftl-log',
			'group_label' => __( 'Temporary Login log', 'performant-temporary-login' ),
			'item_id'     => 'perftl-log-' . (int) $row->id,
			'data'        => array(
				array(
					'name'  => __( 'Time', 'performant-temporary-login' ),
					'value' => gmdate( 'c', (int) $row->logged_at ),
				),
				array(
					'name'  => __( 'Event', 'performant-temporary-login' ),
					'value' => UseLog::label( (string) $row->event ),
				),
				array(
					'name'  => __( 'Link', 'performant-temporary-login' ),
					'value' => '#' . (int) $row->link_id,
				),
				array(
					'name'  => __( 'Address', 'performant-temporary-login' ),
					'value' => (string) $row->address,
				),
			),
		);
	}

	/**
	 * Suggest policy text on Settings → Privacy.
	 */
	public static function add_policy_content(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		wp_add_privacy_policy_content( 'Performant Temporary Login', wp_kses_post( wpautop( self::policy_text(), false ) ) );
	}

	/**
	 * What is stored, for how long, and what is not.
	 */
	private static function policy_text(): string {
		return implode(
			"\n\n",
			array(
				__( 'When someone creates, uses or revokes a temporary login link, this site records the time, what happened and the IP address of the person who did it. A temporary user also has a display name, which the person who made the link typed.', 'performant-temporary-login' ),
				__( 'These records are kept until 30 days after the link ends, and at most 5,000 of them; the oldest are deleted first. Nothing is sent off this site.', 'performant-temporary-login' ),
				__( 'A personal-data export or erasure request finds the records of the site user who made the links. The address of someone who used a link has no account here, so it cannot be found by email; it is deleted when the 30 days end.', 'performant-temporary-login' ),
			)
		);
	}
}
