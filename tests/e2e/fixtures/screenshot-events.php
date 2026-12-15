<?php
/**
 * Test-only: the events behind the wordpress.org screenshots (tests/e2e/screenshots.spec.ts). Run with
 * `wp eval-file <this file> seed|reset`.
 *
 * - seed: forget any failed write, empty the table (creating it if needed), write the events below
 *   through Store::insert_many(), and store a prune status from two hours ago.
 * - reset: empty the table and forget the prune status.
 *
 * Neutral names only: "Example Store", users editor (ID 102) and shop-manager (ID 103), no real email,
 * and IP addresses from the documentation ranges 192.0.2.0/24 and 2001:db8::/32.
 *
 * @package Performant\ActivityLog
 */

use Performant\ActivityLog\Masker;
use Performant\ActivityLog\Pruner;
use Performant\ActivityLog\Recorder;
use Performant\ActivityLog\Store;

global $wpdb;
$perflog_action = $args[0] ?? '';

if ( ! in_array( $perflog_action, array( 'seed', 'reset' ), true ) ) {
	WP_CLI::error( 'Usage: wp eval-file screenshot-events.php seed|reset' );
}

delete_option( Recorder::WRITE_ERROR_OPTION );
delete_option( Pruner::STATUS_OPTION );
Store::install();
$wpdb->query( 'TRUNCATE TABLE ' . Store::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
if ( 'reset' === $perflog_action ) {
	return;
}

$perflog_editor = array(
	'user_id'    => 102,
	'user_label' => 'editor',
	'ip'         => '2001:db8::42',
	'ua_short'   => 'Firefox on macOS',
);
$perflog_shop   = array(
	'user_id'    => 103,
	'user_label' => 'shop-manager',
	'ip'         => '192.0.2.25',
	'ua_short'   => 'Chrome on Windows',
);
$perflog_admin  = array(
	'user_id'    => 1,
	'user_label' => 'admin',
	'ip'         => '192.0.2.10',
	'ua_short'   => 'Safari on macOS',
);

/**
 * One event: who, when, then the rest.
 *
 * @param array<string, mixed> $who   user_id, user_label, ip, ua_short.
 * @param string               $ts    UTC time.
 * @param array<string, mixed> $event type, action, object_type, object_id, summary, data.
 * @return array<string, mixed>
 */
$perflog_event = static fn( array $who, string $ts, array $event ): array => array( 'ts' => $ts ) + $event + $who;

$perflog_events = array(
	$perflog_event(
		$perflog_shop,
		'2026-12-14 07:52:00',
		array(
			'type'        => 'auth',
			'action'      => 'login_failed',
			'object_type' => 'user',
			'object_id'   => '103',
			'summary'     => 'Failed login for shop-manager (4 times)',
			'data'        => array( 'count' => 4 ),
			'ip'          => '198.51.100.77',
			'ua_short'    => 'Chrome on Linux',
		)
	),
	$perflog_event( $perflog_shop, '2026-12-14 08:02:00', array( 'type' => 'auth', 'action' => 'login', 'object_type' => 'user', 'object_id' => '103', 'summary' => 'Logged in' ) ),
	$perflog_event(
		$perflog_shop,
		'2026-12-14 08:10:00',
		array(
			'type'        => 'content',
			'action'      => 'edited',
			'object_type' => 'page',
			'object_id'   => '12',
			'summary'     => 'Edited page “Shipping and returns”',
			'data'        => array(
				'diff' => array(
					'post_content' => array(
						'old' => 'Orders ship within 3 working days.',
						'new' => 'Orders ship within 2 working days.',
					),
				),
			),
		)
	),
	$perflog_event(
		$perflog_shop,
		'2026-12-14 08:24:00',
		array(
			'type'        => 'plugin',
			'action'      => 'activated',
			'object_type' => 'plugin',
			'object_id'   => 'example-store-payments/example-store-payments.php',
			'summary'     => 'Activated plugin Example Store Payments',
			'data'        => array( 'version' => '1.4.0' ),
		)
	),
	$perflog_event(
		$perflog_shop,
		'2026-12-14 08:31:00',
		array(
			'type'        => 'setting',
			'action'      => 'updated',
			'object_type' => 'option',
			'object_id'   => 'example_store_payments',
			'summary'     => 'Changed setting example_store_payments',
			'data'        => array(
				'old' => array(
					'mode'       => 'test',
					'account'    => 'Example Store',
					'secret_key' => Masker::MASK,
				),
				'new' => array(
					'mode'       => 'live',
					'account'    => 'Example Store',
					'secret_key' => Masker::MASK,
				),
			),
		)
	),
	$perflog_event( $perflog_shop, '2026-12-14 08:45:00', array( 'type' => 'content', 'action' => 'published', 'object_type' => 'post', 'object_id' => '31', 'summary' => 'Published post “Holiday opening hours”' ) ),
	$perflog_event( $perflog_shop, '2026-12-14 09:20:00', array( 'type' => 'auth', 'action' => 'logout', 'object_type' => 'user', 'object_id' => '103', 'summary' => 'Logged out' ) ),
	$perflog_event( $perflog_admin, '2026-12-14 06:30:00', array( 'type' => 'plugin', 'action' => 'updated', 'object_type' => 'plugin', 'object_id' => 'example-store/example-store.php', 'summary' => 'Updated plugin Example Store from 2.3.0 to 2.4.0' ) ),
	$perflog_event( $perflog_editor, '2026-12-14 09:40:00', array( 'type' => 'auth', 'action' => 'login', 'object_type' => 'user', 'object_id' => '102', 'summary' => 'Logged in' ) ),
	$perflog_event(
		$perflog_editor,
		'2026-12-14 10:05:00',
		array(
			'type'        => 'content',
			'action'      => 'edited',
			'object_type' => 'page',
			'object_id'   => '8',
			'summary'     => 'Edited page “About Example Store”',
			'data'        => array(
				'diff' => array(
					'post_title'   => array(
						'old' => 'About us',
						'new' => 'About Example Store',
					),
					'post_content' => array(
						'old' => "Example Store sells hand-made ceramics.\nWe opened our first shop in 2019.\nVisit us Monday to Friday, 9 am to 5 pm.",
						'new' => "Example Store sells hand-made ceramics and glassware.\nWe opened our first shop in 2019.\nVisit us Monday to Saturday, 9 am to 6 pm.",
					),
				),
			),
		)
	),
);
Store::insert_many( $perflog_events );

update_option(
	Pruner::STATUS_OPTION,
	array(
		'last_run' => time() - 2 * HOUR_IN_SECONDS,
		'deleted'  => 0,
		'rows'     => count( $perflog_events ),
		'oldest'   => '2026-12-14 06:30:00',
	),
	true
);
