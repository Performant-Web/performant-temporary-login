<?php
/**
 * WP-CLI: create, list and revoke temporary links.
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Cli;

use Performant\TemporaryLogin\Admin\LinksTable;
use Performant\TemporaryLogin\Cleanup\UserRemover;
use Performant\TemporaryLogin\Links\CreateRequest;
use Performant\TemporaryLogin\Links\LinkFactory;
use Performant\TemporaryLogin\Links\LinkRepository;
use Performant\TemporaryLogin\Links\Revoker;
use Performant\TemporaryLogin\Locale\LocaleChoice;
use WP_Error;

/**
 * SPEC §8 F7. The same rules as the screen: the creator is the global --user. Each command is a thin
 * wrapper over a method that returns data or a WP_Error, so tests run without WP-CLI.
 */
final class Cli {

	private const PER_BATCH = 200;

	/**
	 * Register the command (only called under WP-CLI).
	 */
	public static function register(): void {
		\WP_CLI::add_command( 'performant-temporary-login', self::class );
	}

	/**
	 * Create a temporary login link. The link is printed once and never stored.
	 *
	 * ## OPTIONS
	 *
	 * --name=<name>
	 * : Display name for the temporary user.
	 *
	 * --role=<role>
	 * : Role to give. Must not grant more than your own account has.
	 *
	 * [--expiry=<hours>]
	 * : Hours until the link expires, 1 to 336 (or the PERFTL_MAX_EXPIRY_DAYS maximum). Default 24.
	 *
	 * [--uses=<uses>]
	 * : once, or until-expiry. Default once.
	 *
	 * [--redirect=<path>]
	 * : A path on this site to land on.
	 *
	 * [--locale=<locale>]
	 * : A language installed on this site, such as de_DE, or site-default. Default site-default.
	 *
	 * [--confirm-administrator]
	 * : Required for the administrator role.
	 *
	 * @param string[]             $args  Positional args.
	 * @param array<string,string> $assoc Named args.
	 */
	public function create( array $args, array $assoc ): void {
		unset( $args );
		$result = $this->create_link( $assoc );
		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( $result->get_error_message() );
			return;
		}
		\WP_CLI::line( $result['url'] );
		\WP_CLI::success( sprintf( 'Link #%d created. It is shown once.', $result['link_id'] ) );
	}

	/**
	 * List links, newest first. Never shows a token.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table, csv or json. Default table.
	 *
	 * @param string[]             $args  Positional args.
	 * @param array<string,string> $assoc Named args.
	 */
	public function list( array $args, array $assoc ): void {
		unset( $args );
		$rows = $this->list_rows();
		if ( is_wp_error( $rows ) ) {
			\WP_CLI::error( $rows->get_error_message() );
			return;
		}
		$format = $assoc['format'] ?? 'table';
		\WP_CLI\Utils\format_items( $format, $rows, array( 'id', 'name', 'role', 'state', 'creator', 'expires', 'uses', 'last_used' ) );
	}

	/**
	 * Revoke links by id, or all live links, and remove their users.
	 *
	 * ## OPTIONS
	 *
	 * [<id>...]
	 * : Link ids.
	 *
	 * [--all]
	 * : Revoke every live link.
	 *
	 * @param string[]             $args  Positional args.
	 * @param array<string,string> $assoc Named args.
	 */
	public function revoke( array $args, array $assoc ): void {
		$result = $this->revoke_links( array_map( 'intval', $args ), isset( $assoc['all'] ) );
		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( $result->get_error_message() );
			return;
		}
		foreach ( $result['failed'] as $id => $message ) {
			\WP_CLI::warning( sprintf( 'Link #%d: %s', $id, $message ) );
		}
		if ( array() !== $result['failed'] ) {
			\WP_CLI::error( sprintf( 'Revoked %d link(s); %d failed.', $result['revoked'], count( $result['failed'] ) ) );
			return;
		}
		\WP_CLI::success( sprintf( 'Revoked %d link(s).', $result['revoked'] ) );
	}

	/**
	 * Create a link as the current user.
	 *
	 * @param array<string,string> $assoc Named args.
	 * @return array{link_id:int,user_id:int,url:string}|WP_Error
	 */
	public function create_link( array $assoc ): array|WP_Error {
		$creator = $this->creator();
		if ( is_wp_error( $creator ) ) {
			return $creator;
		}
		$hours = $assoc['expiry'] ?? '24';
		if ( 1 !== preg_match( '/^\d{1,4}$/', $hours ) ) {
			$hours = '0';
		}
		$uses = match ( $assoc['uses'] ?? 'once' ) {
			'once'         => 1,
			'until-expiry' => 0,
			default        => -1,
		};
		$request = new CreateRequest(
			trim( $assoc['name'] ?? '' ),
			sanitize_key( $assoc['role'] ?? '' ),
			(int) $hours * HOUR_IN_SECONDS,
			$uses,
			$assoc['redirect'] ?? '',
			isset( $assoc['confirm-administrator'] ),
			$this->locale_option( $assoc )
		);
		return ( new LinkFactory() )->create( $creator, $request );
	}

	/**
	 * The --locale value, as typed. A bare --locale is true in WP-CLI; it becomes '' so LocaleChoice refuses it.
	 *
	 * @param array<string,string|bool> $assoc Named args.
	 */
	private function locale_option( array $assoc ): string {
		if ( ! isset( $assoc['locale'] ) ) {
			return LocaleChoice::SITE_DEFAULT;
		}
		return is_string( $assoc['locale'] ) ? $assoc['locale'] : '';
	}

	/**
	 * Rows for the list command, newest first. Never a token or hash. Same capability check as revoke.
	 *
	 * @return array<int,array<string,string|int>>|WP_Error
	 */
	public function list_rows(): array|WP_Error {
		$creator = $this->creator();
		if ( is_wp_error( $creator ) ) {
			return $creator;
		}
		$repo = new LinkRepository();
		$rows = array();
		$page = 1;
		do {
			$links = $repo->page( self::PER_BATCH, $page++ );
			foreach ( $links as $link ) {
				$rows[] = array(
					'id'        => $link->id,
					'name'      => $this->display_name( $link->user_id, 'User removed' ),
					'role'      => $link->role,
					'state'     => LinksTable::state_label( $link ),
					'creator'   => $this->display_name( $link->creator_id, 'Deleted user' ),
					'expires'   => gmdate( 'c', $link->expires_at ),
					'uses'      => 1 === $link->uses_allowed ? sprintf( '%d of 1', $link->uses_made ) : sprintf( '%d, until expiry', $link->uses_made ),
					'last_used' => $link->last_used_at > 0 ? gmdate( 'c', $link->last_used_at ) : '',
				);
			}
			$more = count( $links ) === self::PER_BATCH;
		} while ( $more );
		return $rows;
	}

	/**
	 * Revoke by id, or every live link.
	 *
	 * @param int[] $ids Link ids.
	 * @param bool  $all Revoke every live link.
	 * @return array{revoked:int,failed:array<int,string>}|WP_Error
	 */
	public function revoke_links( array $ids, bool $all ): array|WP_Error {
		$creator = $this->creator();
		if ( is_wp_error( $creator ) ) {
			return $creator;
		}
		if ( ( array() !== $ids ) === $all ) {
			return new WP_Error( 'perftl_cli_args', __( 'Give one or more link ids, or --all.', 'performant-temporary-login' ) );
		}
		$links   = new LinkRepository();
		$revoker = new Revoker( $links, new UserRemover( $links ) );
		$ids     = $all ? $links->live_ids() : array_values( array_unique( $ids ) );
		$result  = array(
			'revoked' => 0,
			'failed'  => array(),
		);
		foreach ( $ids as $id ) {
			$done = $revoker->revoke( $id );
			if ( is_wp_error( $done ) ) {
				$result['failed'][ $id ] = $done->get_error_message();
			} else {
				++$result['revoked'];
			}
		}
		return $result;
	}

	/**
	 * The current user (WP-CLI's --user), who must be able to create and promote users.
	 *
	 * @return \WP_User|WP_Error
	 */
	private function creator(): \WP_User|WP_Error {
		$user = wp_get_current_user();
		if ( 0 === $user->ID ) {
			return new WP_Error( 'perftl_cli_user', __( 'Run this with --user=<an administrator>.', 'performant-temporary-login' ) );
		}
		if ( ! user_can( $user, 'create_users' ) || ! user_can( $user, 'promote_users' ) ) {
			return new WP_Error( 'perftl_forbidden', __( 'You are not allowed to manage temporary logins.', 'performant-temporary-login' ) );
		}
		return $user;
	}

	/**
	 * A user's display name, or a fallback when the user is gone.
	 *
	 * @param int    $user_id  User id.
	 * @param string $fallback Text when missing.
	 */
	private function display_name( int $user_id, string $fallback ): string {
		$user = get_userdata( $user_id );
		return $user ? $user->display_name : $fallback;
	}
}
