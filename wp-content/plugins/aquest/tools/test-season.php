<?php
/**
 * Standalone unit-test harness for AQ\Season (wp-content/plugins/aquest/src/Season.php).
 *
 * Covers the pure competition-calendar helpers only (no DB, no WordPress):
 *  - current(): half-open [start, end) window, key === end, closes_in === end - $now,
 *    synodic-month window length (29–30 days), exact boundary rollover, no-arg live call
 *  - reset boundaries: 10:00 America/New_York on the NY calendar day closest to each new moon
 *    (local noon >= 12 moves to next day), covering both EDT and EST plus DST transitions
 *  - next_full_moon(): strictly after $t, ~0.5 synodic month from a new moon, exact-boundary
 *    stepping, and chaining to the following full moon (~1 synodic month later)
 *  - reset_before(): equals current($key - 1)['start'] across consecutive keys
 *  - label(): "M j, Y – M j, Y" in America/New_York, drops start when 0
 *
 * Run: php wp-content/plugins/aquest/tools/test-season.php
 * Exit codes: 0 = pass, 1 = fail.
 */

if ( PHP_SAPI !== 'cli' ) {
	http_response_code( 403 );
	exit( 1 );
}

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );
}

require_once dirname( __DIR__ ) . '/src/Season.php';

use AQ\Season;

$passes = 0;
$fails  = 0;
$ok     = function ( $cond, $label ) use ( &$passes, &$fails ) {
	if ( $cond ) {
		$passes++;
		echo "PASS  $label\n";
	} else {
		$fails++;
		echo "FAIL  $label\n";
	}
};

$call = function ( $method, ...$args ) {
	$m = new \ReflectionMethod( Season::class, $method );
	if ( PHP_VERSION_ID < 80100 ) {
		$m->setAccessible( true );
	}
	return $m->invokeArgs( null, $args );
};

$ny = new \DateTimeZone( Season::TZ );

// ── 1. current($now) shape, invariants, and synodic window length ─────────────
$mid_2026 = ( new \DateTimeImmutable( '2026-06-15 12:00:00', new \DateTimeZone( 'UTC' ) ) )->getTimestamp();
$cur      = Season::current( $mid_2026 );

$ok(
	array_keys( $cur ) === [ 'start', 'end', 'key', 'closes_in', 'label', 'ends_label' ],
	'current() returns exact expected keys'
);
$ok(
	$cur['start'] <= $mid_2026 && $mid_2026 < $cur['end'],
	'current($now) satisfies half-open [start, end) invariant: start <= $now < end'
);
$ok(
	$cur['key'] === $cur['end'],
	'current($now) sets key === end'
);
$ok(
	$cur['closes_in'] === $cur['end'] - $mid_2026,
	'current($now) sets closes_in === end - $now'
);
$dur = $cur['end'] - $cur['start'];
$ok(
	$dur >= 29 * 86400 - 3600 && $dur <= 30 * 86400 + 3600,
	sprintf( 'current($now) window is ~1 synodic month (29–30 days, got %.2f d)', $dur / 86400 )
);
$end_ny = ( new \DateTimeImmutable( '@' . $cur['end'] ) )->setTimezone( $ny );
$ok(
	$cur['label'] === Season::label( $cur['start'], $cur['end'] )
	&& $cur['ends_label'] === $end_ny->format( 'M j, Y' ),
	'current($now) label and ends_label match NY-formatted dates'
);

$live_before = time();
$live_cur    = Season::current();
$ok(
	$live_cur['start'] <= $live_before + 2 && $live_before <= $live_cur['end'] && $live_cur['key'] === $live_cur['end'],
	'current() with no argument returns a valid window around time()'
);

// ── 2. 14-month sweep: 10:00 America/New_York, closest-day rule, EDT & EST ────
$cursor          = ( new \DateTimeImmutable( '2026-01-10 12:00:00', new \DateTimeZone( 'UTC' ) ) )->getTimestamp();
$windows         = [];
$all_at_10       = true;
$all_closest_day = true;
$all_synodic_len = true;
$saw_edt         = false;
$saw_est         = false;
$saw_before_noon = false;
$saw_after_noon  = false;

