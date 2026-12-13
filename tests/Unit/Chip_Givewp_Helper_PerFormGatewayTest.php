<?php
/**
 * Unit tests for the per-form CHIP enablement checks in Chip_Givewp_Helper.
 *
 * The gateway list is a filter. What decides whether a donation may be created
 * through CHIP is the form setting, read on the server, and the exemption for
 * the form builder must come from the admin screen rather than the request URI.
 *
 * @package GiveWPCHIP
 */

namespace GiveWPCHIP\Tests\Unit;

use Chip_Givewp_Helper;
use PHPUnit\Framework\TestCase;
use WP_Mock;

/**
 * @covers \Chip_Givewp_Helper::is_chip_disabled_for_form
 * @covers \Chip_Givewp_Helper::is_form_builder_screen
 */
class Chip_Givewp_Helper_PerFormGatewayTest extends TestCase {

	/**
	 * Set up WP_Mock.
	 */
	public function setUp(): void {
		WP_Mock::setUp();
	}

	/**
	 * Tear down WP_Mock.
	 */
	public function tearDown(): void {
		WP_Mock::tearDown();
	}

	/**
	 * Stubs the per-form selector.
	 *
	 * @param mixed $value Selector value.
	 */
	private function mock_selector( $value ) {
		WP_Mock::userFunction(
			'give_get_meta',
			array(
				'args'   => array( 7, '_give_customize_chip_donations', true, 'global' ),
				'return' => $value,
			)
		);
	}

	/**
	 * The merchant disabled CHIP for the form.
	 */
	public function test_disabled_form_is_reported(): void {
		$this->mock_selector( 'disabled' );

		$this->assertTrue( Chip_Givewp_Helper::is_chip_disabled_for_form( 7 ) );
	}

	/**
	 * The site settings apply when the form does not override them.
	 */
	public function test_global_form_is_not_disabled(): void {
		$this->mock_selector( 'global' );

		$this->assertFalse( Chip_Givewp_Helper::is_chip_disabled_for_form( 7 ) );
	}

	/**
	 * A form that customizes CHIP is enabled.
	 */
	public function test_customized_form_is_not_disabled(): void {
		$this->mock_selector( 'enabled' );

		$this->assertFalse( Chip_Givewp_Helper::is_chip_disabled_for_form( 7 ) );
	}

	/**
	 * A front-end request is never the form builder, whatever the URI says.
	 */
	public function test_front_end_request_is_not_the_form_builder(): void {
		WP_Mock::userFunction(
			'is_admin',
			array(
				'return' => false,
			)
		);

		$_SERVER['REQUEST_URI'] = '/wp-admin/post-new.php?post_type=give_forms';

		$this->assertFalse( Chip_Givewp_Helper::is_form_builder_screen() );

		unset( $_SERVER['REQUEST_URI'] );
	}

	/**
	 * The real form builder screen is recognised.
	 */
	public function test_form_builder_screen_is_recognised(): void {
		WP_Mock::userFunction(
			'is_admin',
			array(
				'return' => true,
			)
		);

		WP_Mock::userFunction(
			'get_current_screen',
			array(
				'return' => (object) array( 'id' => 'give_forms' ),
			)
		);

		$this->assertTrue( Chip_Givewp_Helper::is_form_builder_screen() );
	}

	/**
	 * Another admin screen is not the form builder.
	 */
	public function test_other_admin_screen_is_not_the_form_builder(): void {
		WP_Mock::userFunction(
			'is_admin',
			array(
				'return' => true,
			)
		);

		WP_Mock::userFunction(
			'get_current_screen',
			array(
				'return' => (object) array( 'id' => 'give_forms_page_give-settings' ),
			)
		);

		$this->assertFalse( Chip_Givewp_Helper::is_form_builder_screen() );
	}
}
