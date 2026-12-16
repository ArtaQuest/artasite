<?php
/**
 * The ArtaCast relay VM schedule (plugin 1.25.51+): AQ\CastRelay, with a scripted Azure and relay.
 *   · spans(): each episode needs [start − 35 min, end + 30 min]; spans closer than 30 min merge;
 *   · plan(): every timing edge — T-35 exactly, already running, booting, checks, the one restart,
 *     the one alert, live streams never stopped, reschedules, cancellations, back-to-back episodes,
 *     the operator's start/stop, a VM somebody started by hand, the nightly safety stop;
 *   · tick(): the same against a fake Azure — what is POSTed and when, the 45 s gap, the lock;
 *   · run_checks(): health, TLS days, the secret proof and the encode self-test (with cold-boot retry).
 *
 *   php wp-content/plugins/aquest/tools/test-cast-relay.php     (exit 0 pass, 1 fail, 2 skip)
 */
namespace {
	if ( ! function_exists( 'openssl_encrypt' ) ) { echo "SKIP  openssl is not installed\n"; exit( 2 ); }
	define( 'ABSPATH', __DIR__ . '/' );
	$GLOBALS['T_ERRFILE'] = tempnam( sys_get_temp_dir(), 'aqrelay' );
	ini_set( 'error_log', $GLOBALS['T_ERRFILE'] ); ini_set( 'log_errors', '1' );
	function t_errlog() { $c = (string) @file_get_contents( $GLOBALS['T_ERRFILE'] ); return '' === $c ? [] : explode( "\n", trim( $c ) ); }
	function t_errlog_reset() { file_put_contents( $GLOBALS['T_ERRFILE'], '' ); }
	$GLOBALS['T_OPT'] = [];
	function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['T_OPT'] ) ? $GLOBALS['T_OPT'][ $k ] : $d; }
	function update_option( $k, $v, $a = null ) { $GLOBALS['T_OPT'][ $k ] = $v; return true; }
	function add_option( $k, $v, $d = '', $a = null ) { if ( array_key_exists( $k, $GLOBALS['T_OPT'] ) ) { return false; } $GLOBALS['T_OPT'][ $k ] = $v; return true; }
	function delete_option( $k ) { unset( $GLOBALS['T_OPT'][ $k ] ); return true; }
	function wp_parse_url( $u, $c = -1 ) { return parse_url( $u, $c ); }
	function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f | JSON_UNESCAPED_SLASHES ); }
	function wp_strip_all_tags( $s ) { return strip_tags( (string) $s ); }
	function home_url( $p = '' ) { return 'https://artaquest.com' . $p; }
	function wp_date( $f, $ts, $tz = null ) { $d = new DateTime( '@' . (int) $ts ); if ( $tz ) { $d->setTimezone( $tz ); } return $d->format( $f ); }
}
namespace AQ {
	final class Secrets { public static function get( $k, $d = '' ) { return $GLOBALS['T_SECRETS'][ $k ] ?? $d; } }
	final class Mailer { public static $sent = []; public static $attempts = 0; public static $ok = true; public static function send( $key, $to, $vars = [] ) { self::$attempts++; if ( ! self::$ok ) { return false; } self::$sent[] = [ $key, $to, $vars ]; return true; } }
	final class Cast {
		const FORMAT = 'academic';
		public static function row( $id ) { return [ 'id' => (int) $id, 'meet_id' => (int) $id * 10 ]; }
		public static function host_of( $r ) { return (object) [ 'ID' => 5, 'user_email' => 11 === (int) $r['id'] ? 'host@example.org' : 'other-host@example.org' ]; }
	}
	require dirname( __DIR__ ) . '/src/CastLive.php';
	require dirname( __DIR__ ) . '/src/CastRelay.php';
}
namespace {
	use AQ\CastRelay as R;
	$fails = 0; $passes = 0;
	function t_ok( $c, $l ) { global $fails, $passes; if ( $c ) { $passes++; echo "PASS  $l\n"; } else { $fails++; echo "FAIL  $l\n"; } }

	$H = 3600; $M = 60;
	$T = 1797325200; // a booked start: 2026-12-15 09:00 UTC (12:00 in Istanbul)
	$E = $T + 90 * $M; // its booked end
	$ep = [ [ $T, $E, 11 ] ];

	// ── spans ───────────────────────────────────────────────────────────────
	$sp = R::spans( $ep );
	t_ok( $sp === [ [ $T - 35 * $M, $E + 30 * $M ] ], 'one episode: on 35 min before the start, off 30 min after the end' );
	t_ok( count( R::spans( [ [ $T, $E, 1 ], [ $E, $E + 90 * $M, 2 ] ] ) ) === 1, 'back-to-back episodes are one window' );
	t_ok( count( R::spans( [ [ $T, $E, 1 ], [ $E + 2 * $H, $E + 3 * $H, 2 ] ] ) ) === 2, 'episodes 2 h apart: two windows (off for the 55 minutes between)' );
	t_ok( count( R::spans( [ [ $T, $E, 1 ], [ $E + 90 * $M, $E + 3 * $H, 2 ] ] ) ) === 1, 'episodes 90 min apart: one window (a 25-minute gap is not worth a stop and a boot)' );
	$far = R::spans( [ [ $E + 5 * $H, $E + 6 * $H, 2 ], [ $T, $E, 1 ] ] );
	t_ok( count( $far ) === 2 && $far[0][0] === $T - 35 * $M, 'episodes 5 h apart: two windows, sorted whatever the input order' );
	$g = ( $E + 30 * $M ) + 30 * $M + 35 * $M; // next start such that the gap between windows is exactly 30 min
	t_ok( count( R::spans( [ [ $T, $E, 1 ], [ $g, $g + $H, 2 ] ] ) ) === 2, 'a gap of exactly 30 min between windows is not merged' );
	t_ok( count( R::spans( [ [ $T, $E, 1 ], [ $g - 1, $g + $H, 2 ] ] ) ) === 1, 'a gap one second under 30 min is merged' );
	t_ok( R::spans( [ [ $T, $T, 1 ], [ 0, 100, 2 ] ] ) === [ [ $T - 35 * $M, $T + 30 * $M ] ] && R::spans( [ [ 0, 100, 2 ] ] ) === [], 'a zero-length episode still gets its lead and tail; an unscheduled (start 0) row is ignored' );

