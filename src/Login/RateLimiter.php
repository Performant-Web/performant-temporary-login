<?php
/**
 * Counts refused sign-in attempts per address and blocks an address after LIMIT in WINDOW (SPEC §8 F2, §13).
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Login;

/**
 * A second line of defence: the secret already has 256 bits. Counters live in transients, keyed by a
 * hash of the address, so no address is stored in clear (SPEC §9 Data, §13).
 */
final class RateLimiter {

	public const LIMIT = 10;

	public const WINDOW = 15 * MINUTE_IN_SECONDS;

	private const KEY_PREFIX = 'perftl_rl_';

	/**
	 * Returns the current unix time. Injected so tests can move the clock.
	 *
	 * @var callable
	 */
	private $now;

	/**
	 * Set the clock.
	 *
	 * @param callable|null $now Returns the current unix time; defaults to `time`.
	 */
	public function __construct( ?callable $now = null ) {
		$this->now = $now ?? 'time';
	}

	/**
	 * The address of the visitor. Only REMOTE_ADDR is read: a forwarded header can be forged by anyone.
	 * A site behind a reverse proxy supplies the real address through `perftl_remote_address`.
	 *
	 * @return string A valid IP address, or '' when there is none.
	 */
	public static function address(): string {
		$remote  = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$address = self::valid_ip( $remote );

		$filtered = apply_filters( 'perftl_remote_address', $address );

		return self::valid_ip( is_string( $filtered ) ? $filtered : '' );
	}

	/**
	 * Whether the address has reached LIMIT refusals in the current window.
	 *
	 * @param string $address The address from address().
	 * @return bool
	 */
	public function is_blocked( string $address ): bool {
		$state = $this->active_window( $address );

		return null !== $state && $state['count'] >= self::LIMIT;
	}

	/**
	 * Seconds until the block ends, for the Retry-After header.
	 *
	 * @param string $address The address from address().
	 * @return int 0 when the address is not blocked.
	 */
	public function retry_after( string $address ): int {
		$state = $this->active_window( $address );

		if ( null === $state || $state['count'] < self::LIMIT ) {
			return 0;
		}

		return $this->window_end( $state ) - $this->time();
	}

	/**
	 * Count one refused attempt. The first refusal of a window starts it; later ones keep its start.
	 *
	 * @param string $address The address from address(); '' is counted like any other.
	 */
	public function record_refusal( string $address ): void {
		$state = $this->active_window( $address ) ?? array(
			'count'   => 0,
			'started' => $this->time(),
		);

		++$state['count'];

		set_transient( $this->key( $address ), $state, $this->window_end( $state ) - $this->time() );
	}

	/**
	 * The stored window if it has not ended yet, otherwise null.
	 *
	 * @param string $address The address.
	 * @return array{count: int, started: int}|null
	 */
	private function active_window( string $address ): ?array {
		$state = get_transient( $this->key( $address ) );

		if ( ! is_array( $state ) || ! isset( $state['count'], $state['started'] ) ) {
			return null;
		}

		$state = array(
			'count'   => (int) $state['count'],
			'started' => (int) $state['started'],
		);

		return $this->time() < $this->window_end( $state ) ? $state : null;
	}

	/**
	 * When the window ends.
	 *
	 * @param array{count: int, started: int} $state The stored window.
	 * @return int Unix time when the window ends.
	 */
	private function window_end( array $state ): int {
		return $state['started'] + self::WINDOW;
	}

	/**
	 * Transient name: a hash of the address, so the name itself does not hold it.
	 *
	 * @param string $address The address.
	 * @return string
	 */
	private function key( string $address ): string {
		return self::KEY_PREFIX . substr( hash( 'sha256', $address ), 0, 32 );
	}

	/**
	 * Current unix time from the injected clock.
	 *
	 * @return int
	 */
	private function time(): int {
		return (int) call_user_func( $this->now );
	}

	/**
	 * Keep a value only when it is an IP address.
	 *
	 * @param string $value A candidate address.
	 * @return string The value when it is a valid IP address, otherwise ''.
	 */
	private static function valid_ip( string $value ): string {
		return false === filter_var( $value, FILTER_VALIDATE_IP ) ? '' : $value;
	}
}
