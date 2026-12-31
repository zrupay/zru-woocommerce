<?php
/**
 * Server-to-server notifications sent by Zru to the notify_url of a payment.
 *
 * A notification is authenticated by its signature, computed with the secret
 * key of the merchant. Status, amount, order id and sale id are signed fields:
 * they are taken from the notification itself and no request is made to Zru.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! class_exists( 'ZRU_WOO_Notification_Handler' ) ) {
	class ZRU_WOO_Notification_Handler {

		/** Seconds a refund sent from WooCommerce waits for its notification */
		const PENDING_REFUND_TTL = 900;

		/** @var ZRU_WOO_Gateway */
		private $gateway;

		/** @var ZRU\NotificationData notification being processed */
		private $notification;

		/** @var string|null name of the database lock held by this request */
		private $lock_name = null;

		public function __construct( $gateway ) {
			$this->gateway = $gateway;
		}

		/**
		 * There is no nonce in this request: it is a server-to-server call,
		 * authenticated by the signature of the notification.
		 */
		public function handle() {
			if ( ! $this->gateway->is_configured() ) {
				$this->respond( 503, 'Incomplete configuration.' );
			}

			$json = json_decode( (string) file_get_contents( 'php://input' ), true );
			if ( ! is_array( $json ) || empty( $json['id'] ) || ! is_string( $json['id'] ) ) {
				$this->respond( 400, 'Invalid notification payload.' );
			}

			$this->notification = $this->gateway->get_client()->NotificationData( $json );
			$notification       = $this->notification;

			try {
				$valid = $notification->checkSignature();
			} catch ( \Throwable $e ) {
				$valid = false;
			}
			if ( ! $valid ) {
				$this->gateway->log( 'error', 'notification with an invalid signature rejected.' );
				$this->respond( 400, 'Invalid notification signature.' );
			}

			$notification_type = sanitize_text_field( (string) $notification->notification_type );
			/* Read into a variable: empty() on a magic property is always true */
			$fail              = $notification->fail;
			$failed            = ! empty( $fail );
			$transaction_id    = sanitize_text_field( (string) $notification->id );
			$order_id          = absint( $notification->order_id );

			if ( 'sale_refund' === $notification_type ) {
				$this->process_refund( $order_id );
			}

			if ( $notification->isAuthorization() ) {
				if ( 'authorization_removed' === $notification_type ) {
					$this->authorization_removed( $transaction_id );
				}
				if ( 'authorization_charge_error' === $notification_type ) {
					$this->charge_error( $transaction_id );
				}
				if ( 'authorization_done' === $notification_type && $notification->isStatusDone() && ! $failed ) {
					$this->authorization_done( $order_id, $transaction_id );
				}
			}

			/* Only a completed payment completes the order */
			if ( 'sale_created' !== $notification_type || ! $notification->isStatusDone() || $failed ) {
				$this->gateway->log(
					'info',
					sprintf(
						'notification %s of %s ignored (order %d, status %s, fail %s): not a completed payment.',
						'' !== $notification_type ? $notification_type : '-',
						$transaction_id,
						$order_id,
						sanitize_text_field( (string) $notification->status ),
						$failed && is_scalar( $fail ) ? sanitize_text_field( (string) $fail ) : '-'
					)
				);
				$this->respond( 200, 'Notification ignored: not a completed payment.' );
			}

			if ( ! $notification->isTransaction() && ! $notification->isSubscription() && ! $notification->isAuthorization() ) {
				$this->respond( 200, 'Notification ignored: not a transaction.' );
			}

			if ( ! is_numeric( $notification->amount ) ) {
				$this->gateway->log( 'error', sprintf( 'notification of the transaction %s without a valid amount.', $transaction_id ) );
				$this->respond( 400, 'Invalid notification amount.' );
			}
			$decimals = wc_get_price_decimals();
			$amount   = round( (float) $notification->amount, $decimals );
			$sale_id  = sanitize_text_field( (string) $notification->sale_id );

			/* Charge of an authorization launched by the shop: a renewal. The
			   notification carries the order the authorization was created for,
			   the renewal order is the charge id sent with the charge. */
			if ( $notification->isAuthorization() && $this->charge_id() > 0 ) {
				$this->renewal_payment( $this->charge_id(), $transaction_id, $sale_id, $amount );
			}

			/* Two notifications of the same order are processed one after the other */
			if ( ! $this->acquire_lock( $order_id ) ) {
				$this->gateway->log( 'warning', sprintf( 'another notification of the order %d is still being processed.', $order_id ) );
				$this->respond( 503, 'Another notification of this order is being processed.' );
			}

			$order = $this->load_order( $order_id );
			if ( ! $order ) {
				$this->gateway->log( 'error', sprintf( 'payment of the transaction %s received for the order %d, which is not a Zru order.', $transaction_id, $order_id ) );
				$this->respond( 400, 'Unable to load the order of this transaction.' );
			}

			if ( $this->already_paid( $order ) ) {
				$this->payment_for_paid_order( $order, $transaction_id, $sale_id );
				$this->respond( 200, 'Order already paid.' );
			}

			$method = $this->payment_method_name();
			$card   = $this->payload_text( '_method', array( 'brand', 'masked' ) );
			$total  = round( (float) $order->get_total(), $decimals );

			/* Paid more than the order total: Zru has added the surcharge of the
			   payment method chosen by the customer. It becomes a line of the order. */
			$surcharge = round( $amount - $total, $decimals );
			if ( $surcharge > 0 ) {
				$this->add_surcharge( $order, $surcharge, $amount );
			}

			if ( '' !== $method ) {
				/* translators: %s: payment method used by the customer (Bizum, Visa...) */
				$order->set_payment_method_title( sprintf( __( 'Zru (%s)', 'zru-for-woocommerce' ), $method ) );
			}
			$order->update_meta_data( '_zru_transaction_id', $transaction_id );
			$order->update_meta_data( '_zru_sale_id', $sale_id );
			$order->update_meta_data( '_zru_paid_amount', $this->money( $amount ) );

			if ( $notification->isAuthorization() ) {
				/* The authorization just paid is the one charged in the renewals */
				ZRU_WOO_Subscriptions::assign_authorization( $order, $transaction_id );
			}

			$note = sprintf(
				/* translators: 1: Zru transaction id, 2: Zru sale id, 3: payment method, 4: card, 5: surcharge */
				__( 'Zru payment completed. Transaction ID: %1$s. Sale ID: %2$s. Payment method: %3$s. Card: %4$s. Payment method surcharge: %5$s.', 'zru-for-woocommerce' ),
				$transaction_id,
				'' !== $sale_id ? $sale_id : '-',
				'' !== $method ? $method : '-',
				'' !== $card ? $card : '-',
				$surcharge > 0 ? $this->money( $surcharge ) : '-'
			);

			if ( $surcharge < 0 ) {
				/* Paid less than the order total: never given as paid */
				$order->set_transaction_id( $sale_id );
				$order->add_order_note( $note );
				$order->update_status(
					'on-hold',
					sprintf(
						/* translators: 1: amount paid, 2: order total */
						__( 'Zru: the amount paid (%1$s) is lower than the order total (%2$s). Check the payment in your Zru panel.', 'zru-for-woocommerce' ),
						$this->money( $amount ),
						$this->money( $total )
					)
				);
				$this->gateway->log( 'error', sprintf( 'transaction %s paid %s but the order total is %s: order on hold.', $transaction_id, $this->money( $amount ), $this->money( $total ) ), $order );
				$this->respond( 200, 'OK' );
			}

			$order->add_order_note( $note );
			$order->payment_complete( $sale_id );

			if ( 'Y' === $this->gateway->set_completed ) {
				$order->update_status( 'completed' );
			}

			$this->gateway->log(
				'info',
				sprintf(
					'payment completed (transaction %s, sale %s, method %s, paid %s, surcharge %s).',
					$transaction_id,
					'' !== $sale_id ? $sale_id : '-',
					'' !== $method ? $method : '-',
					$this->money( $amount ),
					$surcharge > 0 ? $this->money( $surcharge ) : '-'
				),
				$order
			);
			$this->respond( 200, 'OK' );
		}

		/**
		 * @param WC_Order $order
		 * @return bool a payment has already been registered in the order
		 */
		private function already_paid( $order ) {
			return $order->is_paid()
				|| null !== $order->get_date_paid()
				|| '' !== (string) $order->get_meta( '_zru_sale_id' );
		}

		/**
		 * A completed payment arrives for an order that is already paid. When it
		 * is not the payment registered in the order, the customer has paid the
		 * same order twice (two payment pages opened): leave a trace so the
		 * merchant can refund it.
		 */
		private function payment_for_paid_order( $order, $transaction_id, $sale_id ) {
			$known = array_filter(
				array(
					(string) $order->get_transaction_id(),
					(string) $order->get_meta( '_zru_sale_id' ),
				)
			);
			if ( '' === $sale_id || in_array( $sale_id, $known, true ) ) {
				return;
			}

			if ( $this->notification->isSubscription() ) {
				$this->gateway->log( 'info', sprintf( 'new charge of the subscription %s (sale %s) not registered: renewals are not supported yet.', $transaction_id, $sale_id ), $order );
				return;
			}

			foreach ( $order->get_meta( '_zru_duplicated_sale', false ) as $meta ) {
				if ( $sale_id === (string) $meta->value ) {
					return;
				}
			}
			$order->add_meta_data( '_zru_duplicated_sale', $sale_id, false );
			$order->save_meta_data();

			$order->add_order_note(
				sprintf(
					/* translators: 1: Zru transaction id, 2: Zru sale id */
					__( 'Zru: possible duplicated payment. The order was already paid and a second payment has been received (transaction %1$s, sale %2$s). Check it in your Zru panel and refund it if needed.', 'zru-for-woocommerce' ),
					$transaction_id,
					$sale_id
				)
			);
			$this->gateway->log( 'warning', sprintf( 'possible duplicated payment: the order was already paid and a second payment has been received (transaction %s, sale %s).', $transaction_id, $sale_id ), $order );
		}

		/**
		 * Add the payment method surcharge to the order as a fee line, so the
		 * order total is the amount paid. The surcharge is a tax-included
		 * amount and the line has no tax.
		 *
		 * @param WC_Order $order
		 * @param float    $surcharge
		 * @param float    $amount amount paid
		 */
		private function add_surcharge( $order, $surcharge, $amount ) {
			foreach ( $order->get_items( 'fee' ) as $fee ) {
				if ( 'yes' === $fee->get_meta( '_zru_surcharge' ) ) {
					return;
				}
			}

			$fee = new WC_Order_Item_Fee();
			$fee->set_name( __( 'Payment method surcharge', 'zru-for-woocommerce' ) );
			$fee->set_amount( $this->money( $surcharge ) );
			$fee->set_tax_status( 'none' );
			$fee->set_total( $this->money( $surcharge ) );
			$fee->set_total_tax( 0 );
			$fee->add_meta_data( '_zru_surcharge', 'yes', true );

			$order->add_item( $fee );
			$order->set_total( $this->money( $amount ) );
			$order->save();

			$this->gateway->log( 'info', sprintf( 'payment method surcharge of %s added to the order.', $this->money( $surcharge ) ), $order );
		}

		/**
		 * A refund, made from WooCommerce or from the Zru panel.
		 *
		 * @param int $order_id
		 */
		private function process_refund( $order_id ) {
			$notification = $this->notification;
			/* Zru sends sale_refund with "fail" when a refund has failed */
			$fail = $notification->fail;
			if ( ! empty( $fail ) || ! $notification->isSaleRefund() ) {
				$this->gateway->log(
					'warning',
					sprintf(
						'refund notification of the sale %s ignored (order %d, fail %s): not a completed refund.',
						sanitize_text_field( (string) $notification->sale_id ),
						$order_id,
						! empty( $fail ) && is_scalar( $fail ) ? sanitize_text_field( (string) $fail ) : '-'
					)
				);
				if ( ! empty( $fail ) ) {
					$this->failed_refund_note( $order_id, is_scalar( $fail ) ? (string) $fail : '' );
				}
				$this->respond( 200, 'Notification ignored: not a completed refund.' );
			}

			$sale_id  = sanitize_text_field( (string) $notification->sale_id );
			$decimals = wc_get_price_decimals();
			if ( '' === $sale_id || ! is_numeric( $notification->amount ) || (float) $notification->amount <= 0 ) {
				$this->gateway->log( 'error', sprintf( 'refund notification of the sale %s without a valid amount (order %d).', $sale_id, $order_id ) );
				$this->respond( 400, 'Invalid refund notification.' );
			}
			$amount = round( (float) $notification->amount, $decimals );

			/* The sale of a renewal carries the order its authorization was created for */
			$order_id = $this->order_id_of_sale( $order_id, $sale_id );

			if ( ! $this->acquire_lock( $order_id ) ) {
				$this->gateway->log( 'warning', sprintf( 'another notification of the order %d is still being processed.', $order_id ) );
				$this->respond( 503, 'Another notification of this order is being processed.' );
			}

			$order = $this->load_order( $order_id );
			if ( ! $order ) {
				$this->gateway->log( 'error', sprintf( 'refund of the sale %s received for the order %d, which is not a Zru order.', $sale_id, $order_id ) );
				$this->respond( 400, 'Unable to load the order of this refund.' );
			}
			if ( (string) $order->get_transaction_id() !== $sale_id ) {
				$this->gateway->log( 'error', sprintf( 'refund received for the sale %s, which is not the payment of this order.', $sale_id ), $order );
				$this->respond( 400, 'The refund does not belong to the payment of this order.' );
			}

			/* Refund made from WooCommerce: it is already registered there */
			$now = time();
			foreach ( $order->get_meta( ZRU_WOO_Gateway::META_PENDING_REFUND, false ) as $meta ) {
				$parts = explode( '|', (string) $meta->value );
				if ( 3 !== count( $parts ) ) {
					$order->delete_meta_data_by_mid( $meta->id );
					continue;
				}
				if ( $now - (int) $parts[2] > self::PENDING_REFUND_TTL ) {
					$order->delete_meta_data_by_mid( $meta->id );
					continue;
				}
				if ( $this->money( (float) $parts[1] ) !== $this->money( $amount ) ) {
					continue;
				}

				$order->delete_meta_data_by_mid( $meta->id );
				$order->add_meta_data( ZRU_WOO_Gateway::META_CONFIRMED_REFUND, $parts[0], false );
				$order->save_meta_data();
				$order->add_order_note(
					sprintf(
						/* translators: 1: amount, 2: Zru sale id */
						__( 'Zru: refund of %1$s confirmed by Zru (sale %2$s).', 'zru-for-woocommerce' ),
						$this->money( $amount ),
						$sale_id
					)
				);
				$this->gateway->log( 'info', sprintf( 'refund of %s confirmed by Zru (sale %s).', $this->money( $amount ), $sale_id ), $order );
				$this->respond( 200, 'OK' );
			}
			$order->save_meta_data();

			/* Refund made from the Zru panel. A refund notification has no id of
			   its own: one sent again cannot be told apart from a new refund, but
			   it can never exceed what is left to refund. */
			$remaining = round( (float) $order->get_remaining_refund_amount(), $decimals );
			if ( $amount > $remaining ) {
				$this->gateway->log(
					'warning',
					sprintf(
						'refund of %s ignored: only %s is left to refund in the order. It is probably a notification sent again.',
						$this->money( $amount ),
						$this->money( $remaining )
					),
					$order
				);
				$this->respond( 200, 'Refund ignored: it exceeds the amount left to refund.' );
			}

			$refund = wc_create_refund(
				array(
					'order_id'       => $order->get_id(),
					'amount'         => $this->money( $amount ),
					'reason'         => __( 'Refund made from the Zru panel', 'zru-for-woocommerce' ),
					'refund_payment' => false,
					'restock_items'  => false,
				)
			);
			if ( is_wp_error( $refund ) ) {
				$this->gateway->log( 'critical', sprintf( 'unable to register the refund of %s (%s).', $this->money( $amount ), $refund->get_error_message() ), $order );
				$this->respond( 500, 'Unable to register the refund.' );
			}

			$order->add_order_note(
				sprintf(
					/* translators: 1: amount, 2: Zru sale id */
					__( 'Zru: refund of %1$s made from the Zru panel registered (sale %2$s).', 'zru-for-woocommerce' ),
					$this->money( $amount ),
					$sale_id
				)
			);
			$this->gateway->log( 'info', sprintf( 'refund of %s made from the Zru panel registered (sale %s).', $this->money( $amount ), $sale_id ), $order );
			$this->respond( 200, 'OK' );
		}

		/**
		 * Zru reports that a refund has failed: tell the merchant in the order,
		 * as the refund may have been requested from the Zru panel.
		 *
		 * @param int    $order_id
		 * @param string $fail error code sent by Zru
		 */
		private function failed_refund_note( $order_id, $fail ) {
			$order = $this->load_order( $this->order_id_of_sale( $order_id, (string) $this->notification->sale_id ) );
			if ( ! $order || (string) $order->get_transaction_id() !== (string) $this->notification->sale_id ) {
				return;
			}

			$amount = $this->notification->amount;
			$order->add_order_note(
				sprintf(
					/* translators: 1: amount, 2: Zru sale id, 3: error code */
					__( 'Zru: a refund of %1$s has failed (sale %2$s, error %3$s). No money has been refunded.', 'zru-for-woocommerce' ),
					is_numeric( $amount ) ? $this->money( $amount ) : '-',
					sanitize_text_field( (string) $this->notification->sale_id ),
					'' !== $fail ? sanitize_text_field( $fail ) : '-'
				)
			);
		}

		/* ----------------------------------------------------------------
		 * Authorizations (WooCommerce Subscriptions)
		 * ------------------------------------------------------------- */

		/**
		 * @return int renewal order of a charge: the charge id the shop sent with
		 *             it. It is not a signed field: what it points to is always
		 *             checked against signed ones.
		 */
		private function charge_id() {
			$charge_id = $this->notification->_charge_id;

			return is_scalar( $charge_id ) ? absint( $charge_id ) : 0;
		}

		/**
		 * The customer has confirmed an authorization. With a charge, the order
		 * is completed by its sale_created notification; without one (free
		 * trial) it is completed here. For a subscription, it is the change of
		 * its payment method.
		 *
		 * @param int    $order_id
		 * @param string $authorization_id
		 */
		private function authorization_done( $order_id, $authorization_id ) {
			if ( ! $this->acquire_lock( $order_id ) ) {
				$this->gateway->log( 'warning', sprintf( 'another notification of the order %d is still being processed.', $order_id ) );
				$this->respond( 503, 'Another notification of this order is being processed.' );
			}

			$object = $order_id > 0 ? wc_get_order( $order_id ) : false;
			if ( ZRU_WOO_Subscriptions::is_subscription( $object ) ) {
				if ( (string) $object->get_meta( ZRU_WOO_Subscriptions::META_PENDING_AUTHORIZATION ) !== $authorization_id ) {
					$this->gateway->log( 'warning', sprintf( 'authorization %s ignored: it is not the one created to change the payment method of the subscription.', $authorization_id ), $object );
					$this->respond( 200, 'Notification ignored: not the authorization of a pending change.' );
				}
				ZRU_WOO_Subscriptions::payment_method_changed( $object, $authorization_id );
				$this->respond( 200, 'OK' );
			}

			$order = $this->load_order( $order_id );
			if ( ! $order ) {
				$this->gateway->log( 'error', sprintf( 'authorization %s received for the order %d, which is not a Zru order.', $authorization_id, $order_id ) );
				$this->respond( 400, 'Unable to load the order of this authorization.' );
			}

			ZRU_WOO_Subscriptions::assign_authorization( $order, $authorization_id );

			if ( (float) $order->get_total() > 0 || ! $order->needs_payment() ) {
				/* With a charge, the order is completed by the notification of its sale */
				$this->respond( 200, 'OK' );
			}

			$method = $this->payment_method_name();
			$card   = $this->payload_text( '_method', array( 'brand', 'masked' ) );
			if ( '' !== $method ) {
				/* translators: %s: payment method used by the customer (Bizum, Visa...) */
				$order->set_payment_method_title( sprintf( __( 'Zru (%s)', 'zru-for-woocommerce' ), $method ) );
			}
			$order->update_meta_data( '_zru_transaction_id', $authorization_id );
			$order->add_order_note(
				sprintf(
					/* translators: 1: Zru authorization id, 2: payment method, 3: card */
					__( 'Zru authorization completed, nothing has been charged. Authorization ID: %1$s. Payment method: %2$s. Card: %3$s.', 'zru-for-woocommerce' ),
					$authorization_id,
					'' !== $method ? $method : '-',
					'' !== $card ? $card : '-'
				)
			);
			$order->payment_complete();

			if ( 'Y' === $this->gateway->set_completed ) {
				$order->update_status( 'completed' );
			}

			$this->gateway->log( 'info', sprintf( 'authorization %s completed without a charge.', $authorization_id ), $order );
			$this->respond( 200, 'OK' );
		}

		/**
		 * The charge of a renewal, launched by the shop, has been paid.
		 *
		 * @param int    $renewal_id
		 * @param string $authorization_id
		 * @param string $sale_id
		 * @param float  $amount
		 */
		private function renewal_payment( $renewal_id, $authorization_id, $sale_id, $amount ) {
			if ( ! $this->acquire_lock( $renewal_id ) ) {
				$this->gateway->log( 'warning', sprintf( 'another notification of the order %d is still being processed.', $renewal_id ) );
				$this->respond( 503, 'Another notification of this order is being processed.' );
			}

			$order = $this->load_order( $renewal_id );
			if ( ! $order ) {
				$this->gateway->log( 'error', sprintf( 'charge of the authorization %s received for the order %d, which is not a Zru order.', $authorization_id, $renewal_id ) );
				$this->respond( 400, 'Unable to load the order of this charge.' );
			}

			if ( $this->already_paid( $order ) ) {
				if ( (string) $order->get_meta( '_zru_transaction_id' ) === $authorization_id ) {
					$this->payment_for_paid_order( $order, $authorization_id, $sale_id );
				}
				$this->respond( 200, 'Order already paid.' );
			}

			/* Signed fields: the authorization is the one the shop charged for
			   this order, the amount is its total and the sale is a new one */
			if ( ZRU_WOO_Subscriptions::charge_sent( $order ) !== $authorization_id ) {
				$this->gateway->log( 'error', sprintf( 'charge of the authorization %s rejected: the shop has no charge of that authorization waiting for this order.', $authorization_id ), $order );
				$this->respond( 400, 'The charge does not belong to this order.' );
			}
			$total = round( (float) $order->get_total(), wc_get_price_decimals() );
			if ( '' === $sale_id || $this->money( $amount ) !== $this->money( $total ) ) {
				$this->gateway->log( 'error', sprintf( 'charge of the authorization %s rejected: paid %s (sale %s) and the order total is %s.', $authorization_id, $this->money( $amount ), '' !== $sale_id ? $sale_id : '-', $this->money( $total ) ), $order );
				$this->respond( 400, 'The charge does not match the order.' );
			}
			if ( ZRU_WOO_Subscriptions::sale_in_use( $sale_id, $order->get_id() ) ) {
				$this->gateway->log( 'error', sprintf( 'charge of the authorization %s rejected: the sale %s is already the payment of another order.', $authorization_id, $sale_id ), $order );
				$this->respond( 400, 'The sale belongs to another order.' );
			}

			ZRU_WOO_Subscriptions::register_renewal_payment(
				$order,
				$authorization_id,
				$sale_id,
				$amount,
				$this->payment_method_name(),
				$this->payload_text( '_method', array( 'brand', 'masked' ) )
			);
			$this->respond( 200, 'OK' );
		}

		/**
		 * The charge of a renewal has been rejected.
		 *
		 * @param string $authorization_id
		 */
		private function charge_error( $authorization_id ) {
			$renewal_id = $this->charge_id();
			$fail       = $this->notification->fail;
			$fail       = is_scalar( $fail ) ? sanitize_text_field( (string) $fail ) : '';

			if ( $renewal_id <= 0 ) {
				$this->gateway->log( 'warning', sprintf( 'failed charge of the authorization %s ignored: it has no charge id.', $authorization_id ) );
				$this->respond( 200, 'Notification ignored: charge not made by the shop.' );
			}
			if ( ! $this->acquire_lock( $renewal_id ) ) {
				$this->gateway->log( 'warning', sprintf( 'another notification of the order %d is still being processed.', $renewal_id ) );
				$this->respond( 503, 'Another notification of this order is being processed.' );
			}

			$order = $this->load_order( $renewal_id );
			if ( ! $order || ZRU_WOO_Subscriptions::charge_sent( $order ) !== $authorization_id ) {
				$this->gateway->log( 'warning', sprintf( 'failed charge of the authorization %s ignored: the shop has no charge of that authorization waiting for the order %d.', $authorization_id, $renewal_id ) );
				$this->respond( 200, 'Notification ignored: no charge waiting for this order.' );
			}

			$order->delete_meta_data( ZRU_WOO_Subscriptions::META_CHARGE_SENT );
			$order->save_meta_data();

			if ( $order->needs_payment() && ! $order->has_status( 'failed' ) ) {
				$order->update_status(
					'failed',
					sprintf(
						/* translators: 1: amount, 2: error returned by Zru */
						__( 'Zru: the charge of %1$s has been rejected: %2$s.', 'zru-for-woocommerce' ),
						$this->money( $order->get_total() ),
						'' !== $fail ? $fail : '-'
					)
				);
			}
			$this->gateway->log( 'error', sprintf( 'charge of the authorization %s rejected (%s).', $authorization_id, '' !== $fail ? $fail : '-' ), $order );
			$this->respond( 200, 'OK' );
		}

		/**
		 * An authorization has been removed in Zru. When the shop removes it,
		 * no subscription uses it any more and nothing is done.
		 *
		 * @param string $authorization_id
		 */
		private function authorization_removed( $authorization_id ) {
			$changed = ZRU_WOO_Subscriptions::authorization_removed( $authorization_id );
			if ( 0 === $changed ) {
				$this->gateway->log( 'info', sprintf( 'authorization %s removed in Zru: no subscription uses it.', $authorization_id ) );
			}
			$this->respond( 200, 'OK' );
		}

		/**
		 * @param int    $order_id order of the notification
		 * @param string $sale_id
		 * @return int the order paid with that sale: the one of the notification
		 *             or, for the sale of a renewal, the renewal order
		 */
		private function order_id_of_sale( $order_id, $sale_id ) {
			$order = $this->load_order( $order_id );
			if ( '' === $sale_id || ( $order && (string) $order->get_transaction_id() === $sale_id ) ) {
				return $order_id;
			}

			$ids = wc_get_orders(
				array(
					'transaction_id' => $sale_id,
					'payment_method' => $this->gateway->id,
					'limit'          => 2,
					'return'         => 'ids',
					'type'           => 'shop_order',
					'status'         => 'any',
				)
			);

			return 1 === count( $ids ) ? (int) $ids[0] : $order_id;
		}

		/**
		 * @param int $order_id
		 * @return WC_Order|null the order, when it exists and was paid with Zru
		 */
		private function load_order( $order_id ) {
			$order = $order_id > 0 ? wc_get_order( $order_id ) : false;
			if ( ! $order instanceof WC_Order || $order instanceof WC_Order_Refund || ZRU_WOO_Subscriptions::is_subscription( $order ) ) {
				return null;
			}
			if ( $this->gateway->id !== $order->get_payment_method() ) {
				return null;
			}

			return $order;
		}

		/**
		 * Payment method used by the customer: the name of the gateway
		 * (_gateway.name) or, when Zru does not send it, the card brand. It is
		 * informative only: the fields starting with "_" are not signed.
		 *
		 * @return string
		 */
		private function payment_method_name() {
			$name = $this->payload_text( '_gateway', array( 'name' ) );
			if ( '' === $name ) {
				$name = $this->payload_text( '_method', array( 'brand' ) );
			}

			return $name;
		}

		/**
		 * Join some text fields of an object of the notification, cleaned to be
		 * stored in the order.
		 */
		private function payload_text( $key, array $fields ) {
			$object = $this->notification->{$key};
			if ( ! is_array( $object ) ) {
				return '';
			}

			$parts = array();
			foreach ( $fields as $field ) {
				if ( isset( $object[ $field ] ) && is_scalar( $object[ $field ] ) ) {
					$parts[] = trim( (string) $object[ $field ] );
				}
			}
			$text = preg_replace( '/[<>={}]/', '', wp_strip_all_tags( implode( ' ', array_filter( $parts ) ) ) );
			$text = trim( (string) $text );

			return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, 60 ) : substr( $text, 0, 60 );
		}

		private function money( $amount ) {
			return number_format( (float) $amount, wc_get_price_decimals(), '.', '' );
		}

		/**
		 * Two requests about the same order are processed one after the other.
		 *
		 * @param int $order_id
		 * @return bool
		 */
		private function acquire_lock( $order_id ) {
			$name = ZRU_WOO_Lock::acquire( $order_id );
			if ( false === $name ) {
				return false;
			}
			$this->lock_name = $name;

			return true;
		}

		private function release_lock() {
			ZRU_WOO_Lock::release( $this->lock_name );
			$this->lock_name = null;
		}

		/**
		 * @param int    $code
		 * @param string $message
		 */
		private function respond( $code, $message ) {
			$this->release_lock();
			status_header( $code );
			nocache_headers();
			header( 'Content-Type: text/plain; charset=utf-8' );
			echo esc_html( $message );
			exit;
		}
	}
}