for ( $i = 0; $i < 14; $i++ ) {
	$w         = Season::current( $cursor );
	$windows[] = $w;

	$w_dur = $w['end'] - $w['start'];
	if ( $w_dur < 29 * 86400 - 3600 || $w_dur > 30 * 86400 + 3600 ) {
		$all_synodic_len = false;
	}

	$dt = ( new \DateTimeImmutable( '@' . $w['end'] ) )->setTimezone( $ny );
	if ( $dt->format( 'H:i:s' ) !== '10:00:00' ) {
		$all_at_10 = false;
	}
	if ( $dt->getOffset() === -14400 && $dt->format( 'T' ) === 'EDT' ) {
		$saw_edt = true;
	}
	if ( $dt->getOffset() === -18000 && $dt->format( 'T' ) === 'EST' ) {
		$saw_est = true;
	}

	// Verify the boundary sits on the NY calendar day closest to its new moon.
	$k       = (int) round( ( $w['end'] - Season::REF_NEW_MOON ) / Season::SYNODIC );
	$nm      = Season::REF_NEW_MOON + (int) round( $k * Season::SYNODIC );
	$nm_ny   = ( new \DateTimeImmutable( '@' . $nm ) )->setTimezone( $ny );
	$hour    = (int) $nm_ny->format( 'G' );
	$exp_day = $hour >= 12 ? $nm_ny->modify( '+1 day' ) : $nm_ny;
	if ( $hour >= 12 ) {
		$saw_after_noon = true;
	} else {
		$saw_before_noon = true;
	}
	if ( $dt->format( 'Y-m-d' ) !== $exp_day->format( 'Y-m-d' ) ) {
		$all_closest_day = false;
	}

	$cursor = $w['end'];
}

$ok( $all_at_10, 'all 14 consecutive reset boundaries (2026–2027) fall at 10:00:00 America/New_York' );
$ok( $all_synodic_len, 'all 14 consecutive windows span 29–30 days (±1h for DST)' );
$ok( $all_closest_day, 'all 14 reset boundaries land on the NY calendar day closest to the new moon' );
$ok( $saw_edt && $saw_est, 'sweep covers reset boundaries in both EDT (UTC-4) and EST (UTC-5)' );
$ok( $saw_before_noon && $saw_after_noon, 'sweep exercises both pre-noon (same day) and post-noon (next day) new moons' );

// Direct noon-cutoff & DST checks on reset_for_new_moon().
$ny_ts = function ( $local ) use ( $ny ) {
	return ( new \DateTimeImmutable( $local, $ny ) )->getTimestamp();
};
$fmt_ny = function ( $ts ) use ( $ny ) {
	return ( new \DateTimeImmutable( '@' . $ts ) )->setTimezone( $ny )->format( 'Y-m-d H:i:s T' );
};

$ok(
	$fmt_ny( $call( 'reset_for_new_moon', $ny_ts( '2026-01-15 11:59:59' ) ) ) === '2026-01-15 10:00:00 EST',
	'reset_for_new_moon() keeps same day before local noon in EST (11:59:59 -> Jan 15 10:00 EST)'
);
$ok(
	$fmt_ny( $call( 'reset_for_new_moon', $ny_ts( '2026-01-15 12:00:00' ) ) ) === '2026-01-16 10:00:00 EST',
	'reset_for_new_moon() advances to next day at/after local noon in EST (12:00:00 -> Jan 16 10:00 EST)'
);
$ok(
	$fmt_ny( $call( 'reset_for_new_moon', $ny_ts( '2026-07-15 11:59:59' ) ) ) === '2026-07-15 10:00:00 EDT',
	'reset_for_new_moon() keeps same day before local noon in EDT (11:59:59 -> Jul 15 10:00 EDT)'
);
$ok(
	$fmt_ny( $call( 'reset_for_new_moon', $ny_ts( '2026-07-15 12:00:00' ) ) ) === '2026-07-16 10:00:00 EDT',
	'reset_for_new_moon() advances to next day at/after local noon in EDT (12:00:00 -> Jul 16 10:00 EDT)'
);
$ok(
	$fmt_ny( $call( 'reset_for_new_moon', $ny_ts( '2026-03-08 13:00:00' ) ) ) === '2026-03-09 10:00:00 EDT',
	'reset_for_new_moon() handles spring-forward DST day (Mar 8 13:00 EDT -> Mar 9 10:00 EDT)'
);
$ok(
	$fmt_ny( $call( 'reset_for_new_moon', $ny_ts( '2026-11-01 11:00:00' ) ) ) === '2026-11-01 10:00:00 EST',
	'reset_for_new_moon() handles fall-back DST day (Nov 1 11:00 EST -> Nov 1 10:00 EST)'
);

