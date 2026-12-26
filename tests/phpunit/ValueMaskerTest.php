<?php
/**
 * ValueMasker: values shaped like a key (F19 groundwork).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use Performant\ActivityLog\Masker;
use Performant\ActivityLog\ValueMasker;
use WP_UnitTestCase;

/**
 * Covers ValueMasker.
 */
class ValueMaskerTest extends WP_UnitTestCase {

	/**
	 * Values that must be masked.
	 *
	 * @return array<string, array{string}>
	 */
	public function secrets(): array {
		return array(
			'jwt'          => array( 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxIn0.c2lnbmF0dXJl' ),
			'hex 40'       => array( str_repeat( 'a1b2c3d4e5', 4 ) ),
			'hex 32'       => array( 'd41d8cd98f00b204e9800998ecf8427e' ),
			'base64 44'    => array( 'dGhpcyBpcyBhIHNlY3JldCBrZXkgMTIzNDU2Nzg5MA==' ),
			'base64url 43' => array( 'dGhpcy1pcy1hLXNlY3JldF9rZXktMTIzNDU2Nzg5MAx' ),
		);
	}

	/**
	 * Key shapes are secret.
	 *
	 * @dataProvider secrets
	 * @param string $value The value.
	 */
	public function test_key_shapes_are_secret( string $value ) {
		$this->assertTrue( ValueMasker::looks_like_secret( $value ) );
	}

	/**
	 * Values that must be kept.
	 *
	 * @return array<string, array{mixed}>
	 */
	public function not_secrets(): array {
		return array(
			'hex 19'       => array( 'a1b2c3d4e5f6a1b2c3d' ),
			'sentence'     => array( 'This is a long sentence that is not a key at all.' ),
			'uuid'         => array( '123e4567-e89b-12d3-a456-426614174000' ),
			'url'          => array( 'https://example.com/some/long/path?x=1' ),
			'unix path'    => array( '/var/www/html/wp-content/uploads' ),
			'windows path' => array( 'C:\\Users\\someone\\Documents' ),
			'hex colour'   => array( '#ff00aa' ),
			'letters only' => array( str_repeat( 'abcdefghij', 4 ) ),
			'integer'      => array( 12345678901234567890 ),
			'array'        => array( array( str_repeat( 'a1b2c3d4e5', 4 ) ) ),
		);
	}

	/**
	 * Other values are kept.
	 *
	 * @dataProvider not_secrets
	 * @param mixed $value The value.
	 */
	public function test_other_values_are_kept( $value ) {
		$this->assertFalse( ValueMasker::looks_like_secret( $value ) );
	}

	public function test_a_filtered_pattern_masks_and_an_invalid_one_is_skipped_quietly() {
		$value = 'internal-ticket-ABCDE-12345';
		$this->assertFalse( ValueMasker::looks_like_secret( $value ) );
		add_filter( 'perflog_sensitive_value_patterns', fn() => array( '/(unclosed', '/^internal-ticket-/' ) );
		$this->assertTrue( ValueMasker::looks_like_secret( $value ) );
		$this->assertFalse( ValueMasker::looks_like_secret( 'another value that is long' ) );
	}

	public function test_mask_replaces_nested_secrets_and_keeps_siblings_and_keys() {
		$hex    = str_repeat( 'a1b2c3d4e5', 4 );
		$masked = ValueMasker::mask(
			array(
				'plain'  => 'hello',
				'nested' => array( $hex, 'kept' ),
			)
		);
		$this->assertSame(
			array(
				'plain'  => 'hello',
				'nested' => array( Masker::MASK, 'kept' ),
			),
			$masked
		);
	}
}
