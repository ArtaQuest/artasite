<?php
/**
 * Moves keep the ArtaCast 60-minute floor. Real Meetings.php, Cast.php, Booking.php and Data.php
 * over SQLite; mail and the relay tick are stubbed.
 *   · Meetings::update (host): an academic episode cannot move to < 60 min ahead; >= 60:00 can;
 *     saving its unchanged start still works; ordinary meetings are unaffected; couples-era ArtaCast rows are floored too;
 *   · Meetings::retime (guest proposal) refuses < 60 min for an academic episode;
 *   · Meetings::retime_respond refuses to accept a proposal now inside the floor, keeps it for a decline;
 *   · Cast::moved wakes the relay when a moved episode is inside T-35 + 5.
 *
 *   php wp-content/plugins/aquest/tools/test-cast-move.php     (exit 0 pass, 1 fail, 2 skip)
 */
namespace {
	if ( ! class_exists( 'PDO' ) || ! in_array( 'sqlite', \PDO::getAvailableDrivers(), true ) ) { echo "SKIP  pdo_sqlite is not installed (CI has it)\n"; exit( 2 ); }
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'ARRAY_A', 'ARRAY_A' );
	$GLOBALS['T_OPTS'] = [ 'aq_artacast_host' => 'host' ];
	function sanitize_title( $s ) { return strtolower( preg_replace( '/[^a-z0-9_-]+/i', '-', trim( (string) $s ) ) ); }
	function get_userdata( $id ) { $u = $GLOBALS['T_USERS'][ (int) $id ] ?? null; return $u ? (object) $u : false; }
	function get_user_by( $f, $v ) { foreach ( $GLOBALS['T_USERS'] as $u ) { if ( $u['user_nicename'] === $v ) { return (object) $u; } } return false; }
	function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['T_OPTS'] ) ? $GLOBALS['T_OPTS'][ $k ] : $d; }
	function update_option( $k, $v, $a = null ) { $GLOBALS['T_OPTS'][ $k ] = $v; return true; }
	function get_user_meta( $u, $k, $s = false ) { return ''; }
	function current_user_can( $c ) { return false; }
	function user_can( $u, $c ) { return false; }
	function home_url( $p = '' ) { return 'https://artaquest.com' . $p; }
	function wp_strip_all_tags( $s ) { return trim( strip_tags( (string) $s ) ); }
	function wp_date( $f, $ts = null, $tz = null ) { return gmdate( $f, $ts ?? time() ); }
	function remove_accents( $s ) { return $s; }
	function apply_filters( $t, $v ) { return $v; }
	class WP_REST_Response {
		public $data; public $status;
		public function __construct( $data = null, $status = 200 ) { $this->data = $data; $this->status = $status; }
		public function get_data() { return $this->data; }
	}
	final class WP_REST_Request { private $p = []; public function set_param( $k, $v ) { $this->p[ $k ] = $v; } public function get_param( $k ) { return $this->p[ $k ] ?? null; } }
	final class T_Wpdb {
		public $prefix = 'wp_'; public $insert_id = 0; private $pdo;
		public function __construct( $pdo ) { $this->pdo = $pdo; }
		public function prepare( $sql, ...$args ) {
			if ( count( $args ) === 1 && is_array( $args[0] ) ) { $args = $args[0]; }
			$i = 0; $pdo = $this->pdo;
			return preg_replace_callback( '/%[dsf]/', function ( $m ) use ( &$i, $args, $pdo ) { $v = $args[ $i++ ] ?? null; return $m[0] === '%d' ? (string) (int) $v : ( $m[0] === '%f' ? (string) (float) $v : $pdo->quote( (string) $v ) ); }, $sql );
		}
		public function query( $sql ) { $n = $this->pdo->exec( preg_replace( '/^\s*INSERT IGNORE/i', 'INSERT OR IGNORE', $sql ) ); return $n === false ? false : $n; }
		public function get_row( $sql, $o = null ) { $r = $this->pdo->query( $sql )->fetch( \PDO::FETCH_ASSOC ); return $r ?: null; }
		public function get_results( $sql, $o = null ) { return $this->pdo->query( $sql )->fetchAll( \PDO::FETCH_ASSOC ); }
		public function get_var( $sql ) { $r = $this->pdo->query( $sql )->fetch( \PDO::FETCH_NUM ); return $r ? $r[0] : null; }
		public function get_col( $sql ) { return $this->pdo->query( $sql )->fetchAll( \PDO::FETCH_COLUMN ); }
		public function insert( $t, $d ) {
			$st = $this->pdo->prepare( "INSERT INTO $t (" . implode( ',', array_keys( $d ) ) . ') VALUES (' . implode( ',', array_fill( 0, count( $d ), '?' ) ) . ')' );
			$ok = $st->execute( array_values( $d ) ); $this->insert_id = (int) $this->pdo->lastInsertId(); return $ok ? 1 : false;
		}
		public function update( $t, $d, $w ) {
			$set = implode( ',', array_map( fn( $k ) => "$k = ?", array_keys( $d ) ) );
			$wh  = implode( ' AND ', array_map( fn( $k ) => "$k = ?", array_keys( $w ) ) );
			$st  = $this->pdo->prepare( "UPDATE $t SET $set WHERE $wh" ); $st->execute( array_merge( array_values( $d ), array_values( $w ) ) );
			return $st->rowCount();
		}
		public function suppress_errors( $s = true ) { return false; }
	}
}

