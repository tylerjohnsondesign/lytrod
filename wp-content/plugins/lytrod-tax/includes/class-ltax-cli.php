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

	/**
	 * List the customers who would get a notice, and send it only when told to.
	 *
	 * ## OPTIONS
	 *
	 * <type>
	 * : Which notice.
	 * ---
	 * options:
	 *   - tax
	 *   - address
	 * ---
	 *
	 * [--customer=<id>]
	 * : Only this customer.
	 *
	 * [--send]
	 * : Send the emails. Without it, nothing is sent.
	 */
	public function notice( $args, $assoc_args ) {
		$type       = $args[0];
		$recipients = LTAX_Notices::recipients( $type );

		if ( isset( $assoc_args['customer'] ) ) {
			$recipients = array_intersect_key( $recipients, array( (int) $assoc_args['customer'] => 1 ) );
		}

		if ( empty( $assoc_args['send'] ) ) {
			WP_CLI\Utils\format_items( 'table', $recipients, array( 'id', 'email', 'sent' ) );
			WP_CLI::success( count( $recipients ) . ' customers. Preview only, nothing was sent.' );
			return;
		}

		if ( ! LTAX_Settings::is_on() ) {
			WP_CLI::error( 'Sales tax is off, so these emails would be wrong. Nothing was sent.' );
		}

		$sent = 0;

		foreach ( $recipients as $customer ) {
			$sent += LTAX_Notices::send( $type, $customer ) ? 1 : 0;
		}

		WP_CLI::success( sprintf( '%d sent, %d skipped or failed.', $sent, count( $recipients ) - $sent ) );
	}
}
