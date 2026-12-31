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
// One visitor hammering invented addresses produces transport failures too, once our own volume
// makes the service throttle or slow -- and that visitor can use as many addresses as they like.
// So the streak counts distinct *sources*: several different visitors failing at once is what
// actually means the service is down.
check( 'one visitor failing repeatedly',   false, LTAX_Rules::breaker_should_trip( array( 'ip1', 'ip1', 'ip1', 'ip1', 'ip1' ), 3 ) );
check( 'two visitors is not enough',       false, LTAX_Rules::breaker_should_trip( array( 'ip1', 'ip2', 'ip1', 'ip2' ), 3 ) );
check( 'three distinct visitors trips',    true,  LTAX_Rules::breaker_should_trip( array( 'ip1', 'ip2', 'ip3' ), 3 ) );
check( 'nothing recorded does not trip',   false, LTAX_Rules::breaker_should_trip( array(), 3 ) );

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

echo "$passed passed, $failed failed\n";
exit( $failed ? 1 : 0 );
