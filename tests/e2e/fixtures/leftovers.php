<?php
/**
 * Test-only: the leftover scan of QUALITY §3.1 for tests/e2e/org/lifecycle.spec.ts. Run with
 * `wp eval-file <this file>`, with the plugin inactive or uninstalled: it uses no plugin code.
 *
 * Prints a JSON list of what still carries our prefix, each as `<where>:<name>`: options and network
 * options, user and post meta keys, cron hooks on any site, Action Scheduler groups, tables, and an
 * uploads folder.
 *
 * @package Performant\ActivityLog
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.NamingConventions.PrefixAllGlobals -- a test-only scan.

global $wpdb;
$perflog_like  = '%' . $wpdb->esc_like( 'perflog' ) . '%';
$perflog_found = array();
$perflog_scan  = static function ( string $where, string $sql ) use ( $wpdb, &$perflog_found ) {
	foreach ( (array) $wpdb->get_col( $sql ) as $name ) {
		$perflog_found[] = $where . ':' . $name;
	}
};

$perflog_sites = is_multisite() ? get_sites(
	array(
		'fields' => 'ids',
		'number' => 0,
	)
) : array( get_current_blog_id() );
foreach ( $perflog_sites as $perflog_site ) {
	if ( is_multisite() ) {
		switch_to_blog( (int) $perflog_site );
	}
	$perflog_scan( 'option', $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $perflog_like ) );
	$perflog_scan( 'postmeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $perflog_like ) );
	wp_cache_delete( 'cron', 'options' );
	foreach ( (array) _get_cron_array() as $perflog_hooks ) {
		foreach ( array_keys( (array) $perflog_hooks ) as $perflog_hook ) {
			if ( false !== strpos( (string) $perflog_hook, 'perflog' ) ) {
				$perflog_found[] = 'cron:' . $perflog_hook;
			}
		}
	}
	// Tables named with this site's prefix: the database also holds other installs' (Plugin Check's `wp_pc_`).
	$perflog_scan( 'table', $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'perflog' ) . '%' ) );
	$perflog_groups = $wpdb->prefix . 'actionscheduler_groups';
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $perflog_groups ) ) ) ) {
		$perflog_scan( 'actionscheduler_group', $wpdb->prepare( "SELECT slug FROM {$perflog_groups} WHERE slug LIKE %s", $perflog_like ) );
	}
	if ( is_multisite() ) {
		restore_current_blog();
	}
}
if ( is_multisite() ) {
	$perflog_scan( 'sitemeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", $perflog_like ) );
}
$perflog_scan( 'usermeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $perflog_like ) );
foreach ( (array) glob( wp_upload_dir( null, false )['basedir'] . '/*perflog*' ) as $perflog_path ) {
	$perflog_found[] = 'uploads:' . basename( (string) $perflog_path );
}

$perflog_found = array_values( array_unique( $perflog_found ) );
sort( $perflog_found );
echo wp_json_encode( $perflog_found );
