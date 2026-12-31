<?php
/**
 * The on/off switch, and the store settings that must hold while it is on.
 *
 * @package lytrod-tax
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LTAX_Settings {

	const SWITCH_OPTION = 'lytrod_tax_on';

	/**
	 * Tax statuses the Success Plans had before the switch was turned on.
	 */
	const SAVED_OPTION = 'lytrod_tax_saved_statuses';

	/**
	 * Success Plans. They are services, so they are not taxed unless the accountant says so.
	 */
	const SUCCESS_PLANS = array( 29216, 29217, 29219 );

	/**
	 * The day California's tax on software starts (SB 122).
	 */
	const START_DATE = '2027-01-01';

	/**
	 * WooCommerce settings pinned while tax is on, so a save on the settings screen cannot
	 * change what customers are charged. Nothing is written: turning the switch off brings
	 * the store's own settings straight back.
	 *
	 * The default customer address matters most. The store's is its own address, in
	 * California, so a customer with no address would be taxed as a Californian.
	 */
	const PINNED = array(
		'woocommerce_calc_taxes'               => 'yes',
		'woocommerce_tax_based_on'             => 'billing',
		'woocommerce_prices_include_tax'       => 'no',
		'woocommerce_default_customer_address' => '',
	);

	public static function init() {
		foreach ( self::PINNED as $option => $value ) {
			add_filter(
				'pre_option_' . $option,
				static function ( $current ) use ( $value ) {
					return self::is_on() ? $value : $current;
				}
			);
		}
	}

	/**
	 * Whether tax is being charged.
	 *
	 * @return bool
	 */
	public static function is_on() {
		return 'yes' === get_option( self::SWITCH_OPTION ) && current_time( 'Y-m-d' ) >= self::start_date();
	}

	/**
	 * Orders created before this day are never taxed.
	 *
	 * @return string Y-m-d in the store's timezone.
	 */
	public static function start_date() {
		return (string) apply_filters( 'lytrod_tax_start_date', self::START_DATE );
	}

	/**
	 * Start charging tax.
	 *
	 * @param bool $tax_success_plans Whether the Success Plans are taxed too.
	 */
	public static function turn_on( $tax_success_plans ) {
		// Back to the original statuses first, so running this twice cannot save its own change.
		self::restore_success_plans();

		$saved = array();

		foreach ( $tax_success_plans ? array() : self::SUCCESS_PLANS as $id ) {
			$product = wc_get_product( $id );

			if ( $product ) {
				$saved[ $id ] = $product->get_tax_status( 'edit' );
				$product->set_tax_status( 'none' );
				$product->save();
			}
		}

		update_option( self::SAVED_OPTION, $saved, false );
		update_option( self::SWITCH_OPTION, 'yes' );
	}

	/**
	 * Stop charging tax. Tax already on orders stays there, and is still owed to the state.
	 */
	public static function turn_off() {
		self::restore_success_plans();
		update_option( self::SWITCH_OPTION, 'no' );
	}

	private static function restore_success_plans() {
		foreach ( (array) get_option( self::SAVED_OPTION, array() ) as $id => $status ) {
			$product = wc_get_product( $id );

			if ( $product ) {
				$product->set_tax_status( $status );
				$product->save();
			}
		}

		delete_option( self::SAVED_OPTION );
	}
}
