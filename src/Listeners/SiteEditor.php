<?php
/**
 * The Site Editor's templates, template parts, global styles, patterns and fonts, as `site_editor`
 * events (F13).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Listeners;

use Performant\ActivityLog\Masker;
use Performant\ActivityLog\ValueMasker;

/**
 * Core stores these items as posts, so the hooks are the post hooks; `Listeners\Content` gives the
 * same post types up (SPEC §7). Everything happens in memory: no query of ours until the recorder's
 * INSERT at shutdown. The before/after values come from `post_updated`, the same read Content makes.
 */
final class SiteEditor {

	/** Post type to the event's object type. */
	private const OBJECTS = array(
		'wp_template'      => 'template',
		'wp_template_part' => 'template_part',
		'wp_global_styles' => 'style',
		'wp_block'         => 'pattern',
		'wp_font_family'   => 'font',
		'wp_font_face'     => 'font',
	);

	/** Post fields diffed, and the name each has in `changed` and `diff`. */
	private const FIELDS = array(
		'post_title'   => 'title',
		'post_content' => 'content',
		'post_status'  => 'status',
	);

	/**
	 * Hook up. Adding the hooks costs no query.
	 */
	public function hook(): void {
		add_action( 'post_updated', array( $this, 'updated' ), 10, 3 );
		add_action( 'wp_insert_post', array( $this, 'inserted' ), 999, 3 );
		add_action( 'before_delete_post', array( $this, 'deleted' ), 10, 2 );
	}

	/**
	 * An update: compare the item before and after.
	 *
	 * @param mixed $post_id The post.
	 * @param mixed $after   The post after the save.
	 * @param mixed $before  The post before the save.
	 */
	public function updated( $post_id, $after, $before ): void {
		if ( ! $after instanceof \WP_Post || ! $before instanceof \WP_Post || ! self::is_tracked( $after ) ) {
			return;
		}
		if ( 'auto-draft' === $before->post_status ) {
			self::record( 'created', $after, array() );
			return;
		}
		if ( 'wp_global_styles' === $after->post_type ) {
			$this->style_updated( $before, $after );
			return;
		}
		$changed = array();
		$diff    = array();
		foreach ( self::FIELDS as $field => $name ) {
			if ( (string) $before->$field !== (string) $after->$field ) {
				$changed[]     = $name;
				$diff[ $name ] = Content::pair( (string) $before->$field, (string) $after->$field );
			}
		}
		if ( array() !== $changed ) {
			self::record(
				'edited',
				$after,
				array(
					'changed' => $changed,
					'diff'    => $diff,
				)
			);
		}
	}

	/**
	 * A first save: a new item (an update is `updated()`'s).
	 *
	 * @param mixed $post_id The post.
	 * @param mixed $post    The post as saved.
	 * @param mixed $update  Whether it updated an existing post.
	 */
	public function inserted( $post_id, $post, $update = false ): void {
		if ( ! $update && $post instanceof \WP_Post && self::is_tracked( $post ) ) {
			self::record( 'created', $post, array() );
		}
	}

	/**
	 * An item is about to be deleted for good; it can still be read. A template or part whose theme
	 * has a file of that slug is a reset: the theme's version takes over again.
	 *
	 * @param mixed $post_id The post.
	 * @param mixed $post    The post.
	 */
	public function deleted( $post_id, $post = null ): void {
		if ( ! $post instanceof \WP_Post || ! self::is_tracked( $post ) ) {
			return;
		}
		self::record( self::has_theme_file( $post ) ? 'reset' : 'deleted', $post, array() );
	}

	/**
	 * A global styles save: a diff of the masked JSON, or a reset when it empties the styles.
	 *
	 * @param \WP_Post $before The post before.
	 * @param \WP_Post $after  The post after.
	 */
	private function style_updated( \WP_Post $before, \WP_Post $after ): void {
		$old = self::masked_json( $before->post_content );
		$new = self::masked_json( $after->post_content );
		if ( $old === $new ) {
			return;
		}
		if ( self::is_empty_style( $after->post_content ) && ! self::is_empty_style( $before->post_content ) ) {
			self::record( 'reset', $after, array() );
			return;
		}
		self::record(
			'edited',
			$after,
			array(
				'changed' => array( 'content' ),
				'diff'    => array( 'content' => Content::pair( $old, $new ) ),
			)
		);
	}

	/**
	 * Whether a post is a Site Editor item whose changes are recorded here.
	 *
	 * @param \WP_Post $post The post.
	 * @return bool
	 */
	private static function is_tracked( \WP_Post $post ): bool {
		return isset( self::OBJECTS[ $post->post_type ] ) && 'auto-draft' !== $post->post_status;
	}

