<?php
/**
 * Copy diagnostics: a plain-text block for support, nothing personal in it (CORE C8, SPEC §13).
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Admin;

use Performant\TemporaryLogin\Lifecycle\Lifecycle;
use Performant\TemporaryLogin\Links\LinkRepository;
use Performant\TemporaryLogin\Log\UseLog;

/**
 * Builds the block for the Diagnostics tab and the Site Health → Info section. It never holds a token,
 * a login, an email, a name, an address or a path; it sends nothing anywhere.
 */
final class Diagnostics {

	private const LOG_ROWS      = 20;
	private const OVERDUE_AFTER = 2 * HOUR_IN_SECONDS;

	/**
	 * Hook the Site Health → Info section.
	 */
	public static function register(): void {
		add_filter( 'debug_information', array( self::class, 'add_to_site_health' ) );
	}

	/**
	 * Add our section to Site Health → Info.
	 *
	 * @param array<string,mixed> $info Site Health info.
	 * @return array<string,mixed>
	 */
	public static function add_to_site_health( array $info ): array {
		$fields = array();
		foreach ( self::sections() as $lines ) {
			foreach ( $lines as $label => $value ) {
				$fields[ 'perftl_' . count( $fields ) ] = array(
					'label' => (string) $label,
					'value' => $value,
				);
			}
		}
		$info['performant-temporary-login'] = array(
			'label'  => __( 'Performant Temporary Login', 'performant-temporary-login' ),
			'fields' => $fields,
		);
		return $info;
	}

	/**
	 * The Diagnostics tab: the text and a Copy button.
	 */
	public static function render_tab(): void {
		?>
		<h2><?php esc_html_e( 'Diagnostics', 'performant-temporary-login' ); ?></h2>
		<p><?php esc_html_e( 'Paste this into your support request. It holds no link, name, email or address, and nothing is sent from here.', 'performant-temporary-login' ); ?></p>
		<p><label class="screen-reader-text" for="perftl-diagnostics"><?php esc_html_e( 'Diagnostics', 'performant-temporary-login' ); ?></label>
		<textarea id="perftl-diagnostics" class="large-text code" rows="24" readonly><?php echo esc_textarea( self::text() ); ?></textarea></p>
		<p><button type="button" class="button" data-perftl-copy="perftl-diagnostics" data-perftl-copied="<?php echo esc_attr__( 'Copied.', 'performant-temporary-login' ); ?>"><?php esc_html_e( 'Copy diagnostics', 'performant-temporary-login' ); ?></button></p>
		<?php
	}

	/**
	 * The block as plain text, one `Label: value` per line.
	 */
	public static function text(): string {
		$out = array();
		foreach ( self::sections() as $heading => $lines ) {
			$out[] = '== ' . $heading . ' ==';
			foreach ( $lines as $label => $value ) {
				$out[] = $label . ': ' . $value;
			}
			$out[] = '';
		}
		return implode( "\n", $out );
	}

	/**
	 * Every section: heading => label => value.
	 *
	 * @return array<string,array<string,string>>
	 */
	private static function sections(): array {
		$tables = Lifecycle::tables_ok();
		$links  = new LinkRepository();
		return array(
			'Environment'      => self::environment(),
			'Settings'         => self::settings(),
			'Active plugins'   => self::plugins(),
			'Cron'             => self::cron(),
			'Tables'           => array( 'Both tables present' => self::yes_no( $tables ) ),
			'Links'            => $tables ? self::links( $links ) : array(),
			'Last 20 log rows' => $tables ? self::log_rows() : array(),
			'Problems'         => self::problems( $tables, $links ),
		);
	}

