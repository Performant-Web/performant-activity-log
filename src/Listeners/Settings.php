<?php
/**
 * Options added, changed and deleted, as `setting` events with masked values.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Listeners;

use Performant\ActivityLog\Masker;
use Performant\ActivityLog\Recorder;
use Performant\ActivityLog\ValueMasker;
use Performant\ActivityLog\Settings as SettingsStore;

/**
 * Turns WordPress's option hooks, and on multisite the network option hooks, into events (F1). Only
 * a logged-in user's action (a POST other than the heartbeat, or a GET with a nonce), WP-CLI and
 * plugin activations record: a front-end or cron request without a user, or a plain page load, is a
 * plugin's own bookkeeping, not someone changing a setting (DECISIONS row 89, #116).
 * The values come from the hooks' arguments: no query of ours until the recorder's INSERT. While
 * WooCommerce saves a settings tab (Listeners\WooSettings), a change is a `woocommerce` event instead.
 */
final class Settings {

	/** A side whose JSON is longer than this is kept as its hash and size (SPEC §11 decision 4). */
	public const MAX_BYTES = 65536;

	/**
	 * Whether a plugin is being activated in this request.
	 *
	 * @var bool
	 */
	private bool $activating = false;

	/**
	 * The event a restore is putting back (SettingRestore), for the next `setting` event's `data.restored_from`.
	 *
	 * @var int|null
	 */
	private static ?int $restoring = null;

	/**
	 * The summary of the event the restore recorded, or null when it recorded none.
	 *
	 * @var string|null
	 */
	private static ?string $restored = null;

	/**
	 * Mark the next `setting` event as the restore of this event, or (null) end the restore.
	 *
	 * @param int|null $event_id The restored event's ID, or null.
	 */
	public static function restoring( ?int $event_id ): void {
		self::$restoring = $event_id;
		if ( null !== $event_id ) {
			self::$restored = null;
		}
	}

	/**
	 * The summary of the event the last restore recorded, or null when it recorded none.
	 */
	public static function restored(): ?string {
		return self::$restored;
	}

	/**
	 * Hook up. Adding the hooks costs no query.
	 */
	public function hook(): void {
		add_action( 'added_option', array( $this, 'added' ), 10, 2 );
		add_action( 'updated_option', array( $this, 'updated' ), 10, 3 );
		add_action( 'deleted_option', array( $this, 'deleted' ) );
		// Network options; on a single site these hooks never fire (update_site_option() is update_option()).
		add_action( 'add_site_option', array( $this, 'network_added' ), 10, 2 );
		add_action( 'update_site_option', array( $this, 'network_updated' ), 10, 3 );
		add_action( 'delete_site_option', array( $this, 'network_deleted' ) );
		// A plugin's activation writes its defaults, often before anyone is logged in (an installer).
		add_action( 'activate_plugin', array( $this, 'activation_started' ), 1 );
		add_action( 'activated_plugin', array( $this, 'activation_ended' ), 99 );
	}

	/**
	 * An option was added.
	 *
	 * @param mixed $option The option name.
	 * @param mixed $value  Its value.
	 */
	public function added( $option, $value ): void {
		if ( Menus::owns( (string) $option, array(), $value ) ) {
			return;
		}
		$this->changed( 'added', $option, array( 'new' => $value ), false );
	}

	/**
	 * An option was changed.
	 *
	 * @param mixed $option The option name.
	 * @param mixed $old    The value before.
	 * @param mixed $value  The new value.
	 */
	public function updated( $option, $old, $value ): void {
		// Only the menu locations changed: Listeners\Menus records it as a `menu` event.
		if ( Menus::owns( (string) $option, $old, $value ) ) {
			return;
		}
		$this->changed( 'updated', $option, self::sides( $old, $value ), false );
	}

	/**
	 * An option was deleted.
	 *
	 * @param mixed $option The option name.
	 */
	public function deleted( $option ): void {
		$this->changed( 'deleted', $option, array(), false );
	}

	/**
	 * A network option was added.
	 *
	 * @param mixed $option The option name.
	 * @param mixed $value  Its value.
	 */
	public function network_added( $option, $value ): void {
		$this->changed( 'added', $option, array( 'new' => $value ), true );
	}

	/**
	 * A network option was changed. Note the order: the new value comes before the old one here.
	 *
	 * @param mixed $option The option name.
	 * @param mixed $value  The new value.
	 * @param mixed $old    The value before.
	 */
	public function network_updated( $option, $value, $old ): void {
		$this->changed( 'updated', $option, self::sides( $old, $value ), true );
	}

	/**
	 * A network option was deleted.
	 *
	 * @param mixed $option The option name.
	 */
	public function network_deleted( $option ): void {
		$this->changed( 'deleted', $option, array(), true );
	}

	/**
	 * A plugin's activation started.
	 */
	public function activation_started(): void {
		$this->activating = true;
	}

	/**
	 * A plugin's activation ended.
	 */
	public function activation_ended(): void {
		$this->activating = false;
	}

	/**
	 * The data of a change.
	 *
	 * @param mixed $old The value before.
	 * @param mixed $value The new value.
	 * @return array<string, mixed>
	 */
	private static function sides( $old, $value ): array {
		return array(
			'old' => $old,
			'new' => $value,
		);
	}

