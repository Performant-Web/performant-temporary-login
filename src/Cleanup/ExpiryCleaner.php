<?php
/**
 * The hourly cleanup: expire ended links and remove their users.
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Cleanup;

use Performant\TemporaryLogin\Lifecycle\Lifecycle;
use Performant\TemporaryLogin\Links\LinkRepository;
use Performant\TemporaryLogin\Log\UseLog;

/**
 * SPEC §8 F3, §6.4, §10. Access already ends without cron (SessionEnforcer); this only removes users.
 */
final class ExpiryCleaner {

	public const BATCH_SIZE = 50;
	public const TIME_LIMIT = 20;

	/**
	 * Returns the time in seconds, as a float.
	 *
	 * @var callable
	 */
	private $clock;

	/**
	 * Constructor.
	 *
	 * @param LinkRepository $links   Link rows.
	 * @param UserRemover    $remover Removes the temporary user.
	 * @param callable|null  $clock   Returns seconds as a float; defaults to microtime( true ).
	 */
	public function __construct(
		private LinkRepository $links,
		private UserRemover $remover,
		?callable $clock = null
	) {
		$this->clock = $clock ?? static fn(): float => microtime( true );
	}

	/**
	 * Hook the cleanup to the hourly event.
	 */
	public static function register(): void {
		add_action(
			Lifecycle::CRON_HOOK,
			static function (): void {
				$links = new LinkRepository();
				( new self( $links, new UserRemover( $links ) ) )->run();
			}
		);
	}

	/**
	 * Handle up to 50 links, stopping before the next one once 20 seconds have passed, then prune the log.
	 *
	 * @param int|null $now UTC unix time; defaults to the current time.
	 * @return int Number of links handled.
	 */
	public function run( ?int $now = null ): int {
		$now     = $now ?? time();
		$started = ( $this->clock )();
		$handled = 0;

		foreach ( $this->links->due_for_cleanup( $now, self::BATCH_SIZE ) as $link ) {
			if ( $handled > 0 && ( $this->clock )() - $started >= self::TIME_LIMIT ) {
				break;
			}
			if ( in_array( $link->state, array( LinkRepository::STATE_ACTIVE, LinkRepository::STATE_USED ), true ) ) {
				$this->links->set_state( $link->id, LinkRepository::STATE_EXPIRED );
				UseLog::write( UseLog::EXPIRE, $link->id, $link->creator_id, false );
				// Read again: UserRemover writes back the state of the link it is given.
				$link = $this->links->find( $link->id ) ?? $link;
			}
			$this->remover->remove( $link );
			++$handled;
		}
		UseLog::prune( $now );
		return $handled;
	}
}
