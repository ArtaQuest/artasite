<?php
/**
 * ArtaCast confirm gating & silent archive end-to-end test (ART-A1).
 *
 *   php wp-content/plugins/aquest/tools/test-cast-confirm.php   (exit 0 pass, 1 fail, 2 skip)
 */
namespace {
	if ( ! class_exists( 'PDO' ) || ! in_array( 'sqlite', \PDO::getAvailableDrivers(), true ) ) {
		echo "SKIP  pdo_sqlite is not installed (CI has it)\n";
		exit( 2 );
	}
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'ARRAY_A', 'ARRAY_A' );
	$GLOBALS['T_CAN_MANAGE'] = false;
	$GLOBALS['T_USERS'] = [
		10 => [ 'ID' => 10, 'user_nicename' => 'arash', 'display_name' => 'Arash', 'user_login' => 'arash' ],
		20 => [ 'ID' => 20, 'user_nicename' => 'guest1', 'display_name' => 'Ayse Yilmaz', 'user_login' => 'guest1' ],
		30 => [ 'ID' => 30, 'user_nicename' => 'other', 'display_name' => 'Other User', 'user_login' => 'other' ],
	];
	function current_user_can( $cap ) { return ! empty( $GLOBALS['T_CAN_MANAGE'] ); }
	function get_option( $k, $d = false ) { return $d; }
	function get_userdata( $id ) { $u = $GLOBALS['T_USERS'][ (int) $id ] ?? null; return $u ? (object) $u : false; }
	function get_user_by( $f, $v ) { foreach ( $GLOBALS['T_USERS'] as $u ) { if ( $u['user_nicename'] === $v || $u['user_login'] === $v ) { return (object) $u; } } return false; }
	function get_user_meta( $id, $k = '', $single = false ) { return $single ? '' : []; }
	function wp_strip_all_tags( $s ) { return strip_tags( (string) $s ); }
	function home_url( $p = '' ) { return 'https://artaquest.com' . $p; }
	function apply_filters( $tag, $val ) { return $val; }
	function sanitize_title( $s ) { return strtolower( preg_replace( '/[^a-z0-9_-]+/i', '-', trim( (string) $s ) ) ); }
	function sanitize_key( $k ) { return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', (string) $k ) ); }
	function user_can( $uid, $cap ) { return false; }
	function get_users( $args = [] ) { return []; }
	function esc_url_raw( $u ) { return (string) $u; }
	function wp_json_encode( $v ) { return json_encode( $v ); }
	function wp_date( $f, $ts = null ) { return gmdate( $f, null === $ts ? time() : (int) $ts ); }
	final class WP_REST_Request { private $p = []; public function set_param( $k, $v ) { $this->p[ $k ] = $v; } public function get_param( $k ) { return $this->p[ $k ] ?? null; } }
	final class T_Wpdb {
		public $prefix = 'wp_'; public $insert_id = 0; private $pdo;
		public function __construct( $pdo ) { $this->pdo = $pdo; }
		public function prepare( $sql, ...$args ) {
			if ( count( $args ) === 1 && is_array( $args[0] ) ) { $args = $args[0]; }
			$i = 0; $pdo = $this->pdo;
			return preg_replace_callback( '/%[ds]/', function ( $m ) use ( &$i, $args, $pdo ) { $v = $args[ $i++ ] ?? null; return $m[0] === '%d' ? (string) (int) $v : $pdo->quote( (string) $v ); }, $sql );
		}
		public function query( $sql ) { $n = $this->pdo->exec( $sql ); return $n === false ? false : $n; }
		public function get_row( $sql, $o = null ) { $r = $this->pdo->query( $sql )->fetch( \PDO::FETCH_ASSOC ); return $r ?: null; }
		public function get_results( $sql, $o = null ) { return $this->pdo->query( $sql )->fetchAll( \PDO::FETCH_ASSOC ); }
		public function get_var( $sql ) { $r = $this->pdo->query( $sql )->fetch( \PDO::FETCH_NUM ); return $r ? $r[0] : null; }
		public function suppress_errors( $s = true ) { return false; }
		public function update( $table, $data, $where ) {
			$sets = []; foreach ( $data as $k => $v ) { $sets[] = "$k = " . ( is_int( $v ) ? $v : $this->pdo->quote( (string) $v ) ); }
			$wh = []; foreach ( $where as $k => $v ) { $wh[] = "$k = " . ( is_int( $v ) ? $v : $this->pdo->quote( (string) $v ) ); }
			return $this->pdo->exec( "UPDATE $table SET " . implode( ', ', $sets ) . ' WHERE ' . implode( ' AND ', $wh ) );
		}
	}
}

