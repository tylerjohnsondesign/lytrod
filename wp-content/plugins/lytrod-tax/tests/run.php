<?php
/**
 * Tests for the tax rules. No WordPress needed: php tests/run.php
 *
 * @package lytrod-tax
 */

if ( PHP_SAPI !== 'cli' ) {
	exit;
}

define( 'ABSPATH', __DIR__ );

require dirname( __DIR__ ) . '/includes/class-ltax-rules.php';
require __DIR__ . '/wp-stub.php';
require dirname( __DIR__ ) . '/includes/class-ltax-rates.php';

$failed = 0;
$passed = 0;

function check( $label, $expected, $actual ) {
	global $failed, $passed;

	if ( $expected === $actual ) {
		$passed++;
		return;
	}

	$failed++;
	echo "FAIL  $label\n      expected " . var_export( $expected, true ) . "\n      got      " . var_export( $actual, true ) . "\n";
}

function reply( $rates, $formatted ) {
	$info = array();

	foreach ( $rates as $r ) {
		$info[] = array( 'rate' => $r[0], 'jurisdiction' => $r[1], 'city' => $r[1], 'county' => 'X', 'tac' => $r[2] );
	}

	return json_encode( array( 'taxRateInfo' => $info, 'geocodeInfo' => array( 'formattedAddress' => $formatted, 'confidence' => 'High' ) ) );
}

// --- Reading the state's reply ---------------------------------------------------------
$ok = LTAX_Rules::read_reply( 200, reply( array( array( 0.1075, 'OAKLAND', '01060' ) ), '1221 Oak St, Oakland, CA 94612' ), 'Oakland', '94612-1234' );
check( 'single rate', array( 'rate' => 0.1075, 'area' => 'Oakland', 'tac' => '01060', 'flag' => '' ), $ok );

$wrong = LTAX_Rules::read_reply( 200, reply( array( array( 0.0725, 'REDDING', '45' ) ), '99999 Airport Rd, Redding, CA 96002' ), 'Sacramento', '95814' );
check( 'reply for a different ZIP is refused, however confident', null, $wrong );

$border = reply( array( array( 0.1025, 'VERNON', '1' ), array( 0.095, 'LOS ANGELES', '2' ) ), '2444 S Alameda St, Los Angeles, CA 90058' );
$pick   = LTAX_Rules::read_reply( 200, $border, 'los angeles', '90058' );
check( 'boundary: matches entered city', array( 0.095, 'Los Angeles', '' ), array( $pick['rate'], $pick['area'], $pick['flag'] ) );
$pick = LTAX_Rules::read_reply( 200, $border, 'Vernon', '90058' );
check( 'boundary: matches the other city', 0.1025, $pick['rate'] );
$pick = LTAX_Rules::read_reply( 200, $border, 'Huntington Park', '90058' );
check( 'boundary: no city match takes the lowest and flags', array( 0.095, 'several_rates' ), array( $pick['rate'], $pick['flag'] ) );

// A doubled space used to make the entered city match nothing, so the lowest rate at the boundary
// was charged -- while the cache key collapsed the same whitespace, so both spellings shared it.
$spaced = reply( array( array( 0.1025, 'SANTA FE SPRINGS', '1' ), array( 0.095, 'LOS ANGELES', '2' ) ), '1 Any St, Santa Fe Springs, CA 90670' );
$pick   = LTAX_Rules::read_reply( 200, $spaced, 'Santa Fe Springs', '90670' );
check( 'boundary: the entered city wins', array( 0.1025, '' ), array( $pick['rate'], $pick['flag'] ) );
$pick = LTAX_Rules::read_reply( 200, $spaced, 'Santa  Fe  Springs', '90670' );
check( 'boundary: a doubled space is the same city', array( 0.1025, '' ), array( $pick['rate'], $pick['flag'] ) );

check( 'PO Box error', null, LTAX_Rules::read_reply( 400, '{"errors":[{"field":"Address"}]}', 'Sacramento', '94279' ) );
check( 'not JSON', null, LTAX_Rules::read_reply( 200, '<html>', 'Sacramento', '95814' ) );
check( 'empty rates', null, LTAX_Rules::read_reply( 200, reply( array(), '1 A St, B, CA 95814' ), 'B', '95814' ) );
check( 'absurd rate is refused', null, LTAX_Rules::read_reply( 200, reply( array( array( 8.75, 'SACRAMENTO', '3' ) ), '450 N St, Sacramento, CA 95814' ), 'Sacramento', '95814' ) );

