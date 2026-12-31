<?php
/**
 * Plugin Name: Zru for WooCommerce
 * Plugin URI: https://docs.zrupay.com
 * Description: Accept payments in WooCommerce through the payment gateways connected to your Zru account.
 * Author: Zru
 * Author URI: https://www.zrupay.com/
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Version: 1.2.0
 * Requires at least: 6.5
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WC requires at least: 8.2
 * WC tested up to: 11.4
 * Text Domain: zru-for-woocommerce
 * Domain Path: /languages
 *
 * Copyright: (c) 2024-2026 Zru
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 */
use Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'ZRU_WOO_GATEWAY_URL', untrailingslashit( plugins_url( '', __FILE__ ) ) );
define( 'ZRU_WOO_GATEWAY_PATH', untrailingslashit( plugin_dir_path( __FILE__ ) ) );

if ( ! class_exists( 'ZRU_WOO_Plugin' ) ) {
	class ZRU_WOO_Plugin {

		/**
		 * @var ZRU_WOO_Plugin
		 */
		protected static $instance;

		/**
		 * @var string Plugin version, the same as in the header above.
		 */
		public static $version = '1.2.0';

		public static function load_classes() {
			require_once __DIR__ . '/lib/ZRU/ZRUClient.php';

			if ( class_exists( 'WC_Payment_Gateway' ) ) {
				require_once __DIR__ . '/class/ZRU_WOO_Payload.php';
				require_once __DIR__ . '/class/ZRU_WOO_Lock.php';
				require_once __DIR__ . '/class/ZRU_WOO_Subscriptions.php';
				require_once __DIR__ . '/class/ZRU_WOO_Notification_Handler.php';
				require_once __DIR__ . '/class/ZRU_WOO_Gateway.php';
			}
		}

		/**
		 * The gateway is only instantiated when WooCommerce needs it, so its
		 * texts are translated once WordPress has loaded the translations.
		 */
		public function __construct() {
			add_filter(
				'woocommerce_payment_gateways',
				function ( $methods ) {
					return ZRU_WOO_Gateway::getInstance()->add_zru_gateway( $methods );
				}
			);
			add_action(
				'woocommerce_update_options_payment_gateways_zru',
				function () {
					ZRU_WOO_Gateway::getInstance()->process_admin_options();
				}
			);
			add_action(
				'woocommerce_api_zru_woo_gateway',
				function () {
					ZRU_WOO_Gateway::getInstance()->check_notification();
				}
			);
			add_action(
				'woocommerce_receipt_zru',
				function ( $order_id ) {
					ZRU_WOO_Gateway::getInstance()->receipt_page( $order_id );
				}
			);

			/* WooCommerce Subscriptions: these hooks only exist when it is active */
			add_action( 'woocommerce_scheduled_subscription_payment_zru', array( 'ZRU_WOO_Subscriptions', 'scheduled_payment' ), 10, 2 );
			add_action( 'woocommerce_subscription_cancelled_zru', array( 'ZRU_WOO_Subscriptions', 'subscription_ended' ) );
			add_action( 'woocommerce_subscription_expired_zru', array( 'ZRU_WOO_Subscriptions', 'subscription_ended' ) );
			add_filter( 'woocommerce_subscriptions_update_payment_via_pay_shortcode', array( 'ZRU_WOO_Subscriptions', 'update_payment_via_pay_shortcode' ), 10, 2 );

			add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( $this, 'filter_action_links' ), 10, 1 );
		}

		/**
		 * @param array $links
		 * @return array
		 */
		public function filter_action_links( $links ) {
			$additional_links = array(
				'<a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=checkout&section=zru' ) ) . '">' . esc_html__( 'Settings', 'zru-for-woocommerce' ) . '</a>',
			);

			return array_merge( $additional_links, $links );
		}

		/**
		 * Hooked onto "plugins_loaded".
		 *
		 * @return ZRU_WOO_Plugin|false false when WooCommerce is not active
		 */
		public static function init() {
			self::load_classes();
			if ( ! class_exists( 'ZRU_WOO_Gateway' ) ) {
				return false;
			}
			if ( is_null( self::$instance ) ) {
				self::$instance = new self();
			}
			return self::$instance;
		}

		/**
		 * Translations shipped with the plugin (languages folder).
		 */
		public static function load_textdomain() {
			// phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound
			load_plugin_textdomain( 'zru-for-woocommerce', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
		}

		public static function add_woocommerce_blocks_support() {
			if ( ! class_exists( 'Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
				return;
			}

			add_action(
				'woocommerce_blocks_payment_method_type_registration',
				function ( PaymentMethodRegistry $payment_method_registry ) {
					if ( ! self::init() ) {
						return;
					}
					require_once __DIR__ . '/class/ZRU_WOO_Blocks_Support.php';
					$payment_method_registry->register( new ZRU_WOO_Blocks_Support() );
				}
			);
		}

		public static function plugin_dependencies() {
			if ( ! function_exists( 'WC' ) ) {
				add_action( 'admin_notices', array( get_called_class(), 'admin_notice_dependency_error' ) );
			}
		}

		public static function admin_notice_dependency_error() {
			?>
			<div class="notice notice-error is-dismissible">
				<p><?php esc_html_e( 'Zru for WooCommerce requires WooCommerce to be installed and active!', 'zru-for-woocommerce' ); ?></p>
			</div>
			<?php
		}
	}

	add_action( 'init', array( 'ZRU_WOO_Plugin', 'load_textdomain' ), 0 );
	add_action( 'plugins_loaded', array( 'ZRU_WOO_Plugin', 'plugin_dependencies' ) );
	add_action( 'plugins_loaded', array( 'ZRU_WOO_Plugin', 'init' ), 10, 0 );
	add_action( 'woocommerce_blocks_loaded', array( 'ZRU_WOO_Plugin', 'add_woocommerce_blocks_support' ) );

	// Compatibility with the WooCommerce order tables (HPOS) and the block checkout.
	add_action(
		'before_woocommerce_init',
		function () {
			if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
				\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
				\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
			}
		}
	);
}