namespace AQ {
	final class Rest {
		public static $uid = 0;
		public static function uid() { return self::$uid; }
		public static function p( $req, $k, $d = null ) { $v = $req->get_param( $k ); return null === $v ? $d : $v; }
		public static function pint( $req, $k, $d = 0 ) { return (int) self::p( $req, $k, $d ); }
		public static function err( $code, $msg, $status = 400 ) { return [ 'error' => $code, 'message' => $msg, 'status' => $status ]; }
		public static function throttle( $b, $l = 30, $w = 60 ) { return false; }
	}
	final class Mailer { public static function safe_var( $s, $max = 90 ) { return substr( (string) $s, 0, $max ); } }
	final class Notify {
		public static $mails = [];
		public static function push_mail( ...$args ) { self::$mails[] = $args; }
	}
	final class Meetings {
		public static $cancelled = [];
		public static function cancel_for( $mid, $reason, $silent = false ) { self::$cancelled[] = [ $mid, $reason, $silent ]; }
	}
	final class Media { public static function url( $k ) { return 'https://cdn.example/' . $k; } }
}

namespace {
	use AQ\Cast;
	use AQ\Meetings;
	use AQ\Notify;
	use AQ\Rest;

	$pdo = new \PDO( 'sqlite::memory:' );
	$pdo->setAttribute( \PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION );
	$GLOBALS['wpdb'] = new T_Wpdb( $pdo );
	$src = dirname( __DIR__ ) . '/src/';
	require $src . 'Data.php';
	require $src . 'Cast.php';

	$fails = 0; $passes = 0;
	function t_ok( $c, $l ) {
		global $fails, $passes;
		if ( $c ) { $passes++; echo "PASS  $l\n"; }
		else { $fails++; echo "FAIL  $l\n"; }
	}

	$complete_academic = [
		'id'           => 101,
		'format'       => 'academic',
		'a_name'       => 'Ayse Yilmaz',
		'a_photo'      => 'https://example.com/p.jpg',
		'g_university' => 'Bilkent University',
		'g_department' => 'Mathematics',
		'g_honor'      => 'high_honor',
		'g_topic'      => 'Topology and proofs',
		'story'        => 'Short bio text.',
		'confirmed_at' => 0,
	];

	$incomplete_academic = $complete_academic;
	$incomplete_academic['a_photo'] = '';

	$incomplete_academic_honor = $complete_academic;
	$incomplete_academic_honor['g_honor'] = '';

	$legacy_empty = [
		'id'      => 102,
		'format'  => '',
		'a_name'  => 'Arash Ashrafnejad',
		'a_photo' => 'https://example.com/a.jpg',
	];

	$legacy_couple = [
		'id'     => 103,
		'format' => 'couple',
		'a_name' => 'Legacy Guest',
	];

	// 1. confirm_guard rejects legacy rows with 409 legacy_format
	$g1 = Cast::confirm_guard( $legacy_empty );
	t_ok( is_array( $g1 ) && $g1[0] === 'legacy_format' && $g1[2] === 409, 'test_confirm_rejects_legacy_empty_format' );

	$g2 = Cast::confirm_guard( $legacy_couple );
	t_ok( is_array( $g2 ) && $g2[0] === 'legacy_format' && $g2[2] === 409, 'test_confirm_rejects_legacy_couple_format' );

	// 2. confirm_guard rejects incomplete academic rows with 409 incomplete
	$g3 = Cast::confirm_guard( $incomplete_academic );
	t_ok( is_array( $g3 ) && $g3[0] === 'incomplete' && $g3[2] === 409, 'test_confirm_rejects_incomplete_missing_photo' );

	$g4 = Cast::confirm_guard( $incomplete_academic_honor );
	t_ok( is_array( $g4 ) && $g4[0] === 'incomplete' && $g4[2] === 409, 'test_confirm_rejects_incomplete_missing_honor' );

	// 3. confirm_guard allows complete academic row
	$g5 = Cast::confirm_guard( $complete_academic );
	t_ok( null === $g5, 'test_confirm_allows_complete_academic' );

