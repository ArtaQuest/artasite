<?php
/**
 * Standalone regression tests for video conferencing backend optimizations (#584):
 *   1. Rooms::get() / payload() reuses $members in call_roster() (no duplicate aq_room_members query).
 *   2. Rooms::call() reuses $members and $roster (50% fewer queries & transient reads per heartbeat).
 *   3. Rooms::leave() cleans up aq_room_in_* and aq_room_seen_* transients immediately.
 *   4. Rooms::ice() enforces rate limiting (429) and negative-caches Cloudflare TURN failures (aq_turn_cf_fail).
 *   5. Meetings::lobby() and Meetings::seat() avoid N+1 room_epoch / room_member_ids / guests_of queries.
 *   6. Meetings::uninvite() clears aq_room_in_* and aq_room_seen_* transients when unseating from a room.
 *
 *   php wp-content/plugins/aquest/tools/test-vc-backend-584.php  (exit 0 pass, 1 fail, 2 skip)
 */
namespace {
	if ( ! class_exists( 'PDO' ) || ! in_array( 'sqlite', \PDO::getAvailableDrivers(), true ) ) {
		echo "SKIP  pdo_sqlite is not installed (CI has it)\n";
		exit( 2 );
	}
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'ARRAY_A', 'ARRAY_A' );

	$GLOBALS['T_OPT']      = [ 'aq_rooms_table_version' => '4' ];
	$GLOBALS['T_TR']       = [];
	$GLOBALS['T_SECRETS']  = [];
	$GLOBALS['T_HTTP']     = null;
	$GLOBALS['T_THROTTLE'] = [];
	$GLOBALS['T_USERS']    = [
		11 => [ 'ID' => 11, 'display_name' => 'Alice', 'user_nicename' => 'alice' ],
		12 => [ 'ID' => 12, 'display_name' => 'Bob',   'user_nicename' => 'bob' ],
		13 => [ 'ID' => 13, 'display_name' => 'Cleo',  'user_nicename' => 'cleo' ],
		14 => [ 'ID' => 14, 'display_name' => 'Dan',   'user_nicename' => 'dan' ],
		15 => [ 'ID' => 15, 'display_name' => 'Eva',   'user_nicename' => 'eva' ],
	];

	function get_option( $k, $d = false ) { return $GLOBALS['T_OPT'][ $k ] ?? $d; }
	function update_option( $k, $v, $auto = null ) { $GLOBALS['T_OPT'][ $k ] = $v; return true; }
	function get_transient( $k ) { return array_key_exists( $k, $GLOBALS['T_TR'] ) ? $GLOBALS['T_TR'][ $k ] : false; }
	function set_transient( $k, $v, $t = 0 ) { $GLOBALS['T_TR'][ $k ] = $v; return true; }
	function delete_transient( $k ) { unset( $GLOBALS['T_TR'][ $k ] ); return true; }
	function get_userdata( $id ) { $u = $GLOBALS['T_USERS'][ (int) $id ] ?? null; return $u ? (object) $u : false; }
	function get_user_by( $field, $val ) {
		foreach ( $GLOBALS['T_USERS'] as $u ) {
			if ( $field === 'slug' && $u['user_nicename'] === $val ) { return (object) $u; }
		}
		return false;
	}
	function sanitize_title( $s ) { return strtolower( trim( (string) $s ) ); }
	function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
	function is_wp_error( $v ) { return is_array( $v ) && ! empty( $v['__wp_error'] ); }
	function home_url( $p = '' ) { return 'https://artaquest.test' . $p; }
	function wp_salt( $scheme = 'auth' ) { return 'test-salt-' . $scheme; }
	function get_user_meta( $uid, $key, $single = false ) { return $single ? '' : []; }
	function wp_remote_post( $url, $args = [] ) {
		if ( is_callable( $GLOBALS['T_HTTP'] ) ) {
			return ( $GLOBALS['T_HTTP'] )( $url, $args );
		}
		return [ '__wp_error' => true ];
	}
	function wp_remote_retrieve_body( $r ) { return is_array( $r ) ? (string) ( $r['body'] ?? '' ) : ''; }

	if ( ! class_exists( 'WP_REST_Request' ) ) {
		class WP_REST_Request {
			private $p = [];
			public function __construct( array $p = [] ) { $this->p = $p; }
			public function set_param( $k, $v ) { $this->p[ $k ] = $v; }
			public function get_param( $k ) { return array_key_exists( $k, $this->p ) ? $this->p[ $k ] : null; }
		}
	}
	if ( ! class_exists( 'WP_REST_Response' ) ) {
		class WP_REST_Response {
			private $d;
			private $s;
			public function __construct( $d = null, $s = 200 ) { $this->d = $d; $this->s = $s; }
			public function get_data() { return $this->d; }
			public function get_status() { return $this->s; }
		}
	}

	final class T_VC_Wpdb {
		public $prefix = 'wp_';
		public $insert_id = 0;
		public $rows_affected = 0;
		public $queries = [];
		private $pdo;
		public function __construct( $pdo ) { $this->pdo = $pdo; }
		public function reset_queries() { $this->queries = []; }
		public function count_matching( $substr ) {
			$n = 0;
			foreach ( $this->queries as $q ) {
				if ( strpos( $q, $substr ) !== false ) { $n++; }
			}
			return $n;
		}
		public function prepare( $sql, ...$args ) {
			if ( count( $args ) === 1 && is_array( $args[0] ) ) { $args = $args[0]; }
			$i = 0;
			$pdo = $this->pdo;
			return preg_replace_callback( '/%[ds]/', function ( $m ) use ( &$i, $args, $pdo ) {
				$v = $args[ $i++ ] ?? null;
				return $m[0] === '%d' ? (string) (int) $v : $pdo->quote( (string) $v );
			}, $sql );
		}
		public function query( $sql ) {
			$this->queries[] = $sql;
			$n = $this->pdo->exec( $sql );
			$this->rows_affected = $n === false ? 0 : (int) $n;
			return $n === false ? false : $n;
		}
		public function get_row( $sql, $o = null ) {
			$this->queries[] = $sql;
			$r = $this->pdo->query( $sql )->fetch( \PDO::FETCH_ASSOC );
			return $r ?: null;
		}
		public function get_results( $sql, $o = null ) {
			$this->queries[] = $sql;
			return $this->pdo->query( $sql )->fetchAll( \PDO::FETCH_ASSOC );
		}
		public function get_var( $sql ) {
			$this->queries[] = $sql;
			$r = $this->pdo->query( $sql )->fetch( \PDO::FETCH_NUM );
			return $r ? $r[0] : null;
		}
		public function get_col( $sql ) {
			$this->queries[] = $sql;
			return $this->pdo->query( $sql )->fetchAll( \PDO::FETCH_COLUMN );
		}
		public function suppress_errors( $s = true ) { return false; }
		private function q( $v ) { return null === $v ? 'NULL' : $this->pdo->quote( (string) $v ); }
		public function insert( $t, $d ) {
			$cols = implode( ',', array_map( fn( $c ) => '"' . $c . '"', array_keys( $d ) ) );
			$vals = implode( ',', array_map( fn( $v ) => $this->q( $v ), $d ) );
			$sql  = "INSERT INTO $t ($cols) VALUES ($vals)";
			$this->queries[] = $sql;
			try { $this->pdo->exec( $sql ); } catch ( \PDOException $e ) { return false; }
			$this->insert_id = (int) $this->pdo->lastInsertId();
			return 1;
		}
		private function where( $w ) {
			return implode( ' AND ', array_map( fn( $k, $v ) => '"' . $k . '" = ' . $this->q( $v ), array_keys( $w ), $w ) );
		}
		public function update( $t, $d, $w ) {
			$set = implode( ',', array_map( fn( $k, $v ) => '"' . $k . '" = ' . $this->q( $v ), array_keys( $d ), $d ) );
			$sql = "UPDATE $t SET $set WHERE " . $this->where( $w );
			$this->queries[] = $sql;
			return $this->pdo->exec( $sql );
		}
		public function delete( $t, $w ) {
			$sql = "DELETE FROM $t WHERE " . $this->where( $w );
			$this->queries[] = $sql;
			return $this->pdo->exec( $sql );
		}
	}
}