	/**
	 * An option was added, changed or deleted.
	 *
	 * @param string               $action  added, updated or deleted.
	 * @param mixed                $option  The option name.
	 * @param array<string, mixed> $values  old and new, as the hook gave them.
	 * @param bool                 $network Whether it is a network option.
	 */
	private function changed( string $action, $option, array $values, bool $network ): void {
		$option = (string) $option;
		// The built-in rule first, so a transient's value is never masked and measured for nothing; the
		// recorder applies the whole filter, with the Settings tab's ignored list, which it can overrule.
		if ( ! $this->records() || Recorder::is_churn( $option ) ) {
			return;
		}
		// The "Only record these settings" list is read only now that the rules above passed; the ignore list still wins in the recorder.
		if ( ! SettingsStore::records_option( $option ) ) {
			return;
		}
		$sensitive = Masker::is_sensitive_key( $option );
		$data      = $sensitive ? array_map( fn() => Masker::MASK, $values ) : ValueMasker::mask( Masker::mask_array( $values ) );
		// A secret option still records that it changed; any other change that masking hides entirely records nothing.
		if ( 'updated' === $action && ! $sensitive && $data['old'] === $data['new'] ) {
			return;
		}
		$data = array_map( array( self::class, 'capped' ), $data ) + ( $network ? array( 'network' => true ) : array() );

		$tab = WooSettings::tab();
		if ( null !== $tab ) {
			self::record_woocommerce( $option, $data, $tab );
		} else {
			self::record_setting( $action, $option, $data );
		}
	}

	/**
	 * An ordinary change: one `setting` event.
	 *
	 * @param string               $action added, updated or deleted.
	 * @param string               $option The option name.
	 * @param array<string, mixed> $data   The masked, capped change.
	 */
	private static function record_setting( string $action, string $option, array $data ): void {
		$summaries = array(
			/* translators: %s: option name. */
			'added'   => __( 'Added setting %s', 'performant-activity-log' ),
			/* translators: %s: option name. */
			'updated' => __( 'Changed setting %s', 'performant-activity-log' ),
			/* translators: %s: option name. */
			'deleted' => __( 'Deleted setting %s', 'performant-activity-log' ),
		);

		$summary = sprintf( $summaries[ $action ], $option );
		// A restore's one write is marked; only the first event, so a write it sets off is not.
		if ( null !== self::$restoring ) {
			$data           += array( 'restored_from' => self::$restoring );
			self::$restored  = $summary;
			self::$restoring = null;
		}
		perflog_record(
			array(
				'type'        => 'setting',
				'action'      => $action,
				'summary'     => $summary,
				'object_type' => 'option',
				'object_id'   => $option,
				'data'        => $data,
			)
		);
	}

	/**
	 * A change made by saving a WooCommerce settings tab: one `woocommerce` event instead of a `setting` one.
	 *
	 * @param string               $option The option name.
	 * @param array<string, mixed> $data   The masked, capped change.
	 * @param string               $tab    The tab's ID.
	 */
	private static function record_woocommerce( string $option, array $data, string $tab ): void {
		perflog_record(
			array(
				'type'        => 'woocommerce',
				'action'      => 'settings_changed',
				/* translators: %s: option name. */
				'summary'     => sprintf( __( 'Changed WooCommerce setting %s', 'performant-activity-log' ), $option ),
				'object_type' => 'option',
				'object_id'   => $option,
				'data'        => $data + array( 'tab' => $tab ),
			)
		);
	}

	/**
	 * Whether this request records option changes: WP-CLI, a plugin's activation, or a logged-in
	 * user's action (#116).
	 *
	 * @return bool
	 */
	private function records(): bool {
		if ( $this->activating || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return true;
		}
		// Until WordPress has settled who the user is, asking would settle it early, before other
		// plugins' authentication runs: an option written that early is bookkeeping anyway.
		return did_action( 'set_current_user' ) > 0 && get_current_user_id() > 0 && self::is_users_action();
	}

	/**
	 * Whether the request is someone's action rather than a page load. WordPress saves settings by
	 * POST (forms, admin-ajax, REST, the Customizer) or a nonced action link (switching themes); the
	 * option writes on a plain GET are plugins' own bookkeeping (SPEC §3 P3). The heartbeat polls by
	 * POST every minute and changes nothing the user asked for. Reads only request data: no query.
	 *
	 * @return bool
	 */
	private static function is_users_action(): bool {
		// phpcs:disable WordPress.Security.NonceVerification -- only asks whether a nonce is there; the screen that acts verifies it.
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		if ( 'GET' === $method || 'HEAD' === $method ) {
			return isset( $_GET['_wpnonce'] );
		}
		$heartbeat = wp_doing_ajax() && isset( $_REQUEST['action'] ) && 'heartbeat' === $_REQUEST['action'];
		// phpcs:enable WordPress.Security.NonceVerification
		return ! $heartbeat;
	}

	/**
	 * A masked value as stored: itself, or its hash and size when its JSON is over the cap.
	 *
	 * @param mixed $value A masked value.
	 * @return mixed
	 */
	private static function capped( $value ) {
		$json = (string) wp_json_encode( $value );
		if ( strlen( $json ) <= self::MAX_BYTES ) {
			return $value;
		}
		return array(
			'sha256'    => hash( 'sha256', $json ),
			'bytes'     => strlen( $json ),
			'truncated' => true,
		);
	}
}