	/**
	 * The settings and styles of a global styles JSON, keys and values masked, as one JSON text. Text
	 * that does not decode is kept as it is.
	 *
	 * @param string $content The post content.
	 * @return string
	 */
	private static function masked_json( string $content ): string {
		$data = json_decode( $content, true );
		if ( ! is_array( $data ) ) {
			return $content;
		}
		$kept = array(
			'settings' => $data['settings'] ?? array(),
			'styles'   => $data['styles'] ?? array(),
		);
		$json = wp_json_encode( ValueMasker::mask( Masker::mask_array( $kept ) ) );
		return false === $json ? '' : $json;
	}

	/**
	 * Whether a global styles JSON has no settings and no styles.
	 *
	 * @param string $content The post content.
	 * @return bool
	 */
	private static function is_empty_style( string $content ): bool {
		$data = json_decode( $content, true );
		return is_array( $data ) && empty( $data['settings'] ) && empty( $data['styles'] );
	}

	/**
	 * The theme (its stylesheet slug) a template, part or style belongs to, or ''.
	 *
	 * @param \WP_Post $post The post.
	 * @return string
	 */
	private static function theme_slug( \WP_Post $post ): string {
		if ( ! in_array( $post->post_type, array( 'wp_template', 'wp_template_part', 'wp_global_styles' ), true ) ) {
			return '';
		}
		$terms = get_the_terms( $post, 'wp_theme' );
		return is_array( $terms ) && isset( $terms[0] ) ? $terms[0]->name : '';
	}

	/**
	 * Whether the theme still has a file for a customised template or part.
	 *
	 * @param \WP_Post $post The post.
	 * @return bool
	 */
	private static function has_theme_file( \WP_Post $post ): bool {
		$theme = self::theme_slug( $post );
		if ( '' === $theme || ! in_array( $post->post_type, array( 'wp_template', 'wp_template_part' ), true ) || ! function_exists( 'get_block_file_template' ) ) {
			return false;
		}
		return null !== get_block_file_template( $theme . '//' . $post->post_name, $post->post_type );
	}

	/**
	 * Record a site_editor event.
	 *
	 * @param string               $action created, edited, deleted or reset.
	 * @param \WP_Post             $post   The item.
	 * @param array<string, mixed> $data   Details.
	 */
	private static function record( string $action, \WP_Post $post, array $data ): void {
		$object = self::OBJECTS[ $post->post_type ];
		$slug   = $post->post_name;
		$theme  = self::theme_slug( $post );
		$data   = array( 'slug' => $slug ) + $data;
		$name   = '';
		if ( '' !== $theme ) {
			$data['theme'] = $theme;
			$info          = wp_get_theme( $theme );
			$name          = $info->exists() ? (string) $info->get( 'Name' ) : $theme;
		}
		perflog_record(
			array(
				'type'        => 'site_editor',
				'action'      => $action,
				'summary'     => self::summary( $action, $post, $object, $name ),
				'object_type' => $object,
				'object_id'   => $post->ID,
				'data'        => $data,
			)
		);
	}

	/**
	 * The one-line summary of an event.
	 *
	 * @param string   $action The action.
	 * @param \WP_Post $post   The item.
	 * @param string   $kind   The object type.
	 * @param string   $theme  The theme's name, or ''.
	 * @return string
	 */
	private static function summary( string $action, \WP_Post $post, string $kind, string $theme ): string {
		$labels = array(
			'template'      => __( 'template', 'performant-activity-log' ),
			'template_part' => __( 'template part', 'performant-activity-log' ),
			'style'         => __( 'global styles', 'performant-activity-log' ),
			'pattern'       => __( 'pattern', 'performant-activity-log' ),
			'font'          => __( 'font', 'performant-activity-log' ),
		);
		$verbs  = array(
			'created' => __( 'Created', 'performant-activity-log' ),
			'edited'  => __( 'Edited', 'performant-activity-log' ),
			'deleted' => __( 'Deleted', 'performant-activity-log' ),
			'reset'   => __( 'Reset', 'performant-activity-log' ),
		);
		$text   = $verbs[ $action ] . ' ' . $labels[ $kind ];
		if ( 'style' !== $kind ) {
			$title = '' !== trim( $post->post_title ) ? $post->post_title : __( '(no title)', 'performant-activity-log' );
			$text .= ' “' . $title . '”';
		}
		return '' !== $theme ? $text . ' (' . $theme . ')' : $text;
	}
}
