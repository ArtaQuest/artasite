<?php
/**
 * Standalone unit + SQLite integration test harness for admin feed hide/unhide
 * (src/FeedHide.php, issue #335).
 *
 * Exercises:
 *   1. Default visibility (`hidden = 0`) on newly inserted `aq_posts` rows.
 *   2. Strict auth gating: unauthenticated (401), non-admin (403), API-token admin (403),
 *      signed-in cookie admin (200).
 *   3. Input validation (`hidden: 0|1|true|false`, `action: hide|unhide`, invalid -> 400,
 *      missing post -> 404).
 *   4. Main feed filtering (`parent_id = 0 AND hidden = 0`) across `sort=new`, `sort=top`,
 *      `kind`, `calm_min`, and `following` queries, plus scoped SQL filter rewriting.
 *   5. Admin hide excludes the post from main feed queries while keeping the row and direct
 *      `GET /posts/{id}` + replies intact; admin unhide restores it to all feed queries.
 *   6. Response annotation (`hidden: bool`, no `can_mod` leak) and `aquest.php` wiring.
 *
 * Run: php wp-content/plugins/aquest/tools/test-notebook-hide.php
 * Exit codes: 0 = pass, 1 = fail, 2 = skip (missing pdo_sqlite).
 */
namespace {
	if ( PHP_SAPI !== 'cli' ) {
		http_response_code( 403 );
		exit( 1 );
	}
	if ( ! extension_loaded( 'pdo_sqlite' ) ) {
		echo "SKIP  pdo_sqlite extension not available\n";
		exit( 2 );
	}
	if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' ); }
	if ( ! defined( 'ARRAY_A' ) ) { define( 'ARRAY_A', 'ARRAY_A' ); }

	$GLOBALS['aq_test_logged_in'] = false;
	$GLOBALS['aq_test_uid']       = 0;
	$GLOBALS['aq_test_is_admin']  = false;
	$GLOBALS['aq_test_via_token'] = false;
	$GLOBALS['aq_test_options']   = [];

	class WP_REST_Response {
		public $data;
		public $status;
		public $headers = [];
		public function __construct( $data = null, $status = 200 ) {
			$this->data   = $data;
			$this->status = $status;
		}
		public function header( $k, $v ) { $this->headers[ $k ] = $v; }
		public function get_status() { return $this->status; }
		public function get_data() { return $this->data; }
		public function set_data( $data ) { $this->data = $data; }
	}

	final class T_Hide_Request {
		private $method;
		private $route;
		public function __construct( $method, $route ) {
			$this->method = $method;
			$this->route  = $route;
		}
		public function get_method() { return $this->method; }
		public function get_route() { return $this->route; }
	}

