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
}
