<?php
/**
 * Unit tests for the at-rest encryption of the CHIP secret keys.
 *
 * The stored form of a key must never leak into the API call, and a key that
 * cannot be decrypted must come back as an empty string instead of an encrypted
 * blob that CHIP would reject with an opaque 401.
 *
 * @package GiveWPCHIP
 */

namespace GiveWPCHIP\Tests\Unit;

use Chip_Givewp_Secrets;
use Give\Framework\Support\Encryption;
use PHPUnit\Framework\TestCase;
use WP_Mock;

/**
 * @covers \Chip_Givewp_Secrets
 */
class Chip_Givewp_SecretsTest extends TestCase {

	/**
	 * Set up WP_Mock and enable the encryption stub.
	 */
	public function setUp(): void {
		WP_Mock::setUp();

		Encryption::$enabled = true;

		// has_unreadable_key() memoises per request; reset it between tests.
		$ref  = new \ReflectionClass( Chip_Givewp_Secrets::class );
		$prop = $ref->getProperty( 'has_unreadable_key' );
		$prop->setAccessible( true );
		$prop->setValue( null, null );
	}

	/**
	 * Tear down WP_Mock and leave the stub enabled for the next test.
	 */
	public function tearDown(): void {
		Encryption::$enabled = true;

		WP_Mock::tearDown();
	}

	/**
	 * Both secret keys are stored encrypted, other settings are untouched.
	 */
	public function test_encrypt_settings_encrypts_both_secret_keys(): void {
		$settings = Chip_Givewp_Secrets::encrypt_settings(
			array(
				'chip-secret-key'      => 'live_secret_value',
				'chip-test-secret-key' => 'test_secret_value',
				'chip-brand-id'        => 'brand-id',
			)
		);

		$this->assertTrue( Encryption::isEncrypted( $settings['chip-secret-key'] ) );
		$this->assertTrue( Encryption::isEncrypted( $settings['chip-test-secret-key'] ) );
		$this->assertSame( 'brand-id', $settings['chip-brand-id'] );
		$this->assertSame( 'live_secret_value', Chip_Givewp_Secrets::decrypt( $settings['chip-secret-key'], 'chip-secret-key' ) );
		$this->assertSame( 'test_secret_value', Chip_Givewp_Secrets::decrypt( $settings['chip-test-secret-key'], 'chip-test-secret-key' ) );
	}

	/**
	 * Re-saving the settings must not wrap the ciphertext again.
	 */
	public function test_encrypt_settings_leaves_ciphertext_alone(): void {
		$once = Chip_Givewp_Secrets::encrypt_settings( array( 'chip-secret-key' => 'live_secret_value' ) );
		$twice = Chip_Givewp_Secrets::encrypt_settings( $once );

		$this->assertSame( $once, $twice );
	}

	/**
	 * Without GiveWP's encryption (before 4.21.0.1, or GIVE_DISABLE_ENCRYPTION)
	 * the keys stay in the form the merchant typed.
	 */
	public function test_encrypt_settings_is_a_no_op_when_encryption_is_disabled(): void {
		Encryption::$enabled = false;

		$settings = Chip_Givewp_Secrets::encrypt_settings( array( 'chip-secret-key' => 'live_secret_value' ) );

		$this->assertSame( 'live_secret_value', $settings['chip-secret-key'] );
	}

	/**
	 * An empty key is left empty, so a merchant who has not entered one yet does
	 * not get a ciphertext of an empty string.
	 */
	public function test_encrypt_settings_skips_empty_values(): void {
		$settings = Chip_Givewp_Secrets::encrypt_settings(
			array(
				'chip-secret-key'      => '',
				'chip-test-secret-key' => '   ',
			)
		);

		$this->assertSame( '', $settings['chip-secret-key'] );
		$this->assertSame( '   ', $settings['chip-test-secret-key'] );
	}

	/**
	 * Plain text passes through the reader unchanged, so an install that has not
	 * been migrated yet keeps working.
	 */
	public function test_decrypt_passes_through_plain_text(): void {
		$this->assertSame( 'live_secret_value', Chip_Givewp_Secrets::decrypt( 'live_secret_value', 'chip-secret-key' ) );
	}

	/**
	 * A value bound to another setting does not decrypt, and the reader returns
	 * an empty string: an encrypted blob must never reach the API as a key.
	 */
	public function test_decrypt_returns_empty_string_for_a_value_it_cannot_open(): void {
		$encrypted = Encryption::encrypt( 'live_secret_value', 'chip-test-secret-key' );

		$this->assertSame( '', Chip_Givewp_Secrets::decrypt( $encrypted, 'chip-secret-key' ) );
	}

	/**
	 * A non-string, such as an array from a corrupted option, is not treated as
	 * ciphertext.
	 */
	public function test_decrypt_ignores_non_strings(): void {
		$this->assertSame( array( 'x' ), Chip_Givewp_Secrets::decrypt( array( 'x' ), 'chip-secret-key' ) );
	}

	/**
	 * The settings screen reads the option array and asks this filter for the
	 * field value, so the merchant must see the key itself, not the ciphertext.
	 */
	public function test_admin_field_value_is_decrypted_for_our_keys_only(): void {
		$encrypted = Encryption::encrypt( 'live_secret_value', 'chip-secret-key' );

		$this->assertSame(
			'live_secret_value',
			Chip_Givewp_Secrets::decrypt_admin_field( $encrypted, 'give_settings', 'chip-secret-key' )
		);

		$this->assertSame(
			'brand-id',
			Chip_Givewp_Secrets::decrypt_admin_field( 'brand-id', 'give_settings', 'chip-brand-id' )
		);

		$this->assertSame(
			$encrypted,
			Chip_Givewp_Secrets::decrypt_admin_field( $encrypted, 'another_option', 'chip-secret-key' )
		);
	}

