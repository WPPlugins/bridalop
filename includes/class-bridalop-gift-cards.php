<?php
/**
 * BridalOp gift cards at the WooCommerce checkout.
 *
 * A gift card is a way of paying, not a discount. So it comes off after tax,
 * the tax stays what it was, and BridalOp records the sale at its full price
 * with the gift card as one of its payments.
 *
 * BridalOp keeps the only balance. This site asks what a card has left, holds
 * the amount while the customer pays the rest, and tells BridalOp when the
 * order is paid. Nothing here can create or change a balance.
 *
 * @package BridalOp
 */

defined( 'ABSPATH' ) || exit;

class BridalOp_Gift_Cards {

	/** Cards this shopper has applied. */
	const SESSION = 'bridalop_gift_cards';

	/** What each one takes off the cart as it stands. */
	const SESSION_APPLIED = 'bridalop_gift_cards_applied';

	/** The order this shopper's cards are being held for. */
	const SESSION_ORDER = 'bridalop_gift_card_order';

	/** On the order. BridalOp reads this too, when it recovers a missed order. */
	const META = '_bridalop_gift_cards';

	/** Whether the shop takes gift cards here. Set in BridalOp, learned by the heartbeat. */
	const OPT_ENABLED = 'bridalop_gift_cards';

	const MAX_CARDS = 5;

	/** Wrong codes allowed from one address before a 15 minute wait. */
	const MAX_WRONG = 10;

