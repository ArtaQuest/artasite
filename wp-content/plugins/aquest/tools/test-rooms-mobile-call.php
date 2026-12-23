<?php
/**
 * Standalone unit tests for mobile call signalling, stale-caller cleanup,
 * compact room polls, and TURN TCP/TLS 443 fallback in AQ\Rooms (#282).
 *
 *   php wp-content/plugins/aquest/tools/test-rooms-mobile-call.php  (exit 0 pass, 1 fail, 2 skip)
 */
namespace {
	if ( ! class_exists( 'PDO' ) || ! in_array( 'sqlite', \PDO::getAvailableDrivers(), true ) ) {
		echo "SKIP  pdo_sqlite is not installed (CI has it)\n";
		exit( 2 );
	}
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'ARRAY_A', 'ARRAY_A' );

	$GLOBALS['T_OPT']     = [ 'aq_rooms_table_version' => '4' ];
	$GLOBALS['T_TR']      = [];
	$GLOBALS['T_SECRETS'] = [];
	$GLOBALS['T_HTTP']    = null;
	$GLOBALS['T_USERS']   = [
		11 => [ 'ID' => 11, 'display_name' => 'Alice', 'user_nicename' => 'alice' ],
		12 => [ 'ID' => 12, 'display_name' => 'Bob',   'user_nicename' => 'bob' ],
		13 => [ 'ID' => 13, 'display_name' => 'Cleo',  'user_nicename' => 'cleo' ],
		14 => [ 'ID' => 14, 'display_name' => 'Dan',   'user_nicename' => 'dan' ],
		15 => [ 'ID' => 15, 'display_name' => 'Eva',   'user_nicename' => 'eva' ],
		16 => [ 'ID' => 16, 'display_name' => 'Fay',   'user_nicename' => 'fay' ],
	];

	function get_option( $k, $d = false ) { return $GLOBALS['T_OPT'][ $k ] ?? $d; }
	function update_option( $k, $v, $auto = null ) { $GLOBALS['T_OPT'][ $k ] = $v; return true; }
	function get_transient( $k ) { return array_key_exists( $k, $GLOBALS['T_TR'] ) ? $GLOBALS['T_TR'][ $k ] : false; }
	function set_transient( $k, $v, $t = 0 ) { $GLOBALS['T_TR'][ $k ] = $v; return true; }
	function delete_transient( $k ) { unset( $GLOBALS['T_TR'][ $k ] ); return true; }
	function get_userdata( $id ) { $u = $GLOBALS['T_USERS'][ (int) $id ] ?? null; return $u ? (object) $u : false; }
	function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
	function is_wp_error( $v ) { return is_array( $v ) && ! empty( $v['__wp_error'] ); }
	function wp_remote_post( $url, $args = [] ) {
		if ( is_callable( $GLOBALS['T_HTTP'] ) ) {
			return ( $GLOBALS['T_HTTP'] )( $url, $args );
		}
		return [ '__wp_error' => true ];
	}
	function wp_remote_retrieve_body( $r ) { return is_array( $r ) ? (string) ( $r['body'] ?? '' ) : ''; }

	final class T_Rooms_Wpdb {
		public $prefix = 'wp_';
		public $insert_id = 0;
		private $pdo;
		public function __construct( $pdo ) { $this->pdo = $pdo; }
		public function prepare( $sql, ...$args ) {
			if ( count( $args ) === 1 && is_array( $args[0] ) ) { $args = $args[0]; }
			$i = 0;
			$pdo = $this->pdo;
			return preg_replace_callback( '/%[ds]/', function ( $m ) use ( &$i, $args, $pdo ) {
				$v = $args[ $i++ ] ?? null;
				return $m[0] === '%d' ? (string) (int) $v : $pdo->quote( (string) $v );
			}, $sql );
		}
		public function query( $sql ) { $n = $this->pdo->exec( $sql ); return $n === false ? false : $n; }
		public function get_row( $sql, $o = null ) { $r = $this->pdo->query( $sql )->fetch( \PDO::FETCH_ASSOC ); return $r ?: null; }
		public function get_results( $sql, $o = null ) { return $this->pdo->query( $sql )->fetchAll( \PDO::FETCH_ASSOC ); }
		public function get_var( $sql ) { $r = $this->pdo->query( $sql )->fetch( \PDO::FETCH_NUM ); return $r ? $r[0] : null; }
		public function get_col( $sql ) { return $this->pdo->query( $sql )->fetchAll( \PDO::FETCH_COLUMN ); }
		public function suppress_errors( $s = true ) { return false; }
		private function q( $v ) { return null === $v ? 'NULL' : $this->pdo->quote( (string) $v ); }
		public function insert( $t, $d ) {
			$cols = implode( ',', array_map( fn( $c ) => '"' . $c . '"', array_keys( $d ) ) );
			$vals = implode( ',', array_map( fn( $v ) => $this->q( $v ), $d ) );
			try { $this->pdo->exec( "INSERT INTO $t ($cols) VALUES ($vals)" ); } catch ( \PDOException $e ) { return false; }
			$this->insert_id = (int) $this->pdo->lastInsertId();
			return 1;
		}
		private function where( $w ) {
			return implode( ' AND ', array_map( fn( $k, $v ) => '"' . $k . '" = ' . $this->q( $v ), array_keys( $w ), $w ) );
		}
		public function update( $t, $d, $w ) {
			$set = implode( ',', array_map( fn( $k, $v ) => '"' . $k . '" = ' . $this->q( $v ), array_keys( $d ), $d ) );
			return $this->pdo->exec( "UPDATE $t SET $set WHERE " . $this->where( $w ) );
		}
		public function delete( $t, $w ) { return $this->pdo->exec( "DELETE FROM $t WHERE " . $this->where( $w ) ); }
	}

	final class T_Rooms_Req {
		private $p = [];
		public function __construct( array $p = [] ) { $this->p = $p; }
		public function get_param( $k ) { return array_key_exists( $k, $this->p ) ? $this->p[ $k ] : null; }
	}
}

