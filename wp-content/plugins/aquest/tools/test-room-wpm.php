<?php
/**
 * Standalone unit tests for AQ\RoomWpm (ART-W1).
 *   php wp-content/plugins/aquest/tools/test-room-wpm.php  (exit 0 pass, 1 fail)
 */
namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	$GLOBALS['T_TRANSIENTS'] = [];
	$GLOBALS['T_UID']        = 10;
	$GLOBALS['T_MEMBERS']    = [ '7:10' => true, '7:11' => true ];
	$GLOBALS['T_RL']         = [];

	function get_transient( $k ) { return array_key_exists( $k, $GLOBALS['T_TRANSIENTS'] ) ? $GLOBALS['T_TRANSIENTS'][ $k ] : false; }
	function set_transient( $k, $v, $ttl = 0 ) { $GLOBALS['T_TRANSIENTS'][ $k ] = $v; return true; }
	function delete_transient( $k ) { unset( $GLOBALS['T_TRANSIENTS'][ $k ] ); return true; }

	class WP_REST_Response {
		public $data;
		public $status;
		public function __construct( $data, $status = 200 ) { $this->data = $data; $this->status = $status; }
	}
	class FakeReq {
		private $params;
		public function __construct( array $p ) { $this->params = $p; }
		public function get_param( $k ) { return array_key_exists( $k, $this->params ) ? $this->params[ $k ] : null; }
	}
}

namespace AQ {
	final class Rest {
		public static function uid() { return (int) $GLOBALS['T_UID']; }
		public static function err( $code, $msg, $status = 400, $extra = [] ) {
			return new \WP_REST_Response( array_merge( (array) $extra, [ 'error' => $code, 'message' => $msg ] ), $status );
		}
		public static function p( $req, $key, $default = '' ) { $v = $req->get_param( $key ); return $v === null ? $default : $v; }
		public static function pint( $req, $key, $default = 0 ) { $v = $req->get_param( $key ); return $v === null ? $default : (int) $v; }
		public static function throttle( $bucket, $limit = 30, $window = 60 ) {
			$GLOBALS['T_RL'][ $bucket ] = ( $GLOBALS['T_RL'][ $bucket ] ?? 0 ) + 1;
			return $GLOBALS['T_RL'][ $bucket ] > $limit;
		}
	}
	final class Rooms {
		public static function is_member( $rid, $uid ) { return ! empty( $GLOBALS['T_MEMBERS'][ $rid . ':' . $uid ] ); }
	}
	final class Economy {
		public static function acquire_lock( $k, $ttl = 5 ) { return true; }
		public static function release_lock( $k ) { return true; }
	}
}

namespace {
	require_once __DIR__ . '/../src/RoomWpm.php';

	$fails = 0;
	$ok = function ( $cond, $label ) use ( &$fails ) {
		echo ( $cond ? 'PASS' : 'FAIL' ) . '  ' . $label . "\n";
		if ( ! $cond ) { $fails++; }
	};

	$repo_root = dirname( __DIR__, 4 );

	// 1. Constants parity with shared/wpm-constants.json
	$canonical = json_decode( file_get_contents( $repo_root . '/shared/wpm-constants.json' ), true );
	$ok( \AQ\RoomWpm::CONSTANTS === $canonical, 'parity: RoomWpm::CONSTANTS equals shared/wpm-constants.json' );

	// 2. Golden vectors parity with shared/wpm-vectors.json
	$vectors = json_decode( file_get_contents( $repo_root . '/shared/wpm-vectors.json' ), true );
	foreach ( $vectors as $v ) {
		$st = [
			'started_at' => null, 'first_bucket' => null, 'samples' => [], 'buckets' => [],
			'last_seq' => [], 'relay_active_until' => 0, 'relay_snapshot' => null,
		];
		foreach ( $v['events'] as $ev ) {
			\AQ\RoomWpm::add_words_to_state( $st, $ev['words'], $ev['at'] );
		}
		$snap = \AQ\RoomWpm::compute_snapshot( $st, $v['now'] );
		$exp  = $v['expected'];
		$match = $snap['mean'] === $exp['mean']
			&& ( $snap['std'] === null ? $exp['std'] === null : ( is_numeric( $exp['std'] ) && (float) $snap['std'] === (float) $exp['std'] ) )
			&& $snap['meanZone'] === $exp['meanZone']
			&& $snap['stdZone'] === $exp['stdZone']
			&& $snap['bins'] === $exp['bins'];
		$ok( $match, 'vector[' . $v['name'] . ']' );
	}

