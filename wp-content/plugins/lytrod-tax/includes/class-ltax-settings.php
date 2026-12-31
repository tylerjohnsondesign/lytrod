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
	 * The store's own values for the pinned settings, as they were when tax was switched on.
	 */
	const SAVED_SETTINGS = 'lytrod_tax_saved_settings';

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

	/**
	 * Set while reading a pinned option's real stored value.
	 *
	 * @var bool
	 */
	private static $reading_raw = '';

	/**
	 * Read what is actually in the database, not what the pin would answer.
	 *
	 * @param string $option Option name.
	 * @return mixed
	 */
	public static function raw_option( $option ) {
		$previous = self::$reading_raw;

		// Named rather than boolean, so reading one pinned option does not switch off the other
		// three for anything that runs during the same call. finally, so a throw cannot leave the
		// pin permanently off.
		self::$reading_raw = (string) $option;

		try {
			return get_option( $option );
		} finally {
			self::$reading_raw = $previous;
		}
	}

	public static function init() {
		foreach ( self::PINNED as $option => $value ) {
			add_filter(
				'pre_option_' . $option,
				static function ( $current ) use ( $option, $value ) {
					return ( self::$reading_raw !== $option && self::is_on() ) ? $value : $current;
				}
			);

			/*
			 * Keep the pin out of the database.
			 *
			 * WC_Admin_Settings::save_fields() writes back whatever the form displayed, and the
			 * form reads through the filter above -- so one staff member saving
			 * WooCommerce -> Settings -> General while tax was on would have made the pinned
			 * values permanent, and turning tax off would not have undone it. While the switch is
			 * on, a save of these four is a no-op: the store's own value stays.
			 */
			add_filter(
				'pre_update_option_' . $option,
				static function ( $new_value, $old_value ) {
					return self::is_on() ? $old_value : $new_value;
				},
				10,
				2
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

		/*
		 * Record the store's own settings, once.
		 *
		 * Two things went wrong here. get_option() reads through the pin above, so a second run
		 * while already on recorded the pinned constants as "the store's own" -- and the next
		 * `off` then wrote those into the database for good, which is the leak this snapshot
		 * exists to prevent. And re-running `on` is normal: it is how --tax-success-plans gets
		 * flipped. So read the real stored value, and never overwrite a snapshot that exists.
		 */
		if ( ! is_array( get_option( self::SAVED_SETTINGS ) ) ) {
			$settings = array();

			foreach ( array_keys( self::PINNED ) as $option ) {
				$settings[ $option ] = self::raw_option( $option );
			}

			update_option( self::SAVED_SETTINGS, $settings, false );
		}
		update_option( self::SWITCH_OPTION, 'yes' );
	}

	/**
	 * Stop charging tax. Tax already on orders stays there, and is still owed to the state.
	 */
	public static function turn_off() {
		self::restore_success_plans();

		// The switch has to go off first: while it is on, the pin above blocks these writes.
		update_option( self::SWITCH_OPTION, 'no' );

		$settings = get_option( self::SAVED_SETTINGS, array() );

		if ( is_array( $settings ) ) {
			foreach ( $settings as $option => $value ) {
				if ( ! array_key_exists( $option, self::PINNED ) ) {
					continue;
				}

				/*
				 * Put back only what the pin itself left behind.
				 *
				 * is_on() needs the start date as well as the switch, so between `on` and that
				 * date nothing is pinned and staff can still change these deliberately. Restoring
				 * the snapshot unconditionally would quietly undo that. Only a value that now
				 * reads as the pinned constant can have come from the pin.
				 */
				if ( self::raw_option( $option ) === self::PINNED[ $option ] && $value !== self::PINNED[ $option ] ) {
					update_option( $option, $value );
				}
			}
		}

		delete_option( self::SAVED_SETTINGS );

		// Clear the short-lived cached rates, but keep the last rate found for each address:
		// those are the fallback a renewal depends on when the state cannot be reached.
		if ( class_exists( 'LTAX_Rates' ) ) {
			LTAX_Rates::purge();
		}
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
