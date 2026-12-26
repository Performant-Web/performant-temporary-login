<?php
/**
 * Site Health: warns while a temporary user was not removed (SPEC §6.4, §8 F3, §9 component 16).
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Health;

use Performant\TemporaryLogin\Admin\AdminScreen;
use Performant\TemporaryLogin\Links\LinkRepository;
use Performant\TemporaryLogin\Lifecycle\Lifecycle;

/**
 * Reports a temporary user left behind until it is removed. Nothing here runs outside Site Health.
 */
final class HealthTest {

	public const KEY = 'perftl_left_behind';

	private const LIST_LIMIT = 5;
	private const GUIDE_URL  = 'https://performantweb.com/guides/temporary-login/user-not-removed/';

	/**
	 * Constructor.
	 *
	 * @param LinkRepository $links Link rows.
	 */
	public function __construct( private LinkRepository $links ) {}

	/**
	 * Hook the test into Site Health.
	 */
	public static function register(): void {
		add_filter( 'site_status_tests', array( self::class, 'add_to' ) );
	}

	/**
	 * Add this test as a direct test.
	 *
	 * @param array<string,mixed> $tests Site Health tests.
	 * @return array<string,mixed>
	 */
	public static function add_to( array $tests ): array {
		$tests['direct'][ self::KEY ] = array(
			'label' => __( 'Temporary login users are removed', 'performant-temporary-login' ),
			'test'  => static fn(): array => ( new self( new LinkRepository() ) )->result(),
		);
		return $tests;
	}

	/**
	 * The Site Health result: good when no temporary user is left behind.
	 *
	 * @return array<string,mixed>
	 */
	public function result(): array {
		if ( ! Lifecycle::tables_ok() ) {
			return $this->shape(
				'recommended',
				'orange',
				__( "Temporary Login's tables are missing", 'performant-temporary-login' ),
				'<p>' . esc_html__( 'Deactivate and activate the plugin to try again; if it still fails, check that the database user may create tables.', 'performant-temporary-login' ) . '</p>'
			);
		}

		$count = $this->links->left_behind_count();
		if ( 0 === $count ) {
			return $this->shape(
				'good',
				'blue',
				__( 'No temporary login users are left behind', 'performant-temporary-login' ),
				'<p>' . esc_html__( 'Every expired or revoked temporary login user has been removed.', 'performant-temporary-login' ) . '</p>'
			);
		}

		return $this->shape(
			'recommended',
			'orange',
			sprintf(
				/* translators: %d: number of temporary login users that could not be removed. */
				_n( '%d temporary login user was not removed', '%d temporary login users were not removed', $count, 'performant-temporary-login' ),
				$count
			),
			$this->listing( $count ) . $this->fix_text()
		);
	}

	/**
	 * The links left behind, by link id and removal note only: no login, email or name.
	 *
	 * @param int $count Total left behind.
	 * @return string
	 */
	private function listing( int $count ): string {
		$items = '';
		foreach ( $this->links->left_behind( self::LIST_LIMIT ) as $link ) {
			$note   = '' === $link->removal_note ? __( 'Not removed yet.', 'performant-temporary-login' ) : $link->removal_note;
			$items .= '<li>' . esc_html( sprintf( 'Link #%d: %s', $link->id, $note ) ) . '</li>';
		}
		$more = $count > self::LIST_LIMIT
			? '<p>' . esc_html( sprintf( /* translators: %d: number of links not listed. */ __( 'and %d more.', 'performant-temporary-login' ), $count - self::LIST_LIMIT ) ) . '</p>'
			: '';
		return '<ul>' . $items . '</ul>' . $more;
	}

	/**
	 * What to do about it.
	 *
	 * @return string
	 */
	private function fix_text(): string {
		return '<p>' . esc_html__( 'The hourly cleanup tries again. If the note says there is no administrator to give the posts to, add one; otherwise delete the user under Users.', 'performant-temporary-login' ) . '</p>';
	}

	/**
	 * Assemble one Site Health result.
	 *
	 * @param string $status      good or recommended.
	 * @param string $color       Badge colour.
	 * @param string $label       One-line label.
	 * @param string $description HTML description, with the fix in it.
	 * @return array<string,mixed>
	 */
	private function shape( string $status, string $color, string $label, string $description ): array {
		$actions = '<p><a href="' . esc_url( admin_url( 'users.php?page=' . AdminScreen::SLUG ) ) . '">' . esc_html__( 'Users → Temporary Login', 'performant-temporary-login' ) . '</a>'
			. ' <a href="' . esc_url( self::GUIDE_URL ) . '" target="_blank" rel="noopener">' . esc_html__( 'Learn more', 'performant-temporary-login' )
			. ' <span class="screen-reader-text">' . esc_html__( '(opens in a new tab)', 'performant-temporary-login' ) . '</span></a></p>';

		return array(
			'label'       => $label,
			'status'      => $status,
			'badge'       => array(
				'label' => __( 'Security', 'performant-temporary-login' ),
				'color' => $color,
			),
			'description' => $description,
			'actions'     => $actions,
			'test'        => self::KEY,
		);
	}
}
