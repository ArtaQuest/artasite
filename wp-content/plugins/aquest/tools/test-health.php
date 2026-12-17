<?php
/**
 * Standalone unit-test harness for the Health pulse helpers (src/Health.php).
 *
 * No WordPress, no database, no network: stubs only the WP constants/helpers
 * Health.php needs at load/helper time and reaches private statics via
 * ReflectionMethod without altering Health.php's behaviour.
 *
 * Covers:
 *  - summarise(): empty, all ok, one warn, one fail, mixed fail+warn precedence, exact keys
 *  - c(): field shape, default evidence, string detail coercion, non-string evidence JSON encoding
 *  - hex_of(): uppercase/lowercase/mixed hex, whitespace, boundaries, missing/shorthand/invalid, preg_quote
 *  - check_brand(): missing aq_brand_css_vars(), canonical Orbit v2 normalisation (with/without --rare),
 *    drifted --yang/--yin/--rare, zero-padded hex formatting, unparseable CSS
 *  - ago(): future/0s, seconds, minutes, hours, days, epoch 0, large ages
 *  - kb(): missing file, empty path, 0-byte file, small/rounding boundaries, large files
 *
 * Run: php wp-content/plugins/aquest/tools/test-health.php
 * Exit codes: 0 = pass, 1 = fail.
 */

if ( PHP_SAPI !== 'cli' ) {
	http_response_code( 403 );
	exit( 1 );
}

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );
}
if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
	define( 'HOUR_IN_SECONDS', 3600 );
}
if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}
if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( $value, $flags = 0 ) {
		return json_encode( $value, $flags );
	}
}

require dirname( __DIR__ ) . '/src/Health.php';

use AQ\Health;

$fails = 0;
$n     = 0;
$check = function ( $ok, $what ) use ( &$fails, &$n ) {
	$n++;
	if ( $ok ) {
		echo "PASS $what\n";
	} else {
		$fails++;
		echo "FAIL $what\n";
	}
};

$call = function ( $method, ...$args ) {
	$m = new \ReflectionMethod( Health::class, $method );
	if ( PHP_VERSION_ID < 80100 ) {
		$m->setAccessible( true );
	}
	return $m->invokeArgs( null, $args );
};

// ── c() — field shape & coercion ─────────────────────────────────────────────
$row_default = $call( 'c', 'build.manifest', 'build', 'Vite manifest', Health::OK, '12 entries' );
$check(
	array_keys( $row_default ) === [ 'id', 'group', 'label', 'status', 'detail', 'evidence' ],
	'c() returns exact expected keys'
);
$check(
	'build.manifest' === $row_default['id']
	&& 'build' === $row_default['group']
	&& 'Vite manifest' === $row_default['label']
	&& Health::OK === $row_default['status']
	&& '12 entries' === $row_default['detail']
	&& '' === $row_default['evidence'],
	'c() preserves fields and defaults evidence to empty string'
);

$row_str_ev = $call( 'c', 'ops.cron', 'ops', 'Scheduled jobs', Health::WARN, 3, 'prune job (4d ago)' );
$check(
	'3' === $row_str_ev['detail'] && 'prune job (4d ago)' === $row_str_ev['evidence'],
	'c() casts detail to string and keeps string evidence verbatim'
);

$row_arr_ev = $call( 'c', 'api.handlers', 'api', 'Route handlers', Health::FAIL, 'broken', [ 'missing' => [ 'Foo::bar' ], 'n' => 1 ] );
$check(
	'{"missing":["Foo::bar"],"n":1}' === $row_arr_ev['evidence'],
	'c() JSON-encodes non-string evidence via wp_json_encode()'
);

// ── summarise() — counts and overall status ──────────────────────────────────
$s_empty = $call( 'summarise', [] );
$check(
	array_keys( $s_empty ) === [ 'total', 'ok', 'warn', 'fail', 'status' ]
	&& 0 === $s_empty['total']
	&& 0 === $s_empty['ok']
	&& 0 === $s_empty['warn']
	&& 0 === $s_empty['fail']
	&& Health::OK === $s_empty['status'],
	'summarise([]) returns zero counts and ok status'
);

$mk = function ( $id, $status ) use ( $call ) {
	return $call( 'c', $id, 'ops', $id, $status, '' );
};