	// ── plan ────────────────────────────────────────────────────────────────
	$off = [ 'power' => 'deallocated' ];
	t_ok( R::plan( $T - 35 * $M - 1, $sp, $off, false )[0] === 'none', 'T-35 min minus one second: nothing yet' );
	t_ok( R::plan( $T - 35 * $M, $sp, $off, false )[0] === 'start', 'T-35 min exactly: start' );
	t_ok( R::plan( $T - 26 * $M, $sp, $off, false )[0] === 'start', 'a late tick (T-26) still starts it' );
	t_ok( R::plan( $T + 10 * $M, $sp, [ 'power' => 'stopped' ], false )[0] === 'start', 'a STOPPED (not deallocated) VM inside the window is started too' );
	t_ok( R::plan( $T - 30 * $M, $sp, [ 'power' => 'starting' ], false )[0] === 'wait', 'starting: wait' );
	t_ok( R::plan( $T - 30 * $M, $sp, [ 'power' => 'deallocating' ], false )[0] === 'wait', 'still deallocating from before: wait, start once it is down' );
	t_ok( R::plan( $T - 30 * $M, $sp, [ 'power' => 'unknown' ], false )[0] === 'wait', 'Azure unsure: wait, never start blind' );
	$run = [ 'power' => 'running', 'boot_at' => $T - 34 * $M ];
	t_ok( R::plan( $T - 34 * $M + 30, $sp, $run, false )[0] === 'wait', 'running for 30 s: let it boot' );
	t_ok( R::plan( $T - 34 * $M + 119, $sp, $run, false )[0] === 'wait', 'running for 119 s: still warming up after cold boot' );
	t_ok( R::plan( $T - 32 * $M, $sp, $run, false )[0] === 'test', 'running for 120 s: first check (no second start — "already running" is a no-op)' );
	$already = [ 'power' => 'running', 'boot_at' => $T - 5 * $H ];
	t_ok( R::plan( $T - 35 * $M, $sp, $already, false )[0] === 'test', 'already running when the window opens: no start, but it is checked' );
	$pass = $run + [ 'test' => [ 'state' => 'pass', 'at' => $T - 32 * $M, 'checked_at' => $T - 32 * $M, 'boot_at' => $T - 34 * $M ] ];
	t_ok( R::plan( $T - 25 * $M, $sp, $pass, false )[0] === 'none', 'passed: ready, nothing to do' );
	t_ok( R::plan( $T - 22 * $M, $sp, $pass, false )[0] === 'recheck', 'ten minutes after a pass: a quick /healthz recheck' );
	$stale = $pass; $stale['test']['state'] = 'stale';
	t_ok( R::plan( $T - 20 * $M, $sp, $stale, false )[0] === 'test', 'a failed recheck: the full check again' );
	$warm = $run + [ 'test' => [ 'state' => 'warming', 'at' => $T - 32 * $M, 'boot_at' => $T - 34 * $M ] ];
	t_ok( R::plan( $T - 32 * $M + 30, $sp, $warm, false )[0] === 'wait' && R::plan( $T - 31 * $M, $sp, $warm, false )[0] === 'test', 'still booting: check again a minute later' );
	$fail = $run + [ 'test' => [ 'state' => 'fail', 'at' => $T - 28 * $M, 'boot_at' => $T - 34 * $M ] ];
	t_ok( R::plan( $T - 28 * $M, $sp, $fail, false )[0] === 'restart', 'failed: one automatic restart' );
	$fail2 = [ 'power' => 'running', 'boot_at' => $T - 27 * $M, 'restarts' => 1, 'test' => [ 'state' => 'fail', 'at' => $T - 22 * $M, 'boot_at' => $T - 27 * $M ] ];
	t_ok( R::plan( $T - 22 * $M, $sp, $fail2, false )[0] === 'alert', 'failed again after the restart: alert' );
	$fail3 = $fail2 + [ 'alerted_at' => $T - 22 * $M ];
	t_ok( R::plan( $T - 20 * $M, $sp, $fail3, false )[0] === 'none', 'alerted once: no second mail' );
	t_ok( R::plan( $T - 17 * $M, $sp, $fail3, false )[0] === 'test', 'and the checks keep running every 5 minutes' );
	$livep = $pass + [ 'needed_at' => $T ];
	t_ok( R::plan( $T + 10 * $M, $sp, $livep, true )[0] === 'none', 'live inside the window: no checks (the self-test would steal CPU)' );

	// stopping
	$done = $pass + [ 'needed_at' => $E + 29 * $M ];
	t_ok( R::plan( $E + 30 * $M - 1, $sp, $done, false )[0] !== 'deallocate', 'end + 29:59: still on' );
	t_ok( R::plan( $E + 30 * $M, $sp, $done, false ) [0] === 'deallocate', 'end + 30 min, nothing live: deallocate' );
	t_ok( R::plan( $E + 2 * $H, $sp, $done, true )[0] === 'none', 'a stream still live after the window: NEVER stopped' );
	t_ok( R::plan( $E + 2 * $H, $sp, [ 'power' => 'deallocated' ], false )[0] === 'none', 'already deallocated: nothing' );
	$b2b = R::spans( [ [ $T, $E, 1 ], [ $E + 30 * $M, $E + 2 * $H, 2 ] ] );
	t_ok( R::plan( $E + 35 * $M, $b2b, $done, false )[0] !== 'deallocate', 'back-to-back: not deallocated between the two episodes' );
	t_ok( R::plan( $E + 2 * $H + 30 * $M, $b2b, array_merge( $done, [ 'needed_at' => $E + 2 * $H ] ), false )[0] === 'deallocate', 'back-to-back: deallocated 30 min after the second' );
	// reschedules and cancellations: the plan reads the meeting times afresh every tick
	$moved = R::spans( [ [ $T + 3 * $H, $E + 3 * $H, 11 ] ] );
	t_ok( R::plan( $T - 35 * $M, $moved, $off, false )[0] === 'none', 'moved 3 h later: not started at the old time' );
	t_ok( R::plan( $T + 3 * $H - 35 * $M, $moved, $off, false )[0] === 'start', 'moved 3 h later: started at the new T-35' );
	t_ok( R::plan( $T - 10 * $M, $moved, $pass + [ 'needed_at' => $T - 11 * $M ], false )[0] === 'deallocate', 'moved after the VM started: deallocated (it comes back at the new T-35)' );
	t_ok( R::plan( $T - 10 * $M, [], $pass + [ 'needed_at' => $T - 11 * $M ], false )[0] === 'deallocate', 'cancelled after the VM started: deallocated' );
	t_ok( R::plan( $T - 35 * $M, [], $off, false )[0] === 'none', 'cancelled before: never started' );
	// the operator
	t_ok( R::plan( $T - 5 * $H, $sp, $off + [ 'hold_until' => $T - 3 * $H ], false ) === [ 'start', 'started by hand' ], '"Start relay now" with nothing booked: start' );
	t_ok( R::plan( $T - 3 * $H, $sp, [ 'power' => 'running', 'boot_at' => $T - 5 * $H, 'hold_until' => $T - 3 * $H, 'needed_at' => $T - 3 * $H - 60 ], false )[0] === 'deallocate', '…and deallocated when its two hours are up' );
	$quiet = $pass + [ 'needed_at' => $T, 'suppress_until' => $E + 30 * $M ];
	t_ok( R::plan( $T + 5 * $M, $sp, $quiet, false )[0] === 'deallocate' && R::plan( $T + 5 * $M, $sp, [ 'power' => 'deallocated', 'suppress_until' => $E + 30 * $M ], false )[0] === 'none', '"Stop relay" inside a window: stays off for the rest of it' );
	// a VM started outside the schedule (the Azure portal, az vm start)
	$stray = [ 'power' => 'running', 'boot_at' => $T - 10 * $H ];
	t_ok( R::plan( $T - 10 * $H, $sp, $stray, false )[0] === 'grace', 'running with nothing booked: an hour\'s grace' );
	t_ok( R::plan( $T - 9 * $H - 30 * $M, $sp, $stray + [ 'grace_until' => $T - 9 * $H ], false )[0] === 'none', '…not stopped during it' );
	t_ok( R::plan( $T - 9 * $H, $sp, $stray + [ 'grace_until' => $T - 9 * $H ], false )[0] === 'deallocate', '…deallocated after it' );
	// the nightly safety stop (03:00 Istanbul = 00:00 UTC)
	$night = 1797292800 + 10 * $M; // 2026-12-15 00:10 UTC = 03:10 Istanbul
	$gr = [ 'power' => 'running', 'boot_at' => $night - $H, 'grace_until' => $night + $H ];
	t_ok( R::plan( $night, [], $gr, false )[0] === 'deallocate', 'nightly: running with nothing in the next 2 h → deallocate (even inside a grace hour)' );
	t_ok( R::plan( $night, R::spans( [ [ $night + 80 * $M, $night + 3 * $H, 1 ] ] ), $gr, false )[0] === 'none', 'nightly: an episode window opening within 2 h → left alone' );
	t_ok( R::plan( $night, [], array_merge( $gr, [ 'night' => '2026-12-15' ] ), false )[0] === 'none', 'nightly: once a night' );
	t_ok( R::plan( $night, [], $gr, true )[0] === 'none', 'nightly: never while live' );
	t_ok( R::plan( $night + 2 * $H, [], array_merge( $gr, [ 'grace_until' => $night + 3 * $H ] ), false )[0] === 'none', 'outside 00:00–01:00 UTC the nightly pass does not run' );

