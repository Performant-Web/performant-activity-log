<?php
/**
 * Admin CSS stays right-to-left safe: logical properties only, no physical left/right (issue #64,
 * STANDARDS §7.5). WordPress flips its own admin CSS for RTL sites; ours has no -rtl.css file, so
 * it must not say "left" or "right" at all.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use WP_UnitTestCase;

/**
 * Scans every assets/css/*.css file. A pure file scan: no WordPress state is used.
 */
class AdminCssTest extends WP_UnitTestCase {

	/**
	 * Physical left/right properties and values, each with the logical form to use instead.
	 */
	private const PHYSICAL = array(
		'/\b(margin|padding|border)-(left|right)\b/i'    => 'use margin-inline-start/-end, padding-inline-*, border-inline-*',
		'/\bborder-(top|bottom)-(left|right)-radius\b/i' => 'use border-start-start-radius and friends',
		'/(^|[;{\s])(left|right)\s*:/i'                  => 'use inset-inline-start/-end',
		'/\bfloat\s*:\s*(left|right)\b/i'                => 'use float: inline-start/inline-end',
		'/\b(text-align|clear)\s*:\s*(left|right)\b/i'   => 'use start/end',
	);

	public function test_admin_css_has_no_physical_left_or_right() {
		$files = glob( dirname( __DIR__, 2 ) . '/assets/css/*.css' );
		$this->assertNotEmpty( $files, 'No CSS files found to scan.' );

		$problems = array();
		foreach ( $files as $file ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file in a test.
			foreach ( self::physical_rules( (string) file_get_contents( $file ) ) as $problem ) {
				$problems[] = basename( $file ) . ':' . $problem;
			}
		}

		$this->assertSame( array(), $problems, "Physical left/right CSS breaks right-to-left sites:\n" . implode( "\n", $problems ) );
	}

	public function test_the_scan_catches_physical_rules_and_allows_logical_ones() {
		$css = ".a {\n\tmargin-left: 4px;\n}\n.b { padding-right: 1px; float: left; }\n.c {\n\tright: 0;\n\ttext-align: right;\n}\n"
			. ".d {\n\tmargin-inline-start: 4px;\n\ttext-align: start;\n\tinset-inline-end: 0;\n\tbox-shadow: none;\n}\n"
			. "/* margin-left: 4px; in a comment is fine */\n.e { border-top-left-radius: 2px; }\n";

		$lines = array_map(
			static fn( string $problem ): string => strtok( $problem, ' ' ),
			self::physical_rules( $css )
		);

		$this->assertSame( array( '2', '4', '4', '6', '7', '16' ), $lines );
	}

	/**
	 * Below 783px wp-admin caps number fields at max-width 4.375em, which cut "10000" to "1000(".
	 */
	public function test_the_number_field_lifts_wp_admins_narrow_screen_cap() {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file in a test.
		$css = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/css/admin-log.css' );

		$this->assertMatchesRegularExpression(
			'/input\[type="number"\]\s*\{[^}]*max-inline-size\s*:\s*100%/',
			$css
		);
	}

	/**
	 * #241: below wp-admin's 782px breakpoint each row stacks its cells with their column names.
	 */
	public function test_the_narrow_screen_rule_stacks_rows_inside_the_782px_query() {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file in a test.
		$css = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/css/admin-log.css' );

		$this->assertSame( 1, preg_match( '/@media screen and \(max-width: 782px\)\s*\{(.*)\n\}/s', $css, $m ), 'No 782px media query.' );
		$this->assertStringContainsString( 'attr(data-colname)', $m[1] );
		$this->assertStringContainsString( 'table.diff', $m[1] );
		$this->assertSame( array(), self::physical_rules( $m[1] ) );
	}

	/**
	 * Finds physical left/right rules in a stylesheet, ignoring comments.
	 *
	 * @param string $css Stylesheet contents.
	 * @return string[] One "<line> <rule>: <hint>" entry per finding.
	 */
	private static function physical_rules( string $css ): array {
		// Blank out comments but keep their newlines, so line numbers still match the file.
		$css = (string) preg_replace_callback(
			'#/\*.*?\*/#s',
			static fn( array $m ): string => str_repeat( "\n", substr_count( $m[0], "\n" ) ),
			$css
		);

		$found = array();
		foreach ( explode( "\n", $css ) as $index => $line ) {
			foreach ( self::PHYSICAL as $pattern => $hint ) {
				if ( preg_match( $pattern, $line ) ) {
					$found[] = ( $index + 1 ) . ' ' . trim( $line ) . ' (' . $hint . ')';
				}
			}
		}
		return $found;
	}
}
