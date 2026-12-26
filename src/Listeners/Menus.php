<?php
/**
 * Navigation menus: created, renamed, deleted, their items and their theme locations, as `menu` events.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Listeners;

/**
 * Turns WordPress's menu hooks into events (F10). A menu is a `nav_menu` term and its items are
 * `nav_menu_item` posts; neither has an admin screen of its own (`show_ui` is false), so
 * `Listeners\Taxonomies` and `Listeners\Content` skip them and this class records them.
 *
 * An Appearance → Menus save or a Customizer publish writes many items in one request, so the items of
 * every menu are read once, before the first item is written (`wp_insert_post_data` for an add, a
 * `_menu_item_*` meta write for a change, `before_delete_post` for a removal), and compared once at `shutdown` priority 0, before
 * the Recorder writes. A save that changes nothing, or only the order, records nothing. A menu
 * that was created or deleted in the same request has no items event: its own event says it.
 * Menu locations live in the active theme's `theme_mods_*` option; `Listeners\Settings` leaves an
 * option whose only change is the locations to this class (`owns()`).
 */
final class Menus {

	/** Titles listed in `data.items` of an `items_changed` event. */
	public const MAX_TITLES = 20;

	/**
	 * The items of every menu as they were before the request's first item write, or null before it:
	 * menu ID => item ID => title and parent.
	 *
	 * @var array<int, array<int, array{title: string, parent: int}>>|null
	 */
	private ?array $before = null;

	/**
	 * Menu names before an edit, by menu ID.
	 *
	 * @var array<int, string>
	 */
	private array $names = array();

	/**
	 * Menus created in this request.
	 *
	 * @var array<int, true>
	 */
	private array $created = array();

	/**
	 * Hook up. Adding the hooks costs no query.
	 */
	public function hook(): void {
		add_action( 'created_term', array( $this, 'created' ), 10, 3 );
		add_action( 'edit_terms', array( $this, 'before_edit' ), 10, 2 );
		add_action( 'edited_term', array( $this, 'edited' ), 10, 3 );
		add_action( 'delete_term', array( $this, 'deleted' ), 10, 4 );
		add_filter( 'wp_insert_post_data', array( $this, 'before_item_write' ), 10, 1 );
		add_filter( 'add_post_metadata', array( $this, 'before_item_meta' ), 10, 3 );
		add_filter( 'update_post_metadata', array( $this, 'before_item_meta' ), 10, 3 );
		add_action( 'before_delete_post', array( $this, 'before_item_delete' ), 10, 2 );
		add_action( 'added_option', array( $this, 'option_added' ), 10, 2 );
		add_action( 'updated_option', array( $this, 'option_updated' ), 10, 3 );
	}

	/**
	 * Whether an option change is only a change of the menu locations, which is recorded here as
	 * a `menu` event and so not as a `setting` one.
	 *
	 * @param string $option The option name.
	 * @param mixed  $old    The value before (an empty array for a new option).
	 * @param mixed  $now    The new value.
	 */
	public static function owns( string $option, $old, $now ): bool {
		if ( 0 !== strpos( $option, 'theme_mods_' ) || ! is_array( $old ) || ! is_array( $now ) ) {
			return false;
		}
		$changed = array();
		foreach ( array_unique( array_merge( array_keys( $old ), array_keys( $now ) ) ) as $key ) {
			if ( ( $old[ $key ] ?? null ) !== ( $now[ $key ] ?? null ) ) {
				$changed[] = $key;
			}
		}
		return array( 'nav_menu_locations' ) === $changed;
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
		$term = 'nav_menu' === $taxonomy ? get_term( (int) $term_id, 'nav_menu' ) : null;
		if ( $term instanceof \WP_Term ) {
			$this->created[ $term->term_id ] = true;
			/* translators: %s: menu name. */
			self::record( 'created', $term->term_id, sprintf( __( 'Created menu “%s”', 'performant-activity-log' ), $term->name ), array() );
		}
	}

	/**
	 * A term is about to be saved: keep a menu's name.
	 *
	 * @param mixed $term_id  The term.
	 * @param mixed $taxonomy The taxonomy.
	 */
	public function before_edit( $term_id, $taxonomy = '' ): void {
		$term = 'nav_menu' === $taxonomy ? get_term( (int) $term_id, 'nav_menu' ) : null;
		if ( $term instanceof \WP_Term ) {
			$this->names[ $term->term_id ] = (string) $term->name;
		}
	}