	// 3. test_wpm_words_auth_and_dedup
	$now = 100000;
	\AQ\RoomWpm::$clock_ms = function () use ( &$now ) { return $now; };

	// Non-member -> 404
	$GLOBALS['T_UID'] = 999;
	$res = \AQ\RoomWpm::words( new FakeReq( [ 'id' => 7, 'seq' => 1, 'words' => 10 ] ) );
	$ok( $res instanceof WP_REST_Response && $res->status === 404, 'test_wpm_words_auth_and_dedup: non-member gets 404' );
	$res_snap = \AQ\RoomWpm::snapshot( new FakeReq( [ 'id' => 7 ] ) );
	$ok( $res_snap instanceof WP_REST_Response && $res_snap->status === 404, 'test_wpm_words_auth_and_dedup: non-member snapshot gets 404' );

	// Member accepted, duplicate/lower seq ignored
	$GLOBALS['T_UID'] = 10;
	$r1 = \AQ\RoomWpm::words( new FakeReq( [ 'id' => 7, 'seq' => 2, 'words' => 25 ] ) );
	$r2 = \AQ\RoomWpm::words( new FakeReq( [ 'id' => 7, 'seq' => 2, 'words' => 25 ] ) );
	$r3 = \AQ\RoomWpm::words( new FakeReq( [ 'id' => 7, 'seq' => 1, 'words' => 25 ] ) );
	$ok( ! empty( $r1['ok'] ) && ( $r2['ignored'] ?? '' ) === 'duplicate_seq' && ( $r3['ignored'] ?? '' ) === 'duplicate_seq', 'test_wpm_words_auth_and_dedup: duplicate and lower seq ignored' );
	// Tab reload with new session resets seq without dropping posts
	$s1 = \AQ\RoomWpm::words( new FakeReq( [ 'id' => 7, 'session' => 'tab-1', 'seq' => 5, 'words' => 10 ] ) );
	$s2 = \AQ\RoomWpm::words( new FakeReq( [ 'id' => 7, 'session' => 'tab-2', 'seq' => 1, 'words' => 10 ] ) );
	$s3 = \AQ\RoomWpm::words( new FakeReq( [ 'id' => 7, 'session' => 'tab-2', 'seq' => 1, 'words' => 10 ] ) );
	$ok( ! empty( $s1['ok'] ) && ! empty( $s2['ok'] ) && empty( $s2['ignored'] ) && ( $s3['ignored'] ?? '' ) === 'duplicate_seq', 'test_wpm_words_auth_and_dedup: tab reload with new session accepts seq=1' );
	// Non-scalar session (JSON array) rejected with 400 and no PHP warning
	$warnings = [];
	set_error_handler( function ( $errno, $errstr ) use ( &$warnings ) {
		$warnings[] = $errstr;
		return true;
	} );
	$bs = \AQ\RoomWpm::words( new FakeReq( [ 'id' => 7, 'session' => [ 'a' ], 'seq' => 1, 'words' => 10 ] ) );
	restore_error_handler();
	$ok( $bs instanceof WP_REST_Response && $bs->status === 400 && empty( $warnings ), 'test_wpm_words_auth_and_dedup: non-scalar session returns 400 with no PHP warning' );

