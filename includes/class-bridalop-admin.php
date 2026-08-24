<?php
/**
 * The admin screen — a mount point and nothing more. Everything visible is Vue.
 *
 * @package BridalOp
 */

defined( 'ABSPATH' ) || exit;

class BridalOp_Admin {

	const SLUG = 'bridalop';

	public function hooks() {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'menu_icon_styles' ) );
	}

	/**
	 * Brighten the menu mark on hover and when the page is current, matching
	 * how dashicons behave. Data-URI icons get no such treatment for free.
	 *
	 * Enqueued rather than echoed into admin_head, and attached to a handle of
	 * our own registered with no source — the standard way to ship a few lines
	 * of CSS that have no file behind them. This one runs on every admin page
	 * because the menu is on every admin page.
	 */
	public function menu_icon_styles() {
		$handle = 'bridalop-menu-icon';

		wp_register_style( $handle, false, array(), BRIDALOP_VERSION );
		wp_enqueue_style( $handle );

		$slug = esc_attr( self::SLUG );

		wp_add_inline_style(
			$handle,
			"#adminmenu .toplevel_page_{$slug} .wp-menu-image img { opacity: .6; padding-top: 7px; }
			#adminmenu .toplevel_page_{$slug}:hover .wp-menu-image img,
			#adminmenu .toplevel_page_{$slug}.current .wp-menu-image img,
			#adminmenu .toplevel_page_{$slug}.wp-has-current-submenu .wp-menu-image img { opacity: 1; }"
		);
	}

	public function menu() {
		add_menu_page(
			__( 'BridalOp', 'bridalop' ),
			__( 'BridalOp', 'bridalop' ),
			'manage_options',
			self::SLUG,
			array( $this, 'render' ),
			$this->menu_icon(),
			56
		);
	}

	/**
	 * The BridalOp mark, base64'd for the admin menu.
	 *
	 * It ships pre-coloured #a7aaad rather than black: WordPress does not
	 * recolour data-URI menu icons, and the admin menu background is nearly
	 * black, so a black mark would be invisible. Hover and current states are
	 * brightened in CSS below.
	 *
	 * @return string
	 */
	private function menu_icon() {
		$path = BRIDALOP_PATH . 'assets/img/mark-mono.svg';

		if ( ! file_exists( $path ) ) {
			return 'dashicons-store';
		}

		return 'data:image/svg+xml;base64,' . base64_encode( file_get_contents( $path ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	public function render() {
		echo '<div id="bridalop-app"></div>';
	}

	/**
	 * WordPress lets every installed plugin dump notice markup at the top of
	 * any admin page, which is most of why wp-admin feels chaotic. Ours is a
	 * full-canvas app, so they get hidden here — the same thing FluentCart and
	 * FluentCRM do on their own screens.
	 */
	private function notice_suppression_css() {
		return '#wpcontent { padding-left: 0; }
			.wrap > h1, .notice, .update-nag, .updated, .error, .is-dismissible { display: none !important; }
			#wpfooter { display: none; }
			html.wp-toolbar { padding-top: 32px; }';
	}

	public function assets( $hook ) {
		if ( ! $this->is_our_screen() ) {
			return;
		}

		$asset_path = BRIDALOP_PATH . 'assets/build/admin.js';

		if ( ! file_exists( $asset_path ) ) {
			return;
		}

		wp_enqueue_script(
			'bridalop-admin',
			BRIDALOP_URL . 'assets/build/admin.js',
			array(),
			BRIDALOP_VERSION,
			true
		);

		wp_enqueue_style(
			'bridalop-admin',
			BRIDALOP_URL . 'assets/build/admin.css',
			array(),
			BRIDALOP_VERSION
		);

		// Rides our own stylesheet rather than being echoed into admin_head,
		// and so is scoped to this screen for free.
		wp_add_inline_style( 'bridalop-admin', $this->notice_suppression_css() );

		// The REST nonce is what authenticates the Vue app to our own routes.
		// Note there is no BridalOp token here, deliberately — see BridalOp_Rest.
		wp_localize_script(
			'bridalop-admin',
			'bridalopAdmin',
			array(
				'restUrl'      => esc_url_raw( rest_url( BridalOp_Rest::NAMESPACE ) ),
				'nonce'        => wp_create_nonce( 'wp_rest' ),
				'adminPost'    => esc_url_raw( admin_url( 'admin-post.php' ) ),
				'connectNonce' => wp_create_nonce( BridalOp_Connect::NONCE_ACTION ),
				'logoUrl'      => esc_url_raw( BRIDALOP_URL . 'assets/img/logo.png' ),
				'notice'       => $this->flash(),
			)
		);
	}

	/**
	 * One-shot message from the handshake redirect.
	 *
	 * @return array<string, string>|null
	 */
	private function flash() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['bridalop_connected'] ) ) {
			return array( 'type' => 'success', 'text' => __( 'Your store is connected to BridalOp.', 'bridalop' ) );
		}

		if ( isset( $_GET['bridalop_disconnected'] ) ) {
			return array( 'type' => 'info', 'text' => __( 'Your store has been disconnected.', 'bridalop' ) );
		}

		if ( isset( $_GET['bridalop_error'] ) ) {
			return array(
				'type' => 'error',
				'text' => sanitize_text_field( wp_unslash( $_GET['bridalop_error'] ) ),
			);
		}
		// phpcs:enable

		return null;
	}

	private function is_our_screen() {
		$screen = get_current_screen();

		return $screen && false !== strpos( $screen->id, self::SLUG );
	}
}
