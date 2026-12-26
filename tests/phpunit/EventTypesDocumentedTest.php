<?php
/**
 * The developer FAQ in readme.txt lists every stable event type, with the actions each one records
 * (issue #44, SPEC §6 F6). A pure file read: no WordPress state is used.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use Performant\ActivityLog\Recorder;
use WP_UnitTestCase;

/**
 * The actions below are the ones the listeners in src/Listeners record, each with the test that
 * exercises it. Adding an action means adding it here and to the readme in the same PR.
 */
class EventTypesDocumentedTest extends WP_UnitTestCase {

	private const HEADING = '= For developers: event types =';

	private const ACTIONS = array(
		'auth'            => array( 'login', 'logout', 'login_failed', 'password_reset_requested', 'password_reset' ),
		'content'         => array( 'created', 'edited', 'published', 'trashed', 'deleted' ),
		'media'           => array( 'uploaded', 'edited', 'deleted' ),
		'comment'         => array( 'approved', 'unapproved', 'spam', 'not_spam', 'trashed', 'restored', 'edited', 'deleted' ),
		'taxonomy'        => array( 'created', 'edited', 'deleted' ),
		'menu'            => array( 'created', 'renamed', 'deleted', 'items_changed', 'locations_changed' ),
		'widget'          => array( 'added', 'updated', 'removed', 'moved' ),
		'user'            => array( 'created', 'deleted', 'role_changed', 'password_changed', 'profile_updated' ),
		'plugin'          => array( 'installed', 'updated', 'activated', 'deactivated', 'deleted' ),
		'theme'           => array( 'installed', 'updated', 'activated', 'deleted' ),
		'core'            => array( 'updated' ),
		'translation'     => array( 'updated' ),
		'site_editor'     => array( 'created', 'edited', 'deleted', 'reset' ),
		'setting'         => array( 'added', 'updated', 'deleted' ),
		'woocommerce'     => array( 'created', 'edited', 'published', 'trashed', 'restored', 'deleted', 'stock_changed', 'settings_changed' ),
		'network'         => array( 'created', 'deleted', 'archived', 'unarchived', 'spammed', 'unspammed', 'deactivated', 'activated', 'added_to_site', 'removed_from_site', 'super_admin_granted', 'super_admin_revoked' ),
		'privacy_request' => array( 'requested', 'confirmed', 'completed', 'failed' ),
		'system'          => array( 'overflow' ),
	);

	public function test_every_stable_type_is_documented() {
		$documented = array_keys( self::documented_types() );

		sort( $documented );
		$expected = Recorder::TYPES;
		sort( $expected );

		$this->assertSame( $expected, $documented );
	}

	public function test_every_recorded_action_is_listed_under_its_type() {
		$lines    = self::documented_types();
		$problems = array();

		foreach ( self::ACTIONS as $type => $actions ) {
			foreach ( $actions as $action ) {
				if ( ! isset( $lines[ $type ] ) || false === strpos( $lines[ $type ], "`{$action}`" ) ) {
					$problems[] = "{$type}: {$action}";
				}
			}
		}

		$this->assertSame( array(), $problems, 'Actions missing from the readme FAQ entry.' );
	}

	/**
	 * The readme's bullet for each type, keyed by type, from the developer FAQ entry.
	 *
	 * @return array<string, string>
	 */
	private static function documented_types(): array {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file in a test.
		$readme = (string) file_get_contents( dirname( __DIR__, 2 ) . '/readme.txt' );
		$start  = strpos( $readme, self::HEADING );
		if ( false === $start ) {
			return array();
		}
		$section = substr( $readme, $start + strlen( self::HEADING ) );
		$end     = preg_match( '/^= /m', $section, $next, PREG_OFFSET_CAPTURE ) ? $next[0][1] : strlen( $section );
		$section = substr( $section, 0, $end );

		$types = array();
		preg_match_all( '/^\* `([a-z_]+)`:(.*)$/m', $section, $matches, PREG_SET_ORDER );
		foreach ( $matches as $match ) {
			$types[ $match[1] ] = $match[0];
		}
		return $types;
	}
}
