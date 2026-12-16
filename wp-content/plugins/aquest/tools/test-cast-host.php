<?php
/**
 * ArtaCast primary host lookup (by user id, handle fallback, operator/volunteer fallback),
 * Health::check_ops() site-health warning, and Cast::save() host resolution without 503 no_host.
 * Real Cast.php, Health.php and Data.php over SQLite.
 *
 *   php wp-content/plugins/aquest/tools/test-cast-host.php     (exit 0 pass, 1 fail, 2 skip)
 */
namespace {
	if ( ! class_exists( 'PDO' ) || ! in_array( 'sqlite', \PDO::getAvailableDrivers(), true ) ) { echo "SKIP  pdo_sqlite is not installed (CI has it)\n"; exit( 2 ); }
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'ARRAY_A', 'ARRAY_A' );
	define( 'HOUR_IN_SECONDS', 3600 );
	define( 'DAY_IN_SECONDS', 86400 );

	$GLOBALS['T_OPTS']      = [];
	$GLOBALS['T_USERS']     = [];
	$GLOBALS['T_ROLES']     = [];
	$GLOBALS['T_META']      = [];
	$GLOBALS['T_CAN']       = [];
	$GLOBALS['T_GET_USERS'] = null;

	function sanitize_title( $s ) { return strtolower( preg_replace( '/[^a-z0-9_-]+/i', '-', trim( (string) $s ) ) ); }
	function sanitize_key( $s ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $s ) ); }
	function get_userdata( $id ) { $u = $GLOBALS['T_USERS'][ (int) $id ] ?? null; return $u ? (object) $u : false; }
	function get_user_by( $f, $v ) {
		foreach ( $GLOBALS['T_USERS'] as $u ) {
			if ( 'slug' === $f && ( $u['user_nicename'] ?? '' ) === $v ) { return (object) $u; }
			if ( 'email' === $f && ( $u['user_email'] ?? '' ) === $v ) { return (object) $u; }
		}
		return false;
	}
	function get_users( $args = [] ) {
		if ( is_callable( $GLOBALS['T_GET_USERS'] ) ) { return ( $GLOBALS['T_GET_USERS'] )( $args ); }
		$out = [];
		$users = $GLOBALS['T_USERS'];
		ksort( $users );
		foreach ( $users as $id => $u ) {
			if ( ! empty( $args['role'] ) ) {
				if ( ! in_array( $args['role'], $GLOBALS['T_ROLES'][ $id ] ?? [], true ) ) { continue; }
			}
			if ( ! empty( $args['meta_key'] ) ) {
				$mv = $GLOBALS['T_META'][ $id ][ $args['meta_key'] ] ?? '';
				if ( array_key_exists( 'meta_value', $args ) && (string) $mv !== (string) $args['meta_value'] ) { continue; }
			}
			$out[] = (object) $u;
		}
		return $out;
	}
	function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['T_OPTS'] ) ? $GLOBALS['T_OPTS'][ $k ] : $d; }
	function update_option( $k, $v, $a = null ) { $GLOBALS['T_OPTS'][ $k ] = $v; return true; }
	function delete_option( $k ) { unset( $GLOBALS['T_OPTS'][ $k ] ); return true; }
	function get_user_meta( $u, $k, $s = false ) { return $GLOBALS['T_META'][ (int) $u ][ $k ] ?? ''; }
	function current_user_can( $c ) { return ! empty( $GLOBALS['T_CAN']['me'] ); }
	function user_can( $u, $c ) { return ! empty( $GLOBALS['T_CAN'][ (int) $u ] ); }
	function home_url( $p = '' ) { return 'https://artaquest.com' . $p; }
	function wp_strip_all_tags( $s ) { return trim( strip_tags( (string) $s ) ); }
	function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f | JSON_UNESCAPED_SLASHES ); }
	function esc_url_raw( $u ) { return (string) $u; }
	function wp_next_scheduled( $hook ) { return time() + 600; }
	function is_email( $e ) { return false !== filter_var( $e, FILTER_VALIDATE_EMAIL ) ? $e : false; }
	function remove_accents( $s ) { return $s; }
	function wp_date( $f, $ts = null, $tz = null ) { return gmdate( $f, $ts ?? time() ); }
	function apply_filters( $t, $v ) { return $v; }

	class WP_REST_Response {
		public $data; public $status;
		public function __construct( $data = null, $status = 200 ) { $this->data = $data; $this->status = $status; }
		public function get_data() { return $this->data; }
	}
	final class WP_REST_Request {
		private $p = [];
		public function set_param( $k, $v ) { $this->p[ $k ] = $v; }
		public function get_param( $k ) { return $this->p[ $k ] ?? null; }
	}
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
	final class Notify {
		public static function push( ...$a ) {}
		public static function mail( ...$a ) {}
		public static function push_mail( ...$a ) {}
	}
	final class Verify { public static function avatar_url( $u, $s = 96 ) { return ''; } }
	final class Mailer { public static function safe_var( $s, $n = 60 ) { return mb_substr( (string) $s, 0, $n ); } }
	final class Cron { const STATS_OPT = 'aq_cron_stats'; }
	final class SecretRegistry { const KEYS = []; public static function spec( $n ) { return [ 'days' => 0, 'need' => 'optional', 'alt' => '' ]; } }
	final class Secrets { public static function has( $k ) { return false; } }
	final class Booking {
		public static $open_rules = [];
		public static function show_rule( $uid, $slug ) {
			return in_array( (int) $uid, self::$open_rules, true ) ? [ 'tz' => 'Europe/Istanbul' ] : null;
		}
	}
}

