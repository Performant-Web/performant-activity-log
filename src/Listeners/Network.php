<?php
/**
 * Multisite network actions, as `network` events.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Listeners;

/**
 * Turns WordPress's site and network-user hooks into events (F1). Hooked on multisite only.
 * Each event is recorded on the site the request was on, so the Network Admin's events appear in
 * the main site's log, never in the log of a site being deleted.
 */
final class Network {

	/** Site status hooks => the action recorded. */
	private const STATUSES = array(
		'archive_blog'       => 'archived',
		'unarchive_blog'     => 'unarchived',
		'make_spam_blog'     => 'spammed',
		'make_ham_blog'      => 'unspammed',
		'make_delete_blog'   => 'deactivated',
		'make_undelete_blog' => 'activated',
	);

	/**
	 * Whether a new site is being set up, so adding its first administrator is part of `created`.
	 *
	 * @var bool
	 */
	private bool $initializing = false;

	/**
	 * Users being deleted from the network, by ID: their removal from each site is part of `user`
	 * `deleted`. A "delete" in a site's own admin (`delete_user`) is a removal from that site.
	 *
	 * @var array<int, true>
	 */
	private array $deleting = array();

	/**
	 * Removals from a site waiting for shutdown, each with its user and the caller's site. Network
	 * Admin → Users → Delete removes the user from each site before wpmu_delete_user(), so a
	 * removal is only known not to be part of a deletion at the end of the request.
	 *
	 * @var array<int, array{user: int, site: int, event: array<string, mixed>}>
	 */
	private array $removals = array();

	/**
	 * Hook up. Adding the hooks costs no query.
	 */
	public function hook(): void {
		add_action( 'wp_initialize_site', array( $this, 'initializing' ), 0 );
		add_action( 'wp_initialize_site', array( $this, 'created' ), 100 );
		add_action( 'wp_delete_site', array( $this, 'deleted' ) );
		foreach ( array_keys( self::STATUSES ) as $hook ) {
			add_action( $hook, array( $this, 'status_changed' ) );
		}
		add_action( 'add_user_to_blog', array( $this, 'user_added' ), 10, 3 );
		add_action( 'remove_user_from_blog', array( $this, 'user_removed' ), 10, 2 );
		add_action( 'wpmu_delete_user', array( $this, 'user_deleting' ) );
		add_action( 'deleted_user', array( $this, 'user_deleted' ) );
		add_action( 'granted_super_admin', array( $this, 'super_admin_granted' ) );
		add_action( 'revoked_super_admin', array( $this, 'super_admin_revoked' ) );
	}

	/**
	 * A new site is about to be set up.
	 */
	public function initializing(): void {
		$this->initializing = true;
	}

	/**
	 * A new site was set up.
	 *
	 * @param mixed $site The new site.
	 */
	public function created( $site ): void {
		$this->initializing = false;
		if ( $site instanceof \WP_Site ) {
			/* translators: %s: site address. */
			self::record_site( 'created', __( 'Created site %s', 'performant-activity-log' ), $site );
		}
	}

	/**
	 * A site was deleted from the database. Network Admin deletion fires this switched to the site.
	 *
	 * @param mixed $site The deleted site.
	 */
	public function deleted( $site ): void {
		if ( $site instanceof \WP_Site ) {
			/* translators: %s: site address. */
			self::record_site( 'deleted', __( 'Deleted site %s', 'performant-activity-log' ), $site );
		}
	}

	/**
	 * A site was archived, spammed or deactivated, or the reverse.
	 *
	 * @param mixed $site_id The site.
	 */
	public function status_changed( $site_id ): void {
		$hook    = (string) current_action();
		$site    = get_site( (int) $site_id );
		$summary = self::status_summaries()[ $hook ] ?? '';
		if ( $site && '' !== $summary && isset( self::STATUSES[ $hook ] ) ) {
			self::record_site( self::STATUSES[ $hook ], $summary, $site );
		}
	}

