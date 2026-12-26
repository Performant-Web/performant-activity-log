<?php
/**
 * Posts, pages and custom post types created, edited, published, trashed and deleted, as `content`
 * events with a before/after diff.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Listeners;

/**
 * Turns WordPress's post hooks into events (F1). A save is seen in three steps: the status
 * transition, then `post_updated` with the post before and after (updates only), then the
 * `wp_insert_post` action, where one event is chosen and recorded. Saves nest (a save_post callback
 * may save the same post again), so each save is a frame on a stack per post. Everything happens in
 * memory: no query of ours until the recorder's INSERT at shutdown.
 */
final class Content {

	/** Bytes kept of a long value (SPEC §11 decision 4). */
	public const MAX_BYTES = 65536;

	/** Fields whose values are kept in `diff`. */
	private const DIFFED = array( 'post_title', 'post_content', 'post_status', 'post_name' );

	/** Fields that change on every save, or are not post data. */
	private const IGNORED = array( 'post_modified', 'post_modified_gmt', 'filter' );

	/** Post types with events of their own (WooCommerce, media, the Site Editor's: F13). */
	private const EXCLUDED_TYPE = '/^(?:product|shop_order.*|attachment|wp_template|wp_template_part|wp_global_styles|wp_block|wp_font_family|wp_font_face)$/';

	/** The zero date WordPress gives a draft whose date floats. */
	private const NO_DATE = '0000-00-00 00:00:00';

	/**
	 * Saves in progress, by post ID: each frame has `kind`, and `old_status` or `changed`/`diff`.
	 *
	 * @var array<int, array<int, array<string, mixed>>>
	 */
	private array $saves = array();

	/**
	 * Hook up. Adding the hooks costs no query.
	 */
	public function hook(): void {
		add_action( 'transition_post_status', array( $this, 'transition' ), 10, 3 );
		add_action( 'post_updated', array( $this, 'updated' ), 10, 3 );
		// Late, so a save nested in a save_post or wp_insert_post callback is recorded first.
		add_action( 'wp_insert_post', array( $this, 'saved' ), 999, 2 );
		add_action( 'before_delete_post', array( $this, 'deleted' ), 10, 2 );
	}

	/**
	 * A save starts: note which event its status change makes.
	 *
	 * @param mixed $new_status The status being saved.
	 * @param mixed $old_status The status before, or 'new'.
	 * @param mixed $post       The post as saved.
	 */
	public function transition( $new_status, $old_status, $post ): void {
		if ( ! self::is_tracked( $post ) ) {
			return;
		}
		$new  = (string) $new_status;
		$old  = (string) $old_status;
		$kind = '';
		if ( 'publish' === $new && 'publish' !== $old ) {
			$kind = 'published';
		} elseif ( 'new' === $old || 'auto-draft' === $old ) {
			$kind = 'created';
		} elseif ( 'trash' === $new && 'trash' !== $old ) {
			$kind = 'trashed';
		}
		$this->saves[ $post->ID ][] = array(
			'kind'       => $kind,
			'old_status' => $old,
		);
	}

	/**
	 * An update: compare the post before and after.
	 *
	 * @param mixed $post_id The post.
	 * @param mixed $after   The post after the save.
	 * @param mixed $before  The post before the save.
	 */
	public function updated( $post_id, $after, $before ): void {
		$id = (int) $post_id;
		if ( empty( $this->saves[ $id ] ) || ! $after instanceof \WP_Post || ! $before instanceof \WP_Post ) {
			return;
		}
		$top                                    = array_key_last( $this->saves[ $id ] );
		$this->saves[ $id ][ $top ]['compared'] = self::compare( get_object_vars( $before ), get_object_vars( $after ) );
	}

	/**
	 * A save ends: record its one event, or nothing.
	 *
	 * @param mixed $post_id The post.
	 * @param mixed $post    The post as saved.
	 */
	public function saved( $post_id, $post ): void {
		$id    = (int) $post_id;
		$frame = empty( $this->saves[ $id ] ) ? null : array_pop( $this->saves[ $id ] );
		if ( empty( $this->saves[ $id ] ) ) {
			unset( $this->saves[ $id ] );
		}
		if ( null === $frame || ! $post instanceof \WP_Post ) {
			return;
		}
		$compared = $frame['compared'] ?? null;
		if ( null === $compared && 'published' === $frame['kind'] && 'new' !== $frame['old_status'] ) {
			// wp_publish_post() (a scheduled post, by cron) fires no post_updated: only the status changed.
			$compared = array(
				'changed' => array( 'post_status' ),
				'diff'    => array( 'post_status' => self::pair( $frame['old_status'], 'publish' ) ),
			);
		}
		$kind = '' !== $frame['kind'] ? $frame['kind'] : ( null !== $compared && array() !== $compared['changed'] ? 'edited' : '' );
		if ( '' === $kind ) {
			return;
		}
		$data = array( 'post_type' => $post->post_type );
		if ( in_array( $kind, array( 'edited', 'published' ), true ) && null !== $compared ) {
			$data += $compared;
		}
		self::record( $kind, $post, $data );
	}

	/**
	 * A post is about to be deleted for good; it can still be read.
	 *
	 * @param mixed $post_id The post.
	 * @param mixed $post    The post.
	 */
	public function deleted( $post_id, $post = null ): void {
		if ( self::is_tracked( $post ) ) {
			self::record( 'deleted', $post, array( 'post_type' => $post->post_type ) );
		}
	}

