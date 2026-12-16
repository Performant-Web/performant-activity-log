<?php
/**
 * The log screen's before/after diffs (SPEC §6 F2; issue #29).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use Performant\ActivityLog\Admin\LogDiff;
use Performant\ActivityLog\Listeners\Content;
use Performant\ActivityLog\Masker;
use WP_UnitTestCase;

/**
 * Covers Admin\LogDiff.
 */
class LogDiffTest extends WP_UnitTestCase {

	public function test_content_event_has_a_table_per_changed_field_and_none_for_an_unchanged_one(): void {
		list( $html, $rest ) = LogDiff::split(
			self::row(
				'content',
				array(
					'post_type' => 'page',
					'changed'   => array( 'post_title', 'post_content' ),
					'diff'      => array(
						'post_title'   => Content::pair( 'The quick brown fox', 'The quick red fox' ),
						'post_content' => Content::pair( "First line\nJumps over the lazy dog", "First line\nJumps over the sleepy dog" ),
						'post_status'  => Content::pair( 'publish', 'publish' ),
					),
				)
			)
		);

		$this->assertSame( 2, substr_count( $html, '<table class=\'diff' ) );
		$this->assertStringContainsString( '<caption class=\'diff-title\'>Title</caption>', $html );
		$this->assertStringContainsString( '<caption class=\'diff-title\'>Content</caption>', $html );
		$this->assertStringNotContainsString( 'Status', $html );
		$this->assertStringContainsString( '<del>brown</del>', $html );
		$this->assertStringContainsString( '<ins>red</ins>', $html );
		$this->assertStringContainsString( '<del>lazy</del>', $html );
		$this->assertStringContainsString( '<ins>sleepy</ins>', $html );
		$this->assertSame(
			array(
				'post_type' => 'page',
				'changed'   => array( 'post_title', 'post_content' ),
			),
			$rest,
			'The diff leaves the list; every other key stays.'
		);
	}

	public function test_media_fields_have_their_media_names(): void {
		list( $html ) = LogDiff::split(
			self::row(
				'media',
				array(
					'diff' => array(
						'post_excerpt' => Content::pair( 'Old caption', 'New caption' ),
						'post_content' => Content::pair( 'Old description', 'New description' ),
						'alt'          => Content::pair( 'Old alt', 'New alt' ),
					),
				)
			)
		);

		foreach ( array( 'Caption', 'Description', 'Alternative text' ) as $label ) {
			$this->assertStringContainsString( "<caption class='diff-title'>$label</caption>", $html );
		}
	}

	public function test_settings_arrays_are_diffed_as_pretty_json_and_masked_values_stay_masked(): void {
		list( $html, $rest ) = LogDiff::split(
			self::row(
				'setting',
				array(
					'old' => array(
						'mode'    => 'test',
						'api_key' => Masker::MASK,
					),
					'new' => array(
						'mode'    => 'live',
						'api_key' => Masker::MASK,
					),
				)
			)
		);

		$this->assertStringContainsString( '<caption class=\'diff-title\'>my_plugin_options</caption>', $html );
		$this->assertStringContainsString( '<del>test</del>', $html );
		$this->assertStringContainsString( '<ins>live</ins>', $html );
		$this->assertMatchesRegularExpression( '/&quot;api_key&quot;: &quot;\[masked\]&quot;/', $html, 'Pretty JSON, one key a line; the mask as stored.' );
		$this->assertSame( array(), $rest );
	}

	public function test_a_secret_option_with_both_sides_masked_stays_in_the_list(): void {
		$data = array(
			'old' => Masker::MASK,
			'new' => Masker::MASK,
		);

		list( $html, $rest ) = LogDiff::split( self::row( 'setting', $data ) );

		$this->assertSame( '', $html );
		$this->assertSame( $data, $rest );
	}

