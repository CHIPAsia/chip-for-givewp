<?php
/**
 * CHIP callback and redirect listener.
 *
 * @package GiveWPCHIP
 */

defined( 'ABSPATH' ) || exit;

use Give\Log\ValueObjects\LogType;

/**
 * Handles CHIP webhook callbacks and customer redirects.
 */
class Chip_Givewp_Listener {

	/**
	 * Single instance of the class.
	 *
	 * @var Chip_Givewp_Listener|null
	 */
	private static $instance;

	const CALLBACK_KEY        = 'chip-for-givewp-callback';
	const CALLBACK_PASSPHRASE = 'chip-for-givewp-webhook';

	const REDIRECT_KEY        = 'chip-for-givewp-redirect';
	const REDIRECT_PASSPHRASE = 'chip-for-givewp-redirect';

	/**
	 * Gets the single instance of the class.
	 *
	 * @return Chip_Givewp_Listener
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	public function __construct() {
		add_action( 'init', array( $this, 'handle_callback' ) );
		add_action( 'init', array( $this, 'handle_redirect' ) );
	}

	/**
	 * Generates the shared callback passphrase for a site that has none yet.
	 *
	 * The old value was md5( site_url() . time() ), which is predictable from the
	 * site URL and the second the first purchase was created. The passphrase is
	 * not the guard for a status write (the X-Signature is), but it should still
	 * not be guessable. Stored values are left alone so callbacks already handed
	 * to CHIP keep working.
	 *
	 * @return string
	 */
	private static function generate_passphrase() {
		try {
			return bin2hex( random_bytes( 16 ) );
		} catch ( \Exception $e ) {
			return wp_generate_password( 32, false, false );
		}
	}

	/**
	 * Builds the callback URL for a donation.
	 *
	 * @param array $params Query parameters.
	 * @return string
	 */
	public function get_callback_url( array $params ) {

		$passphrase = get_option( self::CALLBACK_PASSPHRASE, false );
		if ( ! $passphrase ) {
			$passphrase = self::generate_passphrase();
			update_option( self::CALLBACK_PASSPHRASE, $passphrase );
		}

		$params[ self::CALLBACK_KEY ] = $passphrase;

		return add_query_arg( $params, site_url( '/' ) );
	}

	/**
	 * Builds the redirect URL for a donation.
	 *
	 * @param array $params Query parameters.
	 * @return string
	 */
	public function get_redirect_url( $params ) {
		$params[ self::REDIRECT_KEY ] = self::REDIRECT_PASSPHRASE;

		if ( isset( $params['donation_id'] ) ) {
			$status        = isset( $params['status'] ) ? (string) $params['status'] : '';
			$params['sig'] = self::get_redirect_signature( $params['donation_id'], $status );
		}

		return add_query_arg( $params, site_url( '/' ) );
	}

	/**
	 * Builds the per-donation signature that binds a redirect URL to one donation.
	 *
	 * The redirect passphrase is a public constant, so on its own it
	 * authenticates nothing: any client can call the handler with any donation
	 * id. The signature binds the donation id and the requested status to this
	 * site's salts, so a client cannot reuse its own redirect URL to change the
	 * state of another donation.
	 *
	 * @param int    $donation_id Donation id.
	 * @param string $status      Requested status.
	 * @return string
	 */
	public static function get_redirect_signature( $donation_id, $status ) {
		return hash_hmac( 'sha256', absint( $donation_id ) . '|' . (string) $status, wp_salt( 'nonce' ) );
	}

	/**
	 * Reports whether a redirect request carries the signature for its own
	 * donation id and status.
	 *
	 * Missing and malformed signatures are both rejected, and the comparison is
	 * constant time so a client cannot learn the expected value byte by byte.
	 *
	 * @param int    $donation_id Donation id from the request.
	 * @param string $status      Requested status from the request.
	 * @param string $signature   Signature from the request.
	 * @return bool
	 */
	public static function is_redirect_signature_valid( $donation_id, $status, $signature ) {
		if ( ! is_string( $signature ) || '' === $signature ) {
			return false;
		}

		return hash_equals( self::get_redirect_signature( $donation_id, $status ), $signature );
	}

