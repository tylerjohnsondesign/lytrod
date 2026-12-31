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
	 * Attempts in a row that must fail before the service is treated as down.
	 *
	 * Attempts, not sources. Who is asking cannot be established here: WooCommerce reads the client
	 * address out of request headers the client sends, so a count of distinct visitors was forgeable
	 * from one machine -- and under WP-CLI and cron there is no visitor at all, so it stuck at one,
	 * never reached the threshold, and left a batch run making a blocking request per renewal right
	 * through an outage. Only a transport failure is counted (see classify_failure), so an address
	 * nobody can match never moves this.
	 */
	const FAILURES_BEFORE_DOWN = 3;

	/**
	 * How often one lookup is let through while the service counts as down, to see if it is back.
	 *
	 * Without it the pause always runs the full RETRY_AFTER, and every California address with no
	 * rate on file is charged the base rate for all of it. Probing shortens that to this.
	 */
	const PROBE_EVERY = MINUTE_IN_SECONDS;

	/**
	 * Option holding the generation that cached rates are keyed under.
	 *
	 * Named so the `ltax_rate\_%` sweep in purge() does not match it.
	 */
	const GENERATION = 'ltax_rates_generation';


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
		$hash  = self::address_hash( $address );
		$key   = 'ltax_rate_' . $hash;

		/*
		 * The short-lived copy carries a generation number; the durable one does not.
		 *
		 * purge() moves the generation on, which puts every cached rate out of reach in one write
		 * without having to find them -- the point being that a persistent object cache keeps
		 * transients out of the options table, where they cannot be found at all. The durable rows
		 * stay reachable because switching tax off must not throw away the last known rates.
		 */
		$cache = 'ltax_rate_' . self::generation() . '_' . $hash;
		/*
		 * Take whichever of the two is fresher.
		 *
		 * Reading the option first and only falling back to the transient meant a rate from last
		 * quarter shadowed a fresh one written by the checkout path, so every returning customer
		 * started a blocking lookup on each checkout keystroke.
		 */
		$saved     = LTAX_Rules::is_usable_rate( get_option( $key ) ) ? get_option( $key ) : null;
		$transient = get_transient( $cache );

		if ( LTAX_Rules::is_usable_rate( $transient ) && self::saved_time( $transient ) > self::saved_time( $saved ) ) {
			$saved = $transient;
		}

		/*
		 * A saved rate is only good until the next quarter.
		 *
		 * California district rates change on 1 January, 1 April, 1 July and 1 October. A flat
		 * 30-day life meant a rate looked up in March was still being charged at the end of
		 * April -- the wrong amount, collected and then remitted. Both conditions have to hold:
		 * same quarter, and not older than FRESH_FOR.
		 */
		$saved_time = self::saved_time( $saved );

		if ( LTAX_Rules::is_fresh( $saved_time, self::quarter_start(), time(), self::FRESH_FOR ) ) {
			/*
			 * Keep a durable copy when this is the call that puts a rate on an order.
			 *
			 * tax_order() runs calculate_totals() first, which reaches filter_rates() and writes a
			 * transient; record()'s persisting call then arrives milliseconds later, finds that
			 * transient fresh and returned here. Without this line the option row was never
			 * written at all -- so the "last known rate for this address" that a renewal falls
			 * back on when the state cannot be reached did not exist, and every such renewal got
			 * the statewide base rate instead.
			 */
			if ( $persist ) {
				self::remember( $key, $saved );
			}

			return self::result( $saved, 'state', $saved['flag'] );
		}

		/*
		 * There is no per-visitor cap, and there is no site-wide one either. Both have been tried
		 * here and both mis-priced.
		 *
		 * The site-wide one let whoever burned it put every other customer on the base rate. The
		 * per-visitor one could not be keyed on anything the visitor does not control, and it spent
		 * a token on every *decision* rather than every lookup -- so a signed-in customer typing
		 * their street, with their city and ZIP already filled in, reached the limit inside a minute
		 * and was charged 7.25% instead of their own rate.
		 *
		 * A cap that mis-prices is worse than no cap, because a failed lookup charges less than
		 * almost every real California rate: anything that can manufacture a failure is a discount.
		 * What bounds the traffic instead costs nobody their price -- one address is asked about
		 * once per RETRY_AFTER, and a service that is genuinely failing stops being called at all.
		 */
		$waiting = (bool) get_transient( $cache . '_wait' ) || self::service_is_down();
		$outcome = $waiting ? array( 'found' => null, 'fail' => LTAX_Rules::FAIL_NONE ) : self::ask( $address );
		$found   = $outcome['found'];

		if ( $found ) {
			$found['time'] = time();

			if ( $persist ) {
				self::remember( $key, $found );
			} else {
				// Expires on its own, so an unbounded number of addresses cannot fill wp_options.
				set_transient( $cache, $found, max( MINUTE_IN_SECONDS, min( self::FRESH_FOR, self::quarter_start() + ( 92 * DAY_IN_SECONDS ) - time() ) ) );
			}

			self::note_success();

			return self::result( $found, 'state', $found['flag'] );
		}

		/*
		 * Only a service failure counts towards the breaker. A refused address came from whoever
		 * typed it, and three invented ones must not be able to pause lookups for every customer
		 * and drop the store to the base rate.
		 */
		if ( ! $waiting && LTAX_Rules::FAIL_TRANSPORT === $outcome['fail'] ) {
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
			set_transient( $cache . '_wait', 1, self::RETRY_AFTER );
		}

		if ( ! LTAX_Rules::is_usable_rate( $saved ) ) {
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
	 * Ask the state about this address now, whatever has been skipped before it.
	 *
	 * For the one moment that matters: an order being placed. Everywhere else a lookup can be
	 * skipped -- there is a wait after a refused address and a pause after an outage -- and the
	 * last known or the statewide base rate is used instead. That is what has made every guard in
	 * this file turn into a pricing lever, because the base rate is lower than almost every real
	 * California rate, so manufacturing a failure is a discount.
	 *
	 * This takes the payoff away. Whatever happened while the customer was typing, the rate going
	 * onto the order is the answer to one more question, asked now. It is one request per order
	 * rather than one per keystroke, so it cannot be used to make the service fail in the first
	 * place -- and renewals deliberately do not use it, because a batch run through a real outage
	 * is exactly what the pause is for.
	 *
	 * @param array $address country, state, street, city, postcode.
	 * @return bool Whether a rate was found and kept.
	 */
	public static function refresh( $address ) {
		if ( 'california' !== LTAX_Rules::classify( $address ) ) {
			return false;
		}

		$outcome = self::ask( $address );

		if ( ! $outcome['found'] ) {
			if ( LTAX_Rules::FAIL_TRANSPORT === $outcome['fail'] ) {
				self::note_failure();
			}

			return false;
		}

		$found         = $outcome['found'];
		$found['time'] = time();

		self::remember( 'ltax_rate_' . self::address_hash( $address ), $found );
		self::note_success();

		return true;
	}

	/**
	 * The hash an address's rate is stored under. Only this is kept, never the address.
	 *
	 * @param array $address Address.
	 * @return string
	 */
	private static function address_hash( $address ) {
		return md5( strtolower( LTAX_Rules::tidy( $address['street'] ) . '|' . LTAX_Rules::tidy( $address['city'] ) . '|' . substr( LTAX_Rules::tidy( $address['postcode'] ), 0, 5 ) ) );
	}

	/**
	 * When a stored rate was written, or 0 if that cannot be told.
	 *
	 * Anything that is not a well-formed stored rate counts as having no time, so it is treated as
	 * stale and looked up again rather than trusted. Reading the key directly raised an
	 * "Undefined array key" warning on a partially written or older-format row.
	 *
	 * @param mixed $saved A stored rate, or anything else.
	 * @return int
	 */
	private static function saved_time( $saved ) {
		return is_array( $saved ) && isset( $saved['time'] ) && is_numeric( $saved['time'] ) ? (int) $saved['time'] : 0;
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
	 * @return array{found: array|null, fail: string}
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

		$transport = is_wp_error( $response );
		$code      = $transport ? 0 : (int) wp_remote_retrieve_response_code( $response );
		$found     = $transport ? null : LTAX_Rules::read_reply( $code, wp_remote_retrieve_body( $response ), $address['city'], $address['postcode'] );
		$fail      = LTAX_Rules::classify_failure( $transport, $code, (bool) $found );

		if ( ! $found ) {
			$why = $transport ? $response->get_error_message() : 'HTTP ' . $code;

			/*
			 * A 200 that still yields nothing means the reply was rejected rather than missing --
			 * almost always the ZIP guard. Record the shape of the address the service echoed back
			 * so the next failure is diagnosable, because without it a store-wide fallback to the
			 * base rate looks identical to the service being down.
			 *
			 * Digits are masked and only the tail is kept, so nothing identifying is written.
			 */
			if ( ! $transport && 200 === $code ) {
				$decoded = json_decode( wp_remote_retrieve_body( $response ), true );
				$echoed  = isset( $decoded['geocodeInfo']['formattedAddress'] ) ? (string) $decoded['geocodeInfo']['formattedAddress'] : '';
				$why    .= ', reply rejected. Address ended: "' . preg_replace( '/\d/', '#', substr( $echoed, -20 ) ) . '"';
			}

			wc_get_logger()->warning( 'No usable rate from the state (' . $fail . '): ' . $why, array( 'source' => 'lytrod-tax' ) );
		}

		return array(
			'found' => $found,
			'fail'  => $fail,
		);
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
		if ( ! get_transient( 'ltax_lookup_down' ) ) {
			return false;
		}

		/*
		 * Let one request through every PROBE_EVERY while it is paused.
		 *
		 * The pause is the window in which a California address with no rate on file is charged the
		 * base rate, so how long it outlives the outage is the thing worth shrinking. Probing finds
		 * the service again within a minute instead of whenever the pause happens to expire.
		 */
		if ( get_transient( 'ltax_lookup_probe' ) ) {
			return true;
		}

		set_transient( 'ltax_lookup_probe', 1, self::PROBE_EVERY );

		return false;
	}

	/**
	 * Keep a rate for this address beyond the life of a transient.
	 *
	 * Only ever moves forward: an older rate never overwrites a newer one.
	 *
	 * @param string $key   Address key.
	 * @param array  $found Rate to keep.
	 * @return void
	 */
	private static function remember( $key, $found ) {
		$have = get_option( $key );

		/*
		 * A row that cannot be used never blocks the write. Comparing timestamps alone meant a
		 * half-written row carrying a newer time kept the good rate out for good: never used,
		 * because is_usable_rate() rejects it, and never replaced.
		 */
		if ( LTAX_Rules::is_usable_rate( $have ) && self::saved_time( $found ) <= self::saved_time( $have ) ) {
			return;
		}

		update_option( $key, $found, false );
	}

	/**
	 * The generation that short-lived cached rates are keyed under.
	 *
	 * @return int
	 */
	private static function generation() {
		return (int) get_option( self::GENERATION, 0 );
	}

	/**
	 * Count one failure to reach the service, and pause lookups once enough have run together.
	 *
	 * Only transport failures get here, so an address the service will not match cannot move this
	 * however many times it is tried.
	 *
	 * @return void
	 */
	private static function note_failure() {
		$failures = (int) get_transient( 'ltax_lookup_failures' ) + 1;

		set_transient( 'ltax_lookup_failures', $failures, self::RETRY_AFTER );

		if ( LTAX_Rules::breaker_should_trip( $failures, self::FAILURES_BEFORE_DOWN ) ) {
			set_transient( 'ltax_lookup_down', 1, self::RETRY_AFTER );

			// Hold the first probe off for a full PROBE_EVERY, or the next request straight after
			// the breaker trips is the probe and the pause never actually pauses anything.
			set_transient( 'ltax_lookup_probe', 1, self::PROBE_EVERY );
			wc_get_logger()->warning( sprintf( 'Rate lookups paused: %d attempts in a row could not reach the state service.', $failures ), array( 'source' => 'lytrod-tax' ) );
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
		delete_transient( 'ltax_lookup_probe' );
	}


	/**
	 * Drop cached rates.
	 *
	 * Keeps the durable per-address rates by default. Those are the "last rate found for this
	 * address" the original plan promised to keep, and the renewal path now leans on them: when
	 * the state cannot be reached mid-renewal they are the difference between the right rate and
	 * the statewide base rate. Switching tax off should not throw them away.
	 *
	 * @param bool $include_saved Also remove the durable rates.
	 * @return int Rows removed.
	 */
	public static function purge( $include_saved = false ) {
		global $wpdb;

		/*
		 * Move the generation on first.
		 *
		 * Every short-lived rate is keyed under it, so one write puts all of them out of reach at
		 * once -- including the ones a persistent object cache holds, which never reach the options
		 * table and so cannot be found by the sweep below at all. They expire on their own.
		 *
		 * This replaces a list of written keys kept in an option. That list was read, modified and
		 * written on the checkout path for every new address, by anyone, signed in or not: two
		 * checkouts at once lost each other's entries, and it kept only the newest 500 in
		 * first-written order, so a key used every day aged out behind addresses typed once.
		 */
		update_option( self::GENERATION, self::generation() + 1, true );

		$patterns = array( '_transient_ltax_rate\_%', '_transient_timeout_ltax_rate\_%' );

		if ( $include_saved ) {
			$patterns[] = 'ltax_rate\_%';
		}

		$removed = 0;

		// A sweep of the table as well, so the rows go rather than sitting until they expire.
		foreach ( $patterns as $pattern ) {
			$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $pattern ) );

			foreach ( $names as $name ) {
				delete_option( $name );

				/*
				 * Evict this key only. The previous version called wp_cache_flush(), which on a
				 * store with a persistent object cache emptied everything and gave the whole site
				 * a cold start on the next request.
				 */
				wp_cache_delete( $name, 'options' );

				if ( 0 === strpos( $name, '_transient_' ) ) {
					wp_cache_delete( str_replace( array( '_transient_timeout_', '_transient_' ), '', $name ), 'transient' );
				}

				++$removed;
			}
		}

		return $removed;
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
