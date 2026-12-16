<?php
/**
 * Unit tests for the publish gate in Chip_Givewp_Listener.
 *
 * A paid callback replayed against a refunded or cancelled donation must not
 * put it back to "publish": that record has to keep matching money the merchant
 * has already returned.
 *
 * @package GiveWPCHIP
 */

namespace GiveWPCHIP\Tests\Unit;

use Chip_Givewp_Listener;
use PHPUnit\Framework\TestCase;
use WP_Mock;

/**
 * @covers \Chip_Givewp_Listener::should_publish
 */
class Chip_Givewp_Listener_PublishGateTest extends TestCase {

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
				'args'   => array( 7 ),
				'return' => $status,
			)
		);
	}

	/**
	 * A pending donation becomes paid.
	 */
	public function test_pending_may_publish(): void {
		$this->mock_status( 'pending' );

		$this->assertTrue( Chip_Givewp_Listener::should_publish( 7 ) );
	}

	/**
	 * A donation GiveWP is still processing becomes paid.
	 */
	public function test_processing_may_publish(): void {
		$this->mock_status( 'processing' );

		$this->assertTrue( Chip_Givewp_Listener::should_publish( 7 ) );
	}

	/**
	 * A donation recorded failed becomes paid when CHIP later reports it paid:
	 * the payment did complete, the failure was only recorded early.
	 */
	public function test_failed_may_publish(): void {
		$this->mock_status( 'failed' );

		$this->assertTrue( Chip_Givewp_Listener::should_publish( 7 ) );
	}

	/**
	 * A refunded donation stays refunded.
	 */
	public function test_refunded_may_not_publish(): void {
		$this->mock_status( 'refunded' );

		$this->assertFalse( Chip_Givewp_Listener::should_publish( 7 ) );
	}

	/**
	 * A donation the donor cancelled becomes paid when the payment completes:
	 * the donor used the cancel link and still paid, so the record must say so.
	 */
	public function test_cancelled_may_publish(): void {
		$this->mock_status( 'cancelled' );

		$this->assertTrue( Chip_Givewp_Listener::should_publish( 7 ) );
	}
}