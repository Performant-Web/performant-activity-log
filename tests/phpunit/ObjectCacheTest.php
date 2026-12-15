<?php
/**
 * Recording with WordPress in persistent ("external") object cache mode (SPEC §9; issue #106).
 *
 * An in-process stand-in for Redis or Memcached: wp_using_ext_object_cache( true ) sends WordPress
 * down its persistent-cache code paths (transients kept in the cache, primed alloptions and meta
 * caches). The cache is not flushed between a test's steps, as a persistent cache keeps it across
 * requests.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use Performant\ActivityLog\Recorder;
use Performant\ActivityLog\Settings;
use Performant\ActivityLog\Store;

require_once __DIR__ . '/RecorderTestCase.php';

/**
 * Covers the Recorder, Listeners\Settings, Listeners\Media and Settings with a persistent cache.
 *
 * @group object-cache
 */
class ObjectCacheTest extends RecorderTestCase {

	/**
	 * What wp_using_ext_object_cache() returned before the test.
	 *
	 * @var bool
	 */
	private bool $was_external = false;

	public function set_up() {
		parent::set_up();
		$this->was_external = (bool) wp_using_ext_object_cache();
		wp_using_ext_object_cache( true );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->forget_buffer();
	}

	public function tear_down() {
		wp_using_ext_object_cache( $this->was_external );
		wp_cache_flush();
		parent::tear_down();
	}

	public function test_transients_write_no_option_row_and_record_nothing() {
		global $wpdb;
		set_transient( 'perflog_test_transient', 'value', HOUR_IN_SECONDS );
		delete_transient( 'perflog_test_transient' );
		set_site_transient( 'perflog_test_site_transient', 'value', HOUR_IN_SECONDS );

		$this->assertSame( 'value', get_site_transient( 'perflog_test_site_transient' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- checking that no row was written.
		$rows = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '%perflog_test_%'" );
		$this->assertSame( 0, $rows );
		$this->assertFalse( has_action( 'shutdown', array( Recorder::class, 'flush' ) ), 'No event buffered.' );
		$this->assertSame( array(), $this->flushed_rows() );
	}

	public function test_a_site_title_change_with_alloptions_primed_records_both_titles() {
		update_option( 'blogname', 'Old title' );
		wp_load_alloptions();
		$this->forget_buffer();

		update_option( 'blogname', 'New title' );
		$rows = $this->flushed_rows();

		$this->assertCount( 1, $rows );
		$this->assertSame( array( 'setting', 'updated', 'blogname' ), array( $rows[0]['type'], $rows[0]['action'], $rows[0]['object_id'] ) );
		$this->assertSame( array( 'Old title', 'New title' ), array( $rows[0]['data']['old'], $rows[0]['data']['new'] ) );
	}

	public function test_alt_text_added_with_the_post_meta_cached_records_the_change() {
		$id = $this->attachment();
		get_post_meta( $id );
		$this->assertNotFalse( wp_cache_get( $id, 'post_meta' ), 'The meta cache is primed.' );

		$this->assert_alt_added_records_one_edit( $id );
	}

	public function test_alt_text_added_without_the_post_meta_cached_records_the_change() {
		$id = $this->attachment();
		wp_cache_delete( $id, 'post_meta' );

		$this->assert_alt_added_records_one_edit( $id );
	}

	public function test_saved_settings_are_read_with_no_query_once_cached() {
		global $wpdb;
		Settings::update(
			array(
				'retention_days' => '30',
				'max_rows'       => '250000',
			)
		);
		Settings::all();

		$queries = $wpdb->num_queries;
		$this->assertSame( 30, Settings::get( 'retention_days' ) );
		$this->assertSame( 250000, Settings::get( 'max_rows' ) );
		$this->assertSame( 30, Settings::get_cheaply( 'retention_days' ) );
		$this->assertSame( 0, $wpdb->num_queries - $queries );
	}

	public function test_three_events_are_written_in_one_insert_at_shutdown() {
		global $wpdb;
		$queries = $wpdb->num_queries;
		perflog_record( $this->recordable( 'One' ) );
		perflog_record( $this->recordable( 'Two' ) );
		perflog_record( $this->recordable( 'Three' ) );
		$this->assertSame( $queries, $wpdb->num_queries );
		$this->assertSame( 10, has_action( 'shutdown', array( Recorder::class, 'flush' ) ) );

		$inserts = array();
		$watch   = static function ( $sql ) use ( &$inserts ) {
			if ( 0 === stripos( ltrim( (string) $sql ), 'INSERT' ) ) {
				$inserts[] = $sql;
			}
			return $sql;
		};
		add_filter( 'query', $watch );
		Recorder::flush(); // What shutdown runs.
		remove_filter( 'query', $watch );

		// On multisite the network settings read may come from the cache, so only the INSERTs are counted.
		$this->assertCount( 1, $inserts );
		$this->assertSame( array( 'Three', 'Two', 'One' ), array_column( Store::query()['rows'], 'summary' ) );
	}

	/**
	 * Add alt text to an attachment and check the one `media` `edited` event it records.
	 *
	 * @param int $id The attachment.
	 */
	private function assert_alt_added_records_one_edit( int $id ): void {
		$this->forget_buffer();
		add_post_meta( $id, '_wp_attachment_image_alt', 'An orange sky' );
		$rows = $this->flushed_rows();

		$this->assertCount( 1, $rows );
		$this->assertSame( array( 'media', 'edited' ), array( $rows[0]['type'], $rows[0]['action'] ) );
		$this->assertEquals(
			array(
				'alt' => array(
					'old' => '',
					'new' => 'An orange sky',
				),
			),
			$rows[0]['data']['diff']
		);
	}

	/**
	 * An image attachment, created as wp_insert_attachment() does for an upload.
	 */
	private function attachment(): int {
		return (int) wp_insert_attachment(
			array(
				'post_title'     => 'Sunset',
				'post_mime_type' => 'image/jpeg',
				'post_status'    => 'inherit',
			),
			'2026/12/sunset.jpg'
		);
	}
}