	function is_user_logged_in() { return (bool) $GLOBALS['aq_test_logged_in']; }
	function get_current_user_id() { return (int) $GLOBALS['aq_test_uid']; }
	function current_user_can( $cap ) { return 'manage_options' === $cap && (bool) $GLOBALS['aq_test_is_admin']; }
	function sanitize_key( $key ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) ); }
	function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['aq_test_options'] ) ? $GLOBALS['aq_test_options'][ $k ] : $d; }
	function update_option( $k, $v, $auto = null ) { $GLOBALS['aq_test_options'][ $k ] = $v; return true; }

	/** Minimal $wpdb adapter backed by SQLite in-memory PDO. */
	final class T_Hide_Wpdb {
		public $prefix    = 'wp_';
		public $insert_id = 0;
		private $pdo;
		public function __construct( \PDO $pdo ) { $this->pdo = $pdo; }
		public function prepare( $sql, ...$args ) {
			if ( count( $args ) === 1 && is_array( $args[0] ) ) { $args = $args[0]; }
			$i   = 0;
			$pdo = $this->pdo;
			return preg_replace_callback( '/%[ds]/', function ( $m ) use ( &$i, $args, $pdo ) {
				$v = $args[ $i++ ] ?? null;
				return '%d' === $m[0] ? (string) (int) $v : $pdo->quote( (string) $v );
			}, $sql );
		}
		public function query( $sql ) { return $this->pdo->exec( $sql ); }
		public function get_row( $sql, $o = null ) {
			$st = $this->pdo->query( $sql );
			$r  = $st ? $st->fetch( \PDO::FETCH_ASSOC ) : false;
			return $r ?: null;
		}
		public function get_results( $sql, $o = null ) {
			if ( preg_match( "/^SHOW COLUMNS FROM\s+`?([A-Za-z0-9_]+)`?(?:\s+LIKE\s+'([^']+)')?/i", trim( $sql ), $m ) ) {
				$st   = $this->pdo->query( "PRAGMA table_info({$m[1]})" );
				$cols = $st ? $st->fetchAll( \PDO::FETCH_ASSOC ) : [];
				$out  = [];
				foreach ( $cols as $c ) {
					$name = (string) ( $c['name'] ?? '' );
					if ( isset( $m[2] ) && '' !== $m[2] && $name !== $m[2] ) {
						continue;
					}
					$out[] = [ 'Field' => $name, 'name' => $name ];
				}
				return $out;
			}
			if ( preg_match( '/^SHOW\s+/i', trim( $sql ) ) ) {
				return [];
			}
			$st = $this->pdo->query( $sql );
			return $st ? $st->fetchAll( \PDO::FETCH_ASSOC ) : [];
		}
		public function get_var( $sql ) {
			$st = $this->pdo->query( $sql );
			$r  = $st ? $st->fetch( \PDO::FETCH_NUM ) : false;
			return $r ? $r[0] : null;
		}
		public function insert( $t, $d ) {
			$cols = implode( ',', array_keys( $d ) );
			$ph   = implode( ',', array_fill( 0, count( $d ), '?' ) );
			$st   = $this->pdo->prepare( "INSERT INTO {$t} ({$cols}) VALUES ({$ph})" );
			$ok   = $st->execute( array_values( $d ) );
			$this->insert_id = (int) $this->pdo->lastInsertId();
			return $ok ? 1 : false;
		}
		public function update( $t, $d, $w ) {
			$set = implode( ',', array_map( fn( $k ) => "{$k} = ?", array_keys( $d ) ) );
			$wh  = implode( ' AND ', array_map( fn( $k ) => "{$k} = ?", array_keys( $w ) ) );
			$st  = $this->pdo->prepare( "UPDATE {$t} SET {$set} WHERE {$wh}" );
			$st->execute( array_merge( array_values( $d ), array_values( $w ) ) );
			return $st->rowCount();
		}
		public function suppress_errors( $s = true ) { return false; }
	}
}

namespace AQ {
	final class Api {
		public static function via_token() { return (bool) $GLOBALS['aq_test_via_token']; }
	}
	final class Rest {
		const NS = 'aq/v1';
		public static function uid() { return (int) $GLOBALS['aq_test_uid']; }
		public static function p( $req, $k, $d = '' ) { return array_key_exists( $k, $req ) ? $req[ $k ] : $d; }
		public static function pint( $req, $k, $d = 0 ) { return array_key_exists( $k, $req ) ? (int) $req[ $k ] : $d; }
		public static function err( $code, $msg, $status = 400, $extra = [] ) {
			return new \WP_REST_Response( array_merge( (array) $extra, [ 'error' => $code, 'message' => $msg ] ), $status );
		}
	}

	require dirname( __DIR__ ) . '/src/Data.php';
	require dirname( __DIR__ ) . '/src/FeedHide.php';
}

namespace {
	use AQ\Data;
	use AQ\FeedHide;

	$fails = 0;
	$n     = 0;
	$check = function ( $ok, $what ) use ( &$fails, &$n ) {
		$n++;
		if ( $ok ) {
			echo "PASS  {$what}\n";
		} else {
			$fails++;
			echo "FAIL  {$what}\n";
		}
	};

	$pdo = new \PDO( 'sqlite::memory:' );
	$pdo->setAttribute( \PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION );
	$pdo->exec( "CREATE TABLE wp_aq_posts (
		id INTEGER PRIMARY KEY AUTOINCREMENT,
		author_id INTEGER NOT NULL DEFAULT 0,
		body TEXT NOT NULL DEFAULT '',
		nb_id INTEGER NOT NULL DEFAULT 0,
		repost_id INTEGER NOT NULL DEFAULT 0,
		hearts INTEGER NOT NULL DEFAULT 0,
		reposts INTEGER NOT NULL DEFAULT 0,
		parent_id INTEGER NOT NULL DEFAULT 0,
		root_id INTEGER NOT NULL DEFAULT 0,
		reply_count INTEGER NOT NULL DEFAULT 0,
		hidden INTEGER NOT NULL DEFAULT 0,
		created INTEGER NOT NULL DEFAULT 0
	)" );
	$pdo->exec( "CREATE TABLE wp_aq_notebooks (
		id INTEGER PRIMARY KEY AUTOINCREMENT,
		kind TEXT NOT NULL DEFAULT '',
		calm INTEGER NOT NULL DEFAULT 100
	)" );
	$pdo->exec( "CREATE TABLE wp_aq_follows (
		follower_id INTEGER NOT NULL,
		target_id INTEGER NOT NULL
	)" );

