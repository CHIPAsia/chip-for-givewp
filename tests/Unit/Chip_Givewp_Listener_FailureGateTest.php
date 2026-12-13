<?php
/**
 * Unit tests for the failure gate in Chip_Givewp_Listener.
 *
 * The failure branch is reachable without a signature, so the state check is
 * what stops a request from replacing a settled, refunded or cancelled record
 * with "failed".
 *
 * @package GiveWPCHIP
 */

namespace GiveWPCHIP\Tests\Unit;

use Chip_Givewp_Listener;
use PHPUnit\Framework\TestCase;
use WP_Mock;

/**
 * @covers \Chip_Givewp_Listener::should_fail
 */
class Chip_Givewp_Listener_FailureGateTest extends TestCase {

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
	 * Stubs the donation status.
	 *
	 * @param string $status Status to report.
	 */
	private function mock_status( $status ) {
		WP_Mock::userFunction(
			'give_get_payment_status',
			array(
				'args'   => array( 42 ),
				'return' => $status,
			)
		);
	}

	/**
	 * A pending donation may be marked failed.
	 */
	public function test_pending_donation_may_fail(): void {
		$this->mock_status( 'pending' );

		$this->assertTrue( Chip_Givewp_Listener::should_fail( 42 ) );
	}

	/**
	 * A donation GiveWP is still processing may be marked failed.
	 */
	public function test_processing_donation_may_fail(): void {
		$this->mock_status( 'processing' );

		$this->assertTrue( Chip_Givewp_Listener::should_fail( 42 ) );
	}

	/**
	 * A settled donation is never replaced by a failure.
	 */
	public function test_completed_donation_may_not_fail(): void {
		$this->mock_status( 'publish' );

		$this->assertFalse( Chip_Givewp_Listener::should_fail( 42 ) );
	}

	/**
	 * A refunded donation keeps its record: the money already moved back.
	 */
	public function test_refunded_donation_may_not_fail(): void {
		$this->mock_status( 'refunded' );

		$this->assertFalse( Chip_Givewp_Listener::should_fail( 42 ) );
	}

	/**
	 * A donation the donor cancelled keeps its record.
	 */
	public function test_cancelled_donation_may_not_fail(): void {
		$this->mock_status( 'cancelled' );

		$this->assertFalse( Chip_Givewp_Listener::should_fail( 42 ) );
	}

	/**
	 * A donation already marked failed is not written again.
	 */
	public function test_failed_donation_is_not_written_again(): void {
		$this->mock_status( 'failed' );

		$this->assertFalse( Chip_Givewp_Listener::should_fail( 42 ) );
	}
}
