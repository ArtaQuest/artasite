<?php
/**
 * Guest Life Path — validation, alternation/midpoint derivation, rising highs, and privacy tests.
 *
 *   php wp-content/plugins/aquest/tools/test-life-path.php   (exit 0 pass, 1 fail)
 */
namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	$GLOBALS['T_META'] = [];
	$GLOBALS['T_ADMIN_UIDS'] = [];

	function get_user_meta( $uid, $key = '', $single = false ) {
		$val = $GLOBALS['T_META'][ (int) $uid ][ $key ] ?? '';
		return $single ? $val : ( '' === $val ? [] : [ $val ] );
	}
	function update_user_meta( $uid, $key, $val ) {
		$GLOBALS['T_META'][ (int) $uid ][ $key ] = $val;
		return true;
	}
	function delete_user_meta( $uid, $key ) {
		unset( $GLOBALS['T_META'][ (int) $uid ][ $key ] );
		return true;
	}
	function user_can( $uid, $cap ) {
		return 'manage_options' === $cap && in_array( (int) $uid, $GLOBALS['T_ADMIN_UIDS'], true );
	}
	function wp_strip_all_tags( $s ) { return strip_tags( (string) $s ); }
	function wp_json_encode( $v ) { return json_encode( $v ); }
}

namespace AQ {
	final class Verify {
		public static $birthdays = [];
		public static function birthday( $uid ) { return self::$birthdays[ (int) $uid ] ?? ''; }
	}
}

namespace {
	use AQ\LifePath;
	use AQ\Verify;

	require dirname( __DIR__ ) . '/src/LifePath.php';

	$passes = 0;
	$fails  = 0;
	function t_ok( $cond, $label ) {
		global $passes, $fails;
		if ( $cond ) { $passes++; echo "PASS  $label\n"; }
		else         { $fails++;  echo "FAIL  $label\n"; }
	}

	// 1. Worked example: born 1994-02-15, lows in 2002, 2014, 2026 (current year = 2026).
	$ex_in = [
		'lows'       => [ 2002, 2014, 2026 ],
		'visibility' => 'public',
	];
	$v = LifePath::validate( $ex_in, '1994-02-15', 2026 );
	t_ok( true === $v['ok'], 'worked example validates cleanly' );
	t_ok( 3 === count( $v['data']['points'] ), 'worked example has 3 entered lows' );

	$d = LifePath::derive( $v['data']['points'], '1994-02-15', 2026 );
	$k = $d['knots'];
	t_ok( 7 === count( $k ), 'worked example derives 7 knots (birth + 3 highs + 3 lows)' );
	t_ok( 'birth' === $k[0]['type'] && abs( $k[0]['year'] - 1994.1233 ) < 0.01 && 4.0 === $k[0]['value'], 'knot 0: birth ~1994.1 at 4' );
	t_ok( 'high' === $k[1]['type'] && true === $k[1]['derived'] && abs( $k[1]['year'] - 1998.0617 ) < 0.1 && 6.0 === $k[1]['value'], 'knot 1: derived high ~1998 at 6' );
	t_ok( 'low' === $k[2]['type'] && false === $k[2]['derived'] && 2002.0 === $k[2]['year'] && 2.0 === $k[2]['value'], 'knot 2: low 2002 at 2' );
	t_ok( 'high' === $k[3]['type'] && true === $k[3]['derived'] && 2008.0 === $k[3]['year'] && 7.0 === $k[3]['value'], 'knot 3: derived high 2008 at 7' );
	t_ok( 'low' === $k[4]['type'] && false === $k[4]['derived'] && 2014.0 === $k[4]['year'] && 2.0 === $k[4]['value'], 'knot 4: low 2014 at 2' );
	t_ok( 'high' === $k[5]['type'] && true === $k[5]['derived'] && 2020.0 === $k[5]['year'] && 8.0 === $k[5]['value'], 'knot 5: derived high 2020 at 8' );
	t_ok( 'low' === $k[6]['type'] && false === $k[6]['derived'] && 2026.0 === $k[6]['year'] && 2.0 === $k[6]['value'], 'knot 6: low 2026 at 2 (ends on low)' );

	// 2. Consecutive highs insert a derived low at their midpoint.
	$consec_highs = LifePath::derive( [
		[ 'year' => 2002, 'type' => 'low', 'label' => '' ],
		[ 'year' => 2006, 'type' => 'high', 'label' => 'Peak A' ],
		[ 'year' => 2014, 'type' => 'high', 'label' => 'Peak B' ],
		[ 'year' => 2026, 'type' => 'low', 'label' => '' ],
	], '1994-02-15', 2026 );
	$ck = $consec_highs['knots'];
	$mid_lows = array_values( array_filter( $ck, static fn( $x ) => 'low' === $x['type'] && true === $x['derived'] ) );
	t_ok( 1 === count( $mid_lows ) && 2010.0 === $mid_lows[0]['year'] && 2.0 === $mid_lows[0]['value'], 'consecutive highs (2006, 2014) insert derived low at midpoint 2010' );

	// 3. Strictly increasing highs capped below 10 even with 10 lows.
	$many_lows = [];
	for ( $y = 2000; $y <= 2018; $y += 2 ) { $many_lows[] = [ 'year' => $y, 'type' => 'low', 'label' => '' ]; }
	$many_d = LifePath::derive( $many_lows, '1994-02-15', 2026 );
	$high_vals = array_values( array_map( static fn( $x ) => $x['value'], array_filter( $many_d['knots'], static fn( $x ) => 'high' === $x['type'] ) ) );
	$strictly_inc = count( $high_vals ) >= 10;
	for ( $i = 1; $i < count( $high_vals ); $i++ ) {
		if ( $high_vals[ $i ] <= $high_vals[ $i - 1 ] ) { $strictly_inc = false; }
	}
	t_ok( $strictly_inc && max( $high_vals ) < 10.0, '10 lows produce strictly increasing highs capped below 10' );

