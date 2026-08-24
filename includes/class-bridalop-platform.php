<?php
/**
 * Which storefront this site is running.
 *
 * @package BridalOp
 */

defined( 'ABSPATH' ) || exit;

class BridalOp_Platform {

	const WOO        = 'woo';
	const FLUENTCART = 'fluentcart';

	/**
	 * Storefronts this site can actually connect today.
	 *
	 * FluentCart support is built on both sides but has never run against a real
	 * FluentCart install, so it stays behind a flag rather than being offered to
	 * boutiques. Add this to wp-config.php on a test site to switch it on:
	 *
	 *     define( 'BRIDALOP_ENABLE_FLUENTCART', true );
	 *
	 * The flag exists so it can be proven before it is promised. Shipping it
	 * untested is what put a FluentCart option in front of people once already,
	 * where choosing it sent them to BridalOp and bounced them back.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function available() {
		$out = array();

		if ( class_exists( 'WooCommerce' ) ) {
			$out[] = array(
				'key'   => self::WOO,
				'name'  => 'WooCommerce',
				'ready' => true,
			);
		}

		if ( self::fluentcart_active() && defined( 'BRIDALOP_ENABLE_FLUENTCART' ) && BRIDALOP_ENABLE_FLUENTCART ) {
			$out[] = array(
				'key'   => self::FLUENTCART,
				'name'  => 'FluentCart',
				'ready' => true,
			);
		}

		return $out;
	}

	/**
	 * Installed here, but not connectable yet.
	 *
	 * Worth telling her about rather than staying silent: someone running
	 * FluentCart who installed this plugin did so on purpose, and "we can see
	 * it, support is coming" is a better answer than an empty screen.
	 *
	 * @return array<int, string>
	 */
	public static function pending() {
		$out = array();

		if ( self::fluentcart_active() && ! self::is_available( self::FLUENTCART ) ) {
			$out[] = 'FluentCart';
		}

		return $out;
	}

	public static function fluentcart_active() {
		return defined( 'FLUENTCART_VERSION' ) || class_exists( '\FluentCart\App\Application' );
	}

	/**
	 * What to preselect in the UI.
	 *
	 * Deliberately returns null when both are installed. Picking one for her
	 * would mean two storefronts drawing down a single pool of stock, and the
	 * first she'd know about it is a double-sold gown — so she chooses.
	 *
	 * @return string|null
	 */
	public static function suggested() {
		$available = self::available();

		return 1 === count( $available ) ? $available[0]['key'] : null;
	}

	public static function is_available( $key ) {
		foreach ( self::available() as $platform ) {
			if ( $platform['key'] === $key ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Accounting connectors already running on this site.
	 *
	 * If one of these is sending sales to QuickBooks and BridalOp is told to do
	 * the same, every online sale is recorded twice. Reporting what we can see
	 * lets BridalOp warn her at the moment she chooses, instead of the mistake
	 * surfacing months later in her books.
	 *
	 * Matched on plugin slugs rather than exact names — these connectors rename
	 * themselves between versions, and a missed match here only costs a warning.
	 *
	 * @return array<int, string> Human-readable plugin names.
	 */
	public static function accounting_connectors() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$needles = array( 'quickbook', 'qbo', 'myworks', 'xero', 'bookkeep' );
		$found   = array();

		foreach ( get_option( 'active_plugins', array() ) as $path ) {
			$haystack = strtolower( $path );

			foreach ( $needles as $needle ) {
				if ( false === strpos( $haystack, $needle ) ) {
					continue;
				}

				$data    = get_plugin_data( WP_PLUGIN_DIR . '/' . $path, false, false );
				$found[] = ! empty( $data['Name'] ) ? $data['Name'] : $path;
				break;
			}
		}

		return array_values( array_unique( $found ) );
	}

	public static function label( $key ) {
		$labels = array(
			self::WOO        => 'WooCommerce',
			self::FLUENTCART => 'FluentCart',
		);

		return isset( $labels[ $key ] ) ? $labels[ $key ] : $key;
	}
}
