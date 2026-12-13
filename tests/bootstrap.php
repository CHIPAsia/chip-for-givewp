<?php
/**
 * PHPUnit bootstrap for CHIP for GiveWP.
 *
 * @package GiveWPCHIP
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/../vendor/wordpress/wordpress/' );
}

if ( ! defined( 'GWP_CHIP_PLUGIN_PATH' ) ) {
	define( 'GWP_CHIP_PLUGIN_PATH', dirname( __DIR__ ) . '/' );
}

if ( ! defined( 'GWP_CHIP_MODULE_VERSION' ) ) {
	define( 'GWP_CHIP_MODULE_VERSION', 'v1.4.3' );
}

$autoload = GWP_CHIP_PLUGIN_PATH . 'vendor/autoload.php';
if ( ! file_exists( $autoload ) ) {
	echo "Run composer install to install test dependencies.\n";
	exit( 1 );
}
require_once $autoload;

\WP_Mock::bootstrap();

// Stub WordPress functions used by the API but not provided by WP_Mock.
if ( ! function_exists( 'wp_json_encode' ) ) {
	/**
	 * @param mixed $data   Data to encode.
	 * @param int   $options Optional.
	 * @param int   $depth   Optional.
	 * @return string|false
	 */
	function wp_json_encode( $data, $options = 0, $depth = 512 ) {
		return json_encode( $data, $options, $depth );
	}
}

// WordPress HTTP API stubs used by class-chip-givewp-api.php.
if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public function __construct( $code = '', $message = '', $data = '' ) {
		}
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $thing ) {
		return $thing instanceof WP_Error;
	}
}

if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
	function wp_remote_retrieve_response_code( $response ) {
		return isset( $response['response']['code'] ) ? (int) $response['response']['code'] : 200;
	}
}

// WordPress time constants. WordPress is not loaded in the test environment,
// and the resolver passes MINUTE_IN_SECONDS to set_transient().
if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
	define( 'MINUTE_IN_SECONDS', 60 );
}

if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
	define( 'HOUR_IN_SECONDS', 3600 );
}

// Transient stubs: Chip_Givewp_Secrets::decrypt() throttles its failure log with
// one, and WordPress is not loaded here.
if ( ! function_exists( 'get_transient' ) ) {
	/**
	 * @param string $name Transient name.
	 * @return bool
	 */
	function get_transient( $name ) {
		return false;
	}
}

if ( ! function_exists( 'set_transient' ) ) {
	/**
	 * @param string $name  Transient name.
	 * @param mixed  $value Value.
	 * @param int    $ttl   TTL.
	 * @return bool
	 */
	function set_transient( $name, $value, $ttl = 0 ) {
		return true;
	}
}

// Stubs for GiveWP's logging namespace. GiveWP is not installed in the test
// environment, and Chip_Givewp_Helper::log() calls these statics on every
// resolver invocation, so they must exist for the helper to be loadable.
//
// WP_Mock::userFunction() cannot stand in for them: it mocks namespaced
// FUNCTIONS, and a "Class::method" name is rejected as a parse error.
if ( ! class_exists( 'Give\Log\ValueObjects\LogType' ) ) {
	namespace_stub_logtype();
}

/**
 * Declares the LogType / LogCategory / LogFactory stubs.
 *
 * Wrapped in a function so the namespace blocks below are only ever declared
 * once per PHPUnit process.
 *
 * @return void
 */
function namespace_stub_logtype() {
	if ( ! class_exists( 'Give\Log\ValueObjects\LogType' ) ) {
		eval(
			'namespace Give\Log\ValueObjects; class LogType { const HTTP = "http"; const ERROR = "error"; const INFO = "info"; const WARNING = "warning"; const SUCCESS = "success"; }'
		);
	}

	if ( ! class_exists( 'Give\Log\ValueObjects\LogCategory' ) ) {
		eval(
			'namespace Give\Log\ValueObjects; class LogCategory { const PAYMENT = "payment"; }'
		);
	}

	if ( ! class_exists( 'Give\Log\LogFactory' ) ) {
		eval(
			'namespace Give\Log; class LogFactory {
				public static $entries = array();
				public static function makeFromArray( $args = array() ) {
					self::$entries[] = $args;
					return new class() {
						public function save() { return true; }
						public function getId() { return 1; }
					};
				}
			}'
		);
	}
}

// WordPress is not loaded in the test environment, so absint() - used by the
// due-timing resolver - must be stubbed for the helper to be loadable.
// WordPress is not loaded, and Chip_Givewp_Listener::payload_matches_purchase()
// normalises ids with sanitize_key().
if ( ! function_exists( 'sanitize_key' ) ) {
	/**
	 * @param string $key Value to normalise.
	 * @return string
	 */
	function sanitize_key( $key ) {
		return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
	}
}

if ( ! function_exists( 'absint' ) ) {
	/**
	 * @param mixed $value Value to cast.
	 * @return int
	 */
	function absint( $value ) {
		return abs( (int) $value );
	}
}

// Stub for GiveWP's encryption class. GiveWP ships it from 4.21.0.1 and it is
// not installed in the test environment, so Chip_Givewp_Secrets::is_encryption_enabled()
// would always report "unsupported" and the encryption path would never run
// under test. The stub keeps the real contract: a prefix, a context binding and
// a null result when the context does not match.
if ( ! class_exists( 'Give\\Framework\\Support\\Encryption' ) ) {
	eval(
		'namespace Give\Framework\Support;
		final class Encryption {
			const PREFIX = "give_encrypted_v1:";
			public static $enabled = true;
			public static function isEnabled(): bool {
				return self::$enabled;
			}
			public static function isEncrypted( $value ): bool {
				return is_string( $value ) && 0 === strpos( $value, self::PREFIX );
			}
			public static function encrypt( string $value, string $context ): ?string {
				return self::PREFIX . base64_encode( $context . "|" . $value );
			}
			public static function decrypt( string $value, string $context ): ?string {
				if ( ! self::isEncrypted( $value ) ) {
					return null;
				}
				$decoded = base64_decode( substr( $value, strlen( self::PREFIX ) ), true );
				if ( false === $decoded ) {
					return null;
				}
				$parts = explode( "|", $decoded, 2 );
				if ( 2 !== count( $parts ) || $parts[0] !== $context ) {
					return null;
				}
				return $parts[1];
			}
		}'
	);
}

// Load plugin files
require_once GWP_CHIP_PLUGIN_PATH . 'includes/class-chip-givewp-api.php';
require_once GWP_CHIP_PLUGIN_PATH . 'includes/class-chip-givewp-secrets.php';
require_once GWP_CHIP_PLUGIN_PATH . 'includes/class-chip-givewp-helper.php';
require_once GWP_CHIP_PLUGIN_PATH . 'includes/class-chip-givewp-listener.php';
require_once GWP_CHIP_PLUGIN_PATH . 'includes/class-chip-givewp-purchase.php';