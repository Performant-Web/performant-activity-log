<?php
/**
 * IpAddress: the anonymiser and the stored form for each setting (SPEC F4, issue #33).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use Performant\ActivityLog\IpAddress;
use Performant\ActivityLog\Settings;
use WP_UnitTestCase;

/**
 * Covers IpAddress::anonymise() and IpAddress::stored().
 */
class IpAddressTest extends WP_UnitTestCase {

	/**
	 * Addresses and their anonymised form.
	 *
	 * @return array<string, array{string, string}>
	 */
	public function addresses(): array {
		return array(
			'IPv4 keeps the /24'                   => array( '203.0.113.57', '203.0.113.0' ),
			'IPv4 already at .0'                   => array( '203.0.113.0', '203.0.113.0' ),
			'IPv6 full form keeps the /64'         => array( '2001:0db8:0001:0002:0003:0004:0005:0006', '2001:db8:1:2::' ),
			'IPv6 compressed form keeps the /64'   => array( '2001:db8:1:2::abcd', '2001:db8:1:2::' ),
			'IPv6 with the compression in the /64' => array( '2001:db8::1', '2001:db8::' ),
			'IPv6 loopback'                        => array( '::1', '::' ),
			'IPv4-mapped IPv6 keeps the IPv4 /24'  => array( '::ffff:203.0.113.57', '::ffff:203.0.113.0' ),
			'IPv4-mapped IPv6 in hexadecimal'      => array( '::ffff:cb00:7139', '::ffff:203.0.113.0' ),
			'empty string'                         => array( '', '' ),
			'not an address'                       => array( 'not-an-ip', '' ),
		);
	}

	/**
	 * Each address anonymises as expected.
	 *
	 * @dataProvider addresses
	 *
	 * @param string $ip       The address.
	 * @param string $expected Its anonymised form.
	 */
	public function test_anonymise( string $ip, string $expected ) {
		$this->assertSame( $expected, IpAddress::anonymise( $ip ) );
	}

	public function test_stored_follows_the_setting() {
		$this->assertSame( '203.0.113.57', IpAddress::stored( '203.0.113.57', Settings::IP_FULL ) );
		$this->assertSame( '203.0.113.0', IpAddress::stored( '203.0.113.57', Settings::IP_ANONYMISED ) );
		$this->assertSame( '', IpAddress::stored( '203.0.113.57', Settings::IP_NONE ) );
		$this->assertSame( '', IpAddress::stored( '', Settings::IP_FULL ) );
	}
}
