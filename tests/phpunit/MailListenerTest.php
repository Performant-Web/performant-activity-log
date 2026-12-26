<?php
/**
 * Listeners\Mail: failed emails, collapsed per error code and source, no address or subject (F15, SPEC §7).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

require_once __DIR__ . '/RecorderTestCase.php';

/**
 * Covers Listeners\Mail.
 */
class MailListenerTest extends RecorderTestCase {

	public function set_up() {
		parent::set_up();
		$this->forget_buffer();
	}

	/**
	 * Fire core's failure hook.
	 *
	 * @param int $code PHPMailer's exception code.
	 */
	private function send_failure( int $code = 2 ): void {
		$error = new \WP_Error(
			'wp_mail_failed',
			'SMTP Error: secret-host',
			array(
				'to'                       => array( 'a@example.com', 'b@example.com' ),
				'subject'                  => 'Your code 1234',
				'message'                  => 'body',
				'headers'                  => array(),
				'phpmailer_exception_code' => $code,
			)
		);
		do_action( 'wp_mail_failed', $error ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hook.
	}

	public function test_a_failed_send_is_one_row_with_counts_and_codes_only() {
		$this->send_failure();
		$rows = $this->flushed_rows();

		$this->assertCount( 1, $rows );
		$this->assertSame( array( 'email', 'failed', 'mail', '' ), array( $rows[0]['type'], $rows[0]['action'], $rows[0]['object_type'], $rows[0]['object_id'] ) );
		$this->assertSame( 2, $rows[0]['data']['recipients'] );
		$this->assertSame( '2', $rows[0]['data']['error_code'] );
		$this->assertSame( 1, $rows[0]['data']['count'] );
		$this->assertSame( '', $rows[0]['ip'] );
		$this->assertSame( '', $rows[0]['ua_short'] );

		$all = wp_json_encode( $rows[0] );
		foreach ( array( 'a@example.com', 'Your code', 'body', 'secret-host' ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $all );
		}
	}

	public function test_fifty_failures_are_one_row() {
		for ( $i = 0; $i < 50; $i++ ) {
			$this->send_failure();
		}
		$rows = $this->flushed_rows();

		$this->assertCount( 1, $rows );
		$this->assertSame( 50, $rows[0]['data']['count'] );
	}

	public function test_a_different_code_starts_its_own_row() {
		$this->send_failure( 2 );
		$this->send_failure( 3 );
		$this->assertCount( 2, $this->flushed_rows() );
	}

	public function test_a_different_source_starts_its_own_row() {
		$this->send_failure();
		\Performant\ActivityLog\Recorder::flush();
		$dir = trailingslashit( WP_PLUGIN_DIR ) . 'perflog-fake-mailer';
		wp_mkdir_p( $dir );
		file_put_contents( $dir . '/send.php', '<?php return static function ( $fn ) { $fn(); };' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		try {
			( include $dir . '/send.php' )( fn() => $this->send_failure() );
			$rows = $this->flushed_rows();
		} finally {
			wp_delete_file( $dir . '/send.php' );
			rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}

		$this->assertCount( 2, $rows );
		$this->assertSame( 'perflog-fake-mailer', $rows[0]['data']['source'] );
		$this->assertNotSame( 'perflog-fake-mailer', $rows[1]['data']['source'] ?? '' );
		$this->assertStringContainsString( '(perflog-fake-mailer)', $rows[0]['summary'] );
	}
}