	// Bad words rejected (negative, float, > 100, non-numeric)
	$bw1 = \AQ\RoomWpm::words( new FakeReq( [ 'id' => 7, 'seq' => 3, 'words' => -1 ] ) );
	$bw2 = \AQ\RoomWpm::words( new FakeReq( [ 'id' => 7, 'seq' => 4, 'words' => 101 ] ) );
	$bw3 = \AQ\RoomWpm::words( new FakeReq( [ 'id' => 7, 'seq' => 5, 'words' => 1.5 ] ) );
	$bw4 = \AQ\RoomWpm::words( new FakeReq( [ 'id' => 7, 'seq' => 6, 'words' => 'abc' ] ) );
	$ok(
		$bw1 instanceof WP_REST_Response && $bw1->status === 400
			&& $bw2 instanceof WP_REST_Response && $bw2->status === 400
			&& $bw3 instanceof WP_REST_Response && $bw3->status === 400
			&& $bw4 instanceof WP_REST_Response && $bw4->status === 400,
		'test_wpm_words_auth_and_dedup: invalid words rejected with 400'
	);

	// Hostile ts_ms (1970, far future, negative, NaN, absent) all land at server arrival time
	$GLOBALS['T_TRANSIENTS'] = [];
	$GLOBALS['T_RL']         = [];
	$now = 200000;
	$hostile = [ 0, 9999999999999, -5000, 'NaN', null ];
	$seq = 1;
	foreach ( $hostile as $ts ) {
		$p = [ 'id' => 7, 'seq' => $seq++, 'words' => 5 ];
		if ( $ts !== null ) { $p['ts_ms'] = $ts; }
		$r = \AQ\RoomWpm::words( new FakeReq( $p ) );
		$ok( ! empty( $r['ok'] ), 'hostile ts_ms ignored and stamped with server arrival' );
	}
	$snap_hostile = \AQ\RoomWpm::snapshot( new FakeReq( [ 'id' => 7 ] ) );
	// 25 words in 4000 ms floor -> 375 WPM
	$ok( $snap_hostile['mean'] === 375, 'hostile ts_ms all landed in arrival bucket (mean=375)' );

	// Rate limit > 60/min -> 429
	$GLOBALS['T_RL'] = [];
	$got_429 = false;
	for ( $i = 1; $i <= 61; $i++ ) {
		$r = \AQ\RoomWpm::words( new FakeReq( [ 'id' => 7, 'seq' => 100 + $i, 'words' => 0 ] ) );
		if ( $r instanceof WP_REST_Response && $r->status === 429 ) { $got_429 = true; }
	}
	$ok( $got_429, 'test_wpm_words_auth_and_dedup: 61st request in 60s returns 429' );

	// 4. test_wpm_words_ignored_when_relay_active
	$GLOBALS['T_TRANSIENTS'] = [];
	$GLOBALS['T_RL']         = [];
	$now = 300000;
	$push = \AQ\RoomWpm::push( new FakeReq( [ 'id' => 7, 'mean' => 150, 'std' => 17.8, 'bins' => [ 132, 168, 132, 168, 138, 162 ] ] ) );
	$ok( ! empty( $push['ok'] ) && $push['relay_active_until'] === 305000, 'test_wpm_words_ignored_when_relay_active: push sets relay_active_until = now + 5000' );
	$now = 302000;
	$ignored = \AQ\RoomWpm::words( new FakeReq( [ 'id' => 7, 'seq' => 1, 'words' => 20 ] ) );
	$ok( ( $ignored['ignored'] ?? '' ) === 'relay_active', 'test_wpm_words_ignored_when_relay_active: wpm-words no-ops while relay active' );
	$snap_relay = \AQ\RoomWpm::snapshot( new FakeReq( [ 'id' => 7 ] ) );
	$ok( $snap_relay['mean'] === 150 && $snap_relay['std'] === 17.8 && $snap_relay['relay'] === true, 'test_wpm_words_ignored_when_relay_active: GET wpm returns relay snapshot' );

	echo $fails ? "\nFAIL ($fails)\n" : "\nALL PASS\n";
	exit( $fails ? 1 : 0 );
}