	// ── tick, against a scripted Azure and relay ────────────────────────────
	$GLOBALS['T_SECRETS'] = [
		'CAST_RELAY_AZ_TENANT' => 'tenant-1', 'CAST_RELAY_AZ_CLIENT_ID' => 'client-1', 'CAST_RELAY_AZ_CLIENT_SECRET' => 'sp-secret-value',
		'CAST_RELAY_AZ_SUBSCRIPTION' => 'sub-1', 'CAST_LIVE_RELAY_URL' => 'wss://relay.test/ingest', 'CAST_LIVE_RELAY_SECRET' => str_repeat( 'relay-secret-', 4 ),
	];
	$az = [ 'power' => 'deallocated', 'calls' => [], 'streams' => 0, 'health' => true ];
	R::$http = function ( $m, $u, $a ) use ( &$az ) {
		if ( false !== strpos( $u, 'login.microsoftonline.com/tenant-1/' ) ) {
			return ( ( $a['body']['client_secret'] ?? '' ) === 'sp-secret-value' ) ? [ 200, '{"access_token":"tok"}' ] : [ 401, '{"error":"invalid_client"}' ];
		}
		if ( 'https://relay.test/healthz' === $u ) { return $az['health'] ? [ 200, json_encode( [ 'ok' => true, 'streams' => $az['streams'], 'max' => 1 ] ) ] : [ 0, 'connection refused' ]; }
		if ( false === strpos( $u, '/subscriptions/sub-1/resourceGroups/rg-artacast-relay/providers/Microsoft.Compute/virtualMachines/artacast-relay' ) || 'Bearer tok' !== ( $a['headers']['Authorization'] ?? '' ) ) { return [ 403, '{}' ]; }
		if ( 'GET' === $m ) { return [ 200, json_encode( [ 'statuses' => [ [ 'code' => 'ProvisioningState/succeeded' ], [ 'code' => 'PowerState/' . $az['power'] ] ] ] ) ]; }
		if ( ! empty( $az['fail_op'] ) && preg_match( '#/' . $az['fail_op'] . '\?#', $u ) ) { return [ 409, '{"error":{"message":"Conflict: another operation is running"}}' ]; }
		foreach ( [ 'start' => 'starting', 'restart' => 'running', 'deallocate' => 'deallocating' ] as $op => $to ) {
			if ( preg_match( '#/' . $op . '\?#', $u ) ) { $az['calls'][] = $op; $az['power'] = $to; return [ 202, '' ]; }
		}
		return [ 404, '{}' ];
	};
	$relay = [ 'probe' => 'does not forward', 'selftest' => true, 'cert_days' => 80 ];
	$seen = [];
	$default_ws = function ( $url, $origin, $hello, $timeout ) use ( &$relay, &$seen, &$now ) {
		$seen[] = $hello;
		$tk = \AQ\CastLive::open( $hello['ticket'], str_repeat( 'relay-secret-', 4 ) );
		$base = [ 'ok' => true, 'err' => '', 'cert_to' => $now + $relay['cert_days'] * 86400 ];
		if ( 'selftest' === $hello['t'] ) {
			return $base + [ 'msg' => ( $tk && 'selftest' === $tk['s'] ) ? [ 't' => 'selftest', 'ok' => $relay['selftest'], 'frames' => $relay['selftest'] ? 240 : 190, 'expected' => 240, 'seconds' => 8, 'encode_s' => $relay['selftest'] ? 8.6 : 14.2, 'note' => $relay['selftest'] ? 'kept up in real time' : 'the encode fell behind real time' ] : [ 't' => 'error', 'message' => 'This ticket is not valid' ] ];
		}
		return $base + [ 'msg' => [ 't' => 'error', 'message' => 'This ticket names an ingest the relay ' . $relay['probe'] . ' to.' ] ];
	};
	R::$ws = $default_ws;
	$now = 0;
	$step = function ( $at ) use ( &$now ) { $now = $at; R::$now = $at; R::reset_token(); return R::tick(); };
	R::$episodes = function ( $n ) use ( &$ep ) { return $ep; };
	$live = false;
	R::$live = function ( $n ) use ( &$live ) { return $live; };

	t_ok( $step( $T - 40 * $M ) === 'none' && $az['calls'] === [], 'T-40: nothing is started' );
	t_ok( $step( $T - 40 * $M + 20 ) === 'skip', 'a second tick 20 s later is dropped (the 45 s gap)' );
	t_ok( $step( $T - 35 * $M ) === 'start' && $az['calls'] === [ 'start' ], 'T-35: Azure is asked to start the VM' );
	$az['power'] = 'running';
	t_ok( $step( $T - 34 * $M ) === 'wait', 'T-34: the VM is running — booting' );
	t_ok( $step( $T - 33 * $M ) === 'wait', 'T-33: 60 s after boot — still warming up before first check' );
	t_ok( $step( $T - 32 * $M ) === 'test', 'T-32: 120 s after boot — the checks run' );
	$st = R::state();
	t_ok( 'pass' === $st['test']['state'] && 4 === count( $st['test']['checks'] ), 'all four checks pass: health, TLS, secret, encode' );
	t_ok( 'hello' === $seen[0]['t'] && 'selftest' === $seen[1]['t'] && 2 === count( $seen ), 'the secret probe and one self-test went over the WebSocket (no retry on pass)' );
	$probe_tk = \AQ\CastLive::open( $seen[0]['ticket'], str_repeat( 'relay-secret-', 4 ) );
	t_ok( $probe_tk && 'rtmps://relay-check.invalid/live2/probe' === $probe_tk['u'] && $probe_tk['e'] > $now, 'the probe ticket names a .invalid ingest — nothing can be streamed with it' );
	t_ok( 'ready' === R::badge()['state'] && false !== strpos( R::badge()['label'], 'Relay ready ✓' ), 'the host\'s badge: Relay ready ✓' );
	t_ok( $step( $T - 22 * $M ) === 'recheck' && 'pass' === R::state()['test']['state'], 'T-22: the periodic recheck passes' );
	t_ok( in_array( $step( $T + 30 * $M ), [ 'recheck', 'none' ], true ) && [ 'start' ] === $az['calls'], 'during the show: rechecks only, no Azure writes' );
	$live = true;
	t_ok( $step( $E + 31 * $M ) === 'none' && ! in_array( 'deallocate', $az['calls'], true ), 'end + 31 with the episode marked live: NOT deallocated' );
	$live = false; $az['streams'] = 1;
	t_ok( $step( $E + 40 * $M ) === 'none' && ! in_array( 'deallocate', $az['calls'], true ), 'end + 40 with the relay reporting a stream: NOT deallocated' );
	t_ok( R::stop_now()[0] === false && ! in_array( 'deallocate', $az['calls'], true ), '"Stop relay" while a stream is on is refused' );
	$az['streams'] = 0;
	t_ok( $step( $E + 45 * $M ) === 'deallocate' && end( $az['calls'] ) === 'deallocate', 'the stream ended: deallocated' );
	$az['power'] = 'deallocated';
	t_ok( $step( $E + 50 * $M ) === 'none' && 'off' === R::badge()['state'], 'off, and the badge says so' );
	$calls = count( $az['calls'] );
	t_ok( $step( $E + 60 * $M ) === 'none' && count( $az['calls'] ) === $calls, 'idle: no Azure writes' );

