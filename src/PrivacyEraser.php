<?php
/**
 * The personal-data eraser: a user's events anonymised in Tools → Erase Personal Data.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog;

/**
 * Registered on `wp_privacy_personal_data_erasers` (CORE C13). Keeps the rows, for the site's
 * records, and removes what identifies the user: in the rows they did, the IP address, browser and
 * name; in the rows about them, their login in the summary; in profile changes, the display names.
 * 500 rows a call, as the prune (SPEC §8): never a full-table statement.
 */
final class PrivacyEraser {

	/** The eraser's key in WordPress's list. */
	public const ID = 'performant-activity-log';

	/** Rows a call. */
	private const BATCH = 500;

	/** What replaces a display name in `data`. */
	private const ERASED = '[erased]';

	/**
	 * Add the eraser. The filter runs only when an erasure does: no query on a page load.
	 */
	public function hook(): void {
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'register' ) );
	}

	/**
	 * Add ours to WordPress's erasers.
	 *
	 * @param mixed $erasers Erasers so far.
	 * @return mixed
	 */
	public function register( $erasers ) {
		if ( ! is_array( $erasers ) ) {
			return $erasers;
		}
		$erasers[ self::ID ] = array(
			'eraser_friendly_name' => __( 'Activity log', 'performant-activity-log' ),
			'callback'             => array( $this, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * Anonymise one batch of the user's rows. An email of no user, or a missing table, erases nothing.
	 * The rows chosen never change (user_id and the object are kept), and newest first, so a row
	 * pruned or added between calls shifts no row that is still to come into an earlier page.
	 *
	 * @param string $email The email address the erasure is for.
	 * @param int    $page  Page, from 1.
	 * @return array{items_removed: bool, items_retained: bool, messages: string[], done: bool}
	 */
	public function erase( $email, $page = 1 ): array {
		$user = get_user_by( 'email', (string) $email );
		$rows = $user instanceof \WP_User ? Store::user_rows( $user->ID, self::BATCH, ( max( 1, (int) $page ) - 1 ) * self::BATCH ) : null;
		if ( null === $rows || array() === $rows ) {
			return array(
				'items_removed'  => false,
				'items_retained' => false,
				'messages'       => array(),
				'done'           => true,
			);
		}

		$changes = array();
		foreach ( $rows as $row ) {
			$change = $this->change( $row, $user );
			if ( array() !== $change ) {
				$changes[ (int) $row['id'] ] = $change;
			}
		}

		return array(
			'items_removed'  => array() !== $changes && Store::update_rows( $changes ) > 0,
			'items_retained' => true,
			// Once, on the first call: WordPress lists every call's messages.
			'messages'       => 1 < (int) $page ? array() : array( __( 'Activity log entries were kept for the site\'s records, with the IP address, browser and name removed.', 'performant-activity-log' ) ),
			'done'           => count( $rows ) < self::BATCH,
		);
	}

	/**
	 * The columns of one row that still identify the user, with their new values.
	 *
	 * @param array<string, string|null> $row  Row, as Store::user_rows() gives it.
	 * @param \WP_User                   $user The user being erased.
	 * @return array<string, string>
	 */
	private function change( array $row, \WP_User $user ): array {
		$new = array();
		if ( (int) $row['user_id'] === $user->ID ) {
			$new = array(
				'user_label' => __( 'Erased user', 'performant-activity-log' ),
				'ip'         => '',
				'ua_short'   => '',
			);
		}
		if ( 'user' === $row['object_type'] && (string) $user->ID === $row['object_id'] ) {
			$new['summary'] = self::replace_login( (string) $row['summary'], $user->user_login, __( 'an erased user', 'performant-activity-log' ) );
		}
		$data = null === $row['data'] ? null : json_decode( $row['data'], true );
		if ( is_array( $data ) && isset( $data['display_name'] ) ) {
			$data['display_name'] = is_array( $data['display_name'] ) ? array_fill( 0, count( $data['display_name'] ), self::ERASED ) : self::ERASED;
			$new['data']          = (string) wp_json_encode( $data );
		}
		// Only what differs, so a second erasure reports nothing removed.
		return array_diff_assoc( $new, array_intersect_key( array_map( 'strval', $row ), $new ) );
	}

	/**
	 * A summary with a login, as a whole name, replaced. Shared with PrivacyExporter, which uses
	 * "another user" for the same job.
	 *
	 * @param string $summary Summary.
	 * @param string $login   The login to replace.
	 * @param string $with    What replaces it.
	 */
	public static function replace_login( string $summary, string $login, string $with ): string {
		// Login characters (sanitize_user()) on neither side, so "ann" is not replaced inside "annual".
		$pattern = '/(?<![\p{L}\p{N}_.@-])' . preg_quote( $login, '/' ) . '(?![\p{L}\p{N}_.@-])/u';
		// A callback, so that $with is inserted as it is, with no $1 or \1 read from it.
		$result = preg_replace_callback( $pattern, static fn(): string => $with, $summary );
		return is_string( $result ) ? $result : $summary;
	}
}