namespace AQ {
	final class Rest {
		public static $uid = 11;
		public static function uid() { return self::$uid; }
		public static function p( $req, $k, $d = '' ) { $v = $req->get_param( $k ); return $v === null ? $d : $v; }
		public static function pint( $req, $k, $d = 0 ) { return (int) self::p( $req, $k, $d ); }
		public static function err( $code, $msg, $status = 400 ) { return [ 'error' => $code, 'message' => $msg, 'status' => $status ]; }
		public static function throttle( $b, $l = 30, $w = 60 ) { return ! empty( $GLOBALS['T_THROTTLE'][ $b ] ); }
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
	use AQ\Meetings;
	use AQ\Rest;
	use AQ\Rooms;

	$pdo = new \PDO( 'sqlite::memory:' );
	$pdo->setAttribute( \PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION );
	$wpdb = new T_VC_Wpdb( $pdo );
	$GLOBALS['wpdb'] = $wpdb;

	$src = dirname( __DIR__ ) . '/src/';
	require_once $src . 'Data.php';
	require_once $src . 'Rooms.php';
	require_once $src . 'Meetings.php';

	$pdo->exec( 'CREATE TABLE wp_aq_rooms (id INTEGER PRIMARY KEY AUTOINCREMENT, owner_id INT DEFAULT 0, title TEXT DEFAULT "", personal INT DEFAULT 0, managed INT DEFAULT 0, key_epoch INT DEFAULT 1, last_id INT DEFAULT 0, last_at INT DEFAULT 0, created INT DEFAULT 0)' );
	$pdo->exec( 'CREATE TABLE wp_aq_room_members (id INTEGER PRIMARY KEY AUTOINCREMENT, room_id INT DEFAULT 0, user_id INT DEFAULT 0, role TEXT DEFAULT "member", last_read INT DEFAULT 0, muted INT DEFAULT 0, joined INT DEFAULT 0)' );
	$pdo->exec( 'CREATE TABLE wp_aq_room_msgs (id INTEGER PRIMARY KEY AUTOINCREMENT, room_id INT DEFAULT 0, sender_id INT DEFAULT 0, epoch INT DEFAULT 1, iv TEXT DEFAULT "", ct TEXT DEFAULT "", att TEXT DEFAULT "", body TEXT NULL, created INT DEFAULT 0)' );
	$pdo->exec( 'CREATE TABLE wp_aq_meets (id INTEGER PRIMARY KEY AUTOINCREMENT, host_id INT DEFAULT 0, title TEXT DEFAULT "", agenda TEXT DEFAULT "", start_ts INT DEFAULT 0, end_ts INT DEFAULT 0, tz TEXT DEFAULT "UTC", seats INT DEFAULT 5, status TEXT DEFAULT "live", room_id INT DEFAULT 0, opened_ts INT DEFAULT 0, seq INT DEFAULT 0, sort_key INT DEFAULT 0, context_type TEXT DEFAULT "", context_id INT DEFAULT 0, ctx_key TEXT DEFAULT "", retime_ts INT DEFAULT 0, retime_by INT DEFAULT 0, created INT DEFAULT 0, updated INT DEFAULT 0)' );
	$pdo->exec( 'CREATE TABLE wp_aq_meet_guests (id INTEGER PRIMARY KEY AUTOINCREMENT, meet_id INT DEFAULT 0, user_id INT DEFAULT 0, role TEXT DEFAULT "guest", rsvp TEXT DEFAULT "yes", seated INT DEFAULT 0, invited_by INT DEFAULT 0, invited INT DEFAULT 0, rsvp_ts INT DEFAULT 0)' );
	$pdo->exec( 'CREATE TABLE wp_aq_cast_requests (id INTEGER PRIMARY KEY AUTOINCREMENT, meet_id INT DEFAULT 0, status TEXT DEFAULT "", yt_state TEXT DEFAULT "")' );

