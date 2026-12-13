<?php
/**
 * Unit tests for the callback-to-donation binding.
 *
 * A valid X-Signature proves CHIP signed the payload; it does not prove the
 * payload is about the donation named in the request. Without this comparison a
 * recorded payload settles another donation of the same total.
 *
 * @package GiveWPCHIP
 */

namespace GiveWPCHIP\Tests\Unit;

use Chip_Givewp_Listener;
use PHPUnit\Framework\TestCase;
use WP_Mock;

/**
 * @covers \Chip_Givewp_Listener::payload_matches_purchase
 */
class Chip_Givewp_Listener_PayloadBindingTest extends TestCase {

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
	 * The payload's purchase id is the one stored for the donation.
	 */
	public function test_matching_purchase_is_accepted(): void {
		$this->assertTrue( Chip_Givewp_Listener::payload_matches_purchase( 'a1b2-c3d4', 'a1b2-c3d4' ) );
	}

	/**
	 * A payload for another purchase is refused.
	 */
	public function test_other_purchase_is_refused(): void {
		$this->assertFalse( Chip_Givewp_Listener::payload_matches_purchase( 'a1b2-c3d4', 'ffff-0000' ) );
	}

	/**
	 * A payload without an id is refused.
	 */
	public function test_missing_payload_id_is_refused(): void {
		$this->assertFalse( Chip_Givewp_Listener::payload_matches_purchase( '', 'a1b2-c3d4' ) );
	}

	/**
	 * A donation with no stored purchase id is refused: there is nothing the
	 * payload could be checked against.
	 */
	public function test_missing_stored_purchase_is_refused(): void {
		$this->assertFalse( Chip_Givewp_Listener::payload_matches_purchase( 'a1b2-c3d4', '' ) );
	}

	/**
	 * Comparison is exact, not a prefix or case-insensitive match.
	 */
	public function test_prefix_is_not_a_match(): void {
		$this->assertFalse( Chip_Givewp_Listener::payload_matches_purchase( 'a1b2-c3d4', 'a1b2' ) );
	}
}