	// failure path: checks fail → one restart → fail again → one alert to the host and the operator
	$GLOBALS['T_OPT'] = []; $az = [ 'power' => 'deallocated', 'calls' => [], 'streams' => 0, 'health' => true ]; \AQ\Mailer::$sent = [];
	$relay['selftest'] = false;
	$step( $T - 35 * $M ); $az['power'] = 'running';
	$step( $T - 34 * $M ); $step( $T - 33 * $M );
	t_ok( $step( $T - 32 * $M ) === 'test' && 'warming' === R::state()['test']['state'], 'a failure 2–5 min after boot counts as still starting' );
	$step( $T - 31 * $M ); $step( $T - 30 * $M );
	t_ok( $step( $T - 29 * $M ) === 'test' && 'fail' === R::state()['test']['state'], '5 min after boot: a real failure' );
	t_ok( 'failed' === R::badge()['state'] && false !== strpos( R::badge()['label'], 'Relay not ready ✗' ) && false !== strpos( R::badge()['label'], 'fell behind' ), 'the host\'s badge: Relay not ready ✗, with the reason' );
	t_ok( $step( $T - 28 * $M ) === 'restart' && end( $az['calls'] ) === 'restart', 'one automatic restart' );
	t_ok( $step( $T - 27 * $M ) === 'wait', 'after the restart: 60 s wait during cold-boot warm-up' );
	t_ok( $step( $T - 26 * $M ) === 'test' && 'warming' === R::state()['test']['state'], 'after the restart: booting again, failures still count as starting' );
	for ( $i = 25; $i >= 23; $i-- ) { $step( $T - $i * $M ); }
	t_ok( 'fail' === R::state()['test']['state'] && 0 === count( \AQ\Mailer::$sent ), 'still failing 5 min after the restart (no mail yet)' );
	t_ok( $step( $T - 22 * $M ) === 'alert', 'then the alert' );
	$to = array_column( \AQ\Mailer::$sent, 1 );
	t_ok( [ 'arash@artaquest.org', 'host@example.org' ] === $to && 'cast_relay_alert' === \AQ\Mailer::$sent[0][0], 'emailed the operator and the episode\'s host' );
	t_ok( false !== strpos( \AQ\Mailer::$sent[0][2]['body'], 'fell behind real time' ) && false === strpos( json_encode( \AQ\Mailer::$sent ), 'relay-secret' ) && false === strpos( json_encode( \AQ\Mailer::$sent ), 'sp-secret' ), 'the mail says what failed and carries no secret' );
	for ( $i = 19; $i >= 10; $i-- ) { $step( $T - $i * $M ); }
	t_ok( 2 === count( \AQ\Mailer::$sent ) && 1 === count( array_keys( $az['calls'], 'restart', true ) ), 'no second restart, no second alert' );
	$relay['selftest'] = true;
	foreach ( [ 9, 8, 7 ] as $i ) { $step( $T - $i * $M ); }
	t_ok( 'pass' === R::state()['test']['state'] && 'ready' === R::badge()['state'], 'it recovers at the next 5-minute check: the badge turns green' );

	// ══ Critic E's must-fixes (alert retry, flapping, live guards, restart accounting, one lock) ══
	$reset = function () use ( &$az, &$relay ) { $GLOBALS['T_OPT'] = []; $az = [ 'power' => 'deallocated', 'calls' => [], 'streams' => 0, 'health' => true ]; \AQ\Mailer::$sent = []; \AQ\Mailer::$attempts = 0; \AQ\Mailer::$ok = true; $relay['selftest'] = true; };
	// drive a failing relay to the moment the alert is due; returns the step() result of that tick
	$to_alert = function () use ( &$step, &$az, &$relay, $T, $M ) {
		$relay['selftest'] = false;
		$step( $T - 35 * $M ); $az['power'] = 'running';
		foreach ( [ 34, 33, 32, 31, 30, 29, 28, 27, 26, 25, 24, 23 ] as $i ) { $step( $T - $i * $M ); }
		return $step( $T - 22 * $M );
	};
	$live = false; $az = [ 'power' => 'deallocated', 'calls' => [], 'streams' => 0, 'health' => true ];

	// MUST 1 — "told" only after somebody was actually emailed; a failed send is retried, then given up on
	$reset(); \AQ\Mailer::$ok = false;
	t_ok( 'alert' === $to_alert() && 0 === count( \AQ\Mailer::$sent ) && 0 === (int) R::state()['alerted_at'] && 1 === R::state()['alert_tries'], 'mail failed: the alert is NOT marked as sent (attempt 1)' );
	t_ok( 'alert' !== $step( $T - 21 * $M ), 'the retry waits (not on the very next minute)' );
	\AQ\Mailer::$ok = true;
	t_ok( 'alert' === $step( $T - 20 * $M ) && 2 === count( \AQ\Mailer::$sent ) && R::state()['alerted_at'] > 0, 'mail back: the retry reaches the operator and the host, and only then is it "told"' );
	for ( $i = 19; $i >= 8; $i-- ) { $step( $T - $i * $M ); }
	t_ok( 2 === count( \AQ\Mailer::$sent ), 'and nobody is mailed twice' );
	$reset(); \AQ\Mailer::$ok = false; $to_alert();
	for ( $i = 20; $i >= 12; $i -= 2 ) { $step( $T - $i * $M ); }
	t_ok( 3 === R::state()['alert_tries'] && 6 === \AQ\Mailer::$attempts && R::state()['alerted_at'] > 0, 'a mail system that never works: three attempts, then it stops trying (logged)' );
	t_ok( false !== strpos( json_encode( R::state()['log'] ), 'nobody (mail failed, attempt 1 of 3)' ), 'the event log says the mail failed' );

	// MUST 2 — a pass does not re-arm the alert: a flapping relay is one mail per boot
	$reset(); $to_alert();
	t_ok( 2 === count( \AQ\Mailer::$sent ), 'flapping: first failure mailed' );
	$relay['selftest'] = true;
	foreach ( [ 20, 19, 18, 17, 16, 15 ] as $i ) { $step( $T - $i * $M ); }
	t_ok( 'pass' === R::state()['test']['state'] && R::state()['alerted_at'] > 0, 'the relay recovers; the record that it was told stays' );
	$relay['selftest'] = false; $az['health'] = false;
	$step( $T + 10 * $M ); $az['health'] = true;
	$acts = [ $step( $T + 11 * $M ), $step( $T + 12 * $M ), $step( $T + 17 * $M ), $step( $T + 18 * $M ) ];
	t_ok( 'fail' === R::state()['test']['state'] && 2 === count( \AQ\Mailer::$sent ) && ! in_array( 'alert', $acts, true ) && 1 === count( array_keys( $az['calls'], 'restart', true ) ), 'it fails again in the same boot: no second mail, no second restart' );

	// MUST 3 — "Run checks now" never while live (it would steal the encoder's CPU)
	$reset(); $step( $T - 35 * $M ); $az['power'] = 'running'; $step( $T - 34 * $M );
	$n = count( $seen ); $live = true;
	[ $ok, $why ] = R::test_now();
	t_ok( ! $ok && false !== strpos( $why, 'stream is live' ) && count( $seen ) === $n, '"Run checks now" with the episode marked live: refused, no self-test run' );
	$live = false; $az['streams'] = 1;
	[ $ok, $why ] = R::test_now();
	t_ok( ! $ok && false !== strpos( $why, 'stream is live' ) && count( $seen ) === $n, '…and with the relay reporting a stream' );
	$az['streams'] = 0; $T_now = $T - 32 * $M; R::$now = $T_now; $now = $T_now;
	t_ok( R::test_now()[0] === true && count( $seen ) > $n, '…but runs when nothing is live' );

	// MUST 4 — a running VM whose /healthz is silent might be live: never auto-deallocated on that (for an hour)
	$reset();
	$GLOBALS['T_OPT'][ R::OPTION ] = [ 'power' => 'running', 'boot_at' => $T - 30 * $M, 'needed_at' => $E + 29 * $M, 'power_at' => $E + 29 * $M ];
	$az['power'] = 'running'; $az['health'] = false;
	$a1 = $step( $E + 31 * $M ); $a2 = $step( $E + 60 * $M ); $a3 = $step( $E + 85 * $M );
	t_ok( 'none' === $a1 && 'none' === $a2 && 'none' === $a3 && ! in_array( 'deallocate', $az['calls'], true ), 'healthz silent after the window: not deallocated for an hour' );
	$a4 = $step( $E + 31 * $M + 3700 );
	t_ok( 'deallocate' === $a4, '…then a relay that has been silent for an hour is dead, not live: deallocated' );
	t_ok( R::plan( $E + 40 * $M, $sp, $done, false, true )[0] === 'none' && R::plan( $T - 30 * $M, $sp, $run + [ 'test' => [ 'state' => 'fail', 'at' => $T - 28 * $M, 'boot_at' => $T - 34 * $M ] ], false, true )[0] === 'restart', 'plan: "unsure" blocks only the stop — inside a window a silent relay is still tested, restarted and alerted' );
	$reset(); $step( $T - 35 * $M ); $az['power'] = 'running'; $az['health'] = false; $step( $T - 34 * $M );
	t_ok( 'test' === $step( $T - 32 * $M ), 'inside the window a silent relay still gets its checks after warm-up' );

