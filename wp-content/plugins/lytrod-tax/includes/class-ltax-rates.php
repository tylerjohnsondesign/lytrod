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
	 * Distinct addresses that must fail before the service is treated as down for everyone.
	 */
	const FAILURES_BEFORE_DOWN = 3;

	/**
	 * New lookups one visitor may start in a minute.
	 *
	 * Per visitor, not per site. A site-wide cap was itself a lever: whoever burned it put every
	 * other customer on the base rate. This bounds the outbound traffic one source can cause
	 * while leaving everyone else's pricing alone.
	 */
	const LOOKUPS_PER_VISITOR = 20;

	/**
	 * Where the address keys that have been written are listed.
	 */
	const INDEX = 'ltax_rate_index';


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
		/*
		 * Take whichever of the two is fresher.
		 *
		 * Reading the option first and only falling back to the transient meant a rate from last
		 * quarter shadowed a fresh one written by the checkout path, so every returning customer
		 * started a blocking lookup on each checkout keystroke.
		 */
		$saved     = LTAX_Rules::is_usable_rate( get_option( $key ) ) ? get_option( $key ) : null;
		$transient = get_transient( $key );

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
		 * The per-minute cap that used to sit here has gone.
		 *
		 * Exceeding it fell through to the base rate, so anyone who burned it -- their own
		 * requests were enough -- was handed a discount on their own order. A cap that mis-prices
		 * is worse than no cap. Repeat lookups of one address are still held off by the per-address
		 * wait below, and a real outage is held off by the breaker.
		 */
		$limited = ! self::visitor_may_look_up();
		$waiting = $limited || (bool) get_transient( $key . '_wait' ) || self::service_is_down();
		$outcome = $waiting ? array( 'found' => null, 'fail' => LTAX_Rules::FAIL_NONE ) : self::ask( $address );
		$found   = $outcome['found'];

		if ( $found ) {
			$found['time'] = time();

			if ( $persist ) {
				self::remember( $key, $found );
			} else {
				// Expires on its own, so an unbounded number of addresses cannot fill wp_options.
				set_transient( $key, $found, max( MINUTE_IN_SECONDS, min( self::FRESH_FOR, self::quarter_start() + ( 92 * DAY_IN_SECONDS ) - time() ) ) );
				self::index( $key );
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
			set_transient( $key . '_wait', 1, self::RETRY_AFTER );
		}

		if ( ! LTAX_Rules::is_usable_rate( $saved ) ) {
			return self::base( $limited ? 'rate_limited' : 'lookup_failed' );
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
		return (bool) get_transient( 'ltax_lookup_down' );
	}

	/**
	 * Whether this visitor may start another lookup.
	 *
	 * Exceeding it does not touch anything global: the visitor gets the base rate with a
	 * `rate_limited` flag on their own order, and every other customer is priced normally.
	 *
	 * @return bool
	 */
	private static function visitor_may_look_up() {
		/*
		 * The cap exists to bound one anonymous visitor, not our own batch work. Cron and WP-CLI
		 * have no visitor at all, so every renewal in a run would otherwise share a single bucket
		 * and everything past the twentieth would be priced at the base rate.
		 */
		if ( ( defined( 'WP_CLI' ) && WP_CLI ) || wp_doing_cron() ) {
			return true;
		}

		$bucket = 'ltax_seen_' . md5( self::visitor_key() . '|' . gmdate( 'YmdHi' ) );
		$count  = (int) get_transient( $bucket );

		if ( $count >= self::LOOKUPS_PER_VISITOR ) {
			return false;
		}

		set_transient( $bucket, $count + 1, 2 * MINUTE_IN_SECONDS );

		return true;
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
		if ( self::saved_time( $found ) <= self::saved_time( get_option( $key ) ) ) {
			return;
		}

		update_option( $key, $found, false );
		self::index( $key );
	}

	/**
	 * Note that a rate has been written under this key.
	 *
	 * purge() used to find its rows by scanning wp_options. With a persistent object cache
	 * installed transients never reach that table, so the scan matched nothing and `off` reported
	 * clearing everything while every cached rate survived. Keeping the keys means they can be
	 * deleted by name, which works either way.
	 *
	 * @param string $key Address key.
	 * @return void
	 */
	private static function index( $key ) {
		$keys = get_option( self::INDEX );
		$keys = is_array( $keys ) ? $keys : array();

		if ( in_array( $key, $keys, true ) ) {
			return;
		}

		$keys[] = $key;

		update_option( self::INDEX, array_slice( $keys, -500 ), false );
	}

	/**
	 * Who is asking, as far as we can tell.
	 *
	 * @return string
	 */
	private static function visitor_key() {
		$who = class_exists( 'WC_Geolocation' ) ? (string) WC_Geolocation::get_ip_address() : '';

		if ( '' === $who ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated -- Hashed, never printed.
			$who = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
		}

		return md5( $who );
	}

	/**
	 * Record a failing source, and trip the breaker once enough distinct ones have failed.
	 *
	 * Distinct visitors, not attempts and not addresses. One visitor can invent any number of
	 * addresses, and their own volume is what makes the service throttle or slow in the first
	 * place -- so neither count stops one person re-pricing the whole store. Several different
	 * visitors failing at once is what means the service is genuinely down.
	 *
	 * @return void
	 */
	private static function note_failure() {
		$failed = get_transient( 'ltax_lookup_failures' );
		$failed = is_array( $failed ) ? $failed : array();

		$failed[] = self::visitor_key();
		$failed   = array_slice( array_values( array_unique( $failed ) ), -20 );

		set_transient( 'ltax_lookup_failures', $failed, self::RETRY_AFTER );

		if ( LTAX_Rules::breaker_should_trip( $failed, self::FAILURES_BEFORE_DOWN ) ) {
			set_transient( 'ltax_lookup_down', 1, self::RETRY_AFTER );
			wc_get_logger()->warning( sprintf( 'Rate lookups paused: %d different visitors failed to reach the state service.', count( $failed ) ), array( 'source' => 'lytrod-tax' ) );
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

		$patterns = array( '_transient_ltax_rate\_%', '_transient_timeout_ltax_rate\_%' );

		if ( $include_saved ) {
			$patterns[] = 'ltax_rate\_%';
		}

		$removed = 0;

		// By name first: this is the only part that works behind a persistent object cache.
		$keys = get_option( self::INDEX );

		foreach ( is_array( $keys ) ? $keys : array() as $key ) {
			if ( get_transient( $key ) ) {
				delete_transient( $key );
				++$removed;
			}

			if ( $include_saved && get_option( $key ) ) {
				delete_option( $key );
				++$removed;
			}
		}

		if ( $include_saved ) {
			delete_option( self::INDEX );
		}

		// And a sweep of the table, for anything written before the index existed.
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
