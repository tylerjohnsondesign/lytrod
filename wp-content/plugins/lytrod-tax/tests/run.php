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