	// MUST 5 — a restart Azure refused is not "the one restart"
	$reset(); $az['fail_op'] = 'restart'; $relay['selftest'] = false;
	$step( $T - 35 * $M ); $az['power'] = 'running';
	foreach ( [ 34, 33, 32, 31, 30, 29 ] as $i ) { $step( $T - $i * $M ); }
	t_ok( 'restart' === $step( $T - 28 * $M ) && 0 === (int) R::state()['restarts'] && 1 === R::state()['restart_fails'], 'Azure refuses the restart: not counted, tried again' );
	t_ok( 'restart' === $step( $T - 27 * $M ) && 1 === (int) R::state()['restarts'], 'refused twice: counted, the alert comes next' );
	t_ok( 'alert' === $step( $T - 26 * $M ), '…and the alert follows' );

	// MUST 6 — every operator button runs under the tick's lock
	$reset(); $step( $T - 35 * $M ); $az['power'] = 'running'; $step( $T - 34 * $M ); $step( $T - 32 * $M );
	$nowx = $T - 25 * $M; R::$now = $nowx; $now = $nowx; R::reset_token();
	$GLOBALS['T_OPT'][ R::LOCK ] = $nowx - 5; $calls_before = count( $az['calls'] ); $seen_n = count( $seen );
	t_ok( 'busy' === R::start_now() && R::stop_now() === [ false, R::BUSY_MSG ] && R::test_now() === [ false, R::BUSY_MSG ] && count( $az['calls'] ) === $calls_before && count( $seen ) === $seen_n, 'lock held by a tick: Start / Stop / Run checks all say busy and touch nothing' );
	$GLOBALS['T_OPT'][ R::LOCK ] = $nowx - 179;
	t_ok( 'busy' === R::start_now(), 'a lock 179 s old is still a running tick' );
	$GLOBALS['T_OPT'][ R::LOCK ] = $nowx - 181;
	$res = R::test_now();
	t_ok( true === $res[0] && ! isset( $GLOBALS['T_OPT'][ R::LOCK ] ), 'a lock 181 s old is taken over, and released afterwards' );
	t_ok( R::stop_now()[0] === true && ! isset( $GLOBALS['T_OPT'][ R::LOCK ] ) && end( $az['calls'] ) === 'deallocate', 'Stop relay under the lock works and releases it' );
	$GLOBALS['T_OPT'][ R::LOCK ] = ( $nowx - 10 ) . ':deadbeef'; R::$now = $nowx;
	$tok_before = $GLOBALS['T_OPT'][ R::LOCK ];
	t_ok( 'busy' === R::tick( true ) && $tok_before === $GLOBALS['T_OPT'][ R::LOCK ], 'a tick that did not take the lock never deletes it' );
	unset( $GLOBALS['T_OPT'][ R::LOCK ] );

	// SHOULD — Stop relay reads the real power; a VM already down is not "stopped" again
	$reset(); $GLOBALS['T_OPT'][ R::OPTION ] = [ 'power' => 'running', 'boot_at' => $T, 'power_at' => $T ]; $az['power'] = 'deallocated'; R::$now = $T + 60; $now = $T + 60;
	t_ok( R::stop_now() === [ false, 'The VM is already deallocated.' ] && [] === $az['calls'], 'Stop relay: Azure says it is already deallocated — no call, honest message' );
	$az['power'] = 'running'; $az['health'] = false;
	[ $ok, $why ] = R::stop_now();
	t_ok( ! $ok && false !== strpos( $why, 'did not answer' ) && [] === $az['calls'], 'Stop relay with a silent relay: refused (it may be live)' );

	// SHOULD — the alert goes to this window's episodes only, with request id and meeting link
	$reset(); \AQ\Mailer::$ok = true;
	R::$episodes = function ( $n ) use ( $T, $E ) { return [ [ $T, $E, 11 ], [ $T + 86400, $E + 86400, 12 ] ]; };
	$to_alert();
	$to = array_column( \AQ\Mailer::$sent, 1 ); $body = \AQ\Mailer::$sent[0][2]['body'] ?? '';
	t_ok( [ 'arash@artaquest.org', 'host@example.org' ] === $to, 'tomorrow\'s episode and its host are not mailed' );
	t_ok( false !== strpos( $body, '#11' ) && false !== strpos( $body, 'https://artaquest.com/meet/110' ) && false === strpos( $body, '#12' ), 'the mail names the request and links the meeting room, only for this window' );
	R::$episodes = function ( $n ) use ( &$ep ) { return $ep; };
	$reset(); $GLOBALS['T_OPT'][ R::OPTION ] = [];
	R::$now = $T - 22 * $M; $now = $T - 22 * $M;
	$noeps = new ReflectionMethod( 'AQ\CastRelay', 'alert' ); $noeps->setAccessible( true );
	R::$episodes = function ( $n ) { return []; };
	$sentn = $noeps->invoke( null, [ 'test' => [ 'checks' => [ [ 'x', false, 'broken' ] ] ] ], [], $now );
	t_ok( 'arash@artaquest.org' === $sentn, 'a hand-started relay with nothing booked: only the operator is mailed' );
	R::$episodes = function ( $n ) use ( &$ep ) { return $ep; };

	// SHOULD — the badge does not claim what it cannot see
	$reset(); $now = $T - 25 * $M; R::$now = $now;
	$base = [ 'power' => 'running', 'boot_at' => $T - 34 * $M, 'power_at' => $now - 60 ];
	$GLOBALS['T_OPT'][ R::OPTION ] = $base + [ 'test' => [ 'state' => 'warming', 'at' => $now - 60, 'boot_at' => $T - 34 * $M ] ];
	t_ok( 'checking' === R::badge()['state'] && false !== strpos( R::badge()['label'], 'checking again' ), 'badge: warming → "checking again"' );
	$GLOBALS['T_OPT'][ R::OPTION ] = $base + [ 'test' => [ 'state' => 'stale', 'at' => $now - 60, 'boot_at' => $T - 34 * $M ] ];
	t_ok( false !== strpos( R::badge()['label'], 'checking again' ), 'badge: a failed quick recheck → "checking again", not "starting"' );
	$GLOBALS['T_OPT'][ R::OPTION ] = [ 'power' => 'running', 'boot_at' => $T - 34 * $M, 'power_at' => $now - 20 * $M, 'test' => [ 'state' => 'pass', 'at' => $now - 20 * $M, 'checked_at' => $now - 20 * $M, 'boot_at' => $T - 34 * $M ] ];
	t_ok( 'unknown' === R::badge()['state'] && false !== strpos( R::badge()['label'], 'unknown' ), 'badge: Azure silent for 20 min → "unknown", not a stale green tick' );
	$GLOBALS['T_OPT'][ R::OPTION ] = $base + [ 'azure_err' => 'AuthorizationFailed', 'test' => [ 'state' => 'pass', 'at' => $now, 'checked_at' => $now, 'boot_at' => $T - 34 * $M ] ];
	t_ok( 'unknown' === R::badge()['state'], 'badge: an Azure error → "unknown"' );
	$GLOBALS['T_OPT'][ R::OPTION ] = [ 'power' => 'deallocated', 'power_at' => $now - 60, 'suppress_until' => $now + 3600 ];
	t_ok( 'off' === R::badge()['state'] && false !== strpos( R::badge()['label'], 'stopped by hand' ), 'badge: stopped by hand → says so, not "starts by itself"' );
	$GLOBALS['T_OPT'][ R::OPTION ] = [ 'power' => 'starting', 'power_at' => $now - 60 ];
	t_ok( 'checking' === R::badge()['state'] && false !== strpos( R::badge()['label'], 'Relay starting' ), 'badge: starting' );
	$GLOBALS['T_OPT'][ R::OPTION ] = [ 'power' => 'deallocated', 'power_at' => $now - 25 * $M ];
	t_ok( 'off' === R::badge()['state'] && false !== strpos( R::badge()['label'], 'Relay off' ), 'badge: off (an idle VM polled every 30 min is not "unknown")' );


