<?php
/**
 * Each component folder's README lists every class in it, and every test file it names exists
 * (issues #65 and #124, STANDARDS §10.7). Every folder directly under src/ is scanned. A new class without a README row fails here, naming the file.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use WP_UnitTestCase;

/**
 * A pure file scan: no WordPress state is used.
 */
class ComponentReadmeTest extends WP_UnitTestCase {

	public function test_every_class_is_named_in_its_folders_readme() {
		$problems = array();
		foreach ( self::folders() as $folder ) {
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
		foreach ( self::folders() as $folder ) {
			$path = self::root() . "/{$folder}/README.md";
			$this->assertFileExists( $path );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file in a test.
			$readme = (string) file_get_contents( $path );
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

	public function test_every_folder_under_src_is_scanned() {
		$folders = self::folders();

		foreach ( array( 'src', 'src/Admin', 'src/Listeners', 'src/Cli' ) as $folder ) {
			$this->assertContains( $folder, $folders );
		}
	}

	/**
	 * The folders that must have a README, relative to the plugin root: `src` and every folder
	 * directly under it, found on disk so a new one can't be missed (issue #124).
	 *
	 * @return string[]
	 */
	private static function folders(): array {
		$folders = array( 'src' );
		foreach ( (array) glob( self::root() . '/src/*', GLOB_ONLYDIR ) as $path ) {
			$folders[] = 'src/' . basename( (string) $path );
		}
		return $folders;
	}

	private static function root(): string {
		return dirname( __DIR__, 2 );
	}
}
