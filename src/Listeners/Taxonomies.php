<?php
/**
 * Taxonomy terms: categories, tags and other terms created, edited and deleted, as `taxonomy` events.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Listeners;

/**
 * Turns WordPress's term hooks into events (F9). Only taxonomies with an admin screen (`show_ui`)
 * are recorded; menus (`nav_menu`) belong to F10. Term counts and term meta are not recorded, and
 * assigning terms to a post is part of that post's own event.
 */
final class Taxonomies {

	/** Fields whose changes are recorded, in the order `changed` lists them. */
	private const FIELDS = array( 'name', 'slug', 'description', 'parent' );

	/**
	 * The fields of terms about to be saved, by term ID. Read only when a term is saved.
	 *
	 * @var array<int, array<string, string>>
	 */
	private array $before = array();

	/**
	 * Hook up. Adding the hooks costs no query.
	 */
	public function hook(): void {
		add_action( 'created_term', array( $this, 'created' ), 10, 3 );
		add_action( 'edit_terms', array( $this, 'before_edit' ), 10, 2 );
		add_action( 'edited_term', array( $this, 'edited' ), 10, 3 );
		add_action( 'delete_term', array( $this, 'deleted' ), 10, 4 );
	}

	/**
	 * A term was created.
	 *
	 * @param mixed $term_id  The term.
	 * @param mixed $tt_id    Its taxonomy row (unused).
	 * @param mixed $taxonomy The taxonomy.
	 */
	public function created( $term_id, $tt_id = 0, $taxonomy = '' ): void {
		unset( $tt_id );
		$taxonomy = (string) $taxonomy;
		$term     = self::recordable( $taxonomy ) ? get_term( (int) $term_id, $taxonomy ) : null;
		if ( $term instanceof \WP_Term ) {
			self::record( 'created', $term, array() );
		}
	}

	/**
	 * A term is about to be saved: keep what it is now.
	 *
	 * @param mixed $term_id  The term.
	 * @param mixed $taxonomy The taxonomy.
	 */
	public function before_edit( $term_id, $taxonomy = '' ): void {
		$taxonomy = (string) $taxonomy;
		$term     = self::recordable( $taxonomy ) ? get_term( (int) $term_id, $taxonomy ) : null;
		if ( $term instanceof \WP_Term ) {
			$this->before[ (int) $term_id ] = self::fields( $term );
		}
	}

	/**
	 * A term was saved: record it if one of the four fields differs.
	 *
	 * @param mixed $term_id  The term.
	 * @param mixed $tt_id    Its taxonomy row (unused).
	 * @param mixed $taxonomy The taxonomy.
	 */
	public function edited( $term_id, $tt_id = 0, $taxonomy = '' ): void {
		unset( $tt_id );
		$term_id = (int) $term_id;
		if ( ! isset( $this->before[ $term_id ] ) ) {
			return;
		}
		$old = $this->before[ $term_id ];
		unset( $this->before[ $term_id ] );

		// Core clears this term's cache right after this hook, so read it fresh now.
		clean_term_cache( $term_id, (string) $taxonomy );
		$term = get_term( $term_id, (string) $taxonomy );
		if ( ! $term instanceof \WP_Term ) {
			return;
		}
		$new     = self::fields( $term );
		$changed = array();
		$diff    = array();
		foreach ( self::FIELDS as $field ) {
			if ( $old[ $field ] !== $new[ $field ] ) {
				$changed[]      = $field;
				$diff[ $field ] = Content::pair( $old[ $field ], $new[ $field ] );
			}
		}
		if ( array() !== $changed ) {
			self::record(
				'edited',
				$term,
				array(
					'changed' => $changed,
					'diff'    => $diff,
				)
			);
		}
	}

	/**
	 * A term was deleted.
	 *
	 * @param mixed $term_id  The term (unused).
	 * @param mixed $tt_id    Its taxonomy row (unused).
	 * @param mixed $taxonomy The taxonomy.
	 * @param mixed $deleted  The term as it was.
	 */
	public function deleted( $term_id, $tt_id = 0, $taxonomy = '', $deleted = null ): void {
		unset( $term_id, $tt_id );
		if ( $deleted instanceof \WP_Term && self::recordable( (string) $taxonomy ) ) {
			self::record( 'deleted', $deleted, array() );
		}
	}

	/**
	 * Whether a taxonomy is one to record.
	 *
	 * @param string $taxonomy The taxonomy's name.
	 */
	private static function recordable( string $taxonomy ): bool {
		$object = '' !== $taxonomy ? get_taxonomy( $taxonomy ) : false;
		return $object instanceof \WP_Taxonomy && ! empty( $object->show_ui );
	}

	/**
	 * The recorded fields of a term, as strings.
	 *
	 * @param \WP_Term $term The term.
	 * @return array<string, string>
	 */
	private static function fields( \WP_Term $term ): array {
		return array(
			'name'        => (string) $term->name,
			'slug'        => (string) $term->slug,
			'description' => (string) $term->description,
			'parent'      => (string) (int) $term->parent,
		);
	}

	/**
	 * Record a taxonomy event.
	 *
	 * @param string               $action created, edited or deleted.
	 * @param \WP_Term             $term   The term.
	 * @param array<string, mixed> $extra  More `data`.
	 */
	private static function record( string $action, \WP_Term $term, array $extra ): void {
		$object  = get_taxonomy( $term->taxonomy );
		$label   = $object instanceof \WP_Taxonomy && '' !== (string) $object->labels->singular_name ? (string) $object->labels->singular_name : $term->taxonomy;
		$label   = function_exists( 'mb_strtolower' ) ? mb_strtolower( $label, 'UTF-8' ) : strtolower( $label );
		$formats = array(
			/* translators: 1: taxonomy name, lower case (category), 2: term name. */
			'created' => __( 'Created %1$s “%2$s”', 'performant-activity-log' ),
			/* translators: 1: taxonomy name, lower case (category), 2: term name. */
			'edited'  => __( 'Edited %1$s “%2$s”', 'performant-activity-log' ),
			/* translators: 1: taxonomy name, lower case (category), 2: term name. */
			'deleted' => __( 'Deleted %1$s “%2$s”', 'performant-activity-log' ),
		);
		perflog_record(
			array(
				'type'        => 'taxonomy',
				'action'      => $action,
				'summary'     => sprintf( $formats[ $action ], $label, $term->name ),
				'object_type' => 'term',
				'object_id'   => (int) $term->term_id,
				'data'        => array_merge( array( 'taxonomy' => $term->taxonomy ), $extra ),
			)
		);
	}
}