	// 4. Edge cases: empty points, one low before today, low in birth year.
	$empty_d = LifePath::derive( [], '1994-02-15', 2026 );
	t_ok( 1 === count( $empty_d['knots'] ) && 'birth' === $empty_d['knots'][0]['type'] && 4.0 === $empty_d['knots'][0]['value'], 'empty points returns birth-only knot' );

	$one_low = LifePath::derive( [ [ 'year' => 2010, 'type' => 'low', 'label' => 'Reset' ] ], '1994-02-15', 2026 );
	t_ok( 4 === count( $one_low['knots'] ) && 2026.0 === $one_low['knots'][3]['year'] && 'high' === $one_low['knots'][3]['type'], 'one low before today ends on derived high at current year' );

	$birth_low = LifePath::derive( [ [ 'year' => 1994, 'type' => 'low', 'label' => 'Start' ] ], '1994-02-15', 2026 );
	t_ok( $birth_low['knots'][1]['year'] > $birth_low['knots'][0]['year'] && 'low' === $birth_low['knots'][1]['type'], 'low in birth year stays strictly after birth with no midpoint before it' );

	// 5. Validation errors: out of range, too many lows, too many points, duplicate year, no lows.
	$v_early = LifePath::validate( [ 'lows' => [ 1990 ] ], '1994-02-15', 2026 );
	t_ok( false === $v_early['ok'] && 'year_out_of_range' === $v_early['code'], 'rejects year before birth year' );

	$v_future = LifePath::validate( [ 'lows' => [ 2027 ] ], '1994-02-15', 2026 );
	t_ok( false === $v_future['ok'] && 'year_out_of_range' === $v_future['code'], 'rejects year after current year' );

	$v_dup = LifePath::validate( [ 'points' => [ [ 'year' => 2010, 'type' => 'low' ], [ 'year' => 2010, 'type' => 'high' ] ] ], '1994-02-15', 2026 );
	t_ok( false === $v_dup['ok'] && 'duplicate_year' === $v_dup['code'], 'rejects duplicate year' );

	$v_nolow = LifePath::validate( [ 'points' => [ [ 'year' => 2010, 'type' => 'high' ] ] ], '1994-02-15', 2026 );
	t_ok( false === $v_nolow['ok'] && 'need_low' === $v_nolow['code'], 'rejects highs without any low' );

	$v_11lows = LifePath::validate( [ 'lows' => range( 2000, 2010 ) ], '1994-02-15', 2026 );
	t_ok( false === $v_11lows['ok'] && 'too_many_lows' === $v_11lows['code'], 'rejects more than 10 lows' );

	$v_13pts = LifePath::validate( [ 'lows' => range( 2000, 2009 ), 'highs' => [ 2015, 2016, 2017 ] ], '1994-02-15', 2026 );
	t_ok( false === $v_13pts['ok'] && 'too_many_points' === $v_13pts['code'], 'rejects more than 12 total points' );

	// 6. Privacy: public vs hosts_only + meta key separation for Public DB Explorer redaction.
	Verify::$birthdays[42] = '1994-02-15';
	$GLOBALS['T_ADMIN_UIDS'] = [ 7 ];
	$saved = LifePath::save( 42, [ 'lows' => [ 2002, 2014, 2026 ], 'visibility' => 'hosts_only' ], 2026 );
	t_ok( true === $saved['ok'], 'save hosts_only succeeds' );
	t_ok( '' === get_user_meta( 42, LifePath::META_KEY, true ), 'hosts_only does not write public aq_life_path meta key' );
	t_ok( '' !== get_user_meta( 42, LifePath::META_KEY_PRIVATE, true ), 'hosts_only writes redacted aq_life_path_private meta key' );
	t_ok( null === LifePath::for_viewer( 42, 0, false, 2026 ), 'anonymous viewer cannot read hosts_only life path' );
	t_ok( null === LifePath::for_viewer( 42, 99, false, 2026 ), 'other member cannot read hosts_only life path' );
	t_ok( is_array( LifePath::for_viewer( 42, 42, false, 2026 ) ), 'owner can read own hosts_only life path' );
	t_ok( is_array( LifePath::for_viewer( 42, 99, true, 2026 ) ), 'host can read hosts_only life path' );
	t_ok( is_array( LifePath::for_viewer( 42, 7, false, 2026 ) ), 'admin viewer (user_can) can read hosts_only life path' );

	LifePath::save( 42, [ 'lows' => [ 2002, 2014, 2026 ], 'visibility' => 'public' ], 2026 );
	t_ok( '' !== get_user_meta( 42, LifePath::META_KEY, true ), 'public writes aq_life_path meta key' );
	t_ok( '' === get_user_meta( 42, LifePath::META_KEY_PRIVATE, true ), 'switching to public removes aq_life_path_private meta key' );
	t_ok( is_array( LifePath::for_viewer( 42, 0, false, 2026 ) ), 'anonymous viewer can read public life path' );

	echo "\n";
	if ( 0 === $fails ) {
		echo "✓ life path: $passes/$passes assertions passed\n";
		exit( 0 );
	}
	echo "✗ life path: $fails failed ($passes passed)\n";
	exit( 1 );
}
