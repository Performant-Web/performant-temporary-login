<?php
/**
 * The list of links.
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Admin;

use Performant\TemporaryLogin\Links\Link;
use Performant\TemporaryLogin\Links\LinkRepository;
use WP_List_Table;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Every link, newest first, 20 to a page. Never shows a token.
 */
final class LinksTable extends WP_List_Table {

	private const PER_PAGE = 20;

	/**
	 * Repository.
	 *
	 * @var LinkRepository
	 */
	private LinkRepository $repo;

	/**
	 * Display names for this page, by user id (one query).
	 *
	 * @var array<int,string>
	 */
	private array $names = array();

	/**
	 * Constructor.
	 *
	 * @param LinkRepository|null $repo Repository.
	 */
	public function __construct( ?LinkRepository $repo = null ) {
		parent::__construct(
			array(
				'singular' => 'link',
				'plural'   => 'links',
				'ajax'     => false,
			)
		);
		$this->repo = $repo ?? new LinkRepository();
	}

	/**
	 * Columns.
	 *
	 * @return array<string,string>
	 */
	public function get_columns() {
		return array(
			'name'    => __( 'Name', 'performant-temporary-login' ),
			'role'    => __( 'Role', 'performant-temporary-login' ),
			'creator' => __( 'Created by', 'performant-temporary-login' ),
			'created' => __( 'Created', 'performant-temporary-login' ),
			'expires' => __( 'Expires', 'performant-temporary-login' ),
			'uses'    => __( 'Uses', 'performant-temporary-login' ),
			'last'    => __( 'Last use', 'performant-temporary-login' ),
			'state'   => __( 'State', 'performant-temporary-login' ),
		);
	}

	/**
	 * Load one page.
	 */
	public function prepare_items(): void {
		$this->_column_headers = array( $this->get_columns(), array(), array() );
		$paged                 = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$this->items           = $this->repo->page( self::PER_PAGE, $paged );
		$total                 = $this->repo->count();
		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => self::PER_PAGE,
				'total_pages' => (int) ceil( $total / self::PER_PAGE ),
			)
		);

		$ids = array();
		foreach ( $this->items as $link ) {
			$ids[] = $link->user_id;
			$ids[] = $link->creator_id;
		}
		foreach ( get_users(
			array(
				'include' => array_unique( $ids ),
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
		esc_html_e( 'No temporary links yet. Create one above.', 'performant-temporary-login' );
	}

	/**
	 * Render one cell.
	 *
	 * @param Link   $item        Link.
	 * @param string $column_name Column.
	 */
	protected function column_default( $item, $column_name ): string {
		switch ( $column_name ) {
			case 'name':
				return esc_html( $this->names[ $item->user_id ] ?? __( 'User removed', 'performant-temporary-login' ) );
			case 'role':
				$names = wp_roles()->role_names;
				return esc_html( translate_user_role( $names[ $item->role ] ?? $item->role ) );
			case 'creator':
				return esc_html( $this->names[ $item->creator_id ] ?? __( 'Deleted user', 'performant-temporary-login' ) );
			case 'created':
				return esc_html( $this->date( $item->created_at ) );
			case 'expires':
				return esc_html( $this->date( $item->expires_at ) );
			case 'uses':
				if ( 1 === $item->uses_allowed ) {
					/* translators: %d: uses made */
					return esc_html( sprintf( __( '%d of 1', 'performant-temporary-login' ), $item->uses_made ) );
				}
				/* translators: %d: uses made */
				return esc_html( sprintf( __( '%d, until expiry', 'performant-temporary-login' ), $item->uses_made ) );
			case 'last':
				return esc_html( $item->last_used_at > 0 ? $this->date( $item->last_used_at ) : __( 'Never', 'performant-temporary-login' ) );
			case 'state':
				return esc_html( self::state_label( $item ) ) . $this->revoke_form( $item );
		}
		return '';
	}

	/**
	 * A Revoke button for a live link (active or used, not expired); empty otherwise.
	 *
	 * @param Link $link Link.
	 */
	private function revoke_form( Link $link ): string {
		$live = in_array( $link->state, array( LinkRepository::STATE_ACTIVE, LinkRepository::STATE_USED ), true ) && $link->expires_at > time();
		if ( ! $live ) {
			return '';
		}
		$action = RevokeHandler::ACTION;
		return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline;margin-left:.5em">'
			. wp_nonce_field( $action . '_' . $link->id, '_wpnonce', true, false )
			. '<input type="hidden" name="action" value="' . esc_attr( $action ) . '">'
			. '<input type="hidden" name="link_id" value="' . esc_attr( (string) $link->id ) . '">'
			. '<button type="submit" class="button-link">' . esc_html__( 'Revoke', 'performant-temporary-login' ) . '</button></form>';
	}

	/**
	 * Date in the site's timezone.
	 *
	 * @param int $time UTC unix time.
	 */
	private function date( int $time ): string {
		return (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time );
	}

	/**
	 * State label; an active row past its expiry is Expired. Shared with the WP-CLI list.
	 *
	 * @param Link $link Link.
	 */
	public static function state_label( Link $link ): string {
		if ( LinkRepository::STATE_ACTIVE === $link->state && $link->expires_at <= time() ) {
			return __( 'Expired', 'performant-temporary-login' );
		}
		if ( '' !== $link->removal_note && in_array( $link->state, array( LinkRepository::STATE_EXPIRED, LinkRepository::STATE_REVOKED ), true ) ) {
			$label = LinkRepository::STATE_EXPIRED === $link->state
				/* translators: %s: why the user could not be removed */
				? __( 'Expired, user not removed: %s', 'performant-temporary-login' )
				/* translators: %s: why the user could not be removed */
				: __( 'Revoked, user not removed: %s', 'performant-temporary-login' );
			return sprintf( $label, $link->removal_note );
		}
		return match ( $link->state ) {
			LinkRepository::STATE_ACTIVE  => __( 'Active', 'performant-temporary-login' ),
			LinkRepository::STATE_USED    => __( 'Used', 'performant-temporary-login' ),
			LinkRepository::STATE_EXPIRED => __( 'Expired', 'performant-temporary-login' ),
			default                       => __( 'Revoked', 'performant-temporary-login' ),
		};
	}
}
