<?php
/**
 * Unit tests for Chip_Givewp_Helper::log().
 *
 * GiveWP's LogModel treats the `id` key as the id of the log row and saves an
 * existing row with an UPDATE, so a log call that carried one wrote nothing
 * when the id was free and overwrote an unrelated entry when it was not. The
 * donation or form id belongs in the context.
 *
 * @package GiveWPCHIP
 */

namespace GiveWPCHIP\Tests\Unit;

use Chip_Givewp_Helper;
use Give\Log\LogFactory;
use Give\Log\ValueObjects\LogType;
use PHPUnit\Framework\TestCase;
use WP_Mock;

/**
 * @covers \Chip_Givewp_Helper::log
 */
class Chip_Givewp_Helper_LogTest extends TestCase {

	/**
	 * Set up WP_Mock and clear the captured log entries.
	 */
	public function setUp(): void {
		WP_Mock::setUp();

		LogFactory::$entries = array();
	}

	/**
	 * Tear down WP_Mock.
	 */
	public function tearDown(): void {
		WP_Mock::tearDown();
	}

	/**
	 * The donation id must not become the log row id.
	 */
	public function test_donation_id_is_not_passed_as_the_log_id(): void {
		Chip_Givewp_Helper::log( 42, LogType::ERROR, 'message' );

		$this->assertCount( 1, LogFactory::$entries );

		$entry = LogFactory::$entries[0];

		$this->assertArrayNotHasKey( 'id', $entry );
		$this->assertSame( 42, $entry['context']['donation_or_form_id'] );
	}

	/**
	 * Context supplied by the caller is kept alongside the id.
	 */
	public function test_caller_context_is_preserved(): void {
		Chip_Givewp_Helper::log( 42, LogType::ERROR, 'message', array( 'status' => 'pending' ) );

		$entry = LogFactory::$entries[0];

		$this->assertSame( 'pending', $entry['context']['status'] );
		$this->assertSame( 42, $entry['context']['donation_or_form_id'] );
	}

	/**
	 * A log line that has no donation or form keeps its context untouched.
	 */
	public function test_missing_id_leaves_the_context_alone(): void {
		Chip_Givewp_Helper::log( null, LogType::INFO, 'message' );

		$entry = LogFactory::$entries[0];

		$this->assertArrayNotHasKey( 'id', $entry );
		$this->assertSame( array(), $entry['context'] );
	}
}