	// FIX ROUND — Stop relay runs the live check in every Azure state but the ones that are already down
	foreach ( [ 'unknown', 'starting', 'stopping' ] as $pw ) {
		$reset(); $az['power'] = $pw; $az['streams'] = 1; R::$now = $T - 10 * $M; $now = R::$now;
		[ $ok, $why ] = R::stop_now();
		t_ok( ! $ok && false !== strpos( $why, 'stream is live' ) && [] === $az['calls'], "Stop relay: Azure says '$pw' but the relay reports a stream — refused" );
		$az['streams'] = 0; $az['health'] = false;
		[ $ok, $why ] = R::stop_now();
		t_ok( ! $ok && false !== strpos( $why, 'did not answer' ) && [] === $az['calls'], "Stop relay: Azure says '$pw' and the relay is silent — refused (it may be live)" );
		$az['health'] = true;
	}
	$reset(); $az['power'] = 'stopped'; $az['health'] = false; R::$now = $T - 10 * $M; $now = R::$now;
	t_ok( true === R::stop_now()[0] && [ 'deallocate' ] === $az['calls'], "Stop relay: a 'stopped' (not deallocated) VM is deallocated — nothing can be streaming on it" );
	$az['health'] = true;

	// FIX ROUND — Run checks now refuses a silent relay too (it may be live), like Stop relay
	$reset(); $az['power'] = 'running'; R::$now = $T - 10 * $M; $now = R::$now; $seen_n = count( $seen );
	$az['health'] = false;
	[ $ok, $why ] = R::test_now();
	t_ok( ! $ok && false !== strpos( $why, 'did not answer' ) && count( $seen ) === $seen_n, 'Run checks now: the relay is silent — refused, no self-test run' );
	$az['health'] = true;
	t_ok( true === R::test_now()[0] && count( $seen ) > $seen_n, '…and runs once it answers with no stream' );

	// FIX ROUND — the letter says so when Azure refused the automatic restart
	$reset(); $az['fail_op'] = 'restart'; $relay['selftest'] = false;
	$step( $T - 35 * $M ); $az['power'] = 'running';
	foreach ( [ 34, 33, 32, 31, 30, 29, 28, 27, 26 ] as $i ) { $step( $T - $i * $M ); }
	$b4 = \AQ\Mailer::$sent[0][2]['body'] ?? '';
	t_ok( 2 === count( \AQ\Mailer::$sent ) && false !== strpos( $b4, 'the automatic restart was refused by Azure' ) && false === strpos( $b4, 'even after an automatic restart' ), 'restart refused twice: the letter says Azure refused the automatic restart' );
	unset( $az['fail_op'] );
	$reset(); $to_alert();
	$b4 = \AQ\Mailer::$sent[0][2]['body'] ?? '';
	t_ok( false !== strpos( $b4, 'even after an automatic restart' ) && false === strpos( $b4, 'refused by Azure' ), 'a restart that happened: the letter still says "even after an automatic restart"' );

	// FIX ROUND — restart_fails is cleared by a pass; the silence clock is cleared while the site knows a stream is on
	$reset(); $az['fail_op'] = 'restart'; $relay['selftest'] = false;
	$step( $T - 35 * $M ); $az['power'] = 'running';
	foreach ( [ 34, 33, 32, 31, 30, 29, 28 ] as $i ) { $step( $T - $i * $M ); }
	t_ok( 1 === (int) R::state()['restart_fails'], 'one refused restart is remembered' );
	unset( $az['fail_op'] ); $relay['selftest'] = true;
	foreach ( [ 27, 26, 25 ] as $i ) { $step( $T - $i * $M ); }
	t_ok( 'pass' === R::state()['test']['state'] && 0 === (int) R::state()['restart_fails'], 'a passing check clears the refused-restart count' );

	$reset();
	$GLOBALS['T_OPT'][ R::OPTION ] = [ 'power' => 'running', 'boot_at' => $T - 30 * $M, 'needed_at' => $E + 29 * $M, 'power_at' => $E + 29 * $M ];
	$az['power'] = 'running'; $az['health'] = false;
	$step( $E + 31 * $M );
	$since1 = (int) R::state()['health_unknown_since'];
	$live = true; $step( $E + 40 * $M ); $live = false;
	t_ok( $since1 > 0 && 0 === (int) R::state()['health_unknown_since'], 'the site marking the episode live clears the silence clock' );
	$step( $E + 50 * $M );
	t_ok( $E + 50 * $M === (int) R::state()['health_unknown_since'], 'silence after that is timed from then' );
	$az['health'] = true; $az['streams'] = 1; $step( $E + 55 * $M ); $az['streams'] = 0;
	t_ok( 0 === (int) R::state()['health_unknown_since'], 'the relay reporting a stream clears it too' );
	$az['health'] = true;

	// FIX ROUND — a given-up alert (3 failed sends) is loud: error_log and a prominent event-log line
	$reset(); t_errlog_reset(); \AQ\Mailer::$ok = false; $to_alert();
	for ( $i = 20; $i >= 12; $i -= 2 ) { $step( $T - $i * $M ); }
	$lg = json_encode( R::state()['log'], JSON_UNESCAPED_UNICODE );
	t_ok( 3 === R::state()['alert_tries'] && 1 === count( t_errlog() ) && false !== strpos( ( t_errlog()[0] ?? '' ), 'ALERT NOT DELIVERED' ), 'three failed sends: error_log says ALERT NOT DELIVERED, once' );
	t_ok( false !== strpos( $lg, '⚠ ALERT NOT DELIVERED' ), '…and the event log carries the prominent line' );
	$reset(); t_errlog_reset(); $to_alert();
	t_ok( [] === t_errlog() && false === strpos( json_encode( R::state()['log'], JSON_UNESCAPED_UNICODE ), 'NOT DELIVERED' ), 'a delivered alert logs nothing alarming' );

	// FIX ROUND — has_active_stream(): a silent /healthz is "maybe live", so CastLive::reconcile does not auto-end a broadcast
	$reset(); $GLOBALS['T_OPT'][ R::OPTION ] = [ 'power' => 'running' ];
	$az['health'] = false;
	t_ok( true === R::has_active_stream(), 'has_active_stream: silent /healthz on a running VM counts as active' );
	$az['health'] = true; $az['streams'] = 0;
	t_ok( false === R::has_active_stream(), 'has_active_stream: an answering relay with no stream is not active' );
	$az['streams'] = 1;
	t_ok( true === R::has_active_stream(), 'has_active_stream: a stream is active' );
	$az['streams'] = 0; $az['health'] = false; $GLOBALS['T_OPT'][ R::OPTION ] = [ 'power' => 'deallocated' ];
	t_ok( false === R::has_active_stream(), 'has_active_stream: a deallocated VM is not active' );
	$az['health'] = true;