namespace AQ {
	final class Rest {
		public static $uid = 0;
		public static function uid() { return self::$uid; }
		public static function p( $req, $k, $d = null ) { $v = $req->get_param( $k ); return null === $v ? $d : $v; }
		public static function pint( $req, $k, $d = 0 ) { return (int) self::p( $req, $k, $d ); }
		public static function err( $code, $msg, $status = 400 ) { return new \WP_REST_Response( [ 'error' => $code, 'message' => $msg ], $status ); }
		public static function throttle( $b, $l = 30, $w = 60 ) { return false; }
	}
	final class Arta { public static function is_arta( $uid ) { return false; } }
	final class Economy { public static function acquire_lock( $n, $t = 30 ) { return true; } public static function release_lock( $n ) { return true; } }
	final class Mailer { public static function safe_var( $s, $n = 60 ) { return mb_substr( (string) $s, 0, $n ); } }
	final class Notify {
		public static function push( ...$a ) {}
		public static function mail( ...$a ) {}
		public static function push_mail( ...$a ) {}
	}
	final class Verify { public static function avatar_url( $u, $s = 96 ) { return ''; } }
	final class Chat { public static function blocks( $a, $b ) { return false; } }
	/** Stand-in for ArtaMeet: writes the meeting row and seats the caller and the guests. */
	final class StubMeetings {
		const TITLE_MAX = 60; const AGENDA_MAX = 500; const SEATS_MAX = 8;
		public static function when_line( $m, $x = true ) { return 'when'; }
		public static function create( $req ) {
			$start = (int) $req->get_param( 'start' );
			if ( $start < time() + 300 ) { return Rest::err( 'too_soon', 'Schedule a meeting at least five minutes out.', 400 ); }
			$id = Data::insert( 'aq_meets', [ 'host_id' => Rest::uid(), 'title' => (string) $req->get_param( 'title' ), 'start_ts' => $start, 'end_ts' => $start + 60 * (int) $req->get_param( 'minutes' ), 'tz' => (string) $req->get_param( 'tz' ), 'seats' => (int) $req->get_param( 'seats' ), 'status' => 'scheduled' ] );
			Data::insert( 'aq_meet_guests', [ 'meet_id' => $id, 'user_id' => Rest::uid() ] );
			foreach ( (array) $req->get_param( 'guests' ) as $g ) { Data::insert( 'aq_meet_guests', [ 'meet_id' => $id, 'user_id' => (int) $g ] ); }
			return [ 'meet' => [ 'id' => $id ] ];
		}
		public static function cancel( $req ) { Data::update( 'aq_meets', [ 'status' => 'cancelled' ], [ 'id' => (int) $req->get_param( 'id' ) ] ); return [ 'ok' => true ]; }
		public static function get( $req ) { return []; }
	}
	final class CastRelay {
		const LEAD_S = 2100;
		public static $ticks = [];
		public static function tick( $force = false ) { self::$ticks[] = $force; return 'ok'; }
	}
}

