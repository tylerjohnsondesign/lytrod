<?php
/**
 * Asks for a billing address on the payment page for an existing order.
 *
 * Orders staff create are paid from an emailed link. That page has no address form, so the
 * address is asked for first, and the customer then sees the total with tax before paying.
 *
 * @package lytrod-tax
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LTAX_Order_Pay {

	const FIELDS = array( 'billing_country', 'billing_address_1', 'billing_address_2', 'billing_city', 'billing_state', 'billing_postcode' );

	/**
	 * Marks an order this page has already brought up to date, so a second view does nothing.
	 */
	const PREPARED = '_ltax_prepared';

	public static function init() {
		// After WooCommerce Subscriptions has sent renewals to the checkout, at 100.
		add_action( 'template_redirect', array( __CLASS__, 'prepare' ), 101 );
		add_action( 'woocommerce_before_pay_action', array( __CLASS__, 'block_payment' ) );
		add_filter( 'wc_get_template', array( __CLASS__, 'use_address_form' ), 10, 3 );
		add_filter( 'woocommerce_order_email_verification_required', array( __CLASS__, 'skip_confirmed_order' ), 10, 2 );
	}

	/**
	 * Let a guest past the email check for the one order they have already confirmed.
	 *
	 * Scoped to that order, so confirming one does not silently confirm every other order
	 * sharing the same billing address for the life of the session.
	 *
	 * @param bool     $required Whether WooCommerce wants verification.
	 * @param WC_Order $order    Order.
	 * @return bool
	 */
	public static function skip_confirmed_order( $required, $order ) {
		if ( ! $required || ! $order instanceof WC_Order ) {
			return $required;
		}

		return self::email_confirmed( $order ) ? false : $required;
	}

	/**
	 * Save a submitted address, and bring the order's tax up to date before it is shown.
	 */
	public static function prepare() {
		$order = self::current_order();

		if ( ! $order ) {
			return;
		}

		if ( isset( $_POST['ltax_address_nonce'] ) && wp_verify_nonce( sanitize_key( $_POST['ltax_address_nonce'] ), 'ltax_address_' . $order->get_id() ) ) {
			self::remember_email( $order );

			if ( self::save_address( $order ) ) {
				LTAX_Calculator::tax_order( $order );
				$order->update_meta_data( self::PREPARED, self::address_fingerprint( $order ) );
				$order->save_meta_data();
				wp_safe_redirect( $order->get_checkout_payment_url() );
				exit;
			}

			return;
		}

		if ( self::needs_address( $order ) ) {
			return;
		}

		/*
		 * Tax an order once per address, not once per order.
		 *
		 * tax_order() runs calculate_totals(), which restates the order total as the sum of its
		 * line items. Doing that on every view meant anyone holding the payment link -- for a
		 * staff-created guest order, the only credential, and it travels in an emailed URL --
		 * could silently re-price an order whose total had been set by hand.
		 *
		 * Keying it on "has run" was wrong the other way: staff correcting a city or ZIP in
		 * wp-admin does not recalculate tax, so the customer reopened the link and paid the
		 * figure worked out for the old address. The marker holds the address it was taxed for.
		 */
		$fingerprint = self::address_fingerprint( $order );

		if ( (string) $order->get_meta( self::PREPARED, true ) === $fingerprint ) {
			return;
		}

		LTAX_Calculator::tax_order( $order );
		$order->update_meta_data( self::PREPARED, $fingerprint );
		$order->save_meta_data();
	}

	/**
	 * What the order's billing address was when its tax was last worked out.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	private static function address_fingerprint( $order ) {
		$address = LTAX_Calculator::address_of( $order );

		return md5( strtolower( implode( '|', array_map( 'trim', $address ) ) ) );
	}

	/**
	 * Save guests from confirming their email twice.
	 *
	 * WooCommerce asks a guest for the order's email before showing this page, and again on
	 * the next load unless the session holds it. The address form's nonce is specific to the
	 * order and only appears once that check has passed.
	 *
	 * @param WC_Order $order Order.
	 */
	private static function remember_email( $order ) {
		if ( is_user_logged_in() || ! WC()->session ) {
			return;
		}

		/*
		 * Remember it against this order only.
		 *
		 * Setting the session customer's billing email is what WooCommerce's own guest check
		 * compares against, so it satisfied that check for every order sharing the address, for
		 * the life of the session cookie. WooCommerce re-asks on each load on purpose.
		 */
		WC()->session->set_customer_session_cookie( true );
		WC()->session->set( 'ltax_verified_order', $order->get_id() );
	}

	/**
	 * Whether the guest has already confirmed the email for this specific order.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	private static function email_confirmed( $order ) {
		return WC()->session && (int) WC()->session->get( 'ltax_verified_order' ) === (int) $order->get_id();
	}

	/**
	 * Stop a payment sent before the address is known.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function block_payment( $order ) {
		if ( self::applies_to( $order ) && self::needs_address( $order ) ) {
			wc_add_notice( __( 'Please enter your billing address before paying.', 'lytrod-tax' ), 'error' );
			wp_safe_redirect( $order->get_checkout_payment_url() );
			exit;
		}
	}

	/**
	 * Show the address form in place of the payment form.
	 *
	 * @param string $file File WooCommerce would load.
	 * @param string $name Template name.
	 * @param array  $args Template arguments.
	 * @return string
	 */
	public static function use_address_form( $file, $name, $args ) {
		if ( 'checkout/form-pay.php' === $name && ! empty( $args['order'] ) && self::applies_to( $args['order'] ) && self::needs_address( $args['order'] ) ) {
			return LTAX_PLUGIN_DIR . 'templates/pay-address.php';
		}

		return $file;
	}

	/**
	 * The address fields, using WooCommerce's rules for the chosen country.
	 *
	 * @param string $country Country code.
	 * @return array
	 */
	public static function fields( $country ) {
		return array_intersect_key( WC()->countries->get_address_fields( $country, 'billing_' ), array_flip( self::FIELDS ) );
	}

	/**
	 * What to put in a field: what was just typed, then the order, then the profile.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $field Field name.
	 * @return string
	 */
	public static function value( $order, $field ) {
		// is_string() matters: wc_clean() maps over an array and returns one, which reaches
		// esc_attr() in the template and fatals the payment page on PHP 8.
		if ( isset( $_POST[ $field ] ) && is_string( $_POST[ $field ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only redisplayed.
			return wc_clean( wp_unslash( $_POST[ $field ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		}

		$value = $order->{"get_$field"}();

		if ( ! $value && $order->get_customer_id() ) {
			$value = get_user_meta( $order->get_customer_id(), $field, true );
		}

		return (string) $value;
	}

	/**
	 * Check and save the submitted address.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	private static function save_address( $order ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Checked by prepare().
		$country = isset( $_POST['billing_country'] ) ? wc_clean( wp_unslash( $_POST['billing_country'] ) ) : '';
		$values  = array();

		if ( ! is_string( $country ) || ! array_key_exists( $country, WC()->countries->get_allowed_countries() ) ) {
			wc_add_notice( __( 'Please choose your country.', 'lytrod-tax' ), 'error' );
			return false;
		}

		foreach ( self::fields( $country ) as $name => $field ) {
			$value           = isset( $_POST[ $name ] ) && is_string( $_POST[ $name ] ) ? trim( wc_clean( wp_unslash( $_POST[ $name ] ) ) ) : '';
			$values[ $name ] = $value;

			if ( '' === $value && ! empty( $field['required'] ) ) {
				/* translators: %s: field name. */
				wc_add_notice( sprintf( __( '%s is a required field.', 'lytrod-tax' ), '<strong>' . esc_html( $field['label'] ) . '</strong>' ), 'error' );
			}
		}
		// phpcs:enable

		$states = WC()->countries->get_states( $country );

		if ( $states && '' !== $values['billing_state'] && ! isset( $states[ $values['billing_state'] ] ) ) {
			wc_add_notice( __( 'Please choose your state from the list.', 'lytrod-tax' ), 'error' );
		}

		if ( wc_notice_count( 'error' ) ) {
			return false;
		}

		foreach ( $values as $name => $value ) {
			$order->{"set_$name"}( $value );
		}

		$order->save();

		return true;
	}

	/**
	 * The order this payment page is for, when this visitor may pay it and it can be taxed.
	 *
	 * @return WC_Order|null
	 */
	private static function current_order() {
		if ( ! is_wc_endpoint_url( 'order-pay' ) ) {
			return null;
		}

		$order = wc_get_order( absint( get_query_var( 'order-pay' ) ) );
		$key   = isset( $_GET['key'] ) && is_string( $_GET['key'] ) ? wp_unslash( $_GET['key'] ) : ''; // phpcs:ignore WordPress.Security -- Compared, never stored or shown.

		if ( ! $order || ! hash_equals( $order->get_order_key(), $key ) || ! current_user_can( 'pay_for_order', $order->get_id() ) ) {
			return null;
		}

		return self::applies_to( $order ) ? $order : null;
	}

	/**
	 * Whether an order is one this page should tax. Changing a card uses the same page with a
	 * subscription in place of an order, and takes no money.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	private static function applies_to( $order ) {
		return LTAX_Settings::is_on()
			&& $order instanceof WC_Order
			&& ! wcs_is_subscription( $order )
			&& $order->needs_payment()
			&& ! LTAX_Calculator::is_too_old( $order );
	}

	private static function needs_address( $order ) {
		return in_array( LTAX_Rules::classify( LTAX_Calculator::address_of( $order ) ), array( 'unknown', 'california_partial' ), true );
	}
}