	// 4. silent archive allowed ONLY for legacy rows with silent=1; ignored for academic rows
	t_ok( Cast::should_silent_archive( $legacy_empty, 1 ) === true, 'test_silent_archive_allowed_for_legacy_empty' );
	t_ok( Cast::should_silent_archive( $legacy_couple, 1 ) === true, 'test_silent_archive_allowed_for_legacy_couple' );
	t_ok( Cast::should_silent_archive( $legacy_empty, 0 ) === false, 'test_decline_without_silent_sends_mail_for_legacy' );
	t_ok( Cast::should_silent_archive( $complete_academic, 1 ) === false, 'test_silent_ignored_for_academic_row' );
	t_ok( Cast::should_silent_archive( $incomplete_academic, 1 ) === false, 'test_silent_ignored_for_incomplete_academic_row' );
	t_ok( Cast::should_silent_archive( $complete_academic, 0 ) === false, 'test_decline_allowed_for_academic_row' );

	// 5. End-to-end Cast::confirm() over SQLite
	$pdo->exec( 'CREATE TABLE wp_aq_cast_requests (
		id INTEGER PRIMARY KEY, status TEXT DEFAULT "draft", format TEXT DEFAULT "",
		host_id INTEGER DEFAULT 0, requester_id INTEGER DEFAULT 20, partner_id INTEGER DEFAULT 0,
		a_name TEXT DEFAULT "", a_subtitle TEXT DEFAULT "", a_born TEXT DEFAULT "", a_place TEXT DEFAULT "", a_photo TEXT DEFAULT "", a_rows TEXT DEFAULT "[]",
		b_name TEXT DEFAULT "", b_subtitle TEXT DEFAULT "", b_born TEXT DEFAULT "", b_place TEXT DEFAULT "", b_photo TEXT DEFAULT "", b_rows TEXT DEFAULT "[]", b_email TEXT DEFAULT "",
		married_y INTEGER DEFAULT 0, story TEXT DEFAULT "",
		g_university TEXT DEFAULT "", g_department TEXT DEFAULT "", g_honor TEXT DEFAULT "", g_level TEXT DEFAULT "", g_topic TEXT DEFAULT "",
		invite_token TEXT DEFAULT "", invite_exp INTEGER DEFAULT 0, invite_sent INTEGER DEFAULT 0, invite_accepted INTEGER DEFAULT 0,
		meet_id INTEGER DEFAULT 0, confirmed_at INTEGER DEFAULT 0, recorded_at INTEGER DEFAULT 0, recorded_note TEXT DEFAULT "",
		pipe_state TEXT DEFAULT "", pipe_note TEXT DEFAULT "", pipe_started INTEGER DEFAULT 0, pipe_done INTEGER DEFAULT 0,
		final_files TEXT DEFAULT "[]", raw_media_id INTEGER DEFAULT 0, thumb_url TEXT DEFAULT "", pipe_kernel TEXT DEFAULT "", pipe_tries INTEGER DEFAULT 0,
		iso_files TEXT DEFAULT "[]", live_key TEXT DEFAULT "livekey1", created INTEGER DEFAULT 1, updated INTEGER DEFAULT 1
	)' );
	$pdo->exec( 'CREATE TABLE wp_aq_meets (id INTEGER PRIMARY KEY, start_ts INTEGER, end_ts INTEGER, tz TEXT, status TEXT)' );

	$ins = $pdo->prepare( 'INSERT INTO wp_aq_cast_requests (id, status, format, host_id, requester_id, a_name, a_photo, g_university, g_department, g_honor, g_topic, story, meet_id, confirmed_at) VALUES (?, "draft", ?, 10, 20, ?, ?, ?, ?, ?, ?, ?, ?, ?)' );
	$ins->execute( [ 201, 'academic', 'Ayse Yilmaz', '', 'Bilkent University', 'Math', 'high_honor', 'Proofs', 'Bio', 0, 0 ] );
	$ins->execute( [ 202, '', 'Legacy Couple', 'p.jpg', '', '', '', '', '', 77, 0 ] );
	$ins->execute( [ 203, '', 'Already Confirmed Legacy', 'p.jpg', '', '', '', '', '', 0, 1700000000 ] );
	$ins->execute( [ 204, 'academic', 'Complete Guest', 'p.jpg', 'Bilkent University', 'CS', 'honor', 'Systems', 'Bio', 0, 0 ] );
	$ins->execute( [ 205, 'academic', 'Decline Academic', 'p.jpg', 'Bilkent University', 'CS', 'honor', 'Systems', 'Bio', 88, 0 ] );