// --- Variations the state's own formattedAddress may use -------------------------------
// The ZIP guard is the only thing standing between a real reply and a store-wide fallback to
// 7.25%, so it has to survive ordinary punctuation and spelling.
$expected = array( 'rate' => 0.1075, 'area' => 'Oakland', 'tac' => '01060', 'flag' => '' );

check(
	'comma before the ZIP',
	$expected,
	LTAX_Rules::read_reply( 200, reply( array( array( 0.1075, 'OAKLAND', '01060' ) ), '1221 Oak St, Oakland, CA, 94612' ), 'Oakland', '94612' )
);
check(
	'state spelled out',
	$expected,
	LTAX_Rules::read_reply( 200, reply( array( array( 0.1075, 'OAKLAND', '01060' ) ), '1221 Oak St, Oakland, California 94612' ), 'Oakland', '94612' )
);
check(
	'lower case state',
	$expected,
	LTAX_Rules::read_reply( 200, reply( array( array( 0.1075, 'OAKLAND', '01060' ) ), '1221 Oak St, Oakland, ca 94612' ), 'Oakland', '94612' )
);
check(
	'ZIP+4 still reads the first five',
	$expected,
	LTAX_Rules::read_reply( 200, reply( array( array( 0.1075, 'OAKLAND', '01060' ) ), '1221 Oak St, Oakland, CA 94612-1234' ), 'Oakland', '94612' )
);
check(
	'a genuinely different ZIP is still refused',
	null,
	LTAX_Rules::read_reply( 200, reply( array( array( 0.1075, 'OAKLAND', '01060' ) ), '1221 Oak St, Oakland, CA, 94612' ), 'Oakland', '95814' )
);

// A payload with no city key must still yield a rate rather than nothing.
$no_city = json_encode(
	array(
		'taxRateInfo' => array( array( 'rate' => 0.1075, 'jurisdiction' => 'OAKLAND', 'tac' => '01060' ) ),
		'geocodeInfo' => array( 'formattedAddress' => '1221 Oak St, Oakland, CA 94612', 'confidence' => 'High' ),
	)
);
$pick = LTAX_Rules::read_reply( 200, $no_city, 'Oakland', '94612' );
check( 'reply with no city key still returns a rate', 0.1075, is_array( $pick ) ? $pick['rate'] : null );

// --- Is a stored rate usable at all? ----------------------------------------------------
// A row with a timestamp but nothing else used to pass the freshness check and come back with a
// null rate -- no tax charged, recorded as a clean state lookup, and invisible to the
// flagged-orders filter. Anything not fully formed has to count as not there.
$good = array( 'rate' => 0.1075, 'area' => 'Oakland', 'tac' => '01060', 'flag' => '', 'time' => 1767000000 );
check( 'a complete row is usable',        true,  LTAX_Rules::is_usable_rate( $good ) );
check( 'timestamp only is not',           false, LTAX_Rules::is_usable_rate( array( 'time' => 1767000000 ) ) );
check( 'missing rate is not',             false, LTAX_Rules::is_usable_rate( array_diff_key( $good, array( 'rate' => 1 ) ) ) );
check( 'missing flag is not',             false, LTAX_Rules::is_usable_rate( array_diff_key( $good, array( 'flag' => 1 ) ) ) );
check( 'missing time is not',             false, LTAX_Rules::is_usable_rate( array_diff_key( $good, array( 'time' => 1 ) ) ) );
check( 'a non-numeric rate is not',       false, LTAX_Rules::is_usable_rate( array_merge( $good, array( 'rate' => 'ten' ) ) ) );
check( 'a null rate is not',              false, LTAX_Rules::is_usable_rate( array_merge( $good, array( 'rate' => null ) ) ) );
check( 'a string is not',                 false, LTAX_Rules::is_usable_rate( 'garbage' ) );

// --- When should the breaker trip? ------------------------------------------------------
// Attempts in a row. Counting distinct visitors was tried and could not work: the only identifier
// available is the client address WooCommerce reads out of headers the client sends, so one
// machine presents as any number of visitors, and WP-CLI and cron present as one forever.
check( 'nothing recorded does not trip',   false, LTAX_Rules::breaker_should_trip( 0, 3 ) );
check( 'one short does not trip',          false, LTAX_Rules::breaker_should_trip( 2, 3 ) );
check( 'the third failure trips',          true,  LTAX_Rules::breaker_should_trip( 3, 3 ) );
check( 'past the threshold still trips',   true,  LTAX_Rules::breaker_should_trip( 9, 3 ) );