$s_ok = $call( 'summarise', [ $mk( 'a', Health::OK ), $mk( 'b', Health::OK ), $mk( 'c', Health::OK ) ] );
$check(
	3 === $s_ok['total'] && 3 === $s_ok['ok'] && 0 === $s_ok['warn'] && 0 === $s_ok['fail'] && Health::OK === $s_ok['status'],
	'summarise() all ok → total=3, ok=3, warn=0, fail=0, status=ok'
);

$s_warn = $call( 'summarise', [ $mk( 'a', Health::OK ), $mk( 'b', Health::WARN ), $mk( 'c', Health::OK ) ] );
$check(
	3 === $s_warn['total'] && 2 === $s_warn['ok'] && 1 === $s_warn['warn'] && 0 === $s_warn['fail'] && Health::WARN === $s_warn['status'],
	'summarise() one warn → total=3, ok=2, warn=1, fail=0, status=warn'
);

$s_fail = $call( 'summarise', [ $mk( 'a', Health::OK ), $mk( 'b', Health::FAIL ), $mk( 'c', Health::OK ) ] );
$check(
	3 === $s_fail['total'] && 2 === $s_fail['ok'] && 0 === $s_fail['warn'] && 1 === $s_fail['fail'] && Health::FAIL === $s_fail['status'],
	'summarise() one fail → total=3, ok=2, warn=0, fail=1, status=fail'
);

$s_mixed = $call( 'summarise', [
	$mk( 'a', Health::OK ),
	$mk( 'b', Health::WARN ),
	$mk( 'c', Health::FAIL ),
	$mk( 'd', Health::WARN ),
] );
$check(
	4 === $s_mixed['total'] && 1 === $s_mixed['ok'] && 2 === $s_mixed['warn'] && 1 === $s_mixed['fail'] && Health::FAIL === $s_mixed['status'],
	'summarise() fail overrides warn → total=4, ok=1, warn=2, fail=1, status=fail'
);

// ── hex_of() — CSS custom-property hex parser ────────────────────────────────
$css_sample = ':root { --yang: #FFA642; --yin  :  #42a6Ff; --rare:#a642ff; --black: #000000; --white: #ffffff; --low: #0a0b0c; --short: #fff; --bad: #GGGGGG; }';
$check( [ 255, 166, 66 ] === $call( 'hex_of', $css_sample, 'yang' ), 'hex_of() parses uppercase #FFA642' );
$check( [ 66, 166, 255 ] === $call( 'hex_of', $css_sample, 'yin' ), 'hex_of() parses mixed-case with whitespace #42a6Ff' );
$check( [ 166, 66, 255 ] === $call( 'hex_of', $css_sample, 'rare' ), 'hex_of() parses compact lowercase #a642ff' );
$check( [ 0, 0, 0 ] === $call( 'hex_of', $css_sample, 'black' ), 'hex_of() parses #000000' );
$check( [ 255, 255, 255 ] === $call( 'hex_of', $css_sample, 'white' ), 'hex_of() parses #ffffff' );
$check( [ 10, 11, 12 ] === $call( 'hex_of', $css_sample, 'low' ), 'hex_of() parses leading-zero channels #0a0b0c' );
$check( null === $call( 'hex_of', $css_sample, 'missing' ), 'hex_of() returns null for missing token' );
$check( null === $call( 'hex_of', $css_sample, 'short' ), 'hex_of() rejects 3-digit shorthand #fff' );
$check( null === $call( 'hex_of', $css_sample, 'bad' ), 'hex_of() rejects non-hex #GGGGGG' );
$check(
	null === $call( 'hex_of', '--fooxbar: #112233;', 'foo.bar' )
	&& [ 17, 34, 51 ] === $call( 'hex_of', '--foo.bar: #112233;', 'foo.bar' ),
	'hex_of() escapes regex metacharacters in token name'
);

// ── check_brand() — Orbit v2 palette & colour normalisation ────────────────────
// 1) Before aq_brand_css_vars() is defined, check_brand() must WARN cleanly.
$brand_missing_fn = $call( 'check_brand' );
$check(
	1 === count( $brand_missing_fn )
	&& 'brand.tokens' === $brand_missing_fn[0]['id']
	&& 'brand' === $brand_missing_fn[0]['group']
	&& Health::WARN === $brand_missing_fn[0]['status']
	&& false !== strpos( $brand_missing_fn[0]['detail'], 'aq_brand_css_vars()' ),
	'check_brand() warns when aq_brand_css_vars() is not loaded'
);