	/**
	 * Versions and the site's address scheme and host.
	 *
	 * @return array<string,string>
	 */
	private static function environment(): array {
		global $wpdb;
		$home = (string) wp_parse_url( home_url(), PHP_URL_SCHEME ) . '://' . (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$web  = isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['SERVER_SOFTWARE'] ) ) : 'unknown';
		return array(
			'WordPress'          => get_bloginfo( 'version' ),
			'PHP'                => PHP_VERSION,
			'Database server'    => (string) $wpdb->db_server_info(),
			'Web server'         => $web,
			'Plugin version'     => PERFTL_VERSION,
			'perftl_db_version'  => (string) get_option( Lifecycle::OPTION, 'not set' ),
			'Multisite'          => self::yes_no( is_multisite() ),
			'Home (scheme/host)' => $home,
		);
	}

	/**
	 * The constant and whether each filter has a callback; never what it returns.
	 *
	 * @return array<string,string>
	 */
	private static function settings(): array {
		return array(
			'PERFTL_MAX_EXPIRY_DAYS' => defined( 'PERFTL_MAX_EXPIRY_DAYS' ) ? (string) wp_json_encode( PERFTL_MAX_EXPIRY_DAYS ) : 'not set',
			'perftl_allowed_roles'   => self::yes_no( has_filter( 'perftl_allowed_roles' ) ),
			'perftl_redirect_paths'  => self::yes_no( has_filter( 'perftl_redirect_paths' ) ),
			'perftl_remote_address'  => self::yes_no( has_filter( 'perftl_remote_address' ) ),
		);
	}

	/**
	 * Active plugins and the theme: names and versions only.
	 *
	 * @return array<string,string>
	 */
	private static function plugins(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$all    = get_plugins();
		$lines  = array();
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		foreach ( $active as $file ) {
			if ( isset( $all[ $file ] ) ) {
				$lines[ $all[ $file ]['Name'] ] = $all[ $file ]['Version'];
			}
		}
		$theme = wp_get_theme();
		$name  = 'Theme: ' . $theme->get( 'Name' );

		$lines[ $name ] = (string) $theme->get( 'Version' );
		return $lines;
	}

	/**
	 * The cleanup schedule.
	 *
	 * @return array<string,string>
	 */
	private static function cron(): array {
		$next = wp_next_scheduled( Lifecycle::CRON_HOOK );
		return array(
			'Next perftl_cleanup (UTC)' => $next ? gmdate( 'Y-m-d H:i:s', $next ) : 'not scheduled',
			'DISABLE_WP_CRON'           => self::yes_no( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ),
		);
	}

	/**
	 * Counts only.
	 *
	 * @param LinkRepository $links Link rows.
	 * @return array<string,string>
	 */
	private static function links( LinkRepository $links ): array {
		$lines = array();
		foreach ( $links->count_by_state() as $state => $count ) {
			$lines[ 'Links ' . $state ] = (string) $count;
		}
		$lines['Live links']        = (string) count( $links->live_ids() );
		$lines['Users left behind'] = (string) $links->left_behind_count();
		return $lines;
	}

	/**
	 * The newest rows: time, event word and link id; no address or creator.
	 *
	 * @return array<string,string>
	 */
	private static function log_rows(): array {
		$lines = array();
		foreach ( array_values( UseLog::page( self::LOG_ROWS, 1 ) ) as $index => $row ) {
			$lines[ 'Row ' . ( $index + 1 ) ] = sprintf( '%s %s link #%d', gmdate( 'Y-m-d H:i:s', (int) $row->logged_at ), sanitize_key( (string) $row->event ), (int) $row->link_id );
		}
		return $lines;
	}

	/**
	 * What is wrong, with cause and fix.
	 *
	 * @param bool           $tables Whether the tables exist.
	 * @param LinkRepository $links  Link rows.
	 * @return array<string,string>
	 */
	private static function problems( bool $tables, LinkRepository $links ): array {
		$found = array();
		if ( ! $tables ) {
			$found[] = "The plugin's tables could not be created. Deactivate and activate the plugin; if it still fails, check that the database user may create tables.";
		}
		if ( ! wp_next_scheduled( Lifecycle::CRON_HOOK ) ) {
			$found[] = 'The hourly cleanup is not scheduled. Deactivate and activate the plugin.';
		}
		if ( $tables && $links->left_behind_count() > 0 ) {
			$found[] = 'A temporary user was not removed. The hourly cleanup tries again. If the note says there is no administrator to give the posts to, add one; otherwise delete the user under Users.';
		}
		if ( $tables && defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON && $links->overdue_count( time() - self::OVERDUE_AFTER ) > 0 ) {
			$found[] = 'Expired links are not being cleaned up: WP-Cron is off. Run a server cron for wp-cron.php. Access still ends on time without cron.';
		}
		$lines = array();
		foreach ( array() === $found ? array( 'none' ) : $found as $i => $problem ) {
			$lines[ 'Problem ' . ( $i + 1 ) ] = $problem;
		}
		return $lines;
	}

	/**
	 * Yes or no.
	 *
	 * @param mixed $value Truthy or not.
	 */
	private static function yes_no( mixed $value ): string {
		return $value ? 'yes' : 'no';
	}
}
