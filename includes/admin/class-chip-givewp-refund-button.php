<?php
/**
 * Adds a manual refund button to the donation details admin page.
 *
 * @package GiveWPCHIP
 */

defined( 'ABSPATH' ) || exit;

use Give\Log\ValueObjects\LogType;

/**
 * Admin refund button handler.
 */
class Chip_Givewp_Refund_Button {

	/**
	 * Single instance of the class.
	 *
	 * @var Chip_Givewp_Refund_Button|null
	 */
	private static $instance;

	/**
	 * Gets the single instance of the class.
	 *
	 * @return Chip_Givewp_Refund_Button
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

		if ( ! defined( 'GWP_CHIP_DISABLE_REFUND_PAYMENT' ) ) {
			$this->add_actions();
		}
	}

	/**
	 * Adds WordPress actions.
	 */
	public function add_actions() {

		add_action( 'give_view_donation_details_payment_meta_after', array( $this, 'refund_button' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_js' ) );
		add_action( 'wp_ajax_gwp_chip_refund', array( $this, 'refund' ), 10, 0 );
	}

	/**
	 * Renders the refund button on the donation details page.
	 *
	 * @param int $donation_id Donation ID.
	 */
	public function refund_button( $donation_id ) {

		if ( ! in_array( give_get_payment_gateway( $donation_id ), array( 'chip', 'chip_block' ), true ) ) {
			return;
		}

		if ( ! give_is_payment_complete( $donation_id ) ) {
			return;
		}

		if ( ! give_get_meta( $donation_id, '_give_payment_transaction_id', true ) ) {
			return;
		}

		?>
		<div class="give-order-tx-id give-admin-box-inside">
			<p>
				<button id="chip-refund-button" class="button button-primary"
					data-nonce="<?php echo esc_attr( wp_create_nonce( 'gwp_chip_refund_payment' ) ); ?>"
					data-donation-id="<?php echo esc_attr( $donation_id ); ?>"><?php esc_html_e( 'Refund', 'chip-for-givewp' ); ?></button>
			</p>
		</div>
		<?php
	}

	/**
	 * Enqueues the refund JavaScript.
	 *
	 * @param string $hook Current admin page.
	 */
	public function enqueue_js( $hook ) {

		if ( 'give_forms_page_give-payment-history' === $hook ) {
			wp_enqueue_script( 'gwp_chip_metabox', plugins_url( 'includes/js/refund.js', GWP_CHIP_FILE ), array(), GWP_CHIP_MODULE_VERSION, true );
		}
	}

	/**
	 * Processes the refund via AJAX.
	 */
	public function refund() {

		check_admin_referer( 'gwp_chip_refund_payment', 'gwp_chip_refund_payment' );

		$donation_id = absint( $_POST['donation_id'] ?? '' );

		if ( empty( $donation_id ) ) {
			Chip_Givewp_Helper::log( null, LogType::ERROR, __( 'Donation ID was empty', 'chip-for-givewp' ) );
			die( '-1' );
		}

		if ( ! current_user_can( 'edit_give_payments', $donation_id ) ) {
			Chip_Givewp_Helper::log( $donation_id, LogType::ERROR, __( 'User didn\'t have permission to refund payment', 'chip-for-givewp' ) );
			wp_die( esc_html__( 'You do not have permission to refund payments.', 'chip-for-givewp' ), esc_html__( 'Error', 'chip-for-givewp' ), array( 'response' => 403 ) );
		}

		if ( ! give_is_payment_complete( $donation_id ) ) {
			Chip_Givewp_Helper::log( $donation_id, LogType::ERROR, __( 'Donation is not in completed state.', 'chip-for-givewp' ) );
			wp_die( esc_html__( 'Donation is not in completed state.', 'chip-for-givewp' ), esc_html__( 'Error', 'chip-for-givewp' ), array( 'response' => 403 ) );
		}

		// The same eligibility the button renderer applies, so a hand-made
		// request cannot refund a donation this plugin does not own.
		if ( ! in_array( give_get_payment_gateway( $donation_id ), array( 'chip', 'chip_block' ), true ) ) {
			Chip_Givewp_Helper::log( $donation_id, LogType::ERROR, __( 'Refund rejected: donation is not a CHIP donation.', 'chip-for-givewp' ) );
			wp_die( esc_html__( 'This donation was not paid through CHIP.', 'chip-for-givewp' ), esc_html__( 'Error', 'chip-for-givewp' ), array( 'response' => 403 ) );
		}

		$transaction_id = give_get_meta( $donation_id, '_give_payment_transaction_id', true );

		if ( ! $transaction_id ) {
			Chip_Givewp_Helper::log( $donation_id, LogType::ERROR, __( 'Refund rejected: no CHIP transaction id is stored for the donation.', 'chip-for-givewp' ) );
			wp_die( esc_html__( 'No CHIP transaction is stored for this donation.', 'chip-for-givewp' ), esc_html__( 'Error', 'chip-for-givewp' ), array( 'response' => 403 ) );
		}

		if ( Chip_Givewp_Helper::is_donation_refunded( $donation_id ) ) {
			Chip_Givewp_Helper::log( $donation_id, LogType::ERROR, __( 'Donation already refunded in CHIP.', 'chip-for-givewp' ) );
			wp_die( esc_html__( 'Donation already refunded in CHIP.', 'chip-for-givewp' ), esc_html__( 'Error', 'chip-for-givewp' ), array( 'response' => 403 ) );
		}

		if ( ! Chip_Givewp_Helper::acquire_donation_lock( $donation_id, 'refund' ) ) {
			Chip_Givewp_Helper::log( $donation_id, LogType::ERROR, __( 'Refund rejected: another refund of this donation is in progress.', 'chip-for-givewp' ) );
			wp_die( esc_html__( 'A refund for this donation is already in progress.', 'chip-for-givewp' ), esc_html__( 'Error', 'chip-for-givewp' ), array( 'response' => 409 ) );
		}

		// The lock was taken after the check above; check again inside it.
		if ( Chip_Givewp_Helper::is_donation_refunded( $donation_id ) ) {
			wp_die( esc_html__( 'Donation already refunded in CHIP.', 'chip-for-givewp' ), esc_html__( 'Error', 'chip-for-givewp' ), array( 'response' => 403 ) );
		}

		$form_id       = give_get_payment_form_id( $donation_id );
		$customization = give_get_meta( $form_id, '_give_customize_chip_donations', true );

		$prefix = '';
		if ( give_is_setting_enabled( $customization ) ) {
			$prefix = '_give_';
		}

		$secret_key = give_is_test_mode() ? Chip_Givewp_Helper::get_fields( $form_id, 'chip-test-secret-key', $prefix ) : Chip_Givewp_Helper::get_fields( $form_id, 'chip-secret-key', $prefix );
		$brand_id   = Chip_Givewp_Helper::get_fields( $form_id, 'chip-brand-id', $prefix );
		$payment_id = $transaction_id;

		$chip    = Chip_Givewp_API::get_instance( $secret_key, $brand_id );
		$payment = $chip->refund_payment( $payment_id );

		if ( ! is_array( $payment ) || ! array_key_exists( 'id', $payment ) ) {
			/* translators: Return from CHIP refund_payment API. */
			$msg = sprintf( esc_html__( 'There was an error while refunding the payment. Details: %s', 'chip-for-givewp' ), wp_json_encode( $payment ) );
			Chip_Givewp_Helper::log( $donation_id, LogType::ERROR, $msg );
			wp_die( esc_html( $msg ), esc_html__( 'Error', 'chip-for-givewp' ), array( 'response' => 403 ) );
		}

		Chip_Givewp_Helper::log( $donation_id, LogType::HTTP, __( 'Payment refunded.', 'chip-for-givewp' ), $payment );

		Chip_Givewp_Helper::mark_donation_refunded( $donation_id );

		give_update_payment_status( $donation_id, 'refunded' );

		Chip_Givewp_Helper::release_donation_lock( $donation_id, 'refund' );

		$note_id = Give()->comment->db->add(
			array(
				'comment_parent'  => $donation_id,
				'user_id'         => get_current_user_id(),
				/* translators: CHIP Transaction ID for Refund transaction. */
				'comment_content' => sprintf( __( 'Donation has been refunded with ID: %s', 'chip-for-givewp' ), $payment['id'] ),
				'comment_type'    => 'donation',
			)
		);

		// phpcs:ignore WordPress.NamingConventions.ValidHookName,WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- GiveWP core action for donor note emails.
		do_action( 'give_donor-note_email_notification', $note_id, $donation_id );

		die( esc_html( give_get_payment_note_html( $note_id ) ) );
	}
}

Chip_Givewp_Refund_Button::get_instance();
