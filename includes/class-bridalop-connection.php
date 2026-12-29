<?php
/**
 * Stored connection state.
 *
 * The bearer token lives in its own option rather than in the general settings
 * blob, so it can be autoloaded=false and is easy to find and revoke. It is
 * never exposed to the browser — see BridalOp_Rest for why.
 *
 * @package BridalOp
 */

defined( 'ABSPATH' ) || exit;

class BridalOp_Connection {

	const OPT_TOKEN    = 'bridalop_token';
	const OPT_SETTINGS = 'bridalop_settings';

	public static function token() {
		$token = get_option( self::OPT_TOKEN );

		return is_string( $token ) && '' !== $token ? $token : null;
	}

	public static function is_connected() {
		return null !== self::token();
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function settings() {
		$settings = get_option( self::OPT_SETTINGS );

		return is_array( $settings ) ? $settings : array();
	}

	public static function get( $key, $default = null ) {
		$settings = self::settings();

		return array_key_exists( $key, $settings ) ? $settings[ $key ] : $default;
	}

	public static function save( array $patch ) {
		update_option( self::OPT_SETTINGS, array_merge( self::settings(), $patch ), false );
	}

	public static function store_token( $token ) {
		update_option( self::OPT_TOKEN, $token, false );
	}

	/**
	 * Forget the connection locally and revoke the credential we minted, so a
	 * disconnected site isn't left with a live key pointing at it.
	 */
	public static function forget() {
		BridalOp_Credentials::revoke();

		delete_option( self::OPT_TOKEN );
		delete_option( self::OPT_SETTINGS );
		delete_option( BridalOp_Gift_Cards::OPT_ENABLED );
	}

	/**
	 * Everything the admin screen needs to render, minus the token.
	 *
	 * @return array<string, mixed>
	 */
	public static function summary() {
		$settings = self::settings();

		return array(
			'connected'    => self::is_connected(),
			'tenant_name'  => isset( $settings['tenant_name'] ) ? $settings['tenant_name'] : null,
			'platform'     => isset( $settings['platform'] ) ? $settings['platform'] : null,
			'connected_at' => isset( $settings['connected_at'] ) ? $settings['connected_at'] : null,
			'site_url'     => isset( $settings['site_url'] ) ? $settings['site_url'] : null,
		);
	}
}