	$now = time();
	$pdo->exec( "INSERT INTO wp_aq_rooms (id, owner_id, title, personal, managed, key_epoch, last_id, last_at, created) VALUES (7, 11, 'VC Room', 0, 0, 1, 0, $now, $now)" );
	foreach ( [ 11, 12, 13, 14, 15 ] as $u ) {
		$role = $u === 11 ? 'owner' : 'member';
		$pdo->exec( "INSERT INTO wp_aq_room_members (room_id, user_id, role, last_read, muted, joined) VALUES (7, $u, '$role', 0, 0, $now)" );
	}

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

	// 1. Rooms::get() queries aq_room_members once (payload passes $members into call_roster).
	Rest::$uid = 11;
	$wpdb->reset_queries();
	$res = Rooms::get( new WP_REST_Request( [ 'id' => 7 ] ) );
	$ok( isset( $res['room']['id'] ) && $res['room']['id'] === 7, 'Rooms::get returns room payload' );
	$member_reads = $wpdb->count_matching( 'SELECT user_id, role, muted, last_read FROM wp_aq_room_members' );
	$ok( $member_reads === 1, "Rooms::get queries members_of once (got $member_reads)" );

	// 2. Rooms::call() queries members_of once and returns updated in_call roster.
	$wpdb->reset_queries();
	$call_res = Rooms::call( new WP_REST_Request( [ 'id' => 7, 'action' => 'join' ] ) );
	$ok( ! empty( $call_res['ok'] ) && in_array( 11, $call_res['in_call'], true ), 'Rooms::call join adds caller to in_call' );
	$call_member_reads = $wpdb->count_matching( 'SELECT user_id, role, muted, last_read FROM wp_aq_room_members' );
	$ok( $call_member_reads === 1, "Rooms::call join queries members_of once (got $call_member_reads)" );

