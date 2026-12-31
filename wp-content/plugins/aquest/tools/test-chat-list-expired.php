<?php
/**
 * Regression test for #588: AQ\Chat::list_chats() must purge expired disappearing messages
 * before computing unread counts and last_at so expired rows never leave phantom unread badges
 * or stale timestamps in the sidebar.
 *
 *   php wp-content/plugins/aquest/tools/test-chat-list-expired.php   (exit 0 pass, 1 fail, 2 skip)
 */
namespace {
	if ( ! class_exists( 'PDO' ) || ! in_array( 'sqlite', \PDO::getAvailableDrivers(), true ) ) {
		echo "SKIP  pdo_sqlite is not installed (CI has it)\n";
		exit( 2 );
	}
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'ARRAY_A', 'ARRAY_A' );

	$GLOBALS['T_UP']    = sys_get_temp_dir() . '/aq-chat-list-expired-' . getmypid();
	@mkdir( $GLOBALS['T_UP'], 0777, true );
	$GLOBALS['T_OPT']   = [];
	$GLOBALS['T_TR']    = [];
	$GLOBALS['T_USERS'] = [];

	function get_userdata( $id ) { $u = $GLOBALS['T_USERS'][ (int) $id ] ?? null; return $u ? (object) $u : false; }
	function get_option( $k, $d = false ) { return $GLOBALS['T_OPT'][ $k ] ?? $d; }
	function update_option( $k, $v ) { $GLOBALS['T_OPT'][ $k ] = $v; return true; }
	function get_transient( $k ) { return $GLOBALS['T_TR'][ $k ] ?? false; }
	function set_transient( $k, $v, $t = 0 ) { $GLOBALS['T_TR'][ $k ] = $v; return true; }
	function delete_transient( $k ) { unset( $GLOBALS['T_TR'][ $k ] ); return true; }
	function get_user_meta( $u, $k, $s = false ) { return ''; }
	function wp_upload_dir() { return [ 'basedir' => $GLOBALS['T_UP'], 'baseurl' => 'https://aq.test/wp-content/uploads' ]; }
	function trailingslashit( $s ) { return rtrim( $s, '/\\' ) . '/'; }
	function wp_mkdir_p( $d ) { return is_dir( $d ) || mkdir( $d, 0777, true ); }

	final class T_Wpdb {
		public $prefix = 'wp_';
		public $insert_id = 0;
		private $pdo;
		public function __construct( $pdo ) { $this->pdo = $pdo; }
		public function prepare( $sql, ...$args ) {
			if ( count( $args ) === 1 && is_array( $args[0] ) ) { $args = $args[0]; }
			$i   = 0;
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
		private function where( $w ) {
			return implode( ' AND ', array_map( fn( $k, $v ) => '"' . $k . '" = ' . $this->q( $v ), array_keys( $w ), $w ) );
		}
		public function update( $t, $d, $w ) {
			$set = implode( ',', array_map( fn( $k, $v ) => '"' . $k . '" = ' . $this->q( $v ), array_keys( $d ), $d ) );
			return $this->pdo->exec( "UPDATE $t SET $set WHERE " . $this->where( $w ) );
		}
	}

	final class WP_REST_Request {
		private $p = [];
		public function set_param( $k, $v ) { $this->p[ $k ] = $v; }
		public function get_param( $k ) { return $this->p[ $k ] ?? null; }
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
	final class Notify { public static $log = []; public static function push( ...$a ) { self::$log[] = $a; } }
}

namespace {
	use AQ\Chat;
	use AQ\Data;
	use AQ\Rest;

	$pdo = new \PDO( 'sqlite::memory:' );
	$pdo->setAttribute( \PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION );
	$GLOBALS['wpdb'] = new T_Wpdb( $pdo );

	$src = dirname( __DIR__ ) . '/src/';
	require $src . 'Data.php';
	require $src . 'Chat.php';

	$GLOBALS['T_OPT']['aq_chat_table_version'] = Chat::TABLE_VERSION;

	$fails  = 0;
	$passes = 0;
	function t_ok( $c, $l ) {
		global $fails, $passes;
		if ( $c ) { $passes++; echo "PASS  $l\n"; }
		else      { $fails++;  echo "FAIL  $l\n"; }
	}

	$A = 11; $B = 12; $C = 13; $D = 14; $E = 15; $F = 16;
	$GLOBALS['T_USERS'] = [
		$A => [ 'ID' => $A, 'display_name' => 'Alice', 'user_nicename' => 'alice', 'user_email' => 'a@example.com' ],
		$B => [ 'ID' => $B, 'display_name' => 'Bob',   'user_nicename' => 'bob',   'user_email' => 'b@example.com' ],
		$C => [ 'ID' => $C, 'display_name' => 'Cleo',  'user_nicename' => 'cleo',  'user_email' => 'c@example.com' ],
		$D => [ 'ID' => $D, 'display_name' => 'Dan',   'user_nicename' => 'dan',   'user_email' => 'd@example.com' ],
		$E => [ 'ID' => $E, 'display_name' => 'Eve',   'user_nicename' => 'eve',   'user_email' => 'e@example.com' ],
		$F => [ 'ID' => $F, 'display_name' => 'Fay',   'user_nicename' => 'fay',   'user_email' => 'f@example.com' ],
	];

	$pdo->exec( 'CREATE TABLE wp_aq_chats (id INTEGER PRIMARY KEY AUTOINCREMENT, a_uid INT DEFAULT 0, b_uid INT DEFAULT 0, last_id INT DEFAULT 0, last_at INT DEFAULT 0, a_read INT DEFAULT 0, b_read INT DEFAULT 0, ttl INT DEFAULT 0, starter INT DEFAULT 0, accepted INT DEFAULT 1, a_block INT DEFAULT 0, b_block INT DEFAULT 0, a_mute INT DEFAULT 0, b_mute INT DEFAULT 0, a_pin INT DEFAULT 0, b_pin INT DEFAULT 0, a_arch INT DEFAULT 0, b_arch INT DEFAULT 0, created INT DEFAULT 0, UNIQUE (a_uid, b_uid))' );
	$pdo->exec( "CREATE TABLE wp_aq_chat_msgs (id INTEGER PRIMARY KEY AUTOINCREMENT, chat_id INT DEFAULT 0, sender_id INT DEFAULT 0, akid INT DEFAULT 0, bkid INT DEFAULT 0, iv TEXT DEFAULT '', ct TEXT NULL, blob TEXT DEFAULT '', body TEXT NULL, created INT DEFAULT 0)" );

	$req = function ( array $p ) {
		$r = new \WP_REST_Request();
		foreach ( $p as $k => $v ) { $r->set_param( $k, $v ); }
		return $r;
	};
	$find_item = function ( array $items, int $chat_id ) {
		foreach ( $items as $it ) {
			if ( (int) $it['id'] === $chat_id ) { return $it; }
		}
		return null;
	};

	$now = Data::now();

	// ── 1. All messages expired: unread must be 0 and last_at must be 0 ───────
	$expired_ts = $now - 3700;
	$blob_name  = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.bin';
	$blob_dir   = $GLOBALS['T_UP'] . '/aq-chat';
	@mkdir( $blob_dir, 0777, true );
	$blob_path  = $blob_dir . '/' . $blob_name;
	file_put_contents( $blob_path, 'expired-attachment' );

	$pdo->exec( "INSERT INTO wp_aq_chats (a_uid, b_uid, last_id, last_at, a_read, b_read, ttl, starter, accepted, created) VALUES ($A, $B, 0, 0, 0, 0, 3600, $B, 1, $expired_ts)" );
	$cid1 = (int) $pdo->lastInsertId();
	$body1 = $pdo->quote( json_encode( [ 'v' => 2, 't' => 'text', 'body' => 'poof' ] ) );
	$pdo->exec( "INSERT INTO wp_aq_chat_msgs (chat_id, sender_id, blob, body, created) VALUES ($cid1, $B, '$blob_name', $body1, $expired_ts)" );
	$mid1 = (int) $pdo->lastInsertId();
	$pdo->exec( "UPDATE wp_aq_chats SET last_id = $mid1, last_at = $expired_ts WHERE id = $cid1" );

	Rest::$uid = $A;
	$badge1 = Chat::unread( $req( [] ) );
	t_ok( 0 === (int) $badge1['unread'], 'Chat::unread() returns 0 for chat with only expired disappearing message' );

	$list1 = Chat::list_chats( $req( [ 'box' => 'chats' ] ) );
	$it1   = $find_item( $list1['items'], $cid1 );
	t_ok( is_array( $it1 ), 'chat with expired message is present in list_chats()' );
	t_ok( 0 === (int) $it1['unread'], 'list_chats() returns unread=0 matching Chat::unread() after purging expired message' );
	t_ok( 0 === (int) $it1['last_at'], 'list_chats() returns last_at=0 (not stale pre-purge timestamp) when all messages expired' );
	t_ok( null === $it1['last'], 'list_chats() returns last=null when all messages expired' );
	t_ok( 0 === (int) $pdo->query( "SELECT COUNT(*) FROM wp_aq_chat_msgs WHERE chat_id = $cid1" )->fetchColumn(), 'expired message row is hard-deleted during list_chats()' );
	t_ok( ! is_file( $blob_path ), 'expired message attachment blob is unlinked during list_chats()' );
	$db_chat1 = $pdo->query( "SELECT last_id, last_at FROM wp_aq_chats WHERE id = $cid1" )->fetch( \PDO::FETCH_ASSOC );
	t_ok( 0 === (int) $db_chat1['last_id'] && 0 === (int) $db_chat1['last_at'], 'aq_chats.last_id and last_at are resynced to 0' );

	// ── 2. Mixed expired + live messages: count only live unread ──────────────
	$old_ts  = $now - 4000;
	$live_ts = $now - 120;
	$pdo->exec( "INSERT INTO wp_aq_chats (a_uid, b_uid, last_id, last_at, a_read, b_read, ttl, starter, accepted, created) VALUES ($A, $C, 0, 0, 0, 0, 3600, $C, 1, $old_ts)" );
	$cid2 = (int) $pdo->lastInsertId();
	$b_old  = $pdo->quote( json_encode( [ 'v' => 2, 't' => 'text', 'body' => 'expired one' ] ) );
	$b_live = $pdo->quote( json_encode( [ 'v' => 2, 't' => 'text', 'body' => 'still here' ] ) );
	$pdo->exec( "INSERT INTO wp_aq_chat_msgs (chat_id, sender_id, body, created) VALUES ($cid2, $C, $b_old, $old_ts)" );
	$pdo->exec( "INSERT INTO wp_aq_chat_msgs (chat_id, sender_id, body, created) VALUES ($cid2, $C, $b_live, $live_ts)" );
	$mid2_live = (int) $pdo->lastInsertId();
	$pdo->exec( "UPDATE wp_aq_chats SET last_id = $mid2_live, last_at = $live_ts WHERE id = $cid2" );

	$badge2 = Chat::unread( $req( [] ) );
	t_ok( 1 === (int) $badge2['unread'], 'Chat::unread() returns 1 for mixed expired + live messages' );
	$list2 = Chat::list_chats( $req( [ 'box' => 'chats' ] ) );
	$it2   = $find_item( $list2['items'], $cid2 );
	t_ok( 1 === (int) $it2['unread'], 'list_chats() counts only the 1 non-expired unread message (not 2)' );
	t_ok( $live_ts === (int) $it2['last_at'], 'list_chats() returns the live message timestamp as last_at' );
	t_ok( is_array( $it2['last'] ) && $mid2_live === (int) $it2['last']['id'], 'list_chats() previews the surviving live message' );
	t_ok( 1 === (int) $pdo->query( "SELECT COUNT(*) FROM wp_aq_chat_msgs WHERE chat_id = $cid2" )->fetchColumn(), 'only the expired row was purged from mixed chat' );

	// ── 3. Expired newest row with surviving older live row refreshes last_at ─
	$pdo->exec( "INSERT INTO wp_aq_chats (a_uid, b_uid, last_id, last_at, a_read, b_read, ttl, starter, accepted, created) VALUES ($A, $D, 0, 0, 0, 0, 3600, $D, 1, $expired_ts)" );
	$cid3 = (int) $pdo->lastInsertId();
	$pdo->exec( "INSERT INTO wp_aq_chat_msgs (chat_id, sender_id, body, created) VALUES ($cid3, $D, $b_live, $live_ts)" );
	$mid3_live = (int) $pdo->lastInsertId();
	$pdo->exec( "INSERT INTO wp_aq_chat_msgs (chat_id, sender_id, body, created) VALUES ($cid3, $D, $b_old, $expired_ts)" );
	$mid3_exp = (int) $pdo->lastInsertId();
	$pdo->exec( "UPDATE wp_aq_chats SET last_id = $mid3_exp, last_at = $expired_ts WHERE id = $cid3" );

	$list3 = Chat::list_chats( $req( [ 'box' => 'chats' ] ) );
	$it3   = $find_item( $list3['items'], $cid3 );
	t_ok( 1 === (int) $it3['unread'], 'list_chats() counts only surviving live row after newest expired row is purged' );
	t_ok( $live_ts === (int) $it3['last_at'], 'list_chats() refreshes last_at to surviving row timestamp instead of stale pre-purge last_at' );
	t_ok( is_array( $it3['last'] ) && $mid3_live === (int) $it3['last']['id'], 'list_chats() previews the surviving row after newest expired row is purged' );

	// ── 4. Oversized surviving live row keeps refreshed last_at even if last is null
	$big_ts   = $now - 90;
	$big_body = $pdo->quote( json_encode( [ 'v' => 2, 't' => 'text', 'body' => str_repeat( 'x', Chat::PREVIEW_BODY_MAX + 50 ) ] ) );
	$pdo->exec( "INSERT INTO wp_aq_chats (a_uid, b_uid, last_id, last_at, a_read, b_read, ttl, starter, accepted, created) VALUES ($A, $E, 0, 0, 0, 0, 3600, $E, 1, $expired_ts)" );
	$cid4 = (int) $pdo->lastInsertId();
	$pdo->exec( "INSERT INTO wp_aq_chat_msgs (chat_id, sender_id, body, created) VALUES ($cid4, $E, $big_body, $big_ts)" );
	$pdo->exec( "INSERT INTO wp_aq_chat_msgs (chat_id, sender_id, body, created) VALUES ($cid4, $E, $b_old, $expired_ts)" );
	$mid4_exp = (int) $pdo->lastInsertId();
	$pdo->exec( "UPDATE wp_aq_chats SET last_id = $mid4_exp, last_at = $expired_ts WHERE id = $cid4" );

	$list4 = Chat::list_chats( $req( [ 'box' => 'chats' ] ) );
	$it4   = $find_item( $list4['items'], $cid4 );
	t_ok( 1 === (int) $it4['unread'] && null === $it4['last'], 'oversized surviving message is counted as unread with null preview' );
	t_ok( $big_ts === (int) $it4['last_at'], 'oversized surviving message still gets refreshed last_at from resync_last()' );

	// ── 5. Non-expiring chat (ttl = 0) is untouched ───────────────────────────
	$ancient_ts = $now - 99999;
	$pdo->exec( "INSERT INTO wp_aq_chats (a_uid, b_uid, last_id, last_at, a_read, b_read, ttl, starter, accepted, created) VALUES ($A, $F, 0, 0, 0, 0, 0, $F, 1, $ancient_ts)" );
	$cid5 = (int) $pdo->lastInsertId();
	$pdo->exec( "INSERT INTO wp_aq_chat_msgs (chat_id, sender_id, body, created) VALUES ($cid5, $F, $b_live, $ancient_ts)" );
	$mid5 = (int) $pdo->lastInsertId();
	$pdo->exec( "UPDATE wp_aq_chats SET last_id = $mid5, last_at = $ancient_ts WHERE id = $cid5" );

	$list5 = Chat::list_chats( $req( [ 'box' => 'chats' ] ) );
	$it5   = $find_item( $list5['items'], $cid5 );
	t_ok( 1 === (int) $it5['unread'] && $ancient_ts === (int) $it5['last_at'] && is_array( $it5['last'] ) && $mid5 === (int) $it5['last']['id'], 'ttl=0 chat preserves old unread message and last_at' );

	// Clean up temp upload directory
	foreach ( glob( $blob_dir . '/{,.}*', GLOB_BRACE ) ?: [] as $f ) {
		if ( is_file( $f ) ) { @unlink( $f ); }
	}
	@rmdir( $blob_dir );
	@rmdir( $GLOBALS['T_UP'] );

	if ( $fails > 0 ) {
		echo "FAIL  $passes passed, $fails failed\n";
		exit( 1 );
	}
	echo "PASS  $passes passed, 0 failed\n";
	exit( 0 );
}
