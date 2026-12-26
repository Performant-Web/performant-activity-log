<?php
/**
 * Listeners\Content: posts, pages and custom post types, with a before/after diff (F1; issue #13).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use Performant\ActivityLog\Recorder;
use Performant\ActivityLog\Store;

require_once __DIR__ . '/RecorderTestCase.php';

/**
 * Covers Listeners\Content.
 */
class ContentListenerTest extends RecorderTestCase {

	/**
	 * The administrator who makes the changes.
	 *
	 * @var int
	 */
	private int $admin;

	public function set_up() {
		parent::set_up();
		$this->without_setting_events();
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin );
		$this->forget_buffer();
	}

	public function tear_down() {
		remove_all_filters( 'wp_doing_cron' );
		unregister_post_type( 'perflog_hidden' );
		unregister_post_type( 'product' );
		parent::tear_down();
	}

	public function test_a_draft_edited_published_trashed_and_deleted_is_five_events_in_order() {
		$id = wp_insert_post(
			array(
				'post_title'  => 'Hello',
				'post_status' => 'draft',
				'post_type'   => 'page',
			)
		);
		wp_update_post(
			array(
				'ID'         => $id,
				'post_title' => 'Hello again',
			)
		);
		wp_publish_post( $id );
		wp_trash_post( $id );
		wp_delete_post( $id, true );
		$rows = array_reverse( $this->flushed_rows() );

		$this->assertSame(
			array(
				array( 'content', 'created', 'Created page “Hello”', 'post', (string) $id, $this->admin, 'page' ),
				array( 'content', 'edited', 'Edited page “Hello again”', 'post', (string) $id, $this->admin, 'page' ),
				array( 'content', 'published', 'Published page “Hello again”', 'post', (string) $id, $this->admin, 'page' ),
				array( 'content', 'trashed', 'Moved page “Hello again” to the trash', 'post', (string) $id, $this->admin, 'page' ),
				array( 'content', 'deleted', 'Deleted page “Hello again” permanently', 'post', (string) $id, $this->admin, 'page' ),
			),
			array_map( array( $this, 'shape' ), $rows )
		);
	}

	public function test_leaving_auto_draft_is_created_and_an_empty_title_reads_no_title() {
		$id = $this->auto_draft();
		wp_update_post(
			array(
				'ID'           => $id,
				'post_status'  => 'draft',
				'post_title'   => '',
				'post_content' => 'Only text: WordPress refuses an empty post.',
			)
		);
		$rows = $this->flushed_rows();

		$this->assertCount( 1, $rows );
		$this->assertSame( array( 'content', 'created', 'Created post “(no title)”', 'post', (string) $id, $this->admin, 'post' ), $this->shape( $rows[0] ) );
	}

	public function test_an_edit_diffs_only_the_changed_text_fields_and_names_the_others() {
		$id = $this->post( 'Old title', 'Old text' );
		wp_update_post(
			array(
				'ID'           => $id,
				'post_title'   => 'New title',
				'post_content' => 'New text',
				'post_status'  => 'pending',
				'post_name'    => 'new-slug',
				'post_excerpt' => 'An excerpt',
			)
		);
		$row = $this->flushed_rows()[0];

		$this->assertSame( 'edited', $row['action'] );
		$this->assertEqualsCanonicalizing( array( 'post_title', 'post_content', 'post_status', 'post_name', 'post_excerpt' ), $row['data']['changed'] );
		$this->assertEquals(
			array(
				'post_title'   => array(
					'old' => 'Old title',
					'new' => 'New title',
				),
				'post_content' => array(
					'old' => 'Old text',
					'new' => 'New text',
				),
				'post_status'  => array(
					'old' => 'draft',
					'new' => 'pending',
				),
				'post_name'    => array(
					'old' => 'old-slug',
					'new' => 'new-slug',
				),
			),
			$row['data']['diff']
		);
	}

	public function test_an_excerpt_change_is_named_without_a_diff_entry() {
		$id = $this->post( 'Title', 'Text' );
		wp_update_post(
			array(
				'ID'           => $id,
				'post_excerpt' => 'Short',
			)
		);
		$row = $this->flushed_rows()[0];

		$this->assertSame( array( 'post_excerpt' ), $row['data']['changed'] );
		$this->assertSame( array(), $row['data']['diff'] );
	}

	public function test_a_long_value_is_cut_to_64_kb_with_the_hashes_of_both_full_values() {
		$old = str_repeat( 'a', 100 * 1024 );
		$new = str_repeat( 'b', 65535 ) . str_repeat( 'é', 20000 );
		$id  = $this->post( 'Long', $old );
		wp_update_post(
			array(
				'ID'           => $id,
				'post_content' => $new,
			)
		);
		$diff = $this->flushed_rows()[0]['data']['diff']['post_content'];

		$this->assertSame( str_repeat( 'a', 65536 ), $diff['old'] );
		$this->assertSame( str_repeat( 'b', 65535 ), $diff['new'], 'The two-byte é at the boundary is not cut in half.' );
		$this->assertSame( hash( 'sha256', $old ), $diff['old_sha256'] );
		$this->assertSame( hash( 'sha256', $new ), $diff['new_sha256'] );
		$this->assertTrue( $diff['truncated'] );
	}

	public function test_a_short_value_has_no_hashes() {
		$id = $this->post( 'Short', 'Text' );
		wp_update_post(
			array(
				'ID'         => $id,
				'post_title' => 'Shorter',
			)
		);
		$this->assertSame(
			array(
				'old' => 'Short',
				'new' => 'Shorter',
			),
			$this->flushed_rows()[0]['data']['diff']['post_title']
		);
	}

	public function test_a_save_with_no_change_records_nothing() {
		$id = $this->post( 'Same', 'Same' );
		wp_update_post( array( 'ID' => $id ) );
		wp_update_post(
			array(
				'ID'         => $id,
				'post_title' => 'Same',
			)
		);
		$this->assertSame( array(), $this->flushed_rows() );
	}

	public function test_revisions_autosaves_and_auto_drafts_record_nothing() {
		$id = $this->post( 'Title', 'Text' );
		wp_save_post_revision( $id );
		_wp_put_post_revision(
			array(
				'ID'           => $id,
				'post_title'   => 'Autosaved',
				'post_content' => 'Text',
				'post_author'  => $this->admin,
			),
			true
		);
		$this->auto_draft();
		$this->assertSame( array(), $this->flushed_rows() );
	}

	public function test_hidden_types_products_and_attachments_record_nothing() {
		register_post_type( 'perflog_hidden', array( 'show_ui' => false ) );
		register_post_type( 'product', array( 'show_ui' => true ) );
		foreach ( array( 'perflog_hidden', 'product' ) as $type ) {
			$id = wp_insert_post(
				array(
					'post_title'  => 'Thing',
					'post_type'   => $type,
					'post_status' => 'publish',
				)
			);
			wp_update_post(
				array(
					'ID'         => $id,
					'post_title' => 'Other',
				)
			);
			wp_delete_post( $id, true );
		}
		$attachment = self::factory()->attachment->create( array( 'post_title' => 'Image' ) );
		wp_update_post(
			array(
				'ID'         => $attachment,
				'post_title' => 'Image 2',
			)
		);
		wp_delete_attachment( $attachment, true );
		Recorder::flush();

		// Attachments are media events (Listeners\Media), never content events.
		$this->assertSame( array(), Store::query( array( 'type' => 'content' ) )['rows'] );
	}

	public function test_a_password_is_named_and_never_stored() {
		$id = $this->post( 'Private', 'Text' );
		wp_update_post(
			array(
				'ID'            => $id,
				'post_password' => 'hunter2-letmein',
			)
		);
		$row = $this->flushed_rows()[0];

		$this->assertSame( array( 'post_password' ), $row['data']['changed'] );
		global $wpdb;
		$table = (string) wp_json_encode( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i', Store::table() ), ARRAY_A ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertStringNotContainsString( 'hunter2-letmein', $table );
	}

	public function test_the_site_editor_post_types_give_no_content_event_and_a_page_still_does() {
		foreach ( array( 'wp_template', 'wp_template_part', 'wp_global_styles', 'wp_block', 'wp_font_family', 'wp_font_face' ) as $type ) {
			$id = wp_insert_post(
				array(
					'post_title'  => 'Item',
					'post_type'   => $type,
					'post_status' => 'publish',
				)
			);
			wp_update_post(
				array(
					'ID'         => $id,
					'post_title' => 'Item two',
				)
			);
			wp_delete_post( $id, true );
		}
		$this->assertSame( array(), array_filter( $this->flushed_rows(), fn( $row ) => 'content' === $row['type'] ) );

		wp_insert_post(
			array(
				'post_title'  => 'Page',
				'post_type'   => 'page',
				'post_status' => 'publish',
			)
		);
		$this->assertCount( 1, array_filter( $this->flushed_rows(), fn( $row ) => 'content' === $row['type'] ) );
	}

	public function test_a_scheduled_post_published_by_cron_is_published_by_cron() {
		$id = wp_insert_post(
			array(
				'post_title'  => 'Later',
				'post_status' => 'future',
				'post_date'   => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
			)
		);
		$this->forget_buffer();
		wp_set_current_user( 0 );
		add_filter( 'wp_doing_cron', '__return_true' );
		wp_publish_post( $id );
		$rows = $this->flushed_rows();

		$this->assertCount( 1, $rows );
		$this->assertSame( array( 'content', 'published', 'Published post “Later”', 'post', (string) $id, 0, 'post' ), $this->shape( $rows[0] ) );
		$this->assertSame( 'Cron', $rows[0]['user_label'] );
		$this->assertSame(
			array(
				'post_status' => array(
					'old' => 'future',
					'new' => 'publish',
				),
			),
			$rows[0]['data']['diff']
		);
	}

	public function test_publishing_an_existing_draft_carries_the_diff() {
		$id = $this->post( 'Draft', 'Text' );
		wp_update_post(
			array(
				'ID'          => $id,
				'post_title'  => 'Final',
				'post_status' => 'publish',
			)
		);
		$rows = $this->flushed_rows();

		$this->assertCount( 1, $rows );
		$this->assertSame( 'published', $rows[0]['action'] );
		$this->assertSame( 'Published post “Final”', $rows[0]['summary'] );
		$this->assertSame(
			array(
				'old' => 'Draft',
				'new' => 'Final',
			),
			$rows[0]['data']['diff']['post_title']
		);
	}

	/**
	 * A draft post with the slug old-slug, with the buffer emptied after.
	 *
	 * @param string $title   Title.
	 * @param string $content Content.
	 * @return int
	 */
	private function post( string $title, string $content ): int {
		$id = wp_insert_post(
			array(
				'post_title'   => $title,
				'post_content' => $content,
				'post_name'    => 'old-slug',
				'post_status'  => 'draft',
			)
		);
		$this->forget_buffer();
		return (int) $id;
	}

	/**
	 * A post in auto-draft, as the editor makes when it opens (get_default_post_to_edit()).
	 *
	 * @return int
	 */
	private function auto_draft(): int {
		return (int) wp_insert_post(
			array(
				'post_title'  => 'Auto Draft',
				'post_status' => 'auto-draft',
			)
		);
	}

	/**
	 * The fields the issue lists, plus who and the post type.
	 *
	 * @param array<string, mixed> $row A row.
	 * @return array<int, mixed>
	 */
	private function shape( array $row ): array {
		return array( $row['type'], $row['action'], $row['summary'], $row['object_type'], $row['object_id'], $row['user_id'], $row['data']['post_type'] ?? null );
	}
}