// --- A reply the state actually sent ----------------------------------------------------
// Recorded 2026-12-31 from GetRateByAddress for 450 N St, Sacramento 95814 (a public building).
// Every other fixture here is hand-written, so this is the only check that the parser matches
// reality rather than an assumption about it. Note the real `tac` is twelve digits, and
// formattedAddress reads "450 N St, Sacramento, CA 95814".
$real = file_get_contents( __DIR__ . '/fixtures/cdtfa-sacramento-95814.json' );

check(
	'the real reply parses',
	array( 'rate' => 0.0875, 'area' => 'Sacramento', 'tac' => '340607050000', 'flag' => '' ),
	LTAX_Rules::read_reply( 200, $real, 'Sacramento', '95814' )
);
check( 'the real reply is refused for another ZIP', null, LTAX_Rules::read_reply( 200, $real, 'Sacramento', '94612' ) );
check( 'the real reply survives a ZIP+4', array( 'rate' => 0.0875, 'area' => 'Sacramento', 'tac' => '340607050000', 'flag' => '' ), LTAX_Rules::read_reply( 200, $real, 'Sacramento', '95814-2341' ) );

// --- Is a saved rate still good? --------------------------------------------------------
// District rates change on the quarter, so a rate from last quarter must not be reused however
// recently it was written.
$q = mktime( 0, 0, 0, 10, 1, 2026 );   // 1 October 2026
$now = mktime( 12, 0, 0, 12, 31, 2026 );
$month = 30 * 86400;

check( 'saved this quarter, recent',            true,  LTAX_Rules::is_fresh( $now - 86400, $q, $now, $month ) );
check( 'saved this quarter but past the age limit', false, LTAX_Rules::is_fresh( $q, $q, $now, $month ) );
check( 'saved one second before the quarter',   false, LTAX_Rules::is_fresh( $q - 1, $q, $now, $month ) );
check( 'never saved',                           false, LTAX_Rules::is_fresh( 0, $q, $now, $month ) );

// The two boundaries on their own, with a quarter recent enough that the age limit cannot be
// what decides the answer. The previous pair of cases were the same assertion under two labels,
// and the one named for the quarter boundary asserted the opposite of what the code does.
$recent_q = $now - ( 10 * 86400 );
check( 'exactly at the quarter start is fresh', true,  LTAX_Rules::is_fresh( $recent_q, $recent_q, $now, $month ) );
check( 'one second before it is not',           false, LTAX_Rules::is_fresh( $recent_q - 1, $recent_q, $now, $month ) );
// For the age boundary the quarter has to start further back than the age limit, or the quarter
// condition is what decides the answer and the age limit is never reached.
$old_q = $now - ( 60 * 86400 );
check( 'exactly at the age limit is not',       false, LTAX_Rules::is_fresh( $now - $month, $old_q, $now, $month ) );
check( 'one second inside the age limit is',    true,  LTAX_Rules::is_fresh( $now - $month + 1, $old_q, $now, $month ) );

// --- Why a lookup failed ----------------------------------------------------------------
// The breaker must only ever react to the service being unreachable. A 200 whose address was
// refused is attacker-chosen input: three invented addresses must not be able to pause lookups
// for every other customer and drop the store to the base rate.
check( 'usable reply is not a failure',        LTAX_Rules::FAIL_NONE,      LTAX_Rules::classify_failure( false, 200, true ) );
check( 'rejected address is not the service',  LTAX_Rules::FAIL_ADDRESS,   LTAX_Rules::classify_failure( false, 200, false ) );
check( 'bad request is the address',           LTAX_Rules::FAIL_ADDRESS,   LTAX_Rules::classify_failure( false, 400, false ) );
check( 'not found is the address',             LTAX_Rules::FAIL_ADDRESS,   LTAX_Rules::classify_failure( false, 404, false ) );
check( 'connection error is the service',      LTAX_Rules::FAIL_TRANSPORT, LTAX_Rules::classify_failure( true,  0,   false ) );
check( 'no status at all is the service',      LTAX_Rules::FAIL_TRANSPORT, LTAX_Rules::classify_failure( false, 0,   false ) );
check( 'server error is the service',          LTAX_Rules::FAIL_TRANSPORT, LTAX_Rules::classify_failure( false, 500, false ) );
check( 'gateway timeout is the service',       LTAX_Rules::FAIL_TRANSPORT, LTAX_Rules::classify_failure( false, 504, false ) );
check( 'rate limited is the service',          LTAX_Rules::FAIL_TRANSPORT, LTAX_Rules::classify_failure( false, 429, false ) );