	// FIX ROUND — lock(): a plain INSERT on the unique option_name, never add_option (which upserts in real WordPress)
	$fake = new class {
		public $options = 'wp_options'; public $rows = []; public $sql = []; public $add_calls = 0; public $supp = 0; public $race = null;
		public function suppress_errors( $v = true ) { $p = $this->supp; $this->supp = $v ? 1 : 0; return (bool) $p; }
		public function prepare( $q, ...$a ) { foreach ( $a as $v ) { $q = preg_replace( '/%s/', "'" . str_replace( "'", "''", (string) $v ) . "'", $q, 1 ); } return $q; }
		public function query( $q ) {
			$this->sql[] = $q;
			if ( preg_match( "/^INSERT INTO wp_options \\(option_name, option_value, autoload\\) VALUES \\('([^']*)', '([^']*)', 'no'\\)$/", $q, $m ) ) {
				if ( isset( $this->rows[ $m[1] ] ) ) { return false; } // duplicate key: the unique option_name
				$this->rows[ $m[1] ] = $m[2]; return 1;
			}
			if ( preg_match( "/^UPDATE wp_options SET option_value = '([^']*)' WHERE option_name = '([^']*)' AND option_value = '([^']*)'$/", $q, $m ) ) {
				if ( ( $this->rows[ $m[2] ] ?? null ) === $m[3] ) { $this->rows[ $m[2] ] = $m[1]; return 1; }
				return 0;
			}
			return false;
		}
		public function get_var( $q ) { preg_match( "/option_name = '([^']*)'/", $q, $m ); $v = $this->rows[ $m[1] ] ?? null; if ( $this->race ) { $f = $this->race; $this->race = null; $f( $this ); } return $v; }
	};
	$GLOBALS['wpdb'] = $fake;
	$GLOBALS['T_OPT'] = []; R::$now = $T; $now = $T;
	$lk = new ReflectionMethod( 'AQ\CastRelay', 'lock' ); $lk->setAccessible( true );
	$ul = new ReflectionMethod( 'AQ\CastRelay', 'unlock' ); $ul->setAccessible( true );
	$tokA = $lk->invoke( null, $T );
	t_ok( is_string( $tokA ) && ( $fake->rows[ R::LOCK ] ?? '' ) === $tokA && ! isset( $GLOBALS['T_OPT'][ R::LOCK ] ), 'lock: claimed by a plain INSERT into wp_options, not through add_option' );
	t_ok( null === $lk->invoke( null, $T + 1 ) && $fake->rows[ R::LOCK ] === $tokA, 'lock: a second claimant is refused and the first one\'s lock is untouched' );
	$fake->rows[ R::LOCK ] = ( $T - 181 ) . ':stale';
	$tokB = $lk->invoke( null, $T );
	t_ok( is_string( $tokB ) && $fake->rows[ R::LOCK ] === $tokB, 'lock: a lock 181 s old is taken over (compare-and-swap)' );
	$ul->invoke( null, 'not-my-token' );
	t_ok( ( $fake->rows[ R::LOCK ] ?? '' ) === $tokB, 'unlock: another run\'s token is never deleted' );
	$fake->race = function ( $f ) { $f->rows[ R::LOCK ] = 'someone-else'; }; // released and re-taken right after this caller read the stale value
	$fake->rows[ R::LOCK ] = ( $T - 400 ) . ':stale';
	t_ok( null === $lk->invoke( null, $T ) && 'someone-else' === $fake->rows[ R::LOCK ], 'lock: the compare-and-swap loses to a lock that changed in between' );
	$ul->invoke( null, $tokB );
	t_ok( 'someone-else' === $fake->rows[ R::LOCK ], 'unlock: only the owner\'s token is deleted' );
	unset( $GLOBALS['wpdb'] );
	$src = file_get_contents( dirname( __DIR__ ) . '/src/CastRelay.php' );
	$acq = substr( $src, strpos( $src, "private static function lock(" ), strpos( $src, "private static function swap_lock" ) - strpos( $src, "private static function lock(" ) );
	$ins = substr( $acq, strpos( $acq, "private static function insert_lock" ) );
	$ins = substr( $ins, 0, strpos( $ins, "no database handle" ) );
	t_ok( false === strpos( substr( $acq, 0, strpos( $acq, "private static function insert_lock" ) ), "add_option( self" ) && 1 === substr_count( $ins, "add_option(" ) && false !== strpos( $ins, "add_option( self::LOCK" ) && false !== strpos( $ins, "INSERT INTO {" ), "lock(): the acquire path claims with a plain INSERT; add_option only in the no-database fallback for the unit tests" );
	$GLOBALS['T_OPT'] = [];

	// Issue #186 — cold-boot encode self-test false failure: retry once on selftest failure, never on timeout/error
	$reset();
	$st_calls = 0;
	R::$ws = function ( $url, $origin, $hello, $timeout ) use ( &$st_calls, &$now ) {
		$base = [ 'ok' => true, 'err' => '', 'cert_to' => $now + 80 * 86400 ];
		if ( 'selftest' === $hello['t'] ) {
			$st_calls++;
			if ( 1 === $st_calls ) {
				return $base + [ 'msg' => [ 't' => 'selftest', 'ok' => false, 'frames' => 240, 'expected' => 240, 'seconds' => 8, 'encode_s' => 22.1, 'note' => 'the encode fell behind real time · encoder used 13% of 2 CPUs' ] ];
			}
			return $base + [ 'msg' => [ 't' => 'selftest', 'ok' => true, 'frames' => 240, 'expected' => 240, 'seconds' => 8, 'encode_s' => 9.1, 'note' => 'kept up in real time' ] ];
		}
		return $base + [ 'msg' => [ 't' => 'error', 'message' => 'This ticket names an ingest the relay does not forward to.' ] ];
	};
	// 5-minute Logic App cadence: start at T-35, running seen at T-30, first test at T-25 (boot_at + 300 s >= SETTLE_S)
	$step( $T - 35 * $M ); $az['power'] = 'running';
	t_ok( 'wait' === $step( $T - 30 * $M ), 'cold boot (5-min tick): first running tick waits' );
	t_ok( 'test' === $step( $T - 25 * $M ) && 2 === $st_calls && 'pass' === R::state()['test']['state'] && false !== strpos( R::state()['test']['checks'][3][2], '9.1s' ), 'cold boot: first encode fails (22.1 s), retry passes (9.1 s) → state is pass' );
	t_ok( 'ready' === R::badge()['state'] && ! in_array( 'restart', $az['calls'], true ) && 0 === count( \AQ\Mailer::$sent ), 'cold boot: transient encode failure triggers no restart and no alert email' );
	// Persistent selftest failure: retries once (2 attempts total), then fails
	$st_calls = 0;
	R::$ws = function ( $url, $origin, $hello, $timeout ) use ( &$st_calls, &$now ) {
		$base = [ 'ok' => true, 'err' => '', 'cert_to' => $now + 80 * 86400 ];
		if ( 'selftest' === $hello['t'] ) {
			$st_calls++;
			return $base + [ 'msg' => [ 't' => 'selftest', 'ok' => false, 'frames' => 190, 'expected' => 240, 'seconds' => 8, 'encode_s' => 14.2, 'note' => 'the encode fell behind real time' ] ];
		}
		return $base + [ 'msg' => [ 't' => 'error', 'message' => 'This ticket names an ingest the relay does not forward to.' ] ];
	};
	$r = R::run_checks();
	t_ok( 'fail' === $r['state'] && 2 === $st_calls && ! $r['checks'][3][1], 'persistent encode failure: retries once (2 attempts) then fails' );
	// Timeout / no answer on selftest: does NOT retry (avoids doubling 50 s timeout)
	$st_calls = 0;
	R::$ws = function ( $url, $origin, $hello, $timeout ) use ( &$st_calls, &$now ) {
		$base = [ 'ok' => true, 'err' => '', 'cert_to' => $now + 80 * 86400 ];
		if ( 'selftest' === $hello['t'] ) {
			$st_calls++;
			return [ 'ok' => true, 'msg' => null, 'err' => 'no answer from the relay in 50 s', 'cert_to' => $now + 80 * 86400 ];
		}
		return $base + [ 'msg' => [ 't' => 'error', 'message' => 'This ticket names an ingest the relay does not forward to.' ] ];
	};
	$r = R::run_checks();
	t_ok( 'fail' === $r['state'] && 1 === $st_calls && false !== strpos( $r['checks'][3][2], 'no answer' ), 'selftest timeout: no retry (1 attempt) then fails' );
	R::$ws = $default_ws;