	$GLOBALS['wpdb'] = new T_Hide_Wpdb( $pdo );

	// Seed notebooks, follows, top-level posts, and a reply.
	$nb1 = Data::insert( 'aq_notebooks', [ 'kind' => 'article', 'calm' => 95 ] );
	$nb2 = Data::insert( 'aq_notebooks', [ 'kind' => 'dataset', 'calm' => 40 ] );
	Data::insert( 'aq_follows', [ 'follower_id' => 10, 'target_id' => 2 ] );
	Data::insert( 'aq_follows', [ 'follower_id' => 10, 'target_id' => 3 ] );

	$p1 = Data::insert( 'aq_posts', [ 'author_id' => 2, 'body' => 'Post one', 'nb_id' => $nb1, 'hearts' => 50, 'created' => 1000 ] );
	$p2 = Data::insert( 'aq_posts', [ 'author_id' => 3, 'body' => 'Post two', 'nb_id' => $nb2, 'hearts' => 10, 'created' => 2000 ] );
	$p3 = Data::insert( 'aq_posts', [ 'author_id' => 2, 'body' => 'Text post', 'nb_id' => 0, 'hearts' => 5, 'created' => 3000 ] );
	$reply1 = Data::insert( 'aq_posts', [ 'author_id' => 3, 'body' => 'Reply to one', 'parent_id' => $p1, 'root_id' => $p1, 'created' => 3100 ] );

	// Helper mirroring Notebook::posts() query logic using FeedHide::VISIBLE_WHERE.
	$query_feed = function ( array $opts = [] ) {
		$where = FeedHide::VISIBLE_WHERE;
		$args  = [];
		if ( ! empty( $opts['kind'] ) ) {
			$where .= ' AND nb_id IN (SELECT id FROM ' . Data::t( 'aq_notebooks' ) . ' WHERE kind = %s)';
			$args[] = $opts['kind'];
		}
		if ( ! empty( $opts['calm_min'] ) ) {
			$where .= ' AND (nb_id = 0 OR nb_id IN (SELECT id FROM ' . Data::t( 'aq_notebooks' ) . ' WHERE calm >= %d))';
			$args[] = (int) $opts['calm_min'];
		}
		if ( ! empty( $opts['following_uid'] ) ) {
			$where .= ' AND author_id IN (SELECT target_id FROM ' . Data::t( 'aq_follows' ) . ' WHERE follower_id = %d)';
			$args[] = (int) $opts['following_uid'];
		}
		if ( ( $opts['sort'] ?? 'new' ) === 'top' ) {
			$sql  = 'SELECT * FROM ' . Data::t( 'aq_posts' ) . " WHERE {$where} ORDER BY hearts DESC, id DESC LIMIT 100";
			$rows = $args ? Data::all( $sql, $args ) : Data::all( $sql );
		} else {
			[ $rows ] = Data::page( 'aq_posts', $where, $args, 0, 24 );
		}
		return array_map( fn( $r ) => (int) $r['id'], $rows );
	};

	// 1. Default visibility (hidden = 0).
	$row1 = Data::one( 'SELECT * FROM ' . Data::t( 'aq_posts' ) . ' WHERE id = %d', [ $p1 ] );
	$check( (int) $row1['hidden'] === 0 && ! FeedHide::is_hidden( $row1 ), 'new post defaults to hidden = 0' );
	$check( $query_feed( [ 'sort' => 'new' ] ) === [ $p3, $p2, $p1 ], 'initial sort=new returns all top-level posts newest first' );
	$check( $query_feed( [ 'sort' => 'top' ] ) === [ $p1, $p2, $p3 ], 'initial sort=top orders by hearts DESC' );

	// 2. Auth gating: unauthenticated -> 401, non-admin -> 403, API token -> 403.
	$GLOBALS['aq_test_logged_in'] = false;
	$GLOBALS['aq_test_uid']       = 0;
	$GLOBALS['aq_test_is_admin']  = false;
	$GLOBALS['aq_test_via_token'] = false;
	$res = FeedHide::post_hide( [ 'id' => $p1, 'hidden' => 1 ] );
	$check( $res instanceof \WP_REST_Response && 401 === $res->get_status(), 'signed-out caller gets 401' );
	$check( ! FeedHide::can_hide(), 'can_hide() false when signed out' );