// --- Where an address is ---------------------------------------------------------------
function addr( $country, $state, $street = '', $city = '', $zip = '' ) {
	return array( 'country' => $country, 'state' => $state, 'street' => $street, 'city' => $city, 'postcode' => $zip );
}

check( 'full California', 'california', LTAX_Rules::classify( addr( 'US', 'CA', '1221 Oak St', 'Oakland', '94612' ) ) );
check( 'California, no country stored', 'california', LTAX_Rules::classify( addr( '', 'CA', '1221 Oak St', 'Oakland', '94612' ) ) );
check( 'California, incomplete', 'california_partial', LTAX_Rules::classify( addr( 'US', 'CA', '', 'Oakland', '94612' ) ) );
check( 'Oregon', 'elsewhere', LTAX_Rules::classify( addr( 'US', 'OR', '1 A St', 'Portland', '97205' ) ) );
check( 'Canada, no state', 'elsewhere', LTAX_Rules::classify( addr( 'CA', '' ) ) );
check( 'Italian province CA is not California', 'elsewhere', LTAX_Rules::classify( addr( 'IT', 'CA', 'Via Roma', 'Cagliari', '09100' ) ) );
check( 'US with no state', 'unknown', LTAX_Rules::classify( addr( 'US', '', '', '', '94612' ) ) );
check( 'nothing at all', 'unknown', LTAX_Rules::classify( addr( '', '' ) ) );

// --- What gets charged, end to end ------------------------------------------------------
// These run against the stub in tests/wp-stub.php. Everything above tests a decision in
// isolation; this tests the order they are made in, which is where every defect in this file
// has actually been -- a cap consulted before the cache, a breaker that could not tell a
// refused address from a dead service, a retry window pushed out by the call that skipped it.

function ca_addr( $street = '450 N St', $city = 'Sacramento', $zip = '95814' ) {
	return array( 'country' => 'US', 'state' => 'CA', 'street' => $street, 'city' => $city, 'postcode' => $zip );
}

/** A reply giving one Sacramento rate. */
function sac_reply() {
	return WP_Stub::reply( 200, reply( array( array( 0.0875, 'SACRAMENTO', '03' ) ), '450 N St, Sacramento, CA 95814' ) );
}

/** The permanent row a rate was kept in, if one was written. */
function saved_key() {
	foreach ( array_keys( WP_Stub::$options ) as $name ) {
		if ( 0 === strpos( $name, 'ltax_rate_' ) ) {
			return $name;
		}
	}

	return '';
}

// A rate already on file is used, and the state is not asked again.
WP_Stub::reset();
WP_Stub::$replies = array( sac_reply() );
$first = LTAX_Rates::for_address( ca_addr(), true );
check( 'the first lookup asks the state', array( 0.0875, 'state', 1 ), array( $first['rate'], $first['source'], WP_Stub::$requests ) );
$again = LTAX_Rates::for_address( ca_addr(), true );
check( 'a rate on file is not asked for again', array( 0.0875, 'state', 1 ), array( $again['rate'], $again['source'], WP_Stub::$requests ) );

// An address merely typed into checkout must not leave a permanent row behind.
WP_Stub::reset();
WP_Stub::$replies = array( sac_reply() );
LTAX_Rates::for_address( ca_addr(), false );
check( 'an address only typed into checkout leaves no permanent row', '', saved_key() );

WP_Stub::reset();
WP_Stub::$replies = array( sac_reply() );
LTAX_Rates::for_address( ca_addr(), true );
check( 'an address going onto an order is kept', true, '' !== saved_key() );

