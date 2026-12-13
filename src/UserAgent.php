<?php
/**
 * Summarises a user agent as browser and system families ("Chrome on Windows").
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog;

/**
 * A pure function: the full user agent is never stored, only the families it names, so the
 * summary is always short (well under the ua_short column's 100 characters).
 */
final class UserAgent {

	/**
	 * Browser family => pattern. Order matters: Edge and Opera also say Chrome, Chrome also says Safari.
	 */
	private const BROWSERS = array(
		'Edge'             => '/\bEdg(?:e|A|iOS)?\//',
		'Opera'            => '/\b(?:OPR|Opera)\//',
		'Samsung Internet' => '/\bSamsungBrowser\//',
		'Firefox'          => '/\b(?:Firefox|FxiOS)\//',
		'Chrome'           => '/\b(?:Chrome|CriOS)\//',
		'Safari'           => '/\bSafari\//',
		'WordPress'        => '/^WordPress\//',
		'curl'             => '/^curl\//',
	);

	/**
	 * System family => pattern. Order matters: iOS also says Mac OS X, Android also says Linux.
	 */
	private const SYSTEMS = array(
		'Windows'  => '/\bWindows\b/',
		'iOS'      => '/\b(?:iPhone|iPad|iPod)\b/',
		'macOS'    => '/\bMac OS X\b|\bMacintosh\b/',
		'Android'  => '/\bAndroid\b/',
		'ChromeOS' => '/\bCrOS\b/',
		'Linux'    => '/\bLinux\b/',
	);

	/**
	 * The summary: "Chrome on Windows", "Chrome", "Other on Linux", "Other", or '' for no user agent.
	 *
	 * @param string $user_agent The raw User-Agent header.
	 * @return string
	 */
	public static function summarise( string $user_agent ): string {
		if ( '' === trim( $user_agent ) ) {
			return '';
		}
		$browser = self::first_match( self::BROWSERS, $user_agent ) ?? 'Other';
		$system  = self::first_match( self::SYSTEMS, $user_agent );

		return null === $system ? $browser : $browser . ' on ' . $system;
	}

	/**
	 * The name of the first pattern that matches.
	 *
	 * @param array<string, string> $patterns   Name => regular expression.
	 * @param string                $user_agent The user agent.
	 * @return string|null
	 */
	private static function first_match( array $patterns, string $user_agent ): ?string {
		foreach ( $patterns as $name => $pattern ) {
			if ( preg_match( $pattern, $user_agent ) ) {
				return $name;
			}
		}
		return null;
	}
}
