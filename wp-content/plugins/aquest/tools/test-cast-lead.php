<?php
/**
 * The ArtaCast 60-minute booking floor (Booking::SHOW_MIN_LEAD_S). Real Cast.php, Booking.php and
 * Data.php over SQLite; Meetings::create, the lock, mail and the relay tick are stubbed.
 *   · notice_h 0: 59:59 ahead is refused by artacast/schedule (the ArtaCast message) and by take();
 *     60:00 ahead is booked;
 *   · book/slots for 'artacast' never lists a start inside the floor;
 *   · notice_h >= 1 still wins (a 2 h notice refuses 90 min ahead);
 *   · an ordinary ArtaMeet rule keeps the 5-minute floor (and its own notice);
 *   · a visitor's direct book/take on 'artacast' is still refused (show_only).
 *
 *   php wp-content/plugins/aquest/tools/test-cast-lead.php     (exit 0 pass, 1 fail, 2 skip)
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
	final class Meetings {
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
	use AQ\Booking;
	use AQ\Cast;
	use AQ\Rest;
	use AQ\CastRelay;
	$pdo = new \PDO( 'sqlite::memory:' );
	$pdo->setAttribute( \PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION );
	$GLOBALS['wpdb'] = new T_Wpdb( $pdo );
	$src = dirname( __DIR__ ) . '/src/';
	require $src . 'Data.php';
	require $src . 'Booking.php';
	require $src . 'Cast.php';

	$fails = 0; $passes = 0;
	function t_ok( $c, $l ) { global $fails, $passes; if ( $c ) { $passes++; echo "PASS  $l\n"; } else { $fails++; echo "FAIL  $l\n"; } }
	function t_err( $res ) { return $res instanceof \WP_REST_Response ? (string) ( $res->data['error'] ?? '' ) : ''; }
	function t_msg( $res ) { return $res instanceof \WP_REST_Response ? (string) ( $res->data['message'] ?? '' ) : ''; }

	$HOST = 7; $GUEST = 9; $OTHER = 11;
	$GLOBALS['T_USERS'] = [
		$HOST  => [ 'ID' => $HOST, 'display_name' => 'Host', 'user_nicename' => 'host' ],
		$GUEST => [ 'ID' => $GUEST, 'display_name' => 'Guest', 'user_nicename' => 'guest' ],
		$OTHER => [ 'ID' => $OTHER, 'display_name' => 'Other', 'user_nicename' => 'other' ],
	];
	$pdo->exec( "CREATE TABLE wp_aq_meet_rules (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, slug TEXT, title TEXT, blurb TEXT, minutes INTEGER DEFAULT 60, tz TEXT DEFAULT 'Europe/Istanbul', days TEXT DEFAULT '1111111', from_min INTEGER DEFAULT 0, to_min INTEGER DEFAULT 1440, buffer_min INTEGER DEFAULT 0, notice_h INTEGER DEFAULT 24, horizon_d INTEGER DEFAULT 60, seats INTEGER DEFAULT 2, active INTEGER DEFAULT 1, created INTEGER DEFAULT 0, updated INTEGER DEFAULT 0)" );
	$pdo->exec( "CREATE TABLE wp_aq_meets (id INTEGER PRIMARY KEY AUTOINCREMENT, host_id INTEGER DEFAULT 0, title TEXT DEFAULT '', agenda TEXT DEFAULT '', start_ts INTEGER DEFAULT 0, end_ts INTEGER DEFAULT 0, tz TEXT DEFAULT 'Europe/Istanbul', seats INTEGER DEFAULT 2, status TEXT DEFAULT 'scheduled', context_type TEXT DEFAULT '', context_id INTEGER DEFAULT 0, ctx_key TEXT UNIQUE, sort_key TEXT DEFAULT '', seq INTEGER DEFAULT 0, retime_ts INTEGER DEFAULT 0, retime_by INTEGER DEFAULT 0, room_id INTEGER DEFAULT 0, updated INTEGER DEFAULT 0)" );
	$pdo->exec( "CREATE TABLE wp_aq_meet_guests (meet_id INTEGER, user_id INTEGER, role TEXT DEFAULT 'guest', rsvp TEXT DEFAULT 'yes', invited_by INTEGER DEFAULT 0, invited INTEGER DEFAULT 0, rsvp_ts INTEGER DEFAULT 0)" );
	$cols = [];
	foreach ( [ 'requester_id', 'partner_id', 'host_id', 'confirmed_at', 'meet_id', 'start_ts', 'updated', 'invite_exp' ] as $c ) { $cols[] = "$c INTEGER DEFAULT 0"; }
	foreach ( [ 'b_email', 'married_y', 'invite_sent', 'invite_accepted', 'created', 'status', 'format', 'story', 'a_name', 'a_photo', 'g_university', 'g_department', 'g_honor', 'g_topic', 'live_key', 'yt_state', 'yt_note', 'b_name', 'b_photo', 'a_rows', 'b_rows', 'invite_token' ] as $c ) { $cols[] = "$c TEXT DEFAULT ''"; }
	$pdo->exec( 'CREATE TABLE wp_aq_cast_requests (id INTEGER PRIMARY KEY AUTOINCREMENT, ' . implode( ', ', $cols ) . ')' );
	// Whole waking day, every day: the grid is every hour, so a start on the hour is on the grid.
	$pdo->exec( "INSERT INTO wp_aq_meet_rules (user_id, slug, title, notice_h) VALUES ($HOST, 'artacast', 'ArtaCast interview', 0), ($HOST, 'meeting', 'Meeting', 0)" );
	$pdo->exec( "UPDATE wp_aq_meet_rules SET minutes = 15 WHERE slug = 'meeting'" );
	$req = function ( array $p ) { $r = new \WP_REST_Request(); foreach ( $p as $k => $v ) { $r->set_param( $k, $v ); } return $r; };
	$new_request = function ( $uid ) use ( $pdo, $HOST ) {
		$pdo->exec( "UPDATE wp_aq_cast_requests SET status = 'cancelled' WHERE requester_id = $uid" );
		$pdo->exec( "INSERT INTO wp_aq_cast_requests (requester_id, host_id, confirmed_at, status, format, story, a_name, a_photo, g_university, g_department, g_honor, g_topic) VALUES ($uid, $HOST, 1, 'confirmed', 'academic', 'bio', 'Guest', 'p.jpg', 'Bilkent University', 'CS', 'honor', 'topic')" );
	};
	$reset = function () use ( $pdo ) { $pdo->exec( 'DELETE FROM wp_aq_meets' ); $pdo->exec( 'DELETE FROM wp_aq_meet_guests' ); };

	t_ok( 3600 === Booking::SHOW_MIN_LEAD_S, 'the ArtaCast floor is 60 minutes' );
	t_ok( 300 === Booking::MIN_LEAD_S, 'the ordinary ArtaMeet floor is still 5 minutes' );

	// ── artacast/schedule, notice_h 0 ──
	Rest::$uid = $GUEST;
	$new_request( $GUEST );
	$res = Cast::schedule( $req( [ 'start' => time() + 3599 ] ) );
	t_ok( 'too_soon' === t_err( $res ), 'artacast/schedule refuses 59:59 ahead when notice_h is 0 (' . t_err( $res ) . ')' );
	t_ok( false !== strpos( t_msg( $res ), '60 minutes' ), '…with the ArtaCast 60-minute message: ' . t_msg( $res ) );
	t_ok( 0 === (int) $pdo->query( 'SELECT COUNT(*) FROM wp_aq_meets' )->fetchColumn(), '…and books nothing' );

	$new_request( $GUEST );
	$res = Cast::schedule( $req( [ 'start' => time() + 1800 ] ) );
	t_ok( 'too_soon' === t_err( $res ), 'artacast/schedule refuses 30 min ahead' );

	// 60:00 ahead, on the grid: the next top of the hour at least 60 min out.
	$slot60 = (int) ( ceil( ( time() + 3600 ) / 3600 ) * 3600 );
	$new_request( $GUEST );
	$res = Cast::schedule( $req( [ 'start' => $slot60 ] ) );
	t_ok( is_array( $res ) && ! empty( $res['ok'] ), 'artacast/schedule books a grid start at least 60:00 ahead (' . ( is_array( $res ) ? 'ok' : t_err( $res ) . ' ' . t_msg( $res ) ) . ')' );
	$reset();

	// The exact 60:00 boundary must be a SUCCESSFUL booking. An hourly grid almost never has a start
	// exactly 3600 s ahead, so for this check the rule's slots are every minute, and we wait for the
	// top of a minute: then now + 3600 is itself on the grid. The clock is read just before the call;
	// if the second rolls over mid-call the start is 59:59 and refused, so retry on the next minute.
	$pdo->exec( "UPDATE wp_aq_meet_rules SET minutes = 1 WHERE slug = 'artacast'" );
	$booked = false; $why = '';
	for ( $try = 0; $try < 3 && ! $booked; $try++ ) {
		while ( 0 !== (int) gmdate( 's' ) ) { usleep( 50000 ); }
		$reset();
		$new_request( $GUEST );
		$exact = time() + 3600;
		$res = Cast::schedule( $req( [ 'start' => $exact ] ) );
		$booked = is_array( $res ) && ! empty( $res['ok'] );
		$why = is_array( $res ) ? 'ok' : t_err( $res ) . ' ' . t_msg( $res );
		if ( $booked ) {
			$saved = (int) $pdo->query( 'SELECT start_ts FROM wp_aq_cast_requests WHERE requester_id = ' . $GUEST . " AND status = 'scheduled' ORDER BY id DESC LIMIT 1" )->fetchColumn();
			$booked = $saved === $exact;
		}
		if ( ! $booked ) { sleep( 1 ); }
	}
	t_ok( $booked, 'artacast/schedule BOOKS a start exactly 60:00 ahead, and stores that start (' . $why . ')' );
	$reset();
	$pdo->exec( "UPDATE wp_aq_meet_rules SET minutes = 60 WHERE slug = 'artacast'" );

	Booking::$show_take = true;
	$res = Booking::take( $req( [ 'user' => 'host', 'type' => 'artacast', 'start' => time() + 3600 + 1 ] ) );
	t_ok( 'too_soon' !== t_err( $res ), 'take() lets an ArtaCast start just past 60:00 through the lead check (' . ( t_err( $res ) ?: 'ok' ) . ')' );
	$res = Booking::take( $req( [ 'user' => 'host', 'type' => 'artacast', 'start' => time() + 3598 ] ) );
	t_ok( 'too_soon' === t_err( $res ) && false !== strpos( t_msg( $res ), '60 minutes' ), 'take() refuses an ArtaCast start inside 60:00 with the ArtaCast message' );
	Booking::$show_take = false;

	// ── book/slots ──
	$now = time();
	$s = Booking::slots( $req( [ 'user' => 'host', 'type' => 'artacast', 'from' => $now, 'to' => $now + 3 * 86400 ] ) );
	$inside = array_filter( $s['slots'], fn( $t ) => $t < $now + 3600 );
	t_ok( ! empty( $s['slots'] ) && ! $inside, 'book/slots (the show page picker) lists no ArtaCast start inside 60 min, notice_h 0' );
	$s2 = Booking::slots( $req( [ 'user' => 'host', 'type' => 'meeting', 'from' => $now, 'to' => $now + 3 * 86400 ] ) );
	$near = array_filter( $s2['slots'], fn( $t ) => $t < $now + 3600 && $t >= $now + 300 );
	t_ok( ! empty( $s2['slots'] ) && min( $s2['slots'] ) < $now + 3600 + 3600 && min( $s2['slots'] ) >= $now + 300, 'an ordinary rule still lists starts from 5 min ahead' );
	t_ok( min( $s2['slots'] ) <= $now + 3900, '…and its earliest start is under an hour away (the 5-min floor, not 60)' );

	// ordinary take: a grid start between 5 and 60 min ahead is accepted.
	$ord = null;
	foreach ( $s2['slots'] as $t ) { if ( $t < time() + 3600 ) { $ord = $t; break; } }
	if ( null !== $ord ) {
		Rest::$uid = $OTHER;
		$res = Booking::take( $req( [ 'user' => 'host', 'type' => 'meeting', 'start' => $ord ] ) );
		t_ok( is_array( $res ) && ! empty( $res['ok'] ), 'an ordinary ArtaMeet booking inside 60 min (but past 5) is accepted (' . ( is_array( $res ) ? 'ok' : t_err( $res ) ) . ')' );
	} else {
		t_ok( false, 'no ordinary grid start between 5 and 60 min ahead to test' );
	}
	$reset();

	// ── notice_h >= 1 still wins ──
	$pdo->exec( "UPDATE wp_aq_meet_rules SET notice_h = 2 WHERE slug = 'artacast'" );
	Rest::$uid = $GUEST;
	$new_request( $GUEST );
	$res = Cast::schedule( $req( [ 'start' => $slot60 ] ) );
	t_ok( 'too_soon' === t_err( $res ), 'notice_h 2 still refuses a start 60–120 min ahead (' . t_err( $res ) . ')' );
	$s = Booking::slots( $req( [ 'user' => 'host', 'type' => 'artacast', 'from' => time(), 'to' => time() + 86400 ] ) );
	t_ok( ! empty( $s['slots'] ) && min( $s['slots'] ) >= time() + 7200, 'notice_h 2 still hides ArtaCast starts inside 2 h from the picker' );
	$pdo->exec( "UPDATE wp_aq_meet_rules SET notice_h = 1 WHERE slug = 'artacast'" );
	$new_request( $GUEST );
	$res = Cast::schedule( $req( [ 'start' => time() + 3599 ] ) );
	t_ok( 'too_soon' === t_err( $res ), 'notice_h 1 refuses 59:59 ahead' );
	$pdo->exec( "UPDATE wp_aq_meet_rules SET notice_h = 0 WHERE slug = 'artacast'" );

	// ── direct book/take on artacast by a visitor ──
	Rest::$uid = $OTHER;
	$res = Booking::take( $req( [ 'user' => 'host', 'type' => 'artacast', 'start' => $slot60 ] ) );
	t_ok( 'show_only' === t_err( $res ), 'a visitor\'s direct book/take on artacast is still refused (show_only)' );

	echo "\n" . ( $fails ? "✗ $fails FAILED" : '✓ ALL PASS' ) . "  $passes/" . ( $passes + $fails ) . " assertions\n";
	exit( $fails ? 1 : 0 );
}
