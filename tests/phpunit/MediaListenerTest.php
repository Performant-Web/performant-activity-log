<?php
/**
 * Listeners\Media: files uploaded, edited and deleted (F1; issue #17).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

require_once __DIR__ . '/RecorderTestCase.php';

/**
 * Covers Listeners\Media.
 */
class MediaListenerTest extends RecorderTestCase {

	/**
	 * The administrator who makes the changes.
	 *
	 * @var int
	 */
	private int $admin;

	public function set_up() {
		parent::set_up();
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin );
		$this->forget_buffer();
	}

	public function test_upload_edit_alt_text_and_delete_are_four_events_in_order() {
		$id = $this->attachment( 'Sunset' );
		wp_update_post(
			array(
				'ID'           => $id,
				'post_title'   => 'Sunrise',
				'post_excerpt' => 'A caption',
			)
		);
		update_post_meta( $id, '_wp_attachment_image_alt', 'An orange sky' );
		wp_delete_attachment( $id, true );
		$rows = array_reverse( $this->flushed_rows() );

		$this->assertSame(
			array(
				array( 'media', 'uploaded', 'Uploaded sunset.jpg', 'attachment', (string) $id, $this->admin, 'sunset.jpg', 'image/jpeg' ),
				array( 'media', 'edited', 'Edited media “Sunrise”', 'attachment', (string) $id, $this->admin, 'sunset.jpg', 'image/jpeg' ),
				array( 'media', 'edited', 'Edited media “Sunrise”', 'attachment', (string) $id, $this->admin, 'sunset.jpg', 'image/jpeg' ),
				array( 'media', 'deleted', 'Deleted media “Sunrise” permanently', 'attachment', (string) $id, $this->admin, 'sunset.jpg', 'image/jpeg' ),
			),
			array_map( array( $this, 'shape' ), $rows )
		);
		$this->assertEquals(
			array(
				'post_title'   => array(
					'old' => 'Sunset',
					'new' => 'Sunrise',
				),
				'post_excerpt' => array(
					'old' => '',
					'new' => 'A caption',
				),
			),
			$rows[1]['data']['diff']
		);
		$this->assertEquals(
			array(
				'alt' => array(
					'old' => '',
					'new' => 'An orange sky',
				),
			),
			$rows[2]['data']['diff']
		);
	}

	public function test_changing_and_deleting_the_alt_text_keeps_the_old_value() {
		$id = $this->attachment( 'Dog' );
		update_post_meta( $id, '_wp_attachment_image_alt', 'A dog' );
		$this->forget_buffer();
		update_post_meta( $id, '_wp_attachment_image_alt', 'A brown dog' );
		delete_post_meta( $id, '_wp_attachment_image_alt' );
		$rows = array_reverse( $this->flushed_rows() );

		$this->assertCount( 2, $rows );
		$this->assertEquals(
			array(
				'old' => 'A dog',
				'new' => 'A brown dog',
			),
			$rows[0]['data']['diff']['alt']
		);
		$this->assertEquals(
			array(
				'old' => 'A brown dog',
				'new' => '',
			),
			$rows[1]['data']['diff']['alt']
		);
	}

	public function test_a_save_with_no_change_in_title_caption_or_description_records_nothing() {
		$id = $this->attachment( 'Same' );
		wp_update_post(
			array(
				'ID'          => $id,
				'post_parent' => self::factory()->post->create(),
			)
		);
		$this->forget_buffer();
		wp_update_post(
			array(
				'ID'         => $id,
				'post_title' => 'Same',
			)
		);

		$this->assertSame( array(), $this->flushed_rows() );
	}

	public function test_a_description_change_is_diffed() {
		$id = $this->attachment( 'Doc' );
		$this->forget_buffer();
		wp_update_post(
			array(
				'ID'           => $id,
				'post_content' => 'Longer words',
			)
		);
		$rows = $this->flushed_rows();

		$this->assertCount( 1, $rows );
		$this->assertSame( array( 'post_content' ), array_keys( $rows[0]['data']['diff'] ) );
	}

	public function test_an_empty_title_reads_as_the_file_name() {
		$id = $this->attachment( '' );
		wp_delete_attachment( $id, true );

		$this->assertSame( 'Deleted media “sunset.jpg” permanently', $this->flushed_rows()[0]['summary'] );
	}

	public function test_alt_text_on_a_post_that_is_not_an_attachment_records_nothing() {
		$id = self::factory()->post->create();
		$this->forget_buffer();
		update_post_meta( $id, '_wp_attachment_image_alt', 'Not media' );

		$this->assertSame( array(), $this->flushed_rows() );
	}

	/**
	 * An image attachment, created as wp_insert_attachment() does for an upload.
	 *
	 * @param string $title Its title.
	 * @return int
	 */
	private function attachment( string $title ): int {
		return (int) wp_insert_attachment(
			array(
				'post_title'     => $title,
				'post_mime_type' => 'image/jpeg',
				'post_status'    => 'inherit',
			),
			'2026/12/sunset.jpg'
		);
	}

	/**
	 * The fields the issue lists, plus who.
	 *
	 * @param array<string, mixed> $row A row.
	 * @return array<int, mixed>
	 */
	private function shape( array $row ): array {
		return array( $row['type'], $row['action'], $row['summary'], $row['object_type'], $row['object_id'], $row['user_id'], $row['data']['file'], $row['data']['mime'] );
	}
}
