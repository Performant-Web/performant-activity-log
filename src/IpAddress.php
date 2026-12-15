<?php
/**
 * IP addresses as the "IP addresses" setting says to store them (SPEC F4).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog;

/**
 * Pure functions, no hooks, no queries. Anonymised means the network, not the host: IPv4 keeps its
 * first three octets (the /24), IPv6 its first 64 bits (the /64). An IPv4 address written as IPv6
 * (`::ffff:203.0.113.5`) is an IPv4 client, so it keeps its /24, still written as IPv6.
 */
final class IpAddress {

	/** The IPv4-mapped IPv6 prefix: ten zero bytes, then two 0xff. */
	private const MAPPED_PREFIX = "\0\0\0\0\0\0\0\0\0\0\xff\xff";

	/**
	 * The address to store for a setting value.
	 *
	 * @param string $ip      A valid address, or ''.
	 * @param int    $setting Settings::IP_FULL, IP_ANONYMISED or IP_NONE.
	 */
	public static function stored( string $ip, int $setting ): string {
		if ( Settings::IP_NONE === $setting ) {
			return '';
		}
		return Settings::IP_ANONYMISED === $setting ? self::anonymise( $ip ) : $ip;
	}

	/**
	 * The address with its host part zeroed, or '' when it is not an address.
	 *
	 * @param string $ip An IPv4 or IPv6 address.
	 */
	public static function anonymise( string $ip ): string {
		if ( false === filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return '';
		}
		$packed = inet_pton( $ip );
		if ( false === $packed ) {
			return '';
		}
		if ( 4 === strlen( $packed ) || str_starts_with( $packed, self::MAPPED_PREFIX ) ) {
			$packed = substr( $packed, 0, -1 ) . "\0";
		} else {
			$packed = substr( $packed, 0, 8 ) . str_repeat( "\0", 8 );
		}
		$anonymised = inet_ntop( $packed );
		return false === $anonymised ? '' : $anonymised;
	}
}