// A rate from a previous quarter is charged, because it beats the base rate -- but it is reported
// as what it is, so the flagged-orders filter surfaces it instead of it reading as a live lookup.
WP_Stub::reset();
WP_Stub::$replies = array( sac_reply() );
LTAX_Rates::for_address( ca_addr(), true );
$key                        = saved_key();
$row                        = WP_Stub::$options[ $key ];
$row['time']                = LTAX_Rates::quarter_start() - DAY_IN_SECONDS;
WP_Stub::$options[ $key ]   = $row;
WP_Stub::$transients        = array();
WP_Stub::$replies           = array( new WP_Error( 'down', 'timed out' ) );
$stale                      = LTAX_Rates::for_address( ca_addr(), false );
check( 'a rate from last quarter is reported as stale, not as a lookup', array( 0.0875, 'cache_stale', 'stale_rate' ), array( $stale['rate'], $stale['source'], $stale['flag'] ) );

// An address the service will not match is the visitor's choice, so it must never pause lookups
// for anybody else. Five invented addresses, five attempts.
WP_Stub::reset();
WP_Stub::$replies = array( WP_Stub::reply( 400, '{"errors":[{"field":"Address"}]}' ) );
$refused          = LTAX_Rates::for_address( ca_addr( '1 Made Up Rd' ), false );

for ( $i = 2; $i <= 5; $i++ ) {
	LTAX_Rates::for_address( ca_addr( $i . ' Made Up Rd' ), false );
}

check( 'a refused address is charged the base rate and flagged', array( LTAX_Rules::BASE_RATE, 'base', 'lookup_failed' ), array( $refused['rate'], $refused['source'], $refused['flag'] ) );
check( 'refused addresses never pause lookups for anyone else', 5, WP_Stub::$requests );

// The service being unreachable is different: after three in a row it stops being called.
WP_Stub::reset();
WP_Stub::$replies = array( new WP_Error( 'down', 'timed out' ) );

for ( $i = 1; $i <= 6; $i++ ) {
	LTAX_Rates::for_address( ca_addr( $i . ' Any St' ), false );
}

check( 'three failures in a row stop the calls', 3, WP_Stub::$requests );

// While paused, one lookup a minute is let through, so recovery is found inside a minute rather
// than whenever the pause happens to expire -- that window is the one where a California address
// with nothing on file is charged 7.25%.
delete_option( LTAX_Rates::PROBE );
WP_Stub::$replies = array( sac_reply() );
$back             = LTAX_Rates::for_address( ca_addr( '7 Any St' ), false );
check( 'a probe is let through once the minute is up', array( 'state', 4 ), array( $back['source'], WP_Stub::$requests ) );
check( 'one working lookup lifts the pause', false, get_transient( 'ltax_lookup_down' ) );

// One address is asked about once per retry window, and a call that skips the lookup must not
// push that window further out -- update_order_review fires on every checkout keystroke, so it
// used to keep its own window open for the whole session.
WP_Stub::reset();
WP_Stub::$replies = array( WP_Stub::reply( 400, '{"errors":[]}' ) );
LTAX_Rates::for_address( ca_addr(), false );
$wait = '';

foreach ( array_keys( WP_Stub::$transients ) as $name ) {
	if ( '_wait' === substr( $name, -5 ) ) {
		$wait = $name;
	}
}

check( 'a failed address starts a retry window', true, '' !== $wait );
WP_Stub::$transients[ $wait ]['expires'] -= 100;
$was                                      = WP_Stub::expiry( $wait );
LTAX_Rates::for_address( ca_addr(), false );
LTAX_Rates::for_address( ca_addr(), false );
check( 'the same address is asked about once per window', 1, WP_Stub::$requests );
check( 'skipping the lookup does not push the window out', $was, WP_Stub::expiry( $wait ) );

// A half-written row must not keep the good rate out for good: it is never used, so if it also
// blocked the write the address would never get a usable permanent rate at all.
WP_Stub::reset();
WP_Stub::$replies = array( sac_reply() );
LTAX_Rates::for_address( ca_addr(), true );
$key                      = saved_key();
WP_Stub::$options[ $key ] = array( 'time' => time() + DAY_IN_SECONDS );
WP_Stub::$transients      = array();
LTAX_Rates::for_address( ca_addr(), true );
$kept = WP_Stub::$options[ $key ];
check( 'a half-written row does not block the good rate', 0.0875, is_array( $kept ) && isset( $kept['rate'] ) ? $kept['rate'] : null );

