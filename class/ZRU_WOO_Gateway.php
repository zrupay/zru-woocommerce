<?php
/**
 * Zru payment gateway for WooCommerce.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! class_exists( 'ZRU_WOO_Gateway' ) ) {
	class ZRU_WOO_Gateway extends WC_Payment_Gateway {

		const WAY_REDIRECT = 'redirect';
		const WAY_IFRAME   = 'iframe';

		/** Order meta: refund sent to Zru whose notification has not arrived yet */
		const META_PENDING_REFUND = '_zru_pending_refund';
		/** Order meta: refund sent to Zru and confirmed by its notification */
		const META_CONFIRMED_REFUND = '_zru_confirmed_refund';

		/**
		 * @var ZRU_WOO_Gateway
		 */
		protected static $instance = null;

		public $key;
		public $secret_key;
		public $way;
		public $set_completed;
		public $notify_url;

		public function __construct() {
			$this->id                 = 'zru';
			$this->icon               = ZRU_WOO_GATEWAY_URL . '/assets/images/icons/zru.png';
			$this->has_fields         = false;
			$this->method_title       = __( 'Zru', 'zru-for-woocommerce' );
			$this->method_description = __( 'Accept all payment methods using a single platform in WooCommerce.', 'zru-for-woocommerce' );

			$this->init_form_fields();
			$this->init_settings();

			$this->enabled       = $this->get_option( 'enabled' );
			$this->key           = trim( (string) $this->get_option( 'key' ) );
			$this->secret_key    = trim( (string) $this->get_option( 'secret_key' ) );
			$this->title         = $this->get_option( 'title' );
			$this->description   = $this->get_option( 'description' );
			$this->way           = $this->get_option( 'way', self::WAY_REDIRECT );
			$this->set_completed = $this->get_option( 'set_completed', 'N' );
			$this->icon          = $this->get_option( 'icon', $this->icon );

			$this->supports = array( 'products', 'subscriptions', 'refunds' );

			$this->notify_url = add_query_arg( 'wc-api', 'ZRU_WOO_Gateway', home_url( '/' ) );
		}

		/**
		 * @return ZRU_WOO_Gateway
		 */
		public static function getInstance() {
			if ( is_null( self::$instance ) ) {
				self::$instance = new self();
			}
			return self::$instance;
		}

		public function init_form_fields() {
			$this->form_fields = include __DIR__ . '/ZRU_WOO_Gateway/form_fields.php';
		}

		/**
		 * Add the gateway to WooCommerce ("woocommerce_payment_gateways" filter).
		 *
		 * @param array $methods
		 * @return array
		 */
		public function add_zru_gateway( $methods ) {
			$methods[] = $this;
			return $methods;
		}

		public function is_enabled() {
			return 'yes' === $this->enabled;
		}

		/**
		 * @return bool both keys of the Zru environment are set
		 */
		public function is_configured() {
			return '' !== $this->key && '' !== $this->secret_key;
		}

		public function frontend_is_ready() {
			return $this->is_enabled() && $this->is_configured();
		}

		/**
		 * The payment method is only offered when both keys are set.
		 */
		public function is_available() {
			return parent::is_available() && $this->is_configured();
		}

		/**
		 * The order screen of the dashboard shows the title of the gateway, not
		 * the one stored in the order: give it the title of the order being
		 * viewed, "Zru (payment method)".
		 *
		 * @return string
		 */
		public function get_title() {
			global $theorder;

			if ( is_admin() && $theorder instanceof WC_Order && $this->id === $theorder->get_payment_method() ) {
				$title = (string) $theorder->get_payment_method_title();
				if ( '' !== $title ) {
					return $title;
				}
			}

			return parent::get_title();
		}

		/**
		 * @return ZRU\ZRUClient
		 */
		public function get_client() {
			return new ZRU\ZRUClient( $this->key, $this->secret_key );
		}

		/**
		 * Write to the WooCommerce logs (WooCommerce > Status > Logs, source "zru").
		 *
		 * @param string        $level debug, info, warning, error or critical
		 * @param string        $message
		 * @param WC_Order|null $order
		 */
		public function log( $level, $message, $order = null ) {
			try {
				if ( $order instanceof WC_Order ) {
					$message = sprintf( 'Order %s: %s', $order->get_id(), $message );
				}
				wc_get_logger()->log( $level, wp_strip_all_tags( (string) $message ), array( 'source' => 'zru' ) );
			} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
				/* A logging failure must never change what the plugin does */
			}
		}

		/* ----------------------------------------------------------------
		 * Settings
		 * ------------------------------------------------------------- */

		public function admin_options() {
			?>
			<h3><?php esc_html_e( 'Zru', 'zru-for-woocommerce' ); ?></h3>
			<p><?php echo esc_html( $this->method_description ); ?></p>

			<table class="form-table">
				<?php $this->generate_settings_html(); ?>
			</table>
			<?php
		}

		/**
		 * Public key: saved without surrounding spaces.
		 */
		public function validate_key_field( $key, $value ) {
			return trim( sanitize_text_field( wp_unslash( (string) $value ) ) );
		}

		/**
		 * Image of the payment method: a URL or nothing.
		 */
		public function validate_icon_field( $key, $value ) {
			return esc_url_raw( trim( wp_unslash( (string) $value ) ) );
		}

		/**
		 * The secret key is write-only: the stored value is never sent to the
		 * browser, the input is always rendered empty.
		 */
		public function generate_secret_key_html( $key, $data ) {
			$field_key = $this->get_field_key( $key );
			$data      = wp_parse_args(
				$data,
				array(
					'title'             => '',
					'disabled'          => false,
					'class'             => '',
					'css'               => '',
					'placeholder'       => '',
					'desc_tip'          => false,
					'description'       => '',
					'custom_attributes' => array(),
				)
			);

			$has_key             = '' !== (string) $this->get_option( $key );
			$data['placeholder'] = $has_key
				? __( 'Secret key saved (leave blank to keep it)', 'zru-for-woocommerce' )
				: __( 'Enter the secret key', 'zru-for-woocommerce' );

			ob_start();
			?>
			<tr valign="top">
				<th scope="row" class="titledesc">
					<label for="<?php echo esc_attr( $field_key ); ?>"><?php echo wp_kses_post( $data['title'] ); ?> <?php echo $this->get_tooltip_html( $data ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></label>
				</th>
				<td class="forminp">
					<fieldset>
						<legend class="screen-reader-text"><span><?php echo wp_kses_post( $data['title'] ); ?></span></legend>
						<input class="input-text regular-input <?php echo esc_attr( $data['class'] ); ?>" type="password" name="<?php echo esc_attr( $field_key ); ?>" id="<?php echo esc_attr( $field_key ); ?>" style="<?php echo esc_attr( $data['css'] ); ?>" value="" placeholder="<?php echo esc_attr( $data['placeholder'] ); ?>" autocomplete="new-password" <?php disabled( $data['disabled'], true ); ?> <?php echo $this->get_custom_attribute_html( $data ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> />
						<?php echo $this->get_description_html( $data ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					</fieldset>
				</td>
			</tr>
			<?php

			return ob_get_clean();
		}

		/**
		 * An empty secret key keeps the stored one; any other value replaces it.
		 */
		public function validate_secret_key_field( $key, $value ) {
			$value = is_null( $value ) ? '' : trim( wp_unslash( (string) $value ) );
			if ( '' === $value ) {
				return (string) $this->get_option( $key );
			}

			return $value;
		}

		/* ----------------------------------------------------------------
		 * Payment
		 * ------------------------------------------------------------- */

		/**
		 * Called by the WooCommerce checkout when Zru is the selected method.
		 *
		 * @param int $order_id
		 * @return array
		 */
		public function process_payment( $order_id ) {
			$order = wc_get_order( $order_id );
			if ( ! $order ) {
				wc_add_notice( $this->payment_error_message(), 'error' );
				return array( 'result' => 'failure' );
			}

			if ( self::WAY_IFRAME === $this->way ) {
				/* The payment page is shown in the "pay for order" page */
				return array(
					'result'   => 'success',
					'redirect' => $order->get_checkout_payment_url( true ),
				);
			}

			$payment = $this->create_payment( $order );
			$url     = $payment ? $payment->getPayUrl() : '';
			if ( ! $url ) {
				wc_add_notice( $this->payment_error_message(), 'error' );
				return array( 'result' => 'failure' );
			}

			return array(
				'result'   => 'success',
				'redirect' => $url,
			);
		}

		/**
		 * "Pay for order" page (iframe mode): show the Zru payment page.
		 *
		 * @param int $order_id
		 */
		public function receipt_page( $order_id ) {
			$order = wc_get_order( $order_id );
			if ( ! $order || ! $order->needs_payment() ) {
				return;
			}

			$payment = $this->create_payment( $order );
			$url     = $payment ? $payment->getIframeUrl() : '';
			if ( ! $url ) {
				echo '<p class="woocommerce-error">' . esc_html( $this->payment_error_message() ) . '</p>';
				return;
			}

			echo '<iframe allow="payment *" sandbox="allow-forms allow-popups allow-same-origin allow-scripts allow-top-navigation allow-popups-to-escape-sandbox" src="' . esc_url( $url ) . '" frameBorder="0" style="width: 100%; height: 700px"></iframe>';
		}

		private function payment_error_message() {
			return __( 'There was an error while processing the payment. Please try again or choose another payment method.', 'zru-for-woocommerce' );
		}

		/**
		 * Create the payment in Zru: a transaction or, for an order with a
		 * subscription, a subscription.
		 *
		 * @param WC_Order $order
		 * @return object|null object with getPayUrl() and getIframeUrl(), null on error
		 */
		private function create_payment( $order ) {
			if ( ! $this->is_configured() ) {
				$this->log( 'error', 'unable to create the payment: the plugin configuration is incomplete.', $order );
				return null;
			}

			$zru = $this->get_client();

			if ( class_exists( 'WC_Subscriptions_Order' ) && WC_Subscriptions_Order::order_contains_subscription( $order->get_id() ) ) {
				try {
					return $this->process_subscription_payment( $zru, $order );
				} catch ( \Throwable $e ) {
					$this->log( 'error', sprintf( 'unable to create the subscription (%s).', $this->error_text( $e ) ), $order );
					return null;
				}
			}

			return $this->process_regular_payment( $zru, $order );
		}

		/**
		 * Fields shared by transactions and subscriptions.
		 *
		 * @param WC_Order $order
		 * @param string   $type
		 * @return array
		 */
		private function base_payload( $order, $type ) {
			$payload = array(
				'order_id'   => (string) $order->get_id(),
				'currency'   => $order->get_currency(),
				'return_url' => $this->get_return_url( $order ),
				/* Back to the checkout: the order stays pending and can be paid again */
				'cancel_url' => wc_get_checkout_url(),
				'notify_url' => $this->notify_url,
				'extra'      => ZRU_WOO_Payload::extra( $order, $type ),
			);

			$language = ZRU_WOO_Payload::language();
			if ( null !== $language ) {
				$payload['language'] = $language;
			}

			return $payload;
		}

		/**
		 * Create the Zru transaction of an order.
		 *
		 * @param ZRU\ZRUClient $zru
		 * @param WC_Order      $order
		 * @return object|null
		 */
		public function process_regular_payment( $zru, $order ) {
			$base   = $this->base_payload( $order, 'transaction' );
			$detail = ZRU_WOO_Payload::order_detail( $order );

			if ( null === $detail ) {
				/* An order whose lines cannot be made to add up to its total */
				$this->log( 'warning', 'the order detail does not match the order total: the order is sent to Zru as a single line.', $order );
				$detail = ZRU_WOO_Payload::order_single_line( $order );
			}

			try {
				$transaction = $zru->Transaction( array_merge( $base, $detail ) );
				$transaction->save();
				return $transaction;
			} catch ( \Throwable $e ) {
				$this->log( 'error', sprintf( 'unable to create the transaction (%s).', $this->error_text( $e ) ), $order );
				return null;
			}
		}

		/**
		 * Create the Zru subscription of an order with a WooCommerce subscription.
		 *
		 * @param ZRU\ZRUClient $zru
		 * @param WC_Order      $order
		 * @return object
		 */
		public function process_subscription_payment( $zru, $order ) {
			$units = array(
				'day'   => 'D',
				'week'  => 'W',
				'month' => 'M',
				'year'  => 'Y',
			);
			$period = strtolower( (string) WC_Subscriptions_Order::get_subscription_period( $order ) );

			$payload         = $this->base_payload( $order, 'subscription' );
			$payload['plan'] = array(
				/* translators: %s: order number */
				'name'      => sprintf( __( 'Subscription of order %s', 'zru-for-woocommerce' ), $order->get_order_number() ),
				'price'     => WC_Subscriptions_Order::get_total_initial_payment( $order ),
				'duration'  => WC_Subscriptions_Order::get_subscription_interval( $order ),
				'unit'      => isset( $units[ $period ] ) ? $units[ $period ] : 'M',
				'recurring' => true,
			);

			$subscription = $zru->Subscription( $payload );
			$subscription->save();

			return $subscription;
		}

		/**
		 * @param \Throwable $e
		 * @return string error of a call to Zru, short enough for a log or a notice
		 */
		private function error_text( $e ) {
			$text = $e instanceof ZRU\ZRUError ? (string) $e->getMessage() . ' ' . wp_json_encode( $e->getJsonBody() ) : (string) $e->getMessage();
			$text = trim( wp_strip_all_tags( $text ) );

			return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, 300 ) : substr( $text, 0, 300 );
		}

		/* ----------------------------------------------------------------
		 * Refunds
		 * ------------------------------------------------------------- */

		/**
		 * Refund a payment in Zru from the WooCommerce refund tool.
		 *
		 * WooCommerce has already created its refund when this is called, and
		 * deletes it when an error is returned. Zru then sends a sale_refund
		 * notification: a mark left in the order before the call tells that
		 * notification the refund is already registered in WooCommerce.
		 *
		 * @param int        $order_id
		 * @param float|null $amount
		 * @param string     $reason
		 * @return bool|WP_Error
		 */
		public function process_refund( $order_id, $amount = null, $reason = '' ) {
			$order = wc_get_order( $order_id );
			if ( ! $order ) {
				return new WP_Error( 'zru_refund_error', __( 'The refund has not been sent to Zru: the order does not exist.', 'zru-for-woocommerce' ) );
			}
			if ( ! $this->is_configured() ) {
				return new WP_Error( 'zru_refund_error', __( 'The refund has not been sent to Zru: the plugin configuration is incomplete.', 'zru-for-woocommerce' ) );
			}

			$sale_id = (string) $order->get_transaction_id();
			if ( '' === $sale_id ) {
				return new WP_Error( 'zru_refund_error', __( 'The refund has not been sent to Zru: the order has no Zru payment.', 'zru-for-woocommerce' ) );
			}

			$decimals = wc_get_price_decimals();
			$amount   = round( (float) $amount, $decimals );
			if ( $amount <= 0 ) {
				return new WP_Error( 'zru_refund_error', __( 'The refund has not been sent to Zru: the amount is not valid.', 'zru-for-woocommerce' ) );
			}
			$amount_text = number_format( $amount, $decimals, '.', '' );

			/* Mark saved before the call: the notification arrives before the answer */
			$token = wp_generate_uuid4();
			$order->add_meta_data( self::META_PENDING_REFUND, $token . '|' . $amount_text . '|' . time(), false );
			$order->save_meta_data();

			$error = '';
			try {
				$result = $this->get_client()->Sale( array( 'id' => $sale_id ) )->refund( array( 'amount' => $amount ) );
				if ( is_object( $result ) && isset( $result->success ) && ! $result->success ) {
					$error = trim( wp_strip_all_tags( (string) wp_json_encode( $result ) ) );
					$error = function_exists( 'mb_substr' ) ? mb_substr( $error, 0, 300 ) : substr( $error, 0, 300 );
				}
			} catch ( \Throwable $e ) {
				$error = $this->error_text( $e );
			}

			/* Read again what the notification may have written meanwhile */
			$order->read_meta_data( true );
			$confirmed = $this->take_refund_mark( $order, self::META_CONFIRMED_REFUND, $token );

			if ( '' !== $error && ! $confirmed ) {
				$this->take_refund_mark( $order, self::META_PENDING_REFUND, $token );
				$this->log( 'error', sprintf( 'Zru rejected the refund of %s of the sale %s (%s).', $amount_text, $sale_id, $error ), $order );

				return new WP_Error(
					'zru_refund_error',
					sprintf(
						/* translators: 1: amount, 2: error returned by Zru */
						__( 'Zru has rejected the refund of %1$s: %2$s. No money has been refunded.', 'zru-for-woocommerce' ),
						$amount_text,
						$error
					)
				);
			}

			if ( '' !== $error ) {
				$this->log( 'warning', sprintf( 'the refund call of %s failed (%s) but Zru confirmed the refund with its notification.', $amount_text, $error ), $order );
			}

			$order->add_order_note(
				sprintf(
					/* translators: 1: amount, 2: Zru sale id */
					__( 'Zru: refund of %1$s sent to Zru (sale %2$s).', 'zru-for-woocommerce' ),
					$amount_text,
					$sale_id
				)
			);
			$this->log( 'info', sprintf( 'refund of %s sent to Zru (sale %s).', $amount_text, $sale_id ), $order );

			return true;
		}

		/**
		 * Remove from the order the refund mark of a token.
		 *
		 * @param WC_Order $order
		 * @param string   $meta_key
		 * @param string   $token
		 * @return bool the mark existed
		 */
		private function take_refund_mark( $order, $meta_key, $token ) {
			$found = false;
			foreach ( $order->get_meta( $meta_key, false ) as $meta ) {
				if ( 0 === strpos( (string) $meta->value, $token ) ) {
					$order->delete_meta_data_by_mid( $meta->id );
					$found = true;
				}
			}
			if ( $found ) {
				$order->save_meta_data();
			}

			return $found;
		}

		/* ----------------------------------------------------------------
		 * Notifications
		 * ------------------------------------------------------------- */

		/**
		 * Notification sent by Zru ("woocommerce_api_zru_woo_gateway" action).
		 */
		public function check_notification() {
			$handler = new ZRU_WOO_Notification_Handler( $this );
			$handler->handle();
		}
	}
}