	$GLOBALS['aq_test_logged_in'] = true;
	$GLOBALS['aq_test_uid']       = 2;
	$GLOBALS['aq_test_is_admin']  = false;
	$res = FeedHide::post_hide( [ 'id' => $p1, 'hidden' => 1 ] );
	$check( $res instanceof \WP_REST_Response && 403 === $res->get_status(), 'non-admin member (even author) gets 403' );
	$check( ! FeedHide::can_hide(), 'can_hide() false for non-admin' );

	$GLOBALS['aq_test_is_admin']  = true;
	$GLOBALS['aq_test_via_token'] = true;
	$res = FeedHide::post_hide( [ 'id' => $p1, 'hidden' => 1 ] );
	$check( $res instanceof \WP_REST_Response && 403 === $res->get_status(), 'API token admin session gets 403' );
	$check( ! FeedHide::can_hide(), 'can_hide() false for token auth' );

	// 3. Valid cookie admin session + input validation + 404.
	$GLOBALS['aq_test_uid']       = 1;
	$GLOBALS['aq_test_via_token'] = false;
	$check( FeedHide::can_hide(), 'can_hide() true for cookie admin session' );

	$res404 = FeedHide::post_hide( [ 'id' => 99999, 'hidden' => 1 ] );
	$check( $res404 instanceof \WP_REST_Response && 404 === $res404->get_status(), 'missing post returns 404' );

	$res400a = FeedHide::post_hide( [ 'id' => $p1, 'hidden' => 2 ] );
	$check( $res400a instanceof \WP_REST_Response && 400 === $res400a->get_status(), 'invalid integer hidden=2 returns 400' );

	$res400b = FeedHide::post_hide( [ 'id' => $p1, 'action' => 'delete' ] );
	$check( $res400b instanceof \WP_REST_Response && 400 === $res400b->get_status(), 'invalid action returns 400' );

	// 4. Admin hides post 1 -> excluded from new, top, kind, calm_min, following; direct row + reply intact.
	$hide_res = FeedHide::post_hide( [ 'id' => $p1, 'hidden' => 1 ] );
	$check( is_array( $hide_res ) && true === $hide_res['ok'] && true === $hide_res['hidden'] && $p1 === $hide_res['id'], 'admin hide returns ok=true, hidden=true' );

	$check( $query_feed( [ 'sort' => 'new' ] ) === [ $p3, $p2 ], 'hidden post excluded from sort=new' );
	$check( $query_feed( [ 'sort' => 'top' ] ) === [ $p2, $p3 ], 'hidden post excluded from sort=top' );
	$check( $query_feed( [ 'kind' => 'article' ] ) === [], 'hidden post excluded from kind filter' );
	$check( $query_feed( [ 'calm_min' => 80 ] ) === [ $p3 ], 'hidden post excluded from calm_min filter' );
	$check( $query_feed( [ 'following_uid' => 10 ] ) === [ $p3, $p2 ], 'hidden post excluded from following filter' );

	$direct = Data::one( 'SELECT * FROM ' . Data::t( 'aq_posts' ) . ' WHERE id = %d', [ $p1 ] );
	$check( is_array( $direct ) && 1 === (int) $direct['hidden'] && 'Post one' === $direct['body'], 'direct post row stays intact with hidden=1' );
	$rep = Data::one( 'SELECT * FROM ' . Data::t( 'aq_posts' ) . ' WHERE id = %d', [ $reply1 ] );
	$check( is_array( $rep ) && $p1 === (int) $rep['parent_id'], 'replies under hidden post remain intact' );

