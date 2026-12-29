<?php
/**
 * Sends completed store orders to BridalOp.
 *
 * This is why the plugin exists rather than BridalOp subscribing to webhooks:
 * we're already running inside the site, next to the cart, so we hear about the
 * sale in-process. Nothing to deliver across the internet, nothing to lose in a
 * webhook queue, and one normalized shape regardless of which cart produced it.
 *
 * @package BridalOp
 */

defined( 'ABSPATH' ) || exit;

class BridalOp_Orders {

	/**
	 * Woo statuses that mean "the customer has paid and this is a real sale".
	 * Deliberately excludes pending and failed — sending those would create
	 * BridalOp orders for carts that never completed.
	 */
	const PAID_STATUSES = array( 'processing', 'completed' );

	public function hooks() {
		add_action( 'woocommerce_order_status_changed', array( $this, 'on_woo_status_change' ), 10, 4 );
		// One argument each, and it is always an array. See on_fluentcart_paid.
		add_action( 'fluent_cart/order_paid_done', array( $this, 'on_fluentcart_paid' ), 10, 1 );
		add_action( 'fluent_cart/order_status_changed', array( $this, 'on_fluentcart_status_change' ), 10, 1 );
		// What actually fires for cash and other offline payments.
		add_action( 'fluent_cart/order_placed_offline', array( $this, 'on_fluentcart_paid' ), 10, 1 );
		add_action( 'bridalop_send_order', array( $this, 'send' ), 10, 1 );
		add_action( 'bridalop_send_cancellation', array( $this, 'send_cancellation' ), 10, 1 );
		add_action( 'bridalop_send_pull', array( $this, 'send_pull' ), 10, 1 );

		// Refunds put the gown back on the racks. Without this a refunded
		// dress stays marked sold in BridalOp — off the floor, unsellable, and
		// nothing anywhere saying why.
		add_action( 'woocommerce_order_refunded', array( $this, 'on_woo_refund' ), 10, 2 );
		add_action( 'fluent_cart/order_refunded', array( $this, 'on_fluentcart_refund' ), 10, 1 );
	}

	/**
	 * @param int $order_id  Order id.
	 * @param int $refund_id Refund id.
	 */
	public function on_woo_refund( $order_id, $refund_id ) {
		// BridalOp's own refunds create a Woo refund, which fires this hook.
		// Sending it back would record the refund twice and restock a gown
		// that is already back on the racks.
		if ( $this->is_our_writeback( $order_id ) ) {
			return;
		}

		$order  = wc_get_order( $order_id );
		$refund = wc_get_order( $refund_id );

		if ( ! $order || ! $refund ) {
			return;
		}

		// Two different figures, and the difference is money.
		//
		// get_total_refunded() is the running total across every refund on the
		// order; get_amount() is this one refund. BridalOp records each refund
		// it is told about as its own line, so sending the running total banked
		// it again on every subsequent refund — $1,000 then $500 on a gown was
		// recorded as $2,500 returned instead of $1,500.
		//
		// The lines just below always described this refund alone, which is
		// what gave the mismatch away.
		$this_refund    = (float) $refund->get_amount();
		$refunded_total = (float) $order->get_total_refunded();

		// Fullness is the one thing that does want the running total — a
		// second partial refund can be what finally settles the order.
		$is_full = $refunded_total >= (float) $order->get_total();

		$lines = array();

		foreach ( $refund->get_items() as $item ) {
			$qty = abs( (int) $item->get_quantity() );

			if ( $qty < 1 ) {
				continue;
			}

			$lines[] = array(
				'external_product_id' => (string) $item->get_product_id(),
				'external_variant_id' => $item->get_variation_id() ? (string) $item->get_variation_id() : null,
				'quantity'            => $qty,
			);
		}

		$this->post_refund(
			array(
				'external_id'    => (string) $order_id,
				// The refund's own id, so BridalOp can tell a redelivered
				// webhook from a second genuine refund of the same amount.
				// The writeback guard above only covers refunds we caused;
				// this covers the same refund arriving twice, which is a
				// separate way to bank a customer's money twice over.
				//
				// Deliberately the bare Woo refund id, because that is exactly
				// what WooProvider::refundOrder hands back and BridalOp stores
				// — the two have to be the same string to match.
				'refund_id'      => (string) $refund_id,
				'refunded_cents' => $this->cents( $this_refund ),
				'is_full_refund' => $is_full,
				'lines'          => $lines,
			)
		);
	}