// Switching tax off clears the cached rates without throwing away the last known ones, and it
// has to work behind a persistent object cache, where transients never reach the options table.
WP_Stub::reset();
WP_Stub::$replies = array( sac_reply() );
LTAX_Rates::for_address( ca_addr(), false );
LTAX_Rates::purge( false );
LTAX_Rates::for_address( ca_addr(), false );
check( 'a purge puts the cached rate out of reach without finding it', 2, WP_Stub::$requests );

WP_Stub::reset();
WP_Stub::$replies = array( sac_reply() );
LTAX_Rates::for_address( ca_addr(), true );
LTAX_Rates::purge( false );
check( 'switching tax off keeps the last known rate', true, '' !== saved_key() );

// An order being placed asks again, whatever was skipped while the customer was typing. This is
// what makes manufacturing a failure worthless: the pause and the per-address wait can still be
// triggered, but they cannot put anybody's own order on the base rate.
WP_Stub::reset();
WP_Stub::$replies = array( new WP_Error( 'down', 'timed out' ) );

for ( $i = 1; $i <= 6; $i++ ) {
	LTAX_Rates::for_address( ca_addr( $i . ' Any St' ), false );
}

$paused = LTAX_Rates::for_address( ca_addr(), false );
check( 'lookups are paused and the base rate is charged', array( LTAX_Rules::BASE_RATE, 'base' ), array( $paused['rate'], $paused['source'] ) );

$asks             = WP_Stub::$requests;
WP_Stub::$replies = array( sac_reply() );
check( 'an order being placed asks again anyway', LTAX_Rules::FAIL_NONE, LTAX_Rates::verify( ca_addr() ) );
check( 'and that is one request, not a retry loop', $asks + 1, WP_Stub::$requests );

$priced = LTAX_Rates::for_address( ca_addr(), true );
check( 'so the order is priced at the real rate', array( 0.0875, 'state', '' ), array( $priced['rate'], $priced['source'], $priced['flag'] ) );
check( 'and the pause is lifted for everyone else too', false, get_transient( 'ltax_lookup_down' ) );

// Renewals deliberately do not get this: a batch run through a real outage is what the pause is
// for, so refresh() is never reached from there.
WP_Stub::reset();
WP_Stub::$replies = array( sac_reply() );
check( 'nothing outside California is asked about', LTAX_Rules::FAIL_NONE, LTAX_Rates::verify( array( 'country' => 'US', 'state' => 'OR', 'street' => '1 A St', 'city' => 'Portland', 'postcode' => '97205' ) ) );
check( 'and no request was made for it', 0, WP_Stub::$requests );

// --- The address the state will not match ------------------------------------------------
// R32. Billing city Oakland with ZIP 95814 passes WooCommerce's validation, which never checks
// the two against each other. CDTFA geocodes the street and echoes back 94612, the ZIP guard
// refuses the reply, and the order used to be priced at the statewide base rate -- lower than
// Oakland's real rate, chosen by the person paying. verify() tells the checkout which kind of
// failure it was, so that one can be handed back to the customer instead of priced.
WP_Stub::reset();
WP_Stub::$replies = array( WP_Stub::reply( 200, reply( array( array( 0.1075, 'OAKLAND', '01060' ) ), '1221 Oak St, Oakland, CA 94612' ) ) );
check( 'a city and ZIP that disagree are refused, not priced', LTAX_Rules::FAIL_ADDRESS, LTAX_Rates::verify( ca_addr( '1221 Oak St', 'Oakland', '95814' ) ) );

WP_Stub::reset();
WP_Stub::$replies = array( WP_Stub::reply( 200, reply( array( array( 0.1075, 'OAKLAND', '01060' ) ), '1221 Oak St, Oakland, CA 94612' ) ) );
$would = LTAX_Rates::for_address( ca_addr( '1221 Oak St', 'Oakland', '95814' ), false );
check( 'and pricing it is what used to happen', array( LTAX_Rules::BASE_RATE, 'base' ), array( $would['rate'], $would['source'] ) );

// The two failures are not the same thing and the checkout treats them differently: one is the
// customer's to correct, the other is nobody's.
WP_Stub::reset();
WP_Stub::$replies = array( WP_Stub::reply( 400, '{"errors":[{"field":"Address"}]}' ) );
check( 'a refused address is reported as the address', LTAX_Rules::FAIL_ADDRESS, LTAX_Rates::verify( ca_addr( '1 Nowhere Rd' ) ) );

