<?php
/**
 * WooCommerce Subscriptions.
 *
 * WooCommerce Subscriptions owns the calendar and the amounts. The customer
 * authorizes the payment method once, in a Zru authorization whose id is kept
 * in the subscription, and every renewal is a charge of that authorization
 * launched by the shop.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! class_exists( 'ZRU_WOO_Subscriptions' ) ) {
	class ZRU_WOO_Subscriptions {

		/** Subscription meta: Zru authorization charged on every renewal */
		const META_AUTHORIZATION = '_zru_authorization_id';
		/** Subscription meta: authorization created to change the payment method, not confirmed yet */
		const META_PENDING_AUTHORIZATION = '_zru_pending_authorization';
		/** Subscription meta: the authorization was removed in Zru and the subscription made manual */
		const META_AUTHORIZATION_REMOVED = '_zru_authorization_removed';
		/** Renewal order meta: "authorization id|time" of a charge whose result is not known yet */
		const META_CHARGE_SENT = '_zru_charge_sent';

		/**
		 * @return bool WooCommerce Subscriptions is active
		 */
		public static function is_active() {
			return function_exists( 'wcs_is_subscription' )
				&& function_exists( 'wcs_order_contains_subscription' )
				&& function_exists( 'wcs_get_subscriptions_for_order' )
				&& function_exists( 'wcs_get_subscriptions' );
		}

		/**
		 * @param mixed $order
		 * @return bool
		 */
		public static function is_subscription( $order ) {
			return self::is_active() && is_object( $order ) && wcs_is_subscription( $order );
		}

		/**
		 * @param WC_Order $order order or subscription
		 * @return bool the payment needs a Zru authorization: the order starts,
		 *              renews, switches or resubscribes a subscription whose
		 *              renewals will be charged automatically
		 */
		public static function needs_authorization( $order ) {
			if ( ! self::is_active() ) {
				return false;
			}
			if ( self::is_subscription( $order ) ) {
				return true;
			}
			if ( function_exists( 'wcs_is_manual_renewal_required' ) && wcs_is_manual_renewal_required() ) {
				return false;
			}

			return wcs_order_contains_subscription( $order, 'any' );
		}

		/**
		 * @param WC_Order $order order or subscription
		 * @return WC_Subscription[] subscriptions related to the order
		 */
		public static function subscriptions_of( $order ) {
			if ( ! self::is_active() || ! is_object( $order ) ) {
				return array();
			}
			if ( wcs_is_subscription( $order ) ) {
				return array( $order->get_id() => $order );
			}

			return wcs_get_subscriptions_for_order( $order, array( 'order_type' => 'any' ) );
		}

		/**
		 * @param string $authorization_id
		 * @return WC_Subscription[] subscriptions whose renewals charge this authorization
		 */
		public static function with_authorization( $authorization_id ) {
			if ( ! self::is_active() || '' === (string) $authorization_id ) {
				return array();
			}

			return wcs_get_subscriptions(
				array(
					'subscriptions_per_page' => -1,
					'subscription_status'    => 'any',
					'meta_query'             => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
						array(
							'key'   => self::META_AUTHORIZATION,
							'value' => (string) $authorization_id,
						),
					),
				)
			);
		}

		/**
		 * The customer has confirmed an authorization when paying an order: it is
		 * from now on the one charged in the renewals of its subscriptions. The
		 * authorization they had before is removed in Zru.
		 *
		 * @param WC_Order $order
		 * @param string   $authorization_id
		 */
		public static function assign_authorization( $order, $authorization_id ) {
			$authorization_id = (string) $authorization_id;
			if ( '' === $authorization_id ) {
				return;
			}

			$replaced = array();
			foreach ( self::subscriptions_of( $order ) as $subscription ) {
				$current = (string) $subscription->get_meta( self::META_AUTHORIZATION );
				if ( $current === $authorization_id ) {
					continue;
				}

				$subscription->update_meta_data( self::META_AUTHORIZATION, $authorization_id );
				if ( 'yes' === $subscription->get_meta( self::META_AUTHORIZATION_REMOVED ) ) {
					/* Made manual when its authorization was removed: automatic again */
					$subscription->delete_meta_data( self::META_AUTHORIZATION_REMOVED );
					$subscription->set_requires_manual_renewal( false );
				}
				$subscription->save();
				$subscription->add_order_note(
					sprintf(
						/* translators: %s: Zru authorization id */
						__( 'Zru: the renewals of this subscription will be charged to the authorization %s.', 'zru-for-woocommerce' ),
						$authorization_id
					)
				);

				if ( '' !== $current ) {
					$replaced[ $current ] = $subscription;
				}
			}

			foreach ( $replaced as $old => $subscription ) {
				self::remove_authorization( (string) $old, $subscription );
			}
		}

		/**
		 * Remove an authorization in Zru, unless a subscription still uses it.
		 *
		 * @param string          $authorization_id
		 * @param WC_Subscription $subscription subscription that stops using it, for the note
		 */
		public static function remove_authorization( $authorization_id, $subscription ) {
			$gateway = ZRU_WOO_Gateway::getInstance();
			if ( '' === (string) $authorization_id || ! $gateway->is_configured() ) {
				return;
			}
			if ( count( self::with_authorization( $authorization_id ) ) > 0 ) {
				return;
			}

			try {
				$gateway->get_client()->Authorization( array( 'id' => $authorization_id ) )->remove();
				$subscription->add_order_note(
					sprintf(
						/* translators: %s: Zru authorization id */
						__( 'Zru: authorization %s removed in Zru.', 'zru-for-woocommerce' ),
						$authorization_id
					)
				);
				$gateway->log( 'info', sprintf( 'authorization %s removed in Zru.', $authorization_id ), $subscription );
			} catch ( \Throwable $e ) {
				$subscription->add_order_note(
					sprintf(
						/* translators: %s: Zru authorization id */
						__( 'Zru: the authorization %s could not be removed in Zru. Remove it from your Zru panel.', 'zru-for-woocommerce' ),
						$authorization_id
					)
				);
				$gateway->log( 'error', sprintf( 'unable to remove the authorization %s (%s).', $authorization_id, $gateway->error_text( $e ) ), $subscription );
			}
		}

		/**
		 * A subscription has been cancelled or has expired, or its payment
		 * method is no longer Zru: its authorization is not needed any more.
		 *
		 * @param WC_Subscription $subscription
		 */
		public static function subscription_ended( $subscription ) {
			if ( ! self::is_subscription( $subscription ) ) {
				return;
			}
			$authorization_id = (string) $subscription->get_meta( self::META_AUTHORIZATION );
			if ( '' === $authorization_id ) {
				return;
			}

			$subscription->delete_meta_data( self::META_AUTHORIZATION );
			$subscription->save();

			self::remove_authorization( $authorization_id, $subscription );
		}

		/**
		 * The payment method of a subscription changes to Zru once the customer
		 * confirms the new authorization, not when they are sent to Zru.
		 *
		 * @param bool   $update
		 * @param string $new_payment_method
		 * @return bool
		 */
		public static function update_payment_via_pay_shortcode( $update, $new_payment_method ) {
			return 'zru' === $new_payment_method ? false : $update;
		}

		/**
		 * The customer has confirmed the authorization created to change the
		 * payment method of a subscription.
		 *
		 * @param WC_Subscription $subscription
		 * @param string          $authorization_id
		 */
		public static function payment_method_changed( $subscription, $authorization_id ) {
			$gateway = ZRU_WOO_Gateway::getInstance();
			$old     = (string) $subscription->get_meta( self::META_AUTHORIZATION );

			$subscription->update_meta_data( self::META_AUTHORIZATION, $authorization_id );
			$subscription->delete_meta_data( self::META_PENDING_AUTHORIZATION );
			if ( 'yes' === $subscription->get_meta( self::META_AUTHORIZATION_REMOVED ) ) {
				$subscription->delete_meta_data( self::META_AUTHORIZATION_REMOVED );
				$subscription->set_requires_manual_renewal( false );
			}
			$subscription->save();

			if ( $gateway->id !== $subscription->get_payment_method() && class_exists( 'WC_Subscriptions_Change_Payment_Gateway' ) ) {
				/* It leaves its own note and tells the previous gateway */
				WC_Subscriptions_Change_Payment_Gateway::update_payment_method( $subscription, $gateway->id );
			}

			$subscription->add_order_note(
				sprintf(
					/* translators: %s: Zru authorization id */
					__( 'Zru: payment method updated by the customer. The renewals will be charged to the authorization %s.', 'zru-for-woocommerce' ),
					$authorization_id
				)
			);
			$gateway->log( 'info', sprintf( 'payment method of the subscription updated (authorization %s).', $authorization_id ), $subscription );

			if ( '' !== $old && $old !== $authorization_id ) {
				self::remove_authorization( $old, $subscription );
			}
		}

		/**
		 * Zru reports that an authorization has been removed (from its panel):
		 * the subscriptions that used it can no longer be charged and become
		 * subscriptions of manual renewal.
		 *
		 * @param string $authorization_id
		 * @return int subscriptions changed
		 */
		public static function authorization_removed( $authorization_id ) {
			$gateway = ZRU_WOO_Gateway::getInstance();
			$changed = 0;

			foreach ( self::with_authorization( $authorization_id ) as $subscription ) {
				$subscription->delete_meta_data( self::META_AUTHORIZATION );
				$subscription->update_meta_data( self::META_AUTHORIZATION_REMOVED, 'yes' );
				$subscription->set_requires_manual_renewal( true );
				$subscription->save();
				$subscription->add_order_note(
					sprintf(
						/* translators: %s: Zru authorization id */
						__( 'Zru: the authorization %s has been removed in Zru. The renewals can no longer be charged automatically: the subscription is now of manual renewal.', 'zru-for-woocommerce' ),
						$authorization_id
					)
				);
				$gateway->log( 'warning', sprintf( 'authorization %s removed in Zru: subscription changed to manual renewal.', $authorization_id ), $subscription );
				$changed++;
			}

			return $changed;
		}

		/* ----------------------------------------------------------------
		 * Renewals
		 * ------------------------------------------------------------- */

		/**
		 * @param WC_Order $order renewal order
		 * @return string authorization of the charge sent for this order whose
		 *                result is not known yet, '' when there is none
		 */
		public static function charge_sent( $order ) {
			$parts = explode( '|', (string) $order->get_meta( self::META_CHARGE_SENT ) );

			return 2 === count( $parts ) ? (string) $parts[0] : '';
		}

		/**
		 * @param string $sale_id
		 * @param int    $order_id order the sale is being registered in
		 * @return bool the sale is already the payment of another order
		 */
		public static function sale_in_use( $sale_id, $order_id ) {
			if ( '' === (string) $sale_id ) {
				return false;
			}
			$ids = wc_get_orders(
				array(
					'transaction_id' => (string) $sale_id,
					'limit'          => 2,
					'return'         => 'ids',
					'type'           => 'shop_order',
					'status'         => 'any',
				)
			);

			return count( array_diff( array_map( 'intval', (array) $ids ), array( (int) $order_id ) ) ) > 0;
		}

		/**
		 * A renewal is due ("woocommerce_scheduled_subscription_payment_zru"):
		 * charge the authorization of the subscription.
		 *
		 * Zru sends the notification of the charge before answering the call,
		 * so no lock is held during the call and the order is read again after
		 * it. An accepted charge without a sale id is an asynchronous one: the
		 * order stays pending until its notification arrives.
		 *
		 * @param float    $amount
		 * @param WC_Order $renewal_order
		 */
		public static function scheduled_payment( $amount, $renewal_order ) {
			$gateway = ZRU_WOO_Gateway::getInstance();
			$order   = is_object( $renewal_order ) ? wc_get_order( $renewal_order->get_id() ) : wc_get_order( $renewal_order );
			if ( ! $order || $gateway->id !== $order->get_payment_method() || ! $order->needs_payment() ) {
				return;
			}

			/* A charge of this order is waiting for its notification: charging
			   again could charge the customer twice */
			if ( '' !== self::charge_sent( $order ) && ! $order->has_status( 'failed' ) ) {
				$gateway->log( 'warning', 'renewal not charged again: a charge was already sent and its result is not known yet.', $order );
				return;
			}

			$authorization_id = '';
			foreach ( self::subscriptions_of( $order ) as $subscription ) {
				$authorization_id = (string) $subscription->get_meta( self::META_AUTHORIZATION );
				if ( '' !== $authorization_id ) {
					break;
				}
			}
			if ( '' === $authorization_id || ! $gateway->is_configured() ) {
				$order->update_status( 'failed', __( 'Zru: the renewal has not been charged: the subscription has no Zru authorization.', 'zru-for-woocommerce' ) );
				$gateway->log( 'error', 'renewal not charged: the subscription has no Zru authorization or the plugin configuration is incomplete.', $order );
				return;
			}

			$decimals = wc_get_price_decimals();
			$total    = round( (float) $order->get_total(), $decimals );

			$order->update_meta_data( self::META_CHARGE_SENT, $authorization_id . '|' . time() );
			$order->save_meta_data();

			$result  = null;
			$error   = '';
			$unknown = false;
			try {
				$result = $gateway->get_client()->Authorization( array( 'id' => $authorization_id ) )->charge(
					array(
						'amount'    => $total,
						'charge_id' => (string) $order->get_id(),
						'extra'     => ZRU_WOO_Payload::extra( $order, 'authorization' ),
					)
				);
				if ( ! is_object( $result ) || ! isset( $result->success ) || ! $result->success ) {
					$error = trim( wp_strip_all_tags( (string) wp_json_encode( $result ) ) );
					$error = function_exists( 'mb_substr' ) ? mb_substr( $error, 0, 300 ) : substr( $error, 0, 300 );
				}
			} catch ( \Throwable $e ) {
				$error = $gateway->error_text( $e );
				/* No answer from Zru: the charge may have been made */
				$unknown = 0 === strpos( (string) $e->getMessage(), 'Connection error' );
			}

			$lock = ZRU_WOO_Lock::acquire( $order->get_id() );

			/* Read again what the notification may have written meanwhile */
			$order->read_meta_data( true );
			if ( '' === self::charge_sent( $order ) ) {
				/* The notification has already registered the result */
				ZRU_WOO_Lock::release( $lock );
				return;
			}

			$amount_text = number_format( $total, $decimals, '.', '' );
			$sale_id     = is_object( $result ) && isset( $result->sale_id ) && is_scalar( $result->sale_id ) ? sanitize_text_field( (string) $result->sale_id ) : '';

			if ( '' !== $error && $unknown ) {
				$order->add_order_note(
					sprintf(
						/* translators: 1: amount, 2: error */
						__( 'Zru: the charge of %1$s was sent but Zru did not answer (%2$s). The order stays pending until Zru confirms the payment. Check it in your Zru panel before charging again.', 'zru-for-woocommerce' ),
						$amount_text,
						$error
					)
				);
				$gateway->log( 'error', sprintf( 'charge of %s to the authorization %s without answer (%s): order left pending.', $amount_text, $authorization_id, $error ), $order );
			} elseif ( '' !== $error ) {
				$order->delete_meta_data( self::META_CHARGE_SENT );
				$order->save_meta_data();
				$order->update_status(
					'failed',
					sprintf(
						/* translators: 1: amount, 2: error returned by Zru */
						__( 'Zru: the charge of %1$s has been rejected: %2$s.', 'zru-for-woocommerce' ),
						$amount_text,
						$error
					)
				);
				$gateway->log( 'error', sprintf( 'charge of %s to the authorization %s rejected (%s).', $amount_text, $authorization_id, $error ), $order );
			} elseif ( '' !== $sale_id && ! self::sale_in_use( $sale_id, $order->get_id() ) ) {
				self::register_renewal_payment( $order, $authorization_id, $sale_id, $total, '', '' );
			} else {
				$order->add_order_note(
					sprintf(
						/* translators: %s: amount */
						__( 'Zru: charge of %s accepted. The order stays pending until Zru confirms the payment.', 'zru-for-woocommerce' ),
						$amount_text
					)
				);
				$gateway->log( 'info', sprintf( 'charge of %s to the authorization %s accepted without a sale id: waiting for the notification.', $amount_text, $authorization_id ), $order );
			}

			ZRU_WOO_Lock::release( $lock );
		}

		/**
		 * Register the payment of a renewal order, from the answer of the
		 * charge or from its notification.
		 *
		 * @param WC_Order $order
		 * @param string   $authorization_id
		 * @param string   $sale_id
		 * @param float    $amount
		 * @param string   $method payment method, when known
		 * @param string   $card   card, when known
		 */
		public static function register_renewal_payment( $order, $authorization_id, $sale_id, $amount, $method, $card ) {
			$gateway     = ZRU_WOO_Gateway::getInstance();
			$amount_text = number_format( (float) $amount, wc_get_price_decimals(), '.', '' );

			if ( '' !== $method ) {
				/* translators: %s: payment method used by the customer (Bizum, Visa...) */
				$order->set_payment_method_title( sprintf( __( 'Zru (%s)', 'zru-for-woocommerce' ), $method ) );
			}
			$order->delete_meta_data( self::META_CHARGE_SENT );
			$order->update_meta_data( '_zru_transaction_id', $authorization_id );
			$order->update_meta_data( '_zru_sale_id', $sale_id );
			$order->update_meta_data( '_zru_paid_amount', $amount_text );

			$order->add_order_note(
				sprintf(
					/* translators: 1: Zru authorization id, 2: Zru sale id, 3: payment method, 4: card */
					__( 'Zru renewal payment completed. Authorization ID: %1$s. Sale ID: %2$s. Payment method: %3$s. Card: %4$s.', 'zru-for-woocommerce' ),
					$authorization_id,
					$sale_id,
					'' !== $method ? $method : '-',
					'' !== $card ? $card : '-'
				)
			);
			$order->payment_complete( $sale_id );

			if ( 'Y' === $gateway->set_completed ) {
				$order->update_status( 'completed' );
			}

			$gateway->log( 'info', sprintf( 'renewal payment completed (authorization %s, sale %s, paid %s).', $authorization_id, $sale_id, $amount_text ), $order );
		}
	}
}