	/**
	 * A user was added to a site. WordPress fires this switched to that site.
	 *
	 * @param mixed $user_id The user.
	 * @param mixed $role    Their role there.
	 * @param mixed $site_id The site.
	 */
	public function user_added( $user_id, $role = '', $site_id = 0 ): void {
		$user = $this->initializing ? false : get_userdata( (int) $user_id );
		$site = get_site( (int) $site_id );
		if ( ! $user || ! $site ) {
			return;
		}
		$summary = sprintf(
			/* translators: 1: user login, 2: site address, 3: role name. */
			__( 'Added %1$s to site %2$s as %3$s', 'performant-activity-log' ),
			$user->user_login,
			self::url( $site ),
			self::role_name( (string) $role )
		);
		self::record_user( 'added_to_site', $summary, $user, $site, array( 'role' => (string) $role ) );
	}

	/**
	 * A user is about to be removed from a site. WordPress fires this switched to that site.
	 *
	 * @param mixed $user_id The user.
	 * @param mixed $site_id The site.
	 */
	public function user_removed( $user_id, $site_id = 0 ): void {
		$user = isset( $this->deleting[ (int) $user_id ] ) ? false : get_userdata( (int) $user_id );
		$site = get_site( (int) $site_id );
		if ( ! $user || ! $site ) {
			return;
		}
		/* translators: 1: user login, 2: site address. */
		$summary = sprintf( __( 'Removed %1$s from site %2$s', 'performant-activity-log' ), $user->user_login, self::url( $site ) );
		$removal = array(
			'user'  => $user->ID,
			'site'  => self::caller( (int) $site->blog_id ),
			'event' => self::user_event( 'removed_from_site', $summary, $user, $site, array() ),
		);
		if ( did_action( 'shutdown' ) > 0 ) {
			self::record_on( $removal['site'], $removal['event'] );
			return;
		}
		if ( array() === $this->removals ) {
			add_action( 'shutdown', array( $this, 'record_removals' ), 0 );
		}
		$this->removals[] = $removal;
	}

	/**
	 * A user is about to be deleted from the network: their removals so far are part of it.
	 *
	 * @param mixed $user_id The user.
	 */
	public function user_deleting( $user_id ): void {
		$this->deleting[ (int) $user_id ] = true;
		$this->removals                   = array_values( array_filter( $this->removals, static fn( array $removal ): bool => (int) $user_id !== $removal['user'] ) );
	}