	// 3. Rooms::leave() removes aq_room_in_* and aq_room_seen_* transients immediately.
	set_transient( 'aq_room_in_7_12', [ 'at' => $now, 'bg' => 0, 'ttl' => 70 ], 70 );
	set_transient( 'aq_room_seen_7_12', 1, 25 );
	Rest::$uid = 12;
	$leave_res = Rooms::leave( new WP_REST_Request( [ 'id' => 7 ] ) );
	$ok( ! empty( $leave_res['ok'] ), 'Rooms::leave succeeds' );
	$ok( get_transient( 'aq_room_in_7_12' ) === false, 'Rooms::leave clears aq_room_in_* transient' );
	$ok( get_transient( 'aq_room_seen_7_12' ) === false, 'Rooms::leave clears aq_room_seen_* transient' );

	// 4. Rooms::ice() rate limiting and Cloudflare TURN negative-cache backoff.
	$GLOBALS['T_THROTTLE']['aq_room_ice'] = true;
	$rl = Rooms::ice();
	$ok( ( $rl['status'] ?? 0 ) === 429 && ( $rl['error'] ?? '' ) === 'rate_limited', 'Rooms::ice enforces aq_room_ice rate limit (429)' );
	$GLOBALS['T_THROTTLE']['aq_room_ice'] = false;

	$GLOBALS['T_SECRETS']['CALLS_TURN_KEY_ID']    = 'cf-key-id';
	$GLOBALS['T_SECRETS']['CALLS_TURN_KEY_TOKEN'] = 'cf-key-tok';
	$http_calls = 0;
	$GLOBALS['T_HTTP'] = function () use ( &$http_calls ) {
		$http_calls++;
		return [ '__wp_error' => true ];
	};
	$ice1 = Rooms::ice();
	$ice2 = Rooms::ice();
	$ok( $http_calls === 1, "Rooms::ice negative-caches Cloudflare TURN failure (HTTP calls: $http_calls)" );
	$ok( ! empty( $ice1['ok'] ) && $ice1['relay'] === false && count( $ice1['servers'] ) >= 2, 'Rooms::ice falls back to STUN on TURN outage' );
	$ok( ! empty( $ice2['ok'] ) && get_transient( 'aq_turn_cf_fail' ) === 1, 'Rooms::ice serves fast fallback during backoff window' );

