<?php
/**
 * The personal-data exporter: a user's events in Tools → Export Personal Data.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog;

/**
 * Registered on `wp_privacy_personal_data_exporters` (CORE C13). Exports the events whose `user_id`
 * is the user, on every site of a network, 100 a page. Never `data`: it can hold other people's
 * content (a post's diff, another user's name).
 */
final class PrivacyExporter {

	/** The exporter's key in WordPress's list. */
	public const ID = 'performant-activity-log';

	/** Rows a page: Store::query()'s maximum. */
	private const PER_PAGE = 100;

	/**
	 * Site ID => its label, for the rows of one page.
	 *
	 * @var array<int, string>
	 */
	private array $sites = array();

	/**
	 * User ID => login, or null when the user no longer exists. Looked up once per user.
	 *
	 * @var array<int, string|null>
	 */
	private array $logins = array();

	/**
	 * Add the exporter. The filter runs only when an export does: no query on a page load.
	 */
	public function hook(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'register' ) );
	}

	/**
	 * Add ours to WordPress's exporters.
	 *
	 * @param mixed $exporters Exporters so far.
	 * @return mixed
	 */
	public function register( $exporters ) {
		if ( ! is_array( $exporters ) ) {
			return $exporters;
		}
		$exporters[ self::ID ] = array(
			'exporter_friendly_name' => __( 'Activity log', 'performant-activity-log' ),
			'callback'               => array( $this, 'export' ),
		);
		return $exporters;
	}

	/**
	 * One page of the user's events. An email of no user, or a missing table, exports nothing.
	 *
	 * @param string $email The email address the export is for.
	 * @param int    $page  Page, from 1.
	 * @return array{data: array<int, array<string, mixed>>, done: bool}
	 */
	public function export( $email, $page = 1 ): array {
		$user = get_user_by( 'email', (string) $email );
		if ( ! $user instanceof \WP_User || ! Store::exists() ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}

		$rows = Store::query(
			array(
				'user_id'  => $user->ID,
				'network'  => true,
				'per_page' => self::PER_PAGE,
				'page'     => max( 1, (int) $page ),
			)
		)['rows'];

		return array(
			'data' => array_map( fn( array $row ): array => $this->item( $row, $user->ID ), $rows ),
			'done' => count( $rows ) < self::PER_PAGE,
		);
	}

	/**
	 * One event as an export item.
	 *
	 * @param array<string, mixed> $row         Event row, as Store::query() gives it.
	 * @param int                  $exported_id The exported user's ID.
	 * @return array<string, mixed>
	 */
	private function item( array $row, int $exported_id ): array {
		$fields = array( __( 'When (UTC)', 'performant-activity-log' ) => (string) $row['ts'] );
		if ( is_multisite() ) {
			$fields[ __( 'Site', 'performant-activity-log' ) ] = $this->site( (int) $row['site_id'] );
		}
		$fields += array(
			__( 'Type', 'performant-activity-log' )       => (string) $row['type'],
			__( 'Action', 'performant-activity-log' )     => (string) $row['action'],
			__( 'Summary', 'performant-activity-log' )    => $this->summary( $row, $exported_id ),
			__( 'IP address', 'performant-activity-log' ) => (string) $row['ip'],
			__( 'Browser', 'performant-activity-log' )    => (string) $row['ua_short'],
		);

		$data = array();
		foreach ( $fields as $name => $value ) {
			$data[] = array(
				'name'  => $name,
				'value' => $value,
			);
		}
		return array(
			'group_id'          => 'perflog-activity',
			'group_label'       => __( 'Activity log', 'performant-activity-log' ),
			'group_description' => __( 'What you did on this site, as its activity log recorded it.', 'performant-activity-log' ),
			'item_id'           => 'perflog-event-' . (int) $row['id'],
			'data'              => $data,
		);
	}

	/**
	 * A row's Summary for the export. Where the row is about another user, their login is replaced
	 * as the eraser replaces it. When that user no longer exists the login can't be matched, so the
	 * whole Summary is withheld: nothing of theirs can slip through.
	 *
	 * @param array<string, mixed> $row         Event row.
	 * @param int                  $exported_id The exported user's ID.
	 */
	private function summary( array $row, int $exported_id ): string {
		$summary = (string) $row['summary'];
		if ( 'user' !== $row['object_type'] || (string) $exported_id === (string) $row['object_id'] ) {
			return $summary;
		}
		$login = $this->login( (int) $row['object_id'] );
		if ( null === $login ) {
			return __( 'An event about another user.', 'performant-activity-log' );
		}
		return PrivacyEraser::replace_login( $summary, $login, __( 'another user', 'performant-activity-log' ) );
	}

	/**
	 * A user's login, or null when the user no longer exists. Looked up once per user.
	 *
	 * @param int $user_id User ID.
	 */
	private function login( int $user_id ): ?string {
		if ( ! array_key_exists( $user_id, $this->logins ) ) {
			$user                     = get_userdata( $user_id );
			$this->logins[ $user_id ] = $user ? $user->user_login : null;
		}
		return $this->logins[ $user_id ];
	}

	/**
	 * A site's domain and path, or its ID when it no longer exists. Looked up once per site.
	 *
	 * @param int $site_id Site ID.
	 */
	private function site( int $site_id ): string {
		if ( ! isset( $this->sites[ $site_id ] ) ) {
			$site                    = get_site( $site_id );
			$this->sites[ $site_id ] = $site ? $site->domain . $site->path : '#' . $site_id;
		}
		return $this->sites[ $site_id ];
	}
}