namespace {
	use AQ\Meetings; use AQ\Rest; use AQ\CastRelay;
	$pdo = new \PDO( 'sqlite::memory:' ); $pdo->setAttribute( \PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION );
	$GLOBALS['wpdb'] = new T_Wpdb( $pdo );
	$src = dirname( __DIR__ ) . '/src/';
	require $src . 'Data.php'; require $src . 'Booking.php'; require $src . 'Cast.php'; require $src . 'Meetings.php';
	$fails = 0; $passes = 0;
	function t_ok( $c, $l ) { global $fails, $passes; if ( $c ) { $passes++; echo "PASS  $l\n"; } else { $fails++; echo "FAIL  $l\n"; } }
	function t_err( $res ) { return $res instanceof \WP_REST_Response ? (string) ( $res->data['error'] ?? '' ) : ''; }
	$HOST = 7; $GUEST = 9;
	$GLOBALS['T_USERS'] = [ $HOST => [ 'ID' => $HOST, 'display_name' => 'Host', 'user_nicename' => 'host' ], $GUEST => [ 'ID' => $GUEST, 'display_name' => 'Guest', 'user_nicename' => 'guest' ] ];
	$cols = 'id INTEGER PRIMARY KEY AUTOINCREMENT, host_id INTEGER DEFAULT 0, title TEXT DEFAULT \'\', agenda TEXT DEFAULT \'\', start_ts INTEGER DEFAULT 0, end_ts INTEGER DEFAULT 0, tz TEXT DEFAULT \'Europe/Istanbul\', seats INTEGER DEFAULT 2, status TEXT DEFAULT \'scheduled\', context_type TEXT DEFAULT \'\', context_id INTEGER DEFAULT 0, ctx_key TEXT, sort_key TEXT DEFAULT \'\', seq INTEGER DEFAULT 0, retime_ts INTEGER DEFAULT 0, retime_by INTEGER DEFAULT 0, room_id INTEGER DEFAULT 0, opened_ts INTEGER DEFAULT 0, created INTEGER DEFAULT 0, updated INTEGER DEFAULT 0';
	$pdo->exec( "CREATE TABLE wp_aq_meets ($cols)" );
	$pdo->exec( 'CREATE TABLE wp_aq_meet_guests (id INTEGER PRIMARY KEY AUTOINCREMENT, meet_id INTEGER, user_id INTEGER, role TEXT DEFAULT \'guest\', rsvp TEXT DEFAULT \'yes\', invited_by INTEGER DEFAULT 0, invited INTEGER DEFAULT 0, rsvp_ts INTEGER DEFAULT 0)' );
	$pdo->exec( "CREATE TABLE wp_aq_cast_requests (id INTEGER PRIMARY KEY AUTOINCREMENT, meet_id INTEGER DEFAULT 0, status TEXT DEFAULT 'scheduled', format TEXT DEFAULT 'academic', start_ts INTEGER DEFAULT 0)" );
	$pdo->exec( 'CREATE TABLE wp_aq_chat_keys (user_id INTEGER, device_id TEXT)' );
	$req = function ( array $p ) { $r = new \WP_REST_Request(); foreach ( $p as $k => $v ) { $r->set_param( $k, $v ); } return $r; };
	$mk = function ( $cast ) use ( $pdo, $HOST, $GUEST ) {
		$st = time() + 3 * 86400;
		$pdo->exec( "INSERT INTO wp_aq_meets (host_id, title, start_ts, end_ts) VALUES ($HOST, 'M', $st, " . ( $st + 3600 ) . ')' );
		$id = (int) $pdo->lastInsertId();
		$pdo->exec( "INSERT INTO wp_aq_meet_guests (meet_id, user_id, role) VALUES ($id, $HOST, 'host'), ($id, $GUEST, 'guest')" );
		if ( $cast ) { $f = 'academic' === $cast ? 'academic' : ''; $pdo->exec( "INSERT INTO wp_aq_cast_requests (meet_id, format) VALUES ($id, '$f')" ); }
		return $id;
	};
	$start_of = fn( $id ) => (int) $pdo->query( "SELECT start_ts FROM wp_aq_meets WHERE id = $id" )->fetchColumn();

	// host update
	$id = $mk( 'academic' ); Rest::$uid = $HOST;
	$r = Meetings::update( $req( [ 'id' => $id, 'start' => time() + 3599 ] ) );
	t_ok( 'too_soon' === t_err( $r ) && $start_of( $id ) > time() + 86400, 'host cannot move an ArtaCast episode to 59:59 ahead (' . t_err( $r ) . ')' );
	$to = time() + 3600 + 5;
	$r = Meetings::update( $req( [ 'id' => $id, 'start' => $to ] ) );
	t_ok( is_array( $r ) && abs( $start_of( $id ) - $to ) <= 1, 'host can move it to 60:00+ ahead (' . t_err( $r ) . ')' );
	$r = Meetings::update( $req( [ 'id' => $id, 'start' => $start_of( $id ), 'title' => 'Renamed' ] ) );
	t_ok( is_array( $r ), 'saving an episode\'s unchanged start still works (rename) (' . t_err( $r ) . ')' );

