<?php
/**
 * Standalone unit tests for AQ\Seasons (birthday -> season, CYCLE sanity, shape, sigil_url, of_user).
 *
 *   php wp-content/plugins/aquest/tools/test-seasons.php   (exit 0 pass, 1 fail)
 */
namespace {
	define( 'ABSPATH', __DIR__ . '/' );

	$GLOBALS['T_THEME_URI'] = 'https://example.test/wp-content/themes/artaquest-theme';
	$GLOBALS['T_META']      = [];

	function get_stylesheet_directory_uri() {
		return $GLOBALS['T_THEME_URI'];
	}

	function get_user_meta( $uid, $key, $single = false ) {
		return $GLOBALS['T_META'][ (int) $uid ][ $key ] ?? '';
	}

	require_once dirname( __DIR__ ) . '/src/Seasons.php';

	$passes = 0;
	$fails  = 0;
	$ok = function ( $cond, $label ) use ( &$passes, &$fails ) {
		if ( $cond ) {
			$passes++;
			echo "PASS  $label\n";
		} else {
			$fails++;
			echo "FAIL  $label\n";
		}
	};

	// ── 1. CYCLE sanity ───────────────────────────────────────────────────────
	$cycle = \AQ\Seasons::CYCLE;
	$ok( count( $cycle ) === 12, 'CYCLE has 12 entries' );
	$ok( array_keys( $cycle ) === range( 1, 12 ), 'CYCLE keys are 1..12 in order' );

	$keys       = array_column( $cycle, 0 );
	$archetypes = array_column( $cycle, 1 );
	$ranks      = array_column( $cycle, 3 );
	$crafts     = array_column( $cycle, 7 );
	$ok( count( array_unique( $keys ) ) === 12, 'CYCLE season keys are unique' );
	$ok( count( array_unique( $archetypes ) ) === 12, 'CYCLE archetypes are unique' );
	$ok( count( array_unique( $ranks ) ) === 12, 'CYCLE ranks are unique' );
	$ok( count( array_unique( $crafts ) ) === 12, 'CYCLE crafts are unique' );

	$dates_valid = true;
	foreach ( $cycle as $n => $w ) {
		if ( ! checkdate( $w[5], $w[6], 2025 ) ) {
			$dates_valid = false;
		}
	}
	$ok( $dates_valid, 'every CYCLE opening date is a valid calendar month/day' );

	// Calendar-year order of ingress boundaries: season 6 (14 Jan) through season 5 (16 Dec).
	$year_order = [ 6, 7, 8, 9, 10, 11, 12, 1, 2, 3, 4, 5 ];
	$prev_md    = 0;
	$increasing = true;
	foreach ( $year_order as $n ) {
		$md = $cycle[ $n ][5] * 100 + $cycle[ $n ][6];
		if ( $md <= $prev_md ) {
			$increasing = false;
		}
		$prev_md = $md;
	}
	$ok( $increasing, 'CYCLE opening dates are strictly increasing across the calendar year (s6..s5)' );

	// ── 2. for_month_day() ────────────────────────────────────────────────────
	foreach ( $cycle as $n => $w ) {
		$m = $w[5];
		$d = $w[6];
		$ok(
			\AQ\Seasons::for_month_day( $m, $d ) === $n,
			sprintf( 'for_month_day(%d, %d) on opening date returns season %d', $m, $d, $n )
		);

		$prev_day    = ( new \DateTimeImmutable( sprintf( '2025-%02d-%02d', $m, $d ) ) )->modify( '-1 day' );
		$pm          = (int) $prev_day->format( 'n' );
		$pd          = (int) $prev_day->format( 'j' );
		$prev_season = $n === 1 ? 12 : $n - 1;
		$ok(
			\AQ\Seasons::for_month_day( $pm, $pd ) === $prev_season,
			sprintf( 'for_month_day(%d, %d) day before s%d returns season %d', $pm, $pd, $n, $prev_season )
		);
	}

	$ok( \AQ\Seasons::for_month_day( 1, 1 ) === 5, '1 Jan wraps around to season 5' );
	$ok( \AQ\Seasons::for_month_day( 1, 13 ) === 5, '13 Jan (before first opening date) wraps around to season 5' );
	$ok( \AQ\Seasons::for_month_day( 12, 31 ) === 5, '31 Dec resolves to season 5' );

	// ── 3. for_birthday() ─────────────────────────────────────────────────────
	$ok( \AQ\Seasons::for_birthday( '1994-08-17' ) === 1, 'for_birthday valid YYYY-MM-DD on opening date (1994-08-17 -> 1)' );
	$ok( \AQ\Seasons::for_birthday( '1994-08-16' ) === 12, 'for_birthday valid YYYY-MM-DD day before s1 (1994-08-16 -> 12)' );
	$ok( \AQ\Seasons::for_birthday( '1990-01-01' ) === 5, 'for_birthday 1 Jan wraps to season 5' );
	$ok( \AQ\Seasons::for_birthday( '2000-01-14' ) === 6, 'for_birthday 14 Jan resolves to season 6' );
	$ok( \AQ\Seasons::for_birthday( '1985-12-31' ) === 5, 'for_birthday 31 Dec resolves to season 5' );
	$ok( \AQ\Seasons::for_birthday( '2000-02-29' ) === 7, 'for_birthday leap day (2000-02-29) resolves to season 7' );
	$ok( \AQ\Seasons::for_birthday( '' ) === 0, 'for_birthday empty string returns 0' );
	$ok( \AQ\Seasons::for_birthday( null ) === 0, 'for_birthday null returns 0' );
	$ok( \AQ\Seasons::for_birthday( 'not-a-date' ) === 0, 'for_birthday garbage string returns 0' );
	$ok( \AQ\Seasons::for_birthday( '1994/08/17' ) === 0, 'for_birthday slash-separated date returns 0' );
	$ok( \AQ\Seasons::for_birthday( '94-08-17' ) === 0, 'for_birthday two-digit year returns 0' );
	$ok( \AQ\Seasons::for_birthday( '08-17' ) === 0, 'for_birthday missing year returns 0' );