// ── 3. Exact boundary semantics of current() — half-open [start, end) ─────────
$w0       = $windows[0];
$w1       = $windows[1];
$at_start = Season::current( $w0['start'] );
$before_e = Season::current( $w0['end'] - 1 );
$at_end   = Season::current( $w0['end'] );

$ok(
	$at_start['start'] === $w0['start']
	&& $at_start['end'] === $w0['end']
	&& $at_start['closes_in'] === $w0['end'] - $w0['start'],
	'current($start) belongs to [start, end) with closes_in === end - start'
);
$ok(
	$before_e['start'] === $w0['start']
	&& $before_e['end'] === $w0['end']
	&& $before_e['key'] === $w0['end']
	&& $before_e['closes_in'] === 1,
	'current($end - 1) stays in the closing window with closes_in === 1'
);
$ok(
	$at_end['start'] === $w0['end']
	&& $at_end['end'] === $w1['end']
	&& $at_end['key'] === $w1['end']
	&& $at_end['closes_in'] === $w1['end'] - $w0['end'],
	'current($end) rolls into the next [start, end) window (start === previous end)'
);

// ── 4. next_full_moon($t) ─────────────────────────────────────────────────────
$nm0 = Season::REF_NEW_MOON;
$fm0 = Season::next_full_moon( $nm0 );
$ok(
	$fm0 > $nm0 && $fm0 === $nm0 + (int) round( 0.5 * Season::SYNODIC ),
	'next_full_moon(REF_NEW_MOON) is strictly after new moon and +0.5 synodic month away'
);
$ok(
	abs( ( $fm0 - $nm0 ) - 0.5 * Season::SYNODIC ) <= 1,
	'next_full_moon(REF_NEW_MOON) delta is within 1s of half a synodic month'
);
$ok(
	Season::next_full_moon( $fm0 - 1 ) === $fm0,
	'next_full_moon($fm - 1) returns $fm exactly'
);

$fm1 = Season::next_full_moon( $fm0 );
$ok(
	$fm1 > $fm0 && abs( ( $fm1 - $fm0 ) - Season::SYNODIC ) <= 1,
	'next_full_moon($fm) advances strictly to the following full moon (~1 synodic month later)'
);

$fm_2026  = Season::next_full_moon( $mid_2026 );
$fm_2026b = Season::next_full_moon( $fm_2026 );
$ok(
	$fm_2026 > $mid_2026
	&& ( $fm_2026 - $mid_2026 ) <= (int) ceil( Season::SYNODIC )
	&& $fm_2026b > $fm_2026
	&& abs( ( $fm_2026b - $fm_2026 ) - Season::SYNODIC ) <= 1,
	'next_full_moon() works for 2026 timestamps and chains cleanly across cycles'
);

$live_fm_before = time();
$ok(
	Season::next_full_moon() > $live_fm_before,
	'next_full_moon() with no argument returns a timestamp strictly after now'
);

// ── 5. reset_before($key) and label($start, $end) ─────────────────────────────
$rb_ok = true;
for ( $i = 0; $i < 6; $i++ ) {
	$key = $windows[ $i ]['key'];
	$rb  = Season::reset_before( $key );
	$cur_prev = Season::current( $key - 1 );
	if ( $rb !== $windows[ $i ]['start'] || $rb !== $cur_prev['start'] ) {
		$rb_ok = false;
	}
}
$ok( $rb_ok, 'reset_before($key) equals window start and current($key - 1)["start"] for 6 consecutive keys' );

$may_16 = $ny_ts( '2026-05-16 10:00:00' );
$jun_15 = $ny_ts( '2026-06-15 10:00:00' );
$ok(
	Season::label( $may_16, $jun_15 ) === 'May 16, 2026 – Jun 15, 2026',
	'label($start, $end) formats "M j, Y – M j, Y"'
);
$ok(
	Season::label( 0, $jun_15 ) === 'Jun 15, 2026',
	'label(0, $end) drops the start date when start is 0'
);

// 2026-06-01 02:00:00 UTC is still 2026-05-31 22:00:00 EDT in America/New_York.
$utc_jun1_ny_may31 = ( new \DateTimeImmutable( '2026-06-01 02:00:00', new \DateTimeZone( 'UTC' ) ) )->getTimestamp();
$ok(
	Season::label( 0, $utc_jun1_ny_may31 ) === 'May 31, 2026',
	'label() formats timestamps in America/New_York rather than UTC'
);

echo "\n" . ( $fails ? "FAIL ($fails)" : 'ALL PASS' ) . "  $passes/" . ( $passes + $fails ) . " assertions\n";
exit( $fails ? 1 : 0 );
