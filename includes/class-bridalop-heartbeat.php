<?php
/**
 * Tells BridalOp this site is still alive and still has a working plugin.
 *
 * BridalOp can already tell whether the *site* is up — it calls the store API
 * every few minutes. What it cannot tell is whether this plugin is still here.
 * WooCommerce's REST API keeps answering perfectly after BridalOp is
 * deactivated, so stock pushes carry on succeeding while orders quietly stop
 * arriving, because order capture runs through our PHP hooks and not through
 * that API. From the outside, a boutique whose plugin was switched off during a
 * plugin cleanup looks exactly like one having a slow week.
 *
 * Deliberately not DEPENDENT on WP-Cron. The scheduler is disabled or broken on
 * a meaningful share of managed hosts — we have already hit it on a live site,
 * and it is the reason BridalOp_Health exists. A liveness check that goes silent
 * for the same reason the thing it monitors goes silent is worth nothing.
 *
 * So there are two ways in and neither is trusted alone:
 *
 *   Ordinary traffic — any page view, admin screen or REST call, on `shutdown`
 *   after the response has already gone out to the visitor.
 *
 *   The scheduled canary — covers sites with full-page caching, where a
 *   front-end hit is served without booting PHP at all and the shutdown hook
 *   therefore never runs.
 *
 * Broken cron with traffic, or a cached site with working cron: either one
 * carries it. Both firing costs nothing, because the hourly throttle is claimed
 * before anything is sent.
 *
 * @package BridalOp
 */

defined( 'ABSPATH' ) || exit;

class BridalOp_Heartbeat {

	const TRANSIENT   = 'bridalop_heartbeat_sent';

	/** Last plugin version we successfully told BridalOp about. */
	const OPT_VERSION = 'bridalop_heartbeat_version';

	/**
	 * Once an hour. BridalOp only calls a site silent after 24 hours, so this
	 * leaves ~24 chances to get through before anyone is bothered about it.
	 */
	const INTERVAL = HOUR_IN_SECONDS;

	/**
	 * Sooner while someone is at the checkout, so turning gift cards on or off
	 * in BridalOp shows there within a few minutes.
	 */
	const CHECKOUT_TRANSIENT = 'bridalop_heartbeat_checkout';
	const CHECKOUT_INTERVAL  = 5 * MINUTE_IN_SECONDS;

	public function hooks() {
		add_action( 'shutdown', array( $this, 'on_shutdown' ), 100 );

		// Second trigger, riding the canary BridalOp_Health already schedules.
		//
		// Traffic alone is not quite enough. On a site with full-page caching —
		// WP Rocket, LiteSpeed, Cloudflare APO — a front-end hit is served from
		// cache without booting PHP at all, so a quiet shop could go a day
		// without running our shutdown hook and be reported as silent while
		// nothing is wrong.
		//
		// This is not a retreat to WP-Cron: the whole point is that neither
		// trigger is trusted on its own. Cached site with working cron, or
		// broken cron with ordinary traffic — either one is enough, and the
		// throttle means both firing costs nothing.
		add_action( BridalOp_Health::PING_HOOK, array( $this, 'maybe_send' ), 20 );
	}

	/**
	 * End of an ordinary request: the visitor's page is already rendered, so
	 * we can close their connection first and take our time.
	 */
	public function on_shutdown() {
		if ( ! $this->claim( function_exists( 'is_checkout' ) && did_action( 'wp' ) && is_checkout() ) ) {
			return;
		}

		// Give the visitor their page before spending time on our own errand.
		// Same trick the order sender uses, and the reason neither needs cron.
		//
		// Only safe here. Called mid-request it would flush and close the
		// response before the page — or a REST payload — had been written.
		$let_go = true;

		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		} elseif ( function_exists( 'litespeed_finish_request' ) ) {
			litespeed_finish_request();
		} else {
			$let_go = false;
		}

