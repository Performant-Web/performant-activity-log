<?php
/**
 * Widgets: added to, removed from and moved between sidebars, and their settings changed, as `widget` events.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Listeners;

use Performant\ActivityLog\Masker;
use Performant\ActivityLog\ValueMasker;

/**
 * Turns the widget options into events (F10). Which widget sits in which sidebar is the option
 * `sidebars_widgets`; a widget's settings are one option per type, `widget_<id_base>`, holding an array
 * of instances by number (classic widgets and block widgets alike: `widget_block`). Core hands the
 * old and new value to `added_option` and `updated_option`, so nothing is read ahead of the write and
 * a page load costs no query. The first old value and the last new value of the request are kept and
 * compared once at `shutdown` priority 0, before the Recorder writes: a widget added together with its
 * settings is one `added`, not `added` plus `updated`. `Recorder` ignores these options as `setting`
 * events, so each change is recorded once.
 */
final class Widgets {

	/** Sidebar that holds the widgets taken out of use. */
	private const INACTIVE = 'wp_inactive_widgets';

	/**
	 * The options changed in this request: name => first old value and last new value.
	 *
	 * @var array<string, array{old: mixed, new: mixed}>
	 */
	private array $changes = array();

	/**
	 * Hook up. Adding the hooks costs no query.
	 */
	public function hook(): void {
		add_action( 'added_option', array( $this, 'option_added' ), 10, 2 );
		add_action( 'updated_option', array( $this, 'option_updated' ), 10, 3 );
	}

	/**
	 * An option was added.
	 *
	 * @param mixed $option The option name.
	 * @param mixed $value  Its value.
	 */
	public function option_added( $option, $value ): void {
		$this->note( (string) $option, array(), $value );
	}

	/**
	 * An option was changed.
	 *
	 * @param mixed $option The option name.
	 * @param mixed $old    The value before.
	 * @param mixed $value  The new value.
	 */
	public function option_updated( $option, $old, $value ): void {
		$this->note( (string) $option, $old, $value );
	}

	/**
	 * Keep a widget option's change until shutdown.
	 *
	 * @param string $option The option name.
	 * @param mixed  $old    The value before.
	 * @param mixed  $value  The new value.
	 */
	private function note( string $option, $old, $value ): void {
		if ( 'sidebars_widgets' !== $option && 0 !== strpos( $option, 'widget_' ) ) {
			return;
		}
		if ( array() === $this->changes ) {
			add_action( 'shutdown', array( $this, 'record_changes' ), 0 );
		}
		$this->changes[ $option ] = array(
			'old' => $this->changes[ $option ]['old'] ?? $old,
			'new' => $value,
		);
	}

	/**
	 * Compare what changed and record one event per widget. Hooked on shutdown at 0 by the first change.
	 */
	public function record_changes(): void {
		remove_action( 'shutdown', array( $this, 'record_changes' ), 0 );
		$changes       = $this->changes;
		$this->changes = array();

		$sidebars = $changes['sidebars_widgets'] ?? null;
		$was      = self::placement( $sidebars['old'] ?? null );
		$now      = self::placement( $sidebars ? $sidebars['new'] : get_option( 'sidebars_widgets' ) );
		unset( $changes['sidebars_widgets'] );
		if ( ! $sidebars ) {
			$was = $now;
		}

		$ids = array_keys( $was + $now );
		foreach ( $changes as $option => $change ) {
			foreach ( array_keys( (array) $change['old'] + (array) $change['new'] ) as $number ) {
				if ( is_int( $number ) ) {
					$ids[] = substr( $option, 7 ) . '-' . $number;
				}
			}
		}
		foreach ( array_unique( $ids ) as $id ) {
			$this->compare( (string) $id, $was[ $id ] ?? null, $now[ $id ] ?? null, $changes );
		}
	}

