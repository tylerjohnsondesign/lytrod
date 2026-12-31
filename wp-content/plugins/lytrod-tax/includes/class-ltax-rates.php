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
	 * Longest a saved rate is trusted, even inside the same quarter.
	 *
	 * The quarter boundary is the rule that matters -- see quarter_start() -- but a rate saved
	 * early in a long quarter should still be refreshed occasionally.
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

		/*
		 * A saved rate is only good until the next quarter.
		 *
		 * California district rates change on 1 January, 1 April, 1 July and 1 October. A flat
		 * 30-day life meant a rate looked up in March was still being charged at the end of
		 * April -- the wrong amount, collected and then remitted. Both conditions have to hold:
		 * same quarter, and not older than FRESH_FOR.
		 */
		$saved_time = is_array( $saved ) ? (int) $saved['time'] : 0;
		$fresh      = $saved_time >= self::quarter_start() && $saved_time > time() - self::FRESH_FOR;

		if ( $fresh ) {
			return self::result( $saved, 'state', $saved['flag'] );
		}

		$found = get_transient( $key . '_wait' ) ? null : self::ask( $address );

		if ( $found ) {
			update_option( $key, $found + array( 'time' => time() ), false );

			return self::result( $found, 'state', $found['flag'] );
		}

		set_transient( $key . '_wait', 1, self::RETRY_AFTER );

		if ( ! is_array( $saved ) ) {
			return self::base( 'lookup_failed' );
		}

		/*
		 * Falling back to a saved rate. Say so in `source` rather than reporting 'state', which
		 * made a stale rate indistinguishable from a fresh lookup on the order and kept it out of
		 * the flagged-orders filter entirely.
		 */
		return $saved_time >= self::quarter_start()
			? self::result( $saved, 'saved', 'lookup_failed' )
			: self::result( $saved, 'cache_stale', 'stale_rate' );
	}

	/**
	 * Midnight on the first day of the current calendar quarter, in the store's timezone.
	 *
	 * @return int
	 */
	public static function quarter_start() {
		$timezone = function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );
		$now      = new DateTimeImmutable( 'now', $timezone );
		$month    = (int) $now->format( 'n' );

		return $now->setDate( (int) $now->format( 'Y' ), $month - ( ( $month - 1 ) % 3 ), 1 )
			->setTime( 0, 0, 0 )
			->getTimestamp();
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
