<?php
/**
 * The weekly summary email's text.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog;

/**
 * Builds the subject and the plain-text body of the weekly summary (F8, SPEC §7) from a week's
 * figures (StoreSummary::week()). No query, no hooks. No event details, IP addresses or email
 * addresses, and no URL other than the log screen's.
 */
final class SummaryEmail {

	/**
	 * The subject: "[<site name>] Activity log: <from> to <to>".
	 *
	 * @param array<string, mixed> $week      The figures (unused; kept so both builders take the same week).
	 * @param string               $site_name The site's (or network's) name.
	 * @param string               $from      The first day, as a local date.
	 * @param string               $to        The last day, as a local date.
	 */
	public static function subject( array $week, string $site_name, string $from, string $to ): string {
		unset( $week );
		/* translators: 1: site name, 2: first day, 3: last day. */
		return sprintf( __( '[%1$s] Activity log: %2$s to %3$s', 'performant-activity-log' ), $site_name, $from, $to );
	}

	/**
	 * The plain-text body, one "\n" per line.
	 *
	 * @param array<string, mixed> $week    The figures, as StoreSummary::week() gives them.
	 * @param string               $log_url The log screen.
	 * @param string               $from    The first day, as a local date.
	 * @param string               $to      The last day, as a local date.
	 */
	public static function body( array $week, string $log_url, string $from, string $to ): string {
		$lines = array_merge(
			array( self::opening( $from, $to ), '', __( 'Events by type:', 'performant-activity-log' ) ),
			self::types( (array) ( $week['types'] ?? array() ) ),
			array(
				'',
				/* translators: %s: number of failed login attempts. */
				sprintf( __( 'Failed logins: %s', 'performant-activity-log' ), number_format_i18n( (int) ( $week['failed_logins'] ?? 0 ) ) ),
				'',
				__( 'Most active users:', 'performant-activity-log' ),
			),
			self::users( (array) ( $week['users'] ?? array() ) ),
			array( '', __( 'Plugins and themes changed:', 'performant-activity-log' ) ),
			self::extensions( $week ),
			array(
				'',
				/* translators: %s: the log screen's address. */
				sprintf( __( 'See the full log: %s', 'performant-activity-log' ), $log_url ),
				'',
				__( 'You get this email because the weekly summary is on in Tools → Activity Log → Settings. Turn it off there.', 'performant-activity-log' ),
			)
		);
		return implode( "\n", $lines ) . "\n";
	}

	/**
	 * The first line: the site's host, or on multisite the network and how many sites it has.
	 *
	 * @param string $from First day.
	 * @param string $to   Last day.
	 */
	private static function opening( string $from, string $to ): string {
		if ( is_multisite() ) {
			$network = get_network();
			$count   = get_blog_count();
			/* translators: 1: number of sites, 2: network name, 3: first day, 4: last day. */
			return sprintf( _n( 'Activity across %1$s site of %2$s from %3$s to %4$s.', 'Activity across %1$s sites of %2$s from %3$s to %4$s.', $count, 'performant-activity-log' ), number_format_i18n( $count ), $network ? $network->site_name : '', $from, $to );
		}
		/* translators: 1: the site's host name, 2: first day, 3: last day. */
		return sprintf( __( 'Activity on %1$s from %2$s to %3$s.', 'performant-activity-log' ), (string) wp_parse_url( home_url(), PHP_URL_HOST ), $from, $to );
	}

	/**
	 * One line per type with events, by count descending, then name.
	 *
	 * @param array<string, int> $types Count per type.
	 * @return string[]
	 */
	private static function types( array $types ): array {
		$types = array_filter( array_map( 'intval', $types ) );
		uksort( $types, static fn( $a, $b ): int => array( $types[ $b ], (string) $a ) <=> array( $types[ $a ], (string) $b ) );
		$lines = array();
		foreach ( $types as $type => $count ) {
			$lines[] = '  ' . $type . ': ' . number_format_i18n( $count );
		}
		return $lines;
	}

	/**
	 * One line per user, or "None.".
	 *
	 * @param array<int, array{0: string, 1: int}> $users Label and count.
	 * @return string[]
	 */
	private static function users( array $users ): array {
		$lines = array();
		foreach ( array_slice( $users, 0, StoreSummary::USERS ) as $user ) {
			/* translators: 1: user's display name, 2: number of events. */
			$lines[] = '  ' . sprintf( _n( '%1$s: %2$s event', '%1$s: %2$s events', (int) $user[1], 'performant-activity-log' ), $user[0], number_format_i18n( (int) $user[1] ) );
		}
		return $lines ? $lines : array( '  ' . __( 'None.', 'performant-activity-log' ) );
	}

	/**
	 * One line per plugin or theme change, newest first, "and <n> more" when the week had more, or "None.".
	 *
	 * @param array<string, mixed> $week The figures.
	 * @return string[]
	 */
	private static function extensions( array $week ): array {
		$changes = array_slice( (array) ( $week['extensions'] ?? array() ), 0, StoreSummary::EXTENSIONS );
		$lines   = array_map( array( self::class, 'extension' ), $changes );
		$types   = (array) ( $week['types'] ?? array() );
		$more    = (int) ( $types['plugin'] ?? 0 ) + (int) ( $types['theme'] ?? 0 ) - count( $changes );
		if ( $more > 0 ) {
			/* translators: %s: number of further plugin and theme changes. */
			$lines[] = '  ' . sprintf( __( 'and %s more', 'performant-activity-log' ), number_format_i18n( $more ) );
		}
		return $lines ? $lines : array( '  ' . __( 'None.', 'performant-activity-log' ) );
	}

	/**
	 * "Plugin <name> <action>", with " to <version>" for an update.
	 *
	 * @param array{0: string, 1: string, 2: string, 3: string} $change Type, action, name, version.
	 */
	private static function extension( array $change ): string {
		[ $type, $action, $name, $version ] = $change;

		$actions = array(
			'activated'   => __( 'activated', 'performant-activity-log' ),
			'deactivated' => __( 'deactivated', 'performant-activity-log' ),
			'installed'   => __( 'installed', 'performant-activity-log' ),
			'updated'     => __( 'updated', 'performant-activity-log' ),
			'deleted'     => __( 'deleted', 'performant-activity-log' ),
		);
		$word    = 'theme' === $type ? __( 'Theme', 'performant-activity-log' ) : __( 'Plugin', 'performant-activity-log' );
		$line    = '  ' . $word . ' ' . $name . ' ' . ( $actions[ $action ] ?? $action );
		if ( 'updated' === $action && '' !== $version ) {
			/* translators: %s: version number. */
			$line .= ' ' . sprintf( __( 'to %s', 'performant-activity-log' ), $version );
		}
		return $line;
	}
}
