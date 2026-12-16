<?php
/**
 * The events table's schema: create it, check it exists, record its version, upgrade it on admin requests.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog;

/**
 * Creates `{base_prefix}perflog_events` (Store::table()) and keeps `perflog_db_version` in step (SPEC §7).
 */
final class StoreSchema {

	/** Bump when the schema below or the version's storage changes (2: autoloaded on a single site); admin requests run install() when the stored value differs. */
	public const DB_VERSION = '2';

	public const VERSION_OPTION = 'perflog_db_version';

	/**
	 * The database's error from the last install() that could not create the table, for Repair.
	 *
	 * @var string
	 */
	private static string $install_error = '';

	/**
	 * Create or update the table and check that it exists; only then record the schema version, so
	 * maybe_upgrade() tries again after a failure. Safe to run more than once. Never prints: the
	 * database's reason is kept for install_error().
	 *
	 * @return bool Whether the table exists.
	 */
	public static function install(): bool {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$suppressed = $wpdb->suppress_errors( true );
		dbDelta( self::sql() );
		// Read before exists(): its SHOW TABLES clears it.
		self::$install_error = (string) $wpdb->last_error;
		$wpdb->suppress_errors( $suppressed );
		if ( ! Store::exists() ) {
			return false;
		}
		self::$install_error = '';
		if ( is_multisite() ) {
			update_site_option( self::VERSION_OPTION, self::DB_VERSION );
			return true;
		}
		// Autoloaded, so admin_init's check reads it from memory: +0 queries on admin screens (SPEC §8).
		update_option( self::VERSION_OPTION, self::DB_VERSION, true );
		return true;
	}

	/**
	 * The database's error from the last install() that could not create the table; '' when it
	 * gave none or the table exists.
	 */
	public static function install_error(): string {
		return self::$install_error;
	}

	/**
	 * Run install() when the stored schema version differs from the code's. Hooked on admin_init only,
	 * so a front-end request never checks. The first read is autoloaded, so it costs no query (SPEC §8):
	 * on a single site it is the version itself; on multisite it is this site's copy of the network
	 * option, which stays the source of truth (the table is network-wide) and is read only until the
	 * copy is current. The copy is written only once the table exists, so a failed install tries again.
	 */
	public static function maybe_upgrade(): void {
		if ( self::DB_VERSION === get_option( self::VERSION_OPTION ) ) {
			return;
		}
		$current = self::DB_VERSION === get_site_option( self::VERSION_OPTION ) || self::install();
		if ( $current && is_multisite() ) {
			update_option( self::VERSION_OPTION, self::DB_VERSION, true );
		}
	}

	/**
	 * The CREATE TABLE statement, in dbDelta's format: one column per line, two spaces after
	 * PRIMARY KEY, lower-case types.
	 */
	private static function sql(): string {
		global $wpdb;
		$table   = Store::table();
		$charset = $wpdb->get_charset_collate();
		return "CREATE TABLE {$table} (
id bigint(20) unsigned NOT NULL auto_increment,
ts datetime NOT NULL,
user_id bigint(20) unsigned NOT NULL default 0,
user_label varchar(100) NOT NULL default '',
type varchar(40) NOT NULL default '',
action varchar(40) NOT NULL default '',
object_type varchar(40) NOT NULL default '',
object_id varchar(191) NOT NULL default '',
summary varchar(255) NOT NULL default '',
data longtext NULL,
ip varchar(45) NOT NULL default '',
ua_short varchar(100) NOT NULL default '',
site_id bigint(20) unsigned NOT NULL default 1,
PRIMARY KEY  (id),
KEY ts (ts),
KEY user_ts (user_id,ts),
KEY type_ts (type,ts),
KEY object (object_type,object_id)
) {$charset};";
	}
}
