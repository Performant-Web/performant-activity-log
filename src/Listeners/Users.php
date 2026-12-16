<?php
/**
 * Users created, deleted, given a new role, or edited, as `user` events.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Listeners;

/**
 * Turns WordPress's user hooks into events (F1). A profile change names the fields that changed;
 * only the display name keeps its values. An email change keeps neither address, and a password
 * change keeps nothing at all.
 */
final class Users {

	/** Profile fields we name when they change: property => label in the data. */
	private const FIELDS = array(
		'display_name' => 'display_name',
		'first_name'   => 'first_name',
		'last_name'    => 'last_name',
		'nickname'     => 'nickname',
		'user_url'     => 'website',
		'user_email'   => 'email',
	);

	/**
	 * Whether wp_insert_user() is creating a user, so its set_role() is part of `created`.
	 *
	 * @var bool
	 */
	private bool $creating = false;

	/**
	 * Whether add_user_to_blog() is adding a user to a site, so its set_role() is part of `network`
	 * `added_to_site`, which holds the role.
	 *
	 * @var bool
	 */
	private bool $adding = false;

	/**
	 * The profile fields and password hash of users being updated, by user ID, read before the save.
	 *
	 * @var array<int, array<string, string>>
	 */
	private array $before = array();

	/**
	 * Hook up. Adding the hooks costs no query.
	 */
	public function hook(): void {
		add_filter( 'wp_pre_insert_user_data', array( $this, 'before_save' ), 10, 3 );
		add_action( 'user_register', array( $this, 'created' ) );
		add_action( 'set_user_role', array( $this, 'role_changed' ), 10, 3 );
		add_action( 'delete_user', array( $this, 'deleted' ), 10, 2 );
		add_action( 'wpmu_delete_user', array( $this, 'deleted_from_network' ) );
		add_filter( 'can_add_user_to_blog', array( $this, 'before_add' ), PHP_INT_MAX );
		add_action( 'add_user_to_blog', array( $this, 'after_add' ) );
		add_action( 'profile_update', array( $this, 'updated' ) );
	}

	/**
	 * Before a user is saved: note a creation, or read the fields an update may change. A filter that
	 * changes nothing.
	 *
	 * @param mixed    $data    The user's row as it will be saved.
	 * @param mixed    $update  Whether this is an update.
	 * @param int|null $user_id The user, on update.
	 * @return mixed
	 */
	public function before_save( $data, $update = false, $user_id = null ) {
		$this->creating = ! $update;
		$user           = $update ? get_userdata( (int) $user_id ) : false;
		if ( $user ) {
			$this->before[ $user->ID ] = self::snapshot( $user );
		}
		return $data;
	}

	/**
	 * A user was created.
	 *
	 * @param mixed $user_id The new user.
	 */
	public function created( $user_id ): void {
		$this->creating = false;
		$user           = get_userdata( (int) $user_id );
		if ( $user ) {
			/* translators: %s: user login. */
			self::record( 'created', sprintf( __( 'Created user %s', 'performant-activity-log' ), $user->user_login ), $user, array( 'role' => implode( ', ', $user->roles ) ) );
		}
	}

	/**
	 * A user is about to be added to a site, if nothing has refused it. A filter that changes nothing.
	 *
	 * @param mixed $allowed True, or why the user may not be added.
	 * @return mixed
	 */
	public function before_add( $allowed ) {
		$this->adding = true === $allowed;
		return $allowed;
	}

	/**
	 * A user was added to a site.
	 */
	public function after_add(): void {
		$this->adding = false;
	}

	/**
	 * A user's role changed. Skipped while the user is being created, or added to a site with no role
	 * there: `created` and `network` `added_to_site` hold the role.
	 *
	 * @param mixed $user_id   The user.
	 * @param mixed $role      The new role.
	 * @param mixed $old_roles The roles before.
	 */
	public function role_changed( $user_id, $role = '', $old_roles = array() ): void {
		$old  = array_values( array_map( 'strval', (array) $old_roles ) );
		$user = $this->creating || ( $this->adding && array() === $old ) ? false : get_userdata( (int) $user_id );
		if ( ! $user ) {
			return;
		}
		$new     = (string) $role;
		$summary = sprintf(
			/* translators: 1: user login, 2: old role(s), 3: new role. */
			__( 'Changed %1$s’s role from %2$s to %3$s', 'performant-activity-log' ),
			$user->user_login,
			array() === $old ? __( 'no role', 'performant-activity-log' ) : implode( ', ', array_map( array( self::class, 'role_name' ), $old ) ),
			self::role_name( $new )
		);
		self::record( 'role_changed', $summary, $user, array( 'role' => array( implode( ', ', $old ), $new ) ) );
	}

