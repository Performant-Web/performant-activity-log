<?php
/**
 * The media library: files uploaded, their title, caption, description and alt text edited, and
 * files deleted, as `media` events.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Listeners;

/**
 * Turns WordPress's attachment hooks into events (F1). Values are read from what WordPress already
 * has in memory where it can: the file name as WordPress stores it, and the old alt text just before
 * WordPress writes the new one (its meta cache is loaded then). Image edits in the media editor are
 * not recorded.
 */
final class Media {

	/** The meta key of an image's alt text. */
	private const ALT = '_wp_attachment_image_alt';

	/** The meta key of the attachment's file, relative to the uploads folder. */
	private const FILE = '_wp_attached_file';

	/** Fields compared on an edit. */
	private const FIELDS = array( 'post_title', 'post_excerpt', 'post_content' );

	/**
	 * File names seen as WordPress wrote or read them, by attachment ID.
	 *
	 * @var array<int, string>
	 */
	private array $files = array();

	/**
	 * Alt text before a write in progress, by attachment ID.
	 *
	 * @var array<int, string>
	 */
	private array $old_alt = array();

	/**
	 * Attachments being deleted: WordPress deletes their meta too, which is not an edit.
	 *
	 * @var array<int, true>
	 */
	private array $deleting = array();

	/**
	 * Hook up. Adding the hooks costs no query.
	 */
	public function hook(): void {
		add_action( 'add_attachment', array( $this, 'uploaded' ) );
		add_action( 'attachment_updated', array( $this, 'updated' ), 10, 3 );
		add_action( 'delete_attachment', array( $this, 'deleted' ), 10, 2 );
		foreach ( array( 'add', 'update', 'delete' ) as $verb ) {
			add_action( "{$verb}_post_meta", array( $this, 'before_meta' ), 10, 3 );
		}
		foreach ( array( 'added', 'updated', 'deleted' ) as $verb ) {
			add_action( "{$verb}_post_meta", array( $this, 'after_meta' ), 10, 4 );
		}
	}

	/**
	 * A file was added to the library.
	 *
	 * @param mixed $post_id The attachment.
	 */
	public function uploaded( $post_id ): void {
		$post = get_post( (int) $post_id );
		if ( $post instanceof \WP_Post && 'attachment' === $post->post_type ) {
			$file = $this->file( $post );
			/* translators: %s: file name. */
			$this->record( 'uploaded', $post, sprintf( __( 'Uploaded %s', 'performant-activity-log' ), $file ) );
		}
	}

	/**
	 * An attachment was saved: record an edit when its title, caption or description changed.
	 *
	 * @param mixed $post_id The attachment.
	 * @param mixed $after   The attachment after the save.
	 * @param mixed $before  The attachment before the save.
	 */
	public function updated( $post_id, $after, $before ): void {
		if ( ! $after instanceof \WP_Post || ! $before instanceof \WP_Post ) {
			return;
		}
		$diff = array();
		foreach ( self::FIELDS as $field ) {
			$old = (string) $before->$field;
			$new = (string) $after->$field;
			if ( $old !== $new ) {
				$diff[ $field ] = Content::pair( $old, $new );
			}
		}
		if ( array() !== $diff ) {
			$this->record( 'edited', $after, $this->edited_summary( $after ), array( 'diff' => $diff ) );
		}
	}

	/**
	 * An attachment is about to be deleted for good; it can still be read.
	 *
	 * @param mixed $post_id The attachment.
	 * @param mixed $post    The attachment.
	 */
	public function deleted( $post_id, $post = null ): void {
		$post = $post instanceof \WP_Post ? $post : get_post( (int) $post_id );
		if ( $post instanceof \WP_Post ) {
			$this->deleting[ $post->ID ] = true;
			/* translators: %s: media title, or its file name when it has none. */
			$this->record( 'deleted', $post, sprintf( __( 'Deleted media “%s” permanently', 'performant-activity-log' ), $this->title( $post ) ) );
		}
	}

