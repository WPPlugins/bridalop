<?php
/**
 * Plugin Name:       BridalOp – Bridal Shop Inventory, Stock & Order Sync for WooCommerce & FluentCart
 * Plugin URI:        https://bridalop.com/integrations/woocommerce/
 * Description:       Sell your BridalOp inventory through WooCommerce or FluentCart, and keep stock in step with what's actually on your racks.
 * Version:           1.1.0
 * Requires at least: 6.4
 * Requires PHP:      8.0
 * Author:            BridalOp
 * Author URI:        https://bridalop.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       bridalop
 *
 * @package BridalOp
 */

defined( 'ABSPATH' ) || exit;

define( 'BRIDALOP_VERSION', '1.1.0' );
define( 'BRIDALOP_FILE', __FILE__ );
define( 'BRIDALOP_PATH', plugin_dir_path( __FILE__ ) );
define( 'BRIDALOP_URL', plugin_dir_url( __FILE__ ) );

/**
 * Where this site talks to. Overridable via wp-config for staging work:
 *   define( 'BRIDALOP_APP_URL', 'https://staging.example.com' );
 */
if ( ! defined( 'BRIDALOP_APP_URL' ) ) {
	define( 'BRIDALOP_APP_URL', 'https://app.bridalop.com' );
}

require_once BRIDALOP_PATH . 'includes/class-bridalop-platform.php';
require_once BRIDALOP_PATH . 'includes/class-bridalop-credentials.php';
require_once BRIDALOP_PATH . 'includes/class-bridalop-connection.php';
require_once BRIDALOP_PATH . 'includes/class-bridalop-connect.php';
require_once BRIDALOP_PATH . 'includes/class-bridalop-health.php';
require_once BRIDALOP_PATH . 'includes/class-bridalop-orders.php';
require_once BRIDALOP_PATH . 'includes/class-bridalop-gift-cards.php';
require_once BRIDALOP_PATH . 'includes/class-bridalop-heartbeat.php';
require_once BRIDALOP_PATH . 'includes/class-bridalop-rest.php';
require_once BRIDALOP_PATH . 'includes/class-bridalop-admin.php';

/**
 * Boot on plugins_loaded so WooCommerce and FluentCart have already declared
 * themselves — platform detection is worthless if we look too early.
 */
/**
 * Declare we work with WooCommerce's own order tables (HPOS).
 *
 * Not cosmetic. WooCommerce lists undeclared plugins as incompatible, and a
 * shop that has HPOS switched on is told to disable them — so without this,
 * BridalOp reads as the reason her store can't use WooCommerce's current
 * storage. It also has to be declared before Woo initialises, hence the hook.
 */
add_action( 'before_woocommerce_init', function () {
	if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
	}
} );

function bridalop_boot() {
	( new BridalOp_Connect() )->hooks();
	( new BridalOp_Health() )->hooks();
	( new BridalOp_Orders() )->hooks();
	( new BridalOp_Gift_Cards() )->hooks();
	( new BridalOp_Heartbeat() )->hooks();
	( new BridalOp_Rest() )->hooks();
	( new BridalOp_Admin() )->hooks();
}
add_action( 'plugins_loaded', 'bridalop_boot' );

/**
 * Disconnecting is deliberately not part of deactivation — a boutique
 * deactivating to troubleshoot shouldn't have to redo the whole handshake.
 * Full teardown lives in uninstall.php.
 */
register_deactivation_hook( __FILE__, function () {
	wp_clear_scheduled_hook( 'bridalop_sync_tick' );
} );

/**
 * Report in immediately on activation instead of up to an hour later.
 *
 * This matters more than it looks. When BridalOp decides a shop has gone quiet
 * it tells the boutique to reactivate the plugin — so the one moment she most
 * needs a fast check-in is the moment right after she follows that advice. The
 * hourly throttle lives in an option and survives deactivation, so without this
 * she would do exactly as instructed and watch the warning sit there anyway.
 */
register_activation_hook( __FILE__, function () {
	require_once BRIDALOP_PATH . 'includes/class-bridalop-heartbeat.php';
	BridalOp_Heartbeat::invalidate();
} );
