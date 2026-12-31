<?php
/**
 * Gives WooCommerce the right rate for each California address. WooCommerce does the
 * arithmetic, the totals and the reports.
 *
 * @package lytrod-tax
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LTAX_Calculator {

	/**
	 * Class given to the rate rows this plugin adds. No product uses it, so WooCommerce can
	 * never apply one of those rows by itself.
	 */
	const RATE_CLASS = 'ltax-managed';

	/**
	 * Address of the order being calculated. Null when no order is, which means the cart.
	 *
	 * @var array|null
	 */
	private static $order_address = null;

	/**
	 * The address last used for an order's tax, kept by order id.
	 *
	 * forget_order() clears $order_address during calculate_totals(), so by the time record()
	 * runs the order-screen override is already gone. record() reads it from here instead, or
	 * it would write the order's stored address while a different one was actually charged.
	 *
	 * @var array<int, array>
	 */
	private static $used_address = array();

	public static function init() {
		add_filter( 'woocommerce_find_rates', array( __CLASS__, 'filter_rates' ), 99, 2 );

		// WooCommerce asks for rates by city and ZIP only, so remember whose they are.
		add_action( 'woocommerce_order_before_calculate_taxes', array( __CLASS__, 'remember_order' ), 10, 2 );
		add_action( 'woocommerce_order_after_calculate_totals', array( __CLASS__, 'record_admin_recalculation' ), 5, 2 );
		add_action( 'woocommerce_order_after_calculate_totals', array( __CLASS__, 'forget_order' ) );
		add_action( 'woocommerce_before_calculate_totals', array( __CLASS__, 'forget_order' ), 0 );
	}

	/**
	 * Replace whatever rates WooCommerce found with the state's rate for the address.
	 *
	 * @param array $rates Rates found in WooCommerce's own table.
	 * @param array $args  What WooCommerce was looking for, including the tax class.
	 * @return array
	 */
	public static function filter_rates( $rates, $args = array() ) {
		if ( ! LTAX_Settings::is_on() ) {
			return $rates;
		}

		/*
		 * Only answer for the standard class. No tax classes are defined today, so every lookup
		 * arrives with an empty one -- but a "Zero rate" product added later would otherwise have
		 * been given the full California rate.
		 */
		if ( ! empty( $args['tax_class'] ) ) {
			return $rates;
		}

		$address = self::$order_address;

		/*
		 * No order being calculated means this is the cart: a figure shown to someone who is still
		 * typing, not one anybody is charged. Only those may be given up on, and the order is
		 * priced from a fresh answer at LTAX_Checkout::verify_address() before it is placed.
		 */
		$estimate = ( null === $address );

		if ( $estimate ) {
			// A free registration owes nothing, whatever the customer's profile says. A renewal
			// order from before the tax keeps the total it was sent with.
			if ( ! WC()->customer || ! LTAX_Checkout::takes_money() || LTAX_Checkout::pays_old_order() ) {
				return array();
			}

			$address = self::address_of( WC()->customer );
		}

		if ( 0 !== strpos( LTAX_Rules::classify( $address ), 'california' ) ) {
			return array();
		}

		$rate = LTAX_Rates::for_address( $address, false, $estimate );

		/*
		 * No figure rather than a wrong one. The cart shows no tax line and LTAX_Checkout adds a
		 * note saying it is worked out when the order is placed, because inventing the statewide
		 * base rate here is what turned every previous cap into a discount.
		 */
		if ( 'none' === $rate['source'] ) {
			return array();
		}

		return self::rate_row( $rate );
	}

	/**
	 * Note the address of an order whose taxes are about to be calculated.
	 *
	 * @param array             $args  Location override, used by the order screen.
	 * @param WC_Abstract_Order $order Order.
	 */
	public static function remember_order( $args, $order ) {
		$address = self::address_of( $order );

		foreach ( array( 'country', 'state', 'city', 'postcode' ) as $part ) {
			if ( ! empty( $args[ $part ] ) ) {
				$address[ $part ] = $args[ $part ];
			}
		}

		self::$order_address = self::is_too_old( $order ) ? array_fill_keys( array_keys( $address ), '' ) : $address;

		if ( $order->get_id() ) {
			self::$used_address[ $order->get_id() ] = self::$order_address;
		}
	}

	/**
	 * Whether an order predates the tax. Those keep the total the customer was quoted, even
	 * if someone recalculates them. A subscription's age does not matter, only its renewals'.
	 *
	 * @param WC_Abstract_Order $order Order.
	 * @return bool
	 */
	public static function is_too_old( $order ) {
		$created = $order->get_date_created();

		return $created && ! wcs_is_subscription( $order ) && $created->date( 'Y-m-d' ) < LTAX_Settings::start_date();
	}

	/**
	 * Keep the recorded rate honest when staff press Recalculate on the order screen.
	 *
	 * WC_AJAX::calc_line_taxes recalculates and saves without ever calling record(), so the
	 * _ltax_* meta kept describing whatever was there before.
	 *
	 * @param bool              $and_taxes Whether taxes were recalculated.
	 * @param WC_Abstract_Order $order     Order.
	 * @return void
	 */
	public static function record_admin_recalculation( $and_taxes, $order ) {
		/*
		 * Gate on the request, not on $and_taxes.
		 *
		 * TaxesController::calc_line_taxes_via_ajax() calls calculate_totals( false ), so
		 * $and_taxes is false on exactly the path this was written for and it never ran. It did
		 * run on anything reaching calculate_totals( true ) in admin -- coupon recalculation --
		 * adding a rate lookup there for no reason.
		 */
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Identifying the request only; WC_AJAX checks the nonce.
		$action = isset( $_POST['action'] ) ? sanitize_key( wp_unslash( $_POST['action'] ) ) : '';

		if ( 'woocommerce_calc_line_taxes' !== $action || ! current_user_can( 'edit_shop_orders' ) ) {
			return;
		}

		/*
		 * One Recalculate reaches this twice: wc_save_order_items() runs calculate_totals() of its
		 * own before TaxesController calls calculate_taxes(). Only the second pass has been
		 * through remember_order(), so only it knows the address the admin screen asked for -- the
		 * first would look up and persist the order's stored address instead, a second blocking
		 * call for a rate that is then overwritten.
		 */
		if ( ! $order instanceof WC_Order || ! isset( self::$used_address[ $order->get_id() ] ) ) {
			return;
		}

		self::record( $order );
	}

	public static function forget_order() {
		self::$order_address = null;
	}

	/**
	 * Recalculate an order's tax from its billing address, and record how it was worked out.
	 *
	 * Item prices are never changed: WooCommerce adds up the prices already on the order.
	 *
	 * @param WC_Order $order Order. Saved by this call.
	 */
	public static function tax_order( $order ) {
		$was = (float) $order->get_total();

		$order->calculate_totals( true );
		self::record( $order );
		$order->save();

		$now = (float) $order->get_total();

		// A total moving on its own is worth a line in the order history, not a silent rewrite.
		if ( abs( $now - $was ) >= 0.01 ) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: previous order total, 2: new order total. */
					__( 'Sales tax recalculated: total changed from %1$s to %2$s.', 'lytrod-tax' ),
					wc_price( $was ),
					wc_price( $now )
				)
			);
		}
	}

	/**
	 * Record the rate on an order, where it came from, and anything staff should check.
	 *
	 * @param WC_Order $order Order. The caller saves it.
	 */
	public static function record( $order ) {
		foreach ( array( '_ltax_rate', '_ltax_area', '_ltax_tac', '_ltax_source', '_ltax_flag' ) as $key ) {
			$order->delete_meta_data( $key );
		}

		if ( self::is_too_old( $order ) || $order->get_total() <= 0 || ! self::has_taxable_items( $order ) ) {
			return;
		}

		$address = isset( self::$used_address[ $order->get_id() ] )
			? self::$used_address[ $order->get_id() ]
			: self::address_of( $order );
		$where   = LTAX_Rules::classify( $address );

		if ( 'unknown' === $where ) {
			$order->update_meta_data( '_ltax_flag', 'no_address' );
			return;
		}

		if ( 'elsewhere' === $where ) {
			return;
		}

		// Going onto an order, so this one is worth keeping.
		$rate = LTAX_Rates::for_address( $address, true );

		$order->update_meta_data( '_ltax_rate', $rate['rate'] );
		$order->update_meta_data( '_ltax_area', $rate['area'] );
		$order->update_meta_data( '_ltax_tac', $rate['tac'] );
		$order->update_meta_data( '_ltax_source', $rate['source'] );

		if ( $rate['flag'] ) {
			$order->update_meta_data( '_ltax_flag', $rate['flag'] );
		}
	}

	/**
	 * Billing address of an order, subscription or customer.
	 *
	 * @param WC_Abstract_Order|WC_Customer $object Object.
	 * @return array country, state, street, city, postcode.
	 */
	public static function address_of( $object ) {
		return array(
			'country'  => (string) $object->get_billing_country(),
			'state'    => (string) $object->get_billing_state(),
			'street'   => (string) $object->get_billing_address_1(),
			'city'     => (string) $object->get_billing_city(),
			'postcode' => (string) $object->get_billing_postcode(),
		);
	}

	/**
	 * A rate in the shape WooCommerce expects, backed by a row in its rate table.
	 *
	 * Reports and receipts read the area's name from that row. A changed rate gets a new
	 * row, so past orders keep the rate they were charged.
	 *
	 * @param array $rate From LTAX_Rates::for_address().
	 * @return array
	 */
	private static function rate_row( $rate ) {
		global $wpdb;

		static $ids = array();

		$name    = 'California sales tax, ' . $rate['area'];
		$percent = number_format( $rate['rate'] * 100, 4, '.', '' );
		$key     = $name . $percent;

		if ( ! isset( $ids[ $key ] ) ) {
			$ids[ $key ] = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT tax_rate_id FROM {$wpdb->prefix}woocommerce_tax_rates WHERE tax_rate_class = %s AND tax_rate_name = %s AND tax_rate = %s",
					self::RATE_CLASS,
					$name,
					$percent
				)
			);
		}

		if ( ! $ids[ $key ] ) {
			$ids[ $key ] = (int) WC_Tax::_insert_tax_rate(
				array(
					'tax_rate_country'  => 'US',
					'tax_rate_state'    => 'CA',
					'tax_rate'          => $percent,
					'tax_rate_name'     => $name,
					'tax_rate_priority' => 1,
					'tax_rate_compound' => 0,
					'tax_rate_shipping' => 0,
					'tax_rate_order'    => 0,
					'tax_rate_class'    => self::RATE_CLASS,
				)
			);
		}

		return array(
			$ids[ $key ] => array(
				'rate'     => (float) $percent,
				'label'    => $name,
				'shipping' => 'no',
				'compound' => 'no',
			),
		);
	}

	/**
	 * Whether anything on an order or subscription can be taxed. Success Plans may not be.
	 *
	 * @param WC_Abstract_Order $order Order or subscription.
	 * @return bool
	 */
	public static function has_taxable_items( $order ) {
		foreach ( $order->get_items( array( 'line_item', 'fee' ) ) as $item ) {
			if ( 'taxable' === $item->get_tax_status() ) {
				return true;
			}
		}

		return false;
	}
}