WP_Stub::reset();
WP_Stub::$replies = array( new WP_Error( 'down', 'timed out' ) );
check( 'the service being unreachable is reported as the service', LTAX_Rules::FAIL_TRANSPORT, LTAX_Rates::verify( ca_addr() ) );

// --- The cap caps the figure shown, never the price --------------------------------------
// Both earlier caps fell through to the base rate, so burning one was a discount. This one gives
// up on showing a figure instead of inventing one, and the order is priced regardless.
WP_Stub::reset();
WP_Stub::$replies = array( sac_reply() );
$capped_at = null;
$shown     = array();

for ( $i = 1; $i <= 30 && null === $capped_at; $i++ ) {
	$shown = LTAX_Rates::for_address( ca_addr( $i . ' Cap St' ), false, true );

	if ( 'none' === $shown['source'] ) {
		$capped_at = $i;
	}
}

check( 'the cart stops asking for figures', true, null !== $capped_at && $capped_at <= 25 );
check( 'and shows none rather than inventing one', array( null, 'none', 'not_estimated' ), array( $shown['rate'], $shown['source'], $shown['flag'] ) );

$asks   = WP_Stub::$requests;
$priced = LTAX_Rates::for_address( ca_addr( '99 Cap St' ), true );
check( 'an order is still priced from a real answer', array( 0.0875, 'state' ), array( $priced['rate'], $priced['source'] ) );
check( 'so reaching the cap costs a lookup, not a discount', $asks + 1, WP_Stub::$requests );

// --- The breaker under requests that overlap ----------------------------------------------
// Each failure takes a slot of its own, because get-then-set let every request blocked on the
// same 3-second lookup read one value and write one answer.
WP_Stub::reset();
WP_Stub::$replies = array( new WP_Error( 'down', 'timed out' ) );

for ( $i = 1; $i <= 6; $i++ ) {
	LTAX_Rates::for_address( ca_addr( $i . ' Slot St' ), false );
}

$slots = 0;

for ( $slot = 1; $slot <= 3; $slot++ ) {
	$slots += (int) get_option( 'ltax_lookup_fail_' . $slot, 0 ) > 0 ? 1 : 0;
}

check( 'one slot is held per failure', 3, $slots );
check( 'and the pause is on', true, (bool) get_transient( 'ltax_lookup_down' ) );

// An address the state will not match says nothing about whether the service is up, so spending
// the one probe a minute on it would let anyone hold the pause open for its full length.
delete_option( LTAX_Rates::PROBE );
WP_Stub::$replies = array( WP_Stub::reply( 400, '{"errors":[]}' ) );
$spent = WP_Stub::$requests;
LTAX_Rates::for_address( ca_addr( '1 Invented Rd' ), false );
check( 'the probe is spent on the attempt', $spent + 1, WP_Stub::$requests );
check( 'but a refused address hands it straight back', 0, (int) get_option( LTAX_Rates::PROBE, 0 ) );

// --- Clearing everything -------------------------------------------------------------------
WP_Stub::reset();
WP_Stub::$replies = array( sac_reply() );
LTAX_Rates::for_address( ca_addr(), true );
$durable = saved_key();
LTAX_Rates::purge( true );
check( 'a full purge removes the durable rate', false, array_key_exists( $durable, WP_Stub::$options ) );
check( 'and keeps the generation that keys the next ones', true, array_key_exists( 'ltax_rates_generation', WP_Stub::$options ) );

// Switching tax off must not leave breaker state behind: those are permanent rows, so a pause
// would outlive the switch and come back on with it.
WP_Stub::reset();
WP_Stub::$replies = array( new WP_Error( 'down', 'timed out' ) );

for ( $i = 1; $i <= 6; $i++ ) {
	LTAX_Rates::for_address( ca_addr( $i . ' Gone St' ), false );
}

check( 'the pause is on before the purge', true, (bool) get_transient( 'ltax_lookup_down' ) );
LTAX_Rates::purge( false );
$left = array_filter(
	array_keys( WP_Stub::$options ),
	static function ( $name ) {
		return 0 === strpos( $name, 'ltax_lookup_' );
	}
);
check( 'a purge forgets the breaker as well', array(), array_values( $left ) );
check( 'and lifts the pause with it', false, get_transient( 'ltax_lookup_down' ) );

echo "$passed passed, $failed failed\n";
exit( $failed ? 1 : 0 );