namespace AQ {
	final class Rest {
		public static $uid = 11;
		public static function uid() { return self::$uid; }
		public static function p( $req, $k, $d = '' ) { $v = $req->get_param( $k ); return $v === null ? $d : $v; }
		public static function pint( $req, $k, $d = 0 ) { return (int) self::p( $req, $k, $d ); }
		public static function err( $code, $msg, $status = 400 ) { return [ 'error' => $code, 'message' => $msg, 'status' => $status ]; }
		public static function throttle( $b, $l = 30, $w = 60 ) { return false; }
	}
	final class Secrets {
		public static function get( $k ) { return $GLOBALS['T_SECRETS'][ $k ] ?? ''; }
	}
	final class Notify {
		public static $log = [];
		public static function push( ...$a ) { self::$log[] = $a; }
	}
	final class Verify {
		public static function avatar_url( $uid, $sz = 96 ) { return 'https://aq.test/avatar/' . (int) $uid . '.png'; }
	}
}

namespace {
	use AQ\Rest;
	use AQ\Rooms;

	$pdo = new \PDO( 'sqlite::memory:' );
	$pdo->setAttribute( \PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION );
	$GLOBALS['wpdb'] = new T_Rooms_Wpdb( $pdo );

	$src = dirname( __DIR__ ) . '/src/';
	require_once $src . 'Data.php';
	require_once $src . 'Rooms.php';

	$pdo->exec( 'CREATE TABLE wp_aq_rooms (id INTEGER PRIMARY KEY AUTOINCREMENT, owner_id INT DEFAULT 0, title TEXT DEFAULT "", personal INT DEFAULT 0, managed INT DEFAULT 0, key_epoch INT DEFAULT 1, last_id INT DEFAULT 0, last_at INT DEFAULT 0, created INT DEFAULT 0)' );
	$pdo->exec( 'CREATE TABLE wp_aq_room_members (id INTEGER PRIMARY KEY AUTOINCREMENT, room_id INT DEFAULT 0, user_id INT DEFAULT 0, role TEXT DEFAULT "member", last_read INT DEFAULT 0, muted INT DEFAULT 0, joined INT DEFAULT 0)' );
	$pdo->exec( 'CREATE TABLE wp_aq_room_msgs (id INTEGER PRIMARY KEY AUTOINCREMENT, room_id INT DEFAULT 0, sender_id INT DEFAULT 0, epoch INT DEFAULT 1, iv TEXT DEFAULT "", ct TEXT DEFAULT "", att TEXT DEFAULT "", body TEXT NULL, created INT DEFAULT 0)' );

	$pdo->exec( 'INSERT INTO wp_aq_rooms (id, owner_id, title, personal, managed, key_epoch, last_id, last_at, created) VALUES (7, 11, "Mobile Call Room", 0, 0, 1, 2, 1000, 900)' );
	foreach ( [ 11, 12, 13, 14, 15, 16 ] as $u ) {
		$role = $u === 11 ? 'owner' : 'member';
		$pdo->exec( "INSERT INTO wp_aq_room_members (room_id, user_id, role, last_read, muted, joined) VALUES (7, $u, '$role', 0, 0, 900)" );
	}
	$pdo->exec( "INSERT INTO wp_aq_room_msgs (id, room_id, sender_id, epoch, body, created) VALUES (1, 7, 11, 1, '{\"v\":2,\"t\":\"text\",\"body\":\"hi\"}', 950)" );
	$pdo->exec( "INSERT INTO wp_aq_room_msgs (id, room_id, sender_id, epoch, body, created) VALUES (2, 7, 12, 1, '{\"v\":2,\"t\":\"rtc\",\"kind\":\"offer\"}', 1000)" );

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