	$mkReq = function ( $params ) {
		$r = new WP_REST_Request();
		foreach ( $params as $k => $v ) { $r->set_param( $k, $v ); }
		return $r;
	};

	// Non-host forbidden (403)
	Rest::$uid = 30;
	$r_forb = Cast::confirm( $mkReq( [ 'id' => 204, 'ok' => 1 ] ) );
	t_ok( ( $r_forb['error'] ?? '' ) === 'forbidden' && ( $r_forb['status'] ?? 0 ) === 403, 'e2e_non_host_403' );

	// Host acts
	Rest::$uid = 10;

	// Incomplete academic row -> 409 incomplete, row unchanged, no mail
	Notify::$mails = [];
	$r_inc = Cast::confirm( $mkReq( [ 'id' => 201, 'ok' => 1 ] ) );
	$row201 = Cast::row( 201 );
	t_ok( ( $r_inc['error'] ?? '' ) === 'incomplete' && ( $r_inc['status'] ?? 0 ) === 409 && (int) $row201['confirmed_at'] === 0 && count( Notify::$mails ) === 0, 'e2e_confirm_rejects_incomplete_409' );

	// Legacy row -> 409 legacy_format, row unchanged, no mail
	Notify::$mails = [];
	$r_leg = Cast::confirm( $mkReq( [ 'id' => 202, 'ok' => 1 ] ) );
	$row202 = Cast::row( 202 );
	t_ok( ( $r_leg['error'] ?? '' ) === 'legacy_format' && ( $r_leg['status'] ?? 0 ) === 409 && (int) $row202['confirmed_at'] === 0 && count( Notify::$mails ) === 0, 'e2e_confirm_rejects_legacy_409' );

	// Already-confirmed legacy row -> idempotent already:true BEFORE guard
	$r_alr = Cast::confirm( $mkReq( [ 'id' => 203, 'ok' => 1 ] ) );
	t_ok( ! empty( $r_alr['ok'] ) && ! empty( $r_alr['already'] ), 'e2e_already_confirmed_idempotent_before_guard' );

	// Complete academic row -> confirms and mails guest
	Notify::$mails = [];
	$r_ok = Cast::confirm( $mkReq( [ 'id' => 204, 'ok' => 1 ] ) );
	$row204 = Cast::row( 204 );
	t_ok( ! empty( $r_ok['ok'] ) && (int) $row204['confirmed_at'] > 0 && count( Notify::$mails ) === 1, 'e2e_confirm_complete_academic_ok' );

	// Silent archive on legacy row -> cancels meeting 77, closes row, sends NO mail
	Notify::$mails = [];
	Meetings::$cancelled = [];
	$r_arch = Cast::confirm( $mkReq( [ 'id' => 202, 'ok' => 0, 'silent' => 1 ] ) );
	$row202_after = Cast::row( 202 );
	t_ok(
		! empty( $r_arch['ok'] ) && ! empty( $r_arch['declined'] ) && ! empty( $r_arch['archived'] )
		&& $row202_after['status'] === 'cancelled'
		&& count( Meetings::$cancelled ) === 1 && Meetings::$cancelled[0][0] === 77 && Meetings::$cancelled[0][2] === true
		&& count( Notify::$mails ) === 0,
		'e2e_silent_archive_legacy_cancels_meeting_and_suppresses_mail'
	);

	// Silent flag on academic row -> ignored (mail still sent, archived=false, meeting 88 cancelled)
	Notify::$mails = [];
	Meetings::$cancelled = [];
	$r_dec = Cast::confirm( $mkReq( [ 'id' => 205, 'ok' => 0, 'silent' => 1 ] ) );
	$row205_after = Cast::row( 205 );
	t_ok(
		! empty( $r_dec['ok'] ) && ! empty( $r_dec['declined'] ) && empty( $r_dec['archived'] )
		&& $row205_after['status'] === 'cancelled'
		&& count( Meetings::$cancelled ) === 1 && Meetings::$cancelled[0][0] === 88 && Meetings::$cancelled[0][2] === false
		&& count( Notify::$mails ) === 1,
		'e2e_silent_ignored_for_academic_decline_sends_mail'
	);

	echo "\nTotal: $passes passed, $fails failed\n";
	exit( $fails > 0 ? 1 : 0 );
}
