<?php
/**
 * Works out tax on each renewal before the card is charged.
 *
 * WooCommerce Subscriptions copies the subscription's old amounts onto the renewal order,
 * tax included, and never recalculates. A licence bought before 2027 would renew untaxed
 * for ever.
 *
 * @package lytrod-tax
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LTAX_Renewals {

	public static function init() {
		// Runs inside wcs_create_renewal_order(), ahead of the gateway being given an amount.
		add_filter( 'wcs_renewal_order_created', array( __CLASS__, 'tax_renewal' ), 20, 2 );

		add_action( 'woocommerce_customer_save_address', array( __CLASS__, 'update_subscriptions' ), 20, 2 );
		add_filter( 'woocommerce_account_menu_items', array( __CLASS__, 'show_address_page' ), 99 );
	}

	/**
	 * @param WC_Order        $order        Renewal order.
	 * @param WC_Subscription $subscription Subscription.
	 * @return WC_Order
	 */
	public static function tax_renewal( $order, $subscription ) {
		if ( ! LTAX_Settings::is_on() || ! $order instanceof WC_Order ) {
			return $order;
		}

		$source = self::address_source( $subscription );

		if ( $source ) {
			self::copy_address( $source, $order );
		}

		LTAX_Calculator::tax_order( $order );

		return $order;
	}

	/**
	 * Whichever of the subscription and the customer's profile has the better address.
	 *
	 * @param WC_Subscription $subscription Subscription.
	 * @return WC_Subscription|WC_Customer|null Null when neither says where the customer is.
	 */
	public static function address_source( $subscription ) {
		$own = LTAX_Rules::classify( LTAX_Calculator::address_of( $subscription ) );

		if ( in_array( $own, array( 'california', 'elsewhere' ), true ) ) {
			return $subscription;
		}

		if ( $subscription->get_customer_id() ) {
			$customer = new WC_Customer( $subscription->get_customer_id() );
			$profile  = LTAX_Rules::classify( LTAX_Calculator::address_of( $customer ) );

			if ( 'california' === $profile || ( 'unknown' === $own && 'unknown' !== $profile ) ) {
				return $customer;
			}
		}

		return 'unknown' === $own ? null : $subscription;
	}

	/**
	 * Copy a billing address, leaving names, email and phone alone.
	 *
	 * @param WC_Abstract_Order|WC_Customer $from From.
	 * @param WC_Abstract_Order             $to   To. The caller saves it.
	 */
	public static function copy_address( $from, $to ) {
		// Some profiles hold a state and no country.
		$to->set_billing_country( ! $from->get_billing_country() && 'CA' === $from->get_billing_state() ? 'US' : $from->get_billing_country() );
		$to->set_billing_state( $from->get_billing_state() );
		$to->set_billing_address_1( $from->get_billing_address_1() );
		$to->set_billing_address_2( $from->get_billing_address_2() );
		$to->set_billing_city( $from->get_billing_city() );
		$to->set_billing_postcode( $from->get_billing_postcode() );
	}

	/**
	 * Carry a new billing address from My Account to the customer's subscriptions.
	 *
	 * @param int    $user_id Customer.
	 * @param string $type    billing or shipping.
	 */
	public static function update_subscriptions( $user_id, $type ) {
		if ( ! LTAX_Settings::is_on() || 'billing' !== $type ) {
			return;
		}

		$customer = new WC_Customer( $user_id );

		foreach ( wcs_get_users_subscriptions( $user_id ) as $subscription ) {
			if ( $subscription->has_status( array( 'active', 'on-hold', 'pending-cancel' ) ) ) {
				self::copy_address( $customer, $subscription );
				$subscription->save();
			}
		}
	}

	/**
	 * Put the address page back in the My Account menu, which the theme takes out.
	 *
	 * @param array $items Menu items.
	 * @return array
	 */
	public static function show_address_page( $items ) {
		if ( ! LTAX_Settings::is_on() ) {
			return $items;
		}

		$logout = array_intersect_key( $items, array( 'customer-logout' => 1 ) );

		return array_diff_key( $items, $logout ) + array( 'edit-address' => __( 'Billing address', 'lytrod-tax' ) ) + $logout;
	}
}
