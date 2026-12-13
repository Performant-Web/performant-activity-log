<?php
/**
 * UserAgent: browser and system families only, never the full user agent (issue #4).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use Performant\ActivityLog\UserAgent;
use WP_UnitTestCase;

/**
 * Covers UserAgent.
 */
class UserAgentTest extends WP_UnitTestCase {

	/**
	 * User agents and their summaries.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function user_agents(): array {
		return array(
			'Chrome on Windows'  => array( 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36', 'Chrome on Windows' ),
			'Edge on Windows'    => array( 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 Edg/131.0.0.0', 'Edge on Windows' ),
			'Opera on macOS'     => array( 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36 OPR/115.0.0.0', 'Opera on macOS' ),
			'Firefox on Linux'   => array( 'Mozilla/5.0 (X11; Linux x86_64; rv:133.0) Gecko/20100101 Firefox/133.0', 'Firefox on Linux' ),
			'Safari on macOS'    => array( 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Safari/605.1.15', 'Safari on macOS' ),
			'Safari on iOS'      => array( 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1', 'Safari on iOS' ),
			'Chrome on iOS'      => array( 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/131.0.6778.73 Mobile/15E148 Safari/604.1', 'Chrome on iOS' ),
			'Chrome on Android'  => array( 'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36', 'Chrome on Android' ),
			'Samsung on Android' => array( 'Mozilla/5.0 (Linux; Android 14; SM-S918B) AppleWebKit/537.36 (KHTML, like Gecko) SamsungBrowser/26.0 Chrome/122.0.0.0 Mobile Safari/537.36', 'Samsung Internet on Android' ),
			'Chrome on ChromeOS' => array( 'Mozilla/5.0 (X11; CrOS x86_64 14541.0.0) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36', 'Chrome on ChromeOS' ),
			'WordPress loopback' => array( 'WordPress/6.8; https://example.com', 'WordPress' ),
			'curl'               => array( 'curl/8.5.0', 'curl' ),
			'unknown'            => array( 'SomeBot/1.0', 'Other' ),
			'unknown on Linux'   => array( 'SomeBot/1.0 (Linux)', 'Other on Linux' ),
			'empty'              => array( '', '' ),
		);
	}

	/**
	 * Each user agent gives its families.
	 *
	 * @dataProvider user_agents
	 *
	 * @param string $user_agent User agent.
	 * @param string $expected   Summary.
	 */
	public function test_summarise( string $user_agent, string $expected ) {
		$this->assertSame( $expected, UserAgent::summarise( $user_agent ) );
	}

	public function test_a_long_user_agent_gives_a_short_summary() {
		$summary = UserAgent::summarise( 'Mozilla/5.0 (Windows NT 10.0) ' . str_repeat( 'x', 5000 ) . ' Firefox/133.0' );

		$this->assertSame( 'Firefox on Windows', $summary );
	}
}