	public function test_a_truncated_pair_shows_the_note_and_both_hashes(): void {
		$old  = str_repeat( 'a', Content::MAX_BYTES ) . 'old tail';
		$new  = str_repeat( 'a', Content::MAX_BYTES ) . 'new tail';
		$pair = Content::pair( $old, $new );

		list( $html ) = LogDiff::split( self::row( 'content', array( 'diff' => array( 'post_content' => $pair ) ) ) );

		$this->assertStringContainsString( 'Only the first 64 KB is stored; the full values differ (SHA-256 shown).', $html );
		$this->assertStringContainsString( hash( 'sha256', $old ), $html );
		$this->assertStringContainsString( hash( 'sha256', $new ), $html );
		$this->assertStringContainsString( 'Content', $html, 'The field is named although its stored parts are equal.' );
	}

	public function test_an_oversized_settings_side_shows_its_size(): void {
		$data = array(
			'old' => 'small',
			'new' => array(
				'sha256'    => str_repeat( 'f', 64 ),
				'bytes'     => 70000,
				'truncated' => true,
			),
		);

		list( $html ) = LogDiff::split( self::row( 'setting', $data ) );

		$this->assertStringContainsString( 'Too large to store (70,000 bytes)', $html );
		$this->assertStringContainsString( '<pre>small</pre>', $html );
		$this->assertStringNotContainsString( '<table', $html );
	}

	public function test_script_in_old_or_new_values_is_escaped(): void {
		list( $html ) = LogDiff::split(
			self::row(
				'content',
				array(
					'diff' => array(
						'post_title'   => Content::pair( '<script>alert(1)</script> one', '<script>alert(2)</script> two' ),
						'<b>field</b>' => Content::pair( 'plain', '<img src=x onerror=alert(3)>' ),
					),
				)
			)
		);

		$change           = array(
			'old' => array( '<script>x</script>' ),
			'new' => '<script>y</script>',
		);
		list( $settings ) = LogDiff::split( self::row( 'setting', $change ) );

		foreach ( array( $html, $settings ) as $markup ) {
			$this->assertStringNotContainsString( '<script', $markup );
			$this->assertStringNotContainsString( '<img', $markup );
			$this->assertStringNotContainsString( '<b>', $markup );
		}
		$this->assertStringContainsString( '&lt;script&gt;', $html );
		$this->assertStringContainsString( '&lt;script&gt;', $settings );
	}

	public function test_data_without_pairs_is_left_as_it_is(): void {
		$data = array(
			'file' => 'photo.jpg',
			'diff' => array( 'post_title' => 'not a pair' ),
			'new'  => 'added option',
		);

		$this->assertSame( array( '', $data ), LogDiff::split( self::row( 'setting', $data ) ) );
	}

	public function test_a_deleted_users_heir_is_shown_by_their_current_login(): void {
		$heir = self::factory()->user->create( array( 'user_login' => 'heir_now' ) );

		list( , $rest ) = LogDiff::split( self::deleted( array( 'reassigned_to_id' => $heir ) ) );

		$this->assertSame( array( 'reassigned_to' => 'heir_now' ), $rest );
	}

	public function test_an_heir_who_no_longer_exists_is_a_deleted_user(): void {
		list( , $rest ) = LogDiff::split( self::deleted( array( 'reassigned_to_id' => PHP_INT_MAX ) ) );

		$this->assertSame( array( 'reassigned_to' => 'a deleted user' ), $rest );
	}

	public function test_content_deleted_with_its_user_has_no_heir(): void {
		list( , $rest ) = LogDiff::split( self::deleted( array( 'reassigned_to_id' => 0 ) ) );

		$this->assertSame( array(), $rest );
	}

	/**
	 * A user's `deleted` event.
	 *
	 * @param array<string, mixed> $data Data.
	 * @return array<string, mixed>
	 */
	private static function deleted( array $data ): array {
		return array(
			'type'      => 'user',
			'action'    => 'deleted',
			'object_id' => '42',
			'data'      => $data,
		);
	}

	/**
	 * An event row as Store::query() returns it.
	 *
	 * @param string               $type Event type.
	 * @param array<string, mixed> $data Event data.
	 * @return array<string, mixed>
	 */
	private static function row( string $type, array $data ): array {
		return array(
			'type'      => $type,
			'object_id' => 'my_plugin_options',
			'data'      => $data,
		);
	}
}
