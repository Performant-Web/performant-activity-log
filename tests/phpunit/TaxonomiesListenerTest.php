<?php
/**
 * Listeners\Taxonomies: terms created, edited and deleted (F9; issue #255).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use Performant\ActivityLog\Listeners\Content;
use Performant\ActivityLog\Store;

require_once __DIR__ . '/RecorderTestCase.php';

/**
 * Covers Listeners\Taxonomies.
 */
class TaxonomiesListenerTest extends RecorderTestCase {

	public function set_up() {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->forget_buffer();
	}

	/**
	 * The taxonomy events now in the log.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function taxonomy_rows(): array {
		\Performant\ActivityLog\Recorder::flush();
		return array_reverse( Store::query( array( 'type' => 'taxonomy' ) )['rows'] );
	}

	public function test_creating_a_category_is_one_created_event() {
		$id = wp_insert_term( 'News', 'category' )['term_id'];

		$rows = $this->taxonomy_rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'created', $rows[0]['action'] );
		$this->assertSame( 'term', $rows[0]['object_type'] );
		$this->assertSame( (string) $id, (string) $rows[0]['object_id'] );
		$this->assertSame( 'category', $rows[0]['data']['taxonomy'] );
		$this->assertSame( 'Created category “News”', $rows[0]['summary'] );
	}

	public function test_renaming_and_changing_the_slug_is_one_edited_event_with_a_diff() {
		$id = wp_insert_term( 'News', 'category' )['term_id'];
		$this->forget_buffer();

		wp_update_term(
			$id,
			'category',
			array(
				'name' => 'Updates',
				'slug' => 'updates',
			)
		);

		$rows = $this->taxonomy_rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'edited', $rows[0]['action'] );
		$this->assertSame( 'Edited category “Updates”', $rows[0]['summary'] );
		$this->assertSame( array( 'name', 'slug' ), $rows[0]['data']['changed'] );
		$this->assertSame(
			array(
				'name' => array(
					'old' => 'News',
					'new' => 'Updates',
				),
				'slug' => array(
					'old' => 'news',
					'new' => 'updates',
				),
			),
			$rows[0]['data']['diff']
		);
	}

	public function test_a_save_that_changes_nothing_records_nothing() {
		$id = wp_insert_term( 'News', 'category' )['term_id'];
		$this->forget_buffer();

		wp_update_term( $id, 'category', array( 'name' => 'News' ) );

		$this->assertSame( array(), $this->taxonomy_rows() );
	}

	public function test_changing_the_parent_is_recorded() {
		$parent = wp_insert_term( 'Parent', 'category' )['term_id'];
		$id     = wp_insert_term( 'Child', 'category' )['term_id'];
		$this->forget_buffer();

		wp_update_term( $id, 'category', array( 'parent' => $parent ) );

		$rows = $this->taxonomy_rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( array( 'parent' ), $rows[0]['data']['changed'] );
		$this->assertSame( '0', $rows[0]['data']['diff']['parent']['old'] );
		$this->assertSame( (string) $parent, $rows[0]['data']['diff']['parent']['new'] );
	}

	public function test_deleting_a_term_names_it() {
		$id = wp_insert_term( 'Updates', 'category' )['term_id'];
		$this->forget_buffer();

		wp_delete_term( $id, 'category' );

		$rows = $this->taxonomy_rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'deleted', $rows[0]['action'] );
		$this->assertStringContainsString( 'Updates', $rows[0]['summary'] );
		$this->assertSame( (string) $id, (string) $rows[0]['object_id'] );
	}

	public function test_a_description_over_64_kb_is_cut_with_both_hashes() {
		$id = wp_insert_term( 'News', 'category' )['term_id'];
		$this->forget_buffer();
		$long = str_repeat( 'a', Content::MAX_BYTES + 10 );

		wp_update_term( $id, 'category', array( 'description' => $long ) );

		$pair = $this->taxonomy_rows()[0]['data']['diff']['description'];
		$this->assertSame( Content::MAX_BYTES, strlen( $pair['new'] ) );
		$this->assertSame( hash( 'sha256', $long ), $pair['new_sha256'] );
		$this->assertSame( hash( 'sha256', '' ), $pair['old_sha256'] );
	}

	public function test_a_taxonomy_without_an_admin_screen_records_nothing() {
		register_taxonomy( 'perflog_hidden', 'post', array( 'show_ui' => false ) );
		$id = wp_insert_term( 'Secret', 'perflog_hidden' )['term_id'];
		wp_update_term( $id, 'perflog_hidden', array( 'name' => 'Other' ) );
		wp_delete_term( $id, 'perflog_hidden' );

		$this->assertSame( array(), $this->taxonomy_rows() );
		unregister_taxonomy( 'perflog_hidden' );
	}

	public function test_assigning_a_category_to_a_post_is_not_a_taxonomy_event() {
		$id   = wp_insert_term( 'News', 'category' )['term_id'];
		$post = self::factory()->post->create();
		$this->forget_buffer();

		wp_set_post_categories( $post, array( $id ) );

		$this->assertSame( array(), $this->taxonomy_rows() );
	}

	public function test_deleting_150_terms_is_100_events_and_an_overflow() {
		$ids = array();
		for ( $i = 0; $i < 150; $i++ ) {
			$ids[] = wp_insert_term( "Term $i", 'post_tag' )['term_id'];
		}
		$this->forget_buffer();

		foreach ( $ids as $id ) {
			wp_delete_term( $id, 'post_tag' );
		}
		\Performant\ActivityLog\Recorder::flush();

		$this->assertSame( 100, Store::query( array( 'type' => 'taxonomy' ) )['total'] );
		$overflow = Store::query( array( 'type' => 'system' ) )['rows'];
		$this->assertSame( array( 'overflow' ), array_column( $overflow, 'action' ) );
		$this->assertSame( 50, $overflow[0]['data']['not_recorded'] );
	}

	public function test_editing_a_woocommerce_product_category_is_recorded() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->markTestSkipped( 'WooCommerce is not loaded: start the dev stack with WOOCOMMERCE=on to run this test.' );
		}
		$id = wp_insert_term( 'Shoes', 'product_cat' )['term_id'];
		$this->forget_buffer();

		wp_update_term( $id, 'product_cat', array( 'name' => 'Boots' ) );

		$rows = $this->taxonomy_rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'edited', $rows[0]['action'] );
		$this->assertSame( 'product_cat', $rows[0]['data']['taxonomy'] );
	}
}
