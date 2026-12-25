<?php
/**
 * A link row as a read-only value.
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Links;

/**
 * One row of the links table. Never holds the token, only its hash (SPEC §6.3).
 */
final class Link {

	/**
	 * Build from a database row.
	 *
	 * @param \stdClass $row Row from the links table.
	 * @return self
	 */
	public static function from_row( \stdClass $row ): self {
		return new self(
			(int) $row->id,
			(int) $row->user_id,
			(int) $row->creator_id,
			(string) $row->role,
			(string) $row->token_hash,
			(int) $row->created_at,
			(int) $row->expires_at,
			(int) $row->last_used_at,
			(int) $row->uses_allowed,
			(int) $row->uses_made,
			(string) $row->redirect_path,
			(string) $row->state,
			(string) $row->removal_note
		);
	}

	/**
	 * Constructor.
	 *
	 * @param int    $id            Row id.
	 * @param int    $user_id       The temporary user.
	 * @param int    $creator_id    The user who made the link.
	 * @param string $role          Role given.
	 * @param string $token_hash    Hash of the token.
	 * @param int    $created_at    UTC unix time.
	 * @param int    $expires_at    UTC unix time.
	 * @param int    $last_used_at  UTC unix time, 0 if never.
	 * @param int    $uses_allowed  0 means unlimited.
	 * @param int    $uses_made     Successful uses.
	 * @param string $redirect_path Path to land on.
	 * @param string $state         One of the LinkRepository::STATE_* values.
	 * @param string $removal_note  Note about the user's removal.
	 */
	public function __construct(
		public int $id,
		public int $user_id,
		public int $creator_id,
		public string $role,
		public string $token_hash,
		public int $created_at,
		public int $expires_at,
		public int $last_used_at,
		public int $uses_allowed,
		public int $uses_made,
		public string $redirect_path,
		public string $state,
		public string $removal_note
	) {}
}