	/**
	 * A term was saved: record a menu whose name differs.
	 *
	 * @param mixed $term_id  The term.
	 * @param mixed $tt_id    Its taxonomy row (unused).
	 * @param mixed $taxonomy The taxonomy.
	 */
	public function edited( $term_id, $tt_id = 0, $taxonomy = '' ): void {
		unset( $tt_id );
		$term_id = (int) $term_id;
		if ( 'nav_menu' !== $taxonomy || ! isset( $this->names[ $term_id ] ) ) {
			return;
		}
		$old = $this->names[ $term_id ];
		unset( $this->names[ $term_id ] );
		// Core clears this term's cache right after this hook, so read it fresh now.
		clean_term_cache( $term_id, 'nav_menu' );
		$term = get_term( $term_id, 'nav_menu' );
		if ( $term instanceof \WP_Term && $old !== (string) $term->name ) {
			self::record(
				'renamed',
				$term_id,
				/* translators: 1: old menu name, 2: new menu name. */
				sprintf( __( 'Renamed menu “%1$s” to “%2$s”', 'performant-activity-log' ), $old, $term->name ),
				array(
					'old' => $old,
					'new' => (string) $term->name,
				)
			);
		}
	}

	/**
	 * A term was deleted.
	 *
	 * @param mixed $term_id  The term.
	 * @param mixed $tt_id    Its taxonomy row (unused).
	 * @param mixed $taxonomy The taxonomy.
	 * @param mixed $deleted  The term as it was.
	 */
	public function deleted( $term_id, $tt_id = 0, $taxonomy = '', $deleted = null ): void {
		unset( $tt_id );
		if ( 'nav_menu' === $taxonomy && $deleted instanceof \WP_Term ) {
			/* translators: %s: menu name. */
			self::record( 'deleted', (int) $term_id, sprintf( __( 'Deleted menu “%s”', 'performant-activity-log' ), $deleted->name ), array() );
		}
	}

	/**
	 * A post is about to be written: if it is a menu item, keep the menus' items as they are.
	 * Core's `wp_insert_post_data` filter, which `wp_update_nav_menu_item()` reaches through
	 * `wp_insert_post()` before it writes the first row.
	 *
	 * @param mixed $data The post's data, returned unchanged.
	 * @return mixed
	 */
	public function before_item_write( $data ) {
		if ( is_array( $data ) && 'nav_menu_item' === ( $data['post_type'] ?? '' ) ) {
			$this->snapshot();
		}
		return $data;
	}

	/**
	 * A menu item's meta is about to be written. For an item that exists, `wp_update_nav_menu_item()`
	 * writes the parent (`_menu_item_menu_item_parent`) before it calls `wp_update_post()`, so the
	 * post filter alone would see the new parent already in place.
	 *
	 * @param mixed $check    Core's short-circuit value, returned unchanged.
	 * @param mixed $post_id  The post (unused).
	 * @param mixed $meta_key The meta key.
	 * @return mixed
	 */
	public function before_item_meta( $check, $post_id = 0, $meta_key = '' ) {
		unset( $post_id );
		if ( null === $this->before && is_string( $meta_key ) && 0 === strpos( $meta_key, '_menu_item_' ) ) {
			$this->snapshot();
		}
		return $check;
	}

	/**
	 * A post is about to be deleted: if it is a menu item, keep the menus' items as they are.
	 *
	 * @param mixed $post_id The post (unused).
	 * @param mixed $post    The post.
	 */
	public function before_item_delete( $post_id, $post = null ): void {
		unset( $post_id );
		if ( $post instanceof \WP_Post && 'nav_menu_item' === $post->post_type ) {
			$this->snapshot();
		}
	}

	/**
	 * Read every menu's items once and wait for shutdown to compare them.
	 */
	private function snapshot(): void {
		if ( null !== $this->before ) {
			return;
		}
		$this->before = self::items_of_menus();
		add_action( 'shutdown', array( $this, 'record_items' ), 0 );
	}

	/**
	 * Compare each menu's items with the snapshot and record one `items_changed` event per menu that
	 * differs. Hooked on shutdown at 0, before the Recorder writes, by the first item write.
	 */
	public function record_items(): void {
		remove_action( 'shutdown', array( $this, 'record_items' ), 0 );
		$before       = (array) $this->before;
		$this->before = null;
		$after        = self::items_of_menus();
		foreach ( $before as $menu_id => $old_items ) {
			if ( isset( $this->created[ $menu_id ] ) || ! isset( $after[ $menu_id ] ) ) {
				continue;
			}
			$change = self::compare( $old_items, $after[ $menu_id ] );
			$menu   = wp_get_nav_menu_object( $menu_id );
			if ( null !== $change && $menu ) {
				$total = $change['added'] + $change['removed'] + $change['changed'];
				self::record(
					'items_changed',
					$menu_id,
					sprintf(
						/* translators: 1: menu name, 2: items added, 3: items removed, 4: items changed. */
						_n( 'Changed menu “%1$s”: %2$d added, %3$d removed, %4$d changed', 'Changed menu “%1$s”: %2$d added, %3$d removed, %4$d changed', $total, 'performant-activity-log' ),
						$menu->name,
						$change['added'],
						$change['removed'],
						$change['changed']
					),
					$change
				);
			}
		}
	}

