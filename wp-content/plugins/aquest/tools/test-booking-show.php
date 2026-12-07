<?php
/**
 * The ArtaCast booking guard (plugin 1.25.47+): the host's 'artacast' rule is booked only through
 * the show. Real Booking.php and Data.php over SQLite.
 *   · a visitor's /book page does not list it; the owner's own page does;
 *   · book/take refuses it from a visitor, before anything is written;
 *   · the show itself still reads it (Booking::show_rule, what Cast::rule uses) — 1.25.47 read it
 *     through the visitor page, so the ArtaCast page said "calendar not open" and nobody could book.
 *
 *   php wp-content/plugins/aquest/tools/test-booking-show.php     (exit 0 pass, 1 fail, 2 skip)
 */
namespace {
	if ( ! class_exists( 'PDO' ) || ! in_array( 'sqlite', \PDO::getAvailableDrivers(), true ) ) { echo "SKIP  pdo_sqlite is not installed (CI has it)\n"; exit( 2 ); }
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'ARRAY_A', 'ARRAY_A' );
	function sanitize_title( $s ) { return strtolower( preg_replace( '/[^a-z0-9_-]+/i', '-', trim( (string) $s ) ) ); }
	function get_userdata( $id ) { $u = $GLOBALS['T_USERS'][ (int) $id ] ?? null; return $u ? (object) $u : false; }
	function get_user_by( $f, $v ) { foreach ( $GLOBALS['T_USERS'] as $u ) { if ( $u['user_nicename'] === $v ) { return (object) $u; } } return false; }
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
	final class Arta { public static function is_arta( $uid ) { return false; } }
}

namespace {
	use AQ\Booking;
	use AQ\Rest;
	$pdo = new \PDO( 'sqlite::memory:' );
	$pdo->setAttribute( \PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION );
	$GLOBALS['wpdb'] = new T_Wpdb( $pdo );
	$src = dirname( __DIR__ ) . '/src/';
	require $src . 'Data.php';
	require $src . 'Booking.php';

	$fails = 0; $passes = 0;
	function t_ok( $c, $l ) { global $fails, $passes; if ( $c ) { $passes++; echo "PASS  $l\n"; } else { $fails++; echo "FAIL  $l\n"; } }

	$HOST = 7; $VISITOR = 9;
	$GLOBALS['T_USERS'] = [ $HOST => [ 'ID' => $HOST, 'display_name' => 'Host', 'user_nicename' => 'host' ], $VISITOR => [ 'ID' => $VISITOR, 'display_name' => 'Visitor', 'user_nicename' => 'visitor' ] ];
	$pdo->exec( "CREATE TABLE wp_aq_meet_rules (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, slug TEXT, title TEXT, blurb TEXT, minutes INTEGER DEFAULT 60, tz TEXT DEFAULT 'Europe/Istanbul', days TEXT DEFAULT '1111111', from_min INTEGER DEFAULT 540, to_min INTEGER DEFAULT 1260, buffer_min INTEGER DEFAULT 30, notice_h INTEGER DEFAULT 24, horizon_d INTEGER DEFAULT 60, seats INTEGER DEFAULT 2, active INTEGER DEFAULT 1, created INTEGER DEFAULT 0, updated INTEGER DEFAULT 0)" );
	$pdo->exec( "CREATE TABLE wp_aq_meets (id INTEGER PRIMARY KEY AUTOINCREMENT, ctx_key TEXT, status TEXT)" );
	$pdo->exec( "INSERT INTO wp_aq_meet_rules (user_id, slug, title) VALUES ($HOST, 'meeting', 'Meeting'), ($HOST, 'artacast', 'ArtaCast interview')" );
	$req = function ( array $p ) { $r = new \WP_REST_Request(); foreach ( $p as $k => $v ) { $r->set_param( $k, $v ); } return $r; };

	Rest::$uid = $VISITOR;
	$page = Booking::page( $req( [ 'user' => 'host' ] ) );
	t_ok( array_column( $page['types'], 'slug' ) === [ 'meeting' ], "a visitor's view of the host's /book does not offer the ArtaCast hours" );
	Rest::$uid = 0;
	t_ok( array_column( Booking::page( $req( [ 'user' => 'host' ] ) )['types'], 'slug' ) === [ 'meeting' ], 'nor does an anonymous one' );
	Rest::$uid = $HOST;
	t_ok( array_column( Booking::page( $req( [ 'user' => 'host' ] ) )['types'], 'slug' ) === [ 'meeting', 'artacast' ], 'the host still sees their own ArtaCast hours' );

	Rest::$uid = $VISITOR;
	$t = Booking::take( $req( [ 'user' => 'host', 'type' => 'artacast', 'start' => time() + 3 * 86400 ] ) );
	t_ok( ( $t['error'] ?? '' ) === 'show_only' && 403 === ( $t['status'] ?? 0 ), 'book/take refuses the ArtaCast hours from a visitor' );
	t_ok( 0 === (int) $pdo->query( 'SELECT COUNT(*) FROM wp_aq_meets' )->fetchColumn(), '… and writes nothing' );
	t_ok( false === Booking::$show_take, 'the show flag is off outside Cast::schedule' );

	$sr = Booking::show_rule( $HOST, 'artacast' );
	t_ok( is_array( $sr ) && 'artacast' === $sr['slug'] && 'ArtaCast interview' === $sr['title'] && 1 === $sr['active'], 'the show reads its rule (what Cast::rule returns to the ArtaCast page)' );
	t_ok( null === Booking::show_rule( $HOST, 'meeting' ), 'show_rule reads show rules only' );
	$pdo->exec( "UPDATE wp_aq_meet_rules SET active = 0 WHERE slug = 'artacast'" );
	t_ok( null === Booking::show_rule( $HOST, 'artacast' ), 'a paused rule reads as closed' );
	$src_cast = file_get_contents( $src . 'Cast.php' );
	t_ok( false !== strpos( $src_cast, 'Booking::show_rule( (int) $h->ID, self::RULE_SLUG )' ) && false === strpos( $src_cast, 'Booking::page(' ), 'Cast reads its rule through show_rule, never the visitor page' );

	echo "\n" . ( $fails ? "✗ $fails FAILED" : '✓ ALL PASS' ) . "  $passes/" . ( $passes + $fails ) . " assertions\n";
	exit( $fails ? 1 : 0 );
}
