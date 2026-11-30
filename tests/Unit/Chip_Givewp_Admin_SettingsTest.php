<?php
/**
 * Unit tests for the CHIP settings field definitions.
 *
 * The payment method whitelist is a list of user-facing labels keyed by the
 * identifier sent to the gateway. The label for crypto_coin is pinned here
 * because CHIP names that method "Stablecoin" everywhere else (CHIP for
 * WooCommerce, CHIP for WHMCS, the CHIP payment page), and a drift back to
 * "Crypto" makes the FAQ and the settings screen disagree again.
 *
 * @package GiveWPCHIP
 */

namespace GiveWPCHIP\Tests\Unit;

use Chip_Givewp_Admin_Settings;
use WP_Mock;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Chip_Givewp_Admin_Settings::setting_fields
 */
class Chip_Givewp_Admin_SettingsTest extends TestCase {

	/**
	 * Reset WP_Mock and load the settings class under test.
	 */
	public function setUp(): void {
		WP_Mock::setUp();

		// The settings array is wrapped in __() for every label; pass the
		// source string straight through so assertions read the real copy.
		WP_Mock::userFunction( '__' )
			->andReturnArg( 0 )
			->byDefault();

		require_once dirname( __DIR__, 2 ) . '/includes/admin/class-chip-givewp-admin-settings.php';
	}

	/**
	 * Tear WP_Mock down.
	 */
	public function tearDown(): void {
		WP_Mock::tearDown();
	}

	/**
	 * Builds the settings fields through a concrete subclass.
	 *
	 * @return array
	 */
	private function fields() {
		$settings = new class() extends Chip_Givewp_Admin_Settings {};

		return $settings->setting_fields();
	}

	/**
	 * Returns the payment method whitelist field, or null when it is missing.
	 *
	 * @return array|null
	 */
	private function whitelistField() {
		foreach ( $this->fields() as $field ) {
			if ( 'chip-payment-method-whitelist' === ( $field['id'] ?? '' ) ) {
				return $field;
			}
		}

		return null;
	}

	/**
	 * The whitelist must still be a multicheck, otherwise the label below is
	 * irrelevant: a changed type would silently break saving the selection.
	 */
	public function test_whitelist_field_is_a_multicheck(): void {
		$field = $this->whitelistField();

		$this->assertNotNull( $field, 'The payment method whitelist field is missing.' );
		$this->assertSame( 'multicheck', $field['type'] );
	}

	/**
	 * crypto_coin is displayed as Stablecoin, the label CHIP uses elsewhere.
	 */
	public function test_crypto_coin_is_labelled_stablecoin(): void {
		$field = $this->whitelistField();

		$this->assertNotNull( $field, 'The payment method whitelist field is missing.' );
		$this->assertArrayHasKey( 'crypto_coin', $field['options'] );
		$this->assertSame( 'Stablecoin', $field['options']['crypto_coin'] );
	}

	/**
	 * The label is display only: the value sent to the gateway stays the
	 * gateway's own identifier, so a saved whitelist keeps working.
	 */
	public function test_whitelist_option_keys_stay_gateway_identifiers(): void {
		$field = $this->whitelistField();

		$this->assertNotNull( $field, 'The payment method whitelist field is missing.' );

		foreach ( array( 'fpx', 'crypto_coin', 'cards', 'duitnow_qr', 'shopee_pay' ) as $identifier ) {
			$this->assertArrayHasKey( $identifier, $field['options'], $identifier . ' is no longer selectable.' );
		}

		$this->assertNotContains( 'Stablecoin', array_keys( $field['options'] ) );
	}
}
