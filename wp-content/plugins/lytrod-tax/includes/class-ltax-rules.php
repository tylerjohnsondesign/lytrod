<?php
/**
 * The tax rules that need no WordPress, so tests/run.php can check them directly.
 *
 * @package lytrod-tax
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LTAX_Rules {

	/**
	 * Statewide base rate, charged when the exact local rate cannot be found.
	 */
	const BASE_RATE = 0.0725;

	/**
	 * No California area is near this. Anything above it is a malformed reply.
	 */
	const MAX_RATE = 0.15;

	/**
	 * Whether a stored rate is complete enough to charge somebody.
	 *
	 * A row carrying only a timestamp passed the freshness check and was handed straight back, so
	 * the caller read a missing `rate` as null and charged nothing -- recorded as a clean state
	 * lookup with no flag, which kept it out of the flagged-orders filter. Anything not fully
	 * formed counts as not being there at all, and the address is looked up again.
	 *
	 * @param mixed $saved A stored rate, or anything else.
	 * @return bool
	 */
	public static function is_usable_rate( $saved ) {
		if ( ! is_array( $saved ) ) {
			return false;
		}

		foreach ( array( 'rate', 'area', 'tac', 'flag', 'time' ) as $field ) {
			if ( ! array_key_exists( $field, $saved ) ) {
				return false;
			}
		}

		return is_numeric( $saved['rate'] ) && is_numeric( $saved['time'] );
	}

	/**
	 * Whether a run of failures means the service should stop being called.
	 *
	 * Attempts in a row, cleared by any success. Counting distinct *visitors* was tried and could
	 * not work: the only identifier available is the client address WooCommerce reads out of
	 * request headers the client sends, so one machine presents as any number of visitors -- and
	 * WP-CLI and cron have no visitor at all, so the count never passed one and a batch run kept
	 * calling a dead service once per renewal.
	 *
	 * This is safe to count by attempt only because the caller excludes FAIL_ADDRESS. A reply that
	 * refuses an address is chosen by whoever typed it; the service failing is not.
	 *
	 * @param int $failures Consecutive transport failures in this window.
	 * @param int $needed   How many before the service counts as down.
	 * @return bool
	 */
	public static function breaker_should_trip( $failures, $needed ) {
		return (int) $failures >= (int) $needed;
	}

	/**
	 * One spelling of a value, with runs of whitespace collapsed.
	 *
	 * The cache key normalised whitespace and the city comparison in read_reply() did not, so
	 * "Los  Angeles" and "Los Angeles" were one address for caching and two for choosing a rate:
	 * the doubled spelling matched no city at a boundary and silently took the lowest rate going.
	 *
	 * @param mixed $text Value.
	 * @return string
	 */
	public static function tidy( $text ) {
		return trim( preg_replace( '/\s+/', ' ', (string) $text ) );
	}

	/**
	 * Whether a saved rate can still be used.
	 *
	 * Two conditions, and both have to hold. District rates change on 1 January, 1 April,
	 * 1 July and 1 October, so a rate from a previous quarter is wrong however recently it was
	 * written -- that is the condition that matters. The age limit is a second, looser guard for
	 * a rate saved early in a long quarter.
	 *
	 * @param int $saved_time    When the rate was written.
	 * @param int $quarter_start Start of the current quarter.
	 * @param int $now           Now.
	 * @param int $max_age       Longest a rate is trusted inside its own quarter, in seconds.
	 * @return bool
	 */
	public static function is_fresh( $saved_time, $quarter_start, $now, $max_age ) {
		$saved_time = (int) $saved_time;

		if ( $saved_time <= 0 ) {
			return false;
		}

		return $saved_time >= (int) $quarter_start && $saved_time > (int) $now - (int) $max_age;
	}

	/**
	 * A lookup that worked.
	 */
	const FAIL_NONE = '';

	/**
	 * The service could not be reached, or answered with its own error.
	 */
	const FAIL_TRANSPORT = 'transport';

	/**
	 * The service answered, but would not give a rate for that address.
	 */
	const FAIL_ADDRESS = 'address';

	/**
	 * Tell "the service is down" apart from "the service refused this address".
	 *
	 * This separation is what stops a visitor pausing lookups for everybody. A refused address is
	 * chosen by whoever typed it -- and `?wc-ajax=update_order_review` needs no login -- so it must
	 * never count towards anything global. Only the service failing on its own does.
	 *
	 * @param bool $transport_error Whether the request itself failed.
	 * @param int  $code            HTTP status, 0 when there was none.
	 * @param bool $usable          Whether a rate was read from the reply.
	 * @return string One of the FAIL_* constants.
	 */
	public static function classify_failure( $transport_error, $code, $usable ) {
		if ( $usable ) {
			return self::FAIL_NONE;
		}

		if ( $transport_error ) {
			return self::FAIL_TRANSPORT;
		}

		$code = (int) $code;

		// No status, the service's own errors, and being throttled are all the service.
		if ( 0 === $code || 429 === $code || $code >= 500 ) {
			return self::FAIL_TRANSPORT;
		}

		return self::FAIL_ADDRESS;
	}

	/**
	 * Read a reply from the state's rate service.
	 *
	 * The service reports "High" confidence even when it has matched a different town: a
	 * made-up Sacramento street came back as Redding. So its confidence is ignored, and the
	 * ZIP code it matched must be the one the customer entered.
	 *
	 * @param int    $code     HTTP status.
	 * @param string $body     Reply body.
	 * @param string $city     City the customer entered.
	 * @param string $postcode ZIP code the customer entered.
	 * @return array|null rate, area, tac, flag. Null when the reply cannot be trusted.
	 */
	public static function read_reply( $code, $body, $city, $postcode ) {
		$data = 200 === (int) $code ? json_decode( $body, true ) : null;

		if ( empty( $data['taxRateInfo'] ) || ! is_array( $data['taxRateInfo'] ) ) {
			return null;
		}

		$matched = isset( $data['geocodeInfo']['formattedAddress'] ) ? (string) $data['geocodeInfo']['formattedAddress'] : '';

		/*
		 * The ZIP the service matched must be the one that was entered -- its own confidence
		 * score cannot be trusted, as a made-up Sacramento street came back as Redding marked
		 * "High".
		 *
		 * The pattern has to tolerate however the service writes the state, because this guard is
		 * the only thing between a good reply and the whole store silently falling back to the
		 * base rate. A comma or full stop before the ZIP, "California" spelled out, or lower case
		 * all have to pass; a genuinely different ZIP still must not.
		 */
		if ( ! preg_match( '/\b(?:CA|CALIF|CALIFORNIA)\b[\s,.]*(\d{5})/i', $matched, $m ) || substr( trim( $postcode ), 0, 5 ) !== $m[1] ) {
			return null;
		}

		$rates = array();

		foreach ( $data['taxRateInfo'] as $row ) {
			$rate = isset( $row['rate'] ) ? (float) $row['rate'] : 0.0;

			if ( $rate < self::BASE_RATE || $rate > self::MAX_RATE ) {
				return null;
			}

			$rates[] = array(
				'rate' => $rate,
				'area' => ucwords( strtolower( (string) ( $row['jurisdiction'] ?? '' ) ) ),
				'tac'  => (string) ( $row['tac'] ?? '' ),
				'flag' => '',
				'city' => strtolower( self::tidy( $row['city'] ?? '' ) ),
			);
		}

		// Near a boundary the service returns several areas.
		$found = null;

		foreach ( $rates as $rate ) {
			if ( strtolower( self::tidy( $city ) ) === $rate['city'] ) {
				$found = $rate;
				break;
			}
		}

		if ( ! $found ) {
			usort(
				$rates,
				static function ( $a, $b ) {
					return $a['rate'] <=> $b['rate'];
				}
			);

			$found         = $rates[0];
			$found['flag'] = count( $rates ) > 1 ? 'several_rates' : '';
		}

		unset( $found['city'] );

		return $found;
	}

	/**
	 * Where an address is, as far as California tax is concerned.
	 *
	 * @param array $address country, state, street, city, postcode.
	 * @return string california, california_partial, elsewhere or unknown.
	 */
	public static function classify( $address ) {
		$country = strtoupper( trim( (string) $address['country'] ) );
		$state   = strtoupper( trim( (string) $address['state'] ) );

		if ( '' !== $country && 'US' !== $country ) {
			return 'elsewhere';
		}

		if ( '' === $state ) {
			return 'unknown';
		}

		if ( 'CA' !== $state ) {
			return 'elsewhere';
		}

		foreach ( array( 'street', 'city', 'postcode' ) as $part ) {
			if ( '' === trim( (string) $address[ $part ] ) ) {
				return 'california_partial';
			}
		}

		return 'california';
	}
}
