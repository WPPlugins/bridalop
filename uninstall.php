<?php
/**
 * Full teardown. Deactivation deliberately leaves the connection intact — a
 * boutique deactivating to troubleshoot shouldn't have to redo the handshake —
 * so cleanup only happens on an actual delete.
 *
 * @package BridalOp
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Wrapped in a closure so nothing here lands in the global scope. An uninstall
 * file runs at the top level, where a bare $key_id or $user_id is a global that
 * could collide with another plugin's teardown running in the same request.
 */
( static function () {
	global $wpdb;

	// Revoke the WooCommerce key we minted, so deleting the plugin doesn't
	// leave live credentials pointing at this site.
	//
	// Direct query on purpose: WooCommerce exposes no API for removing an API
	// key, and its own code writes this table the same way. Nothing to cache
	// either — this runs once, at delete, and then the plugin is gone.
	$key_id = (int) get_option( 'bridalop_woo_key_id' );

	if ( $key_id ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- No WooCommerce API exists for deleting an API key; one-off teardown, nothing to cache.
		$wpdb->delete( $wpdb->prefix . 'woocommerce_api_keys', array( 'key_id' => $key_id ), array( '%d' ) );
	}

	$uuid = get_option( 'bridalop_app_password_uuid' );

	if ( $uuid && class_exists( 'WP_Application_Passwords' ) ) {
		foreach ( get_users( array( 'role' => 'administrator', 'fields' => 'ID' ) ) as $user_id ) {
			WP_Application_Passwords::delete_application_password( $user_id, $uuid );
		}
	}

	delete_option( 'bridalop_token' );
	delete_option( 'bridalop_settings' );
	delete_option( 'bridalop_gift_cards' );
	delete_option( 'bridalop_woo_key_id' );
	delete_option( 'bridalop_app_password_uuid' );
	delete_transient( 'bridalop_pending_connect' );
	delete_transient( 'bridalop_heartbeat_sent' );
	delete_transient( 'bridalop_heartbeat_checkout' );
	delete_option( 'bridalop_heartbeat_version' );
	delete_option( 'bridalop_heartbeat_last' );
	delete_option( 'bridalop_cron_last_ping' );
	delete_option( 'bridalop_cron_watch_from' );
} )();