namespace {
	use AQ\Booking;
	use AQ\Cast;
	use AQ\Health;
	use AQ\Rest;

	$pdo = new \PDO( 'sqlite::memory:' );
	$pdo->setAttribute( \PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION );
	$GLOBALS['wpdb'] = new T_Wpdb( $pdo );
	$src = dirname( __DIR__ ) . '/src/';
	require $src . 'Data.php';
	require $src . 'Cast.php';
	require $src . 'Health.php';

	$cols = [];
	foreach ( [ 'requester_id', 'partner_id', 'host_id', 'confirmed_at', 'meet_id', 'start_ts', 'updated', 'invite_exp', 'married_y', 'invite_sent', 'invite_accepted', 'created', 'recorded_at', 'pipe_started', 'pipe_done', 'raw_media_id', 'pipe_tries', 'wpm_avg' ] as $c ) { $cols[] = "$c INTEGER DEFAULT 0"; }
	foreach ( [ 'b_email', 'status', 'format', 'story', 'a_name', 'a_subtitle', 'a_born', 'a_place', 'a_photo', 'a_file', 'b_name', 'b_subtitle', 'b_born', 'b_place', 'b_photo', 'b_file', 'a_rows', 'b_rows', 'invite_token', 'g_university', 'g_department', 'g_honor', 'g_level', 'g_topic', 'live_key', 'recorded_note', 'pipe_state', 'pipe_note', 'final_files', 'thumb_url', 'pipe_kernel', 'iso_files', 'transcript' ] as $c ) { $cols[] = "$c TEXT DEFAULT ''"; }
	$pdo->exec( 'CREATE TABLE wp_aq_cast_requests (id INTEGER PRIMARY KEY AUTOINCREMENT, ' . implode( ', ', $cols ) . ')' );

	$fails = 0; $passes = 0;
	function t_ok( $c, $l ) { global $fails, $passes; if ( $c ) { $passes++; echo "PASS  $l\n"; } else { $fails++; echo "FAIL  $l\n"; } }
	function t_err( $res ) { return $res instanceof \WP_REST_Response ? (string) ( $res->data['error'] ?? '' ) : ''; }
	$req = function ( array $p ) { $r = new \WP_REST_Request(); foreach ( $p as $k => $v ) { $r->set_param( $k, $v ); } return $r; };

	$check_ops = new ReflectionMethod( 'AQ\\Health', 'check_ops' );
	$check_ops->setAccessible( true );
	$health_cast = function () use ( $check_ops ) {
		foreach ( $check_ops->invoke( null ) as $c ) {
			if ( 'ops.cast_host' === $c['id'] ) { return $c; }
		}
		return null;
	};

	$reset_state = function () use ( $pdo ) {
		$GLOBALS['T_OPTS']      = [];
		$GLOBALS['T_USERS']     = [];
		$GLOBALS['T_ROLES']     = [];
		$GLOBALS['T_META']      = [];
		$GLOBALS['T_CAN']       = [];
		$GLOBALS['T_GET_USERS'] = null;
		Booking::$open_rules    = [];
		$pdo->exec( 'DELETE FROM wp_aq_cast_requests' );
	};

