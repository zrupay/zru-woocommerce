<?php
/**
 * Named database lock of an order, so a notification and a renewal charge of
 * the same order, or two notifications, are processed one after the other.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! class_exists( 'ZRU_WOO_Lock' ) ) {
	class ZRU_WOO_Lock {

		/** Seconds to wait for the lock of an order */
		const TIMEOUT = 15;

		/**
		 * @param int $order_id
		 * @return string|false name of the lock to release ('' when this database
		 *                      has no locks), false when another request holds it
		 */
		public static function acquire( $order_id ) {
			global $wpdb;

			$name = $wpdb->prefix . 'zru_order_' . (int) $order_id;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$acquired = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, self::TIMEOUT ) );

			/* Locks unavailable in this database: carry on, the order is still
			   checked before anything is registered */
			if ( null === $acquired ) {
				return '';
			}

			return 1 === (int) $acquired ? $name : false;
		}

		/**
		 * @param string|false|null $name value returned by acquire()
		 */
		public static function release( $name ) {
			global $wpdb;

			if ( ! is_string( $name ) || '' === $name ) {
				return;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		}
	}
}