$GLOBALS['aq_test_brand_css'] = '';
// Declare conditionally so PHP does not hoist aq_brand_css_vars() before test 1 above.
if ( ! function_exists( 'aq_brand_css_vars' ) ) {
	function aq_brand_css_vars() {
		return $GLOBALS['aq_test_brand_css'];
	}
}

// 2) Lowercase/mixed canonical tokens normalise to uppercase #FFA642 · #42A6FF · #A642FF.
$GLOBALS['aq_test_brand_css'] = ':root { --yang: #ffa642; --yin: #42a6ff; --rare: #a642ff; }';
$brand_ok = $call( 'check_brand' );
$check(
	1 === count( $brand_ok )
	&& Health::OK === $brand_ok[0]['status']
	&& '#FFA642 · #42A6FF · #A642FF' === $brand_ok[0]['detail']
	&& 'canonical Orbit v2 tokens match' === $brand_ok[0]['evidence'],
	'check_brand() accepts canonical lowercase Orbit v2 palette and normalises to uppercase'
);

// 3) Canonical --yang and --yin without --rare still pass.
$GLOBALS['aq_test_brand_css'] = ':root { --yang: #FFA642; --yin: #42A6FF; }';
$brand_no_rare = $call( 'check_brand' );
$check(
	Health::OK === $brand_no_rare[0]['status'] && '#FFA642 · #42A6FF' === $brand_no_rare[0]['detail'],
	'check_brand() accepts canonical --yang and --yin when --rare is absent'
);

// 4) Drifted --yang with leading-zero channels verifies zero-padded uppercase hex formatting.
$GLOBALS['aq_test_brand_css'] = ':root { --yang: #010203; --yin: #42a6ff; --rare: #a642ff; }';
$brand_drift_yang = $call( 'check_brand' );
$check(
	Health::WARN === $brand_drift_yang[0]['status']
	&& 'theme brand tokens drifted: #010203 / #42A6FF / #A642FF' === $brand_drift_yang[0]['detail']
	&& 'expected #FFA642 / #42A6FF / #A642FF' === $brand_drift_yang[0]['evidence'],
	'check_brand() warns on drifted --yang and zero-pads hex channels'
);

// 5) Drifted --yin.
$GLOBALS['aq_test_brand_css'] = ':root { --yang: #ffa642; --yin: #0000ff; --rare: #a642ff; }';
$brand_drift_yin = $call( 'check_brand' );
$check(
	Health::WARN === $brand_drift_yin[0]['status']
	&& 'theme brand tokens drifted: #FFA642 / #0000FF / #A642FF' === $brand_drift_yin[0]['detail']
	&& 'expected #FFA642 / #42A6FF / #A642FF' === $brand_drift_yin[0]['evidence'],
	'check_brand() warns on drifted --yin'
);

// 6) Drifted --rare.
$GLOBALS['aq_test_brand_css'] = ':root { --yang: #ffa642; --yin: #42a6ff; --rare: #123456; }';
$brand_drift_rare = $call( 'check_brand' );
$check(
	Health::WARN === $brand_drift_rare[0]['status']
	&& 'theme brand tokens drifted: #FFA642 / #42A6FF / #123456' === $brand_drift_rare[0]['detail']
	&& 'expected #FFA642 / #42A6FF / #A642FF' === $brand_drift_rare[0]['evidence'],
	'check_brand() warns on drifted --rare'
);

// 7) Missing --yang or --yin cannot be parsed.
$GLOBALS['aq_test_brand_css'] = ':root { --yang: #FFA642; }';
$brand_unparseable = $call( 'check_brand' );
$check(
	Health::WARN === $brand_unparseable[0]['status']
	&& 'could not parse --yang / --yin out of the theme CSS' === $brand_unparseable[0]['detail']
	&& '' === $brand_unparseable[0]['evidence'],
	'check_brand() warns when --yin is missing from CSS'
);

$GLOBALS['aq_test_brand_css'] = ':root { --yin: #42A6FF; }';
$brand_missing_yang = $call( 'check_brand' );
$check(
	Health::WARN === $brand_missing_yang[0]['status']
	&& 'could not parse --yang / --yin out of the theme CSS' === $brand_missing_yang[0]['detail']
	&& '' === $brand_missing_yang[0]['evidence'],
	'check_brand() warns when --yang is missing from CSS'
);