	/**
	 * Record the removals that were not part of a deletion. Hooked on shutdown at 0, before the
	 * Recorder's flush, by the first removal held.
	 */
	public function record_removals(): void {
		$removals       = $this->removals;
		$this->removals = array();
		remove_action( 'shutdown', array( $this, 'record_removals' ), 0 );
		try {
			foreach ( $removals as $removal ) {
				self::record_on( $removal['site'], $removal['event'] );
			}
		} catch ( \Throwable $error ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- debugging only, as the Recorder's (P1: never break the site).
				error_log( 'Performant Activity Log: an event was not recorded: ' . $error->getMessage() );
			}
		}
	}

	/**
	 * A user was deleted.
	 *
	 * @param mixed $user_id The user.
	 */
	public function user_deleted( $user_id ): void {
		unset( $this->deleting[ (int) $user_id ] );
	}

	/**
	 * A user was made a super admin.
	 *
	 * @param mixed $user_id The user.
	 */
	public function super_admin_granted( $user_id ): void {
		$user = get_userdata( (int) $user_id );
		if ( $user ) {
			/* translators: %s: user login. */
			self::record_user( 'super_admin_granted', sprintf( __( 'Granted super admin to %s', 'performant-activity-log' ), $user->user_login ), $user, null, array() );
		}
	}

	/**
	 * A user is no longer a super admin.
	 *
	 * @param mixed $user_id The user.
	 */
	public function super_admin_revoked( $user_id ): void {
		$user = get_userdata( (int) $user_id );
		if ( $user ) {
			/* translators: %s: user login. */
			self::record_user( 'super_admin_revoked', sprintf( __( 'Revoked super admin from %s', 'performant-activity-log' ), $user->user_login ), $user, null, array() );
		}
	}

	/**
	 * The summaries of the status actions, by hook. Each takes the site's address.
	 *
	 * @return array<string, string>
	 */
	private static function status_summaries(): array {
		return array(
			/* translators: %s: site address. */
			'archive_blog'       => __( 'Archived site %s', 'performant-activity-log' ),
			/* translators: %s: site address. */
			'unarchive_blog'     => __( 'Unarchived site %s', 'performant-activity-log' ),
			/* translators: %s: site address. */
			'make_spam_blog'     => __( 'Marked site %s as spam', 'performant-activity-log' ),
			/* translators: %s: site address. */
			'make_ham_blog'      => __( 'Marked site %s as not spam', 'performant-activity-log' ),
			/* translators: %s: site address. */
			'make_delete_blog'   => __( 'Deactivated site %s', 'performant-activity-log' ),
			/* translators: %s: site address. */
			'make_undelete_blog' => __( 'Activated site %s', 'performant-activity-log' ),
		);
	}

	/**
	 * Record a site event.
	 *
	 * @param string   $action  Action.
	 * @param string   $summary Summary, with %s for the site's address.
	 * @param \WP_Site $site    The site.
	 */
	private static function record_site( string $action, string $summary, \WP_Site $site ): void {
		$url = self::url( $site );
		self::record_from_caller(
			(int) $site->blog_id,
			array(
				'type'        => 'network',
				'action'      => $action,
				'summary'     => sprintf( $summary, $url ),
				'object_type' => 'site',
				'object_id'   => (int) $site->blog_id,
				'data'        => array( 'url' => $url ),
			)
		);
	}

	/**
	 * Record a user event.
	 *
	 * @param string               $action  Action.
	 * @param string               $summary Summary.
	 * @param \WP_User             $user    The user.
	 * @param \WP_Site|null        $site    The site it happened on, or null for the network.
	 * @param array<string, mixed> $data    Details.
	 */
	private static function record_user( string $action, string $summary, \WP_User $user, ?\WP_Site $site, array $data ): void {
		self::record_from_caller( $site ? (int) $site->blog_id : 0, self::user_event( $action, $summary, $user, $site, $data ) );
	}

	/**
	 * A user event.
	 *
	 * @param string               $action  Action.
	 * @param string               $summary Summary.
	 * @param \WP_User             $user    The user.
	 * @param \WP_Site|null        $site    The site it happened on, or null for the network.
	 * @param array<string, mixed> $data    Details.
	 * @return array<string, mixed>
	 */
	private static function user_event( string $action, string $summary, \WP_User $user, ?\WP_Site $site, array $data ): array {
		if ( $site ) {
			$data = array_merge( array( 'site_id' => (int) $site->blog_id ), $data );
		}
		return array(
			'type'        => 'network',
			'action'      => $action,
			'summary'     => $summary,
			'object_type' => 'user',
			'object_id'   => $user->ID,
			'data'        => $data,
		);
	}

	/**
	 * Record an event on the site the caller was on. WordPress switches to $site_id before some of
	 * these hooks; the Recorder keeps the current site, so step back to the caller's site for it.
	 *
	 * @param int                  $site_id The site WordPress may have switched to.
	 * @param array<string, mixed> $event   The event.
	 */
	private static function record_from_caller( int $site_id, array $event ): void {
		self::record_on( self::caller( $site_id ), $event );
	}

	/**
	 * The site the caller was on: the one before WordPress switched to $site_id, or the current one.
	 *
	 * @param int $site_id The site WordPress may have switched to.
	 * @return int
	 */
	private static function caller( int $site_id ): int {
		$stack  = $GLOBALS['_wp_switched_stack'] ?? array();
		$caller = ms_is_switched() && get_current_blog_id() === $site_id && is_array( $stack ) && array() !== $stack ? (int) end( $stack ) : 0;
		return $caller > 0 ? $caller : get_current_blog_id();
	}

	/**
	 * Record an event on a site; the Recorder keeps the current site.
	 *
	 * @param int                  $site_id The site.
	 * @param array<string, mixed> $event   The event.
	 */
	private static function record_on( int $site_id, array $event ): void {
		if ( get_current_blog_id() === $site_id ) {
			perflog_record( $event );
			return;
		}
		switch_to_blog( $site_id );
		perflog_record( $event );
		restore_current_blog();
	}

	/**
	 * A site's address: domain and path.
	 *
	 * @param \WP_Site $site The site.
	 * @return string
	 */
	private static function url( \WP_Site $site ): string {
		return $site->domain . $site->path;
	}

	/**
	 * A role's name as shown in the admin, or its slug when the site has no such role.
	 *
	 * @param string $role Role slug.
	 * @return string
	 */
	private static function role_name( string $role ): string {
		$names = wp_roles()->get_names();
		return isset( $names[ $role ] ) ? translate_user_role( $names[ $role ] ) : $role;
	}
}