	/**
	 * Whether a post's changes are content events: a post type with an admin UI, not one with its own
	 * events, and not a revision, an autosave or an auto-draft.
	 *
	 * @param mixed $post The post.
	 * @return bool
	 * @phpstan-assert-if-true \WP_Post $post
	 */
	private static function is_tracked( $post ): bool {
		if ( ! $post instanceof \WP_Post || 'auto-draft' === $post->post_status || 1 === preg_match( self::EXCLUDED_TYPE, $post->post_type ) ) {
			return false;
		}
		$type = get_post_type_object( $post->post_type );
		return null !== $type && $type->show_ui && ! wp_is_post_revision( $post ) && ! wp_is_post_autosave( $post );
	}

	/**
	 * The fields that differ, and the before/after values of the text fields among them.
	 *
	 * @param array<string, mixed> $before The post's fields before.
	 * @param array<string, mixed> $after  The post's fields after.
	 * @return array{changed: string[], diff: array<string, array<string, mixed>>}
	 */
	private static function compare( array $before, array $after ): array {
		$changed = array();
		$diff    = array();
		foreach ( $after as $field => $value ) {
			$old = is_scalar( $before[ $field ] ?? null ) ? (string) $before[ $field ] : '';
			$new = is_scalar( $value ) ? (string) $value : '';
			if ( $old === $new || in_array( $field, self::IGNORED, true ) || self::is_floating_date( $field, $before, $after ) ) {
				continue;
			}
			$changed[] = $field;
			if ( in_array( $field, self::DIFFED, true ) ) {
				$diff[ $field ] = self::pair( $old, $new );
			}
		}
		return array(
			'changed' => $changed,
			'diff'    => $diff,
		);
	}

	/**
	 * Whether a field is the date of a draft whose date floats: WordPress sets it to now on every
	 * save, so it is not a change anyone made.
	 *
	 * @param string               $field  Field name.
	 * @param array<string, mixed> $before The post's fields before.
	 * @param array<string, mixed> $after  The post's fields after.
	 * @return bool
	 */
	private static function is_floating_date( string $field, array $before, array $after ): bool {
		return 'post_date' === $field && self::NO_DATE === ( $before['post_date_gmt'] ?? '' ) && self::NO_DATE === ( $after['post_date_gmt'] ?? '' );
	}

	/**
	 * Old and new values, each cut to MAX_BYTES; a cut adds the hashes of both full values.
	 *
	 * @param string $before The value before.
	 * @param string $after  The value after.
	 * @return array<string, mixed>
	 */
	public static function pair( string $before, string $after ): array {
		$pair = array(
			'old' => self::cut( $before ),
			'new' => self::cut( $after ),
		);
		if ( $pair['old'] !== $before || $pair['new'] !== $after ) {
			$pair['old_sha256'] = hash( 'sha256', $before );
			$pair['new_sha256'] = hash( 'sha256', $after );
			$pair['truncated']  = true;
		}
		return $pair;
	}

	/**
	 * The first MAX_BYTES of a value, never cutting a UTF-8 character in half.
	 *
	 * @param string $value The value.
	 * @return string
	 */
	public static function cut( string $value ): string {
		if ( strlen( $value ) <= self::MAX_BYTES ) {
			return $value;
		}
		$length = self::MAX_BYTES;
		// Step back over continuation bytes (10xxxxxx): the character at the cut starts earlier.
		while ( $length > 0 && 0x80 === ( ord( $value[ $length ] ) & 0xC0 ) ) {
			--$length;
		}
		return substr( $value, 0, $length );
	}

	/**
	 * Record a content event.
	 *
	 * @param string               $action created, edited, published, trashed or deleted.
	 * @param \WP_Post             $post   The post.
	 * @param array<string, mixed> $data   Details.
	 */
	private static function record( string $action, \WP_Post $post, array $data ): void {
		$type    = get_post_type_object( $post->post_type );
		$label   = null !== $type ? (string) $type->labels->singular_name : $post->post_type;
		$label   = function_exists( 'mb_strtolower' ) ? mb_strtolower( $label, 'UTF-8' ) : strtolower( $label );
		$title   = '' !== trim( $post->post_title ) ? $post->post_title : __( '(no title)', 'performant-activity-log' );
		$formats = array(
			/* translators: 1: post type name, lower case, 2: post title. */
			'created'   => __( 'Created %1$s “%2$s”', 'performant-activity-log' ),
			/* translators: 1: post type name, lower case, 2: post title. */
			'edited'    => __( 'Edited %1$s “%2$s”', 'performant-activity-log' ),
			/* translators: 1: post type name, lower case, 2: post title. */
			'published' => __( 'Published %1$s “%2$s”', 'performant-activity-log' ),
			/* translators: 1: post type name, lower case, 2: post title. */
			'trashed'   => __( 'Moved %1$s “%2$s” to the trash', 'performant-activity-log' ),
			/* translators: 1: post type name, lower case, 2: post title. */
			'deleted'   => __( 'Deleted %1$s “%2$s” permanently', 'performant-activity-log' ),
		);
		perflog_record(
			array(
				'type'        => 'content',
				'action'      => $action,
				'summary'     => sprintf( $formats[ $action ], $label, $title ),
				'object_type' => 'post',
				'object_id'   => $post->ID,
				'data'        => $data,
			)
		);
	}
}