	/**
	 * A user is about to be deleted. On multisite this only removes them from the site, which
	 * `Listeners\Network` records as `removed_from_site`.
	 *
	 * @param mixed $user_id  The user.
	 * @param mixed $reassign The user who gets their content, or null when it is deleted.
	 */
	public function deleted( $user_id, $reassign = null ): void {
		$user = is_multisite() ? false : get_userdata( (int) $user_id );
		if ( ! $user ) {
			return;
		}
		// The heir by ID only: their row is not theirs, so erasing them could not find a login here (#139).
		/* translators: %s: user login. */
		self::record( 'deleted', sprintf( __( 'Deleted user %s', 'performant-activity-log' ), $user->user_login ), $user, array( 'reassigned_to_id' => (int) $reassign ) );
	}

	/**
	 * A user is about to be deleted from the network (Network Admin → Users). WordPress has not
	 * switched site yet, so the event stays on the caller's site.
	 *
	 * @param mixed $user_id The user.
	 */
	public function deleted_from_network( $user_id ): void {
		$user = get_userdata( (int) $user_id );
		if ( $user ) {
			/* translators: %s: user login. */
			self::record( 'deleted', sprintf( __( 'Deleted user %s', 'performant-activity-log' ), $user->user_login ), $user, array( 'network' => true ) );
		}
	}

	/**
	 * A user was updated: a password change, a profile change, or both.
	 *
	 * @param mixed $user_id The user.
	 */
	public function updated( $user_id ): void {
		$user   = get_userdata( (int) $user_id );
		$before = $this->before[ (int) $user_id ] ?? null;
		unset( $this->before[ (int) $user_id ] );
		if ( ! $user || null === $before ) {
			return;
		}
		$after = self::snapshot( $user );
		if ( $before['user_pass'] !== $after['user_pass'] ) {
			/* translators: %s: user login. */
			self::record( 'password_changed', sprintf( __( 'Changed %s’s password', 'performant-activity-log' ), $user->user_login ), $user, array() );
		}

		$changed = array();
		foreach ( self::FIELDS as $field => $label ) {
			if ( $before[ $field ] !== $after[ $field ] ) {
				$changed[] = $label;
			}
		}
		if ( array() === $changed && $before['user_pass'] !== $after['user_pass'] ) {
			return;
		}
		$data = array( 'fields' => $changed );
		if ( in_array( 'display_name', $changed, true ) ) {
			$data['display_name'] = array( $before['display_name'], $after['display_name'] );
		}
		/* translators: %s: user login. */
		self::record( 'profile_updated', sprintf( __( 'Updated %s’s profile', 'performant-activity-log' ), $user->user_login ), $user, $data );
	}

	/**
	 * The fields we compare, as strings. The password hash is only compared, never recorded.
	 *
	 * @param \WP_User $user The user.
	 * @return array<string, string>
	 */
	private static function snapshot( \WP_User $user ): array {
		$values = array( 'user_pass' => (string) $user->user_pass );
		foreach ( array_keys( self::FIELDS ) as $field ) {
			$values[ $field ] = (string) $user->get( $field );
		}
		return $values;
	}

	/**
	 * A role's name as shown in the admin, or its slug when the role no longer exists.
	 *
	 * @param string $role Role slug.
	 * @return string
	 */
	private static function role_name( string $role ): string {
		$names = wp_roles()->get_names();
		return isset( $names[ $role ] ) ? translate_user_role( $names[ $role ] ) : $role;
	}

	/**
	 * Record a user event.
	 *
	 * @param string               $action  Action.
	 * @param string               $summary Summary.
	 * @param \WP_User             $user    The user it is about.
	 * @param array<string, mixed> $data    Details.
	 */
	private static function record( string $action, string $summary, \WP_User $user, array $data ): void {
		perflog_record(
			array(
				'type'        => 'user',
				'action'      => $action,
				'summary'     => $summary,
				'object_type' => 'user',
				'object_id'   => $user->ID,
				'data'        => $data,
			)
		);
	}
}
