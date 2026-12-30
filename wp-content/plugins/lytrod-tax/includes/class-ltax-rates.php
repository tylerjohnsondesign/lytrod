<?php
/**
 * Finds the sales tax rate for a California address, using the state's own rate service.
 *
 * @package lytrod-tax
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LTAX_Rates {

	const ENDPOINT = 'https://services.maps.cdtfa.ca.gov/api/taxrate/GetRateByAddress';

	/**
	 * How long a saved rate is used before the service is asked again.
	 */
	const FRESH_FOR = 30 * DAY_IN_SECONDS;

	/**
	 * How long to wait after a failure, so an outage does not slow every checkout refresh.
	 */
	const RETRY_AFTER = 5 * MINUTE_IN_SECONDS;

	/**
	 * The rate for a California address. Always returns one.
	 *
	 * @param array $address country, state, street, city, postcode.
	 * @return array rate, area, tac, source (state, saved or base) and flag.
	 */
	public static function for_address( $address ) {
		if ( 'california' !== LTAX_Rules::classify( $address ) ) {
			return self::base( 'incomplete_address' );
		}

		// Only a hash of the address is stored, never the address.
		$key   = 'ltax_rate_' . md5( strtolower( preg_replace( '/\s+/', ' ', trim( $address['street'] ) . '|' . trim( $address['city'] ) . '|' . substr( trim( $address['postcode'] ), 0, 5 ) ) ) );
		$saved = get_option( $key );

		if ( is_array( $saved ) && $saved['time'] > time() - self::FRESH_FOR ) {
			return self::result( $saved, 'state', $saved['flag'] );
		}

		$found = get_transient( $key . '_wait' ) ? null : self::ask( $address );

		if ( $found ) {
			update_option( $key, $found + array( 'time' => time() ), false );

			return self::result( $found, 'state', $found['flag'] );
		}

		set_transient( $key . '_wait', 1, self::RETRY_AFTER );

		return is_array( $saved ) ? self::result( $saved, 'saved', 'lookup_failed' ) : self::base( 'lookup_failed' );
	}

	/**
	 * Ask the state's service. Sends the street, city and ZIP code, and nothing else.
	 *
	 * @param array $address Address.
	 * @return array|null
	 */
	private static function ask( $address ) {
		$url = add_query_arg(
			array(
				'address' => rawurlencode( trim( $address['street'] ) ),
				'city'    => rawurlencode( trim( $address['city'] ) ),
				'zip'     => rawurlencode( substr( trim( $address['postcode'] ), 0, 5 ) ),
			),
			self::ENDPOINT
		);

		$response = wp_remote_get(
			$url,
			array(
				'timeout'    => 5,
				// WordPress would otherwise send the store's address in this header.
				'user-agent' => 'Sales tax rate lookup',
			)
		);

		$found = is_wp_error( $response ) ? null : LTAX_Rules::read_reply( wp_remote_retrieve_response_code( $response ), wp_remote_retrieve_body( $response ), $address['city'], $address['postcode'] );

		if ( ! $found ) {
			wc_get_logger()->warning(
				'No usable rate from the state: ' . ( is_wp_error( $response ) ? $response->get_error_message() : 'HTTP ' . wp_remote_retrieve_response_code( $response ) ),
				array( 'source' => 'lytrod-tax' )
			);
		}

		return $found;
	}

	private static function base( $flag ) {
		return self::result(
			array(
				'rate' => LTAX_Rules::BASE_RATE,
				'area' => 'Statewide Base Rate',
				'tac'  => '',
			),
			'base',
			$flag
		);
	}

	private static function result( $found, $source, $flag ) {
		return array(
			'rate'   => $found['rate'],
			'area'   => $found['area'],
			'tac'    => $found['tac'],
			'source' => $source,
			'flag'   => $flag,
		);
	}
}