		// With the visitor gone there is time to hear the answer, which is how
		// this site learns whether the shop takes gift cards.
		$this->send( $let_go );
	}

	/**
	 * Report in from inside a request that is still building its response.
	 * Non-blocking, so it costs about as much as opening a socket.
	 */
	public function maybe_send() {
		// The scheduled one always goes. It is hourly by itself, and on servers
		// that can't let a visitor go early it is the only one that waits to
		// hear the answer.
		$scheduled = wp_doing_cron();

		if ( $this->claim() || $scheduled ) {
			$this->send( $scheduled );
		}
	}

	/**
	 * Is it our turn, and is there anything to report to?
	 *
	 * The slot is claimed before sending rather than after. Two requests
	 * finishing in the same moment would otherwise both send, and on a busy
	 * shop that is a small stampede against BridalOp every hour.
	 *
	 * @param bool $at_checkout Whether this visitor is on the checkout page.
	 * @return bool
	 */
	private function claim( $at_checkout = false ) {
		if ( ! BridalOp_Connection::is_connected() ) {
			return false;
		}

		// A version we haven't reported yet jumps the queue. Updates run
		// through the WordPress updater rather than the activation hook, so
		// without this BridalOp would keep showing the old version — and keep
		// believing an old plugin's limitations — for up to an hour after the
		// boutique had already updated.
		$fresh_build = get_option( self::OPT_VERSION ) !== BRIDALOP_VERSION;

		$due = $at_checkout ? ! get_transient( self::CHECKOUT_TRANSIENT ) : ! get_transient( self::TRANSIENT );

		if ( ! $fresh_build && ! $due ) {
			return false;
		}

		// Return value deliberately ignored. If the write fails we send anyway
		// and try again next request: a chatty heartbeat is a nuisance, a
		// heartbeat that stops because a transient wouldn't save is a false
		// alarm telling a boutique her orders are broken when they aren't.
		set_transient( self::TRANSIENT, 1, self::INTERVAL );
		set_transient( self::CHECKOUT_TRANSIENT, 1, self::CHECKOUT_INTERVAL );

		return true;
	}

	/**
	 * @param bool $blocking Whether to wait for the response. Only callers that
	 *                       need to show a fresh result should.
	 * @return bool|WP_Error True, or the transport error when blocking.
	 */
	public function send( $blocking = false ) {
		$token = BridalOp_Connection::token();

		if ( ! $token ) {
			return false;
		}

		$response = wp_remote_post(
			trailingslashit( BRIDALOP_APP_URL ) . 'api/ecom/heartbeat',
			array(
				'timeout'  => $blocking ? 15 : 10,
				'blocking' => (bool) $blocking,
				'headers'  => array(
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'application/json',
					'Accept'        => 'application/json',
				),
				'body'     => wp_json_encode(
					array(
						'accounting_connectors' => BridalOp_Platform::accounting_connectors(),
						'wp_version'            => get_bloginfo( 'version' ),
						'plugin_version'        => BRIDALOP_VERSION,
						'platform'              => BridalOp_Connection::get( 'platform' ),
						'hooks_ok'              => self::hooks_intact(),
					)
				),
			)
		);

		// Recorded on dispatch, not on a confirmed response: the ordinary
		// path is non-blocking, so there is no response to confirm. A send
		// that fails is picked up by the next hourly beat.
		update_option( self::OPT_VERSION, BRIDALOP_VERSION, false );

		if ( ! $blocking ) {
			return true;
		}

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$answer = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( is_array( $answer ) && isset( $answer['gift_cards'] ) ) {
			BridalOp_Gift_Cards::remember( $answer['gift_cards'] );
		}

		update_option( 'bridalop_heartbeat_last', time(), false );

		return true;
	}

	/**
	 * Is the order listener actually attached?
	 *
	 * Being active is not the same as being wired up. A conflicting plugin
	 * calling remove_all_actions() on the Woo status hook — housekeeping and
	 * performance plugins genuinely do this — leaves BridalOp installed,
	 * enabled, reporting in, and completely deaf to new orders.
	 *
	 * @return bool
	 */
	public static function hooks_intact() {
		$platform = BridalOp_Connection::get( 'platform' );

		$hook = 'fluentcart' === $platform
			? 'fluent_cart/order_paid_done'
			: 'woocommerce_order_status_changed';

		return (bool) has_action( $hook );
	}

	/**
	 * Force the next request to send one. Used after connecting or changing a
	 * setting, so BridalOp sees the new state immediately rather than within
	 * the hour.
	 */
	public static function invalidate() {
		delete_transient( self::TRANSIENT );
	}
}