	/**
	 * Record what happened to one widget, if anything.
	 *
	 * @param string                                       $id      The widget ID.
	 * @param string|null                                  $from    Its sidebar before, null when in none.
	 * @param string|null                                  $to      Its sidebar after, null when in none.
	 * @param array<string, array{old: mixed, new: mixed}> $changes The changed `widget_*` options.
	 */
	private function compare( string $id, ?string $from, ?string $to, array $changes ): void {
		$old = self::instance( $changes, $id, 'old' );
		$new = self::instance( $changes, $id, 'new' );
		if ( null === $from && null === $to ) {
			return;
		}
		if ( null === $from ) {
			/* translators: 1: widget title, 2: sidebar name. */
			$this->record( 'added', $id, sprintf( __( 'Added widget %1$s to %2$s', 'performant-activity-log' ), self::title( $id, $new ), self::sidebar_name( (string) $to ) ), array( 'sidebar' => $to ) );
		} elseif ( null === $to ) {
			/* translators: 1: widget title, 2: sidebar name. */
			$this->record( 'removed', $id, sprintf( __( 'Removed widget %1$s from %2$s', 'performant-activity-log' ), self::title( $id, $old ), self::sidebar_name( $from ) ), array( 'sidebar' => $from ) );
		} elseif ( $from !== $to ) {
			$data = array(
				'from'    => $from,
				'sidebar' => $to,
			);
			/* translators: 1: widget title, 2: old sidebar name, 3: new sidebar name. */
			$summary = __( 'Moved widget %1$s from %2$s to %3$s', 'performant-activity-log' );
			$this->record( 'moved', $id, sprintf( $summary, self::title( $id, $new ), self::sidebar_name( $from ), self::sidebar_name( $to ) ), $data );
		} elseif ( $old !== $new ) {
			$data = array(
				'sidebar' => $to,
				'old'     => self::mask( $old ),
				'new'     => self::mask( $new ),
			);
			/* translators: 1: widget title, 2: sidebar name. */
			$summary = __( 'Updated widget %1$s in %2$s', 'performant-activity-log' );
			$this->record( 'updated', $id, sprintf( $summary, self::title( $id, $new ), self::sidebar_name( $to ) ), $data );
		}
	}

	/**
	 * The widget ID => sidebar map of a `sidebars_widgets` value. Widgets in the inactive list
	 * or in a sidebar a theme change orphaned are in no sidebar.
	 *
	 * @param mixed $value The option.
	 * @return array<string, string>
	 */
	private static function placement( $value ): array {
		$map = array();
		foreach ( is_array( $value ) ? $value : array() as $sidebar => $widgets ) {
			if ( ! is_array( $widgets ) || ! is_string( $sidebar ) || self::INACTIVE === $sidebar || 0 === strpos( $sidebar, 'orphaned_widgets_' ) ) {
				continue;
			}
			foreach ( $widgets as $id ) {
				$map[ (string) $id ] = $sidebar;
			}
		}
		return $map;
	}

	/**
	 * A widget's settings before or after: null when its option did not change in this request
	 * (use the same for both sides) or the instance is not there.
	 *
	 * @param array<string, array{old: mixed, new: mixed}> $changes The changed options.
	 * @param string                                       $id      The widget ID.
	 * @param string                                       $side    `old` or `new`.
	 * @return array<string, mixed>|null
	 */
	private static function instance( array $changes, string $id, string $side ): ?array {
		if ( ! preg_match( '/^(.+)-(\d+)$/', $id, $m ) ) {
			return null;
		}
		$option = 'widget_' . $m[1];
		$value  = isset( $changes[ $option ] ) ? $changes[ $option ][ $side ] : get_option( $option );
		$one    = is_array( $value ) ? ( $value[ (int) $m[2] ] ?? null ) : null;
		return is_array( $one ) ? $one : null;
	}

	/**
	 * The settings with key names and secret-looking values masked.
	 *
	 * @param array<string, mixed>|null $settings A widget's settings.
	 * @return array<string, mixed>
	 */
	private static function mask( ?array $settings ): array {
		$masked = ValueMasker::mask( Masker::mask_array( (array) $settings ) );
		return is_array( $masked ) ? $masked : array();
	}

	/**
	 * What to call a widget: its title, else its type's name, else its type.
	 *
	 * @param string                    $id       The widget ID.
	 * @param array<string, mixed>|null $settings Its settings.
	 */
	private static function title( string $id, ?array $settings ): string {
		global $wp_registered_widgets;
		$title = isset( $settings['title'] ) && is_string( $settings['title'] ) ? trim( wp_strip_all_tags( $settings['title'] ) ) : '';
		if ( '' !== $title ) {
			return '“' . $title . '”';
		}
		$name = $wp_registered_widgets[ $id ]['name'] ?? '';
		return is_string( $name ) && '' !== $name ? $name : (string) preg_replace( '/-\d+$/', '', $id );
	}

	/**
	 * A sidebar's name, else its ID.
	 *
	 * @param string $sidebar The sidebar ID.
	 */
	private static function sidebar_name( string $sidebar ): string {
		global $wp_registered_sidebars;
		$name = $wp_registered_sidebars[ $sidebar ]['name'] ?? '';
		return is_string( $name ) && '' !== $name ? $name : $sidebar;
	}

	/**
	 * Record a widget event.
	 *
	 * @param string               $action  The action.
	 * @param string               $id      The widget ID.
	 * @param string               $summary The summary.
	 * @param array<string, mixed> $data    The event's `data`.
	 */
	private function record( string $action, string $id, string $summary, array $data ): void {
		perflog_record(
			array(
				'type'        => 'widget',
				'action'      => $action,
				'summary'     => $summary,
				'object_type' => 'widget',
				'object_id'   => $id,
				'data'        => $data,
			)
		);
	}
}