	/**
	 * @param array $data Hook payload.
	 */
	/**
	 * One array argument, like the other FluentCart events.
	 *
	 * @param array<string, mixed> $data Event payload: order, refunded_items,
	 *                                   new_refunded_items, refunded_amount,
	 *                                   manage_stock, transaction, customer,
	 *                                   type.
	 */
	public function on_fluentcart_refund( $data ) {
		$order = is_array( $data ) && isset( $data['order'] ) ? $data['order'] : null;

		if ( ! is_object( $order ) || empty( $order->id ) ) {
			return;
		}

		// Prefer the items this refund added. The event carries both lists, and
		// a key named new_refunded_items only earns its name if refunded_items
		// is the running total — in which case a second partial refund would
		// put the first gown back on the racks all over again, the same way the
		// Woo branch was double-counting the money.
		//
		// Falls back rather than trusting that reading outright. Restocking one
		// gown twice is a bad day; not restocking at all is the failure this
		// listener exists to prevent, so an empty or absent list must never be
		// taken as "nothing to return". Wants confirming against a real
		// FluentCart store.
		$new_items      = isset( $data['new_refunded_items'] ) ? $data['new_refunded_items'] : array();
		$refunded_items = ! empty( $new_items )
			? $new_items
			: ( isset( $data['refunded_items'] ) ? $data['refunded_items'] : array() );

		$refunded_amount = isset( $data['refunded_amount'] ) ? $data['refunded_amount'] : 0;
		$type            = isset( $data['type'] ) ? $data['type'] : 'partial';

		// The transaction the refund was recorded against. Sent so BridalOp can
		// recognise a redelivery of this same refund instead of banking it a
		// second time.
		//
		// Unlike the Woo branch, this is not guaranteed to equal the id
		// FluentCartProvider::refundOrder hands back, so it is not relied on to
		// suppress the echo of a refund BridalOp itself issued — only to make a
		// repeat delivery of this event harmless. Worth verifying against a real
		// FluentCart site before treating the echo as covered.
		$transaction    = isset( $data['transaction'] ) ? $data['transaction'] : null;
		$transaction_id = is_object( $transaction ) && ! empty( $transaction->id )
			? (string) $transaction->id
			: null;

		if ( $this->is_our_writeback( (int) $order->id ) ) {
			return;
		}

		$lines = array();

		foreach ( (array) $refunded_items as $item ) {
			if ( ! is_object( $item ) || empty( $item->object_id ) ) {
				continue;
			}

			$lines[] = array(
				'external_product_id' => isset( $item->post_id ) ? (string) $item->post_id : null,
				// object_id is the variation — the same id stock is pushed
				// against, so a partial refund can name the exact gown.
				'external_variant_id' => (string) $item->object_id,
				'quantity'            => isset( $item->quantity ) ? (int) $item->quantity : 1,
			);
		}

		$this->post_refund(
			array_filter(
				array(
					'external_id'    => (string) $order->id,
					'refund_id'      => $transaction_id,
					// Already cents. FluentCart keeps every money value in minor
					// units, so there is nothing to convert and nothing to round.
					'refunded_cents' => (int) $refunded_amount,
					'is_full_refund' => 'full' === $type,
					'lines'          => $lines,
				),
				// Drop refund_id when the event carried no transaction rather
				// than sending null — is_full_refund is a legitimate false and
				// must survive, so this filters on null specifically.
				static function ( $value ) {
					return null !== $value;
				}
			)
		);
	}

	/**
	 * Ask BridalOp to pull an order it can read for itself.
	 *
	 * @param int $order_id Order id.
	 */
	public function send_pull( $order_id ) {
		$token = BridalOp_Connection::token();

		if ( ! $token ) {
			return;
		}

		$response = wp_remote_post(
			trailingslashit( BRIDALOP_APP_URL ) . 'api/ecom/orders/pull',
			array(
				'timeout' => 20,
				'headers' => array(
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'application/json',
					'Accept'        => 'application/json',
				),
				'body'    => wp_json_encode( array( 'external_id' => (string) $order_id ) ),
			)
		);

		$code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );

		if ( 200 === $code ) {
			self::set_order_meta( $order_id, '_bridalop_synced_at', current_time( 'mysql' ) );

			return;
		}

		$attempts = (int) self::order_meta( $order_id, '_bridalop_attempts' );

