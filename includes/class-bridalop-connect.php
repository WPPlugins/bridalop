<?php
/**
 * The WordPress half of the connect handshake.
 *
 *   1. start()  — mint credentials, stash them, send her to BridalOp
 *   2. BridalOp shows the approval screen and redirects back with a code
 *   3. catch_return() — exchange that code server-to-server for a token
 *
 * The credentials we mint in step 1 never travel through the browser. They sit
 * in a short-lived transient here and go out in step 3's direct POST, which is
 * the only moment they're in flight.
 *
 * @package BridalOp
 */

defined( 'ABSPATH' ) || exit;

class BridalOp_Connect {

	const PENDING_TRANSIENT = 'bridalop_pending_connect';
	const NONCE_ACTION      = 'bridalop_connect';

	public function hooks() {
		add_action( 'admin_post_bridalop_connect', array( $this, 'start' ) );
		add_action( 'admin_post_bridalop_disconnect', array( $this, 'disconnect' ) );
		add_action( 'admin_init', array( $this, 'catch_return' ) );
	}

	/**
	 * Step 1 — she clicked Connect.
	 */
	public function start() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You need administrator access to connect a store.', 'bridalop' ) );
		}

		check_admin_referer( self::NONCE_ACTION );

		$platform = isset( $_POST['platform'] ) ? sanitize_key( wp_unslash( $_POST['platform'] ) ) : '';

		if ( ! BridalOp_Platform::is_available( $platform ) ) {
			$this->bail( __( 'That storefront is not active on this site.', 'bridalop' ) );
		}

		$credentials = BridalOp_Credentials::mint( $platform );

		if ( is_wp_error( $credentials ) ) {
			$this->bail( $credentials->get_error_message() );
		}

		// State is our own CSRF check for the round trip — BridalOp echoes it
		// back untouched and we compare on return.
		$state = wp_generate_password( 32, false );

		set_transient(
			self::PENDING_TRANSIENT,
			array(
				'platform'    => $platform,
				'credentials' => $credentials,
				'state'       => $state,
			),
			15 * MINUTE_IN_SECONDS
		);

		$return_url = admin_url( 'admin.php?page=bridalop' );

		$url = add_query_arg(
			array(
				'site'     => rawurlencode( home_url() ),
				'platform' => rawurlencode( $platform ),
				'return'   => rawurlencode( $return_url ),
				'state'    => rawurlencode( $state ),
			),
			trailingslashit( BRIDALOP_APP_URL ) . 'ecom/connect'
		);

		// wp_safe_redirect refuses any host but this one's, so BridalOp's is
		// added to the allow-list just for this hop rather than opening the
		// site's redirect policy up for the whole request lifetime.
		add_filter( 'allowed_redirect_hosts', array( $this, 'allow_app_host' ) );

		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * @param array<int, string> $hosts Allowed redirect hosts.
	 * @return array<int, string>
	 */
	public function allow_app_host( $hosts ) {
		$host = wp_parse_url( BRIDALOP_APP_URL, PHP_URL_HOST );

		if ( $host ) {
			$hosts[] = $host;
		}

		return $hosts;
	}

	/**
	 * Step 3 — she came back from BridalOp with a code.
	 *
	 * Not nonce-verified, and deliberately so.
	 *
	 * This is a return leg from BridalOp, not a form submission — the request
	 * is composed by BridalOp and arrives fresh, so there is no earlier page of
	 * ours to have carried a nonce field. It is protected the way an OAuth
	 * callback is: a random `state` generated in step 1, stashed in a 15-minute
	 * transient, and compared here with hash_equals before anything is trusted.
	 * A forged link cannot guess it, and the transient is single-use.
	 *
	 * Capability is checked too, so this cannot be driven by a logged-out
	 * visitor or a subscriber.
	 */
	public function catch_return() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Presence check only; verified below against the stored state.
		if ( ! isset( $_GET['bridalop_code'] ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$pending = get_transient( self::PENDING_TRANSIENT );

		if ( ! is_array( $pending ) ) {
			$this->bail( __( 'That connection attempt expired. Please try again.', 'bridalop' ) );
		}

		delete_transient( self::PENDING_TRANSIENT );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This IS the CSRF check; see the method docblock.
		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';

		if ( ! hash_equals( (string) $pending['state'], $state ) ) {
			$this->bail( __( 'That connection response could not be verified. Please try again.', 'bridalop' ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reached only after the state comparison above succeeded.
		$code = sanitize_text_field( wp_unslash( $_GET['bridalop_code'] ) );

		$response = wp_remote_post(
			trailingslashit( BRIDALOP_APP_URL ) . 'api/ecom/exchange',
			array(
				'timeout' => 20,
				'headers' => array(
					'Content-Type' => 'application/json',
					'Accept'       => 'application/json',
				),
				'body'    => wp_json_encode(
					array(
						'code'        => $code,
						'site_url'    => home_url(),
						'platform'    => $pending['platform'],
						'credentials' => $pending['credentials'],
					)
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			$this->bail( $response->get_error_message() );
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) || empty( $body['token'] ) ) {
			$message = isset( $body['message'] ) ? $body['message'] : __( 'BridalOp rejected the connection.', 'bridalop' );
			$this->bail( $message );
		}

		BridalOp_Connection::store_token( $body['token'] );
		BridalOp_Connection::save(
			array(
				'platform'     => $pending['platform'],
				'tenant_name'  => isset( $body['tenant_name'] ) ? $body['tenant_name'] : null,
				'site_url'     => isset( $body['site_url'] ) ? $body['site_url'] : home_url(),
				'connected_at' => current_time( 'mysql' ),
			)
		);

		// Report in on the very next request rather than up to an hour later,
		// so BridalOp knows the platform and connector list while she is still
		// sitting on the settings screen that asks about them.
		BridalOp_Heartbeat::invalidate();

		wp_safe_redirect( admin_url( 'admin.php?page=bridalop&bridalop_connected=1' ) );
		exit;
	}

	public function disconnect() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You need administrator access to disconnect.', 'bridalop' ) );
		}

		check_admin_referer( self::NONCE_ACTION );

		BridalOp_Connection::forget();

		wp_safe_redirect( admin_url( 'admin.php?page=bridalop&bridalop_disconnected=1' ) );
		exit;
	}

	/**
	 * Fail back to our own screen with a readable reason. Anything that goes
	 * wrong mid-handshake leaves a half-connected state otherwise, and the
	 * boutique has no way to tell what happened.
	 */
	private function bail( $message ) {
		delete_transient( self::PENDING_TRANSIENT );
		BridalOp_Credentials::revoke();

		wp_safe_redirect(
			add_query_arg(
				'bridalop_error',
				rawurlencode( $message ),
				admin_url( 'admin.php?page=bridalop' )
			)
		);
		exit;
	}
}
