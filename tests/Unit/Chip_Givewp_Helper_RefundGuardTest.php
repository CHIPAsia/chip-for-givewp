<?php
/**
 * Unit tests for the refund guard in Chip_Givewp_Helper.
 *
 * The guard exists so the CHIP refund API is called once per donation. It reads
 * two records, because the `chip_is_refunded` flag was never written before
 * this change and donations refunded earlier carry no flag.
 *
 * @package GiveWPCHIP
 */

namespace GiveWPCHIP\Tests\Unit;

use Chip_Givewp_Helper;
use PHPUnit\Framework\TestCase;
use WP_Mock;

/**
 * @covers \Chip_Givewp_Helper::is_donation_refunded
 * @covers \Chip_Givewp_Helper::mark_donation_refunded
 */
class Chip_Givewp_Helper_RefundGuardTest extends TestCase {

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
	 * Stubs the two reads the guard performs.
	 *
	 * @param string|false $status   Donation status.
	 * @param mixed       $flag     Stored chip_is_refunded flag.
	 * @param int         $status_calls Expected number of status reads.
	 */
	private function mock_reads( $status, $flag, int $status_calls = 1 ) {
		WP_Mock::userFunction(
			'give_get_payment_status',
			array(
				'return' => $status,
				'times'  => $status_calls,
			)
		);

		WP_Mock::userFunction(
			'give_get_payment_meta',
			array(
				'args'   => array( 42, 'chip_is_refunded', true ),
				'return' => $flag,
			)
		);
	}

	/**
	 * A refunded status alone is enough: GiveWP sets it on every refund, so a
	 * donation refunded before the flag existed is still protected.
	 */
	public function test_refunded_status_blocks_the_refund(): void {
		$this->mock_reads( 'refunded', '' );

		$this->assertTrue( Chip_Givewp_Helper::is_donation_refunded( 42 ) );
	}

	/**
	 * The stored flag alone is enough, so a refund whose status write failed
	 * still blocks a second CHIP call.
	 */
	public function test_stored_flag_blocks_the_refund(): void {
		$this->mock_reads( 'publish', 1 );

		$this->assertTrue( Chip_Givewp_Helper::is_donation_refunded( 42 ) );
	}

	/**
	 * A completed donation with no flag is refundable.
	 */
	public function test_completed_donation_without_flag_is_refundable(): void {
		$this->mock_reads( 'publish', '' );

		$this->assertFalse( Chip_Givewp_Helper::is_donation_refunded( 42 ) );
	}

	/**
	 * The flag is written through give_update_payment_meta(), the write side of
	 * the give_get_payment_meta() read, so both resolve to the same storage.
	 */
	public function test_mark_writes_the_flag_the_guard_reads(): void {
		$captured = array();

		WP_Mock::userFunction(
			'give_update_payment_meta',
			array(
				'times'  => 1,
				'return' => static function ( $donation_id, $key, $value ) use ( &$captured ) {
					$captured = array( $donation_id, $key, $value );

					return true;
				},
			)
		);

		Chip_Givewp_Helper::mark_donation_refunded( 42 );

		$this->assertSame( array( 42, 'chip_is_refunded', 1 ), $captured );
	}

	/**
	 * The lock is taken through MySQL, and only "1" counts as acquired.
	 */
	public function test_lock_is_acquired_only_when_mysql_answers_one(): void {
		$original = isset( $GLOBALS['wpdb'] ) ? $GLOBALS['wpdb'] : null;

		$wpdb = \Mockery::mock( 'wpdb' );
		$wpdb->shouldReceive( 'prepare' )->andReturn( 'SELECT GET_LOCK(...)' );
		$wpdb->shouldReceive( 'get_var' )->andReturnUsing(
			static function () use ( &$answer ) {
				return $answer;
			}
		);

		$GLOBALS['wpdb'] = $wpdb;

		$answer = '1';
		$this->assertTrue( Chip_Givewp_Helper::acquire_donation_lock( 42, 'refund' ) );

		$answer = '0';
		$this->assertFalse( Chip_Givewp_Helper::acquire_donation_lock( 42, 'refund' ) );

		$GLOBALS['wpdb'] = $original;
	}
}
