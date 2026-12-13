<?php
/**
 * Unit tests for the cancel gate in Chip_Givewp_Listener.
 *
 * A cancel redirect is the only redirect that changes a donation without
 * re-reading the gateway, so the answer of should_cancel() is the last thing
 * between an unauthenticated request and give_update_payment_status().
 *
 * @package GiveWPCHIP
 */

namespace GiveWPCHIP\Tests\Unit;

use Chip_Givewp_Listener;
use PHPUnit\Framework\TestCase;
use WP_Mock;

/**
 * @covers \Chip_Givewp_Listener::should_cancel
 */
class Chip_Givewp_Listener_CancelGateTest extends TestCase {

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
	 * Stubs the donation state the gate reads.
	 *
	 * @param string|false $status Donation status.
	 * @param bool         $complete Whether give_is_payment_complete() answers true.
	 */
	private function mock_donation_state( $status, bool $complete = false ) {
		WP_Mock::userFunction(
			'give_is_payment_complete',
			array(
				'args'   => array( 42 ),
				'return' => $complete,
			)
		);

		WP_Mock::userFunction(
			'give_get_payment_status',
			array(
				'args'   => array( 42 ),
				'return' => $status,
			)
		);
	}

	/**
	 * An unpaid donation whose CHIP purchase is still pending may be cancelled.
	 */
	public function test_pending_payment_can_be_cancelled(): void {
		$this->mock_donation_state( 'pending' );

		$this->assertTrue( Chip_Givewp_Listener::should_cancel( 42, array( 'id' => 'purchase-1', 'status' => 'pending' ) ) );
	}

	/**
	 * A paid donation is never cancelled, whatever the redirect says.
	 */
	public function test_completed_donation_is_not_cancelled(): void {
		$this->mock_donation_state( 'publish', true );

		$this->assertFalse( Chip_Givewp_Listener::should_cancel( 42, array( 'id' => 'purchase-1', 'status' => 'pending' ) ) );
	}

	/**
	 * A refunded donation is not its own cancel case.
	 */
	public function test_refunded_donation_is_not_cancelled(): void {
		$this->mock_donation_state( 'refunded' );

		$this->assertFalse( Chip_Givewp_Listener::should_cancel( 42, array( 'id' => 'purchase-1', 'status' => 'pending' ) ) );
	}

	/**
	 * CHIP reporting the purchase as paid wins over the local status.
	 */
	public function test_paid_purchase_is_not_cancelled(): void {
		$this->mock_donation_state( 'pending' );

		$this->assertFalse( Chip_Givewp_Listener::should_cancel( 42, array( 'id' => 'purchase-1', 'status' => 'paid' ) ) );
	}

	/**
	 * A failed lookup is not a cancel.
	 */
	public function test_missing_payment_is_not_cancelled(): void {
		$this->mock_donation_state( 'pending' );

		$this->assertFalse( Chip_Givewp_Listener::should_cancel( 42, null ) );
		$this->assertFalse( Chip_Givewp_Listener::should_cancel( 42, array( 'status' => 'pending' ) ) );
	}
}