	// 5. Meetings::lobby() avoids N+1 room_epoch / room_member_ids / guests_of queries on 5-guest meeting.
	$pdo->exec( "INSERT INTO wp_aq_rooms (id, owner_id, title, personal, managed, key_epoch, last_id, last_at, created) VALUES (9, 11, 'Meet Room', 0, 1, 1, 0, $now, $now)" );
	foreach ( [ 11, 12, 13 ] as $u ) {
		$role = $u === 11 ? 'owner' : 'member';
		$pdo->exec( "INSERT INTO wp_aq_room_members (room_id, user_id, role, last_read, muted, joined) VALUES (9, $u, '$role', 0, 0, $now)" );
	}
	$pdo->exec( "INSERT INTO wp_aq_meets (id, host_id, title, start_ts, end_ts, tz, seats, status, room_id, opened_ts, created, updated) VALUES (42, 11, 'Sync', " . ( $now - 60 ) . ', ' . ( $now + 3600 ) . ", 'UTC', 5, 'live', 9, $now, $now, $now)" );
	foreach ( [ 11, 12, 13, 14, 15 ] as $u ) {
		$role   = $u === 11 ? 'host' : 'guest';
		$seated = $u <= 13 ? $now : 0;
		$pdo->exec( "INSERT INTO wp_aq_meet_guests (meet_id, user_id, role, rsvp, seated, invited_by, invited, rsvp_ts) VALUES (42, $u, '$role', 'yes', $seated, 11, $now, $now)" );
	}

	Rest::$uid = 11;
	$wpdb->reset_queries();
	$lobby = Meetings::lobby( new WP_REST_Request( [ 'id' => 42 ] ) );
	$ok( $lobby['room_id'] === 9 && count( $lobby['holders'] ) === 3 && count( $lobby['unseated'] ) === 2, 'Meetings::lobby returns accurate holders and unseated counts' );
	$epoch_q   = $wpdb->count_matching( 'SELECT key_epoch FROM wp_aq_rooms' );
	$guests_q  = $wpdb->count_matching( 'FROM wp_aq_meet_guests WHERE meet_id = 42 ORDER BY id ASC' );
	$rmem_q    = $wpdb->count_matching( 'SELECT user_id FROM wp_aq_room_members WHERE room_id =' );
	$ok( $epoch_q === 1, "Meetings::lobby queries room_epoch once (got $epoch_q)" );
	$ok( $guests_q === 1, "Meetings::lobby queries guests_of once (got $guests_q)" );
	$ok( $rmem_q === 1, "Meetings::lobby queries room_member_ids once for 5 guests (got $rmem_q, was 11)" );

	// 6. Meetings::seat() avoids duplicate room_epoch / guests_of queries and updates guest_cards.
	$wpdb->reset_queries();
	$seat = Meetings::seat( new WP_REST_Request( [ 'id' => 42 ] ) );
	$ok( ! empty( $seat['ok'] ) && count( $seat['seated'] ) === 5, 'Meetings::seat seats all 5 guests' );
	$seat_epoch_q  = $wpdb->count_matching( 'SELECT key_epoch FROM wp_aq_rooms' );
	$seat_guests_q = $wpdb->count_matching( 'FROM wp_aq_meet_guests WHERE meet_id = 42 ORDER BY id ASC' );
	$ok( $seat_epoch_q === 1, "Meetings::seat queries room_epoch once (got $seat_epoch_q)" );
	$ok( $seat_guests_q === 1, "Meetings::seat queries guests_of once (got $seat_guests_q)" );

	// 7. Meetings::uninvite() clears aq_room_in_* and aq_room_seen_* transients when unseating.
	set_transient( 'aq_room_in_9_13', [ 'at' => $now, 'bg' => 0, 'ttl' => 70 ], 70 );
	set_transient( 'aq_room_seen_9_13', 1, 25 );
	$uninv = Meetings::uninvite( new WP_REST_Request( [ 'id' => 42, 'user' => '13' ] ) );
	$ok( ! empty( $uninv['ok'] ) && ! empty( $uninv['left_room'] ), 'Meetings::uninvite removes guest from bound room' );
	$ok( get_transient( 'aq_room_in_9_13' ) === false, 'Meetings::uninvite clears aq_room_in_* transient' );
	$ok( get_transient( 'aq_room_seen_9_13' ) === false, 'Meetings::uninvite clears aq_room_seen_* transient' );

	echo "\nResult: $passes passed, $fails failed\n";
	exit( $fails > 0 ? 1 : 0 );
}
