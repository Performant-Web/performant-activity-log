<?php
/**
 * Masking: secrets never reach the log (SPEC §5.1, §9; issue #3).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use Performant\ActivityLog\Masker;
use WP_UnitTestCase;

require_once __DIR__ . '/MaskerWakeupTripwire.php';

/**
 * Covers Masker.
 */
class MaskerTest extends WP_UnitTestCase {

	private const PATTERNS = array( 'password', 'passwd', 'pwd', 'secret', 'token', 'key', 'nonce', 'salt', 'credential', 'authorization', 'cookie', 'session' );

	private const KNOWN = array( 'user_pass', 'user_activation_key', 'mailserver_login', 'mailserver_pass', 'recovery_keys', '_application_passwords', 'session_tokens' );

	/**
	 * Credential-shaped values, as they appear in the wild (not real credentials).
	 *
	 * @return array<string, array{string}>
	 */
	public static function secret_shapes(): array {
		return array(
			'PEM private key' => array( self::fake_pem( 'RSA PRIVATE KEY' ) ),
			'PEM plain'       => array( self::fake_pem( 'PRIVATE KEY' ) ),
			'JWT'             => array( self::fake_jwt() ),
			'sk_live_'        => array( self::fake_key( 'sk_live_' ) ),
			'sk_test_'        => array( self::fake_key( 'sk_test_' ) ),
			'rk_live_'        => array( self::fake_key( 'rk_live_' ) ),
			'ghp_'            => array( self::fake_key( 'ghp_' ) ),
			'github_pat_'     => array( self::fake_key( 'github_pat_' ) ),
			'xoxb-'           => array( self::fake_key( 'xoxb-' ) ),
			'xoxp-'           => array( self::fake_key( 'xoxp-' ) ),
			'AKIA'            => array( self::fake_key( 'AKIA' ) ),
			'inside text'     => array( 'Rotated the Stripe key to ' . self::fake_key( 'sk_live_' ) . ' today' ),
		);
	}

	/**
	 * A credential-shaped fake: the prefix and a body built at runtime, so no token-like literal sits in the source
	 * (GitHub's secret scan would block the push).
	 *
	 * @param string $prefix A known key prefix.
	 * @return string
	 */
	private static function fake_key( string $prefix ): string {
		return $prefix . str_repeat( 'Fake0', 6 );
	}

	/**
	 * A PEM block of the given type, assembled at runtime.
	 *
	 * @param string $type Block type, such as RSA PRIVATE KEY.
	 * @return string
	 */
	private static function fake_pem( string $type ): string {
		$dashes = str_repeat( '-', 5 );
		return $dashes . 'BEGIN ' . $type . $dashes . "\n" . str_repeat( 'Fake0', 12 ) . "\n" . $dashes . 'END ' . $type . $dashes;
	}

