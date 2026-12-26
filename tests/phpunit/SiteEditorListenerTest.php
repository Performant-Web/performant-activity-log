<?php
/**
 * Listeners\SiteEditor: templates, parts, global styles, patterns and fonts (F13; issue #266).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

require_once __DIR__ . '/RecorderTestCase.php';

/**
 * Covers Listeners\SiteEditor.
 */
class SiteEditorListenerTest extends RecorderTestCase {

	public function set_up() {
		parent::set_up();
		$this->without_setting_events();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->forget_buffer();
	}

	/**
	 * Save a Site Editor item.
	 *
	 * @param string               $type Post type.
	 * @param array<string, mixed> $args Overrides.
	 * @return int
	 */
	private function item( string $type, array $args = array() ): int {
		$theme = get_stylesheet();
		$id    = wp_insert_post(
			$args + array(
				'post_type'    => $type,
				'post_title'   => 'Single',
				'post_name'    => 'single',
				'post_status'  => 'publish',
				'post_content' => 'one',
				'tax_input'    => in_array( $type, array( 'wp_template', 'wp_template_part', 'wp_global_styles' ), true ) ? array( 'wp_theme' => array( $theme ) ) : array(),
			)
		);
		$this->assertGreaterThan( 0, $id );
		return $id;
	}

	/**
	 * The site_editor rows flushed so far, oldest first.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function rows(): array {
		return array_values( array_filter( array_reverse( $this->flushed_rows() ), fn( $row ) => 'site_editor' === $row['type'] ) );
	}

	public function test_saving_a_template_is_one_edited_event_with_a_diff_and_the_theme_and_no_content_event() {
		$id = $this->item( 'wp_template' );
		$this->forget_buffer();
		wp_update_post(
			array(
				'ID'           => $id,
				'post_content' => 'two',
			)
		);
		$all  = $this->flushed_rows();
		$rows = array_values( array_filter( $all, fn( $row ) => 'site_editor' === $row['type'] ) );
		$this->assertCount( 1, $all );
		$this->assertSame( 'edited', $rows[0]['action'] );
		$this->assertSame( 'template', $rows[0]['object_type'] );
		$this->assertSame( (string) $id, (string) $rows[0]['object_id'] );
		$this->assertSame( array( 'content' ), $rows[0]['data']['changed'] );
		$this->assertSame( 'one', $rows[0]['data']['diff']['content']['old'] );
		$this->assertSame( 'two', $rows[0]['data']['diff']['content']['new'] );
		$this->assertSame( get_stylesheet(), $rows[0]['data']['theme'] );
		$this->assertSame( 'single', $rows[0]['data']['slug'] );
	}

	public function test_the_first_save_of_a_template_part_is_created() {
		$this->item( 'wp_template_part' );
		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'created', $rows[0]['action'] );
		$this->assertSame( 'template_part', $rows[0]['object_type'] );
	}

	public function test_deleting_a_customised_template_the_theme_has_a_file_for_is_reset() {
		$file = get_block_file_template( get_stylesheet() . '//index', 'wp_template' );
		if ( null === $file ) {
			$this->markTestSkipped( 'The active theme has no index template file.' );
		}
		$id = $this->item( 'wp_template', array( 'post_name' => 'index' ) );
		$this->forget_buffer();
		wp_delete_post( $id, true );
		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'reset', $rows[0]['action'] );
	}

	public function test_deleting_a_template_the_theme_has_no_file_for_is_deleted() {
		$id = $this->item( 'wp_template', array( 'post_name' => 'perflog-nothing' ) );
		$this->forget_buffer();
		wp_delete_post( $id, true );
		$this->assertSame( array( 'deleted' ), array_column( $this->rows(), 'action' ) );
	}

	public function test_a_style_colour_change_is_a_json_diff_and_a_key_named_api_key_is_masked() {
		$id = $this->item( 'wp_global_styles', array( 'post_content' => '{"styles":{"color":{"text":"#000"}}}' ) );
		$this->forget_buffer();
		wp_update_post(
			array(
				'ID'           => $id,
				'post_content' => '{"styles":{"color":{"text":"#fff"}},"settings":{"api_key":"hunter2hunter2"}}',
			)
		);
		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'edited', $rows[0]['action'] );
		$this->assertSame( 'style', $rows[0]['object_type'] );
		$new = $rows[0]['data']['diff']['content']['new'];
		$this->assertStringContainsString( '#fff', $new );
		$this->assertStringContainsString( '[masked]', $new );
		$this->assertStringNotContainsString( 'hunter2', $new );
	}

	public function test_emptying_the_styles_is_a_reset() {
		$id = $this->item( 'wp_global_styles', array( 'post_content' => '{"styles":{"color":{"text":"#000"}}}' ) );
		$this->forget_buffer();
		wp_update_post(
			array(
				'ID'           => $id,
				'post_content' => '{"settings":{},"styles":{}}',
			)
		);
		$this->assertSame( array( 'reset' ), array_column( $this->rows(), 'action' ) );
	}

	public function test_a_pattern_created_and_deleted() {
		$id = $this->item( 'wp_block', array( 'post_title' => 'Hero' ) );
		wp_delete_post( $id, true );
		$rows = $this->rows();
		$this->assertSame( array( 'created', 'deleted' ), array_column( $rows, 'action' ) );
		$this->assertSame( 'pattern', $rows[0]['object_type'] );
		$this->assertArrayNotHasKey( 'theme', $rows[0]['data'] );
	}

	public function test_a_font_family_created_is_a_font() {
		$this->item( 'wp_font_family', array( 'post_title' => 'Inter' ) );
		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'created', $rows[0]['action'] );
		$this->assertSame( 'font', $rows[0]['object_type'] );
	}

	public function test_a_save_that_changes_nothing_records_nothing() {
		$id = $this->item( 'wp_template' );
		$this->forget_buffer();
		wp_update_post( array( 'ID' => $id ) );
		$this->assertSame( array(), $this->flushed_rows() );
	}

	public function test_a_70_kb_template_is_cut_with_both_hashes() {
		$id  = $this->item( 'wp_template' );
		$big = str_repeat( 'a', 70 * 1024 );
		$this->forget_buffer();
		wp_update_post(
			array(
				'ID'           => $id,
				'post_content' => $big,
			)
		);
		$pair = $this->rows()[0]['data']['diff']['content'];
		$this->assertSame( 65536, strlen( $pair['new'] ) );
		$this->assertSame( hash( 'sha256', $big ), $pair['new_sha256'] );
		$this->assertSame( hash( 'sha256', 'one' ), $pair['old_sha256'] );
	}
}
