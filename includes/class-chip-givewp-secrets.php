<?php
/**
 * Encryption of the CHIP secret keys at rest.
 *
 * @package GiveWPCHIP
 */

defined( 'ABSPATH' ) || exit;

use Give\Log\ValueObjects\LogType;

/**
 * Encrypts the CHIP secret keys stored in the give_settings option.
 *
 * GiveWP 4.21.0.1 added Give\Framework\Support\Encryption, which encrypts
 * values with XChaCha20-Poly1305 and a key derived from GIVE_ENCRYPTION_KEY or
 * the site salts, and started storing the Stripe secret keys through it. The
 * CHIP keys were left in plain text: they sit in the give_settings array, they
 * are exported by GiveWP's Core Settings export, and a database copy carries
 * them in readable form.
 *
 * This class stores the two CHIP keys through that class when it is available,
 * and does nothing when it is not, so the plugin keeps working on GiveWP
 * versions before 4.21.0.1 and on sites that set GIVE_DISABLE_ENCRYPTION.
 *
 * Reads decrypt. A value that cannot be decrypted, for example because
 * GIVE_ENCRYPTION_KEY was removed after the value was stored, is returned as an
 * empty string so it is never sent to the CHIP API as if it were a key, and an
 * administrator is told to enter the key again. The stored value is never
 * overwritten with an empty one, so restoring the constant restores the key.
 *
 * The per-form overrides are not encrypted: GiveWP owns that save path (form
 * meta through its own metabox) and fires no filter this plugin can hook.
 */
class Chip_Givewp_Secrets {

	/**
	 * Settings keys this class encrypts, top level in the give_settings array.
	 *
	 * @var string[]
	 */
	const KEYS = array( 'chip-secret-key', 'chip-test-secret-key' );

	/**
	 * Gateway ids this plugin registers, used to hide a gateway whose key cannot be read.
	 *
	 * @var string[]
	 */
	const GATEWAYS = array( 'chip', 'chip_block' );

	/**
	 * Transient that throttles the "cannot be decrypted" log entry.
	 *
	 * @var string
	 */
	const FAILURE_TRANSIENT = 'chip_givewp_unreadable_key_logged';

	/**
	 * Cached answer of has_unreadable_key() for this request.
	 *
	 * @var bool|null
	 */
	private static $has_unreadable_key;

	/**
	 * Option that records that the stored keys were already migrated.
	 *
	 * @var string
	 */
	const MIGRATED_OPTION = 'chip_givewp_secrets_encrypted';

	/**
	 * Fully qualified name of the GiveWP encryption class.
	 *
	 * @var string
	 */
	const ENCRYPTION_CLASS = 'Give\\Framework\\Support\\Encryption';

	/**
	 * Whether a decryption failure was already logged in this request.
	 *
	 * @var bool
	 */
	private static $logged_failure = false;

	/**
	 * Registers the hooks.
	 *
	 * @return void
	 */
	public static function register() {
		add_filter( 'pre_update_option_give_settings', array( __CLASS__, 'encrypt_settings' ), 10, 2 );
		add_filter( 'give_admin_field_get_value', array( __CLASS__, 'decrypt_admin_field' ), 10, 3 );

		foreach ( self::KEYS as $key ) {
			$context = $key;

			add_filter(
				'give_get_option_' . $key,
				static function ( $value ) use ( $context ) {
					return self::decrypt( $value, $context );
				}
			);
		}

		add_action( 'admin_init', array( __CLASS__, 'migrate_stored_keys' ) );
		add_action( 'admin_notices', array( __CLASS__, 'unreadable_notice' ) );
		add_filter( 'give_enabled_payment_gateways', array( __CLASS__, 'hide_gateways_when_unreadable' ) );
	}

	/**
	 * Removes the CHIP gateways from the checkout when a stored key cannot be read.
	 *
	 * GiveWP does the same for Stripe: without a usable key the gateway can only
	 * fail after the donor has committed, so it is not offered. The admin notice
	 * tells the merchant why.
	 *
	 * @param mixed $gateways Enabled gateways.
	 * @return mixed
	 */
	public static function hide_gateways_when_unreadable( $gateways ) {
		if ( ! is_array( $gateways ) || ! self::has_unreadable_key() ) {
			return $gateways;
		}

		foreach ( self::GATEWAYS as $gateway ) {
			unset( $gateways[ $gateway ] );
		}

		return $gateways;
	}

