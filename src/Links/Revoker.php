<?php
/**
 * Ends one link, or every live link, at once.
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Links;

use Performant\TemporaryLogin\Cleanup\UserRemover;
use Performant\TemporaryLogin\Log\UseLog;
use WP_Error;

/**
 * SPEC §8 F4, §6.2, §7. Permission checks belong to the caller (admin handler, WP-CLI).
 */
final class Revoker {

	/**
	 * Constructor.
	 *
	 * @param LinkRepository $links   Link rows.
	 * @param UserRemover    $remover Removes the temporary user.
	 */
	public function __construct(
		private LinkRepository $links,
		private UserRemover $remover
	) {}

	/**
	 * Revoke one live link and remove its user.
	 *
	 * The link is marked revoked before the user is removed, so a removal failure leaves
	 * the link revoked with the note on the row. The link is read again after the state
	 * change because UserRemover writes back the state of the link it was given.
	 *
	 * @param int $link_id Link id.
	 * @return true|WP_Error True when revoked (even if the user could not be removed); perftl_no_link, perftl_not_live or perftl_revoke_failed.
	 */
	public function revoke( int $link_id ): bool|WP_Error {
		$link = $this->links->find( $link_id );
		if ( null === $link ) {
			return new WP_Error( 'perftl_no_link', __( 'There is no such link.', 'performant-temporary-login' ) );
		}
		if ( ! $this->is_live( $link ) ) {
			return new WP_Error( 'perftl_not_live', __( 'This link is not live.', 'performant-temporary-login' ) );
		}
		if ( ! $this->links->set_state( $link->id, LinkRepository::STATE_REVOKED ) ) {
			return new WP_Error( 'perftl_revoke_failed', __( 'The link could not be revoked.', 'performant-temporary-login' ) );
		}

		UseLog::write( UseLog::REVOKE, $link->id, $link->creator_id, UseLog::is_web_request() );

		$revoked = $this->links->find( $link->id );
		if ( null !== $revoked ) {
			$this->remover->remove( $revoked );
		}
		return true;
	}

	/**
	 * Revoke every live link, oldest first.
	 *
	 * @return int How many links were revoked.
	 */
	public function revoke_all(): int {
		$count = 0;
		foreach ( $this->links->live_ids() as $link_id ) {
			if ( true === $this->revoke( $link_id ) ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Active or used, and not yet expired: the same rule as LinkRepository::live_ids().
	 *
	 * @param Link $link The link.
	 * @return bool
	 */
	private function is_live( Link $link ): bool {
		return in_array( $link->state, array( LinkRepository::STATE_ACTIVE, LinkRepository::STATE_USED ), true ) && $link->expires_at > time();
	}
}