	// the checks themselves
	$relay['probe'] = 'xx'; $relay['cert_days'] = 3;
	$r = R::run_checks();
	t_ok( 'fail' === $r['state'] && ! $r['checks'][1][1] && false !== strpos( $r['checks'][1][2], '3 days' ), 'a certificate with 3 days left fails the TLS check' );
	t_ok( ! $r['checks'][2][1], 'a relay that does not answer "does not forward" fails the secret check' );
	R::$ws = function () use ( &$now ) { return [ 'ok' => true, 'err' => '', 'cert_to' => $now + 80 * 86400, 'msg' => [ 't' => 'error', 'message' => 'This ticket is not valid — press Go live again.' ] ]; };
	$r = R::run_checks();
	t_ok( false !== strpos( $r['checks'][2][2], 'differs' ), 'a relay with another secret: "CAST_LIVE_RELAY_SECRET differs"' );
	$az['health'] = false;
	$r = R::run_checks();
	t_ok( 'fail' === $r['state'] && 1 === count( $r['checks'] ), 'no answer from /healthz: fail fast' );
	$az['health'] = true; $az['streams'] = 1;
	t_ok( ! R::run_checks()['checks'][0][1], '/healthz with a stream already on is not "ready for a new one"' );
	$az['streams'] = 0;

	// cross-contract: CastRelay::run_checks() secret probe against updated server.mjs replies
	$captured = [];
	R::$now = time(); $now = R::$now;
	R::$ws = function ( $url, $origin, $hello, $timeout ) use ( &$captured, &$now ) {
		$captured[] = $hello;
		$base = [ 'ok' => true, 'err' => '', 'cert_to' => $now + 80 * 86400 ];
		if ( 'selftest' === ( $hello['t'] ?? '' ) ) {
			return $base + [ 'msg' => [ 't' => 'selftest', 'ok' => true, 'frames' => 240, 'expected' => 240, 'seconds' => 8, 'encode_s' => 8.1, 'note' => 'kept up in real time' ] ];
		}
		return $base + [ 'msg' => [ 't' => 'error', 'message' => 'This relay does not forward to that address.' ] ];
	};
	$r = R::run_checks();
	$p0 = $captured[0] ?? [];
	$ptk = \AQ\CastLive::open( (string) ( $p0['ticket'] ?? '' ), $GLOBALS['T_SECRETS']['CAST_LIVE_RELAY_SECRET'] );
	t_ok(
		'hello' === ( $p0['t'] ?? '' )
		&& 'check' === ( $p0['mime'] ?? '' )
		&& is_array( $ptk )
		&& 0 === ( $ptk['r'] ?? null )
		&& 'rtmps://relay-check.invalid/live2/probe' === ( $ptk['u'] ?? '' )
		&& ( $now + 300 ) === ( $ptk['e'] ?? 0 ),
		'probe contract: run_checks() sends {t:"hello",mime:"check"} with sealed {u:".invalid",r:0,e:now+300}'
	);
	t_ok( 'pass' === $r['state'] && true === $r['checks'][2][1], 'probe contract: updated server.mjs "This relay does not forward to that address." passes secret check' );
	R::$ws = function ( $url, $origin, $hello, $timeout ) use ( &$now ) {
		return [ 'ok' => true, 'err' => '', 'cert_to' => $now + 80 * 86400, 'msg' => [ 't' => 'error', 'message' => 'This ticket has expired — press Go live again.' ] ];
	};
	$rexp = R::run_checks();
	t_ok( false === $rexp['checks'][2][1] && false !== strpos( $rexp['checks'][2][2], 'expired' ) && false === strpos( $rexp['checks'][2][2], 'differs' ), 'probe contract: expired probe fails with expiry message rather than false secret mismatch' );
	$relay_dir = dirname( __DIR__, 4 ) . '/tools/artacast-live-relay';
	if ( is_dir( $relay_dir . '/node_modules/ws' ) && is_file( $relay_dir . '/server.mjs' ) ) {
		$probe_via_node = function ( array $hello, string $relay_secret ) use ( $relay_dir ) {
			$script = <<<'JS'
import { EventEmitter } from "node:events";
import { attachIngestConnection } from "./server.mjs";
const payload = JSON.parse(process.env.AQ_PROBE_HELLO);
const ws = new EventEmitter();
ws.OPEN = 1; ws.readyState = 1;
const sent = [];
ws.send = (d) => sent.push(JSON.parse(String(d)));
ws.close = () => { ws.readyState = 3; ws.emit("close"); };
let fetched = 0, spawned = 0;
attachIngestConnection(ws, { headers: {}, socket: { remoteAddress: "127.0.0.1" } }, {
  secret: process.env.AQ_PROBE_SECRET,
  targets: ["youtube.com"],
  sessions: new Map(),
  fetchIngestUrl: async () => { fetched++; throw new Error("unexpected fetch"); },
  spawn: () => { spawned++; throw new Error("unexpected spawn"); },
});
ws.emit("message", Buffer.from(JSON.stringify(payload)), false);
setImmediate(() => {
  process.stdout.write(JSON.stringify({ msg: sent[0] ?? null, fetched, spawned }));
});
JS;
			$desc = [ 0 => [ 'pipe', 'r' ], 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ];
			$env  = array_merge( $_ENV, getenv(), [
				'AQ_PROBE_HELLO'  => wp_json_encode( $hello ),
				'AQ_PROBE_SECRET' => $relay_secret,
			] );
			$proc = @proc_open( [ 'node', '--input-type=module', '-e', $script ], $desc, $pipes, $relay_dir, $env );
			if ( ! is_resource( $proc ) ) { return null; }
			fclose( $pipes[0] );
			$out = stream_get_contents( $pipes[1] );
			fclose( $pipes[1] ); fclose( $pipes[2] );
			$rc = proc_close( $proc );
			return 0 === $rc ? json_decode( (string) $out, true ) : null;
		};
		$good_res = $probe_via_node( $p0, $GLOBALS['T_SECRETS']['CAST_LIVE_RELAY_SECRET'] );
		$bad_res  = $probe_via_node( $p0, $GLOBALS['T_SECRETS']['CAST_LIVE_RELAY_SECRET'] . 'x' );
		if ( is_array( $good_res ) && is_array( $bad_res ) ) {
			t_ok(
				'error' === ( $good_res['msg']['t'] ?? '' )
				&& false !== stripos( (string) ( $good_res['msg']['message'] ?? '' ), 'does not forward' )
				&& 0 === (int) $good_res['fetched']
				&& 0 === (int) $good_res['spawned'],
				'live server.mjs: matching secret probe returns "does not forward" with 0 ingest fetches and 0 ffmpeg spawns'
			);
			t_ok(
				'error' === ( $bad_res['msg']['t'] ?? '' )
				&& false !== stripos( (string) ( $bad_res['msg']['message'] ?? '' ), 'not valid' )
				&& 0 === (int) $bad_res['fetched']
				&& 0 === (int) $bad_res['spawned'],
				'live server.mjs: mismatched secret probe returns "not valid" with 0 ingest fetches and 0 ffmpeg spawns'
			);
		}
	}

	// the lock, the 45 s gap, unmanaged
	$GLOBALS['T_OPT'][ R::LOCK ] = $T;
	R::$now = $T + 30; $GLOBALS['T_OPT'][ R::OPTION ]['tick_at'] = 0;
	t_ok( R::tick() === 'busy', 'a tick in flight (the lock) makes a second one stand down' );
	R::$now = $T + 200;
	t_ok( R::tick() !== 'busy' && ! isset( $GLOBALS['T_OPT'][ R::LOCK ] ), 'a lock older than 2 minutes is a crashed tick: taken over, then released' );
	$GLOBALS['T_SECRETS']['CAST_RELAY_AZ_CLIENT_SECRET'] = '';
	$n = count( $az['calls'] );
	t_ok( R::tick() === 'unmanaged' && 'unmanaged' === R::badge()['state'] && count( $az['calls'] ) === $n, 'no service principal: the schedule is off and nothing is called' );
	$GLOBALS['T_SECRETS']['CAST_RELAY_AZ_CLIENT_SECRET'] = 'wrong';
	R::$now = $T + 400; R::reset_token();
	t_ok( R::tick() === 'azure_error' && false !== strpos( R::state()['azure_err'], 'service principal' ), 'a wrong client secret is reported, not acted on' );

	echo "\n" . ( $fails ? "✗ $fails FAILED, $passes passed" : "✓ ALL PASS — $passes relay-schedule checks" ) . "\n";
	@unlink( $GLOBALS['T_ERRFILE'] );
	exit( $fails ? 1 : 0 );
}