	// ── 4. sigil_url() ────────────────────────────────────────────────────────
	$rev  = \AQ\Seasons::SIGIL_REV;
	$base = $GLOBALS['T_THEME_URI'] . '/app/seasons/';
	$ok( \AQ\Seasons::sigil_url( 0 ) === '', 'sigil_url(0) returns empty string' );
	$ok( \AQ\Seasons::sigil_url( -1 ) === '', 'sigil_url(-1) returns empty string' );
	$ok( \AQ\Seasons::sigil_url( 1 ) === $base . 's1.svg?v=' . $rev, 'sigil_url(1) returns s1.svg with SIGIL_REV query' );
	$ok( \AQ\Seasons::sigil_url( 12 ) === $base . 's12.svg?v=' . $rev, 'sigil_url(12) returns s12.svg with SIGIL_REV query' );
	$ok( \AQ\Seasons::sigil_url( 13 ) === '', 'sigil_url(13) returns empty string' );

	// ── 5. shape() ────────────────────────────────────────────────────────────
	$expected_fields = [
		'n', 'key', 'keeper', 'epithet', 'rank', 'tone',
		'from', 'craft', 'craft_label', 'arta', 'druj', 'vice', 'avatar',
	];
	$shapes_ok = true;
	$from_ok   = true;
	foreach ( range( 1, 12 ) as $n ) {
		$s = \AQ\Seasons::shape( $n );
		if ( array_keys( $s ) !== $expected_fields || $s['n'] !== $n || $s['key'] !== 's' . $n || $s['avatar'] !== \AQ\Seasons::sigil_url( $n ) ) {
			$shapes_ok = false;
		}
		if ( ! preg_match( '/^\d{2}-\d{2}$/', $s['from'] ) ) {
			$from_ok = false;
		}
	}
	$ok( $shapes_ok, 'shape(1..12) returns exact field set and matching n/key/avatar' );
	$ok( $from_ok, 'shape(1..12) formats from as MM-DD' );
	$ok( \AQ\Seasons::shape( 6 )['from'] === '01-14', 'shape(6) zero-pads single-digit month (01-14)' );
	$ok( \AQ\Seasons::shape( 1 )['from'] === '08-17', 'shape(1) from is 08-17' );
	$ok( \AQ\Seasons::shape( 3 )['from'] === '10-17', 'shape(3) from is 10-17' );

	// ── 6. of_user() ──────────────────────────────────────────────────────────
	$GLOBALS['T_META'][0] = [ \AQ\Seasons::META => 4, 'aq_birthday' => '1994-08-17' ];
	$ok( \AQ\Seasons::of_user( 0 ) === 0, 'of_user(0) returns 0' );

	$GLOBALS['T_META'][10] = [ \AQ\Seasons::META => 3, 'aq_birthday' => '1994-08-17' ];
	$ok( \AQ\Seasons::of_user( 10 ) === 3, 'of_user() prefers stored aq_season over birthday' );

	$GLOBALS['T_META'][11] = [ \AQ\Seasons::META => 0, 'aq_birthday' => '1994-08-17' ];
	$ok( \AQ\Seasons::of_user( 11 ) === 1, 'of_user() falls back to birthday when stored season is 0' );

	$GLOBALS['T_META'][12] = [ \AQ\Seasons::META => 13, 'aq_birthday' => '1994-08-17' ];
	$ok( \AQ\Seasons::of_user( 12 ) === 1, 'of_user() falls back to birthday when stored season is 13' );

	$GLOBALS['T_META'][13] = [ \AQ\Seasons::META => -5, 'aq_birthday' => '2000-02-29' ];
	$ok( \AQ\Seasons::of_user( 13 ) === 7, 'of_user() falls back to birthday when stored season is negative' );

	$GLOBALS['T_META'][14] = [ \AQ\Seasons::META => 'invalid', 'aq_birthday' => '2000-01-14' ];
	$ok( \AQ\Seasons::of_user( 14 ) === 6, 'of_user() falls back to birthday when stored season is non-numeric' );

	$GLOBALS['T_META'][15] = [ 'aq_birthday' => '1990-01-01' ];
	$ok( \AQ\Seasons::of_user( 15 ) === 5, 'of_user() uses birthday when no season is stored' );

	$GLOBALS['T_META'][16] = [];
	$ok( \AQ\Seasons::of_user( 16 ) === 0, 'of_user() returns 0 when neither season nor birthday is set' );

	echo "\n" . ( $fails ? "FAIL ($fails)" : 'ALL PASS' ) . "  $passes/" . ( $passes + $fails ) . " assertions\n";
	exit( $fails ? 1 : 0 );
}
