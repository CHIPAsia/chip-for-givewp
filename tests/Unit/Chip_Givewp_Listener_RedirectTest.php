<?php
/**
 * Tests for the redirect signature added to close an unauthenticated
 * donation-state change through the public redirect passphrase.
 *
 * The redirect passphrase is a literal public constant, so the redirect URL
 * must bind the donation id and the requested status to this site's salts.
 * Without that binding any client could mint a URL for one donation and replay
 * it against another.
 *
 * @package GiveWPCHIP
 */

namespace GiveWPCHIP\Tests\Unit;

use Chip_Givewp_Listener;
use PHPUnit\Framework\TestCase;
use WP_Mock;

/**
 * @covers \Chip_Givewp_Listener::get_redirect_signature
 * @covers \Chip_Givewp_Listener::is_redirect_signature_valid
 * @covers \Chip_Givewp_Listener::get_redirect_url
 */
class Chip_Givewp_Listener_RedirectTest extends TestCase {

	/**
	 * Set up WP_Mock.
	 */
	public function setUp(): void {
		WP_Mock::setUp();
	}

	/**
	 * Tear down WP_Mock after each test.
	 */
	public function tearDown(): void {
		WP_Mock::tearDown();
	}

	/**
	 * Stubs the site salt, which the signature reads.
	 *
	 * @param int $calls Expected number of signature computations.
	 */
	private function mock_signature_inputs( int $calls ) {
		WP_Mock::userFunction(
			'wp_salt',
			array(
				'return' => 'test-site-salt',
				'times'  => $calls,
			)
		);
	}

	/**
	 * The signature is stable for one donation and one status.
	 */
	public function test_signature_is_deterministic(): void {
		$this->mock_signature_inputs( 2 );

		$this->assertSame(
			Chip_Givewp_Listener::get_redirect_signature( 42, 'cancel' ),
			Chip_Givewp_Listener::get_redirect_signature( 42, 'cancel' )
		);
	}

	/**
	 * A signature cannot be replayed for another donation.
	 */
	public function test_signature_is_bound_to_the_donation(): void {
		$this->mock_signature_inputs( 2 );

		$this->assertNotSame(
			Chip_Givewp_Listener::get_redirect_signature( 42, 'cancel' ),
			Chip_Givewp_Listener::get_redirect_signature( 43, 'cancel' )
		);
	}

	/**
	 * A signature cannot be replayed for another status.
	 */
	public function test_signature_is_bound_to_the_status(): void {
		$this->mock_signature_inputs( 2 );

		$this->assertNotSame(
			Chip_Givewp_Listener::get_redirect_signature( 42, 'cancel' ),
			Chip_Givewp_Listener::get_redirect_signature( 42, '' )
		);
	}

	/**
	 * A valid signature for the same donation and status is accepted.
	 */
	public function test_valid_signature_is_accepted(): void {
		$this->mock_signature_inputs( 2 );

		$signature = Chip_Givewp_Listener::get_redirect_signature( 42, 'cancel' );

		$this->assertTrue( Chip_Givewp_Listener::is_redirect_signature_valid( 42, 'cancel', $signature ) );
	}

	/**
	 * The empty signature of a request that mints its own URL is refused, so a
	 * client cannot cancel a donation by dropping the parameter.
	 */
	public function test_missing_signature_is_refused(): void {
		WP_Mock::userFunction(
			'wp_salt',
			array(
				'return' => 'test-site-salt',
				'times'  => 0,
			)
		);

		$this->assertFalse( Chip_Givewp_Listener::is_redirect_signature_valid( 42, 'cancel', '' ) );
	}

	/**
	 * A signature minted for another donation or another status is refused.
	 */
	public function test_signature_for_another_donation_is_refused(): void {
		$this->mock_signature_inputs( 2 );

		$other_signature = Chip_Givewp_Listener::get_redirect_signature( 43, 'cancel' );

		$this->assertFalse( Chip_Givewp_Listener::is_redirect_signature_valid( 42, 'cancel', $other_signature ) );
	}

	/**
	 * The redirect URL carries the signature for the donation and status.
	 */
	public function test_redirect_url_carries_the_signature(): void {
		$this->mock_signature_inputs( 2 );

		WP_Mock::userFunction(
			'site_url',
			array(
				'return' => 'https://example.test/',
				'times'  => 1,
			)
		);

		WP_Mock::userFunction(
			'add_query_arg',
			array(
				'return' => static function ( $args, $url ) {
					return $url . '?' . http_build_query( $args );
				},
				'times'  => 1,
			)
		);

		$listener = Chip_Givewp_Listener::get_instance();

		$url = $listener->get_redirect_url(
			array(
				'donation_id' => 42,
				'status'      => 'cancel',
			)
		);

		parse_str( (string) wp_parse_url_query( $url ), $query );

		$this->assertArrayHasKey( 'sig', $query, 'the redirect URL must carry a signature' );
		$this->assertSame(
			Chip_Givewp_Listener::get_redirect_signature( 42, 'cancel' ),
			$query['sig']
		);
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\wp_parse_url_query' ) ) {
	/**
	 * Returns the query component of a URL, without WordPress.
	 *
	 * @param string $url URL to parse.
	 * @return string
	 */
	function wp_parse_url_query( $url ) {
		$parts = parse_url( $url );

		return isset( $parts['query'] ) ? $parts['query'] : '';
	}
}
