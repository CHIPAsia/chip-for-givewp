<?php
/**
 * Guard tests for the listener's throttle discipline.
 *
 * The redirect passphrase is a fixed public constant, so any listener path
 * reachable with it can be replayed by an unauthenticated client. An
 * unthrottled log entry on those paths lets that client grow the log table one
 * row per request, and an unguarded public-key fetch lets it force outbound
 * CHIP API lookups on every hit.
 *
 * @package GiveWPCHIP
 */

namespace GiveWPCHIP\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * @coversNothing
 */
class Chip_Givewp_Listener_LogThrottleGuardTest extends TestCase {

	/**
	 * Absolute path to the listener under test.
	 *
	 * @return string
	 */
	private function listener_path(): string {
		return dirname( __DIR__, 2 ) . '/includes/class-chip-givewp-listener.php';
	}

	/**
	 * Every listener log entry reachable from a public request must be throttled.
	 *
	 * The only unthrottled entries allowed are the ones that need the callback
	 * passphrase (a secret) or that can be written only once per donation state
	 * transition.
	 */
	public function test_public_listener_log_entries_are_throttled(): void {
		$allowed = array(
			"Chip_Givewp_Helper::log( null, LogType::INFO, __( 'Callback received'",
			"Chip_Givewp_Helper::log( \$donation_id, LogType::INFO, __( 'Status updated to publish'",
			"Chip_Givewp_Helper::log( \$donation_id, LogType::INFO, __( 'Status updated to failed'",
		);

		$offenders = array();

		foreach ( file( $this->listener_path() ) as $number => $line ) {
			if ( ! str_contains( $line, 'Chip_Givewp_Helper::log(' ) ) {
				continue;
			}

			$is_allowed = false;
			foreach ( $allowed as $prefix ) {
				if ( str_contains( $line, $prefix ) ) {
					$is_allowed = true;
					break;
				}
			}

			if ( ! $is_allowed ) {
				$offenders[] = sprintf( 'listener.php:%d', $number + 1 );
			}
		}

		$this->assertSame(
			array(),
			$offenders,
			'these listener log entries use log() instead of log_throttled(): ' . implode( ', ', $offenders )
		);
	}

	/**
	 * The unauthenticated public-key fetch fallback must be rate-limited.
	 */
	public function test_public_key_fetch_is_throttled(): void {
		$contents = file_get_contents( $this->listener_path() );

		$this->assertStringContainsString(
			"get_transient( 'chip_givewp_public_key_fetch' )",
			$contents,
			'the public-key fetch must check a transient before calling the API'
		);

		$this->assertStringContainsString(
			"set_transient( 'chip_givewp_public_key_fetch'",
			$contents,
			'the public-key fetch must set a transient before calling the API'
		);
	}
}