	// ── 1. Primary host by user id survives handle rename ──────────────────
	$reset_state();
	$GLOBALS['T_USERS'][1]  = [ 'ID' => 1, 'display_name' => 'Arash', 'user_nicename' => 'arta-guy', 'user_email' => 'arash@artaquest.org' ];
	$GLOBALS['T_USERS'][20] = [ 'ID' => 20, 'display_name' => 'Guest', 'user_nicename' => 'guest', 'user_email' => 'guest@example.org' ];
	$GLOBALS['T_OPTS'][ Cast::HOST_ID_OPTION ] = 1;
	$GLOBALS['T_OPTS'][ Cast::HOST_OPTION ]    = 'arash'; // stale handle after rename

	$st = Cast::host_status();
	t_ok( $st['user'] && 1 === (int) $st['user']->ID && 'id' === $st['source'] && '' === $st['warning'], 'user id option resolves renamed host (arash → arta-guy) with no warning' );
	$hc = $health_cast();
	t_ok( $hc && Health::OK === $hc['status'], 'Health ops.cast_host is ok when resolved by user id' );

	// ── 2. Legacy handle fallback when host_id option is unset ─────────────
	$reset_state();
	$GLOBALS['T_USERS'][1] = [ 'ID' => 1, 'display_name' => 'Arash', 'user_nicename' => 'arash' ];
	$st = Cast::host_status();
	t_ok( $st['user'] && 1 === (int) $st['user']->ID && 'handle' === $st['source'] && '' === $st['warning'], 'handle fallback resolves default "arash" when aq_artacast_host_id is unset' );
	$hc = $health_cast();
	t_ok( $hc && Health::OK === $hc['status'], 'Health ops.cast_host is ok on clean handle fallback' );

	// Stale host_id falling back to handle raises a warning naming the stale id.
	$GLOBALS['T_OPTS'][ Cast::HOST_ID_OPTION ] = 999;
	$st = Cast::host_status();
	t_ok( $st['user'] && 1 === (int) $st['user']->ID && 'handle' === $st['source'] && false !== strpos( $st['warning'], 'aq_artacast_host_id=999' ), 'stale aq_artacast_host_id falls back to handle and warns' );
	$hc = $health_cast();
	t_ok( $hc && Health::WARN === $hc['status'], 'Health ops.cast_host warns when aq_artacast_host_id is stale' );

	// ── 3. Live outage repro: handle renamed to arta-guy, no host_id set ───
	// Falls back to first non-blocked operator and raises a site-health warning.
	$reset_state();
	$GLOBALS['T_USERS'][1]  = [ 'ID' => 1, 'display_name' => 'Blocked Op', 'user_nicename' => 'blocked-op' ];
	$GLOBALS['T_USERS'][2]  = [ 'ID' => 2, 'display_name' => 'Arash', 'user_nicename' => 'arta-guy' ];
	$GLOBALS['T_USERS'][20] = [ 'ID' => 20, 'display_name' => 'Applicant', 'user_nicename' => 'applicant' ];
	$GLOBALS['T_ROLES'][1]  = [ 'administrator' ];
	$GLOBALS['T_ROLES'][2]  = [ 'administrator' ];
	$GLOBALS['T_OPTS']['aq_artacast_host_block'] = [ 1 ];

	$st = Cast::host_status();
	t_ok( $st['user'] && 2 === (int) $st['user']->ID && 'operator_fallback' === $st['source'] && '' !== $st['warning'], 'unresolvable handle falls back to first non-blocked operator (#2) with warning' );
	$hc = $health_cast();
	t_ok( $hc && Health::WARN === $hc['status'] && false !== strpos( $hc['evidence'], 'aq_artacast_host_id 2' ), 'Health ops.cast_host warns on operator fallback with remediation command' );

	Rest::$uid = 20;
	$res = Cast::save( $req( [ 'a' => [ 'name' => 'Applicant' ], 'bio' => 'Hello' ] ) );
	t_ok( is_array( $res ) && ! empty( $res['ok'] ) && 2 === (int) ( $res['request']['host']['id'] ?? 0 ), 'Cast::save() succeeds during handle-rename outage (no 503 no_host)' );

