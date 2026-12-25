<?php
/**
 * The plugin's two tables.
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Lifecycle;

/**
 * Table names and their CREATE TABLE statements (SPEC §9 Data).
 */
final class Schema {

	/**
	 * Table names for a site's prefix, keyed by short name.
	 *
	 * @param string $prefix The site's table prefix.
	 * @return array<string,string>
	 */
	public static function tables( string $prefix ): array {
		return array(
			'links' => $prefix . 'perftl_links',
			'log'   => $prefix . 'perftl_log',
		);
	}

	/**
	 * Table names for the current site.
	 *
	 * @return array<string,string>
	 */
	public static function current_tables(): array {
		global $wpdb;
		return self::tables( $wpdb->prefix );
	}

	/**
	 * The CREATE TABLE statements for the current site, in the form dbDelta wants.
	 *
	 * @return array<string,string>
	 */
	public static function statements(): array {
		global $wpdb;
		$tables  = self::current_tables();
		$collate = $wpdb->get_charset_collate();

		$links = "CREATE TABLE {$tables['links']} (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
  creator_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
  role VARCHAR(100) NOT NULL DEFAULT '',
  token_hash CHAR(64) NOT NULL DEFAULT '',
  created_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
  expires_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
  last_used_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
  uses_allowed INT UNSIGNED NOT NULL DEFAULT 1,
  uses_made INT UNSIGNED NOT NULL DEFAULT 0,
  redirect_path VARCHAR(255) NOT NULL DEFAULT '',
  state VARCHAR(10) NOT NULL DEFAULT 'active',
  removal_note VARCHAR(255) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  KEY user_id (user_id),
  KEY state_expires (state,expires_at)
) $collate;";

		$log = "CREATE TABLE {$tables['log']} (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  logged_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
  event VARCHAR(20) NOT NULL DEFAULT '',
  link_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
  creator_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
  address VARCHAR(45) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  KEY logged_at (logged_at),
  KEY link_id (link_id)
) $collate;";

		return array(
			'links' => $links,
			'log'   => $log,
		);
	}
}
