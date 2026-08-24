<?php
/**
 * Is WordPress's scheduler actually running on this site?
 *
 * Worth checking because the failure is silent. Managed hosts commonly set
 * DISABLE_WP_CRON and drive wp-cron.php from a system cron instead — which is
 * the right setup, until that cron is missing or misconfigured. Then scheduled
 * work simply never happens and nothing anywhere says so.
 *
 * Detection is a canary rather than a guess: we schedule our own hourly event
 * and record when it last fired. If it hasn't fired in hours, the scheduler
 * isn't running — that's evidence about *our* events, not an inference from
 * someone else's.
 *
 * @package BridalOp
 */

defined( 'ABSPATH' ) || exit;

class BridalOp_Health {

	const PING_HOOK      = 'bridalop_cron_ping';
	const OPT_LAST_PING  = 'bridalop_cron_last_ping';
	const OPT_WATCH_FROM = 'bridalop_cron_watch_from';

	/** Grace period before we're willing to call it stalled. */
	const STALE_AFTER = 3 * HOUR_IN_SECONDS;

	public function hooks() {
		add_action( 'init', array( $this, 'ensure_canary' ) );
		add_action( self::PING_HOOK, array( $this, 'record_ping' ) );
	}

	/**
	 * Keep an hourly canary scheduled, and note when we started watching so a
	 * freshly-installed plugin doesn't report a problem before it could
	 * possibly have run.
	 */
	public function ensure_canary() {
		if ( ! get_option( self::OPT_WATCH_FROM ) ) {
			update_option( self::OPT_WATCH_FROM, time(), false );
		}

		if ( ! wp_next_scheduled( self::PING_HOOK ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, 'hourly', self::PING_HOOK );
		}
	}

	public function record_ping() {
		update_option( self::OPT_LAST_PING, time(), false );
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function cron_status() {
		$disabled   = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
		$last_ping  = (int) get_option( self::OPT_LAST_PING );
		$watch_from = (int) get_option( self::OPT_WATCH_FROM );
		$overdue    = self::overdue_events();

		if ( $last_ping ) {
			// The canary has fired at some point — the only question is when.
			$state = ( time() - $last_ping ) < self::STALE_AFTER ? 'ok' : 'stalled';
		} elseif ( ! $watch_from || ( time() - $watch_from ) < self::STALE_AFTER ) {
			// Never fired, but we haven't been watching long enough to say so.
			// A missing watch_from means the canary hasn't even been scheduled
			// yet — reporting "stalled" there would accuse a host of a fault
			// on a plugin installed two minutes ago.
			$state = 'unknown';
		} else {
			$state = 'stalled';
		}

		return array(
			'state'          => $state,
			'wp_cron_disabled' => $disabled,
			'last_run'       => $last_ping ? human_time_diff( $last_ping ) . ' ago' : null,
			'overdue_events' => $overdue,
			'guidance'       => self::guidance( $state, $disabled ),
		);
	}

	/**
	 * Events whose time came and went. Corroborates the canary — and catches
	 * the case where the scheduler stopped only recently.
	 */
	private static function overdue_events() {
		if ( ! function_exists( '_get_cron_array' ) ) {
			return 0;
		}

		$crons = _get_cron_array();

		if ( ! is_array( $crons ) ) {
			return 0;
		}

		$cutoff = time() - ( 15 * MINUTE_IN_SECONDS );
		$count  = 0;

		foreach ( $crons as $timestamp => $hooks ) {
			if ( $timestamp < $cutoff ) {
				$count += count( $hooks );
			}
		}

		return $count;
	}

	/**
	 * Plain steps, not a stack trace. Written for a boutique owner who will
	 * forward this to whoever built her website.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function guidance( $state, $disabled ) {
		if ( 'stalled' !== $state ) {
			return null;
		}

		if ( $disabled ) {
			return array(
				'headline' => __( "Your site's scheduled tasks aren't running", 'bridalop' ),
				'summary'  => __( "WordPress's built-in scheduler is switched off on this site, and nothing has taken over from it. That's a common hosting setup, but it needs a server cron job to replace it — and this one is missing.", 'bridalop' ),
				'steps'    => array(
					__( 'Ask your host (or whoever manages your site) to add a cron job that runs wp-cron.php every 5 minutes.', 'bridalop' ),
					__( 'Most managed hosts have a "Cron Jobs" section where this can be added in a couple of clicks.', 'bridalop' ),
					__( 'If you use a host panel, the command is usually: php /path-to-your-site/wp-cron.php', 'bridalop' ),
				),
			);
		}

		return array(
			'headline' => __( "Your site's scheduled tasks look stalled", 'bridalop' ),
			'summary'  => __( "WordPress runs scheduled work when someone visits your site. On a quiet site that can stop happening — or a plugin or caching layer may be blocking it.", 'bridalop' ),
			'steps'    => array(
				__( 'If your site gets very little traffic, ask your host to run wp-cron.php on a schedule instead.', 'bridalop' ),
				__( 'Check whether a security or caching plugin is blocking wp-cron.php.', 'bridalop' ),
			),
		);
	}
}
