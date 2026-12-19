<?php
/**
 * The weekly summary email's text (#196, SPEC F8, §7 SummaryEmail).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use Performant\ActivityLog\SummaryEmail;
use WP_UnitTestCase;

/**
 * SummaryEmail builds the subject and the plain-text body from a week's figures.
 */
class SummaryEmailTest extends WP_UnitTestCase {

	private const LOG_URL = 'http://example.org/wp-admin/tools.php?page=perflog';

	/**
	 * A fixed week.
	 *
	 * @return array<string, mixed>
	 */
	private function week(): array {
		return array(
			'total'         => 15,
			'types'         => array(
				'post'   => 4,
				'auth'   => 6,
				'plugin' => 2,
				'theme'  => 1,
				'media'  => 2,
			),
			'failed_logins' => 7,
			'users'         => array( array( 'Ada Lovelace', 9 ), array( 'Bea', 1 ) ),
			'extensions'    => array(
				array( 'plugin', 'updated', 'Akismet', '5.3' ),
				array( 'theme', 'activated', 'Twenty Twenty-Five', '1.0' ),
				array( 'plugin', 'deleted', 'Hello Dolly', '' ),
			),
		);
	}

	public function test_the_subject(): void {
		$this->assertSame( '[My Site] Activity log: 1 December 2026 to 7 December 2026', SummaryEmail::subject( $this->week(), 'My Site', '1 December 2026', '7 December 2026' ) );
	}

	/**
	 * Runs $build with the site at http://example.org. A filter, as the test
	 * environment may pin the address with WP_HOME, which update_option() can't change.
	 *
	 * @param callable $build What to run.
	 * @return mixed What $build returns.
	 */
	private function on_example_org( callable $build ) {
		$home = static fn( string $url, string $path ): string => 'http://example.org' . ( '' === $path ? '' : '/' . ltrim( $path, '/' ) );
		add_filter( 'home_url', $home, 10, 2 );
		try {
			return $build();
		} finally {
			remove_filter( 'home_url', $home, 10 );
		}
	}

	public function test_the_body_line_for_line(): void {
		$lines = $this->on_example_org(
			fn() => explode( "\n", SummaryEmail::body( $this->week(), self::LOG_URL, '1 December 2026', '7 December 2026' ) )
		);

		$expected = array(
			'Activity on example.org from 1 December 2026 to 7 December 2026.',
			'',
			'Events by type:',
			'  auth: 6',
			'  post: 4',
			'  media: 2',
			'  plugin: 2',
			'  theme: 1',
			'',
			'Failed logins: 7',
			'',
			'Most active users:',
			'  Ada Lovelace: 9 events',
			'  Bea: 1 event',
			'',
			'Plugins and themes changed:',
			'  Plugin Akismet updated to 5.3',
			'  Theme Twenty Twenty-Five activated',
			'  Plugin Hello Dolly deleted',
			'',
			'See the full log: ' . self::LOG_URL,
			'',
			'You get this email because the weekly summary is on in Tools → Activity Log → Settings. Turn it off there.',
			'',
		);
		if ( is_multisite() ) {
			$expected[0] = 'Activity across ' . get_blog_count() . ' sites of ' . get_network()->site_name . ' from 1 December 2026 to 7 December 2026.';
		}
		$this->assertSame( $expected, $lines );
	}

	public function test_twenty_five_changes_print_twenty_and_and_five_more(): void {
		$week               = $this->week();
		$week['types']      = array( 'plugin' => 25 );
		$week['extensions'] = array_fill( 0, 20, array( 'plugin', 'activated', 'Akismet', '5.3' ) );

		$body = SummaryEmail::body( $week, self::LOG_URL, 'a', 'b' );

		$this->assertSame( 20, substr_count( $body, "  Plugin Akismet activated\n" ) );
		$this->assertStringContainsString( "  Plugin Akismet activated\n  and 5 more\n", $body );
	}

	public function test_an_empty_week_prints_none(): void {
		$week = array(
			'total'         => 1,
			'types'         => array( 'post' => 1 ),
			'failed_logins' => 0,
			'users'         => array(),
			'extensions'    => array(),
		);

		$body = SummaryEmail::body( $week, self::LOG_URL, 'a', 'b' );

		$this->assertStringContainsString( "Failed logins: 0\n", $body );
		$this->assertStringContainsString( "Most active users:\n  None.\n", $body );
		$this->assertStringContainsString( "Plugins and themes changed:\n  None.\n", $body );
	}

	public function test_the_body_has_no_email_ip_or_other_url(): void {
		$body = SummaryEmail::body( $this->week(), self::LOG_URL, 'a', 'b' );

		$this->assertStringNotContainsString( '@', $body );
		$this->assertDoesNotMatchRegularExpression( '/\b\d{1,3}(\.\d{1,3}){3}\b/', $body );
		$this->assertSame( 1, preg_match_all( '#https?://\S+#', $body, $urls ) );
		$this->assertSame( array( self::LOG_URL ), $urls[0] );
	}
}
