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
				'city' => strtolower( trim( (string) ( $row['city'] ?? '' ) ) ),
			);
		}

		// Near a boundary the service returns several areas.
		$found = null;

		foreach ( $rates as $rate ) {
			if ( strtolower( trim( $city ) ) === $rate['city'] ) {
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
