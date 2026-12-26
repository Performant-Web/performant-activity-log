<?php
/**
 * The few WP-CLI classes and functions Cli\ListCommand uses, for PHPStan (scanFiles) and for
 * tests/phpunit/ListCommandTest.php, which runs without WP-CLI. They behave like WP-CLI where the
 * tests look: error() throws an ExitException with code 1 (WP-CLI's capture-exit mode), and
 * format_items() prints json and csv as WP-CLI does. Never loaded by the plugin; the WP_CLI
 * constant is not defined here, so nothing else changes behaviour.
 *
 * @package Performant\ActivityLog
 */

// phpcs:disable

namespace WP_CLI {

	if ( ! class_exists( ExitException::class ) ) {
		class ExitException extends \Exception {}
	}

	if ( ! class_exists( Runner::class ) ) {
		class Runner {
			/** @var array<string, mixed> Global options typed on the command line (private in WP-CLI, read through Runner::__get()). */
			public array $runtime_config = array();
		}
	}
}

namespace WP_CLI\Utils {

	if ( ! function_exists( __NAMESPACE__ . '\format_items' ) ) {
		/**
		 * @param string                           $format json, csv or table.
		 * @param array<int, array<string, mixed>> $items  Rows.
		 * @param string[]                         $fields Columns.
		 */
		function format_items( $format, $items, $fields ): void {
			$rows = array();
			foreach ( $items as $item ) {
				$rows[] = array_intersect_key( array_merge( array_fill_keys( $fields, '' ), $item ), array_flip( $fields ) );
			}
			if ( 'json' === $format ) {
				echo json_encode( $rows );
				return;
			}
			$out = fopen( 'php://output', 'w' );
			fputcsv( $out, $fields, ',', '"', '\\' );
			foreach ( $rows as $row ) {
				fputcsv( $out, array_values( $row ), ',', '"', '\\' );
			}
			fclose( $out );
		}
	}
}

namespace {

	if ( ! class_exists( 'WP_CLI' ) ) {
		class WP_CLI {
			/** @var array<string, mixed> Commands added, by name. */
			public static array $commands = array();

			/** @var \WP_CLI\Runner|null */
			private static $runner = null;

			public static function get_runner(): \WP_CLI\Runner {
				return self::$runner ??= new \WP_CLI\Runner();
			}

			/**
			 * @param string $name     Command name.
			 * @param mixed  $callable Class or callable.
			 */
			public static function add_command( $name, $callable ): bool {
				self::$commands[ $name ] = $callable;
				return true;
			}

			/** @var string[] Warnings given, in order. */
			public static array $warnings = array();

			/**
			 * @param string $message Message.
			 */
			public static function warning( $message ): void {
				self::$warnings[] = $message;
			}

			/**
			 * @param string $message Message.
			 * @return never
			 */
			public static function error( $message ) {
				throw new \WP_CLI\ExitException( $message, 1 );
			}
		}
	}
}