	public function hooks() {
		// The cart, for both kinds of checkout. Late, so anything else that
		// changes the total has already done it.
		add_filter( 'woocommerce_calculated_total', array( $this, 'take_off_cart' ), 9999, 1 );
		add_action( 'woocommerce_cart_emptied', array( $this, 'clear_session' ) );

		// Classic checkout.
		add_action( 'woocommerce_review_order_before_payment', array( $this, 'render_box' ) );
		add_action( 'woocommerce_review_order_before_order_total', array( $this, 'render_rows' ) );
		add_action( 'woocommerce_cart_totals_before_order_total', array( $this, 'render_rows' ) );
		add_action( 'wc_ajax_bridalop_gift_card', array( $this, 'ajax' ) );
		add_action( 'woocommerce_checkout_create_order', array( $this, 'put_cart_cards_on_order' ), 9999, 1 );
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'hold_classic' ), 1, 3 );
		add_action( 'woocommerce_before_pay_action', array( $this, 'hold_order_pay' ) );

		// Block checkout.
		if ( did_action( 'woocommerce_blocks_loaded' ) ) {
			$this->register_store_api();
		} else {
			add_action( 'woocommerce_blocks_loaded', array( $this, 'register_store_api' ) );
		}
		add_action( 'woocommerce_blocks_enqueue_cart_block_scripts_after', array( $this, 'enqueue_blocks' ) );
		add_action( 'woocommerce_blocks_enqueue_checkout_block_scripts_after', array( $this, 'enqueue_blocks' ) );
		add_action( 'woocommerce_store_api_checkout_update_order_meta', array( $this, 'put_session_cards_on_order' ), 9999, 1 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'hold_blocks' ), 1, 1 );

		// The order afterward.
		add_action( 'woocommerce_order_after_calculate_totals', array( $this, 'take_off_order' ), 9999, 2 );
		add_action( 'woocommerce_order_status_changed', array( $this, 'on_status_change' ), 5, 4 );
		add_filter( 'woocommerce_get_order_item_totals', array( $this, 'order_total_rows' ), 10, 2 );
		add_action( 'woocommerce_admin_order_totals_after_tax', array( $this, 'admin_total_rows' ) );
	}

	/**
	 * Does this shop take gift cards here?
	 *
	 * @return bool
	 */
	public static function offered() {
		return BridalOp_Connection::is_connected()
			&& BridalOp_Platform::WOO === BridalOp_Connection::get( 'platform' )
			&& 'yes' === get_option( self::OPT_ENABLED );
	}

	/**
	 * Remember what BridalOp said when we last checked in.
	 *
	 * @param mixed $enabled Whether gift cards are on.
	 */
	public static function remember( $enabled ) {
		update_option( self::OPT_ENABLED, $enabled ? 'yes' : 'no', true );
	}

	/* ---------------------------------------------------------------------
	 * The cart
	 * ------------------------------------------------------------------- */

	/**
	 * @param float|string $total Cart total, tax and shipping included.
	 * @return float|string
	 */
	public function take_off_cart( $total ) {
		if ( ! self::session() ) {
			return $total;
		}

		$cents   = self::cents( $total );
		$applied = self::share_out( $cents );

		self::session()->set( self::SESSION_APPLIED, $applied );

		return $applied ? ( $cents - self::sum( $applied ) ) / 100 : $total;
	}

	/**
	 * Spread a total over the shopper's cards, first applied first.
	 *
	 * @param int $cents Amount to cover.
	 * @return array<int, array<string, mixed>>
	 */
	private static function share_out( $cents ) {
		$applied = array();

		foreach ( self::cards() as $card ) {
			$take = min( (int) $card['available_cents'], $cents );

			if ( $take < 1 ) {
				continue;
			}

			$cents    -= $take;
			$applied[] = array(
				'code'         => $card['code'],
				'last_four'    => $card['last_four'],
				'amount_cents' => $take,
			);
		}

		return $applied;
	}

	/**
	 * @param string $typed Code as the shopper typed it.
	 * @return true|WP_Error
	 */
	private static function apply( $typed ) {
		$code = trim( sanitize_text_field( $typed ) );

		if ( '' === self::bare( $code ) || strlen( $code ) > 40 ) {
			return new WP_Error( 'bridalop_gift_card', __( 'Enter your gift card code.', 'bridalop' ) );
		}

		if ( ! self::offered() || ! self::session() ) {
			return new WP_Error( 'bridalop_gift_card', __( 'Gift cards are not available right now.', 'bridalop' ) );
		}

		$cards = self::cards();

		foreach ( $cards as $card ) {
			if ( self::bare( $card['code'] ) === self::bare( $code ) ) {
				return new WP_Error( 'bridalop_gift_card', __( 'That gift card is already applied.', 'bridalop' ) );
			}
		}

		if ( count( $cards ) >= self::MAX_CARDS ) {
			return new WP_Error( 'bridalop_gift_card', __( 'You have reached the most gift cards one order can take.', 'bridalop' ) );
		}

		$wrong_key = 'bridalop_gc_' . md5( WC_Geolocation::get_ip_address() );
		$wrong     = (int) get_transient( $wrong_key );

		if ( $wrong >= self::MAX_WRONG ) {
			return new WP_Error( 'bridalop_gift_card', __( 'Too many tries. Please wait 15 minutes and try again.', 'bridalop' ) );
		}

		// An earlier try at paying may still be holding this very card.
		self::release_session_order();

		$answer = self::ask( 'check', array( 'code' => $code ) );

		if ( is_wp_error( $answer ) ) {
			return $answer;
		}

		if ( empty( $answer['ok'] ) ) {
			set_transient( $wrong_key, $wrong + 1, 15 * MINUTE_IN_SECONDS );

			return new WP_Error( 'bridalop_gift_card', self::message( $answer ) );
		}

		$cards[] = array(
			'id'              => substr( wp_hash( self::bare( $code ) ), 0, 12 ),
			'code'            => $code,
			'last_four'       => sanitize_text_field( (string) $answer['last_four'] ),
			'available_cents' => (int) $answer['available_cents'],
		);

		self::session()->set( self::SESSION, $cards );

		return true;
	}

	/**
	 * @param string $id Card id, as given to the browser.
	 */
	private static function remove( $id ) {
		if ( ! self::session() ) {
			return;
		}

		self::release_session_order();
		self::session()->set(
			self::SESSION,
			array_values(
				array_filter(
					self::cards(),
					static function ( $card ) use ( $id ) {
						return $card['id'] !== $id;
					}
				)
			)
		);
	}

	public function clear_session() {
		if ( self::session() ) {
			self::session()->set( self::SESSION, null );
			self::session()->set( self::SESSION_APPLIED, null );
			self::session()->set( self::SESSION_ORDER, null );
		}
	}

	/* ---------------------------------------------------------------------
	 * Classic checkout
	 * ------------------------------------------------------------------- */

	public function render_box() {
		if ( ! self::offered() ) {
			return;
		}

		$this->enqueue_classic();

		// Block themes style buttons through a class of their own.
		$button_class = function_exists( 'wc_wp_theme_get_element_class_name' ) ? (string) wc_wp_theme_get_element_class_name( 'button' ) : '';
		?>
		<div class="bridalop-gift-card">
			<label for="bridalop-gift-card-code"><?php esc_html_e( 'Gift card', 'bridalop' ); ?></label>
			<div class="bridalop-gift-card__row">
				<input type="text" class="input-text" id="bridalop-gift-card-code" autocomplete="off" autocapitalize="characters" spellcheck="false" placeholder="<?php esc_attr_e( 'Gift card code', 'bridalop' ); ?>" aria-describedby="bridalop-gift-card-message" />
				<button type="button" class="<?php echo esc_attr( trim( 'button ' . $button_class ) ); ?>" data-bridalop-apply><?php esc_html_e( 'Apply', 'bridalop' ); ?></button>
			</div>
			<p class="bridalop-gift-card__message" id="bridalop-gift-card-message" role="alert"></p>
		</div>
		<?php
	}

	/** One row per card, above the order total. */
	public function render_rows() {
		foreach ( self::shown() as $card ) {
			$label = self::label( $card['last_four'] );
			?>
			<tr class="bridalop-gift-card-row">
				<th><?php echo esc_html( $label ); ?></th>
				<td data-title="<?php echo esc_attr( $label ); ?>">
					<?php echo wp_kses_post( '-' . wc_price( $card['amount_cents'] / 100 ) ); ?>
					<button type="button" class="bridalop-gift-card__remove" data-bridalop-remove="<?php echo esc_attr( $card['id'] ); ?>" aria-label="<?php echo esc_attr( self::remove_label( $card['last_four'] ) ); ?>"><?php esc_html_e( 'Remove', 'bridalop' ); ?></button>
				</td>
			</tr>
			<?php
		}

		if ( self::shown() && ! wp_doing_ajax() ) {
			$this->enqueue_classic();
		}
	}

	private function enqueue_classic() {
		wp_enqueue_style( 'bridalop-gift-cards', BRIDALOP_URL . 'assets/gift-cards/style.css', array(), BRIDALOP_VERSION );
		wp_enqueue_script( 'bridalop-gift-cards', BRIDALOP_URL . 'assets/gift-cards/checkout.js', array( 'jquery' ), BRIDALOP_VERSION, true );
		wp_localize_script(
			'bridalop-gift-cards',
			'bridalopGiftCards',
			array(
				'url'      => WC_AJAX::get_endpoint( 'bridalop_gift_card' ),
				'security' => wp_create_nonce( 'bridalop-gift-card' ),
				'failed'   => __( "We couldn't check that gift card just now. Please try again.", 'bridalop' ),
			)
		);
	}

	public function ajax() {
		if ( ! check_ajax_referer( 'bridalop-gift-card', 'security', false ) ) {
			wp_send_json_error( array( 'message' => __( 'This page is out of date. Refresh it and try again.', 'bridalop' ) ) );
		}

		if ( isset( $_POST['remove'] ) ) {
			self::remove( sanitize_text_field( wp_unslash( $_POST['remove'] ) ) );
			wp_send_json_success();
		}

		$result = self::apply( isset( $_POST['code'] ) ? sanitize_text_field( wp_unslash( $_POST['code'] ) ) : '' );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success();
	}

	/**
	 * Classic checkout copies the cart's total, which the cards are already
	 * off. All that's left is to write down which cards they were.
	 *
	 * @param WC_Order $order Order being created.
	 */
	public function put_cart_cards_on_order( $order ) {
		$applied = self::session() ? self::session()->get( self::SESSION_APPLIED ) : null;

		if ( self::cards() && $applied ) {
			$order->update_meta_data( self::META, $applied );
		} else {
			$order->delete_meta_data( self::META );
		}
	}

	/**
	 * @param int      $order_id Order id.
	 * @param array    $data     Posted checkout data.
	 * @param WC_Order $order    Order.
	 * @throws Exception When a card can't be held. WooCommerce shows it as the checkout error.
	 */
	public function hold_classic( $order_id, $data, $order ) {
		$held = $this->hold_for_checkout( $order );

		if ( is_wp_error( $held ) ) {
			WC()->session->set( 'refresh_totals', true );

			throw new Exception( esc_html( $held->get_error_message() ) );
		}
	}

	/**
	 * Paying later, from the "pay for this order" page.
	 *
	 * @param WC_Order $order Order.
	 */
	public function hold_order_pay( $order ) {
		$held = self::hold( $order );

		if ( ! is_wp_error( $held ) ) {
			return;
		}

		// There is no gift card box on this page, so "apply it again" is no
		// help. Only the shop can change the order now.
		wc_add_notice(
			'bridalop_gift_card_short' === $held->get_error_code()
				? __( 'The gift card on this order no longer has enough on it. Please contact the store to finish paying.', 'bridalop' )
				: $held->get_error_message(),
			'error'
		);
	}

	/* ---------------------------------------------------------------------
	 * Block checkout
	 * ------------------------------------------------------------------- */

	public function register_store_api() {
		if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) || ! function_exists( 'woocommerce_store_api_register_update_callback' ) ) {
			return;
		}

		woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'        => 'cart',
				'namespace'       => 'bridalop',
				'data_callback'   => array( $this, 'store_api_data' ),
				'schema_callback' => static function () {
					return array(
						'offered' => array(
							'description' => 'Whether this store takes BridalOp gift cards.',
							'type'        => 'boolean',
							'readonly'    => true,
						),
						'cards'   => array(
							'description' => 'Gift cards applied to the cart.',
							'type'        => 'array',
							'readonly'    => true,
						),
					);
				},
				'schema_type'     => ARRAY_A,
			)
		);

		woocommerce_store_api_register_update_callback(
			array(
				'namespace' => 'bridalop',
				'callback'  => array( $this, 'store_api_update' ),
			)
		);
	}

	/**
	 * The codes stay here. The browser gets the last four and an id.
	 *
	 * @return array<string, mixed>
	 */
	public function store_api_data() {
		return array(
			'offered' => self::offered(),
			'cards'   => array_map(
				static function ( $card ) {
					return array(
						'id'          => $card['id'],
						'label'       => self::label( $card['last_four'] ),
						'removeLabel' => self::remove_label( $card['last_four'] ),
						'amount'      => '-' . html_entity_decode( wp_strip_all_tags( wc_price( $card['amount_cents'] / 100 ) ), ENT_QUOTES, 'UTF-8' ),
					);
				},
				self::shown()
			),
		);
	}

	/**
	 * @param array<string, mixed> $data Posted by the checkout.
	 * @throws \Automattic\WooCommerce\StoreApi\Exceptions\RouteException When a code is refused.
	 */
	public function store_api_update( $data ) {
		$data = is_array( $data ) ? $data : array();

		if ( ! empty( $data['remove'] ) ) {
			self::remove( sanitize_text_field( (string) $data['remove'] ) );

			return;
		}

		// Nothing to do but recalculate, which WooCommerce does after this.
		if ( ! isset( $data['code'] ) ) {
			return;
		}

		$result = self::apply( (string) $data['code'] );

		if ( is_wp_error( $result ) ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'bridalop_gift_card', esc_html( $result->get_error_message() ), 400 );
		}
	}

	public function enqueue_blocks() {
		if ( ! self::offered() ) {
			return;
		}

		wp_enqueue_style( 'bridalop-gift-cards', BRIDALOP_URL . 'assets/gift-cards/style.css', array(), BRIDALOP_VERSION );
		wp_enqueue_script(
			'bridalop-gift-cards-blocks',
			BRIDALOP_URL . 'assets/gift-cards/blocks.js',
			array( 'wc-blocks-checkout', 'wc-blocks-data-store', 'wp-data', 'wp-element', 'wp-html-entities', 'wp-i18n', 'wp-plugins' ),
			BRIDALOP_VERSION,
			true
		);
		wp_set_script_translations( 'bridalop-gift-cards-blocks', 'bridalop' );
	}

	/**
	 * Block checkout works the order's total out again from its lines, so the
	 * cards have to come off the order itself. They are shared out over that
	 * total rather than the cart's, so the two can't end up a cent apart.
	 *
	 * This runs before WooCommerce decides whether a payment method is
	 * needed, which is what lets a gift card pay for a whole order.
	 *
	 * @param WC_Order $order Order.
	 */
	public function put_session_cards_on_order( $order ) {
		$had = self::on_order( $order );

		if ( ! $had && ! self::cards() ) {
			return;
		}

		$order->delete_meta_data( self::META );
		$order->calculate_totals();

		$cents   = self::cents( $order->get_total() );
		$applied = self::share_out( $cents );

		if ( $applied ) {
			$order->update_meta_data( self::META, $applied );
			$order->set_total( ( $cents - self::sum( $applied ) ) / 100 );
		}

		$order->save();
	}

	/**
	 * @param WC_Order $order Order.
	 * @throws \Automattic\WooCommerce\StoreApi\Exceptions\RouteException When a card can't be held.
	 */
	public function hold_blocks( $order ) {
		$held = $this->hold_for_checkout( $order );

		if ( is_wp_error( $held ) ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'bridalop_gift_card', esc_html( $held->get_error_message() ), 400 );
		}
	}

	/* ---------------------------------------------------------------------
	 * Holding the money
	 * ------------------------------------------------------------------- */

	/**
	 * The last step before the customer is charged. A card that can't be held
	 * stops the checkout: the rest has been worked out as if it will pay.
	 *
	 * @param WC_Order $order Order.
	 * @return true|WP_Error
	 */
	private function hold_for_checkout( $order ) {
		// An earlier try, with this order or another one. Without this, a
		// shopper who changed her cart would be refused by her own hold.
		self::release_session_order();

		if ( ! self::on_order( $order ) ) {
			return true;
		}

		if ( self::session() ) {
			self::session()->set( self::SESSION_ORDER, $order->get_id() );
		}

		return self::hold( $order );
	}

	/**
	 * @param WC_Order $order            Order.
	 * @param bool     $awaiting_payment Paying by check or bank transfer, which takes days.
	 * @return true|WP_Error
	 */
	private static function hold( $order, $awaiting_payment = false ) {
		foreach ( self::on_order( $order ) as $card ) {
			$answer = self::ask(
				'hold',
				array(
					'external_id'      => (string) $order->get_id(),
					'code'             => $card['code'],
					'amount_cents'     => (int) $card['amount_cents'],
					'awaiting_payment' => $awaiting_payment,
				)
			);

			if ( ! is_wp_error( $answer ) && ! empty( $answer['ok'] ) ) {
				continue;
			}

			self::release( $order->get_id() );

			if ( is_wp_error( $answer ) ) {
				return $answer;
			}

			// Its balance has changed since it was applied. Take it off, so
			// the total she sees next is one she can pay.
			self::remove( substr( wp_hash( self::bare( $card['code'] ) ), 0, 12 ) );

			return new WP_Error( 'bridalop_gift_card_short', self::message( $answer ) );
		}

		return true;
	}

	private static function release_session_order() {
		$order_id = self::session() ? (int) self::session()->get( self::SESSION_ORDER ) : 0;

		if ( $order_id ) {
			self::release( $order_id );
			self::session()->set( self::SESSION_ORDER, null );
		}
	}

	/**
	 * If this doesn't get through, the hold runs out by itself.
	 *
	 * @param int $order_id Order id.
	 */
	private static function release( $order_id ) {
		self::ask( 'release', array( 'external_id' => (string) $order_id ) );
	}

	/* ---------------------------------------------------------------------
	 * The order afterward
	 * ------------------------------------------------------------------- */

	/**
	 * Keeps the gift cards off when an order's total is worked out again, such
	 * as "Recalculate" on the order screen.
	 *
	 * @param bool              $and_taxes Whether taxes were recalculated.
	 * @param WC_Abstract_Order $order     Order.
	 */
	public function take_off_order( $and_taxes, $order ) {
		$sum = self::sum( self::on_order( $order ) );

		if ( $sum > 0 ) {
			$order->set_total( max( 0, self::cents( $order->get_total() ) - $sum ) / 100 );
		}
	}

	/**
	 * @param int      $order_id Order id.
	 * @param string   $from     Previous status.
	 * @param string   $to       New status.
	 * @param WC_Order $order    Order.
	 */
	public function on_status_change( $order_id, $from, $to, $order ) {
		if ( ! self::on_order( $order ) || in_array( $from, BridalOp_Orders::PAID_STATUSES, true ) ) {
			return;
		}

		if ( 'on-hold' === $to ) {
			self::hold( $order, true );
		}

		// Never paid, so nothing was spent.
		if ( in_array( $to, array( 'failed', 'cancelled' ), true ) ) {
			self::release( $order_id );
		}
	}

	/**
	 * Order received page, emails and the customer's account.
	 *
	 * @param array<string, array<string, string>> $rows  Total rows.
	 * @param WC_Order                              $order Order.
	 * @return array<string, array<string, string>>
	 */
	public function order_total_rows( $rows, $order ) {
		$cards = self::on_order( $order );

		if ( ! $cards ) {
			return $rows;
		}

		$ours = array();

		foreach ( $cards as $i => $card ) {
			$ours[ 'bridalop_gift_card_' . $i ] = array(
				'type'  => 'bridalop_gift_card',
				'label' => self::label( $card['last_four'] ) . ':',
				'value' => '-' . wc_price( $card['amount_cents'] / 100, array( 'currency' => $order->get_currency() ) ),
			);
		}

		$at = array_search( 'order_total', array_keys( $rows ), true );
		$at = false === $at ? count( $rows ) : $at;

		return array_slice( $rows, 0, $at, true ) + $ours + array_slice( $rows, $at, null, true );
	}

	/**
	 * @param int $order_id Order id.
	 */
	public function admin_total_rows( $order_id ) {
		$order = wc_get_order( $order_id );

		if ( ! $order ) {
			return;
		}

		foreach ( self::on_order( $order ) as $card ) {
			?>
			<tr>
				<td class="label"><?php echo esc_html( self::label( $card['last_four'] ) ); ?>:</td>
				<td width="1%"></td>
				<td class="total">-<?php echo wp_kses_post( wc_price( $card['amount_cents'] / 100, array( 'currency' => $order->get_currency() ) ) ); ?></td>
			</tr>
			<?php
		}
	}

	/**
	 * The cards that paid for part of an order.
	 *
	 * @param WC_Abstract_Order $order Order.
	 * @return array<int, array<string, mixed>>
	 */
	public static function on_order( $order ) {
		$cards = $order ? $order->get_meta( self::META ) : null;

		return is_array( $cards ) ? $cards : array();
	}

	/**
	 * @param array<int, array<string, mixed>> $cards Cards with amounts.
	 * @return int Cents.
	 */
	public static function sum( $cards ) {
		return (int) array_sum( array_column( $cards, 'amount_cents' ) );
	}

	/**
	 * BridalOp has the order, so the whole codes have no more use here. Anyone
	 * who can read one can spend what's left on the card.
	 *
	 * @param int $order_id Order id.
	 */
	public static function forget_codes( $order_id ) {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
		$cards = self::on_order( $order );

		if ( ! $cards ) {
			return;
		}

		foreach ( $cards as $i => $card ) {
			$cards[ $i ]['code'] = '****' . $card['last_four'];
		}

		$order->update_meta_data( self::META, $cards );
		$order->save();
	}

	/* ---------------------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------------------- */

	/**
	 * @param string               $what check, hold or release.
	 * @param array<string, mixed> $body Request body.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function ask( $what, $body ) {
		$token  = BridalOp_Connection::token();
		$failed = new WP_Error( 'bridalop_gift_card', __( "We couldn't check your gift card just now. Please try again in a minute.", 'bridalop' ) );

		if ( ! $token ) {
			return $failed;
		}

		$response = wp_remote_post(
			trailingslashit( BRIDALOP_APP_URL ) . 'api/ecom/gift-cards/' . $what,
			array(
				'timeout' => 10,
				'headers' => array(
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'application/json',
					'Accept'        => 'application/json',
				),
				'body'    => wp_json_encode( $body ),
			)
		);

		$answer = is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response )
			? null
			: json_decode( wp_remote_retrieve_body( $response ), true );

		return is_array( $answer ) ? $answer : $failed;
	}

	/**
	 * @param array<string, mixed> $answer BridalOp's refusal.
	 * @return string
	 */
	private static function message( $answer ) {
		return ! empty( $answer['message'] )
			? sanitize_text_field( (string) $answer['message'] )
			: __( "That gift card can't be used.", 'bridalop' );
	}

	/** @return WC_Session|null */
	private static function session() {
		return function_exists( 'WC' ) && WC()->session ? WC()->session : null;
	}

	/** @return array<int, array<string, mixed>> */
	private static function cards() {
		$cards = self::session() && self::offered() ? self::session()->get( self::SESSION ) : null;

		return is_array( $cards ) ? $cards : array();
	}

	/**
	 * The applied cards with what each takes off, for showing in the cart. A
	 * card the total has no room for is shown at zero so it can be removed.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function shown() {
		$applied = self::session() ? self::session()->get( self::SESSION_APPLIED ) : null;
		$amounts = array_column( is_array( $applied ) ? $applied : array(), 'amount_cents', 'code' );

		return array_map(
			static function ( $card ) use ( $amounts ) {
				$card['amount_cents'] = isset( $amounts[ $card['code'] ] ) ? (int) $amounts[ $card['code'] ] : 0;

				return $card;
			},
			self::cards()
		);
	}

	private static function label( $last_four ) {
		/* translators: %s: last four characters of the gift card code. */
		return sprintf( __( 'Gift card ending %s', 'bridalop' ), $last_four );
	}

	private static function remove_label( $last_four ) {
		/* translators: %s: last four characters of the gift card code. */
		return sprintf( __( 'Remove gift card ending %s', 'bridalop' ), $last_four );
	}

	private static function bare( $code ) {
		return strtoupper( str_replace( array( '-', ' ' ), '', $code ) );
	}

	private static function cents( $amount ) {
		return (int) round( ( (float) $amount ) * 100 );
	}
}
