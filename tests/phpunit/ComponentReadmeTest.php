<?php
/**
 * Each component folder's README lists every class in it, and every test file it names exists
 * (issue #65, STANDARDS §10.7). A new class without a README row fails here, naming the file.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use WP_UnitTestCase;

/**
 * A pure file scan: no WordPress state is used.
 */
class ComponentReadmeTest extends WP_UnitTestCase {

	/**
	 * The folders that must have a README, relative to the plugin root. A new folder is not
	 * required to have one until it is added here.
	 */
	private const FOLDERS = array( 'src', 'src/Admin', 'src/Listeners' );

	public function test_every_class_is_named_in_its_folders_readme() {
		$problems = array();
		foreach ( self::FOLDERS as $folder ) {
			$readme = self::root() . "/{$folder}/README.md";
			$this->assertFileExists( $readme );

			$files = glob( self::root() . "/{$folder}/*.php" );
			$this->assertNotEmpty( $files, "No PHP files found in {$folder}." );

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file in a test.
			foreach ( self::missing( $files, (string) file_get_contents( $readme ) ) as $file ) {
				$problems[] = "{$folder}/{$file} is not named in {$folder}/README.md";
			}
		}

		$this->assertSame( array(), $problems, implode( "\n", $problems ) );
	}

	public function test_every_test_file_a_readme_names_exists() {
		$problems = array();
		foreach ( self::FOLDERS as $folder ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file in a test.
			$readme = (string) file_get_contents( self::root() . "/{$folder}/README.md" );
			preg_match_all( '/`(tests\/[^`]+)`/', $readme, $matches );
			$this->assertNotEmpty( $matches[1], "{$folder}/README.md names no test file." );

			foreach ( $matches[1] as $path ) {
				if ( ! is_file( self::root() . '/' . $path ) ) {
					$problems[] = "{$folder}/README.md names {$path}, which does not exist";
				}
			}
		}

		$this->assertSame( array(), $problems, implode( "\n", $problems ) );
	}

	public function test_the_scan_catches_a_class_missing_from_the_readme() {
		$files  = array( '/x/src/Store.php', '/x/src/Recorder.php', '/x/src/functions.php', '/x/src/Masker.php' );
		$readme = "| `Store` | … |\n| `functions.php` | … |\nThe Recorder, not in backticks.\nOnly `MaskerTest` here.";

		$this->assertSame( array( 'Recorder.php', 'Masker.php' ), self::missing( $files, $readme ) );
	}

	/**
	 * The files whose class (or, for functions.php, the file name) is not in backticks in the README.
	 *
	 * @param string[] $files  Paths to PHP files.
	 * @param string   $readme The README's text.
	 * @return string[] Base names of the files not named.
	 */
	private static function missing( array $files, string $readme ): array {
		$missing = array();
		foreach ( $files as $file ) {
			$name = basename( $file );
			$text = 'functions.php' === $name ? $name : basename( $name, '.php' );
			if ( false === strpos( $readme, '`' . $text . '`' ) ) {
				$missing[] = $name;
			}
		}
		return $missing;
	}

	private static function root(): string {
		return dirname( __DIR__, 2 );
	}
}