	/**
	 * A JSON Web Token shape, encoded at runtime.
	 *
	 * @return string
	 */
	private static function fake_jwt(): string {
		$parts = array( '{"alg":"HS256","typ":"JWT"}', '{"sub":"fake-user-0123456789"}', 'fake-signature-0123456789' );
		$parts = array_map( static fn ( string $part ): string => rtrim( strtr( base64_encode( $part ), '+/', '-_' ), '=' ), $parts ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- a fixture, not obfuscation.
		return implode( '.', $parts );
	}

	public function test_the_marker_is_fixed() {
		$this->assertSame( '[masked]', Masker::MASK );
	}

	public function test_each_pattern_is_sensitive_in_any_case() {
		foreach ( self::PATTERNS as $pattern ) {
			foreach ( array( $pattern, strtoupper( $pattern ), 'my_' . $pattern . '_field', 'X' . ucfirst( $pattern ) ) as $key ) {
				$this->assertTrue( Masker::is_sensitive_key( $key ), $key );
				$this->assertSame( Masker::MASK, Masker::mask_value( $key, 'value' ), $key );
			}
		}
	}

	public function test_each_known_name_is_sensitive_in_any_case() {
		foreach ( self::KNOWN as $name ) {
			$this->assertTrue( Masker::is_sensitive_key( $name ), $name );
			$this->assertTrue( Masker::is_sensitive_key( strtoupper( $name ) ), $name );
		}
	}

	public function test_examples_from_the_issue() {
		$this->assertTrue( Masker::is_sensitive_key( 'API_KEY' ) );
		$this->assertTrue( Masker::is_sensitive_key( 'stripe_secret' ) );
		$this->assertTrue( Masker::is_sensitive_key( 'mailserver_pass' ) );
		$this->assertTrue( Masker::is_sensitive_key( 'mailserver_login' ) );
	}

	public function test_ordinary_keys_are_not_sensitive() {
		foreach ( array( 'blogname', 'title', 'post_content', 'note', 'admin_email', 'siteurl', '0' ) as $key ) {
			$this->assertFalse( Masker::is_sensitive_key( $key ), $key );
			$this->assertSame( 'hello', Masker::mask_value( $key, 'hello' ), $key );
		}
	}

	/**
	 * Each credential shape is caught under an innocent key.
	 *
	 * @dataProvider secret_shapes
	 *
	 * @param string $secret A credential-shaped value.
	 */
	public function test_secret_shapes_are_caught_under_an_innocent_key( string $secret ) {
		$this->assertTrue( Masker::looks_secret( $secret ) );
		$this->assertSame( Masker::MASK, Masker::mask_value( 'note', $secret ) );
		$this->assertSame( array( 'note' => Masker::MASK ), Masker::mask_array( array( 'note' => $secret ) ) );
	}

	public function test_ordinary_text_does_not_look_secret() {
		$texts = array(
			'',
			'Hello world',
			'The key is under the mat. Ask the AKIA team.',
			'https://example.com/?p=123',
			'a.b.c',
			'eyJ is how base64 JSON starts',
			'-----BEGIN PUBLIC KEY-----',
			'Use sk_live_ keys in production.',
		);
		foreach ( $texts as $text ) {
			$this->assertFalse( Masker::looks_secret( $text ), $text );
			$this->assertSame( $text, Masker::mask_value( 'note', $text ), $text );
		}
	}

	public function test_non_string_values_under_ordinary_keys_pass_through() {
		$this->assertSame( 42, Masker::mask_value( 'count', 42 ) );
		$this->assertTrue( Masker::mask_value( 'enabled', true ) );
		$this->assertNull( Masker::mask_value( 'parent', null ) );
		$this->assertSame( Masker::MASK, Masker::mask_value( 'pin_secret', 1234 ) );
	}

	public function test_nested_settings_keep_their_shape_with_only_secrets_replaced() {
		$masked = Masker::mask_array( $this->gateway_fixture() );

		$expected = $this->gateway_fixture();

		$expected['gateways']['stripe']['live']['secret_key'] = Masker::MASK;
		$expected['gateways']['stripe']['live']['webhook']    = '{"url":"https://example.com/hook","secret":"[masked]"}';
		$expected['gateways']['stripe']['test']['note']       = Masker::MASK;
		$expected['credentials']                              = Masker::MASK;

		$this->assertSame( $expected, $masked );
	}

	public function test_a_sensitive_key_masks_a_whole_array() {
		$this->assertSame( array( 'api_keys' => Masker::MASK ), Masker::mask_array( array( 'api_keys' => array( 'a', 'b' ) ) ) );
		$this->assertSame( Masker::MASK, Masker::mask_value( 'api_keys', array( 'a', 'b' ) ) );
	}

	public function test_mask_value_masks_inside_an_array() {
		$this->assertSame(
			array(
				'title'    => 'Shop',
				'password' => Masker::MASK,
			),
			Masker::mask_value(
				'settings',
				array(
					'title'    => 'Shop',
					'password' => 'hunter2',
				)
			)
		);
	}

	public function test_a_json_string_is_masked_and_stays_json() {
		$masked = Masker::mask_array( array( 'payload' => '{"token":"abc","name":"Ann"}' ) );
		$this->assertSame( '{"token":"[masked]","name":"Ann"}', $masked['payload'] );

		$this->assertSame( '[{"password":"[masked]"}]', Masker::mask_value( 'payload', '[{"password":"x"}]' ) );
		$this->assertSame( '{"note":"[masked]"}', Masker::mask_value( 'payload', '{"note":"' . self::fake_key( 'sk_live_' ) . '"}' ) );
	}

	public function test_text_in_braces_that_is_not_json_is_left_alone() {
		$this->assertSame( '{not json}', Masker::mask_value( 'note', '{not json}' ) );
	}

	public function test_a_serialized_string_becomes_a_bytes_note_and_is_never_unserialized() {
		$serialized = serialize( array( 'tripwire' => new Masker_Wakeup_Tripwire() ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
		$note       = '[serialized value, ' . strlen( $serialized ) . ' bytes]';

		$this->assertSame( $note, Masker::mask_value( 'note', $serialized ) );
		$this->assertSame( array( 'note' => $note ), Masker::mask_array( array( 'note' => $serialized ) ) );
		$this->assertSame( '{"note":"' . $note . '"}', Masker::mask_value( 'payload', wp_json_encode( array( 'note' => $serialized ) ) ) );
	}

	public function test_the_patterns_filter_adds_an_entry() {
		$this->assertFalse( Masker::is_sensitive_key( 'shop_pin_code' ) );

		$add = static function ( array $patterns ): array {
			$patterns[] = 'PIN_CODE';
			return $patterns;
		};
		add_filter( 'perflog_sensitive_patterns', $add );

		$this->assertTrue( Masker::is_sensitive_key( 'shop_pin_code' ) );
		$this->assertSame( array( 'shop_pin_code' => Masker::MASK ), Masker::mask_array( array( 'shop_pin_code' => '1234' ) ) );

		remove_filter( 'perflog_sensitive_patterns', $add );
	}

	public function test_the_options_filter_adds_an_entry() {
		$this->assertFalse( Masker::is_sensitive_key( 'my_plugin_license' ) );
		$this->assertFalse( Masker::is_sensitive_key( 'my_plugin_license_extra' ) );

		$add = static function ( array $options ): array {
			$options[] = 'my_plugin_license';
			return $options;
		};
		add_filter( 'perflog_sensitive_options', $add );

		$this->assertTrue( Masker::is_sensitive_key( 'MY_PLUGIN_LICENSE' ) );
		$this->assertFalse( Masker::is_sensitive_key( 'my_plugin_license_extra' ), 'Known names match exactly.' );
		$this->assertSame( array( 'my_plugin_license' => Masker::MASK ), Masker::mask_array( array( 'my_plugin_license' => 'ABCD-1234' ) ) );

		remove_filter( 'perflog_sensitive_options', $add );
	}

	public function test_the_json_of_the_result_contains_no_fixture_secret() {
		$json = (string) wp_json_encode( Masker::mask_array( $this->gateway_fixture() ) );

		foreach ( $this->fixture_secrets() as $secret ) {
			$this->assertStringNotContainsString( $secret, $json );
		}
		$this->assertStringContainsString( 'pk_live_visible', $json );
	}

	public function test_a_self_referencing_array_terminates() {
		$data         = array( 'name' => 'loop' );
		$data['self'] = &$data;

		$masked = Masker::mask_array( $data );
		$this->assertSame( 'loop', $masked['name'] );
	}

	/**
	 * A payment gateway's settings, secrets several levels down.
	 *
	 * @return array<string, mixed>
	 */
	private function gateway_fixture(): array {
		$secrets = $this->fixture_secrets();
		return array(
			'title'       => 'Checkout',
			'gateways'    => array(
				'stripe' => array(
					'enabled' => true,
					'live'    => array(
						'publishable' => 'pk_live_visible',
						'secret_key'  => $secrets[0],
						'webhook'     => '{"url":"https://example.com/hook","secret":"' . $secrets[1] . '"}',
					),
					'test'    => array(
						'mode' => 'sandbox',
						'note' => $secrets[2],
					),
				),
			),
			'credentials' => array(
				'user' => 'shop',
				'pass' => $secrets[3],
			),
		);
	}

	/**
	 * The secret strings in the gateway fixture.
	 *
	 * @return string[]
	 */
	private function fixture_secrets(): array {
		return array( 'rawSecretValue111', 'whsec_rawWebhook222', self::fake_key( 'sk_test_' ) . '333', 'rawPass444' );
	}
}
