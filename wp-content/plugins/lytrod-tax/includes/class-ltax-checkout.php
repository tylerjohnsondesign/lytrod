<?php
/**
 * Asks for a billing address whenever a checkout takes money.
 *
 * @package lytrod-tax
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LTAX_Checkout {

	public static function init() {
		// Read by njengah_simplify_checkout_virtual() in the theme, which removes the fields.
		add_filter( 'lytrod_checkout_needs_billing_address', array( __CLASS__, 'needs_address' ) );

		// Quick-buy buttons take payment without showing the checkout form.
		add_filter( 'wc_stripe_hide_payment_request_on_product_page', array( __CLASS__, 'hide_button' ), 99 );
		add_filter( 'wc_stripe_show_payment_request_on_cart', array( __CLASS__, 'show_button' ), 99 );
		add_filter( 'wc_stripe_show_payment_request_on_checkout', array( __CLASS__, 'show_button' ), 99 );

		add_filter( 'woocommerce_checkout_get_value', array( __CLASS__, 'fill_from_profile' ), 99, 2 );
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'update_subscriptions' ), 20, 3 );

		// After subscriptions-upgrader rewrites item prices at priority 10.
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'record_tax' ), 20, 3 );
	}

	/**
	 * Whether this checkout must collect a billing address.
	 *
	 * @return bool
	 */
	public static function needs_address() {
		return LTAX_Settings::is_on() && self::takes_money();
	}

	/**
	 * Whether anything in the cart is paid for today.
	 *
	 * Read from the items rather than the cart total, which is not worked out yet when
	 * WooCommerce first asks for the checkout fields.
	 *
	 * @return bool
	 */
	public static function takes_money() {
		if ( ! WC()->cart ) {
			return false;
		}

		foreach ( WC()->cart->get_cart() as $item ) {
			if ( ! self::is_free_registration( $item ) && (float) $item['data']->get_price( 'edit' ) > 0 ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the cart is paying a renewal order created before the tax began.
	 *
	 * @return bool
	 */
	public static function pays_old_order() {
		foreach ( WC()->cart->get_cart() as $item ) {
			$order = ! empty( $item['subscription_renewal']['renewal_order_id'] ) ? wc_get_order( $item['subscription_renewal']['renewal_order_id'] ) : null;

			if ( $order && LTAX_Calculator::is_too_old( $order ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a cart item is a free first year: a trial with no sign-up fee.
	 *
	 * Switches, renewals and resubscribes are always paid, even on a product that has a trial.
	 *
	 * @param array $item Cart item.
	 * @return bool
	 */
	private static function is_free_registration( $item ) {
		foreach ( array( 'subscription_switch', 'subscription_renewal', 'subscription_resubscribe' ) as $key ) {
			if ( ! empty( $item[ $key ] ) ) {
				return false;
			}
		}

		// The stored product, because WooCommerce Subscriptions alters the one in the cart.
		$product = wc_get_product( $item['data']->get_id() );

		return $product
			&& WC_Subscriptions_Product::is_subscription( $product )
			&& WC_Subscriptions_Product::get_trial_length( $product ) > 0
			&& (float) WC_Subscriptions_Product::get_sign_up_fee( $product ) <= 0;
	}

	public static function hide_button( $hide ) {
		return LTAX_Settings::is_on() ? true : $hide;
	}

	public static function show_button( $show ) {
		return LTAX_Settings::is_on() ? false : $show;
	}

	/**
	 * Fill an empty address field from the customer's profile.
	 *
	 * On a renewal or resubscribe, WooCommerce Subscriptions fills the form from the old
	 * subscription, and those were created without an address.
	 *
	 * @param mixed  $value Value so far.
	 * @param string $field Field name.
	 * @return mixed
	 */
	public static function fill_from_profile( $value, $field ) {
		$address = array( 'billing_country', 'billing_state', 'billing_address_1', 'billing_address_2', 'billing_city', 'billing_postcode' );

		if ( ! empty( $value ) || ! in_array( $field, $address, true ) || ! is_user_logged_in() || ! LTAX_Settings::is_on() ) {
			return $value;
		}

		$saved = get_user_meta( get_current_user_id(), $field, true );

		return $saved ? $saved : $value;
	}

	/**
	 * Carry the address to the subscriptions a renewal or switch belongs to. A brand new
	 * subscription already gets it from WooCommerce Subscriptions.
	 *
	 * @param int      $order_id Order ID.
	 * @param array    $posted   Checkout fields.
	 * @param WC_Order $order    Order.
	 */
	public static function update_subscriptions( $order_id, $posted, $order ) {
		if ( ! LTAX_Settings::is_on() || empty( $posted['billing_country'] ) ) {
			return;
		}

		foreach ( wcs_get_subscriptions_for_order( $order, array( 'order_type' => array( 'renewal', 'switch', 'resubscribe' ) ) ) as $subscription ) {
			LTAX_Renewals::copy_address( $order, $subscription );
			$subscription->save();
		}
	}

	/**
	 * Record on the order how its tax was worked out.
	 *
	 * @param int      $order_id Order ID.
	 * @param array    $posted   Checkout fields.
	 * @param WC_Order $order    Order.
	 */
	public static function record_tax( $order_id, $posted, $order ) {
		if ( ! LTAX_Settings::is_on() ) {
			return;
		}

		LTAX_Calculator::record( $order );

		/*
		 * No order leaves checkout on the statewide base rate without the state having been asked
		 * about this address at this moment.
		 *
		 * The base rate is lower than almost every real California rate, so anything that can
		 * manufacture a failed lookup is a discount -- and a lookup can be skipped for ordinary
		 * reasons, after one refused address or during a pause. Asking once more here takes the
		 * payoff away without putting a cap anywhere, and this runs before the gateway is called,
		 * so the customer is charged what the order says.
		 */
		if ( 'base' === $order->get_meta( '_ltax_source' ) && LTAX_Rates::refresh( LTAX_Calculator::address_of( $order ) ) ) {
			LTAX_Calculator::tax_order( $order );
			return;
		}

		$order->save();
	}
}