		if ( $attempts < 5 ) {
			self::set_order_meta( $order_id, '_bridalop_attempts', $attempts + 1 );
			wp_schedule_single_event( time() + ( 300 * ( $attempts + 1 ) ), 'bridalop_send_pull', array( $order_id ) );
		}
	}

	/**
	 * @param array<string, mixed> $payload Refund payload.
	 */
	private function post_refund( $payload ) {
		$token = BridalOp_Connection::token();

		if ( ! $token ) {
			return;
		}

		wp_remote_post(
			trailingslashit( BRIDALOP_APP_URL ) . 'api/ecom/refunds',
			array(
				'timeout' => 20,
				'headers' => array(
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'application/json',
					'Accept'        => 'application/json',
				),
				'body'    => wp_json_encode( $payload ),
			)
		);
	}

	/**
	 * @param int      $order_id   Order id.
	 * @param string   $from       Previous status.
	 * @param string   $to         New status.
	 * @param WC_Order $order      Order object.
	 */
	public function on_woo_status_change( $order_id, $from, $to, $order = null ) {
		// A cancelled order has to reach BridalOp or the gown stays marked
		// sold there — off the racks and unsellable — with nothing saying why.
		// Only worth sending if the order had reached us in the first place,
		// which means it must have been paid at some point.
		if ( 'cancelled' === $to ) {
			if ( in_array( $from, self::PAID_STATUSES, true ) && ! $this->is_our_writeback( $order_id ) ) {
				$this->send_cancellation( (int) $order_id );
			}

			return;
		}

		// An order a gift card paid for in full has nothing to refund here, so
		// WooCommerce makes no refund and on_woo_refund never hears about it.
		// The gift card still has to be given back.
		if ( 'refunded' === $to && $order && 0 === $this->cents( $order->get_total() ) && BridalOp_Gift_Cards::on_order( $order ) ) {
			if ( ! $this->is_our_writeback( $order_id ) ) {
				$this->post_refund(
					array(
						'external_id'    => (string) $order_id,
						'refunded_cents' => 0,
						'is_full_refund' => true,
					)
				);
			}

			return;
		}

		if ( ! in_array( $to, self::PAID_STATUSES, true ) ) {
			return;
		}

		if ( in_array( $from, self::PAID_STATUSES, true ) ) {
			return; // Already sent when it first became paid.
		}

		$this->dispatch( (int) $order_id );
	}

	/**
	 * Can this order's gateway return money in software?
	 *
	 * BridalOp cannot work this out on its own: it never touched the payment,
	 * and the answer differs order by order rather than shop by shop. Bank
	 * transfer and pay-on-collection can never be refunded programmatically,
	 * and both are ordinary ways for a boutique to take money for a gown.
	 *
	 * This is the same test WooCommerce's own admin uses to decide between
	 * offering "Refund via Stripe" and "Refund manually", so a boutique sees
	 * the same answer in both places.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public static function gateway_can_refund( $order ) {
		if ( ! function_exists( 'wc_get_payment_gateway_by_order' ) ) {
			return false;
		}

		$gateway = wc_get_payment_gateway_by_order( $order );

		return $gateway && $gateway->supports( 'refunds' );
	}

	/**
	 * Did BridalOp itself just make this change?
	 *
	 * Woo fires the status hook for every write including our own, so without
	 * this a cancellation pushed from BridalOp comes straight back as an
	 * inbound cancellation. The order import has a dedupe that would absorb
	 * that; cancellation has none, and re-cancelling an already-cancelled
	 * order would keep bouncing.
	 *
	 * Time-boxed rather than a flag we clear: a stamp that never expires would
	 * make a genuine cancellation by hand, months later, look like our own.
	 *
	 * @param int $order_id Order id.
	 * @return bool
	 */
	private function is_our_writeback( $order_id ) {
		$stamp = (int) self::order_meta( $order_id, '_bridalop_writeback' );

		return $stamp > 0 && ( time() - $stamp ) < 5 * MINUTE_IN_SECONDS;
	}

	/**
	 * @param int $order_id Order id.
	 */
	public function send_cancellation( $order_id ) {
		$token = BridalOp_Connection::token();

		if ( ! $token ) {
			return;
		}

		// No WooCommerce lookup here. The payload is the order id and a reason,
		// and this runs for FluentCart cancellations too — where wc_get_order()
		// does not exist and calling it killed the handler outright.
		$response = wp_remote_post(
			trailingslashit( BRIDALOP_APP_URL ) . 'api/ecom/cancellations',
			array(
				'timeout' => 20,
				'headers' => array(
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'application/json',
					'Accept'        => 'application/json',
				),
				'body'    => wp_json_encode(
					array(
						'external_id' => (string) $order_id,
						'reason'      => 'Cancelled on ' . get_bloginfo( 'name' ),
					)
				),
			)
		);

		$code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );

		if ( 200 === $code ) {
			self::set_order_meta( $order_id, '_bridalop_cancelled_at', current_time( 'mysql' ) );

			return;
		}

		// Retry, because the first version of this didn't and the failure was
		// invisible: BridalOp returned a 500, the cancellation was dropped on
		// the floor, and the gown stayed marked sold with nothing anywhere
		// saying so. A lost cancellation is a dress that cannot be sold again.
		$attempts = (int) self::order_meta( $order_id, '_bridalop_cancel_attempts' );

		if ( $attempts < 5 ) {
			self::set_order_meta( $order_id, '_bridalop_cancel_attempts', $attempts + 1 );
			wp_schedule_single_event( time() + ( 300 * ( $attempts + 1 ) ), 'bridalop_send_cancellation', array( $order_id ) );
		}
	}

	/**
	 * Get the order to BridalOp without making the customer wait, and without
	 * depending on WP-Cron.
	 *
	 * Scheduling alone was not enough. Managed hosts routinely set
	 * DISABLE_WP_CRON and drive wp-cron.php from a system cron — and if that
	 * cron is missing or misconfigured, a queued event never runs at all. A
	 * paid order silently never reaching BridalOp is the worst failure this
	 * plugin has, so it can't be the only path.
	 *
	 * So: send on shutdown, after the response has been flushed to the shopper
	 * (she waits for nothing), and keep the scheduled event purely as a retry
	 * net for when that attempt fails. BridalOp dedupes on the external order
	 * id, so both firing is harmless.
	 *
	 * @param int $order_id Order id.
	 */
	private function dispatch( $order_id ) {
		if ( ! wp_next_scheduled( 'bridalop_send_order', array( $order_id ) ) ) {
			wp_schedule_single_event( time() + 60, 'bridalop_send_order', array( $order_id ) );
		}

		add_action(
			'shutdown',
			function () use ( $order_id ) {
				// Close the connection first where the SAPI allows it, so the
				// shopper's checkout completes regardless of how slow we are.
				if ( function_exists( 'fastcgi_finish_request' ) ) {
					fastcgi_finish_request();
				}

				$this->send( $order_id );
			},
			PHP_INT_MAX
		);
	}

	/**
	 * FluentCart's documented hook for payment completion.
	 *
	 * @param array $data Hook payload.
	 */
	/**
	 * FluentCart passes ONE argument, and it is an array.
	 *
	 * Their documentation lists "order, transaction, customer, subscription"
	 * under Parameters, which reads as four positional arguments. They are the
	 * keys of a single array — do_action('fluent_cart/order_paid_done',
	 * $eventData). A handler written to the documented reading receives that
	 * array as $order, fails its own is_object() check and returns silently.
	 * Three real orders were lost that way, with hooks_ok reporting true
	 * throughout, because the listener was registered — it just could not work.
	 *
	 * @param array<string, mixed> $data Event payload; 'order' holds the model.
	 */
	public function on_fluentcart_paid( $data ) {
		$order = is_array( $data ) && isset( $data['order'] ) ? $data['order'] : null;

		if ( ! is_object( $order ) || empty( $order->id ) ) {
			return;
		}

		// Only the id travels. BridalOp reads the order back through
		// FluentCart's REST API, which it already holds credentials for.
		//
		// The alternative — rebuilding the payload here from model relations —
		// would mean guessing at relation names and column shapes that are not
		// documented, and getting one wrong loses a paid order silently. The
		// REST response is a published contract, so that is what we rely on.
		$this->send_pull( (int) $order->id );
	}

	/**
	 * @param array<string, mixed> $data Event payload: order, old_status,
	 *                                   new_status, manageStock, activity.
	 */
	public function on_fluentcart_status_change( $data ) {
		$order = is_array( $data ) && isset( $data['order'] ) ? $data['order'] : null;

		if ( ! is_object( $order ) || empty( $order->id ) ) {
			return;
		}

		$new_status = isset( $data['new_status'] ) ? (string) $data['new_status'] : '';

		if ( $this->is_our_writeback( (int) $order->id ) ) {
			return;
		}

		// FluentCart spells it with one L.
		if ( 'canceled' === $new_status || 'cancelled' === $new_status ) {
			$this->send_cancellation( (int) $order->id );

			return;
		}

		// A paid order, sent from inside the request that made it paid.
		//
		// fluent_cart/order_paid_done is the documented hook for this, but it
		// fires asynchronously through Action Scheduler — so on a site whose
		// scheduler is not running, a paid order never reaches BridalOp at all.
		// That is not hypothetical: it is exactly how WP-Cron failed on a live
		// site earlier, and it is why order sending does not depend on a
		// scheduler anywhere else in this plugin.
		//
		// This status hook runs in-process. Both paths stay wired up and
		// BridalOp dedupes on the order id, so whichever arrives first wins and
		// the second is discarded.
		if ( in_array( $new_status, array( 'processing', 'completed', 'paid' ), true ) ) {
			$this->send_pull( (int) $order->id );
		}
	}

	/**
	 * Build the canonical payload and post it.
	 *
	 * @param int $order_id Order id.
	 */
	public function send( $order_id ) {
		$token = BridalOp_Connection::token();

		if ( ! $token ) {
			return;
		}

		$payload = $this->build_payload( (int) $order_id );

		if ( ! $payload ) {
			return;
		}

		$response = wp_remote_post(
			trailingslashit( BRIDALOP_APP_URL ) . 'api/ecom/orders',
			array(
				'timeout' => 20,
				'headers' => array(
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'application/json',
					'Accept'        => 'application/json',
				),
				'body'    => wp_json_encode( $payload ),
			)
		);

		$code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );

		if ( 200 === $code ) {
			self::set_order_meta( $order_id, '_bridalop_synced_at', current_time( 'mysql' ) );
			BridalOp_Gift_Cards::forget_codes( $order_id );

			// Clear the retry net — it exists only for the failure case.
			$scheduled = wp_next_scheduled( 'bridalop_send_order', array( $order_id ) );
			if ( $scheduled ) {
				wp_unschedule_event( $scheduled, 'bridalop_send_order', array( $order_id ) );
			}

			return;
		}

		// Retry with a delay. BridalOp dedupes on the external order id, so a
		// resend can't create the sale twice — the risk worth guarding against
		// is a paid order that never arrives, not one that arrives twice.
		$attempts = (int) self::order_meta( $order_id, '_bridalop_attempts' );

		if ( $attempts < 5 ) {
			self::set_order_meta( $order_id, '_bridalop_attempts', $attempts + 1 );
			wp_schedule_single_event( time() + ( 300 * ( $attempts + 1 ) ), 'bridalop_send_order', array( $order_id ) );
		}
	}

	/**
	 * Order meta, read the one way that works on every store.
	 *
	 * WooCommerce 8+ stores orders in its own tables rather than as posts
	 * (High-Performance Order Storage), and it is the default on new installs.
	 * There, get_post_meta() on an order id reads an empty row in wp_postmeta
	 * and returns nothing — silently, with no error anywhere. That broke three
	 * things at once here: the guard that stops BridalOp's own writes echoing
	 * back, the synced-at marker, and the retry counter, which always read zero
	 * and so retried a permanently failing order forever.
	 *
	 * wc_get_order()->get_meta() works on both storage backends.
	 *
	 * @param int    $order_id Order id.
	 * @param string $key      Meta key.
	 * @return mixed
	 */
	private static function order_meta( $order_id, $key ) {
		if ( function_exists( 'wc_get_order' ) ) {
			$order = wc_get_order( $order_id );

			if ( $order ) {
				return $order->get_meta( $key );
			}
		}

		return get_transient( self::fallback_key( $order_id, $key ) );
	}

	/**
	 * Where these flags live when the order is not a WooCommerce order.
	 *
	 * FluentCart orders are rows in its own tables, not posts, and
	 * wc_get_order() does not exist at all on a site without WooCommerce —
	 * calling it there is a fatal, which is exactly what happened: every
	 * FluentCart order handler died on its first line, so paid orders never
	 * reached BridalOp and nothing anywhere said why.
	 *
	 * Transients rather than options because every flag here is short-lived:
	 * a five-minute echo guard and a retry counter that stops after about
	 * ninety minutes. Nothing is worth keeping once the order has settled, and
	 * transients expire themselves instead of accumulating a row per order.
	 *
	 * @param int    $order_id Order id.
	 * @param string $key      Meta key.
	 * @return string
	 */
	private static function fallback_key( $order_id, $key ) {
		return 'bridalop_om_' . md5( $key . '_' . $order_id );
	}

	/**
	 * @param int    $order_id Order id.
	 * @param string $key      Meta key.
	 * @param mixed  $value    Value.
	 */
	private static function set_order_meta( $order_id, $key, $value ) {
		if ( function_exists( 'wc_get_order' ) ) {
			$order = wc_get_order( $order_id );

			if ( $order ) {
				$order->update_meta_data( $key, $value );
				$order->save();

				return;
			}
		}

		// Two hours covers the retry ladder — five attempts at a widening
		// interval — with room to spare, and the echo guard only needs five
		// minutes of it.
		set_transient( self::fallback_key( $order_id, $key ), $value, 2 * HOUR_IN_SECONDS );
	}

	/**
	 * Reduce a WooCommerce order to BridalOp's canonical shape.
	 *
	 * @param int $order_id Order id.
	 * @return array<string, mixed>|null
	 */
	private function build_payload( $order_id ) {
		if ( ! function_exists( 'wc_get_order' ) ) {
			return null;
		}

		$order = wc_get_order( $order_id );

		if ( ! $order ) {
			return null;
		}

		$lines = array();

		foreach ( $order->get_items() as $item ) {
			$product_id   = $item->get_product_id();
			$variation_id = $item->get_variation_id();
			$product      = $item->get_product();

			$lines[] = array(
				'external_product_id' => (string) $product_id,
				'external_variant_id' => $variation_id ? (string) $variation_id : null,
				'sku'                 => $product ? (string) $product->get_sku() : null,
				'name'                => $item->get_name(),
				'quantity'            => (int) $item->get_quantity(),
				'unit_price_cents'    => $this->cents( $item->get_quantity() ? $item->get_total() / $item->get_quantity() : 0 ),
				'line_total_cents'    => $this->cents( $item->get_total() ),
				'taxable'             => 'taxable' === $item->get_tax_status(),
			);
		}

		if ( empty( $lines ) ) {
			return null;
		}

		$gift_cards = BridalOp_Gift_Cards::on_order( $order );

		return array(
			'external_id'      => (string) $order->get_id(),
			'external_number'  => (string) $order->get_order_number(),
			'currency'         => $order->get_currency(),
			// WooCommerce's total is what was left to charge after the gift
			// cards. BridalOp wants the sale: the full price, and how it was paid.
			'total_cents'      => $this->cents( $order->get_total() ) + BridalOp_Gift_Cards::sum( $gift_cards ),
			'gift_cards'       => array_map(
				static function ( $card ) {
					return array(
						'code'         => (string) $card['code'],
						'amount_cents' => (int) $card['amount_cents'],
					);
				},
				$gift_cards
			),
			'tax_cents'        => $this->cents( $order->get_total_tax() ),
			'shipping_cents'   => $this->cents( $order->get_shipping_total() ),
			'discount_cents'   => $this->cents( $order->get_discount_total() ),
			'payment_status'   => $order->is_paid() ? 'paid' : 'pending',
			'payment_method'   => $order->get_payment_method_title(),
			'refund_supported' => self::gateway_can_refund( $order ),
			'placed_at'        => $order->get_date_created() ? $order->get_date_created()->date( 'c' ) : null,
			'customer'         => array(
				'email'      => $order->get_billing_email(),
				'first_name' => $order->get_billing_first_name(),
				'last_name'  => $order->get_billing_last_name(),
				'phone'      => $order->get_billing_phone(),
			),
			'shipping_address' => array(
				'address_1' => $order->get_shipping_address_1() ?: $order->get_billing_address_1(),
				'city'      => $order->get_shipping_city() ?: $order->get_billing_city(),
				'state'     => $order->get_shipping_state() ?: $order->get_billing_state(),
				'postcode'  => $order->get_shipping_postcode() ?: $order->get_billing_postcode(),
			),
			'lines'            => $lines,
		);
	}

	/**
	 * Money crosses the wire in minor units. Storefronts disagree about decimal
	 * handling and floats have no place in a payment path.
	 *
	 * @param mixed $amount Amount.
	 * @return int
	 */
	private function cents( $amount ) {
		return (int) round( ( (float) $amount ) * 100 );
	}
}
