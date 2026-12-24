<?php
/**
 * Builds the data sent to Zru for an order: the detail of the order
 * (products, shipping, discounts) and the "extra" field.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! class_exists( 'ZRU_WOO_Payload' ) ) {
	class ZRU_WOO_Payload {

		/** Longest text Zru takes for a name or a description */
		const MAX_TEXT = 100;

		/** Languages of the Zru payment page */
		const LANGUAGES = array( 'es', 'en', 'pt', 'ca', 'de', 'it', 'fr', 'gl', 'eu' );

		/**
		 * Detail of the order: every product with its quantity, price (tax
		 * included) and SKU, plus shipping and discounts, so the total computed
		 * by Zru is the order total to the cent.
		 *
		 * @param WC_Order $order
		 * @return array|null keys of the transaction (products, shipping_value...),
		 *                    or null when the detail cannot be made to match the total
		 */
		public static function order_detail( $order ) {
			$products     = array();
			$items_minor  = 0;
			$coupon_minor = 0;

			foreach ( $order->get_items( 'line_item' ) as $item ) {
				$quantity = (float) $item->get_quantity();
				if ( $quantity <= 0 ) {
					continue;
				}
				/* Price before discounts: the discounts go in coupon_value */
				$line_minor = self::to_minor( (float) $item->get_subtotal() + (float) $item->get_subtotal_tax() );
				if ( $line_minor < 0 ) {
					return null;
				}

				$name       = self::text( $item->get_name() );
				$is_integer = floor( $quantity ) === $quantity;
				if ( $is_integer && 0 === $line_minor % (int) $quantity ) {
					$amount      = (int) $quantity;
					$price_minor = intdiv( $line_minor, $amount );
				} else {
					/* The line cannot be split in equal prices: send it as one unit */
					$amount      = 1;
					$price_minor = $line_minor;
					$name        = self::text( self::name_with_quantity( $name, $quantity ) );
				}

				$product = array(
					'name'  => $name,
					'price' => self::from_minor( $price_minor ),
				);
				$wc_product = $item->get_product();
				if ( $wc_product && '' !== (string) $wc_product->get_sku() ) {
					$product['description'] = self::text( $wc_product->get_sku() );
				}

				$products[]   = array(
					'amount'   => $amount,
					'product'  => $product,
					'_minor'   => $price_minor,
					'_name'    => self::text( $item->get_name() ),
					'_quantity' => $quantity,
				);
				$items_minor += $line_minor;
			}

			/* Fees of the order: a line of their own, or a discount when negative */
			foreach ( $order->get_items( 'fee' ) as $fee ) {
				$fee_minor = self::to_minor( (float) $fee->get_total() + (float) $fee->get_total_tax() );
				if ( $fee_minor > 0 ) {
					$products[]   = array(
						'amount'    => 1,
						'product'   => array(
							'name'  => self::text( $fee->get_name() ),
							'price' => self::from_minor( $fee_minor ),
						),
						'_minor'    => $fee_minor,
						'_name'     => self::text( $fee->get_name() ),
						'_quantity' => 1.0,
					);
					$items_minor += $fee_minor;
				} elseif ( $fee_minor < 0 ) {
					$coupon_minor += -$fee_minor;
				}
			}

			$shipping_minor = self::to_minor( (float) $order->get_shipping_total() + (float) $order->get_shipping_tax() );
			$coupon_minor  += self::to_minor( (float) $order->get_discount_total() + (float) $order->get_discount_tax() );
			$total_minor    = self::to_minor( (float) $order->get_total() );

			if ( empty( $products ) || $shipping_minor < 0 || $coupon_minor < 0 || $total_minor <= 0 ) {
				return null;
			}

			/* Rounding differences (or amounts added to the order by other
			   plugins) are absorbed by the last line, or by the discount */
			$residual = $total_minor - ( $items_minor + $shipping_minor - $coupon_minor );
			if ( 0 !== $residual ) {
				$last       = count( $products ) - 1;
				$line_minor = $products[ $last ]['_minor'] * $products[ $last ]['amount'];
				if ( $line_minor + $residual > 0 ) {
					if ( $products[ $last ]['amount'] > 1 ) {
						$products[ $last ]['product']['name'] = self::text(
							self::name_with_quantity( $products[ $last ]['_name'], $products[ $last ]['_quantity'] )
						);
					}
					$products[ $last ]['amount']           = 1;
					$products[ $last ]['_minor']           = $line_minor + $residual;
					$products[ $last ]['product']['price'] = self::from_minor( $line_minor + $residual );
				} elseif ( $residual < 0 ) {
					$coupon_minor += -$residual;
				} else {
					return null;
				}
			}

			/* Final check: what Zru will add up must be the order total */
			$sum = $shipping_minor - $coupon_minor;
			foreach ( $products as $index => $entry ) {
				$sum += $entry['_minor'] * $entry['amount'];
				unset( $products[ $index ]['_minor'], $products[ $index ]['_name'], $products[ $index ]['_quantity'] );
			}
			if ( $sum !== $total_minor ) {
				return null;
			}

			$detail = array( 'products' => $products );

			if ( $shipping_minor > 0 ) {
				$detail['shipping_value'] = self::from_minor( $shipping_minor );
				$shipping_name            = self::text( $order->get_shipping_method() );
				if ( '' !== $shipping_name ) {
					$detail['shipping_name'] = $shipping_name;
				}
			}

			if ( $coupon_minor > 0 ) {
				$detail['coupon_value'] = self::from_minor( $coupon_minor );
				$codes                  = $order->get_coupon_codes();
				if ( ! empty( $codes ) ) {
					$detail['coupon_name'] = self::text( implode( ', ', array_unique( $codes ) ) );
				}
			}

			return $detail;
		}

		/**
		 * The whole order as a single line: used when the detail cannot be sent.
		 *
		 * @param WC_Order $order
		 * @return array
		 */
		public static function order_single_line( $order ) {
			return array(
				'products' => array(
					array(
						'amount'  => 1,
						'product' => array(
							/* translators: %s: order number */
							'name'  => self::text( sprintf( __( 'Payment of order %s', 'zru-for-woocommerce' ), $order->get_order_number() ) ),
							'price' => self::from_minor( self::to_minor( (float) $order->get_total() ) ),
						),
					),
				),
			);
		}

		/**
		 * "extra" field: customer and address data, name and version of the
		 * plugin, plus the values added by third parties with the
		 * zru_extra_values filter.
		 *
		 * @param WC_Order $order
		 * @param string   $type transaction, subscription or authorization
		 * @return array
		 */
		public static function extra( $order, $type ) {
			$first_name = trim( (string) $order->get_billing_first_name() );
			$last_name  = trim( (string) $order->get_billing_last_name() );
			if ( '' === $last_name ) {
				$parts = preg_split( '/\s+/', $first_name, 2 );
				if ( is_array( $parts ) && count( $parts ) > 1 ) {
					list( $first_name, $last_name ) = $parts;
				} else {
					$last_name = $first_name;
				}
			}

			$country = (string) $order->get_billing_country();
			$extra   = array(
				'email'                => (string) $order->get_billing_email(),
				'first_name'           => $first_name,
				'last_name'            => $last_name,
				'user_id'              => (string) $order->get_user_id(),
				'phone_number'         => preg_replace( '/\D/', '', (string) $order->get_billing_phone() ),
				'country'              => $country,
				'billing_street_name'  => trim( $order->get_billing_address_1() . ' ' . $order->get_billing_address_2() ),
				'billing_postal_code'  => (string) $order->get_billing_postcode(),
				'billing_country_code' => $country,
				'billing_city'         => (string) $order->get_billing_city(),
				'billing_province'     => self::state_name( $country, $order->get_billing_state() ),
			);

			if ( $order->has_shipping_address() ) {
				$shipping_country                = (string) $order->get_shipping_country();
				$extra['shipping_street_name']   = trim( $order->get_shipping_address_1() . ' ' . $order->get_shipping_address_2() );
				$extra['shipping_postal_code']   = (string) $order->get_shipping_postcode();
				$extra['shipping_country_code']  = $shipping_country;
				$extra['shipping_city']          = (string) $order->get_shipping_city();
				$extra['shipping_province']      = self::state_name( $shipping_country, $order->get_shipping_state() );
			}

			$extra['zru_lib'] = array(
				'name'    => 'woocommerce',
				'version' => ZRU_WOO_Plugin::$version,
			);

			/**
			 * Add your own values to the "extra" field sent to Zru.
			 *
			 * Return the array of values with yours added. A value can be
			 * anything that can be encoded as JSON. The keys already set by the
			 * plugin cannot be overridden, and only "extra" can be changed.
			 *
			 * @since 1.1.0
			 * @param array    $values values added by third parties so far
			 * @param string   $type   'transaction', 'subscription' or 'authorization'
			 * @param WC_Order $order  order being paid
			 * @param array    $extra  values set by the plugin (read-only)
			 */
			$values = apply_filters( 'zru_extra_values', array(), $type, $order, $extra );
			if ( ! is_array( $values ) ) {
				return $extra;
			}

			foreach ( $values as $key => $value ) {
				$key = (string) $key;
				if ( '' === $key || array_key_exists( $key, $extra ) ) {
					continue;
				}
				if ( false === wp_json_encode( $value ) ) {
					continue;
				}
				$extra[ $key ] = $value;
			}

			return $extra;
		}

		/**
		 * Language of the payment page: the one the customer is browsing the
		 * shop in, when Zru has it.
		 *
		 * @return string|null
		 */
		public static function language() {
			$locale   = function_exists( 'determine_locale' ) ? determine_locale() : get_locale();
			$language = strtolower( substr( (string) $locale, 0, 2 ) );

			return in_array( $language, self::LANGUAGES, true ) ? $language : null;
		}

		/**
		 * @param float $amount
		 * @return int amount in the smallest unit of the shop prices
		 */
		public static function to_minor( $amount ) {
			return (int) round( (float) $amount * pow( 10, wc_get_price_decimals() ) );
		}

		/**
		 * @param int $minor
		 * @return float
		 */
		public static function from_minor( $minor ) {
			$decimals = wc_get_price_decimals();

			return round( $minor / pow( 10, $decimals ), $decimals );
		}

		/**
		 * @param string $name
		 * @param float  $quantity
		 * @return string
		 */
		private static function name_with_quantity( $name, $quantity ) {
			$suffix = ' × ' . ( floor( $quantity ) === $quantity ? (string) (int) $quantity : (string) $quantity );

			return self::cut( $name, self::MAX_TEXT - self::length( $suffix ) ) . $suffix;
		}

		/**
		 * @param string $country
		 * @param string $state
		 * @return string name of the state, or its code when the name is unknown
		 */
		private static function state_name( $country, $state ) {
			$state = (string) $state;
			if ( '' === $state || '' === (string) $country ) {
				return $state;
			}
			$states = WC()->countries->get_states( $country );

			return is_array( $states ) && isset( $states[ $state ] )
				? html_entity_decode( (string) $states[ $state ], ENT_QUOTES, 'UTF-8' )
				: $state;
		}

		/**
		 * @param string $text
		 * @return string plain text, no longer than Zru takes
		 */
		private static function text( $text ) {
			$text = html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES, 'UTF-8' );

			return self::cut( trim( $text ), self::MAX_TEXT );
		}

		private static function cut( $text, $length ) {
			return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $length ) : substr( $text, 0, $length );
		}

		private static function length( $text ) {
			return function_exists( 'mb_strlen' ) ? mb_strlen( $text ) : strlen( $text );
		}
	}
}
