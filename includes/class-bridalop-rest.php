<?php
/**
 * REST routes the Vue admin app talks to.
 *
 * The Vue app never calls BridalOp directly. It calls these routes, and they
 * call BridalOp server-side with the bearer token.
 *
 * That indirection is the whole security model for the admin screen: if the
 * token were in the front-end bundle, any admin-area XSS — from any plugin on
 * her site, not just ours — would hand over the boutique's entire BridalOp
 * account. This way the token never leaves PHP.
 *
 * @package BridalOp
 */

defined( 'ABSPATH' ) || exit;

class BridalOp_Rest {

	const NAMESPACE = 'bridalop/v1';

	public function hooks() {
		add_action( 'rest_api_init', array( $this, 'register' ) );
	}

	public function register() {
		register_rest_route(
			self::NAMESPACE,
			'/state',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'state' ),
				'permission_callback' => array( $this, 'can_manage' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/status',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'status' ),
				'permission_callback' => array( $this, 'can_manage' ),
			)
		);
	}

	public function can_manage() {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Everything the screen needs to render itself, in one call.
	 */
	public function state() {
		// Opening this screen is a good moment to report in: it carries the
		// accounting-connector list BridalOp uses to warn about double-posting
		// to QuickBooks, and it proves the plugin is alive. The shutdown-hook
		// heartbeat throttles it to once an hour, so this is free most times.
		( new BridalOp_Heartbeat() )->maybe_send();

		return rest_ensure_response(
			array(
				'connection' => BridalOp_Connection::summary(),
				'platforms'  => BridalOp_Platform::available(),
				'suggested'  => BridalOp_Platform::suggested(),
				'pending'    => BridalOp_Platform::pending(),
				'app_url'    => BRIDALOP_APP_URL,
				'cron'       => BridalOp_Health::cron_status(),
				'hooks_ok'   => BridalOp_Heartbeat::hooks_intact(),
			)
		);
	}

	/**
	 * Live sync status, proxied from BridalOp.
	 */
	public function status() {
		$token = BridalOp_Connection::token();

		if ( ! $token ) {
			return new WP_Error( 'not_connected', __( 'This site is not connected to BridalOp.', 'bridalop' ), array( 'status' => 409 ) );
		}

		$response = wp_remote_get(
			trailingslashit( BRIDALOP_APP_URL ) . 'api/ecom/status',
			array(
				'timeout' => 15,
				'headers' => array(
					'Authorization' => 'Bearer ' . $token,
					'Accept'        => 'application/json',
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'unreachable', $response->get_error_message(), array( 'status' => 502 ) );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = wp_remote_retrieve_body( $response );

		// A revoked or rotated token should read as "reconnect", not as a
		// generic failure — otherwise she has no idea what to do about it.
		if ( 401 === $code ) {
			return new WP_Error( 'token_rejected', __( 'BridalOp no longer recognises this connection. Please reconnect.', 'bridalop' ), array( 'status' => 401 ) );
		}

		// Propagate any other failure as a failure. Passing an error body
		// through with a 200 made the admin screen render it as if it were
		// status data, and it died on the first missing key — a rate limit or
		// a 500 upstream became an unexplained blank panel.
		if ( 200 !== $code ) {
			$decoded = json_decode( $body, true );
			$message = is_array( $decoded ) && ! empty( $decoded['message'] )
				? $decoded['message']
				/* translators: %d: HTTP status code returned by BridalOp. */
				: sprintf( __( 'BridalOp returned an unexpected response (HTTP %d).', 'bridalop' ), $code );

			return new WP_Error( 'upstream_error', $message, array( 'status' => 502 ) );
		}

		$decoded = json_decode( $body, true );

		// Guard the shape too. A proxy, a WAF or a maintenance page can return
		// 200 with something that isn't ours at all.
		if ( ! is_array( $decoded ) || ! isset( $decoded['catalogue'] ) ) {
			return new WP_Error(
				'bad_response',
				__( 'BridalOp sent a response this plugin could not read. It may be mid-deploy — try again shortly.', 'bridalop' ),
				array( 'status' => 502 )
			);
		}

		if ( isset( $decoded['settings']['gift_cards'] ) ) {
			BridalOp_Gift_Cards::remember( $decoded['settings']['gift_cards'] );
		}

		return rest_ensure_response( $decoded );
	}
}
