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
	 * Option holding when the recovery probe was last taken.
	 */
	const PROBE = 'ltax_lookup_probe';

	/**
	 * Prefix of the options a failing lookup claims a slot in. One per FAILURES_BEFORE_DOWN.
	 */
	const FAILURES = 'ltax_lookup_fail_';

	/**
	 * Cart figures one visitor may start a lookup for in a minute.
	 *
	 * This caps what is *shown*, never what is charged: past it the cart shows no tax line and the
	 * order is still priced from a real answer when it is placed. Who is asking is read out of
	 * request headers and so cannot be trusted, which is exactly why it is not allowed to decide a
	 * price.
	 */
	const LOOKUPS_PER_VISITOR = 20;


	/**
	 * The rate for a California address.
	 *
	 * @param array $address  country, state, street, city, postcode.
	 * @param bool  $persist  Keep this rate permanently. True only when it is going onto an order;
	 *                        an address merely typed into checkout gets a transient instead, so a
	 *                        visitor cannot leave a row behind for every address they invent.
	 * @param bool  $estimate This is the figure shown in the cart, not the figure anybody is
	 *                        charged. Only these may be given up on -- see the cap below.
	 * @return array rate, area, tac, source (state, saved, cache_stale, base or none) and flag.
	 *               `none` means no figure could be shown; it never means a rate of zero.
	 */
	public static function for_address( $address, $persist = false, $estimate = false ) {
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
		$saved = self::best_known( $key, $cache );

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
		 * A cap on the cart figure only, and it can never reach a price.
		 *
		 * Two earlier caps did. A site-wide one let whoever burned it put every other customer on
		 * the base rate; a per-visitor one spent a token on every decision rather than every
		 * lookup, so a customer typing their street with city and ZIP already filled in hit it
		 * inside a minute and was charged 7.25%. Both mis-priced, because a failed lookup charges
		 * less than almost every real California rate -- so anything that can manufacture a
		 * failure is a discount.
		 *
		 * This one gives up on *showing a figure* instead of inventing one. The cart shows no tax
		 * line, the customer is told it is worked out when they place the order, and the order
		 * itself is always priced from a real answer at LTAX_Checkout::verify_address(). Forging
		 * the identity it is keyed on -- and WooCommerce reads that out of request headers -- buys
		 * more lookups and nothing else.
		 */
		if ( $estimate && ! self::visitor_may_look_up() ) {
			return self::none();
		}

		$waiting = (bool) get_transient( $cache . '_wait' ) || self::service_is_down();
		$outcome = $waiting ? array( 'found' => null, 'fail' => LTAX_Rules::FAIL_NONE ) : self::ask( $address );
		$found   = $outcome['found'];

		if ( $found ) {
			$found['time'] = time();

			if ( $persist ) {
				self::remember( $key, $found );
			} else {
				// Expires on its own, so an unbounded number of addresses cannot fill wp_options.
				self::keep_briefly( $cache, $found );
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
		 * Hand the recovery probe back when the address was the problem.
		 *
		 * service_is_down() takes the probe before it can know what the answer will be, and an
		 * address the state will not match says nothing about whether the service is up. Keeping
		 * the token would let anyone hold the pause open for its full length by sending one
		 * invented address a minute -- and the pause is what puts every uncached California
		 * address on the base rate.
		 */
		if ( ! $waiting && LTAX_Rules::FAIL_ADDRESS === $outcome['fail'] ) {
			self::release_probe();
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
	 * The best rate on file for an address: whichever of the two copies is fresher.
	 *
	 * Reading the durable row first and only falling back to the short-lived one meant a rate from
	 * last quarter shadowed a fresh one written by the checkout path, so every returning customer
	 * started a blocking lookup on each checkout keystroke.
	 *
	 * @param string $key   Durable key.
	 * @param string $cache Short-lived key.
	 * @return array|null
	 */
	private static function best_known( $key, $cache ) {
		$saved     = LTAX_Rules::is_usable_rate( get_option( $key ) ) ? get_option( $key ) : null;
		$transient = get_transient( $cache );

		if ( LTAX_Rules::is_usable_rate( $transient ) && self::saved_time( $transient ) > self::saved_time( $saved ) ) {
			$saved = $transient;
		}

		return $saved;
	}

	/**
	 * Keep a rate for as long as it can be trusted, and no longer than its own quarter.
	 *
	 * @param string $cache Short-lived key.
	 * @param array  $found Rate.
	 * @return void
	 */
	private static function keep_briefly( $cache, $found ) {
		set_transient( $cache, $found, max( MINUTE_IN_SECONDS, min( self::FRESH_FOR, self::quarter_start() + ( 92 * DAY_IN_SECONDS ) - time() ) ) );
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
	 * This takes the payoff away. Whatever happened while the customer was typing, the order is
	 * priced from an answer given now. It is one request per checkout rather than one per
	 * keystroke, so it cannot be used to make the service fail in the first place -- and renewals
	 * deliberately do not use it, because a batch run through a real outage is exactly what the
	 * pause is for.
	 *
	 * What comes back matters as much as whether it worked, so the caller gets the failure class
	 * rather than a yes or no. The two are not the same thing: an address the state cannot match
	 * is the customer's to correct, and an outage is nobody's.
	 *
	 * Only the short-lived copy is written. The durable row is for addresses that reached an
	 * order, and this runs before one exists -- otherwise an unpaid checkout would leave a
	 * permanent row behind for every address somebody tried.
	 *
	 * @param array $address country, state, street, city, postcode.
	 * @return string One of the LTAX_Rules::FAIL_* constants. FAIL_NONE means a rate is on file.
	 */
	public static function verify( $address ) {
		if ( 'california' !== LTAX_Rules::classify( $address ) ) {
			return LTAX_Rules::FAIL_NONE;
		}

		$hash  = self::address_hash( $address );
		$cache = 'ltax_rate_' . self::generation() . '_' . $hash;

		// Already answered while they were typing. Asking again would be a second request for a
		// reply we have, and the cart is already showing it.
		if ( LTAX_Rules::is_fresh( self::saved_time( self::best_known( 'ltax_rate_' . $hash, $cache ) ), self::quarter_start(), time(), self::FRESH_FOR ) ) {
			return LTAX_Rules::FAIL_NONE;
		}

		$outcome = self::ask( $address );

		if ( ! $outcome['found'] ) {
			if ( LTAX_Rules::FAIL_TRANSPORT === $outcome['fail'] ) {
				self::note_failure();
			}

			return $outcome['fail'];
		}

		$found         = $outcome['found'];
		$found['time'] = time();

		self::keep_briefly( $cache, $found );
		self::note_success();

		return LTAX_Rules::FAIL_NONE;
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
				'address' => rawurlencode( LTAX_Rules::tidy( $address['street'] ) ),
				'city'    => rawurlencode( LTAX_Rules::tidy( $address['city'] ) ),
				'zip'     => rawurlencode( substr( LTAX_Rules::tidy( $address['postcode'] ), 0, 5 ) ),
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
		return ! self::claim( self::PROBE, self::PROBE_EVERY );
	}

	/**
	 * Take a slot, if it is free or has gone stale. Only one caller can win.
	 *
	 * get-then-set is no use here. Every one of these decisions is made while several requests are
	 * blocked on the same 3-second lookup, so they all read the same value and all write the same
	 * answer: the probe let a whole burst through instead of one request, and the failure count
	 * advanced once per wave instead of once per failure. add_option() is an INSERT that fails on
	 * a duplicate key, and the UPDATE below only matches if the row still holds what was read, so
	 * exactly one caller comes away with the slot.
	 *
	 * @param string $name  Option name.
	 * @param int    $after How long a held slot stays held, in seconds.
	 * @return bool Whether this caller took it.
	 */
	private static function claim( $name, $after ) {
		global $wpdb;

		$now  = time();
		$held = (int) get_option( $name, 0 );

		if ( $held > $now - (int) $after ) {
			return false;
		}

		if ( ! $held && add_option( $name, $now, '', false ) ) {
			return true;
		}

		$took = (int) $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
				(string) $now,
				$name,
				(string) $held
			)
		);

		// The row was written behind get_option()'s back, so drop what it cached.
		wp_cache_delete( $name, 'options' );

		return 1 === $took;
	}

	/**
	 * Hand the recovery probe back, so the next caller may use it.
	 *
	 * @return void
	 */
	private static function release_probe() {
		update_option( self::PROBE, 0, false );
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
		$now  = time();
		$held = 0;

		/*
		 * One slot per failure, each taken by exactly one request. Counting into a single row did
		 * not survive concurrency: during an outage every lookup blocks for seconds, so the
		 * requests that fail together all read the same count and all write the same answer, and
		 * the count advanced once per wave rather than once per failure -- in the one situation
		 * the breaker exists for.
		 */
		for ( $slot = 1; $slot <= self::FAILURES_BEFORE_DOWN; $slot++ ) {
			$name = self::FAILURES . $slot;

			if ( self::claim( $name, self::RETRY_AFTER ) ) {
				break;
			}
		}

		for ( $slot = 1; $slot <= self::FAILURES_BEFORE_DOWN; $slot++ ) {
			if ( (int) get_option( self::FAILURES . $slot, 0 ) > $now - self::RETRY_AFTER ) {
				++$held;
			}
		}

		if ( ! LTAX_Rules::breaker_should_trip( min( $held, self::FAILURES_BEFORE_DOWN ), self::FAILURES_BEFORE_DOWN ) ) {
			return;
		}

		set_transient( 'ltax_lookup_down', 1, self::RETRY_AFTER );

		// Hold the first probe off for a full PROBE_EVERY, or the next request straight after the
		// breaker trips is the probe and the pause never actually pauses anything.
		update_option( self::PROBE, $now, false );
		wc_get_logger()->warning( 'Rate lookups paused: the state service could not be reached by several requests running together.', array( 'source' => 'lytrod-tax' ) );
	}

	/**
	 * Clear the failure streak after a lookup works.
	 *
	 * @return void
	 */
	private static function note_success() {
		for ( $slot = 1; $slot <= self::FAILURES_BEFORE_DOWN; $slot++ ) {
			delete_option( self::FAILURES . $slot );
		}

		delete_transient( 'ltax_lookup_down' );
		delete_option( self::PROBE );
	}

	/**
	 * Whether this visitor may start another lookup for a figure to show in the cart.
	 *
	 * Reaching it costs nobody their price: the cart stops showing a tax line, and the order is
	 * still priced from a real answer at LTAX_Checkout::verify_address(). That is the whole
	 * difference from the two caps this replaces.
	 *
	 * @return bool
	 */
	private static function visitor_may_look_up() {
		// Our own batch work has no visitor, and nothing it does is a cart figure anyway.
		if ( ( defined( 'WP_CLI' ) && WP_CLI ) || wp_doing_cron() ) {
			return true;
		}

		$who   = class_exists( 'WC_Geolocation' ) ? (string) WC_Geolocation::get_ip_address() : '';
		$who   = '' === $who && isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : $who;
		$seen  = 'ltax_seen_' . md5( ( '' === $who ? 'unknown' : $who ) . '|' . gmdate( 'YmdHi' ) );
		$count = (int) get_transient( $seen );

		if ( $count >= self::LOOKUPS_PER_VISITOR ) {
			return false;
		}

		set_transient( $seen, $count + 1, 2 * MINUTE_IN_SECONDS );

		return true;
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

		/*
		 * Forget the breaker too. Its slots and its probe are permanent rows, so without this a
		 * pause outlived switching tax off and came back with it, and `off` left rows behind that
		 * nothing ever removed.
		 */
		self::note_success();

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

	/**
	 * No figure, as opposed to a figure of zero.
	 *
	 * The caller shows no tax line rather than inventing one. Returning the base rate here is what
	 * made every earlier cap a discount.
	 *
	 * @return array
	 */
	private static function none() {
		return self::result(
			array(
				'rate' => null,
				'area' => '',
				'tac'  => '',
			),
			'none',
			'not_estimated'
		);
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
