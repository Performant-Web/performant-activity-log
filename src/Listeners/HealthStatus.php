<?php
/**
 * Site Health status changes, as `site_health` events (F14).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Listeners;

use Performant\ActivityLog\Store;

/**
 * Keeps the results WordPress's weekly Site Health check computes, and at shutdown records the
 * tests whose status differs from the newest `site_health` event naming them. Tests with no such
 * event share one `checked` event, so a fresh install writes one row. No check is run by us, and
 * the Tools → Site Health screen's own runs are ignored. Hooking costs no query.
 */
final class HealthStatus {

	private const STATUSES = array( 'good', 'recommended', 'critical' );

	/**
	 * Kept results this request: test slug => status and label.
	 *
	 * @var array<string, array{status: string, label: string}>
	 */
	private array $results = array();

	/**
	 * Hook up.
	 */
	public function hook(): void {
		add_filter( 'site_status_test_result', array( $this, 'result' ) );
	}

	/**
	 * A test result. Returned unchanged; kept only during the weekly scheduled check.
	 *
	 * @param mixed $result The result.
	 * @return mixed
	 */
	public function result( $result ) {
		if ( ! doing_action( 'wp_site_health_scheduled_check' ) || ! is_array( $result ) ) {
			return $result;
		}
		$test   = $result['test'] ?? null;
		$status = $result['status'] ?? null;
		if ( ! is_string( $test ) || '' === $test || ! is_string( $status ) || ! in_array( $status, self::STATUSES, true ) ) {
			return $result;
		}
		$label = isset( $result['label'] ) && is_string( $result['label'] ) ? $result['label'] : '';
		if ( array() === $this->results ) {
			add_action( 'shutdown', array( $this, 'record' ), 0 );
		}
		$this->results[ $test ] = array(
			'status' => $status,
			'label'  => mb_substr( wp_strip_all_tags( $label ), 0, 200 ),
		);
		return $result;
	}

	/**
	 * Compare with the log and record. Hooked on shutdown at 0, before the Recorder's flush.
	 */
	public function record(): void {
		$results = $this->results;
		if ( array() === $results ) {
			return;
		}
		$this->results = array();
		remove_action( 'shutdown', array( $this, 'record' ), 0 );
		try {
			$previous = $this->previous();
			$unseen   = array();
			foreach ( $results as $test => $now ) {
				$test = (string) $test;
				if ( ! isset( $previous[ $test ] ) ) {
					$unseen[ $test ] = $now['status'];
				} elseif ( $previous[ $test ] !== $now['status'] ) {
					self::changed( $test, $previous[ $test ], $now );
				}
			}
			if ( array() !== $unseen ) {
				self::checked( $unseen );
			}
		} catch ( \Throwable $error ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- debugging only, as the Recorder's (P1: never break the site).
				error_log( 'Performant Activity Log: an event was not recorded: ' . $error->getMessage() );
			}
		}
	}

	/**
	 * Each test's status in its newest event, from the latest 100 `site_health` rows.
	 *
	 * @return array<string, string>
	 */
	private function previous(): array {
		global $wpdb;
		$suppressed = $wpdb->suppress_errors( true );
		try {
			$rows = Store::query(
				array(
					'type'     => 'site_health',
					'per_page' => 100,
				)
			)['rows'];
		} finally {
			$wpdb->suppress_errors( $suppressed );
		}
		$previous = array();
		foreach ( $rows as $row ) {
			$data = is_array( $row['data'] ?? null ) ? $row['data'] : array();
			if ( 'status_changed' === ( $row['action'] ?? '' ) && '' !== (string) ( $row['object_id'] ?? '' ) ) {
				$test = (string) $row['object_id'];
				if ( ! isset( $previous[ $test ] ) && is_string( $data['new'] ?? null ) ) {
					$previous[ $test ] = $data['new'];
				}
			} elseif ( is_array( $data['tests'] ?? null ) ) {
				foreach ( $data['tests'] as $test => $status ) {
					if ( ! isset( $previous[ (string) $test ] ) && is_string( $status ) ) {
						$previous[ (string) $test ] = $status;
					}
				}
			}
		}
		return $previous;
	}

	/**
	 * Record a changed status.
	 *
	 * @param string                               $test Test slug.
	 * @param string                               $old  Previous status.
	 * @param array{status: string, label: string} $now  The new result.
	 */
	private static function changed( string $test, string $old, array $now ): void {
		perflog_record(
			array(
				'type'        => 'site_health',
				'action'      => 'status_changed',
				'summary'     => sprintf(
					/* translators: 1: test label, 2: old status, 3: new status. */
					__( 'Site Health: %1$s (was %2$s, now %3$s)', 'performant-activity-log' ),
					'' !== $now['label'] ? $now['label'] : $test,
					$old,
					$now['status']
				),
				'object_type' => 'test',
				'object_id'   => $test,
				'data'        => array(
					'old'   => $old,
					'new'   => $now['status'],
					'label' => $now['label'],
				),
			)
		);
	}

	/**
	 * Record the first statuses seen, in one event.
	 *
	 * @param array<string, string> $tests Test slug => status.
	 */
	private static function checked( array $tests ): void {
		ksort( $tests );
		perflog_record(
			array(
				'type'        => 'site_health',
				'action'      => 'checked',
				'summary'     => sprintf(
					/* translators: %d: number of tests. */
					_n( 'Site Health: first status recorded for %d test', 'Site Health: first status recorded for %d tests', count( $tests ), 'performant-activity-log' ),
					count( $tests )
				),
				'object_type' => 'test',
				'object_id'   => '',
				'data'        => array( 'tests' => $tests ),
			)
		);
	}
}
