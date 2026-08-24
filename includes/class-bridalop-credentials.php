<?php
/**
 * Mints the credentials BridalOp will use to talk back to this site.
 *
 * This is what makes the connect flow one click. The boutique never visits
 * WooCommerce's REST API screen, never generates a key, never copies a secret
 * into another tab. The plugin is already running as an administrator, so it
 * creates the credential itself and hands it over during the exchange.
 *
 * @package BridalOp
 */

defined( 'ABSPATH' ) || exit;

class BridalOp_Credentials {

	/**
	 * Create credentials for the given platform.
	 *
	 * @param string $platform Platform key.
	 * @return array<string, string>|WP_Error
	 */
	public static function mint( $platform ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'forbidden', __( 'You need administrator access to connect a store.', 'bridalop' ) );
		}

		switch ( $platform ) {
			case BridalOp_Platform::WOO:
				return self::mint_woo_key();

			case BridalOp_Platform::FLUENTCART:
				return self::mint_application_password();

			default:
				return new WP_Error( 'unknown_platform', __( 'Unknown storefront platform.', 'bridalop' ) );
		}
	}

	/**
	 * A WooCommerce REST consumer key/secret, written the same way Woo's own
	 * settings screen writes one.
	 *
	 * Woo stores a *hash* of the consumer key and only ever shows the plaintext
	 * once, at creation — exactly like we do with the plugin token. So this is
	 * the only moment the value exists, and it goes straight into the exchange.
	 *
	 * @return array<string, string>|WP_Error
	 */
	private static function mint_woo_key() {
		global $wpdb;

		if ( ! class_exists( 'WooCommerce' ) ) {
			return new WP_Error( 'woo_missing', __( 'WooCommerce is not active on this site.', 'bridalop' ) );
		}

		$consumer_key    = 'ck_' . bin2hex( random_bytes( 20 ) );
		$consumer_secret = 'cs_' . bin2hex( random_bytes( 20 ) );

		// Direct insert on purpose. WooCommerce has no API for creating an API
		// key — its own settings screen writes this table the same way — and
		// this is the whole point of the plugin: minting the credentials so a
		// boutique never has to generate and paste them by hand. One-off write
		// at connect time, so there is nothing to cache.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- No WooCommerce API exists for creating an API key.
		$inserted = $wpdb->insert(
			$wpdb->prefix . 'woocommerce_api_keys',
			array(
				'user_id'         => get_current_user_id(),
				'description'     => 'BridalOp',
				'permissions'     => 'read_write',
				'consumer_key'    => wc_api_hash( $consumer_key ),
				'consumer_secret' => $consumer_secret,
				'truncated_key'   => substr( $consumer_key, -7 ),
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s' )
		);

		if ( ! $inserted ) {
			return new WP_Error( 'key_failed', __( 'Could not create WooCommerce API credentials.', 'bridalop' ) );
		}

		update_option( 'bridalop_woo_key_id', (int) $wpdb->insert_id, false );

		return array(
			'consumer_key'    => $consumer_key,
			'consumer_secret' => $consumer_secret,
		);
	}

	/**
	 * A scoped WordPress Application Password, which is how FluentCart's REST
	 * API authenticates.
	 *
	 * @return array<string, string>|WP_Error
	 */
	private static function mint_application_password() {
		if ( ! class_exists( 'WP_Application_Passwords' ) ) {
			return new WP_Error( 'app_passwords_missing', __( 'Application Passwords are not available on this site.', 'bridalop' ) );
		}

		$user = wp_get_current_user();

		$created = WP_Application_Passwords::create_new_application_password(
			$user->ID,
			array( 'name' => 'BridalOp' )
		);

		if ( is_wp_error( $created ) ) {
			return $created;
		}

		list( $password, $item ) = $created;

		update_option( 'bridalop_app_password_uuid', $item['uuid'], false );

		return array(
			'username'     => $user->user_login,
			'app_password' => $password,
		);
	}

	/**
	 * Revoke whatever we minted. Called on disconnect so a removed connection
	 * doesn't leave a live credential lying around in her site.
	 */
	public static function revoke() {
		global $wpdb;

		$key_id = (int) get_option( 'bridalop_woo_key_id' );

		if ( $key_id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- No WooCommerce API exists for deleting an API key; one-off revoke, nothing to cache.
			$wpdb->delete( $wpdb->prefix . 'woocommerce_api_keys', array( 'key_id' => $key_id ), array( '%d' ) );
			delete_option( 'bridalop_woo_key_id' );
		}

		$uuid = get_option( 'bridalop_app_password_uuid' );
		if ( $uuid && class_exists( 'WP_Application_Passwords' ) ) {
			WP_Application_Passwords::delete_application_password( get_current_user_id(), $uuid );
			delete_option( 'bridalop_app_password_uuid' );
		}
	}
}