	/**
	 * Before WordPress writes an attachment's alt text: keep the old value and the file name. An
	 * update has just loaded the meta cache to compare the values, so the read costs no query; an
	 * add has no old value.
	 *
	 * @param mixed $first     The meta ID(s), or the object ID for add_post_meta.
	 * @param mixed $object_id The post, or the meta key for add_post_meta.
	 * @param mixed $meta_key  The meta key, or the value for add_post_meta.
	 */
	public function before_meta( $first, $object_id, $meta_key ): void {
		if ( 'add_post_meta' === current_action() ) {
			// add_post_meta passes (object ID, key, value).
			$meta_key  = $object_id;
			$object_id = $first;
		}
		$id = (int) $object_id;
		if ( self::ALT !== $meta_key || $id <= 0 || isset( $this->deleting[ $id ] ) ) {
			return;
		}
		if ( 'add_post_meta' === current_action() && false === wp_cache_get( $id, 'post_meta' ) ) {
			$this->old_alt[ $id ] = '';
			return;
		}
		$this->old_alt[ $id ] = self::text( get_post_meta( $id, self::ALT, true ) );
		$file                 = wp_basename( self::text( get_post_meta( $id, self::FILE, true ) ) );
		if ( '' !== $file ) {
			$this->files[ $id ] = $file;
		}
	}

	/**
	 * After WordPress wrote a meta value: note a file name, or record an alt text change.
	 *
	 * @param mixed $meta_id    The meta ID(s).
	 * @param mixed $object_id  The post.
	 * @param mixed $meta_key   The meta key.
	 * @param mixed $meta_value The value written (or deleted).
	 */
	public function after_meta( $meta_id, $object_id, $meta_key, $meta_value ): void {
		$id = (int) $object_id;
		if ( self::FILE === $meta_key && 'deleted_post_meta' !== current_action() ) {
			$this->files[ $id ] = wp_basename( self::text( $meta_value ) );
			return;
		}
		if ( self::ALT !== $meta_key || $id <= 0 || isset( $this->deleting[ $id ] ) ) {
			return;
		}
		$old = $this->old_alt[ $id ] ?? '';
		unset( $this->old_alt[ $id ] );
		$new  = 'deleted_post_meta' === current_action() ? '' : self::text( $meta_value );
		$post = get_post( $id );
		if ( $old !== $new && $post instanceof \WP_Post && 'attachment' === $post->post_type ) {
			$this->record( 'edited', $post, $this->edited_summary( $post ), array( 'diff' => array( 'alt' => Content::pair( $old, $new ) ) ) );
		}
	}

	/**
	 * "Edited media “<title>”".
	 *
	 * @param \WP_Post $post The attachment.
	 * @return string
	 */
	private function edited_summary( \WP_Post $post ): string {
		/* translators: %s: media title, or its file name when it has none. */
		return sprintf( __( 'Edited media “%s”', 'performant-activity-log' ), $this->title( $post ) );
	}

	/**
	 * The attachment's title, or its file name when the title is empty.
	 *
	 * @param \WP_Post $post The attachment.
	 * @return string
	 */
	private function title( \WP_Post $post ): string {
		return '' !== trim( $post->post_title ) ? $post->post_title : $this->file( $post );
	}

	/**
	 * The attachment file's base name: as WordPress wrote it this request, or as it stores it.
	 *
	 * @param \WP_Post $post The attachment.
	 * @return string
	 */
	private function file( \WP_Post $post ): string {
		if ( ! isset( $this->files[ $post->ID ] ) ) {
			$this->files[ $post->ID ] = wp_basename( self::text( get_post_meta( $post->ID, self::FILE, true ) ) );
		}
		return $this->files[ $post->ID ];
	}

	/**
	 * A meta value as text: scalars as they are, anything else as nothing.
	 *
	 * @param mixed $value The value.
	 * @return string
	 */
	private static function text( $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * Record a media event.
	 *
	 * @param string               $action  uploaded, edited or deleted.
	 * @param \WP_Post             $post    The attachment.
	 * @param string               $summary The summary.
	 * @param array<string, mixed> $data    Details beyond the file and its type.
	 */
	private function record( string $action, \WP_Post $post, string $summary, array $data = array() ): void {
		perflog_record(
			array(
				'type'        => 'media',
				'action'      => $action,
				'summary'     => $summary,
				'object_type' => 'attachment',
				'object_id'   => $post->ID,
				'data'        => array(
					'file' => $this->file( $post ),
					'mime' => $post->post_mime_type,
				) + $data,
			)
		);
	}
}