	/**
	 * An administrator who opens the screen while the key does not open, and
	 * saves without touching the empty field, must not destroy the stored value.
	 */
	public function test_encrypt_settings_keeps_an_unreadable_ciphertext_on_an_empty_save(): void {
		$stored = Encryption::encrypt( 'live_secret_value', 'chip-test-secret-key' );

		$settings = Chip_Givewp_Secrets::encrypt_settings(
			array( 'chip-secret-key' => '' ),
			array( 'chip-secret-key' => $stored )
		);

		$this->assertSame( $stored, $settings['chip-secret-key'] );
	}

	/**
	 * A readable key the merchant clears is cleared, so the field can be emptied
	 * on purpose.
	 */
	public function test_encrypt_settings_clears_a_readable_key(): void {
		$stored = Encryption::encrypt( 'live_secret_value', 'chip-secret-key' );

		$settings = Chip_Givewp_Secrets::encrypt_settings(
			array( 'chip-secret-key' => '' ),
			array( 'chip-secret-key' => $stored )
		);

		$this->assertSame( '', $settings['chip-secret-key'] );
	}

	/**
	 * A gateway whose key cannot be read is not offered at checkout.
	 */
	public function test_gateways_are_hidden_when_the_key_cannot_be_read(): void {
		WP_Mock::userFunction(
			'get_option',
			array(
				'args'   => array( 'give_settings', null ),
				'return' => array(
					'chip-secret-key' => Encryption::encrypt( 'live_secret_value', 'chip-test-secret-key' ),
				),
			)
		);

		$gateways = array(
			'chip'       => array( 'admin_label' => 'CHIP' ),
			'chip_block' => array( 'admin_label' => 'CHIP' ),
			'manual'     => array( 'admin_label' => 'Manual' ),
		);

		$filtered = Chip_Givewp_Secrets::hide_gateways_when_unreadable( $gateways );

		$this->assertArrayNotHasKey( 'chip', $filtered );
		$this->assertArrayNotHasKey( 'chip_block', $filtered );
		$this->assertArrayHasKey( 'manual', $filtered );
	}

	/**
	 * Readable keys leave the gateway list alone.
	 */
	public function test_gateways_are_kept_when_the_key_opens(): void {
		WP_Mock::userFunction(
			'get_option',
			array(
				'args'   => array( 'give_settings', null ),
				'return' => array( 'chip-secret-key' => 'plain_live_value' ),
			)
		);

		$gateways = array( 'chip' => array( 'admin_label' => 'CHIP' ) );

		$this->assertSame( $gateways, Chip_Givewp_Secrets::hide_gateways_when_unreadable( $gateways ) );
	}

	/**
	 * The unreadable-key check reports a stored ciphertext that no longer opens.
	 */
	public function test_has_unreadable_key_reports_a_stored_value_that_cannot_be_opened(): void {
		WP_Mock::userFunction(
			'get_option',
			array(
				'args'   => array( 'give_settings', null ),
				'return' => array(
					'chip-secret-key' => Encryption::encrypt( 'live_secret_value', 'chip-test-secret-key' ),
				),
			)
		);

		$this->assertTrue( Chip_Givewp_Secrets::has_unreadable_key() );
	}

	/**
	 * Readable keys and plain text keys produce no warning.
	 */
	public function test_has_unreadable_key_is_false_when_the_keys_open(): void {
		WP_Mock::userFunction(
			'get_option',
			array(
				'args'   => array( 'give_settings', null ),
				'return' => array(
					'chip-secret-key'      => Encryption::encrypt( 'live_secret_value', 'chip-secret-key' ),
					'chip-test-secret-key' => 'plain_test_value',
				),
			)
		);

		$this->assertFalse( Chip_Givewp_Secrets::has_unreadable_key() );
	}

	/**
	 * The warning names the screen where the key can be entered again.
	 */
	public function test_unreadable_notice_warns_an_administrator(): void {
		WP_Mock::userFunction(
			'current_user_can',
			array(
				'args'   => array( 'manage_give_settings' ),
				'return' => true,
			)
		);

		WP_Mock::userFunction(
			'get_option',
			array(
				'args'   => array( 'give_settings', null ),
				'return' => array(
					'chip-secret-key' => Encryption::encrypt( 'live_secret_value', 'chip-test-secret-key' ),
				),
			)
		);

		ob_start();
		Chip_Givewp_Secrets::unreadable_notice();
		$notice = (string) ob_get_clean();

		$this->assertStringContainsString( 'cannot be decrypted', $notice );
		$this->assertStringContainsString( 'Gateway', $notice );
	}

	/**
	 * No warning when every stored key opens.
	 */
	public function test_unreadable_notice_stays_quiet_when_keys_open(): void {
		WP_Mock::userFunction(
			'current_user_can',
			array(
				'args'   => array( 'manage_give_settings' ),
				'return' => true,
			)
		);

		WP_Mock::userFunction(
			'get_option',
			array(
				'args'   => array( 'give_settings', null ),
				'return' => array( 'chip-secret-key' => 'plain_live_value' ),
			)
		);

		ob_start();
		Chip_Givewp_Secrets::unreadable_notice();
		$notice = (string) ob_get_clean();

		$this->assertSame( '', $notice );
	}
}
