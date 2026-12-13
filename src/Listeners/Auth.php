<?php
/**
 * Logins, logouts, failed logins and password resets, as `auth` events.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Listeners;

use Performant\ActivityLog\Recorder;

/**
 * Turns WordPress's login hooks into events (F1). Failed logins are collapsed per IP and user for
 * ten minutes (SPEC §7). A name that matches no user is never stored: people type passwords there.
 */
final class Auth {

	/** How long failed logins from one IP for one user fold into one row. */
	public const COLLAPSE_SECONDS = 600;

	/**
	 * Hook up. Adding the hooks costs no query.
	 */
	public function hook(): void {
		add_action( 'wp_login', array( $this, 'login' ), 10, 2 );
		add_action( 'wp_logout', array( $this, 'logout' ) );
		add_action( 'wp_login_failed', array( $this, 'login_failed' ) );
		add_action( 'retrieve_password', array( $this, 'reset_requested' ) );
		add_action( 'after_password_reset', array( $this, 'reset' ) );
	}

	/**
	 * A user logged in.
	 *
	 * @param string $login The user's login.
	 * @param mixed  $user  The user.
	 */
	public function login( $login, $user = null ): void {
		if ( $user instanceof \WP_User ) {
			$this->record( 'login', __( 'Logged in', 'performant-activity-log' ), $user );
		}
	}

	/**
	 * A user logged out.
	 *
	 * @param mixed $user_id The user who logged out.
	 */
	public function logout( $user_id = 0 ): void {
		$user = get_userdata( (int) $user_id );
		if ( $user ) {
			$this->record( 'logout', __( 'Logged out', 'performant-activity-log' ), $user );
		}
	}

	/**
	 * A login failed. Collapsed with earlier failures for the same user from the same IP.
	 *
	 * @param mixed $name The user name or email address as typed.
	 */
	public function login_failed( $name ): void {
		$user  = is_string( $name ) ? self::find_user( $name ) : null;
		$login = $user ? $user->user_login : '';
		$event = array(
			'type'        => 'auth',
			'action'      => 'login_failed',
			'summary'     => self::failed_summary( $login, 1 ),
			'object_type' => $user ? 'user' : '',
			'object_id'   => $user ? $user->ID : '',
			'user_id'     => $user ? $user->ID : 0,
		);
		Recorder::collapse( $event, self::COLLAPSE_SECONDS, static fn ( int $count ): string => self::failed_summary( $login, $count ) );
	}

	/**
	 * Someone asked for a password reset link.
	 *
	 * @param mixed $login The user's login.
	 */
	public function reset_requested( $login ): void {
		$user = is_string( $login ) ? get_user_by( 'login', $login ) : false;
		if ( $user ) {
			/* translators: %s: user login. */
			$this->record( 'password_reset_requested', sprintf( __( 'Requested a password reset for %s', 'performant-activity-log' ), $user->user_login ), $user );
		}
	}

	/**
	 * A user set a new password from a reset link. The password itself is never read.
	 *
	 * @param mixed $user The user.
	 */
	public function reset( $user ): void {
		if ( $user instanceof \WP_User ) {
			/* translators: %s: user login. */
			$this->record( 'password_reset', sprintf( __( 'Reset the password for %s', 'performant-activity-log' ), $user->user_login ), $user );
		}
	}

	/**
	 * The summary of a failed login.
	 *
	 * @param string $login The user's login, or '' for a name that matches no user.
	 * @param int    $count Failures in the row.
	 * @return string
	 */
	public static function failed_summary( string $login, int $count ): string {
		if ( '' === $login ) {
			return 1 === $count
				? __( 'Failed login for an unknown user', 'performant-activity-log' )
				/* translators: %d: number of failed logins. */
				: sprintf( _n( 'Failed login for an unknown user (%d time)', 'Failed login for an unknown user (%d times)', $count, 'performant-activity-log' ), $count );
		}
		return 1 === $count
			/* translators: %s: user login. */
			? sprintf( __( 'Failed login for %s', 'performant-activity-log' ), $login )
			/* translators: 1: user login, 2: number of failed logins. */
			: sprintf( _n( 'Failed login for %1$s (%2$d time)', 'Failed login for %1$s (%2$d times)', $count, 'performant-activity-log' ), $login, $count );
	}

	/**
	 * The user a typed name or email address belongs to.
	 *
	 * @param string $name As typed.
	 * @return \WP_User|null
	 */
	private static function find_user( string $name ): ?\WP_User {
		$user = get_user_by( 'login', $name );
		if ( ! $user && is_email( $name ) ) {
			$user = get_user_by( 'email', $name );
		}
		return $user ? $user : null;
	}

	/**
	 * Record an auth event about a user: done by the logged-in user, else by that user (a login, a
	 * logout and a reset link happen while no one is logged in; an admin may send a reset link).
	 *
	 * @param string   $action  Action.
	 * @param string   $summary Summary.
	 * @param \WP_User $user    The user.
	 */
	private function record( string $action, string $summary, \WP_User $user ): void {
		$actor = in_array( $action, array( 'login', 'logout' ), true ) ? 0 : get_current_user_id();
		perflog_record(
			array(
				'type'        => 'auth',
				'action'      => $action,
				'summary'     => $summary,
				'object_type' => 'user',
				'object_id'   => $user->ID,
				'user_id'     => $actor > 0 ? $actor : $user->ID,
			)
		);
	}
}
