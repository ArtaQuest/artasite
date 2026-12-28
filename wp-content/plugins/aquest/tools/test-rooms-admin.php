<?php
/**
 * Standalone unit tests for admin read-only room viewing and member-only write guards
 * in AQ\Rooms (#358).
 *
 *   php wp-content/plugins/aquest/tools/test-rooms-admin.php  (exit 0 pass, 1 fail, 2 skip)
 */
namespace {
	if ( ! class_exists( 'PDO' ) || ! in_array( 'sqlite', \PDO::getAvailableDrivers(), true ) ) {
		echo "SKIP  pdo_sqlite is not installed (CI has it)\n";
		exit( 2 );
	}
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'ARRAY_A', 'ARRAY_A' );

	$GLOBALS['T_OPT']       = [ 'aq_rooms_table_version' => '4' ];
	$GLOBALS['T_TR']        = [];
	$GLOBALS['T_VIA_TOKEN'] = false;
	$GLOBALS['T_ADMINS']    = [ 1 => true ];
	$GLOBALS['T_USERS']     = [
		1  => [ 'ID' => 1,  'display_name' => 'ArtaCEO', 'user_nicename' => 'artaceo' ],
		11 => [ 'ID' => 11, 'display_name' => 'Alice',   'user_nicename' => 'alice' ],
		12 => [ 'ID' => 12, 'display_name' => 'Bob',     'user_nicename' => 'bob' ],
		20 => [ 'ID' => 20, 'display_name' => 'Stranger','user_nicename' => 'stranger' ],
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
	function sanitize_title( $s ) { return strtolower( preg_replace( '/[^a-zA-Z0-9_-]+/', '', (string) $s ) ); }
	function user_can( $uid, $cap ) { return $cap === 'manage_options' && ! empty( $GLOBALS['T_ADMINS'][ (int) $uid ] ); }
	function current_user_can( $cap ) { return user_can( \AQ\Rest::$uid, $cap ); }

	final class T_RoomsAdmin_Wpdb {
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

	final class T_RoomsAdmin_Req {
		private $p = [];
		public function __construct( array $p = [] ) { $this->p = $p; }
		public function get_param( $k ) { return array_key_exists( $k, $this->p ) ? $this->p[ $k ] : null; }
	}
}

namespace AQ {
	final class Rest {
		public static $uid = 0;
		public static function uid() { return self::$uid; }
		public static function p( $req, $k, $d = '' ) { $v = $req->get_param( $k ); return $v === null ? $d : $v; }
		public static function pint( $req, $k, $d = 0 ) { return (int) self::p( $req, $k, $d ); }
		public static function err( $code, $msg, $status = 400 ) { return [ 'error' => $code, 'message' => $msg, 'status' => $status ]; }
		public static function throttle( $b, $l = 30, $w = 60 ) { return false; }
	}
	final class Api {
		public static function via_token() { return ! empty( $GLOBALS['T_VIA_TOKEN'] ); }
	}
	final class Chat {
		public static function clean_payload( $raw ) { return [ (string) $raw, '', '' ]; }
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
	$GLOBALS['wpdb'] = new T_RoomsAdmin_Wpdb( $pdo );

	$src = dirname( __DIR__ ) . '/src/';
	require_once $src . 'Data.php';
	require_once $src . 'Rooms.php';

	$pdo->exec( 'CREATE TABLE wp_aq_rooms (id INTEGER PRIMARY KEY AUTOINCREMENT, owner_id INT DEFAULT 0, title TEXT DEFAULT "", personal INT DEFAULT 0, managed INT DEFAULT 0, key_epoch INT DEFAULT 1, last_id INT DEFAULT 0, last_at INT DEFAULT 0, created INT DEFAULT 0)' );
	$pdo->exec( 'CREATE TABLE wp_aq_room_members (id INTEGER PRIMARY KEY AUTOINCREMENT, room_id INT DEFAULT 0, user_id INT DEFAULT 0, role TEXT DEFAULT "member", last_read INT DEFAULT 0, muted INT DEFAULT 0, joined INT DEFAULT 0)' );
	$pdo->exec( 'CREATE TABLE wp_aq_room_msgs (id INTEGER PRIMARY KEY AUTOINCREMENT, room_id INT DEFAULT 0, sender_id INT DEFAULT 0, epoch INT DEFAULT 1, iv TEXT DEFAULT "", ct TEXT DEFAULT "", att TEXT DEFAULT "", body TEXT NULL, created INT DEFAULT 0)' );

	$pdo->exec( 'INSERT INTO wp_aq_rooms (id, owner_id, title, personal, managed, key_epoch, last_id, last_at, created) VALUES (7, 11, "Private Study Room", 0, 0, 1, 2, 1000, 900)' );
	$pdo->exec( 'INSERT INTO wp_aq_room_members (room_id, user_id, role, last_read, muted, joined) VALUES (7, 11, "owner", 1, 0, 900)' );
	$pdo->exec( 'INSERT INTO wp_aq_room_members (room_id, user_id, role, last_read, muted, joined) VALUES (7, 12, "member", 0, 0, 905)' );
	$pdo->exec( 'INSERT INTO wp_aq_room_msgs (id, room_id, sender_id, epoch, body, created) VALUES (1, 7, 11, 1, \'{"v":2,"t":"text","body":"hello"}\', 950)' );
	$pdo->exec( 'INSERT INTO wp_aq_room_msgs (id, room_id, sender_id, epoch, body, created) VALUES (2, 7, 12, 1, \'{"v":2,"t":"text","body":"world"}\', 1000)' );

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

	// 1. Unauthenticated callers get 401 on get and messages.
	Rest::$uid = 0;
	$r = Rooms::get( new T_RoomsAdmin_Req( [ 'id' => 7 ] ) );
	$ok( ( $r['status'] ?? 0 ) === 401, 'unauthenticated rooms/get returns 401' );
	$r = Rooms::messages( new T_RoomsAdmin_Req( [ 'id' => 7 ] ) );
	$ok( ( $r['status'] ?? 0 ) === 401, 'unauthenticated rooms/messages returns 401' );

	// 2. Non-member regular user gets 404 on get and messages.
	Rest::$uid = 20;
	$r = Rooms::get( new T_RoomsAdmin_Req( [ 'id' => 7 ] ) );
	$ok( ( $r['status'] ?? 0 ) === 404, 'non-member regular user gets 404 on rooms/get' );
	$r = Rooms::messages( new T_RoomsAdmin_Req( [ 'id' => 7 ] ) );
	$ok( ( $r['status'] ?? 0 ) === 404, 'non-member regular user gets 404 on rooms/messages' );

	// 3. Cookie-authenticated site admin can read room metadata and messages read-only.
	Rest::$uid = 1;
	$GLOBALS['T_VIA_TOKEN'] = false;
	$GLOBALS['T_TR'] = [];
	$g = Rooms::get( new T_RoomsAdmin_Req( [ 'id' => 7 ] ) );
	$ok( ( $g['room']['id'] ?? 0 ) === 7 && ( $g['room']['title'] ?? '' ) === 'Private Study Room', 'admin can read non-member room metadata via rooms/get' );
	$ok( ( $g['room']['is_member'] ?? true ) === false && ( $g['room']['read_only'] ?? false ) === true, 'admin rooms/get flags is_member=false and read_only=true' );
	$ok( ( $g['room']['unread'] ?? -1 ) === 0 && ( $g['room']['muted'] ?? true ) === false, 'admin rooms/get reports unread=0 and muted=false' );

	$m = Rooms::messages( new T_RoomsAdmin_Req( [ 'id' => 7 ] ) );
	$ok( count( $m['items'] ?? [] ) === 2, 'admin can read non-member room messages via rooms/messages' );
	$ok( ( $m['room']['is_member'] ?? true ) === false && ( $m['room']['read_only'] ?? false ) === true, 'admin rooms/messages flags read_only=true' );
	$ok( ! array_key_exists( 'aq_room_seen_7_1', $GLOBALS['T_TR'] ), 'admin read-only view does not set room presence transient' );
	$memberCount = (int) $pdo->query( 'SELECT COUNT(*) FROM wp_aq_room_members WHERE room_id = 7' )->fetchColumn();
	$ok( $memberCount === 2, 'admin read-only view does not add admin to aq_room_members' );

	// 4. Missing room still returns 404 even for admin.
	$nfGet = Rooms::get( new T_RoomsAdmin_Req( [ 'id' => 999 ] ) );
	$ok( ( $nfGet['status'] ?? 0 ) === 404, 'admin gets 404 on nonexistent room get' );
	$nfMsg = Rooms::messages( new T_RoomsAdmin_Req( [ 'id' => 999 ] ) );
	$ok( ( $nfMsg['status'] ?? 0 ) === 404, 'admin gets 404 on nonexistent room messages' );

	// 5. API token session for admin is denied (cookie auth only).
	$GLOBALS['T_VIA_TOKEN'] = true;
	$tokGet = Rooms::get( new T_RoomsAdmin_Req( [ 'id' => 7 ] ) );
	$ok( ( $tokGet['status'] ?? 0 ) === 404, 'token-authenticated admin is denied rooms/get' );
	$tokMsg = Rooms::messages( new T_RoomsAdmin_Req( [ 'id' => 7 ] ) );
	$ok( ( $tokMsg['status'] ?? 0 ) === 404, 'token-authenticated admin is denied rooms/messages' );

	// 6. Write/call/invite/leave/mute remain strictly member-only for non-member admin.
	$GLOBALS['T_VIA_TOKEN'] = false;
	$ok( ( Rooms::send( new T_RoomsAdmin_Req( [ 'id' => 7, 'body' => '{"v":2,"t":"text","body":"hi"}' ] ) )['status'] ?? 0 ) === 404, 'non-member admin cannot send to room' );
	$ok( ( Rooms::invite( new T_RoomsAdmin_Req( [ 'id' => 7, 'user' => 'stranger' ] ) )['status'] ?? 0 ) === 404, 'non-member admin cannot invite to room' );
	$ok( ( Rooms::leave( new T_RoomsAdmin_Req( [ 'id' => 7 ] ) )['status'] ?? 0 ) === 404, 'non-member admin cannot leave room' );
	$ok( ( Rooms::call( new T_RoomsAdmin_Req( [ 'id' => 7, 'action' => 'join' ] ) )['status'] ?? 0 ) === 404, 'non-member admin cannot join call in room' );
	$ok( ( Rooms::mute( new T_RoomsAdmin_Req( [ 'id' => 7, 'on' => 1 ] ) )['status'] ?? 0 ) === 404, 'non-member admin cannot mute room' );

	// 7. Actual room member retains full read/write flags and presence tracking.
	Rest::$uid = 11;
	$GLOBALS['T_TR'] = [];
	$memMsg = Rooms::messages( new T_RoomsAdmin_Req( [ 'id' => 7 ] ) );
	$ok( ( $memMsg['room']['is_member'] ?? false ) === true && ( $memMsg['room']['read_only'] ?? true ) === false, 'member rooms/messages flags is_member=true and read_only=false' );
	$ok( ! empty( $GLOBALS['T_TR']['aq_room_seen_7_11'] ), 'member rooms/messages sets room presence transient' );
	$lastRead = (int) $pdo->query( 'SELECT last_read FROM wp_aq_room_members WHERE room_id = 7 AND user_id = 11' )->fetchColumn();
	$ok( $lastRead === 2, 'member rooms/messages advances last_read watermark' );

	echo "\nTotal: $passes passed, $fails failed\n";
	exit( $fails > 0 ? 1 : 0 );
}
