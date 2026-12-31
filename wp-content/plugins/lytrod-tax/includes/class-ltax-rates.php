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
	 * Consecutive failures before the service is treated as down for everyone.
	 */
	const FAILURES_BEFORE_DOWN = 3;

	/**
	 * Most new lookups started in one minute, across the whole site.
	 */
	const LOOKUPS_PER_MINUTE = 30;

	/**
	 * The rate for a California address. Always returns one.
	 *
	 * @param array $address country, state, street, city, postcode.
	 * @param bool  $persist  Keep this rate permanently. True only when it is going onto an order;
	 *                        an address merely typed into checkout gets a transient instead, so a
	 *                        visitor cannot leave a row behind for every address they invent.
	 * @return array rate, area, tac, source (state, saved, cache_stale or base) and flag.
	 */
	public static function for_address( $address, $persist = false ) {
		if ( 'california' !== LTAX_Rules::classify( $address ) ) {
			return self::base( 'incomplete_address' );
		}

		// Only a hash of the address is stored, never the address.
		$key   = 'ltax_rate_' . md5( strtolower( preg_replace( '/\s+/', ' ', trim( $address['street'] ) . '|' . trim( $address['city'] ) . '|' . substr( trim( $address['postcode'] ), 0, 5 ) ) ) );
		$saved = get_option( $key );

		if ( ! is_array( $saved ) ) {
			$saved = get_transient( $key );
		}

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

		$waiting = (bool) get_transient( $key . '_wait' ) || self::service_is_down() || ! self::may_start_lookup();
		$found   = $waiting ? null : self::ask( $address );

		if ( $found ) {
			$found['time'] = time();

			if ( $persist ) {
				update_option( $key, $found, false );
			} else {
				// Expires on its own, so an unbounded number of addresses cannot fill wp_options.
				set_transient( $key, $found, max( MINUTE_IN_SECONDS, min( self::FRESH_FOR, self::quarter_start() + ( 92 * DAY_IN_SECONDS ) - time() ) ) );
			}

			self::note_success();

			return self::result( $found, 'state', $found['flag'] );
		}

		if ( ! $waiting ) {
			self::note_failure();
		}

		/*
		 * Only start the clock on an attempt that actually happened.
		 *
		 * Arming it unconditionally pushed the window five minutes further out every time the
		 * lookup was skipped -- and update_order_review fires on every checkout field change, so a
		 * customer filling in the form kept their own window open indefinitely and stayed on the
		 * fallback rate for the whole session, even after the service recovered.
		 */
		if ( ! $waiting ) {
			set_transient( $key . '_wait', 1, self::RETRY_AFTER );
		}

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
				'timeout'    => 3,
				// WordPress would otherwise send the store's address in this header.
				'user-agent' => 'Sales tax rate lookup',
			)
		);

		$found = is_wp_error( $response ) ? null : LTAX_Rules::read_reply( wp_remote_retrieve_response_code( $response ), wp_remote_retrieve_body( $response ), $address['city'], $address['postcode'] );

		if ( ! $found ) {
			$why = is_wp_error( $response )
				? $response->get_error_message()
				: 'HTTP ' . wp_remote_retrieve_response_code( $response );

			/*
			 * A 200 that still yields nothing means the reply was rejected rather than missing --
			 * almost always the ZIP guard. Record the shape of the address the service echoed back
			 * so the next failure is diagnosable, because without it a store-wide fallback to the
			 * base rate looks identical to the service being down.
			 *
			 * Digits are masked and only the tail is kept, so nothing identifying is written.
			 */
			if ( ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response ) ) {
				$decoded = json_decode( wp_remote_retrieve_body( $response ), true );
				$echoed  = isset( $decoded['geocodeInfo']['formattedAddress'] ) ? (string) $decoded['geocodeInfo']['formattedAddress'] : '';
				$why    .= ', reply rejected. Address ended: "' . preg_replace( '/\d/', '#', substr( $echoed, -20 ) ) . '"';
			}

			wc_get_logger()->warning( 'No usable rate from the state: ' . $why, array( 'source' => 'lytrod-tax' ) );
		}

		return $found;
	}

	/**
	 * Whether the service is currently considered down for everyone.
	 *
	 * The per-address wait only protects against one bad address. During a real outage every
	 * address is a new hash, so without this a visitor typing into checkout could start one
	 * five-second request after another indefinitely.
	 *
	 * @return bool
	 */
	private static function service_is_down() {
		return (bool) get_transient( 'ltax_lookup_down' );
	}

	/**
	 * Count a failure, and trip the breaker once there have been enough in a row.
	 *
	 * @return void
	 */
	private static function note_failure() {
		$streak = (int) get_transient( 'ltax_lookup_failures' ) + 1;

		set_transient( 'ltax_lookup_failures', $streak, self::RETRY_AFTER );

		if ( $streak >= self::FAILURES_BEFORE_DOWN ) {
			set_transient( 'ltax_lookup_down', 1, self::RETRY_AFTER );
			wc_get_logger()->warning( 'Rate lookups paused: the state service failed ' . $streak . ' times in a row.', array( 'source' => 'lytrod-tax' ) );
		}
	}

	/**
	 * Clear the failure streak after a lookup works.
	 *
	 * @return void
	 */
	private static function note_success() {
		delete_transient( 'ltax_lookup_failures' );
		delete_transient( 'ltax_lookup_down' );
	}

	/**
	 * Whether another new lookup may start this minute.
	 *
	 * Caps outbound traffic whoever is driving it. A visitor can reach this through
	 * ?wc-ajax=update_order_review without logging in, and each uncached address costs a
	 * blocking request.
	 *
	 * @return bool
	 */
	private static function may_start_lookup() {
		$window = 'ltax_lookups_' . gmdate( 'YmdHi' );
		$count  = (int) get_transient( $window );

		if ( $count >= self::LOOKUPS_PER_MINUTE ) {
			return false;
		}

		set_transient( $window, $count + 1, 2 * MINUTE_IN_SECONDS );

		return true;
	}

	/**
	 * Forget every saved rate. Called when the tax is switched off.
	 *
	 * @return int Rows removed.
	 */
	public static function purge() {
		global $wpdb;

		$options = (int) $wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'ltax_rate\\_%' OR option_name LIKE '_transient_ltax_rate\\_%' OR option_name LIKE '_transient_timeout_ltax_rate\\_%'" );

		wp_cache_flush();

		return $options;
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