$GLOBALS['aq_test_brand_css'] = '';
$brand_empty = $call( 'check_brand' );
$check(
	Health::WARN === $brand_empty[0]['status']
	&& 'could not parse --yang / --yin out of the theme CSS' === $brand_empty[0]['detail']
	&& '' === $brand_empty[0]['evidence'],
	'check_brand() warns when CSS is empty'
);

// ── ago() — relative time buckets & edge cases ───────────────────────────────
$now = time();
$check( '0s' === $call( 'ago', $now + 600 ), 'ago() clamps future timestamps to 0s' );

$ago_now = $call( 'ago', $now );
$check( in_array( $ago_now, [ '0s', '1s' ], true ), 'ago(now) returns 0s (or 1s across tick)' );

$ago_sec = $call( 'ago', $now - 45 );
$check( in_array( $ago_sec, [ '45s', '46s' ], true ), 'ago() formats <90s in seconds' );

$ago_85 = $call( 'ago', $now - 85 );
$check( 1 === preg_match( '/^(85|86)s$/', $ago_85 ), 'ago() keeps 85s in seconds bucket' );

$check( '2m' === $call( 'ago', $now - 95 ), 'ago() switches to minutes at >=90s (95s → 2m)' );
$check( '10m' === $call( 'ago', $now - 600 ), 'ago() formats 600s as 10m' );
$check( '88m' === $call( 'ago', $now - 5300 ), 'ago() keeps <5400s in minutes bucket (5300s → 88m)' );

$check( '2h' === $call( 'ago', $now - 5500 ), 'ago() switches to hours at >=5400s (5500s → 2h)' );
$check( '2h' === $call( 'ago', $now - 7200 ), 'ago() formats 7200s as 2h' );
$check( '47h' === $call( 'ago', $now - 170000 ), 'ago() keeps <172800s in hours bucket (170000s → 47h)' );

$check( '2d' === $call( 'ago', $now - 175000 ), 'ago() switches to days at >=172800s (175000s → 2d)' );
$check( '100d' === $call( 'ago', $now - 100 * 86400 ), 'ago() formats large age (100 days) as 100d' );

$ago_zero = $call( 'ago', 0 );
$check(
	1 === preg_match( '/^(\d+)d$/', $ago_zero, $m ) && (int) $m[1] > 19000,
	'ago(0) returns Unix epoch age in days (>19000d)'
);

// ── kb() — file size formatting & edge cases ─────────────────────────────────
$tmp_files = [];
$mk_file   = function ( $bytes ) use ( &$tmp_files ) {
	$path = tempnam( sys_get_temp_dir(), 'aq-health-' );
	$tmp_files[] = $path;
	$fp = fopen( $path, 'wb' );
	if ( $bytes > 0 ) {
		ftruncate( $fp, $bytes );
	}
	fclose( $fp );
	clearstatcache( true, $path );
	return $path;
};

try {
	$missing = sys_get_temp_dir() . '/aq-health-missing-' . uniqid( '', true );
	$check( '?' === $call( 'kb', $missing ), 'kb() returns ? for missing file' );
	$check( '?' === $call( 'kb', '' ), 'kb() returns ? for empty path' );
	$check( '?' === $call( 'kb', $mk_file( 0 ) ), 'kb() returns ? for 0-byte file' );
	$check( '0 KB' === $call( 'kb', $mk_file( 100 ) ), 'kb() rounds 100 bytes to 0 KB' );
	$check( '1 KB' === $call( 'kb', $mk_file( 1024 ) ), 'kb() formats 1024 bytes as 1 KB' );
	$check( '1 KB' === $call( 'kb', $mk_file( 1535 ) ), 'kb() rounds 1535 bytes to 1 KB' );
	$check( '2 KB' === $call( 'kb', $mk_file( 1536 ) ), 'kb() rounds 1536 bytes to 2 KB' );
	$check( '5120 KB' === $call( 'kb', $mk_file( 5 * 1024 * 1024 ) ), 'kb() formats 5 MB file as 5120 KB' );
	$check( '102400 KB' === $call( 'kb', $mk_file( 100 * 1024 * 1024 ) ), 'kb() formats 100 MB file as 102400 KB' );
} finally {
	foreach ( $tmp_files as $f ) {
		if ( is_file( $f ) ) {
			@unlink( $f );
		}
	}
}

echo ( $fails ? 'FAIL' : 'OK' ) . ' test-health.php: ' . ( $n - $fails ) . "/$n passed\n";
exit( $fails ? 1 : 0 );