	// 4b. Scoped SQL filter rewriting for GET /aq/v1/posts and response annotation.
	$feed_req = new T_Hide_Request( 'GET', '/aq/v1/posts' );
	FeedHide::before_feed_request( null, [], $feed_req );
	$rewritten_new = FeedHide::filter_feed_query( 'SELECT * FROM wp_aq_posts WHERE parent_id = 0 ORDER BY id DESC LIMIT 25' );
	$check( false !== strpos( $rewritten_new, 'WHERE parent_id = 0 AND hidden = 0 ORDER BY' ), 'scoped filter rewrites sort=new query' );
	$rewritten_top = FeedHide::filter_feed_query( 'SELECT * FROM wp_aq_posts WHERE parent_id = 0 AND nb_id IN (SELECT id FROM wp_aq_notebooks WHERE kind = \'article\') ORDER BY hearts DESC, id DESC LIMIT 100' );
	$check( false !== strpos( $rewritten_top, 'WHERE parent_id = 0 AND hidden = 0 AND nb_id' ), 'scoped filter rewrites filtered sort=top query' );
	$untouched_direct = FeedHide::filter_feed_query( 'SELECT * FROM wp_aq_posts WHERE id = 1' );
	$check( $untouched_direct === 'SELECT * FROM wp_aq_posts WHERE id = 1', 'direct post SELECT is untouched by feed filter' );
	$untouched_reply = FeedHide::filter_feed_query( 'SELECT * FROM wp_aq_posts WHERE parent_id = 1 ORDER BY id ASC' );
	$check( $untouched_reply === 'SELECT * FROM wp_aq_posts WHERE parent_id = 1 ORDER BY id ASC', 'replies SELECT is untouched by feed filter' );
	FeedHide::after_feed_request( null, [], $feed_req );
	$after_off = FeedHide::filter_feed_query( 'SELECT * FROM wp_aq_posts WHERE parent_id = 0 ORDER BY id DESC' );
	$check( $after_off === 'SELECT * FROM wp_aq_posts WHERE parent_id = 0 ORDER BY id DESC', 'filter stops rewriting after request finishes' );

	// Direct GET /posts/{id} annotation exposes hidden=true without leaking can_mod.
	$direct_resp = new \WP_REST_Response( [ 'id' => $p1, 'body' => 'Post one', 'parent' => null ], 200 );
	$direct_resp = FeedHide::annotate_hidden( $direct_resp, null, new T_Hide_Request( 'GET', '/aq/v1/posts/' . $p1 ) );
	$ddata       = $direct_resp->get_data();
	$check( true === ( $ddata['hidden'] ?? null ) && ! array_key_exists( 'can_mod', $ddata ), 'direct GET /posts/{id} exposes hidden=true and no can_mod' );

	// Idempotent second hide.
	$hide_again = FeedHide::post_hide( [ 'id' => $p1, 'action' => 'hide' ] );
	$check( is_array( $hide_again ) && true === $hide_again['hidden'], 'idempotent hide via action=hide succeeds' );

	// 5. Admin unhides post 1 -> restored across all main feed queries.
	$unhide_res = FeedHide::post_hide( [ 'id' => $p1, 'hidden' => 0 ] );
	$check( is_array( $unhide_res ) && true === $unhide_res['ok'] && false === $unhide_res['hidden'], 'admin unhide returns ok=true, hidden=false' );
	$check( $query_feed( [ 'sort' => 'new' ] ) === [ $p3, $p2, $p1 ], 'unhidden post restored to sort=new' );
	$check( $query_feed( [ 'sort' => 'top' ] ) === [ $p1, $p2, $p3 ], 'unhidden post restored to sort=top' );
	$check( $query_feed( [ 'kind' => 'article' ] ) === [ $p1 ], 'unhidden post restored to kind filter' );
	$check( $query_feed( [ 'calm_min' => 80 ] ) === [ $p3, $p1 ], 'unhidden post restored to calm_min filter' );
	$check( $query_feed( [ 'following_uid' => 10 ] ) === [ $p3, $p2, $p1 ], 'unhidden post restored to following filter' );

	// String boolean / action unhide round-trip.
	$str_hide = FeedHide::post_hide( [ 'id' => $p2, 'hidden' => 'true' ] );
	$check( is_array( $str_hide ) && true === $str_hide['hidden'], 'hidden="true" hides post' );
	$act_unhide = FeedHide::post_hide( [ 'id' => $p2, 'action' => 'unhide' ] );
	$check( is_array( $act_unhide ) && false === $act_unhide['hidden'], 'action="unhide" restores post' );

	// 6. Verify aquest.php wires FeedHide eager-load and hooks.
	$aquest_src = (string) file_get_contents( dirname( __DIR__ ) . '/aquest.php' );
	$check( false !== strpos( $aquest_src, "'FeedHide'" ) && false !== strpos( $aquest_src, 'AQ\\FeedHide::hooks();' ), 'aquest.php eager-loads FeedHide and calls FeedHide::hooks()' );

	echo ( $fails ? "FAIL {$fails}/{$n}" : "OK {$n}/{$n}" ) . " test-notebook-hide assertions passed\n";
	exit( $fails ? 1 : 0 );
}