	/**
	 * Decrypts the two keys while GiveWP renders the settings screen.
	 *
	 * The settings screen does not read through give_get_option(): it reads the
	 * option array and applies give_admin_field_get_value, so without this the
	 * merchant would see the ciphertext in the Secret Key field.
	 *
	 * @param mixed  $value       Field value.
	 * @param string $option_name Option the field belongs to.
	 * @param string $field_id    Field id.
	 * @return mixed
	 */
	public static function decrypt_admin_field( $value, $option_name, $field_id ) {
		if ( 'give_settings' !== $option_name ) {
			return $value;
		}

		if ( ! in_array( $field_id, self::KEYS, true ) ) {
			return $value;
		}

		return self::decrypt( $value, $field_id );
	}

	/**
	 * Reports whether the GiveWP encryption class can be used.
	 *
	 * @return bool
	 */
	public static function is_encryption_enabled() {
		if ( ! self::has_encryption_class() ) {
			return false;
		}

		return (bool) call_user_func( array( self::ENCRYPTION_CLASS, 'isEnabled' ) );
	}

	/**
	 * Reports whether the GiveWP encryption class exists with the methods used here.
	 *
	 * @return bool
	 */
	private static function has_encryption_class() {
		if ( ! class_exists( self::ENCRYPTION_CLASS ) ) {
			return false;
		}

		foreach ( array( 'encrypt', 'decrypt', 'isEncrypted' ) as $method ) {
			if ( ! method_exists( self::ENCRYPTION_CLASS, $method ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Encrypts the CHIP keys before the give_settings option is written.
	 *
	 * Values that are already encrypted are left alone: this filter only turns
	 * plain text into ciphertext, so a site that disables encryption keeps the
	 * ciphertext it already has rather than downgrading it.
	 *
	 * A field saved empty leaves a stored ciphertext that cannot be decrypted
	 * in place, so an administrator who opens the screen, sees an empty field
	 * because the key no longer opens, and saves does not destroy the value that
	 * restoring GIVE_ENCRYPTION_KEY would make readable again. A key that does
	 * open is cleared as usual.
	 *
	 * @param mixed $value     Settings about to be saved.
	 * @param mixed $old_value Settings as stored.
	 * @return mixed
	 */
	public static function encrypt_settings( $value, $old_value = array() ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}

		foreach ( self::KEYS as $key ) {
			$new = isset( $value[ $key ] ) && is_string( $value[ $key ] ) ? $value[ $key ] : '';

			if ( '' === trim( $new ) && self::is_stored_and_unreadable( $key, $old_value ) ) {
				$value[ $key ] = $old_value[ $key ];

				continue;
			}

			if ( ! self::is_encryption_enabled() || '' === trim( $new ) || self::looks_encrypted( $new ) ) {
				continue;
			}

			$encrypted = call_user_func( array( self::ENCRYPTION_CLASS, 'encrypt' ), $new, $key );

			if ( is_string( $encrypted ) && '' !== $encrypted ) {
				$value[ $key ] = $encrypted;
				continue;
			}

			// encrypt() returns null when it cannot produce a value that decrypts
			// back; the key is then stored as typed, and that is worth saying.
			if ( ! self::$logged_failure ) {
				self::$logged_failure = true;
				Chip_Givewp_Helper::log( null, LogType::ERROR, __( 'The CHIP secret key could not be encrypted on this site and was stored in plain text.', 'chip-for-givewp' ) );
			}
		}

		return $value;
	}

	/**
	 * Reports whether a stored value exists and cannot be decrypted.
	 *
	 * @param string $key       Setting key.
	 * @param mixed  $old_value Settings as stored.
	 * @return bool
	 */
	private static function is_stored_and_unreadable( $key, $old_value ) {
		if ( ! is_array( $old_value ) || ! isset( $old_value[ $key ] ) ) {
			return false;
		}

		if ( ! self::looks_encrypted( $old_value[ $key ] ) ) {
			return false;
		}

		return ! is_string( call_user_func( array( self::ENCRYPTION_CLASS, 'decrypt' ), $old_value[ $key ], $key ) );
	}

	/**
	 * Returns the plain text of a stored value, or an empty string when it cannot be decrypted.
	 *
	 * @param mixed  $value   Stored value.
	 * @param string $context Setting or meta key the value is bound to.
	 * @return mixed
	 */
	public static function decrypt( $value, $context ) {
		if ( ! is_string( $value ) || '' === $value || ! self::has_encryption_class() ) {
			return $value;
		}

		if ( ! self::looks_encrypted( $value ) ) {
			return $value;
		}

		$plaintext = call_user_func( array( self::ENCRYPTION_CLASS, 'decrypt' ), $value, $context );

		if ( is_string( $plaintext ) ) {
			return $plaintext;
		}

		if ( ! self::$logged_failure ) {
			self::$logged_failure = true;

			// One entry per five minutes, not one per donor attempt or page view.
			if ( ! get_transient( self::FAILURE_TRANSIENT ) ) {
				set_transient( self::FAILURE_TRANSIENT, 1, 5 * MINUTE_IN_SECONDS );
				Chip_Givewp_Helper::log( null, LogType::ERROR, __( 'The stored CHIP secret key cannot be decrypted. Enter the key again in GiveWP Settings → Gateways → CHIP.', 'chip-for-givewp' ) );
			}
		}

		return '';
	}

	/**
	 * Reports whether a value carries the encryption prefix.
	 *
	 * @param mixed $value Stored value.
	 * @return bool
	 */
	private static function looks_encrypted( $value ) {
		if ( ! is_string( $value ) || ! self::has_encryption_class() ) {
			return false;
		}

		return (bool) call_user_func( array( self::ENCRYPTION_CLASS, 'isEncrypted' ), $value );
	}

	/**
	 * Encrypts keys that were stored before this class existed.
	 *
	 * Runs once per site. The option is read and written directly, so the
	 * give_get_option_* filters do not hand back plain text that this method
	 * would then store unchanged.
	 *
	 * @return void
	 */
	public static function migrate_stored_keys() {
		if ( '1' === (string) get_option( self::MIGRATED_OPTION ) || ! self::is_encryption_enabled() ) {
			return;
		}

		if ( ! current_user_can( 'manage_give_settings' ) && ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$settings = get_option( 'give_settings', null );

		if ( ! is_array( $settings ) ) {
			return;
		}

		$encrypted_settings = self::encrypt_settings( $settings );

		if ( $encrypted_settings !== $settings ) {
			update_option( 'give_settings', $encrypted_settings, false );
		}

		update_option( self::MIGRATED_OPTION, '1' );
	}

	/**
	 * Reports whether a stored CHIP key is encrypted but cannot be decrypted.
	 *
	 * @return bool
	 */
	public static function has_unreadable_key() {
		if ( null !== self::$has_unreadable_key ) {
			return self::$has_unreadable_key;
		}

		self::$has_unreadable_key = false;
		$settings                 = get_option( 'give_settings', null );

		if ( ! is_array( $settings ) ) {
			return self::$has_unreadable_key;
		}

		foreach ( self::KEYS as $key ) {
			if ( ! isset( $settings[ $key ] ) || ! self::looks_encrypted( $settings[ $key ] ) ) {
				continue;
			}

			$plaintext = call_user_func( array( self::ENCRYPTION_CLASS, 'decrypt' ), $settings[ $key ], $key );

			if ( ! is_string( $plaintext ) ) {
				self::$has_unreadable_key = true;

				return true;
			}
		}

		return false;
	}

	/**
	 * Tells an administrator that a stored key cannot be decrypted.
	 *
	 * @return void
	 */
	public static function unreadable_notice() {
		if ( ! current_user_can( 'manage_give_settings' ) && ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( ! self::has_unreadable_key() ) {
			return;
		}

		printf(
			'<div class="notice notice-warning"><p>%s</p></div>',
			esc_html__( 'CHIP: the stored secret key cannot be decrypted on this site, so donations cannot reach CHIP. Enter your secret keys again in GiveWP Settings → Gateways → CHIP.', 'chip-for-givewp' )
		);
	}
}