	/**
	 * The differences between two sets of items, or null when there are none. A change of position
	 * alone is not a difference.
	 *
	 * @param array<int, array{title: string, parent: int}> $old Items before.
	 * @param array<int, array{title: string, parent: int}> $after Items after.
	 * @return array{added: int, removed: int, changed: int, items: array<int, string>}|null
	 */
	private static function compare( array $old, array $after ): ?array {
		$added   = array_diff_key( $after, $old );
		$removed = array_diff_key( $old, $after );
		$changed = array_filter( array_intersect_key( $after, $old ), static fn( array $item, int $id ): bool => $item !== $old[ $id ], ARRAY_FILTER_USE_BOTH );
		if ( array() === $added && array() === $removed && array() === $changed ) {
			return null;
		}
		$titles = array_merge( array_column( $added, 'title' ), array_column( $removed, 'title' ), array_column( $changed, 'title' ) );
		return array(
			'added'   => count( $added ),
			'removed' => count( $removed ),
			'changed' => count( $changed ),
			'items'   => array_slice( $titles, 0, self::MAX_TITLES ),
		);
	}

	/**
	 * The items of every menu: menu ID => item ID => title and parent.
	 *
	 * @return array<int, array<int, array{title: string, parent: int}>>
	 */
	private static function items_of_menus(): array {
		$menus = array();
		foreach ( wp_get_nav_menus() as $menu ) {
			$items = wp_get_nav_menu_items( $menu->term_id );
			$list  = array();
			foreach ( is_array( $items ) ? $items : array() as $item ) {
				$list[ (int) $item->ID ] = array(
					'title'  => (string) $item->title,
					'parent' => (int) $item->menu_item_parent,
				);
			}
			$menus[ (int) $menu->term_id ] = $list;
		}
		return $menus;
	}

	/**
	 * A theme option was added: its menu locations are new.
	 *
	 * @param mixed $option The option name.
	 * @param mixed $value  Its value.
	 */
	public function option_added( $option, $value ): void {
		$this->locations( (string) $option, array(), $value );
	}

	/**
	 * An option was changed.
	 *
	 * @param mixed $option The option name.
	 * @param mixed $old    The value before.
	 * @param mixed $value  The new value.
	 */
	public function option_updated( $option, $old, $value ): void {
		$this->locations( (string) $option, $old, $value );
	}

	/**
	 * Record one `locations_changed` event for each menu that gained or lost a location.
	 *
	 * @param string $option The option name.
	 * @param mixed  $old    The value before.
	 * @param mixed  $value  The new value.
	 */
	private function locations( string $option, $old, $value ): void {
		if ( 0 !== strpos( $option, 'theme_mods_' ) || ! is_array( $old ) || ! is_array( $value ) ) {
			return;
		}
		$was = self::location_map( $old['nav_menu_locations'] ?? array() );
		$now = self::location_map( $value['nav_menu_locations'] ?? array() );
		if ( $was === $now ) {
			return;
		}
		$menus = array_unique( array_merge( array_values( $was ), array_values( $now ) ) );
		sort( $menus );
		foreach ( $menus as $menu_id ) {
			$menu = get_term( $menu_id, 'nav_menu' );
			// A menu that is gone (it is being deleted, which empties its locations) has its own event.
			if ( ! $menu instanceof \WP_Term || array_keys( $was, $menu_id, true ) === array_keys( $now, $menu_id, true ) ) {
				continue;
			}
			self::record(
				'locations_changed',
				$menu_id,
				/* translators: %s: menu name. */
				sprintf( __( 'Changed menu locations for “%s”', 'performant-activity-log' ), $menu->name ),
				array(
					'old' => $was,
					'new' => $now,
				)
			);
		}
	}

	/**
	 * A locations value as location slug => menu ID, without the locations that have no menu.
	 *
	 * @param mixed $value The `nav_menu_locations` theme mod.
	 * @return array<string, int>
	 */
	private static function location_map( $value ): array {
		return is_array( $value ) ? array_filter( array_map( 'intval', $value ) ) : array();
	}

	/**
	 * Record a menu event.
	 *
	 * @param string               $action  The action.
	 * @param int                  $menu_id The menu's term ID.
	 * @param string               $summary The summary.
	 * @param array<string, mixed> $data    The event's `data`.
	 */
	private static function record( string $action, int $menu_id, string $summary, array $data ): void {
		perflog_record(
			array(
				'type'        => 'menu',
				'action'      => $action,
				'summary'     => $summary,
				'object_type' => 'menu',
				'object_id'   => $menu_id,
				'data'        => $data,
			)
		);
	}
}
