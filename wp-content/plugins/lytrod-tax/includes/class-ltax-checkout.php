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

		// Before the order exists, so the customer sees the figure they are agreeing to.
		add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'verify_address' ), 10, 2 );

		// Says so where the tax line would be, when the cart has no figure to show.
		add_action( 'woocommerce_review_order_after_order_total', array( __CLASS__, 'say_tax_follows' ) );
		add_action( 'woocommerce_cart_totals_after_order_total', array( __CLASS__, 'say_tax_follows' ) );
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
	 * Settle the tax before the order exists, so nobody is charged a figure they did not see.
	 *
	 * Three outcomes, and they are deliberately not the same:
	 *
	 * - The state cannot match the address. That is the customer's to correct, and it is the
	 *   cheapest way there has ever been to choose your own rate here: a city and a ZIP that
	 *   disagree both pass WooCommerce's validation, and the refused reply used to fall through to
	 *   the statewide base rate, which is lower than almost every real California rate. So the
	 *   checkout asks them to fix it rather than pricing it.
	 * - The state cannot be reached. That is nobody's, least of all theirs, so the order goes
	 *   through on the last known or base rate and is flagged for staff.
	 * - The rate is not what the cart was showing. They see the new total and place the order
	 *   again, rather than finding out from their card statement.
	 *
	 * @param array    $data   Posted checkout fields.
	 * @param WP_Error $errors Errors so far.
	 * @return void
	 */
	public static function verify_address( $data, $errors ) {
		if ( ! LTAX_Settings::is_on() || ! self::takes_money() || ! WC()->cart ) {
			return;
		}

		$address = array(
			'country'  => isset( $data['billing_country'] ) ? (string) $data['billing_country'] : '',
			'state'    => isset( $data['billing_state'] ) ? (string) $data['billing_state'] : '',
			'street'   => isset( $data['billing_address_1'] ) ? (string) $data['billing_address_1'] : '',
			'city'     => isset( $data['billing_city'] ) ? (string) $data['billing_city'] : '',
			'postcode' => isset( $data['billing_postcode'] ) ? (string) $data['billing_postcode'] : '',
		);

		// A missing field is WooCommerce's own error to raise, not a second one from us.
		if ( 'california' !== LTAX_Rules::classify( $address ) ) {
			return;
		}

		$before  = (float) WC()->cart->get_taxes_total();
		$outcome = LTAX_Rates::verify( $address );

		if ( LTAX_Rules::FAIL_ADDRESS === $outcome ) {
			$errors->add(
				'billing',
				__( 'We could not confirm that billing address with the State of California, so we cannot work out the sales tax on it. Please check the street, city and ZIP code.', 'lytrod-tax' )
			);

			return;
		}

		if ( LTAX_Rules::FAIL_TRANSPORT === $outcome ) {
			return;
		}

		WC()->cart->calculate_totals();

		if ( abs( (float) WC()->cart->get_taxes_total() - $before ) >= 0.01 ) {
			$errors->add(
				'billing',
				__( 'The sales tax for this address has changed. Please check your order total and place the order again.', 'lytrod-tax' )
			);
		}
	}

	/**
	 * Say where the tax went, when the cart has no figure to show for it.
	 *
	 * A California order with no tax line looks like a California order that owes no tax. It is
	 * only ever this when a visitor has asked for more cart figures in a minute than the cap
	 * allows, which no ordinary checkout does.
	 *
	 * @return void
	 */
	public static function say_tax_follows() {
		if ( ! LTAX_Settings::is_on() || ! WC()->cart || (float) WC()->cart->get_taxes_total() > 0 ) {
			return;
		}

		if ( ! self::takes_money() || ! WC()->customer || 0 !== strpos( LTAX_Rules::classify( LTAX_Calculator::address_of( WC()->customer ) ), 'california' ) ) {
			return;
		}

		echo '<tr class="ltax-pending"><th>' . esc_html__( 'Sales tax', 'lytrod-tax' ) . '</th><td>' . esc_html__( 'Worked out when you place your order', 'lytrod-tax' ) . '</td></tr>';
	}

	/**
	 * Record on the order how its tax was worked out.
	 *
	 * The rate was settled at verify_address(), before the order existed, so there is nothing to
	 * recalculate here and nothing that can move the total after the customer approved it.
	 *
	 * @param int      $order_id Order ID.
	 * @param array    $posted   Checkout fields.
	 * @param WC_Order $order    Order.
	 */
	public static function record_tax( $order_id, $posted, $order ) {
		if ( ! LTAX_Settings::is_on() ) {
			return;
		}

		/*
		 * Read the order again rather than using the instance the hook was given. Handlers on this
		 * same hook at priority 10 -- subscriptions-upgrader rewrites item prices there -- work on
		 * their own instance and save it, so ours still holds the totals from before they ran, and
		 * record() decides whether an order is worth taxing from its total.
		 */
		$order = wc_get_order( $order_id );

		if ( ! $order ) {
			return;
		}

		LTAX_Calculator::record( $order );
		$order->save();
	}
}