	$id = $mk( false ); Rest::$uid = $HOST;
	$r = Meetings::update( $req( [ 'id' => $id, 'start' => time() + 1800 ] ) );
	t_ok( is_array( $r ), 'an ordinary meeting can still move to 30 min ahead (' . t_err( $r ) . ')' );
	$id = $mk( 'couples' ); Rest::$uid = $HOST;
	$r = Meetings::update( $req( [ 'id' => $id, 'start' => time() + 1800 ] ) );
	t_ok( 'too_soon' === t_err( $r ), 'a couples-era ArtaCast recording keeps the floor on a move too (' . t_err( $r ) . ')' );
	Rest::$uid = $GUEST;
	$r = Meetings::retime( $req( [ 'id' => $id, 'start' => time() + 2400 ] ) );
	t_ok( 'too_soon' === t_err( $r ), '…and a guest cannot propose 40 min ahead for it either (' . t_err( $r ) . ')' );
	Rest::$uid = $HOST;
	$r = Meetings::update( $req( [ 'id' => $id, 'start' => time() + 3600 + 5 ] ) );
	t_ok( is_array( $r ), '…while a move to 60:00+ ahead still works (' . t_err( $r ) . ')' );

	// guest proposal
	$id = $mk( 'academic' ); Rest::$uid = $GUEST;
	$r = Meetings::retime( $req( [ 'id' => $id, 'start' => time() + 2400 ] ) );
	t_ok( 'too_soon' === t_err( $r ), 'a guest cannot propose moving an ArtaCast episode to 40 min ahead (' . t_err( $r ) . ')' );
	$id2 = $mk( false );
	$r = Meetings::retime( $req( [ 'id' => $id2, 'start' => time() + 2400 ] ) );
	t_ok( is_array( $r ), 'a guest can propose 40 min ahead for an ordinary meeting (' . t_err( $r ) . ')' );

	// proposal that ages inside the floor before the host accepts
	$id = $mk( 'academic' ); Rest::$uid = $GUEST;
	$r = Meetings::retime( $req( [ 'id' => $id, 'start' => time() + 7200 ] ) );
	t_ok( is_array( $r ), 'a guest proposes 2 h ahead (' . t_err( $r ) . ')' );
	$pdo->exec( 'UPDATE wp_aq_meets SET retime_ts = ' . ( time() + 1500 ) . " WHERE id = $id" );
	Rest::$uid = $HOST;
	$r = Meetings::retime_respond( $req( [ 'id' => $id, 'accept' => 1 ] ) );
	t_ok( 'too_soon' === t_err( $r ) && $start_of( $id ) > time() + 86400, 'accepting a proposal that is now inside the floor is refused (' . t_err( $r ) . ')' );
	t_ok( (int) $pdo->query( "SELECT retime_ts FROM wp_aq_meets WHERE id = $id" )->fetchColumn() > 0, '…and the proposal stays for the host to decline' );
	$r = Meetings::retime_respond( $req( [ 'id' => $id, 'accept' => 0 ] ) );
	t_ok( is_array( $r ), 'the host can still decline it (' . t_err( $r ) . ')' );
	$pdo->exec( 'UPDATE wp_aq_meets SET retime_ts = ' . ( time() + 7200 ) . ", retime_by = $GUEST WHERE id = $id" );
	$r = Meetings::retime_respond( $req( [ 'id' => $id, 'accept' => 1 ] ) );
	t_ok( is_array( $r ) && abs( $start_of( $id ) - ( time() + 7200 ) ) <= 2, 'accepting a proposal outside the floor moves the episode (' . t_err( $r ) . ')' );

	// relay nudge after a move (Cast::moved): only relevant for an episode inside T-35+5, which the
	// floor prevents for new moves; exercised directly for an episode booked before the floor.
	$id = $mk( 'academic' ); $pdo->exec( 'UPDATE wp_aq_meets SET start_ts = ' . ( time() + 1500 ) . " WHERE id = $id" );
	CastRelay::$ticks = []; \AQ\Cast::moved( $id );
	t_ok( [ true ] === CastRelay::$ticks, 'a moved episode inside T-35 wakes the relay at once' );
	$id = $mk( 'academic' ); CastRelay::$ticks = []; \AQ\Cast::moved( $id );
	t_ok( [] === CastRelay::$ticks, 'a moved episode days ahead does not' );

	echo "\n" . ( $fails ? "✗ $fails FAILED" : '✓ ALL PASS' ) . "  $passes/" . ( $passes + $fails ) . " assertions\n";
	exit( $fails ? 1 : 0 );
}