	// 1. ensure_turn_443: adds TCP/TLS 443 fallback for UDP TURN hosts, preserves STUN, deduplicates.
	$with443 = Rooms::ensure_turn_443( [
		'stun:stun.example.org:3478',
		'turn:relay.example.org:3478?transport=udp',
		'turn:relay.example.org:3478?transport=udp',
	] );
	$ok( in_array( 'stun:stun.example.org:3478', $with443, true ), 'ensure_turn_443 preserves STUN URL' );
	$ok( in_array( 'turns:relay.example.org:443?transport=tcp', $with443, true ), 'ensure_turn_443 appends turns:443?transport=tcp' );
	$ok( in_array( 'turn:relay.example.org:443?transport=tcp', $with443, true ), 'ensure_turn_443 appends turn:443?transport=tcp' );
	$ok( count( $with443 ) === 4, 'ensure_turn_443 deduplicates duplicate input URLs' );

	// Already has turns:443 — no extra 443 entries appended.
	$already443 = Rooms::ensure_turn_443( [ 'turn:cf.example.net:3478', 'turns:cf.example.net:443?transport=tcp' ] );
	$ok( count( $already443 ) === 2, 'ensure_turn_443 skips appending when host already has 443 TLS' );

	// STUN-only list stays untouched.
	$stunOnly = Rooms::ensure_turn_443( [ 'stun:stun.l.google.com:19302' ] );
	$ok( $stunOnly === [ 'stun:stun.l.google.com:19302' ], 'ensure_turn_443 leaves STUN-only lists untouched' );

	// 2. Rooms::ice() — unconfigured, static TURN, and Cloudflare TURN.
	$GLOBALS['T_SECRETS'] = [];
	$GLOBALS['T_TR']      = [];
	$iceNone = Rooms::ice();
	$ok( $iceNone['ok'] === true && $iceNone['relay'] === false && $iceNone['turn_443'] === false, 'ice() reports relay=false and turn_443=false without TURN' );

	$GLOBALS['T_SECRETS'] = [
		'CALLS_TURN_URLS'     => 'turn:static.example.org:3478?transport=udp',
		'CALLS_TURN_USER'     => 'u1',
		'CALLS_TURN_PASSWORD' => 'p1',
	];
	$iceStatic = Rooms::ice();
	$staticUrls = $iceStatic['servers'][2]['urls'] ?? [];
	$ok( $iceStatic['relay'] === true && $iceStatic['turn_443'] === true, 'ice() static TURN reports relay=true and turn_443=true' );
	$ok( in_array( 'turns:static.example.org:443?transport=tcp', $staticUrls, true ), 'ice() static TURN includes turns:443?transport=tcp' );

	$GLOBALS['T_SECRETS'] = [
		'CALLS_TURN_KEY_ID'    => 'cf-key',
		'CALLS_TURN_KEY_TOKEN' => 'cf-tok',
	];
	$GLOBALS['T_TR'] = [];
	$GLOBALS['T_HTTP'] = function () {
		return [
			'body' => json_encode( [
				'iceServers' => [
					'urls'       => [ 'turn:turn.cloudflare.com:3478?transport=udp' ],
					'username'   => 'cf-user',
					'credential' => 'cf-pass',
				],
			] ),
		];
	};
	$iceCf = Rooms::ice();
	$cfUrls = $iceCf['servers'][2]['urls'] ?? [];
	$ok( $iceCf['relay'] === true && $iceCf['turn_443'] === true, 'ice() Cloudflare TURN reports relay=true and turn_443=true' );
	$ok( in_array( 'turns:turn.cloudflare.com:443?transport=tcp', $cfUrls, true ), 'ice() Cloudflare TURN includes turns:443?transport=tcp' );
	$ok( in_array( 'turn:turn.cloudflare.com:443?transport=tcp', $cfUrls, true ), 'ice() Cloudflare TURN includes turn:443?transport=tcp' );

	// 3. Rooms::call() — active vs backgrounded mobile beacons, heartbeat no-renotify, leave.
	$GLOBALS['T_TR'] = [];
	\AQ\Notify::$log = [];
	Rest::$uid = 11;
	$joinActive = Rooms::call( new T_Rooms_Req( [ 'id' => 7, 'action' => 'join', 'bg' => 0 ] ) );
	$ok( ! empty( $joinActive['ok'] ) && $joinActive['heartbeat_s'] === Rooms::CALL_HEARTBEAT_S && $joinActive['timeout_s'] === Rooms::CALL_PRESENCE_S, 'call(join active) returns CALL_HEARTBEAT_S and CALL_PRESENCE_S' );
	$ok( $joinActive['in_call'] === [ 11 ], 'call(join active) adds caller to roster' );
	$notifyCountAfterJoin = count( \AQ\Notify::$log );
	$ok( $notifyCountAfterJoin > 0, 'call(join) notifies room members when starting a call' );

