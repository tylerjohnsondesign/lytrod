<?php
/**
 * WP-CLI commands for California sales tax.
 *
 * @package lytrod-tax
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `wp lytrod-tax`
 */
class LTAX_CLI {

	/**
	 * Show the rate for an address.
	 *
	 * ## OPTIONS
	 *
	 * <street>
	 * : Street address.
	 *
	 * <city>
	 * : City.
	 *
	 * <zip>
	 * : ZIP code.
	 *
	 * [--state=<state>]
	 * : Two-letter state.
	 * ---
	 * default: CA
	 * ---
	 *
	 * [--country=<country>]
	 * : Two-letter country.
	 * ---
	 * default: US
	 * ---
	 */
	public function rate( $args, $assoc_args ) {
		$address = array(
			'country'  => $assoc_args['country'],
			'state'    => $assoc_args['state'],
			'street'   => $args[0],
			'city'     => $args[1],
			'postcode' => $args[2],
		);

		if ( 0 !== strpos( LTAX_Rules::classify( $address ), 'california' ) ) {
			WP_CLI::success( 'No tax: not a California address.' );
			return;
		}

		$rate = LTAX_Rates::for_address( $address );

		WP_CLI::success( sprintf( '%s%% %s (source: %s, flag: %s)', $rate['rate'] * 100, $rate['area'], $rate['source'], $rate['flag'] ? $rate['flag'] : 'none' ) );
	}
}