	// ── 4. No operator: falls back to open volunteer host (prefers open rule)
	$reset_state();
	$GLOBALS['T_USERS'][5]  = [ 'ID' => 5, 'display_name' => 'Vol A', 'user_nicename' => 'vol-a' ];
	$GLOBALS['T_USERS'][6]  = [ 'ID' => 6, 'display_name' => 'Vol B', 'user_nicename' => 'vol-b' ];
	$GLOBALS['T_USERS'][20] = [ 'ID' => 20, 'display_name' => 'Applicant', 'user_nicename' => 'applicant' ];
	$GLOBALS['T_META'][5][ Cast::VOLUNTEER_META ] = '1';
	$GLOBALS['T_META'][6][ Cast::VOLUNTEER_META ] = '1';
	Booking::$open_rules = [ 6 ];

	// Volunteering closed: non-operator volunteers are not eligible -> null + 503 no_host + Health warn.
	$st = Cast::host_status();
	t_ok( null === $st['user'] && 'none' === $st['source'] && '' !== $st['warning'], 'closed volunteering does not fall back to non-operator volunteer' );
	$hc = $health_cast();
	t_ok( $hc && Health::WARN === $hc['status'], 'Health ops.cast_host warns when no host resolves' );
	Rest::$uid = 20;
	$res = Cast::save( $req( [ 'bio' => 'Hello' ] ) );
	t_ok( 'no_host' === t_err( $res ) && 503 === $res->status, 'Cast::save() returns 503 no_host only when no host or volunteer exists' );

	// Volunteering open: falls back to volunteer with open rule (#6) + Health warn + save succeeds.
	$GLOBALS['T_OPTS'][ Cast::VOLUNTEERS_OPTION ] = '1';
	$st = Cast::host_status();
	t_ok( $st['user'] && 6 === (int) $st['user']->ID && 'volunteer_fallback' === $st['source'] && '' !== $st['warning'], 'open volunteering falls back to volunteer host with open rule (#6) and warns' );
	$hc = $health_cast();
	t_ok( $hc && Health::WARN === $hc['status'], 'Health ops.cast_host warns on volunteer fallback' );
	$res = Cast::save( $req( [ 'bio' => 'Hello' ] ) );
	t_ok( is_array( $res ) && ! empty( $res['ok'] ) && 6 === (int) ( $res['request']['host']['id'] ?? 0 ), 'Cast::save() succeeds on volunteer fallback' );

	// ── 5. Cast::save() honours explicitly picked valid volunteer host even when host() is null
	$reset_state();
	$GLOBALS['T_USERS'][7]  = [ 'ID' => 7, 'display_name' => 'Vol Pick', 'user_nicename' => 'vol-pick' ];
	$GLOBALS['T_USERS'][8]  = [ 'ID' => 8, 'display_name' => 'Stranger', 'user_nicename' => 'stranger' ];
	$GLOBALS['T_USERS'][20] = [ 'ID' => 20, 'display_name' => 'Applicant', 'user_nicename' => 'applicant' ];
	$GLOBALS['T_META'][7][ Cast::VOLUNTEER_META ] = '1';
	$GLOBALS['T_OPTS'][ Cast::VOLUNTEERS_OPTION ] = '1';
	// Force get_users() to return empty so Cast::host() is null, isolating Cast::save()'s picked-host path.
	$GLOBALS['T_GET_USERS'] = fn( $args ) => [];

	t_ok( null === Cast::host(), 'Cast::host() is null when get_users yields nothing' );
	Rest::$uid = 20;
	$res = Cast::save( $req( [ 'host' => 7, 'bio' => 'Picked volunteer' ] ) );
	t_ok( is_array( $res ) && ! empty( $res['ok'] ) && 7 === (int) ( $res['request']['host']['id'] ?? 0 ), 'Cast::save() accepts a picked valid volunteer host even when Cast::host() is null' );

	// ── 6. Cast::set_host() persists id and mirrors handle ─────────────────
	$reset_state();
	$GLOBALS['T_USERS'][3] = [ 'ID' => 3, 'display_name' => 'Arash', 'user_nicename' => 'arta-guy' ];
	t_ok( false === Cast::set_host( 999 ) && false === Cast::set_host( 0 ), 'Cast::set_host() rejects missing or zero user id' );
	t_ok( true === Cast::set_host( 3 ) && 3 === (int) get_option( Cast::HOST_ID_OPTION ) && 'arta-guy' === get_option( Cast::HOST_OPTION ), 'Cast::set_host() stores aq_artacast_host_id and mirrors current handle' );

	$total = $passes + $fails;
	echo "$passes/$total passed\n";
	exit( $fails ? 1 : 0 );
}
