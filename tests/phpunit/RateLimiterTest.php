<?php
/**
 * RateLimiter: refused sign-in attempts per address (SPEC §8 F2, §12, §13).
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Tests;

use Performant\TemporaryLogin\Login\RateLimiter;
use WP_UnitTestCase;

/**
 * Covers RateLimiter. Each test moves the fake clock forward by hand.
 *
 * Transients expire on real time, so the fake clock starts at the real time: a fake epoch in
 * 1970 would make every stored transient look expired at once.
 */
class RateLimiterTest extends WP_UnitTestCase {

	private const ADDRESS = '203.0.113.5';

	/**
	 * Fake "now", in unix seconds.
	 *
	 * @var int
	 */
	private int $now;

	/**
	 * Limiter under test, reading the fake clock.
	 *
	 * @var RateLimiter
	 */
	private RateLimiter $limiter;

	public function set_up() {
		parent::set_up();
		$this->now     = time();
		$this->limiter = new RateLimiter( fn() => $this->now );
	}

	public function tear_down() {
		unset( $_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_X_FORWARDED_FOR'] );
		remove_all_filters( 'perftl_remote_address' );
		parent::tear_down();
	}

	private function refuse( int $times, string $address = self::ADDRESS ): void {
		for ( $i = 0; $i < $times; $i++ ) {
			$this->limiter->record_refusal( $address );
		}
	}

	public function test_ninth_refusal_does_not_block_and_tenth_does(): void {
		$this->refuse( 9 );
		$this->assertFalse( $this->limiter->is_blocked( self::ADDRESS ) );

		$this->refuse( 1 );
		$this->assertTrue( $this->limiter->is_blocked( self::ADDRESS ) );
	}

	public function test_another_address_is_not_blocked(): void {
		$this->refuse( 10 );
		$this->assertFalse( $this->limiter->is_blocked( '198.51.100.7' ) );
	}

	public function test_block_ends_fifteen_minutes_after_the_first_refusal(): void {
		$this->refuse( 10 );

		$this->now += 899;
		$this->assertTrue( $this->limiter->is_blocked( self::ADDRESS ) );
		$this->assertSame( 1, $this->limiter->retry_after( self::ADDRESS ) );

		$this->now += 1;
		$this->assertFalse( $this->limiter->is_blocked( self::ADDRESS ) );
		$this->assertSame( 0, $this->limiter->retry_after( self::ADDRESS ) );
	}

	public function test_refusal_after_the_window_starts_a_new_window_at_one(): void {
		$this->refuse( 10 );
		$this->now += 900;

		$this->refuse( 1 );
		$this->refuse( 8 );
		$this->assertFalse( $this->limiter->is_blocked( self::ADDRESS ) );

		$this->refuse( 1 );
		$this->assertTrue( $this->limiter->is_blocked( self::ADDRESS ) );
	}

	public function test_empty_address_is_limited_like_any_other(): void {
		$this->refuse( 10, '' );
		$this->assertTrue( $this->limiter->is_blocked( '' ) );
	}

	public function test_address_is_remote_addr(): void {
		$_SERVER['REMOTE_ADDR'] = self::ADDRESS;
		$this->assertSame( self::ADDRESS, RateLimiter::address() );
	}

	public function test_address_ignores_forwarded_for(): void {
		$_SERVER['REMOTE_ADDR']          = self::ADDRESS;
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.9';
		$this->assertSame( self::ADDRESS, RateLimiter::address() );

		unset( $_SERVER['REMOTE_ADDR'] );
		$this->assertSame( '', RateLimiter::address() );
	}

	public function test_address_is_empty_when_not_an_ip(): void {
		$_SERVER['REMOTE_ADDR'] = 'not-an-ip';
		$this->assertSame( '', RateLimiter::address() );
	}

	public function test_filter_can_supply_the_address(): void {
		$_SERVER['REMOTE_ADDR'] = self::ADDRESS;
		add_filter(
			'perftl_remote_address',
			static fn() => '198.51.100.7'
		);
		$this->assertSame( '198.51.100.7', RateLimiter::address() );
	}

	public function test_invalid_filtered_address_is_empty(): void {
		$_SERVER['REMOTE_ADDR'] = self::ADDRESS;
		add_filter(
			'perftl_remote_address',
			static fn() => 'junk'
		);
		$this->assertSame( '', RateLimiter::address() );
	}

	public function test_no_stored_value_holds_the_address_in_clear(): void {
		global $wpdb;
		$this->refuse( 10 );

		// Reads the options table directly: the test must see exactly what was written to it.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$stored = (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '%perftl_rl_%'"
		);
		$this->assertGreaterThan( 0, $stored, 'The counter should be stored, so the search below means something.' );

		$like   = '%' . $wpdb->esc_like( self::ADDRESS ) . '%';
		$leaked = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s OR option_value LIKE %s",
				$like,
				$like
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
		$this->assertSame( 0, $leaked );
	}
}
