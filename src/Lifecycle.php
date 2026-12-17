<?php
/**
 * What the plugin creates, in one place, and the uninstall that removes it (CORE C12, SPEC §10).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog;

/**
 * The registry of everything the plugin writes outside its own folder: the table, the options
 * (single site) or network and site options (multisite), and the cron hook. uninstall.php calls
 * uninstall(); the tests read the same lists, so a new option added here is checked there too.
 * Uninstall never fatals: a missing table or option is skipped.
 */
final class Lifecycle {

	/** The tables, without the `{base_prefix}`: one for the whole network. */
	public const TABLES = array( 'perflog_events' );

	/** Every option the plugin writes, as an option on each site and as a network option. */
	public const OPTIONS = array(
		Settings::OPTION,
		Store::VERSION_OPTION,
		Pruner::STATUS_OPTION,
		Recorder::WRITE_ERROR_OPTION,
		WeeklySummary::LAST_OPTION,
	);

	/** The cron hooks the plugin schedules. */
	public const CRON_HOOKS = array( Pruner::HOOK, WeeklySummary::HOOK );

	/** What "Keep the activity log when the plugin is deleted" keeps, besides the tables: the same log with the same retention on reinstall. */
	public const KEPT_OPTIONS = array( Settings::OPTION, Store::VERSION_OPTION );

	/**
	 * Remove what the plugin created; with the keep switch on, keep the tables and KEPT_OPTIONS.
	 * On multisite (uninstall is network-wide there) the table and network options go once, and
	 * each site's options and cron events in turn.
	 */
	public static function uninstall(): void {
		$keep    = 1 === Settings::get( 'keep_log' );
		$options = $keep ? array_values( array_diff( self::OPTIONS, self::KEPT_OPTIONS ) ) : self::OPTIONS;
		if ( is_multisite() ) {
			self::clean_network( $options );
		} else {
			self::clean_site( $options );
		}
		// Last: DROP TABLE commits any open transaction, so it comes after every other write.
		if ( ! $keep ) {
			self::drop_tables();
		}
	}

	/**
	 * Delete these network options, then these options and the cron events on every site.
	 *
	 * @param string[] $options Option names.
	 */
	private static function clean_network( array $options ): void {
		foreach ( $options as $option ) {
			delete_site_option( $option );
		}
		$sites = get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		);
		foreach ( $sites as $site_id ) {
			switch_to_blog( (int) $site_id );
			self::clean_site( $options );
			restore_current_blog();
		}
	}

	/**
	 * Delete these options and the cron events on the current site.
	 *
	 * @param string[] $options Option names.
	 */
	private static function clean_site( array $options ): void {
		foreach ( $options as $option ) {
			delete_option( $option );
		}
		foreach ( self::CRON_HOOKS as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}
	}

	/**
	 * Drop the tables; one that is already gone is no error.
	 */
	private static function drop_tables(): void {
		global $wpdb;
		$suppressed = $wpdb->suppress_errors( true );
		foreach ( self::TABLES as $table ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- A table name of ours, from a constant; uninstall only.
			$wpdb->query( "DROP TABLE IF EXISTS `{$wpdb->base_prefix}{$table}`" );
		}
		$wpdb->suppress_errors( $suppressed );
	}
}
