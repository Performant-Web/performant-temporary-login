<?php
/**
 * The log, newest first.
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Admin;

use Performant\TemporaryLogin\Links\LinkRepository;
use Performant\TemporaryLogin\Log\UseLog;
use WP_List_Table;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Log rows, 50 to a page. Never shows a token.
 */
final class LogTable extends WP_List_Table {

	private const PER_PAGE = 50;

	/**
	 * Display names for this page, by user id (one query).
	 *
	 * @var array<int,string>
	 */
	private array $names = array();

	/**
	 * Temporary user id by link id for this page.
	 *
	 * @var array<int,int>
	 */
	private array $link_users = array();

	/**
	 * Constructor.
	 */
	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'entry',
				'plural'   => 'entries',
				'ajax'     => false,
			)
		);
	}

	/**
	 * Columns.
	 *
	 * @return array<string,string>
	 */
	public function get_columns() {
		return array(
			'time'    => __( 'Time', 'performant-temporary-login' ),
			'event'   => __( 'Event', 'performant-temporary-login' ),
			'link'    => __( 'Link', 'performant-temporary-login' ),
			'creator' => __( 'By', 'performant-temporary-login' ),
			'address' => __( 'Address', 'performant-temporary-login' ),
		);
	}

	/**
	 * Load one page.
	 */
	public function prepare_items(): void {
		$this->_column_headers = array( $this->get_columns(), array(), array() );
		$paged                 = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$this->items           = UseLog::page( self::PER_PAGE, $paged );
		$total                 = UseLog::count();
		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => self::PER_PAGE,
				'total_pages' => (int) ceil( $total / self::PER_PAGE ),
			)
		);

		$this->link_users = ( new LinkRepository() )->user_ids_of( array_map( fn( $row ) => (int) $row->link_id, $this->items ) );
		$ids              = array_merge( array_values( $this->link_users ), array_map( fn( $row ) => (int) $row->creator_id, $this->items ) );
		$ids              = array_values( array_filter( array_unique( $ids ) ) );
		if ( ! $ids ) {
			return;
		}
		foreach ( get_users(
			array(
				'include' => $ids,
				'fields'  => array( 'ID', 'display_name' ),
			)
		) as $user ) {
			$this->names[ (int) $user->ID ] = (string) $user->display_name;
		}
	}

	/**
	 * Empty state.
	 */
	public function no_items(): void {
		esc_html_e( 'Nothing logged yet.', 'performant-temporary-login' );
	}

	/**
	 * Render one cell.
	 *
	 * @param \stdClass $item        Log row.
	 * @param string    $column_name Column.
	 */
	protected function column_default( $item, $column_name ): string {
		switch ( $column_name ) {
			case 'time':
				return esc_html( (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $item->logged_at ) );
			case 'event':
				return esc_html( $this->event( (string) $item->event ) );
			case 'link':
				return esc_html( $this->link( (int) $item->link_id ) );
			case 'creator':
				$id = (int) $item->creator_id;
				return esc_html( 0 === $id ? '—' : ( $this->names[ $id ] ?? __( 'Deleted user', 'performant-temporary-login' ) ) );
			case 'address':
				return esc_html( '' === (string) $item->address ? '—' : (string) $item->address );
		}
		return '';
	}

	/**
	 * "#id" and the temporary user's name while that user exists.
	 *
	 * @param int $link_id Link id.
	 */
	private function link( int $link_id ): string {
		if ( 0 === $link_id ) {
			return '—';
		}
		$name = $this->names[ $this->link_users[ $link_id ] ?? 0 ] ?? '';
		return '' === $name ? '#' . $link_id : '#' . $link_id . ' ' . $name;
	}

	/**
	 * An event in plain words.
	 *
	 * @param string $event Event code.
	 */
	private function event( string $event ): string {
		return match ( $event ) {
			UseLog::CREATE        => __( 'Link created', 'performant-temporary-login' ),
			UseLog::USE           => __( 'Signed in', 'performant-temporary-login' ),
			UseLog::REFUSE        => __( 'Refused', 'performant-temporary-login' ),
			UseLog::REVOKE        => __( 'Revoked', 'performant-temporary-login' ),
			UseLog::EXPIRE        => __( 'Expired', 'performant-temporary-login' ),
			UseLog::REMOVE        => __( 'User removed', 'performant-temporary-login' ),
			UseLog::REMOVE_FAILED => __( 'User not removed', 'performant-temporary-login' ),
			default               => $event,
		};
	}
}