	// Heartbeat with bg=1 extends grace window to CALL_BG_GRACE_S and does NOT re-notify.
	Rest::$uid = 12;
	$joinBg = Rooms::call( new T_Rooms_Req( [ 'id' => 7, 'action' => 'heartbeat', 'bg' => 1 ] ) );
	$ok( ! empty( $joinBg['ok'] ) && $joinBg['heartbeat_s'] === Rooms::CALL_BG_HEARTBEAT_S && $joinBg['timeout_s'] === Rooms::CALL_BG_GRACE_S, 'call(heartbeat bg=1) returns CALL_BG_HEARTBEAT_S and CALL_BG_GRACE_S' );
	$ok( count( \AQ\Notify::$log ) === $notifyCountAfterJoin, 'call(heartbeat) does not spam call notifications' );

	// 4. Deterministic timeout and stale-member cleanup (no ghost participants after phone lock).
	$base = 2000000;
	$GLOBALS['T_TR'] = [
		'aq_room_in_7_11' => [ 'at' => $base, 'bg' => 0, 'ttl' => Rooms::CALL_PRESENCE_S ],   // expires at base+70
		'aq_room_in_7_12' => [ 'at' => $base, 'bg' => 1, 'ttl' => Rooms::CALL_BG_GRACE_S ],   // expires at base+90
		'aq_room_in_7_13' => 1,                                                                // legacy scalar beacon
	];

	// At base + 65: all 3 alive.
	$ok( Rooms::call_roster( 7, $base + 65 ) === [ 11, 12, 13 ], 'call_roster keeps active, backgrounded, and legacy callers within TTL' );

	// At base + 75: active caller 11 timed out; backgrounded caller 12 still inside 90s grace window.
	$pruned1 = Rooms::prune_stale_callers( 7, $base + 75 );
	$ok( $pruned1 === [ 11 ], 'prune_stale_callers deterministically evicts timed-out active caller (11)' );
	$ok( ! array_key_exists( 'aq_room_in_7_11', $GLOBALS['T_TR'] ), 'evicted caller transient is deleted' );
	$ok( Rooms::call_roster( 7, $base + 75 ) === [ 12, 13 ], 'backgrounded caller (12) survives past 70s inside 90s grace window' );

	// At base + 95: locked phone (12) exceeded 90s grace window and is evicted cleanly.
	$rosterAfterLock = Rooms::call_roster( 7, $base + 95 );
	$ok( $rosterAfterLock === [ 13 ], 'call_roster deterministically evicts locked-phone caller (12) after CALL_BG_GRACE_S' );
	$ok( ! array_key_exists( 'aq_room_in_7_12', $GLOBALS['T_TR'] ), 'locked-phone transient is deleted (no ghost participant)' );

	// Explicit leave clears beacon immediately.
	Rest::$uid = 13;
	$left = Rooms::call( new T_Rooms_Req( [ 'id' => 7, 'action' => 'leave' ] ) );
	$ok( ! empty( $left['ok'] ) && $left['in_call'] === [], 'call(leave) immediately removes caller from roster' );

	// 5. Compact mobile signalling poll (after > 0 + compact=1) omits heavy room member cards.
	$GLOBALS['T_TR'] = [ 'aq_room_in_7_11' => [ 'at' => time(), 'bg' => 0, 'ttl' => Rooms::CALL_PRESENCE_S ] ];
	Rest::$uid = 11;
	$compact = Rooms::messages( new T_Rooms_Req( [ 'id' => 7, 'after' => 1, 'compact' => 1 ] ) );
	$ok( ! isset( $compact['room'] ), 'messages(after>0, compact=1) omits heavy room member-card payload' );
	$ok( $compact['in_call'] === [ 11 ] && $compact['poll_s'] === Rooms::CALL_HEARTBEAT_S, 'messages(compact=1) returns live in_call roster and poll_s' );
	$ok( count( $compact['items'] ) === 1 && $compact['items'][0]['id'] === 2, 'messages(compact=1) returns incremental signalling items' );

	$full = Rooms::messages( new T_Rooms_Req( [ 'id' => 7, 'after' => 1 ] ) );
	$ok( isset( $full['room']['members'] ) && count( $full['room']['members'] ) === 6, 'messages() without compact=1 preserves full room payload' );

	$total = $passes + $fails;
	if ( $fails > 0 ) {
		echo "FAIL  $passes/$total passed ($fails failed)\n";
		exit( 1 );
	}
	echo "ALL PASS  $passes/$total assertions\n";
	exit( 0 );
}