	/**
	 * Answers a redirect whose signature does not hold, without touching the
	 * donation.
	 *
	 * Uses wp_die() rather than give_die(): GiveWP's die handler ends the
	 * request with `die()` and prints nothing on the front end, which would
	 * leave the donor on a blank page with a 200 status. The default handler
	 * renders the message and sends the 403.
	 *
	 * @param string|null $message Message for the donor.
	 * @return void
	 */
	private function reject_redirect( $message = null ) {
		if ( null === $message ) {
			$message = __( 'This payment link is no longer valid. Please return to the donation form to start a new donation.', 'chip-for-givewp' );
		}

		wp_die(
			esc_html( $message ),
			esc_html__( 'Payment link expired', 'chip-for-givewp' ),
			array( 'response' => 403 )
		);
	}

	/**
	 * Handles the customer redirect after payment.
	 */
	public function handle_redirect() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- CHIP redirect has no nonce; validated via passphrase.
		if ( ! isset( $_GET[ self::REDIRECT_KEY ] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- CHIP redirect has no nonce; validated via passphrase.
		if ( self::REDIRECT_PASSPHRASE !== $_GET[ self::REDIRECT_KEY ] ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- CHIP redirect has no nonce; donation_id is sanitized below.
		$donation_id = isset( $_GET['donation_id'] ) ? absint( $_GET['donation_id'] ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- CHIP redirect has no nonce; status is sanitized below.
		$status = isset( $_GET['status'] ) ? sanitize_text_field( wp_unslash( $_GET['status'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- CHIP redirect has no nonce; sig is sanitized below.
		$signature = isset( $_GET['sig'] ) ? sanitize_text_field( wp_unslash( $_GET['sig'] ) ) : '';

		$signature_is_valid = self::is_redirect_signature_valid( $donation_id, $status, $signature );

		// A cancel request changes the donation state, so it must carry the
		// per-donation signature. The paid and failed paths re-verify the
		// payment against the CHIP API and match the total, so they remain
		// usable for redirect URLs minted before this signature existed.
		if ( 'cancel' === $status && ! $signature_is_valid ) {
			Chip_Givewp_Helper::log_throttled( $donation_id, 'cancel_rejected', LogType::ERROR, __( 'Cancel redirect rejected: invalid or missing signature', 'chip-for-givewp' ) );
			$this->reject_redirect();
		}

		if ( '' !== $signature && ! $signature_is_valid ) {
			Chip_Givewp_Helper::log_throttled( $donation_id, 'signature_rejected', LogType::ERROR, __( 'Redirect rejected: invalid signature', 'chip-for-givewp' ) );
			$this->reject_redirect();
		}

		Chip_Givewp_Helper::log_throttled( null, 'redirect_received', LogType::INFO, __( 'Redirect received', 'chip-for-givewp' ) );

		$this->handle_processing();
	}

	/**
	 * Handles the CHIP webhook callback.
	 */
	public function handle_callback() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- CHIP webhook has no nonce; validated via shared passphrase.
		if ( ! isset( $_GET[ self::CALLBACK_KEY ] ) ) {
			return;
		}

		$passphrase = get_option( self::CALLBACK_PASSPHRASE, false );
		if ( ! $passphrase ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- CHIP webhook has no nonce; validated via shared passphrase.
		$provided = isset( $_GET[ self::CALLBACK_KEY ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::CALLBACK_KEY ] ) ) : '';

		if ( ! is_string( $passphrase ) || '' === $provided || ! hash_equals( (string) $passphrase, $provided ) ) {
			/* translators: 1: Callback failed */
			Chip_Givewp_Helper::log_throttled( null, 'callback_bad_passphrase', LogType::NOTICE, __( 'Callback failed due to invalid passphrase: %1$s', 'chip-for-givewp' ) );
			return;
		}

		/* translators: Callback received */
		Chip_Givewp_Helper::log( null, LogType::INFO, __( 'Callback received', 'chip-for-givewp' ) );

		$this->handle_processing();
	}

	/**
	 * Reports whether a cancel redirect may mark the donation cancelled.
	 *
	 * The four conditions are the ones the handler checks one by one, with a
	 * distinct log entry each; this predicate is the final gate before the
	 * status write, so a change in any condition cannot reach the write.
	 *
	 * @param int        $donation_id Donation id.
	 * @param array|null $payment     CHIP purchase from get_payment().
	 * @return bool
	 */
	public static function should_cancel( $donation_id, $payment ) {
		if ( give_is_payment_complete( $donation_id ) || 'refunded' === give_get_payment_status( $donation_id ) ) {
			return false;
		}

		if ( ! is_array( $payment ) || empty( $payment['id'] ) ) {
			return false;
		}

		return ! ( isset( $payment['status'] ) && 'paid' === $payment['status'] );
	}

	/**
	 * Reports whether a donation is in a state a failure may replace.
	 *
	 * Only a donation that has neither settled nor been closed by the donor or
	 * by a refund may be marked failed. Without this a request that names a paid,
	 * refunded or cancelled donation overwrites that record and the donation no
	 * longer matches the money that moved.
	 *
	 * @param int $donation_id Donation id.
	 * @return bool
	 */
	public static function should_fail( $donation_id ) {
		return in_array( give_get_payment_status( $donation_id ), array( 'pending', 'processing' ), true );
	}

	/**
	 * Reports whether a donation may be marked paid.
	 *
	 * A refunded or cancelled donation must keep that record: publishing it again
	 * would claim money the merchant has already returned, and a donation that is
	 * already complete needs no write.
	 *
	 * @param int $donation_id Donation id.
	 * @return bool
	 */
	public static function should_publish( $donation_id ) {
		/*
		 * `cancelled` is allowed on purpose: a donor who used the cancel link and
		 * then completed the payment has still paid, and the record has to say so.
		 * `refunded` is not: that money has gone back.
		 */
		return in_array( give_get_payment_status( $donation_id ), array( 'pending', 'processing', 'failed', 'cancelled' ), true );
	}

	/**
	 * Marks a donation paid and stamps the CHIP purchase id as its transaction.
	 *
	 * @param int   $donation_id Donation id.
	 * @param array $payment     Payment as reported by CHIP.
	 * @return bool Whether the donation was written.
	 */
	private function publish_donation( $donation_id, $payment ) {
		if ( ! self::should_publish( $donation_id ) ) {
			Chip_Givewp_Helper::log_throttled( $donation_id, 'publish_ignored', LogType::NOTICE, __( 'Publish ignored: the donation is refunded, cancelled or already complete.', 'chip-for-givewp' ), $payment );

			return false;
		}

		Chip_Givewp_Helper::log( $donation_id, LogType::INFO, __( 'Status updated to publish', 'chip-for-givewp' ), $payment );

		$give_payment = new Give_Payment( $donation_id );

		if ( $give_payment && $give_payment->ID > 0 ) {
			$give_payment->status         = 'publish';
			$give_payment->transaction_id = $payment['id'];
			$give_payment->save();
		}

		return true;
	}

	/**
	 * Reports whether a signed callback payload describes this donation.
	 *
	 * The signature proves CHIP signed the bytes; it does not prove the bytes are
	 * about the donation named in the request, so the purchase id in the payload
	 * has to be the purchase id stored for that donation.
	 *
	 * @param string $payload_id  Purchase id from the verified payload.
	 * @param string $purchase_id Purchase id stored for the donation.
	 * @return bool
	 */
	public static function payload_matches_purchase( $payload_id, $purchase_id ) {
		$payload_id  = sanitize_key( (string) $payload_id );
		$purchase_id = sanitize_key( (string) $purchase_id );

		if ( '' === $payload_id || '' === $purchase_id ) {
			return false;
		}

		return hash_equals( $purchase_id, $payload_id );
	}

	/**
	 * Releases the per-donation lock and sends the donor on.
	 *
	 * @param int  $donation_id Donation id.
	 * @param bool $settled     Whether the donation is already paid.
	 * @return void
	 */
	private function release_payment_lock_and_redirect( $donation_id, $settled ) {
		Chip_Givewp_Helper::release_donation_lock( $donation_id, 'payment' );

		if ( $settled ) {
			wp_safe_redirect(
				add_query_arg(
					array(
						'payment-confirmation' => 'chip',
						'payment-id'           => $donation_id,
					),
					give_get_success_page_uri()
				)
			);
		} else {
			wp_safe_redirect( give_get_failed_transaction_uri( '?payment-id=' . $donation_id ) );
		}

		exit;
	}

	/**
	 * Records a donor-initiated cancellation, after the payment is verified.
	 *
	 * The redirect passphrase is public, so this method trusts only the CHIP
	 * API: a donation is cancelled only when it belongs to this gateway, holds
	 * no completed payment yet, and CHIP reports a purchase that is not paid.
	 *
	 * @param int    $donation_id Donation id.
	 * @param int    $form_id     Form id.
	 * @param string $prefix      Settings prefix.
	 */
	private function handle_cancel( $donation_id, $form_id, $prefix ) {

		if ( give_is_payment_complete( $donation_id ) || 'refunded' === give_get_payment_status( $donation_id ) ) {
			Chip_Givewp_Helper::log_throttled( $donation_id, 'cancel_ignored_settled', LogType::NOTICE, __( 'Cancel ignored: donation is already paid or refunded', 'chip-for-givewp' ) );
			$this->redirect_after_cancel( $donation_id, $form_id, $prefix, true );
			return;
		}

		$payment_id = give_get_meta( $donation_id, '_chip_purchase_id', true, false, 'donation' );

		if ( ! $payment_id ) {
			Chip_Givewp_Helper::log_throttled( $donation_id, 'cancel_ignored_no_purchase', LogType::ERROR, __( 'Cancel ignored: no CHIP purchase id is stored for the donation', 'chip-for-givewp' ) );
			$this->redirect_after_cancel( $donation_id, $form_id, $prefix );
			return;
		}

		$secret_key = give_is_test_mode() ? Chip_Givewp_Helper::get_fields( $form_id, 'chip-test-secret-key', $prefix ) : Chip_Givewp_Helper::get_fields( $form_id, 'chip-secret-key', $prefix );
		$brand_id   = Chip_Givewp_Helper::get_fields( $form_id, 'chip-brand-id', $prefix );

		$chip    = Chip_Givewp_API::get_instance( $secret_key, $brand_id );
		$payment = $chip->get_payment( $payment_id );

		if ( ! is_array( $payment ) || empty( $payment['id'] ) ) {
			Chip_Givewp_Helper::log_throttled( $donation_id, 'cancel_ignored_retrieve', LogType::ERROR, __( 'Cancel ignored: the CHIP payment could not be retrieved', 'chip-for-givewp' ) );
			$this->redirect_after_cancel( $donation_id, $form_id, $prefix );
			return;
		}

		if ( isset( $payment['status'] ) && 'paid' === $payment['status'] ) {
			Chip_Givewp_Helper::log_throttled( $donation_id, 'cancel_ignored_paid', LogType::NOTICE, __( 'Cancel ignored: CHIP reports the payment as paid', 'chip-for-givewp' ), $payment );
			$this->redirect_after_cancel( $donation_id, $form_id, $prefix, true );
			return;
		}

		/*
		 * The same per-donation lock the paid path uses. Between the get_payment()
		 * read above and the write below the payment can complete and the
		 * callback can publish the donation; without the lock this cancel would
		 * then overwrite a paid donation.
		 */
		if ( ! Chip_Givewp_Helper::acquire_donation_lock( $donation_id, 'payment', 5 ) ) {
			Chip_Givewp_Helper::log_throttled( $donation_id, 'cancel_lock_busy', LogType::ERROR, __( 'Cancel ignored: could not acquire the donation lock', 'chip-for-givewp' ) );
			$this->redirect_after_cancel( $donation_id, $form_id, $prefix );
			return;
		}

		// Re-read inside the lock: the payment may have completed while waiting.
		$payment = $chip->get_payment( $payment_id );

		if ( ! self::should_cancel( $donation_id, $payment ) ) {
			Chip_Givewp_Helper::log_throttled( $donation_id, 'cancel_ignored_changed', LogType::NOTICE, __( 'Cancel ignored: the donation changed while the lock was taken', 'chip-for-givewp' ), $payment );
			Chip_Givewp_Helper::release_donation_lock( $donation_id, 'payment' );
			$this->redirect_after_cancel( $donation_id, $form_id, $prefix, give_is_payment_complete( $donation_id ) );
			return;
		}

		Chip_Givewp_Helper::log_throttled( $donation_id, 'cancel_completed', LogType::INFO, __( 'Donor cancelled the payment on CHIP checkout', 'chip-for-givewp' ) );
		give_update_payment_status( $donation_id, 'cancelled' );

		Chip_Givewp_Helper::release_donation_lock( $donation_id, 'payment' );

		$this->redirect_after_cancel( $donation_id, $form_id, $prefix );
	}

	/**
	 * Redirects the donor after a cancelled payment.
	 *
	 * @param int    $donation_id Donation id.
	 * @param int    $form_id     Form id.
	 * @param string $prefix      Settings prefix.
	 * @param bool   $success     Redirect to the success page instead of the cancel page.
	 */
	private function redirect_after_cancel( $donation_id, $form_id, $prefix, $success = false ) {

		if ( $success ) {
			$return = add_query_arg(
				array(
					'payment-confirmation' => 'chip',
					'payment-id'           => $donation_id,
				),
				give_get_success_page_uri()
			);

			wp_safe_redirect( $return );
			exit;
		}

		$cancel_url = Chip_Givewp_Helper::get_fields( $form_id, 'chip-cancel-url', $prefix );

		if ( $cancel_url && filter_var( $cancel_url, FILTER_VALIDATE_URL ) ) {
			// phpcs:ignore WordPress.Security.SafeRedirect -- Cancel URL is user-configured and validated via FILTER_VALIDATE_URL.
			wp_redirect( $cancel_url );
		} else {
			wp_safe_redirect( give_get_failed_transaction_uri( '?payment-id=' . $donation_id ) );
		}

		exit;
	}

	/**
	 * Processes the payment status update.
	 */
	private function handle_processing() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- CHIP redirect/callback has no nonce; validated via passphrase above.
		if ( ! isset( $_GET['donation_id'] ) ) {
			Chip_Givewp_Helper::log_throttled( null, 'empty_donation_id', LogType::ERROR, __( 'Processing halted due to empty donation id', 'chip-for-givewp' ) );
			status_header( 403 );
			exit;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- CHIP redirect/callback has no nonce; donation_id is sanitized below.
		$donation_id = absint( $_GET['donation_id'] );

		$form_id       = give_get_payment_form_id( $donation_id );
		$customization = give_get_meta( $form_id, '_give_customize_chip_donations', true );

		$prefix = '';
		if ( give_is_setting_enabled( $customization ) ) {
			$prefix = '_give_';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- CHIP redirect has no nonce; status is sanitized below.
		$redirect_status = isset( $_GET['status'] ) ? sanitize_text_field( wp_unslash( $_GET['status'] ) ) : '';

		/*
		 * Only a redirect carrying the per-donation signature, or a callback whose
		 * X-Signature verified (set below), may write a failure status.
		 */
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- CHIP redirect has no nonce; sig is sanitized below.
		$redirect_signature = isset( $_GET['sig'] ) ? sanitize_text_field( wp_unslash( $_GET['sig'] ) ) : '';
		$signature_is_valid = self::is_redirect_signature_valid( $donation_id, $redirect_status, $redirect_signature );
		$callback_verified  = false;

		// Resolve the gateway before any status write: an unauthenticated
		// redirect must never change a donation that this plugin does not own.
		$payment_gateway = give_get_payment_gateway( $donation_id );

		if ( ! in_array( $payment_gateway, array( 'chip', 'chip_block' ), true ) ) {
			Chip_Givewp_Helper::log_throttled( $donation_id, 'gateway_mismatch', LogType::ERROR, __( 'Processing halted as payment gateway is not chip', 'chip-for-givewp' ) );
			$this->reject_redirect( __( 'This payment link does not belong to this gateway.', 'chip-for-givewp' ) );
		}

		// User explicitly cancelled on CHIP checkout page.
		if ( 'cancel' === $redirect_status ) {
			$this->handle_cancel( $donation_id, $form_id, $prefix );
			return;
		}

		$payment_id = give_get_meta( $donation_id, '_chip_purchase_id', true, false, 'donation' );

		$secret_key = give_is_test_mode() ? Chip_Givewp_Helper::get_fields( $form_id, 'chip-test-secret-key', $prefix ) : Chip_Givewp_Helper::get_fields( $form_id, 'chip-secret-key', $prefix );

		if ( isset( $_SERVER['HTTP_X_SIGNATURE'] ) ) {
			$content    = file_get_contents( 'php://input' );
			$payload    = json_decode( $content, true );
			$company_id = isset( $payload['company_id'] ) ? trim( (string) $payload['company_id'] ) : '';

			$public_key = '';
			if ( is_string( $company_id ) && '' !== $company_id ) {
				$public_key = get_option( 'gwp_chip_public_key_' . $company_id, '' );
				$public_key = is_string( $public_key ) ? str_replace( '\n', "\n", $public_key ) : '';
			}

			if ( '' === $public_key ) {
				/*
				 * An unauthenticated request can choose any company_id, and a cache
				 * miss would otherwise fetch the public key and company UID from
				 * the CHIP API on every hit. Keep the lookup to one attempt per
				 * five minutes; both purchase paths pre-cache the key, so a normal
				 * callback does not depend on this fallback.
				 */
				if ( ! get_transient( 'chip_givewp_public_key_fetch' ) ) {
					set_transient( 'chip_givewp_public_key_fetch', 1, 5 * MINUTE_IN_SECONDS );

					$chip               = Chip_Givewp_API::get_instance( $secret_key, '' );
					$fetched_public_key = $chip->get_public_key();
					$public_key         = is_string( $fetched_public_key ) ? str_replace( '\n', "\n", $fetched_public_key ) : '';

					if ( '' !== $public_key ) {
						Chip_Givewp_Helper::log_throttled( $donation_id, 'public_key_fetched', LogType::INFO, __( 'Public key successfully fetched', 'chip-for-givewp' ) );

						$company_uid = $chip->get_company_uid();
						if ( is_string( $company_uid ) && '' !== $company_uid ) {
							update_option( 'gwp_chip_public_key_' . $company_uid, $public_key, false );
						}
					}
				}
			}

			if ( '' === $public_key ) {
				$message = __( 'Success callback failed to be processed due to failure in verification. No public key available.', 'chip-for-givewp' );
				Chip_Givewp_Helper::log_throttled( $donation_id, 'public_key_unavailable', LogType::ERROR, $message );
				give_die( $message, __( 'Failed verification', 'chip-for-givewp' ), 403 );
			}

			$signature_b64 = isset( $_SERVER['HTTP_X_SIGNATURE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_SIGNATURE'] ) ) : '';
			$signature     = $signature_b64 ? base64_decode( $signature_b64, true ) : false;

			if ( false === $signature ) {
				Chip_Givewp_Helper::log_throttled( $donation_id, 'signature_decode_failed', LogType::ERROR, __( 'Failed to decode X-Signature.', 'chip-for-givewp' ) );
				give_die( __( 'Invalid signature format.', 'chip-for-givewp' ), 403 );
			}

			$key = openssl_pkey_get_public( $public_key );
			if ( false === $key ) {
				Chip_Givewp_Helper::log_throttled( $donation_id, 'public_key_invalid', LogType::ERROR, __( 'Invalid public key.', 'chip-for-givewp' ) );
				give_die( __( 'Invalid public key.', 'chip-for-givewp' ), 403 );
			}

			$verified = ( 1 === openssl_verify( $content, $signature, $key, OPENSSL_ALGO_SHA256 ) );

			$callback_verified = ( true === $verified );

			if ( ! $verified ) {
				$message = __( 'Success callback failed to be processed due to failure in verification. Falling back to API lookup.', 'chip-for-givewp' );

				Chip_Givewp_Helper::log_throttled( $donation_id, 'callback_fallback_lookup', LogType::NOTICE, $message );

				$brand_id = Chip_Givewp_Helper::get_fields( $form_id, 'chip-brand-id', $prefix );
				$chip     = Chip_Givewp_API::get_instance( $secret_key, $brand_id );
				$payment  = $chip->get_payment( $payment_id );

				if ( ! is_array( $payment ) || empty( $payment['id'] ) ) {
					Chip_Givewp_Helper::log_throttled( $donation_id, 'callback_fallback_failed', LogType::ERROR, __( 'API fallback failed to retrieve payment.', 'chip-for-givewp' ) );
					give_die( __( 'Failed verification and API fallback failed.', 'chip-for-givewp' ), 403 );
				}
			} else {
				/*
				 * A verified body proves CHIP signed those bytes, not that they
				 * describe the donation named in this request. Without the
				 * binding below a recorded body settles any donation of the same
				 * total and stamps the other purchase's id on it.
				 */
				$payload_id = isset( $payload['id'] ) ? (string) $payload['id'] : '';

				if ( ! self::payload_matches_purchase( $payload_id, (string) $payment_id ) ) {
					Chip_Givewp_Helper::log_throttled( $donation_id, 'callback_payload_mismatch', LogType::ERROR, __( 'Callback payload rejected: it does not belong to this donation.', 'chip-for-givewp' ) );
					wp_die(
						esc_html__( 'Callback payload does not belong to this donation.', 'chip-for-givewp' ),
						esc_html__( 'Failed verification', 'chip-for-givewp' ),
						array( 'response' => 403 )
					);
				}

				$payment = $payload;
			}

			$payment_id = is_array( $payment ) && array_key_exists( 'id', $payment ) ? sanitize_key( $payment['id'] ) : '';

			Chip_Givewp_Helper::log_throttled( $donation_id, 'callback_validated', LogType::INFO, __( 'Callback message successfully validated', 'chip-for-givewp' ), $payment );
		} elseif ( $payment_id ) {
			$brand_id = Chip_Givewp_Helper::get_fields( $form_id, 'chip-brand-id', $prefix );

			$chip    = Chip_Givewp_API::get_instance( $secret_key, $brand_id );
			$payment = $chip->get_payment( $payment_id );

			Chip_Givewp_Helper::log_throttled( $donation_id, 'purchases_fetched', LogType::HTTP, __( 'Successfully get purchases', 'chip-for-givewp' ), $payment );
		} else {
			Chip_Givewp_Helper::log_throttled( $donation_id, 'unexpected_response', LogType::ERROR, __( 'Unexpected response', 'chip-for-givewp' ) );
			give_die( __( 'Unexpected response', 'chip-for-givewp' ) );
		}

		// The API client returns null for every failure shape, so a response that
		// reaches this point is not guaranteed to be an array. Without this guard
		// the dereferences below read offsets off null, which reports a misleading
		// "total does not match" instead of the real API failure.
		if ( ! is_array( $payment ) ) {
			$message = __( 'Failed to retrieve the payment from CHIP.', 'chip-for-givewp' );
			Chip_Givewp_Helper::log_throttled( $donation_id, 'payment_retrieve_failed', LogType::ERROR, $message );
			give_die( $message, __( 'Failed verification', 'chip-for-givewp' ), 403 );
		}

		if ( give_get_payment_total( $donation_id ) !== round( $payment['purchase']['total'] / 100, give_get_price_decimals( $donation_id ) ) ) {
			Chip_Givewp_Helper::log_throttled( $donation_id, 'payment_total_mismatch', LogType::ERROR, __( 'Payment total does not match!', 'chip-for-givewp' ), $payment );
			give_die( __( 'Payment total does not match!', 'chip-for-givewp' ) );
		}

		if ( 'paid' !== $payment['status'] ) {
			/*
			 * The failure write is serialised with the paid path for the same
			 * reason: between the get_payment() read above and this write the
			 * payment can complete, and a failure written afterwards would
			 * contradict money that has been taken. A refunded or cancelled
			 * donation is not replaced either: its record has to keep matching
			 * the money that already moved.
			 */
			if ( ! Chip_Givewp_Helper::acquire_donation_lock( $donation_id, 'payment', 5 ) ) {
				Chip_Givewp_Helper::log_throttled( $donation_id, 'failure_lock_busy', LogType::ERROR, __( 'Could not acquire payment lock, possible duplicate processing attempt.', 'chip-for-givewp' ) );
				wp_die(
					esc_html__( 'Payment is being processed, please refresh in a moment.', 'chip-for-givewp' ),
					esc_html__( 'Please wait', 'chip-for-givewp' ),
					array( 'response' => 409 )
				);
			}

			/*
			 * The payment this request started with is a cached read: it can
			 * complete between that read and this write. Re-read the gateway
			 * inside the lock and let that answer decide, so a request that
			 * arrives while a payment is completing publishes the donation
			 * instead of recording money that has been taken as failed. This is
			 * also what makes the unsigned failure path safe: the write no longer
			 * reflects what the caller asked for, only what the gateway reports.
			 */
			$chip_for_reread = Chip_Givewp_API::get_instance(
				$secret_key,
				Chip_Givewp_Helper::get_fields( $form_id, 'chip-brand-id', $prefix )
			);
			$latest_payment  = $chip_for_reread->get_payment( $payment_id );

			if ( is_array( $latest_payment ) && isset( $latest_payment['status'] ) ) {
				$payment = $latest_payment;

				if ( 'paid' === $payment['status'] ) {
					Chip_Givewp_Helper::log_throttled( $donation_id, 'failure_race_published', LogType::INFO, __( 'The payment completed before the failure write; the donation is published instead.', 'chip-for-givewp' ), $payment );

					$this->publish_donation( $donation_id, $payment );
					$this->release_payment_lock_and_redirect( $donation_id, true );
				}
			}

			/*
			 * A failure write is allowed from a redirect that carries the per-donation
			 * signature, or from a callback whose X-Signature verified. An unsigned
			 * redirect can still read and redirect, but may not write: otherwise anyone
			 * who guesses a pending donation id flips it to failed, firing the failed
			 * hooks and emails and skewing the statistics.
			 */
			if ( ! $signature_is_valid && ! $callback_verified ) {
				Chip_Givewp_Helper::log_throttled( $donation_id, 'failure_not_signed', LogType::NOTICE, __( 'Failure ignored: the request carries no signature for this donation.', 'chip-for-givewp' ), $payment );

				$this->release_payment_lock_and_redirect( $donation_id, give_is_payment_complete( $donation_id ) );
			}

			if ( ! self::should_fail( $donation_id ) ) {
				Chip_Givewp_Helper::log_throttled( $donation_id, 'failure_state_unchanged', LogType::NOTICE, __( 'Failure ignored: the donation is no longer in a state a failure may replace.', 'chip-for-givewp' ), $payment );

				$this->release_payment_lock_and_redirect( $donation_id, give_is_payment_complete( $donation_id ) );
			}

			Chip_Givewp_Helper::log( $donation_id, LogType::INFO, __( 'Status updated to failed', 'chip-for-givewp' ), $payment );

			give_update_payment_status( $donation_id, 'failed' );

			Chip_Givewp_Helper::release_donation_lock( $donation_id, 'payment' );

			$cancel_url = Chip_Givewp_Helper::get_fields( $form_id, 'chip-cancel-url', $prefix );
			if ( $cancel_url && filter_var( $cancel_url, FILTER_VALIDATE_URL ) ) {
				// phpcs:ignore WordPress.Security.SafeRedirect -- Cancel URL is user-configured and validated via FILTER_VALIDATE_URL.
				wp_redirect( $cancel_url );
			} else {
				wp_safe_redirect( give_get_failed_transaction_uri( '?payment-id=' . $donation_id ) );
			}
			exit;
		}

		if ( ! Chip_Givewp_Helper::acquire_donation_lock( $donation_id, 'payment', 15 ) ) {
			Chip_Givewp_Helper::log_throttled( $donation_id, 'paid_lock_busy', LogType::ERROR, __( 'Could not acquire payment lock, possible duplicate processing attempt.', 'chip-for-givewp' ) );
			wp_die(
				esc_html__( 'Payment is being processed, please refresh in a moment.', 'chip-for-givewp' ),
				esc_html__( 'Please wait', 'chip-for-givewp' ),
				array( 'response' => 409 )
			);
		}

		if ( ! give_is_payment_complete( $donation_id ) && 'paid' === $payment['status'] ) {
			$this->publish_donation( $donation_id, $payment );
		}

		Chip_Givewp_Helper::release_donation_lock( $donation_id, 'payment' );

		$return = add_query_arg(
			array(
				'payment-confirmation' => 'chip',
				'payment-id'           => $donation_id,
			),
			give_get_success_page_uri()
		);

		Chip_Givewp_Helper::log_throttled( $donation_id, 'processing_completed', LogType::INFO, __( 'Processing completed', 'chip-for-givewp' ), $payment );

		$success_url = Chip_Givewp_Helper::get_fields( $form_id, 'chip-success-url', $prefix );
		if ( $success_url && filter_var( $success_url, FILTER_VALIDATE_URL ) ) {
			// phpcs:ignore WordPress.Security.SafeRedirect -- Success URL is user-configured and validated via FILTER_VALIDATE_URL.
			wp_redirect( $success_url );
		} else {
			wp_safe_redirect( $return );
		}
		exit;
	}
}

Chip_Givewp_Listener::get_instance();
